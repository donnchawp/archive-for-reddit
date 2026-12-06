<?php
namespace ArchiveForReddit;

use ArchiveForReddit\Jobs\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-off import of the Python prototype's archive (<data_dir>/archive.db and <data_dir>/media/) into a user's
 * archive. Items keep their first-seen dates, sources and archived text, in the order the prototype listed them;
 * downloaded images are copied (never moved), queued ones stay queued, given-up ones stay given up. Safe to run again:
 * an image the prototype has but the archive doesn't yet (an earlier copy failed, or a plugin sync queued it) is copied
 * on the next run. An item the plugin already synced moves to the prototype's dates when they are earlier.
 */
class Migrate {
	/** The lock lasts this long plus LOCK_PER_ITEM for each item: long enough to finish, short enough to free a crashed run. */
	const LOCK_BASE     = 600;
	const LOCK_PER_ITEM = 0.2;
	/** Source extensions accepted, and the type the file must really be. */
	const EXT_MIME = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
	);
	const PROGRESS_EVERY = 100;
	const COPY_HINT      = '. If the folder is read-only, copy the whole data folder somewhere writable and run this on the copy: a database in WAL mode needs to be able to write its lock files.';

	private int $user_id;
	private string $data_dir;
	private ?string $media_root;
	private Archive $archive;
	private MediaQueue $queue;
	/** @var array{items:int,moved:int,media:int,queued:int,failed:int,skipped:int} */
	private array $counts = array( 'items' => 0, 'moved' => 0, 'media' => 0, 'queued' => 0, 'failed' => 0, 'skipped' => 0 );

	/**
	 * @param callable(int,int):void|null $progress Called with (items done, total) every PROGRESS_EVERY items and at the end.
	 * @return array{items:int,moved:int,media:int,queued:int,failed:int,skipped:int} Items added, existing items moved to
	 *         earlier dates, image files copied, images left to download, images carried over as given up, items skipped
	 *         (no usable data). A second run returns zeros (except skipped).
	 * @throws \RuntimeException When the archive can't be read or another run holds the user's lock.
	 */
	public static function run( int $user_id, string $data_dir, ?callable $progress = null ): array {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			throw new \RuntimeException( 'The pdo_sqlite PHP extension is not installed, so archive.db can\'t be read.' );
		}
		$data_dir = rtrim( $data_dir, '/' );
		$db_file  = $data_dir . '/archive.db';
		if ( ! is_file( $db_file ) || ! is_readable( $db_file ) ) {
			throw new \RuntimeException( "No readable archive.db in $data_dir." );
		}
		$db    = self::open( $db_file );
		$total = (int) $db->query( 'SELECT COUNT(*) FROM items' )->fetchColumn();
		$lock  = Runner::acquire( $user_id, self::LOCK_BASE + (int) ceil( $total * self::LOCK_PER_ITEM ) );
		if ( null === $lock ) {
			throw new \RuntimeException( 'Another run for this user is in progress. Try again when it has finished.' );
		}
		try {
			return ( new self( $user_id, $data_dir ) )->migrate( $db, $progress );
		} catch ( \PDOException $e ) {
			throw new \RuntimeException( 'Cannot read ' . $db_file . ': ' . $e->getMessage(), 0, $e );
		} finally {
			Runner::release( $user_id, $lock );
		}
	}

	private function __construct( int $user_id, string $data_dir ) {
		$this->user_id    = $user_id;
		$this->data_dir   = $data_dir;
		$root             = realpath( $data_dir . '/media' );
		$this->media_root = false === $root ? null : $root;
		$this->archive    = new Archive( $user_id );
		$this->queue      = new MediaQueue( $user_id );
	}

	/** Read-only, so nothing in the prototype's folder is written to (a WAL database may still need its lock files). */
	private static function open( string $db_file ): \PDO {
		// PHP 8.4 moved the driver's constants to Pdo\Sqlite and deprecates the old ones.
		// The names differ, not just the class: PDO::SQLITE_ATTR_OPEN_FLAGS and PDO::SQLITE_OPEN_READONLY before.
		if ( class_exists( 'Pdo\Sqlite' ) ) {
			$attr     = constant( 'Pdo\Sqlite::ATTR_OPEN_FLAGS' );
			$readonly = constant( 'Pdo\Sqlite::OPEN_READONLY' );
		} else {
			$attr     = constant( 'PDO::SQLITE_ATTR_OPEN_FLAGS' );
			$readonly = constant( 'PDO::SQLITE_OPEN_READONLY' );
		}
		try {
			$db = new \PDO( 'sqlite:' . $db_file, null, null, array( \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, $attr => $readonly ) );
			$db->query( 'SELECT 1 FROM items LIMIT 1' )->closeCursor();
			return $db;
		} catch ( \PDOException $e ) {
			throw new \RuntimeException( 'Cannot read ' . $db_file . ': ' . $e->getMessage() . self::COPY_HINT, 0, $e );
		}
	}

	private function migrate( \PDO $db, ?callable $progress ): array {
		$media = array();
		foreach ( $db->query( 'SELECT fullname, url, local_path, status FROM media ORDER BY fullname, n' ) as $row ) {
			$media[ $row['fullname'] ][] = $row;
		}
		// The prototype's own order (its CSV and viewer): the later of the two first-seen dates, then post date.
		$items = $db->query(
			"SELECT fullname, upvoted_first_seen, saved_first_seen, raw_json FROM items
			ORDER BY MAX(COALESCE(upvoted_first_seen, ''), COALESCE(saved_first_seen, '')) DESC, created_utc DESC, rowid"
		)->fetchAll( \PDO::FETCH_ASSOC );

		$total     = count( $items );
		$last_sort = PHP_INT_MAX;
		foreach ( $items as $i => $row ) {
			$last_sort = $this->item( $row, $media[ $row['fullname'] ] ?? array(), $last_sort );
			if ( $progress && 0 === ( $i + 1 ) % self::PROGRESS_EVERY ) {
				$progress( $i + 1, $total );
			}
		}
		if ( $progress && $total % self::PROGRESS_EVERY ) {
			$progress( $total, $total );
		}
		return $this->counts;
	}

	/**
	 * Records one item and its images.
	 *
	 * @return int Timestamp of the item's sort date, so the next item sorts below it.
	 */
	private function item( array $row, array $media, int $last_sort ): int {
		$data = json_decode( (string) $row['raw_json'], true );
		$seen = array();
		foreach ( array( 'upvoted', 'saved' ) as $source ) {
			$text = (string) $row[ "{$source}_first_seen" ];
			if ( '' === $text ) {
				continue;
			}
			$at = strtotime( $text );
			if ( false === $at ) {
				$seen = array(); // A date we can't read: skip the item rather than record it with the wrong sources.
				break;
			}
			$seen[ $source ] = $at;
		}
		if ( ! is_array( $data ) || ( $data['name'] ?? null ) !== $row['fullname'] || ! $seen ) {
			++$this->counts['skipped'];
			return $last_sort;
		}

		// Items from one run share a first-seen time, and sorting by it alone would lose their order: count each back
		// from the item's order key by its place in the list (never to or past the item above it).
		$key   = max( $seen );
		$sort  = min( $key, $last_sort - 1 );
		$item  = Item::from_child( array( 'kind' => str_starts_with( $row['fullname'], 't1_' ) ? 't1' : 't3', 'data' => $data ) );
		$new   = false;
		$moved = false;
		foreach ( $seen as $source => $at ) {
			$result = $this->archive->record_earlier( $item, $source, gmdate( 'Y-m-d H:i:s', $at ), $key - $sort, gmdate( 'Y-m-d H:i:s', $key ) );
			$new    = $new || Archive::RECORDED_NEW === $result;
			$moved  = $moved || Archive::RECORDED_MOVED === $result;
		}
		$this->counts['items'] += $new ? 1 : 0;
		$this->counts['moved'] += $moved && ! $new ? 1 : 0;

		foreach ( $media as $m ) {
			$this->media( $row['fullname'], $m );
		}
		return $sort;
	}

	private function media( string $fullname, array $m ): void {
		global $wpdb;
		$table = Storage::table( 'media' );
		$find  = fn() => $wpdb->get_row( $wpdb->prepare( "SELECT id, n, status FROM $table WHERE user_id = %d AND fullname = %s AND url = %s", $this->user_id, $fullname, $m['url'] ) );
		$row   = $find();
		if ( $row && 'done' === $row->status ) {
			return;
		}
		if ( $row ) {
			// Queued before (an earlier run whose copy failed, or the plugin's own sync): the prototype's file is still
			// better than a download that may be gone from Reddit, so fetch it when we have it.
			if ( 'done' === $m['status'] && $this->copy( $fullname, (int) $row->id, (int) $row->n, (string) $m['local_path'] ) ) {
				++$this->counts['media'];
			}
			return;
		}
		$this->queue->add( $fullname, array( $m['url'] ) );
		$row = $find();
		if ( ! $row ) {
			return;
		}

		if ( 'failed' === $m['status'] ) {
			for ( $i = 0; $i < MediaQueue::MAX_ATTEMPTS; $i++ ) {
				$this->queue->failed_attempt( (int) $row->id );
			}
			++$this->counts['failed'];
		} elseif ( 'done' === $m['status'] && $this->copy( $fullname, (int) $row->id, (int) $row->n, (string) $m['local_path'] ) ) {
			++$this->counts['media'];
		} else {
			++$this->counts['queued']; // Pending, or "done" with no file we trust: download it again.
		}
	}

	private function copy( string $fullname, int $id, int $n, string $local_path ): bool {
		$trusted = $this->trusted_file( $local_path );
		if ( null === $trusted || ! preg_match( '/^t[13]_[a-z0-9]+$/', $fullname ) ) {
			return false;
		}
		[ $source, $mime ] = $trusted;
		Uploads::protect();
		$dir = Uploads::user_dir( $this->user_id ) . '/' . $fullname;
		wp_mkdir_p( $dir );
		$tmp = tempnam( $dir, '.part-' );
		if ( false === $tmp ) {
			return false;
		}
		$name = "$n." . Media::MIME_EXT[ $mime ];
		if ( ! @copy( $source, $tmp ) || ! rename( $tmp, "$dir/$name" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- same folder, so atomic; a failed copy is just "not copied".
			wp_delete_file( $tmp );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- nothing was saved.
			return false;
		}
		chmod( "$dir/$name", defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod -- as Jobs\Media does.
		$this->queue->done( $id, $this->user_id . '/' . $fullname . '/' . $name );
		return true;
	}

	/** @return array{0:string,1:string}|null The real path and image type of a file under <data_dir>/media that is a small image of an allowed type. */
	private function trusted_file( string $local_path ): ?array {
		if ( '' === $local_path || null === $this->media_root ) {
			return null;
		}
		$real = realpath( $this->data_dir . '/' . $local_path ); // Resolves symlinks: one pointing out of media/ fails the check below.
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) || ! str_starts_with( $real, $this->media_root . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		$ext  = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
		$size = filesize( $real );
		if ( ! isset( self::EXT_MIME[ $ext ] ) || ! $size || $size > Media::MAX_BYTES ) {
			return null;
		}
		$mime = wp_get_image_mime( $real );
		if ( self::EXT_MIME[ $ext ] !== $mime ) {
			return null;
		}
		return array( $real, $mime );
	}
}
