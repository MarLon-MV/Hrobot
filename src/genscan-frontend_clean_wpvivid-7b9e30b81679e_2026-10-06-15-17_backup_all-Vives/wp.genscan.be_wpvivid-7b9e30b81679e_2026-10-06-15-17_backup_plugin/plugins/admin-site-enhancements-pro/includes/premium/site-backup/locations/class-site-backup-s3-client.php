<?php
/**
 * Site Backup Amazon S3 Client
 *
 * Minimal Amazon S3 API client for the Site Backup module.
 *
 * - AWS Signature Version 4 signing (no AWS SDK dependency).
 * - Multipart upload (CreateMultipartUpload / UploadPart / Complete / Abort).
 * - DeleteObject.
 * - Presigned GET download URL generation.
 *
 * Note: This client intentionally uploads small artifacts using PutObject and
 * larger artifacts using multipart upload to support resumable sending.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_S3_Client
 */
class ASENHA_Site_Backup_S3_Client {

	/**
	 * Minimum part size for S3 multipart uploads (except final part).
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $multipart_min_part_bytes = 5242880; // 5MB.

	/**
	 * Max presign expiry (seconds). Keep short to reduce leak risk.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $max_presign_expires = 900; // 15 minutes.

	/**
	 * Create a multipart upload and return upload ID.
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key (path within bucket).
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @param string $content_type      Optional content type.
	 * @return string|WP_Error UploadId string or WP_Error.
	 */
	public function create_multipart_upload( $bucket, $region, $object_key, $access_key_id, $secret_access_key, $content_type = 'application/octet-stream', $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';
		$content_type      = sanitize_text_field( (string) $content_type );

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $access_key_id || '' === $secret_access_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}

		$endpoint = $this->build_s3_endpoint( $bucket, $region, $object_key, array( 'uploads' => '' ), $connection_settings );
		$headers  = array(
			'Content-Type' => '' !== $content_type ? $content_type : 'application/octet-stream',
		);

		$response = $this->signed_request(
			'POST',
			$endpoint,
			$region,
			$access_key_id,
			$secret_access_key,
			$headers,
			''
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return $this->build_http_error( 'asenha_s3_create_failed', __( 'Failed to create S3 upload session.', 'admin-site-enhancements' ), $code, $body );
		}

		$upload_id = $this->extract_xml_tag_value( $body, 'UploadId' );
		$upload_id = sanitize_text_field( (string) $upload_id );
		if ( '' === $upload_id ) {
			return new WP_Error( 'asenha_s3_invalid_response', __( 'S3 returned an invalid multipart upload response.', 'admin-site-enhancements' ) );
		}

		return $upload_id;
	}

	/**
	 * Upload a single part for an existing multipart upload.
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $upload_id         Multipart upload ID.
	 * @param int    $part_number       Part number (1..10000).
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @param string $file_path         Local file path.
	 * @param int    $offset            Byte offset in the local file.
	 * @param int    $length            Number of bytes to upload for this part.
	 * @return array|WP_Error { next_offset:int, done:bool, etag:string }
	 */
	public function upload_part_from_file( $bucket, $region, $object_key, $upload_id, $part_number, $access_key_id, $secret_access_key, $file_path, $offset, $length, $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$upload_id         = sanitize_text_field( (string) $upload_id );
		$part_number       = max( 1, (int) $part_number );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';
		$file_path         = (string) $file_path;
		$offset            = max( 0, (int) $offset );
		$length            = max( 1, (int) $length );

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $upload_id || '' === $access_key_id || '' === $secret_access_key || '' === $file_path ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}
		if ( $part_number > 10000 ) {
			return new WP_Error( 'asenha_s3_invalid_part', __( 'Invalid S3 part number.', 'admin-site-enhancements' ) );
		}
		if ( ! file_exists( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'asenha_s3_missing_file', __( 'Local file not found.', 'admin-site-enhancements' ) );
		}

		$chunk = $this->read_file_chunk( $file_path, $offset, $length );
		if ( is_wp_error( $chunk ) ) {
			return $chunk;
		}

		$endpoint = $this->build_s3_endpoint(
			$bucket,
			$region,
			$object_key,
			array(
				'partNumber' => (string) $part_number,
				'uploadId'   => $upload_id,
			),
			$connection_settings
		);

		$response = $this->signed_request(
			'PUT',
			$endpoint,
			$region,
			$access_key_id,
			$secret_access_key,
			array(),
			$chunk
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return $this->build_http_error( 'asenha_s3_upload_part_failed', __( 'Failed to upload S3 part.', 'admin-site-enhancements' ), $code, $body );
		}

		$etag = wp_remote_retrieve_header( $response, 'etag' );
		$etag = is_array( $etag ) ? (string) reset( $etag ) : (string) $etag;
		$etag = trim( $etag );
		$etag = trim( $etag, '"' );

		if ( '' === $etag ) {
			return new WP_Error( 'asenha_s3_missing_etag', __( 'S3 did not return an ETag for the uploaded part.', 'admin-site-enhancements' ) );
		}

		return array(
			'next_offset' => (int) ( $offset + $length ),
			'done'        => false,
			'etag'        => $etag,
		);
	}

	/**
	 * Complete a multipart upload.
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $upload_id         Multipart upload ID.
	 * @param array  $parts             Array of parts: each item has {part_number:int, etag:string}.
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @return true|WP_Error
	 */
	public function complete_multipart_upload( $bucket, $region, $object_key, $upload_id, $parts, $access_key_id, $secret_access_key, $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$upload_id         = sanitize_text_field( (string) $upload_id );
		$parts             = is_array( $parts ) ? $parts : array();
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $upload_id || '' === $access_key_id || '' === $secret_access_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}

		$clean_parts = array();
		foreach ( $parts as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$pn   = isset( $p['part_number'] ) ? (int) $p['part_number'] : 0;
			$etag = isset( $p['etag'] ) ? (string) $p['etag'] : '';
			$pn   = max( 1, $pn );
			$etag = trim( $etag );
			$etag = trim( $etag, '"' );
			if ( $pn <= 0 || $pn > 10000 || '' === $etag ) {
				continue;
			}
			$clean_parts[] = array(
				'part_number' => $pn,
				'etag'        => $etag,
			);
		}

		if ( empty( $clean_parts ) ) {
			return new WP_Error( 'asenha_s3_missing_parts', __( 'Missing multipart upload parts.', 'admin-site-enhancements' ) );
		}

		usort(
			$clean_parts,
			function( $a, $b ) {
				return ( (int) $a['part_number'] <=> (int) $b['part_number'] );
			}
		);

		$xml = '<CompleteMultipartUpload>';
		foreach ( $clean_parts as $p ) {
			$xml .= '<Part>';
			$xml .= '<PartNumber>' . (int) $p['part_number'] . '</PartNumber>';
			$xml .= '<ETag>"' . esc_html( (string) $p['etag'] ) . '"</ETag>';
			$xml .= '</Part>';
		}
		$xml .= '</CompleteMultipartUpload>';

		$endpoint = $this->build_s3_endpoint(
			$bucket,
			$region,
			$object_key,
			array(
				'uploadId' => $upload_id,
			),
			$connection_settings
		);

		$response = $this->signed_request(
			'POST',
			$endpoint,
			$region,
			$access_key_id,
			$secret_access_key,
			array(
				'Content-Type' => 'application/xml',
			),
			$xml
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return $this->build_http_error( 'asenha_s3_complete_failed', __( 'Failed to complete S3 multipart upload.', 'admin-site-enhancements' ), $code, $body );
		}

		return true;
	}

	/**
	 * Abort a multipart upload (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $upload_id         Multipart upload ID.
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @return true|WP_Error
	 */
	public function abort_multipart_upload( $bucket, $region, $object_key, $upload_id, $access_key_id, $secret_access_key, $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$upload_id         = sanitize_text_field( (string) $upload_id );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $upload_id || '' === $access_key_id || '' === $secret_access_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}

		$endpoint = $this->build_s3_endpoint(
			$bucket,
			$region,
			$object_key,
			array(
				'uploadId' => $upload_id,
			),
			$connection_settings
		);

		$response = $this->signed_request(
			'DELETE',
			$endpoint,
			$region,
			$access_key_id,
			$secret_access_key,
			array(),
			''
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		$body = (string) wp_remote_retrieve_body( $response );
		return $this->build_http_error( 'asenha_s3_abort_failed', __( 'Failed to abort S3 multipart upload.', 'admin-site-enhancements' ), $code, $body );
	}

	/**
	 * PutObject with an in-memory body (small payloads).
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @param string $body              Body bytes.
	 * @param string $content_type      Optional content type.
	 * @return true|WP_Error
	 */
	public function put_object( $bucket, $region, $object_key, $access_key_id, $secret_access_key, $body, $content_type = 'application/octet-stream', $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';
		$body              = is_string( $body ) ? $body : '';
		$content_type      = sanitize_text_field( (string) $content_type );

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $access_key_id || '' === $secret_access_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}

		$endpoint = $this->build_s3_endpoint( $bucket, $region, $object_key, array(), $connection_settings );
		$headers  = array(
			'Content-Type' => '' !== $content_type ? $content_type : 'application/octet-stream',
		);

		$response = $this->signed_request(
			'PUT',
			$endpoint,
			$region,
			$access_key_id,
			$secret_access_key,
			$headers,
			$body
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$resp_body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return $this->build_http_error( 'asenha_s3_put_failed', __( 'Failed to upload file to S3.', 'admin-site-enhancements' ), $code, $resp_body );
		}

		return true;
	}

	/**
	 * PutObject from a local file (for small artifacts).
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @param string $file_path         Local file path.
	 * @param string $content_type      Optional content type.
	 * @return true|WP_Error
	 */
	public function put_object_from_file( $bucket, $region, $object_key, $access_key_id, $secret_access_key, $file_path, $content_type = 'application/octet-stream', $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';
		$file_path         = (string) $file_path;
		$content_type      = sanitize_text_field( (string) $content_type );

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $access_key_id || '' === $secret_access_key || '' === $file_path ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}
		if ( ! file_exists( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'asenha_s3_missing_file', __( 'Local file not found.', 'admin-site-enhancements' ) );
		}

		$content = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return new WP_Error( 'asenha_s3_read_failed', __( 'Failed to read local file for upload.', 'admin-site-enhancements' ) );
		}
		return $this->put_object( $bucket, $region, $object_key, $access_key_id, $secret_access_key, $content, $content_type, $connection_settings );
	}

	/**
	 * DeleteObject.
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @return true|WP_Error
	 */
	public function delete_object( $bucket, $region, $object_key, $access_key_id, $secret_access_key, $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $access_key_id || '' === $secret_access_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}

		$endpoint = $this->build_s3_endpoint( $bucket, $region, $object_key, array(), $connection_settings );
		$response = $this->signed_request(
			'DELETE',
			$endpoint,
			$region,
			$access_key_id,
			$secret_access_key,
			array(),
			''
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		return $this->build_http_error( 'asenha_s3_delete_failed', __( 'Failed to delete S3 object.', 'admin-site-enhancements' ), $code, $body );
	}

	/**
	 * Generate a presigned GET URL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket            Bucket name.
	 * @param string $region            AWS region.
	 * @param string $object_key        Object key.
	 * @param string $access_key_id     AWS access key ID.
	 * @param string $secret_access_key AWS secret access key.
	 * @param int    $expires           Expiry (seconds).
	 * @return string|WP_Error
	 */
	public function presign_get_url( $bucket, $region, $object_key, $access_key_id, $secret_access_key, $expires = 300, $connection_settings = array() ) {
		$bucket            = $this->sanitize_bucket( $bucket );
		$region            = $this->sanitize_region( $region );
		$object_key        = $this->sanitize_object_key( $object_key );
		$access_key_id     = sanitize_text_field( (string) $access_key_id );
		$secret_access_key = is_string( $secret_access_key ) ? $secret_access_key : '';
		$expires           = max( 60, (int) $expires );
		$expires           = min( (int) $this->max_presign_expires, $expires );

		if ( '' === $bucket || '' === $region || '' === $object_key || '' === $access_key_id || '' === $secret_access_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 parameters.', 'admin-site-enhancements' ) );
		}

		$amz_date = gmdate( 'Ymd\THis\Z' );
		$date     = gmdate( 'Ymd' );
		$scope    = $date . '/' . $region . '/s3/aws4_request';
		$credential = $access_key_id . '/' . $scope;

		$endpoint = $this->build_s3_endpoint( $bucket, $region, $object_key, array(), $connection_settings );
		$parsed   = wp_parse_url( $endpoint );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['path'] ) ) {
			return new WP_Error( 'asenha_s3_invalid_endpoint', __( 'Invalid S3 endpoint.', 'admin-site-enhancements' ) );
		}

		$host = $this->build_host_with_port(
			(string) $parsed['host'],
			isset( $parsed['port'] ) ? (int) $parsed['port'] : 0
		);
		$path = (string) $parsed['path'];

		$query = array(
			'X-Amz-Algorithm'  => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential' => $credential,
			'X-Amz-Date'       => $amz_date,
			'X-Amz-Expires'    => (string) $expires,
			'X-Amz-SignedHeaders' => 'host',
		);

		$canonical_query = $this->build_canonical_query_string( $query );
		$canonical_uri   = $this->build_canonical_uri( $path );

		$canonical_headers = 'host:' . strtolower( $host ) . "\n";
		$signed_headers    = 'host';

		// For S3 presigned URLs, use UNSIGNED-PAYLOAD.
		$payload_hash = 'UNSIGNED-PAYLOAD';

		$canonical_request = "GET\n{$canonical_uri}\n{$canonical_query}\n{$canonical_headers}\n{$signed_headers}\n{$payload_hash}";
		$string_to_sign    = "AWS4-HMAC-SHA256\n{$amz_date}\n{$scope}\n" . hash( 'sha256', $canonical_request );

		$signing_key = $this->get_signing_key( $secret_access_key, $date, $region, 's3' );
		$signature   = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$query['X-Amz-Signature'] = $signature;
		$final_query = $this->build_query_string( $query );

		$scheme = isset( $parsed['scheme'] ) ? (string) $parsed['scheme'] : 'https';
		$base   = $scheme . '://' . $host . $path;

		return $base . '?' . $final_query;
	}

	/**
	 * Get minimum multipart part bytes.
	 *
	 * @since 8.7.0
	 *
	 * @return int
	 */
	public function get_multipart_min_part_bytes() {
		return (int) $this->multipart_min_part_bytes;
	}

	/**
	 * Sanitize S3 connection settings.
	 *
	 * @since 8.7.0
	 *
	 * @param array $connection_settings Connection settings.
	 * @return array
	 */
	private function sanitize_connection_settings( $connection_settings ) {
		$connection_settings = is_array( $connection_settings ) ? $connection_settings : array();
		$endpoint_url        = isset( $connection_settings['endpoint_url'] ) ? esc_url_raw( (string) $connection_settings['endpoint_url'] ) : '';
		$force_path_style    = ! empty( $connection_settings['force_path_style'] );

		$endpoint_url = untrailingslashit( $endpoint_url );
		if ( '' !== $endpoint_url ) {
			$parsed = wp_parse_url( $endpoint_url );
			$scheme = is_array( $parsed ) && isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
			$host   = is_array( $parsed ) && isset( $parsed['host'] ) ? (string) $parsed['host'] : '';
			if ( '' === $scheme || '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				$endpoint_url = '';
			}
		}

		return array(
			'endpoint_url'     => $endpoint_url,
			'force_path_style' => (bool) $force_path_style,
		);
	}

	/**
	 * Build a host header value, including port when required.
	 *
	 * @since 8.7.0
	 *
	 * @param string $host Hostname.
	 * @param int    $port Port.
	 * @return string
	 */
	private function build_host_with_port( $host, $port ) {
		$host = strtolower( sanitize_text_field( (string) $host ) );
		$port = (int) $port;
		if ( $port > 0 ) {
			return $host . ':' . $port;
		}
		return $host;
	}

	/**
	 * Build an S3 endpoint URL (handles dotted buckets by falling back to path-style).
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket     Bucket name.
	 * @param string $region     AWS region.
	 * @param string $object_key Object key.
	 * @param array  $query      Query params.
	 * @return string
	 */
	private function build_s3_endpoint( $bucket, $region, $object_key, $query, $connection_settings = array() ) {
		$bucket     = $this->sanitize_bucket( $bucket );
		$region     = $this->sanitize_region( $region );
		$object_key = $this->sanitize_object_key( $object_key );
		$query      = is_array( $query ) ? $query : array();
		$connection_settings = $this->sanitize_connection_settings( $connection_settings );

		$endpoint_url = isset( $connection_settings['endpoint_url'] ) ? (string) $connection_settings['endpoint_url'] : '';
		$force_path_style = ! empty( $connection_settings['force_path_style'] );
		$use_path_style   = $force_path_style || ( false !== strpos( $bucket, '.' ) );

		$host   = '';
		$scheme = 'https';
		$port   = 0;
		$path   = '';
		if ( '' !== $endpoint_url ) {
			$parsed_endpoint = wp_parse_url( $endpoint_url );
			if ( ! is_array( $parsed_endpoint ) || empty( $parsed_endpoint['host'] ) ) {
				return '';
			}

			$scheme = isset( $parsed_endpoint['scheme'] ) ? strtolower( (string) $parsed_endpoint['scheme'] ) : 'https';
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				$scheme = 'https';
			}

			$host = strtolower( (string) $parsed_endpoint['host'] );
			$port = isset( $parsed_endpoint['port'] ) ? (int) $parsed_endpoint['port'] : 0;
			$base_path = isset( $parsed_endpoint['path'] ) ? (string) $parsed_endpoint['path'] : '';
			$base_path = '/' . trim( $base_path, '/' );
			if ( '/' === $base_path ) {
				$base_path = '';
			}

			if ( $use_path_style ) {
				$path = $base_path . '/' . $bucket . '/' . ltrim( $object_key, '/' );
			} else {
				$host = $bucket . '.' . $host;
				$path = $base_path . '/' . ltrim( $object_key, '/' );
			}
		} else {
			if ( $use_path_style ) {
				if ( 'us-east-1' === $region ) {
					$host = 's3.amazonaws.com';
				} else {
					$host = 's3.' . $region . '.amazonaws.com';
				}
				$path = '/' . $bucket . '/' . ltrim( $object_key, '/' );
			} else {
				if ( 'us-east-1' === $region ) {
					$host = $bucket . '.s3.amazonaws.com';
				} else {
					$host = $bucket . '.s3.' . $region . '.amazonaws.com';
				}
				$path = '/' . ltrim( $object_key, '/' );
			}
		}

		$path = $this->encode_uri_path( $path );
		$url  = $scheme . '://' . $this->build_host_with_port( $host, $port ) . $path;

		if ( ! empty( $query ) ) {
			$url .= '?' . $this->build_query_string( $query );
		}

		return $url;
	}

	/**
	 * Perform a signed S3 request.
	 *
	 * @since 8.7.0
	 *
	 * @param string $method           HTTP method.
	 * @param string $url              Full URL.
	 * @param string $region           AWS region.
	 * @param string $access_key_id    Access key id.
	 * @param string $secret_key       Secret access key.
	 * @param array  $headers          Additional headers.
	 * @param string $body             Request body.
	 * @return array|WP_Error
	 */
	private function signed_request( $method, $url, $region, $access_key_id, $secret_key, $headers, $body ) {
		$method        = strtoupper( sanitize_key( (string) $method ) );
		$url           = esc_url_raw( (string) $url );
		$region        = $this->sanitize_region( $region );
		$access_key_id = sanitize_text_field( (string) $access_key_id );
		$secret_key    = is_string( $secret_key ) ? $secret_key : '';
		$headers       = is_array( $headers ) ? $headers : array();
		$body          = is_string( $body ) ? $body : '';

		if ( '' === $method || '' === $url || '' === $region || '' === $access_key_id || '' === $secret_key ) {
			return new WP_Error( 'asenha_s3_missing_params', __( 'Missing S3 request parameters.', 'admin-site-enhancements' ) );
		}

		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return new WP_Error( 'asenha_s3_invalid_url', __( 'Invalid S3 request URL.', 'admin-site-enhancements' ) );
		}

		$host = $this->build_host_with_port(
			strtolower( (string) $parsed['host'] ),
			isset( $parsed['port'] ) ? (int) $parsed['port'] : 0
		);
		$path = isset( $parsed['path'] ) ? (string) $parsed['path'] : '/';
		$qs   = isset( $parsed['query'] ) ? (string) $parsed['query'] : '';

		$amz_date = gmdate( 'Ymd\THis\Z' );
		$date     = gmdate( 'Ymd' );
		$scope    = $date . '/' . $region . '/s3/aws4_request';

		$payload_hash = hash( 'sha256', $body );

		$canon_uri = $this->build_canonical_uri( $path );
		$canon_qs  = $this->build_canonical_query_string_from_raw( $qs );

		// Build canonical headers (host + x-amz-* + any custom).
		$base_headers = array(
			'host'                 => $host,
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $amz_date,
		);

		// Merge caller headers (case-insensitive) but do not let them override required ones.
		foreach ( $headers as $k => $v ) {
			$k = strtolower( sanitize_text_field( (string) $k ) );
			if ( '' === $k ) {
				continue;
			}
			if ( isset( $base_headers[ $k ] ) ) {
				continue;
			}
			$base_headers[ $k ] = is_array( $v ) ? implode( ',', array_map( 'strval', $v ) ) : sanitize_text_field( (string) $v );
		}

		ksort( $base_headers );

		$canonical_headers = '';
		$signed_headers    = array();
		foreach ( $base_headers as $k => $v ) {
			$v = preg_replace( '/\\s+/', ' ', trim( (string) $v ) );
			$canonical_headers .= $k . ':' . $v . "\n";
			$signed_headers[] = $k;
		}
		$signed_headers_str = implode( ';', $signed_headers );

		$canonical_request = $method . "\n" . $canon_uri . "\n" . $canon_qs . "\n" . $canonical_headers . "\n" . $signed_headers_str . "\n" . $payload_hash;
		$string_to_sign    = "AWS4-HMAC-SHA256\n{$amz_date}\n{$scope}\n" . hash( 'sha256', $canonical_request );
		$signing_key       = $this->get_signing_key( $secret_key, $date, $region, 's3' );
		$signature         = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$auth = 'AWS4-HMAC-SHA256 Credential=' . $access_key_id . '/' . $scope . ', SignedHeaders=' . $signed_headers_str . ', Signature=' . $signature;

		$request_headers = array();
		foreach ( $base_headers as $k => $v ) {
			$request_headers[ $k ] = (string) $v;
		}
		$request_headers['Authorization'] = $auth;

		$args = array(
			'method'      => $method,
			'timeout'     => 60,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $request_headers,
			'body'        => $body,
		);

		$response = wp_remote_request( $url, $args );
		return $response;
	}

	/**
	 * Read a file chunk.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path File path.
	 * @param int    $offset    Byte offset.
	 * @param int    $length    Bytes to read.
	 * @return string|WP_Error
	 */
	private function read_file_chunk( $file_path, $offset, $length ) {
		$file_path = (string) $file_path;
		$offset    = max( 0, (int) $offset );
		$length    = max( 1, (int) $length );

		$fh = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			return new WP_Error( 'asenha_s3_read_failed', __( 'Failed to read local file chunk.', 'admin-site-enhancements' ) );
		}

		if ( 0 !== $offset ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
			$ok = @fseek( $fh, $offset );
			if ( 0 !== $ok ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'asenha_s3_read_failed', __( 'Failed to seek in local file.', 'admin-site-enhancements' ) );
			}
		}

		$data = (string) fread( $fh, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( '' === $data ) {
			return new WP_Error( 'asenha_s3_read_failed', __( 'Failed to read local file chunk.', 'admin-site-enhancements' ) );
		}

		return $data;
	}

	/**
	 * Build a WP_Error with HTTP diagnostics (non-secret).
	 *
	 * @since 8.7.0
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $http    HTTP status code.
	 * @param string $body    Response body.
	 * @return WP_Error
	 */
	private function build_http_error( $code, $message, $http, $body ) {
		$http = (int) $http;
		$body = (string) $body;

		// Best-effort: parse AWS XML error response and surface Code/Message.
		$aws_code    = '';
		$aws_message = '';
		$request_id  = '';
		if ( '' !== $body && false !== strpos( $body, '<' ) ) {
			$aws_code    = $this->extract_xml_tag_value( $body, 'Code' );
			$aws_message = $this->extract_xml_tag_value( $body, 'Message' );
			$request_id  = $this->extract_xml_tag_value( $body, 'RequestId' );
		}

		/* translators: %d: HTTP status code */
		$msg = $message . ' ' . sprintf( __( '(HTTP %d)', 'admin-site-enhancements' ), $http );
		if ( '' !== $aws_code ) {
			$msg .= ' ' . sanitize_text_field( $aws_code );
		}
		if ( '' !== $aws_message ) {
			$msg .= ': ' . sanitize_text_field( $aws_message );
		}

		return new WP_Error(
			$code,
			$msg,
			array(
				'http' => $http,
				'aws_code' => sanitize_text_field( (string) $aws_code ),
				'aws_message' => sanitize_text_field( (string) $aws_message ),
				'request_id' => sanitize_text_field( (string) $request_id ),
				'body' => substr( $body, 0, 2000 ),
			)
		);
	}

	/**
	 * Extract an XML tag value (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $xml XML string.
	 * @param string $tag Tag name.
	 * @return string
	 */
	private function extract_xml_tag_value( $xml, $tag ) {
		$xml = (string) $xml;
		$tag = preg_replace( '/[^A-Za-z0-9:_-]/', '', (string) $tag );
		if ( '' === $xml || '' === $tag ) {
			return '';
		}
		if ( preg_match( '#<' . preg_quote( $tag, '#' ) . '>([^<]+)</' . preg_quote( $tag, '#' ) . '>#', $xml, $m ) ) {
			return (string) $m[1];
		}
		return '';
	}

	/**
	 * Get signing key for SigV4.
	 *
	 * @since 8.7.0
	 *
	 * @param string $secret  Secret access key.
	 * @param string $date    YYYYMMDD.
	 * @param string $region  Region.
	 * @param string $service Service name.
	 * @return string Binary signing key.
	 */
	private function get_signing_key( $secret, $date, $region, $service ) {
		$k_date    = hash_hmac( 'sha256', (string) $date, 'AWS4' . (string) $secret, true );
		$k_region  = hash_hmac( 'sha256', (string) $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', (string) $service, $k_region, true );
		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}

	/**
	 * Build canonical URI.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Request path.
	 * @return string
	 */
	private function build_canonical_uri( $path ) {
		$path = (string) $path;
		if ( '' === $path ) {
			$path = '/';
		}
		// Path should already be percent-encoded properly. Ensure it begins with /.
		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}
		return $path;
	}

	/**
	 * Build canonical query string from raw URL query.
	 *
	 * @since 8.7.0
	 *
	 * @param string $raw_query Raw query string.
	 * @return string
	 */
	private function build_canonical_query_string_from_raw( $raw_query ) {
		$raw_query = (string) $raw_query;
		if ( '' === $raw_query ) {
			return '';
		}

		$params = array();
		$pairs  = explode( '&', $raw_query );
		foreach ( $pairs as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$kv = explode( '=', $pair, 2 );
			$k  = isset( $kv[0] ) ? (string) $kv[0] : '';
			$v  = isset( $kv[1] ) ? (string) $kv[1] : '';
			$k  = rawurldecode( $k );
			$v  = rawurldecode( $v );
			$params[ $k ] = $v;
		}

		return $this->build_canonical_query_string( $params );
	}

	/**
	 * Build canonical query string from an associative array.
	 *
	 * @since 8.7.0
	 *
	 * @param array $params Query parameters.
	 * @return string
	 */
	private function build_canonical_query_string( $params ) {
		$params = is_array( $params ) ? $params : array();
		$items  = array();
		foreach ( $params as $k => $v ) {
			$k = (string) $k;
			$v = is_string( $v ) ? $v : ( is_numeric( $v ) ? (string) $v : '' );
			$items[] = array( $k, $v );
		}

		usort(
			$items,
			function( $a, $b ) {
				return strcmp( (string) $a[0], (string) $b[0] );
			}
		);

		$out = array();
		foreach ( $items as $pair ) {
			$out[] = $this->aws_encode( (string) $pair[0] ) . '=' . $this->aws_encode( (string) $pair[1] );
		}

		return implode( '&', $out );
	}

	/**
	 * Build query string for actual URL (RFC3986).
	 *
	 * @since 8.7.0
	 *
	 * @param array $params Query parameters.
	 * @return string
	 */
	private function build_query_string( $params ) {
		$params = is_array( $params ) ? $params : array();
		$out    = array();

		foreach ( $params as $k => $v ) {
			$k = (string) $k;
			$v = is_string( $v ) ? $v : ( is_numeric( $v ) ? (string) $v : '' );
			$out[] = $this->aws_encode( $k ) . '=' . $this->aws_encode( $v );
		}

		return implode( '&', $out );
	}

	/**
	 * Encode an S3 path safely (preserving slashes).
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Path beginning with /.
	 * @return string
	 */
	private function encode_uri_path( $path ) {
		$path = (string) $path;
		$enc  = rawurlencode( $path );
		$enc  = str_replace( '%2F', '/', $enc );
		$enc  = str_replace( '%7E', '~', $enc );
		return $enc;
	}

	/**
	 * AWS SigV4 encoding (RFC3986, keep ~ unencoded).
	 *
	 * @since 8.7.0
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function aws_encode( $value ) {
		$enc = rawurlencode( (string) $value );
		return str_replace( '%7E', '~', $enc );
	}

	/**
	 * Sanitize bucket name.
	 *
	 * @since 8.7.0
	 *
	 * @param string $bucket Bucket.
	 * @return string
	 */
	private function sanitize_bucket( $bucket ) {
		$bucket = strtolower( sanitize_text_field( (string) $bucket ) );
		$bucket = trim( $bucket );

		// Loose validation: keep common S3 bucket charset.
		if ( '' === $bucket || 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket ) ) {
			return '';
		}
		return $bucket;
	}

	/**
	 * Sanitize region.
	 *
	 * @since 8.7.0
	 *
	 * @param string $region Region.
	 * @return string
	 */
	private function sanitize_region( $region ) {
		$region = strtolower( sanitize_text_field( (string) $region ) );
		$region = trim( $region );
		if ( '' === $region ) {
			$region = 'us-east-1';
		}
		if ( 'auto' === $region ) {
			return 'auto';
		}
		if ( 1 !== preg_match( '/^[a-z0-9-]+$/', $region ) ) {
			return 'us-east-1';
		}
		return $region;
	}

	/**
	 * Sanitize object key.
	 *
	 * @since 8.7.0
	 *
	 * @param string $key Object key.
	 * @return string
	 */
	private function sanitize_object_key( $key ) {
		$key = sanitize_text_field( (string) $key );
		$key = str_replace( "\0", '', $key );
		$key = ltrim( $key, '/' );
		$key = preg_replace( '#/+#', '/', $key );
		$key = trim( $key );

		if ( '' === $key ) {
			return '';
		}
		if ( preg_match( '#(^|/)\\.\\.(?:/|$)#', $key ) ) {
			return '';
		}

		return $key;
	}
}

