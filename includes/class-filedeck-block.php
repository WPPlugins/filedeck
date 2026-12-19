<?php
/**
 * Dynamic Gutenberg blocks: filedeck/library, filedeck/popular,
 * filedeck/search and filedeck/download.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Block registration.
 */
class FileDeck_Block {

	/**
	 * The list modes of filedeck/popular, as FileDeck_Widgets::render_list()
	 * names them: most downloaded, newest added, recently updated, and
	 * related to the page being viewed.
	 */
	const POPULAR_MODES = array( 'downloads', 'date', 'modified', 'related' );

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the blocks and their editor scripts.
	 *
	 * Every FileDeck block is registered from its block.json (includes/blocks/
	 * here, includes/pro/blocks/ for the premium ones, so ops/build-free.sh
	 * strips those with the rest of the Pro tree). The metadata file is what
	 * wordpress.org reads to list a plugin's blocks with their description,
	 * icon and keywords; registered by name alone, the listing showed only a
	 * name and a title. The block names, attributes and editor script handles
	 * are the ones these blocks have always had, so saved content is untouched.
	 *
	 * The editor scripts are registered first and named by HANDLE in
	 * block.json ("editorScript": "filedeck-block"): WordPress 6.4, the
	 * plugin's minimum, resolves a value without the "file:" prefix as an
	 * already-registered handle, and a no-build plugin has no .asset.php for
	 * the "file:" form to read. The editor scripts still pass their own title
	 * and description to registerBlockType(); keep those in step with the
	 * block.json beside them.
	 *
	 * apiVersion stays 2 for every block: 3 declares a block ready for the
	 * iframed editor canvas, and WordPress only iframes the post editor when
	 * every block on the site is version 3 — a switch none of these blocks'
	 * previews have been verified under.
	 */
	public static function register() {
		wp_register_script(
			'filedeck-block',
			FILEDECK_URL . 'assets/js/filedeck-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			FILEDECK_VERSION,
			true
		);
		wp_set_script_translations( 'filedeck-block', 'filedeck', FILEDECK_DIR . 'languages' );

		// Standard block supports (block.json) make the library styleable from
		// the editor sidebar. Background/text and border radius are mapped onto
		// FileDeck's own design tokens at render time, so they restyle the
		// whole library (rows, header, tints) consistently rather than only the
		// outer wrapper. Its `atts` attribute carries every other [filedeck]
		// option, as the library builder writes them (attribute => string).
		register_block_type( FILEDECK_DIR . 'includes/blocks/library', array( 'render_callback' => array( __CLASS__, 'render' ) ) );

		// Popular / recent / related documents: the sidebar widgets' compact
		// list as a block, so a "popular downloads" strip can sit on any page
		// (a resource hub, a docs landing page) without a widget area.
		register_block_type( FILEDECK_DIR . 'includes/blocks/popular', array( 'render_callback' => array( __CLASS__, 'render_popular' ) ) );

		// Document Search: [filedeck_search] as a block, for a header, sidebar
		// or home page. Its own script: the page picker needs wp-api-fetch
		// (and wp-html-entities, to show rendered titles as text).
		wp_register_script(
			'filedeck-search-block',
			FILEDECK_URL . 'assets/js/filedeck-search-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n', 'wp-api-fetch', 'wp-html-entities' ),
			FILEDECK_VERSION,
			true
		);
		wp_set_script_translations( 'filedeck-search-block', 'filedeck', FILEDECK_DIR . 'languages' );
		register_block_type( FILEDECK_DIR . 'includes/blocks/search', array( 'render_callback' => array( __CLASS__, 'render_search' ) ) );

		// Document Download: [filedeck_download] as a block — one document as a
		// button, a text link or a card.
		wp_register_script(
			'filedeck-download-block',
			FILEDECK_URL . 'assets/js/filedeck-download-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n', 'wp-api-fetch', 'wp-html-entities' ),
			FILEDECK_VERSION,
			true
		);
		wp_set_script_translations( 'filedeck-download-block', 'filedeck', FILEDECK_DIR . 'languages' );
		register_block_type( FILEDECK_DIR . 'includes/blocks/download', array( 'render_callback' => array( __CLASS__, 'render_download' ) ) );
	}

	/**
	 * Wrap a dynamic block's markup in the block wrapper, so its block
	 * supports (margin, the Additional CSS class) reach the front end — they
	 * only ever arrive through get_block_wrapper_attributes(). Outside a block
	 * render (a direct call, a test) there is no block to describe, and the
	 * plain class is used.
	 *
	 * @param string $html  Escaped inner markup.
	 * @param string $class The block's own class.
	 * @return string
	 */
	protected static function wrap( $html, $class ) {
		$attrs = '';
		if ( function_exists( 'get_block_wrapper_attributes' ) && class_exists( 'WP_Block_Supports' ) && null !== WP_Block_Supports::$block_to_render ) {
			$attrs = get_block_wrapper_attributes( array( 'class' => $class ) );
		}
		if ( '' === $attrs ) {
			$attrs = 'class="' . esc_attr( $class ) . '"';
		}
		return '<div ' . $attrs . '>' . $html . '</div>';
	}

	/**
	 * Server render for filedeck/search: [filedeck_search] with the block's
	 * settings. A chosen page wins over a typed address; with neither, the
	 * shortcode finds the library page itself.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_search( $attributes ) {
		$atts = array();
		if ( ! empty( $attributes['placeholder'] ) ) {
			$atts['placeholder'] = (string) $attributes['placeholder'];
		}
		if ( ! empty( $attributes['buttonText'] ) ) {
			$atts['button_text'] = (string) $attributes['buttonText'];
		}
		if ( ! empty( $attributes['targetPage'] ) ) {
			$atts['target'] = (string) absint( $attributes['targetPage'] );
		} elseif ( ! empty( $attributes['target'] ) ) {
			$atts['target'] = (string) $attributes['target'];
		}

		$html = FileDeck_Shortcode::render_search( $atts );
		// '' = no library page to send a search to. The editor's preview
		// explains that (filedeck-search-block.js); the page shows nothing.
		return '' === $html ? '' : self::wrap( $html, 'fdk-search-block' );
	}

	/**
	 * Server render for filedeck/download. Straight through
	 * [filedeck_download], so the block refuses exactly what the shortcode
	 * refuses: an unpublished or fileless document renders nothing, and one
	 * this visitor cannot open renders the same padlock.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_download( $attributes ) {
		$id = isset( $attributes['id'] ) ? absint( $attributes['id'] ) : 0;
		if ( ! $id ) {
			return '';
		}
		$atts = array(
			'id'    => $id,
			'style' => ( isset( $attributes['appearance'] ) && in_array( $attributes['appearance'], array( 'button', 'card', 'text' ), true ) ) ? $attributes['appearance'] : 'button',
		);
		if ( ! empty( $attributes['text'] ) ) {
			$atts['text'] = (string) $attributes['text'];
		}

		$html = FileDeck_Shortcode::render_download( $atts );
		return '' === $html ? '' : self::wrap( $html, 'fdk-download-block' );
	}

	/**
	 * Server render for filedeck/popular. Reuses the widget list (same markup,
	 * same FileDeck_Access gate), wrapped for block styling. "Related" lists
	 * documents sharing a category, then a tag, with the page being viewed
	 * (FileDeck_Related) and renders nothing where there is nothing to relate to.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_popular( $attributes ) {
		// Whitelisted: anything else falls back to downloads, never into WP_Query.
		$orderby  = ( isset( $attributes['orderBy'] ) && in_array( $attributes['orderBy'], self::POPULAR_MODES, true ) ) ? $attributes['orderBy'] : 'downloads';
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
			// Related is the exception: an empty related list in the editor
			// usually means "nothing to relate to here", which the editor
			// script says itself (filedeck-block.js).
			if ( 'related' !== $orderby && defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' ) ) {
				return '<p>' . esc_html__( 'No matching documents yet — the list appears once documents exist (and visitors only ever see documents they can access).', 'filedeck' ) . '</p>';
			}
			return '';
		}

		// Block themes render the template before wp_enqueue_scripts, so the
		// style handle may not even be registered yet — flag the existing
		// late-enqueue fallback instead of enqueuing directly, and the eager
		// has_block() path in FileDeck_Assets covers the no-FOUC case.
		FileDeck_Render::$needs_assets = true;

		return self::wrap( $list, 'fdk-popular-block' );
	}

	/**
	 * Server render.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render( $attributes ) {
		FileDeck_Telemetry::note_library_shown();
		// The four settings the block's sidebar used to edit directly, then
		// everything the library builder wrote. Both go through the shortcode's
		// own whitelist: the block and [filedeck] are one thing written two
		// ways, and render-only keys (token_style, embed) never come from here.
		$atts = array();
		if ( ! empty( $attributes['layout'] ) ) {
			$atts['layout'] = (string) $attributes['layout'];
		}
		if ( ! empty( $attributes['columns'] ) ) {
			$atts['columns'] = (string) $attributes['columns'];
		}
		if ( ! empty( $attributes['category'] ) ) {
			$atts['category'] = (string) $attributes['category'];
		}
		if ( ! empty( $attributes['perPage'] ) ) {
			$atts['per_page'] = (string) (int) $attributes['perPage'];
		}
		if ( isset( $attributes['atts'] ) && is_array( $attributes['atts'] ) ) {
			foreach ( $attributes['atts'] as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$atts[ (string) $key ] = (string) $value;
				}
			}
		}
		$args = FileDeck_Shortcode::args( $atts );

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
			$out[] = '--fdk-muted: color-mix(in srgb, ' . $fg . ' 70%, var(--fdk-surface))';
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
