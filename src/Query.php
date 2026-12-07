<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/**
 * What the viewer shows: one page of a user's items, and the facet counts beside it. Both page and count in
 * SQL, so an archive of tens of thousands of items costs the same as a small one.
 */
class Query {
	/** ViewState filter => taxonomy. */
	const FACETS = array(
		'source' => PostTypes::SOURCE,
		'kind'   => PostTypes::KIND,
		'sub'    => PostTypes::SUBREDDIT,
	);

	/** Post meta set on an item once it has image rows (see MediaQueue::add). */
	const HAS_IMAGES = '_afr_has_images';

	/** @return object{items:list<object>,page:int,pages:int,total:int} */
	public static function page( int $user_id, ViewState $state ): object {
		$query = self::run( $user_id, $state, $state->pg );
		if ( ! $query->posts && $state->pg > 1 ) {
			// WordPress counts no matches past the end, so the page count comes from the first page.
			$pages = max( 1, (int) self::run( $user_id, $state, 1 )->max_num_pages );
			$query = self::run( $user_id, $state, min( $state->pg, $pages ) );
		}
		$pages = max( 1, (int) $query->max_num_pages );
		$page = min( $state->pg, $pages );
		return (object) array(
			'items' => self::items( $user_id, $query->posts ),
			'page'  => $page,
			'pages' => $pages,
			'total' => (int) $query->found_posts,
		);
	}

	/**
	 * How many of the user's items carry each term of a facet, within the current view and the other filters
	 * (a facet doesn't narrow itself, so the other choices stay visible).
	 *
	 * @param string $facet A ViewState filter (source, kind, sub) or its taxonomy.
	 * @return list<array{0:string,1:int}> Count descending, then name.
	 */
	public static function facets( int $user_id, ViewState $state, string $facet ): array {
		global $wpdb;
		$key      = self::facet_key( $facet );
		$taxonomy = self::FACETS[ $key ];
		$rows     = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- where() is prepared.
			$wpdb->prepare(
				"SELECT t.name, c.n FROM (
					SELECT tt.term_id, COUNT(*) AS n FROM {$wpdb->posts} p
					JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
					JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
					WHERE " . self::where( $user_id, $state, $key ) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- where() is prepared.
				" GROUP BY tt.term_id
				) c JOIN {$wpdb->terms} t ON t.term_id = c.term_id ORDER BY c.n DESC, t.name ASC, t.term_id ASC",
				$taxonomy
			)
		);
		return array_map( fn( $row ) => array( (string) $row->name, (int) $row->n ), $rows );
	}

	/** How many items match the state, leaving out the filter $ignore (a ViewState key) when given. */
	public static function count( int $user_id, ViewState $state, string $ignore = '' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE " . self::where( $user_id, $state, $ignore ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- where() is prepared.
	}

	private static function facet_key( string $facet ): string {
		$key = isset( self::FACETS[ $facet ] ) ? $facet : array_search( $facet, self::FACETS, true );
		if ( false === $key ) {
			throw new \InvalidArgumentException( 'Unknown facet: ' . $facet ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where it is shown.
		}
		return $key;
	}

	private static function run( int $user_id, ViewState $state, int $paged ): \WP_Query {
		$args = array(
			'post_type'           => PostTypes::ITEM,
			'author'              => $user_id,
			'post_status'         => 'private',
			'posts_per_page'      => $state->page_size(),
			'paged'               => $paged,
			'orderby'             => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'no_found_rows'       => false,
			'ignore_sticky_posts' => true,
			// Read back by the filter below, so it touches no other query.
			'afr_search'          => $state->q,
		);
		foreach ( self::FACETS as $key => $taxonomy ) {
			if ( 'all' === $state->$key ) {
				continue;
			}
			$term_id = self::term_id( $taxonomy, $state->$key );
			if ( ! $term_id ) {
				$args['post__in'] = array( 0 );
				break;
			}
			$args['tax_query'][] = array(
				'taxonomy'         => $taxonomy,
				'field'            => 'term_id',
				'terms'            => array( $term_id ),
				'include_children' => false,
			);
		}
		if ( 'gallery' === $state->view ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the gallery: one EXISTS key within one user's items.
				array(
					'key'     => self::HAS_IMAGES,
					'compare' => 'EXISTS',
				),
			);
		}

		// WP_Query's own "s" splits words and drops "-terms"; the facet counts match the plain phrase.
		$search = fn( string $where, \WP_Query $query ): string => $query->get( 'afr_search' ) === $state->q && '' !== $state->q
			? $where . ' AND ' . self::search_sql( $state->q, $GLOBALS['wpdb']->posts )
			: $where;
		if ( '' !== $state->q ) {
			add_filter( 'posts_where', $search, 10, 2 );
		}
		try {
			return new \WP_Query( $args );
		} finally {
			if ( '' !== $state->q ) {
				remove_filter( 'posts_where', $search, 10 );
			}
		}
	}

	/** SQL for the state's filters on the posts table aliased p, prepared; $ignore names a filter to leave out. */
	private static function where( int $user_id, ViewState $state, string $ignore ): string {
		global $wpdb;
		$sql = $wpdb->prepare( "p.post_type = %s AND p.post_author = %d AND p.post_status = 'private'", PostTypes::ITEM, $user_id );
		if ( 'gallery' === $state->view ) {
			$sql .= $wpdb->prepare( " AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key = %s )", self::HAS_IMAGES );
		}
		if ( '' !== $state->q ) {
			$sql .= ' AND ' . self::search_sql( $state->q, 'p' );
		}
		foreach ( self::FACETS as $key => $taxonomy ) {
			if ( $key === $ignore || 'all' === $state->$key ) {
				continue;
			}
			$term_id = self::term_id( $taxonomy, $state->$key );
			$sql    .= $term_id
				? $wpdb->prepare(
					" AND EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id = r.term_taxonomy_id
						WHERE r.object_id = p.ID AND x.taxonomy = %s AND x.term_id = %d )",
					$taxonomy,
					$term_id
				)
				: ' AND 0 = 1';
		}
		return $sql;
	}

	private static function search_sql( string $q, string $table ): string {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		return $wpdb->prepare( "( {$table}.post_title LIKE %s OR {$table}.post_content LIKE %s )", $like, $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table alias from this class.
	}

	/**
	 * The term with exactly this name: "Cork" and "cork" are different subreddits, though the database matches them
	 * loosely. A page asks for the same filter terms many times (the list and each facet count): found ones are kept
	 * for the request.
	 */
	private static function term_id( string $taxonomy, string $name ): int {
		static $found = array();
		if ( isset( $found[ $taxonomy ][ $name ] ) ) {
			return $found[ $taxonomy ][ $name ];
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'name'       => $name,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term->name === $name ) {
				$found[ $taxonomy ][ $name ] = (int) $term->term_id;
				return $found[ $taxonomy ][ $name ];
			}
		}
		return 0;
	}

	/**
	 * @param list<\WP_Post> $posts
	 * @return list<object>
	 */
	private static function items( int $user_id, array $posts ): array {
		$fullnames = array();
		foreach ( $posts as $post ) {
			if ( get_post_meta( $post->ID, self::HAS_IMAGES, true ) ) {
				$fullnames[] = (string) get_post_meta( $post->ID, '_afr_fullname', true );
			}
		}
		$images = self::images( $user_id, $fullnames );

		$items = array();
		foreach ( $posts as $post ) {
			$fullname = (string) get_post_meta( $post->ID, '_afr_fullname', true );
			$created  = get_post_meta( $post->ID, '_afr_created_utc', true );
			$kind     = self::term_names( $post->ID, PostTypes::KIND )[0] ?? 'post';
			$sources  = self::term_names( $post->ID, PostTypes::SOURCE );
			$url      = (string) get_post_meta( $post->ID, '_afr_url', true );
			$items[]  = (object) array(
				'id'        => $post->ID,
				'fullname'  => $fullname,
				'kind'      => $kind,
				'subreddit' => self::term_names( $post->ID, PostTypes::SUBREDDIT )[0] ?? '',
				'author'    => (string) get_post_meta( $post->ID, '_afr_author', true ),
				'title'     => $post->post_title,
				// Runs of blank lines shown as one.
				'body'      => trim( preg_replace( "/\n\s*\n(\s*\n)+/", "\n\n", $post->post_content ) ),
				'permalink' => (string) get_post_meta( $post->ID, '_afr_permalink', true ),
				'url'       => $url,
				'outside'   => Links::outside( $kind, $url ),
				'created'   => '' === $created ? null : (int) $created,
				// A link only known from an export has no content yet.
				'bare'      => ! metadata_exists( 'post', $post->ID, '_afr_url' ),
				'sources'   => array_values( array_intersect( Archive::SOURCES, $sources ) ),
				'images'    => $images[ $fullname ] ?? array(),
			);
		}
		return $items;
	}

	/** @return list<string> */
	private static function term_names( int $post_id, string $taxonomy ): array {
		$terms = get_the_terms( $post_id, $taxonomy );
		return is_array( $terms ) ? array_values( wp_list_pluck( $terms, 'name' ) ) : array();
	}

	/**
	 * Where each item's images come from: our copy once downloaded, the original address until then.
	 *
	 * @param list<string> $fullnames
	 * @return array<string,list<string>>
	 */
	private static function images( int $user_id, array $fullnames ): array {
		$by_item = array();
		foreach ( ( new MediaQueue( $user_id ) )->rows_for( $fullnames ) as $row ) {
			// Only http(s) addresses are ever put in a page. MediaQueue::add queues no other now, but a row queued
			// before it checked may hold one.
			if ( ! preg_match( '#^https?://#i', $row->url ) && ! ( 'done' === $row->status && $row->local_path ) ) {
				continue;
			}
			$by_item[ $row->fullname ][] = 'done' === $row->status && $row->local_path ? ImageServer::url( $row->local_path ) : $row->url;
		}
		return $by_item;
	}
}
