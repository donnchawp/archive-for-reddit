<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Where the plugin keeps files: uploads/archive-for-reddit/<user_id>/, closed to direct web access. */
class Uploads {
	const HTACCESS = "# Archive for Reddit: files here are not for the web.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
	const INDEX    = "<?php\n// Silence is golden.\n";

	public static function user_dir( int $user_id ): string {
		return MediaQueue::root() . '/' . $user_id;
	}

	/**
	 * A new temp file in the item's image folder (made if needed) to write an image into, or null when the fullname
	 * isn't one to trust with a folder or no file could be made. Hand it to place() or discard().
	 */
	public static function reserve( int $user_id, string $fullname ): ?string {
		if ( ! Item::is_valid_fullname( $fullname ) ) {
			return null;
		}
		self::protect();
		$dir = self::user_dir( $user_id ) . '/' . $fullname;
		wp_mkdir_p( $dir );
		if ( ! is_dir( $dir ) ) {
			return null;
		}
		$tmp = @tempnam( $dir, '.part-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a fallback is caught below.
		if ( false === $tmp ) {
			return null;
		}
		// tempnam() quietly falls back to the system temp folder when it can't write here (uploads owned by another
		// user): the image would be "saved" where nothing serves it.
		if ( realpath( dirname( $tmp ) ) !== realpath( $dir ) ) {
			wp_delete_file( $tmp );
			return null;
		}
		return $tmp;
	}

	/** Renames a filled temp file from reserve() to $name beside it, readable by the web server. */
	public static function place( string $tmp, string $name ): bool {
		$file = dirname( $tmp ) . '/' . $name;
		if ( ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same folder, so atomic.
			return false;
		}
		// The temp file is private to the job's OS user: give the image the permissions uploads get, so the web server can read it.
		chmod( $file, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return true;
	}

	/** Deletes a temp file from reserve() and, when nothing else is in it, its folder. */
	public static function discard( string $tmp ): void {
		wp_delete_file( $tmp );
		@rmdir( dirname( $tmp ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a folder holding earlier images stays.
	}

	/**
	 * The real path of $path when it lies inside the folder $root, else null. Links are resolved first, so one
	 * leading out of $root (or a `..`) fails.
	 */
	public static function contains( string $root, string $path ): ?string {
		$real = realpath( $path );
		return false !== $real && self::is_within( $real, $root ) ? $real : null;
	}

	/** Whether an already resolved path is inside the folder $root: a whole-folder match, so /12/ isn't /1/. */
	public static function is_within( string $real_path, string $root ): bool {
		$base = realpath( $root );
		return false !== $base && str_starts_with( $real_path, rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR );
	}

	/** Where a user's uploaded exports wait to be imported. */
	public static function imports_dir( int $user_id ): string {
		return self::user_dir( $user_id ) . '/imports';
	}

	/**
	 * Gets the output ready for a file download: no compression, no buffers in the way. Returns whether the
	 * bytes will go out as they are (false: compression is still on, so a Content-Length would be wrong).
	 * Buffers that can't be removed are left alone rather than looped on.
	 */
	public static function prepare_download(): bool {
		// phpcs:ignore WordPress.PHP.IniSet.Risky,Squiz.PHP.DiscouragedFunctions.Discouraged -- this response only, and only to stop it being compressed.
		@ini_set( 'zlib.output_compression', 'Off' );
		while ( ob_get_level() && @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a buffer that can't be removed returns false.
		}
		return ! filter_var( ini_get( 'zlib.output_compression' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Makes uploads/archive-for-reddit/ refuse direct requests: Apache honours the .htaccess, and the
	 * index.php stops directory listings elsewhere. Servers that ignore .htaccess (nginx) need their
	 * own rule. Run on activation and before anything is written there.
	 */
	public static function protect(): void {
		$root = MediaQueue::root();
		wp_mkdir_p( $root );
		foreach ( array( '.htaccess' => self::HTACCESS, 'index.php' => self::INDEX ) as $name => $contents ) {
			if ( ! is_file( "$root/$name" ) ) {
				file_put_contents( "$root/$name", $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a few bytes at a fixed path.
			}
		}
	}
}
