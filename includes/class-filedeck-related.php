<?php
/**
 * Related documents (free): documents that share a category — then a tag —
 * with the document being viewed, or with the documents a post points at.
 *
 * One query, three surfaces: the Popular Documents block's "Related" mode, the
 * "FileDeck: Related Documents" sidebar widget, and the optional list at the
 * end of each document page (Settings → Display → Related documents). All
 * three go through ids(), so they cannot disagree about what is related or
 * about who may see it.
 *
 * Taxonomy, not meaning: this is the free tier's answer and needs no AI. The
 * AI tier's semantic list (append_related() in the premium vectors module) appends
 * "Related documents" to document pages when AI search is on; the free list
 * steps aside when that one has rendered, so a page never carries two.
 *
 * Access: a related list is a listing, and it follows the listing rules the
 * sidebar widgets follow — the library's lifecycle clauses (nothing expired,
 * nothing without a file) in the query, then FileDeck_Access::can_view() per
 * row, so a restricted title never reaches someone who could not open it.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * The related-documents query and the document-page list.
 */
class FileDeck_Related {

	/**
	 * At most this many seed documents: a post with hundreds of download
	 * blocks would otherwise turn one sidebar list into a huge term lookup.
	 */
	const MAX_SEEDS = 20;

	/**
	 * True while append() is building its list, so a the_content pass that
	 * something inside the build sets off cannot start another one.
	 *
	 * @var bool
	 */
	protected static $appending = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		// 26: after the download block (FileDeck_Single, 20) and after the AI
		// tier's semantic list (25), whose presence this one checks for.
		add_filter( 'the_content', array( __CLASS__, 'append' ), 26 );
	}

	/**
	 * The post a "related" list is about, right now: the page being viewed on
	 * a single view, the loop's post inside a listing, and the post being
	 * edited when the block editor asks for a preview (the block renderer sets
	 * the global post from its post_id). 0 when there is none — a search
	 * results page, an archive's sidebar — and the list then renders nothing.
	 *
	 * @return int
	 */
	public static function context_post_id() {
		if ( is_singular() ) {
			return (int) get_queried_object_id();
		}
		if ( in_the_loop() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			$post = get_post();
			return $post ? (int) $post->ID : 0;
		}
		return 0;
	}

	/**
	 * The documents a post stands for: a document is its own seed; any other
	 * post stands for the documents placed in it (the Document Download and
	 * Document Embed blocks, [filedeck_download] and [filedeck_embed]) and, in
	 * the premium build, the documents attached to it.
	 *
	 * @param int|WP_Post $post Post (0 = the current context).
	 * @return int[] Document IDs, at most MAX_SEEDS.
	 */
	public static function seed_ids( $post = 0 ) {
		if ( ! $post ) {
			$post = self::context_post_id();
		}
		$post = $post ? get_post( $post ) : null;
		if ( ! $post ) {
			return array();
		}
		if ( FileDeck_Post_Type::POST_TYPE === $post->post_type ) {
			return array( (int) $post->ID );
		}

		$ids = self::placed_ids( (string) $post->post_content );

		/**
		 * Filter the documents a (non-document) post stands for when a related
		 * list is drawn for it. The premium build adds the post's attached
		 * documents here.
		 *
		 * @param int[]   $ids  Document IDs found in the post's content.
		 * @param WP_Post $post The post.
		 */
		$ids = (array) apply_filters( 'filedeck_related_seed_ids', $ids, $post );
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		// Only documents this visitor may open seed the list: the results are
		// gated per row, but a hidden document's categories and tags would
		// still shape what a guest sees, hinting at what the page holds for
		// someone else. A document's own page gates itself before this runs.
		$ids = array_values( array_filter( $ids, array( 'FileDeck_Access', 'can_view' ) ) );

		return array_slice( $ids, 0, self::MAX_SEEDS );
	}

	/**
	 * Document IDs placed in a piece of content with a Document Download or
	 * Document Embed block, or the matching shortcode.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function placed_ids( $content ) {
		$ids = array();

		if ( false !== strpos( $content, '<!-- wp:filedeck/download' ) || false !== strpos( $content, '<!-- wp:filedeck/embed' ) ) {
			$walk = static function ( $blocks ) use ( &$walk, &$ids ) {
				foreach ( $blocks as $block ) {
					if ( in_array( $block['blockName'], array( 'filedeck/download', 'filedeck/embed' ), true ) && ! empty( $block['attrs']['id'] ) ) {
						$ids[] = absint( $block['attrs']['id'] );
					}
					if ( ! empty( $block['innerBlocks'] ) ) {
						$walk( $block['innerBlocks'] );
					}
				}
			};
			$walk( parse_blocks( $content ) );
		}

		if ( false !== strpos( $content, '[filedeck_download' ) || false !== strpos( $content, '[filedeck_embed' ) ) {
			if ( preg_match_all( '/' . get_shortcode_regex( array( 'filedeck_download', 'filedeck_embed' ) ) . '/', $content, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$atts = shortcode_parse_atts( isset( $match[3] ) ? $match[3] : '' );
					if ( is_array( $atts ) && ! empty( $atts['id'] ) ) {
						$ids[] = absint( $atts['id'] );
					}
				}
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Documents related to the seeds, best first: those sharing a category
	 * with any seed (newest first), then — if that leaves room — those sharing
	 * a tag. The seeds themselves are never listed.
	 *
	 * Only documents the current visitor can open, and only ones a library
	 * would list: unexpired, with something to download, and (premium) not
	 * superseded by a newer version.
	 *
	 * @param int[]  $seeds    Seed document IDs.
	 * @param int    $number   How many to return (1–20).
	 * @param string $category Optional category slug every result must also be in.
	 * @return int[] Document IDs.
	 */
	public static function ids( $seeds, $number = 5, $category = '' ) {
		$seeds    = array_values( array_unique( array_filter( array_map( 'absint', (array) $seeds ) ) ) );
		$number   = max( 1, min( 20, (int) $number ) );
		$category = sanitize_title( (string) $category );
		if ( ! $seeds ) {
			return array();
		}

		$out = array();
		foreach ( array( FileDeck_Post_Type::TAX_CAT, FileDeck_Post_Type::TAX_TAG ) as $taxonomy ) {
			if ( count( $out ) >= $number ) {
				break;
			}
			$terms = wp_get_object_terms( $seeds, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}

			$tax_query = array(
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'term_id',
					'terms'    => array_map( 'intval', $terms ),
				),
			);
			if ( '' !== $category ) {
				$tax_query[]           = array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'slug',
					'terms'    => $category,
				);
				$tax_query['relation'] = 'AND';
			}

			$args = array(
				'post_type'           => FileDeck_Post_Type::POST_TYPE,
				'post_status'         => 'publish',
				// Over-fetch, as the widgets do: rows are access-filtered below,
				// and asking for exactly $number would come up short whenever
				// anything is gated.
				'posts_per_page'      => $number * 4,
				'post__not_in'        => array_merge( $seeds, $out ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- at most 40 IDs: the seeds and what the category pass already chose.
				'orderby'             => 'date',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
				'tax_query'           => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			);
			// The lifecycle rules every library render applies — see the same
			// call in FileDeck_Widgets::render_list(). add() also pins
			// suppress_filters => false, which these clauses need to run at all.
			$args = FileDeck_Query::add(
				$args,
				array(
					'unexpired' => true,
					'has_file'  => true,
				)
			);

			/**
			 * Filter the related-documents query. The premium build drops
			 * superseded documents here: a related list must never recommend a
			 * stale version.
			 *
			 * @param array $args  WP_Query args.
			 * @param int[] $seeds The documents the list is related to.
			 */
			$args = (array) apply_filters( 'filedeck_related_query_args', $args, $seeds );

			$q = new WP_Query( $args );
			foreach ( $q->posts as $post ) {
				if ( count( $out ) >= $number ) {
					break;
				}
				// The library's own gate, as the widgets use it: a related list
				// must never name a document its reader cannot open.
				if ( ! FileDeck_Access::can_view( $post->ID ) ) {
					continue;
				}
				$out[] = (int) $post->ID;
			}
		}

		return $out;
	}

	/**
	 * the_content: the "Related documents" list at the end of a document's
	 * own page, when Settings turns it on (off by default).
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function append( $content ) {
		// Not inside an excerpt. A document with no excerpt of its own gets one
		// built by running the_content again (wp_trim_excerpt(), from the
		// get_the_excerpt filter) while the loop is still on this page, so
		// without this the auto-excerpt — a theme's summary, an SEO
		// description — would read "Related documents" and other documents'
		// titles. And not inside our own build: the list prints only titles and
		// links, which start no the_content pass, but a theme or plugin filter
		// on those could, and a nested pass must not build the list again.
		if ( self::$appending || doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}
		if ( ! is_singular( FileDeck_Post_Type::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$settings = FileDeck_Settings::get();
		if ( empty( $settings['single_related'] ) ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		// The page's own rules first, as the AI list applies them: nothing
		// for a document this visitor cannot open, and nothing below a
		// password form (the theme shows the form as the content).
		if ( ! FileDeck_Access::can_view( $post_id ) || post_password_required( $post_id ) ) {
			return $content;
		}
		// The AI tier's semantic list ran at priority 25 and is the better
		// answer when it has one; two "Related documents" lists on one page
		// would only repeat each other.
		if ( false !== strpos( $content, 'class="fdk-related"' ) ) {
			return $content;
		}

		/**
		 * How many related documents a document page lists. The same filter
		 * sizes the AI tier's semantic list, so one setting governs both.
		 *
		 * @param int $count Default 5.
		 */
		$number = (int) apply_filters( 'filedeck_related_count', 5 );

		self::$appending = true;
		try {
			$list = self::list_html( self::ids( array( $post_id ), $number ) );
		} finally {
			self::$appending = false;
		}
		return $content . $list;
	}

	/**
	 * The document-page list's markup: the same structure and classes as the
	 * AI tier's list, so a theme styles one "Related documents" block.
	 *
	 * @param int[] $ids Document IDs.
	 * @return string Escaped markup, or '' when there is nothing to list.
	 */
	public static function list_html( $ids ) {
		if ( ! $ids ) {
			return '';
		}
		$items = '';
		foreach ( $ids as $id ) {
			$items .= sprintf(
				'<li><a href="%s">%s</a></li>',
				esc_url( FileDeck_Single::visitor_url( $id ) ),
				esc_html( (string) get_the_title( $id ) )
			);
		}
		return '<nav class="fdk-related fdk-related--shared" aria-label="' . esc_attr__( 'Related documents', 'filedeck' ) . '">'
			. '<h2 class="fdk-related-title">' . esc_html__( 'Related documents', 'filedeck' ) . '</h2>'
			. '<ul class="fdk-related-list">' . $items . '</ul>'
			. '</nav>';
	}
}
