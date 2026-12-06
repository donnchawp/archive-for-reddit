<?php
/**
 * Fill job checks against fake_reddit(): batching, matching /api/info answers by fullname, attempt limits,
 * image queueing rules and the upvote-image backlog. Required from smoke.php after sync.php. Runs with no current user.
 */

use ArchiveForReddit\{Archive, MediaQueue, Storage};
use ArchiveForReddit\Export\ExportRef;
use ArchiveForReddit\Jobs\Fill;
use ArchiveForReddit\Reddit\Client;

wp_set_current_user( 0 );

function afr_bare( int $user, string $id, string $source = 'saved' ): void {
	( new Archive( $user ) )->mark_exported( new ExportRef( "t3_$id", 'post', $source, "https://www.reddit.com/r/pics/comments/$id/x/" ), '2026-01-01 00:00:00' );
}

function afr_fill( int $user, bool $images = false, float $deadline = 0.0 ) {
	return ( new Fill( new Archive( $user ), new MediaQueue( $user ), new Client( \ArchiveForReddit\Account::get( $user ) ), $images ) )->run( $deadline ?: microtime( true ) + 60 );
}

/** An /api/info route answering with the requested ids in reverse order, minus $missing, with an image for ids in $images. */
function afr_info_route( array $missing = [], array $images = [] ): callable {
	return function ( $url ) use ( $missing, $images ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$ids = array_reverse( explode( ',', $q['id'] ) );
		$out = [];
		foreach ( $ids as $fullname ) {
			$id = substr( $fullname, 3 );
			if ( in_array( $id, $missing, true ) ) {
				continue;
			}
			$out[] = [ 'kind' => 't3', 'data' => ( isset( $images[ $id ] ) ? [ 'url' => "https://i.redd.it/$id.jpg" ] : [] ) + [ 'name' => $fullname, 'subreddit' => 'pics', 'author' => 'dave', 'title' => "T $id", 'selftext' => "Body $id", 'url' => "https://www.reddit.com/r/pics/comments/$id/", 'permalink' => "/r/pics/comments/$id/", 'created_utc' => 1700000000 ] ];
		}
		return [ 200, [ 'data' => [ 'children' => $out ] ] ];
	};
}

function afr_media_count( int $user, string $fullname ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Storage::table( 'media' ) . ' WHERE user_id = %d AND fullname = %s', $user, $fullname ) );
}

$info = 'oauth.reddit.com/api/info';

// batching and matching by fullname
$f1 = afr_user();
afr_account( $f1 );
$ids = array_map( fn( $i ) => "b$i", range( 1, 250 ) );
foreach ( $ids as $id ) {
	afr_bare( $f1, $id );
}
$fake   = fake_reddit( [ AFR_TOKEN => afr_token_route(), $info => afr_info_route() ] );
$result = afr_fill( $f1 );
$reqs   = $fake->requests_to( $info );
$bodies = array_map( fn( $r ) => afr_post( $f1, 't3_' . $r )->post_content ?? null, [ 'b1', 'b250' ] );
check(
	'250 bare links fill in 3 requests',
	3 === count( $reqs ) && $result->finished && 250 === $result->done && [] === $result->errors
		&& [ 'Body b1', 'Body b250' ] === $bodies && [] === ( new Archive( $f1 ) )->bare_links( 10 )
		&& 'T b77' === afr_post( $f1, 't3_b77' )->post_title && 1 === (int) afr_row( $f1, 't3_b77' )->filled
		&& str_contains( urldecode( $reqs[0]['url'] ), 'id=t3_b1,t3_b2,' ),
	[ count( $reqs ), $result ]
);
$fake->remove();

// ids Reddit doesn't return
$f2 = afr_user();
afr_account( $f2 );
afr_bare( $f2, 'here' );
afr_bare( $f2, 'gone' );
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), $info => afr_info_route( [ 'gone' ] ) ] );
$r1   = afr_fill( $f2 );
$one  = (int) afr_row( $f2, 't3_gone' )->fill_attempts;
afr_fill( $f2 );
afr_fill( $f2 );
$three = (int) afr_row( $f2, 't3_gone' )->fill_attempts;
$calls = $fake->count( $info );
$r4    = afr_fill( $f2 );
check(
	'ids Reddit doesn\'t return get an attempt and stop after 3',
	1 === $one && 3 === $three && 3 === $calls && $fake->count( $info ) === $calls && $r4->finished && ! $r1->finished
		&& 0 === (int) afr_row( $f2, 't3_here' )->fill_attempts && 1 === (int) afr_row( $f2, 't3_here' )->filled && 0 === (int) afr_row( $f2, 't3_gone' )->filled,
	[ $one, $three, $calls, $r1, $r4 ]
);
$fake->remove();

// image rules
$f3 = afr_user();
afr_account( $f3 );
afr_bare( $f3, 'sv', 'saved' );
afr_bare( $f3, 'up', 'upvoted' );
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), $info => afr_info_route( [], [ 'sv' => 1, 'up' => 1 ] ) ] );
afr_fill( $f3 );
check( 'a filled saved item queues its images', 1 === afr_media_count( $f3, 't3_sv' ), [ afr_media_count( $f3, 't3_sv' ) ] );
check( 'a filled upvote-only imported item doesn\'t queue images unless the setting is on', 0 === afr_media_count( $f3, 't3_up' ) && 1 === (int) afr_row( $f3, 't3_up' )->filled, [ afr_media_count( $f3, 't3_up' ) ] );

// backlog: the setting is turned on after the item was filled
$requests = $fake->count( $info );
$result   = afr_fill( $f3, true );
check(
	'turning the setting on queues the backlog on the next run',
	1 === afr_media_count( $f3, 't3_up' ) && $result->finished && $fake->count( $info ) === $requests,
	[ afr_media_count( $f3, 't3_up' ), $result ]
);
$fake->remove();

// a saved upvote never needs the backlog, and filling with the setting on queues directly
$f4 = afr_user();
afr_account( $f4 );
afr_bare( $f4, 'newup', 'upvoted' );
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), $info => afr_info_route( [], [ 'newup' => 1 ] ) ] );
afr_fill( $f4, true );
check( 'with the setting on, a filled upvote-only item queues its images', 1 === afr_media_count( $f4, 't3_newup' ), [ afr_media_count( $f4, 't3_newup' ) ] );
$fake->remove();

// errors
$f5 = afr_user();
afr_account( $f5 );
foreach ( range( 1, 150 ) as $i ) {
	afr_bare( $f5, "e$i" );
}
$fake   = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$info     => function ( $url, $args, $n ) {
		return 0 === $n ? afr_info_route()( $url ) : [ 500, [] ];
	},
] );
$result = afr_fill( $f5 );
$left   = ( new Archive( $f5 ) )->bare_links( 500 );
$maxatt = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT MAX(fill_attempts) FROM ' . Storage::table( 'items' ) . ' WHERE user_id = %d', $f5 ) );
check(
	'RedditError stops the batch and leaves the rest bare',
	! $result->finished && 100 === $result->done && 1 === count( $result->errors ) && null === $result->wait_seconds
		&& 50 === count( $left ) && 0 === $maxatt && 2 === $fake->count( $info ),
	[ $result, count( $left ), $maxatt ]
);
$fake->remove();
$fake   = fake_reddit( [ AFR_TOKEN => afr_token_route(), $info => [ 429, [], [ 'Retry-After' => '9' ] ] ] );
$result = afr_fill( $f5 );
check( 'a rate limit stops the fill and returns the wait, counting no attempts', ! $result->finished && 9 === $result->wait_seconds && 0 === (int) afr_row( $f5, $left[0] )->fill_attempts, [ $result ] );
$fake->remove();
$fake   = fake_reddit( [ AFR_TOKEN => afr_token_route(), $info => afr_info_route() ] );
$result = afr_fill( $f5, false, microtime( true ) - 1 );
check( 'a passed deadline sends no request', ! $result->finished && 0 === $fake->count( $info ), [ $result ] );
$fake->remove();
