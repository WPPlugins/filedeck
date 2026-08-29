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
		// Network libraries: render another site's library in place. Free core
		// carries the plumbing but the capability is off until the premium
		// build flips the filter — and it only ever crosses to a blog that
		// exists and runs FileDeck (the switched render fails soft to ''
		// otherwise). Access rules, download routes and signed links all
		// evaluate ON THE TARGET SITE: the rendered URLs point there, and a
		// network's sites share auth salts, so its own gates do the enforcing.
		if ( is_array( $atts ) && ! empty( $atts['site'] ) && is_multisite() && apply_filters( 'filedeck_network_libraries', false ) ) {
			$fdk_site = absint( $atts['site'] );
			unset( $atts['site'] );
			if ( $fdk_site && get_current_blog_id() !== $fdk_site && get_blog_details( $fdk_site ) ) {
				switch_to_blog( $fdk_site );
				$fdk_out = class_exists( 'FileDeck_Post_Type' ) && post_type_exists( FileDeck_Post_Type::POST_TYPE )
					? self::render( $atts )
					: '';
				restore_current_blog();
				return $fdk_out;
			}
		}

		$atts = shortcode_atts(
			array(
				'layout'                => '',
				'period'                => '',
				'show_period_filter'    => '',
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
				'surface_color'         => '',
				'text_color'            => '',
				'color_scheme'          => '',
				'style_preset'          => '',
				'scheme'                => '',
				'preset'                => '',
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
				'empty_link_text'       => '',
				'empty_link_url'        => '',
				'dl_text'               => '',
				'image_lightbox'        => '',
				'wrap'                  => '',
				'height'                => '',
				'filter_position'       => '',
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

		// [filedeck height="600px"] — same setting, shorter name at the call site.
		if ( ! empty( $args['height'] ) ) {
			$args['library_height'] = $args['height'];
		}
		unset( $args['height'] );

		// Short aliases: [filedeck scheme="dark" preset="minimal"].
		if ( ! empty( $args['scheme'] ) ) {
			$args['color_scheme'] = $args['scheme'];
		}
		if ( ! empty( $args['preset'] ) ) {
			$args['style_preset'] = $args['preset'];
		}
		unset( $args['scheme'], $args['preset'] );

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

		// A GET form REPLACES the action URL's query string with its fields,
		// so on plain-permalink sites (?page_id=123) the submit used to land
		// on the homepage instead of the library. Re-emit the target's query
		// args as hidden inputs so they survive the submit.
		$target_query = array();
		$query_string = (string) wp_parse_url( $target, PHP_URL_QUERY );
		if ( '' !== $query_string ) {
			parse_str( $query_string, $target_query );
		}

		ob_start();
		?>
		<form class="fdk-standalone-search" method="get" action="<?php echo esc_url( $target ); ?>">
			<?php foreach ( $target_query as $fdk_key => $fdk_value ) : ?>
				<?php if ( is_scalar( $fdk_value ) && 'filedeck_s' !== $fdk_key ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $fdk_key ); ?>" value="<?php echo esc_attr( (string) $fdk_value ); ?>" />
				<?php endif; ?>
			<?php endforeach; ?>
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

		// Gate and markup both come from the library's own single-document path,
		// so this surface inherits every check (status, expiry, password, access)
		// and every row rewrite (view-only points at the inline view route)
		// instead of keeping a second, drifting copy of them.
		return FileDeck_Render::download_link(
			absint( $atts['id'] ),
			array(
				'link_style' => ( 'text' === $atts['style'] ) ? 'text' : 'button',
				'dl_text'    => (string) $atts['text'],
			)
		);
	}
}
