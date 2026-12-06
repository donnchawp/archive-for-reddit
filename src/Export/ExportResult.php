<?php
namespace ArchiveForReddit\Export;

final class ExportResult {
	/**
	 * @param list<ExportRef>    $refs
	 * @param array<string,int>  $skipped  Votes not imported, by direction ('down', 'none').
	 * @param list<string>       $warnings
	 */
	public function __construct(
		public readonly array $refs,
		public readonly array $skipped,
		public readonly array $warnings,
		public readonly string $hash
	) {
	}
}
