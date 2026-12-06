<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Archive for Reddit from the command line. The commands are plain methods, so they can be called
 * without WP-CLI: errors then throw a RuntimeException and output is echoed.
 */
class Cli {
	/** Longest single wait in a --budget=0 loop; a longer ask is waited out over several passes. */
	const MAX_NAP = 300;

	/**
	 * Runs the jobs (import, sync, fill, images) for users who have the archive capability.
	 *
	 * Without --user, runs every user with the capability who has a connected account, a queued import
	 * or queued images.
	 *
	 * ## OPTIONS
	 *
	 * [--user=<id|login>]
	 * : Run one user.
	 *
	 * [--budget=<seconds>]
	 * : Stop starting new work after this long. 0 keeps going until nothing is left, waiting out
	 * rate limits. Default 50.
	 *
	 * @param string[]              $args
	 * @param array<string,string>  $assoc_args
	 */
	public function run( $args, $assoc_args ): void {
		$budget = Runner::BUDGET;
		if ( isset( $assoc_args['budget'] ) ) {
			if ( ! is_numeric( $assoc_args['budget'] ) || (int) $assoc_args['budget'] < 0 ) {
				self::fail( '--budget must be a number of seconds, 0 or more.' );
			}
			$budget = (int) $assoc_args['budget'];
		}
		$ids = '' !== self::user_ref( $assoc_args ) ? array( self::resolve_user( self::user_ref( $assoc_args ) ) ) : Runner::users_with_work();
		if ( ! $ids ) {
			self::say( 'Nothing to run: no user with the capability has a connected account, a queued import or queued images.' );
		}
		foreach ( $ids as $user_id ) {
			self::run_one( $user_id, $budget );
		}
	}

	/**
	 * Queues a Reddit data export (.zip) for a user. `run` imports it.
	 *
	 * ## OPTIONS
	 *
	 * <zip>
	 * : Path to the export zip.
	 *
	 * --user=<id|login>
	 * : Whose archive it goes into.
	 *
	 * @param string[]              $args
	 * @param array<string,string>  $assoc_args
	 */
	public function import( $args, $assoc_args ): void {
		$user_id = self::resolve_user( self::user_ref( $assoc_args ) );
		$path    = isset( $args[0] ) ? realpath( (string) $args[0] ) : false;
		if ( false === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			self::fail( 'Cannot read ' . ( $args[0] ?? 'a zip' ) . '.' );
		}
		$notice = Settings::store_import( $user_id, $path, basename( $path ) );
		if ( 'import_queued' === $notice ) {
			self::say( "Queued for user $user_id. Import it with: wp archive-for-reddit run --user=$user_id" );
		} elseif ( 'import_known' === $notice ) {
			self::say( Settings::notices()[ $notice ] );
		} else {
			self::fail( Settings::notices()[ $notice ] ?? 'The import failed.' );
		}
	}

	/**
	 * Copies the Python prototype's archive into a user's archive: items with their first-seen dates and
	 * order, archived text and downloaded images. Reads the data folder without changing it; running it again
	 * adds nothing, except images an earlier run could not copy.
	 *
	 * If the archive already holds items from a sync, those items move to the prototype's first-seen and sort dates
	 * when those are earlier (never later); everything else about them is left as it is.
	 *
	 * The database is opened read-only, but one in WAL mode (the prototype's default) needs its folder writable for
	 * lock files: on a read-only folder, copy the data folder somewhere writable and migrate the copy.
	 *
	 * ## OPTIONS
	 *
	 * <data_dir>
	 * : The prototype's data folder, holding archive.db and media/.
	 *
	 * --user=<id|login>
	 * : Whose archive it goes into.
	 *
	 * @subcommand migrate-python
	 *
	 * @param string[]              $args
	 * @param array<string,string>  $assoc_args
	 */
	public function migrate_python( $args, $assoc_args ): void {
		$user_id = self::resolve_user( self::user_ref( $assoc_args ) );
		$dir     = isset( $args[0] ) ? realpath( (string) $args[0] ) : false;
		if ( false === $dir || ! is_dir( $dir ) ) {
			self::fail( 'No such folder: ' . ( $args[0] ?? '(none given)' ) );
		}
		try {
			$result = Migrate::run( $user_id, $dir, static fn( int $done, int $total ) => self::say( "  $done of $total items" ) );
		} catch ( \RuntimeException $e ) {
			self::fail( $e->getMessage() );
		}
		self::say(
			sprintf(
				'User %d: %d items added, %d existing items moved to earlier dates, %d images copied, %d images left to download, %d carried over as failed, %d items skipped (no usable data).',
				$user_id,
				$result['items'],
				$result['moved'],
				$result['media'],
				$result['queued'],
				$result['failed'],
				$result['skipped']
			)
		);
	}

	/**
	 * Shows what a user's archive holds and where their connection stands.
	 *
	 * ## OPTIONS
	 *
	 * [--user=<id|login>]
	 * : One user. Without it, every user with the capability who has an account, an archive or a queue.
	 *
	 * @param string[]              $args
	 * @param array<string,string>  $assoc_args
	 */
	public function status( $args, $assoc_args ): void {
		$ids = '' !== self::user_ref( $assoc_args ) ? array( self::resolve_user( self::user_ref( $assoc_args ) ) ) : Runner::candidates();
		foreach ( $ids as $user_id ) {
			$account = Account::get( $user_id );
			// Only these fields: the account also holds the refresh token.
			self::say( self::label( $user_id ) );
			foreach (
				array(
					'items'           => self::count( 'items', $user_id, '' ),
					'bare links'      => self::count( 'items', $user_id, 'AND filled = 0' ),
					'pending media'   => self::count( 'media', $user_id, "AND status = 'pending'" ),
					'pending imports' => count( Jobs\Import::pending( $user_id ) ),
					'account'         => $account->status,
					'last sync'       => '' !== $account->last_sync ? $account->last_sync . ' UTC' : 'never',
					'last error'      => '' !== $account->last_error ? $account->last_error : 'none',
				) as $label => $value
			) {
				self::say( sprintf( '  %-16s %s', $label . ':', $value ) );
			}
		}
	}

	private static function run_one( int $user_id, int $budget ): void {
		$done   = 0;
		$errors = array();
		do {
			// Budget 0: one pass at a time until the user's work is done, waiting out what Reddit asks for.
			$result = Runner::run_user( $user_id, $budget > 0 ? $budget : Runner::BUDGET, $budget > 0 );
			$done  += $result->done;
			$errors = array_merge( $errors, $result->errors );
			if ( 0 === $budget && ! $result->finished ) {
				if ( null !== $result->wait_seconds ) {
					$nap = min( $result->wait_seconds, self::MAX_NAP );
					self::say( "User $user_id: waiting {$nap}s." );
					sleep( $nap );
				} elseif ( 0 === $result->done ) {
					break; // No progress and nothing to wait for: another pass would only repeat this one.
				}
				// A long run would otherwise keep every post and meta it touched in this process's object cache.
				// (A persistent cache that can't drop only its in-memory copy is left alone.)
				if ( wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
		} while ( 0 === $budget && ! $result->finished );

		$locked = in_array( Runner::LOCKED, $errors, true );
		self::say( sprintf( '%s: %d processed, %s.', self::label( $user_id ), $done, $locked ? 'skipped (locked)' : ( $result->finished ? 'nothing left' : 'more to do' ) ) );
		foreach ( array_unique( $errors ) as $error ) {
			self::say( '  ' . $error );
		}
	}

	/** "User 12 (login)", or "User 12 (?)" for a user who is gone. */
	private static function label( int $user_id ): string {
		$user = get_userdata( $user_id );
		return sprintf( 'User %d (%s)', $user_id, $user ? $user->user_login : '?' );
	}

	/**
	 * Which user --user names. WP-CLI keeps --user as its own global option: it logs that user in and the
	 * command never sees the flag, so the logged-in user is the answer there. A direct call may still pass it.
	 *
	 * @param array<string,string> $assoc_args
	 */
	private static function user_ref( array $assoc_args ): string {
		if ( isset( $assoc_args['user'] ) ) {
			return (string) $assoc_args['user'];
		}
		return get_current_user_id() > 0 ? (string) get_current_user_id() : '';
	}

	/** A user with the capability, by ID or login. */
	private static function resolve_user( string $ref ): int {
		if ( '' === $ref ) {
			self::fail( '--user is required.' );
		}
		$user = ctype_digit( $ref ) ? get_userdata( (int) $ref ) : false;
		$user = $user ? $user : get_user_by( 'login', $ref );
		if ( ! $user ) {
			self::fail( "No such user: $ref" );
		}
		if ( ! user_can( $user, Plugin::CAP ) ) {
			self::fail( "User {$user->user_login} does not have the " . Plugin::CAP . ' capability.' );
		}
		return (int) $user->ID;
	}

	private static function count( string $table, int $user_id, string $where ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Storage::table( $table ) . " WHERE user_id = %d $where", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments from this class.
	}

	private static function say( string $message ): void {
		if ( class_exists( '\WP_CLI' ) ) {
			\WP_CLI::line( $message );
		} else {
			echo $message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- command line output.
		}
	}

	private static function fail( string $message ): never {
		if ( class_exists( '\WP_CLI' ) ) {
			\WP_CLI::error( $message );
		}
		throw new \RuntimeException( $message );
	}
}
