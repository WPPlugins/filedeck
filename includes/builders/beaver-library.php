<?php
/**
 * Beaver Builder module: Document Library.
 *
 * Renders through FileDeck_Shortcode::render() like every other builder
 * element, so behaviour cannot fork from the shortcode.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FLBuilderModule' ) ) {
	return;
}

/**
 * Document Library module.
 */
class FileDeck_Beaver_Library extends FLBuilderModule {

	/**
	 * Module registration.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'name'        => __( 'Document Library (FileDeck)', 'filedeck' ),
				'description' => __( 'A searchable, filterable document library.', 'filedeck' ),
				'group'       => __( 'FileDeck', 'filedeck' ),
				'category'    => __( 'Content', 'filedeck' ),
				'dir'         => FILEDECK_DIR . 'includes/builders/beaver-library/',
				'url'         => FILEDECK_URL . 'includes/builders/beaver-library/',
				'partial_refresh' => true,
			)
		);
	}

	/**
	 * The rendered library.
	 *
	 * @return string
	 */
	public function fdk_render() {
		return FileDeck_Shortcode::render(
			FileDeck_Builders::atts( (array) $this->settings, FileDeck_Builders::LIBRARY_FIELDS )
		);
	}
}

FLBuilder::register_module(
	'FileDeck_Beaver_Library',
	array(
		'general' => array(
			'title'    => __( 'Library', 'filedeck' ),
			'sections' => array(
				'general' => array(
					'title'  => '',
					'fields' => array(
						'layout'   => array(
							'type'    => 'select',
							'label'   => __( 'Layout', 'filedeck' ),
							'default' => '',
							'options' => array(
								''        => __( 'Default', 'filedeck' ),
								'table'   => __( 'Table', 'filedeck' ),
								'grid'    => __( 'Grid', 'filedeck' ),
								'folders' => __( 'Folders', 'filedeck' ),
								'gallery' => __( 'Gallery', 'filedeck' ),
							),
						),
						'category' => array(
							'type'  => 'text',
							'label' => __( 'Category slug (optional)', 'filedeck' ),
						),
						'scheme'   => array(
							'type'    => 'select',
							'label'   => __( 'Colour scheme', 'filedeck' ),
							'default' => '',
							'options' => array(
								''     => __( 'Light', 'filedeck' ),
								'dark' => __( 'Dark', 'filedeck' ),
								'auto' => __( 'Auto (follow device)', 'filedeck' ),
							),
						),
					),
				),
			),
		),
	)
);
