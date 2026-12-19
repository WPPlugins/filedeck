<?php
/**
 * Plugin Name:       FileDeck – Document Library, Download Manager & Client Portal
 * Plugin URI:        https://www.getfiledeck.com
 * Description:       List documents and downloads in a searchable, sortable, filterable table, grid, or folder layout. Instant search, previews, access control, download tracking, block + shortcode.
 * Version:           2.118.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            FileDeck
 * Author URI:        https://www.getfiledeck.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       filedeck
 * Domain Path:       /languages
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Two copies of FileDeck installed at once — stand down instead of fataling.
 *
 * The free build and the Pro build declare the same classes and functions. If
 * both are active (the usual cause: uploading the Pro zip as its own folder
 * while the wordpress.org copy is still active, rather than replacing it), PHP
 * hits a redeclare and dies, and WordPress reports the famously unhelpful
 * "Plugin could not be activated because it triggered a fatal error."
 *
 * That is not hypothetical: a customer bought Pro and hit exactly this message
 * four minutes later, and had no way to know what it meant.
 *
 * This runs BEFORE any constant, class or function of ours is declared —
 * which it has to, because the fatal happens at LOAD, not at activation, so an
 * activation hook would never get the chance to run. The second copy simply
 * returns, leaving the first one working, and says so in wp-admin with the
 * folder names, so the fix is obvious.
 *
 * Deliberately does NOT self-deactivate: silently switching a plugin off is its
 * own kind of confusing, and the notice is clearer.
 *
 * The sentinel is FILEDECK_FILE on purpose, and nothing above this point may
 * name the version constant — not even in a comment. Nine release tools read
 * the version out of this file with a first-match grep, so any earlier mention
 * of that constant's name makes all nine read the wrong line and the build
 * fails. (Both halves of that were learned the hard way, in order.)
 */
if ( defined( 'FILEDECK_FILE' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p><strong>'
				. esc_html__( 'Two copies of FileDeck are installed.', 'filedeck' ) . '</strong> '
				. esc_html(
					sprintf(
						/* translators: 1: the folder that is running, 2: the folder that is dormant */
						__( 'Only one can run, so “%1$s” is active and “%2$s” is doing nothing. Deactivate and delete the one you do not want — if you have just bought Pro, keep the Pro copy and remove the free one.', 'filedeck' ),
						defined( 'FILEDECK_FILE' ) ? basename( dirname( FILEDECK_FILE ) ) : 'filedeck',
						basename( __DIR__ )
					)
				)
				. '</p></div>';
		}
	);
	return;
}

define( 'FILEDECK_VERSION', '2.118.0' );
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
						'slug'           => 'edit.php?post_type=filedeck_document',
						'contact'        => false,
						'support'        => false,
						// Show the opt-in in place of FileDeck's menu ONLY on the
						// opt-in URL itself. Without this, a site that has neither
						// allowed nor skipped the opt-in is in the SDK's activation
						// mode everywhere: it empties the Documents menu to show the
						// opt-in, and every ?page=filedeck-* screen (Upload,
						// Settings) answers "Sorry, you are not allowed to access
						// this page" — the plugin looks broken until the admin
						// finds the question. The opt-in screen, its redirect after
						// activation and its reminder notice are unchanged.
						'override_exact' => true,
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
	// The SDK tags the paid build "Premium version" on its Account screen, and
	// a customer read that as "not Pro" — the tier is called Pro everywhere
	// else. Plain strings: this runs before translations load.
	if ( function_exists( 'fs_override_i18n' ) ) {
		fs_override_i18n(
			array(
				'premium-version'           => 'Pro version',
				'premium-activated-message' => 'FileDeck Pro was activated.',
			),
			'filedeck'
		);
	}
	// Signal that the SDK was initiated.
	do_action( 'filedeck_fs_loaded' );
}

/**
 * A link from inside the plugin to getfiledeck.com, tagged so the site's
 * analytics can tell these visits apart.
 *
 * Until Oct 2026 none of the plugin's links carried a tag, and the visitors
 * who matter most — site owners already running FileDeck, deciding whether to
 * upgrade — were smeared across "Direct" (40% of sessions) and referrals from
 * their own domains. The medium is `referral` on purpose: Google Analytics'
 * default channel grouping files it under Referral, where it is split out by
 * source without any configuration on the analytics side. Email uses the
 * Loops templates' own tags (ops/email/templates), not this.
 *
 * Nothing about the site or the user is sent: the tag names only the screen
 * the link sits on.
 *
 * @param string $path     Path on the site, without the leading slash
 *                         ('docs/quick-start/', 'pricing/'). A fragment stays
 *                         after the query.
 * @param string $campaign The screen or notice the link is on, e.g.
 *                         'plugins-row', 'uninstall', 'help-panel'.
 * @return string Absolute https URL.
 */
if ( ! function_exists( 'filedeck_site_url' ) ) :
function filedeck_site_url( $path = '', $campaign = 'plugin' ) {
	$path     = ltrim( (string) $path, '/' );
	$fragment = '';
	$hash     = strpos( $path, '#' );
	if ( false !== $hash ) {
		$fragment = substr( $path, $hash );
		$path     = substr( $path, 0, $hash );
	}
	$url = add_query_arg(
		array(
			'utm_source'   => 'filedeck-plugin',
			'utm_medium'   => 'referral',
			'utm_campaign' => sanitize_key( $campaign ),
		),
		'https://www.getfiledeck.com/' . $path
	);
	return $url . $fragment;
}
endif;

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
if ( ! function_exists( 'filedeck_uninstall_cleanup' ) ) :
function filedeck_uninstall_cleanup() {
	$fdk_settings = get_option( 'filedeck_settings' );

	// Leave a recovery note in the vault, and leave the FILES exactly where they
	// are.
	//
	// The problem this addresses is real: vaulting rewrites _wp_attached_file to
	// point inside wp-content/uploads/filedeck-protected/, whose deny-all
	// .htaccess outlives the plugin — so after an uninstall those attachments
	// 403 site-wide, with no FileDeck left to explain why.
	//
	// The obvious fix — move every vaulted file back to its original public path
	// on uninstall — is WRONG, and was written and rejected here before shipping.
	// A file is in the vault precisely because it must not be fetchable directly,
	// and once the plugin is gone that deny rule is the ONLY thing left enforcing
	// it: FileDeck_Access, the download route and the media guards all go with
	// it. Restoring the files would therefore have taken a law firm's 400 client
	// documents from "403 for everyone" to "world-readable at the original,
	// guessable upload URL, and enumerable through /wp/v2/media" — silently, as a
	// side effect of removing a plugin, with the changelog assuring them their
	// media would keep working.
	//
	// Uninstalling must never be the act that publishes confidential files. So
	// the bytes stay protected and the customer gets an explanation and a path
	// back instead. Reinstalling FileDeck restores normal access; the mapping
	// each file needs is still on the attachment (_filedeck_orig_file), which
	// survives because attachments are not deleted here.
	filedeck_uninstall_leave_recovery_note( is_array( $fdk_settings ) && ! empty( $fdk_settings['delete_data'] ) );

	if ( is_array( $fdk_settings ) && ! empty( $fdk_settings['delete_data'] ) ) {
		// The stored PDF previews are copies of documents, and no attachment
		// points at them, so nothing else would ever remove them. (A file in
		// this folder has no original to fall back on, unlike the vault's other
		// files, and the note above doesn't apply: losing one loses a preview.)
		$fdk_uploads      = wp_upload_dir();
		$fdk_preview_dirs = array( trailingslashit( $fdk_uploads['basedir'] ) . 'filedeck-protected/previews/' );
		// And wherever else the vault kept them (outside the web root).
		if ( class_exists( 'FileDeck_Files' ) && method_exists( 'FileDeck_Files', 'preview_dirs' ) ) {
			$fdk_preview_dirs = array_merge( $fdk_preview_dirs, FileDeck_Files::preview_dirs() );
		}
		foreach ( array_unique( $fdk_preview_dirs ) as $fdk_preview_dir ) {
			foreach ( (array) glob( $fdk_preview_dir . '*' ) as $fdk_preview ) {
				wp_delete_file( $fdk_preview );
			}
		}

		// Every FileDeck post type, enumerated rather than listed. A hard-coded
		// pair silently stranded filedeck_transmittal rows — recipient names and
		// email addresses — and filedeck_collection rows in wp_posts, invisible
		// because the CPTs are show_ui => false and are no longer registered, on
		// the exact uninstall a customer enables to satisfy an erasure duty.
		// Enumerating means the next CPT cannot be forgotten, the same reasoning
		// the cloud-credential sweep below already applies.
		global $wpdb;
		$fdk_types = $wpdb->get_col( "SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE post_type LIKE 'filedeck\\_%'" ); // phpcs:ignore WordPress.DB
		if ( ! $fdk_types ) {
			$fdk_types = array( 'filedeck_document', 'filedeck_lead' );
		}
		$fdk_posts = get_posts(
			array(
				'post_type'      => $fdk_types,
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
		// the rows directly. (Post meta is removed with the posts above. $wpdb is
		// already in scope from the post-type enumeration above.)
		$fdk_tt = $wpdb->get_results( "SELECT term_taxonomy_id, term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('filedeck_category','filedeck_tag','filedeck_meeting')" ); // phpcs:ignore WordPress.DB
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
		delete_option( 'filedeck_vectors_index_version' );

		// Pro change-subscriptions (holds subscriber emails).
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_subscriptions" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_subs_db_version' );

		// AI-tier acknowledgment evidence.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filedeck_acks" ); // phpcs:ignore WordPress.DB
		delete_option( 'filedeck_acks_db_version' );

		// Pro lifecycle options.
		delete_option( 'filedeck_health_report' );
		delete_option( 'filedeck_health_links' );
		delete_option( 'filedeck_vault_probe' );
		delete_option( 'filedeck_rewrite_v' );
		delete_option( 'filedeck_thumb_last_error' );
		delete_option( 'filedeck_chat_last_error' );
		delete_transient( 'filedeck_thumb_probe' );

		// One-time migration/backfill flags — otherwise they linger after a
		// "delete all data" uninstall + reinstall and suppress a needed re-run.
		delete_option( 'filedeck_prefix_migrated' );
		delete_option( 'filedeck_data_version' );
		delete_option( 'filedeck_search_blobs_built' );
		delete_option( 'filedeck_thumbs_revoked' );
		delete_option( 'filedeck_rules_backfilled' );

		// Client portal + seen markers: per-person state FileDeck kept in user
		// meta (company, phone, invitations, visits, email preference), and
		// the list of each person's uploads in progress. The portal's per-site
		// values are blog-prefixed user options, hence the LIKE on the middle
		// of the key. The ACCOUNTS stay: they are people on the site, not
		// plugin data.
		//
		// On a network, user meta is shared by every site, so only THIS site's
		// blog-prefixed keys are its own: the bare LIKE deleted every site's
		// portal state and the network-wide domain-access pins with them.
		// What is stored network-wide stays (the upload list included),
		// because another site may still be using it.
		if ( is_multisite() ) {
			$fdk_user_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $wpdb->get_blog_prefix() . 'filedeck_portal_' ) . '%' ) ); // phpcs:ignore WordPress.DB
		} else {
			$fdk_user_keys = $wpdb->get_col( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE '%filedeck\_portal\_%' OR meta_key IN ( '_filedeck_last_seen', 'filedeck_domain_email', '_filedeck_chunk_sessions' )" ); // phpcs:ignore WordPress.DB
		}
		foreach ( (array) $fdk_user_keys as $fdk_user_key ) {
			delete_metadata( 'user', 0, $fdk_user_key, '', true );
		}
	}

	// The starter page activation created. The option that points at it is
	// deleted just below, so an untouched one would be orphaned for good: still
	// published, still in the sitemap, showing a bare [filedeck] with nothing
	// left to render it — and a reinstall adds a second "Document Library"
	// beside it. So it is taken down (trash, or draft where the trash is off)
	// while it still reads exactly as activation wrote it and the site has not
	// built on it: see FileDeck_Starter_Page::take_down_on_uninstall(). An
	// edited page is the owner's and stays. Not under delete_data: an unedited
	// placeholder is not the customer's content.
	if ( class_exists( 'FileDeck_Starter_Page' ) ) {
		FileDeck_Starter_Page::take_down_on_uninstall( FileDeck_Starter_Page::page_id() );
	}

	// The client portal page, by the same rule: taken down only while its
	// content is exactly what FileDeck wrote (the hash in its marker meta). A
	// page the owner has built on stays. Read without the Pro class, which a
	// free build does not have.
	$fdk_portal = get_option( 'filedeck_portal' );
	$fdk_portal_page = is_array( $fdk_portal ) && ! empty( $fdk_portal['page_id'] ) ? (int) $fdk_portal['page_id'] : 0;
	if ( $fdk_portal_page && 'page' === get_post_type( $fdk_portal_page ) ) {
		$fdk_portal_hash = (string) get_post_meta( $fdk_portal_page, '_filedeck_portal_page', true );
		if ( '' !== $fdk_portal_hash && hash_equals( $fdk_portal_hash, md5( (string) get_post_field( 'post_content', $fdk_portal_page ) ) ) ) {
			if ( EMPTY_TRASH_DAYS ) {
				wp_trash_post( $fdk_portal_page );
			} else {
				wp_update_post(
					array(
						'ID'          => $fdk_portal_page,
						'post_status' => 'draft',
					)
				);
			}
		}
	}
	delete_option( 'filedeck_portal' );

	delete_option( 'filedeck_settings' );
	delete_option( 'filedeck_secrets' );
	delete_option( 'filedeck_library_page_id' );
	delete_option( 'filedeck_library_page_title' );
	delete_option( 'filedeck_starter_page_retired' );
	delete_option( 'filedeck_starter_page_check' );
	delete_option( 'filedeck_starter_page_pending' );
	delete_option( 'filedeck_onboarding_done' );
	delete_option( 'filedeck_onboarding_outcome' );
	delete_option( 'filedeck_onboarding_started' );
	delete_option( 'filedeck_sample_loaded' );
	delete_option( 'filedeck_telemetry_site' );
	delete_option( 'filedeck_milestones' );
	delete_option( 'filedeck_page_live' );
	delete_option( 'filedeck_nudges' );
	delete_option( 'filedeck_telemetry_pro_armed' );
	delete_option( 'filedeck_builder_stage' );
	delete_option( 'filedeck_legacy_sources' );
	delete_transient( 'filedeck_builder_columns' );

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

	// Single sign-on: the provider's client secret (a credential, so gone
	// whatever delete_data says), its cached metadata, and each account's link
	// to its provider identity, which would otherwise sign a person in to the
	// same account again after a reinstall without asking.
	delete_option( 'filedeck_sso' );
	delete_option( 'filedeck_sso_rewrite' );
	delete_transient( 'filedeck_sso_disc' );
	delete_transient( 'filedeck_sso_jwks' );
	delete_metadata( 'user', 0, 'filedeck_sso_sub', '', true );

	// The Pro Help panel's per-user conversation references: each one reads
	// that user's help conversation, so, like a credential, it goes whatever
	// delete_data says. So does what the panel's SDK keeps for this site: its
	// registration with the support service (an id and the secret it signs
	// with) and its Freemius back-off flag. Named here, not through
	// Support_Agent_SDK::uninstall(), because the SDK is Pro code and a site
	// that moved to the free build still has them. The first meta key is the
	// panel before the SDK (2.113.0), which kept it for getfiledeck.com.
	delete_metadata( 'user', 0, 'filedeck_help_conversation', '', true );
	delete_metadata( 'user', 0, 'support_agent_sdk_filedeck_conversation', '', true );
	delete_option( 'support_agent_sdk_filedeck_site' );
	delete_transient( 'support_agent_sdk_filedeck_fs_off' );

	// Scheduled events. Deactivation clears the hooks it knows about, but an
	// uninstall cleared none at all — so every FileDeck event stayed in the
	// `cron` option forever, firing into nothing on every page load of a site
	// that no longer has the plugin. Enumerated from the schedule rather than
	// listed, for the same reason as the CPTs above.
	$fdk_cron = _get_cron_array();
	if ( is_array( $fdk_cron ) ) {
		$fdk_hooks = array();
		foreach ( $fdk_cron as $fdk_events ) {
			foreach ( array_keys( (array) $fdk_events ) as $fdk_hook ) {
				if ( 0 === strpos( (string) $fdk_hook, 'filedeck_' ) ) {
					$fdk_hooks[ $fdk_hook ] = true;
				}
			}
		}
		foreach ( array_keys( $fdk_hooks ) as $fdk_hook ) {
			// wp_unschedule_hook(), NOT wp_clear_scheduled_hook(): the latter
			// only removes events whose ARGUMENTS match the ones passed, and
			// with none passed it clears only the no-argument events. Most of
			// what accumulates here is per-document — thumbnail generation,
			// a11y scans, vector queueing — all scheduled WITH an argument, so
			// the obvious call would have left behind exactly the events that
			// dominate the cron option.
			wp_unschedule_hook( $fdk_hook );
		}
	}
}
endif;
/**
 * Leave an explanation (and a way back) beside the files the vault still holds.
 *
 * Called on uninstall INSTEAD of moving anything. See the note at the call site
 * for why restoring the files would be the wrong trade: a vaulted file is one
 * that must not be directly fetchable, and after an uninstall the vault's own
 * deny rule is the last thing enforcing that.
 *
 * So the files stay where they are and the customer gets a plain-text note in
 * the directory saying what these files are, why they 403, and exactly how to
 * get them back. Written only when there is actually something in the vault, so
 * a site that never used protected documents gets nothing.
 *
 * Idempotent: a retried uninstall overwrites the same file.
 *
 * @param bool $fdk_deleted Whether the customer chose "Delete all data on uninstall",
 *                         which changes what reinstalling can actually restore.
 */
if ( ! function_exists( 'filedeck_uninstall_leave_recovery_note' ) ) :
function filedeck_uninstall_leave_recovery_note( $fdk_deleted = false, $fdk_event = 'uninstalled' ) {
	global $wpdb;

	$fdk_vaulted = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
		"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_filedeck_orig_file'"
	);
	if ( ! $fdk_vaulted ) {
		return;
	}

	$fdk_up  = wp_upload_dir();
	$fdk_dir = trailingslashit( $fdk_up['basedir'] ) . 'filedeck-protected';
	// wp_is_writable(), not is_writable(): Plugin Check flags the bare PHP call
	// as a wordpress.org ERROR, and it blocked the listing gate for seven pushes.
	if ( ! is_dir( $fdk_dir ) || ! wp_is_writable( $fdk_dir ) ) {
		return;
	}

	$fdk_note = "FileDeck protected documents\n"
		. "============================\n\n"
		. "This folder holds {$fdk_vaulted} file(s) that belonged to access-restricted\n"
		. "documents. FileDeck has been {$fdk_event}, but these files were LEFT HERE ON\n"
		. "PURPOSE. None of them has been deleted.\n\n"
		. "Why they are still here\n"
		. "-----------------------\n"
		. "These files were restricted, so they were kept out of the publicly reachable\n"
		. "part of your uploads folder. The .htaccess rule in this folder is what stops\n"
		. "anyone downloading them directly. Moving them back automatically would have\n"
		. "made every one of them publicly downloadable the moment the plugin was\n"
		. "removed, so we did not do that.\n\n"
		. "What you will notice\n"
		. "--------------------\n"
		. "In the Media Library these attachments show a broken thumbnail, and any link\n"
		. "to them returns 403. That is this folder's deny rule doing its job.\n\n"
		. "How to get them back\n"
		. "--------------------\n"
		. ( 'deactivated' === $fdk_event
			? "1. Reactivate FileDeck Pro. Access returns to normal on its own — there is\n"
			: "1. Reinstall FileDeck Pro. Access returns to normal on its own — there is\n" )
		. "   nothing to re-import and no files to move. (The free version from\n"
		. "   WordPress.org does not include protected files and cannot serve these.)\n"
		. "   With WP-CLI active, `wp filedeck release` publishes them all instead.\n";

	if ( $fdk_deleted ) {
		$fdk_note .= "   NOTE: you chose \"Delete all data on uninstall\", so the FileDeck\n"
			. "   documents and access rules that referenced these files were removed.\n"
			. "   Reinstalling brings the plugin back, not those documents — the files\n"
			. "   here would need to be re-attached by hand.\n";
	}

	$fdk_note .= "\n"
		. "2. Or, to stop using FileDeck and publish these files yourself. Please be\n"
		. "   deliberate: this makes them publicly downloadable by anyone.\n"
		. "   For each file, in the WordPress database:\n"
		. "     a. Read the attachment's '_filedeck_orig_file' custom field. That is\n"
		. "        the path it came from, relative to wp-content/uploads.\n"
		. "     b. Move the file there. Its name in this folder carries a 16-character\n"
		. "        prefix and a hyphen, or is 32 random characters (then its original\n"
		. "        name is in the '_filedeck_vault_name' custom field, and its\n"
		. "        thumbnails' in '_filedeck_vault_names'); the path from step (a)\n"
		. "        already has the correct final name. If the site set\n"
		. "        FILEDECK_VAULT_DIR, '_wp_attached_file' holds the file's full path\n"
		. "        outside the web root instead.\n"
		. "     c. Move every OTHER file in this folder that starts with the same\n"
		. "        16-character prefix to the same destination folder, stripping that\n"
		. "        prefix from each name. These are the generated thumbnails and\n"
		. "        previews; skipping this step leaves the image sizes broken.\n"
		. "     d. Set the attachment's '_wp_attached_file' field to the path from\n"
		. "        step (a).\n"
		. "     e. In the attachment's '_wp_attachment_metadata' field, set 'file' to\n"
		. "        that same path, and strip the 16-character prefix from every name\n"
		. "        under 'sizes' and from 'original_image'.\n"
		. "   Reinstalling FileDeck Pro does all of this for you; doing it by hand is\n"
		. "   only worth it if you have decided not to.\n\n"
		. "3. Or simply delete this folder, if you no longer want the files at all.\n\n"
		. "Written on {$fdk_event}, " . gmdate( 'Y-m-d' ) . ".\n";

	// Not WP_Filesystem: this runs in the uninstall context, where the filesystem
	// API may not be initialised and prompting for credentials is impossible.
	@file_put_contents( $fdk_dir . '/README-FILEDECK.txt', $fdk_note ); // phpcs:ignore WordPress.PHP.NoSilentErrors, WordPress.WP.AlternativeFunctions
}
endif;
if ( function_exists( 'filedeck_fs' ) ) {
	filedeck_fs()->add_action( 'after_uninstall', 'filedeck_uninstall_cleanup' );
}

/**
 * Deactivation feedback: make the churn reasons we can act on actually say
 * something.
 *
 * The stock SDK ships most reasons with no input field, so the strongest
 * signals arrive as a bare count. Measured against real uninstalls on
 * 23 Aug 2026, the top reason was "Expected something else" at 3 of 10 — every
 * one of them with an EMPTY reason_info, which tells us people expected
 * something we are not, and nothing about what. That is unactionable, and no
 * amount of follow-up email recovers information the form never asked for.
 *
 * So each reason below gets a prompt aimed at the specific decision it could
 * inform: what they expected (a listing/positioning fix), which plugin they
 * moved to (a competitive one), what was missing (a roadmap one), what was
 * unclear (a docs one).
 *
 * Three reasons ("not what I was looking for", "didn't work as expected",
 * "need a specific feature") already come with the SDK's own text box. Until
 * Oct 2026 the input guard below skipped them, so the prompts written for
 * them never showed, the first one included. They now keep the SDK's box and
 * take our wording and message (`with_sdk_input`). Even the SDK's box got
 * nothing: 9 of 9 "not what I was looking for" uninstalls by 20 Oct 2026 left
 * it empty, every one on install day. So that reason now leads with a
 * pick-list (filedeck_uninstall_looking_for_html()).
 *
 * Escaping: the SDK template outputs the placeholder into a double-quoted data
 * attribute and the message as raw HTML, both unescaped — hence esc_attr() and
 * wp_kses() here rather than at the point of use.
 *
 * @param array $reasons Uninstall reasons, keyed by the SDK's user-type bucket.
 * @return array Same structure, with the actionable reasons amended.
 */
if ( ! function_exists( 'filedeck_uninstall_reason_prompts' ) ) :
function filedeck_uninstall_reason_prompts( $reasons ) {
	$link_kses = array(
		'a' => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
	);
	$help = wp_kses(
		sprintf(
			/* translators: 1: quick-start guide URL, 2: support page URL. */
			__( 'Sorry it was unclear! The <a href="%1$s" target="_blank" rel="noopener">quick-start guide</a> covers your first library in about five minutes — or <a href="%2$s" target="_blank" rel="noopener">tell us what happened</a> and we\'ll help.', 'filedeck' ),
			esc_url( filedeck_site_url( 'docs/quick-start/', 'uninstall' ) ),
			esc_url( filedeck_site_url( 'support/', 'uninstall' ) )
		),
		$link_kses
	);
	$broken = wp_kses(
		sprintf(
			/* translators: %s: support page URL. */
			__( 'Sorry about that. <a href="%s" target="_blank" rel="noopener">Tell us what happened</a> and we\'ll look into it.', 'filedeck' ),
			esc_url( filedeck_site_url( 'support/', 'uninstall' ) )
		),
		$link_kses
	);

	$prompts = array(
		// The most common reason, and the one that arrived with no detail at all,
		// text box or not: one click on what they were after, then the box.
		Freemius::REASON_NOT_WHAT_I_WAS_LOOKING_FOR    => array(
			'placeholder'    => __( 'Anything else? (optional)', 'filedeck' ),
			'message'        => filedeck_uninstall_looking_for_html(),
			'with_sdk_input' => true,
		),
		Freemius::REASON_COULDNT_MAKE_IT_WORK          => array(
			'placeholder' => __( 'What were you trying to set up? (optional — it shows us exactly what to make clearer)', 'filedeck' ),
			'message'     => $help,
		),
		Freemius::REASON_GREAT_BUT_NEED_SPECIFIC_FEATURE => array(
			'placeholder'    => __( 'Which feature? (optional — requests from real users are what we build next)', 'filedeck' ),
			'message'        => '',
			'with_sdk_input' => true,
		),
		Freemius::REASON_DIDNT_WORK_AS_EXPECTED        => array(
			'placeholder'    => __( 'What did it do instead? (optional)', 'filedeck' ),
			'message'        => $help,
			'with_sdk_input' => true,
		),
		// "It didn't work", in each form the SDK offers: "The plugin didn't work"
		// (the only failure answer an admin who never answered the opt-in is
		// given), "The plugin broke my site" and "The plugin suddenly stopped
		// working" (an established install). All three arrived as bare counts.
		Freemius::REASON_DIDNT_WORK                    => array(
			'placeholder' => __( 'What didn\'t work? (optional — what you tried and what happened is exactly what we need to fix it)', 'filedeck' ),
			'message'     => $broken,
		),
		Freemius::REASON_BROKE_MY_SITE                 => array(
			'placeholder' => __( 'What broke? (optional — the page, and any error message you saw)', 'filedeck' ),
			'message'     => $broken,
		),
		Freemius::REASON_SUDDENLY_STOPPED_WORKING      => array(
			'placeholder' => __( 'What stopped working? (optional)', 'filedeck' ),
			'message'     => $broken,
		),
	);

	foreach ( $reasons as $bucket => $list ) {
		foreach ( $list as $i => $reason ) {
			$id = isset( $reason['id'] ) ? (int) $reason['id'] : 0;
			if ( ! isset( $prompts[ $id ] ) ) {
				continue;
			}
			// Never overwrite a field the SDK already provides — "found a better
			// plugin" ships with its own input, and replacing it would lose the
			// competitor name, which is the only reason that reason is useful.
			// A prompt written for the SDK's box keeps that box (its type, so
			// what it collects is unchanged) and only rewords it.
			if ( ! empty( $reason['input_type'] ) ) {
				if ( empty( $prompts[ $id ]['with_sdk_input'] ) ) {
					continue;
				}
			} else {
				$reasons[ $bucket ][ $i ]['input_type'] = 'textarea';
			}
			$reasons[ $bucket ][ $i ]['input_placeholder'] = esc_attr( $prompts[ $id ]['placeholder'] );
			if ( '' !== $prompts[ $id ]['message'] ) {
				$reasons[ $bucket ][ $i ]['internal_message'] = $prompts[ $id ]['message'];
			}
		}
	}
	return $reasons;
}
endif;
if ( function_exists( 'filedeck_fs' ) ) {
	filedeck_fs()->add_filter( 'uninstall_reasons', 'filedeck_uninstall_reason_prompts' );
}

/**
 * What "It's not what I was looking for" offers to pick from: the things
 * FileDeck is most often mistaken for, keyed by the code that reaches Freemius.
 *
 * A pick arrives at the start of reason_info as "[code]", ahead of anything
 * typed in the box, in English whatever the admin's language, so the uninstall
 * records can be counted without translating them back. The codes are a
 * record: rename one and the old and new counts no longer add up. Where
 * FileDeck does do the thing, the pick says so and links the guide, because
 * someone who looked for it here and did not find it is exactly who should hear
 * that before they go.
 *
 * @return array<string, array{label: string, answer: string}>
 */
if ( ! function_exists( 'filedeck_uninstall_looking_for_options' ) ) :
function filedeck_uninstall_looking_for_options() {
	$guide = function ( $text, $slug ) {
		return sprintf( $text, esc_url( filedeck_site_url( 'docs/' . $slug . '/', 'uninstall' ) ) );
	};
	return array(
		'media-folders'  => array(
			'label'  => __( 'Folders for the Media Library', 'filedeck' ),
			'answer' => '',
		),
		'file-manager'   => array(
			'label'  => __( 'A file manager for the server', 'filedeck' ),
			'answer' => '',
		),
		'client-portal'  => array(
			'label'  => __( 'A private area for each client', 'filedeck' ),
			/* translators: %s: client portal guide URL. */
			'answer' => $guide( __( 'FileDeck Pro does this: each client signs in on your site and sees only their own documents. <a href="%s" target="_blank" rel="noopener">How the client portal works</a>', 'filedeck' ), 'client-portal' ),
		),
		'pdf-embed'      => array(
			'label'  => __( 'Showing a PDF on a page', 'filedeck' ),
			/* translators: %s: inline embed guide URL. */
			'answer' => $guide( __( 'The free plugin does this: any document can sit in a page as an always-visible viewer. <a href="%s" target="_blank" rel="noopener">How to embed a document</a>', 'filedeck' ), 'inline-document-embed' ),
		),
		'cloud-files'    => array(
			'label'  => __( 'Files kept in Google Drive or Dropbox', 'filedeck' ),
			/* translators: %s: external files guide URL. */
			'answer' => $guide( __( 'FileDeck can list those without moving them: link each file in the free plugin, or connect the storage itself with Pro. <a href="%s" target="_blank" rel="noopener">How to link external files</a>', 'filedeck' ), 'external-files' ),
		),
		'sell-downloads' => array(
			'label'  => __( 'Selling files or downloads', 'filedeck' ),
			'answer' => '',
		),
		'knowledge-base' => array(
			'label'  => __( 'A knowledge base or help docs', 'filedeck' ),
			'answer' => '',
		),
		'other'          => array(
			'label'  => __( 'Something else', 'filedeck' ),
			'answer' => '',
		),
	);
}
endif;

/**
 * The pick-list itself, as the reason's internal message (the SDK shows it
 * when the reason is chosen, above its text box). The buttons only work with
 * assets/js/filedeck-uninstall-reasons.js, which also writes the pick into
 * the box as the form is sent. Without it the box still works on its own.
 *
 * @return string HTML, escaped here because the SDK prints it raw.
 */
if ( ! function_exists( 'filedeck_uninstall_looking_for_html' ) ) :
function filedeck_uninstall_looking_for_html() {
	$link_kses = array(
		'a' => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
	);
	$options = filedeck_uninstall_looking_for_options();

	$html  = '<div class="filedeck-reason-picks" data-filedeck-reason-picks>';
	$html .= '<p style="margin:0 0 6px">' . esc_html__( 'What were you looking for? One click is plenty.', 'filedeck' ) . '</p>';
	$html .= '<div style="display:flex;flex-wrap:wrap;gap:6px">';
	foreach ( $options as $code => $option ) {
		$html .= sprintf(
			'<button type="button" class="button button-small" data-filedeck-pick="%1$s" aria-pressed="false">%2$s</button>',
			esc_attr( $code ),
			esc_html( $option['label'] )
		);
	}
	$html .= '</div>';
	foreach ( $options as $code => $option ) {
		if ( '' === $option['answer'] ) {
			continue;
		}
		$html .= sprintf(
			'<p data-filedeck-answer="%1$s" hidden style="margin:8px 0 0">%2$s</p>',
			esc_attr( $code ),
			wp_kses( $option['answer'], $link_kses )
		);
	}
	$html .= '</div>';
	return $html;
}
endif;

/**
 * The pick-list's script, on the one screen the SDK prints its form on.
 *
 * @param string $hook_suffix The current admin page.
 */
if ( ! function_exists( 'filedeck_uninstall_reasons_script' ) ) :
function filedeck_uninstall_reasons_script( $hook_suffix ) {
	if ( 'plugins.php' !== $hook_suffix ) {
		return;
	}
	wp_enqueue_script(
		'filedeck-uninstall-reasons',
		FILEDECK_URL . 'assets/js/filedeck-uninstall-reasons.js',
		array(),
		FILEDECK_VERSION,
		true
	);
}
endif;
add_action( 'admin_enqueue_scripts', 'filedeck_uninstall_reasons_script' );

// Free core — always present.
require_once FILEDECK_DIR . 'includes/class-filedeck-upgrade.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-license.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-post-type.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-admin.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-admin-hubs.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-settings.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-access.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-query.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-search-syntax.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-templates.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-render.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-shortcode.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-library-options.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-library-builder.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-appearance.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-block.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-rest.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-assets.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-single.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-legacy-links.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-upload.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-widgets.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-related.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-abilities.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-cli.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-builders.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-review-prompt.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-onboarding.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-sample-content.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-starter-page.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-update-nudge.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-nudges.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-qr.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-meetings.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-telemetry.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-elementor.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-embed.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-format-request-form.php';
require_once FILEDECK_DIR . 'includes/class-filedeck-format-requests.php';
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
if ( ! function_exists( 'filedeck_init' ) ) :
function filedeck_init() {
	FileDeck_Upgrade::init();
	FileDeck_Post_Type::init();
	FileDeck_Settings::init();
	FileDeck_Access::init();
	FileDeck_Query::init();
	FileDeck_Shortcode::init();
	FileDeck_Block::init();
	FileDeck_Library_Builder::init();
	FileDeck_Appearance::init();
	FileDeck_REST::init();
	FileDeck_Assets::init();
	FileDeck_Single::init();
	FileDeck_Legacy_Links::init();
	FileDeck_Upload::init();
	FileDeck_Widgets::init();
	FileDeck_Related::init();
	FileDeck_Abilities::init();
	FileDeck_CLI::init();
	FileDeck_Builders::init();
	if ( is_admin() ) {
		FileDeck_Review_Prompt::init();
	}
	FileDeck_QR::init();
	FileDeck_Meetings::init();
	FileDeck_Telemetry::init();
	FileDeck_Elementor::init();
	FileDeck_Embed::init();
	// "Request an accessible version" on document pages, and the requests
	// screen. Not admin-only: visitors send the form from the front end.
	FileDeck_Format_Requests::init();
	// Front-end half of the sample library (hidden from visitors, badged for
	// editors) and the starter-page rule: both watch things that happen
	// outside wp-admin — a page saved through the REST editor, a visitor's
	// request — so neither belongs in the is_admin() block below.
	FileDeck_Sample_Content::boot();
	FileDeck_Starter_Page::init();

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
		FileDeck_Update_Nudge::init();
		FileDeck_Nudges::init();
		FileDeck_Classic::init();

		/** Admin surfaces of the separate premium build attach here. */
		do_action( 'filedeck_init_admin_modules' );
	}
}
endif;
add_action( 'plugins_loaded', 'filedeck_init' );

/**
 * Load the bundled translations. wordpress.org language packs land in
 * WP_LANG_DIR and load on their own; these ship inside the plugin so the
 * premium build (never on wordpress.org) and a fresh free install both get
 * the library's front end in the site's language on day one.
 *
 * WordPress resolves ONE directory per text domain: the language pack when
 * one exists for the locale, this plugin's directory only when none does. A
 * pack is built from the free plugin, so on its own it left every Pro and AI
 * string in English. The bundled file is therefore loaded as well, after the
 * pack: where both translate a string the file loaded first wins, so the
 * pack keeps priority and the bundled file supplies the rest.
 *
 * Also runs on change_locale: switch_to_locale() reloads each text domain
 * from its one resolved directory.
 *
 * @param string $locale Locale switched to (change_locale). Default: determine_locale().
 */
if ( ! function_exists( 'filedeck_load_textdomain' ) ) :
function filedeck_load_textdomain( $locale = '' ) {
	load_plugin_textdomain( 'filedeck', false, dirname( plugin_basename( FILEDECK_FILE ) ) . '/languages' );

	$locale  = ( is_string( $locale ) && '' !== $locale ) ? $locale : determine_locale();
	$bundled = FILEDECK_DIR . 'languages/filedeck-' . $locale . '.mo';
	if ( ! is_readable( $bundled ) ) {
		return;
	}
	// A locale switch can come before after_setup_theme, where asking for the
	// domain's translations is the "loaded too early" notice WordPress raises.
	// init always runs later and loads them then.
	if ( ! did_action( 'after_setup_theme' ) ) {
		return;
	}
	// Just-in-time loading first, so the pack — or, without one, this same
	// file — is the domain's first file. Loading a file twice is harmless.
	get_translations_for_domain( 'filedeck' );
	load_textdomain( 'filedeck', $bundled, $locale );
}
endif;
add_action( 'init', 'filedeck_load_textdomain' );
add_action( 'change_locale', 'filedeck_load_textdomain' );

/**
 * Activation: register CPT, flush rewrites, create the library page, seed defaults.
 */
if ( ! function_exists( 'filedeck_activate' ) ) :
function filedeck_activate() {
	FileDeck_Post_Type::register();
	flush_rewrite_rules();

	// Stamp the install date. The review prompt waits a week from here, so a
	// site is never asked on the day it installs.
	FileDeck_Review_Prompt::record_install();

	// First-week usage pings for a fresh install (each still needs the opt-in).
	FileDeck_Telemetry::schedule_early();

	// Create the Document Library page once, titled in the site's language.
	// It is a draft until the library has a document of its own, then goes
	// live by itself (FileDeck_Starter_Page::maybe_go_live()): a new site's
	// menu never lists an empty library page.
	if ( ! get_option( 'filedeck_library_page_id' ) ) {
		$fdk_title  = FileDeck_Starter_Page::default_title();
		$fdk_status = FileDeck_Starter_Page::initial_status();
		$page_id    = wp_insert_post(
			array(
				'post_title'   => $fdk_title,
				'post_content' => FileDeck_Starter_Page::CONTENT,
				'post_status'  => $fdk_status,
				'post_type'    => 'page',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'filedeck_library_page_id', (int) $page_id );
			if ( 'draft' === $fdk_status ) {
				update_option( FileDeck_Starter_Page::PENDING_OPTION, 1, false );
			}
			// is_untouched() recognises the title the page was given even in a
			// request that translates "Document Library" differently, or not at
			// all — uninstall runs without the site's translations loaded.
			update_option( FileDeck_Starter_Page::TITLE_OPTION, $fdk_title, false );
		}
	}

	// Seed a new install's settings — its own defaults, which can differ from
	// what an existing site reads for a key it never stored (see
	// FileDeck_Settings::install_defaults()). A site with settings keeps them.
	FileDeck_Settings::seed();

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
endif;
register_activation_hook( __FILE__, 'filedeck_activate' );

/**
 * Deactivation: clear scheduled crons and flush rewrites.
 */
if ( ! function_exists( 'filedeck_deactivate' ) ) :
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

	// Explain the 403s before they start. Deactivating leaves vaulted files where
	// they are — deliberately, for the reason spelled out on uninstall below — but
	// until now only UNINSTALL left the note saying so. Deactivation is the far
	// commoner event and the more confusing one: the plugin is still installed, so
	// there is nothing obviously missing, and the site owner just sees every
	// restricted attachment start returning 403 with no explanation anywhere.
	filedeck_uninstall_leave_recovery_note( false, 'deactivated' );

	flush_rewrite_rules();
}
endif;
register_deactivation_hook( __FILE__, 'filedeck_deactivate' );
