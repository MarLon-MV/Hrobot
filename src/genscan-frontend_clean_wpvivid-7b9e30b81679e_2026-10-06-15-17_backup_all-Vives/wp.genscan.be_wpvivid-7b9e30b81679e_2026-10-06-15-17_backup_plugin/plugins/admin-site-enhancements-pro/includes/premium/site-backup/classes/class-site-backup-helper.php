<?php
/**
 * Site Backup Helper Class
 *
 * Provides utility functions for server detection, directory creation,
 * and other common operations.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Helper
 */
class ASENHA_Site_Backup_Helper {

	/**
	 * Backup directory name prefix
	 *
	 * @var string
	 */
	private $backup_dir_prefix = 'asenha-backups-';

	/**
	 * Storage directory name prefix (storage site).
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private $storage_dir_prefix = 'asenha-storage-';

	/**
	 * Option key for leftover ABSPATH DB runner scripts awaiting automated deletion.
	 *
	 * @since 9.1.1
	 *
	 * @var string
	 */
	const LEFTOVER_DB_RUNNERS_OPTION = 'asenha_site_backup_leftover_runners';

	/**
	 * Transient key used to throttle leftover DB runner scans.
	 *
	 * @since 9.1.1
	 *
	 * @var string
	 */
	const LEFTOVER_DB_RUNNERS_SCAN_TRANSIENT = 'asenha_leftover_db_runner_scan';

	/**
	 * Public restore progress directory name (under wp-content).
	 *
	 * This directory is intentionally web-accessible so the browser can poll a
	 * static JSON progress file while WordPress/admin-ajax may be temporarily
	 * unavailable during database restore.
	 *
	 * Files inside use unguessable tokenized filenames and contain only
	 * operationally-safe progress information (e.g. overall step, table counters,
	 * current table name/expected rows, and a short message). Do not include
	 * secrets (tokens), filesystem paths, credentials, or other sensitive data.
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private $public_restore_progress_dirname = 'asenha-restore-progress';

	/**
	 * Public migration progress directory name (under wp-content).
	 *
	 * This directory is intentionally web-accessible so the browser can poll a
	 * static JSON progress file while WordPress/admin-ajax may be temporarily
	 * unavailable during database import (core tables being dropped/recreated).
	 *
	 * Files inside use unguessable tokenized filenames and contain only
	 * operationally-safe progress information (e.g. overall step, table counters,
	 * current table name/expected rows, and a short message). Do not include
	 * secrets (tokens), filesystem paths, credentials, or other sensitive data.
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private $public_migration_progress_dirname = 'asenha-migration-progress';

	/**
	 * Sanitized diagnostics from the most recent backup worker spawn attempt.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string,mixed>
	 */
	private $last_backup_spawn_diagnostics = array();

	/**
	 * File extensions that should not be compressed (already compressed)
	 *
	 * @var array
	 */
	private $no_compress_extensions = array(
		// Images
		'jpg',
		'jpeg',
		'png',
		'gif',
		'webp',
		// Archives
		'zip',
		'gz',
		'bz2',
		'xz',
		'rar',
		'7z',
		'tar.gz',
		'tgz',
		// Media
		'mp3',
		'mp4',
		'avi',
		'mov',
		'wmv',
		'flv',
		'mkv',
		'm4a',
		'm4v',
		'ogg',
		'ogv',
		'webm',
		// Other
		'pdf',
		'woff',
		'woff2',
	);

	/**
	 * Lazy-load the standalone script generator.
	 *
	 * @since 9.1.3
	 *
	 * @return true|WP_Error
	 */
	public static function load_script_generator() {
		if ( class_exists( 'ASENHA_Site_Backup_Script_Generator', false ) ) {
			return true;
		}

		$path = dirname( __FILE__ ) . '/class-site-backup-script-generator.php';
		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
			return new WP_Error(
				'asenha_script_generator_missing',
				__( 'The Site Backup script generator is missing. Restore the plugin files or check whether a host malware scanner quarantined them. This is a known false positive.', 'admin-site-enhancements' )
			);
		}

		require_once $path;

		if ( ! class_exists( 'ASENHA_Site_Backup_Script_Generator', false ) ) {
			return new WP_Error(
				'asenha_script_generator_missing',
				__( 'The Site Backup script generator is missing. Restore the plugin files or check whether a host malware scanner quarantined them. This is a known false positive.', 'admin-site-enhancements' )
			);
		}

		return true;
	}

	/**
	 * Decode a base64url payload.
	 *
	 * @since 9.1.3
	 *
	 * @param string $token Base64url token (padding optional).
	 * @return string|false
	 */
	public static function decode_base64url( $token ) {
		$token = trim( (string) $token );
		if ( '' === $token ) {
			return false;
		}

		if ( function_exists( 'sodium_base642bin' ) && defined( 'SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING' ) ) {
			try {
				$decoded = sodium_base642bin( $token, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING, '' );
				if ( is_string( $decoded ) ) {
					return $decoded;
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Fall through to the PHP decoder.
			}
		}

		$token = strtr( $token, '-_', '+/' );
		$pad   = strlen( $token ) % 4;
		if ( $pad ) {
			$token .= str_repeat( '=', 4 - $pad );
		}

		return base64_decode( $token, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Initialize the helper
	 */
	public function init() {
		// Store server info in transient on first load
		if ( false === get_transient( 'asenha_site_backup_server_info' ) ) {
			$this->detect_and_store_server_info();
		}
	}

	/**
	 * Detect server information and store in transient
	 */
	public function detect_and_store_server_info() {
		$server_info = array(
			'web_server'   => $this->detect_web_server(),
			'is_localhost' => $this->is_localhost(),
			'php_version'  => PHP_VERSION,
			'max_execution_time' => ini_get( 'max_execution_time' ),
			'memory_limit' => ini_get( 'memory_limit' ),
			'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
			'post_max_size' => ini_get( 'post_max_size' ),
		);

		set_transient( 'asenha_site_backup_server_info', $server_info, DAY_IN_SECONDS );

		return $server_info;
	}

	/**
	 * Get stored server info
	 *
	 * @return array Server information
	 */
	public function get_server_info() {
		$server_info = get_transient( 'asenha_site_backup_server_info' );

		if ( false === $server_info ) {
			$server_info = $this->detect_and_store_server_info();
		}

		return $server_info;
	}

	/**
	 * Mask an email address for admin UI display.
	 *
	 * Keeps only the first 3 characters on each side of the @ symbol and masks
	 * the rest with asterisks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	public function mask_email_for_display( $email ) {
		$email = sanitize_email( (string) $email );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return $email;
		}

		list( $local_part, $domain_part ) = explode( '@', $email, 2 );
		if ( '' === $local_part || '' === $domain_part ) {
			return $email;
		}

		return $this->mask_email_segment_for_display( $local_part ) . '@' . $this->mask_email_segment_for_display( $domain_part );
	}

	/**
	 * Mask an email segment for display.
	 *
	 * @since 8.7.0
	 *
	 * @param string $segment Email segment.
	 * @return string
	 */
	private function mask_email_segment_for_display( $segment ) {
		$segment = sanitize_text_field( (string) $segment );
		if ( '' === $segment ) {
			return '';
		}

		$visible     = substr( $segment, 0, 3 );
		$mask_length = max( 0, strlen( $segment ) - 3 );

		if ( 0 === $mask_length ) {
			return $visible;
		}

		return $visible . str_repeat( '*', $mask_length );
	}

	/**
	 * Detect the web server type
	 *
	 * @return string Web server type (apache, nginx, litespeed, unknown)
	 */
	public function detect_web_server() {
		$server_software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$server_software_lower = strtolower( $server_software );

		if ( strpos( $server_software_lower, 'apache' ) !== false ) {
			return 'apache';
		}

		if ( strpos( $server_software_lower, 'nginx' ) !== false ) {
			return 'nginx';
		}

		if ( strpos( $server_software_lower, 'litespeed' ) !== false ) {
			return 'litespeed';
		}

		// Additional check for LiteSpeed via specific header
		if ( isset( $_SERVER['HTTP_X_LSCACHE'] ) || isset( $_SERVER['X-LiteSpeed-Cache-Control'] ) ) {
			return 'litespeed';
		}

		// Check for NGINX via fastcgi_param
		if ( isset( $_SERVER['NGINX_VERSION'] ) ) {
			return 'nginx';
		}

		return 'unknown';
	}

	/**
	 * Check if the site is running on localhost
	 *
	 * @return bool True if localhost, false otherwise
	 */
	public function is_localhost() {
		$site_url = get_site_url();
		$host = wp_parse_url( $site_url, PHP_URL_HOST );

		// Check for common localhost identifiers
		$localhost_identifiers = array(
			'localhost',
			'127.0.0.1',
			'::1',
		);

		if ( in_array( $host, $localhost_identifiers, true ) ) {
			return true;
		}

		// Check for common local development TLDs
		$local_tlds = array(
			'.local',
			'.test',
			'.dev',
			'.localhost',
			'.invalid',
			'.example',
		);

		foreach ( $local_tlds as $tld ) {
			if ( substr( $host, -strlen( $tld ) ) === $tld ) {
				return true;
			}
		}

		// Check for private IP ranges
		$ip = gethostbyname( $host );
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false ) {
			// IP is in a private or reserved range
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the active WordPress database driver is MySQL-compatible.
	 *
	 * WordPress Studio and Playground use SQLite via a db.php drop-in. Those
	 * installs still define dummy DB_HOST=localhost constants, but $wpdb never
	 * opens MySQL. Core wpdb does not always expose is_mysql, so its absence is
	 * treated as the normal MySQL case.
	 *
	 * @since 9.1.1
	 *
	 * @return bool True when mysqli/MySQL should be used.
	 */
	public function is_mysql_database() {
		global $wpdb;

		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return false;
		}

		if ( defined( 'DATABASE_TYPE' ) && 'sqlite' === DATABASE_TYPE ) {
			return false;
		}

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return true;
		}

		return ! property_exists( $wpdb, 'is_mysql' ) || true === $wpdb->is_mysql;
	}

	/**
	 * Parse a MySQL DB_HOST value into host, port, and socket.
	 *
	 * Prefers wpdb::parse_db_host() (IPv6, socket, and port). When host is
	 * localhost and no socket was specified, the PHP default socket is baked
	 * in so standalone runners inherit the same path WordPress used.
	 *
	 * @since 9.1.1
	 *
	 * @param string|null $db_host Optional. Host string. Defaults to DB_HOST.
	 * @return array{host:string,port:?int,socket:?string}
	 */
	public function parse_mysql_connection_args( $db_host = null ) {
		global $wpdb;

		if ( null === $db_host ) {
			$db_host = defined( 'DB_HOST' ) ? DB_HOST : 'localhost';
		}
		$db_host = (string) $db_host;
		$host    = $db_host;
		$port    = null;
		$socket  = null;

		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'parse_db_host' ) ) {
			$parsed = $wpdb->parse_db_host( $db_host );
			if ( is_array( $parsed ) ) {
				$host   = isset( $parsed[0] ) && is_string( $parsed[0] ) && '' !== $parsed[0] ? $parsed[0] : $db_host;
				$port   = isset( $parsed[1] ) && is_numeric( $parsed[1] ) ? (int) $parsed[1] : null;
				$socket = isset( $parsed[2] ) && is_string( $parsed[2] ) && '' !== $parsed[2] ? $parsed[2] : null;
			}
		} elseif ( false !== strpos( $db_host, ':/' ) ) {
			$parts  = explode( ':', $db_host, 2 );
			$host   = $parts[0];
			$socket = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : null;
		} elseif ( false !== strpos( $db_host, ':' ) ) {
			$parts = explode( ':', $db_host, 2 );
			$host  = $parts[0];
			$port  = isset( $parts[1] ) && is_numeric( $parts[1] ) ? (int) $parts[1] : null;
		}

		if ( ( null === $socket || '' === $socket ) && 'localhost' === strtolower( (string) $host ) ) {
			$ini_socket = ini_get( 'mysqli.default_socket' );
			if ( is_string( $ini_socket ) && '' !== $ini_socket ) {
				$socket = $ini_socket;
			}
		}

		if ( null !== $port && $port <= 0 ) {
			$port = null;
		}

		return array(
			'host'   => $host,
			'port'   => $port,
			'socket' => $socket,
		);
	}

	/**
	 * Open a mysqli connection, retrying 127.0.0.1 when localhost socket connect fails.
	 *
	 * @since 9.1.1
	 *
	 * @param string      $host     Hostname.
	 * @param string      $user     Database user.
	 * @param string      $password Database password.
	 * @param string      $database Database name.
	 * @param int|null    $port     Optional TCP port.
	 * @param string|null $socket   Optional Unix socket path.
	 * @return \mysqli
	 */
	public function connect_mysqli( $host, $user, $password, $database, $port = null, $socket = null ) {
		mysqli_report( MYSQLI_REPORT_OFF );

		$port_arg   = ( is_numeric( $port ) && (int) $port > 0 ) ? (int) $port : 3306;
		$socket_arg = ( is_string( $socket ) && '' !== $socket ) ? $socket : null;
		$host       = (string) $host;

		$mysqli = new mysqli( $host, (string) $user, (string) $password, (string) $database, $port_arg, $socket_arg );

		if ( $this->mysqli_should_retry_localhost_tcp( $host, $mysqli ) ) {
			$mysqli = new mysqli( '127.0.0.1', (string) $user, (string) $password, (string) $database, $port_arg );
		}

		return $mysqli;
	}

	/**
	 * Whether a failed mysqli connect should retry over TCP to 127.0.0.1.
	 *
	 * @since 9.1.1
	 *
	 * @param string $host   Host used for the attempt.
	 * @param \mysqli $mysqli Connection object after a failed attempt.
	 * @return bool
	 */
	public function mysqli_should_retry_localhost_tcp( $host, $mysqli ) {
		if ( 'localhost' !== strtolower( (string) $host ) ) {
			return false;
		}

		if ( ! $mysqli instanceof mysqli ) {
			return false;
		}

		if ( empty( $mysqli->connect_error ) ) {
			return false;
		}

		$errno = (int) $mysqli->connect_errno;
		$error = (string) $mysqli->connect_error;

		if ( 2002 === $errno ) {
			return true;
		}

		if ( false !== stripos( $error, 'No such file or directory' ) ) {
			return true;
		}

		if ( false !== stripos( $error, "Can't connect to local MySQL server" ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Get the backup directory path
	 *
	 * @return string Backup directory path
	 */
	public function get_backup_directory() {
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		
		if ( isset( $options['site_backup']['backup_directory'] ) && ! empty( $options['site_backup']['backup_directory'] ) ) {
			return $options['site_backup']['backup_directory'];
		}

		// Generate a unique backup directory name
		$hash = $this->get_or_create_backup_hash();
		$backup_dir = WP_CONTENT_DIR . '/' . $this->backup_dir_prefix . $hash;

		return $backup_dir;
	}

	/**
	 * Get the web-relative path to the backup directory under wp-content.
	 *
	 * @since 8.7.0
	 *
	 * @return string Relative path (e.g. asenha-backups-abc123) or empty when not under wp-content.
	 */
	public function get_backup_directory_web_relative_path() {
		$backup_dir     = wp_normalize_path( untrailingslashit( (string) $this->get_backup_directory() ) );
		$wp_content_dir = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
		$rel_prefix     = $wp_content_dir . '/';

		if ( 0 !== strpos( $backup_dir, $rel_prefix ) ) {
			return '';
		}

		return ltrim( substr( $backup_dir, strlen( $wp_content_dir ) ), '/' );
	}

	/**
	 * Get a direct public HTTP URL for a local backup artifact filename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Artifact basename.
	 * @return string Public URL or empty when unavailable.
	 */
	public function get_backup_artifact_public_url( $filename ) {
		$filename = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return '';
		}

		$rel_dir = $this->get_backup_directory_web_relative_path();
		if ( '' === $rel_dir ) {
			return '';
		}

		return esc_url_raw( content_url( '/' . $rel_dir . '/' . rawurlencode( $filename ) ) );
	}

	/**
	 * Get the preferred download URL for a local backup artifact.
	 *
	 * Uses the direct public URL when the backup directory is web-accessible under
	 * wp-content; otherwise falls back to the admin-ajax download endpoint.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Artifact basename.
	 * @return string Download URL.
	 */
	public function get_local_backup_download_url( $filename ) {
		$filename = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return '';
		}

		$public_url = $this->get_backup_artifact_public_url( $filename );
		if ( '' !== $public_url ) {
			return $public_url;
		}

		return wp_nonce_url(
			admin_url( 'admin-ajax.php?action=asenha_download_backup&filename=' . rawurlencode( $filename ) ),
			'asenha_site_backup_nonce',
			'nonce'
		);
	}

	/**
	 * Get the preferred download URL for a local multipart metadata file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $meta_filename Metadata filename (*.parts.json).
	 * @return string Download URL.
	 */
	public function get_local_backup_download_meta_url( $meta_filename ) {
		$meta_filename = $this->sanitize_backup_filename_basename( (string) $meta_filename );
		if ( '' === $meta_filename ) {
			return '';
		}

		$public_url = $this->get_backup_artifact_public_url( $meta_filename );
		if ( '' !== $public_url ) {
			return $public_url;
		}

		return wp_nonce_url(
			admin_url( 'admin-ajax.php?action=asenha_download_backup_meta&filename=' . rawurlencode( $meta_filename ) ),
			'asenha_site_backup_nonce',
			'nonce'
		);
	}

	/**
	 * Get the preferred download URL for a local multipart part file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $meta_filename Metadata filename (*.parts.json).
	 * @param int    $part_index    1-based part index.
	 * @param string $part_name     Optional part basename when known.
	 * @return string Download URL.
	 */
	public function get_local_backup_download_part_url( $meta_filename, $part_index, $part_name = '' ) {
		$part_name = $this->sanitize_backup_filename_basename( (string) $part_name );
		if ( '' !== $part_name ) {
			$public_url = $this->get_backup_artifact_public_url( $part_name );
			if ( '' !== $public_url ) {
				return $public_url;
			}
		}

		$meta_filename = $this->sanitize_backup_filename_basename( (string) $meta_filename );
		if ( '' === $meta_filename ) {
			return '';
		}

		return wp_nonce_url(
			admin_url( 'admin-ajax.php?action=asenha_download_backup_part&meta=' . rawurlencode( $meta_filename ) . '&part=' . absint( $part_index ) ),
			'asenha_site_backup_nonce',
			'nonce'
		);
	}

	/**
	 * Get the backup directory name prefix.
	 *
	 * Used by restore logic to safely exclude any backup directories from being
	 * restored into wp-content, regardless of the current backup_hash value.
	 *
	 * @since 8.7.0
	 *
	 * @return string Backup directory prefix (e.g. 'asenha-backups-').
	 */
	public function get_backup_dir_prefix() {
		return $this->backup_dir_prefix;
	}

	/**
	 * Get the storage directory name prefix.
	 *
	 * @since 8.7.0
	 *
	 * @return string Storage directory prefix (e.g. 'asenha-storage-').
	 */
	public function get_storage_dir_prefix() {
		return $this->storage_dir_prefix;
	}

	/**
	 * Get or create a unique hash for the storage directory (storage site).
	 *
	 * @since 8.7.0
	 *
	 * @return string Hash string.
	 */
	public function get_or_create_storage_hash() {
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		if ( ! isset( $options['site_backup']['storage'] ) || ! is_array( $options['site_backup']['storage'] ) ) {
			$options['site_backup']['storage'] = array();
		}

		if ( isset( $options['site_backup']['storage']['storage_hash'] ) && ! empty( $options['site_backup']['storage']['storage_hash'] ) ) {
			return sanitize_file_name( (string) $options['site_backup']['storage']['storage_hash'] );
		}

		$hash = wp_generate_password( 12, false, false );
		$options['site_backup']['storage']['storage_hash'] = $hash;
		update_option( ASENHA_SLUG_U . '_extra', $options );

		return sanitize_file_name( (string) $hash );
	}

	/**
	 * Get the storage root directory path (storage site).
	 *
	 * @since 8.7.0
	 *
	 * @return string Absolute directory path under wp-content.
	 */
	public function get_storage_root_directory() {
		$hash = $this->get_or_create_storage_hash();
		return WP_CONTENT_DIR . '/' . $this->storage_dir_prefix . $hash;
	}

	/**
	 * Ensure the storage root directory exists and is protected.
	 *
	 * @since 8.7.0
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function ensure_storage_root_directory() {
		$dir = $this->get_storage_root_directory();

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return new WP_Error( 'asenha_storage_create_dir_failed', __( 'Failed to create storage directory.', 'admin-site-enhancements' ) );
			}
		}

		$this->create_storage_protection_files( $dir );

		return true;
	}

	/**
	 * Ensure a per-origin storage subdirectory exists (storage site).
	 *
	 * @since 8.7.0
	 *
	 * @param string $subdir Subdirectory name under the storage root.
	 * @return string|WP_Error Absolute directory path or WP_Error.
	 */
	public function ensure_storage_origin_directory( $subdir ) {
		$subdir = sanitize_file_name( (string) $subdir );
		if ( '' === $subdir ) {
			return new WP_Error( 'asenha_storage_invalid_subdir', __( 'Invalid origin storage directory name.', 'admin-site-enhancements' ) );
		}

		$root_ok = $this->ensure_storage_root_directory();
		if ( is_wp_error( $root_ok ) ) {
			return $root_ok;
		}

		$root = $this->get_storage_root_directory();
		$dir  = rtrim( $root, '/\\' ) . '/' . $subdir;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return new WP_Error( 'asenha_storage_create_dir_failed', __( 'Failed to create origin storage directory.', 'admin-site-enhancements' ) );
			}
		}

		// Add protection files to reduce directory listing exposure.
		$index_php = trailingslashit( $dir ) . 'index.php';
		if ( ! $wp_filesystem->exists( $index_php ) ) {
			$wp_filesystem->put_contents( $index_php, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}
		$index_html = trailingslashit( $dir ) . '.index.html';
		if ( ! $wp_filesystem->exists( $index_html ) ) {
			$wp_filesystem->put_contents( $index_html, '', FS_CHMOD_FILE );
		}

		return $dir;
	}

	/**
	 * Create protection files for the storage directory.
	 *
	 * Similar semantics to the backup directory: allow direct downloads of the archive artifacts
	 * while denying other requests when Apache/LiteSpeed rules apply.
	 *
	 * @since 8.7.0
	 *
	 * @param string $storage_dir Absolute storage directory path.
	 * @return void
	 */
	private function create_storage_protection_files( $storage_dir ) {
		global $wp_filesystem;

		$server_type = $this->detect_web_server();

		$index_php = trailingslashit( $storage_dir ) . 'index.php';
		if ( ! $wp_filesystem->exists( $index_php ) ) {
			$wp_filesystem->put_contents( $index_php, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}

		$index_html = trailingslashit( $storage_dir ) . '.index.html';
		if ( ! $wp_filesystem->exists( $index_html ) ) {
			$wp_filesystem->put_contents( $index_html, '', FS_CHMOD_FILE );
		}

		if ( in_array( $server_type, array( 'apache', 'litespeed', 'unknown' ), true ) ) {
			$htaccess = trailingslashit( $storage_dir ) . '.htaccess';
			$htaccess_content  = "# ASE Site Backup - Storage Directory Protection\n";
			$htaccess_content .= "# Allows direct downloads of *.zip and multipart artifacts while denying other requests.\n\n";
			$htaccess_content .= "<IfModule mod_rewrite.c>\n";
			$htaccess_content .= "RewriteEngine On\n";
			$htaccess_content .= "RewriteCond %{REQUEST_URI} !\\.zip(\\.part[0-9]+|\\.parts\\.json)?$ [NC]\n";
			$htaccess_content .= "RewriteRule .* - [F,L]\n";
			$htaccess_content .= "</IfModule>\n\n";
			$htaccess_content .= "<IfModule !mod_rewrite.c>\n";
			$htaccess_content .= "<FilesMatch \"\\.zip(\\.part[0-9]+|\\.parts\\.json)?$\">\n";
			$htaccess_content .= "<IfModule mod_authz_core.c>\n";
			$htaccess_content .= "    Require all granted\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
			$htaccess_content .= "    Order allow,deny\n";
			$htaccess_content .= "    Allow from all\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "</FilesMatch>\n";
			$htaccess_content .= "<FilesMatch \"^(?!.*\\.zip(\\.part[0-9]+|\\.parts\\.json)?$).+\">\n";
			$htaccess_content .= "<IfModule mod_authz_core.c>\n";
			$htaccess_content .= "    Require all denied\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
			$htaccess_content .= "    Order deny,allow\n";
			$htaccess_content .= "    Deny from all\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "</FilesMatch>\n";
			$htaccess_content .= "</IfModule>\n";

			$should_write_htaccess = true;
			if ( $wp_filesystem->exists( $htaccess ) ) {
				$existing_contents = $wp_filesystem->get_contents( $htaccess );
				if ( false === $existing_contents ) {
					$should_write_htaccess = false;
				} else {
					$is_ase_managed = ( false !== strpos( $existing_contents, '# ASE Site Backup - Storage Directory Protection' ) )
						|| ( false !== strpos( $existing_contents, '# ASE Site Backup - Directory Protection' ) );
					if ( ! $is_ase_managed ) {
						$should_write_htaccess = false;
					}
				}
			}

			if ( $should_write_htaccess ) {
				$wp_filesystem->put_contents( $htaccess, $htaccess_content, FS_CHMOD_FILE );
			}
		}
	}

	/**
	 * Get the absolute path to the public restore progress directory.
	 *
	 * @since 8.7.0
	 *
	 * @return string Absolute directory path.
	 */
	public function get_public_restore_progress_directory() {
		return WP_CONTENT_DIR . '/' . $this->public_restore_progress_dirname;
	}

	/**
	 * Get the absolute path to the public migration progress directory.
	 *
	 * @since 8.7.0
	 *
	 * @return string Absolute directory path.
	 */
	public function get_public_migration_progress_directory() {
		return WP_CONTENT_DIR . '/' . $this->public_migration_progress_dirname;
	}

	/**
	 * Ensure the public restore progress directory exists and is protected from listing.
	 *
	 * Note: We do NOT deny web access. The progress files are meant to be fetched
	 * directly by the browser while WordPress is temporarily unavailable.
	 *
	 * @since 8.7.0
	 *
	 * @return bool True if directory exists/created, false on failure.
	 */
	public function ensure_public_restore_progress_directory() {
		$dir = $this->get_public_restore_progress_directory();

		if ( is_dir( $dir ) ) {
			return true;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// Create an index.php to reduce the chance of directory listing.
		$index_php = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index_php ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
		}

		return is_dir( $dir );
	}

	/**
	 * Ensure the public migration progress directory exists and is protected from listing.
	 *
	 * Note: We do NOT deny web access. The progress files are meant to be fetched
	 * directly by the browser while WordPress is temporarily unavailable.
	 *
	 * @since 8.7.0
	 *
	 * @return bool True if directory exists/created, false on failure.
	 */
	public function ensure_public_migration_progress_directory() {
		$dir = $this->get_public_migration_progress_directory();

		if ( is_dir( $dir ) ) {
			return true;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// Create an index.php to reduce the chance of directory listing.
		$index_php = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index_php ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
		}

		return is_dir( $dir );
	}

	/**
	 * Convert a wp-content-relative path to an absolute filesystem path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Path relative to wp-content (no leading slash).
	 * @return string Absolute filesystem path.
	 */
	private function wp_content_relpath_to_abspath( $relative_path ) {
		$relative_path = ltrim( (string) $relative_path, '/' );
		return WP_CONTENT_DIR . '/' . $relative_path;
	}

	/**
	 * Get a public URL for a wp-content-relative path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Path relative to wp-content (no leading slash).
	 * @return string Public URL.
	 */
	public function wp_content_relpath_to_url( $relative_path ) {
		$relative_path = ltrim( (string) $relative_path, '/' );
		return content_url( '/' . $relative_path );
	}

	/**
	 * Write public restore progress JSON (tokenized filename) using atomic writes.
	 *
	 * This file must be safe to serve statically and must not contain sensitive data.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Path relative to wp-content (no leading slash).
	 * @param array  $data          Public progress payload.
	 * @return bool True on success, false on failure.
	 */
	public function write_public_restore_progress_file( $relative_path, $data ) {
		if ( empty( $relative_path ) || ! is_array( $data ) ) {
			return false;
		}

		// Ensure directory exists first.
		if ( false === $this->ensure_public_restore_progress_directory() ) {
			return false;
		}

		$file_path = $this->wp_content_relpath_to_abspath( $relative_path );

		return $this->atomic_write_json_file( $file_path, $data );
	}

	/**
	 * Write public migration progress JSON (tokenized filename) using atomic writes.
	 *
	 * This file must be safe to serve statically and must not contain sensitive data.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Path relative to wp-content (no leading slash).
	 * @param array  $data          Public progress payload.
	 * @return bool True on success, false on failure.
	 */
	public function write_public_migration_progress_file( $relative_path, $data ) {
		if ( empty( $relative_path ) || ! is_array( $data ) ) {
			return false;
		}

		// Ensure directory exists first.
		if ( false === $this->ensure_public_migration_progress_directory() ) {
			return false;
		}

		$file_path = $this->wp_content_relpath_to_abspath( $relative_path );

		return $this->atomic_write_json_file( $file_path, $data );
	}

	/**
	 * Delete a public restore progress JSON file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Path relative to wp-content (no leading slash).
	 * @return bool True if deleted or not found, false on failure.
	 */
	public function delete_public_restore_progress_file( $relative_path ) {
		if ( empty( $relative_path ) ) {
			return true;
		}

		$file_path = $this->wp_content_relpath_to_abspath( $relative_path );
		if ( ! file_exists( $file_path ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $file_path );
	}

	/**
	 * Delete a public migration progress JSON file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Path relative to wp-content (no leading slash).
	 * @return bool True if deleted or not found, false on failure.
	 */
	public function delete_public_migration_progress_file( $relative_path ) {
		// Implementation is identical to restore, but kept separate for clarity and future-proofing.
		return $this->delete_public_restore_progress_file( $relative_path );
	}

	/**
	 * Atomic JSON writer helper.
	 *
	 * Writes JSON to a temp file, then renames into place to avoid partial reads.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path Absolute file path.
	 * @param array  $data      Array data to encode.
	 * @return bool True on success, false on failure.
	 */
	public function atomic_write_json_file( $file_path, $data ) {
		$dir = dirname( $file_path );
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return false;
			}
		}

		$json = wp_json_encode( $data, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			return false;
		}

		$temp_file = $file_path . '.tmp.' . wp_rand();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $temp_file, 'w' );
		if ( false === $handle ) {
			return false;
		}

		if ( ! flock( $handle, LOCK_EX ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return false;
		}

		$json_len = strlen( $json );
		$written  = 0;
		while ( $written < $json_len ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$chunk = fwrite( $handle, substr( $json, $written ) );
			if ( false === $chunk || $chunk <= 0 ) {
				flock( $handle, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $temp_file );
				return false;
			}
			$written += (int) $chunk;
		}
		fflush( $handle );
		flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$renamed = rename( $temp_file, $file_path );
		if ( $renamed ) {
			clearstatcache( true, $file_path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( file_exists( $file_path ) && (int) filesize( $file_path ) === $json_len ) {
				return true;
			}
			return false;
		}

		// Clean up temp file if rename failed.
		if ( file_exists( $temp_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_file );
		}

		return false;
	}

	/**
	 * Delete restore worker lock file.
	 *
	 * Lock files are created to coordinate chunked restore workers. They should be
	 * cleaned up after restore completes/fails.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id Restore ID.
	 * @param string $backup_dir Optional. Explicit backup directory path.
	 * @return bool True on success (or if already deleted), false on failure.
	 */
	public function delete_restore_lock_file( $restore_id, $backup_dir = '' ) {
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}

		$lock_file = $backup_dir . '/restore_lock_' . sanitize_file_name( $restore_id ) . '.lock';
		if ( ! file_exists( $lock_file ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $lock_file );
	}

	/**
	 * Delete backup worker lock file.
	 *
	 * Lock files are created to coordinate chunked backup workers. They should be
	 * cleaned up after backup completes/fails.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  Backup ID.
	 * @param string $backup_dir Optional. Explicit backup directory path.
	 * @return bool True on success (or if already deleted), false on failure.
	 */
	public function delete_backup_lock_file( $backup_id, $backup_dir = '' ) {
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}

		$lock_file = $backup_dir . '/backup_lock_' . sanitize_file_name( $backup_id ) . '.lock';
		if ( ! file_exists( $lock_file ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $lock_file );
	}

	/**
	 * Get or create a unique hash for the backup directory
	 *
	 * @return string Hash string
	 */
	private function get_or_create_backup_hash() {
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );

		if ( isset( $options['site_backup']['backup_hash'] ) && ! empty( $options['site_backup']['backup_hash'] ) ) {
			return $options['site_backup']['backup_hash'];
		}

		// Generate new hash
		$hash = wp_generate_password( 12, false, false );

		// Store the hash
		if ( ! isset( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		$options['site_backup']['backup_hash'] = $hash;
		update_option( ASENHA_SLUG_U . '_extra', $options );

		return $hash;
	}

	/**
	 * Create backup directory with appropriate protection
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function create_backup_directory() {
		$backup_dir = $this->get_backup_directory();

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Create directory if it doesn't exist
		if ( ! $wp_filesystem->is_dir( $backup_dir ) ) {
			if ( ! wp_mkdir_p( $backup_dir ) ) {
				return new WP_Error( 'create_dir_failed', __( 'Failed to create backup directory.', 'admin-site-enhancements' ) );
			}
		}

		// Create protection files
		$this->create_protection_files( $backup_dir );

		return true;
	}

	/**
	 * Create protection files for the backup directory
	 *
	 * @param string $backup_dir Backup directory path.
	 */
	private function create_protection_files( $backup_dir ) {
		global $wp_filesystem;

		$server_type = $this->detect_web_server();

		// Create index.php to prevent directory listing
		$index_php = $backup_dir . '/index.php';
		if ( ! $wp_filesystem->exists( $index_php ) ) {
			$wp_filesystem->put_contents( $index_php, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}

		// Create empty index.html as additional protection
		$index_html = $backup_dir . '/.index.html';
		if ( ! $wp_filesystem->exists( $index_html ) ) {
			$wp_filesystem->put_contents( $index_html, '', FS_CHMOD_FILE );
		}

		// Create .htaccess for Apache and LiteSpeed
		if ( in_array( $server_type, array( 'apache', 'litespeed', 'unknown' ), true ) ) {
			$htaccess = $backup_dir . '/.htaccess';
			$htaccess_content  = "# ASE Site Backup - Directory Protection\n";
			$htaccess_content .= "# Allows direct downloads of *.zip and multipart artifacts while denying other requests.\n\n";
			$htaccess_content .= "<IfModule mod_rewrite.c>\n";
			$htaccess_content .= "RewriteEngine On\n";
			$htaccess_content .= "RewriteCond %{REQUEST_URI} !\\.zip(\\.part[0-9]+|\\.parts\\.json)?$ [NC]\n";
			$htaccess_content .= "RewriteRule .* - [F,L]\n";
			$htaccess_content .= "</IfModule>\n\n";
			$htaccess_content .= "<IfModule !mod_rewrite.c>\n";
			$htaccess_content .= "<FilesMatch \"\\.zip(\\.part[0-9]+|\\.parts\\.json)?$\">\n";
			$htaccess_content .= "<IfModule mod_authz_core.c>\n";
			$htaccess_content .= "    Require all granted\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
			$htaccess_content .= "    Order allow,deny\n";
			$htaccess_content .= "    Allow from all\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "</FilesMatch>\n";
			$htaccess_content .= "<FilesMatch \"^(?!.*\\.zip(\\.part[0-9]+|\\.parts\\.json)?$).+\">\n";
			$htaccess_content .= "<IfModule mod_authz_core.c>\n";
			$htaccess_content .= "    Require all denied\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
			$htaccess_content .= "    Order deny,allow\n";
			$htaccess_content .= "    Deny from all\n";
			$htaccess_content .= "</IfModule>\n";
			$htaccess_content .= "</FilesMatch>\n";
			$htaccess_content .= "</IfModule>\n";

			$should_write_htaccess = true;
			if ( $wp_filesystem->exists( $htaccess ) ) {
				$existing_contents = $wp_filesystem->get_contents( $htaccess );
				if ( false === $existing_contents ) {
					$should_write_htaccess = false;
				} else {
					$is_ase_managed = ( false !== strpos( $existing_contents, '# Deny access to backup files' ) )
						|| ( false !== strpos( $existing_contents, '# ASE Site Backup - Directory Protection' ) );
					if ( ! $is_ase_managed ) {
						$should_write_htaccess = false;
					}
				}
			}

			if ( $should_write_htaccess ) {
				$wp_filesystem->put_contents( $htaccess, $htaccess_content, FS_CHMOD_FILE );
			}
		}
	}

	/**
	 * Check if a file extension should be compressed
	 *
	 * @param string $file_path File path or filename.
	 * @return bool True if should compress, false otherwise
	 */
	public function should_compress_file( $file_path ) {
		$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
		return ! in_array( $extension, $this->no_compress_extensions, true );
	}

	/**
	 * Get the list of extensions that should not be compressed
	 *
	 * @return array Array of extensions
	 */
	public function get_no_compress_extensions() {
		return $this->no_compress_extensions;
	}

	/**
	 * Get the current Emergency Restore Script install status.
	 *
	 * This checks:
	 * 1) The stored filename in the plugin options.
	 * 2) Any matching scripts in ABSPATH (manually uploaded), validated by signature.
	 *
	 * @since 8.7.0
	 *
	 * @return array{
	 *   installed: bool,
	 *   filename: string,
	 *   url: string
	 * }
	 */
	public function get_emergency_restore_script_status() {
		$status = array(
			'installed' => false,
			'filename'  => '',
			'url'       => '',
		);

		$options  = get_option( ASENHA_SLUG_U . '_extra', array() );
		$filename = '';

		if ( isset( $options['site_backup']['restore_script_filename'] ) ) {
			$filename = sanitize_file_name( (string) $options['site_backup']['restore_script_filename'] );
		}

		if ( ! empty( $filename ) ) {
			$path = trailingslashit( ABSPATH ) . $filename;
			if ( file_exists( $path ) && $this->is_emergency_restore_script_file( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$status['installed'] = true;
				$status['filename']  = $filename;
				$status['url']       = site_url( '/' . ltrim( $filename, '/' ) );
				return $status;
			}
		}

		// Detect manually uploaded scripts in ABSPATH (best-effort).
		$candidates = array();
		if ( is_dir( ABSPATH ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			try {
				$iterator = new DirectoryIterator( ABSPATH );
				foreach ( $iterator as $item ) {
					if ( $item->isDot() || ! $item->isFile() ) {
						continue;
					}

					$base = $item->getBasename();
					if ( 1 !== preg_match( '/^emergency-restore-[A-Za-z0-9]+\.php$/', $base ) ) {
						continue;
					}

					$path = $item->getPathname();
					if ( ! $this->is_emergency_restore_script_file( $path ) ) {
						continue;
					}

					$candidates[] = array(
						'filename' => $base,
						'mtime'    => (int) $item->getMTime(),
					);
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Best-effort only.
			}
		}

		if ( ! empty( $candidates ) ) {
			usort(
				$candidates,
				function( $a, $b ) {
					return (int) $b['mtime'] - (int) $a['mtime'];
				}
			);
			$status['installed'] = true;
			$status['filename']  = (string) $candidates[0]['filename'];
			$status['url']       = site_url( '/' . ltrim( $status['filename'], '/' ) );
		}

		return $status;
	}

	/**
	 * Check whether a file in ABSPATH is an ASE Emergency Restore Script.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if signature matches, false otherwise.
	 */
	private function is_emergency_restore_script_file( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return false;
		}

		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			return false;
		}

		// Read only the first few KB to check signature.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = file_get_contents( $path, false, null, 0, 8192 );
		if ( false === $head ) {
			return false;
		}

		return ( false !== strpos( $head, 'ASE Emergency Restore Script' ) );
	}

	/**
	 * Check whether a file in ABSPATH is an ASE Migration DB Runner script.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if signature matches, false otherwise.
	 */
	private function is_migration_db_runner_script_file( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return false;
		}

		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			return false;
		}

		// Read only the first few KB to check signature.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = file_get_contents( $path, false, null, 0, 8192 );
		if ( false === $head ) {
			return false;
		}

		return ( false !== strpos( $head, 'ASE Migration DB Runner Script' ) );
	}

	/**
	 * Check whether a file in ABSPATH is an ASE Restore DB Runner script.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if signature matches, false otherwise.
	 */
	private function is_restore_db_runner_script_file( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return false;
		}

		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			return false;
		}

		// Read only the first few KB to check signature.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = file_get_contents( $path, false, null, 0, 8192 );
		if ( false === $head ) {
			return false;
		}

		return ( false !== strpos( $head, 'ASE Restore DB Runner Script' ) );
	}

	/**
	 * Check whether a file in ABSPATH is an ASE Emergency SQLite DB Runner script.
	 *
	 * @since 9.1.2
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if signature matches, false otherwise.
	 */
	private function is_emergency_sqlite_runner_script_file( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return false;
		}

		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = file_get_contents( $path, false, null, 0, 8192 );
		if ( false === $head ) {
			return false;
		}

		return ( false !== strpos( $head, 'ASE Emergency SQLite DB Runner Script' ) );
	}

	/**
	 * Install the Migration DB Runner script into ABSPATH.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename       Runner script filename (basename only).
	 * @param string $script_content Full PHP script content.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function install_migration_db_runner_script( $filename, $script_content ) {
		$filename = sanitize_file_name( (string) $filename );
		$script_content = is_string( $script_content ) ? $script_content : '';

		if ( empty( $filename ) || empty( $script_content ) ) {
			return new WP_Error( 'asenha_invalid_runner_args', __( 'Invalid migration DB runner script parameters.', 'admin-site-enhancements' ) );
		}

		// Strict filename validation to avoid overwriting arbitrary files.
		if ( 1 !== preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid migration DB runner filename.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;

		// Guard against overwriting a non-runner file.
		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_migration_db_runner_script_file( $target_path ) ) {
			return new WP_Error( 'asenha_runner_exists_not_ours', __( 'Runner script path exists but does not appear to be an ASE runner script.', 'admin-site-enhancements' ) );
		}

		if ( ! $wp_filesystem->put_contents( $target_path, $script_content, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'asenha_runner_write_failed', __( 'Failed to write migration DB runner script to the WordPress root folder.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Install the Restore DB Runner script into ABSPATH.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename       Runner script filename (basename only).
	 * @param string $script_content Full PHP script content.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function install_restore_db_runner_script( $filename, $script_content ) {
		$filename       = sanitize_file_name( (string) $filename );
		$script_content = is_string( $script_content ) ? $script_content : '';

		if ( empty( $filename ) || empty( $script_content ) ) {
			return new WP_Error( 'asenha_invalid_runner_args', __( 'Invalid restore DB runner script parameters.', 'admin-site-enhancements' ) );
		}

		// Strict filename validation to avoid overwriting arbitrary files.
		if ( 1 !== preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid restore DB runner filename.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;

		// Guard against overwriting a non-runner file.
		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_restore_db_runner_script_file( $target_path ) ) {
			return new WP_Error( 'asenha_runner_exists_not_ours', __( 'Runner script path exists but does not appear to be an ASE runner script.', 'admin-site-enhancements' ) );
		}

		if ( ! $wp_filesystem->put_contents( $target_path, $script_content, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'asenha_runner_write_failed', __( 'Failed to write restore DB runner script to the WordPress root folder.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Uninstall the Migration DB Runner script from ABSPATH.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Runner script filename (basename only).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function uninstall_migration_db_runner_script( $filename ) {
		$filename = sanitize_file_name( (string) $filename );
		if ( empty( $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid migration DB runner filename.', 'admin-site-enhancements' ) );
		}

		// Strict filename validation to avoid deleting arbitrary files.
		if ( 1 !== preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid migration DB runner filename.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;

		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_migration_db_runner_script_file( $target_path ) ) {
			return new WP_Error( 'asenha_runner_not_ours', __( 'The specified file does not appear to be an ASE migration DB runner script.', 'admin-site-enhancements' ) );
		}

		if ( $wp_filesystem->exists( $target_path ) ) {
			$deleted = $wp_filesystem->delete( $target_path, false, 'f' );
			if ( ! $deleted ) {
				return new WP_Error( 'asenha_runner_delete_failed', __( 'Failed to remove migration DB runner script from the WordPress root folder.', 'admin-site-enhancements' ) );
			}
		}

		return true;
	}

	/**
	 * Uninstall the Restore DB Runner script from ABSPATH.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Runner script filename (basename only).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function uninstall_restore_db_runner_script( $filename ) {
		$filename = sanitize_file_name( (string) $filename );
		if ( empty( $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid restore DB runner filename.', 'admin-site-enhancements' ) );
		}

		// Strict filename validation to avoid deleting arbitrary files.
		if ( 1 !== preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid restore DB runner filename.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;

		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_restore_db_runner_script_file( $target_path ) ) {
			return new WP_Error( 'asenha_runner_not_ours', __( 'The specified file does not appear to be an ASE restore DB runner script.', 'admin-site-enhancements' ) );
		}

		if ( $wp_filesystem->exists( $target_path ) ) {
			$deleted = $wp_filesystem->delete( $target_path, false, 'f' );
			if ( ! $deleted ) {
				return new WP_Error( 'asenha_runner_delete_failed', __( 'Failed to remove restore DB runner script from the WordPress root folder.', 'admin-site-enhancements' ) );
			}
		}

		return true;
	}

	/**
	 * Install the Emergency SQLite DB Runner script into ABSPATH.
	 *
	 * @since 9.1.2
	 *
	 * @param string $filename       Runner script filename (basename only).
	 * @param string $script_content Full PHP script content.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function install_emergency_sqlite_runner_script( $filename, $script_content ) {
		$filename       = (string) $filename;
		$script_content = is_string( $script_content ) ? $script_content : '';

		if ( empty( $filename ) || empty( $script_content ) ) {
			return new WP_Error( 'asenha_invalid_runner_args', __( 'Invalid emergency SQLite runner script parameters.', 'admin-site-enhancements' ) );
		}

		if ( 1 !== preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid emergency SQLite runner filename.', 'admin-site-enhancements' ) );
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;

		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_emergency_sqlite_runner_script_file( $target_path ) ) {
			return new WP_Error( 'asenha_runner_exists_not_ours', __( 'Runner script path exists but does not appear to be an ASE runner script.', 'admin-site-enhancements' ) );
		}

		if ( ! $wp_filesystem->put_contents( $target_path, $script_content, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'asenha_runner_write_failed', __( 'Failed to write emergency SQLite runner script to the WordPress root folder.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Uninstall the Emergency SQLite DB Runner script from ABSPATH.
	 *
	 * @since 9.1.2
	 *
	 * @param string $filename Runner script filename (basename only).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function uninstall_emergency_sqlite_runner_script( $filename ) {
		$filename = (string) $filename;
		if ( empty( $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid emergency SQLite runner filename.', 'admin-site-enhancements' ) );
		}

		if ( 1 !== preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename ) ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid emergency SQLite runner filename.', 'admin-site-enhancements' ) );
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error( 'asenha_filesystem_unavailable', __( 'Filesystem is not available.', 'admin-site-enhancements' ) );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;

		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_emergency_sqlite_runner_script_file( $target_path ) ) {
			return new WP_Error( 'asenha_runner_not_ours', __( 'The specified file does not appear to be an ASE emergency SQLite runner script.', 'admin-site-enhancements' ) );
		}

		if ( $wp_filesystem->exists( $target_path ) ) {
			$deleted = $wp_filesystem->delete( $target_path, false, 'f' );
			if ( ! $deleted ) {
				return new WP_Error( 'asenha_runner_delete_failed', __( 'Failed to remove emergency SQLite runner script from the WordPress root folder.', 'admin-site-enhancements' ) );
			}
		}

		return true;
	}

	/**
	 * Scan WordPress root (ABSPATH) for ASE DB runner scripts.
	 *
	 * Non-recursive. Only filenames matching the migration/restore runner patterns
	 * with a matching file-head signature are returned.
	 *
	 * @since 9.1.1
	 *
	 * @return array<int, array{filename:string,abs_path:string,mtime:int,type:string}>
	 */
	public function scan_abspath_db_runner_scripts() {
		$wp_root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		if ( empty( $wp_root ) || ! is_dir( $wp_root ) ) {
			return array();
		}

		$nodes = array();

		try {
			$iterator = new DirectoryIterator( $wp_root );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() || ! $entry->isFile() ) {
					continue;
				}

				$filename = $entry->getFilename();
				$type     = '';

				if ( 1 === preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
					if ( ! $this->is_migration_db_runner_script_file( $entry->getPathname() ) ) {
						continue;
					}
					$type = 'migration';
				} elseif ( 1 === preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
					if ( ! $this->is_restore_db_runner_script_file( $entry->getPathname() ) ) {
						continue;
					}
					$type = 'restore';
				} elseif ( 1 === preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename ) ) {
					if ( ! $this->is_emergency_sqlite_runner_script_file( $entry->getPathname() ) ) {
						continue;
					}
					$type = 'restore';
				} else {
					continue;
				}

				$nodes[] = array(
					'filename' => $filename,
					'abs_path' => $entry->getPathname(),
					'mtime'    => (int) $entry->getMTime(),
					'type'     => $type,
				);
			}
		} catch ( Exception $e ) {
			return array();
		}

		return $nodes;
	}

	/**
	 * Get leftover DB runner scripts recorded for the admin notice and delayed deletion.
	 *
	 * @since 9.1.1
	 *
	 * @return array<string, array{first_seen:int,mtime:int,delete_after:int,type:string}>
	 */
	public function get_leftover_db_runner_scripts() {
		$stored = get_option( self::LEFTOVER_DB_RUNNERS_OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored['files'] ) || ! is_array( $stored['files'] ) ) {
			return array();
		}

		$out = array();
		foreach ( $stored['files'] as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
				continue;
			}
			$out[ $filename ] = array(
				'first_seen'   => isset( $meta['first_seen'] ) ? (int) $meta['first_seen'] : 0,
				'mtime'        => isset( $meta['mtime'] ) ? (int) $meta['mtime'] : 0,
				'delete_after' => isset( $meta['delete_after'] ) ? (int) $meta['delete_after'] : 0,
				'type'         => ( isset( $meta['type'] ) && 'restore' === $meta['type'] ) ? 'restore' : 'migration',
			);
		}

		return $out;
	}

	/**
	 * Scan ABSPATH for leftover DB runner scripts, warn via option, and delete after grace.
	 *
	 * In-progress runners (recent mtime or referenced by a non-stale running state) are skipped.
	 *
	 * @since 9.1.1
	 *
	 * @param array $args {
	 *     Optional. Sweep behaviour.
	 *
	 *     @type bool $force_scan Skip the 5-minute scan throttle.
	 *     @type bool $delete_now Delete confirmed leftovers immediately instead of waiting for grace.
	 * }
	 * @return array{scanned:int,leftover:int,deleted:int,skipped_active:int}
	 */
	public function sweep_leftover_db_runner_scripts( $args = array() ) {
		$args       = is_array( $args ) ? $args : array();
		$force_scan = ! empty( $args['force_scan'] );
		$delete_now = ! empty( $args['delete_now'] );

		$result = array(
			'scanned'         => 0,
			'leftover'        => 0,
			'deleted'         => 0,
			'skipped_active'  => 0,
		);

		if ( ! $force_scan && ! $delete_now && false !== get_transient( self::LEFTOVER_DB_RUNNERS_SCAN_TRANSIENT ) ) {
			$result['leftover'] = count( $this->get_leftover_db_runner_scripts() );
			return $result;
		}

		$scanned = $this->scan_abspath_db_runner_scripts();
		$result['scanned'] = count( $scanned );

		if ( ! $force_scan && ! $delete_now ) {
			set_transient( self::LEFTOVER_DB_RUNNERS_SCAN_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );
		}

		$now            = time();
		$recent_cutoff  = $now - HOUR_IN_SECONDS;
		$stored         = $this->get_leftover_db_runner_scripts();
		$active_names   = array();

		if ( ! empty( $scanned ) ) {
			$active_names = $this->get_active_db_runner_filenames();
		}

		$confirmed = array();
		foreach ( $scanned as $node ) {
			$filename = isset( $node['filename'] ) ? (string) $node['filename'] : '';
			if ( '' === $filename ) {
				continue;
			}

			$mtime = isset( $node['mtime'] ) ? (int) $node['mtime'] : 0;
			$type  = ( isset( $node['type'] ) && 'restore' === $node['type'] ) ? 'restore' : 'migration';

			if ( $mtime >= $recent_cutoff || isset( $active_names[ $filename ] ) ) {
				++$result['skipped_active'];
				continue;
			}

			$previous = isset( $stored[ $filename ] ) && is_array( $stored[ $filename ] ) ? $stored[ $filename ] : array();
			$first_seen = isset( $previous['first_seen'] ) ? (int) $previous['first_seen'] : 0;
			$delete_after = isset( $previous['delete_after'] ) ? (int) $previous['delete_after'] : 0;

			if ( $first_seen <= 0 ) {
				$first_seen = $now;
				$this->log_leftover_db_runner_event(
					$type,
					'warning',
					__( 'Found leftover database import runner script in the WordPress root directory.', 'admin-site-enhancements' ),
					array(
						'filename'     => $filename,
						'delete_after' => $now + DAY_IN_SECONDS,
					)
				);
			}
			if ( $delete_after <= 0 ) {
				$delete_after = $first_seen + DAY_IN_SECONDS;
			}

			$confirmed[ $filename ] = array(
				'first_seen'   => $first_seen,
				'mtime'        => $mtime,
				'delete_after' => $delete_after,
				'type'         => $type,
			);
		}

		$result['leftover'] = count( $confirmed );

		$to_delete = array();
		foreach ( $confirmed as $filename => $meta ) {
			if ( $delete_now || ( isset( $meta['delete_after'] ) && (int) $meta['delete_after'] <= $now ) ) {
				$to_delete[ $filename ] = $meta;
			}
		}

		foreach ( $to_delete as $filename => $meta ) {
			$uninstalled = $this->uninstall_db_runner_script_by_filename( $filename, false );
			if ( is_wp_error( $uninstalled ) ) {
				continue;
			}

			unset( $confirmed[ $filename ] );
			++$result['deleted'];

			$type = ( isset( $meta['type'] ) && 'restore' === $meta['type'] ) ? 'restore' : 'migration';
			$this->log_leftover_db_runner_event(
				$type,
				'info',
				__( 'Deleted leftover database import runner script from the WordPress root directory.', 'admin-site-enhancements' ),
				array(
					'filename' => $filename,
				)
			);
		}

		if ( $confirmed != $stored ) {
			$this->persist_leftover_db_runner_scripts( $confirmed );
		}
		$result['leftover'] = count( $confirmed );

		return $result;
	}

	/**
	 * Uninstall a migration or restore DB runner script by filename.
	 *
	 * @since 9.1.1
	 *
	 * @param string $filename        Runner basename.
	 * @param bool   $forget_leftover Whether to drop the filename from the leftover option. Default true.
	 * @return true|WP_Error True on success (or already absent), WP_Error on failure.
	 */
	public function uninstall_db_runner_script_by_filename( $filename, $forget_leftover = true ) {
		$filename = (string) $filename;
		if ( '' === $filename ) {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid DB runner filename.', 'admin-site-enhancements' ) );
		}

		if ( 1 === preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			$result = $this->uninstall_migration_db_runner_script( $filename );
		} elseif ( 1 === preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			$result = $this->uninstall_restore_db_runner_script( $filename );
		} elseif ( 1 === preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename ) ) {
			$result = $this->uninstall_emergency_sqlite_runner_script( $filename );
		} else {
			return new WP_Error( 'asenha_invalid_runner_filename', __( 'Invalid DB runner filename.', 'admin-site-enhancements' ) );
		}

		if ( ! is_wp_error( $result ) && $forget_leftover ) {
			$this->forget_leftover_db_runner_script( $filename );
		}

		return $result;
	}

	/**
	 * Remove a filename from the leftover DB runners option.
	 *
	 * @since 9.1.1
	 *
	 * @param string $filename Runner basename.
	 * @return void
	 */
	private function forget_leftover_db_runner_script( $filename ) {
		$filename = (string) $filename;
		$stored   = $this->get_leftover_db_runner_scripts();
		if ( isset( $stored[ $filename ] ) ) {
			unset( $stored[ $filename ] );
			$this->persist_leftover_db_runner_scripts( $stored );
		}
	}

	/**
	 * Persist leftover DB runner metadata.
	 *
	 * @since 9.1.1
	 *
	 * @param array $files Map of filename => metadata.
	 * @return void
	 */
	private function persist_leftover_db_runner_scripts( $files ) {
		if ( empty( $files ) || ! is_array( $files ) ) {
			delete_option( self::LEFTOVER_DB_RUNNERS_OPTION );
			return;
		}

		update_option(
			self::LEFTOVER_DB_RUNNERS_OPTION,
			array(
				'files' => $files,
			),
			false
		);
	}

	/**
	 * Collect runner filenames referenced by in-progress restore/migration state files.
	 *
	 * A job is treated as active when its status is not final and last_update is within 6 hours.
	 *
	 * @since 9.1.1
	 *
	 * @return array<string, true> Map of runner basename => true.
	 */
	private function get_active_db_runner_filenames() {
		$active     = array();
		$now        = time();
		$stale_after = $now - ( 6 * HOUR_IN_SECONDS );
		$backup_dirs = $this->get_candidate_backup_directories_for_runner_sweep();

		foreach ( $backup_dirs as $dir ) {
			$dir = (string) $dir;
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}

			$state_files = glob( $dir . '/restore_state_*.json' );
			if ( ! is_array( $state_files ) ) {
				$state_files = array();
				try {
					$iterator = new DirectoryIterator( $dir );
					foreach ( $iterator as $entry ) {
						if ( $entry->isDot() || ! $entry->isFile() ) {
							continue;
						}
						$name = $entry->getFilename();
						if ( 0 !== strpos( $name, 'restore_state_' ) || '.json' !== substr( $name, -5 ) ) {
							continue;
						}
						$state_files[] = $entry->getPathname();
					}
				} catch ( Exception $e ) {
					$state_files = array();
				}
			}

			foreach ( $state_files as $state_file ) {
				if ( ! is_string( $state_file ) || ! file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$content = file_get_contents( $state_file );
				if ( false === $content || '' === $content ) {
					continue;
				}

				$state = json_decode( (string) $content, true );
				if ( ! is_array( $state ) ) {
					continue;
				}

				$filename = '';
				if ( ! empty( $state['db_runner_filename'] ) && is_string( $state['db_runner_filename'] ) ) {
					$filename = (string) $state['db_runner_filename'];
				} elseif ( ! empty( $state['sqlite_runner_filename'] ) && is_string( $state['sqlite_runner_filename'] ) ) {
					$filename = (string) $state['sqlite_runner_filename'];
				}
				if ( '' === $filename ) {
					continue;
				}
				if (
					1 !== preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename )
					&& 1 !== preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename )
					&& 1 !== preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename )
				) {
					continue;
				}

				$status   = isset( $state['status'] ) ? (string) $state['status'] : '';
				$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
				if ( $is_final ) {
					continue;
				}

				$last_update = isset( $state['last_update'] ) ? (int) $state['last_update'] : 0;
				if ( $last_update <= 0 ) {
					$file_mtime = filemtime( $state_file );
					$last_update = ( false !== $file_mtime ) ? (int) $file_mtime : 0;
				}

				if ( $last_update < $stale_after ) {
					continue;
				}

				$active[ $filename ] = true;
			}
		}

		return $active;
	}

	/**
	 * Candidate backup directories that may contain restore_state_*.json files.
	 *
	 * @since 9.1.1
	 *
	 * @return array<int, string>
	 */
	private function get_candidate_backup_directories_for_runner_sweep() {
		$backup_dirs = array();
		$backup_dir  = $this->get_backup_directory();
		if ( ! empty( $backup_dir ) && is_dir( $backup_dir ) ) {
			$backup_dirs[] = $backup_dir;
		}

		$mapping_file = WP_CONTENT_DIR . '/asenha-restore-dirs.json';
		if ( file_exists( $mapping_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$content = file_get_contents( $mapping_file );
			if ( false !== $content && '' !== $content ) {
				$mappings = json_decode( (string) $content, true );
				if ( is_array( $mappings ) ) {
					$backup_dir_prefix = $this->get_backup_dir_prefix();
					$base_real         = realpath( WP_CONTENT_DIR );
					$base_real         = ( false !== $base_real ) ? rtrim( str_replace( '\\', '/', $base_real ), '/' ) : '';

					foreach ( $mappings as $data ) {
						if ( ! is_array( $data ) || empty( $data['backup_dir'] ) || ! is_string( $data['backup_dir'] ) ) {
							continue;
						}
						$mapped_dir = (string) $data['backup_dir'];
						if ( ! is_dir( $mapped_dir ) ) {
							continue;
						}
						$dir_real = realpath( $mapped_dir );
						if ( false === $dir_real || '' === $base_real ) {
							continue;
						}
						$dir_real = rtrim( str_replace( '\\', '/', $dir_real ), '/' );
						if ( 0 !== strpos( $dir_real, $base_real . '/' ) ) {
							continue;
						}
						if ( 0 !== strpos( basename( $dir_real ), $backup_dir_prefix ) ) {
							continue;
						}
						$backup_dirs[] = $dir_real;
					}
				}
			}
		}

		$pattern = WP_CONTENT_DIR . '/' . $this->get_backup_dir_prefix() . '*';
		$dirs    = glob( $pattern, GLOB_ONLYDIR );
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
		}
		foreach ( $dirs as $dir ) {
			if ( is_string( $dir ) && is_dir( $dir ) ) {
				$backup_dirs[] = $dir;
			}
		}

		return array_values( array_unique( array_filter( $backup_dirs ) ) );
	}

	/**
	 * Write a leftover-runner event to the backup logs table.
	 *
	 * @since 9.1.1
	 *
	 * @param string $operation restore|migration.
	 * @param string $status    Log status.
	 * @param string $message   Log message.
	 * @param array  $details   Extra details.
	 * @return void
	 */
	private function log_leftover_db_runner_event( $operation, $status, $message, $details = array() ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$logger = new ASENHA_Site_Backup_Logger();
		if ( ! $logger->table_exists() ) {
			return;
		}

		$operation = ( 'restore' === $operation ) ? 'restore' : 'migration';
		$logger->log( $operation, $status, $message, is_array( $details ) ? $details : array() );
	}

	/**
	 * Get the public URL for a Restore DB Runner script in ABSPATH.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Runner filename.
	 * @return string URL (best-effort).
	 */
	public function get_restore_db_runner_url( $filename ) {
		$filename = sanitize_file_name( (string) $filename );
		if ( empty( $filename ) ) {
			return '';
		}

		$candidates = $this->get_db_runner_url_candidates( $filename );
		if ( empty( $candidates ) ) {
			return '';
		}

		return (string) $candidates[0];
	}

	/**
	 * Get the public URL for a Migration DB Runner script in ABSPATH.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Runner filename.
	 * @return string URL (best-effort).
	 */
	public function get_migration_db_runner_url( $filename ) {
		return $this->normalize_migration_db_runner_url( $filename );
	}

	/**
	 * Normalize migration DB runner URL against known local URL candidates.
	 *
	 * This prefers the current request host when available (useful on hosts where
	 * site_url()/home_url() can temporarily point elsewhere during migration).
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename   Runner filename.
	 * @param string $runner_url Existing runner URL (optional).
	 * @return string Normalized absolute URL, or empty string on failure.
	 */
	public function normalize_migration_db_runner_url( $filename, $runner_url = '' ) {
		$filename = sanitize_file_name( (string) $filename );
		if ( empty( $filename ) ) {
			return '';
		}

		$candidates = $this->get_db_runner_url_candidates( $filename );
		if ( empty( $candidates ) ) {
			return '';
		}

		$runner_url = esc_url_raw( (string) $runner_url );
		if ( empty( $runner_url ) ) {
			return (string) $candidates[0];
		}

		$current_host = $this->get_current_request_host_for_runner_url();
		if ( '' !== $current_host ) {
			foreach ( $candidates as $candidate ) {
				$candidate_host = strtolower( (string) wp_parse_url( $candidate, PHP_URL_HOST ) );
				if ( '' !== $candidate_host && $candidate_host === $current_host ) {
					return (string) $candidate;
				}
			}
		}

		if ( in_array( $runner_url, $candidates, true ) ) {
			return $runner_url;
		}

		return (string) $candidates[0];
	}

	/**
	 * Build candidate absolute URLs for an ABSPATH DB runner file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Runner filename.
	 * @return array Candidate absolute URLs.
	 */
	private function get_db_runner_url_candidates( $filename ) {
		$filename = sanitize_file_name( (string) $filename );
		if ( empty( $filename ) ) {
			return array();
		}

		$path       = '/' . ltrim( $filename, '/' );
		$candidates = array();
		$host       = $this->get_current_request_host_for_runner_url();
		$scheme     = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https' : 'http';

		if ( '' !== $host ) {
			$candidates[] = $scheme . '://' . $host . $path;
		}

		$candidates[] = site_url( $path );
		$candidates[] = home_url( $path );

		if ( function_exists( 'network_home_url' ) ) {
			$candidates[] = network_home_url( $path );
		}

		$valid_candidates = array();
		foreach ( $candidates as $candidate ) {
			$candidate = esc_url_raw( (string) $candidate );
			if ( empty( $candidate ) ) {
				continue;
			}
			$host_part = (string) wp_parse_url( $candidate, PHP_URL_HOST );
			if ( '' === $host_part ) {
				continue;
			}
			if ( ! in_array( $candidate, $valid_candidates, true ) ) {
				$valid_candidates[] = $candidate;
			}
		}

		return $valid_candidates;
	}

	/**
	 * Get the current request host (preserving a non-default port) for runner URL building.
	 *
	 * @since 8.7.0
	 *
	 * @return string Hostname, optionally with port, or empty string.
	 */
	private function get_current_request_host_for_runner_url() {
		$host = '';
		if ( isset( $_SERVER['HTTP_HOST'] ) ) {
			$host = sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) );
		} elseif ( isset( $_SERVER['SERVER_NAME'] ) ) {
			$host = sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_NAME'] ) );
		}

		$host = strtolower( trim( (string) $host ) );
		if ( '' === $host ) {
			return '';
		}

		$port_pos = strpos( $host, ':' );
		if ( false !== $port_pos ) {
			$port     = (int) substr( $host, $port_pos + 1 );
			$hostname = substr( $host, 0, $port_pos );
			if ( $port > 0 && ! in_array( $port, array( 80, 443 ), true ) ) {
				return sanitize_text_field( $hostname . ':' . $port );
			}
			$host = $hostname;
		}

		return sanitize_text_field( (string) $host );
	}

	/**
	 * Determine whether a non-blocking loopback response is usable.
	 *
	 * @since 8.7.0
	 *
	 * @param array|WP_Error $response HTTP API response.
	 * @return bool True when the request is accepted/successful.
	 */
	private function is_async_loopback_response_success( $response ) {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code <= 0 ) {
			// Non-blocking requests can return without a status code on some hosts.
			return true;
		}

		return ( $code >= 200 && $code < 400 );
	}

	/**
	 * Get sanitized diagnostics from the most recent backup worker spawn attempt.
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,mixed>
	 */
	public function get_last_backup_spawn_diagnostics() {
		return is_array( $this->last_backup_spawn_diagnostics ) ? $this->last_backup_spawn_diagnostics : array();
	}

	/**
	 * Build a non-sensitive identity for a loopback URL.
	 *
	 * Query arguments intentionally are not included because they contain worker
	 * tokens/nonces.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Absolute URL.
	 * @return string URL identity without query string or fragment.
	 */
	private function get_loopback_url_identity( $url ) {
		$parsed = wp_parse_url( (string) $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}

		$scheme = isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : 'http';
		$host   = strtolower( (string) $parsed['host'] );
		$port   = isset( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '';
		$path   = isset( $parsed['path'] ) ? (string) $parsed['path'] : '';

		return esc_url_raw( $scheme . '://' . $host . $port . $path );
	}

	/**
	 * Build a sanitized hint from a failed loopback response body.
	 *
	 * @since 8.7.0
	 *
	 * @param array|WP_Error $response HTTP API response.
	 * @return array<string,string>
	 */
	private function get_backup_spawn_response_hint( $response ) {
		if ( is_wp_error( $response ) ) {
			return array();
		}

		$body = wp_remote_retrieve_body( $response );
		$body = is_string( $body ) ? trim( $body ) : '';
		if ( '' === $body ) {
			return array(
				'response_source' => 'empty_body',
				'response_hint'   => 'empty_body',
			);
		}

		$snippet = substr( $body, 0, 1024 );
		$decoded = json_decode( $snippet, true );
		if ( is_array( $decoded ) ) {
			$code    = isset( $decoded['code'] ) ? sanitize_key( (string) $decoded['code'] ) : '';
			$message = isset( $decoded['message'] ) ? sanitize_text_field( (string) $decoded['message'] ) : '';

			$hint = '' !== $code ? $code : 'json_error';
			$hint = substr( $hint, 0, 80 );

			$result = array(
				'response_source' => 'json',
				'response_hint'   => $hint,
			);

			if ( '' !== $message ) {
				$result['response_message'] = substr( $message, 0, 160 );
			}

			return $result;
		}

		$lower = strtolower( $snippet );
		if ( false !== strpos( $lower, 'microsoft-iis' ) || false !== strpos( $lower, 'iis' ) ) {
			return array(
				'response_source' => 'html',
				'response_hint'   => 'iis_forbidden',
			);
		}

		if ( false !== strpos( $lower, '<html' ) || false !== strpos( $lower, '<!doctype' ) ) {
			return array(
				'response_source' => 'html',
				'response_hint'   => 'html_forbidden',
			);
		}

		return array(
			'response_source' => 'text',
			'response_hint'   => 'non_json_body',
		);
	}

	/**
	 * Build a sanitized diagnostic entry for one loopback attempt.
	 *
	 * @since 8.7.0
	 *
	 * @param string         $url      Loopback URL.
	 * @param array|WP_Error $response HTTP API response.
	 * @param string         $mode         Attempt mode.
	 * @param int            $round        Attempt round.
	 * @param string         $route_family Route family.
	 * @return array<string,mixed>
	 */
	private function build_backup_spawn_attempt_diagnostic( $url, $response, $mode, $round, $route_family = '' ) {
		$entry = array(
			'mode'         => sanitize_key( (string) $mode ),
			'round'        => max( 0, (int) $round ),
			'route_family' => sanitize_key( (string) $route_family ),
			'candidate'    => $this->get_loopback_url_identity( $url ),
		);

		if ( is_wp_error( $response ) ) {
			$entry['result']        = 'wp_error';
			$entry['error_code']    = sanitize_key( (string) $response->get_error_code() );
			$entry['error_message'] = sanitize_text_field( (string) $response->get_error_message() );
			return $entry;
		}

		$code               = (int) wp_remote_retrieve_response_code( $response );
		$entry['result']    = ( $code >= 200 && $code < 400 ) ? 'accepted' : ( ( $code <= 0 ) ? 'no_http_status' : 'http_error' );
		$entry['http_code'] = $code;

		if ( $code >= 400 ) {
			$response_hint = $this->get_backup_spawn_response_hint( $response );
			if ( ! empty( $response_hint ) ) {
				$entry = array_merge( $entry, $response_hint );
			}
		}

		return $entry;
	}

	/**
	 * Summarize sanitized backup spawn diagnostics for display/logging.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $diagnostics Diagnostics payload.
	 * @return string
	 */
	private function summarize_backup_spawn_diagnostics( $diagnostics ) {
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();
		$attempts    = isset( $diagnostics['attempts'] ) && is_array( $diagnostics['attempts'] ) ? $diagnostics['attempts'] : array();
		$last        = ! empty( $attempts ) ? end( $attempts ) : array();
		if ( ! is_array( $last ) ) {
			return '';
		}

		$result = isset( $last['result'] ) ? sanitize_key( (string) $last['result'] ) : '';
		$route_family = isset( $last['route_family'] ) ? sanitize_key( (string) $last['route_family'] ) : '';
		if ( 'http_error' === $result && isset( $last['http_code'] ) ) {
			$response_hint = isset( $last['response_hint'] ) ? sanitize_key( (string) $last['response_hint'] ) : '';
			$hint_suffix   = '';
			if ( '' !== $response_hint ) {
				$hint_suffix = ' ' . sprintf(
					/* translators: %s: Sanitized response hint. */
					__( 'Response hint: %s.', 'admin-site-enhancements' ),
					$response_hint
				);
			}

			if ( 'rest_api' === $route_family ) {
				return sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Last REST loopback HTTP status: %d.', 'admin-site-enhancements' ),
					(int) $last['http_code']
				) . $hint_suffix;
			}

			if ( 'admin_ajax' === $route_family ) {
				return sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Last admin-ajax loopback HTTP status: %d.', 'admin-site-enhancements' ),
					(int) $last['http_code']
				) . $hint_suffix;
			}

			return sprintf(
				/* translators: %d: HTTP status code. */
				__( 'Last loopback HTTP status: %d.', 'admin-site-enhancements' ),
				(int) $last['http_code']
			) . $hint_suffix;
		}

		if ( 'wp_error' === $result ) {
			$error_message = isset( $last['error_message'] ) ? sanitize_text_field( (string) $last['error_message'] ) : '';
			if ( '' !== $error_message ) {
				return sprintf(
					/* translators: %s: HTTP API error message. */
					__( 'Last loopback connection error: %s', 'admin-site-enhancements' ),
					$error_message
				);
			}

			return __( 'Last loopback attempt returned a connection error.', 'admin-site-enhancements' );
		}

		if ( 'no_http_status' === $result ) {
			return __( 'Last loopback attempt returned no HTTP status; this is common for non-blocking requests, but the worker marker was not observed.', 'admin-site-enhancements' );
		}

		if ( ! empty( $diagnostics['handshake_attempted'] ) && empty( $diagnostics['worker_seen_after_handshake'] ) ) {
			return __( 'A blocking loopback handshake was attempted, but the worker marker was not observed.', 'admin-site-enhancements' );
		}

		return '';
	}

	/**
	 * Store most recent backup spawn diagnostics in memory.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $diagnostics Diagnostics payload.
	 * @return void
	 */
	private function set_last_backup_spawn_diagnostics( $diagnostics ) {
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();
		$diagnostics['summary']    = $this->summarize_backup_spawn_diagnostics( $diagnostics );
		$diagnostics['updated_at'] = time();

		$this->last_backup_spawn_diagnostics = $diagnostics;
	}

	/**
	 * Sanitize a backup filename (basename only) without mutating dot segments.
	 *
	 * We intentionally do NOT use sanitize_file_name() here because WordPress can
	 * rewrite intermediate dot segments (e.g. `.parts` in `*.zip.parts.json`),
	 * which breaks multipart file lookups and suffix validation.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Raw filename.
	 * @return string Sanitized basename or empty string on invalid input.
	 */
	public function sanitize_backup_filename_basename( $filename ) {
		$filename = sanitize_text_field( (string) $filename );
		$filename = wp_basename( $filename );
		$filename = (string) $filename;

		if ( '' === $filename ) {
			return '';
		}

		// Disallow traversal-like sequences even after basename normalization.
		if ( false !== strpos( $filename, '..' ) ) {
			return '';
		}

		// Strict allowlist.
		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $filename ) ) {
			return '';
		}

		return $filename;
	}

	/**
	 * Host slug used at the start of ASE backup basenames (matches generate_backup_filename()).
	 *
	 * @since 8.7.0
	 *
	 * @return string Non-empty slug (falls back to `wordpress` when host is missing).
	 */
	public function get_site_slug_for_backup_filename() {
		$site_url  = get_site_url();
		$host      = wp_parse_url( $site_url, PHP_URL_HOST );
		$site_name = sanitize_file_name( (string) $host );
		if ( empty( $site_name ) ) {
			$site_name = 'wordpress';
		}
		return $site_name;
	}

	/**
	 * Normalize a WordPress site/home URL to a scheme-agnostic identity key (host + port + path).
	 *
	 * Used to compare manifest `site_url` / `home_url` to the current installation without
	 * false negatives when only http vs https differs.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Full URL.
	 * @return string Identity key or empty string when not parseable.
	 */
	public function get_wordpress_url_identity_key( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}
		$key = strtolower( (string) $parsed['host'] );
		if ( ! empty( $parsed['port'] ) ) {
			$key .= ':' . (int) $parsed['port'];
		}
		$path = isset( $parsed['path'] ) ? trim( (string) $parsed['path'], '/' ) : '';
		if ( '' !== $path ) {
			$key .= '/' . $path;
		}
		return $key;
	}

	/**
	 * Whether a backup basename is allowed for Restore-tab imports (upload / URL transfer).
	 *
	 * Basename must start with `{get_site_slug_for_backup_filename()}_`. Migration flows that
	 * intentionally import foreign sites use the `imported_` prefix and are not subject to this check.
	 *
	 * @since 8.7.0
	 *
	 * @param string $basename Sanitized backup basename (zip or multipart meta).
	 * @return bool
	 */
	public function restore_backup_basename_matches_current_site( $basename ) {
		$basename = $this->sanitize_backup_filename_basename( (string) $basename );
		if ( '' === $basename ) {
			return false;
		}
		$slug   = $this->get_site_slug_for_backup_filename();
		$prefix = $slug . '_';
		return 0 === strpos( $basename, $prefix );
	}

	/**
	 * Ensure backup manifest site/home URLs match this WordPress installation.
	 *
	 * Cross-site restores belong on the Migration tab.
	 *
	 * @since 8.7.0
	 *
	 * @param array $manifest Decoded manifest.json array.
	 * @return true|WP_Error True when valid; WP_Error when the backup is for another site or manifest is unusable.
	 */
	public function validate_backup_manifest_matches_current_site( $manifest ) {
		if ( ! is_array( $manifest ) ) {
			return new WP_Error(
				'asenha_invalid_manifest',
				__( 'Invalid backup: could not read manifest.', 'admin-site-enhancements' )
			);
		}

		$cur_site = $this->get_wordpress_url_identity_key( get_site_url() );
		$cur_home = $this->get_wordpress_url_identity_key( get_home_url() );

		$man_site = isset( $manifest['site_url'] ) ? $this->get_wordpress_url_identity_key( (string) $manifest['site_url'] ) : '';
		$man_home = isset( $manifest['home_url'] ) ? $this->get_wordpress_url_identity_key( (string) $manifest['home_url'] ) : '';

		if ( '' === $man_site && '' === $man_home ) {
			return new WP_Error(
				'asenha_manifest_missing_site',
				__( 'Invalid backup: manifest is missing site information for this installation.', 'admin-site-enhancements' )
			);
		}

		if ( '' !== $man_site && $man_site !== $cur_site ) {
			return new WP_Error(
				'asenha_foreign_backup',
				__( 'This backup was created for a different site. Use the Migration tab to import it, or restore it only on the site that created it.', 'admin-site-enhancements' )
			);
		}

		if ( '' !== $man_home && $man_home !== $cur_home ) {
			return new WP_Error(
				'asenha_foreign_backup',
				__( 'This backup was created for a different site. Use the Migration tab to import it, or restore it only on the site that created it.', 'admin-site-enhancements' )
			);
		}

		return true;
	}

	/**
	 * Generate a unique backup filename
	 *
	 * @param string $type   Backup type (full, database, files).
	 * @param string $method Backup method (baseline, incremental).
	 * @return string Unique filename
	 */
	public function generate_backup_filename( $type = 'full', $method = 'baseline' ) {
		$site_name = $this->get_site_slug_for_backup_filename();

		$type   = sanitize_key( (string) $type );
		$method = sanitize_key( (string) $method );
		if ( ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			$type = 'full';
		}
		if ( ! in_array( $method, array( 'baseline', 'incremental' ), true ) ) {
			$method = 'baseline';
		}

		// Backwards-compatible filename parsing: keep `_full_` / `_files_` segments.
		// For incrementals, append `_inc` within the type segment, e.g. `full_inc`.
		$type_segment = $type;
		if ( 'incremental' === $method && in_array( $type, array( 'full', 'files' ), true ) ) {
			$type_segment = $type . '_inc';
		}

		$date = gmdate( 'Y-m-d_H-i-s' );
		$random = wp_generate_password( 8, false, false );

		return sprintf( '%s_%s_%s_%s.zip', $site_name, $type_segment, $date, $random );
	}

	/**
	 * Get backup type from filename
	 *
	 * Parses the backup filename to determine the backup type.
	 * Filename format: {site_name}_{type}_{date}_{random}.zip
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename The backup filename.
	 * @return array Array with 'type' (raw), 'label' (display), and 'is_incremental' (bool).
	 */
	public function get_backup_type_from_filename( $filename ) {
		$type = 'unknown';
		$is_incremental = false;
		$filename = (string) $filename;

		// Incremental markers (type segment includes `_inc`).
		if ( strpos( $filename, '_full_inc_' ) !== false ) {
			$type = 'full';
			$is_incremental = true;
		} elseif ( strpos( $filename, '_files_inc_' ) !== false ) {
			$type = 'files';
			$is_incremental = true;
		} elseif ( strpos( $filename, '_database_inc_' ) !== false ) {
			$type = 'database';
			$is_incremental = true;
		} elseif ( strpos( $filename, '_full_' ) !== false ) {
			$type = 'full';
		} elseif ( strpos( $filename, '_database_' ) !== false ) {
			$type = 'database';
		} elseif ( strpos( $filename, '_files_' ) !== false ) {
			$type = 'files';
		} elseif ( 0 === strpos( $filename, 'transfer_' ) ) {
			$type = 'migration';
		}

		return array(
			'type'           => $type,
			'label'          => $this->get_backup_type_label( $type ),
			'is_incremental' => (bool) $is_incremental,
		);
	}

	/**
	 * Get internationalized label for a backup type.
	 *
	 * @since 8.7.0
	 *
	 * @param string $type The backup type (full, database, files, migration).
	 * @return string The internationalized label.
	 */
	public function get_backup_type_label( $type ) {
		$labels = array(
			'full'      => __( 'Full', 'admin-site-enhancements' ),
			'database'  => __( 'Database', 'admin-site-enhancements' ),
			'files'     => __( 'Files', 'admin-site-enhancements' ),
			'migration' => __( 'Migration', 'admin-site-enhancements' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : __( 'Unknown', 'admin-site-enhancements' );
	}

	/**
	 * Normalize a backup method.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_method Backup method.
	 * @return string
	 */
	public function normalize_backup_method( $backup_method ) {
		$backup_method = sanitize_key( (string) $backup_method );

		if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
			return 'baseline';
		}

		return $backup_method;
	}

	/**
	 * Get the display label used in backup operation logs.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_type   Backup type.
	 * @param string $backup_method Backup method.
	 * @return string
	 */
	public function get_backup_log_type_label( $backup_type, $backup_method = 'baseline' ) {
		$backup_type   = sanitize_key( (string) $backup_type );
		$backup_method = $this->normalize_backup_method( $backup_method );

		if ( 'incremental' !== $backup_method ) {
			return $this->get_backup_type_label( $backup_type );
		}

		if ( in_array( $backup_type, array( 'full', 'files' ), true ) ) {
			return __( 'Incremental', 'admin-site-enhancements' );
		}

		return $this->get_backup_type_label( $backup_type );
	}

	/**
	 * Build the compact completion log message and summary details.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_type    Backup type.
	 * @param string $backup_method  Backup method.
	 * @param int    $archive_size   Final archive size in bytes.
	 * @param array  $completed_stats Completed stats payload.
	 * @return array<string,mixed>
	 */
	public function get_backup_completion_log_data( $backup_type, $backup_method, $archive_size, $completed_stats = array() ) {
		$backup_type    = sanitize_key( (string) $backup_type );
		$backup_method  = $this->normalize_backup_method( $backup_method );
		$archive_size   = max( 0, (int) $archive_size );
		$completed_stats = is_array( $completed_stats ) ? $completed_stats : array();
		$stats_parts    = array();
		$details        = array();

		if ( in_array( $backup_type, array( 'full', 'database' ), true ) && ! empty( $completed_stats['database'] ) && is_array( $completed_stats['database'] ) ) {
			$table_count = isset( $completed_stats['database']['table_count'] ) ? (int) $completed_stats['database']['table_count'] : 0;
			$row_count   = isset( $completed_stats['database']['row_count'] ) ? (int) $completed_stats['database']['row_count'] : 0;
			$db_size     = isset( $completed_stats['database']['sql_file_size'] ) && $completed_stats['database']['sql_file_size'] > 0
				? (int) $completed_stats['database']['sql_file_size']
				: ( isset( $completed_stats['database']['db_size'] ) ? (int) $completed_stats['database']['db_size'] : 0 );

			if ( $table_count > 0 ) {
				$stats_parts[] = sprintf(
					/* translators: %1$s: table count, %2$s: row count, %3$s: exported SQL size (e.g., 5.3 MB) */
					__( '%1$s tables with %2$s rows (%3$s)', 'admin-site-enhancements' ),
					number_format_i18n( $table_count ),
					number_format_i18n( $row_count ),
					size_format( $db_size, 1 )
				);
			}

			$details['db_table_count'] = $table_count;
			$details['db_row_count']   = $row_count;
		}

		if ( in_array( $backup_type, array( 'full', 'files' ), true ) && ! empty( $completed_stats['files'] ) && is_array( $completed_stats['files'] ) ) {
			$total_files = isset( $completed_stats['files']['total_files'] ) ? (int) $completed_stats['files']['total_files'] : 0;
			$files_size  = isset( $completed_stats['files']['files_size'] ) ? (int) $completed_stats['files']['files_size'] : 0;

			if ( 'incremental' !== $backup_method && $total_files > 0 ) {
				$stats_parts[] = sprintf(
					/* translators: %1$s: file count, %2$s: files size (e.g., 128.45 MB) */
					__( '%1$s files (%2$s)', 'admin-site-enhancements' ),
					number_format_i18n( $total_files ),
					size_format( $files_size, 2 )
				);
			}

			$details['total_files'] = $total_files;
			$details['files_size']  = $files_size;

			if ( 'incremental' === $backup_method ) {
				$delta_stats = isset( $completed_stats['files']['delta_stats'] ) && is_array( $completed_stats['files']['delta_stats'] )
					? $completed_stats['files']['delta_stats']
					: array();

				$changed_files = isset( $delta_stats['changed_files'] ) ? (int) $delta_stats['changed_files'] : 0;
				$changed_bytes = isset( $delta_stats['changed_bytes'] ) ? (int) $delta_stats['changed_bytes'] : 0;
				$deleted_files = isset( $delta_stats['deleted_files'] ) ? (int) $delta_stats['deleted_files'] : 0;
				$deleted_bytes = isset( $delta_stats['deleted_bytes'] ) ? (int) $delta_stats['deleted_bytes'] : 0;

				$stats_parts[] = sprintf(
					/* translators: %1$s: changed file count, %2$s: changed files size, %3$s: deleted file count, %4$s: deleted files size */
					__( '%1$s changed files (%2$s), %3$s deleted files (%4$s)', 'admin-site-enhancements' ),
					number_format_i18n( $changed_files ),
					size_format( $changed_bytes, 2 ),
					number_format_i18n( $deleted_files ),
					size_format( $deleted_bytes, 2 )
				);

				$details['delta_stats'] = array(
					'changed_files' => $changed_files,
					'changed_bytes' => $changed_bytes,
					'deleted_files' => $deleted_files,
					'deleted_bytes' => $deleted_bytes,
				);
			}
		}

		$log_message = sprintf(
			/* translators: %1$s: backup type label, %2$s: archive size */
			__( '%1$s backup completed (%2$s)', 'admin-site-enhancements' ),
			$this->get_backup_log_type_label( $backup_type, $backup_method ),
			$this->format_bytes( $archive_size )
		);

		if ( ! empty( $stats_parts ) ) {
			$log_message .= ' | ' . implode( '. ', $stats_parts ) . '.';
		}

		return array(
			'message' => $log_message,
			'details' => $details,
		);
	}

	/**
	 * Get required WordPress single-site core table keys.
	 *
	 * Keys use manifest format (prefix removed), e.g. "posts".
	 *
	 * @since 8.7.0
	 *
	 * @return string[] Required core table keys.
	 */
	public function get_wordpress_single_site_core_table_keys() {
		return array(
			'commentmeta',
			'comments',
			'links',
			'options',
			'postmeta',
			'posts',
			'termmeta',
			'terms',
			'term_relationships',
			'term_taxonomy',
			'usermeta',
			'users',
		);
	}

	/**
	 * Get normalized database table keys exported in a backup manifest.
	 *
	 * Uses manifest `db_table_rows` keys as source of truth.
	 *
	 * @since 8.7.0
	 *
	 * @param array $manifest Package manifest array.
	 * @return string[] Normalized table keys.
	 */
	public function get_manifest_database_table_keys( $manifest ) {
		if ( ! is_array( $manifest ) ) {
			return array();
		}

		$table_rows = isset( $manifest['db_table_rows'] ) && is_array( $manifest['db_table_rows'] )
			? $manifest['db_table_rows']
			: array();

		if ( empty( $table_rows ) ) {
			return array();
		}

		$db_prefix = isset( $manifest['db_prefix'] ) ? strtolower( sanitize_text_field( (string) $manifest['db_prefix'] ) ) : '';
		$keys      = array();

		foreach ( array_keys( $table_rows ) as $table_key ) {
			$candidates = $this->get_manifest_table_key_candidates( (string) $table_key, $db_prefix );
			foreach ( $candidates as $candidate ) {
				$keys[ $candidate ] = true;
			}
		}

		return array_keys( $keys );
	}

	/**
	 * Get missing required single-site core tables from a backup manifest.
	 *
	 * @since 8.7.0
	 *
	 * @param array $manifest Package manifest array.
	 * @return string[] Missing core table keys.
	 */
	public function get_missing_wordpress_core_tables_from_manifest( $manifest ) {
		$required_tables = $this->get_wordpress_single_site_core_table_keys();
		$available_tables = $this->get_manifest_database_table_keys( $manifest );
		$available_set    = array_fill_keys( $available_tables, true );
		$missing          = array();

		foreach ( $required_tables as $required_table ) {
			$required_table = sanitize_key( (string) $required_table );
			if ( '' === $required_table ) {
				continue;
			}
			if ( empty( $available_set[ $required_table ] ) ) {
				$missing[] = $required_table;
			}
		}

		return array_values( array_unique( $missing ) );
	}

	/**
	 * Build normalized candidate keys for a manifest table key.
	 *
	 * @since 8.7.0
	 *
	 * @param string $table_key Manifest table key.
	 * @param string $db_prefix Manifest database prefix.
	 * @return string[] Candidate keys.
	 */
	private function get_manifest_table_key_candidates( $table_key, $db_prefix ) {
		$table_key = strtolower( sanitize_text_field( (string) $table_key ) );
		$db_prefix = strtolower( sanitize_text_field( (string) $db_prefix ) );

		if ( '' === $table_key ) {
			return array();
		}

		$candidates = array(
			$table_key => true,
		);

		// Handle manifests that store full table names with the WordPress prefix.
		if ( '' !== $db_prefix && 0 === strpos( $table_key, $db_prefix ) ) {
			$stripped = sanitize_key( (string) substr( $table_key, strlen( $db_prefix ) ) );
			if ( '' !== $stripped ) {
				$candidates[ $stripped ] = true;
			}
		}

		// Handle multisite blog-ID fragments (e.g. "3_posts" => "posts").
		foreach ( array_keys( $candidates ) as $candidate ) {
			if ( preg_match( '/^\d+_(.+)$/', $candidate, $matches ) ) {
				$tail = sanitize_key( (string) $matches[1] );
				if ( '' !== $tail ) {
					$candidates[ $tail ] = true;
				}
			}
		}

		return array_keys( $candidates );
	}

	/**
	 * Compute a stable template scope hash for incremental backup chaining.
	 *
	 * This captures the effective scope definition (type + pattern + selection lists),
	 * so we can detect template edits and prevent attaching an incremental to an
	 * incompatible baseline.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_type Backup type (full|files|database).
	 * @param string $pattern     Template pattern (exclude|include).
	 * @param array  $included_tables Included table keys (short names).
	 * @param array  $included_wp_content_paths Included wp-content relative paths.
	 * @param array  $excluded_tables Excluded table keys (short names).
	 * @param array  $excluded_wp_content_paths Excluded wp-content relative paths.
	 * @return string Stable hash (hex) or empty string on invalid inputs.
	 */
	public function compute_template_scope_hash( $backup_type, $pattern, $included_tables, $included_wp_content_paths, $excluded_tables, $excluded_wp_content_paths ) {
		$backup_type = sanitize_key( (string) $backup_type );
		$pattern     = sanitize_key( (string) $pattern );

		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			return '';
		}
		if ( ! in_array( $pattern, array( 'exclude', 'include' ), true ) ) {
			$pattern = 'exclude';
		}

		$norm_list = static function ( $items ) {
			$out = array();
			foreach ( (array) $items as $v ) {
				$v = sanitize_text_field( (string) $v );
				if ( '' !== $v ) {
					$out[] = $v;
				}
			}
			$out = array_values( array_unique( $out ) );
			sort( $out, SORT_STRING );
			return $out;
		};

		$payload = array(
			'v'          => 1,
			'backup_type'=> $backup_type,
			'pattern'    => $pattern,
			'included_tables'         => $norm_list( $included_tables ),
			'included_wp_content_paths' => $norm_list( $included_wp_content_paths ),
			'excluded_tables'         => $norm_list( $excluded_tables ),
			'excluded_wp_content_paths' => $norm_list( $excluded_wp_content_paths ),
		);

		$json = wp_json_encode( $payload );
		if ( false === $json || '' === $json ) {
			return '';
		}

		return hash( 'sha256', $json );
	}

	/**
	 * Get normalized label for a remote location type slug.
	 *
	 * @since 8.7.0
	 *
	 * @param string $type Remote location type slug (e.g. sftp, wp_site).
	 * @return string Normalized display label.
	 */
	public function get_remote_location_type_label( $type ) {
		$type = sanitize_key( (string) $type );

		switch ( $type ) {
			case 'sftp':
				return 'SFTP';
			case 'webdav':
				return 'WebDAV';
			case 'wp_site':
				return __( 'WP Site', 'admin-site-enhancements' );
			case 'google_drive':
				return __( 'Google Drive', 'admin-site-enhancements' );
			case 'dropbox':
				return __( 'Dropbox', 'admin-site-enhancements' );
			case 's3':
				return __( 'Amazon S3', 'admin-site-enhancements' );
			case 's3_compatible':
				return __( 'S3-compatible storage', 'admin-site-enhancements' );
		}

		// Fallback: best-effort normalization for unknown types.
		$label = trim( (string) str_replace( '_', ' ', $type ) );
		$label = preg_replace( '/\s+/', ' ', (string) $label );
		$label = trim( (string) $label );

		if ( '' === $label ) {
			return __( 'Remote location', 'admin-site-enhancements' );
		}

		return ucwords( $label );
	}

	/**
	 * Format a remote location label.
	 *
	 * Output format: "{TypeLabel} - {TitleOrUntitled}"
	 *
	 * @since 8.7.0
	 *
	 * @param string $type  Remote location type slug.
	 * @param string $title Remote location title.
	 * @return string Formatted remote location label.
	 */
	public function format_remote_location_label( $type, $title ) {
		$type_label = $this->get_remote_location_type_label( $type );
		$title      = sanitize_text_field( (string) $title );

		if ( '' === $title ) {
			$title = __( 'Untitled', 'admin-site-enhancements' );
		}

		return $type_label . ' - ' . $title;
	}

	/**
	 * Get backup source from filename
	 *
	 * Determines if a backup was imported (uploaded via Migration tab)
	 * or created locally (via Backup tab).
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename The backup filename.
	 * @return string 'imported' if filename starts with 'imported_', 'local' otherwise.
	 */
	public function get_backup_source_from_filename( $filename ) {
		if ( 0 === strpos( $filename, 'imported_' ) ) {
			return 'imported';
		}
		return 'local';
	}

	/**
	 * Convert bytes to human readable format
	 *
	 * @param int $bytes Number of bytes.
	 * @param int $precision Decimal precision.
	 * @return string Human readable size
	 */
	public function format_bytes( $bytes, $precision = 2 ) {
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );

		$bytes = max( $bytes, 0 );
		$pow = floor( ( $bytes ? log( $bytes ) : 0 ) / log( 1024 ) );
		$pow = min( $pow, count( $units ) - 1 );

		$bytes /= pow( 1024, $pow );

		return round( $bytes, $precision ) . ' ' . $units[ $pow ];
	}

	/**
	 * Parse a size string to bytes
	 *
	 * @param string $size Size string (e.g., '128M', '1G').
	 * @return int Size in bytes
	 */
	public function parse_size_to_bytes( $size ) {
		$size = trim( $size );
		$last = strtolower( $size[ strlen( $size ) - 1 ] );
		$size = (int) $size;

		switch ( $last ) {
			case 'g':
				$size *= 1024;
				// Fall through.
			case 'm':
				$size *= 1024;
				// Fall through.
			case 'k':
				$size *= 1024;
		}

		return $size;
	}

	/**
	 * Get maximum upload size
	 *
	 * @return int Maximum upload size in bytes
	 */
	public function get_max_upload_size() {
		$upload_max = $this->parse_size_to_bytes( ini_get( 'upload_max_filesize' ) );
		$post_max = $this->parse_size_to_bytes( ini_get( 'post_max_size' ) );

		return min( $upload_max, $post_max );
	}

	/**
	 * Check if the backup directory is writable
	 *
	 * @return bool True if writable
	 */
	public function is_backup_directory_writable() {
		$backup_dir = $this->get_backup_directory();

		if ( ! file_exists( $backup_dir ) ) {
			return wp_is_writable( dirname( $backup_dir ) );
		}

		return wp_is_writable( $backup_dir );
	}

	/**
	 * Get total size of backup directory
	 *
	 * @return int Size in bytes
	 */
	public function get_backup_directory_size() {
		$backup_dir = $this->get_backup_directory();

		if ( ! is_dir( $backup_dir ) ) {
			return 0;
		}

		$size = 0;
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $backup_dir, RecursiveDirectoryIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			$size += $file->getSize();
		}

		return $size;
	}

	/**
	 * Get list of backup files
	 *
	 * @return array Array of backup file info
	 */
	public function get_backup_files() {
		$backup_dir = $this->get_backup_directory();

		if ( ! is_dir( $backup_dir ) ) {
			return array();
		}

		$files = array();
		$iterator = new DirectoryIterator( $backup_dir );

		foreach ( $iterator as $file ) {
			if ( $file->isDot() || $file->isDir() ) {
				continue;
			}

			$filename = $file->getFilename();

			$is_zip   = ( 'zip' === strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) ) );
			$meta_suffix = '.parts.json';
			$is_meta     = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );

			// Only include backup archives (single ZIP) and multipart metadata files.
			if ( ! $is_zip && ! $is_meta ) {
				continue;
			}

			// Get backup type from filename
			$backup_type = $this->get_backup_type_from_filename( $filename );

			// Get backup source (local or imported)
			$backup_source = $this->get_backup_source_from_filename( $filename );

			$is_multipart         = false;
			$multipart_parts      = array();
			$multipart_parts_count = 0;
			$multipart_part_bytes = 0;
			$total_bytes          = (int) $file->getSize();
			$chain_meta           = array();

			if ( $is_meta ) {
				// Multipart backups are represented by a small metadata JSON file that references part files.
				$is_multipart = true;
				$total_bytes  = 0;

				if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta_path = $file->getPathname();
					$meta      = $multipart->read_meta_file( $meta_path );
					if ( is_array( $meta ) ) {
						$total_bytes          = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
						$multipart_part_bytes = isset( $meta['part_bytes'] ) ? (int) $meta['part_bytes'] : 0;
						$multipart_parts      = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();
						$multipart_parts_count = is_array( $multipart_parts ) ? count( $multipart_parts ) : 0;

						// Best-effort: chain metadata (when present in the meta file).
						if ( isset( $meta['backup_method'] ) ) {
							$chain_meta['backup_method'] = sanitize_key( (string) $meta['backup_method'] );
						}
						if ( isset( $meta['base_filename'] ) ) {
							$chain_meta['base_filename'] = $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] );
						}
						if ( isset( $meta['parent_filename'] ) ) {
							$chain_meta['parent_filename'] = $this->sanitize_backup_filename_basename( (string) $meta['parent_filename'] );
						}
						if ( isset( $meta['sequence'] ) ) {
							$chain_meta['sequence'] = max( 0, (int) $meta['sequence'] );
						}
						if ( isset( $meta['chain_id'] ) ) {
							$chain_meta['chain_id'] = sanitize_text_field( (string) $meta['chain_id'] );
						}
						if ( isset( $meta['template_scope_hash'] ) ) {
							$chain_meta['template_scope_hash'] = sanitize_text_field( (string) $meta['template_scope_hash'] );
						}
						if ( isset( $meta['backup_id'] ) ) {
							$chain_meta['backup_id'] = sanitize_text_field( (string) $meta['backup_id'] );
						}
						if ( isset( $meta['policy_id'] ) ) {
							$chain_meta['policy_id'] = sanitize_text_field( (string) $meta['policy_id'] );
						}
						if ( isset( $meta['policy_title'] ) ) {
							$chain_meta['policy_title'] = sanitize_text_field( (string) $meta['policy_title'] );
						}
					}
				}

				// If parsing failed, fall back to showing the meta file size to avoid zero/blank UI.
				if ( $total_bytes <= 0 ) {
					$total_bytes = (int) $file->getSize();
				}
			}

			$files[] = array(
				'filename'       => $filename,
				'path'           => $file->getPathname(),
				'size'           => $total_bytes,
				'size_human'     => $this->format_bytes( $total_bytes ),
				'modified'       => $file->getMTime(),
				'modified_human' => wp_date(
					get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
					$file->getMTime()
				),
				'type'           => $backup_type['type'],
				'type_label'     => $backup_type['label'],
				'source'         => $backup_source,
				'is_multipart'   => $is_multipart,
				'multipart_parts_count' => $multipart_parts_count,
				'multipart_part_bytes'  => $multipart_part_bytes,
				// Note: callers should treat this as best-effort and avoid outputting absolute paths.
				'multipart_parts' => $multipart_parts,
			);
			if ( ! empty( $chain_meta ) ) {
				$files[ count( $files ) - 1 ] = array_merge( $files[ count( $files ) - 1 ], $chain_meta );
			}
		}

		// Sort by modified time, newest first
		usort( $files, function( $a, $b ) {
			return $b['modified'] - $a['modified'];
		} );

		return $files;
	}

	/**
	 * Delete old backups based on retention settings
	 *
	 * @param int $keep Number of backups to keep.
	 * @return int Number of backups deleted
	 */
	public function cleanup_old_backups( $keep = 5 ) {
		$files = $this->get_backup_files();

		if ( count( $files ) <= $keep ) {
			return 0;
		}

		$deleted = 0;
		$to_delete = array_slice( $files, $keep );

		foreach ( $to_delete as $file ) {
			if ( wp_delete_file( $file['path'] ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Spawn an asynchronous backup request via non-blocking loopback.
	 *
	 * Non-blocking POST allows the start-backup AJAX handler to return while a separate
	 * PHP request runs the worker. When backups remain on "Initializing backup", check
	 * server access logs for admin-ajax.php?action=asenha_process_backup_async: HTTP 403
	 * indicates auth rejection; absent requests suggest loopback never reached WordPress.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id   The unique backup ID.
	 * @param string $backup_type The backup type (full, database, files).
	 * @return true|WP_Error True if request was sent, WP_Error on immediate failure.
	 */
	public function spawn_backup_request_detailed( $backup_id, $backup_type ) {
		$backup_id   = (string) $backup_id;
		$backup_type = sanitize_key( (string) $backup_type );
		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			$backup_type = 'full';
		}
		$this->set_last_backup_spawn_diagnostics( array() );

		$request_params = array(
			'action'        => 'asenha_process_backup_async',
			'backup_id'     => $backup_id,
			'backup_type'   => $backup_type,
			'nonce'         => wp_create_nonce( 'asenha_async_backup_' . $backup_id ),
			'worker_token'  => $this->generate_backup_worker_token( $backup_id ),
		);
		$request_headers = array(
			'X-ASE-Backup-ID'           => $backup_id,
			'X-ASE-Backup-Type'         => $backup_type,
			'X-ASE-Backup-Worker-Token' => $request_params['worker_token'],
		);

		$attempt_urls = $this->get_admin_ajax_url_candidates(
			array(
				'action' => 'asenha_process_backup_async',
			)
		);
		if ( empty( $attempt_urls ) ) {
			return new WP_Error(
				'asenha_async_backup_spawn_no_url',
				__( 'Could not build a loopback URL for the backup worker.', 'admin-site-enhancements' )
			);
		}

		$query_fallback_urls = $this->get_admin_ajax_url_candidates( $request_params );
		$rest_attempt_urls   = $this->get_backup_worker_rest_url_candidates();

		$args = array(
			// Allow TLS/DNS/connect on slow hosts (mirrors migration loopback pattern).
			'timeout'   => 2,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'headers'   => $request_headers,
			'body'      => $request_params,
		);
		$query_fallback_args = $args;
		unset( $query_fallback_args['body'] );

		$last_wp_error         = null;
		$use_startup_handshake = $this->should_use_backup_startup_handshake( $backup_id );
		$cron_or_cli           = ( function_exists( 'asenha_site_backup_is_cron_or_cli_context' ) && asenha_site_backup_is_cron_or_cli_context() );
		$diagnostics           = array(
			'backup_id'                   => sanitize_text_field( $backup_id ),
			'backup_type'                 => $backup_type,
			'attempts'                    => array(),
			'handshake_attempted'         => false,
			'worker_seen_after_handshake' => false,
		);
		$strategies             = array(
			array(
				'urls'           => $attempt_urls,
				'args'           => $args,
				'mode'           => 'post_body',
				'handshake_mode' => 'post_body_handshake',
				'route_family'   => 'admin_ajax',
			),
			array(
				'urls'           => $query_fallback_urls,
				'args'           => $query_fallback_args,
				'mode'           => 'query_fallback',
				'handshake_mode' => 'query_fallback_handshake',
				'route_family'   => 'admin_ajax',
			),
			array(
				'urls'           => $rest_attempt_urls,
				'args'           => $args,
				'mode'           => 'rest_post_body',
				'handshake_mode' => 'rest_post_body_handshake',
				'route_family'   => 'rest_api',
			),
		);

		if ( $cron_or_cli ) {
			$fast_url     = '';
			$route_family = 'admin_ajax';
			if ( ! empty( $attempt_urls ) ) {
				$fast_url = (string) reset( $attempt_urls );
			} elseif ( ! empty( $rest_attempt_urls ) ) {
				$fast_url     = (string) reset( $rest_attempt_urls );
				$route_family = 'rest_api';
			}

			if ( '' === $fast_url ) {
				return new WP_Error(
					'asenha_async_backup_spawn_no_url',
					__( 'Could not build a loopback URL for the backup worker.', 'admin-site-enhancements' )
				);
			}

			$response = wp_remote_post( $fast_url, $args );
			$diagnostics['attempts'][] = $this->build_backup_spawn_attempt_diagnostic( $fast_url, $response, 'cron_fire_and_forget', 1, $route_family );
			$diagnostics['handshake_attempted'] = false;
			$this->set_last_backup_spawn_diagnostics( $diagnostics );

			if ( is_wp_error( $response ) ) {
				$this->log_backup_spawn_warning( $backup_id, $backup_type, $response->get_error_message() );
			}

			// Cron/CLI must not wait on the worker. Watchdog respawns if the worker never starts.
			return true;
		}

		foreach ( $strategies as $strategy_index => $strategy ) {
			$strategy_urls  = isset( $strategy['urls'] ) && is_array( $strategy['urls'] ) ? $strategy['urls'] : array();
			$strategy_args  = isset( $strategy['args'] ) && is_array( $strategy['args'] ) ? $strategy['args'] : array();
			$mode           = isset( $strategy['mode'] ) ? sanitize_key( (string) $strategy['mode'] ) : 'nonblocking';
			$handshake_mode = isset( $strategy['handshake_mode'] ) ? sanitize_key( (string) $strategy['handshake_mode'] ) : 'blocking_handshake';
			$route_family   = isset( $strategy['route_family'] ) ? sanitize_key( (string) $strategy['route_family'] ) : '';

			if ( empty( $strategy_urls ) ) {
				continue;
			}

			for ( $round = 0; $round < 2; $round++ ) {
				foreach ( $strategy_urls as $url ) {
					$response = wp_remote_post( $url, $strategy_args );
					$diagnostics['attempts'][] = $this->build_backup_spawn_attempt_diagnostic( $url, $response, $mode, $round + 1, $route_family );
					$this->set_last_backup_spawn_diagnostics( $diagnostics );

					if ( is_wp_error( $response ) ) {
						$last_wp_error = $response;
						usleep( 200000 );
						continue;
					}

					$response_code = (int) wp_remote_retrieve_response_code( $response );
					if ( $response_code >= 400 ) {
						$last_wp_error = new WP_Error(
							'asenha_async_backup_spawn_http_error',
							sprintf(
								/* translators: %d: HTTP status code */
								__( 'The backup worker loopback request returned HTTP %d.', 'admin-site-enhancements' ),
								$response_code
							)
						);
						usleep( 200000 );
						continue;
					}

					if ( $this->is_async_loopback_response_success( $response ) ) {
						if ( ! $use_startup_handshake ) {
							return true;
						}

						if ( $this->maybe_confirm_backup_worker_started( $backup_id ) ) {
							$diagnostics['worker_seen_after_handshake'] = true;
							$this->set_last_backup_spawn_diagnostics( $diagnostics );
							return true;
						}

						$diagnostics['handshake_attempted'] = true;
						$handshake_response = $this->spawn_backup_worker_handshake_request( $url, $strategy_args );
						$diagnostics['attempts'][] = $this->build_backup_spawn_attempt_diagnostic( $url, $handshake_response, $handshake_mode, $round + 1, $route_family );
						$diagnostics['worker_seen_after_handshake'] = $this->maybe_confirm_backup_worker_started( $backup_id );
						$this->set_last_backup_spawn_diagnostics( $diagnostics );

						if ( $diagnostics['worker_seen_after_handshake'] ) {
							return true;
						}

						break 2;
					}
				}

				if ( 0 === $round ) {
					usleep( 500000 );
				}
			}

			if ( 0 === $strategy_index && $this->maybe_confirm_backup_worker_started( $backup_id ) ) {
				$diagnostics['worker_seen_after_handshake'] = true;
				$this->set_last_backup_spawn_diagnostics( $diagnostics );
				return true;
			}
		}

		if ( $last_wp_error instanceof WP_Error ) {
			$this->log_backup_spawn_warning( $backup_id, $backup_type, $last_wp_error->get_error_message() );
			return $last_wp_error;
		}

		$error = new WP_Error(
			'asenha_async_backup_spawn_failed',
			__( 'The backup worker loopback request failed.', 'admin-site-enhancements' )
		);
		$this->log_backup_spawn_warning( $backup_id, $backup_type, $error->get_error_message() );

		return $error;
	}

	/**
	 * Spawn an asynchronous backup request via non-blocking loopback.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id   The unique backup ID.
	 * @param string $backup_type The backup type (full, database, files).
	 * @return bool True if request was sent, false on failure.
	 */
	public function spawn_backup_request( $backup_id, $backup_type ) {
		$response = $this->spawn_backup_request_detailed( $backup_id, $backup_type );
		return ! is_wp_error( $response );
	}

	/**
	 * Determine whether startup handshaking should be used for a backup spawn.
	 *
	 * Continuation requests (archive chunks, multipart splitting, remote sending)
	 * should stay fire-and-forget; only the initial starting/initializing handoff
	 * needs confirmation and the blocking IIS fallback.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @return bool True when this is the initial worker handoff.
	 */
	private function should_use_backup_startup_handshake( $backup_id ) {
		if ( function_exists( 'asenha_site_backup_is_cron_or_cli_context' ) && asenha_site_backup_is_cron_or_cli_context() ) {
			return false;
		}

		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id ) {
			return false;
		}

		$state = $this->find_backup_state_file( $backup_id );
		if ( false === $state ) {
			$state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			return false;
		}

		$status         = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		$current_step   = isset( $state['current_step'] ) ? sanitize_key( (string) $state['current_step'] ) : '';
		$worker_seen_at = isset( $state['worker_seen_at'] ) ? (int) $state['worker_seen_at'] : 0;

		return ( 'starting' === $status && 'initializing' === $current_step && $worker_seen_at <= 0 );
	}

	/**
	 * Re-read backup state briefly to confirm the async worker reached WordPress.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @param int    $grace_microseconds Optional wait before re-reading worker state.
	 * @return bool True when the worker marker or a later state transition is observed.
	 */
	public function maybe_confirm_backup_worker_started( $backup_id, $grace_microseconds = 400000 ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id ) {
			return false;
		}

		$grace_microseconds = max( 0, (int) $grace_microseconds );
		if ( $grace_microseconds > 0 ) {
			usleep( $grace_microseconds );
		}

		$state = $this->find_backup_state_file( $backup_id );
		if ( false === $state ) {
			$state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			return false;
		}

		if ( ! empty( $state['worker_seen_at'] ) ) {
			return true;
		}

		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		$step   = isset( $state['current_step'] ) ? sanitize_key( (string) $state['current_step'] ) : '';

		return ( 'starting' !== $status || 'initializing' !== $step );
	}

	/**
	 * Try one short blocking loopback request as a handshake fallback.
	 *
	 * Some IIS/FastCGI setups accept non-blocking loopbacks but abort before
	 * WordPress reaches the AJAX handler. A short blocking request gives those
	 * hosts enough time to bootstrap and write `worker_seen_at`; the worker uses
	 * ignore_user_abort() so it can continue if this client times out.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url  Loopback URL.
	 * @param array  $args Original HTTP API args.
	 * @return array|WP_Error HTTP API response.
	 */
	private function spawn_backup_worker_handshake_request( $url, $args ) {
		$args = is_array( $args ) ? $args : array();

		$args['blocking'] = true;
		$args['timeout']  = 3;

		return wp_remote_post( $url, $args );
	}

	/**
	 * Log a sanitized backup spawn warning when logging is available.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param string $backup_type  Backup type.
	 * @param string $message      Warning message.
	 * @return void
	 */
	private function log_backup_spawn_warning( $backup_id, $backup_type, $message ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$diagnostics = $this->get_last_backup_spawn_diagnostics();
		$logger      = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			'warning',
			sanitize_text_field( (string) $message ),
			array(
				'backup_id' => sanitize_text_field( (string) $backup_id ),
				'type'      => sanitize_key( (string) $backup_type ),
				'summary'   => isset( $diagnostics['summary'] ) ? sanitize_text_field( (string) $diagnostics['summary'] ) : '',
				'attempts'  => isset( $diagnostics['attempts'] ) && is_array( $diagnostics['attempts'] ) ? count( $diagnostics['attempts'] ) : 0,
			)
		);
	}

	/**
	 * Spawn an asynchronous restore request via non-blocking loopback.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id          The unique restore ID.
	 * @param string $filename            The backup filename to restore.
	 * @param array  $components          Components to restore.
	 * @param bool   $create_backup_first Whether to create backup before restore.
	 * @return bool True if request was sent, false on failure.
	 */
	public function spawn_restore_request( $restore_id, $filename, $components ) {
		$url = add_query_arg(
			array(
				'action'     => 'asenha_process_restore_async',
				'restore_id' => $restore_id,
				'filename'   => $filename,
				'components' => implode( ',', $components ),
				'nonce'      => wp_create_nonce( 'asenha_async_restore_' . $restore_id ),
			),
			admin_url( 'admin-ajax.php' )
		);

		$args = array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		$response = wp_remote_post( $url, $args );

		return ! is_wp_error( $response );
	}

	/**
	 * Generate a migration-bound HMAC token.
	 *
	 * Unlike wp_create_nonce() / wp_verify_nonce() which are tied to the current
	 * user_id and session token, this token is bound only to the migration_id and
	 * a server-side secret (wp_salt). This ensures loopback workers can verify
	 * the token regardless of user authentication context, which is critical
	 * because long-running transfers can outlast session/cookie validity.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id Migration ID (UUID).
	 * @return string HMAC token string.
	 */
	public function generate_migration_worker_token( $migration_id ) {
		return hash_hmac( 'sha256', 'asenha_migration_worker|' . (string) $migration_id, wp_salt( 'nonce' ) );
	}

	/**
	 * Verify a migration-bound HMAC token.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id Migration ID (UUID).
	 * @param string $token        Token to verify.
	 * @return bool True if the token is valid.
	 */
	public function verify_migration_worker_token( $migration_id, $token ) {
		$expected = $this->generate_migration_worker_token( $migration_id );
		return hash_equals( $expected, (string) $token );
	}

	/**
	 * Register a shutdown handler that persists redacted migration fatals to restore state.
	 *
	 * @since 8.9.1
	 *
	 * @param string $migration_id Migration ID (UUID).
	 * @param string $backup_dir   Optional mapped backup directory.
	 * @return void
	 */
	public function register_migration_fatal_recorder( $migration_id, $backup_dir = '' ) {
		$migration_id = sanitize_text_field( (string) $migration_id );
		if ( '' === $migration_id ) {
			return;
		}

		$helper_self = $this;
		$mapped_dir  = is_string( $backup_dir ) ? $backup_dir : '';

		register_shutdown_function(
			static function () use ( $helper_self, $migration_id, $mapped_dir ) {
				$error = error_get_last();
				if ( ! is_array( $error ) || empty( $error['type'] ) ) {
					return;
				}

				$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
				if ( ! in_array( (int) $error['type'], $fatal_types, true ) ) {
					return;
				}

				$state = false;
				if ( '' !== $mapped_dir ) {
					$state = $helper_self->get_restore_state_file( $migration_id, $mapped_dir );
				}
				if ( false === $state ) {
					$state = $helper_self->find_restore_state_file( $migration_id );
				}
				if ( ! is_array( $state ) ) {
					return;
				}

				$backup_dir_to_use = '' !== $mapped_dir ? $mapped_dir : '';
				if ( '' === $backup_dir_to_use && ! empty( $state['backup_dir'] ) ) {
					$backup_dir_to_use = (string) $state['backup_dir'];
				}

				$message = isset( $error['message'] ) ? (string) $error['message'] : '';
				$file    = isset( $error['file'] ) ? (string) $error['file'] : '';

				// Redact absolute paths: replace ABSPATH, keep basename for file.
				if ( defined( 'ABSPATH' ) && '' !== $message ) {
					$abspath_norm = wp_normalize_path( trailingslashit( ABSPATH ) );
					$message      = str_replace( array( $abspath_norm, wp_normalize_path( ABSPATH ) ), '{ABSPATH}/', $message );
				}
				if ( strlen( $message ) > 500 ) {
					$message = substr( $message, 0, 500 ) . '...';
				}

				$state['last_fatal_message'] = sanitize_text_field( $message );
				$state['last_fatal_file']    = '' !== $file ? wp_basename( $file ) : '';
				$state['last_fatal_line']    = isset( $error['line'] ) ? (int) $error['line'] : 0;
				$state['last_fatal_type']    = (int) $error['type'];
				$state['last_fatal_at']      = time();
				$state['last_update']        = time();

				$helper_self->save_restore_state_file( $migration_id, $state, $backup_dir_to_use );

				// Best-effort: also refresh public progress if a relpath is known.
				if ( ! empty( $state['public_progress_relpath'] ) && is_string( $state['public_progress_relpath'] ) ) {
					$public_payload = array(
						'id'                 => $migration_id,
						'status'             => isset( $state['status'] ) ? sanitize_text_field( (string) $state['status'] ) : 'running',
						'progress'           => isset( $state['progress'] ) ? (int) $state['progress'] : 0,
						'current_step'       => isset( $state['current_step'] ) ? sanitize_text_field( (string) $state['current_step'] ) : '',
						'last_update'        => time(),
						'last_fatal_message' => $state['last_fatal_message'],
						'last_fatal_file'    => $state['last_fatal_file'],
						'last_fatal_line'    => $state['last_fatal_line'],
						'last_fatal_type'    => $state['last_fatal_type'],
						'last_fatal_at'      => $state['last_fatal_at'],
					);
					if ( isset( $state['sub_progress'] ) && is_array( $state['sub_progress'] ) ) {
						$public_payload['sub_progress'] = array(
							'label'   => isset( $state['sub_progress']['label'] ) ? sanitize_text_field( (string) $state['sub_progress']['label'] ) : '',
							'current' => isset( $state['sub_progress']['current'] ) ? (int) $state['sub_progress']['current'] : 0,
							'total'   => isset( $state['sub_progress']['total'] ) ? (int) $state['sub_progress']['total'] : 0,
						);
					}
					$helper_self->write_public_migration_progress_file( $state['public_progress_relpath'], $public_payload );
				}
			}
		);
	}

	/**
	 * Generate an HMAC token for backup async loopback workers.
	 *
	 * Session-independent verification avoids 403 loopbacks when cookies are not
	 * forwarded to the same host (common on IIS and some reverse proxies).
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID (UUID).
	 * @return string HMAC token string.
	 */
	public function generate_backup_worker_token( $backup_id ) {
		return hash_hmac( 'sha256', 'asenha_backup_worker|' . (string) $backup_id, wp_salt( 'nonce' ) );
	}

	/**
	 * Verify a backup worker HMAC token.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID (UUID).
	 * @param string $token     Token to verify.
	 * @return bool True if the token is valid.
	 */
	public function verify_backup_worker_token( $backup_id, $token ) {
		$expected = $this->generate_backup_worker_token( $backup_id );
		return hash_equals( $expected, (string) $token );
	}

	/**
	 * Build candidate admin-ajax loopback URLs (admin_url, site_url, home_url, current host).
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,string> $query_args Query arguments for admin-ajax.php.
	 * @return array<int,string> Full URLs with query string, de-duplicated.
	 */
	private function get_admin_ajax_url_candidates( $query_args ) {
		$query_args = is_array( $query_args ) ? $query_args : array();
		$base       = admin_url( 'admin-ajax.php' );
		$path       = (string) wp_parse_url( $base, PHP_URL_PATH );
		if ( '' === $path ) {
			return array( add_query_arg( $query_args, $base ) );
		}

		$candidates = array();
		$host       = $this->get_current_request_host_for_runner_url();
		$scheme     = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https' : 'http';

		$candidates[] = add_query_arg( $query_args, $base );

		if ( '' !== $host ) {
			$candidates[] = add_query_arg( $query_args, $scheme . '://' . $host . $path );
		}

		$candidates[] = add_query_arg( $query_args, site_url( $path ) );
		$candidates[] = add_query_arg( $query_args, home_url( $path ) );

		if ( function_exists( 'network_home_url' ) ) {
			$candidates[] = add_query_arg( $query_args, network_home_url( $path ) );
		}

		$valid_candidates = array();
		foreach ( $candidates as $candidate ) {
			$candidate = esc_url_raw( (string) $candidate );
			if ( '' === $candidate ) {
				continue;
			}
			$host_part = (string) wp_parse_url( $candidate, PHP_URL_HOST );
			if ( '' === $host_part ) {
				continue;
			}
			if ( ! in_array( $candidate, $valid_candidates, true ) ) {
				$valid_candidates[] = $candidate;
			}
		}

		return $valid_candidates;
	}

	/**
	 * Build candidate REST loopback URLs for the backup worker.
	 *
	 * @since 8.7.0
	 *
	 * @return array<int,string> Full URLs, de-duplicated.
	 */
	private function get_backup_worker_rest_url_candidates() {
		$base       = rest_url( 'asenha/v1/backup/worker' );
		$path       = (string) wp_parse_url( $base, PHP_URL_PATH );
		$query      = (string) wp_parse_url( $base, PHP_URL_QUERY );
		$path_query = $path;
		if ( '' !== $query ) {
			$path_query .= '?' . $query;
		}

		if ( '' === $path ) {
			return array( esc_url_raw( $base ) );
		}

		$candidates = array();
		$host       = $this->get_current_request_host_for_runner_url();
		$scheme     = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https' : 'http';

		$candidates[] = $base;

		if ( '' !== $host ) {
			$candidates[] = $scheme . '://' . $host . $path_query;
		}

		$candidates[] = site_url( $path_query );
		$candidates[] = home_url( $path_query );

		if ( function_exists( 'network_home_url' ) ) {
			$candidates[] = network_home_url( $path_query );
		}

		$valid_candidates = array();
		foreach ( $candidates as $candidate ) {
			$candidate = esc_url_raw( (string) $candidate );
			if ( '' === $candidate ) {
				continue;
			}

			$host_part = (string) wp_parse_url( $candidate, PHP_URL_HOST );
			if ( '' === $host_part ) {
				continue;
			}

			if ( ! in_array( $candidate, $valid_candidates, true ) ) {
				$valid_candidates[] = $candidate;
			}
		}

		return $valid_candidates;
	}

	/**
	 * Spawn an asynchronous migration request via non-blocking loopback.
	 *
	 * Uses state-file-first to prefer persisted parameters (filename/components/search_replace_config),
	 * which improves resilience when subsequent chunks are spawned after transients/session state
	 * become unavailable during database import.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id          Migration ID.
	 * @param string $filename              Optional. Package filename.
	 * @param array  $components            Optional. Components to import.
	 * @param array  $search_replace_config Optional. Search/replace config (old_url/new_url).
	 * @return bool True if request was sent, false on failure.
	 */
	public function spawn_migration_request( $migration_id, $filename = '', $components = array(), $search_replace_config = array() ) {
		$migration_id = (string) $migration_id;

		$filename   = is_string( $filename ) ? $this->sanitize_backup_filename_basename( $filename ) : '';
		$components = is_array( $components ) ? array_map( 'sanitize_text_field', $components ) : array( 'all' );

		$search_replace_config = is_array( $search_replace_config ) ? $search_replace_config : array();
		$old_url               = isset( $search_replace_config['old_url'] ) ? (string) $search_replace_config['old_url'] : '';
		$new_url               = isset( $search_replace_config['new_url'] ) ? (string) $search_replace_config['new_url'] : '';

		// Prefer persisted state (reduces dependency on query args).
		$state = false;
		$mapped_dir = $this->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$state = $this->get_restore_state_file( $migration_id, $mapped_dir );
		}
		if ( false === $state ) {
			$state = $this->find_restore_state_file( $migration_id );
		}

		if ( is_array( $state ) ) {
			if ( ! empty( $state['filename'] ) ) {
				$filename = $this->sanitize_backup_filename_basename( $state['filename'] );
			}
			if ( ! empty( $state['components'] ) && is_array( $state['components'] ) ) {
				$components = array_map( 'sanitize_text_field', $state['components'] );
			}
			if ( ! empty( $state['search_replace_config'] ) && is_array( $state['search_replace_config'] ) ) {
				$old_url = isset( $state['search_replace_config']['old_url'] ) ? (string) $state['search_replace_config']['old_url'] : $old_url;
				$new_url = isset( $state['search_replace_config']['new_url'] ) ? (string) $state['search_replace_config']['new_url'] : $new_url;
			}
		}

		// Use a migration-bound HMAC token instead of wp_create_nonce() so that
		// verification does not depend on user session/cookie state. This prevents
		// loopback continuations from failing when sessions expire during long
		// transfers or multi-chunk file imports.
		$worker_token = $this->generate_migration_worker_token( $migration_id );

		$url = add_query_arg(
			array(
				'action'       => 'asenha_process_migration_async',
				'migration_id' => $migration_id,
				'filename'     => $filename,
				'components'   => implode( ',', $components ),
				'old_url'      => '' !== $old_url ? rawurlencode( $old_url ) : '',
				'new_url'      => '' !== $new_url ? rawurlencode( $new_url ) : '',
				'worker_token' => $worker_token,
			),
			admin_url( 'admin-ajax.php' )
		);

		$args = array(
			// Keep non-blocking, but allow enough time for SSL/DNS handshakes on slow hosts.
			'timeout'   => 1,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);
		error_log( 'ASE Migration Spawn Attempt: ' . wp_json_encode( array( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			'migration_id'     => $migration_id,
			'source'           => 'async_loopback',
			'filename'         => $filename,
			'components_count' => count( $components ),
		) ) );

		$response = wp_remote_post( $url, $args );

		// Retry once after a brief pause if the loopback request failed.
		if ( is_wp_error( $response ) ) {
			usleep( 500000 ); // 0.5 seconds.
			$response = wp_remote_post( $url, $args );
			if ( is_wp_error( $response ) ) {
				error_log( 'ASE Migration: spawn_migration_request failed after retry for ' . $migration_id . ': ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		return ! is_wp_error( $response );
	}

	/**
	 * Spawn an asynchronous migration DB runner request via non-blocking loopback.
	 *
	 * This is used for large database imports where WordPress may not be able to bootstrap
	 * mid-import. The runner itself will keep spawning continuations until complete.
	 *
	 * @since 8.7.0
	 *
	 * @param string $runner_url   Absolute URL to the runner PHP script (in ABSPATH).
	 * @param string $migration_id Migration ID (UUID).
	 * @param string $token        Runner token.
	 * @return bool True if request was sent, false on failure.
	 */
	public function spawn_migration_db_runner_request( $runner_url, $migration_id, $token ) {
		$runner_url   = esc_url_raw( (string) $runner_url );
		$migration_id = (string) $migration_id;
		$token        = (string) $token;

		if ( empty( $runner_url ) || empty( $migration_id ) || ! wp_is_uuid( $migration_id ) || empty( $token ) ) {
			return false;
		}

		$args = array(
			// Keep non-blocking, but allow enough time for SSL/DNS handshakes on slow hosts.
			'timeout'   => 2,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		$attempt_urls   = array( $runner_url );
		$runner_path    = (string) wp_parse_url( $runner_url, PHP_URL_PATH );
		$runner_file    = sanitize_file_name( wp_basename( $runner_path ) );
		$candidate_urls = $this->get_db_runner_url_candidates( $runner_file );
		foreach ( $candidate_urls as $candidate_url ) {
			if ( ! in_array( $candidate_url, $attempt_urls, true ) ) {
				$attempt_urls[] = $candidate_url;
			}
		}

		$max_attempts = min( 3, count( $attempt_urls ) );
		for ( $i = 0; $i < $max_attempts; $i++ ) {
			$attempt_runner_url = (string) $attempt_urls[ $i ];
			$url                = add_query_arg(
				array(
					'asenha_action' => 'migration_db',
					'migration_id'  => $migration_id,
					'token'         => rawurlencode( $token ),
					't'             => time(),
				),
				$attempt_runner_url
			);

			$response = wp_remote_get( $url, $args );
			if ( $this->is_async_loopback_response_success( $response ) ) {
				return true;
			}

			usleep( 200000 );
		}

		return false;
	}

	/**
	 * Spawn an asynchronous restore DB runner request via non-blocking loopback.
	 *
	 * This is used for database restores where WordPress may not be able to bootstrap
	 * mid-import. The runner itself will keep spawning continuations until complete.
	 *
	 * @since 8.7.0
	 *
	 * @param string $runner_url  Absolute URL to the runner PHP script (in ABSPATH).
	 * @param string $restore_id  Restore ID (UUID).
	 * @param string $token       Runner token.
	 * @return bool True if request was sent, false on failure.
	 */
	public function spawn_restore_db_runner_request( $runner_url, $restore_id, $token ) {
		$runner_url = esc_url_raw( (string) $runner_url );
		$restore_id = (string) $restore_id;
		$token      = (string) $token;

		if ( empty( $runner_url ) || empty( $restore_id ) || ! wp_is_uuid( $restore_id ) || empty( $token ) ) {
			return false;
		}

		$url = add_query_arg(
			array(
				'asenha_action' => 'restore_db',
				'restore_id'    => $restore_id,
				'token'         => rawurlencode( $token ),
				't'             => time(),
			),
			$runner_url
		);

		$args = array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		$response = wp_remote_get( $url, $args );

		return ! is_wp_error( $response );
	}

	/**
	 * Save restore state to a file.
	 *
	 * This persists the restore state to a JSON file in the backup directory,
	 * which survives database restoration (unlike transients).
	 *
	 * Uses atomic file writes (write to temp file, then rename) with exclusive
	 * locking to prevent race conditions when the AJAX poll reads the file
	 * while it's being written.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @param array  $state      The restore state data.
	 * @param string $backup_dir Optional. Explicit backup directory path. If not provided, uses get_backup_directory().
	 * @return bool True on success, false on failure.
	 */
	public function save_restore_state_file( $restore_id, $state, $backup_dir = '' ) {
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}
		
		// Ensure backup directory exists
		if ( ! is_dir( $backup_dir ) ) {
			$this->create_backup_directory();
		}

		$state_file = $backup_dir . '/restore_state_' . sanitize_file_name( $restore_id ) . '.json';
		$temp_file  = $state_file . '.tmp.' . wp_rand();

		// Encode state as JSON
		$json = wp_json_encode( $state, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			return false;
		}

		// Write to temporary file with exclusive lock and sync to disk
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $temp_file, 'w' );
		if ( false === $handle ) {
			return false;
		}

		// Lock the file exclusively
		if ( ! flock( $handle, LOCK_EX ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}

		// Write content
		$result = fwrite( $handle, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		// Flush PHP buffers to OS
		fflush( $handle );

		// Release lock
		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $result ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_file );
			return false;
		}

		// Atomic rename to final destination
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$renamed = rename( $temp_file, $state_file );

		// Clean up temp file if rename failed
		if ( ! $renamed && file_exists( $temp_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_file );
		}

		// If rename succeeded, try to clear file stat cache for the new file
		if ( $renamed ) {
			clearstatcache( true, $state_file );
		}

		return $renamed;
	}

	/**
	 * Get restore state from a file.
	 *
	 * Reads the restore state from a JSON file in the backup directory.
	 * This is used as a fallback when database transients are unavailable
	 * (e.g., after database restoration).
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @param string $backup_dir Optional. Explicit backup directory path. If not provided, uses get_backup_directory().
	 * @return array|false The restore state data, or false if not found.
	 */
	public function get_restore_state_file( $restore_id, $backup_dir = '' ) {
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}
		$state_file = $backup_dir . '/restore_state_' . sanitize_file_name( $restore_id ) . '.json';

		return $this->read_state_file_safe( $state_file );
	}

	/**
	 * Delete restore state file.
	 *
	 * Cleans up the restore state file after restore completes or fails.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @param string $backup_dir Optional. Explicit backup directory path. If not provided, uses get_backup_directory().
	 * @return bool True on success, false on failure.
	 */
	public function delete_restore_state_file( $restore_id, $backup_dir = '' ) {
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}
		$state_file = $backup_dir . '/restore_state_' . sanitize_file_name( $restore_id ) . '.json';

		if ( ! file_exists( $state_file ) ) {
			return true; // Already deleted or never existed.
		}

		// Use unlink directly - wp_delete_file() returns void and uses a filter
		// that could potentially prevent deletion
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $state_file );
	}

	/**
	 * Save backup state to a file.
	 *
	 * This persists the backup state to a JSON file in the backup directory.
	 * It is used as a reliability fallback when transients are unavailable or
	 * unreliable due to object cache behavior.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  The unique backup ID.
	 * @param array  $state      The backup state data.
	 * @param string $backup_dir Optional. Explicit backup directory path. If not provided, uses get_backup_directory().
	 * @return bool True on success, false on failure.
	 */
	public function save_backup_state_file( $backup_id, $state, $backup_dir = '' ) {
		if ( empty( $backup_id ) || ! is_array( $state ) ) {
			return false;
		}

		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}

		// Ensure backup directory exists.
		if ( ! is_dir( $backup_dir ) ) {
			$this->create_backup_directory();
		}

		$state_file = $backup_dir . '/backup_state_' . sanitize_file_name( $backup_id ) . '.json';

		return $this->atomic_write_json_file( $state_file, $state );
	}

	/**
	 * Get backup state from a file.
	 *
	 * Reads the backup state from a JSON file in the backup directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  The unique backup ID.
	 * @param string $backup_dir Optional. Explicit backup directory path. If not provided, uses get_backup_directory().
	 * @return array|false The backup state data, or false if not found.
	 */
	public function get_backup_state_file( $backup_id, $backup_dir = '' ) {
		if ( empty( $backup_id ) ) {
			return false;
		}

		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}

		$state_file = $backup_dir . '/backup_state_' . sanitize_file_name( $backup_id ) . '.json';

		return $this->read_state_file_safe( $state_file );
	}

	/**
	 * Delete backup state file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  The unique backup ID.
	 * @param string $backup_dir Optional. Explicit backup directory path. If not provided, uses get_backup_directory().
	 * @return bool True on success (or if already deleted), false on failure.
	 */
	public function delete_backup_state_file( $backup_id, $backup_dir = '' ) {
		if ( empty( $backup_id ) ) {
			return false;
		}

		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->get_backup_directory();
		}

		$state_file = $backup_dir . '/backup_state_' . sanitize_file_name( $backup_id ) . '.json';

		if ( ! file_exists( $state_file ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $state_file );
	}

	/**
	 * Minimum uncompressed database.sql size (bytes) for strict archive verification, from backup state.
	 *
	 * Uses the SQL export file size recorded during the database phase. Returns 0 when unknown.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $state Backup state array.
	 * @return int
	 */
	public function get_min_database_sql_uncompressed_bytes_for_verify( $state ) {
		if ( ! is_array( $state ) || empty( $state['completed_stats'] ) || ! is_array( $state['completed_stats'] ) ) {
			return 0;
		}
		$db = isset( $state['completed_stats']['database'] ) && is_array( $state['completed_stats']['database'] )
			? $state['completed_stats']['database']
			: array();
		if ( empty( $db['sql_file_size'] ) ) {
			return 0;
		}
		$sql_file_size = max( 0, (int) $db['sql_file_size'] );
		if ( $sql_file_size <= 0 ) {
			return 0;
		}
		// Uncompressed entry size in the ZIP should match the export; allow a small tolerance.
		return max( 1024, $sql_file_size - 256 );
	}

	/**
	 * Save an operation secret (e.g. archive passphrase) to a private file.
	 *
	 * The plaintext is encrypted before being written to disk so it is never
	 * persisted as raw text in state/public progress payloads.
	 *
	 * @since 8.7.0
	 *
	 * @param string $operation_id Operation UUID/ID.
	 * @param string $secret       Plaintext secret.
	 * @param string $backup_dir   Optional backup directory.
	 * @return bool
	 */
	public function save_operation_secret( $operation_id, $secret, $backup_dir = '' ) {
		$operation_id = sanitize_text_field( (string) $operation_id );
		$secret       = (string) $secret;

		if ( '' === $operation_id || '' === $secret ) {
			return false;
		}

		if ( '' === $backup_dir ) {
			$backup_dir = $this->get_backup_directory();
		}

		if ( ! is_dir( $backup_dir ) ) {
			$this->create_backup_directory();
		}

		$encrypted = $this->encrypt_operation_secret( $secret, $operation_id );
		if ( false === $encrypted || ! is_array( $encrypted ) ) {
			return false;
		}

		$file_path = trailingslashit( $backup_dir ) . 'operation_secret_' . sanitize_file_name( $operation_id ) . '.json';

		return $this->atomic_write_json_file( $file_path, $encrypted );
	}

	/**
	 * Read an operation secret from the expected backup directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $operation_id Operation UUID/ID.
	 * @param string $backup_dir   Optional backup directory.
	 * @return string|false Plaintext secret on success, false on failure.
	 */
	public function get_operation_secret( $operation_id, $backup_dir = '' ) {
		$operation_id = sanitize_text_field( (string) $operation_id );
		if ( '' === $operation_id ) {
			return false;
		}

		if ( '' === $backup_dir ) {
			$backup_dir = $this->get_backup_directory();
		}

		$file_path = trailingslashit( $backup_dir ) . 'operation_secret_' . sanitize_file_name( $operation_id ) . '.json';
		$payload   = $this->read_state_file_safe( $file_path );
		if ( false === $payload || ! is_array( $payload ) ) {
			return false;
		}

		return $this->decrypt_operation_secret( $payload, $operation_id );
	}

	/**
	 * Find an operation secret by scanning known backup directories.
	 *
	 * @since 8.7.0
	 *
	 * @param string $operation_id Operation UUID/ID.
	 * @return string|false Plaintext secret on success, false on failure.
	 */
	public function find_operation_secret( $operation_id ) {
		$operation_id = sanitize_text_field( (string) $operation_id );
		if ( '' === $operation_id ) {
			return false;
		}

		$filename = 'operation_secret_' . sanitize_file_name( $operation_id ) . '.json';

		$current_dir = $this->get_backup_directory();
		$current_file = trailingslashit( $current_dir ) . $filename;
		$payload = $this->read_state_file_safe( $current_file );
		if ( is_array( $payload ) ) {
			$secret = $this->decrypt_operation_secret( $payload, $operation_id );
			if ( false !== $secret ) {
				return $secret;
			}
		}

		$pattern = WP_CONTENT_DIR . '/' . $this->backup_dir_prefix . '*';
		$dirs    = glob( $pattern, GLOB_ONLYDIR );
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}
					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $this->backup_dir_prefix ) ) {
						continue;
					}
					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$dirs = array();
			}
		}

		if ( is_array( $dirs ) ) {
			foreach ( $dirs as $dir ) {
				if ( ! is_dir( $dir ) || $dir === $current_dir ) {
					continue;
				}
				$file_path = trailingslashit( $dir ) . $filename;
				$payload   = $this->read_state_file_safe( $file_path );
				if ( ! is_array( $payload ) ) {
					continue;
				}
				$secret = $this->decrypt_operation_secret( $payload, $operation_id );
				if ( false !== $secret ) {
					return $secret;
				}
			}
		}

		return false;
	}

	/**
	 * Delete an operation secret file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $operation_id Operation UUID/ID.
	 * @param string $backup_dir   Optional backup directory.
	 * @return bool True on success (or if file does not exist).
	 */
	public function delete_operation_secret( $operation_id, $backup_dir = '' ) {
		$operation_id = sanitize_text_field( (string) $operation_id );
		if ( '' === $operation_id ) {
			return false;
		}

		if ( '' === $backup_dir ) {
			$backup_dir = $this->get_backup_directory();
		}

		$file_path = trailingslashit( $backup_dir ) . 'operation_secret_' . sanitize_file_name( $operation_id ) . '.json';
		if ( ! file_exists( $file_path ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return @unlink( $file_path );
	}

	/**
	 * Encrypt operation secret payload for private file storage.
	 *
	 * @since 8.7.0
	 *
	 * @param string $secret       Plaintext secret.
	 * @param string $operation_id Operation UUID/ID.
	 * @return array|false
	 */
	private function encrypt_operation_secret( $secret, $operation_id ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return false;
		}

		$key = $this->get_operation_secret_key();
		if ( '' === $key ) {
			return false;
		}

		try {
			$iv = random_bytes( 16 );
		} catch ( Exception $e ) {
			return false;
		}

		$cipher_raw = openssl_encrypt( (string) $secret, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher_raw ) {
			return false;
		}

		$mac = hash_hmac( 'sha256', $iv . $cipher_raw . (string) $operation_id, $key, true );

		return array(
			'v'      => 1,
			'cipher' => 'aes-256-cbc',
			'iv'     => base64_encode( $iv ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'data'   => base64_encode( $cipher_raw ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'mac'    => base64_encode( $mac ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
	}

	/**
	 * Decrypt operation secret payload from private file storage.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $payload      Encrypted payload array.
	 * @param string $operation_id Operation UUID/ID.
	 * @return string|false
	 */
	private function decrypt_operation_secret( $payload, $operation_id ) {
		if ( ! is_array( $payload ) ) {
			return false;
		}
		if ( empty( $payload['iv'] ) || empty( $payload['data'] ) || empty( $payload['mac'] ) ) {
			return false;
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return false;
		}

		$key = $this->get_operation_secret_key();
		if ( '' === $key ) {
			return false;
		}

		$iv  = base64_decode( (string) $payload['iv'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( (string) $payload['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$mac  = base64_decode( (string) $payload['mac'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $iv || false === $data || false === $mac ) {
			return false;
		}

		$expected_mac = hash_hmac( 'sha256', $iv . $data . (string) $operation_id, $key, true );
		if ( ! hash_equals( $expected_mac, $mac ) ) {
			return false;
		}

		$plaintext = openssl_decrypt( $data, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $plaintext || ! is_string( $plaintext ) ) {
			return false;
		}

		return $plaintext;
	}

	/**
	 * Build encryption key material for operation secrets.
	 *
	 * Uses wp-config salts so key material survives DB restore/import and does not
	 * rely on option values that may change mid-operation.
	 *
	 * @since 8.7.0
	 *
	 * @return string Binary key.
	 */
	private function get_operation_secret_key() {
		$seed = 'asenha-operation-secret|' . wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' );

		return hash( 'sha256', $seed, true );
	}

	/**
	 * Find backup state file by searching known backup directories.
	 *
	 * This is used when get_backup_directory() may return a different directory
	 * (e.g. backup_hash changed) or when a host uses an object cache that makes
	 * transients unreliable.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id The unique backup ID.
	 * @return array|false The backup state data, or false if not found.
	 */
	public function find_backup_state_file( $backup_id ) {
		if ( empty( $backup_id ) ) {
			return false;
		}

		clearstatcache();

		$state_filename = 'backup_state_' . sanitize_file_name( $backup_id ) . '.json';

		// 1. Try current backup_dir first.
		$current_dir = $this->get_backup_directory();
		$state_file  = trailingslashit( $current_dir ) . $state_filename;
		$state       = $this->read_state_file_safe( $state_file );
		if ( false !== $state ) {
			return $state;
		}

		// 2. Search all asenha-backups-* directories in wp-content.
		$pattern = WP_CONTENT_DIR . '/' . $this->backup_dir_prefix . '*';
		$dirs    = glob( $pattern, GLOB_ONLYDIR );

		// Some hosts may have `glob()` disabled or constrained by `open_basedir`.
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}

					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $this->backup_dir_prefix ) ) {
						continue;
					}

					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$dirs = array();
			}
		}

		if ( is_array( $dirs ) ) {
			foreach ( $dirs as $dir ) {
				if ( ! is_dir( $dir ) ) {
					continue;
				}
				$state_file = trailingslashit( $dir ) . $state_filename;
				$state      = $this->read_state_file_safe( $state_file );
				if ( false !== $state ) {
					return $state;
				}
			}
		}

		return false;
	}

	/**
	 * Get the path to the restore directory mapping file.
	 *
	 * This file is stored in WP_CONTENT_DIR (a fixed location) to survive
	 * database restores which may change the backup_hash option.
	 *
	 * @since 8.7.0
	 *
	 * @return string Path to the mapping file.
	 */
	private function get_restore_dir_mapping_file() {
		return WP_CONTENT_DIR . '/asenha-restore-dirs.json';
	}

	/**
	 * Save restore ID to backup directory mapping.
	 *
	 * Stores the backup_dir for a restore operation in a fixed location
	 * (WP_CONTENT_DIR) that survives database restores. This allows the
	 * AJAX progress endpoints to find the state file even after the
	 * wp_options table is replaced and get_backup_directory() returns
	 * a different path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @param string $backup_dir The backup directory path for this restore.
	 * @return bool True on success, false on failure.
	 */
	public function save_restore_dir_mapping( $restore_id, $backup_dir ) {
		$mapping_file = $this->get_restore_dir_mapping_file();
		$mappings     = array();

		// Read existing mappings
		if ( file_exists( $mapping_file ) ) {
			$content = file_get_contents( $mapping_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false !== $content ) {
				$existing = json_decode( $content, true );
				if ( is_array( $existing ) ) {
					$mappings = $existing;
				}
			}
		}

		// Add or update this restore's mapping
		$mappings[ $restore_id ] = array(
			'backup_dir' => $backup_dir,
			'created_at' => time(),
		);

		// Clean up old mappings (older than 2 hours)
		$cutoff = time() - ( 2 * HOUR_IN_SECONDS );
		foreach ( $mappings as $id => $data ) {
			if ( isset( $data['created_at'] ) && $data['created_at'] < $cutoff ) {
				unset( $mappings[ $id ] );
			}
		}

		// Write to temporary file first, then rename for atomic write
		$temp_file = $mapping_file . '.tmp';
		$json      = wp_json_encode( $mappings, JSON_PRETTY_PRINT );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = file_put_contents( $temp_file, $json, LOCK_EX );

		if ( false === $result ) {
			return false;
		}

		// Atomic rename
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		return rename( $temp_file, $mapping_file );
	}

	/**
	 * Get backup directory for a restore ID from mapping.
	 *
	 * Retrieves the backup_dir that was saved when the restore started.
	 * This is used by AJAX endpoints to find the state file after
	 * database restore changes the backup_hash option.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @return string|false The backup directory path, or false if not found.
	 */
	public function get_restore_dir_mapping( $restore_id ) {
		$mapping_file = $this->get_restore_dir_mapping_file();

		if ( ! file_exists( $mapping_file ) ) {
			return false;
		}

		$content = file_get_contents( $mapping_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return false;
		}

		$mappings = json_decode( $content, true );
		if ( ! is_array( $mappings ) || ! isset( $mappings[ $restore_id ]['backup_dir'] ) ) {
			return false;
		}

		return $mappings[ $restore_id ]['backup_dir'];
	}

	/**
	 * Delete restore directory mapping.
	 *
	 * Removes the backup_dir mapping for a restore operation after it completes.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @return bool True on success, false on failure.
	 */
	public function delete_restore_dir_mapping( $restore_id ) {
		$mapping_file = $this->get_restore_dir_mapping_file();

		if ( ! file_exists( $mapping_file ) ) {
			return true; // Already doesn't exist.
		}

		$content = file_get_contents( $mapping_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return false;
		}

		$mappings = json_decode( $content, true );
		if ( ! is_array( $mappings ) ) {
			return true; // Invalid file, nothing to delete.
		}

		if ( ! isset( $mappings[ $restore_id ] ) ) {
			return true; // Mapping doesn't exist.
		}

		unset( $mappings[ $restore_id ] );

		// If no mappings left, delete the file
		if ( empty( $mappings ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return @unlink( $mapping_file );
		}

		// Write updated mappings
		$json = wp_json_encode( $mappings, JSON_PRETTY_PRINT );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $mapping_file, $json, LOCK_EX );
	}

	/**
	 * Delete a public progress directory if it is empty (ignoring index.php).
	 *
	 * @since 8.7.0
	 *
	 * @param string $progress_dirname Directory name under wp-content.
	 * @return bool True if deleted (or does not exist), false if not empty or on failure.
	 */
	public function cleanup_public_progress_directory_if_empty( $progress_dirname ) {
		$progress_dirname = sanitize_file_name( (string) $progress_dirname );

		$allowed = array(
			$this->public_restore_progress_dirname,
			$this->public_migration_progress_dirname,
		);
		if ( empty( $progress_dirname ) || ! in_array( $progress_dirname, $allowed, true ) ) {
			return false;
		}

		$dir = WP_CONTENT_DIR . '/' . $progress_dirname;
		if ( ! is_dir( $dir ) ) {
			return true;
		}

		$has_files = false;
		try {
			$iterator = new DirectoryIterator( $dir );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				// Ignore protection files used to reduce directory listing exposure.
				// - `index.php` is created for public progress dirs
				// - `.index.html` may exist in some environments/older installs
				if ( $entry->isFile() && in_array( $entry->getFilename(), array( 'index.php', '.index.html' ), true ) ) {
					continue;
				}
				$has_files = true;
				break;
			}
		} catch ( Exception $e ) {
			// Safety: do not delete if we can't verify emptiness.
			return false;
		}

		if ( $has_files ) {
			return false;
		}

		$file_handler = new ASENHA_Site_Backup_File_Handler();
		$deleted      = $file_handler->delete_directory( $dir );

		// Fallback: WP_Filesystem can fail on some hosts (credentials, FS_METHOD).
		// Use the scoped recursive delete helper (best-effort).
		if ( ( true !== $deleted && is_dir( $dir ) ) && function_exists( 'asenha_site_backup_delete_directory_safe' ) ) {
			asenha_site_backup_delete_directory_safe( $dir, WP_CONTENT_DIR );
		}

		return ! is_dir( $dir );
	}

	/**
	 * Delete stale tokenized public restore progress files.
	 *
	 * @since 8.7.0
	 *
	 * @param int $cutoff_timestamp Unix timestamp. Files older than this are deleted.
	 * @return int Number of deleted files.
	 */
	public function cleanup_stale_public_restore_progress_files( $cutoff_timestamp ) {
		$cutoff_timestamp = (int) $cutoff_timestamp;
		if ( $cutoff_timestamp <= 0 ) {
			return 0;
		}

		$dir = $this->get_public_restore_progress_directory();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$deleted = 0;
		try {
			$iterator = new DirectoryIterator( $dir );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() || ! $entry->isFile() ) {
					continue;
				}

				$name = $entry->getFilename();
				if ( 'index.php' === $name ) {
					continue;
				}

				// Only delete tokenized progress JSON files we own.
				if ( 0 !== strpos( $name, 'restore_progress_' ) || '.json' !== substr( $name, -5 ) ) {
					continue;
				}

				$mtime = $entry->getMTime();
				if ( $mtime < $cutoff_timestamp ) {
					wp_delete_file( $entry->getPathname() );
					if ( ! file_exists( $entry->getPathname() ) ) {
						$deleted++;
					}
				}
			}
		} catch ( Exception $e ) {
			// Best-effort only.
		}

		return $deleted;
	}

	/**
	 * Prune stale restore directory mappings stored in wp-content.
	 *
	 * Removes entries older than the cutoff when the associated restore state is missing,
	 * stale, or already in a final status.
	 *
	 * @since 8.7.0
	 *
	 * @param int $cutoff_timestamp Unix timestamp. Entries older than this may be pruned.
	 * @return int Number of removed mapping entries.
	 */
	public function cleanup_stale_restore_dir_mappings( $cutoff_timestamp ) {
		$cutoff_timestamp = (int) $cutoff_timestamp;
		if ( $cutoff_timestamp <= 0 ) {
			return 0;
		}

		$mapping_file = $this->get_restore_dir_mapping_file();
		if ( ! file_exists( $mapping_file ) ) {
			return 0;
		}

		$content = file_get_contents( $mapping_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$mappings = json_decode( (string) $content, true );
		if ( ! is_array( $mappings ) ) {
			return 0;
		}

		$removed  = 0;
		$changed  = false;

		foreach ( $mappings as $restore_id => $data ) {
			$created_at = isset( $data['created_at'] ) ? (int) $data['created_at'] : 0;
			if ( $created_at <= 0 || $created_at >= $cutoff_timestamp ) {
				continue;
			}

			// Only prune when the state is missing or clearly stale.
			$state = $this->find_restore_state_file( (string) $restore_id );
			if ( false === $state ) {
				unset( $mappings[ $restore_id ] );
				$removed++;
				$changed = true;
				continue;
			}

			$state_last_update = isset( $state['last_update'] ) ? (int) $state['last_update'] : 0;
			$state_started_at  = isset( $state['started_at'] ) ? (int) $state['started_at'] : 0;
			$state_status      = isset( $state['status'] ) ? (string) $state['status'] : '';
			$state_final       = in_array( $state_status, array( 'completed', 'failed', 'cancelled' ), true );

			$is_stale = ( $state_last_update > 0 && $state_last_update < $cutoff_timestamp );
			if ( ! $is_stale && $state_last_update <= 0 && $state_started_at > 0 && $state_started_at < $cutoff_timestamp ) {
				$is_stale = true;
			}

			if ( $state_final || $is_stale ) {
				unset( $mappings[ $restore_id ] );
				$removed++;
				$changed = true;
			}
		}

		if ( ! $changed ) {
			return 0;
		}

		if ( empty( $mappings ) ) {
			wp_delete_file( $mapping_file );
			return $removed;
		}

		// Write updated mappings.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $mapping_file, wp_json_encode( $mappings, JSON_PRETTY_PRINT ), LOCK_EX );

		return $removed;
	}

	/**
	 * Find restore state file by searching multiple locations.
	 *
	 * When the backup directory path changes after database restore,
	 * this method searches for the state file in multiple locations:
	 * 1. Mapped backup_dir from asenha-restore-dirs.json
	 * 2. Current backup_dir from get_backup_directory()
	 * 3. All directories matching the backup dir pattern in wp-content
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id The unique restore ID.
	 * @return array|false The restore state data, or false if not found.
	 */
	public function find_restore_state_file( $restore_id ) {
		// Clear all file stat caches to ensure fresh file system reads
		clearstatcache();

		$state_filename = 'restore_state_' . sanitize_file_name( $restore_id ) . '.json';

		// 1. Try mapped backup_dir first (most reliable)
		$mapped_dir = $this->get_restore_dir_mapping( $restore_id );
		if ( false !== $mapped_dir ) {
			$state_file = $mapped_dir . '/' . $state_filename;
			if ( file_exists( $state_file ) ) {
				$state = $this->read_state_file_safe( $state_file );
				if ( false !== $state ) {
					return $state;
				}
			}
		}

		// 2. Try current backup_dir
		$current_dir = $this->get_backup_directory();
		if ( $current_dir !== $mapped_dir ) {
			$state_file = $current_dir . '/' . $state_filename;
			if ( file_exists( $state_file ) ) {
				$state = $this->read_state_file_safe( $state_file );
				if ( false !== $state ) {
					return $state;
				}
			}
		}

		// 3. Search all asenha-backups-* directories in wp-content
		$pattern = WP_CONTENT_DIR . '/' . $this->backup_dir_prefix . '*';
		$dirs    = glob( $pattern, GLOB_ONLYDIR );

		// Some hosts may have `glob()` disabled or constrained by `open_basedir`.
		// Fall back to scanning WP_CONTENT_DIR for directories that match the prefix.
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}

					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $this->backup_dir_prefix ) ) {
						continue;
					}

					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				// If scanning fails, proceed with an empty list and return false below.
				$dirs = array();
			}
		}

		if ( is_array( $dirs ) ) {
			foreach ( $dirs as $dir ) {
				// Skip already checked directories
				if ( $dir === $mapped_dir || $dir === $current_dir ) {
					continue;
				}

				$state_file = $dir . '/' . $state_filename;
				if ( file_exists( $state_file ) ) {
					$state = $this->read_state_file_safe( $state_file );
					if ( false !== $state ) {
						return $state;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Read state file with shared lock to prevent reading during write.
	 *
	 * Uses file locking to ensure we don't read a partially written file.
	 * Clears file stat cache to ensure we get the latest file contents.
	 *
	 * @since 8.7.0
	 *
	 * @param string $state_file Path to the state file.
	 * @return array|false The state data, or false on failure.
	 */
	private function read_state_file_safe( $state_file ) {
		// Clear file stat cache to ensure we check the actual file, not a cached version
		clearstatcache( true, $state_file );

		if ( ! file_exists( $state_file ) ) {
			return false;
		}

		// Open with shared lock to wait for any writes to complete
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $state_file, 'r' );
		if ( false === $handle ) {
			return false;
		}

		// Acquire shared lock (blocks if exclusive lock is held)
		if ( ! flock( $handle, LOCK_SH ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return false;
		}

		// Read the entire file
		$content = '';
		while ( ! feof( $handle ) ) {
			$content .= fread( $handle, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		}

		// Release lock and close
		flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( empty( $content ) ) {
			return false;
		}

		$state = json_decode( $content, true );
		if ( null === $state || ! is_array( $state ) ) {
			return false;
		}

		return $state;
	}
}

