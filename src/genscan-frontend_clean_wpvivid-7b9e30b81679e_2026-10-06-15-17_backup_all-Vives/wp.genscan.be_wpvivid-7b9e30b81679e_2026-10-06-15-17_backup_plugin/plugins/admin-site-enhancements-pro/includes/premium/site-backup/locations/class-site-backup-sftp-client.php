<?php
/**
 * Site Backup SFTP Client
 *
 * Provides SFTP directory listing for remote path selection.
 *
 * Hybrid strategy:
 * - Prefer the PHP ssh2 extension if available.
 * - Fallback to phpseclib if available (via Composer autoload).
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_SFTP_Client
 */
class ASENHA_Site_Backup_SFTP_Client {

	/**
	 * Hostname.
	 *
	 * @var string
	 */
	private $host = '';

	/**
	 * Port.
	 *
	 * @var int
	 */
	private $port = 22;

	/**
	 * Username.
	 *
	 * @var string
	 */
	private $username = '';

	/**
	 * Password (plaintext in-memory only).
	 *
	 * @var string
	 */
	private $password = '';

	/**
	 * Backend identifier (ssh2|phpseclib|none).
	 *
	 * @var string
	 */
	private $backend = 'none';

	/**
	 * ssh2 connection resource.
	 *
	 * @var resource|null
	 */
	private $ssh2_conn;

	/**
	 * ssh2 sftp resource.
	 *
	 * @var resource|null
	 */
	private $ssh2_sftp;

	/**
	 * phpseclib SFTP instance.
	 *
	 * @var object|null
	 */
	private $phpseclib;

	/**
	 * Connect to SFTP.
	 *
	 * @param string $host Hostname.
	 * @param int    $port Port.
	 * @param string $username Username.
	 * @param string $password Password.
	 * @return true|WP_Error
	 */
	public function connect( $host, $port, $username, $password ) {
		$this->host     = sanitize_text_field( (string) $host );
		$this->port     = absint( $port );
		$this->username = sanitize_text_field( (string) $username );
		$this->password = is_string( $password ) ? $password : '';

		if ( '' === $this->host ) {
			return new WP_Error( 'asenha_sftp_host_missing', __( 'SFTP host is required.', 'admin-site-enhancements' ) );
		}
		if ( $this->port <= 0 || $this->port > 65535 ) {
			$this->port = 22;
		}
		if ( '' === $this->username ) {
			return new WP_Error( 'asenha_sftp_username_missing', __( 'SFTP username is required.', 'admin-site-enhancements' ) );
		}
		if ( '' === $this->password ) {
			return new WP_Error( 'asenha_sftp_password_missing', __( 'SFTP password is required.', 'admin-site-enhancements' ) );
		}

		$tried_backends = array();
		$ssh2_failed_connect = false;
		$ssh2_failed_auth    = false;

		// Prefer ssh2 extension.
		if ( function_exists( 'ssh2_connect' ) && function_exists( 'ssh2_auth_password' ) && function_exists( 'ssh2_sftp' ) ) {
			$tried_backends[] = 'ssh2';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$conn = @ssh2_connect( $this->host, $this->port );
			if ( false === $conn ) {
				$ssh2_failed_connect = true;
			} else {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$authed = @ssh2_auth_password( $conn, $this->username, $this->password );
				if ( true !== $authed ) {
					$ssh2_failed_auth = true;
				} else {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$sftp = @ssh2_sftp( $conn );
					if ( false === $sftp ) {
						return new WP_Error( 'asenha_sftp_init_failed', __( 'Failed to initialize SFTP subsystem.', 'admin-site-enhancements' ) );
					}

					$this->backend   = 'ssh2';
					$this->ssh2_conn = $conn;
					$this->ssh2_sftp = $sftp;
					return true;
				}
			}
		}

		// Fallback to phpseclib (if present via Composer autoload).
		$tried_backends[] = 'phpseclib';
		$this->maybe_load_phpseclib();
		if ( class_exists( '\\phpseclib3\\Net\\SFTP' ) ) {
			try {
				// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
				$sftp = new \phpseclib3\Net\SFTP( $this->host, $this->port, 15 );
				if ( ! $sftp->login( $this->username, $this->password ) ) {
					$ssh2_failed_auth = true;
				} else {
					$this->backend  = 'phpseclib';
					$this->phpseclib = $sftp;
					return true;
				}
			} catch ( Exception $e ) {
				$ssh2_failed_connect = true;
			}
		}

		if ( $ssh2_failed_auth ) {
			$message = sprintf(
				/* translators: %1$s: list of backends tried (e.g. ssh2, phpseclib). */
				__( 'SFTP authentication failed. Please verify the username/password and that password authentication is enabled on the server. Backends tried: %1$s.', 'admin-site-enhancements' ),
				implode( ', ', array_values( array_unique( $tried_backends ) ) )
			);
			return new WP_Error( 'asenha_sftp_auth_failed', $message );
		}

		if ( $ssh2_failed_connect ) {
			$message = sprintf(
				/* translators: %1$s: list of backends tried (e.g. ssh2, phpseclib). */
				__( 'Failed to connect to the SFTP server. Backends tried: %1$s.', 'admin-site-enhancements' ),
				implode( ', ', array_values( array_unique( $tried_backends ) ) )
			);
			return new WP_Error( 'asenha_sftp_connect_failed', $message );
		}

		return new WP_Error(
			'asenha_sftp_no_backend',
			__( 'SFTP is not available on this server (missing ssh2 extension and phpseclib).', 'admin-site-enhancements' )
		);
	}

	/**
	 * List directory children (directories first, then files).
	 *
	 * @param string $path Absolute remote path (e.g. '/', '/home/user').
	 * @return array|WP_Error { path: string, items: array[] }
	 */
	public function list_dir( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( 'ssh2' === $this->backend ) {
			return $this->list_dir_ssh2( $path );
		}

		if ( 'phpseclib' === $this->backend ) {
			return $this->list_dir_phpseclib( $path );
		}

		return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
	}

	/**
	 * Create a directory (non-recursive).
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote path.
	 * @return true|WP_Error
	 */
	public function create_directory( $path ) {
		$path = $this->normalize_remote_path( $path );

		// Do not allow creating root.
		if ( '/' === $path ) {
			return new WP_Error(
				'asenha_sftp_exists',
				sprintf(
					/* translators: %s: remote path */
					__( 'Folder already exists: %s', 'admin-site-enhancements' ),
					$path
				)
			);
		}

		// If the path already exists, return a clear error.
		if ( $this->remote_is_dir( $path ) ) {
			return new WP_Error(
				'asenha_sftp_exists',
				sprintf(
					/* translators: %s: remote path */
					__( 'Folder already exists: %s', 'admin-site-enhancements' ),
					$path
				)
			);
		}
		if ( $this->remote_path_exists( $path ) ) {
			return new WP_Error(
				'asenha_sftp_path_not_dir',
				sprintf(
					/* translators: %s: remote path */
					__( 'Remote path exists but is not a folder: %s', 'admin-site-enhancements' ),
					$path
				)
			);
		}

		if ( 'ssh2' === $this->backend ) {
			return $this->mkdir_ssh2( $path );
		}

		if ( 'phpseclib' === $this->backend ) {
			return $this->mkdir_phpseclib( $path );
		}

		return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
	}

	/**
	 * Delete a directory recursively without following symlinks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote directory path.
	 * @return true|WP_Error
	 */
	public function delete_directory_recursive_safe( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( 'ssh2' === $this->backend ) {
			return $this->delete_dir_recursive_ssh2( $path );
		}

		if ( 'phpseclib' === $this->backend ) {
			return $this->delete_dir_recursive_phpseclib( $path );
		}

		return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
	}

	/**
	 * Ensure a directory exists (recursive).
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote directory path.
	 * @return true|WP_Error
	 */
	public function ensure_dir_recursive( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( '/' === $path ) {
			return true;
		}

		// If the directory already exists, do nothing.
		if ( $this->remote_is_dir( $path ) ) {
			return true;
		}

		// If something exists at the target but it's not a directory, fail early.
		if ( $this->remote_path_exists( $path ) ) {
			return new WP_Error(
				'asenha_sftp_path_not_dir',
				sprintf(
					/* translators: %s: remote path */
					__( 'Remote path exists but is not a folder: %s', 'admin-site-enhancements' ),
					$path
				)
			);
		}

		// ssh2 (and best-effort): create segment-by-segment.
		$parts = array_values( array_filter( explode( '/', trim( $path, '/' ) ) ) );
		$curr  = '';
		foreach ( $parts as $seg ) {
			$seg = (string) $seg;
			if ( '' === $seg ) {
				continue;
			}
			$curr = $curr ? ( $curr . '/' . $seg ) : ( '/' . $seg );

			// If directory exists, continue.
			if ( $this->remote_is_dir( $curr ) ) {
				continue;
			}

			// If path exists but isn't a directory, stop.
			if ( $this->remote_path_exists( $curr ) ) {
				return new WP_Error(
					'asenha_sftp_path_not_dir',
					sprintf(
						/* translators: %s: remote path */
						__( 'Remote path exists but is not a folder: %s', 'admin-site-enhancements' ),
						$curr
					)
				);
			}

			// Create the missing segment.
			$result = $this->create_directory( $curr );
			if ( is_wp_error( $result ) ) {
				// Race safety: if it now exists as a directory, continue.
				if ( 'asenha_sftp_exists' === $result->get_error_code() && $this->remote_is_dir( $curr ) ) {
					continue;
				}
				return $result;
			}

			// Verify it is now a directory.
			if ( ! $this->remote_is_dir( $curr ) ) {
				return new WP_Error(
					'asenha_sftp_mkdir_failed',
					sprintf(
						/* translators: %s: remote path */
						__( 'Failed to create folder: %s', 'admin-site-enhancements' ),
						$curr
					)
				);
			}
		}

		return true;
	}

	/**
	 * Get file stat (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote file path.
	 * @return array|WP_Error {
	 *     @type int $size File size in bytes.
	 *     @type int $mtime Modified time (unix timestamp), best-effort.
	 * }
	 */
	public function stat_file( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( 'ssh2' === $this->backend ) {
			if ( ! is_resource( $this->ssh2_sftp ) ) {
				return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
			}
			if ( function_exists( 'ssh2_sftp_stat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_stat( $this->ssh2_sftp, $path );
				if ( is_array( $stat ) ) {
					return array(
						'size'  => isset( $stat['size'] ) ? (int) $stat['size'] : 0,
						'mtime' => isset( $stat['mtime'] ) ? (int) $stat['mtime'] : 0,
					);
				}
			}
			return new WP_Error( 'asenha_sftp_stat_failed', __( 'Failed to read remote file information.', 'admin-site-enhancements' ) );
		}

		if ( 'phpseclib' === $this->backend && is_object( $this->phpseclib ) && method_exists( $this->phpseclib, 'stat' ) ) {
			try {
				$stat = $this->phpseclib->stat( $path );
				if ( is_array( $stat ) ) {
					$size = 0;
					if ( isset( $stat['size'] ) ) {
						$size = (int) $stat['size'];
					} elseif ( isset( $stat[7] ) ) {
						// Some builds return numeric keys.
						$size = (int) $stat[7];
					}
					$mtime = 0;
					if ( isset( $stat['mtime'] ) ) {
						$mtime = (int) $stat['mtime'];
					} elseif ( isset( $stat[9] ) ) {
						$mtime = (int) $stat[9];
					}
					return array(
						'size'  => max( 0, $size ),
						'mtime' => max( 0, $mtime ),
					);
				}
			} catch ( Exception $e ) {
				// Fall through to error below.
			}
			return new WP_Error( 'asenha_sftp_stat_failed', __( 'Failed to read remote file information.', 'admin-site-enhancements' ) );
		}

		return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
	}

	/**
	 * Delete a remote file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote file path.
	 * @return true|WP_Error
	 */
	public function delete_file( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( 'ssh2' === $this->backend ) {
			if ( ! is_resource( $this->ssh2_sftp ) ) {
				return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
			}
			if ( function_exists( 'ssh2_sftp_unlink' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$ok = @ssh2_sftp_unlink( $this->ssh2_sftp, $path );
				return $ok ? true : new WP_Error( 'asenha_sftp_unlink_failed', __( 'Failed to delete remote file.', 'admin-site-enhancements' ) );
			}
			$prefix = $this->get_ssh2_stream_prefix();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			$ok = @unlink( $prefix . $path );
			return $ok ? true : new WP_Error( 'asenha_sftp_unlink_failed', __( 'Failed to delete remote file.', 'admin-site-enhancements' ) );
		}

		if ( 'phpseclib' === $this->backend && is_object( $this->phpseclib ) && method_exists( $this->phpseclib, 'delete' ) ) {
			try {
				$ok = $this->phpseclib->delete( $path, false );
				return $ok ? true : new WP_Error( 'asenha_sftp_unlink_failed', __( 'Failed to delete remote file.', 'admin-site-enhancements' ) );
			} catch ( Exception $e ) {
				return new WP_Error( 'asenha_sftp_unlink_failed', __( 'Failed to delete remote file.', 'admin-site-enhancements' ) );
			}
		}

		return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
	}

	/**
	 * Upload a local file to the remote server in resumable chunks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $local_path          Absolute local file path.
	 * @param string $remote_path         Absolute remote file path.
	 * @param int    $offset              Offset (bytes) to resume from.
	 * @param int    $byte_budget         Max bytes to send for this call.
	 * @param int    $time_budget_seconds Max seconds to run for this call.
	 * @return array|WP_Error { next_offset:int, done:bool, bytes_sent:int, total_bytes:int }
	 */
	public function upload_file_chunked( $local_path, $remote_path, $offset, $byte_budget, $time_budget_seconds ) {
		$local_path          = (string) $local_path;
		$remote_path         = $this->normalize_remote_path( $remote_path );
		$offset              = max( 0, (int) $offset );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( '' === $local_path || ! file_exists( $local_path ) ) {
			return new WP_Error( 'asenha_sftp_local_missing', __( 'Local file not found.', 'admin-site-enhancements' ) );
		}

		clearstatcache( true, $local_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		$total = (int) filesize( $local_path );
		if ( $total <= 0 ) {
			return new WP_Error( 'asenha_sftp_local_empty', __( 'Local file is empty.', 'admin-site-enhancements' ) );
		}
		if ( $offset >= $total ) {
			return array(
				'next_offset' => $total,
				'done'        => true,
				'bytes_sent'  => 0,
				'total_bytes' => $total,
			);
		}

		$dir = dirname( $remote_path );
		if ( $dir && '/' !== $dir ) {
			$mk = $this->ensure_dir_recursive( $dir );
			if ( is_wp_error( $mk ) ) {
				return $mk;
			}
		}

		$start_at = microtime( true );
		$sent     = 0;

		if ( 'phpseclib' === $this->backend && is_object( $this->phpseclib ) && class_exists( '\\phpseclib3\\Net\\SFTP' ) ) {
			// Chunk by pushing a SOURCE_STRING block at a specific remote offset.
			$remaining = $total - $offset;
			$chunk_len = min( $remaining, $byte_budget );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$in = fopen( $local_path, 'rb' );
			if ( false === $in ) {
				return new WP_Error( 'asenha_sftp_local_open_failed', __( 'Failed to open local file.', 'admin-site-enhancements' ) );
			}
			if ( $offset > 0 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
				fseek( $in, $offset );
			}

			$data = '';
			while ( strlen( $data ) < $chunk_len ) {
				$need = $chunk_len - strlen( $data );
				$buf  = fread( $in, min( 65536, $need ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $buf || '' === $buf ) {
					break;
				}
				$data .= $buf;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );

			if ( '' === $data ) {
				return new WP_Error( 'asenha_sftp_local_read_failed', __( 'Failed to read local file.', 'admin-site-enhancements' ) );
			}

			try {
				// Write at remote offset.
				// Signature: put($remote_file, $data, $mode, $start, $local_start, $progressCallback)
				$ok = $this->phpseclib->put( $remote_path, $data, \phpseclib3\Net\SFTP::SOURCE_STRING, $offset );
				if ( ! $ok ) {
					return new WP_Error( 'asenha_sftp_put_failed', __( 'Failed to upload file to SFTP.', 'admin-site-enhancements' ) );
				}
			} catch ( Exception $e ) {
				return new WP_Error( 'asenha_sftp_put_failed', __( 'Failed to upload file to SFTP.', 'admin-site-enhancements' ) );
			}

			$sent = strlen( $data );
		} else {
			// ssh2 / stream wrapper chunked upload.
			if ( 'ssh2' !== $this->backend || ! is_resource( $this->ssh2_sftp ) ) {
				return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
			}

			$prefix = $this->get_ssh2_stream_prefix();
			$remote_stream_path = $prefix . $remote_path;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$in = fopen( $local_path, 'rb' );
			if ( false === $in ) {
				return new WP_Error( 'asenha_sftp_local_open_failed', __( 'Failed to open local file.', 'admin-site-enhancements' ) );
			}
			if ( $offset > 0 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
				fseek( $in, $offset );
			}

			$mode = ( $offset > 0 ) ? 'c+' : 'wb';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$out = @fopen( $remote_stream_path, $mode );
			if ( false === $out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in );
				return new WP_Error( 'asenha_sftp_remote_open_failed', __( 'Failed to open remote file for writing.', 'admin-site-enhancements' ) );
			}

			if ( $offset > 0 ) {
				// Best-effort seek for resume.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fseek
				$seek_ok = ( 0 === @fseek( $out, $offset ) );
				if ( ! $seek_ok ) {
					// If seeking is unsupported by the stream wrapper, restart safely from 0.
					$offset = 0;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
					fseek( $in, 0 );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out );
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					$out = @fopen( $remote_stream_path, 'wb' );
					if ( false === $out ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $in );
						return new WP_Error( 'asenha_sftp_remote_open_failed', __( 'Failed to open remote file for writing.', 'admin-site-enhancements' ) );
					}
				}
			}

			while ( $sent < $byte_budget && ( microtime( true ) - $start_at ) < $time_budget_seconds ) {
				$need = min( 65536, $byte_budget - $sent );
				$buf  = fread( $in, $need ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $buf || '' === $buf ) {
					break;
				}
				$w = fwrite( $out, $buf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				if ( false === $w || 0 === $w ) {
					break;
				}
				$sent += (int) $w;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );
		}

		$next = min( $total, $offset + $sent );
		$done = ( $next >= $total );

		return array(
			'next_offset' => (int) $next,
			'done'        => (bool) $done,
			'bytes_sent'  => (int) $sent,
			'total_bytes' => (int) $total,
		);
	}

	/**
	 * Download a remote file to local path in resumable chunks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $remote_path         Absolute remote file path.
	 * @param string $local_path          Absolute local file path.
	 * @param int    $offset              Offset (bytes) to resume from.
	 * @param int    $byte_budget         Max bytes to read for this call.
	 * @param int    $time_budget_seconds Max seconds to run for this call.
	 * @return array|WP_Error { next_offset:int, done:bool, bytes_received:int, total_bytes:int }
	 */
	public function download_file_chunked( $remote_path, $local_path, $offset, $byte_budget, $time_budget_seconds ) {
		$remote_path         = $this->normalize_remote_path( $remote_path );
		$local_path          = (string) $local_path;
		$offset              = max( 0, (int) $offset );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );

		$stat = $this->stat_file( $remote_path );
		if ( is_wp_error( $stat ) ) {
			return $stat;
		}
		$total = isset( $stat['size'] ) ? (int) $stat['size'] : 0;
		if ( $total <= 0 ) {
			return new WP_Error( 'asenha_sftp_remote_empty', __( 'Remote file is empty or not found.', 'admin-site-enhancements' ) );
		}
		if ( $offset >= $total ) {
			return array(
				'next_offset'    => $total,
				'done'           => true,
				'bytes_received' => 0,
				'total_bytes'    => $total,
			);
		}

		$received = 0;
		$start_at = microtime( true );

		// Ensure local directory exists.
		$local_dir = dirname( $local_path );
		if ( $local_dir && ! is_dir( $local_dir ) ) {
			wp_mkdir_p( $local_dir );
		}

		if ( 'phpseclib' === $this->backend && is_object( $this->phpseclib ) && class_exists( '\\phpseclib3\\Net\\SFTP' ) && method_exists( $this->phpseclib, 'get' ) ) {
			$remaining = $total - $offset;
			$len       = min( $remaining, $byte_budget );
			try {
				$data = $this->phpseclib->get( $remote_path, false, $offset, $len );
				if ( false === $data || '' === $data ) {
					return new WP_Error( 'asenha_sftp_get_failed', __( 'Failed to download file from SFTP.', 'admin-site-enhancements' ) );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$out = fopen( $local_path, ( 0 === $offset ) ? 'wb' : 'ab' );
				if ( false === $out ) {
					return new WP_Error( 'asenha_sftp_local_open_failed', __( 'Failed to open local file.', 'admin-site-enhancements' ) );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $out, $data );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				$received = strlen( $data );
			} catch ( Exception $e ) {
				return new WP_Error( 'asenha_sftp_get_failed', __( 'Failed to download file from SFTP.', 'admin-site-enhancements' ) );
			}
		} else {
			if ( 'ssh2' !== $this->backend || ! is_resource( $this->ssh2_sftp ) ) {
				return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
			}
			$prefix = $this->get_ssh2_stream_prefix();
			$remote_stream_path = $prefix . $remote_path;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$in = @fopen( $remote_stream_path, 'rb' );
			if ( false === $in ) {
				return new WP_Error( 'asenha_sftp_remote_open_failed', __( 'Failed to open remote file for reading.', 'admin-site-enhancements' ) );
			}
			if ( $offset > 0 ) {
				// Best-effort seek.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fseek
				$seek_ok = ( 0 === @fseek( $in, $offset ) );
				if ( ! $seek_ok ) {
					// If seeking is unsupported, restart from 0 (overwrite).
					$offset = 0;
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$out = fopen( $local_path, ( 0 === $offset ) ? 'wb' : 'ab' );
			if ( false === $out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in );
				return new WP_Error( 'asenha_sftp_local_open_failed', __( 'Failed to open local file.', 'admin-site-enhancements' ) );
			}

			while ( $received < $byte_budget && ( microtime( true ) - $start_at ) < $time_budget_seconds ) {
				$need = min( 65536, $byte_budget - $received );
				$buf  = fread( $in, $need ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $buf || '' === $buf ) {
					break;
				}
				$w = fwrite( $out, $buf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				if ( false === $w || 0 === $w ) {
					break;
				}
				$received += (int) $w;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );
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
	 * Check whether a remote path exists (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote path.
	 * @return bool
	 */
	private function remote_path_exists( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( 'ssh2' === $this->backend && is_resource( $this->ssh2_sftp ) ) {
			$prefix = $this->get_ssh2_stream_prefix();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return @file_exists( $prefix . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		}

		if ( 'phpseclib' === $this->backend && is_object( $this->phpseclib ) ) {
			if ( method_exists( $this->phpseclib, 'stat' ) ) {
				try {
					$stat = $this->phpseclib->stat( $path );
					return is_array( $stat );
				} catch ( Exception $e ) {
					return false;
				}
			}
		}

		return false;
	}

	/**
	 * Get ssh2 stream wrapper prefix.
	 *
	 * @since 8.7.0
	 *
	 * @return string
	 */
	private function get_ssh2_stream_prefix() {
		return 'ssh2.sftp://' . intval( $this->ssh2_sftp );
	}

	/**
	 * Normalize a remote path (best-effort).
	 *
	 * @param string $path Path.
	 * @return string Normalized absolute path.
	 */
	private function normalize_remote_path( $path ) {
		$path = is_string( $path ) ? $path : '';
		$path = trim( $path );
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );

		if ( '' === $path ) {
			return '/';
		}
		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}
		// Prevent traversal.
		if ( preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
			return '/';
		}
		// Trim trailing slash except root.
		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
		}

		return $path;
	}

	/**
	 * ssh2 directory listing.
	 *
	 * @param string $path Remote path.
	 * @return array|WP_Error
	 */
	private function list_dir_ssh2( $path ) {
		if ( ! is_resource( $this->ssh2_sftp ) ) {
			return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
		}

		$prefix = 'ssh2.sftp://' . intval( $this->ssh2_sftp );
		$dir    = $prefix . $path;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @opendir( $dir );
		if ( false === $handle ) {
			return new WP_Error( 'asenha_sftp_dir_open_failed', __( 'Failed to open the remote directory.', 'admin-site-enhancements' ) );
		}

		$dirs = array();

		while ( false !== ( $name = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$name = (string) $name;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			// Hide dotfiles by default.
			if ( '' !== $name && '.' === $name[0] ) {
				continue;
			}

			$child_path = ( '/' === $path ) ? ( '/' . $name ) : ( $path . '/' . $name );

			$is_dir    = false;
			$is_link   = false;
			$mode_bits = 0;
			if ( function_exists( 'ssh2_sftp_lstat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_lstat( $this->ssh2_sftp, $child_path );
				if ( is_array( $stat ) && isset( $stat['mode'] ) ) {
					$mode_bits = (int) $stat['mode'];
				}
			} elseif ( function_exists( 'ssh2_sftp_stat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_stat( $this->ssh2_sftp, $child_path );
				if ( is_array( $stat ) && isset( $stat['mode'] ) ) {
					$mode_bits = (int) $stat['mode'];
				}
			}

			if ( $mode_bits > 0 ) {
				$type_bits = $mode_bits & 0170000;
				$is_link   = ( 0120000 === $type_bits );
				$is_dir    = ( 0040000 === $type_bits );
			}

			// Security: show directories only and exclude symlinks.
			if ( $is_link || ! $is_dir ) {
				continue;
			}

			$item = array(
				'name'            => $name,
				'rel_path'        => $child_path,
				'type'            => 'dir',
				'always_excluded' => false,
				'reason'          => '',
				'has_children'    => true,
			);

			$dirs[] = $item;
		}

		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		usort(
			$dirs,
			function( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);
		return array(
			'path'  => $path,
			'items' => $dirs,
		);
	}

	/**
	 * ssh2: create directory.
	 *
	 * @param string $path Remote path.
	 * @return true|WP_Error
	 */
	private function mkdir_ssh2( $path ) {
		if ( ! is_resource( $this->ssh2_sftp ) ) {
			return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
		}

		if ( function_exists( 'ssh2_sftp_mkdir' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$ok = @ssh2_sftp_mkdir( $this->ssh2_sftp, $path, 0755, false );
			if ( $ok ) {
				return true;
			}
			/* translators: %s: remote path */
			return new WP_Error(
				'asenha_sftp_mkdir_failed',
				sprintf( __( 'Failed to create folder: %s', 'admin-site-enhancements' ), $path )
			);
		}

		$prefix = 'ssh2.sftp://' . intval( $this->ssh2_sftp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		$ok = @mkdir( $prefix . $path, 0755 );
		if ( $ok ) {
			return true;
		}
		/* translators: %s: remote path */
		return new WP_Error(
			'asenha_sftp_mkdir_failed',
			sprintf( __( 'Failed to create folder: %s', 'admin-site-enhancements' ), $path )
		);
	}

	/**
	 * ssh2: safe recursive delete (no symlink traversal).
	 *
	 * @param string $path Remote directory path.
	 * @return true|WP_Error
	 */
	private function delete_dir_recursive_ssh2( $path ) {
		if ( ! is_resource( $this->ssh2_sftp ) ) {
			return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
		}

		$prefix = 'ssh2.sftp://' . intval( $this->ssh2_sftp );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @opendir( $prefix . $path );
		if ( false === $handle ) {
			return new WP_Error( 'asenha_sftp_dir_open_failed', __( 'Failed to open the remote directory.', 'admin-site-enhancements' ) );
		}

		while ( false !== ( $name = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$name = (string) $name;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			$child = ( '/' === $path ) ? ( '/' . $name ) : ( $path . '/' . $name );

			$mode_bits = 0;
			if ( function_exists( 'ssh2_sftp_lstat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_lstat( $this->ssh2_sftp, $child );
				if ( is_array( $stat ) && isset( $stat['mode'] ) ) {
					$mode_bits = (int) $stat['mode'];
				}
			} elseif ( function_exists( 'ssh2_sftp_stat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_stat( $this->ssh2_sftp, $child );
				if ( is_array( $stat ) && isset( $stat['mode'] ) ) {
					$mode_bits = (int) $stat['mode'];
				}
			}

			$type_bits = $mode_bits & 0170000;
			$is_link   = ( 0120000 === $type_bits );
			$is_dir    = ( 0040000 === $type_bits );

			// Never recurse into symlinks.
			if ( $is_dir && ! $is_link ) {
				$result = $this->delete_dir_recursive_ssh2( $child );
				if ( is_wp_error( $result ) ) {
					closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir
					return $result;
				}
				continue;
			}

			// Delete file or symlink.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			$ok = @unlink( $prefix . $child );
			if ( ! $ok ) {
				closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir
				return new WP_Error( 'asenha_sftp_delete_failed', __( 'Failed to delete a remote item.', 'admin-site-enhancements' ) );
			}
		}

		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		// Remove the directory itself.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		$ok = @rmdir( $prefix . $path );
		return $ok ? true : new WP_Error( 'asenha_sftp_delete_failed', __( 'Failed to delete the remote folder.', 'admin-site-enhancements' ) );
	}

	/**
	 * phpseclib directory listing.
	 *
	 * @param string $path Remote path.
	 * @return array|WP_Error
	 */
	private function list_dir_phpseclib( $path ) {
		if ( ! is_object( $this->phpseclib ) ) {
			return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
		}

		$raw = $this->phpseclib->rawlist( $path );
		if ( false === $raw || ! is_array( $raw ) ) {
			return new WP_Error( 'asenha_sftp_dir_open_failed', __( 'Failed to open the remote directory.', 'admin-site-enhancements' ) );
		}

		$dirs = array();

		foreach ( $raw as $name => $info ) {
			$name = (string) $name;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( '' !== $name && '.' === $name[0] ) {
				continue;
			}

			$type  = ( is_array( $info ) && isset( $info['type'] ) ) ? (int) $info['type'] : 0;
			$is_dir = ( 2 === $type );
			$is_link = ( 3 === $type );

			// Security: show directories only and exclude symlinks.
			if ( $is_link || ! $is_dir ) {
				continue;
			}
			$child_path = ( '/' === $path ) ? ( '/' . $name ) : ( $path . '/' . $name );

			$item = array(
				'name'            => $name,
				'rel_path'        => $child_path,
				'type'            => 'dir',
				'always_excluded' => false,
				'reason'          => '',
				'has_children'    => true,
			);

			$dirs[] = $item;
		}

		usort(
			$dirs,
			function( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);
		return array(
			'path'  => $path,
			'items' => $dirs,
		);
	}

	/**
	 * phpseclib: create directory.
	 *
	 * @param string $path Remote path.
	 * @return true|WP_Error
	 */
	private function mkdir_phpseclib( $path ) {
		if ( ! is_object( $this->phpseclib ) ) {
			return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
		}

		$ok = false;
		try {
			$ok = $this->phpseclib->mkdir( $path, -1, false );
		} catch ( Exception $e ) {
			$ok = false;
		}

		if ( $ok ) {
			return true;
		}

		// If it exists now, return a clearer error.
		if ( method_exists( $this->phpseclib, 'is_dir' ) && $this->phpseclib->is_dir( $path ) ) {
			/* translators: %s: remote path */
			return new WP_Error(
				'asenha_sftp_exists',
				sprintf( __( 'Folder already exists: %s', 'admin-site-enhancements' ), $path )
			);
		}
		if ( method_exists( $this->phpseclib, 'file_exists' ) && $this->phpseclib->file_exists( $path ) ) {
			/* translators: %s: remote path */
			return new WP_Error(
				'asenha_sftp_path_not_dir',
				sprintf( __( 'Remote path exists but is not a folder: %s', 'admin-site-enhancements' ), $path )
			);
		}

		/* translators: %s: remote path */
		return new WP_Error(
			'asenha_sftp_mkdir_failed',
			sprintf( __( 'Failed to create folder: %s', 'admin-site-enhancements' ), $path )
		);
	}

	/**
	 * Check whether a remote path is a directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute remote path.
	 * @return bool
	 */
	private function remote_is_dir( $path ) {
		$path = $this->normalize_remote_path( $path );

		if ( 'ssh2' === $this->backend ) {
			if ( ! is_resource( $this->ssh2_sftp ) ) {
				return false;
			}

			$mode_bits = 0;
			if ( function_exists( 'ssh2_sftp_lstat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_lstat( $this->ssh2_sftp, $path );
				if ( is_array( $stat ) && isset( $stat['mode'] ) ) {
					$mode_bits = (int) $stat['mode'];
				}
			} elseif ( function_exists( 'ssh2_sftp_stat' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$stat = @ssh2_sftp_stat( $this->ssh2_sftp, $path );
				if ( is_array( $stat ) && isset( $stat['mode'] ) ) {
					$mode_bits = (int) $stat['mode'];
				}
			}

			if ( $mode_bits > 0 ) {
				$type_bits = $mode_bits & 0170000;
				return ( 0040000 === $type_bits );
			}

			$prefix = $this->get_ssh2_stream_prefix();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return @is_dir( $prefix . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
		}

		if ( 'phpseclib' === $this->backend && is_object( $this->phpseclib ) && method_exists( $this->phpseclib, 'is_dir' ) ) {
			try {
				return (bool) $this->phpseclib->is_dir( $path );
			} catch ( Exception $e ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * phpseclib: safe recursive delete (no symlink traversal).
	 *
	 * @param string $path Remote directory path.
	 * @return true|WP_Error
	 */
	private function delete_dir_recursive_phpseclib( $path ) {
		if ( ! is_object( $this->phpseclib ) ) {
			return new WP_Error( 'asenha_sftp_not_connected', __( 'SFTP is not connected.', 'admin-site-enhancements' ) );
		}

		$list = $this->phpseclib->rawlist( $path );
		if ( false === $list || ! is_array( $list ) ) {
			return new WP_Error( 'asenha_sftp_dir_open_failed', __( 'Failed to open the remote directory.', 'admin-site-enhancements' ) );
		}

		foreach ( $list as $name => $info ) {
			$name = (string) $name;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			$child = ( '/' === $path ) ? ( '/' . $name ) : ( $path . '/' . $name );
			$type  = ( is_array( $info ) && isset( $info['type'] ) ) ? (int) $info['type'] : 0;
			$is_dir  = ( 2 === $type );
			$is_link = ( 3 === $type );

			// Never recurse into symlinks.
			if ( $is_dir && ! $is_link ) {
				$result = $this->delete_dir_recursive_phpseclib( $child );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				continue;
			}

			// Delete file or symlink.
			$ok = $this->phpseclib->delete( $child, false );
			if ( ! $ok ) {
				return new WP_Error( 'asenha_sftp_delete_failed', __( 'Failed to delete a remote item.', 'admin-site-enhancements' ) );
			}
		}

		$ok = $this->phpseclib->rmdir( $path );
		return $ok ? true : new WP_Error( 'asenha_sftp_delete_failed', __( 'Failed to delete the remote folder.', 'admin-site-enhancements' ) );
	}

	/**
	 * Load bundled phpseclib autoloader (module-scoped).
	 *
	 * @return void
	 */
	private function maybe_load_phpseclib() {
		if ( class_exists( '\\phpseclib3\\Net\\SFTP' ) ) {
			return;
		}

		if ( ! defined( 'ASENHA_SITE_BACKUP_PATH' ) ) {
			return;
		}

		$autoload = rtrim( (string) ASENHA_SITE_BACKUP_PATH, '/\\' ) . '/vendor/phpseclib/autoload.php';
		if ( file_exists( $autoload ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			require_once $autoload;
		}
	}
}

