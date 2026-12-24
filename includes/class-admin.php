<?php
defined( 'ABSPATH' ) || exit;

class WPDBM_Admin {

	public function __construct() {
		add_action( 'admin_menu', function () {
			add_management_page( 'MyMastah WP Import - Simple Import Wordpress', 'MyMastah WP Import', 'manage_options', 'wpress-db', array( $this, 'page' ) );
		} );
		add_action( 'admin_post_wpdbm_export', array( $this, 'export' ) );
		add_action( 'admin_post_wpdbm_import', array( $this, 'import' ) );
	}

	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) || is_multisite() ) {
			wp_die( 'Not allowed (multisite is not supported yet).' );
		}
		check_admin_referer( $action );
		@set_time_limit( 0 );
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );
	}

	public function export() {
		$this->guard( 'wpdbm_export' );
		try {
			$file = WPDBM_Database::export();
		} catch ( Exception $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="database-' . gmdate( 'Ymd-His' ) . '.wpress"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file );
		unlink( $file );
		exit;
	}

	public function import() {
		$this->guard( 'wpdbm_import' );
		$uploaded = '';
		try {
			if ( empty( $_POST['confirm'] ) ) {
				throw new RuntimeException( 'Please tick the confirmation box.' );
			}
			if ( ! empty( $_FILES['archive']['name'] ) ) {
				if ( UPLOAD_ERR_OK !== $_FILES['archive']['error'] || ! is_uploaded_file( $_FILES['archive']['tmp_name'] ) ) {
					throw new RuntimeException( 'Upload failed. Check the upload size limit.' );
				}
				$name     = $_FILES['archive']['name'];
				$uploaded = WPDBM_Database::dir() . '/upload-' . wp_generate_password( 16, false ) . '.wpress';
				if ( ! move_uploaded_file( $_FILES['archive']['tmp_name'], $uploaded ) ) {
					throw new RuntimeException( 'Failed to save the uploaded file.' );
				}
				$file = $uploaded;
			} else {
				$name = sanitize_file_name( wp_unslash( $_POST['server_file'] ?? '' ) );
				$file = WPDBM_Database::dir() . '/' . $name;
			}
			if ( '.wpress' !== strtolower( substr( $name, -7 ) ) || ! is_file( $file ) ) {
				throw new RuntimeException( 'Please choose a .wpress file.' );
			}
			$backup = WPDBM_Database::export( false ); // automatic database backup.
			$count  = WPDBM_Database::import( $file );
			$message = "Import successful, $count files restored. Backup of the previous database: wp-content/wpdbm-backups/" . basename( $backup ) . '. You may need to log in again.';
		} catch ( Exception $e ) {
			$message = 'Import failed: ' . $e->getMessage();
		} finally {
			if ( $uploaded && is_file( $uploaded ) ) {
				unlink( $uploaded );
			}
		}
		wp_die( esc_html( $message ) . '<p><a href="' . esc_url( admin_url( 'tools.php?page=wpress-db' ) ) . '">Back</a></p>', 'MyMastah WP Import', array( 'response' => 200 ) );
	}

	public function page() {
		$files = glob( WPDBM_Database::dir() . '/*.wpress' ) ?: array();
		$url   = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<div class="wrap">
			<h1>MyMastah WP Import - Simple Import Wordpress</h1>
			<h2>Export</h2>
			<form method="post" action="<?php echo $url; ?>">
				<input type="hidden" name="action" value="wpdbm_export">
				<?php wp_nonce_field( 'wpdbm_export' ); submit_button( 'Download full site (.wpress)' ); ?>
			</form>
			<h2>Import</h2>
			<p>Server upload limit: <strong><?php echo esc_html( size_format( wp_max_upload_size() ) ); ?></strong>.
			For larger files, copy them via FTP to <code>wp-content/wpdbm-backups/</code>.</p>
			<form method="post" action="<?php echo $url; ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="wpdbm_import">
				<?php wp_nonce_field( 'wpdbm_import' ); ?>
				<p><input type="file" name="archive" accept=".wpress"></p>
				<p>or from the server:
					<select name="server_file"><option value="">— select —</option>
					<?php foreach ( $files as $f ) : ?>
						<option><?php echo esc_html( basename( $f ) ); ?></option>
					<?php endforeach; ?>
					</select></p>
				<p><label><input type="checkbox" name="confirm" value="1" required> I understand that this site's database and files will be overwritten.</label></p>
				<?php submit_button( 'Import', 'primary' ); ?>
			</form>
		</div>
		<?php
	}
}
