<?php
namespace ArchiveForReddit\Jobs;

use ArchiveForReddit\{MediaQueue, Uploads};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Downloads a user's queued images, at most one a second. A download is streamed to a temp file in the
 * item's folder, checked, then renamed into place; anything that isn't a real image is a failed attempt.
 */
class Media {
	const BATCH     = 20;
	const MAX_BYTES = 52428800;
	const TIMEOUT   = 30;
	/** Imgur answers HTTP 200 with this picture for images that were deleted. */
	const PLACEHOLDERS = array( 'https://i.imgur.com/removed.png' );
	/** The image types kept, by what the file really is, and the extension each is saved under. */
	const MIME_EXT     = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
	);
	const DEFAULT_WAIT = 60;
	const MAX_WAIT     = 3600;

	/** @var array<int,float> user id => when their last download started, kept across runs in this process. */
	private static array $last_download = array();

	private MediaQueue $queue;
	private int $user_id;

	public function __construct( MediaQueue $queue, int $user_id ) {
		$this->queue   = $queue;
		$this->user_id = $user_id;
	}

	/** @param float $deadline microtime(true) after which no further download starts. */
	public function run( float $deadline ): JobResult {
		$done  = 0;
		$tried = array();
		while ( true ) {
			// An image that failed this run stays pending for the next one, not for an immediate retry.
			$next = null;
			foreach ( $this->queue->pending( self::BATCH + count( $tried ) ) as $row ) {
				if ( ! isset( $tried[ (int) $row->id ] ) ) {
					$next = $row;
					break;
				}
			}
			if ( ! $next ) {
				return new JobResult( $done, ! $this->queue->pending( 1 ) );
			}

			if ( $this->next_slot() >= $deadline ) {
				return new JobResult( $done, false );
			}

			$tried[ (int) $next->id ] = true;
			$outcome                  = $this->download( $next );
			if ( is_int( $outcome ) ) {
				return new JobResult( $done, false, $outcome );
			}
			if ( $outcome ) {
				++$done;
			}
		}
	}

	/** When this user's next download may start: a second after their last one began. */
	private function next_slot(): float {
		return ( self::$last_download[ $this->user_id ] ?? 0.0 ) + 1.0;
	}

	/** @return bool|int True when saved, false for a failed attempt, or seconds to wait when the host asked. */
	private function download( object $row ): bool|int {
		$id = (int) $row->id;
		// The fullname names a folder: only a well-formed one is trusted with a write.
		if ( ! preg_match( '/^t[13]_[a-z0-9]+$/', $row->fullname ) ) {
			$this->queue->failed_attempt( $id );
			return false;
		}

		Uploads::protect();
		$dir = Uploads::user_dir( $this->user_id ) . '/' . $row->fullname;
		wp_mkdir_p( $dir );
		$tmp = tempnam( $dir, '.part-' );
		if ( false === $tmp ) {
			$this->queue->failed_attempt( $id );
			return false;
		}

		// The wait and the stamp sit right before the request: the folder and temp-file work above takes time
		// of its own, and stamping before it would let two requests come less than a second apart.
		$slot = $this->next_slot();
		if ( $slot > microtime( true ) ) {
			usleep( (int) ( ( $slot - microtime( true ) ) * 1000000 ) );
		}
		self::$last_download[ $this->user_id ] = microtime( true );
		$response                              = wp_safe_remote_get(
			$row->url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 5,
				'stream'              => true,
				'filename'            => $tmp,
				// One byte over the cap, so a bigger file is seen as bigger instead of silently cut.
				'limit_response_size' => self::MAX_BYTES + 1,
				'user-agent'          => 'wordpress:archive-for-reddit:v' . ARCHIVE_FOR_REDDIT_VERSION,
			)
		);
		$verdict  = $this->judge( $response, $tmp );
		if ( is_string( $verdict ) ) {
			$name = $row->n . '.' . $verdict;
			if ( rename( $tmp, "$dir/$name" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same folder, so atomic.
				// The temp file is private to the job's OS user: give the image the permissions uploads get, so the web server can read it.
				chmod( "$dir/$name", defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod
				$this->queue->done( $id, $this->user_id . '/' . $row->fullname . '/' . $name );
				return true;
			}
			$verdict = null;
		}
		wp_delete_file( $tmp );
		// Nothing was saved: don't leave an empty folder (it stays when it holds earlier images).
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		if ( is_int( $verdict ) ) {
			return $verdict;
		}
		$this->queue->failed_attempt( $id );
		return false;
	}

	/**
	 * @param array|\WP_Error $response
	 * @return string|int|null The extension to save under (from the file's own type) when it is a good image, seconds to wait when the
	 *                         host asked, null for a failed attempt.
	 */
	private function judge( $response, string $tmp ): string|int|null {
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status || 503 === $status ) {
			$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			return $wait > 0 ? min( $wait, self::MAX_WAIT ) : self::DEFAULT_WAIT;
		}
		if ( 200 !== $status ) {
			return null;
		}
		$mime = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
		if ( ! str_starts_with( $mime, 'image/' ) ) {
			return null;
		}
		// Images, unlike the API, may redirect: judge where the request ended.
		$http  = $response['http_response'] ?? null;
		$final = $http instanceof \WP_HTTP_Requests_Response ? (string) $http->get_response_object()->url : '';
		if ( in_array( $final, self::PLACEHOLDERS, true ) ) {
			return null;
		}
		clearstatcache( true, $tmp );
		$size = filesize( $tmp );
		if ( ! $size || $size > self::MAX_BYTES ) {
			return null;
		}
		// What the host says is only a hint: the bytes decide, and only these types are kept (an SVG can carry script).
		return self::MIME_EXT[ (string) wp_get_image_mime( $tmp ) ] ?? null;
	}
}
