<?php
/**
 * Storage checks: items as private posts, export marks, fills and the media queue.
 * Required from smoke.php, which provides check() and a loaded WordPress.
 */

use ArchiveForReddit\{Archive, Item, MediaQueue, PostTypes, SortDate};
use ArchiveForReddit\Export\ExportRef;

function afr_user(): int {
	static $n = 0;
	++$n;
	return (int) wp_insert_user( [ 'user_login' => 'afr' . $n . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => "afr$n@example.test" ] );
}

function afr_item( string $id, array $over = [], string $kind = 't3' ): Item {
	$data = array_merge(
		[
			'name'        => "{$kind}_$id",
			'subreddit'   => 'AskIreland',
			'author'      => 'dave',
			'title'       => "Title $id",
			'selftext'    => "Text $id",
			'url'         => "https://www.reddit.com/r/AskIreland/comments/$id/title_$id/",
			'permalink'   => "/r/AskIreland/comments/$id/title_$id/",
			'created_utc' => 1700000000,
		],
		$over
	);
	return Item::from_child( [ 'kind' => $kind, 'data' => $data ] );
}

function afr_post( int $user, string $fullname ): ?WP_Post {
	$id = ( new Archive( $user ) )->post_id( $fullname );
	return $id ? get_post( $id ) : null;
}

function afr_row( int $user, string $fullname ): ?object {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}afr_items WHERE user_id = %d AND fullname = %s", $user, $fullname ) );
}

function afr_terms( int $post_id, string $taxonomy ): array {
	$names = wp_get_object_terms( $post_id, $taxonomy, [ 'fields' => 'names' ] );
	sort( $names );
	return $names;
}

$run = '2026-03-01 12:00:00';

// Post type and taxonomies stay private.
$pt = get_post_type_object( PostTypes::ITEM );
check( 'reddit_item is registered and not public anywhere', $pt && ! $pt->public && ! $pt->publicly_queryable && $pt->exclude_from_search && ! $pt->show_in_rest && ! $pt->show_in_nav_menus && ! post_type_supports( PostTypes::ITEM, 'revisions' ) );
$tax_ok = true;
foreach ( [ PostTypes::SUBREDDIT, PostTypes::SOURCE, PostTypes::KIND ] as $tax ) {
	$obj     = get_taxonomy( $tax );
	$tax_ok = $tax_ok && $obj && ! $obj->public && ! $obj->show_in_rest;
}
check( 'taxonomies are registered and not public or in REST', $tax_ok );

$u = afr_user();
$a = new Archive( $u );
$new = $a->record_api( afr_item( 'aaa' ), 'saved', $run, 0 );
$p   = afr_post( $u, 't3_aaa' );
check(
	'api item becomes a private reddit_item owned by the user with subreddit, source and kind terms',
	$new && $p && PostTypes::ITEM === $p->post_type && 'private' === $p->post_status && (int) $p->post_author === $u
		&& 'Title aaa' === $p->post_title && 'Text aaa' === $p->post_content
		&& [ 'AskIreland' ] === afr_terms( $p->ID, PostTypes::SUBREDDIT ) && [ 'saved' ] === afr_terms( $p->ID, PostTypes::SOURCE ) && [ 'post' ] === afr_terms( $p->ID, PostTypes::KIND )
		&& '2026-03-01 12:00:00' === $p->post_date_gmt && 'https://www.reddit.com/r/AskIreland/comments/aaa/title_aaa/' === get_post_meta( $p->ID, '_afr_permalink', true ),
	$p
);
check( 'recording the same item for the same source again is not new', false === $a->record_api( afr_item( 'aaa' ), 'saved', '2026-03-02 12:00:00', 0 ) );
check( 'a second source on a known item adds the source', true === $a->record_api( afr_item( 'aaa' ), 'upvoted', '2026-03-02 12:00:00', 0 ) && [ 'saved', 'upvoted' ] === afr_terms( $p->ID, PostTypes::SOURCE ) );
check( 'the earliest api sort time wins', '2026-03-01 12:00:00' === get_post( $p->ID )->post_date_gmt );

$u2 = afr_user();
( new Archive( $u2 ) )->record_api( afr_item( 'aaa' ), 'saved', $run, 0 );
$p2 = afr_post( $u2, 't3_aaa' );
check( 'a second user archiving the same fullname gets their own post', $p2 && $p2->ID !== $p->ID && (int) $p2->post_author === $u2 && null === afr_post( $u2, 't3_nope' ) );

// Tombstones.
$a->record_api( afr_item( 'ttt' ), 'saved', $run, 1 );
$a->record_api( afr_item( 'ttt', [ 'author' => '[deleted]', 'selftext' => '[removed]', 'title' => '' ] ), 'upvoted', $run, 1 );
$pt1 = afr_post( $u, 't3_ttt' );
check( 'tombstone from the API keeps archived title and text', 'Title ttt' === $pt1->post_title && 'Text ttt' === $pt1->post_content && 'dave' === get_post_meta( $pt1->ID, '_afr_author', true ), $pt1 );

$bare = new ExportRef( 't3_bbb', 'post', 'saved', 'https://www.reddit.com/r/Cork/comments/bbb/lovely_old_pub/' );
check( 'export mark creates a bare link with slug title, subreddit term and post_date 1971-01-01', true === $a->mark_exported( $bare, '2026-03-05 10:00:00' ) );
$pb = afr_post( $u, 't3_bbb' );
check(
	'bare link has slug title, subreddit and source terms, and sorts last',
	$pb && 'lovely old pub' === $pb->post_title && [ 'Cork' ] === afr_terms( $pb->ID, PostTypes::SUBREDDIT ) && [ 'saved' ] === afr_terms( $pb->ID, PostTypes::SOURCE )
		&& str_starts_with( $pb->post_date_gmt, '1971-01-01' ) && 'private' === $pb->post_status && '' === $pb->post_content && 0 === (int) afr_row( $u, 't3_bbb' )->filled,
	$pb
);
check( 'marking a known bare link again inserts nothing', false === $a->mark_exported( $bare, '2026-03-06 10:00:00' ) );

// Export mark on an existing item.
$u3     = afr_user();
$a3     = new Archive( $u3 );
$a3->record_api( afr_item( 'ccc' ), 'saved', $run, 5 );
$ex3    = new ExportRef( 't3_ccc', 'post', 'upvoted', 'https://www.reddit.com/r/AskIreland/comments/ccc/title_ccc/' );
$made   = $a3->mark_exported( $ex3, '2026-03-05 10:00:00' );
$pc     = afr_post( $u3, 't3_ccc' );
check(
	'export mark on an existing item adds the source and doesn\'t move post_date',
	false === $made && [ 'saved', 'upvoted' ] === afr_terms( $pc->ID, PostTypes::SOURCE ) &&'2026-03-01 11:59:55' === $pc->post_date_gmt,
	[ $made, $pc->post_date_gmt ]
);
check( 'export mark does not count as api first-seen', true === $a3->record_api( afr_item( 'ccc' ), 'upvoted', '2026-03-09 00:00:00', 0 ) && '2026-03-01 11:59:55' === get_post( $pc->ID )->post_date_gmt );

// Same-run ordering.
$u4 = afr_user();
$a4 = new Archive( $u4 );
foreach ( [ 'p0', 'p1', 'p2' ] as $i => $id ) {
	$a4->record_api( afr_item( $id, [ 'created_utc' => 1700000000 + $i ] ), 'upvoted', $run, $i );
}
$dates = array_map( fn( $id ) => afr_post( $u4, "t3_$id" )->post_date_gmt, [ 'p0', 'p1', 'p2' ] );
check( 'same-run items keep listing order', $dates[0] > $dates[1] && $dates[1] > $dates[2], $dates );

// API sightings.
$u5 = afr_user();
$a5 = new Archive( $u5 );
$a5->mark_exported( new ExportRef( 't3_kkk', 'post', 'saved', 'https://www.reddit.com/r/x/comments/kkk/k/' ), '2026-03-05 10:00:00' );
$a5->record_api( afr_item( 'lll' ), 'saved', $run, 0 );
check( 'an export mark is not an API sighting', null === afr_row( $u5, 't3_kkk' )->saved_first_seen && null !== afr_row( $u5, 't3_lll' )->saved_first_seen && null === afr_row( $u5, 't3_lll' )->upvoted_first_seen );

// Fill.
$a5->record_api( afr_item( 'fff' ), 'saved', $run, 3 );
$d0 = afr_post( $u5, 't3_fff' )->post_date_gmt;
$a5->fill( afr_item( 'fff', [ 'selftext' => 'Edited text', 'title' => 'Edited title' ] ) );
$pf = afr_post( $u5, 't3_fff' );
check(
	'fill stores content without changing first-seen or post_date of an api item',
	$d0 === $pf->post_date_gmt && 'Edited text' === $pf->post_content && $run === afr_row( $u5, 't3_fff' )->saved_first_seen,
	[ $d0, $pf->post_date_gmt, afr_row( $u5, 't3_fff' ) ]
);
check( 'bare_links lists unfilled items', [ 't3_kkk' ] === $a5->bare_links( 10 ) );
$a5->fill( afr_item( 'kkk', [ 'created_utc' => 1650000000, 'subreddit' => 'Cork', 'title' => 'Real title', 'selftext' => 'Real text' ] ) );
$pk = afr_post( $u5, 't3_kkk' );
check(
	'fill of a bare link sets post_date to the posting date',
	'2022-04-15 05:20:00' === $pk->post_date_gmt && 'Real title' === $pk->post_title && 'Real text' === $pk->post_content && 1 === (int) afr_row( $u5, 't3_kkk' )->filled && [] === $a5->bare_links( 10 ),
	$pk
);
$a5->mark_exported( new ExportRef( 't3_ddd', 'post', 'saved', 'https://www.reddit.com/r/x/comments/ddd/d/' ), '2026-03-05 10:00:00' );
$a5->fill( afr_item( 'ddd', [ 'author' => '[deleted]', 'selftext' => '[removed]', 'title' => 'Tomb title' ] ) );
check( 'tombstone fills a bare link', 1 === (int) afr_row( $u5, 't3_ddd' )->filled && 'Tomb title' === afr_post( $u5, 't3_ddd' )->post_title && [] === $a5->bare_links( 10 ) );

$a5->mark_exported( new ExportRef( 't3_eee', 'post', 'saved', 'https://www.reddit.com/r/x/comments/eee/e/' ), '2026-03-05 10:00:00' );
for ( $i = 0; $i < 3; $i++ ) {
	$listed = in_array( 't3_eee', $a5->bare_links( 10 ), true );
	$a5->fill_failed( 't3_eee' );
}
check( 'fill_failed three times drops the item from bare_links', $listed && ! in_array( 't3_eee', $a5->bare_links( 10 ), true ) && 0 === (int) afr_row( $u5, 't3_eee' )->filled );

// Listing state and image queue rules.
check( 'listing_complete defaults false and round-trips per source', ! $a5->listing_complete( 'saved' ) && ( $a5->set_listing_complete( 'saved', true ) || true ) && $a5->listing_complete( 'saved' ) && ! $a5->listing_complete( 'upvoted' ) && ( $a5->set_listing_complete( 'saved', false ) || true ) && ! $a5->listing_complete( 'saved' ) );
$a5->mark_exported( new ExportRef( 't3_up1', 'post', 'upvoted', 'https://www.reddit.com/r/x/comments/up1/u/' ), '2026-03-05 10:00:00' );
check(
	'imported upvotes queue images only when the setting is on; saved and api items always do',
	! Archive::queues_images( afr_row( $u5, 't3_up1' ), false ) && Archive::queues_images( afr_row( $u5, 't3_up1' ), true ) && Archive::queues_images( afr_row( $u5, 't3_ddd' ), false ) && Archive::queues_images( afr_row( $u5, 't3_lll' ), false )
);

// Media queue.
$u6 = afr_user();
( new Archive( $u6 ) )->record_api( afr_item( 'mmm' ), 'saved', $run, 0 );
$mq = new MediaQueue( $u6 );
$mq->add( 't3_mmm', [ 'https://i.redd.it/1.jpg', 'https://i.redd.it/2.jpg' ] );
$mq->add( 't3_mmm', [ 'https://i.redd.it/2.jpg', 'https://i.redd.it/3.jpg' ] );
$pend = $mq->pending( 10 );
$ns   = array_map( fn( $r ) => [ (int) $r->n, $r->url ], $pend );
check( 'media slot n isn\'t reused after a url is added later', [ [ 1, 'https://i.redd.it/1.jpg' ], [ 2, 'https://i.redd.it/2.jpg' ], [ 3, 'https://i.redd.it/3.jpg' ] ] === $ns, $ns );
check( 'adding images flags the item as having images', '1' === (string) get_post_meta( afr_post( $u6, 't3_mmm' )->ID, '_afr_has_images', true ) );
// Otherwise the gallery counts an item it then shows no image for.
$u6n    = afr_user();
$sneaky = afr_item( 'nnn', [ 'url' => 'javascript://i.redd.it/%0Aalert(1)//x.jpg' ] );
( new Archive( $u6n ) )->record_api( $sneaky, 'saved', $run, 0 );
( new MediaQueue( $u6n ) )->add_from( 't3_nnn', $sneaky->raw );
check(
	'an item whose only image address is not http(s) queues nothing and is not flagged as having images',
	[] === ( new MediaQueue( $u6n ) )->rows_for( [ 't3_nnn' ] ) && ! metadata_exists( 'post', afr_post( $u6n, 't3_nnn' )->ID, '_afr_has_images' ),
	( new MediaQueue( $u6n ) )->rows_for( [ 't3_nnn' ] )
);
$mq->done( (int) $pend[0]->id, "$u6/t3_mmm/1.jpg" );
for ( $i = 0; $i < 3; $i++ ) {
	$mq->failed_attempt( (int) $pend[1]->id );
}
$left = array_map( fn( $r ) => (int) $r->n, $mq->pending( 10 ) );
global $wpdb;
check( 'media done and three failed attempts leave only the untouched url pending', [ 3 ] === $left && 'failed' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}afr_media WHERE id = %d", $pend[1]->id ) ) && "$u6/t3_mmm/1.jpg" === $wpdb->get_var( $wpdb->prepare( "SELECT local_path FROM {$wpdb->prefix}afr_media WHERE id = %d", $pend[0]->id ) ), $left );
$mq->add( 't3_mmm', [ 'https://i.redd.it/4.jpg' ] );
$mq->failed_attempt( (int) $pend[2]->id );
check( 'one failed attempt keeps the url pending and later slots continue after the highest n', [ 3, 4 ] === array_map( fn( $r ) => (int) $r->n, $mq->pending( 10 ) ) );

/** Deletes an item's post the way the plugin can't see: while it was inactive, or straight from the database. */
function afr_vanish_post( int $post_id ): void {
	global $wpdb;
	clean_post_cache( $post_id );
	$wpdb->delete( $wpdb->posts, [ 'ID' => $post_id ] );
}

// A post deleted behind the plugin's back must not break the next write that touches its item.
$u7 = afr_user();
$a7 = new Archive( $u7 );
$a7->record_api( afr_item( 'del1' ), 'saved', $run, 0 );
afr_vanish_post( $a7->post_id( 't3_del1' ) );
$a7->mark_exported( new ExportRef( 't3_del1', 'post', 'upvoted', 'https://www.reddit.com/r/AskIreland/comments/del1/title_del1/' ), '2026-03-05 10:00:00' );
$pd = afr_post( $u7, 't3_del1' );
check( 'export mark on an item whose post vanished recreates the post', $pd && 'Title del1' === $pd->post_title && 'private' === $pd->post_status && (int) $pd->post_author === $u7 && [ 'saved', 'upvoted' ] === afr_terms( $pd->ID, PostTypes::SOURCE ), $pd );

$a7->record_api( afr_item( 'del2' ), 'saved', $run, 0 );
afr_vanish_post( $a7->post_id( 't3_del2' ) );
$a7->record_api( afr_item( 'del2', [ 'author' => '[deleted]', 'selftext' => '[removed]', 'title' => '' ] ), 'upvoted', $run, 0 );
$pd2 = afr_post( $u7, 't3_del2' );
check( 'api tombstone on an item whose post vanished recreates the post', $pd2 && 'Title del2' === $pd2->post_title && 'Text del2' === $pd2->post_content, $pd2 );

$a7->mark_exported( new ExportRef( 't1_del3', 'comment', 'saved', '' ), '2026-03-05 10:00:00' );
afr_vanish_post( $a7->post_id( 't1_del3' ) );
$a7->mark_exported( new ExportRef( 't1_del3', 'comment', 'upvoted', '' ), '2026-03-05 10:00:00' );
check( 'a vanished bare comment with no permalink is recreated titled by its fullname', 't1_del3' === afr_post( $u7, 't1_del3' )->post_title );
