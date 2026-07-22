<?php
/**
 * License / edition gate.
 *
 * Single source of truth for "is this the Pro edition, with an active
 * licence?". Every Pro feature checks FileDeck_License::is_pro() so the
 * free/Pro line lives in one place.
 *
 * Two independent mechanisms keep Pro features out of free installs:
 *
 *  1. Build-time stripping — the free wordpress.org build has the Pro
 *     files removed entirely (Freemius premium-only build). Those
 *     features never exist there, so this gate is never consulted.
 *  2. Runtime licence check — in the Pro build, is_pro() must still
 *     return false when the licence is inactive or expired. That is what
 *     this class provides.
 *
 * Without an active licence is_pro() is false (free edition). The live
 * demo (getfiledeck.com) defines FILEDECK_IS_PRO=true to show every
 * feature without a licence; the 'filedeck_is_pro' filter has final say.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Edition gate.
 */
class FileDeck_License {

	/**
	 * Whether Pro features should be active.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		// Explicit override wins. Our own demo (getfiledeck.com) defines
		// FILEDECK_IS_PRO=true so it keeps showing every Pro feature without a
		// licence; tests use it to exercise both editions.
		if ( defined( 'FILEDECK_IS_PRO' ) ) {
			return (bool) FILEDECK_IS_PRO;
		}

		// Freemius is the source of truth: premium code is usable when the
		// site has an active/trial licence (or is a paying customer). The SDK
		// ships in every build, so filedeck_fs() should always exist; if it somehow
		// doesn't, fail closed to the free edition.
		$pro = function_exists( 'filedeck_fs' ) && (bool) filedeck_fs()->can_use_premium_code();

		return (bool) apply_filters( 'filedeck_is_pro', $pro );
	}

	/**
	 * Whether the AI tier is active.
	 *
	 * The AI features (semantic search, Ask this library, related documents,
	 * duplicate catch, AI enrichment) are a paid tier ABOVE Pro — a $59 Pro
	 * licence must NOT unlock them. This checks the Freemius "ai" plan on top
	 * of the Pro gate.
	 *
	 * Overrides: FILEDECK_IS_AI constant wins; our demo defines FILEDECK_IS_PRO
	 * (forced-pro), which also lights up AI so the demo shows every feature;
	 * the 'filedeck_is_ai' filter has the final say (used by the test suite).
	 *
	 * @return bool
	 */
	public static function is_ai() {
		if ( defined( 'FILEDECK_IS_AI' ) ) {
			return (bool) FILEDECK_IS_AI;
		}

		// AI requires Pro at minimum.
		$ai = self::is_pro();

		// A real Pro install is only AI if its plan is the AI tier. The demo
		// (FILEDECK_IS_PRO defined) skips this so it shows everything.
		if ( $ai && ! defined( 'FILEDECK_IS_PRO' ) && function_exists( 'filedeck_fs' ) ) {
			$ai = (bool) filedeck_fs()->is_plan( 'ai', true );
		}

		return (bool) apply_filters( 'filedeck_is_ai', $ai );
	}
}
