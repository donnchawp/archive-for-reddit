<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Export\ExportReader;

$dir = __DIR__ . '/fixtures/export';
$tmp = sys_get_temp_dir() . '/afr-export-' . getmypid();
mkdir( $tmp );
register_shutdown_function( function () use ( $tmp ) {
	array_map( 'unlink', glob( "$tmp/*" ) );
	rmdir( $tmp );
} );

function make_zip( string $zip_path, array $files ): void {
	$zip = new ZipArchive();
	$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $files as $name => $content ) {
		$zip->addFromString( $name, $content );
	}
	$zip->close();
}
function dir_files( string $dir ): array {
	$out = [];
	foreach ( glob( "$dir/*.csv" ) as $f ) {
		$out[ basename( $f ) ] = file_get_contents( $f );
	}
	return $out;
}
function pairs( $result ): array {
	return array_map( fn( $r ) => "$r->fullname|$r->kind|$r->source|$r->permalink", $result->refs );
}

$r = ExportReader::read( $dir );
$p = pairs( $r );
check( 'saved posts and comments import with t3_ and t1_ prefixes',
	in_array( 't3_1xd5rls|post|saved|https://www.reddit.com/r/macgaming/comments/1xd5rls/introducing_metalsharp_wine_20_native_arm64_wine/', $p, true )
	&& in_array( 't1_19rqtw61s5czk|comment|saved|https://www.reddit.com/r/europe/comments/1xh0yu6/ireland_has_no_intention_of_joining_nato_says/19rqtw61s5czk/', $p, true ), $p );

$upvoted = array_values( array_filter( $r->refs, fn( $x ) => 'upvoted' === $x->source ) );
check( 'only up votes import; down and none are counted as skipped',
	2 === count( $upvoted ) && 2 === $r->skipped['down'] && 1 === $r->skipped['none'], [ $upvoted, $r->skipped ] );
check( 'clean export has no warnings', array() === $r->warnings, $r->warnings );

make_zip( "$tmp/a.zip", dir_files( $dir ) );
$z = ExportReader::read( "$tmp/a.zip" );
check( 'a zip and the same files as a folder give the same refs', pairs( $z ) === $p && $z->skipped === $r->skipped );
check( 'the same zip gives the same hash', ExportReader::read( "$tmp/a.zip" )->hash === $z->hash && hash_file( 'sha256', "$tmp/a.zip" ) === $z->hash );
check( 'a folder hash is a stable sha256', 64 === strlen( $r->hash ) && ExportReader::read( $dir )->hash === $r->hash );

make_zip( "$tmp/nested.zip", array_combine( array_map( fn( $n ) => "reddit_export/$n", array_keys( dir_files( $dir ) ) ), dir_files( $dir ) ) );
check( 'files inside a zip subfolder are found', pairs( ExportReader::read( "$tmp/nested.zip" ) ) === $p );

make_zip( "$tmp/bad.zip", [ 'saved_posts.csv' => "id,url\nabc,https://x\n", 'saved_comments.csv' => "id,permalink\nc1,https://www.reddit.com/r/a/comments/p/t/c1/\n" ] );
$b = ExportReader::read( "$tmp/bad.zip" );
check( 'a present file missing the permalink column is skipped with a warning naming its columns',
	1 === count( $b->refs ) && 1 === count( $b->warnings ) && str_contains( $b->warnings[0], 'saved_posts.csv' ) && str_contains( $b->warnings[0], 'id' ) && str_contains( $b->warnings[0], 'url' ), $b->warnings );

make_zip( "$tmp/one.zip", [ 'saved_posts.csv' => "id,permalink\nabc,https://www.reddit.com/r/a/comments/abc/t/\n" ] );
$o = ExportReader::read( "$tmp/one.zip" );
check( 'missing files are skipped silently', 1 === count( $o->refs ) && array() === $o->warnings, $o );

make_zip( "$tmp/bom.zip", [ 'saved_posts.csv' => "\xEF\xBB\xBFID,PermaLink\nabc,https://www.reddit.com/r/a/comments/abc/t/\n" ] );
$m = ExportReader::read( "$tmp/bom.zip" );
check( 'headers match case-insensitively and a BOM is ignored', 1 === count( $m->refs ) && 't3_abc' === $m->refs[0]->fullname && array() === $m->warnings, $m );

make_zip( "$tmp/prefixed.zip", [ 'saved_posts.csv' => "id,permalink\nt3_abc,https://www.reddit.com/r/a/comments/abc/t/\nbare,https://www.reddit.com/r/a/comments/bare/t/\n", 'saved_comments.csv' => "id,permalink\nt1_c1,https://www.reddit.com/r/a/comments/p/t/c1/\n" ] );
$x = array_map( fn( $ref ) => $ref->fullname, ExportReader::read( "$tmp/prefixed.zip" )->refs );
check( 'ids already carrying their t3_/t1_ prefix are not prefixed twice; bare ids get one', [ 't3_abc', 't3_bare', 't1_c1' ] === $x, $x );

$big = "$tmp/big.csv";
$h   = fopen( $big, 'w' );
fwrite( $h, "id,permalink\n" );
for ( $i = 0; $i < 65; $i++ ) {
	fwrite( $h, str_repeat( ' ', 1048576 ) );
}
fclose( $h );
$z = new ZipArchive();
$z->open( "$tmp/bomb.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE );
$z->addFile( $big, 'saved_posts.csv' );
$z->close();
unlink( $big );
foreach ( [ 'read' => fn() => ExportReader::read( "$tmp/bomb.zip" ), 'validate' => fn() => ExportReader::validate( "$tmp/bomb.zip" ) ] as $how => $call ) {
	$caught = null;
	try {
		$call();
	} catch ( RuntimeException $e ) {
		$caught = $e;
	}
	check( "a file inflating past 64 MB is refused by $how before it is read", $caught && str_contains( $caught->getMessage(), 'saved_posts.csv' ), $caught?->getMessage() );
}
check( 'a normal export passes validate', null === ExportReader::validate( "$tmp/one.zip" ) );

finish();
