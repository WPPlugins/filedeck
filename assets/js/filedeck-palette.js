/**
 * FileDeck command palette (⌘K / Ctrl-K).
 *
 * A site-wide overlay that searches the document library as you type and
 * navigates to a result on Enter. No dependencies, no jQuery. Styles and the
 * overlay DOM are built lazily on first open so the always-loaded cost is just
 * a keydown listener.
 */
( function () {
	'use strict';

	var cfg = window.filedeckPalette || {};
	if ( ! cfg.url || 'string' !== typeof cfg.url ) {
		return;
	}

	// http(s) only, resolved the way the browser resolves it, or '' (the same
	// rule as filedeck.js's safeUrl()): a result's URL comes out of a
	// response, and it is where the visitor is sent.
	function safeUrl( value ) {
		if ( 'string' !== typeof value || '' === value || 'function' !== typeof URL ) {
			return '';
		}
		var parsed;
		try {
			parsed = new URL( value, document.baseURI );
		} catch ( e ) {
			return '';
		}
		return ( 'https:' === parsed.protocol || 'http:' === parsed.protocol ) ? parsed.href : '';
	}

	var built = false;
	var overlay, input, list, status;
	var items = [];
	var active = -1;
	var timer = null;
	var lastReq = 0;

	function injectStyles() {
		var css =
			'.fdk-pal-overlay{position:fixed;inset:0;z-index:100000;display:flex;align-items:flex-start;justify-content:center;padding-top:12vh;background:rgba(15,23,42,.45);opacity:0;transition:opacity .12s}' +
			'.fdk-pal-overlay.is-open{opacity:1}' +
			'.fdk-pal{width:min(560px,92vw);background:#fff;border-radius:12px;box-shadow:0 20px 60px rgba(15,23,42,.35);overflow:hidden;font-family:inherit}' +
			'.fdk-pal input{width:100%;box-sizing:border-box;border:0;border-bottom:1px solid #e2e8f0;padding:16px 18px;font-size:16px;outline:none;color:#0f172a}' +
			'.fdk-pal-list{max-height:52vh;overflow:auto;margin:0;padding:6px;list-style:none}' +
			'.fdk-pal-list li{padding:10px 12px;border-radius:8px;cursor:pointer;display:flex;justify-content:space-between;gap:12px;align-items:center;color:#0f172a}' +
			'.fdk-pal-list li[aria-selected="true"]{background:#eef2ff}' +
			'.fdk-pal-list li .fdk-pal-t{font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
			'.fdk-pal-list li .fdk-pal-m{color:#64748b;font-size:12px;flex:0 0 auto}' +
			'.fdk-pal-status{padding:14px 18px;color:#64748b;font-size:14px}' +
			'@media(prefers-color-scheme:dark){.fdk-pal{background:#0f172a}.fdk-pal input{color:#f1f5f9;border-color:#1e293b;background:#0f172a}.fdk-pal-list li{color:#f1f5f9}.fdk-pal-list li[aria-selected="true"]{background:#1e293b}}';
		var s = document.createElement( 'style' );
		s.textContent = css;
		document.head.appendChild( s );
	}

	function build() {
		injectStyles();
		overlay = document.createElement( 'div' );
		overlay.className = 'fdk-pal-overlay';
		overlay.innerHTML =
			'<div class="fdk-pal" role="dialog" aria-modal="true">' +
			'<input type="text" autocomplete="off" spellcheck="false" />' +
			'<ul class="fdk-pal-list" role="listbox"></ul>' +
			'<div class="fdk-pal-status"></div>' +
			'</div>';
		document.body.appendChild( overlay );
		input = overlay.querySelector( 'input' );
		// Set via the DOM, not interpolated into the innerHTML above, so a
		// hostile translation of a label or the placeholder can't break out of
		// the attribute and inject markup.
		var label = cfg.label || 'Search documents';
		overlay.querySelector( '.fdk-pal' ).setAttribute( 'aria-label', label );
		input.setAttribute( 'aria-label', label );
		input.placeholder = cfg.placeholder || 'Search documents…';
		list = overlay.querySelector( '.fdk-pal-list' );
		status = overlay.querySelector( '.fdk-pal-status' );

		overlay.addEventListener( 'click', function ( e ) {
			if ( e.target === overlay ) {
				close();
			}
		} );
		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( search, 140 );
		} );
		input.addEventListener( 'keydown', onKey );
		built = true;
	}

	function open() {
		if ( ! built ) {
			build();
		}
		overlay.style.display = 'flex';
		// Force reflow so the transition runs.
		void overlay.offsetWidth;
		overlay.classList.add( 'is-open' );
		input.value = '';
		render( [] );
		status.textContent = cfg.hint || 'Type to search your documents.';
		input.focus();
	}

	function close() {
		if ( ! built ) {
			return;
		}
		overlay.classList.remove( 'is-open' );
		setTimeout( function () {
			overlay.style.display = 'none';
		}, 120 );
	}

	function isOpen() {
		return built && overlay.classList.contains( 'is-open' );
	}

	function search() {
		var q = input.value.trim();
		if ( q.length < 2 ) {
			render( [] );
			status.textContent = cfg.hint || 'Type to search your documents.';
			return;
		}
		status.textContent = cfg.searching || 'Searching…';
		var reqId = ++lastReq;
		var url = cfg.url + ( cfg.url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'q=' + encodeURIComponent( q );
		fetch( url, { headers: { Accept: 'application/json' } } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( data ) {
				if ( reqId !== lastReq ) {
					return; // A newer keystroke superseded this response.
				}
				render( ( data && data.results ) || [] );
			} )
			.catch( function () {
				if ( reqId === lastReq ) {
					status.textContent = cfg.unavailable || 'Search is unavailable right now.';
				}
			} );
	}

	function render( results ) {
		items = results;
		active = results.length ? 0 : -1;
		list.innerHTML = '';
		if ( ! results.length ) {
			if ( input.value.trim().length >= 2 ) {
				status.textContent = cfg.noResults || 'No matching documents.';
			}
			return;
		}
		status.textContent = '';
		results.forEach( function ( r, i ) {
			var li = document.createElement( 'li' );
			li.setAttribute( 'role', 'option' );
			li.setAttribute( 'aria-selected', i === active ? 'true' : 'false' );
			var meta = [ r.cat, r.type ].filter( Boolean ).join( ' · ' );
			var t = document.createElement( 'span' );
			t.className = 'fdk-pal-t';
			t.textContent = r.title;
			var m = document.createElement( 'span' );
			m.className = 'fdk-pal-m';
			m.textContent = meta;
			li.appendChild( t );
			li.appendChild( m );
			li.addEventListener( 'click', function () {
				go( i );
			} );
			li.addEventListener( 'mousemove', function () {
				setActive( i );
			} );
			list.appendChild( li );
		} );
	}

	function setActive( i ) {
		active = i;
		Array.prototype.forEach.call( list.children, function ( li, idx ) {
			li.setAttribute( 'aria-selected', idx === i ? 'true' : 'false' );
		} );
	}

	function go( i ) {
		var to = items[ i ] ? safeUrl( items[ i ].url ) : '';
		if ( to ) {
			window.location.href = to;
		}
	}

	function onKey( e ) {
		if ( e.key === 'Escape' ) {
			close();
		} else if ( e.key === 'ArrowDown' ) {
			e.preventDefault();
			if ( items.length ) {
				setActive( ( active + 1 ) % items.length );
				scrollActive();
			}
		} else if ( e.key === 'ArrowUp' ) {
			e.preventDefault();
			if ( items.length ) {
				setActive( ( active - 1 + items.length ) % items.length );
				scrollActive();
			}
		} else if ( e.key === 'Enter' ) {
			e.preventDefault();
			if ( active >= 0 ) {
				go( active );
			}
		}
	}

	function scrollActive() {
		var el = list.children[ active ];
		if ( el && el.scrollIntoView ) {
			el.scrollIntoView( { block: 'nearest' } );
		}
	}

	document.addEventListener( 'keydown', function ( e ) {
		if ( ( e.metaKey || e.ctrlKey ) && ( e.key === 'k' || e.key === 'K' ) ) {
			e.preventDefault();
			isOpen() ? close() : open();
		}
	} );
} )();
