<?php
/**
 * Site Backup Remote Import Class
 *
 * Downloads a full backup archive from a public URL and stores it as an imported
 * archive in the backup directory (prefixed with `imported_`).
 *
 * Used by Migration > Import Full Backup Archive > Transfer from URL.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Remote_Import
 */
class ASENHA_Site_Backup_Remote_Import {

	/**
	 * wp_remote_get timeout per HTTP range chunk (seconds). Keepalive stale threshold must exceed this.
	 *
	 * @var int
	 */
	const URL_IMPORT_RANGE_HTTP_TIMEOUT = 120;

	/**
	 * wp_remote_get timeout for streamed download when ranges are unsupported (seconds).
	 *
	 * @var int
	 */
	const URL_IMPORT_STREAM_HTTP_TIMEOUT = 300;

	/**
	 * Import worker lock TTL (seconds). Must cover stream/range waits; refreshed while downloading.
	 *
	 * @var int
	 */
	const URL_IMPORT_WORKER_LOCK_TTL = 360;

	/**
	 * Seconds of work allowed per process_job() invocation (range downloads then pause/resume).
	 *
	 * @var int
	 */
	const URL_IMPORT_REQUEST_TIME_BUDGET = 20;

	/**
	 * Maximum HTTP range chunks per process_job() invocation.
	 *
	 * @var int
	 */
	const URL_IMPORT_MAX_CHUNKS_PER_REQUEST = 4;

	/**
	 * Seconds: lock plus last_update newer than this means another worker is still running.
	 *
	 * @var int
	 */
	const URL_IMPORT_WORKER_FRESH_SECONDS = 30;

	/**
	 * Helper instance.
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Logger instance.
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

	/**
	 * Transient key for the active import-from-URL worker (set in process_job).
	 *
	 * @var string
	 */
	private $import_url_worker_lock_key = '';

	/**
	 * Whether this invocation may spawn a follow-up loopback after a time-boxed pause.
	 *
	 * @var bool
	 */
	private $allow_spawn = true;

	/**
	 * Unix timestamp when this request should stop fetching more range chunks.
	 *
	 * @var int
	 */
	private $request_deadline = 0;

	/**
	 * Range chunks written during this process_job() call.
	 *
	 * @var int
	 */
	private $chunks_this_request = 0;

	/**
	 * Whether the time/chunk budget ended and the download should resume later.
	 *
	 * @var bool
	 */
	private $budget_exhausted = false;

	/**
	 * Default chunk size for range-based downloads (bytes).
	 *
	 * @var int
	 */
	private $chunk_bytes = 2097152; // 2MB.

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
		$this->logger = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Whether Import from URL should use high-compatibility reliability features (worker lock, heartbeats,
	 * extended keepalive threshold in admin). cURL connect-timeout handling stays on in all modes.
	 *
	 * @since 8.7.0
	 *
	 * @return bool
	 */
	private function is_url_import_high_compat_reliability_enabled() {
		if ( ! function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' ) ) {
			return false;
		}

		return asenha_site_backup_is_high_compatibility_mode_enabled();
	}

	/**
	 * Transient key for the import-from-URL worker lock.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @return string
	 */
	public function get_worker_lock_key( $job_id ) {
		$job_id = (string) $job_id;
		if ( '' === $job_id ) {
			return '';
		}

		return 'asenha_import_url_worker_' . $job_id;
	}

	/**
	 * Whether another import-from-URL worker currently holds the lock.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @return bool
	 */
	public function is_worker_lock_active( $job_id ) {
		$key = $this->get_worker_lock_key( $job_id );
		if ( '' === $key ) {
			return false;
		}

		return false !== get_transient( $key );
	}

	/**
	 * Persist browser-stepper mode on the job state.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function mark_browser_stepper( $job_id ) {
		$job_id = (string) $job_id;
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			return;
		}

		$backup_dir = $this->helper->get_backup_directory();
		$this->update_job_status(
			$job_id,
			$backup_dir,
			array(
				'browser_stepper' => true,
			)
		);
	}

	/**
	 * Start the per-request time and chunk budget.
	 *
	 * @since 8.7.0
	 * @return void
	 */
	private function begin_request_budget() {
		$this->budget_exhausted    = false;
		$this->chunks_this_request = 0;
		$this->request_deadline     = time() + self::URL_IMPORT_REQUEST_TIME_BUDGET;
	}

	/**
	 * Whether this request should stop fetching more range chunks (pause/resume).
	 *
	 * @since 8.7.0
	 *
	 * @return bool
	 */
	private function should_pause_download() {
		if ( $this->budget_exhausted ) {
			return true;
		}

		if ( $this->chunks_this_request >= self::URL_IMPORT_MAX_CHUNKS_PER_REQUEST ) {
			$this->budget_exhausted = true;
			return true;
		}

		if ( $this->request_deadline > 0 && time() >= $this->request_deadline ) {
			$this->budget_exhausted = true;
			return true;
		}

		return false;
	}

	/**
	 * Acquire the worker lock, stealing it when last_update is stale.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @param array  $state  Current job state.
	 * @return bool True if this request owns the lock, false if another worker is fresh.
	 */
	private function acquire_worker_lock( $job_id, $state ) {
		$job_id = (string) $job_id;
		$key    = $this->get_worker_lock_key( $job_id );
		if ( '' === $key ) {
			return false;
		}

		if ( false !== get_transient( $key ) ) {
			$last = ( is_array( $state ) && isset( $state['last_update'] ) ) ? (int) $state['last_update'] : 0;
			if ( $last > 0 && ( time() - $last ) < self::URL_IMPORT_WORKER_FRESH_SECONDS ) {
				return false;
			}
			delete_transient( $key );
		}

		set_transient( $key, 1, self::URL_IMPORT_WORKER_LOCK_TTL );
		$this->import_url_worker_lock_key = $key;
		register_shutdown_function(
			static function () use ( $key ) {
				delete_transient( $key );
			}
		);

		return true;
	}

	/**
	 * Refresh the import worker lock TTL (while a download is active).
	 *
	 * @since 8.7.0
	 * @return void
	 */
	private function refresh_import_url_worker_lock() {
		if ( '' === (string) $this->import_url_worker_lock_key ) {
			return;
		}

		set_transient( $this->import_url_worker_lock_key, 1, self::URL_IMPORT_WORKER_LOCK_TTL );
	}

	/**
	 * Heartbeat: extend worker lock and bump job last_update (even when total_bytes is unknown, e.g. metadata fetch).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id     Job ID.
	 * @param string $backup_dir Backup directory.
	 * @return void
	 */
	private function pulse_import_url_download_progress( $job_id, $backup_dir ) {
		$this->refresh_import_url_worker_lock();
		$this->update_job_status( $job_id, $backup_dir, array() );
	}

	/**
	 * Latest PHP error message for diagnostics (move/rename failures).
	 *
	 * @since 8.7.0
	 * @return string
	 */
	private function get_last_php_error_for_import_move() {
		$err = error_get_last();
		if ( ! is_array( $err ) || empty( $err['message'] ) ) {
			return '';
		}

		return wp_strip_all_tags( (string) $err['message'] );
	}

	/**
	 * Move a finished temp download to its final path (rename, with copy+unlink fallback).
	 *
	 * @since 8.7.0
	 *
	 * @param string $tmp_path   Source path.
	 * @param string $final_path Destination path.
	 * @return true|string True on success, or an error string for the UI.
	 */
	private function move_import_url_temp_to_final( $tmp_path, $final_path ) {
		$tmp_path   = (string) $tmp_path;
		$final_path = (string) $final_path;

		if ( '' === $tmp_path || '' === $final_path ) {
			return __( 'Invalid paths for finalize step.', 'admin-site-enhancements' );
		}

		if ( @rename( $tmp_path, $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			return true;
		}

		$rename_note = $this->get_last_php_error_for_import_move();

		if ( function_exists( 'error_clear_last' ) ) {
			error_clear_last();
		}

		if ( @copy( $tmp_path, $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy
			wp_delete_file( $tmp_path );
			return true;
		}

		$copy_note = $this->get_last_php_error_for_import_move();

		return sprintf(
			/* translators: %1$s: rename error message. %2$s: copy error message. */
			__( 'Failed to finalize downloaded archive. Rename failed (%1$s). Copy fallback failed (%2$s).', 'admin-site-enhancements' ),
			$rename_note ? $rename_note : __( 'unknown error', 'admin-site-enhancements' ),
			$copy_note ? $copy_note : __( 'unknown error', 'admin-site-enhancements' )
		);
	}

	/**
	 * Sanitize a filename (basename) without mutating dot segments.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Raw filename.
	 * @return string Sanitized basename or empty string on invalid input.
	 */
	private function sanitize_filename_basename( $filename ) {
		$filename = sanitize_text_field( (string) $filename );
		$filename = wp_basename( $filename );
		$filename = (string) $filename;

		if ( '' === $filename ) {
			return '';
		}

		if ( false !== strpos( $filename, '..' ) ) {
			return '';
		}

		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $filename ) ) {
			return '';
		}

		return $filename;
	}

	/**
	 * Check if a string is an asenha-sftp:// reference.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Input string.
	 * @return bool
	 */
	private function is_sftp_reference( $url ) {
		$url = trim( (string) $url );
		return ( 0 === strpos( strtolower( $url ), 'asenha-sftp://' ) );
	}

	/**
	 * Decode a base64url payload.
	 *
	 * @since 8.7.0
	 *
	 * @param string $token Base64url token (no padding).
	 * @return string|false
	 */
	private function base64url_decode( $token ) {
		return ASENHA_Site_Backup_Helper::decode_base64url( $token );
	}

	/**
	 * Parse an asenha-sftp:// reference into connection + file details.
	 *
	 * @since 8.7.0
	 *
	 * @param string $ref asenha-sftp://<base64url(json)>
	 * @return array|WP_Error
	 */
	private function parse_sftp_reference( $ref ) {
		$ref = trim( (string) $ref );
		if ( ! $this->is_sftp_reference( $ref ) ) {
			return new WP_Error( 'invalid_sftp_ref', __( 'Invalid SFTP reference.', 'admin-site-enhancements' ) );
		}

		$token = substr( $ref, strlen( 'asenha-sftp://' ) );
		$raw   = $this->base64url_decode( $token );
		if ( false === $raw || '' === $raw ) {
			return new WP_Error( 'invalid_sftp_ref', __( 'Invalid SFTP reference.', 'admin-site-enhancements' ) );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'invalid_sftp_ref', __( 'Invalid SFTP reference.', 'admin-site-enhancements' ) );
		}

		$host     = isset( $data['host'] ) ? sanitize_text_field( (string) $data['host'] ) : '';
		$port     = isset( $data['port'] ) ? (int) $data['port'] : 22;
		$username = isset( $data['username'] ) ? sanitize_text_field( (string) $data['username'] ) : '';
		$password = isset( $data['password'] ) ? (string) $data['password'] : '';
		$path     = isset( $data['path'] ) ? sanitize_text_field( (string) $data['path'] ) : '/';
		$filename = isset( $data['filename'] ) ? $this->sanitize_filename_basename( (string) $data['filename'] ) : '';
		$artifacts = isset( $data['artifacts'] ) && is_array( $data['artifacts'] ) ? $data['artifacts'] : array();

		if ( '' === $host || '' === $username || '' === $password || '' === $filename ) {
			return new WP_Error( 'invalid_sftp_ref', __( 'SFTP reference is missing required fields.', 'admin-site-enhancements' ) );
		}
		if ( $port <= 0 || $port > 65535 ) {
			$port = 22;
		}
		if ( '' === $path ) {
			$path = '/';
		}

		$clean_artifacts = array();
		foreach ( (array) $artifacts as $a ) {
			$a = $this->sanitize_filename_basename( (string) $a );
			if ( '' !== $a ) {
				$clean_artifacts[] = $a;
			}
		}
		$clean_artifacts = array_values( array_unique( $clean_artifacts ) );
		if ( empty( $clean_artifacts ) ) {
			$clean_artifacts = array( $filename );
		}

		return array(
			'host'      => $host,
			'port'      => $port,
			'username'  => $username,
			'password'  => $password,
			'path'      => $path,
			'filename'  => $filename,
			'artifacts' => $clean_artifacts,
		);
	}

	/**
	 * Build a destination filename from a remote basename (ZIP or .parts.json).
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir        Backup directory.
	 * @param string $base              Remote basename.
	 * @param string $transfer_context  Transfer context.
	 * @return string|WP_Error
	 */
	private function build_destination_filename_from_basename( $backup_dir, $base, $transfer_context = 'migration' ) {
		$backup_dir        = (string) $backup_dir;
		$transfer_context  = $this->sanitize_transfer_context( $transfer_context );
		if ( empty( $backup_dir ) ) {
			return new WP_Error( 'missing_backup_dir', __( 'Backup directory is unavailable.', 'admin-site-enhancements' ) );
		}

		$base = $this->sanitize_filename_basename( (string) $base );
		if ( empty( $base ) ) {
			$base = 'backup.zip';
		}

		$is_meta = (bool) preg_match( '/\.parts\.json$/i', $base );
		if ( ! $is_meta && ! preg_match( '/\.zip$/i', $base ) ) {
			$base .= '.zip';
		}

		if ( 'migration' === $transfer_context ) {
			$base = $this->prefix_imported_filename( $base, 'imported_' );
		}

		$dest = trailingslashit( $backup_dir ) . $base;
		if ( file_exists( $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$base = $this->append_suffix_to_backup_basename( $base, '_' . time() );
		}

		return $base;
	}

	/**
	 * Ensure a filename is prefixed with imported_ (or a custom imported prefix).
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Filename basename.
	 * @param string $prefix   Prefix to apply.
	 * @return string
	 */
	private function prefix_imported_filename( $filename, $prefix = 'imported_' ) {
		$filename = (string) $filename;
		$prefix   = (string) $prefix;
		if ( '' === $prefix ) {
			$prefix = 'imported_';
		}
		if ( 0 === strpos( $filename, $prefix ) ) {
			return $filename;
		}
		if ( 0 === strpos( $filename, 'imported_' ) ) {
			// Avoid double-prefix when switching prefixes.
			$filename = substr( $filename, strlen( 'imported_' ) );
		}
		return $prefix . $filename;
	}

	/**
	 * Sanitize a transfer context.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_context Requested context.
	 * @return string `migration` or `restore`.
	 */
	private function sanitize_transfer_context( $transfer_context ) {
		$transfer_context = sanitize_key( (string) $transfer_context );
		return ( 'restore' === $transfer_context ) ? 'restore' : 'migration';
	}

	/**
	 * Reject Restore-tab URL/SFTP transfers whose basename does not match this site.
	 *
	 * @since 8.7.0
	 *
	 * @param string $basename Destination basename (zip or .parts.json).
	 * @return true|WP_Error
	 */
	private function validate_restore_transfer_basename( $basename ) {
		$basename = $this->sanitize_filename_basename( (string) $basename );
		if ( '' === $basename ) {
			return new WP_Error( 'invalid_filename', __( 'Invalid backup filename.', 'admin-site-enhancements' ) );
		}
		if ( ! $this->helper->restore_backup_basename_matches_current_site( $basename ) ) {
			return new WP_Error(
				'foreign_backup_filename',
				__( 'This backup filename does not match the current site. Use the Migration tab to import backups from other sites.', 'admin-site-enhancements' )
			);
		}
		return true;
	}

	/**
	 * For Restore-tab transfers, ensure the finalized basename matches this site.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id        Job ID.
	 * @param string $backup_dir    Backup directory.
	 * @param string $artifact_path Final file path (used for basename only).
	 * @return true|WP_Error
	 */
	private function validate_job_restore_basename_before_complete( $job_id, $backup_dir, $artifact_path ) {
		$job_state = $this->get_state( (string) $job_id, (string) $backup_dir );
		if ( ! is_array( $job_state ) ) {
			return true;
		}
		$ctx = isset( $job_state['transfer_context'] ) ? $this->sanitize_transfer_context( (string) $job_state['transfer_context'] ) : 'migration';
		if ( 'restore' !== $ctx ) {
			return true;
		}
		return $this->validate_restore_transfer_basename( wp_basename( (string) $artifact_path ) );
	}

	/**
	 * Append a collision suffix to a backup basename while preserving multipart naming.
	 *
	 * Examples:
	 * - `backup.zip` => `backup_123.zip`
	 * - `backup.zip.parts.json` => `backup_123.zip.parts.json`
	 * - `backup.zip.part001` => `backup_123.zip.part001`
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Basename to transform.
	 * @param string $suffix   Collision suffix such as `_1234567890`.
	 * @return string
	 */
	private function append_suffix_to_backup_basename( $filename, $suffix ) {
		$filename = $this->sanitize_filename_basename( (string) $filename );
		$suffix   = sanitize_text_field( (string) $suffix );

		if ( '' === $filename || '' === $suffix || ! preg_match( '/^_[A-Za-z0-9_-]+$/', $suffix ) ) {
			return $filename;
		}

		if ( preg_match( '/^(.*)\.parts\.json$/i', $filename, $matches ) ) {
			$zip_name = isset( $matches[1] ) ? $this->append_suffix_to_backup_basename( (string) $matches[1], $suffix ) : $filename;
			return $zip_name . '.parts.json';
		}

		if ( preg_match( '/^(.*)(\.part[0-9]+)$/i', $filename, $matches ) ) {
			$zip_name    = isset( $matches[1] ) ? $this->append_suffix_to_backup_basename( (string) $matches[1], $suffix ) : $filename;
			$part_suffix = isset( $matches[2] ) ? (string) $matches[2] : '';
			return $zip_name . $part_suffix;
		}

		$ext  = pathinfo( $filename, PATHINFO_EXTENSION );
		$base = pathinfo( $filename, PATHINFO_FILENAME );
		if ( '' === $base ) {
			return $filename . $suffix;
		}

		if ( '' !== $ext ) {
			return $base . $suffix . '.' . $ext;
		}

		return $base . $suffix;
	}

	/**
	 * Extract the collision suffix from a restore multipart metadata filename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $remote_meta_filename Original remote metadata basename.
	 * @param string $local_meta_filename  Final local metadata basename.
	 * @return string
	 */
	private function extract_restore_multipart_collision_suffix( $remote_meta_filename, $local_meta_filename ) {
		$remote_meta_filename = $this->sanitize_filename_basename( (string) $remote_meta_filename );
		$local_meta_filename  = $this->sanitize_filename_basename( (string) $local_meta_filename );

		if ( '' === $remote_meta_filename || '' === $local_meta_filename || $remote_meta_filename === $local_meta_filename ) {
			return '';
		}

		if ( ! preg_match( '/^(.*)\.parts\.json$/i', $remote_meta_filename, $remote_matches ) || ! preg_match( '/^(.*)\.parts\.json$/i', $local_meta_filename, $local_matches ) ) {
			return '';
		}

		$remote_zip = isset( $remote_matches[1] ) ? (string) $remote_matches[1] : '';
		$local_zip  = isset( $local_matches[1] ) ? (string) $local_matches[1] : '';
		if ( '' === $remote_zip || '' === $local_zip || $remote_zip === $local_zip ) {
			return '';
		}

		$remote_ext  = pathinfo( $remote_zip, PATHINFO_EXTENSION );
		$remote_base = pathinfo( $remote_zip, PATHINFO_FILENAME );
		$local_ext   = pathinfo( $local_zip, PATHINFO_EXTENSION );
		$local_base  = pathinfo( $local_zip, PATHINFO_FILENAME );

		if ( '' === $remote_base || '' === $local_base || $remote_ext !== $local_ext || 0 !== strpos( $local_base, $remote_base ) ) {
			return '';
		}

		$suffix = substr( $local_base, strlen( $remote_base ) );
		if ( ! is_string( $suffix ) || '' === $suffix || ! preg_match( '/^_[A-Za-z0-9_-]+$/', $suffix ) ) {
			return '';
		}

		return $suffix;
	}

	/**
	 * Transform a multipart artifact basename for the active transfer context.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename                 Artifact basename.
	 * @param string $transfer_context         `migration` or `restore`.
	 * @param string $import_prefix            Prefix used for migration imports.
	 * @param string $restore_collision_suffix Restore collision suffix, if any.
	 * @return string
	 */
	private function transform_multipart_artifact_filename( $filename, $transfer_context, $import_prefix, $restore_collision_suffix ) {
		$filename                 = $this->sanitize_filename_basename( (string) $filename );
		$transfer_context         = $this->sanitize_transfer_context( $transfer_context );
		$import_prefix            = (string) $import_prefix;
		$restore_collision_suffix = (string) $restore_collision_suffix;

		if ( '' === $filename ) {
			return '';
		}

		if ( 'migration' === $transfer_context ) {
			return $this->prefix_imported_filename( $filename, $import_prefix ? $import_prefix : 'imported_' );
		}

		if ( '' !== $restore_collision_suffix ) {
			return $this->append_suffix_to_backup_basename( $filename, $restore_collision_suffix );
		}

		return $filename;
	}

	/**
	 * Start a new remote import job.
	 *
	 * Creates an initial job state and returns identifiers for async processing.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url              Remote .zip URL.
	 * @param string $transfer_context Transfer context: `migration` or `restore`.
	 * @return array|WP_Error
	 */
	public function start_job( $url, $transfer_context = 'migration' ) {
		$url_raw          = (string) $url;
		$transfer_context = $this->sanitize_transfer_context( $transfer_context );
		$sftp             = null;
		$chain_queue = array();

		if ( $this->is_sftp_reference( $url_raw ) ) {
			$sftp = $this->parse_sftp_reference( $url_raw );
			if ( is_wp_error( $sftp ) ) {
				return $sftp;
			}
			$url = $url_raw; // Keep original reference string (do not normalize).
		} else {
			$url = $this->sanitize_and_validate_url( $url_raw );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$chain_queue = $this->build_chain_queue_entries_from_url( $url );
			$url = $this->remove_chain_query_arg( $url );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();

		$job_id = wp_generate_uuid4();
		$mode   = ( is_array( $sftp ) )
			? ( preg_match( '/\.parts\.json$/i', (string) $sftp['filename'] ) ? 'sftp_multipart_meta' : 'sftp_zip' )
			: $this->detect_import_mode_from_url( $url );

		if ( ! empty( $chain_queue ) ) {
			$normalized_queue = array();
			foreach ( $chain_queue as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$entry_url = isset( $entry['url'] ) ? $this->sanitize_and_validate_url( (string) $entry['url'] ) : '';
				if ( is_wp_error( $entry_url ) || '' === $entry_url ) {
					continue;
				}
				$entry_filename = $this->build_destination_filename( $backup_dir, (string) $entry_url, $transfer_context );
				if ( is_wp_error( $entry_filename ) ) {
					continue;
				}
				$entry_mode = $this->detect_import_mode_from_url( (string) $entry_url );
				$parsed_entry = wp_parse_url( (string) $entry_url );
				$entry_path   = is_array( $parsed_entry ) && ! empty( $parsed_entry['path'] ) ? (string) $parsed_entry['path'] : '';
				$entry_remote_basename = $this->sanitize_filename_basename( wp_basename( $entry_path ) );
				$normalized_queue[] = array(
					'url'             => (string) $entry_url,
					'filename'        => (string) $entry_filename,
					'mode'            => (string) $entry_mode,
					'remote_basename' => (string) $entry_remote_basename,
				);
			}
			$chain_queue = $normalized_queue;
			if ( count( $chain_queue ) <= 1 ) {
				$chain_queue = array();
			}
		}

		$filename = ( is_array( $sftp ) )
			? $this->build_destination_filename_from_basename( $backup_dir, (string) $sftp['filename'], $transfer_context )
			: $this->build_destination_filename( $backup_dir, $url, $transfer_context );
		if ( is_wp_error( $filename ) ) {
			return $filename;
		}

		if ( ! empty( $chain_queue ) ) {
			$first_entry = $chain_queue[0];
			$url = isset( $first_entry['url'] ) ? (string) $first_entry['url'] : $url;
			$filename = isset( $first_entry['filename'] ) ? $this->sanitize_filename_basename( (string) $first_entry['filename'] ) : $filename;
			$mode = isset( $first_entry['mode'] ) ? (string) $first_entry['mode'] : $mode;
		}

		if ( 'restore' === $transfer_context ) {
			$vr = $this->validate_restore_transfer_basename( $filename );
			if ( is_wp_error( $vr ) ) {
				return $vr;
			}
			if ( ! empty( $chain_queue ) ) {
				foreach ( $chain_queue as $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$chain_fn = isset( $entry['filename'] ) ? (string) $entry['filename'] : '';
					$vr_chain = $this->validate_restore_transfer_basename( $chain_fn );
					if ( is_wp_error( $vr_chain ) ) {
						return $vr_chain;
					}
				}
			}
		}

		$queue_has_multipart = false;
		if ( ! empty( $chain_queue ) ) {
			foreach ( $chain_queue as $entry ) {
				$entry_mode = isset( $entry['mode'] ) ? (string) $entry['mode'] : '';
				if ( 'multipart_meta' === $entry_mode ) {
					$queue_has_multipart = true;
					break;
				}
			}
		}
		// Progress UI fields (used by Migration tab poller to show "Downloading i of N...").
		$remote_basename = '';
		$file_total      = 1;
		if ( is_array( $sftp ) ) {
			$remote_basename = isset( $sftp['filename'] ) ? (string) $sftp['filename'] : '';
			$file_total      = isset( $sftp['artifacts'] ) && is_array( $sftp['artifacts'] ) ? count( $sftp['artifacts'] ) : 1;
		} elseif ( ! empty( $chain_queue ) ) {
			$first_entry = $chain_queue[0];
			$remote_basename = isset( $first_entry['remote_basename'] ) ? (string) $first_entry['remote_basename'] : '';
			$file_total = count( $chain_queue );
		} else {
			$parsed = wp_parse_url( $url );
			$path   = is_array( $parsed ) && ! empty( $parsed['path'] ) ? (string) $parsed['path'] : '';
			$remote_basename = $this->sanitize_filename_basename( wp_basename( $path ) );
		}
		if ( $file_total <= 0 ) {
			$file_total = 1;
		}

		// When importing multipart archives for Migration, use a per-job imported prefix so meta+parts
		// stay consistent and avoid collisions. Restore transfers keep the original archive naming and
		// only apply a collision suffix when the chosen metadata filename was already taken.
		$import_prefix             = '';
		$restore_collision_suffix  = '';
		$has_multipart_artifacts   = ( 'multipart_meta' === $mode || 'sftp_multipart_meta' === $mode || $queue_has_multipart );
		if ( 'migration' === $transfer_context ) {
			$import_prefix = 'imported_';
			if ( $has_multipart_artifacts ) {
				$short         = substr( (string) $job_id, 0, 8 );
				$import_prefix = 'imported_' . $short . '_';
			}
		} elseif ( $has_multipart_artifacts ) {
			$restore_collision_suffix = $this->extract_restore_multipart_collision_suffix( $remote_basename, $filename );
		}

		$state = array(
			'id'                       => $job_id,
			'url'                      => $url,
			'filename'                 => $filename,
			'mode'                     => $mode,
			'transfer_context'         => $transfer_context,
			'import_prefix'            => $import_prefix,
			'restore_collision_suffix' => $restore_collision_suffix,
			'file_total'               => $file_total,
			'file_index'               => 1,
			'current_filename'         => $remote_basename ? $remote_basename : $filename,
			'current_file_bytes'       => 0,
			'total_files_bytes'        => 0,
			'status'                   => 'starting',
			'progress'                 => 0,
			'bytes_received'           => 0,
			'total_bytes'              => 0,
			'started_at'               => time(),
			'last_update'              => time(),
			'message'                  => __( 'Starting download', 'admin-site-enhancements' ),
		);
		if ( is_array( $sftp ) ) {
			$state['sftp'] = $sftp;
		}
		if ( ! empty( $chain_queue ) ) {
			$state['chain_queue'] = $chain_queue;
			$state['queue_index'] = 0;
			$state['queue_total'] = count( $chain_queue );
		}

		$this->save_state( $job_id, $state, $backup_dir );

		$this->logger->log(
			'migration',
			'info',
			__( 'Remote import from URL started', 'admin-site-enhancements' ),
			array(
				'job_id'           => $job_id,
				'url'              => ( is_array( $sftp ) ) ? 'asenha-sftp://(redacted)' : $url,
				'filename'         => $filename,
				'transfer_context' => $transfer_context,
			)
		);

		return array(
			'job_id'   => $job_id,
			'filename' => $filename,
		);
	}

	/**
	 * Process an existing job (download remote URL into backup directory).
	 *
	 * Intended for a loopback async request or a browser-driven stepper tick.
	 * Range downloads are time-boxed so one PHP request does not occupy a serialized
	 * runtime (WordPress Studio) for the entire archive.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id      Job ID (UUID).
	 * @param bool   $allow_spawn Whether a follow-up loopback may be spawned after a pause.
	 * @return bool True on completion (including failed or paused), false if job missing.
	 */
	public function process_job( $job_id, $allow_spawn = true ) {
		$job_id = (string) $job_id;
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			return false;
		}

		$this->allow_spawn = (bool) $allow_spawn;
		$this->begin_request_budget();

		$backup_dir = $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();

		$state = $this->get_state( $job_id, $backup_dir );
		if ( ! is_array( $state ) ) {
			return false;
		}

		if ( ! $this->acquire_worker_lock( $job_id, $state ) ) {
			return true;
		}

		$queue = isset( $state['chain_queue'] ) && is_array( $state['chain_queue'] )
			? array_values( $state['chain_queue'] )
			: array();
		$transfer_context = isset( $state['transfer_context'] ) ? $this->sanitize_transfer_context( (string) $state['transfer_context'] ) : 'migration';
		if ( ! empty( $queue ) ) {
			$queue_count = count( $queue );
			$queue_index = isset( $state['queue_index'] ) ? (int) $state['queue_index'] : 0;
			if ( $queue_index < 0 ) {
				$queue_index = 0;
			}
			if ( $queue_index >= $queue_count ) {
				$queue_index = $queue_count - 1;
			}

			while ( $queue_index < $queue_count ) {
				if ( $this->should_pause_download() && $queue_index > 0 ) {
					return true;
				}
				if ( ! $this->activate_chain_queue_entry( $job_id, $backup_dir, $queue, $queue_index, $transfer_context ) ) {
					$this->fail_job( $job_id, $backup_dir, __( 'Invalid chain entry.', 'admin-site-enhancements' ) );
					return true;
				}

				$this->process_single_job_entry( $job_id, $backup_dir );

				$state_after = $this->get_state( $job_id, $backup_dir );
				if ( ! is_array( $state_after ) ) {
					return false;
				}

				$status_after = isset( $state_after['status'] ) ? (string) $state_after['status'] : '';
				if ( 'failed' === $status_after ) {
					return true;
				}
				if ( 'completed' !== $status_after ) {
					return true;
				}

				$queue_index++;
				if ( $queue_index < $queue_count ) {
					$this->update_job_status(
						$job_id,
						$backup_dir,
						array(
							'queue_index'       => $queue_index,
							'file_total'        => $queue_count,
							'file_index'        => 1 + $queue_index,
							'status'            => 'starting',
							'current_step'      => 'downloading',
							'message'           => __( 'Starting download', 'admin-site-enhancements' ),
							'progress'          => 0,
							'bytes_received'    => 0,
							'total_bytes'       => 0,
							'total_files_bytes' => 0,
							'current_file_bytes'=> 0,
						)
					);
					continue;
				}

				return true;
			}

			return true;
		}

		return $this->process_single_job_entry( $job_id, $backup_dir );
	}

	/**
	 * Process the currently active import job entry.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID (UUID).
	 * @param string $backup_dir Backup directory.
	 * @return bool True on completion (including failed), false if job missing.
	 */
	private function process_single_job_entry( $job_id, $backup_dir ) {
		$state = $this->get_state( $job_id, $backup_dir );
		if ( ! is_array( $state ) ) {
			return false;
		}

		$url      = isset( $state['url'] ) ? (string) $state['url'] : '';
		$filename = isset( $state['filename'] ) ? $this->sanitize_filename_basename( (string) $state['filename'] ) : '';
		$mode     = isset( $state['mode'] ) ? (string) $state['mode'] : 'zip';
		$transfer_context = isset( $state['transfer_context'] ) ? $this->sanitize_transfer_context( (string) $state['transfer_context'] ) : 'migration';
		$prefix   = isset( $state['import_prefix'] ) ? (string) $state['import_prefix'] : '';
		$restore_collision_suffix = isset( $state['restore_collision_suffix'] ) ? (string) $state['restore_collision_suffix'] : '';
		$sftp     = ( isset( $state['sftp'] ) && is_array( $state['sftp'] ) ) ? $state['sftp'] : null;
		$queue_total = isset( $state['queue_total'] ) ? (int) $state['queue_total'] : 0;
		$queue_index = isset( $state['queue_index'] ) ? (int) $state['queue_index'] : 0;
		$display_file_total = ( $queue_total > 1 ) ? $queue_total : 1;
		$display_file_index = ( $queue_total > 1 ) ? ( 1 + max( 0, $queue_index ) ) : 1;
		$display_current_filename = isset( $state['current_filename'] ) ? $this->sanitize_filename_basename( (string) $state['current_filename'] ) : '';
		if ( '' === $display_current_filename ) {
			$display_current_filename = $filename;
		}
		if ( empty( $url ) || empty( $filename ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Invalid job configuration.', 'admin-site-enhancements' ) );
			return true;
		}

		if ( 'sftp_multipart_meta' === $mode && is_array( $sftp ) ) {
			return $this->process_sftp_multipart_meta_job( $job_id, $backup_dir, $sftp, $filename, $transfer_context, $prefix, $restore_collision_suffix );
		}

		if ( 'sftp_zip' === $mode && is_array( $sftp ) ) {
			return $this->process_sftp_zip_job( $job_id, $backup_dir, $sftp, $filename, $prefix );
		}

		if ( 'multipart_meta' === $mode ) {
			return $this->process_multipart_meta_job( $job_id, $backup_dir, $url, $filename, $transfer_context, $prefix, $restore_collision_suffix );
		}

		$final_path = trailingslashit( $backup_dir ) . $filename;
		$part_path  = trailingslashit( $backup_dir ) . 'temp_import_url_' . sanitize_file_name( $job_id ) . '.zip.part';

		// If final already exists, mark as completed.
		if ( file_exists( $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$state['status']   = 'completed';
			$state['progress'] = 100;
			$state['message']  = __( 'Download completed', 'admin-site-enhancements' );
			$state['last_update'] = time();
			$this->save_state( $job_id, $state, $backup_dir );
			return true;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'      => 'downloading',
			'current_step'=> 'downloading',
			'message'     => __( 'Downloading archive', 'admin-site-enhancements' ),
			'file_total'       => $display_file_total,
			'file_index'       => $display_file_index,
			'current_filename' => $display_current_filename,
		) );

		$total_bytes = isset( $state['total_bytes'] ) ? (int) $state['total_bytes'] : 0;
		if ( $total_bytes <= 0 ) {
			$total_bytes = $this->detect_total_bytes( $url );
			if ( $total_bytes > 0 ) {
				$this->update_job_status( $job_id, $backup_dir, array(
					'total_bytes'       => $total_bytes,
					'total_files_bytes' => $total_bytes,
					'current_file_bytes'=> $total_bytes,
				) );
			}
		}

		// Resume if a partial file exists.
		$bytes_received = 0;
		if ( file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$bytes_received = (int) filesize( $part_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $bytes_received < 0 ) {
				$bytes_received = 0;
			}
		}

		if ( array_key_exists( 'supports_range', $state ) ) {
			$supports_range = (bool) $state['supports_range'];
		} else {
			$supports_range = $this->supports_range_requests( $url );
			$this->update_job_status(
				$job_id,
				$backup_dir,
				array(
					'supports_range' => $supports_range,
				)
			);
		}

		// If we have a partial file but the server doesn't support range, restart.
		if ( $bytes_received > 0 && ! $supports_range ) {
			wp_delete_file( $part_path );
			$bytes_received = 0;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'bytes_received' => $bytes_received,
			'progress'       => $this->calculate_progress( $bytes_received, $total_bytes ),
		) );

		// If no range support, do a streamed download (no incremental progress).
		if ( ! $supports_range ) {
			$tmp_path = $part_path;
			$this->pulse_import_url_download_progress( $job_id, $backup_dir );

			$response = $this->http_request_for_url_import(
				$url,
				array(
					'timeout'     => self::URL_IMPORT_STREAM_HTTP_TIMEOUT,
					'redirection' => 3,
					'sslverify'   => true,
					'stream'      => true,
					'filename'    => $tmp_path,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->fail_job( $job_id, $backup_dir, $response->get_error_message() );
				wp_delete_file( $tmp_path );
				return true;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				$this->fail_job( $job_id, $backup_dir, $this->get_unexpected_download_response_message( $response ) );
				wp_delete_file( $tmp_path );
				return true;
			}

			$downloaded = file_exists( $tmp_path ) ? (int) filesize( $tmp_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

			$this->finalize_download( $job_id, $backup_dir, $tmp_path, $final_path, $downloaded, $total_bytes );
			return true;
		}

		// Range-based chunked download.
		$file_mode   = ( $bytes_received > 0 ) ? 'ab' : 'wb';
		$file_handle = fopen( $part_path, $file_mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $file_handle ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Failed to write to destination file.', 'admin-site-enhancements' ) );
			return true;
		}

		$offset = $bytes_received;
		$chunk  = (int) $this->chunk_bytes;
		if ( $chunk <= 0 ) {
			$chunk = 2097152;
		}

		while ( true ) {
			if ( $total_bytes > 0 && $offset >= $total_bytes ) {
				break;
			}

			if ( $this->should_pause_download() ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->update_job_status(
					$job_id,
					$backup_dir,
					array(
						'status'         => 'downloading',
						'current_step'   => 'downloading',
						'bytes_received' => $offset,
						'progress'       => $this->calculate_progress( $offset, $total_bytes ),
						'message'        => __( 'Downloading archive', 'admin-site-enhancements' ),
					)
				);
				return true;
			}

			$end = $offset + $chunk - 1;
			if ( $total_bytes > 0 ) {
				$end = min( $end, $total_bytes - 1 );
			}

			$this->pulse_import_url_download_progress( $job_id, $backup_dir );

			$response = $this->http_request_for_url_import(
				$url,
				array(
					'timeout'     => self::URL_IMPORT_RANGE_HTTP_TIMEOUT,
					'redirection' => 3,
					'sslverify'   => true,
					'headers'     => array(
						'Range' => 'bytes=' . $offset . '-' . $end,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->fail_job( $job_id, $backup_dir, $response->get_error_message() );
				wp_delete_file( $part_path );
				return true;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );

			if ( 206 !== $code && 200 !== $code ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->fail_job( $job_id, $backup_dir, $this->get_unexpected_download_response_message( $response ) );
				wp_delete_file( $part_path );
				return true;
			}

			if ( empty( $body ) ) {
				// No body returned. If total is unknown, treat as done when server returns empty.
				break;
			}

			// Safety: if server ignored Range and returned a large body, fall back to streaming.
			if ( 200 === $code && strlen( $body ) > ( $chunk + 1024 ) ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_delete_file( $part_path );

				$this->update_job_status( $job_id, $backup_dir, array(
					'bytes_received' => 0,
					'progress'       => 0,
					'message'        => __( 'Downloading archive', 'admin-site-enhancements' ),
				) );

				$this->pulse_import_url_download_progress( $job_id, $backup_dir );

				$response = $this->http_request_for_url_import(
					$url,
					array(
						'timeout'     => self::URL_IMPORT_STREAM_HTTP_TIMEOUT,
						'redirection' => 3,
						'sslverify'   => true,
						'stream'      => true,
						'filename'    => $part_path,
					)
				);

				if ( is_wp_error( $response ) ) {
					$this->fail_job( $job_id, $backup_dir, $response->get_error_message() );
					wp_delete_file( $part_path );
					return true;
				}

				$downloaded = file_exists( $part_path ) ? (int) filesize( $part_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$this->finalize_download( $job_id, $backup_dir, $part_path, $final_path, $downloaded, $total_bytes );
				return true;
			}

			$written = fwrite( $file_handle, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === $written || 0 === $written ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->fail_job( $job_id, $backup_dir, __( 'Failed to write downloaded data.', 'admin-site-enhancements' ) );
				wp_delete_file( $part_path );
				return true;
			}

			$offset += (int) $written;
			$this->chunks_this_request++;

			$this->update_job_status( $job_id, $backup_dir, array(
				'bytes_received' => $offset,
				'progress'       => $this->calculate_progress( $offset, $total_bytes ),
				'message'        => __( 'Downloading archive', 'admin-site-enhancements' ),
			) );
			$this->refresh_import_url_worker_lock();

			// If total is unknown and the response body was smaller than chunk, assume done.
			if ( $total_bytes <= 0 && (int) $written < $chunk ) {
				break;
			}

			// If the server returned 200 for a ranged request, it may indicate completion for small files.
			if ( 200 === $code ) {
				break;
			}
		}

		fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$downloaded = file_exists( $part_path ) ? (int) filesize( $part_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		$this->finalize_download( $job_id, $backup_dir, $part_path, $final_path, $downloaded, $total_bytes );

		return true;
	}

	/**
	 * Activate a queue entry for chain-aware imports.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $backup_dir Backup directory.
	 * @param array  $queue            Queue entries.
	 * @param int    $queue_index      Current queue index.
	 * @param string $transfer_context Transfer context.
	 * @return bool
	 */
	private function activate_chain_queue_entry( $job_id, $backup_dir, $queue, $queue_index, $transfer_context = 'migration' ) {
		$queue            = is_array( $queue ) ? array_values( $queue ) : array();
		$queue_index      = (int) $queue_index;
		$transfer_context = $this->sanitize_transfer_context( $transfer_context );
		if ( empty( $queue ) || $queue_index < 0 || $queue_index >= count( $queue ) ) {
			return false;
		}

		$entry = $queue[ $queue_index ];
		if ( ! is_array( $entry ) ) {
			return false;
		}

		$entry_url = isset( $entry['url'] ) ? $this->sanitize_and_validate_url( (string) $entry['url'] ) : '';
		if ( is_wp_error( $entry_url ) || '' === $entry_url ) {
			return false;
		}

		$entry_filename = isset( $entry['filename'] ) ? $this->sanitize_filename_basename( (string) $entry['filename'] ) : '';
		if ( '' === $entry_filename ) {
			$entry_filename = $this->build_destination_filename( $backup_dir, (string) $entry_url, $transfer_context );
			if ( is_wp_error( $entry_filename ) ) {
				return false;
			}
			$entry_filename = $this->sanitize_filename_basename( (string) $entry_filename );
		}
		if ( '' === $entry_filename ) {
			return false;
		}

		$entry_mode = isset( $entry['mode'] ) ? (string) $entry['mode'] : '';
		if ( '' === $entry_mode ) {
			$entry_mode = $this->detect_import_mode_from_url( (string) $entry_url );
		}

		$current_filename = isset( $entry['remote_basename'] ) ? $this->sanitize_filename_basename( (string) $entry['remote_basename'] ) : '';
		if ( '' === $current_filename ) {
			$parsed = wp_parse_url( (string) $entry_url );
			$path   = is_array( $parsed ) && ! empty( $parsed['path'] ) ? (string) $parsed['path'] : '';
			$current_filename = $this->sanitize_filename_basename( wp_basename( $path ) );
		}

		$this->update_job_status(
			$job_id,
			$backup_dir,
			array(
				'url'              => (string) $entry_url,
				'filename'         => (string) $entry_filename,
				'mode'             => (string) $entry_mode,
				'queue_index'      => $queue_index,
				'queue_total'      => count( $queue ),
				'file_total'       => count( $queue ),
				'file_index'       => 1 + $queue_index,
				'current_filename' => '' !== $current_filename ? $current_filename : $entry_filename,
			)
		);

		return true;
	}

	/**
	 * Detect import mode from URL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url URL.
	 * @return string 'zip' or 'multipart_meta'.
	 */
	private function detect_import_mode_from_url( $url ) {
		$url  = (string) $url;
		$path = '';
		$parsed = wp_parse_url( $url );
		if ( is_array( $parsed ) && isset( $parsed['path'] ) ) {
			$path = (string) $parsed['path'];
		}
		$path = strtolower( $path );
		if ( preg_match( '/\.parts\.json$/', $path ) ) {
			return 'multipart_meta';
		}
		return 'zip';
	}

	/**
	 * Remove chain descriptor query arg from URL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function remove_chain_query_arg( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return '';
		}
		return esc_url_raw( remove_query_arg( 'asenha_chain', $url ) );
	}

	/**
	 * Build queue entries from chain metadata in URL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Input URL.
	 * @return array<int,array<string,string>>
	 */
	private function build_chain_queue_entries_from_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return array();
		}

		$archives = $this->extract_chain_archive_filenames_from_url( $url );
		if ( count( $archives ) <= 1 ) {
			return array();
		}

		$parsed = wp_parse_url( $url );
		$path   = is_array( $parsed ) && ! empty( $parsed['path'] ) ? (string) $parsed['path'] : '';
		$clicked_basename = $this->sanitize_filename_basename( wp_basename( $path ) );
		if ( '' === $clicked_basename ) {
			return array();
		}

		// The clicked URL should always be the baseline (first item) for this chain token.
		if ( $clicked_basename !== $archives[0] ) {
			return array();
		}

		$dir_url = $this->get_url_directory( $url );
		if ( is_wp_error( $dir_url ) ) {
			return array();
		}

		$entries = array();
		foreach ( $archives as $archive_filename ) {
			$archive_filename = $this->sanitize_filename_basename( (string) $archive_filename );
			if ( ! $this->is_logical_archive_basename( $archive_filename ) ) {
				return array();
			}

			$entry_url = trailingslashit( (string) $dir_url ) . rawurlencode( $archive_filename );
			$entry_url = $this->sanitize_and_validate_url( $entry_url );
			if ( is_wp_error( $entry_url ) || '' === $entry_url ) {
				return array();
			}

			$entries[] = array(
				'url'             => (string) $entry_url,
				'mode'            => $this->detect_import_mode_from_url( (string) $entry_url ),
				'remote_basename' => $archive_filename,
			);
		}

		return $entries;
	}

	/**
	 * Extract ordered chain archive basenames from URL metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url URL that may contain asenha_chain token.
	 * @return array<int,string>
	 */
	private function extract_chain_archive_filenames_from_url( $url ) {
		$parsed = wp_parse_url( (string) $url );
		if ( ! is_array( $parsed ) || empty( $parsed['query'] ) ) {
			return array();
		}

		$query = array();
		parse_str( (string) $parsed['query'], $query );
		$token = isset( $query['asenha_chain'] ) ? $query['asenha_chain'] : '';
		if ( is_array( $token ) ) {
			$token = reset( $token );
		}
		$token = sanitize_text_field( (string) $token );
		$token = preg_replace( '/[^A-Za-z0-9\-_]/', '', $token );
		$token = (string) $token;
		if ( '' === $token ) {
			return array();
		}

		$decoded = $this->base64url_decode( $token );
		if ( false === $decoded || '' === $decoded ) {
			return array();
		}

		$data = json_decode( (string) $decoded, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		$archives = isset( $data['archives'] ) && is_array( $data['archives'] ) ? $data['archives'] : array();
		if ( empty( $archives ) ) {
			return array();
		}

		$max_items = 32;
		$clean     = array();
		$seen      = array();
		foreach ( $archives as $filename ) {
			$filename = $this->sanitize_filename_basename( (string) $filename );
			if ( ! $this->is_logical_archive_basename( $filename ) ) {
				continue;
			}
			if ( isset( $seen[ $filename ] ) ) {
				continue;
			}
			$clean[] = $filename;
			$seen[ $filename ] = true;
			if ( count( $clean ) >= $max_items ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Check whether a basename is a logical backup archive.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Basename.
	 * @return bool
	 */
	private function is_logical_archive_basename( $filename ) {
		$filename = $this->sanitize_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return false;
		}
		if ( preg_match( '/\.parts\.json$/i', $filename ) ) {
			return true;
		}
		if ( preg_match( '/\.zip$/i', $filename ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Process an SFTP ZIP job (download a single remote ZIP file).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id     Job ID.
	 * @param string $backup_dir Backup directory.
	 * @param array  $sftp       Parsed SFTP reference.
	 * @param string $filename   Local destination filename (basename).
	 * @param string $import_prefix Imported prefix (kept for parity with multipart; zip uses imported_).
	 * @return bool True when job completed (including failed), false when job missing.
	 */
	private function process_sftp_zip_job( $job_id, $backup_dir, $sftp, $filename, $import_prefix ) {
		$job_id     = (string) $job_id;
		$backup_dir = (string) $backup_dir;
		$filename   = $this->sanitize_filename_basename( (string) $filename );
		$sftp       = is_array( $sftp ) ? $sftp : array();

		if ( empty( $job_id ) || empty( $backup_dir ) || empty( $filename ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Invalid job configuration.', 'admin-site-enhancements' ) );
			return true;
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'SFTP client is not available.', 'admin-site-enhancements' ) );
			return true;
		}

		$host       = isset( $sftp['host'] ) ? (string) $sftp['host'] : '';
		$port       = isset( $sftp['port'] ) ? (int) $sftp['port'] : 22;
		$username   = isset( $sftp['username'] ) ? (string) $sftp['username'] : '';
		$password   = isset( $sftp['password'] ) ? (string) $sftp['password'] : '';
		$remote_dir = isset( $sftp['path'] ) ? (string) $sftp['path'] : '/';
		$remote_name = isset( $sftp['filename'] ) ? $this->sanitize_filename_basename( (string) $sftp['filename'] ) : '';

		if ( '' === $host || '' === $username || '' === $password || '' === $remote_name ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Invalid SFTP configuration.', 'admin-site-enhancements' ) );
			return true;
		}
		if ( $port <= 0 || $port > 65535 ) {
			$port = 22;
		}

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$ok     = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $ok ) ) {
			$this->fail_job( $job_id, $backup_dir, $ok->get_error_message() );
			return true;
		}

		$remote_path = ( '/' === $remote_dir ) ? ( '/' . $remote_name ) : ( rtrim( $remote_dir, '/' ) . '/' . $remote_name );
		$stat        = $client->stat_file( $remote_path );
		if ( is_wp_error( $stat ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Remote file not found.', 'admin-site-enhancements' ) );
			return true;
		}
		$total_bytes = isset( $stat['size'] ) ? max( 0, (int) $stat['size'] ) : 0;

		$final_path = trailingslashit( $backup_dir ) . $filename;
		$part_path  = trailingslashit( $backup_dir ) . 'temp_import_sftp_' . sanitize_file_name( $job_id ) . '.zip.part';

		// If final already exists, mark as completed.
		if ( file_exists( $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$vr_exist = $this->validate_job_restore_basename_before_complete( $job_id, $backup_dir, $final_path );
			if ( is_wp_error( $vr_exist ) ) {
				$this->fail_job( $job_id, $backup_dir, $vr_exist->get_error_message() );
				return true;
			}
			$this->update_job_status( $job_id, $backup_dir, array(
				'status'      => 'completed',
				'progress'    => 100,
				'message'     => __( 'Download completed', 'admin-site-enhancements' ),
				'last_update' => time(),
			) );
			return true;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'            => 'downloading',
			'current_step'      => 'downloading',
			'message'           => __( 'Downloading archive', 'admin-site-enhancements' ),
			'file_total'        => 1,
			'file_index'        => 1,
			'current_filename'  => $remote_name,
			'total_bytes'       => $total_bytes,
			'total_files_bytes' => $total_bytes,
			'current_file_bytes'=> $total_bytes,
		) );

		$bytes_received = 0;
		if ( file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$bytes_received = (int) filesize( $part_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $bytes_received < 0 ) {
				$bytes_received = 0;
			}
		}

		while ( $total_bytes <= 0 || $bytes_received < $total_bytes ) {
			$res = $client->download_file_chunked( $remote_path, $part_path, $bytes_received, $this->chunk_bytes, 20 );
			if ( is_wp_error( $res ) ) {
				$this->fail_job( $job_id, $backup_dir, $res->get_error_message() );
				return true;
			}
			$bytes_received = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : $bytes_received;

			$this->update_job_status( $job_id, $backup_dir, array(
				'bytes_received' => $bytes_received,
				'progress'       => $this->calculate_progress( $bytes_received, $total_bytes ),
				'last_update'    => time(),
			) );

			if ( ! empty( $res['done'] ) ) {
				break;
			}
		}

		// Finalize download.
		if ( file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @rename( $part_path, $final_path ) ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Failed to finalize downloaded file.', 'admin-site-enhancements' ) );
				return true;
			}
		}

		$vr_sftp_zip = $this->validate_job_restore_basename_before_complete( $job_id, $backup_dir, $final_path );
		if ( is_wp_error( $vr_sftp_zip ) ) {
			wp_delete_file( $final_path );
			$this->fail_job( $job_id, $backup_dir, $vr_sftp_zip->get_error_message() );
			return true;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'           => 'completed',
			'progress'         => 100,
			'bytes_received'   => $bytes_received,
			'total_bytes'      => $total_bytes,
			'total_files_bytes'=> $total_bytes,
			'message'          => __( 'Download completed', 'admin-site-enhancements' ),
			'success_message'  => __( 'Archive downloaded successfully.', 'admin-site-enhancements' ),
			'filename'         => $filename,
		) );

		$this->logger->log(
			'migration',
			'completed',
			__( 'Remote import from SFTP completed', 'admin-site-enhancements' ),
			array(
				'job_id'   => $job_id,
				'filename' => $filename,
			)
		);

		return true;
	}

	/**
	 * Process an SFTP multipart meta job (download meta + all parts).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id
	 * @param string $backup_dir
	 * @param array  $sftp
	 * @param string $meta_filename Local meta filename (basename).
	 * @param string $transfer_context         Transfer context.
	 * @param string $import_prefix            Imported prefix to apply consistently.
	 * @param string $restore_collision_suffix Restore collision suffix for multipart restore transfers.
	 * @return bool True when job completed (including failed), false when job missing.
	 */
	private function process_sftp_multipart_meta_job( $job_id, $backup_dir, $sftp, $meta_filename, $transfer_context, $import_prefix, $restore_collision_suffix ) {
		$job_id                   = (string) $job_id;
		$backup_dir               = (string) $backup_dir;
		$meta_filename            = $this->sanitize_filename_basename( (string) $meta_filename );
		$transfer_context         = $this->sanitize_transfer_context( $transfer_context );
		$import_prefix            = (string) $import_prefix;
		$restore_collision_suffix = (string) $restore_collision_suffix;
		$sftp                     = is_array( $sftp ) ? $sftp : array();

		if ( empty( $meta_filename ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Invalid job configuration.', 'admin-site-enhancements' ) );
			return true;
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'SFTP client is not available.', 'admin-site-enhancements' ) );
			return true;
		}

		$host       = isset( $sftp['host'] ) ? (string) $sftp['host'] : '';
		$port       = isset( $sftp['port'] ) ? (int) $sftp['port'] : 22;
		$username   = isset( $sftp['username'] ) ? (string) $sftp['username'] : '';
		$password   = isset( $sftp['password'] ) ? (string) $sftp['password'] : '';
		$remote_dir = isset( $sftp['path'] ) ? (string) $sftp['path'] : '/';
		$meta_remote_name = isset( $sftp['filename'] ) ? $this->sanitize_filename_basename( (string) $sftp['filename'] ) : '';

		if ( '' === $host || '' === $username || '' === $password || '' === $meta_remote_name ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Invalid SFTP configuration.', 'admin-site-enhancements' ) );
			return true;
		}
		if ( $port <= 0 || $port > 65535 ) {
			$port = 22;
		}

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$ok     = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $ok ) ) {
			$this->fail_job( $job_id, $backup_dir, $ok->get_error_message() );
			return true;
		}

		$final_meta_filename = ( 'migration' === $transfer_context )
			? $this->transform_multipart_artifact_filename( $meta_filename, $transfer_context, $import_prefix, $restore_collision_suffix )
			: $meta_filename;
		$final_meta_path     = trailingslashit( $backup_dir ) . $final_meta_filename;

		$meta_remote_path = ( '/' === $remote_dir ) ? ( '/' . $meta_remote_name ) : ( rtrim( $remote_dir, '/' ) . '/' . $meta_remote_name );
		$meta_stat        = $client->stat_file( $meta_remote_path );
		$meta_expected_size = is_wp_error( $meta_stat ) ? 0 : ( isset( $meta_stat['size'] ) ? (int) $meta_stat['size'] : 0 );

		// Step 1: download meta.
		$this->update_job_status( $job_id, $backup_dir, array(
			'status'       => 'downloading',
			'current_step' => 'downloading_meta',
			'message'      => __( 'Downloading metadata', 'admin-site-enhancements' ),
			'file_total'        => 1,
			'file_index'        => 1,
			'current_filename'  => $meta_remote_name ? $meta_remote_name : $meta_filename,
			'current_file_bytes'=> ( $meta_expected_size > 0 ) ? $meta_expected_size : 0,
		) );

		$meta_part_path = trailingslashit( $backup_dir ) . 'temp_import_sftp_' . sanitize_file_name( $job_id ) . '.meta.part';
		$meta_bytes     = 0;
		if ( file_exists( $meta_part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$meta_bytes = (int) filesize( $meta_part_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $meta_bytes < 0 ) {
				$meta_bytes = 0;
			}
		}
		while ( $meta_expected_size <= 0 || $meta_bytes < $meta_expected_size ) {
			$res = $client->download_file_chunked( $meta_remote_path, $meta_part_path, $meta_bytes, $this->chunk_bytes, 20 );
			if ( is_wp_error( $res ) ) {
				$this->fail_job( $job_id, $backup_dir, $res->get_error_message() );
				return true;
			}
			$meta_bytes = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : $meta_bytes;
			if ( ! empty( $res['done'] ) ) {
				break;
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $meta_part_path, $final_meta_path ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Failed to finalize downloaded metadata.', 'admin-site-enhancements' ) );
			return true;
		}

		// Parse and validate meta JSON.
		$content = file_get_contents( $final_meta_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content || '' === $content ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata is empty.', 'admin-site-enhancements' ) );
			return true;
		}
		$meta = json_decode( $content, true );
		if ( ! is_array( $meta ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata is invalid.', 'admin-site-enhancements' ) );
			return true;
		}
		if ( empty( $meta['original_zip_name'] ) || empty( $meta['total_bytes'] ) || empty( $meta['part_bytes'] ) || empty( $meta['parts'] ) || ! is_array( $meta['parts'] ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata is missing required fields.', 'admin-site-enhancements' ) );
			return true;
		}

		$total_bytes = (int) $meta['total_bytes'];
		if ( $total_bytes <= 0 ) {
			$total_bytes = 0;
		}

		// Rewrite metadata to the final local filenames used by this transfer context.
		$original_zip_name = $this->sanitize_filename_basename( (string) $meta['original_zip_name'] );
		if ( empty( $original_zip_name ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains an invalid ZIP name.', 'admin-site-enhancements' ) );
			return true;
		}
		$meta['original_zip_name'] = $this->transform_multipart_artifact_filename( $original_zip_name, $transfer_context, $import_prefix, $restore_collision_suffix );

		$parts = array();
		foreach ( $meta['parts'] as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$part_name = isset( $p['name'] ) ? $this->sanitize_filename_basename( (string) $p['name'] ) : '';
			if ( empty( $part_name ) ) {
				continue;
			}
			$p['name'] = $this->transform_multipart_artifact_filename( $part_name, $transfer_context, $import_prefix, $restore_collision_suffix );
			$parts[]   = $p;
		}
		if ( empty( $parts ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains no valid parts.', 'admin-site-enhancements' ) );
			return true;
		}
		$meta['parts'] = $parts;

		$part_count = count( $parts );
		$total_files = 1 + max( 0, (int) $part_count );
		$total_files_bytes = ( $total_bytes > 0 ? $total_bytes : 0 ) + ( $meta_bytes > 0 ? $meta_bytes : 0 );

		$this->update_job_status( $job_id, $backup_dir, array(
			'total_bytes'       => $total_bytes,
			'total_files_bytes' => $total_files_bytes,
			'bytes_received'    => $meta_bytes,
			'progress'          => $this->calculate_progress( $meta_bytes, $total_files_bytes ),
			'message'           => __( 'Downloading archive parts', 'admin-site-enhancements' ),
			'current_step'      => 'downloading_parts',
			'file_total'        => $total_files,
			'file_index'        => 1,
			'current_filename'  => $meta_remote_name ? $meta_remote_name : $meta_filename,
			'current_file_bytes'=> $meta_bytes,
		) );

		$received_total = $meta_bytes;
		$idx            = 0;
		foreach ( $parts as $p ) {
			$idx++;
			$local_name = isset( $p['name'] ) ? $this->sanitize_filename_basename( (string) $p['name'] ) : '';
			if ( empty( $local_name ) ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains an invalid part name.', 'admin-site-enhancements' ) );
				return true;
			}

			$remote_name = $local_name;
			if ( '' !== $import_prefix && 0 === strpos( $remote_name, $import_prefix ) ) {
				$remote_name = substr( $remote_name, strlen( $import_prefix ) );
			} elseif ( 0 === strpos( $remote_name, 'imported_' ) ) {
				$remote_name = substr( $remote_name, strlen( 'imported_' ) );
			}
			$remote_name = $this->sanitize_filename_basename( $remote_name );
			if ( empty( $remote_name ) ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains an invalid remote part name.', 'admin-site-enhancements' ) );
				return true;
			}

			$remote_part_path = ( '/' === $remote_dir ) ? ( '/' . $remote_name ) : ( rtrim( $remote_dir, '/' ) . '/' . $remote_name );
			$expected = isset( $p['size'] ) ? (int) $p['size'] : 0;
			if ( $expected < 0 ) {
				$expected = 0;
			}
			if ( $expected <= 0 ) {
				$part_stat = $client->stat_file( $remote_part_path );
				if ( is_array( $part_stat ) && isset( $part_stat['size'] ) ) {
					$expected = (int) $part_stat['size'];
				}
			}

			$this->update_job_status( $job_id, $backup_dir, array(
				'message'            => sprintf(
					/* translators: %1$d: current part number, %2$d: total parts */
					__( 'Downloading part %1$d of %2$d', 'admin-site-enhancements' ),
					(int) $idx,
					(int) $part_count
				),
				'file_total'         => $total_files,
				'file_index'         => 1 + (int) $idx,
				'current_filename'   => $remote_name,
				'current_file_bytes' => $expected,
				'total_files_bytes'  => $total_files_bytes,
			) );

			$final_part_path = trailingslashit( $backup_dir ) . $local_name;
			$part_part_path  = trailingslashit( $backup_dir ) . 'temp_import_sftp_' . sanitize_file_name( $job_id ) . '.p' . (string) $idx . '.part';

			$got = 0;
			if ( file_exists( $part_part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$got = (int) filesize( $part_part_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $got < 0 ) {
					$got = 0;
				}
			}

			while ( $expected <= 0 || $got < $expected ) {
				$res = $client->download_file_chunked( $remote_part_path, $part_part_path, $got, $this->chunk_bytes, 20 );
				if ( is_wp_error( $res ) ) {
					$this->fail_job( $job_id, $backup_dir, $res->get_error_message() );
					return true;
				}
				$got = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : $got;

				$this->update_job_status( $job_id, $backup_dir, array(
					'bytes_received' => $received_total + $got,
					'progress'       => $this->calculate_progress( $received_total + $got, $total_files_bytes ),
					'last_update'    => time(),
				) );

				if ( ! empty( $res['done'] ) ) {
					break;
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @rename( $part_part_path, $final_part_path ) ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Failed to finalize downloaded part.', 'admin-site-enhancements' ) );
				return true;
			}

			$received_total += $got;
			$this->update_job_status( $job_id, $backup_dir, array(
				'bytes_received' => $received_total,
				'progress'       => $this->calculate_progress( $received_total, $total_files_bytes ),
				'last_update'    => time(),
			) );
		}

		// Persist rewritten meta (points to imported_ filenames).
		$json = wp_json_encode( $meta, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Failed to finalize multipart metadata.', 'admin-site-enhancements' ) );
			return true;
		}
		$ok = $this->helper->atomic_write_json_file( $final_meta_path, $meta );
		if ( ! $ok ) {
			$bytes = file_put_contents( $final_meta_path, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $bytes || $bytes <= 0 ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Failed to write multipart metadata.', 'admin-site-enhancements' ) );
				return true;
			}
		}

		$vr_sftp_mp = $this->validate_job_restore_basename_before_complete( $job_id, $backup_dir, $final_meta_path );
		if ( is_wp_error( $vr_sftp_mp ) ) {
			wp_delete_file( $final_meta_path );
			$this->fail_job( $job_id, $backup_dir, $vr_sftp_mp->get_error_message() );
			return true;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'           => 'completed',
			'progress'         => 100,
			'bytes_received'   => $received_total,
			'total_bytes'      => $total_bytes > 0 ? $total_bytes : max( 0, $received_total - $meta_bytes ),
			'total_files_bytes'=> $total_files_bytes,
			'message'          => __( 'Download completed', 'admin-site-enhancements' ),
			'success_message'  => __( 'Archive downloaded successfully.', 'admin-site-enhancements' ),
			'filename'         => $final_meta_filename,
			'file_total'       => $total_files,
			'file_index'       => $total_files,
			'current_filename' => $meta_remote_name,
		) );

		$this->logger->log(
			'migration',
			'completed',
			__( 'Remote import from SFTP completed (multipart)', 'admin-site-enhancements' ),
			array(
				'job_id'   => $job_id,
				'filename' => $final_meta_filename,
				'parts'    => $part_count,
			)
		);

		return true;
	}

	/**
	 * Process a multipart meta URL job (download meta + all parts).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id     Job ID (UUID).
	 * @param string $backup_dir Backup directory.
	 * @param string $meta_url   Remote meta URL (ends with .parts.json).
	 * @param string $meta_filename Local meta filename to write (basename).
	 * @param string $transfer_context         Transfer context.
	 * @param string $import_prefix            Imported prefix to apply consistently.
	 * @param string $restore_collision_suffix Restore collision suffix for multipart restore transfers.
	 * @return bool True when job completed (including failed), false when job missing.
	 */
	private function process_multipart_meta_job( $job_id, $backup_dir, $meta_url, $meta_filename, $transfer_context, $import_prefix, $restore_collision_suffix ) {
		$job_id                   = (string) $job_id;
		$backup_dir               = (string) $backup_dir;
		$meta_url                 = (string) $meta_url;
		$meta_filename            = $this->sanitize_filename_basename( (string) $meta_filename );
		$transfer_context         = $this->sanitize_transfer_context( $transfer_context );
		$import_prefix            = (string) $import_prefix;
		$restore_collision_suffix = (string) $restore_collision_suffix;

		if ( empty( $meta_filename ) || empty( $meta_url ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Invalid job configuration.', 'admin-site-enhancements' ) );
			return true;
		}

		$final_meta_filename = ( 'migration' === $transfer_context )
			? $this->transform_multipart_artifact_filename( $meta_filename, $transfer_context, $import_prefix, $restore_collision_suffix )
			: $meta_filename;
		$final_meta_path     = trailingslashit( $backup_dir ) . $final_meta_filename;

		$parsed_meta        = wp_parse_url( $meta_url );
		$meta_remote_path   = is_array( $parsed_meta ) && ! empty( $parsed_meta['path'] ) ? (string) $parsed_meta['path'] : '';
		$meta_remote_name   = $this->sanitize_filename_basename( wp_basename( $meta_remote_path ) );
		$meta_expected_size = $this->detect_total_bytes( $meta_url );

		// Step 1: download meta (if not already present).
		$this->update_job_status( $job_id, $backup_dir, array(
			'status'       => 'downloading',
			'current_step' => 'downloading_meta',
			'message'      => __( 'Downloading metadata', 'admin-site-enhancements' ),
			'file_total'        => 1,
			'file_index'        => 1,
			'current_filename'  => $meta_remote_name ? $meta_remote_name : $meta_filename,
			'current_file_bytes'=> ( $meta_expected_size > 0 ) ? $meta_expected_size : 0,
		) );

		$meta_tmp_suffix          = 'meta';
		$meta_total_for_progress = $meta_expected_size > 0 ? $meta_expected_size : 0;
		$meta_ok                  = $this->download_url_to_file( $job_id, $backup_dir, $meta_url, $final_meta_path, $meta_tmp_suffix, $meta_expected_size, 0, $meta_total_for_progress );
		if ( ! $meta_ok ) {
			// download_url_to_file will set failed state.
			return true;
		}

		clearstatcache( true, $final_meta_path );
		$meta_bytes = file_exists( $final_meta_path ) ? (int) filesize( $final_meta_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( $meta_bytes < 0 ) {
			$meta_bytes = 0;
		}

		// Parse and validate meta JSON.
		$content = file_get_contents( $final_meta_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content || '' === $content ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata is empty.', 'admin-site-enhancements' ) );
			return true;
		}

		$meta = json_decode( $content, true );
		if ( ! is_array( $meta ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata is invalid.', 'admin-site-enhancements' ) );
			return true;
		}

		if (
			empty( $meta['original_zip_name'] )
			|| empty( $meta['total_bytes'] )
			|| empty( $meta['part_bytes'] )
			|| empty( $meta['parts'] )
			|| ! is_array( $meta['parts'] )
		) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata is missing required fields.', 'admin-site-enhancements' ) );
			return true;
		}

		$total_bytes = (int) $meta['total_bytes'];
		if ( $total_bytes <= 0 ) {
			$total_bytes = 0;
		}

		$part_count  = count( $meta['parts'] );
		$total_files = 1 + max( 0, (int) $part_count );
		$total_files_bytes = ( $total_bytes > 0 ? $total_bytes : 0 ) + ( $meta_bytes > 0 ? $meta_bytes : 0 );

		// Rewrite metadata to the final local filenames used by this transfer context.
		$original_zip_name = $this->sanitize_filename_basename( (string) $meta['original_zip_name'] );
		if ( empty( $original_zip_name ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains an invalid ZIP name.', 'admin-site-enhancements' ) );
			return true;
		}
		$meta['original_zip_name'] = $this->transform_multipart_artifact_filename( $original_zip_name, $transfer_context, $import_prefix, $restore_collision_suffix );

		$parts = array();
		foreach ( $meta['parts'] as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$part_name = isset( $p['name'] ) ? $this->sanitize_filename_basename( (string) $p['name'] ) : '';
			if ( empty( $part_name ) ) {
				continue;
			}
			$p['name'] = $this->transform_multipart_artifact_filename( $part_name, $transfer_context, $import_prefix, $restore_collision_suffix );
			$parts[]   = $p;
		}
		if ( empty( $parts ) ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains no valid parts.', 'admin-site-enhancements' ) );
			return true;
		}
		$meta['parts'] = $parts;

		// Determine base URL for parts (same directory as meta URL).
		$meta_dir_url = $this->get_url_directory( $meta_url );
		if ( is_wp_error( $meta_dir_url ) ) {
			$this->fail_job( $job_id, $backup_dir, $meta_dir_url->get_error_message() );
			return true;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'total_bytes'       => $total_bytes,
			'total_files_bytes' => $total_files_bytes,
			'bytes_received'    => $meta_bytes,
			'progress'          => $this->calculate_progress( $meta_bytes, $total_files_bytes ),
			'message'           => __( 'Downloading archive parts', 'admin-site-enhancements' ),
			'current_step'      => 'downloading_parts',
			'file_total'        => $total_files,
			'file_index'        => 1,
			'current_filename'  => $meta_remote_name ? $meta_remote_name : $meta_filename,
			'current_file_bytes'=> $meta_bytes,
		) );

		// Download parts sequentially.
		$received_total = $meta_bytes;
		$part_count     = count( $parts );
		$part_index     = 0;

		foreach ( $parts as $p ) {
			$part_index++;

			$local_name = isset( $p['name'] ) ? $this->sanitize_filename_basename( (string) $p['name'] ) : '';
			if ( empty( $local_name ) ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains an invalid part name.', 'admin-site-enhancements' ) );
				return true;
			}

			// Remote part name is the unprefixed filename.
			$remote_name = $local_name;
			if ( '' !== $import_prefix && 0 === strpos( $remote_name, $import_prefix ) ) {
				$remote_name = substr( $remote_name, strlen( $import_prefix ) );
			} elseif ( 0 === strpos( $remote_name, 'imported_' ) ) {
				$remote_name = substr( $remote_name, strlen( 'imported_' ) );
			}
			$remote_name = $this->sanitize_filename_basename( $remote_name );
			if ( empty( $remote_name ) ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Downloaded metadata contains an invalid remote part name.', 'admin-site-enhancements' ) );
				return true;
			}

			$part_url = trailingslashit( $meta_dir_url ) . rawurlencode( $remote_name );
			$expected = isset( $p['size'] ) ? (int) $p['size'] : 0;

			$this->update_job_status( $job_id, $backup_dir, array(
				'message'            => sprintf(
					/* translators: %1$d: current part number, %2$d: total parts */
					__( 'Downloading part %1$d of %2$d', 'admin-site-enhancements' ),
					(int) $part_index,
					(int) $part_count
				),
				'file_total'         => $total_files,
				'file_index'         => 1 + (int) $part_index,
				'current_filename'   => $remote_name,
				'current_file_bytes' => $expected,
				'total_files_bytes'  => $total_files_bytes,
			) );

			$final_part_path = trailingslashit( $backup_dir ) . $local_name;
			$tmp_suffix      = 'p' . (string) $part_index;
			$ok = $this->download_url_to_file( $job_id, $backup_dir, $part_url, $final_part_path, $tmp_suffix, $expected, $received_total, $total_files_bytes );
			if ( ! $ok ) {
				return true;
			}

			// Update received_total based on actual file size.
			clearstatcache( true, $final_part_path );
			$got = file_exists( $final_part_path ) ? (int) filesize( $final_part_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $got > 0 ) {
				$received_total += $got;
			}

			$this->update_job_status( $job_id, $backup_dir, array(
				'bytes_received'    => $received_total,
				'progress'          => $this->calculate_progress( $received_total, $total_files_bytes ),
				'total_files_bytes' => $total_files_bytes,
			) );
		}

		// Persist rewritten meta (points to imported_ filenames).
		$json = wp_json_encode( $meta, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Failed to finalize multipart metadata.', 'admin-site-enhancements' ) );
			return true;
		}
		$ok = $this->helper->atomic_write_json_file( $final_meta_path, $meta );
		if ( ! $ok ) {
			// Fallback.
			$bytes = file_put_contents( $final_meta_path, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $bytes || $bytes <= 0 ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Failed to write multipart metadata.', 'admin-site-enhancements' ) );
				return true;
			}
		}

		$vr_url_mp = $this->validate_job_restore_basename_before_complete( $job_id, $backup_dir, $final_meta_path );
		if ( is_wp_error( $vr_url_mp ) ) {
			wp_delete_file( $final_meta_path );
			$this->fail_job( $job_id, $backup_dir, $vr_url_mp->get_error_message() );
			return true;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'         => 'completed',
			'progress'       => 100,
			'bytes_received' => $received_total,
			'total_bytes'    => $total_bytes > 0 ? $total_bytes : max( 0, $received_total - $meta_bytes ),
			'total_files_bytes' => $total_files_bytes,
			'message'        => __( 'Download completed', 'admin-site-enhancements' ),
			'success_message'=> __( 'Archive downloaded successfully.', 'admin-site-enhancements' ),
			'filename'       => $final_meta_filename,
			'file_total'     => $total_files,
			'file_index'     => $total_files,
			'current_filename' => $remote_name,
		) );

		$this->logger->log(
			'migration',
			'completed',
			__( 'Remote import from URL completed (multipart)', 'admin-site-enhancements' ),
			array(
				'job_id'   => $job_id,
				'url'      => $meta_url,
				'filename' => $final_meta_filename,
				'parts'    => $part_count,
			)
		);

		return true;
	}

	/**
	 * Download a URL to a local file, with resumable range support.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id         Job ID (UUID).
	 * @param string $backup_dir     Backup directory.
	 * @param string $url            Remote URL.
	 * @param string $final_path     Final local path.
	 * @param string $tmp_suffix     Temp file suffix (to avoid collisions).
	 * @param int    $expected_bytes Expected size (0 unknown).
	 * @param int    $received_so_far Overall received bytes so far (for progress).
	 * @param int    $total_bytes    Overall total bytes (for progress).
	 * @return bool True on success, false on failure (job marked failed).
	 */
	private function download_url_to_file( $job_id, $backup_dir, $url, $final_path, $tmp_suffix, $expected_bytes, $received_so_far, $total_bytes ) {
		$job_id     = (string) $job_id;
		$backup_dir = (string) $backup_dir;
		$url        = (string) $url;
		$final_path = (string) $final_path;
		$tmp_suffix = sanitize_key( (string) $tmp_suffix );

		$expected_bytes = (int) $expected_bytes;
		$received_so_far = (int) $received_so_far;
		$total_bytes     = (int) $total_bytes;

		if ( empty( $tmp_suffix ) ) {
			$tmp_suffix = 'file';
		}

		$tmp_path = trailingslashit( $backup_dir ) . 'temp_import_url_' . sanitize_file_name( $job_id ) . '_' . $tmp_suffix . '.part';

		// If final already exists and size matches expectation, skip.
		if ( file_exists( $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $expected_bytes > 0 ) {
				$size = (int) filesize( $final_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $size === $expected_bytes ) {
					return true;
				}
				// Wrong size: replace.
				wp_delete_file( $final_path );
			} else {
				return true;
			}
		}

		if ( $this->should_pause_download() ) {
			return false;
		}

		// Resume if a partial file exists.
		$bytes_received = 0;
		if ( file_exists( $tmp_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$bytes_received = (int) filesize( $tmp_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $bytes_received < 0 ) {
				$bytes_received = 0;
			}
			if ( $expected_bytes > 0 && $bytes_received > $expected_bytes ) {
				wp_delete_file( $tmp_path );
				$bytes_received = 0;
			}
		}

		$this->pulse_import_url_download_progress( $job_id, $backup_dir );

		$supports_range = $this->supports_range_requests( $url );
		if ( $bytes_received > 0 && ! $supports_range ) {
			wp_delete_file( $tmp_path );
			$bytes_received = 0;
		}

		// If no range support, do a streamed download.
		if ( ! $supports_range ) {
			$this->pulse_import_url_download_progress( $job_id, $backup_dir );

			$response = $this->http_request_for_url_import(
				$url,
				array(
					'timeout'     => self::URL_IMPORT_STREAM_HTTP_TIMEOUT,
					'redirection' => 3,
					'sslverify'   => true,
					'stream'      => true,
					'filename'    => $tmp_path,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->fail_job( $job_id, $backup_dir, $response->get_error_message() );
				wp_delete_file( $tmp_path );
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				$this->fail_job( $job_id, $backup_dir, $this->get_unexpected_download_response_message( $response ) );
				wp_delete_file( $tmp_path );
				return false;
			}

			$downloaded = file_exists( $tmp_path ) ? (int) filesize( $tmp_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $expected_bytes > 0 && $downloaded > 0 && $downloaded < $expected_bytes ) {
				$this->fail_job( $job_id, $backup_dir, __( 'Download incomplete.', 'admin-site-enhancements' ) );
				wp_delete_file( $tmp_path );
				return false;
			}

			$moved = $this->move_import_url_temp_to_final( $tmp_path, $final_path );
			if ( true !== $moved ) {
				$this->fail_job( $job_id, $backup_dir, is_string( $moved ) ? $moved : __( 'Failed to finalize downloaded archive.', 'admin-site-enhancements' ) );
				return false;
			}

			return true;
		}

		// Range-based chunked download (same approach as ZIP importer).
		$file_mode   = ( $bytes_received > 0 ) ? 'ab' : 'wb';
		$file_handle = fopen( $tmp_path, $file_mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $file_handle ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Failed to write to destination file.', 'admin-site-enhancements' ) );
			return false;
		}

		$offset = $bytes_received;
		$chunk  = (int) $this->chunk_bytes;
		if ( $chunk <= 0 ) {
			$chunk = 2097152;
		}

		while ( true ) {
			if ( $expected_bytes > 0 && $offset >= $expected_bytes ) {
				break;
			}

			if ( $this->should_pause_download() ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				if ( $total_bytes > 0 ) {
					$this->update_job_status(
						$job_id,
						$backup_dir,
						array(
							'status'         => 'downloading',
							'bytes_received' => max( 0, $received_so_far + $offset ),
							'progress'       => $this->calculate_progress( max( 0, $received_so_far + $offset ), $total_bytes ),
						)
					);
				} else {
					$this->refresh_import_url_worker_lock();
				}
				return false;
			}

			$end = $offset + $chunk - 1;
			if ( $expected_bytes > 0 ) {
				$end = min( $end, $expected_bytes - 1 );
			}

			$this->pulse_import_url_download_progress( $job_id, $backup_dir );

			$response = $this->http_request_for_url_import(
				$url,
				array(
					'timeout'     => self::URL_IMPORT_RANGE_HTTP_TIMEOUT,
					'redirection' => 3,
					'sslverify'   => true,
					'headers'     => array(
						'Range' => 'bytes=' . $offset . '-' . $end,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->fail_job( $job_id, $backup_dir, $response->get_error_message() );
				wp_delete_file( $tmp_path );
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );

			if ( 206 !== $code && 200 !== $code ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->fail_job( $job_id, $backup_dir, $this->get_unexpected_download_response_message( $response ) );
				wp_delete_file( $tmp_path );
				return false;
			}

			if ( empty( $body ) ) {
				break;
			}

			$written = fwrite( $file_handle, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === $written || 0 === $written ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$this->fail_job( $job_id, $backup_dir, __( 'Failed to write downloaded data.', 'admin-site-enhancements' ) );
				wp_delete_file( $tmp_path );
				return false;
			}

			$offset += (int) $written;
			$this->chunks_this_request++;
			if ( $total_bytes > 0 ) {
				$this->update_job_status( $job_id, $backup_dir, array(
					'bytes_received' => max( 0, $received_so_far + $offset ),
					'progress'       => $this->calculate_progress( max( 0, $received_so_far + $offset ), $total_bytes ),
				) );
			} else {
				$this->refresh_import_url_worker_lock();
			}

			// If server returned 200 for a ranged request, see it as completion for small files.
			if ( 200 === $code ) {
				break;
			}

			// If expected is unknown and we got less than chunk, assume done.
			if ( $expected_bytes <= 0 && (int) $written < $chunk ) {
				break;
			}
		}

		fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$downloaded = file_exists( $tmp_path ) ? (int) filesize( $tmp_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( $expected_bytes > 0 && $downloaded > 0 && $downloaded < $expected_bytes ) {
			if ( $this->budget_exhausted ) {
				return false;
			}
			$this->fail_job( $job_id, $backup_dir, __( 'Download incomplete.', 'admin-site-enhancements' ) );
			wp_delete_file( $tmp_path );
			return false;
		}

		$moved = $this->move_import_url_temp_to_final( $tmp_path, $final_path );
		if ( true !== $moved ) {
			$this->fail_job( $job_id, $backup_dir, is_string( $moved ) ? $moved : __( 'Failed to finalize downloaded archive.', 'admin-site-enhancements' ) );
			return false;
		}

		return true;
	}

	/**
	 * Get directory URL for a given URL (scheme+host+dirname(path)).
	 *
	 * @since 8.7.0
	 *
	 * @param string $url URL.
	 * @return string|WP_Error Directory URL (no trailing slash).
	 */
	private function get_url_directory( $url ) {
		$parsed = wp_parse_url( (string) $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return new WP_Error( 'invalid_url', __( 'Invalid URL.', 'admin-site-enhancements' ) );
		}

		$scheme = (string) $parsed['scheme'];
		$host   = (string) $parsed['host'];
		$port   = isset( $parsed['port'] ) ? (int) $parsed['port'] : 0;
		$path   = isset( $parsed['path'] ) ? (string) $parsed['path'] : '';

		if ( empty( $path ) ) {
			return new WP_Error( 'invalid_url', __( 'Invalid URL.', 'admin-site-enhancements' ) );
		}

		$dir = untrailingslashit( dirname( $path ) );
		$base = $scheme . '://' . $host;
		if ( $port > 0 ) {
			$base .= ':' . $port;
		}

		return $base . $dir;
	}

	/**
	 * Get job state (file-first, then transient fallback).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id    Job ID.
	 * @param string $backup_dir Optional. Backup directory. If empty, will be resolved.
	 * @return array|false
	 */
	public function get_state( $job_id, $backup_dir = '' ) {
		$job_id = (string) $job_id;
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			return false;
		}

		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->helper->get_backup_directory();
		}

		$state_file = $this->get_state_file_path( $backup_dir, $job_id );
		if ( ! empty( $state_file ) && file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false !== $content ) {
				$data = json_decode( $content, true );
				if ( is_array( $data ) ) {
					return $data;
				}
			}
		}

		$transient = get_transient( 'asenha_import_from_url_state_' . $job_id );
		return is_array( $transient ) ? $transient : false;
	}

	/**
	 * Get job state safe for UI output (redacts secrets).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id     Job ID.
	 * @param string $backup_dir Optional. Backup directory.
	 * @return array|false
	 */
	public function get_state_safe( $job_id, $backup_dir = '' ) {
		$state = $this->get_state( $job_id, $backup_dir );
		if ( false === $state || ! is_array( $state ) ) {
			return false;
		}

		// Redact embedded credentials for SFTP references.
		if ( isset( $state['sftp'] ) && is_array( $state['sftp'] ) && isset( $state['sftp']['password'] ) ) {
			$state['sftp']['password'] = '';
		}
		if ( isset( $state['url'] ) && is_string( $state['url'] ) && $this->is_sftp_reference( $state['url'] ) ) {
			$state['url'] = 'asenha-sftp://(redacted)';
		}

		return $state;
	}

	/**
	 * Cleanup import-from-URL job artifacts.
	 *
	 * Removes the job state transient and state file. This does NOT delete the
	 * downloaded archive (`imported_*.zip`).
	 *
	 * Best-effort also removes any leftover partial download file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id     Job ID (UUID).
	 * @param string $backup_dir Optional. Backup directory. If empty, will be resolved.
	 * @return bool True when cleanup ran (best-effort), false when job_id invalid.
	 */
	public function cleanup_job_artifacts( $job_id, $backup_dir = '' ) {
		$job_id = (string) $job_id;
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			return false;
		}

		$backup_dir = (string) $backup_dir;
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->helper->get_backup_directory();
		}

		// Delete the transient (best-effort; may be unavailable during DB import).
		delete_transient( 'asenha_import_from_url_state_' . $job_id );

		// Delete the job state file (file-first).
		$state_file = $this->get_state_file_path( $backup_dir, $job_id );
		if ( ! empty( $state_file ) && file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $state_file );
		}

		// Best-effort: delete any leftover partial file.
		$part_file = trailingslashit( $backup_dir ) . 'temp_import_url_' . sanitize_file_name( $job_id ) . '.zip.part';
		if ( ! empty( $backup_dir ) && file_exists( $part_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $part_file );
		}

		return true;
	}

	/**
	 * Save job state (transient + file).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id    Job ID.
	 * @param array  $state     State array.
	 * @param string $backup_dir Backup directory.
	 * @return void
	 */
	private function save_state( $job_id, $state, $backup_dir ) {
		$job_id    = (string) $job_id;
		$backup_dir = (string) $backup_dir;
		if ( empty( $job_id ) || empty( $backup_dir ) || ! is_array( $state ) ) {
			return;
		}

		set_transient( 'asenha_import_from_url_state_' . $job_id, $state, HOUR_IN_SECONDS );

		$state_file = $this->get_state_file_path( $backup_dir, $job_id );
		if ( ! empty( $state_file ) ) {
			$this->helper->atomic_write_json_file( $state_file, $state );
		}
	}

	/**
	 * Update job status (merge patch into current state).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $backup_dir Backup directory.
	 * @param array  $patch Patch array.
	 * @return void
	 */
	private function update_job_status( $job_id, $backup_dir, $patch ) {
		$state = $this->get_state( $job_id, $backup_dir );
		if ( ! is_array( $state ) ) {
			return;
		}

		if ( ! is_array( $patch ) ) {
			$patch = array();
		}

		$existing_queue_total = isset( $state['queue_total'] ) ? (int) $state['queue_total'] : 0;
		$patch_queue_total    = isset( $patch['queue_total'] ) ? (int) $patch['queue_total'] : 0;
		$is_chain_mode        = ( $existing_queue_total > 1 || $patch_queue_total > 1 );

		if ( $is_chain_mode ) {
			$queue_total = ( $patch_queue_total > 1 ) ? $patch_queue_total : max( 2, $existing_queue_total );
			$queue_index = isset( $patch['queue_index'] )
				? (int) $patch['queue_index']
				: ( isset( $state['queue_index'] ) ? (int) $state['queue_index'] : 0 );

			if ( $queue_index < 0 ) {
				$queue_index = 0;
			}
			if ( $queue_index >= $queue_total ) {
				$queue_index = $queue_total - 1;
			}

			$candidate_part_total = isset( $patch['file_total'] ) ? (int) $patch['file_total'] : 0;
			$candidate_part_index = isset( $patch['file_index'] ) ? (int) $patch['file_index'] : 0;
			$queue_file_index     = 1 + $queue_index;
			if (
				$candidate_part_total > 1
				&& (
					$candidate_part_total !== $queue_total
					|| $candidate_part_index !== $queue_file_index
				)
			) {
				$patch['part_total'] = $candidate_part_total;
				if ( $candidate_part_index > 0 ) {
					$patch['part_index'] = $candidate_part_index;
				}
			}

			$archive_progress = 0;
			if ( array_key_exists( 'archive_progress', $patch ) ) {
				$archive_progress = (int) $patch['archive_progress'];
			} elseif ( array_key_exists( 'progress', $patch ) ) {
				$archive_progress = (int) $patch['progress'];
			} elseif ( isset( $state['archive_progress'] ) ) {
				$archive_progress = (int) $state['archive_progress'];
			}
			$archive_progress = min( 100, max( 0, $archive_progress ) );

			$aggregate_progress = ( ( (float) $queue_index + ( $archive_progress / 100.0 ) ) / (float) max( 1, $queue_total ) ) * 100.0;

			$patch['queue_total']      = $queue_total;
			$patch['queue_index']      = $queue_index;
			$patch['file_total']       = $queue_total;
			$patch['file_index']       = $queue_file_index;
			$patch['archive_progress'] = $archive_progress;
			$patch['progress']         = (int) round( $aggregate_progress );
		}

		$state = array_merge( $state, $patch );
		$state['last_update'] = time();

		// Keep progress bounded.
		if ( isset( $state['progress'] ) ) {
			$state['progress'] = min( 100, max( 0, (int) $state['progress'] ) );
		}

		$this->save_state( $job_id, $state, $backup_dir );
	}

	/**
	 * Build a helpful error message for non-2xx HTTP responses while downloading.
	 *
	 * @since 8.7.0
	 *
	 * @param array $response Response array from wp_remote_get().
	 * @return string
	 */
	private function get_unexpected_download_response_message( $response ) {
		$code = (int) wp_remote_retrieve_response_code( $response );

		/* translators: %d: HTTP status code */
		$message = sprintf( __( 'Download failed (HTTP %d).', 'admin-site-enhancements' ), $code );

		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		if ( is_array( $content_type ) ) {
			$content_type = implode( ', ', array_filter( array_map( 'strval', $content_type ) ) );
		}
		$content_type = sanitize_text_field( (string) $content_type );
		if ( '' !== $content_type ) {
			/* translators: %s: Content-Type response header */
			$message .= ' ' . sprintf( __( 'Response content type: %s.', 'admin-site-enhancements' ), $content_type );
		}

		if ( 401 === $code || 403 === $code ) {
			$message .= ' ' . __( 'The URL may be protected or blocked by server rules.', 'admin-site-enhancements' );
		} elseif ( 404 === $code ) {
			$message .= ' ' . __( 'The remote file could not be found.', 'admin-site-enhancements' );
		} elseif ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			$message .= ' ' . __( 'The URL redirected. Please use a direct file URL.', 'admin-site-enhancements' );
		}

		return $message;
	}

	/**
	 * Mark a job as failed from an external caller (stepper exception handler).
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $error  Error message.
	 * @return void
	 */
	public function mark_failed( $job_id, $error ) {
		$job_id = (string) $job_id;
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			return;
		}

		$this->fail_job( $job_id, $this->helper->get_backup_directory(), $error );
	}

	/**
	 * Mark a job as failed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $backup_dir Backup directory.
	 * @param string $error Error message.
	 * @return void
	 */
	private function fail_job( $job_id, $backup_dir, $error ) {
		$error = is_string( $error ) ? $error : __( 'Transfer failed.', 'admin-site-enhancements' );

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'   => 'failed',
			'error'    => $error,
			'message'  => __( 'Failed', 'admin-site-enhancements' ),
		) );

		$this->logger->log(
			'migration',
			'failed',
			__( 'Remote import from URL failed', 'admin-site-enhancements' ),
			array(
				'job_id' => $job_id,
				'error'  => $error,
			)
		);
	}

	/**
	 * Finalize the downloaded file into the final destination.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @param string $backup_dir Backup directory.
	 * @param string $part_path Partial file path.
	 * @param string $final_path Final file path.
	 * @param int    $downloaded Bytes downloaded.
	 * @param int    $total_bytes Total bytes if known.
	 * @return void
	 */
	private function finalize_download( $job_id, $backup_dir, $part_path, $final_path, $downloaded, $total_bytes ) {
		$downloaded  = (int) $downloaded;
		$total_bytes = (int) $total_bytes;

		// Basic validation when size is known.
		if ( $total_bytes > 0 && $downloaded > 0 && $downloaded < $total_bytes ) {
			$this->fail_job( $job_id, $backup_dir, __( 'Download incomplete.', 'admin-site-enhancements' ) );
			wp_delete_file( $part_path );
			return;
		}

		// Ensure parent dir exists.
		$this->helper->create_backup_directory();

		$moved = $this->move_import_url_temp_to_final( $part_path, $final_path );
		if ( true !== $moved ) {
			$this->fail_job( $job_id, $backup_dir, is_string( $moved ) ? $moved : __( 'Failed to finalize downloaded archive.', 'admin-site-enhancements' ) );
			return;
		}

		$vr_final = $this->validate_job_restore_basename_before_complete( $job_id, $backup_dir, $final_path );
		if ( is_wp_error( $vr_final ) ) {
			wp_delete_file( $final_path );
			$this->fail_job( $job_id, $backup_dir, $vr_final->get_error_message() );
			return;
		}

		$this->update_job_status( $job_id, $backup_dir, array(
			'status'         => 'completed',
			'progress'       => 100,
			'bytes_received' => $downloaded,
			'total_bytes'    => $total_bytes > 0 ? $total_bytes : $downloaded,
			'message'        => __( 'Download completed', 'admin-site-enhancements' ),
			'success_message'=> __( 'Archive downloaded successfully.', 'admin-site-enhancements' ),
		) );

		$this->logger->log(
			'migration',
			'completed',
			__( 'Remote import from URL completed', 'admin-site-enhancements' ),
			array(
				'job_id'     => $job_id,
				'filename'   => wp_basename( $final_path ),
				'bytes'      => $downloaded,
				'total_bytes'=> $total_bytes,
			)
		);
	}

	/**
	 * Compute cURL connect timeout for URL import requests.
	 *
	 * WordPress passes `timeout` to Requests but not `connect_timeout`, so Requests keeps a
	 * default ~10s connect limit — too low for slow DNS/TLS from shared hosting.
	 *
	 * @since 8.7.0
	 *
	 * @param float $request_timeout Request-level timeout in seconds (from wp_remote_* args).
	 * @return float Connect timeout in seconds (clamped).
	 */
	private function get_url_import_connect_timeout_seconds( $request_timeout ) {
		$request_timeout = (float) $request_timeout;
		if ( $request_timeout <= 0 ) {
			$request_timeout = 30.0;
		}

		// Never use a connect budget smaller than the request timeout intent; floor at 30s.
		$computed = max( $request_timeout, 30.0 );
		$computed = min( $computed, 600.0 );

		if ( function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' )
			&& asenha_site_backup_is_high_compatibility_mode_enabled()
			&& function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$floor = (int) asenha_site_backup_get_high_compatibility_value( 'url_import_connect_timeout', 90 );
			$floor = max( 10, min( 600, $floor ) );
			$computed = max( $computed, (float) $floor );
		}

		return $computed;
	}

	/**
	 * Run wp_remote_head() or wp_remote_get() for URL import with an extended cURL connect timeout.
	 *
	 * Only affects the cURL transport (http_api_curl). Other transports keep default behavior.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url    Request URL.
	 * @param array  $args   Arguments for wp_remote_*().
	 * @param string $method GET or HEAD.
	 * @return array|WP_Error
	 */
	private function http_request_for_url_import( $url, $args, $method = 'GET' ) {
		$url    = (string) $url;
		$args   = is_array( $args ) ? $args : array();
		$method = strtoupper( (string) $method );

		$timeout = isset( $args['timeout'] ) ? (float) $args['timeout'] : 5.0;
		$connect_seconds = $this->get_url_import_connect_timeout_seconds( $timeout );

		$expected_url = $url;
		$hook         = function ( $handle, $parsed_args, $request_url ) use ( $expected_url, $connect_seconds ) {
			if ( (string) $request_url !== (string) $expected_url ) {
				return;
			}
			if ( ! function_exists( 'curl_setopt' ) ) {
				return;
			}
			$is_curl = false;
			if ( is_resource( $handle ) && 'curl' === get_resource_type( $handle ) ) {
				$is_curl = true;
			} elseif ( is_object( $handle ) && class_exists( 'CurlHandle', false ) && $handle instanceof \CurlHandle ) {
				$is_curl = true;
			}
			if ( ! $is_curl ) {
				return;
			}
			$ct = (int) ceil( $connect_seconds );
			$ct = max( 1, min( $ct, 3600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Intentional: extend connect phase for slow hosts.
			curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, $ct );
		};

		add_action( 'http_api_curl', $hook, 9, 3 );
		try {
			if ( 'HEAD' === $method ) {
				$response = wp_remote_head( $url, $args );
			} else {
				$response = wp_remote_get( $url, $args );
			}
		} finally {
			remove_action( 'http_api_curl', $hook, 9 );
		}

		return $response;
	}

	/**
	 * Detect total bytes from remote headers.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Remote URL.
	 * @return int Total bytes if known, 0 otherwise.
	 */
	private function detect_total_bytes( $url ) {
		$response = $this->http_request_for_url_import(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 3,
				'sslverify'   => true,
			),
			'HEAD'
		);

		if ( is_wp_error( $response ) ) {
			return 0;
		}

		$len = wp_remote_retrieve_header( $response, 'content-length' );
		$len = is_array( $len ) ? (string) reset( $len ) : (string) $len;
		$len = (int) $len;
		return ( $len > 0 ) ? $len : 0;
	}

	/**
	 * Check whether the server supports HTTP range requests.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Remote URL.
	 * @return bool
	 */
	private function supports_range_requests( $url ) {
		$response = $this->http_request_for_url_import(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 3,
				'sslverify'   => true,
				'headers'     => array(
					'Range' => 'bytes=0-0',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		return ( 206 === $code );
	}

	/**
	 * Calculate percent progress.
	 *
	 * @since 8.7.0
	 *
	 * @param int $bytes_received Bytes received.
	 * @param int $total_bytes Total bytes.
	 * @return int 0-100.
	 */
	private function calculate_progress( $bytes_received, $total_bytes ) {
		$bytes_received = (int) $bytes_received;
		$total_bytes    = (int) $total_bytes;

		if ( $total_bytes <= 0 ) {
			return 0;
		}

		$ratio = $bytes_received / $total_bytes;
		$ratio = min( 1, max( 0, $ratio ) );

		return (int) round( $ratio * 100 );
	}

	/**
	 * Build state file path for a job.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Backup directory.
	 * @param string $job_id Job ID.
	 * @return string
	 */
	private function get_state_file_path( $backup_dir, $job_id ) {
		$backup_dir = (string) $backup_dir;
		$job_id     = sanitize_file_name( (string) $job_id );

		if ( empty( $backup_dir ) || empty( $job_id ) ) {
			return '';
		}

		return trailingslashit( $backup_dir ) . 'import_url_state_' . $job_id . '.json';
	}

	/**
	 * Sanitize and validate a remote URL.
	 *
	 * Requires http/https and a .zip or .parts.json path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Input URL.
	 * @return string|WP_Error
	 */
	private function sanitize_and_validate_url( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( empty( $url ) ) {
			return new WP_Error( 'invalid_url', __( 'Invalid URL.', 'admin-site-enhancements' ) );
		}

		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) ) {
			return new WP_Error( 'invalid_url', __( 'Invalid URL.', 'admin-site-enhancements' ) );
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'invalid_url', __( 'Invalid URL scheme.', 'admin-site-enhancements' ) );
		}

		$path = isset( $parsed['path'] ) ? (string) $parsed['path'] : '';
		if ( empty( $path ) || ( ! preg_match( '/\.zip$/i', $path ) && ! preg_match( '/\.parts\.json$/i', $path ) ) ) {
			return new WP_Error( 'invalid_url', __( 'Please enter a direct .zip or .parts.json URL.', 'admin-site-enhancements' ) );
		}

		return $url;
	}

	/**
	 * Build a safe destination filename under the backup directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir       Backup directory.
	 * @param string $url              Remote URL.
	 * @param string $transfer_context Transfer context.
	 * @return string|WP_Error
	 */
	private function build_destination_filename( $backup_dir, $url, $transfer_context = 'migration' ) {
		$backup_dir       = (string) $backup_dir;
		$transfer_context = $this->sanitize_transfer_context( $transfer_context );
		if ( empty( $backup_dir ) ) {
			return new WP_Error( 'missing_backup_dir', __( 'Backup directory is unavailable.', 'admin-site-enhancements' ) );
		}

		$parsed = wp_parse_url( $url );
		$path   = is_array( $parsed ) && ! empty( $parsed['path'] ) ? (string) $parsed['path'] : '';
		$base   = $this->sanitize_filename_basename( wp_basename( $path ) );

		if ( empty( $base ) ) {
			$base = 'backup.zip';
		}

		$is_meta = (bool) preg_match( '/\.parts\.json$/i', $base );
		if ( ! $is_meta && ! preg_match( '/\.zip$/i', $base ) ) {
			$base .= '.zip';
		}

		if ( 'migration' === $transfer_context && 0 !== strpos( $base, 'imported_' ) ) {
			$base = 'imported_' . $base;
		}

		$dest = trailingslashit( $backup_dir ) . $base;
		if ( file_exists( $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$base = $this->append_suffix_to_backup_basename( $base, '_' . time() );
		}

		return $base;
	}
}

