<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Reddit\{AuthFailed, OAuth};

$url = OAuth::authorize_url( 'cid123', 'https://example.com/wp-admin/?afr=cb', 'st4te' );
parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
check(
	'authorize url asks for permanent identity history read',
	str_starts_with( $url, 'https://www.reddit.com/api/v1/authorize?' )
		&& 'code' === $q['response_type'] && 'cid123' === $q['client_id'] && 'st4te' === $q['state']
		&& 'https://example.com/wp-admin/?afr=cb' === $q['redirect_uri'] && 'permanent' === $q['duration'] && 'identity history read' === $q['scope'],
	$q
);

function refused( string $redirect, string $state ): ?string {
	try {
		OAuth::parse_redirect( $redirect, $state );
	} catch ( AuthFailed $e ) {
		return $e->getMessage();
	}
	return null;
}

check( 'redirect with matching state yields the code (this-site callback)', 'abc' === OAuth::parse_redirect( 'https://example.com/wp-admin/?afr=cb&state=s1&code=abc', 's1' ) );
check( 'redirect with matching state yields the code (app scheme, trailing #_)', 'abc' === OAuth::parse_redirect( "  redditisfun://auth?state=s1&code=abc#_\n", 's1' ) );
check( 'mismatched state is refused', null !== refused( 'redditisfun://auth?state=other&code=abc#_', 's1' ) );
check( 'missing state is refused', null !== refused( 'redditisfun://auth?code=abc#_', 's1' ) );
check( 'error=access_denied is refused', null !== refused( 'redditisfun://auth?error=access_denied&state=s1#_', 's1' ) );
check( 'redirect without a code is refused', null !== refused( 'redditisfun://auth?state=s1#_', 's1' ) );
check( 'empty expected state is refused', null !== refused( 'redditisfun://auth?state=&code=evil#_', '' ) );
finish();
