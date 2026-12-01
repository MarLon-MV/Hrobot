<?php
/**
 * Site Backup Google Drive Client
 *
 * Minimal Google Drive API client used by the Site Backup module.
 *
 * - OAuth 2.0 token exchange / refresh (server-side).
 * - Ensure/create a dedicated backups folder.
 * - Resumable uploads for large artifacts (chunked + resumable).
 * - File lookup (by name within folder), download, delete.
 *
 * Note: This client intentionally avoids the Google PHP SDK to keep the module
 * dependency-free and consistent with the existing Site Backup architecture.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Google_Drive_Client
 */
class ASENHA_Site_Backup_Google_Drive_Client {

	/**
	 * OAuth token endpoint.
	 *
	 * @var string
	 */
	private $token_endpoint = 'https://oauth2.googleapis.com/token';

	/**
	 * OpenID userinfo endpoint.
	 *
	 * @var string
	 */
	private $userinfo_endpoint = 'https://openidconnect.googleapis.com/v1/userinfo';

	/**
	 * Drive API base URL.
	 *
	 * @var string
	 */
	private $drive_api_base = 'https://www.googleapis.com/drive/v3/';

	/**
	 * Drive upload API base URL.
	 *
	 * @var string
	 */
	private $drive_upload_base = 'https://www.googleapis.com/upload/drive/v3/';

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @since 8.7.0
	 *
	 * @param string $client_id     OAuth client ID.
	 * @param string $client_secret OAuth client secret.
	 * @param string $code          Authorization code.
	 * @param string $redirect_uri  Redirect URI used in the auth request.
	 * @return array|WP_Error {
	 *   @type string $access_token
	 *   @type int    $expires_in
	 *   @type string $refresh_token Optional.
	 *   @type string $scope Optional.
	 *   @type string $token_type Optional.
	 * }
	 */
	public function exchange_code_for_tokens( $client_id, $client_secret, $code, $redirect_uri ) {
		$client_id     = sanitize_text_field( (string) $client_id );
		$client_secret = is_string( $client_secret ) ? $client_secret : '';
		$code          = sanitize_text_field( (string) $code );
		$redirect_uri  = esc_url_raw( (string) $redirect_uri );

		if ( '' === $client_id || '' === $client_secret || '' === $code || '' === $redirect_uri ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing OAuth parameters.', 'admin-site-enhancements' ) );
		}

		$body = array(
			'code'          => $code,
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'redirect_uri'  => $redirect_uri,
			'grant_type'    => 'authorization_code',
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
	 * @param string $client_id     OAuth client ID.
	 * @param string $client_secret OAuth client secret.
	 * @param string $refresh_token Refresh token.
	 * @return array|WP_Error {
	 *   @type string $access_token
	 *   @type int    $expires_in
	 *   @type string $scope Optional.
	 *   @type string $token_type Optional.
	 * }
	 */
	public function refresh_access_token( $client_id, $client_secret, $refresh_token ) {
		$client_id     = sanitize_text_field( (string) $client_id );
		$client_secret = is_string( $client_secret ) ? $client_secret : '';
		$refresh_token = is_string( $refresh_token ) ? $refresh_token : '';

		if ( '' === $client_id || '' === $client_secret || '' === $refresh_token ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing OAuth parameters.', 'admin-site-enhancements' ) );
		}

		$body = array(
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'refresh_token' => $refresh_token,
			'grant_type'    => 'refresh_token',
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
	 * Fetch OpenID userinfo (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @return array|WP_Error { email, name, sub, picture? }
	 */
	public function get_userinfo( $access_token ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		if ( '' === $access_token ) {
			return new WP_Error( 'asenha_gdrive_missing_token', __( 'Access token is missing.', 'admin-site-enhancements' ) );
		}

		$response = wp_remote_get(
			$this->userinfo_endpoint,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'asenha_gdrive_userinfo_failed', __( 'Failed to fetch user profile information.', 'admin-site-enhancements' ) );
		}

		$out = array();
		if ( isset( $data['email'] ) && is_string( $data['email'] ) ) {
			$out['email'] = sanitize_email( $data['email'] );
		}
		if ( isset( $data['name'] ) && is_string( $data['name'] ) ) {
			$out['name'] = sanitize_text_field( $data['name'] );
		}
		if ( isset( $data['sub'] ) && is_string( $data['sub'] ) ) {
			$out['sub'] = sanitize_text_field( $data['sub'] );
		}
		if ( isset( $data['picture'] ) && is_string( $data['picture'] ) ) {
			$out['picture'] = esc_url_raw( $data['picture'] );
		}

		return $out;
	}

	/**
	 * Ensure the dedicated backups folder exists.
	 *
	 * If $folder_id is provided, it is validated (must be a folder and not trashed).
	 * Otherwise, a new folder is created.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $folder_id    Existing folder ID (optional).
	 * @param string $folder_name  Folder name to create when missing.
	 * @param array  $app_props    Optional appProperties map.
	 * @return array|WP_Error { id, name }
	 */
	public function ensure_backups_folder( $access_token, $folder_id, $folder_name, $app_props = array() ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$folder_id    = sanitize_text_field( (string) $folder_id );
		$folder_name  = sanitize_text_field( (string) $folder_name );
		$app_props    = is_array( $app_props ) ? $app_props : array();

		if ( '' === $access_token ) {
			return new WP_Error( 'asenha_gdrive_missing_token', __( 'Access token is missing.', 'admin-site-enhancements' ) );
		}
		if ( '' === $folder_name ) {
			$folder_name = __( 'ASE Backups', 'admin-site-enhancements' );
		}

		if ( '' !== $folder_id ) {
			$file = $this->get_file(
				$access_token,
				$folder_id,
				'id,name,mimeType,trashed'
			);
			if ( ! is_wp_error( $file ) ) {
				$is_folder = ( isset( $file['mimeType'] ) && 'application/vnd.google-apps.folder' === (string) $file['mimeType'] );
				$trashed   = ! empty( $file['trashed'] );
				if ( $is_folder && ! $trashed ) {
					return array(
						'id'   => isset( $file['id'] ) ? sanitize_text_field( (string) $file['id'] ) : $folder_id,
						'name' => isset( $file['name'] ) ? sanitize_text_field( (string) $file['name'] ) : $folder_name,
					);
				}
			}
		}

		// Create a new folder.
		return $this->create_folder( $access_token, $folder_name, $app_props );
	}

	/**
	 * Create a folder.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $name         Folder name.
	 * @param array  $app_props    Optional appProperties map.
	 * @return array|WP_Error { id, name }
	 */
	public function create_folder( $access_token, $name, $app_props = array() ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$name         = sanitize_text_field( (string) $name );
		$app_props    = is_array( $app_props ) ? $app_props : array();

		if ( '' === $access_token || '' === $name ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing folder parameters.', 'admin-site-enhancements' ) );
		}

		$body = array(
			'name'     => $name,
			'mimeType' => 'application/vnd.google-apps.folder',
		);
		if ( ! empty( $app_props ) ) {
			$body['appProperties'] = $app_props;
		}

		$url      = $this->drive_api_base . 'files';
		$response = $this->drive_json_request( 'POST', $url, $access_token, $body, array( 'fields' => 'id,name' ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'id'   => isset( $response['id'] ) ? sanitize_text_field( (string) $response['id'] ) : '',
			'name' => isset( $response['name'] ) ? sanitize_text_field( (string) $response['name'] ) : $name,
		);
	}

	/**
	 * Get a file metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $file_id      File ID.
	 * @param string $fields       Fields list (comma-separated).
	 * @return array|WP_Error
	 */
	public function get_file( $access_token, $file_id, $fields ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$file_id      = sanitize_text_field( (string) $file_id );
		$fields       = sanitize_text_field( (string) $fields );

		if ( '' === $access_token || '' === $file_id ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing file parameters.', 'admin-site-enhancements' ) );
		}

		$url = $this->drive_api_base . 'files/' . rawurlencode( $file_id );
		return $this->drive_json_request( 'GET', $url, $access_token, null, array( 'fields' => $fields ) );
	}

	/**
	 * Find a file in a folder by exact name (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $folder_id    Parent folder ID.
	 * @param string $name         Exact file name.
	 * @param string $fields       Files fields list (e.g. "files(id,name,size)").
	 * @return array|false|WP_Error File resource array, false if not found, or WP_Error.
	 */
	public function find_file_in_folder_by_name( $access_token, $folder_id, $name, $fields = 'files(id,name,size,modifiedTime,mimeType)' ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$folder_id    = sanitize_text_field( (string) $folder_id );
		$name         = (string) $name;
		$fields       = sanitize_text_field( (string) $fields );

		if ( '' === $access_token || '' === $folder_id || '' === $name ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing file search parameters.', 'admin-site-enhancements' ) );
		}

		$q_name   = $this->escape_drive_q_string( $name );
		$q_folder = $this->escape_drive_q_string( $folder_id );
		$q        = "name = '{$q_name}' and '{$q_folder}' in parents and trashed = false";

		$url      = $this->drive_api_base . 'files';
		$response = $this->drive_json_request(
			'GET',
			$url,
			$access_token,
			null,
			array(
				'q'      => $q,
				'fields' => $fields,
				'pageSize' => 1,
				'spaces' => 'drive',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$files = isset( $response['files'] ) && is_array( $response['files'] ) ? $response['files'] : array();
		if ( empty( $files ) || ! is_array( $files[0] ) ) {
			return false;
		}

		return $files[0];
	}

	/**
	 * Start a resumable upload session.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $name         Destination filename.
	 * @param string $parent_id    Folder ID.
	 * @param int    $total_size   Total bytes.
	 * @param string $mime_type    MIME type.
	 * @param array  $app_props    Optional appProperties map.
	 * @return string|WP_Error Resumable session URL.
	 */
	public function start_resumable_upload( $access_token, $name, $parent_id, $total_size, $mime_type = 'application/octet-stream', $app_props = array() ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$name         = sanitize_text_field( (string) $name );
		$parent_id    = sanitize_text_field( (string) $parent_id );
		$total_size   = max( 0, (int) $total_size );
		$mime_type    = sanitize_text_field( (string) $mime_type );
		$app_props    = is_array( $app_props ) ? $app_props : array();

		if ( '' === $access_token || '' === $name || '' === $parent_id || $total_size <= 0 ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing upload parameters.', 'admin-site-enhancements' ) );
		}

		$meta = array(
			'name'    => $name,
			'parents' => array( $parent_id ),
		);
		if ( ! empty( $app_props ) ) {
			$meta['appProperties'] = $app_props;
		}

		$url = $this->drive_upload_base . 'files?uploadType=resumable';

		$response = wp_remote_request(
			$url,
			array(
				'method'      => 'POST',
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization'          => 'Bearer ' . $access_token,
					'Content-Type'           => 'application/json; charset=utf-8',
					'X-Upload-Content-Type'  => $mime_type,
					'X-Upload-Content-Length'=> (string) $total_size,
				),
				'body'        => wp_json_encode( $meta ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$headers = wp_remote_retrieve_headers( $response );
		$location = '';
		if ( is_object( $headers ) && isset( $headers['location'] ) ) {
			$location = (string) $headers['location'];
		} elseif ( is_array( $headers ) && isset( $headers['location'] ) ) {
			$location = (string) $headers['location'];
		}
		$location = esc_url_raw( $location );

		if ( $code < 200 || $code >= 300 || '' === $location ) {
			return new WP_Error( 'asenha_gdrive_resumable_start_failed', __( 'Failed to start a resumable upload.', 'admin-site-enhancements' ) );
		}

		return $location;
	}

	/**
	 * Upload one chunk to a resumable upload session.
	 *
	 * @since 8.7.0
	 *
	 * @param string $session_url Session URL from start_resumable_upload().
	 * @param string $file_path   Local file path.
	 * @param int    $offset      Byte offset to start from.
	 * @param int    $max_bytes   Maximum bytes to send in this request.
	 * @param int    $total_size  Total file size bytes.
	 * @return array|WP_Error { next_offset:int, done:bool, file_id?:string }
	 */
	public function upload_resumable_chunk( $session_url, $file_path, $offset, $max_bytes, $total_size ) {
		$session_url = esc_url_raw( (string) $session_url );
		$file_path   = (string) $file_path;
		$offset      = max( 0, (int) $offset );
		$max_bytes   = max( 1, (int) $max_bytes );
		$total_size  = max( 0, (int) $total_size );

		if ( '' === $session_url || '' === $file_path || $total_size <= 0 ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing upload parameters.', 'admin-site-enhancements' ) );
		}
		if ( $offset >= $total_size ) {
			return array(
				'next_offset' => $total_size,
				'done'        => true,
			);
		}

		$remaining = $total_size - $offset;
		$chunk_len = min( $remaining, $max_bytes );
		$end       = $offset + $chunk_len - 1;

		$chunk = $this->read_file_chunk( $file_path, $offset, $chunk_len );
		if ( is_wp_error( $chunk ) ) {
			return $chunk;
		}

		$response = wp_remote_request(
			$session_url,
			array(
				'method'      => 'PUT',
				'timeout'     => 25,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Length' => (string) $chunk_len,
					'Content-Range'  => 'bytes ' . $offset . '-' . $end . '/' . $total_size,
				),
				'body'        => $chunk,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		// 308 Resume Incomplete.
		if ( 308 === $code ) {
			$headers = wp_remote_retrieve_headers( $response );
			$range = '';
			if ( is_object( $headers ) && isset( $headers['range'] ) ) {
				$range = (string) $headers['range'];
			} elseif ( is_array( $headers ) && isset( $headers['range'] ) ) {
				$range = (string) $headers['range'];
			}
			$next = $end + 1;
			if ( '' !== $range && preg_match( '/bytes\\s*=\\s*0-(\\d+)/i', $range, $m ) ) {
				$next = (int) $m[1] + 1;
			}
			$next = min( $total_size, max( $offset, $next ) );

			return array(
				'next_offset' => $next,
				'done'        => false,
			);
		}

		// Completed: 200 or 201 with file resource.
		if ( 200 === $code || 201 === $code ) {
			$body = (string) wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );
			$file_id = '';
			if ( is_array( $data ) && isset( $data['id'] ) ) {
				$file_id = sanitize_text_field( (string) $data['id'] );
			}

			$out = array(
				'next_offset' => $total_size,
				'done'        => true,
			);
			if ( '' !== $file_id ) {
				$out['file_id'] = $file_id;
			}
			return $out;
		}

		// Anything else.
		return new WP_Error( 'asenha_gdrive_upload_failed', __( 'Resumable upload failed.', 'admin-site-enhancements' ) );
	}

	/**
	 * Delete a Drive file by ID.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $file_id      File ID.
	 * @return true|WP_Error
	 */
	public function delete_file( $access_token, $file_id ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$file_id      = sanitize_text_field( (string) $file_id );
		if ( '' === $access_token || '' === $file_id ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing delete parameters.', 'admin-site-enhancements' ) );
		}

		$url      = $this->drive_api_base . 'files/' . rawurlencode( $file_id );
		$response = wp_remote_request(
			$url,
			array(
				'method'      => 'DELETE',
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 204 === $code || ( $code >= 200 && $code < 300 ) ) {
			return true;
		}
		return new WP_Error( 'asenha_gdrive_delete_failed', __( 'Failed to delete file from Google Drive.', 'admin-site-enhancements' ) );
	}

	/**
	 * Download a file's content to a local path.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token Access token.
	 * @param string $file_id      File ID.
	 * @param string $dest_path    Destination local file path.
	 * @return true|WP_Error
	 */
	public function download_file_to_path( $access_token, $file_id, $dest_path ) {
		$access_token = is_string( $access_token ) ? $access_token : '';
		$file_id      = sanitize_text_field( (string) $file_id );
		$dest_path    = (string) $dest_path;
		if ( '' === $access_token || '' === $file_id || '' === $dest_path ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing download parameters.', 'admin-site-enhancements' ) );
		}

		$url = $this->drive_api_base . 'files/' . rawurlencode( $file_id ) . '?alt=media';
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 60,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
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

		return new WP_Error(
			'asenha_gdrive_download_failed',
			/* translators: %d: HTTP response code */
			sprintf( __( 'Failed to download file from Google Drive (HTTP %d).', 'admin-site-enhancements' ), $code ),
			array( 'status' => $code )
		);
	}

	/**
	 * Download a file's content in resumable range chunks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $access_token        Access token.
	 * @param string $file_id             File ID.
	 * @param int    $total_size          Total file size.
	 * @param string $local_path          Destination local path.
	 * @param int    $offset              Resume offset.
	 * @param int    $byte_budget         Maximum bytes this call may download.
	 * @param int    $time_budget_seconds Maximum seconds this call may run.
	 * @param int    $http_chunk_bytes    HTTP range size.
	 * @return array|WP_Error
	 */
	public function download_file_chunked( $access_token, $file_id, $total_size, $local_path, $offset, $byte_budget, $time_budget_seconds, $http_chunk_bytes = 1048576 ) {
		$access_token        = is_string( $access_token ) ? $access_token : '';
		$file_id             = sanitize_text_field( (string) $file_id );
		$total_size          = max( 0, (int) $total_size );
		$local_path          = (string) $local_path;
		$offset              = max( 0, (int) $offset );
		$byte_budget         = max( 1024 * 1024, (int) $byte_budget );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$http_chunk_bytes    = max( 64 * 1024, (int) $http_chunk_bytes );

		if ( '' === $access_token || '' === $file_id || '' === $local_path || $total_size <= 0 ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing download parameters.', 'admin-site-enhancements' ) );
		}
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

		$url      = $this->drive_api_base . 'files/' . rawurlencode( $file_id ) . '?alt=media';
		$received = 0;
		$start_at = microtime( true );
		$max_attempts = 3;

		while ( $received < $byte_budget && ( microtime( true ) - $start_at ) < $time_budget_seconds && ( $offset + $received ) < $total_size ) {
			$range_start = $offset + $received;
			$range_bytes = min( $http_chunk_bytes, $byte_budget - $received, $total_size - $range_start );
			$chunk_end   = min( $total_size - 1, $range_start + $range_bytes - 1 );
			$response    = null;

			for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
				$response = wp_remote_get(
					$url,
					array(
						'timeout'             => max( 30, $time_budget_seconds + 15 ),
						'redirection'         => 0,
						'sslverify'           => true,
						'limit_response_size' => $range_bytes,
						'headers'             => array(
							'Authorization' => 'Bearer ' . $access_token,
							'Range'         => 'bytes=' . $range_start . '-' . $chunk_end,
						),
					)
				);

				if ( is_wp_error( $response ) ) {
					if ( $attempt < $max_attempts && ( microtime( true ) - $start_at ) < $time_budget_seconds ) {
						usleep( min( 1000000, 250000 * $attempt ) );
						continue;
					}
					return $response;
				}

				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( in_array( $code, array( 429, 500, 502, 503, 504 ), true ) && $attempt < $max_attempts && ( microtime( true ) - $start_at ) < $time_budget_seconds ) {
					usleep( min( 1000000, 250000 * $attempt ) );
					continue;
				}

				break;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 416 === $code && $offset + $received >= $total_size ) {
				break;
			}
			if ( 401 === $code ) {
				return new WP_Error(
					'asenha_gdrive_unauthorized',
					__( 'Google Drive access token expired while downloading.', 'admin-site-enhancements' ),
					array( 'status' => $code )
				);
			}
			if ( 206 !== $code ) {
				return new WP_Error(
					'asenha_gdrive_range_failed',
					/* translators: %d: HTTP response code */
					sprintf( __( 'Google Drive range download failed (HTTP %d).', 'admin-site-enhancements' ), $code ),
					array( 'status' => $code )
				);
			}

			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || '' === $body ) {
				break;
			}

			$body_length = strlen( $body );
			if ( $body_length !== $range_bytes ) {
				return new WP_Error(
					'asenha_gdrive_range_size_mismatch',
					__( 'Google Drive returned an incomplete download chunk.', 'admin-site-enhancements' ),
					array(
						'status'   => $code,
						'expected' => $range_bytes,
						'actual'   => $body_length,
					)
				);
			}

			$written = file_put_contents( $local_path, $body, ( 0 === $offset && 0 === $received ) ? 0 : FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $written ) {
				return new WP_Error( 'asenha_gdrive_download_write_failed', __( 'Failed to write download chunk to disk.', 'admin-site-enhancements' ) );
			}
			if ( (int) $written !== $body_length ) {
				return new WP_Error( 'asenha_gdrive_download_write_incomplete', __( 'Failed to write the complete download chunk to disk.', 'admin-site-enhancements' ) );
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
	 * Make a JSON request to Drive API and decode the JSON response.
	 *
	 * @param string     $method       HTTP method.
	 * @param string     $url          Full URL.
	 * @param string     $access_token Access token.
	 * @param array|null $json_body    JSON body (for POST/PATCH). Use null for no body.
	 * @param array      $query        Query args to add.
	 * @return array|WP_Error
	 */
	private function drive_json_request( $method, $url, $access_token, $json_body, $query = array() ) {
		$method       = strtoupper( sanitize_text_field( (string) $method ) );
		$url          = esc_url_raw( (string) $url );
		$access_token = is_string( $access_token ) ? $access_token : '';
		$query        = is_array( $query ) ? $query : array();

		if ( '' === $url || '' === $access_token ) {
			return new WP_Error( 'asenha_gdrive_missing_params', __( 'Missing request parameters.', 'admin-site-enhancements' ) );
		}

		if ( ! empty( $query ) ) {
			$url = add_query_arg( $query, $url );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 20,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $access_token,
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $json_body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $json_body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			// Best-effort surface Google error message without leaking secrets.
			$msg = __( 'Google Drive request failed.', 'admin-site-enhancements' );
			if ( is_array( $data ) && isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ) {
				$msg = sanitize_text_field( $data['error']['message'] );
			}
			return new WP_Error( 'asenha_gdrive_request_failed', $msg );
		}

		return $data;
	}

	/**
	 * Parse OAuth token endpoint response.
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $context  Context string.
	 * @return array|WP_Error
	 */
	private function parse_token_response( $response, $context ) {
		$context = sanitize_key( (string) $context );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'asenha_gdrive_token_failed', __( 'Failed to obtain OAuth token.', 'admin-site-enhancements' ) );
		}

		if ( empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
			return new WP_Error( 'asenha_gdrive_token_failed', __( 'OAuth token response was invalid.', 'admin-site-enhancements' ) );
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

		return $out;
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
			return new WP_Error( 'asenha_gdrive_chunk_invalid', __( 'Invalid file chunk request.', 'admin-site-enhancements' ) );
		}

		$fh = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen
		if ( ! $fh ) {
			return new WP_Error( 'asenha_gdrive_chunk_open_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
		}

		if ( 0 !== $offset ) {
			$ok = @fseek( $fh, $offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fseek
			if ( 0 !== $ok ) {
				@fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return new WP_Error( 'asenha_gdrive_chunk_seek_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
			}
		}

		$data = '';
		$remaining = $length;
		while ( $remaining > 0 && ! feof( $fh ) ) {
			$read = @fread( $fh, min( 1024 * 1024, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
			if ( false === $read ) {
				@fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
				return new WP_Error( 'asenha_gdrive_chunk_read_failed', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
			}
			if ( '' === $read ) {
				break;
			}
			$data      .= $read;
			$remaining -= strlen( $read );
		}

		@fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose

		if ( '' === $data ) {
			return new WP_Error( 'asenha_gdrive_chunk_empty', __( 'Failed to read local backup artifact.', 'admin-site-enhancements' ) );
		}

		return $data;
	}

	/**
	 * Escape a string for use inside a Drive files.list q single-quoted string.
	 *
	 * @param string $value Raw string.
	 * @return string Escaped string (no surrounding quotes).
	 */
	private function escape_drive_q_string( $value ) {
		$value = (string) $value;
		// Backslash-escape single quotes.
		return str_replace( "'", "\\'", $value );
	}
}

