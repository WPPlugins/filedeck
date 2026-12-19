/**
 * "Request an accessible version" on a document page: sends the form in
 * place instead of leaving the page (FileDeck_Format_Requests).
 *
 * Progressive enhancement only. The form is a plain POST to admin-post.php
 * and works without this file; here the same fields go to the REST route and
 * the answer is written into the form's live region.
 *
 * Where the request goes comes from PHP (filedeckFormatRequest.url), never
 * from the markup: the form sits under the document's Author-written content,
 * where kses keeps any class an Author writes, so a look-alike form must not
 * be able to send a visitor's name and email anywhere else.
 */
( function () {
	'use strict';

	var cfg = window.filedeckFormatRequest || {};

	function t( key, fallback ) {
		return ( cfg.i18n && cfg.i18n[ key ] ) || fallback;
	}

	function say( msg, text, kind ) {
		if ( ! msg ) {
			return;
		}
		msg.classList.remove( 'is-error', 'is-success' );
		if ( kind ) {
			msg.classList.add( kind );
		}
		msg.textContent = text;
	}

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( ! form || ! form.classList || ! form.classList.contains( 'fdk-format-request-form' ) ) {
			return;
		}
		// Without these the plain POST goes ahead, which works too.
		if ( ! cfg.url || ! window.fetch || ! window.FormData || ! window.URLSearchParams ) {
			return;
		}
		e.preventDefault();

		var box = form.closest( '.fdk-format-request' );
		var msg = box ? box.querySelector( '.fdk-format-request-msg' ) : null;
		var btn = form.querySelector( '[type="submit"]' );
		if ( btn && btn.disabled ) {
			return;
		}
		if ( btn ) {
			btn.disabled = true;
		}
		say( msg, t( 'sending', 'Sending…' ), '' );

		var headers = { Accept: 'application/json' };
		if ( cfg.restNonce ) {
			headers[ 'X-WP-Nonce' ] = cfg.restNonce;
		}

		fetch( cfg.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers,
			body: new URLSearchParams( new FormData( form ) ),
		} )
			.then( function ( res ) {
				return res.json().then(
					function ( body ) {
						return { ok: res.ok, body: body || {} };
					},
					function () {
						return { ok: false, body: {} };
					}
				);
			} )
			.then( function ( r ) {
				if ( r.ok && r.body.ok ) {
					say( msg, r.body.message || t( 'sent', 'Thank you. Your request has been sent.' ), 'is-success' );
					form.hidden = true;
					// The form (and the focused button) just went away: move
					// focus to the confirmation so nobody is left on nothing.
					if ( msg ) {
						msg.focus();
					}
					return;
				}
				say( msg, r.body.message || t( 'failed', 'Your request could not be sent. Please try again.' ), 'is-error' );
				if ( btn ) {
					btn.disabled = false;
				}
			} )
			.catch( function () {
				say( msg, t( 'failed', 'Your request could not be sent. Please try again.' ), 'is-error' );
				if ( btn ) {
					btn.disabled = false;
				}
			} );
	} );
} )();
