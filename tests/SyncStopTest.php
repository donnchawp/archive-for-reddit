<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Jobs\StopRule;

/** Feed a listing of known (true) and new (false) items through the rule; the index it stops at, or -1. */
function stops_at( array $known, bool $full ): int {
	$run = 0;
	foreach ( $known as $i => $is_known ) {
		$run = $is_known ? $run + 1 : 0;
		if ( StopRule::should_stop( $run, $full ) ) {
			return $i;
		}
	}
	return -1;
}

check( 'stops after 25 consecutive known', 24 === stops_at( array_fill( 0, 40, true ), false ), stops_at( array_fill( 0, 40, true ), false ) );
check( 'a new item resets the run', -1 === stops_at( array_merge( array_fill( 0, 24, true ), array( false ), array_fill( 0, 24, true ) ), false ) );
check( 'full walk never stops', -1 === stops_at( array_fill( 0, 200, true ), true ) );

finish();
