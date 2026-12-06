<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves a downloaded image through the plugin, to its owner only: administrators get no more than
 * anyone else. The files sit under uploads/archive-for-reddit/<user_id>/, which the web server is asked
 * to refuse.
 */
class ImageServer {
	/** What the file extension says it is: the only types sent, whatever the request asks for. */
	const TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
	);
	/** <user_id>/<fullname>/<n>.<ext>, as MediaQueue::done stores it. */
	const PATH_PATTERN = '#^(\d+)/(t[13]_[a-z0-9]+)/(\d+)\.([a-z]+)\z#';

	/** @param string $relative_path Relative to uploads/archive-for-reddit/: <user_id>/<fullname>/<n>.<ext>. */
	public static function url( int $user_id, string $relative_path ): string {
		return App::url( 'image/' . $relative_path );
	}

	public static function register(): void {
		add_action( 'parse_request', array( self::class, 'maybe_serve' ), 0 );
	}

	/** On /reddit-archive/image/…: sends the image or an error, then ends the request. */
	public static function maybe_serve(): void {
		$prefix  = App::URL_PATH . '/image/';
		$request = App::request_path();
		if ( ! str_starts_with( $request, $prefix ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared as a date, never output.
		$since    = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? (string) wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) : '';
		$response = self::respond( get_current_user_id(), rawurldecode( substr( $request, strlen( $prefix ) ) ), $since );
		if ( 200 === $response['status'] && ! Uploads::prepare_download() ) {
			// Compression would make Content-Length wrong: let the server work out the length.
			unset( $response['headers']['Content-Length'] );
		}
		status_header( $response['status'] );
		foreach ( $response['headers'] as $name => $value ) {
			header( "$name: $value" );
		}
		if ( $response['file'] ) {
			readfile( $response['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- a path checked by resolve().
		}
		exit;
	}

	/**
	 * What to send for a request: the status, headers and the file whose bytes follow, if any.
	 *
	 * @return array{status:int,headers:array<string,string>,file:?string}
	 */
	public static function respond( int $viewer, string $relative_path, string $if_modified_since = '' ): array {
		$refuse = fn( int $status ) => array( 'status' => $status, 'headers' => array( 'Cache-Control' => 'no-store' ), 'file' => null );
		if ( ! $viewer || ! user_can( $viewer, Plugin::CAP ) ) {
			return $refuse( 403 );
		}
		if ( ! preg_match( self::PATH_PATTERN, $relative_path, $m ) || ! isset( self::TYPES[ $m[4] ] ) ) {
			return $refuse( 404 );
		}
		if ( (int) $m[1] !== $viewer ) {
			return $refuse( 403 );
		}
		$file = self::resolve( $viewer, $relative_path );
		if ( null === $file ) {
			return $refuse( 404 );
		}
		$mtime   = (int) filemtime( $file );
		$headers = array(
			'Content-Type'           => self::TYPES[ $m[4] ],
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control'          => 'private, max-age=86400',
			'Last-Modified'          => gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT',
		);
		$since = '' === $if_modified_since ? false : strtotime( $if_modified_since );
		if ( false !== $since && $since >= $mtime ) {
			return array( 'status' => 304, 'headers' => $headers, 'file' => null );
		}
		$headers['Content-Length'] = (string) filesize( $file );
		return array( 'status' => 200, 'headers' => $headers, 'file' => $file );
	}

	/** The real path of the user's file, or null if it doesn't exist or leads out of their folder (a link, a `..`). */
	public static function resolve( int $user_id, string $relative_path ): ?string {
		$real = realpath( MediaQueue::root() . '/' . $relative_path );
		if ( false === $real || ! is_file( $real ) || ! self::inside( $real, $user_id ) ) {
			return null;
		}
		return isset( self::TYPES[ strtolower( pathinfo( $real, PATHINFO_EXTENSION ) ) ] ) ? $real : null;
	}

	/** Whether a resolved path is within the user's own folder: whole-directory match, so /12/ isn't /1/. */
	public static function inside( string $real_path, int $user_id ): bool {
		$dir = realpath( Uploads::user_dir( $user_id ) );
		return false !== $dir && str_starts_with( $real_path, rtrim( $dir, '/' ) . '/' );
	}
}
