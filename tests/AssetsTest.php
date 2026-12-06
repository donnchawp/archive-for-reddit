<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Assets;

$dir  = sys_get_temp_dir() . '/afr-assets-' . getmypid();
@mkdir( $dir );
$file = "$dir/viewer.css";

file_put_contents( $file, '.a { color: red; }' );
$first = Assets::version( $file );
check( 'the same stylesheet keeps the same version, so caches can keep it', '' !== $first && $first === Assets::version( $file ) );
file_put_contents( $file, '.a { color: blue; }' );
check( 'a changed stylesheet gets a new version without a release, so no cache serves the old one', $first !== Assets::version( $file ), [ $first, Assets::version( $file ) ] );

unlink( $file );
rmdir( $dir );
finish();
