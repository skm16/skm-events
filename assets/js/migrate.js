( function () {
	'use strict';
	var cfg = window.SKM_MIGRATE || {};
	function el( id ) { return document.getElementById( id ); }
	var previewBtn = el( 'skm-preview' );
	var runBtn = el( 'skm-run' );
	var deleteBtn = el( 'skm-delete' );
	var progress = el( 'skm-progress' );
	var bar = el( 'skm-bar' );
	var pct = el( 'skm-pct' );
	var summary = el( 'skm-summary' );
	var table = el( 'skm-results' );
	var filter = el( 'skm-filter' );
	var tbody = table ? table.querySelector( 'tbody' ) : null;
	var PHASES = cfg.phases || [];
	var LABELS = { terms: 'Categories & tags', relations: 'Venues, organizers & series', events: 'Events', removals: 'Removals' };
	var COUNTERS = [ 'created', 'updated', 'trashed', 'unchanged', 'skipped', 'errors' ];
	var totals = null;

	if ( ! previewBtn || ! tbody ) { return; }

	// Text only: data never goes through innerHTML.
	function cell( text ) {
		var td = document.createElement( 'td' );
		td.textContent = text == null ? '' : String( text );
		return td;
	}

	function notice( kind, text ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'notice notice-' + kind;
		var p = document.createElement( 'p' );
		p.textContent = text;
		wrap.appendChild( p );
		return wrap;
	}

	function setControls( disabled ) {
		[ previewBtn, runBtn, deleteBtn ].forEach( function ( b ) { if ( b ) { b.disabled = disabled; } } );
	}

	function request( params ) {
		var body = new URLSearchParams();
		Object.keys( params ).forEach( function ( k ) { body.set( k, params[ k ] ); } );
		body.set( 'nonce', cfg.nonce );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || 'Request failed' );
				}
				return json.data;
			} );
	}

	function matches( action ) {
		var f = filter ? filter.value : 'changes';
		if ( f === 'all' ) { return true; }
		if ( f === 'changes' ) { return action !== 'unchanged'; }
		return action === f;
	}

	function renderRows( phase, rows ) {
		rows.forEach( function ( r ) {
			var tr = document.createElement( 'tr' );
			var notes = [];
			if ( r.reason ) { notes.push( r.reason ); }
			if ( r.error ) { notes.push( 'ERROR: ' + r.error ); }
			( r.warnings || [] ).forEach( function ( w ) { notes.push( w ); } );
			tr.setAttribute( 'data-action', r.action );
			[ LABELS[ phase ] || phase, r.kind, r.tec_id, r.title, r.action, notes.join( '; ' ) ].forEach( function ( v ) {
				tr.appendChild( cell( v ) );
			} );
			if ( r.action === 'error' ) { tr.style.background = '#fbeaea'; }
			tr.hidden = ! matches( r.action );
			tbody.appendChild( tr );
		} );
	}

	function runPhase( phase, commit ) {
		var t = {};
		COUNTERS.forEach( function ( k ) { t[ k ] = 0; } );
		totals[ phase ] = t;
		return new Promise( function ( resolve, reject ) {
			function step( offset ) {
				request( { action: cfg.action, phase: phase, commit: commit ? '1' : '0', offset: String( offset ), limit: String( cfg.batch ) } )
					.then( function ( d ) {
						COUNTERS.forEach( function ( k ) { t[ k ] += d[ k ] || 0; } );
						Object.keys( totals.images ).forEach( function ( k ) { totals.images[ k ] += ( d.images && d.images[ k ] ) || 0; } );
						( d.notices || [] ).forEach( function ( n ) {
							if ( totals.notices.indexOf( n ) === -1 ) { totals.notices.push( n ); }
						} );
						( d.rows || [] ).forEach( function ( r ) { if ( r.needs_retry ) { totals.retry++; } } );
						renderRows( phase, d.rows || [] );
						var done = offset + ( d.processed || 0 );
						bar.value = d.total ? Math.min( 100, Math.round( ( done / d.total ) * 100 ) ) : 100;
						pct.textContent = ( LABELS[ phase ] || phase ) + ': ' + done + ' / ' + ( d.total || 0 );
						if ( d.done || ! d.processed ) { resolve(); } else { step( done ); }
					} )
					.catch( reject );
			}
			step( 0 );
		} );
	}

	function renderSummary( commit ) {
		summary.textContent = '';
		var errors = PHASES.reduce( function ( n, p ) { return n + ( totals[ p ] ? totals[ p ].errors : 0 ); }, 0 );
		var box = notice( errors || totals.retry ? 'warning' : 'success', commit
			? 'Migration complete.' + ( errors ? ' Failed items were rolled back; run Migrate again to retry them.' : '' ) +
				( totals.retry ? ' ' + totals.retry + ' item(s) were saved incomplete (see their notes); run Migrate again to finish them.' : '' )
			: 'Preview complete. Nothing was written; these counts are what Migrate would do.' );
		PHASES.forEach( function ( p ) {
			var t = totals[ p ];
			var line = document.createElement( 'p' );
			line.textContent = ( LABELS[ p ] || p ) + ': ' + t.created + ' created, ' + t.updated + ' updated, ' + t.trashed +
				' trashed, ' + t.unchanged + ' unchanged, ' + t.skipped + ' skipped, ' + t.errors + ' errors.';
			box.appendChild( line );
		} );
		var img = document.createElement( 'p' );
		img.textContent = 'Images: ' + totals.images.reused + ' reused, ' + totals.images.sideloaded + ' downloaded, ' + totals.images.failed + ' failed (retried on the next run).';
		box.appendChild( img );
		summary.appendChild( box );
		totals.notices.forEach( function ( n ) { summary.appendChild( notice( 'warning', n ) ); } );
	}

	function fail( message ) {
		summary.textContent = '';
		summary.appendChild( notice( 'error', message ) );
		setControls( false );
	}

	function run( commit ) {
		if ( commit && ! window.confirm( cfg.i18n.confirmRun ) ) { return; }
		totals = { images: { reused: 0, sideloaded: 0, failed: 0 }, notices: [], retry: 0 };
		while ( tbody.firstChild ) { tbody.removeChild( tbody.firstChild ); }
		summary.textContent = '';
		progress.style.display = 'block';
		table.style.display = 'table';
		setControls( true );
		PHASES.reduce( function ( chain, phase ) {
			return chain.then( function () { return runPhase( phase, commit ); } );
		}, Promise.resolve() )
			.then( function () {
				renderSummary( commit );
				return commit ? request( { action: cfg.doneAction, totals: JSON.stringify( totals ) } ) : null;
			} )
			.then( function () { setControls( false ); } )
			.catch( function ( e ) { fail( e.message ); } );
	}

	function runDelete() {
		if ( ! window.confirm( cfg.i18n.confirmDelete ) ) { return; }
		summary.textContent = '';
		progress.style.display = 'block';
		bar.removeAttribute( 'value' );
		setControls( true );
		var deleted = 0;
		( function step() {
			request( { action: cfg.deleteAction } ).then( function ( d ) {
				deleted += d.deleted;
				pct.textContent = deleted + ' deleted, ' + d.remaining + ' remaining';
				if ( d.done || d.deleted === 0 ) {
					bar.value = 100;
					summary.appendChild( notice( 'success', 'Deleted ' + deleted + ' migrated event(s). ' + d.remaining + ' remain.' ) );
					setControls( false );
				} else {
					step();
				}
			} ).catch( function ( e ) { fail( e.message ); } );
		}() );
	}

	filter.addEventListener( 'change', function () {
		Array.prototype.forEach.call( tbody.rows, function ( tr ) {
			tr.hidden = ! matches( tr.getAttribute( 'data-action' ) );
		} );
	} );
	previewBtn.addEventListener( 'click', function () { run( false ); } );
	runBtn.addEventListener( 'click', function () { run( true ); } );
	deleteBtn.addEventListener( 'click', runDelete );
}() );
