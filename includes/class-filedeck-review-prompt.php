<?php
/**
 * Ask for a wordpress.org review, once, after the plugin has earned it (free).
 *
 * Why this exists: reviews do not accumulate on their own. Across the
 * document-library category the median is ~0.127 reviews per 1,000 downloads,
 * so a young plugin waits years for its first one while the incumbents sit on
 * hundreds. An in-plugin ask is the only realistic lever.
 *
 * Why it is built the way it is:
 *
 * - It triggers on EARNED USE, not on activation or a timer. A site must have a
 *   real library (documents) and have lived with it for a fortnight. Asking on
 *   day one is how review prompts became a thing users resent — and it collects
 *   retaliatory one-stars from people who have not yet got any value.
 * - Downloads are NOT a gate (they were, at >=10, until Aug 2026). A download is
 *   a VISITOR action: an intranet, a pre-launch site or a quiet council library
 *   can have fifty documents and no downloads, and the owner is still a happy
 *   user with something to say. Requiring ten made the prompt unreachable for
 *   most of the install base — the plugin shipped with 0 reviews for five weeks
 *   partly because of it. The key stays filterable so it can be raised again if
 *   the asks turn out to be premature; the days gate went 7 -> 14 to compensate.
 * - It appears on FileDeck's OWN screens only, never the global dashboard.
 *   Hijacking every admin page is the behaviour the wordpress.org guidelines
 *   exist to discourage, and it is rude besides.
 * - Dismissal is permanent and honoured. "Not now" means 90 days, once.
 *
 * What this deliberately does NOT do: review gating. Asking "are you happy?"
 * and routing only the happy answers to wordpress.org while unhappy ones are
 * diverted to support manufactures a rating. The support link here sits beside
 * the review link and is offered to everyone, unconditionally.
 *
 * Nothing leaves the site. No tracking, no phone-home, no external request.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * The wordpress.org review request.
 */
class FileDeck_Review_Prompt {

	/**
	 * When the plugin was first activated (unix time).
	 */
	const INSTALLED_OPTION = 'filedeck_installed_at';

	/**
	 * Prompt state: '' (pending), 'later', 'done', 'never'.
	 */
	const STATE_OPTION = 'filedeck_review_prompt';

	/**
	 * When a 'later' snooze expires (unix time).
	 */
	const SNOOZE_OPTION = 'filedeck_review_snooze';

	/**
	 * Cache of the library's total download count.
	 */
	const COUNT_TRANSIENT = 'filedeck_review_downloads';

	/**
	 * Where the review is left.
	 */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/filedeck/reviews/#new-post';

	/**
	 * Hooks (admin only — this is an admin notice and nothing else).
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'remember_install' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Record the install date on activation.
	 */
	public static function record_install() {
		if ( ! get_option( self::INSTALLED_OPTION ) ) {
			update_option( self::INSTALLED_OPTION, time(), false );
		}
	}

	/**
	 * Backfill the install date for sites that upgraded into this feature.
	 *
	 * They get today rather than a guessed history, so an existing site waits
	 * the same week a new one does instead of being asked the moment it
	 * updates.
	 */
	public static function remember_install() {
		self::record_install();
	}

	/**
	 * Total downloads across the library.
	 *
	 * One SUM, cached for half a day: this runs on admin page loads and a large
	 * library should not pay for it every time.
	 *
	 * @return int
	 */
	public static function total_downloads() {
		$cached = get_transient( self::COUNT_TRANSIENT );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		global $wpdb;
		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT SUM(pm.meta_value) FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = %s",
				'_filedeck_downloads',
				FileDeck_Post_Type::POST_TYPE,
				'publish'
			)
		);
		set_transient( self::COUNT_TRANSIENT, $total, 12 * HOUR_IN_SECONDS );
		return $total;
	}

	/**
	 * Published document count.
	 *
	 * @return int
	 */
	public static function document_count() {
		$counts = wp_count_posts( FileDeck_Post_Type::POST_TYPE );
		return $counts && isset( $counts->publish ) ? (int) $counts->publish : 0;
	}

	/**
	 * The thresholds the site has to clear before it is asked.
	 *
	 * @return array{documents:int,downloads:int,days:int}
	 */
	public static function thresholds() {
		/**
		 * Filter what counts as "the plugin has earned a review".
		 *
		 * @param array $thresholds documents, downloads and days.
		 */
		return (array) apply_filters(
			'filedeck_review_thresholds',
			array(
				'documents' => 5,
				'downloads' => 0,
				'days'      => 14,
			)
		);
	}

	/**
	 * Whether to show the ask right now.
	 *
	 * @return bool
	 */
	public static function eligible() {
		// Only people who could actually leave a review, and only when they are
		// looking at FileDeck.
		if ( ! current_user_can( 'manage_options' ) || ! self::on_filedeck_screen() ) {
			return false;
		}

		$state = (string) get_option( self::STATE_OPTION, '' );
		if ( in_array( $state, array( 'done', 'never' ), true ) ) {
			return false;
		}
		if ( 'later' === $state && time() < (int) get_option( self::SNOOZE_OPTION, 0 ) ) {
			return false;
		}

		// A site that is still being told what its library is missing is not
		// one to ask for a review in the same breath.
		if ( class_exists( 'FileDeck_Nudges' ) && '' !== FileDeck_Nudges::current() ) {
			return false;
		}

		$t = self::thresholds();

		$installed = (int) get_option( self::INSTALLED_OPTION, 0 );
		if ( ! $installed || ( time() - $installed ) < ( (int) $t['days'] * DAY_IN_SECONDS ) ) {
			return false;
		}
		if ( self::document_count() < (int) $t['documents'] ) {
			return false;
		}
		if ( self::total_downloads() < (int) $t['downloads'] ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether the current admin screen belongs to FileDeck.
	 *
	 * @return bool
	 */
	protected static function on_filedeck_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}
		$type = FileDeck_Post_Type::POST_TYPE;
		if ( isset( $screen->post_type ) && $type === $screen->post_type ) {
			return true;
		}
		return isset( $screen->id ) && false !== strpos( (string) $screen->id, 'filedeck' );
	}

	/**
	 * Handle a click on one of the three actions.
	 */
	public static function handle_action() {
		if ( ! isset( $_GET['filedeck_review'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['filedeck_review'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'filedeck_review_' . $action ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		switch ( $action ) {
			case 'done':
				// Mark it and hand the reader straight to the review form. Doing
				// it server-side rather than with an onclick beside a
				// target="_blank" removes a race: a browser may cancel one or
				// the other, and then either the state or the trip is lost.
				update_option( self::STATE_OPTION, 'done', false );
				wp_redirect( self::REVIEW_URL ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- deliberate external destination.
				exit;
			case 'never':
				update_option( self::STATE_OPTION, 'never', false );
				break;
			case 'later':
				update_option( self::STATE_OPTION, 'later', false );
				update_option( self::SNOOZE_OPTION, time() + ( 90 * DAY_IN_SECONDS ), false );
				break;
		}

		// Drop the query args so a refresh does not replay the action.
		wp_safe_redirect( remove_query_arg( array( 'filedeck_review', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * A nonced link for one action.
	 *
	 * @param string $action done|later|never.
	 * @return string
	 */
	protected static function action_url( $action ) {
		return wp_nonce_url(
			add_query_arg( 'filedeck_review', $action ),
			'filedeck_review_' . $action
		);
	}

	/**
	 * The notice.
	 */
	public static function notice() {
		if ( ! self::eligible() ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible fdk-review-notice">
			<p>
				<strong><?php esc_html_e( 'Enjoying FileDeck?', 'filedeck' ); ?></strong>
				<?php
				$fdk_downloads = self::total_downloads();
				if ( $fdk_downloads > 0 ) {
					printf(
						/* translators: %s: number of downloads the library has served. */
						esc_html__( 'Your library has served %s downloads. A short review on WordPress.org helps other people find the plugin — it is the main way a small plugin gets discovered.', 'filedeck' ),
						'<strong>' . esc_html( number_format_i18n( $fdk_downloads ) ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					);
				} else {
					printf(
						/* translators: %s: number of documents in the library. */
						esc_html__( 'You have built a library of %s documents. A short review on WordPress.org helps other people find the plugin — it is the main way a small plugin gets discovered.', 'filedeck' ),
						'<strong>' . esc_html( number_format_i18n( self::document_count() ) ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					);
				}
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( self::action_url( 'done' ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Leave a review', 'filedeck' ); ?>
				</a>
				<a href="<?php echo esc_url( self::action_url( 'later' ) ); ?>" class="button"><?php esc_html_e( 'Not now', 'filedeck' ); ?></a>
				<a href="<?php echo esc_url( self::action_url( 'never' ) ); ?>" class="button-link" style="margin-left:.5em"><?php esc_html_e( 'Don’t ask again', 'filedeck' ); ?></a>
				<span style="margin-left:1em">
					<?php
					printf(
						/* translators: %s: link to the support page. */
						esc_html__( 'Something not working? %s instead — we would rather fix it.', 'filedeck' ),
						'<a href="' . esc_url( FileDeck_Admin::support_url( 'review-prompt' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get help', 'filedeck' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					);
					?>
				</span>
			</p>
		</div>
		<?php
	}
}
