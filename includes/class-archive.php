<?php
defined( 'ABSPATH' ) || exit;

/**
 * .wpress format: [4377-byte header][content] ... [4377-byte closing header].
 * Header: name(255) size(14) mtime(12) path(4096).
 */
class WPDBM_Archive {
	const HEADER = 4377;
	const CHUNK  = 524288;

	/** $files yields archive path (relative) => source file. */
	public static function create( $target, iterable $files ) {
		$out = fopen( $target, 'wb' );
		if ( ! $out ) {
			throw new RuntimeException( 'Unable to create the archive file.' );
		}
		foreach ( $files as $relative => $source ) {
			clearstatcache( true, $source );
			$name = basename( $relative );
			$path = dirname( $relative );
			$in   = is_readable( $source ) ? fopen( $source, 'rb' ) : false;
			if ( ! $in || strlen( $name ) > 255 || strlen( $path ) > 4088 ) {
				throw new RuntimeException( "Unable to add file: $relative" );
			}
			$size = filesize( $source );
			self::write( $out, pack( 'a255a14a12a4096', $name, (string) $size, (string) filemtime( $source ), $path ) );
			for ( $left = $size; $left > 0; $left -= strlen( $data ) ) {
				$data = fread( $in, min( self::CHUNK, $left ) );
				if ( false === $data || '' === $data ) {
					throw new RuntimeException( "File changed during export: $relative" );
				}
				self::write( $out, $data );
			}
			fclose( $in );
		}
		self::write( $out, str_repeat( "\0", self::HEADER ) );
		fclose( $out );
	}

	private static function write( $handle, $data ) {
		if ( fwrite( $handle, $data ) !== strlen( $data ) ) {
			throw new RuntimeException( 'Write failed (disk full?).' );
		}
	}

	/** $resolve( relative_path ) returns the target file, or null to skip the entry. */
	public static function extract( $archive, callable $resolve ) {
		$in    = fopen( $archive, 'rb' );
		$count = 0;
		if ( ! $in ) {
			throw new RuntimeException( 'Unable to open the archive.' );
		}
		while ( true ) {
			$header = fread( $in, self::HEADER );
			if ( strlen( (string) $header ) !== self::HEADER ) {
				throw new RuntimeException( 'The archive is corrupted or truncated.' );
			}
			$h    = unpack( 'a255name/a14size/a12mtime/a4088path/a8crc', $header );
			$name = trim( $h['name'], "\0" );
			if ( '' === $name ) {
				break; // closing block.
			}
			$size = trim( $h['size'], "\0" );
			if ( ! ctype_digit( $size ) ) {
				throw new RuntimeException( 'Invalid archive header.' );
			}
			$size   = (int) $size;
			$path   = trim( $h['path'], "\0" );
			$target = $resolve( '.' === $path || '' === $path ? $name : "$path/$name" );
			if ( null === $target ) {
				if ( 0 !== fseek( $in, $size, SEEK_CUR ) ) {
					throw new RuntimeException( 'The archive is corrupted.' );
				}
				continue;
			}
			$out = fopen( $target, 'wb' );
			if ( ! $out ) {
				throw new RuntimeException( "Unable to write $target (check permissions)." );
			}
			for ( $left = $size; $left > 0; $left -= strlen( $data ) ) {
				$data = fread( $in, min( self::CHUNK, $left ) );
				if ( false === $data || '' === $data ) {
					throw new RuntimeException( 'The archive is truncated.' );
				}
				self::write( $out, $data );
			}
			fclose( $out );
			++$count;
		}
		fclose( $in );
		return $count;
	}
}
