<?php
/**
 * First-run onboarding wizard (free).
 *
 * A lightweight 3-step setup shown once after activation: welcome, pick a
 * default layout + accent colour, then get documents in — one-click migration
 * when another document plugin's data is detected (Pro builds), the
 * drag-and-drop uploader, a single document, or the sample library. Step 2
 * also asks about previews, the activity log (Pro) and automatic updates; Pro
 * and AI sites end with a link to "Set up your plan" (FileDeck_Pro_Setup). On
 * the free build the Freemius opt-in is asked when setup is left, not first.
 * Skippable and dismissed permanently once finished; every exit records an
 * outcome so the weekly telemetry ping can report whether the wizard converts.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Onboarding wizard.
 */
class FileDeck_Onboarding {

	const DONE_OPTION       = 'filedeck_onboarding_done';
	const OUTCOME_OPTION    = 'filedeck_onboarding_outcome';
	const STARTED_OPTION    = 'filedeck_onboarding_started';
	const REDIRECT_TRANSIENT = 'filedeck_activation_redirect';
	const PAGE              = 'filedeck-setup';

	/**
	 * Transient prefix (plus the user id): where setup's exit was heading when
	 * it stopped at the opt-in question, so answering it carries on there.
	 */
	const AFTER_OPT_IN = 'filedeck_after_opt_in_';

	/**
	 * User meta: the "Get your library live" checklist was hidden.
	 */
	const CHECKLIST_HIDDEN = 'filedeck_checklist_hidden';

	/**
	 * User meta: the library page was opened from the checklist.
	 */
	const CHECKLIST_VIEWED = 'filedeck_checklist_viewed';

	/**
	 * User meta: every step was done once; the list never needs working out
	 * again for that person.
	 */
	const CHECKLIST_DONE = 'filedeck_checklist_done';

	/**
	 * Only sites installed this recently get the checklist: an established
	 * library would read "2 of 3 done" on every visit after an update.
	 */
	const CHECKLIST_WINDOW = 30 * DAY_IN_SECONDS;

	/**
	 * Per-request answer to checklist_showing().
	 *
	 * @var bool|null
	 */
	protected static $checklist_showing = null;

	/**
	 * Per-request checklist_steps().
	 *
	 * @var array[]|null
	 */
	protected static $checklist_steps = null;

	/**
	 * Hook registrations (admin only).
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'current_screen', array( __CLASS__, 'title_opt_in_screen' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_dismiss' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_finish' ) );
		add_action( 'admin_post_filedeck_onboarding_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'checklist_notice' ), 5 );
		add_action( 'admin_post_filedeck_checklist_view', array( __CLASS__, 'handle_checklist_view' ) );
		add_action( 'admin_post_filedeck_checklist_hide', array( __CLASS__, 'handle_checklist_hide' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );

		// The wizard follows the Freemius opt-in instead of racing it: whichever
		// way the admin answers — Allow, Skip, or Allow pending an email
		// confirmation — the SDK's next page is the wizard while setup is
		// unfinished. See maybe_redirect() for the race this replaces.
		if ( function_exists( 'filedeck_fs' ) ) {
			foreach ( array( 'after_connect_url', 'after_skip_url', 'after_pending_connect_url' ) as $fdk_filter ) {
				filedeck_fs()->add_filter( $fdk_filter, array( __CLASS__, 'after_opt_in_url' ) );
			}
			filedeck_fs()->add_filter( 'redirect_on_activation', array( __CLASS__, 'sdk_redirect_on_activation' ) );
			filedeck_fs()->add_filter( 'connect-header', array( __CLASS__, 'opt_in_header' ) );
			filedeck_fs()->add_filter( 'connect_message', array( __CLASS__, 'opt_in_message' ) );
			filedeck_fs()->add_filter( 'connect-message_on-premium', array( __CLASS__, 'licence_message' ) );
			// Priority 1: ahead of the SDK's own admin_init, which builds the
			// "one step away" notice from these strings; after init, so the
			// strings are translated.
			add_action( 'admin_init', array( __CLASS__, 'override_sdk_notice' ), 1 );
		}
	}

	/**
	 * The opt-in's heading. It now comes at the end of setup, so it says what
	 * is being asked rather than the SDK's generic "Never miss an important
	 * update".
	 *
	 * @return string
	 */
	public static function opt_in_header() {
		return '<h2 style="text-align:center">' . esc_html__( 'One question before you carry on', 'filedeck' ) . '</h2>';
	}

	/**
	 * The opt-in's message: what FileDeck is, what each answer does, and that
	 * Skip loses nothing.
	 *
	 * @return string
	 */
	public static function opt_in_message() {
		return esc_html__( 'Would you like emails from the FileDeck team about security and feature updates, how-tos and the occasional offer? Allow & Continue also shares your name, email address and basic information about this site (its address, WordPress and PHP versions, and the plugins it runs), which shows us what to fix first.', 'filedeck' )
			. '<br><br>' . esc_html__( 'Skip shares nothing, and FileDeck works the same either way.', 'filedeck' );
	}

	/**
	 * The paid build's licence screen: thanks, and where the key is.
	 *
	 * @return string
	 */
	public static function licence_message() {
		return esc_html__( 'Thank you for buying FileDeck. To switch your plan on for this site, paste the licence key from your purchase email. It comes from Freemius, who run our checkout and billing.', 'filedeck' );
	}

	/**
	 * The SDK's reminder notice while its question is open. Its own words,
	 * "You are just one step away - Complete activation now", read as if
	 * FileDeck did not work yet, and on the paid build never say "licence key".
	 */
	public static function override_sdk_notice() {
		if ( ! function_exists( 'filedeck_fs' ) || ! function_exists( 'fs_override_i18n' ) ) {
			return;
		}
		if ( filedeck_fs()->is_premium() ) {
			$texts = array(
				/* translators: %s: a link, "Enter your licence key" */
				'you-are-step-away' => __( 'Your FileDeck plan is not switched on yet: %s', 'filedeck' ),
				'activate-x-now'    => __( 'Enter your licence key', 'filedeck' ),
			);
		} else {
			$texts = array(
				/* translators: %s: a link, "Answer it" */
				'you-are-step-away' => __( 'FileDeck has one question for you: %s', 'filedeck' ),
				'activate-x-now'    => __( 'Answer it', 'filedeck' ),
			);
		}
		fs_override_i18n( $texts, 'filedeck' );
	}

	/**
	 * Value before consent (Joe, 25 Oct 2026): on the free build, activation
	 * opens setup, not the SDK's opt-in. The question is asked when the admin
	 * leaves setup (maybe_finish()), once FileDeck has shown what it does.
	 *
	 * The paid build keeps the SDK's first screen, the licence key: the buyer
	 * has paid, and the key is what switches the rest on.
	 *
	 * @param bool $redirect The SDK's own answer.
	 * @return bool
	 */
	public static function sdk_redirect_on_activation( $redirect ) {
		if ( get_option( self::DONE_OPTION ) || ! function_exists( 'filedeck_fs' ) || filedeck_fs()->is_premium() ) {
			return $redirect;
		}
		// A network activation keeps the SDK's flow: its question is asked at
		// network level, which the per-site wizard cannot stand in for.
		if ( is_network_admin() || filedeck_fs()->is_network_active() ) {
			return $redirect;
		}
		return false;
	}

	/**
	 * Whether the free build's opt-in question is still open: neither allowed,
	 * skipped, nor waiting on an email confirmation.
	 *
	 * @return bool
	 */
	protected static function opt_in_open() {
		if ( ! function_exists( 'filedeck_fs' ) ) {
			return false;
		}
		$fs = filedeck_fs();
		// Not on a network activation: there the SDK's activation address is the
		// network admin, a dead end for a site administrator leaving setup.
		return ! $fs->is_premium() && ! $fs->is_network_active() && $fs->is_activation_mode()
			&& ! $fs->is_registered() && ! $fs->is_anonymous() && ! $fs->is_pending_activation();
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
		// The Documents list has the checklist, which covers the same ground.
		if ( self::checklist_showing() ) {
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
		esc_html_e( 'pick a layout and add your first documents in under a minute.', 'filedeck' );
		echo ' <a class="button button-primary" style="margin-left:.5em" href="' . esc_url( $start ) . '">' . esc_html__( 'Open setup', 'filedeck' ) . '</a>';
		echo ' <a href="' . esc_url( $dismiss ) . '" style="margin-left:.5em">' . esc_html__( 'Dismiss', 'filedeck' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Whether the site has published a document of its own (not the sample
	 * library): 1 or 0.
	 *
	 * @param bool  $categorised Only one in a category.
	 * @param int[] $among       Limit to these ids (tests).
	 * @return int
	 */
	protected static function own_documents( $categorised = false, $among = array() ) {
		$args = array(
			'post_type'      => FileDeck_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			// Is there one, not how many: no found-rows count over the library.
			'no_found_rows'  => true,
			'orderby'        => 'none',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one capped count on one admin screen.
				array(
					'key'     => FileDeck_Sample_Content::MARKER,
					'compare' => 'NOT EXISTS',
				),
			),
		);
		if ( $categorised ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- as above.
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'operator' => 'EXISTS',
				),
			);
		}
		if ( $among ) {
			$args['post__in'] = array_map( 'intval', (array) $among );
		}
		$query = new WP_Query( $args );
		return count( $query->posts );
	}

	/**
	 * The "Get your library live" steps, each ticked from the site's real
	 * state: own documents added, the library page opened, documents in a
	 * category. Actions: label, URL, primary.
	 *
	 * @return array[]
	 */
	public static function checklist_steps() {
		if ( null !== self::$checklist_steps ) {
			return self::$checklist_steps;
		}
		$cpt     = 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE;
		$library = FileDeck_Starter_Page::library_url();

		$add = array(
			array( __( 'Upload files', 'filedeck' ), admin_url( $cpt . '&page=' . FileDeck_Upload::SLUG ), true ),
			array( __( 'Add one document', 'filedeck' ), admin_url( 'post-new.php?post_type=' . FileDeck_Post_Type::POST_TYPE ), false ),
		);
		if ( ! FileDeck_Sample_Content::is_installed() ) {
			$add[] = array( __( 'Load sample library', 'filedeck' ), FileDeck_Sample_Content::install_url(), false );
		}

		// Both go through handle_checklist_view(), which ticks the step: a site
		// with no published library page goes to the builder instead (which,
		// while the starter page waits for documents, fills that page rather
		// than making a second), and its step must not wait on a page that may
		// never be published.
		$view = array(
			'' !== $library ? __( 'View your library page', 'filedeck' ) : __( 'Design your library page', 'filedeck' ),
			wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_checklist_view' ), 'filedeck_checklist_view' ),
			true,
		);

		self::$checklist_steps = array(
			array(
				'key'     => 'add',
				'title'   => __( 'Add your documents', 'filedeck' ),
				'done'    => self::own_documents() > 0,
				'actions' => $add,
			),
			array(
				'key'     => 'view',
				'title'   => __( 'See your library page', 'filedeck' ),
				'done'    => (bool) get_user_option( self::CHECKLIST_VIEWED ),
				'actions' => array( $view ),
			),
			array(
				'key'     => 'organise',
				'title'   => __( 'Sort them into categories', 'filedeck' ),
				'done'    => self::own_documents( true ) > 0,
				'actions' => array(
					array( __( 'Add categories', 'filedeck' ), admin_url( 'edit-tags.php?taxonomy=' . FileDeck_Post_Type::TAX_CAT . '&post_type=' . FileDeck_Post_Type::POST_TYPE ), false ),
				),
			),
		);
		return self::$checklist_steps;
	}

	/**
	 * Whether the checklist is on screen for this request: the Documents
	 * list, someone who can upload, not hidden, not finished. The notices it
	 * stands in for ask this before printing.
	 *
	 * @return bool
	 */
	public static function checklist_showing() {
		if ( null !== self::$checklist_showing ) {
			return self::$checklist_showing;
		}
		self::$checklist_showing = false;
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// manage_options: two of its buttons (the sample library, categories)
		// refuse anyone less. Authors and Editors keep the plain empty state.
		if ( ! $screen || 'edit-' . FileDeck_Post_Type::POST_TYPE !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		// User options, not user meta: per site on a multisite network.
		if ( get_user_option( self::CHECKLIST_HIDDEN ) || get_user_option( self::CHECKLIST_DONE ) ) {
			return false;
		}
		$installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );
		if ( ! $installed || $installed < time() - self::CHECKLIST_WINDOW ) {
			return false;
		}
		foreach ( self::checklist_steps() as $step ) {
			if ( ! $step['done'] ) {
				self::$checklist_showing = true;
				break;
			}
		}
		if ( ! self::$checklist_showing ) {
			update_user_option( get_current_user_id(), self::CHECKLIST_DONE, 1 );
		}
		return self::$checklist_showing;
	}

	/**
	 * "Get your library live": one card in place of the four notices a new
	 * site's Documents list used to stack (25 Oct 2026 walkthrough).
	 */
	public static function checklist_notice() {
		if ( ! self::checklist_showing() ) {
			return;
		}
		$steps = self::checklist_steps();
		$done  = count( array_filter( wp_list_pluck( $steps, 'done' ) ) );
		$hide  = wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_checklist_hide' ), 'filedeck_checklist_hide' );
		?>
		<div class="notice notice-info fdk-checklist">
			<style>
				.fdk-checklist{padding:.9em 1.2em 1em}
				.fdk-checklist h2{margin:.2em 0 .6em;font-size:1.15em}
				.fdk-checklist h2 span{font-weight:400;color:#50575e;margin-left:.4em;font-size:.85em}
				.fdk-checklist ol{list-style:none;margin:0;padding:0}
				.fdk-checklist li{display:flex;flex-wrap:wrap;align-items:center;gap:.5em .8em;margin:0 0 .7em}
				.fdk-checklist .fdk-cl-mark{display:inline-flex;align-items:center;justify-content:center;width:1.6em;height:1.6em;border-radius:50%;border:1px solid #8c8f94;font-size:12px;font-weight:600}
				.fdk-checklist li.is-done .fdk-cl-mark{background:#1e40af;border-color:#1e40af;color:#fff}
				.fdk-checklist li.is-done strong{color:#50575e;text-decoration:line-through}
				.fdk-checklist .fdk-cl-title{min-width:12em}
			</style>
			<h2><?php esc_html_e( 'Get your library live', 'filedeck' ); ?><span>
			<?php
			/* translators: 1: steps done, 2: steps in all */
			echo esc_html( sprintf( __( '%1$d of %2$d done', 'filedeck' ), $done, count( $steps ) ) );
			?>
			</span></h2>
			<ol>
				<?php foreach ( $steps as $i => $step ) : ?>
					<li class="<?php echo $step['done'] ? 'is-done' : ''; ?>" data-fdk-step="<?php echo esc_attr( $step['key'] ); ?>">
						<span class="fdk-cl-mark" aria-hidden="true"><?php echo $step['done'] ? '✓' : esc_html( (string) ( $i + 1 ) ); ?></span>
						<strong class="fdk-cl-title"><?php echo esc_html( $step['title'] ); ?></strong>
						<?php if ( $step['done'] ) : ?>
							<span class="screen-reader-text"><?php esc_html_e( 'Done', 'filedeck' ); ?></span>
						<?php else : ?>
							<?php foreach ( $step['actions'] as $action ) : ?>
								<a class="button<?php echo $action[2] ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $action[1] ); ?>"><?php echo esc_html( $action[0] ); ?></a>
							<?php endforeach; ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php if ( class_exists( 'FileDeck_Pro_Setup' ) && class_exists( 'FileDeck_License' ) && FileDeck_License::is_pro() ) : ?>
				<p><?php esc_html_e( 'Your plan includes more', 'filedeck' ); ?>: <a href="<?php echo esc_url( FileDeck_Pro_Setup::url() ); ?>"><?php esc_html_e( 'Set up your plan', 'filedeck' ); ?> →</a></p>
			<?php endif; ?>
			<?php if ( class_exists( 'FileDeck_Health' ) && class_exists( 'FileDeck_License' ) && FileDeck_License::is_pro() ) : ?>
				<p><?php esc_html_e( 'Is everything working?', 'filedeck' ); ?> <a href="<?php echo esc_url( FileDeck_Health::url() ); ?>"><?php esc_html_e( 'Check Library Health', 'filedeck' ); ?> →</a></p>
			<?php endif; ?>
			<p style="margin-bottom:0;"><a href="<?php echo esc_url( $hide ); ?>"><?php esc_html_e( 'Hide this list', 'filedeck' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * admin-post: open the library page from the checklist, ticking its step.
	 */
	public static function handle_checklist_view() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( 'filedeck_checklist_view' );
		update_user_option( get_current_user_id(), self::CHECKLIST_VIEWED, 1 );
		$library = FileDeck_Starter_Page::library_url();
		if ( '' === $library ) {
			$library = class_exists( 'FileDeck_Library_Builder' ) ? FileDeck_Library_Builder::url() : admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE );
		}
		wp_safe_redirect( $library );
		exit;
	}

	/**
	 * admin-post: hide the checklist for this person.
	 */
	public static function handle_checklist_hide() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( 'filedeck_checklist_hide' );
		update_user_option( get_current_user_id(), self::CHECKLIST_HIDDEN, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE ) );
		exit;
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
		self::mark_done( 'dismissed' );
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
		$palette = wp_list_pluck( FileDeck_Library_Options::theme_palette(), 'hex' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery(function($){$(".fdk-color-field").wpColorPicker({palettes:' . wp_json_encode( $palette ? $palette : true ) . '});});' );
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
.fdk-setup-card{background:#f6f7f7;border:1px solid #dcdcde;border-left:4px solid #1e40af;border-radius:4px;padding:1em 1.2em;margin:1em 0 1.4em}
.fdk-setup-card h3{margin-top:0}
body div.fs-notice[data-slug="filedeck"]{display:none!important}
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
		$hook = add_submenu_page(
			'',
			__( 'FileDeck Setup', 'filedeck' ),
			__( 'FileDeck Setup', 'filedeck' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'set_page_title' ) );
		}
	}

	/**
	 * Give the hidden wizard page its document title.
	 *
	 * WordPress looks an admin page's title up in the menu that holds it, and a
	 * hidden page is in none — so the browser tab read "‹ Site — WordPress", and
	 * admin-header.php logged a strip_tags() deprecation on every load.
	 */
	public static function set_page_title() {
		global $title;
		$title = __( 'FileDeck Setup', 'filedeck' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin-header.php reads a hidden page's title from this global, and nothing else sets it.
	}

	/**
	 * Give the Freemius opt-in screen a document title.
	 *
	 * The SDK swaps FileDeck's page for its own while the question is open, and
	 * that page has no menu title — the same blank tab and strip_tags( null )
	 * deprecation set_page_title() fixes for the hidden wizard.
	 */
	public static function title_opt_in_screen() {
		global $title;
		if ( empty( $title ) && self::is_opt_in_screen() ) {
			$title = __( 'FileDeck', 'filedeck' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin-header.php reads the page title from this global, and the SDK's screen sets none.
		}
	}

	/**
	 * One-time redirect into the wizard right after activation.
	 *
	 * Except on the Freemius opt-in screen. On a fresh install the SDK redirects
	 * there first, and this used to fire on that very page — bouncing the admin
	 * into the wizard before the question rendered, so it went unanswered and
	 * the site stayed in the SDK's activation mode. The opt-in now stays on
	 * screen, and after_opt_in_url() opens the wizard once it is answered.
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
		if ( self::is_opt_in_screen() ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Whether this request is the Freemius opt-in screen with the question still
	 * open (neither allowed nor skipped).
	 *
	 * @return bool
	 */
	public static function is_opt_in_screen() {
		if ( ! function_exists( 'filedeck_fs' ) ) {
			return false;
		}
		$fs = filedeck_fs();
		return $fs->is_activation_mode() && $fs->is_activation_page();
	}

	/**
	 * Where the SDK sends the admin once the opt-in is answered: the wizard while
	 * setup is unfinished, otherwise wherever the SDK was already going.
	 *
	 * @param string $url The SDK's own destination.
	 * @return string
	 */
	public static function after_opt_in_url( $url ) {
		if ( is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return $url;
		}
		// Setup stopped at the question on its way out: carry on to where it was
		// going. Only once answered (the same rule as below), or rendering the
		// opt-in would rewrite its own return address.
		$next = get_transient( self::AFTER_OPT_IN . get_current_user_id() );
		if ( is_string( $next ) && '' !== $next && ! self::opt_in_open() ) {
			delete_transient( self::AFTER_OPT_IN . get_current_user_id() );
			return $next;
		}
		if ( get_option( self::DONE_OPTION ) ) {
			return $url;
		}
		// Only once the answer is on record. The SDK also runs this filter while
		// RENDERING the opt-in, to build the address Freemius sends the admin back
		// to after "Allow & Continue" — and it only completes the connection when
		// that return lands on the opt-in page itself. Every answer path (Skip,
		// Allow, Allow pending an email confirmation, a licence activation) records
		// its state before it runs this filter again.
		if ( function_exists( 'filedeck_fs' ) ) {
			$fs = filedeck_fs();
			if ( ! $fs->is_registered() && ! $fs->is_anonymous() && ! $fs->is_pending_activation() ) {
				return $url;
			}
		}
		return admin_url( 'admin.php?page=' . self::PAGE );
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

		// Unticked boxes send nothing, so each question's own marker says it was
		// asked: a missing value then means "no", not "not on this form".
		if ( isset( $_POST['fdk_asked_preview'] ) ) {
			$changes['enable_preview'] = empty( $_POST['enable_preview'] ) ? 0 : 1;
		}
		if ( isset( $_POST['fdk_asked_log'] ) && self::asks_about_log() ) {
			$changes['download_log'] = empty( $_POST['download_log'] ) ? 0 : 1;
		}

		FileDeck_Settings::update( $changes );

		if ( ! empty( $_POST['auto_update'] ) && FileDeck_Update_Nudge::can_offer_auto_updates() ) {
			FileDeck_Update_Nudge::enable_auto_updates();
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&step=3' ) );
		exit;
	}

	/**
	 * Whether step 2 asks about the activity log: a Pro choice, and one that
	 * records visitors' activity, so it is asked rather than switched on.
	 *
	 * @return bool
	 */
	protected static function asks_about_log() {
		return class_exists( 'FileDeck_Log' ) && class_exists( 'FileDeck_License' ) && FileDeck_License::is_pro();
	}

	/**
	 * Mark the wizard finished, recording how it ended.
	 *
	 * 'completed' always wins; the weaker outcomes ('skipped', 'dismissed')
	 * only fill an empty slot — so someone who skips and later comes back
	 * through the reminder and finishes counts as completed.
	 *
	 * @param string $outcome One of 'completed', 'skipped', 'dismissed'.
	 */
	public static function mark_done( $outcome = 'completed' ) {
		update_option( self::DONE_OPTION, 1 );
		if ( 'completed' === $outcome || ! get_option( self::OUTCOME_OPTION ) ) {
			update_option( self::OUTCOME_OPTION, $outcome, false );
		}
	}

	/**
	 * The wizard exit URL: marks the wizard done with an outcome, then sends
	 * the user on to $next (see the whitelist in render()).
	 *
	 * @param string $outcome 'completed' or 'skipped'.
	 * @param string $next    Destination key: 'library', 'upload', 'add' or 'builder'
	 *                        (anything else falls back to the documents list).
	 * @return string
	 */
	protected static function done_url( $outcome, $next ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'page'    => self::PAGE,
					'step'    => 'done',
					'outcome' => $outcome,
					'next'    => $next,
				),
				admin_url( 'admin.php' )
			),
			'filedeck_onboarding_done'
		);
	}

	/**
	 * Where "view your library" goes: the live library page, or the starter
	 * page's preview while it waits as a draft for the first document. '' when
	 * there is neither.
	 *
	 * @return string
	 */
	protected static function library_url() {
		return FileDeck_Starter_Page::view_url();
	}

	/**
	 * Other document plugins with importable data on this site, from the Pro
	 * one-click importer adapters. Empty in the free build (the adapter classes
	 * are stripped) and when nothing is detected.
	 *
	 * @return array<int,array{label:string,count:int}>
	 */
	public static function detected_sources() {
		if ( ! class_exists( 'FileDeck_Importers' ) ) {
			return array();
		}
		$found = array();
		foreach ( FileDeck_Importers::sources() as $key => $source ) {
			// The server-folder importer is a standing tool, not a sign the
			// site is switching from another plugin.
			if ( 'server-folder' === $key ) {
				continue;
			}
			if ( ! $source->is_available() ) {
				continue;
			}
			$count = (int) $source->count();
			if ( $count > 0 ) {
				$found[] = array(
					'label' => $source->label(),
					'count' => $count,
				);
			}
		}
		return $found;
	}

	/**
	 * Finish the wizard from a nonce-carrying exit link (admin_init, so the
	 * redirect fires before any admin output — inside render() the headers are
	 * already sent and wp_safe_redirect() cannot work).
	 */
	public static function maybe_finish() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::PAGE !== $page || 'done' !== $step ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'filedeck_onboarding_done' );

		$outcome = ( isset( $_GET['outcome'] ) && 'skipped' === sanitize_key( wp_unslash( $_GET['outcome'] ) ) ) ? 'skipped' : 'completed';
		self::mark_done( $outcome );

		$cpt     = 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE;
		$next    = isset( $_GET['next'] ) ? sanitize_key( wp_unslash( $_GET['next'] ) ) : '';
		$targets = array(
			'library' => self::library_url(),
			'upload'  => admin_url( $cpt . '&page=' . FileDeck_Upload::SLUG ),
			'add'     => admin_url( 'post-new.php?post_type=' . FileDeck_Post_Type::POST_TYPE ),
			'builder' => class_exists( 'FileDeck_Library_Builder' ) ? FileDeck_Library_Builder::url() : '',
		);
		$target  = ( isset( $targets[ $next ] ) && '' !== $targets[ $next ] ) ? $targets[ $next ] : admin_url( $cpt );
		// Leaving setup is when the opt-in is asked (see sdk_redirect_on_activation()).
		// Answering it carries on to $target: after_opt_in_url() picks it up.
		if ( self::opt_in_open() && ! is_network_admin() ) {
			set_transient( self::AFTER_OPT_IN . get_current_user_id(), $target, DAY_IN_SECONDS );
			$target = filedeck_fs()->get_activation_url();
		}

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Render the current step.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$step = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$s    = FileDeck_Settings::get();
		$cpt  = 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE;
		$skip = self::done_url( 'skipped', 'docs' );
		// The starter page is a draft until the first document goes live.
		$fdk_waiting = FileDeck_Starter_Page::pending_page_id() > 0;

		// First render = the wizard was actually seen; lets the telemetry flag
		// distinguish "opened it and left" from "never saw it".
		if ( ! get_option( self::STARTED_OPTION ) ) {
			update_option( self::STARTED_OPTION, time(), false );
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
					<p style="margin-top:1.4em;"><strong><?php esc_html_e( 'Accent colour (optional)', 'filedeck' ); ?></strong></p>
					<p>
						<input type="text" name="accent_color" value="<?php echo esc_attr( $s['accent_color'] ); ?>" placeholder="#1e40af" class="fdk-color-field" />
					</p>

					<?php
					// Previews are ticked on a new site's first run: most people never
					// find the setting, and it records nothing about visitors. A re-run,
					// or an older site that never finished setup (whose previews may be
					// off on purpose), shows what is saved. "New" is the install date,
					// because every settings save writes every flag, so a saved value
					// cannot tell a choice from the default.
					$fdk_installed = (int) get_option( FileDeck_Review_Prompt::INSTALLED_OPTION );
					$fdk_first_run = ! get_option( self::DONE_OPTION ) && $fdk_installed > time() - WEEK_IN_SECONDS;
					?>
					<p style="margin-top:1.4em;"><strong><?php esc_html_e( 'Previews', 'filedeck' ); ?></strong></p>
					<input type="hidden" name="fdk_asked_preview" value="1" />
					<p class="fdk-setup-choice">
						<label><input type="checkbox" name="enable_preview" value="1" <?php checked( $fdk_first_run || ! empty( $s['enable_preview'] ) ); ?> /> <?php esc_html_e( 'Let visitors look at PDFs and images in a pop-up, without downloading them', 'filedeck' ); ?></label>
					</p>

					<?php if ( self::asks_about_log() ) : ?>
						<p style="margin-top:1.4em;"><strong><?php esc_html_e( 'Activity log', 'filedeck' ); ?></strong></p>
						<input type="hidden" name="fdk_asked_log" value="1" />
						<p class="fdk-setup-choice">
							<label><input type="checkbox" name="download_log" value="1" <?php checked( ! empty( $s['download_log'] ) ); ?> /> <?php esc_html_e( 'Keep a log of views, searches and downloads (who, when, what)', 'filedeck' ); ?></label>
							<br /><span class="description"><?php esc_html_e( 'Insights and each client’s “Recent downloads” are built from it. It records what visitors do, so it stays off unless you choose it.', 'filedeck' ); ?></span>
						</p>
					<?php endif; ?>

					<?php if ( FileDeck_Update_Nudge::can_offer_auto_updates() ) : ?>
						<p style="margin-top:1.4em;"><strong><?php esc_html_e( 'Updates', 'filedeck' ); ?></strong></p>
						<p class="fdk-setup-choice">
							<label><input type="checkbox" name="auto_update" value="1" /> <?php esc_html_e( 'Update FileDeck automatically when a new version comes out (recommended)', 'filedeck' ); ?></label>
							<br /><span class="description"><?php esc_html_e( 'Fixes, including security fixes, reach your site without anyone having to remember. You can change this on the Plugins screen.', 'filedeck' ); ?></span>
						</p>
					<?php endif; ?>
					<p style="margin-top:1.5em;">
						<?php submit_button( __( 'Continue', 'filedeck' ), 'primary', 'submit', false ); ?>
						<a class="button-link" style="margin-left:1em;" href="<?php echo esc_url( $skip ); ?>"><?php esc_html_e( 'Skip setup', 'filedeck' ); ?></a>
					</p>
				</form>

			<?php elseif ( 3 === $step ) : ?>

				<h2><?php esc_html_e( 'Add your documents', 'filedeck' ); ?></h2>

				<?php $fdk_sources = self::detected_sources(); ?>
				<?php if ( $fdk_sources ) : ?>
					<div class="fdk-setup-card">
						<h3><?php esc_html_e( 'Switching from another plugin?', 'filedeck' ); ?></h3>
						<p style="margin-top:0;">
							<?php
							$fdk_bits = array();
							foreach ( $fdk_sources as $fdk_src ) {
								$fdk_bits[] = sprintf(
									/* translators: 1: source plugin name, 2: number of importable items */
									__( '%1$s (%2$s items)', 'filedeck' ),
									$fdk_src['label'],
									number_format_i18n( $fdk_src['count'] )
								);
							}
							printf(
								/* translators: %s: comma-separated list of detected plugins with item counts */
								esc_html__( 'We found importable documents on this site: %s. FileDeck can copy them into your new library in one click — the original plugin and its data are left untouched.', 'filedeck' ),
								esc_html( implode( ', ', $fdk_bits ) )
							);
							?>
						</p>
						<p style="margin-bottom:0;">
							<a class="button button-primary" href="<?php echo esc_url( admin_url( $cpt . '&page=filedeck-migrate' ) ); ?>"><?php esc_html_e( 'Open the migration tool', 'filedeck' ); ?></a>
						</p>
					</div>
				<?php endif; ?>

				<?php
				// The free build has no importers, but it can still see another
				// plugin's documents (FileDeck_Promos): a switcher should hear about
				// the one-click import here, where they are deciding how to start,
				// not only in the second of several notices on the Documents list.
				$fdk_found = ( ! $fdk_sources && class_exists( 'FileDeck_Promos' ) && class_exists( 'FileDeck_License' ) && ! FileDeck_License::is_pro() )
					? FileDeck_Promos::biggest_source()
					: null;
				?>
				<?php if ( $fdk_found ) : ?>
					<div class="fdk-setup-card">
						<h3><?php esc_html_e( 'Switching from another plugin?', 'filedeck' ); ?></h3>
						<p style="margin-top:0;">
							<strong>
							<?php
							printf(
								/* translators: 1: document count, 2: the other plugin's name */
								esc_html( _n( 'You have %1$s document in %2$s.', 'You have %1$s documents in %2$s.', $fdk_found[1], 'filedeck' ) ),
								esc_html( number_format_i18n( $fdk_found[1] ) ),
								esc_html( $fdk_found[0] )
							);
							?>
							</strong>
							<?php esc_html_e( 'FileDeck Pro imports them in one click — files, categories, tags, and where the source records them, download counts and access rules — read straight from your own database. Nothing is exported, nothing is deleted, and it is safe to run twice.', 'filedeck' ); ?>
						</p>
						<p style="margin-bottom:0;">
							<a class="button button-primary" href="<?php echo esc_url( FileDeck_Promos::pricing_url( 'onboarding' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what Pro adds', 'filedeck' ); ?></a>
						</p>
					</div>
				<?php endif; ?>

				<?php if ( $fdk_waiting ) : ?>
					<p><?php esc_html_e( 'Your Document Library page goes live by itself as soon as you publish your first document, and every document you add appears there. The fastest way in is the uploader: drop in a folder’s worth of files and each one becomes a document. (You can also put the Document Library block, the [filedeck] shortcode, or the Elementor widget on any other page.)', 'filedeck' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Your Document Library page is already live — every document you add appears there. The fastest way in is the uploader: drop in a folder’s worth of files and each one becomes a document. (You can also put the Document Library block, the [filedeck] shortcode, or the Elementor widget on any other page.)', 'filedeck' ); ?></p>
				<?php endif; ?>
				<p style="margin-top:1.5em;">
					<a class="button button-primary button-hero" href="<?php echo esc_url( self::done_url( 'completed', 'upload' ) ); ?>"><?php esc_html_e( 'Upload files', 'filedeck' ); ?></a>
					<a class="button button-hero" style="margin-left:0.5em;" href="<?php echo esc_url( self::done_url( 'completed', 'add' ) ); ?>"><?php esc_html_e( 'Add one document', 'filedeck' ); ?></a>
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
						<a class="button" href="<?php echo esc_url( FileDeck_Sample_Content::install_url( array( 'filedeck_setup' => 1 ) ) ); ?>"><?php esc_html_e( 'Load sample library', 'filedeck' ); ?></a>
					</p>
				<?php endif; ?>

				<?php
				// A paying customer's plan: one page that names each feature and
				// says whether it is on (FileDeck_Pro_Setup). This step stands in
				// for its post-activation redirect, so the wizard's own exit wins.
				if ( class_exists( 'FileDeck_Pro_Setup' ) && class_exists( 'FileDeck_License' ) && FileDeck_License::is_pro() ) :
					delete_option( FileDeck_Pro_Setup::REDIRECT_OPTION );
					?>
					<div class="fdk-setup-card">
						<h3><?php esc_html_e( 'Your plan includes more', 'filedeck' ); ?></h3>
						<p style="margin-top:0;"><?php esc_html_e( 'Client areas, previews, an activity log, search inside your files and more. See what each one does and switch them on when you are ready.', 'filedeck' ); ?></p>
						<p style="margin-bottom:0;"><a class="button" href="<?php echo esc_url( FileDeck_Pro_Setup::url() ); ?>"><?php esc_html_e( 'Set up your plan', 'filedeck' ); ?></a></p>
					</div>
				<?php endif; ?>

				<hr style="margin:2em 0;" />
				<h3 style="margin-bottom:.3em;"><?php esc_html_e( 'Design a library page of your own', 'filedeck' ); ?></h3>
				<?php if ( $fdk_waiting ) : ?>
					<p style="margin-top:0;"><?php esc_html_e( 'The library builder shows your library on your site as you choose its layout, columns, filters and colours, then puts it on your Document Library page or gives you a shortcode for any page.', 'filedeck' ); ?></p>
				<?php else : ?>
					<p style="margin-top:0;"><?php esc_html_e( 'The library builder shows your library on your site as you choose its layout, columns, filters and colours, then creates a new page with it or gives you a shortcode for any page.', 'filedeck' ); ?></p>
				<?php endif; ?>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::done_url( 'completed', 'builder' ) ); ?>"><?php esc_html_e( 'Design your library page', 'filedeck' ); ?></a>
					<a class="button" style="margin-left:0.5em;" href="<?php echo esc_url( self::done_url( 'completed', 'library' ) ); ?>"><?php esc_html_e( 'Finish & view your library', 'filedeck' ); ?></a>
				</p>

			<?php else : ?>

				<h2><?php esc_html_e( 'Your document library is ready', 'filedeck' ); ?></h2>
				<?php if ( $fdk_waiting ) : ?>
					<p><?php esc_html_e( 'FileDeck created a “Document Library” page for you. It stays a draft until you add your first document, so visitors never find an empty page. In the next two steps you’ll pick a layout and add your first documents — under a minute.', 'filedeck' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'FileDeck created a “Document Library” page for you automatically. In the next two steps you’ll pick a layout and add your first documents — under a minute.', 'filedeck' ); ?></p>
				<?php endif; ?>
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
