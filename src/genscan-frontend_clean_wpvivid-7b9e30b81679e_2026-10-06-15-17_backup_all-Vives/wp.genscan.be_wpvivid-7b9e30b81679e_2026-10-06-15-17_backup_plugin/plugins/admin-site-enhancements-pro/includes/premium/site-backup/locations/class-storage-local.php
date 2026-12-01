<?php
/**
 * Site Backup Local Storage Class
 *
 * Handles local file storage operations.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Storage_Local
 */
class ASENHA_Site_Backup_Storage_Local {

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
	}

	/**
	 * Get storage identifier
	 *
	 * @return string Storage identifier.
	 */
	public function get_id() {
		return 'local';
	}

	/**
	 * Get storage name
	 *
	 * @return string Storage name.
	 */
	public function get_name() {
		return __( 'Local Storage', 'admin-site-enhancements' );
	}

	/**
	 * Check if storage is available
	 *
	 * @return bool True if available.
	 */
	public function is_available() {
		return $this->helper->is_backup_directory_writable();
	}

	/**
	 * Store a backup file
	 *
	 * @param string $source_path    Source file path.
	 * @param string $destination_name Destination filename.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function store( $source_path, $destination_name ) {
		if ( ! file_exists( $source_path ) ) {
			return new WP_Error( 'source_not_found', __( 'Source file not found.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$destination_path = $backup_dir . '/' . sanitize_file_name( $destination_name );

		// Ensure backup directory exists
		$result = $this->helper->create_backup_directory();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Copy file
		if ( ! $wp_filesystem->copy( $source_path, $destination_path, true ) ) {
			return new WP_Error( 'copy_failed', __( 'Failed to store backup file.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Retrieve a backup file
	 *
	 * @param string $filename Filename to retrieve.
	 * @param string $destination_path Local path to save the file.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function retrieve( $filename, $destination_path ) {
		$backup_dir = $this->helper->get_backup_directory();
		$source_path = $backup_dir . '/' . sanitize_file_name( $filename );

		if ( ! file_exists( $source_path ) ) {
			return new WP_Error( 'file_not_found', __( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Copy file
		if ( ! $wp_filesystem->copy( $source_path, $destination_path, true ) ) {
			return new WP_Error( 'copy_failed', __( 'Failed to retrieve backup file.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Delete a backup file
	 *
	 * @param string $filename Filename to delete.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function delete( $filename ) {
		$backup_dir = $this->helper->get_backup_directory();
		$file_path = $backup_dir . '/' . sanitize_file_name( $filename );

		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'file_not_found', __( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		if ( ! wp_delete_file( $file_path ) ) {
			return new WP_Error( 'delete_failed', __( 'Failed to delete backup file.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * List backup files
	 *
	 * @return array Array of backup file info.
	 */
	public function list_files() {
		return $this->helper->get_backup_files();
	}

	/**
	 * Get storage usage
	 *
	 * @return array Array with 'used' and 'available' keys (in bytes).
	 */
	public function get_usage() {
		$backup_dir = $this->helper->get_backup_directory();
		$used = $this->helper->get_backup_directory_size();

		// Get disk free space
		$available = 0;
		if ( function_exists( 'disk_free_space' ) && is_dir( $backup_dir ) ) {
			$available = @disk_free_space( $backup_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $available ) {
				$available = 0;
			}
		}

		return array(
			'used'      => $used,
			'available' => $available,
			'used_human' => $this->helper->format_bytes( $used ),
			'available_human' => $this->helper->format_bytes( $available ),
		);
	}

	/**
	 * Get file info
	 *
	 * @param string $filename Filename to get info for.
	 * @return array|WP_Error File info array or WP_Error on failure.
	 */
	public function get_file_info( $filename ) {
		$backup_dir = $this->helper->get_backup_directory();
		$file_path = $backup_dir . '/' . sanitize_file_name( $filename );

		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'file_not_found', __( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		return array(
			'filename'      => $filename,
			'path'          => $file_path,
			'size'          => filesize( $file_path ),
			'size_human'    => $this->helper->format_bytes( filesize( $file_path ) ),
			'modified'      => filemtime( $file_path ),
			'modified_human' => gmdate( 'Y-m-d H:i:s', filemtime( $file_path ) ),
		);
	}

	/**
	 * Check if file exists
	 *
	 * @param string $filename Filename to check.
	 * @return bool True if exists.
	 */
	public function file_exists( $filename ) {
		$backup_dir = $this->helper->get_backup_directory();
		$file_path = $backup_dir . '/' . sanitize_file_name( $filename );

		return file_exists( $file_path );
	}

	/**
	 * Get full path to a backup file
	 *
	 * @param string $filename Filename.
	 * @return string Full path.
	 */
	public function get_file_path( $filename ) {
		$backup_dir = $this->helper->get_backup_directory();
		return $backup_dir . '/' . sanitize_file_name( $filename );
	}
}

