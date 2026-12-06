<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\Links;

check( 'outside keeps https://example.com/a', 'https://example.com/a' === Links::outside( 'post', 'https://example.com/a' ) );
foreach ( [ 'https://www.reddit.com:443/r/x/', 'https://redd.it?x', 'https://reddit.com#x', 'https://old.reddit.com/r/x/', '/r/x/comments/1/y/', 'javascript:alert(1)', '', 'ftp://example.com/a' ] as $url ) {
	check( "outside rejects $url", null === Links::outside( 'post', $url ) );
}
check( 'outside is null for comments', null === Links::outside( 'comment', 'https://example.com/a' ) );
check( 'outside does not reject lookalike hosts', 'https://notreddit.com/a' === Links::outside( 'post', 'https://notreddit.com/a' ) );

check( 'from_permalink post', array( 'subreddit' => 'macgaming', 'title' => 'introducing metalsharp wine' )
	=== Links::from_permalink( 'https://www.reddit.com/r/macgaming/comments/1xd5rls/introducing_metalsharp_wine/', 'post' ) );
check( 'from_permalink comment uses the parent post slug', array( 'subreddit' => 'europe', 'title' => 'ireland has no intention' )
	=== Links::from_permalink( 'https://www.reddit.com/r/europe/comments/1xh0yu6/ireland_has_no_intention/19rqtw61s5czk/', 'comment' ) );
check( 'from_permalink user profile post', 'u_bob' === Links::from_permalink( 'https://www.reddit.com/user/bob/comments/abc/hi_there/', 'post' )['subreddit'] );

finish();
