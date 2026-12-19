<?php
/**
 * Page-builder elements: Bricks, Divi, WPBakery, Avada (Fusion) and Beaver
 * Builder (free core).
 *
 * Both builders render shortcodes perfectly well — these native elements
 * exist for DISCOVERABILITY: a "Document Library" element in the builder's
 * own palette, with its common options as controls, instead of asking the
 * site builder to remember a shortcode. Each renders through the exact same
 * pipeline as the shortcode, so behaviour never forks.
 *
 * Registration is defensive by design: nothing loads unless the builder is
 * present, and every builder API touch is guarded — a builder changing its
 * internals degrades to "no palette element" (the shortcode keeps working),
 * never to a fatal on someone's production site.
 *
 * (Elementor has richer, dedicated widgets elsewhere: the free Library
 * widget and the Pro Document Embed widget.)
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bricks + Divi element registration.
 */
class FileDeck_Builders {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		// Bricks: elements register on its init hook, from a file path.
		add_action( 'init', array( __CLASS__, 'register_bricks' ), 11 );
		// Divi: modules register when the builder announces readiness.
		add_action( 'et_builder_ready', array( __CLASS__, 'register_divi' ) );
		// WPBakery: vc_map() is available once the builder has booted.
		add_action( 'vc_before_init', array( __CLASS__, 'register_wpbakery' ) );
		// Avada / Fusion Builder.
		add_action( 'fusion_builder_before_init', array( __CLASS__, 'register_fusion' ) );
		// Beaver Builder.
		add_action( 'init', array( __CLASS__, 'register_beaver' ), 11 );
	}

	/**
	 * The library attributes every builder element offers.
	 *
	 * ONE map. Six elements across five builders had started to keep six copies
	 * of "which control feeds which shortcode attribute", and a copy that falls
	 * behind is a control that silently stops doing anything.
	 *
	 * @var string[]
	 */
	const LIBRARY_FIELDS = array( 'layout', 'category', 'scheme' );

	/**
	 * The same for the single-document embed element.
	 *
	 * @var string[]
	 */
	const EMBED_FIELDS = array( 'id', 'height', 'width', 'download', 'title' );

	/**
	 * Turn a builder's values into shortcode attributes.
	 *
	 * Values arrive from a builder's own storage, so they are treated as
	 * untrusted: unknown keys are dropped and every value is sanitised.
	 *
	 * @param array    $values Field name => raw value.
	 * @param string[] $fields Allowed field names.
	 * @return array<string,string>
	 */
	public static function atts( $values, $fields ) {
		$atts = array();
		foreach ( (array) $fields as $field ) {
			if ( ! isset( $values[ $field ] ) ) {
				continue;
			}
			$value = is_scalar( $values[ $field ] ) ? sanitize_text_field( (string) $values[ $field ] ) : '';
			if ( '' !== $value ) {
				$atts[ $field ] = $value;
			}
		}
		return $atts;
	}

	/**
	 * Render attributes back into a shortcode attribute string.
	 *
	 * For the builders whose element has no shortcode of its own to delegate
	 * to. Values are already sanitised by atts(); they are escaped again here
	 * because they are about to cross into shortcode-parser syntax.
	 *
	 * @param array<string,string> $atts Attributes.
	 * @return string
	 */
	public static function att_string( $atts ) {
		$out = array();
		foreach ( (array) $atts as $key => $value ) {
			if ( ! preg_match( '/^[a-z_]{1,32}$/', (string) $key ) ) {
				continue;
			}
			$out[] = $key . '="' . esc_attr( (string) $value ) . '"';
		}
		return implode( ' ', $out );
	}

	/**
	 * Register the WPBakery elements, when WPBakery is active.
	 *
	 * Both are shortcode mappings: WPBakery stores the element as our own
	 * shortcode and renders it through the normal pipeline, so there is no
	 * second render path to keep in step.
	 */
	public static function register_wpbakery() {
		if ( ! function_exists( 'vc_map' ) ) {
			return;
		}
		vc_map(
			array(
				'name'     => esc_html__( 'Document Library (FileDeck)', 'filedeck' ),
				'base'     => 'filedeck',
				'category' => 'Content',
				'icon'     => 'icon-wpb-application-icon-large',
				'params'   => array(
					array(
						'type'       => 'dropdown',
						'heading'    => esc_html__( 'Layout', 'filedeck' ),
						'param_name' => 'layout',
						'value'      => array(
							esc_html__( 'Default', 'filedeck' ) => '',
							esc_html__( 'Table', 'filedeck' )   => 'table',
							esc_html__( 'Grid', 'filedeck' )    => 'grid',
							esc_html__( 'Folders', 'filedeck' ) => 'folders',
							esc_html__( 'Gallery', 'filedeck' ) => 'gallery',
						),
					),
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Category slug (optional)', 'filedeck' ),
						'param_name' => 'category',
					),
					array(
						'type'       => 'dropdown',
						'heading'    => esc_html__( 'Colour scheme', 'filedeck' ),
						'param_name' => 'scheme',
						'value'      => array(
							esc_html__( 'Light', 'filedeck' )              => '',
							esc_html__( 'Dark', 'filedeck' )               => 'dark',
							esc_html__( 'Auto (follow device)', 'filedeck' ) => 'auto',
						),
					),
				),
			)
		);
		vc_map(
			array(
				'name'     => esc_html__( 'Document Embed (FileDeck)', 'filedeck' ),
				'base'     => 'filedeck_embed',
				'category' => 'Content',
				'icon'     => 'icon-wpb-application-icon-large',
				'params'   => array(
					array(
						'type'        => 'textfield',
						'heading'     => esc_html__( 'Document ID', 'filedeck' ),
						'param_name'  => 'id',
						'description' => esc_html__( 'The numeric ID of the document to embed.', 'filedeck' ),
					),
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Height (px)', 'filedeck' ),
						'param_name' => 'height',
					),
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Width', 'filedeck' ),
						'param_name' => 'width',
					),
				),
			)
		);
	}

	/**
	 * Register the Avada (Fusion Builder) elements, when Fusion is active.
	 *
	 * Same approach as WPBakery: a shortcode mapping, so the render path stays
	 * the shortcode's.
	 */
	public static function register_fusion() {
		if ( ! function_exists( 'fusion_builder_map' ) ) {
			return;
		}
		fusion_builder_map(
			array(
				'name'      => esc_html__( 'Document Library (FileDeck)', 'filedeck' ),
				'shortcode' => 'filedeck',
				'icon'      => 'fusiona-list',
				'params'    => array(
					array(
						'type'       => 'select',
						'heading'    => esc_html__( 'Layout', 'filedeck' ),
						'param_name' => 'layout',
						'default'    => '',
						'value'      => array(
							''        => esc_html__( 'Default', 'filedeck' ),
							'table'   => esc_html__( 'Table', 'filedeck' ),
							'grid'    => esc_html__( 'Grid', 'filedeck' ),
							'folders' => esc_html__( 'Folders', 'filedeck' ),
							'gallery' => esc_html__( 'Gallery', 'filedeck' ),
						),
					),
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Category slug (optional)', 'filedeck' ),
						'param_name' => 'category',
						'value'      => '',
					),
					array(
						'type'       => 'select',
						'heading'    => esc_html__( 'Colour scheme', 'filedeck' ),
						'param_name' => 'scheme',
						'default'    => '',
						'value'      => array(
							''     => esc_html__( 'Light', 'filedeck' ),
							'dark' => esc_html__( 'Dark', 'filedeck' ),
							'auto' => esc_html__( 'Auto (follow device)', 'filedeck' ),
						),
					),
				),
			)
		);
		fusion_builder_map(
			array(
				'name'      => esc_html__( 'Document Embed (FileDeck)', 'filedeck' ),
				'shortcode' => 'filedeck_embed',
				'icon'      => 'fusiona-file',
				'params'    => array(
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Document ID', 'filedeck' ),
						'param_name' => 'id',
						'value'      => '',
					),
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Height (px)', 'filedeck' ),
						'param_name' => 'height',
						'value'      => '',
					),
					array(
						'type'       => 'textfield',
						'heading'    => esc_html__( 'Width', 'filedeck' ),
						'param_name' => 'width',
						'value'      => '',
					),
				),
			)
		);
	}

	/**
	 * Register the Beaver Builder modules, when Beaver Builder is active.
	 */
	public static function register_beaver() {
		if ( ! class_exists( 'FLBuilder' ) || ! is_callable( array( 'FLBuilder', 'register_module' ) ) ) {
			return;
		}
		require_once FILEDECK_DIR . 'includes/builders/beaver-library.php';
		require_once FILEDECK_DIR . 'includes/builders/beaver-embed.php';
	}

	/**
	 * Register the Bricks elements, when Bricks is active.
	 */
	public static function register_bricks() {
		if ( ! class_exists( '\Bricks\Elements' ) || ! is_callable( array( '\Bricks\Elements', 'register_element' ) ) ) {
			return;
		}
		\Bricks\Elements::register_element( FILEDECK_DIR . 'includes/builders/bricks-library.php' );
		\Bricks\Elements::register_element( FILEDECK_DIR . 'includes/builders/bricks-embed.php' );
	}

	/**
	 * Register the Divi modules, when Divi's builder is active.
	 */
	public static function register_divi() {
		if ( ! class_exists( 'ET_Builder_Module' ) ) {
			return;
		}
		require_once FILEDECK_DIR . 'includes/builders/divi-library.php';
		require_once FILEDECK_DIR . 'includes/builders/divi-embed.php';
	}
}
