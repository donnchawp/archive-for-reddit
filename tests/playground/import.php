<?php
/**
 * Export import checks: bare links from the fixture export, re-import, resuming in batches, the stored
 * zip hand-off and the protected uploads folder. Required from smoke.php after settings.php; before privacy.php, whose uninstall check drops the tables
 * (uses afr_user(), afr_throws(), afr_row(), afr_post(), afr_import_count()).
 */

use ArchiveForReddit\{Archive, Plugin, Settings, Storage, Uploads};
use ArchiveForReddit\Export\ExportRef;
use ArchiveForReddit\Jobs\Import;

wp_set_current_user( 0 );

function afr_export_zip( ?array $files = null ): string {
	$dir = ARCHIVE_FOR_REDDIT_DIR . 'tests/fixtures/export';
	$zip = new ZipArchive();
	$path = tempnam( sys_get_temp_dir(), 'afr' );
	$zip->open( $path, ZipArchive::OVERWRITE );
	foreach ( $files ?? array_map( 'basename', glob( "$dir/*.csv" ) ) as $name => $file ) {
		is_string( $name ) ? $zip->addFromString( $name, $file ) : $zip->addFile( "$dir/$file", $file );
	}
	$zip->close();
	return $path;
}

/** Runs the import on a zip: one outside the user's imports folder is queued (copied in) first. */
function afr_import( int $user, string $zip, float $deadline = 0.0 ) {
	$zip = Import::queue( $user, $zip );
	return ( new Import( new Archive( $user ), $user ) )->run( $zip, $deadline ?: microtime( true ) + 60 );
}

function afr_import_count( string $table, int $user ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Storage::table( $table ) . ' WHERE user_id = %d', $user ) );
}

function afr_import_rows( int $user ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Storage::table( 'imports' ) . ' WHERE user_id = %d', $user ) );
}

$i1  = afr_user();
$zip = afr_export_zip();
$hash = hash_file( 'sha256', $zip );
$res  = afr_import( $i1, $zip );
$row = afr_row( $i1, 't3_1xd5rls' );
$up  = afr_row( $i1, 't3_1abcde1' );
check(
	'importing the fixture export creates bare links for saves and up votes only',
	$res->finished && 4 === afr_import_count( 'items', $i1 ) && 0 === (int) $row->filled && null !== $row->saved_exported && null === $row->upvoted_exported
		&& null !== $up->upvoted_exported && null === afr_row( $i1, 't3_1abcde2' ) && null === afr_row( $i1, 't3_1abcde3' ) && null === afr_row( $i1, 't1_c0000002' )
		&& null !== afr_row( $i1, 't1_c0000001' ) && null !== afr_row( $i1, 't1_19rqtw61s5czk' ),
	[ $res, afr_import_count( 'items', $i1 ) ]
);
$imports = afr_import_rows( $i1 );
$summary = json_decode( (string) ( $imports[0]->summary ?? '' ), true );
check(
	'the import records its hash and a summary of what was read, new, already archived and skipped',
	1 === count( $imports ) && $hash === $imports[0]->hash
		&& 4 === $summary['read'] && 4 === $summary['new'] && 0 === $summary['already'] && 2 === $summary['skipped']['down'] && 1 === $summary['skipped']['none'] && [] === $summary['warnings'],
	$summary
);

// re-import
$before = [ afr_import_count( 'items', $i1 ), afr_row( $i1, 't3_1xd5rls' )->saved_exported ];
$again  = afr_export_zip();
$stored = Import::queue( $i1, $again );
$res    = afr_import( $i1, $stored );
check(
	're-importing the same zip is skipped and changes nothing',
	$res->finished && 0 === $res->done && 1 === count( afr_import_rows( $i1 ) ) && $before === [ afr_import_count( 'items', $i1 ), afr_row( $i1, 't3_1xd5rls' )->saved_exported ] && ! file_exists( $stored ) && file_exists( $again ),
	[ $res, afr_import_rows( $i1 ) ]
);

// a link in the imports folder is queued as the file it points to
$ls    = afr_user();
$real  = Import::queue( $ls, afr_export_zip() );
$link  = dirname( $real ) . '/link.zip';
symlink( $real, $link );
$queued = Import::queue( $ls, $link );
check(
	'queueing a symlink in the imports folder stores the real path, once',
	$queued === realpath( $real ) && [ realpath( $real ) ] === Import::pending( $ls ),
	[ $queued, Import::pending( $ls ) ]
);
unlink( $link );

// existing API item
$i2   = afr_user();
$arch = new Archive( $i2 );
$arch->record_api( afr_item( '1xd5rls', [ 'title' => 'API title' ] ), 'saved', '2025-01-01 00:00:00', 0 );
$res  = afr_import( $i2, afr_export_zip() );
$row  = afr_row( $i2, 't3_1xd5rls' );
$post = afr_post( $i2, 't3_1xd5rls' );
$summary = json_decode( (string) afr_import_rows( $i2 )[0]->summary, true );
check(
	'existing api item only gains the export source',
	1 === (int) $row->filled && 'API title' === $post->post_title && null !== $row->saved_exported && '2025-01-01 00:00:00' === $row->saved_first_seen && 3 === $summary['new'] && 1 === $summary['already'],
	[ $row, $summary ]
);

// resuming in batches
$i3   = afr_user();
$many = "id,permalink\n" . implode( "\n", array_map( fn( $i ) => "m$i,https://www.reddit.com/r/pics/comments/m$i/t/", range( 1, 450 ) ) ) . "\n";
$zip3 = Import::queue( $i3, afr_export_zip( [ 'saved_posts.csv' => $many ] ) );
$res  = afr_import( $i3, $zip3, microtime( true ) - 1 );
check( 'a passed deadline imports nothing and keeps the zip', ! $res->finished && 0 === afr_import_count( 'items', $i3 ) && file_exists( $zip3 ) && [] === afr_import_rows( $i3 ) );
// A clock that lets one batch through, then reports the deadline passed.
$one_batch = function () {
	static $n = 0;
	return 0 === $n++ ? 0.0 : 1000.0;
};
$res   = ( new Import( new Archive( $i3 ), $i3, $one_batch ) )->run( $zip3, 100.0 );
$first = afr_import_count( 'items', $i3 );
check( 'a run out of time stops after a batch, keeps the zip and records no hash yet', ! $res->finished && $first > 0 && $first < 450 && file_exists( $zip3 ) && [] === afr_import_rows( $i3 ), [ $res, $first ] );
$res = afr_import( $i3, $zip3 );
$summary = json_decode( (string) afr_import_rows( $i3 )[0]->summary, true );
check(
	'the next call carries on and the summary counts the whole import',
	$res->finished && 450 === afr_import_count( 'items', $i3 ) && 1 === count( afr_import_rows( $i3 ) ) && 450 === $summary['new'] && 450 === $summary['read'] && ! file_exists( $zip3 ),
	[ $res, $summary ]
);

// a run killed part way (a fatal error, PHP's time limit) keeps the batches it finished
$i3k    = afr_user();
$zip3k  = Import::queue( $i3k, afr_export_zip( [ 'saved_posts.csv' => $many ] ) );
$killed = function () {
	static $n = 0;
	if ( $n++ >= 2 ) {
		throw new RuntimeException( 'killed' );
	}
	return 0.0;
};
afr_throws( fn() => ( new Import( new Archive( $i3k ), $i3k, $killed ) )->run( $zip3k, 100.0 ) );
$res     = afr_import( $i3k, $zip3k );
$summary = json_decode( (string) ( afr_import_rows( $i3k )[0]->summary ?? '' ), true );
check(
	'a run killed after two batches resumes where they ended: the next run counts them as its own, not as already archived',
	$res->finished && 450 === afr_import_count( 'items', $i3k ) && 450 === ( $summary['new'] ?? null ) && 0 === ( $summary['already'] ?? null ),
	[ $res, $summary ]
);

// a file that isn't an export
$i4  = afr_user();
$bad = tempnam( sys_get_temp_dir(), 'afr' );
file_put_contents( $bad, 'not a zip' );
$bad_stored = Import::queue( $i4, $bad );
$res        = afr_import( $i4, $bad_stored );
check( 'a broken zip reports an error, records nothing and is discarded', $res->finished && 1 === count( $res->errors ) && [] === afr_import_rows( $i4 ) && ! file_exists( $bad_stored ) && [] === Import::pending( $i4 ), $res );

// a zip whose CSV inflates past the cap
function afr_bomb_zip(): string {
	$csv = tempnam( sys_get_temp_dir(), 'afr' );
	$h   = fopen( $csv, 'w' );
	fwrite( $h, "id,permalink\n" );
	$chunk = str_repeat( ' ', 1048576 );
	for ( $i = 0; $i < 65; $i++ ) {
		fwrite( $h, $chunk );
	}
	fclose( $h );
	$zip  = new ZipArchive();
	$path = tempnam( sys_get_temp_dir(), 'afr' );
	$zip->open( $path, ZipArchive::OVERWRITE );
	$zip->addFile( $csv, 'saved_posts.csv' );
	$zip->close();
	unlink( $csv );
	return $path;
}
$i7   = afr_user();
$bomb = afr_bomb_zip();
check( 'an export with a file inflating past 64 MB is refused at upload', 'import_too_big' === Settings::store_import( $i7, $bomb, 'bomb.zip' ) && [] === Import::pending( $i7 ) );
$stored = Import::queue( $i7, $bomb );
$res    = afr_import( $i7, $stored );
check( 'a queued zip inflating past 64 MB is discarded with an error instead of being read', $res->finished && 1 === count( $res->errors ) && ! file_exists( $stored ) && [] === Import::pending( $i7 ) && [] === afr_import_rows( $i7 ), $res );
unlink( $bomb );

// the user's own file is never touched
$i8      = afr_user();
$outside = afr_export_zip();
$stored  = Import::queue( $i8, $outside );
check( 'queueing an outside zip leaves the original file in place', file_exists( $outside ) && str_starts_with( $stored, Uploads::imports_dir( $i8 ) . '/' ) && is_file( $stored ) && [ $stored ] === Import::pending( $i8 ) );
$res = ( new Import( new Archive( $i8 ), $i8 ) )->run( $outside, microtime( true ) + 60 );
check( 'import refuses a path outside the user\'s imports folder and doesn\'t delete it', 1 === count( $res->errors ) && file_exists( $outside ) && 0 === afr_import_count( 'items', $i8 ), $res );

// warnings from the reader reach the summary
$i5  = afr_user();
afr_import( $i5, afr_export_zip( [ 'saved_posts.csv' => "foo,bar\n1,2\n" ] ) );
$summary = json_decode( (string) afr_import_rows( $i5 )[0]->summary, true );
check( 'reader warnings are kept in the summary', 1 === count( $summary['warnings'] ) && 0 === $summary['read'], $summary );
check( 'the last import is available for the settings page', 0 === Import::last_summary( $i5 )['read'] && null === Import::last_summary( afr_user() ) );

// handing a zip to the runner
$i6  = afr_user();
$res = Settings::store_import( $i6, afr_export_zip(), 'reddit-export.zip' );
$pending = Import::pending( $i6 );
check(
	'an uploaded zip is stored under the user\'s imports folder and queued',
	'import_queued' === $res && 1 === count( $pending ) && str_starts_with( $pending[0], Uploads::user_dir( $i6 ) . '/imports/' ) && is_file( $pending[0] ),
	[ $res, $pending ]
);
Settings::store_import( $i6, afr_export_zip(), 'again.zip' );
check( 'the same zip uploaded twice is queued once', 1 === count( Import::pending( $i6 ) ) );
check( 'a file that isn\'t a zip is refused', 'import_not_zip' === Settings::store_import( $i6, afr_export_zip(), 'export.csv' ) && 'import_not_zip' === Settings::store_import( $i6, $bad_file = tempnam( sys_get_temp_dir(), 'afr' ), 'x.zip' ) );
unlink( $bad_file );
afr_import( $i6, $pending[0] );
check( 'a finished import leaves the queue', [] === Import::pending( $i6 ) && ! file_exists( $pending[0] ) && 4 === afr_import_count( 'items', $i6 ) );
check( 'a zip already imported is refused with a notice', 'import_known' === Settings::store_import( $i6, afr_export_zip(), 'again.zip' ) && [] === Import::pending( $i6 ) );

// the form
add_filter( 'wp_die_handler', fn() => function ( $message ) { throw new RuntimeException( 'wp_die' ); } );
$nobody = afr_user();
( new WP_User( $nobody ) )->set_role( 'subscriber' );
wp_set_current_user( $nobody );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'afr_import' );
$e = afr_throws( fn() => Settings::handle_import() );
check( 'the import form refuses a user without the capability', $e instanceof RuntimeException && [] === Import::pending( $nobody ) );
wp_set_current_user( 0 );
unset( $_REQUEST['_wpnonce'] );

// the folder is closed to the web
$root = ArchiveForReddit\MediaQueue::root();
array_map( 'unlink', array_filter( [ "$root/.htaccess", "$root/index.php" ], 'file_exists' ) );
Plugin::activate();
check(
	'uploads folder has a deny .htaccess after activation',
	str_contains( (string) @file_get_contents( "$root/.htaccess" ), 'Deny from all' ) && str_contains( (string) @file_get_contents( "$root/.htaccess" ), 'Require all denied' ) && is_file( "$root/index.php" ),
);
