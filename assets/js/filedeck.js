/**
 * FileDeck frontend: instant search, sort, filters, pagination/load-more,
 * preview lightbox, lead capture, multi-select zip download.
 * Vanilla JS, no dependencies.
 */
( function () {
	'use strict';

	// A history entry's state, keeping whatever another script already put
	// there. WordPress 7.2's Interactivity API (loaded by core blocks such as
	// Navigation and Search) stamps its id into history.state and reloads the
	// page on Back to any entry that lacks it, so an entry written with only
	// our own keys would turn every in-place step into a full reload.
	function historyState( own ) {
		var out = {};
		var key;
		var current = window.history.state;
		if ( current && 'object' === typeof current ) {
			for ( key in current ) {
				if ( Object.prototype.hasOwnProperty.call( current, key ) ) {
					out[ key ] = current[ key ];
				}
			}
		}
		for ( key in own || {} ) {
			if ( Object.prototype.hasOwnProperty.call( own, key ) ) {
				out[ key ] = own[ key ];
			}
		}
		return out;
	}

	function param( name ) {
		var m = new RegExp( '[?&]' + name + '=([^&]*)' ).exec( window.location.search );
		return m ? decodeURIComponent( m[ 1 ].replace( /\+/g, ' ' ) ) : '';
	}

	// Case- and accent-insensitive matching (É → e). Both sides of a search
	// go through this one function, the query AND the index text (the server
	// sends the index unfolded), so they cannot fold differently. They used
	// to: the index was folded by WordPress's remove_accents(), which follows
	// the site language, and the query only lost its combining marks — so on
	// a Danish site "Bestyrelsesmøde" was indexed as "bestyrelsesmoede" and a
	// search for "møde" never matched it.
	//
	// The letters NFD leaves whole (ø, æ, ß) and the ones a language spells
	// out (Danish ø → oe, German ü → ue) come from the server as
	// filedeckL10n.fold: remove_accents() in this site's language, which is
	// how server-mode search folds too. A page printed without the map still
	// folds both sides alike, just without those letters.
	function fold( s ) {
		var map = ( window.filedeckL10n && window.filedeckL10n.fold ) || {};
		var nf = !! String.prototype.normalize;
		s = String( s );
		// NFC first, so a decomposed ü (u + ¨, as file names from a Mac often
		// arrive) meets the map as the one letter it is.
		s = ( nf ? s.normalize( 'NFC' ) : s ).toLowerCase().replace( /[\u0080-\uffff]/g, function ( ch ) {
			return 'string' === typeof map[ ch ] ? map[ ch ] : ch;
		} );
		return nf ? s.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ) : s;
	}

	// The search grammar, the twin of FileDeck_Search_Syntax::parse() — the
	// two must parse alike, or the inline library and server mode would
	// disagree about one query. Every word is required, in any order; "quoted
	// words" must appear together; OR (in capitals) between two terms accepts
	// either; AND changes nothing. Returns AND-groups of folded alternatives.
	var MAX_GROUPS = 12;
	var MAX_ALTERNATIVES = 8;
	function parseQuery( raw ) {
		var groups = [];
		var orNext = false;
		var re = /"([^"]*)"?|([^\s"]+)/g;
		var m;
		raw = String( raw || '' ).replace( /[\u201c\u201d\u201e\u00ab\u00bb]/g, '"' );
		while ( ( m = re.exec( raw ) ) ) {
			var text;
			if ( m[ 2 ] ) {
				if ( m[ 2 ] === 'OR' ) {
					orNext = groups.length > 0;
					continue;
				}
				if ( m[ 2 ] === 'AND' ) {
					continue;
				}
				text = m[ 2 ];
			} else {
				text = String( m[ 1 ] || '' ).replace( /\s+/g, ' ' ).trim();
			}
			text = fold( text );
			if ( ! text ) {
				orNext = false;
				continue;
			}
			if ( orNext && groups.length ) {
				if ( groups[ groups.length - 1 ].length < MAX_ALTERNATIVES ) {
					groups[ groups.length - 1 ].push( text );
				}
			} else if ( groups.length < MAX_GROUPS ) {
				groups.push( [ text ] );
			}
			orNext = false;
		}
		return groups;
	}

	// Whether folded text satisfies parsed groups: each group needs one of its
	// alternatives somewhere in the text.
	function queryMatches( text, groups ) {
		for ( var g = 0; g < groups.length; g++ ) {
			var hit = false;
			for ( var a = 0; a < groups[ g ].length; a++ ) {
				if ( text.indexOf( groups[ g ][ a ] ) !== -1 ) {
					hit = true;
					break;
				}
			}
			if ( ! hit ) {
				return false;
			}
		}
		return true;
	}

	// A localized string with an English fallback. filedeckL10n is printed by
	// wp_localize_script, but a page cached from before a key existed will not
	// carry it.
	function l10nText( key, fallback ) {
		var strings = window.filedeckL10n || {};
		return strings[ key ] || fallback;
	}

	// ---- URLs from markup -------------------------------------------------
	//
	// Nothing in the page's markup is a trusted source of a URL. kses keeps
	// every data-* attribute an Author or Contributor writes and never checks
	// the scheme of one, so a post can carry an element that looks exactly
	// like a library root, a preview button or an embed, with "javascript:…"
	// where a document's address should be — and a document's own content
	// renders INSIDE a real library's rows. This script initialises every
	// .filedeck on the page, so it cannot tell those apart from ours. Three
	// rules follow, and every sink below goes through one of them:
	//
	//  - A URL about to be loaded (a src) or visited (an href, a navigation)
	//    passes safeUrl() first, whether it came off an element or out of a
	//    response.
	//  - A URL about to be framed passes frameUrl(), which also keeps it off
	//    the parts of this site that are not documents, and a frame this
	//    script makes is shown only once guardFrame() has seen where it
	//    actually landed.
	//  - A request goes to an address PHP printed beside this script
	//    (routeFor()), never to one read off an element.

	// http(s) only, resolved the way the browser itself would resolve it, or
	// '' when the value may not be used. Any origin is fine — offloaded
	// uploads are served from a CDN, previews from Microsoft's and Google's
	// viewers — what is refused is a scheme that runs code or carries its own
	// document (javascript:, data:, vbscript:). The RESOLVED href is what
	// comes back, so a sink receives exactly the URL that was checked, never
	// a string the browser might read differently.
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

	// Whether `parsed` (with `tail` = its path + query) lies under one base
	// URL on the same host. On Plain permalinks a base is the site root with
	// ?rest_route=/filedeck/v1/, and the URLs PHP builds with add_query_arg()
	// carry that route re-encoded (%2Ffiledeck%2Fv1%2F…), so a raw string
	// prefix never matches: the route is compared decoded instead, every
	// rest_route value the URL carries (PHP keeps the last, this reads the
	// first), with no "..", no backslash.
	//
	// PHP reads query keys differently from URLSearchParams: it drops leading
	// spaces, turns ' ', '.' and '[' in a key into '_' and cuts a key at a
	// NUL byte, so
	// rest.route=, rest%20route= or rest_route%00x= each reach WordPress as
	// rest_route while this reads another key. An empty one there sends the
	// request to the theme instead of the REST API (a search page, a
	// preview). So a URL carrying any key PHP would read as rest_route, other
	// than rest_route itself, is refused outright, and a path-prefix base
	// refuses one carrying rest_route at all ($_GET outranks the rewrite).
	function onBase( parsed, tail, base ) {
		if ( base.host !== parsed.host ) {
			return false;
		}
		var keys = [];
		parsed.searchParams.forEach( function ( value, key ) {
			keys.push( key );
		} );
		var aliasesRoute = false;
		var namesRoute = false;
		for ( var k = 0; k < keys.length; k++ ) {
			var phpKey = keys[ k ].split( String.fromCharCode( 0 ) )[ 0 ].replace( /^ +/, '' );
			if ( /^rest[ ._\[]route/.test( phpKey ) ) {
				namesRoute = true;
				if ( 'rest_route' !== keys[ k ] ) {
					aliasesRoute = true;
				}
			}
		}
		if ( aliasesRoute ) {
			return false;
		}
		var baseRoute = base.searchParams.get( 'rest_route' );
		if ( baseRoute ) {
			var routes = parsed.searchParams.getAll( 'rest_route' );
			if ( parsed.pathname !== base.pathname || ! routes.length || '/' === baseRoute ) {
				return false;
			}
			for ( var r = 0; r < routes.length; r++ ) {
				if ( 0 !== routes[ r ].indexOf( baseRoute ) || /\.\.|\\/.test( routes[ r ] ) ) {
					return false;
				}
			}
			return true;
		}
		if ( namesRoute ) {
			return false;
		}
		var prefix = base.pathname + base.search;
		// A base of the site's root would admit all of it.
		return '/' !== prefix && 0 === tail.indexOf( prefix );
	}

	// Whether `parsed`, a URL on this page's own origin, is somewhere this
	// site serves the files a library shows.
	//
	// WordPress lets the site's own pages frame wp-admin and the login screen
	// (X-Frame-Options: SAMEORIGIN), so a frame whose address markup can
	// choose, landing anywhere on this origin, could be laid unseen over the
	// next click of whoever is signed in. On this origin a frame therefore
	// goes only where the files are — the uploads directory and FileDeck's
	// own routes (filedeckL10n.frameBases, from
	// FileDeck_Assets::frame_bases()) — and the host, not the scheme, is what
	// is compared, since the two can disagree about https. A path with an
	// encoded slash or backslash is refused outright: some servers decode one
	// before resolving "..", which would walk out of either place while the
	// URL still read as inside it.
	function filesOnSite( parsed ) {
		if ( /%(2f|5c)/i.test( parsed.pathname ) ) {
			return false;
		}
		var bases = window.filedeckL10n && window.filedeckL10n.frameBases;
		var tail = parsed.pathname + parsed.search;
		if ( Array.isArray( bases ) ) {
			for ( var i = 0; i < bases.length; i++ ) {
				var base = safeUrl( bases[ i ] );
				if ( ! base ) {
					continue;
				}
				base = new URL( base );
				if ( onBase( parsed, tail, base ) ) {
					return true;
				}
			}
		}
		return false;
	}

	// A URL this page may put in an iframe, or '': safeUrl()'s rule, and on
	// this origin filesOnSite()'s. A URL on another origin is let through
	// here, but that only covers where a frame STARTS — see guardFrame().
	function frameUrl( value ) {
		var url = safeUrl( value );
		if ( ! url ) {
			return '';
		}
		var parsed = new URL( url );
		return ( parsed.origin !== window.location.origin || filesOnSite( parsed ) ) ? url : '';
	}

	// Keep `frame` (just appended, its src through frameUrl()) hidden until
	// the document it actually landed on has been looked at, and take it
	// away if that is somewhere on this origin filesOnSite() refuses; then
	// `refused` runs.
	//
	// frameUrl() only sees where a frame starts. A redirect decides where it
	// ends — another site's, or FileDeck's own download route for a
	// document whose "file" is a link, which an Author can point anywhere —
	// and a page in the frame can navigate itself later. A document on
	// another origin cannot be read from here (contentDocument is null),
	// and that is the answer: it cannot be this site's admin. One on this
	// origin can, so its address is checked like the URL was. Until a
	// document lands the frame holds the blank one it was created with, and
	// a hidden frame takes no clicks. The check repeats while the frame is
	// on the page, so a later navigation is caught as it lands.
	function guardFrame( frame, refused ) {
		var shown = false;
		var timer = 0;
		function check() {
			if ( ! frame.isConnected ) {
				window.clearInterval( timer );
				return;
			}
			var doc = null;
			try {
				doc = frame.contentDocument;
			} catch ( e ) {
				doc = null;
			}
			var landed = null;
			if ( doc ) {
				if ( 'about:blank' === doc.URL ) {
					return; // Nothing has landed yet.
				}
				try {
					landed = new URL( doc.URL );
				} catch ( e ) {
					landed = null;
				}
			}
			if ( ! doc || ( landed && landed.origin === window.location.origin && filesOnSite( landed ) ) ) {
				if ( ! shown ) {
					shown = true;
					frame.style.visibility = '';
				}
				return;
			}
			window.clearInterval( timer );
			frame.parentNode.removeChild( frame );
			if ( refused ) {
				refused();
			}
		}
		frame.style.visibility = 'hidden';
		frame.addEventListener( 'load', check );
		timer = window.setInterval( check, 100 );
	}

	// The route behind each name routeFor() is asked for, as
	// FileDeck_Assets::endpoints() maps them — used only for a page cached
	// before that map was printed (see restRoot()).
	var ROUTE_SLUGS = {
		library: 'library',
		search: 'search',
		semantic: 'semantic',
		zip: 'zip',
		lead: 'lead',
		terms: 'terms',
		botgate: 'botcheck',
		formgate: 'formgate',
		listgate: 'listgate'
	};

	// This site's REST root, from the discovery link WordPress prints in
	// <head> (rest_output_link_wp_head), or ''. A page cached before PHP
	// printed filedeckL10n.endpoints can still be served this script, and
	// its library would otherwise lose paging, search and every gate until
	// the cache is purged. <head> is out of reach of anything a post's
	// author writes (kses allows no <link>), so this is still an address the
	// site gave, never one a root chose. A theme that removes the link
	// leaves such a page failing closed, as before.
	function restRoot() {
		var link;
		try {
			link = document.querySelector( 'head > link[rel="https://api.w.org/"]' );
		} catch ( e ) {
			return '';
		}
		var href = link ? safeUrl( link.getAttribute( 'href' ) ) : '';
		return '/' === href.slice( -1 ) ? href : '';
	}

	// Where a library root's requests for `name` go (library, search, lead, …).
	//
	// The root's data-*-url attribute says whether it uses that route at all:
	// absent, and this is '' and the feature stays off. What it never decides
	// is the address: that is this site's route, from the map
	// FileDeck_Assets::endpoints() prints. The one exception is a multisite
	// shared library, whose search, pages and gates answer on the site it
	// belongs to: its root may name that site's route, but only one PHP
	// recorded as it rendered (filedeckL10n.sharedEndpoints). Anything else
	// an element names is ignored in favour of this site's own route.
	//
	// A page with no map at all (cached before it existed) gets the same
	// route from restRoot(); '' when that is missing too, and each caller's
	// own failure path covers it.
	function routeFor( root, attr, name ) {
		var named = root.getAttribute( attr );
		if ( ! named ) {
			return '';
		}
		var l10n = window.filedeckL10n;
		var shared = l10n && l10n.sharedEndpoints;
		var wanted = safeUrl( named );
		if ( wanted && Array.isArray( shared ) ) {
			for ( var i = 0; i < shared.length; i++ ) {
				if ( shared[ i ] && wanted === safeUrl( shared[ i ][ name ] ) ) {
					return wanted;
				}
			}
		}
		var own = l10n && l10n.endpoints;
		if ( own && 'object' === typeof own ) {
			own = own[ name ];
			return 'string' === typeof own ? own : '';
		}
		var rest = restRoot();
		var slug = Object.prototype.hasOwnProperty.call( ROUTE_SLUGS, name ) ? ROUTE_SLUGS[ name ] : '';
		return rest && slug ? rest + 'filedeck/v1/' + slug : '';
	}

	// Pages either side of the current one that stay visible. Everything
	// outside the window collapses into an ellipsis, so the row's width is
	// bounded however large the library gets.
	var PAGE_WINDOW = 2;

	function pageButton( n, current ) {
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		// Text only, never a child element: the delegated click handler reads
		// classList and data-page off e.target, so a nested span would arrive
		// as the target instead of the button and the click would be dropped.
		btn.textContent = String( n );
		btn.className = n === current ? 'fdk-page is-active' : 'fdk-page';
		btn.setAttribute( 'data-page', String( n ) );
		btn.setAttribute( 'aria-label', l10nText( 'pageN', 'Page %d' ).replace( '%d', n ) );
		if ( n === current ) {
			btn.setAttribute( 'aria-current', 'page' );
		}
		return btn;
	}

	function stepButton( key, fallback, target, disabled ) {
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'fdk-page fdk-page-step';
		btn.textContent = l10nText( key, fallback );
		// Clamped even when disabled: a disabled button cannot be clicked, but
		// page 0 / page N+1 has no business existing in the markup either.
		btn.setAttribute( 'data-page', String( target ) );
		btn.disabled = !! disabled;
		return btn;
	}

	function pageGap() {
		var span = document.createElement( 'span' );
		// Deliberately NOT .fdk-page: the delegated handler keys off that class,
		// and a gap is not a destination.
		span.className = 'fdk-page-gap';
		span.textContent = '\u2026';
		return span;
	}

	function initLibrary( root, fdkIdx ) {
		// URL share-state is per instance: the first library on a page keeps
		// the legacy global names (filedeck_s, filedeck_cat, …) so existing
		// bookmarked/shared links keep working, and every later instance
		// suffixes _i<position> — a page of seven per-section libraries no
		// longer cross-contaminates its Copy links, and a shared link restores
		// only the instance it came from. Position is the only stable key:
		// root ids are regenerated per render.
		var pkey = function ( name ) {
			return fdkIdx ? name + '_i' + fdkIdx : name;
		};

		// "title:asc,date:desc" -> [ { key, dir } ]. Unknown directions default
		// to ascending; the keys themselves are validated by the server (server
		// mode) or simply match no column (inline mode), so a hand-edited URL
		// degrades to no sort rather than an error.
		function sortParam( name ) {
			return listParam( name ).map( function ( part ) {
				var bits = part.split( ':' );
				return { key: bits[0], dir: 'desc' === bits[1] ? 'desc' : 'asc' };
			} ).filter( function ( s0 ) {
				return !! s0.key;
			} ).filter( function ( s0, i, all ) {
				// Same one-meta-key rule as updateSorts, applied to a URL that
				// may have been hand-written or copied from a larger library.
				return ! isMetaSort( s0.key ) || i === all.findIndex( function ( o ) {
					return isMetaSort( o.key );
				} );
			} ).slice( 0, MAX_SORTS );
		}

		function sortString() {
			return state.sorts.map( function ( s0 ) {
				return s0.key + ':' + s0.dir;
			} ).join( ',' );
		}

		// Do `have` and `want` share at least one value? This is the OR half of
		// the filter semantics: several values inside ONE filter match either,
		// while separate filters still AND together.
		function anyOf( have, want ) {
			if ( ! have || ! have.length ) {
				return false;
			}
			for ( var i = 0; i < want.length; i++ ) {
				if ( have.indexOf( want[ i ] ) !== -1 ) {
					return true;
				}
			}
			return false;
		}

		// A comma-joined URL param as a list. One value parses to a one-element
		// list, which is what keeps pre-2.68.0 links working unchanged.
		function listParam( name ) {
			var raw = param( name );
			if ( ! raw ) {
				return [];
			}
			return raw.split( ',' ).map( function ( v ) {
				return v.trim();
			} ).filter( Boolean );
		}
		var perPage = parseInt( root.getAttribute( 'data-per-page' ), 10 ) || 25;
		var layout = root.getAttribute( 'data-layout' ) || 'table';
		var loadMore = root.getAttribute( 'data-loadmore' ) === '1';
		var infiniteMode = root.getAttribute( 'data-infinite' ) === '1';
		// Auto-loads before infinite scroll pauses and waits for a click. A
		// library can hold thousands of documents; scrolling must not be able
		// to pull all of them into one page unattended.
		var INFINITE_MAX_AUTO = 5;
		// Columns that can take part in one sort. Three is enough to express
		// "type, then date, then name" and keeps the server's ORDER BY bounded.
		var MAX_SORTS = 3;
		// Columns the SERVER orders by post meta. Only one may be in a sort
		// stack, because a second named meta clause in WP_Query's order map
		// orders unpredictably. Inline mode sorts the DOM and has no such
		// limit — but it enforces the same rule anyway, or the identical
		// filedeck_sort URL would order one way on a small library and another
		// on a large one, and server mode engages silently on size alone.
		var META_SORTS = [ 'size', 'downloads', 'type' ];
		function isMetaSort( col ) {
			return 0 === col.indexOf( 'cf:' ) || META_SORTS.indexOf( col ) !== -1;
		}
		// Drop any meta-backed key already in the stack, so the incoming one is
		// the only one.
		function dropMetaSorts() {
			for ( var i = state.sorts.length - 1; i >= 0; i-- ) {
				if ( isMetaSort( state.sorts[ i ].key ) ) {
					state.sorts.splice( i, 1 );
				}
			}
		}
		// Server mode: past-threshold libraries render page 1 only; search,
		// filters, sorting and pagination fetch rows from filedeck/v1/library
		// instead of showing/hiding pre-rendered DOM rows.
		var serverMode = root.getAttribute( 'data-server' ) === '1';
		// What this route answers goes straight into innerHTML, so the
		// address is never the root's to choose — see routeFor().
		var libraryUrl = routeFor( root, 'data-library-url', 'library' );
		var ctxToken = root.getAttribute( 'data-ctx' ) || '';
		var restNonce = root.getAttribute( 'data-rest-nonce' ) || '';

		// fetch() to one of the library's own REST routes, as the signed-in
		// visitor. Core runs a cookie request that carries no X-WP-Nonce as user
		// 0, so without it lead capture, the terms, the zip and search all
		// treated a member as anonymous and refused, or quietly left out, the
		// restricted documents they may have. The page only carries a nonce for a
		// signed-in visitor. A nonce the server rejects (the page was left open,
		// or cached, past its life; the visitor signed out) is dropped and the
		// request made again without it, which is exactly what it used to be.
		function restFetch( url, opts ) {
			opts = opts || {};
			if ( ! restNonce ) {
				return fetch( url, opts );
			}
			var sent = restNonce;
			var withNonce = {};
			var headers = { 'X-WP-Nonce': sent };
			Object.keys( opts ).forEach( function ( k ) {
				withNonce[ k ] = opts[ k ];
			} );
			Object.keys( opts.headers || {} ).forEach( function ( k ) {
				headers[ k ] = opts.headers[ k ];
			} );
			withNonce.headers = headers;
			return fetch( url, withNonce ).then( function ( r ) {
				if ( r.status !== 403 ) {
					return r;
				}
				return r.clone().json().catch( function () {
					return null;
				} ).then( function ( d ) {
					if ( ! d || d.code !== 'rest_cookie_invalid_nonce' ) {
						return r;
					}
					if ( restNonce === sent ) {
						restNonce = '';
					}
					return fetch( url, opts );
				} );
			} );
		}

		// restFetch() to one of the library's routes by name (see routeFor()).
		// With no route to ask this rejects, so each caller's own failure path
		// — the error line in the dialog, the zip button's "try again" —
		// covers it, rather than a fetch() of '' quietly requesting this page.
		function routeFetch( attr, name, opts ) {
			var url = routeFor( root, attr, name );
			return url ? restFetch( url, opts ) : Promise.reject( new Error( name ) );
		}
		var libraryTotal = parseInt( root.getAttribute( 'data-total' ), 10 ) || 0;
		var leadsOn = root.getAttribute( 'data-leads' ) === '1';
		var searchInput = root.querySelector( '.fdk-search' );
		var searchField = searchInput ? searchInput.closest( '.fdk-search-field' ) : null;

		// Toggle the in-flight spinner: the instant local filter has already
		// painted, but a deeper fetch (content/semantic, or the server-mode
		// library request) is still resolving.
		function setSearching( on ) {
			if ( searchField ) {
				searchField.classList.toggle( 'is-searching', !! on );
			}
			if ( searchInput ) {
				searchInput.setAttribute( 'aria-busy', on ? 'true' : 'false' );
			}
		}
		// Multi-select filter controls. Every one is a <details> with checkboxes
		// inside, so they all read and write the same way regardless of whether
		// they filter a taxonomy (free) or a custom field (Pro).
		var catSelect = root.querySelector( '.fdk-filter-cat' );
		var tagSelect = root.querySelector( '.fdk-filter-tag' );
		// File type (pdf, word, …) and author (user IDs). Opt-in per library,
		// so either may be absent.
		var typeSelect = root.querySelector( '.fdk-filter-type' );
		var authorSelect = root.querySelector( '.fdk-filter-author' );
		// Custom-field facet controls (Pro, inline mode). Each carries its field
		// key in data-facet-key; matching + live counts run off the inline index.
		var facetSelects = Array.prototype.slice.call( root.querySelectorAll( '.fdk-facet' ) );
		// Relative-period filter. A plain <select>, so it needs no panel wiring.
		var periodSelect = root.querySelector( '.fdk-filter-period' );
		var yearSelect = root.querySelector( '.fdk-filter-year' );

		// ---- Filter panels open as an overlay, not in flow --------------------
		// Leaving the panel in flow pushed the whole table down the page every
		// time somebody opened a filter. It cannot simply be absolutely
		// positioned either: with filter_position="headings" it sits inside
		// <thead> inside .fdk-table inside .fdk-scroll inside a card that clips,
		// and any of those can become a transform containing block once a theme
		// is involved. The top layer is outside all of it.
		//
		// The popover attribute is set HERE and never in the markup: a browser
		// that understands it hides the element until it is shown, so markup
		// that carried it would leave the panel invisible wherever this script
		// did not run. Where the API is missing, nothing below happens and the
		// panel stays in flow as before.
		function popoverSupported() {
			// Checked on call, not cached in a var: a `var` here was hoisted as
			// undefined past the binding loop below, so every panel silently
			// bailed out and stayed in flow — the exact bug this replaced.
			return 'function' === typeof document.createElement( 'div' ).showPopover;
		}

		function placePanel( details ) {
			var summary = details.querySelector( 'summary' );
			var panel = details.querySelector( '.fdk-multi-panel' );
			if ( ! summary || ! panel ) {
				return;
			}
			var r = summary.getBoundingClientRect();
			var gap = 6;
			var edge = 8;

			// Clear any clamp from a previous open before measuring, or the
			// panel keeps shrinking each time it is used near an edge.
			panel.style.maxHeight = '';
			var natural = panel.offsetHeight;
			var below = window.innerHeight - r.bottom - gap - edge;
			var above = r.top - gap - edge;

			// Below unless it genuinely does not fit and there is more room
			// above. Then CLAMP rather than just flipping: a very long category
			// list does not fit in either direction on a short window, and a
			// panel that runs off the screen is worse than one that scrolls.
			var goAbove = natural > below && above > below;
			var room = goAbove ? above : below;
			if ( natural > room ) {
				panel.style.maxHeight = Math.max( 120, room ) + 'px';
			}
			var h = Math.min( natural, Math.max( 120, room ) );

			panel.style.top = ( goAbove ? Math.max( edge, r.top - h - gap ) : r.bottom + gap ) + 'px';
			panel.style.minWidth = r.width + 'px';
			// Line the panel up with the toggle's START edge: its left in a
			// left-to-right page, its right in Arabic or Hebrew. The top layer
			// has no inline direction of its own to do this for us.
			var start = 'rtl' === window.getComputedStyle( details ).direction ? r.right - panel.offsetWidth : r.left;
			panel.style.left = Math.max( edge, Math.min( start, window.innerWidth - panel.offsetWidth - edge ) ) + 'px';
		}

		function bindPanel( details ) {
			if ( ! popoverSupported() || ! details ) {
				return;
			}
			var panel = details.querySelector( '.fdk-multi-panel' );
			if ( ! panel ) {
				return;
			}
			panel.setAttribute( 'popover', 'auto' );

			var reposition = function () {
				if ( details.open ) {
					placePanel( details );
				}
			};

			details.addEventListener( 'toggle', function () {
				if ( details.open ) {
					try {
						panel.showPopover();
					} catch ( e ) {
						return; // Already open, or the element is not connected.
					}
					placePanel( details );
					// Capture phase: the page is not the only thing that can
					// scroll under this — the library card and the fixed-height
					// results box both can.
					window.addEventListener( 'scroll', reposition, true );
					window.addEventListener( 'resize', reposition );
				} else {
					window.removeEventListener( 'scroll', reposition, true );
					window.removeEventListener( 'resize', reposition );
					try {
						panel.hidePopover();
					} catch ( e ) {} // Already hidden.
				}
			} );

			// Light dismiss and Escape close the popover directly, so the
			// <details> has to be told — otherwise its arrow still says open and
			// the next click does nothing.
			panel.addEventListener( 'toggle', function ( e ) {
				if ( 'closed' === e.newState && details.open ) {
					details.open = false;
				}
			} );
		}

		root.querySelectorAll( '.fdk-multi' ).forEach( bindPanel );

		// The values in `values` that one multi-select control has a box for.
		function offered( el, values ) {
			if ( ! el ) {
				return [];
			}
			var have = Array.prototype.slice.call( el.querySelectorAll( 'input[type="checkbox"]' ) ).map( function ( cb ) {
				return cb.value;
			} );
			return values.filter( function ( v ) {
				return have.indexOf( v ) !== -1;
			} );
		}

		// Checked values of one multi-select control, in DOM order.
		function multiValues( el ) {
			if ( ! el ) {
				return [];
			}
			return Array.prototype.slice.call(
				el.querySelectorAll( 'input[type="checkbox"]:checked' )
			).map( function ( cb ) {
				return cb.value;
			} );
		}

		// Tick exactly the boxes in `values`, leaving the rest clear. Used when
		// the URL, a category link or "Clear all" drives the control instead of
		// the visitor clicking it.
		function setMultiValues( el, values ) {
			if ( ! el ) {
				return;
			}
			Array.prototype.slice.call( el.querySelectorAll( 'input[type="checkbox"]' ) ).forEach( function ( cb ) {
				cb.checked = values.indexOf( cb.value ) !== -1;
			} );
			syncMultiSummary( el );
		}

		// Keep the closed control's text honest: the "All …" label, the single
		// value's own label, or a count once more than one is picked.
		function syncMultiSummary( el ) {
			if ( ! el ) {
				return;
			}
			var out = el.querySelector( '.fdk-multi-summary' );
			if ( ! out ) {
				return;
			}
			var checked = Array.prototype.slice.call( el.querySelectorAll( 'input[type="checkbox"]:checked' ) );
			if ( ! checked.length ) {
				out.textContent = out.getAttribute( 'data-all' ) || '';
			} else if ( 1 === checked.length ) {
				out.textContent = checked[0].getAttribute( 'data-label' ) || checked[0].value;
			} else {
				out.textContent = ( out.getAttribute( 'data-many' ) || '%d' ).replace( '%d', checked.length );
			}
			el.classList.toggle( 'has-selection', checked.length > 0 );
		}
		// Range facets (number/date): a min + max input pair per field.
		var rangeFacets = Array.prototype.slice.call( root.querySelectorAll( '.fdk-facet-range' ) );
		var rangeType = {};
		rangeFacets.forEach( function ( el ) {
			rangeType[ el.getAttribute( 'data-facet-key' ) ] = el.getAttribute( 'data-facet-type' );
		} );
		var lenSelect = root.querySelector( '.fdk-page-length' );
		var countEl = root.querySelector( '.fdk-count' );

		// "66 documents" when nothing is filtered, "12 of 66" when it is —
		// friendlier than the old raw "66 / 66". Templates come localized from
		// PHP via data attributes.
		function setCount( visible, total ) {
			if ( ! countEl ) {
				return;
			}
			if ( visible >= total ) {
				countEl.textContent = ( total === 1 )
					? ( root.getAttribute( 'data-count-one' ) || '1 document' )
					: ( root.getAttribute( 'data-count-all' ) || '%d documents' ).replace( '%d', total );
			} else {
				countEl.textContent = ( root.getAttribute( 'data-count-some' ) || '%1$s of %2$s' )
					.replace( '%1$s', visible ).replace( '%2$s', total );
			}
		}
		var pagEl = root.querySelector( '.fdk-pagination' );
		var isFolders = layout === 'folders';
		// group_by="category", "year" or "meeting": sectioned like folders, so no
		// paging and a section whose rows are all filtered out hides with them.
		var isGrouped = [ 'category', 'year', 'meeting' ].indexOf( root.getAttribute( 'data-group-by' ) || '' ) !== -1;
		var emptyFilteredMsg = root.getAttribute( 'data-empty-filtered' ) || '';

		// folder_nav="browse": one folder at a time under a breadcrumb path,
		// rather than one tree that opens in place. The server renders the
		// whole tree (what a visitor without JS keeps); this only decides which
		// part of it shows. A search or filter drops back to the tree, because
		// matches can sit in any folder and hiding them behind a path would
		// read as "no results". The open folder rides in the URL, so a link
		// lands on it and Back steps up a level.
		var folderBox = isFolders ? root.querySelector( '.fdk-folders[data-folder-nav="browse"]' ) : null;
		var crumbs = folderBox ? root.querySelector( '.fdk-folder-crumbs' ) : null;
		var browseAt = null;
		var browseFiltering = false;

		function folderBySlug( slug ) {
			if ( ! slug || ! folderBox ) {
				return null;
			}
			var found = null;
			folderBox.querySelectorAll( 'details.fdk-folder' ).forEach( function ( f ) {
				if ( ! found && f.getAttribute( 'data-folder' ) === slug ) {
					found = f;
				}
			} );
			return found;
		}

		// The folder's ancestors, outermost first, then the folder itself.
		function folderPath( folder ) {
			var path = [];
			var el = folder;
			while ( el && el !== folderBox ) {
				if ( el.matches && el.matches( 'details.fdk-folder' ) ) {
					path.unshift( el );
				}
				el = el.parentElement;
			}
			return path;
		}

		function drawCrumbs( path ) {
			crumbs.textContent = '';
			if ( browseFiltering ) {
				crumbs.hidden = true;
				return;
			}
			var ol = document.createElement( 'ol' );
			var steps = [ null ].concat( path );
			steps.forEach( function ( folder, i ) {
				var li = document.createElement( 'li' );
				var label = folder ? ( folder.getAttribute( 'data-folder-name' ) || '' ) : ( crumbs.getAttribute( 'data-root-label' ) || 'All folders' );
				if ( i === steps.length - 1 ) {
					var here = document.createElement( 'span' );
					here.className = 'fdk-crumb-current';
					here.setAttribute( 'aria-current', 'location' );
					here.tabIndex = -1;
					here.textContent = label;
					li.appendChild( here );
				} else {
					var btn = document.createElement( 'button' );
					btn.type = 'button';
					btn.className = 'fdk-crumb';
					btn.textContent = label;
					btn.addEventListener( 'click', function () {
						openFolder( folder, true, true );
					} );
					li.appendChild( btn );
				}
				ol.appendChild( li );
			} );
			crumbs.appendChild( ol );
			// At the top there is nothing to step back to, so a lone
			// "All folders" would be noise.
			crumbs.hidden = steps.length < 2;
		}

		function paintBrowse() {
			if ( ! folderBox ) {
				return;
			}
			var all = folderBox.querySelectorAll( 'details.fdk-folder' );
			if ( browseFiltering ) {
				folderBox.classList.remove( 'fdk-folders-browse', 'fdk-folders-inside' );
				all.forEach( function ( f ) {
					f.classList.remove( 'fdk-folder-path', 'fdk-folder-current' );
				} );
				drawCrumbs( [] );
				return;
			}
			var path = browseAt ? folderPath( browseAt ) : [];
			folderBox.classList.add( 'fdk-folders-browse' );
			folderBox.classList.toggle( 'fdk-folders-inside', path.length > 0 );
			all.forEach( function ( f ) {
				var onPath = path.indexOf( f ) !== -1;
				f.classList.toggle( 'fdk-folder-path', onPath );
				f.classList.toggle( 'fdk-folder-current', f === browseAt );
				// The path is open so its contents show; everything else is a
				// closed tile until it is stepped into.
				f.open = onPath;
			} );
			drawCrumbs( path );
		}

		function openFolder( folder, push, focus ) {
			browseAt = folder || null;
			paintBrowse();
			if ( push && window.history && window.history.pushState && typeof URL !== 'undefined' ) {
				var url = new URL( window.location.href );
				var slug = browseAt ? browseAt.getAttribute( 'data-folder' ) : '';
				slug ? url.searchParams.set( pkey( 'filedeck_folder' ), slug ) : url.searchParams.delete( pkey( 'filedeck_folder' ) );
				var qs = url.searchParams.toString();
				window.history.pushState( historyState( { fdkFolder: slug } ), '', url.pathname + ( qs ? '?' + qs : '' ) + url.hash );
			}
			if ( focus ) {
				var target = crumbs.querySelector( '.fdk-crumb-current' );
				if ( target && ! crumbs.hidden ) {
					target.focus();
				} else if ( ! browseAt ) {
					var first = folderBox.querySelector( 'details.fdk-folder > summary' );
					if ( first ) {
						first.focus();
					}
				}
			}
		}

		if ( folderBox ) {
			browseAt = folderBySlug( param( pkey( 'filedeck_folder' ) ) );
			// A closed tile's summary steps into the folder instead of
			// unfolding it in place. Buttons inside the summary (Download
			// all) keep their own behaviour.
			folderBox.addEventListener( 'click', function ( e ) {
				if ( browseFiltering ) {
					return;
				}
				var summary = e.target.closest ? e.target.closest( 'summary' ) : null;
				if ( ! summary || ! folderBox.contains( summary ) || ( e.target.closest( 'button, a' ) && e.target.closest( 'button, a' ) !== summary ) ) {
					return;
				}
				var folder = summary.parentElement;
				if ( ! folder || ! folder.matches( 'details.fdk-folder' ) ) {
					return;
				}
				e.preventDefault();
				openFolder( folder, true, true );
			} );
			window.addEventListener( 'popstate', function () {
				openFolder( folderBySlug( param( pkey( 'filedeck_folder' ) ) ), false, false );
			} );
			paintBrowse();
		}

		// Grid and gallery both render cards into .fdk-cards; only their CSS
		// differs, so every card-aware branch below tests isCards, not 'grid'.
		var isCards = layout === 'grid' || layout === 'gallery';
		var rowSelector = isCards ? '.fdk-card' : 'tbody tr';
		var rows = Array.prototype.slice.call( root.querySelectorAll( rowSelector ) );

		// Card overflow mode: default is a horizontal scrollbar (safe for
		// many-column tables); when the table fits, .fdk-fits switches the card
		// to overflow: clip so the sticky column header can engage (a scroll
		// container would otherwise swallow it). See filedeck.css.
		var tableEl = layout === 'table' ? root.querySelector( '.fdk-table' ) : null;
		if ( tableEl ) {
			var fitCheck = function () {
				var fits = tableEl.scrollWidth <= root.clientWidth + 1;
				root.classList.toggle( 'fdk-fits', fits );
				// Measured, never assumed: what pins the Download column, so a
				// table that fits never shows it before this runs (or without JS).
				root.classList.toggle( 'fdk-overflows', ! fits );
			};
			fitCheck();
			if ( window.ResizeObserver ) {
				var fitObserver = new ResizeObserver( fitCheck );
				fitObserver.observe( root );
				fitObserver.observe( tableEl );
			} else {
				window.addEventListener( 'resize', fitCheck );
			}
		}

		// ---- Stable layout: a search or filter doesn't reshape the table ----
		//
		// With automatic table layout every search re-flowed the columns to fit
		// whatever rows matched, and a search with few (or no) matches shrank
		// the whole library, so the page jumped under the reader. Once the
		// first UNFILTERED render has painted, pin each column to the width it
		// had (as a percentage, so resizing still fits) under table-layout:
		// fixed. Opt out with stable_columns="0" (data-stable-cols="0").
		// stable_height="1" (data-stable-height="1") also holds the library at
		// that first height. Heights use offsetHeight — layout pixels, so a
		// CSS zoom on an ancestor is not applied twice.
		//
		// A table that fits its container is pinned in percentages, so it
		// still fits after a resize. A wider one keeps the horizontal scroll
		// fitCheck() gives it, pinned in pixels at its natural width. The phone
		// layout (header row clipped to 1px, rows restacked as cards) has no
		// columns to pin, so nothing locks until the table is back in table form.
		var shapeScroll = tableEl && ! isFolders && ! isGrouped ? root.querySelector( '.fdk-scroll' ) : null;
		var shapeHead = shapeScroll && tableEl.tHead ? tableEl.tHead.querySelector( 'tr:not(.fdk-filter-row)' ) : null;
		var stableCols = root.getAttribute( 'data-stable-cols' ) !== '0';
		var stableHeight = root.getAttribute( 'data-stable-height' ) === '1';
		var shapeLocked = false;
		var shapeStale = false; // the width changed or a font landed while filtered: re-measure once unfiltered
		var shapeWidth = 0; // root width the lock was taken at
		var shapePct = false; // columns pinned in percentages (the table fitted)
		var shapeFiltering = false;

		function unlockShape() {
			if ( ! shapeHead ) {
				return;
			}
			tableEl.style.tableLayout = '';
			tableEl.style.width = '';
			tableEl.classList.remove( 'fdk-stable' );
			Array.prototype.forEach.call( shapeHead.cells, function ( th ) {
				th.style.width = '';
				th.style.boxSizing = '';
			} );
			shapeScroll.style.minHeight = '';
			root.style.minHeight = '';
			shapePct = false;
			shapeLocked = false;
		}

		function lockShape() {
			if ( shapeLocked || shapeFiltering || ! shapeHead || ( ! stableCols && ! stableHeight ) ) {
				return;
			}
			// Only a table laid out as a table. The phone layout restacks rows
			// as cards (display: block); its clipped header row still measures
			// ~27px because the card padding applies to it, so its height is
			// no test. A library hidden in a tab or accordion has no size yet.
			if ( ! isTableForm() || shapeHead.offsetHeight < 2 ) {
				return;
			}
			// Nothing locks while a web font is loading: the widths would be
			// the fallback font's. Asked only now, after the layout above,
			// because that layout can be what starts the table's font (status
			// still read "loaded" a moment before). The fonts listener below
			// locks once it is in.
			if ( document.fonts && document.fonts.status === 'loading' ) {
				return;
			}
			if ( stableCols ) {
				var fits = tableEl.scrollWidth <= root.clientWidth + 1;
				var cells = Array.prototype.slice.call( shapeHead.cells );
				// Fractional widths, rounded up. A column automatic layout left
				// at exactly its content's width (a one-word Download button, a
				// type badge, every column of a table too wide to fit) broke its
				// longest word when offsetWidth rounded it down by a fraction of
				// a pixel ("Downloa / d"). The rects include any transform or
				// CSS zoom on an ancestor, so they are scaled back to the
				// table's own pixels when the two disagree by more than rounding.
				var box = tableEl.getBoundingClientRect().width;
				var scale = Math.abs( tableEl.offsetWidth - box ) < 1 ? 1 : tableEl.offsetWidth / box;
				var widths = cells.map( function ( th ) {
					return Math.ceil( th.getBoundingClientRect().width * scale * 100 ) / 100;
				} );
				var total = widths.reduce( function ( sum, px ) {
					return sum + px;
				}, 0 );
				if ( total > 0 ) {
					cells.forEach( function ( th, i ) {
						// The width includes the cell's padding; a content-box
						// width would add that padding again and widen every
						// column (a 910px table measured 1,111px once pinned).
						th.style.boxSizing = 'border-box';
						th.style.width = fits ? ( widths[ i ] / total * 100 ).toFixed( 4 ) + '%' : widths[ i ] + 'px';
					} );
					if ( ! fits ) {
						tableEl.style.width = Math.max( total, Math.ceil( box * scale * 100 ) / 100 ) + 'px';
					}
					shapePct = fits;
					tableEl.style.tableLayout = 'fixed';
					tableEl.classList.add( 'fdk-stable' );
				}
			}
			if ( stableHeight ) {
				// Never lower a held height: a re-lock after a resize can land
				// on a short last page, and shrinking then is the very jump
				// this exists to stop.
				var prevScroll = parseFloat( shapeScroll.style.minHeight ) || 0;
				var prevRoot = parseFloat( root.style.minHeight ) || 0;
				shapeScroll.style.minHeight = '';
				root.style.minHeight = '';
				shapeScroll.style.minHeight = Math.max( prevScroll, shapeScroll.offsetHeight ) + 'px';
				root.style.minHeight = Math.max( prevRoot, root.offsetHeight ) + 'px';
			}
			shapeWidth = root.clientWidth;
			shapeLocked = true;
		}

		function isTableForm() {
			return window.getComputedStyle( tableEl ).display === 'table';
		}

		// One check for every way the library's size can change: a window
		// resize, a sidebar or panel changing the container, a hidden tab being
		// shown. Height-only changes (a phone toolbar collapsing, a search
		// shrinking the list) leave the width alone and do nothing.
		function checkShapeWidth() {
			if ( ! isTableForm() ) {
				// Now card form (a phone, or a rotation mid-search): drop the
				// pins at once, filtered or not — a px table width would make
				// the page scroll sideways, and phones hold no height.
				if ( shapeLocked ) {
					unlockShape();
				}
				return;
			}
			if ( ! shapeLocked ) {
				if ( ! shapeFiltering ) {
					lockShape();
				}
				return;
			}
			if ( root.clientWidth === shapeWidth ) {
				return;
			}
			// Percentages already scale with the width: while the table still
			// fits there is nothing to re-measure. (A classic scrollbar coming
			// and going as pages change height moves the width ~15px, and a
			// re-measure then would take widths from whatever page is showing.)
			if ( shapePct && tableEl.scrollWidth <= root.clientWidth + 1 ) {
				shapeWidth = root.clientWidth;
				return;
			}
			// Never measure a filtered view; re-measure once it is cleared.
			if ( shapeFiltering ) {
				shapeStale = true;
				return;
			}
			relockShape();
		}

		// Called at the end of every render with whether a search or filter is
		// active: lock on the first unfiltered one, and remember the state so a
		// late font load or a resize re-measures only when it is safe to.
		function holdShape( filtering ) {
			shapeFiltering = filtering;
			if ( ! filtering && shapeStale ) {
				shapeStale = false;
				relockShape();
			}
			lockShape();
		}

		// Re-measure at a new width, keeping any held height (lockShape never
		// lowers it).
		function relockShape() {
			var keepScroll = shapeScroll.style.minHeight;
			var keepRoot = root.style.minHeight;
			unlockShape();
			shapeScroll.style.minHeight = keepScroll;
			root.style.minHeight = keepRoot;
			lockShape();
		}

		if ( shapeHead ) {
			if ( document.fonts && document.fonts.addEventListener ) {
				// Each time web fonts finish loading: lock if lockShape() was
				// waiting for them, and re-measure a lock that is already
				// taken. A font can land after the lock, one a font loader or
				// an async stylesheet brought in late, and every width the
				// lock holds is then the fallback font's: the real one splits
				// words ("XLS / X"). A filtered view is never re-measured;
				// it is once the search is cleared.
				document.fonts.addEventListener( 'loadingdone', function () {
					if ( ! shapeLocked ) {
						lockShape();
					} else if ( shapeFiltering ) {
						shapeStale = true;
					} else {
						relockShape();
					}
				} );
			}
			if ( window.ResizeObserver ) {
				new ResizeObserver( checkShapeWidth ).observe( root );
			} else {
				var shapeResizeTimer = null;
				window.addEventListener( 'resize', function () {
					window.clearTimeout( shapeResizeTimer );
					shapeResizeTimer = window.setTimeout( checkShapeWidth, 150 );
				} );
			}
		}

		// Build search index: prefer inline JSON, fall back to DOM text. The
		// island is a <script> and must be: the index sits at the END of the
		// root, so a bare .fdk-index in a document's own content (the content
		// column renders it inside a row) would be found first, and nobody
		// without unfiltered_html can write a <script>.
		var index = {};
		var indexEl = root.querySelector( 'script.fdk-index' );
		if ( indexEl ) {
			try {
				JSON.parse( indexEl.textContent ).forEach( function ( item ) {
					item.text = fold( item.text || '' );
					index[ String( item.id ) ] = item;
				} );
			} catch ( e ) {
				index = {};
			}
		}
		rows.forEach( function ( row ) {
			var id = row.getAttribute( 'data-id' );
			if ( ! index[ id ] ) {
				index[ id ] = {
					id: id,
					text: fold( row.textContent ),
					cats: ( row.getAttribute( 'data-cats' ) || '' ).split( ' ' ).filter( Boolean ),
					tags: ( row.getAttribute( 'data-tags' ) || '' ).split( ' ' ).filter( Boolean ),
					family: row.getAttribute( 'data-family' ) || '',
					author: row.getAttribute( 'data-author' ) || '',
					// ISO yyyy-mm-dd, so a lexicographic compare against the
					// cutoff is a date compare — no Date parsing per row.
					date: row.getAttribute( 'data-date' ) || ''
				};
			}
			// The machine date the period and year filters compare on. The
			// inline index carries the localised display date for the hover
			// card; older markup carries only data-date. Either way it is
			// ISO here.
			if ( ! index[ id ].iso ) {
				index[ id ].iso = row.getAttribute( 'data-date' ) || index[ id ].date || '';
			}
		} );

		var state = {
			query: fold( param( pkey( 'filedeck_s' ) ) ),
			// The query parsed by the shared grammar. Parsed from the text as
			// typed, not from `query`: folding lowercases, and OR is an
			// operator only in capitals.
			groups: parseQuery( param( pkey( 'filedeck_s' ) ) ),
			// Arrays since 2.68.0. The URL stays a single comma-joined param per
			// filter, so every link already in the wild parses to a one-element
			// list and keeps working.
			cats: listParam( pkey( 'filedeck_cat' ) ),
			tags: listParam( pkey( 'filedeck_tag' ) ),
			// Only values the control offers. A type or author pick in a URL
			// for a library without that filter, or for a kind of file it does
			// not hold, would otherwise narrow the list with nothing on screen
			// saying so and no chip to take it off — and only in inline mode,
			// since the server drops a family it does not know.
			types: offered( typeSelect, listParam( pkey( 'filedeck_type' ) ) ),
			authors: offered( authorSelect, listParam( pkey( 'filedeck_author' ) ) ),
			// Day count. '' or 0 means any time.
			period: parseInt( param( pkey( 'filedeck_period' ) ), 10 ) || 0,
			// A four-digit year, or 0 for all years.
			year: parseInt( param( pkey( 'filedeck_year' ) ), 10 ) || 0,
			page: Math.max( 1, parseInt( param( pkey( 'filedeck_page' ) ), 10 ) || 1 ),
			shown: perPage,
			visible: rows.slice(),
			total: libraryTotal,
			// Ordered sort stack: [ { key, dir } ], primary first. Multi-column
			// since 2.68.0 — orderby/order survive only as the wire format for
			// the first key (see applyServer).
			sorts: sortParam( pkey( 'filedeck_sort' ) ),
			// { fieldKey: [ selectedValues ] } for active custom-field facets.
			facets: {},
			// { fieldKey: { min, max } } for active range facets.
			ranges: {}
		};

		// Multi-select state lives here, not in the DOM: server mode replaces
		// rows on every fetch, and a selection must survive paging/filtering.
		var selected = {};

		if ( searchInput && param( pkey( 'filedeck_s' ) ) ) {
			searchInput.value = param( pkey( 'filedeck_s' ) );
		}
		setMultiValues( catSelect, state.cats );
		setMultiValues( tagSelect, state.tags );
		setMultiValues( typeSelect, state.types );
		setMultiValues( authorSelect, state.authors );
		facetSelects.forEach( function ( sel ) {
			var key = sel.getAttribute( 'data-facet-key' );
			var v = listParam( pkey( 'filedeck_cf_' + key ) );
			if ( v.length ) {
				state.facets[ key ] = v;
				setMultiValues( sel, v );
			}
		} );
		rangeFacets.forEach( function ( el ) {
			var key = el.getAttribute( 'data-facet-key' );
			var mn = param( pkey( 'filedeck_cfmin_' + key ) );
			var mx = param( pkey( 'filedeck_cfmax_' + key ) );
			if ( mn || mx ) {
				state.ranges[ key ] = { min: mn, max: mx };
				var minEl = el.querySelector( '.fdk-facet-min' );
				var maxEl = el.querySelector( '.fdk-facet-max' );
				if ( minEl ) { minEl.value = mn; }
				if ( maxEl ) { maxEl.value = mx; }
			}
		} );

		function anyFacetActive() {
			var k;
			for ( k in state.facets ) {
				if ( state.facets.hasOwnProperty( k ) && state.facets[ k ] && state.facets[ k ].length ) {
					return true;
				}
			}
			for ( k in state.ranges ) {
				if ( state.ranges.hasOwnProperty( k ) && ( state.ranges[ k ].min || state.ranges[ k ].max ) ) {
					return true;
				}
			}
			return false;
		}

		// Any filter other than the search box narrowing the list. One list of
		// them, so a filter added later cannot be left out of the empty-state
		// message, the share link or the first fetch, as it could when each of
		// those spelled the list out.
		function anyFilterActive() {
			return !! ( state.cats.length || state.tags.length || state.types.length || state.authors.length || state.period || state.year || anyFacetActive() );
		}

		// The button itself is created further down (it needs .fdk-controls);
		// declared here so the helpers below can reach it before then.
		var copyBtn = null;

		// True when the view differs from the library default — exactly the state
		// syncUrl() writes. Read off the input rather than state.query because the
		// input is what the URL is built from.
		function hasShareState() {
			var q = searchInput ? searchInput.value.trim() : '';
			return !! ( q || anyFilterActive() || state.sorts.length || state.page > 1 );
		}

		// Offering "Copy link" is only worth it once there IS a filtered view to
		// share: with nothing applied it copies the plain page URL, which the
		// address bar already holds — chrome on every default library, and one
		// more thing for a theme to fight over.
		function syncCopyBtn() {
			if ( copyBtn ) {
				copyBtn.hidden = ! hasShareState();
			}
		}

		// Shareable views: reflect the current search/filter state into the URL
		// so it can be copied/bookmarked, and restored on load (above). Keys go
		// through pkey(), so each instance touches only its own params — other
		// instances' state survives in the URL untouched, and the copied link
		// reproduces the whole page as it looked.
		function syncUrl() {
			// Chips first, and OUTSIDE the history guard: a browser too old for
			// replaceState still deserves to be told what it is looking at.
			renderActiveFilters();
			if ( ! window.history || ! window.history.replaceState || typeof URL === 'undefined' ) {
				return;
			}
			var url = new URL( window.location.href );
			var p = url.searchParams;
			var q = searchInput ? searchInput.value.trim() : '';
			q ? p.set( pkey( 'filedeck_s' ), q ) : p.delete( pkey( 'filedeck_s' ) );
			state.cats.length ? p.set( pkey( 'filedeck_cat' ), state.cats.join( ',' ) ) : p.delete( pkey( 'filedeck_cat' ) );
			state.tags.length ? p.set( pkey( 'filedeck_tag' ), state.tags.join( ',' ) ) : p.delete( pkey( 'filedeck_tag' ) );
			state.types.length ? p.set( pkey( 'filedeck_type' ), state.types.join( ',' ) ) : p.delete( pkey( 'filedeck_type' ) );
			state.authors.length ? p.set( pkey( 'filedeck_author' ), state.authors.join( ',' ) ) : p.delete( pkey( 'filedeck_author' ) );
			state.period ? p.set( pkey( 'filedeck_period' ), String( state.period ) ) : p.delete( pkey( 'filedeck_period' ) );
			state.year ? p.set( pkey( 'filedeck_year' ), String( state.year ) ) : p.delete( pkey( 'filedeck_year' ) );
			facetSelects.forEach( function ( sel ) {
				var key = sel.getAttribute( 'data-facet-key' );
				var vals = state.facets[ key ] || [];
				vals.length ? p.set( pkey( 'filedeck_cf_' + key ), vals.join( ',' ) ) : p.delete( pkey( 'filedeck_cf_' + key ) );
			} );
			rangeFacets.forEach( function ( el ) {
				var key = el.getAttribute( 'data-facet-key' );
				var r = state.ranges[ key ] || {};
				r.min ? p.set( pkey( 'filedeck_cfmin_' + key ), r.min ) : p.delete( pkey( 'filedeck_cfmin_' + key ) );
				r.max ? p.set( pkey( 'filedeck_cfmax_' + key ), r.max ) : p.delete( pkey( 'filedeck_cfmax_' + key ) );
			} );
			// Sort and page ride in the URL too, so a copied link reproduces the
			// view rather than only its filters.
			state.sorts.length ? p.set( pkey( 'filedeck_sort' ), sortString() ) : p.delete( pkey( 'filedeck_sort' ) );
			state.page > 1 ? p.set( pkey( 'filedeck_page' ), String( state.page ) ) : p.delete( pkey( 'filedeck_page' ) );
			var qs = p.toString();
			window.history.replaceState( window.history.state, '', url.pathname + ( qs ? '?' + qs : '' ) + url.hash );
			syncCopyBtn();
		}

		// The active-filter bar: one chip per selected VALUE (not per filter),
		// because "Category: Invoices, Contracts" hides that either can be
		// dropped on its own. Removal ticks the box off and re-fires the
		// control's own change event, so there is exactly one place that knows
		// how a filter turns into state.
		var activeEl = root.querySelector( '.fdk-active' );
		var activeChips = root.querySelector( '.fdk-active-chips' );
		var activeClear = root.querySelector( '.fdk-active-clear' );
		var multiControls = Array.prototype.slice.call( root.querySelectorAll( '.fdk-multi' ) );

		function fireChange( el ) {
			var ev;
			if ( typeof window.Event === 'function' ) {
				ev = new window.Event( 'change', { bubbles: true } );
			} else {
				ev = document.createEvent( 'Event' );
				ev.initEvent( 'change', true, false );
			}
			el.dispatchEvent( ev );
		}

		function chip( text, onRemove ) {
			var el = document.createElement( 'button' );
			el.type = 'button';
			el.className = 'fdk-chip';
			el.textContent = text;
			var tpl = activeChips ? activeChips.getAttribute( 'data-remove' ) : '';
			el.setAttribute( 'aria-label', ( tpl || '%s' ).replace( '%s', text ) );
			el.addEventListener( 'click', onRemove );
			return el;
		}

		function renderActiveFilters() {
			if ( ! activeEl || ! activeChips ) {
				return;
			}
			activeChips.innerHTML = '';

			var q = searchInput ? searchInput.value.trim() : '';
			if ( q ) {
				activeChips.appendChild( chip( '\u201c' + q + '\u201d', function () {
					searchInput.value = '';
					state.query = '';
					state.groups = [];
					state.page = 1;
					state.shown = perPage;
					apply();
					fetchContent();
				} ) );
			}

			multiControls.forEach( function ( el ) {
				Array.prototype.slice.call( el.querySelectorAll( 'input[type="checkbox"]:checked' ) ).forEach( function ( cb ) {
					activeChips.appendChild( chip( cb.getAttribute( 'data-label' ) || cb.value, function () {
						cb.checked = false;
						fireChange( el );
					} ) );
				} );
			} );

			rangeFacets.forEach( function ( el ) {
				var key = el.getAttribute( 'data-facet-key' );
				var r = state.ranges[ key ] || {};
				if ( ! r.min && ! r.max ) {
					return;
				}
				var labelEl = el.querySelector( '.fdk-facet-range-label' );
				var name = labelEl ? labelEl.textContent : key;
				activeChips.appendChild( chip( name + ' ' + ( r.min || '' ) + '\u2013' + ( r.max || '' ), function () {
					var minEl = el.querySelector( '.fdk-facet-min' );
					var maxEl = el.querySelector( '.fdk-facet-max' );
					if ( minEl ) { minEl.value = ''; }
					if ( maxEl ) { maxEl.value = ''; }
					delete state.ranges[ key ];
					state.page = 1;
					state.shown = perPage;
					apply();
				} ) );
			} );

			activeEl.hidden = ! activeChips.firstChild;
		}

		if ( activeClear ) {
			activeClear.addEventListener( 'click', function () {
				// One apply() for the lot — clearing six filters one event at a
				// time would fire six server fetches.
				multiControls.forEach( function ( el ) {
					setMultiValues( el, [] );
				} );
				rangeFacets.forEach( function ( el ) {
					var minEl = el.querySelector( '.fdk-facet-min' );
					var maxEl = el.querySelector( '.fdk-facet-max' );
					if ( minEl ) { minEl.value = ''; }
					if ( maxEl ) { maxEl.value = ''; }
				} );
				if ( searchInput ) {
					searchInput.value = '';
				}
				state.query = '';
				state.groups = [];
				state.cats = [];
				state.tags = [];
				state.types = [];
				state.authors = [];
				state.period = 0;
				if ( periodSelect ) {
					periodSelect.value = '';
				}
				state.year = 0;
				if ( yearSelect ) {
					yearSelect.value = '';
				}
				state.facets = {};
				state.ranges = {};
				state.page = 1;
				state.shown = perPage;
				apply();
				fetchContent();
				// With the search box turned off there is nothing to land on,
				// and this button is about to hide: stay in the library.
				if ( searchField && ! searchField.hidden ) {
					searchInput.focus();
				} else {
					root.setAttribute( 'tabindex', '-1' );
					root.focus( { preventScroll: true } );
				}
			} );
		}

		// Pro: search inside document contents via the server. contentIds is
		// a map of ids whose file contents match the current query (or null
		// when content search is inactive), merged with the metadata match.
		var searchUrl = routeFor( root, 'data-search-url', 'search' );
		// Pro AI: semantic (meaning-based) search, OR'd with keyword/content.
		var semanticUrl = routeFor( root, 'data-semantic-url', 'semantic' );
		var contentIds = null;
		// Page + snippet per matching document, when the server could locate the
		// hit inside a PDF. Keyed by doc id; empty for metadata-only matches.
		var contentHits = {};
		var contentSeq = 0;
		var allIds = rows.map( function ( r ) {
			return parseInt( r.getAttribute( 'data-id' ), 10 );
		} ).filter( Boolean );

		function fetchContent() {
			// Server mode: content search runs inside filedeck/v1/library.
			if ( serverMode || ! searchUrl ) {
				return;
			}
			var q = searchInput ? searchInput.value.trim() : '';
			if ( q.length < 2 ) {
				// Invalidate any in-flight content search FIRST. Without this
				// the pending Promise.all still matched the old seq and applied
				// its hits after the search had already been cleared — stale
				// results reappearing over an empty query.
				contentSeq++;
				contentIds = null;
				contentHits = {};
				paintHits();
				setSearching( false );
				apply();
				return;
			}
			var seq = ++contentSeq;
			setSearching( true );
			// How many rows the metadata index already matches. The content
			// route logs a query that its own index cannot match as a "content
			// gap" — without this, every title-only hit read as a gap.
			var metaHits = 0;
			var qGroups = parseQuery( q );
			rows.forEach( function ( row ) {
				var it = index[ row.getAttribute( 'data-id' ) ];
				if ( it && it.text && queryMatches( it.text, qGroups ) ) {
					metaHits++;
				}
			} );
			var body = JSON.stringify( { q: q, ids: allIds, meta_hits: metaHits } );
			var opts = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body };

			// Query keyword-content and (when enabled) semantic in parallel,
			// then union their ids so meaning-matches surface alongside
			// literal ones.
			var calls = [ restFetch( searchUrl, opts ).then( okJson ) ];
			if ( semanticUrl ) {
				calls.push( restFetch( semanticUrl, opts ).then( okJson ) );
			}
			Promise.all( calls )
				.then( function ( results ) {
					if ( seq !== contentSeq ) {
						return; // A newer query superseded this one; it owns the spinner.
					}
					setSearching( false );
					contentIds = {};
					contentHits = {};
					results.forEach( function ( data ) {
						( ( data && data.ids ) || [] ).forEach( function ( id ) {
							contentIds[ id ] = true;
						} );
						var hits = ( data && data.hits ) || {};
						Object.keys( hits ).forEach( function ( id ) {
							// Keyword hits are located precisely; semantic ones
							// aren't, so the first source to report a page wins.
							if ( ! contentHits[ id ] ) {
								contentHits[ id ] = hits[ id ];
							}
						} );
					} );
					apply();
					paintHits();
				} )
				.catch( function () {
					if ( seq === contentSeq ) {
						setSearching( false );
					}
				} );
		}

		function okJson( r ) {
			return r.ok ? r.json() : { ids: [] };
		}

		// ---- In-document hit navigation ----
		// When the server located a match inside a PDF, offer a jump straight to
		// that page instead of just marking the document as a match. Clicking
		// opens the preview at the page when the document is previewable, and
		// otherwise opens the file itself at #page=N.
		function hitLabel( key, page ) {
			var l10n = window.filedeckL10n || {};
			var tpl = l10n[ key ] || ( key === 'openPage' ? 'Open at page %d' : 'Found on page %d' );
			return tpl.replace( '%d', page );
		}

		function paintHits() {
			// Query fresh rather than reusing `rows`: in server mode the tbody is
			// replaced wholesale on every fetch, so the captured array is stale.
			var list = serverMode
				? Array.prototype.slice.call( root.querySelectorAll( rowSelector ) )
				: rows;
			list.forEach( function ( row ) {
				var hit = contentHits[ row.getAttribute( 'data-id' ) ];
				var existing = row.querySelector( '.fdk-hit' );
				var page = hit && parseInt( hit.page, 10 );

				if ( ! page || page < 1 ) {
					if ( existing && existing.parentNode ) {
						existing.parentNode.removeChild( existing );
					}
					return;
				}
				if ( existing ) {
					if ( parseInt( existing.getAttribute( 'data-page' ), 10 ) === page ) {
						return; // Already showing this page.
					}
					existing.parentNode.removeChild( existing );
				}

				var host = isCards
					? row.querySelector( '.fdk-card-title' )
					: row.querySelector( 'td[data-col="title"]' );
				if ( ! host ) {
					return;
				}

				var btn = document.createElement( 'button' );
				btn.type = 'button';
				btn.className = 'fdk-hit';
				btn.setAttribute( 'data-page', String( page ) );
				btn.textContent = hitLabel( 'hitPage', page );
				btn.setAttribute( 'aria-label', hitLabel( 'openPage', page ) );
				if ( hit.snippet ) {
					btn.title = hit.snippet;
				}
				host.appendChild( btn );
			} );
		}

		// Delegated: open the hit's page. Uses the row's own preview button when
		// there is one so the document opens in the same lightbox as always.
		root.addEventListener( 'click', function ( e ) {
			var hit = e.target.closest ? e.target.closest( '.fdk-hit' ) : null;
			if ( ! hit ) {
				return;
			}
			e.preventDefault();
			var page = parseInt( hit.getAttribute( 'data-page' ), 10 );
			if ( ! page ) {
				return;
			}
			var row = hit.closest( rowSelector );
			var preview = row && row.querySelector( '.fdk-preview-btn' );
			if ( preview ) {
				preview.setAttribute( 'data-page', String( page ) );
				preview.click();
				preview.removeAttribute( 'data-page' );
				return;
			}
			// No inline preview — send them to the file at that page. Browser
			// PDF viewers honour #page=N; anything else just ignores the hash.
			var link = row && row.querySelector( '.fdk-dl' );
			var href = link ? safeUrl( link.getAttribute( 'href' ) ) : '';
			if ( href ) {
				window.open( href.split( '#' )[ 0 ] + '#page=' + page, '_blank', 'noopener' );
			}
		} );

		// skipFacet: when re-counting a facet, ignore that facet's own selection so
		// its option counts reflect "what you'd get if you picked this instead".
		// The oldest date still inside a period, as yyyy-mm-dd. Built from the
		// browser's LOCAL date so it agrees with what the visitor considers
		// today; the server does the same relative arithmetic through WP, so
		// the two modes can differ by a few hours at a boundary and never by a
		// day in ordinary use.
		function cutoffISO( days ) {
			var d = new Date();
			d.setDate( d.getDate() - days );
			var m = String( d.getMonth() + 1 );
			var day = String( d.getDate() );
			return d.getFullYear() + '-' + ( m.length < 2 ? '0' + m : m ) + '-' + ( day.length < 2 ? '0' + day : day );
		}

		if ( periodSelect ) {
			periodSelect.addEventListener( 'change', function () {
				state.period = parseInt( periodSelect.value, 10 ) || 0;
				state.page = 1;
				state.shown = perPage;
				apply();
				fetchContent();
			} );
			// Restore from the URL so a shared link shows what it claims to.
			if ( state.period ) {
				periodSelect.value = String( state.period );
			}
		}

		if ( yearSelect ) {
			yearSelect.addEventListener( 'change', function () {
				state.year = parseInt( yearSelect.value, 10 ) || 0;
				state.page = 1;
				state.shown = perPage;
				apply();
				fetchContent();
			} );
			if ( state.year ) {
				yearSelect.value = String( state.year );
			}
		}

		function matches( row, skipFacet ) {
			var item = index[ row.getAttribute( 'data-id' ) ];
			if ( ! item ) {
				return true;
			}
			// A query of only operators or empty quotes parses to no groups and
			// filters nothing, as an empty box does.
			if ( state.query && state.groups.length ) {
				var metaHit = queryMatches( item.text, state.groups );
				var contentHit = contentIds && contentIds[ row.getAttribute( 'data-id' ) ];
				if ( ! metaHit && ! contentHit ) {
					return false;
				}
			}
			// 'cat'/'tag' reach skipFacet from recountFacets(): a filter's own
			// option counts must reflect every OTHER active filter but not its
			// own selection, or picking one category collapses that category's
			// list to a single non-zero row.
			if ( 'cat' !== skipFacet && state.cats.length && ! anyOf( item.cats, state.cats ) ) {
				return false;
			}
			if ( 'tag' !== skipFacet && state.tags.length && ! anyOf( item.tags, state.tags ) ) {
				return false;
			}
			// One family and one author per document, so these are a plain
			// "is it one of the ticked ones". Author IDs compare as strings:
			// the index carries numbers, the checkboxes strings.
			if ( 'type' !== skipFacet && state.types.length && state.types.indexOf( String( item.family || '' ) ) === -1 ) {
				return false;
			}
			if ( 'author' !== skipFacet && state.authors.length && state.authors.indexOf( String( item.author || '' ) ) === -1 ) {
				return false;
			}
			var iso = item.iso || item.date || '';
			if ( state.period > 0 ) {
				if ( ! iso || iso < cutoffISO( state.period ) ) {
					return false;
				}
			}
			if ( state.year > 0 && iso.slice( 0, 4 ) !== String( state.year ) ) {
				return false;
			}
			for ( var fk in state.facets ) {
				if ( ! state.facets.hasOwnProperty( fk ) || ! state.facets[ fk ] || ! state.facets[ fk ].length || fk === skipFacet ) {
					continue;
				}
				var have = item.facets && item.facets[ fk ];
				if ( ! anyOf( have, state.facets[ fk ] ) ) {
					return false;
				}
			}
			for ( var rk in state.ranges ) {
				if ( ! state.ranges.hasOwnProperty( rk ) || rk === skipFacet ) {
					continue;
				}
				var r = state.ranges[ rk ];
				if ( ! r.min && ! r.max ) {
					continue;
				}
				var rv = item.facets && item.facets[ rk ];
				rv = rv && rv.length ? rv[ 0 ] : null;
				if ( rv === null ) {
					return false; // Active range excludes docs with no value.
				}
				var numeric = rangeType[ rk ] === 'number';
				var val = numeric ? parseFloat( rv ) : rv;
				if ( r.min && ( numeric ? val < parseFloat( r.min ) : val < r.min ) ) {
					return false;
				}
				if ( r.max && ( numeric ? val > parseFloat( r.max ) : val > r.max ) ) {
					return false;
				}
			}
			return true;
		}

		// Recompute facet-option counts against the current filters (excluding each
		// facet's own selection) and hide options that would return nothing.
		function recountFacets() {
			facetSelects.forEach( function ( sel ) {
				var key = sel.getAttribute( 'data-facet-key' );
				paintCounts( sel, countOver( key, function ( item ) {
					return item.facets && item.facets[ key ];
				} ) );
			} );

			// Categories and tags get the same treatment as of 2.68.0 — they had
			// no counts at all before, which made them the two filters a visitor
			// had to guess at.
			paintCounts( catSelect, countOver( 'cat', function ( item ) {
				return item.cats;
			} ) );
			paintCounts( tagSelect, countOver( 'tag', function ( item ) {
				return item.tags;
			} ) );
			if ( typeSelect ) {
				paintCounts( typeSelect, countOver( 'type', function ( item ) {
					return item.family ? [ String( item.family ) ] : null;
				} ) );
			}
			if ( authorSelect ) {
				paintCounts( authorSelect, countOver( 'author', function ( item ) {
					return item.author ? [ String( item.author ) ] : null;
				} ) );
			}
		}

		// Count documents per value for one filter, ignoring that filter's own
		// selection but honouring every other one.
		function countOver( skipKey, pick ) {
			var counts = {};
			rows.forEach( function ( row ) {
				if ( ! matches( row, skipKey ) ) {
					return;
				}
				var item = index[ row.getAttribute( 'data-id' ) ];
				var vals = item && pick( item );
				if ( ! vals ) {
					return;
				}
				vals.forEach( function ( v ) {
					counts[ v ] = ( counts[ v ] || 0 ) + 1;
				} );
			} );
			return counts;
		}

		// Write counts onto a multi-select control and hide options that would
		// return nothing — except a ticked one, which must stay visible or the
		// visitor cannot untick it.
		function paintCounts( el, counts ) {
			if ( ! el ) {
				return;
			}
			Array.prototype.slice.call( el.querySelectorAll( '.fdk-multi-opt' ) ).forEach( function ( opt ) {
				var cb = opt.querySelector( 'input[type="checkbox"]' );
				var out = opt.querySelector( '.fdk-multi-count' );
				if ( ! cb ) {
					return;
				}
				var n = counts[ cb.value ] || 0;
				if ( out ) {
					out.textContent = String( n );
				}
				opt.hidden = ( 0 === n && ! cb.checked );
			} );
		}

		// Shared empty-state message toggle (inline + server modes). The swap
		// writes to the .fdk-empty-msg span, NOT the container — the container
		// may also hold the optional CTA link, which a textContent write on it
		// would wipe. Old page-cached markup has no span; fall back to the
		// container there (it never carried a link either).
		function updateEmpty( isEmpty, filtering ) {
			root.querySelectorAll( '.fdk-empty' ).forEach( function ( el ) {
				el.hidden = ! isEmpty;
				if ( ! el.hidden ) {
					var msgEl = el.querySelector( '.fdk-empty-msg' ) || el;
					if ( ! el.getAttribute( 'data-default-msg' ) ) {
						el.setAttribute( 'data-default-msg', msgEl.textContent );
					}
					msgEl.textContent = ( filtering && emptyFilteredMsg ) ? emptyFilteredMsg : el.getAttribute( 'data-default-msg' );
				}
			} );
		}

		var serverSeq = 0;
		var loadingMore = false; // A "Load more" append is in flight.

		function applyServer( append ) {
			if ( ! libraryUrl ) {
				return; // No route to ask (see routeFor()): page 1 stays as it was rendered.
			}
			var seq = ++serverSeq;
			if ( append ) {
				loadingMore = true; // Block a second "Load more" until this settles.
			}
			var q = searchInput ? searchInput.value.trim() : '';
			var params = [ 'ctx=' + encodeURIComponent( ctxToken ), 'page=' + state.page, 'per_page=' + perPage ];
			if ( q ) {
				params.push( 'q=' + encodeURIComponent( q ) );
			}
			if ( state.cats.length ) {
				params.push( 'cat=' + encodeURIComponent( state.cats.join( ',' ) ) );
			}
			if ( state.tags.length ) {
				params.push( 'tag=' + encodeURIComponent( state.tags.join( ',' ) ) );
			}
			if ( state.types.length ) {
				params.push( 'type=' + encodeURIComponent( state.types.join( ',' ) ) );
			}
			if ( state.authors.length ) {
				params.push( 'author=' + encodeURIComponent( state.authors.join( ',' ) ) );
			}
			if ( state.period > 0 ) {
				params.push( 'period=' + encodeURIComponent( String( state.period ) ) );
			}
			if ( state.year > 0 ) {
				params.push( 'year=' + encodeURIComponent( String( state.year ) ) );
			}
			if ( state.sorts.length ) {
				params.push( 'sort=' + encodeURIComponent( sortString() ) );
				// orderby/order remain the first key's wire format so a cached
				// page's older script still orders correctly against this server.
				params.push( 'orderby=' + encodeURIComponent( state.sorts[0].key ) );
				params.push( 'order=' + state.sorts[0].dir );
			}
			var fk;
			for ( fk in state.facets ) {
				if ( state.facets.hasOwnProperty( fk ) && state.facets[ fk ] && state.facets[ fk ].length ) {
					params.push( 'cf_' + encodeURIComponent( fk ) + '=' + encodeURIComponent( state.facets[ fk ].join( ',' ) ) );
				}
			}
			for ( fk in state.ranges ) {
				if ( ! state.ranges.hasOwnProperty( fk ) ) {
					continue;
				}
				if ( state.ranges[ fk ].min ) {
					params.push( 'cfmin_' + encodeURIComponent( fk ) + '=' + encodeURIComponent( state.ranges[ fk ].min ) );
				}
				if ( state.ranges[ fk ].max ) {
					params.push( 'cfmax_' + encodeURIComponent( fk ) + '=' + encodeURIComponent( state.ranges[ fk ].max ) );
				}
			}
			var url = libraryUrl + ( libraryUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + params.join( '&' );

			setSearching( true );
			restFetch( url )
				.then( function ( r ) {
					return r.ok ? r.json() : null;
				} )
				.then( function ( data ) {
					loadingMore = false;
					if ( seq !== serverSeq ) {
						return; // A newer request superseded this one; it owns the spinner.
					}
					setSearching( false );
					if ( ! data ) {
						return;
					}
					renderServer( data, append );
				} )
				.catch( function () {
					loadingMore = false;
					if ( seq === serverSeq ) {
						setSearching( false );
					}
				} );
		}

		function renderServer( data, append ) {
			var container = isCards ? root.querySelector( '.fdk-cards' ) : root.querySelector( 'tbody' );
			if ( ! container ) {
				return;
			}
			var tmp = document.createElement( isCards ? 'div' : 'tbody' );
			tmp.innerHTML = data.html;
			if ( ! append ) {
				container.innerHTML = '';
			}
			while ( tmp.firstChild ) {
				container.appendChild( tmp.firstChild );
			}

			// Merge hover-card/GA index entries for the fetched rows, folded
			// like the page's own so every entry's text is the same kind.
			( data.index || [] ).forEach( function ( item ) {
				item.text = fold( item.text || '' );
				index[ String( item.id ) ] = item;
			} );

			// Server mode runs its own content search, so hit pages arrive with
			// the fragment rather than from filedeck/v1/search.
			if ( ! append ) {
				contentHits = {};
			}
			var srvHits = data.hits || {};
			Object.keys( srvHits ).forEach( function ( id ) {
				contentHits[ id ] = srvHits[ id ];
			} );

			state.total = parseInt( data.total, 10 ) || 0;

			// Restore multi-select state onto the fresh checkboxes.
			Array.prototype.forEach.call( root.querySelectorAll( '.fdk-select' ), function ( cb ) {
				cb.checked = !! selected[ cb.value ];
			} );

			applyServerFacetCounts( data.facets );
			applyServerTermCounts( data.terms );

			var q = searchInput ? searchInput.value.trim() : '';
			var srvFiltering = !! ( q || anyFilterActive() );
			updateEmpty( state.total === 0, srvFiltering );
			setCount( state.total, libraryTotal );
			renderPagination();
			updateBulkBar();
			paintHits();
			syncUrl();
			holdShape( srvFiltering );
		}

		// Server mode: refresh facet-dropdown counts from the fragment response
		// (the server computed them over the scoped, cross-facet set).
		function applyServerFacetCounts( facets ) {
			( facets || [] ).forEach( function ( f ) {
				if ( f.range ) {
					return; // Range facets have no discrete counts.
				}
				var sel = root.querySelector( '.fdk-facet[data-facet-key="' + f.key + '"]' );
				if ( ! sel ) {
					return;
				}
				var counts = {};
				( f.options || [] ).forEach( function ( o ) {
					counts[ o.value ] = o.count;
				} );
				paintCounts( sel, counts );
			} );
		}

		// Server mode: category/tag counts, computed over the same scoped set.
		// A fragment that omits them (past the counting ceiling — see
		// FileDeck_Render::term_counts) leaves the numbers alone rather than
		// painting zeroes, so "too expensive to count" never reads as "empty".
		function applyServerTermCounts( terms ) {
			if ( ! terms ) {
				return;
			}
			if ( terms.cat ) {
				paintCounts( catSelect, terms.cat );
			}
			if ( terms.tag ) {
				paintCounts( tagSelect, terms.tag );
			}
			if ( terms.type ) {
				paintCounts( typeSelect, terms.type );
			}
			if ( terms.author ) {
				paintCounts( authorSelect, terms.author );
			}
		}

		function apply() {
			if ( serverMode ) {
				applyServer( false );
				return;
			}
			state.visible = rows.filter( function ( row ) {
				return matches( row );
			} );
			recountFacets();

			var filtering = !! ( state.query || anyFilterActive() );

			var start;
			var end;
			if ( loadMore ) {
				start = 0;
				end = state.shown;
			} else {
				var totalPages = Math.max( 1, Math.ceil( state.visible.length / perPage ) );
				if ( state.page > totalPages ) {
					state.page = totalPages;
				}
				start = ( state.page - 1 ) * perPage;
				end = start + perPage;
			}

			// In folders layout we never paginate; show all matches. Grouped
			// libraries are sectioned the same way.
			if ( isFolders || isGrouped ) {
				start = 0;
				end = Infinity;
			}

			rows.forEach( function ( row ) {
				row.hidden = true;
			} );
			state.visible.slice( start, end ).forEach( function ( row ) {
				row.hidden = false;
			} );

			// Browse mode steps aside while a search or filter is on (see
			// folderBox above), so the tree below can open every match.
			if ( folderBox && browseFiltering !== filtering ) {
				browseFiltering = filtering;
				paintBrowse();
			}

			// Folder sections: hide empty folders; auto-open on active search.
			if ( isFolders ) {
				root.querySelectorAll( '.fdk-folder' ).forEach( function ( folder ) {
					var anyVisible = Array.prototype.some.call(
						folder.querySelectorAll( 'tbody tr' ),
						function ( r ) {
							return ! r.hidden;
						}
					);
					folder.hidden = ! anyVisible;
					if ( filtering && anyVisible ) {
						folder.open = true;
					}
				} );
			}

			if ( isGrouped ) {
				root.querySelectorAll( '.fdk-group' ).forEach( function ( group ) {
					group.hidden = ! Array.prototype.some.call(
						group.querySelectorAll( rowSelector ),
						function ( r ) {
							return ! r.hidden;
						}
					);
				} );
			}

			updateEmpty( state.visible.length === 0, filtering );
			// Folders and grouped sections repeat a document filed in two
			// categories, so count documents, not rows.
			if ( isFolders || isGrouped ) {
				setCount( uniqueIds( state.visible ), uniqueIds( rows ) );
			} else {
				setCount( state.visible.length, rows.length );
			}
			renderPagination();
			updateBulkBar();
			syncUrl();
			holdShape( filtering );
		}

		function uniqueIds( list ) {
			var seen = {};
			var n = 0;
			list.forEach( function ( row ) {
				var id = row.getAttribute( 'data-id' );
				if ( ! seen[ id ] ) {
					seen[ id ] = true;
					n++;
				}
			} );
			return n;
		}

		function renderPagination() {
			if ( ! pagEl || isFolders || isGrouped ) {
				return;
			}
			// Rebuilding the row drops focus to <body>, stranding a keyboard
			// user mid-list — but only restore it if focus was already IN here:
			// this also re-renders on every keystroke in the search box, and
			// yanking the caret out of that would be worse.
			var refocus = pagEl.contains( document.activeElement );
			pagEl.innerHTML = '';

			// Server mode paginates against the server-reported match total;
			// inline mode against the filtered DOM rows.
			var matchTotal = serverMode ? state.total : state.visible.length;

			if ( loadMore ) {
				var shown = serverMode ? Math.min( state.page * perPage, matchTotal ) : state.shown;
				if ( matchTotal > shown ) {
					var more = document.createElement( 'button' );
					more.type = 'button';
					more.className = 'fdk-page fdk-loadmore';
					more.textContent = l10nText( 'loadMore', 'Load more (%d)' ).replace( '%d', String( matchTotal - shown ) );
					more.addEventListener( 'click', function ( e ) {
						// A real click refills the auto-load budget; the
						// observer's synthetic click (isTrusted false) must not,
						// or the cap below could never be reached.
						if ( e && e.isTrusted ) {
							autoLoads = 0;
						}
						if ( serverMode ) {
							if ( loadingMore ) {
								return; // A page is already loading — a second click would skip a page.
							}
							more.disabled = true;
							state.page += 1;
							applyServer( true ); // Append the next page's rows.
						} else {
							state.shown += perPage;
							apply();
						}
					} );
					pagEl.appendChild( more );
				}
				return;
			}

			var totalPages = Math.max( 1, Math.ceil( matchTotal / perPage ) );
			// `! ( x > 1 )`, not `x <= 1`: a NaN total (a malformed fragment
			// response) must render nothing rather than fall through the
			// comparison.
			if ( ! ( totalPages > 1 ) ) {
				return;
			}

			// A WINDOW, not one button per page. Server mode exists for
			// 5,000-document libraries (see FileDeck_Render), and at the default
			// per_page 25 that printed 200 buttons into a wrapping flex row —
			// unusable long before it was slow.
			//
			// `current` is a LOCAL clamp: never write it back to state.page. In
			// server mode state.page is the page that was last fetched, and
			// silently rewriting it here would desync the next fetch from what
			// the server actually returned.
			var current = Math.min( Math.max( 1, state.page ), totalPages );
			var from = Math.max( 1, current - PAGE_WINDOW );
			var to = Math.min( totalPages, current + PAGE_WINDOW );
			var pages = []; // Page numbers, with null standing for a gap.
			var i;

			if ( from > 1 ) {
				pages.push( 1 );
				if ( from === 3 ) {
					pages.push( 2 ); // A one-page gap: print it, an ellipsis costs the same room.
				} else if ( from > 3 ) {
					pages.push( null );
				}
			}
			for ( i = from; i <= to; i++ ) {
				pages.push( i );
			}
			if ( to < totalPages ) {
				if ( to === totalPages - 2 ) {
					pages.push( totalPages - 1 );
				} else if ( to < totalPages - 2 ) {
					pages.push( null );
				}
				pages.push( totalPages );
			}

			var frag = document.createDocumentFragment();
			frag.appendChild( stepButton( 'prevPage', 'Previous', Math.max( 1, current - 1 ), current === 1 ) );
			pages.forEach( function ( n ) {
				frag.appendChild( null === n ? pageGap() : pageButton( n, current ) );
			} );
			frag.appendChild( stepButton( 'nextPage', 'Next', Math.min( totalPages, current + 1 ), current === totalPages ) );
			pagEl.appendChild( frag );

			if ( refocus ) {
				var active = pagEl.querySelector( '.fdk-page.is-active' );
				if ( active ) {
					// preventScroll: the click handler is part-way through a
					// smooth scroll to the top of the library, and focusing a
					// control below the table would drag the page back down.
					active.focus( { preventScroll: true } );
				}
			}
		}

		// Infinite scroll. Deliberately built ON TOP of the "Load more" button
		// rather than replacing it: the button stays in the DOM as the keyboard
		// and screen-reader affordance, and as the fallback wherever
		// IntersectionObserver is missing. All this adds is a synthetic click
		// when the end of the list comes into view.
		var autoLoads = 0;
		if ( infiniteMode && loadMore && window.IntersectionObserver ) {
			var sentinel = root.querySelector( '.fdk-scroll-end' );
			// THE ROOT MATTERS. Inside a fixed-height library the page viewport
			// never intersects the sentinel — it is the .fdk-scroll box that
			// scrolls — so a viewport-rooted observer would silently never fire
			// while the feature looked implemented from every other angle.
			var scrollBox = root.querySelector( '.fdk-scroll-fixed' );
			if ( sentinel ) {
				new window.IntersectionObserver( function ( entries ) {
					if ( ! entries[0] || ! entries[0].isIntersecting ) {
						return;
					}
					if ( autoLoads >= INFINITE_MAX_AUTO ) {
						return; // Hand back to the button — see below.
					}
					var btn = pagEl && pagEl.querySelector( '.fdk-loadmore' );
					if ( ! btn || btn.disabled || loadingMore ) {
						return;
					}
					autoLoads++;
					btn.click();
				}, {
					root: scrollBox || null,
					// Start the next page slightly before the end is reached, so
					// the rows are usually there by the time the reader is.
					rootMargin: '200px'
				} ).observe( sentinel );
			}
		}

		var debounceTimer = null;
		if ( searchInput ) {
			searchInput.addEventListener( 'input', function () {
				window.clearTimeout( debounceTimer );
				// Server mode debounces longer: every settled keystroke is a
				// network request, not a local filter.
				debounceTimer = window.setTimeout( function () {
					state.query = fold( searchInput.value.trim() );
					state.groups = parseQuery( searchInput.value );
					state.page = 1;
					state.shown = perPage;
					apply();
					fetchContent();
				}, serverMode ? 300 : 120 );
			} );
		}

		// One handler shape for all three: read the ticked boxes, write the
		// list into state, re-filter. `change` bubbles from the checkboxes to
		// the <details>, so the listener sits on the control itself.
		function onMultiChange( el, write ) {
			if ( ! el ) {
				return;
			}
			el.addEventListener( 'change', function () {
				write( multiValues( el ) );
				syncMultiSummary( el );
				state.page = 1;
				state.shown = perPage;
				apply();
			} );
		}

		onMultiChange( catSelect, function ( v ) {
			state.cats = v;
		} );
		onMultiChange( tagSelect, function ( v ) {
			state.tags = v;
		} );
		onMultiChange( typeSelect, function ( v ) {
			state.types = v;
		} );
		onMultiChange( authorSelect, function ( v ) {
			state.authors = v;
		} );
		facetSelects.forEach( function ( sel ) {
			onMultiChange( sel, function ( v ) {
				state.facets[ sel.getAttribute( 'data-facet-key' ) ] = v;
			} );
		} );

		rangeFacets.forEach( function ( el ) {
			var key = el.getAttribute( 'data-facet-key' );
			var minEl = el.querySelector( '.fdk-facet-min' );
			var maxEl = el.querySelector( '.fdk-facet-max' );
			var rangeTimer;
			function onRange() {
				window.clearTimeout( rangeTimer );
				rangeTimer = window.setTimeout( function () {
					state.ranges[ key ] = { min: minEl ? minEl.value : '', max: maxEl ? maxEl.value : '' };
					state.page = 1;
					state.shown = perPage;
					apply();
				}, 250 );
			}
			if ( minEl ) { minEl.addEventListener( 'input', onRange ); }
			if ( maxEl ) { maxEl.addEventListener( 'input', onRange ); }
		} );

		if ( lenSelect ) {
			lenSelect.addEventListener( 'change', function () {
				var len = parseInt( lenSelect.value, 10 );
				perPage = ( len === -1 ) ? Infinity : ( len || 25 );
				state.page = 1;
				state.shown = perPage;
				apply();
			} );
		}

		if ( pagEl ) {
			pagEl.addEventListener( 'click', function ( e ) {
				var target = e.target;
				if ( target && target.classList.contains( 'fdk-page' ) && target.getAttribute( 'data-page' ) ) {
					state.page = parseInt( target.getAttribute( 'data-page' ), 10 ) || 1;
					apply();
					root.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				}
			} );
		}

		// Search-on-click category links.
		root.addEventListener( 'click', function ( e ) {
			var link = e.target.closest ? e.target.closest( '.fdk-cat-link' ) : null;
			if ( link ) {
				e.preventDefault();
				// A category link REPLACES the category filter rather than adding
				// to it: the visitor clicked one category expecting to see that
				// category, not to widen whatever was already selected.
				var picked = link.getAttribute( 'data-cat' ) || '';
				state.cats = picked ? [ picked ] : [];
				setMultiValues( catSelect, state.cats );
				state.page = 1;
				apply();
			}
		} );

		// Fold a header click into the sort stack. A plain click sorts by that
		// column ALONE (toggling direction if it is already primary); a
		// shift-click adds it as the next tiebreaker, or flips it if it is
		// already in the stack. Shift+Enter does the same from the keyboard, so
		// the feature is not mouse-only.
		function updateSorts( col, additive ) {
			var at = -1;
			var i;
			for ( i = 0; i < state.sorts.length; i++ ) {
				if ( state.sorts[ i ].key === col ) {
					at = i;
					break;
				}
			}
			if ( ! additive ) {
				state.sorts = [ {
					key: col,
					dir: ( 0 === at && 'asc' === state.sorts[0].dir ) ? 'desc' : 'asc'
				} ];
				return;
			}
			if ( -1 !== at ) {
				state.sorts[ at ].dir = 'asc' === state.sorts[ at ].dir ? 'desc' : 'asc';
				return;
			}
			if ( isMetaSort( col ) ) {
				dropMetaSorts();
			}
			if ( state.sorts.length >= MAX_SORTS ) {
				// At the cap, REPLACE the least significant key rather than
				// ignoring the click: a control that silently does nothing reads
				// as broken, and the visitor's newest choice is the one they
				// most likely meant.
				state.sorts[ state.sorts.length - 1 ] = { key: col, dir: 'asc' };
				return;
			}
			state.sorts.push( { key: col, dir: 'asc' } );
		}

		// aria-sort carries direction but cannot express PRECEDENCE, so a stack
		// of more than one also gets a visible rank number. Without it, three
		// sorted columns are indistinguishable from three independent ones.
		function paintSortHeaders( scope ) {
			scope.querySelectorAll( 'th.fdk-sortable' ).forEach( function ( th ) {
				var col = th.getAttribute( 'data-col' );
				var at = -1;
				var i;
				for ( i = 0; i < state.sorts.length; i++ ) {
					if ( state.sorts[ i ].key === col ) {
						at = i;
						break;
					}
				}
				var badge = th.querySelector( '.fdk-sort-rank' );
				if ( -1 === at ) {
					th.setAttribute( 'aria-sort', 'none' );
					if ( badge ) {
						badge.parentNode.removeChild( badge );
					}
					return;
				}
				th.setAttribute( 'aria-sort', 'asc' === state.sorts[ at ].dir ? 'ascending' : 'descending' );
				if ( state.sorts.length > 1 ) {
					if ( ! badge ) {
						badge = document.createElement( 'span' );
						badge.className = 'fdk-sort-rank';
						badge.setAttribute( 'aria-hidden', 'true' );
						th.appendChild( badge );
					}
					badge.textContent = String( at + 1 );
				} else if ( badge ) {
					badge.parentNode.removeChild( badge );
				}
			} );
		}

		// Bind click + Enter/Space to a header, with shift as the "add" modifier.
		function bindSortHeader( th, run ) {
			th.addEventListener( 'click', function ( e ) {
				run( th.getAttribute( 'data-col' ), !! e.shiftKey );
			} );
			th.addEventListener( 'keydown', function ( e ) {
				if ( 'Enter' === e.key || ' ' === e.key ) {
					e.preventDefault();
					run( th.getAttribute( 'data-col' ), !! e.shiftKey );
				}
			} );
		}

		// Column sorting, server mode: the server orders the query; a header
		// click refetches page 1. (Only server-sortable columns get the
		// fdk-sortable class in this mode — see FileDeck_Render.)
		if ( serverMode ) {
			root.querySelectorAll( 'th.fdk-sortable' ).forEach( function ( th ) {
				bindSortHeader( th, function ( col, additive ) {
					updateSorts( col, additive );
					paintSortHeaders( root );
					state.page = 1;
					applyServer( false );
				} );
			} );
			paintSortHeaders( root );
		}

		// Column sorting, inline mode (table + folders layouts): reorder the
		// pre-rendered DOM rows.
		root.querySelectorAll( 'table.fdk-table' ).forEach( function ( table ) {
			if ( serverMode ) {
				return;
			}
			var tbody = table.querySelector( 'tbody' );
			var tableRows = Array.prototype.slice.call( tbody.querySelectorAll( 'tr' ) );

			// Compare on the whole stack, falling through to the next key only
			// when the current one ties. An empty stack leaves the load order
			// alone, which is what makes restoring "no sort" work.
			function compareRows( a, b ) {
				for ( var i = 0; i < state.sorts.length; i++ ) {
					var col = state.sorts[ i ].key;
					var dir = 'asc' === state.sorts[ i ].dir ? 1 : -1;
					var sel = 'td[data-col="' + col + '"]';
					var ac = a.querySelector( sel );
					var bc = b.querySelector( sel );
					var av = ac ? ac.getAttribute( 'data-sort' ) || '' : '';
					var bv = bc ? bc.getAttribute( 'data-sort' ) || '' : '';
					var numeric = [ 'size', 'downloads', 'id' ].indexOf( col ) !== -1;
					var r = numeric
						? ( parseFloat( av || '0' ) - parseFloat( bv || '0' ) )
						: av.localeCompare( bv );
					if ( r ) {
						return r * dir;
					}
				}
				return 0;
			}

			function resort() {
				paintSortHeaders( table );
				if ( ! state.sorts.length ) {
					return;
				}
				tableRows.sort( compareRows );
				tableRows.forEach( function ( row ) {
					tbody.appendChild( row );
				} );
				// Re-sync the master row list to the new DOM order so
				// pagination slices the sorted order, not the load order.
				rows.sort( function ( a, b ) {
					/* eslint-disable no-bitwise */
					return ( a.compareDocumentPosition( b ) & Node.DOCUMENT_POSITION_FOLLOWING ) ? -1 : 1;
				} );
			}

			table.querySelectorAll( 'th.fdk-sortable' ).forEach( function ( th ) {
				bindSortHeader( th, function ( col, additive ) {
					updateSorts( col, additive );
					resort();
					apply();
				} );
			} );

			// Restore a sort carried in the URL, so a shared link reproduces the
			// order it was shared in and not just the filters.
			resort();
		} );

		// ---- Preview lightbox ----
		var previewModal = root.querySelector( '.fdk-preview-modal' );
		if ( previewModal ) {
			root.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest ? e.target.closest( '.fdk-preview-btn' ) : null;
				if ( ! btn ) {
					return;
				}
				// Every kind below ends in a src — an iframe given a
				// "javascript:" one runs it in this page's origin — and a
				// document's own content can carry a button like this one: no
				// http(s) URL, no preview. The kinds that frame it are held to
				// frameUrl() below.
				var src = safeUrl( btn.getAttribute( 'data-src' ) );
				if ( ! src ) {
					return;
				}
				var kind = btn.getAttribute( 'data-kind' );
				var body = previewModal.querySelector( '.fdk-preview-body' );
				body.innerHTML = '';

				var node;
				if ( kind === 'image' ) {
					node = document.createElement( 'img' );
					node.src = src;
					node.alt = '';
				} else if ( kind === 'audio' ) {
					node = document.createElement( 'audio' );
					node.controls = true;
					node.src = src;
				} else if ( kind === 'video' ) {
					node = document.createElement( 'video' );
					node.controls = true;
					node.src = src;
				} else {
					// data-page is set transiently by the hit-navigation button;
					// browser PDF viewers open at #page=N and ignore it otherwise.
					var atPage = parseInt( btn.getAttribute( 'data-page' ), 10 );
					if ( ! ( atPage > 0 ) ) {
						atPage = 0;
					}
					// Somewhere on this site that is not a document (see
					// frameUrl()): open it the way a link to it would, in a
					// tab of its own, rather than in a frame on this page.
					var frameSrc = frameUrl( src );
					if ( ! frameSrc ) {
						window.open( src, '_blank', 'noopener' );
						return;
					}
					// Extension point. The Publish embed registers a renderer
					// here because its iframe is sandboxed, and Chrome will not
					// run its PDF viewer inside a sandboxed frame. Undefined
					// everywhere else, so ordinary library pages keep using the
					// browser's own viewer — the better experience wherever it
					// is actually allowed to load.
					if (
						'function' === typeof window.filedeckPreviewRenderer &&
						window.filedeckPreviewRenderer( body, frameSrc, atPage )
					) {
						previewModal.hidden = false;
						document.body.classList.add( 'fdk-modal-open' );
						return;
					}
					node = document.createElement( 'iframe' );
					node.src = atPage > 0 ? frameSrc.split( '#' )[ 0 ] + '#page=' + atPage : frameSrc;
					node.setAttribute( 'title', l10nText( 'previewTitle', 'Document preview' ) );
				}
				body.appendChild( node );
				if ( 'IFRAME' === node.tagName ) {
					guardFrame( node );
				}
				previewModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
			} );

			// ---- Featured-image lightbox (free) ----
			// The anchor's href is the full-size image, so no-JS visitors still
			// get the image; with JS we open it in the shared modal instead.
			root.addEventListener( 'click', function ( e ) {
				var zoom = e.target.closest ? e.target.closest( 'a.fdk-img-zoom' ) : null;
				if ( ! zoom ) {
					return;
				}
				e.preventDefault();
				var full = safeUrl( zoom.getAttribute( 'href' ) );
				if ( ! full ) {
					return;
				}
				var body = previewModal.querySelector( '.fdk-preview-body' );
				body.innerHTML = '';
				var img = document.createElement( 'img' );
				img.src = full;
				img.alt = '';
				body.appendChild( img );
				previewModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
			} );
		}

		// ---- Lead capture ----
		var leadModal = root.querySelector( '.fdk-lead-modal' );
		var pendingDoc = null;
		var pendingZip = false;
		// A supporting file's id (data-file), so a lead submitted for it sends
		// the visitor to that file rather than the document's main one.
		var pendingFile = '';
		function withPendingFile( url ) {
			if ( ! pendingFile || ! url ) {
				return url;
			}
			return url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'file=' + encodeURIComponent( pendingFile );
		}

		// ---- Bot check (Turnstile) ----
		// Registered before every other download gate so the chain runs
		// bot check → terms → form → lead. The grant is a server-side cookie
		// (like the form gate), so once it exists nothing here re-fires and no
		// token has to ride the URLs the later gates build.
		var botgateOn = root.getAttribute( 'data-botgate' ) === '1';
		var botgateModal = root.querySelector( '.fdk-botgate-modal' );

		if ( botgateOn && botgateModal ) {
			var bgGranted = false;
			var bgLink = null;
			var bgWidgetId = null;
			var bgMsg = botgateModal.querySelector( '.fdk-botgate-msg' );
			var bgBusy = false;

			// Turnstile and reCAPTCHA v2 expose the same two calls we use —
			// render( el, { sitekey, callback } ) and reset( id ) — so one code
			// path drives either. Resolved on each use rather than cached: the
			// vendor script loads async and may not be there yet on first look.
			function bgCaptcha() {
				return 'recaptcha' === root.getAttribute( 'data-botgate-provider' )
					? window.grecaptcha
					: window.turnstile;
			}

			function bgFail( text ) {
				bgBusy = false;
				if ( bgMsg ) {
					bgMsg.textContent = text || ( window.filedeckL10n && filedeckL10n.leadError ) || 'Something went wrong. Please try again.';
					bgMsg.hidden = false;
				}
				var cap = bgCaptcha();
				if ( null !== bgWidgetId && cap ) {
					cap.reset( bgWidgetId );
				}
			}

			function bgVerify( token ) {
				if ( bgBusy ) {
					return;
				}
				var bgUrl = routeFor( root, 'data-botgate-url', 'botgate' );
				if ( ! bgUrl ) {
					bgFail();
					return;
				}
				bgBusy = true;
				fetch( bgUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { token: token } )
				} )
					.then( function ( r ) {
						return r.json().catch( function () { return null; } ).then( function ( d ) {
							return { ok: r.ok, data: d };
						} );
					} )
					.then( function ( res ) {
						if ( ! res.ok || ! res.data || ! res.data.granted ) {
							bgFail( res.data && res.data.message );
							return;
						}
						bgBusy = false;
						bgGranted = true;
						closeModals();
						// Hand the click back to the rest of the chain (terms,
						// form, lead capture — or the plain navigation).
						if ( bgLink ) {
							bgLink.click();
						}
					} )
					.catch( function () {
						bgFail();
					} );
			}

			root.addEventListener( 'click', function ( e ) {
				if ( bgGranted ) {
					return;
				}
				// The zip button too: the /zip route runs the same per-document
				// gate, and skipping the challenge there would produce an
				// empty archive rather than a refusal.
				var link = e.target.closest ? e.target.closest( 'a.fdk-dl, a.fdk-title-dl, .fdk-zip-btn' ) : null;
				if ( ! link ) {
					return;
				}
				e.preventDefault();
				// stopImmediatePropagation, not stopPropagation: the bot gate,
				// form gate and terms gate are three capture listeners on THIS
				// SAME element, and stopPropagation only stops an event moving
				// to OTHER elements. All three used to open at once. That is
				// worse than untidy — the terms gate navigates by itself rather
				// than replaying the click, so a visitor could complete terms
				// and be sent to the download with no Turnstile grant, arriving
				// at a 403 instead of a file. One gate takes the click, then
				// hands it on with link.click() when it completes.
				e.stopImmediatePropagation();
				bgLink = link;
				botgateModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
				var captcha = bgCaptcha();
				if ( ! captcha || ! captcha.render ) {
					bgFail( ( window.filedeckL10n && filedeckL10n.leadError ) || 'The check could not load. Please reload the page.' );
					return;
				}
				if ( null === bgWidgetId ) {
					bgWidgetId = captcha.render( botgateModal.querySelector( '.fdk-botgate-widget' ), {
						sitekey: root.getAttribute( 'data-botgate-key' ),
						callback: bgVerify
					} );
				} else {
					captcha.reset( bgWidgetId );
				}
			}, true );
		}

		// ---- Third-party form gate ----
		// The server refuses downloads until the visitor's form submission has
		// minted a grant. Form plugins each submit over their own AJAX and own
		// their confirmation markup, so rather than hooking four different
		// success events this polls a status route while the dialog is open —
		// plugin-agnostic, and it survives a form plugin changing its internals.
		var formgateOn = root.getAttribute( 'data-formgate' ) === '1';
		var formgateModal = root.querySelector( '.fdk-formgate-modal' );
		var formgateOk = false;

		if ( formgateOn && formgateModal ) {
			var fgEl = null;
			var fgTimer = null;

			function fgStopPolling() {
				if ( fgTimer ) {
					clearInterval( fgTimer );
					fgTimer = null;
				}
			}

			function fgPoll() {
				var fgUrl = routeFor( root, 'data-formgate-url', 'formgate' );
				if ( ! fgUrl ) {
					fgStopPolling();
					return;
				}
				fetch( fgUrl, { credentials: 'same-origin' } )
					.then( function ( r ) { return r.ok ? r.json() : null; } )
					.then( function ( d ) {
						if ( ! d || ! d.granted ) {
							return;
						}
						formgateOk = true;
						fgStopPolling();
						closeModals();
						// Replay the click rather than navigating: the next gate
						// in the chain (terms, lead capture) — or the zip builder,
						// or the plain navigation — takes over from here.
						if ( fgEl ) {
							fgEl.click();
						}
					} )
					.catch( function () {} );
			}

			// Capture phase. The zip button is covered too — its route runs the
			// same per-document gate, and skipping the dialog there would
			// produce an empty archive rather than a refusal.
			root.addEventListener( 'click', function ( e ) {
				if ( formgateOk ) {
					return;
				}
				var link = e.target.closest ? e.target.closest( 'a.fdk-dl, a.fdk-title-dl, .fdk-zip-btn' ) : null;
				if ( ! link ) {
					return;
				}
				if ( link.classList.contains( 'fdk-zip-btn' ) && ! selectedIds().length ) {
					return; // Nothing selected — let the zip button's own no-op run.
				}
				e.preventDefault();
				// See the bot gate above: same-element capture listeners, so
				// only stopImmediatePropagation keeps the gates sequential.
				e.stopImmediatePropagation();
				fgEl = link;
				formgateModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
				fgStopPolling();
				fgTimer = setInterval( fgPoll, 1500 );
			}, true );

			// Stop polling when the dialog is dismissed.
			formgateModal.addEventListener( 'click', function ( e ) {
				if ( e.target.closest && e.target.closest( '.fdk-modal-close' ) ) {
					fgStopPolling();
				}
			} );
			document.addEventListener( 'keydown', function ( e ) {
				if ( 'Escape' === e.key ) {
					fgStopPolling();
				}
			} );
		}

		// ---- Mailing-list (subscriber) gate ----
		// Per document, unlike the gates above, so the markup carries no
		// marker: a click first asks the status route whether the document
		// (or, for the zip, any selected one) is subscribers-only. Not gated,
		// or already verified: the click goes on to the next gate untouched.
		// Registered before the terms gate because that one navigates by
		// itself instead of replaying the click.
		var listgateOn = root.getAttribute( 'data-listgate' ) === '1';
		var listgateModal = root.querySelector( '.fdk-listgate-modal' );

		if ( listgateOn && listgateModal ) {
			var lgOk = false;
			var lgPass = null;
			var lgEl = null;
			var lgTimer = null;
			var lgBusy = false;
			var lgForm = listgateModal.querySelector( '.fdk-listgate-form' );
			var lgMsg = listgateModal.querySelector( '.fdk-listgate-msg' );
			var lgSub = listgateModal.querySelector( '.fdk-listgate-subscribe' );
			var lgOptin = listgateModal.querySelector( '.fdk-listgate-optin' );
			var lgEmailMode = 'typed' !== root.getAttribute( 'data-listgate-mode' );
			// Document sets the server has said are not gated: asked once.
			var lgFree = {};

			function lgUrl( query ) {
				var u = routeFor( root, 'data-listgate-url', 'listgate' );
				return u && query ? u + ( u.indexOf( '?' ) === -1 ? '?' : '&' ) + query : u;
			}

			function lgSay( text ) {
				if ( lgMsg ) {
					lgMsg.textContent = text || ( window.filedeckL10n && filedeckL10n.leadError ) || 'Something went wrong. Please try again.';
					lgMsg.hidden = false;
				}
			}

			function lgStopPolling() {
				if ( lgTimer ) {
					clearInterval( lgTimer );
					lgTimer = null;
				}
			}

			// Verified: close the dialog and hand the click back to the chain.
			function lgUnlock() {
				lgOk = true;
				lgStopPolling();
				closeModals();
				if ( lgEl ) {
					lgPass = lgEl;
					lgEl.click();
				}
			}

			// Email mode: the emailed link sets the grant in this browser
			// (usually another tab), so watch for it while the dialog is open.
			function lgPoll() {
				var u = lgUrl( '' );
				if ( ! u ) {
					lgStopPolling();
					return;
				}
				restFetch( u, { credentials: 'same-origin' } )
					.then( function ( r ) { return r.ok ? r.json() : null; } )
					.then( function ( d ) {
						if ( d && d.granted ) {
							lgUnlock();
						}
					} )
					.catch( function () {} );
			}

			function lgOpen( el ) {
				lgEl = el;
				if ( lgMsg ) {
					lgMsg.hidden = true;
				}
				listgateModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
				var input = listgateModal.querySelector( 'input[type="email"]' );
				if ( input ) {
					input.focus();
				}
			}

			root.addEventListener( 'click', function ( e ) {
				if ( lgOk ) {
					return;
				}
				var link = e.target.closest ? e.target.closest( 'a.fdk-dl, a.fdk-title-dl, .fdk-zip-btn' ) : null;
				if ( ! link ) {
					return;
				}
				if ( lgPass === link ) {
					lgPass = null; // Our own replay: let it through to the next gate.
					return;
				}
				var isZip = link.classList.contains( 'fdk-zip-btn' );
				var docs = isZip ? selectedIds().join( ',' ) : ( link.getAttribute( 'data-doc' ) || '' );
				if ( ! docs || lgFree[ docs ] ) {
					return;
				}
				e.preventDefault();
				// Same-element capture listeners: keep the gates sequential.
				e.stopImmediatePropagation();
				var u = lgUrl( 'docs=' + encodeURIComponent( docs ) );
				if ( ! u ) {
					return;
				}
				restFetch( u, { credentials: 'same-origin' } )
					.then( function ( r ) { return r.ok ? r.json() : null; } )
					.then( function ( d ) {
						if ( d && d.granted ) {
							lgOk = true;
						}
						if ( d && ! d.gated ) {
							lgFree[ docs ] = true;
						}
						if ( d && ( d.granted || ! d.gated ) ) {
							lgPass = link;
							link.click();
							return;
						}
						lgOpen( link );
						if ( ! d ) {
							lgSay();
						}
					} )
					.catch( function () {
						lgOpen( link );
						lgSay();
					} );
			}, true );

			function lgSubmit( path ) {
				var input = listgateModal.querySelector( 'input[type="email"]' );
				var email = input ? input.value.trim() : '';
				var u = lgUrl( '' );
				if ( lgBusy || ! email || ! u ) {
					if ( input && ! email ) {
						input.focus();
					}
					return;
				}
				lgBusy = true;
				if ( lgMsg ) {
					lgMsg.hidden = true;
				}
				restFetch( u + path, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { email: email, return: window.location.href } )
				} )
					.then( function ( r ) {
						return r.json().catch( function () { return null; } ).then( function ( d ) {
							return { ok: r.ok, data: d };
						} );
					} )
					.then( function ( res ) {
						lgBusy = false;
						var d = res.data || {};
						if ( ! res.ok ) {
							lgSay( d.message );
							return;
						}
						if ( d.granted ) {
							lgUnlock();
							return;
						}
						lgSay( d.message );
						// Offer to subscribe wherever the answer might be "not yet".
						if ( lgSub && ( 'none' === d.state || 'sent' === d.state ) && '' === path ) {
							lgSub.hidden = false;
							if ( lgOptin ) {
								lgOptin.hidden = false;
							}
						}
						if ( lgEmailMode ) {
							lgStopPolling();
							lgTimer = setInterval( lgPoll, 3000 );
						}
					} )
					.catch( function () {
						lgBusy = false;
						lgSay();
					} );
			}

			if ( lgForm ) {
				lgForm.addEventListener( 'submit', function ( e ) {
					e.preventDefault();
					lgSubmit( '' );
				} );
			}
			if ( lgSub ) {
				lgSub.addEventListener( 'click', function () {
					lgSubmit( '/subscribe' );
				} );
			}
			listgateModal.addEventListener( 'click', function ( e ) {
				if ( e.target.closest && e.target.closest( '.fdk-modal-close' ) ) {
					lgStopPolling();
				}
			} );
			document.addEventListener( 'keydown', function ( e ) {
				if ( 'Escape' === e.key ) {
					lgStopPolling();
				}
			} );
		}

		// ---- Terms-agreement gate ----
		// The server refuses any download without an acceptance token, so this
		// intercepts first and hands the token on. When lead capture is also
		// active the two chain: terms, then details, then the download — and the
		// token rides along on the URL the lead endpoint returns.
		var termsOn = root.getAttribute( 'data-terms' ) === '1';
		var termsModal = root.querySelector( '.fdk-terms-modal' );
		var termsToken = '';

		function withTermsToken( url ) {
			if ( ! termsToken || ! url ) {
				return url;
			}
			// filedeck_tt, not fdk_tt: the fdk_ prefix is retired for query
			// params (it survives only for CSS classes, data-fdk-* attributes
			// and the signed-link params). The server still accepts the old
			// name for one release, so a cached page keeps working.
			return url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'filedeck_tt=' + encodeURIComponent( termsToken );
		}

		if ( termsOn && termsModal ) {
			var termsPendingHref = '';
			var termsPendingDoc = null;
			var termsPendingFile = '';
			var termsPendingZip = false;

			// Capture phase: run ahead of the lead handler bound on the same root.
			// The zip button is intercepted too: the /zip route runs the same
			// per-document gate, so an unaccepted zip would come back empty
			// rather than asking for the acceptance.
			root.addEventListener( 'click', function ( e ) {
				if ( termsToken ) {
					return; // Already agreed this page view (the cookie covers the rest).
				}
				var link = e.target.closest ? e.target.closest( 'a.fdk-dl, a.fdk-title-dl, .fdk-zip-btn' ) : null;
				if ( ! link ) {
					return;
				}
				termsPendingZip = link.classList.contains( 'fdk-zip-btn' );
				if ( termsPendingZip && ! selectedIds().length ) {
					return; // Nothing selected — let the zip button's own no-op run.
				}
				e.preventDefault();
				// See the bot gate above: same-element capture listeners, so
				// only stopImmediatePropagation keeps the gates sequential.
				e.stopImmediatePropagation();
				// Where the visitor is sent once they agree: http(s) only.
				termsPendingHref = safeUrl( link.getAttribute( 'href' ) );
				termsPendingDoc = link.getAttribute( 'data-doc' );
				termsPendingFile = link.getAttribute( 'data-file' ) || '';
				termsModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
				var box = termsModal.querySelector( 'input[type="checkbox"]' );
				if ( box ) {
					box.focus();
				}
			}, true );

			var termsForm = termsModal.querySelector( '.fdk-terms-form' );
			var termsMsg = termsModal.querySelector( '.fdk-terms-msg' );
			var termsBusy = false;
			termsForm.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				if ( termsBusy ) {
					return;
				}
				termsBusy = true;
				if ( termsMsg ) {
					termsMsg.hidden = true;
				}
				routeFetch( 'data-terms-url', 'terms', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { doc: parseInt( termsPendingDoc, 10 ) || 0 } )
				} )
					.then( function ( r ) {
						return r.json().catch( function () { return null; } ).then( function ( d ) {
							return { ok: r.ok, data: d };
						} );
					} )
					.then( function ( res ) {
						termsBusy = false;
						if ( ! res.ok || ! res.data || ! res.data.token ) {
							if ( termsMsg ) {
								termsMsg.textContent = ( res.data && res.data.message ) ||
									( window.filedeckL10n && filedeckL10n.leadError ) ||
									'Something went wrong. Please try again.';
								termsMsg.hidden = false;
							}
							return;
						}
						termsToken = res.data.token;
						closeModals();
						if ( leadsOn && leadModal ) {
							// Hand off: the lead flow now owns the click.
							pendingDoc = termsPendingZip ? null : termsPendingDoc;
							pendingFile = termsPendingZip ? '' : termsPendingFile;
							pendingZip = termsPendingZip;
							leadModal.hidden = false;
							document.body.classList.add( 'fdk-modal-open' );
							var first = leadModal.querySelector( 'input' );
							if ( first ) {
								first.focus();
							}
							return;
						}
						if ( termsPendingZip ) {
							// The acceptance cookie set by /terms authorises every
							// document in the archive.
							requestZip( '' );
							return;
						}
						if ( termsPendingHref ) {
							window.location.href = withTermsToken( termsPendingHref );
						}
					} )
					.catch( function () {
						termsBusy = false;
						if ( termsMsg ) {
							termsMsg.textContent = ( window.filedeckL10n && filedeckL10n.leadError ) || 'Something went wrong. Please try again.';
							termsMsg.hidden = false;
						}
					} );
			} );
		}
		if ( leadsOn && leadModal ) {
			root.addEventListener( 'click', function ( e ) {
				var link = e.target.closest ? e.target.closest( 'a.fdk-dl, a.fdk-title-dl' ) : null;
				if ( ! link ) {
					return;
				}
				e.preventDefault();
				pendingDoc = link.getAttribute( 'data-doc' );
				pendingFile = link.getAttribute( 'data-file' ) || '';
				pendingZip = false;
				leadModal.hidden = false;
				document.body.classList.add( 'fdk-modal-open' );
				var first = leadModal.querySelector( 'input' );
				if ( first ) {
					first.focus();
				}
			} );

			var form = leadModal.querySelector( '.fdk-lead-form' );
			var leadMsg = leadModal.querySelector( '.fdk-lead-msg' );
			var leadBusy = false;
			function showLeadError( text ) {
				if ( leadMsg ) {
					leadMsg.textContent = text || ( window.filedeckL10n && filedeckL10n.leadError ) || 'Something went wrong. Please try again.';
					leadMsg.hidden = false;
				}
			}
			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				if ( leadBusy || ( ! pendingDoc && ! pendingZip ) ) {
					return; // Ignore a double-submit while a request is in flight.
				}
				leadBusy = true;
				if ( leadMsg ) {
					leadMsg.hidden = true;
				}
				var submitBtn = form.querySelector( '[type="submit"]' );
				if ( submitBtn ) {
					submitBtn.disabled = true;
				}
				function doneBusy() {
					leadBusy = false;
					if ( submitBtn ) {
						submitBtn.disabled = false;
					}
				}
				var payload = {
					// doc_id 0 = a bulk lead covering the whole zip selection.
					doc_id: pendingZip ? 0 : parseInt( pendingDoc, 10 ),
					name: form.querySelector( '[name="name"]' ).value,
					email: form.querySelector( '[name="email"]' ).value
				};
				routeFetch( 'data-lead-url', 'lead', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( payload )
				} )
					.then( function ( r ) {
						return r.json().catch( function () { return null; } ).then( function ( data ) {
							return { ok: r.ok, data: data };
						} );
					} )
					.then( function ( res ) {
						var data = res.data;
						// The download the answer names is where the visitor is
						// sent: http(s) only, whoever answered.
						var dest = data ? safeUrl( data.url ) : '';
						// A non-2xx (rate limit, expiry) or a body with no token/url is
						// a failure — surface it and keep the modal open, never silently
						// close and swallow the visitor's click.
						if ( ! res.ok || ! data || ( ! data.token && ! dest ) ) {
							showLeadError( data && data.message );
							doneBusy();
							return;
						}
						var wasZip = pendingZip;
						pendingZip = false;
						closeModals();
						if ( wasZip && data.token ) {
							requestZip( data.token );
						} else if ( dest ) {
							window.location.href = withTermsToken( withPendingFile( dest ) );
						}
						doneBusy();
					} )
					.catch( function () {
						showLeadError();
						doneBusy();
					} );
			} );
		}

		// ---- Multi-select zip ----
		var bulkBar = root.querySelector( '.fdk-bulkbar' );

		function selectedIds() {
			return Object.keys( selected ).map( function ( id ) {
				return parseInt( id, 10 );
			} ).filter( Boolean );
		}

		function updateBulkBar() {
			if ( ! bulkBar ) {
				return;
			}
			var ids = selectedIds();
			bulkBar.hidden = ids.length === 0;
			var label = bulkBar.querySelector( '.fdk-bulk-count' );
			if ( label ) {
				label.textContent = ids.length + ' selected';
			}
		}

		root.addEventListener( 'change', function ( e ) {
			if ( e.target && e.target.classList.contains( 'fdk-select' ) ) {
				if ( e.target.checked ) {
					selected[ e.target.value ] = true;
				} else {
					delete selected[ e.target.value ];
				}
				updateBulkBar();
			}
		} );

		// "Download all" on a folder. Deliberately NOT its own download path:
		// it ticks that folder's rows and presses the existing zip button, so
		// it passes the lead-capture, terms and bot gates that button already
		// passes. A parallel path is exactly how a gate gets skipped.
		// "Select all" in the table header. Scoped to its OWN table, so in the
		// folders layout each folder's header box selects that folder rather
		// than the whole library. Only rows that actually have a checkbox are
		// touched — a restricted row has none, and must not become selectable
		// by way of a header control.
		root.addEventListener( 'change', function ( e ) {
			var master = e.target && e.target.classList && e.target.classList.contains( 'fdk-select-all' ) ? e.target : null;
			if ( ! master ) {
				return;
			}
			var table = master.closest ? master.closest( 'table' ) : null;
			if ( ! table ) {
				return;
			}
			Array.prototype.forEach.call( table.querySelectorAll( 'tbody .fdk-select' ), function ( cb ) {
				if ( cb.checked !== master.checked ) {
					cb.checked = master.checked;
					// The bulk bar counts checked boxes on change, so a silent
					// property write would leave it showing a stale total.
					cb.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			} );
		} );

		root.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( '.fdk-folder-zip' ) : null;
			if ( ! btn ) {
				return;
			}
			// It lives inside <summary>; without this the click just toggles
			// the folder open and shut.
			e.preventDefault();
			e.stopPropagation();

			var folder = btn.closest( '.fdk-folder' );
			var zipBtn = root.querySelector( '.fdk-zip-btn' );
			if ( ! folder || ! zipBtn ) {
				return;
			}
			// Gathered from the checkboxes, not from every row: a restricted row
			// renders without one, so it is skipped here as well as refused by
			// the server.
			// VISIBLE rows only. Filtering hides rows with [hidden] rather than
			// removing them, so a search that narrows a folder to 3 of 60 would
			// otherwise zip all 60 — "Download all" meaning something different
			// from what is on screen.
			var boxes = Array.prototype.filter.call(
				folder.querySelectorAll( '.fdk-select' ),
				function ( cb ) {
					var row = cb.closest( 'tr' );
					return ! row || ! row.hidden;
				}
			);
			if ( ! boxes.length ) {
				return;
			}
			selected = {};
			boxes.forEach( function ( cb ) {
				cb.checked = true;
				selected[ cb.value ] = true;
			} );
			root.querySelectorAll( '.fdk-select' ).forEach( function ( cb ) {
				if ( ! selected[ cb.value ] ) {
					cb.checked = false;
				}
			} );
			updateBulkBar();
			zipBtn.click();
		} );

		// Build and download the zip. Hoisted so the lead-capture form handler
		// above can call it once a bulk lead token has been issued.
		function requestZip( leadToken ) {
			var ids = selectedIds();
			var zb = bulkBar ? bulkBar.querySelector( '.fdk-zip-btn' ) : null;
			if ( ! ids.length || ! zb ) {
				return;
			}
			var label = zb.textContent;
			zb.disabled = true;
			routeFetch( 'data-zip-url', 'zip', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( leadToken ? { ids: ids, fdk_lt: leadToken } : { ids: ids } )
			} )
				.then( function ( r ) {
					if ( ! r.ok ) {
						throw new Error( 'zip failed' );
					}
					return r.blob();
				} )
				.then( function ( blob ) {
					var a = document.createElement( 'a' );
					var objUrl = URL.createObjectURL( blob );
					a.href = objUrl;
					a.download = 'documents.zip';
					document.body.appendChild( a );
					a.click();
					a.remove();
					// Release the blob — otherwise each multi-MB zip stays pinned in
					// memory for the page's lifetime. Defer past the click.
					window.setTimeout( function () {
						URL.revokeObjectURL( objUrl );
					}, 0 );
					zb.disabled = false;
				} )
				.catch( function () {
					// Never fail silently: say so on the button, briefly.
					zb.disabled = false;
					zb.textContent = zb.getAttribute( 'data-error-label' ) || 'Download failed — try again';
					window.setTimeout( function () {
						zb.textContent = label;
					}, 4000 );
				} );
		}

		if ( bulkBar ) {
			var zipBtn = bulkBar.querySelector( '.fdk-zip-btn' );
			zipBtn.addEventListener( 'click', function () {
				if ( ! selectedIds().length ) {
					return;
				}
				// A zip must pass the same "leave your details" gate as a single
				// download — open the lead modal first; its submit handler calls
				// requestZip with the issued bulk token.
				if ( leadsOn && leadModal ) {
					pendingZip = true;
					pendingDoc = null;
					pendingFile = '';
					leadModal.hidden = false;
					document.body.classList.add( 'fdk-modal-open' );
					var first = leadModal.querySelector( 'input' );
					if ( first ) {
						first.focus();
					}
					return;
				}
				requestZip( '' );
			} );
		}

		// ---- Modal close handling ----
		function closeModals() {
			root.querySelectorAll( '.fdk-modal' ).forEach( function ( m ) {
				m.hidden = true;
				var body = m.querySelector( '.fdk-preview-body' );
				if ( body ) {
					body.innerHTML = '';
				}
			} );
			document.body.classList.remove( 'fdk-modal-open' );
		}

		root.addEventListener( 'click', function ( e ) {
			if ( e.target.classList && ( e.target.classList.contains( 'fdk-modal' ) || e.target.classList.contains( 'fdk-modal-close' ) ) ) {
				closeModals();
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				closeModals();
			}
		} );

		// ---- Shareable view: "copy link" button ----
		var controls = root.querySelector( '.fdk-controls' );
		if ( '1' === root.getAttribute( 'data-copy-link' ) && controls && window.history && window.history.replaceState && typeof URL !== 'undefined' ) {
			copyBtn = document.createElement( 'button' );
			copyBtn.type = 'button';
			copyBtn.className = 'fdk-copy-link';
			copyBtn.textContent = l10nText( 'copyLink', 'Copy link' );
			copyBtn.setAttribute( 'aria-label', l10nText( 'copyLinkLabel', 'Copy a link to this filtered view' ) );
			// Hidden until something is actually filtered. syncUrl() has not
			// necessarily run yet — a pristine server-mode library skips the
			// initial apply() entirely — so set the state here too.
			copyBtn.hidden = true;
			copyBtn.addEventListener( 'click', function () {
				syncUrl();
				var text = window.location.href;
				var done = function () {
					var prev = copyBtn.textContent;
					copyBtn.textContent = l10nText( 'copied', 'Copied!' );
					window.setTimeout( function () {
						copyBtn.textContent = prev;
					}, 1500 );
				};
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( text ).then( done, done );
				} else {
					var ta = document.createElement( 'textarea' );
					ta.value = text;
					ta.setAttribute( 'readonly', '' );
					ta.style.position = 'absolute';
					ta.style.left = '-9999px';
					document.body.appendChild( ta );
					ta.select();
					try {
						document.execCommand( 'copy' );
					} catch ( err ) {}
					document.body.removeChild( ta );
					done();
				}
			} );
			controls.appendChild( copyBtn );
			syncCopyBtn();
		}

		// ---- Hover preview cards ----
		var hoverCard = null;
		var hoverTimer = null;

		function ensureCard() {
			if ( ! hoverCard ) {
				hoverCard = document.createElement( 'div' );
				hoverCard.className = 'fdk-hovercard';
				hoverCard.hidden = true;
				document.body.appendChild( hoverCard );
			}
			return hoverCard;
		}

		function positionCard( card, x, y ) {
			var pad = 14;
			var w = card.offsetWidth;
			var h = card.offsetHeight;
			var left = x + pad;
			var top = y + pad;
			if ( left + w > window.innerWidth - 8 ) {
				left = x - w - pad;
			}
			if ( top + h > window.innerHeight - 8 ) {
				top = y - h - pad;
			}
			card.style.left = Math.max( 8, left ) + 'px';
			card.style.top = Math.max( 8, top ) + 'px';
		}

		function showCard( row, x, y ) {
			var item = index[ row.getAttribute( 'data-id' ) ];
			if ( ! item || ! item.title ) {
				return;
			}
			var card = ensureCard();
			var meta = [ item.cat, item.type, item.size, item.date ].filter( Boolean ).join( ' · ' );
			var thumb = safeUrl( item.thumb );
			card.innerHTML =
				( thumb ? '<div class="fdk-hc-thumb"><img alt="" /></div>' : '' ) +
				'<div class="fdk-hc-body"><div class="fdk-hc-title"></div><div class="fdk-hc-meta"></div></div>';
			if ( thumb ) {
				card.querySelector( '.fdk-hc-thumb img' ).src = thumb;
			}
			card.querySelector( '.fdk-hc-title' ).textContent = item.title;
			card.querySelector( '.fdk-hc-meta' ).textContent = meta;
			card.hidden = false;
			positionCard( card, x, y );
		}

		var activeRow = null;

		function hideCard() {
			window.clearTimeout( hoverTimer );
			activeRow = null;
			if ( hoverCard ) {
				hoverCard.hidden = true;
			}
		}

		// Hover preview cards are an opt-in setting (Display → Hover preview
		// cards). When off, no listeners are bound, so nothing renders.
		if ( '1' === root.getAttribute( 'data-hovercard' ) ) {
			root.addEventListener( 'mouseover', function ( e ) {
				var row = e.target.closest ? e.target.closest( rowSelector ) : null;
				if ( ! row ) {
					return;
				}
				activeRow = row;
				window.clearTimeout( hoverTimer );
				var mx = e.clientX;
				var my = e.clientY;
				hoverTimer = window.setTimeout( function () {
					// Only show if the cursor is genuinely still on that row — guards
					// against a missed mouseout during the delay leaving a stuck card.
					if ( activeRow === row && row.matches( ':hover' ) ) {
						showCard( row, mx, my );
					}
				}, 220 );
			} );
			root.addEventListener( 'mousemove', function ( e ) {
				if ( hoverCard && ! hoverCard.hidden ) {
					positionCard( hoverCard, e.clientX, e.clientY );
				}
			} );
			root.addEventListener( 'mouseout', function ( e ) {
				var to = e.relatedTarget;
				if ( to && to.closest && to.closest( rowSelector ) ) {
					return;
				}
				hideCard();
			} );
			// The card is anchored to the cursor, so anything that moves the cursor
			// away from the row without a mouseout — leaving the library, scrolling
			// (in the window or any ancestor), or clicking — must dismiss it, or it
			// gets stuck floating on screen.
			root.addEventListener( 'mouseleave', hideCard );
			window.addEventListener( 'scroll', hideCard, true );
			window.addEventListener( 'wheel', hideCard, { passive: true } );
		}

		// ---- Google Analytics 4 events (Pro, opt-in) ----
		// Fires standard GA4 events through the site's own gtag when enabled.
		// No-ops silently if GA isn't installed; no data goes to FileDeck.
		if ( '1' === root.getAttribute( 'data-fdk-ga' ) ) {
			var gaEvent = function ( name, params ) {
				if ( typeof window.gtag === 'function' ) {
					try {
						window.gtag( 'event', name, params || {} );
					} catch ( e ) {}
				}
			};

			root.addEventListener( 'click', function ( e ) {
				var dl = e.target.closest ? e.target.closest( 'a.fdk-dl, a.fdk-title-dl' ) : null;
				if ( dl ) {
					var id = dl.getAttribute( 'data-doc' ) || '';
					var item = id ? index[ id ] : null;
					gaEvent( 'file_download', {
						file_name: dl.getAttribute( 'data-title' ) || '',
						file_extension: ( item && item.type ) ? String( item.type ).toLowerCase() : '',
						// Path only. A protected document's href carries fdk_sig
						// and fdk_exp — a short-lived bearer capability that
						// skips access rules, category passwords, terms and the
						// bot gate. Sending the whole href handed that token to
						// Google, and to everyone with access to the GA
						// property. item_id already identifies the document, so
						// no analytical value is lost.
						link_url: ( dl.getAttribute( 'href' ) || '' ).split( '?' )[ 0 ],
						item_id: id
					} );
					return;
				}
				var pv = e.target.closest ? e.target.closest( '.fdk-preview-btn' ) : null;
				if ( pv ) {
					gaEvent( 'select_content', { content_type: 'filedeck_preview' } );
				}
			} );

			var gaSearchEl = root.querySelector( '.fdk-search' );
			if ( gaSearchEl ) {
				var gaSearchTimer;
				gaSearchEl.addEventListener( 'input', function () {
					window.clearTimeout( gaSearchTimer );
					var q = gaSearchEl.value.trim();
					if ( q.length < 2 ) {
						return;
					}
					// Debounced so a settled query counts once, not every keystroke.
					gaSearchTimer = window.setTimeout( function () {
						gaEvent( 'search', { search_term: q } );
					}, 900 );
				} );
			}
		}

		if ( serverMode && ! ( ( searchInput && searchInput.value.trim() ) || anyFilterActive() || state.sorts.length || state.page > 1 ) ) {
			// Page 1 is already server-rendered; no fetch needed until the
			// visitor searches, filters, sorts or pages.
			setCount( libraryTotal, libraryTotal );
			renderPagination();
			holdShape( false );
		} else {
			apply();
		}
	}

	/**
	 * Match-my-theme contrast guard.
	 *
	 * The match-theme preset inherits the active theme's palette through a
	 * var() fallback chain (see filedeck.css). A chain cannot judge what it
	 * finds: var() has no conditional logic, and themes routinely name a
	 * decorative pastel "accent" — Twenty Twenty-Four's is #cfcabe, Twenty
	 * Twenty-Three's a neon lime, measured at 1.55:1 and 1.25:1 against their
	 * own page background. Adopted as a button fill those are unreadable, and
	 * between them those two themes are ~800k installs.
	 *
	 * So: read what the chain actually resolved to, and when the accent is
	 * unusable, fall back to the theme's OWN text colour paired with its
	 * surface. A dark control on a light page is what most block themes do
	 * anyway, so the library still looks native — better than dropping an
	 * unrelated FileDeck blue into someone else's design.
	 *
	 * That fallback is written as var(--fdk-ink) rather than a literal on
	 * purpose: it stays live, so a theme whose tokens flip under a dark colour
	 * scheme takes the guard's choice with it.
	 */

	// Minimum contrast for an accent to work as a control fill. WCAG 1.4.11
	// asks 3:1 of UI components, which is the right bar here: the job is to
	// catch an inherited colour nobody can read, not to overrule a brand choice
	// for failing AAA. Checking the accent against the SURFACE is enough on its
	// own — an accent too pale for a white page is equally unreadable under a
	// white label, so the one test catches both ends.
	var FDK_MIN_CONTRAST = 3;

	function fdkLuminance( rgb ) {
		var c = rgb.map( function ( v ) {
			v /= 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		} );
		return ( 0.2126 * c[ 0 ] ) + ( 0.7152 * c[ 1 ] ) + ( 0.0722 * c[ 2 ] );
	}

	function fdkContrast( a, b ) {
		var la = fdkLuminance( a );
		var lb = fdkLuminance( b );
		return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
	}

	/**
	 * "rgb(30, 64, 175)" / "rgb(30 64 175 / 50%)" -> [ 30, 64, 175 ].
	 *
	 * Null when nothing resolved or the value is fully transparent — either way
	 * there is no colour to judge, and guessing would be worse than leaving the
	 * theme alone.
	 */
	function fdkParseRgb( value ) {
		var m = /rgba?\(([^)]+)\)/.exec( value || '' );
		if ( ! m ) {
			return null;
		}
		var parts = m[ 1 ].split( /[,\/\s]+/ ).filter( function ( x ) {
			return '' !== x;
		} );
		if ( parts.length < 3 ) {
			return null;
		}
		if ( parts.length > 3 && 0 === parseFloat( parts[ 3 ] ) ) {
			return null;
		}
		return [ parseFloat( parts[ 0 ] ), parseFloat( parts[ 1 ] ), parseFloat( parts[ 2 ] ) ];
	}

	/**
	 * Resolve the FileDeck colour tokens in force on `el` to real rgb triples.
	 *
	 * Read them through a throwaway probe rather than asking for the custom
	 * property directly: a custom property computes to whatever token the chain
	 * landed on — a hex, a named colour, a further var() — whereas `color` and
	 * friends always come back normalised as rgb(). Let the browser parse it.
	 *
	 * @param {Element} el Element carrying the match-theme preset.
	 * @return {{accent:?Array, surface:?Array, ink:?Array, accent2:?Array}} Colours.
	 */
	function fdkResolveTokens( el ) {
		var probe = document.createElement( 'span' );
		probe.setAttribute( 'aria-hidden', 'true' );
		probe.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden;pointer-events:none;';
		probe.style.color = 'var(--fdk-accent)';
		probe.style.backgroundColor = 'var(--fdk-surface)';
		probe.style.borderTopColor = 'var(--fdk-ink)';
		probe.style.outlineColor = 'var(--fdk-accent-2)';
		el.appendChild( probe );
		var cs = window.getComputedStyle( probe );
		var out = {
			accent: fdkParseRgb( cs.color ),
			surface: fdkParseRgb( cs.backgroundColor ),
			ink: fdkParseRgb( cs.borderTopColor ),
			accent2: fdkParseRgb( cs.outlineColor )
		};
		el.removeChild( probe );
		return out;
	}

	/**
	 * Apply the guard to every match-theme container beneath `root`.
	 *
	 * Scoped to [data-preset="match-theme"] rather than to .filedeck because
	 * the preset also dresses the single-download, Ask, submit, login, unlock,
	 * search and subscribe surfaces — all of which can appear on a page with no
	 * library on it at all.
	 *
	 * @param {Element|Document} [root] Scope to search. Defaults to document.
	 */
	function fdkGuardMatchTheme( root ) {
		var scope = ( root && root.querySelectorAll ) ? root : document;
		var sel = '[data-preset="match-theme"]';
		var nodes = Array.prototype.slice.call( scope.querySelectorAll( sel ) );
		if ( 1 === scope.nodeType && scope.matches && scope.matches( sel ) ) {
			nodes.push( scope );
		}
		nodes.forEach( function ( el ) {
			// An accent chosen in Settings → Display arrives as an inline
			// --fdk-accent. That is a deliberate decision; never second-guess it.
			if ( el.style.getPropertyValue( '--fdk-accent' ) ) {
				return;
			}
			if ( el.getAttribute( 'data-fdk-guarded' ) ) {
				return;
			}
			el.setAttribute( 'data-fdk-guarded', '1' );

			var t = fdkResolveTokens( el );
			if ( ! t.accent || ! t.surface ) {
				return;
			}
			if ( fdkContrast( t.accent, t.surface ) >= FDK_MIN_CONTRAST ) {
				return;
			}
			// Try the theme's SECOND brand colour before giving up on colour
			// altogether. Measured on two live Kadence sites: the first palette
			// slot was too pale, and falling straight through to the text colour
			// produced a black-and-white library that reads as "nothing
			// happened" rather than "matched to your site".
			if ( t.accent2 && fdkContrast( t.accent2, t.surface ) >= FDK_MIN_CONTRAST ) {
				el.style.setProperty( '--fdk-accent', 'var(--fdk-accent-2)' );
				return;
			}
			if ( t.ink && fdkContrast( t.ink, t.surface ) >= FDK_MIN_CONTRAST ) {
				el.style.setProperty( '--fdk-accent', 'var(--fdk-ink)' );
				el.style.setProperty( '--fdk-accent-contrast', 'var(--fdk-surface)' );
				return;
			}
			// The theme's own text colour is unreadable on its own surface, so
			// there is nothing native left to borrow. Ours is known-legible.
			el.style.setProperty( '--fdk-accent', '#1e40af' );
			el.style.setProperty( '--fdk-accent-contrast', '#fff' );
		} );
	}

	window.filedeckGuardMatchTheme = fdkGuardMatchTheme;

	/**
	 * Start every library beneath `root` (default: the whole document) that is
	 * not already running, announcing each one with a bubbling `fdk:ready`.
	 *
	 * Public as `window.filedeckInit` so anything that puts a library into the
	 * page AFTER load can start it: page-builder tabs and popups, our own embed
	 * loader, a theme swapping one library for another. Until this existed,
	 * boot() ran once on DOMContentLoaded and nothing else could — so an
	 * injected library rendered perfectly and then did nothing at all. No
	 * search, no filters, no sorting, and no error to explain why.
	 *
	 * Idempotent: a root is stamped `data-fdk-ready` and skipped thereafter, so
	 * calling this again — or over a page already running — cannot double-bind
	 * a control. That matters more than it sounds: a twice-bound sort header
	 * toggles twice per click and reads as a header that ignores you.
	 *
	 * @param {Element|Document} [root] Scope to search. Defaults to document.
	 */
	function filedeckInit( root ) {
		var scope = ( root && root.querySelectorAll ) ? root : document;
		// Before any library starts: the preset dresses surfaces that are not
		// libraries, so this runs over the whole root rather than per-instance.
		fdkGuardMatchTheme( root );
		// Index against EVERY library in the document, not just the ones being
		// started here. fdkIdx namespaces an instance's URL share-state and
		// position is the only stable key (see initLibrary), so a library
		// injected next to two existing ones must be index 2 — counting only
		// its own batch would make it 0 and collide with the first library's
		// bookmarked links.
		Array.prototype.slice.call( document.querySelectorAll( '.filedeck' ) ).forEach( function ( el, i ) {
			if ( scope !== document && el !== scope && ! scope.contains( el ) ) {
				return;
			}
			if ( el.getAttribute( 'data-fdk-ready' ) ) {
				return;
			}
			// Stamped BEFORE initLibrary runs: if one library throws, a later
			// call must not run over its half-attached listeners.
			el.setAttribute( 'data-fdk-ready', '1' );
			initLibrary( el, i );
			el.dispatchEvent( new CustomEvent( 'fdk:ready', { bubbles: true } ) );
		} );
	}

	window.filedeckInit = filedeckInit;

	function boot() {
		filedeckInit( document );
	}

	// ---- Share a document: the per-row Share button + its menu ----
	//
	// Delegated on the document, not per library: the button also sits in the
	// single document page's download block, where there is no .filedeck
	// root, and rows that arrive later (server-mode pages, infinite scroll)
	// must work without re-binding. One menu element, built on first open and
	// re-filled per document, appended to <body> so a fixed-height library or
	// an overflow-hidden card cannot clip it.
	( function () {
		var menu = null;
		var opener = null;
		var copyTimer = null;
		var openedAt = 0;

		function networks() {
			var list = window.filedeckL10n && filedeckL10n.shareNetworks;
			return Array.isArray( list ) ? list : [];
		}

		// The link a Share button hands out: copied, sent to a network, or
		// passed to the share sheet. A document's own content can carry a
		// button dressed like ours, so http(s) only (see safeUrl()).
		function shareUrl( btn ) {
			return btn ? safeUrl( btn.getAttribute( 'data-share-url' ) ) : '';
		}

		function fill( url, title ) {
			var encUrl = encodeURIComponent( url );
			var encTitle = encodeURIComponent( title );
			menu.innerHTML = '';
			networks().forEach( function ( net ) {
				if ( ! net || ! net.key || ! net.label ) {
					return;
				}
				var item;
				if ( 'copy' === net.key ) {
					item = document.createElement( 'button' );
					item.type = 'button';
					item.setAttribute( 'data-share', 'copy' );
				} else if ( 'native' === net.key ) {
					// Only where the browser has a share sheet to open; a
					// "Share…" that does nothing on desktop Chrome is worse
					// than its absence.
					if ( ! navigator.share ) {
						return;
					}
					item = document.createElement( 'button' );
					item.type = 'button';
					item.setAttribute( 'data-share', 'native' );
				} else {
					// A URL template on a scheme we open. The server already
					// filtered these; this is the belt to that brace.
					var href = String( net.url || '' );
					if ( ! /^(https?:\/\/|mailto:)/i.test( href ) ) {
						return;
					}
					href = href.split( '{url}' ).join( encUrl ).split( '{title}' ).join( encTitle );
					item = document.createElement( 'a' );
					item.href = href;
					item.setAttribute( 'data-share', net.key );
					if ( /^https?:/i.test( href ) ) {
						item.target = '_blank';
						item.rel = 'noopener noreferrer';
					}
				}
				item.className = 'fdk-share-item';
				item.setAttribute( 'role', 'menuitem' );
				item.textContent = net.label;
				var li = document.createElement( 'li' );
				li.setAttribute( 'role', 'none' );
				li.appendChild( item );
				menu.appendChild( li );
			} );
		}

		function ensureMenu() {
			if ( menu ) {
				return menu;
			}
			menu = document.createElement( 'ul' );
			menu.className = 'fdk-share-pop';
			menu.setAttribute( 'role', 'menu' );
			menu.setAttribute( 'aria-label', l10nText( 'shareMenu', 'Share this document' ) );
			menu.hidden = true;
			document.body.appendChild( menu );
			return menu;
		}

		function items() {
			return Array.prototype.slice.call( menu.querySelectorAll( '.fdk-share-item' ) );
		}

		function position( btn ) {
			var rect = btn.getBoundingClientRect();
			var scrollX = window.pageXOffset || document.documentElement.scrollLeft || 0;
			var scrollY = window.pageYOffset || document.documentElement.scrollTop || 0;
			var left = rect.left + scrollX;
			var top = rect.bottom + scrollY + 6;
			var w = menu.offsetWidth;
			var h = menu.offsetHeight;
			// Keep it on screen: flip left when it would run off the right
			// edge, flip above when there is no room below. A right-to-left
			// page starts it from the button's right edge instead.
			if ( 'rtl' === window.getComputedStyle( btn ).direction ) {
				left = rect.right + scrollX - w;
				if ( rect.right - w < 8 ) {
					left = Math.min( rect.left + scrollX, window.innerWidth + scrollX - 8 - w );
				}
				left = Math.max( 8 + scrollX, left );
			} else if ( rect.left + w > window.innerWidth - 8 ) {
				left = Math.max( 8 + scrollX, rect.right + scrollX - w );
			}
			if ( rect.bottom + 6 + h > window.innerHeight - 8 && rect.top - 6 - h > 8 ) {
				top = rect.top + scrollY - 6 - h;
			}
			menu.style.left = left + 'px';
			menu.style.top = top + 'px';
		}

		function close( restoreFocus ) {
			if ( ! menu || menu.hidden ) {
				return;
			}
			menu.hidden = true;
			menu.removeAttribute( 'data-scheme' );
			if ( copyTimer ) {
				window.clearTimeout( copyTimer );
				copyTimer = null;
			}
			var was = opener;
			opener = null;
			if ( was ) {
				was.setAttribute( 'aria-expanded', 'false' );
				if ( restoreFocus && was.focus ) {
					was.focus();
				}
			}
		}

		function open( btn ) {
			ensureMenu();
			var url = shareUrl( btn );
			var title = btn.getAttribute( 'data-share-title' ) || document.title;
			if ( ! url ) {
				return;
			}
			fill( url, title );
			if ( ! items().length ) {
				return;
			}
			// Inherit the library's colour scheme: the menu lives in <body>,
			// outside the root the --fdk-* tokens are set on.
			var scoped = btn.closest( '[data-scheme]' );
			if ( scoped ) {
				menu.setAttribute( 'data-scheme', scoped.getAttribute( 'data-scheme' ) );
			}
			opener = btn;
			openedAt = Date.now();
			btn.setAttribute( 'aria-expanded', 'true' );
			menu.hidden = false;
			position( btn );
			// preventScroll: focusing the first item must not scroll the page,
			// because a scroll is what folds the menu away (below) — without
			// it a menu opened near the fold would close itself as it opened.
			try {
				items()[ 0 ].focus( { preventScroll: true } );
			} catch ( err ) {
				items()[ 0 ].focus();
			}
		}

		function copy( item ) {
			var url = shareUrl( opener );
			if ( ! url ) {
				return;
			}
			var label = item.textContent;
			var done = function ( ok ) {
				item.textContent = ok ? l10nText( 'shareCopied', 'Link copied' ) : l10nText( 'shareCopyFail', 'Could not copy — select the link and copy it yourself.' );
				item.classList.toggle( 'is-done', !! ok );
				copyTimer = window.setTimeout( function () {
					item.textContent = label;
					item.classList.remove( 'is-done' );
					if ( ok ) {
						close( true );
					}
				}, 1200 );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( url ).then( function () {
					done( true );
				}, function () {
					done( fallbackCopy( url ) );
				} );
			} else {
				done( fallbackCopy( url ) );
			}
		}

		function fallbackCopy( text ) {
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'absolute';
			ta.style.left = '-9999px';
			document.body.appendChild( ta );
			ta.select();
			var ok = false;
			try {
				ok = document.execCommand( 'copy' );
			} catch ( err ) {
				ok = false;
			}
			document.body.removeChild( ta );
			return ok;
		}

		function nativeShare() {
			var url = shareUrl( opener );
			var title = opener ? opener.getAttribute( 'data-share-title' ) : '';
			if ( ! url || ! navigator.share ) {
				return;
			}
			close( false );
			navigator.share( { title: title, url: url } )[ 'catch' ]( function () {} );
		}

		document.addEventListener( 'click', function ( e ) {
			var t = e.target;
			if ( ! t || ! t.closest ) {
				return;
			}
			var btn = t.closest( '.fdk-share-btn' );
			if ( btn ) {
				e.preventDefault();
				if ( opener === btn ) {
					close( true );
				} else {
					close( false );
					open( btn );
				}
				return;
			}
			if ( ! menu || menu.hidden ) {
				return;
			}
			var item = t.closest( '.fdk-share-item' );
			if ( item && menu.contains( item ) ) {
				var kind = item.getAttribute( 'data-share' );
				if ( 'copy' === kind ) {
					e.preventDefault();
					copy( item );
				} else if ( 'native' === kind ) {
					e.preventDefault();
					nativeShare();
				} else {
					// A real link: let it open, then put the menu away.
					close( false );
				}
				return;
			}
			if ( ! menu.contains( t ) ) {
				close( false );
			}
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( ! menu || menu.hidden ) {
				return;
			}
			if ( 'Escape' === e.key ) {
				e.preventDefault();
				close( true );
				return;
			}
			var list = items();
			var i = list.indexOf( document.activeElement );
			if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) {
				e.preventDefault();
				var next = 'ArrowDown' === e.key ? ( i + 1 ) % list.length : ( i - 1 + list.length ) % list.length;
				list[ next ].focus();
			} else if ( 'Home' === e.key ) {
				e.preventDefault();
				list[ 0 ].focus();
			} else if ( 'End' === e.key ) {
				e.preventDefault();
				list[ list.length - 1 ].focus();
			} else if ( 'Tab' === e.key ) {
				// Tabbing out of the menu is leaving it.
				close( false );
			}
		} );

		// The menu is anchored to where the button WAS; rather than chase it,
		// fold it away when the page moves under it.
		window.addEventListener( 'resize', function () {
			close( false );
		} );
		document.addEventListener( 'scroll', function ( e ) {
			if ( ! menu || menu.hidden ) {
				return;
			}
			// A browser that ignores preventScroll still nudges the page on
			// focus; give the open a moment before a scroll counts.
			if ( Date.now() - openedAt < 300 ) {
				return;
			}
			if ( e.target && e.target.nodeType === 1 && menu.contains( e.target ) ) {
				return;
			}
			close( false );
		}, true );
	}() );

	// Inline embed full-screen toggle. Delegated on the document because embeds
	// appear on pages with no .filedeck library container at all.
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.fdk-embed-fs' ) : null;
		if ( ! btn ) {
			return;
		}
		var frame = btn.closest( '.fdk-embed-frame' );
		if ( ! frame ) {
			return;
		}
		if ( document.fullscreenElement || document.webkitFullscreenElement ) {
			( document.exitFullscreen || document.webkitExitFullscreen ).call( document );
			return;
		}
		var request = frame.requestFullscreen || frame.webkitRequestFullscreen;
		if ( request ) {
			request.call( frame );
		}
	} );

	// Popup embeds (mode="popup"): a trigger button opens the <dialog>; the
	// media is lazy — data-fdk-src becomes src on first open, and pdf.js
	// containers boot on the fdk:embed-open event. Delegated on the document
	// for the same reason as the full-screen handler.
	document.addEventListener( 'click', function ( e ) {
		var closer = e.target.closest ? e.target.closest( '.fdk-embed-dialog-close' ) : null;
		if ( closer ) {
			var openDialog = closer.closest( 'dialog' );
			if ( openDialog && openDialog.close ) {
				openDialog.close();
			}
			return;
		}

		// Clicking the backdrop: the dialog element itself is the target.
		if ( e.target.classList && e.target.classList.contains( 'fdk-embed-dialog' ) && e.target.close ) {
			e.target.close();
			return;
		}

		var trigger = e.target.closest ? e.target.closest( '.fdk-embed-open' ) : null;
		if ( ! trigger ) {
			return;
		}
		var fig = trigger.closest( '.fdk-embed' );
		var dialog = fig && fig.querySelector( 'dialog.fdk-embed-dialog' );
		if ( ! dialog || ! dialog.showModal ) {
			return;
		}
		dialog.querySelectorAll( '[data-fdk-src]:not(.fdk-pdfjs)' ).forEach( function ( media ) {
			// An iframe given a "javascript:" src runs it in this page's
			// origin, and anyone who can publish a post can write this
			// markup: http(s) only, and anything but an image or a player
			// is held to frameUrl() as the frame it would be.
			var raw = media.getAttribute( 'data-fdk-src' );
			var mediaSrc = /^(IMG|AUDIO|VIDEO)$/.test( media.tagName ) ? safeUrl( raw ) : frameUrl( raw );
			if ( mediaSrc ) {
				media.src = mediaSrc;
			}
			media.removeAttribute( 'data-fdk-src' );
		} );
		dialog.showModal();
		dialog.dispatchEvent( new CustomEvent( 'fdk:embed-open', { bubbles: true } ) );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
