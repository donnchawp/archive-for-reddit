<?php
namespace ArchiveForReddit;

/** A post or comment's text as HTML: escaped, with its Markdown links ([text](address)) made clickable. */
final class Body {
	/** Markdown link on already-escaped text: one level of parentheses allowed inside the address, as in Wikipedia URLs. */
	const LINK = '~\[([^\[\]\n]+)\]\(((?:https?://|/(?!/))(?:[^\s()]|\([^\s()]*\))+)\)~i';

	public static function html( string $body ): string {
		// Reddit's JSON already escapes &, < and >, so existing entities are left as they are.
		$escaped = htmlspecialchars( $body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
		return (string) preg_replace_callback(
			self::LINK,
			static function ( array $m ): string {
				// The address is escaped text, so it can't close the attribute; a path is on Reddit.
				$href = '/' === $m[2][0] ? 'https://www.reddit.com' . $m[2] : $m[2];
				return '<a href="' . $href . '" target="_blank" rel="nofollow noopener noreferrer">' . $m[1] . '</a>';
			},
			$escaped
		);
	}
}
