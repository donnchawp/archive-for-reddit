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
		// smoke.php finds its scripts into $afr_scripts and adds "done <name>" after each: a missing one stopped early.
		foreach ( $GLOBALS['afr_scripts'] ?? [] as $script ) {
			if ( ! in_array( "done $script", $out, true ) ) {
				$out[] = "FAIL $script.php did not run to its end";
				break;
			}
		}
		file_put_contents( '/out/result.txt', implode( "\n", $out ) . "\n" );
	}
);

function check( string $name, bool $ok, $detail = '' ) {
	global $out;
	$out[] = ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : '  -- ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) );
}

/** Rows a user has in one of the plugin's tables (items, media, listing_state, imports), or for one item of theirs. */
function afr_count( string $table, int $user, ?string $fullname = null ): int {
	global $wpdb;
	$sql = 'SELECT COUNT(*) FROM ' . ArchiveForReddit\Storage::table( $table ) . ' WHERE user_id = %d';
	return (int) ( null === $fullname
		? $wpdb->get_var( $wpdb->prepare( $sql, $user ) )
		: $wpdb->get_var( $wpdb->prepare( "$sql AND fullname = %s", $user, $fullname ) ) );
}

/** How many item posts the user owns. */
function afr_owned_items( int $user ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND post_author = %d", ArchiveForReddit\PostTypes::ITEM, $user ) );
}

/**
 * Stands in for Reddit's HTTP API: a pre_http_request filter answering from canned routes, so no test
 * reaches the network. Routes are keyed by "host/path" (or a bare "/path" for any host); a value is
 * [ status, body (array -> JSON, string as is), headers, final URL ] or a callable( $url, $args, $n ) returning
 * one, where $n counts earlier calls to that route. A request with 'stream' and 'filename' gets the body written to
 * that file, and the final URL (default: the requested one) is what a redirect would have ended on. Unrouted requests fail with a WP_Error.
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
			[ $status, $body, $headers, $final ] = $route + [ 200, '', [], $url ];
			$body     = is_array( $body ) ? wp_json_encode( $body ) : (string) $body;
			$filename = ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ? $args['filename'] : null;
			if ( $filename ) {
				file_put_contents( $filename, $body );
			}
			$dictionary       = new WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers );
			$raw              = new WpOrg\Requests\Response();
			$raw->url         = $final;
			$raw->status_code = $status;
			$raw->headers     = new WpOrg\Requests\Response\Headers( $headers );
			$response         = [
				'headers'  => $dictionary,
				'body'     => $filename ? '' : $body,
				'response' => [ 'code' => $status, 'message' => get_status_header_desc( $status ) ],
				'cookies'  => [],
				'filename' => $filename,
			];
			$response['http_response'] = new WP_HTTP_Requests_Response( $raw, (string) $filename );
			return $response;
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
