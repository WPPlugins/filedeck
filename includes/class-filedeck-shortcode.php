<?php
/**
 * [filedeck] and [filedeck_search] shortcodes.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shortcode handlers.
 */
class FileDeck_Shortcode {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_shortcode( 'filedeck', array( __CLASS__, 'render' ) );
		add_shortcode( 'filedeck_search', array( __CLASS__, 'render_search' ) );
		add_shortcode( 'filedeck_login', array( __CLASS__, 'render_login' ) );
		add_shortcode( 'filedeck_download', array( __CLASS__, 'render_download' ) );
	}

	/**
	 * Render the library shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		$atts = shortcode_atts(
			array(
				'layout'                => '',
				'columns'               => '',
				'category'              => '',
				'tag'                   => '',
				'include'               => '',
				'exclude'               => '', // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- shortcode attribute default, not a query argument.
				'status'                => '',
				'limit'                 => '',
				'per_page'              => '',
				'sort_by'               => '',
				'sort_order'            => '',
				'link_style'            => '',
				'accent_color'          => '',
				'empty_message'         => '',
				'pagination_mode'       => '',
				'enable_preview'        => '',
				'enable_multi_download' => '',
				'search_on_click'       => '',
				'hide_protected'        => '',
				'new_tab'               => '',
				'show_page_length'      => '',
				'folders_open'          => '',
				'grid_columns'          => '',
				'title_link'            => '',
				'filename_link'         => '',
				'empty_filtered_message' => '',
				'dl_text'               => '',
				'image_lightbox'        => '',
				'wrap'                  => '',
				'scroll_offset'         => '',
			),
			$atts,
			'filedeck'
		);

		// Drop empty values so settings defaults apply.
		$args = array_filter(
			$atts,
			function ( $v ) {
				return '' !== $v && null !== $v;
			}
		);

		// On a FileDeck category/tag archive, an unscoped [filedeck] shows only
		// that term's documents — this is what the archive templates rely on.
		if ( empty( $args['category'] ) && empty( $args['tag'] ) && empty( $args['include'] ) ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				if ( FileDeck_Post_Type::TAX_CAT === $term->taxonomy ) {
					$args['category'] = $term->slug;
				} elseif ( FileDeck_Post_Type::TAX_TAG === $term->taxonomy ) {
					$args['tag'] = $term->slug;
				}
			}
		}

		return FileDeck_Render::render( $args );
	}

	/**
	 * Standalone search box that points at the main library page.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_search( $atts ) {
		$atts = shortcode_atts(
			array(
				'placeholder' => __( 'Search documents…', 'filedeck' ),
				'target'      => '',
			),
			$atts,
			'filedeck_search'
		);

		$target = $atts['target'] ? esc_url( $atts['target'] ) : get_permalink( (int) get_option( 'filedeck_library_page_id' ) );
		if ( ! $target ) {
			return '';
		}

		ob_start();
		?>
		<form class="fdk-standalone-search" method="get" action="<?php echo esc_url( $target ); ?>">
			<input type="search" name="filedeck_s" placeholder="<?php echo esc_attr( $atts['placeholder'] ); ?>"
				aria-label="<?php echo esc_attr( $atts['placeholder'] ); ?>" />
			<button type="submit" class="fdk-dl-button"><?php esc_html_e( 'Search', 'filedeck' ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Login form for restricted libraries; shows account state when logged in.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_login( $atts ) {
		$atts = shortcode_atts(
			array(
				'redirect' => '',
			),
			$atts,
			'filedeck_login'
		);

		$redirect = $atts['redirect'] ? esc_url_raw( $atts['redirect'] ) : get_permalink();

		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return '<p class="fdk-login-status">'
				. esc_html( sprintf( /* translators: %s display name */ __( 'Logged in as %s.', 'filedeck' ), $user->display_name ) )
				. ' <a href="' . esc_url( wp_logout_url( $redirect ) ) . '">' . esc_html__( 'Log out', 'filedeck' ) . '</a></p>';
		}

		return '<div class="fdk-login-form">' . wp_login_form(
			array(
				'echo'     => false,
				'redirect' => $redirect,
			)
		) . '</div>';
	}

	/**
	 * Standalone download button for a single document.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_download( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'    => 0,
				'style' => 'button',
				'text'  => __( 'Download', 'filedeck' ),
			),
			$atts,
			'filedeck_download'
		);

		$post_id = absint( $atts['id'] );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return '';
		}
		if ( ! FileDeck_Access::can_view( $post_id ) || post_password_required( $post ) ) {
			return '<span class="fdk-lock" title="' . esc_attr__( 'Restricted', 'filedeck' ) . '">&#128274;</span>';
		}

		$file_id      = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
		$external_url = (string) get_post_meta( $post_id, '_filedeck_external_url', true );
		if ( ! $file_id && ! $external_url ) {
			return '';
		}

		FileDeck_Render::$needs_assets = true;

		$class = ( 'text' === $atts['style'] ) ? 'fdk-dl fdk-dl-text' : 'fdk-dl fdk-dl-button';

		return sprintf(
			'<a class="%s" href="%s" data-doc="%s">%s</a>',
			esc_attr( $class ),
			esc_url( rest_url( 'filedeck/v1/download/' . $post_id ) ),
			esc_attr( (string) $post_id ),
			esc_html( $atts['text'] )
		);
	}
}
