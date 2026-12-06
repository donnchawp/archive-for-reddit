<?php
namespace ArchiveForReddit\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** What a job run did and what the scheduler should do next. */
final class JobResult {
	/**
	 * @param int          $done         Items handled this run.
	 * @param bool         $finished     Nothing is left to do.
	 * @param int|null     $wait_seconds Reddit asked us to wait this long before more requests.
	 * @param list<string> $errors       Messages for the user.
	 */
	public function __construct(
		public readonly int $done,
		public readonly bool $finished,
		public readonly ?int $wait_seconds = null,
		public readonly array $errors = array()
	) {
	}
}
