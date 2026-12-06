<?php
/**
 * Sync job checks against fake_reddit(): walks, the 25-known stop, resume after an interruption and
 * ordering across pages. Required from smoke.php after client.php (afr_account(), AFR_TOKEN, afr_user()).
 * Runs with no current user, as cron does.
 */

use ArchiveForReddit\{Archive, MediaQueue, Storage};
use ArchiveForReddit\Jobs\Sync;
use ArchiveForReddit\Reddit\Client;

wp_set_current_user( 0 );

/** A listing response of ids; children are posts, with an image for ids listed in $images. */
function afr_page( array $ids, ?string $after, array $images = [] ): array {
	$children = [];
	foreach ( $ids as $id ) {
		$over       = isset( $images[ $id ] ) ? [ 'url' => "https://i.redd.it/$id.jpg" ] : [];
		$children[] = [ 'kind' => 't3', 'data' => [ 'name' => "t3_$id", 'subreddit' => 'pics', 'author' => 'dave', 'title' => "T $id", 'selftext' => '', 'url' => "https://www.reddit.com/r/pics/comments/$id/", 'permalink' => "/r/pics/comments/$id/", 'created_utc' => 1700000000 ] ];
		$children[ array_key_last( $children ) ]['data'] = $over + $children[ array_key_last( $children ) ]['data'];
	}
	return [ 200, [ 'data' => [ 'children' => $children, 'after' => $after ] ] ];
}

/** A route serving $pages keyed by the request's `after` ('' for the first page). */
function afr_pages_route( array $pages ): callable {
	return function ( $url ) use ( $pages ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		return $pages[ $q['after'] ?? '' ] ?? [ 404, [] ];
	};
}

function afr_sync( int $user, string $name, string $now, float $deadline = 0.0 ) {
	return ( new Sync( new Archive( $user ), new MediaQueue( $user ), new Client( \ArchiveForReddit\Account::get( $user ) ), $name ) )->run( $now, $deadline ?: microtime( true ) + 60 );
}

function afr_sort( int $user, string $fullname ): ?string {
	return afr_post( $user, $fullname )->post_date_gmt ?? null;
}

function afr_cursor_row( int $user, string $source ): ?object {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Storage::table( 'listing_state' ) . ' WHERE user_id = %d AND source = %s', $user, $source ) );
}

$up    = 'oauth.reddit.com/user/spez/upvoted';
$saved = 'oauth.reddit.com/user/spez/saved';
$empty = afr_page( [], null );

// first sync
$u1   = afr_user();
afr_account( $u1 );
$fake = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$up       => afr_pages_route( [ '' => afr_page( [ 'a', 'b', 'c' ], 't3_c', [ 'b' => 1 ] ), 't3_c' => afr_page( [ 'd', 'e' ], null ) ] ),
	$saved    => afr_pages_route( [ '' => afr_page( [ 's1' ], null ) ] ),
] );
$result = afr_sync( $u1, 'spez', '2026-03-01 12:00:00' );
global $wpdb;
$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'reddit_item' AND post_author = %d", $u1 ) );
$arch  = new Archive( $u1 );
check(
	'first sync stores both listings and marks them complete',
	$result->finished && 6 === $result->done && [] === $result->errors && null === $result->wait_seconds && 6 === $count
		&& $arch->listing_complete( 'upvoted' ) && $arch->listing_complete( 'saved' )
		&& null !== afr_row( $u1, 't3_e' )->upvoted_first_seen && null !== afr_row( $u1, 't3_s1' )->saved_first_seen && null === afr_row( $u1, 't3_s1' )->upvoted_first_seen
		&& null === afr_cursor_row( $u1, 'upvoted' )->after
		&& 2 === $fake->count( $up ) && str_contains( $fake->requests_to( $up )[1]['url'], 'after=t3_c' ) && str_contains( $fake->requests_to( $up )[0]['url'], 'limit=100' ),
	[ $result, $count ]
);
check(
	'listing order is kept across pages and images are queued',
	afr_sort( $u1, 't3_a' ) === '2026-03-01 12:00:00' && afr_sort( $u1, 't3_c' ) === '2026-03-01 11:59:58' && afr_sort( $u1, 't3_e' ) === '2026-03-01 11:59:56'
		&& 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Storage::table( 'media' ) . ' WHERE user_id = %d AND fullname = %s', $u1, 't3_b' ) ),
	[ afr_sort( $u1, 't3_a' ), afr_sort( $u1, 't3_c' ), afr_sort( $u1, 't3_e' ) ]
);
$fake->remove();

// second sync stops after 25 known
$known = array_map( fn( $i ) => "k$i", range( 1, 40 ) );
$u2    = afr_user();
afr_account( $u2 );
$fake = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$up       => afr_pages_route( [ '' => afr_page( array_slice( $known, 0, 20 ), 't3_k20' ), 't3_k20' => afr_page( array_slice( $known, 20 ), null ) ] ),
	$saved    => afr_pages_route( [ '' => $empty ] ),
] );
afr_sync( $u2, 'spez', '2026-03-01 12:00:00' );
$fake->remove();
$fake = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$up       => afr_pages_route( [ '' => afr_page( array_merge( [ 'new1' ], array_slice( $known, 0, 19 ) ), 't3_k19' ), 't3_k19' => afr_page( array_slice( $known, 19, 20 ), 't3_k39' ), 't3_k39' => afr_page( [ 'late' ], null ) ] ),
	$saved    => afr_pages_route( [ '' => $empty ] ),
] );
$result = afr_sync( $u2, 'spez', '2026-03-02 12:00:00' );
check(
	'second sync stops after 25 known',
	$result->finished && 1 === $result->done && 2 === $fake->count( $up ) && ! afr_post( $u2, 't3_late' ) && afr_post( $u2, 't3_new1' )
		&& afr_sort( $u2, 't3_new1' ) === '2026-03-02 12:00:00' && afr_sort( $u2, 't3_k1' ) === '2026-03-01 12:00:00',
	[ $result, $fake->count( $up ) ]
);
$fake->remove();

// interrupted walk resumes from its cursor
$u3 = afr_user();
afr_account( $u3 );
$fake = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$up       => function ( $url, $args, $n ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		if ( empty( $q['after'] ) ) {
			return afr_page( [ 'a', 'b', 'c' ], 't3_c' );
		}
		return 0 === $n - 1 ? [ 429, [], [ 'Retry-After' => '7' ] ] : afr_page( [ 'd', 'e' ], null );
	},
	$saved    => afr_pages_route( [ '' => afr_page( [ 's1' ], null ) ] ),
] );
$result = afr_sync( $u3, 'spez', '2026-03-01 12:00:00' );
$cursor = afr_cursor_row( $u3, 'upvoted' );
check(
	'rate limited mid-walk returns wait_seconds and keeps the cursor',
	! $result->finished && 7 === $result->wait_seconds && 3 === $result->done && 't3_c' === $cursor->after && 3 === (int) $cursor->position
		&& ! ( new Archive( $u3 ) )->listing_complete( 'upvoted' ) && 0 === $fake->count( $saved ),
	[ $result, $cursor ]
);
$result = afr_sync( $u3, 'spez', '2026-03-01 18:00:00' );
$second = $fake->requests_to( $up );
check(
	'an interrupted walk resumes from its cursor and keeps listing order',
	$result->finished && 3 === count( $second ) && str_contains( end( $second )['url'], 'after=t3_c' ) && 3 === $result->done
		&& afr_row( $u3, 't3_d' )->upvoted_first_seen === '2026-03-01 18:00:00' && afr_row( $u3, 't3_a' )->upvoted_first_seen === '2026-03-01 12:00:00'
		&& afr_sort( $u3, 't3_d' ) === '2026-03-01 11:59:57' && afr_sort( $u3, 't3_e' ) === '2026-03-01 11:59:56'
		&& null === afr_cursor_row( $u3, 'upvoted' )->after && ( new Archive( $u3 ) )->listing_complete( 'upvoted' ),
	[ $result, afr_sort( $u3, 't3_d' ) ]
);
$fake->remove();

// an interrupted walk is read in full even past 25 known items
$u4   = afr_user();
afr_account( $u4 );
$old = array_map( fn( $i ) => "o$i", range( 1, 30 ) );
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), $up => afr_pages_route( [ '' => afr_page( $old, null ) ] ), $saved => afr_pages_route( [ '' => $empty ] ) ] );
afr_sync( $u4, 'spez', '2026-03-01 12:00:00' );
$fake->remove();
$fake = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$up       => function ( $url, $args, $n ) use ( $old ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		if ( empty( $q['after'] ) ) {
			return afr_page( [ 'n1' ], 't3_n1' );
		}
		if ( 't3_n1' === $q['after'] ) {
			return 0 === $n - 1 ? [ 429, [], [ 'Retry-After' => '5' ] ] : afr_page( $old, 't3_o30' );
		}
		return afr_page( [ 'gap' ], null );
	},
	$saved    => afr_pages_route( [ '' => $empty ] ),
] );
afr_sync( $u4, 'spez', '2026-03-02 12:00:00' );
$result = afr_sync( $u4, 'spez', '2026-03-02 13:00:00' );
check(
	'an interrupted walk is read in full even past 25 known items',
	$result->finished && afr_post( $u4, 't3_gap' ) && 1 === $result->done,
	[ $result ]
);
$fake->remove();

// a cursor whose item has left the listing restarts the walk from the top
$u7   = afr_user();
afr_account( $u7 );
( new Archive( $u7 ) )->set_listing_cursor( 'upvoted', [ 'after' => 't3_gone', 'position' => 3, 'started_gmt' => '2026-03-01 12:00:00' ] );
$fake = fake_reddit( [
	AFR_TOKEN => afr_token_route(),
	$up       => afr_pages_route( [ 't3_gone' => afr_page( [], null ), '' => afr_page( [ 'p', 'q' ], null ) ] ),
	$saved    => afr_pages_route( [ '' => $empty ] ),
] );
$result = afr_sync( $u7, 'spez', '2026-03-02 12:00:00' );
check(
	'a stale cursor restarts the walk from the top instead of ending it',
	$result->finished && 2 === $result->done && 2 === $fake->count( $up ) && afr_sort( $u7, 't3_p' ) === '2026-03-02 12:00:00' && afr_sort( $u7, 't3_q' ) === '2026-03-02 11:59:59'
		&& null === afr_cursor_row( $u7, 'upvoted' )->after && ( new Archive( $u7 ) )->listing_complete( 'upvoted' ),
	[ $result, $fake->count( $up ) ]
);
$fake->remove();

// import-only item seen by a listing
$u5   = afr_user();
afr_account( $u5 );
$arch = new Archive( $u5 );
$arch->mark_exported( new \ArchiveForReddit\Export\ExportRef( 't3_imp', 'post', 'upvoted', 'https://www.reddit.com/r/pics/comments/imp/x/' ), '2026-01-01 00:00:00' );
$before = afr_sort( $u5, 't3_imp' );
$fake   = fake_reddit( [ AFR_TOKEN => afr_token_route(), $up => afr_pages_route( [ '' => afr_page( [ 'x', 'imp' ], null ) ] ), $saved => afr_pages_route( [ '' => $empty ] ) ] );
$result = afr_sync( $u5, 'spez', '2026-03-01 12:00:00' );
check(
	'import-only item seen by a listing moves into api order',
	2 === $result->done && '2026-03-01 11:59:59' === afr_sort( $u5, 't3_imp' ) && $before !== afr_sort( $u5, 't3_imp' ) && null !== afr_row( $u5, 't3_imp' )->upvoted_first_seen,
	[ $before, afr_sort( $u5, 't3_imp' ), $result ]
);
$fake->remove();

// failures
$u6   = afr_user();
afr_account( $u6 );
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), $up => [ 500, [] ] ] );
$result = afr_sync( $u6, 'spez', '2026-03-01 12:00:00' );
check( 'a Reddit error ends the run with an error and no wait', ! $result->finished && 1 === count( $result->errors ) && null === $result->wait_seconds, [ $result ] );
$fake->remove();
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), $up => afr_pages_route( [ '' => afr_page( [ 'a' ], 't3_a' ), 't3_a' => afr_page( [ 'b' ], null ) ] ) ] );
$result = afr_sync( $u6, 'spez', '2026-03-01 12:00:00', microtime( true ) - 1 );
check( 'a passed deadline ends the run before the next page without an error', ! $result->finished && [] === $result->errors && 0 === $fake->count( $up ), [ $result, $fake->count( $up ) ] );
$fake->remove();
