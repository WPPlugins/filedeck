<?php
/**
 * Template: one library table row.
 *
 * Override by copying this file to `<your-theme>/filedeck/document-row.php`.
 *
 * Available variables:
 *   $d         array  Row data — id, title, permalink, dl_url, type, size,
 *                     date_iso, cats, cat_slugs, tags, tag_slugs, can_view, …
 *   $cols      array  Column keys to render, in order.
 *   $args      array  The library's display arguments.
 *   $features  array  Feature flags for this library.
 *   $row_class string Space-separated classes contributed by FileDeck modules.
 *
 * Escape everything you output. FileDeck_Render::cell() renders one built-in
 * cell if you want to keep some columns and replace others.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;
?>
<tr data-id="<?php echo esc_attr( (string) $d['id'] ); ?>"
	data-date="<?php echo esc_attr( (string) $d['date_iso'] ); ?>"
	<?php if ( '' !== $row_class ) : ?>class="<?php echo esc_attr( $row_class ); ?>" <?php endif; ?>
	data-cats="<?php echo esc_attr( implode( ' ', $d['cat_slugs'] ) ); ?>"
	data-tags="<?php echo esc_attr( implode( ' ', $d['tag_slugs'] ) ); ?>"
	data-family="<?php echo esc_attr( isset( $d['family'] ) ? (string) $d['family'] : '' ); ?>"
	data-author="<?php echo esc_attr( isset( $d['author_id'] ) ? (string) (int) $d['author_id'] : '' ); ?>">
	<?php foreach ( $cols as $col ) : ?>
		<td data-col="<?php echo esc_attr( $col ); ?>" data-label="<?php echo esc_attr( FileDeck_Render::label( $col ) ); ?>" data-sort="<?php echo esc_attr( FileDeck_Render::sort_value( $d, $col ) ); ?>">
			<?php FileDeck_Render::cell( $d, $col, $args, $features ); ?>
		</td>
	<?php endforeach; ?>
</tr>
