<?php
/**
 * Single document page: appends file meta and a download button
 * to the document content.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Single document display.
 */
class FileDeck_Single {

	/**
	 * True while preview_html() draws the embed.
	 *
	 * render_embed() builds the document's row, and the row reads the
	 * document's excerpt — which, for a document with no excerpt of its own,
	 * WordPress makes by running the content through the_content: this very
	 * filter, still inside the loop on the document's own page. Unguarded,
	 * that nested pass drew the page again, preview and all, and recursed
	 * until PHP ran out of memory. While this is set the nested pass adds
	 * nothing, so the excerpt is the document's own words.
	 *
	 * @var bool
	 */
	protected static $previewing = false;

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'append_download' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'schema' ) );
		add_action( 'init', array( __CLASS__, 'register_template' ) );

		// Hidden document pages (Settings → Display → Document pages).
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), PHP_INT_MAX );
		add_action( 'template_redirect', array( __CLASS__, 'robots_header' ) );
		add_filter( 'wp_sitemaps_post_types', array( __CLASS__, 'sitemap_post_types' ) );
		add_filter( 'wpseo_sitemap_exclude_post_type', array( __CLASS__, 'seo_sitemap_exclude' ), 10, 2 );
		add_filter( 'rank_math/sitemap/exclude_post_type', array( __CLASS__, 'seo_sitemap_exclude' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'keep_out_of_site_search' ), 99 );

		// A signed-out visitor holding one of FileDeck's cookies sees pages
		// that differ from everyone else's: see keep_cookie_pages_private().
		add_action( 'template_redirect', array( __CLASS__, 'keep_cookie_pages_private' ), 0 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_private_for_cookie_holders' ), 99 );
	}

	/**
	 * Keep a signed-out cookie holder's page out of shared caches.
	 *
	 * A category password unlock, an accepted terms gate, a passed form or bot
	 * check and a portal link each leave a filedeck_ cookie, and with it the
	 * visitor sees what other signed-out visitors do not: related lists,
	 * sidebar widgets, the Related block and a document page naming locked
	 * documents. WordPress sends a page cache no signal for a signed-out
	 * request, so a cache keyed on the URL stored that copy and served it to
	 * everyone after them. Only the paths that hand out a per-visitor link
	 * opted out, and only in Pro; the free build never did.
	 *
	 * Front-end requests only, and only for someone holding such a cookie: no
	 * FileDeck cookie is set for a visitor who has not done one of those
	 * things, so every other signed-out page stays cacheable.
	 *
	 * @return bool Whether this request was marked.
	 */
	public static function keep_cookie_pages_private() {
		if ( is_user_logged_in() || ! self::holds_filedeck_cookie() ) {
			return false;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			add_filter( 'nocache_headers', array( __CLASS__, 'private_nocache_headers' ) );
			nocache_headers();
		}
		return true;
	}

	/**
	 * Cache-Control with `no-store` and `private` in it, whatever the
	 * WordPress version. Core's no-cache headers gained both only in recent
	 * releases; before that they were "no-cache, must-revalidate, max-age=0",
	 * which a shared cache may still store. A cookie holder's copy must never
	 * be stored by one, on any supported WordPress.
	 *
	 * @param string $value Cache-Control as WordPress built it.
	 * @return string
	 */
	public static function private_cache_control( $value ) {
		$tokens = array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
		$lower  = array_map( 'strtolower', $tokens );
		foreach ( array( 'no-store', 'private' ) as $want ) {
			if ( ! in_array( $want, $lower, true ) ) {
				$tokens[] = $want;
			}
		}
		return implode( ', ', $tokens );
	}

	/**
	 * The nocache_headers filter for a cookie holder's page: see
	 * private_cache_control().
	 *
	 * @param array $headers Headers WordPress is about to send.
	 * @return array
	 */
	public static function private_nocache_headers( $headers ) {
		$headers                  = (array) $headers;
		$headers['Cache-Control'] = self::private_cache_control( $headers['Cache-Control'] ?? '' );
		return $headers;
	}

	/**
	 * The REST side of keep_cookie_pages_private(): a library page, palette
	 * or widget answer built for a cookie holder carries no-cache headers, as
	 * core already sends for one built for a signed-in user.
	 *
	 * On the response rather than through rest_send_nocache_headers, so a
	 * route that chose its own Cache-Control (a static file relayed through
	 * REST) keeps it: the core filter sends its headers before the route
	 * runs, and a second Cache-Control beside the route's own is left to
	 * whichever one a cache reads first.
	 *
	 * @param WP_HTTP_Response|mixed $result The response about to be served.
	 * @return WP_HTTP_Response|mixed
	 */
	public static function rest_private_for_cookie_holders( $result ) {
		if ( ! ( $result instanceof WP_HTTP_Response ) || is_user_logged_in() || ! self::holds_filedeck_cookie() ) {
			return $result;
		}
		foreach ( array_keys( (array) $result->get_headers() ) as $name ) {
			if ( 'cache-control' === strtolower( (string) $name ) ) {
				return $result;
			}
		}
		foreach ( wp_get_nocache_headers() as $name => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				if ( 'cache-control' === strtolower( (string) $name ) ) {
					$value = self::private_cache_control( $value );
				}
				$result->header( $name, $value );
			}
		}
		return $result;
	}

	/**
	 * Whether the site keeps document pages out of sight.
	 *
	 * Asked for by a site that wanted a library and nothing else: every
	 * uploaded file became a page of its own, listed by search engines, in the
	 * sitemap and in the site's own search results. Hiding them changes where
	 * people are SENT, not whether a page answers: share links, notification
	 * emails, QR codes, AI citations, acknowledgments and feedback all point at
	 * a document's page, and every one of them keeps working. Search engines are
	 * told not to list the pages, the sitemaps leave them out, the site's search
	 * stops offering them, and FileDeck's own lists link to the file instead.
	 *
	 * Read from the stored option rather than FileDeck_Settings::get(): it is
	 * asked once per library row, and get() overlays the secrets store on every
	 * call. Off unless saved on.
	 *
	 * @return bool
	 */
	public static function pages_hidden() {
		$saved = get_option( FileDeck_Settings::OPTION, array() );
		return is_array( $saved ) && ! empty( $saved['hide_document_pages'] );
	}

	/**
	 * Where a visitor should be sent for a document: its page, or, while
	 * document pages are hidden, its file.
	 *
	 * For lists that only ever link a document's title, outside any library:
	 * the documents widgets and the Popular Documents block, the related list,
	 * the quick-search palette. A library row decides for itself (it has a
	 * plain-text option, and its script puts a title click through the
	 * download gates as it does the Download button's: FileDeck_Render).
	 *
	 * These lists have no such script, so the file only when nothing stands
	 * between this visitor and it (FileDeck_REST::plain_file_allowed(): lead
	 * capture, the terms, the form or bot check, a quota, view-only, a
	 * watermark). Otherwise the page, which still answers and carries the gate's
	 * form; a bare link to the file would end at the route's refusal. Also the
	 * page when there is no file for them.
	 *
	 * @param int|WP_Post $post Document.
	 * @return string
	 */
	public static function visitor_url( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		// Never past a post password: the file link would be a page link, which
		// vouches for who the visitor is and not for the password, so a visitor
		// who hasn't entered it gets the page (it carries the password form).
		if ( self::pages_hidden() && ! post_password_required( $post ) && FileDeck_REST::plain_file_allowed( $post->ID ) ) {
			$file = FileDeck_Render::visitor_download_url( $post->ID );
			if ( '' !== $file ) {
				// Per visitor once a gate has been passed (its cookie), so a
				// shared cache must not hand this link to someone who hasn't.
				if ( ! is_user_logged_in() && self::holds_filedeck_cookie() && class_exists( 'FileDeck_Files' ) ) {
					FileDeck_Files::keep_out_of_shared_caches();
				}
				return $file;
			}
		}
		return (string) get_permalink( $post );
	}

	/**
	 * A hidden document page asks search engines not to list it (wp_robots).
	 *
	 * Last in line, and 'index' dropped, so an SEO plugin that writes its own
	 * robots values into this filter cannot leave "index" beside it.
	 *
	 * @param array $robots Robots directives.
	 * @return array
	 */
	public static function robots( $robots ) {
		if ( is_singular( FileDeck_Post_Type::POST_TYPE ) && self::pages_hidden() ) {
			unset( $robots['index'] );
			$robots['noindex'] = true;
		}
		return $robots;
	}

	/**
	 * The same request as a header, which search engines obey whatever a
	 * theme or SEO plugin does to the robots meta tag (template_redirect).
	 */
	public static function robots_header() {
		if ( is_singular( FileDeck_Post_Type::POST_TYPE ) && self::pages_hidden() && ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex', false );
		}
	}

	/**
	 * Leave hidden document pages out of WordPress's own sitemap
	 * (wp_sitemaps_post_types).
	 *
	 * @param array $post_types Post type objects, keyed by name.
	 * @return array
	 */
	public static function sitemap_post_types( $post_types ) {
		if ( self::pages_hidden() ) {
			unset( $post_types[ FileDeck_Post_Type::POST_TYPE ] );
		}
		return $post_types;
	}

	/**
	 * And out of Yoast SEO's and Rank Math's sitemaps, which build their own
	 * (wpseo_sitemap_exclude_post_type, rank_math/sitemap/exclude_post_type).
	 *
	 * @param bool   $excluded  Whether the post type is already excluded.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	public static function seo_sitemap_exclude( $excluded, $post_type ) {
		if ( FileDeck_Post_Type::POST_TYPE === $post_type && self::pages_hidden() ) {
			return true;
		}
		return $excluded;
	}

	/**
	 * Keep hidden document pages out of the site's own search results
	 * (pre_get_posts, late, so it trims the post types the search finally
	 * asks for).
	 *
	 * Not 'exclude_from_search' on the post type: WordPress also uses that to
	 * decide what a taxonomy archive lists, so it would empty every document
	 * category and tag page.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function keep_out_of_site_search( $query ) {
		if ( is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() || ! $query->is_search() || ! self::pages_hidden() ) {
			return;
		}
		$doc = FileDeck_Post_Type::POST_TYPE;
		$pt  = $query->get( 'post_type' );
		if ( empty( $pt ) || 'any' === $pt ) {
			// What 'any' means to a search, less documents.
			$pt = array_keys( get_post_types( array( 'exclude_from_search' => false ) ) );
		}
		$pt = (array) $pt;
		if ( ! in_array( $doc, $pt, true ) ) {
			return;
		}
		$pt = array_values( array_diff( $pt, array( $doc ) ) );
		if ( $pt ) {
			$query->set( 'post_type', $pt );
		} else {
			// A search for documents alone (?post_type=filedeck_document):
			// an empty list would read as 'any' and bring them back.
			$query->set( 'post__in', array( 0 ) );
		}
	}

	/**
	 * The plugin template's id: plugin namespace, then the template-hierarchy
	 * slug a document page resolves through (single-{post_type}).
	 */
	const TEMPLATE = 'filedeck//single-' . FileDeck_Post_Type::POST_TYPE;

	/**
	 * Give block themes a template for a document's own page.
	 *
	 * Without one, a block theme lays a document out with its blog-post
	 * template: Twenty Twenty-Five prints "Written by <author> in" with
	 * nothing after the "in" (its byline names the post's core categories,
	 * which a document has none of), then post tags, previous/next post links,
	 * a comment form and a "More posts" list of blog posts. This template is
	 * the title and the content — which is where FileDeck draws the details,
	 * the preview and the download (append_download()).
	 *
	 * Precedence stays with the site: a theme's own single-filedeck_document
	 * template is listed before a plugin's and wins, and the Site Editor can
	 * edit this one like any other. Block themes only — a classic theme that
	 * opted into block templates has no header/footer parts for it to use.
	 * WordPress 6.7+ (register_block_template()); on older versions the theme's
	 * single template carries on as before.
	 */
	public static function register_template() {
		if ( ! function_exists( 'register_block_template' ) || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return;
		}
		/**
		 * Filter whether FileDeck registers its document-page template for
		 * block themes.
		 *
		 * @param bool $register Default true.
		 */
		if ( ! apply_filters( 'filedeck_document_template', true ) ) {
			return;
		}
		register_block_template(
			self::TEMPLATE,
			array(
				'title'       => __( 'Single Document', 'filedeck' ),
				'description' => __( 'A document’s own page: its title, details, preview and download, without a blog post’s byline, tags, comments or “more posts”.', 'filedeck' ),
				'post_types'  => array( FileDeck_Post_Type::POST_TYPE ),
				'content'     => self::template_content(),
			)
		);
	}

	/**
	 * The template's blocks. The header and footer parts are the theme's own
	 * (the slugs every bundled block theme uses); the spacing presets are
	 * WordPress's default scale, so a theme without them just gets its own
	 * block gap.
	 *
	 * @return string
	 */
	public static function template_content() {
		return '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"margin":{"top":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group" style="margin-top:var(--wp--preset--spacing--60)">
	<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->
	<div class="wp-block-group alignfull" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60)">
		<!-- wp:post-title {"level":1} /-->
		<!-- wp:post-content {"align":"full","layout":{"type":"constrained"}} /-->
	</div>
	<!-- /wp:group -->
</main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
	}

	/**
	 * Emit DigitalDocument JSON-LD on a single document page (Pro).
	 *
	 * Productizes the GEO/SEO pitch: search engines and AI answer engines get a
	 * structured description of the document. Restricted documents are skipped
	 * entirely so a private title or excerpt never leaks into page markup.
	 */
	public static function schema() {
		if ( ! is_singular( FileDeck_Post_Type::POST_TYPE ) || ! is_main_query() ) {
			return;
		}
		$data = self::schema_data( get_queried_object_id() );
		if ( null === $data ) {
			return;
		}
		wp_print_inline_script_tag( (string) wp_json_encode( $data ), array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Build the DigitalDocument JSON-LD for a document, or null when it must not
	 * be emitted (free tier, missing doc, or restricted).
	 *
	 * @param int $post_id Document ID.
	 * @return array|null
	 */
	public static function schema_data( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! apply_filters( 'filedeck_supports_schema', false ) ) {
			return null; // Structured-data output ships with the premium build.
		}
		if ( ! $post_id || ! FileDeck_Access::can_view( $post_id ) ) {
			return null; // Never expose restricted documents in structured data.
		}
		if ( post_password_required( $post_id ) ) {
			return null; // A password-protected document's title/excerpt is not public.
		}

		$type = (string) get_post_meta( $post_id, '_filedeck_file_type', true );
		$size = (int) get_post_meta( $post_id, '_filedeck_file_size', true );

		// Evergreen /d/{slug} URL is the stable canonical target when available.
		$url = class_exists( 'FileDeck_Supersede' )
			? FileDeck_Supersede::evergreen_url( $post_id )
			: get_permalink( $post_id );
		if ( ! $url ) {
			$url = get_permalink( $post_id );
		}

		$desc = has_excerpt( $post_id )
			? get_the_excerpt( $post_id )
			: wp_trim_words( wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) ), 40 );

		$data = array(
			'@context'      => 'https://schema.org',
			'@type'         => 'DigitalDocument',
			'name'          => wp_strip_all_tags( get_the_title( $post_id ) ),
			'url'           => $url,
			'datePublished' => FileDeck_Post_Type::date( $post_id, 'c' ),
			'dateModified'  => FileDeck_Post_Type::date( $post_id, 'c', 'modified' ),
		);
		if ( $desc ) {
			$data['description'] = wp_strip_all_tags( $desc );
		}
		if ( $type ) {
			$data['encodingFormat'] = self::mime_for_ext( $type );
		}
		if ( $size > 0 ) {
			$data['contentSize'] = size_format( (float) $size, $size < MB_IN_BYTES ? 0 : 1 );
		}

		return $data;
	}

	/**
	 * Best-effort MIME type for a file extension (for encodingFormat).
	 *
	 * @param string $ext Lowercase extension.
	 * @return string
	 */
	protected static function mime_for_ext( $ext ) {
		$t = wp_check_filetype( 'x.' . $ext );
		return $t['type'] ? $t['type'] : $ext;
	}

	/**
	 * Details a document page can list, in the order they render.
	 *
	 * The file's type and size are not among them: they caption the Download
	 * button (.fdk-single-meta) and always show.
	 *
	 * @return array<string,string> Detail key => setting label.
	 */
	public static function detail_options() {
		return array(
			'reference'  => __( 'Reference', 'filedeck' ),
			'date'       => __( 'Published date', 'filedeck' ),
			'modified'   => __( 'Updated date', 'filedeck' ),
			'categories' => __( 'Categories', 'filedeck' ),
			'tags'       => __( 'Tags', 'filedeck' ),
			'author'     => __( 'Author', 'filedeck' ),
			'downloads'  => __( 'Download count', 'filedeck' ),
		);
	}

	/**
	 * The details list for a document, as rows ready for the template.
	 *
	 * The caller decides who may see it — append_download() only gets here for
	 * a viewer who can open the document — so nothing in this method is an
	 * access decision.
	 *
	 * @param int $post_id Document ID.
	 * @return array<int,array{key:string,label:string,html:string}> Rows; 'html' is escaped markup.
	 */
	public static function detail_rows( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || FileDeck_Post_Type::POST_TYPE !== $post->post_type ) {
			return array();
		}

		$settings = FileDeck_Settings::get();
		$show     = is_array( $settings['single_details'] ) ? $settings['single_details'] : array();

		$rows = array();
		foreach ( array_keys( self::detail_options() ) as $key ) {
			if ( ! in_array( $key, $show, true ) ) {
				continue;
			}
			$label = '';
			$html  = '';
			switch ( $key ) {
				case 'reference':
					$ref = (string) get_post_meta( $post->ID, FileDeck_Post_Type::REFERENCE_META, true );
					if ( '' !== $ref ) {
						$label = __( 'Reference', 'filedeck' );
						$html  = '<span class="fdk-ref">' . esc_html( $ref ) . '</span>';
					}
					break;
				case 'date':
					$label = __( 'Published', 'filedeck' );
					$html  = self::time_html( FileDeck_Post_Type::date( $post, 'c' ), FileDeck_Post_Type::date( $post, '' ) );
					break;
				case 'modified':
					// Only when it says something the published date doesn't: an
					// "Updated" identical to "Published" is noise.
					if ( FileDeck_Post_Type::date( $post, 'Y-m-d', 'modified' ) > FileDeck_Post_Type::date( $post, 'Y-m-d' ) ) {
						$label = __( 'Updated', 'filedeck' );
						$html  = self::time_html( FileDeck_Post_Type::date( $post, 'c', 'modified' ), FileDeck_Post_Type::date( $post, '', 'modified' ) );
					}
					break;
				case 'categories':
					$terms = get_the_terms( $post, FileDeck_Post_Type::TAX_CAT );
					if ( $terms && ! is_wp_error( $terms ) ) {
						$links = array();
						foreach ( $terms as $term ) {
							// The same archive URL the library's category links use.
							$href    = get_term_link( $term );
							$links[] = is_wp_error( $href )
								? esc_html( $term->name )
								: '<a href="' . esc_url( $href ) . '">' . esc_html( $term->name ) . '</a>';
						}
						$label = 1 === count( $terms ) ? __( 'Category', 'filedeck' ) : __( 'Categories', 'filedeck' );
						$html  = implode( ', ', $links );
					}
					break;
				case 'tags':
					$terms = get_the_terms( $post, FileDeck_Post_Type::TAX_TAG );
					if ( $terms && ! is_wp_error( $terms ) ) {
						$label = 1 === count( $terms ) ? __( 'Tag', 'filedeck' ) : __( 'Tags', 'filedeck' );
						$html  = esc_html( implode( ', ', wp_list_pluck( $terms, 'name' ) ) );
					}
					break;
				case 'author':
					$name = (string) get_the_author_meta( 'display_name', (int) $post->post_author );
					if ( '' !== $name ) {
						$label = __( 'Author', 'filedeck' );
						$html  = esc_html( $name );
					}
					break;
				case 'downloads':
					$label = __( 'Downloads', 'filedeck' );
					$html  = esc_html( number_format_i18n( (int) get_post_meta( $post->ID, '_filedeck_downloads', true ) ) );
					break;
			}
			if ( '' !== $html ) {
				$rows[] = array(
					'key'   => $key,
					'label' => $label,
					'html'  => $html,
				);
			}
		}

		/**
		 * Filter the details listed on a single document page.
		 *
		 * Each row is [ 'key' => string, 'label' => plain text, 'html' => escaped
		 * markup ]. Runs only for a viewer who can open the document.
		 *
		 * @param array $rows    Detail rows, in display order.
		 * @param int   $post_id Document ID.
		 */
		return (array) apply_filters( 'filedeck_single_details', $rows, $post->ID );
	}

	/**
	 * Markup a details row may carry: the post allow-list plus <time datetime>,
	 * which WordPress only added to that list in recent versions. On an older
	 * one the machine-readable date was stripped and only its text survived.
	 *
	 * @return array
	 */
	public static function details_allowed_html() {
		$allowed         = wp_kses_allowed_html( 'post' );
		$allowed['time'] = array( 'datetime' => true );
		return $allowed;
	}

	/**
	 * The details list markup for a document ('' when there is nothing to list).
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function details_html( $post_id ) {
		$rows = self::detail_rows( $post_id );
		if ( ! $rows ) {
			return '';
		}
		ob_start();
		FileDeck_Templates::render(
			'document-details',
			array(
				'rows'    => $rows,
				'post_id' => (int) $post_id,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * A <time> element: machine-readable datetime, site-formatted text.
	 *
	 * @param string $iso  ISO 8601 date.
	 * @param string $text Formatted date.
	 * @return string
	 */
	protected static function time_html( $iso, $text ) {
		return '<time datetime="' . esc_attr( (string) $iso ) . '">' . esc_html( (string) $text ) . '</time>';
	}

	/**
	 * The document itself, shown in its own page under the details list
	 * (Settings → Display → Document preview). '' when the setting is off or
	 * there is nothing this visitor can be shown.
	 *
	 * Drawn by FileDeck_Render::render_embed(), the code behind
	 * [filedeck_embed] and the Document Embed block, so a document page
	 * previews exactly what an embed of the same document shows: the same
	 * access check, a signed link for a file in the vault, the site's
	 * Document viewer setting (Pro's PDF.js viewer included) and the same
	 * file types in each tier. Writing a second viewer here is how the two
	 * would drift apart. Unlike an embed, it stays away from any document
	 * the download gates hold back (see the check below).
	 *
	 * With fallback off the embed draws nothing at all where it would
	 * otherwise draw a padlock or a download link — this page has its own
	 * of both — so a ZIP, a spreadsheet the free build cannot preview, or a
	 * document this visitor may not open adds nothing to the page.
	 *
	 * @param int $post_id Document ID.
	 * @return string Markup, escaped by render_embed().
	 */
	public static function preview_html( $post_id ) {
		$post_id  = (int) $post_id;
		$settings = FileDeck_Settings::get();

		/**
		 * Whether a document's page shows its preview. Defaults to the site
		 * setting; return false to keep one document (a very large file, say)
		 * to its Download button.
		 *
		 * @param bool $show    Site setting.
		 * @param int  $post_id Document ID.
		 */
		if ( ! apply_filters( 'filedeck_single_preview', ! empty( $settings['single_preview'] ), $post_id ) ) {
			return '';
		}

		// No preview where a download gate would stop this visitor (lead
		// capture, the terms, the form gate, the bot check, the quota), nor for
		// a file the download route changes on the way out (view-only, a
		// per-reader watermark): the rule every route-less surface shares,
		// FileDeck_REST::plain_file_allowed(). The Embed block and the
		// lightbox keep their own behaviour for a public file (an owner places
		// those knowingly, and its address is public anyway) and ask the same
		// rule before handing out a signed link to a vaulted one
		// (FileDeck_Render::preview_source()); this preview appears by itself,
		// on new installs by default, right above the gate's own form, where
		// showing the file would make the gate pointless.
		if ( ! FileDeck_REST::plain_file_allowed( $post_id ) ) {
			return '';
		}

		self::$previewing = true;
		try {
			$embed = FileDeck_Render::render_embed(
				$post_id,
				array(
					'height'   => (int) $settings['single_preview_height'],
					'fallback' => false,
				)
			);
		} finally {
			self::$previewing = false;
		}
		if ( '' === $embed ) {
			return '';
		}

		// The gates answer per visitor: one who accepted the terms or passed
		// the form or bot check carries a FileDeck cookie that lets them
		// through. A page cache that stored THEIR page would serve the preview
		// to visitors who have passed nothing — past the gate, since a public
		// file loads from its own address. So such a visitor's page stays out
		// of shared caches (the helper signed links use; the gates are Pro, so
		// it is too). Without a FileDeck cookie the page is the one every
		// signed-out visitor gets.
		if ( ! is_user_logged_in() && self::holds_filedeck_cookie() && class_exists( 'FileDeck_Files' ) ) {
			FileDeck_Files::keep_out_of_shared_caches();
		}

		return '<div class="fdk-single-preview">' . $embed . '</div>';
	}

	/**
	 * Whether the request carries any of FileDeck's own cookies (a gate
	 * passed, a category unlocked): the visitor-specific state a page may
	 * depend on. Names only; no value is read.
	 *
	 * @return bool
	 */
	public static function holds_filedeck_cookie() {
		foreach ( array_keys( (array) $_COOKIE ) as $name ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- cookie NAMES compared to a prefix; no value is read.
			if ( 0 === strpos( (string) $name, 'filedeck_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Append the document meta bar + download button on single document pages.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function append_download( $content ) {
		if ( ! is_singular( FileDeck_Post_Type::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		// The preview's own excerpt read, re-entering this filter: see $previewing.
		if ( self::$previewing ) {
			return $content;
		}

		$post_id = get_the_ID();

		if ( ! FileDeck_Access::can_view( $post_id ) ) {
			return $content . '<p class="fdk-single-restricted"><span class="fdk-lock">&#128274;</span> ' . esc_html__( 'This document is restricted.', 'filedeck' ) . '</p>';
		}

		// Native WordPress post password. When it hasn't been entered the theme
		// renders the password form as $content — do NOT append a download link
		// below it: a protected doc's link is a SIGNED url, and FileDeck_REST::
		// validate() skips the password check for signed links, so appending it
		// here would hand out the file without the password ever being entered.
		if ( post_password_required( $post_id ) ) {
			return $content;
		}

		// Document lifecycle. Every library surface hides an expired document
		// and the download route answers 410 for both of these — but the single
		// page went on drawing a Download button, so the one surface a visitor
		// could still reach the document through offered a button that could
		// only ever fail.
		//
		// lifecycle_state(), not validate(): validate() fires the refusal
		// action, FileDeck_Log writes an audit row for it (throttled to one per
		// document per day), and a page view is not a refusal — it would log
		// one that never happened and use up the slot the real one needs.
		$fdk_state = FileDeck_REST::lifecycle_state( $post_id );
		if ( 'expired' === $fdk_state ) {
			return $content . '<p class="fdk-single-unavailable">' . esc_html__( 'This document has expired and is no longer available for download.', 'filedeck' ) . '</p>';
		}
		if ( 'limit' === $fdk_state ) {
			return $content . '<p class="fdk-single-unavailable">' . esc_html__( 'This document has reached its download limit and is no longer available.', 'filedeck' ) . '</p>';
		}

		// The details list sits between the description and the download block.
		// Every branch from here on has a viewer who may open the document, so
		// its tags and counts are theirs to see.
		$content .= self::details_html( $post_id );

		$file_id      = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
		$external_url = (string) get_post_meta( $post_id, '_filedeck_external_url', true );

		if ( ! $file_id && ! $external_url ) {
			return $content;
		}

		// The document itself, under its details and above its Download
		// button (Settings → Display → Document preview; see preview_html()).
		$content .= self::preview_html( $post_id );

		$type = (string) get_post_meta( $post_id, '_filedeck_file_type', true );
		$size = (int) get_post_meta( $post_id, '_filedeck_file_size', true );

		$meta = array();
		if ( $type ) {
			$meta[] = '<span class="fdk-badge">' . esc_html( strtoupper( $type ) ) . '</span>';
		}
		if ( $size ) {
			$meta[] = '<span>' . esc_html( FileDeck_Post_Type::format_size( $size ) ) . '</span>';
		}

		// Restricted documents get a signed, expiring page link; everything else
		// uses the plain endpoint. Restricted, not just vaulted: a click on the
		// plain endpoint reaches it as an anonymous visitor, so an external or
		// unvaulted restricted file refused the member it was shared with (see
		// FileDeck_Files::needs_signed_link()). can_view() above has already
		// admitted this viewer. The page link vouches for who they are and
		// nothing more, so the gates below apply to it like any other link.
		$protected = ( class_exists( 'FileDeck_Files' ) && FileDeck_Files::needs_signed_link( $post_id ) );
		$dl_url    = $protected ? FileDeck_Files::page_url( $post_id ) : rest_url( 'filedeck/v1/download/' . $post_id );

		// With a download gate on, the button must go through the gate's dialog
		// first, or it is a dead end: FileDeck_Render::gate_root() wraps it in
		// what the library itself renders for that. A restricted document
		// included — its page link meets the gates like a plain one.
		// Supporting files (Pro) go inside the same gate root, so the gate's
		// dialog stands in front of them exactly as it does the main button.
		$html = FileDeck_Render::gate_root(
			'<p class="fdk-single-meta">' . implode( ' ', $meta ) . '</p>'
			. sprintf(
				'<a class="fdk-dl fdk-dl-button" href="%s" data-doc="%s" data-title="%s">%s</a>',
				esc_url( $dl_url ),
				esc_attr( (string) $post_id ),
				esc_attr( get_the_title( $post_id ) ),
				esc_html__( 'Download', 'filedeck' )
			)
			. FileDeck_Render::extra_files_html(
				array(
					'id'       => $post_id,
					'title'    => get_the_title( $post_id ),
					'dl_url'   => $dl_url,
					'can_view' => true,
					'single'   => true,
				)
			),
			'fdk-single-download'
		);

		/**
		 * Filter the single-document download block HTML.
		 *
		 * Lets Pro modules append extra rows (e.g. the file-integrity checksum)
		 * after the download button without re-implementing the access checks.
		 *
		 * @param string $html    Download-block HTML.
		 * @param int    $post_id Document ID.
		 */
		$html = apply_filters( 'filedeck_single_download_html', $html, $post_id );

		return $content . $html;
	}
}
