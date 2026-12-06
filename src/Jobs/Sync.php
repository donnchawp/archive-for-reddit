<?php
namespace ArchiveForReddit\Jobs;

use ArchiveForReddit\{Archive, Images, Item, MediaQueue};
use ArchiveForReddit\Reddit\{Client, RateLimited, RedditError};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Walks the user's upvoted and saved listings into the archive. A walk that doesn't finish keeps its
 * cursor (after, position, start time) so the next run resumes it, reading the whole listing.
 */
class Sync {
	const PAGE_SIZE = 100;

	private Archive $archive;
	private MediaQueue $media;
	private Client $client;
	private string $username;

	public function __construct( Archive $archive, MediaQueue $media, Client $client, string $username ) {
		$this->archive  = $archive;
		$this->media    = $media;
		$this->client   = $client;
		$this->username = $username;
	}

	/** @param float $deadline microtime(true) after which no further page is fetched. */
	public function run( string $now_gmt, float $deadline ): JobResult {
		$done = 0;
		foreach ( Archive::SOURCES_ORDER as $source ) {
			try {
				if ( ! $this->walk( $source, $now_gmt, $deadline, $done ) ) {
					return new JobResult( $done, false );
				}
			} catch ( RateLimited $e ) {
				return new JobResult( $done, false, $e->wait_seconds );
			} catch ( RedditError $e ) {
				return new JobResult( $done, false, null, array( $e->getMessage() ) );
			}
		}
		return new JobResult( $done, true );
	}

	/** @return bool True when the listing is complete; false when the deadline stopped it. */
	private function walk( string $source, string $now_gmt, float $deadline, int &$done ): bool {
		$cursor   = $this->archive->listing_cursor( $source );
		$resuming = null !== $cursor;
		// A walk that didn't finish may have left a gap below what it stored: read the whole listing.
		$full     = $resuming || ! $this->archive->listing_complete( $source );
		$after    = $cursor['after'] ?? null;
		$position = $cursor['position'] ?? 0;
		// A resumed walk keeps its first run's time as the sort base so its positions still sort below the earlier pages.
		$sort_base = $cursor['started_gmt'] ?? $now_gmt;
		$known_run = 0;

		while ( true ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			$params = array( 'limit' => self::PAGE_SIZE );
			if ( $after ) {
				$params['after'] = $after;
			}
			$page = $this->client->get( "/user/{$this->username}/{$source}", $params )['data'] ?? array();
			$page['children'] = $page['children'] ?? array();

			if ( $resuming && ! $page['children'] ) {
				// The cursor's item has left the listing, so Reddit has nothing after it: start over from the top.
				$resuming  = false;
				$after     = null;
				$position  = 0;
				$sort_base = $now_gmt;
				$this->archive->set_listing_cursor( $source, null );
				continue;
			}
			$resuming = false;
			$this->archive->set_listing_complete( $source, false );
			foreach ( $page['children'] as $child ) {
				if ( ! in_array( $child['kind'] ?? '', array( 't1', 't3' ), true ) || ! isset( $child['data']['name'] ) ) {
					continue;
				}
				$item = Item::from_child( $child );
				if ( $this->archive->record_api( $item, $source, $now_gmt, $position++, $sort_base ) ) {
					$known_run = 0;
					++$done;
				} else {
					++$known_run;
				}
				$urls = Images::extract( $item->raw );
				if ( $urls ) {
					$this->media->add( $item->fullname, $urls );
				}
				if ( StopRule::should_stop( $known_run, $full ) ) {
					break 2;
				}
			}

			$after = $page['after'] ?? null;
			if ( ! $after ) {
				break;
			}
			$this->archive->set_listing_cursor( $source, array( 'after' => $after, 'position' => $position, 'started_gmt' => $sort_base ) );
		}

		$this->archive->set_listing_cursor( $source, null );
		$this->archive->set_listing_complete( $source, true );
		return true;
	}
}
