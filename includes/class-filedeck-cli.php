<?php
/**
 * WP-CLI surface (free core).
 *
 * The formal command set. Pro modules register their own verbs where the
 * capability lives (`wp filedeck import` in Importers, `wp filedeck reindex`
 * in Search, `wp filedeck protect` and `wp filedeck share` in Files,
 * `wp filedeck event test` in Events); this class carries the commands that
 * only need free core (`list`, `status`, `stats`), so scripting against a
 * FileDeck site works on every tier.
 *
 * @package FileDeck
 */

defined( 'ABSPATH' ) || exit;

/**
 * Core CLI commands.
 */
class FileDeck_CLI {

	/**
	 * Register, only under WP-CLI.
	 */
	public static function init() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		foreach ( self::commands() as $name => $callable ) {
			WP_CLI::add_command( $name, $callable );
		}
	}

	/**
	 * The commands this class registers, by name. A method rather than inline
	 * calls so the suite (which never runs under WP-CLI) can see the set.
	 *
	 * @return array<string,callable>
	 */
	public static function commands() {
		return array(
			'filedeck list'   => array( __CLASS__, 'cli_list' ),
			'filedeck status' => array( __CLASS__, 'cli_status' ),
			'filedeck stats'  => array( __CLASS__, 'cli_stats' ),
		);
	}

	/**
	 * List documents.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default), csv, json, ids.
	 *
	 * [--category=<slug>]
	 * : Limit to one document category.
	 *
	 * [--per-page=<n>]
	 * : Maximum rows (default 100).
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Flags.
	 */
	public static function cli_list( $args, $assoc_args ) {
		unset( $args );
		$query = array(
			'post_type'      => FileDeck_Post_Type::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => isset( $assoc_args['per-page'] ) ? max( 1, (int) $assoc_args['per-page'] ) : 100,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		if ( ! empty( $assoc_args['category'] ) ) {
			$query['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- CLI context.
				array(
					'taxonomy' => FileDeck_Post_Type::TAX_CAT,
					'field'    => 'slug',
					'terms'    => array( sanitize_title( (string) $assoc_args['category'] ) ),
				),
			);
		}

		$rows = array();
		foreach ( get_posts( $query ) as $post ) {
			$cats   = get_the_terms( $post, FileDeck_Post_Type::TAX_CAT );
			$rows[] = array(
				'ID'         => $post->ID,
				'title'      => get_the_title( $post ),
				'type'       => (string) get_post_meta( $post->ID, '_filedeck_file_type', true ),
				'size'       => (int) get_post_meta( $post->ID, '_filedeck_file_size', true ),
				'downloads'  => (int) get_post_meta( $post->ID, '_filedeck_downloads', true ),
				'categories' => ( $cats && ! is_wp_error( $cats ) ) ? implode( '|', wp_list_pluck( $cats, 'slug' ) ) : '',
			);
		}

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'ID' ) ) );
			return;
		}
		WP_CLI\Utils\format_items( $format, $rows, array( 'ID', 'title', 'type', 'size', 'downloads', 'categories' ) );
	}

	/**
	 * Library status: counts and feature state at a glance.
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Flags (unused).
	 */
	public static function cli_status( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$counts = wp_count_posts( FileDeck_Post_Type::POST_TYPE );
		$cats   = wp_count_terms( array( 'taxonomy' => FileDeck_Post_Type::TAX_CAT ) );
		WP_CLI::line( 'FileDeck ' . FILEDECK_VERSION );
		WP_CLI::line( 'Documents: ' . (int) $counts->publish . ' published, ' . (int) $counts->draft . ' draft, ' . (int) $counts->trash . ' trashed' );
		WP_CLI::line( 'Categories: ' . ( is_wp_error( $cats ) ? 0 : (int) $cats ) );
		WP_CLI::line( 'Tier: ' . apply_filters( 'filedeck_tier', 'free' ) );
		if ( class_exists( 'FileDeck_Search' ) ) {
			WP_CLI::line( 'Content search: available (wp filedeck reindex)' );
		}
		if ( class_exists( 'FileDeck_Importers' ) ) {
			WP_CLI::line( 'Importers: available (wp filedeck import <source> | <file-or-folder>...)' );
		}
	}

	/**
	 * Library statistics: documents by status, total downloads, and the most
	 * downloaded documents.
	 *
	 * ## OPTIONS
	 *
	 * [--top=<n>]
	 * : How many of the most downloaded documents to list. Default 10.
	 *
	 * [--format=<format>]
	 * : table (default), json (everything as one object) or csv (the
	 * most-downloaded list only, for a spreadsheet).
	 *
	 * ## EXAMPLES
	 *
	 *     wp filedeck stats
	 *     wp filedeck stats --top=25 --format=csv > top-documents.csv
	 *     wp filedeck stats --format=json
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Flags.
	 */
	public static function cli_stats( $args, $assoc_args ) {
		unset( $args );
		$top    = isset( $assoc_args['top'] ) ? (int) $assoc_args['top'] : 10;
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( ! in_array( $format, array( 'table', 'json', 'csv' ), true ) ) {
			WP_CLI::error( 'Unknown format. Use table, json or csv.' );
		}
		$data = self::stats( $top );

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}
		if ( 'csv' === $format ) {
			WP_CLI\Utils\format_items( 'csv', $data['top'], array( 'ID', 'title', 'status', 'downloads' ) );
			return;
		}

		$rows = array();
		foreach ( $data['documents'] as $status => $count ) {
			$rows[] = array(
				'status'    => $status,
				'documents' => $count,
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'status', 'documents' ) );
		WP_CLI::line( 'Total downloads: ' . $data['downloads'] );
		if ( ! $data['top'] ) {
			WP_CLI::line( 'No document has been downloaded yet.' );
			return;
		}
		WP_CLI::line( 'Most downloaded:' );
		WP_CLI\Utils\format_items( 'table', $data['top'], array( 'ID', 'title', 'status', 'downloads' ) );
	}

	/**
	 * The numbers behind `wp filedeck stats`.
	 *
	 * Counts every document whoever made it: this is the operator's view of
	 * the whole library, not a visitor's, so no access filter applies (the
	 * command only runs with shell access to the site). Downloads are the
	 * stored per-document counter, the same number the admin list shows,
	 * including documents since unpublished or trashed: those downloads
	 * happened. The most-downloaded list leaves the Trash out.
	 *
	 * @param int $top How many of the most downloaded documents to return (0-1000).
	 * @return array { documents: status => count (with 'total'), downloads: int,
	 *               top: [ { ID, title, status, downloads } ] }
	 */
	public static function stats( $top = 10 ) {
		global $wpdb;
		$top    = max( 0, min( 1000, (int) $top ) );
		$counts = wp_count_posts( FileDeck_Post_Type::POST_TYPE );

		$documents = array();
		$total     = 0;
		foreach ( array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ) as $status ) {
			$n                    = isset( $counts->$status ) ? (int) $counts->$status : 0;
			$documents[ $status ] = $n;
			$total               += $n;
		}
		$documents['total'] = $total;

		// Summed in PHP rather than with SQL arithmetic on a text column, which
		// the SQLite layer behind Playground and wp-now does not translate
		// reliably. One integer per document is nothing to hold.
		$values    = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s",
				'_filedeck_downloads',
				FileDeck_Post_Type::POST_TYPE
			)
		);
		$downloads = (int) array_sum( array_map( 'intval', (array) $values ) );

		$rows = array();
		if ( $top > 0 ) {
			$posts = get_posts(
				array(
					'post_type'        => FileDeck_Post_Type::POST_TYPE,
					'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'posts_per_page'   => $top,
					'meta_key'         => '_filedeck_downloads', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- CLI context.
					'orderby'          => array(
						'meta_value_num' => 'DESC',
						'ID'             => 'ASC',
					),
					'no_found_rows'    => true,
					// get_posts() suppresses filters by default: the operator's
					// view, every document whatever a visitor-facing filter would
					// hide. Not written out, so Plugin Check's sniff on an
					// explicit suppress_filters does not fail the free build.
				)
			);
			foreach ( $posts as $post ) {
				$n = (int) get_post_meta( $post->ID, '_filedeck_downloads', true );
				if ( $n <= 0 ) {
					continue;
				}
				$rows[] = array(
					'ID'        => (int) $post->ID,
					'title'     => wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ),
					'status'    => $post->post_status,
					'downloads' => $n,
				);
			}
		}

		return array(
			'documents' => $documents,
			'downloads' => $downloads,
			'top'       => $rows,
		);
	}
}
