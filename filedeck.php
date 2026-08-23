<?php
/**
 * Plugin Name:       FileDeck – Document Library & Download Manager
 * Plugin URI:        https://www.getfiledeck.com
 * Description:       List documents and downloads in a searchable, sortable, filterable table, grid, or folder layout. Instant search, previews, access control, download tracking, block + shortcode.
 * Version:           2.71.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            FileDeck
 * Author URI:        https://www.getfiledeck.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       filedeck
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

define( 'FILEDECK_VERSION', '2.71.0' );
define( 'FILEDECK_FILE', __FILE__ );
define( 'FILEDECK_DIR', plugin_dir_path( __FILE__ ) );
define( 'FILEDECK_URL', plugin_dir_url( __FILE__ ) );

/**
 * Freemius SDK bootstrap (licensing + updates + the free/Pro two-build model).
 *
 * The SDK ships in BOTH builds (free and Pro) — it is what recognises a
 * licence and powers the upgrade UI. is_premium is false in source; Freemius
 * flips it to true when it builds the premium zip. Only the PUBLIC key is here
 * (never the secret key). See docs/free-pro-split-plan.md for the config.
 */
if ( ! function_exists( 'filedeck_fs' ) ) {
	function filedeck_fs() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Freemius accessor follows the SDK's <slug>_fs convention; renaming breaks the licensing wiring throughout the plugin.
		global $filedeck_fs;

		if ( ! isset( $filedeck_fs ) ) {
			require_once FILEDECK_DIR . 'vendor/freemius/start.php';

			$filedeck_fs = fs_dynamic_init( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Freemius SDK global, part of the <slug>_fs accessor convention.
				array(
					'id'                  => '34372',
					'slug'                => 'filedeck',
					'type'                => 'plugin',
					'public_key'          => 'pk_709bbc2703fb39b37efd190ce03d4',
					'is_premium'          => false,
					'premium_suffix'      => 'Pro',
					'has_premium_version' => true,
					'has_addons'          => false,
					'has_paid_plans'      => true,
					'menu'                => array(
						'slug'    => 'edit.php?post_type=filedeck_document',
						'contact' => false,
						'support' => false,
					),
				)
			);
		}

		return $filedeck_fs;
	}

	// Init Freemius.
	filedeck_fs();
	// Pricing page: show plan prices as annual totals ($59/year) rather than
	// monthly equivalents — annual-only billing is the honest framing.
	filedeck_fs()->add_filter( 'pricing/show_annual_in_monthly', '__return_false' );
	// Signal that the SDK was initiated.
	do_action( 'filedeck_fs_loaded' );
}

/**
 * Data cleanup on uninstall.
 *
 * Wired through Freemius's `after_uninstall` action rather than a bundled
 * uninstall.php: Freemius rejects a plugin whose main folder ships
 * uninstall.php (it breaks Freemius's uninstall-event tracking). This runs
 * in the same isolated uninstall context, with the plugin loaded.
 *
 * Documents and their files are preserved by default — deleting user content
 * on uninstall is hostile. Only when the site owner enabled "Delete all data
 * on uninstall" are documents, leads, and taxonomy terms removed too (uploaded
 * files stay in the Media Library).
 */
function filedeck_uninstall_cleanup() {
	$fdk_settings = get_option( 'filedeck_settings' );

	if ( is_array( $fdk_settings ) && ! empty( $fdk_settings['delete_data'] ) ) {
		// Documents + leads.
		$fdk_posts = get_posts(
			array(
				'post_type'      => array( 'filedeck_document', 'filedeck_lead' ),
				// EVERY status including 'trash'/'auto-draft' — 'any' omits those,
				// leaving trashed documents and leads (and their meta) behind on a
				// "delete all data" uninstall.
				'post_status'    => array_keys( get_post_stati() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $fdk_posts as $fdk_post_id ) {
			wp_delete_post( $fdk_post_id, true );
		}

		// Taxonomy terms. The taxonomies are NOT registered during uninstall, so
		// get_terms() returns a WP_Error and wp_delete_term() won't work — delete
		// the rows directly. (Post meta is removed with the posts above.)
		global $wpdb;
		$fdk_tt = $wpdb->get_results( "SELECT term_taxonomy_id, term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('filedeck_category','filedeck_tag')" ); // phpcs:ignore WordPress.DB
		if ( $fdk_tt ) {
			$fdk_tt_in   = implode( ',', array_map( 'intval', wp_list_pluck( $fdk_tt, 'term_taxonomy_id' ) ) );
			$fdk_term_in = implode( ',', array_map( 'intval', wp_list_pluck( $fdk_tt, 'term_id' ) ) );
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($fdk_tt_in)" ); // phpcs:ignore WordPress.DB
			$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ($fdk_tt_in)" ); // phpcs:ignore WordPress.DB
			$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE term_id IN ($fdk_term_in)" ); // phpcs:ignore WordPress.DB
			$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id IN ($fdk_term_in)" ); // phpcs:ignore WordPress.DB
		}

		// Pro full-text search index + its options (holds extracted doc content).
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_search_index" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_search_db_version' );
		delete_option( 'filedeck_search_fulltext' );
		delete_option( 'filedeck_search_rebuild' );

		// Pro download log.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_download_log" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_log_db_version' );

		// Pro AI-tier vector index (holds embedded chunk text).
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_vectors" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_vectors_db_version' );

		// Pro change-subscriptions (holds subscriber emails).
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_subscriptions" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_subs_db_version' );

		// AI-tier acknowledgment evidence.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_acks" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_acks_db_version' );

		// Pro lifecycle options.
		delete_option( 'filedeck_health_report' );
		delete_option( 'filedeck_rewrite_v' );
		delete_option( 'filedeck_thumb_last_error' );
		delete_transient( 'filedeck_thumb_probe' );

		// One-time migration/backfill flags — otherwise they linger after a
		// "delete all data" uninstall + reinstall and suppress a needed re-run.
		delete_option( 'filedeck_prefix_migrated' );
		delete_option( 'filedeck_data_version' );
		delete_option( 'filedeck_search_blobs_built' );
		delete_option( 'filedeck_thumbs_revoked' );
	}

	delete_option( 'filedeck_settings' );
	delete_option( 'filedeck_secrets' );
	delete_option( 'filedeck_library_page_id' );
	delete_option( 'filedeck_onboarding_done' );
	delete_option( 'filedeck_onboarding_outcome' );
	delete_option( 'filedeck_onboarding_started' );
	delete_option( 'filedeck_sample_loaded' );

	// Cloud provider credentials: the S3 secret access key, and each OAuth
	// provider's client secret and refresh token. Encrypted at rest, but keyed
	// off this site's own salts — so leaving them behind on an uninstalled site
	// leaves standing access to the customer's cloud storage, which is the
	// opposite of what uninstalling is for. (This runs unconditionally, not
	// under delete_data: a credential is not "your content", and there is
	// nothing left to authenticate for once the plugin is gone.)
	//
	// Enumerated by name prefix rather than hard-coded: the provider classes
	// live in the stripped Pro tree, so a fixed list here would go stale the
	// next time a provider is added — the exact way the uninstall CPT list and
	// the telemetry whitelist both drifted. delete_option() per name rather
	// than one DELETE ... LIKE, so a persistent object cache is invalidated.
	global $wpdb; // Declared again: the one above is scoped inside the delete_data branch.
	$fdk_cloud_opts = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name = 'filedeck_cloud' OR option_name LIKE 'filedeck\\_cloud\\_%'" ); // phpcs:ignore WordPress.DB
	foreach ( (array) $fdk_cloud_opts as $fdk_cloud_opt ) {
		delete_option( $fdk_cloud_opt );
	}
}
if ( function_exists( 'filedeck_fs' ) ) {
	filedeck_fs()->add_action( 'after_uninstall', 'filedeck_uninstall_cleanup' );
}

/**
 * Deactivation feedback: let "I couldn't understand how to make it work"
 * actually tell us something.
 *
 * The stock SDK ships that reason with no input field, and its built-in
 * contact-support nudge only renders for plans with technical support — so
 * the one churn reason we can act on directly (fix the docs, fix the
 * first-run UX) arrives with zero detail. Attach an optional free-text
 * prompt, plus a pointer at the quick-start guide and the support page for
 * anyone still open to being helped. The placeholder is esc_attr()'d and the
 * message wp_kses()'d because the SDK template outputs both unescaped (the
 * placeholder lands in a double-quoted data attribute).
 *
 * @param array $reasons Uninstall reasons, keyed by the SDK's user-type bucket.
 * @return array Same structure, with the couldnt-make-it-work reason amended.
 */
function filedeck_uninstall_reason_prompts( $reasons ) {
	$help = wp_kses(
		sprintf(
			/* translators: 1: quick-start guide URL, 2: support page URL. */
			__( 'Sorry it was unclear! The <a href="%1$s" target="_blank" rel="noopener">quick-start guide</a> covers your first library in about five minutes — or <a href="%2$s" target="_blank" rel="noopener">tell us what happened</a> and we\'ll help.', 'filedeck' ),
			esc_url( 'https://www.getfiledeck.com/docs/quick-start/' ),
			esc_url( 'https://www.getfiledeck.com/support/' )
		),
		array(
			'a' => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		)
	);
	foreach ( $reasons as $bucket => $list ) {
		foreach ( $list as $i => $reason ) {
			if ( isset( $reason['id'] ) && Freemius::REASON_COULDNT_MAKE_IT_WORK === (int) $reason['id'] ) {
				$reasons[ $bucket ][ $i ]['input_type']        = 'textarea';
				$reasons[ $bucket ][ $i ]['input_placeholder'] = esc_attr( __( 'What were you trying to set up? (optional — it shows us exactly what to make clearer)', 'filedeck' ) );
				$reasons[ $bucket ][ $i ]['internal_message']  = $help;
			}
		}
	}
	return $reasons;
}
if ( function_exists( 'filedeck_fs' ) ) {
	filedeck_fs()->add_filter( 'uninstall_reasons', 'filedeck_uninstall_reason_prompts' );
}

// Free core — always present.
require_once FILEDECK_DIR . 'includes/class-filedeck-upgrade.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-license.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-post-type.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-admin.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-admin-hubs.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-settings.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-access.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-query.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-render.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-shortcode.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-block.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-rest.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-assets.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-single.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-upload.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-widgets.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-cli.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-builders.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-review-prompt.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-onboarding.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-sample-content.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-qr.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-telemetry.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-elementor.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-embed.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-classic.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-promos.php';

// Premium build only: the separate pro tree attaches to the free core's hooks
// from its own bootstrap. The free wordpress.org build ships without this
// directory and the core below is complete and fully functional on its own.
if ( file_exists( FILEDECK_DIR . 'includes/pro/bootstrap.php' ) ) {
	require_once FILEDECK_DIR . 'includes/pro/bootstrap.php';
}

/**
 * Boot the plugin.
 */
function filedeck_init() {
	FileDeck_Upgrade::init();
	FileDeck_Post_Type::init();
	FileDeck_Settings::init();
	FileDeck_Access::init();
	FileDeck_Query::init();
	FileDeck_Shortcode::init();
	FileDeck_Block::init();
	FileDeck_REST::init();
	FileDeck_Assets::init();
	FileDeck_Single::init();
	FileDeck_Upload::init();
	FileDeck_Widgets::init();
	FileDeck_CLI::init();
	FileDeck_Builders::init();
	if ( is_admin() ) {
		FileDeck_Review_Prompt::init();
	}
	FileDeck_QR::init();
	FileDeck_Telemetry::init();
	FileDeck_Elementor::init();
	FileDeck_Embed::init();

	/**
	 * Modules from the separate premium build attach here (no-op when the
	 * plugin ships without them — the free build is complete on its own).
	 */
	do_action( 'filedeck_init_modules' );

	if ( is_admin() ) {
		FileDeck_Admin::init();
		// Free-build-only: tells a free user what the paid tiers add, at the
		// moment it is relevant. Returns immediately in the premium build.
		FileDeck_Promos::init();
		FileDeck_Admin_Hubs::init();
		FileDeck_Onboarding::init();
		FileDeck_Sample_Content::init();
		FileDeck_Classic::init();

		/** Admin surfaces of the separate premium build attach here. */
		do_action( 'filedeck_init_admin_modules' );
	}
}
add_action( 'plugins_loaded', 'filedeck_init' );

/**
 * Activation: register CPT, flush rewrites, create the library page, seed defaults.
 */
function filedeck_activate() {
	FileDeck_Post_Type::register();
	flush_rewrite_rules();

	// Stamp the install date. The review prompt waits a week from here, so a
	// site is never asked on the day it installs.
	FileDeck_Review_Prompt::record_install();

	// Create the Document Library page once.
	if ( ! get_option( 'filedeck_library_page_id' ) ) {
		$page_id = wp_insert_post(
			array(
				'post_title'   => __( 'Document Library', 'filedeck' ),
				'post_content' => '<!-- wp:shortcode -->[filedeck]<!-- /wp:shortcode -->',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'filedeck_library_page_id', (int) $page_id );
		}
	}

	// Seed default settings.
	if ( ! get_option( 'filedeck_settings' ) ) {
		update_option( 'filedeck_settings', FileDeck_Settings::defaults() );
	}

	// Pro: create the search index table.
	if ( FileDeck_License::is_pro() && class_exists( 'FileDeck_Search' ) ) {
		FileDeck_Search::create_table();
	}

	// Pro: create the deny-all protected-file directory.
	if ( FileDeck_License::is_pro() && class_exists( 'FileDeck_Files' ) ) {
		FileDeck_Files::ensure_dir();
	}

	// Pro: create the download-log table.
	if ( FileDeck_License::is_pro() && class_exists( 'FileDeck_Log' ) ) {
		FileDeck_Log::create_table();
	}

	// Pro (AI tier): create the vector table.
	if ( FileDeck_License::is_pro() && class_exists( 'FileDeck_Vectors' ) ) {
		FileDeck_Vectors::create_table();
	}

	// Pro: create the subscriptions table.
	if ( FileDeck_License::is_pro() && class_exists( 'FileDeck_Subscribe' ) ) {
		FileDeck_Subscribe::create_table();
	}

	// Open the first-run onboarding wizard on the next admin load.
	if ( class_exists( 'FileDeck_Onboarding' ) ) {
		FileDeck_Onboarding::flag_activation();
	}
}
register_activation_hook( __FILE__, 'filedeck_activate' );

/**
 * Deactivation: clear scheduled crons and flush rewrites.
 */
function filedeck_deactivate() {
	if ( class_exists( 'FileDeck_Reviews' ) ) {
		FileDeck_Reviews::clear_cron();
	}
	if ( class_exists( 'FileDeck_Health' ) ) {
		FileDeck_Health::clear_cron();
	}
	if ( class_exists( 'FileDeck_Subscribe' ) ) {
		FileDeck_Subscribe::clear_cron();
	}
	if ( class_exists( 'FileDeck_Telemetry' ) ) {
		FileDeck_Telemetry::clear_cron();
	}
	if ( class_exists( 'FileDeck_Cloud' ) ) {
		FileDeck_Cloud::clear_cron();
	}
	wp_clear_scheduled_hook( FileDeck_Post_Type::SEARCH_BLOB_CRON );
	if ( class_exists( 'FileDeck_Acks' ) ) {
		FileDeck_Acks::clear_cron();
	}
	if ( class_exists( 'FileDeck_Search' ) ) {
		wp_clear_scheduled_hook( FileDeck_Search::REBUILD_HOOK );
	}
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'filedeck_deactivate' );
