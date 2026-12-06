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
		$ids = isset( $assoc_args['user'] ) ? array( self::resolve_user( (string) $assoc_args['user'] ) ) : self::users_with_work();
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
		$user_id = self::resolve_user( (string) ( $assoc_args['user'] ?? '' ) );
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
		$ids = isset( $assoc_args['user'] ) ? array( self::resolve_user( (string) $assoc_args['user'] ) ) : self::candidates();
		foreach ( $ids as $user_id ) {
			$account = Account::get( $user_id );
			$user    = get_userdata( $user_id );
			// Only these fields: the account also holds the refresh token.
			self::say( sprintf( 'User %d (%s)', $user_id, $user ? $user->user_login : '?' ) );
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
					sleep( $result->wait_seconds );
				} elseif ( $result->errors && 0 === $result->done ) {
					break; // Failing the same way again won't help.
				}
			}
		} while ( 0 === $budget && ! $result->finished );

		$user = get_userdata( $user_id );
		self::say( sprintf( 'User %d (%s): %d processed, %s.', $user_id, $user ? $user->user_login : '?', $done, $result->finished ? 'nothing left' : 'more to do' ) );
		foreach ( array_unique( $errors ) as $error ) {
			self::say( '  ' . $error );
		}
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

	/** @return list<int> Users with the capability and a connected account, a queued import or queued images. */
	private static function users_with_work(): array {
		return array_values(
			array_filter(
				self::candidates(),
				static function ( int $user_id ): bool {
					return 'connected' === Account::get( $user_id )->status
						|| Jobs\Import::pending( $user_id )
						|| ( new MediaQueue( $user_id ) )->pending( 1 );
				}
			)
		);
	}

	/** @return list<int> Users with the capability who have an account, an archive or a queue. */
	private static function candidates(): array {
		global $wpdb;
		$ids = $wpdb->get_col( 'SELECT DISTINCT user_id FROM ' . Storage::table( 'items' ) . ' UNION SELECT DISTINCT user_id FROM ' . Storage::table( 'media' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names only.
		foreach ( array( Account::META, Jobs\Import::PENDING_META ) as $key ) {
			$ids = array_merge( $ids, get_users( array( 'meta_key' => $key, 'fields' => 'ID', 'number' => -1 ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
		$ids = array_unique( array_map( 'intval', $ids ) );
		sort( $ids );
		return array_values( array_filter( $ids, static fn( int $id ): bool => user_can( $id, Plugin::CAP ) ) );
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
