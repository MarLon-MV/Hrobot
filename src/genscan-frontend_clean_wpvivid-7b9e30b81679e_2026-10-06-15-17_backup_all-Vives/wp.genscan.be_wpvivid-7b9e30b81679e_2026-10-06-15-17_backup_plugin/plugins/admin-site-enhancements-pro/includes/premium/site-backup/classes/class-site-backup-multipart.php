<?php
/**
 * Site Backup Multipart Archive Helper Class
 *
 * Provides helpers to split a large ZIP into fixed-size parts and reassemble
 * parts back into a ZIP, using streaming IO with resumable offsets.
 *
 * NOTE: This intentionally uses "concatenation parts" (raw byte slices) rather
 * than true multi-volume ZIP format, because PHP ZipArchive cannot reliably
 * create spanned ZIP archives across environments.
 *
 * @since 8.7.0
 */
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Multipart
 */
class ASENHA_Site_Backup_Multipart {

	/**
	 * Helper instance.
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
	}

	/**
	 * Build metadata array for a ZIP file that will be split into parts.
	 *
	 * @since 8.7.0
	 *
	 * @param string $zip_path   Absolute path to the ZIP file.
	 * @param string $backup_type Backup type (full|database|files|migration).
	 * @param int    $part_bytes Part size in bytes.
	 * @return array|WP_Error Metadata array on success, WP_Error on failure.
	 */
	public function build_meta_from_zip( $zip_path, $backup_type, $part_bytes ) {
		$zip_path    = (string) $zip_path;
		$backup_type = sanitize_key( (string) $backup_type );
		$part_bytes  = (int) $part_bytes;

		if ( empty( $zip_path ) || ! file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'zip_not_found', __( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		if ( $part_bytes <= 0 ) {
			return new WP_Error( 'invalid_part_size', __( 'Invalid part size.', 'admin-site-enhancements' ) );
		}

		clearstatcache( true, $zip_path );
		$total_bytes = (int) filesize( $zip_path );
		if ( $total_bytes <= 0 ) {
			return new WP_Error( 'invalid_zip_size', __( 'Invalid backup file size.', 'admin-site-enhancements' ) );
		}

		$zip_filename = wp_basename( $zip_path );
		$zip_filename = sanitize_file_name( $zip_filename );
		if ( empty( $zip_filename ) ) {
			return new WP_Error( 'invalid_filename', __( 'Invalid backup filename.', 'admin-site-enhancements' ) );
		}

		$part_count = (int) ceil( $total_bytes / max( 1, $part_bytes ) );
		$part_count = max( 1, $part_count );

		$parts = array();
		for ( $i = 1; $i <= $part_count; $i++ ) {
			$start = ( $i - 1 ) * $part_bytes;
			$size  = min( $part_bytes, max( 0, $total_bytes - $start ) );
			$parts[] = array(
				'index' => (int) $i,
				'name'  => $this->get_part_filename( $zip_filename, $i ),
				'size'  => (int) $size,
			);
		}

		$meta = array(
			'version'          => '1.0',
			'created_at'       => gmdate( 'Y-m-d H:i:s' ),
			'backup_type'      => $backup_type ? $backup_type : 'full',
			'original_zip_name'=> $zip_filename,
			'total_bytes'      => $total_bytes,
			'part_bytes'       => $part_bytes,
			'parts'            => $parts,
		);

		/*
		 * Best-effort: include key manifest fields in the multipart metadata so
		 * Migration preview can auto-fill Search & Replace values without needing
		 * to assemble the full ZIP.
		 */
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			$opened = $zip->open( $zip_path );
			if ( true === $opened ) {
				$manifest_content = $zip->getFromName( 'manifest.json' );
				$zip->close();

				if ( false !== $manifest_content && '' !== $manifest_content ) {
					$manifest = json_decode( $manifest_content, true );
					if ( is_array( $manifest ) ) {
						// Best-effort: include chain metadata so UIs can group multipart archives without assembling the ZIP.
						if ( ! empty( $manifest['backup_method'] ) ) {
							$meta['backup_method'] = sanitize_key( (string) $manifest['backup_method'] );
						}
						if ( ! empty( $manifest['base_filename'] ) ) {
							$meta['base_filename'] = $this->helper->sanitize_backup_filename_basename( (string) $manifest['base_filename'] );
						}
						if ( ! empty( $manifest['parent_filename'] ) ) {
							$meta['parent_filename'] = $this->helper->sanitize_backup_filename_basename( (string) $manifest['parent_filename'] );
						}
						if ( isset( $manifest['sequence'] ) ) {
							$meta['sequence'] = max( 0, (int) $manifest['sequence'] );
						}
						if ( ! empty( $manifest['chain_id'] ) ) {
							$meta['chain_id'] = sanitize_text_field( (string) $manifest['chain_id'] );
						}
						if ( ! empty( $manifest['template_scope_hash'] ) ) {
							$meta['template_scope_hash'] = sanitize_text_field( (string) $manifest['template_scope_hash'] );
						}
						if ( ! empty( $manifest['backup_id'] ) ) {
							$meta['backup_id'] = sanitize_text_field( (string) $manifest['backup_id'] );
						}
						if ( ! empty( $manifest['policy_id'] ) ) {
							$meta['policy_id'] = sanitize_text_field( (string) $manifest['policy_id'] );
						}
						if ( ! empty( $manifest['policy_title'] ) ) {
							$meta['policy_title'] = sanitize_text_field( (string) $manifest['policy_title'] );
						}
						if ( array_key_exists( 'archive_encryption_enabled', $manifest ) ) {
							$meta['archive_encryption_enabled'] = ! empty( $manifest['archive_encryption_enabled'] );
						}
						if ( ! empty( $manifest['archive_encryption_algo'] ) ) {
							$meta['archive_encryption_algo'] = sanitize_key( (string) $manifest['archive_encryption_algo'] );
						}
						if ( array_key_exists( 'archive_passphrase_required', $manifest ) ) {
							$meta['archive_passphrase_required'] = ! empty( $manifest['archive_passphrase_required'] );
						}

						if ( ! empty( $manifest['site_url'] ) ) {
							$meta['site_url'] = esc_url_raw( (string) $manifest['site_url'] );
						}
						if ( ! empty( $manifest['home_url'] ) ) {
							$meta['home_url'] = esc_url_raw( (string) $manifest['home_url'] );
						}
						if ( ! empty( $manifest['wp_version'] ) ) {
							$meta['wp_version'] = sanitize_text_field( (string) $manifest['wp_version'] );
						}
						if ( ! empty( $manifest['db_prefix'] ) ) {
							$meta['db_prefix'] = sanitize_text_field( (string) $manifest['db_prefix'] );
						}
						if ( ! empty( $manifest['abspath'] ) ) {
							$meta['abspath'] = (string) $manifest['abspath'];
						}
						if ( ! empty( $manifest['created_at'] ) ) {
							// Prefer the archive creation timestamp (backup time) over split time.
							$meta['created_at'] = sanitize_text_field( (string) $manifest['created_at'] );
						}
					}
				}
			}
		}

		return $meta;
	}

	/**
	 * Get the metadata filename for a given ZIP filename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $zip_filename ZIP filename (basename only).
	 * @return string Metadata filename.
	 */
	public function get_meta_filename( $zip_filename ) {
		$zip_filename = sanitize_file_name( (string) $zip_filename );
		return $zip_filename . '.parts.json';
	}

	/**
	 * Determine whether a filename is a multipart metadata file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Filename.
	 * @return bool
	 */
	public function is_meta_filename( $filename ) {
		$filename = (string) $filename;
		$suffix = '.parts.json';
		return ( $suffix === substr( $filename, -strlen( $suffix ) ) );
	}

	/**
	 * Write metadata to disk (pretty-printed JSON).
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Directory to write into.
	 * @param array  $meta       Metadata array.
	 * @return string|WP_Error Written meta filename (basename) or WP_Error on failure.
	 */
	public function write_meta_file( $backup_dir, $meta ) {
		$backup_dir = (string) $backup_dir;
		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return new WP_Error( 'invalid_backup_dir', __( 'Invalid backup directory.', 'admin-site-enhancements' ) );
		}
		if ( ! is_array( $meta ) || empty( $meta['original_zip_name'] ) ) {
			return new WP_Error( 'invalid_meta', __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
		}

		$zip_filename  = sanitize_file_name( (string) $meta['original_zip_name'] );
		$meta_filename = $this->get_meta_filename( $zip_filename );
		$meta_path     = trailingslashit( $backup_dir ) . $meta_filename;

		$json = wp_json_encode( $meta, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			return new WP_Error( 'json_encode_failed', __( 'Failed to encode multipart metadata.', 'admin-site-enhancements' ) );
		}

		// Use an atomic write helper when available.
		if ( method_exists( $this->helper, 'atomic_write_json_file' ) ) {
			$ok = $this->helper->atomic_write_json_file( $meta_path, $meta );
			if ( ! $ok ) {
				return new WP_Error( 'meta_write_failed', __( 'Failed to write multipart metadata.', 'admin-site-enhancements' ) );
			}
			return $meta_filename;
		}

		// Fallback: write the file directly.
		$bytes = file_put_contents( $meta_path, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $bytes || $bytes <= 0 ) {
			return new WP_Error( 'meta_write_failed', __( 'Failed to write multipart metadata.', 'admin-site-enhancements' ) );
		}

		return $meta_filename;
	}

	/**
	 * Read multipart metadata from disk.
	 *
	 * @since 8.7.0
	 *
	 * @param string $meta_path Absolute path to meta JSON file.
	 * @return array|WP_Error Meta array on success, WP_Error on failure.
	 */
	public function read_meta_file( $meta_path ) {
		$meta_path = (string) $meta_path;
		if ( empty( $meta_path ) || ! file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'meta_not_found', __( 'Multipart metadata file not found.', 'admin-site-enhancements' ) );
		}

		$content = file_get_contents( $meta_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content || '' === $content ) {
			return new WP_Error( 'meta_read_failed', __( 'Failed to read multipart metadata.', 'admin-site-enhancements' ) );
		}

		$meta = json_decode( $content, true );
		if ( ! is_array( $meta ) ) {
			return new WP_Error( 'meta_invalid', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
		}

		// Minimal structural validation.
		if (
			empty( $meta['original_zip_name'] )
			|| empty( $meta['total_bytes'] )
			|| empty( $meta['part_bytes'] )
			|| empty( $meta['parts'] )
			|| ! is_array( $meta['parts'] )
		) {
			return new WP_Error( 'meta_invalid', __( 'Multipart metadata is missing required fields.', 'admin-site-enhancements' ) );
		}

		return $meta;
	}

	/**
	 * Split a ZIP file into parts, continuing from a previous offset.
	 *
	 * This method is safe to call repeatedly (e.g. from loopback workers).
	 *
	 * @since 8.7.0
	 *
	 * @param string $zip_path            Absolute path to the ZIP file.
	 * @param string $backup_dir          Backup directory where parts will be written.
	 * @param array  $meta                Metadata array (from build_meta_from_zip()).
	 * @param int    $offset              Current byte offset in the ZIP file.
	 * @param int    $time_budget_seconds Soft time budget (seconds).
	 * @param int    $byte_budget         Soft byte budget (bytes) for this call.
	 * @return array|WP_Error Result array with next_offset/done/bytes_written or WP_Error.
	 */
	public function split_zip_chunked( $zip_path, $backup_dir, $meta, $offset, $time_budget_seconds, $byte_budget ) {
		$zip_path            = (string) $zip_path;
		$backup_dir          = (string) $backup_dir;
		$offset              = max( 0, (int) $offset );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );

		if ( empty( $zip_path ) || ! file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'zip_not_found', __( 'Backup file not found.', 'admin-site-enhancements' ) );
		}
		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return new WP_Error( 'invalid_backup_dir', __( 'Invalid backup directory.', 'admin-site-enhancements' ) );
		}
		if ( ! is_array( $meta ) ) {
			return new WP_Error( 'invalid_meta', __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
		}

		$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
		$part_bytes  = isset( $meta['part_bytes'] ) ? (int) $meta['part_bytes'] : 0;
		$parts       = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();

		if ( $total_bytes <= 0 || $part_bytes <= 0 || empty( $parts ) ) {
			return new WP_Error( 'invalid_meta', __( 'Multipart metadata is missing required fields.', 'admin-site-enhancements' ) );
		}

		if ( $offset >= $total_bytes ) {
			return array(
				'done'          => true,
				'next_offset'   => $total_bytes,
				'bytes_written' => 0,
				'total_bytes'   => $total_bytes,
			);
		}

		$start_time    = microtime( true );
		$close_reserve = 0.5;
		$bytes_written = 0;

		$in = fopen( $zip_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $in ) {
			return new WP_Error( 'zip_open_failed', __( 'Failed to read backup file.', 'admin-site-enhancements' ) );
		}

		// Seek to current offset.
		if ( 0 !== $offset ) {
			@fseek( $in, $offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		while ( $offset < $total_bytes && $bytes_written < $byte_budget ) {
			$part_index0 = (int) floor( $offset / max( 1, $part_bytes ) ); // 0-based.
			if ( ! isset( $parts[ $part_index0 ] ) || ! is_array( $parts[ $part_index0 ] ) ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_index_invalid', __( 'Multipart metadata is inconsistent.', 'admin-site-enhancements' ) );
			}

			$part_name = isset( $parts[ $part_index0 ]['name'] ) ? sanitize_file_name( (string) $parts[ $part_index0 ]['name'] ) : '';
			$part_size = isset( $parts[ $part_index0 ]['size'] ) ? (int) $parts[ $part_index0 ]['size'] : 0;

			if ( empty( $part_name ) || $part_size <= 0 ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_invalid', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
			}

			$part_start  = $part_index0 * $part_bytes;
			$part_offset = max( 0, $offset - $part_start );
			$remaining_in_part = max( 0, $part_size - $part_offset );
			if ( 0 === $remaining_in_part ) {
				// Defensive: should not happen, but prevent infinite loop.
				$offset = min( $total_bytes, $part_start + $part_size );
				continue;
			}

			$remaining_budget = max( 0, $byte_budget - $bytes_written );
			$read_size        = min( 1024 * 1024, $remaining_in_part, $remaining_budget );

			$chunk = fread( $in, $read_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'zip_read_failed', __( 'Failed to read backup file while splitting.', 'admin-site-enhancements' ) );
			}

			$part_path = trailingslashit( $backup_dir ) . $part_name;
			$out = fopen( $part_path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $out ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_open_failed', __( 'Failed to write backup part file.', 'admin-site-enhancements' ) );
			}

			// Seek within the part file to the correct offset.
			if ( 0 !== $part_offset ) {
				@fseek( $out, $part_offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$written = fwrite( $out, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( false === $written || $written <= 0 ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_write_failed', __( 'Failed to write backup part file.', 'admin-site-enhancements' ) );
			}

			$offset        += (int) $written;
			$bytes_written += (int) $written;

			// Stop if we hit the time budget (reserve time for close/updates in caller).
			if ( ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - $close_reserve ) ) {
				break;
			}
		}

		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array(
			'done'          => ( $offset >= $total_bytes ),
			'next_offset'   => min( $offset, $total_bytes ),
			'bytes_written' => (int) $bytes_written,
			'total_bytes'   => (int) $total_bytes,
		);
	}

	/**
	 * Assemble a multipart backup into a single ZIP, continuing from a previous offset.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $meta               Metadata array.
	 * @param string $backup_dir         Directory containing the part files.
	 * @param string $dest_zip_path      Absolute destination ZIP path.
	 * @param int    $offset             Current assembled byte offset.
	 * @param int    $time_budget_seconds Soft time budget (seconds).
	 * @param int    $byte_budget         Soft byte budget (bytes) for this call.
	 * @return array|WP_Error Result array with next_offset/done/bytes_written or WP_Error.
	 */
	public function assemble_to_zip_chunked( $meta, $backup_dir, $dest_zip_path, $offset, $time_budget_seconds, $byte_budget ) {
		$backup_dir          = (string) $backup_dir;
		$dest_zip_path       = (string) $dest_zip_path;
		$offset              = max( 0, (int) $offset );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );

		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return new WP_Error( 'invalid_backup_dir', __( 'Invalid backup directory.', 'admin-site-enhancements' ) );
		}
		if ( empty( $dest_zip_path ) ) {
			return new WP_Error( 'invalid_destination', __( 'Invalid destination file path.', 'admin-site-enhancements' ) );
		}
		if ( ! is_array( $meta ) ) {
			return new WP_Error( 'invalid_meta', __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
		}

		$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
		$part_bytes  = isset( $meta['part_bytes'] ) ? (int) $meta['part_bytes'] : 0;
		$parts       = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();

		if ( $total_bytes <= 0 || $part_bytes <= 0 || empty( $parts ) ) {
			return new WP_Error( 'invalid_meta', __( 'Multipart metadata is missing required fields.', 'admin-site-enhancements' ) );
		}

		if ( $offset >= $total_bytes ) {
			return array(
				'done'          => true,
				'next_offset'   => $total_bytes,
				'bytes_written' => 0,
				'total_bytes'   => $total_bytes,
			);
		}

		$start_time    = microtime( true );
		$close_reserve = 0.5;
		$bytes_written = 0;

		// Open destination in read/write mode and seek to current offset.
		$out = fopen( $dest_zip_path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $out ) {
			return new WP_Error( 'dest_open_failed', __( 'Failed to write assembled ZIP file.', 'admin-site-enhancements' ) );
		}

		// If starting from scratch, truncate any previous partial file to avoid stale trailing bytes.
		if ( 0 === $offset ) {
			@ftruncate( $out, 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( 0 !== $offset ) {
			@fseek( $out, $offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		while ( $offset < $total_bytes && $bytes_written < $byte_budget ) {
			$part_index0 = (int) floor( $offset / max( 1, $part_bytes ) ); // 0-based.
			if ( ! isset( $parts[ $part_index0 ] ) || ! is_array( $parts[ $part_index0 ] ) ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_index_invalid', __( 'Multipart metadata is inconsistent.', 'admin-site-enhancements' ) );
			}

			$part_name = isset( $parts[ $part_index0 ]['name'] ) ? sanitize_file_name( (string) $parts[ $part_index0 ]['name'] ) : '';
			$part_size = isset( $parts[ $part_index0 ]['size'] ) ? (int) $parts[ $part_index0 ]['size'] : 0;
			if ( empty( $part_name ) || $part_size <= 0 ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_invalid', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
			}

			$part_start  = $part_index0 * $part_bytes;
			$part_offset = max( 0, $offset - $part_start );
			$remaining_in_part = max( 0, $part_size - $part_offset );
			if ( 0 === $remaining_in_part ) {
				$offset = min( $total_bytes, $part_start + $part_size );
				@fseek( $out, $offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}

			$part_path = trailingslashit( $backup_dir ) . $part_name;
			if ( ! file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_missing', __( 'Backup part file not found.', 'admin-site-enhancements' ) );
			}

			$in = fopen( $part_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $in ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_open_failed', __( 'Failed to read backup part file.', 'admin-site-enhancements' ) );
			}
			if ( 0 !== $part_offset ) {
				@fseek( $in, $part_offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$remaining_budget = max( 0, $byte_budget - $bytes_written );
			$read_size        = min( 1024 * 1024, $remaining_in_part, $remaining_budget );

			$chunk = fread( $in, $read_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( false === $chunk || '' === $chunk ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'part_read_failed', __( 'Failed to read backup part file.', 'admin-site-enhancements' ) );
			}

			$written = fwrite( $out, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === $written || $written <= 0 ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'dest_write_failed', __( 'Failed to write assembled ZIP file.', 'admin-site-enhancements' ) );
			}

			$offset        += (int) $written;
			$bytes_written += (int) $written;

			if ( ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - $close_reserve ) ) {
				break;
			}
		}

		// If assembly completed, ensure the destination ZIP size matches expected bytes.
		if ( $offset >= $total_bytes ) {
			@ftruncate( $out, $total_bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array(
			'done'          => ( $offset >= $total_bytes ),
			'next_offset'   => min( $offset, $total_bytes ),
			'bytes_written' => (int) $bytes_written,
			'total_bytes'   => (int) $total_bytes,
		);
	}

	/**
	 * Read a slice of bytes from a multipart-backed logical stream.
	 *
	 * Used by site-to-site transfer to serve a chunk by logical offset without
	 * assembling the full ZIP on the source.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $meta      Metadata array.
	 * @param string $backup_dir Directory containing the parts.
	 * @param int    $offset    Byte offset into the logical stream.
	 * @param int    $length    Number of bytes to read.
	 * @return string|WP_Error Raw bytes (may be shorter at EOF) or WP_Error.
	 */
	public function read_stream_slice( $meta, $backup_dir, $offset, $length ) {
		$backup_dir = (string) $backup_dir;
		$offset     = max( 0, (int) $offset );
		$length     = max( 0, (int) $length );

		if ( $length <= 0 ) {
			return '';
		}
		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return new WP_Error( 'invalid_backup_dir', __( 'Invalid backup directory.', 'admin-site-enhancements' ) );
		}
		if ( ! is_array( $meta ) ) {
			return new WP_Error( 'invalid_meta', __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
		}

		$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
		$part_bytes  = isset( $meta['part_bytes'] ) ? (int) $meta['part_bytes'] : 0;
		$parts       = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();

		if ( $total_bytes <= 0 || $part_bytes <= 0 || empty( $parts ) ) {
			return new WP_Error( 'invalid_meta', __( 'Multipart metadata is missing required fields.', 'admin-site-enhancements' ) );
		}
		if ( $offset >= $total_bytes ) {
			return '';
		}

		$remaining = min( $length, $total_bytes - $offset );
		$out       = '';

		while ( $remaining > 0 && $offset < $total_bytes ) {
			$part_index0 = (int) floor( $offset / max( 1, $part_bytes ) );
			if ( ! isset( $parts[ $part_index0 ] ) || ! is_array( $parts[ $part_index0 ] ) ) {
				return new WP_Error( 'part_index_invalid', __( 'Multipart metadata is inconsistent.', 'admin-site-enhancements' ) );
			}

			$part_name = isset( $parts[ $part_index0 ]['name'] ) ? sanitize_file_name( (string) $parts[ $part_index0 ]['name'] ) : '';
			$part_size = isset( $parts[ $part_index0 ]['size'] ) ? (int) $parts[ $part_index0 ]['size'] : 0;
			if ( empty( $part_name ) || $part_size <= 0 ) {
				return new WP_Error( 'part_invalid', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
			}

			$part_start  = $part_index0 * $part_bytes;
			$part_offset = max( 0, $offset - $part_start );
			$available   = max( 0, $part_size - $part_offset );
			if ( 0 === $available ) {
				$offset = min( $total_bytes, $part_start + $part_size );
				continue;
			}

			$read_size = min( $remaining, $available );
			$part_path = trailingslashit( $backup_dir ) . $part_name;
			if ( ! file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				return new WP_Error( 'part_missing', __( 'Backup part file not found.', 'admin-site-enhancements' ) );
			}

			$in = fopen( $part_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $in ) {
				return new WP_Error( 'part_open_failed', __( 'Failed to read backup part file.', 'admin-site-enhancements' ) );
			}
			if ( 0 !== $part_offset ) {
				@fseek( $in, $part_offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			$chunk = fread( $in, $read_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( false === $chunk ) {
				return new WP_Error( 'part_read_failed', __( 'Failed to read backup part file.', 'admin-site-enhancements' ) );
			}

			$out      .= $chunk;
			$read_len  = strlen( $chunk );
			if ( $read_len <= 0 ) {
				return new WP_Error( 'part_read_failed', __( 'Failed to read backup part file.', 'admin-site-enhancements' ) );
			}

			$offset    += $read_len;
			$remaining -= $read_len;
		}

		return $out;
	}

	/**
	 * Get a part filename for a zip basename and part index.
	 *
	 * @since 8.7.0
	 *
	 * @param string $zip_filename ZIP filename (basename).
	 * @param int    $part_index   1-based part index.
	 * @return string Part filename (basename).
	 */
	private function get_part_filename( $zip_filename, $part_index ) {
		$zip_filename = sanitize_file_name( (string) $zip_filename );
		$part_index   = max( 1, (int) $part_index );
		return $zip_filename . '.part' . str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT );
	}
}

