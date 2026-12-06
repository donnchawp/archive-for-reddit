<?php
/**
 * End-to-end checks inside WordPress Playground. Run with `make smoke`.
 */
require __DIR__ . '/lib.php';

use ArchiveForReddit\{App, Plugin};

// Every script must run to its end: one that stops early (exit, a fatal error) leaves its marker out and lib.php reports it.
$afr_scripts = [ 'archive', 'client', 'sync', 'fill', 'media', 'settings', 'import', 'runner', 'viewer', 'serve', 'privacy' ];

try {
	check( 'plugin active and App loads', class_exists( App::class ) );
	check( 'administrators get use_reddit_archive on activation', (bool) get_role( 'administrator' )->has_cap( Plugin::CAP ) );
	foreach ( $afr_scripts as $afr_script ) {
		require __DIR__ . "/$afr_script.php";
		$out[] = "done $afr_script";
	}
} catch ( Throwable $e ) {
	$out[] = 'FAIL exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}
