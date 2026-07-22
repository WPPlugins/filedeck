<?php
/**
 * QR codes for documents (free).
 *
 * A QR code that resolves to a document's page — for printed noticeboards,
 * site-safety posters, waiting rooms. Rendered client-side from a bundled,
 * offline QR library (no external calls). When supersede/evergreen links land,
 * the same URL keeps pointing at the current version, so a printed poster never
 * goes stale.
 *
 * Surfaces: a `[filedeck_qr]` shortcode and a printable/downloadable QR on the
 * document edit screen.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Document QR codes.
 */
class FileDeck_QR {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_shortcode( 'filedeck_qr', array( __CLASS__, 'shortcode' ) );
		add_action( 'add_meta_boxes_' . FileDeck_Post_Type::POST_TYPE, array( __CLASS__, 'add_metabox' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin' ) );
	}

	/**
	 * Register (once) the QR scripts.
	 */
	protected static function register() {
		if ( wp_script_is( 'filedeck-qr', 'registered' ) ) {
			return;
		}
		wp_register_script(
			'filedeck-qrcode',
			FILEDECK_URL . 'assets/js/vendor/qrcode.js',
			array(),
			'1.4.4',
			true
		);
		wp_register_script(
			'filedeck-qr',
			FILEDECK_URL . 'assets/js/filedeck-qr.js',
			array( 'filedeck-qrcode' ),
			FILEDECK_VERSION,
			true
		);
	}

	/**
	 * Enqueue the QR scripts.
	 */
	protected static function enqueue() {
		self::register();
		wp_enqueue_script( 'filedeck-qrcode' );
		wp_enqueue_script( 'filedeck-qr' );
	}

	/**
	 * The URL a document's QR should resolve to (its page).
	 *
	 * @param int $doc_id Document ID.
	 * @return string
	 */
	public static function target_url( $doc_id ) {
		// Prefer the evergreen /d/{slug} link so a printed QR always resolves to
		// the current (non-superseded) version.
		if ( class_exists( 'FileDeck_Supersede' ) ) {
			$evergreen = FileDeck_Supersede::evergreen_url( $doc_id );
			if ( $evergreen ) {
				return $evergreen;
			}
		}
		return (string) get_permalink( $doc_id );
	}

	/**
	 * Markup for a QR element (rendered client-side).
	 *
	 * @param string $url      Target URL.
	 * @param array  $args     download (bool), label, size, filename.
	 * @return string
	 */
	protected static function markup( $url, $args = array() ) {
		$attrs = array(
			'class'      => 'fdk-qr',
			'data-url'   => esc_url( $url ),
			'data-label' => isset( $args['label'] ) ? $args['label'] : __( 'QR code', 'filedeck' ),
			'data-size'  => isset( $args['size'] ) ? (string) absint( $args['size'] ) : '180',
		);
		if ( ! empty( $args['download'] ) ) {
			$attrs['data-download'] = __( 'Download PNG', 'filedeck' );
			$attrs['data-filename'] = isset( $args['filename'] ) ? $args['filename'] : 'filedeck-qr';
		}

		$out = '<div';
		foreach ( $attrs as $k => $v ) {
			$out .= ' ' . $k . '="' . esc_attr( $v ) . '"';
		}
		$out .= '></div>';
		return $out;
	}

	/**
	 * `[filedeck_qr id="123" size="180" download="0"]` shortcode.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'       => get_the_ID(),
				'size'     => 180,
				'download' => 0,
			),
			$atts,
			'filedeck_qr'
		);

		$doc_id = absint( $atts['id'] );
		if ( ! $doc_id || FileDeck_Post_Type::POST_TYPE !== get_post_type( $doc_id ) ) {
			return '';
		}

		// Never render a QR (which embeds the title + permalink) for a document
		// the current visitor can't view.
		if ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $doc_id ) ) {
			return '';
		}

		self::enqueue();
		return self::markup(
			self::target_url( $doc_id ),
			array(
				'label'    => get_the_title( $doc_id ),
				'size'     => absint( $atts['size'] ),
				'download' => ! empty( $atts['download'] ),
				'filename' => 'qr-' . $doc_id,
			)
		);
	}

	/**
	 * Add the QR metabox on the document edit screen.
	 */
	public static function add_metabox() {
		add_meta_box(
			'filedeck-qr',
			__( 'Document QR code', 'filedeck' ),
			array( __CLASS__, 'render_metabox' ),
			FileDeck_Post_Type::POST_TYPE,
			'side',
			'default'
		);
	}

	/**
	 * Render the QR metabox (with a download-for-print button).
	 *
	 * @param WP_Post $post Document.
	 */
	public static function render_metabox( $post ) {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html__( 'Save the document to generate its QR code.', 'filedeck' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Print this on a noticeboard or poster — it opens this document when scanned.', 'filedeck' ) . '</p>';
		// markup() escapes every attribute value with esc_attr(); the assembled
		// markup is echoed directly so the data-* attributes the QR script reads
		// aren't stripped.
		$markup = self::markup(
			self::target_url( $post->ID ),
			array(
				'label'    => get_the_title( $post ),
				'size'     => 200,
				'download' => true,
				'filename' => 'qr-' . $post->ID,
			)
		);
		echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes every value with esc_attr().
	}

	/**
	 * Enqueue QR scripts on the document edit screen.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue_admin( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		if ( get_post_type() !== FileDeck_Post_Type::POST_TYPE ) {
			return;
		}
		self::enqueue();
	}
}
