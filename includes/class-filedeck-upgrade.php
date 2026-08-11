<?php
/**
 * One-time data migrations between plugin versions.
 *
 * 2.0.0 — storage prefix rename `fdk_` → `filedeck_` (wordpress.org directory
 * guidelines require prefixes of at least four characters). Renames the post
 * types, taxonomies, meta keys, options, term meta and custom tables in place;
 * public URLs are unaffected (rewrite slugs were always words, not prefixes).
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
	 * Hook registrations. Runs early so the renamed data is in place before
	 * anything queries it on this request.
	 */
	public static function init() {
		if ( get_option( self::FLAG ) ) {
			return;
		}
		self::migrate_prefixes();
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
