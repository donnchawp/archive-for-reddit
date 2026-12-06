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

	/** Where a user's uploaded exports wait to be imported. */
	public static function imports_dir( int $user_id ): string {
		return self::user_dir( $user_id ) . '/imports';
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
