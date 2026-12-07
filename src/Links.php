<?php
namespace ArchiveForReddit;

final class Links {
	/** The link target of a post when it points outside Reddit; null otherwise. */
	public static function outside( string $kind, string $url ): ?string {
		if ( 'post' !== $kind ) {
			return null;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHP 8.1+, and unit tests run this without WordPress.
		if ( ! $parts || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( rtrim( $parts['host'], '.' ) );
		foreach ( array( 'reddit.com', 'redd.it' ) as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return null;
			}
		}
		return $url;
	}

	/** Subreddit and title as far as the permalink shows them (comments share the parent post's slug). */
	public static function from_permalink( string $permalink, string $kind ): array {
		$segments = explode( '/', trim( (string) parse_url( $permalink, PHP_URL_PATH ), '/' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- as above.
		$subreddit = '';
		if ( in_array( $segments[0] ?? '', array( 'r' ), true ) ) {
			$subreddit = $segments[1] ?? '';
		} elseif ( in_array( $segments[0] ?? '', array( 'u', 'user' ), true ) ) {
			$subreddit = 'u_' . ( $segments[1] ?? '' );
		}
		return array(
			'subreddit' => $subreddit,
			'title'     => str_replace( '_', ' ', $segments[4] ?? '' ),
		);
	}
}
