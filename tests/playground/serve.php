<?php
/**
 * Private files: who gets an image, the CSV download and the uploads-exposure check. Required from smoke.php
 * after viewer.php (uses afr_user(), afr_item(), afr_viewer_user()).
 */

use ArchiveForReddit\{App, Archive, CsvExport, ImageServer, MediaQueue, Settings, Plugin};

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
	check( "path $bad is refused", 404 === ImageServer::respond( $sa, $bad )['status'] );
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
( new Archive( $ca ) )->record_api( afr_item( 'c1', [ 'title' => '=1+1', 'subreddit' => '@sub', 'author' => '+evil' ] ), 'saved', '2026-03-01 12:00:00', 0 );
( new Archive( $ca ) )->record_api( afr_item( 'c2', [ 'title' => 'Mine two' ], 't1' ), 'upvoted', '2026-03-01 12:00:00', 1 );
( new Archive( $cb ) )->record_api( afr_item( 'c3', [ 'title' => 'Theirs' ] ), 'saved', '2026-03-01 12:00:00', 0 );
$fh = fopen( 'php://memory', 'w+' );
$n  = CsvExport::write( $fh, $ca );
rewind( $fh );
$csv  = stream_get_contents( $fh );
$rows = array_map( fn( $line ) => str_getcsv( $line, ',', '"', '' ), array_filter( explode( "\n", substr( $csv, 3 ) ) ) );
check(
	'CSV contains only the user\'s items with a BOM',
	2 === $n && str_starts_with( $csv, "\xEF\xBB\xBF" ) && ! str_contains( $csv, 'Theirs' ) && str_contains( $csv, 't3_c1' ) && str_contains( $csv, 't1_c2' )
		&& 'id' === $rows[0][0] && 13 === count( $rows[0] ),
	$csv
);
check( 'a CSV title starting with = is quoted against formulas', str_contains( $csv, "'=1+1" ) && ! preg_match( '/(^|,)"?=1\+1/m', $csv ), $csv );
check( 'a CSV author or subreddit that looks like a formula is quoted too', str_contains( $csv, "'+evil" ) && str_contains( $csv, "'@sub" ), $csv );

// the download route: who may have it, with pretty and with plain permalinks
$nocap = afr_user();
$die   = function () {
	return function ( $message, $title = '', $args = [] ) {
		throw new RuntimeException( 'die:' . ( is_array( $args ) ? ( $args['response'] ?? 0 ) : $args ) );
	};
};
add_filter( 'wp_die_handler', $die );
global $wp;
$old_request = $wp->request ?? null;
$old_uri     = $_SERVER['REQUEST_URI'] ?? null;
function afr_csv_route( int $user, string $request, string $uri ): string {
	global $wp, $out;
	wp_set_current_user( 0 );
	wp_set_current_user( $user );
	$wp->request            = $request;
	$_SERVER['REQUEST_URI'] = $uri;
	// If the route starts a download it ends the request (exit): this line then stays as the failure.
	$out[] = "FAIL the CSV route for $uri sent a download instead of returning";
	try {
		CsvExport::maybe_serve();
	} catch ( RuntimeException $e ) {
		array_pop( $out );
		return $e->getMessage();
	}
	array_pop( $out );
	return 'passed';
}
check( 'a user without the capability gets 403 from the CSV route', 'die:403' === afr_csv_route( $nocap, 'reddit-archive/export.csv', '/reddit-archive/export.csv' ) );
check( 'with plain permalinks the CSV route still answers on the request path', 'die:403' === afr_csv_route( $nocap, '', '/reddit-archive/export.csv?x=1' ) );
check( 'other paths are left alone', 'passed' === afr_csv_route( $nocap, 'some/page', '/some/page' ) );
$wp->request = $old_request;
if ( null !== $old_uri ) {
	$_SERVER['REQUEST_URI'] = $old_uri;
}
remove_filter( 'wp_die_handler', $die );
wp_set_current_user( 0 );

// exposure check: exposed, protected, or couldn't tell
function afr_probe_route( $answer ) {
	return fake_reddit( [ '/wp-content/uploads/archive-for-reddit/' . Settings::PROBE_FILE => $answer ] );
}
delete_transient( Settings::EXPOSED_TRANSIENT );
$fake = afr_probe_route( [ 200, 'probe' ] );
check( 'exposure check is exposed when the probe URL answers 200', Settings::EXPOSED === Settings::images_exposure() && true === Settings::images_exposed() && is_file( MediaQueue::root() . '/' . Settings::PROBE_FILE ) );
$fake->remove();
$fake = afr_probe_route( [ 403, '' ] );
check( 'the answer is cached, not asked again', Settings::EXPOSED === Settings::images_exposure() && 0 === count( $fake->requests ) );
foreach ( [ 401, 403, 404 ] as $code ) {
	delete_transient( Settings::EXPOSED_TRANSIENT );
	$fake->remove();
	$fake = afr_probe_route( [ $code, '' ] );
	check( "a $code for the probe means protected", Settings::PROTECTED === Settings::images_exposure() && false === Settings::images_exposed(), $code );
}
check( 'the probe is a HEAD request that follows redirects and verifies certificates as WordPress does for loopback', 'HEAD' === $fake->requests[0]['args']['method'] && 3 === $fake->requests[0]['args']['redirection'] && 5 === $fake->requests[0]['args']['timeout'] && false === $fake->requests[0]['args']['sslverify'] );
foreach ( [ 'a 301 left unresolved' => [ 301, '' ], 'a 500' => [ 500, '' ], 'a transport error' => new WP_Error( 'x', 'no route' ) ] as $label => $answer ) {
	delete_transient( Settings::EXPOSED_TRANSIENT );
	$fake->remove();
	$fake = afr_probe_route( $answer );
	check( "$label means it could not be checked, and is not reported as protected", Settings::UNKNOWN === Settings::images_exposure() && false === Settings::images_exposed(), $label );
}
$fake->remove();

// the warning is for people who can change the server
$files_html = function ( int $user ): string {
	wp_set_current_user( 0 );
	wp_set_current_user( $user );
	ob_start();
	Settings::render_files( $user );
	return (string) ob_get_clean();
};
set_transient( Settings::EXPOSED_TRANSIENT, Settings::EXPOSED, HOUR_IN_SECONDS );
$admin_html  = $files_html( $sb_admin );
$member_html = $files_html( $ca );
check( 'an administrator sees the nginx rule and Check again when exposed', str_contains( $admin_html, 'deny all' ) && str_contains( $admin_html, 'Check again' ) );
check( 'a user who is not an administrator sees the CSV link but no server warning', str_contains( $member_html, 'export.csv' ) && ! str_contains( $member_html, 'deny all' ) && ! str_contains( $member_html, 'Check again' ) );
set_transient( Settings::EXPOSED_TRANSIENT, Settings::UNKNOWN, HOUR_IN_SECONDS );
$admin_html = $files_html( $sb_admin );
check( 'when it could not be checked, an administrator gets a neutral note with the rule', str_contains( $admin_html, 'deny all' ) && ! str_contains( $admin_html, 'can be fetched without logging in' ) );
Settings::forget_exposure_check();
check( 'uninstall cleanup removes the probe file and the cached answer', ! is_file( MediaQueue::root() . '/' . Settings::PROBE_FILE ) && false === get_transient( Settings::EXPOSED_TRANSIENT ) );

check( 'the viewer toolbar links to the CSV download', str_contains( afr_view( $ca ), App::url( CsvExport::PATH ) ) );

// leave nothing behind
foreach ( [ $sa, $sb, $ca, $cb, $low, $high ] as $leftover ) {
	afr_rrmdir( MediaQueue::root() . "/$leftover" );
}
