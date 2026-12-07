<?php
/**
 * Runner, schedule and WP-CLI checks against fake_reddit(): the per-user lock, who may run, follow-up
 * events, a revoked login still downloading images, when a sync is due, cleanup of cron events and locks,
 * and the CLI commands (called directly). Required from smoke.php after 07-import.php, before 12-privacy.php
 * (uninstall there drops the tables and the capability). Runs with no current user, as cron does.
 */

use ArchiveForReddit\{Account, Archive, Callback, Lifecycle, MediaQueue, Plugin, Runner, Settings};
use ArchiveForReddit\Jobs\Import;

require_once ABSPATH . 'wp-admin/includes/user.php';

wp_set_current_user( 0 );

/** A user holding the capability, connected to Reddit as "spez". */
function afr_runner_user( bool $connected = true, bool $cap = true ): int {
	$user = afr_user();
	if ( $cap ) {
		( new WP_User( $user ) )->add_cap( Plugin::CAP );
	}
	if ( $connected ) {
		$account           = afr_account( $user );
		$account->username = 'spez';
		$account->save();
	}
	return $user;
}

/** Marks both listings complete and the last sync as now, so a run has no sync to do. */
function afr_synced( int $user, ?string $when = null ): void {
	$archive = new Archive( $user );
	foreach ( Archive::SOURCES as $source ) {
		$archive->set_listing_complete( $source, true );
	}
	$account            = Account::get( $user );
	$account->last_sync = $when ?? gmdate( 'Y-m-d H:i:s' );
	$account->save();
}

/** @return list<array{ts:int,schedule:string|false}> afr_run events queued for the user. */
function afr_events( int $user ): array {
	$found = [];
	foreach ( _get_cron_array() ?: [] as $ts => $hooks ) {
		foreach ( $hooks[ Runner::HOOK ] ?? [] as $event ) {
			if ( [ $user ] === $event['args'] ) {
				$found[] = [ 'ts' => (int) $ts, 'schedule' => $event['schedule'] ];
			}
		}
	}
	return $found;
}

function afr_lock_value( int $user ): ?string {
	global $wpdb;
	return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", Runner::lock_key( $user ) ) );
}

function afr_set_lock( int $user, int $expires ): void {
	global $wpdb;
	$wpdb->insert( $wpdb->options, [ 'option_name' => Runner::lock_key( $user ), 'option_value' => (string) $expires, 'autoload' => 'no' ] );
}

function afr_pending_media( int $user ): int {
	return count( ( new MediaQueue( $user ) )->pending( 100 ) );
}

function afr_reddit_requests( Fake_Reddit $fake ): int {
	return count( array_filter( $fake->requests, fn( $r ) => str_contains( $r['url'], 'reddit.com' ) ) );
}

$jpeg = afr_image( 'jpeg' );

// the lock
$l1 = afr_runner_user();
( new MediaQueue( $l1 ) )->add( 't3_lock', [ 'https://i.redd.it/lock.jpg' ] );
$fake = fake_reddit( [ 'i.redd.it/lock.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
$expires = time() + 100;
afr_set_lock( $l1, $expires );
$result = Runner::run_user( $l1 );
$retry  = afr_events( $l1 );
check(
	'a second runner for the same user returns at once while the lock is held',
	0 === $result->done && 0 === count( $fake->requests ) && 1 === afr_pending_media( $l1 ) && (string) $expires === afr_lock_value( $l1 ),
	[ $result, $fake->requests ]
);
check(
	'a run that finds the lock held schedules a retry',
	1 === count( $retry ) && abs( $retry[0]['ts'] - ( time() + 60 ) ) <= 5,
	$retry
);
wp_clear_scheduled_hook( Runner::HOOK, [ $l1 ] );
$held = Runner::run_user( $l1, 50, false );
check( 'a run that finds the lock held schedules nothing when it was told not to follow up', [] === afr_events( $l1 ), afr_events( $l1 ) );
global $wpdb;
$wpdb->delete( $wpdb->options, [ 'option_name' => Runner::lock_key( $l1 ) ] );
afr_set_lock( $l1, time() - 5 );
$result = Runner::run_user( $l1 );
check(
	'a lock past its expiry is taken over, and the lock is released after the run',
	1 === $result->done && 0 === afr_pending_media( $l1 ) && null === afr_lock_value( $l1 ),
	[ $result, afr_lock_value( $l1 ) ]
);
$fake->remove();

// who may run
$no_cap = afr_runner_user( true, false );
( new MediaQueue( $no_cap ) )->add( 't3_nc', [ 'https://i.redd.it/nc.jpg' ] );
$fake = fake_reddit( [ 'i.redd.it/nc.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
$r1   = Runner::run_user( $no_cap );
$r2   = Runner::run_user( 987654 );
check(
	'runner skips a deleted user and a user without the capability',
	0 === $r1->done && 0 === $r2->done && 0 === count( $fake->requests ) && 1 === afr_pending_media( $no_cap ),
	[ $r1, $r2, $fake->requests ]
);
$fake->remove();

// follow-up events
$b1 = afr_runner_user();
afr_synced( $b1 );
foreach ( [ 'a', 'b', 'c' ] as $n ) {
	( new MediaQueue( $b1 ) )->add( "t3_$n", [ "https://i.redd.it/$n.jpg" ] );
}
$fake   = fake_reddit( [ 'i.redd.it/a.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ], 'i.redd.it/b.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ], 'i.redd.it/c.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
$result = Runner::run_user( $b1, 1 );
$events = afr_events( $b1 );
check(
	'budget exhausted schedules a follow-up event',
	! $result->finished && $result->done >= 1 && afr_pending_media( $b1 ) >= 1 && 1 === count( $events ) && false === $events[0]['schedule']
		&& abs( $events[0]['ts'] - ( time() + 60 ) ) <= 5,
	[ $result, $events ]
);
$fake->remove();
wp_clear_scheduled_hook( Runner::HOOK, [ $b1 ] );

$b2 = afr_runner_user();
afr_synced( $b2 );
afr_bare( $b2, 'rl' );
$fake   = fake_reddit( [ AFR_TOKEN => afr_token_route(), 'oauth.reddit.com/api/info' => [ 429, [], [ 'Retry-After' => '300' ] ] ] );
$result = Runner::run_user( $b2 );
$events = afr_events( $b2 );
check(
	'a rate limit schedules the follow-up when Reddit said to come back',
	! $result->finished && 300 === $result->wait_seconds && 1 === count( $events ) && abs( $events[0]['ts'] - ( time() + 300 ) ) <= 5,
	[ $result, $events ]
);
$fake->remove();

$b3 = afr_runner_user();
afr_synced( $b3 );
$fake   = fake_reddit( [] );
$result = Runner::run_user( $b3 );
check( 'a run with nothing left to do schedules no follow-up', $result->finished && [] === afr_events( $b3 ), [ $result, afr_events( $b3 ) ] );
$fake->remove();

// a login Reddit no longer accepts
$n1      = afr_runner_user();
$account = Account::get( $n1 );
$account->status = 'needs_reconnect';
$account->save();
afr_bare( $n1, 'bare' );
( new MediaQueue( $n1 ) )->add( 't3_img', [ 'https://i.redd.it/img.jpg' ] );
$fake   = fake_reddit( [ 'i.redd.it/img.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
$result = Runner::run_user( $n1 );
check(
	'needs_reconnect skips sync and fill but still downloads queued media',
	0 === afr_reddit_requests( $fake ) && 1 === $result->done && 0 === afr_pending_media( $n1 ) && 1 === count( ( new Archive( $n1 ) )->bare_links( 5 ) ) && 'needs_reconnect' === Account::get( $n1 )->status,
	[ $result, $fake->requests ]
);
$fake->remove();

$n2 = afr_runner_user(); // never synced, so the sync runs first and is refused.
afr_bare( $n2, 'bare' );
( new MediaQueue( $n2 ) )->add( 't3_img', [ 'https://i.redd.it/img2.jpg' ] );
$fake    = fake_reddit( [ AFR_TOKEN => [ 400, [ 'error' => 'invalid_grant' ] ], 'i.redd.it/img2.jpg' => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ] ] );
$result  = Runner::run_user( $n2 );
$account = Account::get( $n2 );
check(
	'a refused login marks the account needs_reconnect, skips fill, and still downloads media',
	'needs_reconnect' === $account->status && '' !== $account->last_error && '' === $account->last_sync && 1 === $fake->count( AFR_TOKEN )
		&& 0 === afr_pending_media( $n2 ) && ! str_contains( $account->last_error, 'refresh-1' ),
	[ $account, $result ]
);
$fake->remove();

$n3 = afr_runner_user();
afr_synced( $n3 );
afr_bare( $n3, 'bare' );
$fake    = fake_reddit( [ AFR_TOKEN => [ 400, [ 'error' => 'invalid_grant' ] ] ] );
$result  = Runner::run_user( $n3 );
$account = Account::get( $n3 );
check( 'a login refused during fill also marks the account needs_reconnect', 'needs_reconnect' === $account->status && '' !== $account->last_error && 1 === $fake->count( AFR_TOKEN ), $account );
$fake->remove();

// a full run, and when a sync is due
$page = fn( array $ids, ?string $after = null ) => afr_page( $ids, $after );
$f1   = afr_runner_user();
afr_bare( $f1, 'bare' );
$fake = fake_reddit( [
	AFR_TOKEN                            => afr_token_route(),
	'oauth.reddit.com/user/spez/upvoted' => $page( [ 'u1' ] ),
	'oauth.reddit.com/user/spez/saved'   => $page( [ 's1' ] ),
	'oauth.reddit.com/api/info'          => afr_info_route( [], [ 'bare' => 1 ] ),
	'i.redd.it/bare.jpg'                 => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ],
] );
$result  = Runner::run_user( $f1, 50 );
$account = Account::get( $f1 );
check(
	'a run syncs, fills bare links, downloads their images and records last_sync',
	$result->finished && null !== afr_row( $f1, 't3_u1' ) && null !== afr_row( $f1, 't3_s1' ) && 1 === (int) afr_row( $f1, 't3_bare' )->filled
		&& 0 === afr_pending_media( $f1 ) && abs( strtotime( $account->last_sync . ' UTC' ) - time() ) <= 5 && '' === $account->last_error && [] === afr_events( $f1 ),
	[ $result, $account ]
);
$listings = $fake->count( 'oauth.reddit.com/user/spez/upvoted' );
Runner::run_user( $f1, 50 );
check( 'a sync is not due again within the hour', $fake->count( 'oauth.reddit.com/user/spez/upvoted' ) === $listings, $fake->count( 'oauth.reddit.com/user/spez/upvoted' ) );
$account            = Account::get( $f1 );
$account->last_sync = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS - 60 );
$account->save();
Runner::run_user( $f1, 50 );
check( 'a sync is due again after an hour, so posts deleted soon after are still caught', $fake->count( 'oauth.reddit.com/user/spez/upvoted' ) === $listings + 1 );
( new Archive( $f1 ) )->set_listing_cursor( 'saved', [ 'after' => 't3_s1', 'position' => 1, 'started_gmt' => '2026-03-01 12:00:00' ] );
$account            = Account::get( $f1 );
$account->last_sync = gmdate( 'Y-m-d H:i:s' );
$account->save();
Runner::run_user( $f1, 50 );
check( 'a sync that was cut short is due again at once', $fake->count( 'oauth.reddit.com/user/spez/upvoted' ) === $listings + 2 );
$fake->remove();

// cron events: scheduled on connect, import and by schedule(); cleared on disconnect, deletion, leaving a site and deactivation
$s1 = afr_runner_user( false );
Runner::schedule( $s1 );
Runner::schedule( $s1 );
$events    = afr_events( $s1 );
$recurring = array_values( array_filter( $events, fn( $e ) => Runner::SCHEDULE === $e['schedule'] ) );
check(
	'schedule() queues one hourly event and a run now, however often it is called',
	1 === count( $recurring ) && 1 === count( $events ) - 1 && HOUR_IN_SECONDS === wp_get_schedules()[ Runner::SCHEDULE ]['interval'],
	$events
);
Settings::disconnect( $s1 );
check( 'disconnect clears the user\'s events', [] === afr_events( $s1 ), afr_events( $s1 ) );

$s2   = afr_user();
$fake = afr_reddit_login();
$url  = Callback::start( $s2, 'cid-9', 'redditisfun://auth' );
Callback::complete( $s2, 'redditisfun://auth?state=' . afr_state_of( $url ) . '&code=abc' );
check( 'connecting schedules the user\'s runs', count( afr_events( $s2 ) ) >= 1, afr_events( $s2 ) );
$fake->remove();

$s3 = afr_runner_user( false );
Runner::schedule( $s3 );
afr_set_lock( $s3, time() + 100 );
$other = afr_runner_user( false );
Runner::schedule( $other );
wp_delete_user( $s3 );
check( 'deleting a user clears their events and lock, and nobody else\'s', [] === afr_events( $s3 ) && null === afr_lock_value( $s3 ) && [] !== afr_events( $other ), afr_events( $s3 ) );

$s4 = afr_runner_user( false );
Runner::schedule( $s4 );
afr_set_lock( $s4, time() + 100 );
do_action( 'remove_user_from_blog', $s4, get_current_blog_id(), 0 );
check( 'leaving a site clears the user\'s events and lock', [] === afr_events( $s4 ) && null === afr_lock_value( $s4 ) );

Plugin::deactivate();
check( 'deactivation clears every user\'s events', [] === afr_events( $other ) && [] === afr_events( $s2 ) && false === wp_next_scheduled( Runner::HOOK, [ $s2 ] ) );

$re = afr_runner_user();
Runner::schedule( $re );
Plugin::deactivate();
$cleared = [] === afr_events( $re );
Plugin::activate();
$restored = array_values( array_filter( afr_events( $re ), fn( $e ) => Runner::SCHEDULE === $e['schedule'] ) );
check( 'reactivating the plugin restores each connected user\'s hourly run', $cleared && 1 === count( $restored ), afr_events( $re ) );

$queued = afr_runner_user( false );
( new MediaQueue( $queued ) )->add( 't3_queued', [ 'https://i.redd.it/queued.jpg' ] );
Plugin::deactivate();
Plugin::activate();
$restored = array_values( array_filter( afr_events( $queued ), fn( $e ) => Runner::SCHEDULE === $e['schedule'] ) );
check( 'reactivating the plugin also restores the hourly run of a user whose only work is queued images', 1 === count( $restored ), afr_events( $queued ) );

// the CLI
$cli = new ArchiveForReddit\Cli();
function afr_cli( callable $fn ): array {
	ob_start();
	$error = afr_throws( $fn );
	return [ ob_get_clean(), $error ];
}

$c_user = afr_runner_user( false );
$c_nocap = afr_runner_user( false, false );
[ , $error ] = afr_cli( fn() => $cli->run( [], [ 'user' => (string) $c_nocap ] ) );
check( 'the CLI refuses --user without the capability', $error instanceof RuntimeException, $error );
[ , $error ] = afr_cli( fn() => $cli->run( [], [ 'user' => 'nobody-by-this-name' ] ) );
check( 'the CLI refuses an unknown --user', $error instanceof RuntimeException );
[ , $error ] = afr_cli( fn() => $cli->import( [ afr_export_zip() ], [ 'user' => (string) $c_nocap ] ) );
check( 'the CLI refuses to import for a user without the capability', $error instanceof RuntimeException && [] === Import::pending( $c_nocap ) );

$zip  = afr_export_zip();
rename( $zip, $zip . '.zip' );
$zip .= '.zip';
$hash = hash_file( 'sha256', $zip );
$fake = fake_reddit( [] );
[ , $error ] = afr_cli( fn() => $cli->import( [ $zip ], [ 'user' => get_userdata( $c_user )->user_login ] ) );
$queued = Import::pending( $c_user );
check( 'cli import queues the zip, by login too, and schedules a run', null === $error && 1 === count( $queued ) && str_ends_with( $queued[0], "/$hash.zip" ) && [] !== afr_events( $c_user ), [ $error ? $error->getMessage() : null, $queued ] );
wp_clear_scheduled_hook( Runner::HOOK, [ $c_user ] );
[ $printed, $error ] = afr_cli( fn() => $cli->run( [], [ 'user' => (string) $c_user, 'budget' => '0' ] ) );
check(
	'cli run processes the queued import',
	null === $error && 4 === afr_count( 'items', $c_user ) && [] === Import::pending( $c_user ) && Import::imported( $c_user, $hash ) && str_contains( $printed, (string) $c_user ),
	[ $error, $printed ]
);

// Under WP-CLI, --user is WP-CLI's own global option: it logs that user in and never reaches the
// command's arguments (`wp archive-for-reddit import <zip> --user=x` said "--user is required").
$w_user = afr_runner_user( false );
$w_zip  = afr_export_zip();
rename( $w_zip, $w_zip . '.zip' );
$w_zip .= '.zip';
wp_set_current_user( $w_user );
[ , $error ] = afr_cli( fn() => $cli->import( [ $w_zip ], [] ) );
wp_clear_scheduled_hook( Runner::HOOK, [ $w_user ] );
check( 'with WP-CLI\'s --user, a command that needs a user acts for the user it logged in', null === $error && 1 === count( Import::pending( $w_user ) ), $error ? $error->getMessage() : null );
[ $printed, $error ] = afr_cli( fn() => $cli->status( [], [] ) );
wp_set_current_user( 0 );
check( 'with WP-CLI\'s --user, status shows only the user it logged in', null === $error && str_contains( $printed, "User $w_user " ) && ! str_contains( $printed, "User $c_user " ), $printed );

// run with no --user: users with the capability and something to do
$e_pending   = afr_runner_user( false );
$e_connected = afr_runner_user( true );
$e_idle      = afr_runner_user( false );
$e_nocap     = afr_runner_user( false, false );
foreach ( [ $e_pending, $e_nocap ] as $user ) {
	Import::queue( $user, afr_export_zip() );
}
afr_synced( $e_connected );
$fake->remove();
$fake = fake_reddit( [] );
[ $printed, $error ] = afr_cli( fn() => $cli->run( [], [] ) );
check(
	'cli run without --user runs users with the capability and work, and no one else',
	null === $error && 4 === afr_count( 'items', $e_pending ) && 0 === afr_count( 'items', $e_nocap ) && 1 === count( Import::pending( $e_nocap ) )
		&& str_contains( $printed, "User $e_pending " ) && str_contains( $printed, "User $e_connected " ) && ! str_contains( $printed, "User $e_idle " ) && ! str_contains( $printed, "User $e_nocap " ),
	[ $error, $printed ]
);
$fake->remove();

// status
$t_user  = afr_runner_user( true );
$account = Account::get( $t_user );
$account->refresh_token = 'SECRET-REFRESH-TOKEN';
$account->last_error    = 'Reddit answered HTTP 500.';
$account->last_sync     = '2026-03-01 12:00:00';
$account->save();
afr_bare( $t_user, 'one' );
afr_bare( $t_user, 'two' );
( new MediaQueue( $t_user ) )->add( 't3_one', [ 'https://i.redd.it/1.jpg', 'https://i.redd.it/2.jpg' ] );
Import::queue( $t_user, afr_export_zip() );
[ $printed, $error ] = afr_cli( fn() => $cli->status( [], [ 'user' => (string) $t_user ] ) );
check(
	'status prints counts, account status, last sync and last error, and never the token',
	null === $error && preg_match( '/items:\s+2\b/', $printed ) && preg_match( '/bare links:\s+2\b/', $printed ) && preg_match( '/pending media:\s+2\b/', $printed )
		&& preg_match( '/pending imports:\s+1\b/', $printed ) && preg_match( '/account:\s+connected/', $printed ) && str_contains( $printed, '2026-03-01 12:00:00' )
		&& str_contains( $printed, 'Reddit answered HTTP 500.' ) && ! str_contains( $printed, 'SECRET-REFRESH-TOKEN' ),
	[ $error, $printed ]
);

// a run --budget=0 that gets nowhere stops instead of looping, and says a locked user was skipped
$g_user = afr_runner_user();
$fake   = fake_reddit( [ AFR_TOKEN => afr_token_route(), 'oauth.reddit.com/user/spez/upvoted' => [ 500, [] ] ] );
[ $printed, $error ] = afr_cli( fn() => $cli->run( [], [ 'user' => (string) $g_user, 'budget' => '0' ] ) );
check(
	'cli run --budget=0 stops when a pass makes no progress',
	null === $error && str_contains( $printed, 'more to do' ) && 1 === $fake->count( 'oauth.reddit.com/user/spez/upvoted' ),
	[ $error, $printed ]
);
$fake->remove();
afr_set_lock( $g_user, time() + 100 );
[ $printed ] = afr_cli( fn() => $cli->run( [], [ 'user' => (string) $g_user ] ) );
check( 'cli run says a user whose lock is held was skipped', str_contains( $printed, 'skipped (locked)' ) && ! str_contains( $printed, 'nothing left' ), $printed );
Runner::forget_lock( $g_user );

// a user deleted mid-run gets no follow-up
$gone = afr_runner_user();
afr_synced( $gone );
afr_bare( $gone, 'gone' );
$fake = fake_reddit( [
	AFR_TOKEN                   => function () use ( $gone ) {
		wp_delete_user( $gone );
		return afr_token_route();
	},
	'oauth.reddit.com/api/info' => [ 429, [], [ 'Retry-After' => '300' ] ],
] );
$result = Runner::run_user( $gone, 50 );
check( 'a user deleted during their run gets no follow-up event', ! $result->finished && [] === afr_events( $gone ), [ $result, afr_events( $gone ) ] );
$fake->remove();

// A user deleted while their run is writing (another process; here, during the listing request) leaves nothing
// behind: what the run writes after the delete is the runner's to clear up.
$late = afr_runner_user();
$fake = fake_reddit( [
	AFR_TOKEN                            => afr_token_route(),
	'oauth.reddit.com/user/spez/upvoted' => function () use ( $late ) {
		wp_delete_user( $late );
		return afr_page( [ 'late' ], null, [ 'late' => 1 ] );
	},
	'oauth.reddit.com/user/spez/saved'   => afr_page( [ 'late2' ], null ),
	'i.redd.it/late.jpg'                 => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ],
] );
Runner::run_user( $late, 50 );
$late_left = [
	'posts'  => afr_owned_items( $late ),
	'items'  => afr_count( 'items', $late ),
	'media'  => afr_count( 'media', $late ),
	'state'  => afr_count( 'listing_state', $late ),
	'folder' => file_exists( MediaQueue::root() . "/$late" ),
];
check(
	'a user deleted while their run is in progress leaves no posts, rows or image folder behind',
	[ 'posts' => 0, 'items' => 0, 'media' => 0, 'state' => 0, 'folder' => false ] === $late_left,
	[ $late_left, array_column( $fake->requests, 'route' ) ]
);
$fake->remove();

// The same delete really made by another process (wp-admin): it removes the rows and clears the archive, but it can't
// clear this process's cached copy of the user.
$gone = afr_runner_user();
$fake = fake_reddit( [
	AFR_TOKEN                            => afr_token_route(),
	'oauth.reddit.com/user/spez/upvoted' => function () use ( $gone ) {
		global $wpdb;
		Lifecycle::delete_user_archive( $gone );
		$wpdb->delete( $wpdb->usermeta, [ 'user_id' => $gone ] );
		$wpdb->delete( $wpdb->users, [ 'ID' => $gone ] );
		return afr_page( [ 'gone' ], null, [ 'gone' => 1 ] );
	},
	'oauth.reddit.com/user/spez/saved'   => afr_page( [ 'gone2' ], null ),
	'i.redd.it/gone.jpg'                 => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ],
] );
Runner::run_user( $gone, 50 );
$gone_left = [
	'posts'  => afr_owned_items( $gone ),
	'items'  => afr_count( 'items', $gone ),
	'media'  => afr_count( 'media', $gone ),
	'state'  => afr_count( 'listing_state', $gone ),
	'folder' => file_exists( MediaQueue::root() . "/$gone" ),
];
check(
	'a user deleted by another process while their run is in progress leaves no posts, rows or image folder behind',
	[ 'posts' => 0, 'items' => 0, 'media' => 0, 'state' => 0, 'folder' => false ] === $gone_left,
	[ $gone_left, array_column( $fake->requests, 'route' ) ]
);
$fake->remove();

// A job that throws (here: WordPress refusing to save a post) is an error like any other, not the end of the run.
$boom = afr_runner_user();
( new MediaQueue( $boom ) )->add( 't3_boomimg', [ 'https://i.redd.it/boomimg.jpg' ] );
$fake = fake_reddit( [
	AFR_TOKEN                            => afr_token_route(),
	'oauth.reddit.com/user/spez/upvoted' => afr_page( [ 'boom' ], null ),
	'oauth.reddit.com/user/spez/saved'   => afr_page( [], null ),
	'i.redd.it/boomimg.jpg'              => [ 200, $jpeg, [ 'Content-Type' => 'image/jpeg' ] ],
] );
add_filter( 'wp_insert_post_empty_content', '__return_true' );
$thrown = null;
try {
	$result = Runner::run_user( $boom, 50 );
} catch ( Throwable $e ) {
	$thrown = $e;
}
remove_filter( 'wp_insert_post_empty_content', '__return_true' );
$account = Account::get( $boom );
$events  = afr_events( $boom );
check(
	'a job that throws is recorded as the run\'s error, later jobs still run, and the retry comes after the error wait',
	null === $thrown && ! $result->finished && str_contains( $account->last_error, 'Could not save' ) && 0 === afr_pending_media( $boom )
		&& 1 === count( $events ) && abs( $events[0]['ts'] - ( time() + Runner::ERROR_WAIT ) ) <= 5,
	[ $thrown ? $thrown->getMessage() : null, $account->last_error, $events ]
);
$fake->remove();
wp_clear_scheduled_hook( Runner::HOOK, [ $boom ] );
