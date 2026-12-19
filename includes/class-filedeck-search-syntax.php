<?php
/**
 * The search grammar every FileDeck search box shares.
 *
 * - Every word is required, in any order: `march minutes` finds
 *   "Minutes — March 2024".
 * - Quote marks keep words together, in order: `"annual report"`.
 * - OR between two terms accepts either: `invoice OR receipt`.
 * - AND is accepted and changes nothing, since it is the default.
 *
 * OR and AND are operators only in capitals, as in most search engines, so
 * "terms and conditions" still searches for its three words.
 *
 * A query parses into AND-groups of alternatives. A document matches when
 * each group has at least one alternative in its text, matched as a
 * substring (words and phrases alike). The JavaScript twin is parseQuery() in
 * assets/js/filedeck.js; the two must parse alike, or the inline library and
 * server mode would disagree about the same query.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Query parsing and SQL for the shared search grammar.
 */
class FileDeck_Search_Syntax {

	/**
	 * Groups kept from one query. Each group is one more SQL condition, and a
	 * search box has no use for more than this.
	 */
	const MAX_GROUPS = 12;

	/**
	 * Alternatives kept in one OR group.
	 */
	const MAX_ALTERNATIVES = 8;

	/**
	 * Parse a query into AND-groups of alternatives.
	 *
	 * Texts keep the case they were typed in: each caller normalises them the
	 * way its own index was normalised (the metadata blob is folded with
	 * remove_accents(), the content index relies on the column collation).
	 *
	 * @param string $query   The query as typed.
	 * @param int    $min_len Shortest alternative to keep, in characters.
	 * @return array[] List of groups; each a list of [ 'text' => string, 'phrase' => bool ].
	 */
	public static function parse( $query, $min_len = 1 ) {
		// Phones and word processors type curly quotes; they mean the same.
		$query = str_replace( array( "\u{201C}", "\u{201D}", "\u{201E}", "\u{00AB}", "\u{00BB}" ), '"', (string) $query );

		// A quoted run (an unclosed quote runs to the end), or a run of
		// anything that is neither space nor a quote mark.
		preg_match_all( '/"([^"]*)"?|([^\s"]+)/u', $query, $matches, PREG_SET_ORDER );

		$groups  = array();
		$or_next = false;
		foreach ( (array) $matches as $match ) {
			if ( isset( $match[2] ) && '' !== $match[2] ) {
				if ( 'OR' === $match[2] ) {
					// A leading OR has nothing to join, so it is dropped.
					$or_next = (bool) $groups;
					continue;
				}
				if ( 'AND' === $match[2] ) {
					continue;
				}
				$alt = array(
					'text'   => $match[2],
					'phrase' => false,
				);
			} else {
				$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $match[1] ) );
				$alt  = array(
					'text'   => $text,
					'phrase' => true,
				);
			}

			if ( self::length( $alt['text'] ) < max( 1, (int) $min_len ) ) {
				$or_next = false;
				continue;
			}

			if ( $or_next && $groups ) {
				$last = count( $groups ) - 1;
				if ( count( $groups[ $last ] ) < self::MAX_ALTERNATIVES ) {
					$groups[ $last ][] = $alt;
				}
			} elseif ( count( $groups ) < self::MAX_GROUPS ) {
				$groups[] = array( $alt );
			}
			$or_next = false;
		}
		return $groups;
	}

	/**
	 * Every alternative in a parsed query, in the order typed.
	 *
	 * @param array[] $groups Parsed groups.
	 * @return array[] Alternatives.
	 */
	public static function alternatives( $groups ) {
		$out = array();
		foreach ( (array) $groups as $group ) {
			foreach ( (array) $group as $alt ) {
				$out[] = $alt;
			}
		}
		return $out;
	}

	/**
	 * Write parsed groups back out as a query that parses to the same thing.
	 *
	 * @param array[] $groups Parsed groups.
	 * @return string
	 */
	public static function to_string( $groups ) {
		$parts = array();
		foreach ( (array) $groups as $group ) {
			$alts = array();
			foreach ( (array) $group as $alt ) {
				$alts[] = $alt['phrase'] ? '"' . $alt['text'] . '"' : $alt['text'];
			}
			if ( $alts ) {
				$parts[] = implode( ' OR ', $alts );
			}
		}
		return implode( ' ', $parts );
	}

	/**
	 * Whether a text satisfies a parsed query, case-insensitively.
	 *
	 * @param string  $text   Text to test.
	 * @param array[] $groups Parsed groups.
	 * @return bool True when every group has an alternative in the text.
	 */
	public static function matches( $text, $groups ) {
		$text = self::lower( (string) $text );
		foreach ( (array) $groups as $group ) {
			$hit = false;
			foreach ( (array) $group as $alt ) {
				if ( '' !== $alt['text'] && false !== strpos( $text, self::lower( $alt['text'] ) ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A WHERE fragment for parsed groups, matched with LIKE over columns.
	 *
	 * Each group becomes one parenthesised OR of `column LIKE %variant%`, and
	 * the groups are ANDed. An alternative may stand for several strings
	 * (synonyms, or a folded form), which $expand supplies.
	 *
	 * @param array[]       $groups  Parsed groups.
	 * @param string[]      $columns Trusted, code-defined column expressions.
	 * @param callable|null $expand  Maps an alternative's text to the strings to
	 *                               LIKE for it; defaults to the text itself.
	 * @return array [ string $sql, array $params ]; $sql is '' when nothing
	 *               remains to match.
	 */
	public static function like_sql( $groups, $columns, $expand = null ) {
		global $wpdb;
		$where  = array();
		$params = array();
		foreach ( (array) $groups as $group ) {
			$ors = array();
			foreach ( (array) $group as $alt ) {
				$variants = $expand ? (array) call_user_func( $expand, $alt['text'] ) : array( $alt['text'] );
				foreach ( array_unique( array_filter( array_map( 'strval', $variants ), 'strlen' ) ) as $variant ) {
					foreach ( (array) $columns as $column ) {
						$ors[]    = $column . ' LIKE %s';
						$params[] = '%' . $wpdb->esc_like( $variant ) . '%';
					}
				}
			}
			if ( $ors ) {
				$where[] = '(' . implode( ' OR ', $ors ) . ')';
			}
		}
		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Lowercase, multibyte-aware where the extension is loaded.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Length in characters, multibyte-aware where the extension is loaded.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	protected static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}
}
