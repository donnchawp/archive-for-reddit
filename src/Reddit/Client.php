<?php
namespace ArchiveForReddit\Reddit;

use ArchiveForReddit\Account;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages are plain text, escaped where they are shown.

/** Talks to Reddit for one account: refreshes access tokens as needed and turns failures into exceptions. */
class Client {
	const API_HOST  = 'https://oauth.reddit.com';
	const TOKEN_URL = 'https://www.reddit.com/api/v1/access_token';

	private Account $account;

	public function __construct( Account $account ) {
		$this->account = $account;
	}

	/**
	 * Trades the code from the login redirect for a refresh token and looks up the username.
	 *
	 * @throws RedditError
	 */
	public function exchange( string $code ): void {
		$token   = $this->token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => $this->account->redirect_uri,
			)
		);
		$refresh = $token['refresh_token'] ?? '';
		if ( ! is_string( $refresh ) || '' === $refresh ) {
			throw new AuthFailed( 'Reddit did not return a refresh token.' );
		}
		// Nothing is stored or cached until Reddit has said who this is: a failure here must leave
		// an existing connection (and its cached access token) as it was.
		$me = $this->whoami( (string) ( $token['access_token'] ?? '' ) );
		if ( empty( $me['name'] ) || ! is_string( $me['name'] ) ) {
			throw new RedditError( 'Reddit did not say who you are.' );
		}
		$this->account->refresh_token = $refresh;
		$this->cache_token( $token );
		$this->account->username   = $me['name'];
		$this->account->status     = 'connected';
		$this->account->last_error = '';
		$this->account->save();
	}

	/** @throws RedditError On any failure, including a 401: this runs before the account is trusted. */
	private function whoami( string $access ): array {
		$response = wp_remote_get( self::API_HOST . '/api/v1/me?raw_json=1', $this->args( array( 'Authorization' => 'Bearer ' . $access ) ) );
		if ( is_wp_error( $response ) ) {
			throw new RedditError( 'Could not reach Reddit: ' . $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			throw new RedditError( "Reddit answered HTTP $status when asked who you are." );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * GET an API path and return the decoded JSON.
	 *
	 * @throws AuthFailed On a revoked token or a 401; the account becomes needs_reconnect.
	 * @throws RateLimited When Reddit says to wait.
	 * @throws RedditError On network failures, 5xx and other errors.
	 */
	public function get( string $path, array $params ): array {
		// The path is appended to Reddit's host: anything else could point the bearer token elsewhere.
		if ( '/' !== substr( $path, 0, 1 ) || '/' === substr( $path, 1, 1 ) ) {
			throw new RedditError( 'Not a Reddit API path.' );
		}
		$limit_key = Account::ratelimit_transient( $this->account->user_id );
		$until     = (int) get_transient( $limit_key );
		if ( $until > time() ) {
			throw new RateLimited( $until - time() );
		}
		$url = add_query_arg( array( 'raw_json' => 1 ) + $params, self::API_HOST . $path );
		// A 401 may only mean the cached token expired early: refresh once and retry once.
		for ( $attempt = 0; ; $attempt++ ) {
			$response = wp_remote_get( $url, $this->args( array( 'Authorization' => 'Bearer ' . $this->access_token() ) ) );
			if ( is_wp_error( $response ) ) {
				throw new RedditError( 'Could not reach Reddit: ' . $response->get_error_message() );
			}
			if ( 401 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				break;
			}
			delete_transient( Account::token_transient( $this->account->user_id ) );
			if ( $attempt > 0 ) {
				$this->needs_reconnect( 'Reddit rejected the access token.' );
				throw new AuthFailed( 'Reddit rejected the access token.' );
			}
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status ) {
			$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			throw new RateLimited( $wait > 0 ? $wait : 60 );
		}
		if ( $status < 200 || $status >= 300 ) {
			throw new RedditError( "Reddit answered HTTP $status." );
		}
		$remaining = wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
		if ( '' !== $remaining && (float) $remaining < 1 ) {
			$reset = (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' );
			$reset = $reset > 0 ? $reset : 60;
			set_transient( $limit_key, time() + $reset, $reset );
		}
		return self::decode( $response );
	}

	/** Request arguments for every call to Reddit: no redirects, so a token never follows one off Reddit. */
	private function args( array $headers ): array {
		return array(
			'timeout'     => 20,
			'redirection' => 0,
			'user-agent'  => $this->user_agent(),
			'headers'     => $headers,
		);
	}

	/** @throws RedditError When the body isn't a JSON object or array. */
	private static function decode( array $response ): array {
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			throw new RedditError( 'Reddit sent something that is not JSON.' );
		}
		return $data;
	}

	private function user_agent(): string {
		return 'wordpress:archive-for-reddit:v' . ARCHIVE_FOR_REDDIT_VERSION . ' (by /u/' . ( '' !== $this->account->username ? $this->account->username : 'unknown' ) . ')';
	}

	private function access_token(): string {
		$key    = Account::token_transient( $this->account->user_id );
		$cached = get_transient( $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		if ( '' === $this->account->refresh_token ) {
			throw new AuthFailed( 'This account is not connected to Reddit.' );
		}
		try {
			$token = $this->token_request(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $this->account->refresh_token,
				)
			);
		} catch ( AuthFailed $e ) {
			$this->needs_reconnect( $e->getMessage() );
			throw $e;
		}
		return $this->cache_token( $token );
	}

	private function cache_token( array $token ): string {
		$access = (string) ( $token['access_token'] ?? '' );
		// Expire a minute early so a token is never used right at its end.
		set_transient( Account::token_transient( $this->account->user_id ), $access, max( 60, (int) ( $token['expires_in'] ?? 3600 ) - 60 ) );
		return $access;
	}

	private function needs_reconnect( string $why ): void {
		$this->account->status     = 'needs_reconnect';
		$this->account->last_error = $why;
		$this->account->save();
	}

	/**
	 * @return array<string,mixed> The token endpoint's answer.
	 * @throws AuthFailed On 400/401 or an error in the answer.
	 * @throws RedditError On network failures and 5xx.
	 */
	private function token_request( array $body ): array {
		// An installed app has no secret: Basic auth with an empty password.
		$auth     = array( 'Authorization' => 'Basic ' . base64_encode( $this->account->client_id . ':' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$response = wp_remote_post( self::TOKEN_URL, $this->args( $auth ) + array( 'body' => $body ) );
		if ( is_wp_error( $response ) ) {
			throw new RedditError( 'Could not reach Reddit: ' . $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 400 === $status || 401 === $status ) {
			throw new AuthFailed( "Reddit refused the login (HTTP $status)." );
		}
		if ( 429 === $status ) {
			throw new RateLimited( (int) wp_remote_retrieve_header( $response, 'retry-after' ) ?: 60 );
		}
		if ( 200 !== $status ) {
			throw new RedditError( "Reddit answered HTTP $status." );
		}
		$data = self::decode( $response );
		if ( isset( $data['error'] ) || empty( $data['access_token'] ) ) {
			throw new AuthFailed( 'Reddit refused the login.' );
		}
		return $data;
	}
}
