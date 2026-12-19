<?php
/**
 * Bricks element: Document Library.
 *
 * Loaded by \Bricks\Elements::register_element() — Bricks includes this file
 * and instantiates the single class it defines. Thin by design: controls map
 * straight onto shortcode attributes and render() runs the shared pipeline.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\Bricks\Element' ) ) {
	return;
}

/**
 * Document Library element for Bricks.
 */
class FileDeck_Bricks_Library extends \Bricks\Element {

	/** @var string */
	public $category = 'general';

	/** @var string */
	public $name = 'filedeck-library';

	/** @var string */
	public $icon = 'ti-files';

	/**
	 * Element label.
	 *
	 * @return string
	 */
	public function get_label() {
		return esc_html__( 'Document Library (FileDeck)', 'filedeck' );
	}

	/**
	 * Controls: the shortcode's most-used attributes.
	 */
	public function set_controls() {
		$this->controls['fdkLayout'] = array(
			'label'   => esc_html__( 'Layout', 'filedeck' ),
			'type'    => 'select',
			'options' => array(
				''        => esc_html__( 'Default', 'filedeck' ),
				'table'   => esc_html__( 'Table', 'filedeck' ),
				'grid'    => esc_html__( 'Grid', 'filedeck' ),
				'folders' => esc_html__( 'Folders', 'filedeck' ),
				'gallery' => esc_html__( 'Gallery', 'filedeck' ),
			),
		);
		$this->controls['fdkCategory'] = array(
			'label'       => esc_html__( 'Category slug (optional)', 'filedeck' ),
			'type'        => 'text',
			'placeholder' => 'policies',
		);
		$this->controls['fdkScheme'] = array(
			'label'   => esc_html__( 'Colour scheme', 'filedeck' ),
			'type'    => 'select',
			'options' => array(
				''     => esc_html__( 'Light', 'filedeck' ),
				'dark' => esc_html__( 'Dark', 'filedeck' ),
				'auto' => esc_html__( 'Auto (follow device)', 'filedeck' ),
			),
		);
	}

	/**
	 * Render through the shared shortcode pipeline.
	 */
	public function render() {
		// The control->attribute map lives once, in FileDeck_Builders, because
		// six elements across five builders kept drifting apart.
		$values = array();
		foreach ( FileDeck_Builders::LIBRARY_FIELDS as $field ) {
			$control = 'fdk' . ucfirst( $field );
			if ( isset( $this->settings[ $control ] ) ) {
				$values[ $field ] = $this->settings[ $control ];
			}
		}
		$atts = FileDeck_Builders::atts( $values, FileDeck_Builders::LIBRARY_FIELDS );
		echo "<div {$this->render_attributes( '_root' )}>" . FileDeck_Shortcode::render( $atts ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() output is fully escaped at build; the root attributes come from Bricks' own escaper.
	}
}
