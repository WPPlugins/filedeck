<?php
/**
 * Elementor "FileDeck PDF Viewer" widget — a named alias of the Document
 * Embed widget so Elementor's finder answers "pdf viewer" / "pdf embed"
 * searches directly (the head term this surface is found by). Same controls,
 * same renderer; only the identity differs. Deliberately the ONLY alias —
 * per-format widget spam is the competitor pattern we decided against
 * (docs/document-embedder-parity-plan.md, D2).
 *
 * Loaded only from FileDeck_Embed::register_elementor_widget() when Elementor
 * is active. Free core.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FileDeck_Embed_Elementor_Widget' ) ) {
	return;
}

/**
 * "FileDeck PDF Viewer" widget.
 */
class FileDeck_PDF_Viewer_Elementor_Widget extends FileDeck_Embed_Elementor_Widget {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'filedeck-pdf-viewer';
	}

	/**
	 * Panel title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'FileDeck PDF Viewer', 'filedeck' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-document-file';
	}

	/**
	 * Search keywords — the finder terms this alias exists for.
	 *
	 * @return string[]
	 */
	public function get_keywords() {
		return array( 'pdf', 'viewer', 'pdf viewer', 'embed pdf', 'document', 'filedeck' );
	}
}
