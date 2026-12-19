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

		$this->add_control(
			'group_by',
			array(
				'label'       => __( 'Sections', 'filedeck' ),
				// 'yes' stands for "by category": this control was an on/off
				// switch before year sections existed, and pages saved then
				// stored 'yes'.
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => '',
				'options'     => array(
					''        => __( 'One list', 'filedeck' ),
					'yes'     => __( 'A section per category', 'filedeck' ),
					'year'    => __( 'A section per year, newest first', 'filedeck' ),
					'meeting' => __( 'A section per meeting, newest first', 'filedeck' ),
				),
				'description' => __( 'One library with titled sections, instead of one widget per category or year. One search box covers every section. (The Folders layout groups on its own.)', 'filedeck' ),
				'condition'   => array( 'layout!' => 'folders' ),
			)
		);

		$this->add_control(
			'show_year_filter',
			array(
				'label'       => __( 'Year filter', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SWITCHER,
				'default'     => '',
				'description' => __( 'A dropdown of the years the documents span — for minutes, newsletters and reports filed by year.', 'filedeck' ),
			)
		);

		$this->add_control(
			'show_type_filter',
			array(
				'label'       => __( 'File type filter', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SWITCHER,
				'default'     => '',
				'description' => __( 'PDF, Word, Excel, images and so on, with a count beside each. Appears once the library holds more than one kind of file.', 'filedeck' ),
			)
		);

		$this->add_control(
			'show_author_filter',
			array(
				'label'       => __( 'Author filter', 'filedeck' ),
				'type'        => \Elementor\Controls_Manager::SWITCHER,
				'default'     => '',
				'description' => __( 'Lists the display names of the people who added the documents. Appears once there is more than one.', 'filedeck' ),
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
