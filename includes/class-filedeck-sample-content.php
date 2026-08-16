<?php
/**
 * One-click sample library (free).
 *
 * The setup wizard used to end at "Add your first document" — the single
 * highest-friction step there is. Someone who has just installed a document
 * library plugin has to go and find a PDF before they can see anything at all
 * work, and a plugin that has shown you nothing is a plugin you deactivate.
 *
 * This turns that step into a 30-second success moment: nine documents in three
 * categories, with real, valid PDFs, so search, filtering, thumbnails, download
 * counting and every layout have something to act on immediately.
 *
 * Two properties matter more than the content itself:
 *
 * 1. THE FILES ARE REAL PDFs, NOT PLACEHOLDERS. Each is generated as a genuine
 *    one-page PDF with a correct cross-reference table, so it opens in a
 *    browser, thumbnails through Imagick where available, and yields text to
 *    the content-search indexer. A demo whose downloads 404 or whose search
 *    finds nothing would argue against the product, not for it.
 *
 * 2. IT IS COMPLETELY REMOVABLE. Every document, attachment and category is
 *    tagged, and Remove deletes exactly those — never a real document that
 *    happens to share a title, and never a category the user has since put
 *    their own documents in.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installs and removes the sample library.
 */
class FileDeck_Sample_Content {

	/**
	 * Marks a post, attachment or term as sample content.
	 */
	const MARKER = '_filedeck_sample';

	/**
	 * Hook registrations (admin only).
	 */
	public static function init() {
		add_action( 'admin_post_filedeck_sample_install', array( __CLASS__, 'handle_install' ) );
		add_action( 'admin_post_filedeck_sample_remove', array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Outcome notices, plus a standing reminder on the document list that the
	 * sample documents are samples. Without that reminder someone can quite
	 * reasonably mistake them for real content and delete them one at a time.
	 */
	public static function notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . FileDeck_Post_Type::POST_TYPE !== $screen->id ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Read-only display flag off a redirect we issued ourselves; the actions
		// themselves are nonce-checked in guard().
		$notice = isset( $_GET['filedeck_notice'] ) ? sanitize_key( wp_unslash( $_GET['filedeck_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'sample-added' === $notice ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Sample library added. Open a library page to try search, filters and the layouts.', 'filedeck' )
			);
		} elseif ( 'sample-removed' === $notice ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Sample documents removed.', 'filedeck' )
			);
		}

		if ( self::is_installed() ) {
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Some of these documents are FileDeck samples, here so you have something to look at.', 'filedeck' ),
				esc_url( self::remove_url() ),
				esc_html__( 'Remove sample documents', 'filedeck' )
			);
			return;
		}

		// The empty state is the other moment this is worth offering: someone
		// who skipped the wizard, or cleared the samples and changed their mind,
		// is otherwise looking at an empty table with no way back to it.
		if ( 'sample-removed' === $notice || self::has_any_documents() ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'No documents yet. You can load a sample library to try search, filters and the layouts before adding your own files.', 'filedeck' ),
			esc_url( self::install_url() ),
			esc_html__( 'Load sample library', 'filedeck' )
		);
	}

	/**
	 * Front-end banner for admins when a rendered library is showing sample
	 * documents. The wp-admin notice above lives on the documents-list screen,
	 * which a page-builder-first user never visits — a real customer shipped
	 * the samples to a public downloads page without ever seeing it.
	 *
	 * Capability-checked at render time, so cached anonymous HTML never
	 * contains it; at most one banner per page however many libraries render.
	 *
	 * @param array $docs Doc data rows as assembled by the renderer.
	 * @return string Banner HTML, or ''.
	 */
	public static function front_notice( $docs ) {
		static $done = false;
		if ( $done || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		$has_sample = false;
		foreach ( (array) $docs as $d ) {
			if ( ! empty( $d['id'] ) && get_post_meta( (int) $d['id'], self::MARKER, true ) ) {
				$has_sample = true;
				break;
			}
		}
		if ( ! $has_sample ) {
			return '';
		}
		$done = true;
		return '<div class="fdk-sample-notice" role="status">'
			. '<strong>' . esc_html__( 'Visitors are seeing FileDeck’s sample documents.', 'filedeck' ) . '</strong> '
			. esc_html__( 'Only administrators see this note.', 'filedeck' ) . ' '
			. '<a href="' . esc_url( admin_url( 'post-new.php?post_type=' . FileDeck_Post_Type::POST_TYPE ) ) . '">' . esc_html__( 'Add your own documents', 'filedeck' ) . '</a> '
			. esc_html__( 'or', 'filedeck' ) . ' '
			. '<a href="' . esc_url( self::remove_url() ) . '">' . esc_html__( 'remove the samples', 'filedeck' ) . '</a>.'
			. '</div>';
	}

	/**
	 * Whether the site has any documents at all (of any status).
	 *
	 * @return bool
	 */
	protected static function has_any_documents() {
		$ids = get_posts(
			array(
				'post_type'   => FileDeck_Post_Type::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		return ! empty( $ids );
	}

	/**
	 * The sample library: category => list of [title, description, body text].
	 *
	 * Deliberately generic office documents — every FileDeck audience recognises
	 * a handbook and an expense form, and nothing here implies an industry the
	 * site is not in.
	 *
	 * @return array<string,array<int,array<int,string>>>
	 */
	protected static function library() {
		return array(
			__( 'Policies', 'filedeck' ) => array(
				array( __( 'Employee Handbook', 'filedeck' ), __( 'Working hours, leave, expenses and the everyday policies staff ask about most.', 'filedeck' ) ),
				array( __( 'Code of Conduct', 'filedeck' ), __( 'The standards everyone is expected to meet, and how to raise a concern.', 'filedeck' ) ),
				array( __( 'Remote Working Policy', 'filedeck' ), __( 'Eligibility, equipment and expectations for working away from the office.', 'filedeck' ) ),
			),
			__( 'Forms', 'filedeck' )    => array(
				array( __( 'Expense Claim Form', 'filedeck' ), __( 'Submit travel, subsistence and out-of-pocket costs for approval.', 'filedeck' ) ),
				array( __( 'Leave Request Form', 'filedeck' ), __( 'Request annual leave, unpaid leave or a change to working pattern.', 'filedeck' ) ),
				array( __( 'Equipment Request Form', 'filedeck' ), __( 'Ask for a laptop, monitor, phone or accessibility equipment.', 'filedeck' ) ),
			),
			__( 'Reports', 'filedeck' )  => array(
				array( __( 'Annual Report', 'filedeck' ), __( 'The year in review: performance, highlights and what comes next.', 'filedeck' ) ),
				array( __( 'Financial Summary', 'filedeck' ), __( 'Headline figures and commentary for the most recent quarter.', 'filedeck' ) ),
				array( __( 'Sustainability Review', 'filedeck' ), __( 'Energy, waste and travel reporting against our published targets.', 'filedeck' ) ),
			),
		);
	}

	/**
	 * Whether any sample content is currently installed.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		return self::count() > 0;
	}

	/**
	 * How many sample documents exist.
	 *
	 * @return int
	 */
	public static function count() {
		$ids = get_posts(
			array(
				'post_type'        => FileDeck_Post_Type::POST_TYPE,
				'post_status'      => 'any',
				'numberposts'      => 100,
				'fields'           => 'ids',
				'meta_key'         => self::MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a one-off admin check, not a front-end query.
				'suppress_filters' => false,
			)
		);
		return is_array( $ids ) ? count( $ids ) : 0;
	}

	/**
	 * Create the sample library. Idempotent: does nothing if already installed.
	 *
	 * @return int Number of documents created.
	 */
	public static function install() {
		if ( self::is_installed() ) {
			return 0;
		}

		$created = 0;
		foreach ( self::library() as $category => $documents ) {
			$term_id = self::ensure_category( $category );

			foreach ( $documents as $doc ) {
				list( $title, $description ) = $doc;

				$post_id = wp_insert_post(
					array(
						'post_type'    => FileDeck_Post_Type::POST_TYPE,
						'post_status'  => 'publish',
						'post_title'   => $title,
						'post_excerpt' => $description,
					),
					true
				);
				if ( is_wp_error( $post_id ) || ! $post_id ) {
					continue;
				}

				update_post_meta( $post_id, self::MARKER, 1 );

				if ( $term_id ) {
					wp_set_object_terms( $post_id, array( $term_id ), FileDeck_Post_Type::TAX_CAT, false );
				}

				$attachment_id = self::create_pdf( $title, $description, $post_id );
				if ( $attachment_id ) {
					update_post_meta( $attachment_id, self::MARKER, 1 );
					update_post_meta( $post_id, '_filedeck_file_id', $attachment_id );
					if ( method_exists( 'FileDeck_Post_Type', 'capture_file_meta' ) ) {
						FileDeck_Post_Type::capture_file_meta( $post_id );
					}
				}

				++$created;
			}
		}

		if ( $created ) {
			// Permanent "was ever loaded" marker for the telemetry wave gates —
			// is_installed() goes false again once the samples are removed.
			update_option( 'filedeck_sample_loaded', time(), false );
		}

		return $created;
	}

	/**
	 * Delete every piece of sample content — documents, their files, and the
	 * categories, but only categories that are now empty. A user who has filed
	 * their own documents under "Policies" keeps that category.
	 *
	 * @return int Number of documents removed.
	 */
	public static function remove() {
		$post_ids = get_posts(
			array(
				'post_type'   => FileDeck_Post_Type::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => self::MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a one-off admin action.
			)
		);

		$removed = 0;
		foreach ( (array) $post_ids as $post_id ) {
			$attachment_id = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
			// Only delete the file if WE created it. A user who swapped in their
			// own PDF keeps it.
			if ( $attachment_id && get_post_meta( $attachment_id, self::MARKER, true ) ) {
				wp_delete_attachment( $attachment_id, true );
			}
			wp_delete_post( $post_id, true );
			++$removed;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
				'hide_empty' => false,
				'meta_key'   => self::MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a one-off admin action.
				'fields'     => 'ids',
			)
		);
		foreach ( (array) $terms as $term_id ) {
			if ( self::term_has_documents( (int) $term_id ) ) {
				// Kept, because the user put their own documents in it — but it
				// is no longer ours, so drop the marker.
				delete_term_meta( $term_id, self::MARKER );
			} else {
				wp_delete_term( $term_id, FileDeck_Post_Type::TAX_CAT );
			}
		}

		return $removed;
	}

	/**
	 * Whether a category still holds any document, in ANY status.
	 *
	 * $term->count is PUBLISH-only, so it read 0 for a category whose only
	 * remaining members were the user's own drafts or pending documents — and
	 * removing the sample library then deleted that category out from under
	 * them, unfiling work they had filed by hand.
	 *
	 * include_children is false deliberately: wp_delete_term() re-parents a
	 * term's children rather than deleting them, so a child's contents are not
	 * the parent's business.
	 *
	 * @param int $term_id Category term ID.
	 * @return bool
	 */
	protected static function term_has_documents( $term_id ) {
		$ids = get_posts(
			array(
				'post_type'   => FileDeck_Post_Type::POST_TYPE,
				// Every status, including trash and auto-draft — the same idiom
				// filedeck_uninstall_cleanup() uses. Restoring a trashed
				// document has to restore its filing with it.
				'post_status' => array_keys( get_post_stati() ),
				'numberposts' => 1,
				'fields'      => 'ids',
				'tax_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a one-off admin action.
					array(
						'taxonomy'         => FileDeck_Post_Type::TAX_CAT,
						'field'            => 'term_id',
						'terms'            => (int) $term_id,
						'include_children' => false,
					),
				),
			)
		);
		return ! empty( $ids );
	}

	/**
	 * Find or create a sample category.
	 *
	 * @param string $name Category name.
	 * @return int Term ID, or 0.
	 */
	protected static function ensure_category( $name ) {
		$existing = get_term_by( 'name', $name, FileDeck_Post_Type::TAX_CAT );
		if ( $existing && ! is_wp_error( $existing ) ) {
			// Reuse a category the user already has — but do not mark it as
			// sample content, or removing the samples would offer to delete it.
			return (int) $existing->term_id;
		}

		$created = wp_insert_term( $name, FileDeck_Post_Type::TAX_CAT );
		if ( is_wp_error( $created ) ) {
			return 0;
		}
		$term_id = (int) $created['term_id'];
		add_term_meta( $term_id, self::MARKER, 1 );
		return $term_id;
	}

	/**
	 * Write a real, valid one-page PDF into the Media Library.
	 *
	 * @param string $title       Document title, drawn on the page.
	 * @param string $description Description, drawn under the title.
	 * @param int    $parent      Document to attach it to.
	 * @return int Attachment ID, or 0.
	 */
	protected static function create_pdf( $title, $description, $parent ) {
		$pdf      = self::build_pdf( $title, $description );
		$filename = sanitize_file_name( strtolower( str_replace( ' ', '-', $title ) ) . '.pdf' );

		$upload = wp_upload_bits( $filename, null, $pdf );
		if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return 0;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'application/pdf',
				'post_title'     => $title,
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$upload['file'],
			$parent
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );

		return (int) $attachment_id;
	}

	/**
	 * Build a valid one-page PDF containing the given text.
	 *
	 * Written out by hand rather than pulled from a library: FileDeck ships no
	 * PDF dependency, and a demo file has to be genuinely well-formed — byte
	 * offsets in the cross-reference table and all — or browsers refuse it and
	 * the text layer never reaches the search indexer.
	 *
	 * @param string $title    Heading text.
	 * @param string $subtitle Body text.
	 * @return string PDF bytes.
	 */
	protected static function build_pdf( $title, $subtitle ) {
		$esc = static function ( $text ) {
			// PDF string literals escape backslash and both parentheses; the
			// base-14 fonts are Latin-1, so anything else is transliterated.
			$text = wp_strip_all_tags( (string) $text );
			$text = remove_accents( $text );
			$text = preg_replace( '/[^\x20-\x7E]/', '', $text );
			return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), (string) $text );
		};

		$heading = $esc( $title );
		$body    = $esc( $subtitle );
		$footer  = $esc( __( 'Sample document created by FileDeck. Safe to delete.', 'filedeck' ) );

		$stream = "BT\n/F1 22 Tf\n72 760 Td\n(" . $heading . ") Tj\nET\n"
			. "BT\n/F1 12 Tf\n72 730 Td\n(" . $body . ") Tj\nET\n"
			. "BT\n/F1 10 Tf\n72 80 Td\n(" . $footer . ") Tj\nET\n";

		$objects   = array();
		$objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
		$objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
		$objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>";
		$objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
		$objects[] = "<< /Length " . strlen( $stream ) . " >>\nstream\n" . $stream . "endstream";

		$pdf     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $i => $body_obj ) {
			$offsets[] = strlen( $pdf );
			$pdf      .= ( $i + 1 ) . " 0 obj\n" . $body_obj . "\nendobj\n";
		}

		$xref_at = strlen( $pdf );
		$count   = count( $objects ) + 1;

		$pdf .= "xref\n0 " . $count . "\n";
		$pdf .= "0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$pdf .= str_pad( (string) $offset, 10, '0', STR_PAD_LEFT ) . " 00000 n \n";
		}
		$pdf .= "trailer\n<< /Size " . $count . " /Root 1 0 R >>\nstartxref\n" . $xref_at . "\n%%EOF\n";

		return $pdf;
	}

	/**
	 * admin-post: install the sample library.
	 */
	public static function handle_install() {
		self::guard( 'filedeck_sample_install' );
		$created = self::install();
		// Loading samples from the setup wizard counts as finishing it — the
		// library now has content, so the "finish setup" reminder would be noise.
		if ( ! empty( $_GET['filedeck_setup'] ) && class_exists( 'FileDeck_Onboarding' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() verified the nonce above.
			FileDeck_Onboarding::mark_done( 'completed' );
		}
		self::back( $created ? 'sample-added' : 'sample-exists' );
	}

	/**
	 * admin-post: remove the sample library.
	 */
	public static function handle_remove() {
		self::guard( 'filedeck_sample_remove' );
		self::remove();
		self::back( 'sample-removed' );
	}

	/**
	 * Capability + nonce check shared by both actions.
	 *
	 * @param string $action Nonce action.
	 */
	protected static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to the document list with a notice flag.
	 *
	 * @param string $notice Notice slug.
	 */
	protected static function back( $notice ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'       => FileDeck_Post_Type::POST_TYPE,
					'filedeck_notice' => $notice,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * URL for the install action.
	 *
	 * @param array $args Extra query args to carry through (e.g. the wizard flag).
	 * @return string
	 */
	public static function install_url( $args = array() ) {
		$url = admin_url( 'admin-post.php?action=filedeck_sample_install' );
		if ( $args ) {
			$url = add_query_arg( $args, $url );
		}
		return wp_nonce_url( $url, 'filedeck_sample_install' );
	}

	/**
	 * URL for the remove action.
	 *
	 * @return string
	 */
	public static function remove_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_sample_remove' ), 'filedeck_sample_remove' );
	}
}
