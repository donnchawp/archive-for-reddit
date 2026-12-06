<?php
namespace ArchiveForReddit;

/** What the viewer is showing: view, page and filters. Lives in the query string; junk falls back to the defaults. */
final class ViewState {
	const VIEWS     = array( 'list', 'gallery' );
	const PAGE_SIZE = array(
		'list'    => 50,
		'gallery' => 60,
	);
	const DEFAULTS  = array(
		'view'   => 'list',
		'pg'     => 1,
		'q'      => '',
		'source' => 'all',
		'kind'   => 'all',
		'sub'    => 'all',
	);

	private function __construct(
		public readonly string $view,
		public readonly int $pg,
		public readonly string $q,
		public readonly string $source,
		public readonly string $kind,
		public readonly string $sub
	) {
	}

	/** @param array $get Unslashed query arguments. */
	public static function from_query( array $get ): ViewState {
		$d = self::DEFAULTS;
		return new ViewState(
			self::choice( $get['view'] ?? null, self::VIEWS, $d['view'] ),
			self::page( $get['pg'] ?? null ),
			self::text( $get['q'] ?? null, $d['q'] ),
			self::choice( $get['source'] ?? null, array( 'saved', 'upvoted' ), $d['source'] ),
			self::choice( $get['kind'] ?? null, array( 'post', 'comment' ), $d['kind'] ),
			self::text( $get['sub'] ?? null, $d['sub'] )
		);
	}

	/** A copy with $change applied; changing anything but the page goes back to page 1. */
	public function with( array $change ): ViewState {
		$next = array_merge( $this->values(), $change );
		if ( array_diff( array_keys( $change ), array( 'pg' ) ) ) {
			$next['pg'] = 1;
		}
		return self::from_query( $next );
	}

	/** Query arguments for this state, leaving out what is at its default. */
	public function to_query(): array {
		return array_diff_assoc( $this->values(), self::DEFAULTS );
	}

	public function page_size(): int {
		return self::PAGE_SIZE[ $this->view ];
	}

	/** True when a filter or search narrows the list (the view and page don't count). */
	public function is_filtered(): bool {
		return '' !== $this->q || 'all' !== $this->source || 'all' !== $this->kind || 'all' !== $this->sub;
	}

	private function values(): array {
		return array(
			'view'   => $this->view,
			'pg'     => $this->pg,
			'q'      => $this->q,
			'source' => $this->source,
			'kind'   => $this->kind,
			'sub'    => $this->sub,
		);
	}

	private static function choice( $value, array $allowed, string $default ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $default;
	}

	private static function page( $value ): int {
		return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 ? (int) $value : 1;
	}

	private static function text( $value, string $default ): string {
		return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : $default;
	}
}
