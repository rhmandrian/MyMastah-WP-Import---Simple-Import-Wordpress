<?php
/**
 * Plugin Name: MyMastah WP Import - Simple Import Wordpress
 * Description: Export and import your WordPress site (database, plugins, themes, media) in .wpress format.
 * Version: 1.1.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPDBM_VERSION', '1.1.0' );

require __DIR__ . '/includes/class-archive.php';
require __DIR__ . '/includes/class-sql.php';
require __DIR__ . '/includes/class-files.php';
require __DIR__ . '/includes/class-database.php';
require __DIR__ . '/includes/class-admin.php';

if ( is_admin() ) {
	new WPDBM_Admin();
}
