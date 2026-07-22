<?php
/**
 * Dynamic Gutenberg block: filedeck/library.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Block registration.
 */
class FileDeck_Block {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the block and its editor script.
	 */
	public static function register() {
		wp_register_script(
			'filedeck-block',
			FILEDECK_URL . 'assets/js/filedeck-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			FILEDECK_VERSION,
			true
		);

		register_block_type(
			'filedeck/library',
			array(
				'api_version'     => 2,
				'editor_script'   => 'filedeck-block',
				'render_callback' => array( __CLASS__, 'render' ),
				'attributes'      => array(
					'layout'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'columns'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'category' => array(
						'type'    => 'string',
						'default' => '',
					),
					'perPage'  => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Server render.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render( $attributes ) {
		$args = array();

		if ( ! empty( $attributes['layout'] ) ) {
			$args['layout'] = $attributes['layout'];
		}
		if ( ! empty( $attributes['columns'] ) ) {
			$args['columns'] = $attributes['columns'];
		}
		if ( ! empty( $attributes['category'] ) ) {
			$args['category'] = $attributes['category'];
		}
		if ( ! empty( $attributes['perPage'] ) ) {
			$args['per_page'] = (int) $attributes['perPage'];
		}

		return FileDeck_Render::render( $args );
	}
}
