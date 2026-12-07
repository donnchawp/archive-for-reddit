<?php
namespace ArchiveForReddit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/**
 * The user's archive as a CSV, streamed in batches: an archive can hold tens of thousands of items.
 * (No ABSPATH guard: row() is pure and tested without WordPress, like Item.)
 */
class CsvExport {
	const COLUMNS = array( 'id', 'kind', 'sources', 'subreddit', 'author', 'title', 'body', 'url', 'permalink', 'created_utc', 'first_seen', 'media_paths', 'media_urls' );
	const JOIN    = ' | ';
	const BATCH   = 500;
	const PATH    = 'export.csv';

	/**
	 * One CSV row. A cell a spreadsheet would read as a formula gets a leading single quote.
	 *
	 * @param array $item fullname, kind, subreddit, author, title, body, url, permalink, created_utc (?int),
	 *                    {upvoted,saved}_{first_seen,exported} (?string, GMT), media_paths and media_urls (lists).
	 * @return list<string> In COLUMNS order.
	 */
	public static function row( array $item ): array {
		$sources = array();
		foreach ( array( 'upvoted', 'saved' ) as $source ) {
			if ( null !== $item[ "{$source}_first_seen" ] || null !== $item[ "{$source}_exported" ] ) {
				$sources[] = $source;
			}
		}
		// When the archive first learned of the item: the API sighting, else the import that listed it.
		$seen = array_filter( array( $item['upvoted_first_seen'], $item['saved_first_seen'] ) ) ?: array_filter( array( $item['upvoted_exported'], $item['saved_exported'] ) );
		$cells = array(
			(string) $item['fullname'],
			(string) $item['kind'],
			2 === count( $sources ) ? 'both' : ( $sources[0] ?? '' ),
			(string) $item['subreddit'],
			(string) $item['author'],
			(string) $item['title'],
			(string) $item['body'],
			(string) $item['url'],
			(string) $item['permalink'],
			null === $item['created_utc'] ? '' : gmdate( 'Y-m-d\TH:i:s\Z', (int) $item['created_utc'] ),
			$seen ? gmdate( 'Y-m-d\TH:i:s\Z', strtotime( min( $seen ) . ' UTC' ) ) : '',
			implode( self::JOIN, $item['media_paths'] ),
			implode( self::JOIN, $item['media_urls'] ),
		);
		return array_map( array( self::class, 'safe' ), $cells );
	}

	/** Spreadsheets run a cell that starts with one of these as a formula. */
	private static function safe( string $cell ): string {
		return '' !== $cell && false !== strpos( "=+-@\t\r", $cell[0] ) ? "'" . $cell : $cell;
	}

	/** Sends the current user's CSV as a download, then ends the request. */
	public static function maybe_serve(): void {
		if ( App::URL_PATH . '/' . self::PATH !== App::request_path() ) {
			return;
		}
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to download this archive.', 'archive-for-reddit' ), '', array( 'response' => 403 ) );
		}
		Uploads::prepare_download();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="reddit-archive.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a large archive streams for longer than max_execution_time.
		$out = fopen( 'php://output', 'w' );
		self::write( $out, get_current_user_id(), true );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the response stream, not a file.
		exit;
	}

	/**
	 * Writes the BOM, the header and one row per item of the user, in pages by item id.
	 *
	 * @param resource $out
	 * @return int Rows written.
	 */
	public static function write( $out, int $user_id, bool $flush = false ): int {
		global $wpdb;
		$items = Storage::table( 'items' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the stream passed in (the response, or a file in tests), not a file to write.
		self::put( $out, self::COLUMNS );
		$after = 0;
		$count = 0;
		while ( true ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, fullname, post_id, upvoted_first_seen, saved_first_seen, upvoted_exported, saved_exported FROM $items WHERE user_id = %d AND id > %d ORDER BY id LIMIT %d", $user_id, $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from Storage::table(): the prefix and a constant.
			if ( ! $rows ) {
				break;
			}
			foreach ( self::details( $user_id, $rows ) as $item ) {
				self::put( $out, self::row( $item ) );
				++$count;
			}
			$after = (int) end( $rows )->id;
			if ( $flush ) {
				flush();
			}
		}
		return $count;
	}

	private static function put( $out, array $cells ): void {
		fputcsv( $out, $cells, ',', '"', '' );
	}

	/**
	 * Row data for a batch of bookkeeping rows.
	 *
	 * @param list<object> $rows
	 * @return list<array>
	 */
	private static function details( int $user_id, array $rows ): array {
		global $wpdb;
		$post_ids = array_values( array_filter( array_map( fn( $r ) => (int) $r->post_id, $rows ) ) );
		$posts    = array();
		$terms    = array( PostTypes::KIND => array(), PostTypes::SUBREDDIT => array() );
		if ( $post_ids ) {
			$in = implode( ',', $post_ids );
			foreach ( $wpdb->get_results( "SELECT ID, post_title, post_content FROM $wpdb->posts WHERE ID IN ($in)" ) as $post ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- integers only.
				$posts[ (int) $post->ID ] = $post;
			}
			update_meta_cache( 'post', $post_ids );
			foreach ( array_keys( $terms ) as $taxonomy ) {
				foreach ( wp_get_object_terms( $post_ids, $taxonomy, array( 'fields' => 'all_with_object_id' ) ) as $term ) {
					$terms[ $taxonomy ][ (int) $term->object_id ][] = $term->name;
				}
			}
		}
		$media     = self::media( $user_id, wp_list_pluck( $rows, 'fullname' ) );
		$out       = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row->post_id;
			$post  = $posts[ $id ] ?? null;
			$meta  = fn( string $key ) => $id ? (string) get_post_meta( $id, $key, true ) : '';
			$created = $meta( '_afr_created_utc' );
			$out[] = array(
				'fullname'           => $row->fullname,
				'kind'               => $terms[ PostTypes::KIND ][ $id ][0] ?? Item::kind_of( $row->fullname ),
				'subreddit'          => $terms[ PostTypes::SUBREDDIT ][ $id ][0] ?? '',
				'author'             => $meta( '_afr_author' ),
				'title'              => $post->post_title ?? '',
				'body'               => $post->post_content ?? '',
				'url'                => $meta( '_afr_url' ),
				'permalink'          => $meta( '_afr_permalink' ),
				'created_utc'        => '' === $created ? null : (int) $created,
				'upvoted_first_seen' => $row->upvoted_first_seen,
				'saved_first_seen'   => $row->saved_first_seen,
				'upvoted_exported'   => $row->upvoted_exported,
				'saved_exported'     => $row->saved_exported,
				'media_paths'        => $media[ $row->fullname ]['paths'] ?? array(),
				'media_urls'         => $media[ $row->fullname ]['urls'] ?? array(),
			);
			// A page of the archive is read once: don't keep tens of thousands of items' meta in memory.
			if ( $id ) {
				wp_cache_delete( $id, 'post_meta' );
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $fullnames
	 * @return array<string,array{paths:list<string>,urls:list<string>}> Downloaded paths and original addresses.
	 */
	private static function media( int $user_id, array $fullnames ): array {
		$by_item = array();
		foreach ( ( new MediaQueue( $user_id ) )->rows_for( $fullnames ) as $row ) {
			$by_item[ $row->fullname ]['urls'][]  = $row->url;
			$by_item[ $row->fullname ]['paths'] ??= array();
			if ( 'done' === $row->status && $row->local_path ) {
				$by_item[ $row->fullname ]['paths'][] = $row->local_path;
			}
		}
		return $by_item;
	}
}
