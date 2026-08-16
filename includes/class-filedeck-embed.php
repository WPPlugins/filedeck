<?php
/**
 * Inline document embed: [filedeck_embed] shortcode + filedeck/embed block +
 * the Elementor "Document Embed" widget. Renders a single document as a
 * persistent in-page viewer (as opposed to the click-to-open preview
 * lightbox), reusing FileDeck_Render::render_embed so access rules,
 * signed-URL handling and the viewer-engine choice match every other surface.
 *
 * Free core since 2.60.0 (previously a Pro module): the free build embeds
 * PDFs, images and Google Docs/Sheets/Slides/Drive links. The premium build
 * widens the type set (Office, audio, video) through the same
 * filedeck_previewable filter that governs the preview lightbox — no licence
 * check lives here.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Inline document embed.
 */
class FileDeck_Embed {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_shortcode( 'filedeck_embed', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		// Elementor "Document Embed" widget (registers only when Elementor is
		// active — the hook never fires otherwise). The "FileDeck Library"
		// widget registers separately (FileDeck_Elementor).
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_elementor_widget' ) );
	}

	/**
	 * Register the Elementor "Document Embed" widget. Fires on Elementor's
	 * widget-register hook, so \Elementor\Widget_Base is available.
	 *
	 * @param object $widgets_manager Elementor widgets manager.
	 */
	public static function register_elementor_widget( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}
		require_once __DIR__ . '/elementor/class-filedeck-embed-elementor.php';
		if ( class_exists( 'FileDeck_Embed_Elementor_Widget' ) ) {
			$widgets_manager->register( new FileDeck_Embed_Elementor_Widget() );
		}
		// The "FileDeck PDF Viewer" alias — same widget, named for what
		// Elementor's finder is actually asked for. Deliberately the only one.
		require_once __DIR__ . '/elementor/class-filedeck-pdf-viewer-elementor.php';
		if ( class_exists( 'FileDeck_PDF_Viewer_Elementor_Widget' ) ) {
			$widgets_manager->register( new FileDeck_PDF_Viewer_Elementor_Widget() );
		}
	}

	/**
	 * Document choices for the Elementor widget's searchable (Select2) picker,
	 * keyed by document ID. Kept here (not on the Elementor Widget_Base subclass)
	 * so it is unit-testable without Elementor loaded. Titles are suffixed with
	 * the file type for disambiguation. Capped for editor performance — the
	 * ceiling is filterable, and a saved widget referencing a document beyond the
	 * cap still renders on the front end (the value is just its ID).
	 *
	 * @return array<int,string> id => label.
	 */
	public static function document_options() {
		/**
		 * Max documents listed in the Elementor embed picker. Realistic libraries
		 * sit well under this; raise it for very large ones.
		 *
		 * @param int $limit Default 500.
		 */
		$limit = (int) apply_filters( 'filedeck_elementor_embed_max_options', 500 );
		$limit = max( 1, $limit );

		$ids = get_posts(
			array(
				'post_type'              => FileDeck_Post_Type::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => $limit,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);

		$options = array();
		foreach ( $ids as $pid ) {
			$type            = strtoupper( (string) get_post_meta( $pid, '_filedeck_file_type', true ) );
			$title           = get_the_title( $pid );
			$options[ $pid ] = '' !== $type ? $title . ' (' . $type . ')' : $title;
		}
		return $options;
	}

	/**
	 * Register the dynamic (server-rendered) block and its editor script.
	 */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'filedeck-embed-block',
			FILEDECK_URL . 'assets/js/filedeck-embed-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n', 'wp-api-fetch' ),
			FILEDECK_VERSION,
			true
		);
		wp_localize_script(
			'filedeck-embed-block',
			'filedeckEmbed',
			array(
				'searchUrl' => rest_url( 'filedeck/v1/palette' ),
			)
		);

		register_block_type(
			'filedeck/embed',
			array(
				'api_version'     => 2,
				'editor_script'   => 'filedeck-embed-block',
				'render_callback' => array( __CLASS__, 'render' ),
				'attributes'      => array(
					'id'         => array(
						'type'    => 'number',
						'default' => 0,
					),
					'title'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'height'     => array(
						'type'    => 'number',
						'default' => 600,
					),
					'width'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'engine'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'mode'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'download'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'fullscreen' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'showTitle'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Render the embed.
	 *
	 * Accepts both shortcode attributes ([filedeck_embed id="12" height="600"
	 * width="80%" engine="google" download="1" fullscreen="0" title="1"]) and
	 * block attributes (id, height, width, engine, download, fullscreen,
	 * showTitle).
	 *
	 * @param array $atts Shortcode/block attributes.
	 * @return string
	 */
	public static function render( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'id'         => 0,
				'height'     => 600,
				'width'      => '',
				'engine'     => '',
				'mode'       => '',
				'download'   => false,
				'fullscreen' => true,
				'title'      => '',
				// Block passes showTitle; the shortcode uses title="1".
				'showTitle'  => false,
			),
			is_array( $atts ) ? $atts : array(),
			'filedeck_embed'
		);

		$id = (int) $atts['id'];
		if ( $id <= 0 ) {
			return '';
		}

		// The block sends showTitle (bool); the shortcode sends title="1"/"true".
		$show_title = ! empty( $atts['showTitle'] )
			|| in_array( strtolower( (string) $atts['title'] ), array( '1', 'true', 'yes', 'on' ), true );

		return FileDeck_Render::render_embed(
			$id,
			array(
				'height'     => (int) $atts['height'],
				'width'      => (string) $atts['width'],
				'engine'     => (string) $atts['engine'],
				'mode'       => (string) $atts['mode'],
				'download'   => self::att_on( $atts['download'] ),
				'fullscreen' => self::att_on( $atts['fullscreen'] ),
				'title'      => $show_title,
			)
		);
	}

	/**
	 * Interpret a mixed shortcode/block attribute as a boolean switch.
	 *
	 * The block sends real booleans; the shortcode sends strings ("0", "false",
	 * "no", "off" are off — anything else present is on).
	 *
	 * @param mixed $value Attribute value.
	 * @return bool
	 */
	public static function att_on( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return ! in_array( strtolower( trim( (string) $value ) ), array( '', '0', 'false', 'no', 'off' ), true );
	}
}
