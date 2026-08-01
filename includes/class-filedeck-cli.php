<?php
/**
 * WP-CLI surface (free core).
 *
 * The formal command set. Pro modules register their own verbs where the
 * capability lives (`wp filedeck import` in Importers, `wp filedeck reindex`
 * in Search, `wp filedeck event test` in Events); this class carries the
 * commands that only need free core, so scripting against a FileDeck site
 * works on every tier.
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
		WP_CLI::add_command( 'filedeck list', array( __CLASS__, 'cli_list' ) );
		WP_CLI::add_command( 'filedeck status', array( __CLASS__, 'cli_status' ) );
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
			WP_CLI::line( 'Importers: available (wp filedeck import <source>)' );
		}
	}
}
