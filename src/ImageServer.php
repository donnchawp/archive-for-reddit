<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Where a downloaded image is served from: through the plugin, after a check that the viewer owns it. */
class ImageServer {
	/** @param string $relative_path Relative to uploads/archive-for-reddit/: <user_id>/<fullname>/<n>.<ext>. */
	public static function url( int $user_id, string $relative_path ): string {
		return App::url( 'image/' . $relative_path );
	}
}
