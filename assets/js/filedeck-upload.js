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

	function upload( job, done ) {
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
