<?php
/**
 * End-to-end checks inside WordPress Playground. Run with `make smoke`.
 */
require __DIR__ . '/lib.php';

use ArchiveForReddit\{App, Plugin};

// Every script must run to its end: one that stops early (exit, a fatal error) leaves its marker out and lib.php reports it.
$afr_scripts = [ 'archive', 'client', 'sync', 'fill', 'media', 'settings', 'import', 'runner', 'viewer', 'serve', 'migrate', 'privacy' ];

try {
	// Which PHP the run used: make smoke-min must really be on the oldest supported one.
	$out[] = 'info PHP ' . PHP_VERSION;
	check( 'plugin active and App loads', class_exists( App::class ) );
	check( 'administrators get use_reddit_archive on activation', (bool) get_role( 'administrator' )->has_cap( Plugin::CAP ) );
	// A script that is in the folder but not in the list would be silently skipped.
	$afr_files = array_map( static fn( $f ) => basename( $f, '.php' ), glob( __DIR__ . '/*.php' ) );
	$afr_files = array_values( array_diff( $afr_files, [ 'lib', 'smoke' ] ) );
	$afr_listed = $afr_scripts;
	sort( $afr_files );
	sort( $afr_listed );
	check( 'every tests/playground script is listed in $afr_scripts and none is missing', $afr_files === $afr_listed, [ 'unlisted' => array_values( array_diff( $afr_files, $afr_listed ) ), 'missing' => array_values( array_diff( $afr_listed, $afr_files ) ) ] );
	foreach ( $afr_scripts as $afr_script ) {
		require __DIR__ . "/$afr_script.php";
		$out[] = "done $afr_script";
	}
} catch ( Throwable $e ) {
	$out[] = 'FAIL exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}
