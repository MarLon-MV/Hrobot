<?php
/**
 * Site Backup Dropbox Client
 *
 * Minimal Dropbox API client used by the Site Backup module.
 *
 * - OAuth 2.0 token exchange / refresh (server-side).
 * - Fetch current account information.
 * - Ensure/create a dedicated backups folder (App Folder apps).
 * - Chunked uploads via upload sessions.
 * - Download and delete by path.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Dropbox_Client
 */
class ASENHA_Site_Backup_Dropbox_Client {

	/**
	 * OAuth token endpoint.
	 *
	 * @var string
	 */
	private $token_endpoint = 'https://api.dropbox.com/oauth2/token';

	/**
	 * API base URL.
	 *
	 * @var string
	 */
	private $api_base = 'https://api.dropboxapi.com/2/';

	/**
	 * Content API base URL.
	 *
	 * @var string
	 */
	private $content_base = 'https://content.dropboxapi.com/2/';

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @since 8.7.0
	 *
	 * @param string $app_key     Dropbox app key (client_id).
	 * @param string $app_secret  Dropbox app secret (client_secret).
	 * @param string $code        Authorization code.
	 * @param string $redirect_uri Redirect URI used in the auth request.
	 * @return array|WP_Error {
	 *   @type string $access_token
	 *   @type int    $expires_in
	 *   @type string $refresh_token Optional.
	 *   @type string $scope Optional.
	 *   @type string $token_type Optional.
	 *   @type string $account_id Optional.
	 *   @type string $uid Optional.
	 * }
	 */
	public function exchange_code_for_tokens( $app_key, $app_secret, $code, $redirect_uri ) {
		$app_key      = sanitize_text_field( (string) $app_key );
		$app_secret   = is_string( $app_secret ) ? $app_secret : '';
		$code         = sanitize_text_field( (string) $code );
		$redirect_uri = esc_url_raw( (string) $redirect_uri );

		if ( '' === $app_key || '' === $app_secret || '' === $code || '' === $redirect_uri ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing OAuth parameters.', 'admin-site-enhancements' ) );
		}

		$body = array(
			'code'          => $code,
			'grant_type'    => 'authorization_code',
			'client_id'     => $app_key,
			'client_secret' => $app_secret,
			'redirect_uri'  => $redirect_uri,
		);

		$response = wp_remote_post(
			$this->token_endpoint,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
				),
				'body'        => $body,
			)
		);

		return $this->parse_token_response( $response, 'exchange' );
	}

	/**
	 * Refresh an access token using a refresh token.
	 *
	 * @since 8.7.0
	 *
	 * @param string $app_key       Dropbox app key (client_id).
	 * @param string $app_secret    Dropbox app secret (client_secret).
	 * @param string $refresh_token Refresh token.
	 * @return array|WP_Error {
	 *   @type string $access_token
	 *   @type int    $expires_in
	 *   @type string $scope Optional.
	 *   @type string $token_type Optional.
	 * }
	 */
	public function refresh_access_token( $app_key, $app_secret, $refresh_token ) {
		$app_key       = sanitize_text_field( (string) $app_key );
		$app_secret    = is_string( $app_secret ) ? $app_secret : '';
		$refresh_token = is_string( $refresh_token ) ? $refresh_token : '';

		if ( '' === $app_key || '' === $app_secret || '' === $refresh_token ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing OAuth parameters.', 'admin-site-enhancements' ) );
		}

		$body = array(
			'refresh_token' => $refresh_token,
			'grant_type'    => 'refresh_token',
			'client_id'     => $app_key,
			'client_secret' => $app_secret,
		);

		$response = wp_remote_post(
			$this->token_endpoint,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
				),
				'body'        => $body,
			)
		);

		return $this->parse_token_response( $response, 'refresh' );
	}

	/**
	 * Fetch current account info.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @return array|WP_Error { account_id, email, name }
	 */
	public function get_current_account( $access_token ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		if ( '' === $access_token ) {
			return new WP_Error( 'asenha_dropbox_missing_token', __( 'Access token is missing.', 'admin-site-enhancements' ) );
		}

		$url      = $this->api_base . 'users/get_current_account';
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
					'Accept'        => 'application/json',
				),
				'body'        => '{}',
			)
		);

		$data = $this->parse_json_response( $response, 'get_current_account' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$out = array();
		if ( isset( $data['account_id'] ) && is_string( $data['account_id'] ) ) {
			$out['account_id'] = sanitize_text_field( $data['account_id'] );
		}
		if ( isset( $data['email'] ) && is_string( $data['email'] ) ) {
			$out['email'] = sanitize_email( $data['email'] );
		}
		if ( isset( $data['name']['display_name'] ) && is_string( $data['name']['display_name'] ) ) {
			$out['name'] = sanitize_text_field( $data['name']['display_name'] );
		}

		return $out;
	}

	/**
	 * Ensure a backups folder exists at a path (App Folder root).
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Folder path (e.g. /ASE Backups - example.com).
	 * @return array|WP_Error { id, path_display }
	 */
	public function ensure_backups_folder( $access_token, $path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$path         = sanitize_text_field( (string) $path );
		if ( '' === $access_token || '' === $path ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing folder parameters.', 'admin-site-enhancements' ) );
		}

		$path = '/' . ltrim( $path, '/' );
		$path = rtrim( $path, '/' );

		$meta = $this->files_get_metadata( $access_token, $path );
		if ( is_array( $meta ) ) {
			$tag = isset( $meta['.tag'] ) ? (string) $meta['.tag'] : '';
			if ( 'folder' === $tag ) {
				return array(
					'id'           => isset( $meta['id'] ) ? sanitize_text_field( (string) $meta['id'] ) : '',
					'path_display' => isset( $meta['path_display'] ) ? sanitize_text_field( (string) $meta['path_display'] ) : $path,
				);
			}
		}
		if ( is_wp_error( $meta ) && 'asenha_dropbox_not_found' !== $meta->get_error_code() ) {
			return $meta;
		}

		$created = $this->create_folder_v2( $access_token, $path, true );
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$md = isset( $created['metadata'] ) && is_array( $created['metadata'] ) ? $created['metadata'] : array();
		return array(
			'id'           => isset( $md['id'] ) ? sanitize_text_field( (string) $md['id'] ) : '',
			'path_display' => isset( $md['path_display'] ) ? sanitize_text_field( (string) $md['path_display'] ) : $path,
		);
	}

	/**
	 * Create a folder (wrapper around create_folder_v2).
	 *
	 * Intended for “Reset folder” UX where we want a new folder created (autorename).
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Folder path.
	 * @param bool   $autorename   Auto rename when already exists.
	 * @return array|WP_Error { id, path_display }
	 */
	public function create_folder( $access_token, $path, $autorename = true ) {
		$created = $this->create_folder_v2( $access_token, $path, (bool) $autorename );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$md = isset( $created['metadata'] ) && is_array( $created['metadata'] ) ? $created['metadata'] : array();
		return array(
			'id'           => isset( $md['id'] ) ? sanitize_text_field( (string) $md['id'] ) : '',
			'path_display' => isset( $md['path_display'] ) ? sanitize_text_field( (string) $md['path_display'] ) : sanitize_text_field( (string) $path ),
		);
	}

	/**
	 * Upload a chunk using upload sessions. Caller tracks session_id and offset.
	 *
	 * The session is committed (finish) when the final bytes are sent, or when called
	 * with $offset >= $total_size (finish with empty body).
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $session_id   Existing session id or empty when starting.
	 * @param string $file_path    Local file path.
	 * @param int    $offset       Byte offset to send from.
	 * @param int    $max_bytes    Max bytes to send in this call.
	 * @param int    $total_size   Total file size.
	 * @param string $dest_path    Destination path (includes folder + filename).
	 * @return array|WP_Error { next_offset:int, done:bool, session_id:string }
	 */
	public function upload_session_send_chunk( $access_token, $session_id, $file_path, $offset, $max_bytes, $total_size, $dest_path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$session_id   = sanitize_text_field( (string) $session_id );
		$file_path    = (string) $file_path;
		$offset       = max( 0, (int) $offset );
		$max_bytes    = max( 1, (int) $max_bytes );
		$total_size   = max( 0, (int) $total_size );
		$dest_path    = sanitize_text_field( (string) $dest_path );

		if ( '' === $access_token || '' === $file_path || '' === $dest_path || $total_size <= 0 ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing upload parameters.', 'admin-site-enhancements' ) );
		}

		$dest_path = '/' . ltrim( $dest_path, '/' );

		// If all bytes were already uploaded, commit the session (finish with empty body).
		if ( $offset >= $total_size ) {
			if ( '' === $session_id ) {
				return new WP_Error( 'asenha_dropbox_session_missing', __( 'Upload session is missing.', 'admin-site-enhancements' ) );
			}
			$fin = $this->upload_session_finish( $access_token, $session_id, $total_size, '', $dest_path );
			if ( is_wp_error( $fin ) ) {
				$correct = $this->get_correct_offset_from_error( $fin );
				if ( null !== $correct ) {
					return array(
						'next_offset' => (int) $correct,
						'done'        => false,
						'session_id'  => $session_id,
					);
				}
				return $fin;
			}
			return array(
				'next_offset' => $total_size,
				'done'        => true,
				'session_id'  => $session_id,
			);
		}

		$remaining = $total_size - $offset;
		$chunk_len = min( $remaining, $max_bytes );

		$chunk = $this->read_file_chunk( $file_path, $offset, $chunk_len );
		if ( is_wp_error( $chunk ) ) {
			return $chunk;
		}

		$next_offset = $offset + $chunk_len;
		$is_last     = ( $next_offset >= $total_size );

		// Start new session.
		if ( '' === $session_id && 0 === $offset ) {
			$st = $this->upload_session_start( $access_token, $chunk, false );
			if ( is_wp_error( $st ) ) {
				return $st;
			}
			$session_id = sanitize_text_field( (string) $st );
			return array(
				'next_offset' => (int) $next_offset,
				'done'        => false,
				'session_id'  => $session_id,
			);
		}

		if ( '' === $session_id ) {
			return new WP_Error( 'asenha_dropbox_session_missing', __( 'Upload session is missing.', 'admin-site-enhancements' ) );
		}

		// Commit on last chunk.
		if ( $is_last ) {
			$fin = $this->upload_session_finish( $access_token, $session_id, $offset, $chunk, $dest_path );
			if ( is_wp_error( $fin ) ) {
				$correct = $this->get_correct_offset_from_error( $fin );
				if ( null !== $correct ) {
					return array(
						'next_offset' => (int) $correct,
						'done'        => false,
						'session_id'  => $session_id,
					);
				}
				return $fin;
			}
			return array(
				'next_offset' => $total_size,
				'done'        => true,
				'session_id'  => $session_id,
			);
		}

		$app = $this->upload_session_append_v2( $access_token, $session_id, $offset, $chunk, false );
		if ( is_wp_error( $app ) ) {
			$correct = $this->get_correct_offset_from_error( $app );
			if ( null !== $correct ) {
				return array(
					'next_offset' => (int) $correct,
					'done'        => false,
					'session_id'  => $session_id,
				);
			}
			return $app;
		}

		return array(
			'next_offset' => (int) $next_offset,
			'done'        => false,
			'session_id'  => $session_id,
		);
	}

	/**
	 * Download a file by path to a local file path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Dropbox path.
	 * @param string $dest_path    Destination local file path.
	 * @return true|WP_Error
	 */
	public function download_path_to_file( $access_token, $path, $dest_path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$path         = sanitize_text_field( (string) $path );
		$dest_path    = (string) $dest_path;
		if ( '' === $access_token || '' === $path || '' === $dest_path ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing download parameters.', 'admin-site-enhancements' ) );
		}

		$path = '/' . ltrim( $path, '/' );
		$arg  = wp_json_encode( array( 'path' => $path ) );
		if ( false === $arg || '' === $arg ) {
			return new WP_Error( 'asenha_dropbox_invalid_request', __( 'Failed to build Dropbox download request.', 'admin-site-enhancements' ) );
		}

		$url      = $this->content_base . 'files/download';
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 60,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization'    => 'Bearer ' . $access_token,
					'Dropbox-API-Arg'  => $arg,
					'Content-Type'     => 'text/plain; charset=utf-8',
					'Accept'           => 'application/octet-stream',
				),
				'body'        => '',
				'stream'      => true,
				'filename'    => $dest_path,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		/*
		 * When streaming, WP HTTP API may not retain the response body for errors.
		 * Dropbox errors are typically JSON, and may have been streamed to the destination file.
		 * Attempt to recover the error payload to provide actionable feedback (e.g. missing_scope).
		 */
		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === $body && '' !== $dest_path && file_exists( $dest_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$fh = @fopen( $dest_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
			if ( false !== $fh ) {
				$body = (string) fread( $fh, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				$body = ltrim( $body );
			}
		}

		if ( '' !== $body ) {
			$resp2         = is_array( $response ) ? $response : array();
			$resp2['body'] = $body;
			return $this->parse_dropbox_error_response( $resp2, 'download' );
		}

		return $this->parse_dropbox_error_response( $response, 'download' );
	}

	/**
	 * Download a file by path in resumable range chunks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token        Access token.
	 * @param string $path                Dropbox path.
	 * @param int    $total_size          Total file size.
	 * @param string $local_path          Destination local path.
	 * @param int    $offset              Resume offset.
	 * @param int    $byte_budget         Maximum bytes this call may download.
	 * @param int    $time_budget_seconds Maximum seconds this call may run.
	 * @param int    $http_chunk_bytes    HTTP range size.
	 * @return array|WP_Error
	 */
	public function download_path_chunked( $access_token, $path, $total_size, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk_bytes = 1048576 ) {
		$access_token        = is_string( $access_token ) ? $access_token : '';
		$path                = sanitize_text_field( (string) $path );
		$total_size          = max( 0, (int) $total_size );
		$local_path          = (string) $local_path;
		$offset              = max( 0, (int) $offset );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$http_chunk_bytes    = max( 64 * 1024, (int) $http_chunk_bytes );

		if ( '' === $access_token || '' === $path || '' === $local_path || $total_size <= 0 ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing download parameters.', 'admin-site-enhancements' ) );
		}

		$path = '/' . ltrim( $path, '/' );
		if ( $offset >= $total_size ) {
			return array(
				'next_offset'    => $total_size,
				'done'           => true,
				'bytes_received' => 0,
				'total_bytes'    => $total_size,
			);
		}

		$local_dir = dirname( $local_path );
		if ( $local_dir && ! is_dir( $local_dir ) ) {
			wp_mkdir_p( $local_dir );
		}

		$url      = $this->content_base . 'files/download';
		$received = 0;
		$start_at = microtime( true );

		while ( $received < $byte_budget && ( microtime( true ) - $start_at ) < $time_budget_seconds && ( $offset + $received ) < $total_size ) {
			$chunk_end = min( $total_size - 1, $offset + $received + min( $http_chunk_bytes, $byte_budget - $received ) - 1 );
			$arg       = wp_json_encode( array( 'path' => $path ) );
			if ( false === $arg || '' === $arg ) {
				return new WP_Error( 'asenha_dropbox_invalid_request', __( 'Failed to build Dropbox download request.', 'admin-site-enhancements' ) );
			}

			$response = wp_remote_post(
				$url,
				array(
					'timeout'     => max( 30, $time_budget_seconds + 15 ),
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array(
						'Authorization'   => 'Bearer ' . $access_token,
						'Dropbox-API-Arg' => $arg,
						'Content-Type'    => 'text/plain; charset=utf-8',
						'Accept'          => 'application/octet-stream',
						'Range'           => 'bytes=' . ( $offset + $received ) . '-' . $chunk_end,
					),
					'body'        => '',
				)
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 416 === $code && $offset + $received >= $total_size ) {
				break;
			}
			if ( 206 !== $code ) {
				return $this->parse_dropbox_error_response( $response, 'download_range' );
			}

			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || '' === $body ) {
				break;
			}

			$written = file_put_contents( $local_path, $body, ( 0 === $offset && 0 === $received ) ? 0 : FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $written ) {
				return new WP_Error( 'asenha_dropbox_download_write_failed', __( 'Failed to write download chunk to disk.', 'admin-site-enhancements' ) );
			}

			$received += (int) $written;
		}

		$next = min( $total_size, $offset + $received );

		return array(
			'next_offset'    => (int) $next,
			'done'           => ( $next >= $total_size ),
			'bytes_received' => (int) $received,
			'total_bytes'    => (int) $total_size,
		);
	}

	/**
	 * Delete a file/folder by path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Dropbox path.
	 * @return true|WP_Error
	 */
	public function delete_path( $access_token, $path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$path         = sanitize_text_field( (string) $path );
		if ( '' === $access_token || '' === $path ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing delete parameters.', 'admin-site-enhancements' ) );
		}
		$path = '/' . ltrim( $path, '/' );

		$url      = $this->api_base . 'files/delete_v2';
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
					'Accept'        => 'application/json',
				),
				'body'        => wp_json_encode( array( 'path' => $path ) ),
			)
		);

		$data = $this->parse_json_response( $response, 'delete' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return true;
	}

	/**
	 * Get metadata for a path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Path.
	 * @return array|WP_Error
	 */
	public function get_path_metadata( $access_token, $path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$path         = sanitize_text_field( (string) $path );
		if ( '' === $access_token || '' === $path ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing metadata parameters.', 'admin-site-enhancements' ) );
		}
		$path = '/' . ltrim( $path, '/' );

		$url      = $this->api_base . 'files/get_metadata';
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
					'Accept'        => 'application/json',
				),
				'body'        => wp_json_encode( array( 'path' => $path ) ),
			)
		);

		$data = $this->parse_json_response( $response, 'get_metadata' );
		if ( is_wp_error( $data ) ) {
			$tag = $data->get_error_data();
			if ( is_array( $tag ) && ! empty( $tag['error_tag'] ) && 'path/not_found' === (string) $tag['error_tag'] ) {
				return new WP_Error( 'asenha_dropbox_not_found', __( 'Dropbox path not found.', 'admin-site-enhancements' ) );
			}
			return $data;
		}
		return $data;
	}

	/**
	 * Backward-compatible internal alias for Dropbox metadata lookups.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Path.
	 * @return array|WP_Error
	 */
	private function files_get_metadata( $access_token, $path ) {
		return $this->get_path_metadata( $access_token, $path );
	}

	/**
	 * Find a file in a Dropbox folder by exact name.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $folder_path  Folder path.
	 * @param string $name         File name.
	 * @return array|false|WP_Error
	 */
	public function find_file_in_folder_by_name( $access_token, $folder_path, $name ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$folder_path  = sanitize_text_field( (string) $folder_path );
		$name         = sanitize_text_field( (string) $name );
		if ( '' === $access_token || '' === $folder_path || '' === $name ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing file search parameters.', 'admin-site-enhancements' ) );
		}

		$folder_path = '/' . ltrim( $folder_path, '/' );
		$url         = $this->api_base . 'files/list_folder';
		$response    = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
					'Accept'        => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'path'                                => $folder_path,
						'recursive'                           => false,
						'include_media_info'                  => false,
						'include_deleted'                     => false,
						'include_has_explicit_shared_members' => false,
					)
				),
			)
		);

		$data = $this->parse_json_response( $response, 'list_folder' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$entries = isset( $data['entries'] ) && is_array( $data['entries'] ) ? $data['entries'] : array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$tag        = isset( $entry['.tag'] ) ? (string) $entry['.tag'] : '';
			$entry_name = isset( $entry['name'] ) ? (string) $entry['name'] : '';
			if ( 'file' === $tag && $entry_name === $name ) {
				return $entry;
			}
		}

		return false;
	}

	/**
	 * Create a folder.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $path         Path.
	 * @param bool   $autorename   Auto rename.
	 * @return array|WP_Error
	 */
	private function create_folder_v2( $access_token, $path, $autorename ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$path         = sanitize_text_field( (string) $path );
		$autorename   = (bool) $autorename;
		if ( '' === $access_token || '' === $path ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing create-folder parameters.', 'admin-site-enhancements' ) );
		}
		$path = '/' . ltrim( $path, '/' );
		$path = rtrim( $path, '/' );

		$url      = $this->api_base . 'files/create_folder_v2';
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
					'Accept'        => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'path'       => $path,
						'autorename' => $autorename,
					)
				),
			)
		);

		return $this->parse_json_response( $response, 'create_folder' );
	}

	/**
	 * Start an upload session.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $data         Binary data chunk.
	 * @param bool   $close        Whether to close the session immediately.
	 * @return string|WP_Error Session ID.
	 */
	private function upload_session_start( $access_token, $data, $close ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$data         = is_string( $data ) ? $data : '';
		$close        = (bool) $close;
		if ( '' === $access_token ) {
			return new WP_Error( 'asenha_dropbox_missing_token', __( 'Access token is missing.', 'admin-site-enhancements' ) );
		}

		$url      = $this->content_base . 'files/upload_session/start';
		$arg      = array(
			'close' => $close,
		);
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 25,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization'   => 'Bearer ' . $access_token,
					'Dropbox-API-Arg' => wp_json_encode( $arg ),
					'Content-Type'    => 'application/octet-stream',
				),
				'body'        => $data,
			)
		);

		$data = $this->parse_json_response( $response, 'upload_session_start' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$session_id = isset( $data['session_id'] ) ? sanitize_text_field( (string) $data['session_id'] ) : '';
		if ( '' === $session_id ) {
			return new WP_Error( 'asenha_dropbox_upload_failed', __( 'Failed to start upload session.', 'admin-site-enhancements' ) );
		}
		return $session_id;
	}

	/**
	 * Append bytes to an upload session.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $session_id   Session ID.
	 * @param int    $offset       Offset.
	 * @param string $data         Binary data.
	 * @param bool   $close        Close session.
	 * @return true|WP_Error
	 */
	private function upload_session_append_v2( $access_token, $session_id, $offset, $data, $close ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$session_id   = sanitize_text_field( (string) $session_id );
		$offset       = max( 0, (int) $offset );
		$data         = is_string( $data ) ? $data : '';
		$close        = (bool) $close;
		if ( '' === $access_token || '' === $session_id ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing upload session parameters.', 'admin-site-enhancements' ) );
		}

		$url = $this->content_base . 'files/upload_session/append_v2';
		$arg = array(
			'cursor' => array(
				'session_id' => $session_id,
				'offset'     => $offset,
			),
			'close'  => $close,
		);
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 25,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization'   => 'Bearer ' . $access_token,
					'Dropbox-API-Arg' => wp_json_encode( $arg ),
					'Content-Type'    => 'application/octet-stream',
				),
				'body'        => $data,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		return $this->parse_dropbox_error_response( $response, 'upload_session_append' );
	}

	/**
	 * Finish an upload session and commit file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $session_id   Session ID.
	 * @param int    $offset       Offset.
	 * @param string $data         Final data bytes (may be empty).
	 * @param string $dest_path    Destination path.
	 * @return array|WP_Error File metadata.
	 */
	private function upload_session_finish( $access_token, $session_id, $offset, $data, $dest_path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$session_id   = sanitize_text_field( (string) $session_id );
		$offset       = max( 0, (int) $offset );
		$data         = is_string( $data ) ? $data : '';
		$dest_path    = sanitize_text_field( (string) $dest_path );

		if ( '' === $access_token || '' === $session_id || '' === $dest_path ) {
			return new WP_Error( 'asenha_dropbox_missing_params', __( 'Missing finish parameters.', 'admin-site-enhancements' ) );
		}

		$dest_path = '/' . ltrim( $dest_path, '/' );

		$url = $this->content_base . 'files/upload_session/finish';
		$arg = array(
			'cursor' => array(
				'session_id' => $session_id,
				'offset'     => $offset,
			),
			'commit' => array(
				'path'           => $dest_path,
				'mode'           => 'overwrite',
				'autorename'     => false,
				'mute'           => false,
				'strict_conflict'=> false,
			),
		);
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 25,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization'   => 'Bearer ' . $access_token,
					'Dropbox-API-Arg' => wp_json_encode( $arg ),
					'Content-Type'    => 'application/octet-stream',
				),
				'body'        => $data,
			)
		);

		return $this->parse_json_response( $response, 'upload_session_finish' );
	}

	/**
	 * Parse a token endpoint response.
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $context  Context.
	 * @return array|WP_Error
	 */
	private function parse_token_response( $response, $context ) {
		$context = sanitize_key( (string) $context );
		$data    = $this->parse_json_response( $response, 'token_' . $context );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
			return new WP_Error( 'asenha_dropbox_token_failed', __( 'OAuth token response was invalid.', 'admin-site-enhancements' ) );
		}

		$out = array(
			'access_token' => (string) $data['access_token'],
			'expires_in'   => isset( $data['expires_in'] ) ? max( 0, (int) $data['expires_in'] ) : 0,
		);
		if ( isset( $data['refresh_token'] ) && is_string( $data['refresh_token'] ) && '' !== $data['refresh_token'] ) {
			$out['refresh_token'] = (string) $data['refresh_token'];
		}
		if ( isset( $data['scope'] ) && is_string( $data['scope'] ) ) {
			$out['scope'] = sanitize_text_field( $data['scope'] );
		}
		if ( isset( $data['token_type'] ) && is_string( $data['token_type'] ) ) {
			$out['token_type'] = sanitize_text_field( $data['token_type'] );
		}
		if ( isset( $data['account_id'] ) && is_string( $data['account_id'] ) ) {
			$out['account_id'] = sanitize_text_field( $data['account_id'] );
		}
		if ( isset( $data['uid'] ) && ( is_string( $data['uid'] ) || is_numeric( $data['uid'] ) ) ) {
			$out['uid'] = sanitize_text_field( (string) $data['uid'] );
		}

		return $out;
	}

	/**
	 * Parse a JSON response, returning decoded array or WP_Error.
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $context  Context.
	 * @return array|WP_Error
	 */
	private function parse_json_response( $response, $context ) {
		$context = sanitize_key( (string) $context );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return $this->parse_dropbox_error_response( $response, $context );
		}

		return $data;
	}

	/**
	 * Parse Dropbox API error response (best-effort) into WP_Error.
	 *
	 * @param array $response HTTP response array.
	 * @param string $context Context string.
	 * @return WP_Error
	 */
	private function parse_dropbox_error_response( $response, $context ) {
		$context = sanitize_key( (string) $context );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		$msg = __( 'Dropbox request failed.', 'admin-site-enhancements' );
		if ( is_array( $data ) && isset( $data['error_summary'] ) && is_string( $data['error_summary'] ) ) {
			$msg = sanitize_text_field( $data['error_summary'] );
		} else {
			/* translators: %d: HTTP status code */
			$msg = sprintf( __( 'Dropbox request failed (HTTP %d).', 'admin-site-enhancements' ), $code );
		}

		// Best-effort extract union tag and correct_offset for upload session offset recovery.
		$error_tag = $this->extract_error_tag( $data );
		$correct   = $this->extract_correct_offset( $data );
		$err_data  = array(
			'context'        => $context,
			'error_tag'      => $error_tag,
			'correct_offset' => $correct,
		);

		// Map specific not-found for paths.
		if ( '' !== $error_tag && false !== strpos( $error_tag, 'path/not_found' ) ) {
			return new WP_Error(
				'asenha_dropbox_not_found',
				__( 'Dropbox path not found.', 'admin-site-enhancements' ),
				array(
					'context'   => $context,
					'error_tag' => $error_tag,
				)
			);
		}

		return new WP_Error( 'asenha_dropbox_request_failed', $msg, $err_data );
	}

	/**
	 * Extract a flattened error tag from Dropbox error structure.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return string
	 */
	private function extract_error_tag( $data ) {
		if ( ! is_array( $data ) || empty( $data['error'] ) || ! is_array( $data['error'] ) ) {
			return '';
		}
		$e = $data['error'];
		$tag = isset( $e['.tag'] ) && is_string( $e['.tag'] ) ? (string) $e['.tag'] : '';
		if ( '' === $tag ) {
			return '';
		}

		// Special-case path error nesting.
		if ( 'path' === $tag && isset( $e['path'] ) && is_array( $e['path'] ) ) {
			$ptag = isset( $e['path']['.tag'] ) && is_string( $e['path']['.tag'] ) ? (string) $e['path']['.tag'] : '';
			if ( '' !== $ptag ) {
				return 'path/' . $ptag;
			}
		}

		// Special-case upload session lookup nesting.
		if ( 'upload_session_lookup' === $tag && isset( $e['upload_session_lookup'] ) && is_array( $e['upload_session_lookup'] ) ) {
			$ltag = isset( $e['upload_session_lookup']['.tag'] ) && is_string( $e['upload_session_lookup']['.tag'] ) ? (string) $e['upload_session_lookup']['.tag'] : '';
			if ( '' !== $ltag ) {
				return 'upload_session_lookup/' . $ltag;
			}
		}

		return $tag;
	}

	/**
	 * Extract correct_offset from incorrect_offset error, when present.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return int|null
	 */
	private function extract_correct_offset( $data ) {
		if ( ! is_array( $data ) || empty( $data['error'] ) || ! is_array( $data['error'] ) ) {
			return null;
		}
		$e = $data['error'];
		if ( isset( $e['.tag'] ) && 'upload_session_lookup' === (string) $e['.tag'] && isset( $e['upload_session_lookup'] ) && is_array( $e['upload_session_lookup'] ) ) {
			$lookup = $e['upload_session_lookup'];
			if ( isset( $lookup['.tag'] ) && 'incorrect_offset' === (string) $lookup['.tag'] && isset( $lookup['incorrect_offset']['correct_offset'] ) ) {
				return (int) $lookup['incorrect_offset']['correct_offset'];
			}
		}
		return null;
	}

	/**
	 * Get correct offset value from a WP_Error, if present.
	 *
	 * @param WP_Error $err WP_Error.
	 * @return int|null
	 */
	private function get_correct_offset_from_error( $err ) {
		if ( ! is_wp_error( $err ) ) {
			return null;
		}
		$data = $err->get_error_data();
		if ( is_array( $data ) && isset( $data['correct_offset'] ) && null !== $data['correct_offset'] ) {
			return (int) $data['correct_offset'];
		}
		return null;
	}

	/**
	 * Read a chunk from a local file.
	 *
	 * @param string $file_path File path.
	 * @param int    $offset    Offset.
	 * @param int    $length    Bytes.
	 * @return string|WP_Error
	 */
	private function read_file_chunk( $file_path, $offset, $length ) {
		$file_path = (string) $file_path;
		$offset    = max( 0, (int) $offset );
		$length    = max( 0, (int) $length );

		if ( '' === $file_path || $length <= 0 ) {
			return new WP_Error( 'asenha_dropbox_chunk_invalid', __( 'Invalid file chunk request.', 'admin-site-enhancements' ) );
		}

		$fh = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
		if ( ! $fh ) {
			return new WP_Error( 'asenha_dropbox_chunk_open_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
		}

		if ( 0 !== $offset ) {
			$ok = @fseek( $fh, $offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fseek
			if ( 0 !== $ok ) {
				@fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return new WP_Error( 'asenha_dropbox_chunk_seek_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
			}
		}

		$data = '';
		$remaining = $length;
		while ( $remaining > 0 && ! feof( $fh ) ) {
			$read = @fread( $fh, min( 1024 * 1024, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
			if ( false === $read ) {
				@fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return new WP_Error( 'asenha_dropbox_chunk_read_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
			}
			if ( '' === $read ) {
				break;
			}
			$data      .= $read;
			$remaining -= strlen( $read );
		}

		@fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose

		if ( '' === $data ) {
			return new WP_Error( 'asenha_dropbox_chunk_empty', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
		}

		return $data;
	}
}

