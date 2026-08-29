<?php
/**
 * Settings page and option handling.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
class FileDeck_Settings {

	const OPTION  = 'filedeck_settings';
	/**
	 * Hidden marker the premium settings panels stamp into the form. Its
	 * absence tells sanitize() that the Pro fields were never offered, so their
	 * stored values must be kept rather than read as "unchecked". See
	 * sanitize() and pro_keys().
	 */
	const PRO_RENDERED = '_pro_rendered';
	/**
	 * Hidden marker the settings FORM stamps. Distinguishes a real admin
	 * submission (where an absent checkbox means "unchecked") from a
	 * programmatic sanitize() call passing a full settings array (where an
	 * absent key means nothing at all). Only a submission carrying this, but
	 * not PRO_RENDERED, triggers the Pro-settings fallback.
	 */
	const FORM_MARKER  = '_form';
	const SECRETS = 'filedeck_secrets';

	/**
	 * Keys held in the non-autoloaded secrets option rather than the (autoloaded)
	 * settings option — provider API keys, loaded only when actually needed.
	 *
	 * @var string[]
	 */
	const SECRET_KEYS = array( 'ai_key', 'ai_chat_key', 'ocr_key' );

	/**
	 * Read a stored secret (provider key), or ''.
	 *
	 * @param string $key Secret key.
	 * @return string
	 */
	public static function secret( $key ) {
		$secrets = get_option( self::SECRETS, array() );
		$raw     = ( is_array( $secrets ) && isset( $secrets[ $key ] ) ) ? (string) $secrets[ $key ] : '';
		// Provider keys are stored encrypted at rest (see set_secret). Legacy
		// plaintext values pass through decrypt() unchanged, so existing keys keep
		// working and are upgraded to ciphertext the next time they are saved.
		if ( '' === $raw || ! class_exists( 'FileDeck_Cloud_Crypto' ) ) {
			return $raw;
		}
		return FileDeck_Cloud_Crypto::decrypt( $raw );
	}

	/**
	 * Store (or clear) a secret in the non-autoloaded secrets option.
	 *
	 * @param string $key   Secret key.
	 * @param string $value Value ('' clears it).
	 */
	public static function set_secret( $key, $value ) {
		$secrets = get_option( self::SECRETS, array() );
		if ( ! is_array( $secrets ) ) {
			$secrets = array();
		}
		if ( '' === (string) $value ) {
			unset( $secrets[ $key ] );
		} else {
			// Encrypt provider keys at rest (AES-256-GCM keyed off the site salts)
			// so a bare DB/backup leak does not expose live third-party API keys.
			// The helper ships in every Pro build; the free build has no keys.
			$secrets[ $key ] = class_exists( 'FileDeck_Cloud_Crypto' )
				? FileDeck_Cloud_Crypto::encrypt( (string) $value )
				: (string) $value;
		}
		update_option( self::SECRETS, $secrets, false ); // Never autoload keys.
	}

	/**
	 * Read a PHP constant or environment variable (constant wins), or ''. Used to
	 * pin the OCR endpoint/key from the server so they can't be edited in the UI.
	 *
	 * @param string $name Constant / env name.
	 * @return string
	 */
	public static function env_const( $name ) {
		if ( defined( $name ) && '' !== (string) constant( $name ) ) {
			return (string) constant( $name );
		}
		$env = getenv( $name );
		return ( false !== $env && '' !== (string) $env ) ? (string) $env : '';
	}

	/**
	 * Whether the OCR endpoint or key is pinned by a constant/env — the settings
	 * screen renders a pinned field read-only and ignores form input for it.
	 *
	 * @param string $which 'endpoint' | 'key'.
	 * @return bool
	 */
	public static function ocr_locked( $which ) {
		$name = ( 'key' === $which ) ? 'FILEDECK_OCR_KEY' : 'FILEDECK_OCR_ENDPOINT';
		return '' !== self::env_const( $name );
	}

	/**
	 * SSRF gate for the OCR endpoint: true only when the host resolves to a public
	 * (non-private, non-reserved) IP. Unresolvable/internal → false.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	protected static function endpoint_public( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return false;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * One-time migration: lift any provider keys still sitting in the autoloaded
	 * settings option into the non-autoloaded secrets option, and blank them in
	 * settings so they stop being loaded into memory on every request.
	 */
	protected static function migrate_secrets() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			return;
		}
		$changed = false;
		foreach ( self::SECRET_KEYS as $key ) {
			if ( ! empty( $saved[ $key ] ) ) {
				self::set_secret( $key, (string) $saved[ $key ] );
				$saved[ $key ] = '';
				$changed       = true;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION, $saved );
		}
	}

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'in_admin_header', array( __CLASS__, 'declutter_notices' ), 1000 );
	}

	/**
	 * Keep the FileDeck settings screen focused: strip other plugins' global
	 * admin notices (SMTP nags, promos, review prompts…) that WordPress lets any
	 * plugin dump at the top of every admin page. Scoped to THIS screen only —
	 * every other admin page still shows them, and the "Settings saved"
	 * confirmation is re-shown by render_page() via settings_errors().
	 */
	public static function declutter_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && '' !== self::$page_hook && $screen->id === self::$page_hook ) {
			remove_all_actions( 'admin_notices' );
			remove_all_actions( 'all_admin_notices' );
		}
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'layout'                 => 'table',
			'columns'                => 'title,excerpt,categories,date,size,type,link',
			'per_page'               => 25,
			'link_style'             => 'button',
			'dl_text'                => '',
			'image_lightbox'         => 1,
			'sort_by'                => 'title',
			'sort_order'             => 'asc',
			'new_tab'                => 0,
			'accent_color'           => '',
			'surface_color'          => '',
			'text_color'             => '',
			'color_scheme'           => '',
			'style_preset'           => '',
			'empty_message'          => '',
			'empty_filtered_message' => '',
			'empty_link_text'        => '',
			'empty_link_url'         => '',
			'pagination_mode'        => 'numbers',
			'library_height'         => '',
			'filter_position'        => 'above',
			'embed_engine'           => 'auto',
			'enable_preview'         => 0,
			'enable_hovercard'       => 1,
			'enable_copy_link'       => 1,
			'enable_feedback'        => 0,
			'enable_multi_download'  => 1,
			'pdf_thumbnails'         => 1,
			'search_on_click'        => 1,
			'command_palette'        => 1,
			'ga_events'              => 0,
			'lead_capture'           => 0,
			'lead_webhook'           => '',
			'download_log'           => 0,
			'expiry_unpublish'       => 0,
			'hide_protected'         => 0,
			'show_period_filter'     => 0,
			'show_page_length'       => 0,
			'folders_open'           => 0,
			'grid_columns'           => 0,
			'title_link'             => 'single',
			'filename_link'          => 'none',
			'delete_data'            => 0,
			'ocr_enabled'            => 0,
			'ocr_endpoint'           => '',
			'ocr_key'                => '',
			'ai_mode'                => 'off',
			'ai_provider'            => 'openai',
			'ai_key'                 => '',
			'ai_model'               => '',
			'ai_dims'                => 0,
			'ai_managed_endpoint'    => '',
			'ai_chat_provider'       => 'anthropic',
			'ai_chat_key'            => '',
			'ai_chat_model'          => '',
			'ai_redact'              => 0,
			'ai_ask_enabled'         => 0,
			'subscriptions'          => 0,
			'digest_frequency'       => 'daily',
			'approval_gate'          => 0,
			'log_retention_days'     => 0,
			'log_anonymize_ip'       => 0,
			'verify_downloads'       => 0,
			'turnstile_site_key'     => '',
			'turnstile_secret'       => '',
			'botgate_downloads'      => 0,
			'block_hotlink'          => 0,
			'search_synonyms'        => '',
			'search_fuzzy'           => 0,
			'seen_markers'           => 0,
			'denied_message'         => '',
			'denied_page'            => 0,
			'ip_mode'                => 'off',
			'ip_rules'               => '',
			'retention_enabled'      => 0,
			'offload_enabled'        => 0,
			'esp_provider'           => '',
			'esp_list_id'            => '',
			'esp_double_optin'       => 1,
			'notify_downloads'       => 0,
			'notify_email'           => '',
			'notify_webhook'         => '',
			'formgate_enabled'       => 0,
			'formgate_shortcode'     => '',
			'terms_required'         => 0,
			'terms_text'             => '',
			'event_webhook'          => '',
			'event_types'            => array(),
			'quota_visitor'          => 0,
			'quota_roles'            => array(),
			'watermark_downloads'    => 0,
		);
	}

	/**
	 * Site-wide Document viewer choices (Settings → Features).
	 *
	 * @return array<string,string> value => label.
	 */
	public static function embed_engine_choices() {
		$choices = array(
			'auto'   => __( 'Automatic — browser viewer for PDFs, Microsoft viewer for Office files', 'filedeck' ),
			'native' => __( 'Browser built-in only (never use external viewer services)', 'filedeck' ),
			'google' => __( 'Google Docs viewer (PDF and Office files)', 'filedeck' ),
		);

		/**
		 * Filter the Document viewer choices. The premium build appends its
		 * self-hosted PDF.js viewer.
		 *
		 * @param array $choices value => label.
		 */
		return (array) apply_filters( 'filedeck_embed_engine_choices', $choices );
	}

	/**
	 * Get merged settings.
	 *
	 * @return array
	 */
	public static function get() {
		static $migrated = false;
		if ( ! $migrated ) {
			$migrated = true;
			self::migrate_secrets();
		}
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$merged = wp_parse_args( $saved, self::defaults() );
		// Overlay provider keys from the non-autoloaded secrets store so callers
		// keep reading $s['ai_key'] etc. transparently. Only overlay when a secret
		// is actually stored — migrate_secrets() has already lifted any legacy
		// in-settings key into the store, so a remaining settings value is only
		// present in edge/test setups and is used as-is.
		foreach ( self::SECRET_KEYS as $key ) {
			$secret = self::secret( $key );
			if ( '' !== $secret ) {
				$merged[ $key ] = $secret;
			}
		}
		// A managed/hardened deployment can pin the OCR endpoint and key from the
		// server (constant or env). When set they override the stored value, so the
		// URL isn't an editable SSRF surface and the key never lives in the DB.
		$ocr_ep = self::env_const( 'FILEDECK_OCR_ENDPOINT' );
		if ( '' !== $ocr_ep ) {
			$merged['ocr_endpoint'] = $ocr_ep;
		}
		$ocr_key = self::env_const( 'FILEDECK_OCR_KEY' );
		if ( '' !== $ocr_key ) {
			$merged['ocr_key'] = $ocr_key;
		}
		return $merged;
	}

	/**
	 * Merge changes into the stored settings.
	 *
	 * Use this instead of reading get(), mutating, and writing the result back.
	 * get() is a READ view: it overlays the decrypted provider keys from the
	 * secrets store and any constant/env-pinned OCR values into what it returns.
	 * Writing that back persists plaintext API keys into the autoloaded
	 * `filedeck_settings` option — precisely what the separate, encrypted,
	 * non-autoloaded secrets store exists to prevent. The registered sanitizer
	 * happens to strip them out again today, which means the mistake is
	 * invisible until someone writes on a request where it is not registered.
	 *
	 * @param array $changes Keys to set.
	 */
	public static function update( array $changes ) {
		if ( ! $changes ) {
			return;
		}
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		update_option( self::OPTION, array_merge( $saved, $changes ) );
	}

	/**
	 * The settings page hook suffix, captured so assets load only on this screen.
	 *
	 * @var string
	 */
	protected static $page_hook = '';

	/**
	 * Add submenu under the Documents CPT menu.
	 */
	public static function menu() {
		self::$page_hook = (string) add_submenu_page(
			'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE,
			__( 'FileDeck Settings', 'filedeck' ),
			__( 'Settings', 'filedeck' ),
			'manage_options',
			'filedeck-settings',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Load the column-builder script on the settings screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( '' === self::$page_hook || $hook !== self::$page_hook ) {
			return;
		}
		wp_enqueue_script(
			'filedeck-settings',
			FILEDECK_URL . 'assets/js/filedeck-settings.js',
			array(),
			FILEDECK_VERSION,
			true
		);
		wp_register_style( 'filedeck-settings-inline', false, array(), FILEDECK_VERSION );
		wp_enqueue_style( 'filedeck-settings-inline' );
		wp_add_inline_style( 'filedeck-settings-inline', self::screen_css() );
		wp_add_inline_script( 'filedeck-settings', self::screen_js() );
		wp_localize_script(
			'filedeck-settings',
			'filedeckColumns',
			array(
				'choices' => self::column_choices(),
				'i18n'    => array(
					'add'      => __( 'Add a column…', 'filedeck' ),
					'remove'   => __( 'Remove', 'filedeck' ),
					'moveUp'   => __( 'Move up', 'filedeck' ),
					'moveDown' => __( 'Move down', 'filedeck' ),
					'advanced' => __( 'Edit as text', 'filedeck' ),
					'done'     => __( 'Done', 'filedeck' ),
					'empty'    => __( 'No columns yet — add one below.', 'filedeck' ),
					'reorder'  => __( 'Drag to reorder, or use the arrows.', 'filedeck' ),
					'groups'   => array(
						'standard' => __( 'Standard columns', 'filedeck' ),
						'taxonomy' => __( 'Taxonomies', 'filedeck' ),
						'custom'   => __( 'Custom fields', 'filedeck' ),
						'other'    => __( 'Custom', 'filedeck' ),
					),
				),
			)
		);
	}

	/**
	 * The columns a user can add, for the settings column builder: the built-in
	 * columns, taxonomies attached to documents (beyond the built-in category/tag,
	 * which have their own columns), and non-private custom-field keys actually
	 * present on documents. Each entry is { token, label, group }.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function column_choices() {
		$choices = array();

		foreach ( FileDeck_Render::standard_columns() as $token => $label ) {
			$choices[] = array(
				'token' => $token,
				'label' => $label,
				'group' => 'standard',
			);
		}

		$taxes = get_object_taxonomies( FileDeck_Post_Type::POST_TYPE, 'objects' );
		foreach ( $taxes as $tax ) {
			if ( in_array( $tax->name, array( FileDeck_Post_Type::TAX_CAT, FileDeck_Post_Type::TAX_TAG ), true ) || empty( $tax->show_ui ) ) {
				continue;
			}
			$name      = ! empty( $tax->labels->singular_name ) ? $tax->labels->singular_name : $tax->labels->name;
			$choices[] = array(
				'token' => 'tax:' . $tax->name,
				'label' => $name,
				'group' => 'taxonomy',
			);
		}

		foreach ( self::document_meta_keys() as $key ) {
			$choices[] = array(
				'token' => 'cf:' . $key,
				'label' => ucwords( str_replace( array( '_', '-' ), ' ', $key ) ),
				'group' => 'custom',
			);
		}

		/**
		 * Filter the column-builder choices. The Pro custom-fields builder adds a
		 * cf:<key> choice for every DEFINED field (so a field appears as a column
		 * option before any document has a value) and de-dupes against the live
		 * meta-key introspection above.
		 *
		 * @param array $choices Array of { token, label, group }.
		 */
		return apply_filters( 'filedeck_column_choices', $choices );
	}

	/**
	 * Distinct non-private meta keys used on documents (for custom-field columns).
	 * Capped and read live — the settings page is low-traffic.
	 *
	 * @return string[]
	 */
	protected static function document_meta_keys() {
		global $wpdb;
		$keys = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared query; no core API returns distinct meta keys; admin-only and capped at 100 rows.
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_key
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_type = %s
				 ORDER BY pm.meta_key ASC
				 LIMIT 100",
				FileDeck_Post_Type::POST_TYPE
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $keys ) ) {
			return array();
		}
		// Drop private/internal meta (underscore-prefixed) in PHP — portable across
		// MySQL and the SQLite test runtime, which escape LIKE differently.
		$keys = array_values(
			array_filter(
				$keys,
				static function ( $k ) {
					return '' !== $k && '_' !== $k[0];
				}
			)
		);
		return array_slice( $keys, 0, 50 );
	}

	/**
	 * Register setting + sanitizer.
	 */
	public static function register() {
		register_setting(
			'filedeck',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitize settings input.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$clean    = array();
		// Current stored settings. Read once, up front: several fields below use a
		// "blank submission keeps the stored secret" rule and every one of them
		// needs this. It used to be read inside an `if ( ! ocr_locked() )` branch,
		// so on a site pinning FILEDECK_OCR_KEY the AI and chat keys were silently
		// wiped on every save.
		$existing = self::get();

		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		$clean['layout'] = ( isset( $input['layout'] ) && in_array( $input['layout'], FileDeck_Render::LAYOUTS, true ) )
			? $input['layout']
			: $defaults['layout'];

		// Columns: allow known keys plus cf:* and tax:* dynamic columns.
		$allowed = array( 'id', 'image', 'title', 'excerpt', 'content', 'categories', 'tags', 'date', 'modified', 'author', 'size', 'type', 'filename', 'downloads', 'preview', 'link' );
		$columns = isset( $input['columns'] ) ? array_map( 'trim', explode( ',', (string) $input['columns'] ) ) : array();
		$columns = array_values(
			array_filter(
				$columns,
				function ( $col ) use ( $allowed ) {
					return in_array( $col, $allowed, true )
						|| preg_match( '/^cf:[a-zA-Z0-9][a-zA-Z0-9_\-]*$/', $col ) // first char alnum → no leading-underscore private meta keys (e.g. cf:_filedeck_external_url)
						|| preg_match( '/^tax:[a-zA-Z0-9_\-]+$/', $col );
				}
			)
		);
		$clean['columns'] = $columns ? implode( ',', $columns ) : $defaults['columns'];

		$clean['per_page'] = isset( $input['per_page'] ) ? max( 1, min( 500, absint( $input['per_page'] ) ) ) : $defaults['per_page'];

		$clean['link_style'] = ( isset( $input['link_style'] ) && in_array( $input['link_style'], array( 'button', 'button_icon', 'button_icon_only', 'icon', 'icon_text', 'text' ), true ) )
			? $input['link_style']
			: $defaults['link_style'];

		$clean['sort_by'] = ( isset( $input['sort_by'] ) && in_array( $input['sort_by'], array( 'title', 'date', 'modified', 'menu_order' ), true ) )
			? $input['sort_by']
			: $defaults['sort_by'];

		$clean['sort_order'] = ( isset( $input['sort_order'] ) && in_array( $input['sort_order'], array( 'asc', 'desc' ), true ) )
			? $input['sort_order']
			: $defaults['sort_order'];

		$clean['pagination_mode'] = ( isset( $input['pagination_mode'] ) && in_array( $input['pagination_mode'], array( 'numbers', 'loadmore', 'infinite' ), true ) )
			? $input['pagination_mode']
			: $defaults['pagination_mode'];

		$clean['library_height'] = isset( $input['library_height'] ) ? self::sanitize_css_length( $input['library_height'] ) : '';

		$clean['filter_position'] = ( isset( $input['filter_position'] ) && in_array( $input['filter_position'], array( 'above', 'headings' ), true ) )
			? $input['filter_position']
			: $defaults['filter_position'];

		// 'office' is accepted although the site-wide select doesn't offer it:
		// it is a valid per-embed value and resolves like auto site-wide.
		$fdk_engines           = array_merge( array_keys( self::embed_engine_choices() ), array( 'office' ) );
		$clean['embed_engine'] = ( isset( $input['embed_engine'] ) && in_array( $input['embed_engine'], $fdk_engines, true ) )
			? $input['embed_engine']
			: $defaults['embed_engine'];

		$clean['dl_text'] = isset( $input['dl_text'] ) ? sanitize_text_field( $input['dl_text'] ) : '';

		$clean['accent_color']           = isset( $input['accent_color'] ) ? (string) sanitize_hex_color( $input['accent_color'] ) : '';
		$clean['surface_color']          = isset( $input['surface_color'] ) ? (string) sanitize_hex_color( $input['surface_color'] ) : '';
		$clean['text_color']             = isset( $input['text_color'] ) ? (string) sanitize_hex_color( $input['text_color'] ) : '';
		$clean['color_scheme']           = ( isset( $input['color_scheme'] ) && in_array( $input['color_scheme'], array( 'dark', 'auto' ), true ) ) ? $input['color_scheme'] : '';
		$clean['style_preset']           = ( isset( $input['style_preset'] ) && in_array( $input['style_preset'], array( 'match-theme', 'minimal', 'bordered', 'compact' ), true ) ) ? $input['style_preset'] : '';
		$clean['empty_message']          = isset( $input['empty_message'] ) ? sanitize_text_field( $input['empty_message'] ) : '';
		$clean['empty_filtered_message'] = isset( $input['empty_filtered_message'] ) ? sanitize_text_field( $input['empty_filtered_message'] ) : '';
		// The empty-state CTA: a customer wrote "kindly let us know?" into the
		// empty message with nowhere to click — this is the somewhere.
		$clean['empty_link_text'] = isset( $input['empty_link_text'] ) ? sanitize_text_field( $input['empty_link_text'] ) : '';
		$clean['empty_link_url']  = isset( $input['empty_link_url'] ) ? esc_url_raw( (string) $input['empty_link_url'] ) : '';

		$clean['grid_columns'] = isset( $input['grid_columns'] ) ? min( 6, absint( $input['grid_columns'] ) ) : 0;

		$clean['title_link'] = ( isset( $input['title_link'] ) && in_array( $input['title_link'], array( 'single', 'download', 'none' ), true ) )
			? $input['title_link']
			: $defaults['title_link'];

		$clean['filename_link'] = ( isset( $input['filename_link'] ) && in_array( $input['filename_link'], array( 'none', 'download' ), true ) )
			? $input['filename_link']
			: $defaults['filename_link'];

		foreach ( array( 'new_tab', 'enable_preview', 'enable_hovercard', 'enable_copy_link', 'enable_feedback', 'enable_multi_download', 'pdf_thumbnails', 'image_lightbox', 'search_on_click', 'command_palette', 'ga_events', 'lead_capture', 'download_log', 'expiry_unpublish', 'hide_protected', 'show_page_length', 'show_period_filter', 'folders_open', 'delete_data', 'ocr_enabled', 'notify_downloads', 'watermark_downloads', 'terms_required', 'formgate_enabled', 'botgate_downloads', 'block_hotlink', 'search_fuzzy', 'seen_markers', 'esp_double_optin', 'retention_enabled', 'offload_enabled' ) as $flag ) {
			$clean[ $flag ] = ! empty( $input[ $flag ] ) ? 1 : 0;
		}

		// Lead webhook: POST target for captured leads. Require https so lead
		// data (name/email) is never sent in cleartext. Filterable for testing.
		$webhook = isset( $input['lead_webhook'] ) ? esc_url_raw( trim( (string) $input['lead_webhook'] ) ) : '';
		if ( $webhook && 0 !== strpos( $webhook, 'https://' ) && ! apply_filters( 'filedeck_allow_insecure_lead_webhook', false ) ) {
			$webhook = '';
		}
		$clean['lead_webhook'] = $webhook;

		// Download-notification recipients: keep only valid addresses.
		$emails = array();
		foreach ( explode( ',', isset( $input['notify_email'] ) ? (string) $input['notify_email'] : '' ) as $addr ) {
			$addr = sanitize_email( trim( $addr ) );
			if ( is_email( $addr ) ) {
				$emails[] = $addr;
			}
		}
		$clean['notify_email'] = implode( ', ', $emails );

		// Download-notification webhook: same https rule as the lead webhook —
		// the payload names the downloader, so it never travels in cleartext.
		$notify_hook = isset( $input['notify_webhook'] ) ? esc_url_raw( trim( (string) $input['notify_webhook'] ) ) : '';
		if ( $notify_hook && 0 !== strpos( $notify_hook, 'https://' ) && ! apply_filters( 'filedeck_allow_insecure_lead_webhook', false ) ) {
			$notify_hook = '';
		}
		$clean['notify_webhook'] = $notify_hook;

		// Form-gate shortcode: an administrator-authored string that gets run
		// through do_shortcode(), so it is stored as plain text and never as
		// markup — only registered shortcodes can do anything with it.
		$clean['formgate_shortcode'] = isset( $input['formgate_shortcode'] ) ? sanitize_text_field( trim( (string) $input['formgate_shortcode'] ) ) : '';

		// Terms text: limited inline markup so the agreement can link to the
		// full terms, sanitised with the post kses set like any other stored
		// rich text.
		$clean['terms_text'] = isset( $input['terms_text'] ) ? wp_kses_post( trim( (string) $input['terms_text'] ) ) : '';

		// Access-denied experience.
		$clean['denied_message'] = isset( $input['denied_message'] ) ? wp_kses_post( trim( (string) $input['denied_message'] ) ) : '';
		$clean['denied_page']    = isset( $input['denied_page'] ) ? absint( $input['denied_page'] ) : 0;

		// Synonym groups: one group per line, members comma-separated. Stored as
		// typed so the admin sees their own list back; parsed on read.
		$syn_raw   = isset( $input['search_synonyms'] ) ? (string) $input['search_synonyms'] : '';
		$syn_lines = array();
		foreach ( preg_split( '/[\r\n]+/', $syn_raw ) as $syn_line ) {
			$syn_line = trim( sanitize_text_field( $syn_line ) );
			if ( '' !== $syn_line && false !== strpos( $syn_line, ',' ) ) {
				$syn_lines[] = $syn_line;
			}
		}
		$clean['search_synonyms'] = implode( "\n", array_slice( $syn_lines, 0, 300 ) );

		// IP rules: a mode plus a list of addresses/ranges, one per line. Stored
		// as text rather than an array so the admin sees back exactly what they
		// typed; the evaluator parses and validates on read, and silently ignores
		// any line that is not a valid address or CIDR.
		$ip_mode          = isset( $input['ip_mode'] ) ? sanitize_key( $input['ip_mode'] ) : 'off';
		$clean['ip_mode'] = in_array( $ip_mode, array( 'off', 'allow', 'deny' ), true ) ? $ip_mode : 'off';
		$ip_rules         = isset( $input['ip_rules'] ) ? (string) $input['ip_rules'] : '';
		$ip_lines         = array();
		foreach ( preg_split( '/[\r\n,]+/', $ip_rules ) as $ip_line ) {
			$ip_line = trim( sanitize_text_field( $ip_line ) );
			if ( '' !== $ip_line ) {
				$ip_lines[] = $ip_line;
			}
		}
		$clean['ip_rules'] = implode( "\n", array_slice( array_unique( $ip_lines ), 0, 500 ) );

		// Library-event webhook: same https rule. The payload describes documents
		// (titles, categories, restriction state), which is not public data on a
		// gated library, so it never travels in cleartext either.
		$event_hook = isset( $input['event_webhook'] ) ? esc_url_raw( trim( (string) $input['event_webhook'] ) ) : '';
		// Its OWN escape hatch, not the lead webhook's. Sharing one meant a site
		// that allowed plaintext lead webhooks (a local integration, say) also
		// silently allowed plaintext event deliveries — which carry restricted
		// documents' titles, a strictly more sensitive payload.
		if ( $event_hook && 0 !== strpos( $event_hook, 'https://' ) && ! apply_filters( 'filedeck_allow_insecure_event_webhook', false ) ) {
			$event_hook = '';
		}
		$clean['event_webhook'] = $event_hook;

		// Signing secret for the event webhook. Kept in the non-autoloaded secrets
		// option like every other credential, never echoed back into the form, and
		// generated on first use so a configured webhook is signed by default —
		// an unsigned endpoint has no way to tell this site from anyone else.
		if ( ! empty( $input['event_secret_clear'] ) ) {
			self::set_secret( 'event_secret', '' );
		} else {
			$submitted_event_secret = isset( $input['event_secret'] ) ? sanitize_text_field( $input['event_secret'] ) : '';
			if ( '' !== $submitted_event_secret ) {
				self::set_secret( 'event_secret', $submitted_event_secret );
			} elseif ( $event_hook && '' === self::secret( 'event_secret' ) ) {
				self::set_secret( 'event_secret', wp_generate_password( 48, false, false ) );
			}
		}

		// Event selection, whitelisted against the events the module can emit —
		// an unknown key must never reach the dispatcher.
		$clean['event_types'] = array();
		if ( class_exists( 'FileDeck_Events' ) ) {
			$known                = array_keys( FileDeck_Events::events() );
			$chosen               = isset( $input['event_types'] ) ? (array) $input['event_types'] : array();
			$clean['event_types'] = array_values( array_intersect( $known, array_map( 'sanitize_text_field', $chosen ) ) );
		} elseif ( isset( $input['event_types'] ) ) {
			// Free build / Pro absent: preserve what is stored rather than
			// silently discarding a Pro site's configuration.
			$clean['event_types'] = array_values( array_map( 'sanitize_text_field', (array) $input['event_types'] ) );
		}

		// Download quotas: per-day ceilings, 0/blank = unlimited. Role keys are
		// validated against the roles that actually exist on this site.
		$clean['quota_visitor'] = isset( $input['quota_visitor'] ) ? min( 100000, absint( $input['quota_visitor'] ) ) : 0;
		$clean['quota_roles']   = array();
		if ( isset( $input['quota_roles'] ) && is_array( $input['quota_roles'] ) ) {
			$known = array_keys( wp_roles()->roles );
			foreach ( $input['quota_roles'] as $role => $limit ) {
				$role  = sanitize_key( $role );
				$limit = min( 100000, absint( $limit ) );
				if ( $limit > 0 && in_array( $role, $known, true ) ) {
					$clean['quota_roles'][ $role ] = $limit;
				}
			}
		}

		// Cloudflare Turnstile keys for front-end submissions (Pro). Plain keys,
		// not secrets in the crypto sense — the secret only verifies server-side.
		$clean['turnstile_site_key'] = isset( $input['turnstile_site_key'] ) ? sanitize_text_field( trim( (string) $input['turnstile_site_key'] ) ) : '';
		// Turnstile secret: blank submission keeps the stored value, so the field
		// can render empty and the secret never appears in admin page source.
		$submitted_turnstile       = isset( $input['turnstile_secret'] ) ? sanitize_text_field( trim( (string) $input['turnstile_secret'] ) ) : '';
		$clean['turnstile_secret'] = '' !== $submitted_turnstile ? $submitted_turnstile : (string) $existing['turnstile_secret'];

		// Mailing-list push: provider whitelisted, list id plain text, API key in
		// the non-autoloaded secrets option (never echoed back into the form).
		$esp_provider          = isset( $input['esp_provider'] ) ? sanitize_key( $input['esp_provider'] ) : '';
		$clean['esp_provider'] = in_array( $esp_provider, array( 'mailchimp', 'brevo' ), true ) ? $esp_provider : '';
		$clean['esp_list_id']  = isset( $input['esp_list_id'] ) ? sanitize_text_field( trim( (string) $input['esp_list_id'] ) ) : '';
		if ( ! empty( $input['esp_api_key_clear'] ) ) {
			self::set_secret( 'esp_api_key', '' );
		} else {
			$submitted_esp_key = isset( $input['esp_api_key'] ) ? sanitize_text_field( trim( (string) $input['esp_api_key'] ) ) : '';
			if ( '' !== $submitted_esp_key ) {
				self::set_secret( 'esp_api_key', $submitted_esp_key );
			}
		}

		// OCR service connection (Pro). Endpoint is the service base URL —
		// require https so documents are never sent in cleartext (and to blunt
		// SSRF to internal http services). Filterable for advanced setups.
		$prev_endpoint = (string) ( get_option( self::OPTION )['ocr_endpoint'] ?? '' );
		if ( self::ocr_locked( 'endpoint' ) ) {
			// Pinned by the server — ignore any submitted value entirely.
			$endpoint = '';
		} else {
			$endpoint = isset( $input['ocr_endpoint'] ) ? esc_url_raw( trim( (string) $input['ocr_endpoint'] ) ) : '';
			if ( $endpoint && 0 !== strpos( $endpoint, 'https://' ) && ! apply_filters( 'filedeck_allow_insecure_ocr_endpoint', false ) ) {
				$endpoint = $prev_endpoint;
			}
			// SSRF guard: never store an endpoint that resolves to an internal or
			// reserved host — otherwise a document (and the OCR key) could be POSTed
			// to loopback, link-local metadata, or a private-network service.
			if ( $endpoint && ! self::endpoint_public( $endpoint ) && ! apply_filters( 'filedeck_allow_private_ocr_endpoint', false ) ) {
				$endpoint = $prev_endpoint;
			}
		}
		$clean['ocr_endpoint'] = $endpoint;

		// Key is a secret: a blank submission keeps the stored value (the field
		// is never rendered back), so it isn't exposed in page source. Ignored
		// entirely when the key is pinned from the server.
		if ( ! self::ocr_locked( 'key' ) ) {
			$submitted_key    = isset( $input['ocr_key'] ) ? sanitize_text_field( $input['ocr_key'] ) : '';
			self::set_secret( 'ocr_key', '' !== $submitted_key ? $submitted_key : (string) $existing['ocr_key'] );
		}
		$clean['ocr_key'] = ''; // Stored in the non-autoloaded secrets option (or pinned).

		// AI tier (semantic embeddings). Off by default; opt-in.
		$ai_mode          = isset( $input['ai_mode'] ) ? (string) $input['ai_mode'] : 'off';
		$clean['ai_mode'] = in_array( $ai_mode, array( 'off', 'byok', 'managed' ), true ) ? $ai_mode : 'off';

		$ai_provider          = isset( $input['ai_provider'] ) ? sanitize_key( $input['ai_provider'] ) : 'openai';
		$clean['ai_provider'] = in_array( $ai_provider, array( 'openai', 'voyage' ), true ) ? $ai_provider : 'openai';

		$clean['ai_model'] = isset( $input['ai_model'] ) ? sanitize_text_field( $input['ai_model'] ) : '';
		$clean['ai_dims']  = isset( $input['ai_dims'] ) ? max( 0, min( 4096, (int) $input['ai_dims'] ) ) : 0;

		// Managed endpoint: https only (blunts SSRF + cleartext). Dark until set.
		$ai_endpoint = isset( $input['ai_managed_endpoint'] ) ? esc_url_raw( trim( (string) $input['ai_managed_endpoint'] ) ) : '';
		if ( $ai_endpoint && 0 !== strpos( $ai_endpoint, 'https://' ) && ! apply_filters( 'filedeck_allow_insecure_ai_endpoint', false ) ) {
			$ai_endpoint = '';
		}
		$clean['ai_managed_endpoint'] = $ai_endpoint;

		// AI key is a secret: blank submission keeps the stored value.
		$submitted_ai_key = isset( $input['ai_key'] ) ? sanitize_text_field( $input['ai_key'] ) : '';
		self::set_secret( 'ai_key', '' !== $submitted_ai_key ? $submitted_ai_key : (string) $existing['ai_key'] );
		$clean['ai_key']  = '';

		// AI chat (Ask this library + enrichment).
		$chat_provider = isset( $input['ai_chat_provider'] ) ? sanitize_key( $input['ai_chat_provider'] ) : 'anthropic';
		// Ask the registry when it is present (Pro), so a provider added by the
		// filedeck_chat_providers filter is selectable AND saveable. The static
		// list is the free-build fallback, where the chat classes are stripped.
		$chat_allowed = array( 'anthropic', 'openai', 'fireworks' );
		if ( class_exists( 'FileDeck_Chat' ) ) {
			$chat_allowed = array_keys( FileDeck_Chat::providers() );
		}
		$clean['ai_chat_provider'] = in_array( $chat_provider, $chat_allowed, true ) ? $chat_provider : 'anthropic';
		$clean['ai_chat_model']  = isset( $input['ai_chat_model'] ) ? sanitize_text_field( $input['ai_chat_model'] ) : '';
		$clean['ai_redact']      = ! empty( $input['ai_redact'] ) ? 1 : 0;
		$clean['ai_ask_enabled'] = ! empty( $input['ai_ask_enabled'] ) ? 1 : 0;

		$submitted_chat_key   = isset( $input['ai_chat_key'] ) ? sanitize_text_field( $input['ai_chat_key'] ) : '';
		self::set_secret( 'ai_chat_key', '' !== $submitted_chat_key ? $submitted_chat_key : (string) $existing['ai_chat_key'] );
		$clean['ai_chat_key'] = '';

		// Lifecycle (R6): subscriptions + approval gate.
		$clean['subscriptions'] = ! empty( $input['subscriptions'] ) ? 1 : 0;
		$clean['approval_gate'] = ! empty( $input['approval_gate'] ) ? 1 : 0;
		$freq                   = isset( $input['digest_frequency'] ) ? sanitize_key( $input['digest_frequency'] ) : 'daily';
		$clean['digest_frequency'] = in_array( $freq, array( 'daily', 'weekly' ), true ) ? $freq : 'daily';

		// Privacy & integrity (R6.5): activity-log retention + IP anonymization,
		// and optional per-download checksum verification.
		$retention                    = isset( $input['log_retention_days'] ) ? (int) $input['log_retention_days'] : 0;
		$clean['log_retention_days']  = in_array( $retention, array( 0, 30, 90, 365 ), true ) ? $retention : 0;
		$clean['log_anonymize_ip']    = ! empty( $input['log_anonymize_ip'] ) ? 1 : 0;
		$clean['verify_downloads']    = ! empty( $input['verify_downloads'] ) ? 1 : 0;

		// Every rule above reads an absent field as "unchecked" or "cleared".
		// That is right for the free-core fields, which are always in the form —
		// but the Pro fields are rendered by FileDeck_Settings_Pro, and when that
		// UI is gone (a lapsed licence, or the free build over data Pro wrote)
		// the form carries none of them. One Save then zeroed all 51 at once:
		// terms gates, the bot gate, form gating, retention, download logging,
		// hide-restricted-documents, and the webhook/quota/API-key blocks — and
		// they stayed off when the licence came back, because the stored values
		// were gone.
		//
		// A blanket "an absent key keeps its stored value" would be wrong: it
		// would make every checkbox impossible to UNcheck. So the Pro panels
		// stamp a marker into the form, and it is the absence of that marker —
		// not of any individual field — that triggers the fallback.
		// Gated on FORM_MARKER as well: a programmatic caller passing a full
		// settings array (the test suite, WP-CLI, a migration) carries neither
		// marker, and for those an absent key means nothing at all — restoring
		// from $existing there would make Pro settings unwritable in code.
		if ( ! empty( $input[ self::FORM_MARKER ] ) && empty( $input[ self::PRO_RENDERED ] ) ) {
			foreach ( self::pro_keys() as $pro_key ) {
				if ( array_key_exists( $pro_key, $existing ) ) {
					$clean[ $pro_key ] = $existing[ $pro_key ];
				}
			}
		}
		unset( $clean[ self::PRO_RENDERED ], $clean[ self::FORM_MARKER ] );

		return $clean;
	}

	/**
	 * Settings owned exclusively by the premium build's panels.
	 *
	 * Kept as a list because it is the answer to "what did this form NOT
	 * offer?", which cannot be derived from $input — that is precisely the
	 * information that goes missing. There is deliberately no overlap with the
	 * free-core fields; a key rendered by both would be preserved when the
	 * visitor had in fact just unchecked it.
	 *
	 * @return string[]
	 */
	/**
	 * Validate a CSS length for the library-height setting.
	 *
	 * Deliberately a whitelist of `<number><unit>`, not a pass-through: this
	 * value is printed into a style attribute, so anything richer (calc(),
	 * var(), a second declaration) is an injection surface for a setting whose
	 * entire job is "how tall". Unrecognised input yields '' — the library then
	 * grows with its content, which is the safe shape, not a broken one.
	 *
	 * @param mixed $value Raw input.
	 * @return string A valid CSS length, or '' when the input was not one.
	 */
	protected static function sanitize_css_length( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		return preg_match( '/^\d+(\.\d+)?(px|rem|em|vh|%)$/', $value ) ? $value : '';
	}

	public static function pro_keys() {
		return array(
			'ai_ask_enabled',
			'ai_chat_key',
			'ai_chat_model',
			'ai_chat_provider',
			'ai_key',
			'ai_mode',
			'ai_model',
			'ai_provider',
			'ai_redact',
			'approval_gate',
			'block_hotlink',
			'botgate_downloads',
			'search_fuzzy',
			'denied_message',
			'denied_page',
			'seen_markers',
			'search_synonyms',
			'digest_frequency',
			'download_log',
			'enable_feedback',
			'enable_multi_download',
			'esp_api_key',
			'esp_double_optin',
			'esp_list_id',
			'esp_provider',
			'event_secret',
			'event_types',
			'event_webhook',
			'expiry_unpublish',
			'formgate_enabled',
			'formgate_shortcode',
			'ga_events',
			'hide_protected',
			'ip_mode',
			'ip_rules',
			'lead_capture',
			'lead_webhook',
			'log_anonymize_ip',
			'log_retention_days',
			'notify_downloads',
			'notify_email',
			'notify_webhook',
			'ocr_enabled',
			'ocr_endpoint',
			'ocr_key',
			'offload_enabled',
			'pdf_thumbnails',
			'quota_roles',
			'quota_visitor',
			'retention_enabled',
			'subscriptions',
			'terms_required',
			'terms_text',
			'turnstile_secret',
			'turnstile_site_key',
			'verify_downloads',
			'watermark_downloads',
		);
	}

	/**
	 * A "this key is stored" confirmation for a secret password field, so the
	 * (intentionally blank) field doesn't read as "my key didn't save".
	 *
	 * @param bool $has_key Whether a key is currently stored.
	 * @return string HTML (empty when no key).
	 */
	public static function key_saved_note( $has_key ) {
		if ( ! $has_key ) {
			return '';
		}
		return '<p class="description" style="color:#166534;margin-top:4px;font-weight:600;">'
			. esc_html__( '✓ A key is saved. Leave this blank to keep it, or paste a new one to replace it.', 'filedeck' )
			. '</p>';
	}

	/**
	 * A live readiness checklist for "Ask this library": it only works once AI
	 * semantic search, a chat key, and the enable toggle are all in place, so
	 * spell out exactly what is still missing rather than failing silently.
	 *
	 * @return string HTML.
	 */
	public static function ask_status_html() {
		$embeddings = class_exists( 'FileDeck_Embeddings' ) && FileDeck_Embeddings::is_enabled();
		$chat       = class_exists( 'FileDeck_Chat' ) && FileDeck_Chat::is_enabled();
		$enabled    = ! empty( self::get()['ai_ask_enabled'] );
		$live       = class_exists( 'FileDeck_Ask' ) && FileDeck_Ask::is_enabled();

		$tick  = '<span aria-hidden="true" style="color:#16a34a;font-weight:700;">✓</span>';
		$cross = '<span aria-hidden="true" style="color:#dc2626;font-weight:700;">✗</span>';
		$mark  = function ( $ok ) use ( $tick, $cross ) {
			return $ok ? $tick : $cross;
		};

		ob_start();
		if ( $live ) {
			echo '<div class="notice notice-success inline" style="margin:.5em 0;"><p>';
			echo esc_html__( 'Ask this library is live. Add the “Ask this library” block, or the [filedeck_ask] shortcode, to a page.', 'filedeck' );
			echo '</p></div>';
		} else {
			echo '<div class="notice notice-info inline" style="margin:.5em 0;"><p style="margin-bottom:.4em;"><strong>';
			echo esc_html__( 'To go live, Ask this library needs all three of these — save after each change and this list updates:', 'filedeck' );
			echo '</strong></p><ul style="margin:.2em 0 .2em 1.4em;list-style:disc;">';
			printf( '<li>%s %s</li>', wp_kses_post( $mark( $embeddings ) ), esc_html__( 'AI semantic search configured — on the “AI search” tab, set “AI mode” to “Use my own API key” and add an embedding API key.', 'filedeck' ) );
			printf( '<li>%s %s</li>', wp_kses_post( $mark( $chat ) ), esc_html__( 'A chat provider API key added (Chat API key, below).', 'filedeck' ) );
			printf( '<li>%s %s</li>', wp_kses_post( $mark( $enabled ) ), esc_html__( '“Allow the widget on the front end” turned on (above).', 'filedeck' ) );
			echo '</ul></div>';
		}
		return ob_get_clean();
	}

	/**
	 * Arrange the settings tabs into named groups for the nav rail.
	 *
	 * Thirteen tabs in one horizontal row wrapped onto three lines and gave no
	 * clue which of them held the setting you were after. Grouping them is
	 * navigation only — each tab is still its own panel, and exactly one panel
	 * is visible at a time, because the standalone panels (the search and AI
	 * index managers) carry their own <form> and therefore render outside the
	 * options.php form, after the Save button. Stacking a whole group onto one
	 * screen would split any group that mixes the two across it.
	 *
	 * The `filedeck_settings_tabs` filter keeps its slug => label contract, so
	 * this maps slugs to groups separately rather than changing it. A tab this
	 * map doesn't know — a future one, or a third party's — is not dropped: it
	 * falls into a trailing "More" group.
	 *
	 * @param array<string,string> $tabs slug => label, in registration order.
	 * @return array<int,array{title:string,tabs:array<string,string>}>
	 */
	public static function grouped_tabs( $tabs ) {
		$map = array(
			array(
				'title' => __( 'Library', 'filedeck' ),
				'slugs' => array( 'display', 'features', 'publish' ),
			),
			array(
				'title' => __( 'Search', 'filedeck' ),
				'slugs' => array( 'search-index', 'ocr' ),
			),
			array(
				'title' => __( 'AI', 'filedeck' ),
				'slugs' => array( 'ai-search', 'ask', 'ai-index' ),
			),
			array(
				'title' => __( 'Workflow', 'filedeck' ),
				'slugs' => array( 'lifecycle', 'submissions', 'downloads', 'health' ),
			),
			array(
				'title' => __( 'Privacy & data', 'filedeck' ),
				'slugs' => array( 'privacy', 'data' ),
			),
		);

		$groups = array();
		$placed = array();
		foreach ( $map as $group ) {
			$members = array();
			foreach ( $group['slugs'] as $slug ) {
				if ( isset( $tabs[ $slug ] ) ) {
					$members[ $slug ] = $tabs[ $slug ];
					$placed[ $slug ]  = true;
				}
			}
			if ( $members ) {
				$groups[] = array(
					'title' => $group['title'],
					'tabs'  => $members,
				);
			}
		}

		$leftover = array_diff_key( $tabs, $placed );
		if ( $leftover ) {
			$groups[] = array(
				'title' => __( 'More', 'filedeck' ),
				'tabs'  => $leftover,
			);
		}

		return $groups;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = self::get();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'FileDeck Settings', 'filedeck' ); ?></h1>
			<?php settings_errors(); // Re-show the "Settings saved" confirmation (notices hook is stripped on this screen). ?>
			<?php
			$fdk_tabs = array(
				'display'  => __( 'Display', 'filedeck' ),
				'features' => __( 'Features', 'filedeck' ),
			);
			/** Extra tabs (premium build) slot in before Data. */
			$fdk_tabs         = (array) apply_filters( 'filedeck_settings_tabs', $fdk_tabs );
			$fdk_tabs['data'] = __( 'Data', 'filedeck' );
			?>
			<div class="fdk-settings">
				<nav class="fdk-tab-nav" role="tablist" aria-label="<?php esc_attr_e( 'FileDeck settings sections', 'filedeck' ); ?>">
					<?php
					$fdk_first = true;
					foreach ( self::grouped_tabs( $fdk_tabs ) as $fdk_group ) :
						?>
						<div class="fdk-nav-group" role="presentation">
							<?php
							/*
							 * The group heading is visual grouping only, so it is
							 * hidden from assistive tech: keeping the tablist's
							 * children as tabs preserves the ARIA tab pattern, and
							 * the tab names ("Scanned OCR", "AI Index") already say
							 * what they are without it.
							 */
							?>
							<span class="fdk-nav-group-title" aria-hidden="true"><?php echo esc_html( $fdk_group['title'] ); ?></span>
							<?php foreach ( $fdk_group['tabs'] as $fdk_slug => $fdk_label ) : ?>
								<a href="#fdk-panel-<?php echo esc_attr( $fdk_slug ); ?>" class="fdk-nav-tab<?php echo $fdk_first ? ' is-current' : ''; ?>" role="tab" data-fdk-tab="<?php echo esc_attr( $fdk_slug ); ?>" aria-selected="<?php echo $fdk_first ? 'true' : 'false'; ?>"><?php echo esc_html( $fdk_label ); ?></a>
								<?php $fdk_first = false; ?>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
				</nav>

				<?php
				/**
				 * After the settings tab nav. The free build lists the sections
				 * the paid tiers add here; premium modules may use it too.
				 */
				do_action( 'filedeck_settings_nav_after' );
				?>

				<div class="fdk-settings-body">

				<form method="post" action="options.php">
					<?php settings_fields( 'filedeck' ); ?>
					<?php // Marks this as a real settings-form submission, so sanitize() can tell "the user unchecked it" from "this caller never had the field". Programmatic sanitize() calls carry neither marker and are left alone. ?>
					<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[<?php echo esc_attr( self::FORM_MARKER ); ?>]" value="1" />

					<div class="fdk-settings-panel is-active" id="fdk-panel-display" data-fdk-panel="display" role="tabpanel">
				<h2><?php esc_html_e( 'Display', 'filedeck' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fdk-layout"><?php esc_html_e( 'Default layout', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-layout" name="<?php echo esc_attr( self::OPTION ); ?>[layout]">
								<option value="table" <?php selected( $s['layout'], 'table' ); ?>><?php esc_html_e( 'Table', 'filedeck' ); ?></option>
								<option value="grid" <?php selected( $s['layout'], 'grid' ); ?>><?php esc_html_e( 'Grid', 'filedeck' ); ?></option>
								<option value="gallery" <?php selected( $s['layout'], 'gallery' ); ?>><?php esc_html_e( 'Gallery (large thumbnails)', 'filedeck' ); ?></option>
								<option value="folders" <?php selected( $s['layout'], 'folders' ); ?>><?php esc_html_e( 'Folders', 'filedeck' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-columns"><?php esc_html_e( 'Columns', 'filedeck' ); ?></label></th>
						<td>
							<div class="fdk-col-builder" data-input="fdk-columns"></div>
							<input type="text" class="large-text fdk-col-input" id="fdk-columns"
								name="<?php echo esc_attr( self::OPTION ); ?>[columns]"
								value="<?php echo esc_attr( $s['columns'] ); ?>" />
							<p class="description fdk-col-desc">
								<?php esc_html_e( 'Comma-separated: id, image, title, excerpt, content, categories, tags, date, modified, author, size, type, filename, downloads, views, preview, link. Custom fields: cf:field_name. Custom taxonomies: tax:taxonomy_slug.', 'filedeck' ); ?>
								<br /><?php esc_html_e( 'Any name not in this list is ignored, so a typo simply won’t appear as a column.', 'filedeck' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-per-page"><?php esc_html_e( 'Documents per page', 'filedeck' ); ?></label></th>
						<td>
							<input type="number" min="1" max="500" id="fdk-per-page"
								name="<?php echo esc_attr( self::OPTION ); ?>[per_page]"
								value="<?php echo esc_attr( (string) $s['per_page'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Pagination', 'filedeck' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( self::OPTION ); ?>[pagination_mode]">
								<option value="numbers" <?php selected( $s['pagination_mode'], 'numbers' ); ?>><?php esc_html_e( 'Page numbers', 'filedeck' ); ?></option>
								<option value="loadmore" <?php selected( $s['pagination_mode'], 'loadmore' ); ?>><?php esc_html_e( 'Load more button', 'filedeck' ); ?></option>
								<option value="infinite" <?php selected( $s['pagination_mode'], 'infinite' ); ?>><?php esc_html_e( 'Infinite scroll', 'filedeck' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Infinite scroll keeps the “Load more” button as well, so keyboard and screen-reader visitors are never stranded, and pauses for a click after several automatic loads.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Filter position', 'filedeck' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( self::OPTION ); ?>[filter_position]">
								<option value="above" <?php selected( $s['filter_position'], 'above' ); ?>><?php esc_html_e( 'In the bar above the library', 'filedeck' ); ?></option>
								<option value="headings" <?php selected( $s['filter_position'], 'headings' ); ?>><?php esc_html_e( 'Under the column headings', 'filedeck' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Column headings apply to the table layout only — every other layout keeps the bar above, and so do phones, where the table restacks into cards. A filter whose column is not displayed stays in the bar either way.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-library-height"><?php esc_html_e( 'Library height', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-library-height" class="regular-text code"
								name="<?php echo esc_attr( self::OPTION ); ?>[library_height]"
								value="<?php echo esc_attr( $s['library_height'] ); ?>" placeholder="e.g. 600px" />
							<p class="description"><?php esc_html_e( 'Leave empty to grow with the content. Set a CSS length (px, rem, em, vh or %) to fix the height and scroll the documents inside it.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-accent"><?php esc_html_e( 'Accent color', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-accent" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[accent_color]"
								value="<?php echo esc_attr( $s['accent_color'] ); ?>" placeholder="#2271b1" />
							<p class="description"><?php esc_html_e( 'Buttons, links and active states — usually the only colour you need to set for FileDeck to look at home.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-style-preset"><?php esc_html_e( 'Style preset', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-style-preset" name="<?php echo esc_attr( self::OPTION ); ?>[style_preset]">
								<option value="" <?php selected( $s['style_preset'], '' ); ?>><?php esc_html_e( 'Default', 'filedeck' ); ?></option>
								<option value="match-theme" <?php selected( $s['style_preset'], 'match-theme' ); ?>><?php esc_html_e( 'Match my theme (inherit theme colours)', 'filedeck' ); ?></option>
								<option value="minimal" <?php selected( $s['style_preset'], 'minimal' ); ?>><?php esc_html_e( 'Minimal (no card border or shadow)', 'filedeck' ); ?></option>
								<option value="bordered" <?php selected( $s['style_preset'], 'bordered' ); ?>><?php esc_html_e( 'Bordered (stronger lines)', 'filedeck' ); ?></option>
								<option value="compact" <?php selected( $s['style_preset'], 'compact' ); ?>><?php esc_html_e( 'Compact (dense rows)', 'filedeck' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( '“Match my theme” pulls colours from your theme — block themes plus Astra, Kadence, GeneratePress, OceanWP, Blocksy, Neve and more. An inherited colour too faint to read is swapped for your theme’s text colour. Presets only re-point colours — they compose with the accent and scheme.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-color-scheme"><?php esc_html_e( 'Colour scheme', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-color-scheme" name="<?php echo esc_attr( self::OPTION ); ?>[color_scheme]">
								<option value="" <?php selected( $s['color_scheme'], '' ); ?>><?php esc_html_e( 'Light', 'filedeck' ); ?></option>
								<option value="dark" <?php selected( $s['color_scheme'], 'dark' ); ?>><?php esc_html_e( 'Dark', 'filedeck' ); ?></option>
								<option value="auto" <?php selected( $s['color_scheme'], 'auto' ); ?>><?php esc_html_e( 'Auto (follow the visitor’s device)', 'filedeck' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-surface"><?php esc_html_e( 'Surface colour', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-surface" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[surface_color]"
								value="<?php echo esc_attr( $s['surface_color'] ); ?>" placeholder="#ffffff" />
							<p class="description"><?php esc_html_e( 'Card and control background. Leave blank for the theme/scheme default; tints and hairlines derive from it automatically.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-text-color"><?php esc_html_e( 'Text colour', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-text-color" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[text_color]"
								value="<?php echo esc_attr( $s['text_color'] ); ?>" placeholder="#0f172a" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-empty"><?php esc_html_e( '“No documents” message', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-empty" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[empty_message]"
								value="<?php echo esc_attr( $s['empty_message'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-empty-filtered"><?php esc_html_e( '“No search results” message', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-empty-filtered" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[empty_filtered_message]"
								value="<?php echo esc_attr( $s['empty_filtered_message'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Shown when a search or filter matches nothing. Falls back to the message above.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-empty-link-text"><?php esc_html_e( 'Empty-state link', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-empty-link-text" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[empty_link_text]"
								value="<?php echo esc_attr( $s['empty_link_text'] ); ?>"
								placeholder="<?php esc_attr_e( 'Tell us what you were looking for', 'filedeck' ); ?>" />
							<input type="url" id="fdk-empty-link-url" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[empty_link_url]"
								value="<?php echo esc_attr( $s['empty_link_url'] ); ?>"
								placeholder="https://example.com/contact/" />
							<p class="description"><?php esc_html_e( 'Optional link shown after the empty-state message — point a “let us know” message at your contact page. Needs both a label and a URL.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-grid-columns"><?php esc_html_e( 'Grid / gallery columns', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-grid-columns" name="<?php echo esc_attr( self::OPTION ); ?>[grid_columns]">
								<option value="0" <?php selected( $s['grid_columns'], 0 ); ?>><?php esc_html_e( 'Automatic', 'filedeck' ); ?></option>
								<?php foreach ( range( 1, 6 ) as $n ) : ?>
									<option value="<?php echo esc_attr( (string) $n ); ?>" <?php selected( $s['grid_columns'], $n ); ?>><?php echo esc_html( (string) $n ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-title-link"><?php esc_html_e( 'Title links to', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-title-link" name="<?php echo esc_attr( self::OPTION ); ?>[title_link]">
								<option value="single" <?php selected( $s['title_link'], 'single' ); ?>><?php esc_html_e( 'Document page', 'filedeck' ); ?></option>
								<option value="download" <?php selected( $s['title_link'], 'download' ); ?>><?php esc_html_e( 'Direct download', 'filedeck' ); ?></option>
								<option value="none" <?php selected( $s['title_link'], 'none' ); ?>><?php esc_html_e( 'Nothing (plain text)', 'filedeck' ); ?></option>
							</select>
							<select name="<?php echo esc_attr( self::OPTION ); ?>[filename_link]" aria-label="<?php esc_attr_e( 'Filename links to', 'filedeck' ); ?>">
								<option value="none" <?php selected( $s['filename_link'], 'none' ); ?>><?php esc_html_e( 'Filename: plain text', 'filedeck' ); ?></option>
								<option value="download" <?php selected( $s['filename_link'], 'download' ); ?>><?php esc_html_e( 'Filename: direct download', 'filedeck' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-link-style"><?php esc_html_e( 'Download link style', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-link-style" name="<?php echo esc_attr( self::OPTION ); ?>[link_style]">
								<option value="button" <?php selected( $s['link_style'], 'button' ); ?>><?php esc_html_e( 'Button', 'filedeck' ); ?></option>
								<option value="button_icon" <?php selected( $s['link_style'], 'button_icon' ); ?>><?php esc_html_e( 'Button with icon and text', 'filedeck' ); ?></option>
								<option value="button_icon_only" <?php selected( $s['link_style'], 'button_icon_only' ); ?>><?php esc_html_e( 'Button with icon only', 'filedeck' ); ?></option>
								<option value="icon" <?php selected( $s['link_style'], 'icon' ); ?>><?php esc_html_e( 'Icon only', 'filedeck' ); ?></option>
								<option value="icon_text" <?php selected( $s['link_style'], 'icon_text' ); ?>><?php esc_html_e( 'Icon and text link', 'filedeck' ); ?></option>
								<option value="text" <?php selected( $s['link_style'], 'text' ); ?>><?php esc_html_e( 'Text link', 'filedeck' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-dl-text"><?php esc_html_e( 'Download link text', 'filedeck' ); ?></label></th>
						<td>
							<input type="text" id="fdk-dl-text" class="regular-text"
								name="<?php echo esc_attr( self::OPTION ); ?>[dl_text]"
								value="<?php echo esc_attr( $s['dl_text'] ); ?>"
								placeholder="<?php esc_attr_e( 'Download', 'filedeck' ); ?>" />
							<p class="description"><?php esc_html_e( 'Label on the download button/link. Leave blank for “Download”.', 'filedeck' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-sort-by"><?php esc_html_e( 'Sort by', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-sort-by" name="<?php echo esc_attr( self::OPTION ); ?>[sort_by]">
								<option value="title" <?php selected( $s['sort_by'], 'title' ); ?>><?php esc_html_e( 'Title', 'filedeck' ); ?></option>
								<option value="date" <?php selected( $s['sort_by'], 'date' ); ?>><?php esc_html_e( 'Date added', 'filedeck' ); ?></option>
								<option value="modified" <?php selected( $s['sort_by'], 'modified' ); ?>><?php esc_html_e( 'Last modified', 'filedeck' ); ?></option>
								<option value="menu_order" <?php selected( $s['sort_by'], 'menu_order' ); ?>><?php esc_html_e( 'Custom order', 'filedeck' ); ?></option>
							</select>
							<select name="<?php echo esc_attr( self::OPTION ); ?>[sort_order]">
								<option value="asc" <?php selected( $s['sort_order'], 'asc' ); ?>><?php esc_html_e( 'Ascending', 'filedeck' ); ?></option>
								<option value="desc" <?php selected( $s['sort_order'], 'desc' ); ?>><?php esc_html_e( 'Descending', 'filedeck' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
					</div><!-- /fdk-panel-display -->

					<div class="fdk-settings-panel" id="fdk-panel-features" data-fdk-panel="features" role="tabpanel">
				<h2><?php esc_html_e( 'Features', 'filedeck' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Frontend features', 'filedeck' ); ?></th>
						<td>
							<fieldset>
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enable_preview]" value="1" <?php checked( $s['enable_preview'], 1 ); ?> /> <?php echo esc_html( apply_filters( 'filedeck_preview_feature_label', __( 'Document preview lightbox (PDF and images)', 'filedeck' ) ) ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enable_hovercard]" value="1" <?php checked( $s['enable_hovercard'], 1 ); ?> /> <?php esc_html_e( 'Hover preview cards (show a thumbnail + details card when hovering a document)', 'filedeck' ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enable_copy_link]" value="1" <?php checked( $s['enable_copy_link'], 1 ); ?> /> <?php esc_html_e( '“Copy link” button (appears above a library once a search or filter is active, and copies a link to that view)', 'filedeck' ); ?></label><br />
								<?php
								/** Extra feature checkboxes (premium build) render here. */
								do_action( 'filedeck_settings_features_checkboxes', $s );
								?>
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[search_on_click]" value="1" <?php checked( $s['search_on_click'], 1 ); ?> /> <?php esc_html_e( 'Clicking a category in the table filters by it', 'filedeck' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[image_lightbox]" value="1" <?php checked( $s['image_lightbox'], 1 ); ?> /> <?php esc_html_e( 'Open featured images in a lightbox when clicked', 'filedeck' ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[command_palette]" value="1" <?php checked( $s['command_palette'], 1 ); ?> /> <?php esc_html_e( 'Site-wide ⌘K / Ctrl-K quick search overlay', 'filedeck' ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[new_tab]" value="1" <?php checked( $s['new_tab'], 1 ); ?> /> <?php esc_html_e( 'Open downloads in a new tab', 'filedeck' ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[show_page_length]" value="1" <?php checked( $s['show_page_length'], 1 ); ?> /> <?php esc_html_e( 'Show a “documents per page” dropdown above libraries', 'filedeck' ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[show_period_filter]" value="1" <?php checked( $s['show_period_filter'], 1 ); ?> /> <?php esc_html_e( 'Show a “date added” filter (Any time / Past week / month / 3 months / year)', 'filedeck' ); ?></label><br />
								<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[folders_open]" value="1" <?php checked( $s['folders_open'], 1 ); ?> /> <?php esc_html_e( 'Folders layout: folders start open', 'filedeck' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fdk-embed-engine"><?php esc_html_e( 'Document viewer', 'filedeck' ); ?></label></th>
						<td>
							<select id="fdk-embed-engine" name="<?php echo esc_attr( self::OPTION ); ?>[embed_engine]">
								<?php foreach ( self::embed_engine_choices() as $fdk_engine => $fdk_engine_label ) : ?>
									<option value="<?php echo esc_attr( $fdk_engine ); ?>" <?php selected( $s['embed_engine'], $fdk_engine ); ?>><?php echo esc_html( $fdk_engine_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php esc_html_e( 'How previews and inline embeds render PDF and Office documents. External viewers (Microsoft, Google) fetch the file from their own servers, so they need publicly reachable files — protected files never use them. Each embed can override this.', 'filedeck' ); ?>
							</p>
						</td>
					</tr>
					<?php
					/** Extra Features-tab rows (premium build) render here. */
					do_action( 'filedeck_settings_features_rows', $s );
					?>
				</table>
					</div><!-- /fdk-panel-features -->

				<?php
				/** Extra settings panels (premium build) render here. */
				do_action( 'filedeck_settings_panels', $s );
				?>


					<div class="fdk-settings-panel" id="fdk-panel-data" data-fdk-panel="data" role="tabpanel">
				<h2><?php esc_html_e( 'Data', 'filedeck' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'On uninstall', 'filedeck' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[delete_data]" value="1" <?php checked( $s['delete_data'], 1 ); ?> /> <?php esc_html_e( 'Delete all documents, categories, tags, and leads when the plugin is uninstalled', 'filedeck' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default — your documents are kept if you remove the plugin. Uploaded files always stay in the Media Library.', 'filedeck' ); ?></p>
						</td>
					</tr>
				</table>
					</div><!-- /fdk-panel-data -->

					<p class="submit fdk-settings-save"><?php submit_button( '', 'primary', 'submit', false ); ?></p>
				</form>

				<?php
				/**
				 * Standalone panels that carry their own <form> (e.g. index
				 * management) render here — outside the options.php form so their
				 * forms aren't illegally nested, but inside .fdk-settings so the
				 * tab nav and JS still drive them.
				 *
				 * @param array $s Current settings.
				 */
				do_action( 'filedeck_settings_standalone_panels', $s );
				?>
				</div><!-- /fdk-settings-body -->
			</div><!-- /fdk-settings -->

		</div>
		<?php
	}

	/**
	 * Settings-screen CSS (tab chrome), attached via wp_add_inline_style().
	 *
	 * @return string
	 */
	public static function screen_css() {
		return <<<'CSS'
/* No JS: the rail stays hidden and every panel renders in sequence. */
.fdk-settings .fdk-tab-nav { display: none; }
.fdk-settings.fdk-has-tabs .fdk-settings-panel { display: none; }
.fdk-settings.fdk-has-tabs .fdk-settings-panel.is-active { display: block; }
.fdk-settings.fdk-has-tabs .fdk-settings-panel > h2:first-child { margin-top: .4em; }

.fdk-settings.fdk-has-tabs {
	display: grid;
	grid-template-columns: 12.5rem minmax(0, 1fr);
	gap: 2rem;
	align-items: start;
	margin-top: 1.5em;
}

.fdk-settings.fdk-has-tabs .fdk-tab-nav {
	display: block;
	position: sticky;
	top: 46px;
}

.fdk-nav-group + .fdk-nav-group { margin-top: 1.1em; }

.fdk-nav-group-title {
	display: block;
	margin-bottom: .35em;
	padding-left: 10px;
	font-size: 11px;
	font-weight: 600;
	letter-spacing: .05em;
	text-transform: uppercase;
	color: #646970;
}

.fdk-nav-tab {
	display: block;
	padding: 6px 10px;
	border-left: 3px solid transparent;
	border-radius: 0 4px 4px 0;
	color: #2c3338;
	text-decoration: none;
	line-height: 1.4;
}

.fdk-nav-tab:hover,
.fdk-nav-tab:focus {
	background: rgba(0, 0, 0, .04);
	color: #1d2327;
}

.fdk-nav-tab:focus-visible {
	outline: 2px solid var(--fdk-admin-accent, #1e40af);
	outline-offset: -2px;
}

.fdk-nav-tab.is-current {
	background: var(--fdk-blue-50, #eff6ff);
	border-left-color: var(--fdk-admin-accent, #1e40af);
	color: #1d2327;
	font-weight: 600;
}

/* The rail would be taller than most panels; stack below WordPress's own
   mobile-admin breakpoint rather than squeezing two columns. */
@media screen and (max-width: 782px) {
	.fdk-settings.fdk-has-tabs {
		display: block;
	}
	.fdk-settings.fdk-has-tabs .fdk-tab-nav {
		position: static;
		margin-bottom: 1.5em;
	}
}
CSS;
	}

	/**
	 * Settings-screen tab behaviour, attached via wp_add_inline_script().
	 *
	 * @return string
	 */
	public static function screen_js() {
		return <<<'JS'
( function () {
	var root = document.querySelector( '.fdk-settings' );
	if ( ! root ) { return; }
	var tabs   = Array.prototype.slice.call( root.querySelectorAll( '.fdk-tab-nav [data-fdk-tab]' ) );
	var panels = Array.prototype.slice.call( root.querySelectorAll( '.fdk-settings-panel' ) );
	var save   = root.querySelector( '.fdk-settings-save' );
	if ( ! tabs.length ) { return; }
	root.classList.add( 'fdk-has-tabs' );

	function activate( slug, store ) {
		var found = false, standalone = false;
		panels.forEach( function ( p ) {
			var on = p.getAttribute( 'data-fdk-panel' ) === slug;
			p.classList.toggle( 'is-active', on );
			if ( on ) { found = true; standalone = p.hasAttribute( 'data-fdk-standalone' ); }
		} );
		if ( ! found ) { return false; }
		// Standalone panels (index management) have their own forms; the
		// settings "Save Changes" button doesn't apply to them.
		if ( save ) { save.style.display = standalone ? 'none' : ''; }
		tabs.forEach( function ( t ) {
			var on = t.getAttribute( 'data-fdk-tab' ) === slug;
			t.classList.toggle( 'is-current', on );
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );
		if ( store ) {
			try { window.localStorage.setItem( 'fdkSettingsTab', slug ); } catch ( e ) {}
			// Put the open panel in the URL so it can be copied and shared.
			// replaceState, not a location.hash assignment: assigning the hash
			// would jump-scroll the panel under the admin bar. It deliberately
			// does NOT add a history entry — thirteen tab clicks should not cost
			// thirteen presses of Back to leave the page.
			if ( window.history && window.history.replaceState ) {
				try { window.history.replaceState( null, '', '#fdk-panel-' + slug ); } catch ( e ) {}
			}
		}
		return true;
	}

	tabs.forEach( function ( t ) {
		t.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			activate( t.getAttribute( 'data-fdk-tab' ), true );
		} );
	} );

	// A #fdk-panel-x link followed while already on this screen is a
	// same-document navigation: nothing reloads, so without this the URL would
	// change and the panel would not. Other screens link in this way (the AI
	// index notices, for one), and now that switching a tab writes the hash, a
	// pasted or re-followed link has to land on the right panel.
	window.addEventListener( 'hashchange', function () {
		var slug = ( window.location.hash || '' ).replace( '#fdk-panel-', '' );
		if ( slug ) { activate( slug, false ); }
	} );

	// Restore the last-used tab after a save reload, or honor a #hash deep link.
	var initial = ( window.location.hash || '' ).replace( '#fdk-panel-', '' );
	if ( ! initial ) {
		try { initial = window.localStorage.getItem( 'fdkSettingsTab' ) || ''; } catch ( e ) {}
	}
	if ( initial ) { activate( initial, false ); }
} )();
JS;
	}
}
