<?php
/**
 * Site Backup Storage Receiver
 *
 * Implements resumable, range-based downloads used by the storage site to pull
 * backup artifacts (zip / zip.parts.json / zip.partNNN) from an origin site.
 *
 * Temp/state artifacts are stored under the normal backup directory (asenha-backups-*)
 * so the existing Clean Up tooling can discover and delete them if needed.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Storage_Receiver
 */
class ASENHA_Site_Backup_Storage_Receiver {

	/**
	 * Helper instance.
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Chunk size for range downloads (bytes).
	 *
	 * @var int
	 */
	private $chunk_bytes = 2097152; // 2MB.

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
	}

	/**
	 * Read a JSON file safely.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute path.
	 * @return array|null Array on success, null on failure/empty.
	 */
	private function read_json_file_safe( $path ) {
		$path = (string) $path;
		if ( '' === $path || ! file_exists( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $path );
		if ( false === $content || '' === $content ) {
			return null;
		}
		$data = json_decode( (string) $content, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Receive one chunk of an artifact into storage.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $origin          Origin record (storage settings entry).
	 * @param string $source_url      Origin file URL.
	 * @param string $artifact_base   Artifact basename (zip or .parts.json or .partNNN).
	 * @return array|WP_Error Progress payload.
	 */
	public function receive_artifact_step( $origin, $source_url, $artifact_base ) {
		$origin        = is_array( $origin ) ? $origin : array();
		$origin_id     = isset( $origin['origin_id'] ) ? sanitize_text_field( (string) $origin['origin_id'] ) : '';
		$origin_url    = isset( $origin['origin_site_url'] ) ? esc_url_raw( (string) $origin['origin_site_url'] ) : '';
		$storage_subdir = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';

		$source_url    = esc_url_raw( (string) $source_url );
		$artifact_base = $this->helper->sanitize_backup_filename_basename( (string) $artifact_base );

		if ( '' === $origin_id || '' === $origin_url || '' === $storage_subdir || '' === $source_url || '' === $artifact_base ) {
			return new WP_Error( 'asenha_storage_receive_invalid_args', __( 'Invalid receive parameters.', 'admin-site-enhancements' ) );
		}

		// Ensure backup dir exists for temp/state artifacts.
		$backup_dir = (string) $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();

		// Ensure storage origin directory exists.
		$origin_dir = $this->helper->ensure_storage_origin_directory( $storage_subdir );
		if ( is_wp_error( $origin_dir ) ) {
			return $origin_dir;
		}
		$origin_dir = (string) $origin_dir;

		// Deterministic op id for resumable receive.
		$op_id = substr( md5( $origin_id . '|' . $artifact_base . '|' . $source_url ), 0, 20 );
		$state_path = trailingslashit( $backup_dir ) . 'storage_receive_state_' . sanitize_file_name( $op_id ) . '.json';
		$tmp_path   = trailingslashit( $backup_dir ) . 'temp_storage_receive_' . sanitize_file_name( $op_id ) . '.part';

		$final_path = trailingslashit( $origin_dir ) . $artifact_base;

		// If final exists, treat as completed.
		if ( file_exists( $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$this->cleanup_receive_sidecars( $state_path, $tmp_path );

			return array(
				'status'         => 'completed',
				'bytes_received' => (int) filesize( $final_path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				'total_bytes'    => (int) filesize( $final_path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				'message'        => __( 'Already received.', 'admin-site-enhancements' ),
			);
		}

		$state = array(
			'op_id'          => $op_id,
			'origin_id'      => $origin_id,
			'artifact'       => $artifact_base,
			'source_url'     => $source_url,
			'status'         => 'downloading',
			'bytes_received' => 0,
			'total_bytes'    => 0,
			'started_at'     => time(),
			'last_update'    => time(),
		);
		if ( file_exists( $state_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$existing = $this->read_json_file_safe( $state_path );
			if ( is_array( $existing ) ) {
				$state = array_merge( $state, $existing );
			}
		}

		// Resume bytes based on tmp file size.
		$bytes_received = 0;
		if ( file_exists( $tmp_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$bytes_received = (int) filesize( $tmp_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $bytes_received < 0 ) {
				$bytes_received = 0;
			}
		}

		$total_bytes = isset( $state['total_bytes'] ) ? max( 0, (int) $state['total_bytes'] ) : 0;
		if ( $total_bytes <= 0 ) {
			$probe = $this->probe_range_support_and_total_bytes( $source_url );
			if ( is_wp_error( $probe ) ) {
				// If range requests are unsupported, fall back to a single streamed download (non-resumable).
				if ( 'asenha_storage_receive_no_range' === $probe->get_error_code() ) {
					// Start from scratch for the fallback.
					if ( file_exists( $tmp_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $tmp_path );
					}

					$state['status']      = 'downloading_stream';
					$state['total_bytes'] = 0;
					$state['bytes_received'] = 0;
					$state['last_update'] = time();
					$this->helper->atomic_write_json_file( $state_path, $state );

					$response = wp_remote_get(
						$source_url,
						array(
							'timeout'     => 120,
							'redirection' => 3,
							'sslverify'   => true,
							'stream'      => true,
							'filename'    => $tmp_path,
						)
					);
					if ( is_wp_error( $response ) ) {
						return $response;
					}
					$code = (int) wp_remote_retrieve_response_code( $response );
					if ( $code < 200 || $code >= 300 ) {
						return new WP_Error(
							'asenha_storage_receive_stream_failed',
							/* translators: %d: HTTP response code */
							sprintf( __( 'Origin server download failed (HTTP %d).', 'admin-site-enhancements' ), $code )
						);
					}

					clearstatcache( true, $tmp_path );
					$bytes = file_exists( $tmp_path ) ? (int) filesize( $tmp_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( $bytes <= 0 ) {
						return new WP_Error( 'asenha_storage_receive_stream_empty', __( 'Downloaded file is empty.', 'admin-site-enhancements' ) );
					}

					return $this->finalize_receive( $tmp_path, $final_path, $state_path, $bytes, $bytes );
				}
				return $probe;
			}
			$total_bytes = (int) $probe;
			$state['total_bytes'] = $total_bytes;
		}

		// Completed?
		if ( $total_bytes > 0 && $bytes_received >= $total_bytes ) {
			return $this->finalize_receive( $tmp_path, $final_path, $state_path, $bytes_received, $total_bytes );
		}

		$end = $bytes_received + $this->chunk_bytes - 1;
		if ( $total_bytes > 0 ) {
			$end = min( $end, $total_bytes - 1 );
		}

		$response = wp_remote_get(
			$source_url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => true,
				'headers'     => array(
					'Range' => 'bytes=' . $bytes_received . '-' . $end,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 416 === $code && $total_bytes > 0 && $bytes_received >= $total_bytes ) {
			return $this->finalize_receive( $tmp_path, $final_path, $state_path, $bytes_received, $total_bytes );
		}
		if ( 206 !== $code ) {
			return new WP_Error( 'asenha_storage_receive_range_failed', __( 'Origin server did not return a partial content response (range download).', 'admin-site-enhancements' ) );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || '' === $body ) {
			return new WP_Error( 'asenha_storage_receive_empty_chunk', __( 'Received an empty response while downloading.', 'admin-site-enhancements' ) );
		}

		// Append chunk to temp file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = file_put_contents( $tmp_path, $body, FILE_APPEND | LOCK_EX );
		if ( false === $written ) {
			return new WP_Error( 'asenha_storage_receive_write_failed', __( 'Failed to write download chunk to disk.', 'admin-site-enhancements' ) );
		}

		$bytes_received += (int) $written;
		$state['bytes_received'] = $bytes_received;
		$state['last_update']    = time();

		$this->helper->atomic_write_json_file( $state_path, $state );

		// Completed?
		if ( $total_bytes > 0 && $bytes_received >= $total_bytes ) {
			return $this->finalize_receive( $tmp_path, $final_path, $state_path, $bytes_received, $total_bytes );
		}

		$percent = $total_bytes > 0 ? ( $bytes_received / $total_bytes ) * 100 : 0;

		return array(
			'status'         => 'downloading',
			'bytes_received' => (int) $bytes_received,
			'total_bytes'    => (int) $total_bytes,
			'percent'        => (float) $percent,
			'message'        => __( 'Downloading', 'admin-site-enhancements' ),
		);
	}

	/**
	 * Probe whether the origin URL supports range and return total size.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url File URL.
	 * @return int|WP_Error Total bytes.
	 */
	private function probe_range_support_and_total_bytes( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url ) {
			return new WP_Error( 'asenha_storage_receive_invalid_url', __( 'Invalid origin URL.', 'admin-site-enhancements' ) );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => true,
				'headers'     => array(
					'Range' => 'bytes=0-0',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 206 !== $code ) {
			return new WP_Error( 'asenha_storage_receive_no_range', __( 'Origin server does not support range requests for this URL.', 'admin-site-enhancements' ) );
		}

		$headers = wp_remote_retrieve_headers( $response );
		$cr = '';
		if ( is_object( $headers ) && isset( $headers['content-range'] ) ) {
			$cr = (string) $headers['content-range'];
		} elseif ( is_array( $headers ) && isset( $headers['content-range'] ) ) {
			$cr = (string) $headers['content-range'];
		}
		$cr = trim( $cr );
		if ( '' === $cr || 1 !== preg_match( '/\\/([0-9]+)$/', $cr, $m ) ) {
			return new WP_Error( 'asenha_storage_receive_unknown_size', __( 'Unable to determine remote file size.', 'admin-site-enhancements' ) );
		}

		$total = (int) $m[1];
		if ( $total <= 0 ) {
			return new WP_Error( 'asenha_storage_receive_unknown_size', __( 'Unable to determine remote file size.', 'admin-site-enhancements' ) );
		}

		return $total;
	}

	/**
	 * Finalize receive by moving temp file into the storage origin directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $tmp_path    Temp file path in backup dir.
	 * @param string $final_path  Final path in storage dir.
	 * @param string $state_path  State file path.
	 * @param int    $bytes       Bytes received.
	 * @param int    $total       Total bytes.
	 * @return array|WP_Error
	 */
	private function finalize_receive( $tmp_path, $final_path, $state_path, $bytes, $total ) {
		$tmp_path   = (string) $tmp_path;
		$final_path = (string) $final_path;
		$state_path = (string) $state_path;
		$bytes      = (int) $bytes;
		$total      = (int) $total;

		// Ensure destination directory exists.
		$final_dir = dirname( $final_path );
		if ( ! is_dir( $final_dir ) ) {
			if ( ! wp_mkdir_p( $final_dir ) ) {
				return new WP_Error( 'asenha_storage_receive_finalize_failed', __( 'Failed to create destination directory.', 'admin-site-enhancements' ) );
			}
		}

		// Overwrite if exists (best-effort).
		if ( file_exists( $final_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $final_path );
		}

		// Move into place.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$moved = @rename( $tmp_path, $final_path );
		if ( ! $moved ) {
			// Fallback: copy + delete.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			$copied = @copy( $tmp_path, $final_path );
			if ( ! $copied ) {
				return new WP_Error( 'asenha_storage_receive_finalize_failed', __( 'Failed to finalize downloaded file.', 'admin-site-enhancements' ) );
			}
			wp_delete_file( $tmp_path );
		}

		// Clean up state file.
		if ( file_exists( $state_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $state_path );
		}

		return array(
			'status'         => 'completed',
			'bytes_received' => $bytes > 0 ? $bytes : ( $total > 0 ? $total : 0 ),
			'total_bytes'    => $total > 0 ? $total : ( $bytes > 0 ? $bytes : 0 ),
			'percent'        => 100,
			'message'        => __( 'Download completed', 'admin-site-enhancements' ),
		);
	}

	/**
	 * Best-effort cleanup of receive sidecar files.
	 *
	 * @since 8.7.0
	 *
	 * @param string $state_path Receive state JSON path.
	 * @param string $tmp_path   Receive temp-part path.
	 * @return void
	 */
	private function cleanup_receive_sidecars( $state_path, $tmp_path ) {
		$state_path = (string) $state_path;
		$tmp_path   = (string) $tmp_path;

		foreach ( array( $state_path, $tmp_path ) as $path ) {
			if ( '' === $path ) {
				continue;
			}
			if ( file_exists( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $path );
			}
		}
	}
}

