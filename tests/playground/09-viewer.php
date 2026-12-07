<?php
/**
 * Viewer checks: what a user sees on the archive page, how it pages, filters and escapes.
 * Required from smoke.php after 01-archive.php (afr_user(), afr_item()) and before 12-privacy.php.
 */

use ArchiveForReddit\{Archive, MediaQueue, Plugin, PostTypes, Query, ViewState};
use ArchiveForReddit\Export\ExportRef;

/** The viewer page as the user sees it, for the query arguments. */
function afr_view( int $user, array $get = [] ): string {
	global $wp_app_route;
	// What the router sets before it includes a template; app assets are printed by the app's scope.
	$wp_app_route = [ 'app_path' => ArchiveForReddit\App::URL_PATH ];
	// Every render adds its assets to those hooks; start each one clean, as a separate request would.
	remove_all_actions( 'wp_app_head_styles_reddit_archive' );
	remove_all_actions( 'wp_app_body_close_reddit_archive' );
	wp_scripts()->done = array_diff( wp_scripts()->done, [ 'afr-viewer' ] );
	wp_set_current_user( 0 );
	wp_set_current_user( $user );
	$_GET = $get;
	ob_start();
	include ARCHIVE_FOR_REDDIT_DIR . 'templates/index.php';
	$html = (string) ob_get_clean();
	$_GET = [];
	return $html;
}

function afr_viewer_user(): int {
	$user = afr_user();
	get_userdata( $user )->add_cap( Plugin::CAP );
	return $user;
}

function afr_state( array $get = [] ): ViewState {
	return ViewState::from_query( $get );
}

/** Page of the user's items for the query arguments: ids are the fullnames. */
function afr_viewer_page( int $user, array $get = [] ): object {
	wp_set_current_user( 0 );
	wp_set_current_user( $user );
	return Query::page( $user, afr_state( $get ) );
}

function afr_fullnames( object $page ): array {
	return array_map( fn( $i ) => $i->fullname, $page->items );
}

$run = '2026-03-01 12:00:00';

// Own items and counts only.
$va = afr_viewer_user();
$vb = afr_viewer_user();
$arc_a = new Archive( $va );
$arc_b = new Archive( $vb );
foreach ( [ 'v1' => 'saved', 'v2' => 'saved', 'v3' => 'upvoted' ] as $id => $source ) {
	$arc_a->record_api( afr_item( $id, [ 'title' => "Mine $id", 'subreddit' => 'Mine' ] ), $source, $run, (int) substr( $id, 1 ) );
}
$arc_b->record_api( afr_item( 'v1', [ 'title' => 'Theirs v1', 'subreddit' => 'Theirs' ] ), 'saved', $run, 0 );
$arc_b->record_api( afr_item( 'v9', [ 'title' => 'Theirs v9', 'subreddit' => 'Theirs' ] ), 'upvoted', $run, 1 );
$page_a = afr_viewer_page( $va );
$html_a = afr_view( $va );
wp_set_current_user( $va );
check(
	'user sees only their own items and counts, newest first',
	3 === $page_a->total && [ 't3_v1', 't3_v2', 't3_v3' ] === afr_fullnames( $page_a )
		&& [ [ 'Mine', 3 ] ] === Query::facets( $va, afr_state(), 'sub' )
		&& [ [ 'saved', 2 ], [ 'upvoted', 1 ] ] === Query::facets( $va, afr_state(), 'source' )
		&& str_contains( $html_a, 'Mine v2' ) && ! str_contains( $html_a, 'Theirs' ),
	[ afr_fullnames( $page_a ), Query::facets( $va, afr_state(), 'sub' ) ]
);
check( 'another administrator does not see the items', 0 === afr_viewer_page( $vb, [ 'sub' => 'Mine' ] )->total && ! str_contains( afr_view( $vb ), 'Mine v1' ) );

// Paging.
$vp  = afr_viewer_user();
$arc = new Archive( $vp );
for ( $i = 0; $i < 51; $i++ ) {
	$arc->record_api( afr_item( sprintf( 'p%02d', $i ), [ 'subreddit' => 'Paged' ] ), 'saved', $run, $i );
}
$last = afr_viewer_page( $vp, [ 'pg' => '999' ] );
$first = afr_viewer_page( $vp );
check(
	'page 999 clamps to the last page',
	2 === $last->page && 2 === $last->pages && 51 === $last->total && [ 't3_p50' ] === afr_fullnames( $last ) && 50 === count( $first->items ) && 1 === $first->page,
	[ $last->page, $last->pages, count( $last->items ) ]
);
check( 'pager links to the next page and keeps the filters', str_contains( afr_view( $vp, [ 'sub' => 'Paged' ] ), 'pg=2' ) && str_contains( afr_view( $vp, [ 'sub' => 'Paged' ] ), 'sub=Paged' ) );

// A search with characters that mean something in a query string survives every link on the page.
$vq  = afr_viewer_user();
$arc = new Archive( $vq );
$hard = 'c++ & 100% #x';
for ( $i = 0; $i < 51; $i++ ) {
	$arc->record_api( afr_item( sprintf( 'q%02d', $i ), [ 'title' => "About $hard $i" ] ), 'saved', $run, $i );
}
$hard_html = afr_view( $vq, [ 'q' => $hard ] );
preg_match_all( '/<a [^>]*href="([^"]+)"/', substr( $hard_html, (int) strpos( $hard_html, '<div class="afr">' ) ), $hrefs );
$bad_links = [];
$with_q    = 0;
foreach ( $hrefs[1] as $href ) {
	parse_str( (string) wp_parse_url( html_entity_decode( $href ), PHP_URL_QUERY ), $args );
	if ( isset( $args['q'] ) ) {
		++$with_q;
		if ( $hard !== $args['q'] ) {
			$bad_links[] = $href;
		}
	}
}
check( 'pager, facet and view links reproduce a search with &, +, % and #', $with_q >= 6 && ! $bad_links, [ $with_q, $bad_links ] );

// Search.
$vs  = afr_viewer_user();
$arc = new Archive( $vs );
$arc->record_api( afr_item( 's1', [ 'title' => 'Cork chipper', 'selftext' => 'nothing' ] ), 'saved', $run, 0 );
$arc->record_api( afr_item( 's2', [ 'title' => 'Other', 'selftext' => 'a night in CORK city' ] ), 'saved', $run, 1 );
$arc->record_api( afr_item( 's3', [ 'title' => 'Dublin', 'selftext' => 'nothing' ] ), 'saved', $run, 2 );
$found = afr_viewer_page( $vs, [ 'q' => 'cork' ] );
wp_set_current_user( $vs );
check(
	'search matches title and text case-insensitively',
	[ 't3_s1', 't3_s2' ] === afr_fullnames( $found ) && 2 === $found->total && [ [ 'AskIreland', 2 ] ] === Query::facets( $vs, afr_state( [ 'q' => 'cork' ] ), 'sub' ),
	afr_fullnames( $found )
);

// Subreddit case.
$vc  = afr_viewer_user();
$arc = new Archive( $vc );
$arc->record_api( afr_item( 'c1', [ 'subreddit' => 'Cork' ] ), 'saved', $run, 0 );
$arc->record_api( afr_item( 'c2', [ 'subreddit' => 'cork' ] ), 'saved', $run, 1 );
$arc->record_api( afr_item( 'c3', [ 'subreddit' => 'cork' ] ), 'saved', $run, 2 );
wp_set_current_user( $vc );
check( 'subreddit Cork and cork are separate facets', [ [ 'cork', 2 ], [ 'Cork', 1 ] ] === Query::facets( $vc, afr_state(), 'sub' ), Query::facets( $vc, afr_state(), 'sub' ) );
check(
	'filtering by one of them shows only its items',
	[ 't3_c1' ] === afr_fullnames( afr_viewer_page( $vc, [ 'sub' => 'Cork' ] ) ) && [ 't3_c2', 't3_c3' ] === afr_fullnames( afr_viewer_page( $vc, [ 'sub' => 'cork' ] ) )
);

// Facets ignore their own filter and apply the others.
$vf  = afr_viewer_user();
$arc = new Archive( $vf );
$arc->record_api( afr_item( 'f1', [ 'subreddit' => 'One' ] ), 'saved', $run, 0 );
$arc->record_api( afr_item( 'f2', [ 'subreddit' => 'Two' ] ), 'upvoted', $run, 1 );
$arc->record_api( afr_item( 'f3', [ 'subreddit' => 'Two', 'body' => 'hi', 'author' => 'x', 'name' => 't1_f3' ], 't1' ), 'saved', $run, 2 );
wp_set_current_user( $vf );
check(
	'a facet counts within the other filters and ignores its own',
	[ [ 'saved', 2 ], [ 'upvoted', 1 ] ] === Query::facets( $vf, afr_state( [ 'source' => 'saved' ] ), 'source' )
		&& [ [ 'Two', 1 ] ] === Query::facets( $vf, afr_state( [ 'source' => 'saved', 'kind' => 'comment' ] ), 'sub' ),
	Query::facets( $vf, afr_state( [ 'source' => 'saved', 'kind' => 'comment' ] ), 'sub' )
);

// Gallery.
$vg  = afr_viewer_user();
$arc = new Archive( $vg );
$arc->record_api( afr_item( 'g1', [ 'title' => 'With picture' ] ), 'saved', $run, 0 );
$arc->record_api( afr_item( 'g2', [ 'title' => 'Text only' ] ), 'saved', $run, 1 );
$arc->record_api( afr_item( 'g3', [ 'title' => 'Two pictures' ] ), 'saved', $run, 2 );
( new MediaQueue( $vg ) )->add( 't3_g1', [ 'https://i.redd.it/a.jpg' ] );
( new MediaQueue( $vg ) )->add( 't3_g3', [ 'https://i.redd.it/b.jpg', 'https://i.redd.it/c.jpg' ] );
$gallery = afr_viewer_page( $vg, [ 'view' => 'gallery' ] );
wp_set_current_user( $vg );
check(
	'gallery lists only items with images',
	[ 't3_g1', 't3_g3' ] === afr_fullnames( $gallery ) && 3 === afr_viewer_page( $vg )->total && [ [ 'saved', 2 ] ] === Query::facets( $vg, afr_state( [ 'view' => 'gallery' ] ), 'source' ),
	afr_fullnames( $gallery )
);
check(
	'an image not downloaded shows its original URL and a downloaded one its served copy',
	[ 'https://i.redd.it/b.jpg', 'https://i.redd.it/c.jpg' ] === $gallery->items[1]->images && ! str_contains( implode( '', $gallery->items[0]->images ), '/image/' ),
	$gallery->items[1]->images
);
$queue = new MediaQueue( $vg );
$queue->done( (int) afr_media_row( $vg, 't3_g1' )->id, "$vg/t3_g1/1.jpg" );
check( 'a downloaded image is served through the plugin', [ ArchiveForReddit\ImageServer::url( "$vg/t3_g1/1.jpg" ) ] === afr_viewer_page( $vg, [ 'view' => 'gallery' ] )->items[0]->images );
// A media address that isn't http(s) is never rendered or handed to the script.
$arc->record_api( afr_item( 'g4', [ 'title' => 'Sneaky' ] ), 'saved', $run, 3 );
( new MediaQueue( $vg ) )->add( 't3_g4', [ 'javascript://i.redd.it/%0Aalert(1)//x.jpg', 'data:text/html,hi', 'https://i.redd.it/ok.jpg' ] );
$sneaky      = [ afr_view( $vg ), afr_view( $vg, [ 'view' => 'gallery' ] ) ];
$sneaky_item = array_values( array_filter( afr_viewer_page( $vg )->items, fn( $i ) => 't3_g4' === $i->fullname ) )[0];
check(
	'a media URL that is not http(s) is dropped everywhere',
	[ 'https://i.redd.it/ok.jpg' ] === $sneaky_item->images && ! preg_match( '/javascript|data:text/i', $sneaky[0] . $sneaky[1] ) && str_contains( $sneaky[0], 'ok.jpg' ),
	$sneaky_item->images
);
// An image that failed to download still shows its original address.
$failed_id = (int) afr_media_row( $vg, 't3_g3', 2 )->id;
$queue->failed_attempt( $failed_id );
$queue->failed_attempt( $failed_id );
$queue->failed_attempt( $failed_id );
$g3 = array_values( array_filter( afr_viewer_page( $vg, [ 'view' => 'gallery' ] )->items, fn( $i ) => 't3_g3' === $i->fullname ) )[0];
check( 'an image whose download failed shows its original URL', 'failed' === afr_media_row( $vg, 't3_g3', 2 )->status && [ 'https://i.redd.it/b.jpg', 'https://i.redd.it/c.jpg' ] === $g3->images, $g3->images );
$gallery_html = afr_view( $vg, [ 'view' => 'gallery' ] );
check( 'gallery page shows a tile per item with images and none for text-only items', str_contains( $gallery_html, 'With picture' ) && str_contains( $gallery_html, 'Two pictures' ) && ! str_contains( $gallery_html, 'Text only' ) );

// Bare link.
$vl  = afr_viewer_user();
$arc = new Archive( $vl );
$arc->mark_exported( new ExportRef( 't3_bbb', 'post', 'saved', 'https://www.reddit.com/r/Cork/comments/bbb/lovely_old_pub/' ), '2026-03-05 10:00:00' );
$bare_html = afr_view( $vl );
$bare_card = (string) substr( $bare_html, (int) strpos( $bare_html, '<article' ), (int) strpos( $bare_html, '</article>' ) - (int) strpos( $bare_html, '<article' ) );
check(
	'bare link renders with Content not archived and no date',
	'' !== $bare_card && str_contains( $bare_card, 'Content not archived' ) && str_contains( $bare_card, 'lovely old pub' ) && str_contains( $bare_card, 'r/Cork' )
		&& ! preg_match( '/<time|19[67]\d|u\//', $bare_card ),
	preg_replace( '/\s+/', ' ', $bare_card )
);
check( 'a bare link never appears in the gallery', 0 === afr_viewer_page( $vl, [ 'view' => 'gallery' ] )->total );

// Escaping.
$ve  = afr_viewer_user();
$arc = new Archive( $ve );
$evil = '<script>alert(1)</script> 🎉 "quoted" & <b>';
$arc->record_api(
	afr_item(
		'e1',
		[
			'title'     => $evil,
			'selftext'  => "line one\n<img src=x onerror=alert(2)>\n\nline <i>three</i>",
			'subreddit' => 'x"><svg>',
			'author'    => '<u>bob</u>',
			'url'       => 'https://example.com/?a=1&b="2"',
		]
	),
	'saved',
	$run,
	0
);
$evil_html = afr_view( $ve );
check(
	'title with <script> and emoji renders escaped and literal',
	str_contains( $evil_html, '&lt;script&gt;alert(1)&lt;/script&gt; 🎉 &quot;quoted&quot; &amp; &lt;b&gt;' ) && ! str_contains( $evil_html, '<script>alert' ),
	preg_replace( '/\s+/', ' ', substr( $evil_html, (int) strpos( $evil_html, '<article' ), 600 ) )
);
check(
	'body, subreddit and author are plain text',
	str_contains( $evil_html, '&lt;img src=x onerror=alert(2)&gt;' ) && ! str_contains( $evil_html, '<img src=x' ) && ! str_contains( $evil_html, '<svg>' ) && ! str_contains( $evil_html, '<u>bob' ) && ! str_contains( $evil_html, '<i>three' )
);
check( 'an outside link cannot break out of its attribute', str_contains( $evil_html, 'href="https://example.com/?a=1&#038;b=2"' ), preg_match( '/href="https:\/\/example[^"]*"/', $evil_html, $m ) ? $m[0] : 'none' );

// Empty state and the page's assets.
$vz = afr_viewer_user();
check( 'an empty archive says so', str_contains( afr_view( $vz ), 'Nothing archived yet' ) );
check( 'no match offers to clear the filters', str_contains( afr_view( $ve, [ 'q' => 'zzzznothing' ] ), 'Nothing matches' ) );
// Getting back to the start, and out of a search, without editing the box.
$filtered = afr_view( $vz, [ 'q' => 'kittens', 'sub' => 'cats', 'view' => 'gallery' ] );
check(
	'the heading links to the archive with no search or filters',
	1 === preg_match( '#<h1[^>]*>\s*<a [^>]*href="' . preg_quote( esc_url( ArchiveForReddit\App::url() ), '#' ) . '"#', $filtered ),
	substr( $filtered, (int) strpos( $filtered, '<h1' ), 200 )
);
/** The clear-search link's tag on a viewer page, or ''. */
function afr_clear_tag( string $html ): string {
	return preg_match( '#<a\b[^>]*\bclass="afr-clear"[^>]*>#', $html, $m ) ? $m[0] : '';
}
$clear = afr_clear_tag( $filtered );
parse_str( (string) wp_parse_url( html_entity_decode( preg_match( '#href="([^"]*)"#', $clear, $m ) ? $m[1] : '' ), PHP_URL_QUERY ), $cleared );
$idle  = afr_clear_tag( afr_view( $vz, [ 'sub' => 'cats' ] ) );
check(
	'clearing a search keeps the other filters, and the clear link is hidden when nothing is searched',
	'' !== $clear && ! str_contains( $clear, ' hidden' ) && [ 'sub' => 'cats', 'view' => 'gallery' ] == $cleared && str_contains( $idle, ' hidden' ),
	[ $clear, $cleared, $idle ]
);
// What the templates write: the page's own markup, not what WordPress adds to the head and footer.
$evil_page = substr( $evil_html, (int) strpos( $evil_html, '<div class="afr">' ), (int) strpos( $evil_html, '</dialog>' ) - (int) strpos( $evil_html, '<div class="afr">' ) );
$inline    = '/<style|<script|\son[a-z]+="|\sstyle="/i';
check(
	'the page loads its own stylesheet and script, versioned by their contents, with nothing inline',
	str_contains( $evil_html, 'assets/viewer.css?ver=' . ArchiveForReddit\Assets::version( ARCHIVE_FOR_REDDIT_DIR . 'assets/viewer.css' ) . '"' ) && str_contains( $evil_html, 'assets/viewer.js?ver=' . ArchiveForReddit\Assets::version( ARCHIVE_FOR_REDDIT_DIR . 'assets/viewer.js' ) . '"' )
		&& ! preg_match( $inline, $evil_page ),
	preg_match( $inline, $evil_page, $m, PREG_OFFSET_CAPTURE ) ? substr( $evil_page, max( 0, $m[0][1] - 100 ), 300 ) : implode( ' | ', array_slice( array_filter( explode( "\n", $evil_html ), fn( $l ) => str_contains( $l, 'viewer' ) ), 0, 4 ) )
);

// No capability: 403.
$vn = afr_user();
$died = null;
$trace = [];
add_filter(
	'wp_die_handler',
	function () use ( &$died ) {
		return function ( $message, $title, $args ) use ( &$died ) {
			$died = $args['response'] ?? 0;
			throw new RuntimeException( 'died' );
		};
	}
);
try {
	$trace[] = strlen( afr_view( $vn ) );
} catch ( RuntimeException $e ) {
	$trace[] = $e->getMessage();
}
$trace[] = current_user_can( Plugin::CAP );
$_GET = [];
remove_all_filters( 'wp_die_handler' );
check( 'a user without the capability gets 403', 403 === $died, [ $died, $trace ] );

wp_set_current_user( 0 );
