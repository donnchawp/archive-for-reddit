<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Images;

function data( string $name ): array {
	return json_decode( file_get_contents( __DIR__ . "/fixtures/$name.json" ), true )['data'];
}

check( 'gallery images follow gallery_data order and are unescaped', Images::extract( data( 'gallery_post' ) ) === [
	'https://preview.redd.it/m2.png?width=2000&format=png&s=222',
	'https://preview.redd.it/m1.jpg?width=2000&format=pjpg&s=111',
	'https://preview.redd.it/m3.jpg?width=2000&s=333',
], Images::extract( data( 'gallery_post' ) ) );

check( 'direct image post', Images::extract( data( 'image_post' ) ) === [ 'https://i.redd.it/abc123.jpg' ] );

$d        = data( 'image_post' );
$d['url'] = 'https://some-host.example/view/abc';
check( 'image post without direct link falls back to preview', Images::extract( $d ) === [ 'https://preview.redd.it/abc123.jpg?width=1080&format=pjpg&s=deadbeef' ], Images::extract( $d ) );

foreach ( [ 'link_post', 'self_post', 'comment' ] as $name ) {
	check( "$name has no images", array() === Images::extract( data( $name ) ) );
}
check( 'link post has no images', array() === Images::extract( data( 'link_post' ) ) );

$c                   = data( 'comment' );
$c['media_metadata'] = [ 'x1' => [ 'status' => 'valid', 'e' => 'Image', 's' => [ 'u' => 'https://preview.redd.it/x1.gif?s=1&amp;a=2' ] ] ];
check( 'comment with embedded image', Images::extract( $c ) === [ 'https://preview.redd.it/x1.gif?s=1&a=2' ] );

$xp = [ 'name' => 't3_xp', 'url' => 'https://www.reddit.com/gallery/gal1', 'crosspost_parent_list' => [ data( 'gallery_post' ) ] ];
check( 'crossposted gallery yields the parent\'s images', Images::extract( $xp ) === Images::extract( data( 'gallery_post' ) ) && 3 === count( Images::extract( $xp ) ) );

finish();
