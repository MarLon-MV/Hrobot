<?php
/**
 * Site Backup Remote Retriever
 *
 * Protocol-aware stat + chunked download for remote restore sources.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Remote_Retriever
 */
class ASENHA_Site_Backup_Remote_Retriever {

	/**
	 * Supported remote location types for restore retrieval.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private const SUPPORTED_TYPES = array(
		'sftp',
		'webdav',
		's3',
		's3_compatible',
		'wp_site',
		'google_drive',
		'dropbox',
	);

	/**
	 * Locations store.
	 *
	 * @since 8.7.0
	 *
	 * @var ASENHA_Site_Backup_Locations
	 */
	private $locations;

	/**
	 * Cached SFTP client keyed by location ID.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string, ASENHA_Site_Backup_SFTP_Client>
	 */
	private $sftp_clients = array();

	/**
	 * Cached Google Drive access tokens keyed by location ID.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string, string>
	 */
	private $gdrive_tokens = array();

	/**
	 * Cached Dropbox access tokens keyed by location ID.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string, string>
	 */
	private $dropbox_tokens = array();

	/**
	 * Cached Google Drive file records keyed by "location_id|basename".
	 *
	 * @since 8.7.0
	 *
	 * @var array<string, array>
	 */
	private $gdrive_files = array();

	/**
	 * Cached Dropbox artifact records keyed by "location_id|basename".
	 *
	 * @since 8.7.0
	 *
	 * @var array<string, array>
	 */
	private $dropbox_artifacts = array();

	/**
	 * Constructor.
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Locations|null $locations Optional locations store.
	 */
	public function __construct( $locations = null ) {
		if ( $locations instanceof ASENHA_Site_Backup_Locations ) {
			$this->locations = $locations;
		} elseif ( class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			$this->locations = new ASENHA_Site_Backup_Locations();
		}
	}

	/**
	 * Whether a location type supports remote restore retrieval.
	 *
	 * @since 8.7.0
	 *
	 * @param string $type Location type slug.
	 * @return bool
	 */
	public static function is_supported_type( $type ) {
		return in_array( sanitize_text_field( (string) $type ), self::SUPPORTED_TYPES, true );
	}

	/**
	 * Get remote location type for a location ID.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return string|false Type slug or false.
	 */
	public function get_location_type( $location_id ) {
		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return false;
		}
		return isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
	}

	/**
	 * Stat a remote backup artifact.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id    Remote location ID.
	 * @param string $basename       Artifact basename.
	 * @param int    $expected_size  Fallback size from archives index (bytes).
	 * @return array|WP_Error { size: int }
	 */
	public function stat_artifact( $location_id, $basename, $expected_size = 0 ) {
		$location_id   = sanitize_text_field( (string) $location_id );
		$basename      = $this->sanitize_basename( $basename );
		$expected_size = max( 0, (int) $expected_size );

		if ( '' === $location_id || '' === $basename ) {
			return new WP_Error( 'asenha_remote_retrieve_invalid_args', __( 'Invalid remote retrieve parameters.', 'admin-site-enhancements' ) );
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$type = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
		if ( ! self::is_supported_type( $type ) ) {
			return new WP_Error( 'asenha_remote_type_unsupported', __( 'Remote restore is not supported for this location type.', 'admin-site-enhancements' ) );
		}

		$trust_expected_size = $expected_size > 0 && ! $this->is_multipart_meta_artifact( $basename );

		// Dropbox must probe remote existence even when the archives index has a size.
		if ( $trust_expected_size && 'dropbox' !== $type ) {
			return array( 'size' => $expected_size );
		}

		$stat = null;

		if ( 'sftp' === $type ) {
			$client = $this->get_sftp_client( $location_id );
			if ( is_wp_error( $client ) ) {
				return $client;
			}
			$remote_path = $this->build_path_style_remote_path( $location_id, $basename );
			$stat        = $client->stat_file( $remote_path );
		} elseif ( 'webdav' === $type ) {
			$ctx = $this->get_webdav_context( $location_id );
			if ( is_wp_error( $ctx ) ) {
				return $ctx;
			}
			$client = new ASENHA_Site_Backup_WebDAV_Client();
			$stat   = $client->stat_remote_file(
				$ctx['base_url'],
				$ctx['username'],
				$ctx['password'],
				$this->build_path_style_remote_path_from_dir( $ctx['remote_dir'], $basename )
			);
		} elseif ( in_array( $type, array( 's3', 's3_compatible' ), true ) ) {
			$url = $this->build_s3_presigned_url( $location_id, $basename, 300 );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$probe = $this->probe_url_total_bytes( $url );
			if ( is_wp_error( $probe ) ) {
				$stat = $probe;
			} else {
				$stat = array( 'size' => (int) $probe );
			}
		} elseif ( 'wp_site' === $type ) {
			$url = $this->build_wp_site_artifact_url( $location_id, $basename );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$probe = $this->probe_url_total_bytes( $url );
			if ( is_wp_error( $probe ) ) {
				$stat = $probe;
			} else {
				$stat = array( 'size' => (int) $probe );
			}
		} elseif ( 'google_drive' === $type ) {
			$file = $this->resolve_gdrive_file( $location_id, $basename );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			if ( false === $file ) {
				return new WP_Error( 'asenha_gdrive_not_found', __( 'Remote backup file not found.', 'admin-site-enhancements' ) );
			}
			$size = isset( $file['size'] ) ? max( 0, (int) $file['size'] ) : 0;
			$stat = array( 'size' => $size );
		} elseif ( 'dropbox' === $type ) {
			$resolved = $this->resolve_dropbox_artifact( $location_id, $basename );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			if ( false === $resolved || empty( $resolved['path'] ) ) {
				return new WP_Error( 'asenha_dropbox_not_found', __( 'Remote backup file not found.', 'admin-site-enhancements' ) );
			}
			$size = isset( $resolved['size'] ) ? max( 0, (int) $resolved['size'] ) : 0;
			if ( $size <= 0 && $trust_expected_size ) {
				$size = $expected_size;
			}
			$stat = array( 'size' => $size );
		}

		if ( is_wp_error( $stat ) ) {
			if ( $trust_expected_size && 'dropbox' !== $type ) {
				return array( 'size' => $expected_size );
			}
			return $stat;
		}

		$size = isset( $stat['size'] ) ? max( 0, (int) $stat['size'] ) : 0;
		if ( $size <= 0 && $trust_expected_size ) {
			$size = $expected_size;
		}
		if ( $size <= 0 ) {
			return new WP_Error( 'asenha_remote_empty', __( 'Remote backup file is empty.', 'admin-site-enhancements' ) );
		}

		return array( 'size' => $size );
	}

	/**
	 * Download a remote backup artifact in resumable chunks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id         Remote location ID.
	 * @param string $basename              Artifact basename.
	 * @param string $local_path            Local destination path.
	 * @param int    $offset                Resume offset (bytes).
	 * @param int    $byte_budget           Max bytes per call.
	 * @param int    $time_budget_seconds   Max seconds per call.
	 * @param int    $expected_size         Fallback total size from archives index.
	 * @param string $gdrive_file_id        Optional Google Drive file ID (skips folder lookup when set).
	 * @return array|WP_Error { next_offset, done, bytes_received?, total_bytes }
	 */
	public function download_artifact_chunked( $location_id, $basename, $local_path, $offset, $byte_budget, $time_budget_seconds, $expected_size = 0, $gdrive_file_id = '' ) {
		$location_id   = sanitize_text_field( (string) $location_id );
		$basename      = $this->sanitize_basename( $basename );
		$local_path    = (string) $local_path;
		$offset        = max( 0, (int) $offset );
		$byte_budget   = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$expected_size   = max( 0, (int) $expected_size );
		$gdrive_file_id  = sanitize_text_field( (string) $gdrive_file_id );
		$http_chunk      = function_exists( 'asenha_site_backup_get_remote_retrieve_http_chunk_bytes' )
			? asenha_site_backup_get_remote_retrieve_http_chunk_bytes()
			: 1024 * 1024;

		if ( '' === $location_id || '' === $basename || '' === $local_path ) {
			return new WP_Error( 'asenha_remote_retrieve_invalid_args', __( 'Invalid remote retrieve parameters.', 'admin-site-enhancements' ) );
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$type = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
		if ( ! self::is_supported_type( $type ) ) {
			return new WP_Error( 'asenha_remote_type_unsupported', __( 'Remote restore is not supported for this location type.', 'admin-site-enhancements' ) );
		}

		if ( 'sftp' === $type ) {
			$client = $this->get_sftp_client( $location_id );
			if ( is_wp_error( $client ) ) {
				return $client;
			}
			$remote_path = $this->build_path_style_remote_path( $location_id, $basename );
			$known_size  = max( 0, (int) $expected_size );

			if ( $this->should_use_oneshot_retrieve( $offset, $known_size ) ) {
				// One-shot: read up to the full artifact in a single tick (byte_budget = remaining, time_budget from high-compat settings).
				$remaining = $known_size - $offset;
				$res       = $client->download_file_chunked( $remote_path, $local_path, $offset, $remaining, $time_budget_seconds );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				if ( ! empty( $res['done'] ) ) {
					return $this->build_oneshot_done_result( $known_size );
				}
				return $res;
			}

			return $client->download_file_chunked( $remote_path, $local_path, $offset, $byte_budget, $time_budget_seconds );
		}

		if ( 'webdav' === $type ) {
			$ctx = $this->get_webdav_context( $location_id );
			if ( is_wp_error( $ctx ) ) {
				return $ctx;
			}

			$client      = new ASENHA_Site_Backup_WebDAV_Client();
			$remote_path = $this->build_path_style_remote_path_from_dir( $ctx['remote_dir'], $basename );
			$known_size  = max( 0, (int) $expected_size );

			if ( $this->should_use_oneshot_retrieve( $offset, $known_size ) ) {
				$result = $client->download_file_to_path(
					$ctx['base_url'],
					$ctx['username'],
					$ctx['password'],
					$remote_path,
					$local_path
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}

				return $this->build_oneshot_done_result( $known_size );
			}

			return $client->download_file_chunked(
				$ctx['base_url'],
				$ctx['username'],
				$ctx['password'],
				$remote_path,
				$local_path,
				$offset,
				$byte_budget,
				$time_budget_seconds,
				$known_size,
				$http_chunk
			);
		}

		if ( in_array( $type, array( 's3', 's3_compatible' ), true ) ) {
			$url = $this->build_s3_presigned_url( $location_id, $basename, 300 );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			return $this->download_url_chunked( $url, $local_path, $offset, $byte_budget, $time_budget_seconds, $expected_size );
		}

		if ( 'wp_site' === $type ) {
			$url = $this->build_wp_site_artifact_url( $location_id, $basename );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			return $this->download_url_chunked( $url, $local_path, $offset, $byte_budget, $time_budget_seconds, $expected_size );
		}

		if ( 'google_drive' === $type ) {
			$profile = $this->get_gdrive_retrieve_profile( $byte_budget, $time_budget_seconds, $http_chunk );
			$byte_budget = $profile['byte_budget'];
			$time_budget_seconds = $profile['time_budget_seconds'];
			$http_chunk = $profile['http_chunk_bytes'];

			$file_id = $gdrive_file_id;
			$total   = $expected_size;

			if ( '' === $file_id ) {
				$file = $this->resolve_gdrive_file( $location_id, $basename );
				if ( is_wp_error( $file ) ) {
					return $file;
				}
				if ( false === $file || empty( $file['id'] ) ) {
					return new WP_Error( 'asenha_gdrive_not_found', __( 'Remote backup file not found.', 'admin-site-enhancements' ) );
				}
				$file_id = (string) $file['id'];
				if ( $total <= 0 && isset( $file['size'] ) ) {
					$total = max( 0, (int) $file['size'] );
				}
			}

			if ( $total <= 0 ) {
				return new WP_Error( 'asenha_gdrive_remote_empty', __( 'Remote backup file is empty.', 'admin-site-enhancements' ) );
			}

			$token = $this->get_gdrive_access_token( $location_id );
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$gclient = new ASENHA_Site_Backup_Google_Drive_Client();

			if ( $this->should_use_oneshot_retrieve( $offset, $total, 'google_drive' ) ) {
				$result = $gclient->download_file_to_path( $token, $file_id, $local_path );
				if ( is_wp_error( $result ) && $this->is_wp_error_http_status( $result, 401 ) ) {
					$token = $this->get_gdrive_access_token( $location_id, true );
					if ( is_wp_error( $token ) ) {
						return $token;
					}
					$result = $gclient->download_file_to_path( $token, $file_id, $local_path );
				}
				if ( is_wp_error( $result ) ) {
					$chunked = $this->download_gdrive_chunked_with_token_recovery( $location_id, $gclient, $file_id, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk );
					if ( is_array( $chunked ) && ! is_wp_error( $chunked ) ) {
						$chunked['gdrive_file_id'] = $file_id;
					}
					return $chunked;
				}
				$done = $this->build_oneshot_done_result( $total );
				$done['gdrive_file_id'] = $file_id;
				return $done;
			}

			$chunked = $this->download_gdrive_chunked_with_token_recovery( $location_id, $gclient, $file_id, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk );
			if ( is_array( $chunked ) && ! is_wp_error( $chunked ) ) {
				$chunked['gdrive_file_id'] = $file_id;
			}
			return $chunked;
		}

		if ( 'dropbox' === $type ) {
			$token = $this->get_dropbox_access_token( $location_id );
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$resolved = $this->resolve_dropbox_artifact( $location_id, $basename );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			if ( false === $resolved || empty( $resolved['path'] ) ) {
				return new WP_Error( 'asenha_dropbox_not_found', __( 'Remote backup file not found.', 'admin-site-enhancements' ) );
			}

			$path  = (string) $resolved['path'];
			$total = $expected_size;
			if ( $total <= 0 && isset( $resolved['size'] ) ) {
				$total = max( 0, (int) $resolved['size'] );
			}
			if ( $total <= 0 ) {
				$dclient = new ASENHA_Site_Backup_Dropbox_Client();
				$meta    = $dclient->get_path_metadata( $token, $path );
				if ( is_array( $meta ) && isset( $meta['size'] ) ) {
					$total = max( 0, (int) $meta['size'] );
				}
			}
			if ( $total <= 0 ) {
				return new WP_Error( 'asenha_dropbox_remote_empty', __( 'Remote backup file is empty.', 'admin-site-enhancements' ) );
			}

			$dclient = new ASENHA_Site_Backup_Dropbox_Client();

			if ( $this->should_use_oneshot_retrieve( $offset, $total ) ) {
				$result = $dclient->download_path_to_file( $token, $path, $local_path );
				if ( is_wp_error( $result ) ) {
					return $dclient->download_path_chunked( $token, $path, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk );
				}
				return $this->build_oneshot_done_result( $total );
			}

			return $dclient->download_path_chunked( $token, $path, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk );
		}

		return new WP_Error( 'asenha_remote_type_unsupported', __( 'Remote restore is not supported for this location type.', 'admin-site-enhancements' ) );
	}

	/**
	 * Download from an HTTP(S) URL with range support.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url                 File URL.
	 * @param string $local_path          Local path.
	 * @param int    $offset              Offset bytes.
	 * @param int    $byte_budget         Byte budget.
	 * @param int    $time_budget_seconds Time budget.
	 * @param int    $expected_size       Fallback total size.
	 * @return array|WP_Error
	 */
	private function download_url_chunked( $url, $local_path, $offset, $byte_budget, $time_budget_seconds, $expected_size = 0 ) {
		$url           = esc_url_raw( (string) $url );
		$local_path    = (string) $local_path;
		$offset        = max( 0, (int) $offset );
		$byte_budget   = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$expected_size = max( 0, (int) $expected_size );

		if ( '' === $url || '' === $local_path ) {
			return new WP_Error( 'asenha_remote_url_invalid', __( 'Invalid download URL.', 'admin-site-enhancements' ) );
		}

		$total = $expected_size;
		if ( $total <= 0 ) {
			$probe = $this->probe_url_total_bytes( $url );
			if ( is_wp_error( $probe ) ) {
				return $probe;
			}
			$total = (int) $probe;
		}

		if ( $total <= 0 ) {
			return new WP_Error( 'asenha_remote_empty', __( 'Remote backup file is empty.', 'admin-site-enhancements' ) );
		}
		if ( $offset >= $total ) {
			return array(
				'next_offset'    => $total,
				'done'           => true,
				'bytes_received' => 0,
				'total_bytes'    => $total,
			);
		}

		if ( $this->should_use_oneshot_retrieve( $offset, $total ) ) {
			$stream = $this->download_url_stream_fallback( $url, $local_path, $total );
			if ( is_wp_error( $stream ) ) {
				return $stream;
			}
			if ( ! empty( $stream['done'] ) ) {
				return $this->build_oneshot_done_result( $total );
			}
			return $stream;
		}

		$local_dir = dirname( $local_path );
		if ( $local_dir && ! is_dir( $local_dir ) ) {
			wp_mkdir_p( $local_dir );
		}

		$received = 0;
		$start_at = microtime( true );
		$http_chunk_bytes = function_exists( 'asenha_site_backup_get_remote_retrieve_http_chunk_bytes' )
			? asenha_site_backup_get_remote_retrieve_http_chunk_bytes()
			: 1024 * 1024;

		while ( $received < $byte_budget && ( microtime( true ) - $start_at ) < $time_budget_seconds && ( $offset + $received ) < $total ) {
			$chunk_end = min( $total - 1, $offset + $received + min( $http_chunk_bytes, $byte_budget - $received ) - 1 );
			$range     = 'bytes=' . ( $offset + $received ) . '-' . $chunk_end;

			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => $this->get_remote_retrieve_http_timeout(),
					'redirection' => 3,
					'sslverify'   => true,
					'limit_response_size' => $chunk_end - ( $offset + $received ) + 1,
					'headers'     => array(
						'Range' => $range,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				if ( 0 === $offset && 0 === $received && $this->should_use_oneshot_retrieve( $offset, $total ) ) {
					return $this->download_url_stream_fallback( $url, $local_path, $total );
				}
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 416 === $code ) {
				$range_start = $offset + $received;
				if ( $range_start >= $total ) {
					break;
				}
				if ( $range_start > 0 ) {
					$total = $range_start;
					break;
				}
				if ( 0 === $offset && 0 === $received && $this->should_use_oneshot_retrieve( $offset, $total ) ) {
					return $this->download_url_stream_fallback( $url, $local_path, $total );
				}
				return new WP_Error(
					'asenha_remote_download_failed',
					/* translators: %d: HTTP response code */
					sprintf( __( 'Remote download failed (HTTP %d).', 'admin-site-enhancements' ), $code )
				);
			}
			if ( 200 === $code && ( 0 !== $offset || 0 !== $received || $total > ( $chunk_end + 1 ) ) ) {
				return new WP_Error( 'asenha_remote_range_unsupported', __( 'Remote server does not support resumable range downloads for this file.', 'admin-site-enhancements' ) );
			}
			if ( ! in_array( $code, array( 200, 206 ), true ) ) {
				if ( 0 === $offset && 0 === $received && $this->should_use_oneshot_retrieve( $offset, $total ) ) {
					return $this->download_url_stream_fallback( $url, $local_path, $total );
				}
				return new WP_Error(
					'asenha_remote_download_failed',
					/* translators: %d: HTTP response code */
					sprintf( __( 'Remote download failed (HTTP %d).', 'admin-site-enhancements' ), $code )
				);
			}

			if ( 206 === $code ) {
				$remote_total = $this->parse_content_range_total( $response );
				if ( $remote_total > 0 && $remote_total < $total ) {
					$total = $remote_total;
				}
			}

			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || '' === $body ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$written = file_put_contents( $local_path, $body, ( 0 === $offset && 0 === $received ) ? 0 : FILE_APPEND );
			if ( false === $written ) {
				return new WP_Error( 'asenha_remote_download_write_failed', __( 'Failed to write download chunk to disk.', 'admin-site-enhancements' ) );
			}

			$received += (int) $written;
		}

		$next = min( $total, $offset + $received );
		$done = ( $next >= $total );

		return array(
			'next_offset'    => (int) $next,
			'done'           => (bool) $done,
			'bytes_received' => (int) $received,
			'total_bytes'    => (int) $total,
		);
	}

	/**
	 * Stream-download a URL when range requests are unavailable.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url        URL.
	 * @param string $local_path Local path.
	 * @param int    $total      Known total size (0 if unknown).
	 * @return array|WP_Error
	 */
	private function download_url_stream_fallback( $url, $local_path, $total = 0 ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => $this->get_remote_retrieve_http_timeout(),
				'redirection' => 3,
				'sslverify'   => true,
				'stream'      => true,
				'filename'    => $local_path,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'asenha_remote_download_failed',
				/* translators: %d: HTTP response code */
				sprintf( __( 'Remote download failed (HTTP %d).', 'admin-site-enhancements' ), $code )
			);
		}

		clearstatcache( true, $local_path );
		$local_size = file_exists( $local_path ) ? (int) filesize( $local_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( $local_size <= 0 ) {
			return new WP_Error( 'asenha_remote_empty', __( 'Remote backup file is empty.', 'admin-site-enhancements' ) );
		}

		$total = $total > 0 ? $total : $local_size;

		return array(
			'next_offset'    => $local_size,
			'done'           => ( $local_size >= $total ),
			'bytes_received' => $local_size,
			'total_bytes'    => $total,
		);
	}

	/**
	 * Probe total bytes for a URL using a range request.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url File URL.
	 * @return int|WP_Error
	 */
	private function probe_url_total_bytes( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url ) {
			return new WP_Error( 'asenha_remote_url_invalid', __( 'Invalid download URL.', 'admin-site-enhancements' ) );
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
		if ( 206 === $code ) {
			$headers = wp_remote_retrieve_headers( $response );
			$cr      = '';
			if ( is_object( $headers ) && isset( $headers['content-range'] ) ) {
				$cr = (string) $headers['content-range'];
			} elseif ( is_array( $headers ) && isset( $headers['content-range'] ) ) {
				$cr = (string) $headers['content-range'];
			}
			$cr = trim( $cr );
			if ( '' !== $cr && 1 === preg_match( '/\\/([0-9]+)$/', $cr, $m ) ) {
				$total = (int) $m[1];
				if ( $total > 0 ) {
					return $total;
				}
			}
		}

		if ( in_array( $code, array( 200, 204 ), true ) ) {
			$len = wp_remote_retrieve_header( $response, 'content-length' );
			if ( is_array( $len ) ) {
				$len = isset( $len[0] ) ? (string) $len[0] : '';
			}
			$size = max( 0, (int) $len );
			if ( $size > 0 ) {
				return $size;
			}
		}

		return new WP_Error( 'asenha_remote_unknown_size', __( 'Unable to determine remote file size.', 'admin-site-enhancements' ) );
	}

	/**
	 * Get remote location record.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return array|false
	 */
	private function get_remote( $location_id ) {
		if ( ! $this->locations instanceof ASENHA_Site_Backup_Locations ) {
			return false;
		}
		return $this->locations->get_remote_location( $location_id );
	}

	/**
	 * Sanitize artifact basename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $basename Basename.
	 * @return string
	 */
	private function sanitize_basename( $basename ) {
		if ( class_exists( 'ASENHA_Site_Backup_Helper' ) ) {
			$helper = new ASENHA_Site_Backup_Helper();
			if ( method_exists( $helper, 'sanitize_backup_filename_basename' ) ) {
				return $helper->sanitize_backup_filename_basename( (string) $basename );
			}
		}
		return sanitize_file_name( (string) $basename );
	}

	/**
	 * Whether a basename is multipart metadata (*.zip.parts.json).
	 *
	 * @since 8.8.2
	 *
	 * @param string $basename Artifact basename.
	 * @return bool
	 */
	private function is_multipart_meta_artifact( $basename ) {
		$meta_suffix = '.parts.json';
		return $meta_suffix === substr( (string) $basename, -strlen( $meta_suffix ) );
	}

	/**
	 * Parse total bytes from a Content-Range response header.
	 *
	 * @since 8.8.2
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return int Total bytes, or 0 when unavailable.
	 */
	private function parse_content_range_total( $response ) {
		if ( is_wp_error( $response ) ) {
			return 0;
		}

		$headers = wp_remote_retrieve_headers( $response );
		$cr      = '';
		if ( is_object( $headers ) && isset( $headers['content-range'] ) ) {
			$cr = (string) $headers['content-range'];
		} elseif ( is_array( $headers ) && isset( $headers['content-range'] ) ) {
			$cr = (string) $headers['content-range'];
		}
		$cr = trim( $cr );
		if ( '' !== $cr && 1 === preg_match( '/\\/([0-9]+)$/', $cr, $matches ) ) {
			return max( 0, (int) $matches[1] );
		}

		return 0;
	}

	/**
	 * Build SFTP-style remote path for a basename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param string $basename    Basename.
	 * @return string
	 */
	private function build_path_style_remote_path( $location_id, $basename ) {
		$safe = $this->locations->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $safe ) ) {
			return '/' . ltrim( $basename, '/' );
		}
		$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';
		return $this->build_path_style_remote_path_from_dir( $remote_dir, $basename );
	}

	/**
	 * Build remote path from directory + basename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $remote_dir Remote directory.
	 * @param string $basename   Basename.
	 * @return string
	 */
	private function build_path_style_remote_path_from_dir( $remote_dir, $basename ) {
		$remote_dir = is_string( $remote_dir ) ? $remote_dir : '/';
		if ( '/' === $remote_dir ) {
			return '/' . $basename;
		}
		return rtrim( $remote_dir, '/' ) . '/' . $basename;
	}

	/**
	 * Get connected SFTP client for a location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return ASENHA_Site_Backup_SFTP_Client|WP_Error
	 */
	private function get_sftp_client( $location_id ) {
		if ( isset( $this->sftp_clients[ $location_id ] ) ) {
			return $this->sftp_clients[ $location_id ];
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			return new WP_Error( 'asenha_sftp_unavailable', __( 'SFTP client is not available.', 'admin-site-enhancements' ) );
		}

		$safe = $this->locations->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $safe ) ) {
			return $safe;
		}

		$password = $this->locations->get_sftp_password_plaintext( $location_id );
		if ( '' === $password ) {
			return new WP_Error( 'asenha_sftp_password_missing', __( 'SFTP password is missing for this location.', 'admin-site-enhancements' ) );
		}

		$host     = isset( $safe['host'] ) ? (string) $safe['host'] : '';
		$port     = isset( $safe['port'] ) ? (int) $safe['port'] : 22;
		$username = isset( $safe['username'] ) ? (string) $safe['username'] : '';
		if ( $port <= 0 || $port > 65535 ) {
			$port = 22;
		}
		if ( '' === $host || '' === $username ) {
			return new WP_Error( 'asenha_sftp_invalid_config', __( 'Invalid SFTP configuration.', 'admin-site-enhancements' ) );
		}

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$ok     = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}

		$this->sftp_clients[ $location_id ] = $client;
		return $client;
	}

	/**
	 * Get WebDAV connection context.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return array|WP_Error { base_url, username, password, remote_dir }
	 */
	private function get_webdav_context( $location_id ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_WebDAV_Client' ) ) {
			return new WP_Error( 'asenha_webdav_unavailable', __( 'WebDAV client is not available.', 'admin-site-enhancements' ) );
		}

		$safe = $this->locations->get_webdav_settings_safe( $location_id );
		if ( is_wp_error( $safe ) ) {
			return $safe;
		}

		$password = $this->locations->get_webdav_password_plaintext( $location_id );
		if ( '' === $password ) {
			return new WP_Error( 'asenha_webdav_password_missing', __( 'WebDAV password is missing for this location.', 'admin-site-enhancements' ) );
		}

		$base_url = isset( $safe['base_url'] ) ? esc_url_raw( (string) $safe['base_url'] ) : '';
		$username = isset( $safe['username'] ) ? sanitize_text_field( (string) $safe['username'] ) : '';
		if ( '' === $base_url || '' === $username ) {
			return new WP_Error( 'asenha_webdav_invalid_config', __( 'Invalid WebDAV configuration.', 'admin-site-enhancements' ) );
		}

		return array(
			'base_url'   => $base_url,
			'username'   => $username,
			'password'   => $password,
			'remote_dir' => isset( $safe['path'] ) ? (string) $safe['path'] : '/',
		);
	}

	/**
	 * Build S3 presigned GET URL for an artifact.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param string $basename    Basename.
	 * @param int    $expires     Expiry seconds.
	 * @return string|WP_Error
	 */
	private function build_s3_presigned_url( $location_id, $basename, $expires = 300 ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_S3_Client' ) ) {
			return new WP_Error( 'asenha_s3_unavailable', __( 'S3 client is not available.', 'admin-site-enhancements' ) );
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$type = isset( $remote['type'] ) ? (string) $remote['type'] : 's3';
		$cfg  = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();

		$bucket        = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
		$region        = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
		$prefix        = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
		$access_key_id = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
		$endpoint_url  = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
		$force_path    = ! empty( $cfg['force_path_style'] );

		$secret = ( 's3_compatible' === $type )
			? $this->locations->get_s3_compatible_secret_access_key_plaintext( $location_id )
			: $this->locations->get_s3_secret_access_key_plaintext( $location_id );

		$bucket = strtolower( trim( $bucket ) );
		$region = strtolower( trim( $region ) );
		if ( '' === $region ) {
			$region = ( 's3_compatible' === $type ) ? 'auto' : 'us-east-1';
		}

		$prefix = str_replace( '\\', '/', (string) $prefix );
		$prefix = preg_replace( '#/+#', '/', $prefix );
		$prefix = trim( $prefix );
		$prefix = ltrim( $prefix, '/' );
		$prefix = rtrim( $prefix, '/' );

		if ( 's3_compatible' === $type && '' === $endpoint_url ) {
			return new WP_Error( 'asenha_s3_endpoint_missing', __( 'S3-compatible endpoint URL is missing for this location.', 'admin-site-enhancements' ) );
		}
		if ( '' === $bucket || '' === $access_key_id || '' === $secret ) {
			return new WP_Error( 'asenha_s3_credentials_missing', __( 'S3 credentials are missing for this location.', 'admin-site-enhancements' ) );
		}

		$key = ( '' !== $prefix ) ? ( $prefix . '/' . $basename ) : $basename;

		$s3 = new ASENHA_Site_Backup_S3_Client();
		return $s3->presign_get_url(
			$bucket,
			$region,
			$key,
			$access_key_id,
			$secret,
			max( 60, (int) $expires ),
			array(
				'endpoint_url'     => $endpoint_url,
				'force_path_style' => $force_path,
			)
		);
	}

	/**
	 * Build WP Site public artifact URL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param string $basename    Basename.
	 * @return string|WP_Error
	 */
	private function build_wp_site_artifact_url( $location_id, $basename ) {
		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$cfg  = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$base = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';
		$base = untrailingslashit( $base );
		if ( '' === $base ) {
			return new WP_Error( 'asenha_wp_site_base_missing', __( 'Storage base URL is missing for this location.', 'admin-site-enhancements' ) );
		}

		return $base . '/' . rawurlencode( $basename );
	}

	/**
	 * Normalize a Dropbox folder path for API path arguments.
	 *
	 * @since 8.7.0
	 *
	 * @param string $folder_path Folder path.
	 * @return string
	 */
	private function normalize_dropbox_folder_path( $folder_path ) {
		$folder_path = sanitize_text_field( (string) $folder_path );
		$folder_path = trim( str_replace( '\\', '/', $folder_path ) );
		if ( '' === $folder_path ) {
			return '';
		}

		$folder_path = '/' . ltrim( $folder_path, '/' );
		$folder_path = rtrim( $folder_path, '/' );

		return '' === $folder_path ? '/' : $folder_path;
	}

	/**
	 * Get the Dropbox default folder path used when a stored location lacks one.
	 *
	 * @since 8.7.0
	 *
	 * @return string
	 */
	private function get_dropbox_default_folder_path() {
		return '/' . sanitize_text_field( __( 'ASE Backups', 'admin-site-enhancements' ) );
	}

	/**
	 * Build a Dropbox artifact path from a folder path and basename.
	 *
	 * Dropbox API endpoints expect Dropbox paths, not URL-encoded paths.
	 *
	 * @since 8.7.0
	 *
	 * @param string $folder_path Folder path.
	 * @param string $basename    Artifact basename.
	 * @return string
	 */
	private function build_dropbox_artifact_path( $folder_path, $basename ) {
		$folder_path = $this->normalize_dropbox_folder_path( $folder_path );
		$basename    = $this->sanitize_basename( $basename );
		if ( '' === $basename ) {
			return '';
		}

		if ( '' === $folder_path || '/' === $folder_path ) {
			return '/' . $basename;
		}

		return rtrim( $folder_path, '/' ) . '/' . $basename;
	}

	/**
	 * Resolve Dropbox artifact path and size (folder ensure + list fallback).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param string $basename    Artifact basename.
	 * @return array|false|WP_Error { path:string, size:int, id:string, folder_path:string }
	 */
	public function resolve_dropbox_artifact( $location_id, $basename ) {
		$cache_key = $location_id . '|' . $basename;
		if ( isset( $this->dropbox_artifacts[ $cache_key ] ) ) {
			return $this->dropbox_artifacts[ $cache_key ];
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Dropbox_Client' ) ) {
			return new WP_Error( 'asenha_dropbox_unavailable', __( 'Dropbox client is not available.', 'admin-site-enhancements' ) );
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();

		$token = $this->get_dropbox_access_token( $location_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$folder_path = isset( $cfg['folder_path'] ) ? (string) $cfg['folder_path'] : '';
		$folder_path = $this->normalize_dropbox_folder_path( $folder_path );
		if ( '' === $folder_path ) {
			$folder_path = $this->get_dropbox_default_folder_path();
		}

		$dclient       = new ASENHA_Site_Backup_Dropbox_Client();
		$artifact_path = $this->build_dropbox_artifact_path( $folder_path, $basename );
		if ( '' === $artifact_path ) {
			return false;
		}

		$meta = $dclient->get_path_metadata( $token, $artifact_path );
		if ( is_array( $meta ) ) {
			$tag = isset( $meta['.tag'] ) ? (string) $meta['.tag'] : '';
			if ( 'file' === $tag ) {
				$resolved = array(
					'path'        => isset( $meta['path_display'] ) ? (string) $meta['path_display'] : $artifact_path,
					'size'        => isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0,
					'id'          => isset( $meta['id'] ) ? sanitize_text_field( (string) $meta['id'] ) : '',
					'folder_path' => $folder_path,
				);
				$this->dropbox_artifacts[ $cache_key ] = $resolved;
				return $resolved;
			}
		}

		if ( is_wp_error( $meta ) && 'asenha_dropbox_not_found' !== $meta->get_error_code() ) {
			return $meta;
		}

		$found = $dclient->find_file_in_folder_by_name( $token, $folder_path, $basename );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( false === $found || empty( $found['path_display'] ) ) {
			return false;
		}

		$resolved = array(
			'path'        => (string) $found['path_display'],
			'size'        => isset( $found['size'] ) ? max( 0, (int) $found['size'] ) : 0,
			'id'          => isset( $found['id'] ) ? (string) $found['id'] : '',
			'folder_path' => $folder_path,
		);
		$this->dropbox_artifacts[ $cache_key ] = $resolved;

		return $resolved;
	}

	/**
	 * Whether to use one-shot full-file retrieve for this tick.
	 *
	 * @since 8.7.0
	 *
	 * @param int $offset     Resume offset (bytes).
	 * @param int $known_size Known total size (bytes).
	 * @param string $type    Optional remote location type.
	 * @return bool
	 */
	private function should_use_oneshot_retrieve( $offset, $known_size, $type = '' ) {
		$offset     = max( 0, (int) $offset );
		$known_size = max( 0, (int) $known_size );
		$type       = sanitize_text_field( (string) $type );

		if ( 0 !== $offset || $known_size <= 0 ) {
			return false;
		}

		if ( 'google_drive' === $type && function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' ) && asenha_site_backup_is_high_compatibility_mode_enabled() ) {
			$profile = $this->get_gdrive_retrieve_profile( 0, 0, 0 );
			$oneshot_max = isset( $profile['oneshot_max_bytes'] ) ? (int) $profile['oneshot_max_bytes'] : 0;
		} else {
			$oneshot_max = function_exists( 'asenha_site_backup_get_remote_retrieve_oneshot_max_bytes' )
				? asenha_site_backup_get_remote_retrieve_oneshot_max_bytes()
				: 0;
		}

		return $oneshot_max > 0 && $known_size <= $oneshot_max;
	}

	/**
	 * Get Google Drive specific retrieve settings.
	 *
	 * High-compatibility mode can safely use larger Google Drive range chunks than
	 * the global remote defaults because Drive supports reliable byte ranges and
	 * the restore state still persists offsets after each worker tick.
	 *
	 * @since 8.7.0
	 *
	 * @param int $byte_budget         Current byte budget.
	 * @param int $time_budget_seconds Current time budget.
	 * @param int $http_chunk_bytes    Current HTTP chunk size.
	 * @return array<string,int>
	 */
	private function get_gdrive_retrieve_profile( $byte_budget, $time_budget_seconds, $http_chunk_bytes ) {
		$profile = array(
			'byte_budget'         => max( 1024 * 1024, (int) $byte_budget ),
			'time_budget_seconds' => max( 1, (int) $time_budget_seconds ),
			'http_chunk_bytes'    => max( 64 * 1024, (int) $http_chunk_bytes ),
			'oneshot_max_bytes'   => 0,
		);

		if ( function_exists( 'asenha_site_backup_get_remote_retrieve_oneshot_max_bytes' ) ) {
			$profile['oneshot_max_bytes'] = max( 0, (int) asenha_site_backup_get_remote_retrieve_oneshot_max_bytes() );
		}

		if ( function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' ) && asenha_site_backup_is_high_compatibility_mode_enabled() ) {
			$profile['byte_budget']         = 32 * 1024 * 1024;
			$profile['time_budget_seconds'] = 30;
			$profile['http_chunk_bytes']    = 4 * 1024 * 1024;
			$profile['oneshot_max_bytes']   = 8 * 1024 * 1024;
		}

		/**
		 * Filter the Google Drive restore retrieve profile.
		 *
		 * @since 8.7.0
		 *
		 * @param array<string,int> $profile Retrieve profile.
		 */
		$profile = apply_filters( 'asenha_site_backup_gdrive_restore_retrieve_profile', $profile );
		$profile = is_array( $profile ) ? $profile : array();

		return array(
			'byte_budget'         => max( 1024 * 1024, isset( $profile['byte_budget'] ) ? (int) $profile['byte_budget'] : (int) $byte_budget ),
			'time_budget_seconds' => max( 1, isset( $profile['time_budget_seconds'] ) ? (int) $profile['time_budget_seconds'] : (int) $time_budget_seconds ),
			'http_chunk_bytes'    => max( 64 * 1024, isset( $profile['http_chunk_bytes'] ) ? (int) $profile['http_chunk_bytes'] : (int) $http_chunk_bytes ),
			'oneshot_max_bytes'   => max( 0, isset( $profile['oneshot_max_bytes'] ) ? (int) $profile['oneshot_max_bytes'] : 0 ),
		);
	}

	/**
	 * Download a Google Drive artifact range with one token refresh retry.
	 *
	 * @since 8.7.0
	 *
	 * @param string                                 $location_id         Remote location ID.
	 * @param ASENHA_Site_Backup_Google_Drive_Client $gclient             Google Drive client.
	 * @param string                                 $file_id             Google Drive file ID.
	 * @param int                                    $total               Total artifact size.
	 * @param string                                 $local_path          Local destination path.
	 * @param int                                    $offset              Resume offset.
	 * @param int                                    $byte_budget         Byte budget.
	 * @param int                                    $time_budget_seconds Time budget.
	 * @param int                                    $http_chunk          HTTP range size.
	 * @return array|WP_Error
	 */
	private function download_gdrive_chunked_with_token_recovery( $location_id, $gclient, $file_id, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk ) {
		$token = $this->get_gdrive_access_token( $location_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $gclient->download_file_chunked( $token, $file_id, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk );
		if ( is_wp_error( $result ) && $this->is_wp_error_http_status( $result, 401 ) ) {
			$token = $this->get_gdrive_access_token( $location_id, true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $gclient->download_file_chunked( $token, $file_id, $total, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk );
		}

		return $result;
	}

	/**
	 * Whether a WP_Error represents an HTTP status.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_Error $error  Error object.
	 * @param int      $status HTTP status code.
	 * @return bool
	 */
	private function is_wp_error_http_status( $error, $status ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$data = $error->get_error_data();
		if ( is_array( $data ) ) {
			if ( isset( $data['status'] ) && (int) $data['status'] === (int) $status ) {
				return true;
			}
			if ( isset( $data['http_code'] ) && (int) $data['http_code'] === (int) $status ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build a completed one-shot download result.
	 *
	 * @since 8.7.0
	 *
	 * @param int $total_bytes Total artifact size (bytes).
	 * @return array
	 */
	private function build_oneshot_done_result( $total_bytes ) {
		$total_bytes = max( 0, (int) $total_bytes );

		return array(
			'next_offset'    => $total_bytes,
			'done'           => true,
			'bytes_received' => $total_bytes,
			'total_bytes'    => $total_bytes,
		);
	}

	/**
	 * HTTP timeout (seconds) for remote retrieve downloads.
	 *
	 * @since 8.7.0
	 *
	 * @return int
	 */
	private function get_remote_retrieve_http_timeout() {
		if ( function_exists( 'asenha_site_backup_get_remote_retrieve_time_budget' ) ) {
			return max( 60, (int) asenha_site_backup_get_remote_retrieve_time_budget() );
		}

		return 300;
	}

	/**
	 * Resolve Google Drive file metadata by basename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param string $basename    Basename.
	 * @return array|false|WP_Error
	 */
	private function resolve_gdrive_file( $location_id, $basename ) {
		$cache_key = $location_id . '|' . $basename;
		if ( isset( $this->gdrive_files[ $cache_key ] ) ) {
			return $this->gdrive_files[ $cache_key ];
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Google_Drive_Client' ) ) {
			return new WP_Error( 'asenha_gdrive_unavailable', __( 'Google Drive client is not available.', 'admin-site-enhancements' ) );
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$cfg       = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$folder_id = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';
		if ( '' === $folder_id ) {
			return new WP_Error( 'asenha_gdrive_folder_missing', __( 'Google Drive folder is not configured for this location.', 'admin-site-enhancements' ) );
		}

		$token = $this->get_gdrive_access_token( $location_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$gclient = new ASENHA_Site_Backup_Google_Drive_Client();
		$found   = $gclient->find_file_in_folder_by_name( $token, $folder_id, $basename, 'files(id,name,size)' );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( false === $found || empty( $found['id'] ) ) {
			return false;
		}

		$this->gdrive_files[ $cache_key ] = $found;

		return $found;
	}

	/**
	 * Get Google Drive access token for a location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return string|WP_Error
	 */
	private function get_gdrive_access_token( $location_id, $force_refresh = false ) {
		$location_id     = sanitize_text_field( (string) $location_id );
		$force_refresh   = (bool) $force_refresh;
		$token_cache_key = $this->get_gdrive_access_token_cache_key( $location_id );

		if ( $force_refresh ) {
			unset( $this->gdrive_tokens[ $location_id ] );
			delete_transient( $token_cache_key );
		}

		if ( ! $force_refresh && isset( $this->gdrive_tokens[ $location_id ] ) ) {
			return $this->gdrive_tokens[ $location_id ];
		}

		if ( ! $force_refresh ) {
			$cached = get_transient( $token_cache_key );
			if ( is_array( $cached ) && ! empty( $cached['access_token'] ) && ! empty( $cached['expires_at'] ) ) {
				$expires_at = (int) $cached['expires_at'];
				if ( $expires_at > ( time() + 60 ) ) {
					$this->gdrive_tokens[ $location_id ] = (string) $cached['access_token'];
					return $this->gdrive_tokens[ $location_id ];
				}
			}
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$cfg           = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$client_id     = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
		$client_secret = $this->locations->get_google_drive_client_secret_plaintext( $location_id );
		$refresh_token = $this->locations->get_google_drive_refresh_token_plaintext( $location_id );

		if ( '' === $client_id || '' === $client_secret || '' === $refresh_token ) {
			return new WP_Error( 'asenha_gdrive_not_connected', __( 'Google Drive is not connected for this location.', 'admin-site-enhancements' ) );
		}

		$gclient = new ASENHA_Site_Backup_Google_Drive_Client();
		$tok     = $gclient->refresh_access_token( $client_id, $client_secret, $refresh_token );
		if ( is_wp_error( $tok ) ) {
			return $tok;
		}

		$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
		$expires_in   = isset( $tok['expires_in'] ) ? max( 0, (int) $tok['expires_in'] ) : 0;
		if ( '' === $access_token ) {
			return new WP_Error( 'asenha_gdrive_token_failed', __( 'Failed to obtain Google Drive access token.', 'admin-site-enhancements' ) );
		}

		$this->gdrive_tokens[ $location_id ] = $access_token;
		if ( $expires_in > 0 ) {
			set_transient(
				$token_cache_key,
				array(
					'access_token' => $access_token,
					'expires_at'   => time() + $expires_in,
				),
				max( 60, $expires_in )
			);
		}

		return $access_token;
	}

	/**
	 * Get the transient key for a Google Drive access token.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string
	 */
	private function get_gdrive_access_token_cache_key( $location_id ) {
		return 'asenha_gdrive_access_token_' . md5( sanitize_text_field( (string) $location_id ) );
	}

	/**
	 * Get Dropbox access token for a location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return string|WP_Error
	 */
	private function get_dropbox_access_token( $location_id ) {
		if ( isset( $this->dropbox_tokens[ $location_id ] ) ) {
			return $this->dropbox_tokens[ $location_id ];
		}

		$remote = $this->get_remote( $location_id );
		if ( false === $remote ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$cfg           = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$app_key       = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
		$app_secret    = $this->locations->get_dropbox_app_secret_plaintext( $location_id );
		$refresh_token = $this->locations->get_dropbox_refresh_token_plaintext( $location_id );

		if ( '' === $app_key || '' === $app_secret || '' === $refresh_token ) {
			return new WP_Error( 'asenha_dropbox_not_connected', __( 'Dropbox is not connected for this location.', 'admin-site-enhancements' ) );
		}

		$dclient = new ASENHA_Site_Backup_Dropbox_Client();
		$tok     = $dclient->refresh_access_token( $app_key, $app_secret, $refresh_token );
		if ( is_wp_error( $tok ) ) {
			return $tok;
		}

		$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
		if ( '' === $access_token ) {
			return new WP_Error( 'asenha_dropbox_token_failed', __( 'Failed to obtain Dropbox access token.', 'admin-site-enhancements' ) );
		}

		$this->dropbox_tokens[ $location_id ] = $access_token;
		return $access_token;
	}
}
