<?php
defined( 'ABSPATH' ) || exit;

class WPDBM_Database {
	const TOKEN = 'SERVMASK_PREFIX_';

	/** Storage folder protected from direct access. */
	public static function dir() {
		$dir = WP_CONTENT_DIR . '/wpdbm-backups';
		wp_mkdir_p( $dir );
		if ( ! file_exists( "$dir/.htaccess" ) ) {
			file_put_contents( "$dir/.htaccess", "Require all denied\n" );
			file_put_contents( "$dir/index.php", "<?php\n" );
		}
		return $dir;
	}

	private static function query( $sql ) {
		global $wpdb;
		if ( false === $wpdb->query( $sql ) ) {
			throw new RuntimeException( 'Query failed: ' . $wpdb->last_error );
		}
	}

	private static function tables( $prefix ) {
		global $wpdb;
		$rows = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N );
		$out  = array();
		foreach ( $rows as $r ) {
			if ( 'BASE TABLE' === $r[1] && 0 === strpos( $r[0], $prefix ) ) {
				$out[] = $r[0];
			}
		}
		return $out;
	}

	public static function export( $with_files = true ) {
		global $wpdb;
		$id   = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 16, false ) );
		$dir  = self::dir();
		$sql  = "$dir/$id.sql";
		$json = "$dir/$id.json";
		$file = "$dir/$id.wpress";
		try {
			$h = fopen( $sql, 'wb' );
			if ( ! $h ) {
				throw new RuntimeException( 'The backup folder is not writable.' );
			}
			$put = function ( $line ) use ( $h ) {
				if ( fwrite( $h, $line . "\n" ) !== strlen( $line ) + 1 ) {
					throw new RuntimeException( 'Failed to write the dump (disk full?).' );
				}
			};
			foreach ( self::tables( $wpdb->prefix ) as $table ) {
				self::dump_table( $table, $put );
			}
			fclose( $h );

			file_put_contents( $json, wp_json_encode( array(
				'SiteURL'    => site_url(),
				'HomeURL'    => home_url(),
				'Plugin'     => array( 'Version' => WPDBM_VERSION ),
				'WordPress'  => array( 'Version' => get_bloginfo( 'version' ), 'Content' => WP_CONTENT_DIR ),
				'Database'   => array(
					'Version' => $wpdb->db_version(),
					'Charset' => $wpdb->charset,
					'Collate' => $wpdb->collate,
					'Prefix'  => $wpdb->prefix,
				),
				'Plugins'    => array_values( (array) get_option( 'active_plugins' ) ),
				'Template'   => get_option( 'template' ),
				'Stylesheet' => get_option( 'stylesheet' ),
			) ) );

			$entries = ( function () use ( $json, $sql, $with_files ) {
				yield 'package.json' => $json;
				if ( $with_files ) {
					yield from WPDBM_Files::all();
				}
				yield 'database.sql' => $sql;
			} )();
			WPDBM_Archive::create( $file, $entries );
		} finally {
			@unlink( $sql );
			@unlink( $json );
		}
		return $file;
	}

	private static function dump_table( $table, callable $put ) {
		global $wpdb;
		$name   = self::TOKEN . substr( $table, strlen( $wpdb->prefix ) );
		$create = $wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N );
		if ( ! $create ) {
			throw new RuntimeException( "Failed to read the structure of $table." );
		}
		$put( "DROP TABLE IF EXISTS `$name`;" );
		$put( str_replace( '`' . $wpdb->prefix, '`' . self::TOKEN, $create[1] ) . ';' );

		$binary = array();
		foreach ( $wpdb->get_results( "SHOW COLUMNS FROM `$table`" ) as $col ) {
			if ( preg_match( '/blob|binary|^bit|geometry|point|polygon|linestring/i', $col->Type ) ) {
				$binary[ $col->Field ] = true;
			}
		}
		$keys  = $wpdb->get_results( "SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'" );
		$order = $keys ? ' ORDER BY `' . implode( '`,`', wp_list_pluck( $keys, 'Column_name' ) ) . '`' : '';

		for ( $offset = 0; ; $offset += 200 ) {
			$rows = $wpdb->get_results( "SELECT * FROM `$table`$order LIMIT $offset, 200", ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new RuntimeException( "Failed to read $table: " . $wpdb->last_error );
			}
			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $row as $col => $v ) {
					if ( ( 'option_name' === $col || 'meta_key' === $col ) && 0 === strpos( (string) $v, $wpdb->prefix ) ) {
						$v = self::TOKEN . substr( $v, strlen( $wpdb->prefix ) );
					}
					if ( null === $v ) {
						$values[] = 'NULL';
					} elseif ( isset( $binary[ $col ] ) && '' !== $v ) {
						$values[] = '0x' . bin2hex( $v );
					} else {
						$values[] = "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $v ) ) . "'";
					}
				}
				$put( "INSERT INTO `$name` (`" . implode( '`,`', array_keys( $row ) ) . '`) VALUES (' . implode( ',', $values ) . ');' );
			}
			if ( count( $rows ) < 200 ) {
				break;
			}
		}
	}

	/** Import into temporary tables first, then swap them all at once. The site stays safe on failure. */
	public static function import( $archive ) {
		global $wpdb;
		$dir  = self::dir();
		$files = 0;
		$rand = strtolower( wp_generate_password( 4, false ) );
		$tmp  = "wpxt{$rand}_";
		$old  = "wpxo{$rand}_";
		$sql  = "$dir/import-$rand.sql";
		$json = "$dir/import-$rand.json";
		try {
			$targets = array( 'package.json' => $json, 'database.sql' => $sql );
			WPDBM_Archive::extract( $archive, function ( $relative ) use ( $targets ) {
				return $targets[ $relative ] ?? null;
			} );
			if ( ! is_file( $sql ) ) {
				throw new RuntimeException( 'database.sql was not found in the archive.' );
			}
			$package = ! is_file( $json ) ? array() : (array) json_decode( file_get_contents( $json ), true );
			if ( ! empty( $package['Encrypted'] ) || ! empty( $package['Compression']['Enabled'] ) ) {
				throw new RuntimeException( 'Encrypted or compressed archives are not supported yet.' );
			}
			$new_site   = site_url();
			$new_home   = home_url();
			$old_active = (array) get_option( 'active_plugins' );

			self::query( 'SET FOREIGN_KEY_CHECKS = 0' );
			self::query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
			foreach ( WPDBM_SQL::statements( $sql ) as $statement ) {
				self::run( $statement, $tmp );
			}

			$new_tables = self::tables( $tmp );
			foreach ( array( 'options', 'users', 'usermeta' ) as $core ) {
				if ( ! in_array( $tmp . $core, $new_tables, true ) ) {
					throw new RuntimeException( "Core table '$core' is missing from the dump." );
				}
			}

			$old_site = isset( $package['SiteURL'] ) ? $package['SiteURL'] : $wpdb->get_var( "SELECT option_value FROM `{$tmp}options` WHERE option_name = 'siteurl'" );
			$old_home = isset( $package['HomeURL'] ) ? $package['HomeURL'] : $wpdb->get_var( "SELECT option_value FROM `{$tmp}options` WHERE option_name = 'home'" );
			$urls = array( $old_site => $new_site, $old_home => $new_home );
			if ( ! empty( $package['WordPress']['Content'] ) ) {
				$urls[ $package['WordPress']['Content'] ] = WP_CONTENT_DIR;
			}
			self::replace_urls( $new_tables, $urls );

			// All-in-One exports keep the active plugins and theme in package.json.
			$option = function ( $name, $value ) use ( $wpdb, $tmp ) {
				$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO `{$tmp}options` (option_name, option_value) VALUES (%s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $name, $value ) );
				if ( false === $ok ) {
					throw new RuntimeException( 'Query failed: ' . $wpdb->last_error );
				}
			};
			$current = $wpdb->get_var( "SELECT option_value FROM `{$tmp}options` WHERE option_name = 'active_plugins'" );
			$active  = ! empty( $package['Plugins'] ) ? (array) $package['Plugins'] : (array) maybe_unserialize( $current );
			$self    = plugin_basename( dirname( __DIR__ ) . '/wpress-db.php' );
			if ( in_array( $self, $old_active, true ) ) {
				$active[] = $self;
			}
			$option( 'active_plugins', serialize( array_values( array_unique( array_filter( $active ) ) ) ) );
			foreach ( array( 'Template' => 'template', 'Stylesheet' => 'stylesheet' ) as $key => $name ) {
				if ( ! empty( $package[ $key ] ) && is_string( $package[ $key ] ) ) {
					$option( $name, $package[ $key ] );
				}
			}
			$wpdb->query( "DELETE FROM `{$tmp}options` WHERE option_name = 'rewrite_rules'" );

			// Files are written only after the database has been loaded successfully.
			if ( ! defined( 'DISALLOW_FILE_MODS' ) || ! DISALLOW_FILE_MODS ) {
				$files = WPDBM_Files::restore( $archive );
			}

			// Swap the tables with a single RENAME statement (atomic).
			$existing = self::tables( $wpdb->prefix );
			$renames  = array();
			foreach ( $new_tables as $t ) {
				$suffix = substr( $t, strlen( $tmp ) );
				$target = $wpdb->prefix . $suffix;
				if ( in_array( $target, $existing, true ) ) {
					$renames[] = "`$target` TO `$old$suffix`";
				}
				$renames[] = "`$t` TO `$target`";
			}
			self::query( 'RENAME TABLE ' . implode( ', ', $renames ) );
		} finally {
			foreach ( array_merge( self::tables( $tmp ), self::tables( $old ) ) as $t ) {
				$wpdb->query( "DROP TABLE IF EXISTS `$t`" );
			}
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
			@unlink( $sql );
			@unlink( $json );
		}
		wp_cache_flush();
		return $files;
	}

	/** Only DROP/CREATE/INSERT on temporary tables are executed. */
	private static function run( $statement, $tmp ) {
		global $wpdb;
		$head = '/^(DROP TABLE IF EXISTS|CREATE TABLE(?: IF NOT EXISTS)?|INSERT INTO)\s+`' . self::TOKEN . '([A-Za-z0-9_$]+)`/i';
		if ( ! preg_match( $head, $statement, $m ) ) {
			return; // SET, transactions, views, etc. are ignored.
		}
		$rest = substr( $statement, strlen( $m[0] ) );
		if ( 0 === stripos( $m[1], 'CREATE' ) ) {
			$rest = str_replace( '`' . self::TOKEN, '`' . $tmp, $rest );
			$rest = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+/i', '', $rest );
		} elseif ( 0 === stripos( $m[1], 'INSERT' ) ) {
			$rest = str_replace( self::TOKEN, $wpdb->prefix, $rest );
		} elseif ( '' !== trim( $rest ) ) {
			return;
		}
		self::query( $m[1] . ' `' . $tmp . $m[2] . '`' . $rest );
	}

	private static function replace_urls( array $tables, array $urls ) {
		global $wpdb;
		$map = array();
		foreach ( $urls as $from => $to ) {
			$from = untrailingslashit( (string) $from );
			$to   = untrailingslashit( $to );
			if ( '' === $from || $from === $to ) {
				continue;
			}
			$map[ $from ] = $to;
			$map[ str_replace( '/', '\/', $from ) ] = str_replace( '/', '\/', $to );
		}
		if ( ! $map ) {
			return;
		}
		foreach ( $tables as $table ) {
			$keys = wp_list_pluck( $wpdb->get_results( "SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'" ), 'Column_name' );
			if ( ! $keys ) {
				continue;
			}
			$text = array();
			foreach ( $wpdb->get_results( "SHOW COLUMNS FROM `$table`" ) as $col ) {
				if ( preg_match( '/char|text|json/i', $col->Type ) && ! in_array( $col->Field, $keys, true ) && 'guid' !== $col->Field ) {
					$text[] = $col->Field;
				}
			}
			if ( ! $text ) {
				continue;
			}
			$select = '`' . implode( '`,`', array_merge( $keys, $text ) ) . '`';
			$order  = '`' . implode( '`,`', $keys ) . '`';
			for ( $offset = 0; ; $offset += 200 ) {
				$rows = $wpdb->get_results( "SELECT $select FROM `$table` ORDER BY $order LIMIT $offset, 200", ARRAY_A );
				foreach ( $rows as $row ) {
					$change = array();
					foreach ( $text as $col ) {
						if ( null === $row[ $col ] ) {
							continue;
						}
						$new = WPDBM_SQL::replace( $row[ $col ], $map );
						if ( $new !== $row[ $col ] ) {
							$change[ $col ] = $new;
						}
					}
					if ( $change && false === $wpdb->update( $table, $change, array_intersect_key( $row, array_flip( $keys ) ) ) ) {
						throw new RuntimeException( "Failed to replace URLs in $table: " . $wpdb->last_error );
					}
				}
				if ( count( $rows ) < 200 ) {
					break;
				}
			}
		}
	}
}
