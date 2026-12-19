<?php
/**
 * The Library builder screen (free): design a library with a live preview in
 * the site's own theme, then create a page with it or copy the shortcode.
 *
 * The same script (assets/js/filedeck-builder.js) also runs in the library
 * block's modal and on getfiledeck.com/library-builder/; this class supplies
 * its configuration, the preview route and the admin screen around it.
 *
 * The preview is a front-end request, not a REST render: the block editor's
 * REST preview loads none of FileDeck's styles or scripts and shows the
 * editor's own (wider) view of the library. Here the library renders in a
 * minimal document that runs the theme's wp_head()/wp_footer(), so its fonts,
 * colours and global styles apply, and by default as a logged-out visitor.
 * The route is editors-only (edit_posts + a nonce); there is no public render
 * endpoint in the plugin.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Library builder: admin screen, preview route, page creation.
 */
class FileDeck_Library_Builder {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'filedeck-builder';

	/**
	 * Query flag that turns a front-end request into a builder preview.
	 */
	const PREVIEW_PARAM = 'filedeck_builder_preview';

	/**
	 * Nonce action for the preview route.
	 */
	const NONCE = 'filedeck_builder_preview';

	/**
	 * A shortcode to load into the builder, with a report of what did not come
	 * across (a link from getfiledeck.com, or "Edit an existing library").
	 */
	const IMPORT_PARAM = 'fdk_import';

	/**
	 * The builder's own record of the current design, kept in the address bar
	 * so a reload keeps it. Loaded quietly.
	 */
	const SYNC_PARAM = 'fdk_setup';

	/**
	 * Preview flag: these values are the site's whole look, not one library's
	 * changes to it, so a look option left out means its default rather than
	 * what is saved (Documents -> Appearance).
	 */
	const LOOK_PARAM = 'fdk_lb_look';

	/**
	 * Furthest builder stage this site reached, for the opt-in usage ping.
	 */
	const STAGE_OPTION = 'filedeck_builder_stage';

	/**
	 * Stages, in order.
	 */
	const STAGES = array( 'opened', 'imported', 'created' );

	/**
	 * Hook suffix of the admin screen.
	 *
	 * @var string
	 */
	protected static $page_hook = '';

	/**
	 * Hook registrations. Runs on every request: the preview route is a
	 * front-end request.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_preview' ), 0 );
		add_action( 'enqueue_block_assets', array( __CLASS__, 'editor_canvas_style' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
			add_action( 'admin_post_filedeck_builder_create', array( __CLASS__, 'handle_create' ) );
			add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_block_editor' ) );
		}
	}

	/**
	 * Register the builder script and stylesheet everywhere, so the block
	 * editor and a theme page can enqueue them by handle.
	 */
	public static function register_assets() {
		wp_register_script( 'filedeck-builder', FILEDECK_URL . 'assets/js/filedeck-builder.js', array(), FILEDECK_VERSION, true );
		wp_register_style( 'filedeck-builder', FILEDECK_URL . 'assets/css/filedeck-builder.css', array(), FILEDECK_VERSION );
	}

	/**
	 * Admin URL of the builder, optionally loading a shortcode.
	 *
	 * @param string $shortcode Shortcode to load ('' for none).
	 * @return string
	 */
	public static function url( $shortcode = '' ) {
		$url = admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=' . self::SLUG );
		return '' === $shortcode ? $url : add_query_arg( self::IMPORT_PARAM, rawurlencode( $shortcode ), $url );
	}

	/**
	 * Register the submenu.
	 */
	public static function menu() {
		self::$page_hook = (string) add_submenu_page(
			'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE,
			__( 'Library builder', 'filedeck' ),
			__( 'Library builder', 'filedeck' ),
			'edit_posts',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Builder strings, shared by every host.
	 *
	 * @return array<string,string>
	 */
	public static function i18n() {
		return array(
			'previewTitle'      => __( 'Library preview', 'filedeck' ),
			'loading'           => __( 'Updating the preview…', 'filedeck' ),
			'width'             => __( 'Preview width', 'filedeck' ),
			'desktop'           => __( 'Desktop', 'filedeck' ),
			'phone'             => __( 'Phone', 'filedeck' ),
			'previewAs'         => __( 'Preview as', 'filedeck' ),
			'asVisitor'         => __( 'A visitor', 'filedeck' ),
			'asMe'              => __( 'Me', 'filedeck' ),
			'asNote'            => __( '“A visitor” shows the library to someone who is not logged in.', 'filedeck' ),
			'previewLayout'     => __( 'Preview layout', 'filedeck' ),
			'reset'             => __( 'Start again', 'filedeck' ),
			'shortcode'         => __( 'Your shortcode', 'filedeck' ),
			'copy'              => __( 'Copy shortcode', 'filedeck' ),
			'copied'            => __( 'Copied', 'filedeck' ),
			'pro'               => __( 'Pro', 'filedeck' ),
			'needsPro'          => __( 'Available with FileDeck Pro.', 'filedeck' ),
			'pickColour'        => __( 'Pick a colour', 'filedeck' ),
			'hexPlaceholder'    => __( 'e.g. #1e40af', 'filedeck' ),
			'useDefault'        => __( 'Use default', 'filedeck' ),
			'themeColours'      => __( 'Your theme\'s colours', 'filedeck' ),
			'noTerms'           => __( 'None yet. Every document shows.', 'filedeck' ),
			/* translators: %s: column name. */
			'moveUp'            => __( 'Move %s up', 'filedeck' ),
			/* translators: %s: column name. */
			'moveDown'          => __( 'Move %s down', 'filedeck' ),
			/* translators: %s: column name. */
			'remove'            => __( 'Remove %s', 'filedeck' ),
			'addColumn'         => __( 'Add a column…', 'filedeck' ),
			/* translators: %s: the name of a choice, e.g. "Table". */
			'defaultChoice'     => __( '%s (default)', 'filedeck' ),
			'urlPlaceholder'    => __( 'https://', 'filedeck' ),
			'lengthPlaceholder' => __( 'e.g. 600px', 'filedeck' ),
			'idsPlaceholder'    => __( 'e.g. 12, 15', 'filedeck' ),
		);
	}

	/**
	 * The builder script's configuration.
	 *
	 * @param array $args {
	 *     Optional.
	 *     @type array  $values  Initial values (sanitized).
	 *     @type bool   $factory Measure "default" against a fresh install
	 *                           (getfiledeck.com) instead of this site's settings.
	 *     @type array  $preview { url, params, all, as } — see filedeck-builder.js.
	 *     @type string $sync    Query parameter to keep the shortcode in ('' = off).
	 *     @type array  $drop    Query parameters to remove once the builder runs.
	 *     @type array  $omit    Option keys to leave out of the controls (and
	 *                           their terms out of the page).
	 *     @type string $columns 'all', or 'standard' for the built-in columns
	 *                           only (a page about someone else's site).
	 *     @type array  $choices Column choices already worked out.
	 *     @type array  $palette Theme colours to offer as swatches.
	 *     @type bool   $fonts   Offer this site's theme fonts. A host describing
	 *                           someone else's site leaves them out.
	 * }
	 * @return array
	 */
	public static function config( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'values'  => array(),
				'factory' => false,
				'preview' => array(),
				'sync'    => '',
				'drop'    => array(),
				'omit'    => array(),
				'columns' => 'all',
				'choices' => null,
				'palette' => array(),
				'fonts'   => false,
			)
		);

		$schema = array_values(
			array_filter(
				FileDeck_Library_Options::client_schema(),
				static function ( $opt ) use ( $args ) {
					return ! in_array( $opt['key'], (array) $args['omit'], true );
				}
			)
		);
		if ( ! $args['fonts'] ) {
			foreach ( $schema as $n => $opt ) {
				if ( 'font' === $opt['key'] ) {
					$schema[ $n ]['choices'] = array_values(
						array_filter(
							$opt['choices'],
							static function ( $choice ) {
								return 0 !== strpos( $choice[0], 'preset:' );
							}
						)
					);
				}
			}
		}

		// A term list is published only for a picker that is shown.
		$terms = array();
		foreach ( array( 'category' => FileDeck_Post_Type::TAX_CAT, 'tag' => FileDeck_Post_Type::TAX_TAG ) as $key => $taxonomy ) {
			if ( ! in_array( $key, (array) $args['omit'], true ) ) {
				$terms[ $taxonomy ] = FileDeck_Library_Options::term_choices( $taxonomy );
			}
		}
		$columns = is_array( $args['choices'] ) ? $args['choices'] : FileDeck_Settings::column_choices();
		if ( 'standard' === $args['columns'] ) {
			$columns = array_values(
				array_filter(
					$columns,
					static function ( $c ) {
						return 'standard' === $c['group'];
					}
				)
			);
		}

		return array(
			'schema'       => $schema,
			'groups'       => FileDeck_Library_Options::groups(),
			'openGroups'   => array( 'appearance', 'layout' ),
			'palette'      => array_values( (array) $args['palette'] ),
			'baseline'     => FileDeck_Library_Options::baseline( (bool) $args['factory'] ),
			'values'       => (object) $args['values'],
			'columns'      => $columns,
			'columnGroups' => array(
				'standard' => __( 'Standard', 'filedeck' ),
				'taxonomy' => __( 'Taxonomies', 'filedeck' ),
				'custom'   => __( 'Custom fields', 'filedeck' ),
				'other'    => __( 'Other', 'filedeck' ),
			),
			'terms'        => (object) $terms,
			'preview'      => (object) $args['preview'],
			'syncParam'    => (string) $args['sync'],
			'dropParams'   => array_values( (array) $args['drop'] ),
			'i18n'         => self::i18n(),
		);
	}

	/**
	 * Where an editor's preview loads, with its nonce.
	 *
	 * @return array{url:string,params:array,as:bool}
	 */
	public static function editor_preview() {
		// Site-relative, so the frame is always same-origin with the screen
		// that embeds it (the route sends X-Frame-Options: SAMEORIGIN) and the
		// editor's cookies go with it — even where wp-admin is reached on a
		// different host or scheme than home_url().
		return array(
			'url'    => add_query_arg( self::PREVIEW_PARAM, '1', home_url( '/', 'relative' ) ),
			'params' => array( '_fdk_lb' => wp_create_nonce( self::NONCE ) ),
			'as'     => true,
		);
	}

	/**
	 * Load the builder on its screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( '' === self::$page_hook || $hook !== self::$page_hook ) {
			return;
		}
		$loaded = self::loaded_values();
		wp_enqueue_style( 'filedeck-builder' );
		wp_enqueue_script( 'filedeck-builder' );
		wp_localize_script(
			'filedeck-builder',
			'filedeckBuilder',
			self::config(
				array(
					'values'  => $loaded['values'],
					'preview' => self::editor_preview(),
					'sync'    => self::SYNC_PARAM,
					'drop'    => array( self::IMPORT_PARAM ),
					'palette' => FileDeck_Library_Options::theme_palette(),
					'fonts'   => true,
				)
			)
		);
		// The page's own forms follow the design: "Create a page" posts the
		// current shortcode. Attached before the builder mounts, so the first
		// change event (fired while mounting) is not missed.
		wp_add_inline_script(
			'filedeck-builder',
			'document.addEventListener("filedeck-builder:change",function(e){var f=document.querySelectorAll(".fdk-lb-create-shortcode");for(var i=0;i<f.length;i++){f[i].value=e.detail.shortcode;}});',
			'before'
		);
	}

	/**
	 * The block editor: the builder script for the block's modal, with this
	 * site's options and preview route.
	 */
	public static function enqueue_block_editor() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_enqueue_style( 'filedeck-builder' );
		wp_enqueue_script( 'filedeck-builder' );
		// The column list scans post meta for custom-field keys; every editor
		// load would repeat that, so it is kept for a few minutes.
		$choices = get_transient( 'filedeck_builder_columns' );
		if ( ! is_array( $choices ) ) {
			$choices = FileDeck_Settings::column_choices();
			set_transient( 'filedeck_builder_columns', $choices, 10 * MINUTE_IN_SECONDS );
		}
		wp_localize_script(
			'filedeck-builder',
			'filedeckBuilderBlock',
			self::config(
				array(
					'preview' => self::editor_preview(),
					'choices' => $choices,
					'palette' => FileDeck_Library_Options::theme_palette(),
					'fonts'   => true,
				)
			)
		);
	}

	/**
	 * The block editor canvas: FileDeck's stylesheet, so the library block's
	 * preview looks like the library rather than a bare table. The canvas is
	 * an iframe in recent WordPress, which only enqueue_block_assets reaches.
	 */
	public static function editor_canvas_style() {
		if ( ! is_admin() ) {
			return;
		}
		if ( ! wp_style_is( 'filedeck', 'registered' ) ) {
			wp_register_style( 'filedeck', FILEDECK_URL . 'assets/css/filedeck.css', array(), FILEDECK_VERSION );
		}
		wp_enqueue_style( 'filedeck' );
	}

	/**
	 * Values to start the builder with: an explicit import (reported), else
	 * the design kept in the address bar (quiet), else nothing.
	 *
	 * @return array{values:array,skipped:array,status:string} status: '' |
	 *               'imported' | 'not-a-shortcode'.
	 */
	public static function loaded_values() {
		$loaded = array(
			'values'  => array(),
			'skipped' => array(),
			'status'  => '',
		);

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only pre-fill of the builder's controls; nothing is saved from it, and every value goes through FileDeck_Library_Options::sanitize().
		$import = isset( $_GET[ self::IMPORT_PARAM ] ) ? trim( (string) wp_unslash( $_GET[ self::IMPORT_PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$sync   = isset( $_GET[ self::SYNC_PARAM ] ) ? trim( (string) wp_unslash( $_GET[ self::SYNC_PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$text = '' !== $import ? $import : $sync;
		if ( '' === $text ) {
			return $loaded;
		}
		// Accept the attributes alone, too: layout="grid" columns="title,link".
		if ( false === strpos( $text, '[' ) ) {
			$text = '[filedeck ' . $text . ']';
		}
		$atts = FileDeck_Library_Options::parse_shortcode( $text );
		if ( null === $atts ) {
			$loaded['status'] = '' !== $import ? 'not-a-shortcode' : '';
			return $loaded;
		}
		$result            = FileDeck_Library_Options::sanitize( $atts );
		$loaded['values']  = $result['values'];
		$loaded['skipped'] = '' !== $import ? $result['skipped'] : array();
		$loaded['status']  = '' !== $import ? 'imported' : '';
		return $loaded;
	}

	/**
	 * Record how far this site got with the builder (opt-in usage ping only).
	 *
	 * @param string $stage One of self::STAGES.
	 */
	public static function note_stage( $stage ) {
		$now  = array_search( (string) get_option( self::STAGE_OPTION, '' ), self::STAGES, true );
		$next = array_search( $stage, self::STAGES, true );
		if ( false !== $next && ( false === $now || $next > $now ) ) {
			update_option( self::STAGE_OPTION, $stage, false );
		}
	}

	/**
	 * A sentence saying why one imported setting did not come across.
	 *
	 * @param array $item { key, value, reason } from sanitize().
	 * @return string
	 */
	public static function skipped_message( $item ) {
		$schema = FileDeck_Library_Options::schema();
		$name   = isset( $schema[ $item['key'] ] ) ? $schema[ $item['key'] ]['label'] : $item['key'];
		switch ( $item['reason'] ) {
			case 'term':
				/* translators: %s: a category or tag slug. */
				return sprintf( __( 'This site has no category or tag “%s”. Choose your own under “Which documents”.', 'filedeck' ), $item['value'] );
			case 'column':
				/* translators: %s: a column key such as cf:sku. */
				return sprintf( __( 'The column “%s” is not available on this site.', 'filedeck' ), $item['value'] );
			case 'pro':
				/* translators: %s: an option name. */
				return sprintf( __( '“%s” needs FileDeck Pro.', 'filedeck' ), $name );
			case 'never':
				/* translators: %s: a shortcode attribute name. */
				return sprintf( __( '“%s” is not something the builder sets. It is kept out of this design.', 'filedeck' ), $item['key'] );
			case 'unknown':
				/* translators: %s: a shortcode attribute name. */
				return sprintf( __( '“%s” is not a FileDeck library option.', 'filedeck' ), $item['key'] );
		}
		if ( 'clamped' === $item['reason'] ) {
			/* translators: 1: an option name, 2: the value that was given. */
			return sprintf( __( '“%1$s” cannot be %2$s, so it uses the nearest value it allows.', 'filedeck' ), $name, $item['value'] );
		}
		/* translators: 1: an option name, 2: the value that was given. */
		return sprintf( __( '“%2$s” is not a value “%1$s” accepts.', 'filedeck' ), $name, $item['value'] );
	}

	/**
	 * The admin screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'filedeck' ), '', array( 'response' => 403 ) );
		}
		self::note_stage( 'opened' );
		$loaded = self::loaded_values();
		if ( 'imported' === $loaded['status'] ) {
			self::note_stage( 'imported' );
		}
		?>
		<div class="wrap fdk-lb-page">
			<h1><?php esc_html_e( 'Library builder', 'filedeck' ); ?></h1>
			<p class="fdk-lb-intro"><?php esc_html_e( 'Design a library and watch it change on your own site as you go. When it looks right, create a page with it, or copy the shortcode into any page, post, widget or page builder.', 'filedeck' ); ?>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<?php
					printf(
						/* translators: %s: link to the Appearance screen, labelled "Appearance". */
						esc_html__( 'Colours and style set here are for this library alone. To change every library, use %s.', 'filedeck' ),
						'<a href="' . esc_url( FileDeck_Appearance::url() ) . '">' . esc_html__( 'Appearance', 'filedeck' ) . '</a>'
					);
					?>
				<?php endif; ?>
			</p>

			<?php if ( 'not-a-shortcode' === $loaded['status'] ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'That does not look like a [filedeck] shortcode, so nothing was loaded.', 'filedeck' ); ?></p></div>
			<?php elseif ( 'imported' === $loaded['status'] ) : ?>
				<div class="notice notice-<?php echo $loaded['skipped'] ? 'warning' : 'success'; ?>">
					<p><strong><?php esc_html_e( 'Your library design is loaded.', 'filedeck' ); ?></strong>
					<?php if ( $loaded['skipped'] ) : ?>
						<?php esc_html_e( 'These settings did not come across:', 'filedeck' ); ?>
					<?php endif; ?>
					</p>
					<?php if ( $loaded['skipped'] ) : ?>
						<ul class="ul-disc">
							<?php foreach ( $loaded['skipped'] as $fdk_item ) : ?>
								<li><?php echo esc_html( self::skipped_message( $fdk_item ) ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div id="fdk-library-builder" class="fdk-lb-root" data-fdk-builder="filedeckBuilder">
				<noscript><p><?php esc_html_e( 'The library builder needs JavaScript. You can still add a library with the Document Library block or the [filedeck] shortcode.', 'filedeck' ); ?></p></noscript>
			</div>

			<div class="fdk-lb-actions">
				<?php if ( current_user_can( 'edit_pages' ) ) : ?>
					<?php
					// While the starter page waits as a draft for the first
					// document, this design goes onto it: a second page would
					// leave the starter to go live beside it.
					$fdk_starter = self::waiting_starter();
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fdk-lb-create">
						<h2><?php echo esc_html( $fdk_starter ? __( 'Put this library on your library page', 'filedeck' ) : __( 'Create a page with this library', 'filedeck' ) ); ?></h2>
						<input type="hidden" name="action" value="filedeck_builder_create" />
						<?php wp_nonce_field( 'filedeck_builder_create' ); ?>
						<input type="hidden" name="shortcode" class="fdk-lb-create-shortcode" value="<?php echo esc_attr( FileDeck_Library_Options::to_shortcode( $loaded['values'], FileDeck_Library_Options::baseline() ) ); ?>" />
						<?php if ( $fdk_starter ) : ?>
							<input type="hidden" name="starter" value="<?php echo esc_attr( (string) $fdk_starter ); ?>" />
						<?php endif; ?>
						<p>
							<label for="fdk-lb-title"><?php esc_html_e( 'Page title', 'filedeck' ); ?></label><br />
							<input type="text" id="fdk-lb-title" name="title" class="regular-text" value="<?php echo $fdk_starter ? esc_attr( get_the_title( $fdk_starter ) ) : esc_attr__( 'Documents', 'filedeck' ); ?>" />
						</p>
						<p>
							<button type="submit" class="button button-primary"><?php echo esc_html( $fdk_starter ? __( 'Open the page', 'filedeck' ) : __( 'Create the page', 'filedeck' ) ); ?></button>
						</p>
						<?php if ( $fdk_starter ) : ?>
							<p class="description"><?php esc_html_e( 'Your library page is still a draft. It opens in the editor with this design, so you can check it, then publish it when it looks right.', 'filedeck' ); ?></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'It opens in the editor as a draft, so you can check it before you publish.', 'filedeck' ); ?></p>
						<?php endif; ?>
					</form>
				<?php endif; ?>
				<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="fdk-lb-import">
					<h2><?php esc_html_e( 'Change an existing library', 'filedeck' ); ?></h2>
					<input type="hidden" name="post_type" value="<?php echo esc_attr( FileDeck_Post_Type::POST_TYPE ); ?>" />
					<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
					<p>
						<label for="fdk-lb-import"><?php esc_html_e( 'Paste its [filedeck] shortcode', 'filedeck' ); ?></label><br />
						<textarea id="fdk-lb-import" name="<?php echo esc_attr( self::IMPORT_PARAM ); ?>" rows="2" spellcheck="false"></textarea>
					</p>
					<p><button type="submit" class="button"><?php esc_html_e( 'Load it', 'filedeck' ); ?></button></p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * The post content for a new library page: the library block where the
	 * block editor edits pages, the shortcode otherwise.
	 *
	 * @param array     $values Sanitized option values.
	 * @param bool|null $blocks Force block (true) or shortcode (false) content.
	 * @return string
	 */
	public static function page_content( $values, $blocks = null ) {
		if ( null === $blocks ) {
			$blocks = function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( 'page' );
		}
		if ( ! $blocks ) {
			return FileDeck_Library_Options::to_shortcode( $values );
		}
		$attrs = $values ? array( 'atts' => $values ) : array();
		return get_comment_delimited_block_content( 'filedeck/library', $attrs, '' );
	}

	/**
	 * "Create the page": a draft page holding the library, opened in the editor.
	 */
	public static function handle_create() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to create pages.', 'filedeck' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'filedeck_builder_create' );

		$shortcode = isset( $_POST['shortcode'] ) ? (string) wp_unslash( $_POST['shortcode'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed, then every value goes through FileDeck_Library_Options::sanitize().
		$atts      = FileDeck_Library_Options::parse_shortcode( $shortcode );
		$values    = FileDeck_Library_Options::sanitize( null === $atts ? array() : $atts, array( 'check_tier' => false ) )['values'];
		$title     = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $title ) {
			$title = __( 'Documents', 'filedeck' );
		}

		$starter = isset( $_POST['starter'] ) ? absint( wp_unslash( $_POST['starter'] ) ) : 0;
		$page_id = self::create_page( $values, $title, $starter );
		if ( is_wp_error( $page_id ) || ! $page_id ) {
			wp_die( esc_html__( 'The page could not be created. Please try again.', 'filedeck' ) );
		}
		self::note_stage( 'created' );
		wp_safe_redirect( get_edit_post_link( $page_id, 'raw' ) );
		exit;
	}

	/**
	 * The draft page "Create the page" opens. The waiting starter page when the
	 * form offered it and it still waits: the owner has now designed it, so it
	 * is theirs to publish and no longer goes live by itself. Otherwise a new
	 * draft page.
	 *
	 * @param array  $values  Sanitized option values.
	 * @param string $title   Page title.
	 * @param int    $starter The starter page id the form offered, or 0.
	 * @return int|WP_Error Page id.
	 */
	public static function create_page( $values, $title, $starter = 0 ) {
		$starter = (int) $starter;
		if ( $starter && self::waiting_starter() === $starter ) {
			$page_id = wp_update_post(
				array(
					'ID'           => $starter,
					'post_title'   => $title,
					'post_content' => self::page_content( $values ),
				),
				true
			);
			if ( ! is_wp_error( $page_id ) && $page_id ) {
				delete_option( FileDeck_Starter_Page::PENDING_OPTION );
			}
			return $page_id;
		}
		return wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => self::page_content( $values ),
			),
			true
		);
	}

	/**
	 * The starter page, when it still waits untouched as a draft for the first
	 * document and this user may edit it; otherwise 0.
	 *
	 * @return int
	 */
	protected static function waiting_starter() {
		$starter = FileDeck_Starter_Page::pending_page_id();
		if ( ! $starter || ! FileDeck_Starter_Page::is_untouched( $starter ) || FileDeck_Starter_Page::has_builder_layout( $starter ) || ! current_user_can( 'edit_post', $starter ) ) {
			return 0;
		}
		return $starter;
	}

	/**
	 * Serve a builder preview instead of the requested page (template_redirect).
	 */
	public static function maybe_preview() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified right here.
		if ( ! isset( $_GET[ self::PREVIEW_PARAM ] ) ) {
			return;
		}
		$nonce = isset( $_GET['_fdk_lb'] ) ? sanitize_text_field( wp_unslash( $_GET['_fdk_lb'] ) ) : '';
		if ( ! current_user_can( 'edit_posts' ) || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			nocache_headers();
			wp_die( esc_html__( 'This preview has expired. Reload the library builder.', 'filedeck' ), '', array( 'response' => 403 ) );
		}
		$raw   = ( isset( $_GET['fdk_lb'] ) && is_array( $_GET['fdk_lb'] ) ) ? wp_unslash( $_GET['fdk_lb'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value goes through FileDeck_Library_Options::sanitize().
		$as_me = isset( $_GET['fdk_lb_as'] ) && 'me' === sanitize_key( wp_unslash( $_GET['fdk_lb_as'] ) );
		$look  = isset( $_GET[ self::LOOK_PARAM ] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$values = FileDeck_Library_Options::sanitize( $raw, array( 'check_tier' => false ) )['values'];
		self::render_preview( $values, ! $as_me, $look );
		exit;
	}

	/**
	 * Print a preview document: the theme's head and footer around one
	 * library. Callers must have authorised the request and sanitized the
	 * values (getfiledeck.com's public builder page calls this too, behind its
	 * own allow-list).
	 *
	 * @param array $values     Sanitized option values.
	 * @param bool  $as_visitor Render as a logged-out visitor.
	 * @param bool  $whole_look The values are the whole look (see LOOK_PARAM).
	 */
	public static function render_preview( $values, $as_visitor = true, $whole_look = false ) {
		// The preview answers on whatever URL it was asked on, and runs at
		// template_redirect priority 0 — before FileDeck_Access::gate_single()
		// would refuse a restricted document. Left in place, the request's own
		// main query would hand that document to wp_head() and body_class()
		// (title, description, canonical, og: tags). The preview is about the
		// library alone, so the page it renders is about nothing.
		global $wp_query, $wp_the_query, $post;
		$wp_query     = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- deliberately discards the requested page; see above.
		$wp_the_query = $wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$post         = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		status_header( 200 );

		show_admin_bar( false );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_action(
			'wp_enqueue_scripts',
			static function () {
				wp_enqueue_style( 'filedeck' );
				wp_enqueue_script( 'filedeck' );
			},
			20
		);
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Frame-Options: SAMEORIGIN' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		$args = FileDeck_Shortcode::args( $values );
		if ( $whole_look ) {
			$args = array_merge( array_fill_keys( FileDeck_Library_Options::look_keys(), '' ), $args );
		}
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
		<?php wp_head(); ?>
<style>.fdk-lb-preview{box-sizing:border-box;max-width:var(--wp--style--global--wide-size,1200px);margin:0 auto;padding:24px 20px 48px}.fdk-lb-sample-note{margin:0 0 16px;font-size:14px;opacity:.75}</style>
</head>
<body <?php body_class( 'filedeck-builder-preview' ); ?>>
		<?php wp_body_open(); ?>
<main class="fdk-lb-preview">
		<?php
		// Only the library is rendered as the visitor. The page around it stays
		// the editor's, so a site's analytics keep excluding them and a
		// preview never counts as a visit.
		$editor = get_current_user_id();
		if ( $as_visitor ) {
			wp_set_current_user( 0 );
		}
		// A site with no documents yet still has a look to choose. Asked as the
		// viewer, so a site with only the sample library shows it as a visitor
		// too, where the real samples are hidden. Nothing here is saved.
		if ( self::nothing_to_show( $args ) ) {
			$args['stand_ins'] = true;
			echo '<p class="fdk-lb-sample-note">' . esc_html__( 'Sample documents, shown here because your library has none yet. Visitors never see them.', 'filedeck' ) . '</p>';
		}
		echo FileDeck_Render::render( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- library markup, escaped by the renderer.
		if ( $as_visitor ) {
			wp_set_current_user( $editor );
		}
		?>
</main>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
	}

	/**
	 * Whether this library is empty because the site is, not because of what it
	 * was asked for. A library narrowed to a category that has nothing in it
	 * should say so, as the page will.
	 *
	 * @param array $args Display args.
	 * @return bool
	 */
	protected static function nothing_to_show( $args ) {
		foreach ( array( 'category', 'tag', 'include', 'exclude', 'year', 'period' ) as $narrows ) {
			if ( ! empty( $args[ $narrows ] ) ) {
				return false;
			}
		}
		return ! FileDeck_Render::has_documents( $args );
	}
}
