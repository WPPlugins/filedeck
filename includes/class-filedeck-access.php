<?php
/**
 * Access control: per-document visibility, per-category role restriction
 * and password protection.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Access control.
 */
class FileDeck_Access {

	const TERM_ROLES    = 'filedeck_allowed_roles';
	const TERM_PASSWORD = 'filedeck_password';
	// Client areas: one row per assigned user (multiple term-meta rows with
	// this key, each an int user ID) — exact-match queries in both directions,
	// no serialized-array LIKE fragility. Written by the premium build's
	// FileDeck_Clients UI; enforced here regardless of licence.
	const TERM_USER     = 'filedeck_allowed_user';

	// Per-DOCUMENT assignment: one row per assigned user (multiple post-meta
	// rows with this key, each an int user ID), mirroring TERM_USER above so
	// both directions stay exact-match rather than serialized-array LIKE.
	// Written by the premium build's document controls; enforced here
	// regardless of licence, like every other restriction.
	const META_USERS    = '_filedeck_allowed_users';

	/**
	 * Term meta: an email domain whose users may reach this category. One row
	 * per domain, stored lowercase without the "@". Evaluated at ACCESS time
	 * rather than resolved to user IDs on save — the whole point of a domain
	 * rule is that someone who joins the domain tomorrow gets in without anyone
	 * editing the category.
	 */
	const TERM_DOMAIN   = 'filedeck_allowed_domain';

	/**
	 * Term meta: a group (FileDeck_Groups post ID) admitted to this category.
	 * Doc meta: the same, per document. Both mirror TERM_USER / META_USERS so
	 * the evaluation joins the existing chain instead of opening a second one.
	 */
	const TERM_GROUP    = 'filedeck_allowed_group';
	const META_GROUPS   = '_filedeck_allowed_groups';
	const COOKIE_PREFIX = 'filedeck_cat_';
	// The protected-vault directory name, mirrored into free core. Writing the
	// vault is premium (FileDeck_Files::DIR is the authority when loaded);
	// RECOGNISING it must survive the strip, or the media guards silently stop
	// enforcing on a Pro -> free move. Keep the two in step.
	const VAULT_DIR     = 'filedeck-protected';

	/**
	 * Hook registrations.
	 */
	public static function init() {
		// A deleted user must not keep an assignment. On multisite this is not
		// housekeeping: remove_user_from_blog leaves the network account, its
		// session and its user ID intact, so a stale row would still match both
		// can_view() and the SQL clause — access to a site they were removed
		// from, invisible to the admin because the picker is per-blog.
		add_action( 'deleted_user', array( __CLASS__, 'forget_user' ) );
		add_action( 'remove_user_from_blog', array( __CLASS__, 'forget_user' ) );
		// ENFORCEMENT runs regardless of edition/licence — a lapsed licence must
		// never silently expose restricted documents, and restricted documents
		// must not leak through WordPress's own surfaces (core search, feeds,
		// the wp/v2 REST API, single pages) which don't know about FileDeck.
		add_action( 'init', array( __CLASS__, 'handle_password_unlock' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_core_query' ) );
		add_filter( 'rest_' . FileDeck_Post_Type::POST_TYPE . '_query', array( __CLASS__, 'filter_rest_query' ), 10, 2 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard_rest' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'gate_single' ) );

		// Core surfaces that reach documents WITHOUT going through the hooks above.
		// Each of these builds its own WP_Query (so pre_get_posts' is_main_query()
		// guard never fires) or reads attachments rather than documents:
		//   - wp/v2/search    — its own WP_Query; permission_callback returns true
		//   - wp/v2/media     — attachments, so rest_{cpt}_query never applies
		//   - wp-sitemap.xml  — public CPT is enumerated by default
		//   - oembed/1.0/embed — resolves a URL to a post with no query at all
		// Anything added later that lists documents must be added here too; see
		// the note on query_exclusions().
		add_filter( 'rest_post_search_query', array( __CLASS__, 'filter_rest_search_query' ), 10, 2 );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'filter_rest_attachment_query' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'filter_sitemap_query' ), 10, 2 );
		add_filter( 'oembed_response_data', array( __CLASS__, 'filter_oembed_response' ), 10, 2 );

		// A restricted category's NAME is itself sensitive — client-area names
		// especially (see FileDeck_Render's "must not appear even padlocked"
		// note). Core enumerates term names through three more surfaces that
		// never touch the document gate above:
		//   - wp/v2/filedeck_category   — rest_{taxonomy}_query
		//   - wp/v2/search?type=term    — rest_term_search_query
		//   - wp-sitemap.xml (terms)    — wp_sitemaps_taxonomies_query_args
		// Fail-closed: hide every restricted-category term from non-managers.
		add_filter( 'rest_' . FileDeck_Post_Type::TAX_CAT . '_query', array( __CLASS__, 'filter_rest_term_query' ), 10, 2 );
		add_filter( 'rest_term_search_query', array( __CLASS__, 'filter_rest_term_search_query' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( __CLASS__, 'filter_sitemap_term_query' ), 10, 2 );

		// The authoring UI for these rules ships in the separate premium build
		// (FileDeck_Access_UI); this class always enforces whatever rules exist.
	}

	/**
	 * Request cache for restricted_category_ids(). Reset via
	 * reset_restriction_cache() when restriction meta changes mid-request
	 * (term saves, importers, CLI) so enforcement never runs on stale data.
	 *
	 * @var int[]|null
	 */
	protected static $restricted_ids = null;

	/**
	 * Clear the restriction-id request cache. Writers of restriction term
	 * meta (the premium build's access/clients UIs) call this after saving.
	 */
	public static function reset_restriction_cache() {
		self::$restricted_ids = null;
	}

	/**
	 * Category term IDs that carry a role, password or client-area restriction.
	 *
	 * @return int[]
	 */
	protected static function restricted_category_ids() {
		if ( null !== self::$restricted_ids ) {
			return self::$restricted_ids;
		}
		global $wpdb;
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT tm.term_id FROM {$wpdb->termmeta} tm
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
				 WHERE tt.taxonomy = %s AND tm.meta_key IN ( %s, %s, %s, %s, %s ) AND tm.meta_value <> ''",
				FileDeck_Post_Type::TAX_CAT,
				self::TERM_ROLES,
				self::TERM_PASSWORD,
				self::TERM_USER,
				self::TERM_DOMAIN,
				self::TERM_GROUP
			)
		);
		self::$restricted_ids = array_map( 'intval', (array) $rows );
		return self::$restricted_ids;
	}

	/**
	 * The "documents assigned to me" clause — named directly, or via a group.
	 *
	 * ONE definition, because there are two callers and they have drifted
	 * before: visitor_query_exclusions() below, and
	 * FileDeck_Render::build_query_args(), which sets the same rule
	 * unconditionally on every library query. When groups were added, the
	 * render copy did not learn about them, and the result was a member who
	 * could open a document the library swore did not exist. Anything else
	 * needing the same question takes it from here rather than writing a third
	 * copy.
	 *
	 * Managers get an empty clause: they must be able to audit what they have
	 * handed out, which both callers already documented separately.
	 *
	 * @return array
	 */
	public static function assigned_clause() {
		if ( current_user_can( 'manage_options' ) ) {
			return array();
		}
		return array(
			// NOT in the hidden list: a 'users' document has to stay visible to
			// the people it is assigned to, which is the whole point of it. The
			// dedicated clause expresses "mine, or not a users-document" in SQL
			// so a non-assignee never sees the title.
			'users_unless_assigned' => get_current_user_id(),
			'assigned_groups'       => class_exists( 'FileDeck_Groups' ) ? FileDeck_Groups::groups_for_user( get_current_user_id() ) : array(),
		);
	}

	/**
	 * Query args that exclude every restricted document. Fail-closed: on the
	 * WordPress-core discovery surfaces (search/feed/REST) restricted documents
	 * are hidden from non-managers entirely — the FileDeck library render is
	 * where nuanced can_view() (padlock vs hidden) applies.
	 *
	 * @return array{meta_query?:array,tax_query?:array}
	 */
	public static function query_exclusions() {
		$ex                 = array();
		$ex['meta_query']   = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to exclude restricted documents from core query surfaces.
			array(
				'key'     => '_filedeck_visibility',
				'compare' => 'NOT EXISTS',
			),
		);
		$restricted_terms = self::restricted_category_ids();
		if ( $restricted_terms ) {
			$ex['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- required to exclude restricted-category documents.
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'term_id',
					'terms'    => $restricted_terms,
					'operator' => 'NOT IN',
				),
			);
		}
		return $ex;
	}

	/**
	 * Query exclusions matching what THIS visitor cannot view — the SQL
	 * counterpart of can_view(), for server-mode pagination with
	 * hide_protected (page totals must be computable in the query, so rows
	 * can't be dropped in PHP afterwards).
	 *
	 * Unlike query_exclusions() (fail-closed: hides every restricted doc from
	 * core surfaces), this evaluates each restriction against the current
	 * visitor: role-restricted categories they belong to and password
	 * categories they've unlocked stay visible.
	 *
	 * One documented approximation: 'author'-visibility documents are excluded
	 * for every non-manager, including their own author ("author's own" can't
	 * be expressed inside a meta OR in one WP_Query). They remain reachable via
	 * their single page and the palette.
	 *
	 * @return array{where?:array,tax_query?:array}
	 */
	public static function visitor_query_exclusions() {
		if ( current_user_can( 'manage_options' ) ) {
			return array();
		}

		$ex = array();

		// Per-document visibility. "Outside this list" (rather than "no meta at
		// all") keeps docs whose meta exists but is empty visible.
		//
		// A FileDeck_Query clause rather than a meta_query: this runs on the
		// paginated library query, where an OR'd meta clause makes the database
		// multiply out one row per postmeta row per document across the whole
		// library. See FileDeck_Query for the measurement.
		$hidden      = is_user_logged_in() ? array( 'author' ) : array( 'logged_in', 'author' );
		// 'users' is deliberately NOT in $hidden: such a document has to stay
		// visible to the people it is assigned to, which is the whole point of
		// it. assigned_clause() expresses "mine, or not a users-document" in
		// SQL so a non-assignee never sees the title.
		$ex['where'] = array( 'visibility_not_in' => $hidden ) + self::assigned_clause();

		// Category restrictions the visitor fails (wrong/no role, a locked
		// password category, or a client area they're not assigned to).
		$failing = array();
		foreach ( self::restricted_category_ids() as $term_id ) {
			if ( ! self::term_allowed( $term_id ) ) {
				$failing[] = $term_id;
			}
		}
		if ( $failing ) {
			$ex['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- required for server-mode pagination.
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'term_id',
					'terms'    => $failing,
					'operator' => 'NOT IN',
				),
			);
		}

		return $ex;
	}

	/**
	 * Query exclusions for an ANONYMOUS visitor, regardless of who is actually
	 * asking — visitor_query_exclusions() with the visitor pinned to "nobody":
	 * no manager bypass, no logged-in state, no role membership, no unlock
	 * cookies. Used by embed context (FileDeck_Publish), where the render must
	 * be identical for every viewer because cross-site iframes cannot carry our
	 * cookies reliably.
	 *
	 * Same shape as visitor_query_exclusions(): docs whose visibility meta
	 * exists but is empty stay visible (they are public).
	 *
	 * @return array{where?:array,tax_query?:array}
	 */
	public static function anonymous_query_exclusions() {
		$ex          = array();
		$ex['where'] = array(
			'visibility_not_in' => array( 'logged_in', 'author' ),
			// 0 is nobody: no assignment row is ever written for user 0, so
			// every 'users' document is excluded from an anonymous render.
			'users_unless_assigned' => 0,
		);

		// Every restricted category fails for an anonymous visitor: role and
		// client-area restrictions definitionally, password locks because the
		// unlock cookie cannot exist in this context.
		$restricted = self::restricted_category_ids();
		if ( $restricted ) {
			$ex['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- same, category restrictions.
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'term_id',
					'terms'    => $restricted,
					'operator' => 'NOT IN',
				),
			);
		}

		return $ex;
	}

	/**
	 * Category term IDs the embed (anonymous) context must never NAME — the
	 * term-dropdown counterpart of anonymous_query_exclusions(). Every
	 * restricted category qualifies: its documents are excluded from embeds,
	 * so listing its name would only advertise what's hidden, and the embed
	 * response is publicly cacheable so the list may not vary by visitor.
	 *
	 * @return int[]
	 */
	public static function anonymous_excluded_term_ids() {
		return self::with_descendants( self::restricted_category_ids() );
	}

	/**
	 * Hide restricted documents from WordPress core search, feeds and archives.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_core_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! ( $query->is_search() || $query->is_feed() || $query->is_post_type_archive( FileDeck_Post_Type::POST_TYPE ) || $query->is_tax( array( FileDeck_Post_Type::TAX_CAT, FileDeck_Post_Type::TAX_TAG ) ) ) ) {
			return;
		}
		// A specific post-type query that doesn't include our CPT is irrelevant.
		$pt = $query->get( 'post_type' );
		if ( $pt && ! in_array( FileDeck_Post_Type::POST_TYPE, (array) $pt, true ) ) {
			return;
		}
		$ex = self::query_exclusions();
		$query->set( 'meta_query', self::and_merge( $query->get( 'meta_query' ), $ex['meta_query'] ) );
		if ( isset( $ex['tax_query'] ) ) {
			$query->set( 'tax_query', self::and_merge( $query->get( 'tax_query' ), $ex['tax_query'] ) );
		}
	}

	/**
	 * Hide restricted documents from the core wp/v2 REST list endpoint.
	 *
	 * @param array           $args    WP_Query args.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function filter_rest_query( $args, $request ) {
		unset( $request );
		if ( current_user_can( 'manage_options' ) ) {
			return $args;
		}
		$ex                 = self::query_exclusions();
		$args['meta_query'] = self::and_merge( isset( $args['meta_query'] ) ? $args['meta_query'] : array(), $ex['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to exclude restricted documents from the REST list.
		if ( isset( $ex['tax_query'] ) ) {
			$args['tax_query'] = self::and_merge( isset( $args['tax_query'] ) ? $args['tax_query'] : array(), $ex['tax_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- required to exclude restricted-category documents from the REST list.
		}
		return $args;
	}

	/**
	 * Exclude restricted documents from WP core's /wp/v2/search.
	 *
	 * The core search controller has permission_callback => __return_true and
	 * builds its OWN WP_Query, so neither filter_core_query() (main query only)
	 * nor filter_rest_query() (rest_{cpt}_query) ever sees it. Without this,
	 * `/wp-json/wp/v2/search?subtype=filedeck_document&search=…` returns the id,
	 * title and URL of documents the visitor cannot open. The file stays
	 * protected, but in a document library the TITLE is frequently the sensitive
	 * part ("Q3 Redundancy List").
	 *
	 * @param array           $args    WP_Query args built by the search handler.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function filter_rest_search_query( $args, $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return $args;
		}
		// Only meddle when our CPT is actually in scope, so a site's other
		// searches are not burdened with our meta/tax joins.
		$subtypes = $request instanceof WP_REST_Request ? (array) $request->get_param( 'subtype' ) : array();
		$subtypes = array_filter( $subtypes );
		if ( $subtypes
			&& ! in_array( FileDeck_Post_Type::POST_TYPE, $subtypes, true )
			&& ! in_array( 'any', $subtypes, true ) ) {
			return $args;
		}
		return self::merge_exclusions( $args );
	}

	/**
	 * Exclude vaulted attachments from /wp/v2/media.
	 *
	 * Attachments are a different post type, so rest_{cpt}_query never applies to
	 * them. Core exposes published attachments unauthenticated, including
	 * `source_url` — which for a protected document is its real vault path. The
	 * file itself 403s (the vault deny rule holds), but the listing still leaked
	 * the filename, the vault path and the attachment title.
	 *
	 * @param array           $args    WP_Query args.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function filter_rest_attachment_query( $args, $request ) {
		unset( $request );
		if ( current_user_can( 'manage_options' ) ) {
			return $args;
		}
		$dir = self::vault_dir_name();
		if ( ! $dir ) {
			return $args;
		}
		// and_merge(), not array_merge(): a caller whose meta_query carries its
		// own top-level 'relation' => 'OR' would otherwise absorb our exclusion
		// as just another OR branch, and vaulted attachments would list again.
		$args['meta_query'] = self::and_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to exclude vaulted attachments from the media list.
			isset( $args['meta_query'] ) ? $args['meta_query'] : array(),
			array(
				array(
					'key'     => '_wp_attached_file',
					'value'   => $dir . '/',
					'compare' => 'NOT LIKE',
				),
			)
		);
		return $args;
	}

	/**
	 * Keep restricted documents out of wp-sitemap.xml.
	 *
	 * URLs only (no titles), and each one 404s via gate_single() — but publishing
	 * the URL of a restricted document still discloses its existence and slug,
	 * and invites indexing attempts.
	 *
	 * @param array  $args      WP_Query args.
	 * @param string $post_type Post type being enumerated.
	 * @return array
	 */
	public static function filter_sitemap_query( $args, $post_type ) {
		if ( FileDeck_Post_Type::POST_TYPE !== $post_type ) {
			return $args;
		}
		return self::merge_exclusions( $args );
	}

	/**
	 * Hide restricted-category terms from the wp/v2/filedeck_category list.
	 *
	 * @param array           $args    WP_Term_Query args.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function filter_rest_term_query( $args, $request ) {
		unset( $request );
		if ( current_user_can( 'manage_options' ) ) {
			return $args;
		}
		return self::exclude_restricted_terms( $args );
	}

	/**
	 * Hide restricted-category terms from wp/v2/search?type=term. The search
	 * handler builds its own WP_Term_Query across taxonomies, so neither the
	 * per-taxonomy filter above nor the document gate ever sees it.
	 *
	 * @param array           $args    WP_Term_Query args.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public static function filter_rest_term_search_query( $args, $request ) {
		unset( $request );
		if ( current_user_can( 'manage_options' ) ) {
			return $args;
		}
		return self::exclude_restricted_terms( $args );
	}

	/**
	 * Keep restricted-category terms out of the taxonomy sitemap. The sitemap
	 * is served anonymously, so there is no visitor to evaluate against — every
	 * restricted term is excluded unconditionally.
	 *
	 * @param array  $args     WP_Term_Query args.
	 * @param string $taxonomy Taxonomy being enumerated.
	 * @return array
	 */
	public static function filter_sitemap_term_query( $args, $taxonomy ) {
		if ( FileDeck_Post_Type::TAX_CAT !== $taxonomy ) {
			return $args;
		}
		return self::exclude_restricted_terms( $args );
	}

	/**
	 * Add every restricted-category term id to a WP_Term_Query's `exclude`,
	 * preserving any exclude the caller already set.
	 *
	 * @param array $args WP_Term_Query args.
	 * @return array
	 */
	protected static function exclude_restricted_terms( $args ) {
		// Descendants too: a child of a restricted category inherits the
		// restriction (see restriction_chain()), and WP_Term_Query expands
		// nothing on its own (see with_descendants()).
		$restricted = self::with_descendants( self::restricted_category_ids() );
		if ( ! $restricted ) {
			return $args;
		}
		// WP_Term_Query DISCARDS `exclude` entirely whenever `include` is
		// non-empty (class-wp-term-query.php: "If $include is non-empty,
		// $exclude is ignored"). `include` is a public REST parameter, so
		// relying on `exclude` alone would let anyone re-expose every
		// restricted term with ?include=1,2,3. Subtract from `include`
		// instead, and fail closed when nothing survives.
		if ( ! empty( $args['include'] ) ) {
			$include = array_diff( wp_parse_id_list( $args['include'] ), $restricted );
			if ( ! $include ) {
				// An empty `include` would be ignored and return everything;
				// 0 matches no term, so the query correctly yields nothing.
				$include = array( 0 );
			}
			$args['include'] = array_values( $include );
			return $args;
		}
		$existing        = isset( $args['exclude'] ) ? wp_parse_id_list( $args['exclude'] ) : array();
		$args['exclude'] = array_values( array_unique( array_merge( $existing, $restricted ) ) );
		return $args;
	}

	/**
	 * Merge query_exclusions() into a WP_Query args array.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	protected static function merge_exclusions( $args ) {
		$ex                 = self::query_exclusions();
		$args['meta_query'] = self::and_merge( isset( $args['meta_query'] ) ? $args['meta_query'] : array(), $ex['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to exclude restricted documents.
		if ( isset( $ex['tax_query'] ) ) {
			$args['tax_query'] = self::and_merge( isset( $args['tax_query'] ) ? $args['tax_query'] : array(), $ex['tax_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- required to exclude restricted-category documents.
		}
		return $args;
	}

	/**
	 * AND our exclusion clauses onto an existing meta_query/tax_query without
	 * letting the caller's own top-level `relation => OR` demote our clause to
	 * just another OR branch. The existing clause set is nested as one AND
	 * operand so its internal relation is preserved.
	 *
	 * @param mixed $existing Existing meta_query/tax_query (may be empty).
	 * @param array $added    Our exclusion clauses (a list of clause arrays).
	 * @return array
	 */
	protected static function and_merge( $existing, $added ) {
		$existing = array_filter( (array) $existing );
		if ( ! $existing ) {
			return $added;
		}
		$out = array( 'relation' => 'AND', $existing );
		foreach ( $added as $clause ) {
			$out[] = $clause;
		}
		return $out;
	}

	/**
	 * Name of the protected-vault directory.
	 *
	 * FileDeck_Files owns the vault and stays the authority when it is loaded,
	 * so a future rename has one home. But this must NOT collapse to '' when
	 * that class is absent: writing the vault is premium, and recognising it is
	 * not. Returning '' in the free build made is_vaulted_attachment() answer
	 * false for everything, which silently disabled both /wp/v2/media guards —
	 * so a site that ran Pro, vaulted its client files and later moved to the
	 * wordpress.org build went from 403 to 200 on
	 * /wp-json/wp/v2/media/<id>, handing anonymous callers the filename and the
	 * filedeck-protected/ path of every restricted document. The bytes stayed
	 * denied by the vault's own .htaccess; the metadata did not.
	 *
	 * Free core therefore carries the name itself. It is a directory name, not
	 * a premium behaviour.
	 *
	 * @return string
	 */
	protected static function vault_dir_name() {
		return class_exists( 'FileDeck_Files' ) ? (string) FileDeck_Files::DIR : self::VAULT_DIR;
	}

	/**
	 * Whether an attachment currently lives in the protected vault.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_vaulted_attachment( $attachment_id ) {
		$dir = self::vault_dir_name();
		if ( ! $dir || ! $attachment_id ) {
			return false;
		}
		$rel = (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true );
		return '' !== $rel && 0 === strpos( ltrim( $rel, '/' ), $dir . '/' );
	}

	/**
	 * Block the core wp/v2 single-item REST read of a restricted document.
	 * Uses rest_pre_dispatch (short-circuits before the controller) — returning
	 * a WP_Error from rest_prepare is unreliable.
	 *
	 * @param mixed           $result  Pre-dispatch result (WP_Error short-circuits).
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function guard_rest( $result, $server, $request ) {
		unset( $server );
		if ( is_wp_error( $result ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $result;
		}
		// Core falls back to the GET handler for HEAD, so HEAD must be gated too
		// — otherwise HEAD returns 200 (status/headers only) where GET returns
		// 403, an existence oracle for sweeping restricted-document IDs.
		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) || current_user_can( 'manage_options' ) ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( preg_match( '#^/wp/v2/' . preg_quote( FileDeck_Post_Type::POST_TYPE, '#' ) . '/(\d+)$#', $route, $m )
			&& ! self::can_view( (int) $m[1] ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to view this document.', 'filedeck' ), array( 'status' => 403 ) );
		}
		// Single-item media read: the list is filtered by filter_rest_attachment_query,
		// but /wp/v2/media/<id> bypasses the list query entirely.
		if ( preg_match( '#^/wp/v2/media/(\d+)$#', $route, $m ) && self::is_vaulted_attachment( (int) $m[1] ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to view this file.', 'filedeck' ), array( 'status' => 403 ) );
		}
		// Single-item term read: the list is filtered by filter_rest_term_query,
		// but /wp/v2/<rest_base>/<id> bypasses the list query entirely — so a
		// restricted client area's NAME was still readable by id. Fail-closed
		// on the same set that filter is built from, not per-visitor.
		$tax  = get_taxonomy( FileDeck_Post_Type::TAX_CAT );
		$base = ( $tax && ! empty( $tax->rest_base ) ) ? (string) $tax->rest_base : FileDeck_Post_Type::TAX_CAT;
		if ( preg_match( '#^/wp/v2/' . preg_quote( $base, '#' ) . '/(\d+)$#', $route, $m )
			&& in_array( (int) $m[1], self::with_descendants( self::restricted_category_ids() ), true ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to view this category.', 'filedeck' ), array( 'status' => 403 ) );
		}
		return $result;
	}

	/**
	 * Strip the oEmbed response for a restricted document.
	 *
	 * /wp-json/oembed/1.0/embed?url=… resolves any public, embeddable post and
	 * returns its title, author display name and author URL without consulting
	 * this class at all — it runs no query, so none of the filters above see
	 * it. An anonymous caller could walk ?p=<id> (document ids are sequential)
	 * and read the title of every restricted document, which is precisely the
	 * disclosure filter_rest_search_query() exists to prevent: in a document
	 * library the title is frequently the sensitive part.
	 *
	 * The embed iframe itself was never the hole — its src is a singular
	 * front-end request, so gate_single() already 404s it. Only the JSON needed
	 * closing.
	 *
	 * Fail-closed on is_restricted() rather than per-visitor can_view(): the
	 * oEmbed response is publicly cacheable, so a manager's request must not
	 * warm a cache that anonymous callers then read. Core turns a falsy return
	 * into a 404 in both WP_oEmbed_Controller::get_item() and
	 * get_oembed_response_data_for_url().
	 *
	 * @param array   $data Response data.
	 * @param WP_Post $post Post the URL resolved to.
	 * @return array|false
	 */
	public static function filter_oembed_response( $data, $post ) {
		if ( $post instanceof WP_Post
			&& FileDeck_Post_Type::POST_TYPE === $post->post_type
			&& self::is_restricted( $post->ID ) ) {
			return false;
		}
		return $data;
	}

	/**
	 * 404 the single-document page for a visitor who can't view it (the theme
	 * would otherwise render its title and description).
	 */
	public static function gate_single() {
		if ( ! is_singular( FileDeck_Post_Type::POST_TYPE ) ) {
			return;
		}
		$id = get_queried_object_id();
		if ( ! $id || self::can_view( $id ) ) {
			return;
		}

		// A configured "request access" page, but ONLY where the document's
		// existence is not itself the secret. See existence_is_secret().
		$settings = FileDeck_Settings::get();
		$page     = isset( $settings['denied_page'] ) ? (int) $settings['denied_page'] : 0;
		if ( $page && ! self::existence_is_secret( $id ) && 'publish' === get_post_status( $page ) ) {
			nocache_headers();
			wp_safe_redirect( (string) get_permalink( $page ), 302 );
			exit;
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Whether the mere EXISTENCE of a document must not be disclosed.
	 *
	 * The difference decides whether a locked document may say "you need
	 * access" or must 404 outright.
	 *
	 * A role-restricted or password-locked category already shows padlocked
	 * rows in libraries, so its documents are known to exist and a friendlier
	 * refusal costs nothing. A 'users' document or a client-area category is
	 * the opposite: those never appear in anyone else's library even as a
	 * locked row, precisely so one client cannot learn the names of another
	 * client's files. Redirecting those to a "request access" page would
	 * confirm the document exists to anyone who guessed the URL, which is the
	 * disclosure the 404 exists to prevent.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function existence_is_secret( $post_id ) {
		if ( 'users' === (string) get_post_meta( $post_id, '_filedeck_visibility', true ) ) {
			return true;
		}
		$terms = get_the_terms( $post_id, FileDeck_Post_Type::TAX_CAT );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				foreach ( self::restriction_chain( (int) $term->term_id ) as $tid ) {
					// A client area: assigned users, a group, or a domain rule.
					if ( get_term_meta( $tid, self::TERM_USER, true )
						|| get_term_meta( $tid, self::TERM_GROUP, true )
						|| get_term_meta( $tid, self::TERM_DOMAIN, true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Handle category password unlock form submission (before headers sent).
	 */
	public static function handle_password_unlock() {
		if ( empty( $_POST['filedeck_cat_unlock'] ) || empty( $_POST['filedeck_cat_unlock_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['filedeck_cat_unlock_nonce'] ), 'filedeck_cat_unlock' ) ) {
			return;
		}

		$term_id = absint( $_POST['filedeck_cat_unlock'] );

		// Throttle guesses. The anonymous unlock nonce is harvestable, so without
		// this an attacker could replay unlimited attempts. Two layers: a per-IP
		// window stops a single source, and a per-category daily FAILURE cap bounds
		// a distributed (IP-rotating) brute force against one category's password.
		// Counting only failures means legitimate unlocks never trip it and one
		// category can't be used to lock out another (no global DoS).
		$fail_key  = 'filedeck_unlockfail_' . $term_id . '_' . gmdate( 'Ymd' );
		$fail_cap  = (int) apply_filters( 'filedeck_cat_unlock_daily_fail_cap', 200 );
		$throttled = ( class_exists( 'FileDeck_REST' ) && FileDeck_REST::rate_limited( 'cat_unlock', 5, 5 * MINUTE_IN_SECONDS ) )
			|| ( (int) get_transient( $fail_key ) >= $fail_cap );
		if ( $throttled ) {
			wp_safe_redirect( add_query_arg( 'filedeck_unlock_throttled', '1', wp_get_referer() ? wp_get_referer() : home_url() ) );
			exit;
		}

		$password = isset( $_POST['filedeck_cat_password'] ) ? (string) wp_unslash( $_POST['filedeck_cat_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- password is compared verbatim; sanitizing would corrupt valid passwords.

		if ( self::verify_password( $term_id, $password ) ) {
			$stored = (string) get_term_meta( $term_id, self::TERM_PASSWORD, true );
			setcookie(
				self::COOKIE_PREFIX . $term_id,
				self::cookie_hash( $term_id, $stored ),
				time() + DAY_IN_SECONDS,
				COOKIEPATH ? COOKIEPATH : '/',
				COOKIE_DOMAIN,
				is_ssl(),
				true
			);
			wp_safe_redirect( add_query_arg( 'filedeck_unlocked', '1', wp_get_referer() ? wp_get_referer() : home_url() ) );
			exit;
		}

		// Failed attempt — count it toward the per-category daily failure cap.
		set_transient( $fail_key, (int) get_transient( $fail_key ) + 1, DAY_IN_SECONDS );
	}

	/**
	 * Whether a stored term-password value is a password hash.
	 *
	 * Matches the shapes wp_hash_password() actually produces — phpass portable,
	 * bcrypt, WordPress 6.8+'s `$wp`-prefixed bcrypt, and argon2 where a site
	 * has swapped the algorithm — rather than asking the old question, "does it
	 * start with $ and look long enough?".
	 *
	 * That heuristic locked people out: a legacy PLAINTEXT password of 20+
	 * characters beginning with `$` (`$uper$ecretPassword1`) was read as a hash,
	 * so it was checked with wp_check_password(), never matched, and could not
	 * be recovered without editing the database.
	 *
	 * Only used to gate the plaintext fallback below, never to decide whether to
	 * try the hash — so a format not listed here still verifies normally.
	 *
	 * @param string $stored Stored value.
	 * @return bool
	 */
	protected static function is_hashed( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return false;
		}
		return 1 === preg_match(
			'#^(?:'
				. '\$[PH]\$[./0-9A-Za-z]{31}'                        // phpass portable
				. '|(?:\$wp)?\$2[aby]\$\d{2}\$[./0-9A-Za-z]{53}'     // bcrypt, optionally WP-prefixed
				. '|\$argon2(?:id|i|d)\$.+'                          // argon2, if the host swapped the algo
			. ')$#',
			$stored
		);
	}

	/**
	 * Verify a submitted password against a category's stored one.
	 *
	 * Category passwords are stored hashed (wp_hash_password). A legacy
	 * plaintext value is verified once and transparently upgraded to a hash.
	 *
	 * @param int    $term_id  Category term ID.
	 * @param string $password Submitted password.
	 * @return bool
	 */
	public static function verify_password( $term_id, $password ) {
		$stored = (string) get_term_meta( $term_id, self::TERM_PASSWORD, true );
		if ( '' === $stored || '' === (string) $password ) {
			return false;
		}

		// Try the hash interpretation first, unconditionally: wp_check_password()
		// understands every format WordPress has produced — including whatever a
		// site's custom $wp_hasher installs — and simply returns false for
		// anything it cannot read.
		if ( wp_check_password( $password, $stored ) ) {
			return true;
		}

		// Legacy plaintext, from before category passwords were hashed. Gated on
		// the value not being a recognisable hash: without that, presenting the
		// stored hash itself as the password would unlock the category.
		if ( ! self::is_hashed( $stored ) && hash_equals( $stored, (string) $password ) ) {
			update_term_meta( $term_id, self::TERM_PASSWORD, wp_hash_password( $password ) );
			return true;
		}

		return false;
	}

	/**
	 * Cookie hash for an unlocked category.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $password Stored password.
	 * @return string
	 */
	protected static function cookie_hash( $term_id, $password ) {
		return hash_hmac( 'sha256', $term_id . '|' . $password, wp_salt( 'auth' ) );
	}

	/**
	 * Is a password-protected category unlocked for this visitor?
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public static function category_unlocked( $term_id ) {
		$stored = (string) get_term_meta( $term_id, self::TERM_PASSWORD, true );
		if ( ! $stored ) {
			return true;
		}
		$cookie = isset( $_COOKIE[ self::COOKIE_PREFIX . $term_id ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_PREFIX . $term_id ] ) ) : '';
		return $cookie && hash_equals( self::cookie_hash( $term_id, $stored ), $cookie );
	}

	/**
	 * Drop every assignment for a user who is going away.
	 *
	 * BOTH halves, because assignment is stored in two places and only clearing
	 * one leaves the user with more access than the site owner just revoked. The
	 * per-document rows are post meta (META_USERS); a client area assigns at the
	 * CATEGORY, as term meta (TERM_USER). Clearing only the documents meant that
	 * removing someone from the site left them able to browse and download the
	 * whole client area — on a network their account, ID and session all survive
	 * the removal, so user_assigned() kept returning true and
	 * failing_client_area_ids() kept omitting the term.
	 *
	 * On single site it also matters: the rows accumulate as ghost assignments
	 * against deleted IDs, which a restored database or a re-used ID turns back
	 * into real access.
	 *
	 * @param int $user_id User being deleted or removed from this site.
	 */
	public static function forget_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return;
		}
		// delete_post_meta_by_key would take the whole key; this removes only
		// rows whose value is this user, across every document.
		delete_metadata( 'post', 0, self::META_USERS, (string) $user_id, true );
		// The category half. Written by FileDeck_Clients and FileDeck_Access_UI
		// as add_term_meta( $term_id, TERM_USER, (int) $uid ), so the stored
		// value is an integer — passed here as a string, which is how
		// delete_metadata compares it.
		delete_metadata( 'term', 0, self::TERM_USER, (string) $user_id, true );
		self::reset_restriction_cache();
	}

	/**
	 * Can the current user view a document?
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function can_view( $post_id ) {
		// Access restrictions are enforced regardless of edition/licence — a
		// lapsed licence must never silently expose restricted documents. Only
		// the authoring UI (below/elsewhere) is gated on Pro.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		// Per-document visibility.
		$visibility = (string) get_post_meta( $post_id, '_filedeck_visibility', true );
		if ( 'logged_in' === $visibility && ! is_user_logged_in() ) {
			return false;
		}
		if ( 'users' === $visibility ) {
			if ( ! is_user_logged_in() ) {
				return false;
			}
			$assigned = array_map( 'intval', (array) get_post_meta( $post_id, self::META_USERS, false ) );
			$groups   = self::doc_groups( $post_id );
			$by_user  = in_array( get_current_user_id(), $assigned, true );
			$by_group = $groups && class_exists( 'FileDeck_Groups' )
				&& FileDeck_Groups::user_in_any( get_current_user_id(), $groups );
			// Named people OR a named group — the same OR client_allowed()
			// applies to categories. Assigning a group must not revoke the
			// individuals already named, and vice versa.
			if ( ! $by_user && ! $by_group ) {
				return false;
			}
		}
		if ( 'author' === $visibility ) {
			$post = get_post( $post_id );
			// Require an actual logged-in match — never let an anonymous visitor
			// (user id 0) through on a document whose author is 0 (imports,
			// deleted authors).
			if ( ! is_user_logged_in() || ! $post || 0 === (int) $post->post_author || get_current_user_id() !== (int) $post->post_author ) {
				return false;
			}
		}

		// Category restrictions (roles + password + client-area assignment).
		// term_allowed() walks each term's ancestors, so a document filed only
		// in a sub-category still answers to the parent's rules.
		$terms = get_the_terms( $post_id, FileDeck_Post_Type::TAX_CAT );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! self::term_allowed( $term->term_id ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether THIS visitor clears a category's restrictions: its allowed roles,
	 * its client-area assignment, and its password lock.
	 *
	 * The single expression of the rule. It was written out longhand in both
	 * can_view() and visitor_query_exclusions(), which is how those two drifted
	 * apart before; anything else needing the same question (the front-end
	 * submission form, which must not let a visitor file documents into a
	 * category they cannot even see) gets it from here rather than making a
	 * third copy.
	 *
	 * Deliberately no manage_options bypass — both callers grant managers
	 * everything before they reach this, and a helper that silently returned
	 * true for admins would be a trap for the next caller.
	 *
	 * Restrictions are INHERITED: a category is clear only if the visitor also
	 * clears every ancestor. See restriction_chain() for why.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function term_allowed( $term_id ) {
		foreach ( self::restriction_chain( (int) $term_id ) as $id ) {
			if ( ! self::term_clear( $id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A term plus every ancestor of it — the set of categories whose
	 * restrictions apply to anything filed in that term.
	 *
	 * WordPress does not inherit term meta down a hierarchy, so a restriction
	 * set on "Acme Corp" is invisible when you read the meta of its child
	 * "Smith v Jones". The SQL half of every rule in this class, however,
	 * already behaves as though it does: each exclusion clause is a
	 * WP_Tax_Query term_id clause on a hierarchical taxonomy, and core's
	 * clean_query() expands those to descendants (include_children defaults to
	 * true) regardless of operator. So a NOT IN on a restricted parent already
	 * excluded its children's documents from every listing.
	 *
	 * Without this walk the two halves disagreed, and they disagreed in the
	 * direction that fails open: a document filed only in a sub-category of a
	 * client area was hidden from every library, core search, wp/v2 list and
	 * the sitemap — so the owner saw it correctly protected — while can_view()
	 * waved anonymous visitors through to the download route, the single page
	 * and the wp/v2 single read, and is_restricted() being false meant the file
	 * was never moved into the vault, leaving its raw uploads URL live. Nested
	 * client categories are documented behaviour (the KB's secure-client-folders
	 * article uses exactly this shape), so this was reachable by following the
	 * instructions.
	 *
	 * @param int $term_id Category term ID.
	 * @return int[] The term followed by its ancestors, nearest first.
	 */
	protected static function restriction_chain( $term_id ) {
		$term_id = (int) $term_id;
		if ( ! $term_id ) {
			return array();
		}
		$chain = array( $term_id );
		foreach ( get_ancestors( $term_id, FileDeck_Post_Type::TAX_CAT, 'taxonomy' ) as $ancestor ) {
			$chain[] = (int) $ancestor;
		}
		return $chain;
	}

	/**
	 * A set of term ids plus every descendant of each — restriction_chain()
	 * pointed the other way, for the surfaces that hide term NAMES.
	 *
	 * The document surfaces don't need this: they exclude via WP_Tax_Query,
	 * which expands to descendants on its own. The term surfaces do, because
	 * WP_Term_Query's `exclude`/`include` and wp_dropdown_categories' `exclude`
	 * take literal ids and expand nothing — so a client area's own name was
	 * suppressed while its child's ("Smith v Jones") stayed listed in the wp/v2
	 * term list, term search, sitemap and every category dropdown.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @return int[] Deduplicated ids including descendants.
	 */
	protected static function with_descendants( $term_ids ) {
		$out = array();
		foreach ( (array) $term_ids as $term_id ) {
			$term_id = (int) $term_id;
			$out[]   = $term_id;
			$kids    = get_term_children( $term_id, FileDeck_Post_Type::TAX_CAT );
			if ( $kids && ! is_wp_error( $kids ) ) {
				foreach ( $kids as $child ) {
					$out[] = (int) $child;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether the visitor clears ONE category's own restrictions, ignoring the
	 * hierarchy. Callers want term_allowed(); this is its per-term step.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	protected static function term_clear( $term_id ) {
		$term_id = (int) $term_id;

		$roles = get_term_meta( $term_id, self::TERM_ROLES, true );
		if ( is_array( $roles ) && $roles ) {
			$user = wp_get_current_user();
			if ( ! $user->exists() || ! array_intersect( $roles, (array) $user->roles ) ) {
				return false;
			}
		}
		if ( ! self::client_allowed( $term_id ) ) {
			return false;
		}
		return self::category_unlocked( $term_id );
	}

	/**
	 * Client-area terms the current visitor is NOT assigned to. Used by the
	 * library renderer to drop those documents from every render path
	 * entirely — client areas are private portals, and unlike role/password
	 * restrictions their document titles must not appear even padlocked.
	 *
	 * @return int[]
	 */
	public static function failing_client_area_ids() {
		if ( current_user_can( 'manage_options' ) ) {
			return array();
		}
		$failing = array();
		foreach ( self::restricted_category_ids() as $term_id ) {
			if ( ! self::client_allowed( $term_id ) ) {
				$failing[] = $term_id;
			}
		}
		// Descendants inherit the assignment requirement, and this list is used
		// as a literal `exclude` on category dropdowns as well as a tax_query
		// (which would have expanded them anyway).
		return self::with_descendants( $failing );
	}

	/**
	 * Category term IDs this visitor must not even see NAMED.
	 *
	 * Broader than failing_client_area_ids(), which only covers client areas.
	 * This asks the full per-visitor question — term_allowed() — so it also
	 * catches role-restricted and password-locked categories, while still
	 * letting through a role-restricted category the visitor legitimately
	 * qualifies for (which a blanket "every restricted category" list, like
	 * anonymous_excluded_term_ids(), would wrongly hide from them).
	 *
	 * Use this for any front-end control that offers a choice of category. A
	 * category name is itself confidential here — "Chen v. Meridian" or
	 * "Redundancy Consultation 2026" tells an outsider what exists.
	 *
	 * @return int[]
	 */
	public static function failing_term_ids() {
		if ( current_user_can( 'manage_options' ) ) {
			return array();
		}
		$failing = array();
		foreach ( self::restricted_category_ids() as $term_id ) {
			if ( ! self::term_allowed( $term_id ) ) {
				$failing[] = $term_id;
			}
		}
		// Descendants inherit the restriction, and this is used as a literal
		// `exclude` on dropdowns, which expand nothing on their own.
		return self::with_descendants( $failing );
	}

	/**
	 * Client-area check: when a category has assigned users, only they pass.
	 * A category with no assignments is not a client area — everyone passes.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function user_assigned( $term_id ) {
		$assigned = array_map( 'intval', (array) get_term_meta( $term_id, self::TERM_USER, false ) );
		if ( ! $assigned ) {
			return true;
		}
		return is_user_logged_in() && in_array( get_current_user_id(), $assigned, true );
	}

	/**
	 * The full client-area rule: named users OR a matching email domain.
	 *
	 * The two are deliberately an OR, not an AND. "Everyone at acme.example,
	 * plus these two contractors" is the shape people actually ask for, and
	 * ANDing them would mean a domain rule silently revoked every individually
	 * assigned user the moment it was added.
	 *
	 * A category carrying neither is not a client area and everyone passes —
	 * same contract user_assigned() has always had.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function client_allowed( $term_id ) {
		$term_id = (int) $term_id;
		$users   = array_map( 'intval', (array) get_term_meta( $term_id, self::TERM_USER, false ) );
		$domains = self::term_domains( $term_id );
		$groups  = self::term_groups( $term_id );

		if ( ! $users && ! $domains && ! $groups ) {
			return true;
		}
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( $users && in_array( get_current_user_id(), $users, true ) ) {
			return true;
		}
		if ( $domains && in_array( self::current_email_domain(), $domains, true ) ) {
			return true;
		}
		return $groups && class_exists( 'FileDeck_Groups' )
			&& FileDeck_Groups::user_in_any( get_current_user_id(), $groups );
	}

	/**
	 * The groups assigned to a category.
	 *
	 * @param int $term_id Category term ID.
	 * @return int[]
	 */
	public static function term_groups( $term_id ) {
		return array_values( array_filter( array_map( 'intval', (array) get_term_meta( (int) $term_id, self::TERM_GROUP, false ) ) ) );
	}

	/**
	 * The groups named on a document.
	 *
	 * @param int $post_id Document ID.
	 * @return int[]
	 */
	public static function doc_groups( $post_id ) {
		return array_values( array_filter( array_map( 'intval', (array) get_post_meta( (int) $post_id, self::META_GROUPS, false ) ) ) );
	}

	/**
	 * The email domains assigned to a category, normalised.
	 *
	 * @param int $term_id Category term ID.
	 * @return string[]
	 */
	public static function term_domains( $term_id ) {
		$out = array();
		foreach ( (array) get_term_meta( (int) $term_id, self::TERM_DOMAIN, false ) as $domain ) {
			$domain = self::normalise_domain( $domain );
			if ( '' !== $domain ) {
				$out[] = $domain;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Lowercase a domain and drop a leading "@" or "*@", so "@Acme.Example",
	 * "*@acme.example" and "acme.example" are one rule rather than three.
	 *
	 * @param string $domain Raw entry.
	 * @return string Normalised domain, or '' when it is not one.
	 */
	public static function normalise_domain( $domain ) {
		$domain = strtolower( trim( (string) $domain ) );
		$domain = preg_replace( '/^\*?@/', '', $domain );
		// Must look like a domain: at least one dot, no spaces or @ left over.
		return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', (string) $domain ) ? (string) $domain : '';
	}

	/**
	 * The current user's email domain, lowercased.
	 *
	 * Read from the user record, never from anything the visitor supplies —
	 * an unverified address a visitor could edit would make this a
	 * self-service key to every domain-gated category.
	 *
	 * @return string
	 */
	protected static function current_email_domain() {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$user = wp_get_current_user();
		$mail = $user && isset( $user->user_email ) ? (string) $user->user_email : '';
		$at   = strrpos( $mail, '@' );
		return ( false === $at ) ? '' : strtolower( substr( $mail, $at + 1 ) );
	}

	/**
	 * Whether a document is restricted at all (for padlock display).
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function is_restricted( $post_id ) {
		if ( get_post_meta( $post_id, '_filedeck_visibility', true ) ) {
			return true;
		}
		// A WordPress post password counts: the download route already refuses
		// it (validate() checks post_password_required), and treating it as a
		// restriction is what moves the file into the protected vault — without
		// this, a password-protected document's file stayed reachable at its
		// raw uploads URL, an ungated second door past the password.
		$post = get_post( $post_id );
		if ( $post && '' !== (string) $post->post_password ) {
			return true;
		}
		// Ancestors count: a restriction on a parent category applies to a
		// document filed only in its child (see restriction_chain()). This
		// drives vaulting via FileDeck_Files::should_protect(), so missing an
		// inherited restriction here left the file at a public uploads URL.
		$terms = get_the_terms( $post_id, FileDeck_Post_Type::TAX_CAT );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				foreach ( self::restriction_chain( (int) $term->term_id ) as $term_id ) {
					if ( get_term_meta( $term_id, self::TERM_ROLES, true )
						|| get_term_meta( $term_id, self::TERM_PASSWORD, true )
						|| get_term_meta( $term_id, self::TERM_USER, true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Render the unlock form for a password-protected category.
	 *
	 * @param WP_Term $term Category term.
	 * @return string
	 */
	/**
	 * Whether this visitor's IP clears the site's IP rules.
	 *
	 * Site-wide policy rather than per-document authorization, so the download
	 * route checks it alongside expiry and the download limit — BEFORE a signed
	 * share link short-circuits the per-visitor checks. "Only our network may
	 * reach these files" has to bind a share link too, or the control is
	 * decorative.
	 *
	 * Site managers are exempt. A mistyped allowlist would otherwise lock the
	 * owner out of their own library with no way back in through the front end,
	 * and can_view() already takes the same position for the same reason.
	 *
	 * Fails OPEN on an empty rule list: an allowlist mode with nothing in it is
	 * a half-finished setting, not an instruction to refuse the world.
	 *
	 * @return bool
	 */
	public static function ip_allowed() {
		$settings = FileDeck_Settings::get();
		$mode     = isset( $settings['ip_mode'] ) ? (string) $settings['ip_mode'] : 'off';
		if ( 'allow' !== $mode && 'deny' !== $mode ) {
			return true;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$raw   = isset( $settings['ip_rules'] ) ? (string) $settings['ip_rules'] : '';
		$rules = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
		if ( ! $rules ) {
			return true;
		}

		$ip = class_exists( 'FileDeck_REST' ) ? FileDeck_REST::client_ip() : '';
		if ( '' === $ip ) {
			// No address to judge (CLI, a proxy that stripped it). Allow-mode
			// cannot confirm the visitor is inside, deny-mode cannot confirm
			// they are on the list; both answers are the cautious one.
			return 'deny' === $mode;
		}

		$matched = false;
		foreach ( $rules as $rule ) {
			if ( self::ip_matches( $ip, $rule ) ) {
				$matched = true;
				break;
			}
		}

		return 'allow' === $mode ? $matched : ! $matched;
	}

	/**
	 * Whether an IP falls inside a rule — a bare address or a CIDR range.
	 *
	 * Compares packed binary (inet_pton), so IPv4 and IPv6 both work and a
	 * v4 address is never accidentally matched against a v6 range.
	 *
	 * @param string $ip   Client address.
	 * @param string $rule Address or CIDR.
	 * @return bool
	 */
	protected static function ip_matches( $ip, $rule ) {
		$parts  = explode( '/', $rule, 2 );
		$subnet = trim( $parts[0] );
		$packed = @inet_pton( $ip );     // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is a false return, not an error to report.
		$target = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above; rules are user-typed and may be malformed.

		if ( false === $packed || false === $target || strlen( $packed ) !== strlen( $target ) ) {
			return false;
		}
		if ( ! isset( $parts[1] ) || '' === trim( $parts[1] ) ) {
			return $packed === $target;
		}

		$bits = (int) trim( $parts[1] );
		$max  = strlen( $packed ) * 8;
		if ( $bits < 0 || $bits > $max ) {
			return false;
		}
		$whole = intdiv( $bits, 8 );
		$rest  = $bits % 8;
		if ( $whole > 0 && 0 !== strncmp( $packed, $target, $whole ) ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}
		$mask = chr( ( 0xFF << ( 8 - $rest ) ) & 0xFF );
		return ( $packed[ $whole ] & $mask ) === ( $target[ $whole ] & $mask );
	}

	public static function unlock_form( $term ) {
		ob_start();
		?>
		<form method="post" class="fdk-unlock-form">
			<p><?php echo esc_html( sprintf( /* translators: %s category name */ __( 'The category “%s” is password protected.', 'filedeck' ), $term->name ) ); ?></p>
			<input type="password" name="filedeck_cat_password" placeholder="<?php esc_attr_e( 'Password', 'filedeck' ); ?>" required />
			<input type="hidden" name="filedeck_cat_unlock" value="<?php echo esc_attr( (string) $term->term_id ); ?>" />
			<?php wp_nonce_field( 'filedeck_cat_unlock', 'filedeck_cat_unlock_nonce' ); ?>
			<button type="submit" class="fdk-dl-button"><?php esc_html_e( 'Unlock', 'filedeck' ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}
}
