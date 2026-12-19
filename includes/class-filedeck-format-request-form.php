<?php
/**
 * The visitor's side of "Request an accessible version": the link and form on
 * a document page, the messages it answers with, and the formats it offers.
 * FileDeck_Format_Requests decides who may ask, and stores, sends and lists
 * the requests.
 *
 * A file of its own because every string in it reaches visitors, so it is
 * bundled with the front-end translations (ops/i18n/frontend-files.txt); the
 * rest of the feature is the wp-admin screen and the email to the site's
 * team, which stay English until the community translation covers them —
 * and a listed file has ALL of its strings translated.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Accessible-version request form.
 */
class FileDeck_Format_Request_Form {

	/**
	 * The formats a visitor can ask for, key => label. Keys are what is
	 * stored, so a translated label never changes a stored request.
	 *
	 * @return array<string,string>
	 */
	public static function formats() {
		$formats = array(
			'accessible_pdf' => __( 'Accessible PDF', 'filedeck' ),
			'large_print'    => __( 'Large print', 'filedeck' ),
			'plain_text'     => __( 'Plain text', 'filedeck' ),
			'word'           => __( 'Word document', 'filedeck' ),
			'audio'          => __( 'Audio', 'filedeck' ),
			'other'          => __( 'Other', 'filedeck' ),
		);

		/**
		 * Filter the formats offered on the request form (Braille, a
		 * particular language, …). Keys are stored with each request.
		 *
		 * @param array<string,string> $formats Key => label.
		 */
		$filtered = (array) apply_filters( 'filedeck_format_request_formats', $formats );

		$clean = array();
		foreach ( $filtered as $key => $label ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key && is_scalar( $label ) && '' !== trim( (string) $label ) ) {
				$clean[ $key ] = (string) $label;
			}
		}
		return $clean ? $clean : $formats;
	}

	/**
	 * A stored format key's label ('' → the key itself, for a format a
	 * filter has since removed).
	 *
	 * @param string $key Format key.
	 * @return string
	 */
	public static function format_label( $key ) {
		$formats = self::formats();
		return isset( $formats[ $key ] ) ? $formats[ $key ] : (string) $key;
	}

	/**
	 * What a visitor is told, by result code. Codes travel in the
	 * no-JavaScript redirect, so the page can say what happened; the text is
	 * always this whitelist, never anything from the URL.
	 *
	 * @param string $code Result code.
	 * @return string
	 */
	public static function notice_text( $code ) {
		switch ( $code ) {
			case 'sent':
				return __( 'Thank you. Your request has been sent.', 'filedeck' );
			case 'expired':
				return __( 'This page was open too long for the form to be sent. Reload the page and send your request again.', 'filedeck' );
			case 'name':
				return __( 'Please enter your name.', 'filedeck' );
			case 'email':
				return __( 'Please enter a valid email address.', 'filedeck' );
			case 'format':
				return __( 'Please choose a format.', 'filedeck' );
			case 'busy':
				return __( 'Too many requests have been sent from here. Please wait a few minutes and try again.', 'filedeck' );
			case 'unavailable':
				return __( 'This document is not available.', 'filedeck' );
			default:
				return __( 'Your request could not be sent. Please try again.', 'filedeck' );
		}
	}

	/**
	 * The link and its form: a <details> disclosure, so "Request an accessible
	 * version" opens the form with no JavaScript, keyboard and screen reader
	 * included, and the form is a plain POST that works without it too.
	 *
	 * It draws the form for whatever document it is given: deciding who is
	 * offered it is FileDeck_Format_Requests::offered_for()'s job, which
	 * single_html() asks first.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function html( $post_id ) {
		$post_id = (int) $post_id;
		$uid     = 'fdk-format-request-' . $post_id;

		// The no-JavaScript round trip comes back with a result code. Display
		// only: the code picks one of notice_text()'s fixed messages.
		$state = isset( $_GET[ FileDeck_Format_Requests::QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ FileDeck_Format_Requests::QUERY_ARG ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, mapped to a fixed message.
		$sent  = 'sent' === $state;
		$note  = '' !== $state ? self::notice_text( $state ) : '';

		$privacy = function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '';

		$html  = '<details class="fdk-format-request" id="' . esc_attr( $uid ) . '"' . ( '' !== $note ? ' open' : '' ) . '>';
		$html .= '<summary class="fdk-format-request-toggle">' . esc_html__( 'Request an accessible version', 'filedeck' ) . '</summary>';
		$html .= '<div class="fdk-format-request-body">';
		$html .= '<p class="fdk-format-request-intro">' . esc_html__( 'Need this document in a format that works better for you? Tell us which one.', 'filedeck' ) . '</p>';
		// One live region for every outcome: the script writes into it, and
		// the no-JavaScript round trip arrives with it already filled. Never
		// `hidden` — a live region has to be in the accessibility tree before
		// its text changes, or the change is not announced; an empty one
		// takes no room (see filedeck.css).
		$html .= sprintf(
			'<p class="fdk-format-request-msg%1$s" role="status" aria-live="polite" tabindex="-1">%2$s</p>',
			'' === $note ? '' : ( $sent ? ' is-success' : ' is-error' ),
			esc_html( $note )
		);

		$html .= '<form class="fdk-format-request-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $sent ? ' hidden' : '' ) . '>';
		$html .= '<input type="hidden" name="action" value="filedeck_format_request" />';
		$html .= '<input type="hidden" name="filedeck_fr_doc" value="' . esc_attr( (string) $post_id ) . '" />';
		$html .= '<input type="hidden" name="filedeck_fr_nonce" value="' . esc_attr( wp_create_nonce( FileDeck_Format_Requests::nonce_action( $post_id ) ) ) . '" />';

		$html .= '<p class="fdk-format-request-field"><label for="' . esc_attr( $uid . '-name' ) . '">' . esc_html__( 'Your name', 'filedeck' ) . '</label>'
			. '<input type="text" id="' . esc_attr( $uid . '-name' ) . '" name="filedeck_fr_name" autocomplete="name" maxlength="' . esc_attr( (string) FileDeck_Format_Requests::NAME_MAX ) . '" required /></p>';
		$html .= '<p class="fdk-format-request-field"><label for="' . esc_attr( $uid . '-email' ) . '">' . esc_html__( 'Your email', 'filedeck' ) . '</label>'
			. '<input type="email" id="' . esc_attr( $uid . '-email' ) . '" name="filedeck_fr_email" autocomplete="email" maxlength="200" required /></p>';

		$html .= '<p class="fdk-format-request-field"><label for="' . esc_attr( $uid . '-format' ) . '">' . esc_html__( 'Format you need', 'filedeck' ) . '</label>'
			. '<select id="' . esc_attr( $uid . '-format' ) . '" name="filedeck_fr_format" required>'
			. '<option value="">' . esc_html__( 'Choose a format', 'filedeck' ) . '</option>';
		foreach ( self::formats() as $key => $label ) {
			$html .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		$html .= '</select></p>';

		$html .= '<p class="fdk-format-request-field"><label for="' . esc_attr( $uid . '-message' ) . '">' . esc_html__( 'Anything else we should know? (optional)', 'filedeck' ) . '</label>'
			. '<textarea id="' . esc_attr( $uid . '-message' ) . '" name="filedeck_fr_message" rows="3" maxlength="' . esc_attr( (string) FileDeck_Format_Requests::MESSAGE_MAX ) . '"></textarea></p>';

		// Honeypot. Off-screen rather than display:none (some bots skip
		// fields that are not rendered), out of the tab order and hidden from
		// assistive technology, with a name no browser autofills.
		$html .= '<p class="fdk-format-request-hp" aria-hidden="true"><label for="' . esc_attr( $uid . '-hp' ) . '">' . esc_html__( 'Leave this field empty', 'filedeck' ) . '</label>'
			. '<input type="text" id="' . esc_attr( $uid . '-hp' ) . '" name="filedeck_fr_hp" value="" tabindex="-1" autocomplete="off" /></p>';

		$html .= '<p class="fdk-format-request-actions"><button type="submit" class="fdk-format-request-submit wp-element-button">' . esc_html__( 'Send request', 'filedeck' ) . '</button></p>';

		$html .= '<p class="fdk-format-request-privacy">' . esc_html__( 'Your details go to this site’s team so they can reply.', 'filedeck' );
		if ( '' !== $privacy ) {
			$html .= ' <a href="' . esc_url( $privacy ) . '">' . esc_html__( 'Privacy policy', 'filedeck' ) . '</a>';
		}
		$html .= '</p>';

		$html .= '</form></div></details>';

		return $html;
	}

	/**
	 * What filedeck-format-request.js says while it sends the form and after.
	 *
	 * @return array<string,string>
	 */
	public static function script_strings() {
		return array(
			'sending' => __( 'Sending…', 'filedeck' ),
			'sent'    => self::notice_text( 'sent' ),
			'failed'  => self::notice_text( 'failed' ),
		);
	}
}
