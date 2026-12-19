<?php
/**
 * Template: the details list on a single document page.
 *
 * Override by copying this file to `<your-theme>/filedeck/document-details.php`.
 *
 * Available variables:
 *   $rows     array  Details in display order. Each row has 'key' (reference,
 *                    date, modified, categories, tags, author, downloads, or a
 *                    key added through the filedeck_single_details filter),
 *                    'label' (plain text — escape it) and 'html' (markup
 *                    already escaped at source).
 *   $post_id  int    The document.
 *
 * Which details appear is chosen under Documents → Settings → Display →
 * Document pages; this template only decides how they look.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;
?>
<dl class="fdk-single-details">
	<?php foreach ( $rows as $row ) : ?>
		<dt data-detail="<?php echo esc_attr( $row['key'] ); ?>"><?php echo esc_html( $row['label'] ); ?></dt>
		<dd data-detail="<?php echo esc_attr( $row['key'] ); ?>"><?php echo wp_kses( $row['html'], FileDeck_Single::details_allowed_html() ); ?></dd>
	<?php endforeach; ?>
</dl>
