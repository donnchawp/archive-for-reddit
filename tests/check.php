<?php
/**
 * Shared check() for standalone tests: require __DIR__ . '/check.php'; end with finish().
 */
$failures = 0;
function check( string $name, bool $ok, $detail = '' ) {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : '  -- ' . ( is_string( $detail ) ? $detail : json_encode( $detail ) ) ) . "\n";
	$failures += $ok ? 0 : 1;
}
function finish(): void {
	global $failures;
	exit( $failures ? 1 : 0 );
}
