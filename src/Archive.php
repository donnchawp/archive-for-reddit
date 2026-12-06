<?php
namespace ArchiveForReddit;

use ArchiveForReddit\Export\ExportRef;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One user's archive: a reddit_item post per item plus a bookkeeping row (first-seen dates per source,
 * export marks, fill state). The post's date is the sort date, recomputed after every write.
 */
class Archive {
	const SOURCES      = array( 'saved', 'upvoted' );
	/** The order listings are synced in. */
	const SOURCES_ORDER = array( 'upvoted', 'saved' );
	const FILL_ATTEMPTS = 3;
	const RECORDED_NEW   = 'new';
	const RECORDED_MOVED = 'moved';
	const RECORDED_SAME  = 'same';
	/**
	 * User option (per site, like the archive's tables) holding where the upvote-image backlog scan stopped: an
	 * items row id, which means nothing on another site.
	 */
	const BACKLOG_CURSOR_META = '_afr_backlog_cursor';

	private int $user_id;
	private \wpdb $db;

	public function __construct( int $user_id ) {
		global $wpdb;
		$this->user_id = $user_id;
		$this->db      = $wpdb;
	}

	/**
	 * Record an item seen in a Reddit listing. True if it is new for that source.
	 *
	 * @param string|null $sort_base_gmt Time the sort position counts back from; defaults to $seen_gmt. A resumed walk
	 *                                   passes its first run's start so later pages still sort below earlier ones.
	 */
	public function record_api( Item $item, string $source, string $seen_gmt, int $position, ?string $sort_base_gmt = null ): bool {
		self::check_source( $source );
		$sort = SortDate::api_sort( $sort_base_gmt ?? $seen_gmt, $position );
		$row  = $this->row( $item->fullname );

		if ( ! $row ) {
			$row = $this->insert_row(
				$item->fullname,
				array(
					"{$source}_first_seen" => $seen_gmt,
					"{$source}_sort"       => $sort,
					'filled'               => 1,
					'raw_json'             => wp_json_encode( $item->raw ),
				)
			);
			$this->write( $row, $item );
			return true;
		}

		if ( null !== $row->{"{$source}_first_seen"} ) {
			return false;
		}

		// A tombstone never overwrites archived content; it only fills a bare link.
		$use_content = ! $row->filled || ! $item->is_tombstone();
		$changes     = array(
			"{$source}_first_seen" => $seen_gmt,
			"{$source}_sort"       => $sort,
		);
		if ( $use_content ) {
			$changes['filled']   = 1;
			$changes['raw_json'] = wp_json_encode( $item->raw );
		}
		$row = $this->update_row( $row, $changes );
		$this->write( $row, $use_content ? $item : null );
		return true;
	}

	/**
	 * For Migrate only: like record_api, but an item already listed for the source keeps the earlier of its
	 * first-seen and sort dates and the new ones (never later), so an archive that synced before migrating ends up
	 * with the prototype's older dates. Normal syncs use record_api, which never changes a recorded date.
	 *
	 * @return string RECORDED_NEW, RECORDED_MOVED (a date became earlier) or RECORDED_SAME.
	 */
	public function record_earlier( Item $item, string $source, string $seen_gmt, int $position, string $sort_base_gmt ): string {
		if ( $this->record_api( $item, $source, $seen_gmt, $position, $sort_base_gmt ) ) {
			return self::RECORDED_NEW;
		}
		$row     = $this->row( $item->fullname );
		$sort    = SortDate::api_sort( $sort_base_gmt, $position );
		$changes = array();
		if ( $seen_gmt < $row->{"{$source}_first_seen"} ) {
			$changes["{$source}_first_seen"] = $seen_gmt;
		}
		if ( null === $row->{"{$source}_sort"} || $sort < $row->{"{$source}_sort"} ) {
			$changes["{$source}_sort"] = $sort;
		}
		if ( ! $changes ) {
			return self::RECORDED_SAME;
		}
		$this->write( $this->update_row( $row, $changes ), null );
		return self::RECORDED_MOVED;
	}

	/** True when the Reddit API has listed the item for that source (export marks don't count). */
	public function is_known( string $fullname, string $source ): bool {
		self::check_source( $source );
		$row = $this->row( $fullname );
		return $row && null !== $row->{"{$source}_first_seen"};
	}

	/** Record an export mark. True if it created a new bare link. */
	public function mark_exported( ExportRef $ref, string $imported_gmt ): bool {
		self::check_source( $ref->source );
		$row = $this->row( $ref->fullname );

		if ( $row ) {
			if ( null === $row->{"{$ref->source}_exported"} ) {
				$row = $this->update_row( $row, array( "{$ref->source}_exported" => $imported_gmt ) );
				$this->write( $row, null, self::bare_details( $ref ) );
			}
			return false;
		}

		$row = $this->insert_row( $ref->fullname, array( "{$ref->source}_exported" => $imported_gmt ) );
		$this->write( $row, null, self::bare_details( $ref ) );
		return true;
	}

	/** Store Reddit's content for an item. First-seen dates stay; a tombstone never replaces archived content. */
	public function fill( Item $item ): void {
		$row = $this->row( $item->fullname );
		if ( ! $row || ( $row->filled && $item->is_tombstone() ) ) {
			return;
		}
		$row = $this->update_row(
			$row,
			array(
				'filled'   => 1,
				'raw_json' => wp_json_encode( $item->raw ),
			)
		);
		$this->write( $row, $item );
	}

	public function fill_failed( string $fullname ): void {
		$this->db->query(
			$this->db->prepare(
				'UPDATE ' . Storage::table( 'items' ) . ' SET fill_attempts = fill_attempts + 1 WHERE user_id = %d AND fullname = %s AND filled = 0',
				$this->user_id,
				$fullname
			)
		);
	}

	/** @return list<string> Fullnames still waiting for content. */
	public function bare_links( int $limit ): array {
		return $this->db->get_col(
			$this->db->prepare(
				'SELECT fullname FROM ' . Storage::table( 'items' ) . ' WHERE user_id = %d AND filled = 0 AND fill_attempts < %d ORDER BY id LIMIT %d',
				$this->user_id,
				self::FILL_ATTEMPTS,
				$limit
			)
		);
	}

	public function listing_complete( string $source ): bool {
		self::check_source( $source );
		return (bool) $this->db->get_var(
			$this->db->prepare( 'SELECT complete FROM ' . Storage::table( 'listing_state' ) . ' WHERE user_id = %d AND source = %s', $this->user_id, $source )
		);
	}

	public function set_listing_complete( string $source, bool $complete ): void {
		self::check_source( $source );
		$this->db->query(
			$this->db->prepare(
				'INSERT INTO ' . Storage::table( 'listing_state' ) . ' (user_id, source, complete) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE complete = VALUES(complete)',
				$this->user_id,
				$source,
				$complete ? 1 : 0
			)
		);
	}

	/** @return array{after:string,position:int,started_gmt:string}|null Where an unfinished listing walk stopped. */
	public function listing_cursor( string $source ): ?array {
		self::check_source( $source );
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT after, position, started_gmt FROM ' . Storage::table( 'listing_state' ) . ' WHERE user_id = %d AND source = %s', $this->user_id, $source )
		);
		if ( ! $row || null === $row->after || null === $row->started_gmt ) {
			return null;
		}
		return array( 'after' => $row->after, 'position' => (int) $row->position, 'started_gmt' => $row->started_gmt );
	}

	/** Remember where a listing walk stopped; null forgets it. */
	public function set_listing_cursor( string $source, ?array $cursor ): void {
		self::check_source( $source );
		$table = Storage::table( 'listing_state' );
		$this->db->query( $this->db->prepare( "INSERT IGNORE INTO $table (user_id, source) VALUES (%d, %s)", $this->user_id, $source ) );
		$this->db->update(
			$table,
			array(
				'after'       => $cursor['after'] ?? null,
				'position'    => $cursor['position'] ?? 0,
				'started_gmt' => $cursor['started_gmt'] ?? null,
			),
			array( 'user_id' => $this->user_id, 'source' => $source )
		);
	}

	public function post_id( string $fullname ): ?int {
		$id = (int) $this->db->get_var(
			$this->db->prepare( 'SELECT post_id FROM ' . Storage::table( 'items' ) . ' WHERE user_id = %d AND fullname = %s', $this->user_id, $fullname )
		);
		return $id ? $id : null;
	}

	/** @return list<string> Sources the item came from: API-seen or export-marked. */
	public function sources( string $fullname ): array {
		$row = $this->row( $fullname );
		return $row ? self::row_sources( $row ) : array();
	}

	/** Imported items queue images only when saved, or for upvotes when the user's setting is on. */
	public function queues_images( string $fullname, bool $imported_upvote_images ): bool {
		$row = $this->row( $fullname );
		if ( ! $row ) {
			return false;
		}
		if ( null !== $row->saved_first_seen || null !== $row->upvoted_first_seen || null !== $row->saved_exported ) {
			return true;
		}
		return $imported_upvote_images && null !== $row->upvoted_exported;
	}

	/**
	 * Filled items that are import-only upvotes (never listed by the API as upvoted, not saved) and have no media
	 * rows yet, in id order after $after_id. These are the ones the "imported upvote images" setting may now cover.
	 *
	 * @return list<object{id:string,fullname:string,raw_json:string}>
	 */
	public function upvote_image_backlog( int $after_id, int $limit ): array {
		$items = Storage::table( 'items' );
		$media = Storage::table( 'media' );
		return $this->db->get_results(
			$this->db->prepare(
				"SELECT i.id, i.fullname, i.raw_json FROM $items i
				WHERE i.user_id = %d AND i.id > %d AND i.filled = 1 AND i.raw_json IS NOT NULL
					AND i.upvoted_exported IS NOT NULL AND i.upvoted_first_seen IS NULL
					AND i.saved_first_seen IS NULL AND i.saved_exported IS NULL
					AND NOT EXISTS ( SELECT 1 FROM $media m WHERE m.user_id = i.user_id AND m.fullname = i.fullname )
				ORDER BY i.id LIMIT %d",
				$this->user_id,
				$after_id,
				$limit
			)
		);
	}

	/** Where the last backlog scan stopped (an items row id); 0 when it has not started. */
	public function backlog_cursor(): int {
		return (int) get_user_option( self::BACKLOG_CURSOR_META, $this->user_id );
	}

	public function set_backlog_cursor( int $id ): void {
		if ( $id > 0 ) {
			update_user_option( $this->user_id, self::BACKLOG_CURSOR_META, $id );
		} else {
			delete_user_option( $this->user_id, self::BACKLOG_CURSOR_META );
		}
	}

	/** @return array{title:string,subreddit:string,kind:string,permalink:string} */
	private static function bare_details( ExportRef $ref ): array {
		$guess = Links::from_permalink( $ref->permalink, $ref->kind );
		return array(
			'title'     => '' !== $guess['title'] ? $guess['title'] : $ref->fullname,
			'subreddit' => $guess['subreddit'],
			'kind'      => $ref->kind,
			'permalink' => $ref->permalink,
		);
	}

	private static function check_source( string $source ): void {
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown source: ' . $source );
		}
	}

	private static function row_sources( object $row ): array {
		$sources = array();
		foreach ( self::SOURCES as $source ) {
			if ( null !== $row->{"{$source}_first_seen"} || null !== $row->{"{$source}_exported"} ) {
				$sources[] = $source;
			}
		}
		return $sources;
	}

	private function row( string $fullname ): ?object {
		return $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM ' . Storage::table( 'items' ) . ' WHERE user_id = %d AND fullname = %s', $this->user_id, $fullname )
		);
	}

	private function insert_row( string $fullname, array $values ): object {
		$this->db->insert( Storage::table( 'items' ), array_merge( array( 'user_id' => $this->user_id, 'fullname' => $fullname ), $values ) );
		return $this->row( $fullname );
	}

	private function update_row( object $row, array $changes ): object {
		$this->db->update( Storage::table( 'items' ), $changes, array( 'id' => $row->id ) );
		foreach ( $changes as $column => $value ) {
			$row->$column = $value;
		}
		return $row;
	}

	/**
	 * Write the row's post: sort date, sources, and (with an item or bare-link details) its content.
	 *
	 * @param array{title:string,subreddit:string,kind:string,permalink:string} $bare Details for a new bare link.
	 */
	private function write( object $row, ?Item $item, array $bare = array() ): void {
		$existing = $row->post_id ? get_post( (int) $row->post_id ) : null;
		if ( ! $existing && ! $item ) {
			// The post was deleted behind our back: rebuild it from what the row remembers.
			$raw = $row->raw_json ? json_decode( $row->raw_json, true ) : null;
			if ( is_array( $raw ) && isset( $raw['name'] ) ) {
				$item = Item::from_child( array( 'kind' => str_starts_with( $row->fullname, 't1_' ) ? 't1' : 't3', 'data' => $raw ) );
			} elseif ( ! $bare ) {
				$kind = str_starts_with( $row->fullname, 't1_' ) ? 'comment' : 'post';
				$bare = array(
					'title'     => $row->fullname,
					'subreddit' => '',
					'kind'      => $kind,
					'permalink' => 'post' === $kind ? 'https://www.reddit.com/comments/' . substr( $row->fullname, 3 ) . '/' : '',
				);
			}
		}
		$created  = $item ? $item->created_utc : null;
		if ( ! $item && $existing ) {
			$stored  = get_post_meta( $existing->ID, '_afr_created_utc', true );
			$created = '' === $stored ? null : (int) $stored;
		}
		$api_sort = min( array_filter( array( $row->upvoted_sort, $row->saved_sort ) ) ?: array( null ) );
		$date_gmt = SortDate::from( $api_sort, $created );

		$postarr = array(
			'post_type'     => PostTypes::ITEM,
			'post_status'   => 'private',
			'post_author'   => $this->user_id,
			'post_name'     => sanitize_title( "afr-{$this->user_id}-{$row->fullname}" ),
			'post_date_gmt' => $date_gmt,
			'post_date'     => get_date_from_gmt( $date_gmt ),
		);
		if ( $item ) {
			$postarr['post_title']   = '' !== $item->title ? $item->title : ( $existing ? $existing->post_title : Links::from_permalink( $item->permalink, $item->kind )['title'] );
			$postarr['post_content'] = $item->body;
		} elseif ( ! $existing ) {
			$postarr['post_title']   = $bare['title'];
			$postarr['post_content'] = '';
		}
		if ( $existing ) {
			$postarr['ID'] = $existing->ID;
		}

		// Reddit text is stored as written, whatever the capabilities of whoever is running the job.
		kses_remove_filters();
		$post_id = $existing ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		kses_init();
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			throw new \RuntimeException( 'Could not save ' . $row->fullname . ': ' . ( is_wp_error( $post_id ) ? $post_id->get_error_message() : 'unknown error' ) );
		}
		if ( (int) $row->post_id !== $post_id ) {
			$this->update_row( $row, array( 'post_id' => $post_id ) );
		}

		update_post_meta( $post_id, '_afr_fullname', $row->fullname );
		if ( $item ) {
			update_post_meta( $post_id, '_afr_permalink', wp_slash( $item->permalink ) );
			update_post_meta( $post_id, '_afr_url', wp_slash( $item->url ) );
			update_post_meta( $post_id, '_afr_author', wp_slash( $item->author ) );
			update_post_meta( $post_id, '_afr_created_utc', null === $item->created_utc ? '' : $item->created_utc );
		} elseif ( ! $existing ) {
			update_post_meta( $post_id, '_afr_permalink', wp_slash( $bare['permalink'] ) );
		}

		$this->set_terms( $post_id, PostTypes::SOURCE, self::row_sources( $row ) );
		$kind      = $item ? $item->kind : ( $bare['kind'] ?? '' );
		$subreddit = $item ? $item->subreddit : ( $bare['subreddit'] ?? '' );
		if ( '' !== $kind ) {
			$this->set_terms( $post_id, PostTypes::KIND, array( $kind ) );
		}
		if ( '' !== $subreddit ) {
			$this->set_terms( $post_id, PostTypes::SUBREDDIT, array( $subreddit ) );
		}
	}

	/**
	 * Assign terms by name, exactly: r/Cork and r/cork are different terms, though the database matches names
	 * loosely. Ids are passed explicitly because a numeric name (r/1234) would be read as a term id.
	 */
	private function set_terms( int $post_id, string $taxonomy, array $names ): void {
		$ids = array();
		foreach ( $names as $name ) {
			$similar = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'name'       => $name,
					'hide_empty' => false,
				)
			);
			$term_id = 0;
			foreach ( is_array( $similar ) ? $similar : array() as $term ) {
				if ( $term->name === $name ) {
					$term_id = (int) $term->term_id;
					break;
				}
			}
			if ( ! $term_id ) {
				// Another spelling of the name would own the slug, and WordPress then calls this one a duplicate.
				$args = $similar ? array( 'slug' => sanitize_title( $name ) . '-' . substr( md5( $name ), 0, 8 ) ) : array();
				$made = wp_insert_term( $name, $taxonomy, $args );
				if ( is_wp_error( $made ) ) {
					$made = array( 'term_id' => (int) $made->get_error_data( 'term_exists' ) );
				}
				$term_id = (int) $made['term_id'];
			}
			if ( $term_id ) {
				$ids[] = $term_id;
			}
		}
		wp_set_object_terms( $post_id, $ids, $taxonomy );
	}
}
