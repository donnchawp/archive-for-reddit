<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Body;

$a = '<a href="%s" target="_blank" rel="nofollow noopener noreferrer">%s</a>';

check( 'a Markdown link becomes a link to its address, showing its text',
	'See ' . sprintf( $a, 'https://example.com/a', 'the docs' ) . ' here' === Body::html( 'See [the docs](https://example.com/a) here' ) );
check( 'a link to a Wikipedia page whose address has parentheses keeps them',
	sprintf( $a, 'https://en.wikipedia.org/wiki/Cork_(city)', 'Cork' ) === Body::html( '[Cork](https://en.wikipedia.org/wiki/Cork_(city))' ) );
check( 'a link to a Reddit path goes to reddit.com',
	sprintf( $a, 'https://www.reddit.com/r/selfhosted', 'r/selfhosted' ) === Body::html( '[r/selfhosted](/r/selfhosted)' ) );
check( 'markup in the text is shown, not run',
	'&lt;script&gt;x&lt;/script&gt; ' . sprintf( $a, 'https://example.com/', '&lt;b&gt;' ) === Body::html( '<script>x</script> [<b>](https://example.com/)' ) );
check( 'entities Reddit already escaped are not escaped twice', 'Tom &amp; Jerry' === Body::html( 'Tom &amp; Jerry' ) );
check( 'a link that is not http(s) stays as plain text', '[x](javascript:alert(1))' === Body::html( '[x](javascript:alert(1))' ) );
$html = Body::html( '[x](https://a.example/"onmouseover="alert(1))' );
check( 'a quote in the address cannot end the href attribute', ! str_contains( $html, '"onmouseover' ), $html );
check( 'text without links is only escaped', "line one\n\nline &quot;two&quot;" === Body::html( "line one\n\nline \"two\"" ) );

finish();
