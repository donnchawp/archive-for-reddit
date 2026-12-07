<?php
namespace ArchiveForReddit\Reddit;

/** The pure half of Reddit's authorization-code flow: building the login URL and reading the redirect. */
final class OAuth {
	const AUTHORIZE_URL = 'https://www.reddit.com/api/v1/authorize';
	const SCOPE         = 'identity history read';

	public static function authorize_url( string $client_id, string $redirect_uri, string $state ): string {
		return self::AUTHORIZE_URL . '?' . http_build_query(
			array(
				'client_id'     => $client_id,
				'response_type' => 'code',
				'state'         => $state,
				'redirect_uri'  => $redirect_uri,
				'duration'      => 'permanent',
				'scope'         => self::SCOPE,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * The code from the URL Reddit redirected to: a callback on this site, or an app-scheme URL like
	 * redditisfun://auth?state=…&code=…#_ pasted from the browser.
	 *
	 * @throws AuthFailed On an error from Reddit, a state that isn't this attempt's, or no code.
	 */
	public static function parse_redirect( string $url, string $expected_state ): string {
		if ( '' === $expected_state ) {
			throw new AuthFailed( 'There is no login attempt to match: start again.' );
		}
		$query = array();
		// parse_url() rejects some app-scheme URLs; the query is all that matters.
		$url = trim( $url );
		$pos = strpos( $url, '?' );
		if ( false !== $pos ) {
			$query_string = substr( $url, $pos + 1 );
			$hash         = strpos( $query_string, '#' );
			parse_str( false === $hash ? $query_string : substr( $query_string, 0, $hash ), $query );
		}
		if ( isset( $query['error'] ) ) {
			throw new AuthFailed( 'Reddit returned an error: ' . preg_replace( '/[^a-z_ ]/i', '', (string) $query['error'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where it is shown.
		}
		if ( ! isset( $query['state'] ) || ! is_string( $query['state'] ) || ! hash_equals( $expected_state, $query['state'] ) ) {
			throw new AuthFailed( 'The state does not match: use the URL from this login attempt.' );
		}
		if ( empty( $query['code'] ) || ! is_string( $query['code'] ) ) {
			throw new AuthFailed( 'There is no code in that URL.' );
		}
		return $query['code'];
	}
}
