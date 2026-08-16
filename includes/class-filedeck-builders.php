<?php
/**
 * Page-builder elements: Bricks + Divi (free core).
 *
 * Both builders render shortcodes perfectly well — these native elements
 * exist for DISCOVERABILITY: a "Document Library" element in the builder's
 * own palette, with its common options as controls, instead of asking the
 * site builder to remember a shortcode. Each renders through the exact same
 * pipeline as the shortcode, so behaviour never forks.
 *
 * Registration is defensive by design: nothing loads unless the builder is
 * present, and every builder API touch is guarded — a builder changing its
 * internals degrades to "no palette element" (the shortcode keeps working),
 * never to a fatal on someone's production site.
 *
 * (Elementor has richer, dedicated widgets elsewhere: the free Library
 * widget and the Pro Document Embed widget.)
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bricks + Divi element registration.
 */
class FileDeck_Builders {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		// Bricks: elements register on its init hook, from a file path.
		add_action( 'init', array( __CLASS__, 'register_bricks' ), 11 );
		// Divi: modules register when the builder announces readiness.
		add_action( 'et_builder_ready', array( __CLASS__, 'register_divi' ) );
	}

	/**
	 * Register the Bricks elements, when Bricks is active.
	 */
	public static function register_bricks() {
		if ( ! class_exists( '\Bricks\Elements' ) || ! is_callable( array( '\Bricks\Elements', 'register_element' ) ) ) {
			return;
		}
		\Bricks\Elements::register_element( FILEDECK_DIR . 'includes/builders/bricks-library.php' );
		\Bricks\Elements::register_element( FILEDECK_DIR . 'includes/builders/bricks-embed.php' );
	}

	/**
	 * Register the Divi modules, when Divi's builder is active.
	 */
	public static function register_divi() {
		if ( ! class_exists( 'ET_Builder_Module' ) ) {
			return;
		}
		require_once FILEDECK_DIR . 'includes/builders/divi-library.php';
		require_once FILEDECK_DIR . 'includes/builders/divi-embed.php';
	}
}
