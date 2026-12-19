<?php
/**
 * In-product disclosure of what the paid tiers add.
 *
 * The premium modules are STRIPPED from the free build, not disabled — so a
 * free user does not see a locked feature, they see no feature. The Visibility
 * control simply is not on the document screen; the Search Index tab simply is
 * not in Settings; the Migrate screen simply does not exist. Nothing in the
 * plugin has ever told them any of it exists, which is why this class does.
 *
 * THE RULES, because the brand argues against exactly the thing this could
 * become ("no artificial limits", "a free version that's actually usable"):
 *
 * 1. Contextual only. Every notice fires at a moment the reader is already
 *    doing the thing it describes — choosing access, looking at a library that
 *    has outgrown title search, sitting on 3,000 documents in another plugin.
 *    Nothing fires on activation, on the dashboard, or on a schedule.
 * 2. Dismissible for good, per user, and it stays dismissed.
 * 3. Never modal, never blocking, never a lock on something that used to work.
 *    Nothing here removes or degrades a single free capability.
 * 4. Truthful. Each one names a feature that genuinely exists, in the tier it
 *    genuinely belongs to. No countdowns, no invented scarcity.
 * 5. Absent entirely from the premium build — init() returns before it hooks
 *    anything, so a paying customer never sees a word of it.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Free-build-only upgrade disclosure.
 */
class FileDeck_Promos {

	/** Per-user record of what has been dismissed. */
	const DISMISSED = 'filedeck_dismissed_promos';

	/** Documents in the library before full-text search is worth mentioning. */
	const SEARCH_HINT_AT = 400;

	const PRICING_URL = 'https://www.getfiledeck.com/pricing/';

	/**
	 * The pricing page, tagged with the screen the link is on (see
	 * filedeck_site_url()).
	 *
	 * @param string $campaign 'upsell-notice', 'settings', 'pro-features', 'onboarding'.
	 * @return string
	 */
	public static function pricing_url( $campaign ) {
		return filedeck_site_url( 'pricing/', $campaign );
	}

	/**
	 * Other document plugins we can import from, source post type => label.
	 *
	 * Kept in step with the adapters in includes/pro/ (their SOURCE_POST_TYPE
	 * constants). Detection has to live here rather than in the adapters
	 * because the adapters are exactly what the free build does not have.
	 *
	 * @return array<string,string>
	 */
	public static function sources() {
		return array(
			'dlm_download'      => 'Download Monitor',
			'wpdmpro'           => 'WordPress Download Manager',
			'dlp_document'      => 'Document Library',
			'sdm_downloads'     => 'Simple Download Monitor',
			'shared_file'       => 'Shared Files',
			'cuar_private_file' => 'WP Customer Area',
		);
	}

	/**
	 * Hook registrations. Nothing at all happens in the premium build.
	 */
	public static function init() {
		if ( ! class_exists( 'FileDeck_License' ) || FileDeck_License::is_pro() ) {
			return;
		}
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_init', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'filedeck_metabox_controls', array( __CLASS__, 'document_controls' ) );
		add_action( 'filedeck_settings_nav_after', array( __CLASS__, 'settings_locked' ) );
		add_action( 'admin_notices', array( __CLASS__, 'migrate_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'content_search_notice' ) );
		add_action( 'admin_head', array( __CLASS__, 'css' ) );
	}

	/* --------------------------------------------------------------------- *
	 * Dismissal
	 * --------------------------------------------------------------------- */

	/**
	 * Has this reader dismissed this notice?
	 *
	 * @param string $id Notice id.
	 * @return bool
	 */
	public static function is_dismissed( $id ) {
		$done = get_user_meta( get_current_user_id(), self::DISMISSED, true );
		return is_array( $done ) && in_array( $id, $done, true );
	}

	/**
	 * A nonced dismissal link.
	 *
	 * @param string $id Notice id.
	 * @return string
	 */
	protected static function dismiss_url( $id ) {
		return wp_nonce_url( add_query_arg( 'filedeck_promo_off', $id ), 'filedeck_promo_' . $id );
	}

	/**
	 * Record a dismissal. Per user, and permanent.
	 */
	public static function handle_dismiss() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below.
		$id = isset( $_GET['filedeck_promo_off'] ) ? sanitize_key( wp_unslash( $_GET['filedeck_promo_off'] ) ) : '';
		if ( ! $id || ! check_admin_referer( 'filedeck_promo_' . $id ) ) {
			return;
		}
		$uid  = get_current_user_id();
		$done = get_user_meta( $uid, self::DISMISSED, true );
		$done = is_array( $done ) ? $done : array();
		if ( ! in_array( $id, $done, true ) ) {
			$done[] = $id;
			update_user_meta( $uid, self::DISMISSED, $done );
		}
		wp_safe_redirect( remove_query_arg( array( 'filedeck_promo_off', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * The shared "what this is" footer for a notice.
	 *
	 * @param string $id Notice id.
	 */
	protected static function actions( $id ) {
		?>
		<p>
			<a href="<?php echo esc_url( self::pricing_url( 'upsell-notice' ) ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what Pro adds', 'filedeck' ); ?></a>
			<a href="<?php echo esc_url( self::dismiss_url( $id ) ); ?>" class="button-link" style="margin-left:.75em"><?php esc_html_e( 'Don’t show this again', 'filedeck' ); ?></a>
		</p>
		<?php
	}

	/* --------------------------------------------------------------------- *
	 * 1. The document screen — the highest-intent moment in the plugin
	 * --------------------------------------------------------------------- */

	/**
	 * Show what the Visibility control would be.
	 *
	 * Rendered as a genuinely disabled control rather than prose: the reader is
	 * choosing access at this exact moment, and a disabled select says what
	 * they would get more precisely than a sentence about it can. Not
	 * dismissible — it is part of the screen's own vocabulary, not a notice,
	 * and it never covers or replaces anything.
	 *
	 * @param WP_Post $post Document.
	 */
	public static function document_controls( $post ) {
		unset( $post );
		?>
		<hr />
		<p>
			<label for="fdk-visibility-preview"><strong><?php esc_html_e( 'Visibility', 'filedeck' ); ?></strong></label>
			<select id="fdk-visibility-preview" class="widefat" disabled>
				<option><?php esc_html_e( 'Public', 'filedeck' ); ?></option>
				<option><?php esc_html_e( 'Logged-in users only', 'filedeck' ); ?></option>
				<option><?php esc_html_e( 'Author only', 'filedeck' ); ?></option>
				<option><?php esc_html_e( 'Specific people only', 'filedeck' ); ?></option>
			</select>
		</p>
		<p class="description">
			<?php
			printf(
				/* translators: %s: link to the pricing page */
				esc_html__( 'Every document is public in the free version. %s adds per-document visibility — including assigning a document to named people, which hides it from everyone else entirely — plus expiry dates and per-document download limits.', 'filedeck' ),
				'<a href="' . esc_url( self::pricing_url( 'settings' ) ) . '" target="_blank" rel="noopener noreferrer">FileDeck Pro</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);
			?>
		</p>
		<?php
	}

	/* --------------------------------------------------------------------- *
	 * 2. Another document plugin is installed, with documents in it
	 * --------------------------------------------------------------------- */

	/**
	 * Count what a source plugin is holding, or 0.
	 *
	 * @param string $post_type Source post type.
	 * @return int
	 */
	public static function source_count( $post_type ) {
		if ( ! post_type_exists( $post_type ) ) {
			return 0;
		}
		$counts = wp_count_posts( $post_type );
		if ( ! $counts ) {
			return 0;
		}
		$total = 0;
		foreach ( array( 'publish', 'private', 'draft', 'pending' ) as $status ) {
			$total += isset( $counts->{$status} ) ? (int) $counts->{$status} : 0;
		}
		return $total;
	}

	/**
	 * The largest source plugin present, as [ label, count ], or null.
	 *
	 * @return array{0:string,1:int}|null
	 */
	public static function biggest_source() {
		$best = null;
		foreach ( self::sources() as $post_type => $label ) {
			$n = self::source_count( $post_type );
			if ( $n > 0 && ( null === $best || $n > $best[1] ) ) {
				$best = array( $label, $n );
			}
		}
		return $best;
	}

	/**
	 * "You have N documents in X" — on the Documents screens only.
	 */
	public static function migrate_notice() {
		if ( ! self::on_filedeck_screen() || self::is_dismissed( 'migrate' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$found = self::biggest_source();
		if ( ! $found ) {
			return;
		}
		list( $label, $count ) = $found;
		?>
		<div class="notice notice-info fdk-promo">
			<p>
				<strong>
					<?php
					printf(
						/* translators: 1: document count, 2: the other plugin's name */
						esc_html( _n( 'You have %1$s document in %2$s.', 'You have %1$s documents in %2$s.', $count, 'filedeck' ) ),
						esc_html( number_format_i18n( $count ) ),
						esc_html( $label )
					);
					?>
				</strong>
				<?php esc_html_e( 'FileDeck Pro imports them in one click — files, categories, tags, and where the source records them, download counts and access rules — read straight from your own database. Nothing is exported, nothing is deleted, and it is safe to run twice.', 'filedeck' ); ?>
			</p>
			<?php self::actions( 'migrate' ); ?>
		</div>
		<?php
	}

	/* --------------------------------------------------------------------- *
	 * 3. The library has outgrown searching titles
	 * --------------------------------------------------------------------- */

	/**
	 * Mention full-text search once the library is big enough to need it.
	 */
	public static function content_search_notice() {
		if ( ! self::on_filedeck_screen() || self::is_dismissed( 'content-search' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$counts = wp_count_posts( FileDeck_Post_Type::POST_TYPE );
		$total  = $counts && isset( $counts->publish ) ? (int) $counts->publish : 0;
		if ( $total < self::SEARCH_HINT_AT ) {
			return;
		}
		?>
		<div class="notice notice-info fdk-promo">
			<p>
				<strong>
					<?php
					printf(
						/* translators: %s: document count */
						esc_html__( 'Your library has %s documents.', 'filedeck' ),
						esc_html( number_format_i18n( $total ) )
					);
					?>
				</strong>
				<?php esc_html_e( 'Search matches titles, summaries, categories, tags and filenames — which is usually enough until it isn’t. Pro also reads the text inside PDFs, Word, Excel, PowerPoint and OpenDocument files, on your own server, and can jump a visitor to the page a phrase is on.', 'filedeck' ); ?>
			</p>
			<?php self::actions( 'content-search' ); ?>
		</div>
		<?php
	}

	/* --------------------------------------------------------------------- *
	 * 4. Settings — the tabs that would be there
	 * --------------------------------------------------------------------- */

	/**
	 * List the Settings sections the paid tiers add.
	 *
	 * Deliberately NOT rendered as disabled tabs inside the tablist: a tab that
	 * cannot open is a dead click target and breaks the ARIA tab pattern. This
	 * is a plain list that reads as a list.
	 */
	public static function settings_locked() {
		$tabs = array(
			__( 'Search Index', 'filedeck' ),
			__( 'Scanned OCR', 'filedeck' ),
			__( 'Lifecycle', 'filedeck' ),
			__( 'Downloads', 'filedeck' ),
			__( 'Submissions', 'filedeck' ),
			__( 'Cloud storage', 'filedeck' ),
			__( 'AI search', 'filedeck' ),
			__( 'Ask AI', 'filedeck' ),
		);
		?>
		<div class="fdk-nav-locked">
			<span class="fdk-nav-group-title"><?php esc_html_e( 'In the paid tiers', 'filedeck' ); ?></span>
			<ul>
				<?php foreach ( $tabs as $tab ) : ?>
					<li><?php echo esc_html( $tab ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p><a href="<?php echo esc_url( self::pricing_url( 'pro-features' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what they do →', 'filedeck' ); ?></a></p>
		</div>
		<?php
	}

	/* --------------------------------------------------------------------- *
	 * Shared
	 * --------------------------------------------------------------------- */

	/**
	 * Only on FileDeck's own admin screens — never on somebody else's.
	 *
	 * @return bool
	 */
	protected static function on_filedeck_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && isset( $screen->post_type ) && FileDeck_Post_Type::POST_TYPE === $screen->post_type;
	}

	/**
	 * The little styling these need. Inline because it is a handful of rules
	 * on admin screens the plugin already owns.
	 */
	public static function css() {
		if ( ! self::on_filedeck_screen() && ! self::on_settings_screen() ) {
			return;
		}
		?>
		<style>
			.fdk-promo { border-left-color: #1e40af; }
			.fdk-promo p:first-child { margin-bottom: .5em; }
			.fdk-nav-locked { margin-top: 1.25em; padding-top: 1em; border-top: 1px solid #dcdcde; }
			.fdk-nav-locked ul { margin: .5em 0; }
			.fdk-nav-locked li { margin: 0 0 .25em; color: #646970; font-size: 13px; }
			.fdk-nav-locked li::before { content: "\f160"; font-family: dashicons; vertical-align: middle; margin-right: .35em; opacity: .6; }
			.fdk-nav-locked p { margin: .75em 0 0; }
		</style>
		<?php
	}

	/**
	 * Are we on FileDeck's settings page?
	 *
	 * @return bool
	 */
	protected static function on_settings_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && false !== strpos( (string) $screen->id, 'filedeck' );
	}
}
