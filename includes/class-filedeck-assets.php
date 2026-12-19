<?php
/**
 * Frontend asset loading.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Assets.
 */
class FileDeck_Assets {

	/**
	 * Other network sites' routes, recorded as their shared libraries render
	 * on this page (see note_shared_library()), keyed by blog ID.
	 *
	 * @var array<int,array<string,string>>
	 */
	protected static $shared_endpoints = array();

	/**
	 * Those same sites' frame_bases(), recorded alongside, keyed by blog ID.
	 *
	 * @var array<int,string[]>
	 */
	protected static $shared_frame_bases = array();

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register' ) );
		add_action( 'wp_footer', array( __CLASS__, 'maybe_enqueue' ), 1 );
		if ( is_multisite() ) {
			add_filter( 'filedeck_library_data', array( __CLASS__, 'note_shared_library' ), 1 );
		}
	}

	/**
	 * Where filedeck.js sends the library's own requests: its REST routes, by
	 * name, on this site.
	 *
	 * The script takes every request address from here and never from the
	 * markup. kses keeps any data-* attribute an Author or Contributor writes
	 * and never looks at what is in one, so a post can carry an element
	 * dressed as a library root whose data-library-url names someone else's
	 * server — and what that route answers is poured into innerHTML, and the
	 * address the lead route answers with is where the visitor is sent. The
	 * data-*-url attributes a root carries still say WHICH features it uses;
	 * where the requests go comes from PHP.
	 *
	 * Only routes this build ships are listed, the same rule the root's own
	 * attributes follow: the free edition strips the Pro ones. (semantic is
	 * listed whenever its module is present, although its routes register on
	 * the AI tier only; a root asks for it only when semantic search is on.)
	 *
	 * @return array<string,string> Route name => URL.
	 */
	public static function endpoints() {
		$routes = array( 'library' => 'library' );
		if ( class_exists( 'FileDeck_Search' ) ) {
			$routes['search'] = 'search';
		}
		if ( class_exists( 'FileDeck_Vectors' ) ) {
			$routes['semantic'] = 'semantic';
		}
		if ( class_exists( 'FileDeck_Zip' ) ) {
			$routes['zip'] = 'zip';
		}
		if ( class_exists( 'FileDeck_Leads' ) ) {
			$routes['lead'] = 'lead';
		}
		if ( class_exists( 'FileDeck_Terms' ) ) {
			$routes['terms'] = 'terms';
		}
		if ( class_exists( 'FileDeck_Botgate' ) ) {
			$routes['botgate'] = 'botcheck';
		}
		if ( class_exists( 'FileDeck_Formgate' ) ) {
			$routes['formgate'] = 'formgate';
		}
		if ( class_exists( 'FileDeck_Listgate' ) ) {
			$routes['listgate'] = 'listgate';
		}
		// The "Was this helpful?" vote FileDeck_Feedback inlines onto this
		// script: it sits on a single document's page, right under the
		// document's own Author-written body, so the same rule applies.
		if ( class_exists( 'FileDeck_Feedback' ) ) {
			$routes['feedback'] = 'feedback';
		}

		$out = array();
		foreach ( $routes as $name => $route ) {
			$out[ $name ] = esc_url_raw( rest_url( 'filedeck/v1/' . $route ) );
		}
		return $out;
	}

	/**
	 * Where this site serves the files a library shows, for the scripts'
	 * frame rule.
	 *
	 * WordPress lets a site's own pages frame wp-admin and the login screen
	 * (X-Frame-Options: SAMEORIGIN), so an iframe on one of this site's pages
	 * that could point anywhere on this origin could be laid, unseen, over
	 * the next click of whoever is signed in. What a preview button or a
	 * viewer container frames is markup an Author can write, so on this
	 * origin the scripts frame a URL only when it starts with one of these:
	 * the uploads directory, and FileDeck's own REST namespace — between them
	 * every file a library previews (the upload itself, the signed download,
	 * the view-only stream). A URL on another origin is that server's to
	 * allow or refuse; and because a redirect, from there or from a download
	 * route, can still land a frame back on this origin, the scripts hold
	 * the document a frame lands on to the same list (guardFrame() in
	 * filedeck.js).
	 *
	 * @return string[] URL prefixes, each ending in "/".
	 */
	public static function frame_bases() {
		$bases   = array( esc_url_raw( rest_url( 'filedeck/v1/' ) ) );
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['baseurl'] ) ) {
			$bases[] = esc_url_raw( trailingslashit( $uploads['baseurl'] ) );
		}
		return $bases;
	}

	/**
	 * Record a shared library's home routes while it renders.
	 *
	 * A multisite shared library ([filedeck site="2"]) is rendered switched to
	 * the site it belongs to, and its search, pages and gates answer THERE —
	 * its root's data-*-url attributes name that site's routes, not this
	 * one's. endpoints() only knows this site, so the script would send them
	 * to the wrong library. The root's attributes are applied through
	 * filedeck_library_data inside that switched render, which makes this the
	 * one moment rest_url() gives exactly the addresses the root carries; they
	 * are printed beside the script (maybe_enqueue()), and the script accepts
	 * a root's own address only when it is one of them.
	 *
	 * Its previews are that site's files too, which on a network in
	 * subdirectories share this page's origin, so that site's frame_bases()
	 * are recorded with them.
	 *
	 * Recording a route never widens what can answer: every entry is
	 * FileDeck's own route, or an uploads directory, on a site of this
	 * network.
	 *
	 * @param array $data Attribute map (returned untouched).
	 * @return array
	 */
	public static function note_shared_library( $data ) {
		// is_multisite() first: ms_is_switched() only exists on a network.
		if ( is_multisite() && ms_is_switched() ) {
			$blog = get_current_blog_id();
			if ( ! isset( self::$shared_endpoints[ $blog ] ) ) {
				self::$shared_endpoints[ $blog ]   = self::endpoints();
				self::$shared_frame_bases[ $blog ] = self::frame_bases();
			}
		}
		return $data;
	}

	/**
	 * The filedeckL10n data filedeck.js expects: its strings, the share
	 * networks, where its requests go (endpoints()) and what it may frame
	 * (frame_bases()). One source: the
	 * normal enqueue path localizes them here, and the Pro embed view (which
	 * prints its assets manually because it never loads the theme) inlines
	 * the same array — the two must not drift, and the embed's library needs
	 * the endpoints as much as any other.
	 *
	 * @return array<string,mixed>
	 */
	public static function l10n() {
		return array(
			// The library's REST routes on this site, and those of any shared
			// library rendered from another network site (filled in at the
			// footer, once they are known — see maybe_enqueue()).
			'endpoints'       => self::endpoints(),
			'sharedEndpoints' => array(),
			// Where, on this origin, a preview may be framed (and a shared
			// library's sites' too, joined at the footer the same way).
			'frameBases'      => self::frame_bases(),
			// Fallback shown only when the server returned no message (network
			// failure); a rate-limit/expiry error carries its own localized text.
			'leadError' => __( 'Something went wrong. Please try again.', 'filedeck' ),
			/* translators: %d page number a content-search match was found on. */
			'hitPage'   => __( 'Found on page %d', 'filedeck' ),
			/* translators: %d page number to open a document preview at. */
			'openPage'  => __( 'Open at page %d', 'filedeck' ),
			// Pagination. pageN names the numbered buttons for screen readers;
			// the rest is visible text.
			/* translators: %d: page number. */
			'pageN'         => __( 'Page %d', 'filedeck' ),
			'prevPage'      => __( 'Previous', 'filedeck' ),
			'nextPage'      => __( 'Next', 'filedeck' ),
			/* translators: %d: number of matching documents not shown yet. */
			'loadMore'      => __( 'Load more (%d)', 'filedeck' ),
			// The preview modal: the frame's accessible name, and the line shown
			// while the Pro embed view renders a PDF itself.
			'previewTitle'  => __( 'Document preview', 'filedeck' ),
			'loading'       => __( 'Loading preview…', 'filedeck' ),
			// The "Copy link" button above a searched or filtered library.
			'copyLink'      => __( 'Copy link', 'filedeck' ),
			'copyLinkLabel' => __( 'Copy a link to this filtered view', 'filedeck' ),
			'copied'        => __( 'Copied!', 'filedeck' ),
			// The Share menu. The network list is the site's selection, in
			// menu order; the script builds the menu from it and skips the
			// share-sheet entry where the browser has none.
			'shareNetworks' => class_exists( 'FileDeck_Share' ) ? FileDeck_Share::client_networks() : array(),
			'shareMenu'     => __( 'Share this document', 'filedeck' ),
			'shareCopied'   => __( 'Link copied', 'filedeck' ),
			'shareCopyFail' => __( 'Could not copy — select the link and copy it yourself.', 'filedeck' ),
			// How instant search folds the letters the script cannot fold on
			// its own, in this site's language.
			'fold'          => self::fold_map(),
		);
	}

	/**
	 * How this site's language folds the letters filedeck.js cannot fold by
	 * itself, for the library's instant search (fold() in filedeck.js).
	 *
	 * The script folds a query and the index text alike: lower case, then
	 * this map, then every combining mark stripped. Stripping the marks turns
	 * é into e, but it leaves ø, æ and ß whole, and it cannot know that a
	 * Danish site spells ø "oe" or a German one spells ü "ue".
	 * remove_accents() knows both, and it is how server-mode search folds the
	 * query and the stored search text — so taking the map from it keeps a
	 * library's two search modes answering a query the same way.
	 *
	 * @return array<string,string> Lower-case letter => its folded spelling.
	 */
	public static function fold_map() {
		$map = array();
		foreach ( array( 'ä', 'ö', 'ü', 'å', 'æ', 'ø', 'œ', 'ß', 'đ', 'ð', 'þ', 'ł', 'ħ', 'ı', 'ŧ', 'ĸ', 'ŀ', 'ŋ', 'ſ', 'ŉ', 'ĳ' ) as $letter ) {
			$folded = strtolower( remove_accents( $letter ) );
			if ( '' !== $folded && $folded !== $letter ) {
				$map[ $letter ] = $folded;
			}
		}
		return $map;
	}

	/**
	 * The filedeckPalette strings filedeck-palette.js shows or announces. The
	 * script keeps English copies only for a page cached before a key existed.
	 *
	 * @return array<string,string>
	 */
	public static function palette_l10n() {
		return array(
			'label'       => __( 'Search documents', 'filedeck' ),
			'placeholder' => __( 'Search documents…', 'filedeck' ),
			'hint'        => __( 'Type to search your documents.', 'filedeck' ),
			'searching'   => __( 'Searching…', 'filedeck' ),
			'unavailable' => __( 'Search is unavailable right now.', 'filedeck' ),
			'noResults'   => __( 'No matching documents.', 'filedeck' ),
		);
	}

	/**
	 * Register (not enqueue) assets so they load only when a library renders.
	 */
	public static function register() {
		wp_register_style(
			'filedeck',
			FILEDECK_URL . 'assets/css/filedeck.css',
			array(),
			FILEDECK_VERSION
		);
		wp_register_script(
			'filedeck',
			FILEDECK_URL . 'assets/js/filedeck.js',
			array(),
			FILEDECK_VERSION,
			true
		);
		wp_localize_script( 'filedeck', 'filedeckL10n', self::l10n() );

		// Command palette (⌘K): a tiny site-wide overlay, enqueued on every
		// front-end page (not just library pages) so it works as a global jump.
		// Lazy-builds its DOM/styles on first open, so the always-loaded cost is
		// just a keydown listener.
		$settings = FileDeck_Settings::get();
		if ( ! empty( $settings['command_palette'] ) ) {
			wp_enqueue_script(
				'filedeck-palette',
				FILEDECK_URL . 'assets/js/filedeck-palette.js',
				array(),
				FILEDECK_VERSION,
				true
			);
			wp_localize_script(
				'filedeck-palette',
				'filedeckPalette',
				array_merge(
					array( 'url' => rest_url( 'filedeck/v1/palette' ) ),
					self::palette_l10n()
				)
			);
		}

		// Also enqueue eagerly when the content contains our shortcode/block, or
		// on a single document page (which appends its own download block, and
		// needs the JS for the lead-capture flow + hover/preview), so styles load
		// in the head (no FOUC).
		if ( is_singular() ) {
			$post = get_post();
			if ( is_singular( FileDeck_Post_Type::POST_TYPE )
				|| ( $post && (
					has_shortcode( (string) $post->post_content, 'filedeck' )
					|| has_shortcode( (string) $post->post_content, 'filedeck_embed' )
					|| has_shortcode( (string) $post->post_content, 'filedeck_search' )
					|| has_shortcode( (string) $post->post_content, 'filedeck_download' )
					|| has_block( 'filedeck/library', $post )
					|| has_block( 'filedeck/popular', $post )
					|| has_block( 'filedeck/embed', $post )
					|| has_block( 'filedeck/search', $post )
					|| has_block( 'filedeck/download', $post )
				) ) ) {
				wp_enqueue_style( 'filedeck' );
				wp_enqueue_script( 'filedeck' );
			}
		}
	}

	/**
	 * Fallback: if a library rendered anywhere (widget, template), enqueue in footer.
	 */
	public static function maybe_enqueue() {
		if ( FileDeck_Render::$needs_assets ) {
			wp_enqueue_style( 'filedeck' );
			wp_enqueue_script( 'filedeck' );
		}

		// Shared libraries are only known once the content has rendered —
		// after register() localized the script in a classic theme — so their
		// routes and frame bases join filedeckL10n here. 'before' prints after
		// the localized object and ahead of the script (a footer one).
		if ( self::$shared_endpoints && wp_script_is( 'filedeck', 'registered' ) ) {
			$frames = self::frame_bases();
			foreach ( self::$shared_frame_bases as $bases ) {
				$frames = array_merge( $frames, $bases );
			}
			$json = JSON_HEX_TAG | JSON_HEX_AMP;
			wp_add_inline_script(
				'filedeck',
				'if ( window.filedeckL10n ) { window.filedeckL10n.sharedEndpoints = ' . wp_json_encode( array_values( self::$shared_endpoints ), $json )
					. '; window.filedeckL10n.frameBases = ' . wp_json_encode( array_values( array_unique( $frames ) ), $json ) . '; }',
				'before'
			);
		}
	}
}
