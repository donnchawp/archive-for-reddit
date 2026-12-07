<?php
namespace ArchiveForReddit;

final class SortDate {
	const BARE = '1971-01-01 00:00:00';

	public static function from( ?string $api_sort_gmt, ?int $created_utc ): string {
		if ( $api_sort_gmt ) {
			return $api_sort_gmt;
		}
		return null === $created_utc ? self::BARE : gmdate( 'Y-m-d H:i:s', $created_utc );
	}

	/** Sort key from Reddit's own listing order: earlier positions are newer. */
	public static function api_sort( string $run_time_gmt, int $position ): string {
		$run = new \DateTimeImmutable( $run_time_gmt, new \DateTimeZone( 'UTC' ) );
		return gmdate( 'Y-m-d H:i:s', $run->getTimestamp() - $position );
	}
}
