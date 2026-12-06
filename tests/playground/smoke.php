<?php
/**
 * End-to-end checks inside WordPress Playground. Run with `make smoke`.
 */
require __DIR__ . '/lib.php';

use ArchiveForReddit\{App, Plugin};

try {
	check( 'plugin active and App loads', class_exists( App::class ) );
	check( 'administrators get use_reddit_archive on activation', (bool) get_role( 'administrator' )->has_cap( Plugin::CAP ) );
	require __DIR__ . '/archive.php';
	require __DIR__ . '/client.php';
	require __DIR__ . '/sync.php';
	require __DIR__ . '/fill.php';
	require __DIR__ . '/media.php';
	require __DIR__ . '/settings.php';
	require __DIR__ . '/import.php';
	require __DIR__ . '/runner.php';
	require __DIR__ . '/viewer.php';
	require __DIR__ . '/serve.php';
	require __DIR__ . '/privacy.php';
} catch ( Throwable $e ) {
	$out[] = 'FAIL exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}
