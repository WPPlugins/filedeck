/**
 * FileDeck settings — visual column builder.
 *
 * Progressive enhancement over the [columns] text field: renders reorderable
 * chips plus an "Add a column" menu (with the site's real taxonomies and custom
 * fields), writing the comma-separated value back to the original input. With
 * JS off, the plain text field stays as-is.
 */
( function () {
	'use strict';

	var data = window.filedeckColumns;
	if ( ! data || ! Array.isArray( data.choices ) ) {
		return;
	}
	var i18n   = data.i18n || {};
	var groups = i18n.groups || {};

	var mount = document.querySelector( '.fdk-col-builder[data-input="fdk-columns"]' );
	if ( ! mount ) {
		return;
	}
	var input = document.getElementById( mount.getAttribute( 'data-input' ) );
	if ( ! input ) {
		return;
	}
	var desc = document.querySelector( '.fdk-col-desc' );

	// token -> { token, label, group }
	var known = {};
	data.choices.forEach( function ( c ) {
		known[ c.token ] = c;
	} );

	function labelFor( token ) {
		if ( known[ token ] ) {
			return known[ token ].label;
		}
		var t = token.replace( /^cf:/, '' ).replace( /^tax:/, '' ).replace( /[_-]+/g, ' ' ).trim();
		return t ? t.replace( /\b\w/g, function ( m ) { return m.toUpperCase(); } ) : token;
	}

	function parse( v ) {
		return ( v || '' ).split( ',' ).map( function ( s ) { return s.trim(); } ).filter( Boolean );
	}

	var state     = parse( input.value );
	var dragIndex = null;

	// --- skeleton ---
	var chips = document.createElement( 'ul' );
	chips.className = 'fdk-col-chips';

	var controls = document.createElement( 'div' );
	controls.className = 'fdk-col-controls';

	var select = document.createElement( 'select' );
	select.className = 'fdk-col-add';

	var editBtn = document.createElement( 'button' );
	editBtn.type = 'button';
	editBtn.className = 'button-link fdk-col-edit';
	editBtn.textContent = i18n.advanced || 'Edit as text';

	var hint = document.createElement( 'p' );
	hint.className = 'description fdk-col-hint';
	hint.textContent = i18n.reorder || '';

	controls.appendChild( select );
	controls.appendChild( editBtn );
	mount.appendChild( chips );
	mount.appendChild( controls );
	mount.appendChild( hint );
	mount.classList.add( 'is-ready' );

	// Builder is the primary UI; hide the raw input + syntax note by default.
	input.hidden = true;
	if ( desc ) {
		desc.hidden = true;
	}

	function writeBack() {
		input.value = state.join( ',' );
	}

	function miniBtn( glyph, label, fn ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = 'fdk-col-mini';
		b.textContent = glyph;
		b.setAttribute( 'aria-label', label || glyph );
		if ( label ) {
			b.title = label;
		}
		b.addEventListener( 'click', fn );
		return b;
	}

	function move( idx, delta ) {
		var to = idx + delta;
		if ( to < 0 || to >= state.length ) {
			return;
		}
		state.splice( to, 0, state.splice( idx, 1 )[ 0 ] );
		commit();
	}

	function removeAt( idx ) {
		state.splice( idx, 1 );
		commit();
	}

	function commit() {
		writeBack();
		render();
	}

	function rebuildSelect() {
		select.innerHTML = '';
		var ph = document.createElement( 'option' );
		ph.value = '';
		ph.textContent = i18n.add || 'Add a column…';
		select.appendChild( ph );

		var used = {};
		state.forEach( function ( t ) { used[ t ] = true; } );

		var order  = [ 'standard', 'taxonomy', 'custom' ];
		var byGroup = {};
		data.choices.forEach( function ( c ) {
			if ( used[ c.token ] ) {
				return;
			}
			var g = order.indexOf( c.group ) === -1 ? 'custom' : c.group;
			( byGroup[ g ] = byGroup[ g ] || [] ).push( c );
		} );

		order.forEach( function ( g ) {
			if ( ! byGroup[ g ] || ! byGroup[ g ].length ) {
				return;
			}
			var og = document.createElement( 'optgroup' );
			og.label = groups[ g ] || g;
			byGroup[ g ].forEach( function ( c ) {
				var o = document.createElement( 'option' );
				o.value = c.token;
				o.textContent = c.label;
				og.appendChild( o );
			} );
			select.appendChild( og );
		} );
	}

	function render() {
		chips.innerHTML = '';

		if ( ! state.length ) {
			var empty = document.createElement( 'li' );
			empty.className = 'fdk-col-empty';
			empty.textContent = i18n.empty || '';
			chips.appendChild( empty );
		}

		state.forEach( function ( token, idx ) {
			var li = document.createElement( 'li' );
			li.className = 'fdk-col-chip';
			li.setAttribute( 'draggable', 'true' );

			var lbl = document.createElement( 'span' );
			lbl.className = 'fdk-col-chip-label';
			lbl.textContent = labelFor( token );
			lbl.title = token;
			if ( ! known[ token ] ) {
				li.classList.add( 'is-custom' );
			}
			li.appendChild( lbl );

			li.appendChild( miniBtn( '↑', i18n.moveUp, function () { move( idx, -1 ); } ) );
			li.appendChild( miniBtn( '↓', i18n.moveDown, function () { move( idx, 1 ); } ) );
			li.appendChild( miniBtn( '×', i18n.remove, function () { removeAt( idx ); } ) );

			li.addEventListener( 'dragstart', function ( e ) {
				dragIndex = idx;
				li.classList.add( 'is-dragging' );
				try {
					e.dataTransfer.effectAllowed = 'move';
					e.dataTransfer.setData( 'text/plain', String( idx ) );
				} catch ( err ) {}
			} );
			li.addEventListener( 'dragend', function () {
				dragIndex = null;
				li.classList.remove( 'is-dragging' );
			} );
			li.addEventListener( 'dragover', function ( e ) {
				e.preventDefault();
			} );
			li.addEventListener( 'drop', function ( e ) {
				e.preventDefault();
				if ( dragIndex === null || dragIndex === idx ) {
					return;
				}
				state.splice( idx, 0, state.splice( dragIndex, 1 )[ 0 ] );
				commit();
			} );

			chips.appendChild( li );
		} );

		rebuildSelect();
	}

	select.addEventListener( 'change', function () {
		var v = select.value;
		if ( v && state.indexOf( v ) === -1 ) {
			state.push( v );
			commit();
		}
	} );

	editBtn.addEventListener( 'click', function () {
		if ( ! input.hidden ) {
			state = parse( input.value );
			input.hidden = true;
			if ( desc ) {
				desc.hidden = true;
			}
			editBtn.textContent = i18n.advanced || 'Edit as text';
			render();
		} else {
			input.hidden = false;
			if ( desc ) {
				desc.hidden = false;
			}
			editBtn.textContent = i18n.done || 'Done';
			input.focus();
		}
	} );

	// Live-sync chips while typing in text mode (input itself is left untouched).
	input.addEventListener( 'input', function () {
		if ( input.hidden ) {
			return;
		}
		state = parse( input.value );
		render();
	} );

	render();
} )();
