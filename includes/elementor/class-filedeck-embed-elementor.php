<?php
/**
 * Elementor "FileDeck Document Embed" widget. Loaded only from
 * FileDeck_Embed::register_elementor_widget() (i.e. only when Elementor is
 * active), because it extends an Elementor base class.
 *
 * Free core since 2.60.0 (previously Pro): the embeddable type set is governed
 * by the same filedeck_previewable filter as everywhere else, so the premium
 * build widens it (Office, audio, video) without this widget knowing.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	return;
}

/**
 * "FileDeck Document Embed" widget — wraps FileDeck_Render::render_embed().
 */
class FileDeck_Embed_Elementor_Widget extends \Elementor\Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'filedeck-embed';
	}

	/**
	 * Panel title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'FileDeck Document Embed', 'filedeck' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-preview-medium';
	}

	/**
	 * Panel category (matches the free Library widget).
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Search keywords.
	 *
	 * @return string[]
	 */
	public function get_keywords() {
		return array( 'document', 'embed', 'viewer', 'pdf', 'filedeck' );
	}

	/**
	 * Controls.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_embed',
			array( 'label' => __( 'Document', 'filedeck' ) )
		);

		$this->add_control(
			'id',
			array(
				'label'       => __( 'Document', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'label_block' => true,
				'options'     => class_exists( 'FileDeck_Embed' ) ? FileDeck_Embed::document_options() : array(),
				'description' => __( 'Type to search your library by title.', 'filedeck' ),
			)
		);

		$this->add_control(
			'height',
			array(
				'label'      => __( 'Height', 'filedeck' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array(
					'px' => array(
						'min' => 200,
						'max' => 1600,
					),
				),
				'default'    => array(
					'unit' => 'px',
					'size' => 600,
				),
			)
		);

		$this->add_control(
			'width',
			array(
				'label'      => __( 'Width', 'filedeck' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( '%', 'px' ),
				'range'      => array(
					'%'  => array(
						'min' => 10,
						'max' => 100,
					),
					'px' => array(
						'min' => 120,
						'max' => 1600,
					),
				),
				'default'    => array(
					'unit' => '%',
					'size' => 100,
				),
			)
		);

		$this->add_control(
			'engine',
			array(
				'label'       => __( 'Viewer engine', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => '',
				'options'     => array(
					''       => __( 'Site default', 'filedeck' ),
					'native' => __( 'Browser built-in (no external services)', 'filedeck' ),
					'office' => __( 'Microsoft Office viewer (Office files)', 'filedeck' ),
					'google' => __( 'Google Docs viewer', 'filedeck' ),
					'pdfjs'  => __( 'FileDeck viewer — self-hosted, zoom/find/print (Pro, PDFs)', 'filedeck' ),
				),
				'description' => __( 'External viewers require the file to be publicly reachable; protected files never use them.', 'filedeck' ),
			)
		);

		$this->add_control(
			'page',
			array(
				'label'       => __( 'Start at page', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::NUMBER,
				'min'         => 1,
				'step'        => 1,
				'default'     => '',
				'description' => __( 'PDFs only: the page the viewer opens at.', 'filedeck' ),
			)
		);

		$this->add_control(
			'popup',
			array(
				'label'        => __( 'Open in a popup (Pro)', 'filedeck' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'filedeck' ),
				'label_off'    => __( 'No', 'filedeck' ),
				'return_value' => 'yes',
				'default'      => '',
				'description'  => __( 'Shows a button; the document opens in an overlay and only loads when opened.', 'filedeck' ),
			)
		);

		$this->add_control(
			'show_download',
			array(
				'label'        => __( 'Show download link below the viewer', 'filedeck' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'filedeck' ),
				'label_off'    => __( 'No', 'filedeck' ),
				'return_value' => 'yes',
				'default'      => '',
			)
		);

		$this->add_control(
			'show_fullscreen',
			array(
				'label'        => __( 'Full-screen button', 'filedeck' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'filedeck' ),
				'label_off'    => __( 'No', 'filedeck' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'show_title',
			array(
				'label'        => __( 'Show title caption', 'filedeck' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'filedeck' ),
				'label_off'    => __( 'No', 'filedeck' ),
				'return_value' => 'yes',
				'default'      => '',
			)
		);

		$this->end_controls_section();

		/**
		 * Premium modules append widget controls here (the Pro Style section).
		 * Free core attaches nothing.
		 *
		 * @param FileDeck_Embed_Elementor_Widget $widget This widget instance.
		 */
		do_action( 'filedeck_elementor_embed_controls', $this );
	}

	/**
	 * Front-end render — wraps the shared inline-embed renderer.
	 */
	protected function render() {
		if ( ! class_exists( 'FileDeck_Render' ) ) {
			return;
		}
		$s  = $this->get_settings_for_display();
		$id = isset( $s['id'] ) ? (int) $s['id'] : 0;
		if ( $id <= 0 ) {
			return;
		}
		$height = isset( $s['height']['size'] ) ? (int) $s['height']['size'] : 600;
		$width  = '';
		if ( isset( $s['width']['size'] ) && '' !== (string) $s['width']['size'] ) {
			$unit  = ( isset( $s['width']['unit'] ) && 'px' === $s['width']['unit'] ) ? 'px' : '%';
			$width = (int) $s['width']['size'] . $unit;
		}

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- render_embed() returns fully escaped markup; the args are sanitised there.
		echo FileDeck_Render::render_embed(
			$id,
			array(
				'height'     => $height,
				'width'      => $width,
				'engine'     => isset( $s['engine'] ) ? (string) $s['engine'] : '',
				'mode'       => empty( $s['popup'] ) ? '' : 'popup',
				'download'   => ! empty( $s['show_download'] ),
				'fullscreen' => ! empty( $s['show_fullscreen'] ),
				'title'      => ! empty( $s['show_title'] ),
				'page'       => isset( $s['page'] ) ? (int) $s['page'] : 0,
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
