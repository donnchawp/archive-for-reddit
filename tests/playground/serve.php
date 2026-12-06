<?php
/**
 * Private files: who gets an image, the CSV download and the uploads-exposure check. Required from smoke.php
 * after viewer.php (uses afr_user(), afr_item(), afr_viewer_user()).
 */

use ArchiveForReddit\{Archive, CsvExport, ImageServer, MediaQueue, Settings, Plugin};

wp_set_current_user( 0 );

/** Puts a 1x1 image where MediaQueue::done would say it is, and returns the relative path. */
function afr_serve_image( int $user, string $fullname = 't3_pic', string $name = '1.jpg' ): string {
	$dir = MediaQueue::root() . "/$user/$fullname";
	wp_mkdir_p( $dir );
	$img = imagecreatetruecolor( 1, 1 );
	ob_start();
	imagejpeg( $img );
	file_put_contents( "$dir/$name", ob_get_clean() );
	return "$user/$fullname/$name";
}

function afr_rrmdir( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	foreach ( glob( "$path/*" ) ?: [] as $child ) {
		afr_rrmdir( $child );
	}
	@rmdir( $path );
}

// images
$sa   = afr_viewer_user();
$sb   = afr_viewer_user();
$path = afr_serve_image( $sa );
$mine = ImageServer::respond( $sa, $path );
check(
	'owner gets their image',
	200 === $mine['status'] && 'image/jpeg' === $mine['headers']['Content-Type'] && 'nosniff' === $mine['headers']['X-Content-Type-Options']
		&& 'private, max-age=86400' === $mine['headers']['Cache-Control'] && (string) filesize( $mine['file'] ) === $mine['headers']['Content-Length'],
	$mine
);
$sb_admin = afr_user();
get_userdata( $sb_admin )->set_role( 'administrator' );
check( 'admin B gets 403 for A\'s image', 403 === ImageServer::respond( $sb_admin, $path )['status'] && 403 === ImageServer::respond( $sb, $path )['status'] );
check( 'nobody logged in gets 403', 403 === ImageServer::respond( 0, $path )['status'] );
check( 'a missing image is 404', 404 === ImageServer::respond( $sa, "$sa/t3_pic/9.jpg" )['status'] );

$since = ImageServer::respond( $sa, $path, $mine['headers']['Last-Modified'] );
check( 'an unchanged image answers 304 without a body', 304 === $since['status'] && null === $since['file'], $since );

foreach ( [ "$sa/../$sb/t3_pic/1.jpg", "$sa/t3_pic/../../x.jpg", "../$path", "$sa/t3_pic/1.jpg/../1.jpg", "$sa/t3_pic/1.php" ] as $bad ) {
	check( "path $bad is refused", 200 !== ImageServer::respond( $sa, $bad )['status'] );
}

// user 1 against /12/…: the folder name is a string prefix of the other's
$low  = afr_user();
$high = $low * 10 + 2;
wp_mkdir_p( MediaQueue::root() . "/$low" );
wp_mkdir_p( MediaQueue::root() . "/$high/t3_x" );
file_put_contents( MediaQueue::root() . "/$high/t3_x/1.jpg", 'x' );
check(
	'user id prefix: /1/ does not cover /12/',
	! ImageServer::inside( realpath( MediaQueue::root() . "/$high/t3_x/1.jpg" ), $low )
		&& null === ImageServer::resolve( $low, "$high/t3_x/1.jpg" )
);
check( 'user id prefix: a file in its own folder is inside', ImageServer::inside( realpath( MediaQueue::root() . "/$low" ) . '/t3_x/1.jpg', $low ) );
afr_rrmdir( MediaQueue::root() . "/$high" );
afr_rrmdir( MediaQueue::root() . "/$low" );

// a link inside the user's folder that leads out of it
$secret = MediaQueue::root() . '/outside-secret.jpg';
file_put_contents( $secret, 'secret' );
wp_mkdir_p( MediaQueue::root() . "/$sa/t3_link" );
symlink( $secret, MediaQueue::root() . "/$sa/t3_link/1.jpg" );
check( 'a symlink inside the user dir pointing outside is refused', 404 === ImageServer::respond( $sa, "$sa/t3_link/1.jpg" )['status'] && null === ImageServer::resolve( $sa, "$sa/t3_link/1.jpg" ) );
unlink( $secret );

// CSV
$ca = afr_viewer_user();
$cb = afr_viewer_user();
( new Archive( $ca ) )->record_api( afr_item( 'c1', [ 'title' => '=1+1', 'subreddit' => 'Mine' ] ), 'saved', '2026-03-01 12:00:00', 0 );
( new Archive( $ca ) )->record_api( afr_item( 'c2', [ 'title' => 'Mine two' ], 't1' ), 'upvoted', '2026-03-01 12:00:00', 1 );
( new Archive( $cb ) )->record_api( afr_item( 'c3', [ 'title' => 'Theirs' ] ), 'saved', '2026-03-01 12:00:00', 0 );
$fh = fopen( 'php://memory', 'w+' );
$n  = CsvExport::write( $fh, $ca );
rewind( $fh );
$csv  = stream_get_contents( $fh );
$rows = array_map( 'str_getcsv', array_filter( explode( "\n", substr( $csv, 3 ) ) ) );
check(
	'CSV contains only the user\'s items with a BOM',
	2 === $n && str_starts_with( $csv, "\xEF\xBB\xBF" ) && ! str_contains( $csv, 'Theirs' ) && str_contains( $csv, 't3_c1' ) && str_contains( $csv, 't1_c2' )
		&& 'id' === $rows[0][0] && 13 === count( $rows[0] ),
	$csv
);
check( 'a CSV title starting with = is quoted against formulas', str_contains( $csv, "'=1+1" ) && ! preg_match( '/(^|,)"?=1\+1/m', $csv ), $csv );

// exposure check
$fake = fake_reddit( [ '/wp-content/uploads/archive-for-reddit/' . Settings::PROBE_FILE => [ 200, 'probe' ] ] );
delete_transient( Settings::EXPOSED_TRANSIENT );
check( 'exposure check is true when the probe URL answers 200', true === Settings::images_exposed() && is_file( MediaQueue::root() . '/' . Settings::PROBE_FILE ) );
$fake->remove();
$fake = fake_reddit( [ '/wp-content/uploads/archive-for-reddit/' . Settings::PROBE_FILE => [ 403, '' ] ] );
check( 'the answer is cached, not asked again', true === Settings::images_exposed() && 0 === count( $fake->requests ) );
delete_transient( Settings::EXPOSED_TRANSIENT );
check( 'exposure check is false when the probe URL is refused', false === Settings::images_exposed() && 'HEAD' === $fake->requests[0]['args']['method'] );
$fake->remove();
Settings::forget_exposure_check();
check( 'uninstall cleanup removes the probe file and the cached answer', ! is_file( MediaQueue::root() . '/' . Settings::PROBE_FILE ) && false === get_transient( Settings::EXPOSED_TRANSIENT ) );
