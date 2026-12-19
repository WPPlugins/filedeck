<?php
/**
 * "Request an accessible version" on document pages (free).
 *
 * A public body that publishes a PDF is expected to provide it in a format a
 * disabled reader can use when one asks (ADA Title II in the US, the European
 * Accessibility Act and the public-sector web accessibility rules in the EU).
 * The asking is the part a document library can make easy: a link on every
 * document page opens a short form (name, email, the format wanted, an
 * optional message), the request is stored and emailed to the site's team,
 * and Documents → Format requests lists them until each is marked done.
 *
 * Off by default (Settings → Display → Accessible versions): switching it on
 * is a promise to answer, so the site owner makes it.
 *
 * Who can ask: only a visitor who may open the document, so the form, its
 * route and its replies never confirm that a restricted document exists, let
 * alone say what it is called. Abuse is bounded the way FileDeck's other
 * public forms are: a nonce, a honeypot, the shared per-IP throttle and a
 * site-wide daily ceiling on stored requests.
 *
 * The form is an ordinary POST to admin-post.php, so it works with no
 * JavaScript at all; filedeck-format-request.js sends the same fields to the
 * REST route instead and answers in place. Both end in submit(). What the
 * visitor reads — the form, its messages, the format names — lives in
 * FileDeck_Format_Request_Form, so the bundled front-end translations carry
 * those strings without this file's wp-admin and email text.
 *
 * Requests hold personal data, so they are covered by WordPress's personal
 * data exporter and eraser, and the "delete all data" uninstall removes them
 * with every other filedeck_* post type (filedeck_uninstall_cleanup()).
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Accessible-version requests.
 */
class FileDeck_Format_Requests {

	/** Private post type holding the requests (20-character limit). */
	const POST_TYPE = 'filedeck_format_req';

	/** Admin screen slug. */
	const PAGE = 'filedeck-format-requests';

	/** Query argument the no-JavaScript form comes back to the page with. */
	const QUERY_ARG = 'filedeck_request';

	/** Request meta. */
	const META_DOC     = '_filedeck_fr_doc';
	const META_NAME    = '_filedeck_fr_name';
	const META_EMAIL   = '_filedeck_fr_email';
	const META_FORMAT  = '_filedeck_fr_format';
	const META_MESSAGE = '_filedeck_fr_message';
	const META_STATUS  = '_filedeck_fr_status';
	const META_CLOSED  = '_filedeck_fr_closed';
	const META_MAILED  = '_filedeck_fr_mailed';

	/**
	 * Attempts one address may make per window. Every attempt counts, refused
	 * ones included, so a script cannot probe the form for free; a person
	 * asking for two or three documents never comes near it.
	 */
	const RATE_MAX    = 5;
	const RATE_WINDOW = 600;

	/** Longest name / message stored, in characters. */
	const NAME_MAX    = 200;
	const MESSAGE_MAX = 2000;

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		// After the view-only module (10) has replaced the block and the Pro
		// share button / feedback (20) have joined it: the request link is the
		// last thing in the download area.
		add_filter( 'filedeck_single_download_html', array( __CLASS__, 'single_html' ), 30, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_action( 'admin_post_filedeck_format_request', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_post_nopriv_filedeck_format_request', array( __CLASS__, 'handle_post' ) );
		// Managing requests is for signed-in staff only: no nopriv hook.
		add_action( 'admin_post_filedeck_format_request_update', array( __CLASS__, 'handle_update' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		// Registered whether or not the form is on: requests sent while it was
		// on still have to be exportable and erasable after it is switched off.
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * The private post type. No UI, no REST, no rewrite, kept out of WXR
	 * exports (it is personal data, not content) and out of the user-deletion
	 * sweep (a request is the site's record, and erasing it is the privacy
	 * eraser's job, by email).
	 */
	public static function register() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'           => array(
					'name'          => __( 'Format requests', 'filedeck' ),
					'singular_name' => __( 'Format request', 'filedeck' ),
				),
				'public'           => false,
				'show_ui'          => false,
				'show_in_rest'     => false,
				'rewrite'          => false,
				'query_var'        => false,
				'can_export'       => false,
				'delete_with_user' => false,
				'supports'         => array( 'title' ),
				// The requests screen's capability, for every capability: a
				// request is titled with the visitor's email address, which is
				// not an Editor's to read over XML-RPC unless the site lets
				// Editors answer requests (FD-1130-M7).
				'capability_type'  => self::POST_TYPE,
				'capabilities'     => FileDeck_Post_Type::record_capabilities( self::capability() ),
				'map_meta_cap'     => false,
			)
		);
	}

	/**
	 * Whether the form is switched on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$s = FileDeck_Settings::get();
		return ! empty( $s['format_requests'] );
	}

	/**
	 * Whether the current visitor may ask for an accessible version of a
	 * document: the form is on, and the document is one this visitor can open
	 * right now — the same tests the document page applies before it draws a
	 * Download button (FileDeck_Single::append_download()), with no side
	 * effects (lifecycle_state(), not validate(): see the note there).
	 *
	 * The ONE rule for the link, the form and the routes, so none of them can
	 * be talked into accepting a request the page would not have offered.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function offered_for( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! self::enabled() ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return false;
		}
		if ( post_password_required( $post ) || ! FileDeck_Access::can_view( $post_id ) ) {
			return false;
		}
		if ( '' !== FileDeck_REST::lifecycle_state( $post_id ) ) {
			return false;
		}
		return (int) get_post_meta( $post_id, '_filedeck_file_id', true ) > 0
			|| '' !== (string) get_post_meta( $post_id, '_filedeck_external_url', true );
	}

	/**
	 * Nonce action for one document's form.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function nonce_action( $post_id ) {
		return 'filedeck_format_request_' . (int) $post_id;
	}

	/**
	 * The result code for a refusal.
	 *
	 * @param WP_Error $error Refusal from submit().
	 * @return string
	 */
	public static function result_code( $error ) {
		$map  = array(
			'filedeck_rate_limited' => 'busy',
			'filedeck_fr_busy'      => 'busy',
			'filedeck_fr_expired'   => 'expired',
			'filedeck_fr_name'      => 'name',
			'filedeck_fr_email'     => 'email',
			'filedeck_fr_format'    => 'format',
			'filedeck_not_found'    => 'unavailable',
		);
		$code = is_wp_error( $error ) ? (string) $error->get_error_code() : '';
		return isset( $map[ $code ] ) ? $map[ $code ] : 'failed';
	}

	/**
	 * A refusal.
	 *
	 * @param string $code   Error code.
	 * @param string $result Result code for notice_text().
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	protected static function refuse( $code, $result, $status ) {
		return new WP_Error( $code, FileDeck_Format_Request_Form::notice_text( $result ), array( 'status' => (int) $status ) );
	}

	/**
	 * Append the request link + form to a document page's download block.
	 *
	 * The filter only runs for a visitor who may open the document (see
	 * FileDeck_Single::append_download()); offered_for() asks again because
	 * the filter is public and anything can call it.
	 *
	 * @param string $html    Download-block HTML.
	 * @param int    $post_id Document ID.
	 * @return string
	 */
	public static function single_html( $html, $post_id ) {
		if ( ! self::offered_for( $post_id ) ) {
			return $html;
		}
		return $html . FileDeck_Format_Request_Form::html( (int) $post_id );
	}

	/**
	 * The form's script, on document pages while the form is on. Where it
	 * sends a request comes from here, never from the markup: the form sits
	 * under the document's own Author-written content, where kses keeps any
	 * class or data-* attribute an Author writes (FileDeck_Assets::endpoints()).
	 */
	public static function assets() {
		if ( ! self::enabled() || ! is_singular( FileDeck_Post_Type::POST_TYPE ) ) {
			return;
		}
		wp_enqueue_script(
			'filedeck-format-request',
			FILEDECK_URL . 'assets/js/filedeck-format-request.js',
			array(),
			FILEDECK_VERSION,
			true
		);
		wp_localize_script(
			'filedeck-format-request',
			'filedeckFormatRequest',
			array(
				'url'       => esc_url_raw( rest_url( 'filedeck/v1/format-request' ) ),
				// A signed-in visitor's form nonce is theirs; without the REST
				// nonce the route would run as nobody and refuse it.
				'restNonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'i18n'      => FileDeck_Format_Request_Form::script_strings(),
			)
		);
	}

	/**
	 * The REST route the script posts to.
	 */
	public static function routes() {
		register_rest_route(
			'filedeck/v1',
			'/format-request',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_submit' ),
				// Public by design: visitors send the form. submit() checks the
				// nonce, the honeypot, the throttle and offered_for().
				'permission_callback' => '__return_true',
				'args'                => array(
					'filedeck_fr_doc'     => array( 'type' => 'integer' ),
					'filedeck_fr_nonce'   => array( 'type' => 'string' ),
					'filedeck_fr_name'    => array( 'type' => 'string' ),
					'filedeck_fr_email'   => array( 'type' => 'string' ),
					'filedeck_fr_format'  => array( 'type' => 'string' ),
					'filedeck_fr_message' => array( 'type' => 'string' ),
					'filedeck_fr_hp'      => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * REST: send a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_submit( $request ) {
		$result = self::submit( $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => FileDeck_Format_Request_Form::notice_text( 'sent' ),
			),
			200
		);
	}

	/**
	 * admin-post.php: the same request without JavaScript, then back to the
	 * document page with the result.
	 */
	public static function handle_post() {
		// submit() verifies the form's own nonce and sanitizes every field;
		// the document ID read here only decides where the visitor goes back.
		$fields = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above.
		$fields = is_array( $fields ) ? $fields : array();
		$doc    = isset( $fields['filedeck_fr_doc'] ) && is_scalar( $fields['filedeck_fr_doc'] ) ? absint( $fields['filedeck_fr_doc'] ) : 0;

		// Decided before the submission and never from anything posted: only
		// a document this visitor may open has a page to go back to. A refused
		// one must not be answered with its permalink, which is its slug —
		// usually its title.
		$back = self::offered_for( $doc ) ? (string) get_permalink( $doc ) : '';

		$result = self::submit( $fields );

		if ( '' === $back ) {
			wp_die( esc_html( FileDeck_Format_Request_Form::notice_text( 'unavailable' ) ), '', array( 'response' => 404, 'back_link' => true ) );
		}

		$code = is_wp_error( $result ) ? self::result_code( $result ) : 'sent';
		wp_safe_redirect( add_query_arg( self::QUERY_ARG, $code, $back ) . '#fdk-format-request-' . $doc, 303 );
		exit;
	}

	/**
	 * Validate, store and send one request. Both entry points end here.
	 *
	 * @param array $fields Submitted fields (unslashed).
	 * @return int|WP_Error The stored request's ID, or why it was refused.
	 */
	public static function submit( $fields ) {
		$fields = is_array( $fields ) ? $fields : array();
		$field  = static function ( $key ) use ( $fields ) {
			return ( isset( $fields[ $key ] ) && is_scalar( $fields[ $key ] ) ) ? (string) $fields[ $key ] : '';
		};

		if ( FileDeck_REST::rate_limited( 'format_request', self::RATE_MAX, self::RATE_WINDOW ) ) {
			return self::refuse( 'filedeck_rate_limited', 'busy', 429 );
		}

		// One answer for every document this visitor may not ask about —
		// missing, unpublished, restricted, password-protected, expired, or
		// the form switched off — so the route confirms nothing about any of
		// them. Checked before the nonce for the same reason.
		$doc = absint( $field( 'filedeck_fr_doc' ) );
		if ( ! self::offered_for( $doc ) ) {
			return new WP_Error( 'filedeck_not_found', __( 'Not found.', 'filedeck' ), array( 'status' => 404 ) );
		}

		// A page cached for longer than a nonce lives is the honest way to
		// get here, so the answer says to reload rather than "forbidden".
		if ( ! wp_verify_nonce( $field( 'filedeck_fr_nonce' ), self::nonce_action( $doc ) ) ) {
			return self::refuse( 'filedeck_fr_expired', 'expired', 403 );
		}

		// A refusal the visitor can see, not a silent fake success: a person
		// whose browser filled the hidden field by mistake must learn the
		// request did not go, rather than wait for a reply that never comes.
		if ( '' !== trim( $field( 'filedeck_fr_hp' ) ) ) {
			return self::refuse( 'filedeck_fr_spam', 'failed', 400 );
		}

		$name = trim( mb_substr( sanitize_text_field( $field( 'filedeck_fr_name' ) ), 0, self::NAME_MAX ) );
		if ( '' === $name ) {
			return self::refuse( 'filedeck_fr_name', 'name', 400 );
		}
		$email = strtolower( sanitize_email( $field( 'filedeck_fr_email' ) ) );
		if ( ! is_email( $email ) ) {
			return self::refuse( 'filedeck_fr_email', 'email', 400 );
		}
		$format = sanitize_key( $field( 'filedeck_fr_format' ) );
		if ( ! isset( FileDeck_Format_Request_Form::formats()[ $format ] ) ) {
			return self::refuse( 'filedeck_fr_format', 'format', 400 );
		}
		$message = trim( mb_substr( sanitize_textarea_field( $field( 'filedeck_fr_message' ) ), 0, self::MESSAGE_MAX ) );

		// Site-wide ceiling on stored requests (and the emails each one
		// sends). The per-address throttle bounds one source; this bounds a
		// distributed one. Far above any real demand, and only claimed once a
		// request has passed every other check.
		if ( FileDeck_REST::daily_capped( 'format_request', (int) apply_filters( 'filedeck_format_request_daily_cap', 100 ) ) ) {
			return self::refuse( 'filedeck_fr_busy', 'busy', 429 );
		}

		// wp_insert_post() and the meta it writes both unslash what they are
		// given, and these values are already unslashed: without wp_slash() a
		// backslash in a message ("C:\Reports") would be eaten.
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'private',
					'post_title'   => $email,
					'post_content' => '',
					'meta_input'   => array(
						self::META_DOC     => $doc,
						self::META_NAME    => $name,
						self::META_EMAIL   => $email,
						self::META_FORMAT  => $format,
						// Meta, not post_content: content passes through kses
						// for a visitor without unfiltered_html and would be
						// rewritten.
						self::META_MESSAGE => $message,
						self::META_STATUS  => 'open',
					),
				)
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return self::refuse( 'filedeck_fr_store', 'failed', 500 );
		}
		$id = (int) $id;

		self::notify( $id );

		/**
		 * An accessible-version request was stored and the site's team
		 * emailed. For a help desk, a chat channel or a ticket system.
		 *
		 * @param int    $id     Request ID.
		 * @param int    $doc    Document ID.
		 * @param string $format Format key (see FileDeck_Format_Request_Form::formats()).
		 * @param string $email  Requester's email.
		 */
		do_action( 'filedeck_format_requested', $id, $doc, $format, $email );

		return $id;
	}

	/**
	 * Where requests are emailed: the setting's addresses, else the site
	 * admin email.
	 *
	 * @return string[]
	 */
	public static function recipients() {
		$s   = FileDeck_Settings::get();
		$out = array();
		foreach ( explode( ',', (string) $s['format_requests_email'] ) as $addr ) {
			$addr = sanitize_email( trim( $addr ) );
			if ( is_email( $addr ) ) {
				$out[] = $addr;
			}
		}
		if ( ! $out ) {
			$out[] = (string) get_option( 'admin_email' );
		}
		return $out;
	}

	/**
	 * Email the site's team about a request. Reply-To is the requester, so
	 * answering is one click. Whether it went is recorded: a site whose mail
	 * does not leave the server sees that on the requests screen instead of
	 * believing nobody ever asked.
	 *
	 * @param int $id Request ID.
	 * @return bool Whether wp_mail() accepted it.
	 */
	protected static function notify( $id ) {
		$doc     = (int) get_post_meta( $id, self::META_DOC, true );
		$email   = (string) get_post_meta( $id, self::META_EMAIL, true );
		$message = (string) get_post_meta( $id, self::META_MESSAGE, true );
		$site    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$title   = wp_specialchars_decode( wp_strip_all_tags( get_the_title( $doc ) ), ENT_QUOTES );

		$lines = array(
			__( 'Someone has asked for an accessible version of a document.', 'filedeck' ),
			'',
			/* translators: %s: document title */
			sprintf( __( 'Document: %s', 'filedeck' ), $title ),
			(string) get_permalink( $doc ),
			'',
			/* translators: %s: the format asked for, e.g. "Large print" */
			sprintf( __( 'Format: %s', 'filedeck' ), FileDeck_Format_Request_Form::format_label( (string) get_post_meta( $id, self::META_FORMAT, true ) ) ),
			/* translators: %s: requester's name */
			sprintf( __( 'Name: %s', 'filedeck' ), (string) get_post_meta( $id, self::META_NAME, true ) ),
			/* translators: %s: requester's email address */
			sprintf( __( 'Email: %s', 'filedeck' ), $email ),
		);
		if ( '' !== $message ) {
			$lines[] = '';
			$lines[] = __( 'Message:', 'filedeck' );
			$lines[] = $message;
		}
		$lines[] = '';
		$lines[] = __( 'Reply to this email to answer them. Every request is listed here:', 'filedeck' );
		$lines[] = self::screen_url();

		$sent = (bool) wp_mail(
			self::recipients(),
			/* translators: 1: site name, 2: document title */
			sprintf( __( '[%1$s] Accessible version requested: %2$s', 'filedeck' ), $site, $title ),
			implode( "\n", $lines ),
			// is_email() has already refused anything a header could be
			// smuggled through.
			array( 'Reply-To: ' . $email )
		);
		update_post_meta( $id, self::META_MAILED, $sent ? 1 : 0 );
		return $sent;
	}

	/**
	 * The capability that manages requests: they hold names and email
	 * addresses, so the same one as Leads by default.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filter the capability needed to see and manage format requests
		 * (e.g. 'edit_others_posts' to let Editors answer them).
		 *
		 * @param string $cap Default 'manage_options'.
		 */
		return (string) apply_filters( 'filedeck_format_requests_capability', 'manage_options' );
	}

	/**
	 * The requests screen's URL.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function screen_url( $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => FileDeck_Post_Type::POST_TYPE,
					'page'      => self::PAGE,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * How many requests have a status ('open', 'done', or '' for all).
	 *
	 * @param string $status Status.
	 * @return int
	 */
	public static function count( $status = '' ) {
		$args = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'private',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		);
		if ( '' !== $status ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only count over a small private table.
				array(
					'key'   => self::META_STATUS,
					'value' => $status,
				),
			);
		}
		$q = new WP_Query( $args );
		return (int) $q->found_posts;
	}

	/**
	 * Documents → Format requests, with a count of the open ones. Listed only
	 * while the form is on or requests exist, so the many sites that never
	 * switch it on get no empty screen in their menu.
	 */
	public static function menu() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$open = self::count( 'open' );
		if ( ! self::enabled() && 0 === $open && 0 === self::count() ) {
			return;
		}
		$label = __( 'Format requests', 'filedeck' );
		if ( $open > 0 ) {
			$label .= sprintf(
				' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
				$open,
				esc_html( number_format_i18n( $open ) ),
				/* translators: %s: number of open requests */
				esc_html( sprintf( _n( '%s open request', '%s open requests', $open, 'filedeck' ), number_format_i18n( $open ) ) )
			);
		}
		add_submenu_page(
			'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE,
			__( 'Format requests', 'filedeck' ),
			$label,
			self::capability(),
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * The requests screen.
	 */
	public static function render_page() {
		// Repeated here, not left to the menu: see FileDeck_Admin_Hubs.
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen state.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'open';
		$view  = in_array( $view, array( 'open', 'done', 'all' ), true ) ? $view : 'open';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$done  = isset( $_GET['fdk_done'] ) ? sanitize_key( wp_unslash( $_GET['fdk_done'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$args = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'private',
			'posts_per_page' => 20,
			'paged'          => $paged,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( 'all' !== $view ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only list over a small private table.
				array(
					'key'   => self::META_STATUS,
					'value' => $view,
				),
			);
		}
		$query = new WP_Query( $args );

		$counts = array(
			'open' => self::count( 'open' ),
			'done' => self::count( 'done' ),
			'all'  => self::count(),
		);
		$views  = array(
			'open' => __( 'Open', 'filedeck' ),
			'done' => __( 'Done', 'filedeck' ),
			'all'  => __( 'All', 'filedeck' ),
		);
		$notices = array(
			'done'    => __( 'Request marked done.', 'filedeck' ),
			'open'    => __( 'Request reopened.', 'filedeck' ),
			'deleted' => __( 'Request deleted.', 'filedeck' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Format requests', 'filedeck' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Visitors asking for a document in a format they can use. Reply to the requester (their email is linked), send them the version they asked for, then mark the request done.', 'filedeck' ); ?></p>

			<?php if ( isset( $notices[ $done ] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notices[ $done ] ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! self::enabled() ) : ?>
				<div class="notice notice-info inline"><p>
					<?php
					printf(
						/* translators: %s: settings screen URL */
						wp_kses_post( __( 'The request form is switched off, so visitors cannot send new requests. Turn it on under <a href="%s">Settings → Display → Accessible versions</a>.', 'filedeck' ) ),
						esc_url( admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=filedeck-settings' ) )
					);
					?>
				</p></div>
			<?php endif; ?>

			<ul class="subsubsub">
				<?php
				$fdk_links = array();
				foreach ( $views as $fdk_key => $fdk_label ) {
					$fdk_links[] = sprintf(
						'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a></li>',
						esc_url( self::screen_url( array( 'view' => $fdk_key ) ) ),
						$fdk_key === $view ? ' class="current" aria-current="page"' : '',
						esc_html( $fdk_label ),
						esc_html( number_format_i18n( $counts[ $fdk_key ] ) )
					);
				}
				echo implode( ' | ', $fdk_links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each part escaped above.
				?>
			</ul>

			<table class="widefat striped fdk-format-requests">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Received', 'filedeck' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Document', 'filedeck' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Requested by', 'filedeck' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Format', 'filedeck' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Message', 'filedeck' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'filedeck' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Actions', 'filedeck' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $query->posts ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'No requests here.', 'filedeck' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $query->posts as $fdk_req ) : ?>
						<?php self::render_row( $fdk_req, $view ); ?>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			$fdk_pages = paginate_links(
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $paged,
					'total'   => max( 1, (int) $query->max_num_pages ),
				)
			);
			if ( $fdk_pages ) {
				echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $fdk_pages ) . '</div></div>';
			}
			?>
		</div>
		<?php
	}

	/**
	 * One row of the requests table.
	 *
	 * @param WP_Post $req  Request.
	 * @param string  $view Current view (kept across the row's actions).
	 */
	protected static function render_row( $req, $view ) {
		$doc     = (int) get_post_meta( $req->ID, self::META_DOC, true );
		$doc_obj = $doc ? get_post( $doc ) : null;
		$name    = (string) get_post_meta( $req->ID, self::META_NAME, true );
		$email   = (string) get_post_meta( $req->ID, self::META_EMAIL, true );
		$status  = 'done' === get_post_meta( $req->ID, self::META_STATUS, true ) ? 'done' : 'open';
		$message = (string) get_post_meta( $req->ID, self::META_MESSAGE, true );
		$mailed  = get_post_meta( $req->ID, self::META_MAILED, true );
		$title   = $doc_obj ? get_the_title( $doc_obj ) : '';
		$reply   = 'mailto:' . $email . '?subject=' . rawurlencode(
			/* translators: %s: document title */
			sprintf( __( 'Your request: %s', 'filedeck' ), wp_specialchars_decode( wp_strip_all_tags( $title ), ENT_QUOTES ) )
		);
		?>
		<tr>
			<td><?php echo esc_html( FileDeck_Post_Type::date( $req, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
			<td>
				<?php if ( $doc_obj ) : ?>
					<?php if ( current_user_can( 'edit_post', $doc ) ) : ?>
						<a href="<?php echo esc_url( (string) get_edit_post_link( $doc ) ); ?>"><?php echo esc_html( $title ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $title ); ?>
					<?php endif; ?>
					<br /><a href="<?php echo esc_url( (string) get_permalink( $doc ) ); ?>"><?php esc_html_e( 'View page', 'filedeck' ); ?></a>
				<?php else : ?>
					<?php
					/* translators: %d: document ID */
					echo esc_html( sprintf( __( 'Deleted document (#%d)', 'filedeck' ), $doc ) );
					?>
				<?php endif; ?>
			</td>
			<td>
				<?php echo esc_html( $name ); ?><br />
				<a href="<?php echo esc_url( $reply, array( 'mailto' ) ); ?>"><?php echo esc_html( $email ); ?></a>
			</td>
			<td><?php echo esc_html( FileDeck_Format_Request_Form::format_label( (string) get_post_meta( $req->ID, self::META_FORMAT, true ) ) ); ?></td>
			<td><?php echo '' === $message ? '&mdash;' : nl2br( esc_html( $message ) ); ?></td>
			<td>
				<?php
				if ( 'done' === $status ) {
					$fdk_closed = (int) get_post_meta( $req->ID, self::META_CLOSED, true );
					echo esc_html(
						$fdk_closed
							/* translators: %s: date the request was marked done */
							? sprintf( __( 'Done %s', 'filedeck' ), wp_date( (string) get_option( 'date_format' ), $fdk_closed ) )
							: __( 'Done', 'filedeck' )
					);
				} else {
					esc_html_e( 'Open', 'filedeck' );
				}
				if ( '0' === (string) $mailed ) {
					echo '<br /><span class="description">' . esc_html__( 'The notification email could not be sent.', 'filedeck' ) . '</span>';
				}
				?>
			</td>
			<td>
				<?php
				self::action_button( $req->ID, 'done' === $status ? 'open' : 'done', $view );
				self::action_button( $req->ID, 'delete', $view );
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * A row action: a small POST form (a state change is never a plain link).
	 *
	 * @param int    $id   Request ID.
	 * @param string $do   'done' | 'open' | 'delete'.
	 * @param string $view View to return to.
	 */
	protected static function action_button( $id, $do, $view ) {
		$labels = array(
			'done'   => __( 'Mark done', 'filedeck' ),
			'open'   => __( 'Reopen', 'filedeck' ),
			'delete' => __( 'Delete', 'filedeck' ),
		);
		$confirm = 'delete' === $do
			? ' onsubmit="return window.confirm(' . esc_attr( wp_json_encode( __( 'Delete this request permanently?', 'filedeck' ) ) ) . ');"'
			: '';
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline"<?php echo $confirm; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>>
			<input type="hidden" name="action" value="filedeck_format_request_update" />
			<input type="hidden" name="request" value="<?php echo esc_attr( (string) $id ); ?>" />
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>" />
			<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" />
			<?php wp_nonce_field( 'filedeck_fr_update_' . $id ); ?>
			<button type="submit" class="button button-small<?php echo 'delete' === $do ? ' button-link-delete' : ''; ?>"><?php echo esc_html( $labels[ $do ] ); ?></button>
		</form>
		<?php
	}

	/**
	 * admin-post.php: mark a request done, reopen it, or delete it.
	 */
	public static function handle_update() {
		$id = isset( $_POST['request'] ) ? absint( $_POST['request'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line, per request.
		check_admin_referer( 'filedeck_fr_update_' . $id );
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ), '', array( 'response' => 403 ) );
		}
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$view = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : 'open';

		$ok = self::apply_action( $id, $do );

		$args = array( 'view' => in_array( $view, array( 'open', 'done', 'all' ), true ) ? $view : 'open' );
		if ( $ok ) {
			$args['fdk_done'] = 'delete' === $do ? 'deleted' : $do;
		}
		wp_safe_redirect( self::screen_url( $args ) );
		exit;
	}

	/**
	 * Change one request. Checks the capability itself as well as the
	 * handler, so no other caller can skip it.
	 *
	 * @param int    $id Request ID.
	 * @param string $do 'done' | 'open' | 'delete'.
	 * @return bool Whether anything changed.
	 */
	public static function apply_action( $id, $do ) {
		if ( ! current_user_can( self::capability() ) ) {
			return false;
		}
		$post = get_post( (int) $id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return false;
		}
		switch ( $do ) {
			case 'done':
				update_post_meta( $post->ID, self::META_STATUS, 'done' );
				update_post_meta( $post->ID, self::META_CLOSED, time() );
				return true;
			case 'open':
				update_post_meta( $post->ID, self::META_STATUS, 'open' );
				delete_post_meta( $post->ID, self::META_CLOSED );
				return true;
			case 'delete':
				return (bool) wp_delete_post( $post->ID, true );
		}
		return false;
	}

	/**
	 * Request IDs sent from an email address, one page at a time.
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page.
	 * @param int    $per   Page size.
	 * @return int[]
	 */
	protected static function ids_for_email( $email, $page, $per ) {
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return array();
		}
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => (int) $per,
					'paged'          => max( 1, (int) $page ),
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'meta_key'       => self::META_EMAIL, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- privacy request, rare.
					'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- privacy request, rare.
				)
			)
		);
	}

	/**
	 * Register the personal-data exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['filedeck-format-requests'] = array(
			'exporter_friendly_name' => __( 'FileDeck accessible-version requests', 'filedeck' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Register the personal-data eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['filedeck-format-requests'] = array(
			'eraser_friendly_name' => __( 'FileDeck accessible-version requests', 'filedeck' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export the requests an email address sent.
	 *
	 * @param string $email Requester email.
	 * @param int    $page  Page (WordPress calls until done).
	 * @return array
	 */
	public static function export_personal_data( $email, $page = 1 ) {
		$per  = 50;
		$ids  = self::ids_for_email( $email, $page, $per );
		$data = array();
		foreach ( $ids as $id ) {
			$doc    = (int) get_post_meta( $id, self::META_DOC, true );
			$closed = (int) get_post_meta( $id, self::META_CLOSED, true );
			$rows   = array(
				array(
					'name'  => __( 'Document', 'filedeck' ),
					'value' => $doc && get_post( $doc ) ? get_the_title( $doc ) : sprintf( '#%d', $doc ),
				),
				array(
					'name'  => __( 'Format', 'filedeck' ),
					'value' => FileDeck_Format_Request_Form::format_label( (string) get_post_meta( $id, self::META_FORMAT, true ) ),
				),
				array(
					'name'  => __( 'Name', 'filedeck' ),
					'value' => (string) get_post_meta( $id, self::META_NAME, true ),
				),
				array(
					'name'  => __( 'Email', 'filedeck' ),
					'value' => (string) get_post_meta( $id, self::META_EMAIL, true ),
				),
				array(
					'name'  => __( 'Message', 'filedeck' ),
					'value' => (string) get_post_meta( $id, self::META_MESSAGE, true ),
				),
				array(
					'name'  => __( 'Sent', 'filedeck' ),
					'value' => (string) get_post_field( 'post_date', $id ),
				),
				array(
					'name'  => __( 'Answered', 'filedeck' ),
					'value' => $closed ? wp_date( 'Y-m-d H:i:s', $closed ) : '',
				),
			);
			$data[] = array(
				'group_id'    => 'filedeck-format-requests',
				'group_label' => __( 'Accessible-version requests', 'filedeck' ),
				'item_id'     => 'filedeck-format-request-' . $id,
				'data'        => array_values(
					array_filter(
						$rows,
						static function ( $row ) {
							return '' !== $row['value'];
						}
					)
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $ids ) < $per,
		);
	}

	/**
	 * Erase the requests an email address sent. Deleted outright: a request
	 * without its requester is no record of anything.
	 *
	 * @param string $email Requester email.
	 * @param int    $page  Page (unused: each pass deletes what it found, so
	 *                      the next pass starts again from the first page).
	 * @return array
	 */
	public static function erase_personal_data( $email, $page = 1 ) {
		unset( $page );
		$per     = 50;
		$ids     = self::ids_for_email( $email, 1, $per );
		$removed = false;
		foreach ( $ids as $id ) {
			$removed = (bool) wp_delete_post( $id, true ) || $removed;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $ids ) < $per,
		);
	}
}
