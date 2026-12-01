<?php
/**
 * Site Backup Upload Helper Class
 *
 * Implements chunked uploads for large backup archives to bypass request-size limits
 * (e.g. HTTP 413 at the proxy/WAF layer) and improve robustness with resume support.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Upload
 */
class ASENHA_Site_Backup_Upload {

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
	 * Minimum chunk size in bytes.
	 *
	 * @since 8.7.0
	 * @var int
	 */
	private $min_chunk_bytes = 262144; // 256KB.

	/**
	 * Default chunk size in bytes.
	 *
	 * @since 8.7.0
	 * @var int
	 */
	private $default_chunk_bytes = 2097152; // 2MB.

	/**
	 * Maximum age (in seconds) before we consider an upload stale and eligible for cleanup.
	 *
	 * @since 8.7.0
	 * @var int
	 */
	private $stale_max_age = DAY_IN_SECONDS;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->helper  = new ASENHA_Site_Backup_Helper();
		$this->logger  = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Get the suggested chunk size (bytes), filterable.
	 *
	 * Note: the server will accept smaller chunks; this is just a default for the UI.
	 *
	 * @since 8.7.0
	 *
	 * @return int
	 */
	public function get_suggested_chunk_bytes() {
		$chunk_bytes = (int) apply_filters( 'asenha_site_backup_upload_chunk_bytes', $this->default_chunk_bytes );
		if ( $chunk_bytes <= 0 ) {
			$chunk_bytes = $this->default_chunk_bytes;
		}
		if ( $chunk_bytes < $this->min_chunk_bytes ) {
			$chunk_bytes = $this->min_chunk_bytes;
		}

		return $chunk_bytes;
	}

	/**
	 * Get the minimum chunk size (bytes).
	 *
	 * @since 8.7.0
	 *
	 * @return int
	 */
	public function get_min_chunk_bytes() {
		return (int) $this->min_chunk_bytes;
	}

	/**
	 * Initialize an upload session.
	 *
	 * @since 8.7.0
	 *
	 * @param string $original_filename Original filename from browser.
	 * @param int    $expected_size     Expected total size in bytes.
	 * @param string $upload_source     'restore' or 'migration'.
	 * @param bool   $is_multipart      Whether this upload is part of a multipart backup (meta/parts).
	 * @return array|WP_Error
	 */
	public function init_upload( $original_filename, $expected_size, $upload_source, $is_multipart = false ) {
		$is_multipart      = (bool) $is_multipart;
		$original_filename = (string) $original_filename;
		$expected_size     = (int) $expected_size;
		$upload_source     = $this->sanitize_upload_source( $upload_source );

		// IMPORTANT: Do not use sanitize_file_name() for multipart uploads, because WordPress may
		// mutate intermediate dot segments (e.g. `.parts` in `*.zip.parts.json`) which breaks
		// server-side lookups and suffix validation.
		if ( $is_multipart ) {
			$original_filename = $this->sanitize_upload_filename_basename( $original_filename );
		} else {
			$original_filename = sanitize_file_name( $original_filename );
		}

		if ( empty( $original_filename ) ) {
			return new WP_Error( 'invalid_filename', __( 'Invalid filename.', 'admin-site-enhancements' ) );
		}

		$file_type = wp_check_filetype( $original_filename );
		$is_zip    = ( isset( $file_type['ext'] ) && 'zip' === $file_type['ext'] );

		if ( ! $is_zip ) {
			// For multipart uploads (meta/parts), allow known multipart filename patterns.
			if ( ! $is_multipart || ! $this->is_valid_multipart_filename( $original_filename ) ) {
				return new WP_Error( 'invalid_file_type', __( 'Invalid file type. Only ZIP files are allowed.', 'admin-site-enhancements' ) );
			}
		}

		if ( $expected_size <= 0 ) {
			return new WP_Error( 'invalid_size', __( 'Invalid file size.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();

		$this->cleanup_stale_uploads( $backup_dir );

		$final_filename = $this->get_final_filename( $backup_dir, $original_filename, $upload_source );
		if ( is_wp_error( $final_filename ) ) {
			return $final_filename;
		}

		if ( 'restore' === $upload_source && ! $this->helper->restore_backup_basename_matches_current_site( $final_filename ) ) {
			return new WP_Error(
				'foreign_backup_filename',
				__( 'This backup filename does not match the current site. Use the Migration tab to import backups from other sites.', 'admin-site-enhancements' )
			);
		}

		$upload_id = wp_generate_uuid4();

		$state = array(
			'id'              => $upload_id,
			'status'          => 'uploading',
			'upload_source'   => $upload_source,
			'original_name'   => $original_filename,
			'final_filename'  => $final_filename,
			'expected_size'   => $expected_size,
			'bytes_received'  => 0,
			'started_at'      => time(),
			'updated_at'      => time(),
		);

		$state_path = $this->get_state_path( $backup_dir, $upload_id );
		if ( ! $this->write_json_atomic( $state_path, $state ) ) {
			return new WP_Error( 'state_write_failed', __( 'Failed to initialize upload.', 'admin-site-enhancements' ) );
		}

		// Log start (best-effort).
		$this->logger->log(
			'upload',
			'started',
			__( 'Backup upload started', 'admin-site-enhancements' ),
			array(
				'upload_id' => $upload_id,
				'filename'  => $final_filename,
				'size'      => $expected_size,
				'source'    => $upload_source,
			)
		);

		return array(
			'upload_id'      => $upload_id,
			'final_filename' => $final_filename,
			'chunk_bytes'    => $this->get_suggested_chunk_bytes(),
			'min_chunk_bytes'=> $this->get_min_chunk_bytes(),
			'bytes_received' => 0,
		);
	}

	/**
	 * Append a chunk to an existing upload session.
	 *
	 * @since 8.7.0
	 *
	 * @param string $upload_id       Upload session ID (UUID).
	 * @param int    $chunk_offset    Offset in bytes where this chunk should be appended.
	 * @param string $chunk_tmp_path  Temporary uploaded file path for this chunk.
	 * @return array|WP_Error
	 */
	public function append_chunk( $upload_id, $chunk_offset, $chunk_tmp_path ) {
		$upload_id      = (string) $upload_id;
		$chunk_offset   = (int) $chunk_offset;
		$chunk_tmp_path = (string) $chunk_tmp_path;

		if ( empty( $upload_id ) || ! wp_is_uuid( $upload_id ) ) {
			return new WP_Error( 'invalid_upload_id', __( 'Invalid upload ID.', 'admin-site-enhancements' ) );
		}
		if ( $chunk_offset < 0 ) {
			return new WP_Error( 'invalid_offset', __( 'Invalid chunk offset.', 'admin-site-enhancements' ) );
		}
		if ( empty( $chunk_tmp_path ) || ! file_exists( $chunk_tmp_path ) ) {
			return new WP_Error( 'missing_chunk', __( 'Missing upload chunk.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$state_path = $this->get_state_path( $backup_dir, $upload_id );
		$state      = $this->read_json( $state_path );

		if ( ! is_array( $state ) ) {
			return new WP_Error( 'upload_not_found', __( 'Upload not found or expired.', 'admin-site-enhancements' ) );
		}

		$expected_size  = isset( $state['expected_size'] ) ? (int) $state['expected_size'] : 0;
		$bytes_received = isset( $state['bytes_received'] ) ? (int) $state['bytes_received'] : 0;

		// For safety, enforce monotonically increasing offset based on persisted state.
		if ( $chunk_offset !== $bytes_received ) {
			return new WP_Error(
				'offset_mismatch',
				__( 'Upload out of sync. Please retry.', 'admin-site-enhancements' ),
				array(
					'bytes_received' => $bytes_received,
					'expected_size'  => $expected_size,
				)
			);
		}

		$part_path = $this->get_part_path( $backup_dir, $upload_id );

		// Ensure backup directory exists (best-effort).
		$this->helper->create_backup_directory();

		$chunk_size = filesize( $chunk_tmp_path );
		if ( false === $chunk_size || $chunk_size <= 0 ) {
			return new WP_Error( 'empty_chunk', __( 'Empty upload chunk.', 'admin-site-enhancements' ) );
		}

		$append_result = $this->stream_append_file( $chunk_tmp_path, $part_path );
		if ( is_wp_error( $append_result ) ) {
			$this->logger->log(
				'upload',
				'failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Upload chunk failed: %s', 'admin-site-enhancements' ),
					$append_result->get_error_message()
				),
				array(
					'upload_id' => $upload_id,
					'code'      => $append_result->get_error_code(),
				)
			);
			return $append_result;
		}

		$bytes_received += (int) $append_result;
		$state['bytes_received'] = $bytes_received;
		$state['updated_at']     = time();

		// Mark complete when the last byte arrives (finalize will still do the rename).
		if ( $expected_size > 0 && $bytes_received >= $expected_size ) {
			$state['status'] = 'uploaded';
		}

		if ( ! $this->write_json_atomic( $state_path, $state ) ) {
			$this->logger->log(
				'upload',
				'failed',
				__( 'Failed to persist upload state.', 'admin-site-enhancements' ),
				array(
					'upload_id' => $upload_id,
					'code'      => 'state_write_failed',
				)
			);
			return new WP_Error( 'state_write_failed', __( 'Failed to persist upload state.', 'admin-site-enhancements' ) );
		}

		return array(
			'upload_id'      => $upload_id,
			'bytes_received' => $bytes_received,
			'expected_size'  => $expected_size,
			'status'         => isset( $state['status'] ) ? (string) $state['status'] : 'uploading',
		);
	}

	/**
	 * Get upload status for resume.
	 *
	 * @since 8.7.0
	 *
	 * @param string $upload_id Upload session ID.
	 * @return array|WP_Error
	 */
	public function get_status( $upload_id ) {
		$upload_id = (string) $upload_id;

		if ( empty( $upload_id ) || ! wp_is_uuid( $upload_id ) ) {
			return new WP_Error( 'invalid_upload_id', __( 'Invalid upload ID.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$state_path = $this->get_state_path( $backup_dir, $upload_id );
		$state      = $this->read_json( $state_path );

		if ( ! is_array( $state ) ) {
			return new WP_Error( 'upload_not_found', __( 'Upload not found or expired.', 'admin-site-enhancements' ) );
		}

		return array(
			'upload_id'      => $upload_id,
			'status'         => isset( $state['status'] ) ? (string) $state['status'] : 'uploading',
			'final_filename' => isset( $state['final_filename'] ) ? (string) $state['final_filename'] : '',
			'expected_size'  => isset( $state['expected_size'] ) ? (int) $state['expected_size'] : 0,
			'bytes_received' => isset( $state['bytes_received'] ) ? (int) $state['bytes_received'] : 0,
		);
	}

	/**
	 * Finalize an upload session: validate size and rename .part into the final ZIP.
	 *
	 * @since 8.7.0
	 *
	 * @param string $upload_id Upload session ID.
	 * @return array|WP_Error
	 */
	public function finalize( $upload_id ) {
		$upload_id = (string) $upload_id;

		if ( empty( $upload_id ) || ! wp_is_uuid( $upload_id ) ) {
			return new WP_Error( 'invalid_upload_id', __( 'Invalid upload ID.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$state_path = $this->get_state_path( $backup_dir, $upload_id );
		$state      = $this->read_json( $state_path );

		if ( ! is_array( $state ) ) {
			return new WP_Error( 'upload_not_found', __( 'Upload not found or expired.', 'admin-site-enhancements' ) );
		}

		$expected_size  = isset( $state['expected_size'] ) ? (int) $state['expected_size'] : 0;
		$bytes_received = isset( $state['bytes_received'] ) ? (int) $state['bytes_received'] : 0;
		// IMPORTANT: Do not use sanitize_file_name() here. WordPress may mutate intermediate dot
		// segments (e.g. `.parts` in `*.zip.parts.json`) into `parts_`, which breaks multipart
		// discovery in the Migration tab.
		$final_filename = isset( $state['final_filename'] ) ? $this->sanitize_upload_filename_basename( (string) $state['final_filename'] ) : '';

		if ( empty( $final_filename ) ) {
			return new WP_Error( 'invalid_state', __( 'Invalid upload state.', 'admin-site-enhancements' ) );
		}

		$part_path  = $this->get_part_path( $backup_dir, $upload_id );
		$final_path = trailingslashit( $backup_dir ) . $final_filename;

		if ( ! file_exists( $part_path ) ) {
			$this->logger->log(
				'upload',
				'failed',
				__( 'Partial upload file not found.', 'admin-site-enhancements' ),
				array(
					'upload_id' => $upload_id,
					'code'      => 'missing_part',
				)
			);
			return new WP_Error( 'missing_part', __( 'Partial upload file not found.', 'admin-site-enhancements' ) );
		}

		$actual_size = filesize( $part_path );
		if ( false === $actual_size ) {
			return new WP_Error( 'stat_failed', __( 'Failed to validate uploaded file.', 'admin-site-enhancements' ) );
		}

		if ( $expected_size > 0 && (int) $actual_size !== (int) $expected_size ) {
			$this->logger->log(
				'upload',
				'failed',
				__( 'Upload incomplete.', 'admin-site-enhancements' ),
				array(
					'upload_id'      => $upload_id,
					'code'           => 'incomplete_upload',
					'expected_size'  => $expected_size,
					'actual_size'    => (int) $actual_size,
					'bytes_received' => $bytes_received,
				)
			);
			return new WP_Error(
				'incomplete_upload',
				__( 'Upload incomplete. Please retry.', 'admin-site-enhancements' ),
				array(
					'bytes_received' => $bytes_received,
					'expected_size'  => $expected_size,
					'actual_size'    => (int) $actual_size,
				)
			);
		}

		// If the final path exists (should not, but possible), avoid overwriting.
		if ( file_exists( $final_path ) ) {
			$meta_suffix = '.parts.json';
			if ( $meta_suffix === substr( $final_filename, -strlen( $meta_suffix ) ) ) {
				$base           = substr( $final_filename, 0, -strlen( $meta_suffix ) );
				$final_filename = $base . '_' . time() . '.parts.json';
			} else {
				$ext  = pathinfo( $final_filename, PATHINFO_EXTENSION );
				$base = pathinfo( $final_filename, PATHINFO_FILENAME );
				$ext  = $ext ? ( '.' . $ext ) : '';
				$final_filename = $base . '_' . time() . $ext;
			}
			$final_path = trailingslashit( $backup_dir ) . $final_filename;
		}

		if ( ! @rename( $part_path, $final_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->logger->log(
				'upload',
				'failed',
				__( 'Failed to finalize uploaded file.', 'admin-site-enhancements' ),
				array(
					'upload_id' => $upload_id,
					'code'      => 'rename_failed',
				)
			);
			return new WP_Error( 'rename_failed', __( 'Failed to finalize uploaded file.', 'admin-site-enhancements' ) );
		}

		$upload_source = isset( $state['upload_source'] ) ? (string) $state['upload_source'] : '';
		if ( 'restore' === $upload_source && ! $this->helper->restore_backup_basename_matches_current_site( $final_filename ) ) {
			wp_delete_file( $final_path );
			$this->logger->log(
				'upload',
				'failed',
				__( 'Backup upload rejected: filename does not match this site.', 'admin-site-enhancements' ),
				array(
					'upload_id' => $upload_id,
					'code'      => 'foreign_backup_filename',
				)
			);
			return new WP_Error(
				'foreign_backup_filename',
				__( 'This backup filename does not match the current site. Use the Migration tab to import backups from other sites.', 'admin-site-enhancements' )
			);
		}

		// If this is a multipart metadata upload in the Migration tab, rewrite the metadata
		// to match the server-side prefixed filenames (imported_*).
		$meta_suffix = '.parts.json';
		if ( 'migration' === $upload_source && $meta_suffix === substr( $final_filename, -strlen( $meta_suffix ) ) ) {
			$this->maybe_rewrite_migration_multipart_meta( $final_path );
		}

		// Optional early integrity check for migration ZIP uploads.
		if ( 'migration' === $upload_source && '.zip' === strtolower( substr( $final_filename, -4 ) ) ) {
			$archive = new ASENHA_Site_Backup_Archive();
			$verify_result = $archive->verify_archive( $final_path );
			if ( is_wp_error( $verify_result ) ) {
				wp_delete_file( $final_path );
				$this->logger->log(
					'upload',
					'failed',
					__( 'Uploaded archive failed integrity verification.', 'admin-site-enhancements' ),
					array(
						'upload_id' => $upload_id,
						'code'      => 'archive_verify_failed',
						'message'   => $verify_result->get_error_message(),
					)
				);
				return new WP_Error(
					'archive_verify_failed',
					sprintf(
						/* translators: %s: verification failure message */
						__( 'Uploaded archive failed integrity verification: %s', 'admin-site-enhancements' ),
						$verify_result->get_error_message()
					)
				);
			}
		}

		// Delete state file.
		wp_delete_file( $state_path );

		$this->logger->log(
			'upload',
			'completed',
			__( 'Backup uploaded', 'admin-site-enhancements' ),
			array(
				'upload_id' => $upload_id,
				'filename'  => $final_filename,
				'size'      => $expected_size > 0 ? $expected_size : (int) $actual_size,
				'source'    => isset( $state['upload_source'] ) ? (string) $state['upload_source'] : '',
			)
		);

		return array(
			'final_filename' => $final_filename,
			'final_size'     => (int) ( $expected_size > 0 ? $expected_size : $actual_size ),
		);
	}

	/**
	 * Best-effort rewrite of a multipart metadata file uploaded via the Migration tab.
	 *
	 * Migration uploads are prefixed with `imported_` on disk to distinguish them from local backups.
	 * When the user uploads multipart files, the part filenames referenced inside the metadata likely
	 * do not include this prefix. This method updates `original_zip_name` and `parts[].name` to include
	 * the prefix when needed, so download/assembly flows can locate the files correctly.
	 *
	 * @since 8.7.0
	 *
	 * @param string $meta_path Absolute path to the metadata file.
	 * @return void
	 */
	private function maybe_rewrite_migration_multipart_meta( $meta_path ) {
		$meta_path = (string) $meta_path;
		if ( empty( $meta_path ) || ! file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return;
		}

		$content = file_get_contents( $meta_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content || '' === $content ) {
			return;
		}

		$meta = json_decode( $content, true );
		if ( ! is_array( $meta ) ) {
			return;
		}

		$changed = false;

		if ( isset( $meta['original_zip_name'] ) && is_string( $meta['original_zip_name'] ) ) {
			$orig = $this->sanitize_upload_filename_basename( $meta['original_zip_name'] );
			if ( '' !== $orig && 0 !== strpos( $orig, 'imported_' ) ) {
				$meta['original_zip_name'] = 'imported_' . $orig;
				$changed = true;
			}
		}

		if ( isset( $meta['parts'] ) && is_array( $meta['parts'] ) ) {
			foreach ( $meta['parts'] as $i => $p ) {
				if ( ! is_array( $p ) || empty( $p['name'] ) || ! is_string( $p['name'] ) ) {
					continue;
				}
				$name = $this->sanitize_upload_filename_basename( $p['name'] );
				if ( '' !== $name && 0 !== strpos( $name, 'imported_' ) ) {
					$meta['parts'][ $i ]['name'] = 'imported_' . $name;
					$changed = true;
				}
			}
		}

		if ( ! $changed ) {
			return;
		}

		// Prefer atomic JSON write when possible.
		$json = wp_json_encode( $meta, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			return;
		}

		$tmp = $meta_path . '.tmp';
		$bytes = file_put_contents( $tmp, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $bytes || $bytes <= 0 ) {
			wp_delete_file( $tmp );
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $tmp, $meta_path ) ) {
			wp_delete_file( $tmp );
		}
	}

	/**
	 * Abort an upload session and delete partial files.
	 *
	 * @since 8.7.0
	 *
	 * @param string $upload_id Upload session ID.
	 * @return bool|WP_Error
	 */
	public function abort( $upload_id ) {
		$upload_id = (string) $upload_id;

		if ( empty( $upload_id ) || ! wp_is_uuid( $upload_id ) ) {
			return new WP_Error( 'invalid_upload_id', __( 'Invalid upload ID.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$state_path = $this->get_state_path( $backup_dir, $upload_id );
		$part_path  = $this->get_part_path( $backup_dir, $upload_id );

		if ( file_exists( $part_path ) ) {
			wp_delete_file( $part_path );
		}
		if ( file_exists( $state_path ) ) {
			wp_delete_file( $state_path );
		}

		$this->logger->log(
			'upload',
			'cancelled',
			__( 'Backup upload aborted', 'admin-site-enhancements' ),
			array(
				'upload_id' => $upload_id,
				'code'      => 'aborted',
			)
		);

		return true;
	}

	/**
	 * Sanitize upload source.
	 *
	 * @since 8.7.0
	 *
	 * @param string $upload_source Upload source.
	 * @return string
	 */
	private function sanitize_upload_source( $upload_source ) {
		$upload_source = sanitize_key( (string) $upload_source );
		return ( 'migration' === $upload_source ) ? 'migration' : 'restore';
	}

	/**
	 * Check whether a filename is eligible for multipart uploads.
	 *
	 * Allowed patterns:
	 * - *.parts.json
	 * - *.partNNN (e.g. example.zip.part001 or example.part001)
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Filename (basename).
	 * @return bool
	 */
	private function is_valid_multipart_filename( $filename ) {
		$filename = $this->sanitize_upload_filename_basename( (string) $filename );
		if ( empty( $filename ) ) {
			return false;
		}

		$meta_suffix = '.parts.json';
		if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) ) {
			return true;
		}

		return (bool) preg_match( '/\.part\d{3}$/', $filename );
	}

	/**
	 * Generate final filename, applying migration prefix and avoiding collisions.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir         Backup directory path.
	 * @param string $original_filename  Original filename.
	 * @param string $upload_source      Upload source.
	 * @return string|WP_Error
	 */
	private function get_final_filename( $backup_dir, $original_filename, $upload_source ) {
		$original_filename = (string) $original_filename;
		$is_multipart      = $this->is_valid_multipart_filename( $original_filename );
		$filename          = $is_multipart
			? $this->sanitize_upload_filename_basename( $original_filename )
			: sanitize_file_name( $original_filename );

		if ( 'migration' === $upload_source && 0 !== strpos( $filename, 'imported_' ) ) {
			$filename = 'imported_' . $filename;
		}

		$destination = trailingslashit( $backup_dir ) . $filename;
		if ( file_exists( $destination ) ) {
			// Preserve the original extension (including multipart extensions like .parts.json).
			$meta_suffix = '.parts.json';
			if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) ) {
				$base     = substr( $filename, 0, -strlen( $meta_suffix ) );
				$filename = $base . '_' . time() . '.parts.json';
			} else {
				$ext  = pathinfo( $filename, PATHINFO_EXTENSION );
				$base = pathinfo( $filename, PATHINFO_FILENAME );
				$ext  = $ext ? ( '.' . $ext ) : '';
				$filename = $base . '_' . time() . $ext;
			}
		}

		return $filename;
	}

	/**
	 * Sanitize a filename as a basename without mutating dot segments.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Raw filename.
	 * @return string Sanitized basename or empty string on invalid input.
	 */
	private function sanitize_upload_filename_basename( $filename ) {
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
	 * Get state file path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Backup directory path.
	 * @param string $upload_id  Upload session ID.
	 * @return string
	 */
	private function get_state_path( $backup_dir, $upload_id ) {
		return trailingslashit( (string) $backup_dir ) . 'upload_state_' . sanitize_file_name( (string) $upload_id ) . '.json';
	}

	/**
	 * Get part file path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Backup directory path.
	 * @param string $upload_id  Upload session ID.
	 * @return string
	 */
	private function get_part_path( $backup_dir, $upload_id ) {
		return trailingslashit( (string) $backup_dir ) . 'upload_' . sanitize_file_name( (string) $upload_id ) . '.zip.part';
	}

	/**
	 * Read JSON file as array.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path JSON file path.
	 * @return array|false
	 */
	private function read_json( $path ) {
		$path = (string) $path;
		if ( empty( $path ) || ! file_exists( $path ) ) {
			return false;
		}
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return false;
		}
		$data = json_decode( $content, true );
		return is_array( $data ) ? $data : false;
	}

	/**
	 * Atomically write JSON to disk.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Output path.
	 * @param array  $data Data to write.
	 * @return bool
	 */
	private function write_json_atomic( $path, $data ) {
		$path = (string) $path;
		if ( empty( $path ) ) {
			return false;
		}

		$tmp_path = $path . '.tmp';
		$json     = wp_json_encode( $data );
		if ( false === $json ) {
			return false;
		}

		$bytes = file_put_contents( $tmp_path, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $bytes ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $tmp_path, $path ) ) {
			wp_delete_file( $tmp_path );
			return false;
		}

		return true;
	}

	/**
	 * Stream-append one file into another.
	 *
	 * @since 8.7.0
	 *
	 * @param string $source Source path.
	 * @param string $dest   Destination path (will be created/appended).
	 * @return int|WP_Error Bytes written.
	 */
	private function stream_append_file( $source, $dest ) {
		$source = (string) $source;
		$dest   = (string) $dest;

		$in = fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $in ) {
			return new WP_Error( 'chunk_read_failed', __( 'Failed to read upload chunk.', 'admin-site-enhancements' ) );
		}

		$out = fopen( $dest, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $out ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'part_open_failed', __( 'Failed to write upload chunk.', 'admin-site-enhancements' ) );
		}

		$bytes = stream_copy_to_stream( $in, $out );

		fclose( $in );  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $bytes ) {
			return new WP_Error( 'chunk_write_failed', __( 'Failed to write upload chunk.', 'admin-site-enhancements' ) );
		}

		return (int) $bytes;
	}

	/**
	 * Cleanup stale upload state/part files in the backup directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Backup directory.
	 * @return void
	 */
	private function cleanup_stale_uploads( $backup_dir ) {
		$backup_dir = (string) $backup_dir;
		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return;
		}

		try {
			$iterator = new DirectoryIterator( $backup_dir );
		} catch ( Exception $e ) {
			return;
		}

		$now = time();

		foreach ( $iterator as $fileinfo ) {
			if ( $fileinfo->isDot() ) {
				continue;
			}

			if ( ! $fileinfo->isFile() ) {
				continue;
			}

			$name = $fileinfo->getFilename();
			$is_state = ( 0 === strpos( $name, 'upload_state_' ) && '.json' === substr( $name, -5 ) );
			$is_part  = ( 0 === strpos( $name, 'upload_' ) && '.zip.part' === substr( $name, -9 ) );

			if ( ! $is_state && ! $is_part ) {
				continue;
			}

			$mtime = (int) $fileinfo->getMTime();
			if ( $mtime > 0 && ( $now - $mtime ) > $this->stale_max_age ) {
				wp_delete_file( $fileinfo->getPathname() );
			}
		}
	}
}


