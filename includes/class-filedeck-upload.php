<?php
/**
 * Upload Documents — a file-first way to create documents.
 *
 * Free. Adds an "Upload Documents" screen (a drag-and-drop dropzone that turns
 * each dropped file into a published document, titled from its filename) plus
 * an "Upload files" action next to "Add New" on the document list. The bulk
 * media-library picker and CSV import stay in Pro (FileDeck_Import).
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Multi-file document uploader.
 */
class FileDeck_Upload {

	const SLUG = 'filedeck-upload';

	/**
	 * Settings page hook suffix, captured to scope asset loading.
	 *
	 * @var string
	 */
	protected static $page_hook = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		// "Upload files" button next to "Add New" on the document list.
	}

	/**
	 * Register the Upload Documents submenu.
	 */
	public static function menu() {
		self::$page_hook = (string) add_submenu_page(
			'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE,
			__( 'Upload Documents', 'filedeck' ),
			__( 'Upload Documents', 'filedeck' ),
			'upload_files',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}


	/**
	 * Load the uploader assets on its screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		// Documents list: add an "Upload files" page-title action beside
		// "Add New" (WordPress has no server-side hook for that spot).
		if ( 'edit.php' === $hook ) {
			$screen = get_current_screen();
			if ( $screen && 'edit-' . FileDeck_Post_Type::POST_TYPE === $screen->id && current_user_can( 'upload_files' ) ) {
				$url   = admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=' . self::SLUG );
				$label = __( 'Upload files', 'filedeck' );
				$js    = '( function () { document.addEventListener( "DOMContentLoaded", function () {'
					. 'var wrap = document.querySelector( ".wrap .wp-heading-inline" ); if ( ! wrap ) { return; }'
					. 'var a = document.createElement( "a" ); a.href = ' . wp_json_encode( $url ) . ';'
					. 'a.className = "page-title-action"; a.textContent = ' . wp_json_encode( $label ) . ';'
					. 'var addNew = wrap.parentNode.querySelector( ".page-title-action" );'
					. 'if ( addNew && addNew.nextSibling ) { addNew.parentNode.insertBefore( a, addNew.nextSibling ); }'
					. 'else { wrap.parentNode.insertBefore( a, wrap.nextSibling ); }'
					. '} ); } )();';
				wp_register_script( 'filedeck-list-action', false, array(), FILEDECK_VERSION, true );
				wp_enqueue_script( 'filedeck-list-action' );
				wp_add_inline_script( 'filedeck-list-action', $js );
			}
			return;
		}
		if ( '' === self::$page_hook || $hook !== self::$page_hook ) {
			return;
		}
		wp_enqueue_script(
			'filedeck-upload',
			FILEDECK_URL . 'assets/js/filedeck-upload.js',
			array(),
			FILEDECK_VERSION,
			true
		);
		// Pro: chunked, resumable transport for files bigger than one request can
		// carry. Absent in the free build, where the script falls back to the
		// single-request path on its own.
		$chunked = null;
		if ( class_exists( 'FileDeck_Chunked' ) ) {
			$chunked = array(
				'chunkSize' => FileDeck_Chunked::chunk_bytes(),
				'maxBytes'  => FileDeck_Chunked::max_bytes(),
				'maxLabel'  => size_format( FileDeck_Chunked::max_bytes() ),
			);
		}

		wp_localize_script(
			'filedeck-upload',
			'filedeckUpload',
			array(
				'root'    => esc_url_raw( rest_url( 'filedeck/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'chunked' => $chunked,
				'i18n'    => array(
					'uploading' => __( 'Uploading…', 'filedeck' ),
					'failed'    => __( 'Upload failed', 'filedeck' ),
					'done'      => __( 'Created', 'filedeck' ),
					'edit'      => __( 'Edit', 'filedeck' ),
					'remove'    => __( 'Remove from list', 'filedeck' ),
					'saving'    => __( 'Saving…', 'filedeck' ),
					'saved'     => __( 'Saved', 'filedeck' ),
					/* translators: %d: percentage of the file uploaded so far. */
					'progress'  => __( 'Uploading… %d%%', 'filedeck' ),
					'assembling' => __( 'Assembling…', 'filedeck' ),
					'retrying'  => __( 'Connection lost — resuming…', 'filedeck' ),
					/* translators: %s: human-readable maximum file size. */
					'tooBig'    => __( 'Larger than the %s limit for this site', 'filedeck' ),
				),
			)
		);
	}

	/**
	 * REST routes: create a document from an uploaded file, and rename one.
	 */
	public static function routes() {
		register_rest_route(
			'filedeck/v1',
			'/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_upload' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
			)
		);
		register_rest_route(
			'filedeck/v1',
			'/doc-rename',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_rename' ),
				'permission_callback' => array( __CLASS__, 'can_rename' ),
			)
		);
	}

	/**
	 * Can the current user upload files and create (published) documents?
	 * The upload endpoint publishes the document it creates, so the post
	 * type's publish capability is required, not just edit.
	 *
	 * @return bool
	 */
	public static function can_upload() {
		$pt      = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		$publish = ( $pt && isset( $pt->cap->publish_posts ) ) ? $pt->cap->publish_posts : 'publish_posts';
		$edit    = ( $pt && isset( $pt->cap->edit_posts ) ) ? $pt->cap->edit_posts : 'edit_posts';
		return current_user_can( 'upload_files' ) && current_user_can( $edit ) && current_user_can( $publish );
	}

	/**
	 * Can the current user rename the requested document?
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_rename( $request ) {
		$id = (int) $request->get_param( 'id' );
		return $id > 0 && current_user_can( 'edit_post', $id );
	}

	/**
	 * Turn a filename into a readable title: drop the extension, split on
	 * separators, and title-case. "Q3-board_minutes.pdf" -> "Q3 Board Minutes".
	 *
	 * @param string $filename Original filename.
	 * @return string
	 */
	public static function title_from_filename( $filename ) {
		$name = pathinfo( (string) $filename, PATHINFO_FILENAME );
		$name = preg_replace( '/[_\-]+/', ' ', $name );
		$name = preg_replace( '/\s+/', ' ', (string) $name );
		$name = trim( (string) $name );
		return '' === $name ? __( 'Untitled document', 'filedeck' ) : ucwords( $name );
	}

	/**
	 * Sideload one uploaded file and create a published document from it.
	 *
	 * @param WP_REST_Request $request Request (multipart: file, optional category, tags).
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_upload( $request ) {
		if ( empty( $_FILES['file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return new WP_Error( 'filedeck_no_file', __( 'No file was received.', 'filedeck' ), array( 'status' => 400 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// media_handle_upload validates the type against the allowed-MIME list.
		$att_id = media_handle_upload( 'file', 0 );
		if ( is_wp_error( $att_id ) ) {
			return new WP_Error( 'filedeck_upload_failed', $att_id->get_error_message(), array( 'status' => 400 ) );
		}

		$orig = isset( $_FILES['file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$doc = self::create_from_attachment( $att_id, $orig, (int) $request->get_param( 'category' ), (string) $request->get_param( 'tags' ) );
		if ( is_wp_error( $doc ) ) {
			wp_delete_attachment( $att_id, true );
			return $doc;
		}

		return new WP_REST_Response(
			array(
				'id'       => (int) $doc,
				'title'    => wp_specialchars_decode( get_the_title( $doc ), ENT_QUOTES ),
				'filename' => $orig,
				'edit_url' => get_edit_post_link( $doc, 'raw' ),
			),
			201
		);
	}

	/**
	 * Create a published document from an already-uploaded attachment: title from
	 * the filename, file attached, and the shared category / tags applied. Split
	 * out from handle_upload so it is testable without a real $_FILES upload,
	 * and shared by every path that turns one file into one document (the
	 * chunked uploader, `wp filedeck import <path>`), so they all handle a file
	 * exactly as this screen does.
	 *
	 * @param int    $att_id   Attachment ID.
	 * @param string $filename Original filename (for the title).
	 * @param int    $category Category term ID, or 0.
	 * @param string $tags     Comma-separated tag names, or ''.
	 * @param string $status   'publish' (the uploader's only choice) or 'draft'.
	 * @return int|WP_Error Document ID.
	 */
	public static function create_from_attachment( $att_id, $filename, $category = 0, $tags = '', $status = 'publish' ) {
		// A category the uploader is not shown is not theirs to file into: its
		// id is a small number anyone can send. It is ignored, exactly as an id
		// that is no category at all is ignored further down, so the answer
		// does not confirm which ids are hidden categories. The document is
		// made uncategorised; nothing lands in a client's area and no client
		// is emailed.
		if ( (int) $category && ! FileDeck_Access::may_file_into( (int) $category ) ) {
			$category = 0;
		}
		$title = self::title_from_filename( $filename );

		// wp_after_insert_post is deferred (third argument) and fired below, once
		// the document has its file and category — the way the REST controller
		// does it. Fired from inside this insert, every listener saw a document
		// with neither: the client-area email found no client area and sent
		// nothing, for every batch upload.
		$doc = wp_insert_post(
			array(
				'post_type'   => FileDeck_Post_Type::POST_TYPE,
				'post_status' => 'draft' === $status ? 'draft' : 'publish',
				'post_title'  => $title,
			),
			true,
			false
		);
		if ( is_wp_error( $doc ) ) {
			return new WP_Error( 'filedeck_doc_failed', $doc->get_error_message(), array( 'status' => 500 ) );
		}

		update_post_meta( $doc, '_filedeck_file_id', (int) $att_id );
		FileDeck_Post_Type::capture_file_meta( $doc );

		$category = (int) $category;
		if ( $category && term_exists( $category, FileDeck_Post_Type::TAX_CAT ) ) {
			wp_set_object_terms( $doc, array( $category ), FileDeck_Post_Type::TAX_CAT );
		}
		if ( '' !== trim( (string) $tags ) ) {
			$names = array_filter( array_map( 'trim', explode( ',', (string) $tags ) ) );
			if ( $names ) {
				wp_set_object_terms( $doc, $names, FileDeck_Post_Type::TAX_TAG );
			}
		}

		if ( class_exists( 'FileDeck_Search' ) && method_exists( 'FileDeck_Search', 'index_document' ) ) {
			FileDeck_Search::index_document( $doc );
		}

		// Vault the file (and checksum it) NOW. FileDeck_Files hooks save_post,
		// but the wp_insert_post() above fired it before _filedeck_file_id and
		// the category existed, so both callbacks no-oped — and nothing else
		// re-syncs (files.php only listens on save_post and edited_<TAX_CAT>).
		// Without this an upload into a restricted category is padlocked in the
		// UI yet still served in the clear at its wp-content/uploads URL, and
		// listed with its source_url by an anonymous /wp/v2/media request. Same
		// re-run the importers do for the same reason (FileDeck_Importers).
		if ( class_exists( 'FileDeck_Files' ) ) {
			FileDeck_Files::sync( (int) $doc );
			FileDeck_Files::record_checksum( (int) $doc );
		}

		// Last, so listeners (the client-area email) see a finished document
		// whose file is already where its access rules want it.
		wp_after_insert_post( (int) $doc, false, null );

		return (int) $doc;
	}

	/**
	 * Rename a document (inline title edits from the uploader).
	 *
	 * @param WP_REST_Request $request Request (id, title).
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_rename( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! $id || FileDeck_Post_Type::POST_TYPE !== get_post_type( $id ) ) {
			return new WP_Error( 'filedeck_not_found', __( 'Document not found.', 'filedeck' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You cannot edit this document.', 'filedeck' ), array( 'status' => 403 ) );
		}
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return new WP_Error( 'filedeck_empty_title', __( 'A title is required.', 'filedeck' ), array( 'status' => 400 ) );
		}
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => $title,
			)
		);
		return new WP_REST_Response( array( 'id' => $id, 'title' => $title ), 200 );
	}

	/**
	 * Render the uploader screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		?>
		<div class="wrap fdk-uploader">
			<h1><?php esc_html_e( 'Upload Documents', 'filedeck' ); ?></h1>
			<?php FileDeck_Admin_Hubs::tabs( self::SLUG ); ?>
			<p class="description" style="max-width:46em">
				<?php esc_html_e( 'Drop one or many files below — each becomes a published document, titled from its filename. Set a category and tags first to apply them to everything you upload in this batch. Prefer to write a document with a description? Use Add New Document instead.', 'filedeck' ); ?>
			</p>

			<div class="fdk-up-shared">
				<label>
					<span><?php esc_html_e( 'Category for this batch (optional)', 'filedeck' ); ?></span>
					<?php
					wp_dropdown_categories(
						array(
							'taxonomy'         => FileDeck_Post_Type::TAX_CAT,
							'name'             => 'filedeck_up_category',
							'id'               => 'fdk-up-category',
							'show_option_none' => __( '— None —', 'filedeck' ),
							'option_none_value' => '0',
							'hide_empty'       => false,
							'hierarchical'     => true,
							// Open to anyone who may upload: no category the
							// Documents list would not name to them.
							'exclude'          => FileDeck_Access::documents_list_hidden_category_ids(),
						)
					);
					?>
				</label>
				<label>
					<span><?php esc_html_e( 'Tags for this batch (optional, comma-separated)', 'filedeck' ); ?></span>
					<input type="text" id="fdk-up-tags" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. 2026, board', 'filedeck' ); ?>" />
				</label>
			</div>

			<div id="fdk-dropzone" class="fdk-dropzone" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Upload files: drop here or activate to browse', 'filedeck' ); ?>">
				<p class="fdk-dropzone-primary"><?php esc_html_e( 'Drag files here', 'filedeck' ); ?></p>
				<p class="fdk-dropzone-secondary">
					<?php esc_html_e( 'or', 'filedeck' ); ?>
					<button type="button" class="button button-primary" id="fdk-up-browse"><?php esc_html_e( 'Select files', 'filedeck' ); ?></button>
				</p>
				<input type="file" id="fdk-up-input" multiple hidden />
			</div>

			<table class="widefat striped fdk-up-list" id="fdk-up-list" hidden>
				<thead>
					<tr>
						<th><?php esc_html_e( 'File', 'filedeck' ); ?></th>
						<th><?php esc_html_e( 'Document title', 'filedeck' ); ?></th>
						<th><?php esc_html_e( 'Status', 'filedeck' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody></tbody>
			</table>

			<p class="fdk-up-footer" style="margin-top:1.5em">
				<?php
				// The page visitors see is where an upload pays off, so it is the
				// main way on whenever one is published — or, while the starter
				// page waits as a draft, its preview: the first upload publishes it.
				$library = FileDeck_Starter_Page::view_url();
				if ( '' !== $library ) :
					?>
					<a class="button button-primary fdk-up-view-library" href="<?php echo esc_url( $library ); ?>"><?php esc_html_e( 'View your library page', 'filedeck' ); ?> →</a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE ) ); ?>"><?php esc_html_e( 'View all documents', 'filedeck' ); ?> →</a>
			</p>
		</div>
		<?php
	}
}
