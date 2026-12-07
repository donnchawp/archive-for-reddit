<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One user's image downloads: a slot per URL, retried up to 3 times. */
class MediaQueue {
	const MAX_ATTEMPTS = 3;

	private int $user_id;
	private \wpdb $db;

	/** Where images live: <root>/<user_id>/<fullname>/<n>.<ext>. */
	public static function root(): string {
		return wp_upload_dir( null, false )['basedir'] . '/archive-for-reddit';
	}

	public function __construct( int $user_id ) {
		global $wpdb;
		$this->user_id = $user_id;
		$this->db      = $wpdb;
	}

	/** Queue the images in an item's Reddit data (see Images::extract). */
	public function add_from( string $fullname, array $raw ): void {
		$this->add( $fullname, Images::extract( $raw ) );
	}

	/**
	 * Queue http(s) URLs not already queued for the item; any other address is dropped here, so an item is only
	 * flagged as having images when it has one the viewer can show. Slot numbers only grow: a failed or done slot is
	 * never reused.
	 *
	 * @return array<string,object{id:int,n:int}> The slots added, by URL.
	 */
	public function add( string $fullname, array $urls ): array {
		// Addresses come from Reddit's JSON: only http(s) ones are worth a slot (the downloader and the page take no other).
		$urls = array_filter( $urls, static fn( $url ): bool => 1 === preg_match( '#^https?://#i', (string) $url ) );
		if ( ! $urls ) {
			return array();
		}
		$table = Storage::table( 'media' );
		$next  = 1 + (int) $this->db->get_var(
			$this->db->prepare( "SELECT MAX(n) FROM $table WHERE user_id = %d AND fullname = %s", $this->user_id, $fullname )
		);
		$added = array();
		foreach ( $urls as $url ) {
			// The unique key (user, item, URL) turns away a URL already queued.
			$inserted = $this->db->query(
				$this->db->prepare( "INSERT IGNORE INTO $table (user_id, fullname, n, url) VALUES (%d, %s, %d, %s)", $this->user_id, $fullname, $next, $url )
			);
			if ( 1 === (int) $inserted ) {
				$added[ $url ] = (object) array( 'id' => (int) $this->db->insert_id, 'n' => $next );
				++$next;
			}
		}
		if ( $added ) {
			$post_id = ( new Archive( $this->user_id ) )->post_id( $fullname );
			if ( $post_id ) {
				update_post_meta( $post_id, '_afr_has_images', 1 );
			}
		}
		return $added;
	}

	/**
	 * The image slots of these items, each item's in slot order.
	 *
	 * @param list<string> $fullnames
	 * @return list<object{fullname:string,url:string,status:string,local_path:?string}>
	 */
	public function rows_for( array $fullnames ): array {
		if ( ! $fullnames ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $fullnames ), '%s' ) );
		return $this->db->get_results(
			$this->db->prepare(
				'SELECT fullname, url, status, local_path FROM ' . Storage::table( 'media' ) . " WHERE user_id = %d AND fullname IN ( $marks ) ORDER BY fullname, n", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
				array_merge( array( $this->user_id ), $fullnames )
			)
		);
	}

	/** @return list<object{id:string,fullname:string,n:string,url:string}> */
	public function pending( int $limit ): array {
		return $this->db->get_results(
			$this->db->prepare(
				'SELECT id, fullname, n, url FROM ' . Storage::table( 'media' ) . " WHERE user_id = %d AND status = 'pending' ORDER BY id LIMIT %d",
				$this->user_id,
				$limit
			)
		);
	}

	/** @param string $relative_path Relative to uploads/archive-for-reddit/: <user_id>/<fullname>/<n>.<ext>. */
	public function done( int $id, string $relative_path ): void {
		$this->db->update( Storage::table( 'media' ), array( 'status' => 'done', 'local_path' => $relative_path ), array( 'id' => $id, 'user_id' => $this->user_id ) );
	}

	public function failed_attempt( int $id ): void {
		$table    = Storage::table( 'media' );
		$attempts = 1 + (int) $this->db->get_var( $this->db->prepare( "SELECT attempts FROM $table WHERE id = %d AND user_id = %d", $id, $this->user_id ) );
		$this->db->update(
			$table,
			array(
				'attempts' => $attempts,
				'status'   => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
			),
			array( 'id' => $id, 'user_id' => $this->user_id )
		);
	}
}
