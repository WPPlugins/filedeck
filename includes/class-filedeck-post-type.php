<?php
/**
 * Registers the filedeck_document post type, taxonomies, and meta.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Post type, taxonomy, and meta registration.
 */
class FileDeck_Post_Type {

	const POST_TYPE = 'filedeck_document';
	const TAX_CAT   = 'filedeck_category';
	const TAX_TAG   = 'filedeck_tag';

	/**
	 * Term meta holding a category's manual position in the Folders layout.
	 * Absent = unordered: those folders follow the numbered ones
	 * alphabetically. Written by the category-screen field (FileDeck_Admin),
	 * read by FileDeck_Render::render_folders().
	 */
	const FOLDER_ORDER_META = '_filedeck_folder_order';

	/**
	 * A document's reference number: a part number, document code, form
	 * number. Free core; searchable; a column. Manufacturers were putting
	 * "DOC-0208" and "ISMD80D 075 DQAK" into titles for want of this field.
	 */
	const REFERENCE_META = '_filedeck_reference';

	/**
	 * Who last wrote a document's external link: a user ID, or 0 when nobody
	 * was signed in (an import in WP-cron, WP-CLI without --user). The link
	 * is theirs, not necessarily the post author's: anyone who may edit the
	 * document can change it. Pro's attach-local asks this user's rights.
	 */
	const LINK_WRITER_META = '_filedeck_external_url_by';

	/**
	 * Meta key holding the per-document search blob: the same fields the
	 * inline client-side index matches (title, excerpt, category/tag names,
	 * filename, type), accent-folded and lowercased. Server-mode search
	 * (filedeck/v1/library) LIKE-matches against it so past-threshold libraries
	 * search identically to small ones.
	 */
	const SEARCH_BLOB_META = '_filedeck_search';

	/**
	 * A document's supporting files (Pro): a list of
	 * [ 'file_id' => attachment ID, 'label' => string ], in display order.
	 * They share the document's one access rule; every place that treats a
	 * document's archived versions as its files treats these the same way.
	 */
	const EXTRA_FILES_META = '_filedeck_extra_files';

	/**
	 * Most supporting files one document may carry.
	 */
	const MAX_EXTRA_FILES = 10;

	const SEARCH_BLOB_CRON   = 'filedeck_build_search_blobs';
	const SEARCH_BLOB_OPTION = 'filedeck_search_blobs_built';

	/**
	 * Targeted-rebuild queue: document IDs whose blob is stale but still
	 * present, refreshed in batches. Non-autoloaded.
	 */
	const BLOB_QUEUE_OPTION = 'filedeck_search_blob_queue';
	const BLOB_QUEUE_CRON   = 'filedeck_requeue_search_blobs';

	/**
	 * Queue ceiling. Past this the affected set is most of the library anyway,
	 * so the whole-library rebuild is both simpler and no slower.
	 */
	const BLOB_QUEUE_MAX = 20000;

	/**
	 * Pre-edit term names, captured on edit_terms so edited_{taxonomy} can tell
	 * an actual rename from any other term save.
	 *
	 * @var array<int,string>
	 */
	protected static $term_names_before = array();

	/**
	 * Terms already invalidated this request. FileDeck_Clients rewrites its
	 * assignment meta one add_term_meta() call per user, so without this a
	 * ten-client category would run ten identical term scans and ten identical
	 * delete loops on a single save.
	 *
	 * @var array<int,bool>
	 */
	protected static $terms_invalidated = array();

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'capture_file_meta' ), 20, 1 );

		// Search blob upkeep: after file meta is captured (priority 20), on
		// term (re)assignment, on file-meta changes outside save_post (version
		// restores), and a batched backfill for pre-existing libraries.
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'update_search_blob' ), 30, 1 );
		add_action( 'set_object_terms', array( __CLASS__, 'blob_on_terms_change' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'blob_on_meta_change' ), 10, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'blob_on_meta_change' ), 10, 3 );
		// Every way a link is written (the editor, imports, the cloud picker,
		// a plugin's own update_post_meta()) goes through these.
		add_action( 'added_post_meta', array( __CLASS__, 'record_link_writer' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'record_link_writer' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'forget_link_writer' ), 10, 3 );
		add_action( self::SEARCH_BLOB_CRON, array( __CLASS__, 'build_search_blobs_batch' ) );

		add_action( self::BLOB_QUEUE_CRON, array( __CLASS__, 'process_blob_queue' ) );

		// Term changes that make member documents' blobs stale. These used to
		// share one handler that deleted EVERY blob on the site and rebuilt from
		// scratch at 200 documents per 30s — so on a large library any category
		// save left server-mode search returning nothing for hours. Worse, the
		// trigger was edited_{taxonomy}, which fires on every term save from the
		// admin screen: setting a category's access rules (which changes no term
		// name at all) wiped the whole index.
		//
		// The two cases are now separated, because they are not the same problem:
		//
		//   Rename / delete — cosmetic. Only that term's documents are affected,
		//   and a stale blob merely matches an old name. Queued and refreshed IN
		//   PLACE, so search keeps working throughout.
		//
		//   Access-rule change — a document's excerpt, tags and filename may no
		//   longer belong in a searchable blob at all. That IS fail-closed, so
		//   those blobs are dropped immediately — but only for the one term's
		//   documents, not the entire site.
		//
		// The pre-edit name comes from 'edit_terms', NOT 'edit_{taxonomy}': the
		// latter fires AFTER wp_update_term has already written the new name, and
		// only before clean_term_cache — so reading the "old" name there works
		// purely by virtue of a warm cache. On a cache miss it returns the NEW
		// name, the rename compares equal to itself, and the blob silently keeps
		// the old category name forever.
		add_action( 'edit_terms', array( __CLASS__, 'capture_term_name' ), 10, 2 );
		foreach ( array( self::TAX_CAT, self::TAX_TAG ) as $tax ) {
			add_action( 'edited_' . $tax, array( __CLASS__, 'blob_on_term_edit' ), 10, 1 );
			add_action( 'delete_' . $tax, array( __CLASS__, 'blob_on_term_delete' ), 10, 4 );
		}

		// Restriction meta is written by the premium access/clients UIs, by
		// importers and by CLI. Hooking the meta itself rather than any one
		// writer means none of them can forget to invalidate.
		add_action( 'added_term_meta', array( __CLASS__, 'blob_on_term_meta_change' ), 10, 3 );
		add_action( 'updated_term_meta', array( __CLASS__, 'blob_on_term_meta_change' ), 10, 3 );
		add_action( 'deleted_term_meta', array( __CLASS__, 'blob_on_term_meta_change' ), 10, 3 );

		// FileDeck's private records (leads, transmittals, groups) on a request where
		// their post type is not registered: see map_unregistered_record().
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_unregistered_record' ), 10, 4 );
	}

	/**
	 * FileDeck's private record types (rows that hold visitors' names and
	 * email addresses, a contractual register, or a group of users that
	 * grants access) and the capability each needs when its module is not
	 * there to say. Format requests are free core and always registered with
	 * their own, filterable, capability.
	 */
	const RECORD_TYPES = array(
		'filedeck_lead'        => 'manage_options',
		'filedeck_transmittal' => 'manage_options',
		'filedeck_format_req'  => 'manage_options',
		'filedeck_group'       => 'list_users',
	);

	/**
	 * register_post_type() 'capabilities' for a private record type: every
	 * primitive and meta capability is the one capability its own screen and
	 * export require. Registered with 'map_meta_cap' => false, so edit_post,
	 * read_post and delete_post map straight to it.
	 *
	 * 'capability_type' => 'post' let an Editor reach these rows over
	 * XML-RPC (wp.getPosts checks the type's edit_posts, then edit_post per
	 * row, and never looks at show_ui): every lead's and format requester's
	 * email address, and edit or delete on the transmittal register.
	 *
	 * @param string $capability The capability.
	 * @return string[]
	 */
	public static function record_capabilities( $capability ) {
		return array_fill_keys(
			array(
				'edit_post',
				'read_post',
				'delete_post',
				'edit_posts',
				'edit_others_posts',
				'edit_private_posts',
				'edit_published_posts',
				'delete_posts',
				'delete_others_posts',
				'delete_private_posts',
				'delete_published_posts',
				'publish_posts',
				'read_private_posts',
				'read',
				'create_posts',
			),
			(string) $capability
		);
	}

	/**
	 * map_meta_cap: a private record whose post type is not registered on this
	 * request needs its module's capability all the same.
	 *
	 * Core answers edit_post, read_post and delete_post on a post of an
	 * unregistered type with edit_others_posts, which every Editor holds. The
	 * transmittal type is registered only in wp-admin (its module is
	 * admin-only), leads and groups only while the licence is active, and
	 * none of them after a downgrade to the free build, so on XML-RPC an
	 * Editor could read or delete these rows by id although the registered
	 * type refuses them (deleting a group revokes what its members were
	 * given: free core still honours group grants).
	 *
	 * @param string[] $caps    Primitive capabilities core mapped to.
	 * @param string   $cap     Capability asked.
	 * @param int      $user_id User.
	 * @param array    $args    The post first.
	 * @return string[]
	 */
	public static function map_unregistered_record( $caps, $cap, $user_id, $args ) {
		if ( empty( $args[0] ) || ! in_array( $cap, array( 'edit_post', 'read_post', 'delete_post', 'publish_post' ), true ) ) {
			return $caps;
		}
		$type = get_post_type( (int) $args[0] );
		if ( ! $type || ! isset( self::RECORD_TYPES[ $type ] ) || post_type_exists( $type ) ) {
			return $caps;
		}
		return array( self::RECORD_TYPES[ $type ] );
	}

	/**
	 * Remember a term's name before an edit, so blob_on_term_edit() can tell a
	 * real rename from a save that changed something else (access rules,
	 * description, parent) and needs no blob work at all.
	 *
	 * Fires on 'edit_terms', which runs before the row is written — so this
	 * reads the genuine pre-edit name from the database rather than depending
	 * on the term cache still holding it.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy ('edit_terms' is global, so filter here).
	 */
	public static function capture_term_name( $term_id, $taxonomy = '' ) {
		if ( ! in_array( (string) $taxonomy, array( self::TAX_CAT, self::TAX_TAG ), true ) ) {
			return;
		}
		$term = get_term( (int) $term_id, (string) $taxonomy );
		if ( $term && ! is_wp_error( $term ) ) {
			self::$term_names_before[ (int) $term_id ] = (string) $term->name;
		}
	}

	/**
	 * A term was saved: refresh its documents' blobs only if the NAME changed
	 * (the blob embeds term names, nothing else about a term).
	 *
	 * @param int $term_id Term ID.
	 */
	public static function blob_on_term_edit( $term_id ) {
		$term_id = (int) $term_id;
		$term    = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}
		$before = isset( self::$term_names_before[ $term_id ] ) ? self::$term_names_before[ $term_id ] : null;
		unset( self::$term_names_before[ $term_id ] );

		// No captured name means we never saw edit_{taxonomy} (a programmatic
		// path); fall back to refreshing rather than silently skipping.
		if ( null !== $before && $before === (string) $term->name ) {
			return;
		}
		self::queue_blob_rebuild( self::term_document_ids( $term_id, $term->taxonomy ) );
	}

	/**
	 * A term was deleted: its name is still sitting in the blobs of documents
	 * that were in it, where it would keep producing false matches. Membership
	 * is already gone by now, which is why WordPress hands us the object IDs.
	 *
	 * @param int    $term         Term ID.
	 * @param int    $tt_id        Term taxonomy ID (unused).
	 * @param mixed  $deleted_term The deleted term object (unused).
	 * @param array  $object_ids   Objects that were assigned to the term.
	 */
	public static function blob_on_term_delete( $term, $tt_id, $deleted_term, $object_ids = array() ) {
		unset( $term, $tt_id, $deleted_term );
		self::queue_blob_rebuild( (array) $object_ids );
	}

	/**
	 * A category's access rules changed. Whether a document's excerpt, tags and
	 * filename may appear in a searchable blob at all depends on this, so the
	 * affected blobs are dropped NOW (fail-closed) and rebuilt after — a stale
	 * blob would let a restricted document be matched by its own filename.
	 *
	 * @param mixed  $meta_id  Meta ID(s) — unused; an array on delete.
	 * @param int    $term_id  Term ID.
	 * @param string $meta_key Meta key.
	 */
	public static function blob_on_term_meta_change( $meta_id, $term_id, $meta_key ) {
		unset( $meta_id );
		if ( ! class_exists( 'FileDeck_Access' ) ) {
			return;
		}
		$watched = array( FileDeck_Access::TERM_ROLES, FileDeck_Access::TERM_PASSWORD, FileDeck_Access::TERM_USER, FileDeck_Access::TERM_DOMAIN, FileDeck_Access::TERM_GROUP, FileDeck_Access::TERM_PLAN, FileDeck_Access::TERM_CLIENT_AREA );
		if ( ! in_array( (string) $meta_key, $watched, true ) ) {
			return;
		}

		$term_id = (int) $term_id;
		if ( isset( self::$terms_invalidated[ $term_id ] ) ) {
			return;
		}
		self::$terms_invalidated[ $term_id ] = true;

		$ids = self::term_document_ids( $term_id, self::TAX_CAT );
		if ( ! $ids ) {
			return;
		}
		foreach ( $ids as $id ) {
			delete_post_meta( (int) $id, self::SEARCH_BLOB_META );
		}
		self::queue_blob_rebuild( $ids );
	}

	/**
	 * Document IDs assigned to a term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	protected static function term_document_ids( $term_id, $taxonomy ) {
		$ids = get_objects_in_term( (int) $term_id, (string) $taxonomy );
		return is_wp_error( $ids ) ? array() : array_map( 'intval', (array) $ids );
	}

	/**
	 * Add documents to the targeted rebuild queue.
	 *
	 * Blobs are NOT deleted here — the queued documents keep their existing
	 * (briefly stale) blob until refreshed, so search stays usable. Callers
	 * that need fail-closed behaviour delete first, then queue.
	 *
	 * @param int[] $post_ids Document IDs.
	 */
	public static function queue_blob_rebuild( $post_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $post_ids ) ) ) );
		if ( ! $ids ) {
			return;
		}

		$queue = (array) get_option( self::BLOB_QUEUE_OPTION, array() );
		$queue = array_values( array_unique( array_merge( array_map( 'intval', $queue ), $ids ) ) );

		if ( count( $queue ) > self::BLOB_QUEUE_MAX ) {
			// More documents than the queue is worth carrying — at this size the
			// affected set is most of the library, so the whole-library path is
			// no slower and needs no bookkeeping.
			delete_option( self::BLOB_QUEUE_OPTION );
			self::rebuild_all_blobs();
			return;
		}

		update_option( self::BLOB_QUEUE_OPTION, $queue, false );
		if ( ! wp_next_scheduled( self::BLOB_QUEUE_CRON ) ) {
			wp_schedule_single_event( time() + 10, self::BLOB_QUEUE_CRON );
		}
	}

	/**
	 * Cron: refresh one batch of queued blobs, rescheduling until the queue is
	 * empty.
	 */
	public static function process_blob_queue() {
		$queue = (array) get_option( self::BLOB_QUEUE_OPTION, array() );
		if ( ! $queue ) {
			delete_option( self::BLOB_QUEUE_OPTION );
			return;
		}

		$batch = array_splice( $queue, 0, 200 );
		foreach ( $batch as $post_id ) {
			self::update_search_blob( (int) $post_id );
		}

		if ( $queue ) {
			update_option( self::BLOB_QUEUE_OPTION, array_values( $queue ), false );
			wp_schedule_single_event( time() + 15, self::BLOB_QUEUE_CRON );
		} else {
			delete_option( self::BLOB_QUEUE_OPTION );
		}
	}

	/**
	 * Rebuild one document's search blob.
	 *
	 * @param int $post_id Document ID.
	 */
	public static function update_search_blob( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'auto-draft' === $post->post_status ) {
			return;
		}

		$cats  = get_the_terms( $post, self::TAX_CAT );
		$parts = array(
			get_the_title( $post ),
			// Public like the title — it identifies the document.
			(string) get_post_meta( $post->ID, self::REFERENCE_META, true ),
			( $cats && ! is_wp_error( $cats ) ) ? implode( ' ', wp_list_pluck( $cats, 'name' ) ) : '',
			(string) get_post_meta( $post->ID, '_filedeck_file_type', true ),
		);

		// Access-aware, matching the inline index: a restricted document's
		// excerpt/tags/filename are blanked in row markup and must not be
		// discoverable through search hits either. (If a category later becomes
		// restricted, the term hooks above schedule a full rebuild.)
		$restricted = class_exists( 'FileDeck_Access' ) && FileDeck_Access::is_restricted( $post->ID );
		if ( ! $restricted ) {
			$tags    = get_the_terms( $post, self::TAX_TAG );
			$file_id = (int) get_post_meta( $post->ID, '_filedeck_file_id', true );
			$parts[] = get_the_excerpt( $post );
			$parts[] = ( $tags && ! is_wp_error( $tags ) ) ? implode( ' ', wp_list_pluck( $tags, 'name' ) ) : '';
			// Display name, not the raw basename: a vaulted file (view-only docs
			// are vaulted without being restricted) is stored under a random
			// prefix, and the blob must match what the inline index matches.
			$parts[] = $file_id
				? ( class_exists( 'FileDeck_Files' )
					? FileDeck_Files::display_filename( $file_id )
					: wp_basename( (string) get_attached_file( $file_id ) ) )
				: '';
		}

		/**
		 * Extra search-blob parts (Pro custom-field values). Given the restriction
		 * state so the fields builder can fold a searchable field's value in only
		 * when the document's other body text is — parity with excerpt/tags above.
		 *
		 * @param string[] $parts      Blob parts collected so far.
		 * @param WP_Post  $post       Document.
		 * @param bool     $restricted Whether the document is access-restricted.
		 */
		$parts = apply_filters( 'filedeck_search_blob_parts', $parts, $post, $restricted );

		$blob = strtolower( remove_accents( wp_strip_all_tags( implode( ' ', array_filter( $parts ) ) ) ) );
		update_post_meta( $post->ID, self::SEARCH_BLOB_META, $blob );
	}

	/**
	 * Rebuild the blob when a document's terms change outside save_post
	 * (quick edit, bulk re-categorize).
	 *
	 * @param int    $object_id Post ID.
	 * @param array  $terms     Terms (unused).
	 * @param array  $tt_ids    Term taxonomy IDs (unused).
	 * @param string $taxonomy  Taxonomy.
	 */
	public static function blob_on_terms_change( $object_id, $terms, $tt_ids, $taxonomy ) {
		unset( $terms, $tt_ids );
		if ( in_array( $taxonomy, array( self::TAX_CAT, self::TAX_TAG ), true ) ) {
			self::update_search_blob( (int) $object_id );
		}
	}

	/**
	 * Rebuild the blob when file meta changes outside save_post (version
	 * restore swapping _filedeck_file_id, imports setting type).
	 *
	 * @param int    $meta_id  Meta row ID (unused).
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public static function blob_on_meta_change( $meta_id, $post_id, $meta_key ) {
		unset( $meta_id );
		if ( in_array( $meta_key, array( '_filedeck_file_id', '_filedeck_file_type', '_filedeck_visibility', self::REFERENCE_META ), true ) ) {
			self::update_search_blob( (int) $post_id );
		}
	}

	/**
	 * Drop every blob and rebuild the lot in the background.
	 *
	 * The blunt instrument, and no longer the default: it leaves server-mode
	 * search returning nothing until the batch catches up (200 documents per
	 * 30s), which on a large library is hours. Reserved for the case where the
	 * targeted queue would be larger than the library is worth tracking, plus
	 * anything that genuinely invalidates everything.
	 */
	public static function rebuild_all_blobs() {
		delete_metadata( 'post', 0, self::SEARCH_BLOB_META, '', true );
		delete_option( self::SEARCH_BLOB_OPTION );
		delete_option( self::BLOB_QUEUE_OPTION );
		self::ensure_search_blobs();
	}

	/**
	 * Back-compat alias for the pre-2.19.2 name.
	 *
	 * @deprecated Use rebuild_all_blobs(), or queue_blob_rebuild() for the
	 *             targeted path that keeps search working.
	 */
	public static function schedule_blob_rebuild() {
		self::rebuild_all_blobs();
	}

	/**
	 * Make sure blobs exist (or are being built). Cheap option check — called
	 * whenever a library render engages server mode.
	 */
	public static function ensure_search_blobs() {
		if ( get_option( self::SEARCH_BLOB_OPTION ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::SEARCH_BLOB_CRON ) ) {
			wp_schedule_single_event( time() + 10, self::SEARCH_BLOB_CRON );
		}
	}

	/**
	 * Cron: build blobs for documents that lack one, 200 per run, rescheduling
	 * itself until done — the batched pattern, never a request-time loop over
	 * the whole library.
	 */
	public static function build_search_blobs_batch() {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- NOT EXISTS is the backfill cursor.
					array(
						'key'     => self::SEARCH_BLOB_META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			self::update_search_blob( (int) $id );
		}

		if ( count( $ids ) === 200 ) {
			wp_schedule_single_event( time() + 30, self::SEARCH_BLOB_CRON );
		} else {
			update_option( self::SEARCH_BLOB_OPTION, 1, false );
		}
	}

	/**
	 * Remember who wrote a document's external link (LINK_WRITER_META).
	 * Fires only when the link's value actually changes: saving it unchanged
	 * leaves the record as it was.
	 *
	 * @param int    $meta_id  Meta row ID.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public static function record_link_writer( $meta_id, $post_id, $meta_key ) {
		if ( '_filedeck_external_url' !== $meta_key || self::POST_TYPE !== get_post_type( (int) $post_id ) ) {
			return;
		}
		update_post_meta( (int) $post_id, self::LINK_WRITER_META, (int) get_current_user_id() );
	}

	/**
	 * A document with no link has no link writer.
	 *
	 * @param int[]  $meta_ids Meta row IDs.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public static function forget_link_writer( $meta_ids, $post_id, $meta_key ) {
		if ( '_filedeck_external_url' === $meta_key ) {
			delete_post_meta( (int) $post_id, self::LINK_WRITER_META );
		}
	}

	/**
	 * Register CPT, taxonomies, and post meta.
	 */
	public static function register() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Documents', 'filedeck' ),
					'singular_name' => __( 'Document', 'filedeck' ),
					'add_new_item'  => __( 'Add New Document', 'filedeck' ),
					'edit_item'     => __( 'Edit Document', 'filedeck' ),
					'search_items'  => __( 'Search Documents', 'filedeck' ),
				),
				'public'       => true,
				'has_archive'  => false,
				'menu_icon'    => 'dashicons-media-document',
				'menu_position' => 21,
				// 'revisions': a document's description is ordinary editorial
				// content and was being overwritten with no way back — WordPress
				// gives posts and pages revision history by default and there
				// was never a reason for documents to be the exception.
				//
				// 'page-attributes': this is what draws the Order box. Settings
				// has offered "Custom order" as a sort since it shipped, and the
				// query honours menu_order, but with no way to SET it every
				// document sat at 0 — so choosing that sort did nothing at all.
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author', 'revisions', 'page-attributes' ),
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'document' ),
			)
		);

		register_taxonomy(
			self::TAX_CAT,
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Document Categories', 'filedeck' ),
					'singular_name' => __( 'Document Category', 'filedeck' ),
				),
				'hierarchical' => true,
				'show_in_rest' => true,
				'show_admin_column' => true,
				'rewrite'      => array( 'slug' => 'document-category' ),
			)
		);

		register_taxonomy(
			self::TAX_TAG,
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Document Tags', 'filedeck' ),
					'singular_name' => __( 'Document Tag', 'filedeck' ),
				),
				'hierarchical' => false,
				'show_in_rest' => true,
				'show_admin_column' => true,
				'rewrite'      => array( 'slug' => 'document-tag' ),
			)
		);

		// Nothing but FileDeck's own save paths writes these keys: the metabox
		// (nonce, edit_post on the document AND on the attachment picked), the
		// uploaders, the importers. They call update_post_meta() directly, which
		// never consults this. What does consult it is the generic meta API that
		// maps add_post_meta / edit_post_meta onto an auth callback — XML-RPC's
		// custom_fields above all, which has no is_protected_meta() check of its
		// own. When this returned current_user_can( 'edit_posts' ), any author
		// could set _filedeck_file_id on their own document to ANY attachment
		// over XML-RPC, skipping the attachment check the metabox makes, and
		// download another document's protected file through it. Refuse them
		// all; the underscore keys stay protected, as core would have them.
		$meta_auth = '__return_false';

		register_post_meta(
			self::POST_TYPE,
			'_filedeck_file_id',
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'absint',
				'auth_callback'     => $meta_auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			'_filedeck_external_url',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'esc_url_raw',
				'auth_callback'     => $meta_auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			'_filedeck_file_size',
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'absint',
				'auth_callback'     => $meta_auth,
			)
		);
		// Per-document user assignment: MULTIPLE rows, one int user ID each —
		// single => false is load-bearing, the enforcement query matches a row
		// per user rather than parsing a serialized array.
		register_post_meta(
			self::POST_TYPE,
			FileDeck_Access::META_USERS,
			array(
				'type'              => 'integer',
				'single'            => false,
				'show_in_rest'      => false,
				'sanitize_callback' => 'absint',
				'auth_callback'     => $meta_auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			'_filedeck_file_type',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $meta_auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			self::REFERENCE_META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $meta_auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			'_filedeck_downloads',
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'absint',
				'auth_callback'     => $meta_auth,
			)
		);
	}

	/**
	 * Auto-capture file size and type from the attached file on save.
	 *
	 * @param int $post_id Document ID.
	 */
	public static function capture_file_meta( $post_id ) {
		$file_id = (int) get_post_meta( $post_id, '_filedeck_file_id', true );

		if ( ! $file_id ) {
			delete_post_meta( $post_id, '_filedeck_file_size' );
			delete_post_meta( $post_id, '_filedeck_file_type' );
			return;
		}

		$path = get_attached_file( $file_id );

		if ( $path && file_exists( $path ) ) {
			update_post_meta( $post_id, '_filedeck_file_size', (int) filesize( $path ) );
			update_post_meta( $post_id, '_filedeck_file_type', strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) );
		}
	}

	/**
	 * A short, human-readable file-type label from whatever is stored.
	 *
	 * The normal save path stores a file extension (e.g. "pdf"), but an import
	 * could store a MIME type; rather than show a customer a giant uppercased
	 * "APPLICATION/VND.OPENXMLFORMATS-…" cell, map known MIMEs back to their
	 * extension and cap length as a backstop.
	 *
	 * @param string $stored Stored type (extension or MIME).
	 * @return string Uppercased short label, or '—' when empty.
	 */
	public static function type_label( $stored ) {
		$ext = self::type_ext( $stored );
		if ( '' === $ext ) {
			return '—';
		}
		return strtoupper( substr( $ext, 0, 8 ) );
	}

	/**
	 * The lower-case extension a stored file type stands for: the stored value
	 * itself when it is an extension (the normal save path), the extension of
	 * a MIME type an import stored instead, and for a MIME WordPress does not
	 * know, its subtype stripped to letters and digits. '' when nothing is
	 * stored.
	 *
	 * @param string $stored Stored type (extension or MIME).
	 * @return string
	 */
	public static function type_ext( $stored ) {
		$stored = strtolower( trim( (string) $stored ) );
		if ( '' === $stored || false === strpos( $stored, '/' ) ) {
			return $stored;
		}
		// Looks like a MIME type ("type/subtype") — resolve to an extension.
		foreach ( wp_get_mime_types() as $pattern => $mime ) {
			if ( strtolower( $mime ) === $stored ) {
				return (string) strtok( $pattern, '|' ); // First extension for this MIME.
			}
		}
		// Unknown MIME: fall back to the subtype, trimmed.
		$sub = preg_replace( '/[^a-z0-9]+/', '', substr( $stored, strrpos( $stored, '/' ) + 1 ) );
		return $sub ? $sub : $stored;
	}

	/**
	 * File-type families, as a visitor names them: "the Word documents", not
	 * "the .docx and the .odt". Display order, each with its label and the
	 * extensions it covers.
	 *
	 * THE mapping from extension to kind of file. The library's type filter
	 * sorts documents by it and the Pro download icons draw from it (ext_key()
	 * in the Pro icons module), so a file never wears a Word icon in its row
	 * and then turns up under "Other" in the filter above. Two more families
	 * have no extensions and are not listed here: `link` (an external link
	 * with no file type) and `other` (anything no family claims). See
	 * type_family().
	 *
	 * @return array<string,array{label:string,exts:string[]}>
	 */
	public static function type_families() {
		$families = array(
			'pdf'        => array(
				'label' => __( 'PDF', 'filedeck' ),
				'exts'  => array( 'pdf' ),
			),
			'word'       => array(
				/* translators: a file-type filter option: Microsoft Word (and compatible) documents. */
				'label' => __( 'Word', 'filedeck' ),
				'exts'  => array( 'doc', 'docx', 'docm', 'dot', 'dotx', 'odt', 'rtf', 'pages' ),
			),
			'excel'      => array(
				/* translators: a file-type filter option: Microsoft Excel (and compatible) spreadsheets. */
				'label' => __( 'Excel', 'filedeck' ),
				'exts'  => array( 'xls', 'xlsx', 'xlsm', 'xlsb', 'csv', 'tsv', 'ods', 'numbers' ),
			),
			'powerpoint' => array(
				/* translators: a file-type filter option: Microsoft PowerPoint (and compatible) presentations. */
				'label' => __( 'PowerPoint', 'filedeck' ),
				'exts'  => array( 'ppt', 'pptx', 'pptm', 'pps', 'ppsx', 'odp', 'key' ),
			),
			'image'      => array(
				/* translators: a file-type filter option. */
				'label' => __( 'Image', 'filedeck' ),
				'exts'  => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff', 'heic', 'avif' ),
			),
			'audio'      => array(
				/* translators: a file-type filter option. */
				'label' => __( 'Audio', 'filedeck' ),
				'exts'  => array( 'mp3', 'wav', 'ogg', 'oga', 'm4a', 'aac', 'flac', 'wma' ),
			),
			'video'      => array(
				/* translators: a file-type filter option. */
				'label' => __( 'Video', 'filedeck' ),
				'exts'  => array( 'mp4', 'm4v', 'mov', 'webm', 'avi', 'mkv', 'wmv', 'ogv', 'mpg', 'mpeg' ),
			),
			'archive'    => array(
				/* translators: a file-type filter option: ZIP and other compressed archives. */
				'label' => __( 'Archive', 'filedeck' ),
				'exts'  => array( 'zip', 'rar', '7z', 'tar', 'gz', 'bz2' ),
			),
			'text'       => array(
				/* translators: a file-type filter option: plain-text files. */
				'label' => __( 'Text', 'filedeck' ),
				'exts'  => array( 'txt', 'md' ),
			),
		);

		/**
		 * Filter the file-type families: relabel one, add an extension to it,
		 * or add a family of your own. Keys are what the type filter puts in
		 * the URL (filedeck_type=pdf,word), so keep them short and stable;
		 * `link` and `other` are reserved.
		 *
		 * @param array $families key => { label, exts[] }, in display order.
		 */
		$families = (array) apply_filters( 'filedeck_type_families', $families );
		unset( $families['link'], $families['other'] );
		return $families;
	}

	/**
	 * The family a document's file belongs to (see type_families()).
	 *
	 * A document with no stored type is a `link` when all it has is an
	 * external URL — a web page or a video link, which no extension describes
	 * — and `other` otherwise. A stored type no family claims is `other` too.
	 *
	 * @param string $stored   Stored type (extension or MIME).
	 * @param bool   $has_file Whether the document has an attached file.
	 * @param bool   $has_link Whether it has an external URL.
	 * @return string Family key.
	 */
	public static function type_family( $stored, $has_file = true, $has_link = false ) {
		$ext = self::type_ext( $stored );
		if ( '' === $ext ) {
			return ( ! $has_file && $has_link ) ? 'link' : 'other';
		}
		foreach ( self::type_families() as $key => $family ) {
			if ( in_array( $ext, (array) ( isset( $family['exts'] ) ? $family['exts'] : array() ), true ) ) {
				return (string) $key;
			}
		}
		return 'other';
	}

	/**
	 * Every family key, in the order a filter lists them: the extension
	 * families, then `link`, then `other`.
	 *
	 * @return string[]
	 */
	public static function type_family_keys() {
		return array_merge( array_map( 'strval', array_keys( self::type_families() ) ), array( 'link', 'other' ) );
	}

	/**
	 * A family's label for visitors.
	 *
	 * @param string $family Family key.
	 * @return string
	 */
	public static function type_family_label( $family ) {
		$families = self::type_families();
		if ( isset( $families[ $family ]['label'] ) ) {
			return (string) $families[ $family ]['label'];
		}
		if ( 'link' === $family ) {
			/* translators: a file-type filter option: documents that are a link to a web page rather than a file. */
			return __( 'Link', 'filedeck' );
		}
		/* translators: a file-type filter option: files of any type the other options do not cover. */
		return __( 'Other', 'filedeck' );
	}

	/**
	 * A document's supporting files, read defensively: well-formed entries
	 * only, at most MAX_EXTRA_FILES.
	 *
	 * @param int $post_id Document ID.
	 * @return array<int,array{file_id:int,label:string}>
	 */
	public static function extra_files( $post_id ) {
		$out = array();
		foreach ( (array) get_post_meta( (int) $post_id, self::EXTRA_FILES_META, true ) as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['file_id'] ) ) {
				continue;
			}
			$out[] = array(
				'file_id' => (int) $entry['file_id'],
				'label'   => isset( $entry['label'] ) ? (string) $entry['label'] : '',
			);
			if ( count( $out ) >= self::MAX_EXTRA_FILES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The attachment IDs of a document's supporting files.
	 *
	 * @param int $post_id Document ID.
	 * @return int[]
	 */
	public static function extra_file_ids( $post_id ) {
		return array_values( array_unique( array_map( 'intval', wp_list_pluck( self::extra_files( $post_id ), 'file_id' ) ) ) );
	}

	/**
	 * The supporting files a document may actually hand out: its list, less
	 * any file another document now keeps protected. A file can reach two
	 * documents' lists (a duplicate, a document restricted after the file was
	 * added elsewhere), and then the stricter rule wins: the looser document
	 * neither serves it, nor zips it, nor indexes its text, nor names it.
	 * Asked of the Pro claim map where it exists, of the post meta otherwise,
	 * so a downgraded site is no looser.
	 *
	 * @param int $post_id Document ID.
	 * @return int[]
	 */
	public static function servable_extra_file_ids( $post_id ) {
		$post_id = (int) $post_id;
		$out     = array();
		foreach ( self::extra_file_ids( $post_id ) as $id ) {
			$held = class_exists( 'FileDeck_Files' )
				? (bool) FileDeck_Files::protecting_claimants( $id, $post_id, true )
				: FileDeck_REST::restricted_claim_by_other( $id, $post_id );
			if ( ! $held ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Human-readable file size.
	 *
	 * @param int $bytes Size in bytes.
	 * @return string
	 */
	public static function format_size( $bytes ) {
		if ( $bytes <= 0 ) {
			return '—';
		}
		return size_format( (float) $bytes, $bytes < MB_IN_BYTES ? 0 : 1 );
	}

	/**
	 * A post's published or last-modified date, formatted.
	 *
	 * get_the_date() and get_the_modified_date() run the site's filters, and
	 * some themes and "hide post dates" settings make them return an empty
	 * string while the page body renders, for every post on the site (a
	 * customer's library showed an empty Date column and an empty "Published"
	 * line this way, 21 Oct 2026). A Date column the site owner turned on is
	 * not a blog post date, so when the filtered value comes back empty for a
	 * post that has a stored date, this formats the stored date itself. A
	 * filter that changes the date (rather than blanking it) still wins.
	 *
	 * @param int|WP_Post $post   The post.
	 * @param string      $format PHP date format; '' means the site's date format.
	 * @param string      $which  'date' (published) or 'modified'.
	 * @return string Empty only when the post has no stored date.
	 */
	public static function date( $post, $format = '', $which = 'date' ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		$modified = ( 'modified' === $which );
		$value    = $modified ? get_the_modified_date( $format, $post ) : get_the_date( $format, $post );
		// Hiding filters return '', null, false or whitespace; any of those means "no date".
		if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
			return (string) $value;
		}
		$stored = get_post_datetime( $post, $modified ? 'modified' : 'date' );
		if ( ! $stored ) {
			return '';
		}
		if ( '' === $format ) {
			$format = (string) get_option( 'date_format' );
		}
		if ( '' === $format ) {
			$format = 'F j, Y';
		}
		$out = wp_date( $format, $stored->getTimestamp(), $stored->getTimezone() );
		// A filter that blanks wp_date() too still leaves the stored date.
		return ( is_string( $out ) && '' !== $out ) ? $out : $stored->format( $format );
	}
}
