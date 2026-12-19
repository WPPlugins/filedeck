<?php
/**
 * A nudge for sites that have fallen well behind.
 *
 * WordPress shows an update badge; that is easy to leave alone for months.
 * The first paying customer was found twenty-seven releases behind, without
 * the fix that had been built for his exact situation. From five minor
 * versions back, FileDeck's own screens say so plainly, with the number and
 * the link. Once per available version, dismissible, FileDeck screens only.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class FileDeck_Update_Nudge
 */
class FileDeck_Update_Nudge {

	/**
	 * Minor versions behind before the nudge shows.
	 */
	const GAP = 5;

	/**
	 * User meta: the available version the nudge was dismissed for.
	 */
	const DISMISSED_META = 'filedeck_update_nudge_dismissed';

	/**
	 * Hooks (admin only).
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_filedeck_update_nudge_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_post_filedeck_auto_updates', array( __CLASS__, 'handle_auto_updates' ) );
	}

	/**
	 * Whether this person can be offered WordPress's automatic updates for
	 * FileDeck: they may manage updates, the site has not switched automatic
	 * plugin updates off, and FileDeck is not already on them.
	 *
	 * @return bool
	 */
	public static function can_offer_auto_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return false;
		}
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) || ! wp_is_auto_update_enabled_for_type( 'plugin' ) ) {
			return false;
		}
		return ! in_array( plugin_basename( FILEDECK_FILE ), (array) get_site_option( 'auto_update_plugins', array() ), true );
	}

	/**
	 * Turn WordPress's automatic updates on for FileDeck: the same setting as
	 * "Enable auto-updates" on the Plugins screen, where it can be turned off.
	 * Callers ask first; this never runs on its own.
	 */
	public static function enable_auto_updates() {
		$auto   = (array) get_site_option( 'auto_update_plugins', array() );
		$auto[] = plugin_basename( FILEDECK_FILE );
		update_site_option( 'auto_update_plugins', array_values( array_unique( $auto ) ) );
	}

	/**
	 * admin-post: the nudge's "Update automatically from now on".
	 */
	public static function handle_auto_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( 'filedeck_auto_updates' );
		// Already on (a second click, another tab) is the outcome asked for.
		if ( self::can_offer_auto_updates() ) {
			self::enable_auto_updates();
		}
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE );
		wp_safe_redirect( add_query_arg( 'filedeck_auto_updates', '1', $back ) );
		exit;
	}

	/**
	 * The newest version WordPress knows about for THIS install — the free
	 * build from wordpress.org, the paid build from the update channel the
	 * licence points at. Both land in the same transient under the plugin's
	 * real basename.
	 *
	 * @return string Version, or '' when none is on offer.
	 */
	public static function available_version() {
		$transient = get_site_transient( 'update_plugins' );
		$basename  = plugin_basename( FILEDECK_FILE );
		if ( ! is_object( $transient ) || empty( $transient->response[ $basename ]->new_version ) ) {
			return '';
		}
		return (string) $transient->response[ $basename ]->new_version;
	}

	/**
	 * How many minor releases separate two versions. A major jump counts as
	 * "far enough" outright.
	 *
	 * @param string $current   Installed version.
	 * @param string $available Offered version.
	 * @return int
	 */
	public static function releases_behind( $current, $available ) {
		$c = array_map( 'intval', explode( '.', (string) $current ) );
		$a = array_map( 'intval', explode( '.', (string) $available ) );
		if ( count( $c ) < 2 || count( $a ) < 2 || version_compare( (string) $available, (string) $current, '<=' ) ) {
			return 0;
		}
		if ( $a[0] !== $c[0] ) {
			return self::GAP;
		}
		return max( 0, $a[1] - $c[1] );
	}

	/**
	 * Print the nudge on FileDeck screens when the site is far enough behind.
	 */
	public static function notice() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( false === strpos( $id, FileDeck_Post_Type::POST_TYPE ) && false === strpos( $id, 'filedeck' ) ) {
			return;
		}
		if ( isset( $_GET['filedeck_auto_updates'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'FileDeck will now update itself when a new version comes out. You can change this on the Plugins screen.', 'filedeck' ) . '</p></div>';
		}
		$available = self::available_version();
		if ( '' === $available ) {
			return;
		}
		$behind = self::releases_behind( FILEDECK_VERSION, $available );
		if ( $behind < self::GAP ) {
			return;
		}
		if ( (string) get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) === $available ) {
			return;
		}
		$update  = self_admin_url( 'plugins.php?plugin_status=upgrade' );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_update_nudge_dismiss&v=' . rawurlencode( $available ) ), 'filedeck_update_nudge_dismiss' );
		echo '<div class="notice notice-warning"><p>';
		echo '<strong>' . esc_html( sprintf( /* translators: %s: version number */ __( 'FileDeck %s is available.', 'filedeck' ), $available ) ) . '</strong> ';
		echo esc_html( sprintf( /* translators: 1: installed version, 2: number of releases */ _n( 'This site is on %1$s — %2$d release behind. Updates carry fixes, and sometimes security improvements, that this site does not have.', 'This site is on %1$s — %2$d releases behind. Updates carry fixes, and sometimes security improvements, that this site does not have.', $behind, 'filedeck' ), FILEDECK_VERSION, $behind ) );
		echo ' <a class="button button-primary" style="margin-left:.5em" href="' . esc_url( $update ) . '">' . esc_html__( 'Update now', 'filedeck' ) . '</a>';
		if ( self::can_offer_auto_updates() ) {
			$auto = wp_nonce_url( admin_url( 'admin-post.php?action=filedeck_auto_updates' ), 'filedeck_auto_updates' );
			echo ' <a class="button" style="margin-left:.5em" href="' . esc_url( $auto ) . '">' . esc_html__( 'Update automatically from now on', 'filedeck' ) . '</a>';
		}
		echo ' <a href="' . esc_url( $dismiss ) . '" style="margin-left:.5em">' . esc_html__( 'Not for this version', 'filedeck' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * admin-post: silence the nudge for this available version only — the
	 * next release brings it back.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'filedeck' ) );
		}
		check_admin_referer( 'filedeck_update_nudge_dismiss' );
		$version = isset( $_GET['v'] ) ? sanitize_text_field( wp_unslash( $_GET['v'] ) ) : '';
		if ( '' !== $version && preg_match( '/^\d+(\.\d+){1,3}$/', $version ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED_META, $version );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . FileDeck_Post_Type::POST_TYPE ) );
		exit;
	}
}
