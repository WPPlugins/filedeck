<?php
/**
 * Old links keep working after a migration (free core).
 *
 * A site that moves its downloads into FileDeck with a one-click importer has
 * years of links pointing at the plugin it left: download URLs in emails and
 * menus, item pages in search results, and shortcodes inside hundreds of
 * posts. Once that plugin is switched off, every one of them 404s or prints as
 * raw `[shortcode]` text. This module answers them from FileDeck instead:
 *
 * - an old DOWNLOAD link goes to the file — straight to it when nothing stands
 *   between this visitor and the file, otherwise to the document's page, where
 *   login, password and download-form prompts already live;
 * - an old ITEM or CATEGORY page moves permanently (301) to its FileDeck page;
 * - an old SHORTCODE renders FileDeck's own download button or library.
 *
 * It is driven entirely by the provenance the importers write onto each
 * document (`_filedeck_import_src` = `<source key>:<source id>`), so it does
 * nothing on a site that never imported. It stands aside, source by source,
 * while the original plugin is still active — that plugin answers its own
 * links, and the importers deliberately support running both side by side.
 *
 * It lives in free core on purpose: links a site published must not break
 * because a licence lapsed. Nothing here is gated, and it reads only the
 * site's own data — the source plugin's posts, terms and options as they
 * already sit in the database. No source plugin code, markup or copy is used;
 * plugins are named only to identify the links being answered.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Legacy link + shortcode continuity for migrated libraries.
 */
class FileDeck_Legacy_Links {

	/**
	 * The importers' provenance meta. The premium build's import engine writes
	 * it under the same key; the plugin suite asserts the two never drift.
	 */
	const SRC_META = '_filedeck_import_src';

	/**
	 * Option caching which sources this site has imported from (so a request
	 * never pays for a lookup on a site that has nothing to answer).
	 */
	const SOURCES_OPTION = 'filedeck_legacy_sources';

	/**
	 * Hook registrations.
	 */
	public static function init() {
		// Before redirect_canonical() (priority 10), which would otherwise
		// "guess" a 404'd old slug onto whatever post looks most similar.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 1 );
		// Late, so a source plugin that is still active has registered its own
		// post types and shortcodes first — and keeps them.
		add_action( 'init', array( __CLASS__, 'register_shortcodes' ), 99 );

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'meta_changed' ), 10, 3 );
		}
		add_action( 'filedeck_upgraded', array( __CLASS__, 'record_bsk_categories' ) );
	}

	/**
	 * The sources whose links are answered, keyed by importer source key.
	 *
	 * 'post_type' is the source's own item type: registered means the plugin
	 * is active (stand aside), and its rows are where an old slug resolves.
	 * 'shortcodes' maps each tag to how it renders: 'single' (one document's
	 * download control), 'embed' (one document's in-page viewer) or 'list' (a
	 * library), with the attribute names that carry the source's ids, category
	 * or tag; 'bsk-pdfs' and 'bsk-category' are BSK PDF Manager's two families,
	 * translated by render_bsk().
	 *
	 * @return array<string,array>
	 */
	public static function sources() {
		return array(
			'download-monitor'        => array(
				'post_type'  => 'dlm_download',
				'shortcodes' => array(
					'download'  => array( 'type' => 'single' ),
					'downloads' => array(
						'type'     => 'list',
						'category' => 'category',
						'tag'      => 'tag',
						'include'  => 'include',
						'exclude'  => 'exclude',
					),
				),
			),
			'wp-download-manager'     => array(
				'post_type'  => 'wpdmpro',
				'shortcodes' => array(
					'wpdm_package'      => array( 'type' => 'single' ),
					'wpdm_direct_link'  => array(
						'type'  => 'single',
						'style' => 'text',
						'text'  => 'link_label',
					),
					'wpdm_category'     => array(
						'type'     => 'list',
						'category' => 'id',
					),
					'wpdm_all_packages' => array( 'type' => 'list' ),
				),
			),
			'simple-download-monitor' => array(
				'post_type'  => 'sdm_downloads',
				'shortcodes' => array(
					'sdm_download'              => array(
						'type' => 'single',
						'text' => 'button_text',
					),
					'sdm_download_link'         => array(
						'type'  => 'single',
						'style' => 'text',
					),
					'sdm_show_all_dl'           => array( 'type' => 'list' ),
					'sdm_show_dl_from_category' => array(
						'type'     => 'list',
						'category' => 'category_slug',
					),
				),
			),
			'shared-files'            => array(
				'post_type'  => 'shared_file',
				'shortcodes' => array(
					'shared_files' => array(
						'type'     => 'list',
						'category' => 'category',
					),
				),
			),
			'simple-file-list'        => array(
				// No post type: its library is a folder on disk. Active-ness is
				// read from its shortcode instead (see source_active()).
				'post_type'  => '',
				'shortcodes' => array(
					'eeSFL' => array(
						'type'   => 'list',
						'folder' => 'showfolder',
					),
				),
			),
			'bsk-pdf-manager'         => array(
				// No post type either: its PDFs and categories are rows in its
				// own tables. Its ids are table ids, so the shortcodes are
				// translated by render_bsk() rather than the generic list map.
				'post_type'  => '',
				'shortcodes' => array(
					'bsk-pdfm-pdfs-ul'           => array( 'type' => 'bsk-pdfs' ),
					'bsk-pdfm-pdfs-ol'           => array( 'type' => 'bsk-pdfs' ),
					'bsk-pdfm-pdfs-dropdown'     => array( 'type' => 'bsk-pdfs' ),
					'bsk-pdfm-pdfs-columns'      => array(
						'type'   => 'bsk-pdfs',
						'layout' => 'grid',
					),
					'bsk-pdfm-pdfs-embed'        => array( 'type' => 'embed' ),
					'bsk-pdfm-category-ul'       => array( 'type' => 'bsk-category' ),
					'bsk-pdfm-category-ol'       => array( 'type' => 'bsk-category' ),
					'bsk-pdfm-category-dropdown' => array( 'type' => 'bsk-category' ),
					'bsk-pdfm-category-columns'  => array(
						'type'   => 'bsk-category',
						'layout' => 'grid',
					),
					'bsk-pdfm-selector-ul'       => array( 'type' => 'bsk-category' ),
					'bsk-pdfm-selector-ol'       => array( 'type' => 'bsk-category' ),
					'bsk-pdfm-selector-dropdown' => array( 'type' => 'bsk-category' ),
					'bsk-pdfm-selector-columns'  => array(
						'type'   => 'bsk-category',
						'layout' => 'grid',
					),
				),
			),
		);
	}

	/**
	 * Whether a source plugin is still running on this site.
	 *
	 * @param string $key Source key.
	 * @return bool
	 */
	public static function source_active( $key ) {
		$sources = self::sources();
		if ( ! isset( $sources[ $key ] ) ) {
			return false;
		}
		$pt = $sources[ $key ]['post_type'];
		if ( '' !== $pt ) {
			return post_type_exists( $pt );
		}
		// A source without a post type is active when it has claimed its own
		// shortcode — and register_shortcodes() never claims one that is taken.
		foreach ( array_keys( $sources[ $key ]['shortcodes'] ) as $tag ) {
			if ( shortcode_exists( $tag ) && ! self::owns_shortcode( $tag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sources this site has imported documents from.
	 *
	 * Cached in an option and cleared whenever a document's provenance changes,
	 * so ordinary requests read one autoloaded value. The cache remembers which
	 * sources it looked for: a source added in a later release is looked for
	 * on the first request after the update, not read as "never imported" from
	 * an answer given before it existed. (Older caches are a bare list, so they
	 * are looked up again once.)
	 *
	 * @return string[]
	 */
	public static function imported_sources() {
		$keys   = array_keys( self::sources() );
		$cached = get_option( self::SOURCES_OPTION, null );
		if ( is_array( $cached ) && isset( $cached['probed'], $cached['found'] ) && $keys === $cached['probed'] ) {
			return (array) $cached['found'];
		}
		global $wpdb;
		$found = array();
		foreach ( $keys as $key ) {
			$hit = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an existence probe whose answer is cached in an option.
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s LIMIT 1",
					self::SRC_META,
					$wpdb->esc_like( $key . ':' ) . '%'
				)
			);
			if ( $hit ) {
				$found[] = $key;
			}
		}
		update_option(
			self::SOURCES_OPTION,
			array(
				'probed' => $keys,
				'found'  => $found,
			),
			true
		);
		return $found;
	}

	/**
	 * Whether a source's links should be answered here: documents were
	 * imported from it and the plugin itself is no longer running.
	 *
	 * @param string $key Source key.
	 * @return bool
	 */
	public static function answering( $key ) {
		return in_array( $key, self::imported_sources(), true ) && ! self::source_active( $key );
	}

	/**
	 * Clear the imported-sources cache when provenance is written or removed.
	 *
	 * @param int|int[] $meta_ids  Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 */
	public static function meta_changed( $meta_ids, $object_id, $meta_key ) {
		if ( self::SRC_META === $meta_key ) {
			delete_option( self::SOURCES_OPTION );
		}
	}

	/**
	 * The published FileDeck document imported from a source record.
	 *
	 * @param string $key       Source key.
	 * @param int    $source_id Source record ID.
	 * @return int Document ID, or 0.
	 */
	public static function document_for( $key, $source_id ) {
		$source_id = absint( $source_id );
		if ( ! $source_id ) {
			return 0;
		}
		// A direct query, not get_posts(): the lookup must not be narrowed by
		// the visitor (access is decided by the caller, on the document found,
		// not by hiding it here), and wordpress.org forbids switching query
		// filters off. Oldest first, so a later Duplicate of the document (which
		// would carry the same provenance) never takes over its old links.
		global $wpdb;
		$hit = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup per old link, on a 404 or an old query parameter only.
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
				 WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_key = %s AND m.meta_value = %s
				 ORDER BY p.ID ASC LIMIT 1",
				FileDeck_Post_Type::POST_TYPE,
				self::SRC_META,
				$key . ':' . $source_id
			)
		);
		return $hit ? (int) $hit : 0;
	}

	/**
	 * A source item's ID from its slug. The source's rows stay in wp_posts
	 * after its plugin is switched off; only its post type registration goes.
	 *
	 * @param string $post_type Source post type.
	 * @param string $segment   URL path segment.
	 * @return int
	 */
	protected static function source_id_by_slug( $post_type, $segment ) {
		global $wpdb;
		$slug = sanitize_title( rawurldecode( (string) $segment ) );
		if ( '' === $slug || '' === $post_type ) {
			return 0;
		}
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the type is unregistered, so WP_Query cannot see these rows; only reached on a 404 for an imported source.
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s ORDER BY ID ASC LIMIT 1",
				$post_type,
				$slug
			)
		);
	}

	/**
	 * Resolve an old URL to where FileDeck answers it.
	 *
	 * @param string $path   Request path relative to the site's home, no slashes at the ends.
	 * @param array  $query  Query-string parameters.
	 * @param bool   $is_404 Whether WordPress found nothing at this path. Path
	 *                       rules only ever claim a 404, so a real page that
	 *                       happens to share an old prefix is never hijacked.
	 * @return array{url:string,status:int}|null
	 */
	public static function resolve( $path, array $query, $is_404 ) {
		$path = trim( (string) $path, '/' );

		// Query-string download links work on any URL, usually the home page.
		if ( isset( $query['wpdmdl'] ) && self::answering( 'wp-download-manager' ) ) {
			return self::download_target( self::document_for( 'wp-download-manager', (int) $query['wpdmdl'] ) );
		}
		if ( isset( $query['sdm_process_download'], $query['download_id'] ) && self::answering( 'simple-download-monitor' ) ) {
			return self::download_target( self::document_for( 'simple-download-monitor', (int) $query['download_id'] ) );
		}

		if ( ! $is_404 || '' === $path ) {
			return null;
		}
		$parts = explode( '/', $path );

		// Download Monitor: /<endpoint>/<id or slug>/. The endpoint is the
		// site's own setting ("download" unless renamed), read from its option.
		if ( 2 === count( $parts ) && self::answering( 'download-monitor' ) ) {
			$endpoint = sanitize_title( (string) get_option( 'dlm_download_endpoint', 'download' ) );
			if ( $parts[0] === ( '' !== $endpoint ? $endpoint : 'download' ) ) {
				$src = ctype_digit( $parts[1] ) ? (int) $parts[1] : self::source_id_by_slug( 'dlm_download', $parts[1] );
				$doc = self::document_for( 'download-monitor', $src );
				if ( $doc ) {
					return self::download_target( $doc );
				}
			}
		}

		// WordPress Download Manager: item pages and category pages.
		if ( 2 === count( $parts ) && self::answering( 'wp-download-manager' ) ) {
			if ( 'download' === $parts[0] ) {
				$doc = self::document_for( 'wp-download-manager', self::source_id_by_slug( 'wpdmpro', $parts[1] ) );
				if ( $doc ) {
					return self::page_target( $doc );
				}
			}
			if ( 'download-category' === $parts[0] ) {
				return self::category_target( $parts[1] );
			}
		}

		// Simple Download Monitor: item pages and category pages.
		if ( 2 === count( $parts ) && self::answering( 'simple-download-monitor' ) ) {
			if ( 'sdm_downloads' === $parts[0] ) {
				$doc = self::document_for( 'simple-download-monitor', self::source_id_by_slug( 'sdm_downloads', $parts[1] ) );
				if ( $doc ) {
					return self::page_target( $doc );
				}
			}
			if ( 'sdm_categories' === $parts[0] ) {
				return self::category_target( $parts[1] );
			}
		}

		// Shared Files: /shared-files/<id>/<filename>.
		if ( count( $parts ) >= 2 && 'shared-files' === $parts[0] && ctype_digit( $parts[1] ) && self::answering( 'shared-files' ) ) {
			return self::download_target( self::document_for( 'shared-files', (int) $parts[1] ) );
		}

		return null;
	}

	/**
	 * Where an old DOWNLOAD link should land for this visitor.
	 *
	 * Straight to the file when nothing stands in the way: the visitor may open
	 * it, it is live, no post password, and no download gate (lead form, terms,
	 * form, bot check) is waiting for this visitor. Anything else lands on the
	 * document's page, which already knows how to ask for each of those —
	 * sending the visitor to the download route instead would only show them a
	 * refusal. Hotlink protection likewise routes via the page: an old link on
	 * another site arrives with that site as the referrer.
	 *
	 * @param int $doc Document ID (0 = nothing to answer).
	 * @return array{url:string,status:int}|null
	 */
	protected static function download_target( $doc ) {
		$doc = (int) $doc;
		if ( ! $doc ) {
			return null;
		}
		$plain = FileDeck_Access::can_view( $doc )
			&& '' === FileDeck_REST::lifecycle_state( $doc )
			&& ! post_password_required( $doc )
			&& ! FileDeck_Render::download_gated()
			&& empty( FileDeck_Settings::get()['block_hotlink'] );
		if ( $plain ) {
			$url = FileDeck_Render::visitor_download_url( $doc );
			if ( '' !== $url ) {
				// 302: a download is an action, not a page that moved.
				return array(
					'url'    => $url,
					'status' => 302,
				);
			}
		}
		return self::page_target( $doc, 302 );
	}

	/**
	 * Where an old ITEM page should land: the document's own page.
	 *
	 * A visitor who may not open the document is not told where it lives: a
	 * logged-out one is sent to log in and come back, a logged-in one gets the
	 * ordinary 404.
	 *
	 * @param int $doc    Document ID.
	 * @param int $status Redirect status for a viewer (301 for a moved page).
	 * @return array{url:string,status:int}|null
	 */
	protected static function page_target( $doc, $status = 301 ) {
		$doc = (int) $doc;
		if ( ! $doc ) {
			return null;
		}
		if ( FileDeck_Access::can_view( $doc ) ) {
			$url = get_permalink( $doc );
			return $url ? array(
				'url'    => $url,
				'status' => (int) $status,
			) : null;
		}
		// Sign-in only where the document's existence is not itself private
		// (named people, client areas): there, an old link answers the same
		// not-found as a link that maps to nothing.
		if ( ! is_user_logged_in() && ! FileDeck_Access::existence_is_secret( $doc ) ) {
			return array(
				'url'    => FileDeck_Access::login_url( self::current_url() ),
				'status' => 302,
			);
		}
		return null;
	}

	/**
	 * Where an old CATEGORY page should land: the FileDeck category the
	 * importer recreated under the same slug.
	 *
	 * @param string $segment URL path segment (the old category slug).
	 * @return array{url:string,status:int}|null
	 */
	protected static function category_target( $segment ) {
		$term = get_term_by( 'slug', sanitize_title( rawurldecode( (string) $segment ) ), FileDeck_Post_Type::TAX_CAT );
		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}
		// A client area this visitor is outside answers like an unknown slug,
		// so an old link cannot confirm the area's name.
		if ( in_array( (int) $term->term_id, FileDeck_Access::failing_client_area_ids(), true ) ) {
			return null;
		}
		$url = get_term_link( $term );
		return is_wp_error( $url ) ? null : array(
			'url'    => $url,
			'status' => 301,
		);
	}

	/**
	 * This request's URL, rebuilt on the site's own host (never the Host
	 * header) so it is safe as a login redirect target.
	 *
	 * @return string
	 */
	protected static function current_url() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url( '/' ) );
		return ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
	}

	/**
	 * The request path relative to the site's home (subdirectory installs
	 * included), without slashes at either end.
	 *
	 * @return string
	 */
	protected static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$path = trim( $uri, '/' );
		$base = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path . '/', $base . '/' ) ) {
			$path = (string) substr( $path, strlen( $base ) );
		}
		return trim( $path, '/' );
	}

	/**
	 * Answer an old link (template_redirect).
	 */
	public static function maybe_redirect() {
		if ( ! self::imported_sources() ) {
			return; // The common case: this site never imported anything.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only lookup of a public link; nothing is changed.
		$query  = array_map( 'sanitize_text_field', wp_unslash( array_filter( $_GET, 'is_scalar' ) ) );
		$target = self::resolve( self::request_path(), $query, is_404() );
		if ( null === $target ) {
			return;
		}
		// Every answer is decided per visitor, and for a restricted document
		// the target is a signed page link that vouches for THIS visitor. A
		// page cache that stored the redirect would hand it to the next one.
		nocache_headers();
		// A signed-out visitor's target can be the outside sign-in page.
		FileDeck_Access::sign_in_redirect( $target['url'], $target['status'], 'FileDeck' );
		exit;
	}

	/**
	 * Register each source's shortcodes that nothing else has claimed, for the
	 * sources this site imported from and no longer runs.
	 */
	public static function register_shortcodes() {
		foreach ( self::sources() as $key => $source ) {
			if ( ! in_array( $key, self::imported_sources(), true ) || self::source_active( $key ) ) {
				continue;
			}
			foreach ( array_keys( $source['shortcodes'] ) as $tag ) {
				if ( ! shortcode_exists( $tag ) ) {
					add_shortcode( $tag, array( __CLASS__, 'render_shortcode' ) );
				}
			}
		}
	}

	/**
	 * Whether a shortcode tag is currently answered by this module.
	 *
	 * @param string $tag Shortcode tag.
	 * @return bool
	 */
	public static function owns_shortcode( $tag ) {
		global $shortcode_tags;
		return isset( $shortcode_tags[ $tag ] ) && array( __CLASS__, 'render_shortcode' ) === $shortcode_tags[ $tag ];
	}

	/**
	 * Render an old shortcode with FileDeck's equivalent.
	 *
	 * @param array|string $atts    Shortcode attributes.
	 * @param string|null  $content Enclosed content (unused).
	 * @param string       $tag     The tag being rendered.
	 * @return string
	 */
	public static function render_shortcode( $atts, $content = null, $tag = '' ) {
		$atts = is_array( $atts ) ? $atts : array();
		foreach ( self::sources() as $key => $source ) {
			if ( ! isset( $source['shortcodes'][ $tag ] ) ) {
				continue;
			}
			$map = $source['shortcodes'][ $tag ];
			if ( 'embed' === $map['type'] ) {
				$doc = self::document_for( $key, isset( $atts['id'] ) ? (int) $atts['id'] : 0 );
				return $doc ? FileDeck_Embed::render( array( 'id' => $doc ) ) : '';
			}
			if ( 'bsk-pdfs' === $map['type'] || 'bsk-category' === $map['type'] ) {
				return self::render_bsk( $map, $atts );
			}
			if ( 'single' === $map['type'] ) {
				$doc = self::document_for( $key, isset( $atts['id'] ) ? (int) $atts['id'] : 0 );
				if ( ! $doc ) {
					return '';
				}
				$args = array();
				if ( isset( $map['style'] ) ) {
					$args['link_style'] = $map['style'];
				}
				if ( isset( $map['text'], $atts[ $map['text'] ] ) && '' !== trim( (string) $atts[ $map['text'] ] ) ) {
					$args['dl_text'] = sanitize_text_field( (string) $atts[ $map['text'] ] );
				}
				return FileDeck_Render::download_link( $doc, $args );
			}
			$lib = self::library_atts( $key, $map, $atts );
			return null === $lib ? '' : FileDeck_Shortcode::render( $lib );
		}
		return '';
	}

	/**
	 * Translate an old list shortcode's attributes into a FileDeck library's.
	 *
	 * @param string $key  Source key.
	 * @param array  $map  The tag's mapping from sources().
	 * @param array  $atts The old attributes.
	 * @return array|null Library attributes, or null when the shortcode named
	 *                    specific items and none of them was imported (an empty
	 *                    result, not the whole catalogue).
	 */
	protected static function library_atts( $key, $map, $atts ) {
		$out = array();
		foreach ( array( 'category', 'tag' ) as $field ) {
			if ( isset( $map[ $field ], $atts[ $map[ $field ] ] ) && '' !== trim( (string) $atts[ $map[ $field ] ] ) ) {
				$out[ $field ] = implode( ',', array_map( 'sanitize_title', explode( ',', (string) $atts[ $map[ $field ] ] ) ) );
			}
		}
		// A folder path names its innermost folder, which the importer filed
		// as a category under that folder's name.
		if ( isset( $map['folder'], $atts[ $map['folder'] ] ) && '' !== trim( (string) $atts[ $map['folder'] ] ) ) {
			$segments        = array_filter( explode( '/', str_replace( '\\', '/', (string) $atts[ $map['folder'] ] ) ), 'strlen' );
			$out['category'] = sanitize_title( (string) end( $segments ) );
		}
		foreach ( array( 'include', 'exclude' ) as $field ) {
			if ( isset( $map[ $field ], $atts[ $map[ $field ] ] ) ) {
				$ids = array();
				foreach ( explode( ',', (string) $atts[ $map[ $field ] ] ) as $src ) {
					$doc = self::document_for( $key, (int) $src );
					if ( $doc ) {
						$ids[] = $doc;
					}
				}
				if ( $ids ) {
					$out[ $field ] = implode( ',', $ids );
				} elseif ( 'include' === $field && '' !== trim( (string) $atts[ $map[ $field ] ] ) ) {
					return null;
				}
			}
		}
		return $out;
	}

	/**
	 * Render an old BSK PDF Manager shortcode.
	 *
	 * Its list shortcodes come in two families. `pdfs` names PDFs by id, or
	 * every PDF with "ALL"; `category` and `selector` name categories the same
	 * way. Each family's list and dropdown variants become a FileDeck library
	 * and its columns variant a grid, and `link_only` / `url_only` keep a link
	 * that was placed by hand working. What a library looks like (dates,
	 * images, filter bars) is left to the site's own library settings: those
	 * attributes are the old plugin's display, not which documents to show.
	 *
	 * @param array $map  The tag's mapping from sources().
	 * @param array $atts The old attributes.
	 * @return string
	 */
	protected static function render_bsk( $map, $atts ) {
		$id = isset( $atts['id'] ) ? trim( (string) $atts['id'] ) : '';
		if ( '' === $id ) {
			return '';
		}
		$all  = 0 === strcasecmp( $id, 'ALL' );
		$pdfs = 'bsk-pdfs' === $map['type'];
		$lib  = array();

		// In the pdfs family exclude_id names PDFs; in the category family it
		// names categories, and exclude_pdf_id names PDFs.
		$pdf_exclude = $pdfs ? 'exclude_id' : 'exclude_pdf_id';
		$exclude     = isset( $atts[ $pdf_exclude ] ) ? self::bsk_documents( (string) $atts[ $pdf_exclude ] ) : array();

		if ( $pdfs && ! $all ) {
			$docs = array_values( array_diff( self::bsk_documents( $id ), $exclude ) );
			if ( ! $docs ) {
				return '';
			}
			// A bare URL, typically written into a link's href by hand. It goes
			// where an old download link would: the file, or the page that asks
			// for whatever stands in the way.
			if ( self::bsk_yes( $atts, 'url_only' ) ) {
				$target = self::download_target( $docs[0] );
				return null === $target ? '' : esc_url( $target['url'] );
			}
			if ( self::bsk_yes( $atts, 'link_only' ) ) {
				$out = '';
				foreach ( $docs as $doc ) {
					$out .= FileDeck_Render::download_link(
						$doc,
						array(
							'link_style' => 'text',
							'dl_text'    => wp_strip_all_tags( get_the_title( $doc ) ),
							'new_tab'    => self::bsk_new_tab( $atts ),
						)
					);
				}
				return $out;
			}
			$lib['include'] = implode( ',', $docs );
		}

		if ( ! $pdfs ) {
			if ( ! $all ) {
				$slugs = array();
				foreach ( self::bsk_ids( $id ) as $cat_id ) {
					$term = get_term( self::bsk_category_term( $cat_id ), FileDeck_Post_Type::TAX_CAT );
					if ( $term instanceof WP_Term ) {
						$slugs[] = $term->slug;
					}
				}
				if ( ! $slugs ) {
					return '';
				}
				$lib['category'] = implode( ',', array_unique( $slugs ) );
			}
			if ( isset( $atts['exclude_id'] ) ) {
				$terms = array();
				foreach ( self::bsk_ids( (string) $atts['exclude_id'] ) as $cat_id ) {
					$terms[] = self::bsk_category_term( $cat_id );
				}
				foreach ( self::documents_in_categories( array_filter( $terms ) ) as $doc_id ) {
					// The list is printed into the page (a server-mode library's
					// context). A document this visitor may not know exists never
					// renders for them anyway, so naming it would only leak its ID.
					if ( ! FileDeck_Access::existence_is_secret( $doc_id ) || FileDeck_Access::can_view( $doc_id ) ) {
						$exclude[] = (int) $doc_id;
					}
				}
			}
		}

		if ( $exclude ) {
			$lib['exclude'] = implode( ',', array_unique( $exclude ) );
		}
		return FileDeck_Shortcode::render( array_merge( $lib, self::bsk_view_atts( $map, $atts ) ) );
	}

	/**
	 * The library attributes that carry over from an old BSK shortcode: its
	 * layout, order, how many and which year. "custom" order is the source's
	 * own hand-set order, which the import does not carry, so it falls back to
	 * the library's; so do "9999" (the latest year) and year ranges.
	 *
	 * @param array $map  The tag's mapping from sources().
	 * @param array $atts The old attributes.
	 * @return array
	 */
	protected static function bsk_view_atts( $map, $atts ) {
		$out = array();
		if ( isset( $map['layout'] ) ) {
			$out['layout'] = $map['layout'];
		}
		$by    = isset( $atts['order_by'] ) ? strtolower( trim( (string) $atts['order_by'] ) ) : '';
		$order = isset( $atts['order'] ) ? strtolower( trim( (string) $atts['order'] ) ) : '';
		if ( '' === $by && '' !== $order ) {
			$by = 'title'; // The source's default order.
		}
		$sorts = array(
			'title' => 'title',
			'date'  => 'date',
			'id'    => 'date',
		);
		if ( isset( $sorts[ $by ] ) ) {
			$out['sort_by']    = $sorts[ $by ];
			$out['sort_order'] = 'desc' === $order ? 'desc' : 'asc';
		}
		foreach ( array(
			'most_top'      => 'limit',
			'pdfs_per_page' => 'per_page',
		) as $from => $to ) {
			if ( isset( $atts[ $from ] ) && absint( $atts[ $from ] ) > 0 ) {
				$out[ $to ] = (string) absint( $atts[ $from ] );
			}
		}
		$year = isset( $atts['year_of'] ) ? trim( (string) $atts['year_of'] ) : '';
		if ( preg_match( '/^\d{4}$/', $year ) && '9999' !== $year ) {
			$out['year'] = $year;
		}
		if ( self::bsk_new_tab( $atts ) ) {
			$out['new_tab'] = '1';
		}
		return $out;
	}

	/**
	 * Whether a yes/no attribute of an old BSK shortcode says yes.
	 *
	 * @param array  $atts The old attributes.
	 * @param string $name Attribute name.
	 * @return bool
	 */
	protected static function bsk_yes( $atts, $name ) {
		return isset( $atts[ $name ] ) && 'yes' === strtolower( trim( (string) $atts[ $name ] ) );
	}

	/**
	 * Whether an old BSK shortcode opened its links in a new tab.
	 *
	 * @param array $atts The old attributes.
	 * @return bool
	 */
	protected static function bsk_new_tab( $atts ) {
		return isset( $atts['target'] ) && '_blank' === strtolower( trim( (string) $atts['target'] ) );
	}

	/**
	 * A comma-separated list of source ids, as positive integers.
	 *
	 * @param string $list Attribute value.
	 * @return int[]
	 */
	protected static function bsk_ids( $list ) {
		return array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $list ) ) ) ) );
	}

	/**
	 * The documents imported from a list of BSK PDF ids, in the list's order.
	 *
	 * @param string $list Attribute value.
	 * @return int[]
	 */
	protected static function bsk_documents( $list ) {
		$docs = array();
		foreach ( self::bsk_ids( $list ) as $src ) {
			$doc = self::document_for( 'bsk-pdf-manager', $src );
			if ( $doc ) {
				$docs[] = $doc;
			}
		}
		return array_values( array_unique( $docs ) );
	}

	/**
	 * The FileDeck category a BSK PDF Manager category was imported into.
	 *
	 * The importer records the source category's id on the term. A library
	 * imported before it did is matched the way the importer chose the term:
	 * the source category's title under its parent's FileDeck category, read
	 * from the source's own table while that is still in the database (deleting
	 * the plugin may drop it).
	 *
	 * @param int   $cat_id Source category id.
	 * @param int[] $seen   Ids already visited on this walk (cycle guard).
	 * @return int Term ID, or 0.
	 */
	public static function bsk_category_term( $cat_id, $seen = array() ) {
		$cat_id = absint( $cat_id );
		if ( ! $cat_id || in_array( $cat_id, $seen, true ) ) {
			return 0;
		}
		global $wpdb;
		$hit = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup per category an old shortcode names.
			$wpdb->prepare(
				"SELECT tm.term_id FROM {$wpdb->termmeta} tm
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
				 WHERE tt.taxonomy = %s AND tm.meta_key = %s AND tm.meta_value = %s
				 ORDER BY tm.term_id ASC LIMIT 1",
				FileDeck_Post_Type::TAX_CAT,
				self::SRC_META,
				'bsk-pdf-manager:' . $cat_id
			)
		);
		if ( $hit ) {
			return $hit;
		}

		$row = self::bsk_category_row( $cat_id );
		if ( ! $row ) {
			return 0;
		}
		$seen[] = $cat_id;
		$parent = 0;
		if ( (int) $row->parent > 0 ) {
			$parent = self::bsk_category_term( (int) $row->parent, $seen );
			if ( ! $parent ) {
				return 0; // Its place in the tree is unknown, so it cannot be told apart.
			}
		}
		$name = trim( (string) $row->title );
		if ( '' === $name ) {
			return 0;
		}
		// The importer's own order: the slug under the parent, then the term it
		// created there (whose slug WordPress may have made unique), then the
		// slug anywhere, which is where it filed a document on a slug clash.
		foreach ( array(
			array( 'slug' => sanitize_title( $name ) ),
			array( 'name' => $name ),
		) as $by ) {
			$terms = get_terms(
				array_merge(
					$by,
					array(
						'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
						'parent'     => $parent,
						'hide_empty' => false,
						'number'     => 1,
						'fields'     => 'ids',
					)
				)
			);
			if ( ! is_wp_error( $terms ) && $terms ) {
				return (int) $terms[0];
			}
		}
		$term = get_term_by( 'slug', sanitize_title( $name ), FileDeck_Post_Type::TAX_CAT );
		return $term ? (int) $term->term_id : 0;
	}

	/**
	 * Record, on each FileDeck category, the BSK PDF Manager category it was
	 * imported from, for a library imported before the importer recorded it
	 * itself (filedeck_upgraded). Until then the old category shortcodes are
	 * matched against the source's own table, which deleting the plugin may
	 * drop; once recorded, they no longer need it. Idempotent, and a no-op on
	 * a site that never imported from it or no longer has the table.
	 */
	public static function record_bsk_categories() {
		$table = self::bsk_table();
		if ( '' === $table || ! in_array( 'bsk-pdf-manager', self::imported_sources(), true ) ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is $wpdb->prefix plus a literal; once per version change.
		$ids = $wpdb->get_col( "SELECT `id` FROM `{$table}`" );
		foreach ( array_map( 'intval', (array) $ids ) as $cat_id ) {
			$term  = self::bsk_category_term( $cat_id );
			$value = 'bsk-pdf-manager:' . $cat_id;
			if ( $term && ! in_array( $value, (array) get_term_meta( $term, self::SRC_META, false ), true ) ) {
				add_term_meta( $term, self::SRC_META, $value );
			}
		}
	}

	/**
	 * BSK PDF Manager's category table, if it is still in the database ('' if
	 * not). Only a positive answer is remembered, as the importer does.
	 *
	 * @return string
	 */
	protected static function bsk_table() {
		static $found = '';
		if ( '' === $found ) {
			global $wpdb;
			$table = $wpdb->prefix . 'bsk_pdf_manager_cats';
			if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe for the source's own table.
				$found = $table;
			}
		}
		return $found;
	}

	/**
	 * One row of BSK PDF Manager's category table, if the table is still there.
	 *
	 * @param int $cat_id Source category id.
	 * @return object|null
	 */
	protected static function bsk_category_row( $cat_id ) {
		$table = self::bsk_table();
		if ( '' === $table ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table name is $wpdb->prefix plus a literal; it cannot be a placeholder.
		return $wpdb->get_row( $wpdb->prepare( "SELECT `parent`, `title` FROM `{$table}` WHERE `id` = %d", (int) $cat_id ) );
	}

	/**
	 * Every document filed in the given categories or below them.
	 *
	 * Read straight from the term relationships, not through a document query:
	 * this is a list to EXCLUDE, and a query narrowed to what the visitor may
	 * open would leave out the restricted documents, which the library would
	 * then still show as locked rows.
	 *
	 * @param int[] $term_ids FileDeck category IDs.
	 * @return int[]
	 */
	protected static function documents_in_categories( array $term_ids ) {
		$all = array();
		foreach ( $term_ids as $term_id ) {
			$all[]    = (int) $term_id;
			$children = get_term_children( (int) $term_id, FileDeck_Post_Type::TAX_CAT );
			if ( is_array( $children ) ) {
				$all = array_merge( $all, array_map( 'intval', $children ) );
			}
		}
		$all = array_values( array_unique( array_filter( $all ) ) );
		if ( ! $all ) {
			return array();
		}
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see the docblock; one query per old shortcode that excludes categories.
			$wpdb->prepare(
				"SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tt.term_id IN ( " . implode( ', ', array_fill( 0, count( $all ), '%d' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table names from $wpdb and a placeholder list built from $all itself; every value is a placeholder.
				array_merge( array( FileDeck_Post_Type::TAX_CAT ), $all )
			)
		);
		return array_map( 'intval', (array) $ids );
	}
}
