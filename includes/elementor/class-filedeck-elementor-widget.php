<?php
/**
 * The FileDeck Library Elementor widget.
 *
 * Loaded only from FileDeck_Elementor::register_widget(), i.e. only when
 * Elementor is active, because it extends \Elementor\Widget_Base.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	return;
}

/**
 * "FileDeck Library" widget.
 */
class FileDeck_Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'filedeck-library';
	}

	public function get_title() {
		return __( 'FileDeck Library', 'filedeck' );
	}

	public function get_icon() {
		return 'eicon-document-file';
	}

	public function get_categories() {
		return array( 'general' );
	}

	public function get_keywords() {
		return array( 'document', 'library', 'filedeck', 'pdf', 'download', 'files' );
	}

	/**
	 * Controls that mirror the shortcode/block options.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_library',
			array( 'label' => __( 'Library', 'filedeck' ) )
		);

		$this->add_control(
			'layout',
			array(
				'label'   => __( 'Layout', 'filedeck' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'table',
				'options' => array(
					'table'   => __( 'Table', 'filedeck' ),
					'grid'    => __( 'Grid', 'filedeck' ),
					'gallery' => __( 'Gallery (large thumbnails)', 'filedeck' ),
					'folders' => __( 'Folders', 'filedeck' ),
				),
			)
		);

		$this->add_control(
			'category',
			array(
				'label'       => __( 'Categories', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'multiple'    => true,
				'label_block' => true,
				'options'     => FileDeck_Elementor::category_options(),
				'description' => __( 'Show only these categories. Leave empty for the whole library.', 'filedeck' ),
			)
		);

		$this->add_control(
			'columns',
			array(
				'label'       => __( 'Columns', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'multiple'    => true,
				'label_block' => true,
				'options'     => FileDeck_Elementor::column_options(),
				'description' => __( 'Columns to show. Leave empty for the default set; for a custom column order, use the [filedeck] shortcode.', 'filedeck' ),
			)
		);

		$this->add_control(
			'per_page',
			array(
				'label'   => __( 'Documents per page', 'filedeck' ),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'min'     => 1,
				'max'     => 500,
			)
		);

		$this->add_control(
			'sort_by',
			array(
				'label'   => __( 'Sort by', 'filedeck' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'title',
				'options' => array(
					'title'      => __( 'Title', 'filedeck' ),
					'date'       => __( 'Date', 'filedeck' ),
					'modified'   => __( 'Modified', 'filedeck' ),
					'menu_order' => __( 'Menu order', 'filedeck' ),
				),
			)
		);

		$this->add_control(
			'sort_order',
			array(
				'label'   => __( 'Sort order', 'filedeck' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'asc',
				'options' => array(
					'asc'  => __( 'Ascending', 'filedeck' ),
					'desc' => __( 'Descending', 'filedeck' ),
				),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Render on the front end via the shared shortcode layer.
	 */
	protected function render() {
		echo do_shortcode( FileDeck_Elementor::build_shortcode( $this->get_settings_for_display() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped by the renderer.
	}
}
