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

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON_HOOK, array( __CLASS__, 'send' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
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
			return $fs->is_registered() && $fs->is_tracking_allowed();
		}
		return false;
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
	 * Build the anonymous payload of wave-gate flags.
	 *
	 * @return array
	 */
	public static function payload() {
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

		return array(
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
		);
	}

	/**
	 * Send the weekly ping (non-blocking; failures are ignored).
	 */
	public static function send() {
		if ( ! self::is_enabled() ) {
			return;
		}
		$endpoint = (string) apply_filters( 'filedeck_telemetry_endpoint', self::ENDPOINT );
		if ( '' === $endpoint || 0 !== strpos( $endpoint, 'https://' ) ) {
			return;
		}
		wp_remote_post(
			$endpoint,
			array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( self::payload() ),
			)
		);
	}
}
