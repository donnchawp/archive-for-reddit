<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Item;

function child( string $name ): array {
	return json_decode( file_get_contents( __DIR__ . "/fixtures/$name.json" ), true );
}

$post = Item::from_child( child( 'self_post' ) );
check( 'post fields', 't3_self1' === $post->fullname && 'post' === $post->kind && 'AskIreland' === $post->subreddit
	&& 'dave' === $post->author && 'Best chipper in Cork?' === $post->title && str_starts_with( $post->body, 'Asking for a friend.' )
	&& 1764900300 === $post->created_utc, $post );
check( 'permalink becomes absolute', 'https://www.reddit.com/r/AskIreland/comments/self1/best_chipper_in_cork/' === $post->permalink, $post->permalink );

$comment = Item::from_child( child( 'comment' ) );
check( 'comment takes link_title as title and body as text', 'comment' === $comment->kind
	&& 'Best chipper in Cork?' === $comment->title && "Jackie Lennox's, no contest." === $comment->body
	&& 'https://www.reddit.com/r/AskIreland/comments/self1/best_chipper_in_cork/' === $comment->url, $comment );

$deleted = Item::from_child( child( 'deleted_post' ) );
check( 'deleted post is a tombstone', '[deleted]' === $deleted->author && '[removed]' === $deleted->body && $deleted->is_tombstone() );
check( 'live post is not a tombstone', ! $post->is_tombstone() && ! $comment->is_tombstone() );

$raw                = child( 'self_post' );
$raw['data']['author'] = null;
check( 'missing author becomes [deleted]', '[deleted]' === Item::from_child( $raw )->author );

$raw = child( 'self_post' );
$raw['data']['author'] = 'dave';
$raw['data']['selftext'] = '[deleted]';
check( 'deleted body alone is a tombstone', Item::from_child( $raw )->is_tombstone() );

$raw = child( 'self_post' );
unset( $raw['data']['created_utc'] );
check( 'missing created_utc is null, not zero', null === Item::from_child( $raw )->created_utc );

// A fullname names a folder that is written to and deleted: a trailing newline must not pass.
check( 'a fullname with a trailing newline is not valid', Item::is_valid_fullname( 't3_abc' ) && ! Item::is_valid_fullname( "t3_abc\n" ) );

finish();
