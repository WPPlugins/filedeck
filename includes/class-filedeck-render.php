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
		'enable_multi_download',
		'lead_capture',
		'search_on_click',
		'dl_text',
		'image_lightbox',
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
	const SERVER_SORTABLE = array( 'title', 'date', 'modified', 'id', 'size', 'downloads', 'views', 'type' );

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

		$columns = array_filter( array_map( 'trim', explode( ',', (string) $args['columns'] ) ) );
		if ( ! $columns ) {
			$columns = array( 'title', 'link' );
		}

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
		if ( 'folders' !== $layout && $threshold > 0 ) {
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
		}

		// Basic preview (PDF + images) is free; Office/audio/video preview,
		// zip and lead capture are Pro (see previewable()).
		$features = array(
			'preview'  => ! empty( $args['enable_preview'] ),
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
		if ( 'headings' === $filter_pos && 'table' !== $layout ) {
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
					echo FileDeck_Access::unlock_form( $term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					return (string) ob_get_clean();
				}
			}
		}

		$accent = ! empty( $args['accent_color'] ) ? sanitize_hex_color( $args['accent_color'] ) : '';

		$styles = array();
		if ( $accent ) {
			$styles[] = '--fdk-accent: ' . $accent . ';';
		}
		// Pre-validated --fdk-* declarations from the block's color/border
		// supports (built + escaped in FileDeck_Block::supports_to_tokens).
		if ( ! empty( $args['token_style'] ) && is_string( $args['token_style'] ) ) {
			$styles[] = $args['token_style'];
		}
		// Custom surface / text colours (Display settings or shortcode). The
		// tints, hairlines and muted text derive from them so a single colour
		// re-skins the whole library consistently.
		$surface = ! empty( $args['surface_color'] ) ? sanitize_hex_color( $args['surface_color'] ) : '';
		if ( $surface ) {
			$styles[] = '--fdk-surface: ' . $surface . ';';
			$styles[] = '--fdk-surface-2: color-mix(in srgb, var(--fdk-ink) 5%, ' . $surface . ');';
			$styles[] = '--fdk-border: color-mix(in srgb, var(--fdk-ink) 14%, ' . $surface . ');';
		}
		$text_color = ! empty( $args['text_color'] ) ? sanitize_hex_color( $args['text_color'] ) : '';
		if ( $text_color ) {
			$styles[] = '--fdk-ink: ' . $text_color . ';';
			$styles[] = '--fdk-muted: color-mix(in srgb, ' . $text_color . ' 60%, var(--fdk-surface));';
		}
		// Colour scheme (data-scheme) + style preset (data-preset) — the token
		// sets live in the stylesheet; here we just flag which to apply.
		$scheme = ( isset( $args['color_scheme'] ) && in_array( $args['color_scheme'], array( 'dark', 'auto' ), true ) ) ? $args['color_scheme'] : '';
		$preset = ( isset( $args['style_preset'] ) && in_array( $args['style_preset'], array( 'match-theme', 'minimal', 'bordered', 'compact' ), true ) ) ? $args['style_preset'] : '';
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

		$empty_filtered = ! empty( $args['empty_filtered_message'] )
			? $args['empty_filtered_message']
			: ( ! empty( $args['empty_message'] ) ? $args['empty_message'] : __( 'No documents match your search.', 'filedeck' ) );
		?>
		<div class="<?php echo esc_attr( $classes ); ?>" id="<?php echo esc_attr( $uid ); ?>"
			<?php if ( $scheme ) : ?>data-scheme="<?php echo esc_attr( $scheme ); ?>" <?php endif; ?>
			<?php if ( $preset ) : ?>data-preset="<?php echo esc_attr( $preset ); ?>" <?php endif; ?>
			data-per-page="<?php echo esc_attr( (string) $per_page ); ?>"
			data-layout="<?php echo esc_attr( $layout ); ?>"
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
				<?php if ( is_user_logged_in() && empty( $args['embed'] ) ) : // Never in embed context: the nonce is per-user material in a cacheable body, and embed fragment fetches must run anonymous anyway. ?>
					data-rest-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
				<?php endif; ?>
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
				<span class="fdk-search-field">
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
				<?php if ( ! empty( $args['show_page_length'] ) && 'folders' !== $layout ) : ?>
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
					<button type="button" class="fdk-dl-button fdk-zip-btn"><?php esc_html_e( 'Download selected as zip', 'filedeck' ); ?></button>
				</div>
			<?php endif; ?>

			<div class="fdk-scroll<?php echo esc_attr( '' !== $height ? ' fdk-scroll-fixed' : '' ); ?>">
				<?php
				if ( self::is_cards( $layout ) ) {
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
				<?php echo wp_get_inline_script_tag( (string) wp_json_encode( self::index_data( $docs ) ), array( 'type' => 'application/json', 'class' => 'fdk-index' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON data island built by wp_get_inline_script_tag(). ?>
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
	 * Assemble the WP_Query args for a library (shared by the inline all-rows
	 * render, the server-mode page render, and the filedeck/v1/library fragments).
	 *
	 * @param array $args Display args.
	 * @return array WP_Query args.
	 */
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
	 * Non-public statuses now require the capability that governs them.
	 *
	 * @param array $args Display args.
	 * @return string
	 */
	protected static function query_status( $args ) {
		$status = ! empty( $args['status'] ) ? sanitize_key( $args['status'] ) : 'publish';

		if ( 'publish' === $status ) {
			return 'publish';
		}
		if ( 'private' === $status ) {
			return current_user_can( 'read_private_posts' ) ? 'private' : 'publish';
		}
		// draft / pending / future and anything else: editing capability required.
		if ( in_array( $status, array( 'draft', 'pending', 'future' ), true ) && current_user_can( 'edit_posts' ) ) {
			return $status;
		}
		return 'publish';
	}

	protected static function build_query_args( $args ) {
		$fdk_period = isset( $args['period'] ) ? absint( $args['period'] ) : 0;

		$query_args = array(
			'post_type'      => FileDeck_Post_Type::POST_TYPE,
			'post_status'    => self::query_status( $args ),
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
	 * @param array $params  Visitor request: page, per_page, orderby, order, q, cat, tag.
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

		if ( ! empty( $args['hide_protected'] ) ) {
			$query_args = self::apply_visitor_exclusions( $query_args, ! empty( $args['embed'] ) );
		}

		// Visitor filter dropdowns, AND'd with any category/tag baked into the
		// shortcode/block (already in the tax_query from build_query_args).
		//
		// Multi-select semantics, and the one thing to get right here: values
		// within ONE filter are OR'd ('IN'), while the two filters are separate
		// tax_query clauses and so AND together. Two categories means either;
		// a category and a tag means both.
		$cat = self::slug_list( isset( $params['cat'] ) ? $params['cat'] : '' );
		$tag = self::slug_list( isset( $params['tag'] ) ? $params['tag'] : '' );
		// Snapshot the query BEFORE the visitor's own term selections. The
		// counts beside each category have to be computed without that
		// category filter applied, or picking one collapses the list to a
		// single non-zero row and there is no way back.
		$term_base  = $query_args;
		$cat_clause = null;
		$tag_clause = null;
		if ( $cat ) {
			$cat_clause = array(
				'taxonomy' => FileDeck_Post_Type::TAX_CAT,
				'field'    => 'slug',
				'terms'    => $cat,
				'operator' => 'IN',
			);
			$query_args['tax_query'][] = $cat_clause; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}
		if ( $tag ) {
			$tag_clause = array(
				'taxonomy' => FileDeck_Post_Type::TAX_TAG,
				'field'    => 'slug',
				'terms'    => $tag,
				'operator' => 'IN',
			);
			$query_args['tax_query'][] = $tag_clause; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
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

		// Sort: whitelisted built-in columns plus any defined cf:<key> (Pro).
		// Multi-column since 2.68.0 — `sort` carries the whole stack, with
		// orderby/order still honoured as the single-key form a page cached
		// before the upgrade will send.
		$sortable = apply_filters( 'filedeck_server_sortable', self::SERVER_SORTABLE, $columns );
		$stack    = self::sort_stack( $params, $sortable );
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

		return array(
			'docs'      => $docs,
			'total'     => $total,
			'page'      => $page,
			'per_page'  => $per_page,
			'truncated' => $truncated,
			'facets'    => $facet_data,
			// Category/tag counts (free). Null when the scoped set is too large
			// to count — see term_counts().
			'terms'     => self::term_counts( $term_base, $cat_clause, $tag_clause, $facets, $ranges ),
		);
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
	 * Document counts per category and tag slug, for the server-mode filter
	 * controls.
	 *
	 * Two scopes, not one. A filter's own counts must ignore its own selection
	 * but honour every other active filter — so the category counts are taken
	 * with the tag filter and any facets applied but the category filter
	 * removed, and vice versa. Sharing one scope would either collapse a list
	 * the moment it was used, or stop it narrowing when a sibling filter moved.
	 *
	 * What is counted is what will be LISTED: $base carries hide_protected if
	 * the library sets it, and does not otherwise exclude restricted documents,
	 * because those still render as padlock rows and are still in the total. A
	 * count that disagreed with the rows beneath it would be the more confusing
	 * failure, and it would disclose nothing either way — the row is on screen.
	 *
	 * Returns null past the ceiling rather than running an unbounded query.
	 * Null means "not counted" all the way to the client, which leaves the
	 * existing numbers alone; a zero would say "this category is empty".
	 *
	 * @param array      $base       Scoped WP_Query args, before term selections.
	 * @param array|null $cat_clause The visitor's category tax_query clause, if any.
	 * @param array|null $tag_clause The visitor's tag tax_query clause, if any.
	 * @param array      $facets     Active choice facets (Pro).
	 * @param array      $ranges     Active range facets (Pro).
	 * @return array|null { cat: {slug:count}, tag: {slug:count} } or null.
	 */
	protected static function term_counts( $base, $cat_clause, $tag_clause, $facets, $ranges ) {
		/**
		 * Documents above which server-mode term counts are skipped.
		 *
		 * @param int $limit Document ceiling.
		 */
		$limit = (int) apply_filters( 'filedeck_term_count_limit', self::TERM_COUNT_LIMIT );
		if ( $limit < 1 ) {
			return null;
		}

		$buckets = array(
			// bucket => [ taxonomy, the OTHER filter's clause ].
			'cat' => array( FileDeck_Post_Type::TAX_CAT, $tag_clause ),
			'tag' => array( FileDeck_Post_Type::TAX_TAG, $cat_clause ),
		);

		// With neither term filter applied the two scopes ARE the same query,
		// which is the common case and the only case the server-rendered first
		// page ever hits. Materialising the id set once instead of twice halves
		// the cost of the whole feature on exactly the page every visitor
		// loads.
		$shared = ( ! $cat_clause && ! $tag_clause );
		$shared_ids = null;

		$out = array();
		foreach ( $buckets as $bucket => $spec ) {
			list( $taxonomy, $other ) = $spec;

			if ( $shared && null !== $shared_ids ) {
				$ids = $shared_ids;
			} else {
				$scope = $base;
				if ( $other ) {
					$scope['tax_query'][] = $other; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				}
				$scope = apply_filters( 'filedeck_facet_query', $scope, $facets, $ranges );

				$ids = self::scoped_ids( $scope, $limit );
				if ( null === $ids ) {
					return null; // Over the ceiling: report nothing rather than half of it.
				}
				if ( $shared ) {
					$shared_ids = $ids;
				}
			}
			$out[ $bucket ] = $ids ? self::count_by_term( $taxonomy, $ids ) : array();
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

		$needle = strtolower( remove_accents( $q ) );
		$like   = '%' . $wpdb->esc_like( $needle ) . '%';

		// One row past the ceiling, so a capped result set is detectable rather
		// than silently short. meta_key is indexed, so this narrows to one row
		// per document before the LIKE — the scan is over documents, not all
		// postmeta.
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND pm.meta_value LIKE %s AND p.post_type = %s
				 LIMIT %d",
				FileDeck_Post_Type::SEARCH_BLOB_META,
				$like,
				FileDeck_Post_Type::POST_TYPE,
				$limit + 1
			)
		);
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
		return 0 === strpos( $key, 'cf:' ) || in_array( $key, array( 'size', 'downloads', 'views', 'type' ), true );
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
	 * @param array $params Visitor request: page, per_page, orderby, order, q, cat, tag.
	 * @return array{html:string,total:int,page:int,per_page:int,index:array}
	 */
	public static function render_fragment( $ctx, $params ) {
		$args = wp_parse_args( $ctx, FileDeck_Settings::get() );

		// A signed embed context stays anonymous on the fragment endpoint too —
		// same rule as render(), or pagination would leak what page 1 hides.
		if ( ! empty( $args['embed'] ) ) {
			$args['hide_protected'] = '1';
		}

		$columns = array_filter( array_map( 'trim', explode( ',', (string) $args['columns'] ) ) );
		if ( ! $columns ) {
			$columns = array( 'title', 'link' );
		}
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
			// Body-bearing fields are only computed/exposed for viewers — a
			// restricted row shows a padlock, never its excerpt/body/filename/tags.
			'excerpt'     => $can_view ? get_the_excerpt( $post ) : '',
			'content'     => ( $need_content && $can_view ) ? apply_filters( 'the_content', $post->post_content ) : '', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core content filter; the name is required for correct rendering.
			'permalink'   => get_permalink( $post ),
			'date'        => get_the_date( '', $post ),
			'date_iso'    => get_the_date( 'Y-m-d', $post ),
			'modified'    => get_the_modified_date( '', $post ),
			'modified_iso' => get_the_modified_date( 'Y-m-d', $post ),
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
			// Blanked for non-viewers so the filename never leaks — not through a
			// column, not through the inline client-side search index.
			'filename'    => ( $can_view && $file_id ) ? self::display_filename( $file_id ) : '',
			'downloads'   => (int) get_post_meta( $post->ID, '_filedeck_downloads', true ),
			'file_id'     => $file_id,
			'file_url'    => $file_id ? (string) wp_get_attachment_url( $file_id ) : '',
			'external'    => $external_url,
			'can_view'    => $can_view,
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
	 * Protected (vaulted) files get a signed, 15-minute-expiring link so it is
	 * shareable yet time-limited; everything else uses the plain endpoint.
	 * Empty string when the viewer can't access it or there's no file.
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
		if ( $file_id && class_exists( 'FileDeck_Files' ) && FileDeck_Files::is_protected_doc( $post_id ) ) {
			return FileDeck_Files::signed_url( $post_id );
		}
		return rest_url( 'filedeck/v1/download/' . $post_id );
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
			$index[] = array(
				'id'    => $d['id'],
				'text'  => strtolower( remove_accents( wp_specialchars_decode( wp_strip_all_tags( $d['title'] . ' ' . $d['excerpt'] . ' ' . implode( ' ', $d['cats'] ) . ' ' . implode( ' ', $d['tags'] ) . ' ' . $d['filename'] . ' ' . $d['type'] . ' ' . $extra ), ENT_QUOTES ) ) ),
				'cats'  => $d['cat_slugs'],
				'tags'  => $d['tag_slugs'],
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
			self::render_term_filter_server( FileDeck_Post_Type::TAX_CAT, isset( $args['category'] ) ? (string) $args['category'] : '', 'fdk-filter-cat', __( 'Filter by category', 'filedeck' ), __( 'All categories', 'filedeck' ), ! empty( $args['embed'] ), isset( $server_terms['cat'] ) ? $server_terms['cat'] : null );
		} else {
			self::render_term_filter( $docs, 'cat_slugs', 'cats', 'fdk-filter-cat', __( 'Filter by category', 'filedeck' ), __( 'All categories', 'filedeck' ) );
		}
		$out['categories'] = (string) ob_get_clean();

		ob_start();
		if ( $server ) {
			self::render_term_filter_server( FileDeck_Post_Type::TAX_TAG, isset( $args['tag'] ) ? (string) $args['tag'] : '', 'fdk-filter-tag', __( 'Filter by tag', 'filedeck' ), __( 'All tags', 'filedeck' ), ! empty( $args['embed'] ), isset( $server_terms['tag'] ) ? $server_terms['tag'] : null );
		} else {
			self::render_term_filter( $docs, 'tag_slugs', 'tags', 'fdk-filter-tag', __( 'Filter by tag', 'filedeck' ), __( 'All tags', 'filedeck' ) );
		}
		$out['tags'] = (string) ob_get_clean();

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

		return array_filter( $out, 'strlen' );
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
	 */
	protected static function render_term_filter_server( $taxonomy, $pinned, $class, $label, $all_label, $anonymous = false, $counts = null ) {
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
			'exclude'    => class_exists( 'FileDeck_Access' ) ? ( $anonymous ? FileDeck_Access::anonymous_excluded_term_ids() : FileDeck_Access::failing_client_area_ids() ) : array(),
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

		$terms = array();
		foreach ( $term_objects as $t ) {
			$terms[ $t->slug ] = $t->name;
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
	protected static function label( $col ) {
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
			$sortable = array( 'title', 'date', 'modified', 'size', 'type', 'downloads', 'views', 'filename', 'author', 'id' );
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
						<th scope="col" data-col="<?php echo esc_attr( $col ); ?>"
							<?php if ( in_array( $col, $sortable, true ) ) : ?>
								class="fdk-sortable" tabindex="0" role="button" aria-sort="none"
							<?php endif; ?>>
							<?php if ( 'select' === $col ) : ?>
								<?php // Ticks every selectable row in THIS table. Inside the folders layout each folder renders its own table, so the box selects that folder — which is what a header control in that position should mean. ?>
								<input type="checkbox" class="fdk-select-all" aria-label="<?php esc_attr_e( 'Select all documents', 'filedeck' ); ?>" />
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
	protected static function empty_state( $args ) {
		$msg = ! empty( $args['empty_message'] ) ? $args['empty_message'] : __( 'No documents found.', 'filedeck' );
		?>
		<p class="fdk-empty" hidden><span class="fdk-empty-msg"><?php echo esc_html( $msg ); ?></span><?php
		if ( ! empty( $args['empty_link_text'] ) && ! empty( $args['empty_link_url'] ) ) {
			printf(
				' <a class="fdk-empty-link" href="%s">%s</a>',
				esc_url( $args['empty_link_url'] ),
				esc_html( $args['empty_link_text'] )
			);
		}
		?></p>
		<?php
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
		foreach ( $rows as $d ) :
			?>
			<tr data-id="<?php echo esc_attr( (string) $d['id'] ); ?>"
				data-date="<?php echo esc_attr( (string) $d['date_iso'] ); ?>"
				<?php $fdk_row_class = self::row_class( $d ); ?>
				<?php if ( '' !== $fdk_row_class ) : ?>class="<?php echo esc_attr( $fdk_row_class ); ?>" <?php endif; ?>
				data-cats="<?php echo esc_attr( implode( ' ', $d['cat_slugs'] ) ); ?>"
				data-tags="<?php echo esc_attr( implode( ' ', $d['tag_slugs'] ) ); ?>">
				<?php foreach ( $cols as $col ) : ?>
					<td data-col="<?php echo esc_attr( $col ); ?>" data-label="<?php echo esc_attr( self::label( $col ) ); ?>" data-sort="<?php echo esc_attr( self::sort_value( $d, $col ) ); ?>">
						<?php self::render_cell( $d, $col, $args, $features ); ?>
					</td>
				<?php endforeach; ?>
			</tr>
			<?php
		endforeach;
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
		<?php self::empty_state( $args ); ?>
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
					data-cats="<?php echo esc_attr( implode( ' ', $d['cat_slugs'] ) ); ?>"
					data-tags="<?php echo esc_attr( implode( ' ', $d['tag_slugs'] ) ); ?>">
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
						?>
					</div>
				</div>
			<?php endforeach; ?>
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

		echo '<div class="fdk-folders">';
		if ( isset( $children[0] ) ) {
			self::render_folder_level( $children[0], $terms, $children, $by_term, $columns, $args, $features, 0 );
		}
		if ( $uncategorized ) {
			self::render_folder( 0, __( 'Other', 'filedeck' ), $uncategorized, array(), $terms, $children, $by_term, $columns, $args, $features, 0 );
		}
		echo '</div>';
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
		<details class="fdk-folder fdk-folder-depth-<?php echo esc_attr( (string) min( $depth, 5 ) ); ?>" <?php echo $open ? 'open' : ''; ?>>
			<summary>
				<?php echo $folder_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon markup from a trusted filter (default glyph or a built-in SVG). ?>
				<?php echo esc_html( $name ); ?>
				<?php // The count includes sub-folders: a parent showing only its direct files reads as nearly empty when everything lives one level down. ?>
				<span class="fdk-folder-count"><?php echo esc_html( (string) $total ); ?></span>
				<?php if ( ! empty( $features['zip'] ) && $total > 0 ) : ?>
					<?php // Ticks this folder's rows and presses the real zip button, so it inherits every gate that button already passes — lead capture, terms, bot check. A second download path would be a second place for those to be forgotten. Nested folders come along, because they are inside this <details>. ?>
					<button type="button" class="fdk-folder-zip"><?php esc_html_e( 'Download all', 'filedeck' ); ?></button>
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
	protected static function sort_value( $d, $col ) {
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
				if ( 'download' === $title_link && $d['dl_url'] ) {
					printf( '<a href="%s">%s</a>', esc_url( $d['dl_url'] ), esc_html( $d['title'] ) );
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
		// preview through the same signed, expiring URL a download uses. A
		// view-only row already carries its inline /view route as file_url
		// (the watermark-stamped, metered stream), so it keeps that — but it
		// IS vaulted, so it still counts as protected for the external-viewer
		// rule below.
		$protected = false;
		if ( $file_id && ! empty( $d['id'] )
			&& class_exists( 'FileDeck_Files' ) && FileDeck_Files::is_protected_doc( (int) $d['id'] ) ) {
			$protected = true;
			if ( empty( $d['view_only'] ) ) {
				$src = FileDeck_Files::signed_url( (int) $d['id'] );
			}
		}

		if ( in_array( $type, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg' ), true ) ) {
			$kind = 'image';
		} elseif ( in_array( $type, array( 'mp3', 'wav', 'ogg' ), true ) ) {
			$kind = 'audio';
		} elseif ( in_array( $type, array( 'mp4', 'webm', 'mov' ), true ) ) {
			$kind = 'video';
		} elseif ( in_array( $type, array( 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf' ), true ) ) {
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
	 * @param array $args    Link args: link_style, dl_text, new_tab.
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
		return (string) ob_get_clean();
	}

	/**
	 * Render a single document embedded inline in the page (persistent viewer,
	 * as opposed to the click-to-open lightbox). Used by the Pro [filedeck_embed]
	 * shortcode / filedeck/embed block / Elementor widget — this method lives in
	 * free core only so the embed shares doc_data()'s access + signed-URL path;
	 * nothing in the free build calls it (the callers ship in includes/pro/).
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
	 *                       caption), link_style (fallback download style).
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

		// Load the frontend CSS/JS (the footer fallback picks this up — the
		// full-screen button rides the shared script).
		self::$needs_assets = true;

		// Not viewable → padlock, same treatment as every other surface.
		if ( ! $can_view ) {
			return sprintf(
				'<div class="fdk fdk-embed fdk-embed-locked"><span class="fdk-lock" title="%s">&#128274; %s</span></div>',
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
			ob_start();
			echo '<div class="fdk fdk-embed fdk-embed-fallback">';
			self::render_link( $d, array( 'link_style' => isset( $atts['link_style'] ) ? $atts['link_style'] : 'button' ) );
			echo '</div>';
			return (string) ob_get_clean();
		}

		$src   = $source['src'];
		$kind  = $source['kind'];
		$title = $d['title'];
		$style = 'height:' . $height . 'px;';

		// Popup mode: a trigger button + a <dialog> holding the same frame,
		// media lazy-loaded on first open. Free core carries the plumbing; the
		// premium build switches the capability on (filedeck_supports_* flag
		// pattern) — without it the embed simply renders inline.
		$popup = isset( $atts['mode'] ) && 'popup' === strtolower( (string) $atts['mode'] )
			&& apply_filters( 'filedeck_supports_embed_popup', false );

		ob_start();

		if ( $popup ) {
			echo '<figure class="fdk fdk-embed fdk-embed-popup fdk-embed-' . esc_attr( $kind ) . '"' . ( '' !== $width ? ' style="width:' . esc_attr( $width ) . ';"' : '' ) . '>';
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
			self::render_embed_media( $kind, $src, $title, true );
			if ( $fullscreen && 'audio' !== $kind ) {
				self::render_embed_fs_button();
			}
			echo '</div>';
			if ( $download && ! empty( $d['dl_url'] ) ) {
				echo '<div class="fdk-embed-bar">';
				self::render_link( $d, array( 'link_style' => 'icon_text' ) );
				echo '</div>';
			}
			echo '</dialog></figure>';
			return (string) ob_get_clean();
		}

		echo '<figure class="fdk fdk-embed fdk-embed-' . esc_attr( $kind ) . '"' . ( '' !== $width ? ' style="width:' . esc_attr( $width ) . ';"' : '' ) . '>';
		echo '<div class="fdk-embed-frame" style="' . esc_attr( $style ) . '">';

		self::render_embed_media( $kind, $src, $title, false );

		// Audio strips have no room for an overlay button, and going full screen
		// on one is meaningless anyway.
		if ( $fullscreen && 'audio' !== $kind ) {
			self::render_embed_fs_button();
		}

		echo '</div>';

		if ( $download && ! empty( $d['dl_url'] ) ) {
			echo '<div class="fdk-embed-bar">';
			self::render_link( $d, array( 'link_style' => 'icon_text' ) );
			echo '</div>';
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
	 */
	protected static function render_embed_media( $kind, $src, $title, $lazy = false ) {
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
				// failure.
				do_action( 'filedeck_embed_pdfjs' );
				printf(
					'<div class="fdk-embed-media fdk-pdfjs" data-fdk-src="%s" aria-label="%s"><noscript><iframe class="fdk-embed-media" src="%s" title="%s"></iframe></noscript></div>',
					esc_url( $src ),
					esc_attr( sprintf( /* translators: %s document title */ __( 'Preview of %s', 'filedeck' ), $title ) ),
					esc_url( $src ),
					esc_attr( sprintf( /* translators: %s document title */ __( 'Preview of %s', 'filedeck' ), $title ) )
				);
				break;
			default:
				printf(
					'<iframe class="fdk-embed-media" %s="%s" title="%s" loading="lazy" referrerpolicy="no-referrer"></iframe>',
					$lazy ? 'data-fdk-src' : 'src',
					esc_url( $src ),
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
