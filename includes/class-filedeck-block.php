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
				// Standard block supports so the library is styleable from the
				// editor sidebar. Background/text and border radius are mapped
				// onto FileDeck's own design tokens at render time, so they
				// restyle the whole library (rows, header, tints) consistently
				// rather than only the outer wrapper.
				'supports'        => array(
					'color'                => array(
						'background' => true,
						'text'       => true,
						'link'       => false,
						'gradients'  => false,
					),
					'__experimentalBorder' => array(
						'radius'   => true,
						'__experimentalDefaultControls' => array( 'radius' => true ),
					),
					'spacing'              => array(
						'margin' => true,
					),
				),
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

		// Popular / recent documents: the sidebar widgets' compact list as a
		// block, so a "popular downloads" strip can sit on any page (a resource
		// hub, a docs landing page) without a widget area.
		register_block_type(
			'filedeck/popular',
			array(
				'api_version'     => 2,
				'editor_script'   => 'filedeck-block',
				'render_callback' => array( __CLASS__, 'render_popular' ),
				'supports'        => array(
					'spacing' => array( 'margin' => true ),
				),
				'attributes'      => array(
					'orderBy'   => array(
						'type'    => 'string',
						'default' => 'downloads',
					),
					'number'    => array(
						'type'    => 'number',
						'default' => 5,
					),
					'category'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'showCount' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
	}

	/**
	 * Server render for filedeck/popular. Reuses the widget list (same markup,
	 * same FileDeck_Access gate), wrapped for block styling.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_popular( $attributes ) {
		$orderby  = ( isset( $attributes['orderBy'] ) && 'date' === $attributes['orderBy'] ) ? 'date' : 'downloads';
		$instance = array(
			'number'     => isset( $attributes['number'] ) ? (int) $attributes['number'] : 5,
			'category'   => isset( $attributes['category'] ) ? (string) $attributes['category'] : '',
			'show_count' => ! empty( $attributes['showCount'] ),
		);

		ob_start();
		FileDeck_Widgets::render_list( $instance, $orderby );
		$list = trim( (string) ob_get_clean() );

		if ( '' === $list ) {
			// The editor preview (a REST server-side render) should say why the
			// block is blank; the public page should simply render nothing.
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' ) ) {
				return '<p>' . esc_html__( 'No matching documents yet — the list appears once documents exist (and visitors only ever see documents they can access).', 'filedeck' ) . '</p>';
			}
			return '';
		}

		// Block themes render the template before wp_enqueue_scripts, so the
		// style handle may not even be registered yet — flag the existing
		// late-enqueue fallback instead of enqueuing directly, and the eager
		// has_block() path in FileDeck_Assets covers the no-FOUC case.
		FileDeck_Render::$needs_assets = true;

		return '<div class="fdk-popular-block">' . $list . '</div>';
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

		$tokens = self::supports_to_tokens( $attributes );
		if ( '' !== $tokens ) {
			$args['token_style'] = $tokens;
		}

		return FileDeck_Render::render( $args );
	}

	/**
	 * Translate the block's color + border supports into FileDeck design-token
	 * declarations, so editor styling drives the same variables as the settings
	 * and shortcode. Every value is validated (theme preset slug, hex colour,
	 * or a CSS length) before it reaches the style attribute.
	 *
	 * @param array $attributes Block attributes.
	 * @return string CSS custom-property declarations, or '' when none apply.
	 */
	protected static function supports_to_tokens( $attributes ) {
		$style = ( isset( $attributes['style'] ) && is_array( $attributes['style'] ) ) ? $attributes['style'] : array();
		$out   = array();

		// Colour: a theme palette slug (backgroundColor/textColor) becomes a
		// preset var; a custom picker value is a hex under style.color.
		$bg = self::color_value(
			isset( $attributes['backgroundColor'] ) ? $attributes['backgroundColor'] : '',
			isset( $style['color']['background'] ) ? $style['color']['background'] : ''
		);
		if ( '' !== $bg ) {
			$out[] = '--fdk-surface: ' . $bg;
			$out[] = '--fdk-surface-2: color-mix(in srgb, var(--fdk-ink) 5%, ' . $bg . ')';
			$out[] = '--fdk-border: color-mix(in srgb, var(--fdk-ink) 14%, ' . $bg . ')';
		}
		$fg = self::color_value(
			isset( $attributes['textColor'] ) ? $attributes['textColor'] : '',
			isset( $style['color']['text'] ) ? $style['color']['text'] : ''
		);
		if ( '' !== $fg ) {
			$out[] = '--fdk-ink: ' . $fg;
			$out[] = '--fdk-muted: color-mix(in srgb, ' . $fg . ' 60%, var(--fdk-surface))';
		}

		// Border radius: a single length applies to every FileDeck corner token.
		$radius = isset( $style['border']['radius'] ) ? $style['border']['radius'] : '';
		if ( is_string( $radius ) && preg_match( '/^[0-9.]+(px|em|rem|%)$/', $radius ) ) {
			$out[] = '--fdk-radius: ' . $radius;
			$out[] = '--fdk-radius-sm: ' . $radius;
			$out[] = '--fdk-radius-lg: ' . $radius;
		}

		return $out ? implode( '; ', $out ) . ';' : '';
	}

	/**
	 * Resolve a block colour input to a safe CSS value: a palette slug maps to a
	 * theme preset var, a custom value must be a hex colour. Anything else is
	 * dropped.
	 *
	 * @param string $slug   Palette slug (e.g. "primary"), if any.
	 * @param string $custom Custom hex value, if any.
	 * @return string Safe CSS value, or ''.
	 */
	protected static function color_value( $slug, $custom ) {
		if ( is_string( $slug ) && '' !== $slug && preg_match( '/^[a-z0-9-]+$/', $slug ) ) {
			return 'var(--wp--preset--color--' . $slug . ')';
		}
		$hex = sanitize_hex_color( (string) $custom );
		return $hex ? $hex : '';
	}
}
