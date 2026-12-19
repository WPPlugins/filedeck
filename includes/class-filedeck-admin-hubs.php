<?php
/**
 * Admin menu shape: explicit ordering, plus grouping related screens into hubs.
 *
 * The Pro build registered seventeen peer items under Documents, in whatever
 * order their modules happened to hook admin_menu — "Leads" above "Review
 * cycles", "Migrate" wedged between "Bulk add" and "Analytics". Three clusters
 * were doing the same job from three different places, which is why the Bulk
 * add screen had to explain in prose that migration lives somewhere else.
 *
 * This groups those clusters behind one menu item each and pins the whole menu
 * to a deliberate order.
 *
 * Deliberately, a hub changes only PRESENTATION. Every screen keeps its own
 * slug, page hook, capability, render callback and admin-post return URLs:
 * members are hidden from $submenu rather than re-registered, and hiding a
 * submenu entry does not unregister the page. So existing bookmarks, KB deep
 * links and every wp_safe_redirect() back to `page=filedeck-<x>` keep working
 * untouched, and no module's asset gating (which keys off the page hook) moves.
 *
 * Why hiding cannot widen access, since it looks like it might: add_submenu_page()
 * sets $_wp_submenu_nopriv and bails BEFORE it appends to $submenu or sets
 * $_registered_pages, so $submenu can only ever hold entries the current user
 * already passed — and collapse() only ever REMOVES from it. Both globals are
 * untouched here, and user_can_access_admin_page() consults them first.
 *
 * One consequence worth knowing before you move a screen in here: once an entry
 * is out of $submenu, that function's own fallback resolves the page against the
 * PARENT menu's capability (edit_posts, from the CPT) rather than the screen's
 * declared one. It is unreachable — the two checks above deny first, in the same
 * request — but it is why every member's render callback repeats its own
 * capability check, and why a new member must keep doing so.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Submenu ordering + hub grouping.
 */
class FileDeck_Admin_Hubs {

	/**
	 * Members of the hub each slug belongs to, captured during build() so
	 * tabs() can still see labels and capabilities after the entries have been
	 * removed from $submenu.
	 *
	 * hub key => array( slug => array( 'label' => string, 'cap' => string ) )
	 *
	 * @var array<string,array<string,array<string,string>>>
	 */
	protected static $members = array();

	/**
	 * slug => hub key, for the members that were actually collapsed.
	 *
	 * @var array<string,string>
	 */
	protected static $hub_of = array();

	/**
	 * The slug each hub's menu item points at (its first member this user can
	 * reach), for menu highlighting.
	 *
	 * @var array<string,string>
	 */
	protected static $primary = array();

	/**
	 * Hook registrations.
	 */
	public static function init() {
		// After every module has registered (Fields uses priority 30) and after
		// Freemius has added its own items.
		add_action( 'admin_menu', array( __CLASS__, 'build' ), 999 );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight' ), 10, 2 );
		add_filter( 'admin_title', array( __CLASS__, 'admin_title' ), 10, 2 );
	}

	/**
	 * The hubs. A hub collapses when at least two of its members are present
	 * and permitted; below that the single member simply keeps its own menu
	 * entry, which is what the free build (and a lower-privileged user) sees.
	 *
	 * Members are listed in the order their tabs should appear.
	 *
	 * @return array<string,array{title:string,members:array<string,string>}>
	 */
	public static function hubs() {
		return array(
			'import-export' => array(
				'title'   => __( 'Import & Export', 'filedeck' ),
				'members' => array(
					'filedeck-upload'  => __( 'Upload files', 'filedeck' ),
					'filedeck-import'  => __( 'Bulk add & export', 'filedeck' ),
					'filedeck-migrate' => __( 'Migrate', 'filedeck' ),
				),
			),
			// Obligations you discharge, with queues and evidence. Every one
			// of these is AI-tier except Review cycles, so on a plain Pro
			// licence this hub holds one member and stays a flat entry.
			'compliance'    => array(
				'title'   => __( 'Compliance', 'filedeck' ),
				'members' => array(
					'filedeck-acks'          => __( 'Acknowledgments', 'filedeck' ),
					'filedeck-reviews'       => __( 'Review cycles', 'filedeck' ),
					'filedeck-retention'     => __( 'Retention', 'filedeck' ),
					'filedeck-certify'       => __( 'Certification', 'filedeck' ),
					'filedeck-transmittals'  => __( 'Transmittals', 'filedeck' ),
					'filedeck-accessibility' => __( 'Accessibility', 'filedeck' ),
				),
			),
			// Read-only reporting on what already happened. A review-cycle
			// queue is a to-do list rather than a report, which is why it
			// moved to Compliance above.
			'insights'      => array(
				'title'   => __( 'Insights', 'filedeck' ),
				'members' => array(
					'filedeck-analytics' => __( 'Analytics', 'filedeck' ),
					'filedeck-log'       => __( 'Activity log', 'filedeck' ),
				),
			),
			// Contacts the library earned: people who traded an address for a
			// download or asked to hear about changes. Acknowledgments is
			// about people too, but the job is compliance, so it sits above.
			'audience'      => array(
				'title'   => __( 'Audience', 'filedeck' ),
				'members' => array(
					'filedeck-leads'       => __( 'Leads', 'filedeck' ),
					'filedeck-subscribers' => __( 'Subscribers', 'filedeck' ),
				),
			),
		);
	}

	/**
	 * The intended top-to-bottom order. Content first, then the document's own
	 * structure, then the tools that act on the library, then configuration.
	 *
	 * Anything not listed here (Freemius' Upgrade/Account, a third party's
	 * addition) keeps its relative order and follows, so this never silently
	 * drops a menu item it doesn't recognise. That tolerance is deliberate for
	 * OTHER people's menu items and a trap for our own: five AI-tier screens
	 * shipped unlisted and spent a release sorted below Settings, because
	 * appending them is silent and nobody testing a Pro licence can see them.
	 * tests/e2e/specs/admin/ now asserts the rendered order exactly, so a new
	 * FileDeck screen fails CI until it is given a place here.
	 *
	 * @return string[] Menu slugs, in order.
	 */
	protected static function order() {
		$cpt = FileDeck_Post_Type::POST_TYPE;

		return array(
			'edit.php?post_type=' . $cpt,
			'post-new.php?post_type=' . $cpt,
			'edit-tags.php?taxonomy=' . FileDeck_Post_Type::TAX_CAT . '&amp;post_type=' . $cpt,
			'edit-tags.php?taxonomy=' . FileDeck_Post_Type::TAX_TAG . '&amp;post_type=' . $cpt,
			// A smart collection is a category that maintains itself, so it
			// reads as part of the library's structure, not as a tool.
			'filedeck-collections',
			// Fields describes what a document IS, so it belongs beside the
			// taxonomies rather than among the tools.
			'filedeck-fields',
			'filedeck-upload',
			'filedeck-import',
			'filedeck-migrate',
			// Getting documents in, then deciding how they show, then who
			// they are for.
			'filedeck-builder',
			'filedeck-appearance',
			'filedeck-clients',
			'filedeck-acks',
			'filedeck-reviews',
			'filedeck-retention',
			'filedeck-certify',
			'filedeck-transmittals',
			'filedeck-accessibility',
			// Visitors asking for a document in a format they can use: an
			// accessibility duty, so beside the accessibility screen.
			'filedeck-format-requests',
			'filedeck-analytics',
			'filedeck-log',
			'filedeck-leads',
			'filedeck-subscribers',
			'filedeck-cloud',
			'filedeck-settings',
		);
	}

	/**
	 * Reorder the submenu, then collapse each hub into a single entry.
	 */
	public static function build() {
		global $submenu;

		$parent = 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE;
		if ( empty( $submenu[ $parent ] ) ) {
			return;
		}

		$items = self::sort( $submenu[ $parent ] );

		foreach ( self::hubs() as $key => $hub ) {
			$items = self::collapse( $items, $key, $hub );
		}

		$submenu[ $parent ] = array_values( $items ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- reordering our own submenu is the documented way to control menu order.
	}

	/**
	 * Put the submenu into order(), with unrecognised items after it.
	 *
	 * @param array $items Raw $submenu entries.
	 * @return array
	 */
	protected static function sort( $items ) {
		$order   = array_flip( self::order() );
		$known   = array();
		$unknown = array();

		foreach ( $items as $item ) {
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			// Taxonomy URLs are stored with a raw '&' in some WordPress
			// versions and '&amp;' in others; normalise before matching.
			$alt = str_replace( '&', '&amp;', str_replace( '&amp;', '&', $slug ) );
			if ( isset( $order[ $slug ] ) ) {
				$known[ $order[ $slug ] ] = $item;
			} elseif ( isset( $order[ $alt ] ) ) {
				$known[ $order[ $alt ] ] = $item;
			} else {
				$unknown[] = $item;
			}
		}

		ksort( $known );

		return array_merge( array_values( $known ), $unknown );
	}

	/**
	 * Replace a hub's member entries with one entry carrying the hub's title.
	 *
	 * The surviving entry keeps the primary member's slug and capability, so
	 * the menu link lands on a real page and WordPress's own capability check
	 * on the menu item is unchanged.
	 *
	 * @param array  $items Ordered submenu entries.
	 * @param string $key   Hub key.
	 * @param array  $hub   Hub definition.
	 * @return array
	 */
	protected static function collapse( $items, $key, $hub ) {
		$present = array();
		foreach ( $items as $index => $item ) {
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			if ( isset( $hub['members'][ $slug ] ) && current_user_can( (string) $item[1] ) ) {
				$present[ $slug ] = $index;
			}
		}

		// One member (or none) is not a hub — the free build, and any user who
		// can only reach one of the screens, keeps the plain entry.
		if ( count( $present ) < 2 ) {
			return $items;
		}

		// Members in the hub's declared order, not $submenu's.
		$ordered = array();
		foreach ( array_keys( $hub['members'] ) as $slug ) {
			if ( isset( $present[ $slug ] ) ) {
				$ordered[ $slug ] = $present[ $slug ];
			}
		}

		$primary = (string) array_key_first( $ordered );

		foreach ( $ordered as $slug => $index ) {
			self::$members[ $key ][ $slug ] = array(
				'label' => (string) $hub['members'][ $slug ],
				'cap'   => (string) $items[ $index ][1],
				// Captured before the entry is removed: WordPress reads the
				// document title out of $submenu, so a hidden member would
				// otherwise render an empty <title>. See admin_title().
				'title' => isset( $items[ $index ][3] ) && '' !== $items[ $index ][3]
					? (string) $items[ $index ][3]
					: (string) $items[ $index ][0],
			);
			self::$hub_of[ $slug ] = $key;
		}
		self::$primary[ $key ] = $primary;

		// The primary entry becomes the hub; the rest leave the menu but stay
		// registered pages (add_submenu_page's $_registered_pages entry is what
		// grants access, and that is untouched).
		//
		// Only the MENU title (index 0) changes. Index 3 is the page title, which
		// WordPress puts in <title> — leaving it alone keeps the browser tab
		// agreeing with the <h1> the screen actually renders.
		$items[ $ordered[ $primary ] ][0] = (string) $hub['title'];
		foreach ( $ordered as $slug => $index ) {
			if ( $slug !== $primary ) {
				unset( $items[ $index ] );
			}
		}

		return $items;
	}

	/**
	 * Keep the hub's menu item highlighted while a hidden member is open.
	 *
	 * @param string|null $file   Current submenu file.
	 * @param string      $parent Current parent file.
	 * @return string|null
	 */
	public static function highlight( $file, $parent ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the current screen, not acting on it.
		if ( '' === $page || ! isset( self::$hub_of[ $page ] ) ) {
			return $file;
		}
		return self::$primary[ self::$hub_of[ $page ] ];
	}

	/**
	 * Restore the browser title on a hidden member screen.
	 *
	 * get_admin_page_title() reads the current page's title out of $submenu, so
	 * a member that has been removed from the menu leaves WordPress with an
	 * empty $title and a "&lsaquo; Site &#8212; WordPress" document title. The
	 * real title was captured in collapse() before the removal.
	 *
	 * @param string $admin_title Full document title.
	 * @param string $title       Screen title WordPress resolved (empty here).
	 * @return string
	 */
	public static function admin_title( $admin_title, $title ) {
		if ( '' !== trim( (string) $title ) ) {
			return $admin_title;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the current screen, not acting on it.
		if ( '' === $page || ! isset( self::$hub_of[ $page ] ) ) {
			return $admin_title;
		}
		return self::$members[ self::$hub_of[ $page ] ][ $page ]['title'] . $admin_title;
	}

	/**
	 * Print the hub's tab bar. Called by each member screen directly after its
	 * <h1>, so the tabs sit where WordPress users expect them (an admin_notices
	 * hook would put them above the heading).
	 *
	 * Prints nothing when the screen isn't in a collapsed hub — which is
	 * exactly the free build, where these screens stand alone.
	 *
	 * @param string $slug The calling screen's menu slug.
	 */
	public static function tabs( $slug ) {
		$slug = (string) $slug;
		if ( ! isset( self::$hub_of[ $slug ] ) ) {
			return;
		}
		$members = self::$members[ self::$hub_of[ $slug ] ];
		if ( count( $members ) < 2 ) {
			return;
		}

		echo '<nav class="nav-tab-wrapper fdk-hub-tabs">';
		foreach ( $members as $member_slug => $member ) {
			if ( ! current_user_can( $member['cap'] ) ) {
				continue;
			}
			$url = admin_url(
				'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=' . $member_slug
			);
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( $url ),
				$member_slug === $slug ? ' nav-tab-active' : '',
				$member_slug === $slug ? ' aria-current="page"' : '',
				esc_html( $member['label'] )
			);
		}
		echo '</nav>';

		// WordPress relocates admin notices to just after .wp-header-end. Without
		// it they print at the top of .wrap, which would leave the tab row
		// stranded below a stack of notices instead of under its own heading.
		echo '<hr class="wp-header-end" />';
	}
}
