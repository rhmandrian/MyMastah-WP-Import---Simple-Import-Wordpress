<?php
defined( 'ABSPATH' ) || exit;

class WPDBM_SQL {

	/** Stream the dump and yield one statement per iteration. */
	public static function statements( $file ) {
		$h = fopen( $file, 'rb' );
		if ( ! $h ) {
			throw new RuntimeException( 'Unable to read database.sql.' );
		}
		$sql     = '';
		$quote   = '';
		$comment = false;
		while ( false !== ( $line = fgets( $h ) ) ) {
			$len = strlen( $line );
			for ( $i = 0; $i < $len; ) {
				if ( $comment ) {
					$end = strpos( $line, '*/', $i );
					if ( false === $end ) {
						break;
					}
					$comment = false;
					$i       = $end + 2;
					continue;
				}
				if ( $quote ) {
					$n    = strcspn( $line, $quote . '\\', $i );
					$sql .= substr( $line, $i, $n );
					$i   += $n;
					if ( $i >= $len ) {
						break;
					}
					if ( '\\' === $line[ $i ] ) {
						$sql .= substr( $line, $i, 2 );
						$i   += 2;
					} else {
						$sql  .= $line[ $i++ ];
						$quote = '';
					}
					continue;
				}
				$n    = strcspn( $line, "'\"`;#-/", $i );
				$sql .= substr( $line, $i, $n );
				$i   += $n;
				if ( $i >= $len ) {
					break;
				}
				$c    = $line[ $i ];
				$next = $i + 1 < $len ? $line[ $i + 1 ] : '';
				if ( '#' === $c || ( '-' === $c && '-' === $next && ( $i + 2 >= $len || ctype_space( $line[ $i + 2 ] ) ) ) ) {
					$sql .= "\n";
					break;
				}
				if ( '/' === $c && '*' === $next ) {
					$comment = true;
					$i      += 2;
					continue;
				}
				++$i;
				if ( ';' === $c ) {
					if ( '' !== trim( $sql ) ) {
						yield trim( $sql );
					}
					$sql = '';
					continue;
				}
				if ( "'" === $c || '"' === $c || '`' === $c ) {
					$quote = $c;
				}
				$sql .= $c;
			}
		}
		fclose( $h );
		if ( '' !== trim( $sql ) ) {
			yield trim( $sql );
		}
	}

	/** Replace strings (e.g. URLs) without breaking PHP serialized data. Does not use unserialize(). */
	public static function replace( $value, array $map ) {
		if ( preg_match( '/^(?:[aOC]:\d+:|s:\d+:")/', $value ) ) {
			return self::replace_serialized( $value, $map );
		}
		return strtr( $value, $map );
	}

	private static function replace_serialized( $data, array $map ) {
		$out = '';
		$pos = 0;
		$len = strlen( $data );
		while ( preg_match( '/s:(\d+):"/', $data, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			$at    = $m[0][1];
			$start = $at + strlen( $m[0][0] );
			$n     = (int) $m[1][0];
			if ( $start + $n + 2 > $len || '";' !== substr( $data, $start + $n, 2 ) ) {
				$out .= substr( $data, $pos, $start - $pos );
				$pos  = $start;
				continue;
			}
			$new  = self::replace( substr( $data, $start, $n ), $map );
			$out .= substr( $data, $pos, $at - $pos ) . 's:' . strlen( $new ) . ':"' . $new . '";';
			$pos  = $start + $n + 2;
		}
		return $out . substr( $data, $pos );
	}
}
