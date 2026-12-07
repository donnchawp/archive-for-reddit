<?php
namespace ArchiveForReddit\Export;

final class ExportReader {
	/** file => [kind, source, has direction column] */
	const FILES = array(
		'saved_posts.csv'    => array( 'post', 'saved', false ),
		'saved_comments.csv' => array( 'comment', 'saved', false ),
		'post_votes.csv'     => array( 'post', 'upvoted', true ),
		'comment_votes.csv'  => array( 'comment', 'upvoted', true ),
	);

	/** A real export's biggest file is a few MB: anything past this is a zip bomb or not an export. */
	const MAX_FILE_BYTES = 67108864;

	/**
	 * Cheap check that a zip is safe to read: none of its export files inflates past MAX_FILE_BYTES.
	 *
	 * @throws \RuntimeException When it isn't a zip or a file is too big.
	 */
	public static function validate( string $path ): void {
		$zip = self::open( $path );
		iterator_to_array( self::entries( $zip ) );
		$zip->close();
	}

	/** @param string $path A Reddit data export .zip, or a folder holding its CSV files. */
	public static function read( string $path ): ExportResult {
		$contents = is_dir( $path ) ? self::from_directory( $path ) : self::from_zip( $path );
		$hash     = is_dir( $path ) ? hash( 'sha256', implode( '', $contents ) ) : hash_file( 'sha256', $path );

		$refs     = array();
		$skipped  = array( 'down' => 0, 'none' => 0 );
		$warnings = array();
		foreach ( self::FILES as $file => list( $kind, $source, $votes ) ) {
			if ( ! isset( $contents[ $file ] ) ) {
				continue;
			}
			$rows = self::rows( $contents[ $file ] );
			$cols = $rows['columns'];
			$need = $votes ? array( 'id', 'permalink', 'direction' ) : array( 'id', 'permalink' );
			if ( array_diff( $need, $cols ) ) {
				$warnings[] = "$file skipped: it has columns " . ( $cols ? implode( ', ', $cols ) : '(none)' ) . ' but needs ' . implode( ', ', $need ) . '.';
				continue;
			}
			foreach ( $rows['rows'] as $row ) {
				if ( '' === $row['id'] || '' === $row['permalink'] ) {
					continue;
				}
				if ( $votes && 'up' !== $row['direction'] ) {
					$skipped['down' === $row['direction'] ? 'down' : 'none']++;
					continue;
				}
				// Exports list bare ids, but an id that already carries its prefix must not get a second one.
				$id     = preg_replace( '/^t[13]_/', '', $row['id'] );
				$refs[] = new ExportRef( ( 'post' === $kind ? 't3_' : 't1_' ) . $id, $kind, $source, $row['permalink'] );
			}
		}
		return new ExportResult( $refs, $skipped, $warnings, $hash );
	}

	/** @return array<string,string> file name => contents */
	private static function from_directory( string $dir ): array {
		$out = array();
		foreach ( array_keys( self::FILES ) as $file ) {
			if ( is_file( "$dir/$file" ) ) {
				$out[ $file ] = (string) file_get_contents( "$dir/$file" );
			}
		}
		return $out;
	}

	private static function open( string $path ): \ZipArchive {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::RDONLY ) ) {
			throw new \RuntimeException( 'Could not open the export as a zip file.' );
		}
		return $zip;
	}

	/**
	 * The export files in a zip, by lower-cased name => entry index. Sizes come from the zip's directory,
	 * so a bomb is refused before a byte is inflated.
	 *
	 * @return \Generator<string,int>
	 * @throws \RuntimeException
	 */
	private static function entries( \ZipArchive $zip ): \Generator {
		$seen = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$base = strtolower( basename( (string) $zip->getNameIndex( $i ) ) );
			if ( ! isset( self::FILES[ $base ] ) || isset( $seen[ $base ] ) ) {
				continue;
			}
			$seen[ $base ] = true;
			$stat          = $zip->statIndex( $i );
			if ( ! $stat || $stat['size'] > self::MAX_FILE_BYTES ) {
				$zip->close();
				throw new \RuntimeException( "$base is larger than " . ( self::MAX_FILE_BYTES / 1048576 ) . ' MB once unzipped, so it is not a Reddit export.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where it is shown.
			}
			yield $base => $i;
		}
	}

	private static function from_zip( string $path ): array {
		$zip = self::open( $path );
		$out = array();
		foreach ( self::entries( $zip ) as $base => $i ) {
			$out[ $base ] = (string) $zip->getFromIndex( $i );
		}
		$zip->close();
		return $out;
	}

	/** @return array{columns: list<string>, rows: list<array<string,string>>} keyed by lower-cased header */
	private static function rows( string $csv ): array {
		$csv = preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		$h   = fopen( 'php://memory', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a memory stream for fgetcsv(), not a file.
		fwrite( $h, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the memory stream.
		rewind( $h );
		$header = fgetcsv( $h, 0, ',', '"', '' );
		if ( ! $header ) {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the memory stream.
			return array( 'columns' => array(), 'rows' => array() );
		}
		$columns = array_map( fn( $c ) => strtolower( trim( (string) $c ) ), $header );
		$rows    = array();
		while ( false !== ( $line = fgetcsv( $h, 0, ',', '"', '' ) ) ) {
			if ( array( null ) === $line ) {
				continue;
			}
			$row = array();
			foreach ( $columns as $i => $col ) {
				$row[ $col ] = trim( (string) ( $line[ $i ] ?? '' ) );
			}
			$rows[] = $row;
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the memory stream.
		return array( 'columns' => $columns, 'rows' => $rows );
	}
}
