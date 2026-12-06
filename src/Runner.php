<?php
namespace ArchiveForReddit;

use ArchiveForReddit\Jobs\{Fill, Import, JobResult, Media, Sync};
use ArchiveForReddit\Reddit\{AuthFailed, Client};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs one user's jobs in order (import, sync, fill, media) within a time budget, from cron or WP-CLI.
 * Cron events are per user: `afr_run` with [ $user_id ], a six-hourly one plus single follow-ups.
 */
class Runner {
	const HOOK      = 'afr_run';
	const SCHEDULE  = 'afr_six_hours';
	const BUDGET    = 50;
	/** How long a sync stays fresh when its listings are complete. */
	const SYNC_EVERY = 6 * HOUR_IN_SECONDS;
	/** Wait before a follow-up when nothing says how long. */
	const FOLLOW_UP = 60;
	/** Wait before retrying a job that failed with an error: not every minute against an API that is down. */
	const ERROR_WAIT = 15 * MINUTE_IN_SECONDS;
	/** A lock outlives the budget by this much before another runner may take it over. */
	const LOCK_SLACK  = 120;
	const LOCK_PREFIX = 'afr_lock_';

	public static function register(): void {
		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				$schedules[ self::SCHEDULE ] = array(
					'interval' => self::SYNC_EVERY,
					'display'  => __( 'Every six hours', 'archive-for-reddit' ),
				);
				return $schedules;
			}
		);
		add_action( self::HOOK, array( self::class, 'run_user' ) );
	}

	/** Queues the user's six-hourly run (once) and a run now. Call when a connection or an import gives them work. */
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
			return new JobResult( 0, true, null, array( 'Another run for this user is in progress.' ) );
		}
		try {
			return self::run_locked( $user_id, $budget_seconds, $follow_up );
		} finally {
			self::release( $user_id, $lock );
		}
	}

	private static function run_locked( int $user_id, int $budget_seconds, bool $follow_up ): JobResult {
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

		foreach ( Import::pending( $user_id ) as $path ) {
			if ( microtime( true ) >= $deadline ) {
				$finished = false;
				break;
			}
			$take( ( new Import( $archive, $user_id ) )->run( $path, $deadline ) );
		}

		if ( 'connected' === $account->status ) {
			if ( self::sync_due( $archive, $account ) ) {
				$result = ( new Sync( $archive, $media, $client, $account->username ) )->run( $now_gmt, $deadline );
				// A refused login marks the account (through the client): nothing to retry until it's reconnected.
				$take( $result, 'connected' === $account->status );
				$synced    = $result->finished && ! $result->errors;
				$sync_wait = $result->wait_seconds;
			}
			// Reddit asked us to wait: Fill would only be turned away too.
			if ( 'connected' === $account->status && null === $sync_wait ) {
				try {
					$take( ( new Fill( $archive, $media, $client, $account->imported_upvote_images ) )->run( $deadline ) );
				} catch ( AuthFailed $e ) {
					$errors[] = $e->getMessage();
					self::mark_needs_reconnect( $user_id, $e->getMessage() );
					$account->status = 'needs_reconnect';
				}
			}
		}

		$take( ( new Media( $media, $user_id ) )->run( $deadline ) );

		self::record( $user_id, $synced ? $now_gmt : null, array_values( array_unique( $errors ) ) );

		$wait = $waits ? min( $waits ) : null;
		if ( ! $finished && $follow_up ) {
			wp_schedule_single_event( time() + ( $wait ?? ( $failed ? self::ERROR_WAIT : self::FOLLOW_UP ) ), self::HOOK, array( $user_id ) );
		}
		return new JobResult( $done, $finished, $wait, array_values( array_unique( $errors ) ) );
	}

	/** Never synced, a listing walk that didn't finish, or the last sync six hours ago. */
	private static function sync_due( Archive $archive, Account $account ): bool {
		if ( '' === $account->last_sync ) {
			return true;
		}
		foreach ( Archive::SOURCES_ORDER as $source ) {
			if ( null !== $archive->listing_cursor( $source ) || ! $archive->listing_complete( $source ) ) {
				return true;
			}
		}
		$at = strtotime( $account->last_sync . ' UTC' );
		return false === $at || time() - $at >= self::SYNC_EVERY;
	}

	/** Writes last_sync and last_error onto the stored account, which may have changed since the run began. */
	private static function record( int $user_id, ?string $synced_gmt, array $errors ): void {
		if ( ! get_userdata( $user_id ) ) {
			return;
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
	private static function acquire( int $user_id, int $budget_seconds ): ?string {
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
	private static function release( int $user_id, string $value ): void {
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
