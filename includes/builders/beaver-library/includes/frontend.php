<?php
/**
 * Beaver Builder frontend template for the Document Library module.
 *
 * Beaver Builder includes this file with $module in scope; the module renders
 * through the shared shortcode pipeline so nothing forks here.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( isset( $module ) && is_callable( array( $module, 'fdk_render' ) ) ) {
	echo $module->fdk_render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FileDeck_Shortcode::render() escapes at build.
}
