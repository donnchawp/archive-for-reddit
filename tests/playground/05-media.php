<?php
/**
 * Image download job checks against fake_reddit(): where files land, what counts as a failed attempt,
 * rate limits and the one-download-a-second pace. Required from smoke.php after 04-fill.php (uses afr_user()).
 * Runs with no current user.
 */

use ArchiveForReddit\{Archive, MediaQueue, Storage, Uploads};
use ArchiveForReddit\Jobs\Media;

wp_set_current_user( 0 );

function afr_media_run( int $user, float $deadline = 0.0 ) {
	return ( new Media( new MediaQueue( $user ), $user ) )->run( $deadline ?: microtime( true ) + 60 );
}

function afr_media_row( int $user, string $fullname, int $n = 1 ): ?object {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Storage::table( 'media' ) . ' WHERE user_id = %d AND fullname = %s AND n = %d', $user, $fullname, $n ) );
}

function afr_media_dir( int $user ): string {
	return Uploads::user_dir( $user );
}

/** A real 1x1 image of the type: the job looks inside the file, not just at what the host says it is. */
function afr_image( string $type = 'jpeg' ): string {
	$img = imagecreatetruecolor( 1, 1 );
	ob_start();
	'png' === $type ? imagepng( $img ) : ( 'gif' === $type ? imagegif( $img ) : imagejpeg( $img ) );
	return (string) ob_get_clean();
}

$jpeg = afr_image( 'jpeg' );
$png  = afr_image( 'png' );

// a download lands under <user>/<fullname>/<n>.<ext>
$m1 = afr_user();
$protect = MediaQueue::root();
array_map( 'unlink', array_filter( [ "$protect/.htaccess", "$protect/index.php" ], 'file_exists' ) );
( new MediaQueue( $m1 ) )->add( 't3_abc', [ 'https://i.redd.it/abc.jpeg' ] );
$fake   = fake_reddit( [ 'i.redd.it/abc.jpeg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
$result = afr_media_run( $m1 );
$row    = afr_media_row( $m1, 't3_abc' );
$file   = afr_media_dir( $m1 ) . '/t3_abc/1.jpg';
check(
	'downloads to <user>/<fullname>/<n>.jpg and marks done',
	'done' === $row->status && "$m1/t3_abc/1.jpg" === $row->local_path && $jpeg === (string) @file_get_contents( $file )
		&& [] === glob( afr_media_dir( $m1 ) . '/t3_abc/.part-*' ) && $result->finished && 1 === $result->done
		&& is_file( "$protect/.htaccess" ) && is_file( "$protect/index.php" ),
	[ $row, $result ]
);
$mode     = fileperms( $file ) & 0777;
$expected = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 );
check( 'a saved image gets the permissions WordPress gives uploads, not the temp file\'s 0600', $expected === $mode && 0600 !== $mode, [ decoct( $mode ), decoct( $expected ) ] );
$req = $fake->requests[0]['args'];
check( 'the download streams to a file, follows redirects and has a timeout', ! empty( $req['stream'] ) && ! empty( $req['filename'] ) && 5 === $req['redirection'] && 30 === (int) $req['timeout'], $req );
$fake->remove();

// An item folder that can't be made (here a file is in the way; on a server, uploads owned by another user) is a
// failed attempt: tempnam() would quietly put the image in the system temp folder instead.
$mt   = afr_user();
$temp = sys_get_temp_dir() . '/1.jpg';
@unlink( $temp );
wp_mkdir_p( Uploads::user_dir( $mt ) );
file_put_contents( Uploads::user_dir( $mt ) . '/t3_x', 'in the way' );
( new MediaQueue( $mt ) )->add( 't3_x', [ 'https://i.redd.it/x.jpg' ] );
$fake = fake_reddit( [ 'i.redd.it/x.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
@afr_media_run( $mt ); // tempnam() raises a notice when it falls back.
$row = afr_media_row( $mt, 't3_x' );
check( 'an item folder that can\'t be made is a failed attempt, and nothing lands in the system temp folder', 'pending' === $row->status && 1 === (int) $row->attempts && null === $row->local_path && ! file_exists( $temp ), [ $row, file_exists( $temp ) ] );
@unlink( $temp );
$fake->remove();

// the extension comes from the content type when the URL has none
$m2 = afr_user();
( new MediaQueue( $m2 ) )->add( 't3_png', [ 'https://i.redd.it/noext' ] );
$fake = fake_reddit( [ 'i.redd.it/noext' => [ 200, $png, [ 'Content-Type' => 'image/png; charset=binary' ] ] ] );
afr_media_run( $m2 );
check( 'an extension-less URL takes its extension from the content type', "$m2/t3_png/1.png" === afr_media_row( $m2, 't3_png' )->local_path );
$fake->remove();

// the file must be an image whatever the host calls it, and its type names the extension
$mx = afr_user();
( new MediaQueue( $mx ) )->add( 't3_lie', [ 'https://i.redd.it/lie.jpg' ] );
( new MediaQueue( $mx ) )->add( 't3_ext', [ 'https://i.redd.it/ext.jpg' ] );
$fake = fake_reddit( [
	'i.redd.it/lie.jpg' => [ 200, '<html>not an image</html>', [ 'Content-Type' => 'image/jpeg' ] ],
	'i.redd.it/ext.jpg' => [ 200, $png, [ 'Content-Type' => 'image/png' ] ],
] );
afr_media_run( $mx );
check( 'html served as image/jpeg is a failed attempt', 1 === (int) afr_media_row( $mx, 't3_lie' )->attempts && 'done' !== afr_media_row( $mx, 't3_lie' )->status && ! is_dir( afr_media_dir( $mx ) . '/t3_lie' ) );
check( 'the extension follows what the file is, not the URL', "$mx/t3_ext/1.png" === afr_media_row( $mx, 't3_ext' )->local_path && is_file( afr_media_dir( $mx ) . '/t3_ext/1.png' ) );
$fake->remove();

// private and loopback hosts: WordPress refuses them (and redirects to them) when asked to; the fake answers before that check runs, so the request must ask
$mp = afr_user();
( new MediaQueue( $mp ) )->add( 't3_priv', [ 'http://127.0.0.1/a.jpg' ] );
$fake = fake_reddit( [ '127.0.0.1/a.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
afr_media_run( $mp );
check( 'image requests ask WordPress to reject private and loopback addresses', 1 === count( $fake->requests ) && true === ( $fake->requests[0]['args']['reject_unsafe_urls'] ?? null ), $fake->requests );
$fake->remove();

// not an image
$m3 = afr_user();
( new MediaQueue( $m3 ) )->add( 't3_html', [ 'https://i.imgur.com/page.jpg' ] );
$fake   = fake_reddit( [ 'i.imgur.com/page.jpg' => [ 200, '<html>', [ 'Content-Type' => 'text/html' ] ] ] );
$result = afr_media_run( $m3 );
$row    = afr_media_row( $m3, 't3_html' );
check(
	'html 200 is a failed attempt and saves nothing',
	1 === (int) $row->attempts && 'pending' === $row->status && ! is_dir( afr_media_dir( $m3 ) . '/t3_html' ) && ! $result->finished,
	[ $row, glob( afr_media_dir( $m3 ) . '/*/*' ) ]
);
check( 'a failing image is tried once per run', 1 === $fake->count( 'i.imgur.com/page.jpg' ), $fake->count( 'i.imgur.com/page.jpg' ) );
afr_media_run( $m3 );
afr_media_run( $m3 );
$result = afr_media_run( $m3 );
check( 'an image that fails three times is given up on', 'failed' === afr_media_row( $m3, 't3_html' )->status && $result->finished && 3 === $fake->count( 'i.imgur.com/page.jpg' ) );
$fake->remove();

// imgur's removed placeholder
$m4 = afr_user();
( new MediaQueue( $m4 ) )->add( 't3_gone', [ 'https://i.imgur.com/gone.jpg' ] );
$fake = fake_reddit( [ 'i.imgur.com/gone.jpg' => [ 200, $png, [ 'Content-Type' => 'image/png' ], 'https://i.imgur.com/removed.png' ] ] );
afr_media_run( $m4 );
$row = afr_media_row( $m4, 't3_gone' );
check( 'imgur removed.png redirect is a failed attempt', 1 === (int) $row->attempts && 'done' !== $row->status && ! is_dir( afr_media_dir( $m4 ) . '/t3_gone' ), $row );
$fake->remove();

// 404 and transport errors
$m5 = afr_user();
( new MediaQueue( $m5 ) )->add( 't3_404', [ 'https://i.redd.it/404.jpg', 'https://i.redd.it/err.jpg' ] );
$fake = fake_reddit( [ 'i.redd.it/404.jpg' => [ 404, 'nope', [ 'Content-Type' => 'image/jpeg' ] ], 'i.redd.it/err.jpg' => new WP_Error( 'http_request_failed', 'timeout' ) ] );
afr_media_run( $m5 );
check( 'an HTTP error or a transport error is a failed attempt', 1 === (int) afr_media_row( $m5, 't3_404', 1 )->attempts && 1 === (int) afr_media_row( $m5, 't3_404', 2 )->attempts );
$fake->remove();

// too big
$m6 = afr_user();
( new MediaQueue( $m6 ) )->add( 't3_big', [ 'https://i.redd.it/big.jpg' ] );
$fake = fake_reddit( [ 'i.redd.it/big.jpg' => [ 200, str_repeat( 'x', Media::MAX_BYTES + 1 ), [ 'Content-Type' => 'image/jpeg' ] ] ] );
afr_media_run( $m6 );
check( 'an image over 50 MB is a failed attempt and leaves no file', 1 === (int) afr_media_row( $m6, 't3_big' )->attempts && ! is_dir( afr_media_dir( $m6 ) . '/t3_big' ) );
$fake->remove();

// rate limit
$m7 = afr_user();
( new MediaQueue( $m7 ) )->add( 't3_rl', [ 'https://i.redd.it/rl.jpg' ] );
$fake   = fake_reddit( [ 'i.redd.it/rl.jpg' => [ 429, '', [ 'Retry-After' => '120' ] ] ] );
$result = afr_media_run( $m7 );
check( '429 with Retry-After 120 returns wait 120 and doesn\'t count an attempt', 120 === $result->wait_seconds && ! $result->finished && 0 === (int) afr_media_row( $m7, 't3_rl' )->attempts, $result );
$fake->remove();
$fake   = fake_reddit( [ 'i.redd.it/rl.jpg' => [ 429, '', [ 'Retry-After' => '99999999' ] ] ] );
$result = afr_media_run( $m7 );
check( 'a huge Retry-After is clamped to an hour', 3600 === $result->wait_seconds, $result );
$fake->remove();
$fake   = fake_reddit( [ 'i.redd.it/rl.jpg' => [ 503, '' ] ] );
$result = afr_media_run( $m7 );
check( '503 without Retry-After waits 60', 60 === $result->wait_seconds && 0 === (int) afr_media_row( $m7, 't3_rl' )->attempts, $result );
$fake->remove();

// pacing
$m8   = afr_user();
$times = [];
( new MediaQueue( $m8 ) )->add( 't3_pace', [ 'https://i.redd.it/p1.jpg', 'https://i.redd.it/p2.jpg' ] );
$ok   = function () use ( &$times, $jpeg ) {
	return function () use ( &$times, $jpeg ) {
		$times[] = microtime( true );
		return [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ];
	};
};
$fake = fake_reddit( [ 'i.redd.it/p1.jpg' => $ok(), 'i.redd.it/p2.jpg' => $ok() ] );
afr_media_run( $m8 );
check( 'two downloads are at least a second apart', 2 === count( $times ) && $times[1] - $times[0] >= 1.0, $times );
$fake->remove();

// the gap holds across runs, and a deadline that can't fit the next slot sends nothing
$times = [];
( new MediaQueue( $m8 ) )->add( 't3_pace2', [ 'https://i.redd.it/p3.jpg' ] );
$fake   = fake_reddit( [ 'i.redd.it/p3.jpg' => $ok() ] );
$result = afr_media_run( $m8, microtime( true ) + 0.1 );
check( 'a deadline too close for the next slot sends no request and leaves the image pending', ! $result->finished && [] === $times && 'pending' === afr_media_row( $m8, 't3_pace2' )->status, $times );
afr_media_run( $m8 );
check( 'the next run downloads it', 1 === count( $times ) && 'done' === afr_media_row( $m8, 't3_pace2' )->status );
$fake->remove();
