<?php
/**
 * Shared check() for standalone tests: require __DIR__ . '/check.php'; end with finish().
 */
$failures = 0;
// Code that calls core's wp_parse_url() runs here without WordPress; on PHP 8.1+ it is parse_url().
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}
function check( string $name, bool $ok, $detail = '' ) {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : '  -- ' . ( is_string( $detail ) ? $detail : json_encode( $detail ) ) ) . "\n";
	$failures += $ok ? 0 : 1;
}
function finish(): void {
	global $failures;
	exit( $failures ? 1 : 0 );
}
