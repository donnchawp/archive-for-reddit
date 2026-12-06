<?php
/**
 * Privacy and lifecycle checks: only an item's author ever sees it, administrators included; deleting
 * a user deletes their archive; uninstall keeps archives unless told otherwise.
 * Required from smoke.php after archive.php (afr_user(), afr_item(), afr_post()). Runs last: the
 * uninstall check drops the tables.
 */

use ArchiveForReddit\{Archive, Lifecycle, MediaQueue, Plugin, PostTypes, Storage};
use ArchiveForReddit\Jobs\Import;

require_once ABSPATH . 'wp-admin/includes/admin.php';

/** Post ids of the front-end query a visitor's URL query string would run. */
function afr_front_ids( array $request ): array {
	$_SERVER['REQUEST_URI'] = '/?' . http_build_query( $request );
	$_GET                   = $request;
	$wp                     = new WP();
	$wp->parse_request();
	$_GET = [];
	return wp_list_pluck( ( new WP_Query( $wp->query_vars ) )->posts, 'ID' );
}

/** Post ids on the wp-admin Reddit items list, and the HTML of its views and month filter. */
function afr_admin_list(): array {
	global $wp_query, $avail_post_stati;
	$_GET = $_REQUEST = [ 'post_type' => PostTypes::ITEM ];
	set_current_screen( 'edit-' . PostTypes::ITEM );
	$avail_post_stati = wp_edit_posts_query();
	$table = _get_list_table( 'WP_Posts_List_Table', [ 'screen' => 'edit-' . PostTypes::ITEM ] );
	ob_start();
	$table->views();
	$views = ob_get_clean();
	ob_start();
	$table->extra_tablenav( 'top' );
	$months = ob_get_clean();
	$_GET   = $_REQUEST = [];
	return [ wp_list_pluck( $wp_query->posts, 'ID' ), $views, $months ];
}

function afr_media_file( int $user, string $fullname ): string {
	$dir = wp_upload_dir()['basedir'] . "/archive-for-reddit/$user/$fullname";
	wp_mkdir_p( $dir );
	file_put_contents( "$dir/1.jpg", 'jpeg' );
	return "$dir/1.jpg";
}

function afr_count( string $table, int $user ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}afr_$table WHERE user_id = %d", $user ) );
}

/** A per-site user option's key as stored in usermeta on this site. */
function afr_site_key( string $key ): string {
	global $wpdb;
	return $wpdb->get_blog_prefix() . $key;
}

function afr_owned_items( int $user ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND post_author = %d", PostTypes::ITEM, $user ) );
}

$run = '2026-03-01 12:00:00';

// Owner A: a plain subscriber granted the capability. B: an administrator with an item of her own.
$owner = afr_user();
( new WP_User( $owner ) )->add_cap( Plugin::CAP );
$admin = afr_user();
( new WP_User( $admin ) )->set_role( 'administrator' );

$archive = new Archive( $owner );
$archive->record_api( afr_item( 'pva', [ 'title' => 'Secret pva title', 'subreddit' => 'OwnerOnlySub' ] ), 'saved', '2019-05-01 12:00:00', 0 );
$archive->record_api( afr_item( 'pvb' ), 'saved', $run, 1 );
$archive->record_api( afr_item( 'pvc' ), 'saved', $run, 2 );
$item = afr_post( $owner, 't3_pva' );
( new Archive( $admin ) )->record_api( afr_item( 'pvz' ), 'saved', $run, 0 );
$admin_item = afr_post( $admin, 't3_pvz' );

check( 'the owner can read her own item', user_can( $owner, 'read_post', $item->ID ) );
wp_set_current_user( $owner );
check(
	'nobody edits or deletes an item through WordPress, the owner included: the archive is written only by its jobs',
	! current_user_can( 'edit_post', $item->ID ) && ! current_user_can( 'delete_post', $item->ID ),
	[ current_user_can( 'edit_post', $item->ID ), current_user_can( 'delete_post', $item->ID ) ]
);
// The gates wp-admin/edit.php?post_type=… and post.php?action=edit pass before showing anything: the type has a UI, then the capability.
$ui_types = get_post_types( [ 'show_ui' => true ] );
$screens  = [
	'list' => in_array( PostTypes::ITEM, $ui_types, true ) && current_user_can( get_post_type_object( PostTypes::ITEM )->cap->edit_posts ),
	'edit' => in_array( PostTypes::ITEM, $ui_types, true ) && current_user_can( 'edit_post', $item->ID ),
];
check( 'the owner is refused at the wp-admin Reddit items list and edit screens', [ 'list' => false, 'edit' => false ] === $screens, $screens );
wp_set_current_user( 0 );
check( 'admin B can\'t read_post, edit_post or delete_post A\'s item', ! user_can( $admin, 'read_post', $item->ID ) && ! user_can( $admin, 'edit_post', $item->ID ) && ! user_can( $admin, 'delete_post', $item->ID ) );
( new WP_User( $owner ) )->remove_cap( Plugin::CAP );
check( 'the owner can\'t read her items once the capability is taken away', ! user_can( $owner, 'read_post', $item->ID ) );
( new WP_User( $owner ) )->add_cap( Plugin::CAP );

$sub_tax = get_taxonomy( PostTypes::SUBREDDIT );
check( 'admin B can\'t list or search subreddit terms (they name what other users archived)', ! user_can( $admin, $sub_tax->cap->manage_terms ) && ! user_can( $admin, $sub_tax->cap->assign_terms ) );

wp_set_current_user( $admin );
[ $listed, $views, $months ] = afr_admin_list();
check( 'admin B\'s wp-admin list of reddit_item shows none of A\'s items', [ $admin_item->ID ] === $listed, $listed );
check( 'admin B\'s list views count only her own items', str_contains( $views, '(1)' ) && ! preg_match( '/\((?!1\))\d+\)/', $views ), wp_strip_all_tags( $views ) );
check( 'admin B\'s month filter lists only months of her own items', ! str_contains( $months, 'May 2019' ) && str_contains( $months, 'March 2026' ), wp_strip_all_tags( $months ) );
$asked = new WP_Query( [ 'post_type' => PostTypes::ITEM, 'author' => $owner, 'post_status' => 'any', 'posts_per_page' => -1 ] );
check( 'a reddit_item query for A\'s items run as admin B finds nothing', 0 === $asked->found_posts );

$front = afr_front_ids( [ 'p' => $item->ID, 'post_type' => PostTypes::ITEM ] );
$found = afr_front_ids( [ 's' => 'Secret pva title' ] );
wp_set_current_user( 0 );
$front_out = afr_front_ids( [ 'p' => $item->ID ] );
$found_out = afr_front_ids( [ 's' => 'Secret pva title' ] );
check( 'front-end ?p=<id> and ?s=<title> show nothing', [] === $front && [] === $found && [] === $front_out && [] === $found_out, [ $front, $found, $front_out, $found_out ] );

wp_set_current_user( $admin );
$routes = implode( ' ', array_keys( rest_get_server()->get_routes() ) );
$direct = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $item->ID ) );
$search_req = new WP_REST_Request( 'GET', '/wp/v2/search' );
$search_req->set_query_params( [ 'search' => 'Secret pva title' ] );
$search = rest_do_request( $search_req );
check( 'item is not in the REST API', ! str_contains( $routes, 'reddit' ) && 404 === $direct->get_status() && [] === $search->get_data(), [ $direct->get_status(), $search->get_data() ] );
$subtypes = wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_object_subtypes();
check( 'item is not in the posts sitemap provider', ! isset( $subtypes[ PostTypes::ITEM ] ), array_keys( $subtypes ) );
require_once ABSPATH . 'wp-admin/includes/export.php';
ob_start();
export_wp( [ 'content' => 'all' ] );
$wxr = ob_get_clean();
check( 'admin B\'s Tools → Export of all content names no subreddit A archived', str_contains( $wxr, '</channel>' ) && ! str_contains( $wxr, 'OwnerOnlySub' ) && ! str_contains( $wxr, 'reddit_' ), strlen( $wxr ) );
wp_set_current_user( 0 );

// Deleting one item in wp-admin drops what the archive kept about it.
$mq = new MediaQueue( $owner );
$mq->add( 't3_pvb', [ 'https://i.redd.it/pvb.jpg' ] );
$mq->add( 't3_pvc', [ 'https://i.redd.it/pvc.jpg' ] );
$pvb_file = afr_media_file( $owner, 't3_pvb' );
$pvc_file = afr_media_file( $owner, 't3_pvc' );
wp_delete_post( $archive->post_id( 't3_pvb' ), true );
global $wpdb;
$pvb_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}afr_items WHERE user_id = %d AND fullname = 't3_pvb'", $owner ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}afr_media WHERE user_id = %d AND fullname = 't3_pvb'", $owner ) );
check( 'deleting one item removes its bookkeeping and media rows and its images, and nothing else', 0 === $pvb_rows && ! file_exists( $pvb_file ) && file_exists( $pvc_file ) && 2 === afr_count( 'items', $owner ) && 1 === afr_count( 'media', $owner ), [ $pvb_rows, afr_count( 'items', $owner ) ] );

// Deleting A and attributing her content to B.
$archive->set_listing_complete( 'saved', true );
$wpdb->insert( "{$wpdb->prefix}afr_imports", [ 'user_id' => $owner, 'hash' => 'h1', 'imported_at' => $run ] );
$owner_dir = wp_upload_dir()['basedir'] . "/archive-for-reddit/$owner";
$admin_dir = dirname( afr_media_file( $admin, 't3_pvz' ) );
/** An autosave of the item, as the edit screen would make one; made directly if the screen can't. */
function afr_autosave( WP_Post $post ): int {
	wp_set_current_user( (int) $post->post_author );
	$id = wp_create_post_autosave( [ 'post_ID' => $post->ID, 'post_type' => $post->post_type, 'post_title' => 'Edited ' . $post->post_title, 'post_content' => 'Edited text' ] );
	if ( ! is_int( $id ) || ! $id ) {
		$id = (int) _wp_put_post_revision( [ 'ID' => $post->ID, 'post_title' => 'Edited ' . $post->post_title, 'post_content' => 'Edited text', 'post_author' => $post->post_author ], true );
	}
	wp_set_current_user( 0 );
	return (int) $id;
}

function afr_revisions_of( array $post_ids ): int {
	global $wpdb;
	$in = implode( ',', array_map( 'intval', $post_ids ) ?: [ 0 ] );
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'revision' AND post_parent IN ($in)" );
}

$owner_items = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s AND post_author = %d", PostTypes::ITEM, $owner ) );
$autosaved   = afr_autosave( get_post( $owner_items[0] ) );
update_user_option( $owner, Archive::BACKLOG_CURSOR_META, 42 );
wp_delete_user( $owner, $admin );
check( 'deleting a user removes the backlog cursor', ! metadata_exists( 'user', $owner, afr_site_key( Archive::BACKLOG_CURSOR_META ) ) );
check( 'deleting A leaves no autosave of her items to reassign to B', $autosaved > 0 && 0 === afr_revisions_of( $owner_items ) && ! get_post( $autosaved ), [ $autosaved, afr_revisions_of( $owner_items ) ] );
$left = afr_count( 'items', $owner ) + afr_count( 'media', $owner ) + afr_count( 'listing_state', $owner ) + afr_count( 'imports', $owner );
check(
	'deleting A with reassign to B deletes A\'s items instead of reassigning them',
	1 === afr_owned_items( $admin ) && 0 === afr_owned_items( $owner ) && 0 === $left && ! file_exists( $owner_dir ) && is_dir( $admin_dir ) && 1 === afr_count( 'items', $admin ),
	[ afr_owned_items( $admin ), $left, file_exists( $owner_dir ) ]
);

// Leaving a site ends the archive there, so the scan position goes too.
$leaver = afr_user();
update_user_option( $leaver, Archive::BACKLOG_CURSOR_META, 42 );
do_action( 'remove_user_from_blog', $leaver, get_current_blog_id(), 0 ); // The function itself is multisite-only; this is the hook it fires.
check( 'removing a user from a site removes the backlog cursor', ! metadata_exists( 'user', $leaver, afr_site_key( Archive::BACKLOG_CURSOR_META ) ) );

// Per-site state is a user option (stored under this site's prefix), so another site of a network never reads it.
$site_user = afr_user();
( new Archive( $site_user ) )->set_backlog_cursor( 42 );
Import::queue( $site_user, afr_export_zip() );
$halt = function () {
	static $n = 0;
	if ( $n++ >= 1 ) {
		throw new RuntimeException( 'stop' );
	}
	return 0.0;
};
$rows   = "id,permalink\n" . implode( "\n", array_map( fn( $i ) => "s$i,https://www.reddit.com/r/pics/comments/s$i/t/", range( 1, 150 ) ) ) . "\n";
$queued = Import::queue( $site_user, afr_export_zip( [ 'saved_posts.csv' => $rows ] ) );
afr_throws( fn() => ( new Import( new Archive( $site_user ), $site_user, $halt ) )->run( $queued, 100.0 ) );
$site_keys = [ Archive::BACKLOG_CURSOR_META, Import::PENDING_META, Import::PROGRESS_META ];
$stored    = [];
foreach ( $site_keys as $key ) {
	$stored[ $key ] = [ 'site' => metadata_exists( 'user', $site_user, afr_site_key( $key ) ), 'network' => metadata_exists( 'user', $site_user, $key ) ];
}
check(
	'the backlog cursor, import queue and import progress are stored for this site only, not as network-wide user meta',
	array_fill_keys( $site_keys, [ 'site' => true, 'network' => false ] ) === $stored && 42 === ( new Archive( $site_user ) )->backlog_cursor() && 2 === count( Import::pending( $site_user ) ),
	$stored
);
Lifecycle::delete_user_archive( $site_user );
$left = array_filter( $site_keys, fn( $key ) => metadata_exists( 'user', $site_user, afr_site_key( $key ) ) );
check( 'deleting a user\'s archive on a site clears that site\'s cursor, queue and progress', [] === $left, $left );

// Upgrading: state an earlier version kept as plain user meta moves to the site's key, and the site's administrators get
// the capability on the site's first init (network activation only activates on the main site).
$legacy = afr_user();
update_user_meta( $legacy, Archive::BACKLOG_CURSOR_META, 7 );
get_role( 'administrator' )->remove_cap( Plugin::CAP );
delete_option( Storage::VERSION_OPTION );
Storage::install();
check(
	'an upgrade moves a backlog cursor kept as plain user meta to this site\'s key',
	7 === (int) get_user_meta( $legacy, afr_site_key( Archive::BACKLOG_CURSOR_META ), true ) && ! metadata_exists( 'user', $legacy, Archive::BACKLOG_CURSOR_META ) && 7 === ( new Archive( $legacy ) )->backlog_cursor()
);
check( 'a site\'s first init grants its administrators the capability', (bool) get_role( 'administrator' )->has_cap( Plugin::CAP ) );

// Uninstall, both ways. Last: it drops the tables.
delete_option( Plugin::OPTION_REMOVE_ON_UNINSTALL );
update_user_meta( $admin, 'afr_account', [ 'refresh_token' => 'x' ] );
set_transient( 'afr_token_' . $admin, 'acc', 3600 );
ArchiveForReddit\Runner::schedule( $admin );
$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->options, [ 'option_name' => ArchiveForReddit\Runner::lock_key( $admin ), 'option_value' => (string) ( time() + 100 ), 'autoload' => 'no' ] );
Lifecycle::uninstall();
check( 'uninstall clears cron events and run locks even when the data is kept', false === wp_next_scheduled( ArchiveForReddit\Runner::HOOK, [ $admin ] ) && null === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", ArchiveForReddit\Runner::lock_key( $admin ) ) ) );
$login_kept = [ 'refresh_token' => 'x' ] === get_user_meta( $admin, 'afr_account', true ) && 'acc' === get_transient( 'afr_token_' . $admin );
$kept = 1 === afr_owned_items( $admin ) && 1 === afr_count( 'items', $admin ) && is_dir( $admin_dir );
update_option( Plugin::OPTION_REMOVE_ON_UNINSTALL, 1 );
$bystander = afr_user(); // No Reddit login: only the key sweep can find her cursor.
update_user_option( $bystander, Archive::BACKLOG_CURSOR_META, 42 );
$admin_autosave = afr_autosave( $admin_item );
Lifecycle::uninstall();
$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'afr_' ) . '%' ) );
$terms  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->term_taxonomy WHERE taxonomy LIKE 'reddit\\_%'" );
check(
	'uninstall keeps archives unless remove-on-uninstall is set',
	$kept && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s", PostTypes::ITEM ) ) && [] === $tables && 0 === $terms && $admin_autosave > 0 && ! get_post( $admin_autosave )
		&& ! file_exists( wp_upload_dir()['basedir'] . '/archive-for-reddit' ) && false === get_option( Plugin::OPTION_REMOVE_ON_UNINSTALL ) && ! get_role( 'administrator' )->has_cap( Plugin::CAP ),
	[ $kept, $tables, $terms ]
);
check(
	'uninstall removes Reddit logins and cached tokens only when remove-on-uninstall is set',
	$login_kept && '' === get_user_meta( $admin, 'afr_account', true ) && false === get_transient( 'afr_token_' . $admin )
);
check( 'uninstall removes the backlog cursor for every user', ! metadata_exists( 'user', $bystander, afr_site_key( Archive::BACKLOG_CURSOR_META ) ) );
