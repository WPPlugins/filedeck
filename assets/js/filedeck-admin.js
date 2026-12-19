/**
 * FileDeck admin: media picker for the Document File metabox.
 */
/* global wp, filedeckAdmin, jQuery */
( function ( $ ) {
	'use strict';

	$( function () {
		var frame = null;

		// Keep the whole metabox in sync with the selection state, so it never
		// shows "no file yet" while a file is picked (or vice versa) before the
		// post is saved. `hasFile` reflects an attached file specifically.
		function syncFileUI( hasFile ) {
			var $btn = $( '#fdk-select-file' );
			$( '#fdk-file-warning' ).toggle( ! hasFile );
			$( '#fdk-file-help' ).toggle( ! hasFile );
			$( '#fdk-remove-wrap' ).toggle( hasFile );
			$btn.text( hasFile ? $btn.data( 'replace' ) : $btn.data( 'choose' ) );
		}

		// "Q3-board_minutes.pdf" -> "Q3 Board Minutes".
		function titleFromFilename( filename ) {
			var name = String( filename || '' ).replace( /\.[^.]+$/, '' );
			name = name.replace( /[_\-]+/g, ' ' ).replace( /\s+/g, ' ' ).trim();
			return name.replace( /\b\w/g, function ( c ) { return c.toUpperCase(); } );
		}

		// Set the post title from the file, but only when the user hasn't typed
		// one yet — never clobber a title they wrote. Works in both editors.
		function maybeFillTitle( filename ) {
			var title = titleFromFilename( filename );
			if ( ! title ) { return; }

			if ( window.wp && wp.data && wp.data.select( 'core/editor' ) ) {
				var current = wp.data.select( 'core/editor' ).getEditedPostAttribute( 'title' );
				if ( ! current ) {
					wp.data.dispatch( 'core/editor' ).editPost( { title: title } );
				}
				return;
			}
			var $classic = $( '#title' );
			if ( $classic.length && ! $classic.val() ) {
				$classic.val( title ).trigger( 'input' );
				$( '#title-prompt-text' ).addClass( 'screen-reader-text' );
			}
		}

		$( '#fdk-select-file' ).on( 'click', function ( e ) {
			e.preventDefault();

			if ( frame ) {
				frame.open();
				return;
			}

			frame = wp.media( {
				title: filedeckAdmin.chooseFile,
				button: { text: filedeckAdmin.useFile },
				multiple: false
			} );

			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON();
				$( '#fdk-file-id' ).val( attachment.id );
				$( '#fdk-file-name' ).text( attachment.filename || attachment.title );
				syncFileUI( true );
				syncNoteRequired();
				maybeFillTitle( attachment.filename || attachment.title );
			} );

			frame.open();
		} );

		$( document ).on( 'click', '#fdk-remove-file', function ( e ) {
			e.preventDefault();
			var $name = $( '#fdk-file-name' );
			$( '#fdk-file-id' ).val( '' );
			$name.text( $name.data( 'empty' ) || '' );
			syncFileUI( false );
			syncNoteRequired();
		} );

		// Pro: when the site asks for a "What changed" note with every new
		// file, ask for it here as soon as a different file is chosen, rather
		// than letting the save go through and the server keep the old file.
		// The classic editor's form honours `required`; the block editor
		// saves through its own button, so saving is locked there until the
		// note is filled in. The server still refuses a note-less file.
		var $note = $( '#fdk-version-note' );
		function noteMissing() {
			if ( ! $note.length || '1' !== String( $note.data( 'fdkNoteRequired' ) ) ) {
				return false;
			}
			var current = String( $note.data( 'fdkCurrentFile' ) || '0' );
			var chosen = String( $( '#fdk-file-id' ).val() || '0' );
			var replacing = '0' !== current && '0' !== chosen && '' !== chosen && chosen !== current;
			return replacing && '' === String( $note.val() || '' ).trim();
		}
		function syncNoteRequired() {
			if ( ! $note.length ) {
				return;
			}
			var missing = noteMissing();
			$note.prop( 'required', missing ).attr( 'aria-invalid', missing ? 'true' : null );
			if ( window.wp && wp.data && wp.data.dispatch && wp.data.select( 'core/editor' ) ) {
				if ( missing ) {
					wp.data.dispatch( 'core/editor' ).lockPostSaving( 'filedeck-version-note' );
				} else {
					wp.data.dispatch( 'core/editor' ).unlockPostSaving( 'filedeck-version-note' );
				}
			}
		}
		$note.on( 'input', syncNoteRequired );
	} );
} )( jQuery );
