<?php
/**
 * Shared by the smoke scripts: loads WordPress, collects check() results and writes them to
 * /out/result.txt (one "ok" or "FAIL" line per check), even if a fatal error ends the run.
 */
require_once '/wordpress/wp-load.php';

$out = [];
register_shutdown_function(
	function () {
		global $out;
		$error = error_get_last();
		if ( $error && in_array( $error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) {
			$out[] = 'FAIL fatal: ' . $error['message'] . ' @ ' . $error['file'] . ':' . $error['line'];
		}
		file_put_contents( '/out/result.txt', implode( "\n", $out ) . "\n" );
	}
);

function check( string $name, bool $ok, $detail = '' ) {
	global $out;
	$out[] = ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : '  -- ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) );
}

/**
 * Stands in for Reddit's HTTP API; later tasks fill it in.
 */
function fake_reddit() {
}
