<?php
namespace ArchiveForReddit\Reddit;

/** Anything Reddit's API (or reaching it) can go wrong with; the subclasses say how to react. */
class RedditError extends \RuntimeException {
}

/** The account must be reconnected: a revoked or invalid token, or a refused login. */
class AuthFailed extends RedditError {
}

/** Back off for $wait_seconds, then carry on. */
class RateLimited extends RedditError {
	public int $wait_seconds;

	public function __construct( int $wait_seconds, string $message = 'Reddit asked us to slow down.' ) {
		parent::__construct( $message );
		$this->wait_seconds = max( 1, $wait_seconds );
	}
}
