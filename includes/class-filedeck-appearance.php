<?php
/**
 * Documents -> Appearance (free): the look of every library on the site, with
 * a live preview, in one place. The controls and the preview are the library
 * builder's (assets/js/filedeck-builder.js); this class adds what makes it the
 * site's default rather than one library's: it starts from what is saved,
 * measures "default" against a fresh install, and saves.
 *
 * Measured that way the design is the whole look, not a set of changes to the
 * site's settings, so an option back at its default is simply absent. The
 * preview is told so (FileDeck_Library_Builder::LOOK_PARAM): without that, a
 * colour just cleared here would still show, read from the saved settings.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Appearance screen and its save.
 */
class FileDeck_Appearance {

	/**
	 * Admin page slug.
	 */
	const SLUG = 'filedeck-appearance';

	/**
	 * Nonce action, and the admin-post action, for saving.
	 */
	const SAVE = 'filedeck_appearance_save';

	/**
	 * Hook suffix of the admin screen.
	 *
	 * @var string
	 */
	protected static $page_hook = '';

	/**
	 * Hook registrations.
	 */
	public static function init() {
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
			add_action( 'admin_post_' . self::SAVE, array( __CLASS__, 'handle_save' ) );
		}
	}

	/**
	 * Admin URL of the screen.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE . '&page=' . self::SLUG );
	}

	/**
	 * Register the submenu. manage_options, as Settings: this changes every
	 * library on the site.
	 */
	public static function menu() {
		self::$page_hook = (string) add_submenu_page(
			'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE,
			__( 'Appearance', 'filedeck' ),
			__( 'Appearance', 'filedeck' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * What is saved now, as the builder's values.
	 *
	 * @return array<string,string>
	 */
	public static function saved_values() {
		return array_filter(
			FileDeck_Library_Options::stored_look( FileDeck_Settings::get() ),
			'strlen'
		);
	}

	/**
	 * The builder's configuration on this screen.
	 *
	 * @return array
	 */
	public static function config() {
		$keep = FileDeck_Library_Options::look_keys();
		$cfg  = FileDeck_Library_Builder::config(
			array(
				'values'  => self::saved_values(),
				'factory' => true,
				'preview' => self::preview(),
				'omit'    => array_diff( wp_list_pluck( FileDeck_Library_Options::client_schema(), 'key' ), $keep ),
				'choices' => array(),
				'palette' => FileDeck_Library_Options::theme_palette(),
				'fonts'   => true,
			)
		);

		// On a page that is all appearance, one "Appearance" heading says nothing.
		$sections = array(
			'style_preset'  => 'style',
			'color_scheme'  => 'colours',
			'accent_color'  => 'colours',
			'surface_color' => 'colours',
			'text_color'    => 'colours',
			'corners'       => 'shape',
			'spacing'       => 'shape',
			'lines'         => 'shape',
			'shadow'        => 'shape',
			'font'          => 'font',
		);
		foreach ( $cfg['schema'] as $n => $opt ) {
			$cfg['schema'][ $n ]['group'] = $sections[ $opt['key'] ];
		}
		$cfg['groups']        = array(
			'style'   => __( 'Style', 'filedeck' ),
			'colours' => __( 'Colours', 'filedeck' ),
			'shape'   => __( 'Shape and spacing', 'filedeck' ),
			'font'    => __( 'Font', 'filedeck' ),
		);
		$cfg['openGroups']    = array_keys( $cfg['groups'] );
		$cfg['noShortcode']   = true;
		$cfg['i18n']['reset'] = __( 'Back to FileDeck’s defaults', 'filedeck' );
		return $cfg;
	}

	/**
	 * Where this screen's preview loads: the builder's route, shown as a
	 * visitor, in the layout the site uses unless another is picked.
	 *
	 * @return array
	 */
	protected static function preview() {
		$layouts = FileDeck_Library_Options::schema()['layout']['choices'];
		$site    = FileDeck_Settings::get()['layout'];
		$buttons = array();
		foreach ( $layouts as $value => $label ) {
			// "Gallery (large thumbnails)" does not fit a toolbar button.
			$buttons[] = array( (string) $value, 'gallery' === $value ? __( 'Gallery', 'filedeck' ) : $label );
		}

		$preview            = FileDeck_Library_Builder::editor_preview();
		$preview['as']      = false;
		$preview['layouts'] = $buttons;
		$preview['layout']  = isset( $layouts[ $site ] ) ? $site : 'table';
		$preview['params'][ FileDeck_Library_Builder::LOOK_PARAM ] = '1';
		return $preview;
	}

	/**
	 * Load the builder on this screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( '' === self::$page_hook || $hook !== self::$page_hook ) {
			return;
		}
		wp_enqueue_style( 'filedeck-builder' );
		wp_enqueue_script( 'filedeck-builder' );
		wp_localize_script( 'filedeck-builder', 'filedeckAppearance', self::config() );
		// Attached before the builder mounts, so its first change event, the
		// design as saved, is what later ones are compared with.
		wp_add_inline_script( 'filedeck-builder', self::save_js(), 'before' );
	}

	/**
	 * The save bar's behaviour: it holds the current design, and Save wakes up
	 * once there is something to save. Leaving with unsaved changes asks first.
	 *
	 * @return string
	 */
	protected static function save_js() {
		return <<<'JS'
( function () {
	var saved = null, dirty = false, saving = false;
	function bar() {
		return document.querySelector( '.fdk-ap-save' );
	}
	document.addEventListener( 'filedeck-builder:change', function ( e ) {
		var form = bar();
		if ( ! form ) {
			return;
		}
		if ( null === saved ) {
			saved = e.detail.shortcode;
		}
		dirty = e.detail.shortcode !== saved;
		form.querySelector( '[name="shortcode"]' ).value = e.detail.shortcode;
		form.querySelector( 'button' ).disabled = ! dirty;
		form.querySelector( '.fdk-ap-state' ).textContent = dirty ? form.getAttribute( 'data-unsaved' ) : '';
	} );
	document.addEventListener( 'submit', function ( e ) {
		saving = saving || e.target === bar();
	} );
	window.addEventListener( 'beforeunload', function ( e ) {
		if ( dirty && ! saving ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );
} )();
JS;
	}

	/**
	 * The admin screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'filedeck' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a flag that shows a notice.
		$saved = isset( $_GET['fdk_saved'] );
		?>
		<div class="wrap fdk-lb-page fdk-ap-page">
			<h1><?php esc_html_e( 'Appearance', 'filedeck' ); ?></h1>
			<p class="fdk-lb-intro">
				<?php
				printf(
					/* translators: %s: link to the Library builder screen, labelled "Library builder". */
					esc_html__( 'How every library on your site looks, along with document pages, download cards and FileDeck’s forms. One library can still look different: set its style in the %s or in its block.', 'filedeck' ),
					'<a href="' . esc_url( FileDeck_Library_Builder::url() ) . '">' . esc_html__( 'Library builder', 'filedeck' ) . '</a>'
				);
				?>
			</p>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Your site now uses this look.', 'filedeck' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fdk-ap-save" data-unsaved="<?php esc_attr_e( 'You have unsaved changes.', 'filedeck' ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>" />
				<?php wp_nonce_field( self::SAVE ); ?>
				<input type="hidden" name="shortcode" value="" />
				<button type="submit" class="button button-primary" disabled><?php esc_html_e( 'Save changes', 'filedeck' ); ?></button>
				<span class="fdk-ap-state" role="status"></span>
			</form>

			<div id="fdk-appearance" class="fdk-lb-root" data-fdk-builder="filedeckAppearance">
				<noscript><p><?php esc_html_e( 'This screen needs JavaScript. Each library can still set its look with [filedeck] shortcode attributes.', 'filedeck' ); ?></p></noscript>
			</div>
		</div>
		<?php
	}

	/**
	 * "Save changes": the design becomes the site's look. Whatever the design
	 * leaves out goes back to its default.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this.', 'filedeck' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE );

		$shortcode = isset( $_POST['shortcode'] ) ? (string) wp_unslash( $_POST['shortcode'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed, then every value goes through FileDeck_Library_Options::stored_look().
		$atts      = FileDeck_Library_Options::parse_shortcode( $shortcode );
		// Not a design at all (an edited page, a truncated post): keep what is
		// saved, rather than reading "no values" as "reset everything".
		if ( null !== $atts ) {
			FileDeck_Settings::update_validated( FileDeck_Library_Options::stored_look( $atts ) );
		}

		wp_safe_redirect( add_query_arg( 'fdk_saved', '1', self::url() ) );
		exit;
	}
}
