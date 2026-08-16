<?php
/**
 * Bricks element: Document Embed.
 *
 * Loaded by \Bricks\Elements::register_element() — Bricks includes this file
 * and instantiates the single class it defines. Thin by design: controls map
 * straight onto [filedeck_embed] attributes and render() runs the shared
 * pipeline, so behaviour never forks from the shortcode/block/Elementor
 * surfaces.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\Bricks\Element' ) ) {
	return;
}

/**
 * Document Embed element for Bricks.
 */
class FileDeck_Bricks_Embed extends \Bricks\Element {

	/** @var string */
	public $category = 'general';

	/** @var string */
	public $name = 'filedeck-embed';

	/** @var string */
	public $icon = 'ti-file';

	/**
	 * Element label.
	 *
	 * @return string
	 */
	public function get_label() {
		return esc_html__( 'Document Embed (FileDeck)', 'filedeck' );
	}

	/**
	 * Controls: the embed's most-used attributes.
	 */
	public function set_controls() {
		$this->controls['fdkId'] = array(
			'label'       => esc_html__( 'Document ID', 'filedeck' ),
			'type'        => 'number',
			'placeholder' => '123',
		);
		$this->controls['fdkHeight'] = array(
			'label'       => esc_html__( 'Height (px)', 'filedeck' ),
			'type'        => 'number',
			'placeholder' => '600',
		);
		$this->controls['fdkWidth'] = array(
			'label'       => esc_html__( 'Width (px or %)', 'filedeck' ),
			'type'        => 'text',
			'placeholder' => '100%',
		);
		$this->controls['fdkDownload'] = array(
			'label' => esc_html__( 'Show download link', 'filedeck' ),
			'type'  => 'checkbox',
		);
		$this->controls['fdkTitle'] = array(
			'label' => esc_html__( 'Show title caption', 'filedeck' ),
			'type'  => 'checkbox',
		);
	}

	/**
	 * Render through the shared embed pipeline.
	 */
	public function render() {
		$id = isset( $this->settings['fdkId'] ) ? (int) $this->settings['fdkId'] : 0;
		if ( $id <= 0 ) {
			echo "<div {$this->render_attributes( '_root' )}>" . esc_html__( 'Pick a document ID for the FileDeck embed.', 'filedeck' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- root attributes come from Bricks' own escaper.
			return;
		}
		$atts = array( 'id' => $id );
		if ( ! empty( $this->settings['fdkHeight'] ) ) {
			$atts['height'] = (int) $this->settings['fdkHeight'];
		}
		if ( ! empty( $this->settings['fdkWidth'] ) ) {
			$atts['width'] = sanitize_text_field( (string) $this->settings['fdkWidth'] );
		}
		if ( ! empty( $this->settings['fdkDownload'] ) ) {
			$atts['download'] = '1';
		}
		if ( ! empty( $this->settings['fdkTitle'] ) ) {
			$atts['title'] = '1';
		}
		echo "<div {$this->render_attributes( '_root' )}>" . FileDeck_Embed::render( $atts ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() output is fully escaped at build; the root attributes come from Bricks' own escaper.
	}
}
