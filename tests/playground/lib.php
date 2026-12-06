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
 * Stands in for Reddit's HTTP API: a pre_http_request filter answering from canned routes, so no test
 * reaches the network. Routes are keyed by "host/path" (or a bare "/path" for any host); a value is
 * [ status, body (array -> JSON, string as is), headers ] or a callable( $url, $args, $n ) returning
 * one, where $n counts earlier calls to that route. Unrouted requests fail with a WP_Error.
 * Keep the returned object: ->requests lists every request seen, ->count( $route ), ->remove().
 */
class Fake_Reddit {
	public array $requests = [];
	private array $routes;
	private \Closure $filter;

	public function __construct( array $routes ) {
		$this->routes = $routes;
		$this->filter = function ( $pre, $args, $url ) {
			$parts = wp_parse_url( $url );
			$path  = $parts['path'] ?? '/';
			$key   = isset( $this->routes[ $parts['host'] . $path ] ) ? $parts['host'] . $path : ( isset( $this->routes[ $path ] ) ? $path : null );
			$this->requests[] = [ 'route' => $key, 'url' => $url, 'args' => $args ];
			if ( null === $key ) {
				return new WP_Error( 'fake_reddit_unrouted', "No fake route for $url" );
			}
			$route = $this->routes[ $key ];
			if ( is_callable( $route ) ) {
				$route = $route( $url, $args, $this->count( $key ) - 1 );
			}
			if ( $route instanceof WP_Error ) {
				return $route;
			}
			[ $status, $body, $headers ] = $route + [ 200, '', [] ];
			return [
				'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
				'body'     => is_array( $body ) ? wp_json_encode( $body ) : (string) $body,
				'response' => [ 'code' => $status, 'message' => get_status_header_desc( $status ) ],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $this->filter, 10, 3 );
	}

	/** How many requests hit this route key (as written in the routes). */
	public function count( string $route ): int {
		return count( $this->requests_to( $route ) );
	}

	public function requests_to( string $route ): array {
		return array_values( array_filter( $this->requests, fn( $r ) => $r['route'] === $route ) );
	}

	public function remove(): void {
		remove_filter( 'pre_http_request', $this->filter, 10 );
	}
}

function fake_reddit( array $routes ): Fake_Reddit {
	return new Fake_Reddit( $routes );
}
