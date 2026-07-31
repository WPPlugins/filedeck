<?php
/**
 * First-run onboarding wizard (free).
 *
 * A lightweight 3-step setup shown once after activation: welcome, pick a
 * default layout + accent colour, then add the first document. Skippable and
 * dismissed permanently once finished.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Onboarding wizard.
 */
class FileDeck_Onboarding {

	const DONE_OPTION       = 'filedeck_onboarding_done';
	const REDIRECT_TRANSIENT = 'filedeck_activation_redirect';
	const PAGE              = 'filedeck-setup';

	/**
	 * Hook registrations (admin only).
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_dismiss' ) );
		add_action( 'admin_post_filedeck_onboarding_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * A dismissible reminder to finish setup — the one-shot post-activation
	 * redirect is easily missed (and never fires on non-interactive activations),
	 * so this is the reliable way back into the wizard.
	 */
	public static function setup_notice() {
		if ( get_option( self::DONE_OPTION ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Don't nag on the wizard itself.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( false !== strpos( $id, self::PAGE ) ) {
			return;
		}
		// Only where it's relevant — FileDeck screens, the dashboard, and the
		// plugins list — not every admin page (wordpress.org guideline 11).
		if ( 'dashboard' !== $id && 'plugins' !== $id
			&& false === strpos( $id, FileDeck_Post_Type::POST_TYPE )
			&& false === strpos( $id, 'filedeck' ) ) {
			return;
		}
		$start   = admin_url( 'admin.php?page=' . self::PAGE );
		$dismiss = wp_nonce_url( add_query_arg( 'filedeck_dismiss_setup', 1 ), 'filedeck_dismiss_setup' );
		echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'Finish setting up FileDeck', 'filedeck' ) . '</strong> — ';
		esc_html_e( 'pick a layout and add your first document in under a minute.', 'filedeck' );
		echo ' <a class="button button-primary" style="margin-left:.5em" href="' . esc_url( $start ) . '">' . esc_html__( 'Open setup', 'filedeck' ) . '</a>';
		echo ' <a href="' . esc_url( $dismiss ) . '" style="margin-left:.5em">' . esc_html__( 'Dismiss', 'filedeck' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Permanently dismiss the setup reminder.
	 */
	public static function maybe_dismiss() {
		if ( empty( $_GET['filedeck_dismiss_setup'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'filedeck_dismiss_setup' ) ) {
			return;
		}
		update_option( self::DONE_OPTION, 1 );
		wp_safe_redirect( remove_query_arg( array( 'filedeck_dismiss_setup', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Enqueue the color picker on the wizard's layout step.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery(function($){$(".fdk-color-field").wpColorPicker();});' );
		wp_register_style( 'filedeck-onboarding', false, array(), FILEDECK_VERSION );
		wp_enqueue_style( 'filedeck-onboarding' );
		wp_add_inline_style( 'filedeck-onboarding', self::wizard_css() );
	}

	/**
	 * Wizard layout-picker CSS, attached via wp_add_inline_style().
	 *
	 * @return string
	 */
	public static function wizard_css() {
		return <<<'CSS'
.fdk-layout-pick{display:flex;gap:12px;flex-wrap:wrap;margin:.5em 0 0}
.fdk-layout-pick label{cursor:pointer;flex:1;min-width:150px}
.fdk-layout-pick input{position:absolute;opacity:0}
.fdk-layout-card{display:block;border:2px solid #dcdcde;border-radius:8px;padding:10px;text-align:center;transition:border-color .1s}
.fdk-layout-pick input:checked + .fdk-layout-card{border-color:#1e40af;box-shadow:0 0 0 1px #1e40af}
.fdk-layout-pick input:focus + .fdk-layout-card{outline:2px solid #1e40af;outline-offset:1px}
.fdk-thumb{height:54px;display:grid;gap:4px;margin-bottom:8px}
.fdk-thumb i{background:#e2e8f0;border-radius:3px;display:block}
.fdk-thumb--table{grid-template-rows:repeat(4,1fr)}
.fdk-thumb--grid{grid-template-columns:repeat(3,1fr);grid-auto-rows:1fr}
.fdk-thumb--gallery{grid-template-columns:repeat(2,1fr);grid-auto-rows:1fr}
.fdk-thumb--gallery i{background:#cbd5e1}
.fdk-thumb--folders{grid-template-rows:repeat(3,1fr)}
.fdk-thumb--folders i{position:relative}
.fdk-thumb--folders i::before{content:"";position:absolute;left:6px;top:3px;width:10px;height:60%;background:#cbd5e1;border-radius:2px}
.fdk-layout-card span{font-weight:600;color:#1e293b}
CSS;
	}

	/**
	 * Flag a fresh activation so the next admin load opens the wizard.
	 * Called from the activation hook.
	 */
	public static function flag_activation() {
		if ( ! get_option( self::DONE_OPTION ) ) {
			set_transient( self::REDIRECT_TRANSIENT, 1, 60 );
		}
	}

	/**
	 * Register the wizard as a hidden admin page (reachable by URL, not in menu).
	 */
	public static function register_page() {
		add_submenu_page(
			'',
			__( 'FileDeck Setup', 'filedeck' ),
			__( 'FileDeck Setup', 'filedeck' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * One-time redirect into the wizard right after activation.
	 */
	public static function maybe_redirect() {
		if ( ! get_transient( self::REDIRECT_TRANSIENT ) ) {
			return;
		}
		delete_transient( self::REDIRECT_TRANSIENT );

		// Don't hijack bulk/network activations or non-interactive loads.
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || get_option( self::DONE_OPTION ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Save step 2 (layout + accent) and advance.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( 'filedeck_onboarding_save' );

		// Only the two keys this step owns, merged into what is stored. Reading
		// FileDeck_Settings::get() and writing the whole thing back would carry
		// the decrypted provider keys it overlays into the autoloaded option.
		$changes = array();

		$layout = isset( $_POST['layout'] ) ? sanitize_text_field( wp_unslash( $_POST['layout'] ) ) : '';
		if ( in_array( $layout, FileDeck_Render::LAYOUTS, true ) ) {
			$changes['layout'] = $layout;
		}

		$accent                   = isset( $_POST['accent_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['accent_color'] ) ) : '';
		$changes['accent_color'] = (string) $accent;

		FileDeck_Settings::update( $changes );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&step=3' ) );
		exit;
	}

	/**
	 * Mark the wizard finished (called from the URL on the final step / skip).
	 */
	protected static function finish() {
		update_option( self::DONE_OPTION, 1 );
	}

	/**
	 * Render the current step.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$step  = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$s     = FileDeck_Settings::get();
		$cpt   = 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE;
		$docs  = admin_url( $cpt );
		$add   = admin_url( 'post-new.php?post_type=' . FileDeck_Post_Type::POST_TYPE );
		$skip  = wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE . '&step=done' ), 'filedeck_onboarding_done' );

		if ( 'done' === ( isset( $_GET['step'] ) ? sanitize_text_field( wp_unslash( $_GET['step'] ) ) : '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'filedeck_onboarding_done' );
			self::finish();
			wp_safe_redirect( $docs );
			exit;
		}
		?>
		<div class="wrap" style="max-width:640px;">
			<h1><?php esc_html_e( 'Welcome to FileDeck', 'filedeck' ); ?></h1>
			<p class="description" style="margin-bottom:1.5em;">
				<?php
				printf(
					/* translators: %d: current step number */
					esc_html__( 'Step %d of 3', 'filedeck' ),
					absint( min( 3, max( 1, $step ) ) )
				);
				?>
			</p>

			<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:1.5em 2em;">
			<?php if ( 2 === $step ) : ?>

				<h2><?php esc_html_e( 'Choose how your library looks', 'filedeck' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="filedeck_onboarding_save" />
					<?php wp_nonce_field( 'filedeck_onboarding_save' ); ?>
					<p><strong><?php esc_html_e( 'Default layout', 'filedeck' ); ?></strong></p>

					<div class="fdk-layout-pick">
						<?php
						$fdk_thumbs = array(
							'table'   => array( __( 'Table', 'filedeck' ), '<i></i><i></i><i></i><i></i>' ),
							'grid'    => array( __( 'Grid', 'filedeck' ), '<i></i><i></i><i></i><i></i><i></i><i></i>' ),
							'gallery' => array( __( 'Gallery', 'filedeck' ), '<i></i><i></i><i></i><i></i>' ),
							'folders' => array( __( 'Folders', 'filedeck' ), '<i></i><i></i><i></i>' ),
						);
						foreach ( $fdk_thumbs as $val => $meta ) :
							?>
							<label>
								<input type="radio" name="layout" value="<?php echo esc_attr( $val ); ?>" <?php checked( $s['layout'], $val ); ?> />
								<span class="fdk-layout-card">
									<span class="fdk-thumb fdk-thumb--<?php echo esc_attr( $val ); ?>"><?php echo wp_kses( $meta[1], array( 'i' => array() ) ); ?></span>
									<span><?php echo esc_html( $meta[0] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</div>
					<p style="margin-top:1.4em;"><strong><?php esc_html_e( 'Accent color (optional)', 'filedeck' ); ?></strong></p>
					<p>
						<input type="text" name="accent_color" value="<?php echo esc_attr( $s['accent_color'] ); ?>" placeholder="#2271b1" class="fdk-color-field" />
					</p>
					<p style="margin-top:1.5em;">
						<?php submit_button( __( 'Continue', 'filedeck' ), 'primary', 'submit', false ); ?>
						<a class="button-link" style="margin-left:1em;" href="<?php echo esc_url( $skip ); ?>"><?php esc_html_e( 'Skip setup', 'filedeck' ); ?></a>
					</p>
				</form>

			<?php elseif ( 3 === $step ) : ?>

				<h2><?php esc_html_e( 'Add your first document', 'filedeck' ); ?></h2>
				<p><?php esc_html_e( 'You’re all set. Add a document, then drop the Document Library block (or the [filedeck] shortcode) on any page.', 'filedeck' ); ?></p>
				<p style="margin-top:1.5em;">
					<a class="button button-primary button-hero" href="<?php echo esc_url( $add ); ?>"><?php esc_html_e( 'Add a document', 'filedeck' ); ?></a>
					<a class="button button-hero" style="margin-left:0.5em;" href="<?php echo esc_url( $skip ); ?>"><?php esc_html_e( 'Finish', 'filedeck' ); ?></a>
				</p>

				<?php
				// Nothing to look at is the reason people stop here: you cannot
				// judge a document library with no documents in it. One click
				// fills it, and one click empties it again.
				if ( class_exists( 'FileDeck_Sample_Content' ) && ! FileDeck_Sample_Content::is_installed() ) :
					?>
					<hr style="margin:2em 0;" />
					<h3 style="margin-bottom:.3em;"><?php esc_html_e( 'Not ready with your own files?', 'filedeck' ); ?></h3>
					<p style="margin-top:0;"><?php esc_html_e( 'Load a sample library of nine documents in three categories, so you can try search, filters and every layout straight away. You can remove it in one click whenever you like.', 'filedeck' ); ?></p>
					<p>
						<a class="button" href="<?php echo esc_url( FileDeck_Sample_Content::install_url() ); ?>"><?php esc_html_e( 'Load sample library', 'filedeck' ); ?></a>
					</p>
				<?php endif; ?>

			<?php else : ?>

				<h2><?php esc_html_e( 'Your document library is ready', 'filedeck' ); ?></h2>
				<p><?php esc_html_e( 'FileDeck created a “Document Library” page for you automatically. In the next two steps you’ll pick a layout and add your first document — under a minute.', 'filedeck' ); ?></p>
				<p style="margin-top:1.5em;">
					<a class="button button-primary button-hero" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&step=2' ) ); ?>"><?php esc_html_e( 'Get started', 'filedeck' ); ?></a>
					<a class="button-link" style="margin-left:1em;" href="<?php echo esc_url( $skip ); ?>"><?php esc_html_e( 'Skip setup', 'filedeck' ); ?></a>
				</p>

			<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
