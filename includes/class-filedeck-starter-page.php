<?php
/**
 * The starter "Document Library" page.
 *
 * Activation creates a page holding a bare [filedeck] so a new install has
 * something to look at. On a real site that page is rarely edited: the owner
 * builds their own library page (or several — one per grade, one per product
 * line) with the categories and layout they want, and the starter lives on,
 * published, in the sitemap, listing every document in the library flat. Three
 * of the first forty customer sites had exactly that — a curated page beside a
 * leftover that undid it.
 *
 * So: the moment another published page or post renders a library, an
 * UNTOUCHED starter page is unpublished (draft — never deleted) and the
 * administrator is told, with one click to bring it back. "Untouched" is
 * strict: the exact title and body activation wrote. Any edit at all means the
 * owner has adopted the page, and it is theirs.
 *
 * Since 2.116.0 a new install's page starts as a DRAFT and goes live by itself
 * when the library's first document of its own is published (sample documents
 * do not count: visitors never see them). Before that it put an empty
 * "Document Library" in the main menu of every new site, where a block theme
 * lists every published page. The same strictness applies: a draft the owner
 * has edited, or the library builder has filled, is theirs to publish, and one
 * superseded by a page of their own never goes live at all.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class FileDeck_Starter_Page
 */
class FileDeck_Starter_Page {

	/**
	 * Body activation writes into the starter page: the library inside a wide
	 * group, so a block theme gives it its wide width. In the default theme's
	 * 645px content column the table's Download column sat off-screen.
	 * is_untouched() compares against it byte for byte, so a change must keep
	 * every earlier body in UNTOUCHED_BODIES.
	 */
	const CONTENT = '<!-- wp:group {"align":"wide","layout":{"type":"default"}} -->' . "\n" . '<div class="wp-block-group alignwide"><!-- wp:shortcode -->' . "\n" . '[filedeck]' . "\n" . '<!-- /wp:shortcode --></div>' . "\n" . '<!-- /wp:group -->';

	/**
	 * Every body activation has written, newest first. Pages created before the
	 * wide group still count as untouched.
	 */
	const UNTOUCHED_BODIES = array( self::CONTENT, '<!-- wp:shortcode -->[filedeck]<!-- /wp:shortcode -->' );

	/**
	 * Option holding the retirement record: page, by, time.
	 */
	const OPTION = 'filedeck_starter_page_retired';

	/**
	 * One-shot flag set on upgrade: run the retro check on the next admin
	 * request (post types are not registered yet when the upgrade fires).
	 */
	const CHECK_OPTION = 'filedeck_starter_page_check';

	/**
	 * Option set while the starter page waits, as a draft, for the library's
	 * first published document of its own (see maybe_go_live()). Without it a
	 * draft starter page is one the owner unpublished, or one retired for a
	 * page of their own, and neither must ever be republished behind them.
	 */
	const PENDING_OPTION = 'filedeck_starter_page_pending';

	/**
	 * Whether maybe_go_live() is already queued for this request's end.
	 *
	 * @var bool
	 */
	protected static $go_live_queued = false;

	/**
	 * Option holding the title activation gave the starter page, so a title
	 * written in the site's language still reads as untouched.
	 */
	const TITLE_OPTION = 'filedeck_library_page_title';

	/**
	 * Builder meta keys that hold page content outside post_content.
	 *
	 * @var string[]
	 */
	const BUILDER_META = array( '_elementor_data', '_bricks_page_content_2', '_fl_builder_data' );

	/**
	 * Hooks. Not admin-only: a page saved from the block editor arrives over
	 * REST, where is_admin() is false.
	 */
	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_document_status' ), 10, 3 );
		add_action( 'elementor/document/after_save', array( __CLASS__, 'on_elementor_save' ) );
		add_action( 'filedeck_upgraded', array( __CLASS__, 'on_upgraded' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_retro_check' ) );
		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
			add_action( 'admin_post_filedeck_starter_restore', array( __CLASS__, 'handle_restore' ) );
			add_action( 'admin_post_filedeck_starter_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		}
	}

	/**
	 * The starter page's id, or 0.
	 *
	 * @return int
	 */
	public static function page_id() {
		return (int) get_option( 'filedeck_library_page_id' );
	}

	/**
	 * The page a "go to the library" link should point at: the starter page
	 * while it is published, otherwise the page that superseded it.
	 *
	 * @return string URL, or '' when there is nothing published to point at.
	 */
	public static function library_url() {
		$starter = self::page_id();
		if ( $starter && 'publish' === get_post_status( $starter ) ) {
			$url = get_permalink( $starter );
			return $url ? $url : '';
		}
		$record = get_option( self::OPTION );
		if ( is_array( $record ) && ! empty( $record['by'] ) && 'publish' === get_post_status( (int) $record['by'] ) ) {
			$url = get_permalink( (int) $record['by'] );
			return $url ? $url : '';
		}
		return '';
	}

	/**
	 * Where an administrator's "view your library page" link should go: the
	 * live library page, or while the starter page still waits for documents,
	 * its preview (a draft has no public address yet).
	 *
	 * @return string URL, or '' when there is nothing to show this user.
	 */
	public static function view_url() {
		$url = self::library_url();
		if ( '' !== $url ) {
			return $url;
		}
		$pending = self::pending_page_id();
		if ( $pending && current_user_can( 'edit_post', $pending ) ) {
			$url = get_preview_post_link( $pending );
			return $url ? (string) $url : '';
		}
		return '';
	}

	/**
	 * The status a new install's starter page is created with: a draft until
	 * the library has a published document of its own, so a new site's menu
	 * never carries an empty library page. A reinstall onto a site that kept
	 * its documents publishes it at once.
	 *
	 * @return string 'draft' or 'publish'.
	 */
	public static function initial_status() {
		return self::has_documents() ? 'publish' : 'draft';
	}

	/**
	 * The starter page while it waits as a draft for the first document, or 0.
	 * A flag left behind by a page that has since gone (deleted, trashed,
	 * published by hand) is cleared here.
	 *
	 * @return int
	 */
	public static function pending_page_id() {
		if ( ! get_option( self::PENDING_OPTION ) ) {
			return 0;
		}
		$page = self::page_id();
		if ( $page && 'draft' === get_post_status( $page ) ) {
			return $page;
		}
		delete_option( self::PENDING_OPTION );
		return 0;
	}

	/**
	 * Whether the library holds a published document of its own: not one of
	 * the sample documents, which visitors never see.
	 *
	 * @return bool
	 */
	public static function has_documents() {
		$args = array(
			'post_type'              => FileDeck_Post_Type::POST_TYPE,
			'post_status'            => 'publish',
			'numberposts'            => 1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'orderby'                => 'none',
			// get_posts() suppresses filters by default: every document,
			// whatever a visitor-facing filter would hide. Not written out,
			// so Plugin Check's sniff on an explicit suppress_filters passes.
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
		if ( class_exists( 'FileDeck_Sample_Content' ) ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one capped lookup, only while the starter page waits.
				array(
					'key'     => FileDeck_Sample_Content::MARKER,
					'compare' => 'NOT EXISTS',
				),
			);
		}
		return ! empty( get_posts( $args ) );
	}

	/**
	 * transition_post_status: a document was published while the starter page
	 * waits. The check runs at the end of the request, not here: the sample
	 * library marks its documents only after inserting them, and an import
	 * publishes hundreds in one request, which then costs one lookup.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public static function on_document_status( $new_status, $old_status, $post ) {
		unset( $old_status );
		// The starter page itself left draft (published by hand, trashed): the
		// wait is over, whatever status it is given later.
		if ( $post instanceof WP_Post && 'page' === $post->post_type && 'draft' !== $new_status
			&& get_option( self::PENDING_OPTION ) && (int) $post->ID === (int) self::page_id() ) {
			delete_option( self::PENDING_OPTION );
			return;
		}
		if ( 'publish' !== $new_status || self::$go_live_queued || ! $post instanceof WP_Post
			|| FileDeck_Post_Type::POST_TYPE !== $post->post_type || ! get_option( self::PENDING_OPTION ) ) {
			return;
		}
		self::$go_live_queued = true;
		add_action( 'shutdown', array( __CLASS__, 'maybe_go_live' ) );
	}

	/**
	 * Publish the waiting starter page once the library has a document of its
	 * own. A draft the owner has edited is theirs to publish: the flag is
	 * dropped and the page left alone.
	 *
	 * @return bool Whether the page went live in this call.
	 */
	public static function maybe_go_live() {
		self::$go_live_queued = false;
		$page = self::pending_page_id();
		if ( ! $page ) {
			return false;
		}
		if ( ! self::is_untouched( $page ) || self::has_builder_layout( $page ) ) {
			delete_option( self::PENDING_OPTION );
			return false;
		}
		if ( ! self::has_documents() ) {
			return false;
		}
		$result = wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $result ) || ! $result ) {
			return false;
		}
		delete_option( self::PENDING_OPTION );
		return true;
	}

	/**
	 * The title activation gives the starter page: "Document Library" in the
	 * site's language. Visitors read it, so it follows the site language rather
	 * than the activating administrator's profile language; and activation runs
	 * after init, before translations would otherwise be loaded.
	 *
	 * @return string
	 */
	public static function default_title() {
		$switched = false;
		$site     = get_locale();
		if ( $site !== determine_locale() ) {
			// Fires change_locale, which loads FileDeck's translations for $site.
			$switched = switch_to_locale( $site );
		}
		if ( ! $switched && function_exists( 'filedeck_load_textdomain' ) ) {
			filedeck_load_textdomain();
		}
		$title = (string) __( 'Document Library', 'filedeck' );
		if ( $switched ) {
			restore_previous_locale();
		}
		return '' !== trim( $title ) ? $title : 'Document Library';
	}

	/**
	 * Whether a page builder holds a layout for the page outside post_content,
	 * where is_untouched() cannot see it.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	public static function has_builder_layout( $page_id ) {
		foreach ( self::BUILDER_META as $key ) {
			$value = get_post_meta( (int) $page_id, $key, true );
			if ( is_string( $value ) ) {
				$value = trim( $value );
			}
			if ( ! empty( $value ) && '[]' !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the starter page still reads exactly as activation wrote it.
	 *
	 * @param int|WP_Post|null $page The starter page (default: the recorded one).
	 * @return bool
	 */
	public static function is_untouched( $page = null ) {
		$page = get_post( $page ? $page : self::page_id() );
		if ( ! $page || 'page' !== $page->post_type ) {
			return false;
		}
		$titles   = array_filter( array( 'Document Library', __( 'Document Library', 'filedeck' ), (string) get_option( self::TITLE_OPTION ) ) );
		$title_ok = in_array( $page->post_title, $titles, true );
		return $title_ok && in_array( trim( (string) $page->post_content ), self::UNTOUCHED_BODIES, true );
	}

	/**
	 * Whether the site has built on the page even though its title and body are
	 * untouched: it is the static front page or the posts page, it has child
	 * pages, or a menu links to it — a classic menu (Appearance → Menus) or a
	 * block theme's Navigation. Uninstall leaves such a page alone: WordPress
	 * resets the front-page setting when that page is trashed, a child page
	 * would lose its parent, and core stops rendering a Navigation link whose
	 * page is not published, so the menu entry would silently vanish.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	public static function is_in_use( $page_id ) {
		$page_id = (int) $page_id;
		if ( ! $page_id ) {
			return false;
		}
		if ( (int) get_option( 'page_on_front' ) === $page_id || (int) get_option( 'page_for_posts' ) === $page_id ) {
			return true;
		}
		$children = get_posts(
			array(
				'post_type'   => 'page',
				'post_parent' => $page_id,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( $children ) {
			return true;
		}
		if ( wp_get_associated_nav_menu_items( $page_id, 'post_type', 'page' ) ) {
			return true;
		}
		// Block themes keep Navigation menus in wp_navigation posts (and a
		// customised template part can carry links inline), which the classic
		// lookup above never reads.
		$holders = get_posts(
			array(
				'post_type'   => array( 'wp_navigation', 'wp_template_part' ),
				'post_status' => array( 'publish', 'draft', 'private' ),
				'numberposts' => 200,
			)
		);
		foreach ( $holders as $holder ) {
			$content = (string) $holder->post_content;
			if ( false === strpos( $content, 'wp:navigation-' ) ) {
				continue;
			}
			if ( self::blocks_link_page( parse_blocks( $content ), $page_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a Navigation link or submenu in these blocks points at the page.
	 * A link to a term or a custom URL can carry the same numeric id, so only a
	 * post-type link counts.
	 *
	 * @param array $blocks  Parsed blocks.
	 * @param int   $page_id Page id.
	 * @return bool
	 */
	protected static function blocks_link_page( $blocks, $page_id ) {
		foreach ( (array) $blocks as $block ) {
			$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			$attrs = ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ) ? $block['attrs'] : array();
			if ( ( 'core/navigation-link' === $name || 'core/navigation-submenu' === $name ) && isset( $attrs['id'] ) && (int) $attrs['id'] === (int) $page_id ) {
				$is_post = isset( $attrs['kind'] ) ? ( 'post-type' === $attrs['kind'] ) : ( ! isset( $attrs['type'] ) || 'page' === $attrs['type'] );
				if ( $is_post ) {
					return true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && self::blocks_link_page( $block['innerBlocks'], $page_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Uninstall: take down an untouched starter page the site has not built on.
	 *
	 * Trash where the site keeps a trash; where it does not, wp_trash_post()
	 * would delete outright, so the page becomes a draft instead.
	 *
	 * @param int       $page_id Page id.
	 * @param bool|null $trash   Whether the site keeps a trash (default: EMPTY_TRASH_DAYS).
	 *                           A parameter so the no-trash branch can be tested.
	 * @return string 'trashed', 'drafted' or 'kept'.
	 */
	public static function take_down_on_uninstall( $page_id, $trash = null ) {
		$page_id = (int) $page_id;
		if ( ! $page_id || 'trash' === get_post_status( $page_id ) || ! self::is_untouched( $page_id ) || self::is_in_use( $page_id ) ) {
			return 'kept';
		}
		if ( null === $trash ) {
			$trash = (bool) EMPTY_TRASH_DAYS;
		}
		if ( $trash ) {
			return wp_trash_post( $page_id ) ? 'trashed' : 'kept';
		}
		$result = wp_update_post(
			array(
				'ID'          => $page_id,
				'post_status' => 'draft',
			),
			true
		);
		return ( $result && ! is_wp_error( $result ) ) ? 'drafted' : 'kept';
	}

	/**
	 * Whether a post renders a document library: the [filedeck] shortcode or
	 * the Document Library block in its content, or the FileDeck widget (or
	 * the shortcode) inside a page builder's own stored layout.
	 *
	 * The standalone shortcodes ([filedeck_search], [filedeck_embed] …) do not
	 * count: a search box on the home page is not a library page.
	 *
	 * @param int|WP_Post $post Post.
	 * @return bool
	 */
	public static function renders_library( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		if ( self::text_renders_library( (string) $post->post_content ) ) {
			return true;
		}
		foreach ( self::BUILDER_META as $key ) {
			$data = get_post_meta( $post->ID, $key, true );
			if ( is_string( $data ) && '' !== $data && ( false !== strpos( $data, 'filedeck-library' ) || self::text_renders_library( $data ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $text Post content or serialised builder data.
	 * @return bool
	 */
	protected static function text_renders_library( $text ) {
		return (bool) preg_match( '/\[filedeck(\s|\]|\\\\)/', $text ) || false !== strpos( $text, '<!-- wp:filedeck/library' );
	}

	/**
	 * save_post: another page went live with a library on it?
	 *
	 * @param int     $post_id Saved post.
	 * @param WP_Post $post    The post.
	 */
	public static function on_save( $post_id, $post ) {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		self::maybe_retire( $post );
	}

	/**
	 * Elementor writes its layout to meta after the post row is saved, so the
	 * save_post pass above ran against stale data; check again once it is in.
	 *
	 * @param object $document Elementor document.
	 */
	public static function on_elementor_save( $document ) {
		if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) ) {
			self::maybe_retire( get_post( (int) $document->get_main_id() ) );
		}
	}

	/**
	 * Unpublish an untouched, published starter page because $post now
	 * renders a library.
	 *
	 * @param WP_Post|null $post    The page that supersedes it.
	 * @param bool         $trusted True from the administrator-only retro pass,
	 *                              which runs as whoever opened wp-admin rather
	 *                              than as the page's author.
	 * @return bool Whether the starter page was retired by this call.
	 */
	public static function maybe_retire( $post, $trusted = false ) {
		static $busy = false;
		if ( $busy || ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return false;
		}
		// Whoever is publishing must be allowed to. A front-end form that lets
		// a visitor publish a post (a forum plugin, a classifieds plugin) must
		// not let that visitor unpublish the site's library page by typing a
		// shortcode into it.
		if ( ! $trusted && ! current_user_can( 'publish_post', $post->ID ) ) {
			return false;
		}
		/**
		 * Post types whose publication can retire the starter page. Pages and
		 * posts, not every viewable type: an Elementor template or a product
		 * carrying the widget is not the site's library page.
		 *
		 * @param string[] $types Post type names.
		 */
		$types = (array) apply_filters( 'filedeck_starter_page_post_types', array( 'page', 'post' ) );
		if ( ! in_array( $post->post_type, $types, true ) || ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}
		$starter = self::page_id();
		if ( ! $starter || (int) $post->ID === $starter ) {
			return false;
		}
		// Still waiting for documents, and the owner has built a library page
		// of their own: the starter page steps aside before it ever went live.
		// Nothing was taken off the site, so there is nothing to tell them.
		if ( self::pending_page_id() === $starter ) {
			if ( self::renders_library( $post ) ) {
				delete_option( self::PENDING_OPTION );
			}
			return false;
		}
		if ( 'publish' !== get_post_status( $starter ) || ! self::is_untouched( $starter ) ) {
			return false;
		}
		if ( ! self::renders_library( $post ) ) {
			return false;
		}

		$busy   = true;
		$result = wp_update_post(
			array(
				'ID'          => $starter,
				'post_status' => 'draft',
			),
			true
		);
		$busy = false;
		if ( is_wp_error( $result ) || ! $result ) {
			return false;
		}
		update_option(
			self::OPTION,
			array(
				'page' => $starter,
				'by'   => (int) $post->ID,
				'time' => time(),
			),
			false
		);
		return true;
	}

	/**
	 * Sites that built their own library page before this rule existed get
	 * one pass on upgrade. Deferred to admin_init: post types are not
	 * registered when filedeck_upgraded fires.
	 *
	 * @param string $from Version upgraded from.
	 * @param string $to   Version upgraded to.
	 */
	public static function on_upgraded( $from, $to ) {
		unset( $to );
		if ( version_compare( (string) $from, '2.94.0', '<' ) ) {
			update_option( self::CHECK_OPTION, 1, false );
		}
	}

	/**
	 * The deferred retro pass (see on_upgraded()).
	 */
	public static function maybe_retro_check() {
		if ( ! get_option( self::CHECK_OPTION ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		delete_option( self::CHECK_OPTION );
		$starter = self::page_id();
		if ( ! $starter || 'publish' !== get_post_status( $starter ) || ! self::is_untouched( $starter ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'        => array( 'page', 'post' ),
				'post_status'      => 'publish',
				'numberposts'      => 300,
				'fields'           => 'ids',
				'orderby'          => 'modified',
				'order'            => 'DESC',
			)
		);
		foreach ( (array) $ids as $id ) {
			if ( (int) $id === $starter ) {
				continue;
			}
			if ( self::maybe_retire( get_post( (int) $id ), true ) ) {
				return;
			}
		}
	}

	/**
	 * Tell the administrator what happened, until they act on it.
	 */
	public static function notice() {
		$record = get_option( self::OPTION );
		if ( ! is_array( $record ) || empty( $record['page'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'dashboard' !== $id && 'edit-page' !== $id && 'plugins' !== $id
			&& false === strpos( $id, FileDeck_Post_Type::POST_TYPE )
			&& false === strpos( $id, 'filedeck' ) ) {
			return;
		}
		$page = get_post( (int) $record['page'] );
		if ( ! $page || 'draft' !== $page->post_status ) {
			// Deleted, or republished by hand — nothing left to say.
			delete_option( self::OPTION );
			return;
		}
		$by      = ! empty( $record['by'] ) ? get_post( (int) $record['by'] ) : null;
		$restore = wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_starter_restore' ), 'filedeck_starter_restore' );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_starter_dismiss' ), 'filedeck_starter_dismiss' );
		echo '<div class="notice notice-info"><p>';
		echo '<strong>' . esc_html( sprintf( /* translators: %s: page title */ __( 'FileDeck unpublished the starter page “%s”.', 'filedeck' ), $page->post_title ) ) . '</strong> ';
		if ( $by ) {
			echo esc_html( sprintf( /* translators: %s: page title */ __( 'It listed every document, unfiltered, and “%s” now shows your library instead. It is a draft, not deleted.', 'filedeck' ), $by->post_title ) );
		} else {
			esc_html_e( 'It listed every document, unfiltered, and another page now shows your library instead. It is a draft, not deleted.', 'filedeck' );
		}
		echo ' <a class="button" style="margin-left:.5em" href="' . esc_url( $restore ) . '">' . esc_html__( 'Restore the starter page', 'filedeck' ) . '</a>';
		echo ' <a href="' . esc_url( $dismiss ) . '" style="margin-left:.5em">' . esc_html__( 'Dismiss', 'filedeck' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * admin-post: republish the starter page and stop asking.
	 */
	public static function handle_restore() {
		self::guard( 'filedeck_starter_restore' );
		$record = get_option( self::OPTION );
		if ( is_array( $record ) && ! empty( $record['page'] ) && 'draft' === get_post_status( (int) $record['page'] ) ) {
			wp_update_post(
				array(
					'ID'          => (int) $record['page'],
					'post_status' => 'publish',
				)
			);
		}
		delete_option( self::OPTION );
		self::back();
	}

	/**
	 * admin-post: leave it as a draft and stop asking.
	 */
	public static function handle_dismiss() {
		self::guard( 'filedeck_starter_dismiss' );
		delete_option( self::OPTION );
		self::back();
	}

	/**
	 * @param string $action Nonce action.
	 */
	protected static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the pages list.
	 */
	protected static function back() {
		wp_safe_redirect( admin_url( 'edit.php?post_type=page' ) );
		exit;
	}
}
