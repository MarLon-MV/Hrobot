<?php
/**
 * Site Backup WebDAV Client
 *
 * Minimal WebDAV client used by the Site Backup module.
 *
 * Supports:
 * - testing and creating remote folders,
 * - streaming uploads from local files,
 * - downloading remote files to local paths,
 * - deleting remote files and folders.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_WebDAV_Client
 */
class ASENHA_Site_Backup_WebDAV_Client {

	/**
	 * pCloud WebDAV host for US-region accounts.
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private const PCLOUD_WEBDAV_HOST_US = 'webdav.pcloud.com';

	/**
	 * pCloud WebDAV host for EU-region accounts.
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private const PCLOUD_WEBDAV_HOST_EU = 'ewebdav.pcloud.com';

	/**
	 * Normalize a remote WebDAV path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Raw path.
	 * @return string
	 */
	public function normalize_remote_path( $path ) {
		$path = is_string( $path ) ? $path : '';
		$path = trim( $path );
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );

		if ( false !== strpos( $path, "\0" ) ) {
			return '/';
		}

		if ( preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
			return '/';
		}

		if ( '' === $path ) {
			return '/';
		}

		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}

		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
		}

		return $path;
	}

	/**
	 * Normalize a WebDAV base URL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base URL.
	 * @return string
	 */
	public function sanitize_base_url( $base_url ) {
		$base_url = esc_url_raw( (string) $base_url );
		return untrailingslashit( $base_url );
	}

	/**
	 * Ensure the target directory exists, creating any missing segments.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base WebDAV URL.
	 * @param string $username WebDAV username.
	 * @param string $password WebDAV password.
	 * @param string $path     Remote directory path.
	 * @return true|WP_Error
	 */
	public function ensure_dir_recursive( $base_url, $username, $password, $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( '/' === $path ) {
			return true;
		}

		$parts   = array_filter( explode( '/', ltrim( $path, '/' ) ), 'strlen' );
		$current = '';

		foreach ( $parts as $part ) {
			$current .= '/' . $part;
			$exists = $this->path_exists( $base_url, $username, $password, $current );
			if ( is_wp_error( $exists ) ) {
				return $exists;
			}

			if ( $exists ) {
				continue;
			}

			$created = $this->create_directory( $base_url, $username, $password, $current );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
		}

		return true;
	}

	/**
	 * Create a remote WebDAV directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base WebDAV URL.
	 * @param string $username WebDAV username.
	 * @param string $password WebDAV password.
	 * @param string $path     Remote directory path.
	 * @return true|WP_Error
	 */
	public function create_directory( $base_url, $username, $password, $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( '/' === $path ) {
			return true;
		}

		$response = $this->perform_request(
			'MKCOL',
			$this->build_resource_url( $base_url, $path ),
			array(
				'headers' => $this->build_auth_headers( $username, $password ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 200, 201, 204 ), true ) ) {
			return true;
		}

		if ( 405 === $code ) {
			return true;
		}

		return new WP_Error(
			'asenha_webdav_mkcol_failed',
			$this->build_http_error_message( 'create the remote folder', $code, wp_remote_retrieve_body( $response ), $base_url )
		);
	}

	/**
	 * Delete a remote WebDAV file or directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base WebDAV URL.
	 * @param string $username WebDAV username.
	 * @param string $password WebDAV password.
	 * @param string $path     Remote path.
	 * @return true|WP_Error
	 */
	public function delete_path( $base_url, $username, $password, $path ) {
		$response = $this->perform_request(
			'DELETE',
			$this->build_resource_url( $base_url, $path ),
			array(
				'headers' => $this->build_auth_headers( $username, $password ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 200, 202, 204 ), true ) ) {
			return true;
		}

		if ( 404 === $code ) {
			return new WP_Error( 'asenha_webdav_not_found', __( 'Remote file was not found.', 'admin-site-enhancements' ) );
		}

		return new WP_Error(
			'asenha_webdav_delete_failed',
			$this->build_http_error_message( 'delete the remote file', $code, wp_remote_retrieve_body( $response ), $base_url )
		);
	}

	/**
	 * Upload a local file to a remote WebDAV path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url     Base WebDAV URL.
	 * @param string $username     WebDAV username.
	 * @param string $password     WebDAV password.
	 * @param string $remote_path  Remote destination path.
	 * @param string $file_path    Local file path.
	 * @param string $content_type Content type.
	 * @return true|WP_Error
	 */
	public function upload_file_from_path( $base_url, $username, $password, $remote_path, $file_path, $content_type = 'application/octet-stream' ) {
		$base_url    = $this->sanitize_base_url( $base_url );
		$remote_path = $this->normalize_remote_path( $remote_path );
		$file_path   = (string) $file_path;

		if ( '' === $base_url || '/' === $remote_path || '' === $file_path ) {
			return new WP_Error( 'asenha_webdav_missing_upload_params', __( 'Missing WebDAV upload parameters.', 'admin-site-enhancements' ) );
		}

		if ( ! function_exists( 'curl_init' ) ) {
			return new WP_Error( 'asenha_webdav_curl_unavailable', __( 'cURL is required for WebDAV uploads on this server.', 'admin-site-enhancements' ) );
		}

		if ( ! file_exists( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'asenha_webdav_file_missing', __( 'Local backup artifact was not found.', 'admin-site-enhancements' ) );
		}

		$file_size = filesize( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filesize
		if ( false === $file_size || $file_size < 0 ) {
			return new WP_Error( 'asenha_webdav_file_size_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
		}

		$handle = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
		if ( false === $handle ) {
			return new WP_Error( 'asenha_webdav_file_open_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
		}

		$headers = $this->build_auth_headers( $username, $password );
		$headers['Content-Type'] = is_string( $content_type ) && '' !== $content_type ? $content_type : 'application/octet-stream';
		$resource_urls = $this->get_retryable_resource_urls( $base_url, $remote_path );
		$last_body     = '';
		$last_code     = 0;
		$last_curl_err = '';

		foreach ( $resource_urls as $attempt_index => $resource_url ) {
			if ( $attempt_index > 0 ) {
				rewind( $handle );
			}

			$ch = curl_init( $resource_url );
			if ( false === $ch ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return new WP_Error( 'asenha_webdav_curl_init_failed', __( 'Failed to initialize WebDAV upload.', 'admin-site-enhancements' ) );
			}

			curl_setopt( $ch, CURLOPT_UPLOAD, true );
			curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, 'PUT' );
			curl_setopt( $ch, CURLOPT_INFILE, $handle );
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 20 );
			curl_setopt( $ch, CURLOPT_TIMEOUT, 0 );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, true );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 2 );
			curl_setopt( $ch, CURLOPT_HTTPHEADER, $this->format_headers_for_curl( $headers ) );

			if ( defined( 'CURLOPT_INFILESIZE_LARGE' ) ) {
				curl_setopt( $ch, CURLOPT_INFILESIZE_LARGE, (int) $file_size );
			} else {
				curl_setopt( $ch, CURLOPT_INFILESIZE, (int) $file_size );
			}

			$body      = curl_exec( $ch );
			$curl_err  = curl_error( $ch );
			$http_code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

			curl_close( $ch );

			if ( false === $body ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return new WP_Error(
					'asenha_webdav_upload_failed',
					'' !== $curl_err ? sanitize_text_field( $curl_err ) : __( 'WebDAV upload failed.', 'admin-site-enhancements' )
				);
			}

			if ( in_array( $http_code, array( 200, 201, 204 ), true ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return true;
			}

			$last_body     = is_string( $body ) ? $body : '';
			$last_code     = $http_code;
			$last_curl_err = is_string( $curl_err ) ? $curl_err : '';

			if ( 401 === $http_code && $attempt_index < count( $resource_urls ) - 1 ) {
				continue;
			}

			break;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose

		if ( '' !== $last_curl_err && 0 === $last_code ) {
			return new WP_Error( 'asenha_webdav_upload_failed', sanitize_text_field( $last_curl_err ) );
		}

		if ( ! in_array( $last_code, array( 200, 201, 204 ), true ) ) {
			return new WP_Error(
				'asenha_webdav_upload_failed',
				$this->build_http_error_message( 'upload the file', $last_code, $last_body, $base_url )
			);
		}

		return true;
	}

	/**
	 * Download a remote WebDAV file to a local path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url    Base WebDAV URL.
	 * @param string $username    WebDAV username.
	 * @param string $password    WebDAV password.
	 * @param string $remote_path Remote file path.
	 * @param string $dest_path   Local destination path.
	 * @return true|WP_Error
	 */
	public function download_file_to_path( $base_url, $username, $password, $remote_path, $dest_path ) {
		$base_url    = $this->sanitize_base_url( $base_url );
		$remote_path = $this->normalize_remote_path( $remote_path );
		$dest_path   = (string) $dest_path;

		if ( '' === $base_url || '/' === $remote_path || '' === $dest_path ) {
			return new WP_Error( 'asenha_webdav_missing_download_params', __( 'Missing WebDAV download parameters.', 'admin-site-enhancements' ) );
		}

		if ( function_exists( 'curl_init' ) ) {
			$resource_urls = $this->get_retryable_resource_urls( $base_url, $remote_path );
			$last_code     = 0;
			$last_curl_err = '';

			foreach ( $resource_urls as $attempt_index => $resource_url ) {
				$handle = @fopen( $dest_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
				if ( false === $handle ) {
					return new WP_Error( 'asenha_webdav_download_prepare_failed', __( 'Failed to prepare WebDAV download.', 'admin-site-enhancements' ) );
				}

				$ch = curl_init( $resource_url );
				if ( false === $ch ) {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
					return new WP_Error( 'asenha_webdav_curl_init_failed', __( 'Failed to initialize WebDAV download.', 'admin-site-enhancements' ) );
				}

				curl_setopt( $ch, CURLOPT_HTTPGET, true );
				curl_setopt( $ch, CURLOPT_FILE, $handle );
				curl_setopt( $ch, CURLOPT_HEADER, false );
				curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 20 );
				curl_setopt( $ch, CURLOPT_TIMEOUT, 0 );
				curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, true );
				curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 2 );
				curl_setopt( $ch, CURLOPT_HTTPHEADER, $this->format_headers_for_curl( $this->build_auth_headers( $username, $password ) ) );

				$result    = curl_exec( $ch );
				$curl_err  = curl_error( $ch );
				$http_code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

				curl_close( $ch );
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose

				if ( false === $result ) {
					return new WP_Error(
						'asenha_webdav_download_failed',
						'' !== $curl_err ? sanitize_text_field( $curl_err ) : __( 'WebDAV download failed.', 'admin-site-enhancements' )
					);
				}

				if ( in_array( $http_code, array( 200, 206 ), true ) ) {
					return true;
				}

				$last_code     = $http_code;
				$last_curl_err = is_string( $curl_err ) ? $curl_err : '';

				if ( 401 === $http_code && $attempt_index < count( $resource_urls ) - 1 ) {
					continue;
				}

				break;
			}

			if ( '' !== $last_curl_err && 0 === $last_code ) {
				return new WP_Error( 'asenha_webdav_download_failed', sanitize_text_field( $last_curl_err ) );
			}

			if ( ! in_array( $last_code, array( 200, 206 ), true ) ) {
				return new WP_Error(
					'asenha_webdav_download_failed',
					$this->build_http_error_message( 'download the file', $last_code, '', $base_url )
				);
			}

			return true;
		}

		$response = $this->perform_request(
			'GET',
			$this->build_resource_url( $base_url, $remote_path ),
			array(
				'headers'  => $this->build_auth_headers( $username, $password ),
				'stream'   => true,
				'filename' => $dest_path,
				'timeout'  => 300,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $code, array( 200, 206 ), true ) ) {
			return new WP_Error(
				'asenha_webdav_download_failed',
				$this->build_http_error_message( 'download the file', $code, wp_remote_retrieve_body( $response ), $base_url )
			);
		}

		return true;
	}

	/**
	 * Stat a remote WebDAV file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url    Base WebDAV URL.
	 * @param string $username    WebDAV username.
	 * @param string $password    WebDAV password.
	 * @param string $remote_path Remote file path.
	 * @return array|WP_Error { size:int }
	 */
	public function stat_remote_file( $base_url, $username, $password, $remote_path ) {
		$base_url    = $this->sanitize_base_url( $base_url );
		$remote_path = $this->normalize_remote_path( $remote_path );

		if ( '' === $base_url || '/' === $remote_path ) {
			return new WP_Error( 'asenha_webdav_missing_stat_params', __( 'Missing WebDAV file parameters.', 'admin-site-enhancements' ) );
		}

		$response = $this->perform_request(
			'PROPFIND',
			$this->build_resource_url( $base_url, $remote_path ),
			array(
				'headers' => array_merge(
					$this->build_auth_headers( $username, $password ),
					array(
						'Depth'        => '0',
						'Content-Type' => 'application/xml; charset=utf-8',
					)
				),
				'body'    => '',
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $code, array( 200, 207 ), true ) ) {
			if ( 404 === $code ) {
				return new WP_Error( 'asenha_webdav_not_found', __( 'Remote file was not found.', 'admin-site-enhancements' ) );
			}
			return new WP_Error(
				'asenha_webdav_stat_failed',
				$this->build_http_error_message( 'read remote file metadata', $code, wp_remote_retrieve_body( $response ), $base_url )
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );
		$size = $this->parse_content_length_from_propfind_body( $body );
		if ( $size <= 0 ) {
			return new WP_Error( 'asenha_webdav_unknown_size', __( 'Unable to determine WebDAV file size.', 'admin-site-enhancements' ) );
		}

		return array( 'size' => $size );
	}

	/**
	 * Download a remote WebDAV file in resumable range chunks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url            Base WebDAV URL.
	 * @param string $username            WebDAV username.
	 * @param string $password            WebDAV password.
	 * @param string $remote_path         Remote file path.
	 * @param string $local_path          Local destination path.
	 * @param int    $offset              Resume offset.
	 * @param int    $byte_budget         Maximum bytes this call may download.
	 * @param int    $time_budget_seconds Maximum seconds this call may run.
	 * @param int    $expected_size       Expected file size.
	 * @param int    $http_chunk_bytes    HTTP range size.
	 * @return array|WP_Error
	 */
	public function download_file_chunked( $base_url, $username, $password, $remote_path, $local_path, $offset, $byte_budget, $time_budget_seconds, $expected_size = 0, $http_chunk_bytes = 1048576 ) {
		$base_url            = $this->sanitize_base_url( $base_url );
		$remote_path         = $this->normalize_remote_path( $remote_path );
		$local_path          = (string) $local_path;
		$offset              = max( 0, (int) $offset );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$expected_size       = max( 0, (int) $expected_size );
		$http_chunk_bytes    = max( 64 * 1024, (int) $http_chunk_bytes );

		if ( '' === $base_url || '/' === $remote_path || '' === $local_path ) {
			return new WP_Error( 'asenha_webdav_missing_download_params', __( 'Missing WebDAV download parameters.', 'admin-site-enhancements' ) );
		}

		$total = $expected_size;
		if ( $total <= 0 ) {
			$stat = $this->stat_remote_file( $base_url, $username, $password, $remote_path );
			if ( is_wp_error( $stat ) ) {
				return $stat;
			}
			$total = isset( $stat['size'] ) ? max( 0, (int) $stat['size'] ) : 0;
		}
		if ( $total <= 0 ) {
			return new WP_Error( 'asenha_webdav_remote_empty', __( 'Remote file is empty or not found.', 'admin-site-enhancements' ) );
		}
		if ( $offset >= $total ) {
			return array(
				'next_offset'    => $total,
				'done'           => true,
				'bytes_received' => 0,
				'total_bytes'    => $total,
			);
		}

		$local_dir = dirname( $local_path );
		if ( $local_dir && ! is_dir( $local_dir ) ) {
			wp_mkdir_p( $local_dir );
		}

		$received = 0;
		$start_at = microtime( true );

		while ( $received < $byte_budget && ( microtime( true ) - $start_at ) < $time_budget_seconds && ( $offset + $received ) < $total ) {
			$chunk_end = min( $total - 1, $offset + $received + min( $http_chunk_bytes, $byte_budget - $received ) - 1 );
			$range     = 'bytes=' . ( $offset + $received ) . '-' . $chunk_end;
			$response  = $this->perform_request(
				'GET',
				$this->build_resource_url( $base_url, $remote_path ),
				array(
					'timeout' => max( 30, $time_budget_seconds + 15 ),
					'headers' => array_merge(
						$this->build_auth_headers( $username, $password ),
						array(
							'Range' => $range,
						)
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 416 === $code && $offset + $received >= $total ) {
				break;
			}
			if ( 206 !== $code ) {
				return new WP_Error(
					'asenha_webdav_range_unsupported',
					$this->build_http_error_message( 'download the file range', $code, wp_remote_retrieve_body( $response ), $base_url )
				);
			}

			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || '' === $body ) {
				break;
			}

			$written = file_put_contents( $local_path, $body, ( 0 === $offset && 0 === $received ) ? 0 : FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $written ) {
				return new WP_Error( 'asenha_webdav_download_write_failed', __( 'Failed to write download chunk to disk.', 'admin-site-enhancements' ) );
			}

			$received += (int) $written;
		}

		$next = min( $total, $offset + $received );

		return array(
			'next_offset'    => (int) $next,
			'done'           => ( $next >= $total ),
			'bytes_received' => (int) $received,
			'total_bytes'    => (int) $total,
		);
	}

	/**
	 * Check if a remote path exists.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base WebDAV URL.
	 * @param string $username WebDAV username.
	 * @param string $password WebDAV password.
	 * @param string $path     Remote path.
	 * @return bool|WP_Error
	 */
	private function path_exists( $base_url, $username, $password, $path ) {
		$response = $this->perform_request(
			'PROPFIND',
			$this->build_resource_url( $base_url, $path ),
			array(
				'headers' => array_merge(
					$this->build_auth_headers( $username, $password ),
					array(
						'Depth'        => '0',
						'Content-Type' => 'application/xml; charset=utf-8',
					)
				),
				'body'    => '',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 200, 207 ), true ) ) {
			return true;
		}

		if ( 404 === $code ) {
			return false;
		}

		return new WP_Error(
			'asenha_webdav_probe_failed',
			$this->build_http_error_message( 'access the remote path', $code, wp_remote_retrieve_body( $response ), $base_url )
		);
	}

	/**
	 * Parse getcontentlength from a WebDAV PROPFIND body.
	 *
	 * @since 8.7.0
	 *
	 * @param string $body PROPFIND XML body.
	 * @return int
	 */
	private function parse_content_length_from_propfind_body( $body ) {
		$body = is_string( $body ) ? $body : '';
		if ( '' === $body ) {
			return 0;
		}

		if ( 1 === preg_match( '#<[^>]*getcontentlength[^>]*>\s*([0-9]+)\s*</[^>]*getcontentlength>#i', $body, $matches ) ) {
			return max( 0, (int) $matches[1] );
		}

		return 0;
	}

	/**
	 * Build an absolute resource URL for a remote path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base WebDAV URL.
	 * @param string $path     Remote path.
	 * @return string
	 */
	private function build_resource_url( $base_url, $path ) {
		$base_url = $this->sanitize_base_url( $base_url );
		$path     = $this->normalize_remote_path( $path );

		if ( '/' === $path ) {
			return trailingslashit( $base_url );
		}

		$segments = array_filter( explode( '/', ltrim( $path, '/' ) ), 'strlen' );
		$segments = array_map( 'rawurlencode', $segments );

		return trailingslashit( $base_url ) . implode( '/', $segments );
	}

	/**
	 * Build request headers including HTTP Basic auth.
	 *
	 * @since 8.7.0
	 *
	 * @param string $username WebDAV username.
	 * @param string $password WebDAV password.
	 * @return array<string,string>
	 */
	private function build_auth_headers( $username, $password ) {
		$token = base64_encode( (string) $username . ':' . (string) $password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		return array(
			'Authorization' => 'Basic ' . $token,
		);
	}

	/**
	 * Get the resource URLs to try for a request.
	 *
	 * pCloud has separate WebDAV hosts for US and EU regions. If one host
	 * returns 401, we retry once against the sibling host because users often
	 * know their credentials but not the region-specific endpoint.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_url Base WebDAV URL.
	 * @param string $path     Remote path.
	 * @return string[]
	 */
	private function get_retryable_resource_urls( $base_url, $path ) {
		$resource_url = $this->build_resource_url( $base_url, $path );
		$urls         = array( $resource_url );
		$retry_url    = $this->get_alternate_pcloud_url( $resource_url );

		if ( '' !== $retry_url && $retry_url !== $resource_url ) {
			$urls[] = $retry_url;
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Determine whether a URL targets pCloud WebDAV.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url URL to inspect.
	 * @return bool
	 */
	private function is_pcloud_url( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		$host = strtolower( (string) $parts['host'] );

		return in_array( $host, array( self::PCLOUD_WEBDAV_HOST_US, self::PCLOUD_WEBDAV_HOST_EU ), true );
	}

	/**
	 * Build the alternate pCloud WebDAV URL for a request.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Source URL.
	 * @return string
	 */
	private function get_alternate_pcloud_url( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( (string) $parts['host'] );

		if ( self::PCLOUD_WEBDAV_HOST_US === $host ) {
			$parts['host'] = self::PCLOUD_WEBDAV_HOST_EU;
		} elseif ( self::PCLOUD_WEBDAV_HOST_EU === $host ) {
			$parts['host'] = self::PCLOUD_WEBDAV_HOST_US;
		} else {
			return '';
		}

		return $this->build_url_from_parts( $parts );
	}

	/**
	 * Build a URL string from parsed URL parts.
	 *
	 * @since 8.7.0
	 *
	 * @param array $parts Parsed URL parts.
	 * @return string
	 */
	private function build_url_from_parts( $parts ) {
		$parts    = is_array( $parts ) ? $parts : array();
		$scheme   = isset( $parts['scheme'] ) ? (string) $parts['scheme'] : 'https';
		$user     = isset( $parts['user'] ) ? (string) $parts['user'] : '';
		$pass     = isset( $parts['pass'] ) ? (string) $parts['pass'] : '';
		$host     = isset( $parts['host'] ) ? (string) $parts['host'] : '';
		$port     = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$path     = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$query    = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? (string) $parts['fragment'] : '';
		$auth     = '';

		if ( '' !== $user ) {
			$auth = rawurlencode( $user );
			if ( '' !== $pass ) {
				$auth .= ':' . rawurlencode( $pass );
			}
			$auth .= '@';
		}

		return $scheme . '://' . $auth . $host . ( $port > 0 ? ':' . $port : '' ) . $path . ( '' !== $query ? '?' . $query : '' ) . ( '' !== $fragment ? '#' . $fragment : '' );
	}

	/**
	 * Get the provider-specific guidance for pCloud 401 responses.
	 *
	 * @since 8.7.0
	 *
	 * @return string
	 */
	private function get_pcloud_401_guidance() {
		return __( 'For pCloud, a 401 can mean the wrong WebDAV URL was used (`webdav.pcloud.com` for US or `ewebdav.pcloud.com` for EU), WebDAV is unavailable on the current plan, or pCloud still requires email approval or blocks WebDAV while 2FA is enabled.', 'admin-site-enhancements' );
	}

	/**
	 * Format headers for cURL.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,string> $headers Headers map.
	 * @return string[]
	 */
	private function format_headers_for_curl( $headers ) {
		$formatted = array();

		foreach ( (array) $headers as $name => $value ) {
			$name  = sanitize_text_field( (string) $name );
			$value = is_string( $value ) ? $value : '';
			if ( '' === $name ) {
				continue;
			}

			$formatted[] = $name . ': ' . $value;
		}

		return $formatted;
	}

	/**
	 * Perform a WebDAV HTTP request.
	 *
	 * @since 8.7.0
	 *
	 * @param string $method HTTP method.
	 * @param string $url    Target URL.
	 * @param array  $args   Additional request args.
	 * @return array|WP_Error
	 */
	private function perform_request( $method, $url, $args = array() ) {
		$method = strtoupper( sanitize_text_field( (string) $method ) );
		$url    = esc_url_raw( (string) $url );
		$args   = is_array( $args ) ? $args : array();

		$request_args = array_merge(
			array(
				'method'      => $method,
				'timeout'     => 30,
				'redirection' => 5,
				'sslverify'   => true,
			),
			$args
		);

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 !== $code || ! $this->is_pcloud_url( $url ) ) {
			return $response;
		}

		$retry_url = $this->get_alternate_pcloud_url( $url );
		if ( '' === $retry_url || $retry_url === $url ) {
			return $response;
		}

		$retry_response = wp_remote_request( $retry_url, $request_args );

		if ( is_wp_error( $retry_response ) ) {
			return $response;
		}

		return $retry_response;
	}

	/**
	 * Build a readable HTTP error message.
	 *
	 * @since 8.7.0
	 *
	 * @param string $action    Action description.
	 * @param int    $http_code HTTP response code.
	 * @param string $body      Response body.
	 * @param string $url       Request URL or base URL.
	 * @return string
	 */
	private function build_http_error_message( $action, $http_code, $body, $url = '' ) {
		$action = sanitize_text_field( (string) $action );
		$body   = is_string( $body ) ? trim( $body ) : '';
		$url    = esc_url_raw( (string) $url );
		$detail = '';

		if ( '' !== $body ) {
			$json = json_decode( $body, true );
			if ( is_array( $json ) ) {
				if ( isset( $json['message'] ) && is_string( $json['message'] ) ) {
					$detail = sanitize_text_field( $json['message'] );
				}
			} else {
				$detail = wp_strip_all_tags( $body );
				$detail = preg_replace( '/\s+/', ' ', (string) $detail );
				$detail = trim( (string) $detail );
				$detail = sanitize_text_field( $detail );
			}
		}

		if ( 401 === (int) $http_code && $this->is_pcloud_url( $url ) ) {
			$message = sprintf(
				/* translators: 1: attempted WebDAV action, 2: HTTP status code */
				__( 'Failed to %1$s over WebDAV (HTTP %2$d).', 'admin-site-enhancements' ),
				$action,
				(int) $http_code
			);

			if ( '' !== $detail ) {
				$message .= ' ' . sprintf(
					/* translators: %s: pCloud response detail */
					__( 'pCloud replied: %s', 'admin-site-enhancements' ),
					$detail
				);
			}

			return $message . ' ' . $this->get_pcloud_401_guidance();
		}

		if ( '' !== $detail ) {
			return sprintf(
				/* translators: 1: attempted WebDAV action, 2: HTTP status code, 3: error detail */
				__( 'Failed to %1$s over WebDAV (HTTP %2$d): %3$s', 'admin-site-enhancements' ),
				$action,
				(int) $http_code,
				$detail
			);
		}

		return sprintf(
			/* translators: 1: attempted WebDAV action, 2: HTTP status code */
			__( 'Failed to %1$s over WebDAV (HTTP %2$d).', 'admin-site-enhancements' ),
			$action,
			(int) $http_code
		);
	}
}
