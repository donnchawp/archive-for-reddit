<?php
namespace ArchiveForReddit\Jobs;

use ArchiveForReddit\{Archive, PostTypes, Storage, Uploads};
use ArchiveForReddit\Export\ExportReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/**
 * Imports a Reddit data export as bare links, a batch at a time so a big one survives short runs.
 * Safe to call again with the same zip: progress is kept, and the zip's hash is recorded (and the zip
 * deleted) only when every row is in.
 */
class Import {
	const BATCH = 100;
	/** User option (per site): paths of uploaded exports waiting to be imported. The runner takes them from here. */
	const PENDING_META = 'afr_pending_imports';
	/** User option (per site): for an export part way through, hash => counts so far and how many rows are done. */
	const PROGRESS_META = 'afr_import_progress';

	private Archive $archive;
	private int $user_id;
	private \Closure $clock;

	/** @param ?\Closure $clock Returns the time like microtime(true); tests pass their own. */
	public function __construct( Archive $archive, int $user_id, ?\Closure $clock = null ) {
		$this->archive = $archive;
		$this->user_id = $user_id;
		$this->clock   = $clock ?? static fn(): float => microtime( true );
	}

	/** @param float $deadline Same clock as above: no further batch starts after it. */
	public function run( string $zip_path, float $deadline ): JobResult {
		return PostTypes::deferring_term_counts( fn() => $this->import( $zip_path, $deadline ) );
	}

	private function import( string $zip_path, float $deadline ): JobResult {
		// Only copies kept by queue() are ours to read and delete, never a file the user pointed us at.
		if ( ! self::is_stored( $this->user_id, $zip_path ) ) {
			$this->forget( $zip_path );
			return new JobResult( 0, true, null, array( 'Refusing to import a file outside the archive\'s imports folder.' ) );
		}
		try {
			$export = ExportReader::read( $zip_path );
		} catch ( \RuntimeException $e ) {
			// Retrying won't make it a zip: drop it so the runner doesn't loop on it.
			$this->discard( $zip_path );
			return new JobResult( 0, true, null, array( $e->getMessage() ) );
		}
		if ( self::imported( $this->user_id, $export->hash ) ) {
			$this->discard( $zip_path );
			return new JobResult( 0, true );
		}

		$all      = get_user_option( self::PROGRESS_META, $this->user_id );
		$all      = is_array( $all ) ? $all : array();
		$progress = ( $all[ $export->hash ] ?? array() ) + array( 'offset' => 0, 'new' => 0, 'already' => 0, 'at' => gmdate( 'Y-m-d H:i:s' ) );
		$total    = count( $export->refs );
		$done     = 0;

		while ( $progress['offset'] < $total ) {
			if ( ( $this->clock )() >= $deadline ) {
				return new JobResult( $done, false );
			}
			foreach ( array_slice( $export->refs, $progress['offset'], self::BATCH ) as $ref ) {
				$this->archive->mark_exported( $ref, $progress['at'] ) ? ++$progress['new'] : ++$progress['already'];
				++$progress['offset'];
				++$done;
			}
			// After every batch, so a run that dies (a fatal error, PHP's time limit) resumes where it got to.
			if ( $progress['offset'] < $total ) {
				$all[ $export->hash ] = $progress;
				update_user_option( $this->user_id, self::PROGRESS_META, $all );
			}
		}

		global $wpdb;
		$wpdb->insert(
			Storage::table( 'imports' ),
			array(
				'user_id'     => $this->user_id,
				'hash'        => $export->hash,
				'imported_at' => $progress['at'],
				'summary'     => wp_json_encode(
					array(
						'read'     => $total,
						'new'      => $progress['new'],
						'already'  => $progress['already'],
						'skipped'  => $export->skipped,
						'warnings' => $export->warnings,
					)
				),
			)
		);
		unset( $all[ $export->hash ] );
		$all ? update_user_option( $this->user_id, self::PROGRESS_META, $all ) : delete_user_option( $this->user_id, self::PROGRESS_META );
		$this->discard( $zip_path );
		return new JobResult( $done, true );
	}

	public static function imported( int $user_id, string $hash ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Storage::table( 'imports' ) . ' WHERE user_id = %d AND hash = %s', $user_id, $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from Storage::table(): the prefix and a constant.
	}

	/** @return ?array{read:int,new:int,already:int,skipped:array<string,int>,warnings:list<string>,at:string} */
	public static function last_summary( int $user_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT summary, imported_at FROM ' . Storage::table( 'imports' ) . ' WHERE user_id = %d ORDER BY imported_at DESC LIMIT 1', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from Storage::table(): the prefix and a constant.
		if ( ! $row ) {
			return null;
		}
		$summary = json_decode( (string) $row->summary, true );
		return is_array( $summary ) ? $summary + array( 'at' => $row->imported_at ) : null;
	}

	/** @return list<string> */
	public static function pending( int $user_id ): array {
		$paths = get_user_option( self::PENDING_META, $user_id );
		return is_array( $paths ) ? array_values( $paths ) : array();
	}

	/**
	 * Copies a zip into the user's private imports folder (named by its hash) and queues the copy; the
	 * original is left alone. A file already in that folder is queued under its real path, so a link in
	 * the folder is never what gets queued.
	 *
	 * @return string|false Where the copy is, or false when it couldn't be stored.
	 */
	public static function queue( int $user_id, string $zip_path ): string|false {
		Uploads::protect();
		$dir = Uploads::imports_dir( $user_id );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		// The real folder, so a copy and a later queue() of that copy name the same path.
		$dir = realpath( $dir );
		if ( false === $dir ) {
			return false;
		}
		if ( self::is_stored( $user_id, $zip_path ) ) {
			$stored = (string) realpath( $zip_path );
		} else {
			$hash   = hash_file( 'sha256', $zip_path );
			$stored = "$dir/$hash.zip";
			if ( false === $hash || ( ! is_file( $stored ) && ! copy( $zip_path, $stored ) ) ) {
				return false;
			}
		}
		$paths = self::pending( $user_id );
		if ( ! in_array( $stored, $paths, true ) ) {
			$paths[] = $stored;
			update_user_option( $user_id, self::PENDING_META, $paths );
		}
		return $stored;
	}

	/** Whether the file sits directly in the user's imports folder. */
	private static function is_stored( int $user_id, string $path ): bool {
		$dir  = realpath( Uploads::imports_dir( $user_id ) );
		$file = realpath( $path );
		return false !== $dir && false !== $file && dirname( $file ) === $dir && is_file( $file );
	}

	private function forget( string $zip_path ): void {
		$paths = array_values( array_diff( self::pending( $this->user_id ), array( $zip_path ) ) );
		$paths ? update_user_option( $this->user_id, self::PENDING_META, $paths ) : delete_user_option( $this->user_id, self::PENDING_META );
	}

	/** Takes the stored zip off the queue and deletes it. */
	private function discard( string $zip_path ): void {
		$this->forget( $zip_path );
		wp_delete_file( $zip_path );
	}
}
