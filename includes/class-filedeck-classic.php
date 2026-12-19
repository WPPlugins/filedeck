<?php
/**
 * Classic Editor / TinyMCE "Add document library" button.
 *
 * The block editor has FileDeck_Block and page builders have their own widgets,
 * but Classic Editor sites had nothing but hand-typed shortcodes. This adds a
 * media-row button that opens a small builder and inserts [filedeck] with the
 * chosen options — the same set the block exposes.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classic Editor shortcode inserter.
 */
class FileDeck_Classic {

	/**
	 * Whether the button rendered on this request, so the footer markup and
	 * assets only load where the classic editor actually is. media_buttons
	 * doesn't fire in Gutenberg, which is what scopes this.
	 *
	 * @var bool
	 */
	protected static $active = false;

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'media_buttons', array( __CLASS__, 'button' ), 20 );
		add_action( 'admin_footer', array( __CLASS__, 'modal' ) );
	}

	/**
	 * Render the editor button.
	 */
	public static function button() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		self::$active = true;
		add_thickbox();

		printf(
			'<button type="button" class="button" id="filedeck-classic-open" data-fdk-target="%1$s"><span class="dashicons dashicons-portfolio" style="vertical-align:text-top"></span> %2$s</button>',
			esc_attr( '#TB_inline?inlineId=filedeck-classic-modal&width=480&height=520' ),
			esc_html__( 'Document library', 'filedeck' )
		);
	}

	/**
	 * Render the hidden builder dialog and its script.
	 */
	public static function modal() {
		if ( ! self::$active ) {
			return;
		}

		// Anyone who may write sees this dialog: no category the Documents
		// list would not name to them (client areas they are not on, other
		// restricted categories).
		$cats = get_terms(
			array(
				'taxonomy'   => FileDeck_Post_Type::TAX_CAT,
				'hide_empty' => false,
				'number'     => 200,
				'exclude'    => FileDeck_Access::documents_list_hidden_category_ids(),
			)
		);
		if ( is_wp_error( $cats ) ) {
			$cats = array();
		}
		?>
		<div id="filedeck-classic-modal" style="display:none">
			<div class="filedeck-classic-form">
				<p>
					<label for="filedeck-classic-type"><strong><?php esc_html_e( 'What to insert', 'filedeck' ); ?></strong></label><br />
					<select id="filedeck-classic-type" class="widefat">
						<option value="filedeck"><?php esc_html_e( 'Document library', 'filedeck' ); ?></option>
						<option value="filedeck_search"><?php esc_html_e( 'Search box only', 'filedeck' ); ?></option>
					</select>
				</p>
				<div id="filedeck-classic-library">
					<p>
						<label for="filedeck-classic-layout"><strong><?php esc_html_e( 'Layout', 'filedeck' ); ?></strong></label><br />
						<select id="filedeck-classic-layout" class="widefat">
							<option value=""><?php esc_html_e( 'Use the plugin default', 'filedeck' ); ?></option>
							<option value="table"><?php esc_html_e( 'Table', 'filedeck' ); ?></option>
							<option value="grid"><?php esc_html_e( 'Grid', 'filedeck' ); ?></option>
							<option value="gallery"><?php esc_html_e( 'Gallery (large thumbnails)', 'filedeck' ); ?></option>
							<option value="folders"><?php esc_html_e( 'Folders', 'filedeck' ); ?></option>
						</select>
					</p>
					<p>
						<label for="filedeck-classic-category"><strong><?php esc_html_e( 'Category', 'filedeck' ); ?></strong></label><br />
						<select id="filedeck-classic-category" class="widefat">
							<option value=""><?php esc_html_e( 'All categories', 'filedeck' ); ?></option>
							<?php foreach ( $cats as $cat ) : ?>
								<option value="<?php echo esc_attr( $cat->slug ); ?>"><?php echo esc_html( $cat->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p>
						<label for="filedeck-classic-grid-columns"><strong><?php esc_html_e( 'Grid / gallery columns', 'filedeck' ); ?></strong></label><br />
						<input type="number" id="filedeck-classic-grid-columns" class="widefat" min="1" max="6" placeholder="<?php esc_attr_e( 'Default', 'filedeck' ); ?>" />
						<span class="description"><?php esc_html_e( 'Grid and gallery layouts only.', 'filedeck' ); ?></span>
					</p>
					<p>
						<label for="filedeck-classic-per-page"><strong><?php esc_html_e( 'Documents per page', 'filedeck' ); ?></strong></label><br />
						<input type="number" id="filedeck-classic-per-page" class="widefat" min="1" max="500" placeholder="<?php esc_attr_e( 'Default', 'filedeck' ); ?>" />
					</p>
				</div>
				<p>
					<button type="button" class="button button-primary" id="filedeck-classic-insert"><?php esc_html_e( 'Insert shortcode', 'filedeck' ); ?></button>
				</p>
			</div>
		</div>
		<?php
		wp_enqueue_script(
			'filedeck-classic',
			FILEDECK_URL . 'assets/js/filedeck-classic.js',
			array( 'thickbox' ),
			FILEDECK_VERSION,
			true
		);
	}
}
