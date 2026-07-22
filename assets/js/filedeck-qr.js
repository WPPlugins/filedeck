/**
 * FileDeck QR rendering.
 *
 * Renders any `.fdk-qr[data-url]` element into a QR code using the bundled
 * qrcode-generator library (no external requests — good for offline/print and
 * for the "documents never leave your site" promise). An optional
 * `data-download` element also gets a "download PNG" button for printing on
 * noticeboards/posters.
 */
( function () {
	'use strict';

	if ( typeof qrcode === 'undefined' ) {
		return;
	}

	function build( el ) {
		var url = el.getAttribute( 'data-url' );
		if ( ! url ) {
			return;
		}
		var qr = qrcode( 0, 'M' ); // type 0 = auto-size, medium error correction.
		qr.addData( url );
		qr.make();

		var holder = document.createElement( 'div' );
		holder.className = 'fdk-qr-img';
		holder.innerHTML = qr.createImgTag( 6, 4 );
		var img = holder.querySelector( 'img' );
		if ( img ) {
			img.alt = el.getAttribute( 'data-label' ) || 'QR code';
			img.style.width = '100%';
			img.style.maxWidth = ( el.getAttribute( 'data-size' ) || '180' ) + 'px';
			img.style.height = 'auto';
			img.style.imageRendering = 'pixelated';
		}
		el.appendChild( holder );

		if ( el.hasAttribute( 'data-download' ) ) {
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'button fdk-qr-dl';
			btn.textContent = el.getAttribute( 'data-download' ) || 'Download PNG';
			btn.addEventListener( 'click', function () {
				downloadPng( qr, ( el.getAttribute( 'data-filename' ) || 'filedeck-qr' ) + '.png' );
			} );
			el.appendChild( document.createElement( 'br' ) );
			el.appendChild( btn );
		}
	}

	function downloadPng( qr, filename ) {
		var count = qr.getModuleCount();
		var cell = 12;
		var margin = 4;
		var size = ( count + margin * 2 ) * cell;
		var canvas = document.createElement( 'canvas' );
		canvas.width = size;
		canvas.height = size;
		var ctx = canvas.getContext( '2d' );
		ctx.fillStyle = '#fff';
		ctx.fillRect( 0, 0, size, size );
		ctx.fillStyle = '#000';
		for ( var r = 0; r < count; r++ ) {
			for ( var c = 0; c < count; c++ ) {
				if ( qr.isDark( r, c ) ) {
					ctx.fillRect( ( c + margin ) * cell, ( r + margin ) * cell, cell, cell );
				}
			}
		}
		canvas.toBlob( function ( blob ) {
			var a = document.createElement( 'a' );
			a.href = URL.createObjectURL( blob );
			a.download = filename;
			document.body.appendChild( a );
			a.click();
			document.body.removeChild( a );
			setTimeout( function () {
				URL.revokeObjectURL( a.href );
			}, 1000 );
		} );
	}

	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( '.fdk-qr[data-url]' ), build );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
