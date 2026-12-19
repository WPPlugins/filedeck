<?php
/**
 * [filedeck], [filedeck_search], [filedeck_login] and [filedeck_download]
 * shortcodes.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shortcode handlers.
 */
class FileDeck_Shortcode {

	/**
	 * Transient caching the page a target-less search box falls back to (see
	 * guess_library_page()): a page ID, or 0 for "none found".
	 */
	const LIBRARY_GUESS = 'filedeck_library_page_guess';

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_shortcode( 'filedeck', array( __CLASS__, 'render' ) );
		add_shortcode( 'filedeck_search', array( __CLASS__, 'render_search' ) );
		add_shortcode( 'filedeck_login', array( __CLASS__, 'render_login' ) );
		add_shortcode( 'filedeck_download', array( __CLASS__, 'render_download' ) );
		// A page gaining or losing a library changes the guess.
		add_action( 'save_post_page', array( __CLASS__, 'forget_library_guess' ) );
	}

	/**
	 * Drop the cached library-page guess.
	 */
	public static function forget_library_guess() {
		delete_transient( self::LIBRARY_GUESS );
	}

	/**
	 * Render the library shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		FileDeck_Telemetry::note_library_shown();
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

		$args = self::args( $atts );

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
	 * The renderer arguments a set of [filedeck] attributes stands for:
	 * whitelisted to the shortcode's own attributes (so render-only keys such
	 * as token_style, embed or origin can never arrive this way), empty values
	 * dropped so settings defaults apply, and aliases resolved. Shared by the
	 * shortcode and the library block, which are the same thing written two ways.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return array
	 */
	public static function args( $atts ) {
		$atts = shortcode_atts(
			array(
				'layout'                => '',
				'period'                => '',
				'show_period_filter'    => '',
				'year'                  => '',
				'show_search'           => '',
				'show_category_filter'  => '',
				'show_tag_filter'       => '',
				'show_year_filter'      => '',
				'show_type_filter'      => '',
				'show_author_filter'    => '',
				'group_by'              => '',
				'sign_in'               => '',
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
				'corners'               => '',
				'spacing'               => '',
				'lines'                 => '',
				'shadow'                => '',
				'font'                  => '',
				'scheme'                => '',
				'preset'                => '',
				'empty_message'         => '',
				'pagination_mode'       => '',
				'enable_preview'        => '',
				'enable_share'          => '',
				'enable_multi_download' => '',
				'search_on_click'       => '',
				'hide_protected'        => '',
				'new_tab'               => '',
				'show_page_length'      => '',
				'folders_open'          => '',
				'folder_nav'            => '',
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
				'stable_columns'        => '',
				'stable_height'         => '',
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

		return $args;
	}

	/**
	 * Standalone search box that sends visitors to a library page with their
	 * search applied (the library reads filedeck_s from the address).
	 *
	 * Attributes: placeholder, button_text, and target — a page ID or an
	 * address. Without a target the box finds the library page itself (see
	 * search_target()).
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_search( $atts ) {
		$atts = shortcode_atts(
			array(
				'placeholder' => __( 'Search documents…', 'filedeck' ),
				'target'      => '',
				'button_text' => '',
			),
			$atts,
			'filedeck_search'
		);

		$target = self::search_target( (string) $atts['target'] );
		if ( '' === $target ) {
			return '';
		}

		// The placeholder doubles as the field's accessible name, so an empty
		// one (placeholder="") falls back to the default rather than leaving
		// a screen reader an unnamed search field.
		$placeholder = '' !== trim( (string) $atts['placeholder'] ) ? (string) $atts['placeholder'] : __( 'Search documents…', 'filedeck' );
		$button      = '' !== trim( (string) $atts['button_text'] ) ? (string) $atts['button_text'] : __( 'Search', 'filedeck' );

		// A GET form REPLACES the action URL's query string with its fields,
		// so on plain-permalink sites (?page_id=123) the submit used to land
		// on the homepage instead of the library. Re-emit the target's query
		// args as hidden inputs so they survive the submit.
		$target_query = array();
		$query_string = (string) wp_parse_url( $target, PHP_URL_QUERY );
		if ( '' !== $query_string ) {
			parse_str( $query_string, $target_query );
		}

		// The box is styled by the library's stylesheet, which a page holding
		// only this box (a home page hero, a header) would never load: flag the
		// late enqueue the library itself uses when it renders outside the content.
		FileDeck_Render::$needs_assets = true;

		ob_start();
		?>
		<form class="fdk-standalone-search"<?php echo FileDeck_Render::surface_attrs(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in surface_attrs(). ?> method="get" action="<?php echo esc_url( $target ); ?>">
			<?php foreach ( $target_query as $fdk_key => $fdk_value ) : ?>
				<?php if ( is_scalar( $fdk_value ) && 'filedeck_s' !== $fdk_key ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $fdk_key ); ?>" value="<?php echo esc_attr( (string) $fdk_value ); ?>" />
				<?php endif; ?>
			<?php endforeach; ?>
			<input type="search" name="filedeck_s" placeholder="<?php echo esc_attr( $placeholder ); ?>"
				aria-label="<?php echo esc_attr( $placeholder ); ?>" />
			<button type="submit" class="fdk-dl-button"><?php echo esc_html( $button ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Where a search box sends its search.
	 *
	 * A target that is a number is a page ID: the box follows the page if its
	 * address changes, and a page that is no longer published falls through to
	 * the automatic choice instead of sending searches to a 404. Any other
	 * target is an address, used as written. Without one: the starter library
	 * page (or the page that superseded it), and failing that, the first
	 * published page that holds a library.
	 *
	 * @param string $target The target attribute.
	 * @return string URL (raw — escape on output), or '' when there is nowhere to send it.
	 */
	public static function search_target( $target = '' ) {
		$target = trim( (string) $target );
		$is_id  = (bool) preg_match( '/^\d+$/', $target );
		if ( '' !== $target && ! $is_id ) {
			return (string) esc_url_raw( $target );
		}
		if ( $is_id ) {
			$page = get_post( (int) $target );
			if ( $page && 'publish' === $page->post_status ) {
				return (string) get_permalink( $page );
			}
		}

		$url = FileDeck_Starter_Page::library_url();
		if ( '' !== $url ) {
			return $url;
		}
		$page_id = self::guess_library_page();
		return $page_id ? (string) get_permalink( $page_id ) : '';
	}

	/**
	 * The first published page (oldest first) whose content holds a library —
	 * the block or the [filedeck] shortcode — for a site with no starter page
	 * to point a search box at (deleted, or never created). Cached for a day,
	 * and dropped whenever a page is saved.
	 *
	 * @return int Page ID, or 0.
	 */
	public static function guess_library_page() {
		$cached = get_transient( self::LIBRARY_GUESS );
		if ( false === $cached ) {
			global $wpdb;
			// One scan of the published pages' bodies, at most once a day, and
			// only on a site with no starter library page to point at.
			$cached = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient right below.
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC LIMIT 1",
					'page',
					'publish',
					'%' . $wpdb->esc_like( '<!-- wp:filedeck/library' ) . '%',
					'%' . $wpdb->esc_like( '[filedeck]' ) . '%',
					'%' . $wpdb->esc_like( '[filedeck ' ) . '%'
				)
			);
			set_transient( self::LIBRARY_GUESS, $cached, DAY_IN_SECONDS );
		}
		$page_id = (int) $cached;
		return ( $page_id && 'publish' === get_post_status( $page_id ) ) ? $page_id : 0;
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

		// Styled by the library's stylesheet, like the search box: a page holding
		// only this form needs it once there is a look to show. A site without
		// one keeps the plain form it always had.
		$look = FileDeck_Render::surface_attrs();
		if ( '' !== $look ) {
			FileDeck_Render::$needs_assets = true;
		}

		return '<div class="fdk-login-form"' . $look . '>' . wp_login_form(
			array(
				'echo'     => false,
				'redirect' => $redirect,
			)
		) . '</div>';
	}

	/**
	 * Standalone download link for a single document: style="button" (the
	 * default), "text" (a plain link) or "card" (the title, file type and
	 * size beside the button).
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
		// instead of keeping a second, drifting copy of them. The card is drawn
		// there too, for the same reason.
		return FileDeck_Render::download_link(
			absint( $atts['id'] ),
			array(
				'link_style' => ( 'text' === $atts['style'] ) ? 'text' : 'button',
				'dl_text'    => (string) $atts['text'],
				'card'       => 'card' === $atts['style'],
			)
		);
	}
}
