<?php
namespace ArchiveForReddit;

use ArchiveForReddit\Reddit\{Client, OAuth, RedditError};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The connect flow. A login attempt is a per-user transient holding the random state and the app
 * details used to start it; it is spent by the first try to finish it, whether that works or not.
 */
class Callback {
	const TTL = 10 * MINUTE_IN_SECONDS;

	/** Name of the transient holding this user's login attempt. */
	public static function transient( int $user_id ): string {
		return 'afr_oauth_' . $user_id;
	}

	/** The attempt under way for this user: [ state, client_id, redirect_uri ], or null. */
	public static function pending( int $user_id ): ?array {
		$attempt = get_transient( self::transient( $user_id ) );
		return is_array( $attempt ) && ! empty( $attempt['state'] ) ? $attempt : null;
	}

	/** Starts an attempt and returns the Reddit page to send the user to. */
	public static function start( int $user_id, string $client_id, string $redirect_uri ): string {
		$state = wp_generate_password( 24, false );
		set_transient(
			self::transient( $user_id ),
			array(
				'state'        => $state,
				'client_id'    => $client_id,
				'redirect_uri' => $redirect_uri,
			),
			self::TTL
		);
		return OAuth::authorize_url( $client_id, $redirect_uri, $state );
	}

	/** Reddit's redirect to this site's callback route. Returns an error message, or '' once connected. */
	public static function handle( int $user_id, array $query ): string {
		$params = array();
		foreach ( array( 'state', 'code', 'error' ) as $key ) {
			if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) ) {
				$params[ $key ] = wp_unslash( $query[ $key ] );
			}
		}
		return self::complete( $user_id, App::url( 'callback' ) . '?' . http_build_query( $params ) );
	}

	/**
	 * Finishes the attempt from the URL Reddit redirected to, however it reached us.
	 * Returns an error message, or '' once connected. A failure is also kept on the account.
	 */
	public static function complete( int $user_id, string $redirect_url ): string {
		$attempt = self::pending( $user_id );
		delete_transient( self::transient( $user_id ) );
		if ( ! $attempt ) {
			return self::fail( $user_id, __( 'There is no login attempt under way, or it has timed out. Start again with Connect.', 'archive-for-reddit' ) );
		}
		// A copy for the new login: the stored account is only replaced once Reddit has accepted it.
		$account               = Account::get( $user_id );
		$account->client_id    = $attempt['client_id'] ?? '';
		$account->redirect_uri = $attempt['redirect_uri'] ?? '';
		try {
			$code = OAuth::parse_redirect( $redirect_url, $attempt['state'] );
			( new Client( $account ) )->exchange( $code );
		} catch ( RedditError $e ) {
			return self::fail( $user_id, $e->getMessage() );
		}
		Runner::schedule( $user_id );
		return '';
	}

	/** Records the error on the account as it was stored: a failed attempt changes nothing else. */
	private static function fail( int $user_id, string $message ): string {
		$account             = Account::get( $user_id );
		$account->last_error = $message;
		$account->save();
		return $message;
	}
}
