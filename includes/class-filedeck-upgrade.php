<?php
/**
 * One-time data migrations between plugin versions.
 *
 * 2.0.0 — storage prefix rename `fdk_` → `filedeck_` (wordpress.org directory
 * guidelines require prefixes of at least four characters). Renames the post
 * types, taxonomies, meta keys, options, term meta and custom tables in place;
 * public URLs are unaffected (rewrite slugs were always words, not prefixes).
 *
 * Client-area marker (mark_client_areas(), Nov 2026): every category
 * that stores a client rule is marked, so removing its last rule leaves a
 * client area that admits nobody instead of a public category.
 *
 * Beyond those, this class carries the version ledger: it records the
 * version whose data shape is currently on disk and fires `filedeck_upgraded`
 * once per version change, so a module can run a data task when the version it
 * needs has been crossed. Premium modules subscribe to that action rather than
 * free core knowing anything about them.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Version upgrades.
 */
class FileDeck_Upgrade {

	const FLAG = 'filedeck_prefix_migrated';

	/**
	 * Version whose data shape is on disk. Written after each version's tasks
	 * run, so the gap between it and FILEDECK_VERSION is the work still owed.
	 */
	const DATA_VERSION = 'filedeck_data_version';

	/**
	 * Hook registrations. Runs early so the renamed data is in place before
	 * anything queries it on this request.
	 */
	public static function init() {
		if ( ! get_option( self::FLAG ) ) {
			self::migrate_prefixes();
		}

		// Version tasks run LATE, not here: premium modules register their
		// `filedeck_upgraded` listeners from `filedeck_init_modules`, which
		// fires after this method. Dispatching inline would fire the action
		// into an empty listener list and silently skip every premium task —
		// while still recording the new version, so it would never retry.
		add_action( 'filedeck_init_modules', array( __CLASS__, 'run_version_tasks' ), 99 );

		// Every version change, not one: it is a single query when nothing is
		// owed, and it also catches an area whose marker never got written
		// (rules written past the meta API, a database restored from before).
		add_action( 'filedeck_upgraded', array( __CLASS__, 'mark_client_areas' ), 5 );
	}

	/**
	 * Mark every existing client area (FileDeck_Access::TERM_CLIENT_AREA).
	 *
	 * Areas made before the marker existed are client areas only while they
	 * store a rule; marked, they stay one when the last rule is removed.
	 * New rules mark their area as they are written, so this is for the data
	 * already on disk. Idempotent: it only adds a missing marker, never
	 * removes one, and reads a rule the way FileDeck_Access::has_client_rows()
	 * does (any non-blank value).
	 *
	 * @return int How many categories it marked.
	 */
	public static function mark_client_areas() {
		global $wpdb;
		if ( ! class_exists( 'FileDeck_Access' ) || ! class_exists( 'FileDeck_Post_Type' ) ) {
			return 0;
		}
		$keys     = FileDeck_Access::client_rule_keys();
		$in       = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		// Categories storing a non-blank client rule and no marker yet.
		$sql      = "SELECT DISTINCT tm.term_id FROM {$wpdb->termmeta} tm"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = %s"
			. " WHERE tm.meta_key IN ( {$in} ) AND TRIM( tm.meta_value ) <> ''"
			. " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->termmeta} mk WHERE mk.term_id = tm.term_id AND mk.meta_key = %s AND mk.meta_value <> '' )";
		$term_ids = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( FileDeck_Post_Type::TAX_CAT ), $keys, array( FileDeck_Access::TERM_CLIENT_AREA ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb and a placeholder list built from the keys themselves.
		$marked = 0;
		foreach ( array_map( 'intval', (array) $term_ids ) as $term_id ) {
			// The rows the query saw may be stale in the object cache.
			wp_cache_delete( $term_id, 'term_meta' );
			if ( FileDeck_Access::mark_client_area( $term_id ) ) {
				++$marked;
			}
		}
		FileDeck_Access::reset_restriction_cache();
		return $marked;
	}

	/**
	 * Fire `filedeck_upgraded` once per version change, then record the new
	 * version. Listeners receive the version being upgraded FROM and the one
	 * being upgraded TO, and are responsible for their own idempotence.
	 */
	public static function run_version_tasks() {
		$from = (string) get_option( self::DATA_VERSION, '' );

		if ( '' === $from ) {
			// First boot under the ledger. The prefix flag has stored a version
			// string since 2.0.0 and is written on fresh installs too, so it
			// dates the install: a site created on today's build reads as
			// today's version and correctly skips every back-fill. Anything
			// unparseable is treated as ancient — listeners are idempotent and
			// scoped, so an over-broad `from` costs a no-op, not damage.
			$from = (string) get_option( self::FLAG, '' );
			if ( ! preg_match( '/^\d+\.\d+/', $from ) ) {
				$from = '0';
			}
		}

		if ( FILEDECK_VERSION === $from ) {
			return;
		}

		/**
		 * One version change, once. Listeners must be safe to run twice: this
		 * fires again if the option write below is lost, and a site can move
		 * across several versions in one jump.
		 *
		 * @param string $from Version whose data shape was on disk.
		 * @param string $to   Version now running.
		 */
		do_action( 'filedeck_upgraded', $from, FILEDECK_VERSION );

		update_option( self::DATA_VERSION, FILEDECK_VERSION, true );
	}

	/**
	 * Rename all stored `fdk_` data to `filedeck_`. Idempotent: every statement
	 * only touches rows still carrying the old prefix, and the option flag
	 * prevents re-entry on later loads.
	 */
	protected static function migrate_prefixes() {
		global $wpdb;

		// Cheap probe: sites installed at 2.0.0+ have nothing to migrate. Posts
		// OR taxonomy OR options — all three, because the flag below is written
		// on both branches and never reconsidered.
		//
		// The taxonomy arm is not redundant. At 1.x the OPTIONS were already
		// filedeck_*; the only fdk_ options that ever existed were the
		// onboarding flag and six Pro-only ones. So a free 1.x site that never
		// finished the wizard has no fdk_ option at all — and if it also has no
		// fdk_document rows (categories created before any document was added,
		// or every document since deleted) both original arms missed. The flag
		// was then set permanently and the fdk_category / fdk_tag terms, with
		// their fdk_allowed_roles and fdk_password term meta, were never
		// renamed: invisible forever, because that taxonomy no longer exists,
		// leaving the owner to rebuild their categories by hand.
		$has_old = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('fdk_document','fdk_lead') LIMIT 1" ) // phpcs:ignore WordPress.DB
			|| $wpdb->get_var( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('fdk_category','fdk_tag') LIMIT 1" ) // phpcs:ignore WordPress.DB
			|| $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE 'fdk\\_%' LIMIT 1" ); // phpcs:ignore WordPress.DB
		if ( ! $has_old ) {
			update_option( self::FLAG, FILEDECK_VERSION, true );
			return;
		}

		// Post types.
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_type = 'filedeck_document' WHERE post_type = 'fdk_document'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_type = 'filedeck_lead' WHERE post_type = 'fdk_lead'" ); // phpcs:ignore WordPress.DB

		// Taxonomies.
		$wpdb->query( "UPDATE {$wpdb->term_taxonomy} SET taxonomy = 'filedeck_category' WHERE taxonomy = 'fdk_category'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "UPDATE {$wpdb->term_taxonomy} SET taxonomy = 'filedeck_tag' WHERE taxonomy = 'fdk_tag'" ); // phpcs:ignore WordPress.DB

		// Post meta (`_fdk_*` → `_filedeck_*`).
		$wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_key = CONCAT('_filedeck_', SUBSTRING(meta_key, 6)) WHERE meta_key LIKE '\\_fdk\\_%'" ); // phpcs:ignore WordPress.DB

		// Term meta (allowed roles + hashed category passwords).
		$wpdb->query( "UPDATE {$wpdb->termmeta} SET meta_key = CONCAT('filedeck_', SUBSTRING(meta_key, 5)) WHERE meta_key LIKE 'fdk\\_%'" ); // phpcs:ignore WordPress.DB

		// Options (`fdk_*` → `filedeck_*`). Transients are named `_transient_*`
		// so they're untouched and simply expire; cron entries are re-created
		// under the new hook names by each module's scheduler.
		$wpdb->query( "UPDATE IGNORE {$wpdb->options} SET option_name = CONCAT('filedeck_', SUBSTRING(option_name, 5)) WHERE option_name LIKE 'fdk\\_%'" ); // phpcs:ignore WordPress.DB

		// Custom tables. Names are built from literals + the site prefix and
		// escaped anyway; identifiers cannot go through prepare().
		foreach ( array( 'search_index', 'download_log', 'vectors', 'subscriptions' ) as $suffix ) {
			$old = esc_sql( $wpdb->prefix . 'fdk_' . $suffix );
			$new = esc_sql( $wpdb->prefix . 'filedeck_' . $suffix );
			// phpcs:ignore WordPress.DB
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'fdk_' . $suffix ) ) ) {
				$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" ); // phpcs:ignore WordPress.DB
			}
		}

		// Old-name cron events would otherwise fire into the void forever.
		foreach ( array( 'fdk_telemetry_ping', 'fdk_weekly_health', 'fdk_index_document', 'fdk_subscription_digest', 'fdk_ocr_document', 'fdk_cloud_sync', 'fdk_thumb_gen', 'fdk_embed_document', 'fdk_daily_lifecycle', 'fdk_search_reindex' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		clean_taxonomy_cache( 'filedeck_category' );
		clean_taxonomy_cache( 'filedeck_tag' );
		wp_cache_flush();

		// Stored rewrite rules still target the old taxonomy/post-type query
		// vars — regenerate them once everything is registered on this request.
		add_action( 'init', 'flush_rewrite_rules', 999 );

		update_option( self::FLAG, FILEDECK_VERSION, true );
	}
}
