<?php
/**
 * Admin UI: file metabox, admin list columns.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin functionality.
 */
class FileDeck_Admin {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_metabox' ) );
		add_action( 'save_post_' . FileDeck_Post_Type::POST_TYPE, array( __CLASS__, 'save_metabox' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_list' ) );
		add_filter( 'enter_title_here', array( __CLASS__, 'title_placeholder' ), 10, 2 );

		add_filter( 'manage_' . FileDeck_Post_Type::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . FileDeck_Post_Type::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );

		// Bulk "assign category" on the documents list.
		add_filter( 'bulk_actions-edit-' . FileDeck_Post_Type::POST_TYPE, array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . FileDeck_Post_Type::POST_TYPE, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		// admin_footer, not admin_footer-edit.php: the suffixed hook fires after
		// the footer scripts have printed, so the picker script ran before its
		// template existed and Apply recategorized nothing.
		add_action( 'admin_footer', array( __CLASS__, 'bulk_category_field' ) );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );

		// Category / tag / file-type filter dropdowns on the documents list.
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_filedeck_duplicate', array( __CLASS__, 'handle_duplicate' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'list_filters' ) );
		add_filter( 'parse_query', array( __CLASS__, 'apply_list_filters' ) );

		// "Folder order" field on the category screens: positions a category's
		// folder in the Folders layout (numbered first, the rest alphabetical).
		add_action( FileDeck_Post_Type::TAX_CAT . '_add_form_fields', array( __CLASS__, 'folder_order_add_field' ) );
		add_action( FileDeck_Post_Type::TAX_CAT . '_edit_form_fields', array( __CLASS__, 'folder_order_edit_field' ), 10, 1 );
		add_action( 'created_' . FileDeck_Post_Type::TAX_CAT, array( __CLASS__, 'save_folder_order' ) );
		add_action( 'edited_' . FileDeck_Post_Type::TAX_CAT, array( __CLASS__, 'save_folder_order' ) );

		// First-run empty state + a nudge on fileless published documents.
		add_action( 'admin_notices', array( __CLASS__, 'empty_state_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'fileless_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'empty_categories_notice' ) );

		// Submenu order and hub grouping live in FileDeck_Admin_Hubs.

		// Brand stylesheet + body class across every FileDeck admin screen.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_style' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'admin_body_class' ) );
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ) );

		// Documentation, live-demo and support links on the Plugins screen.
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/**
	 * Append Documentation, Live demo and Support links to FileDeck's row on
	 * the Plugins screen.
	 *
	 * @param string[] $links Existing row-meta links.
	 * @param string   $file  Plugin file this row is for.
	 * @return string[]
	 */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( FILEDECK_FILE ) !== $file ) {
			return $links;
		}
		$links[] = '<a href="' . esc_url( filedeck_site_url( 'docs/', 'plugins-row' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Documentation', 'filedeck' ) . '</a>';
		$links[] = '<a href="' . esc_url( filedeck_site_url( 'demo/', 'plugins-row' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Live demo', 'filedeck' ) . '</a>';
		$links[] = '<a href="' . esc_url( self::support_url( 'plugins-row' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Support', 'filedeck' ) . '</a>';
		return $links;
	}

	/**
	 * Where a site owner asks for help. The free plugin's support is its
	 * wordpress.org forum, where an answered question also answers the next
	 * person who searches for it. A Pro licence comes with support from
	 * getfiledeck.com instead (the forum is for the free plugin only), so Pro
	 * filters this.
	 *
	 * @param string $campaign Which screen asks (passed to the filter, so Pro's
	 *                         getfiledeck.com link can carry it as its tag).
	 * @return string
	 */
	public static function support_url( $campaign = 'support' ) {
		return (string) apply_filters( 'filedeck_support_url', 'https://wordpress.org/support/plugin/filedeck/', $campaign );
	}

	/**
	 * Replace the "Thank you for creating with WordPress" admin footer with the
	 * FileDeck sign-off and a support link — on FileDeck screens only, per
	 * directory etiquette.
	 *
	 * @param string $text Default footer text.
	 * @return string
	 */
	public static function footer_text( $text ) {
		if ( self::is_filedeck_screen() ) {
			return esc_html__( 'FileDeck is made with ❤️ in London', 'filedeck' )
				. ' · <a href="' . esc_url( self::support_url( 'footer' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Support', 'filedeck' ) . '</a>';
		}
		return $text;
	}

	/**
	 * Whether the current admin screen belongs to FileDeck (a FileDeck submenu
	 * page, the documents list, or the document editor).
	 *
	 * @param string $hook Admin page hook.
	 * @return bool
	 */
	protected static function is_filedeck_screen( $hook = '' ) {
		if ( '' !== $hook && false !== strpos( $hook, 'filedeck' ) ) {
			return true;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		return FileDeck_Post_Type::POST_TYPE === $screen->post_type
			|| false !== strpos( (string) $screen->id, 'filedeck' );
	}

	/**
	 * Load the FileDeck admin stylesheet on FileDeck screens only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue_admin_style( $hook ) {
		if ( ! self::is_filedeck_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style(
			'filedeck-admin',
			FILEDECK_URL . 'assets/css/filedeck-admin.css',
			array(),
			FILEDECK_VERSION
		);
		$accent = self::brand_accent();
		wp_add_inline_style( 'filedeck-admin', ':root{--fdk-admin-accent:' . $accent . ';}' );
	}

	/**
	 * The brand accent to theme admin screens with (site setting, else brand blue).
	 *
	 * @return string Hex color.
	 */
	protected static function brand_accent() {
		$s = FileDeck_Settings::get();
		$c = isset( $s['accent_color'] ) ? sanitize_hex_color( (string) $s['accent_color'] ) : '';
		return $c ? $c : '#1e40af';
	}

	/**
	 * Tag FileDeck admin screens so the stylesheet can scope safely.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public static function admin_body_class( $classes ) {
		if ( self::is_filedeck_screen() ) {
			$classes .= ' fdk-admin';
		}
		return $classes;
	}

	/**
	 * Add the "Assign category" bulk action.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions['filedeck_assign_cat'] = __( 'Assign category…', 'filedeck' );
		// WordPress's own Bulk Edit already covers taxonomies, status and
		// author, so these are only the things it cannot reach: FileDeck's own
		// access meta. Re-categorising 3,000 imported documents is what core
		// handles; making 3,000 of them logged-in-only is what it cannot.
		//
		// Pro-gated through the same filter pattern as zip/leads: this class is
		// free core, so without the gate the wordpress.org build would ship
		// working access control that every surface sells as Pro.
		if ( apply_filters( 'filedeck_supports_bulk_access', false ) ) {
			$actions['filedeck_vis_public']    = __( 'Access: make public', 'filedeck' );
			$actions['filedeck_vis_logged_in'] = __( 'Access: logged-in users only', 'filedeck' );
		}
		return $actions;
	}

	/**
	 * Handle the "Assign category" bulk action — append the chosen category
	 * to every selected document.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action.
	 * @param int[]  $post_ids Selected post IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $post_ids ) {
		$visibility = array(
			'filedeck_vis_public'    => '',
			'filedeck_vis_logged_in' => 'logged_in',
		);
		if ( isset( $visibility[ $action ] ) && apply_filters( 'filedeck_supports_bulk_access', false ) ) {
			// current_user_can per document, not once for the screen: the bulk
			// checkbox column is rendered by core for anything the user can see,
			// and "can list it" is not "can change its access".
			$changed = 0;
			foreach ( (array) $post_ids as $post_id ) {
				$post_id = (int) $post_id;
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					continue;
				}
				if ( '' === $visibility[ $action ] ) {
					delete_post_meta( $post_id, '_filedeck_visibility' );
				} else {
					update_post_meta( $post_id, '_filedeck_visibility', $visibility[ $action ] );
				}
				// Never leave assignment rows behind on a document that is no
				// longer assigned — they would come back to life if it were ever
				// set to "specific people" again.
				delete_post_meta( $post_id, FileDeck_Access::META_USERS );

				// THE PART THAT IS NOT OPTIONAL. Every other writer of
				// _filedeck_visibility goes through save_post, which is what
				// FileDeck_Files::sync() is hooked to — it decides whether the
				// file belongs in the deny-all vault or in public uploads.
				// Writing the meta directly hides the document from libraries
				// while its file stays anonymously downloadable at its
				// wp-content/uploads URL (and enumerable via wp/v2/media). The
				// same applies in reverse: de-restricting must bring the file
				// back out of the vault.
				if ( class_exists( 'FileDeck_Files' ) ) {
					FileDeck_Files::sync( $post_id );
				}
				if ( class_exists( 'FileDeck_Thumbnails' ) && method_exists( 'FileDeck_Thumbnails', 'revoke_if_restricted' ) ) {
					FileDeck_Thumbnails::revoke_if_restricted( $post_id );
				}
				// The blob refresh is hooked to added_/updated_post_meta but NOT
				// deleted_post_meta, so "make public" would otherwise leave the
				// document publicly listed and permanently unsearchable by its
				// own excerpt, tags and filename.
				FileDeck_Post_Type::update_search_blob( $post_id );
				$changed++;
			}
			return add_query_arg( 'filedeck_bulk_access', $changed, $redirect );
		}

		if ( 'filedeck_assign_cat' !== $action ) {
			return $redirect;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return $redirect;
		}

		$term_id = isset( $_REQUEST['filedeck_bulk_cat'] ) ? absint( $_REQUEST['filedeck_bulk_cat'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$count   = 0;
		if ( $term_id && term_exists( $term_id, FileDeck_Post_Type::TAX_CAT ) && FileDeck_Access::may_file_into( $term_id ) ) {
			foreach ( (array) $post_ids as $post_id ) {
				if ( current_user_can( 'edit_post', $post_id ) ) {
					wp_set_object_terms( (int) $post_id, array( $term_id ), FileDeck_Post_Type::TAX_CAT, true );
					$count++;
				}
			}
		}

		return add_query_arg( 'filedeck_recategorized', $count, $redirect );
	}

	/**
	 * Output the (hidden) category picker + a small script that inserts it next
	 * to the bulk-actions selector on the documents list.
	 */
	public static function bulk_category_field() {
		// admin_footer fires on every admin screen, and a third party can fire
		// it outside wp-admin, where the screen API is not loaded.
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'edit-' . FileDeck_Post_Type::POST_TYPE !== $screen->id ) {
			return;
		}
		?>
		<div id="fdk-bulk-cat-tpl" style="display:none;">
			<?php
			wp_dropdown_categories(
				array(
					'taxonomy'          => FileDeck_Post_Type::TAX_CAT,
					'name'              => 'filedeck_bulk_cat',
					'id'                => 'filedeck_bulk_cat',
					'class'             => 'fdk-bulk-cat',
					'show_option_none'  => __( '— category —', 'filedeck' ),
					'option_none_value' => 0,
					'hide_empty'        => false,
					'hierarchical'      => true,
					'exclude'           => FileDeck_Access::documents_list_hidden_category_ids(),
				)
			);
			?>
		</div>

		<?php
	}

	/**
	 * Admin notice after a bulk recategorize.
	 */
	public static function bulk_notice() {
		if ( isset( $_REQUEST['filedeck_bulk_access'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$n = absint( $_REQUEST['filedeck_bulk_access'] ); // phpcs:ignore WordPress.Security.NonceVerification
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( sprintf( /* translators: %d: document count */ _n( 'Access changed on %d document.', 'Access changed on %d documents.', $n, 'filedeck' ), $n ) )
			);
		}
		if ( ! isset( $_REQUEST['filedeck_recategorized'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$n = absint( $_REQUEST['filedeck_recategorized'] ); // phpcs:ignore WordPress.Security.NonceVerification
		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( sprintf( /* translators: %d: document count */ _n( '%d document recategorized.', '%d documents recategorized.', $n, 'filedeck' ), $n ) )
		);
	}

	/**
	 * "Folder order" field on the "add category" form.
	 */
	public static function folder_order_add_field() {
		?>
		<div class="form-field">
			<label for="filedeck_folder_order"><?php esc_html_e( 'Folder order', 'filedeck' ); ?></label>
			<input type="number" step="1" name="filedeck_folder_order" id="filedeck_folder_order" value="" style="width:6em" />
			<p><?php esc_html_e( 'Position of this category in the Folder layout. Folders with a number come first, lowest first; folders without one follow alphabetically.', 'filedeck' ); ?></p>
		</div>
		<?php
		wp_nonce_field( 'filedeck_folder_order_term', 'filedeck_folder_order_nonce' );
	}

	/**
	 * "Folder order" field on the "edit category" form.
	 *
	 * @param WP_Term $term Category term.
	 */
	public static function folder_order_edit_field( $term ) {
		$val = (string) get_term_meta( $term->term_id, FileDeck_Post_Type::FOLDER_ORDER_META, true );
		?>
		<tr class="form-field">
			<th scope="row"><label for="filedeck_folder_order"><?php esc_html_e( 'Folder order', 'filedeck' ); ?></label></th>
			<td>
				<input type="number" step="1" name="filedeck_folder_order" id="filedeck_folder_order" value="<?php echo esc_attr( $val ); ?>" style="width:6em" />
				<p class="description"><?php esc_html_e( 'Position of this category in the Folder layout. Folders with a number come first, lowest first; folders without one follow alphabetically.', 'filedeck' ); ?></p>
			</td>
		</tr>
		<?php
		wp_nonce_field( 'filedeck_folder_order_term', 'filedeck_folder_order_nonce' );
	}

	/**
	 * Save the category's folder order (blank clears it).
	 *
	 * @param int $term_id Term ID.
	 */
	public static function save_folder_order( $term_id ) {
		// Fires on EVERY save of the taxonomy — Quick Edit and programmatic
		// wp_update_term() included, which don't carry this field. The nonce
		// proves the request came from a form that does, so those saves can't
		// read the absent value as "clear the order" (the review-cycle bug).
		if ( ! isset( $_POST['filedeck_folder_order_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['filedeck_folder_order_nonce'] ), 'filedeck_folder_order_term' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$raw = isset( $_POST['filedeck_folder_order'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['filedeck_folder_order'] ) ) ) : '';
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			delete_term_meta( $term_id, FileDeck_Post_Type::FOLDER_ORDER_META );
		} else {
			update_term_meta( $term_id, FileDeck_Post_Type::FOLDER_ORDER_META, (int) $raw );
		}
	}

	/**
	 * Enqueue media picker script on the document edit screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || FileDeck_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_script(
			'filedeck-admin',
			FILEDECK_URL . 'assets/js/filedeck-admin.js',
			array( 'jquery' ),
			FILEDECK_VERSION,
			true
		);
		wp_localize_script(
			'filedeck-admin',
			'filedeckAdmin',
			array(
				'chooseFile' => __( 'Choose file', 'filedeck' ),
				'useFile'    => __( 'Use this file', 'filedeck' ),
			)
		);
	}

	/**
	 * Document-appropriate title placeholder — the editor is file-first, and the
	 * title auto-fills from the uploaded filename.
	 *
	 * @param string  $text Default placeholder.
	 * @param WP_Post $post Current post.
	 * @return string
	 */
	public static function title_placeholder( $text, $post ) {
		if ( $post && FileDeck_Post_Type::POST_TYPE === $post->post_type ) {
			return __( 'Document title (fills in from your file)', 'filedeck' );
		}
		return $text;
	}

	/**
	 * Register the Document File metabox.
	 */
	public static function add_metabox() {
		add_meta_box(
			'filedeck_file',
			__( 'Document File', 'filedeck' ),
			array( __CLASS__, 'render_metabox' ),
			FileDeck_Post_Type::POST_TYPE,
			'side',
			'high'
		);
	}

	/**
	 * Render the metabox.
	 *
	 * @param WP_Post $post Current post.
	 */
	public static function render_metabox( $post ) {
		wp_nonce_field( 'filedeck_save_file', 'filedeck_file_nonce' );

		$file_id      = (int) get_post_meta( $post->ID, '_filedeck_file_id', true );
		$external_url = (string) get_post_meta( $post->ID, '_filedeck_external_url', true );
		$filename     = $file_id ? ( class_exists( 'FileDeck_Files' ) ? FileDeck_Files::display_filename( $file_id ) : wp_basename( (string) get_attached_file( $file_id ) ) ) : '';
		// "Has a source" = an attached file OR an external URL. The warning +
		// help hide when either is set; the JS keeps these in sync live when a
		// file is picked/removed before the post is saved (so the metabox never
		// shows "no file yet" while a filename is selected).
		$has_source = ( $file_id || '' !== $external_url );
		?>
		<div id="fdk-file-warning" class="notice notice-warning inline" style="margin:0 0 10px;padding:6px 10px;<?php echo $has_source ? 'display:none;' : ''; ?>">
			<p style="margin:0;"><?php esc_html_e( 'This document has no file or link yet. It won’t appear in libraries — add a file below or an external URL.', 'filedeck' ); ?></p>
		</div>
		<p>
			<button type="button" class="button button-primary button-large" id="fdk-select-file"
				data-choose="<?php echo esc_attr__( 'Choose or upload file', 'filedeck' ); ?>"
				data-replace="<?php echo esc_attr__( 'Replace file', 'filedeck' ); ?>">
				<?php echo esc_html( $file_id ? __( 'Replace file', 'filedeck' ) : __( 'Choose or upload file', 'filedeck' ) ); ?>
			</button>
		</p>
		<p id="fdk-file-help" class="description" style="margin-top:-4px;<?php echo $has_source ? 'display:none;' : ''; ?>">
			<?php esc_html_e( 'The title fills in from the filename — you can edit it after.', 'filedeck' ); ?>
			<?php
			printf(
				/* translators: %s: Upload Documents screen URL */
				' ' . wp_kses_post( __( 'Adding several files? <a href="%s">Upload them in one go</a>.', 'filedeck' ) ),
				esc_url( admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=' . FileDeck_Upload::SLUG ) )
			);
			?>
		</p>
		<p id="fdk-file-name" class="description"
			data-empty="<?php echo esc_attr__( 'No file selected.', 'filedeck' ); ?>">
			<?php echo $filename ? esc_html( $filename ) : esc_html__( 'No file selected.', 'filedeck' ); ?>
		</p>
		<input type="hidden" id="fdk-file-id" name="filedeck_file_id" value="<?php echo esc_attr( (string) $file_id ); ?>" />
		<p id="fdk-remove-wrap" style="<?php echo $file_id ? '' : 'display:none;'; ?>">
			<button type="button" class="button-link-delete" id="fdk-remove-file">
				<?php esc_html_e( 'Remove file', 'filedeck' ); ?>
			</button>
		</p>
		<?php
		if ( $file_id ) {
			/**
			 * Extra file metadata rows (e.g. the premium build's integrity
			 * checksum) render here. Server-rendered only — it reflects the
			 * saved file, so it refreshes on the next save.
			 *
			 * @param WP_Post $post    Document.
			 * @param int     $file_id Attached file ID.
			 */
			do_action( 'filedeck_metabox_file_meta', $post, $file_id );
		}
		?>
		<hr />
		<?php $fdk_reference = (string) get_post_meta( $post->ID, FileDeck_Post_Type::REFERENCE_META, true ); ?>
		<p>
			<label for="fdk-reference"><strong><?php esc_html_e( 'Reference number', 'filedeck' ); ?></strong></label>
			<input type="text" class="widefat" id="fdk-reference" name="filedeck_reference"
				value="<?php echo esc_attr( $fdk_reference ); ?>"
				placeholder="<?php esc_attr_e( 'e.g. DOC-0208, SDS-2026-14, Form 3971', 'filedeck' ); ?>" />
		</p>
		<p class="description">
			<?php esc_html_e( 'Optional. A part number, document code or form number. Visitors can search for it, and it is available as a “Reference” column.', 'filedeck' ); ?>
		</p>
		<hr />
		<p>
			<label for="fdk-external-url"><strong><?php esc_html_e( 'Or link to an external URL', 'filedeck' ); ?></strong></label>
			<input type="url" class="widefat" id="fdk-external-url" name="filedeck_external_url"
				value="<?php echo esc_url( $external_url ); ?>"
				placeholder="https://" />
		</p>
		<p class="description">
			<?php esc_html_e( 'If both are set, the uploaded file wins.', 'filedeck' ); ?>
		</p>
		<?php $delivery = (string) get_post_meta( $post->ID, '_filedeck_delivery', true ); ?>
		<p>
			<label for="fdk-delivery"><strong><?php esc_html_e( 'Delivery', 'filedeck' ); ?></strong></label>
			<select id="fdk-delivery" name="filedeck_delivery" class="widefat">
				<option value="" <?php selected( $delivery, '' ); ?>><?php esc_html_e( 'Browser default', 'filedeck' ); ?></option>
				<option value="download" <?php selected( $delivery, 'download' ); ?>><?php esc_html_e( 'Force download (save to disk)', 'filedeck' ); ?></option>
				<option value="inline" <?php selected( $delivery, 'inline' ); ?>><?php esc_html_e( 'Open in browser', 'filedeck' ); ?></option>
			</select>
		</p>
		<p class="description">
			<?php esc_html_e( 'Applies to uploaded files. External URLs always follow the target site’s behaviour.', 'filedeck' ); ?>
		</p>
		<?php
		/**
		 * Extra document controls (e.g. the premium build's visibility and
		 * expiry fields) render here, inside the metabox form + nonce scope.
		 *
		 * @param WP_Post $post Document.
		 */
		do_action( 'filedeck_metabox_controls', $post );
	}

	/**
	 * Save metabox fields.
	 *
	 * @param int $post_id Document ID.
	 */
	public static function save_metabox( $post_id ) {
		if ( ! isset( $_POST['filedeck_file_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['filedeck_file_nonce'] ), 'filedeck_save_file' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$file_id = isset( $_POST['filedeck_file_id'] ) ? absint( $_POST['filedeck_file_id'] ) : 0;
		$url     = isset( $_POST['filedeck_external_url'] ) ? esc_url_raw( wp_unslash( $_POST['filedeck_external_url'] ) ) : '';

		// Only allow associating a *new* attachment the user can actually edit
		// — prevents pointing a document at another author's private media.
		// Unchanged saves keep the current file.
		$existing = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
		if ( $file_id && $file_id !== $existing && ! ( 'attachment' === get_post_type( $file_id ) && current_user_can( 'edit_post', $file_id ) ) ) {
			$file_id = $existing;
		}

		if ( $file_id ) {
			update_post_meta( $post_id, '_filedeck_file_id', $file_id );
		} else {
			delete_post_meta( $post_id, '_filedeck_file_id' );
		}

		if ( $url ) {
			update_post_meta( $post_id, '_filedeck_external_url', $url );
		} else {
			delete_post_meta( $post_id, '_filedeck_external_url' );
		}

		$reference = isset( $_POST['filedeck_reference'] ) ? sanitize_text_field( wp_unslash( $_POST['filedeck_reference'] ) ) : '';
		if ( '' !== $reference ) {
			update_post_meta( $post_id, FileDeck_Post_Type::REFERENCE_META, $reference );
		} else {
			delete_post_meta( $post_id, FileDeck_Post_Type::REFERENCE_META );
		}

		$delivery = isset( $_POST['filedeck_delivery'] ) ? sanitize_key( $_POST['filedeck_delivery'] ) : '';
		if ( in_array( $delivery, array( 'download', 'inline' ), true ) ) {
			update_post_meta( $post_id, '_filedeck_delivery', $delivery );
		} else {
			delete_post_meta( $post_id, '_filedeck_delivery' );
		}

		/**
		 * Persist extra document controls added via 'filedeck_metabox_controls'.
		 * Fires after the nonce, autosave and edit-capability checks above.
		 *
		 * @param int $post_id Document ID.
		 */
		do_action( 'filedeck_metabox_save', $post_id );
	}

	/**
	 * Admin list columns.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$date = isset( $columns['date'] ) ? $columns['date'] : null;
		unset( $columns['date'] );

		$columns['filedeck_type']      = __( 'Type', 'filedeck' );
		$columns['filedeck_size']      = __( 'Size', 'filedeck' );
		$columns['filedeck_downloads'] = __( 'Downloads', 'filedeck' );

		if ( $date ) {
			$columns['date'] = $date;
		}
		return $columns;
	}

	/**
	 * Admin column values.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Document ID.
	 */
	/**
	 * Whether we're on the documents list screen.
	 *
	 * @return bool
	 */
	protected static function is_docs_list() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && 'edit-' . FileDeck_Post_Type::POST_TYPE === $screen->id;
	}

	/**
	 * A "Duplicate" row action on the Documents list.
	 *
	 * Copying a document by hand means re-picking its categories, access rules,
	 * custom fields and delivery options — the settings, not the file, are what
	 * take the time on a library that has a house style.
	 *
	 * @param array   $actions Existing row actions.
	 * @param WP_Post $post    The row's post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( ! $post instanceof WP_Post || FileDeck_Post_Type::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		// create_posts, not edit_post: duplicating makes a NEW document, and a
		// Contributor who may edit their own may not necessarily add another.
		$type = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		if ( ! $type || ! current_user_can( $type->cap->create_posts ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=filedeck_duplicate&post=' . $post->ID ),
			'filedeck_duplicate_' . $post->ID
		);
		$actions['filedeck_duplicate'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Duplicate', 'filedeck' )
		);
		return $actions;
	}

	/**
	 * On the Document Categories screen, count the categories no published
	 * document is filed in. They never appear in a library — not as a filter
	 * option, not as a folder — so a visitor can't tell they exist; a site
	 * that created twenty-five textbook-chapter sub-categories before adding a
	 * single file was looking at an empty folders page wondering why.
	 */
	public static function empty_categories_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . FileDeck_Post_Type::TAX_CAT !== $screen->id || ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$terms = get_terms(
			array(
				'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
				'hide_empty' => false,
			)
		);
		if ( ! is_array( $terms ) || ! $terms ) {
			return;
		}
		// count is direct filings only. A parent whose documents all sit in
		// sub-categories renders as a folder (the ancestors are hung on
		// deliberately), so it is not empty for this purpose.
		$by_parent = array();
		foreach ( $terms as $term ) {
			$by_parent[ (int) $term->parent ][] = $term;
		}
		$holds = function ( $term ) use ( &$holds, $by_parent ) {
			if ( (int) $term->count > 0 ) {
				return true;
			}
			foreach ( isset( $by_parent[ (int) $term->term_id ] ) ? $by_parent[ (int) $term->term_id ] : array() as $child ) {
				if ( $holds( $child ) ) {
					return true;
				}
			}
			return false;
		};
		$empty = 0;
		foreach ( $terms as $term ) {
			if ( ! $holds( $term ) ) {
				++$empty;
			}
		}
		if ( ! $empty ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s %s</p></div>',
			esc_html( sprintf( /* translators: %d: number of categories */ _n( '%d category has no published documents.', '%d categories have no published documents.', $empty, 'filedeck' ), $empty ) ),
			esc_html__( 'Empty categories never appear in a library — not as a filter, not as a folder — until a document is filed in them.', 'filedeck' )
		);
	}

	/**
	 * Create the copy and open it for editing.
	 *
	 * The copy is always a DRAFT, whatever the original was. A duplicate that
	 * published itself would put an unedited "(copy)" of somebody's document
	 * straight into the live library — and, if the original was restricted, in
	 * front of whoever the copy's rules happened to admit.
	 */
	public static function handle_duplicate() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		check_admin_referer( 'filedeck_duplicate_' . $post_id );

		$post = $post_id ? get_post( $post_id ) : null;
		$type = get_post_type_object( FileDeck_Post_Type::POST_TYPE );
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type
			|| ! $type || ! current_user_can( $type->cap->create_posts ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You cannot duplicate this document.', 'filedeck' ), '', array( 'response' => 403 ) );
		}

		$new_id = wp_insert_post(
			array(
				'post_type'      => FileDeck_Post_Type::POST_TYPE,
				'post_status'    => 'draft',
				/* translators: %s: original document title */
				'post_title'     => sprintf( __( '%s (copy)', 'filedeck' ), $post->post_title ),
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'menu_order'     => $post->menu_order,
				'comment_status' => $post->comment_status,
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			wp_die( esc_html( $new_id->get_error_message() ), '', array( 'response' => 500 ) );
		}

		// Taxonomies, including any registered later by an add-on.
		// The copy sits wherever the original sits, hidden categories included:
		// these are the original's categories, not a choice this user made
		// (FileDeck_Access::guard_filed_terms()).
		FileDeck_Access::trusted_filing(
			static function () use ( $post_id, $new_id ) {
				foreach ( get_object_taxonomies( FileDeck_Post_Type::POST_TYPE ) as $tax ) {
					$terms = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'ids' ) );
					if ( $terms && ! is_wp_error( $terms ) ) {
						wp_set_object_terms( $new_id, $terms, $tax );
					}
				}
			}
		);

		self::duplicate_meta( $post_id, $new_id );

		wp_safe_redirect( (string) get_edit_post_link( $new_id, 'raw' ) );
		exit;
	}

	/**
	 * Copy a document's meta onto its duplicate, minus the things that must
	 * not be inherited.
	 *
	 * Counters would hand the copy the original's history; the checksum and
	 * page map describe a file this copy has not been through; the
	 * acknowledgment and notification records belong to the original's
	 * audience. The import provenance names the source item the ORIGINAL was
	 * made from: a copy carrying it would answer that item's old links and
	 * count as the item's import on a re-run.
	 *
	 * @param int $post_id Original document ID.
	 * @param int $new_id  The duplicate.
	 */
	public static function duplicate_meta( $post_id, $new_id ) {
		$skip = array(
			'_filedeck_downloads',
			'_filedeck_views',
			'_filedeck_checksum',
			'_filedeck_page_map',
			'_filedeck_assign_notified',
			'_filedeck_area_notified',
			'_filedeck_client_notify_pending',
			FileDeck_Legacy_Links::SRC_META,
			FileDeck_Post_Type::LINK_WRITER_META, // the copy's link is recorded as written by whoever duplicates it
			'_edit_lock',
			'_edit_last',
		);
		/**
		 * Meta keys a duplicate must not inherit.
		 *
		 * @param string[] $skip    Keys to drop.
		 * @param int      $post_id Original document ID.
		 */
		$skip = (array) apply_filters( 'filedeck_duplicate_skip_meta', $skip, $post_id );

		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			if ( in_array( $key, $skip, true ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				add_post_meta( $new_id, $key, maybe_unserialize( $value ) );
			}
		}
	}

	/**
	 * Render category / tag / file-type filter dropdowns above the list.
	 *
	 * @param string $post_type Current post type.
	 */
	public static function list_filters( $post_type ) {
		if ( FileDeck_Post_Type::POST_TYPE !== $post_type ) {
			return;
		}

		// Category + tag term dropdowns.
		foreach ( array(
			FileDeck_Post_Type::TAX_CAT => __( 'All categories', 'filedeck' ),
			FileDeck_Post_Type::TAX_TAG => __( 'All tags', 'filedeck' ),
		) as $tax => $label ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$current = isset( $_GET[ $tax ] ) ? sanitize_title( wp_unslash( $_GET[ $tax ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_dropdown_categories(
				array(
					'taxonomy'         => $tax,
					'name'             => $tax,
					'show_option_all'  => $label,
					'hide_empty'       => false,
					'hierarchical'     => is_taxonomy_hierarchical( $tax ),
					'show_count'       => false,
					// No terms yet: no dropdown, rather than an empty one with no label.
					'hide_if_empty'    => true,
					'orderby'          => 'name',
					'value_field'      => 'slug',
					'selected'         => $current,
					// Not the restricted categories this user may not see named:
					// everyone who may write a document sees this list.
					'exclude'          => FileDeck_Post_Type::TAX_CAT === $tax ? FileDeck_Access::documents_list_hidden_category_ids() : array(),
				)
			);
		}

		// File-type dropdown, built from the types actually present.
		global $wpdb;
		$types = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' ORDER BY meta_value ASC LIMIT 50", '_filedeck_file_type' ) ); // phpcs:ignore WordPress.DB
		if ( $types ) {
			$sel = isset( $_GET['filedeck_type'] ) ? sanitize_text_field( wp_unslash( $_GET['filedeck_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<select name="filedeck_type"><option value="">' . esc_html__( 'All file types', 'filedeck' ) . '</option>';
			foreach ( $types as $t ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $t ), selected( $sel, $t, false ), esc_html( FileDeck_Post_Type::type_label( (string) $t ) ) );
			}
			echo '</select>';
		}
	}

	/**
	 * Apply the file-type filter to the list query (category/tag are handled by
	 * WordPress from their query vars).
	 *
	 * @param WP_Query $query Query.
	 */
	public static function apply_list_filters( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( ! isset( $query->query['post_type'] ) || FileDeck_Post_Type::POST_TYPE !== $query->query['post_type'] ) {
			return;
		}
		if ( ! empty( $_GET['filedeck_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$mq   = (array) $query->get( 'meta_query' );
			$mq[] = array(
				'key'   => '_filedeck_file_type',
				'value' => sanitize_text_field( wp_unslash( $_GET['filedeck_type'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			);
			$query->set( 'meta_query', $mq );
		}
	}

	/**
	 * First-run empty state on the documents list: point at the ways to add
	 * documents and the setup wizard.
	 */
	public static function empty_state_notice() {
		// upload_files, not edit_posts: two of its three links lead to screens
		// that need it, and a contributor would land on "not allowed".
		if ( ! self::is_docs_list() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		// The "Get your library live" checklist offers the same ways in.
		if ( class_exists( 'FileDeck_Onboarding' ) && FileDeck_Onboarding::checklist_showing() ) {
			return;
		}
		// Only when there are genuinely no documents and no active search/filter.
		if ( ! empty( $_GET['s'] ) || ! empty( $_GET['filedeck_type'] ) || ! empty( $_GET[ FileDeck_Post_Type::TAX_CAT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$counts = wp_count_posts( FileDeck_Post_Type::POST_TYPE );
		if ( ( (int) $counts->publish + (int) $counts->draft + (int) $counts->pending + (int) $counts->private ) > 0 ) {
			return;
		}
		$add  = admin_url( 'post-new.php?post_type=' . FileDeck_Post_Type::POST_TYPE );
		// Upload Documents, not the Pro-only Media Library import screen: a free
		// site would answer this link with "not allowed to access this page".
		$bulk = admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=' . FileDeck_Upload::SLUG );
		$wiz  = admin_url( 'admin.php?page=filedeck-setup' );
		echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'No documents yet.', 'filedeck' ) . '</strong> ';
		printf(
			/* translators: 1: add URL, 2: bulk URL, 3: setup URL */
			wp_kses_post( __( '<a href="%1$s">Add your first document</a>, <a href="%2$s">upload several at once</a>, or <a href="%3$s">run the setup wizard</a>.', 'filedeck' ) ),
			esc_url( $add ),
			esc_url( $bulk ),
			esc_url( $wiz )
		);
		echo '</p></div>';
	}

	/**
	 * Warn on the editor when a published document has no file or link.
	 */
	public static function fileless_notice() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || FileDeck_Post_Type::POST_TYPE !== $screen->id || 'post' !== $screen->base ) {
			return;
		}
		$post = get_post();
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		if ( get_post_meta( $post->ID, '_filedeck_file_id', true ) || get_post_meta( $post->ID, '_filedeck_external_url', true ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'This published document has no file or external link, so it will not appear in any library. Add a file or a link in the “Document File” box.', 'filedeck' ) . '</p></div>';
	}

	public static function column_content( $column, $post_id ) {
		switch ( $column ) {
			case 'filedeck_type':
				$type = (string) get_post_meta( $post_id, '_filedeck_file_type', true );
				if ( '' === $type && get_post_meta( $post_id, '_filedeck_external_url', true ) ) {
					echo esc_html__( 'LINK', 'filedeck' );
				} else {
					echo esc_html( FileDeck_Post_Type::type_label( $type ) );
				}
				break;
			case 'filedeck_size':
				echo esc_html( FileDeck_Post_Type::format_size( (int) get_post_meta( $post_id, '_filedeck_file_size', true ) ) );
				break;
			case 'filedeck_downloads':
				echo esc_html( (string) (int) get_post_meta( $post_id, '_filedeck_downloads', true ) );
				break;
		}
	}

	/**
	 * Documents-list screen script (bulk recategorize picker), attached via
	 * wp_add_inline_script(); the markup template prints on admin_footer.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_list( $hook ) {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || FileDeck_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}
		wp_register_script( 'filedeck-admin-list', false, array(), FILEDECK_VERSION, true );
		wp_enqueue_script( 'filedeck-admin-list' );
		wp_add_inline_script( 'filedeck-admin-list', self::list_js() );
	}

	/**
	 * The bulk recategorize picker behaviour.
	 *
	 * @return string
	 */
	public static function list_js() {
		return <<<'JS'
( function () {
	var tpl = document.getElementById( 'fdk-bulk-cat-tpl' );
	if ( ! tpl ) { return; }
	var sel = tpl.querySelector( 'select' );
	var picks = [];
	document.querySelectorAll( '.bulkactions' ).forEach( function ( bar, i ) {
		var action = bar.querySelector( 'select[name="action"], select[name="action2"]' );
		if ( ! action ) { return; }
		var pick = sel.cloneNode( true );
		pick.id = 'filedeck_bulk_cat_' + i;
		pick.style.display = 'none';
		pick.style.marginLeft = '4px';
		action.parentNode.insertBefore( pick, action.nextSibling );
		picks.push( pick );
		function toggle() { pick.style.display = ( action.value === 'filedeck_assign_cat' ) ? '' : 'none'; }
		action.addEventListener( 'change', toggle );
		toggle();
		// The top and bottom bars both submit a picker under one name, and the
		// later one wins: keep them equal, or the untouched bottom picker's
		// "— category —" cancels the choice made at the top.
		pick.addEventListener( 'change', function () {
			picks.forEach( function ( other ) { other.value = pick.value; } );
		} );
	} );
	tpl.parentNode.removeChild( tpl );
} )();
JS;
	}
}
