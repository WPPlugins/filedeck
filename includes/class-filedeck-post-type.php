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
	 * Meta key holding the per-document search blob: the same fields the
	 * inline client-side index matches (title, excerpt, category/tag names,
	 * filename, type), accent-folded and lowercased. Server-mode search
	 * (filedeck/v1/library) LIKE-matches against it so past-threshold libraries
	 * search identically to small ones.
	 */
	const SEARCH_BLOB_META = '_filedeck_search';

	const SEARCH_BLOB_CRON   = 'filedeck_build_search_blobs';
	const SEARCH_BLOB_OPTION = 'filedeck_search_blobs_built';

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
		add_action( self::SEARCH_BLOB_CRON, array( __CLASS__, 'build_search_blobs_batch' ) );

		// A renamed term changes every member doc's blob; a term gaining/losing
		// an access restriction changes what may appear in blobs at all. Both
		// are rare — a full background rebuild is the simple correct answer.
		foreach ( array( self::TAX_CAT, self::TAX_TAG ) as $tax ) {
			add_action( 'edited_' . $tax, array( __CLASS__, 'schedule_blob_rebuild' ) );
			add_action( 'delete_' . $tax, array( __CLASS__, 'schedule_blob_rebuild' ) );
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
			$parts[] = $file_id ? wp_basename( (string) get_attached_file( $file_id ) ) : '';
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
		if ( in_array( $meta_key, array( '_filedeck_file_id', '_filedeck_file_type', '_filedeck_visibility' ), true ) ) {
			self::update_search_blob( (int) $post_id );
		}
	}

	/**
	 * Schedule a full background blob rebuild (term rename/deletion, term
	 * access change). Existing blobs are dropped so the batch re-creates them;
	 * server-mode search may briefly return partial results while it runs.
	 */
	public static function schedule_blob_rebuild() {
		delete_metadata( 'post', 0, self::SEARCH_BLOB_META, '', true );
		delete_option( self::SEARCH_BLOB_OPTION );
		self::ensure_search_blobs();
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
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author' ),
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

		$meta_auth = function () {
			return current_user_can( 'edit_posts' );
		};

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
		$stored = strtolower( trim( (string) $stored ) );
		if ( '' === $stored ) {
			return '—';
		}
		// Looks like a MIME type ("type/subtype") — resolve to an extension.
		if ( false !== strpos( $stored, '/' ) ) {
			$exts = wp_get_mime_types();
			$ext  = '';
			foreach ( $exts as $pattern => $mime ) {
				if ( strtolower( $mime ) === $stored ) {
					$ext = strtok( $pattern, '|' ); // First extension for this MIME.
					break;
				}
			}
			if ( '' === $ext ) {
				// Unknown MIME: fall back to the subtype, trimmed.
				$sub    = substr( $stored, strrpos( $stored, '/' ) + 1 );
				$sub    = preg_replace( '/[^a-z0-9]+/', '', $sub );
				$stored = $sub ? $sub : $stored;
			} else {
				$stored = $ext;
			}
		}
		return strtoupper( substr( $stored, 0, 8 ) );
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
}
