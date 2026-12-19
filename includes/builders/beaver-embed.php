<?php
/**
 * Beaver Builder module: Document Embed.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FLBuilderModule' ) ) {
	return;
}

/**
 * Document Embed module.
 */
class FileDeck_Beaver_Embed extends FLBuilderModule {

	/**
	 * Module registration.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'name'        => __( 'Document Embed (FileDeck)', 'filedeck' ),
				'description' => __( 'Embed one document as an inline viewer.', 'filedeck' ),
				'group'       => __( 'FileDeck', 'filedeck' ),
				'category'    => __( 'Content', 'filedeck' ),
				'dir'         => FILEDECK_DIR . 'includes/builders/beaver-embed/',
				'url'         => FILEDECK_URL . 'includes/builders/beaver-embed/',
				'partial_refresh' => true,
			)
		);
	}

	/**
	 * The rendered embed.
	 *
	 * An embed without a document id renders nothing rather than falling back
	 * to some other document.
	 *
	 * @return string
	 */
	public function fdk_render() {
		$atts = FileDeck_Builders::atts( (array) $this->settings, FileDeck_Builders::EMBED_FIELDS );
		if ( empty( $atts['id'] ) ) {
			return '';
		}
		return do_shortcode( '[filedeck_embed ' . FileDeck_Builders::att_string( $atts ) . ']' );
	}
}

FLBuilder::register_module(
	'FileDeck_Beaver_Embed',
	array(
		'general' => array(
			'title'    => __( 'Embed', 'filedeck' ),
			'sections' => array(
				'general' => array(
					'title'  => '',
					'fields' => array(
						'id'     => array(
							'type'        => 'text',
							'label'       => __( 'Document ID', 'filedeck' ),
							'description' => __( 'The numeric ID of the document to embed.', 'filedeck' ),
						),
						'height' => array(
							'type'  => 'text',
							'label' => __( 'Height (px)', 'filedeck' ),
						),
						'width'  => array(
							'type'  => 'text',
							'label' => __( 'Width', 'filedeck' ),
						),
					),
				),
			),
		),
	)
);
