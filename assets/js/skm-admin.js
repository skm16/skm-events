/*
 * SKM Events admin: enhances the native field editors (event / venue /
 * organizer / series meta boxes, Events → Settings, category colours).
 *
 * Everything saves without this script: all sections are visible, repeaters
 * offer blank rows and Remove checkboxes, and every control is a plain form
 * field. This adds tabs, conditional show/hide (hidden fields still submit, so
 * their values are kept), repeater Add / Move / Remove, a filter box for long
 * post lists, the media and colour pickers, and — in the block editor, which
 * does not show admin notices — the save errors as editor notices.
 */
( function () {
	'use strict';

	var cfg = window.SKM_ADMIN || {};
	var t = cfg.i18n || {};

	function fmt( text, value ) {
		return String( text || '' ).replace( /%[ds]/, value );
	}

	// ------------------------------------------------------------ conditions

	/** A field's current value as ACF's conditional rules compare it. */
	function valueOf( field ) {
		var type = field.getAttribute( 'data-type' );
		if ( type === 'true_false' ) {
			var box = field.querySelector( 'input[type="checkbox"]' );
			return box && box.checked ? '1' : '0';
		}
		if ( type === 'checkbox' ) {
			return [].map.call( field.querySelectorAll( 'input[type="checkbox"]:checked' ), function ( el ) { return el.value; } );
		}
		var control = field.querySelector( 'select, textarea, input:not([type="hidden"])' );
		return control ? control.value : '';
	}

	/** The field a rule refers to: a sibling in the same repeater row first, else in the form. */
	function findField( from, root, key ) {
		var sel = '.skm-field[data-key="' + key + '"]';
		var row = from.closest( '.skm-repeater__row' );
		return ( row && row.querySelector( sel ) ) || root.querySelector( sel );
	}

	/**
	 * Show each conditional field when any rule group fully matches. A rule on a
	 * field that is itself hidden does not match, so hiding cascades (fields
	 * are evaluated in document order, dependencies first).
	 */
	function applyConditions( root ) {
		root.querySelectorAll( '.skm-field[data-conditions]' ).forEach( function ( field ) {
			var groups;
			try {
				groups = JSON.parse( field.getAttribute( 'data-conditions' ) );
			} catch ( e ) {
				return;
			}
			var show = groups.some( function ( group ) {
				return group.every( function ( rule ) {
					var dep = findField( field, root, rule.field );
					if ( ! dep || dep.hidden ) {
						return false;
					}
					var v = valueOf( dep );
					var hit = Array.isArray( v ) ? v.indexOf( String( rule.value ) ) !== -1 : v === String( rule.value );
					return rule.operator === '!=' ? ! hit : hit;
				} );
			} );
			field.hidden = ! show;
		} );
	}

	// ------------------------------------------------------------------ tabs

	/** WAI-ARIA tabs over the server-rendered sections (Left/Right/Home/End to move). */
	function tabs( root ) {
		var sections = [].filter.call( root.children, function ( el ) { return el.classList.contains( 'skm-section' ); } );
		if ( sections.length < 2 ) {
			return;
		}
		var list = document.createElement( 'div' );
		list.className = 'skm-tabs';
		list.setAttribute( 'role', 'tablist' );
		var buttons = sections.map( function ( section, i ) {
			var title = section.querySelector( '.skm-section__title' );
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'skm-tab';
			button.id = section.id + '-tab';
			button.setAttribute( 'role', 'tab' );
			button.setAttribute( 'aria-controls', section.id );
			button.textContent = title ? title.textContent : String( i + 1 );
			if ( title ) {
				title.hidden = true; // the tab names the panel now
			}
			section.setAttribute( 'role', 'tabpanel' );
			section.setAttribute( 'aria-labelledby', button.id );
			button.addEventListener( 'click', function () { select( i, false ); } );
			list.appendChild( button );
			return button;
		} );
		list.addEventListener( 'keydown', function ( e ) {
			var i = buttons.indexOf( document.activeElement );
			var next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: buttons.length - 1 }[ e.key ];
			if ( i < 0 || next === undefined ) {
				return;
			}
			e.preventDefault();
			select( ( next + buttons.length ) % buttons.length, true );
		} );
		function select( i, focus ) {
			buttons.forEach( function ( button, j ) {
				button.setAttribute( 'aria-selected', i === j ? 'true' : 'false' );
				button.tabIndex = i === j ? 0 : -1;
				sections[ j ].hidden = i !== j;
			} );
			if ( focus ) {
				buttons[ i ].focus();
			}
		}
		root.insertBefore( list, sections[ 0 ] );
		select( 0, false );
		// Lets error handling open the tab that holds a field.
		root.skmShow = function ( el ) {
			var i = sections.indexOf( el.closest( '.skm-section' ) );
			if ( i >= 0 ) {
				select( i, false );
			}
		};
	}

	// ------------------------------------------------------------- repeaters

	function repeater( box, root ) {
		var name = box.getAttribute( 'data-name' );
		var body = box.querySelector( 'tbody' );
		var tpl = box.querySelector( 'template' );
		var add = box.querySelector( '.skm-repeater__add' );
		if ( ! name || ! body || ! tpl || ! add ) {
			return;
		}
		// Names are [a-z0-9_] (Fields definitions), safe inside a RegExp.
		var nameRe = new RegExp( '^(skm_fields\\[' + name + '\\]\\[)(?:\\d+|__i__)(\\])' );
		var idRe = new RegExp( '^(skm-f-' + name + '-)(?:\\d+|__i__)(-)' );

		// The no-JS spare rows: Add replaces them.
		body.querySelectorAll( 'tr[data-blank]' ).forEach( function ( tr ) { tr.remove(); } );

		/** Index rows 0..n-1 in display order, so the saved order is what the editor sees. */
		function renumber() {
			[].forEach.call( body.children, function ( tr, i ) {
				tr.querySelectorAll( '[name]' ).forEach( function ( el ) {
					el.name = el.name.replace( nameRe, '$1' + i + '$2' );
				} );
				tr.querySelectorAll( '[id], [for], [aria-describedby]' ).forEach( function ( el ) {
					[ 'id', 'for', 'aria-describedby' ].forEach( function ( attr ) {
						var v = el.getAttribute( attr );
						if ( v ) {
							el.setAttribute( attr, v.split( ' ' ).map( function ( part ) { return part.replace( idRe, '$1' + i + '$2' ); } ).join( ' ' ) );
						}
					} );
				} );
				tr.querySelector( '.skm-repeater__num' ).textContent = i + 1;
				tr.querySelector( '.skm-repeater__up' ).setAttribute( 'aria-label', fmt( t.rowUp, i + 1 ) );
				tr.querySelector( '.skm-repeater__down' ).setAttribute( 'aria-label', fmt( t.rowDown, i + 1 ) );
				tr.querySelector( '.skm-repeater__remove' ).setAttribute( 'aria-label', fmt( t.rowRemove, i + 1 ) );
			} );
		}

		box.addEventListener( 'click', function ( e ) {
			var button = e.target.closest( 'button' );
			if ( ! button || ! box.contains( button ) ) {
				return;
			}
			var tr = button.closest( 'tr' );
			var focus = button;
			if ( button === add ) {
				tr = tpl.content.firstElementChild.cloneNode( true );
				body.appendChild( tr );
				focus = tr.querySelector( 'input:not([type="hidden"]), select, textarea' );
			} else if ( ! tr ) {
				return;
			} else if ( button.classList.contains( 'skm-repeater__up' ) ) {
				if ( tr.previousElementSibling ) {
					body.insertBefore( tr, tr.previousElementSibling );
				}
			} else if ( button.classList.contains( 'skm-repeater__down' ) ) {
				if ( tr.nextElementSibling ) {
					body.insertBefore( tr.nextElementSibling, tr );
				}
			} else if ( button.classList.contains( 'skm-repeater__remove' ) ) {
				var next = tr.nextElementSibling || tr.previousElementSibling;
				tr.remove();
				focus = next ? next.querySelector( '.skm-repeater__remove' ) : add;
			} else {
				return;
			}
			renumber();
			applyConditions( root );
			if ( focus ) {
				focus.focus();
			}
		} );
		renumber();
	}

	// ---------------------------------------------------------------- filter

	/** A search box that narrows a long post list (venues, organizers, pages). */
	function filter( target ) {
		var select = target.tagName === 'SELECT';
		var items = select ? target.options : target.querySelectorAll( 'li' );
		if ( items.length < 12 ) {
			return;
		}
		var input = document.createElement( 'input' );
		input.type = 'search';
		input.className = 'skm-filter';
		input.placeholder = t.filterHint || '';
		input.setAttribute( 'aria-label', fmt( t.filter, target.getAttribute( 'data-skm-filter' ) ) );
		if ( target.id ) {
			input.setAttribute( 'aria-controls', target.id );
		}
		target.parentNode.insertBefore( input, target );
		input.addEventListener( 'input', function () {
			var q = input.value.trim().toLowerCase();
			[].forEach.call( items, function ( item ) {
				if ( select && item.value === '' ) {
					return; // keep "Not set"
				}
				item.hidden = q !== '' && item.textContent.toLowerCase().indexOf( q ) === -1;
			} );
		} );
		// Enter in the filter must not submit the post form.
		input.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
			}
		} );
	}

	// ----------------------------------------------------------------- image

	function image( box ) {
		var input = box.querySelector( '.skm-image__id' );
		var preview = box.querySelector( '.skm-image__preview' );
		var choose = box.querySelector( '.skm-image__choose' );
		var remove = box.querySelector( '.skm-image__remove' );
		var frame;
		if ( ! input || ! choose || ! remove ) {
			return;
		}
		choose.addEventListener( 'click', function () {
			if ( ! window.wp || ! window.wp.media ) {
				return;
			}
			if ( ! frame ) {
				frame = window.wp.media( {
					title: box.getAttribute( 'data-title' ) || '',
					library: { type: 'image' },
					button: { text: t.useImage || '' },
					multiple: false
				} );
				frame.on( 'select', function () {
					var a = frame.state().get( 'selection' ).first().toJSON();
					var size = a.sizes && ( a.sizes.thumbnail || a.sizes.medium || a.sizes.full );
					var img = document.createElement( 'img' );
					img.src = size ? size.url : a.url;
					img.alt = a.alt || a.title || '';
					input.value = a.id;
					preview.textContent = '';
					preview.appendChild( img );
					remove.hidden = false;
					choose.focus();
				} );
			}
			frame.open();
		} );
		remove.addEventListener( 'click', function () {
			input.value = '';
			preview.textContent = '';
			remove.hidden = true;
			choose.focus();
		} );
	}

	// -------------------------------------------------------------- wysiwyg

	/**
	 * A TinyMCE editor lives in an iframe, and a moved iframe reloads as a
	 * blank page that cannot be edited — and would save as empty. The block
	 * editor moves the meta-box form into its layout after TinyMCE has
	 * started; in the Classic Editor, dragging or reordering the box moves it.
	 * Whenever the box is re-inserted, restart its editors from core's own
	 * settings, keeping the content the textarea holds.
	 */
	function keepEditorsAlive() {
		var areas = [].slice.call( document.querySelectorAll( '.skm-fields .wp-editor-area' ) );
		if ( ! areas.length || ! window.tinymce || ! window.tinyMCEPreInit || ! window.MutationObserver ) {
			return;
		}
		var box = areas[ 0 ].closest( '.postbox' ) || areas[ 0 ].closest( '.skm-fields' );
		var timer = 0;
		function restart() {
			areas.forEach( function ( ta ) {
				var settings = window.tinyMCEPreInit.mceInit[ ta.id ];
				var ed = window.tinymce.get( ta.id );
				var frame = ed && ed.iframeElement;
				var intact = frame && frame.contentDocument && ed.getBody() === frame.contentDocument.body;
				if ( ! settings || intact || ( ed && ed.isHidden() ) ) {
					return; // still working, or in Text mode (a plain textarea survives moves)
				}
				// The editor keeps its last content in its old document; the
				// textarea holds what was loaded (or last synced) as a fallback.
				var html = '';
				try {
					html = ed ? ed.getContent() : '';
				} catch ( e ) {}
				html = html || ta.value;
				if ( ed ) {
					ed.remove();
				}
				ta.value = html;
				window.tinymce.init( settings );
			} );
		}
		new window.MutationObserver( function ( mutations ) {
			var moved = mutations.some( function ( m ) {
				return [].some.call( m.addedNodes, function ( n ) { return n.nodeType === 1 && n.contains( box ); } );
			} );
			if ( moved ) {
				window.clearTimeout( timer );
				timer = window.setTimeout( restart, 50 );
			}
		} ).observe( document.body, { childList: true, subtree: true } );
		// Already moved before this ran (block editor).
		if ( box.closest( '.edit-post-meta-boxes-area__container' ) ) {
			restart();
		}
	}

	// ------------------------------------------------------------- errors

	/** A field row's main control (the element FieldUi gave the field's id). */
	function controlOf( field ) {
		var name = field.getAttribute( 'data-name' );
		return document.getElementById( 'skm-f-' + name ) || document.getElementById( 'skm_f_' + name );
	}

	/** Add or remove an id in a control's aria-describedby list. */
	function describe( control, id, on ) {
		var ids = ( control.getAttribute( 'aria-describedby' ) || '' ).split( ' ' ).filter( function ( v ) { return v && v !== id; } );
		if ( on ) {
			ids.push( id );
		}
		if ( ids.length ) {
			control.setAttribute( 'aria-describedby', ids.join( ' ' ) );
		} else {
			control.removeAttribute( 'aria-describedby' );
		}
	}

	/**
	 * Mark fields named in save errors (linked to their control, as the
	 * server-rendered errors are) and open the tab of the first one.
	 */
	function markErrors( list ) {
		document.querySelectorAll( '.skm-field__error[data-js]' ).forEach( function ( el ) {
			var field = el.closest( '.skm-field' );
			var control = controlOf( field );
			field.classList.remove( 'skm-field--error' );
			if ( control ) {
				describe( control, el.id, false );
				control.removeAttribute( 'aria-invalid' );
			}
			el.remove();
		} );
		var first = null;
		list.forEach( function ( item ) {
			var name = String( item.field ).replace( /[^a-z0-9_]/g, '' );
			var field = name && document.querySelector( '.skm-fields .skm-field[data-name="' + name + '"]' );
			if ( ! field ) {
				return;
			}
			var control = controlOf( field );
			var p = document.createElement( 'p' );
			p.className = 'skm-field__error';
			p.id = 'skm-js-err-' + name;
			p.setAttribute( 'data-js', '' );
			p.textContent = item.message;
			field.classList.add( 'skm-field--error' );
			field.querySelector( '.skm-field__control' ).appendChild( p );
			if ( control ) {
				describe( control, p.id, true );
				control.setAttribute( 'aria-invalid', 'true' );
			}
			first = first || field;
		} );
		showField( first );
	}

	function showField( field ) {
		var root = field && field.closest( '.skm-fields' );
		if ( root && root.skmShow ) {
			root.skmShow( field );
		}
	}

	/**
	 * Block editor: it saves meta boxes in a background request and never
	 * shows admin notices, so fetch this post's save errors when the editor
	 * loads and after every meta-box save, and show them as editor notices.
	 */
	function blockEditorNotices() {
		var wp = window.wp;
		if ( ! document.body.classList.contains( 'block-editor-page' ) || ! wp || ! wp.data || ! cfg.ajaxUrl || ! cfg.post ) {
			return;
		}
		var shown = [];
		function load() {
			var body = new window.FormData();
			body.append( 'action', cfg.noticeAction );
			body.append( 'nonce', cfg.noticeNonce );
			body.append( 'post', cfg.post );
			window.fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( r ) {
					if ( r.status === 403 ) {
						// The page's nonces have expired (heartbeat could not refresh
						// them, e.g. the computer slept): the details may not be saved.
						wp.data.dispatch( 'core/notices' ).createErrorNotice( t.expired || '', { id: 'skm-field-expired' } );
						return null;
					}
					return r.ok ? r.json() : null;
				} )
				.then( function ( res ) {
					if ( ! res ) {
						return;
					}
					var list = res.success && Array.isArray( res.data ) ? res.data : [];
					var notices = wp.data.dispatch( 'core/notices' );
					shown.forEach( function ( id ) { notices.removeNotice( id ); } );
					shown = list.map( function ( item, i ) {
						var id = 'skm-field-error-' + i;
						notices.createErrorNotice( item.message, { id: id, isDismissible: true } );
						return id;
					} );
					markErrors( list );
				} )
				.catch( function () {} );
		}
		load();
		var saving = false;
		wp.data.subscribe( function () {
			var editPost = wp.data.select( 'core/edit-post' );
			var now = !! ( editPost && editPost.isSavingMetaBoxes && editPost.isSavingMetaBoxes() );
			if ( saving && ! now ) {
				load();
			}
			saving = now;
		} );
	}

	/**
	 * Keep the box's nonces fresh on every heartbeat (EventEditor::heartbeat),
	 * as core does for its own post-screen nonces, so a page left open for a
	 * day still saves its details.
	 */
	function refreshNonces() {
		var $ = window.jQuery;
		if ( ! $ || ! cfg.post || ! document.getElementById( 'skm_fields_nonce' ) ) {
			return;
		}
		$( document ).on( 'heartbeat-send.skm-events', function ( e, data ) {
			data.skm_events_nonces = cfg.post;
		} ).on( 'heartbeat-tick.skm-events', function ( e, data ) {
			var fresh = data && data.skm_events_nonces;
			var field = document.getElementById( 'skm_fields_nonce' );
			if ( fresh && fresh.fields && field ) {
				field.value = fresh.fields;
				cfg.noticeNonce = fresh.notices;
			}
		} );
	}

	/**
	 * Add Event Category: after a category is added over AJAX, core empties
	 * only the visible text fields, and the colour's input sits inside the
	 * closed picker — so the next category would silently get the same
	 * colour. Clear it too (core empties the name only on success).
	 */
	function resetAddedColor() {
		var $ = window.jQuery;
		var form = document.getElementById( 'addtag' );
		if ( ! $ || ! form || ! form.querySelector( '.skm-color' ) ) {
			return;
		}
		$( document ).ajaxSuccess( function ( e, xhr, settings ) {
			var name = document.getElementById( 'tag-name' );
			if ( settings && typeof settings.data === 'string' && settings.data.indexOf( 'action=add-tag' ) !== -1 && name && name.value === '' ) {
				$( form ).find( '.wp-picker-clear' ).trigger( 'click' );
				$( form ).find( '.skm-color' ).val( '' );
			}
		} );
	}

	// ------------------------------------------------------------------ init

	function init() {
		document.querySelectorAll( '.skm-fields' ).forEach( function ( root ) {
			root.classList.add( 'skm-has-js' );
			if ( root.hasAttribute( 'data-skm-tabs' ) ) {
				tabs( root );
			}
			root.querySelectorAll( '.skm-repeater' ).forEach( function ( box ) { repeater( box, root ); } );
			root.querySelectorAll( '[data-skm-filter]' ).forEach( filter );
			root.querySelectorAll( '.skm-image' ).forEach( image );
			applyConditions( root );
			root.addEventListener( 'change', function () { applyConditions( root ); } );
			root.addEventListener( 'input', function () { applyConditions( root ); } );
			showField( root.querySelector( '.skm-field--error' ) );
		} );

		if ( window.jQuery && window.jQuery.fn.wpColorPicker ) {
			window.jQuery( '.skm-color' ).wpColorPicker();
		}

		// Classic Editor: the browser cannot point at an invalid control inside a
		// hidden tab or condition, so it would silently refuse to save. Every
		// field is validated on the server instead, and errors are shown after
		// saving (the same as in the block editor).
		var form = document.getElementById( 'post' );
		if ( form && form.querySelector( '.skm-fields' ) ) {
			form.noValidate = true;
		}

		keepEditorsAlive();
		blockEditorNotices();
		refreshNonces();
		resetAddedColor();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
