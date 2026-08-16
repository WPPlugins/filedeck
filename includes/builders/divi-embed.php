<?php
/**
 * Divi module: Document Embed.
 *
 * Loaded on et_builder_ready when Divi's builder is present. ET modules
 * self-register on construction. Thin by design: fields map straight onto
 * [filedeck_embed] attributes and render() runs the shared pipeline.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'ET_Builder_Module' ) ) {
	return;
}

/**
 * Document Embed module for Divi.
 */
class FileDeck_Divi_Embed extends ET_Builder_Module {

	/** @var string */
	public $slug = 'filedeck_embed_module';

	/** @var string */
	public $vb_support = 'partial';

	/**
	 * Module setup.
	 */
	public function init() {
		$this->name = esc_html__( 'Document Embed (FileDeck)', 'filedeck' );
	}

	/**
	 * Builder fields.
	 *
	 * @return array
	 */
	public function get_fields() {
		return array(
			'fdk_id'       => array(
				'label' => esc_html__( 'Document ID', 'filedeck' ),
				'type'  => 'text',
			),
			'fdk_height'   => array(
				'label' => esc_html__( 'Height (px)', 'filedeck' ),
				'type'  => 'text',
			),
			'fdk_width'    => array(
				'label' => esc_html__( 'Width (px or %)', 'filedeck' ),
				'type'  => 'text',
			),
			'fdk_download' => array(
				'label'   => esc_html__( 'Show download link', 'filedeck' ),
				'type'    => 'yes_no_button',
				'options' => array(
					'off' => esc_html__( 'No', 'filedeck' ),
					'on'  => esc_html__( 'Yes', 'filedeck' ),
				),
			),
			'fdk_title'    => array(
				'label'   => esc_html__( 'Show title caption', 'filedeck' ),
				'type'    => 'yes_no_button',
				'options' => array(
					'off' => esc_html__( 'No', 'filedeck' ),
					'on'  => esc_html__( 'Yes', 'filedeck' ),
				),
			),
		);
	}

	/**
	 * Render through the shared embed pipeline.
	 *
	 * @param array  $attrs       Resolved attrs.
	 * @param string $content     Content (unused).
	 * @param string $render_slug Slug (unused).
	 * @return string
	 */
	public function render( $attrs, $content = null, $render_slug = '' ) {
		unset( $attrs, $content, $render_slug );
		$id = isset( $this->props['fdk_id'] ) ? (int) $this->props['fdk_id'] : 0;
		if ( $id <= 0 ) {
			return '';
		}
		$atts = array( 'id' => $id );
		if ( ! empty( $this->props['fdk_height'] ) ) {
			$atts['height'] = (int) $this->props['fdk_height'];
		}
		if ( ! empty( $this->props['fdk_width'] ) ) {
			$atts['width'] = sanitize_text_field( (string) $this->props['fdk_width'] );
		}
		if ( isset( $this->props['fdk_download'] ) && 'on' === $this->props['fdk_download'] ) {
			$atts['download'] = '1';
		}
		if ( isset( $this->props['fdk_title'] ) && 'on' === $this->props['fdk_title'] ) {
			$atts['title'] = '1';
		}
		return FileDeck_Embed::render( $atts );
	}
}

new FileDeck_Divi_Embed();
