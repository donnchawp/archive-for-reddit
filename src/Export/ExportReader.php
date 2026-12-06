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
				$refs[] = new ExportRef( ( 'post' === $kind ? 't3_' : 't1_' ) . $row['id'], $kind, $source, $row['permalink'] );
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

	private static function from_zip( string $path ): array {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			throw new \RuntimeException( 'Could not open the export as a zip file.' );
		}
		$out = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			$base = strtolower( basename( $name ) );
			if ( isset( self::FILES[ $base ] ) && ! isset( $out[ $base ] ) ) {
				$out[ $base ] = (string) $zip->getFromIndex( $i );
			}
		}
		$zip->close();
		return $out;
	}

	/** @return array{columns: list<string>, rows: list<array<string,string>>} keyed by lower-cased header */
	private static function rows( string $csv ): array {
		$csv = preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		$h   = fopen( 'php://memory', 'r+' );
		fwrite( $h, $csv );
		rewind( $h );
		$header = fgetcsv( $h, 0, ',', '"', '' );
		if ( ! $header ) {
			fclose( $h );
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
		fclose( $h );
		return array( 'columns' => $columns, 'rows' => $rows );
	}
}
