<?php
/**
 * The library query's postmeta predicates, as correlated subqueries.
 *
 * WHY THIS EXISTS
 *
 * Every library query has to answer three questions about postmeta: is the
 * document unexpired, does it have something to download, and may this visitor
 * see it. Expressed as a WP_Query `meta_query` each is an OR'd pair of clauses,
 * and that is where it went wrong.
 *
 * WP_Meta_Query puts the meta_key of an OR'd clause in the WHERE, not in the
 * JOIN's ON — and one `NOT EXISTS` clause anywhere in the query turns every
 * INNER JOIN into a LEFT JOIN, which stops the optimiser pushing those WHERE
 * predicates down into the join. The result is an unrestricted
 * `LEFT JOIN wp_postmeta ON (posts.ID = mt.post_id)` per OR'd clause, so the
 * database builds (meta rows per document)^(number of such joins) rows, then
 * GROUP BYs them back down to one row per document — to return 25.
 *
 * Measured at 10,000 documents carrying 4 meta rows each: 160,000 intermediate
 * rows, 386 ms in that single query, ~95% of the whole page-1 render. It grows
 * with the library AND with how much metadata each document carries, which is
 * the worse half — the benchmark's synthetic documents are unusually bare, so a
 * real library is hit harder than the measurement suggests.
 *
 * A correlated `EXISTS (SELECT 1 FROM wp_postmeta WHERE post_id = ... AND
 * meta_key = ...)` asks the same question against the `post_id` index, returns
 * at the first matching row, multiplies nothing, and needs no GROUP BY.
 *
 * The clause vocabulary here is deliberately tiny — the three rules the library
 * actually needs, named — rather than a general meta_query replacement. Callers
 * declare rules in `$query_args[ FileDeck_Query::VAR ]`; this class is the only
 * place that turns them into SQL.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Correlated-subquery WHERE clauses for library queries.
 */
class FileDeck_Query {

	/**
	 * WP_Query var carrying the declared clauses.
	 */
	const VAR = 'filedeck_where';

	/**
	 * Hook the filter.
	 */
	public static function init() {
		add_filter( 'posts_where', array( __CLASS__, 'apply' ), 10, 2 );
	}

	/**
	 * Merge declared clauses into a query args array.
	 *
	 * @param array $query_args WP_Query args.
	 * @param array $clauses    Clauses to add (see apply()).
	 * @return array
	 */
	public static function add( $query_args, $clauses ) {
		$existing = isset( $query_args[ self::VAR ] ) && is_array( $query_args[ self::VAR ] )
			? $query_args[ self::VAR ]
			: array();

		$query_args[ self::VAR ] = array_merge( $existing, (array) $clauses );

		// These clauses reach SQL through `posts_where`, so a query that
		// suppresses filters would silently drop them — and two of the three are
		// access rules, which would fail OPEN. get_posts() suppresses filters by
		// default, so this is one careless call site away at all times. Pin it.
		$query_args['suppress_filters'] = false;

		return $query_args;
	}

	/**
	 * Turn declared clauses into SQL.
	 *
	 * Recognised clauses:
	 *
	 * - `unexpired => true`
	 *     No `_filedeck_expiry` at all, or one that has not passed. Matches the
	 *     meta_query it replaced exactly, including the edge case that an
	 *     EXISTING but unparseable expiry value hides the document (CAST returns
	 *     NULL, the comparison fails) — that behaviour is preserved on purpose,
	 *     because changing it here would silently republish documents.
	 * - `has_file => true`
	 *     A `_filedeck_file_id` or a `_filedeck_external_url`. A document with
	 *     neither renders as an empty, un-clickable row.
	 * - `users_unless_assigned => int`
	 *     Not a `users`-visibility document, OR one this user id is assigned to.
	 *     Expressed in SQL rather than left to the per-row check on purpose: a
	 *     `users` document is somebody's private file, so a non-assignee must not
	 *     see its TITLE in a listing, let alone open it. Padlocking the row (what
	 *     category restrictions do) would tell every client in a portal what
	 *     every other client has. Pass 0 for an anonymous visitor — no assignment
	 *     row is ever written for user 0, so the clause excludes all of them.
	 * - `assigned_groups => int[]`
	 *     Optional companion to the above: group ids the visitor belongs to, so
	 *     a document shared with a group is visible to its members. Omitted or
	 *     empty for anonymous visitors, which leaves the clause unchanged.
	 * - `assigned_plans => string[]`
	 *     The same again for membership plans the visitor holds
	 *     (`provider:id`, see FileDeck_Memberships). Kept in step with
	 *     can_view() by both being derived from plans_for_user().
	 * - `visibility_not_in => string[]`
	 *     No `_filedeck_visibility`, or one whose value is outside the given
	 *     list. The SQL counterpart of the per-row access check, needed because
	 *     paginated totals must be computable in the query.
	 * - `not_sample => true`
	 *     No `_filedeck_sample` marker. The sample library is for whoever is
	 *     building the site, never for its visitors (see
	 *     FileDeck_Sample_Content::visible_to_current_user()).
	 * - `file_family => array{values: string[], link: bool, other_blank: bool}`
	 *     A visitor's file-type filter pick (FileDeck_Render::family_clause()):
	 *     a stored `_filedeck_file_type` among `values`, OR (link) no stored
	 *     type, no attached file and an external URL, OR (other_blank) no
	 *     stored type and either a file or no URL. The three arms are
	 *     FileDeck_Post_Type::type_family() written in SQL. An empty pick
	 *     matches nothing, as a filter on a family nothing belongs to should.
	 *
	 * @param string   $where Existing WHERE.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public static function apply( $where, $query ) {
		$clauses = $query->get( self::VAR );
		if ( empty( $clauses ) || ! is_array( $clauses ) ) {
			return $where;
		}
		return $where . self::where_sql( $clauses );
	}

	/**
	 * The SQL for declared clauses (see apply()), each beginning " AND ", on
	 * the unaliased posts table. For a caller that has to combine the rules
	 * with something WP_Query cannot express, such as the Documents list's
	 * "mine, or one of these" (FileDeck_Access::documents_list_where()).
	 *
	 * @param array $clauses Clauses, as for apply().
	 * @return string
	 */
	public static function where_sql( $clauses ) {
		global $wpdb;

		$where = '';
		$posts = $wpdb->posts;
		$meta  = $wpdb->postmeta;

		// Each statement below is one long line on purpose. The only interpolations
		// are $wpdb table names and, for the IN list, a placeholder string built
		// from the replacement array itself; every VALUE is a %s placeholder. A
		// suppression has to sit at the END of the line it covers — PHPCS reports a
		// multi-line string at its first line, and an own-line `phpcs:ignore` before
		// it does not reach that token — so wrapping these strings for readability
		// silently un-suppresses them.
		if ( ! empty( $clauses['unexpired'] ) ) {
			$where .= $wpdb->prepare(
				" AND ( NOT EXISTS ( SELECT 1 FROM {$meta} fdk_exp WHERE fdk_exp.post_id = {$posts}.ID AND fdk_exp.meta_key = %s ) OR EXISTS ( SELECT 1 FROM {$meta} fdk_exp2 WHERE fdk_exp2.post_id = {$posts}.ID AND fdk_exp2.meta_key = %s AND CAST( fdk_exp2.meta_value AS DATE ) >= %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names only.
				'_filedeck_expiry',
				'_filedeck_expiry',
				current_time( 'Y-m-d' )
			);
		}

		if ( ! empty( $clauses['has_file'] ) ) {
			$where .= $wpdb->prepare(
				" AND EXISTS ( SELECT 1 FROM {$meta} fdk_file WHERE fdk_file.post_id = {$posts}.ID AND fdk_file.meta_key IN ( %s, %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb.
				'_filedeck_file_id',
				'_filedeck_external_url'
			);
		}

		if ( ! empty( $clauses['not_sample'] ) ) {
			$where .= $wpdb->prepare(
				" AND NOT EXISTS ( SELECT 1 FROM {$meta} fdk_smp WHERE fdk_smp.post_id = {$posts}.ID AND fdk_smp.meta_key = %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb.
				'_filedeck_sample'
			);
		}

		if ( isset( $clauses['users_unless_assigned'] ) ) {
			$sql = " AND ( NOT EXISTS ( SELECT 1 FROM {$meta} fdk_uv WHERE fdk_uv.post_id = {$posts}.ID AND fdk_uv.meta_key = %s AND fdk_uv.meta_value = %s )"
				. " OR EXISTS ( SELECT 1 FROM {$meta} fdk_ua WHERE fdk_ua.post_id = {$posts}.ID AND fdk_ua.meta_key = %s AND fdk_ua.meta_value = %s )";
			$args = array(
				'_filedeck_visibility',
				'users',
				FileDeck_Access::META_USERS,
				(string) (int) $clauses['users_unless_assigned'],
			);

			// A third arm for group membership. Without it a document shared
			// with a GROUP the visitor belongs to is openable but invisible:
			// can_view() would allow it while this clause dropped the row from
			// every listing, so the person would be told the library was empty.
			$groups = array_values( array_filter( array_map( 'intval', (array) ( isset( $clauses['assigned_groups'] ) ? $clauses['assigned_groups'] : array() ) ) ) );
			if ( $groups ) {
				$placeholders = implode( ', ', array_fill( 0, count( $groups ), '%s' ) );
				$sql .= " OR EXISTS ( SELECT 1 FROM {$meta} fdk_ug WHERE fdk_ug.post_id = {$posts}.ID AND fdk_ug.meta_key = %s AND fdk_ug.meta_value IN ( {$placeholders} ) )";
				$args[] = FileDeck_Access::META_GROUPS;
				foreach ( $groups as $gid ) {
					$args[] = (string) $gid;
				}
			}
			// A fourth arm for membership plans, on the same terms as groups:
			// can_view() lets a plan-holder open the document, so the listing
			// has to show it or the member is told the library is empty.
			$plans = array();
			if ( isset( $clauses['assigned_plans'] ) && class_exists( 'FileDeck_Memberships' ) ) {
				$plans = FileDeck_Memberships::sanitize_keys( $clauses['assigned_plans'] );
			}
			if ( $plans ) {
				$placeholders = implode( ', ', array_fill( 0, count( $plans ), '%s' ) );
				$sql .= " OR EXISTS ( SELECT 1 FROM {$meta} fdk_up WHERE fdk_up.post_id = {$posts}.ID AND fdk_up.meta_key = %s AND fdk_up.meta_value IN ( {$placeholders} ) )";
				$args[] = FileDeck_Access::META_PLANS;
				foreach ( $plans as $plan_key ) {
					$args[] = (string) $plan_key;
				}
			}

			$sql .= ' )';

			$where .= $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sql is assembled from code-defined fragments ($wpdb table names and a generated placeholder string); every VALUE is a placeholder replaced from $args. The suppression sits at the END of the line it covers, per the note at the top of this method.
		}

		if ( ! empty( $clauses['visibility_not_in'] ) ) {
			$values = array_values( array_filter( array_map( 'strval', (array) $clauses['visibility_not_in'] ) ) );
			if ( $values ) {
				$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
				// One %s per value, with the matching replacements passed as the
				// single array argument $wpdb->prepare() accepts. PHPCS cannot count
				// a placeholder list it did not see written literally, so it reports
				// the replacement count as wrong; both are derived from $values and
				// cannot disagree.
				$where .= $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list and replacements are both built from $values.
					" AND ( NOT EXISTS ( SELECT 1 FROM {$meta} fdk_vis WHERE fdk_vis.post_id = {$posts}.ID AND fdk_vis.meta_key = %s ) OR EXISTS ( SELECT 1 FROM {$meta} fdk_vis2 WHERE fdk_vis2.post_id = {$posts}.ID AND fdk_vis2.meta_key = %s AND fdk_vis2.meta_value NOT IN ( {$placeholders} ) ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names plus a placeholder list built from $values.
					array_merge( array( '_filedeck_visibility', '_filedeck_visibility' ), $values )
				);
			}
		}

		if ( isset( $clauses['file_family'] ) && is_array( $clauses['file_family'] ) ) {
			$where .= self::family_sql( $clauses['file_family'] );
		}

		return $where;
	}

	/**
	 * The `file_family` clause (see where_sql()).
	 *
	 * The arms that test for "no stored type" ask for a non-blank value
	 * (TRIM <> ''), and "has a file" for one that is not '' or '0' — the same
	 * tests type_family() makes on the values get_post_meta() returns, so a
	 * document is never in one family in the inline filter and another in
	 * server mode.
	 *
	 * @param array $spec { values: string[], link: bool, other_blank: bool }.
	 * @return string
	 */
	protected static function family_sql( $spec ) {
		global $wpdb;

		$posts  = $wpdb->posts;
		$meta   = $wpdb->postmeta;
		$values = array_values( array_unique( array_map( 'strval', (array) ( isset( $spec['values'] ) ? $spec['values'] : array() ) ) ) );
		$arms   = array();

		if ( $values ) {
			$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
			$arms[]       = $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list and replacements are both built from $values.
				"EXISTS ( SELECT 1 FROM {$meta} fdk_ft WHERE fdk_ft.post_id = {$posts}.ID AND fdk_ft.meta_key = %s AND fdk_ft.meta_value IN ( {$placeholders} ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names plus a placeholder list built from $values.
				array_merge( array( '_filedeck_file_type' ), $values )
			);
		}

		$link  = ! empty( $spec['link'] );
		$other = ! empty( $spec['other_blank'] );
		if ( $link || $other ) {
			$blank = $wpdb->prepare(
				"NOT EXISTS ( SELECT 1 FROM {$meta} fdk_ftb WHERE fdk_ftb.post_id = {$posts}.ID AND fdk_ftb.meta_key = %s AND TRIM( fdk_ftb.meta_value ) <> '' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names only.
				'_filedeck_file_type'
			);
			$file  = $wpdb->prepare(
				"EXISTS ( SELECT 1 FROM {$meta} fdk_ftf WHERE fdk_ftf.post_id = {$posts}.ID AND fdk_ftf.meta_key = %s AND fdk_ftf.meta_value NOT IN ( '', '0' ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names only.
				'_filedeck_file_id'
			);
			$url   = $wpdb->prepare(
				"EXISTS ( SELECT 1 FROM {$meta} fdk_ftu WHERE fdk_ftu.post_id = {$posts}.ID AND fdk_ftu.meta_key = %s AND fdk_ftu.meta_value <> '' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb table names only.
				'_filedeck_external_url'
			);
			if ( $link ) {
				$arms[] = "( {$blank} AND NOT {$file} AND {$url} )";
			}
			if ( $other ) {
				$arms[] = "( {$blank} AND ( {$file} OR NOT {$url} ) )";
			}
		}

		return $arms ? ' AND ( ' . implode( ' OR ', $arms ) . ' )' : ' AND 1 = 0';
	}
}
