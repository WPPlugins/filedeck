<?php
/**
 * The [filedeck] options the library builder edits: one description of every
 * per-library setting, used to draw the builder's controls (in wp-admin, the
 * block editor and on getfiledeck.com), to validate what comes back, and to
 * write the shortcode.
 *
 * FileDeck_Render::render() does not whitelist its arguments, and signs
 * whatever it is given into the server-mode token — so nothing a builder
 * collects reaches it without passing sanitize() first. The integration suite
 * fails when a shortcode attribute exists that this schema does not describe,
 * which is what keeps the builder from falling behind the shortcode.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Library option schema, validation and shortcode serialisation.
 */
class FileDeck_Library_Options {

	/**
	 * Shortcode attributes the builder never sets: `status` widens the query
	 * to drafts/private documents (capability-checked at render, but not a
	 * display setting), `site` crosses to another blog on a network.
	 */
	const NEVER = array( 'status', 'site' );

	/**
	 * Shortcode spellings that mean another attribute.
	 */
	const ALIASES = array(
		'scheme' => 'color_scheme',
		'preset' => 'style_preset',
	);

	/**
	 * Characters a value may not carry into a shortcode: brackets end the tag,
	 * a double quote ends the attribute, and angle brackets make WordPress
	 * treat the attribute as HTML.
	 */
	const UNSAFE = array( '[', ']', '"', '<', '>' );

	/**
	 * Longest text value kept.
	 */
	const MAX_TEXT = 200;

	/**
	 * Control groups, in display order.
	 *
	 * @return array<string,string> group slug => label.
	 */
	public static function groups() {
		return array(
			'appearance' => __( 'Appearance', 'filedeck' ),
			'layout'     => __( 'Layout', 'filedeck' ),
			'content'    => __( 'Which documents', 'filedeck' ),
			'filters'    => __( 'Search and filters', 'filedeck' ),
			'downloads'  => __( 'Links and downloads', 'filedeck' ),
			'messages'   => __( 'Messages', 'filedeck' ),
			'advanced'   => __( 'Advanced', 'filedeck' ),
		);
	}

	/**
	 * The active theme's colours, for swatches beside a colour control.
	 *
	 * What the site saved in Global Styles comes first, then the theme's own
	 * palette, which is also where a classic theme's editor-color-palette
	 * lands. WordPress's default palette is left out: it is on every site, so
	 * it says nothing about this one. Only hex values: a palette entry can be
	 * any CSS value, and these become a saved colour.
	 *
	 * @return array<int,array{name:string,hex:string}>
	 */
	public static function theme_palette() {
		$colours = array();
		foreach ( array( 'custom', 'theme' ) as $origin ) {
			foreach ( (array) wp_get_global_settings( array( 'color', 'palette', $origin ) ) as $entry ) {
				$hex = isset( $entry['color'] ) ? strtolower( (string) sanitize_hex_color( $entry['color'] ) ) : '';
				if ( '' !== $hex && ! isset( $colours[ $hex ] ) ) {
					$colours[ $hex ] = array(
						'name' => isset( $entry['name'] ) ? (string) $entry['name'] : $hex,
						'hex'  => $hex,
					);
				}
			}
		}
		return array_slice( array_values( $colours ), 0, 8 );
	}

	/**
	 * The active theme's font families, as `font` choices. Unlike a saved
	 * colour these stay tied to the theme: a site that changes theme falls back
	 * to whatever its new theme uses (FileDeck_Render::font_stack()).
	 *
	 * @return array<string,string> value => font name.
	 */
	public static function theme_fonts() {
		$fonts = array();
		foreach ( array( 'custom', 'theme' ) as $origin ) {
			foreach ( (array) wp_get_global_settings( array( 'typography', 'fontFamilies', $origin ) ) as $entry ) {
				$slug = isset( $entry['slug'] ) ? (string) $entry['slug'] : '';
				if ( preg_match( '/^[a-z0-9-]+$/', $slug ) ) {
					$fonts[ 'preset:' . $slug ] = isset( $entry['name'] ) ? (string) $entry['name'] : $slug;
				}
			}
		}
		return $fonts;
	}

	/**
	 * The options that make up a library's look: what Documents -> Appearance
	 * saves as the site default.
	 *
	 * @return string[]
	 */
	public static function look_keys() {
		return array( 'style_preset', 'color_scheme', 'accent_color', 'surface_color', 'text_color', 'corners', 'spacing', 'lines', 'shadow', 'font' );
	}

	/**
	 * Look values as the settings store them: validated, with a choice that
	 * stands for "not set" stored as ''. Keys not given come back as ''.
	 *
	 * @param array $values Option key => value.
	 * @return array<string,string>
	 */
	public static function stored_look( $values ) {
		$keys   = self::look_keys();
		$schema = self::schema();
		$clean  = self::sanitize(
			array_intersect_key( (array) $values, array_flip( $keys ) ),
			array(
				'check_terms' => false,
				'check_tier'  => false,
			)
		)['values'];
		$out    = array();
		foreach ( $keys as $key ) {
			$value       = isset( $clean[ $key ] ) ? $clean[ $key ] : '';
			$out[ $key ] = ( isset( $schema[ $key ]['empty'] ) && $schema[ $key ]['empty'] === $value ) ? '' : $value;
		}
		return $out;
	}

	/**
	 * Every option, keyed by shortcode attribute, in display order.
	 *
	 * Keys per option: type (choice|flag|number|text|url|color|length|columns|
	 * terms|ids), group, label, help, choices (value => label, choice only),
	 * layouts (the layouts it applies to; absent = all), tier (free|pro),
	 * setting (the settings key that supplies its default, when one does),
	 * default (when no setting does), min/max (number), taxonomy (terms),
	 * truth ('empty' = the renderer reads it with !empty(), 'bool' = with
	 * wp_validate_boolean()), empty (the choice that stands for an unset
	 * value, so it can be picked over a different site default), unless
	 * (other option => value under which it does nothing), custom (label for
	 * a numeric value outside the choices), control ('cards' draws a choice as
	 * picture cards).
	 *
	 * @return array<string,array>
	 */
	public static function schema() {
		$cards   = FileDeck_Render::CARD_LAYOUTS;
		$paged   = array( 'table', 'grid', 'gallery' );
		// Layouts whose rows are table rows (folders hold tables): titles,
		// filenames and category links are cells there, plain text on cards.
		$rows    = array( 'table', 'folders' );
		// A grouped library never pages and keeps its filters above.
		$grouped = array( 'group_by' => array( 'category', 'year', 'meeting' ) );
		$o       = array();
		$o['layout'] = array(
			'type'    => 'choice',
			'group'   => 'layout',
			'label'   => __( 'Layout', 'filedeck' ),
			'choices' => array(
				'table'   => __( 'Table', 'filedeck' ),
				'grid'    => __( 'Grid', 'filedeck' ),
				'gallery' => __( 'Gallery (large thumbnails)', 'filedeck' ),
				'folders' => __( 'Folders', 'filedeck' ),
			),
		);
		$o['columns'] = array(
			'type'  => 'columns',
			'group' => 'layout',
			'label' => __( 'Columns', 'filedeck' ),
			'help'  => __( 'What each table row shows, in order. Grid and gallery cards show the image, title, type, size and download link, plus the summary when it is one of these columns.', 'filedeck' ),
		);
		$o['grid_columns'] = array(
			'type'    => 'choice',
			'group'   => 'layout',
			'label'   => __( 'Cards per row', 'filedeck' ),
			'choices' => array(
				'0' => __( 'Automatic', 'filedeck' ),
				'1' => '1',
				'2' => '2',
				'3' => '3',
				'4' => '4',
				'5' => '5',
				'6' => '6',
			),
			'layouts' => $cards,
		);
		$o['group_by'] = array(
			'type'    => 'choice',
			'group'   => 'layout',
			'label'   => __( 'Sections', 'filedeck' ),
			'choices' => array(
				'none'     => __( 'One list', 'filedeck' ),
				'category' => __( 'A section per category', 'filedeck' ),
				'year'     => __( 'A section per year, newest first', 'filedeck' ),
				'meeting'  => __( 'A section per meeting, newest first', 'filedeck' ),
			),
			'empty'   => 'none',
			'layouts' => $paged,
		);
		$o['folders_open'] = array(
			'type'    => 'flag',
			'group'   => 'layout',
			'label'   => __( 'Start with folders open', 'filedeck' ),
			'layouts' => array( 'folders' ),
		);
		$o['folder_nav'] = array(
			'type'    => 'choice',
			'group'   => 'layout',
			'label'   => __( 'Folder browsing', 'filedeck' ),
			'help'    => __( 'Open one folder at a time, with a path to step back up, instead of one expanding tree. Searching still shows every match.', 'filedeck' ),
			'choices' => array(
				'tree'   => __( 'Expanding tree', 'filedeck' ),
				'browse' => __( 'One folder at a time, with a path', 'filedeck' ),
			),
			'default' => 'tree',
			'layouts' => array( 'folders' ),
		);
		$o['per_page'] = array(
			'type'    => 'number',
			'group'   => 'layout',
			'label'   => __( 'Documents per page', 'filedeck' ),
			'min'     => 1,
			'max'     => 500,
			'layouts' => $paged,
			'unless'  => $grouped,
		);
		$o['pagination_mode'] = array(
			'type'    => 'choice',
			'group'   => 'layout',
			'label'   => __( 'Paging', 'filedeck' ),
			'choices' => array(
				'numbers'  => __( 'Page numbers', 'filedeck' ),
				'loadmore' => __( '"Load more" button', 'filedeck' ),
				'infinite' => __( 'Infinite scroll', 'filedeck' ),
			),
			'layouts' => $paged,
			'unless'  => $grouped,
		);
		$o['show_page_length'] = array(
			'type'    => 'flag',
			'group'   => 'layout',
			'label'   => __( 'Let visitors choose how many per page', 'filedeck' ),
			'layouts' => $paged,
			'unless'  => $grouped,
		);
		$o['height'] = array(
			'type'    => 'length',
			'group'   => 'layout',
			'label'   => __( 'Fixed height', 'filedeck' ),
			'help'    => __( 'Scroll inside the library instead of the page, e.g. 600px or 70vh. Leave empty for the site\'s setting.', 'filedeck' ),
			'setting' => 'library_height',
		);

		$o['category'] = array(
			'type'     => 'terms',
			'group'    => 'content',
			'label'    => __( 'Only these categories', 'filedeck' ),
			'help'     => __( 'Leave empty to show every category.', 'filedeck' ),
			'taxonomy' => FileDeck_Post_Type::TAX_CAT,
		);
		$o['tag'] = array(
			'type'     => 'terms',
			'group'    => 'content',
			'label'    => __( 'Only these tags', 'filedeck' ),
			'taxonomy' => FileDeck_Post_Type::TAX_TAG,
		);
		$o['sort_by'] = array(
			'type'    => 'choice',
			'group'   => 'content',
			'label'   => __( 'Sort by', 'filedeck' ),
			'choices' => array(
				'title'      => __( 'Title', 'filedeck' ),
				'date'       => __( 'Date published', 'filedeck' ),
				'modified'   => __( 'Date updated', 'filedeck' ),
				'menu_order' => __( 'Custom order', 'filedeck' ),
			),
		);
		$o['sort_order'] = array(
			'type'    => 'choice',
			'group'   => 'content',
			'label'   => __( 'Order', 'filedeck' ),
			'choices' => array(
				'asc'  => __( 'Ascending (A–Z, oldest first)', 'filedeck' ),
				'desc' => __( 'Descending (Z–A, newest first)', 'filedeck' ),
			),
		);
		$o['period'] = array(
			'type'    => 'choice',
			'group'   => 'content',
			'label'   => __( 'Only recent documents', 'filedeck' ),
			'choices' => array(
				''    => __( 'Any date', 'filedeck' ),
				'7'   => __( 'Last 7 days', 'filedeck' ),
				'30'  => __( 'Last 30 days', 'filedeck' ),
				'90'  => __( 'Last 90 days', 'filedeck' ),
				'365' => __( 'Last 12 months', 'filedeck' ),
			),
			/* translators: %s: a number of days. */
			'custom'  => __( 'Last %s days', 'filedeck' ),
			'default' => '',
		);
		$o['year'] = array(
			'type'    => 'number',
			'group'   => 'content',
			'label'   => __( 'Only documents from year', 'filedeck' ),
			'min'     => 1970,
			'max'     => 2100,
			'default' => '',
		);
		$o['limit'] = array(
			'type'    => 'number',
			'group'   => 'content',
			'label'   => __( 'Show at most', 'filedeck' ),
			'help'    => __( 'The library stops after this many documents. Leave empty to show them all.', 'filedeck' ),
			'min'     => 1,
			'max'     => 10000,
			'default' => '',
		);

		$o['filter_position'] = array(
			'type'    => 'choice',
			'group'   => 'filters',
			'label'   => __( 'Filters', 'filedeck' ),
			'choices' => array(
				'above'    => __( 'Above the library', 'filedeck' ),
				'headings' => __( 'In the column headings', 'filedeck' ),
			),
			'layouts' => array( 'table' ),
			'unless'  => $grouped,
		);
		$o['search_on_click'] = array(
			'type'    => 'flag',
			'group'   => 'filters',
			'label'   => __( 'Clicking a category filters the library', 'filedeck' ),
			'layouts' => $rows,
		);
		$o['show_search'] = array(
			'type'    => 'flag',
			'group'   => 'filters',
			'label'   => __( 'Search box', 'filedeck' ),
			'help'    => __( 'Turned off, a link that carries a search still works and the library says what it is showing.', 'filedeck' ),
			'default' => '1',
			'truth'   => 'bool',
		);
		$o['show_category_filter'] = array(
			'type'    => 'flag',
			'group'   => 'filters',
			'label'   => __( 'Category filter', 'filedeck' ),
			'default' => '1',
			'truth'   => 'bool',
		);
		$o['show_tag_filter'] = array(
			'type'    => 'flag',
			'group'   => 'filters',
			'label'   => __( 'Tag filter', 'filedeck' ),
			'default' => '1',
			'truth'   => 'bool',
		);
		$o['show_year_filter'] = array(
			'type'  => 'flag',
			'group' => 'filters',
			'label' => __( 'Year filter', 'filedeck' ),
			'help'  => __( 'Appears once documents span more than one year.', 'filedeck' ),
		);
		$o['show_period_filter'] = array(
			'type'  => 'flag',
			'group' => 'filters',
			'label' => __( '"Added in the last…" filter', 'filedeck' ),
		);
		$o['show_type_filter'] = array(
			'type'  => 'flag',
			'group' => 'filters',
			'label' => __( 'File type filter', 'filedeck' ),
			'help'  => __( 'PDF, Word, Excel, images and so on, with a count beside each. Appears once the library holds more than one kind of file.', 'filedeck' ),
		);
		$o['show_author_filter'] = array(
			'type'  => 'flag',
			'group' => 'filters',
			'label' => __( 'Author filter', 'filedeck' ),
			'help'  => __( 'Lists the display names of the people who added the documents. Appears once there is more than one.', 'filedeck' ),
		);

		$o['link_style'] = array(
			'type'    => 'choice',
			'group'   => 'downloads',
			'label'   => __( 'Download link', 'filedeck' ),
			'choices' => array(
				'button'           => __( 'Button', 'filedeck' ),
				'button_icon'      => __( 'Button with icon', 'filedeck' ),
				'button_icon_only' => __( 'Icon button', 'filedeck' ),
				'icon'             => __( 'Icon', 'filedeck' ),
				'icon_text'        => __( 'Icon and text', 'filedeck' ),
				'text'             => __( 'Text link', 'filedeck' ),
			),
		);
		$o['dl_text'] = array(
			'type'  => 'text',
			'group' => 'downloads',
			'label' => __( 'Download button text', 'filedeck' ),
		);
		$o['title_link'] = array(
			'type'    => 'choice',
			'group'   => 'downloads',
			'label'   => __( 'Clicking a title', 'filedeck' ),
			'choices' => array(
				'single'   => __( 'Opens the document page', 'filedeck' ),
				'download' => __( 'Downloads the file', 'filedeck' ),
				'none'     => __( 'Does nothing', 'filedeck' ),
			),
			'layouts' => $rows,
		);
		$o['filename_link'] = array(
			'type'    => 'choice',
			'group'   => 'downloads',
			'label'   => __( 'Clicking a filename', 'filedeck' ),
			'choices' => array(
				'none'     => __( 'Does nothing', 'filedeck' ),
				'download' => __( 'Downloads the file', 'filedeck' ),
			),
			'layouts' => $rows,
		);
		$o['new_tab'] = array(
			'type'  => 'flag',
			'group' => 'downloads',
			'label' => __( 'Open files in a new tab', 'filedeck' ),
		);
		$o['enable_preview'] = array(
			'type'  => 'flag',
			'group' => 'downloads',
			'label' => __( 'Preview button', 'filedeck' ),
			'help'  => __( 'PDFs and images preview in the free version; Pro adds Office files, audio and video.', 'filedeck' ),
		);
		$o['image_lightbox'] = array(
			'type'    => 'flag',
			'group'   => 'downloads',
			'label'   => __( 'Open images in a lightbox', 'filedeck' ),
			'help'    => __( 'For the image column.', 'filedeck' ),
			'layouts' => $rows,
		);
		$o['enable_multi_download'] = array(
			'type'  => 'flag',
			'group' => 'downloads',
			'label' => __( 'Select several and download a ZIP', 'filedeck' ),
			'tier'  => 'pro',
		);
		$o['enable_share'] = array(
			'type'  => 'flag',
			'group' => 'downloads',
			'label' => __( 'Share buttons', 'filedeck' ),
			'tier'  => 'pro',
		);
		$o['hide_protected'] = array(
			'type'  => 'flag',
			'group' => 'downloads',
			'label' => __( 'Hide documents the visitor cannot open', 'filedeck' ),
			'help'  => __( 'Otherwise they are listed with a lock, so people know to sign in.', 'filedeck' ),
		);
		$o['sign_in'] = array(
			'type'    => 'choice',
			'group'   => 'downloads',
			'label'   => __( 'Sign-in link for signed-out visitors', 'filedeck' ),
			'help'    => __( 'Shown above the library. Automatic means when a document is locked, or when the library shows a members-only category.', 'filedeck' ),
			'empty'   => 'auto',
			'choices' => array(
				'auto'   => __( 'Automatic', 'filedeck' ),
				'always' => __( 'Always (a members’ library)', 'filedeck' ),
				'never'  => __( 'Never', 'filedeck' ),
			),
			'tier'    => 'pro',
		);

		$o['style_preset'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Style', 'filedeck' ),
			'help'    => __( '“Match my theme” uses your theme\'s colours. One too faint to read is swapped for your theme\'s text colour.', 'filedeck' ),
			'empty'   => 'standard',
			'control' => 'cards',
			'choices' => array(
				'standard'    => __( 'Standard', 'filedeck' ),
				'match-theme' => __( 'Match my theme', 'filedeck' ),
				'minimal'     => __( 'Minimal', 'filedeck' ),
				'bordered'    => __( 'Bordered', 'filedeck' ),
				'compact'     => __( 'Compact', 'filedeck' ),
			),
		);
		$o['color_scheme'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Colour scheme', 'filedeck' ),
			'empty'   => 'light',
			'choices' => array(
				'light' => __( 'Light', 'filedeck' ),
				'dark' => __( 'Dark', 'filedeck' ),
				'auto' => __( 'Follow the visitor\'s device', 'filedeck' ),
			),
		);
		$o['accent_color'] = array(
			'type'  => 'color',
			'group' => 'appearance',
			'label' => __( 'Accent colour', 'filedeck' ),
		);
		$o['surface_color'] = array(
			'type'  => 'color',
			'group' => 'appearance',
			'label' => __( 'Background colour', 'filedeck' ),
		);
		$o['text_color'] = array(
			'type'  => 'color',
			'group' => 'appearance',
			'label' => __( 'Text colour', 'filedeck' ),
		);
		$o['corners'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Corners', 'filedeck' ),
			'empty'   => 'default',
			'choices' => array(
				'square'  => __( 'Square', 'filedeck' ),
				'slight'  => __( 'Slightly rounded', 'filedeck' ),
				'default' => __( 'Rounded', 'filedeck' ),
				'round'   => __( 'Very rounded', 'filedeck' ),
			),
		);
		$o['spacing'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Spacing', 'filedeck' ),
			'empty'   => 'default',
			'choices' => array(
				'compact'  => __( 'Compact', 'filedeck' ),
				'default'  => __( 'Standard', 'filedeck' ),
				'spacious' => __( 'Spacious', 'filedeck' ),
			),
		);
		$o['lines'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Lines', 'filedeck' ),
			'help'    => __( 'Around the library and between its rows. Search boxes and menus keep theirs.', 'filedeck' ),
			'empty'   => 'default',
			'choices' => array(
				'none'    => __( 'None', 'filedeck' ),
				'default' => __( 'Standard', 'filedeck' ),
				'strong'  => __( 'Stronger', 'filedeck' ),
			),
		);
		$o['shadow'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Shadow', 'filedeck' ),
			'empty'   => 'default',
			'choices' => array(
				'none'    => __( 'None', 'filedeck' ),
				'default' => __( 'Soft', 'filedeck' ),
				'raised'  => __( 'Raised', 'filedeck' ),
			),
		);
		$o['font'] = array(
			'type'    => 'choice',
			'group'   => 'appearance',
			'label'   => __( 'Font', 'filedeck' ),
			'empty'   => 'inherit',
			'choices' => array_merge(
				array(
					'inherit' => __( 'Your theme\'s font', 'filedeck' ),
					'system'  => __( 'System font', 'filedeck' ),
					'serif'   => __( 'Serif', 'filedeck' ),
					'mono'    => __( 'Monospace', 'filedeck' ),
				),
				self::theme_fonts()
			),
		);
		$o['wrap'] = array(
			'type'    => 'flag',
			'group'   => 'appearance',
			'label'   => __( 'Wrap long text', 'filedeck' ),
			'help'    => __( 'Off keeps each row on one line and scrolls sideways on small screens.', 'filedeck' ),
			'default' => '1',
			'truth'   => 'bool',
			'layouts' => $rows,
		);

		$o['empty_message'] = array(
			'type'  => 'text',
			'group' => 'messages',
			'label' => __( 'When there are no documents', 'filedeck' ),
		);
		$o['empty_filtered_message'] = array(
			'type'  => 'text',
			'group' => 'messages',
			'label' => __( 'When a search or filter matches nothing', 'filedeck' ),
		);
		$o['empty_link_text'] = array(
			'type'  => 'text',
			'group' => 'messages',
			'label' => __( 'Link under the message', 'filedeck' ),
		);
		$o['empty_link_url'] = array(
			'type'  => 'url',
			'group' => 'messages',
			'label' => __( 'Link address', 'filedeck' ),
		);

		$o['include'] = array(
			'type'    => 'ids',
			'group'   => 'advanced',
			'label'   => __( 'Only these document IDs', 'filedeck' ),
			'default' => '',
		);
		$o['exclude'] = array(
			'type'    => 'ids',
			'group'   => 'advanced',
			'label'   => __( 'Leave out these document IDs', 'filedeck' ),
			'default' => '',
		);
		$o['scroll_offset'] = array(
			'type'    => 'number',
			'group'   => 'advanced',
			'label'   => __( 'Space for a sticky header (px)', 'filedeck' ),
			'help'    => __( 'When paging scrolls back to the top of the library, stop this far below the top of the window.', 'filedeck' ),
			'min'     => 0,
			'max'     => 1000,
			'default' => '',
		);
		$o['stable_columns'] = array(
			'type'    => 'flag',
			'group'   => 'advanced',
			'label'   => __( 'Keep column widths steady while filtering', 'filedeck' ),
			'default' => '1',
			'truth'   => 'bool',
			'layouts' => array( 'table' ),
			'unless'  => $grouped,
		);
		$o['stable_height'] = array(
			'type'    => 'flag',
			'group'   => 'advanced',
			'label'   => __( 'Keep the library\'s height steady while filtering', 'filedeck' ),
			'default' => '0',
			'truth'   => 'bool',
			'layouts' => array( 'table' ),
			'unless'  => $grouped,
		);

		foreach ( $o as $key => $opt ) {
			$o[ $key ] = array_merge(
				array(
					'help'  => '',
					'tier'  => 'free',
					'truth' => 'empty',
				),
				$opt
			);
		}

		/**
		 * Filter the library builder's option schema. Removing an option hides
		 * its control; values for it are then reported as unknown on import.
		 *
		 * @param array $options Option definitions keyed by shortcode attribute.
		 */
		return (array) apply_filters( 'filedeck_library_options', $o );
	}

	/**
	 * Whether an option does anything in this build, for this licence.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	public static function available( $key ) {
		if ( 'enable_multi_download' === $key ) {
			return (bool) apply_filters( 'filedeck_supports_zip', false ) && class_exists( 'ZipArchive' );
		}
		if ( 'enable_share' === $key ) {
			return (bool) apply_filters( 'filedeck_supports_share', false ) && class_exists( 'FileDeck_Share' );
		}
		return true;
	}

	/**
	 * The value each option takes when a library does not set it, as the
	 * strings the builder works in.
	 *
	 * @param bool $factory True for a fresh install's defaults (what a visitor
	 *                      copying a setup from getfiledeck.com will get), false
	 *                      for this site's saved settings.
	 * @return array<string,string>
	 */
	public static function baseline( $factory = false ) {
		$settings = $factory ? FileDeck_Settings::defaults() : FileDeck_Settings::get();
		$out      = array();
		foreach ( self::schema() as $key => $opt ) {
			if ( isset( $opt['setting'] ) ) {
				$value = isset( $settings[ $opt['setting'] ] ) ? $settings[ $opt['setting'] ] : '';
			} elseif ( array_key_exists( 'default', $opt ) ) {
				$value = $opt['default'];
			} else {
				$value = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
			}
			$value = self::as_string( $opt, $value );
			if ( '' === $value && isset( $opt['empty'] ) ) {
				$value = $opt['empty'];
			}
			// A Pro option is off wherever it cannot run: in a build or on a
			// licence without it, and on a fresh install measured from
			// getfiledeck.com (most of those are free).
			if ( 'pro' === $opt['tier'] && 'flag' === $opt['type'] && ( $factory || ! self::available( $key ) ) ) {
				$value = '0';
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * A stored setting as the builder's string form.
	 *
	 * @param array $opt   Option definition.
	 * @param mixed $value Stored value.
	 * @return string
	 */
	protected static function as_string( $opt, $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ',', array_map( 'strval', $value ) );
		}
		if ( 'flag' === $opt['type'] ) {
			return empty( $value ) ? '0' : '1';
		}
		return (string) $value;
	}

	/**
	 * Validate builder or shortcode input.
	 *
	 * Empty values mean "not set" and are dropped quietly. Everything else is
	 * either kept (in canonical form) or reported in `skipped` with a reason, so
	 * an import can say what it did not carry over instead of losing it.
	 *
	 * @param array $raw  Attribute => value (shortcode spellings and aliases ok).
	 * @param array $args {
	 *     Optional.
	 *     @type bool $check_terms Report category/tag slugs this site does not have (default true).
	 *     @type bool $check_tier  Report options this build/licence cannot use (default true).
	 * }
	 * @return array{values: array<string,string>, skipped: array<int,array{key:string,value:string,reason:string}>}
	 */
	public static function sanitize( $raw, $args = array() ) {
		$args    = wp_parse_args(
			$args,
			array(
				'check_terms' => true,
				'check_tier'  => true,
			)
		);
		$schema  = self::schema();
		$values  = array();
		$skipped = array();

		$skip = static function ( $key, $value, $reason ) use ( &$skipped ) {
			$skipped[] = array(
				'key'    => (string) $key,
				'value'  => is_scalar( $value ) ? (string) $value : '',
				'reason' => $reason,
			);
		};

		foreach ( (array) $raw as $key => $value ) {
			$key = strtolower( trim( (string) $key ) );
			if ( isset( self::ALIASES[ $key ] ) ) {
				$key = self::ALIASES[ $key ];
			}
			if ( ! is_scalar( $value ) ) {
				$skip( $key, '', 'invalid' );
				continue;
			}
			$value = trim( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			if ( in_array( $key, self::NEVER, true ) ) {
				$skip( $key, $value, 'never' );
				continue;
			}
			if ( ! isset( $schema[ $key ] ) ) {
				$skip( $key, $value, 'unknown' );
				continue;
			}
			$opt   = $schema[ $key ];
			$clean = self::clean( $opt, $value, $args, $key, $skip );
			if ( null === $clean ) {
				continue;
			}
			if ( $args['check_tier'] && 'pro' === $opt['tier'] && '1' === $clean && ! self::available( $key ) ) {
				$skip( $key, $value, 'pro' );
				continue;
			}
			$values[ $key ] = $clean;
		}

		// Schema order, so the same settings always write the same shortcode.
		$ordered = array();
		foreach ( array_keys( $schema ) as $key ) {
			if ( isset( $values[ $key ] ) ) {
				$ordered[ $key ] = $values[ $key ];
			}
		}

		return array(
			'values'  => $ordered,
			'skipped' => $skipped,
		);
	}

	/**
	 * Validate one value. Returns the canonical string, or null after
	 * reporting why it was not kept.
	 *
	 * @param array    $opt   Option definition.
	 * @param string   $value Non-empty trimmed value.
	 * @param array    $args  sanitize() args.
	 * @param string   $key   Option key.
	 * @param callable $skip  Reporter: ( key, value, reason ).
	 * @return string|null
	 */
	protected static function clean( $opt, $value, $args, $key, $skip ) {
		switch ( $opt['type'] ) {
			case 'choice':
				foreach ( array_keys( $opt['choices'] ) as $choice ) {
					if ( 0 === strcasecmp( (string) $choice, $value ) ) {
						return (string) $choice;
					}
				}
				// A number of days the menu does not list ("period" accepts any).
				if ( isset( $opt['custom'] ) && preg_match( '/^\d{1,5}$/', $value ) && (int) $value > 0 ) {
					return (string) (int) $value;
				}
				$skip( $key, $value, 'invalid' );
				return null;

			case 'flag':
				// Read the value the way the renderer will, so the preview and
				// the import show what this shortcode really does: most flags
				// are tested with !empty() ("false" is on), a few with
				// wp_validate_boolean() ("false" is off).
				if ( 'bool' === $opt['truth'] ) {
					return wp_validate_boolean( $value ) ? '1' : '0';
				}
				return '0' === $value ? '0' : '1';

			case 'number':
				if ( ! preg_match( '/^-?\d+$/', $value ) ) {
					$skip( $key, $value, 'invalid' );
					return null;
				}
				$n = (int) $value;
				// limit="0" is the renderer's "no limit" — the same as not
				// setting it, so it is dropped rather than clamped to 1.
				if ( 'limit' === $key && $n <= 0 ) {
					return null;
				}
				if ( 'year' === $key && ( $n < $opt['min'] || $n > $opt['max'] ) ) {
					$skip( $key, $value, 'invalid' );
					return null;
				}
				$kept = max( (int) $opt['min'], min( (int) $opt['max'], $n ) );
				if ( $kept !== $n ) {
					$skip( $key, $value, 'clamped' );
				}
				return (string) $kept;

			case 'text':
				$text = trim( str_replace( self::UNSAFE, '', sanitize_text_field( $value ) ) );
				$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_TEXT ) : substr( $text, 0, self::MAX_TEXT );
				return '' === $text ? null : $text;

			case 'url':
				$url = esc_url_raw( str_replace( self::UNSAFE, '', $value ), array( 'http', 'https' ) );
				if ( '' === $url ) {
					$skip( $key, $value, 'invalid' );
					return null;
				}
				return $url;

			case 'color':
				$hex = sanitize_hex_color( $value );
				if ( ! $hex ) {
					$skip( $key, $value, 'invalid' );
					return null;
				}
				return strtolower( $hex );

			case 'length':
				if ( ! preg_match( '/^\d+(\.\d+)?(px|rem|em|vh|%)$/', $value ) ) {
					$skip( $key, $value, 'invalid' );
					return null;
				}
				return $value;

			case 'columns':
				$keep = array();
				foreach ( array_map( 'trim', explode( ',', $value ) ) as $token ) {
					if ( '' === $token || in_array( $token, $keep, true ) ) {
						continue;
					}
					if ( self::valid_column( $token ) ) {
						$keep[] = $token;
					} else {
						$skip( $key, $token, 'column' );
					}
				}
				return $keep ? implode( ',', $keep ) : null;

			case 'terms':
				$keep = array();
				foreach ( array_map( 'trim', explode( ',', $value ) ) as $slug ) {
					$slug = sanitize_title( $slug );
					if ( '' === $slug || in_array( $slug, $keep, true ) ) {
						continue;
					}
					if ( $args['check_terms'] && ! term_exists( $slug, $opt['taxonomy'] ) ) {
						$skip( $key, $slug, 'term' );
						continue;
					}
					$keep[] = $slug;
				}
				return $keep ? implode( ',', $keep ) : null;

			case 'ids':
				$ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $value ) ) ) ) );
				if ( ! $ids ) {
					$skip( $key, $value, 'invalid' );
					return null;
				}
				return implode( ',', $ids );
		}

		$skip( $key, $value, 'invalid' );
		return null;
	}

	/**
	 * Whether a column token is one the renderer can show safely: a built-in
	 * column, a registered taxonomy, or a custom field that is not protected
	 * (underscore) meta.
	 *
	 * @param string $token Column token.
	 * @return bool
	 */
	public static function valid_column( $token ) {
		if ( 'select' !== $token && isset( FileDeck_Render::standard_columns()[ $token ] ) ) {
			return true;
		}
		if ( preg_match( '/^tax:([a-zA-Z0-9_\-]+)$/', $token, $m ) ) {
			return taxonomy_exists( $m[1] );
		}
		if ( preg_match( '/^cf:([a-zA-Z0-9][a-zA-Z0-9_\-]*)$/', $token, $m ) ) {
			return ! is_protected_meta( $m[1], 'post' );
		}
		return false;
	}

	/**
	 * Write the shortcode for a set of sanitized values.
	 *
	 * @param array<string,string>      $values   Output of sanitize()['values'].
	 * @param array<string,string>|null $baseline When given, values equal to it
	 *                                            are left out (they are the default).
	 * @return string
	 */
	public static function to_shortcode( $values, $baseline = null ) {
		$parts = array();
		foreach ( self::schema() as $key => $opt ) {
			if ( ! isset( $values[ $key ] ) || '' === $values[ $key ] ) {
				continue;
			}
			if ( is_array( $baseline ) && isset( $baseline[ $key ] ) && $baseline[ $key ] === $values[ $key ] ) {
				continue;
			}
			$parts[] = $key . '="' . str_replace( self::UNSAFE, '', $values[ $key ] ) . '"';
		}
		return '[filedeck' . ( $parts ? ' ' . implode( ' ', $parts ) : '' ) . ']';
	}

	/**
	 * Read the attributes of the first [filedeck] shortcode in a string.
	 *
	 * @param string $text Text holding a shortcode.
	 * @return array|null Attributes, or null when there is no [filedeck] shortcode.
	 */
	public static function parse_shortcode( $text ) {
		$text = (string) $text;
		if ( strlen( $text ) > 4000 ) {
			return null;
		}
		$pattern = get_shortcode_regex( array( 'filedeck' ) );
		if ( ! preg_match( '/' . $pattern . '/s', $text, $m ) ) {
			return null;
		}
		$atts = shortcode_parse_atts( $m[3] );
		return is_array( $atts ) ? $atts : array();
	}

	/**
	 * The schema in the shape the builder script reads.
	 *
	 * @return array
	 */
	public static function client_schema() {
		$out = array();
		foreach ( self::schema() as $key => $opt ) {
			$item = array(
				'key'       => $key,
				'type'      => $opt['type'],
				'group'     => $opt['group'],
				'label'     => $opt['label'],
				'help'      => $opt['help'],
				'tier'      => $opt['tier'],
				'available' => self::available( $key ),
			);
			if ( isset( $opt['choices'] ) ) {
				$item['choices'] = array();
				foreach ( $opt['choices'] as $value => $label ) {
					$item['choices'][] = array( (string) $value, $label );
				}
			}
			if ( isset( $opt['layouts'] ) ) {
				$item['layouts'] = array_values( $opt['layouts'] );
			}
			if ( isset( $opt['min'] ) ) {
				$item['min'] = $opt['min'];
				$item['max'] = $opt['max'];
			}
			if ( isset( $opt['taxonomy'] ) ) {
				$item['taxonomy'] = $opt['taxonomy'];
			}
			if ( isset( $opt['unless'] ) ) {
				$item['unless'] = $opt['unless'];
			}
			if ( isset( $opt['custom'] ) ) {
				$item['custom'] = $opt['custom'];
			}
			if ( isset( $opt['control'] ) ) {
				$item['control'] = $opt['control'];
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * A category/tag list for the builder's term pickers.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int,array{0:string,1:string}> [slug, name] pairs.
	 */
	public static function term_choices( $taxonomy ) {
		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => 300,
			'orderby'    => 'name',
		);
		// Restricted categories (client areas, role and password categories)
		// keep their names from anyone who cannot manage the site, as on the
		// REST API, term search and the sitemap.
		if ( FileDeck_Post_Type::TAX_CAT === $taxonomy && ! current_user_can( 'manage_options' ) ) {
			$hidden = FileDeck_Access::hidden_category_ids();
			if ( $hidden ) {
				$args['exclude'] = $hidden;
			}
		}
		$terms = get_terms( $args );
		$out = array();
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$out[] = array( $term->slug, $term->name );
			}
		}
		return $out;
	}
}
