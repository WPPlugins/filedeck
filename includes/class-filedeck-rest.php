<?php
/**
 * REST routes: download (with access/expiry checks), multi-download zip,
 * lead capture.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST API.
 */
class FileDeck_REST {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		register_rest_route(
			'filedeck/v1',
			'/download/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'download' ),
				'permission_callback' => '__return_true',
			)
		);

		// Command-palette search (free): title/excerpt lookup for the ⌘K overlay.
		register_rest_route(
			'filedeck/v1',
			'/palette',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'palette' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		// Server-mode library pages (free): past-threshold libraries fetch
		// search/filter/sort/pagination results here instead of shipping every
		// row in the page HTML.
		register_rest_route(
			'filedeck/v1',
			'/library',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'library' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'ctx'      => array(
						'required' => true,
						'type'     => 'string',
					),
					'page'     => array( 'type' => 'integer' ),
					'per_page' => array( 'type' => 'integer' ),
					'sort'     => array( 'type' => 'string' ),
					'orderby'  => array( 'type' => 'string' ),
					'order'    => array( 'type' => 'string' ),
					'q'        => array( 'type' => 'string' ),
					'cat'      => array( 'type' => 'string' ),
					'period'   => array( 'type' => 'string' ),
					'year'     => array( 'type' => 'string' ),
					'tag'      => array( 'type' => 'string' ),
					'type'     => array( 'type' => 'string' ),
					'author'   => array( 'type' => 'string' ),
				),
			)
		);

	}

	/**
	 * Command-palette search: fast title/summary/description lookup for the
	 * ⌘K overlay, plus (Pro) the text inside files.
	 *
	 * Free, unauthenticated, rate-limited. Restricted documents are filtered
	 * out for anyone who can't view them, so the palette never leaks titles.
	 * The query follows the grammar every FileDeck search box shares
	 * (FileDeck_Search_Syntax): words in any order, "quoted words" together,
	 * OR between alternatives. Title matches come first, then newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function palette( $request ) {
		if ( self::rate_limited( 'palette', 60, MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}

		// The same 100-character cap as the library route: every group is
		// another LIKE over three columns.
		$q      = trim( substr( (string) $request->get_param( 'q' ), 0, 100 ) );
		$groups = FileDeck_Search_Syntax::parse( $q );
		if ( strlen( $q ) < 2 || ! $groups ) {
			return new WP_REST_Response( array( 'results' => array() ) );
		}

		// Pro: documents whose FILE text matches as well. search() has already
		// dropped every document this visitor cannot view.
		$content = array();
		if ( class_exists( 'FileDeck_Search' ) ) {
			$content = array_slice( array_map( 'intval', (array) FileDeck_Search::search( $q, array(), 24 ) ), 0, 24 );
		}

		// WP_Query keeps its own filters (languages, visibility) and the search
		// SQL is swapped for the shared grammar's. Core's own parser has no OR,
		// and reads quote marks differently from the library box.
		$where   = static function ( $search, $wp_query ) use ( $groups, $content ) {
			if ( ! $wp_query->get( 'filedeck_palette' ) ) {
				return $search;
			}
			global $wpdb;
			list( $match, $params ) = FileDeck_Search_Syntax::like_sql(
				$groups,
				array( "{$wpdb->posts}.post_title", "{$wpdb->posts}.post_excerpt", "{$wpdb->posts}.post_content" )
			);
			if ( '' === $match ) {
				return ' AND 0 = 1';
			}
			// $match holds code-defined columns and %s placeholders only.
			$sql = $wpdb->prepare( $match, $params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are in $match.
			if ( $content ) {
				$sql = '(' . $sql . ") OR {$wpdb->posts}.ID IN (" . implode( ',', $content ) . ')';
			}
			// Core leaves password-protected documents out for visitors who
			// are not signed in; replacing its clause must not undo that.
			$password = is_user_logged_in() ? '' : " AND ({$wpdb->posts}.post_password = '')";
			return ' AND (' . $sql . ')' . $password;
		};
		$order   = static function ( $orderby, $wp_query ) use ( $groups ) {
			if ( ! $wp_query->get( 'filedeck_palette' ) ) {
				return $orderby;
			}
			global $wpdb;
			list( $match, $params ) = FileDeck_Search_Syntax::like_sql( $groups, array( "{$wpdb->posts}.post_title" ) );
			if ( '' === $match ) {
				return $orderby;
			}
			// $match holds a code-defined column and %s placeholders only.
			$case = 'CASE WHEN ' . $match . ' THEN 0 ELSE 1 END';
			return $wpdb->prepare( $case, $params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are in $case.
		};
		add_filter( 'posts_search', $where, 10, 2 );
		add_filter( 'posts_search_orderby', $order, 10, 2 );
		$query = new WP_Query(
			array(
				'post_type'           => FileDeck_Post_Type::POST_TYPE,
				'post_status'         => 'publish',
				's'                   => $q,
				'filedeck_palette'    => true,
				'orderby'             => 'date',
				'order'               => 'DESC',
				// Room for the documents the access check below drops, so a
				// visitor still sees up to eight they can open.
				'posts_per_page'      => 24,
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
			)
		);
		remove_filter( 'posts_search', $where, 10 );
		remove_filter( 'posts_search_orderby', $order, 10 );

		$results = array();
		foreach ( $query->posts as $post ) {
			if ( count( $results ) >= 8 ) {
				break;
			}
			// Never surface a document the requester can't view — FileDeck access
			// rules, and WordPress's own native post password (parity with every
			// other surface: download/search/semantic/library all check this).
			if ( post_password_required( $post ) ) {
				continue;
			}
			if ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $post->ID ) ) {
				continue;
			}
			$cats = get_the_terms( $post->ID, FileDeck_Post_Type::TAX_CAT );
			$results[] = array(
				'id'    => $post->ID,
				// Plain-text boundary: the palette renders via textContent, so
				// entities from the_title filters would display literally (&amp;).
				'title' => wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ),
				'url'   => FileDeck_Single::visitor_url( $post ),
				'type'  => FileDeck_Post_Type::type_label( (string) get_post_meta( $post->ID, '_filedeck_file_type', true ) ),
				'cat'   => ( is_array( $cats ) && $cats ) ? $cats[0]->name : '',
			);
		}

		/**
		 * A visitor search was answered (any public search surface).
		 *
		 * Free core only announces; the premium build's search-analytics
		 * listener records it (popular searches + content gaps).
		 *
		 * @param string $query   The query as typed (trimmed).
		 * @param int    $total   Number of results.
		 * @param string $source  Which surface: 'palette' or 'library'.
		 */
		do_action( 'filedeck_public_search', $q, count( $results ), 'palette' );

		return new WP_REST_Response( array( 'results' => $results ) );
	}

	/**
	 * One page of library rows for server mode. The signed ctx token pins the
	 * query and markup options to exactly what the shortcode/block configured;
	 * the visitor only steers page/sort/search/filter within it. Row access
	 * rules are the same code path as the page render (docs_from_query →
	 * can_view), so nothing renders here that wouldn't render there.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	/**
	 * Values one facet may carry in a single request. A ceiling, not a limit
	 * anyone reaches by clicking: the UI can only offer as many boxes as the
	 * field has options.
	 */
	const MAX_FACET_VALUES = 50;

	public static function library( $request ) {
		if ( self::rate_limited( 'library', 120, MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}

		$ctx = FileDeck_Render::verify_ctx( (string) $request->get_param( 'ctx' ) );
		if ( null === $ctx ) {
			return new WP_Error( 'filedeck_bad_ctx', __( 'Invalid library context.', 'filedeck' ), array( 'status' => 403 ) );
		}

		$params = array(
			'sort'    => (string) $request->get_param( 'sort' ),
			'orderby' => (string) $request->get_param( 'orderby' ),
			'order'   => (string) $request->get_param( 'order' ),
			'q'       => substr( (string) $request->get_param( 'q' ), 0, 100 ),
			'cat'     => (string) $request->get_param( 'cat' ),
			// Day count; absent or junk reads as 0 and filters nothing.
			'period'  => (string) absint( $request->get_param( 'period' ) ),
			// Four-digit year; absent or junk reads as 0 and filters nothing.
			'year'    => (string) absint( $request->get_param( 'year' ) ),
			'tag'     => (string) $request->get_param( 'tag' ),
			// File-type families ("pdf,word") and author IDs ("3,7"). Validated
			// where they are applied (family_list(), id_list()): an unknown
			// family or a junk ID is dropped, never passed to SQL.
			'type'    => (string) $request->get_param( 'type' ),
			'author'  => (string) $request->get_param( 'author' ),
		);
		// Absent numeric params must fall back to the ctx defaults, not to 0.
		if ( (int) $request->get_param( 'page' ) > 0 ) {
			$params['page'] = (int) $request->get_param( 'page' );
		}
		if ( (int) $request->get_param( 'per_page' ) > 0 ) {
			$params['per_page'] = (int) $request->get_param( 'per_page' );
		}

		// Custom-field facet selections (Pro): cf_<key>=value, cfmin_/cfmax_<key>
		// for ranges. Keys are validated against defined fields when applied, so
		// unknown params are inert — this only collects and sanitizes them.
		$facets = array();
		$ranges = array();
		foreach ( (array) $request->get_query_params() as $pkey => $pval ) {
			if ( ! is_string( $pkey ) || ! is_scalar( $pval ) ) {
				continue;
			}
			$val = sanitize_text_field( (string) $pval );
			if ( 0 === strpos( $pkey, 'cf_' ) ) {
				$fkey = sanitize_key( substr( $pkey, 3 ) );
				if ( '' !== $fkey ) {
					// Multi-select since 2.68.0: a comma-joined list, capped so a
					// hand-written URL cannot turn one facet into a thousand-term
					// IN clause. A single value still arrives as a 1-element list,
					// which is what keeps older links working.
					$facets[ $fkey ] = array_slice(
						array_values( array_filter( array_map( 'trim', explode( ',', $val ) ), 'strlen' ) ),
						0,
						self::MAX_FACET_VALUES
					);
				}
			} elseif ( 0 === strpos( $pkey, 'cfmin_' ) ) {
				$fkey = sanitize_key( substr( $pkey, 6 ) );
				if ( '' !== $fkey ) {
					$ranges[ $fkey ]['min'] = $val;
				}
			} elseif ( 0 === strpos( $pkey, 'cfmax_' ) ) {
				$fkey = sanitize_key( substr( $pkey, 6 ) );
				if ( '' !== $fkey ) {
					$ranges[ $fkey ]['max'] = $val;
				}
			}
		}
		$params['facets'] = $facets;
		$params['ranges'] = $ranges;

		$fragment = FileDeck_Render::render_fragment( $ctx, $params );

		// See the palette handler for the contract. When Pro content search is
		// active the front end also hits /search for the same keystrokes; the
		// listener's collapse window merges the pair into one logged search.
		if ( '' !== trim( $params['q'] ) ) {
			do_action( 'filedeck_public_search', trim( $params['q'] ), (int) $fragment['total'], 'library' );
		}

		// Deliberately no Cache-Control: two "anonymous" visitors can differ
		// (category-password unlock cookies), so a shared cache must not serve
		// one visitor's rows to another.
		return new WP_REST_Response( $fragment );
	}

	/**
	 * Document lifecycle state, with NO side effects: '' (available),
	 * 'expired', or 'limit'.
	 *
	 * Split out of validate() so a render path can ask the same question
	 * without answering it. validate() fires filedeck_download_limit_reached,
	 * which FileDeck_Log subscribes to and writes an audit row for, throttled
	 * to one row per document per day — so calling validate() merely to decide
	 * whether to draw a button would log a refusal that never happened AND
	 * consume that day's slot, hiding the real one.
	 *
	 * @param int $post_id Document ID.
	 * @return string '', 'expired' or 'limit'.
	 */
	public static function lifecycle_state( $post_id ) {
		$expiry = (string) get_post_meta( $post_id, '_filedeck_expiry', true );
		if ( $expiry && $expiry < current_time( 'Y-m-d' ) ) {
			return 'expired';
		}
		$dl_limit = (int) get_post_meta( $post_id, '_filedeck_download_limit', true );
		if ( $dl_limit > 0 && (int) get_post_meta( $post_id, '_filedeck_downloads', true ) >= $dl_limit ) {
			return 'limit';
		}
		return '';
	}

	/**
	 * Whether this document's plain file may reach the current visitor
	 * OUTSIDE the download route — shown on its page, or handed to an agent
	 * as text — without skipping anything the route would do to it. The
	 * route's own rules, asked without serving anything:
	 *
	 *   - not view-only: the route refuses those outright;
	 *   - not a PDF the site watermarks per reader: the route stamps it, and
	 *     a copy from anywhere else is the unstamped file;
	 *   - no lead capture: the route wants the reader's details first, and a
	 *     page render or an agent has none to give;
	 *   - and the final gate every download passes (filedeck_download_allowed:
	 *     the terms, the form gate, the bot check, the download quota), asked
	 *     the way the zip builder asks it — read-only, nothing counted, as a
	 *     plain request with no signed link.
	 *
	 * The caller has already decided the visitor may open the document at all
	 * (can_view, post password, lifecycle_state); this is only the gates. ONE
	 * rule for every surface that hands a file over without the route, so none
	 * of them can drift from what the route refuses. Free core registers no
	 * gate, so there it is always true; every Pro class is reached behind
	 * class_exists(), the rest through the filter.
	 *
	 * Per visitor, like the gates themselves: one who accepted the terms or
	 * passed the form or bot check is let through. A page that shows the
	 * result must keep such a visitor's copy out of shared caches.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function plain_file_allowed( $post_id ) {
		$post_id = (int) $post_id;
		// The download route's own first refusal: a network the site has
		// shut out gets no document text through an ability either.
		if ( self::ip_refusal() ) {
			return false;
		}
		if ( class_exists( 'FileDeck_ViewOnly' ) && FileDeck_ViewOnly::is_view_only( $post_id ) ) {
			return false;
		}
		if ( class_exists( 'FileDeck_Watermark' ) && FileDeck_Watermark::enabled()
			&& 'pdf' === strtolower( (string) get_post_meta( $post_id, '_filedeck_file_type', true ) ) ) {
			return false;
		}
		if ( class_exists( 'FileDeck_Leads' ) && FileDeck_Leads::enabled() ) {
			return false;
		}
		/** This filter is documented in includes/class-filedeck-rest.php (download()). */
		return true === apply_filters( 'filedeck_download_allowed', true, $post_id, false );
	}

	/**
	 * The post password, asked again for a page link.
	 *
	 * validate() lets any valid signed link past its per-visitor checks. That
	 * is right for a share link (an owner's grant to a named recipient) but a
	 * page link vouches only for WHO the visitor is: it says nothing about
	 * whether they have entered the document's post password, so a page link
	 * minted for a list or a widget must not become a way round it. The
	 * password cookie travels with the click, so a visitor who entered the
	 * password is still served.
	 *
	 * @param int  $post_id Document ID.
	 * @param bool $vouched Whether the request carries a valid page link.
	 * @return WP_Error|null Refusal, or null to continue.
	 */
	public static function page_link_password_refusal( $post_id, $vouched ) {
		if ( ! $vouched || ! post_password_required( (int) $post_id ) ) {
			return null;
		}
		return new WP_Error( 'filedeck_protected', __( 'This document is password protected.', 'filedeck' ), array( 'status' => 403 ) );
	}

	/**
	 * Validate a document is downloadable by the current visitor.
	 *
	 * @param int $post_id Document ID.
	 * @return true|WP_Error
	 */
	public static function validate( $post_id, $signed = false ) {
		$post = get_post( $post_id );

		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'filedeck_not_found', __( 'Document not found.', 'filedeck' ), array( 'status' => 404 ) );
		}

		// A document whose existence is itself the secret (a 'users' document,
		// a client area: existence_is_secret()) answers exactly as a missing
		// one does, and before expiry or the download limit can answer 410.
		// Otherwise the download, lead, view and preview routes told a caller
		// walking ids which ones were another client's files: 404 for nothing,
		// 403 or 410 for those. The single page, the REST item and /terms
		// already answer this way. A signed link carries its own decision,
		// and someone who may edit the document is told why instead.
		if ( ! $signed && class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $post_id )
			&& ! current_user_can( 'edit_post', $post_id ) && FileDeck_Access::existence_is_secret( $post_id ) ) {
			return new WP_Error( 'filedeck_not_found', __( 'Document not found.', 'filedeck' ), array( 'status' => 404 ) );
		}

		// Expiry, and the download limit below: both are document lifecycle
		// rather than per-visitor authorization, so they bind signed share
		// links too (checked before the $signed early-return further down).
		// The state itself comes from lifecycle_state(); the SIDE EFFECT (the
		// refusal action) stays here, where a refusal is actually happening.
		$state = self::lifecycle_state( $post_id );
		if ( 'expired' === $state ) {
			return new WP_Error( 'filedeck_expired', __( 'This document has expired.', 'filedeck' ), array( 'status' => 410 ) );
		}

		$dl_limit = (int) get_post_meta( $post_id, '_filedeck_download_limit', true );
		if ( 'limit' === $state ) {
			/**
			 * A document has been refused because its download limit is spent.
			 *
			 * The limit counts every served download, anonymous ones included,
			 * so on a public document anyone can exhaust it and take the file
			 * offline for legitimate recipients — signed transmittal links
			 * included, since this is document lifecycle and binds them too.
			 * That is the intended semantics ("gone when it's gone"), but the
			 * owner must be able to SEE it happen rather than discover it from
			 * a complaint. Fired once per refusal; premium logging records it.
			 *
			 * @param int $post_id  Document ID.
			 * @param int $dl_limit The configured limit.
			 */
			do_action( 'filedeck_download_limit_reached', $post_id, $dl_limit );
			return new WP_Error( 'filedeck_download_limit', __( 'This document has reached its download limit and is no longer available.', 'filedeck' ), array( 'status' => 410 ) );
		}

		// A validly signed link, share or page, already carries the access
		// decision, so it skips the per-visitor password/access checks (the
		// doc must still exist and not be expired, checked above).
		if ( $signed ) {
			return true;
		}

		// Native post password.
		if ( post_password_required( $post ) ) {
			return new WP_Error( 'filedeck_protected', __( 'This document is password protected.', 'filedeck' ), array( 'status' => 403 ) );
		}

		// FileDeck access rules.
		if ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $post_id ) ) {
			return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to download this document.', 'filedeck' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Increment a document's download counter and log the access.
	 *
	 * @param int    $post_id Document ID.
	 * @param string $context Log context: download|zip.
	 */
	/**
	 * Whether the request is a search-engine or social crawler.
	 *
	 * Narrow on purpose. This is the check that suppresses DOWNLOAD counting,
	 * and a download is a real event: somebody scripting curl or wget to pull
	 * their own library did download the file, and their count should say so.
	 * Only agents that follow links with no person behind them are excluded.
	 *
	 * @return bool
	 */
	public static function is_crawler() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read-only sniff, used in a preg_match and never stored or output.
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) $_SERVER['HTTP_USER_AGENT'] ) : '';
		if ( '' === $ua ) {
			return false;
		}
		/**
		 * Filter the crawler user-agent pattern used for download counting.
		 *
		 * @param string $pattern Regex tested against the lowercased UA.
		 */
		$pattern = (string) apply_filters(
			'filedeck_crawler_ua_pattern',
			'/(bot|crawl|spider|slurp|bingpreview|facebookexternalhit|yandex|duckduck|baidu|semrush|ahrefs|petal|applebot)/'
		);
		return (bool) preg_match( $pattern, $ua );
	}

	/**
	 * Whether the request is a crawler OR a scripted client.
	 *
	 * Broader than is_crawler(): used for PAGE VIEWS, where a headless or
	 * command-line agent is not a reader by any reading of the word.
	 *
	 * @return bool
	 */
	public static function is_bot() {
		if ( self::is_crawler() ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read-only sniff.
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) $_SERVER['HTTP_USER_AGENT'] ) : '';
		if ( '' === $ua ) {
			return false;
		}
		/**
		 * Filter the scripted-client pattern used for view counting.
		 *
		 * @param string $pattern Regex tested against the lowercased UA.
		 */
		$pattern = (string) apply_filters( 'filedeck_script_ua_pattern', '/(curl|wget|python|headless|monitor|preview|okhttp)/' );
		return (bool) preg_match( $pattern, $ua );
	}

	public static function count_download( $post_id, $context = 'download' ) {
		/**
		 * Fires for EVERY served download, before any User-Agent is consulted.
		 *
		 * Separate from `filedeck_downloaded` below, which is suppressed for
		 * crawlers. Anything enforcing an ALLOWANCE must hook this one instead:
		 * the crawler test reads a header the caller chooses, so metering that
		 * skipped it could be zeroed for free with `curl -A bot`. Reporting may
		 * use the suppressed hook; enforcement may not.
		 *
		 * @param int    $post_id Document ID.
		 * @param string $context 'download' (single) or 'zip' (part of a bulk zip).
		 */
		do_action( 'filedeck_served', $post_id, $context );

		// A crawler following a download link is not a download anybody made,
		// so it stays out of the customer-facing count, the audit row and the
		// notify/webhook side effects. The file is still served — only the
		// reporting stops. Scripted clients (curl, wget) DO count: a person
		// drove them.
		//
		// This is safe for the per-document download LIMIT only because
		// validate() refuses a crawler outright on a limited document, so a
		// spoofed UA cannot reach here and skip the count.
		if ( self::is_crawler() ) {
			return;
		}
		$count = (int) get_post_meta( $post_id, '_filedeck_downloads', true );
		update_post_meta( $post_id, '_filedeck_downloads', $count + 1 );
		if ( class_exists( 'FileDeck_Log' ) ) {
			FileDeck_Log::record( $post_id, $context );
		}

		/**
		 * Fires once per COUNTED download, just before the file is handed out —
		 * i.e. not for crawler user-agents. The premium build's per-download
		 * notifications and webhooks hook this; free core attaches nothing.
		 * Anything enforcing an allowance must use `filedeck_served` above,
		 * which is not suppressed.
		 *
		 * @param int    $post_id Document ID.
		 * @param string $context 'download' (single) or 'zip' (part of a bulk zip).
		 */
		do_action( 'filedeck_downloaded', $post_id, $context );
	}

	/**
	 * A document's delivery mode: '' (browser default — redirect to the file
	 * URL and let the server/browser decide), 'download' (force save), or
	 * 'inline' (open in the browser). Per-document meta with a filterable
	 * site-wide default.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function delivery( $post_id ) {
		$mode = (string) get_post_meta( $post_id, '_filedeck_delivery', true );
		if ( ! in_array( $mode, array( 'download', 'inline' ), true ) ) {
			/**
			 * Filter the site-wide default delivery mode used when a document
			 * has no explicit setting. '' keeps the historical redirect.
			 *
			 * @param string $default '' | 'download' | 'inline'.
			 * @param int    $post_id Document ID.
			 */
			$mode = (string) apply_filters( 'filedeck_default_delivery', '', $post_id );
			if ( ! in_array( $mode, array( 'download', 'inline' ), true ) ) {
				$mode = '';
			}
		}
		return $mode;
	}

	/**
	 * Whether the web server refuses direct requests for files in this file's
	 * folder, so a redirect to its uploads URL ends in a 403.
	 *
	 * Download plugins keep their files private this way: a deny-all
	 * .htaccess at the top of their own folder (Memphis Documents'
	 * uploads/mdocs, Download Monitor's dlm_uploads), which covers the dated
	 * folders below it, so the folders between the file and uploads count
	 * too. The uploads root itself does not: security plugins drop an
	 * .htaccess there to stop PHP running, which says nothing about who may
	 * read a PDF. Outside uploads only the file's own folder counts. A few
	 * well-known folder names count even without the file, for an nginx
	 * install or a folder restored without its dotfiles.
	 *
	 * @param string $path         Absolute file path.
	 * @param bool   $any_htaccess Count any .htaccess, not only a deny-all
	 *                             one (the importers copy rather than link a
	 *                             file in such a folder, to be safe).
	 * @return bool
	 */
	public static function folder_refuses_direct( $path, $any_htaccess = false ) {
		$known = array( 'download-manager-files', 'dlm_uploads', 'wpdm-cache', 'sdm-uploads' );
		$base  = untrailingslashit( wp_normalize_path( (string) wp_get_upload_dir()['basedir'] ) );
		$dir   = dirname( wp_normalize_path( (string) $path ) );

		$walk = '' !== $base && 0 === strpos( $dir . '/', $base . '/' );
		while ( ! $walk || $dir !== $base ) {
			if ( in_array( strtolower( basename( $dir ) ), $known, true ) ) {
				return true;
			}
			if ( file_exists( $dir . '/.htaccess' ) ) {
				if ( $any_htaccess ) {
					return true;
				}
				// An .htaccess may only turn off directory listings or rewrite
				// URLs; asked strictly, only a deny-all rule counts. One inside
				// a <Files>/<FilesMatch> block guards those files alone (the
				// usual "no PHP here" hardening), not the folder.
				$rules = (string) file_get_contents( $dir . '/.htaccess', false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$rules = (string) preg_replace( '#<Files(Match)?\b.*?</Files(Match)?\s*>#is', '', $rules );
				if ( preg_match( '/^\s*(deny\s+from\s+all|require\s+all\s+denied)\b/im', $rules ) ) {
					return true;
				}
			}
			$parent = dirname( $dir );
			if ( ! $walk || $parent === $dir ) {
				return false;
			}
			$dir = $parent;
		}
		return false;
	}

	/**
	 * The local file to stream for a document instead of redirecting a
	 * visitor to $url, or '' to redirect as usual.
	 *
	 * Only when $url is this site's own uploads address for the file (a
	 * cloud copy or CDN answers for itself) and the folder refuses direct
	 * requests (folder_refuses_direct()). Never for a protected attachment:
	 * one in the vault, one belonging to a restricted document, or one any
	 * restricted document uses as its file or an earlier version
	 * (claimed_by_restricted()). Such a file keeps the redirect, and the
	 * refusal at the end of it, whatever plugin is running — FileDeck Pro
	 * serves its own protected files through the checked routes, and a site
	 * that went back to the free plugin, or whose vault move failed, must not
	 * start handing them out through a public document that shares them.
	 *
	 * @param int    $file_id Attachment ID.
	 * @param string $url     The URL a visitor would otherwise be sent to.
	 * @return string Absolute path, or ''.
	 */
	public static function refused_file_path( $file_id, $url ) {
		$file_id = (int) $file_id;
		$uploads = wp_get_upload_dir();
		if ( $file_id <= 0 || '' === (string) $url || empty( $uploads['baseurl'] ) ) {
			return '';
		}
		$base = trailingslashit( preg_replace( '#^https?:#i', '', (string) $uploads['baseurl'] ) );
		if ( 0 !== strpos( preg_replace( '#^https?:#i', '', (string) $url ), $base ) ) {
			return '';
		}
		if ( FileDeck_Access::attachment_is_protected( $file_id, true ) ) {
			return '';
		}
		$path = (string) get_attached_file( $file_id );
		if ( '' === $path || ! is_file( $path ) || ! self::folder_refuses_direct( $path ) ) {
			return '';
		}
		if ( self::claimed_by_restricted( $file_id ) ) {
			return '';
		}
		/**
		 * Whether FileDeck serves a public document's file itself when the
		 * file's folder refuses direct requests. A document's restrictions,
		 * not the folder, decide who may download it; return false to send
		 * visitors to the file's own address instead, refusal and all, as
		 * FileDeck did before it read the folder.
		 *
		 * @param bool   $stream  Default true.
		 * @param int    $file_id Attachment ID.
		 * @param string $path    Absolute file path.
		 */
		return apply_filters( 'filedeck_stream_from_refusing_folder', true, $file_id, $path ) ? $path : '';
	}

	/**
	 * Whether any restricted document uses this attachment, as its file or as
	 * an earlier version. Its post parent is asked elsewhere; two documents
	 * can share one file whatever its parent (the Media Library picker, bulk
	 * add, an import), and a file in a refusing folder that the vault has not
	 * taken (a free build, a failed move) is kept private only by that
	 * refusal. Only asked of files in such a folder, so it costs nothing on
	 * an ordinary page.
	 *
	 * @param int $file_id Attachment ID.
	 * @return bool
	 */
	protected static function claimed_by_restricted( $file_id ) {
		if ( class_exists( 'FileDeck_Files' ) && FileDeck_Files::protecting_claimants( (int) $file_id, 0, true ) ) {
			return true;
		}
		return self::restricted_meta_claim( $file_id );
	}

	/**
	 * Whether a restricted document OTHER than $except_post_id claims an
	 * attachment, from the post meta: the free build's answer for a
	 * supporting file (FileDeck_Post_Type::servable_extra_file_ids()).
	 *
	 * @param int $file_id        Attachment ID.
	 * @param int $except_post_id The document asking.
	 * @return bool
	 */
	public static function restricted_claim_by_other( $file_id, $except_post_id ) {
		return self::restricted_meta_claim( (int) $file_id, (int) $except_post_id );
	}

	/**
	 * claimed_by_restricted() from the post meta alone: what a free build has
	 * to go on, where Pro's claim map does not exist.
	 *
	 * @param int $file_id        Attachment ID.
	 * @param int $except_post_id A document to leave out, or 0.
	 * @return bool
	 */
	protected static function restricted_meta_claim( $file_id, $except_post_id = 0 ) {
		global $wpdb;
		$file_id = (int) $file_id;
		// Any row holding the number's digits, then read exactly: a number
		// cannot be stored, however serialized, without them.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ( '_filedeck_file_id', '_filedeck_versions', '_filedeck_extra_files' ) AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( (string) $file_id ) . '%'
			),
			ARRAY_N
		);
		foreach ( (array) $rows as $row ) {
			$uses = false;
			if ( '_filedeck_file_id' === $row[1] ) {
				$uses = (int) $row[2] === $file_id;
			} else {
				// Archived versions and supporting files: both lists of
				// [ 'file_id' => … ] entries.
				foreach ( (array) maybe_unserialize( $row[2] ) as $version ) {
					if ( is_array( $version ) && isset( $version['file_id'] ) && (int) $version['file_id'] === $file_id ) {
						$uses = true;
						break;
					}
				}
			}
			if ( $uses && (int) $row[0] !== (int) $except_post_id && FileDeck_Access::is_restricted( (int) $row[0] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stream a local file with an explicit Content-Disposition (free-build
	 * counterpart of FileDeck_Files::serve, used when a delivery mode is set
	 * on an unrestricted document). The caller has already checked access and
	 * that the path exists. Exits.
	 *
	 * @param string $path        Absolute file path.
	 * @param string $disposition 'attachment' or 'inline'.
	 * @param string $filename    Display filename ('' = basename of $path).
	 * @param bool   $ranges      Whether this file's bytes are stable across
	 *                            requests. False for a body regenerated per
	 *                            request (see the Accept-Ranges note below).
	 */
	public static function stream( $path, $disposition = 'attachment', $filename = '', $ranges = true ) {
		$disposition = 'inline' === $disposition ? 'inline' : 'attachment';
		$filename    = '' !== (string) $filename ? (string) $filename : wp_basename( $path );
		// MIME from the DISPLAY name, not the path being read: a transformed
		// serve (the AI tier's watermarked temp copy) streams from a temp file
		// whose name carries no useful extension, and typing that as
		// application/octet-stream would break inline viewing.
		$type = wp_check_filetype( $filename );
		$mime = $type['type'] ? $type['type'] : 'application/octet-stream';
		$size = (int) filesize( $path );

		// Drop any output buffering first. A theme or plugin that left a buffer
		// open would otherwise accumulate the whole file in memory before
		// sending it, and an active compression handler would rewrite the bytes
		// while the Content-Length below still described the original — a
		// truncated or corrupt download.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'ini_set' ) ) {
			ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- must not re-encode a byte-exact response.
		}

		// Byte ranges. Without these a browser cannot seek in an inline audio or
		// video file — it can only play from the start — and a resumed download
		// restarts. Media elements ask for a range immediately, so "open in
		// browser" on a large video was effectively unusable.
		//
		// $ranges === false turns them off for a body that is REBUILT per
		// request (the AI tier's watermarked temp copy: the footer carries a
		// minute-resolution timestamp and Ghostscript writes a fresh /ID and
		// /CreationDate every run). Byte N of one response is then not byte N of
		// the next, so a client assembling several ranges — pdf.js does this on
		// every inline PDF — would splice two different documents together.
		// Same guard, and the same reason, as FileDeck_Zip's 'Accept-Ranges: none'.
		$start  = 0;
		$end    = $size > 0 ? $size - 1 : 0;
		$ranged = false;
		$range  = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( $ranges && $size > 0 && '' !== $range && preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $m ) ) {
			$has_start = '' !== $m[1];
			$has_end   = '' !== $m[2];
			if ( $has_start ) {
				$start = (int) $m[1];
				$end   = $has_end ? min( (int) $m[2], $size - 1 ) : $size - 1;
			} elseif ( $has_end ) {
				// "bytes=-N" — the final N bytes.
				$start = max( 0, $size - (int) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			$ranged = true;
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: ' . $disposition . '; ' . self::disposition_filename( $filename ) );
		header( 'Accept-Ranges: ' . ( $ranges ? 'bytes' : 'none' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );

		if ( $ranged ) {
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		// An empty file is 0 bytes, not one: $end is pinned to 0 when $size is 0,
		// so the inclusive-range arithmetic would otherwise promise a byte that
		// read_range() never sends.
		header( 'Content-Length: ' . (string) ( $size > 0 ? ( $end - $start + 1 ) : 0 ) );

		self::read_range( $path, $start, $end );
		exit;
	}

	/**
	 * A Content-Disposition filename parameter that survives quotes and
	 * non-ASCII. The plain `filename="…"` form is kept for old clients (with
	 * anything that could break out of the quoting stripped) and RFC 5987's
	 * `filename*` carries the real, UTF-8 name.
	 *
	 * @param string $filename Display filename.
	 * @return string
	 */
	protected static function disposition_filename( $filename ) {
		$ascii = preg_replace( '/[^\x20-\x7E]/', '', $filename );
		$ascii = str_replace( array( '\\', '"' ), '', (string) $ascii );
		if ( '' === trim( $ascii ) ) {
			$ascii = 'download';
		}
		return 'filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $filename );
	}

	/**
	 * Push a byte range of a file to the client in bounded chunks.
	 *
	 * Chunked rather than readfile(): a range needs an offset anyway, and this
	 * keeps peak memory flat regardless of file size.
	 *
	 * @param string $path  Absolute file path.
	 * @param int    $start First byte (inclusive).
	 * @param int    $end   Last byte (inclusive).
	 */
	protected static function read_range( $path, $start, $end ) {
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return;
		}
		if ( $start > 0 ) {
			fseek( $handle, $start );
		}
		$remaining = ( $end - $start ) + 1;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			$chunk = fread( $handle, (int) min( 512 * KB_IN_BYTES, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw file bytes.
			$remaining -= strlen( $chunk );
			flush();
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * The site-wide IP rules, as a refusal or nothing.
	 *
	 * Lives at the SERVING entry points and deliberately NOT in validate(),
	 * for the same reason is_crawler() does: validate() is a shared verdict
	 * that render paths reuse to decide what to DRAW. An answer that varies by
	 * client IP makes a library render differently per visitor and, behind any
	 * URL-keyed page cache, freezes one visitor's verdict for everyone served
	 * that cached copy afterwards.
	 *
	 * Enforcement loses nothing by moving: every path that actually hands over
	 * bytes calls this — /download, /zip and the view-only route — and each
	 * calls it BEFORE the signed-link short-circuit, so an allowlist still
	 * cannot be routed around by forwarding a share link.
	 *
	 * @return WP_Error|null
	 */
	public static function ip_refusal() {
		if ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::ip_allowed() ) {
			return new WP_Error( 'filedeck_ip_blocked', __( 'This document is not available from your network.', 'filedeck' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Count the download and redirect to the file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function download( $request ) {
		if ( self::rate_limited( 'download', 60, MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$post_id = (int) $request['id'];

		$fdk_ip = self::ip_refusal();
		if ( $fdk_ip ) {
			return $fdk_ip;
		}

		// Signed, time-limited links, of two kinds. A share link, which an
		// owner made for a named recipient, is the authorization: a valid one
		// bypasses the per-visitor access checks AND the gates below (but not
		// existence/expiry). A page link, which a page made for the visitor
		// viewing it, stands in only for who that visitor is, so it bypasses
		// the access checks and every gate still applies ($signed stays false;
		// see FileDeck_Files::page_url()). A genuine-but-stale link returns 410.
		$signed  = false;
		$vouched = false;
		$sig     = (string) $request->get_param( 'fdk_sig' );
		$once    = (string) $request->get_param( 'fdk_once' );
		if ( '' !== $sig && class_exists( 'FileDeck_Files' ) ) {
			$page  = FileDeck_Files::is_page_link( $request );
			$state = FileDeck_Files::verify( $post_id, (int) $request->get_param( 'fdk_exp' ), $sig, $once, $page );
			if ( 'expired' === $state ) {
				return new WP_Error( 'filedeck_link_expired', __( 'This download link has expired.', 'filedeck' ), array( 'status' => 410 ) );
			}
			if ( 'spent' === $state ) {
				return new WP_Error( 'filedeck_link_spent', __( 'This download link has already been used.', 'filedeck' ), array( 'status' => 410 ) );
			}
			$signed  = ( 'valid' === $state && ! $page );
			$vouched = ( 'valid' === $state && $page );
		}

		$valid = self::validate( $post_id, $signed || $vouched );

		if ( true !== $valid ) {
			return $valid;
		}
		$fdk_pw = self::page_link_password_refusal( $post_id, $vouched );
		if ( $fdk_pw ) {
			return $fdk_pw;
		}

		// A METERED document is not served to automated clients.
		//
		// The download counter is deliberately crawler-suppressed — a Googlebot
		// fetch is not a download anybody made — and the limit is enforced
		// against that counter, so `curl -A bot` could replay a one-time link
		// without ever advancing it. Counting crawlers instead would fix that
		// and break something worse: real crawlers would spend a public
		// whitepaper's "first 100 downloads" before any human arrived.
		//
		// Refusing resolves both. A genuine crawler has no need of a file whose
		// availability is rationed, and a spoofed UA buys a refusal rather than
		// a free download — it fails CLOSED, so claiming to be a bot costs the
		// caller the file.
		//
		// It lives HERE, at the serving entry point, and deliberately NOT in
		// validate(). validate() is a shared verdict that render paths reuse to
		// decide what to DRAW (FileDeck_Render::download_link, ::render_embed,
		// the search filter). Making its answer depend on the User-Agent made a
		// metered document render as a padlock to Googlebot — and, behind any
		// URL-keyed page cache, to every human served that cached copy
		// afterwards. Same reason lifecycle_state() was split out of validate().
		if ( self::is_crawler() && (int) get_post_meta( $post_id, '_filedeck_download_limit', true ) > 0 ) {
			return new WP_Error(
				'filedeck_crawler_refused',
				__( 'This document is not available to automated clients.', 'filedeck' ),
				array( 'status' => 403 )
			);
		}

		// Hotlink protection: refuse a download requested from another site's
		// page. Only when a Referer is actually present — a bare URL, a
		// bookmark and most email clients send none, and refusing those would
		// break ordinary use to stop nothing. Signed share links are exempt:
		// they are meant to be forwarded, and a recipient clicking one out of
		// webmail legitimately arrives with a foreign referrer.
		if ( ! $signed && ! empty( FileDeck_Settings::get()['block_hotlink'] ) ) {
			$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
			if ( '' !== $referer ) {
				$from = wp_parse_url( $referer, PHP_URL_HOST );
				$here = wp_parse_url( home_url(), PHP_URL_HOST );
				/**
				 * Hosts allowed to link straight to downloads, beyond this site.
				 *
				 * @param string[] $hosts   Additional permitted referrer hosts.
				 * @param int      $post_id Document ID.
				 */
				$allowed = (array) apply_filters( 'filedeck_hotlink_allowed_hosts', array(), $post_id );
				$allowed[] = $here;
				if ( $from && ! in_array( strtolower( (string) $from ), array_map( 'strtolower', array_filter( $allowed ) ), true ) ) {
					return new WP_Error( 'filedeck_hotlink_blocked', __( 'Downloads are not available from that site.', 'filedeck' ), array( 'status' => 403 ) );
				}
			}
		}

		// Lead capture gate: when enabled, the direct URL must not bypass the
		// form — require a token issued by the /lead endpoint. A signed share
		// link is exempt (it already carries authorization).
		if ( ! $signed && class_exists( 'FileDeck_Leads' ) && FileDeck_Leads::enabled()
			&& ! FileDeck_Leads::token_valid( isset( $request['fdk_lt'] ) ? $request['fdk_lt'] : '', $post_id ) ) {
			return new WP_Error( 'filedeck_lead_required', __( 'Please provide your details before downloading.', 'filedeck' ), array( 'status' => 403 ) );
		}

		/**
		 * Final allow/deny gate for a download the visitor is otherwise entitled
		 * to. The premium build's per-role download quotas hook this; free core
		 * never denies (the default stays true, so free behaviour is unchanged).
		 * Return true to allow, or a WP_Error to deny with a specific message.
		 *
		 * @param true|WP_Error $allowed Whether the download may proceed.
		 * @param int           $post_id Document ID.
		 * @param bool          $signed  Whether a valid signed share link authorised this request.
		 */
		$allowed = apply_filters( 'filedeck_download_allowed', true, $post_id, $signed );
		if ( true !== $allowed ) {
			return ( $allowed instanceof WP_Error )
				? $allowed
				: new WP_Error( 'filedeck_download_denied', __( 'Downloads are limited right now. Please try again later.', 'filedeck' ), array( 'status' => 429 ) );
		}

		// One of the document's supporting files (Pro), chosen with ?file=. It
		// is served under the document's own access, already checked above,
		// so it must be one this document may hand out: any other attachment
		// id is refused, never looked up, and so is one another document now
		// keeps protected (servable_extra_file_ids()). Decided BEFORE a
		// single-use link is spent, so a refused file does not use it up.
		//
		// Or one of its earlier versions, when the document shows them to
		// visitors (Pro, filedeck_shared_version_ids): served the same way,
		// under the same access and gates. Free core shares none, so on a
		// free or downgraded site an earlier version is not served at all.
		$extra = absint( $request->get_param( 'file' ) );
		if ( $extra ) {
			// A share link vouches for the file it was made for: the file id
			// is not in its signature, so it does not open the document's
			// supporting files as well. (A page link stands in for the
			// visitor, not for a file, and goes on to the checks below.)
			if ( $signed ) {
				return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to download this document.', 'filedeck' ), array( 'status' => 403 ) );
			}
			$is_supporting = in_array( $extra, FileDeck_Post_Type::extra_file_ids( $post_id ), true );
			/**
			 * The earlier versions of a document a visitor may download with
			 * ?file=. Pro fills it for a document set to show its previous
			 * versions, leaving out any file another document keeps protected.
			 *
			 * @param int[] $ids     Default none.
			 * @param int   $post_id Document ID.
			 */
			$is_version = ! $is_supporting && in_array( $extra, array_map( 'intval', (array) apply_filters( 'filedeck_shared_version_ids', array(), $post_id ) ), true );
			if ( ( ! $is_supporting && ! $is_version ) || 'attachment' !== get_post_type( $extra ) ) {
				return new WP_Error( 'filedeck_no_file', __( 'No such file in this document.', 'filedeck' ), array( 'status' => 404 ) );
			}
			if ( $is_supporting && ! in_array( $extra, FileDeck_Post_Type::servable_extra_file_ids( $post_id ), true ) ) {
				return new WP_Error( 'filedeck_forbidden', __( 'You do not have permission to download this document.', 'filedeck' ), array( 'status' => 403 ) );
			}
			// Whatever filled the list above, an earlier file another, restricted
			// document keeps protected is not served under this one's access.
			if ( $is_version && class_exists( 'FileDeck_Files' ) && FileDeck_Files::protecting_claimants( $extra, $post_id, true ) ) {
				return new WP_Error( 'filedeck_no_file', __( 'No such file in this document.', 'filedeck' ), array( 'status' => 404 ) );
			}
			// Nor a file the malware scan holds (flagged, or still waiting for
			// its verdict), whatever the document's own state says: the hold
			// is the file's. Read by its key (the scan module's META_HOLD),
			// which outlives that module and the free build's strip.
			if ( get_post_meta( $extra, '_filedeck_scan_hold', true ) ) {
				return new WP_Error( 'filedeck_no_file', __( 'No such file in this document.', 'filedeck' ), array( 'status' => 404 ) );
			}
		}

		// The download is now certain to be served, so a single-use link is spent
		// HERE rather than at verification — a request turned away by the IP
		// rules, the crawler refusal or a quota must not consume the one use.
		// The claim is atomic, so two simultaneous clicks cannot both win; the
		// loser is refused rather than quietly served a second copy.
		if ( $signed && '' !== $once && class_exists( 'FileDeck_Files' )
			&& ! FileDeck_Files::spend_once( $once, (int) $request->get_param( 'fdk_exp' ) ) ) {
			return new WP_Error( 'filedeck_link_spent', __( 'This download link has already been used.', 'filedeck' ), array( 'status' => 410 ) );
		}

		$file_id      = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
		$external_url = (string) get_post_meta( $post_id, '_filedeck_external_url', true );

		// A supporting file (checked above) replaces the main file from here
		// on; the main file's cloud and transform hooks below are skipped.
		if ( $extra ) {
			$file_id      = $extra;
			$external_url = '';
		}

		// A restricted document's local file must NEVER be handed out as a public
		// uploads URL — that would be an ungated second door to a file the access
		// check just guarded. Stream it through PHP instead, and opportunistically
		// move it into the deny-all vault so its raw URL stops resolving too.
		if ( $file_id && class_exists( 'FileDeck_Files' ) ) {
			$protected = FileDeck_Files::is_protected_doc( $post_id );
			if ( ! $protected && class_exists( 'FileDeck_Access' ) && FileDeck_Access::is_restricted( $post_id ) ) {
				FileDeck_Files::sync( $post_id );
				$protected = FileDeck_Files::is_protected_doc( $post_id );
				$restricted = true;
			} else {
				$restricted = class_exists( 'FileDeck_Access' ) && FileDeck_Access::is_restricted( $post_id );
			}
			if ( $protected || $restricted ) {
				self::count_download( $post_id );

				/**
				 * A serving URL for a protected download, instead of streaming
				 * through PHP. The premium vault offload returns a short-lived
				 * presigned bucket URL here; free core attaches nothing, and
				 * an empty value streams locally exactly as before. Only fires
				 * after every access gate has allowed the download.
				 *
				 * @param string $offload_url Default ''.
				 * @param int    $post_id     Document ID.
				 * @param int    $file_id     Attachment ID.
				 */
				$offload_url = (string) apply_filters( 'filedeck_protected_download_url', '', $post_id, $file_id );
				if ( '' !== $offload_url ) {
					$response = new WP_REST_Response( null, 302 );
					$response->header( 'Location', esc_url_raw( $offload_url ) );
					$response->header( 'X-Robots-Tag', 'noindex' );
					return $response;
				}

				FileDeck_Files::serve( $file_id, 'inline' === self::delivery( $post_id ) ? 'inline' : 'attachment' );
				return new WP_Error( 'filedeck_serve_failed', __( 'The file could not be read.', 'filedeck' ), array( 'status' => 500 ) );
			}
		}

		// A supporting file always streams (Pro, which is where they exist):
		// serve() runs the per-file transforms (the AI tier's PDF watermark
		// stamps by file, not by document) and keeps its uploads address out
		// of the visitor's hands.
		if ( $extra && class_exists( 'FileDeck_Files' ) ) {
			self::count_download( $post_id );
			FileDeck_Files::serve( $file_id, 'inline' === self::delivery( $post_id ) ? 'inline' : 'attachment' );
			return new WP_Error( 'filedeck_serve_failed', __( 'The file could not be read.', 'filedeck' ), array( 'status' => 500 ) );
		}

		// Per-document delivery override (free): a document set to "force
		// download" or "open in browser" needs a Content-Disposition header,
		// which a redirect to the uploads URL can't set — so stream it instead.
		// Only applies to local files; external URLs keep redirecting (the
		// target server decides), and a missing local path falls through to the
		// redirect flow below.
		/**
		 * Whether this download must be streamed through PHP even with no
		 * delivery override — a module that transforms the served bytes (the
		 * AI tier's PDF watermarking) cannot work across a redirect. Free
		 * core attaches nothing, so the redirect behaviour is unchanged.
		 *
		 * @param bool $force   Default false.
		 * @param int  $post_id Document ID.
		 */
		$force_stream = (bool) apply_filters( 'filedeck_force_stream', false, $post_id );

		$delivery = self::delivery( $post_id );
		if ( ( '' !== $delivery || $force_stream ) && $file_id ) {
			$path = get_attached_file( $file_id );
			if ( $path && file_exists( $path ) ) {
				$disposition = 'inline' === $delivery ? 'inline' : 'attachment';
				self::count_download( $post_id );
				if ( class_exists( 'FileDeck_Files' ) ) {
					// Premium build: serve via FileDeck_Files so the optional
					// integrity check applies. Exits on success.
					FileDeck_Files::serve( $file_id, $disposition );
					return new WP_Error( 'filedeck_serve_failed', __( 'The file could not be read.', 'filedeck' ), array( 'status' => 500 ) );
				}
				self::stream( $path, $disposition );
			}
			// Missing local path: fall through to the redirect flow below.
		}

		$url = '';
		if ( $file_id ) {
			$url = wp_get_attachment_url( $file_id );
		} elseif ( $external_url ) {
			$url = $external_url;
		}

		if ( ! $url ) {
			return new WP_Error( 'filedeck_no_file', __( 'No file attached to this document.', 'filedeck' ), array( 'status' => 404 ) );
		}

		/**
		 * Filter the resolved download URL just before redirect. Lets cloud
		 * storage (e.g. S3) mint a fresh short-lived signed URL per download for
		 * a document it backs, instead of storing one that would expire.
		 *
		 * @param string $url     Resolved file URL.
		 * @param int    $post_id Document ID.
		 */
		if ( ! $extra ) {
			$url = (string) apply_filters( 'filedeck_download_url', $url, $post_id );
		}

		self::count_download( $post_id );

		if ( ! $extra ) {
			/**
			 * Fires after the download is counted, before the redirect. A cloud
			 * provider that cannot hand out a redirectable URL (Google Drive) hooks
			 * this to stream the file through PHP and exit. Redirect-capable providers
			 * (S3, Dropbox) do nothing here — they resolved a URL via the filter above.
			 *
			 * @param int $post_id Document ID.
			 */
			do_action( 'filedeck_pre_download', $post_id );
		}

		// A file in a folder the web server refuses to serve directly, such as
		// another plugin's private folder: the redirect would end in a 403, so
		// stream it instead, opened in the browser the way the redirect would
		// have been (a type the browser cannot show is still saved).
		$refused = self::refused_file_path( $file_id, $url );
		if ( '' !== $refused ) {
			if ( class_exists( 'FileDeck_Files' ) ) {
				// Premium build: the same serve, integrity check and filename
				// as a protected download. Exits on success.
				FileDeck_Files::serve( $file_id, 'inline' );
				return new WP_Error( 'filedeck_serve_failed', __( 'The file could not be read.', 'filedeck' ), array( 'status' => 500 ) );
			}
			self::stream( $refused, 'inline' );
		}

		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $url ) );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}

	/**
	 * The user actually behind this request, even on a nonce-less REST call.
	 *
	 * Download links are ordinary <a href> navigations to a filedeck/v1 route.
	 * A navigation carries the auth cookie but no X-WP-Nonce header, and core's
	 * rest_cookie_check_errors() treats that as anonymous outright:
	 *
	 *     if ( null === $nonce ) {
	 *         // No nonce at all, so act as if it's an unauthenticated request.
	 *         wp_set_current_user( 0 );
	 *
	 * So get_current_user_id() is 0 inside every download, for a signed-in
	 * visitor, on every install. Anything that needs to know WHO is acting —
	 * per-role quotas, the compliance audit row, terms acceptance — must ask
	 * this rather than the current user, or it silently sees an anonymous
	 * visitor and meters/records accordingly.
	 *
	 * Deliberately NOT fixed by calling wp_set_current_user() in the download
	 * handler: that would also re-point FileDeck_Access::can_view() mid-request,
	 * changing who can read what — a far larger blast radius than the metering
	 * question this exists to answer.
	 *
	 * Identification only, never authorization. The cookie is validated by core
	 * so it cannot be forged, but a caller needing a capability check must still
	 * make one.
	 *
	 * @return int User ID, or 0 when genuinely anonymous.
	 */
	public static function acting_user_id() {
		$uid = get_current_user_id();
		if ( $uid ) {
			return (int) $uid;
		}
		$validated = wp_validate_auth_cookie( '', 'logged_in' );
		return $validated ? (int) $validated : 0;
	}

	/**
	 * The requesting IP (best-effort; used for abuse throttling keys and the
	 * Pro download log).
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $ip ? $ip : 'unknown';
	}

	/**
	 * Per-IP abuse throttle. Returns true when the caller is over the limit.
	 *
	 * @param string $bucket Named bucket.
	 * @param int    $max    Max requests per window.
	 * @param int    $window Window in seconds.
	 * @return bool
	 */
	public static function rate_limited( $bucket, $max, $window ) {
		/** Allow trusted contexts (logged-in editors, tests) to opt out. */
		if ( (bool) apply_filters( 'filedeck_skip_rate_limit', false, $bucket ) ) {
			return false;
		}
		$key   = 'filedeck_rl_' . $bucket . '_' . md5( self::client_ip() );
		$count = (int) get_transient( $key );
		if ( $count >= (int) $max ) {
			return true;
		}
		set_transient( $key, $count + 1, (int) $window );
		return false;
	}

	/**
	 * Site-wide daily ceiling for a named bucket. Unlike rate_limited() (per-IP),
	 * this is a single global counter per calendar day — the brake for paid
	 * outbound work (AI provider calls on the owner's key) that an attacker could
	 * otherwise run up from rotating IPs. Returns true when the day's cap is hit;
	 * increments only when under it.
	 *
	 * Work that comes in sizes (embedding a document is up to MAX_CHUNKS
	 * provider inputs, not one) claims its whole size in the one atomic step,
	 * so a large batch cannot slip in under a nearly spent ceiling, and the
	 * ceiling can be stated in the unit that is actually paid for.
	 *
	 * @param string $bucket Named bucket.
	 * @param int    $max    Max operations per day.
	 * @param int    $amount Operations this call claims (at least 1).
	 * @return bool
	 */
	public static function daily_capped( $bucket, $max, $amount = 1 ) {
		if ( (bool) apply_filters( 'filedeck_skip_rate_limit', false, $bucket ) ) {
			return false;
		}
		$key = 'filedeck_cap_' . $bucket . '_' . gmdate( 'Ymd' );
		$max = (int) $max;

		// Claim a slot with an ATOMIC increment, then judge the result. A
		// read-then-write (get_transient, compare, set_transient) loses updates
		// under concurrency: fifty simultaneous requests all read the same count
		// and all write count+1, so fifty paid provider calls advance the counter
		// by one. That defeats the whole point of this ceiling, which exists
		// because rotating IPs already sidestep the per-IP throttle.
		$count = self::bump_counter( $key, DAY_IN_SECONDS, $amount );

		// The claim is taken before the verdict, so an over-cap request has
		// already consumed its (rejected) slot — the counter can run slightly
		// past $max under load, which is the safe direction for a spend brake.
		return $count > $max;
	}

	/**
	 * Add to a counter without losing concurrent increments, and return the
	 * new value ($by for the first caller).
	 *
	 * @param string $key Transient key.
	 * @param int    $ttl Lifetime in seconds.
	 * @param int    $by  How much to add (at least 1).
	 * @return int New counter value.
	 */
	public static function bump_counter( $key, $ttl, $by = 1 ) {
		$by = max( 1, (int) $by );
		// A real (external) object cache has an atomic INCR in the backend.
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'filedeck', $ttl );
			$new = wp_cache_incr( $key, $by, 'filedeck' );
			// An unreadable counter must not read as "plenty of budget left".
			return ( false === $new ) ? PHP_INT_MAX : (int) $new;
		}

		// Otherwise the transient is a plain options row, and a single UPDATE
		// statement is atomic in MySQL — every concurrent request gets its own
		// increment instead of all writing the same stale value.
		global $wpdb;
		$name    = '_transient_' . $key;
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic read-modify-write; the transient API cannot express it.
			$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s", $by, $name )
		);
		if ( ! $updated ) {
			// No row yet (first call of the day). set_transient writes the
			// companion timeout row too, so the counter still expires.
			set_transient( $key, $by, $ttl );
			return $by;
		}
		// The UPDATE went behind the options cache; drop the stale entry so the
		// read below sees what we just wrote. (Transients with an expiry are not
		// autoloaded, so `alloptions` is not involved.)
		wp_cache_delete( $name, 'options' );
		return (int) get_option( $name, 1 );
	}

	/**
	 * Read a counter written by bump_counter().
	 *
	 * MUST be paired with it: bump_counter() has two storage paths, and they
	 * are not both readable with get_transient(). On a site with an external
	 * object cache it writes to cache group 'filedeck', while get_transient()
	 * reads group 'transient' — so a reader using get_transient() would see 0
	 * forever, and whatever ceiling it guards would silently stop enforcing on
	 * exactly the busy sites that need it.
	 *
	 * @param string $key Transient key.
	 * @return int Current counter value (0 when unset).
	 */
	public static function counter( $key ) {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, 'filedeck' );
		}
		return (int) get_transient( $key );
	}

	/**
	 * Standard 429 response.
	 *
	 * @return WP_Error
	 */
	public static function too_many() {
		return new WP_Error( 'filedeck_rate_limited', __( 'Too many requests. Please slow down and try again shortly.', 'filedeck' ), array( 'status' => 429 ) );
	}
}
