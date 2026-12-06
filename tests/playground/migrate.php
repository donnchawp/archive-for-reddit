<?php
/**
 * Migration from the Python prototype: dates, sources, order, archived text, image files and re-runs, against a
 * fixture in the prototype's layout (tests/fixtures/prototype, from build.php) and small databases made here.
 * Required from smoke.php after viewer.php and before privacy.php, which drops the tables (afr_user(), afr_fullnames(), afr_viewer_page()).
 */

use ArchiveForReddit\{Archive, Cli, ImageServer, Migrate, Plugin, Runner, Storage};

function afr_copy_tree( string $from, string $to ): void {
	wp_mkdir_p( $to );
	foreach ( scandir( $from ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		is_dir( "$from/$name" ) ? afr_copy_tree( "$from/$name", "$to/$name" ) : copy( "$from/$name", "$to/$name" );
	}
}

function afr_proto_dir(): string {
	$dir = sys_get_temp_dir() . '/afr-proto-' . wp_generate_password( 8, false );
	wp_mkdir_p( $dir );
	return $dir;
}

/**
 * A prototype data folder holding the given items. Each: [ fullname, upvoted_first_seen, saved_first_seen, created_utc ];
 * media: [ fullname, url, local_path, status ].
 */
function afr_proto_make( array $items, array $media = [] ): string {
	$dir = afr_proto_dir();
	wp_mkdir_p( "$dir/media" );
	$db = new PDO( "sqlite:$dir/archive.db" );
	$db->exec( 'CREATE TABLE items (fullname TEXT PRIMARY KEY, kind TEXT NOT NULL, subreddit TEXT, author TEXT, title TEXT, body TEXT, url TEXT, permalink TEXT, created_utc INTEGER, upvoted_first_seen TEXT, saved_first_seen TEXT, raw_json TEXT);
		CREATE TABLE media (id INTEGER PRIMARY KEY, fullname TEXT NOT NULL, n INTEGER NOT NULL, url TEXT NOT NULL, local_path TEXT, status TEXT NOT NULL DEFAULT \'pending\', attempts INTEGER NOT NULL DEFAULT 0, UNIQUE (fullname, url))' );
	$add = $db->prepare( 'INSERT INTO items VALUES (?,?,?,?,?,?,?,?,?,?,?,?)' );
	foreach ( $items as [ $fullname, $up, $saved, $created ] ) {
		$raw = [ 'name' => $fullname, 'subreddit' => 'pics', 'author' => 'a', 'title' => "T $fullname", 'selftext' => '', 'url' => "https://i.redd.it/$fullname.jpg", 'permalink' => "/r/pics/comments/$fullname/t/", 'created_utc' => $created ];
		$add->execute( [ $fullname, 'post', 'pics', 'a', "T $fullname", '', $raw['url'], 'https://www.reddit.com' . $raw['permalink'], $created, $up, $saved, json_encode( $raw ) ] );
	}
	$n   = [];
	$add = $db->prepare( 'INSERT INTO media (fullname, n, url, local_path, status) VALUES (?,?,?,?,?)' );
	foreach ( $media as [ $fullname, $url, $path, $status ] ) {
		$add->execute( [ $fullname, $n[ $fullname ] = ( $n[ $fullname ] ?? -1 ) + 1, $url, $path, $status ] );
	}
	return $dir;
}

function afr_media_rows( int $user ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT fullname, n, url, local_path, status, attempts FROM ' . Storage::table( 'media' ) . ' WHERE user_id = %d ORDER BY fullname, n', $user ), ARRAY_A );
}

function afr_state_snapshot( int $user ): array {
	global $wpdb;
	$items = $wpdb->get_results( $wpdb->prepare( 'SELECT i.fullname, i.upvoted_first_seen, i.saved_first_seen, i.upvoted_sort, i.saved_sort, p.post_date_gmt, p.ID FROM ' . Storage::table( 'items' ) . ' i JOIN ' . $wpdb->posts . ' p ON p.ID = i.post_id WHERE i.user_id = %d ORDER BY i.fullname', $user ), ARRAY_A );
	$files = [];
	foreach ( glob( afr_media_dir( $user ) . '/*/*' ) ?: [] as $f ) {
		$files[ $f ] = [ filemtime( $f ), filesize( $f ) ];
	}
	return [ $items, afr_media_rows( $user ), $files ];
}

$fixture = ARCHIVE_FOR_REDDIT_DIR . 'tests/fixtures/prototype';
$data    = afr_proto_dir();
afr_copy_tree( $fixture, $data );
$mu = afr_user();
$r1 = Migrate::run( $mu, $data );

// first-seen dates and sources per item
global $wpdb;
$mrow = fn( string $fullname ) => afr_row( $mu, $fullname );
check(
	'migrates items with their first-seen dates and sources',
	5 === $r1['items'] && 5 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Storage::table( 'items' ) . ' WHERE user_id = %d', $mu ) )
		&& '2026-03-01 12:00:00' === $mrow( 't3_x' )->saved_first_seen && null === $mrow( 't3_x' )->upvoted_first_seen
		&& '2026-02-20 09:00:00' === $mrow( 't3_both' )->upvoted_first_seen && '2026-03-05 08:30:00' === $mrow( 't3_both' )->saved_first_seen
		&& [ 'saved', 'upvoted' ] === afr_terms( afr_post( $mu, 't3_both' )->ID, ArchiveForReddit\PostTypes::SOURCE )
		&& [ 'upvoted' ] === afr_terms( afr_post( $mu, 't1_c1' )->ID, ArchiveForReddit\PostTypes::SOURCE )
		&& [ 'comment' ] === afr_terms( afr_post( $mu, 't1_c1' )->ID, ArchiveForReddit\PostTypes::KIND ) && 'A comment worth keeping' === afr_post( $mu, 't1_c1' )->post_content,
	[ $r1, $mrow( 't3_both' ) ]
);

$gone = afr_post( $mu, 't3_gone' );
check(
	'tombstoned item keeps archived text',
	'Archived words from before the post was removed.' === $gone->post_content && 'Where did it go' === $gone->post_title && 1 === (int) $mrow( 't3_gone' )->filled
		&& str_contains( (string) $mrow( 't3_gone' )->raw_json, 'Archived words' ),
	$gone
);

// image copied, not moved, and served
$copied = afr_media_dir( $mu ) . '/t3_x/1.jpg';
$mx     = array_values( array_filter( afr_media_rows( $mu ), fn( $r ) => 't3_x' === $r['fullname'] ) )[0];
get_userdata( $mu )->add_cap( Plugin::CAP ); // the image server serves only users who may use the archive
$served = ImageServer::respond( $mu, "$mu/t3_x/1.jpg" );
check(
	'downloaded image is copied and served',
	1 === $r1['media'] && 'done' === $mx['status'] && "$mu/t3_x/1.jpg" === $mx['local_path'] && is_file( $copied ) && is_file( "$data/media/t3_x/0.jpg" )
		&& file_get_contents( $copied ) === file_get_contents( "$data/media/t3_x/0.jpg" ) && $copied === ( $served['file'] ?? null ) && 1 === (int) get_post_meta( afr_post( $mu, 't3_x' )->ID, '_afr_has_images', true ),
	[ $mx, $served ]
);
$expected = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 );
check( 'a copied image gets the permissions WordPress gives uploads', $expected === ( fileperms( $copied ) & 0777 ), decoct( fileperms( $copied ) & 0777 ) );

$rows = array_column( afr_media_rows( $mu ), null, 'fullname' );
check(
	'queued images stay queued and given-up images stay failed',
	'pending' === $rows['t3_both']['status'] && 0 === (int) $rows['t3_both']['attempts'] && 'failed' === $rows['t3_old']['status'] && 3 === (int) $rows['t3_old']['attempts']
		&& 1 === $r1['queued'] && 1 === $r1['failed'] && [ 't3_both' ] === array_map( fn( $r ) => $r->fullname, ( new ArchiveForReddit\MediaQueue( $mu ) )->pending( 10 ) ),
	$rows
);

check(
	'the viewer lists the migrated items in the prototype\'s order (later first-seen first, then newest post, three items sharing one date)',
	[ 't3_both', 't3_x', 't3_gone', 't1_c1', 't3_old' ] === afr_fullnames( afr_viewer_page( $mu ) ),
	afr_fullnames( afr_viewer_page( $mu ) )
);

$before = afr_state_snapshot( $mu );
sleep( 1 ); // so a file copied again would show a new modification time
$r2 = Migrate::run( $mu, $data );
check(
	'running twice changes nothing',
	[ 'items' => 0, 'media' => 0, 'queued' => 0, 'failed' => 0, 'skipped' => 0 ] === $r2 && $before === afr_state_snapshot( $mu ),
	[ $r2 ]
);

// A run of many items from one second must not spill into the run just before it.
$T = '2026-04-01T10:00:00Z';
$items = [];
foreach ( [ 'a1' => 300, 'a2' => 200, 'a3' => 100 ] as $id => $created ) {
	$items[] = [ "t3_$id", $T, null, $created ];
}
foreach ( [ 'b1' => 300, 'b2' => 200 ] as $id => $created ) {
	$items[] = [ "t3_$id", '2026-04-01T09:59:59Z', null, $created ]; // one second earlier
}
$du = afr_user();
Migrate::run( $du, afr_proto_make( $items ) );
check(
	'items of a run stay above the run before it even when that was a second earlier',
	[ 't3_a1', 't3_a2', 't3_a3', 't3_b1', 't3_b2' ] === afr_fullnames( afr_viewer_page( $du ) ),
	afr_fullnames( afr_viewer_page( $du ) )
);

// Files: only real images of an allowed type that sit inside media/.
$jpeg    = file_get_contents( "$fixture/media/t3_x/0.jpg" );
$items   = [];
$media   = [];
$outside = afr_proto_dir();
file_put_contents( "$outside/secret.jpg", $jpeg );
$dirs = [];
foreach ( [ 'ok', 'link', 'html', 'renamed', 'svg', 'gone', 'up' ] as $k ) {
	$items[] = [ "t3_$k", null, '2026-05-01T00:00:00Z', 100 ];
	$media[] = [ "t3_$k", "https://i.redd.it/$k.jpg", "media/t3_$k/0.jpg", 'done' ];
}
$fd = afr_proto_make( $items, $media );
foreach ( [ 'ok', 'link', 'html', 'renamed', 'svg', 'up' ] as $k ) {
	wp_mkdir_p( "$fd/media/t3_$k" );
}
file_put_contents( "$fd/media/t3_ok/0.jpg", $jpeg );
symlink( "$outside/secret.jpg", "$fd/media/t3_link/0.jpg" );
file_put_contents( "$fd/media/t3_html/0.jpg", '<html>not an image</html>' );
file_put_contents( "$fd/media/t3_renamed/0.jpg", $jpeg ); // path below says .png: the type must agree with the name
file_put_contents( "$fd/media/t3_svg/0.svg", '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
file_put_contents( "$fd/secret-up.jpg", $jpeg );
$pdo = new PDO( "sqlite:$fd/archive.db" );
$pdo->exec( "UPDATE media SET local_path = 'media/t3_renamed/0.png' WHERE fullname = 't3_renamed'" );
$pdo->exec( "UPDATE media SET local_path = 'media/t3_svg/0.svg' WHERE fullname = 't3_svg'" );
$pdo->exec( "UPDATE media SET local_path = 'media/../secret-up.jpg' WHERE fullname = 't3_up'" );
$pdo = null;
rename( "$fd/media/t3_renamed/0.jpg", "$fd/media/t3_renamed/0.png" ); // a jpeg called .png: allowed name, wrong type
$fu = afr_user();
$fr = Migrate::run( $fu, $fd );
$st = array_column( afr_media_rows( $fu ), 'status', 'fullname' );
check(
	'only real images of an allowed type inside media/ are copied; the rest are queued to download',
	1 === $fr['media'] && 6 === $fr['queued'] && 'done' === $st['t3_ok'] && is_file( afr_media_dir( $fu ) . '/t3_ok/1.jpg' )
		&& 6 === count( array_filter( $st, fn( $s ) => 'pending' === $s ) ) && [ $fu . '/t3_ok' ] === array_map( fn( $d ) => "$fu/" . basename( $d ), glob( afr_media_dir( $fu ) . '/*' ) ),
	[ $fr, $st ]
);

// Reading problems and the per-user lock.
try {
	Migrate::run( $fu, afr_proto_dir() );
	$err = '';
} catch ( RuntimeException $e ) {
	$err = $e->getMessage();
}
check( 'a folder without archive.db is refused with a clear message', str_contains( $err, 'archive.db' ), $err );

$lu   = afr_user();
$lock = Runner::acquire( $lu, 60 );
try {
	Migrate::run( $lu, $data );
	$err = '';
} catch ( RuntimeException $e ) {
	$err = $e->getMessage();
}
Runner::release( $lu, $lock );
check( 'a held per-user lock refuses the migration and writes nothing', str_contains( $err, 'in progress' ) && 0 === count( afr_state_snapshot( $lu )[0] ), $err );
$after = Migrate::run( $lu, $data );
check( 'the migration frees the lock when it ends', 5 === $after['items'] && null !== ( $again = Runner::acquire( $lu, 5 ) ) && ! Runner::release( $lu, $again ) );

// Progress every 100 items, then at the end.
$many = [];
for ( $i = 0; $i < 205; $i++ ) {
	$many[] = [ 't3_m' . $i, null, '2026-06-01T00:00:00Z', $i ];
}
$calls = [];
Migrate::run( afr_user(), afr_proto_make( $many ), function ( $done, $total ) use ( &$calls ) {
	$calls[] = [ $done, $total ];
} );
check( 'progress is reported every 100 items and at the end', [ [ 100, 205 ], [ 200, 205 ], [ 205, 205 ] ] === $calls, $calls );

// The CLI command: resolves the user, prints a summary, and errors cleanly.
$cu = afr_user();
get_userdata( $cu )->add_cap( Plugin::CAP );
ob_start();
( new Cli() )->migrate_python( [ $data ], [ 'user' => (string) $cu ] );
$said = ob_get_clean();
check( 'wp archive-for-reddit migrate-python prints what it added', str_contains( $said, '5 items added' ) && str_contains( $said, '1 images copied' ), $said );
try {
	( new Cli() )->migrate_python( [ afr_proto_dir() ], [ 'user' => (string) $cu ] );
	$err = '';
} catch ( RuntimeException $e ) {
	$err = $e->getMessage();
}
check( 'the command reports a missing archive.db as an error', str_contains( $err, 'archive.db' ), $err );
