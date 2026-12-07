<?php
namespace ArchiveForReddit;

final class Images {
	const HOSTS = array( 'i.redd.it', 'i.imgur.com' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- hosts images are downloaded from, not assets loaded from them.
	/**
	 * The image types the archive keeps, by extension: what a file with that extension must really be. The only
	 * types downloaded, copied or served (an SVG can carry script).
	 */
	const TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
	);

	/** The extension a file of this type is saved under (jpg for JPEG), or null for a type not kept. */
	public static function extension( string $mime ): ?string {
		$ext = array_search( $mime, self::TYPES, true );
		return false === $ext ? null : $ext;
	}

	/** @return list<string> */
	public static function extract( array $raw ): array {
		if ( ! empty( $raw['media_metadata'] ) ) {
			return self::from_metadata( $raw );
		}
		$url  = (string) ( $raw['url'] ?? '' );
		$host = parse_url( $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHP 8.1+, and unit tests run this without WordPress.
		$ext  = strtolower( pathinfo( (string) parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- as above.
		if ( is_string( $host ) && in_array( strtolower( $host ), self::HOSTS, true ) && isset( self::TYPES[ $ext ] ) ) {
			return array( $url );
		}
		if ( 'image' === ( $raw['post_hint'] ?? null ) ) {
			$source = $raw['preview']['images'][0]['source']['url'] ?? null;
			if ( $source ) {
				return array( html_entity_decode( $source, ENT_QUOTES | ENT_HTML5 ) );
			}
		}
		$parent = $raw['crosspost_parent_list'][0] ?? null;
		return is_array( $parent ) ? self::extract( $parent ) : array();
	}

	private static function from_metadata( array $raw ): array {
		$meta = $raw['media_metadata'];
		$ids  = ! empty( $raw['gallery_data'] )
			? array_column( $raw['gallery_data']['items'] ?? array(), 'media_id' )
			: array_keys( $meta );
		$urls = array();
		foreach ( $ids as $id ) {
			$source = $meta[ $id ]['s'] ?? array();
			$url    = $source['u'] ?? $source['gif'] ?? '';
			if ( $url ) {
				$urls[] = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5 );
			}
		}
		return $urls;
	}
}
