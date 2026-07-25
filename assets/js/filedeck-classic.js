/**
 * Classic Editor shortcode builder.
 *
 * Opens the Thickbox dialog rendered by FileDeck_Classic, assembles a
 * [filedeck] / [filedeck_search] shortcode from the chosen options and hands it
 * to the editor. Only attributes the user actually set are emitted, so the
 * plugin's own defaults keep applying to everything else.
 */
( function () {
	'use strict';

	var openBtn = document.getElementById( 'filedeck-classic-open' );
	if ( ! openBtn ) {
		return;
	}

	function el( id ) {
		return document.getElementById( id );
	}

	function value( id ) {
		var node = el( id );
		return node ? node.value.trim() : '';
	}

	/**
	 * Shortcode attribute values are wrapped in double quotes, so a stray quote
	 * would break out of the attribute. Strip them rather than escaping —
	 * category slugs and numbers never legitimately contain one.
	 */
	function attr( name, val ) {
		return ' ' + name + '="' + String( val ).replace( /"/g, '' ) + '"';
	}

	function build() {
		if ( 'filedeck_search' === value( 'filedeck-classic-type' ) ) {
			return '[filedeck_search]';
		}

		var out = '[filedeck';
		var layout = value( 'filedeck-classic-layout' );
		var category = value( 'filedeck-classic-category' );
		var columns = value( 'filedeck-classic-grid-columns' );
		var perPage = value( 'filedeck-classic-per-page' );

		if ( layout ) {
			out += attr( 'layout', layout );
		}
		if ( category ) {
			out += attr( 'category', category );
		}
		if ( columns && ( 'grid' === layout || 'gallery' === layout ) ) {
			out += attr( 'grid_columns', columns );
		}
		if ( perPage ) {
			out += attr( 'per_page', perPage );
		}
		return out + ']';
	}

	function insert( shortcode ) {
		if ( window.wp && window.wp.media && window.wp.media.editor ) {
			window.wp.media.editor.insert( shortcode );
		} else if ( 'function' === typeof window.send_to_editor ) {
			window.send_to_editor( shortcode );
		}
	}

	// Hide the library-only fields when the search box is selected.
	var type = el( 'filedeck-classic-type' );
	var libraryFields = el( 'filedeck-classic-library' );
	if ( type && libraryFields ) {
		type.addEventListener( 'change', function () {
			libraryFields.style.display = 'filedeck_search' === type.value ? 'none' : '';
		} );
	}

	openBtn.addEventListener( 'click', function ( e ) {
		e.preventDefault();
		if ( 'function' === typeof window.tb_show ) {
			window.tb_show( 'FileDeck', openBtn.getAttribute( 'data-fdk-target' ) );
		}
	} );

	var insertBtn = el( 'filedeck-classic-insert' );
	if ( insertBtn ) {
		insertBtn.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			insert( build() );
			if ( 'function' === typeof window.tb_remove ) {
				window.tb_remove();
			}
		} );
	}
} )();
