<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\CsvExport;

function csv_item( array $over = array() ): array {
	return array_merge(
		array(
			'fullname'          => 't3_abc',
			'kind'              => 'post',
			'subreddit'         => 'AskIreland',
			'author'            => 'dave',
			'title'             => 'Best chipper in Cork?',
			'body'              => 'Asking for a friend.',
			'url'               => 'https://www.reddit.com/r/AskIreland/comments/abc/x/',
			'permalink'         => 'https://www.reddit.com/r/AskIreland/comments/abc/x/',
			'created_utc'       => 1764900300,
			'upvoted_first_seen' => null,
			'saved_first_seen'  => null,
			'upvoted_exported'  => null,
			'saved_exported'    => null,
			'media_paths'       => array(),
			'media_urls'        => array(),
		),
		$over
	);
}

check( 'columns are the documented ones', array( 'id', 'kind', 'sources', 'subreddit', 'author', 'title', 'body', 'url', 'permalink', 'created_utc', 'first_seen', 'media_paths', 'media_urls' ) === CsvExport::COLUMNS );

$both = CsvExport::row( csv_item( array( 'upvoted_first_seen' => '2026-03-02 10:00:00', 'saved_first_seen' => '2026-03-01 09:00:00' ) ) );
check( 'both sources is both', 'both' === $both[2] && 't3_abc' === $both[0] && '2026-03-01T09:00:00Z' === $both[10] && '2025-12-05T02:05:00Z' === $both[9], $both );

$bare = CsvExport::row( csv_item( array( 'created_utc' => null, 'title' => 't3_abc', 'author' => '', 'body' => '', 'url' => '', 'saved_exported' => '2026-03-05 00:00:00' ) ) );
check( 'bare link has empty created_utc', '' === $bare[9] && 'saved' === $bare[2], $bare );

$imported = CsvExport::row( csv_item( array( 'upvoted_exported' => '2026-03-09 00:00:00', 'saved_exported' => '2026-03-05 00:00:00' ) ) );
check( 'import-only first_seen is the export mark', '2026-03-05T00:00:00Z' === $imported[10] && 'both' === $imported[2], $imported );

$mixed = CsvExport::row( csv_item( array( 'upvoted_first_seen' => '2026-03-02 10:00:00', 'saved_exported' => '2026-03-01 00:00:00' ) ) );
check( 'an API sighting wins over an earlier export mark', '2026-03-02T10:00:00Z' === $mixed[10], $mixed );

$media = CsvExport::row( csv_item( array( 'saved_first_seen' => '2026-03-01 09:00:00', 'media_paths' => array( '1/t3_abc/1.jpg', '1/t3_abc/2.png' ), 'media_urls' => array( 'https://i.redd.it/a.jpg', 'https://i.redd.it/b.png' ) ) ) );
check( 'multiple media are joined with " | "', '1/t3_abc/1.jpg | 1/t3_abc/2.png' === $media[11] && 'https://i.redd.it/a.jpg | https://i.redd.it/b.png' === $media[12], $media );

foreach ( array( '=HYPERLINK("http://evil","x")', '+1', '-2', '@SUM(A1)', "\tcmd", "\rcmd" ) as $payload ) {
	$row = CsvExport::row( csv_item( array( 'saved_first_seen' => '2026-03-01 09:00:00', 'title' => $payload, 'body' => $payload ) ) );
	check( 'a cell starting with ' . json_encode( $payload[0] ) . ' is quoted with a single quote', "'" . $payload === $row[5] && "'" . $payload === $row[6], $row );
}

$plain = CsvExport::row( csv_item( array( 'saved_first_seen' => '2026-03-01 09:00:00', 'title' => 'Plain = fine' ) ) );
check( 'a cell with = inside is left alone', 'Plain = fine' === $plain[5] );

finish();
