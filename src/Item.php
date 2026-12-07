<?php
namespace ArchiveForReddit;

final class Item {
	const REDDIT = 'https://www.reddit.com';
	/** A post (t3_) or comment (t1_) fullname, as a regex fragment. Fullnames name folders, so only these are trusted. */
	const FULLNAME = 't[13]_[a-z0-9]+';

	public static function is_valid_fullname( string $fullname ): bool {
		// \z, not $: $ also matches before a trailing newline.
		return 1 === preg_match( '/^' . self::FULLNAME . '\z/', $fullname );
	}

	/** 'comment' for a t1_ fullname, else 'post'. */
	public static function kind_of( string $fullname ): string {
		return str_starts_with( $fullname, 't1_' ) ? 'comment' : 'post';
	}

	/** An Item from stored Reddit data (a listing child's data), its kind read from the fullname. */
	public static function from_data( string $fullname, array $data ): Item {
		return self::from_child( array( 'kind' => 'comment' === self::kind_of( $fullname ) ? 't1' : 't3', 'data' => $data ) );
	}

	public function __construct(
		public readonly string $fullname,
		public readonly string $kind,
		public readonly string $subreddit,
		public readonly string $author,
		public readonly string $title,
		public readonly string $body,
		public readonly string $url,
		public readonly string $permalink,
		public readonly ?int $created_utc,
		public readonly array $raw
	) {
	}

	/** Turn a raw Reddit listing child ({kind, data}) into an Item. */
	public static function from_child( array $child ): Item {
		$data       = $child['data'];
		$is_comment = 't1' === ( $child['kind'] ?? '' );
		return new Item(
			(string) $data['name'],
			$is_comment ? 'comment' : 'post',
			(string) ( $data['subreddit'] ?? '' ),
			(string) ( $data['author'] ?? '' ?: '[deleted]' ),
			(string) ( ( $is_comment ? ( $data['link_title'] ?? null ) : ( $data['title'] ?? null ) ) ?: '' ),
			(string) ( ( $is_comment ? ( $data['body'] ?? null ) : ( $data['selftext'] ?? null ) ) ?: '' ),
			(string) ( ( $is_comment ? ( $data['link_url'] ?? null ) : ( $data['url'] ?? null ) ) ?: '' ),
			self::REDDIT . ( $data['permalink'] ?? '' ),
			isset( $data['created_utc'] ) ? (int) $data['created_utc'] : null,
			$data
		);
	}

	public function is_tombstone(): bool {
		return in_array( $this->author, array( '[deleted]', '[removed]' ), true )
			|| in_array( $this->body, array( '[deleted]', '[removed]' ), true );
	}
}
