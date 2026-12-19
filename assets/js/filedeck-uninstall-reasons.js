/**
 * FileDeck — the "It's not what I was looking for" pick-list in the Freemius
 * deactivation form (Plugins screen only).
 *
 * The buttons come from filedeck_uninstall_looking_for_html(). A click marks
 * one pick and shows its answer when FileDeck does that thing. As the form is
 * sent, the pick goes into the reason's text box as "[code]", ahead of
 * anything typed there: the SDK sends only that box (reason_info), so the box
 * is the one way to carry the pick to Freemius.
 *
 * The SDK's own Deactivate handler is jQuery-delegated and runs as the click
 * bubbles, so the listener here runs in the capture phase, before it, and the
 * SDK reads the box with the pick already in it.
 */
( function () {
	'use strict';

	// Freemius::REASON_NOT_WHAT_I_WAS_LOOKING_FOR.
	var REASON_ID = '13';

	function picksIn( modal ) {
		return modal ? modal.querySelector( '[data-filedeck-reason-picks]' ) : null;
	}

	function select( picks, code ) {
		picks.dataset.filedeckSelected = code;
		picks.querySelectorAll( '[data-filedeck-pick]' ).forEach( function ( btn ) {
			var on = btn.getAttribute( 'data-filedeck-pick' ) === code;
			btn.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			btn.classList.toggle( 'button-primary', on );
		} );
		picks.querySelectorAll( '[data-filedeck-answer]' ).forEach( function ( p ) {
			p.hidden = p.getAttribute( 'data-filedeck-answer' ) !== code;
		} );

		var reason = picks.closest( 'li' );
		var box = reason ? reason.querySelector( '.reason-input textarea, .reason-input input' ) : null;
		if ( 'other' === code && box ) {
			box.focus();
		}

		// A pick is an answer: give Deactivate the primary look the SDK keeps
		// back while a reason with a box is still empty.
		var modal = picks.closest( '.fs-modal' );
		var deactivate = modal ? modal.querySelector( '.button-deactivate' ) : null;
		if ( deactivate ) {
			deactivate.classList.remove( 'button-secondary' );
			deactivate.classList.add( 'button-primary' );
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '[data-filedeck-pick]' ) : null;
		if ( ! btn ) {
			return;
		}
		var picks = btn.closest( '[data-filedeck-reason-picks]' );
		if ( picks ) {
			e.preventDefault();
			select( picks, btn.getAttribute( 'data-filedeck-pick' ) );
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest ? e.target.closest( '.fs-modal-footer .button-deactivate' ) : null;
		if ( ! button || ! button.classList.contains( 'allow-deactivate' ) ) {
			return;
		}
		var modal = button.closest( '.fs-modal' );
		var picks = picksIn( modal );
		var radio = modal ? modal.querySelector( 'input[type="radio"][name="selected-reason"]:checked' ) : null;
		if ( ! picks || ! radio || radio.value !== REASON_ID || ! picks.dataset.filedeckSelected ) {
			return;
		}
		var reason = radio.closest( 'li' );
		var box = reason ? reason.querySelector( '.reason-input textarea, .reason-input input' ) : null;
		if ( ! box ) {
			return;
		}
		// Idempotent: a second click must not stack a second code.
		var typed = box.value.replace( /^\[[a-z-]+\]\s*/, '' ).trim();
		box.value = ( '[' + picks.dataset.filedeckSelected + '] ' + typed ).trim();
	}, true );
}() );
