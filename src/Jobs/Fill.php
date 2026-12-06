<?php
namespace ArchiveForReddit\Jobs;

use ArchiveForReddit\{Archive, Images, Item, MediaQueue};
use ArchiveForReddit\Reddit\{AuthFailed, Client, RateLimited, RedditError};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fills bare links (items known only from Reddit's data export) with their content, 100 per /api/info
 * request. Before that, with the "imported upvote images" setting on, queues images for upvote-only
 * imported items that were filled while it was off.
 */
class Fill {
	const BATCH         = 100;
	const BACKLOG_BATCH = 200;

	private Archive $archive;
	private MediaQueue $media;
	private Client $client;
	private bool $imported_upvote_images;

	public function __construct( Archive $archive, MediaQueue $media, Client $client, bool $imported_upvote_images ) {
		$this->archive                = $archive;
		$this->media                  = $media;
		$this->client                 = $client;
		$this->imported_upvote_images = $imported_upvote_images;
	}

	/**
	 * @param float $deadline microtime(true) after which no further request is sent.
	 * @throws AuthFailed The runner handles it.
	 */
	public function run( float $deadline ): JobResult {
		$done = 0;
		if ( ! $this->queue_backlog( $deadline ) ) {
			return new JobResult( $done, false );
		}

		// Asked for once per run: an id Reddit doesn't return is retried next run, not straight away.
		$tried = array();
		while ( true ) {
			if ( microtime( true ) >= $deadline ) {
				return new JobResult( $done, false );
			}
			$ids = array_slice( array_values( array_diff( $this->archive->bare_links( self::BATCH + count( $tried ) ), $tried ) ), 0, self::BATCH );
			if ( ! $ids ) {
				return new JobResult( $done, ! $this->archive->bare_links( 1 ) );
			}
			try {
				$children = $this->client->get( '/api/info', array( 'id' => implode( ',', $ids ) ) )['data']['children'] ?? array();
			} catch ( AuthFailed $e ) {
				throw $e;
			} catch ( RateLimited $e ) {
				return new JobResult( $done, false, $e->wait_seconds );
			} catch ( RedditError $e ) {
				return new JobResult( $done, false, null, array( $e->getMessage() ) );
			}

			// Reddit answers in its own order: match by fullname.
			$found = array();
			foreach ( $children as $child ) {
				$name = $child['data']['name'] ?? null;
				if ( is_string( $name ) && in_array( $child['kind'] ?? '', array( 't1', 't3' ), true ) && in_array( $name, $ids, true ) ) {
					$found[ $name ] = $child;
				}
			}
			foreach ( $ids as $id ) {
				$tried[] = $id;
				if ( ! isset( $found[ $id ] ) ) {
					$this->archive->fill_failed( $id );
					continue;
				}
				$item = Item::from_child( $found[ $id ] );
				$this->archive->fill( $item );
				if ( $this->archive->queues_images( $id, $this->imported_upvote_images ) ) {
					$urls = Images::extract( $item->raw );
					if ( $urls ) {
						$this->media->add( $id, $urls );
					}
				}
				++$done;
			}
		}
	}

	/** @return bool False when the deadline stopped the scan. */
	private function queue_backlog( float $deadline ): bool {
		if ( ! $this->imported_upvote_images ) {
			// Forget the scan so turning the setting on later starts from the beginning.
			$this->archive->set_backlog_cursor( 0 );
			return true;
		}
		$cursor = $this->archive->backlog_cursor();
		while ( true ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			$rows = $this->archive->upvote_image_backlog( $cursor, self::BACKLOG_BATCH );
			if ( ! $rows ) {
				return true;
			}
			foreach ( $rows as $row ) {
				$raw  = json_decode( $row->raw_json, true );
				$urls = is_array( $raw ) ? Images::extract( $raw ) : array();
				if ( $urls ) {
					$this->media->add( $row->fullname, $urls );
				}
				$cursor = (int) $row->id;
			}
			$this->archive->set_backlog_cursor( $cursor );
		}
	}
}
