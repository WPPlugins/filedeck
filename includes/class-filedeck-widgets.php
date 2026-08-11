<?php
/**
 * Sidebar widgets: recent documents and most-downloaded documents (free).
 *
 * Three of the plugins ranked above FileDeck ship sidebar widgets and it is a
 * visible hole on a feature matrix. Both widgets go through FileDeck_Access, so
 * a restricted document never appears in a sidebar to someone who could not
 * open it — the widget query is not a side door around the library's own gate.
 *
 * Free on purpose: a sidebar list of recent files is table stakes, and the free
 * tier is the wedge.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the widgets.
 */
class FileDeck_Widgets {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'widgets_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register both widgets.
	 */
	public static function register() {
		register_widget( 'FileDeck_Widget_Recent' );
		register_widget( 'FileDeck_Widget_Popular' );
	}

	/**
	 * Shared query + markup for both widgets.
	 *
	 * @param array  $instance Widget settings.
	 * @param string $orderby  'date' or 'downloads'.
	 */
	public static function render_list( $instance, $orderby ) {
		$number   = isset( $instance['number'] ) ? max( 1, min( 20, (int) $instance['number'] ) ) : 5;
		$category = isset( $instance['category'] ) ? sanitize_title( $instance['category'] ) : '';
		$show_cnt = ! empty( $instance['show_count'] );

		$args = array(
			'post_type'           => FileDeck_Post_Type::POST_TYPE,
			'post_status'         => 'publish',
			// Over-fetch: access filtering happens per row below, so asking for
			// exactly $number would come up short whenever anything is gated.
			'posts_per_page'      => $number * 4,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		);
		if ( 'downloads' === $orderby ) {
			$args['meta_key'] = '_filedeck_downloads'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['orderby']  = 'meta_value_num';
			$args['order']    = 'DESC';
		} else {
			$args['orderby'] = 'date';
			$args['order']   = 'DESC';
		}
		if ( '' !== $category ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'slug',
					'terms'    => $category,
				),
			);
		}

		// The lifecycle rules every library render applies (see
		// FileDeck_Render::query_args()). Without them these widgets — and the
		// filedeck/popular block, which calls straight through to here —
		// advertised documents the library deliberately hides: an expired one,
		// whose download route answers 410, and a fileless one, which is a dead
		// link. FileDeck_Query::add() also pins suppress_filters => false, which
		// its posts_where clauses require to run at all.
		$args = FileDeck_Query::add(
			$args,
			array(
				'unexpired' => true,
				'has_file'  => true,
			)
		);

		$q = new WP_Query( $args );
		if ( ! $q->have_posts() ) {
			return;
		}

		$shown = 0;
		echo '<ul class="fdk-widget-list">';
		foreach ( $q->posts as $post ) {
			if ( $shown >= $number ) {
				break;
			}
			// The library's own gate, reused. A widget must never advertise a
			// document its reader cannot open.
			if ( class_exists( 'FileDeck_Access' ) && ! FileDeck_Access::can_view( $post->ID ) ) {
				continue;
			}
			++$shown;
			printf(
				'<li class="fdk-widget-item"><a href="%s">%s</a>',
				esc_url( get_permalink( $post ) ),
				esc_html( get_the_title( $post ) )
			);
			if ( $show_cnt && 'downloads' === $orderby ) {
				printf(
					' <span class="fdk-widget-count">%s</span>',
					esc_html( number_format_i18n( (int) get_post_meta( $post->ID, '_filedeck_downloads', true ) ) )
				);
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * The shared settings form.
	 *
	 * @param WP_Widget $widget    Widget instance.
	 * @param array     $instance  Saved settings.
	 * @param bool      $has_count Whether to offer the download-count toggle.
	 */
	public static function render_form( $widget, $instance, $has_count = false ) {
		$title    = isset( $instance['title'] ) ? $instance['title'] : '';
		$number   = isset( $instance['number'] ) ? (int) $instance['number'] : 5;
		$category = isset( $instance['category'] ) ? $instance['category'] : '';
		?>
		<p>
			<label for="<?php echo esc_attr( $widget->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'filedeck' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $widget->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $widget->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $title ); ?>" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $widget->get_field_id( 'number' ) ); ?>"><?php esc_html_e( 'Number to show:', 'filedeck' ); ?></label>
			<input class="tiny-text" id="<?php echo esc_attr( $widget->get_field_id( 'number' ) ); ?>" name="<?php echo esc_attr( $widget->get_field_name( 'number' ) ); ?>" type="number" step="1" min="1" max="20" value="<?php echo esc_attr( (string) $number ); ?>" size="3" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $widget->get_field_id( 'category' ) ); ?>"><?php esc_html_e( 'Limit to category:', 'filedeck' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $widget->get_field_id( 'category' ) ); ?>" name="<?php echo esc_attr( $widget->get_field_name( 'category' ) ); ?>">
				<option value=""><?php esc_html_e( 'All categories', 'filedeck' ); ?></option>
				<?php
				$terms = get_terms(
					array(
						'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
						'hide_empty' => false,
					)
				);
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $term ) {
						printf(
							'<option value="%s" %s>%s</option>',
							esc_attr( $term->slug ),
							selected( $category, $term->slug, false ),
							esc_html( $term->name )
						);
					}
				}
				?>
			</select>
		</p>
		<?php if ( $has_count ) : ?>
		<p>
			<label>
				<input type="checkbox" <?php checked( ! empty( $instance['show_count'] ) ); ?> id="<?php echo esc_attr( $widget->get_field_id( 'show_count' ) ); ?>" name="<?php echo esc_attr( $widget->get_field_name( 'show_count' ) ); ?>" />
				<?php esc_html_e( 'Show download counts', 'filedeck' ); ?>
			</label>
		</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Shared settings sanitiser.
	 *
	 * @param array $new New settings.
	 * @return array
	 */
	public static function sanitize( $new ) {
		return array(
			'title'      => sanitize_text_field( isset( $new['title'] ) ? $new['title'] : '' ),
			'number'     => max( 1, min( 20, isset( $new['number'] ) ? (int) $new['number'] : 5 ) ),
			'category'   => sanitize_title( isset( $new['category'] ) ? $new['category'] : '' ),
			'show_count' => ! empty( $new['show_count'] ) ? 1 : 0,
		);
	}
}

/**
 * Recently added documents.
 */
class FileDeck_Widget_Recent extends WP_Widget {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			'filedeck_recent',
			__( 'FileDeck: Recent Documents', 'filedeck' ),
			array( 'description' => __( 'The most recently added documents.', 'filedeck' ) )
		);
	}

	/**
	 * Front end.
	 *
	 * @param array $args     Sidebar args.
	 * @param array $instance Settings.
	 */
	public function widget( $args, $instance ) {
		echo wp_kses_post( $args['before_widget'] );
		$title = apply_filters( 'widget_title', isset( $instance['title'] ) ? $instance['title'] : '', $instance, $this->id_base ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core widget filter.
		if ( '' !== $title ) {
			echo wp_kses_post( $args['before_title'] . $title . $args['after_title'] );
		}
		FileDeck_Widgets::render_list( $instance, 'date' );
		echo wp_kses_post( $args['after_widget'] );
	}

	/**
	 * Settings form.
	 *
	 * @param array $instance Settings.
	 */
	public function form( $instance ) {
		FileDeck_Widgets::render_form( $this, $instance, false );
	}

	/**
	 * Save.
	 *
	 * @param array $new New settings.
	 * @param array $old Old settings.
	 * @return array
	 */
	public function update( $new, $old ) {
		return FileDeck_Widgets::sanitize( $new );
	}
}

/**
 * Most-downloaded documents.
 */
class FileDeck_Widget_Popular extends WP_Widget {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			'filedeck_popular',
			__( 'FileDeck: Top Downloads', 'filedeck' ),
			array( 'description' => __( 'The most downloaded documents.', 'filedeck' ) )
		);
	}

	/**
	 * Front end.
	 *
	 * @param array $args     Sidebar args.
	 * @param array $instance Settings.
	 */
	public function widget( $args, $instance ) {
		echo wp_kses_post( $args['before_widget'] );
		$title = apply_filters( 'widget_title', isset( $instance['title'] ) ? $instance['title'] : '', $instance, $this->id_base ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core widget filter.
		if ( '' !== $title ) {
			echo wp_kses_post( $args['before_title'] . $title . $args['after_title'] );
		}
		FileDeck_Widgets::render_list( $instance, 'downloads' );
		echo wp_kses_post( $args['after_widget'] );
	}

	/**
	 * Settings form.
	 *
	 * @param array $instance Settings.
	 */
	public function form( $instance ) {
		FileDeck_Widgets::render_form( $this, $instance, true );
	}

	/**
	 * Save.
	 *
	 * @param array $new New settings.
	 * @param array $old Old settings.
	 * @return array
	 */
	public function update( $new, $old ) {
		return FileDeck_Widgets::sanitize( $new );
	}
}
