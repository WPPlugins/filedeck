<?php
/**
 * Theme template overrides (free core).
 *
 * A theme can replace a fragment of library markup by dropping a file in
 * `wp-content/themes/<your-theme>/filedeck/<name>.php`. Child theme wins, then
 * parent theme, then the plugin's own copy.
 *
 * The plugin's copies in `templates/` are the REAL defaults, not reference
 * copies kept alongside a separate hard-coded implementation. A reference copy
 * that nobody renders drifts from the markup it claims to document, and the
 * person who copied it into their theme is the one who finds out.
 *
 * Overrides receive already-prepared, already-escaped-at-source row data. They
 * are theme PHP: the site owner is responsible for what they output, exactly as
 * with any other theme template.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Template location + rendering.
 */
class FileDeck_Templates {

	/**
	 * Where a theme puts its overrides, relative to the theme root.
	 */
	const THEME_DIR = 'filedeck';

	/**
	 * Resolved paths for this request, keyed by template name.
	 *
	 * A library page renders one template per row; without this that is a
	 * stat() storm on every page load.
	 *
	 * @var array<string,string>
	 */
	protected static $memo = array();

	/**
	 * Clear the resolved-path memo. For tests and for anything that switches
	 * theme mid-request.
	 */
	public static function flush() {
		self::$memo = array();
	}

	/**
	 * The file that should render a template.
	 *
	 * @param string $name Template name without extension, e.g. 'document-row'.
	 * @return string Absolute path, or '' when there is nothing to render.
	 */
	public static function locate( $name ) {
		$name = (string) $name;
		if ( ! preg_match( '/^[a-z0-9-]{1,64}$/', $name ) ) {
			return '';
		}
		if ( isset( self::$memo[ $name ] ) ) {
			return self::$memo[ $name ];
		}

		// locate_template() checks the child theme then the parent, which is
		// the ordering people expect from every other WordPress template.
		$found = locate_template( array( self::THEME_DIR . '/' . $name . '.php' ) );
		if ( ! $found ) {
			$fallback = FILEDECK_DIR . 'templates/' . $name . '.php';
			$found    = is_readable( $fallback ) ? $fallback : '';
		}

		/**
		 * Filter the resolved template path.
		 *
		 * @param string $found Absolute path, or '' if none.
		 * @param string $name  Template name.
		 */
		$found = (string) apply_filters( 'filedeck_template', $found, $name );

		self::$memo[ $name ] = $found;
		return $found;
	}

	/**
	 * Whether a theme (rather than the plugin) is providing this template.
	 *
	 * @param string $name Template name.
	 * @return bool
	 */
	public static function is_overridden( $name ) {
		$found = self::locate( $name );
		return '' !== $found && 0 !== strpos( $found, FILEDECK_DIR );
	}

	/**
	 * Render a template.
	 *
	 * Output is echoed, matching the render methods that call it. `$vars`
	 * becomes local variables inside the template.
	 *
	 * @param string $name Template name.
	 * @param array  $vars Variables for the template.
	 */
	public static function render( $name, $vars = array() ) {
		$file = self::locate( $name );
		if ( '' === $file ) {
			return;
		}
		// A template gets exactly the variables named here — no leaking of the
		// caller's scope, which is what makes an override's contract stable.
		$filedeck_vars = (array) $vars;
		unset( $vars );
		extract( $filedeck_vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- the documented template contract; keys are code-defined, never request data.
		include $file;
	}
}
