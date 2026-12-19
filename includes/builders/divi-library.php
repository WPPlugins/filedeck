<?php
/**
 * Divi module: Document Library.
 *
 * Loaded on et_builder_ready when Divi's builder is present. ET modules
 * self-register on construction. Thin by design: fields map straight onto
 * shortcode attributes and render() runs the shared pipeline.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'ET_Builder_Module' ) ) {
	return;
}

/**
 * Document Library module for Divi.
 */
class FileDeck_Divi_Library extends ET_Builder_Module {

	/** @var string */
	public $slug = 'filedeck_library_module';

	/** @var string */
	public $vb_support = 'partial';

	/**
	 * Module setup.
	 */
	public function init() {
		$this->name = esc_html__( 'Document Library (FileDeck)', 'filedeck' );
	}

	/**
	 * Builder fields.
	 *
	 * @return array
	 */
	public function get_fields() {
		return array(
			'fdk_layout'   => array(
				'label'   => esc_html__( 'Layout', 'filedeck' ),
				'type'    => 'select',
				'options' => array(
					''        => esc_html__( 'Default', 'filedeck' ),
					'table'   => esc_html__( 'Table', 'filedeck' ),
					'grid'    => esc_html__( 'Grid', 'filedeck' ),
					'folders' => esc_html__( 'Folders', 'filedeck' ),
					'gallery' => esc_html__( 'Gallery', 'filedeck' ),
				),
			),
			'fdk_category' => array(
				'label' => esc_html__( 'Category slug (optional)', 'filedeck' ),
				'type'  => 'text',
			),
			'fdk_scheme'   => array(
				'label'   => esc_html__( 'Colour scheme', 'filedeck' ),
				'type'    => 'select',
				'options' => array(
					''     => esc_html__( 'Light', 'filedeck' ),
					'dark' => esc_html__( 'Dark', 'filedeck' ),
					'auto' => esc_html__( 'Auto (follow device)', 'filedeck' ),
				),
			),
		);
	}

	/**
	 * Render through the shared shortcode pipeline.
	 *
	 * @param array  $attrs       Resolved attrs.
	 * @param string $content     Content (unused).
	 * @param string $render_slug Slug (unused).
	 * @return string
	 */
	public function render( $attrs, $content = null, $render_slug = '' ) {
		unset( $attrs, $content, $render_slug );
		// One map, in FileDeck_Builders — see the note there.
		$values = array();
		foreach ( FileDeck_Builders::LIBRARY_FIELDS as $field ) {
			if ( isset( $this->props[ 'fdk_' . $field ] ) ) {
				$values[ $field ] = $this->props[ 'fdk_' . $field ];
			}
		}
		return FileDeck_Shortcode::render( FileDeck_Builders::atts( $values, FileDeck_Builders::LIBRARY_FIELDS ) );
	}
}

new FileDeck_Divi_Library();
