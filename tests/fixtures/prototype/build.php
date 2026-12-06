<?php
/**
 * Rebuilds archive.db and media/ in this folder: a small archive in the Python prototype's layout (schema from
 * reddit_export/src/reddit_archive/store.py). Run: php tests/fixtures/prototype/build.php (needs pdo_sqlite and GD).
 * Made from the schema only, never from a real archive.
 */
$dir = __DIR__;
@unlink( "$dir/archive.db" );
foreach ( glob( "$dir/media/*/*" ) ?: array() as $file ) {
	unlink( $file );
}

$db = new PDO( "sqlite:$dir/archive.db" );
$db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
$db->exec( 'PRAGMA journal_mode=WAL' ); // As the prototype's Store does; the file keeps the WAL header.
$db->exec(
	'CREATE TABLE items (
		fullname TEXT PRIMARY KEY, kind TEXT NOT NULL,
		subreddit TEXT, author TEXT, title TEXT, body TEXT, url TEXT, permalink TEXT,
		created_utc INTEGER, upvoted_first_seen TEXT, saved_first_seen TEXT, raw_json TEXT
	);
	CREATE TABLE media (
		id INTEGER PRIMARY KEY, fullname TEXT NOT NULL, n INTEGER NOT NULL, url TEXT NOT NULL,
		local_path TEXT, status TEXT NOT NULL DEFAULT \'pending\', attempts INTEGER NOT NULL DEFAULT 0,
		UNIQUE (fullname, url)
	);
	CREATE TABLE sync_state ( source TEXT PRIMARY KEY, complete INTEGER NOT NULL );'
);

$run_a = '2026-03-01T12:00:00Z'; // one prototype run: three items share it
$run_b = '2026-03-05T08:30:00Z';
$run_c = '2026-02-20T09:00:00Z';

// t3_gone: Reddit has since removed it; the prototype kept what it stored before (its upsert never overwrites with a tombstone).
// [ fullname, kind, upvoted_first_seen, saved_first_seen, raw data ]
$items = array(
	// Same first-seen as the next two; the newest post sorts first in the prototype.
	array( 't3_x', 'post', null, $run_a, array( 'name' => 't3_x', 'subreddit' => 'pics', 'author' => 'alice', 'title' => 'A cat', 'selftext' => '', 'url' => 'https://i.redd.it/x.jpg', 'permalink' => '/r/pics/comments/x/a_cat/', 'created_utc' => 1764900000.0 ) ),
	array( 't3_gone', 'post', $run_a, null, array( 'name' => 't3_gone', 'subreddit' => 'AskIreland', 'author' => 'erin', 'title' => 'Where did it go', 'selftext' => 'Archived words from before the post was removed.', 'url' => 'https://www.reddit.com/r/AskIreland/comments/gone/where/', 'permalink' => '/r/AskIreland/comments/gone/where/', 'created_utc' => 1764800000.0 ) ),
	array( 't1_c1', 'comment', $run_a, null, array( 'name' => 't1_c1', 'subreddit' => 'cork', 'author' => 'bob', 'body' => 'A comment worth keeping', 'link_title' => 'Cork thread', 'link_url' => 'https://www.reddit.com/r/cork/comments/thr/cork_thread/', 'permalink' => '/r/cork/comments/thr/cork_thread/c1/', 'created_utc' => 1764700000.0 ) ),
	// Newest run, in both lists: its order key is the later of the two dates.
	array( 't3_both', 'post', $run_c, $run_b, array( 'name' => 't3_both', 'subreddit' => 'pics', 'author' => 'carol', 'title' => 'Seen twice', 'selftext' => 'Body', 'url' => 'https://i.redd.it/both.png', 'permalink' => '/r/pics/comments/both/seen_twice/', 'created_utc' => 1764000000.0 ) ),
	// Oldest run; its images never downloaded or were given up on.
	array( 't3_old', 'post', $run_c, null, array( 'name' => 't3_old', 'subreddit' => 'pics', 'author' => 'dave', 'title' => 'Old one', 'selftext' => '', 'url' => 'https://i.redd.it/old.jpg', 'permalink' => '/r/pics/comments/old/old_one/', 'created_utc' => 1763000000.0 ) ),
);

$insert = $db->prepare( 'INSERT INTO items VALUES (?,?,?,?,?,?,?,?,?,?,?,?)' );
foreach ( $items as [ $fullname, $kind, $up, $saved, $d ] ) {
	$comment = 'comment' === $kind;
	$insert->execute(
		array(
			$fullname,
			$kind,
			$d['subreddit'],
			$d['author'],
			$comment ? $d['link_title'] : $d['title'],
			$comment ? $d['body'] : $d['selftext'],
			$comment ? $d['link_url'] : $d['url'],
			'https://www.reddit.com' . $d['permalink'],
			(int) $d['created_utc'],
			$up,
			$saved,
			json_encode( $d ),
		)
	);
}

is_dir( "$dir/media/t3_x" ) || mkdir( "$dir/media/t3_x", 0755, true );
$img = imagecreatetruecolor( 2, 2 );
ob_start();
imagejpeg( $img );
file_put_contents( "$dir/media/t3_x/0.jpg", ob_get_clean() );

$media = $db->prepare( 'INSERT INTO media (fullname, n, url, local_path, status, attempts) VALUES (?,?,?,?,?,?)' );
foreach (
	array(
		array( 't3_x', 0, 'https://i.redd.it/x.jpg', 'media/t3_x/0.jpg', 'done', 0 ),
		array( 't3_both', 0, 'https://i.redd.it/both.png', null, 'pending', 1 ),
		array( 't3_old', 0, 'https://i.redd.it/old.jpg', null, 'failed', 3 ),
	) as $row
) {
	$media->execute( $row );
}
$db->exec( "INSERT INTO sync_state VALUES ('upvoted', 1), ('saved', 1)" );
$db = null;
echo "Built $dir/archive.db\n";
