<?php
/**
 * Renders document libraries: table, grid, and folder layouts.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Frontend renderer shared by the shortcode and block.
 */
class FileDeck_Render {

	const INLINE_INDEX_LIMIT = 500;

	/**
	 * Ceiling on how many documents a single server-mode search will match.
	 * Applied to metadata and content matches alike (they used to cap at 2000
	 * and 500 respectively, so content matches vanished first). Both caps land
	 * before access filtering, so the visible count can be lower again.
	 *
	 * Past this the result set is truncated and `truncated` is reported, rather
	 * than the total silently understating the match count. Raise via
	 * `filedeck_server_search_limit` — the cost is a larger post__in.
	 */
	const SERVER_SEARCH_LIMIT = 2000;

	/**
	 * The look options drawn from the stylesheet's token sets (look_attrs()).
	 */
	const LOOK_SETS = array(
		'corners' => array( 'square', 'slight', 'round' ),
		'spacing' => array( 'compact', 'spacious' ),
		'lines'   => array( 'none', 'strong' ),
		'shadow'  => array( 'none', 'raised' ),
	);

	/**
	 * Every layout the renderer accepts. Anything else falls back to `table`.
	 *
	 * @var string[]
	 */
	const LAYOUTS = array( 'table', 'grid', 'gallery', 'folders' );

	/**
	 * Layouts that render cards rather than table rows. They share the card
	 * markup, the `--fdk-grid-cols` sizing hook and the `.fdk-cards` container
	 * the front-end script appends fragments into; `gallery` differs only in
	 * emphasis (thumbnail-forward tiles), not in structure.
	 *
	 * @var string[]
	 */
	const CARD_LAYOUTS = array( 'grid', 'gallery' );

	/**
	 * Whether a layout renders cards.
	 *
	 * @param string $layout Layout key.
	 * @return bool
	 */
	public static function is_cards( $layout ) {
		return in_array( $layout, self::CARD_LAYOUTS, true );
	}

	/**
	 * Display args that may round-trip through the signed server-mode context
	 * token. STRICT whitelist: $args is settings-merged and settings can carry
	 * values that must never be embedded in page markup. Only keys that affect
	 * the query or row markup belong here.
	 *
	 * @var string[]
	 */
	const CTX_KEYS = array(
		'layout',
		'columns',
		'category',
		'tag',
		'include',
		'exclude',
		'status',
		'limit',
		'per_page',
		'sort_by',
		'sort_order',
		'hide_protected',
		'title_link',
		'filename_link',
		'link_style',
		'new_tab',
		'enable_preview',
		'enable_share',
		'enable_multi_download',
		'lead_capture',
		'search_on_click',
		'dl_text',
		'image_lightbox',
		// Date pins from the shortcode ([filedeck period="30"], year="2025"):
		// signed into the token so a server-mode fetch keeps them.
		'period',
		'year',
		// Whether the library shows the file-type and author filters. They
		// change no row, but they decide which counts a fragment carries:
		// without them a server-mode fetch could not know to recount those
		// two filters, and their numbers would freeze at page load.
		'show_type_filter',
		'show_author_filter',
		// Embed context (FileDeck_Publish): 'embed' forces the anonymous,
		// chrome-free render; 'origin' is the destination site the snippet was
		// generated for (drives frame-ancestors + attribution). Both are only
		// ever set by the Publish snippet generator — their presence in the
		// SIGNED token is what makes an embed render unforgeable.
		'embed',
		'origin',
	);

	/**
	 * Columns the server-mode fragment endpoint can ORDER BY. Filename and
	 * author are DOM-sortable in inline mode but have no queryable order
	 * (filename is derived from the attachment; author would sort by ID, not
	 * display name), so they are not sortable in server mode.
	 *
	 * @var string[]
	 */
	const SERVER_SORTABLE = array( 'title', 'date', 'modified', 'id', 'size', 'downloads', 'views', 'type', 'reference' );

	/**
	 * Values one filter may carry in a single request (see slug_list()).
	 */
	const MAX_FILTER_VALUES = 50;

	/**
	 * Columns that may take part in one sort (see sort_stack()).
	 */
	const MAX_SORTS = 3;

	/**
	 * Documents above which server-mode term counts are not computed. The
	 * count query materialises the scoped ID set, so it has to have a ceiling;
	 * past it the controls simply show no numbers. Filterable via
	 * `filedeck_term_count_limit`.
	 */
	const TERM_COUNT_LIMIT = 3000;

	/**
	 * Whether frontend assets are needed on this page.
	 *
	 * @var bool
	 */
	public static $needs_assets = false;

	/**
	 * The wp_rest nonce a library hands its own requests while something renders
	 * it under another user's identity, or null to mint one for the current
	 * user. The client portal's preview sets it to the MANAGER's nonce: it
	 * renders as the client, but the browser's cookie is the manager's, and a
	 * nonce minted for the client is refused against that cookie. The library
	 * then retried anonymously and dropped every client-area document from
	 * search inside documents.
	 *
	 * @var string|null
	 */
	public static $rest_nonce = null;

	/**
	 * The wp_rest nonce for a library's own requests (search, zip, terms, lead
	 * capture, server mode). Only call it for a signed-in visitor.
	 *
	 * @return string
	 */
	public static function rest_nonce() {
		return null !== self::$rest_nonce ? (string) self::$rest_nonce : wp_create_nonce( 'wp_rest' );
	}

	/**
	 * The look's token sets, as data attributes on the library: the colour
	 * scheme, the style preset and the finer sets. All of them live in the
	 * stylesheet; here we just flag which to apply. Named values only;
	 * 'default' sets nothing.
	 *
	 * @param array $args Display args or settings.
	 * @return string Attributes, escaped, each with a trailing space.
	 */
	public static function look_attrs( $args ) {
		$out = '';
		if ( isset( $args['color_scheme'] ) && in_array( $args['color_scheme'], array( 'dark', 'auto' ), true ) ) {
			$out .= 'data-scheme="' . esc_attr( $args['color_scheme'] ) . '" ';
		}
		if ( isset( $args['style_preset'] ) && in_array( $args['style_preset'], array( 'match-theme', 'minimal', 'bordered', 'compact' ), true ) ) {
			$out .= 'data-preset="' . esc_attr( $args['style_preset'] ) . '" ';
		}
		foreach ( self::LOOK_SETS as $key => $allowed ) {
			if ( isset( $args[ $key ] ) && in_array( $args[ $key ], $allowed, true ) ) {
				$out .= 'data-' . $key . '="' . esc_attr( $args[ $key ] ) . '" ';
			}
		}
		return $out;
	}

	/**
	 * The look's colours and font as --fdk-* declarations. The tints, hairlines
	 * and muted text derive from the colours, so a single colour re-skins
	 * everything consistently.
	 *
	 * @param array $args Display args or settings.
	 * @return string[] Declarations, each ending in a semicolon.
	 */
	public static function look_tokens( $args ) {
		$styles = array();
		$accent = ! empty( $args['accent_color'] ) ? sanitize_hex_color( $args['accent_color'] ) : '';
		if ( $accent ) {
			$styles[] = '--fdk-accent: ' . $accent . ';';
			if ( self::is_pale( $accent ) ) {
				$styles[] = '--fdk-accent-contrast: #0f172a;';
			}
		}
		$surface = ! empty( $args['surface_color'] ) ? sanitize_hex_color( $args['surface_color'] ) : '';
		if ( $surface ) {
			$styles[] = '--fdk-surface: ' . $surface . ';';
			$styles[] = '--fdk-surface-2: color-mix(in srgb, var(--fdk-ink) 5%, ' . $surface . ');';
			$styles[] = '--fdk-border: color-mix(in srgb, var(--fdk-ink) 14%, ' . $surface . ');';
		}
		$text_color = ! empty( $args['text_color'] ) ? sanitize_hex_color( $args['text_color'] ) : '';
		if ( $text_color ) {
			$styles[] = '--fdk-ink: ' . $text_color . ';';
			$styles[] = '--fdk-muted: color-mix(in srgb, ' . $text_color . ' 70%, var(--fdk-surface));';
		}
		$font = self::font_stack( isset( $args['font'] ) ? $args['font'] : '' );
		if ( '' !== $font ) {
			$styles[] = '--fdk-font: ' . $font . ';';
		}
		// Pre-validated --fdk-* declarations from the block's color/border
		// supports (built + escaped in FileDeck_Block::supports_to_tokens). Last,
		// so this block's own sidebar choices beat the site's look.
		if ( ! empty( $args['token_style'] ) && is_string( $args['token_style'] ) ) {
			$styles[] = $args['token_style'];
		}
		return $styles;
	}

	/**
	 * Whether white text fails on this colour, so a filled button needs dark
	 * text instead. The theme's palette is offered as swatches, and a dark scheme
	 * all but asks for a bright accent. 3:1, not 4.5:1: a mid-tone green or blue
	 * that has always carried white keeps it.
	 *
	 * @param string $hex A sanitized hex colour.
	 * @return bool
	 */
	protected static function is_pale( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$lum = 0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$c    = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
			$lum += $weight * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
		}
		return 1.05 / ( $lum + 0.05 ) < 3;
	}

	/**
	 * The look, for a surface that renders outside a library: the document
	 * page's download block, the download card, the viewer, the forms. Each is
	 * a token root of its own, so it never inherits a library's look and has to
	 * be told.
	 *
	 * Nothing at all on a site that has not chosen a look, which keeps the markup
	 * it always had. data-look joins the surface to the stylesheet's token sets.
	 *
	 * @param array|null $args  Display args; the site's settings by default.
	 * @param string     $style Declarations the surface needs anyway, kept in the same style attribute.
	 * @return string Attributes, escaped, with a leading space, or ''.
	 */
	public static function surface_attrs( $args = null, $style = '' ) {
		$args = null === $args ? FileDeck_Settings::get() : $args;
		// Match my theme's contrast guard is in the library's script, which a page
		// holding only this surface would otherwise never load.
		if ( isset( $args['style_preset'] ) && 'match-theme' === $args['style_preset'] ) {
			self::$needs_assets = true;
		}
		$data   = trim( self::look_attrs( $args ) );
		$tokens = implode( ' ', self::look_tokens( $args ) );
		$out    = ( '' !== $data || '' !== $tokens ) ? trim( ' data-look="1" ' . $data ) : '';
		$out    = '' === $out ? '' : ' ' . $out;
		$style  = trim( $style . ' ' . $tokens );
		return '' === $style ? $out : $out . ' style="' . esc_attr( $style ) . '"';
	}

	/**
	 * The CSS font stack a `font` value stands for, or '' for the theme's font.
	 * A theme font keeps a fallback, so changing theme cannot leave a library
	 * in a browser default.
	 *
	 * @param string $font A `font` value.
	 * @return string
	 */
	public static function font_stack( $font ) {
		$stacks = array(
			'system' => 'system-ui, -apple-system, \'Segoe UI\', Roboto, sans-serif',
			'serif'  => 'Georgia, \'Times New Roman\', serif',
			'mono'   => 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
		);
		$font   = (string) $font;
		if ( isset( $stacks[ $font ] ) ) {
			return $stacks[ $font ];
		}
		if ( preg_match( '/^preset:([a-z0-9-]+)$/', $font, $m ) ) {
			return 'var(--wp--preset--font-family--' . $m[1] . ', inherit)';
		}
		return '';
	}

	/**
	 * Render a library from args.
	 *
	 * @param array $args Display args.
	 * @return string HTML.
	 */
	public static function render( $args = array() ) {
		$settings = FileDeck_Settings::get();
		$args     = wp_parse_args( $args, $settings );

		// Embed context renders as an anonymous visitor no matter who asks:
		// cross-site iframes cannot carry our auth/unlock cookies reliably, so
		// gated documents are excluded outright instead of rendered locked.
		if ( ! empty( $args['embed'] ) ) {
			$args['hide_protected'] = '1';
		}

		$columns = self::parse_columns( $args['columns'] );

		self::$needs_assets = true;

		$uid      = 'fdk-' . wp_generate_uuid4();
		$per_page = max( 1, (int) $args['per_page'] );
		$layout   = in_array( $args['layout'], self::LAYOUTS, true ) ? $args['layout'] : 'table';

		$args['layout'] = $layout;

		// Server mode: past the threshold the library stops rendering every row
		// into the page (a 5,000-doc library would ship megabytes of HTML and
		// thousands of DOM nodes). Page 1 still renders server-side; search,
		// filters, sorting and pagination fetch rows from filedeck/v1/library.
		// Engages automatically — no setting. Folders layout is exempt: it
		// groups the whole library by category by design.
		$server    = false;
		$total     = 0;
		$threshold = (int) apply_filters( 'filedeck_server_mode_threshold', self::INLINE_INDEX_LIMIT, $args );
		// group_by="category": one library, sectioned by category with a
		// heading per section — the pattern four of the first five Elementor
		// customers built by hand as six or seven stacked widgets. Like the
		// folders layout it renders the whole library at once (a section per
		// category cannot be paged), so it is exempt from server mode too.
		// group_by="year" does the same with a section per year, and
		// group_by="meeting" with a section per meeting (FileDeck_Meetings).
		$group_by = ( 'folders' !== $layout && isset( $args['group_by'] ) && in_array( $args['group_by'], array( 'category', 'year', 'meeting' ), true ) ) ? $args['group_by'] : '';
		$grouped  = '' !== $group_by;
		if ( 'folders' !== $layout && ! $grouped && $threshold > 0 ) {
			$server = self::doc_count_exceeds( $args, $threshold );
		}

		$server_facets = array();
		$server_terms  = null;
		if ( $server ) {
			FileDeck_Post_Type::ensure_search_blobs();
			$fragment = self::fragment_query(
				$args,
				$columns,
				array(
					'page'     => 1,
					'per_page' => $per_page,
				)
			);
			$docs          = $fragment['docs'];
			$total         = $fragment['total'];
			$server_facets = isset( $fragment['facets'] ) ? $fragment['facets'] : array();
			// USED, not discarded. Server mode does not fetch a fragment until
			// the visitor touches something, so without this the counts would
			// never appear at all on an untouched large library — and the work
			// to compute them would have been thrown away on every page view.
			$server_terms  = isset( $fragment['terms'] ) ? $fragment['terms'] : null;
		} else {
			$docs = self::query_docs( $args, $columns );
			// Set by the builder's preview alone, which is the only caller that
			// can: this is not a shortcode attribute.
			if ( ! $docs && ! empty( $args['stand_ins'] ) ) {
				$docs = FileDeck_Sample_Content::stand_ins();
			}
			// Every document is on the page here, so a descriptive column that
			// is empty for all of them can go. An empty Summary and Categories
			// cost a new library on the default theme its Download button: 832px
			// of table in a 645px column.
			$columns = self::drop_empty_columns( $columns, $docs );
		}

		// Basic preview (PDF + images) is free; Office/audio/video preview,
		// zip and lead capture are Pro (see previewable()).
		$features = array(
			'preview'  => ! empty( $args['enable_preview'] ),
			'share'    => apply_filters( 'filedeck_supports_share', false ) && class_exists( 'FileDeck_Share' ) && FileDeck_Share::active( $args ),
			'zip'      => apply_filters( 'filedeck_supports_zip', false ) && ! empty( $args['enable_multi_download'] ) && class_exists( 'ZipArchive' ),
			'leads'    => apply_filters( 'filedeck_supports_leads', false ) && ! empty( $args['lead_capture'] ),
			// Infinite scroll KEEPS the button: it is the keyboard/AT affordance
			// and the fallback wherever IntersectionObserver is unavailable, so
			// the two modes share one code path and differ only in what clicks it.
			'loadmore' => in_array( $args['pagination_mode'], array( 'loadmore', 'infinite' ), true ),
			'infinite' => ( 'infinite' === $args['pagination_mode'] ),
			'clickcat' => ! empty( $args['search_on_click'] ),
			'server'   => $server,
			'lightbox' => ! empty( $args['image_lightbox'] ) && in_array( 'image', $columns, true ),
		);

		// Where the filter controls go. TABLE ONLY: the folders layout renders
		// one table per folder, so a heading row there would print a full set
		// of filters inside every folder — several DOM copies of one control,
		// which is exactly the desync this mount point is supposed to avoid
		// (only the first copy is ever bound). Every other layout has no
		// headings at all. Both fall back to the bar rather than rendering no
		// filters.
		$filter_pos = isset( $args['filter_position'] ) ? (string) $args['filter_position'] : 'above';
		// A grouped table is several tables, like folders — same rule.
		if ( 'headings' === $filter_pos && ( 'table' !== $layout || $grouped ) ) {
			$filter_pos = 'above';
		}
		$features['filter_row'] = array();

		ob_start();

		// Unlock form when an explicitly requested category is locked. Never in
		// embed context: the unlock cookie is third-party inside a cross-site
		// iframe, so the form could not work — the category's documents are
		// already excluded by the anonymous query exclusions.
		if ( ! empty( $args['category'] ) && empty( $args['embed'] ) ) {
			foreach ( explode( ',', (string) $args['category'] ) as $slug ) {
				$term = get_term_by( 'slug', sanitize_title( $slug ), FileDeck_Post_Type::TAX_CAT );
				if ( $term && ! is_wp_error( $term ) && ! FileDeck_Access::category_unlocked( $term->term_id ) ) {
					echo FileDeck_Access::unlock_form( $term, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					return (string) ob_get_clean();
				}
			}
		}

		$styles = self::look_tokens( $args );

		$grid_columns = ! empty( $args['grid_columns'] ) ? min( 6, max( 1, (int) $args['grid_columns'] ) ) : 0;
		if ( $grid_columns && self::is_cards( $layout ) ) {
			$styles[] = '--fdk-grid-cols: ' . $grid_columns . ';';
		}
		// scroll-margin makes the pagination scrollIntoView land below a sticky
		// theme header (the JS needs no offset arithmetic of its own).
		$scroll_offset = isset( $args['scroll_offset'] ) ? absint( $args['scroll_offset'] ) : 0;
		if ( $scroll_offset ) {
			$styles[] = 'scroll-margin-top: ' . $scroll_offset . 'px;';
		}

		// Fixed-height library: the results scroll, the controls stay put. The
		// value is whitelisted to <number><unit> on the way in (see
		// FileDeck_Settings::sanitize_css_length) because it lands in a style
		// attribute; an unrecognised one arrives here as ''.
		$height = isset( $args['library_height'] ) ? trim( (string) $args['library_height'] ) : '';
		if ( '' !== $height && ! preg_match( '/^\d+(\.\d+)?(px|rem|em|vh|%)$/', $height ) ) {
			$height = '';
		}
		if ( '' !== $height ) {
			$styles[] = '--fdk-library-height: ' . $height . ';';
		}

		$classes = 'filedeck';
		if ( isset( $args['wrap'] ) && ! wp_validate_boolean( $args['wrap'] ) ) {
			$classes .= ' fdk-nowrap';
		}

		// Stable layout while searching (table layout; filedeck.js lockShape()).
		// Column widths hold by default — stable_columns="0" opts out; holding
		// the library's height too is opt-in, stable_height="1", because a
		// 25-row box around a 2-result search is not what every site wants.
		$stable_cols   = ! ( isset( $args['stable_columns'] ) && ! wp_validate_boolean( $args['stable_columns'] ) );
		$stable_height = isset( $args['stable_height'] ) && wp_validate_boolean( $args['stable_height'] );

		$empty_filtered = ! empty( $args['empty_filtered_message'] )
			? $args['empty_filtered_message']
			: ( ! empty( $args['empty_message'] ) ? $args['empty_message'] : __( 'No documents match your search.', 'filedeck' ) );
		?>
		<div class="<?php echo esc_attr( $classes ); ?>" id="<?php echo esc_attr( $uid ); ?>"
			<?php echo self::look_attrs( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in look_attrs(). ?>
			data-per-page="<?php echo esc_attr( (string) $per_page ); ?>"
			data-layout="<?php echo esc_attr( $layout ); ?>"
			<?php if ( ! $stable_cols ) : ?>data-stable-cols="0" <?php endif; ?>
			<?php if ( $stable_height ) : ?>data-stable-height="1" <?php endif; ?>
			<?php if ( $grouped ) : ?>data-group-by="<?php echo esc_attr( $group_by ); ?>" <?php endif; ?>
			data-fdk-ga="<?php echo esc_attr( ( apply_filters( 'filedeck_supports_ga_events', false ) && ! empty( FileDeck_Settings::get()['ga_events'] ) ) ? '1' : '0' ); ?>"
			data-hovercard="<?php echo esc_attr( ! empty( FileDeck_Settings::get()['enable_hovercard'] ) ? '1' : '0' ); ?>"
			data-copy-link="<?php echo esc_attr( ! empty( FileDeck_Settings::get()['enable_copy_link'] ) ? '1' : '0' ); ?>"
			data-loadmore="<?php echo esc_attr( $features['loadmore'] ? '1' : '0' ); ?>"
			data-infinite="<?php echo esc_attr( $features['infinite'] ? '1' : '0' ); ?>"
			data-leads="<?php echo esc_attr( $features['leads'] ? '1' : '0' ); ?>"
			<?php // Only advertise an endpoint the build actually registers — the free edition strips both routes, and data-search-url below is gated the same way. The JS reads these only from handlers that need the Pro UI (the zip button, the lead form), neither of which renders here. ?>
			<?php if ( class_exists( 'FileDeck_Zip' ) ) : ?>
				data-zip-url="<?php echo esc_url( rest_url( 'filedeck/v1/zip' ) ); ?>"
			<?php endif; ?>
			<?php if ( class_exists( 'FileDeck_Leads' ) ) : ?>
				data-lead-url="<?php echo esc_url( rest_url( 'filedeck/v1/lead' ) ); ?>"
			<?php endif; ?>
			<?php
			/**
			 * Extra data attributes on the library root, as key => value.
			 * Keys are emitted as data-<key>; Pro modules use this rather than
			 * free core growing an attribute per feature.
			 *
			 * @param array $data Attribute map.
			 * @param array $args Display args.
			 */
			foreach ( (array) apply_filters( 'filedeck_library_data', array(), $args ) as $fdk_k => $fdk_v ) {
				printf( ' data-%s="%s"', esc_attr( sanitize_key( $fdk_k ) ), esc_attr( (string) $fdk_v ) );
			}
			?>
			<?php if ( $server ) : ?>
				data-server="1"
				data-total="<?php echo esc_attr( (string) $total ); ?>"
				data-library-url="<?php echo esc_url( rest_url( 'filedeck/v1/library' ) ); ?>"
				data-ctx="<?php echo esc_attr( self::ctx_token( $args ) ); ?>"
			<?php endif; ?>
			<?php
			// The library's own requests (lead capture, terms, zip, search, server
			// mode) are fetch() calls to REST routes, and core runs a cookie
			// request that carries no nonce as user 0 — so without this they
			// refused, or quietly left out, the restricted documents a signed-in
			// member may have. filedeck.js drops a nonce the server rejects (a
			// page kept open or cached past its life) and asks again without it.
			if ( is_user_logged_in() && empty( $args['embed'] ) ) : // Never in embed context: the nonce is per-user material in a cacheable body, and embed fragment fetches must run anonymous anyway.
				?>
				data-rest-nonce="<?php echo esc_attr( self::rest_nonce() ); ?>"
			<?php endif; ?>
			<?php if ( class_exists( 'FileDeck_Search' ) && ! $server ) : // In server mode content + semantic search run inside filedeck/v1/library (semantic: not yet — see fragment_query). ?>
				data-search-url="<?php echo esc_url( rest_url( 'filedeck/v1/search' ) ); ?>"
				<?php if ( class_exists( 'FileDeck_Embeddings' ) && FileDeck_Embeddings::is_enabled() ) : ?>
					data-semantic-url="<?php echo esc_url( rest_url( 'filedeck/v1/semantic' ) ); ?>"
				<?php endif; ?>
			<?php endif; ?>
			data-empty-filtered="<?php echo esc_attr( $empty_filtered ); ?>"
			data-count-one="<?php echo esc_attr( __( '1 document', 'filedeck' ) ); ?>"
			data-count-all="<?php echo esc_attr( /* translators: %d: document count */ __( '%d documents', 'filedeck' ) ); ?>"
			data-count-some="<?php echo esc_attr( /* translators: 1: visible count, 2: total count */ __( '%1$s of %2$s', 'filedeck' ) ); ?>"
			<?php if ( $styles ) : ?>
				style="<?php echo esc_attr( implode( ' ', $styles ) ); ?>"
			<?php endif; ?>>

			<?php
			// Admins get a heads-up when the library is still showing sample
			// documents — the wp-admin notice never reaches a page-builder-first
			// user. INSIDE the .filedeck wrapper (its styles are
			// ancestor-scoped); never in embed context, never for non-admins.
			if ( empty( $args['embed'] ) ) {
				echo FileDeck_Sample_Content::front_notice( $docs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in front_notice().
			}
			?>

			<div class="fdk-controls">
				<?php
				// Off means hidden, not gone, here and for the category and tag
				// filters: a link can still carry a search into this library, and
				// the script needs the control to show it in the "Filtered by" bar
				// and take it off again.
				?>
				<span class="fdk-search-field"<?php echo self::shows( $args, 'show_search' ) ? '' : ' hidden'; ?>>
					<svg class="fdk-search-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
					<input type="search" class="fdk-search"
						placeholder="<?php esc_attr_e( 'Search documents…', 'filedeck' ); ?>"
						aria-label="<?php esc_attr_e( 'Search documents', 'filedeck' ); ?>" />
					<span class="fdk-search-spin" aria-hidden="true"></span>
				</span>
				<?php
				// Filter controls are BUILT here and PLACED by filter_position:
				// either in this bar or in a row under the table headings. Never
				// both — two copies of one control means two DOM nodes the
				// client would have to keep in sync, and a desynced filter is a
				// library that lies about what it is showing.
				$filter_html = self::build_filters( $docs, $args, $server, $server_facets, $server_terms );
				if ( 'headings' === $filter_pos ) {
					// A filter can only sit under a column that is actually
					// displayed. Any whose column is not shown STAYS IN THIS BAR
					// rather than vanishing — turning on heading filters must
					// never silently remove a filter the library had.
					foreach ( $filter_html as $fdk_col => $fdk_filter ) {
						if ( in_array( $fdk_col, $columns, true ) ) {
							$features['filter_row'][ $fdk_col ] = $fdk_filter;
						} else {
							echo $fdk_filter; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in render_multi().
						}
					}
				} else {
					foreach ( $filter_html as $fdk_filter ) {
						echo $fdk_filter; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in render_multi().
					}
				}
				?>
				<?php if ( ! empty( $args['show_page_length'] ) && 'folders' !== $layout && ! $grouped ) : // Neither paginates. ?>
					<select class="fdk-page-length" aria-label="<?php esc_attr_e( 'Documents per page', 'filedeck' ); ?>">
						<?php foreach ( array( 10, 25, 50, 100 ) as $len ) : ?>
							<option value="<?php echo esc_attr( (string) $len ); ?>" <?php selected( $per_page, $len ); ?>>
								<?php echo esc_html( sprintf( /* translators: %d documents per page */ __( 'Show %d', 'filedeck' ), $len ) ); ?>
							</option>
						<?php endforeach; ?>
						<?php if ( ! $server ) : // "Show all" on a past-threshold library is the payload server mode exists to prevent. ?>
							<option value="-1"><?php esc_html_e( 'Show all', 'filedeck' ); ?></option>
						<?php endif; ?>
					</select>
				<?php endif; ?>
				<span class="fdk-count" aria-live="polite"></span>
			</div>

			<?php
			// Active filters. Client-rendered, like the filters themselves: the
			// controls carry no form and never have, so a server-rendered chip
			// would describe a state the no-JS page cannot actually be in.
			// aria-live is OFF here on purpose — .fdk-count below is already
			// polite, and announcing both double-speaks every single change.
			?>
			<div class="fdk-active" hidden aria-live="off">
				<span class="fdk-active-label"><?php esc_html_e( 'Filtered by', 'filedeck' ); ?></span>
				<span class="fdk-active-chips"
					data-remove="<?php echo esc_attr( /* translators: %s: filter value */ __( 'Remove filter: %s', 'filedeck' ) ); ?>"></span>
				<button type="button" class="fdk-active-clear"><?php esc_html_e( 'Clear all', 'filedeck' ); ?></button>
			</div>

			<?php if ( $features['zip'] ) : ?>
				<div class="fdk-bulkbar" hidden>
					<span class="fdk-bulk-count"></span>
					<button type="button" class="fdk-dl-button fdk-zip-btn" data-error-label="<?php esc_attr_e( 'Download failed — try again', 'filedeck' ); ?>"><?php esc_html_e( 'Download selected as zip', 'filedeck' ); ?></button>
				</div>
			<?php endif; ?>

			<?php self::sign_in_notice( $docs, $args ); ?>

			<div class="fdk-scroll<?php echo esc_attr( '' !== $height ? ' fdk-scroll-fixed' : '' ); ?>">
				<?php
				if ( $grouped ) {
					self::render_grouped( $docs, $columns, $args, $features );
				} elseif ( self::is_cards( $layout ) ) {
					self::render_grid( $docs, $columns, $args, $features );
				} elseif ( 'folders' === $layout ) {
					self::render_folders( $docs, $columns, $args, $features );
				} else {
					self::render_table( $docs, $columns, $args, $features );
				}

				/**
				 * A library has finished rendering its rows.
				 *
				 * Fired once per rendered library. The premium seen/new markers
				 * use it to decide whether this request counts as the visitor
				 * "looking" — stamping on every request instead would make the
				 * last-looked timestamp always equal now, and nothing would ever
				 * be new.
				 *
				 * @param array $docs Rendered rows.
				 * @param array $args Display args.
				 */
				do_action( 'filedeck_library_rendered', $docs, $args );
				?>
				<?php // Infinite scroll watches THIS, not the button, and roots the observer on .fdk-scroll — inside a fixed-height library the viewport never intersects anything, so a viewport-rooted observer would simply never fire while every isolated test still passed. ?>
				<div class="fdk-scroll-end" aria-hidden="true"></div>
			</div>

			<nav class="fdk-pagination" aria-label="<?php esc_attr_e( 'Document library pagination', 'filedeck' ); ?>"></nav>

			<?php
			// A page may render more than one library, so every id here is
			// namespaced with the per-instance $uid — duplicate ids would break
			// both aria-labelledby and the input labels wherever two libraries
			// share a page.
			//
			// Deliberately NO aria-modal="true" on these dialogs: it tells
			// assistive tech that everything outside the dialog is inert, and
			// assets/js/filedeck.js does not deliver that — it sets initial
			// focus and closes on Escape, but never contains Tab (WCAG SC
			// 2.1.2), never marks the rest of the page inert/aria-hidden, and
			// closeModals() does not return focus to the trigger. role="dialog"
			// plus an accessible name is what we can honestly assert. Add the
			// attribute only in the same change that adds the focus trap.
			?>
			<?php if ( $features['leads'] ) : ?>
				<div class="fdk-modal fdk-lead-modal" role="dialog" aria-labelledby="<?php echo esc_attr( $uid . '-lead-title' ); ?>" hidden>
					<div class="fdk-modal-box">
						<button type="button" class="fdk-modal-close" aria-label="<?php esc_attr_e( 'Close', 'filedeck' ); ?>">&times;</button>
						<h3 id="<?php echo esc_attr( $uid . '-lead-title' ); ?>"><?php esc_html_e( 'Enter your details to download', 'filedeck' ); ?></h3>
						<form class="fdk-lead-form">
							<input type="text" name="name" id="<?php echo esc_attr( $uid . '-lead-name' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'filedeck' ); ?>" autocomplete="name" placeholder="<?php esc_attr_e( 'Name', 'filedeck' ); ?>" required />
							<input type="email" name="email" id="<?php echo esc_attr( $uid . '-lead-email' ); ?>" aria-label="<?php esc_attr_e( 'Email', 'filedeck' ); ?>" autocomplete="email" placeholder="<?php esc_attr_e( 'Email', 'filedeck' ); ?>" required />
							<button type="submit" class="fdk-dl-button"><?php esc_html_e( 'Download', 'filedeck' ); ?></button>
							<div class="fdk-lead-msg" aria-live="polite" hidden></div>
						</form>
					</div>
				</div>
			<?php endif; ?>

			<?php
			/**
			 * Extra dialogs a library may need (Pro gates print theirs here).
			 *
			 * @param array $args     Display args.
			 * @param array $features Feature flags.
			 */
			do_action( 'filedeck_library_modals', $args, $features );
			?>

			<?php // The free featured-image lightbox reuses the preview modal shell. ?>
			<?php if ( $features['preview'] || $features['lightbox'] ) : ?>
				<?php // No heading to point aria-labelledby at — the body is injected by the JS — so the dialog carries its own name. See the note above on why aria-modal is absent. ?>
				<div class="fdk-modal fdk-preview-modal" role="dialog" aria-label="<?php esc_attr_e( 'Document preview', 'filedeck' ); ?>" hidden>
					<div class="fdk-modal-box fdk-modal-wide">
						<button type="button" class="fdk-modal-close" aria-label="<?php esc_attr_e( 'Close', 'filedeck' ); ?>">&times;</button>
						<div class="fdk-preview-body"></div>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( count( $docs ) <= self::INLINE_INDEX_LIMIT ) : ?>
				<?php echo wp_get_inline_script_tag( (string) wp_json_encode( self::index_data( $docs ), JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/json', 'class' => 'fdk-index' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON data island built by wp_get_inline_script_tag(). ?>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Query documents applying include/exclude/expiry/access rules.
	 *
	 * @param array $args    Display args.
	 * @param array $columns Column keys that will be rendered.
	 * @return array Doc data rows.
	 */
	protected static function query_docs( $args, $columns = array() ) {
		$query = new WP_Query( self::build_query_args( $args ) );
		return self::docs_from_query( $query, $args, $columns );
	}

	/**
	 * Resolve the shortcode's `status` attribute to a safe post_status.
	 *
	 * `status` used to be passed through sanitize_key() with no whitelist and no
	 * `perm` argument. WP_Query folds protected statuses into the query with NO
	 * capability check when `perm` is empty (the read_private_posts branch is
	 * only reached for perm=readable), so `[filedeck status="draft"]` on a
	 * published page rendered every document draft — including other authors' —
	 * to anonymous visitors, with full content when the `content` column was on.
	 *
	 * Non-public statuses now require the capability that governs them — and
	 * being allowed to ask for drafts is not being allowed to read everyone's.
	 * Every Contributor holds edit_posts, and this used to hand them the status
	 * outright: [filedeck status="draft" columns="content"] in a post they
	 * previewed listed every author's unpublished documents with the excerpt,
	 * the full body, the filename and a preview button carrying the file's
	 * public URL. WordPress shows a contributor the titles of other people's
	 * drafts in the admin list and never their content. The status is still
	 * returned here; build_query_args() narrows WHOSE documents come back with
	 * `perm`, and docs_from_query() drops any unpublished row this user could
	 * not open in WordPress itself.
	 *
	 * @param array $args Display args.
	 * @return string
	 */
	protected static function query_status( $args ) {
		$status = ! empty( $args['status'] ) ? sanitize_key( $args['status'] ) : 'publish';

		// Embed context is anonymous whoever asks (see render()), so it never
		// lists anything unpublished — not even inside an editor's browser.
		if ( 'publish' === $status || ! empty( $args['embed'] ) ) {
			return 'publish';
		}

		// The document type's own capabilities: the same names WP_Query's
		// `perm` checks, so "may ask for this status" and "whose come back"
		// are decided by one set of capabilities.
		$type = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		if ( ! $type ) {
			return 'publish';
		}

		if ( 'private' === $status ) {
			return current_user_can( $type->cap->read_private_posts ) ? 'private' : 'publish';
		}
		// draft / pending / future and anything else: editing capability required.
		if ( in_array( $status, array( 'draft', 'pending', 'future' ), true ) && current_user_can( $type->cap->edit_posts ) ) {
			return $status;
		}
		return 'publish';
	}

	/**
	 * Assemble the WP_Query args for a library (shared by the inline all-rows
	 * render, the server-mode page render, and the filedeck/v1/library fragments).
	 *
	 * @param array $args Display args.
	 * @return array WP_Query args.
	 */
	protected static function build_query_args( $args ) {
		$fdk_period = isset( $args['period'] ) ? absint( $args['period'] ) : 0;
		$fdk_status = self::query_status( $args );

		$query_args = array(
			'post_type'      => FileDeck_Post_Type::POST_TYPE,
			'post_status'    => $fdk_status,
			'posts_per_page' => ! empty( $args['limit'] ) ? (int) $args['limit'] : -1,
			'orderby'        => in_array( $args['sort_by'], array( 'title', 'date', 'modified', 'menu_order' ), true ) ? $args['sort_by'] : 'title',
			'order'          => ( 'desc' === strtolower( (string) $args['sort_order'] ) ) ? 'DESC' : 'ASC',
			'no_found_rows'  => true,
			// UNCONDITIONAL, unlike every other access exclusion here.
			// Restricted documents normally still render, as a padlock row, and
			// only hide_protected removes them — that is deliberate, because a
			// locked row is an invitation to log in. A 'users' document is the
			// one case where the row itself is the disclosure: in a client
			// portal it would tell every client the names of every other
			// client's files. So it leaves the query for anyone not assigned to
			// it, whatever hide_protected says. Embed context resolves this to
			// user 0 and drops all of them.
			// Managers are exempt, mirroring FileDeck_Access::can_view() and
			// visitor_query_exclusions(). Without this an administrator could
			// not see a document they had assigned to someone else in ANY
			// library — while readme.txt, the changelog and the metabox all
			// promise they can. The owner of the site must be able to audit
			// what they have handed out.
			//
			// Taken from FileDeck_Access::assigned_clause() rather than written
			// out here: this line and visitor_query_exclusions() are two
			// expressions of one rule, and when groups were added the copy that
			// lived here did not learn about them — a group member could open a
			// document that this query swore did not exist.
			FileDeck_Query::VAR => FileDeck_Access::assigned_clause(),
		);

		// WHOSE unpublished documents (see query_status()). 'editable' is
		// WordPress's own rule for drafts, pending and scheduled posts: without
		// edit_others_posts, WP_Query writes the status clause as "post_author
		// = me AND post_status = …", so an author or contributor gets their own
		// and an editor gets everyone's. 'readable' re-asserts
		// read_private_posts for private in the same place. Only ever beside a
		// single non-public status, and never beside 'publish': 'editable'
		// narrows EVERY status in the clause to the current author, publish
		// included, so on a list that held publish too it would quietly drop
		// everyone else's published documents from the library.
		if ( 'publish' !== $fdk_status ) {
			$query_args['perm'] = ( 'private' === $fdk_status ) ? 'readable' : 'editable';
		}

		if ( $fdk_period > 0 ) {
			// Published within the last N days. 'after' with a relative string is
			// WP's own parser, so this stays correct across DST and timezones
			// rather than doing date arithmetic here.
			$query_args['date_query'] = array(
				array(
					'after'     => $fdk_period . ' days ago',
					'inclusive' => true,
				),
			);
		}

		// [filedeck year="2025"]: a library pinned to one year's documents.
		$fdk_year = isset( $args['year'] ) ? absint( $args['year'] ) : 0;
		if ( $fdk_year >= 1970 && $fdk_year <= 2100 ) {
			$query_args['date_query'][] = array( 'year' => $fdk_year );
		}

		$tax_query = array();
		if ( ! empty( $args['category'] ) ) {
			$tax_query[] = array(
				'taxonomy' => FileDeck_Post_Type::TAX_CAT,
				'field'    => 'slug',
				'terms'    => array_map( 'sanitize_title', explode( ',', (string) $args['category'] ) ),
			);
		}
		if ( ! empty( $args['tag'] ) ) {
			$tax_query[] = array(
				'taxonomy' => FileDeck_Post_Type::TAX_TAG,
				'field'    => 'slug',
				'terms'    => array_map( 'sanitize_title', explode( ',', (string) $args['tag'] ) ),
			);
		}
		// group_by="meeting": a page of meetings lists only what is filed
		// under one. Narrowed here, not at render, so the count, the filters
		// and the empty state all describe the documents actually shown.
		// It is the one group_by that narrows the query, which is why it is a
		// per-library choice and never the site-wide default: as a default it
		// would empty every library that inherits the settings (a client's
		// area, a portal, a page's attached documents).
		if ( isset( $args['group_by'] ) && 'meeting' === $args['group_by'] && ( ! isset( $args['layout'] ) || 'folders' !== $args['layout'] ) ) {
			$tax_query[] = array(
				'taxonomy' => FileDeck_Meetings::TAX,
				'operator' => 'EXISTS',
			);
		}
		if ( $tax_query ) {
			$query_args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}

		if ( ! empty( $args['include'] ) ) {
			$query_args['post__in'] = array_map( 'absint', explode( ',', (string) $args['include'] ) );
		}
		if ( ! empty( $args['exclude'] ) ) {
			$query_args['post__not_in'] = array_map( 'absint', explode( ',', (string) $args['exclude'] ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- small, user-supplied exclude list on a paginated library.
		}

		// Exclude expired documents, and documents with neither a file nor an
		// external link (a fileless document renders as an empty, un-clickable
		// row — hide it from libraries until it has something to download).
		//
		// Correlated subqueries, not a meta_query: as OR'd meta clauses these
		// cost the database (meta rows per document)^(clauses) intermediate rows
		// over the WHOLE library to return one page. See FileDeck_Query.
		$query_args = FileDeck_Query::add(
			$query_args,
			array(
				'unexpired' => true,
				'has_file'  => true,
			)
		);

		// Sample documents are for whoever is building the library, never for
		// its visitors. Three of the first forty customer sites had "Employee
		// Handbook" live on a public downloads page — one of them for a month,
		// in an insulator manufacturer's main navigation — because an admin
		// banner is easy to walk past and the samples look like content.
		// Editors still see them (badged) so the layouts have something to
		// show; an anonymous visitor, a subscriber, an embed never do.
		if ( ! FileDeck_Sample_Content::visible_to_current_user( $args ) ) {
			$query_args = FileDeck_Query::add( $query_args, array( 'not_sample' => true ) );
		}

		// Client areas are private portals, not teaser content: for anyone not
		// assigned, their documents are absent from libraries entirely —
		// unlike role/password restrictions (padlocked rows), a client's
		// document titles are themselves sensitive. Applies to every render
		// path (inline, server-mode, counts, the inline search index).
		$failing_client = FileDeck_Access::failing_client_area_ids();
		if ( $failing_client ) {
			$query_args['tax_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- required to hide client areas from non-assigned visitors.
				'taxonomy' => FileDeck_Post_Type::TAX_CAT,
				'field'    => 'term_id',
				'terms'    => $failing_client,
				'operator' => 'NOT IN',
			);
		}

		/**
		 * Let Pro features refine the library query — e.g. exclude superseded
		 * documents. Thin free-core seam for the two-build model.
		 *
		 * @param array $query_args WP_Query arguments.
		 * @param array $args       Display args.
		 */
		$query_args = apply_filters( 'filedeck_library_query_args', $query_args, $args );

		return $query_args;
	}

	/**
	 * Build doc rows from an executed query.
	 *
	 * @param WP_Query $query       Executed query.
	 * @param array    $args        Display args.
	 * @param array    $columns     Column keys that will be rendered.
	 * @param bool     $post_filter Whether hide_protected removes rows here
	 *                              (inline mode). Server mode passes false —
	 *                              there the exclusion already happened in SQL
	 *                              so page counts stay exact.
	 * @return array Doc data rows.
	 */
	protected static function docs_from_query( $query, $args, $columns = array(), $post_filter = true ) {
		$hide_protected = ! empty( $args['hide_protected'] );
		$embed          = ! empty( $args['embed'] );
		$docs           = array();

		// the_content is the most expensive filter in WordPress (blocks,
		// shortcodes, embeds) — only pay for it when a content column renders.
		$need_content = in_array( 'content', (array) $columns, true );

		self::prime_attachments( $query->posts );

		foreach ( $query->posts as $post ) {
			// can_view() never looks at post status, so an unpublished row that
			// reaches this loop renders its excerpt, body, tags, filename and a
			// preview URL for its file. build_query_args() already asks for no
			// more than this user may have; this is the backstop for any caller
			// or filedeck_library_query_args filter that widens post_status. In
			// server mode a dropped row leaves the page one short of
			// found_posts, which is the right way round for a row nobody should
			// have been sent.
			if ( ! self::status_visible( $post, $embed ) ) {
				continue;
			}

			// Embed context: visitor-independent — even a logged-in manager
			// browsing the embed view sees exactly what the public sees. The
			// core-password test is the raw field, NOT post_password_required():
			// that reads the wp-postpass_ cookie, and a cookie-dependent row in
			// a publicly cacheable embed response would leak between visitors.
			$can_view = $embed
				? ( ! FileDeck_Access::is_restricted( $post->ID ) && '' === (string) $post->post_password )
				: ( FileDeck_Access::can_view( $post->ID ) && ! post_password_required( $post ) );
			if ( $post_filter && ! $can_view && $hide_protected ) {
				continue;
			}
			$docs[] = self::doc_data( $post, $can_view, $need_content );
		}

		return $docs;
	}

	/**
	 * Whether a document's post status lets this visitor have it as a row.
	 *
	 * Published documents always (their access rules are can_view()'s
	 * business, not this one). Anything else only for someone WordPress itself
	 * would let read it — read_post maps to exactly that: their own document,
	 * a private one with read_private_posts, and a draft, pending or scheduled
	 * one only with edit_post, which for someone else's means
	 * edit_others_posts. Embed context is anonymous whoever asks, so it has
	 * none of them. A status WordPress does not know is refused rather than
	 * guessed at.
	 *
	 * @param WP_Post $post      Document.
	 * @param bool    $anonymous Embed context.
	 * @return bool
	 */
	protected static function status_visible( $post, $anonymous = false ) {
		$status = get_post_status_object( (string) $post->post_status );
		if ( ! $status ) {
			return false;
		}
		if ( ! empty( $status->public ) ) {
			return true;
		}
		return ! $anonymous && current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Warm the object cache for every attachment a batch of documents will
	 * touch, in one pass.
	 *
	 * WP_Query primes the *documents* (posts + their meta + terms), but the
	 * attachments those documents point at are separate posts it knows nothing
	 * about — and doc_data() reads two of them per row: the file itself
	 * (wp_get_attachment_url, get_attached_file) and the featured image /
	 * generated PDF thumbnail (get_the_post_thumbnail, wp_get_attachment_image_url).
	 * Uncached, each one costs a `WHERE ID = n` post lookup plus a single-row
	 * meta lookup, so a library rendered inline cost ~2 queries per document on
	 * top of the handful the render actually needs — measured at 129 queries for
	 * 60 documents, and inline mode runs up to INLINE_INDEX_LIMIT (500) of them.
	 *
	 * Priming here makes that constant: two batched queries for the whole page
	 * regardless of size. The same 60 documents now render in 11 queries, and so
	 * does a 300-document library.
	 *
	 * Reading the two meta keys is free — WP_Query has already primed the
	 * documents' own meta cache by the time this runs.
	 *
	 * @param array $posts Documents from an executed query.
	 */
	protected static function prime_attachments( $posts ) {
		if ( empty( $posts ) || ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();
		foreach ( (array) $posts as $post ) {
			// Defensive: a 'fields' => 'ids' query yields ints, not WP_Post.
			$post_id = is_object( $post ) ? (int) $post->ID : (int) $post;
			if ( ! $post_id ) {
				continue;
			}
			$ids[] = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
			$ids[] = (int) get_post_meta( $post_id, '_thumbnail_id', true );
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( $ids ) {
			// Posts + meta, no term cache: attachments carry no taxonomy the
			// library render reads.
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * Whether this library has any document to show the current user.
	 *
	 * @param array $args Display args.
	 * @return bool
	 */
	public static function has_documents( $args ) {
		return self::doc_count_exceeds( wp_parse_args( $args, FileDeck_Settings::get() ), 0 );
	}

	/**
	 * Whether the library holds more than $threshold documents (server-mode
	 * probe — a cheap ids-only query capped at threshold + 1).
	 *
	 * @param array $args      Display args.
	 * @param int   $threshold Document threshold.
	 * @return bool
	 */
	protected static function doc_count_exceeds( $args, $threshold ) {
		$query_args = self::build_query_args( $args );
		if ( ! empty( $args['hide_protected'] ) ) {
			$query_args = self::apply_visitor_exclusions( $query_args, ! empty( $args['embed'] ) );
		}
		$query_args['fields']         = 'ids';
		$query_args['posts_per_page'] = $threshold + 1;
		// No order at all, not even by ID. This asks "are there more than N?",
		// and any ORDER BY makes the database rank the WHOLE library before
		// honouring the LIMIT — which is how a probe capped at 501 rows still
		// grew with library size (2.6ms at 1k, 22.9ms at 10k on MySQL).
		$query_args['orderby']        = 'none';
		$query_args['no_found_rows']  = true;

		$query = new WP_Query( $query_args );
		return count( $query->posts ) > $threshold;
	}

	/**
	 * In-query stand-in for the per-row hide_protected filter. Pagination
	 * totals must be computable in SQL, so documents this visitor can't view
	 * are excluded by the query itself instead of being dropped post-query.
	 *
	 * @param array $query_args WP_Query args.
	 * @param bool  $anonymous  Embed context: evaluate as an anonymous visitor
	 *                          regardless of the actual request (no role,
	 *                          no unlock cookies, no manager bypass).
	 * @return array
	 */
	protected static function apply_visitor_exclusions( $query_args, $anonymous = false ) {
		$ex = $anonymous ? FileDeck_Access::anonymous_query_exclusions() : FileDeck_Access::visitor_query_exclusions();
		if ( ! empty( $ex['where'] ) ) {
			$query_args = FileDeck_Query::add( $query_args, $ex['where'] );
		}
		if ( ! empty( $ex['tax_query'] ) ) {
			$query_args['tax_query'] = array_merge( isset( $query_args['tax_query'] ) ? $query_args['tax_query'] : array(), $ex['tax_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- same, category restrictions.
		}
		// Core-password-protected docs are hidden rows in inline mode; exclude
		// them in SQL here for the same reason.
		$query_args['has_password'] = false;
		return $query_args;
	}

	/**
	 * Query one page of a library for server mode.
	 *
	 * @param array $args    Display args (settings-merged).
	 * @param array $columns Column keys.
	 * @param array $params  Visitor request: page, per_page, orderby, order, q, cat, tag, type, author, year, period.
	 * @return array{docs:array,total:int,page:int,per_page:int}
	 */
	public static function fragment_query( $args, $columns, $params ) {
		$per_page = isset( $params['per_page'] ) ? (int) $params['per_page'] : (int) $args['per_page'];
		$per_page = max( 1, min( 500, $per_page ) );
		$page     = isset( $params['page'] ) ? max( 1, (int) $params['page'] ) : 1;
		$empty    = array(
			'docs'      => array(),
			'total'     => 0,
			'page'      => $page,
			'per_page'  => $per_page,
			'truncated' => false,
			'facets'    => array(),
		);
		$truncated = false;

		// Visitor's active custom-field facet selections (Pro; validated against
		// defined fields when applied). Choice: { key: value }. Range: { key: {min,max} }.
		$facets = isset( $params['facets'] ) && is_array( $params['facets'] ) ? $params['facets'] : array();
		$ranges = isset( $params['ranges'] ) && is_array( $params['ranges'] ) ? $params['ranges'] : array();

		$query_args = self::build_query_args( $args );

		// The visitor's year pick. Same shape the shortcode's own `year` takes
		// in build_query_args(), AND'd with it if both are present (an
		// impossible combination simply finds nothing).
		$fdk_pick_year = isset( $params['year'] ) ? absint( $params['year'] ) : 0;
		if ( $fdk_pick_year >= 1970 && $fdk_pick_year <= 2100 ) {
			$query_args['date_query'][] = array( 'year' => $fdk_pick_year );
		}

		// The visitor's "Added in the last…" pick, the same clause the
		// shortcode's own `period` builds. Server mode used to read it off the
		// request and never apply it, so the filter did nothing past the
		// inline-index threshold. Capped at a century of days.
		$fdk_pick_period = isset( $params['period'] ) ? min( 36500, absint( $params['period'] ) ) : 0;
		if ( $fdk_pick_period > 0 ) {
			$query_args['date_query'][] = array(
				'after'     => $fdk_pick_period . ' days ago',
				'inclusive' => true,
			);
		}

		if ( ! empty( $args['hide_protected'] ) ) {
			$query_args = self::apply_visitor_exclusions( $query_args, ! empty( $args['embed'] ) );
		}

		// Sort: whitelisted built-in columns plus any defined cf:<key> (Pro).
		// Multi-column since 2.68.0 — `sort` carries the whole stack, with
		// orderby/order still honoured as the single-key form a page cached
		// before the upgrade will send. Read here because a cf: key decides
		// the scope just below.
		$sortable = apply_filters( 'filedeck_server_sortable', self::SERVER_SORTABLE, $columns );
		$stack    = self::sort_stack( $params, $sortable );

		// Visitor filter dropdowns, AND'd with any category/tag baked into the
		// shortcode/block (already in the tax_query from build_query_args).
		//
		// Multi-select semantics, and the one thing to get right here: values
		// within ONE filter are OR'd ('IN'), while separate filters are separate
		// clauses and so AND together. Two categories means either; a category
		// and a tag means both; PDF and Word in a category means either kind of
		// file, in that category.
		$picks = array();
		$cat   = self::slug_list( isset( $params['cat'] ) ? $params['cat'] : '' );
		$tag   = self::slug_list( isset( $params['tag'] ) ? $params['tag'] : '' );
		if ( $cat ) {
			$picks['cat'] = array(
				'taxonomy' => FileDeck_Post_Type::TAX_CAT,
				'field'    => 'slug',
				'terms'    => $cat,
				'operator' => 'IN',
			);
		}
		if ( $tag ) {
			$picks['tag'] = array(
				'taxonomy' => FileDeck_Post_Type::TAX_TAG,
				'field'    => 'slug',
				'terms'    => $tag,
				'operator' => 'IN',
			);
		}
		$families = self::family_list( isset( $params['type'] ) ? $params['type'] : '' );
		if ( $families ) {
			$picks['type'] = self::family_clause( $families );
		}
		$authors = self::id_list( isset( $params['author'] ) ? $params['author'] : '' );
		if ( $authors ) {
			$picks['author'] = $authors;
		}

		// A locked row is listed with its title, category, type and author,
		// and never its tags or custom-field values (doc_data()). So it must
		// not be matched, or ordered, by them either. With hide_protected off
		// the set below still held locked rows, and a tag pick, a field
		// filter or a cf: sort answered by values the row hides: pick a tag
		// and see which padlocks stay, sort by a field and read off where
		// each one lands. Once a selection like that is in play the set is
		// the visitor's own, as hide_protected would make it: a row whose tag
		// the visitor cannot see has, for them, no tag to match.
		$locked_rows = empty( $args['hide_protected'] );
		// A facet or range counts only when it filters: a key no field
		// defines adds no clause, so it must not narrow the set either.
		$by_hidden = isset( $picks['tag'] )
			|| ( ( $facets || $ranges ) && apply_filters( 'filedeck_facet_query', $query_args, $facets, $ranges ) !== $query_args );
		foreach ( (array) $stack as $fdk_sort ) {
			if ( isset( $fdk_sort['key'] ) && 0 === strpos( (string) $fdk_sort['key'], 'cf:' ) ) {
				$by_hidden = true;
			}
		}
		if ( $locked_rows && $by_hidden ) {
			$query_args  = self::apply_visitor_exclusions( $query_args, ! empty( $args['embed'] ) );
			$locked_rows = false;
		}
		// Snapshot the query BEFORE the visitor's own selections. The counts
		// beside each category have to be computed without that category
		// filter applied, or picking one collapses the list to a single
		// non-zero row and there is no way back. term_counts() puts back every
		// selection but the one it is counting.
		$term_base = $query_args;
		foreach ( $picks as $fdk_bucket => $fdk_pick ) {
			$query_args = self::add_pick( $query_args, $fdk_bucket, $fdk_pick );
		}

		// Search matches the same fields the inline index matches (title,
		// excerpt, category/tag names, filename, type — accent-folded) via the
		// _filedeck_search blob, unioned with Pro full-text content matches.
		// Semantic (AI) matches are not yet part of server mode.
		$q = isset( $params['q'] ) ? trim( (string) $params['q'] ) : '';
		if ( '' !== $q ) {
			$ids = self::search_ids( $q, $truncated );
			if ( ! $ids ) {
				return $empty;
			}
			if ( ! empty( $query_args['post__in'] ) ) {
				$ids = array_values( array_intersect( array_map( 'intval', (array) $query_args['post__in'] ), $ids ) );
				if ( ! $ids ) {
					return $empty;
				}
			}
			$query_args['post__in'] = $ids;
			$term_base['post__in']  = $ids;
		}

		// Facet counting scope: the visitor-scoped query BEFORE this run's facet
		// selections, always excluding non-viewable docs (facet counts reflect
		// what the visitor can see, independent of hide_protected).
		$count_args = $query_args;
		if ( empty( $args['hide_protected'] ) ) {
			$count_args = self::apply_visitor_exclusions( $count_args );
		}

		// Apply the visitor's facet selections to the document query (Pro).
		$query_args = apply_filters( 'filedeck_facet_query', $query_args, $facets, $ranges );

		if ( $stack ) {
			$query_args = self::apply_server_order( $query_args, $stack );
		}

		$query_args['posts_per_page'] = $per_page;
		$query_args['paged']          = $page;
		$query_args['no_found_rows']  = false;

		$query = new WP_Query( $query_args );
		$docs  = self::docs_from_query( $query, $args, $columns, false );
		$total = (int) $query->found_posts;

		// An explicit limit="N" caps the library at N documents in server mode too.
		$limit = ! empty( $args['limit'] ) ? (int) $args['limit'] : 0;
		if ( $limit > 0 && $total > $limit ) {
			$total  = $limit;
			$offset = ( $page - 1 ) * $per_page;
			$docs   = ( $offset >= $limit ) ? array() : array_slice( $docs, 0, $limit - $offset );
		}

		// Server-mode facet descriptors + counts over the scoped set (Pro).
		$facet_data = apply_filters( 'filedeck_server_facets', array(), $count_args, $facets, $ranges );

		// Which filters get counts: category and tag always (they render
		// whenever the library has terms), type and author only when the
		// library shows them — counting a filter nobody can see is a query
		// spent on nothing.
		$buckets = array( 'cat', 'tag' );
		if ( ! empty( $args['show_type_filter'] ) ) {
			$buckets[] = 'type';
		}
		if ( ! empty( $args['show_author_filter'] ) ) {
			$buckets[] = 'author';
		}

		return array(
			'docs'      => $docs,
			'total'     => $total,
			'page'      => $page,
			'per_page'  => $per_page,
			'truncated' => $truncated,
			'facets'    => $facet_data,
			// Category/tag (and type/author) counts (free). Null when the
			// scoped set is too large to count — see term_counts().
			// Where locked rows are listed, tags are counted without them: a
			// row shows no tags, so a tag's count must not include it.
			'terms'     => self::term_counts( $term_base, $picks, $facets, $ranges, $buckets, $locked_rows ? self::apply_visitor_exclusions( $term_base, ! empty( $args['embed'] ) ) : null ),
		);
	}

	/**
	 * Add one of the visitor's filter selections to a query.
	 *
	 * @param array  $query_args WP_Query args.
	 * @param string $bucket     'cat', 'tag', 'type' or 'author'.
	 * @param mixed  $pick       A tax_query clause (cat/tag), a family_clause()
	 *                           spec (type) or author IDs (author).
	 * @return array
	 */
	protected static function add_pick( $query_args, $bucket, $pick ) {
		if ( 'type' === $bucket ) {
			return FileDeck_Query::add( $query_args, array( 'file_family' => $pick ) );
		}
		if ( 'author' === $bucket ) {
			$query_args['author__in'] = array_map( 'intval', (array) $pick );
			return $query_args;
		}
		$query_args['tax_query'][] = $pick; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the visitor's category/tag filter.
		return $query_args;
	}

	/**
	 * A visitor's file-type pick as clean family keys. Unknown keys are dropped
	 * (a hand-edited URL narrows to the families it names correctly, or to
	 * nothing filtered at all), so the list can never name more families than
	 * exist.
	 *
	 * @param mixed $value Raw param: comma-joined or an array.
	 * @return string[]
	 */
	protected static function family_list( $value ) {
		$known = FileDeck_Post_Type::type_family_keys();
		$out   = array();
		foreach ( ( is_array( $value ) ? $value : explode( ',', (string) $value ) ) as $part ) {
			$key = sanitize_key( (string) $part );
			if ( in_array( $key, $known, true ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * A visitor's author pick as user IDs, capped like every other filter.
	 *
	 * @param mixed $value Raw param: comma-joined or an array.
	 * @return int[]
	 */
	protected static function id_list( $value ) {
		$ids = array_filter( array_map( 'absint', is_array( $value ) ? $value : explode( ',', (string) $value ) ) );
		return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_FILTER_VALUES );
	}

	/**
	 * The `file_family` FileDeck_Query clause for a set of families.
	 *
	 * The families are decided in PHP (FileDeck_Post_Type::type_family()) and
	 * the SQL only ever compares stored values: every distinct type this site
	 * has stored is sorted into its family here, and the clause lists the
	 * stored spellings of the families picked. That way a MIME type an import
	 * left behind, an upper-case extension or a family a site added through
	 * `filedeck_type_families` all land where the inline filter puts them,
	 * with no second copy of the mapping written in SQL.
	 *
	 * @param string[]      $families Family keys (see family_list()).
	 * @param string[]|null $stored   stored_types(), when the caller already has it.
	 * @return array { values: string[], link: bool, other_blank: bool }.
	 */
	protected static function family_clause( $families, $stored = null ) {
		$values = array();
		foreach ( ( null === $stored ? self::stored_types() : $stored ) as $value ) {
			if ( in_array( FileDeck_Post_Type::type_family( $value ), $families, true ) ) {
				$values[] = $value;
			}
		}
		return array(
			'values'      => $values,
			'link'        => in_array( 'link', $families, true ),
			'other_blank' => in_array( 'other', $families, true ),
		);
	}

	/**
	 * Every distinct non-blank file type stored on a document, site-wide.
	 *
	 * Not a disclosure: it only ever becomes the IN list of a query that is
	 * scoped to the visitor like any other. Capped — a site has a few dozen
	 * kinds of file, and a type past the cap is simply not selectable.
	 *
	 * @return string[]
	 */
	protected static function stored_types() {
		global $wpdb;
		$values = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one DISTINCT over an indexed meta_key; no core API returns distinct meta values, and a cache would go stale on the next upload.
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND TRIM( pm.meta_value ) <> '' LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names only.
				'_filedeck_file_type',
				FileDeck_Post_Type::POST_TYPE
			)
		);
		return array_map( 'strval', (array) $values );
	}

	/**
	 * A comma-joined (or already-array) filter value as a list of clean slugs.
	 * Capped: the visitor's UI cannot offer more boxes than a taxonomy has
	 * terms, but the URL is hand-editable and feeds an IN clause.
	 *
	 * @param mixed $value Raw param.
	 * @return string[]
	 */
	protected static function slug_list( $value ) {
		$parts = is_array( $value ) ? $value : explode( ',', (string) $value );
		$out   = array();
		foreach ( $parts as $part ) {
			$slug = sanitize_title( (string) $part );
			if ( '' !== $slug && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}
		return array_slice( $out, 0, self::MAX_FILTER_VALUES );
	}

	/**
	 * Document counts per category, tag, file type and author, for the
	 * server-mode filter controls.
	 *
	 * One scope per filter, not one for all. A filter's own counts must ignore
	 * its own selection but honour every other active filter — so the category
	 * counts are taken with the tag, type and author picks and any facets
	 * applied but the category pick removed, and so on round. Sharing one scope
	 * would either collapse a list the moment it was used, or stop it narrowing
	 * when a sibling filter moved.
	 *
	 * What is counted is what will be LISTED: $base carries hide_protected if
	 * the library sets it, and does not otherwise exclude restricted documents,
	 * because those still render as padlock rows and are still in the total. A
	 * count that disagreed with the rows beneath it would be the more confusing
	 * failure, and it would disclose nothing either way — the row is on screen,
	 * with its category, type badge and author. Client-area and assigned
	 * documents never reach $base at all (build_query_args()). Tags are the
	 * exception: a padlock row shows none, so where such rows are listed the
	 * tag counts come from $tag_base, which leaves them out — counting them
	 * read out the tags a locked row hides (FD-1130-M3).
	 *
	 * Returns null past the ceiling rather than running an unbounded query.
	 * Null means "not counted" all the way to the client, which leaves the
	 * existing numbers alone; a zero would say "this category is empty".
	 *
	 * @param array    $base    Scoped WP_Query args, before the visitor's picks.
	 * @param array    $picks   The visitor's picks: bucket => add_pick() value.
	 * @param array    $facets  Active choice facets (Pro).
	 * @param array    $ranges  Active range facets (Pro).
	 * @param string[] $buckets Which filters to count ('cat', 'tag', 'type', 'author').
	 * @param array    $tag_base Where locked rows are listed: $base without
	 *                           them, for the tag counts (a locked row shows
	 *                           no tags). Null to count tags over $base.
	 * @return array|null { cat: {slug:count}, tag: {slug:count}, type: {family:count}, author: {id:count} } or null.
	 */
	protected static function term_counts( $base, $picks, $facets, $ranges, $buckets = array( 'cat', 'tag' ), $tag_base = null ) {
		/**
		 * Documents above which server-mode term counts are skipped.
		 *
		 * @param int $limit Document ceiling.
		 */
		$limit = (int) apply_filters( 'filedeck_term_count_limit', self::TERM_COUNT_LIMIT );
		if ( $limit < 1 ) {
			return null;
		}

		// Filters whose "every pick but mine" is the same set of picks share one
		// scope, keyed by the picks applied. With nothing picked — the common
		// case, and the only one the server-rendered first page ever hits —
		// every filter shares ONE id set, so adding filters adds no query there.
		$scoped = array();

		$out = array();
		foreach ( $buckets as $bucket ) {
			$others  = array_diff_key( $picks, array( $bucket => true ) );
			$visible = 'tag' === $bucket && is_array( $tag_base );
			$key     = ( $visible ? 'visible:' : '' ) . implode( ',', array_keys( $others ) );
			if ( ! array_key_exists( $key, $scoped ) ) {
				$scope = $visible ? $tag_base : $base;
				foreach ( $others as $other => $pick ) {
					$scope = self::add_pick( $scope, $other, $pick );
				}
				$scope = apply_filters( 'filedeck_facet_query', $scope, $facets, $ranges );

				$scoped[ $key ] = self::scoped_ids( $scope, $limit );
				if ( null === $scoped[ $key ] ) {
					return null; // Over the ceiling: report nothing rather than half of it.
				}
			}
			$ids = $scoped[ $key ];

			if ( ! $ids ) {
				$out[ $bucket ] = array();
			} elseif ( 'type' === $bucket ) {
				$out[ $bucket ] = self::count_by_family( $ids );
			} elseif ( 'author' === $bucket ) {
				$out[ $bucket ] = self::count_by_author( $ids );
			} else {
				$out[ $bucket ] = self::count_by_term( 'tag' === $bucket ? FileDeck_Post_Type::TAX_TAG : FileDeck_Post_Type::TAX_CAT, $ids );
			}
		}

		return $out;
	}

	/**
	 * Materialise a scoped query's IDs, or null if there are more than $limit.
	 *
	 * @param array $query_args Scoped args.
	 * @param int   $limit      Ceiling.
	 * @return int[]|null
	 */
	protected static function scoped_ids( $query_args, $limit ) {
		$query_args['fields']                 = 'ids';
		$query_args['posts_per_page']         = $limit + 1;
		$query_args['paged']                  = 1;
		$query_args['no_found_rows']          = true;
		$query_args['update_post_meta_cache'] = false;
		$query_args['update_post_term_cache'] = false;

		$ids = ( new WP_Query( $query_args ) )->posts;
		if ( count( $ids ) > $limit ) {
			return null;
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Count how many of the given documents carry each term of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int[]  $ids      Document IDs (already scoped and bounded).
	 * @return array<string,int> slug => count.
	 */
	protected static function count_by_term( $taxonomy, $ids ) {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// $placeholders is a generated list of %d, one per id; every value goes
		// through prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.slug AS slug, COUNT(*) AS n
				 FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				 WHERE tr.object_id IN ($placeholders)
				 GROUP BY t.slug",
				array_merge( array( $taxonomy ), $ids )
			)
		);
		// phpcs:enable

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->slug ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * Count how many of the given documents fall in each file-type family.
	 *
	 * Reads the three meta values type_family() decides on, in one query, and
	 * sorts each document in PHP — the same function the inline filter and
	 * the row data use, so the two modes cannot disagree about a file. Rows
	 * come back oldest first, so a document carrying a value twice is judged
	 * by the one get_post_meta() would return.
	 *
	 * @param int[] $ids Document IDs (already scoped and bounded).
	 * @return array<string,int> family => count.
	 */
	protected static function count_by_family( $ids ) {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// $placeholders is a generated list of %d, one per id; every value goes
		// through prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				 WHERE post_id IN ($placeholders) AND meta_key IN ( %s, %s, %s )
				 ORDER BY meta_id ASC",
				array_merge( $ids, array( '_filedeck_file_type', '_filedeck_file_id', '_filedeck_external_url' ) )
			)
		);
		// phpcs:enable

		$meta = array();
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row->post_id;
			if ( ! isset( $meta[ $pid ][ $row->meta_key ] ) ) {
				$meta[ $pid ][ $row->meta_key ] = (string) $row->meta_value;
			}
		}

		$counts = array();
		foreach ( $ids as $id ) {
			$m      = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
			$family = FileDeck_Post_Type::type_family(
				isset( $m['_filedeck_file_type'] ) ? $m['_filedeck_file_type'] : '',
				isset( $m['_filedeck_file_id'] ) && (int) $m['_filedeck_file_id'] > 0,
				isset( $m['_filedeck_external_url'] ) && '' !== $m['_filedeck_external_url']
			);
			$counts[ $family ] = isset( $counts[ $family ] ) ? $counts[ $family ] + 1 : 1;
		}
		return $counts;
	}

	/**
	 * Count how many of the given documents each author wrote.
	 *
	 * Documents with no author (post_author 0, left by some imports) are not
	 * counted: there is no name to list them under.
	 *
	 * @param int[] $ids Document IDs (already scoped and bounded).
	 * @return array<int,int> user ID => count.
	 */
	protected static function count_by_author( $ids ) {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// $placeholders is a generated list of %d, one per id; every value goes
		// through prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_author AS author, COUNT(*) AS n FROM {$wpdb->posts} WHERE ID IN ($placeholders) GROUP BY post_author",
				$ids
			)
		);
		// phpcs:enable

		$counts = array();
		foreach ( (array) $rows as $row ) {
			if ( (int) $row->author > 0 ) {
				$counts[ (int) $row->author ] = (int) $row->n;
			}
		}
		return $counts;
	}

	/**
	 * IDs matching a visitor search, for server mode: the _filedeck_search blob
	 * (metadata parity with the inline index) unioned with Pro full-text
	 * content matches (already access-filtered by FileDeck_Search::search).
	 *
	 * @param string $q Raw query.
	 * @return int[]
	 */
	protected static function search_ids( $q, &$truncated = false ) {
		global $wpdb;

		$limit = (int) apply_filters( 'filedeck_server_search_limit', self::SERVER_SEARCH_LIMIT, $q );
		$limit = max( 1, $limit );

		// The shared grammar: every word required in any order, "quoted words"
		// together, OR between alternatives. Each alternative is folded the
		// way the blob was, so "Møde" meets the blob's "mode"/"moede".
		$groups = FileDeck_Search_Syntax::parse( $q );
		list( $match, $match_params ) = FileDeck_Search_Syntax::like_sql(
			$groups,
			array( 'pm.meta_value' ),
			static function ( $text ) {
				return array( strtolower( remove_accents( $text ) ) );
			}
		);

		$ids = array();
		if ( '' !== $match ) {
			// One row past the ceiling, so a capped result set is detectable
			// rather than silently short. meta_key is indexed, so this narrows
			// to one row per document before the LIKEs — the scan is over
			// documents, not all postmeta.
			// $match holds code-defined columns and %s placeholders only.
			$sql = "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND " . $match . ' LIMIT %d';
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( $sql, array_merge( array( FileDeck_Post_Type::SEARCH_BLOB_META, FileDeck_Post_Type::POST_TYPE ), $match_params, array( $limit + 1 ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are in $sql.
			);
		}
		$ids = array_map( 'intval', (array) $ids );
		if ( count( $ids ) > $limit ) {
			$truncated = true;
		}

		// Content matches share the ceiling. They used to cap at a hardcoded 500
		// — tighter than the metadata cap — so document text dropped out of
		// results first, and invisibly.
		if ( strlen( $q ) >= 2 && class_exists( 'FileDeck_Search' ) ) {
			// Ask search() whether IT capped, as well as counting what came
			// back: its SQL cap lands before its access filter, so a result set
			// shorter than the limit is not proof there was no more. Counting
			// alone meant the "showing the first N" notice could never fire on
			// a content-capped search.
			$content_capped = false;
			$content        = array_map( 'intval', (array) FileDeck_Search::search( $q, array(), $limit + 1, $content_capped ) );
			if ( $content_capped || count( $content ) > $limit ) {
				$truncated = true;
			}
			$ids = array_merge( $ids, $content );
		}

		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > $limit ) {
			$truncated = true;
			$ids       = array_slice( $ids, 0, $limit );
		}

		return $ids;
	}

	/**
	 * Parse a visitor's sort request into a validated stack.
	 *
	 * Reads `sort` ("title:asc,date:desc"); falls back to the pre-2.68.0
	 * orderby/order pair, which is what a page cached before the upgrade sends.
	 * Unknown keys are dropped rather than erroring — a hand-edited URL should
	 * degrade to a plainer sort, not a broken library.
	 *
	 * @param array $params   Fragment params.
	 * @param array $sortable Whitelisted columns (see SERVER_SORTABLE).
	 * @return array [ { key, order } ], primary first; empty for no sort.
	 */
	public static function sort_stack( $params, $sortable ) {
		$raw = isset( $params['sort'] ) ? (string) $params['sort'] : '';
		if ( '' === $raw && isset( $params['orderby'] ) && '' !== (string) $params['orderby'] ) {
			$raw = (string) $params['orderby'] . ':' . ( ( isset( $params['order'] ) && 'desc' === strtolower( (string) $params['order'] ) ) ? 'desc' : 'asc' );
		}

		$stack    = array();
		$meta_used = false;
		foreach ( array_slice( explode( ',', $raw ), 0, self::MAX_SORTS ) as $part ) {
			$bits = explode( ':', trim( $part ) );
			$key  = (string) $bits[0];
			$key  = ( 0 === strpos( $key, 'cf:' ) ) ? 'cf:' . sanitize_key( substr( $key, 3 ) ) : sanitize_key( $key );
			if ( ! in_array( $key, $sortable, true ) ) {
				continue;
			}
			// AT MOST ONE meta-backed key per stack — that means size, downloads
			// and type as well as any cf:<key>, since all four order by post
			// meta. A second named meta clause in WP_Query's order map produces
			// a join whose ordering is not well-defined, so the honest move is
			// to drop the extra key rather than emit SQL that sorts by something
			// nobody asked for. Post-table keys (title/date/modified/id) are
			// unrestricted and can follow it freely.
			if ( self::is_meta_sort( $key ) ) {
				if ( $meta_used ) {
					continue;
				}
				$meta_used = true;
			}
			foreach ( $stack as $existing ) {
				if ( $existing['key'] === $key ) {
					continue 2; // Already in the stack; a repeat is a no-op.
				}
			}
			$stack[] = array(
				'key'   => $key,
				'order' => ( isset( $bits[1] ) && 'desc' === strtolower( $bits[1] ) ) ? 'DESC' : 'ASC',
			);
		}
		return $stack;
	}

	/**
	 * Meta-backed sort keys order by post meta and so need a named meta clause.
	 *
	 * @param string $key Sort key.
	 * @return bool
	 */
	protected static function is_meta_sort( $key ) {
		return 0 === strpos( $key, 'cf:' ) || in_array( $key, array( 'size', 'downloads', 'views', 'type', 'reference' ), true );
	}

	/**
	 * Apply a sort stack to the query.
	 *
	 * WP_Query takes an ordered map for orderby ('title' => 'ASC', …), which is
	 * what makes several columns work at once. sort_stack() has already
	 * guaranteed at most one meta-backed key, so only one named meta clause is
	 * ever added here.
	 *
	 * @param array $query_args Query args.
	 * @param array $stack      [ { key, order } ], primary first.
	 * @return array
	 */
	protected static function apply_server_order( $query_args, $stack ) {
		// The cast (NUMERIC/DATE/CHAR) comes from the field's type so numbers
		// and dates order by value, not as text.
		$meta_keys = array(
			'size'      => array( '_filedeck_file_size', 'NUMERIC' ),
			'downloads' => array( '_filedeck_downloads', 'NUMERIC' ),
			'views'     => array( '_filedeck_views', 'NUMERIC' ),
			'type'      => array( '_filedeck_file_type', 'CHAR' ),
			'reference' => array( FileDeck_Post_Type::REFERENCE_META, 'CHAR' ),
		);

		$orderby = array();
		foreach ( $stack as $sort ) {
			$key   = $sort['key'];
			$order = $sort['order'];

			if ( 0 === strpos( $key, 'cf:' ) ) {
				$meta = substr( $key, 3 );
				$type = (string) apply_filters( 'filedeck_cf_meta_type', 'CHAR', $meta );
			} elseif ( isset( $meta_keys[ $key ] ) ) {
				list( $meta, $type ) = $meta_keys[ $key ];
			} else {
				$orderby[ ( 'id' === $key ) ? 'ID' : $key ] = $order;
				continue;
			}

			// The OR with NOT EXISTS keeps documents that have no value at all:
			// an EXISTS-only clause would silently drop them from the library
			// the moment a visitor sorted by that column.
			$query_args['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation'         => 'OR',
				'filedeck_orderby' => array(
					'key'     => $meta,
					'compare' => 'EXISTS',
					'type'    => $type,
				),
				array(
					'key'     => $meta,
					'compare' => 'NOT EXISTS',
				),
			);
			$orderby['filedeck_orderby'] = $order;
		}

		if ( $orderby ) {
			$query_args['orderby'] = $orderby;
		}
		return $query_args;
	}

	/**
	 * Signed server-mode context token: the whitelisted display args a page
	 * hands to the filedeck/v1/library endpoint so fragments render with the exact
	 * query and markup options the shortcode/block configured — and nothing a
	 * visitor invents. Stateless (survives page caching indefinitely).
	 *
	 * @param array $args Display args.
	 * @return string token ("payload.signature").
	 */
	public static function ctx_token( $args ) {
		$ctx = array();
		foreach ( self::CTX_KEYS as $key ) {
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ) {
				$ctx[ $key ] = (string) $args[ $key ];
			}
		}
		$json = (string) wp_json_encode( $ctx );
		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ) . '.' . hash_hmac( 'sha256', $json, wp_salt( 'auth' ) );
	}

	/**
	 * Verify and decode a context token.
	 *
	 * @param string $token Token from the client.
	 * @return array|null Whitelisted args, or null when invalid/tampered.
	 */
	public static function verify_ctx( $token ) {
		$parts = explode( '.', (string) $token );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		$json = base64_decode( strtr( $parts[0], '-_', '+/' ), true );
		if ( false === $json || ! hash_equals( hash_hmac( 'sha256', $json, wp_salt( 'auth' ) ), $parts[1] ) ) {
			return null;
		}
		$ctx = json_decode( $json, true );
		if ( ! is_array( $ctx ) ) {
			return null;
		}
		// Belt and braces: even a validly-signed token only ever yields
		// whitelisted keys.
		return array_intersect_key( $ctx, array_flip( self::CTX_KEYS ) );
	}

	/**
	 * Render one page of rows for the filedeck/v1/library endpoint.
	 *
	 * @param array $ctx    Verified context (whitelisted display args).
	 * @param array $params Visitor request: page, per_page, orderby, order, q, cat, tag, type, author, year, period.
	 * @return array{html:string,total:int,page:int,per_page:int,index:array}
	 */
	public static function render_fragment( $ctx, $params ) {
		$args = wp_parse_args( $ctx, FileDeck_Settings::get() );

		// A signed embed context stays anonymous on the fragment endpoint too —
		// same rule as render(), or pagination would leak what page 1 hides.
		if ( ! empty( $args['embed'] ) ) {
			$args['hide_protected'] = '1';
		}

		$columns = self::parse_columns( $args['columns'] );
		$layout = self::is_cards( $args['layout'] ) ? $args['layout'] : 'table';
		// render_cards() reads the layout back off $args to pick the gallery
		// variant, so normalise it here too — an unknown value must not leak
		// through the signed context and produce cards the container can't hold.
		$args['layout'] = $layout;

		// A locked explicit category renders an unlock form, not rows — the
		// fragment endpoint must not become a side door past it.
		if ( ! empty( $args['category'] ) ) {
			foreach ( explode( ',', (string) $args['category'] ) as $slug ) {
				$term = get_term_by( 'slug', sanitize_title( $slug ), FileDeck_Post_Type::TAX_CAT );
				if ( $term && ! is_wp_error( $term ) && ! FileDeck_Access::category_unlocked( $term->term_id ) ) {
					return array(
						'html'     => '',
						'total'    => 0,
						'page'     => 1,
						'per_page' => max( 1, (int) $args['per_page'] ),
						'index'    => array(),
						'facets'   => array(),
						'terms'    => null,
					);
				}
			}
		}

		$features = array(
			'preview'  => ! empty( $args['enable_preview'] ),
			'share'    => apply_filters( 'filedeck_supports_share', false ) && class_exists( 'FileDeck_Share' ) && FileDeck_Share::active( $args ),
			'zip'      => apply_filters( 'filedeck_supports_zip', false ) && ! empty( $args['enable_multi_download'] ) && class_exists( 'ZipArchive' ),
			'leads'    => apply_filters( 'filedeck_supports_leads', false ) && ! empty( $args['lead_capture'] ),
			'loadmore' => false,
			'clickcat' => ! empty( $args['search_on_click'] ),
			'server'   => true,
		);

		$result = self::fragment_query( $args, $columns, $params );

		ob_start();
		if ( self::is_cards( $layout ) ) {
			self::render_cards( $result['docs'], $columns, $args, $features );
		} else {
			self::render_rows( $result['docs'], self::table_columns( $columns, $features ), $args, $features );
		}

		return array(
			'html'      => (string) ob_get_clean(),
			'total'     => $result['total'],
			'page'      => $result['page'],
			'per_page'  => $result['per_page'],
			'truncated' => ! empty( $result['truncated'] ),
			'index'     => self::index_data( $result['docs'] ),
			'facets'    => isset( $result['facets'] ) ? $result['facets'] : array(),
			// null, NOT array(): the client must be able to tell "we did not
			// count" (leave the numbers alone) from "counted, and it is zero".
			'terms'     => isset( $result['terms'] ) ? $result['terms'] : null,
			'hits'      => self::fragment_hits( $params, $result['docs'] ),
		);
	}

	/**
	 * In-document hit pages for the rows on this fragment page.
	 *
	 * Server mode does its content search inside fragment_query() rather than
	 * through filedeck/v1/search, so the page map has to be attached here too —
	 * otherwise hit navigation would silently stop working on exactly the large
	 * libraries it helps most. Scoped to the rows being returned (at most one
	 * page's worth), and those are already visitor-scoped by the query.
	 *
	 * @param array $params Fragment params.
	 * @param array $docs   Doc rows on this page.
	 * @return object Map of doc id => ['page'=>int,'snippet'=>string].
	 */
	protected static function fragment_hits( $params, $docs ) {
		$q = isset( $params['q'] ) ? trim( (string) $params['q'] ) : '';
		if ( strlen( $q ) < 2 || ! class_exists( 'FileDeck_Search' ) || ! $docs ) {
			return new stdClass();
		}
		$ids = array();
		foreach ( $docs as $d ) {
			if ( ! empty( $d['can_view'] ) ) {
				$ids[] = (int) $d['id'];
			}
		}
		return (object) FileDeck_Search::hits( $q, $ids );
	}

	/**
	 * Collect display data for one document.
	 *
	 * @param WP_Post $post         Document post.
	 * @param bool    $can_view     Whether current visitor can access it.
	 * @param bool    $need_content Whether a content column will render.
	 * @return array
	 */
	protected static function doc_data( $post, $can_view = true, $need_content = false ) {
		$file_id      = (int) get_post_meta( $post->ID, '_filedeck_file_id', true );
		$external_url = (string) get_post_meta( $post->ID, '_filedeck_external_url', true );

		$cats = get_the_terms( $post, FileDeck_Post_Type::TAX_CAT );
		$tags = get_the_terms( $post, FileDeck_Post_Type::TAX_TAG );

		$type = (string) get_post_meta( $post->ID, '_filedeck_file_type', true );

		// The tile image and full-size lightbox URL are blanked for non-viewers.
		// A featured image is NOT necessarily innocuous: the Pro thumbnail module
		// auto-generates the document's first page and sets it AS the featured
		// image, so a doc that was thumbnailed while public and later restricted
		// would otherwise keep exposing its real first page in the grid, hover
		// card and lightbox. Gate on $can_view like every other body field.
		$thumb_id = (int) get_post_thumbnail_id( $post );

		$row = array(
			'id'          => $post->ID,
			'post'        => $post,
			'title'       => get_the_title( $post ),
			// A part number, document code or form number. Public like the
			// title (it identifies the document, it is not its content).
			'reference'   => (string) get_post_meta( $post->ID, FileDeck_Post_Type::REFERENCE_META, true ),
			// Body-bearing fields are only computed/exposed for viewers — a
			// restricted row shows a padlock, never its excerpt/body/filename/tags.
			'excerpt'     => $can_view ? get_the_excerpt( $post ) : '',
			'content'     => ( $need_content && $can_view ) ? apply_filters( 'the_content', $post->post_content ) : '', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core content filter; the name is required for correct rendering.
			'permalink'   => get_permalink( $post ),
			'date'        => FileDeck_Post_Type::date( $post, '' ),
			'date_iso'    => FileDeck_Post_Type::date( $post, 'Y-m-d' ),
			'modified'    => FileDeck_Post_Type::date( $post, '', 'modified' ),
			'modified_iso' => FileDeck_Post_Type::date( $post, 'Y-m-d', 'modified' ),
			'author'      => get_the_author_meta( 'display_name', (int) $post->post_author ),
			'image'       => $can_view ? self::tile_image( $post, $file_id, $type ) : '',
			'image_zoom'  => ( $can_view && $thumb_id ) ? (string) wp_get_attachment_image_url( $thumb_id, 'full' ) : '',
			'cats'        => ( $cats && ! is_wp_error( $cats ) ) ? wp_list_pluck( $cats, 'name' ) : array(),
			'cat_slugs'   => ( $cats && ! is_wp_error( $cats ) ) ? wp_list_pluck( $cats, 'slug' ) : array(),
			'cat_ids'     => ( $cats && ! is_wp_error( $cats ) ) ? wp_list_pluck( $cats, 'term_id' ) : array(),
			'tags'        => ( $can_view && $tags && ! is_wp_error( $tags ) ) ? wp_list_pluck( $tags, 'name' ) : array(),
			'tag_slugs'   => ( $can_view && $tags && ! is_wp_error( $tags ) ) ? wp_list_pluck( $tags, 'slug' ) : array(),
			'size'        => (int) get_post_meta( $post->ID, '_filedeck_file_size', true ),
			'views'       => (int) get_post_meta( $post->ID, '_filedeck_views', true ),
			'type'        => $type,
			// The kind of file, as the type filter groups it (pdf, word, …,
			// link, other). As public as the type badge it is read from.
			'family'      => FileDeck_Post_Type::type_family( $type, (bool) $file_id, '' !== $external_url ),
			// For the author filter, which needs a value that two people with
			// the same display name cannot share. Carried for every row because
			// the row's Author column already names the person; the id adds the
			// user slug a public author archive carries, nothing about the
			// document.
			'author_id'   => (int) $post->post_author,
			// Blanked for non-viewers so the filename never leaks — not through a
			// column, not through the inline client-side search index.
			'filename'    => ( $can_view && $file_id ) ? self::display_filename( $file_id ) : '',
			'downloads'   => (int) get_post_meta( $post->ID, '_filedeck_downloads', true ),
			'file_id'     => $file_id,
			'file_url'    => $file_id ? (string) wp_get_attachment_url( $file_id ) : '',
			'external'    => $external_url,
			'can_view'    => $can_view,
			// Editors see the sample library badged as such; visitors never
			// see it at all (build_query_args). Read here so the badge, the row
			// class and any template override work from one flag.
			'sample'      => (bool) get_post_meta( $post->ID, FileDeck_Sample_Content::MARKER, true ),
			'previewable' => $can_view && self::previewable( $type, $file_id, $external_url ),
			'dl_url'      => self::download_url( $post->ID, $can_view, $file_id, $external_url ),
			'delivery'    => FileDeck_REST::delivery( $post->ID ),
		);

		/**
		 * Filter the assembled document row before rendering/serialisation.
		 * The AI tier's view-only mode uses this to point dl_url/file_url at
		 * the inline view route and force the View treatment. Free core
		 * attaches nothing.
		 *
		 * @param array   $row  Doc row.
		 * @param WP_Post $post Document post.
		 */
		return apply_filters( 'filedeck_doc_row', $row, $post );
	}

	/**
	 * The filename to show for an attachment.
	 *
	 * Delegates to the premium vault helper when present: a vaulted file's real
	 * basename carries a random prefix that must not be published (it is the
	 * fallback defence when a server ignores the deny rule). Free core has no
	 * vault, so the plain basename is already correct there.
	 *
	 * @param int $file_id Attachment ID.
	 * @return string
	 */
	protected static function display_filename( $file_id ) {
		if ( class_exists( 'FileDeck_Files' ) ) {
			return FileDeck_Files::display_filename( $file_id );
		}
		return wp_basename( (string) get_attached_file( $file_id ) );
	}

	/**
	 * Resolve the tile/thumbnail image for a document.
	 *
	 * A featured image always wins (free). Otherwise, for Pro, derive a
	 * thumbnail from the attached file itself: image files show their own
	 * thumbnail, and PDFs show the first-page preview WordPress renders on
	 * upload when Imagick + Ghostscript are available. Returns '' when nothing
	 * is renderable, so the grid/table falls back to the file-type badge.
	 *
	 * @param WP_Post $post    Document post.
	 * @param int     $file_id Attachment ID.
	 * @param string  $type    File extension.
	 * @return string An <img> tag, or ''.
	 */
	protected static function tile_image( $post, $file_id, $type ) {
		$featured = get_the_post_thumbnail(
			$post,
			'medium',
			array(
				'class'   => 'fdk-tile-thumb',
				'loading' => 'lazy',
			)
		);
		if ( $featured ) {
			return $featured;
		}

		if ( ! $file_id || ! apply_filters( 'filedeck_supports_pdf_thumbnails', false ) ) {
			return '';
		}

		// A vaulted file has no public thumbnail URL — rendering one yields a
		// broken image. Check the vault itself as well as the restriction that
		// usually causes it: a document can be vaulted for other reasons (the
		// AI tier's view-only mode) while not being access-restricted at all.
		if ( class_exists( 'FileDeck_Access' ) && FileDeck_Access::is_restricted( $post->ID ) ) {
			return '';
		}
		if ( class_exists( 'FileDeck_Files' ) && FileDeck_Files::is_protected_doc( $post->ID ) ) {
			return '';
		}

		// Types WordPress can render a raster thumbnail for (PDF via Imagick).
		$thumbable = array( 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp' );
		if ( ! in_array( strtolower( (string) $type ), $thumbable, true ) ) {
			return '';
		}

		$img = wp_get_attachment_image(
			$file_id,
			'medium',
			false,
			array(
				'class'   => 'fdk-tile-thumb',
				'loading' => 'lazy',
				'alt'     => get_the_title( $post ),
			)
		);

		return $img ? $img : '';
	}

	/**
	 * Build the download URL for a document.
	 *
	 * Restricted documents get a signed, 15-minute-expiring page link, whether
	 * the file is vaulted, external, or a local file the vault could not take:
	 * the plain endpoint cannot recognise a signed-in viewer on a click (see
	 * FileDeck_Files::needs_signed_link()). A page link vouches for the viewer
	 * and nothing more, so the download gates still apply to it. Everything
	 * else uses the plain endpoint. Empty string when the viewer can't access
	 * it or there's no file.
	 *
	 * @param int    $post_id      Document ID.
	 * @param bool   $can_view     Whether the current viewer can access it.
	 * @param int    $file_id      Attachment ID (0 for external).
	 * @param string $external_url External URL, if any.
	 * @return string
	 */
	protected static function download_url( $post_id, $can_view, $file_id, $external_url ) {
		if ( ! $can_view || ! ( $file_id || $external_url ) ) {
			return '';
		}
		if ( class_exists( 'FileDeck_Files' ) && FileDeck_Files::needs_signed_link( $post_id ) ) {
			return FileDeck_Files::page_url( $post_id );
		}
		return rest_url( 'filedeck/v1/download/' . $post_id );
	}

	/**
	 * The download URL for the current visitor, as a library row would give
	 * it to them ('' when they cannot open the document, have not entered its
	 * post password, or it has no file). can_view() knows nothing of the post
	 * password, and a restricted document's link is a page link that the
	 * route accepts in its place, so the password is asked here, as a library
	 * row asks it (docs_from_query()).
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function visitor_download_url( $post_id ) {
		$post_id = (int) $post_id;
		return self::download_url(
			$post_id,
			FileDeck_Access::can_view( $post_id ) && ! post_password_required( $post_id ),
			(int) get_post_meta( $post_id, '_filedeck_file_id', true ),
			(string) get_post_meta( $post_id, '_filedeck_external_url', true )
		);
	}

	/**
	 * Whether a document can be previewed inline.
	 *
	 * @param string $type         File type.
	 * @param int    $file_id      Attachment ID.
	 * @param string $external_url External URL.
	 * @return bool
	 */
	protected static function previewable( $type, $file_id, $external_url ) {
		$type = strtolower( $type );

		// Free: PDFs and images.
		$free_types = array( 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg' );
		if ( $file_id && in_array( $type, $free_types, true ) ) {
			return true;
		}

		// Free: external Google Docs/Sheets/Slides/Drive documents — the pasted
		// share link is swapped for the provider's embeddable form at render
		// (external_embed_url). YouTube/Vimeo links stay premium, via the filter
		// below.
		if ( ! $file_id && $external_url
			&& 'google' === self::external_embed_provider( $external_url )
			&& '' !== self::external_embed_url( $external_url ) ) {
			return true;
		}

		/**
		 * Extended preview types (the premium build adds Office, audio, video
		 * and video-link embeds by hooking this filter).
		 *
		 * @param bool   $previewable  Whether the document previews inline.
		 * @param string $type         File type.
		 * @param int    $file_id      Attachment ID.
		 * @param string $external_url External URL.
		 */
		return (bool) apply_filters( 'filedeck_previewable', false, $type, $file_id, $external_url );
	}

	/**
	 * Slim search index for the client.
	 *
	 * @param array $docs Doc data rows.
	 * @return array
	 */
	protected static function index_data( $docs ) {
		$index = array();
		foreach ( $docs as $d ) {
			// Reuse tile_image's access-aware output for the hover thumbnail
			// (it already returns nothing for restricted/protected docs).
			$thumb = '';
			if ( ! empty( $d['image'] ) && preg_match( '/src="([^"]+)"/', $d['image'], $m ) ) {
				$thumb = $m[1];
			}
			// Searchable custom-field values (Pro) join the metadata text so the
			// inline client index matches them too; '' for non-viewers / free build.
			$extra = (string) apply_filters( 'filedeck_index_text', '', $d );
			// Entities decode across the WHOLE searchable text, not just the
			// title: term names arrive escaped ("CAD &amp; 2D models"), and the
			// encoded leftovers made "amp" a false-positive query on a real
			// customer library. Decode after the tag strip so a literal
			// "&lt;b&gt;" in a title can't become a strippable tag.
			//
			// Not case- or accent-folded here: the script folds this text and
			// the visitor's query with the same function (fold() in
			// filedeck.js). Folding here with remove_accents(), which follows
			// the site language, while the script folded the query its own way
			// meant a Danish "møde" could never match "Bestyrelsesmøde".
			$index[] = array(
				'id'    => $d['id'],
				'text'  => wp_specialchars_decode( wp_strip_all_tags( $d['title'] . ' ' . $d['reference'] . ' ' . $d['excerpt'] . ' ' . implode( ' ', $d['cats'] ) . ' ' . implode( ' ', $d['tags'] ) . ' ' . $d['filename'] . ' ' . $d['type'] . ' ' . $extra ), ENT_QUOTES ),
				// Machine date for the period and year filters. `date` below
				// is the localised display string for the hover card, and the
				// period filter had been comparing THAT against an ISO cutoff.
				'iso'   => $d['date_iso'],
				'cats'  => $d['cat_slugs'],
				'tags'  => $d['tag_slugs'],
				// What the type and author filters match on (see doc_data()).
				'family' => isset( $d['family'] ) ? (string) $d['family'] : '',
				'author' => isset( $d['author_id'] ) ? (int) $d['author_id'] : 0,
				// Per-doc custom-field facet values for client-side faceting; an
				// empty object for non-viewers / free build (access-safe).
				'facets' => apply_filters( 'filedeck_index_facets', new stdClass(), $d ),
				// Hover-card fields. Title and category are plain-text
				// boundaries — the hover card sets both via textContent, so
				// entities from name filters would display literally (&amp;).
				'title' => wp_specialchars_decode( $d['title'], ENT_QUOTES ),
				'cat'   => ! empty( $d['cats'] ) ? wp_specialchars_decode( $d['cats'][0], ENT_QUOTES ) : '',
				'type'  => $d['type'] ? strtoupper( $d['type'] ) : '',
				'size'  => $d['size'] ? FileDeck_Post_Type::format_size( (int) $d['size'] ) : '',
				'date'  => $d['date'],
				'thumb' => $thumb,
			);
		}
		return $index;
	}

	/**
	 * Build every filter control for a library, keyed by the table column it
	 * belongs under ('categories', 'tags', 'cf:<key>').
	 *
	 * Returned as HTML rather than echoed because the same controls are placed
	 * in two different structures — the bar above, or a row inside <thead> —
	 * and building them twice is how the two drift apart.
	 *
	 * @param array $docs          Doc rows (inline mode).
	 * @param array $args          Display args.
	 * @param bool  $server        Whether the library is in server mode.
	 * @param array $server_facets Facet descriptors from the fragment (server mode).
	 * @param array $server_terms   { cat: {slug:count}, tag: {slug:count} } or null.
	 * @return array<string,string> column token => control HTML.
	 */
	protected static function build_filters( $docs, $args, $server, $server_facets, $server_terms = null ) {
		$out = array();

		ob_start();
		if ( $server ) {
			// Page 1 doesn't contain every term, so server mode builds the
			// options from the taxonomy itself.
			self::render_term_filter_server( FileDeck_Post_Type::TAX_CAT, isset( $args['category'] ) ? (string) $args['category'] : '', 'fdk-filter-cat', __( 'Filter by category', 'filedeck' ), __( 'All categories', 'filedeck' ), ! empty( $args['embed'] ), isset( $server_terms['cat'] ) ? $server_terms['cat'] : null, ! empty( $args['hide_protected'] ) );
		} else {
			self::render_term_filter( $docs, 'cat_slugs', 'cats', 'fdk-filter-cat', __( 'Filter by category', 'filedeck' ), __( 'All categories', 'filedeck' ) );
		}
		$out['categories'] = (string) ob_get_clean();

		ob_start();
		if ( $server ) {
			self::render_term_filter_server( FileDeck_Post_Type::TAX_TAG, isset( $args['tag'] ) ? (string) $args['tag'] : '', 'fdk-filter-tag', __( 'Filter by tag', 'filedeck' ), __( 'All tags', 'filedeck' ), ! empty( $args['embed'] ), isset( $server_terms['tag'] ) ? $server_terms['tag'] : null, ! empty( $args['hide_protected'] ) );
		} else {
			self::render_term_filter( $docs, 'tag_slugs', 'tags', 'fdk-filter-tag', __( 'Filter by tag', 'filedeck' ), __( 'All tags', 'filedeck' ) );
		}
		$out['tags'] = (string) ob_get_clean();

		// Category and tag: on unless the library says otherwise. Moved to keys
		// no column has when off, so filter_position="headings" leaves them in
		// the bar instead of giving them a heading cell. See render()'s note on
		// the search box for why they stay in the page.
		foreach ( array(
			'categories' => 'show_category_filter',
			'tags'       => 'show_tag_filter',
		) as $fdk_col => $fdk_flag ) {
			if ( '' !== $out[ $fdk_col ] && ! self::shows( $args, $fdk_flag ) ) {
				$out[ 'off:' . $fdk_col ] = '<div hidden>' . $out[ $fdk_col ] . '</div>';
				unset( $out[ $fdk_col ] );
			}
		}

		// File type and author: off unless the library asks for them. Keyed by
		// the column each describes, so filter_position="headings" puts them
		// under the Type and Author columns when those are shown.
		if ( ! empty( $args['show_type_filter'] ) ) {
			ob_start();
			self::render_value_filter( 'type', $server ? self::server_filter_options( 'type', $args, $server_terms ) : self::inline_filter_options( 'type', $docs ) );
			$out['type'] = (string) ob_get_clean();
		}
		if ( ! empty( $args['show_author_filter'] ) ) {
			ob_start();
			self::render_value_filter( 'author', $server ? self::server_filter_options( 'author', $args, $server_terms ) : self::inline_filter_options( 'author', $docs ) );
			$out['author'] = (string) ob_get_clean();
		}

		// Custom-field facets (Pro). Server mode gets descriptors + counts from
		// fragment_query (a scoped GROUP BY over the viewable set); inline mode
		// computes them from the viewable rows on this page, and the client
		// re-counts from the inline index on every change.
		if ( $server ) {
			$facets = $server_facets;
		} else {
			$facet_ids = array();
			foreach ( $docs as $facet_doc ) {
				if ( ! empty( $facet_doc['can_view'] ) ) {
					$facet_ids[] = (int) $facet_doc['id'];
				}
			}
			/**
			 * Custom-field facet descriptors for the controls bar. The Pro
			 * fields builder returns one per filterable choice field, with
			 * options + counts computed over $doc_ids (viewable docs only, so
			 * a restricted document's value never appears as a facet option).
			 *
			 * @param array $facets   Descriptors: [ key,label,type,options[] ].
			 * @param array $args     Display args.
			 * @param int[] $doc_ids  Viewable document IDs on this page.
			 */
			$facets = apply_filters( 'filedeck_facets', array(), $args, $facet_ids );
		}
		foreach ( (array) $facets as $facet ) {
			ob_start();
			self::render_facet( $facet );
			$out[ 'cf:' . $facet['key'] ] = (string) ob_get_clean();
		}

		if ( ! empty( $args['show_period_filter'] ) ) {
			ob_start();
			self::render_period_filter( isset( $args['period'] ) ? (string) $args['period'] : '' );
			$out['period'] = (string) ob_get_clean();
		}

		// Year facet: the axis five of the first forty customer sites built
		// by hand as "2024", "2025" categories or tags. Inline mode lists the
		// years the rendered documents span; server mode asks the table.
		if ( ! empty( $args['show_year_filter'] ) && empty( $args['year'] ) ) {
			$fdk_years = $server ? self::library_years( $args ) : self::years_of( $docs );
			if ( count( $fdk_years ) > 1 ) {
				ob_start();
				self::render_year_filter( $fdk_years );
				$out['date'] = (string) ob_get_clean();
			}
		}

		return array_filter( $out, 'strlen' );
	}

	/**
	 * Whether a library shows a control that is on unless it says otherwise.
	 *
	 * @param array  $args Display args.
	 * @param string $key  Flag name.
	 * @return bool
	 */
	protected static function shows( $args, $key ) {
		return ! ( isset( $args[ $key ] ) && ! wp_validate_boolean( $args[ $key ] ) );
	}

	/**
	 * Distinct publication years among rendered rows, newest first.
	 *
	 * @param array $docs Doc rows.
	 * @return int[]
	 */
	protected static function years_of( $docs ) {
		$years = array();
		foreach ( $docs as $d ) {
			$y = (int) substr( (string) $d['date_iso'], 0, 4 );
			if ( $y ) {
				$years[ $y ] = true;
			}
		}
		$years = array_keys( $years );
		rsort( $years, SORT_NUMERIC );
		return $years;
	}

	/**
	 * Distinct publication years across the whole library (server mode, where
	 * page 1 does not contain every year), newest first.
	 *
	 * Scoped exactly like the rows: the library's own category/include/exclude
	 * pins AND everything this visitor may not see (client areas, assigned
	 * documents, samples, restricted categories). A year that only hidden
	 * documents have must not appear in the dropdown — the option would say
	 * "there is something here from 2019" about files the visitor cannot see.
	 * Past the term-count ceiling the list is empty rather than unscoped.
	 *
	 * @param array $args Display args.
	 * @return int[]
	 */
	protected static function library_years( $args ) {
		global $wpdb;
		$query_args = self::apply_visitor_exclusions( self::build_query_args( $args ), ! empty( $args['embed'] ) );
		$ids        = self::scoped_ids( $query_args, (int) apply_filters( 'filedeck_term_count_limit', self::TERM_COUNT_LIMIT ) );
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$years        = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared (one placeholder per id), one DISTINCT over the scoped, bounded id set; no core API returns distinct years.
			$wpdb->prepare(
				"SELECT DISTINCT YEAR( post_date ) FROM {$wpdb->posts} WHERE ID IN ( {$placeholders} ) ORDER BY 1 DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $wpdb table name plus a %d placeholder list built from the id array itself, one per id.
				$ids
			)
		);
		return array_values( array_filter( array_map( 'intval', (array) $years ) ) );
	}

	/**
	 * The year filter: a plain <select>, like the period filter, so it needs
	 * no panel wiring and submits usefully without JavaScript.
	 *
	 * @param int[] $years Years to offer, newest first.
	 */
	protected static function render_year_filter( $years ) {
		?>
		<label class="fdk-filter-year-wrap">
			<span class="screen-reader-text"><?php esc_html_e( 'Filter by year', 'filedeck' ); ?></span>
			<select class="fdk-filter-year" name="filedeck_year" aria-label="<?php esc_attr_e( 'Filter by year', 'filedeck' ); ?>">
				<option value=""><?php esc_html_e( 'All years', 'filedeck' ); ?></option>
				<?php foreach ( $years as $fdk_y ) : ?>
					<option value="<?php echo esc_attr( (string) $fdk_y ); ?>"><?php echo esc_html( (string) $fdk_y ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * The "added" period filter.
	 *
	 * A single <select> of relative periods rather than a pair of date pickers.
	 * "Anything from the last month" is the question people actually ask of a
	 * library; a from/to pair asks them to know the answer before they search,
	 * and doubles the state that has to stay in sync between the two render
	 * modes. It is a plain <select> with a name, so it also submits usefully
	 * without JavaScript.
	 *
	 * @param string $current Currently selected value.
	 */
	protected static function render_period_filter( $current ) {
		$choices = self::period_choices();
		?>
		<label class="fdk-filter-period-wrap">
			<span class="screen-reader-text"><?php esc_html_e( 'Filter by date added', 'filedeck' ); ?></span>
			<select class="fdk-filter-period" name="filedeck_period" aria-label="<?php esc_attr_e( 'Filter by date added', 'filedeck' ); ?>">
				<?php foreach ( $choices as $value => $label ) : ?>
					<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (string) $current, (string) $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * The period choices, as value => label. Values are a count of DAYS, so the
	 * same number means the same thing to the client filter and to the server
	 * date_query without a lookup table on either side.
	 *
	 * @return array<string,string>
	 */
	public static function period_choices() {
		return array(
			''    => __( 'Any time', 'filedeck' ),
			'7'   => __( 'Past week', 'filedeck' ),
			'30'  => __( 'Past month', 'filedeck' ),
			'90'  => __( 'Past 3 months', 'filedeck' ),
			'365' => __( 'Past year', 'filedeck' ),
		);
	}

	/**
	 * One multi-select filter control.
	 *
	 * A <details> disclosure wrapping real checkboxes, not <select multiple>:
	 * the native multi-select is unstyleable, hostile on touch, and gives no
	 * indication that more than one value is even possible. <details> also
	 * degrades honestly — the panel opens and the boxes tick without JS, which
	 * is more than the single <select> this replaced managed (it carried no
	 * name and no form, so it was already inert without scripting).
	 *
	 * Counts are optional. A null count renders no number at all, which is the
	 * correct display for "we could not afford to compute this" — a zero would
	 * be a lie and an empty string reads as a rendering bug.
	 *
	 * @param array $c {
	 *     @type string $key       Filter key: 'cat', 'tag', or a custom-field key.
	 *     @type string $kind      'term' or 'facet' — which state bucket it feeds.
	 *     @type string $class     Root class (fdk-filter-cat / fdk-filter-tag / fdk-facet).
	 *     @type string $label     Accessible label ("Filter by category").
	 *     @type string $all_label Summary text when nothing is selected.
	 *     @type array  $options   [ { value, label, count|null } ].
	 *     @type array  $selected  Selected values.
	 * }
	 */
	protected static function render_multi( $c ) {
		if ( empty( $c['options'] ) ) {
			return;
		}
		$selected = isset( $c['selected'] ) ? array_map( 'strval', (array) $c['selected'] ) : array();
		?>
		<details class="fdk-multi <?php echo esc_attr( $c['class'] ); ?>"
			data-filter-kind="<?php echo esc_attr( $c['kind'] ); ?>"
			data-facet-key="<?php echo esc_attr( $c['key'] ); ?>"
			<?php if ( ! empty( $c['type'] ) ) : ?>data-facet-type="<?php echo esc_attr( $c['type'] ); ?>"<?php endif; ?>>
			<summary class="fdk-multi-toggle" aria-label="<?php echo esc_attr( $c['label'] ); ?>">
				<span class="fdk-multi-summary"
					data-all="<?php echo esc_attr( $c['all_label'] ); ?>"
					<?php /* translators: %d: number of selected filter values */ ?>
					data-many="<?php echo esc_attr( __( '%d selected', 'filedeck' ) ); ?>"><?php
					echo esc_html( self::multi_summary( $c['all_label'], $c['options'], $selected ) );
				?></span>
			</summary>
			<div class="fdk-multi-panel" role="group" aria-label="<?php echo esc_attr( $c['label'] ); ?>">
				<?php foreach ( $c['options'] as $opt ) : ?>
					<label class="fdk-multi-opt">
						<input type="checkbox" value="<?php echo esc_attr( (string) $opt['value'] ); ?>"
							data-label="<?php echo esc_attr( (string) $opt['label'] ); ?>"
							<?php checked( in_array( (string) $opt['value'], $selected, true ) ); ?> />
						<span class="fdk-multi-name"><?php echo esc_html( $opt['label'] ); ?></span>
						<span class="fdk-multi-count"><?php echo esc_html( isset( $opt['count'] ) && null !== $opt['count'] ? (string) (int) $opt['count'] : '' ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Summary text for a multi-select control: the "All …" label when nothing
	 * is picked, the value's own label when exactly one is, and a count beyond
	 * that. Naming two of five categories in a control an inch wide truncates
	 * to noise, so past one selection the number is the more useful thing.
	 *
	 * @param string $all_label Label when nothing is selected.
	 * @param array  $options   Option descriptors.
	 * @param array  $selected  Selected values.
	 * @return string
	 */
	protected static function multi_summary( $all_label, $options, $selected ) {
		if ( ! $selected ) {
			return $all_label;
		}
		if ( 1 === count( $selected ) ) {
			foreach ( $options as $opt ) {
				if ( (string) $opt['value'] === (string) $selected[0] ) {
					return (string) $opt['label'];
				}
			}
		}
		/* translators: %d: number of selected filter values */
		return sprintf( __( '%d selected', 'filedeck' ), count( $selected ) );
	}

	/**
	 * Term filter control (categories and tags share the same markup).
	 *
	 * @param array  $docs      Doc data rows.
	 * @param string $slugs_key Doc-row key holding term slugs.
	 * @param string $names_key Doc-row key holding term names.
	 * @param string $class     Control class (fdk-filter-cat / fdk-filter-tag).
	 * @param string $label     Accessible label.
	 * @param string $all_label Summary text when nothing is selected.
	 */
	protected static function render_term_filter( $docs, $slugs_key, $names_key, $class, $label, $all_label ) {
		$terms  = array();
		$counts = array();
		foreach ( $docs as $d ) {
			foreach ( $d[ $slugs_key ] as $i => $slug ) {
				$terms[ $slug ] = $d[ $names_key ][ $i ];
				// Count what will be LISTED, which is every row in $docs — that
				// set already honours hide_protected. A restricted document that
				// still renders as a padlock row is counted, because it is
				// visibly there; excluding it would put a 3 above four rows.
				// (Custom-field facets differ deliberately: a facet OPTION is a
				// value read out of the document, so a restricted doc's value
				// must not appear at all.)
				$counts[ $slug ] = isset( $counts[ $slug ] ) ? $counts[ $slug ] + 1 : 1;
			}
		}
		if ( ! $terms ) {
			return;
		}
		asort( $terms );

		$options = array();
		foreach ( $terms as $slug => $name ) {
			$options[] = array(
				'value' => $slug,
				'label' => $name,
				'count' => isset( $counts[ $slug ] ) ? $counts[ $slug ] : 0,
			);
		}

		self::render_multi(
			array(
				'key'       => ( false !== strpos( $class, 'cat' ) ) ? 'cat' : 'tag',
				'kind'      => 'term',
				'class'     => $class,
				'label'     => $label,
				'all_label' => $all_label,
				'options'   => $options,
				'selected'  => array(),
			)
		);
	}

	/**
	 * Render one custom-field facet as a multi-select control. Each option
	 * carries its base label in data-label so the client can rewrite the
	 * counts as they change without re-parsing the visible text.
	 *
	 * @param array $facet { key, label, type, options:[{value,label,count}] }.
	 */
	protected static function render_facet( $facet ) {
		if ( ! empty( $facet['range'] ) ) {
			self::render_range_facet( $facet );
			return;
		}
		if ( empty( $facet['options'] ) ) {
			return;
		}
		self::render_multi(
			array(
				'key'       => $facet['key'],
				'kind'      => 'facet',
				'class'     => 'fdk-facet',
				'type'      => $facet['type'],
				/* translators: %s: field label */
				'label'     => sprintf( __( 'Filter by %s', 'filedeck' ), $facet['label'] ),
				/* translators: %s: field label */
				'all_label' => sprintf( __( 'All %s', 'filedeck' ), $facet['label'] ),
				'options'   => $facet['options'],
				'selected'  => array(),
			)
		);
	}

	/**
	 * Render a min/max range facet (number or date field).
	 *
	 * @param array $facet { key, label, type, min, max }.
	 */
	protected static function render_range_facet( $facet ) {
		$input_type = ( 'date' === $facet['type'] ) ? 'date' : 'number';
		$extra      = ( 'number' === $facet['type'] ) ? ' step="any"' : '';
		printf(
			'<span class="fdk-facet-range" data-facet-key="%1$s" data-facet-type="%2$s"><span class="fdk-facet-range-label">%3$s</span>',
			esc_attr( $facet['key'] ),
			esc_attr( $facet['type'] ),
			esc_html( $facet['label'] )
		);
		printf(
			'<input type="%1$s"%2$s class="fdk-facet-min" value="" aria-label="%3$s" />',
			esc_attr( $input_type ),
			$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static literal.
			/* translators: %s: field label */
			esc_attr( sprintf( __( 'Minimum %s', 'filedeck' ), $facet['label'] ) )
		);
		printf(
			'<input type="%1$s"%2$s class="fdk-facet-max" value="" aria-label="%3$s" />',
			esc_attr( $input_type ),
			$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static literal.
			/* translators: %s: field label */
			esc_attr( sprintf( __( 'Maximum %s', 'filedeck' ), $facet['label'] ) )
		);
		echo '</span>';
	}

	/**
	 * Term filter dropdown for server mode: page 1 doesn't contain every term,
	 * so options come from the taxonomy itself (non-empty terms only). When the
	 * shortcode/block pins the library to specific categories/tags, options are
	 * limited to those terms and their descendants.
	 *
	 * @param string $taxonomy  Taxonomy name.
	 * @param string $pinned    Comma-separated term slugs from the display args ('' = whole library).
	 * @param string $class     Select element class.
	 * @param string $label     Accessible label.
	 * @param string $all_label "All …" option label.
	 * @param bool   $anonymous      Embed context.
	 * @param array  $counts         term_counts() for this taxonomy, or null.
	 * @param bool   $hide_protected Whether the library leaves out what this
	 *                               visitor cannot open.
	 */
	protected static function render_term_filter_server( $taxonomy, $pinned, $class, $label, $all_label, $anonymous = false, $counts = null, $hide_protected = false ) {
		// Which categories may not even be named. Embed context: every
		// restricted one. A library that hides what the visitor cannot open:
		// every category they fail (role, password, client area), as its rows
		// do. Otherwise those rows are listed as padlocks with their category
		// on show, so only client areas, whose rows never are, stay unnamed.
		$exclude = array();
		if ( class_exists( 'FileDeck_Access' ) ) {
			if ( $anonymous ) {
				$exclude = FileDeck_Access::anonymous_excluded_term_ids();
			} elseif ( $hide_protected ) {
				$exclude = FileDeck_Access::failing_term_ids();
			} else {
				$exclude = FileDeck_Access::failing_client_area_ids();
			}
		}
		$term_args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => true,
			// Never list a client-area category the visitor can't access: inline
			// mode strips those documents from the query so the term never
			// surfaces, but server mode builds the dropdown straight from
			// get_terms — without this exclusion the client-area NAME (private,
			// see FileDeck_Access) would leak to anonymous visitors the moment a
			// library crosses the server-mode threshold. (A no-op for the tag
			// taxonomy, whose ids never match these category ids.)
			// Embed context ($anonymous) is stricter AND visitor-independent:
			// every restricted category's name is excluded — the response is
			// publicly cacheable, so nothing in it may depend on who asked.
			'exclude'    => $exclude,
		);

		if ( '' !== trim( $pinned ) ) {
			$include = array();
			foreach ( explode( ',', $pinned ) as $slug ) {
				$term = get_term_by( 'slug', sanitize_title( $slug ), $taxonomy );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$include[] = $term->term_id;
				$children  = get_term_children( $term->term_id, $taxonomy );
				if ( ! is_wp_error( $children ) ) {
					$include = array_merge( $include, array_map( 'intval', $children ) );
				}
			}
			if ( ! $include ) {
				return;
			}
			// WP_Term_Query ignores `exclude` as soon as `include` is set, so a
			// pinned category would silently void the exclusion above and name
			// every restricted descendant in the dropdown. Subtract instead.
			$include = array_diff( array_unique( $include ), $term_args['exclude'] );
			if ( ! $include ) {
				return;
			}
			$term_args['include'] = array_values( $include );
		}

		$term_objects = get_terms( $term_args );
		if ( is_wp_error( $term_objects ) || ! $term_objects ) {
			return;
		}

		// With counts, only what this library lists for this visitor. A
		// taxonomy-wide list named every tag on the site, those only locked
		// rows carry included (a padlock row shows none), and the markup
		// carries the tag filter even where it is switched off. Past the
		// counting ceiling there are no counts, and the taxonomy list stands.
		$terms = array();
		foreach ( $term_objects as $t ) {
			if ( is_array( $counts ) && empty( $counts[ $t->slug ] ) ) {
				continue;
			}
			$terms[ $t->slug ] = $t->name;
		}
		if ( ! $terms ) {
			return;
		}
		asort( $terms );

		// Counts come from term_counts(), computed over the same visitor-scoped
		// query as the rows. Deliberately NOT get_terms()' own `count`, which
		// reports the term's GLOBAL total and ignores this library's pin, the
		// visitor's access and any active search — a confidently wrong number,
		// which is worse than none. Null (past the counting ceiling) renders no
		// number rather than a zero.
		$options = array();
		foreach ( $terms as $slug => $name ) {
			$options[] = array(
				'value' => $slug,
				'label' => $name,
				'count' => ( is_array( $counts ) && isset( $counts[ $slug ] ) ) ? (int) $counts[ $slug ] : null,
			);
		}

		self::render_multi(
			array(
				'key'       => ( FileDeck_Post_Type::TAX_CAT === $taxonomy ) ? 'cat' : 'tag',
				'kind'      => 'term',
				'class'     => $class,
				'label'     => $label,
				'all_label' => $all_label,
				'options'   => $options,
				'selected'  => array(),
			)
		);
	}

	/**
	 * The file-type or author filter: the same multi-select as categories and
	 * tags, listing only what the library actually holds.
	 *
	 * Not drawn with fewer than two options, like the year filter: one box to
	 * tick is not a choice, and a library of nothing but PDFs is better off
	 * without a "PDF" filter above it.
	 *
	 * @param string $bucket  'type' or 'author'.
	 * @param array  $options [ { value, label, count|null } ].
	 */
	protected static function render_value_filter( $bucket, $options ) {
		if ( count( $options ) < 2 ) {
			return;
		}
		$type = ( 'type' === $bucket );
		self::render_multi(
			array(
				'key'       => $bucket,
				'kind'      => $bucket,
				'class'     => $type ? 'fdk-filter-type' : 'fdk-filter-author',
				'label'     => $type ? __( 'Filter by file type', 'filedeck' ) : __( 'Filter by author', 'filedeck' ),
				'all_label' => $type ? __( 'All file types', 'filedeck' ) : __( 'All authors', 'filedeck' ),
				'options'   => $options,
				'selected'  => array(),
			)
		);
	}

	/**
	 * Type or author options for a library rendered whole (inline mode),
	 * counted over the rows it lists — which already honour hide_protected,
	 * so a document the visitor will not see is not counted, and one shown
	 * as a padlock row is, exactly as the category counts do. Its type badge
	 * and author are on screen either way.
	 *
	 * @param string $bucket 'type' or 'author'.
	 * @param array  $docs   Doc rows.
	 * @return array
	 */
	protected static function inline_filter_options( $bucket, $docs ) {
		$counts = array();
		foreach ( $docs as $d ) {
			if ( 'type' === $bucket ) {
				$value = isset( $d['family'] ) ? (string) $d['family'] : '';
			} else {
				$value = isset( $d['author_id'] ) ? (int) $d['author_id'] : 0;
			}
			if ( '' === $value || 0 === $value ) {
				continue;
			}
			$counts[ $value ] = isset( $counts[ $value ] ) ? $counts[ $value ] + 1 : 1;
		}
		return self::filter_options( $bucket, $counts );
	}

	/**
	 * Type or author options in server mode, where page 1 does not hold every
	 * document: from the counts term_counts() took over the visitor-scoped
	 * library, or — past the counting ceiling, where there are none — from a
	 * one-row probe per candidate value over the same scope, shown without
	 * numbers. Either way a value only hidden documents have is not offered:
	 * the option itself would say "there is a video in here".
	 *
	 * @param string     $bucket       'type' or 'author'.
	 * @param array      $args         Display args.
	 * @param array|null $server_terms term_counts() output, or null.
	 * @return array
	 */
	protected static function server_filter_options( $bucket, $args, $server_terms ) {
		if ( is_array( $server_terms ) && isset( $server_terms[ $bucket ] ) && is_array( $server_terms[ $bucket ] ) ) {
			return self::filter_options( $bucket, $server_terms[ $bucket ] );
		}

		$base = self::build_query_args( $args );
		if ( ! empty( $args['hide_protected'] ) ) {
			$base = self::apply_visitor_exclusions( $base, ! empty( $args['embed'] ) );
		}

		$stored = array();
		if ( 'type' === $bucket ) {
			$stored     = self::stored_types();
			$candidates = array( 'link', 'other' );
			foreach ( $stored as $value ) {
				$candidates[] = FileDeck_Post_Type::type_family( $value );
			}
			$candidates = array_unique( $candidates );
		} else {
			global $wpdb;
			$candidates = array_map(
				'intval',
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- distinct authors of documents; no core API returns them without loading every post.
					$wpdb->prepare(
						"SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = %s AND post_author > 0 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table name only.
						FileDeck_Post_Type::POST_TYPE,
						self::MAX_FILTER_VALUES + 1
					)
				)
			);
			// More authors than one filter may carry: probing each would be a
			// query per author on every page view of the largest libraries.
			if ( count( $candidates ) > self::MAX_FILTER_VALUES ) {
				return array();
			}
		}

		$present = array();
		foreach ( $candidates as $candidate ) {
			$probe = self::add_pick( $base, $bucket, 'type' === $bucket ? self::family_clause( array( $candidate ), $stored ) : array( $candidate ) );

			$probe['fields']                 = 'ids';
			$probe['posts_per_page']         = 1;
			$probe['no_found_rows']          = true;
			$probe['orderby']                = 'none'; // "Is there one?", so no ranking of the whole library first.
			$probe['update_post_meta_cache'] = false;
			$probe['update_post_term_cache'] = false;
			if ( ( new WP_Query( $probe ) )->posts ) {
				$present[ $candidate ] = 1;
			}
		}
		return self::filter_options( $bucket, $present, false );
	}

	/**
	 * Options for the type or author filter from value => count: families in
	 * their own order (PDF, Word, … Link, Other), authors by display name.
	 * An author with no display name (a deleted account) has nothing to be
	 * listed as and is left out; the documents stay in the library.
	 *
	 * Display names only, never a login or an email: the option label is the
	 * same name the Author column prints.
	 *
	 * @param string $bucket  'type' or 'author'.
	 * @param array  $counts  Value => count.
	 * @param bool   $counted False to show no numbers (probed, not counted).
	 * @return array [ { value, label, count|null } ].
	 */
	protected static function filter_options( $bucket, $counts, $counted = true ) {
		$options = array();
		if ( 'type' === $bucket ) {
			foreach ( FileDeck_Post_Type::type_family_keys() as $family ) {
				if ( ! empty( $counts[ $family ] ) ) {
					$options[] = array(
						'value' => $family,
						'label' => FileDeck_Post_Type::type_family_label( $family ),
						'count' => $counted ? (int) $counts[ $family ] : null,
					);
				}
			}
			return $options;
		}

		$names = array();
		foreach ( $counts as $id => $n ) {
			$id   = (int) $id;
			$name = $id > 0 && $n > 0 ? trim( (string) get_the_author_meta( 'display_name', $id ) ) : '';
			if ( '' !== $name ) {
				$names[ $id ] = $name;
			}
		}
		uasort( $names, 'strnatcasecmp' );
		foreach ( $names as $id => $name ) {
			$options[] = array(
				'value' => (string) $id,
				'label' => $name,
				'count' => $counted ? (int) $counts[ $id ] : null,
			);
		}
		return $options;
	}

	/**
	 * The columns without the descriptive ones (summary, categories, tags) that
	 * are empty for every document listed. Only for a library rendered whole: a
	 * server-mode page cannot see the rows it has not fetched, and its later
	 * pages must keep the columns the first one printed.
	 *
	 * @param string[] $columns Column keys.
	 * @param array[]  $docs    Every document the library lists.
	 * @return string[]
	 */
	public static function drop_empty_columns( $columns, $docs ) {
		$sources = array(
			'excerpt'    => 'excerpt',
			'categories' => 'cats',
			'tags'       => 'tags',
		);
		foreach ( $sources as $col => $key ) {
			if ( ! in_array( $col, $columns, true ) ) {
				continue;
			}
			foreach ( $docs as $d ) {
				if ( ! empty( $d[ $key ] ) ) {
					continue 2;
				}
			}
			$columns = array_values( array_diff( $columns, array( $col ) ) );
		}
		return $columns ? $columns : array( 'title', 'link' );
	}

	/**
	 * The column list a library asked for. A cf: column prints raw post meta to
	 * every viewer, so protected (underscore) keys — file paths, external URLs,
	 * gate state — are never a column, whoever wrote the shortcode.
	 *
	 * @param string $raw Comma-separated column tokens.
	 * @return string[]
	 */
	public static function parse_columns( $raw ) {
		$columns = array();
		foreach ( explode( ',', (string) $raw ) as $col ) {
			$col = trim( $col );
			if ( '' === $col || ( 0 === strpos( $col, 'cf:' ) && is_protected_meta( substr( $col, 3 ), 'post' ) ) ) {
				continue;
			}
			$columns[] = $col;
		}
		return $columns ? $columns : array( 'title', 'link' );
	}

	/**
	 * The built-in, user-selectable columns in display order, keyed by token with
	 * a human label. Single source of truth for the settings column builder and
	 * the header labels. Excludes the internal 'select' checkbox column.
	 *
	 * @return array<string,string>
	 */
	public static function standard_columns() {
		return array(
			'id'         => __( 'ID', 'filedeck' ),
			'image'      => __( 'Image', 'filedeck' ),
			'title'      => __( 'Title', 'filedeck' ),
			'reference'  => __( 'Reference', 'filedeck' ),
			'excerpt'    => __( 'Summary', 'filedeck' ),
			'content'    => __( 'Description', 'filedeck' ),
			'categories' => __( 'Categories', 'filedeck' ),
			'tags'       => __( 'Tags', 'filedeck' ),
			'date'       => __( 'Date', 'filedeck' ),
			'modified'   => __( 'Updated', 'filedeck' ),
			'author'     => __( 'Author', 'filedeck' ),
			'size'       => __( 'Size', 'filedeck' ),
			'type'       => __( 'Type', 'filedeck' ),
			'filename'   => __( 'Filename', 'filedeck' ),
			'downloads'  => __( 'Downloads', 'filedeck' ),
			'views'      => __( 'Views', 'filedeck' ),
			'preview'    => __( 'Preview', 'filedeck' ),
			'link'       => __( 'Download', 'filedeck' ),
		);
	}

	/**
	 * Column header labels, including cf:/tax: dynamic columns.
	 *
	 * @param string $col Column key.
	 * @return string
	 */
	protected static function column_label( $col ) {
		$labels           = self::standard_columns();
		$labels['select'] = '';

		if ( isset( $labels[ $col ] ) ) {
			$label = $labels[ $col ];
		} elseif ( 0 === strpos( $col, 'cf:' ) ) {
			$label = ucwords( str_replace( array( '_', '-' ), ' ', substr( $col, 3 ) ) );
		} elseif ( 0 === strpos( $col, 'tax:' ) ) {
			$tax   = get_taxonomy( substr( $col, 4 ) );
			$label = $tax ? $tax->labels->name : substr( $col, 4 );
		} else {
			$label = $col;
		}

		/**
		 * Filter a column's header label. The Pro custom-fields builder supplies
		 * a defined field's human label for its cf:<key> token (the default
		 * humanization of the raw meta key is only a fallback).
		 *
		 * @param string $label Computed label.
		 * @param string $col   Column token.
		 */
		return (string) apply_filters( 'filedeck_column_label', $label, $col );
	}

	/**
	 * Table layout.
	 *
	 * @param array $rows     Doc rows to render (a folder group, or all docs).
	 * @param array $columns  Column keys.
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 */
	protected static function render_table( $rows, $columns, $args, $features ) {
		// In server mode only columns filedeck/v1/library can ORDER BY are sortable
		// (built-ins + any defined cf:<key>, added via filedeck_server_sortable);
		// inline mode sorts any of these in the DOM, plus every cf:<key> present.
		if ( ! empty( $features['server'] ) ) {
			$sortable = apply_filters( 'filedeck_server_sortable', self::SERVER_SORTABLE, $columns );
		} else {
			$sortable = array( 'title', 'reference', 'date', 'modified', 'size', 'type', 'downloads', 'views', 'filename', 'author', 'id' );
			foreach ( $columns as $col ) {
				if ( 0 === strpos( $col, 'cf:' ) ) {
					$sortable[] = $col;
				}
			}
		}

		$cols = self::table_columns( $columns, $features );
		?>
		<table class="fdk-table">
			<thead>
				<tr>
					<?php foreach ( $cols as $col ) : ?>
						<?php $fdk_sortable = in_array( $col, $sortable, true ); ?>
						<?php // A sortable header stays a column header (aria-sort belongs there) and holds a real button: role="button" on the <th> itself hid the header from the table's semantics and made its aria-sort invalid. ?>
						<th scope="col" data-col="<?php echo esc_attr( $col ); ?>"
							<?php if ( $fdk_sortable ) : ?>
								class="fdk-sortable" aria-sort="none"
							<?php endif; ?>>
							<?php if ( 'select' === $col ) : ?>
								<?php // Ticks every selectable row in THIS table. Inside the folders layout each folder renders its own table, so the box selects that folder — which is what a header control in that position should mean. ?>
								<input type="checkbox" class="fdk-select-all" aria-label="<?php esc_attr_e( 'Select all documents', 'filedeck' ); ?>" />
							<?php elseif ( $fdk_sortable ) : ?>
								<button type="button" class="fdk-sort-btn"><?php echo esc_html( self::label( $col ) ); ?></button>
							<?php else : ?>
								<?php echo esc_html( self::label( $col ) ); ?>
							<?php endif; ?>
						</th>
					<?php endforeach; ?>
				</tr>
				<?php if ( ! empty( $features['filter_row'] ) ) : ?>
					<?php // <td>, not <th>: these cells are controls, not column headers, and must not be announced as the row's headings. ?>
					<tr class="fdk-filter-row">
						<?php foreach ( $cols as $fdk_col ) : ?>
							<td data-col="<?php echo esc_attr( $fdk_col ); ?>">
								<?php
								if ( isset( $features['filter_row'][ $fdk_col ] ) ) {
									echo $features['filter_row'][ $fdk_col ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in render_multi().
								}
								?>
							</td>
						<?php endforeach; ?>
					</tr>
				<?php endif; ?>
			</thead>
			<tbody>
				<?php self::render_rows( $rows, $cols, $args, $features ); ?>
			</tbody>
		</table>
		<?php self::empty_state( $args ); ?>
		<?php
	}

	/**
	 * The hidden empty-state element the JS reveals when nothing matches. The
	 * message lives in its own span so the message swap (default ↔ filtered)
	 * can't wipe the optional CTA link — a customer wrote "kindly let us
	 * know?" into the message with nowhere to click; the link is the
	 * somewhere. Link renders only with BOTH a label and a URL.
	 *
	 * @param array $args Display args.
	 */
	protected static function empty_state( $args, $visible = false ) {
		FileDeck_Templates::render(
			'empty-state',
			array(
				'args'    => $args,
				'msg'     => ! empty( $args['empty_message'] ) ? $args['empty_message'] : __( 'No documents found.', 'filedeck' ),
				// Shown from the first paint when the library has nothing at
				// all — a folders page with no documents used to render as a
				// bare heading and a search box, with no JS-less way to learn
				// it was empty rather than broken.
				'visible' => (bool) $visible,
			)
		);
	}

	/**
	 * Effective table columns after the feature-driven insertions (select
	 * checkbox for zip, preview button). Shared by the table header render and
	 * the fragment row render so fetched rows always match the header.
	 *
	 * @param array $columns  Configured column keys.
	 * @param array $features Feature flags.
	 * @return array
	 */
	protected static function table_columns( $columns, $features ) {
		$cols = array_values( $columns );
		if ( ! empty( $features['zip'] ) ) {
			array_unshift( $cols, 'select' );
		}
		if ( ! empty( $features['preview'] ) && ! in_array( 'preview', $cols, true ) ) {
			// Insert preview before link if present, else append.
			$pos = array_search( 'link', $cols, true );
			if ( false !== $pos ) {
				array_splice( $cols, $pos, 0, array( 'preview' ) );
			} else {
				$cols[] = 'preview';
			}
		}
		return $cols;
	}

	/**
	 * Table body rows (a full page in server mode, everything in inline mode).
	 *
	 * @param array $rows     Doc rows.
	 * @param array $cols     Effective columns (see table_columns()).
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 */
	/**
	 * Extra CSS classes for a library row.
	 *
	 * A seam for modules that want to mark a row without owning the markup —
	 * the premium seen/new markers use it. Free core returns nothing, so the
	 * class attribute is omitted entirely rather than rendering empty.
	 *
	 * @param array $d Row data.
	 * @return string Space-separated classes, or ''.
	 */
	protected static function row_class( $d ) {
		/**
		 * Filter the CSS classes on a library row.
		 *
		 * @param string[] $classes Class names.
		 * @param array    $d       Row data.
		 */
		$classes = (array) apply_filters( 'filedeck_row_class', array(), $d );
		$classes = array_filter( array_map( 'sanitize_html_class', $classes ) );
		return implode( ' ', array_unique( $classes ) );
	}

	protected static function render_rows( $rows, $cols, $args, $features ) {
		foreach ( $rows as $d ) {
			FileDeck_Templates::render(
				'document-row',
				array(
					'd'         => $d,
					'cols'      => $cols,
					'args'      => $args,
					'features'  => $features,
					'row_class' => self::row_class( $d ),
				)
			);
		}
	}

	/**
	 * The three internals a `document-row` template is allowed to call.
	 *
	 * Thin public wrappers rather than making the render internals public
	 * wholesale: what an override may rely on is then an explicit, short list
	 * we can keep working, instead of every protected method becoming API by
	 * accident.
	 *
	 * @param string $col Column key.
	 * @return string Column heading.
	 */
	public static function label( $col ) {
		return self::column_label( $col );
	}

	/**
	 * The sort key for one cell.
	 *
	 * @param array  $d   Row data.
	 * @param string $col Column key.
	 * @return string
	 */
	public static function sort_value( $d, $col ) {
		return self::cell_sort_value( $d, $col );
	}

	/**
	 * Render one built-in cell, so an override can replace some columns and
	 * keep the rest.
	 *
	 * @param array  $d        Row data.
	 * @param string $col      Column key.
	 * @param array  $args     Display args.
	 * @param array  $features Feature flags.
	 */
	public static function cell( $d, $col, $args, $features = array() ) {
		self::render_cell( $d, $col, $args, $features );
	}

	/**
	 * Card layouts: `grid` (balanced card) and `gallery` (thumbnail-forward).
	 *
	 * Both emit `.fdk-cards`, which is what the front-end script appends
	 * server-mode fragments into — the layout-specific class only carries CSS.
	 *
	 * @param array $docs     Doc rows.
	 * @param array $columns  Column keys.
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 */
	protected static function render_grid( $docs, $columns, $args, $features ) {
		$gallery = 'gallery' === $args['layout'];
		?>
		<div class="fdk-cards <?php echo esc_attr( $gallery ? 'fdk-gallery' : 'fdk-grid' ); ?>">
			<?php self::render_cards( $docs, $columns, $args, $features ); ?>
		</div>
		<?php self::empty_state( $args, empty( $docs ) ); ?>
		<?php
	}

	/**
	 * Grid cards (a full page in server mode, everything in inline mode).
	 *
	 * @param array $docs     Doc rows.
	 * @param array $columns  Column keys.
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 */
	protected static function render_cards( $docs, $columns, $args, $features ) {
		$gallery = isset( $args['layout'] ) && 'gallery' === $args['layout'];
		?>
			<?php foreach ( $docs as $d ) : ?>
				<div class="fdk-card<?php echo esc_attr( $gallery ? ' fdk-card--gallery' : '' ); ?>" data-id="<?php echo esc_attr( (string) $d['id'] ); ?>"
					data-date="<?php echo esc_attr( (string) $d['date_iso'] ); ?>"
					data-cats="<?php echo esc_attr( implode( ' ', $d['cat_slugs'] ) ); ?>"
					data-tags="<?php echo esc_attr( implode( ' ', $d['tag_slugs'] ) ); ?>"
					data-family="<?php echo esc_attr( isset( $d['family'] ) ? (string) $d['family'] : '' ); ?>"
					data-author="<?php echo esc_attr( isset( $d['author_id'] ) ? (string) (int) $d['author_id'] : '' ); ?>">
					<?php if ( $d['image'] ) : ?>
						<div class="fdk-card-image"><?php echo wp_kses_post( $d['image'] ); ?></div>
					<?php elseif ( $gallery ) : ?>
						<?php
						// A gallery whose tiles are half-empty looks broken, so every
						// thumbnail-less document still gets a tile: its file-type
						// glyph on a neutral plate. Restricted docs land here too —
						// doc_data() blanks `image` for non-viewers — and must not
						// leak the type, so they show a padlock instead.
						?>
						<div class="fdk-card-image fdk-card-image--plate" aria-hidden="true">
							<span class="fdk-plate-glyph">
								<?php
								if ( ! $d['can_view'] ) {
									echo '&#128274;';
								} else {
									echo esc_html( $d['type'] ? strtoupper( $d['type'] ) : '—' );
								}
								?>
							</span>
						</div>
					<?php endif; ?>
					<h3 class="fdk-card-title">
						<?php if ( ! $d['can_view'] ) : ?>
							<span class="fdk-lock" title="<?php esc_attr_e( 'Restricted', 'filedeck' ); ?>">&#128274;</span>
						<?php endif; ?>
						<?php echo esc_html( $d['title'] ); ?>
						<?php
						// Same seam the table title cell uses, so a "New" marker
						// or a favourites star appears in the card layouts too
						// rather than only in the table.
						$fdk_card_suffix = (string) apply_filters( 'filedeck_title_suffix', '', $d );
						if ( '' !== $fdk_card_suffix ) {
							echo wp_kses_post( $fdk_card_suffix );
						}
						?>
					</h3>
					<?php if ( in_array( 'excerpt', $columns, true ) && $d['excerpt'] ) : ?>
						<p class="fdk-card-excerpt"><?php echo esc_html( wp_strip_all_tags( $d['excerpt'] ) ); ?></p>
					<?php endif; ?>
					<p class="fdk-card-meta">
						<?php if ( $d['type'] ) : ?>
							<span class="fdk-badge"><?php echo esc_html( strtoupper( $d['type'] ) ); ?></span>
						<?php endif; ?>
						<?php if ( $d['size'] ) : ?>
							<span><?php echo esc_html( FileDeck_Post_Type::format_size( $d['size'] ) ); ?></span>
						<?php endif; ?>
					</p>
					<div class="fdk-card-actions">
						<?php
						if ( $features['preview'] && $d['previewable'] ) {
							self::render_preview_btn( $d );
						}
						self::render_link( $d, $args );
						echo self::extra_files_html( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the filter's provider.
						if ( ! empty( $features['share'] ) && class_exists( 'FileDeck_Share' ) ) {
							echo FileDeck_Share::button( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button() escapes every attribute and returns '' for restricted rows.
						}
						?>
					</div>
				</div>
			<?php endforeach; ?>
		<?php
	}

	/**
	 * A sign-in link for a signed-out visitor, above a library they would see
	 * more of once signed in.
	 *
	 * sign_in="auto" (the default) shows it when a row is locked and signing in
	 * could open it, or when the library is scoped to a category kept for
	 * signed-in people (a members' page, whose documents are hidden rather
	 * than listed with a lock). "always" shows it to every signed-out visitor;
	 * "never", or the site setting of that name, turns it off. Never in embed
	 * context, where a sign-in would land in someone else's site.
	 *
	 * @param array $docs Rendered rows.
	 * @param array $args Display args.
	 */
	protected static function sign_in_notice( $docs, $args ) {
		if ( is_user_logged_in() || ! empty( $args['embed'] ) || 'never' === FileDeck_Access::sign_in_mode() ) {
			return;
		}
		$mode = isset( $args['sign_in'] ) && in_array( $args['sign_in'], array( 'auto', 'always', 'never' ), true ) ? $args['sign_in'] : 'auto';
		if ( 'never' === $mode ) {
			return;
		}

		$locked = false;
		foreach ( (array) $docs as $d ) {
			if ( empty( $d['can_view'] ) && FileDeck_Access::sign_in_could_help( (int) $d['id'] ) ) {
				$locked = true;
				break;
			}
		}
		$scoped = false;
		if ( ! $locked && 'auto' === $mode && ! empty( $args['category'] ) ) {
			foreach ( explode( ',', (string) $args['category'] ) as $slug ) {
				$term = get_term_by( 'slug', sanitize_title( $slug ), FileDeck_Post_Type::TAX_CAT );
				if ( $term && ! is_wp_error( $term ) && FileDeck_Access::category_wants_sign_in( (int) $term->term_id ) ) {
					$scoped = true;
					break;
				}
			}
		}
		if ( 'always' !== $mode && ! $locked && ! $scoped ) {
			return;
		}

		/**
		 * Extra markup after the sign-in link (Pro: a single sign-on button).
		 *
		 * @param string $html   Extra HTML, '' by default.
		 * @param string $return Where signing in should come back to.
		 */
		$extra = (string) apply_filters( 'filedeck_sign_in_extra', '', FileDeck_Access::current_url() );
		printf(
			'<p class="fdk-signin">%1$s <a class="fdk-signin-link" href="%2$s">%3$s</a>%4$s</p>',
			esc_html( $locked ? __( 'Members: sign in to open the locked documents.', 'filedeck' ) : __( 'Members: sign in to see your documents.', 'filedeck' ) ),
			esc_url( FileDeck_Access::login_url() ),
			esc_html( FileDeck_Access::login_label() ),
			wp_kses_post( $extra )
		);
	}

	/**
	 * group_by="category": the library as one page of titled sections, one per
	 * category (in Folder order, then alphabetical; uncategorised last as
	 * "Other"), each holding a table or a card grid. One search box and one
	 * set of filters across all of them; the script hides a section whose
	 * rows are all filtered out. A document filed in two categories appears
	 * in both sections, as it does in the folders layout.
	 *
	 * @param array $docs     Doc rows.
	 * @param array $columns  Column keys.
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 */
	protected static function render_grouped( $docs, $columns, $args, $features ) {
		$groups  = array();
		$terms   = array();
		$other   = array();
		$gallery = isset( $args['layout'] ) && 'gallery' === $args['layout'];
		$cards   = self::is_cards( isset( $args['layout'] ) ? $args['layout'] : 'table' );

		// group_by="year": a section per year, newest first, by the document's
		// own date. date_iso comes from FileDeck_Post_Type::date(), so a theme
		// that blanks get_the_date() cannot empty the sections. Within a year
		// the library's own sort order stands.
		if ( isset( $args['group_by'] ) && 'year' === $args['group_by'] ) {
			foreach ( $docs as $d ) {
				$year = (int) substr( (string) $d['date_iso'], 0, 4 );
				if ( $year > 0 ) {
					$groups[ $year ][] = $d;
				} else {
					$other[] = $d;
				}
			}
			krsort( $groups, SORT_NUMERIC );
			foreach ( $groups as $year => $rows ) {
				self::render_group( 'year-' . $year, (string) $year, $rows, $columns, $args, $features, $cards, $gallery );
			}
			if ( $other ) {
				self::render_group( 'undated', __( 'Undated', 'filedeck' ), $other, $columns, $args, $features, $cards, $gallery );
			}
			self::empty_state( $args, empty( $docs ) );
			return;
		}

		// group_by="meeting": a section per meeting, newest first; inside it
		// the agenda, the minutes, then the papers. A row carries its meeting
		// only for a viewer who may open the document (FileDeck_Meetings::row),
		// so a meeting they can open nothing of has no section and its name is
		// not printed; a library that lists locked documents shows those last,
		// under "Other".
		if ( isset( $args['group_by'] ) && 'meeting' === $args['group_by'] ) {
			foreach ( FileDeck_Meetings::sections( $docs ) as $section ) {
				self::render_group( $section['slug'], $section['heading'], $section['rows'], $columns, $args, $features, $cards, $gallery );
			}
			foreach ( $docs as $d ) {
				if ( empty( $d['meeting_id'] ) ) {
					$other[] = $d;
				}
			}
			if ( $other ) {
				self::render_group( 'other', __( 'Other', 'filedeck' ), $other, $columns, $args, $features, $cards, $gallery );
			}
			self::empty_state( $args, empty( $docs ) );
			return;
		}

		foreach ( $docs as $d ) {
			if ( ! $d['cats'] ) {
				$other[] = $d;
				continue;
			}
			foreach ( $d['cats'] as $i => $name ) {
				$tid = isset( $d['cat_ids'][ $i ] ) ? (int) $d['cat_ids'][ $i ] : 0;
				if ( ! $tid ) {
					continue;
				}
				$groups[ $name ][] = $d;
				$terms[ $name ]    = $tid;
			}
		}
		$groups = self::order_folder_groups( $groups, $terms );

		foreach ( $groups as $name => $rows ) {
			$tid  = isset( $terms[ $name ] ) ? (int) $terms[ $name ] : 0;
			$term = $tid ? get_term( $tid, FileDeck_Post_Type::TAX_CAT ) : null;
			self::render_group( ( $term && ! is_wp_error( $term ) ) ? $term->slug : sanitize_title( $name ), $name, $rows, $columns, $args, $features, $cards, $gallery );
		}
		if ( $other ) {
			self::render_group( 'other', __( 'Other', 'filedeck' ), $other, $columns, $args, $features, $cards, $gallery );
		}
		self::empty_state( $args, empty( $docs ) );
	}

	/**
	 * One titled section of a grouped library.
	 *
	 * @param string $slug     Category slug (data-group).
	 * @param string $name     Heading.
	 * @param array  $rows     Doc rows in this group.
	 * @param array  $columns  Column keys.
	 * @param array  $args     Display args.
	 * @param array  $features Feature flags.
	 * @param bool   $cards    Card layout rather than a table.
	 * @param bool   $gallery  Gallery variant of the cards.
	 */
	protected static function render_group( $slug, $name, $rows, $columns, $args, $features, $cards, $gallery ) {
		?>
		<section class="fdk-group" data-group="<?php echo esc_attr( $slug ); ?>">
			<h3 class="fdk-group-title">
				<?php echo esc_html( $name ); ?>
				<span class="fdk-group-count"><?php echo esc_html( (string) count( $rows ) ); ?></span>
			</h3>
			<?php if ( $cards ) : ?>
				<div class="fdk-cards <?php echo esc_attr( $gallery ? 'fdk-gallery' : 'fdk-grid' ); ?>">
					<?php self::render_cards( $rows, $columns, $args, $features ); ?>
				</div>
			<?php else : ?>
				<?php self::render_table( $rows, $columns, $args, $features ); ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Folder layout: collapsible sections per category, each with a table.
	 *
	 * @param array $docs     Doc rows.
	 * @param array $columns  Column keys.
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 */
	protected static function render_folders( $docs, $columns, $args, $features ) {
		$by_term       = array();
		$uncategorized = array();

		foreach ( $docs as $d ) {
			if ( ! $d['cats'] ) {
				$uncategorized[] = $d;
				continue;
			}
			foreach ( $d['cats'] as $i => $name ) {
				$tid = isset( $d['cat_ids'][ $i ] ) ? (int) $d['cat_ids'][ $i ] : 0;
				if ( $tid ) {
					$by_term[ $tid ][] = $d;
				} else {
					// A category we have a name for but no id (shouldn't happen,
					// but a row missing its id must not vanish from the library).
					$uncategorized[] = $d;
				}
			}
		}

		// Every folder that has documents, PLUS the ancestors needed to hang it
		// off. Without the ancestors a sub-folder would render at the top level
		// as though it were unrelated to its parent, which is the flat layout
		// this replaces.
		$terms    = array();
		$children = array();
		$queue    = array_keys( $by_term );
		while ( $queue ) {
			$tid = (int) array_shift( $queue );
			if ( isset( $terms[ $tid ] ) ) {
				continue;
			}
			$term = get_term( $tid, FileDeck_Post_Type::TAX_CAT );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$terms[ $tid ] = $term;
			$parent        = (int) $term->parent;
			$children[ $parent ][] = $tid;
			if ( $parent && ! isset( $terms[ $parent ] ) ) {
				$queue[] = $parent;
			}
		}

		// folder_nav="browse": the same tree, which is also what a visitor
		// without JavaScript gets, but filedeck.js shows one folder at a time
		// under a breadcrumb path. The path is drawn by the script, since it
		// changes on every step; it starts hidden so a no-JS page shows none.
		$browse = isset( $args['folder_nav'] ) && 'browse' === $args['folder_nav'];
		if ( $browse ) {
			printf(
				'<nav class="fdk-folder-crumbs" aria-label="%1$s" data-root-label="%2$s" hidden></nav><div class="fdk-folders" data-folder-nav="browse">',
				esc_attr__( 'Folder path', 'filedeck' ),
				esc_attr__( 'All folders', 'filedeck' )
			);
		} else {
			echo '<div class="fdk-folders">';
		}
		if ( isset( $children[0] ) ) {
			self::render_folder_level( $children[0], $terms, $children, $by_term, $columns, $args, $features, 0 );
		}
		if ( $uncategorized ) {
			self::render_folder( 0, __( 'Other', 'filedeck' ), $uncategorized, array(), $terms, $children, $by_term, $columns, $args, $features, 0 );
		}
		echo '</div>';
		// The per-folder tables each carry an empty element for a filter that
		// leaves a folder bare; this one is for the library as a whole, and is
		// the only one an empty library renders at all.
		self::empty_state( $args, empty( $docs ) );
	}

	/**
	 * Render one level of folders, ordered.
	 *
	 * @param int[] $ids      Term IDs at this level.
	 * @param array $terms    Term objects keyed by id.
	 * @param array $children Child ids keyed by parent id.
	 * @param array $by_term  Doc rows keyed by term id.
	 * @param array $columns  Columns.
	 * @param array $args     Display args.
	 * @param array $features Feature flags.
	 * @param int   $depth    Nesting depth, for the CSS hook.
	 */
	protected static function render_folder_level( $ids, $terms, $children, $by_term, $columns, $args, $features, $depth ) {
		$named = array();
		foreach ( $ids as $tid ) {
			if ( isset( $terms[ $tid ] ) ) {
				$named[ $terms[ $tid ]->name ] = $tid;
			}
		}
		// Reuse the existing ordering rule (Folder order meta, then alphabetical)
		// by handing it the same shape it already takes.
		$ordered = self::order_folder_groups( array_map( function () {
			return array();
		}, $named ), $named );

		foreach ( array_keys( $ordered ) as $name ) {
			$tid = $named[ $name ];
			self::render_folder(
				$tid,
				$name,
				isset( $by_term[ $tid ] ) ? $by_term[ $tid ] : array(),
				isset( $children[ $tid ] ) ? $children[ $tid ] : array(),
				$terms,
				$children,
				$by_term,
				$columns,
				$args,
				$features,
				$depth
			);
		}
	}

	/**
	 * Render one folder — its sub-folders first, then its own documents.
	 *
	 * Sub-folders come first because a folder that opened onto a wall of files
	 * with its sub-folders buried underneath reads as though it had none.
	 *
	 * @param int    $term_id  Category term ID (0 for the "Other" group).
	 * @param string $name     Folder label.
	 * @param array  $rows     Documents filed directly in this folder.
	 * @param int[]  $kids     Child term IDs.
	 * @param array  $terms    Term objects keyed by id.
	 * @param array  $children Child ids keyed by parent id.
	 * @param array  $by_term  Doc rows keyed by term id.
	 * @param array  $columns  Columns.
	 * @param array  $args     Display args.
	 * @param array  $features Feature flags.
	 * @param int    $depth    Nesting depth.
	 */
	protected static function render_folder( $term_id, $name, $rows, $kids, $terms, $children, $by_term, $columns, $args, $features, $depth ) {
		$open           = ! empty( $args['folders_open'] );
		$default_folder = '<span class="fdk-folder-icon" aria-hidden="true">&#128193;</span>';
		$total          = self::folder_total( $term_id, $kids, $children, $by_term, count( $rows ) );

		/**
		 * Filter a folder's icon markup. Pro returns the icon chosen on the
		 * category edit screen (or the default when none is set); free core
		 * returns the default folder glyph.
		 *
		 * @param string $icon    Icon HTML — a span; caller treats it as safe.
		 * @param int    $term_id Category term ID (0 for the "Other" group).
		 */
		$folder_icon = (string) apply_filters( 'filedeck_folder_icon', $default_folder, $term_id );
		?>
		<?php // data-folder is the key a browse-mode link carries (?filedeck_folder=slug): the slug, because it is readable and survives a re-render, where the term id would not mean anything to a visitor. ?>
		<details class="fdk-folder fdk-folder-depth-<?php echo esc_attr( (string) min( $depth, 5 ) ); ?>" data-folder="<?php echo esc_attr( $term_id && isset( $terms[ $term_id ] ) ? $terms[ $term_id ]->slug : '_other' ); ?>" data-folder-name="<?php echo esc_attr( $name ); ?>" <?php echo $open ? 'open' : ''; ?>>
			<summary>
				<?php echo $folder_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon markup from a trusted filter (default glyph or a built-in SVG). ?>
				<?php echo esc_html( $name ); ?>
				<?php // The count includes sub-folders: a parent showing only its direct files reads as nearly empty when everything lives one level down. ?>
				<span class="fdk-folder-count"><?php echo esc_html( (string) $total ); ?></span>
				<?php if ( ! empty( $features['zip'] ) && $total > 0 ) : ?>
					<?php // Ticks this folder's rows and presses the real zip button, so it inherits every gate that button already passes — lead capture, terms, bot check. A second download path would be a second place for those to be forgotten. Nested folders come along, because they are inside this <details>. fdk-dl-button gives it the plugin's own theme-proofed button look; as the browser's bare button it was 21px tall, under WCAG 2.2's 24px target size. ?>
					<button type="button" class="fdk-folder-zip fdk-dl-button"><?php esc_html_e( 'Download all', 'filedeck' ); ?></button>
				<?php endif; ?>
			</summary>
			<div class="fdk-folder-body">
				<?php
				if ( $kids ) {
					self::render_folder_level( $kids, $terms, $children, $by_term, $columns, $args, $features, $depth + 1 );
				}
				if ( $rows ) {
					self::render_table( $rows, $columns, $args, $features );
				}
				?>
			</div>
		</details>
		<?php
	}

	/**
	 * How many documents a folder holds, including everything below it.
	 *
	 * @param int   $term_id  Term id.
	 * @param int[] $kids     Child term ids.
	 * @param array $children Child ids keyed by parent id.
	 * @param array $by_term  Doc rows keyed by term id.
	 * @param int   $direct   Documents filed directly here.
	 * @return int
	 */
	protected static function folder_total( $term_id, $kids, $children, $by_term, $direct ) {
		$total = (int) $direct;
		foreach ( (array) $kids as $kid ) {
			$kid       = (int) $kid;
			$kid_rows  = isset( $by_term[ $kid ] ) ? count( $by_term[ $kid ] ) : 0;
			$kid_kids  = isset( $children[ $kid ] ) ? $children[ $kid ] : array();
			$total    += self::folder_total( $kid, $kid_kids, $children, $by_term, $kid_rows );
		}
		return $total;
	}

	/**
	 * Sort folder groups: alphabetical by default; a category given a
	 * "Folder order" number on its edit screen comes before the unnumbered
	 * ones, lowest number first. Ties and unnumbered categories keep the
	 * alphabetical order — uksort alone isn't stable on PHP < 8.0, so the
	 * pre-sort position breaks ties explicitly. (The "Other" group is
	 * appended by the caller afterwards, so it always stays last.)
	 *
	 * @param array $groups      Doc rows keyed by category name.
	 * @param array $group_terms Term IDs keyed by category name.
	 * @return array The reordered groups.
	 */
	protected static function order_folder_groups( $groups, $group_terms ) {
		ksort( $groups );

		$prime = array_filter( array_map( 'intval', $group_terms ) );
		if ( $prime ) {
			update_termmeta_cache( array_values( $prime ) );
		}
		$order = array();
		$pos   = array();
		$i     = 0;
		foreach ( array_keys( $groups ) as $name ) {
			$term_id        = ! empty( $group_terms[ $name ] ) ? (int) $group_terms[ $name ] : 0;
			$meta           = $term_id ? (string) get_term_meta( $term_id, FileDeck_Post_Type::FOLDER_ORDER_META, true ) : '';
			$order[ $name ] = ( '' === $meta ) ? PHP_INT_MAX : (int) $meta;
			$pos[ $name ]   = $i++;
		}
		uksort(
			$groups,
			function ( $a, $b ) use ( $order, $pos ) {
				if ( $order[ $a ] === $order[ $b ] ) {
					return $pos[ $a ] - $pos[ $b ];
				}
				return ( $order[ $a ] < $order[ $b ] ) ? -1 : 1;
			}
		);

		return $groups;
	}

	/**
	 * Columns whose content must not appear at all for a non-viewer.
	 *
	 * title/link/preview/select carry a padlock instead and are handled
	 * elsewhere; these would otherwise render the document's own content.
	 *
	 * The single expression of the rule, because it has two consumers that
	 * must agree: render_cell(), which blanks the cell body, and sort_value(),
	 * which feeds the same <td>'s data-sort attribute. They did not agree —
	 * a padlocked custom-field cell published its real value in data-sort,
	 * where view-source reads it just fine.
	 *
	 * @param string $col Column key.
	 * @return bool
	 */
	protected static function sensitive_col( $col ) {
		return in_array( $col, array( 'content', 'excerpt', 'filename', 'tags' ), true )
			|| 0 === strpos( $col, 'cf:' )
			|| 0 === strpos( $col, 'tax:' );
	}

	/**
	 * Machine-sortable value for a cell.
	 *
	 * @param array  $d   Doc row.
	 * @param string $col Column key.
	 * @return string
	 */
	protected static function cell_sort_value( $d, $col ) {
		// The sort key is published in the row's data-sort attribute, so it is
		// as public as the cell body. Most columns are safe because build_row()
		// already blanks them for a non-viewer, but the cf: branch below reads
		// postmeta directly and bypassed that — the padlocked cell and its own
		// data-sort disagreed, and the attribute won.
		if ( empty( $d['can_view'] ) && self::sensitive_col( $col ) ) {
			return '';
		}
		switch ( $col ) {
			case 'size':
			case 'downloads':
			case 'views':
			case 'id':
				return (string) $d[ $col ];
			case 'reference':
				return strtolower( (string) $d['reference'] );
			case 'date':
				return $d['date_iso'];
			case 'modified':
				// Sort chronologically, not by the localized display string.
				return $d['modified_iso'];
			default:
				if ( 0 === strpos( $col, 'cf:' ) ) {
					$key  = substr( $col, 3 );
					$sort = apply_filters( 'filedeck_cf_sort', null, $key, $d );
					if ( null !== $sort ) {
						return (string) $sort;
					}
					return strtolower( (string) get_post_meta( $d['id'], $key, true ) );
				}
				$val = isset( $d[ $col ] ) && is_string( $d[ $col ] ) ? $d[ $col ] : '';
				return strtolower( wp_strip_all_tags( $val ) );
		}
	}

	/**
	 * Render one cell.
	 *
	 * @param array  $d        Doc row.
	 * @param string $col      Column key.
	 * @param array  $args     Display args.
	 * @param array  $features Feature flags.
	 */
	protected static function render_cell( $d, $col, $args, $features = array() ) {
		// A restricted row must not leak document content through any column:
		// title/link/preview/select show a padlock elsewhere, but excerpt, body,
		// filename, tags and dynamic custom-field / taxonomy columns would
		// otherwise render in full. Blank those for non-viewers.
		if ( empty( $d['can_view'] ) && self::sensitive_col( $col ) ) {
			echo '<span class="fdk-cell-locked" aria-hidden="true">—</span>';
			return;
		}

		// Dynamic custom-field / taxonomy columns.
		if ( 0 === strpos( $col, 'cf:' ) ) {
			$key = substr( $col, 3 );
			/**
			 * Filter the rendered HTML of a custom-field cell. The Pro fields
			 * builder returns type-formatted output (dates, booleans, links, user
			 * names, multi-select joins); null falls back to the raw stored value.
			 * Access is already enforced above — this only fires for viewers.
			 *
			 * @param string|null $html Rendered cell HTML, or null for the default.
			 * @param string      $key  Meta key (the cf: token minus its prefix).
			 * @param array       $d    Doc row.
			 */
			$html = apply_filters( 'filedeck_cf_cell', null, $key, $d );
			if ( null !== $html ) {
				echo wp_kses_post( (string) $html );
				return;
			}
			echo esc_html( (string) get_post_meta( $d['id'], $key, true ) );
			return;
		}
		if ( 0 === strpos( $col, 'tax:' ) ) {
			$terms = get_the_terms( $d['id'], substr( $col, 4 ) );
			echo esc_html( ( $terms && ! is_wp_error( $terms ) ) ? implode( ', ', wp_list_pluck( $terms, 'name' ) ) : '' );
			return;
		}

		switch ( $col ) {
			case 'select':
				if ( $d['can_view'] && $d['file_id'] ) {
					printf( '<input type="checkbox" class="fdk-select" value="%s" aria-label="%s" />', esc_attr( (string) $d['id'] ), esc_attr__( 'Select document', 'filedeck' ) );
				}
				break;
			case 'id':
				echo esc_html( (string) $d['id'] );
				break;
			case 'image':
				if ( ! empty( $args['image_lightbox'] ) && ! empty( $d['image_zoom'] ) && $d['image'] ) {
					// No-JS fallback: the anchor opens the full-size image itself.
					printf(
						'<a class="fdk-img-zoom" href="%s" aria-label="%s">%s</a>',
						esc_url( $d['image_zoom'] ),
						esc_attr( sprintf( /* translators: %s: document title */ __( 'View image: %s', 'filedeck' ), $d['title'] ) ),
						wp_kses_post( $d['image'] )
					);
					break;
				}
				echo wp_kses_post( $d['image'] );
				break;
			case 'title':
				if ( ! $d['can_view'] ) {
					printf( '<span class="fdk-lock" title="%s">&#128274;</span> %s', esc_attr__( 'Restricted', 'filedeck' ), esc_html( $d['title'] ) );
					break;
				}
				$title_link = isset( $args['title_link'] ) ? $args['title_link'] : 'single';
				// Hidden document pages: a library never sends anyone to one.
				// The title downloads the file, or is plain text with no file.
				if ( 'none' !== $title_link && FileDeck_Single::pages_hidden() ) {
					$title_link = $d['dl_url'] ? 'download' : 'none';
				}
				if ( 'download' === $title_link && $d['dl_url'] ) {
					// fdk-title-dl + data-doc: the download gates (bot check,
					// form, terms, lead capture) take this click the way they
					// take the Download button's, instead of the visitor
					// landing on the endpoint's refusal. Not fdk-dl, which
					// would style the title as a download link. Opens where
					// the Download button would.
					$fdk_title_tab = ( ! empty( $args['new_tab'] ) || ( isset( $d['delivery'] ) && 'inline' === $d['delivery'] ) ) ? ' target="_blank" rel="noopener"' : '';
					printf(
						'<a class="fdk-title-dl" href="%s" data-doc="%s" data-title="%s"%s>%s</a>',
						esc_url( $d['dl_url'] ),
						esc_attr( (string) $d['id'] ),
						esc_attr( $d['title'] ),
						$fdk_title_tab, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- one of two fixed strings above.
						esc_html( $d['title'] )
					);
				} elseif ( 'none' === $title_link ) {
					echo esc_html( $d['title'] );
				} else {
					printf( '<a href="%s">%s</a>', esc_url( $d['permalink'] ), esc_html( $d['title'] ) );
				}
				/**
				 * Markup appended inside the title cell — a real element, not a
				 * CSS pseudo-element, so a "New" marker is announced to screen
				 * readers rather than being decoration only sighted users get.
				 *
				 * @param string $suffix Default ''.
				 * @param array  $d      Row data.
				 */
				$fdk_suffix = (string) apply_filters( 'filedeck_title_suffix', '', $d );
				if ( '' !== $fdk_suffix ) {
					echo wp_kses_post( $fdk_suffix );
				}
				break;
			case 'excerpt':
				echo esc_html( wp_strip_all_tags( $d['excerpt'] ) );
				break;
			case 'content':
				echo wp_kses_post( $d['content'] );
				break;
			case 'categories':
				if ( ! empty( $features['clickcat'] ) ) {
					$links = array();
					foreach ( $d['cats'] as $i => $name ) {
						// Real taxonomy-archive URL so crawlers, screen readers and
						// no-JS visitors get a working link; JS intercepts the click
						// to filter in place (see filedeck.js).
						$term_id   = isset( $d['cat_ids'][ $i ] ) ? (int) $d['cat_ids'][ $i ] : 0;
						$term_link = $term_id ? get_term_link( $term_id, FileDeck_Post_Type::TAX_CAT ) : '';
						$href      = ( $term_link && ! is_wp_error( $term_link ) ) ? $term_link : '#';
						$links[]   = sprintf(
							'<a href="%s" class="fdk-cat fdk-cat-link" data-cat="%s">%s</a>',
							esc_url( $href ),
							esc_attr( $d['cat_slugs'][ $i ] ),
							esc_html( $name )
						);
					}
					echo wp_kses_post( implode( ' ', $links ) );
				} else {
					$pills = array();
					foreach ( $d['cats'] as $name ) {
						$pills[] = '<span class="fdk-cat">' . esc_html( $name ) . '</span>';
					}
					echo wp_kses_post( implode( ' ', $pills ) );
				}
				break;
			case 'tags':
				echo esc_html( implode( ', ', $d['tags'] ) );
				break;
			case 'date':
				echo esc_html( $d['date'] );
				break;
			case 'modified':
				echo esc_html( $d['modified'] );
				break;
			case 'author':
				echo esc_html( $d['author'] );
				break;
			case 'size':
				echo esc_html( FileDeck_Post_Type::format_size( $d['size'] ) );
				break;
			case 'type':
				echo $d['type'] ? '<span class="fdk-badge">' . esc_html( strtoupper( $d['type'] ) ) . '</span>' : '—';
				break;
			case 'filename':
				if ( ! $d['filename'] ) {
					echo '—';
				} elseif ( isset( $args['filename_link'] ) && 'download' === $args['filename_link'] && $d['can_view'] && $d['dl_url'] ) {
					printf( '<a href="%s">%s</a>', esc_url( $d['dl_url'] ), esc_html( $d['filename'] ) );
				} else {
					echo esc_html( $d['filename'] );
				}
				break;
			case 'reference':
				echo '' !== $d['reference'] ? '<span class="fdk-ref">' . esc_html( $d['reference'] ) . '</span>' : '—';
				break;
			case 'downloads':
				echo esc_html( (string) $d['downloads'] );
				break;
			case 'views':
				// Only meaningful where views are actually recorded. Rendering a
				// confident 0 on a site with logging off would read as "nobody
				// looked at this", which is a different and untrue claim.
				if ( class_exists( 'FileDeck_Log' ) && FileDeck_Log::enabled() ) {
					echo esc_html( number_format_i18n( (int) $d['views'] ) );
				} else {
					echo '<span class="fdk-muted">&mdash;</span>';
				}
				break;
			case 'preview':
				if ( $d['previewable'] ) {
					self::render_preview_btn( $d );
				} else {
					echo '—';
				}
				break;
			case 'link':
				self::render_link( $d, $args );
				echo self::extra_files_html( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the filter's provider.
				if ( ! empty( $features['share'] ) && class_exists( 'FileDeck_Share' ) ) {
					// button() returns '' for a restricted row, and escapes
					// every attribute itself.
					echo FileDeck_Share::button( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				break;
		}
	}

	/**
	 * Preview button.
	 *
	 * @param array $d Doc row.
	 */
	protected static function render_preview_btn( $d ) {
		$source = self::preview_source( $d );
		$src    = $source['src'];
		$kind   = $source['kind'];

		// No renderable source (a protected Office file whose external viewers
		// are blocked) — no button; the row's download link still stands.
		if ( '' === $src ) {
			return;
		}

		// Inline SVG eye, not the eye emoji — emoji glyphs render differently on
		// every platform and cheapen the row.
		printf(
			'<button type="button" class="fdk-preview-btn" data-src="%s" data-kind="%s" aria-label="%s"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>%s</button>',
			esc_url( $src ),
			esc_attr( $kind ),
			esc_attr( sprintf( /* translators: %s document title */ __( 'Preview %s', 'filedeck' ), $d['title'] ) ),
			esc_html__( 'Preview', 'filedeck' )
		);
	}

	/**
	 * Resolve the (kind, src) pair used to render a document preview — both the
	 * lightbox button and the inline embed go through here, so a document
	 * previews identically however it is shown, with the same access-guarded
	 * URL.
	 *
	 * @param array  $d       Doc row (from doc_data()).
	 * @param string $engine  Viewer engine override ('' = site default / auto).
	 * @param string $context 'preview' (lightbox, the default) or 'embed'
	 *                        (inline embed) — engines that need to hydrate a
	 *                        whole viewer (Pro's pdfjs) only claim the embed.
	 * @return array{kind:string,src:string} 'kind' is
	 *                                       image|audio|video|iframe|pdfjs.
	 *                                       'src' is '' when nothing can render
	 *                                       (callers fall back to the download
	 *                                       link).
	 */
	public static function preview_source( $d, $engine = '', $context = 'preview' ) {
		$file_id = isset( $d['file_id'] ) ? (int) $d['file_id'] : 0;
		$src     = ! empty( $d['file_url'] ) ? $d['file_url'] : ( isset( $d['external'] ) ? $d['external'] : '' );
		$kind    = 'iframe';
		$type    = strtolower( isset( $d['type'] ) ? (string) $d['type'] : '' );

		// External documents from a known provider (Google Docs/Sheets/Slides,
		// Drive, YouTube, Vimeo): swap the pasted share/watch URL for the
		// provider's embeddable form — the raw link refuses framing.
		if ( ! $file_id && '' !== $src ) {
			$normalized = self::external_embed_url( $src );
			if ( '' !== $normalized ) {
				$src = $normalized;
			}
			return array(
				'kind' => $kind,
				'src'  => $src,
			);
		}

		// A vaulted file's public uploads URL is dead (the vault denies it) —
		// preview through a signed, expiring URL to the download route. A
		// view-only row already carries its inline /view route as file_url
		// (the watermark-stamped, metered stream), so it keeps that — but it
		// IS vaulted, so it still counts as protected for the external-viewer
		// rule below.
		//
		// A share link rather than a page link, deliberately: the gates are for
		// downloading, and a public document's preview loads its file straight
		// from uploads without meeting any of them. A page link would leave a
		// restricted document's preview refused on any site with terms or lead
		// capture switched on, while every public document's still opened.
		//
		// But a share link is a download in all but name: whoever holds it
		// gets the whole file for its lifetime, past the terms, lead capture,
		// the form and bot checks and the download quota. So one is made only
		// for a visitor those gates would let through
		// (FileDeck_REST::plain_file_allowed(), the rule the document page's
		// own preview and every other route-less surface share). Anyone else
		// gets no preview, and the row's download link, which meets the gates,
		// stays. A writer's [filedeck enable_preview="1"] or [filedeck_embed]
		// handed one to every member who opened the page.
		$protected = false;
		$gated     = false;
		$rendering = '';
		if ( $file_id && ! empty( $d['id'] )
			&& class_exists( 'FileDeck_Files' ) && FileDeck_Files::is_protected_doc( (int) $d['id'] ) ) {
			$protected = true;
			if ( empty( $d['view_only'] ) ) {
				if ( FileDeck_REST::plain_file_allowed( (int) $d['id'] ) ) {
					FileDeck_Files::keep_out_of_shared_caches();
					$src = FileDeck_Files::signed_url( (int) $d['id'] );
				} else {
					$gated = true;
				}
			}
		}

		// A public document whose file sits in a folder the web server refuses
		// to serve directly (another plugin's private folder): its uploads URL
		// answers 403, so preview it through the download route, which streams
		// it. With Pro, through a share link for the reason given above: a
		// public document's preview meets none of the download gates.
		if ( ! $protected && $file_id && ! empty( $d['id'] ) && empty( $d['view_only'] )
			&& '' !== FileDeck_REST::refused_file_path( $file_id, $src ) ) {
			if ( class_exists( 'FileDeck_Files' ) && FileDeck_REST::plain_file_allowed( (int) $d['id'] ) ) {
				FileDeck_Files::keep_out_of_shared_caches();
				$src = FileDeck_Files::signed_url( (int) $d['id'] );
			} elseif ( class_exists( 'FileDeck_Files' ) ) {
				$gated = true;
			} else {
				$src = rest_url( 'filedeck/v1/download/' . (int) $d['id'] );
			}
		}

		if ( in_array( $type, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg' ), true ) ) {
			$kind = 'image';
		} elseif ( in_array( $type, array( 'mp3', 'wav', 'ogg' ), true ) ) {
			$kind = 'audio';
		} elseif ( in_array( $type, array( 'mp4', 'webm', 'mov' ), true ) ) {
			$kind = 'video';
		} elseif ( in_array( $type, array( 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf' ), true ) ) {
			/**
			 * A PDF of an Office file, served from this site. The premium build
			 * keeps one for each Office document when its owner asks for that;
			 * free core has none, so the external viewers below stand.
			 *
			 * The rendering previews as the PDF it is, and counts as protected
			 * whatever its document: it exists so that no third party need fetch
			 * the file, so it never goes to an external viewer either.
			 *
			 * @param string $rendering The rendering's address, or ''.
			 * @param array  $d         Doc row.
			 */
			$rendering = 'pdf' === $type ? '' : (string) apply_filters( 'filedeck_office_rendering', '', $d );
			if ( '' !== $rendering ) {
				$src       = $rendering;
				$type      = 'pdf';
				$protected = true;
			}

			$engine = self::resolve_engine( $engine, $type, $context );

			// External viewer services (Microsoft/Google) fetch the document
			// from their own servers: handing them a protected file both
			// discloses it to a third party and breaks once the signed URL
			// expires. Blocked by default; a site owner who accepts the
			// disclosure can allow it.
			if ( $protected && in_array( $engine, array( 'office', 'google' ), true ) ) {
				/**
				 * Allow external viewer services to render protected files.
				 *
				 * @param bool   $allow  Default false.
				 * @param int    $doc_id Document ID.
				 * @param string $engine Resolved engine ('office'|'google').
				 */
				if ( ! apply_filters( 'filedeck_external_viewer_for_protected', false, (int) $d['id'], $engine ) ) {
					$engine = 'pdf' === $type ? 'native' : '';
				}
			}

			if ( 'pdf' === $type ) {
				if ( 'google' === $engine ) {
					$src = 'https://docs.google.com/viewer?embedded=true&url=' . rawurlencode( $src );
				} elseif ( 'pdfjs' === $engine ) {
					// Pro's self-hosted viewer hydrates a container from the raw
					// (or signed/streamed) URL — no wrapping, different kind.
					$kind = 'pdfjs';
				}
				// Anything else: the browser's built-in viewer renders the URL as-is.
			} elseif ( '' === $engine ) {
				// Office file with no permitted external viewer: browsers cannot
				// render it natively — no source, callers fall back to download.
				$src = '';
			} elseif ( 'google' === $engine ) {
				$src = 'https://docs.google.com/viewer?embedded=true&url=' . rawurlencode( $src );
			} else {
				// Microsoft Office Web Viewer renders public Office file URLs.
				$src = 'https://view.officeapps.live.com/op/embed.aspx?src=' . rawurlencode( $src );
			}
		}

		// A gate stands between this visitor and the file, and no rendering
		// of its own took its place: nothing to preview.
		if ( $gated && '' === $rendering ) {
			$src = '';
		}

		return array(
			'kind' => $kind,
			'src'  => $src,
		);
	}

	/**
	 * Resolve which viewer engine renders a PDF/Office document.
	 *
	 * Precedence: explicit per-embed value → the site-wide Settings default →
	 * auto. Then clamped to what can actually render the type: the Office
	 * viewer cannot render PDFs, browsers cannot render Office files natively
	 * (choosing "native" for an Office file means "no external services", which
	 * renders nothing and falls back to the download link).
	 *
	 * @param string $engine  Requested engine ('', 'native', 'office',
	 *                        'google', 'pdfjs').
	 * @param string $type    File extension.
	 * @param string $context 'preview' (lightbox) or 'embed' (inline embed).
	 * @return string Resolved engine: pdf → 'native'|'google' (premium claims
	 *                'pdfjs' via the filter); office → 'office'|'google'|''.
	 */
	protected static function resolve_engine( $engine, $type, $context = 'preview' ) {
		$known  = array( 'native', 'office', 'google', 'pdfjs' );
		$engine = strtolower( (string) $engine );
		if ( ! in_array( $engine, $known, true ) ) {
			$settings = FileDeck_Settings::get();
			$engine   = isset( $settings['embed_engine'] ) ? (string) $settings['embed_engine'] : 'auto';
			if ( ! in_array( $engine, $known, true ) ) {
				$engine = 'auto';
			}
		}
		$requested = $engine;

		if ( 'pdf' === $type ) {
			$engine = 'google' === $engine ? 'google' : 'native';
		} else {
			// Office types. 'native' deliberately maps to '' (no external
			// service, nothing renders) — that is the privacy mode, not a bug.
			// A 'pdfjs' request on an Office file resolves like auto.
			if ( 'native' === $engine ) {
				$engine = '';
			} elseif ( 'google' !== $engine ) {
				$engine = 'office';
			}
		}

		/**
		 * Filter the resolved viewer engine. Free core clamps to the sets
		 * above ('pdfjs' resolves to 'native' without the premium build);
		 * the premium PDF.js module claims a PDF back from the clamp when
		 * 'pdfjs' was requested for an inline embed.
		 *
		 * @param string $engine    Resolved engine.
		 * @param string $type      File extension.
		 * @param string $requested Requested engine before clamping (per-embed
		 *                          att or the site default).
		 * @param string $context   'preview' or 'embed'.
		 */
		return (string) apply_filters( 'filedeck_embed_engine', $engine, $type, $requested, $context );
	}

	/**
	 * Which known embeddable provider an external URL belongs to.
	 *
	 * @param string $url External URL.
	 * @return string 'google' | 'youtube' | 'vimeo' | ''.
	 */
	public static function external_embed_provider( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( 'docs.google.com' === $host || 'drive.google.com' === $host ) {
			return 'google';
		}
		if ( in_array( $host, array( 'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtube-nocookie.com', 'youtube-nocookie.com' ), true ) ) {
			return 'youtube';
		}
		if ( in_array( $host, array( 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com' ), true ) ) {
			return 'vimeo';
		}
		return '';
	}

	/**
	 * Normalize an external share/watch URL to its provider's embeddable form.
	 *
	 * A pasted Google Docs /edit link, a YouTube watch URL or a vimeo.com page
	 * URL all refuse framing — each provider has a dedicated embed URL that
	 * does not. Pure string → string (no post/meta reads), so the integration
	 * suite asserts it directly.
	 *
	 * @param string $url External URL.
	 * @return string Embeddable https URL, or '' when the URL is not from a
	 *                known provider / not a recognisable document link.
	 */
	public static function external_embed_url( $url ) {
		$url      = trim( (string) $url );
		$provider = self::external_embed_provider( $url );
		if ( '' === $provider ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( 'google' === $provider ) {
			// Published-to-web and already-embeddable URLs pass through.
			if ( preg_match( '#^/(document|spreadsheets|presentation)/d/e/#', $path )
				|| preg_match( '#/(preview|embed|pub|pubhtml)/?$#', $path ) ) {
				return $url;
			}
			if ( 'docs.google.com' === $host && preg_match( '#^/(document|spreadsheets|presentation)/d/([a-zA-Z0-9_-]+)#', $path, $m ) ) {
				$suffix = 'presentation' === $m[1] ? 'embed' : 'preview';
				return 'https://docs.google.com/' . $m[1] . '/d/' . $m[2] . '/' . $suffix;
			}
			if ( 'drive.google.com' === $host ) {
				if ( preg_match( '#^/file/d/([a-zA-Z0-9_-]+)#', $path, $m ) ) {
					return 'https://drive.google.com/file/d/' . $m[1] . '/preview';
				}
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
				if ( '/open' === rtrim( $path, '/' ) && ! empty( $q['id'] ) && preg_match( '#^[a-zA-Z0-9_-]+$#', (string) $q['id'] ) ) {
					return 'https://drive.google.com/file/d/' . $q['id'] . '/preview';
				}
			}
			return '';
		}

		if ( 'youtube' === $provider ) {
			$video = '';
			if ( 'youtu.be' === $host ) {
				preg_match( '#^/([a-zA-Z0-9_-]{6,})#', $path, $m );
				$video = isset( $m[1] ) ? $m[1] : '';
			} elseif ( preg_match( '#^/(embed|shorts|live|v)/([a-zA-Z0-9_-]{6,})#', $path, $m ) ) {
				$video = $m[2];
			} else {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
				if ( ! empty( $q['v'] ) && preg_match( '#^[a-zA-Z0-9_-]{6,}$#', (string) $q['v'] ) ) {
					$video = (string) $q['v'];
				}
			}
			return '' !== $video ? 'https://www.youtube-nocookie.com/embed/' . $video : '';
		}

		// Vimeo.
		if ( 'player.vimeo.com' === $host ) {
			return preg_match( '#^/video/\d+#', $path ) ? $url : '';
		}
		return preg_match( '#^/(?:[a-z]+/)?(\d{6,})#', $path, $m )
			? 'https://player.vimeo.com/video/' . $m[1]
			: '';
	}

	/**
	 * Render one document's download link, gated and decorated exactly as a
	 * library row's is.
	 *
	 * Standalone surfaces ([filedeck_download]) used to hand-build this: their
	 * own status/password/can_view checks and a literal filedeck/v1/download
	 * URL. That drifted twice over — the checks never learned about expiry, and
	 * the hand-built URL bypassed the filedeck_doc_row filter, so a view-only
	 * document was offered a Download button that the route then refused. Going
	 * through validate() + doc_data() + render_link() means those surfaces
	 * inherit every gate and every rewrite automatically.
	 *
	 * @param int   $post_id Document ID.
	 * @param array $args    Link args: link_style, dl_text, new_tab; card (bool)
	 *                       draws the link inside a card with the document's
	 *                       title, file type and size.
	 * @return string Link markup, the padlock, or '' when there is nothing to link.
	 */
	public static function download_link( $post_id, $args = array() ) {
		$post_id = (int) $post_id;
		$post    = $post_id ? get_post( $post_id ) : null;

		// An unpublished document renders nothing at all, not a padlock — the
		// padlock is for "exists but not for you", and these surfaces are placed
		// by hand on a page that should simply stay quiet.
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return '';
		}

		$d = self::doc_data( $post, true === FileDeck_REST::validate( $post_id ) );

		// Nothing to offer at all (no file, no external URL) — render nothing
		// rather than a dead button. A restricted document still padlocks below.
		if ( ! empty( $d['can_view'] ) && ! $d['file_id'] && '' === (string) $d['external'] ) {
			return '';
		}

		self::$needs_assets = true;

		ob_start();
		self::render_link( $d, is_array( $args ) ? $args : array() );
		$html = (string) ob_get_clean();

		// The card is for a document this visitor can open. Anyone else gets
		// exactly what the button gives them, the bare padlock: a card would
		// print the title, and a document kept for named people must not tell
		// everyone else what it is called (the listings drop those rows from
		// the query for the same reason — see FileDeck_Query).
		if ( ! empty( $args['card'] ) && ! empty( $d['dl_url'] ) ) {
			$html = self::download_card( $d, $html );
		} elseif ( ! empty( $d['dl_url'] ) ) {
			// A bare link has no root to carry the look, and gets one only when
			// there is a look to carry.
			$look = self::surface_attrs();
			$html = '' === $look ? $html : '<span class="fdk-download-link"' . $look . '>' . $html . '</span>';
		}

		// A link, not the padlock: take it through the download gates. A card
		// goes through whole, so the gate's dialog stands in front of its button.
		return empty( $d['dl_url'] ) ? $html : self::gate_root( $html );
	}

	/**
	 * A download link inside a small card: the title, the file type and size,
	 * and the link. Only ever called for a document the visitor can open.
	 *
	 * @param array  $d    Doc row (doc_data()).
	 * @param string $link Escaped link markup (render_link()).
	 * @return string
	 */
	protected static function download_card( $d, $link ) {
		$meta = '';
		if ( '' !== (string) $d['type'] ) {
			$meta .= '<span class="fdk-badge">' . esc_html( FileDeck_Post_Type::type_label( (string) $d['type'] ) ) . '</span>';
		}
		if ( $d['size'] ) {
			$meta .= ' <span class="fdk-download-card-size">' . esc_html( FileDeck_Post_Type::format_size( (int) $d['size'] ) ) . '</span>';
		}

		return '<div class="fdk-download-card"' . self::surface_attrs() . '>'
			. '<div class="fdk-download-card-body">'
			. '<p class="fdk-download-card-title">' . esc_html( $d['title'] ) . '</p>'
			. ( '' !== $meta ? '<p class="fdk-download-card-meta">' . $meta . '</p>' : '' )
			. '</div>'
			. '<div class="fdk-download-card-action">' . $link . '</div>' // Escaped by render_link().
			. '</div>';
	}

	/**
	 * Whether a download gate (lead form, terms, form, bot check) stands
	 * between this visitor and a download right now — the test gate_root()
	 * draws its dialogs on. Per visitor: a gate already passed adds nothing.
	 *
	 * @param bool|null  $lead_gated Lead capture on (null = read it).
	 * @param array|null $gate_data  Gate data from filedeck_library_data (null = read it).
	 * @return bool
	 */
	public static function download_gated( $lead_gated = null, $gate_data = null ) {
		if ( null === $lead_gated ) {
			$lead_gated = class_exists( 'FileDeck_Leads' ) && FileDeck_Leads::enabled();
		}
		if ( null === $gate_data ) {
			$gate_data = (array) apply_filters( 'filedeck_library_data', array(), array() );
		}
		return $lead_gated || array() !== $gate_data;
	}

	/**
	 * Wrap a download link that stands outside a library in what the download
	 * gates need, when any gate is on.
	 *
	 * With lead capture, the terms, the form gate or the bot check switched
	 * on, the download route refuses a link that has not been through them
	 * ("provide your details first", "accept the terms first", …). A library
	 * routes each click through the gate's dialog first. A link standing on
	 * its own had nothing to do that: first the single document page, whose
	 * button was a permanent dead end until it got this wrapper, then
	 * [filedeck_download] and an embed's download link. That includes a
	 * restricted document's page link, which meets the gates like any other
	 * (FileDeck_Files::page_url()).
	 *
	 * The wrapper is a minimal .filedeck root carrying the same data
	 * attributes and dialogs a library renders, so filedeck.js intercepts the
	 * click, runs the gate, and then proceeds to the download. The links inside
	 * must be a.fdk-dl carrying data-doc, as render_link() draws them.
	 *
	 * @param string $inner Escaped markup holding the link(s).
	 * @param string $class Wrapper class. With '', markup no gate needs is
	 *                      returned as it came, unwrapped.
	 * @return string
	 */
	public static function gate_root( $inner, $class = '' ) {
		$lead_gated = class_exists( 'FileDeck_Leads' ) && FileDeck_Leads::enabled();
		$gate_data  = (array) apply_filters( 'filedeck_library_data', array(), array() );

		if ( ! self::download_gated( $lead_gated, $gate_data ) ) {
			return '' === $class ? $inner : '<div class="' . esc_attr( $class ) . '"' . self::surface_attrs() . '>' . $inner . '</div>';
		}

		self::$needs_assets = true;

		$attrs = '';
		foreach ( $gate_data as $gate_key => $gate_value ) {
			$attrs .= sprintf(
				' data-%s="%s"',
				esc_attr( sanitize_key( $gate_key ) ),
				esc_attr( (string) $gate_value )
			);
		}
		if ( $lead_gated ) {
			$attrs .= ' data-leads="1" data-lead-url="' . esc_url( rest_url( 'filedeck/v1/lead' ) ) . '"';
		}
		// The gates' own requests (leaving details, accepting the terms) must
		// reach their routes as this signed-in visitor, not as user 0 — see the
		// same attribute on the library root.
		if ( is_user_logged_in() ) {
			$attrs .= ' data-rest-nonce="' . esc_attr( self::rest_nonce() ) . '"';
		}

		$html = '<div class="' . esc_attr( '' === $class ? 'fdk-gate filedeck' : $class . ' filedeck' ) . '" data-layout="table" data-per-page="1"' . $attrs . self::surface_attrs() . '>' . $inner;
		if ( $lead_gated ) {
			// Namespaced per render, the same way the library shell does it: a
			// page can hold several of these, and duplicate ids would break both
			// aria-labelledby and the input labels.
			//
			// No aria-modal="true" here either — see the note on the library's
			// dialogs: the JS sets initial focus and closes on Escape but does
			// not trap Tab or restore focus on close, so asserting an inert
			// background would be a promise the code does not keep.
			// role="dialog" plus the name is the honest subset.
			$uid = 'fdk-' . wp_generate_uuid4();

			$html .= '<div class="fdk-modal fdk-lead-modal" role="dialog" aria-labelledby="' . esc_attr( $uid . '-lead-title' ) . '" hidden>'
				. '<div class="fdk-modal-box">'
				. '<button type="button" class="fdk-modal-close" aria-label="' . esc_attr__( 'Close', 'filedeck' ) . '">&times;</button>'
				. '<h3 id="' . esc_attr( $uid . '-lead-title' ) . '">' . esc_html__( 'Enter your details to download', 'filedeck' ) . '</h3>'
				. '<form class="fdk-lead-form">'
				. '<input type="text" name="name" id="' . esc_attr( $uid . '-lead-name' ) . '" aria-label="' . esc_attr__( 'Name', 'filedeck' ) . '" autocomplete="name" placeholder="' . esc_attr__( 'Name', 'filedeck' ) . '" required />'
				. '<input type="email" name="email" id="' . esc_attr( $uid . '-lead-email' ) . '" aria-label="' . esc_attr__( 'Email', 'filedeck' ) . '" autocomplete="email" placeholder="' . esc_attr__( 'Email', 'filedeck' ) . '" required />'
				. '<button type="submit" class="fdk-dl-button">' . esc_html__( 'Download', 'filedeck' ) . '</button>'
				. '<div class="fdk-lead-msg" aria-live="polite" hidden></div>'
				. '</form></div></div>';
		}
		// The terms / form / bot gate dialogs, from the same hook the library
		// fires, so each gate ships its acceptance UI here automatically.
		ob_start();
		/** This action is documented in includes/class-filedeck-render.php */
		do_action( 'filedeck_library_modals', array() );
		$html .= (string) ob_get_clean();

		return $html . '</div>';
	}

	/**
	 * An embed's download bar, taken through the download gates.
	 *
	 * @param array $d Doc row.
	 * @return string
	 */
	protected static function embed_bar( $d ) {
		ob_start();
		self::render_link( $d, array( 'link_style' => 'icon_text' ) );
		return self::gate_root( (string) ob_get_clean(), 'fdk-embed-bar' );
	}

	/**
	 * Render a single document embedded inline in the page (persistent viewer,
	 * as opposed to the click-to-open lightbox). Used by the [filedeck_embed]
	 * shortcode / filedeck/embed block / Elementor widget (FileDeck_Embed) and
	 * by the preview on a document's own page (FileDeck_Single::preview_html()),
	 * so every inline viewer shares doc_data()'s access + signed-URL path.
	 *
	 * Access is enforced exactly as elsewhere: a document the visitor cannot view
	 * shows the padlock; a viewable-but-not-previewable type (e.g. a zip) falls
	 * back to the normal download link so the visitor is never shown a broken
	 * viewer.
	 *
	 * @param int   $post_id Document ID.
	 * @param array $atts    Display atts: height (px, default 600), width ('' =
	 *                       100%, or e.g. '640px'/'80%'), engine ('' = site
	 *                       default; 'native'|'office'|'google'), download
	 *                       (bool, show a download link under the viewer),
	 *                       fullscreen (bool, default true), title (bool, show
	 *                       caption), link_style (fallback download style),
	 *                       page (int, the PDF page to open at; 0/1 = first),
	 *                       fallback (bool, default true; false renders the
	 *                       viewer or nothing at all — no padlock, no
	 *                       download link — for a caller that draws both
	 *                       itself, like the document page).
	 * @return string
	 */
	public static function render_embed( $post_id, $atts = array() ) {
		$post_id = (int) $post_id;
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return '';
		}

		// Delegate rather than reimplement: validate() is the single gate, and
		// spelling the checks out here is how this surface missed expiry — an
		// expired document stayed embeddable and previewable while its download
		// returned 410.
		$can_view = ( true === FileDeck_REST::validate( $post_id ) );

		$d = self::doc_data( $post, $can_view );

		$atts       = is_array( $atts ) ? $atts : array();
		$height     = isset( $atts['height'] ) ? (int) $atts['height'] : 0;
		$height     = ( $height >= 120 && $height <= 4000 ) ? $height : 600;
		$width      = isset( $atts['width'] ) ? self::sanitize_embed_width( (string) $atts['width'] ) : '';
		$engine     = isset( $atts['engine'] ) ? (string) $atts['engine'] : '';
		$download   = ! empty( $atts['download'] );
		$fullscreen = ! isset( $atts['fullscreen'] ) || ! empty( $atts['fullscreen'] );
		$show_title = ! empty( $atts['title'] );
		// (int), not absint(): page="-2" is no page, not page 2.
		$page       = isset( $atts['page'] ) && is_scalar( $atts['page'] ) ? (int) $atts['page'] : 0;
		$page       = ( $page > 1 && $page <= 99999 ) ? $page : 0;
		$fallback   = ! isset( $atts['fallback'] ) || ! empty( $atts['fallback'] );

		// Load the frontend CSS/JS (the footer fallback picks this up — the
		// full-screen button rides the shared script).
		self::$needs_assets = true;

		// Not viewable → padlock, same treatment as every other surface.
		if ( ! $can_view ) {
			if ( ! $fallback ) {
				return '';
			}
			return sprintf(
				'<div class="fdk fdk-embed fdk-embed-locked"%s><span class="fdk-lock" title="%s">&#128274; %s</span></div>',
				self::surface_attrs(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in surface_attrs().
				esc_attr__( 'Restricted', 'filedeck' ),
				esc_html__( 'You do not have permission to view this document.', 'filedeck' )
			);
		}

		$source = array(
			'kind' => 'iframe',
			'src'  => '',
		);
		if ( ! empty( $d['previewable'] ) ) {
			$source = self::preview_source( $d, $engine, 'embed' );
		}

		// Not a previewable type, or nothing can render it (a protected Office
		// file whose external viewers are blocked) → offer the download instead
		// of a broken viewer.
		if ( '' === $source['src'] ) {
			if ( ! $fallback ) {
				return '';
			}
			ob_start();
			self::render_link( $d, array( 'link_style' => isset( $atts['link_style'] ) ? $atts['link_style'] : 'button' ) );
			return self::gate_root( (string) ob_get_clean(), 'fdk fdk-embed fdk-embed-fallback' );
		}

		$src   = $source['src'];
		$kind  = $source['kind'];
		$title = $d['title'];
		$style = 'height:' . $height . 'px;';

		// A starting page means something to the pdf.js viewer and to the
		// browsers' own PDF viewers (#page=N); not to the Google viewer, an
		// image or a video.
		if ( 'iframe' === $kind && ( 'pdf' !== strtolower( isset( $d['type'] ) ? (string) $d['type'] : '' ) || 'google' === self::external_embed_provider( $src ) ) ) {
			$page = 0;
		} elseif ( 'pdfjs' !== $kind && 'iframe' !== $kind ) {
			$page = 0;
		}

		// Popup mode: a trigger button + a <dialog> holding the same frame,
		// media lazy-loaded on first open. Free core carries the plumbing; the
		// premium build switches the capability on (filedeck_supports_* flag
		// pattern) — without it the embed simply renders inline.
		$popup = isset( $atts['mode'] ) && 'popup' === strtolower( (string) $atts['mode'] )
			&& apply_filters( 'filedeck_supports_embed_popup', false );

		$root = self::surface_attrs( null, '' !== $width ? 'width:' . $width . ';' : '' );

		ob_start();

		if ( $popup ) {
			echo '<figure class="fdk fdk-embed fdk-embed-popup fdk-embed-' . esc_attr( $kind ) . '"' . $root . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in surface_attrs().
			printf(
				'<button type="button" class="fdk-embed-open fdk-dl-button">%s</button>',
				esc_html( sprintf( /* translators: %s document title */ __( 'View %s', 'filedeck' ), $title ) )
			);
			echo '<dialog class="fdk-embed-dialog" aria-label="' . esc_attr( $title ) . '">';
			printf(
				'<button type="button" class="fdk-embed-dialog-close" aria-label="%s">&#10005;</button>',
				esc_attr__( 'Close', 'filedeck' )
			);
			echo '<div class="fdk-embed-frame" style="' . esc_attr( $style ) . '">';
			self::render_embed_media( $kind, $src, $title, true, $page );
			if ( $fullscreen && 'audio' !== $kind ) {
				self::render_embed_fs_button();
			}
			echo '</div>';
			if ( $download && ! empty( $d['dl_url'] ) ) {
				echo self::embed_bar( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render_link() and gate_root().
			}
			echo '</dialog></figure>';
			return (string) ob_get_clean();
		}

		echo '<figure class="fdk fdk-embed fdk-embed-' . esc_attr( $kind ) . '"' . $root . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in surface_attrs().
		echo '<div class="fdk-embed-frame" style="' . esc_attr( $style ) . '">';

		self::render_embed_media( $kind, $src, $title, false, $page );

		// Audio strips have no room for an overlay button, and going full screen
		// on one is meaningless anyway.
		if ( $fullscreen && 'audio' !== $kind ) {
			self::render_embed_fs_button();
		}

		echo '</div>';

		if ( $download && ! empty( $d['dl_url'] ) ) {
			echo self::embed_bar( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render_link() and gate_root().
		}

		if ( $show_title ) {
			printf( '<figcaption class="fdk-embed-caption">%s</figcaption>', esc_html( $title ) );
		}
		echo '</figure>';

		return (string) ob_get_clean();
	}

	/**
	 * Render the embed's media element for a resolved (kind, src) pair.
	 *
	 * @param string $kind  image|audio|video|pdfjs|iframe.
	 * @param string $src   Source URL.
	 * @param string $title Document title (alt/labels).
	 * @param bool   $lazy  True inside a closed popup dialog: iframe/img carry
	 *                      data-fdk-src instead of src and load on first open
	 *                      (a closed <dialog> still fetches an ordinary src).
	 * @param int    $page  PDF page to open at (0 = the first). The pdf.js
	 *                      viewer reads data-fdk-page; a PDF in the browser's
	 *                      own viewer gets the #page=N fragment those viewers
	 *                      read (render_embed passes 0 for anything else).
	 */
	protected static function render_embed_media( $kind, $src, $title, $lazy = false, $page = 0 ) {
		$page     = (int) $page;
		$fragment = ( $page > 1 && false === strpos( $src, '#' ) ) ? '#page=' . $page : '';
		switch ( $kind ) {
			case 'image':
				printf(
					'<img class="fdk-embed-media" %s="%s" alt="%s" loading="lazy" />',
					$lazy ? 'data-fdk-src' : 'src',
					esc_url( $src ),
					esc_attr( $title )
				);
				break;
			case 'audio':
				printf(
					'<audio class="fdk-embed-media" controls preload="%s" src="%s"></audio>',
					$lazy ? 'none' : 'metadata',
					esc_url( $src )
				);
				break;
			case 'video':
				printf(
					'<video class="fdk-embed-media" controls preload="%s" src="%s"></video>',
					$lazy ? 'none' : 'metadata',
					esc_url( $src )
				);
				break;
			case 'pdfjs':
				// The premium viewer hydrates this container (it is inherently
				// lazy — nothing loads until its script boots it, and inside a
				// closed dialog it waits for the open event). Without JS the
				// noscript iframe keeps the document visible via the browser's
				// own viewer — the same fallback the script uses on a load
				// failure. The container's src goes with it, so the viewer boots
				// only the documents the server rendered (see flag() in the pdf.js
				// module).
				// data-fdk-src stays the bare URL: it is what flag() listed.
				do_action( 'filedeck_embed_pdfjs', $src );
				printf(
					'<div class="fdk-embed-media fdk-pdfjs" data-fdk-src="%s"%s aria-label="%s"><noscript><iframe class="fdk-embed-media" src="%s" title="%s"></iframe></noscript></div>',
					esc_url( $src ),
					$page > 1 ? ' data-fdk-page="' . (int) $page . '"' : '',
					esc_attr( sprintf( /* translators: %s document title */ __( 'Preview of %s', 'filedeck' ), $title ) ),
					esc_url( $src . $fragment ),
					esc_attr( sprintf( /* translators: %s document title */ __( 'Preview of %s', 'filedeck' ), $title ) )
				);
				break;
			default:
				printf(
					'<iframe class="fdk-embed-media" %s="%s" title="%s" loading="lazy" referrerpolicy="no-referrer"></iframe>',
					$lazy ? 'data-fdk-src' : 'src',
					esc_url( $src . $fragment ),
					esc_attr( sprintf( /* translators: %s document title */ __( 'Preview of %s', 'filedeck' ), $title ) )
				);
				break;
		}
	}

	/**
	 * The embed frame's full-screen toggle button.
	 */
	protected static function render_embed_fs_button() {
		printf(
			'<button type="button" class="fdk-embed-fs" aria-label="%s" title="%s"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg></button>',
			esc_attr__( 'Toggle full screen', 'filedeck' ),
			esc_attr__( 'Full screen', 'filedeck' )
		);
	}

	/**
	 * Sanitize an embed width attribute: '640px', '640' (px assumed) or '80%'.
	 *
	 * @param string $width Raw attribute.
	 * @return string Sanitized 'Npx'/'N%', or '' (default: 100% via CSS).
	 */
	protected static function sanitize_embed_width( $width ) {
		$width = strtolower( trim( $width ) );
		if ( ! preg_match( '/^(\d{1,4})(px|%)?$/', $width, $m ) ) {
			return '';
		}
		$n = (int) $m[1];
		if ( isset( $m[2] ) && '%' === $m[2] ) {
			$n = max( 10, min( 100, $n ) );
			return 100 === $n ? '' : $n . '%';
		}
		return max( 120, min( 4000, $n ) ) . 'px';
	}

	/**
	 * A row's supporting-file links, under its download link: the library's
	 * download column and its cards only, not every surface that reuses
	 * render_link(). Free core draws nothing; Pro fills the filter, and only
	 * for a row this visitor may open (the links share the row's gates).
	 *
	 * @param array $d Doc row.
	 * @return string HTML, escaped by the provider.
	 */
	public static function extra_files_html( $d ) {
		if ( empty( $d['can_view'] ) || empty( $d['dl_url'] ) ) {
			return '';
		}
		/**
		 * HTML for a document row's supporting files.
		 *
		 * @param string $html Default ''.
		 * @param array  $d    Doc row (id, dl_url, title…).
		 */
		return (string) apply_filters( 'filedeck_extra_files_html', '', $d );
	}

	/**
	 * Render the download link/button.
	 *
	 * @param array $d    Doc row.
	 * @param array $args Display args.
	 */
	protected static function render_link( $d, $args ) {
		if ( ! $d['can_view'] ) {
			printf( '<span class="fdk-lock" title="%s">&#128274;</span>', esc_attr__( 'Restricted', 'filedeck' ) );
			return;
		}
		if ( ! $d['dl_url'] ) {
			echo '—';
			return;
		}

		// "Open in browser" documents open in a new tab regardless of the
		// site-wide setting, so viewing one never navigates away from the library.
		$inline  = isset( $d['delivery'] ) && 'inline' === $d['delivery'];
		$new_tab = ! empty( $args['new_tab'] ) || $inline;
		$target  = $new_tab ? ' target="_blank" rel="noopener"' : '';
		$style   = isset( $args['link_style'] ) ? $args['link_style'] : 'button';
		$dl_text = isset( $args['dl_text'] ) ? trim( (string) $args['dl_text'] ) : '';
		$label   = $inline ? __( 'View', 'filedeck' ) : ( '' !== $dl_text ? $dl_text : __( 'Download', 'filedeck' ) );
		/**
		 * Filter the download-link icon markup (used by every icon-bearing link
		 * style — icon only, icon + text, and the two icon buttons). Pro swaps the generic download glyph
		 * for a file-type-specific icon based on the document's extension; free
		 * core returns the glyph unchanged.
		 *
		 * @param string $icon Icon HTML — an inline element; caller treats it as safe.
		 * @param string $type File extension, e.g. 'pdf'.
		 * @param array  $d    Doc row.
		 */
		$icon = (string) apply_filters(
			'filedeck_download_icon',
			'<svg class="fdk-dl-icon" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-0.15em" focusable="false" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/></svg>',
			isset( $d['type'] ) ? (string) $d['type'] : '',
			$d
		);
		$attrs  = sprintf( ' data-doc="%s" data-title="%s"', esc_attr( (string) $d['id'] ), esc_attr( $d['title'] ) );

		switch ( $style ) {
			case 'icon':
				printf(
					'<a class="fdk-dl fdk-dl-icon-only" href="%s" aria-label="%s"%s%s>%s</a>',
					esc_url( $d['dl_url'] ),
					esc_attr( $label . ': ' . $d['title'] ),
					$target, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$icon // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				);
				break;
			case 'text':
				printf(
					'<a class="fdk-dl fdk-dl-text" href="%s"%s%s>%s</a>',
					esc_url( $d['dl_url'] ),
					$target, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					esc_html( $label )
				);
				break;
			case 'icon_text':
				printf(
					'<a class="fdk-dl fdk-dl-text fdk-dl-icon-text" href="%s"%s%s>%s %s</a>',
					esc_url( $d['dl_url'] ),
					$target, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$icon, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					esc_html( $label )
				);
				break;
			case 'button_icon_only':
				// Icon-only button: the label survives as the accessible name, so
				// a padlock-tight column still reads correctly to screen readers.
				printf(
					'<a class="fdk-dl fdk-dl-button fdk-dl-button-icon-only" href="%s" aria-label="%s"%s%s>%s</a>',
					esc_url( $d['dl_url'] ),
					esc_attr( $label . ': ' . $d['title'] ),
					$target, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$icon // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				);
				break;
			case 'button_icon':
				printf(
					'<a class="fdk-dl fdk-dl-button" href="%s"%s%s>%s %s</a>',
					esc_url( $d['dl_url'] ),
					$target, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$icon, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					esc_html( $label )
				);
				break;
			default:
				printf(
					'<a class="fdk-dl fdk-dl-button" href="%s"%s%s>%s</a>',
					esc_url( $d['dl_url'] ),
					$target, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					esc_html( $label )
				);
		}
	}
}
