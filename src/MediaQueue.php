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

	/** Queue URLs not already queued for the item. Slot numbers only grow: a failed or done slot is never reused. */
	public function add( string $fullname, array $urls ): void {
		$table = Storage::table( 'media' );
		$next  = 1 + (int) $this->db->get_var(
			$this->db->prepare( "SELECT MAX(n) FROM $table WHERE user_id = %d AND fullname = %s", $this->user_id, $fullname )
		);
		$added = false;
		foreach ( $urls as $url ) {
			$exists = $this->db->get_var(
				$this->db->prepare( "SELECT id FROM $table WHERE user_id = %d AND fullname = %s AND url = %s", $this->user_id, $fullname, $url )
			);
			if ( $exists ) {
				continue;
			}
			$inserted = $this->db->insert(
				$table,
				array(
					'user_id'  => $this->user_id,
					'fullname' => $fullname,
					'n'        => $next,
					'url'      => $url,
				)
			);
			if ( $inserted ) {
				++$next;
				$added = true;
			}
		}
		if ( $added ) {
			$post_id = ( new Archive( $this->user_id ) )->post_id( $fullname );
			if ( $post_id ) {
				update_post_meta( $post_id, '_afr_has_images', 1 );
			}
		}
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
