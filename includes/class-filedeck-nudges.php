<?php
/**
 * Setup tips: one short notice, from day 3, about the thing still standing
 * between a new site and a library its visitors can use (free).
 *
 * Why this exists: the "Get your library live" checklist lives on the
 * Documents list, so it only reaches someone who goes back there. A site that
 * installed, looked around and stopped never sees it again, and is left with
 * an empty library, a library no page shows, or a page no menu links to.
 *
 * Why it is built the way it is:
 *
 * - It reads the site's real state, never a timer alone. A tip shows only
 *   while its problem exists, and goes by itself when the problem does.
 * - One tip at a time, the most basic first. Three notices about one library
 *   is how setup help becomes something people dismiss unread.
 * - Days 3 to 30 from install. Before day 3 the wizard and the checklist are
 *   doing this job; after day 30 the site is what its owner made it, and a
 *   long-standing library that updates into this feature is never told to
 *   "get started".
 * - The dashboard and FileDeck's own screens only, administrators only
 *   (wordpress.org guideline 11), and never beside the checklist or the
 *   "finish setup" reminder, which cover the same ground.
 * - "Dismiss" ends one tip for the site; "Stop these tips" ends them all.
 *   Both are honoured for good.
 *
 * Nothing leaves the site: no request, no tracking.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * State-driven setup tips in wp-admin.
 */
class FileDeck_Nudges {

	/**
	 * Option: array( 'dismissed' => string[] tip keys, 'off' => bool ).
	 */
	const OPTION = 'filedeck_nudges';

	/**
	 * Transient: whether a menu links to the library page ('yes' / 'no'),
	 * keyed by the page. Working it out reads every navigation on the site.
	 */
	const LINKED_TRANSIENT = 'filedeck_nudge_linked_';

	/**
	 * First day (from install) a tip can show.
	 */
	const FROM_DAY = 3;

	/**
	 * First day the second group can show: tips about a library that already
	 * works and could work better.
	 */
	const LATER_DAY = 8;

	/**
	 * Last day any tip shows.
	 */
	const UNTIL_DAY = 30;

	/**
	 * How many documents a library holds before "none are in a category" is
	 * worth saying. A handful needs no filing.
	 */
	const CATEGORY_DOCUMENTS = 10;

	/**
	 * Every tip, in the order they are offered.
	 */
	const KEYS = array( 'empty', 'no_page', 'not_linked', 'uncategorised', 'samples' );

	/**
	 * Per-request answer to current().
	 *
	 * @var string|null
	 */
	protected static $current = null;

	/**
	 * Hooks (admin only).
	 */
	public static function init() {
		// After the checklist (5), before the notices at the default priority.
		add_action( 'admin_notices', array( __CLASS__, 'notice' ), 6 );
		add_action( 'admin_post_filedeck_nudge_dismiss', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Forget the per-request answer (tests, and after a dismissal).
	 */
	public static function reset() {
		self::$current = null;
	}

	/**
	 * What the site has dismissed.
	 *
	 * @return array{dismissed:string[],off:bool}
	 */
	public static function record() {
		$record = get_option( self::OPTION );
		$record = is_array( $record ) ? $record : array();
		return array(
			'dismissed' => isset( $record['dismissed'] ) ? array_values( array_intersect( self::KEYS, (array) $record['dismissed'] ) ) : array(),
			'off'       => ! empty( $record['off'] ),
		);
	}

	/**
	 * Whole days since FileDeck was first activated here, or -1 when unknown.
	 *
	 * @return int
	 */
	public static function days_installed() {
		$installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );
		if ( ! $installed || $installed > time() ) {
			return -1;
		}
		return (int) floor( ( time() - $installed ) / DAY_IN_SECONDS );
	}

	/**
	 * Which tip a site in this state should see. Pure: no reads, no writes.
	 *
	 * State:
	 * - documents (int)     published documents of the site's own (not samples).
	 * - page_shown (bool)   a published page has shown a library to someone.
	 * - page (bool)         FileDeck knows a published library page.
	 * - linked (bool|null)  a menu links to that page; null = not worked out.
	 * - categorised (bool)  one of its own documents is in a category.
	 * - samples (bool)      the sample library is still installed.
	 *
	 * @param array    $state     As above.
	 * @param int      $days      Whole days since install.
	 * @param string[] $dismissed Tip keys the site dismissed.
	 * @return string A key from KEYS, or ''.
	 */
	public static function pick( $state, $days, $dismissed = array() ) {
		$days = (int) $days;
		if ( $days < self::FROM_DAY || $days > self::UNTIL_DAY ) {
			return '';
		}
		$state = wp_parse_args(
			(array) $state,
			array(
				'documents'   => 0,
				'page_shown'  => false,
				'page'        => false,
				'linked'      => null,
				'categorised' => false,
				'samples'     => false,
			)
		);
		$wanted = array();
		if ( (int) $state['documents'] < 1 ) {
			// Nothing else is worth saying about a library with nothing in it.
			$wanted[] = 'empty';
		} else {
			if ( ! $state['page_shown'] ) {
				$wanted[] = 'no_page';
			}
			if ( $days >= self::LATER_DAY ) {
				// "Not in your menu" only about a page that works; false, not
				// null: an answer nobody worked out is not a "no".
				if ( $state['page_shown'] && $state['page'] && false === $state['linked'] ) {
					$wanted[] = 'not_linked';
				}
				if ( ! $state['categorised'] && (int) $state['documents'] >= self::CATEGORY_DOCUMENTS ) {
					$wanted[] = 'uncategorised';
				}
				if ( $state['samples'] ) {
					$wanted[] = 'samples';
				}
			}
		}
		foreach ( $wanted as $key ) {
			if ( ! in_array( $key, (array) $dismissed, true ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * The site's state, for pick().
	 *
	 * The menu lookup is the one costly read, so it happens only once the
	 * cheaper tips are out of the way and its own day has come.
	 *
	 * @param int      $days      Whole days since install.
	 * @param string[] $dismissed Tip keys the site dismissed.
	 * @return array
	 */
	public static function state( $days, $dismissed = array() ) {
		$dismissed = (array) $dismissed;
		$state     = array(
			'documents'   => self::own_documents(),
			'page_shown'  => '' !== (string) get_option( FileDeck_Telemetry::PAGE_LIVE_OPTION, '' ),
			'page'        => 0 !== self::library_page_id(),
			'linked'      => null,
			// Until read, "nothing to say": true and false are the quiet answers.
			'categorised' => true,
			'samples'     => false,
		);
		if ( $state['documents'] < 1 ) {
			return $state;
		}
		// A library kept behind a password or on a private page is never
		// "shown" in the sense the marker records, and is not missing a page.
		if ( ! $state['page_shown'] && ! in_array( 'no_page', $dismissed, true ) && self::has_closed_library() ) {
			$state['page_shown'] = true;
			$state['page']       = false;
		}
		if ( (int) $days < self::LATER_DAY || ! $state['page_shown'] ) {
			// Before day 8, or while "no page" is still the tip, nothing below
			// can be chosen: leave it unread.
			return $state;
		}
		if ( $state['page'] && ! in_array( 'not_linked', $dismissed, true ) ) {
			$state['linked'] = self::page_linked( self::library_page_id() );
			if ( false === $state['linked'] ) {
				return $state;
			}
		}
		if ( $state['documents'] >= self::CATEGORY_DOCUMENTS && ! in_array( 'uncategorised', $dismissed, true ) ) {
			$state['categorised'] = '1' === FileDeck_Telemetry::categorised();
			if ( ! $state['categorised'] ) {
				return $state;
			}
		}
		if ( ! in_array( 'samples', $dismissed, true ) ) {
			$state['samples'] = FileDeck_Sample_Content::is_installed();
		}
		return $state;
	}

	/**
	 * Whether a library sits on a page visitors are deliberately kept from: a
	 * private page or post, or one behind a password. One capped lookup, run
	 * only while "no page has shown your documents" is the tip in question.
	 *
	 * @return bool
	 */
	public static function has_closed_library() {
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one capped admin lookup, days 3 to 30 only.
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type IN ( 'page', 'post' )
				AND ( post_status = 'private' OR ( post_status = 'publish' AND post_password <> '' ) )
				AND ( post_content LIKE %s OR post_content LIKE %s )
				LIMIT 1",
				'%' . $wpdb->esc_like( '[filedeck' ) . '%',
				'%' . $wpdb->esc_like( '<!-- wp:filedeck/' ) . '%'
			)
		);
		return (bool) $found;
	}

	/**
	 * Published documents of the site's own: every published document less
	 * the sample library.
	 *
	 * @return int
	 */
	public static function own_documents() {
		$counts    = wp_count_posts( FileDeck_Post_Type::POST_TYPE );
		$published = $counts && isset( $counts->publish ) ? (int) $counts->publish : 0;
		if ( $published < 1 ) {
			return 0;
		}
		// Published samples only: a sample someone set to draft is not in the
		// published count to begin with.
		$samples = get_posts(
			array(
				'post_type'   => FileDeck_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => 100,
				'fields'      => 'ids',
				'meta_key'    => FileDeck_Sample_Content::MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one capped admin lookup, days 3 to 30 only.
			)
		);
		return max( 0, $published - count( (array) $samples ) );
	}

	/**
	 * The published library page FileDeck knows: the starter page, or the
	 * page that superseded it. 0 when there is none.
	 *
	 * @return int
	 */
	public static function library_page_id() {
		$starter = FileDeck_Starter_Page::page_id();
		if ( $starter && 'publish' === get_post_status( $starter ) ) {
			return (int) $starter;
		}
		$record = get_option( FileDeck_Starter_Page::OPTION );
		if ( is_array( $record ) && ! empty( $record['by'] ) && 'publish' === get_post_status( (int) $record['by'] ) ) {
			return (int) $record['by'];
		}
		return 0;
	}

	/**
	 * Whether the site's menu leads to the page. A "yes" is remembered for six
	 * hours; a "no" is asked again each time, so the tip goes as soon as the
	 * menu is fixed.
	 *
	 * @param int $page_id The library page.
	 * @return bool|null Null when it cannot be told.
	 */
	public static function page_linked( $page_id ) {
		$page_id = (int) $page_id;
		if ( ! $page_id ) {
			return null;
		}
		if ( 'yes' === get_transient( self::LINKED_TRANSIENT . $page_id ) ) {
			return true;
		}
		$block = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
		$menus = array();
		if ( $block ) {
			$navigations = get_posts(
				array(
					'post_type'   => 'wp_navigation',
					'post_status' => 'publish',
					'numberposts' => 50,
				)
			);
			foreach ( $navigations as $navigation ) {
				$menus[] = (string) $navigation->post_content;
			}
		} else {
			// Only menus the theme shows somewhere.
			foreach ( array_filter( (array) get_nav_menu_locations() ) as $menu_id ) {
				$menus[] = (string) $menu_id;
			}
		}
		$linked = self::menu_verdict( FileDeck_Starter_Page::is_in_use( $page_id ), $block, $menus );
		if ( true === $linked ) {
			set_transient( self::LINKED_TRANSIENT . $page_id, 'yes', 6 * HOUR_IN_SECONDS );
		}
		return $linked;
	}

	/**
	 * Whether a menu leads to the page, from what the site's menus hold. Pure.
	 *
	 * "No" only when the site has a menu of its own making and the page is
	 * not in it. A site with no menu set up shows WordPress's fallback, which
	 * lists pages by itself, and so does a block Navigation holding a Page
	 * List: neither is a menu the page is missing from.
	 *
	 * @param bool     $in_use Whether a menu link, the front-page setting or a
	 *                         child page already points at the page.
	 * @param bool     $block  Whether the theme is a block theme.
	 * @param string[] $menus  Block theme: each Navigation's content. Classic
	 *                         theme: the menus assigned to a location.
	 * @return bool|null Null when it cannot be told.
	 */
	public static function menu_verdict( $in_use, $block, $menus ) {
		if ( $in_use ) {
			return true;
		}
		$menus = (array) $menus;
		if ( ! $menus ) {
			return null;
		}
		if ( $block ) {
			foreach ( $menus as $content ) {
				if ( false !== strpos( (string) $content, 'wp:page-list' ) ) {
					return true;
				}
			}
			// A Navigation with no links of its own falls back to a page list.
			foreach ( $menus as $content ) {
				if ( false !== strpos( (string) $content, 'wp:navigation-' ) ) {
					return false;
				}
			}
			return null;
		}
		return false;
	}

	/**
	 * Whether this request is one a tip may show on: an administrator on the
	 * dashboard or a FileDeck screen, setup finished, the checklist not on
	 * screen, tips not switched off.
	 *
	 * @return bool
	 */
	protected static function may_show() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		/**
		 * Filter whether FileDeck shows setup tips in wp-admin at all.
		 *
		 * @param bool $show Whether to show them.
		 */
		if ( ! apply_filters( 'filedeck_setup_tips', true ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'dashboard' !== $id
			&& false === strpos( $id, FileDeck_Post_Type::POST_TYPE )
			&& false === strpos( $id, 'filedeck' ) ) {
			return false;
		}
		// The wizard and its "finish setup" reminder come first; the checklist
		// says the same things with the steps beside them.
		if ( ! class_exists( 'FileDeck_Onboarding' ) || false !== strpos( $id, FileDeck_Onboarding::PAGE ) ) {
			return false;
		}
		if ( ! get_option( FileDeck_Onboarding::DONE_OPTION ) || FileDeck_Onboarding::checklist_showing() ) {
			return false;
		}
		return true;
	}

	/**
	 * The tip to show on this request, or ''.
	 *
	 * @return string
	 */
	public static function current() {
		if ( null !== self::$current ) {
			return self::$current;
		}
		self::$current = '';
		$record        = self::record();
		$days          = self::days_installed();
		if ( $record['off'] || $days < self::FROM_DAY || $days > self::UNTIL_DAY || ! self::may_show() ) {
			return '';
		}
		self::$current = self::pick( self::state( $days, $record['dismissed'] ), $days, $record['dismissed'] );
		// The Documents list carries its own standing note about the samples,
		// with the same button.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 'samples' === self::$current && $screen && 'edit-' . FileDeck_Post_Type::POST_TYPE === $screen->id ) {
			self::$current = '';
		}
		return self::$current;
	}

	/**
	 * What one tip says and offers: title, text, and actions as
	 * array( label, URL ), the first of them the main one.
	 *
	 * @param string $key A key from KEYS.
	 * @return array{title:string,text:string,actions:array[]}|array{}
	 */
	public static function content( $key ) {
		$cpt = 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE;
		switch ( $key ) {
			case 'empty':
				return array(
					'title'   => __( 'Your library has no documents yet.', 'filedeck' ),
					'text'    => FileDeck_Starter_Page::pending_page_id()
						? __( 'Your library page is waiting as a draft and goes live when you publish the first one.', 'filedeck' )
						: __( 'Upload a few files and they appear on your library page, with search and filters, straight away.', 'filedeck' ),
					'actions' => array(
						array( __( 'Upload files', 'filedeck' ), admin_url( $cpt . '&page=' . FileDeck_Upload::SLUG ) ),
						array( __( 'Add one document', 'filedeck' ), admin_url( 'post-new.php?post_type=' . FileDeck_Post_Type::POST_TYPE ) ),
					),
				);

			case 'no_page':
				$library = FileDeck_Starter_Page::library_url();
				if ( '' !== $library ) {
					return array(
						'title'   => __( 'Nobody has opened your library page yet.', 'filedeck' ),
						'text'    => __( 'Your documents are published. Have a look at the page the way a visitor would.', 'filedeck' ),
						'actions' => array(
							array( __( 'View your library page', 'filedeck' ), $library ),
						),
					);
				}
				return array(
					'title'   => __( 'No page on your site has shown your documents yet.', 'filedeck' ),
					'text'    => __( 'Your documents are published, but visitors need a page that lists them. If you show them another way, dismiss this.', 'filedeck' ),
					'actions' => array(
						array(
							__( 'Design your library page', 'filedeck' ),
							class_exists( 'FileDeck_Library_Builder' ) ? FileDeck_Library_Builder::url() : admin_url( $cpt ),
						),
					),
				);

			case 'not_linked':
				$actions = array(
					array(
						__( 'Edit your menu', 'filedeck' ),
						function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ? admin_url( 'site-editor.php' ) : admin_url( 'nav-menus.php' ),
					),
				);
				$library = FileDeck_Starter_Page::library_url();
				if ( '' !== $library ) {
					$actions[] = array( __( 'View your library page', 'filedeck' ), $library );
				}
				return array(
					'title'   => __( 'Your library page is not in your site’s menu.', 'filedeck' ),
					'text'    => __( 'Visitors reach it only where something links to it. If you link to it another way, dismiss this.', 'filedeck' ),
					'actions' => $actions,
				);

			case 'uncategorised':
				return array(
					'title'   => __( 'Your documents are not in categories yet.', 'filedeck' ),
					'text'    => __( 'Categories give visitors a filter, and let you show one group of documents on a page of its own.', 'filedeck' ),
					'actions' => array(
						array( __( 'Add categories', 'filedeck' ), admin_url( 'edit-tags.php?taxonomy=' . FileDeck_Post_Type::TAX_CAT . '&post_type=' . FileDeck_Post_Type::POST_TYPE ) ),
					),
				);

			case 'samples':
				return array(
					'title'   => __( 'FileDeck’s sample documents are still in your library.', 'filedeck' ),
					'text'    => __( 'Visitors never see them. Now that you have documents of your own, you can clear them out of your Documents list.', 'filedeck' ),
					'actions' => array(
						array( __( 'Remove sample documents', 'filedeck' ), FileDeck_Sample_Content::remove_url() ),
					),
				);
		}
		return array();
	}

	/**
	 * A nonced link that dismisses one tip, or all of them.
	 *
	 * @param string $key A key from KEYS, or 'all'.
	 * @return string
	 */
	public static function dismiss_url( $key ) {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=filedeck_nudge_dismiss&tip=' . rawurlencode( $key ) ),
			'filedeck_nudge_dismiss_' . $key
		);
	}

	/**
	 * The notice.
	 */
	public static function notice() {
		$key     = self::current();
		$content = '' !== $key ? self::content( $key ) : array();
		if ( ! $content ) {
			return;
		}
		?>
		<div class="notice notice-info fdk-nudge" data-fdk-nudge="<?php echo esc_attr( $key ); ?>">
			<p>
				<strong><?php echo esc_html( $content['title'] ); ?></strong>
				<?php echo esc_html( $content['text'] ); ?>
			</p>
			<p>
				<?php foreach ( $content['actions'] as $i => $action ) : ?>
					<a class="button<?php echo 0 === $i ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $action[1] ); ?>"><?php echo esc_html( $action[0] ); ?></a>
				<?php endforeach; ?>
				<a href="<?php echo esc_url( self::dismiss_url( $key ) ); ?>" style="margin-left:.5em"><?php esc_html_e( 'Dismiss', 'filedeck' ); ?></a>
				<a href="<?php echo esc_url( self::dismiss_url( 'all' ) ); ?>" style="margin-left:1em"><?php esc_html_e( 'Stop these tips', 'filedeck' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Record a dismissal.
	 *
	 * @param string $key A key from KEYS, or 'all'.
	 * @return bool Whether anything was recorded.
	 */
	public static function dismiss( $key ) {
		$record = self::record();
		if ( 'all' === $key ) {
			$record['off'] = true;
		} elseif ( in_array( $key, self::KEYS, true ) ) {
			$record['dismissed'] = array_values( array_unique( array_merge( $record['dismissed'], array( $key ) ) ) );
		} else {
			return false;
		}
		update_option( self::OPTION, $record, false );
		self::reset();
		return true;
	}

	/**
	 * admin-post: dismiss one tip, or stop them all.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		$key = isset( $_GET['tip'] ) ? sanitize_key( wp_unslash( $_GET['tip'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked on the next line, by key.
		check_admin_referer( 'filedeck_nudge_dismiss_' . $key );
		self::dismiss( $key );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE ) );
		exit;
	}
}
