<?php
/**
 * Template: the "no documents" message.
 *
 * Override by copying this file to `<your-theme>/filedeck/empty-state.php`.
 *
 * Available variables:
 *   $args    array  The library's display arguments (empty_message,
 *                   empty_link_text, empty_link_url).
 *   $msg     string The resolved message.
 *   $visible bool   True when the library has no documents at all, so the
 *                   message shows from the first paint (since 2.94.0; an
 *                   override that ignores it still works — the script reveals
 *                   the element as before).
 *
 * The `hidden` attribute and the `fdk-empty` class matter: the front-end script
 * reveals this element when a filter or search leaves no rows. Keep both, or
 * client-side filtering will show nothing at all when a search misses.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;
?>
<p class="fdk-empty"<?php echo empty( $visible ) ? ' hidden' : ''; ?>><span class="fdk-empty-msg"><?php echo esc_html( $msg ); ?></span><?php
if ( ! empty( $args['empty_link_text'] ) && ! empty( $args['empty_link_url'] ) ) {
	printf(
		' <a class="fdk-empty-link" href="%s">%s</a>',
		esc_url( $args['empty_link_url'] ),
		esc_html( $args['empty_link_text'] )
	);
}
?></p>
