<?php
/**
 * Elementor widget — "FileDeck Library".
 *
 * Wraps the existing shortcode/render layer as an Elementor widget, so
 * Elementor sites get the library with a visual control panel (parity with the
 * free Gutenberg block). Registered only when Elementor is active; the widget
 * class is declared lazily since it extends an Elementor base class.
 *
 * Roadmap: docs/competitive-feature-roadmap.md (P2 #4).
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Elementor integration.
 */
class FileDeck_Elementor {

	/**
	 * Hook registration. The widget-register hook only fires when Elementor is
	 * loaded, so this is safe to always call.
	 */
	public static function init() {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widget' ) );
	}

	/**
	 * The category picker's options: every document category as slug => name.
	 * Runs in the Elementor editor when the widget panel opens.
	 *
	 * @return array<string,string>
	 */
	public static function category_options() {
		$args = array(
			'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
			'hide_empty' => false,
		);
		// Restricted / client-area category NAMES are sensitive — every other
		// term surface (REST queries, term search, sitemap) hides them from
		// non-managers, and a raw get_terms() here would hand the full list to
		// anyone who can open the Elementor editor (Authors included). Same
		// exclusion set as the REST term filters.
		if ( ! current_user_can( 'manage_options' ) && class_exists( 'FileDeck_Access' ) ) {
			$exclude = FileDeck_Access::anonymous_excluded_term_ids();
			if ( $exclude ) {
				$args['exclude'] = $exclude;
			}
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}
		$options = array();
		foreach ( $terms as $term ) {
			$options[ $term->slug ] = $term->name;
		}
		return $options;
	}

	/**
	 * The columns picker's options: every pickable column key the renderer
	 * understands, listed in the order columns render when several are chosen.
	 * (Elementor's SELECT2 saves selections in THIS list's order, not click
	 * order — so the list order IS the display order. Custom orders remain a
	 * shortcode job. 'select' is deliberately absent: the zip feature injects
	 * it itself, and hand-picking it renders inert checkboxes.)
	 *
	 * @return array<string,string>
	 */
	public static function column_options() {
		$options = array(
			'image'      => __( 'Thumbnail', 'filedeck' ),
			'title'      => __( 'Title', 'filedeck' ),
			'reference'  => __( 'Reference number', 'filedeck' ),
			'excerpt'    => __( 'Summary', 'filedeck' ),
			'content'    => __( 'Full description', 'filedeck' ),
			'categories' => __( 'Categories', 'filedeck' ),
			'tags'       => __( 'Tags', 'filedeck' ),
			'author'     => __( 'Author', 'filedeck' ),
			'date'       => __( 'Date', 'filedeck' ),
			'modified'   => __( 'Modified date', 'filedeck' ),
			'filename'   => __( 'Filename', 'filedeck' ),
			'size'       => __( 'File size', 'filedeck' ),
			'type'       => __( 'File type', 'filedeck' ),
			'id'         => __( 'ID', 'filedeck' ),
			'downloads'  => __( 'Download count', 'filedeck' ),
			'views'      => __( 'Views', 'filedeck' ),
			'preview'    => __( 'Preview button', 'filedeck' ),
			'link'       => __( 'Download button', 'filedeck' ),
		);
		// Plus this site's taxonomy and custom-field columns (Pro field
		// definitions included), as the settings screen's column chooser
		// offers them.
		if ( class_exists( 'FileDeck_Settings' ) ) {
			foreach ( FileDeck_Settings::column_choices() as $choice ) {
				if ( 'standard' !== $choice['group'] && ! isset( $options[ $choice['token'] ] ) ) {
					$options[ $choice['token'] ] = $choice['label'];
				}
			}
		}
		return $options;
	}

	/**
	 * Normalise a widget setting that may be a SELECT2 array (current controls)
	 * or a comma-separated string (values saved before 2.63.0), into a clean
	 * list.
	 *
	 * @param mixed    $value    Saved setting value.
	 * @param callable $sanitize Per-item sanitiser.
	 * @return string[]
	 */
	protected static function setting_list( $value, $sanitize ) {
		$items = is_array( $value ) ? $value : explode( ',', (string) $value );
		// Scalars only: a hand-edited _elementor_data can nest arrays here, and
		// trim() on one is a front-end fatal in PHP 8 — the old string path
		// coerced instead of breaking the page, so keep that property.
		$items = array_map( 'strval', array_filter( $items, 'is_scalar' ) );
		return array_filter( array_map( $sanitize, array_map( 'trim', $items ) ) );
	}

	/**
	 * Build a [filedeck] shortcode string from widget settings. Static + pure so
	 * it can be unit-tested without Elementor present.
	 *
	 * @param array $s Settings.
	 * @return string Shortcode string.
	 */
	public static function build_shortcode( $s ) {
		$atts = array();

		$layout = isset( $s['layout'] ) ? sanitize_key( $s['layout'] ) : 'table';
		if ( ! in_array( $layout, FileDeck_Render::LAYOUTS, true ) ) {
			$layout = 'table';
		}
		$atts['layout'] = $layout;

		if ( ! empty( $s['category'] ) ) {
			$cats = self::setting_list( $s['category'], 'sanitize_title' );
			if ( $cats ) {
				$atts['category'] = implode( ',', $cats );
			}
		}

		if ( ! empty( $s['columns'] ) ) {
			// Validated, not sanitize_key()'d: that strips the colon from
			// cf:<field> and tax:<taxonomy>, so those columns never rendered.
			$cols = array_values(
				array_unique(
					array_filter(
						self::setting_list( $s['columns'], 'trim' ),
						array( 'FileDeck_Library_Options', 'valid_column' )
					)
				)
			);
			if ( $cols ) {
				$atts['columns'] = implode( ',', $cols );
			}
		}

		if ( isset( $s['per_page'] ) && '' !== $s['per_page'] && (int) $s['per_page'] > 0 ) {
			$atts['per_page'] = min( 500, absint( $s['per_page'] ) );
		}

		if ( ! empty( $s['sort_by'] ) && in_array( $s['sort_by'], array( 'title', 'date', 'modified', 'menu_order' ), true ) ) {
			$atts['sort_by'] = $s['sort_by'];
		}
		if ( ! empty( $s['sort_order'] ) && in_array( strtolower( $s['sort_order'] ), array( 'asc', 'desc' ), true ) ) {
			$atts['sort_order'] = strtolower( $s['sort_order'] );
		}
		// Sections: 'year', or 'yes' for by category (the value the control
		// stored when it was an on/off switch).
		if ( ! empty( $s['group_by'] ) && 'folders' !== $layout ) {
			$atts['group_by'] = in_array( $s['group_by'], array( 'year', 'meeting' ), true ) ? $s['group_by'] : 'category';
		}
		// Elementor switchers store 'yes' when on and '' when off.
		foreach ( array( 'show_year_filter', 'show_type_filter', 'show_author_filter' ) as $fdk_flag ) {
			if ( ! empty( $s[ $fdk_flag ] ) ) {
				$atts[ $fdk_flag ] = '1';
			}
		}

		$pairs = array();
		foreach ( $atts as $k => $v ) {
			$pairs[] = $k . '="' . esc_attr( $v ) . '"';
		}
		return '[filedeck ' . implode( ' ', $pairs ) . ']';
	}

	/**
	 * Register the Library + Search widgets with Elementor's widget manager.
	 * (The Document Embed widget and its PDF Viewer alias register from
	 * FileDeck_Embed.)
	 *
	 * @param object $widgets_manager Elementor widgets manager.
	 */
	public static function register_widget( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}
		require_once __DIR__ . '/elementor/class-filedeck-elementor-widget.php';
		if ( class_exists( 'FileDeck_Elementor_Widget' ) ) {
			$widgets_manager->register( new FileDeck_Elementor_Widget() );
		}
		require_once __DIR__ . '/elementor/class-filedeck-search-elementor.php';
		if ( class_exists( 'FileDeck_Search_Elementor_Widget' ) ) {
			$widgets_manager->register( new FileDeck_Search_Elementor_Widget() );
		}
	}
}
