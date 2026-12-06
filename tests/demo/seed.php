<?php
/**
 * Demo data for make demo: about 60 saved and upvoted items for user 1, a few with generated images, and a dozen bare links.
 */
require_once "/wordpress/wp-load.php";
use ArchiveForReddit\{Archive, Item, MediaQueue, Uploads};
use ArchiveForReddit\Export\ExportRef;
$u = 1; wp_set_current_user( $u );
$a = new Archive( $u ); $mq = new MediaQueue( $u );
$subs = [ 'cork', 'photography', 'AskHistorians', 'wordpress', 'ireland', 'EarthPorn', 'programming' ];
$now = time();
$colors = [ [194,65,12], [37,99,235], [22,163,74], [147,51,234], [202,138,4], [219,39,119] ];
for ( $i = 0; $i < 60; $i++ ) {
	$comment = 0 === $i % 7;
	$id = base_convert( (string) ( 100000 + $i ), 10, 36 );
	$sub = $subs[ $i % count( $subs ) ];
	$data = $comment
		? [ 'name' => "t1_$id", 'subreddit' => $sub, 'author' => "user$i", 'link_title' => "A thread about something in r/$sub ($i)", 'body' => "This is a saved comment.\nIt has a second line, and a link to https://example.com/page-$i.", 'link_url' => "https://www.reddit.com/r/$sub/comments/x$id/", 'permalink' => "/r/$sub/comments/x$id/_/$id/", 'created_utc' => $now - $i * 86400 ]
		: [ 'name' => "t3_$id", 'subreddit' => $sub, 'author' => "poster$i", 'title' => 0 === $i % 5 ? "Sunrise over the river, shot this morning #$i" : "Interesting post number $i in r/$sub", 'selftext' => 0 === $i % 3 ? "Some self text for post $i.\n\nIt spans a few paragraphs so the Show more control appears when it gets long enough to clamp.\nLine three.\nLine four.\nLine five." : '', 'url' => 0 === $i % 4 ? "https://example.org/article-$i" : "https://www.reddit.com/r/$sub/comments/$id/", 'permalink' => "/r/$sub/comments/$id/post_$i/", 'created_utc' => $now - $i * 86400 ];
	$item = Item::from_child( [ 'kind' => $comment ? 't1' : 't3', 'data' => $data ] );
	$src = 0 === $i % 3 ? 'saved' : 'upvoted';
	$a->record_api( $item, $src, gmdate( 'Y-m-d H:i:s', $now ), $i );
	if ( 0 === $i % 2 && 1 === $i % 3 ) { $a->record_api( $item, 'saved', gmdate( 'Y-m-d H:i:s', $now ), $i ); }
	if ( ! $comment && 0 === $i % 5 ) {
		$n = 1 + ( $i % 3 );
		$mq->add( "t3_$id", array_map( fn( $k ) => "https://i.redd.it/demo$i-$k.png", range( 1, $n ) ) );
	}
}
foreach ( $mq->pending( 500 ) as $row ) {
	$dir = Uploads::user_dir( $u ) . '/' . $row->fullname; wp_mkdir_p( $dir );
	$c = $colors[ $row->id % count( $colors ) ];
	$w = 640; $h = 360 + ( $row->id % 3 ) * 120;
	$im = imagecreatetruecolor( $w, $h );
	for ( $y = 0; $y < $h; $y++ ) { $f = $y / $h; imageline( $im, 0, $y, $w, $y, imagecolorallocate( $im, (int) ( $c[0] * ( 1 - $f ) + 20 * $f ), (int) ( $c[1] * ( 1 - $f ) + 20 * $f ), (int) ( $c[2] * ( 1 - $f ) + 30 * $f ) ) ); }
	$name = $row->n . '.png'; imagepng( $im, "$dir/$name" ); chmod( "$dir/$name", 0644 );
	$mq->done( (int) $row->id, "$u/{$row->fullname}/$name" );
}
for ( $i = 0; $i < 12; $i++ ) {
	$id = base_convert( (string) ( 900000 + $i ), 10, 36 );
	$a->mark_exported( new ExportRef( "t3_$id", 'post', 'upvoted', "https://www.reddit.com/r/ireland/comments/$id/an_old_upvoted_post_from_years_ago_$i/" ), gmdate( 'Y-m-d H:i:s', $now - 3600 ) );
}
