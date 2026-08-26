<?php
/**
 * Single document page: appends file meta and a download button
 * to the document content.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Single document display.
 */
class FileDeck_Single {

	/**
	 * Hook registrations.
	 */
	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'append_download' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'schema' ) );
	}

	/**
	 * Emit DigitalDocument JSON-LD on a single document page (Pro).
	 *
	 * Productizes the GEO/SEO pitch: search engines and AI answer engines get a
	 * structured description of the document. Restricted documents are skipped
	 * entirely so a private title or excerpt never leaks into page markup.
	 */
	public static function schema() {
		if ( ! is_singular( FileDeck_Post_Type::POST_TYPE ) || ! is_main_query() ) {
			return;
		}
		$data = self::schema_data( get_queried_object_id() );
		if ( null === $data ) {
			return;
		}
		wp_print_inline_script_tag( (string) wp_json_encode( $data ), array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Build the DigitalDocument JSON-LD for a document, or null when it must not
	 * be emitted (free tier, missing doc, or restricted).
	 *
	 * @param int $post_id Document ID.
	 * @return array|null
	 */
	public static function schema_data( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! apply_filters( 'filedeck_supports_schema', false ) ) {
			return null; // Structured-data output ships with the premium build.
		}
		if ( ! $post_id || ! FileDeck_Access::can_view( $post_id ) ) {
			return null; // Never expose restricted documents in structured data.
		}
		if ( post_password_required( $post_id ) ) {
			return null; // A password-protected document's title/excerpt is not public.
		}

		$type = (string) get_post_meta( $post_id, '_filedeck_file_type', true );
		$size = (int) get_post_meta( $post_id, '_filedeck_file_size', true );

		// Evergreen /d/{slug} URL is the stable canonical target when available.
		$url = class_exists( 'FileDeck_Supersede' )
			? FileDeck_Supersede::evergreen_url( $post_id )
			: get_permalink( $post_id );
		if ( ! $url ) {
			$url = get_permalink( $post_id );
		}

		$desc = has_excerpt( $post_id )
			? get_the_excerpt( $post_id )
			: wp_trim_words( wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) ), 40 );

		$data = array(
			'@context'      => 'https://schema.org',
			'@type'         => 'DigitalDocument',
			'name'          => wp_strip_all_tags( get_the_title( $post_id ) ),
			'url'           => $url,
			'datePublished' => get_the_date( 'c', $post_id ),
			'dateModified'  => get_the_modified_date( 'c', $post_id ),
		);
		if ( $desc ) {
			$data['description'] = wp_strip_all_tags( $desc );
		}
		if ( $type ) {
			$data['encodingFormat'] = self::mime_for_ext( $type );
		}
		if ( $size > 0 ) {
			$data['contentSize'] = size_format( (float) $size, $size < MB_IN_BYTES ? 0 : 1 );
		}

		return $data;
	}

	/**
	 * Best-effort MIME type for a file extension (for encodingFormat).
	 *
	 * @param string $ext Lowercase extension.
	 * @return string
	 */
	protected static function mime_for_ext( $ext ) {
		$t = wp_check_filetype( 'x.' . $ext );
		return $t['type'] ? $t['type'] : $ext;
	}

	/**
	 * Append the document meta bar + download button on single document pages.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function append_download( $content ) {
		if ( ! is_singular( FileDeck_Post_Type::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post_id = get_the_ID();

		if ( ! FileDeck_Access::can_view( $post_id ) ) {
			return $content . '<p class="fdk-single-restricted"><span class="fdk-lock">&#128274;</span> ' . esc_html__( 'This document is restricted.', 'filedeck' ) . '</p>';
		}

		// Native WordPress post password. When it hasn't been entered the theme
		// renders the password form as $content — do NOT append a download link
		// below it: a protected doc's link is a SIGNED url, and FileDeck_REST::
		// validate() skips the password check for signed links, so appending it
		// here would hand out the file without the password ever being entered.
		if ( post_password_required( $post_id ) ) {
			return $content;
		}

		// Document lifecycle. Every library surface hides an expired document
		// and the download route answers 410 for both of these — but the single
		// page went on drawing a Download button, so the one surface a visitor
		// could still reach the document through offered a button that could
		// only ever fail.
		//
		// lifecycle_state(), not validate(): validate() fires the refusal
		// action, FileDeck_Log writes an audit row for it (throttled to one per
		// document per day), and a page view is not a refusal — it would log
		// one that never happened and use up the slot the real one needs.
		$fdk_state = FileDeck_REST::lifecycle_state( $post_id );
		if ( 'expired' === $fdk_state ) {
			return $content . '<p class="fdk-single-unavailable">' . esc_html__( 'This document has expired and is no longer available for download.', 'filedeck' ) . '</p>';
		}
		if ( 'limit' === $fdk_state ) {
			return $content . '<p class="fdk-single-unavailable">' . esc_html__( 'This document has reached its download limit and is no longer available.', 'filedeck' ) . '</p>';
		}

		$file_id      = (int) get_post_meta( $post_id, '_filedeck_file_id', true );
		$external_url = (string) get_post_meta( $post_id, '_filedeck_external_url', true );

		if ( ! $file_id && ! $external_url ) {
			return $content;
		}

		$type = (string) get_post_meta( $post_id, '_filedeck_file_type', true );
		$size = (int) get_post_meta( $post_id, '_filedeck_file_size', true );

		$meta = array();
		if ( $type ) {
			$meta[] = '<span class="fdk-badge">' . esc_html( strtoupper( $type ) ) . '</span>';
		}
		if ( $size ) {
			$meta[] = '<span>' . esc_html( FileDeck_Post_Type::format_size( $size ) ) . '</span>';
		}

		// Protected files get a signed, expiring link (the signature is itself the
		// authorization, so it bypasses lead capture); everything else uses the
		// plain endpoint.
		$protected = ( $file_id && class_exists( 'FileDeck_Files' ) && FileDeck_Files::is_protected_doc( $post_id ) );
		$dl_url    = $protected ? FileDeck_Files::signed_url( $post_id ) : rest_url( 'filedeck/v1/download/' . $post_id );

		// With a download gate on, a plain endpoint link 403s ("provide your
		// details first", "accept the terms first", …). Route the button through
		// the library's own gate flow: wrap it in a minimal .filedeck root
		// carrying the same data attributes and modals the library renders, so
		// filedeck.js intercepts the click, runs the gate, and then proceeds to
		// the download.
		//
		// Lead capture was originally special-cased here on its own. The terms,
		// form and bot gates refuse the SAME route but had no acceptance UI on
		// this page, so their download button was a permanent dead end — a 403
		// with nothing on the page that could ever satisfy it. Driving all of
		// them off the shared hooks keeps a future gate working here by default.
		$lead_gated = ! $protected && class_exists( 'FileDeck_Leads' ) && FileDeck_Leads::enabled();

		// A signed link is itself the authorization, so a protected document
		// needs no gate UI.
		$gate_data = $protected ? array() : (array) apply_filters( 'filedeck_library_data', array(), array() );
		$gated     = $lead_gated || ! empty( $gate_data );

		$gate_attrs = '';
		foreach ( $gate_data as $gate_key => $gate_value ) {
			$gate_attrs .= sprintf(
				' data-%s="%s"',
				esc_attr( sanitize_key( $gate_key ) ),
				esc_attr( (string) $gate_value )
			);
		}
		if ( $lead_gated ) {
			$gate_attrs .= ' data-leads="1" data-lead-url="' . esc_url( rest_url( 'filedeck/v1/lead' ) ) . '"';
		}

		$root_attrs = $gated
			? ' filedeck" data-layout="table" data-per-page="1"' . $gate_attrs
			: '"';
		$dl_attrs   = $gated
			? sprintf( ' data-doc="%s" data-title="%s"', esc_attr( (string) $post_id ), esc_attr( get_the_title( $post_id ) ) )
			: '';

		$html  = '<div class="fdk-single-download' . $root_attrs . '>';
		$html .= '<p class="fdk-single-meta">' . implode( ' ', $meta ) . '</p>';
		$html .= sprintf(
			'<a class="fdk-dl fdk-dl-button" href="%s"%s>%s</a>',
			esc_url( $dl_url ),
			$dl_attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped attributes.
			esc_html__( 'Download', 'filedeck' )
		);
		if ( $lead_gated ) {
			// Namespaced per render, the same way the library shell does it: the
			// download block can appear more than once on a page (a filter or a
			// template part may print it again), and duplicate ids would break
			// both aria-labelledby and the input labels.
			//
			// No aria-modal="true" here either — see the note in
			// class-filedeck-render.php: the JS sets initial focus and closes on
			// Escape but does not trap Tab or restore focus on close, so
			// asserting an inert background would be a promise the code does not
			// keep. role="dialog" plus the name is the honest subset.
			$uid = 'fdk-' . wp_generate_uuid4();

			$html .= '<div class="fdk-modal fdk-lead-modal" role="dialog" aria-labelledby="' . esc_attr( $uid . '-lead-title' ) . '" hidden>'
				. '<div class="fdk-modal-box">'
				. '<button type="button" class="fdk-modal-close" aria-label="' . esc_attr__( 'Close', 'filedeck' ) . '">&times;</button>'
				. '<h3 id="' . esc_attr( $uid . '-lead-title' ) . '">' . esc_html__( 'Enter your details to download', 'filedeck' ) . '</h3>'
				. '<form class="fdk-lead-form">'
				. '<input type="text" name="name" id="' . esc_attr( $uid . '-lead-name' ) . '" aria-label="' . esc_attr__( 'Name', 'filedeck' ) . '" autocomplete="name" placeholder="' . esc_attr__( 'Name', 'filedeck' ) . '" required />'
				. '<input type="email" name="email" id="' . esc_attr( $uid . '-lead-email' ) . '" aria-label="' . esc_attr__( 'Email', 'filedeck' ) . '" autocomplete="email" placeholder="' . esc_attr__( 'Email', 'filedeck' ) . '" required />'
				. '<button type="submit" class="fdk-dl-button">' . esc_html__( 'Download', 'filedeck' ) . '</button>'
				. '<div class="fdk-lead-msg" aria-live="polite" hidden></div>'
				. '</form></div></div>';
		}
		if ( $gated ) {
			// The terms / form / bot gate modals, from the same hook the library
			// fires — so each gate ships its acceptance UI here automatically.
			ob_start();
			/** This action is documented in includes/class-filedeck-render.php */
			do_action( 'filedeck_library_modals', array() );
			$html .= (string) ob_get_clean();
		}
		$html .= '</div>';

		/**
		 * Filter the single-document download block HTML.
		 *
		 * Lets Pro modules append extra rows (e.g. the file-integrity checksum)
		 * after the download button without re-implementing the access checks.
		 *
		 * @param string $html    Download-block HTML.
		 * @param int    $post_id Document ID.
		 */
		$html = apply_filters( 'filedeck_single_download_html', $html, $post_id );

		return $content . $html;
	}
}
