<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/**
 * Only an item's author sees it, administrators and super admins included. PostTypes keeps the items
 * out of public queries, REST and term screens; this checks every post capability and query.
 */
class Privacy {
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
		add_action( 'pre_get_posts', array( self::class, 'limit_query' ) );
		add_filter( 'wp_count_posts', array( self::class, 'count_posts' ), 10, 2 );
		add_filter( 'pre_months_dropdown_query', array( self::class, 'months' ), 10, 2 );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'sitemap_post_types' ) );
		add_action(
			'export_wp',
			function () {
				add_filter( 'terms_clauses', array( self::class, 'hide_item_terms' ) );
			}
		);
	}

	/** Tools → Export writes every custom taxonomy's terms: the subreddit names every user archived. */
	public static function hide_item_terms( array $clauses ): array {
		$clauses['where'] .= " AND tt.taxonomy NOT IN ('" . implode( "','", PostTypes::TAXONOMIES ) . "')";
		return $clauses;
	}

	/**
	 * read_post on an item needs its author, holding the capability. edit_post and delete_post are refused to
	 * everyone, the author included: only the plugin's jobs write items, and they don't check capabilities.
	 */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, array( 'read_post', 'edit_post', 'delete_post' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( $args[0] );
		if ( ! $post || PostTypes::ITEM !== $post->post_type ) {
			return $caps;
		}
		// do_not_allow also stops a multisite super admin, who otherwise passes every check.
		return 'read_post' === $cap && $user_id && (int) $post->post_author === $user_id ? array( Plugin::CAP ) : array( 'do_not_allow' );
	}

	/** Any query that can return items returns only the current user's: nobody's, for a visitor or cron. */
	public static function limit_query( \WP_Query $query ): void {
		if ( ! self::queries_items( $query ) ) {
			return;
		}
		$me = get_current_user_id();
		// WP_Query adds the authors named by author and author_name to author__in, widening it.
		$asked = array_map( 'intval', (array) $query->get( 'author__in' ) );
		foreach ( wp_parse_list( (string) $query->get( 'author' ) ) as $author ) {
			if ( (int) $author > 0 ) {
				$asked[] = (int) $author;
			}
		}
		if ( '' !== (string) $query->get( 'author_name' ) ) {
			$user    = get_user_by( 'slug', sanitize_title_for_query( $query->get( 'author_name' ) ) );
			$asked[] = $user ? $user->ID : -1;
		}
		$query->set( 'author', '' );
		$query->set( 'author_name', '' );
		// No author is 0, so [0] matches nothing.
		$query->set( 'author__in', $me && ( ! $asked || in_array( $me, $asked, true ) ) ? array( $me ) : array( 0 ) );
	}

	/** The status counts above the wp-admin list (All, Private, Trash) count the current user's items only. */
	public static function count_posts( object $counts, string $type ): object {
		global $wpdb;
		if ( PostTypes::ITEM !== $type ) {
			return $counts;
		}
		$mine = array_fill_keys( array_keys( get_object_vars( $counts ) ), 0 );
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT post_status, COUNT(*) AS num FROM $wpdb->posts WHERE post_type = %s AND post_author = %d GROUP BY post_status", $type, get_current_user_id() )
		);
		foreach ( $rows as $row ) {
			$mine[ $row->post_status ] = (int) $row->num;
		}
		return (object) $mine;
	}

	/** The wp-admin month filter lists only months the current user has items in. */
	public static function months( $months, string $post_type ) {
		global $wpdb;
		if ( PostTypes::ITEM !== $post_type ) {
			return $months;
		}
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT YEAR(post_date) AS year, MONTH(post_date) AS month FROM $wpdb->posts WHERE post_type = %s AND post_author = %d ORDER BY post_date DESC",
				$post_type,
				get_current_user_id()
			)
		);
	}

	public static function sitemap_post_types( array $post_types ): array {
		unset( $post_types[ PostTypes::ITEM ] );
		return $post_types;
	}

	private static function queries_items( \WP_Query $query ): bool {
		$types = $query->get( 'post_type' );
		if ( 'any' === $types ) {
			// 'any' leaves out types excluded from search, unless something has changed that.
			return in_array( PostTypes::ITEM, get_post_types( array( 'exclude_from_search' => false ) ), true );
		}
		if ( in_array( PostTypes::ITEM, (array) $types, true ) ) {
			return true;
		}
		// With no post type, a query on an item taxonomy is a query for items.
		if ( empty( $types ) ) {
			if ( in_array( $query->get( 'taxonomy' ), PostTypes::TAXONOMIES, true ) ) {
				return true;
			}
			foreach ( (array) $query->get( 'tax_query' ) as $clause ) {
				if ( is_array( $clause ) && isset( $clause['taxonomy'] ) && in_array( $clause['taxonomy'], PostTypes::TAXONOMIES, true ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
