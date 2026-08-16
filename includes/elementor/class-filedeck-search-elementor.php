<?php
/**
 * Elementor "FileDeck Search" widget — wraps the free [filedeck_search]
 * standalone search box (a GET form that lands on a library page with the
 * query applied). Loaded only from FileDeck_Elementor::register_widget()
 * when Elementor is active, because it extends an Elementor base class.
 *
 * Free core.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	return;
}

/**
 * "FileDeck Search" widget.
 */
class FileDeck_Search_Elementor_Widget extends \Elementor\Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'filedeck-search';
	}

	/**
	 * Panel title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'FileDeck Search', 'filedeck' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-site-search';
	}

	/**
	 * Panel category (matches the other FileDeck widgets).
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Search keywords.
	 *
	 * @return string[]
	 */
	public function get_keywords() {
		return array( 'document', 'search', 'library', 'filedeck' );
	}

	/**
	 * Controls.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_search',
			array( 'label' => __( 'Search box', 'filedeck' ) )
		);

		$this->add_control(
			'placeholder',
			array(
				'label'       => __( 'Placeholder text', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'placeholder' => __( 'Search documents…', 'filedeck' ),
			)
		);

		$this->add_control(
			'target',
			array(
				'label'       => __( 'Library page URL', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'label_block' => true,
				'default'     => '',
				'description' => __( 'Where the search lands. Leave empty to use your Document Library page.', 'filedeck' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front-end render — builds the [filedeck_search] shortcode.
	 */
	protected function render() {
		$s     = $this->get_settings_for_display();
		$pairs = array();
		if ( ! empty( $s['placeholder'] ) ) {
			$pairs[] = 'placeholder="' . esc_attr( sanitize_text_field( (string) $s['placeholder'] ) ) . '"';
		}
		if ( ! empty( $s['target'] ) ) {
			$pairs[] = 'target="' . esc_attr( esc_url_raw( (string) $s['target'] ) ) . '"';
		}
		echo do_shortcode( '[filedeck_search' . ( $pairs ? ' ' . implode( ' ', $pairs ) : '' ) . ']' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped by its renderer.
	}
}
