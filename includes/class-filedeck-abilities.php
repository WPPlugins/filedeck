<?php
/**
 * WordPress Abilities API integration (free core).
 *
 * WordPress 6.9 added the Abilities API: a plugin describes what it can do in a
 * machine-readable form, and the MCP Adapter exposes those descriptions to AI
 * agents — Claude, Cursor, ChatGPT — without every agent needing to know
 * FileDeck specifically.
 *
 * Free core on purpose. The Abilities API is core plumbing, a free competitor
 * already ships it, and putting a standard WordPress integration behind the top
 * tier would make the paid product worse than the free alternative at the one
 * thing that is genuinely new.
 *
 * Core refuses an ability whose category it has not been told about — a
 * _doing_it_wrong() notice and nothing else — so the category is registered on
 * its own hook first. 2.83.0 shipped without it, and the three abilities never
 * registered on any site for twenty-odd releases while every check passed,
 * because the checks called the callbacks directly. They go through core now.
 *
 * READ-ONLY, all of them. An agent may look things up; it may not publish,
 * delete, change access or hand out a download. That is not a limitation to lift
 * later — an agent acting on instructions from a page it just read is the
 * standing risk with this class of integration, and a library that can only be
 * queried cannot be turned into a weapon by a prompt.
 *
 * Two more are Pro, because what they read is Pro's: a document's extracted
 * text (content search does the extraction) and the documents due for review
 * (review cycles). Each is registered only on a site where its module runs —
 * an ability that could only ever answer "not available" is noise in every
 * agent's tool list — and every call into a Pro class is behind class_exists(),
 * because the free build ships this file without them.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Expose the library to AI agents through the Abilities API.
 */
class FileDeck_Abilities {

	/**
	 * Most documents any single call will return.
	 */
	const MAX_RESULTS = 20;

	/**
	 * The ability category every FileDeck ability belongs to.
	 */
	const CATEGORY = 'filedeck';

	/**
	 * Most characters of document text one get-document-text call returns.
	 * Enough for a long policy in one call, small enough not to swamp an
	 * agent's context; a longer document is read in pages via `offset`.
	 */
	const TEXT_CHARS = 20000;

	/**
	 * Calls per minute per IP, across every FileDeck ability. Search is a public
	 * REST route once registered — core's run endpoint asks only the ability's
	 * own permission callback — so it gets /palette's limit, the library's
	 * other public lookup.
	 */
	const RATE_LIMIT = 60;

	/**
	 * Hook registrations.
	 */
	public static function init() {
		// WP 6.9+. On anything older neither hook fires and nothing here runs.
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the category the abilities belong to. Without it core refuses
	 * every one of them.
	 */
	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) || ! function_exists( 'wp_has_ability_category' ) || wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Document library', 'filedeck' ),
				'description' => __( 'Look up documents in the FileDeck document library. Read-only, and filtered to what the caller may see.', 'filedeck' ),
			)
		);
	}

	/**
	 * Register the abilities.
	 */
	public static function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'filedeck/search-documents',
			array(
				'label'               => __( 'Search the document library', 'filedeck' ),
				'description'         => __( 'Find documents in the FileDeck library by keyword. Returns each document\'s title, link, categories and a short summary. Only returns documents the current user is allowed to see.', 'filedeck' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'query'    => array(
							'type'        => 'string',
							'description' => __( 'What to look for.', 'filedeck' ),
						),
						'category' => array(
							'type'        => 'string',
							'description' => __( 'Optional category slug to search within.', 'filedeck' ),
						),
					),
					'required'   => array( 'query' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'documents' => array(
							'type'  => 'array',
							'items' => self::document_schema(),
						),
					),
					'required'   => array( 'documents' ),
				),
				'execute_callback'    => array( __CLASS__, 'search' ),
				'permission_callback' => array( __CLASS__, 'may_read' ),
				'meta'                => self::meta(),
			)
		);

		wp_register_ability(
			'filedeck/get-document',
			array(
				'label'               => __( 'Get one document', 'filedeck' ),
				'description'         => __( 'Return the details of a single FileDeck document by its ID: title, summary, categories, file type and size, and its page link.', 'filedeck' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'The document ID.', 'filedeck' ),
						),
					),
					'required'   => array( 'id' ),
				),
				'output_schema'       => self::document_schema(),
				'execute_callback'    => array( __CLASS__, 'get_document' ),
				'permission_callback' => array( __CLASS__, 'may_read' ),
				'meta'                => self::meta(),
			)
		);

		wp_register_ability(
			'filedeck/list-categories',
			array(
				'label'               => __( 'List document categories', 'filedeck' ),
				'description'         => __( 'Return the FileDeck document categories, with each one\'s parent, so an agent can narrow a search. Categories the current user cannot see are omitted.', 'filedeck' ),
				'category'            => self::CATEGORY,
				// No properties, and a default: an MCP client may call a no-argument
				// tool with no arguments at all, and core validates a missing input
				// against an object schema as an error unless one is declared. An
				// empty `properties` would also encode as a JSON list, not an object.
				'input_schema'        => array(
					'type'    => 'object',
					'default' => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'categories' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'slug'   => array( 'type' => 'string' ),
									'name'   => array( 'type' => 'string' ),
									'parent' => array(
										'type'        => array( 'integer', 'null' ),
										'description' => __( 'The parent category ID, or null at the top level.', 'filedeck' ),
									),
								),
							),
						),
					),
					'required'   => array( 'categories' ),
				),
				'execute_callback'    => array( __CLASS__, 'list_categories' ),
				'permission_callback' => array( __CLASS__, 'may_read' ),
				'meta'                => self::meta(),
			)
		);

		if ( self::document_text_available() ) {
			wp_register_ability(
				'filedeck/get-document-text',
				array(
					'label'               => __( 'Read a document\'s text', 'filedeck' ),
					'description'         => __( 'Return the text FileDeck extracted from one document (its title, description and the contents of its file), for reading, quoting or summarising. Long documents come back in pages: pass next_offset as offset to continue. Only for documents the current user may open and download; view-only documents, and documents whose download asks for details, terms or a check first, are refused.', 'filedeck' ),
					'category'            => self::CATEGORY,
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'id'     => array(
								'type'        => 'integer',
								'description' => __( 'The document ID.', 'filedeck' ),
							),
							'offset' => array(
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
								'description' => __( 'Where to start, in characters. 0 for the beginning; a previous call\'s next_offset to continue.', 'filedeck' ),
							),
						),
						'required'   => array( 'id' ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'           => array( 'type' => 'integer' ),
							'title'        => array( 'type' => 'string' ),
							'url'          => array(
								'type'        => 'string',
								'description' => __( 'The document page. Never a direct download link.', 'filedeck' ),
							),
							'text'         => array( 'type' => 'string' ),
							'offset'       => array( 'type' => 'integer' ),
							'total_length' => array(
								'type'        => 'integer',
								'description' => __( 'The whole text\'s length, in characters.', 'filedeck' ),
							),
							'truncated'    => array(
								'type'        => 'boolean',
								'description' => __( 'Whether more text follows this page.', 'filedeck' ),
							),
							'next_offset'  => array(
								'type'        => array( 'integer', 'null' ),
								'description' => __( 'The offset of the next page, or null at the end.', 'filedeck' ),
							),
							'indexed'      => array(
								'type'        => 'boolean',
								'description' => __( 'False when the document has not been indexed yet, so there is no text to give.', 'filedeck' ),
							),
						),
						'required'   => array( 'id', 'title', 'url', 'text', 'truncated', 'indexed' ),
					),
					'execute_callback'    => array( __CLASS__, 'get_document_text' ),
					'permission_callback' => array( __CLASS__, 'may_read' ),
					'meta'                => self::meta(),
				)
			);
		}

		if ( self::reviews_available() ) {
			wp_register_ability(
				'filedeck/list-documents-due-for-review',
				array(
					'label'               => __( 'List documents due for review', 'filedeck' ),
					'description'         => __( 'Return the published documents whose review date has passed, or falls in the next 30 days, soonest first, with each one\'s review status and date. For people who edit the library: the caller must be able to edit documents, and only documents they may edit are listed.', 'filedeck' ),
					'category'            => self::CATEGORY,
					// A default, as for list-categories: an MCP client may call it
					// with no arguments at all.
					'input_schema'        => array(
						'type'       => 'object',
						'default'    => array(),
						'properties' => array(
							'include_due_soon' => array(
								'type'        => 'boolean',
								'default'     => true,
								'description' => __( 'Include documents due within 30 days, not only the overdue ones.', 'filedeck' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'documents' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'          => array( 'type' => 'integer' ),
										'title'       => array( 'type' => 'string' ),
										'status'      => array(
											'type'        => 'string',
											'enum'        => array( 'overdue', 'due' ),
											'description' => __( 'overdue: the review date has passed. due: it falls within 30 days.', 'filedeck' ),
										),
										'next_review' => array(
											'type'        => 'string',
											/* translators: keep YYYY-MM-DD as written: it is the date format agents receive, not a phrase. */
											'description' => __( 'The review date, YYYY-MM-DD.', 'filedeck' ),
										),
										'url'         => array( 'type' => 'string' ),
										'edit_url'    => array(
											'type'        => 'string',
											'description' => __( 'Where to review it in WordPress.', 'filedeck' ),
										),
									),
								),
							),
						),
						'required'   => array( 'documents' ),
					),
					'execute_callback'    => array( __CLASS__, 'list_due_for_review' ),
					'permission_callback' => array( __CLASS__, 'may_review' ),
					'meta'                => self::meta(),
				)
			);
		}
	}

	/**
	 * Whether this site extracts document text (Pro content search).
	 *
	 * @return bool
	 */
	public static function document_text_available() {
		return class_exists( 'FileDeck_Search' ) && method_exists( 'FileDeck_Search', 'indexed_text' )
			&& (bool) apply_filters( 'filedeck_supports_document_text', false );
	}

	/**
	 * Whether this site runs review cycles (Pro).
	 *
	 * @return bool
	 */
	public static function reviews_available() {
		return class_exists( 'FileDeck_Reviews' ) && method_exists( 'FileDeck_Reviews', 'due_for_review' )
			&& (bool) apply_filters( 'filedeck_supports_review_cycles', false );
	}

	/**
	 * Who may call these.
	 *
	 * Deliberately permissive, because the RESULTS are filtered per caller
	 * rather than the door being locked: a public library is public, and an
	 * ability that refused anonymous callers would be lying about a site whose
	 * documents anyone can already read over HTTP. Everything restricted is
	 * excluded inside each callback by the same gate the library render uses.
	 *
	 * @return bool
	 */
	public static function may_read() {
		/**
		 * Filter who may query the library through the Abilities API.
		 *
		 * @param bool $allowed Default true.
		 */
		return (bool) apply_filters( 'filedeck_abilities_permission', true );
	}

	/**
	 * Who may list the documents due for review: people who may edit
	 * documents. Unlike the lookups above, the whole list is an editor's
	 * work queue — titles of drafts-to-be and their review dates — so the
	 * door is locked, not just the rows filtered. The rows are filtered too
	 * (edit_post per document).
	 *
	 * @return bool
	 */
	public static function may_review() {
		$pt   = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		$edit = ( $pt && isset( $pt->cap->edit_posts ) ) ? $pt->cap->edit_posts : 'edit_posts';
		return current_user_can( $edit );
	}

	/**
	 * The meta every FileDeck ability shares.
	 *
	 * `readonly` lives under `annotations`, which is where core and the MCP
	 * Adapter read it (as MCP's readOnlyHint, and as "GET only" on the REST
	 * route). `show_in_rest` puts it on core's REST API. `public` is WP 7.1's
	 * "available to clients", which the MCP Adapter honours; `mcp.public` is
	 * the same answer for Adapters that predate it. Without one of them the
	 * Adapter's default server does not list the ability at all.
	 *
	 * @return array
	 */
	protected static function meta() {
		return array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
			'public'       => true,
			'mcp'          => array( 'public' => true ),
		);
	}

	/**
	 * The JSON Schema of one document as shape() returns it. Core validates
	 * every result against it, so a field added to shape() belongs here too.
	 *
	 * @return array
	 */
	protected static function document_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'         => array( 'type' => 'integer' ),
				'title'      => array( 'type' => 'string' ),
				'summary'    => array( 'type' => 'string' ),
				'url'        => array(
					'type'        => 'string',
					'description' => __( 'The document page. Never a direct download link.', 'filedeck' ),
				),
				'categories' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'file_type'  => array( 'type' => 'string' ),
				'file_size'  => array(
					'type'        => 'integer',
					'description' => __( 'In bytes.', 'filedeck' ),
				),
				'published'  => array(
					'type'        => 'string',
					/* translators: keep YYYY-MM-DD as written: it is the date format agents receive, not a phrase. */
					'description' => __( 'The publication date, YYYY-MM-DD.', 'filedeck' ),
				),
			),
			'required'   => array( 'id', 'title', 'url' ),
		);
	}

	/**
	 * Per-IP throttle shared by every FileDeck ability.
	 *
	 * @return bool True when the caller is over the limit.
	 */
	protected static function throttled() {
		return FileDeck_REST::rate_limited( 'abilities', self::RATE_LIMIT, MINUTE_IN_SECONDS );
	}

	/**
	 * Search, access-filtered.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public static function search( $input ) {
		if ( self::throttled() ) {
			return FileDeck_REST::too_many();
		}
		$query = isset( $input['query'] ) ? sanitize_text_field( (string) $input['query'] ) : '';
		if ( '' === trim( $query ) ) {
			return array( 'documents' => array() );
		}

		$args = array(
			'post_type'      => FileDeck_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => self::MAX_RESULTS,
			's'              => $query,
			'no_found_rows'  => true,
			'has_password'   => false,
		);
		if ( ! empty( $input['category'] ) ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one term clause on an agent-initiated lookup.
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'slug',
					'terms'    => sanitize_title( (string) $input['category'] ),
				),
			);
		}

		// The same exclusions the library render applies, so an agent can never
		// be told the TITLE of something its caller could not open. Merged
		// rather than reimplemented — a second copy of this rule is how the
		// render and the gate drifted apart before.
		$args = self::apply_exclusions( $args );

		// Nor be handed a document the library has retired: one past its expiry
		// date, or one with nothing to download. The library hides both, and an
		// agent that surfaced an expired policy would present it as current with
		// nothing to say otherwise.
		$args = FileDeck_Query::add(
			$args,
			array(
				'unexpired' => true,
				'has_file'  => true,
			)
		);

		/**
		 * Filter the WP_Query args an agent's search runs.
		 *
		 * Pro's supersede module drops superseded documents here, exactly as it
		 * does from libraries — an agent should find this year's policy, not
		 * the one it replaced.
		 *
		 * @param array $args  WP_Query args.
		 * @param array $input The ability input.
		 */
		$args = (array) apply_filters( 'filedeck_abilities_query_args', $args, $input );

		$out = array();
		foreach ( ( new WP_Query( $args ) )->posts as $post ) {
			// Belt and braces: the SQL above should already have dropped these,
			// and a per-row check costs nothing on twenty rows. The post password
			// is checked here too, as get-document and /palette check it: a
			// search replacement or a filter that drops `has_password` must not
			// bring back "Protected: <title>".
			if ( post_password_required( $post ) || ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $post->ID ) ) ) {
				continue;
			}
			$out[] = self::shape( $post );
		}
		return array( 'documents' => $out );
	}

	/**
	 * One document.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public static function get_document( $input ) {
		if ( self::throttled() ) {
			return FileDeck_REST::too_many();
		}
		$id   = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$post = $id ? get_post( $id ) : null;

		// One message for "does not exist" and "you may not see it". Separate
		// answers would turn this into an existence oracle for exactly the
		// documents that are hidden precisely so nobody learns they exist.
		// WordPress's own post password counts too: search already skips those
		// documents, and an agent has no way to enter one.
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status
			|| post_password_required( $post )
			|| ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $id ) ) ) {
			return new WP_Error( 'filedeck_not_found', __( 'No such document.', 'filedeck' ), array( 'status' => 404 ) );
		}
		return self::shape( $post );
	}

	/**
	 * The category list, minus anything this caller must not even see named.
	 *
	 * @return array|WP_Error
	 */
	public static function list_categories() {
		if ( self::throttled() ) {
			return FileDeck_REST::too_many();
		}
		$args = array(
			'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
			'hide_empty' => false,
			'number'     => 200,
		);
		// A category NAME is confidential on a gated library — "Chen v. Meridian"
		// tells an outsider what exists.
		if ( class_exists( 'FileDeck_Access' ) ) {
			$hidden = FileDeck_Access::failing_term_ids();
			if ( $hidden ) {
				$args['exclude'] = $hidden;
			}
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return array( 'categories' => array() );
		}

		// No document count. A term's count includes every published document
		// filed in it, the ones this caller cannot open among them, so a count
		// above what search returns would tell an outsider how many hidden
		// documents a category holds.
		$out = array();
		foreach ( $terms as $term ) {
			$out[] = array(
				'slug'   => $term->slug,
				'name'   => $term->name,
				'parent' => $term->parent ? (int) $term->parent : null,
			);
		}
		return array( 'categories' => $out );
	}

	/**
	 * One document's extracted text, a page at a time.
	 *
	 * Text is the file's contents in all but format, so it is given only where
	 * the caller could download the file itself, through every gate the
	 * download route applies. Two answers, deliberately:
	 *
	 *   - The same not-found get-document gives, for anything get-document
	 *     would refuse (and for an expired or spent document, which the
	 *     download route withdraws), so this is no existence oracle either.
	 *   - A plain "not available to agents" for a document get-document
	 *     describes but whose file is held back from a plain download: a
	 *     view-only document, a PDF the site watermarks per reader, and any
	 *     document behind lead capture or the terms, form or bot gates. An
	 *     agent's copy would be the unstamped, ungated file the owner chose
	 *     not to hand out that way. Saying so leaks nothing get-document has
	 *     not already said.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public static function get_document_text( $input ) {
		if ( self::throttled() ) {
			return FileDeck_REST::too_many();
		}
		$id   = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status
			|| post_password_required( $post )
			|| ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $id ) )
			// lifecycle_state(), not validate(): the same expiry and download
			// limit, without validate()'s audit-log row for a refusal that is
			// not a download.
			|| '' !== FileDeck_REST::lifecycle_state( $id ) ) {
			return new WP_Error( 'filedeck_not_found', __( 'No such document.', 'filedeck' ), array( 'status' => 404 ) );
		}
		if ( ! self::document_text_available() || ! self::text_may_leave( $id ) ) {
			return new WP_Error(
				'filedeck_text_unavailable',
				__( 'This document\'s text is not available to agents: it can only be read on its page.', 'filedeck' ),
				array( 'status' => 403 )
			);
		}

		$text   = (string) FileDeck_Search::indexed_text( $id );
		$total  = function_exists( 'mb_strlen' ) ? (int) mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		$offset = isset( $input['offset'] ) ? max( 0, (int) $input['offset'] ) : 0;
		$offset = min( $offset, $total );
		/**
		 * Filter how many characters of text one get-document-text call returns.
		 *
		 * @param int $chars Default FileDeck_Abilities::TEXT_CHARS.
		 */
		$chars = max( 1000, min( 100000, (int) apply_filters( 'filedeck_abilities_text_chars', self::TEXT_CHARS ) ) );
		$page  = function_exists( 'mb_substr' ) ? (string) mb_substr( $text, $offset, $chars, 'UTF-8' ) : substr( $text, $offset, $chars );
		$next  = $offset + $chars < $total ? $offset + $chars : null;

		return array(
			'id'           => (int) $id,
			'title'        => get_the_title( $post ),
			'url'          => (string) get_permalink( $post ),
			'text'         => $page,
			'offset'       => $offset,
			'total_length' => $total,
			'truncated'    => null !== $next,
			'next_offset'  => $next,
			'indexed'      => '' !== $text,
		);
	}

	/**
	 * Whether a document's file may be handed out as text to this caller:
	 * the download route's gates, asked without serving anything.
	 *
	 * @param int $id Document ID.
	 * @return bool
	 */
	protected static function text_may_leave( $id ) {
		// The document page's preview asks the same question; one rule, so the
		// two can't drift from what the download route refuses.
		return FileDeck_REST::plain_file_allowed( (int) $id );
	}

	/**
	 * The documents due or overdue for review that this caller may edit.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public static function list_due_for_review( $input = array() ) {
		if ( self::throttled() ) {
			return FileDeck_REST::too_many();
		}
		if ( ! self::reviews_available() ) {
			return array( 'documents' => array() );
		}
		$soon = ! is_array( $input ) || ! array_key_exists( 'include_due_soon', $input ) || (bool) $input['include_due_soon'];

		$out = array();
		foreach ( FileDeck_Reviews::due_for_review( $soon ) as $id => $info ) {
			if ( ! current_user_can( 'edit_post', (int) $id ) ) {
				continue;
			}
			$out[] = array(
				'id'          => (int) $id,
				'title'       => get_the_title( (int) $id ),
				'status'      => (string) $info[0],
				'next_review' => (string) $info[1],
				'url'         => (string) get_permalink( (int) $id ),
				'edit_url'    => (string) get_edit_post_link( (int) $id, 'raw' ),
			);
		}
		return array( 'documents' => $out );
	}

	/**
	 * Merge the visitor's query exclusions into WP_Query args.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	protected static function apply_exclusions( $args ) {
		if ( ! class_exists( 'FileDeck_Access' ) ) {
			return $args;
		}
		$ex = FileDeck_Access::visitor_query_exclusions();
		if ( ! empty( $ex['where'] ) && class_exists( 'FileDeck_Query' ) ) {
			$args = FileDeck_Query::add( $args, $ex['where'] );
		}
		if ( ! empty( $ex['tax_query'] ) ) {
			$args['tax_query'] = array_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- category restrictions.
				isset( $args['tax_query'] ) ? $args['tax_query'] : array(),
				$ex['tax_query']
			);
		}
		return $args;
	}

	/**
	 * The shape an agent gets back. Deliberately no download URL: handing an
	 * agent a link that bypasses lead capture, terms or the bot gate would be a
	 * second door around gates the download route exists to apply. The document
	 * page link goes through all of them.
	 *
	 * @param WP_Post $post Document.
	 * @return array
	 */
	protected static function shape( $post ) {
		$cats = get_the_terms( $post->ID, FileDeck_Post_Type::TAX_CAT );
		return array(
			'id'         => (int) $post->ID,
			'title'      => get_the_title( $post ),
			'summary'    => wp_strip_all_tags( (string) get_the_excerpt( $post ) ),
			'url'        => (string) get_permalink( $post ),
			// array_values: a list with gaps in its keys would encode as a JSON
			// object, and fail the output schema's "array".
			'categories' => ( $cats && ! is_wp_error( $cats ) ) ? array_values( wp_list_pluck( $cats, 'name' ) ) : array(),
			'file_type'  => (string) get_post_meta( $post->ID, '_filedeck_file_type', true ),
			'file_size'  => (int) get_post_meta( $post->ID, '_filedeck_file_size', true ),
			'published'  => (string) FileDeck_Post_Type::date( $post, 'Y-m-d' ),
		);
	}
}
