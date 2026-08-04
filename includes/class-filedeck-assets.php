<?php
/**
 * Frontend asset loading.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Assets.
 */
class FileDeck_Assets {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register' ) );
		add_action( 'wp_footer', array( __CLASS__, 'maybe_enqueue' ), 1 );
	}

	/**
	 * The filedeckL10n strings filedeck.js expects. One source: the normal
	 * enqueue path localizes them here, and the Pro embed view (which prints
	 * its assets manually because it never loads the theme) inlines the same
	 * array — the two must not drift.
	 *
	 * @return array<string,string>
	 */
	public static function l10n() {
		return array(
			// Fallback shown only when the server returned no message (network
			// failure); a rate-limit/expiry error carries its own localized text.
			'leadError' => __( 'Something went wrong. Please try again.', 'filedeck' ),
			/* translators: %d page number a content-search match was found on. */
			'hitPage'   => __( 'Found on page %d', 'filedeck' ),
			/* translators: %d page number to open a document preview at. */
			'openPage'  => __( 'Open at page %d', 'filedeck' ),
		);
	}

	/**
	 * Register (not enqueue) assets so they load only when a library renders.
	 */
	public static function register() {
		wp_register_style(
			'filedeck',
			FILEDECK_URL . 'assets/css/filedeck.css',
			array(),
			FILEDECK_VERSION
		);
		wp_register_script(
			'filedeck',
			FILEDECK_URL . 'assets/js/filedeck.js',
			array(),
			FILEDECK_VERSION,
			true
		);
		wp_localize_script( 'filedeck', 'filedeckL10n', self::l10n() );

		// Command palette (⌘K): a tiny site-wide overlay, enqueued on every
		// front-end page (not just library pages) so it works as a global jump.
		// Lazy-builds its DOM/styles on first open, so the always-loaded cost is
		// just a keydown listener.
		$settings = FileDeck_Settings::get();
		if ( ! empty( $settings['command_palette'] ) ) {
			wp_enqueue_script(
				'filedeck-palette',
				FILEDECK_URL . 'assets/js/filedeck-palette.js',
				array(),
				FILEDECK_VERSION,
				true
			);
			wp_localize_script(
				'filedeck-palette',
				'filedeckPalette',
				array(
					'url'         => rest_url( 'filedeck/v1/palette' ),
					'placeholder' => __( 'Search documents…', 'filedeck' ),
					'hint'        => __( 'Type to search your documents.', 'filedeck' ),
				)
			);
		}

		// Also enqueue eagerly when the content contains our shortcode/block, or
		// on a single document page (which appends its own download block, and
		// needs the JS for the lead-capture flow + hover/preview), so styles load
		// in the head (no FOUC).
		if ( is_singular() ) {
			$post = get_post();
			if ( is_singular( FileDeck_Post_Type::POST_TYPE )
				|| ( $post && (
					has_shortcode( (string) $post->post_content, 'filedeck' )
					|| has_shortcode( (string) $post->post_content, 'filedeck_embed' )
					|| has_block( 'filedeck/library', $post )
					|| has_block( 'filedeck/popular', $post )
					|| has_block( 'filedeck/embed', $post )
				) ) ) {
				wp_enqueue_style( 'filedeck' );
				wp_enqueue_script( 'filedeck' );
			}
		}
	}

	/**
	 * Fallback: if a library rendered anywhere (widget, template), enqueue in footer.
	 */
	public static function maybe_enqueue() {
		if ( FileDeck_Render::$needs_assets ) {
			wp_enqueue_style( 'filedeck' );
			wp_enqueue_script( 'filedeck' );
		}
	}
}
