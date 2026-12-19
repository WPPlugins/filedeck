<?php
/**
 * Wave-gate telemetry (free core).
 *
 * A tiny, opt-in weekly ping so the roadmap's wave gates (e.g. "≥30% of installs
 * have indexing on before we build the next indexing-dependent feature") can be
 * evaluated. Freemius reports plan + version but NOT feature-usage flags like
 * "is the search index on", which is exactly what the gates need — so this adds
 * a handful of boolean flags on top.
 *
 * TRI-STATE, not boolean. search_index / ocr / subscriptions / ai_mode all
 * describe Pro-only modules that ops/build-free.sh STRIPS from the free build,
 * so in a free install the question "is indexing on?" has no answer — the
 * feature isn't there to be on. Reporting a flat 0 conflated "user has it off"
 * with "this build cannot have it", and since 100% of installs are free that
 * pinned every one of these flags to 0 forever: the indexing wave gate read
 * 0% as hard evidence of no demand when it was really just measuring the
 * absence of the code. They now report 'n/a' when the module is absent, so a
 * gate computed over them can be honestly restricted to builds that could
 * have answered. Do NOT send null — the receiver's is_scalar() whitelist drops
 * it, which is indistinguishable from an old plugin that never sent the key.
 *
 * Consent: this ONLY sends when the site has opted in to Freemius usage
 * tracking. If the user skipped or declined Freemius opt-in, nothing is ever
 * sent. It carries no document contents, URLs, emails or IPs — only anonymous
 * boolean flags, a bucketed document count, and the plugin/PHP/WP versions.
 *
 * ACTIVATION + FAILURE FIELDS (added October 2026). The daily brief needs to know whether
 * new installs get a library live (install -> first upload -> first publish)
 * and whether imports or OCR are failing on customer sites — none of which
 * Freemius can see. The consent design, deliberately unchanged in kind:
 *   - Same gate. Nothing new is sent without the Freemius usage-tracking
 *     opt-in; the milestones are only READ from the site's own data, so a site
 *     that opts in later reports them then.
 *   - Anonymous. `site` is a random 32-hex token minted on the site (not
 *     derived from its URL, email or Freemius id) so several pings from one
 *     site count once. The receiver stores no IP. Uninstall deletes it.
 *   - Coarse. Dates are days, never times; OCR failures are bucketed; the
 *     import field says only none / ok / some_failed for the last 7 days.
 *     Sample documents never count as an upload or a publish.
 *   - Disclosed in readme.txt's "External services" FAQ and the KB FAQ.
 * Three extra pings at days 1, 3 and 8 after a FRESH install (still gated)
 * make "published within 7 days" measurable; afterwards the weekly ping only.
 *
 * ACTIVATION + SETUP FIELDS (31 Oct 2026, onboarding roadmap item 16). The
 * brief defines activation as "a library page seen live with three or more of
 * the site's own documents, by the day after install", and a paid site as
 * activated when "a Pro feature someone switched on is in use by day 7". Same
 * consent gate, same coarseness:
 *   - page_live: the day a library was first shown on a published, public
 *     front-end page (marked once, on that view; see note_library_shown()).
 *   - third_publish: the day the third real document was published, by the
 *     same rules as first_publish.
 *   - Flags, never counts or names: own documents in a category, how the
 *     "Get your library live" checklist ended, automatic updates, previews,
 *     and the Pro features that only run when someone sets them up (client
 *     areas, access rules, activity log, an import).
 *   - One more ping, 'pro8', 8 days (and up to 12 hours) after a paid plan
 *     started on this site, so "in use by day 7" is read from that day's
 *     state. The start day itself stays on the site: sent in every ping, it
 *     would match one purchase in Freemius and so name the buyer.
 *   - On a paid licence it also needs "View Diagnostic Info" allowed
 *     (diagnostics_allowed()).
 *
 * The receiving endpoint is a flat log on getfiledeck.com infrastructure and is
 * filterable (filedeck_telemetry_endpoint); the whole feature can be disabled
 * with the filedeck_telemetry_enabled filter.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Anonymous wave-gate telemetry.
 */
class FileDeck_Telemetry {

	const CRON_HOOK = 'filedeck_telemetry_ping';
	const ENDPOINT  = 'https://in.getfiledeck.com/telemetry';

	/** One-off pings in a fresh install's first week (args: [ days ]). */
	const EARLY_HOOK = 'filedeck_telemetry_early_ping';

	/** Random per-site token: lets several pings from one site count once. */
	const SITE_OPTION = 'filedeck_telemetry_site';

	/** First-upload / first-publish days, kept once found so they never move. */
	const MILESTONES_OPTION = 'filedeck_milestones';

	/**
	 * The day a library was first shown on a live page. Its own small option,
	 * autoloaded, because every library render reads it until it is set.
	 */
	const PAGE_LIVE_OPTION = 'filedeck_page_live';

	/** The ping 8 days after a paid plan starts. */
	const PRO_HOOK = 'filedeck_telemetry_pro_ping';

	/** The paid-plan start day the 'pro8' ping was armed for. */
	const PRO_ARMED_OPTION = 'filedeck_telemetry_pro_armed';

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON_HOOK, array( __CLASS__, 'send' ) );
		add_action( self::EARLY_HOOK, array( __CLASS__, 'early_ping' ) );
		add_action( self::PRO_HOOK, array( __CLASS__, 'pro_ping' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		// A licence is activated in wp-admin, so that is where its ping is armed.
		add_action( 'admin_init', array( __CLASS__, 'arm_pro_ping' ) );
	}

	/**
	 * Arm the first-week pings (days 1, 3 and 8) — on activation, and only for a
	 * fresh install: re-activating a months-old install must not re-enter the
	 * new-install cohort. Each ping still checks consent when it fires, which is
	 * after the opt-in screen has been answered.
	 */
	public static function schedule_early() {
		$installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );
		if ( ! $installed || $installed < time() - 2 * DAY_IN_SECONDS ) {
			return;
		}
		foreach ( array( 1, 3, 8 ) as $days ) {
			if ( ! wp_next_scheduled( self::EARLY_HOOK, array( $days ) ) ) {
				wp_schedule_single_event( $installed + $days * DAY_IN_SECONDS, self::EARLY_HOOK, array( $days ) );
			}
		}
	}

	/**
	 * A first-week ping.
	 *
	 * @param int $days Days since install it was armed for.
	 */
	public static function early_ping( $days = 0 ) {
		self::send( 'day' . absint( $days ) );
	}

	/**
	 * Arm the 'pro8' ping for this site's paid plan, once per plan start.
	 *
	 * A site that has been on a paid plan for longer than 8 days records the
	 * start and arms nothing: it is not new, and its day 8 has gone. As with
	 * the first-week pings, consent is checked when the ping fires.
	 */
	public static function arm_pro_ping() {
		// Network admin reads the network's first licence, not this site's.
		if ( is_network_admin() || ! class_exists( 'FileDeck_License' ) || ! FileDeck_License::is_pro() ) {
			return;
		}
		$start = self::pro_start_time();
		if ( ! $start ) {
			return;
		}
		$day = gmdate( 'Y-m-d', $start );
		if ( get_option( self::PRO_ARMED_OPTION ) === $day ) {
			return;
		}
		update_option( self::PRO_ARMED_OPTION, $day ); // Autoloaded: read on every admin request.
		wp_clear_scheduled_hook( self::PRO_HOOK ); // A new plan start replaces an earlier one's ping.
		// Up to 12 hours late on purpose: the purchase day stays on the site
		// (it is never sent), and a ping on the minute would give it away.
		$at = $start + 8 * DAY_IN_SECONDS + wp_rand( 0, 12 * HOUR_IN_SECONDS );
		if ( $at > time() ) {
			wp_schedule_single_event( $at, self::PRO_HOOK );
		}
	}

	/**
	 * The ping 8 days after a paid plan started.
	 */
	public static function pro_ping() {
		self::send( 'pro8' );
	}

	/**
	 * When this site's paid plan started (unix time), or 0 on the free plan or
	 * when no licence can be read (a constant-forced Pro build, say, which is
	 * no customer's purchase).
	 *
	 * The licence's purchase time, but never before the install: a licence
	 * bought in August for a site installed in October starts that site's
	 * clock in October. Not measured: a licence moved onto a site that was
	 * already installed before the purchase's day 8, whose clock has run out.
	 *
	 * @return int
	 */
	protected static function pro_start_time() {
		if ( ! class_exists( 'FileDeck_License' ) || ! FileDeck_License::is_pro() || ! function_exists( 'filedeck_fs' ) ) {
			return 0;
		}
		$fs      = filedeck_fs();
		$license = is_object( $fs ) && method_exists( $fs, '_get_license' ) ? $fs->_get_license() : null;
		// Freemius dates are UTC with no zone ("2026-10-23 11:22:41").
		$created = is_object( $license ) && ! empty( $license->created ) ? (int) strtotime( $license->created . ' UTC' ) : 0;
		/**
		 * The licence's purchase time (unix), as read from Freemius.
		 *
		 * @param int $created 0 when no licence can be read.
		 */
		$created = (int) apply_filters( 'filedeck_telemetry_licence_created', $created );
		if ( ! $created ) {
			return 0;
		}
		return max( $created, (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION ) );
	}

	/**
	 * Mark the day a library was first shown on a live page: a published page
	 * with no password, viewed on the front end. Called by the library
	 * shortcode, the block, [filedeck_my_documents] and the client portal, so
	 * it catches page builders and block templates that a search of post
	 * content would miss; the library builder's preview renders without them.
	 *
	 * Not a preview, the Customizer, the block editor (its previews come over
	 * REST), a feed, AJAX, cron, WP-CLI, or a render before the page's query
	 * has run. Writes once per site, ever; until then it costs one cached
	 * option read per library shown.
	 */
	public static function note_library_shown() {
		if ( '' !== (string) get_option( self::PAGE_LIVE_OPTION, '' ) ) {
			return;
		}
		// A network library renders another site's library switched to it:
		// that site's option is not this page's to write.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( is_multisite() && ms_is_switched() ) || ! did_action( 'wp' ) || is_feed() || is_preview() || is_customize_preview() ) {
			return;
		}
		// The post whose content holds the library: the page itself, or, in a
		// list of posts, the one being shown (a private post in the blog index
		// an editor sees is not a live page).
		$host = in_the_loop() ? get_post() : ( is_singular() ? get_queried_object() : null );
		if ( ( is_singular() || in_the_loop() ) && ( ! $host instanceof WP_Post || 'publish' !== $host->post_status || '' !== $host->post_password ) ) {
			return;
		}
		update_option( self::PAGE_LIVE_OPTION, gmdate( 'Y-m-d' ) );
	}

	/**
	 * Ensure a 'weekly' cron schedule exists — core does not guarantee one, and
	 * the module that usually adds it (Health) is Pro-only, so free builds need
	 * their own copy.
	 *
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function cron_schedule( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once weekly', 'filedeck' ),
			);
		}
		return $schedules;
	}

	/**
	 * Ensure the weekly ping is scheduled (removes it if telemetry is disabled).
	 */
	public static function maybe_schedule() {
		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		if ( ! self::is_enabled() ) {
			if ( $scheduled ) {
				wp_unschedule_event( $scheduled, self::CRON_HOOK );
			}
			return;
		}
		if ( ! $scheduled ) {
			// Jittered first run so pings don't all land at once.
			wp_schedule_event( time() + HOUR_IN_SECONDS + wp_rand( 0, 6 * HOUR_IN_SECONDS ), 'weekly', self::CRON_HOOK );
		}
	}

	/**
	 * Clear the scheduled ping (deactivation).
	 */
	public static function clear_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_unschedule_hook( self::EARLY_HOOK );
		wp_clear_scheduled_hook( self::PRO_HOOK );
		// Re-activated within the 8 days, the ping is armed again.
		delete_option( self::PRO_ARMED_OPTION );
	}

	/**
	 * Whether telemetry may run: the feature filter is on AND the site opted in
	 * to Freemius usage tracking (our consent gate).
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( ! apply_filters( 'filedeck_telemetry_enabled', true ) ) {
			return false;
		}
		if ( ! function_exists( 'filedeck_fs' ) ) {
			return false;
		}
		$fs = filedeck_fs();
		if ( is_object( $fs ) && method_exists( $fs, 'is_registered' ) && method_exists( $fs, 'is_tracking_allowed' ) ) {
			return $fs->is_registered() && $fs->is_tracking_allowed() && self::diagnostics_allowed( $fs );
		}
		return false;
	}

	/**
	 * On a paid licence, whether the site allows Freemius's optional "View
	 * Diagnostic Info" (WordPress & PHP versions), which this ping also sends.
	 *
	 * Freemius's is_tracking_allowed() answers for a different permission once
	 * premium code runs: the licence's REQUIRED "View License Essentials",
	 * which every activated licence has. So a buyer who skipped the free
	 * opt-in, activated a licence and left diagnostics off still read as
	 * "allowed" (Freemius stores diagnostics as off for exactly that buyer).
	 * Diagnostics must have been allowed explicitly, or, never asked about,
	 * the free opt-in must have been given. On the free plan the opt-in IS
	 * is_tracking_allowed(), so nothing more is asked.
	 *
	 * @param object $fs The Freemius instance.
	 * @return bool
	 */
	protected static function diagnostics_allowed( $fs ) {
		return class_exists( 'FS_Permission_Manager' ) && self::permits_diagnostics( FS_Permission_Manager::instance( $fs ) );
	}

	/**
	 * The rule diagnostics_allowed() applies, given the permission manager (a
	 * parameter so the suite can ask it about a paid licence it cannot buy).
	 *
	 * @param object $pm FS_Permission_Manager, or anything with its three methods.
	 * @return bool
	 */
	public static function permits_diagnostics( $pm ) {
		if ( ! $pm->is_premium_context() ) {
			return true;
		}
		if ( $pm->is_permission_set( FS_Permission_Manager::PERMISSION_DIAGNOSTIC ) ) {
			return $pm->is_permission_allowed( FS_Permission_Manager::PERMISSION_DIAGNOSTIC );
		}
		return $pm->is_permission_set( FS_Permission_Manager::PERMISSION_SITE )
			&& $pm->is_permission_allowed( FS_Permission_Manager::PERMISSION_SITE );
	}

	/**
	 * Bucket a document count so the exact figure never leaves the site.
	 *
	 * @param int $n Count.
	 * @return string
	 */
	protected static function bucket( $n ) {
		if ( $n <= 0 ) {
			return '0';
		}
		if ( $n <= 10 ) {
			return '1-10';
		}
		if ( $n <= 50 ) {
			return '11-50';
		}
		if ( $n <= 200 ) {
			return '51-200';
		}
		if ( $n <= 1000 ) {
			return '201-1000';
		}
		return '1000+';
	}

	/**
	 * Render a Pro-module flag as a tri-state string.
	 *
	 * Sent as a string, never null: the receiver whitelists on is_scalar(), so
	 * a null would be dropped and read back as "old plugin, key never sent"
	 * rather than "module absent" — the exact ambiguity this replaces.
	 *
	 * @param bool|null $on True/false when the module is present, null when it
	 *                      was stripped from this build.
	 * @return string '1', '0', or 'n/a'.
	 */
	protected static function flag( $on ) {
		if ( null === $on ) {
			return 'n/a';
		}
		return $on ? '1' : '0';
	}

	/**
	 * The site's random telemetry token, minted on first use.
	 *
	 * @return string 32 lowercase hex characters.
	 */
	protected static function site_id() {
		$id = (string) get_option( self::SITE_OPTION, '' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			$id = bin2hex( random_bytes( 16 ) );
			update_option( self::SITE_OPTION, $id, false );
		}
		return $id;
	}

	/**
	 * The day (UTC, Y-m-d) the site's first real document arrived — with a
	 * file attached ('upload') or published ('publish') — or '' if there is
	 * none.
	 *
	 * Read from the data rather than recorded by a save hook: sample documents
	 * get their marker only AFTER they are inserted, so a hook would count the
	 * sample library as the customer's first upload. Direct SQL, not
	 * get_posts(): in cron no user is logged in and FileDeck's own access
	 * filters would hide a restricted first document. Found days are kept, so
	 * deleting that document later does not move the milestone.
	 *
	 * A post date is not an arrival date. The importers keep each source
	 * item's own date (a library migrated today can be dated 2019), and anyone
	 * can backdate a document. So an imported document counts from its import
	 * (the importer's '_filedeck_import_date_gmt'): its upload IS the import,
	 * and it was published no earlier. And no day is before the install day,
	 * which stands in for imports made before that meta existed and for
	 * backdated documents. A kept day before the install day was found by the
	 * rule before this one, and is found again.
	 *
	 * With $nth above 1, the day the nth such document arrived (the third
	 * published one is the brief's activation threshold), by the same rules.
	 *
	 * @param string $which 'upload' or 'publish'.
	 * @param int    $nth   Which document: 1 for the first.
	 * @return string
	 */
	protected static function first_document_day( $which, $nth = 1 ) {
		$nth       = max( 1, (int) $nth );
		$key       = 1 === $nth ? $which : $which . $nth;
		$installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );
		$floor     = $installed ? gmdate( 'Y-m-d', $installed ) : '';
		$kept      = (array) get_option( self::MILESTONES_OPTION, array() );
		if ( ! empty( $kept[ $key ] ) && (string) $kept[ $key ] >= $floor ) {
			return (string) $kept[ $key ];
		}
		global $wpdb;
		if ( 'publish' === $which ) {
			$status = "p.post_status = 'publish'";
			$when   = 'CASE WHEN i.meta_value > p.post_date_gmt THEN i.meta_value ELSE p.post_date_gmt END';
		} else {
			$status = "p.post_status IN ( 'publish', 'draft', 'pending', 'private', 'future' )";
			// A draft has no UTC date until it is published, and one inserted
			// by code (a front-end submission, an import batched as drafts) no
			// UTC modified time either. Its local date stands in, right to
			// within the site's UTC offset; a zero date would be the MIN.
			$when = "COALESCE( i.meta_value, CASE
				WHEN p.post_date_gmt <> '0000-00-00 00:00:00' THEN p.post_date_gmt
				WHEN p.post_modified_gmt <> '0000-00-00 00:00:00' THEN p.post_modified_gmt
				ELSE p.post_date END )";
		}
		$from  = "FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} i ON i.post_id = p.ID AND i.meta_key = %s
			WHERE p.post_type = %s AND {$status}
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = %s )
			AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} f WHERE f.post_id = p.ID AND (
				( f.meta_key = '_filedeck_file_id' AND f.meta_value NOT IN ( '', '0' ) )
				OR ( f.meta_key = '_filedeck_external_url' AND f.meta_value <> '' ) ) )";
		$valid = static function ( $v ) {
			return preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) $v ) && 0 !== strpos( (string) $v, '0000' );
		};
		if ( 1 === $nth ) {
			$first = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN( {$when} ) {$from}", '_filedeck_import_date_gmt', FileDeck_Post_Type::POST_TYPE, FileDeck_Sample_Content::MARKER ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		} else {
			// One arrival per document (MIN: a document with two import-date
			// rows still counts once), the earliest first. A few spare rows, as
			// a zero date sorts first and is skipped rather than counted.
			$days  = $wpdb->get_col( $wpdb->prepare( "SELECT MIN( {$when} ) AS arrived {$from} GROUP BY p.ID ORDER BY arrived ASC LIMIT %d", '_filedeck_import_date_gmt', FileDeck_Post_Type::POST_TYPE, FileDeck_Sample_Content::MARKER, $nth + 10 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$days  = array_values( array_filter( (array) $days, $valid ) );
			$first = isset( $days[ $nth - 1 ] ) ? (string) $days[ $nth - 1 ] : '';
		}
		$day = $valid( $first ) ? substr( $first, 0, 10 ) : '';
		if ( '' !== $day ) {
			$day          = max( $day, $floor );
			$kept[ $key ] = $day;
			update_option( self::MILESTONES_OPTION, $kept, false );
		}
		return $day;
	}

	/**
	 * Whether a real document (not a sample) is published in a category: the
	 * checklist's "Sort them into categories" step, read for the whole site.
	 *
	 * @return string '1' or '0'.
	 */
	public static function categorised() {
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->posts} p
				JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id AND t.taxonomy = %s
				WHERE p.post_type = %s AND p.post_status = 'publish'
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = %s )
				LIMIT 1",
				FileDeck_Post_Type::TAX_CAT,
				FileDeck_Post_Type::POST_TYPE,
				FileDeck_Sample_Content::MARKER
			)
		);
		return $found ? '1' : '0';
	}

	/**
	 * How the "Get your library live" checklist ended, for the whole site: any
	 * administrator finishing it is 'done', else any hiding it is 'hidden';
	 * 'open' while it can still show, 'n/a' on a site past the checklist's
	 * window. Its state is per person (user options), so read across users.
	 *
	 * @return string
	 */
	protected static function checklist_state() {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix();
		$ended  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key IN ( %s, %s ) AND meta_value NOT IN ( '', '0' )",
				$prefix . FileDeck_Onboarding::CHECKLIST_DONE,
				$prefix . FileDeck_Onboarding::CHECKLIST_HIDDEN
			)
		);
		if ( in_array( $prefix . FileDeck_Onboarding::CHECKLIST_DONE, (array) $ended, true ) ) {
			return 'done';
		}
		if ( $ended ) {
			return 'hidden';
		}
		$installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );
		return $installed && $installed >= time() - FileDeck_Onboarding::CHECKLIST_WINDOW ? 'open' : 'n/a';
	}

	/**
	 * Whether WordPress updates FileDeck automatically: the Plugins screen's
	 * setting, or a host or plugin forcing it either way.
	 *
	 * @return string '1' or '0'.
	 */
	protected static function auto_updates() {
		$on = in_array( plugin_basename( FILEDECK_FILE ), (array) get_site_option( 'auto_update_plugins', array() ), true );
		if ( ! function_exists( 'wp_is_auto_update_forced_for_item' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( function_exists( 'wp_is_auto_update_forced_for_item' ) ) {
			$forced = wp_is_auto_update_forced_for_item( 'plugin', null, (object) array( 'plugin' => plugin_basename( FILEDECK_FILE ) ) );
			if ( null !== $forced ) {
				$on = (bool) $forced;
			}
		}
		return $on ? '1' : '0';
	}

	/**
	 * The Pro features that only run once someone sets them up: a client area,
	 * an access rule, the activity log, an import. 'n/a' where the module is not
	 * in this build. Automatic ones (the search index) would say nothing about
	 * whether a buyer got started, so they are not here.
	 *
	 * @return array
	 */
	protected static function pro_setup() {
		global $wpdb;
		$out = array(
			'clients'      => 'n/a',
			'access_rules' => 'n/a',
			'activity_log' => 'n/a',
			'imported'     => 'n/a',
		);
		$term_rule = static function ( $keys ) use ( $wpdb ) {
			$in = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
			return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->termmeta} m JOIN {$wpdb->term_taxonomy} t ON t.term_id = m.term_id AND t.taxonomy = %s WHERE m.meta_key IN ( {$in} ) AND m.meta_value <> '' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					array_merge( array( FileDeck_Post_Type::TAX_CAT ), $keys )
				)
			);
		};
		if ( class_exists( 'FileDeck_Clients' ) ) {
			// A category with named people or an email domain, or one marked
			// as a client area (its rules since removed), is a client area.
			$out['clients'] = $term_rule( array( FileDeck_Access::TERM_USER, FileDeck_Access::TERM_DOMAIN, FileDeck_Access::TERM_CLIENT_AREA ) ) ? '1' : '0';
		}
		if ( class_exists( 'FileDeck_Access_UI' ) ) {
			$restricted_doc = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->postmeta} v JOIN {$wpdb->posts} p ON p.ID = v.post_id AND p.post_type = %s
					WHERE v.meta_key = '_filedeck_visibility' AND v.meta_value <> ''
					AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = %s )
					LIMIT 1",
					FileDeck_Post_Type::POST_TYPE,
					FileDeck_Sample_Content::MARKER
				)
			);
			$out['access_rules'] = $restricted_doc || $term_rule(
				array( FileDeck_Access::TERM_ROLES, FileDeck_Access::TERM_PASSWORD, FileDeck_Access::TERM_USER, FileDeck_Access::TERM_DOMAIN, FileDeck_Access::TERM_GROUP, FileDeck_Access::TERM_PLAN, FileDeck_Access::TERM_CLIENT_AREA )
			) ? '1' : '0';
		}
		if ( class_exists( 'FileDeck_Log' ) ) {
			$out['activity_log'] = FileDeck_Log::enabled() ? '1' : '0';
		}
		if ( class_exists( 'FileDeck_Importers' ) ) {
			$out['imported'] = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", FileDeck_Importers::SRC_META ) ) ? '1' : '0'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $out;
	}

	/**
	 * How the last import went, if one finished in the last 7 days.
	 *
	 * @return string 'n/a' (no importer in this build), 'none', 'ok' or 'some_failed'.
	 */
	protected static function import_state() {
		if ( ! class_exists( 'FileDeck_Importers' ) ) {
			return 'n/a';
		}
		$last = get_option( FileDeck_Importers::RESULT_OPTION );
		if ( ! is_array( $last ) || empty( $last['finished'] ) ) {
			return 'none';
		}
		// `finished` is site-local time (current_time( 'mysql' )).
		$ts = strtotime( get_gmt_from_date( (string) $last['finished'] ) . ' UTC' );
		if ( ! $ts || $ts < time() - 7 * DAY_IN_SECONDS ) {
			return 'none';
		}
		return empty( $last['failed'] ) ? 'ok' : 'some_failed';
	}

	/**
	 * Documents whose OCR stopped on an error, bucketed ('n/a' without OCR).
	 *
	 * @return string
	 */
	protected static function ocr_failed() {
		if ( ! class_exists( 'FileDeck_OCR' ) || ! method_exists( 'FileDeck_OCR', 'status' ) ) {
			return 'n/a';
		}
		$status = FileDeck_OCR::status();
		return self::bucket( isset( $status['failed'] ) ? (int) $status['failed'] : 0 );
	}

	/**
	 * Build the anonymous payload of wave-gate flags.
	 *
	 * @param string $event Why this ping is being sent: 'weekly', 'day1'/'day3'/'day8', or 'pro8'.
	 * @return array
	 */
	public static function payload( $event = 'weekly' ) {
		// null = the module isn't in this build, so there is no answer to give.
		// The guards must stay lazy: the whole point is that these classes do
		// not exist to be called in a free build.
		$search_on = null;
		if ( class_exists( 'FileDeck_Search' ) && method_exists( 'FileDeck_Search', 'indexed_count' ) ) {
			$search_on = FileDeck_Search::indexed_count() > 0;
		}

		$ocr_on = null;
		if ( class_exists( 'FileDeck_OCR' ) && method_exists( 'FileDeck_OCR', 'is_enabled' ) ) {
			$ocr_on = (bool) FileDeck_OCR::is_enabled();
		}

		$subs_used = null;
		if ( class_exists( 'FileDeck_Subscribe' ) && method_exists( 'FileDeck_Subscribe', 'counts' ) ) {
			$counts    = FileDeck_Subscribe::counts();
			$subs_used = ! empty( $counts['active'] );
		}

		// Settings hold ai_mode in every build, but only the stripped Pro
		// settings screen can ever write it — so without that module 'off' is
		// not a user choice, it's the absence of a chooser.
		$ai_mode = class_exists( 'FileDeck_Embeddings' ) && method_exists( 'FileDeck_Embeddings', 'mode' )
			? (string) FileDeck_Embeddings::mode()
			: 'n/a';

		$doc_count = (int) wp_count_posts( FileDeck_Post_Type::POST_TYPE )->publish;

		// How the setup wizard ended, for the onboarding funnel: 'completed' /
		// 'skipped' / 'dismissed' (recorded per exit since 2.52.0), 'done' for
		// installs that finished before outcomes were recorded, 'started' for
		// opened-but-never-finished, 'pending' for never seen.
		$onboarding = (string) get_option( FileDeck_Onboarding::OUTCOME_OPTION );
		if ( '' === $onboarding ) {
			if ( get_option( FileDeck_Onboarding::DONE_OPTION ) ) {
				$onboarding = 'done';
			} else {
				$onboarding = get_option( FileDeck_Onboarding::STARTED_OPTION ) ? 'started' : 'pending';
			}
		}

		$sample_lib = get_option( 'filedeck_sample_loaded' ) || FileDeck_Sample_Content::is_installed();

		// How far the library builder got: 'opened', 'imported' (a shortcode
		// loaded into it), 'created' (a page made with it), or 'unused'.
		$builder = (string) get_option( FileDeck_Library_Builder::STAGE_OPTION, '' );

		// First activation (unix time). Sites upgraded from before the review
		// prompt existed were stamped on that upgrade, so they read as older
		// installs — never as new ones — which is the safe direction.
		$installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );

		$page_live = (string) get_option( self::PAGE_LIVE_OPTION, '' );
		$settings  = FileDeck_Settings::get();

		return array_merge(
			array(
				'v'            => '1',
				'plugin'       => FILEDECK_VERSION,
				'php'          => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
				'wp'           => get_bloginfo( 'version' ),
				'tier'         => (string) apply_filters( 'filedeck_tier', 'free' ),
				'docs'         => self::bucket( $doc_count ),
				'search_index' => self::flag( $search_on ),
				'ocr'          => self::flag( $ocr_on ),
				'ai_mode'      => $ai_mode,
				'subscriptions'=> self::flag( $subs_used ),
				'onboarding'   => $onboarding,
				'sample_lib'   => $sample_lib ? 1 : 0,
				'builder'      => '' !== $builder ? $builder : 'unused',
				// Activation + failure fields (see the class docblock's consent notes).
				'event'         => preg_match( '/^(weekly|day\d{1,2}|pro8)$/', (string) $event ) ? (string) $event : 'weekly',
				'site'          => self::site_id(),
				'installed'     => $installed ? gmdate( 'Y-m-d', $installed ) : '',
				'first_upload'  => self::first_document_day( 'upload' ),
				'first_publish' => self::first_document_day( 'publish' ),
				'import_week'     => self::import_state(),
				'ocr_failed'    => self::ocr_failed(),
				// Activation + setup fields (31 Oct 2026; the class docblock).
				'page_live'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $page_live ) ? $page_live : '',
				'third_publish' => self::first_document_day( 'publish', 3 ),
				'categorised'   => self::categorised(),
				'checklist'     => self::checklist_state(),
				'auto_updates'  => self::auto_updates(),
				'previews'      => empty( $settings['enable_preview'] ) ? '0' : '1',
			),
			self::pro_setup()
		);
	}

	/**
	 * Send a ping (non-blocking; failures are ignored).
	 *
	 * @param string $event 'weekly' (the cron's default), a first-week 'dayN', or 'pro8'.
	 */
	public static function send( $event = 'weekly' ) {
		if ( ! self::is_enabled() ) {
			return;
		}
		$endpoint = (string) apply_filters( 'filedeck_telemetry_endpoint', self::ENDPOINT );
		if ( '' === $endpoint || 0 !== strpos( $endpoint, 'https://' ) ) {
			return;
		}
		wp_remote_post( $endpoint, self::request_args( wp_json_encode( self::payload( is_string( $event ) && '' !== $event ? $event : 'weekly' ) ) ) );
	}

	/**
	 * The HTTP request a ping is sent with.
	 *
	 * The User-Agent is set on purpose: WordPress's default one is
	 * "WordPress/<version>; <home URL>", so without it every ping would hand the
	 * site's address to the receiver's access logs, next to the client IP and a
	 * timestamp that matches the stored row — and the body's care to carry no
	 * URL would be undone one layer down. The readme and the privacy policy
	 * promise the address is never sent; this is where that promise is kept.
	 *
	 * @param string $body The JSON payload.
	 * @return array wp_remote_post() arguments.
	 */
	public static function request_args( $body ) {
		return array(
			'timeout'    => 5,
			'blocking'   => false,
			'user-agent' => 'FileDeck/' . FILEDECK_VERSION,
			'headers'    => array( 'Content-Type' => 'application/json' ),
			'body'       => (string) $body,
		);
	}
}
