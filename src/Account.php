<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One user's Reddit connection, kept in user meta. Holds a refresh token: never log or print it. */
class Account {
	const META = 'afr_account';

	public int $user_id;
	public string $client_id               = '';
	public string $redirect_uri            = '';
	public string $refresh_token           = '';
	public string $username                = '';
	/** 'disconnected' | 'connected' | 'needs_reconnect' */
	public string $status                  = 'disconnected';
	public string $last_sync               = '';
	public string $last_error              = '';
	public bool $imported_upvote_images    = false;

	private function __construct( int $user_id ) {
		$this->user_id = $user_id;
	}

	public static function get( int $user_id ): self {
		$account = new self( $user_id );
		$stored  = get_user_meta( $user_id, self::META, true );
		if ( is_array( $stored ) ) {
			foreach ( array( 'client_id', 'redirect_uri', 'refresh_token', 'username', 'status', 'last_sync', 'last_error' ) as $key ) {
				if ( isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) ) {
					$account->$key = $stored[ $key ];
				}
			}
			$account->imported_upvote_images = ! empty( $stored['imported_upvote_images'] );
		}
		return $account;
	}

	public function save(): void {
		update_user_meta( $this->user_id, self::META, get_object_vars( $this ) );
	}

	/** Name of the transient that remembers Reddit's rate-limit window for this user. */
	public static function ratelimit_transient( int $user_id ): string {
		return 'afr_ratelimit_' . $user_id;
	}

	/** Name of the transient holding this user's short-lived access token. */
	public static function token_transient( int $user_id ): string {
		return 'afr_token_' . $user_id;
	}
}
