<?php
/**
 * End-to-end checks inside WordPress Playground. Run with `make smoke`.
 */
require __DIR__ . '/lib.php';

use ArchiveForReddit\{App, Plugin};

// The scripts run in filename order: the number in front of each name is its place (a later one may use an earlier
// one's helpers, and 12-privacy.php's uninstall check drops the tables, so it runs last).
// Every script must run to its end: one that stops early (exit, a fatal error) leaves its marker out and lib.php reports it.
$afr_found   = array_diff( array_map( static fn( $f ) => basename( $f, '.php' ), glob( __DIR__ . '/*.php' ) ?: [] ), [ 'lib', 'smoke' ] );
$afr_scripts = array_values( preg_grep( '/^\d+-/', $afr_found ) );
sort( $afr_scripts );

try {
	// Which PHP the run used: make smoke-min must really be on the oldest supported one.
	$out[] = 'info PHP ' . PHP_VERSION;
	check( 'plugin active and App loads', class_exists( App::class ) );
	check( 'administrators get use_reddit_archive on activation', (bool) get_role( 'administrator' )->has_cap( Plugin::CAP ) );
	check( 'the numbered smoke scripts are found', [] !== $afr_scripts );
	// A script without its number would never run: say so rather than skip it.
	$afr_unnumbered = array_values( array_diff( $afr_found, $afr_scripts ) );
	check( 'every smoke script is numbered', [] === $afr_unnumbered, $afr_unnumbered );
	foreach ( $afr_scripts as $afr_script ) {
		require __DIR__ . "/$afr_script.php";
		$out[] = "done $afr_script";
	}
} catch ( Throwable $e ) {
	$out[] = 'FAIL exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}
