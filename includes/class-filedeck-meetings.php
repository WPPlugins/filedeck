<?php
/**
 * Meetings (free).
 *
 * The most common thing a FileDeck library holds is the paperwork of a
 * committee: an agenda, the minutes, the papers that went with them. Sites
 * were building that by hand as one category per meeting date. A meeting is
 * that unit, named: a title, a date, and the documents filed under it, each
 * optionally marked as the agenda or the minutes.
 *
 * Deliberately small. A meeting is a term in its own taxonomy, so a document
 * keeps its categories (the committee, the year) and gains a meeting next to
 * them. The library shows them with group_by="meeting": a titled section per
 * meeting, newest first, agenda then minutes then the papers.
 *
 * Nothing here decides who may see a document. A row carries its meeting only
 * for a viewer who may open that document, so a meeting whose documents a
 * visitor cannot open has no section and its name is never printed.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meetings.
 */
class FileDeck_Meetings {

	const TAX       = 'filedeck_meeting';
	const DATE_META = '_filedeck_meeting_date';
	const ROLE_META = '_filedeck_meeting_role';

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 11 );
		add_filter( 'filedeck_doc_row', array( __CLASS__, 'row' ), 10, 2 );
		add_filter( 'filedeck_title_suffix', array( __CLASS__, 'title_badge' ), 10, 2 );

		add_action( self::TAX . '_add_form_fields', array( __CLASS__, 'add_field' ) );
		add_action( self::TAX . '_edit_form_fields', array( __CLASS__, 'edit_field' ), 10, 1 );
		add_action( 'created_' . self::TAX, array( __CLASS__, 'save_field' ) );
		add_action( 'edited_' . self::TAX, array( __CLASS__, 'save_field' ) );
		add_filter( 'manage_edit-' . self::TAX . '_columns', array( __CLASS__, 'columns' ) );
		add_filter( 'manage_' . self::TAX . '_custom_column', array( __CLASS__, 'column' ), 10, 3 );

		add_action( 'filedeck_metabox_controls', array( __CLASS__, 'metabox' ), 15 );
		add_action( 'filedeck_metabox_save', array( __CLASS__, 'save' ), 15 );
	}

	/**
	 * Register the taxonomy. Not public: a meeting has no archive page of its
	 * own, it is a section of a library.
	 */
	public static function register() {
		register_taxonomy(
			self::TAX,
			FileDeck_Post_Type::POST_TYPE,
			array(
				'labels'             => array(
					'name'          => __( 'Meetings', 'filedeck' ),
					'singular_name' => __( 'Meeting', 'filedeck' ),
					'menu_name'     => __( 'Meetings', 'filedeck' ),
					'add_new_item'  => __( 'Add a meeting', 'filedeck' ),
					'edit_item'     => __( 'Edit meeting', 'filedeck' ),
					'update_item'   => __( 'Update meeting', 'filedeck' ),
					'search_items'  => __( 'Search meetings', 'filedeck' ),
					'not_found'     => __( 'No meetings yet.', 'filedeck' ),
					'back_to_items' => __( '← Go to meetings', 'filedeck' ),
				),
				'hierarchical'       => false,
				'public'             => false,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'show_in_nav_menus'  => false,
				'show_tagcloud'      => false,
				'show_in_quick_edit' => false,
				'show_admin_column'  => true,
				'show_in_rest'       => false,
				// The document screen has its own picker (one meeting, with a
				// role), so the tag-style box would only offer a second, looser way.
				'meta_box_cb'        => false,
				'rewrite'            => false,
				'query_var'          => false,
			)
		);
	}

	/**
	 * The roles a document can play in a meeting.
	 *
	 * @return array<string,string> Role key => label.
	 */
	public static function roles() {
		return array(
			'agenda'  => __( 'Agenda', 'filedeck' ),
			'minutes' => __( 'Minutes', 'filedeck' ),
		);
	}

	/**
	 * A meeting's date as Y-m-d, or '' when none was given.
	 *
	 * @param int $term_id Meeting term ID.
	 * @return string
	 */
	public static function date( $term_id ) {
		return self::clean_date( (string) get_term_meta( (int) $term_id, self::DATE_META, true ) );
	}

	/**
	 * Accept a real Y-m-d date and nothing else.
	 *
	 * @param string $raw Submitted or stored value.
	 * @return string Y-m-d or ''.
	 */
	public static function clean_date( $raw ) {
		$raw = trim( (string) $raw );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $raw : '';
	}

	/**
	 * The heading a meeting's section carries: its date, then its name.
	 *
	 * @param string $name Meeting name.
	 * @param string $date Y-m-d or ''.
	 * @return string
	 */
	public static function heading( $name, $date ) {
		if ( '' === $date ) {
			return $name;
		}
		$shown = date_i18n( (string) get_option( 'date_format', 'j F Y' ), strtotime( $date . ' 12:00:00' ) );
		/* translators: 1: a meeting's date, 2: the meeting's name. */
		return sprintf( __( '%1$s · %2$s', 'filedeck' ), $shown, $name );
	}

	/**
	 * The meeting a document is filed under.
	 *
	 * @param int $post_id Document ID.
	 * @return WP_Term|null
	 */
	public static function of( $post_id ) {
		$terms = get_the_terms( (int) $post_id, self::TAX );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return null;
		}
		return reset( $terms );
	}

	/**
	 * A document's role in its meeting: 'agenda', 'minutes' or ''.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function role( $post_id ) {
		$role = (string) get_post_meta( (int) $post_id, self::ROLE_META, true );
		return isset( self::roles()[ $role ] ) ? $role : '';
	}

	/**
	 * Put the meeting on the document row.
	 *
	 * @param array   $row  Doc row.
	 * @param WP_Post $post Document.
	 * @return array
	 */
	public static function row( $row, $post ) {
		// A locked row shows a title and a padlock. It does not also say
		// which meeting the document went to.
		if ( empty( $row['can_view'] ) ) {
			return $row;
		}
		$term = self::of( $post->ID );
		if ( ! $term ) {
			return $row;
		}
		$row['meeting_id']   = (int) $term->term_id;
		$row['meeting']      = (string) $term->name;
		$row['meeting_slug'] = (string) $term->slug;
		$row['meeting_date'] = self::date( $term->term_id );
		$row['meeting_role'] = self::role( $post->ID );
		return $row;
	}

	/**
	 * "Agenda" / "Minutes" beside the title, as real text.
	 *
	 * @param string $suffix Suffix so far.
	 * @param array  $d      Row data.
	 * @return string
	 */
	public static function title_badge( $suffix, $d ) {
		$roles = self::roles();
		if ( empty( $d['meeting_role'] ) || ! isset( $roles[ $d['meeting_role'] ] ) ) {
			return $suffix;
		}
		return $suffix . ' <span class="fdk-badge fdk-badge-role">' . esc_html( $roles[ $d['meeting_role'] ] ) . '</span>';
	}

	/**
	 * Sort rows into meeting sections: newest meeting first, undated meetings
	 * last by name; inside a meeting the agenda, then the minutes, then the
	 * rest in the order the library gave them.
	 *
	 * Pure: rows in, sections out.
	 *
	 * @param array $docs Doc rows (only those carrying a meeting are used).
	 * @return array[] Each: slug, name, date, heading, rows.
	 */
	public static function sections( $docs ) {
		$sections = array();
		foreach ( (array) $docs as $d ) {
			if ( empty( $d['meeting_id'] ) ) {
				continue;
			}
			$id = (int) $d['meeting_id'];
			if ( ! isset( $sections[ $id ] ) ) {
				$name            = isset( $d['meeting'] ) ? (string) $d['meeting'] : '';
				$date            = isset( $d['meeting_date'] ) ? (string) $d['meeting_date'] : '';
				$sections[ $id ] = array(
					'slug'    => 'meeting-' . ( ! empty( $d['meeting_slug'] ) ? sanitize_title( (string) $d['meeting_slug'] ) : $id ),
					'name'    => $name,
					'date'    => $date,
					'heading' => self::heading( $name, $date ),
					'rows'    => array(),
				);
			}
			$sections[ $id ]['rows'][] = $d;
		}

		$order = array(
			'agenda'  => 0,
			'minutes' => 1,
		);
		foreach ( $sections as $id => $section ) {
			$ranked = array();
			foreach ( $section['rows'] as $i => $d ) {
				$role     = isset( $d['meeting_role'] ) ? (string) $d['meeting_role'] : '';
				$ranked[] = array( isset( $order[ $role ] ) ? $order[ $role ] : 2, $i, $d );
			}
			usort(
				$ranked,
				static function ( $a, $b ) {
					return ( $a[0] === $b[0] ) ? ( $a[1] - $b[1] ) : ( $a[0] - $b[0] );
				}
			);
			$sections[ $id ]['rows'] = array_column( $ranked, 2 );
		}

		uasort(
			$sections,
			static function ( $a, $b ) {
				if ( $a['date'] !== $b['date'] ) {
					if ( '' === $a['date'] ) {
						return 1;
					}
					if ( '' === $b['date'] ) {
						return -1;
					}
					return strcmp( $b['date'], $a['date'] );
				}
				return strnatcasecmp( $a['name'], $b['name'] );
			}
		);
		return array_values( $sections );
	}

	/**
	 * Meetings for the document picker: newest first, undated last.
	 *
	 * @return array[] Each: id, label.
	 */
	public static function choices() {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAX,
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}
		$rows = array();
		foreach ( $terms as $term ) {
			$rows[] = array(
				'meeting_id'   => (int) $term->term_id,
				'meeting'      => (string) $term->name,
				'meeting_date' => self::date( $term->term_id ),
			);
		}
		$out = array();
		foreach ( self::sections( $rows ) as $section ) {
			$out[] = array(
				'id'    => (int) $section['rows'][0]['meeting_id'],
				'label' => $section['heading'],
			);
		}
		return $out;
	}

	/**
	 * Date field on the "Add a meeting" form.
	 */
	public static function add_field() {
		?>
		<div class="form-field">
			<?php wp_nonce_field( 'filedeck_meeting_term', 'filedeck_meeting_nonce' ); ?>
			<label for="fdk-meeting-date"><?php esc_html_e( 'Date', 'filedeck' ); ?></label>
			<input type="date" id="fdk-meeting-date" name="filedeck_meeting_date" value="" />
			<p><?php esc_html_e( 'The day of the meeting. The library lists meetings newest first by this date.', 'filedeck' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Date field on the edit form.
	 *
	 * @param WP_Term $term Meeting.
	 */
	public static function edit_field( $term ) {
		?>
		<tr class="form-field">
			<th scope="row"><label for="fdk-meeting-date"><?php esc_html_e( 'Date', 'filedeck' ); ?></label></th>
			<td>
				<?php wp_nonce_field( 'filedeck_meeting_term', 'filedeck_meeting_nonce' ); ?>
				<input type="date" id="fdk-meeting-date" name="filedeck_meeting_date" value="<?php echo esc_attr( self::date( $term->term_id ) ); ?>" />
				<p class="description"><?php esc_html_e( 'The day of the meeting. The library lists meetings newest first by this date.', 'filedeck' ); ?></p>
				<p class="description"><?php esc_html_e( 'To show meetings on a page, set the library’s Sections to “A section per meeting”, or add group_by="meeting" to the shortcode.', 'filedeck' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the date. The field (and its nonce) is absent when a term is saved
	 * any other way, and then nothing is touched.
	 *
	 * @param int $term_id Meeting term ID.
	 */
	public static function save_field( $term_id ) {
		if ( ! isset( $_POST['filedeck_meeting_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['filedeck_meeting_nonce'] ), 'filedeck_meeting_term' ) ) {
			return;
		}
		if ( ! isset( $_POST['filedeck_meeting_date'] ) || ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$date = self::clean_date( sanitize_text_field( wp_unslash( $_POST['filedeck_meeting_date'] ) ) );
		if ( '' === $date ) {
			delete_term_meta( (int) $term_id, self::DATE_META );
		} else {
			update_term_meta( (int) $term_id, self::DATE_META, $date );
		}
	}

	/**
	 * Meetings screen: a Date column, and no slug (it is never shown).
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			if ( 'slug' === $key || 'description' === $key ) {
				continue;
			}
			$out[ $key ] = $label;
			if ( 'name' === $key ) {
				$out['filedeck_meeting_date'] = __( 'Date', 'filedeck' );
			}
		}
		return $out;
	}

	/**
	 * The Date column's cell.
	 *
	 * @param string $content Cell so far.
	 * @param string $column  Column key.
	 * @param int    $term_id Meeting term ID.
	 * @return string
	 */
	public static function column( $content, $column, $term_id ) {
		if ( 'filedeck_meeting_date' !== $column ) {
			return $content;
		}
		$date = self::date( $term_id );
		return '' === $date ? '—' : esc_html( date_i18n( (string) get_option( 'date_format', 'j F Y' ), strtotime( $date . ' 12:00:00' ) ) );
	}

	/**
	 * The meeting picker in the document box.
	 *
	 * @param WP_Post $post Document.
	 */
	public static function metabox( $post ) {
		$choices = self::choices();
		$current = self::of( $post->ID );
		$role    = self::role( $post->ID );
		$manage  = admin_url( 'edit-tags.php?taxonomy=' . self::TAX . '&post_type=' . FileDeck_Post_Type::POST_TYPE );
		?>
		<p>
			<label for="fdk-meeting"><strong><?php esc_html_e( 'Meeting', 'filedeck' ); ?></strong></label>
			<select id="fdk-meeting" name="filedeck_meeting" class="widefat">
				<option value="0"><?php esc_html_e( 'None', 'filedeck' ); ?></option>
				<?php foreach ( $choices as $choice ) : ?>
					<option value="<?php echo esc_attr( (string) $choice['id'] ); ?>" <?php selected( $current ? (int) $current->term_id : 0, $choice['id'] ); ?>><?php echo esc_html( $choice['label'] ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p>
			<label for="fdk-meeting-role"><?php esc_html_e( 'This document is the meeting’s', 'filedeck' ); ?></label>
			<select id="fdk-meeting-role" name="filedeck_meeting_role" class="widefat">
				<option value="" <?php selected( $role, '' ); ?>><?php esc_html_e( 'Paper or attachment', 'filedeck' ); ?></option>
				<?php foreach ( self::roles() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $role, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p class="description">
			<?php esc_html_e( 'File agendas, minutes and papers under the meeting they belong to. A library set to “A section per meeting” lists them together, newest meeting first.', 'filedeck' ); ?>
			<a href="<?php echo esc_url( $manage ); ?>"><?php esc_html_e( 'Add or edit meetings', 'filedeck' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Save the picker. Runs inside FileDeck_Admin::save_metabox(), which has
	 * checked the nonce and edit_post.
	 *
	 * @param int $post_id Document ID.
	 */
	public static function save( $post_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by FileDeck_Admin::save_metabox before this action fires.
		if ( ! isset( $_POST['filedeck_meeting'] ) ) {
			return;
		}
		$term_id = absint( wp_unslash( $_POST['filedeck_meeting'] ) );
		$role    = isset( $_POST['filedeck_meeting_role'] ) ? sanitize_key( wp_unslash( $_POST['filedeck_meeting_role'] ) ) : '';
		// phpcs:enable
		self::assign( (int) $post_id, $term_id, $role );
	}

	/**
	 * File a document under a meeting (or under none), with a role.
	 *
	 * @param int    $post_id Document ID.
	 * @param int    $term_id Meeting term ID; 0 removes the document from its meeting.
	 * @param string $role    'agenda', 'minutes' or ''.
	 * @return bool Whether the document is now filed under a meeting.
	 */
	public static function assign( $post_id, $term_id, $role = '' ) {
		$post_id = (int) $post_id;
		$term_id = (int) $term_id;
		$term    = $term_id ? get_term( $term_id, self::TAX ) : null;
		if ( ! $term || is_wp_error( $term ) ) {
			wp_set_object_terms( $post_id, array(), self::TAX );
			delete_post_meta( $post_id, self::ROLE_META );
			return false;
		}
		wp_set_object_terms( $post_id, array( $term_id ), self::TAX );
		if ( isset( self::roles()[ $role ] ) ) {
			update_post_meta( $post_id, self::ROLE_META, $role );
		} else {
			delete_post_meta( $post_id, self::ROLE_META );
		}
		return true;
	}
}
