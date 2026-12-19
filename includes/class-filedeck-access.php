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

	/**
	 * Term meta: a membership plan admitted to this category, written
	 * `provider:id` (see FileDeck_Memberships). Doc meta: the same, per
	 * document. A fourth arm on the same OR as users / domains / groups, so a
	 * site can gate on the membership plugin it already sells with instead of
	 * keeping a parallel FileDeck group in step by hand.
	 */
	const TERM_PLAN     = 'filedeck_allowed_plan';
	const META_PLANS    = '_filedeck_allowed_plans';

	/**
	 * Term meta: this category is a client area ('1'). Written the moment it
	 * first stores a client rule (mark_client_area(), on every term-meta write,
	 * whoever makes it), and removed only by make_public() or by deleting the
	 * category. With the marker and no rule left, the area admits nobody.
	 *
	 * Without it a category was a client area only while it STORED a rule, so
	 * every path that removed the last one published the area: a deleted
	 * client, a client removed from a network site, a deleted group, a cleared
	 * field. Each was patched where it was found (FD-1018-H1, FD-1105-H2/H3/H4);
	 * this makes "removing a rule" and "opening the area" different acts.
	 */
	const TERM_CLIENT_AREA = 'filedeck_client_area';

	/**
	 * User meta: the address email-domain rules trust for this person, pinned
	 * when they change their own address in a way nobody confirmed (see
	 * track_email_change()). Absent = the account's current address.
	 */
	const TRUSTED_EMAIL = 'filedeck_domain_email';
	const COOKIE_PREFIX = 'filedeck_cat_';
	// The protected-vault directory name, mirrored into free core. Writing the
	// vault is premium (FileDeck_Files::DIR is the authority when loaded);
	// RECOGNISING it must survive the strip, or the media guards silently stop
	// enforcing on a Pro -> free move. Keep the two in step.
	const VAULT_DIR     = 'filedeck-protected';

	/**
	 * Query var exclude_protected_attachments() sets on the wp/v2/media list
	 * and the Media Library's, asking filter_media_list_where() to drop
	 * attachments of restricted documents.
	 */
	const MEDIA_LIST_VAR = 'filedeck_hide_restricted_children';

	/**
	 * Query var filter_documents_list() sets on the Documents list, asking
	 * filter_documents_list_where() for documents_list_where().
	 */
	const DOCS_LIST_VAR = 'filedeck_documents_list';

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
		// The sticky client-area marker (TERM_CLIENT_AREA). Priority 1: before
		// anything else reacts to the write. The pre-change hooks run while the
		// old rows still exist, so an area is marked before its last rule goes,
		// whoever removes it — a screen, an importer, WP-CLI, another plugin.
		add_action( 'added_term_meta', array( __CLASS__, 'mark_on_rule_write' ), 1, 3 );
		add_action( 'updated_term_meta', array( __CLASS__, 'mark_on_rule_write' ), 1, 3 );
		add_action( 'update_term_meta', array( __CLASS__, 'mark_before_rule_change' ), 1, 3 );
		add_action( 'delete_term_meta', array( __CLASS__, 'mark_before_rule_change' ), 1, 3 );
		add_filter( 'delete_term_metadata', array( __CLASS__, 'keep_marker' ), 1, 5 );
		add_filter( 'delete_term_metadata_by_mid', array( __CLASS__, 'keep_marker_by_mid' ), 1, 2 );
		add_filter( 'update_term_metadata', array( __CLASS__, 'keep_marker_value' ), 1, 5 );
		add_filter( 'update_term_metadata_by_mid', array( __CLASS__, 'keep_marker_value_by_mid' ), 1, 4 );
		add_filter( 'add_term_metadata', array( __CLASS__, 'keep_marker_added' ), 1, 5 );
		add_action( 'pre_delete_term', array( __CLASS__, 'note_term_deleting' ), 1, 1 );
		add_action( 'delete_term', array( __CLASS__, 'forget_term_deleting' ), 1, 1 );
		// An email address is an access credential here (email-domain rules),
		// so which address counts is decided by HOW it changed. Priority 1:
		// before anything else reacts to the new address.
		add_action( 'profile_update', array( __CLASS__, 'track_email_change' ), 1, 2 );
		add_action( 'user_register', array( __CLASS__, 'track_registration' ), 1, 1 );
		// Setting a password from an emailed link proves the mailbox.
		add_action( 'after_password_reset', array( __CLASS__, 'trust_after_reset' ), 10, 1 );
		add_action( 'woocommerce_customer_reset_password', array( __CLASS__, 'trust_after_reset' ), 10, 1 );
		add_action( 'wpmu_activate_user', array( __CLASS__, 'trust_current_email' ), 10, 1 );
		// A category hidden from a writer is not theirs to file into either.
		// Priority 0: before the search blob (10), thumbnails (39) and the
		// vault (40) react to where the document now sits.
		add_action( 'set_object_terms', array( __CLASS__, 'guard_filed_terms' ), 0, 6 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'enter_rest_callback' ), 0 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'leave_rest_callback' ), PHP_INT_MAX );
		add_action( 'admin_notices', array( __CLASS__, 'refused_filing_notice' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'trusted_email_field' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_trusted_email_field' ) );
		// ENFORCEMENT runs regardless of edition/licence — a lapsed licence must
		// never silently expose restricted documents, and restricted documents
		// must not leak through WordPress's own surfaces (core search, feeds,
		// the wp/v2 REST API, single pages) which don't know about FileDeck.
		add_action( 'init', array( __CLASS__, 'handle_password_unlock' ) );
		// Last, so it judges the post type the query ends up with. A theme's
		// functions.php loads after this plugin, so its "show documents on the
		// blog home" callback at the default priority used to run AFTER this
		// one: we saw no post type, stood aside, and the theme then added
		// documents to an unfiltered list. The exclusions are ANDed in, so
		// running after everyone else cannot be undone by anyone earlier.
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_core_query' ), PHP_INT_MAX );
		// The searches wp-admin runs, which filter_core_query() leaves alone.
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_admin_search' ), PHP_INT_MAX );
		add_filter( 'rest_' . FileDeck_Post_Type::POST_TYPE . '_query', array( __CLASS__, 'filter_rest_query' ), 10, 2 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard_rest' ), 10, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'guard_rest_item' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'gate_single' ) );
		// WordPress's own "may this user read this post?", which wp-admin asks
		// before printing a document's excerpt. Last, so the do_not_allow it
		// adds is not mapped away again.
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_read_post' ), PHP_INT_MAX, 4 );
		// The media modal's "Uploaded to": WordPress before 7.1 names the
		// document without asking read_post.
		add_filter( 'wp_prepare_attachment_for_js', array( __CLASS__, 'filter_attachment_parent_for_js' ), PHP_INT_MAX, 2 );
		// The Media Library, which WordPress opens to anyone who may upload: the
		// grid and the media modal list over admin-ajax, upload.php's list view
		// is its main query, and get-attachment hands out one file by id. Last,
		// so a media-folder plugin's own narrowing runs first and cannot undo
		// ours.
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'filter_media_library_args' ), PHP_INT_MAX );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_media_library_list' ), PHP_INT_MAX );
		add_filter( 'wp_prepare_attachment_for_js', array( __CLASS__, 'filter_protected_attachment_for_js' ), PHP_INT_MAX, 2 );
		// The Documents list (edit.php), which WordPress opens to anyone who
		// may write a document: its rows, the counts on its view links, and
		// Quick Edit's category checklist. Last, like the searches above.
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_documents_list' ), PHP_INT_MAX );
		add_filter( 'posts_where', array( __CLASS__, 'filter_documents_list_where' ), 10, 2 );
		add_filter( 'wp_count_posts', array( __CLASS__, 'filter_documents_list_counts' ), 10, 3 );
		add_filter( 'quick_edit_show_taxonomy', array( __CLASS__, 'filter_quick_edit_taxonomy' ), PHP_INT_MAX, 3 );
		// The same files everywhere else an attachment id is turned into its
		// URL: [gallery] and [playlist] (first, so a gallery plugin later on the
		// filter only ever sees the ids that are left), admin-ajax
		// parse-media-shortcode, which renders them for any logged-in user,
		// the editor's insert-image and featured-image helpers, and a featured
		// image saved by any editor (it publishes the URL with the post).
		add_filter( 'post_gallery', array( __CLASS__, 'filter_gallery_shortcode' ), PHP_INT_MIN, 2 );
		add_filter( 'post_playlist', array( __CLASS__, 'filter_playlist_shortcode' ), PHP_INT_MIN, 2 );
		add_action( 'wp_ajax_parse-media-shortcode', array( __CLASS__, 'guard_parse_media_shortcode' ), 0 );
		add_action( 'wp_ajax_send-attachment-to-editor', array( __CLASS__, 'guard_attachment_by_id' ), 0 );
		add_action( 'wp_ajax_get-post-thumbnail-html', array( __CLASS__, 'guard_attachment_by_id' ), 0 );
		add_filter( 'update_post_metadata', array( __CLASS__, 'guard_featured_image' ), 10, 4 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'guard_featured_image' ), 10, 4 );
		// Priority 0: the point is to answer before anything REDIRECTS an
		// attachment request — redirect_canonical() at 10 sends it to the file
		// URL when attachment pages are off, and SEO plugins that send
		// attachment URLs to the file or the parent do it from here too.
		add_action( 'template_redirect', array( __CLASS__, 'gate_attachment' ), 0 );
		// Same priority, for the same reason: the posts a page loaded that
		// neither gate above is asked about.
		add_action( 'template_redirect', array( __CLASS__, 'gate_loaded_posts' ), 0 );

		// Core redirects that run before gate_single() can refuse anything, and
		// name the post they redirect to in the Location header. Last, so they
		// judge the URL every other filter has settled on.
		add_filter( 'redirect_canonical', array( __CLASS__, 'filter_redirect_canonical' ), PHP_INT_MAX, 2 );
		add_filter( 'old_slug_redirect_post_id', array( __CLASS__, 'filter_old_slug_redirect' ), PHP_INT_MAX );

		// Core surfaces that reach documents WITHOUT going through the hooks above.
		// Each of these builds its own WP_Query (so pre_get_posts' is_main_query()
		// guard never fires) or reads attachments rather than documents:
		//   - wp/v2/search    — its own WP_Query; permission_callback returns true
		//   - wp/v2/media     — attachments, so rest_{cpt}_query never applies
		//   - wp-sitemap.xml  — public CPT is enumerated by default
		//   - oembed/1.0/embed — resolves a URL to a post with no query at all
		//   - the Query Loop block — its own WP_Query, from block attributes
		//   - previous/next post links — get_adjacent_post() writes its own SQL
		// Anything added later that lists documents must be added here too; see
		// the note on query_exclusions(). Anything that describes an ATTACHMENT
		// asks attachment_is_protected().
		add_filter( 'rest_post_search_query', array( __CLASS__, 'filter_rest_search_query' ), 10, 2 );
		// Last, like filter_core_query(), so it judges the final post type.
		add_filter( 'query_loop_block_query_vars', array( __CLASS__, 'filter_query_loop_vars' ), PHP_INT_MAX );
		add_filter( 'get_previous_post_where', array( __CLASS__, 'filter_adjacent_where' ), 10, 5 );
		add_filter( 'get_next_post_where', array( __CLASS__, 'filter_adjacent_where' ), 10, 5 );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'filter_rest_attachment_query' ), 10, 2 );
		add_filter( 'posts_where', array( __CLASS__, 'filter_media_list_where' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'filter_sitemap_query' ), 10, 2 );
		add_filter( 'oembed_response_data', array( __CLASS__, 'filter_oembed_response' ), 10, 2 );
		// WordPress 6.8+ asks this before building any oEmbed response (and
		// before printing discovery links); oembed_response_data above is the
		// same answer for the versions that do not.
		add_filter( 'is_post_embeddable', array( __CLASS__, 'filter_post_embeddable' ), 10, 2 );
		// And the embed card a post already stored: see filter_embed_html().
		add_filter( 'embed_oembed_html', array( __CLASS__, 'filter_embed_html' ), 10, 2 );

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
		// Yoast SEO and Rank Math build sitemaps of their own, with queries
		// neither filter above reaches. Both pass every entry through a filter
		// of the same shape before printing it.
		add_filter( 'wpseo_sitemap_entry', array( __CLASS__, 'filter_seo_sitemap_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'filter_seo_sitemap_entry' ), 10, 3 );
		//   - core term blocks (Categories, Tag Cloud, the Terms Query's term
		//     template) and the Tag Cloud widget — plain get_terms(); see
		//     wrap_term_blocks(). After every block is registered.
		add_action( 'init', array( __CLASS__, 'wrap_term_blocks' ), PHP_INT_MAX );
		add_filter( 'get_terms_args', array( __CLASS__, 'filter_block_terms' ), 10, 2 );
		add_filter( 'widget_tag_cloud_args', array( __CLASS__, 'filter_tag_cloud_widget' ) );
		//   - block bindings to a term's data (WordPress 6.9+), read by id
		add_filter( 'block_bindings_source_value', array( __CLASS__, 'filter_term_binding' ), 10, 4 );
		//   - the category's own archive, which prints its name as the title
		add_action( 'template_redirect', array( __CLASS__, 'gate_category_archive' ), 0 );
		//   - core's own lookups open to anyone who may write: the tag search
		//     and the "most used" tag cloud behind the classic editor's term
		//     box (admin-ajax, no nonce, assign_terms = edit_posts) and XML-RPC
		//     wp.getTerms / wp.getTerm. These name every category, so a
		//     Contributor enumerated client areas two letters at a time.
		//     Before core's handlers (priority 1).
		add_action( 'wp_ajax_ajax-tag-search', array( __CLASS__, 'guard_writer_term_lookups' ), 0 );
		add_action( 'wp_ajax_get-tagcloud', array( __CLASS__, 'guard_writer_term_lookups' ), 0 );
		add_action( 'xmlrpc_call', array( __CLASS__, 'guard_xmlrpc_term_lookups' ), 10, 1 );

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
				 WHERE tt.taxonomy = %s AND tm.meta_key IN ( %s, %s, %s, %s, %s, %s, %s ) AND tm.meta_value <> ''",
				FileDeck_Post_Type::TAX_CAT,
				self::TERM_ROLES,
				self::TERM_PASSWORD,
				self::TERM_USER,
				self::TERM_DOMAIN,
				self::TERM_GROUP,
				self::TERM_PLAN,
				self::TERM_CLIENT_AREA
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
			// Same reason as groups: a document shared with a membership plan
			// the visitor holds must not be openable-but-invisible.
			'assigned_plans'        => class_exists( 'FileDeck_Memberships' ) ? FileDeck_Memberships::plans_for_user( get_current_user_id() ) : array(),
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
		// Samples too, on every core surface these clauses reach (wp/v2/search,
		// the sitemap): a visitor must not find a sample title through the
		// site search that the library itself would never show them.
		if ( ! FileDeck_Sample_Content::visible_to_current_user() ) {
			$ex['meta_query'][] = array(
				'key'     => FileDeck_Sample_Content::MARKER,
				'compare' => 'NOT EXISTS',
			);
		}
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
			// Nobody anonymous is an editor, so the sample library is out too
			// — including from the site-wide search vocabulary built here.
			'not_sample'            => true,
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
	 * Hide restricted documents from every listing WordPress builds on the
	 * front end by itself: core search, feeds, the FileDeck taxonomy archives,
	 * and any other archive that is asked for documents.
	 *
	 * That last part is why this no longer asks what KIND of listing it is.
	 * The post type is public with has_archive => false, so
	 * /?post_type=filedeck_document is not a post-type archive at all —
	 * WordPress calls it the blog home — while /2026/?post_type=… is a date
	 * archive and /author/<name>/?post_type=… an author archive. Filtering
	 * only search, feeds and "our archive" let all three through, and the
	 * theme's loop listed every published restricted and client-area document
	 * to anyone: titles, content, slugs, featured images.
	 *
	 * So a query that names documents (on their own, among other types, or as
	 * 'any') is filtered whatever WordPress calls the page. One that names no
	 * post type reaches documents only through search, a feed or a FileDeck
	 * taxonomy archive, as before.
	 *
	 * A single document is gate_single()'s to answer — per visitor, and with
	 * the request-access page where that is allowed — except in a feed, which
	 * stays fail-closed like every feed: a document's comment feed names it.
	 * A "single" query can load more than one post (a slug shared across the
	 * post types it names); gate_loaded_posts() answers for the rest.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_core_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || current_user_can( 'manage_options' ) ) {
			return;
		}
		$pt = $query->get( 'post_type' );
		if ( $pt ) {
			if ( ! self::names_documents( $pt ) ) {
				return;
			}
			if ( $query->is_singular() && ! $query->is_feed() ) {
				return;
			}
		} elseif ( ! ( $query->is_search() || $query->is_feed() || $query->is_tax( array( FileDeck_Post_Type::TAX_CAT, FileDeck_Post_Type::TAX_TAG ) ) ) ) {
			return;
		}
		$ex = self::query_exclusions();
		$query->set( 'meta_query', self::and_merge( $query->get( 'meta_query' ), $ex['meta_query'] ) );
		if ( isset( $ex['tax_query'] ) ) {
			$query->set( 'tax_query', self::and_merge( $query->get( 'tax_query' ), $ex['tax_query'] ) );
		}
	}

	/**
	 * Keep restricted documents out of the searches wp-admin and admin-ajax
	 * run, for anyone who may not edit other people's documents.
	 *
	 * filter_core_query() stands aside in wp-admin, and there WordPress
	 * searches a document's excerpt and body as well as its title: the
	 * Documents list's search box, the link dialog, Find Posts and the
	 * supersede picker all returned a client-area document whenever its text
	 * held the search term. Each result is a yes or no about text the
	 * searcher may not read, so a Contributor could recover a restricted
	 * description a few letters at a time without ever being shown it.
	 *
	 * Fail-closed, like the front-end search: someone who may open some of
	 * these documents (a client who also writes) finds them in the Documents
	 * list, whose own search box follows the list's per-person rule instead
	 * (filter_documents_list()). An Author's own restricted documents drop out
	 * of these other searches for the same reason ("mine" cannot be ORed into
	 * these clauses). pre_get_posts rather than a SQL filter because it runs
	 * for get_posts() too, which suppresses the posts_* filters and is what
	 * Find Posts and the supersede picker use.
	 *
	 * With no search term most admin queries are not searches and are left
	 * alone, but the link dialog and Find Posts (is_core_post_picker()) then
	 * list the newest posts of every public type, a page at a time: every
	 * published document's title and link to anyone who may write a post.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_admin_search( $query ) {
		if ( ! ( is_admin() || wp_doing_ajax() ) || ! $query instanceof WP_Query ) {
			return;
		}
		if ( '' === trim( (string) $query->get( 's' ) ) && ! self::is_core_post_picker() ) {
			return;
		}
		// The Documents list's search is the list's to narrow: it shows only
		// what the user may open, and keeps their own documents, which this
		// rule would take from them.
		if ( self::is_documents_list( $query ) ) {
			return;
		}
		// No post_type in a search is core's 'any'.
		$pt = $query->get( 'post_type' );
		if ( $pt && ! self::names_documents( $pt ) ) {
			return;
		}
		if ( self::edits_others_documents() ) {
			return;
		}
		$ex = self::query_exclusions();
		$query->set( 'meta_query', self::and_merge( $query->get( 'meta_query' ), $ex['meta_query'] ) );
		if ( isset( $ex['tax_query'] ) ) {
			$query->set( 'tax_query', self::and_merge( $query->get( 'tax_query' ), $ex['tax_query'] ) );
		}
	}

	/**
	 * Whether this is one of the post pickers core answers over admin-ajax to
	 * anyone who may write a post: the classic editor's link dialog
	 * (wp-link-ajax) and the Media Library's Find Posts (find_posts). Neither
	 * checks a capability beyond its nonce, and both list without a search.
	 *
	 * @return bool
	 */
	protected static function is_core_post_picker() {
		if ( ! wp_doing_ajax() || ! isset( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which core handler is running; core checks its nonce.
			return false;
		}
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
		return in_array( $action, array( 'wp-link-ajax', 'find_posts' ), true );
	}

	/**
	 * Whether the current user may edit other people's documents, or manage
	 * the site: the people wp-admin's lists hide nothing from, because the
	 * editor would open any of it for them anyway.
	 *
	 * @return bool
	 */
	protected static function edits_others_documents() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$type = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		return $type && current_user_can( $type->cap->edit_others_posts );
	}

	/**
	 * Whether a query is the Documents list's: the main query edit.php runs
	 * for documents.
	 *
	 * @param mixed $query Query.
	 * @return bool
	 */
	protected static function is_documents_list( $query ) {
		if ( ! is_admin() || ! ( $query instanceof WP_Query ) || ! $query->is_main_query() ) {
			return false;
		}
		$pt = $query->get( 'post_type' );
		return FileDeck_Post_Type::POST_TYPE === $pt || array( FileDeck_Post_Type::POST_TYPE ) === $pt;
	}

	/**
	 * Keep the Documents list to the user's own documents and the ones they
	 * may open, for anyone who may not edit other people's documents.
	 *
	 * WordPress lists every document there to anyone who may write one, a
	 * Contributor included: the title of every client-area, per-person,
	 * role-only and password-locked document, and the names of the categories
	 * they are filed in, which every other surface keeps from the people
	 * outside the rule. A client area's name and its documents' titles are
	 * often the confidential part.
	 *
	 * Per person, not fail-closed (wp-admin is no page cache's to serve, as
	 * map_read_post() says): the rows are the library's own for this user
	 * (visitor_query_exclusions(), so a member keeps their client area and
	 * every signed-in writer keeps members-only documents), plus everything
	 * they wrote, whatever its rules, which the library's SQL cannot say. The
	 * list's search box, its view counts (filter_documents_list_counts()) and
	 * its category controls (documents_list_hidden_category_ids(),
	 * filter_quick_edit_taxonomy()) follow the same line. Someone who may
	 * edit others' documents keeps the whole list.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_documents_list( $query ) {
		if ( ! self::is_documents_list( $query ) || self::edits_others_documents() ) {
			return;
		}
		$query->set( self::DOCS_LIST_VAR, true );
	}

	/**
	 * posts_where: apply documents_list_where() to a query that asked for it.
	 *
	 * @param string   $where Existing WHERE.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public static function filter_documents_list_where( $where, $query ) {
		if ( ! ( $query instanceof WP_Query ) || ! $query->get( self::DOCS_LIST_VAR ) ) {
			return $where;
		}
		return $where . self::documents_list_where();
	}

	/**
	 * SQL: the document is the current user's, or the library would list it
	 * for them — visitor_query_exclusions() in SQL, with the restricted
	 * categories they fail (and their descendants) as a NOT EXISTS, because
	 * "mine, or else these rules" cannot be ORed in WP_Query's own clauses.
	 *
	 * @return string SQL beginning with " AND ", on the unaliased posts table.
	 */
	protected static function documents_list_where() {
		global $wpdb;

		$posts = $wpdb->posts;
		$ex    = self::visitor_query_exclusions();
		$sql   = FileDeck_Query::where_sql( isset( $ex['where'] ) ? $ex['where'] : array() );
		$terms = self::failing_term_ids();
		if ( $terms ) {
			$prepared = $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} fdk_dl_tr INNER JOIN {$wpdb->term_taxonomy} fdk_dl_tt ON fdk_dl_tt.term_taxonomy_id = fdk_dl_tr.term_taxonomy_id WHERE fdk_dl_tr.object_id = {$posts}.ID AND fdk_dl_tt.taxonomy = %s AND fdk_dl_tt.term_id IN ( " . implode( ', ', array_fill( 0, count( $terms ), '%d' ) ) . ' ) )', array_merge( array( FileDeck_Post_Type::TAX_CAT ), array_map( 'intval', $terms ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb and a placeholder list built from $terms itself; every value is a placeholder.
			// A rule that cannot be written lists nothing but their own.
			$sql .= $prepared ? (string) $prepared : ' AND 1=0';
		}
		$user = (int) get_current_user_id();
		$own  = $user ? "{$posts}.post_author = {$user}" : '1=0';
		return " AND ( {$own} OR ( 1=1{$sql} ) )";
	}

	/**
	 * The Documents list's view counts (All, Published, Drafts...), counted by
	 * the list's own rule.
	 *
	 * They come from wp_count_posts(), not from the list, so they still
	 * counted every document: a number nobody could reconcile with the rows,
	 * and a count of what was hidden. 'readable' is what edit.php asks for;
	 * FileDeck's own callers ask for the plain count and are left alone.
	 * Mirrors core's query, private posts included.
	 *
	 * @param object $counts Counts by status.
	 * @param string $type   Post type.
	 * @param string $perm   '' or 'readable'.
	 * @return object
	 */
	public static function filter_documents_list_counts( $counts, $type, $perm ) {
		if ( FileDeck_Post_Type::POST_TYPE !== $type || 'readable' !== $perm || ! is_admin() || ! is_user_logged_in() || self::edits_others_documents() ) {
			return $counts;
		}
		global $wpdb;
		$type_object = get_post_type_object( $type );
		$sql         = $wpdb->prepare( "SELECT post_status, COUNT( * ) AS num_posts FROM {$wpdb->posts} WHERE post_type = %s", $type );
		if ( ! $type_object || ! current_user_can( $type_object->cap->read_private_posts ) ) {
			$sql .= $wpdb->prepare( " AND ( post_status <> 'private' OR post_author = %d )", get_current_user_id() );
		}
		$rows = (array) $wpdb->get_results( $sql . self::documents_list_where() . ' GROUP BY post_status', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- every part prepared above; documents_list_where() is built from placeholders.
		$out  = array_fill_keys( get_post_stati(), 0 );
		foreach ( $rows as $row ) {
			$out[ $row['post_status'] ] = (int) $row['num_posts'];
		}
		return (object) $out;
	}

	/**
	 * Category ids the Documents list's controls must not name to the current
	 * user: none for someone who may edit others' documents, otherwise the
	 * ones the library would not name to them (failing_term_ids()). For the
	 * list's category filter and FileDeck's bulk "Assign category" field.
	 *
	 * @return int[]
	 */
	public static function documents_list_hidden_category_ids() {
		return self::edits_others_documents() ? array() : self::failing_term_ids();
	}

	/**
	 * Whether the current user may file a document into a category.
	 *
	 * The server half of documents_list_hidden_category_ids(). Leaving a
	 * category out of a dropdown hides its name; it does not stop its id being
	 * sent. An Author who posted a client area's id to the uploader, the bulk
	 * "Assign category" action or a CSV published their own file in that
	 * client's portal, and the client was emailed about it.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function may_file_into( $term_id ) {
		if ( ! self::judges_filing() ) {
			return true;
		}
		return ! in_array( (int) $term_id, self::documents_list_hidden_category_ids(), true );
	}

	/**
	 * Whether this request's category assignments are a person's to answer
	 * for: someone is signed in, and it is not WP-CLI or cron. Code running as
	 * nobody (a cloud sync rule, an import resumed by cron) files where its
	 * owner told it to, and to nobody every restricted category "fails".
	 *
	 * @return bool
	 */
	protected static function judges_filing() {
		if ( self::$filing_trusted || ! get_current_user_id() || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return false;
		}
		// Someone who cannot write documents cannot choose a category through
		// any editor, bulk action or API: all of them ask for edit_post. When
		// a document is filed while such a person is signed in (a form plugin
		// turning a client's enquiry into a document in a staff-only category,
		// over admin-ajax or REST), the form's owner chose the category.
		$type = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		if ( ! $type || ! current_user_can( $type->cap->edit_posts ) ) {
			return false;
		}
		/**
		 * Filter whether the current user's category assignments are checked
		 * against the categories hidden from them.
		 *
		 * Return false around code that files documents on a writer's behalf
		 * into categories the writer did not choose (a third-party duplicate
		 * or translation copy), so a restricted category is not taken off the
		 * copy. FileDeck's own Duplicate does this already.
		 *
		 * @param bool $judged Default true.
		 */
		return (bool) apply_filters( 'filedeck_judge_filing', true );
	}

	/**
	 * How many REST route callbacks are running. See editing_request().
	 *
	 * @var int
	 */
	protected static $rest_depth = 0;

	/**
	 * rest_request_before_callbacks: a REST route is about to run.
	 *
	 * @param mixed $response Passed through.
	 * @return mixed
	 */
	public static function enter_rest_callback( $response ) {
		++self::$rest_depth;
		return $response;
	}

	/**
	 * rest_request_after_callbacks: it has finished.
	 *
	 * @param mixed $response Passed through.
	 * @return mixed
	 */
	public static function leave_rest_callback( $response ) {
		self::$rest_depth = max( 0, self::$rest_depth - 1 );
		return $response;
	}

	/**
	 * Whether this is a request in which a person edits the site: wp-admin
	 * (its screens, admin-ajax, admin-post), a REST route, or XML-RPC.
	 *
	 * guard_filed_terms() takes a category back OFF a document, and a document
	 * without its restricted category is a public one. That is right when the
	 * signed-in user chose the category themselves, and wrong for code that
	 * files on a visitor's behalf while they happen to be signed in (a form
	 * that turns an enquiry into a document in the right client's area). Every
	 * route a writer can pick a category through is one of these three.
	 *
	 * @return bool
	 */
	protected static function editing_request() {
		return is_admin() || self::$rest_depth > 0 || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}

	/**
	 * How many trusted_filing() calls are open.
	 *
	 * @var int
	 */
	protected static $filing_trusted = 0;

	/**
	 * Run code whose category assignments are not the user's choice, so
	 * guard_filed_terms() leaves them alone.
	 *
	 * For a copy of categories from one document to another the user was
	 * already allowed to make: duplicating a document an administrator filed
	 * into a client area must leave the duplicate in that area. Taken off it,
	 * the copy and its file would be public.
	 *
	 * @param callable $work What to run.
	 * @return mixed Whatever $work returns.
	 */
	public static function trusted_filing( $work ) {
		++self::$filing_trusted;
		try {
			return call_user_func( $work );
		} finally {
			--self::$filing_trusted;
		}
	}

	/**
	 * Category term_taxonomy ids each document has held during this request,
	 * keyed by document id. See guard_filed_terms().
	 *
	 * @var array<string,array<int,bool>>
	 */
	protected static $terms_held = array();

	/**
	 * User meta: how many category assignments guard_filed_terms() refused
	 * for this user since they were last told.
	 */
	const REFUSED_FILING = 'filedeck_refused_filing';

	/**
	 * set_object_terms: take back a hidden category a writer just filed their
	 * document into.
	 *
	 * The one place every route meets: the uploader, bulk actions, the CSV
	 * import, the editors (the block editor over REST, the classic editor's
	 * tax_input) and XML-RPC all end in wp_set_object_terms(), and WordPress
	 * asks only for the taxonomy's assign_terms capability on the way, never
	 * about the particular category. The routes FileDeck owns also refuse up
	 * front (may_file_into()), with an answer the user can read.
	 *
	 * Only NEWLY added categories are judged. One the document already had
	 * stays: an administrator files an Author's document into a client area,
	 * and the Author's next save must not take it out again, which would also
	 * take the file out of the vault. "Already had" is remembered across the
	 * request, because a replace-then-append (the CSV import keeping hidden
	 * categories) shows the second call a document without them.
	 *
	 * Only a signed-in user is judged, and only where a person edits
	 * (editing_request()). Cron, WP-CLI and other code running as nobody
	 * (cloud sync rules, importers resumed by cron) file where their owner
	 * told them to, and to them every restricted category "fails".
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms as given.
	 * @param int[]  $tt_ids     Term taxonomy IDs now set.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether terms were appended.
	 * @param int[]  $old_tt_ids Term taxonomy IDs before.
	 */
	public static function guard_filed_terms( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = array() ) {
		unset( $terms, $append );
		$object_id = (int) $object_id;
		if ( FileDeck_Post_Type::TAX_CAT !== $taxonomy || FileDeck_Post_Type::POST_TYPE !== get_post_type( $object_id ) ) {
			return;
		}
		// Per site: on a network, document 12 here is not document 12 there.
		$key = get_current_blog_id() . ':' . $object_id;
		$old = array_map( 'intval', (array) $old_tt_ids );
		if ( ! isset( self::$terms_held[ $key ] ) ) {
			self::$terms_held[ $key ] = array();
		}
		foreach ( $old as $tt ) {
			self::$terms_held[ $key ][ $tt ] = true;
		}
		$added = array();
		foreach ( array_map( 'intval', (array) $tt_ids ) as $tt ) {
			if ( ! isset( self::$terms_held[ $key ][ $tt ] ) ) {
				$added[] = $tt;
			}
		}
		if ( ! $added || ! self::judges_filing() || ! self::editing_request() ) {
			return;
		}
		$hidden = self::documents_list_hidden_category_ids();
		if ( ! $hidden ) {
			return;
		}
		$refused = array();
		foreach ( $added as $tt ) {
			$term = get_term_by( 'term_taxonomy_id', $tt, $taxonomy );
			if ( $term && ! is_wp_error( $term ) && in_array( (int) $term->term_id, $hidden, true ) ) {
				$refused[] = (int) $term->term_id;
			}
		}
		if ( ! $refused ) {
			return;
		}
		wp_remove_object_terms( $object_id, $refused, $taxonomy );
		// Fail closed. The category is what would have kept this document
		// private, and in the editors the document is already published by the
		// time its categories are set. If nothing else restricts it, it goes
		// back to Pending rather than out to everyone: someone who meant it for
		// that category did not mean it for the public. Written straight to the
		// row: this runs inside the save that published it, and wp_update_post()
		// from here would start that save again. The hooks that follow read
		// the post afresh, so nobody is emailed about it.
		if ( 'publish' === get_post_status( $object_id ) && ! self::is_restricted( $object_id ) ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'pending' ), array( 'ID' => $object_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above; the cache is cleaned on the next line.
			clean_post_cache( $object_id );
		}
		$uid = get_current_user_id();
		update_user_meta( $uid, self::REFUSED_FILING, (int) get_user_meta( $uid, self::REFUSED_FILING, true ) + count( $refused ) );
		/**
		 * Fires when a category assignment is refused because the category is
		 * hidden from the user who made it.
		 *
		 * @param int   $object_id Document ID.
		 * @param int[] $refused   Category term IDs taken back off the document.
		 * @param int   $user_id   Who tried.
		 */
		do_action( 'filedeck_filing_refused', $object_id, $refused, $uid );
	}

	/**
	 * Tell a writer, once, that a category they chose was not applied. Without
	 * it a document they meant for a restricted category would sit in the
	 * library as an ordinary one and nothing would say so.
	 */
	public static function refused_filing_notice() {
		$uid = get_current_user_id();
		$n   = $uid ? (int) get_user_meta( $uid, self::REFUSED_FILING, true ) : 0;
		if ( $n < 1 ) {
			return;
		}
		delete_user_meta( $uid, self::REFUSED_FILING );
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'A category you chose was not applied, because you are not allowed to file documents into it. If the document was published and nothing else restricts it, it has been set back to Pending review. Ask an administrator to file it for you.', 'filedeck' )
		);
	}

	/**
	 * Leave the category checklist out of the Documents list's Quick Edit and
	 * Bulk Edit while any category is hidden from the user.
	 *
	 * The checklist prints every category by name. Leaving the hidden ones out
	 * of it would be worse: Quick Edit saves the boxes it shows as the
	 * document's whole category list, so saving one of the user's own
	 * client-area documents would quietly drop its client area, and with it
	 * the restriction. Without the checklist WordPress leaves categories
	 * alone; the user sets them in the editor or with "Assign category".
	 *
	 * @param bool   $show      Whether Quick Edit shows the taxonomy.
	 * @param string $taxonomy  Taxonomy.
	 * @param string $post_type Post type of the list.
	 * @return bool
	 */
	public static function filter_quick_edit_taxonomy( $show, $taxonomy, $post_type ) {
		if ( ! $show || FileDeck_Post_Type::TAX_CAT !== $taxonomy || FileDeck_Post_Type::POST_TYPE !== $post_type ) {
			return $show;
		}
		return ! self::documents_list_hidden_category_ids();
	}

	/**
	 * Whether a WP_Query post_type value asks for documents: on their own,
	 * among other types, or as 'any'.
	 *
	 * @param mixed $post_type Query post_type.
	 * @return bool
	 */
	protected static function names_documents( $post_type ) {
		$types = (array) $post_type;
		return in_array( FileDeck_Post_Type::POST_TYPE, $types, true ) || in_array( 'any', $types, true );
	}

	/**
	 * Hide restricted documents from the Query Loop block.
	 *
	 * The block builds its own WP_Query from its attributes, so it is never
	 * the main query and filter_core_query() never sees it. Documents are a
	 * viewable post type, so core lets a Query Loop ask for them by name, and
	 * post-title, post-excerpt, post-content and post-featured-image inside it
	 * then print every published restricted and client-area document to
	 * everyone who reads the page. An Author could publish that (block
	 * attributes survive kses) and a Contributor could preview it, reading
	 * content wp-admin does not show them (map_read_post() and
	 * filter_admin_search() keep it out of the Documents list and its
	 * searches); an admin who adds an innocent "Latest documents" loop to a
	 * public page publishes the same list by accident.
	 *
	 * Fail-closed, like every core surface: the page it renders on may be
	 * cached and served to someone else. The library is where a visitor sees
	 * what they, personally, may open.
	 *
	 * @param array $query WP_Query args built from the block.
	 * @return array
	 */
	public static function filter_query_loop_vars( $query ) {
		if ( ! is_array( $query ) || current_user_can( 'manage_options' ) ) {
			return $query;
		}
		// No post_type is core's default of 'post', which holds no documents.
		if ( empty( $query['post_type'] ) || ! self::names_documents( $query['post_type'] ) ) {
			return $query;
		}
		return self::merge_exclusions( $query );
	}

	/**
	 * Keep restricted documents out of a document page's previous/next links.
	 *
	 * The plugin leaves the single-document template to the theme, and themes
	 * print the neighbouring post's title and link under it (the
	 * post-navigation-link block in block themes, the_post_navigation() in
	 * classic ones; wp_head's rel=prev/next too). get_adjacent_post() builds
	 * that neighbour with its own SQL — no WP_Query, so none of the filters
	 * above see it — and a public document's page named the client-area or
	 * per-person document published beside it to anyone who opened it.
	 *
	 * Fail-closed, like every core surface: the page may be cached and served
	 * to someone else.
	 *
	 * @param string       $where          WHERE clause (alias p).
	 * @param bool         $in_same_term   Unused.
	 * @param array|string $excluded_terms Unused.
	 * @param string       $taxonomy       Unused.
	 * @param WP_Post|null $post           The post the links are for.
	 * @return string
	 */
	public static function filter_adjacent_where( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = '', $post = null ) {
		unset( $in_same_term, $excluded_terms, $taxonomy );
		$post = get_post( $post );
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || current_user_can( 'manage_options' ) ) {
			return $where;
		}
		return $where . self::unrestricted_document_where( 'p' );
	}

	/**
	 * " AND …" SQL that keeps only unrestricted documents, for a query core
	 * writes by hand: the fail-closed rules of query_exclusions() on the posts
	 * row aliased $alias, plus a post password (is_restricted() counts one).
	 * Restricted categories include their descendants, which raw SQL does not
	 * expand the way WP_Tax_Query does.
	 *
	 * @param string $alias Table alias of the posts row.
	 * @return string
	 */
	protected static function unrestricted_document_where( $alias ) {
		global $wpdb;

		$alias = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		$sql   = " AND {$alias}.post_password = ''";
		$sql  .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} fdk_nb_vis WHERE fdk_nb_vis.post_id = {$alias}.ID AND fdk_nb_vis.meta_key = %s )";
		$args  = array( '_filedeck_visibility' );
		if ( ! FileDeck_Sample_Content::visible_to_current_user() ) {
			$sql   .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} fdk_nb_smp WHERE fdk_nb_smp.post_id = {$alias}.ID AND fdk_nb_smp.meta_key = %s )";
			$args[] = FileDeck_Sample_Content::MARKER;
		}
		$terms = self::with_descendants( self::restricted_category_ids() );
		if ( $terms ) {
			$sql   .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} fdk_nb_tr INNER JOIN {$wpdb->term_taxonomy} fdk_nb_tt ON fdk_nb_tt.term_taxonomy_id = fdk_nb_tr.term_taxonomy_id WHERE fdk_nb_tr.object_id = {$alias}.ID AND fdk_nb_tt.taxonomy = %s AND fdk_nb_tt.term_id IN ( " . implode( ', ', array_fill( 0, count( $terms ), '%d' ) ) . ' ) )';
			$args[] = FileDeck_Post_Type::TAX_CAT;
			$args   = array_merge( $args, array_map( 'intval', $terms ) );
		}

		$prepared = $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb, a sanitised alias and a placeholder list built from $args itself; every value is a placeholder.
		// A rule that cannot be written links nothing instead of everything.
		return $prepared ? (string) $prepared : ' AND 1=0';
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
	 * Keep protected attachments out of /wp/v2/media — the list form of
	 * attachment_is_protected(), fail-closed.
	 *
	 * Attachments are a different post type, so rest_{cpt}_query never applies to
	 * them. Core exposes published attachments unauthenticated, including
	 * `source_url` — which for a protected document is its real vault path. The
	 * file itself 403s (the vault deny rule holds), but the listing still leaked
	 * the filename, the vault path and the attachment title.
	 *
	 * The vault was only half of it. An attachment that belongs to a restricted
	 * document without being in the vault — its cover image, an image in its
	 * description, a file whose vault move failed — listed too, and its `link`
	 * is built on the document's permalink while `post` is the document's id:
	 * the slug and id of a client-area document, to anyone. Those are dropped
	 * in SQL (restricted_parent_where()), because a list cannot ask can_view()
	 * row by row without breaking its page totals.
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
		return self::exclude_protected_attachments( $args );
	}

	/**
	 * Keep protected attachments out of the Media Library's grid and media
	 * modal (admin-ajax query-attachments), for anyone who may not edit other
	 * people's documents.
	 *
	 * WordPress lists every attachment there to anyone who may upload — an
	 * Author, or a Contributor a plugin lets upload — with its title, caption
	 * and URL. So they browsed and searched the files of client-area,
	 * per-person, role-only and password-locked documents, the vault's random
	 * path included: on a server without the vault's deny rule that path
	 * fetches the file itself, and the title and caption leaked everywhere.
	 *
	 * Fail-closed, the list rule of filter_rest_attachment_query(), for the
	 * reason filter_admin_search() gives: a list cannot ask can_view() row by
	 * row. Someone who may open one of those documents still finds its files
	 * from the document (get-attachment answers per person: see
	 * filter_protected_attachment_for_js()); an Author's own restricted
	 * documents' files drop out of their library like their searches.
	 * Someone who may edit others' documents keeps everything, as in the
	 * Documents list.
	 *
	 * @param array $query WP_Query args the handler built.
	 * @return array
	 */
	public static function filter_media_library_args( $query ) {
		if ( ! is_array( $query ) || self::edits_others_documents() ) {
			return $query;
		}
		return self::exclude_protected_attachments( $query );
	}

	/**
	 * The same for upload.php's list view, whose rows come from the main query
	 * wp_edit_attachments_query() runs (media-upload.php's legacy Media
	 * Library tab runs the same one).
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_media_library_list( $query ) {
		if ( ! is_admin() || ! ( $query instanceof WP_Query ) || ! $query->is_main_query() ) {
			return;
		}
		if ( ! in_array( 'attachment', (array) $query->get( 'post_type' ), true ) || self::edits_others_documents() ) {
			return;
		}
		foreach ( self::exclude_protected_attachments( array( 'meta_query' => $query->get( 'meta_query' ) ) ) as $key => $value ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to exclude vaulted attachments from the media list.
			$query->set( $key, $value );
		}
	}

	/**
	 * Refuse a protected attachment to get-attachment, the Media Library's
	 * fetch of one file by id, for anyone who may not edit other people's
	 * documents. Without it the lists above held nothing an Author could not
	 * get by counting ids.
	 *
	 * Per person, attachment_is_protected()'s single-read answer, so the
	 * editor keeps working: someone who may edit a document still loads its
	 * cover image and the images in its description. A vaulted file is
	 * refused to everyone it reaches here; its document serves it through the
	 * checked routes.
	 *
	 * wp-admin and admin-ajax only. Everything that prepares attachments there
	 * checks for a refusal (core returns nothing for a non-attachment too);
	 * a theme's front-end gallery that prepares them for visitors is not
	 * written to expect one, and the front end's own gates already answer for
	 * the attachment page and wp/v2/media.
	 *
	 * @param array|false $response   Attachment data prepared for JavaScript.
	 * @param WP_Post     $attachment Attachment.
	 * @return array|false
	 */
	public static function filter_protected_attachment_for_js( $response, $attachment ) {
		if ( ! $response || ! ( $attachment instanceof WP_Post ) || ! ( is_admin() || wp_doing_ajax() ) || self::edits_others_documents() ) {
			return $response;
		}
		return self::attachment_is_protected( $attachment->ID ) ? false : $response;
	}

	/**
	 * Re-entry guard for filter_media_shortcode()'s second render.
	 *
	 * @var bool
	 */
	protected static $rendering_media = false;

	/**
	 * [gallery]: leave out protected attachments. See filter_media_shortcode().
	 *
	 * @param string $output Gallery HTML from an earlier callback, or ''.
	 * @param array  $attr   Shortcode attributes ('ids' already copied to 'include').
	 * @return string
	 */
	public static function filter_gallery_shortcode( $output, $attr ) {
		return self::filter_media_shortcode( $output, $attr, 'gallery' );
	}

	/**
	 * [playlist]: leave out protected attachments. See filter_media_shortcode().
	 *
	 * @param string $output Playlist HTML from an earlier callback, or ''.
	 * @param array  $attr   Shortcode attributes ('ids' already copied to 'include').
	 * @return string
	 */
	public static function filter_playlist_shortcode( $output, $attr ) {
		return self::filter_media_shortcode( $output, $attr, 'playlist' );
	}

	/**
	 * Keep protected attachments out of [gallery] and [playlist].
	 *
	 * Both print whatever attachments they are named (ids / include), or find
	 * under a post (id, or the current post), as links to their files, for
	 * anyone who can make a page render them: a visitor reading a post, and
	 * any logged-in user through admin-ajax parse-media-shortcode.
	 *
	 * Fail-closed, the Media Library's list rule: a rendered page may be cached
	 * and replayed to someone else, and a list cannot ask can_view() row by
	 * row. When any named or found attachment is protected, the shortcode is
	 * rendered again by core with only the rest named, and that output stands
	 * for the original. An Author's own restricted documents' images drop out
	 * of their galleries, as out of their Media Library. Someone who may edit
	 * other people's documents keeps everything.
	 *
	 * @param string $output Output from an earlier callback, or ''.
	 * @param array  $attr   Shortcode attributes.
	 * @param string $tag    'gallery' or 'playlist'.
	 * @return string
	 */
	protected static function filter_media_shortcode( $output, $attr, $tag ) {
		if ( '' !== (string) $output || self::$rendering_media || self::edits_others_documents() ) {
			return $output;
		}
		$attr = is_array( $attr ) ? $attr : array();
		if ( ! empty( $attr['include'] ) ) {
			$ids = wp_parse_id_list( $attr['include'] );
		} else {
			$post   = get_post();
			$parent = isset( $attr['id'] ) ? (int) $attr['id'] : ( $post ? (int) $post->ID : 0 );
			// Any parent, 0 included: [gallery id="0"] lists every unattached
			// image, and a vaulted file need not be filed under its document
			// (the uploaders attach nothing). Same mime type core will list.
			if ( 'gallery' === $tag ) {
				$mime = 'image';
			} else {
				$mime = isset( $attr['type'] ) && 'audio' !== $attr['type'] ? 'video' : 'audio';
			}
			$ids = get_children(
				array(
					'post_parent'    => max( 0, $parent ),
					'post_type'      => 'attachment',
					'post_mime_type' => $mime,
					'post_status'    => 'inherit',
					'numberposts'    => -1,
					'fields'         => 'ids',
				)
			);
			$ids = array_diff( array_map( 'intval', (array) $ids ), wp_parse_id_list( isset( $attr['exclude'] ) ? $attr['exclude'] : '' ) );
		}
		$keep = array();
		foreach ( $ids as $id ) {
			if ( ! self::attachment_is_protected( (int) $id, true ) ) {
				$keep[] = (int) $id;
			}
		}
		if ( count( $keep ) === count( $ids ) ) {
			return $output;
		}
		if ( ! $keep ) {
			return ' '; // Not empty, so core stops here and prints nothing.
		}
		unset( $attr['ids'], $attr['exclude'] );
		$attr['include']       = implode( ',', $keep );
		self::$rendering_media = true;
		try {
			$html = 'gallery' === $tag ? gallery_shortcode( $attr ) : wp_playlist_shortcode( $attr );
		} finally {
			self::$rendering_media = false;
		}
		return '' !== (string) $html ? $html : ' ';
	}

	/**
	 * Refuse admin-ajax parse-media-shortcode to anyone who may not write
	 * posts, and to anyone for a post they may not read.
	 *
	 * Core renders the editor's media previews there ([gallery], [playlist],
	 * [audio], [video], [embed]) for any logged-in user, with no nonce, and
	 * makes the post_ID it is sent the current post, so [audio] and [video]
	 * with no src play that post's own attached media. A Subscriber has no
	 * editor to preview; a post they may not read is not one they edit.
	 */
	public static function guard_parse_media_shortcode() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core's handler takes no nonce; this only refuses.
		$post_id = isset( $_POST['post_ID'] ) ? intval( $_POST['post_ID'] ) : 0;
		if ( $post_id > 0 && ! current_user_can( 'read_post', $post_id ) ) {
			wp_send_json_error();
		}
	}

	/**
	 * Refuse send-attachment-to-editor and get-post-thumbnail-html a protected
	 * attachment, for anyone who may not edit other people's documents.
	 *
	 * Both hand back an image's URL for whatever id they are sent: the first
	 * to every block and classic editor user (its nonce is on every editor
	 * screen), the second for any post the user may edit. Per person, like
	 * get-attachment, so an Author still inserts the images of a document
	 * they may edit. Runs before core's handler, which checks the nonce.
	 */
	public static function guard_attachment_by_id() {
		if ( self::edits_others_documents() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- core's handler checks the nonce after this; this only refuses.
		$id = 0;
		if ( isset( $_POST['attachment'] ) && is_array( $_POST['attachment'] ) && isset( $_POST['attachment']['id'] ) ) {
			$id = intval( $_POST['attachment']['id'] );
		} elseif ( isset( $_POST['thumbnail_id'] ) ) {
			$id = intval( $_POST['thumbnail_id'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $id > 0 && self::attachment_is_protected( $id ) ) {
			wp_send_json_error();
		}
	}

	/**
	 * Refuse a protected attachment as a featured image, saved by a logged-in
	 * user who may not edit other people's documents.
	 *
	 * A featured image is printed with its post, so saving one publishes its
	 * URL, and every editor saves it through post meta: the classic editor
	 * and set-post-thumbnail over admin-ajax, the block editor's
	 * featured_media over REST. Per person, so a document's own author keeps
	 * its cover and a generated PDF thumbnail; cron and WP-CLI (no user) are
	 * not asked.
	 *
	 * @param mixed  $check      Short-circuit value from an earlier callback.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 * @return mixed
	 */
	public static function guard_featured_image( $check, $object_id, $meta_key, $meta_value ) {
		unset( $object_id );
		if ( null !== $check || '_thumbnail_id' !== $meta_key || ! is_user_logged_in() || self::edits_others_documents() ) {
			return $check;
		}
		$id = is_scalar( $meta_value ) ? (int) $meta_value : 0;
		return ( $id > 0 && self::attachment_is_protected( $id ) ) ? false : $check;
	}

	/**
	 * Add the fail-closed attachment exclusions to WP_Query args: no vaulted
	 * file, and nothing parented to a restricted document.
	 *
	 * @param array $args WP_Query args.
	 * @return array
	 */
	protected static function exclude_protected_attachments( $args ) {
		// and_merge(), not array_merge(): a caller whose meta_query carries its
		// own top-level 'relation' => 'OR' would otherwise absorb our exclusion
		// as just another OR branch, and vaulted attachments would list again.
		$args['meta_query'] = self::and_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- required to exclude vaulted attachments from the media list.
			isset( $args['meta_query'] ) ? $args['meta_query'] : array(),
			array(
				array(
					'key'     => '_wp_attached_file',
					'value'   => self::vault_dir_name() . '/',
					'compare' => 'NOT LIKE',
				),
			)
		);
		// Not post_parent__not_in. WP_Query applies only ONE of post_parent,
		// post_parent__in and post_parent__not_in, and ?parent=<id> is a public
		// wp/v2/media parameter that sets post_parent__in, and the media modal's
		// "Uploaded to this post" asks post_parent — so the exclusion would
		// have been dropped by exactly the request that asks for a restricted
		// document's attachments. A WHERE clause of our own is
		// ANDed with whatever the caller filters on.
		$args[ self::MEDIA_LIST_VAR ] = true;
		// It reaches SQL through posts_where, so a query that suppressed
		// filters would silently list everything again. Pin it.
		$args['suppress_filters'] = false;
		return $args;
	}

	/**
	 * posts_where: apply restricted_parent_where() to a query that asked for it.
	 *
	 * @param string   $where Existing WHERE.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public static function filter_media_list_where( $where, $query ) {
		if ( ! ( $query instanceof WP_Query ) || ! $query->get( self::MEDIA_LIST_VAR ) ) {
			return $where;
		}
		return $where . self::restricted_parent_where();
	}

	/**
	 * SQL: the row is not parented to a restricted document — the list twin of
	 * attachment_is_protected( $id, true )'s parent test.
	 *
	 * Mirrors is_restricted() on the parent: a post password, a non-empty
	 * visibility, or filing in a restricted category or any descendant of one
	 * (restricted_category_ids() is, if anything, the broader of the two
	 * readings of "has a rule", which is the right way for this to err).
	 *
	 * A correlated NOT EXISTS on the parent's primary key rather than a list of
	 * restricted document ids: it costs one indexed lookup per attachment that
	 * has a parent at all, however large the library, where an id list grows
	 * with every restricted document and is rebuilt on every request.
	 *
	 * @return string SQL beginning with " AND ".
	 */
	protected static function restricted_parent_where() {
		global $wpdb;

		$posts = $wpdb->posts;
		$meta  = $wpdb->postmeta;
		$rels  = $wpdb->term_relationships;
		$taxes = $wpdb->term_taxonomy;
		$terms = self::with_descendants( self::restricted_category_ids() );

		$sql  = " AND ( {$posts}.post_parent = 0 OR NOT EXISTS ( SELECT 1 FROM {$posts} fdk_parent WHERE fdk_parent.ID = {$posts}.post_parent AND fdk_parent.post_type = %s AND ( fdk_parent.post_password <> ''";
		$sql .= " OR EXISTS ( SELECT 1 FROM {$meta} fdk_vis WHERE fdk_vis.post_id = fdk_parent.ID AND fdk_vis.meta_key = %s AND fdk_vis.meta_value <> '' )";
		$args = array( FileDeck_Post_Type::POST_TYPE, '_filedeck_visibility' );
		if ( $terms ) {
			$sql   .= " OR EXISTS ( SELECT 1 FROM {$rels} fdk_tr INNER JOIN {$taxes} fdk_tt ON fdk_tt.term_taxonomy_id = fdk_tr.term_taxonomy_id WHERE fdk_tr.object_id = fdk_parent.ID AND fdk_tt.taxonomy = %s AND fdk_tt.term_id IN ( " . implode( ', ', array_fill( 0, count( $terms ), '%d' ) ) . ' ) )';
			$args[] = FileDeck_Post_Type::TAX_CAT;
			$args   = array_merge( $args, array_map( 'intval', $terms ) );
		}
		$sql .= ' ) ) )';

		$prepared = $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb and a placeholder list built from $args itself; every value is a placeholder.
		// An empty clause would list everything again; an access rule that
		// cannot be written lists nothing instead.
		return $prepared ? (string) $prepared : ' AND 1=0';
	}

	/**
	 * Leave restricted documents and restricted categories out of the sitemaps
	 * Yoast SEO and Rank Math build (wpseo_sitemap_entry,
	 * rank_math/sitemap/entry).
	 *
	 * Their only FileDeck hook used to be the whole-post-type switch for
	 * hidden document pages (FileDeck_Single::seo_sitemap_exclude()), so with
	 * either plugin active the sitemap listed the address of every published
	 * restricted document, and of every client area's category. A slug is the
	 * title, near enough.
	 *
	 * @param array|false   $url    The entry, or false once something dropped it.
	 * @param string        $type   'post', 'term' or 'user'.
	 * @param object|null   $object The post, term or user.
	 * @return array|false
	 */
	public static function filter_seo_sitemap_entry( $url, $type = '', $object = null ) {
		if ( ! $url ) {
			return $url;
		}
		// Both plugins hand over the row their own query returned, which is
		// not always a WP_Post or WP_Term, so go by the id it carries.
		if ( 'post' === $type && is_object( $object ) && ! empty( $object->ID ) ) {
			$post = get_post( (int) $object->ID );
			// What an anonymous visitor could not list: any access rule on the
			// document or a category above it, or a WordPress post password.
			// A sitemap is read by nobody in particular, so it fails closed.
			if ( $post && FileDeck_Post_Type::POST_TYPE === $post->post_type
				&& ( '' !== (string) $post->post_password || self::is_restricted( $post->ID ) ) ) {
				return false;
			}
		}
		if ( 'term' === $type && is_object( $object ) && ! empty( $object->term_id )
			&& isset( $object->taxonomy ) && FileDeck_Post_Type::TAX_CAT === $object->taxonomy ) {
			// The address of a client area is its name.
			if ( in_array( (int) $object->term_id, self::anonymous_excluded_term_ids(), true ) ) {
				return false;
			}
		}
		return $url;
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
	 * How many core term blocks are rendering right now.
	 *
	 * Their names are the one thing a restricted category must not give away
	 * (see the note in init()), and these blocks fetch them with a plain
	 * get_terms(): no query this class filters. An Author can publish
	 * <!-- wp:categories {"taxonomy":"filedeck_category"} /--> (block
	 * attributes survive kses) and a Contributor can preview one; an admin who
	 * adds an innocent "Document categories" list to a sidebar publishes every
	 * client area's name to everyone. The same reasoning as
	 * filter_query_loop_vars(), for terms.
	 *
	 * Scoped to these blocks rather than to every get_terms(): FileDeck's own
	 * lists (library filters, client portals, submission dropdowns) already
	 * show each visitor only what they may see, per visitor, which a
	 * fail-closed filter on every term query would take from members.
	 *
	 * @var int
	 */
	protected static $term_block_depth = 0;

	/**
	 * Blocks whose render callback fetches a list of terms. core/term-template
	 * is the part of a Terms Query that does.
	 *
	 * @var string[]
	 */
	const TERM_BLOCKS = array( 'core/categories', 'core/tag-cloud', 'core/term-template' );

	/**
	 * Names already wrapped, so a second call cannot nest a wrapper.
	 *
	 * @var array<string,bool>
	 */
	protected static $wrapped_term_blocks = array();

	/**
	 * Count a term block in for exactly as long as its render callback runs.
	 *
	 * The count hangs on the render callback because that is the one thing
	 * every path to a dynamic block's output calls: the inner-block loop, a
	 * container rendering its children directly (a Widget Group, a Navigation
	 * block — which fire no pre_render_block, so a count kept on the block
	 * filters missed them), render_block() and the block-renderer REST route.
	 * try/finally, so an exception cannot leave it open.
	 */
	public static function wrap_term_blocks() {
		if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
			return;
		}
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( self::TERM_BLOCKS as $name ) {
			$type = $registry->get_registered( $name );
			if ( ! $type || isset( self::$wrapped_term_blocks[ $name ] ) || ! is_callable( $type->render_callback ) ) {
				continue;
			}
			$original              = $type->render_callback;
			$type->render_callback = static function () use ( $original ) {
				++self::$term_block_depth;
				try {
					return call_user_func_array( $original, func_get_args() );
				} finally {
					--self::$term_block_depth;
				}
			};
			self::$wrapped_term_blocks[ $name ] = true;
		}
	}

	/**
	 * get_terms_args: inside a core term block, no restricted category (or
	 * descendant) for anyone but a manager. Fail-closed, since the page may be
	 * cached.
	 *
	 * Left alone:
	 * - a query for the terms of given objects (object_ids): it describes a
	 *   document that is itself being shown;
	 * - a 'get' => 'all' query. That is core looking terms up, not listing
	 *   them: get_term_by(), term_exists() and _get_term_hierarchy(), which
	 *   with_descendants() below reaches. Filtering the hierarchy rebuild
	 *   recursed without end (a fatal on any page holding the block) whenever
	 *   the {taxonomy}_children option was missing, and had it returned it
	 *   would have stored a hierarchy without the restricted categories, so
	 *   their children would stop being hidden everywhere.
	 *
	 * @param array    $args       Term query args.
	 * @param string[] $taxonomies Taxonomies.
	 * @return array
	 */
	public static function filter_block_terms( $args, $taxonomies ) {
		unset( $taxonomies );
		// Whatever taxonomy the query names. A Terms Query's taxonomy comes
		// from block attributes and reaches WP_Term_Query unchecked: null
		// queries every taxonomy (no taxonomy clause at all), and MySQL
		// matches a case or trailing-space variant of the name. Term ids are
		// global, so excluding the restricted ones changes nothing in another
		// taxonomy's list.
		if ( self::$term_block_depth < 1 || ! is_array( $args ) || ! empty( $args['object_ids'] )
			|| ( isset( $args['get'] ) && 'all' === $args['get'] )
			|| current_user_can( 'manage_options' ) ) {
			return $args;
		}
		return self::exclude_restricted_terms( $args );
	}

	/**
	 * Null a core/term-data block binding that names a restricted category.
	 *
	 * WordPress 6.9 lets a block bind an attribute to a term's name, slug,
	 * link or description. A Navigation link reads the term id straight from
	 * its own attributes, so a post holding one per id printed every client
	 * area's name or slug — a single read by id, the very disclosure the
	 * wp/v2 category guard refuses, through no term query this class sees.
	 * Resolved the way core resolves it; fail-closed, like every term surface.
	 *
	 * @param mixed         $value          Bound value.
	 * @param string        $name           Binding source name.
	 * @param array         $source_args    Source arguments.
	 * @param WP_Block|null $block_instance Block being rendered.
	 * @return mixed
	 */
	public static function filter_term_binding( $value, $name, $source_args, $block_instance ) {
		unset( $source_args );
		if ( 'core/term-data' !== $name || null === $value || ! is_object( $block_instance ) || current_user_can( 'manage_options' ) ) {
			return $value;
		}
		$block_name = isset( $block_instance->name ) ? (string) $block_instance->name : '';
		if ( in_array( $block_name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
			$term_id = isset( $block_instance->attributes['id'] ) ? $block_instance->attributes['id'] : 0;
		} else {
			$term_id = isset( $block_instance->context['termId'] ) ? $block_instance->context['termId'] : 0;
		}
		$term_id = is_scalar( $term_id ) ? (int) $term_id : 0;
		if ( $term_id && in_array( $term_id, self::with_descendants( self::restricted_category_ids() ), true ) ) {
			return null;
		}
		return $value;
	}

	/**
	 * The classic Tag Cloud widget takes any tag-cloud taxonomy, this one
	 * included: the same rule as the blocks.
	 *
	 * @param array $args wp_tag_cloud() args.
	 * @return array
	 */
	public static function filter_tag_cloud_widget( $args ) {
		if ( ! is_array( $args ) || current_user_can( 'manage_options' ) ) {
			return $args;
		}
		$taxonomy = isset( $args['taxonomy'] ) ? $args['taxonomy'] : 'post_tag';
		if ( ! in_array( FileDeck_Post_Type::TAX_CAT, (array) $taxonomy, true ) ) {
			return $args;
		}
		return self::exclude_restricted_terms( $args );
	}

	/**
	 * 404 a client area's own archive (and its feed) for a visitor who is not
	 * in it. filter_core_query() already empties the list, but the page still
	 * answered 200 with the category's name and description as its title,
	 * confirming a client area's name to anyone who guessed its slug.
	 *
	 * Only a client area, and only for someone it excludes. A role or password
	 * category's name is already shown on padlocked library rows, and its
	 * archive is a real page: an archive template that scopes a [filedeck]
	 * library to the category shows its members their documents and shows a
	 * password category's unlock form. Nor is it hidden from someone who may
	 * edit the category.
	 */
	public static function gate_category_archive() {
		if ( ! is_tax( FileDeck_Post_Type::TAX_CAT ) || current_user_can( 'manage_options' ) ) {
			return;
		}
		$term = get_queried_object();
		if ( ! ( $term instanceof WP_Term ) ) {
			return;
		}
		$term_id = (int) $term->term_id;
		if ( current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		// Client-area membership alone decides it. A member who has not yet
		// entered a password on the area (or an ancestor), or lacks a role on
		// one, is still inside the client area: its name is no secret from
		// them, and the page is where they unlock it.
		foreach ( self::restriction_chain( $term_id ) as $tid ) {
			if ( ! self::client_allowed( $tid ) ) {
				self::not_found();
				return;
			}
		}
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
	 * Categories core's writer lookups must not name in this request
	 * (guard_writer_term_lookups()). Null until a lookup is guarded.
	 *
	 * @var int[]|null
	 */
	protected static $writer_hidden = null;

	/**
	 * Before core's tag search or tag cloud (admin-ajax ajax-tag-search,
	 * get-tagcloud) answers: name no category the Documents list would not
	 * name to this user (documents_list_hidden_category_ids(): nothing hidden
	 * from someone who may edit everyone's documents).
	 *
	 * The hidden list is worked out BEFORE the filters go on, so the lookups
	 * it makes (term_allowed(), the hierarchy) cannot re-enter them; the
	 * hierarchy rebuild and every other 'get' => 'all' lookup are left alone
	 * anyway, as filter_block_terms() leaves them, because filtering them
	 * would store a hierarchy without these categories.
	 */
	public static function guard_writer_term_lookups() {
		// This caller's list, never a union with an earlier caller's (the
		// filters below read it and stay on for the rest of the request), and
		// worked out with those filters idle, so a second guarded lookup in
		// one request (an XML-RPC multicall) reads the hierarchy whole.
		self::$writer_hidden = null;
		$hidden              = array_values( array_unique( array_map( 'intval', self::documents_list_hidden_category_ids() ) ) );
		self::$writer_hidden = $hidden;
		if ( ! $hidden ) {
			return;
		}
		if ( false === has_filter( 'get_terms_args', array( __CLASS__, 'filter_writer_terms_args' ) ) ) {
			add_filter( 'get_terms_args', array( __CLASS__, 'filter_writer_terms_args' ), PHP_INT_MAX, 2 );
			add_filter( 'get_' . FileDeck_Post_Type::TAX_CAT, array( __CLASS__, 'filter_writer_term' ), PHP_INT_MAX );
		}
	}

	/**
	 * xmlrpc_call: wp.getTerms and wp.getTerm are the two XML-RPC methods that
	 * read a custom taxonomy's terms. Core has signed the caller in by now, so
	 * the hidden list is theirs.
	 *
	 * @param string $method XML-RPC method name.
	 */
	public static function guard_xmlrpc_term_lookups( $method ) {
		if ( in_array( (string) $method, array( 'wp.getTerms', 'wp.getTerm' ), true ) ) {
			self::guard_writer_term_lookups();
			return;
		}
		// system.multicall runs every method in one request, and each fires
		// xmlrpc_call. The lookup filters read get_term(), which is how the
		// access checks read a document's categories, so the methods after a
		// guarded lookup run with them idle.
		self::$writer_hidden = null;
	}

	/**
	 * get_terms_args, while a writer lookup is guarded: leave the hidden
	 * categories out of any list of FileDeck categories. Not a query for the
	 * terms of given objects (it describes a document being shown), and not a
	 * 'get' => 'all' lookup (see guard_writer_term_lookups()).
	 *
	 * @param array    $args       Term query args.
	 * @param string[] $taxonomies Taxonomies.
	 * @return array
	 */
	public static function filter_writer_terms_args( $args, $taxonomies ) {
		if ( ! self::$writer_hidden || ! is_array( $args ) || ! empty( $args['object_ids'] )
			|| ( isset( $args['get'] ) && 'all' === $args['get'] ) ) {
			return $args;
		}
		// Whatever spelling of the taxonomy reaches the query: a null
		// taxonomy lists every one, and term ids are global, so leaving these
		// out of another taxonomy's list changes nothing there.
		$taxonomies = array_map( 'strtolower', array_map( 'trim', array_map( 'strval', (array) $taxonomies ) ) );
		if ( $taxonomies && ! in_array( FileDeck_Post_Type::TAX_CAT, $taxonomies, true ) ) {
			return $args;
		}
		return self::exclude_terms( $args, self::$writer_hidden );
	}

	/**
	 * get_{taxonomy}, while a writer lookup is guarded: a hidden category read
	 * by id (wp.getTerm) does not exist.
	 *
	 * @param mixed $term Term.
	 * @return mixed
	 */
	public static function filter_writer_term( $term ) {
		if ( self::$writer_hidden && $term instanceof WP_Term && in_array( (int) $term->term_id, self::$writer_hidden, true ) ) {
			return null;
		}
		return $term;
	}

	/**
	 * Every restricted category and its descendants: the names a visitor who
	 * cannot manage the site is never shown.
	 *
	 * @return int[]
	 */
	public static function hidden_category_ids() {
		return array_values( array_map( 'intval', self::with_descendants( self::restricted_category_ids() ) ) );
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
		return self::exclude_terms( $args, self::with_descendants( self::restricted_category_ids() ) );
	}

	/**
	 * Keep the given term ids out of a WP_Term_Query, whichever way the query
	 * names its terms.
	 *
	 * @param array $args       WP_Term_Query args.
	 * @param int[] $restricted Term ids to leave out (descendants already in).
	 * @return array
	 */
	protected static function exclude_terms( $args, $restricted ) {
		$restricted = array_map( 'intval', (array) $restricted );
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
	 * Whether a path names a protected vault as one of its folders, at any
	 * depth and in any letter case.
	 *
	 * Any vault, not only this site's: on a multisite network the main site's
	 * uploads folder holds every other site's under sites/<id>/, each with a
	 * vault of its own, and a check against this site's vault alone let a
	 * main-site administrator read another site's protected files. A folder
	 * is never called this by accident, so its name alone is the rule.
	 *
	 * @param string $path Filesystem path, stored relative path or URL path.
	 * @return bool
	 */
	public static function names_vault_segment( $path ) {
		$dir = strtolower( self::vault_dir_name() );
		if ( '' === $dir ) {
			return false;
		}
		foreach ( explode( '/', str_replace( '\\', '/', (string) $path ) ) as $segment ) {
			if ( strtolower( $segment ) === $dir ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an attachment currently lives in a protected vault.
	 *
	 * The vault folder anywhere in the stored path counts (names_vault_segment()):
	 * a record naming `sites/5/filedeck-protected/…` is another site's vaulted
	 * file, however it came to be in this site's Media Library.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_vaulted_attachment( $attachment_id ) {
		if ( ! $attachment_id ) {
			return false;
		}
		$rel = (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true );
		return '' !== $rel && self::names_vault_segment( $rel );
	}

	/**
	 * Whether an attachment must not be described to this visitor.
	 *
	 * ONE answer for the surfaces a visitor reaches that hand out an
	 * attachment's metadata — the wp/v2/media single read and list, the
	 * front-end attachment page, the pages and redirects in front of it,
	 * oEmbed — because each was first written against a narrower question of
	 * its own, and the gaps between them were the leaks.
	 *
	 * wp-admin's Media Library asks it too, for anyone who may not edit other
	 * people's documents (filter_media_library_args() and the two after it),
	 * and so do [gallery] and [playlist], admin-ajax parse-media-shortcode,
	 * the editor's insert-image and featured-image helpers and a saved
	 * featured image (filter_media_shortcode() and the three after it). Not
	 * yet the answer for XML-RPC media calls, which need the right to upload.
	 *
	 * Two things make an attachment protected:
	 *
	 * - Its file is in the vault. Its URL carries the random prefix that keeps
	 *   the vault unguessable, so it must never reach a response — for anyone
	 *   short of a manager, the people the document is shared with included:
	 *   they are served the file through the checked routes, never by path.
	 * - It belongs to a document that must stay hidden. Not only the document's
	 *   file: its cover image and the images in its description are attachments
	 *   parented to it, and so is a file whose vault move failed. Any of them
	 *   names the document — get_attachment_link() is built on the parent's
	 *   permalink, so wp/v2/media's `link` carried the slug of a client-area
	 *   document and `post` its id.
	 *
	 * Per visitor (the default) the parent test is can_view(), for the surfaces
	 * that answer one request: single reads, the attachment page, redirects.
	 * Someone who may edit the document is not someone it is hidden from —
	 * wp-admin shows them all of it — and the block editor loads the featured
	 * image and inline images of the document being edited through
	 * wp/v2/media, so an author filing into a client area they are not a
	 * member of still has a working editor.
	 *
	 * $fail_closed asks is_restricted() instead: any rule at all, whoever is
	 * asking. For lists, which cannot ask can_view() row by row (the SQL twin
	 * is restricted_parent_where()), and for responses that may be cached and
	 * replayed to someone else (oEmbed).
	 *
	 * Callers stand aside for managers themselves; the vault half answers the
	 * same for them, like term_allowed().
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $fail_closed   Judge the parent for everyone, not this visitor.
	 * @return bool
	 */
	public static function attachment_is_protected( $attachment_id, $fail_closed = false ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		if ( self::is_vaulted_attachment( $attachment_id ) ) {
			return true;
		}
		$parent = (int) wp_get_post_parent_id( $attachment_id );
		if ( ! $parent || FileDeck_Post_Type::POST_TYPE !== get_post_type( $parent ) ) {
			return false;
		}
		if ( $fail_closed ) {
			return self::is_restricted( $parent );
		}
		return ! self::can_view( $parent ) && ! current_user_can( 'edit_post', $parent );
	}

	/**
	 * Block the core wp/v2 single-item REST read of a restricted document, a
	 * protected attachment or a restricted category — first pass, on the route.
	 *
	 * Uses rest_pre_dispatch (short-circuits before the controller) — returning
	 * a WP_Error from rest_prepare is unreliable. This pass reads the id out of
	 * the route, so it only sees what the URL says; guard_rest_item() is the
	 * one that decides, on the id the controller will actually load.
	 *
	 * Core matches a request to its route case-insensitively (the pattern is
	 * compiled with /i in WP_REST_Server::match_request_to_handler()) and never
	 * lower-cases the route it was given, so these patterns are /i too. A
	 * case-sensitive pattern let /wp/v2/FILEDECK_DOCUMENT/<id> skip this check
	 * and still reach the document controller.
	 *
	 * @param mixed           $result  Pre-dispatch result (WP_Error short-circuits).
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function guard_rest( $result, $server, $request ) {
		unset( $server );
		if ( is_wp_error( $result ) || ! self::rest_read_is_guarded( $request ) ) {
			return $result;
		}
		if ( in_array( strtolower( untrailingslashit( (string) $request->get_route() ) ), self::seo_head_routes(), true ) ) {
			self::blind_seo_head( $request );
			return $result;
		}
		// A request that names an id itself (?id=, or a JSON body's) is served
		// THAT id, never the route's — so the route's id is nothing the answer
		// depends on, and refusing by it made a hidden id answer differently
		// from a missing one while core would serve the same object for both.
		// guard_rest_item() judges the id that is loaded. Only query, body and
		// JSON parameters exist yet: the route's own are matched after this.
		if ( null !== $request->get_param( 'id' ) ) {
			return $result;
		}
		$route = (string) $request->get_route();
		foreach ( self::rest_item_bases() as $kind => $base ) {
			if ( '' !== $base && preg_match( '#^' . preg_quote( $base, '#' ) . '/(\d+)$#i', $route, $m ) ) {
				$refusal = self::rest_item_refusal( $kind, (int) $m[1] );
				if ( $refusal ) {
					return $refusal;
				}
			}
		}
		return $result;
	}

	/**
	 * Block a core wp/v2 single-item read by the id the controller will load.
	 *
	 * The route is not where a controller gets its id. It reads $request['id'],
	 * and WP_REST_Request ranks query-string parameters above the ones matched
	 * out of the route (get_parameter_order(): GET before URL). So
	 * /wp/v2/<documents>/<a public id>?id=<a restricted id> passed the route
	 * check in guard_rest() and was answered with the restricted document.
	 * This runs after routing and parameter validation, on the handler that
	 * matched: whatever the URL looked like, it asks about the object the core
	 * controller is about to load, through the accessor the controller uses.
	 *
	 * Only core's own single-item readers are checked: a posts controller
	 * (attachments included) or a terms controller answering get_item. HEAD is
	 * served by the GET handler, so it arrives here too.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result so far.
	 * @param array                                            $handler  Matched route handler.
	 * @param WP_REST_Request                                  $request  Request.
	 * @return mixed
	 */
	public static function guard_rest_item( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! self::rest_read_is_guarded( $request ) ) {
			return $response;
		}
		$callback = isset( $handler['callback'] ) ? $handler['callback'] : null;
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && 'get_items' === $callback[1] && $callback[0] instanceof WP_REST_Terms_Controller ) {
			$refusal = self::rest_post_terms_refusal( $request );
			return $refusal ? $refusal : $response;
		}
		if ( ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) || 'get_item' !== $callback[1] ) {
			return $response;
		}
		$id = $request['id'];
		if ( ! is_scalar( $id ) || ! is_numeric( $id ) || (int) $id <= 0 ) {
			return $response;
		}
		$id      = (int) $id;
		$refusal = null;

		if ( $callback[0] instanceof WP_REST_Posts_Controller ) {
			$type = get_post_type( $id );
			if ( FileDeck_Post_Type::POST_TYPE === $type ) {
				$refusal = self::rest_item_refusal( 'document', $id );
			} elseif ( 'attachment' === $type ) {
				$refusal = self::rest_item_refusal( 'media', $id );
			}
		} elseif ( $callback[0] instanceof WP_REST_Terms_Controller ) {
			$term = get_term( $id );
			if ( $term instanceof WP_Term && FileDeck_Post_Type::TAX_CAT === $term->taxonomy ) {
				$refusal = self::rest_item_refusal( 'category', $id );
			}
		}
		if ( $refusal && 'rest_post_invalid_id' === $refusal->get_error_code() ) {
			// The "does not exist" answer has to be the whole answer. After a
			// matched route, rest_send_allow_header() asks every handler's
			// permission callback about this same request: for a missing id
			// they all fail and no Allow header is sent, while for a published
			// document the read check passes and "Allow: GET" gave it away.
			// Point the request at nothing so that step sees what it would see
			// for a missing id. (guard_rest() answers before routing, where no
			// Allow header is sent at all.)
			$request->set_param( 'id', 0 );
		}
		return $refusal ? $refusal : $response;
	}

	/**
	 * Whether a REST request is a read the single-item guards apply to.
	 *
	 * Core falls back to the GET handler for HEAD, so HEAD must be gated too —
	 * otherwise HEAD returns 200 (status/headers only) where GET returns 403, an
	 * existence oracle for sweeping restricted-document IDs.
	 *
	 * @param mixed $request Request.
	 * @return bool
	 */
	protected static function rest_read_is_guarded( $request ) {
		return $request instanceof WP_REST_Request
			&& in_array( strtoupper( (string) $request->get_method() ), array( 'GET', 'HEAD' ), true )
			&& ! current_user_can( 'manage_options' );
	}

	/**
	 * The wp/v2 collection routes whose single items the guards cover, keyed
	 * by what they hold. Asked of core, so a custom rest_base or namespace is
	 * followed; '' for a type that is not in the REST API at all.
	 *
	 * @return array<string,string>
	 */
	protected static function rest_item_bases() {
		return array(
			'document' => (string) rest_get_route_for_post_type_items( FileDeck_Post_Type::POST_TYPE ),
			'media'    => (string) rest_get_route_for_post_type_items( 'attachment' ),
			'category' => (string) rest_get_route_for_taxonomy_items( FileDeck_Post_Type::TAX_CAT ),
		);
	}

	/**
	 * The refusal for a single-item read, or null when it may be served.
	 *
	 * - document: per-visitor can_view(). A document whose existence is the
	 *   secret (existence_is_secret()) is refused with core's own answer for
	 *   an id that does not exist, word for word: a 403 told an anonymous
	 *   caller walking ids which ones were client-area or 'users' documents,
	 *   where the single page, the redirects and the evergreen link all make
	 *   them indistinguishable from nothing.
	 * - media: a protected attachment, per visitor (attachment_is_protected()).
	 *   The list is filtered by filter_rest_attachment_query(), but a single
	 *   read bypasses the list query entirely — and hands out source_url, the
	 *   vault path, and link, built on the parent document's permalink.
	 * - category: a restricted category or any of its descendants. The list is
	 *   filtered by filter_rest_term_query(), but a single read bypasses the
	 *   list query entirely — so a restricted client area's NAME was readable
	 *   by id. Fail-closed on the same set that filter is built from, not
	 *   per-visitor.
	 *
	 * @param string $kind document|media|category.
	 * @param int    $id   Object ID.
	 * @return WP_Error|null
	 */
	protected static function rest_item_refusal( $kind, $id ) {
		// Someone who may edit the document is not someone it is hidden from:
		// wp-admin shows them all of it, and the block editor loads the
		// document it is editing through this very route (context=edit, which
		// core refuses without edit_post anyway). Without this an Editor
		// filing into a client area they are not a member of — or an author
		// whose own document names only other people — got an editor that
		// could not load. The same exemption attachment_is_protected() makes.
		if ( 'document' === $kind && ! self::can_view( $id ) && ! current_user_can( 'edit_post', $id ) ) {
			if ( self::existence_is_secret( $id ) ) {
				// Core's code, core's string in core's text domain (so it is
				// translated exactly as core's is), core's status: the
				// WP_REST_Posts_Controller::get_post() error for a missing id.
				return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- must be byte-identical to core's own 404, translation included.
			}
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to view this document.', 'filedeck' ), array( 'status' => 403 ) );
		}
		if ( 'media' === $kind && self::attachment_is_protected( $id ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to view this file.', 'filedeck' ), array( 'status' => 403 ) );
		}
		if ( 'category' === $kind && in_array( $id, self::with_descendants( self::restricted_category_ids() ), true ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to view this category.', 'filedeck' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * The refusal for a terms list filtered to one document, or null.
	 *
	 * GET /wp/v2/<any taxonomy>?post=<id> lists the terms of that post, and
	 * core's terms controller lets anyone ask about a post that is publicly
	 * viewable. A restricted document is published, so it passed: an
	 * anonymous caller walking ids got a list back for every hidden document
	 * and its tags and categories, while a missing id answered "Invalid post
	 * ID." — an existence oracle that also read out what the document is
	 * filed under. filter_rest_term_query() hides restricted categories from
	 * every list, but a document restricted by its own people list, a
	 * client area or a domain rule sits in categories that are not.
	 *
	 * Refused per visitor, by the post the controller will load
	 * ($request['post'], after validation), with core's own answers: the
	 * missing-post 400 where the document's existence is the secret, else the
	 * "not allowed to view terms for this post" core gives a draft. The
	 * post is then pointed at nothing, so the Allow header that core adds
	 * afterwards is the one a missing post gets (none) and not "GET".
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|null
	 */
	protected static function rest_post_terms_refusal( $request ) {
		$post_id = $request['post'];
		if ( ! is_scalar( $post_id ) || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return null;
		}
		$post_id = (int) $post_id;
		if ( FileDeck_Post_Type::POST_TYPE !== get_post_type( $post_id ) || self::can_view( $post_id ) || current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$secret = self::existence_is_secret( $post_id );
		$request->set_param( 'post', -1 );
		if ( $secret ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), array( 'status' => 400 ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- must be byte-identical to core's own answer for a missing post, translation included.
		}
		return new WP_Error( 'rest_forbidden_context', __( 'Sorry, you are not allowed to view terms for this post.' ), array( 'status' => rest_authorization_required_code() ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own refusal, word for word.
	}

	/**
	 * The REST routes that build an SEO plugin's page head for a URL, lower
	 * case, without a trailing slash.
	 *
	 * Yoast SEO's /yoast/v1/get_head and Rank Math's /rankmath/v1/getHead
	 * (headless support) answer ?url=<any page> with that page's title, meta
	 * description, Open Graph image and schema. Both decide only by
	 * is_post_publicly_viewable(), which a restricted document passes, so an
	 * anonymous caller read the title and description of a document every
	 * page of the site 404s. Filterable for another SEO plugin's equivalent.
	 *
	 * @return string[]
	 */
	protected static function seo_head_routes() {
		/**
		 * Filters the REST routes that return an SEO head for ?url=.
		 *
		 * @param string[] $routes Routes, such as '/yoast/v1/get_head'.
		 */
		$routes = (array) apply_filters( 'filedeck_seo_head_routes', array( '/yoast/v1/get_head', '/rankmath/v1/getHead' ) );
		$out    = array();
		foreach ( $routes as $route ) {
			if ( is_string( $route ) && '' !== $route ) {
				$out[] = strtolower( untrailingslashit( $route ) );
			}
		}
		return $out;
	}

	/**
	 * Point an SEO head request for a hidden document at a page that does not
	 * exist.
	 *
	 * Refusing with an error of FileDeck's own would itself say "this URL is
	 * a hidden document": the plugin answers a URL it cannot resolve with its
	 * own 404 head. So the URL is swapped for one on this site that resolves
	 * to nothing, and the SEO plugin gives exactly the answer it gives for a
	 * page that is not there. Fail-closed like the oEmbed response (a
	 * headless front end caches these heads and serves them to everyone), so
	 * only someone who may edit the document is answered with its head.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	protected static function blind_seo_head( $request ) {
		$url = $request->get_param( 'url' );
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		// The URL as given, and as Yoast reads it (utf8_uri_encode() and
		// esc_url_raw() before its own lookup), so a spelling one of them
		// resolves and the other does not is still asked about.
		$ids = array_merge( self::url_post_ids( $url ), self::url_post_ids( esc_url_raw( utf8_uri_encode( $url ) ) ) );
		foreach ( array_unique( $ids ) as $id ) {
			if ( current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			if ( self::embed_refused( get_post( $id ) ) || self::post_hidden_from_visitor( $id ) ) {
				$request->set_param( 'url', home_url( '/filedeck-no-such-page-' . substr( wp_hash( 'filedeck_seo_head' ), 0, 12 ) . '/' ) );
				return;
			}
		}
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
	 * The embed iframe's src is a singular front-end request, which
	 * gate_single() and gate_attachment() refuse through not_found().
	 *
	 * Protected attachments too. ?url=<home>/?p=<attachment id> resolves to the
	 * attachment, and the response carried its title, its restricted parent's
	 * permalink (slug) and, for an image or a video, a thumbnail_url inside the
	 * vault.
	 *
	 * Fail-closed on is_restricted() rather than per-visitor can_view(): the
	 * oEmbed response is publicly cacheable, so a manager's request must not
	 * warm a cache that anonymous callers then read — and an author pasting
	 * one of these URLs into a public post stores the result in that post for
	 * every reader. Core turns a falsy return into a 404 in both
	 * WP_oEmbed_Controller::get_item() and get_oembed_response_data_for_url().
	 *
	 * @param array   $data Response data.
	 * @param WP_Post $post Post the URL resolved to.
	 * @return array|false
	 */
	public static function filter_oembed_response( $data, $post ) {
		return self::embed_refused( $post ) ? false : $data;
	}

	/**
	 * is_post_embeddable (WordPress 6.8+): the same refusal, asked before any
	 * oEmbed response is built and before discovery links are printed.
	 *
	 * @param bool    $embeddable Whether the post is embeddable.
	 * @param WP_Post $post       Post.
	 * @return bool
	 */
	public static function filter_post_embeddable( $embeddable, $post ) {
		return ( $embeddable && self::embed_refused( $post ) ) ? false : $embeddable;
	}

	/**
	 * Replace a stored embed card for a refused post with a plain link.
	 *
	 * WP_Embed keeps each embed's HTML in the embedding post's _oembed_* meta
	 * and serves that copy on the front end without asking again, so a card
	 * built before a document was restricted — or before 2.106.0 refused
	 * protected attachments — kept printing its title and link. This filter
	 * sees every card, cached or fresh, with the URL it was made from. Only
	 * this site's own URLs are resolved; the answer is fail-closed, like the
	 * oEmbed response itself.
	 *
	 * @param string|false $html Embed HTML.
	 * @param string       $url  The URL that was embedded.
	 * @return string|false
	 */
	public static function filter_embed_html( $html, $url ) {
		if ( ! is_string( $html ) || '' === $html || ! is_string( $url ) || '' === $url ) {
			return $html;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host || strtolower( (string) $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return $html;
		}
		foreach ( self::url_post_ids( $url ) as $id ) {
			if ( self::embed_refused( get_post( $id ) ) ) {
				return '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>';
			}
		}
		return $html;
	}

	/**
	 * Whether a post must not be embedded for anyone: a restricted document, or
	 * an attachment protected fail-closed.
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	protected static function embed_refused( $post ) {
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		if ( FileDeck_Post_Type::POST_TYPE === $post->post_type ) {
			return self::is_restricted( $post->ID );
		}
		return 'attachment' === $post->post_type && self::attachment_is_protected( $post->ID, true );
	}

	/**
	 * 404 a protected attachment's front-end request: its attachment page, the
	 * redirect in its place, and its embed.
	 *
	 * Nothing guarded /?attachment_id=<id>, ?attachment=<slug> or a pretty
	 * attachment URL. With attachment pages off (the default since WordPress
	 * 6.4) redirect_canonical() 301s the request to wp_get_attachment_url() —
	 * for a vaulted file, uploads/filedeck-protected/<random prefix>-<name>,
	 * the prefix that keeps the vault unguessable handed out in a Location
	 * header. With attachment pages on, the page printed the title and linked
	 * the same URL. Either way the attachment of a restricted document also
	 * gave away the document: its attachment URL is built on its permalink.
	 *
	 * Asked of the queried object, not is_attachment(): core only flags an
	 * ATTACHED attachment reached by ?post_type=attachment&p=<id> as a single
	 * post, and the theme rendered it as one — title, and a link to the file.
	 */
	public static function gate_attachment() {
		if ( ! is_singular() || current_user_can( 'manage_options' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! ( $post instanceof WP_Post ) || 'attachment' !== $post->post_type || ! self::attachment_is_protected( $post->ID ) ) {
			return;
		}
		self::not_found();
	}

	/**
	 * 404 a front-end page that loaded a hidden post no other gate is asked
	 * about.
	 *
	 * gate_single() and gate_attachment() judge the queried object, which is
	 * the first post a single-post query found. Two requests leave others
	 * behind, and the embed template (?embed=true, in any theme) prints every
	 * post the query holds, whatever the status says:
	 *
	 * - A page past the end of a post. WP::handle_404() turns
	 *   ?post_type=filedeck_document&p=<id>&page=2 into a 404 before
	 *   template_redirect, so it is no longer singular and neither gate looks
	 *   at it, but it keeps the posts it found. set_404() leaves is_embed
	 *   alone, so with &embed=true the "404" printed the document's title,
	 *   excerpt, permalink and cover, walkable by id; with an attachment,
	 *   ?attachment_id=<id>&page=2&embed=true printed a vaulted image's
	 *   prefixed URL.
	 * - A single-post query that matched several. A slug is unique only
	 *   within its own post type, a single-post query has no LIMIT, and name,
	 *   post_type[] and orderby are all public query vars. So
	 *   ?name=<slug>&post_type[]=post&post_type[]=filedeck_document put a
	 *   public post first and a restricted document second, and nothing
	 *   judged the second. A blog post can be given any document's slug by
	 *   anyone who can write one; POST skips redirect_canonical() entirely.
	 *
	 * Only the posts nobody else answers for: the queried object stays with
	 * gate_single(), which may send it to the request-access page. A listing
	 * is filtered in SQL (filter_core_query()), so it has nothing hidden left.
	 */
	public static function gate_loaded_posts() {
		global $wp_query;
		if ( ! ( $wp_query instanceof WP_Query ) || ! $wp_query->posts || current_user_can( 'manage_options' ) ) {
			return;
		}
		$singular = $wp_query->is_singular();
		if ( ! $singular && ! $wp_query->is_404() ) {
			return;
		}
		$posts = $wp_query->posts;
		if ( $singular ) {
			array_shift( $posts );
		}
		foreach ( $posts as $post ) {
			$post = get_post( $post );
			if ( $post instanceof WP_Post && self::post_hidden_from_visitor( $post->ID ) ) {
				self::not_found();
				return;
			}
		}
	}

	/**
	 * Answer this front-end request as a plain 404.
	 *
	 * set_404() on its own is not that. It resets the query's flags but keeps
	 * the posts it found, and it leaves is_embed alone — so on an embed request
	 * (?embed=true, /embed/) the template loader still picked the embed
	 * template, whose loop printed the refused post anyway: its title, excerpt,
	 * image and permalink, inside the iframe of a "404". The found post also
	 * stayed the queried object and the global $post, for any template or SEO
	 * plugin that reads either outside the loop. And set_404() keeps is_feed,
	 * so ?attachment_id=<id>&feed=rss2 still served a feed — of the refused
	 * post, and of the comments loaded for it. A real 404 has none of those,
	 * and a refusal has to be indistinguishable from one, so they go too.
	 *
	 * Public for the Pro evergreen-link resolver, which refuses the same way.
	 */
	public static function not_found() {
		global $wp_query;
		if ( $wp_query instanceof WP_Query ) {
			$wp_query->set_404();
			$wp_query->posts             = array();
			$wp_query->post              = null;
			$wp_query->post_count        = 0;
			$wp_query->current_post      = -1;
			$wp_query->found_posts       = 0;
			$wp_query->max_num_pages     = 0;
			$wp_query->comments          = array();
			$wp_query->comment_count     = 0;
			$wp_query->current_comment   = -1;
			$wp_query->queried_object    = null;
			$wp_query->queried_object_id = null;
		}
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a real 404 has no global post; see above.
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Cancel a canonical redirect that would name something this visitor may
	 * not see.
	 *
	 * redirect_canonical() runs before gate_single() (both on template_redirect
	 * at 10, core's registered first), and several of its branches redirect to
	 * the permalink of whatever the request pointed at:
	 *   - /?p=<id>, ?page_id=<id> or ?attachment_id=<id> for a post the query
	 *     could not load — a document is not a 'post' — 301s to its permalink;
	 *   - ?post_type=filedeck_document&p=<id> 301s to the pretty permalink;
	 *   - redirect_guess_404_permalink() answers a 404 for /document/<prefix>
	 *     with the first published post whose slug STARTS with that prefix.
	 * Each told an anonymous visitor the slug of a document they cannot open,
	 * and for a 'users' or client-area document, whose existence is itself the
	 * secret (existence_is_secret()), that is the whole disclosure. Walking ids
	 * or growing a prefix one letter at a time enumerated every one of them.
	 *
	 * So the redirect is cancelled when the post the request named, or the one
	 * the redirect goes to, is a document this visitor cannot view or a
	 * protected attachment (whose URL is built on its document's permalink).
	 * Cancelling leaves the request as it was: a 404, or gate_single()'s own
	 * refusal, which is all the visitor is owed.
	 *
	 * @param string|false $redirect_url  Redirect target.
	 * @param string       $requested_url Requested URL.
	 * @return string|false
	 */
	public static function filter_redirect_canonical( $redirect_url, $requested_url ) {
		unset( $requested_url );
		if ( ! $redirect_url || ! is_string( $redirect_url ) || current_user_can( 'manage_options' ) ) {
			return $redirect_url;
		}
		// What the request named first: it is free, and it is the whole of the
		// id walk. Then what the target resolves to, which is the whole of the
		// prefix guess.
		foreach ( array( self::requested_post_ids(), self::url_post_ids( $redirect_url ) ) as $ids ) {
			foreach ( $ids as $id ) {
				if ( self::post_hidden_from_visitor( $id ) ) {
					return false;
				}
			}
		}
		return $redirect_url;
	}

	/**
	 * Refuse wp_old_slug_redirect() a document this visitor cannot view. It
	 * runs before gate_single() too, and answers an old slug with the current
	 * permalink — the document's present slug, which may say more than the one
	 * it had before it was restricted.
	 *
	 * @param int $id Post the old slug belonged to.
	 * @return int
	 */
	public static function filter_old_slug_redirect( $id ) {
		if ( $id && ! current_user_can( 'manage_options' ) && self::post_hidden_from_visitor( (int) $id ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * The posts the current front-end request named by id, and the one it
	 * loaded.
	 *
	 * @return int[]
	 */
	protected static function requested_post_ids() {
		$ids = array();
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $var ) {
			$value = get_query_var( $var );
			$ids[] = is_scalar( $value ) ? absint( $value ) : 0;
		}
		$object = get_queried_object();
		if ( $object instanceof WP_Post ) {
			$ids[] = (int) $object->ID;
		}
		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/**
	 * The posts a URL on this site points at, as far as a redirect target can
	 * say.
	 *
	 * url_to_postid() alone misses two of the shapes redirect_canonical()
	 * produces. On plain permalinks it resolves only ?p= / ?page_id= /
	 * ?attachment_id= and gives up, and a document's permalink there is
	 * ?filedeck_document=<slug>. And a comment-feed link is the permalink plus
	 * /feed/: the document type registers no feed rules, so core matches it as
	 * an attachment named "feed" and finds nothing — so the permalink it was
	 * built on is asked about too.
	 *
	 * @param string $url URL.
	 * @return int[]
	 */
	protected static function url_post_ids( $url ) {
		$ids   = array();
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $vars );
			foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
				if ( isset( $vars[ $key ] ) && is_scalar( $vars[ $key ] ) ) {
					$ids[] = absint( $vars[ $key ] );
				}
			}
			$by_slug = array( 'attachment' => 'attachment' );
			$type    = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
			if ( $type && $type->query_var ) {
				$by_slug[ $type->query_var ] = FileDeck_Post_Type::POST_TYPE;
			}
			foreach ( $by_slug as $var => $post_type ) {
				if ( ! isset( $vars[ $var ] ) || ! is_string( $vars[ $var ] ) || '' === $vars[ $var ] ) {
					continue;
				}
				// The 404 guess appends a page number after a slash.
				$parts = explode( '/', trim( $vars[ $var ], '/' ) );
				$found = get_page_by_path( $parts[0], OBJECT, $post_type );
				if ( $found instanceof WP_Post ) {
					$ids[] = (int) $found->ID;
				}
			}
		}
		$path  = (string) preg_replace( '/[?#].*$/s', '', $url );
		$ids[] = url_to_postid( $path );
		$bare  = (string) preg_replace( '#/feed(?:/[a-z0-9_-]+)?/?$#i', '/', $path );
		if ( $bare !== $path ) {
			$ids[] = url_to_postid( $bare );
		}
		return array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Whether a post is one this visitor may not be pointed at: a document
	 * they cannot view (a revision counts as its document), or a protected
	 * attachment.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	protected static function post_hidden_from_visitor( $id ) {
		$post = get_post( (int) $id );
		if ( $post instanceof WP_Post && 'revision' === $post->post_type && $post->post_parent ) {
			$post = get_post( (int) $post->post_parent );
		}
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		if ( FileDeck_Post_Type::POST_TYPE === $post->post_type ) {
			return ! self::can_view( $post->ID );
		}
		return 'attachment' === $post->post_type && self::attachment_is_protected( $post->ID );
	}

	/**
	 * 404 the single-document page for a visitor who can't view it (the theme
	 * would otherwise render its title and description) — through not_found(),
	 * because set_404() alone still let ?post_type=filedeck_document&p=<id>
	 * &embed=true print the document into the embed template.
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

		// Opt-in ("Sign-in links → … and on document pages"): a signed-out
		// visitor who could open it once signed in is sent to sign in and
		// brought back. Opt-in because a 302 where another address gets a 404
		// confirms the document exists, which a site hiding restricted
		// documents from its libraries (site-wide or per library) has not
		// agreed to. Never where the existence is secret, even when on; not on
		// a site that hides restricted documents site-wide; not for an embed
		// (a sign-in page cannot load in someone else's frame); nor for a
		// password-locked category, where signing in does not help. The way
		// back is the address asked for, so the redirect names nothing the
		// visitor did not type.
		if ( 'redirect' === self::sign_in_mode() && self::sign_in_could_help( $id ) && ! is_embed() && empty( $settings['hide_protected'] ) ) {
			nocache_headers();
			self::sign_in_redirect( self::login_url( self::current_url() ), 302 );
			exit;
		}

		self::not_found();
	}

	/**
	 * The site's sign-in prompt setting: 'auto' (default: the link above a
	 * library), 'redirect' (that, and a members-only document's page sends a
	 * signed-out visitor to sign in) or 'never'.
	 *
	 * @return string
	 */
	public static function sign_in_mode() {
		$settings = FileDeck_Settings::get();
		$mode     = isset( $settings['sign_in_link'] ) ? (string) $settings['sign_in_link'] : 'auto';
		return in_array( $mode, array( 'redirect', 'never' ), true ) ? $mode : 'auto';
	}

	/**
	 * wp_safe_redirect() to a sign-in address, allowing the sign-in page's host
	 * for this one redirect only. Allowing it site-wide would make every safe
	 * redirect on the site (wp-login.php's redirect_to among them) willing to
	 * send people there, and a shared single sign-on host is one an attacker
	 * can build a further redirect on.
	 *
	 * @param string $url    Where to go.
	 * @param int    $status HTTP status.
	 * @param string $by     X-Redirect-By value.
	 */
	public static function sign_in_redirect( $url, $status = 302, $by = 'FileDeck' ) {
		$host  = wp_parse_url( self::login_url( home_url( '/' ) ), PHP_URL_HOST );
		$allow = static function ( $hosts ) use ( $host ) {
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host );
			}
			return $hosts;
		};
		add_filter( 'allowed_redirect_hosts', $allow );
		wp_safe_redirect( $url, $status, $by );
		remove_filter( 'allowed_redirect_hosts', $allow );
	}

	/**
	 * Where a signed-out visitor goes to sign in, coming back to $return.
	 *
	 * WordPress's own sign-in page unless something says otherwise: the Pro
	 * setting for members who sign in somewhere else (a membership system,
	 * single sign-on) answers through the filter.
	 *
	 * @param string $return Address to come back to; the current page when ''.
	 * @return string
	 */
	public static function login_url( $return = '' ) {
		$return = '' !== (string) $return ? (string) $return : self::current_url();

		/**
		 * Filter the sign-in address FileDeck sends signed-out visitors to.
		 *
		 * @param string $url    Sign-in URL (wp_login_url() by default).
		 * @param string $return Where the visitor should come back to.
		 */
		return (string) apply_filters( 'filedeck_login_url', wp_login_url( $return ), $return );
	}

	/**
	 * The words on a sign-in link.
	 *
	 * @return string
	 */
	public static function login_label() {
		/**
		 * Filter the text of FileDeck's sign-in links.
		 *
		 * @param string $label Link text.
		 */
		$label = (string) apply_filters( 'filedeck_login_label', __( 'Sign in', 'filedeck' ) );
		return '' !== trim( $label ) ? $label : __( 'Sign in', 'filedeck' );
	}

	/**
	 * This request's address, on the site's own scheme, host and port, so a
	 * forged Host header cannot choose where a sign-in sends someone back to.
	 * FileDeck's own query parameters (a library's search and filters, the
	 * builder's preview) are left off: the way back is to the page.
	 *
	 * @return string
	 */
	public static function current_url() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$own  = array();
		foreach ( array_keys( (array) $_GET ) as $key ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only the parameter names, to drop them.
			if ( preg_match( '/^_?(fdk|filedeck)_/', (string) $key ) ) {
				$own[] = (string) $key;
			}
		}
		if ( $own ) {
			$uri = remove_query_arg( $own, $uri );
		}
		$home = wp_parse_url( home_url( '/' ) );
		return ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
	}

	/**
	 * Whether signing in might let the current, signed-out visitor open a
	 * document they cannot open now.
	 *
	 * False for anyone signed in, where the document's existence is secret
	 * (see existence_is_secret()), and for a document in a password-locked
	 * category, which wants its password rather than an account.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function sign_in_could_help( $post_id ) {
		if ( is_user_logged_in() || self::existence_is_secret( $post_id ) ) {
			return false;
		}
		// An author-only document is left out of every library for everyone
		// but its author (visitor_query_exclusions()), so an offer to sign in
		// would only tell a guest that a hidden address exists.
		if ( 'author' === (string) get_post_meta( $post_id, '_filedeck_visibility', true ) ) {
			return false;
		}
		$terms = get_the_terms( $post_id, FileDeck_Post_Type::TAX_CAT );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				foreach ( self::restriction_chain( (int) $term->term_id ) as $tid ) {
					if ( '' !== (string) get_term_meta( $tid, self::TERM_PASSWORD, true ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * Whether a category keeps a signed-out visitor out in a way signing in
	 * could fix: restricted to some people, with no password on it.
	 *
	 * Used for a library page scoped to the category, whose author has
	 * already said what it holds, so saying "members sign in" there tells
	 * nobody anything new.
	 *
	 * @param int $term_id Category ID.
	 * @return bool
	 */
	public static function category_wants_sign_in( $term_id ) {
		if ( is_user_logged_in() || self::term_allowed( (int) $term_id ) ) {
			return false;
		}
		foreach ( self::restriction_chain( (int) $term_id ) as $tid ) {
			if ( '' !== (string) get_term_meta( $tid, self::TERM_PASSWORD, true ) ) {
				return false;
			}
		}
		return true;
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
					// A client area: the marker, or any stored client rule.
					if ( self::is_client_area( $tid ) ) {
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
			// SameSite=Lax, like the other gate cookies: the unlock is for pages
			// on this site, not for requests another site's page makes.
			setcookie(
				self::COOKIE_PREFIX . $term_id,
				self::cookie_hash( $term_id, $stored ),
				array(
					'expires'  => time() + DAY_IN_SECONDS,
					'path'     => COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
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
	 * Dropping the row cannot open the area, even when it was the area's only
	 * client rule: the delete_term_meta hook marks the area first
	 * (mark_before_rule_change()), and a marked area with no rule admits
	 * nobody. Before the marker this was the one path left that published an
	 * area (FD-1018-H1's residual), and keeping the row instead was no answer:
	 * on a network the removed user still exists, so it would re-admit them.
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

		// The sample library is for editors. Anyone else fails every per-row
		// gate here — the sidebar widgets, the quick-search palette, the single
		// REST item, "Ask this library" — as one rule, the same one the library
		// query applies in SQL (FileDeck_Query 'not_sample').
		if ( ! FileDeck_Sample_Content::visible_to_current_user() && get_post_meta( $post_id, FileDeck_Sample_Content::MARKER, true ) ) {
			return false;
		}

		// Per-document visibility.
		if ( ! self::visibility_admits( $post_id, get_current_user_id() ) ) {
			return false;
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
	 * Whether a given user would be let in to a document — for telling people
	 * about it, never for serving it.
	 *
	 * can_view() answers for the current visitor and is what every serving path
	 * asks. A notification has to answer for someone else: "who should hear
	 * that this document is waiting for them?" It runs the same rules through
	 * the same helpers (visibility_admits(), roles_admit(), client_admits()),
	 * so the two cannot drift the way can_view() and the listing exclusions once
	 * did. Two deliberate differences:
	 *
	 * - Category PASSWORDS are not checked. A password is unlocked by knowing
	 *   it, per browser, so it says nothing about a person; and the only cookie
	 *   in reach is the publisher's own.
	 * - The sample library never qualifies: it exists for editors to look at,
	 *   not to announce.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_could_view( $post_id, $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		if ( get_post_meta( $post_id, FileDeck_Sample_Content::MARKER, true ) ) {
			return false;
		}
		if ( user_can( $user, 'manage_options' ) ) {
			return true;
		}
		if ( ! self::visibility_admits( $post_id, (int) $user->ID ) ) {
			return false;
		}
		$terms = get_the_terms( $post_id, FileDeck_Post_Type::TAX_CAT );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				foreach ( self::restriction_chain( $term->term_id ) as $id ) {
					if ( ! self::roles_admit( $id, $user ) || ! self::client_admits( $id, (int) $user->ID ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * Re-entry guard for map_read_post().
	 *
	 * @var bool
	 */
	protected static $mapping_read = false;

	/**
	 * Answer WordPress's read_post for a document with FileDeck's rules.
	 *
	 * Core maps read_post on a published post to plain 'read', which every
	 * signed-in user holds, and wp-admin asks it before printing a post's
	 * content: the Documents list's Extended view prints the excerpt (or the
	 * opening of the body) under every row the user may read_post, and
	 * WordPress 7.1's Compact view prints the start of it in place of a
	 * missing title. A Contributor or an Author read client-area, per-person,
	 * role-only and password-locked documents there that every other surface
	 * refuses them. The Media screens ask it of the document too, before
	 * naming it as the one a file was uploaded to.
	 *
	 * Per person, like can_view(), not fail-closed: wp-admin is not a page
	 * cache's to serve. The exemption rest_item_refusal() makes, for the same
	 * reason: someone who may edit the document is not someone it is hidden
	 * from, so an Editor's list and the block editor keep everything. Asked
	 * about someone other than the current user (user_can()), it answers with
	 * user_could_view(), and refuses a password-locked document outright: a
	 * password is unlocked per browser, and theirs is not in this request.
	 *
	 * A revision answers for its document, as core's own mapping does. A
	 * document's files are attachment_is_protected()'s business: core answers
	 * an attachment's read_post from its parent's status alone.
	 *
	 * @param string[] $caps    Primitive caps core mapped the check to.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User ID.
	 * @param array    $args    Capability args; the post first.
	 * @return string[]
	 */
	public static function map_read_post( $caps, $cap, $user_id, $args ) {
		if ( 'read_post' !== $cap || empty( $args[0] ) || in_array( 'do_not_allow', (array) $caps, true ) ) {
			return $caps;
		}
		$post = get_post( $args[0] );
		if ( $post instanceof WP_Post && 'revision' === $post->post_type && $post->post_parent ) {
			$post = get_post( (int) $post->post_parent );
		}
		if ( ! ( $post instanceof WP_Post ) || FileDeck_Post_Type::POST_TYPE !== $post->post_type ) {
			return $caps;
		}
		// Anything asked on the way (another plugin's edit_post mapping, a
		// membership or group check) that asks read_post of a document while
		// this one is still being decided gets "no", not a loop.
		if ( self::$mapping_read ) {
			$caps[] = 'do_not_allow';
			return $caps;
		}
		$user_id            = (int) $user_id;
		self::$mapping_read = true;
		try {
			if ( user_can( $user_id, 'edit_post', $post->ID ) ) {
				$admits = true;
			} elseif ( get_current_user_id() === $user_id ) {
				$admits = self::can_view( $post->ID );
			} else {
				$admits = self::user_could_view( $post->ID, $user_id ) && ! self::password_locked( $post->ID );
			}
		} finally {
			self::$mapping_read = false;
		}
		if ( ! $admits ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	/**
	 * Drop the media modal's "Uploaded to" title and link for a file whose
	 * document the current user may not read.
	 *
	 * WordPress 7.1 asks read_post before naming the parent, so map_read_post()
	 * covers it there. Earlier versions (FileDeck supports 6.4 up) name the
	 * parent unconditionally, so an Author browsing the media modal saw which
	 * client-area document a file was uploaded to. This asks the same question
	 * 7.1 asks, which makes it a no-op there.
	 *
	 * @param array   $response   Attachment data prepared for JavaScript.
	 * @param WP_Post $attachment Attachment.
	 * @return array
	 */
	public static function filter_attachment_parent_for_js( $response, $attachment ) {
		if ( ! is_array( $response ) || ! ( $attachment instanceof WP_Post ) || ! $attachment->post_parent ) {
			return $response;
		}
		if ( FileDeck_Post_Type::POST_TYPE !== get_post_type( (int) $attachment->post_parent ) ) {
			return $response;
		}
		if ( ! current_user_can( 'read_post', (int) $attachment->post_parent ) ) {
			unset( $response['uploadedToTitle'], $response['uploadedToLink'] );
		}
		return $response;
	}

	/**
	 * Whether a category a document is filed in, or an ancestor of one, is
	 * password-locked.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	protected static function password_locked( $post_id ) {
		$terms = get_the_terms( $post_id, FileDeck_Post_Type::TAX_CAT );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				foreach ( self::restriction_chain( (int) $term->term_id ) as $id ) {
					if ( '' !== (string) get_term_meta( $id, self::TERM_PASSWORD, true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Whether a document's own visibility setting admits a user (0 = anonymous).
	 *
	 * The per-document half of can_view() and user_could_view().
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID, or 0.
	 * @return bool
	 */
	protected static function visibility_admits( $post_id, $user_id ) {
		$user_id    = (int) $user_id;
		$visibility = (string) get_post_meta( $post_id, '_filedeck_visibility', true );
		if ( 'logged_in' === $visibility && ! $user_id ) {
			return false;
		}
		if ( 'users' === $visibility ) {
			if ( ! $user_id ) {
				return false;
			}
			$assigned = array_map( 'intval', (array) get_post_meta( $post_id, self::META_USERS, false ) );
			$groups   = self::doc_groups( $post_id );
			$plans    = self::doc_plans( $post_id );
			$by_user  = in_array( $user_id, $assigned, true );
			$by_group = $groups && class_exists( 'FileDeck_Groups' )
				&& FileDeck_Groups::user_in_any( $user_id, $groups );
			$by_plan  = $plans && class_exists( 'FileDeck_Memberships' )
				&& FileDeck_Memberships::user_has_any( $user_id, $plans );
			// Named people OR a named group OR a membership plan — the same OR
			// client_admits() applies to categories. Adding one must not
			// revoke the others.
			if ( ! $by_user && ! $by_group && ! $by_plan ) {
				return false;
			}
		}
		if ( 'author' === $visibility ) {
			$post = get_post( $post_id );
			// Require an actual logged-in match — never let an anonymous visitor
			// (user id 0) through on a document whose author is 0 (imports,
			// deleted authors).
			if ( ! $user_id || ! $post || 0 === (int) $post->post_author || $user_id !== (int) $post->post_author ) {
				return false;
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

		if ( ! self::roles_admit( $term_id, wp_get_current_user() ) ) {
			return false;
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
	 * With nobody named, client_allowed() decides: everyone passes a category
	 * that is not a client area, and nobody passes one whose rules were all
	 * removed (TERM_CLIENT_AREA).
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function user_assigned( $term_id ) {
		$assigned = array_map( 'intval', (array) get_term_meta( $term_id, self::TERM_USER, false ) );
		if ( ! $assigned ) {
			// No one named: the full rule decides, so an area that admits by
			// group, domain or plan, or one whose rules were all removed (the
			// marker keeps it closed), is not read as open.
			return self::client_allowed( $term_id );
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
	 * A category that is not a client area (is_client_area()) lets everyone
	 * pass. One that is, with no rule left, lets nobody pass.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function client_allowed( $term_id ) {
		return self::client_admits( $term_id, get_current_user_id() );
	}

	/**
	 * The client-area rule for a given user (0 = anonymous): client_allowed()
	 * for someone other than the current visitor. client_allowed() is this,
	 * asked about the current visitor, so there is one expression of the rule.
	 *
	 * @param int $term_id Category term ID.
	 * @param int $user_id User ID, or 0.
	 * @return bool
	 */
	public static function client_admits( $term_id, $user_id ) {
		$term_id = (int) $term_id;
		$user_id = (int) $user_id;

		// A client area is defined by its marker and the rules stored for it,
		// not by which of them this build can evaluate: a rule nobody can
		// match keeps it closed, and so does the marker with no rule at all.
		if ( ! self::is_client_area( $term_id ) ) {
			return true;
		}
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		$users   = array_map( 'intval', (array) get_term_meta( $term_id, self::TERM_USER, false ) );
		$domains = self::term_domains( $term_id );
		$groups  = self::term_groups( $term_id );
		$plans   = self::term_plans( $term_id );

		if ( $users && in_array( $user_id, $users, true ) ) {
			return true;
		}
		if ( $domains && in_array( self::email_domain_of( $user ), $domains, true ) ) {
			return true;
		}
		if ( $groups && class_exists( 'FileDeck_Groups' )
			&& FileDeck_Groups::user_in_any( $user_id, $groups ) ) {
			return true;
		}
		return $plans && class_exists( 'FileDeck_Memberships' )
			&& FileDeck_Memberships::user_has_any( $user_id, $plans );
	}

	/**
	 * Whether a category's allowed-roles rule admits a user. No rule = yes.
	 *
	 * @param int           $term_id Category term ID.
	 * @param WP_User|false $user    The user (an empty WP_User for anonymous).
	 * @return bool
	 */
	protected static function roles_admit( $term_id, $user ) {
		$roles = get_term_meta( (int) $term_id, self::TERM_ROLES, true );
		if ( ! is_array( $roles ) || ! $roles ) {
			return true;
		}
		return $user instanceof WP_User && $user->exists() && (bool) array_intersect( $roles, (array) $user->roles );
	}

	/**
	 * Whether a category is a client area: it carries the client-area marker
	 * (TERM_CLIENT_AREA), or stores at least one client rule (named people, a
	 * group, an email domain or a membership plan). The rows arm covers data
	 * written past the meta API before the upgrade marked it.
	 *
	 * The ONE definition: every reader that decides "client area" or
	 * "restricted" asks this, or restricted_category_ids(), whose SQL reads
	 * the same keys.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	public static function is_client_area( $term_id ) {
		$term_id = (int) $term_id;
		return self::marker_set( $term_id ) || self::has_client_rows( $term_id );
	}

	/**
	 * Whether a category carries a (non-blank) client-area marker.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	protected static function marker_set( $term_id ) {
		$value = get_term_meta( (int) $term_id, self::TERM_CLIENT_AREA, true );
		return is_scalar( $value ) && '' !== trim( (string) $value );
	}

	/**
	 * The term-meta keys that hold a client-area rule.
	 *
	 * @return string[]
	 */
	public static function client_rule_keys() {
		return array( self::TERM_USER, self::TERM_GROUP, self::TERM_DOMAIN, self::TERM_PLAN );
	}

	/**
	 * Whether a category stores any client-area rule: named people, a group,
	 * an email domain or a membership plan.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	protected static function has_client_rows( $term_id ) {
		foreach ( self::client_rule_keys() as $key ) {
			foreach ( (array) get_term_meta( (int) $term_id, $key, false ) as $value ) {
				if ( '' !== trim( (string) $value ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Categories make_public() is opening on this request: their rules and
	 * marker may go without the hooks below putting the marker back.
	 *
	 * @var array<string,true> Keyed by flux_key().
	 */
	protected static $opening = array();

	/**
	 * Categories wp_delete_term() is deleting on this request: their meta is
	 * going with them, and a marker written now would outlive the category
	 * and close whatever new category is later given its id.
	 *
	 * @var array<string,true> Keyed by flux_key().
	 */
	protected static $deleting = array();

	/**
	 * Mark a category as a client area if it stores a client rule. The marker
	 * is what keeps it one when the rules go (see TERM_CLIENT_AREA).
	 *
	 * @param int $term_id Category term ID.
	 * @return bool Whether it carries the marker now.
	 */
	public static function mark_client_area( $term_id ) {
		$term_id = (int) $term_id;
		if ( ! $term_id || self::marker_in_flux( $term_id ) ) {
			return false;
		}
		if ( self::marker_set( $term_id ) ) {
			return true;
		}
		if ( ! self::has_client_rows( $term_id ) || ! self::is_category( $term_id ) ) {
			return false;
		}
		// An update, not an add: it adds the row when there is none, and
		// repairs a blank one, which an add with $unique would refuse to
		// replace — leaving the area unmarkable for good.
		$set = update_term_meta( $term_id, self::TERM_CLIENT_AREA, '1' );
		self::reset_restriction_cache();
		return false !== $set && ! is_wp_error( $set );
	}

	/**
	 * After a client rule is written: mark its category.
	 *
	 * @param int    $meta_id  Meta ID (unused).
	 * @param int    $term_id  Term ID.
	 * @param string $meta_key Meta key.
	 */
	public static function mark_on_rule_write( $meta_id, $term_id, $meta_key ) {
		unset( $meta_id );
		if ( in_array( (string) $meta_key, self::client_rule_keys(), true ) ) {
			self::mark_client_area( (int) $term_id );
		}
	}

	/**
	 * Before a client rule is changed or deleted (the old rows still exist):
	 * mark every category it belongs to, so removing an area's last rule
	 * leaves a client area that admits nobody, never a public category.
	 *
	 * delete_metadata() with $delete_all (how forget_user() removes a user
	 * from every category at once) passes no term id, only the meta ids.
	 *
	 * @param int|int[] $meta_ids Meta ID(s).
	 * @param int       $term_id  Term ID, or 0 for a delete across all terms.
	 * @param string    $meta_key Meta key.
	 */
	public static function mark_before_rule_change( $meta_ids, $term_id, $meta_key ) {
		global $wpdb;
		if ( ! in_array( (string) $meta_key, self::client_rule_keys(), true ) ) {
			return;
		}
		// From the meta ids, always: with $delete_all core passes whatever id
		// its caller gave but deletes the matching rows of EVERY term.
		$term_ids = (int) $term_id ? array( (int) $term_id ) : array();
		$ids      = array_values( array_filter( array_map( 'intval', (array) $meta_ids ) ) );
		if ( $ids ) {
			// The rows about to change, which no API maps back to their terms.
			$sql      = "SELECT DISTINCT term_id FROM {$wpdb->termmeta} WHERE meta_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )';
			$term_ids = array_merge( $term_ids, (array) $wpdb->get_col( $wpdb->prepare( $sql, $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a table name from $wpdb and a placeholder list built from $ids itself.
		}
		foreach ( array_unique( array_map( 'intval', $term_ids ) ) as $tid ) {
			self::mark_client_area( $tid );
		}
	}

	/**
	 * Refuse to delete the marker, except through make_public() or with its
	 * category. A plugin tidying term meta, WP-CLI, or a bug elsewhere must
	 * not be the act that opens an area.
	 *
	 * @param null|bool $check      Short-circuit value.
	 * @param int       $term_id    Term ID (0 with $delete_all).
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value Meta value.
	 * @param bool      $delete_all Whether it deletes across all terms.
	 * @return null|bool
	 */
	public static function keep_marker( $check, $term_id, $meta_key, $meta_value, $delete_all ) {
		unset( $meta_value );
		if ( null !== $check || self::TERM_CLIENT_AREA !== $meta_key ) {
			return $check;
		}
		$term_id = (int) $term_id;
		if ( ! $delete_all && $term_id && self::marker_may_go( $term_id ) ) {
			return $check;
		}
		return false;
	}

	/**
	 * The same, for a deletion by meta id (wp_delete_term() deletes this way).
	 *
	 * @param null|bool $check   Short-circuit value.
	 * @param int       $meta_id Meta ID.
	 * @return null|bool
	 */
	public static function keep_marker_by_mid( $check, $meta_id ) {
		if ( null !== $check ) {
			return $check;
		}
		$meta = get_metadata_by_mid( 'term', (int) $meta_id );
		if ( ! $meta || self::TERM_CLIENT_AREA !== $meta->meta_key || self::marker_may_go( (int) $meta->term_id ) ) {
			return $check;
		}
		return false;
	}

	/**
	 * Refuse to blank the marker: an update must keep it '1'.
	 *
	 * @param null|bool $check      Short-circuit value.
	 * @param int       $term_id    Term ID.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value New value.
	 * @param mixed     $prev_value Previous value to match.
	 * @return null|bool
	 */
	public static function keep_marker_value( $check, $term_id, $meta_key, $meta_value, $prev_value ) {
		unset( $prev_value );
		if ( null !== $check || self::TERM_CLIENT_AREA !== $meta_key || isset( self::$opening[ self::flux_key( $term_id ) ] ) ) {
			return $check;
		}
		return ( is_scalar( $meta_value ) && '1' === (string) $meta_value ) ? $check : false;
	}

	/**
	 * The same for an update by meta id, which can also RENAME the row's key:
	 * a client rule changed this way marks its category first (the update
	 * action reports the new key, so mark_before_rule_change() cannot see a
	 * rename), and the marker may be neither blanked nor renamed away.
	 *
	 * @param null|bool    $check      Short-circuit value.
	 * @param int          $meta_id    Meta ID.
	 * @param mixed        $meta_value New value.
	 * @param string|false $meta_key   New key, or false to keep it.
	 * @return null|bool
	 */
	public static function keep_marker_value_by_mid( $check, $meta_id, $meta_value, $meta_key ) {
		if ( null !== $check ) {
			return $check;
		}
		$meta = get_metadata_by_mid( 'term', (int) $meta_id );
		if ( ! $meta ) {
			return $check;
		}
		$is_one = is_scalar( $meta_value ) && '1' === (string) $meta_value;
		// Another row renamed onto the marker key must arrive as a marker.
		if ( self::TERM_CLIENT_AREA === $meta_key && self::TERM_CLIENT_AREA !== $meta->meta_key && ! $is_one ) {
			return false;
		}
		if ( in_array( (string) $meta->meta_key, self::client_rule_keys(), true ) ) {
			self::mark_client_area( (int) $meta->term_id );
			return $check;
		}
		if ( self::TERM_CLIENT_AREA !== $meta->meta_key || self::marker_may_go( (int) $meta->term_id ) ) {
			return $check;
		}
		$same_key = false === $meta_key || self::TERM_CLIENT_AREA === $meta_key;
		return ( $same_key && $is_one ) ? $check : false;
	}

	/**
	 * Refuse to ADD a marker that is not '1': a blank marker row would sit
	 * where mark_client_area() writes the real one.
	 *
	 * @param null|bool $check      Short-circuit value.
	 * @param int       $term_id    Term ID.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value Value.
	 * @param bool      $unique     Whether the key must be unique.
	 * @return null|bool
	 */
	public static function keep_marker_added( $check, $term_id, $meta_key, $meta_value, $unique ) {
		unset( $term_id, $unique );
		if ( null !== $check || self::TERM_CLIENT_AREA !== $meta_key ) {
			return $check;
		}
		return ( is_scalar( $meta_value ) && '1' === (string) $meta_value ) ? $check : false;
	}

	/**
	 * Whether a category's marker may be removed now: it is being made public
	 * or deleted, or the row belongs to no document category at all (raw SQL
	 * removed the category, or another taxonomy uses the key).
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	protected static function marker_may_go( $term_id ) {
		return self::marker_in_flux( $term_id ) || ! self::is_category( $term_id );
	}

	/**
	 * Whether a category is being made public or deleted on this request.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	protected static function marker_in_flux( $term_id ) {
		$key = self::flux_key( $term_id );
		return isset( self::$opening[ $key ] ) || isset( self::$deleting[ $key ] );
	}

	/**
	 * The key for $opening / $deleting: per network site, because term ids
	 * repeat across a network's sites and a request can switch between them.
	 *
	 * @param int $term_id Term ID.
	 * @return string
	 */
	protected static function flux_key( $term_id ) {
		return get_current_blog_id() . ':' . (int) $term_id;
	}

	/**
	 * Whether a term ID is a document category.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	protected static function is_category( $term_id ) {
		global $wpdb;
		// Straight from the table: get_term() is filterable, and a plugin that
		// hides a term from it must not thereby let its marker go.
		return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s LIMIT 1", (int) $term_id, FileDeck_Post_Type::TAX_CAT )
		);
	}

	/**
	 * pre_delete_term: the category's meta goes with it, marker included.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function note_term_deleting( $term_id ) {
		self::$deleting[ self::flux_key( $term_id ) ] = true;
	}

	/**
	 * delete_term: done.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function forget_term_deleting( $term_id ) {
		unset( self::$deleting[ self::flux_key( $term_id ) ] );
		self::reset_restriction_cache();
	}

	/**
	 * Make a client area public, on purpose: remove every client rule (named
	 * people, groups, email domains, membership plans) and the marker. The
	 * ONLY way an area stops being one short of deleting the category; the
	 * category screen's "Make this category public" (FileDeck_Clients) is its
	 * caller, and checks the nonce and capability. Roles and a password, which
	 * are not client rules, are left as they are.
	 *
	 * Its documents' files leave the vault on the category screen's own
	 * re-sync (FileDeck_Files::sync_term(), on edited_); a caller outside that
	 * screen re-syncs them itself, and until it does they stay vaulted, which
	 * is the safe way round.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool Whether the category is no longer a client area.
	 */
	public static function make_public( $term_id ) {
		$term_id = (int) $term_id;
		if ( ! $term_id || ! self::is_category( $term_id ) ) {
			return false;
		}
		$flux                   = self::flux_key( $term_id );
		self::$opening[ $flux ] = true;
		try {
			foreach ( self::client_rule_keys() as $key ) {
				delete_term_meta( $term_id, $key );
			}
			delete_term_meta( $term_id, self::TERM_CLIENT_AREA );
		} finally {
			unset( self::$opening[ $flux ] );
		}
		self::reset_restriction_cache();
		$public = ! self::is_client_area( $term_id );
		if ( $public ) {
			/**
			 * Fires after a client area was made public on purpose.
			 *
			 * @param int $term_id Category term ID.
			 */
			do_action( 'filedeck_client_area_made_public', $term_id );
		}
		return $public;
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
	 * The membership plans assigned to a category.
	 *
	 * Sanitised on the way out as well as in: a value written by an importer or
	 * by hand still has to be the documented shape before it reaches a query.
	 *
	 * @param int $term_id Category term ID.
	 * @return string[]
	 */
	public static function term_plans( $term_id ) {
		$raw = (array) get_term_meta( (int) $term_id, self::TERM_PLAN, false );
		return class_exists( 'FileDeck_Memberships' )
			? FileDeck_Memberships::sanitize_keys( $raw )
			: array();
	}

	/**
	 * The membership plans named on a document.
	 *
	 * @param int $post_id Document ID.
	 * @return string[]
	 */
	public static function doc_plans( $post_id ) {
		$raw = (array) get_post_meta( (int) $post_id, self::META_PLANS, false );
		return class_exists( 'FileDeck_Memberships' )
			? FileDeck_Memberships::sanitize_keys( $raw )
			: array();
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
	 * A user's email domain, lowercased.
	 *
	 * Read from the user record, never from anything the visitor supplies —
	 * an unverified address a visitor could edit would make this a
	 * self-service key to every domain-gated category.
	 *
	 * @param WP_User|false $user The user.
	 * @return string
	 */
	protected static function email_domain_of( $user ) {
		$mail = self::domain_email( $user );
		$at   = strrpos( $mail, '@' );
		return ( false === $at ) ? '' : strtolower( substr( $mail, $at + 1 ) );
	}

	/**
	 * The address email-domain rules go by for a user.
	 *
	 * Normally the account's own address. But a user can change that address
	 * themselves through routes that confirm nothing — WordPress's REST API, a
	 * shop's account page, other profile plugins — and if the rule simply
	 * followed it, anyone with an account could type in a client's domain and
	 * walk into that client's area. So a self-made, unconfirmed change leaves
	 * the rule on the last address that WAS trusted (track_email_change()).
	 *
	 * @param WP_User|false $user The user.
	 * @return string
	 */
	public static function domain_email( $user ) {
		if ( ! $user || empty( $user->ID ) ) {
			return '';
		}
		$pinned = (string) get_user_meta( (int) $user->ID, self::TRUSTED_EMAIL, true );
		if ( self::NO_TRUSTED_EMAIL === $pinned ) {
			return '';
		}
		if ( '' !== $pinned ) {
			return $pinned;
		}
		return isset( $user->user_email ) ? (string) $user->user_email : '';
	}

	/**
	 * TRUSTED_EMAIL value for an account that has never had a trusted address:
	 * one that signed itself up and has not shown it holds the mailbox. Not an
	 * address, so no domain rule matches it.
	 */
	const NO_TRUSTED_EMAIL = 'unconfirmed';

	/**
	 * Whether an account's address is one it gave itself and never confirmed:
	 * it changed its own address through a route that confirms nothing.
	 * Naming a client BY that address would hand their area to whoever typed
	 * it in first.
	 *
	 * @param WP_User|false $user The account.
	 * @return bool
	 */
	public static function email_self_changed( $user ) {
		if ( ! $user || empty( $user->ID ) ) {
			return false;
		}
		$pinned = (string) get_user_meta( (int) $user->ID, self::TRUSTED_EMAIL, true );
		return '' !== $pinned && self::NO_TRUSTED_EMAIL !== $pinned && 0 !== strcasecmp( $pinned, (string) $user->user_email );
	}

	/**
	 * Whether an account signed itself up and has not confirmed its address.
	 *
	 * @param WP_User|false $user The account.
	 * @return bool
	 */
	public static function email_never_confirmed( $user ) {
		return $user && ! empty( $user->ID )
			&& self::NO_TRUSTED_EMAIL === (string) get_user_meta( (int) $user->ID, self::TRUSTED_EMAIL, true );
	}

	/**
	 * Which of these accounts changed their own address and never confirmed
	 * it (email_self_changed()), for a picker that lists people by name and
	 * address. One query: only such accounts carry a pinned address.
	 *
	 * @param int[] $user_ids Accounts listed.
	 * @return int[]
	 */
	public static function self_changed_among( $user_ids ) {
		$user_ids = array_values( array_filter( array_map( 'intval', (array) $user_ids ) ) );
		if ( ! $user_ids ) {
			return array();
		}
		$pinned = get_users(
			array(
				'include'      => $user_ids,
				'meta_key'     => self::TRUSTED_EMAIL, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a handful of rows: only accounts whose address changed unconfirmed.
				'meta_compare' => 'EXISTS',
				'number'       => count( $user_ids ),
			)
		);
		$out = array();
		foreach ( $pinned as $user ) {
			if ( self::email_self_changed( $user ) ) {
				$out[] = (int) $user->ID;
			}
		}
		return $out;
	}

	/**
	 * user_register: an account that signed itself up has no trusted address
	 * until it shows it holds the mailbox.
	 *
	 * track_email_change() covers an address CHANGED without proof. The same
	 * address typed into a sign-up form that proves nothing (a shop's account
	 * creation at checkout, a membership or course form that lets the person
	 * choose a password on the spot) got in on day one: register as
	 * anyone@client.example and every area that admits @client.example opens.
	 *
	 * Trusted from the start: an account made by someone who manages users (an
	 * administrator, FileDeck's own Add client and client import), by WP-CLI,
	 * or by a route that says it verified the address
	 * (filedeck_trusted_registration: single sign-on, a form that confirms by
	 * email before it creates the account). Trusted later: when the person
	 * sets a password from an emailed link (WordPress's own registration and
	 * lost-password emails, WooCommerce's), activates a network sign-up, or a
	 * user manager ticks the box on their profile.
	 *
	 * Measured from sign-up, so accounts that already exist are not touched.
	 *
	 * @param int $user_id The new account.
	 */
	public static function track_registration( $user_id ) {
		$user_id = (int) $user_id;
		$trusted = ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'edit_users' ) || current_user_can( 'create_users' );
		/**
		 * Filter whether a new account's email address is trusted for
		 * email-domain access from the moment it is created.
		 *
		 * Return true from a sign-up route that has verified the address:
		 * single sign-on, or a form that confirms by email first.
		 *
		 * @param bool $trusted Whether it is trusted.
		 * @param int  $user_id The new account.
		 */
		if ( apply_filters( 'filedeck_trusted_registration', $trusted, $user_id ) ) {
			return;
		}
		update_user_meta( $user_id, self::TRUSTED_EMAIL, self::NO_TRUSTED_EMAIL );
	}

	/**
	 * A password set from an emailed link: the person holds the mailbox the
	 * account names. WordPress clears a pending reset key whenever the address
	 * changes, so the link that got them here went to the current one.
	 *
	 * @param WP_User|mixed $user The account.
	 */
	public static function trust_after_reset( $user ) {
		if ( $user instanceof WP_User && '' !== (string) get_user_meta( $user->ID, self::TRUSTED_EMAIL, true ) ) {
			self::trust_current_email( $user->ID );
		}
	}

	/**
	 * profile_update: decide whether an email change counts for domain rules.
	 *
	 * Trusted: a change made by someone who manages users (an administrator
	 * editing the account, WP-CLI), the owner confirming the new address
	 * through WordPress's own profile confirmation email, or a route that says
	 * it confirmed it (filedeck_trusted_email_change — the client portal's
	 * confirmation link). Anything else is the owner typing a new address with
	 * nothing to prove they hold it: the rule stays on the previous one.
	 *
	 * Measured from the change itself, so nothing needs back-filling: an
	 * account that has never changed address has no pin and is read as it is.
	 *
	 * @param int     $user_id       User.
	 * @param WP_User $old_user_data The account before the update.
	 */
	public static function track_email_change( $user_id, $old_user_data ) {
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );
		$old     = $old_user_data instanceof WP_User || is_object( $old_user_data ) ? (string) $old_user_data->user_email : '';
		if ( ! $user || '' === $old || 0 === strcasecmp( $old, (string) $user->user_email ) ) {
			return;
		}
		if ( self::email_change_trusted( $user_id, (string) $user->user_email ) ) {
			delete_user_meta( $user_id, self::TRUSTED_EMAIL );
		} elseif ( '' === (string) get_user_meta( $user_id, self::TRUSTED_EMAIL, true ) ) {
			// Pin the last trusted address. Already pinned: it stays pinned.
			update_user_meta( $user_id, self::TRUSTED_EMAIL, $old );
		}
		self::reset_restriction_cache();
	}

	/**
	 * Whether an email change came through a route that vouches for it.
	 *
	 * @param int    $user_id   Whose address changed.
	 * @param string $new_email The new address.
	 * @return bool
	 */
	protected static function email_change_trusted( $user_id, $new_email ) {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		$actor = get_current_user_id();
		// Someone who manages users set it (on another account, or on their
		// own: a user manager can see everything anyway).
		if ( $actor && user_can( $actor, 'edit_users' ) ) {
			return true;
		}
		// WordPress's own confirmation: the link in its "confirm your new
		// email" message applies the change on the owner's profile screen.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the hash IS the proof; compared to what WordPress stored.
		if ( $actor === $user_id && is_admin() && ! empty( $_GET['newuseremail'] ) ) {
			$pending = get_user_meta( $user_id, '_new_email', true );
			$given   = sanitize_text_field( wp_unslash( $_GET['newuseremail'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
			if ( is_array( $pending ) && ! empty( $pending['hash'] ) && hash_equals( (string) $pending['hash'], $given )
				&& 0 === strcasecmp( trim( (string) $pending['newemail'] ), $new_email ) ) {
				return true;
			}
		}
		/**
		 * Filter whether an email change is trusted for email-domain access.
		 *
		 * Return true only from a route that has confirmed the person holds the
		 * new address (FileDeck's client portal does, from its confirmation
		 * link).
		 *
		 * @param bool   $trusted   Default false.
		 * @param int    $user_id   Whose address changed.
		 * @param string $new_email The new address.
		 */
		return (bool) apply_filters( 'filedeck_trusted_email_change', false, (int) $user_id, (string) $new_email );
	}

	/**
	 * Stop pinning: domain rules go by the account's current address again.
	 *
	 * @param int $user_id User.
	 */
	public static function trust_current_email( $user_id ) {
		delete_user_meta( (int) $user_id, self::TRUSTED_EMAIL );
		self::reset_restriction_cache();
	}

	/**
	 * On another user's profile screen: say when domain rules are still using
	 * an older address, and let a user manager accept the new one.
	 *
	 * @param WP_User $user The user being edited.
	 */
	public static function trusted_email_field( $user ) {
		if ( ! $user instanceof WP_User || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$pinned = (string) get_user_meta( $user->ID, self::TRUSTED_EMAIL, true );
		if ( '' === $pinned || 0 === strcasecmp( $pinned, (string) $user->user_email ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'FileDeck domain access', 'filedeck' ); ?></h2>
		<table class="form-table" role="presentation"><tr><td>
			<p>
				<?php
				if ( self::NO_TRUSTED_EMAIL === $pinned ) {
					echo esc_html(
						sprintf(
							/* translators: %s: the account's email address */
							__( 'This person signed up themselves and has not confirmed that %s is theirs, so email-domain access rules do not apply to them yet. They are trusted once they set a password from an emailed link, or when you tick the box below.', 'filedeck' ),
							$user->user_email
						)
					);
				} else {
					echo esc_html(
						sprintf(
							/* translators: 1: the address domain rules use, 2: the account's current address */
							__( 'Email-domain access rules use %1$s for this person. They changed their address to %2$s themselves without confirming it, so that address is not trusted for domain access yet.', 'filedeck' ),
							$pinned,
							$user->user_email
						)
					);
				}
				?>
			</p>
			<label><input type="checkbox" name="filedeck_trust_email" value="1" />
				<?php
				/* translators: %s: email address */
				echo esc_html( sprintf( __( 'Trust %s for domain access', 'filedeck' ), $user->user_email ) );
				?>
			</label>
		</td></tr></table>
		<?php
	}

	/**
	 * Save the checkbox above. user-edit.php has already checked its own
	 * update-user nonce before firing this.
	 *
	 * @param int $user_id User being saved.
	 */
	public static function save_trusted_email_field( $user_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by user-edit.php (update-user_{id}) before this action runs.
		if ( ! empty( $_POST['filedeck_trust_email'] ) && current_user_can( 'edit_user', (int) $user_id ) && current_user_can( 'edit_users' ) ) {
			self::trust_current_email( (int) $user_id );
		}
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
					// Every category rule restricted_category_ids() excludes on:
					// roles, password, and a client area (the marker, named
					// people, groups, email domains, membership plans).
					if ( get_term_meta( $term_id, self::TERM_ROLES, true )
						|| get_term_meta( $term_id, self::TERM_PASSWORD, true )
						|| self::is_client_area( $term_id ) ) {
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

	/**
	 * Password form for a locked category, in place of the library that asked.
	 *
	 * @param WP_Term    $term Category.
	 * @param array|null $look The library's display args, so it keeps that library's look.
	 * @return string
	 */
	public static function unlock_form( $term, $look = null ) {
		ob_start();
		?>
		<form method="post" class="fdk-unlock-form"<?php echo FileDeck_Render::surface_attrs( $look ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built + escaped in surface_attrs(). ?>>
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
