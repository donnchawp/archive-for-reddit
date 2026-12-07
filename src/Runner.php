<?php
namespace ArchiveForReddit;

use ArchiveForReddit\Jobs\{Fill, Import, JobResult, Media, Sync};
use ArchiveForReddit\Reddit\{AuthFailed, Client};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/**
 * Runs one user's jobs in order (import, sync, fill, media) within a time budget, from cron or WP-CLI.
 * Cron events are per user: `afr_run` with [ $user_id ], an hourly one plus single follow-ups.
 */
class Runner {
	const HOOK      = 'afr_run';
	const SCHEDULE  = 'afr_hourly';
	const BUDGET    = 50;
	/** How long a sync stays fresh when its listings are complete. */
	const SYNC_EVERY = HOUR_IN_SECONDS;
	/** Wait before a follow-up when nothing says how long. */
	const FOLLOW_UP = 60;
	/** Wait before retrying a job that failed with an error: not every minute against an API that is down. */
	const ERROR_WAIT = 15 * MINUTE_IN_SECONDS;
	/** A lock outlives the budget by this much before another runner may take it over. */
	const LOCK_SLACK  = 120;
	const LOCK_PREFIX = 'afr_lock_';
	/** The error a run reports when another run holds the user's lock. */
	const LOCKED = 'Another run for this user is in progress.';

	public static function register(): void {
		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				$schedules[ self::SCHEDULE ] = array(
					'interval' => self::SYNC_EVERY,
					'display'  => __( 'Every hour', 'archive-for-reddit' ),
				);
				return $schedules;
			}
		);
		add_action( self::HOOK, array( self::class, 'run_user' ) );
	}

	/** Queues the user's hourly run (once) and a run now. Call when a connection or an import gives them work. */
	public static function schedule( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		if ( ! self::has_recurring_event( $user_id ) ) {
			wp_schedule_event( time() + self::SYNC_EVERY, self::SCHEDULE, self::HOOK, array( $user_id ) );
		}
		wp_schedule_single_event( time(), self::HOOK, array( $user_id ) );
	}

	public static function lock_key( int $user_id ): string {
		return self::LOCK_PREFIX . $user_id;
	}

	/**
	 * @param bool $follow_up Queue a single event when work remains. The CLI loops itself and passes false.
	 * @return JobResult done/finished/wait_seconds/errors summed over the jobs that ran. A user who may not
	 *                   run, or who is already being run, is a finished run that did nothing.
	 */
	public static function run_user( int $user_id, int $budget_seconds = self::BUDGET, bool $follow_up = true ): JobResult {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user || ! user_can( $user, Plugin::CAP ) ) {
			return new JobResult( 0, true );
		}
		// The lock is what keeps it to one process per user: Media's one-a-second pacing is per process,
		// so two processes for one user would double the rate Reddit's image hosts see.
		$lock = self::acquire( $user_id, $budget_seconds );
		if ( null === $lock ) {
			// Whoever holds the lock may have read its work before this run's reason (an upload, a connection)
			// existed, and the event that brought us here is spent: come back.
			if ( $follow_up ) {
				wp_schedule_single_event( time() + self::FOLLOW_UP, self::HOOK, array( $user_id ) );
			}
			return new JobResult( 0, true, null, array( self::LOCKED ) );
		}
		try {
			return PostTypes::deferring_term_counts( fn() => self::run_locked( $user_id, $budget_seconds, $follow_up ) );
		} finally {
			self::release( $user_id, $lock );
		}
	}

	private static function run_locked( int $user_id, int $budget_seconds, bool $follow_up ): JobResult {
		// Room for the budget and the slack the lock allows. Where PHP sets no limit (the CLI), none is imposed.
		if ( 0 !== (int) ini_get( 'max_execution_time' ) && function_exists( 'set_time_limit' ) ) {
			set_time_limit( $budget_seconds + self::LOCK_SLACK ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a run gets the time budget it was given.
		}
		$deadline = microtime( true ) + $budget_seconds;
		$now_gmt  = gmdate( 'Y-m-d H:i:s' );
		$archive  = new Archive( $user_id );
		$media    = new MediaQueue( $user_id );
		$account  = Account::get( $user_id );
		$client   = new Client( $account );

		$done     = 0;
		$finished = true;
		$waits    = array();
		$errors   = array();
		$failed   = false;
		$synced   = false;
		$sync_wait = null;
		/** Adds a job's result. $retry is false for work that can't succeed until something else changes. */
		$take = function ( JobResult $result, bool $retry = true ) use ( &$done, &$finished, &$waits, &$errors, &$failed ): void {
			$done  += $result->done;
			$errors = array_merge( $errors, $result->errors );
			if ( ! $result->finished && $retry ) {
				$finished = false;
				if ( null !== $result->wait_seconds ) {
					$waits[] = $result->wait_seconds;
				} elseif ( $result->errors ) {
					$failed = true;
				}
			}
		};

		/**
		 * Runs a job. One that throws (WordPress refusing a post, a bug) gives an error result like any other, so it
		 * gets last_error and the error wait instead of ending the run. A refused login is the caller's to handle.
		 */
		$attempt = static function ( callable $job ): JobResult {
			try {
				return $job();
			} catch ( AuthFailed $e ) {
				throw $e;
			} catch ( \Throwable $e ) {
				return new JobResult( 0, false, null, array( $e->getMessage() ) );
			}
		};

		foreach ( Import::pending( $user_id ) as $path ) {
			if ( microtime( true ) >= $deadline ) {
				$finished = false;
				break;
			}
			$take( $attempt( fn() => ( new Import( $archive, $user_id ) )->run( $path, $deadline ) ) );
		}

		if ( 'connected' === $account->status ) {
			if ( self::sync_due( $archive, $account ) ) {
				$result = $attempt( fn() => ( new Sync( $archive, $media, $client, $account->username ) )->run( $now_gmt, $deadline ) );
				// A refused login marks the account (through the client): nothing to retry until it's reconnected.
				$take( $result, 'connected' === $account->status );
				$synced    = $result->finished && ! $result->errors;
				$sync_wait = $result->wait_seconds;
			}
			// Reddit asked us to wait: Fill would only be turned away too.
			if ( 'connected' === $account->status && null === $sync_wait ) {
				try {
					$take( $attempt( fn() => ( new Fill( $archive, $media, $client, $account->imported_upvote_images ) )->run( $deadline ) ) );
				} catch ( AuthFailed $e ) {
					$errors[] = $e->getMessage();
					self::mark_needs_reconnect( $user_id, $e->getMessage() );
					$account->status = 'needs_reconnect';
				}
			}
		}

		$take( $attempt( fn() => ( new Media( $media, $user_id ) )->run( $deadline ) ) );

		$present = self::record( $user_id, $synced ? $now_gmt : null, array_values( array_unique( $errors ) ) );
		if ( ! $present ) {
			// Deleted while this run was going: the delete cleared what existed then, not what was written since.
			Lifecycle::delete_user_archive( $user_id );
		}

		$wait = $waits ? min( $waits ) : null;
		if ( ! $finished && $follow_up && $present ) {
			wp_schedule_single_event( time() + ( $wait ?? ( $failed ? self::ERROR_WAIT : self::FOLLOW_UP ) ), self::HOOK, array( $user_id ) );
		}
		return new JobResult( $done, $finished, $wait, array_values( array_unique( $errors ) ) );
	}

	/** @return list<int> Users with the capability and a connected account, a queued import or queued images. */
	public static function users_with_work(): array {
		return array_values(
			array_filter(
				self::candidates(),
				static function ( int $user_id ): bool {
					return 'connected' === Account::get( $user_id )->status
						|| Import::pending( $user_id )
						|| ( new MediaQueue( $user_id ) )->pending( 1 );
				}
			)
		);
	}

	/** @return list<int> Users with the capability who have an account, an archive or a queue. */
	public static function candidates(): array {
		global $wpdb;
		$ids = $wpdb->get_col( 'SELECT DISTINCT user_id FROM ' . Storage::table( 'items' ) . ' UNION SELECT DISTINCT user_id FROM ' . Storage::table( 'media' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names only.
		// The login is network-wide user meta; the import queue is this site's user option.
		foreach ( array( Account::META, $wpdb->get_blog_prefix() . Import::PENDING_META ) as $key ) {
			$ids = array_merge( $ids, get_users( array( 'meta_key' => $key, 'fields' => 'ID', 'number' => -1 ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
		$ids = array_unique( array_map( 'intval', $ids ) );
		sort( $ids );
		return array_values( array_filter( $ids, static fn( int $id ): bool => user_can( $id, Plugin::CAP ) ) );
	}

	/** Never synced, a listing walk that didn't finish, or the last sync an hour ago. */
	private static function sync_due( Archive $archive, Account $account ): bool {
		if ( '' === $account->last_sync ) {
			return true;
		}
		foreach ( Archive::SOURCES as $source ) {
			if ( null !== $archive->listing_cursor( $source ) || ! $archive->listing_complete( $source ) ) {
				return true;
			}
		}
		$at = strtotime( $account->last_sync . ' UTC' );
		return false === $at || time() - $at >= self::SYNC_EVERY;
	}

	/** Writes last_sync and last_error onto the stored account, which may have changed since the run began. */
	private static function record( int $user_id, ?string $synced_gmt, array $errors ): bool {
		global $wpdb;
		// Asked of the database, not get_userdata(): a delete from wp-admin runs in another process and can't clear
		// this process's cached copy of the user.
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->users WHERE ID = %d", $user_id ) ) ) {
			return false;
		}
		$account = Account::get( $user_id );
		$before  = array( $account->last_sync, $account->last_error );
		if ( null !== $synced_gmt ) {
			$account->last_sync = $synced_gmt;
		}
		if ( $errors ) {
			$account->last_error = implode( ' ', array_slice( $errors, 0, 3 ) );
		} elseif ( 'connected' === $account->status ) {
			$account->last_error = '';
		}
		if ( $before !== array( $account->last_sync, $account->last_error ) ) {
			$account->save();
		}
		return true;
	}

	private static function mark_needs_reconnect( int $user_id, string $why ): void {
		$account = Account::get( $user_id );
		if ( 'connected' === $account->status ) {
			$account->status     = 'needs_reconnect';
			$account->last_error = $why;
			$account->save();
		}
	}

	private static function has_recurring_event( int $user_id ): bool {
		foreach ( _get_cron_array() ?: array() as $hooks ) {
			foreach ( $hooks[ self::HOOK ] ?? array() as $event ) {
				if ( self::SCHEDULE === $event['schedule'] && array( $user_id ) === $event['args'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/* The lock: an option holding "<expiry>:<token>", inserted with INSERT IGNORE so only one runner can create it. */

	/** @return ?string The lock's value (to release it with), or null when someone else holds it. */
	public static function acquire( int $user_id, int $budget_seconds ): ?string {
		global $wpdb;
		$key   = self::lock_key( $user_id );
		$value = ( time() + max( 0, $budget_seconds ) + self::LOCK_SLACK ) . ':' . wp_generate_password( 12, false );
		if ( self::insert_lock( $key, $value ) ) {
			return $value;
		}
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $key ) );
		if ( null !== $held ) {
			if ( (int) $held > time() ) {
				return null;
			}
			// Expired: its runner died or overran. Deleting that exact value means two takers can't both succeed
			// (the loser's insert finds the winner's lock).
			$wpdb->delete( $wpdb->options, array( 'option_name' => $key, 'option_value' => $held ) );
			wp_cache_delete( $key, 'options' );
		}
		return self::insert_lock( $key, $value ) ? $value : null;
	}

	private static function insert_lock( string $key, string $value ): bool {
		global $wpdb;
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $value ) );
		if ( 1 === (int) $inserted ) {
			// Written behind WordPress's back: forget that it once knew the option didn't exist.
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return true;
		}
		return false;
	}

	/** Releases only our own lock: after a takeover the lock in place is someone else's. */
	public static function release( int $user_id, string $value ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::lock_key( $user_id ), 'option_value' => $value ) );
		wp_cache_delete( self::lock_key( $user_id ), 'options' );
	}

	/** Drops the user's lock whoever holds it (the user is going away). */
	public static function forget_lock( int $user_id ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::lock_key( $user_id ) ) );
		wp_cache_delete( self::lock_key( $user_id ), 'options' );
	}
}
