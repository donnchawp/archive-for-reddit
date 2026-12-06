<?php
namespace ArchiveForReddit;

/** Cache-busting for the plugin's own stylesheets and scripts. */
final class Assets {
	/**
	 * The ?ver= for a file: part of a hash of its contents. Any change to the file gives it a new URL, so
	 * a browser or CDN never serves an old copy, even when files are updated without a version bump.
	 */
	public static function version( string $path ): string {
		return substr( (string) @md5_file( $path ), 0, 10 );
	}
}
