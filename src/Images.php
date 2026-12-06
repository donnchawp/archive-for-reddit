<?php
namespace ArchiveForReddit;

final class Images {
	const HOSTS = array( 'i.redd.it', 'i.imgur.com' );
	const EXTS  = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );

	/** @return list<string> */
	public static function extract( array $raw ): array {
		if ( ! empty( $raw['media_metadata'] ) ) {
			return self::from_metadata( $raw );
		}
		$url  = (string) ( $raw['url'] ?? '' );
		$host = parse_url( $url, PHP_URL_HOST );
		$ext  = strtolower( pathinfo( (string) parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		if ( is_string( $host ) && in_array( strtolower( $host ), self::HOSTS, true ) && in_array( $ext, self::EXTS, true ) ) {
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
