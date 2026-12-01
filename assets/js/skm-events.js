/* SKM Events — progressive enhancement for view/date nav. No dependencies. */
( function () {
	'use strict';

	/* ---------------------------------------------------------------------
	 * In-place browsing
	 *
	 * Every calendar works without this: its links and GET forms are real
	 * URLs. This only swaps the calendar in place instead of reloading.
	 *
	 * - Each calendar root is .skm-events-root[data-skm-instance="N"] and owns
	 *   the URL params named with its data-skm-prefix ("skm", "skm2", …).
	 *   A navigation fetches the target URL and swaps ONLY the root with the
	 *   same instance number, so other calendars on the page are untouched.
	 * - The URL pushed is the current URL with just that calendar's params
	 *   replaced, so the address bar always describes every calendar as shown.
	 * - Back/Forward re-fetch the restored URL and swap the calendars back,
	 *   without pushing a new entry — whenever the entry's URL (ignoring the
	 *   #hash) differs from what the calendars show, whoever created it.
	 * - The newest navigation wins: starting one aborts the one in flight and
	 *   a response that is no longer the latest is ignored.
	 * - Anything unexpected (HTTP error, network failure, no matching root)
	 *   falls back to an ordinary full page load of the same URL.
	 * ------------------------------------------------------------------- */

	var ROOT = '.skm-events-root[data-skm-instance]';
	// Any bracket suffix: WordPress rebuilds a facet `skm_cat[]` as `skm_cat[0]`
	// when it re-serializes a query (remove_query_arg), and both forms must be
	// recognized as that calendar's, or a stale copy survives every retarget.
	var KEYS = /^skm\d*_(view|month|week|day|date|s|page|cat|tag|org)(\[[^\]]*\])*$/;

	var seq = 0;            // id of the latest navigation
	var controller = null;  // aborts the request of a superseded navigation
	var live = null;        // polite status region announcing updates
	var expect = bare( window.location.href ); // URL the calendars show (or are being restored to)

	function bare( href ) {
		return href.split( '#' )[ 0 ];
	}

	function rootOf( instance ) {
		return document.querySelector( ROOT + '[data-skm-instance="' + instance + '"]' );
	}

	function owns( prefix, key ) {
		return KEYS.test( key ) && key.indexOf( prefix + '_' ) === 0;
	}

	/**
	 * The URL to show after a calendar navigates to `href`: the link's own
	 * path and query for that calendar, with every OTHER calendar's params
	 * taken from the current address (the page's links were rendered before
	 * those calendars last moved, so theirs may be stale).
	 */
	function retarget( href, prefix ) {
		var out = new URL( href, window.location.href );
		var drop = [];
		out.searchParams.forEach( function ( v, k ) {
			if ( KEYS.test( k ) && ! owns( prefix, k ) ) { drop.push( k ); }
		} );
		drop.forEach( function ( k ) { out.searchParams.delete( k ); } );
		new URLSearchParams( window.location.search ).forEach( function ( v, k ) {
			if ( KEYS.test( k ) && ! owns( prefix, k ) ) { out.searchParams.append( k, v ); }
		} );
		return out.href;
	}

	function announce( text ) {
		if ( ! live ) {
			live = document.createElement( 'div' );
			live.className = 'screen-reader-text';
			live.setAttribute( 'role', 'status' );
			live.setAttribute( 'aria-live', 'polite' );
			document.body.appendChild( live );
		}
		live.textContent = '';
		// A tick later, so the change is announced even when the text repeats.
		setTimeout( function () { live.textContent = text; }, 50 );
	}

	/** A stable description of a control, to find its twin in the new markup. */
	function controlKey( el ) {
		// The first class only: state classes such as is-active change on swap.
		return [ el.classList[ 0 ] || '', el.getAttribute( 'rel' ) || '', el.getAttribute( 'data-skm-view' ) || '', el.getAttribute( 'data-skm-nav' ) || '' ].join( '|' );
	}

	/**
	 * What changed, in words: the period shown, and the page when paged. The
	 * words are translated server-side and carried on the root.
	 */
	function describe( root ) {
		var label = root.querySelector( '.skm-events__datenav .skm-events__range, .skm-events__monthnav-title, .skm-events__weeknav-title' );
		var page = root.querySelector( '.skm-events__pagination .current' );
		var text = root.getAttribute( 'data-skm-updated' ) || 'Events updated';
		if ( label ) { text += ': ' + label.textContent.trim(); }
		if ( page ) { text += ', ' + ( root.getAttribute( 'data-skm-page' ) || 'page %s' ).replace( '%s', page.textContent.trim() ); }
		return text;
	}

	/**
	 * After one calendar moves, the others' links still carry its old params
	 * (they were rendered before it moved). A plain click is retargeted
	 * anyway, but a link opened in a new tab or copied is used as it is.
	 * The calendar just swapped in was rendered from this URL: skip it.
	 */
	function refreshLinks( swapped ) {
		document.querySelectorAll( ROOT ).forEach( function ( r ) {
			if ( swapped.indexOf( r ) !== -1 ) { return; }
			var prefix = r.getAttribute( 'data-skm-prefix' ) || 'skm';
			r.querySelectorAll( 'a[data-skm-nav], a[data-skm-view]' ).forEach( function ( a ) {
				if ( a.href && new URL( a.href, window.location.href ).origin === window.location.origin ) {
					a.href = retarget( a.href, prefix );
				}
			} );
		} );
	}

	/** Let a site's map script (window.skmEventsMapReady) see each location list. */
	function mapReady( scope ) {
		if ( typeof window.skmEventsMapReady !== 'function' ) { return; }
		scope.querySelectorAll( '[data-skm-map]' ).forEach( function ( el ) {
			try { window.skmEventsMapReady( el ); } catch ( err ) { /* a site hook must not break browsing */ }
		} );
	}

	/**
	 * After a swap, put focus somewhere sensible: on the same control in the
	 * new markup when it was a toolbar control (pressing "next" repeatedly
	 * keeps working), otherwise on the calendar itself.
	 */
	function focusAfter( root, key ) {
		if ( key ) {
			var controls = root.querySelectorAll( '.skm-events__bar-top a, .skm-events__monthnav a, .skm-events__weeknav a' );
			for ( var i = 0; i < controls.length; i++ ) {
				if ( controlKey( controls[ i ] ) === key ) {
					controls[ i ].focus( { preventScroll: true } );
					return;
				}
			}
		}
		root.setAttribute( 'tabindex', '-1' );
		root.focus();
	}

	/**
	 * Fetch `url` and swap in the given instances' roots from it.
	 *
	 * @param {string}   url
	 * @param {string[]} instances instance numbers to swap
	 * @param {object}   opts      push: add a history entry; key: control to refocus
	 */
	function load( url, instances, opts ) {
		var id = ++seq;
		if ( controller ) { controller.abort(); }
		controller = window.AbortController ? new AbortController() : null;

		// A superseded navigation may have marked another calendar busy.
		document.querySelectorAll( ROOT + '[aria-busy]' ).forEach( function ( r ) {
			r.removeAttribute( 'aria-busy' );
		} );
		instances.forEach( function ( n ) {
			var r = rootOf( n );
			if ( r ) { r.setAttribute( 'aria-busy', 'true' ); }
		} );

		function fail() {
			if ( id !== seq ) { return; } // superseded: the newer navigation decides
			if ( opts.push ) {
				window.location.assign( url );
			} else {
				window.location.reload(); // the address bar already shows url
			}
		}

		fetch( url, {
			headers: { 'X-Requested-With': 'fetch' },
			credentials: 'same-origin',
			signal: controller ? controller.signal : undefined
		} )
			.then( function ( r ) {
				if ( ! r.ok ) { throw new Error( 'HTTP ' + r.status ); }
				return r.text();
			} )
			.then( function ( html ) {
				if ( id !== seq ) { return; }
				var doc = new DOMParser().parseFromString( html, 'text/html' );
				var pairs = [];
				for ( var i = 0; i < instances.length; i++ ) {
					var sel = ROOT + '[data-skm-instance="' + instances[ i ] + '"]';
					var fresh = doc.querySelector( sel );
					var current = document.querySelector( sel );
					if ( ! fresh || ! current ) { fail(); return; }
					pairs.push( [ current, fresh ] );
				}
				hide();
				var swapped = [];
				pairs.forEach( function ( p ) {
					var node = document.importNode( p[ 1 ], true );
					p[ 0 ].replaceWith( node );
					swapped.push( node );
					mapReady( node );
				} );
				var first = swapped[ 0 ] || null;
				if ( opts.push ) {
					// Keep what other scripts store on the entry. Core's
					// Interactivity API (the Navigation block on every block
					// theme) keeps wpInteractivityId there and reloads the whole
					// page on a popstate whose state lacks it, which made every
					// Back/Forward a full reload instead of an in-place restore.
					window.history.pushState( Object.assign( {}, window.history.state, { skm: true, skmInstance: instances[ 0 ], url: url } ), '', url );
					expect = bare( url );
					refreshLinks( swapped );
				}
				if ( first && opts.focus ) {
					focusAfter( first, opts.key );
				}
				if ( first ) {
					announce( describe( first ) );
				}
			} )
			.catch( function ( err ) {
				if ( err && err.name === 'AbortError' ) { return; }
				fail();
			} );
	}

	function navigate( root, href, key ) {
		var url = retarget( href, root.getAttribute( 'data-skm-prefix' ) || 'skm' );
		load( url, [ root.getAttribute( 'data-skm-instance' ) ], { push: true, focus: true, key: key } );
	}

	function onClick( e ) {
		// Leave anything but a plain primary click to the browser: new tab or
		// window (ctrl/cmd/shift/middle), download, a non-self target.
		if ( e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey ) {
			return;
		}
		var link = e.target.closest ? e.target.closest( 'a[data-skm-nav], a[data-skm-view]' ) : null;
		var root = link ? link.closest( ROOT ) : null;
		if ( ! root || ! link.href || link.hasAttribute( 'download' ) ) {
			return;
		}
		if ( link.target && link.target !== '_self' ) {
			return;
		}
		var url = new URL( link.href, window.location.href );
		if ( url.origin !== window.location.origin ) {
			return;
		}
		e.preventDefault();
		var inToolbar = link.closest( '.skm-events__bar-top, .skm-events__monthnav, .skm-events__weeknav' );
		navigate( root, url.href, inToolbar ? controlKey( link ) : '' );
	}

	function onSubmit( e ) {
		var form = e.target;
		var root = form && form.closest ? form.closest( ROOT ) : null;
		// Only the calendar's own search and filter forms; anything a theme
		// hangs in the toolbar slot keeps its normal submit.
		if ( e.defaultPrevented || ! root || ! form.matches( '.skm-events__search, .skm-events__filters' ) || ( form.method || 'get' ).toLowerCase() !== 'get' ) {
			return;
		}
		if ( form.target && form.target !== '_self' ) {
			return;
		}
		var url = new URL( form.action || window.location.href, window.location.href );
		if ( url.origin !== window.location.origin ) {
			return;
		}
		e.preventDefault();
		url.search = new URLSearchParams( new FormData( form ) ).toString();
		navigate( root, url.href, '' );
	}

	/**
	 * Restore by URL, not by e.state: an entry made by a skip link (#content),
	 * a theme script or the visitor's first page has no state of ours, yet
	 * Back onto it must still show what its URL says. A hash-only change
	 * (same URL otherwise) leaves the calendars alone.
	 */
	function onPopState() {
		if ( bare( window.location.href ) === expect ) {
			return;
		}
		expect = bare( window.location.href );
		// Any calendar may differ from the entry being restored; the URL holds
		// them all, so re-render every calendar on the page from it.
		var instances = [];
		document.querySelectorAll( ROOT ).forEach( function ( r ) {
			instances.push( r.getAttribute( 'data-skm-instance' ) );
		} );
		if ( instances.length ) {
			load( window.location.href, instances, { push: false, focus: false } );
		}
	}

	if ( window.fetch && window.URL && window.URLSearchParams && window.FormData && window.history && window.history.pushState && document.querySelector( ROOT ) ) {
		document.addEventListener( 'click', onClick );
		document.addEventListener( 'submit', onSubmit );
		window.addEventListener( 'popstate', onPopState );
	}

	/* ---------------------------------------------------------------------
	 * Calendar hover preview (month + week)
	 *
	 * Delegated from `document`, not bound per link: the view swap above
	 * replaces .skm-events-root wholesale, so any direct listener would die on
	 * the first month change.
	 *
	 * The card is supplementary — every trigger is already a working link to
	 * the event, so with JS off, on touch, or if the REST route is disabled,
	 * nothing is lost.
	 * ------------------------------------------------------------------- */

	var OPEN_DELAY = 140;   // don't fire while the pointer is just passing over
	var CLOSE_DELAY = 180;  // let the pointer travel from trigger to card
	var cache = {};         // id -> payload, so re-hovering costs nothing
	var card = null;
	var openTimer = null;
	var closeTimer = null;
	var activeId = null;

	/**
	 * REST root as a SAME-ORIGIN path.
	 *
	 * The api.w.org link tag carries an absolute URL built from the site's
	 * configured home_url. When the page is reached on a different scheme or
	 * host than that setting (http vs https, a staging alias, a local domain),
	 * using it verbatim makes the fetch cross-origin and the browser blocks
	 * it — silently, because the catch below treats a failed preview as
	 * non-fatal. Reducing it to a path keeps it same-origin whatever the host.
	 */
	function restBase() {
		var link = document.querySelector( 'link[rel="https://api.w.org/"]' );
		if ( ! link ) { return '/wp-json'; }
		try {
			var u = new URL( link.href, window.location.origin );
			return ( u.pathname + u.search ).replace( /\/$/, '' );
		} catch ( err ) {
			return '/wp-json';
		}
	}

	function buildCard() {
		if ( card ) { return card; }
		card = document.createElement( 'div' );
		card.className = 'skm-events__preview';
		card.setAttribute( 'role', 'tooltip' );
		card.hidden = true;
		// Keep it open while the pointer is inside the card itself.
		card.addEventListener( 'mouseenter', function () { clearTimeout( closeTimer ); } );
		card.addEventListener( 'mouseleave', scheduleClose );
		document.body.appendChild( card );
		return card;
	}

	function place( trigger ) {
		var r = trigger.getBoundingClientRect();
		var el = buildCard();
		el.hidden = false;

		var w = el.offsetWidth;
		var h = el.offsetHeight;
		var margin = 10;

		// Anchor to the target's LEFT edge, not its right: a multi-day bar can
		// span most of the week, so "just past the right edge" is off-screen.
		// Try right-of-left-edge, then flip to the other side, then clamp.
		var left = r.left + Math.min( r.width, 40 ) + margin;
		if ( left + w > window.innerWidth - margin ) {
			left = r.left - w - margin;
		}
		if ( left < margin ) {
			left = Math.max( margin, Math.min( r.left, window.innerWidth - w - margin ) );
		}

		// Keep the card fully on screen vertically. getBoundingClientRect is
		// viewport-relative and the element is positioned in page coordinates,
		// so clamp here and convert once, at the end.
		var top = r.top;
		if ( top + h > window.innerHeight - margin ) {
			top = window.innerHeight - h - margin;
		}
		if ( top < margin ) { top = margin; }
		// A card taller than the viewport cannot fit; pin it to the top rather
		// than pushing its head off screen.
		if ( h > window.innerHeight - margin * 2 ) { top = margin; }

		el.style.left = Math.round( left + window.scrollX ) + 'px';
		el.style.top = Math.round( top + window.scrollY ) + 'px';
	}

	/**
	 * Build the card with DOM nodes and textContent.
	 *
	 * Deliberately not innerHTML: the payload is remote data, and text nodes
	 * cannot be parsed as markup no matter what the string contains. That is a
	 * stronger guarantee than escaping, and it costs nothing here.
	 */
	function render( data, when ) {
		var el = buildCard();
		while ( el.firstChild ) { el.removeChild( el.firstChild ); }

		if ( data.image ) {
			var img = document.createElement( 'img' );
			img.className = 'skm-events__preview-img';
			img.src = data.image;
			img.alt = '';
			img.loading = 'lazy';
			el.appendChild( img );
		}
		if ( when ) {
			el.appendChild( textEl( 'p', 'skm-events__preview-when', when ) );
		}
		el.appendChild( textEl( 'p', 'skm-events__preview-title', data.title || '' ) );
		if ( data.excerpt ) {
			el.appendChild( textEl( 'p', 'skm-events__preview-excerpt', data.excerpt ) );
		}
	}

	function textEl( tag, className, text ) {
		var n = document.createElement( tag );
		n.className = className;
		n.textContent = text;
		return n;
	}

	function show( trigger ) {
		var id = trigger.getAttribute( 'data-skm-preview' );
		if ( ! id ) { return; }
		activeId = id;

		var when = trigger.getAttribute( 'data-skm-when' ) || '';

		if ( cache[ id ] ) {
			render( cache[ id ], when );
			place( trigger );
			return;
		}

		fetch( restBase() + '/skm-events/v1/preview/' + encodeURIComponent( id ) )
			.then( function ( r ) { return r.ok ? r.json() : null; } )
			.then( function ( data ) {
				if ( ! data || data.error ) { return; }
				cache[ id ] = data;
				// The pointer may have moved on while this was in flight.
				if ( activeId !== id ) { return; }
				render( data, when );
				place( trigger );
			} )
			.catch( function () { /* preview is optional; the link still works */ } );
	}

	function hide() {
		activeId = null;
		if ( card ) { card.hidden = true; }
	}

	function scheduleClose() {
		clearTimeout( closeTimer );
		closeTimer = setTimeout( hide, CLOSE_DELAY );
	}

	function onEnter( e ) {
		var trigger = e.target.closest ? e.target.closest( '[data-skm-preview]' ) : null;
		if ( ! trigger ) { return; }
		// Touch devices fire mouseenter too; there a tap should just follow the
		// link rather than surface a card the user cannot dismiss.
		if ( window.matchMedia && window.matchMedia( '(hover: none)' ).matches ) { return; }
		clearTimeout( closeTimer );
		clearTimeout( openTimer );
		openTimer = setTimeout( function () { show( trigger ); }, OPEN_DELAY );
	}

	function onLeave( e ) {
		if ( ! e.target.closest || ! e.target.closest( '[data-skm-preview]' ) ) { return; }
		clearTimeout( openTimer );
		scheduleClose();
	}

	document.addEventListener( 'mouseover', onEnter );
	document.addEventListener( 'mouseout', onLeave );
	// Keyboard users get the card on focus, and Escape dismisses it.
	document.addEventListener( 'focusin', function ( e ) {
		var t = e.target.closest ? e.target.closest( '[data-skm-preview]' ) : null;
		if ( t ) { show( t ); }
	} );
	document.addEventListener( 'focusout', scheduleClose );
	// Scrolling or navigating away should not leave a card stranded.
	window.addEventListener( 'scroll', hide, { passive: true } );
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) { hide(); }
	} );

	// The "map" view is a location list: no map is drawn and no map provider is
	// loaded. Its items carry data-lat / data-lng / data-title where the venue
	// has coordinates, and [data-skm-map] is an empty mount point beside them.
	// A site that wants a map defines window.skmEventsMapReady( mountEl ): it
	// is called for each mount once the page has loaded and again whenever a
	// calendar is updated in place (the located items are the mount's
	// siblings' [data-lat] elements). Nothing happens when it is not defined.
	window.addEventListener( 'load', function () { mapReady( document ); } );
}() );
