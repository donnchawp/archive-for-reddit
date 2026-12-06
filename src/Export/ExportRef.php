<?php
namespace ArchiveForReddit\Export;

final class ExportRef {
	public function __construct(
		public readonly string $fullname,
		public readonly string $kind,
		public readonly string $source,
		public readonly string $permalink
	) {
	}
}
