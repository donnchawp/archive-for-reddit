<?php
namespace ArchiveForReddit\Jobs;

/** When a listing walk may stop early. */
final class StopRule {
	const KNOWN_RUN = 25;

	/**
	 * @param int  $known_run Consecutive items in a row Reddit had already listed to us.
	 * @param bool $full      A walk that must read the whole listing (the previous one didn't finish).
	 */
	public static function should_stop( int $known_run, bool $full ): bool {
		return ! $full && $known_run >= self::KNOWN_RUN;
	}
}
