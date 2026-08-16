<?php
/**
 * Elementor widget — "FileDeck Library".
 *
 * Wraps the existing shortcode/render layer as an Elementor widget, so
 * Elementor sites get the library with a visual control panel (parity with the
 * free Gutenberg block). Registered only when Elementor is active; the widget
 * class is declared lazily since it extends an Elementor base class.
 *
 * Roadmap: docs/competitive-feature-roadmap.md (P2 #4).
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Elementor integration.
 */
class FileDeck_Elementor {

	/**
	 * Hook registration. The widget-register hook only fires when Elementor is
	 * loaded, so this is safe to always call.
	 */
	public static function init() {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widget' ) );
	}

	/**
	 * Build a [filedeck] shortcode string from widget settings. Static + pure so
	 * it can be unit-tested without Elementor present.
	 *
	 * @param array $s Settings.
	 * @return string Shortcode string.
	 */
	public static function build_shortcode( $s ) {
		$atts = array();

		$layout = isset( $s['layout'] ) ? sanitize_key( $s['layout'] ) : 'table';
		if ( ! in_array( $layout, FileDeck_Render::LAYOUTS, true ) ) {
			$layout = 'table';
		}
		$atts['layout'] = $layout;

		if ( ! empty( $s['category'] ) ) {
			$cats = array_filter( array_map( 'sanitize_title', array_map( 'trim', explode( ',', (string) $s['category'] ) ) ) );
			if ( $cats ) {
				$atts['category'] = implode( ',', $cats );
			}
		}

		if ( ! empty( $s['columns'] ) ) {
			$cols = array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', (string) $s['columns'] ) ) ) );
			if ( $cols ) {
				$atts['columns'] = implode( ',', $cols );
			}
		}

		if ( isset( $s['per_page'] ) && '' !== $s['per_page'] && (int) $s['per_page'] > 0 ) {
			$atts['per_page'] = min( 500, absint( $s['per_page'] ) );
		}

		if ( ! empty( $s['sort_by'] ) && in_array( $s['sort_by'], array( 'title', 'date', 'modified', 'menu_order' ), true ) ) {
			$atts['sort_by'] = $s['sort_by'];
		}
		if ( ! empty( $s['sort_order'] ) && in_array( strtolower( $s['sort_order'] ), array( 'asc', 'desc' ), true ) ) {
			$atts['sort_order'] = strtolower( $s['sort_order'] );
		}

		$pairs = array();
		foreach ( $atts as $k => $v ) {
			$pairs[] = $k . '="' . esc_attr( $v ) . '"';
		}
		return '[filedeck ' . implode( ' ', $pairs ) . ']';
	}

	/**
	 * Register the Library + Search widgets with Elementor's widget manager.
	 * (The Document Embed widget and its PDF Viewer alias register from
	 * FileDeck_Embed.)
	 *
	 * @param object $widgets_manager Elementor widgets manager.
	 */
	public static function register_widget( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}
		require_once __DIR__ . '/elementor/class-filedeck-elementor-widget.php';
		if ( class_exists( 'FileDeck_Elementor_Widget' ) ) {
			$widgets_manager->register( new FileDeck_Elementor_Widget() );
		}
		require_once __DIR__ . '/elementor/class-filedeck-search-elementor.php';
		if ( class_exists( 'FileDeck_Search_Elementor_Widget' ) ) {
			$widgets_manager->register( new FileDeck_Search_Elementor_Widget() );
		}
	}
}
