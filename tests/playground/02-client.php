<?php
/**
 * Reddit client checks against fake_reddit(): token exchange, access-token reuse, revoked tokens,
 * rate limits and server errors. Required from smoke.php after lib.php; uses afr_user() from 01-archive.php.
 */

use ArchiveForReddit\Account;
use ArchiveForReddit\Reddit\{AuthFailed, Client, RateLimited, RedditError};

const AFR_TOKEN = 'www.reddit.com/api/v1/access_token';

function afr_token_route( string $access = 'acc-1', string $refresh = '' ): array {
	return [ 200, [ 'access_token' => $access, 'token_type' => 'bearer', 'expires_in' => 3600, 'scope' => 'identity history read' ] + ( $refresh ? [ 'refresh_token' => $refresh ] : [] ) ];
}

function afr_account( int $user, string $refresh = 'refresh-1' ): Account {
	$account               = Account::get( $user );
	$account->client_id    = 'cid';
	$account->redirect_uri = 'redditisfun://auth';
	$account->refresh_token = $refresh;
	$account->status       = 'connected';
	$account->save();
	return $account;
}

/** The exception class thrown by $fn, or '' for none. */
function afr_throws( callable $fn ): ?Throwable {
	try {
		$fn();
	} catch ( Throwable $e ) {
		return $e;
	}
	return null;
}

// exchange
$cu   = afr_user();
$fake = fake_reddit( [
	AFR_TOKEN                      => afr_token_route( 'acc-x', 'refresh-x' ),
	'oauth.reddit.com/api/v1/me'   => [ 200, [ 'name' => 'spez' ] ],
] );
$acct                = Account::get( $cu );
$acct->client_id     = 'cid';
$acct->redirect_uri  = 'redditisfun://auth';
( new Client( $acct ) )->exchange( 'the-code' );
$reloaded = Account::get( $cu );
$first    = $fake->requests[0] ?? [];
check(
	'exchange stores refresh token and username',
	'refresh-x' === $reloaded->refresh_token && 'spez' === $reloaded->username && 'connected' === $reloaded->status
		&& 'Basic ' . base64_encode( 'cid:' ) === ( $first['args']['headers']['Authorization'] ?? '' )
		&& 'authorization_code' === ( $first['args']['body']['grant_type'] ?? '' ) && 'the-code' === ( $first['args']['body']['code'] ?? '' ),
	[ $reloaded, $first ]
);
$fake->remove();

// access token reuse
$ru   = afr_user();
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route( 'acc-1' ), 'oauth.reddit.com/user/x/saved' => [ 200, [ 'data' => [ 'children' => [] ] ] ] ] );
$client = new Client( afr_account( $ru ) );
$client->get( '/user/x/saved', [ 'limit' => 100 ] );
( new Client( Account::get( $ru ) ) )->get( '/user/x/saved', [ 'limit' => 100 ] );
$api = $fake->requests_to( 'oauth.reddit.com/user/x/saved' );
check(
	'get refreshes an access token once and reuses it',
	1 === $fake->count( AFR_TOKEN ) && 2 === count( $api ) && 'Bearer acc-1' === ( $api[0]['args']['headers']['Authorization'] ?? '' )
		&& str_contains( $api[0]['url'], 'limit=100' ) && str_contains( $api[0]['url'], 'raw_json=1' )
		&& str_contains( $api[0]['args']['user-agent'] ?? '', 'wordpress:archive-for-reddit:v' . ARCHIVE_FOR_REDDIT_VERSION ),
	[ $fake->count( AFR_TOKEN ), $api ]
);
$fake->remove();

// revoked refresh token
$vu   = afr_user();
$fake = fake_reddit( [ AFR_TOKEN => [ 400, [ 'error' => 'invalid_grant' ] ] ] );
$e    = afr_throws( fn() => ( new Client( afr_account( $vu ) ) )->get( '/api/v1/me', [] ) );
check(
	'revoked token (400 from access_token) marks needs_reconnect and throws AuthFailed',
	$e instanceof AuthFailed && 'needs_reconnect' === Account::get( $vu )->status && '' !== Account::get( $vu )->last_error,
	[ $e ? get_class( $e ) : null, Account::get( $vu )->status ]
);
$fake->remove();

// a 401 from the API: refresh once, retry once
$au   = afr_user();
$fake = fake_reddit( [
	AFR_TOKEN                    => fn( $u, $a, $n ) => afr_token_route( "acc-$n" ),
	'oauth.reddit.com/api/v1/me' => fn( $u, $a, $n ) => 0 === $n ? [ 401, [ 'message' => 'Unauthorized' ] ] : [ 200, [ 'name' => 'spez' ] ],
] );
$me = ( new Client( afr_account( $au ) ) )->get( '/api/v1/me', [] );
$api = $fake->requests_to( 'oauth.reddit.com/api/v1/me' );
check(
	'a 401 with a valid refresh token refreshes and retries',
	'spez' === ( $me['name'] ?? '' ) && 'connected' === Account::get( $au )->status && 2 === $fake->count( AFR_TOKEN ) && 2 === count( $api )
		&& 'Bearer acc-1' === ( $api[1]['args']['headers']['Authorization'] ?? '' ),
	[ $fake->count( AFR_TOKEN ), count( $api ) ]
);
$fake->remove();

$au2  = afr_user();
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route( 'stale' ), 'oauth.reddit.com/api/v1/me' => [ 401, [] ] ] );
$e    = afr_throws( fn() => ( new Client( afr_account( $au2 ) ) )->get( '/api/v1/me', [] ) );
check( 'a 401 that persists after one retry marks needs_reconnect and throws AuthFailed', $e instanceof AuthFailed && 'needs_reconnect' === Account::get( $au2 )->status && 2 === $fake->count( 'oauth.reddit.com/api/v1/me' ), [ $e ? get_class( $e ) : null, $fake->count( 'oauth.reddit.com/api/v1/me' ) ] );
$fake->remove();

// redirects and paths
$ou   = afr_user();
$fake = fake_reddit( [
	AFR_TOKEN                      => afr_token_route(),
	'oauth.reddit.com/user/x/saved' => [ 302, '', [ 'Location' => 'https://evil.example/steal' ] ],
	'evil.example/steal'           => [ 200, [] ],
] );
$e = afr_throws( fn() => ( new Client( afr_account( $ou ) ) )->get( '/user/x/saved', [] ) );
$sent = $fake->requests_to( 'oauth.reddit.com/user/x/saved' )[0]['args'] ?? [];
$tok  = $fake->requests_to( AFR_TOKEN )[0]['args'] ?? [];
check( 'a 3xx from the API is not followed', $e instanceof RedditError && 0 === ( $sent['redirection'] ?? null ) && 0 === ( $tok['redirection'] ?? null ) && 0 === $fake->count( 'evil.example/steal' ), [ $sent['redirection'] ?? null, $tok['redirection'] ?? null ] );
$e = afr_throws( fn() => ( new Client( afr_account( $ou ) ) )->get( '@evil.example/x', [] ) );
check( 'a path without a leading slash is refused', $e instanceof RedditError && 0 === $fake->count( 'evil.example/steal' ) && 1 === count( $fake->requests_to( 'oauth.reddit.com/user/x/saved' ) ), [ $e ? get_class( $e ) : null ] );
$fake->remove();

// rate limit
$lu   = afr_user();
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), 'oauth.reddit.com/user/x/saved' => [ 200, [ 'data' => [ 'children' => [ 1 ] ] ], [ 'X-Ratelimit-Remaining' => '0.0', 'X-Ratelimit-Reset' => '37' ] ] ] );
$page = ( new Client( afr_account( $lu ) ) )->get( '/user/x/saved', [] );
$e    = afr_throws( fn() => ( new Client( Account::get( $lu ) ) )->get( '/user/x/saved', [] ) );
check(
	'remaining 0 returns the page and makes the next get throw RateLimited with reset seconds',
	[ 1 ] === ( $page['data']['children'] ?? null ) && $e instanceof RateLimited && $e->wait_seconds > 30 && $e->wait_seconds <= 37 && 1 === $fake->count( 'oauth.reddit.com/user/x/saved' ),
	[ $e ? get_class( $e ) : null, $fake->count( 'oauth.reddit.com/user/x/saved' ) ]
);
$fake->remove();
delete_transient( 'afr_ratelimit_' . $lu );

$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), 'oauth.reddit.com/user/x/saved' => [ 429, [], [ 'Retry-After' => '12' ] ] ] );
$e    = afr_throws( fn() => ( new Client( afr_account( $lu ) ) )->get( '/user/x/saved', [] ) );
check( '429 throws RateLimited waiting Retry-After', $e instanceof RateLimited && 12 === $e->wait_seconds, [ $e ? get_class( $e ) : null ] );
$fake->remove();

// server error
$su   = afr_user();
$fake = fake_reddit( [ AFR_TOKEN => afr_token_route(), 'oauth.reddit.com/user/x/saved' => [ 500, [] ] ] );
$e    = afr_throws( fn() => ( new Client( afr_account( $su ) ) )->get( '/user/x/saved', [] ) );
check( '500 throws RedditError and leaves the account connected', $e instanceof RedditError && ! $e instanceof AuthFailed && 'connected' === Account::get( $su )->status, [ $e ? get_class( $e ) : null ] );
$fake->remove();

// lifecycle
$du = afr_user();
afr_account( $du );
set_transient( 'afr_token_' . $du, 'acc', 3600 );
set_transient( 'afr_ratelimit_' . $du, 30, 30 );
\ArchiveForReddit\Lifecycle::delete_user_archive( $du );
check( 'removing a user from one site keeps their network-wide Reddit login', is_array( get_user_meta( $du, 'afr_account', true ) ) && 'acc' === get_transient( 'afr_token_' . $du ) );
do_action( 'delete_user', $du );
check( 'deleting a user removes their Reddit account, cached access token and rate-limit mark', '' === get_user_meta( $du, 'afr_account', true ) && false === get_transient( 'afr_token_' . $du ) && false === get_transient( 'afr_ratelimit_' . $du ) );
