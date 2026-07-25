/**
 * FileDeck — Upload Documents screen.
 *
 * Drag-and-drop (or browse) one or many files; each is uploaded and turned
 * into a published document (title from filename), with inline title editing.
 * Uploads run sequentially to keep memory/PHP load predictable.
 */
( function () {
	'use strict';

	var cfg = window.filedeckUpload;
	if ( ! cfg ) {
		return;
	}
	var i18n = cfg.i18n || {};

	var zone   = document.getElementById( 'fdk-dropzone' );
	var input  = document.getElementById( 'fdk-up-input' );
	var browse = document.getElementById( 'fdk-up-browse' );
	var table  = document.getElementById( 'fdk-up-list' );
	var tbody  = table ? table.querySelector( 'tbody' ) : null;
	var catSel = document.getElementById( 'fdk-up-category' );
	var tagInp = document.getElementById( 'fdk-up-tags' );
	if ( ! zone || ! input || ! tbody ) {
		return;
	}

	var queue    = [];
	var working  = false;

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML;
	}

	function addFiles( fileList ) {
		var arr = Array.prototype.slice.call( fileList );
		if ( ! arr.length ) {
			return;
		}
		table.hidden = false;
		arr.forEach( function ( file ) {
			var tr = document.createElement( 'tr' );
			tr.innerHTML =
				'<td class="fdk-up-file">' + esc( file.name ) + '</td>' +
				'<td class="fdk-up-title">—</td>' +
				'<td class="fdk-up-status">' + esc( i18n.uploading || 'Uploading…' ) + '</td>' +
				'<td class="fdk-up-actions"></td>';
			tbody.appendChild( tr );
			queue.push( { file: file, row: tr } );
		} );
		pump();
	}

	function pump() {
		if ( working ) {
			return;
		}
		var job = queue.shift();
		if ( ! job ) {
			return;
		}
		working = true;
		upload( job, function () {
			working = false;
			pump();
		} );
	}

	function setStatus( row, text ) {
		var el = row.querySelector( '.fdk-up-status' );
		if ( el ) {
			el.textContent = text;
		}
	}

	function sprintf1( tpl, value ) {
		return String( tpl ).replace( /%d|%s/, value );
	}

	/**
	 * Pro: send a large file as a series of small requests.
	 *
	 * The single-request path is bounded by the server's post_max_size, so
	 * anything past one chunk goes through init -> chunk… -> finish instead.
	 * A failed chunk re-asks the server how much it actually holds and carries
	 * on from there, which is what makes a dropped connection resume rather
	 * than restart.
	 */
	function uploadChunked( job, done ) {
		var conf = cfg.chunked;
		var size = job.file.size;
		var id = null;
		var sent = 0;

		function fail( message ) {
			// Best-effort tidy-up so an abandoned session isn't left on disk
			// until the daily collector runs.
			if ( id ) {
				fetch( cfg.root + '/upload/abort?id=' + encodeURIComponent( id ), {
					method: 'POST',
					headers: { 'X-WP-Nonce': cfg.nonce },
					credentials: 'same-origin'
				} ).catch( function () {} );
			}
			renderError( job.row, message || i18n.failed || 'Upload failed' );
			done();
		}

		function progress() {
			var pct = size ? Math.floor( ( sent / size ) * 100 ) : 0;
			setStatus( job.row, sprintf1( i18n.progress || 'Uploading… %d%%', pct ) );
		}

		// Ask the server where it thinks we are, then continue from there.
		function resync() {
			return fetch( cfg.root + '/upload/status?id=' + encodeURIComponent( id ), {
				headers: { 'X-WP-Nonce': cfg.nonce },
				credentials: 'same-origin'
			} )
				.then( function ( r ) {
					return r.ok ? r.json() : null;
				} )
				.then( function ( data ) {
					if ( ! data ) {
						return false;
					}
					sent = parseInt( data.received, 10 ) || 0;
					return true;
				} )
				.catch( function () {
					return false;
				} );
		}

		function sendNext( attempt ) {
			if ( sent >= size ) {
				return finish();
			}
			var slice = job.file.slice( sent, Math.min( sent + conf.chunkSize, size ) );

			fetch(
				cfg.root + '/upload/chunk?id=' + encodeURIComponent( id ) + '&offset=' + sent,
				{
					method: 'POST',
					headers: {
						'X-WP-Nonce': cfg.nonce,
						// Keep WordPress from parsing the body as params — the
						// chunk is raw bytes, and id/offset ride the query string.
						'Content-Type': 'application/octet-stream'
					},
					body: slice,
					credentials: 'same-origin'
				}
			)
				.then( function ( r ) {
					return r.json().then( function ( data ) {
						return { status: r.status, ok: r.ok, data: data };
					} ).catch( function () {
						return { status: r.status, ok: r.ok, data: null };
					} );
				} )
				.then( function ( res ) {
					if ( res.ok && res.data ) {
						sent = parseInt( res.data.received, 10 );
						progress();
						return sendNext( 0 );
					}
					// The server disagrees about position: adopt its number.
					if ( 409 === res.status && res.data && typeof res.data.received !== 'undefined' ) {
						sent = parseInt( res.data.received, 10 ) || 0;
						return sendNext( 0 );
					}
					// 4xx other than a resync is a refusal, not a blip.
					if ( res.status >= 400 && res.status < 500 && 409 !== res.status ) {
						return fail( res.data && res.data.message ? res.data.message : null );
					}
					return retry( attempt );
				} )
				.catch( function () {
					return retry( attempt );
				} );
		}

		function retry( attempt ) {
			if ( attempt >= 3 ) {
				return fail();
			}
			setStatus( job.row, i18n.retrying || 'Connection lost — resuming…' );
			return new Promise( function ( resolve ) {
				setTimeout( resolve, 800 * ( attempt + 1 ) );
			} )
				.then( resync )
				.then( function () {
					return sendNext( attempt + 1 );
				} );
		}

		function finish() {
			setStatus( job.row, i18n.assembling || 'Assembling…' );
			return fetch( cfg.root + '/upload/finish', {
				method: 'POST',
				headers: {
					'X-WP-Nonce': cfg.nonce,
					'Content-Type': 'application/json'
				},
				body: JSON.stringify( {
					id: id,
					category: catSel ? catSel.value : '0',
					tags: tagInp ? tagInp.value : ''
				} ),
				credentials: 'same-origin'
			} )
				.then( function ( r ) {
					return r.json().then( function ( data ) {
						return { ok: r.ok, data: data };
					} );
				} )
				.then( function ( res ) {
					if ( res.ok && res.data && res.data.id ) {
						id = null; // Consumed by the server; nothing to abort.
						renderDone( job.row, res.data );
						done();
						return;
					}
					fail( res.data && res.data.message ? res.data.message : null );
				} )
				.catch( function () {
					fail();
				} );
		}

		// Refuse locally what the server would refuse anyway, so a long upload
		// doesn't run before being rejected.
		if ( conf.maxBytes && size > conf.maxBytes ) {
			renderError( job.row, sprintf1( i18n.tooBig || 'Larger than the %s limit for this site', conf.maxLabel ) );
			done();
			return;
		}

		fetch( cfg.root + '/upload/init', {
			method: 'POST',
			headers: {
				'X-WP-Nonce': cfg.nonce,
				'Content-Type': 'application/json'
			},
			body: JSON.stringify( { filename: job.file.name, size: size } ),
			credentials: 'same-origin'
		} )
			.then( function ( r ) {
				return r.json().then( function ( data ) {
					return { ok: r.ok, data: data };
				} );
			} )
			.then( function ( res ) {
				if ( ! res.ok || ! res.data || ! res.data.id ) {
					return fail( res.data && res.data.message ? res.data.message : null );
				}
				id = res.data.id;
				if ( res.data.chunk_size ) {
					conf = { chunkSize: res.data.chunk_size, maxBytes: conf.maxBytes, maxLabel: conf.maxLabel };
				}
				progress();
				return sendNext( 0 );
			} )
			.catch( function () {
				fail();
			} );
	}

	function upload( job, done ) {
		// Anything that fits in a single chunk keeps the simpler one-request
		// path; only genuinely large files pay for the extra round trips.
		if ( cfg.chunked && cfg.chunked.chunkSize && job.file.size > cfg.chunked.chunkSize ) {
			uploadChunked( job, done );
			return;
		}

		var fd = new FormData();
		fd.append( 'file', job.file );
		fd.append( 'category', catSel ? catSel.value : '0' );
		fd.append( 'tags', tagInp ? tagInp.value : '' );

		fetch( cfg.root + '/upload', {
			method: 'POST',
			headers: { 'X-WP-Nonce': cfg.nonce },
			body: fd,
			credentials: 'same-origin'
		} )
			.then( function ( r ) {
				return r.json().then( function ( data ) {
					return { ok: r.ok, data: data };
				} );
			} )
			.then( function ( res ) {
				if ( res.ok && res.data && res.data.id ) {
					renderDone( job.row, res.data );
				} else {
					renderError( job.row, res.data && res.data.message ? res.data.message : ( i18n.failed || 'Upload failed' ) );
				}
			} )
			.catch( function () {
				renderError( job.row, i18n.failed || 'Upload failed' );
			} )
			.then( done );
	}

	function renderDone( row, data ) {
		var status = row.querySelector( '.fdk-up-status' );
		status.textContent = i18n.done || 'Created';
		status.className = 'fdk-up-status is-done';

		// Inline-editable title.
		var titleCell = row.querySelector( '.fdk-up-title' );
		titleCell.innerHTML = '';
		var titleInput = document.createElement( 'input' );
		titleInput.type = 'text';
		titleInput.className = 'regular-text';
		titleInput.value = data.title || '';
		titleInput.addEventListener( 'change', function () {
			rename( data.id, titleInput.value, status );
		} );
		titleCell.appendChild( titleInput );

		var actions = row.querySelector( '.fdk-up-actions' );
		actions.innerHTML = '';
		if ( data.edit_url ) {
			var edit = document.createElement( 'a' );
			edit.href = data.edit_url;
			edit.className = 'button button-small';
			edit.target = '_blank';
			edit.rel = 'noopener';
			edit.textContent = i18n.edit || 'Edit';
			actions.appendChild( edit );
		}
	}

	function renderError( row, message ) {
		var status = row.querySelector( '.fdk-up-status' );
		status.textContent = message;
		status.className = 'fdk-up-status is-error';
		var titleCell = row.querySelector( '.fdk-up-title' );
		titleCell.textContent = '—';
	}

	function rename( id, title, statusEl ) {
		var prev = statusEl.textContent;
		statusEl.textContent = i18n.saving || 'Saving…';
		fetch( cfg.root + '/doc-rename', {
			method: 'POST',
			headers: {
				'X-WP-Nonce': cfg.nonce,
				'Content-Type': 'application/json'
			},
			body: JSON.stringify( { id: id, title: title } ),
			credentials: 'same-origin'
		} )
			.then( function ( r ) { return r.ok; } )
			.then( function ( ok ) {
				statusEl.textContent = ok ? ( i18n.saved || 'Saved' ) : prev;
				statusEl.className = 'fdk-up-status ' + ( ok ? 'is-done' : 'is-error' );
			} )
			.catch( function () {
				statusEl.textContent = prev;
			} );
	}

	// --- wiring ---
	browse && browse.addEventListener( 'click', function () { input.click(); } );
	input.addEventListener( 'change', function () {
		addFiles( input.files );
		input.value = '';
	} );

	zone.addEventListener( 'click', function ( e ) {
		if ( e.target === browse ) { return; }
		input.click();
	} );
	zone.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Enter' || e.key === ' ' ) {
			e.preventDefault();
			input.click();
		}
	} );

	[ 'dragenter', 'dragover' ].forEach( function ( ev ) {
		zone.addEventListener( ev, function ( e ) {
			e.preventDefault();
			e.stopPropagation();
			zone.classList.add( 'is-dragover' );
		} );
	} );
	[ 'dragleave', 'dragend', 'drop' ].forEach( function ( ev ) {
		zone.addEventListener( ev, function ( e ) {
			e.preventDefault();
			e.stopPropagation();
			zone.classList.remove( 'is-dragover' );
		} );
	} );
	zone.addEventListener( 'drop', function ( e ) {
		if ( e.dataTransfer && e.dataTransfer.files ) {
			addFiles( e.dataTransfer.files );
		}
	} );
} )();
