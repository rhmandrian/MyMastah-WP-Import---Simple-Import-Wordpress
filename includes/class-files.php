<?php
defined( 'ABSPATH' ) || exit;

/** wp-content files: plugins, themes, uploads (images), languages, etc. */
class WPDBM_Files {

	private static function allowed( $relative ) {
		$parts = explode( '/', $relative );
		if ( count( $parts ) < 2 || false !== strpbrk( $relative, "\\\0" ) || array_intersect( $parts, array( '', '.', '..' ) ) ) {
			return false; // root files and drop-ins (object-cache.php, db.php) are never touched.
		}
		if ( in_array( $parts[0], array( 'wpdbm-backups', 'ai1wm-backups', 'cache', 'upgrade', 'upgrade-temp-backup' ), true ) ) {
			return false;
		}
		$self = basename( dirname( __DIR__ ) );
		return ! ( 'plugins' === $parts[0] && $self === $parts[1] ) && '.wpress' !== strtolower( substr( $relative, -7 ) );
	}

	/** Yields relative path => absolute path for export. Symlinked folders are not followed. */
	public static function all( $dir = '' ) {
		foreach ( scandir( rtrim( WP_CONTENT_DIR . '/' . $dir, '/' ) ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$relative = ltrim( "$dir/$item", '/' );
			$full     = WP_CONTENT_DIR . '/' . $relative;
			if ( is_dir( $full ) ) {
				if ( ! is_link( $full ) && self::allowed( "$relative/x" ) ) {
					yield from self::all( $relative );
				}
			} elseif ( self::allowed( $relative ) ) {
				yield $relative => $full;
			}
		}
	}

	public static function restore( $archive ) {
		return WPDBM_Archive::extract( $archive, function ( $relative ) {
			if ( ! self::allowed( $relative ) ) {
				return null;
			}
			$target = WP_CONTENT_DIR . '/' . $relative;
			if ( ! wp_mkdir_p( dirname( $target ) ) ) {
				throw new RuntimeException( "Unable to create folder for $relative." );
			}
			return $target;
		} );
	}
}
