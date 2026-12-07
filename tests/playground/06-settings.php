<?php
/**
 * Settings screen and connect flow: the callback and pasted-URL routes, the one-use OAuth state,
 * disconnecting, and who may open the page. Required from smoke.php after 02-client.php (uses
 * afr_user(), afr_token_route(), afr_account(), afr_throws(), AFR_TOKEN).
 */

use ArchiveForReddit\{Account, App, Callback, PostTypes, Settings, Plugin};

/** The state parameter Reddit would echo back for an attempt started with Callback::start(). */
function afr_state_of( string $authorize_url ): string {
	parse_str( (string) wp_parse_url( $authorize_url, PHP_URL_QUERY ), $q );
	return (string) ( $q['state'] ?? '' );
}

function afr_reddit_login(): Fake_Reddit {
	return fake_reddit( [
		AFR_TOKEN                    => afr_token_route( 'acc-s', 'refresh-s' ),
		'oauth.reddit.com/api/v1/me' => [ 200, [ 'name' => 'kevin' ] ],
	] );
}

/** Whether WordPress would let $user_id open the Tools > Reddit archive page. */
function afr_can_open_settings( int $user_id ): bool {
	global $pagenow, $plugin_page, $submenu, $_wp_submenu_nopriv, $_registered_pages, $_parent_pages, $admin_page_hooks;
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$submenu = $_wp_submenu_nopriv = $_registered_pages = $_parent_pages = $admin_page_hooks = [];
	// Not the same user as last time, or WordPress keeps the capabilities it already worked out.
	wp_set_current_user( 0 );
	wp_set_current_user( $user_id );
	Settings::add_menu();
	$pagenow     = 'tools.php';
	$plugin_page = Settings::PAGE;
	return (bool) user_can_access_admin_page();
}

// callback route
$u    = afr_user();
$fake = afr_reddit_login();
$url  = Callback::start( $u, 'cid-1', App::url( 'callback' ) );
$err  = Callback::handle( $u, [ 'state' => afr_state_of( $url ), 'code' => 'abc' ] );
$acct = Account::get( $u );
check(
	'callback route exchanges the code and connects the account',
	'' === $err && 'connected' === $acct->status && 'kevin' === $acct->username && 'refresh-s' === $acct->refresh_token
		&& 'cid-1' === $acct->client_id && App::url( 'callback' ) === $acct->redirect_uri
		&& 'abc' === ( $fake->requests[0]['args']['body']['code'] ?? '' ),
	[ $err, $acct ]
);
$fake->remove();

// pasted URL
$u    = afr_user();
$fake = afr_reddit_login();
$url  = Callback::start( $u, 'cid-2', 'redditisfun://auth' );
$err  = Callback::complete( $u, 'redditisfun://auth?state=' . afr_state_of( $url ) . '&code=xyz#_' );
$acct = Account::get( $u );
check(
	'pasted redditisfun:// URL connects the account',
	'' === $err && 'connected' === $acct->status && 'redditisfun://auth' === $acct->redirect_uri
		&& 'xyz' === ( $fake->requests[0]['args']['body']['code'] ?? '' ),
	[ $err, $acct ]
);
$fake->remove();

// wrong state, and a state is good for one try
$u     = afr_user();
$fake  = afr_reddit_login();
$url   = Callback::start( $u, 'cid-3', App::url( 'callback' ) );
$state = afr_state_of( $url );
$err   = Callback::handle( $u, [ 'state' => 'forged', 'code' => 'abc' ] );
$acct  = Account::get( $u );
check(
	'wrong state leaves the account disconnected with an error',
	'' !== $err && 'disconnected' === $acct->status && '' === $acct->refresh_token && '' !== $acct->last_error && 0 === $fake->count( AFR_TOKEN ),
	[ $err, $acct, $fake->requests ]
);
$err = Callback::handle( $u, [ 'state' => $state, 'code' => 'abc' ] );
check( 'a failed attempt uses up its state', '' !== $err && 0 === $fake->count( AFR_TOKEN ) && 'disconnected' === Account::get( $u )->status, $err );
check( 'a callback with no attempt under way is refused', '' !== Callback::handle( afr_user(), [ 'state' => $state, 'code' => 'abc' ] ) && 0 === $fake->count( AFR_TOKEN ) );
$fake->remove();

// a failing exchange keeps the old connection's client ID
$u    = afr_user();
afr_account( $u, 'old-refresh' );
$fake = fake_reddit( [ AFR_TOKEN => [ 400, [ 'error' => 'invalid_grant' ] ] ] );
$url  = Callback::start( $u, 'other-client', App::url( 'callback' ) );
$err  = Callback::handle( $u, [ 'state' => afr_state_of( $url ), 'code' => 'abc' ] );
$acct = Account::get( $u );
check( 'a failed reconnect leaves the working connection as it was', '' !== $err && 'cid' === $acct->client_id && 'old-refresh' === $acct->refresh_token, $acct );
$fake->remove();

// disconnect
$u = afr_user();
afr_account( $u );
$post_id = wp_insert_post( [ 'post_type' => PostTypes::ITEM, 'post_status' => 'private', 'post_author' => $u, 'post_title' => 'kept' ] );
set_transient( Account::token_transient( $u ), 'acc', 600 );
Settings::disconnect( $u );
$acct = Account::get( $u );
check(
	'disconnect clears the token and keeps items',
	'' === $acct->refresh_token && 'disconnected' === $acct->status && false === get_transient( Account::token_transient( $u ) ) && null !== get_post( $post_id ),
	$acct
);

// who can open the page
$editor = afr_user();
( new WP_User( $editor ) )->set_role( 'editor' );
check( 'an editor is refused before the role is granted the capability', ! afr_can_open_settings( $editor ) );
Settings::save_site( [ 'editor' ], false );
check( 'granting the editor role the capability lets an editor open the settings page', afr_can_open_settings( $editor ));
$subscriber = afr_user();
( new WP_User( $subscriber ) )->set_role( 'subscriber' );
check( 'a subscriber without the capability is refused', ! afr_can_open_settings( $subscriber ) );
Settings::save_site( [], true );
check(
	'administrators keep the capability when the site setting leaves them out',
	(bool) get_role( 'administrator' )->has_cap( Plugin::CAP ) && ! get_role( 'editor' )->has_cap( Plugin::CAP ) && (bool) get_option( Plugin::OPTION_REMOVE_ON_UNINSTALL )
);

// the form handlers
add_filter( 'wp_die_handler', fn() => function ( $message ) { throw new RuntimeException( 'wp_die' ); } );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'afr_disconnect' );
$victim = afr_user();
afr_account( $victim );
wp_set_current_user( $subscriber );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'afr_disconnect' );
$e = afr_throws( fn() => Settings::handle_disconnect() );
check( 'the disconnect form refuses a user without the capability', $e instanceof RuntimeException );
wp_set_current_user( $victim );
( new WP_User( $victim ) )->add_cap( Plugin::CAP );
$_REQUEST['_wpnonce'] = 'bad';
$e = afr_throws( fn() => Settings::handle_disconnect() );
check( 'the disconnect form refuses a bad nonce', $e instanceof RuntimeException && 'connected' === Account::get( $victim )->status );
unset( $_REQUEST['_wpnonce'] );

// the page
require_once ABSPATH . 'wp-admin/includes/template.php';
$u = afr_user();
$a = afr_account( $u, 'SECRET-REFRESH-TOKEN' );
$a->username   = 'kevin';
$a->last_error = 'it broke';
$a->save();
( new WP_User( $u ) )->set_role( 'administrator' );
wp_set_current_user( 0 );
wp_set_current_user( $u );
ob_start();
Settings::render();
$html = ob_get_clean();
check(
	'the settings page shows the connection and never prints the refresh token',
	str_contains( $html, 'kevin' ) && str_contains( $html, 'value="cid"' ) && str_contains( $html, 'it broke' ) && ! str_contains( $html, 'SECRET-REFRESH-TOKEN' ),
	substr( $html, 0, 400 )
);

// a failed connect through the callback route says so on the page it lands on
$redirected = null;
$catch      = function ( $location ) use ( &$redirected ) {
	$redirected = $location;
	throw new RuntimeException( 'redirected' );
};
add_filter( 'wp_redirect', $catch );
$_GET = [ 'state' => 'not-the-state', 'code' => 'abc' ];
afr_throws( function () {
	require ARCHIVE_FOR_REDDIT_DIR . 'templates/callback.php';
} );
$_GET = [];
remove_filter( 'wp_redirect', $catch );
parse_str( (string) wp_parse_url( (string) $redirected, PHP_URL_QUERY ), $landing );
$_GET = $landing;
ob_start();
Settings::render();
$html = ob_get_clean();
$_GET = [];
check(
	'a failed connect through the callback route lands on the settings page with an error notice',
	null !== $redirected && str_contains( $html, 'notice-error' ) && str_contains( $html, 'Connecting to Reddit failed' ),
	[ $redirected, $landing ]
);

// connecting through an app-scheme redirect stays on the settings page: the approval link opens
// in a new tab and the paste box is already there, so the page never needs a reload (a reload
// followed by a second Connect started a new attempt and the pasted address no longer matched)
$afr_connect = function ( string $redirect_uri ) use ( $catch, &$redirected ) {
	$redirected           = null;
	$_POST                = [ 'client_id' => 'cid-app', 'redirect_uri' => $redirect_uri ];
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'afr_connect' );
	add_filter( 'wp_redirect', $catch );
	afr_throws( fn() => Settings::handle_connect() );
	remove_filter( 'wp_redirect', $catch );
	$_POST = [];
	return (string) $redirected;
};
$landing_url = $afr_connect( 'redditisfun://auth' );
$attempt     = Callback::pending( $u );
ob_start();
Settings::render();
$html = ob_get_clean();
check(
	'an app-scheme connect returns to the settings page with a new-tab approval link for this attempt and the paste box',
	str_starts_with( $landing_url, admin_url() ) && null !== $attempt
		&& 1 === preg_match( '#<a [^>]*href="https://www\.reddit\.com/api/v1/authorize\?[^"]*state=' . preg_quote( $attempt['state'], '#' ) . '[^"]*"[^>]*target="_blank"#', $html )
		&& str_contains( $html, 'name="pasted_url"' ),
	[ $landing_url, $attempt ]
);
check(
	'a connect using this site\'s callback still goes straight to Reddit',
	str_starts_with( $afr_connect( App::url( 'callback' ) ), 'https://www.reddit.com/api/v1/authorize?' ),
	$redirected
);
delete_transient( Callback::transient( $u ) );

// reconnect failing at /me
foreach ( [ 500, 401 ] as $me_status ) {
	$u = afr_user();
	afr_account( $u, 'old-refresh' );
	$acct           = Account::get( $u );
	$acct->username = 'olduser';
	$acct->save();
	set_transient( Account::token_transient( $u ), 'old-access', 600 );
	$fake = fake_reddit( [ AFR_TOKEN => afr_token_route( 'new-access', 'new-refresh' ), 'oauth.reddit.com/api/v1/me' => [ $me_status, [ 'message' => 'no' ] ] ] );
	$url  = Callback::start( $u, 'other-client', App::url( 'callback' ) );
	$err  = Callback::handle( $u, [ 'state' => afr_state_of( $url ), 'code' => 'abc' ] );
	$acct = Account::get( $u );
	$fake->remove();
	check(
		"reconnect failing at /me ($me_status) leaves the old account" . ( 500 === $me_status ? ' and cached token untouched' : ' connected' ),
		'' !== $err && 'connected' === $acct->status && 'cid' === $acct->client_id && 'old-refresh' === $acct->refresh_token
			&& 'olduser' === $acct->username && 'old-access' === get_transient( Account::token_transient( $u ) ),
		[ $err, $acct ]
	);
}
