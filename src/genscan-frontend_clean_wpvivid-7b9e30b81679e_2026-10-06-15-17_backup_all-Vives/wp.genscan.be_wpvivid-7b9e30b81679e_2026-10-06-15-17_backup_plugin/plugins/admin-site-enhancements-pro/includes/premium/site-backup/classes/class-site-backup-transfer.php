<?php
/**
 * Site Backup Transfer Orchestration Class
 *
 * Handles direct site-to-site transfer operations including
 * transfer key generation, validation, and transfer orchestration.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Transfer
 */
class ASENHA_Site_Backup_Transfer {

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Logger instance
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

	/**
	 * Default transfer key expiry time in seconds (1 hour)
	 *
	 * @var int
	 */
	private $default_expiry = 3600;

	/**
	 * Default chunk size for transfer (1MB)
	 *
	 * @var int
	 */
	private $chunk_size = 1048576;

	/**
	 * Cached public progress file relative path
	 *
	 * Used to ensure public progress JSON keeps updating even if session reads fail.
	 *
	 * @since 8.7.0
	 * @var string
	 */
	private $cached_public_progress_relpath = '';
	
	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
		$this->logger = new ASENHA_Site_Backup_Logger();
		$this->chunk_size = (int) asenha_site_backup_get_high_compatibility_value( 'transfer_chunk_size', $this->chunk_size );
	}

	/**
	 * Generate a secure transfer key
	 *
	 * Creates a cryptographically secure, time-limited token for
	 * initiating a transfer from this site.
	 *
	 * @param array $options Optional. Transfer options.
	 *                       - expiry: Expiry time in seconds (default: 3600).
	 *                       - components: Components to transfer.
	 * @return array|WP_Error Transfer key data or WP_Error on failure.
	 */
	public function generate_transfer_key( $options = array() ) {
		// Ensure HTTPS for security
		if ( ! is_ssl() && ! $this->helper->is_localhost() ) {
			return new WP_Error(
				'https_required',
				__( 'HTTPS is required for direct transfers. Please ensure your site uses HTTPS.', 'admin-site-enhancements' )
			);
		}

		// Generate unique package ID
		$package_id = wp_generate_uuid4();

		// Generate secure token
		$token = wp_generate_password( 32, false, false );

		// Set expiry time
		$expiry = isset( $options['expiry'] ) ? (int) $options['expiry'] : $this->default_expiry;
		$expires_at = time() + $expiry;

		// Components to transfer
		$components = isset( $options['components'] ) ? $options['components'] : array( 'all' );

		// Optional template settings (for transfer package creation on source site).
		$template_id = isset( $options['template_id'] ) ? sanitize_text_field( (string) $options['template_id'] ) : '';
		$template_pattern = isset( $options['template_pattern'] ) ? sanitize_text_field( (string) $options['template_pattern'] ) : 'exclude';
		if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
			$template_pattern = 'exclude';
		}

		$included_tables = array();
		if ( isset( $options['included_tables'] ) && is_array( $options['included_tables'] ) ) {
			$included_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $options['included_tables'] ) ) );
		}
		$included_wp_content_paths = array();
		if ( isset( $options['included_wp_content_paths'] ) && is_array( $options['included_wp_content_paths'] ) ) {
			$included_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $options['included_wp_content_paths'] ) ) );
		}

		$excluded_tables = array();
		if ( isset( $options['excluded_tables'] ) && is_array( $options['excluded_tables'] ) ) {
			$excluded_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $options['excluded_tables'] ) ) );
		}
		$excluded_wp_content_paths = array();
		if ( isset( $options['excluded_wp_content_paths'] ) && is_array( $options['excluded_wp_content_paths'] ) ) {
			$excluded_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $options['excluded_wp_content_paths'] ) ) );
		}
		$db_is_complete = isset( $options['db_is_complete'] ) ? (bool) $options['db_is_complete'] : true;
		if ( ! empty( $excluded_tables ) ) {
			$db_is_complete = false;
		}
		if ( 'include' === $template_pattern && ! empty( $included_tables ) && ! array_key_exists( 'db_is_complete', (array) $options ) ) {
			// Best-effort safety: include-only with a non-empty allowlist implies a partial DB backup unless explicitly marked complete.
			$db_is_complete = false;
		}

		// Optional multipart settings (for transfer package creation on source site).
		$multipart_enabled    = ! empty( $options['multipart_enabled'] );
		$multipart_part_bytes = isset( $options['multipart_part_bytes'] ) ? (int) $options['multipart_part_bytes'] : 0;
		$archive_encryption_enabled = ! empty( $options['archive_encryption_enabled'] );
		$archive_passphrase = isset( $options['archive_passphrase'] ) ? (string) $options['archive_passphrase'] : '';

		// Validate multipart settings (opt-in only).
		$allowed_part_sizes = array(
			10 * 1024 * 1024,
			100 * 1024 * 1024,
			256 * 1024 * 1024,
			512 * 1024 * 1024,
		);
		if ( $multipart_enabled && ! in_array( $multipart_part_bytes, $allowed_part_sizes, true ) ) {
			$multipart_part_bytes = 256 * 1024 * 1024;
		}
		if ( ! $multipart_enabled ) {
			$multipart_part_bytes = 0;
		}

		if ( $archive_encryption_enabled ) {
			if ( '' === $archive_passphrase ) {
				return new WP_Error( 'archive_passphrase_required', __( 'Archive passphrase is required when transfer package encryption is enabled.', 'admin-site-enhancements' ) );
			}
			if ( ! class_exists( 'ZipArchive' ) || ! defined( 'ZipArchive::EM_AES_256' ) || ! method_exists( 'ZipArchive', 'setEncryptionName' ) || ! method_exists( 'ZipArchive', 'setPassword' ) ) {
				return new WP_Error( 'zip_encryption_not_supported', __( 'Archive encryption is not supported on this server.', 'admin-site-enhancements' ) );
			}
		}

		// Build transfer key data
		$key_data = array(
			'site_url'   => get_site_url(),
			'home_url'   => get_home_url(),
			'token'      => $token,
			'expires_at' => $expires_at,
			'package_id' => $package_id,
			'components' => $components,
			'template_id' => $template_id,
			// These are advisory fields used by the source package creator.
			'multipart_enabled'    => $multipart_enabled,
			'multipart_part_bytes' => $multipart_part_bytes,
			'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
			'archive_encryption_algo' => $archive_encryption_enabled ? 'aes-256' : '',
			'archive_passphrase_required' => (bool) $archive_encryption_enabled,
			'version'    => ASENHA_SITE_BACKUP_VERSION,
		);

		// Generate signature using site's AUTH_KEY
		$signature_data = $key_data['site_url'] . '|' . $key_data['token'] . '|' . $key_data['expires_at'] . '|' . $key_data['package_id'];
		$key_data['signature'] = hash_hmac( 'sha256', $signature_data, wp_salt( 'auth' ) );

		// Store transfer session
		$session_data = array(
			'package_id'   => $package_id,
			'token'        => $token,
			'expires_at'   => $expires_at,
			'components'   => $components,
			'template_id'  => $template_id,
			'template_pattern' => $template_pattern,
			'included_tables' => $included_tables,
			'included_wp_content_paths' => $included_wp_content_paths,
			'excluded_tables' => $excluded_tables,
			'excluded_wp_content_paths' => $excluded_wp_content_paths,
			'db_is_complete' => (bool) $db_is_complete,
			'multipart_enabled'    => $multipart_enabled,
			'multipart_part_bytes' => $multipart_part_bytes,
			'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
			'archive_encryption_algo' => $archive_encryption_enabled ? 'aes-256' : '',
			'archive_passphrase_required' => (bool) $archive_encryption_enabled,
			'status'       => 'pending',
			'created_at'   => time(),
			'chunks_sent'  => 0,
			'total_chunks' => 0,
		);

		set_transient( 'asenha_transfer_session_' . $package_id, $session_data, $expiry + 300 );

		// Also persist send session to file for hosts with unreliable object cache persistence.
		$backup_dir = $this->helper->get_backup_directory();
		$this->save_send_session_file( $package_id, $session_data, $backup_dir );
		if ( $archive_encryption_enabled ) {
			$saved_secret = $this->helper->save_operation_secret( $package_id, $archive_passphrase, $backup_dir );
			if ( ! $saved_secret ) {
				delete_transient( 'asenha_transfer_session_' . $package_id );
				$this->delete_send_session_file( $package_id );
				return new WP_Error( 'archive_passphrase_store_failed', __( 'Failed to securely store transfer package passphrase.', 'admin-site-enhancements' ) );
			}
		}

		// Encode key for easy sharing
		$encoded_key = base64_encode( wp_json_encode( $key_data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		// Log transfer key generation
		$this->logger->log( 'migration', 'info', __( 'Transfer key generated', 'admin-site-enhancements' ), array(
			'package_id' => $package_id,
			'expires_at' => $expires_at,
		) );

		return array(
			'transfer_key' => $encoded_key,
			'package_id'   => $package_id,
			'expires_at'   => $expires_at,
			'expiry_human' => human_time_diff( time(), $expires_at ),
		);
	}

	/**
	 * Validate a transfer key
	 *
	 * @param string $encoded_key Base64-encoded transfer key.
	 * @return array|WP_Error Decoded key data or WP_Error on failure.
	 */
	public function validate_transfer_key( $encoded_key ) {
		// Decode the key
		$decoded = base64_decode( $encoded_key, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $decoded ) {
			return new WP_Error( 'invalid_key', __( 'Invalid transfer key format.', 'admin-site-enhancements' ) );
		}

		$key_data = json_decode( $decoded, true );

		if ( null === $key_data || ! is_array( $key_data ) ) {
			return new WP_Error( 'invalid_key', __( 'Invalid transfer key format.', 'admin-site-enhancements' ) );
		}

		// Validate required fields
		$required_fields = array( 'site_url', 'token', 'expires_at', 'package_id', 'signature' );
		foreach ( $required_fields as $field ) {
			if ( ! isset( $key_data[ $field ] ) ) {
				return new WP_Error( 'missing_field', sprintf(
					/* translators: %s: field name */
					__( 'Invalid transfer key: missing %s.', 'admin-site-enhancements' ),
					$field
				) );
			}
		}

		// Check expiry
		if ( $key_data['expires_at'] < time() ) {
			return new WP_Error( 'key_expired', __( 'Transfer key has expired.', 'admin-site-enhancements' ) );
		}

		// Validate site URL is HTTPS (unless localhost)
		$parsed_url = wp_parse_url( $key_data['site_url'] );
		if ( isset( $parsed_url['host'] ) && ! $this->is_localhost_host( $parsed_url['host'] ) ) {
			if ( ! isset( $parsed_url['scheme'] ) || 'https' !== $parsed_url['scheme'] ) {
				return new WP_Error( 'https_required', __( 'Source site must use HTTPS.', 'admin-site-enhancements' ) );
			}
		}

		return $key_data;
	}

	/**
	 * Initiate a transfer to receive from source site
	 *
	 * @param string $encoded_key Base64-encoded transfer key.
	 * @return array|WP_Error Transfer session data or WP_Error on failure.
	 */
	public function initiate_receive( $encoded_key ) {
		// Validate the key
		$key_data = $this->validate_transfer_key( $encoded_key );

		if ( is_wp_error( $key_data ) ) {
			return $key_data;
		}

		// Generate transfer ID for this receive session
		$transfer_id = wp_generate_uuid4();

		// Generate public progress token for static JSON polling fallback.
		$public_progress_token   = bin2hex( random_bytes( 8 ) );
		$public_progress_relpath = 'asenha-restore-progress/transfer_progress_' . $transfer_id . '_' . $public_progress_token . '.json';
		$public_progress_url     = $this->helper->wp_content_relpath_to_url( $public_progress_relpath );

		// Store receive session
		$session_data = array(
			'transfer_id'            => $transfer_id,
			'source_url'             => $key_data['site_url'],
			'package_id'             => $key_data['package_id'],
			'token'                  => $key_data['token'],
			'signature'              => $key_data['signature'],
			'components'             => isset( $key_data['components'] ) ? $key_data['components'] : array( 'all' ),
			'status'                 => 'connecting',
			'started_at'             => time(),
			'last_update'            => time(),
			'chunks_received'        => 0,
			'total_chunks'           => 0,
			'bytes_received'         => 0,
			'total_bytes'            => 0,
			'chunk_size'             => (int) $this->get_chunk_size(),
			'archive_encryption_enabled' => ! empty( $key_data['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $key_data['archive_encryption_algo'] ) ? sanitize_key( (string) $key_data['archive_encryption_algo'] ) : '',
			'archive_passphrase_required' => ! empty( $key_data['archive_passphrase_required'] ),
			'public_progress_relpath' => $public_progress_relpath,
			'public_progress_url'    => $public_progress_url,
		);

		set_transient( 'asenha_transfer_receive_' . $transfer_id, $session_data, HOUR_IN_SECONDS );

		// Also save to file for persistence through database import.
		$backup_dir = $this->helper->get_backup_directory();
		$this->save_transfer_session_file( $transfer_id, $session_data, $backup_dir );

		// Write initial public progress JSON file.
		$public_payload = array(
			'id'           => $transfer_id,
			'status'       => 'connecting',
			'progress'     => 0,
			'current_step' => 'connecting',
			'last_update'  => time(),
			'sub_progress' => array(
				'label' => 'starting',
			),
		);
		$this->helper->write_public_restore_progress_file( $public_progress_relpath, $public_payload );

		return array(
			'transfer_id'         => $transfer_id,
			'source_url'          => $key_data['site_url'],
			'package_id'          => $key_data['package_id'],
			'public_progress_url' => $public_progress_url,
		);
	}

	/**
	 * Connect to source site and get package info
	 *
	 * Makes initial request to source site. If package is being prepared,
	 * returns immediately with 'creating' status - polling happens in async handler.
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param bool   $poll_if_preparing Whether to poll if package is preparing (used by async handler).
	 * @return array|WP_Error Package info or WP_Error on failure.
	 */
	public function connect_to_source( $transfer_id, $poll_if_preparing = false ) {
		$session = get_transient( 'asenha_transfer_receive_' . $transfer_id );

		if ( false === $session ) {
			return new WP_Error( 'session_not_found', __( 'Transfer session not found.', 'admin-site-enhancements' ) );
		}

		// Build the API URL
		$api_url = trailingslashit( $session['source_url'] ) . 'wp-json/asenha/v1/transfer/package-info';

		// Log the connection attempt
		$this->logger->log( 'migration', 'info', sprintf(
			/* translators: %s: API URL */
			__( 'Connecting to source site API: %s', 'admin-site-enhancements' ),
			$api_url
		), array(
			'transfer_id' => $transfer_id,
			'package_id'  => $session['package_id'],
		) );

		// Initial request to trigger package creation (short timeout - it should return quickly)
		$response = wp_remote_post( $api_url, array(
			'timeout'   => 30,
			'sslverify' => ! $this->helper->is_localhost(),
			'body'      => array(
				'package_id' => $session['package_id'],
				'token'      => $session['token'],
				'signature'  => $session['signature'],
				'target_url' => get_site_url(),
			),
		) );

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			$this->logger->log( 'migration', 'failed', sprintf(
				/* translators: %s: error message */
				__( 'REST API request failed: %s', 'admin-site-enhancements' ),
				$error_message
			), array(
				'transfer_id' => $transfer_id,
				'api_url'     => $api_url,
			) );
			$this->update_receive_session( $transfer_id, array( 'status' => 'failed', 'error' => $error_message ) );
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$body          = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $response_code ) {
			$error_message = isset( $body['message'] ) ? $body['message'] : __( 'Failed to connect to source site.', 'admin-site-enhancements' );
			$this->logger->log( 'migration', 'failed', sprintf(
				/* translators: %1$d: HTTP code, %2$s: error message */
				__( 'Source site returned HTTP %1$d: %2$s', 'admin-site-enhancements' ),
				$response_code,
				$error_message
			), array(
				'transfer_id'   => $transfer_id,
				'response_code' => $response_code,
			) );
			$this->update_receive_session( $transfer_id, array( 'status' => 'failed', 'error' => $error_message ) );
			return new WP_Error( 'connection_failed', $error_message );
		}

		// Check if package is still being prepared (async creation)
		if ( isset( $body['status'] ) && 'preparing' === $body['status'] ) {
			$this->logger->log( 'migration', 'info', __( 'Source site is preparing package, polling for status', 'admin-site-enhancements' ), array(
				'transfer_id' => $transfer_id,
			) );

			// Update session to show creating status
			$this->update_receive_session( $transfer_id, array(
				'status'       => 'creating',
				'current_step' => 'creating',
			) );

			// If called from initial AJAX (not async handler), return immediately
			// The async handler will do the polling
			if ( ! $poll_if_preparing ) {
				// Return a special response indicating polling is needed
				return array(
					'status'           => 'creating',
					'needs_polling'    => true,
					'total_chunks'     => 0,
					'total_bytes'      => 0,
				);
			}

			// Poll for package status until ready (only when called from async handler)
			$body = $this->poll_package_status( $transfer_id, $session );

			if ( is_wp_error( $body ) ) {
				return $body;
			}
		}

		// Validate response structure (for ready package)
		if ( ! is_array( $body ) || ! isset( $body['total_chunks'] ) ) {
			$error_message = __( 'Invalid response from source site.', 'admin-site-enhancements' );
			$this->logger->log( 'migration', 'failed', $error_message, array(
				'transfer_id' => $transfer_id,
			) );
			$this->update_receive_session( $transfer_id, array( 'status' => 'failed', 'error' => $error_message ) );
			return new WP_Error( 'invalid_response', $error_message );
		}

		// Log successful connection
		$this->logger->log( 'migration', 'info', __( 'Successfully connected to source site', 'admin-site-enhancements' ), array(
			'transfer_id'  => $transfer_id,
			'total_chunks' => $body['total_chunks'],
			'total_bytes'  => isset( $body['total_bytes'] ) ? $body['total_bytes'] : 0,
		) );

		$session_chunk_size = isset( $body['chunk_size'] ) ? (int) $body['chunk_size'] : 0;
		if ( $session_chunk_size <= 0 && isset( $session['chunk_size'] ) ) {
			$session_chunk_size = (int) $session['chunk_size'];
		}
		if ( $session_chunk_size <= 0 ) {
			$session_chunk_size = (int) $this->get_chunk_size();
		}
		$session_chunk_size = max( 1, $session_chunk_size );

		// Update session with package info
		$this->update_receive_session( $transfer_id, array(
			'status'       => 'connected',
			'total_chunks' => isset( $body['total_chunks'] ) ? $body['total_chunks'] : 0,
			'total_bytes'  => isset( $body['total_bytes'] ) ? $body['total_bytes'] : 0,
			'chunk_size'   => $session_chunk_size,
			'package_info' => $body,
		) );

		return $body;
	}

	/**
	 * Poll source site for package status until ready
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param array  $session     Session data.
	 * @return array|WP_Error Package info or WP_Error on failure.
	 */
	private function poll_package_status( $transfer_id, $session ) {
		$status_url = trailingslashit( $session['source_url'] ) . 'wp-json/asenha/v1/transfer/package-status';
		$max_wait_time = 1800; // Maximum 30 minutes to wait for package creation
		$poll_interval = 5;    // Poll every 5 seconds
		$start_time = time();

		while ( ( time() - $start_time ) < $max_wait_time ) {
			// Wait before polling
			sleep( $poll_interval );

			$response = wp_remote_post( $status_url, array(
				'timeout'   => 30,
				'sslverify' => ! $this->helper->is_localhost(),
				'body'      => array(
					'package_id' => $session['package_id'],
					'token'      => $session['token'],
					'signature'  => $session['signature'],
				),
			) );

			if ( is_wp_error( $response ) ) {
				// Network error - continue polling
				continue;
			}

			$response_code = wp_remote_retrieve_response_code( $response );
			$body          = json_decode( wp_remote_retrieve_body( $response ), true );

			// Check for error response
			if ( 200 !== $response_code ) {
				$error_message = isset( $body['message'] ) ? $body['message'] : __( 'Package creation failed on source site.', 'admin-site-enhancements' );

				$this->logger->log( 'migration', 'failed', $error_message, array(
					'transfer_id' => $transfer_id,
				) );
				$this->update_receive_session( $transfer_id, array( 'status' => 'failed', 'error' => $error_message ) );
				return new WP_Error( 'package_creation_failed', $error_message );
			}

			// Check status
			$status = isset( $body['status'] ) ? $body['status'] : '';

			if ( 'ready' === $status ) {
				// Package is ready!
				return $body;
			}

			if ( 'failed' === $status ) {
				$error_message = isset( $body['message'] ) ? $body['message'] : __( 'Package creation failed on source site.', 'admin-site-enhancements' );
				$this->logger->log( 'migration', 'failed', $error_message, array(
					'transfer_id' => $transfer_id,
				) );
				$this->update_receive_session( $transfer_id, array( 'status' => 'failed', 'error' => $error_message ) );
				return new WP_Error( 'package_creation_failed', $error_message );
			}

			// Update progress in session (including sub_progress for archive size display)
			$progress = isset( $body['progress'] ) ? $body['progress'] : 0;
			$session_update = array(
				'creating_progress' => $progress,
				'current_step'      => 'creating',
			);
			// Include sub_progress if available (for archive creation progress display)
			if ( isset( $body['sub_progress'] ) ) {
				$session_update['creating_sub_progress'] = $body['sub_progress'];
			}
			$this->update_receive_session( $transfer_id, $session_update );
		}

		// Timeout waiting for package
		$error_message = __( 'Timeout waiting for package creation on source site.', 'admin-site-enhancements' );

		$this->logger->log( 'migration', 'failed', $error_message, array(
			'transfer_id' => $transfer_id,
		) );
		$this->update_receive_session( $transfer_id, array( 'status' => 'failed', 'error' => $error_message ) );
		return new WP_Error( 'package_creation_timeout', $error_message );
	}

	/**
	 * Download a chunk from source site
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param int    $chunk_id    Chunk ID to download.
	 * @return array|WP_Error Chunk data or WP_Error on failure.
	 * @deprecated Use download_chunk_direct() instead for better performance.
	 */
	public function download_chunk( $transfer_id, $chunk_id ) {
		$session = get_transient( 'asenha_transfer_receive_' . $transfer_id );

		if ( false === $session ) {
			return new WP_Error( 'session_not_found', __( 'Transfer session not found.', 'admin-site-enhancements' ) );
		}

		$connection_info = array(
			'source_url'  => $session['source_url'],
			'package_id'  => $session['package_id'],
			'token'       => $session['token'],
			'signature'   => $session['signature'],
		);

		$result = $this->download_chunk_direct( $connection_info, $chunk_id );

		if ( ! is_wp_error( $result ) ) {
			// Update session progress
			$this->update_receive_session( $transfer_id, array(
				'chunks_received' => ( $session['chunks_received'] ?? 0 ) + 1,
				'bytes_received'  => ( $session['bytes_received'] ?? 0 ) + $result['size'],
			) );
		}

		return $result;
	}

	/**
	 * Download a chunk from source site using direct connection info
	 *
	 * This method avoids reading transients during the download loop,
	 * which improves reliability and performance for large transfers.
	 *
	 * @param array $connection_info Connection info with source_url, package_id, token, signature.
	 * @param int   $chunk_id        Chunk ID to download.
	 * @return array|WP_Error Chunk data or WP_Error on failure.
	 */
	public function download_chunk_direct( $connection_info, $chunk_id ) {
		// Build the API URL
		$api_url = trailingslashit( $connection_info['source_url'] ) . 'wp-json/asenha/v1/transfer/chunk/' . $chunk_id;

		// Make request to source site with retry logic
		$max_retries = 3;
		$retry_count = 0;
		$response    = null;

		while ( $retry_count < $max_retries ) {
			$response = wp_remote_post( $api_url, array(
				'timeout'   => 120, // Increased timeout for reliability
				'sslverify' => ! $this->helper->is_localhost(),
				'body'      => array(
					'package_id' => $connection_info['package_id'],
					'token'      => $connection_info['token'],
					'signature'  => $connection_info['signature'],
				),
			) );

			if ( ! is_wp_error( $response ) ) {
				break;
			}

			$retry_count++;
			if ( $retry_count < $max_retries ) {
				sleep( 2 ); // Wait 2 seconds before retry
			}
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$body_raw = wp_remote_retrieve_body( $response );
		$body = json_decode( $body_raw, true );

		if ( 200 !== $response_code ) {
			$error_message = isset( $body['message'] ) ? $body['message'] : __( 'Failed to download chunk.', 'admin-site-enhancements' );
			return new WP_Error( 'download_failed', $error_message );
		}

		// Validate response format
		if ( ! isset( $body['data'] ) || ! isset( $body['checksum'] ) ) {
			return new WP_Error( 'invalid_response', __( 'Invalid chunk response format.', 'admin-site-enhancements' ) );
		}

		// Extract data and checksum, then free the body array immediately
		$encoded_data = $body['data'];
		$checksum     = $body['checksum'];

		// Free up memory from parsed JSON body and raw response
		unset( $body, $body_raw, $response );

		// Decode the chunk data (strict mode).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$chunk_data = base64_decode( $encoded_data, true );

		// Free up encoded data immediately after decoding
		unset( $encoded_data );

		if ( false === $chunk_data ) {
			return new WP_Error( 'invalid_chunk_encoding', __( 'Failed to decode chunk payload.', 'admin-site-enhancements' ) );
		}

		// Verify checksum against decoded data
		if ( md5( $chunk_data ) !== $checksum ) {
			return new WP_Error( 'checksum_failed', __( 'Chunk checksum verification failed.', 'admin-site-enhancements' ) );
		}

		$chunk_size = strlen( $chunk_data );

		return array(
			'chunk_id' => $chunk_id,
			'data'     => $chunk_data,
			'size'     => $chunk_size,
		);
	}

	/**
	 * Update receive session data
	 *
	 * Updates both transient and file-based session storage for reliability
	 * during database import when transients become unavailable.
	 *
	 * @since 8.7.0
	 * Added file-based persistence and public JSON mirroring.
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param array  $data        Data to merge into the session.
	 */
	public function update_receive_session( $transfer_id, $data ) {
		$transient_key = 'asenha_transfer_receive_' . $transfer_id;

		// Always add last_update timestamp.
		$data['last_update'] = time();

		// Try transient first.
		$session = get_transient( $transient_key );

		// Fallback to file-based session if transient not found.
		if ( false === $session ) {
			$session = $this->get_transfer_session_file( $transfer_id );
		}

		if ( false !== $session ) {
			// Cache public_progress_relpath for resilience.
			if ( ! empty( $session['public_progress_relpath'] ) && empty( $this->cached_public_progress_relpath ) ) {
				$this->cached_public_progress_relpath = $session['public_progress_relpath'];
			}

			$allow_progress_reset = ! empty( $data['allow_progress_reset'] );
			unset( $data['allow_progress_reset'] );

			// Preserve monotonic progress when overlapping/stale workers report older counters.
			if ( ! $allow_progress_reset && isset( $session['chunks_received'] ) && isset( $data['chunks_received'] ) ) {
				$data['chunks_received'] = max( (int) $session['chunks_received'], (int) $data['chunks_received'] );
			}
			if ( ! $allow_progress_reset && isset( $session['bytes_received'] ) && isset( $data['bytes_received'] ) ) {
				$data['bytes_received'] = max( (int) $session['bytes_received'], (int) $data['bytes_received'] );
			}

			$session = array_merge( $session, $data );

			// Update transient (may fail during DB import, that's OK).
			set_transient( $transient_key, $session, HOUR_IN_SECONDS );

			// Also update file-based session for persistence.
			$backup_dir = isset( $session['backup_dir'] ) ? $session['backup_dir'] : $this->helper->get_backup_directory();
			$this->save_transfer_session_file( $transfer_id, $session, $backup_dir );

			// Mirror progress to public JSON file for static polling fallback.
			$public_relpath = ! empty( $session['public_progress_relpath'] )
				? $session['public_progress_relpath']
				: $this->cached_public_progress_relpath;

			if ( ! empty( $public_relpath ) ) {
				$public_payload = array(
					'id'           => $transfer_id,
					'status'       => isset( $session['status'] ) ? $session['status'] : 'unknown',
					'progress'     => isset( $session['progress'] ) ? (int) $session['progress'] : 0,
					'current_step' => isset( $session['current_step'] ) ? $session['current_step'] : 'unknown',
					'last_update'  => time(),
				);

				// Add sub_progress for static polling fallback.
				// - During the "creating" phase, we mirror `creating_sub_progress` (source package-status payload),
				//   because the receive session stores rich archive/DB export progress there (not in `sub_progress`).
				// - During migration import (database/files/etc.), we continue mirroring `sub_progress`.
				$is_creating = (
					( isset( $session['current_step'] ) && 'creating' === (string) $session['current_step'] )
					|| ( isset( $session['status'] ) && 'creating' === (string) $session['status'] )
				);

				$sub_progress_source = null;
				if ( $is_creating && isset( $session['creating_sub_progress'] ) && is_array( $session['creating_sub_progress'] ) ) {
					$sub_progress_source = $session['creating_sub_progress'];
				} elseif ( isset( $session['sub_progress'] ) && is_array( $session['sub_progress'] ) ) {
					$sub_progress_source = $session['sub_progress'];
				}

				if ( is_array( $sub_progress_source ) ) {
					$public_sub = array();
					if ( isset( $sub_progress_source['label'] ) ) {
						$public_sub['label'] = sanitize_text_field( (string) $sub_progress_source['label'] );
					}
					if ( isset( $sub_progress_source['current'] ) ) {
						$public_sub['current'] = (int) $sub_progress_source['current'];
					}
					if ( isset( $sub_progress_source['total'] ) ) {
						$public_sub['total'] = (int) $sub_progress_source['total'];
					}

					// Creating-phase fields (safe scalars) used by transfer sub-progress renderers.
					$creating_scalar_fields = array(
						'table_rows',
						'zip_size',
						'expected_size',
						'sql_file_size',
						'total_files',
						'files_size',
						'table_count',
						'row_count',
						'db_size',
					);
					foreach ( $creating_scalar_fields as $field ) {
						if ( isset( $sub_progress_source[ $field ] ) ) {
							$public_sub[ $field ] = (int) $sub_progress_source[ $field ];
						}
					}

					// Mirror per-table progress fields for database import UI (static polling fallback).
					// The admin UI uses these to show the current table name and its row count.
					if ( isset( $sub_progress_source['current_table_name'] ) ) {
						$public_sub['current_table_name'] = sanitize_text_field( (string) $sub_progress_source['current_table_name'] );
					}
					if ( isset( $sub_progress_source['current_table_rows_expected'] ) ) {
						$public_sub['current_table_rows_expected'] = (int) $sub_progress_source['current_table_rows_expected'];
					}
					// Optional parity with restore: include these when available (ignored by UI today).
					if ( isset( $sub_progress_source['current_table_rows_imported'] ) ) {
						$public_sub['current_table_rows_imported'] = (int) $sub_progress_source['current_table_rows_imported'];
					}
					if ( isset( $sub_progress_source['rows_imported_total'] ) ) {
						$public_sub['rows_imported_total'] = (int) $sub_progress_source['rows_imported_total'];
					}
					if ( isset( $sub_progress_source['rows_imported'] ) ) {
						$public_sub['rows_imported'] = (int) $sub_progress_source['rows_imported'];
					}

					if ( ! empty( $public_sub ) ) {
						$public_payload['sub_progress'] = $public_sub;
					}
				}

				$this->helper->write_public_restore_progress_file( $public_relpath, $public_payload );
			}
		}
	}

	/**
	 * Update send session data (source site).
	 *
	 * Writes to both transient and file-based storage for resilience on hosts where
	 * transients are not reliably shared/persistent across requests.
	 *
	 * @since 8.7.0
	 *
	 * @param string $package_id Package ID.
	 * @param array  $data       Data to merge into the session.
	 * @return bool True on success, false on failure.
	 */
	public function update_send_session( $package_id, $data ) {
		$package_id = sanitize_text_field( (string) $package_id );
		if ( empty( $package_id ) || ! is_array( $data ) ) {
			return false;
		}

		$transient_key = 'asenha_transfer_session_' . $package_id;

		$session = $this->get_send_session( $package_id );
		if ( false === $session || ! is_array( $session ) ) {
			return false;
		}

		$session = array_merge( $session, $data );

		$expires_at = isset( $session['expires_at'] ) ? (int) $session['expires_at'] : 0;
		$ttl        = $expires_at > 0 ? ( $expires_at - time() ) + 300 : HOUR_IN_SECONDS;
		$ttl        = max( 60, (int) $ttl );

		set_transient( $transient_key, $session, $ttl );

		$backup_dir = isset( $session['backup_dir'] ) && is_string( $session['backup_dir'] )
			? (string) $session['backup_dir']
			: $this->helper->get_backup_directory();
		$this->save_send_session_file( $package_id, $session, $backup_dir );

		return true;
	}

	/**
	 * Get receive session status
	 *
	 * Tries transient first, falls back to file-based session if transient
	 * is unavailable (e.g., during database import).
	 *
	 * @since 8.7.0
	 * Added file-based fallback for reliability during DB import.
	 *
	 * @param string $transfer_id Transfer ID.
	 * @return array|false Session data or false if not found.
	 */
	public function get_receive_session( $transfer_id ) {
		// Try transient first.
		$session = get_transient( 'asenha_transfer_receive_' . $transfer_id );

		// Fallback to file-based session.
		if ( false === $session ) {
			$session = $this->get_transfer_session_file( $transfer_id );
		}

		// Additional fallback: try to find the session file in known locations.
		if ( false === $session ) {
			$session = $this->find_transfer_session_file( $transfer_id );
		}

		return $session;
	}

	/**
	 * Get send session status
	 *
	 * @param string $package_id Package ID.
	 * @return array|false Session data or false if not found.
	 */
	public function get_send_session( $package_id ) {
		$package_id = sanitize_text_field( (string) $package_id );
		if ( empty( $package_id ) ) {
			return false;
		}

		$transient_key = 'asenha_transfer_session_' . $package_id;

		// Try transient first.
		$session = get_transient( $transient_key );

		// Fallback to file-based session for hosts where transients are not reliably shared/persistent.
		if ( false === $session ) {
			$session = $this->get_send_session_file( $package_id );
		}

		// Additional fallback: search known backup directories (backup dir may change).
		if ( false === $session ) {
			$session = $this->find_send_session_file( $package_id );
		}

		if ( false === $session || ! is_array( $session ) ) {
			return false;
		}

		// Best-effort: delete expired file-based sessions so they don't accumulate.
		$expires_at = isset( $session['expires_at'] ) ? (int) $session['expires_at'] : 0;
		if ( $expires_at > 0 && $expires_at < time() ) {
			delete_transient( $transient_key );
			$this->delete_send_session_file( $package_id );
			return false;
		}

		// Best-effort: re-seed transient for the next request.
		$ttl = 0;
		if ( $expires_at > 0 ) {
			$ttl = ( $expires_at - time() ) + 300;
		}
		$ttl = max( 60, (int) $ttl );
		set_transient( $transient_key, $session, $ttl );

		return $session;
	}

	/**
	 * Save send session to file for resilience on hosts with unreliable object cache.
	 *
	 * @since 8.7.0
	 *
	 * @param string $package_id Package ID.
	 * @param array  $session    Session data.
	 * @param string $backup_dir Backup directory path.
	 * @return bool True on success, false on failure.
	 */
	private function save_send_session_file( $package_id, $session, $backup_dir ) {
		$package_id = (string) $package_id;
		if ( empty( $package_id ) || ! is_array( $session ) || empty( $backup_dir ) ) {
			return false;
		}

		// Ensure backup directory exists.
		if ( ! is_dir( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
			// Add protection files.
			$this->helper->create_htaccess_file( $backup_dir );
			$this->helper->create_index_file( $backup_dir );
		}

		// Save backup_dir in session for later retrieval (cleanup, multipart reads, etc.).
		$session['backup_dir'] = $backup_dir;

		$file_path = trailingslashit( $backup_dir ) . 'transfer_send_session_' . sanitize_file_name( $package_id ) . '.json';

		// Use atomic write for reliability.
		return $this->helper->atomic_write_json_file( $file_path, $session );
	}

	/**
	 * Get send session from file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $package_id Package ID.
	 * @return array|false Session data or false if not found.
	 */
	private function get_send_session_file( $package_id ) {
		$package_id = (string) $package_id;
		if ( empty( $package_id ) ) {
			return false;
		}

		$backup_dir = $this->helper->get_backup_directory();
		$file_path  = trailingslashit( $backup_dir ) . 'transfer_send_session_' . sanitize_file_name( $package_id ) . '.json';

		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		$content = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content || '' === $content ) {
			return false;
		}

		$session = json_decode( $content, true );
		return is_array( $session ) ? $session : false;
	}

	/**
	 * Find send session file by searching known backup directories.
	 *
	 * @since 8.7.0
	 *
	 * @param string $package_id Package ID.
	 * @return array|false Session data or false if not found.
	 */
	private function find_send_session_file( $package_id ) {
		$package_id = (string) $package_id;
		if ( empty( $package_id ) ) {
			return false;
		}

		$filename = 'transfer_send_session_' . sanitize_file_name( $package_id ) . '.json';

		$search_dirs = array(
			$this->helper->get_backup_directory(),
		);

		$backup_prefix = $this->helper->get_backup_dir_prefix();
		$pattern       = WP_CONTENT_DIR . '/' . $backup_prefix . '*';
		$dirs          = glob( $pattern, GLOB_ONLYDIR );

		// Some hosts may have `glob()` disabled or constrained by `open_basedir`.
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}
					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $backup_prefix ) ) {
						continue;
					}
					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$dirs = array();
			}
		}

		if ( is_array( $dirs ) ) {
			$search_dirs = array_merge( $search_dirs, $dirs );
		}

		$search_dirs = array_unique( array_filter( $search_dirs ) );

		foreach ( $search_dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}

			$file_path = trailingslashit( $dir ) . $filename;
			if ( ! file_exists( $file_path ) ) {
				continue;
			}

			$content = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content || '' === $content ) {
				continue;
			}

			$session = json_decode( $content, true );
			if ( is_array( $session ) ) {
				return $session;
			}
		}

		return false;
	}

	/**
	 * Delete send session file (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $package_id Package ID.
	 * @return bool True on success, false on failure.
	 */
	public function delete_send_session_file( $package_id ) {
		$package_id = sanitize_text_field( (string) $package_id );
		if ( empty( $package_id ) ) {
			return false;
		}

		$filename = 'transfer_send_session_' . sanitize_file_name( $package_id ) . '.json';

		$backup_dirs = array(
			$this->helper->get_backup_directory(),
		);

		$backup_prefix = $this->helper->get_backup_dir_prefix();
		$pattern       = WP_CONTENT_DIR . '/' . $backup_prefix . '*';
		$dirs          = glob( $pattern, GLOB_ONLYDIR );
		if ( is_array( $dirs ) ) {
			$backup_dirs = array_merge( $backup_dirs, $dirs );
		}
		$backup_dirs = array_unique( array_filter( $backup_dirs ) );

		$deleted_any = false;
		foreach ( $backup_dirs as $dir ) {
			$dir = (string) $dir;
			if ( empty( $dir ) || ! is_dir( $dir ) ) {
				continue;
			}
			$file_path = trailingslashit( $dir ) . $filename;
			if ( file_exists( $file_path ) ) {
				$deleted_any = true;
				wp_delete_file( $file_path );
			}
		}

		$this->helper->delete_operation_secret( $package_id );

		return true;
	}

	/**
	 * Save transfer session to file for persistence through database import.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param array  $session     Session data.
	 * @param string $backup_dir  Backup directory path.
	 * @return bool True on success, false on failure.
	 */
	private function save_transfer_session_file( $transfer_id, $session, $backup_dir ) {
		if ( empty( $transfer_id ) || ! is_array( $session ) || empty( $backup_dir ) ) {
			return false;
		}

		// Ensure backup directory exists.
		if ( ! is_dir( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
			// Add protection files.
			$this->helper->create_htaccess_file( $backup_dir );
			$this->helper->create_index_file( $backup_dir );
		}

		// Save backup_dir in session for later retrieval.
		$session['backup_dir'] = $backup_dir;

		$file_path = trailingslashit( $backup_dir ) . 'transfer_session_' . sanitize_file_name( $transfer_id ) . '.json';

		// Use atomic write for reliability.
		return $this->helper->atomic_write_json_file( $file_path, $session );
	}

	/**
	 * Get transfer session from file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @return array|false Session data or false if not found.
	 */
	private function get_transfer_session_file( $transfer_id ) {
		if ( empty( $transfer_id ) ) {
			return false;
		}

		$backup_dir = $this->helper->get_backup_directory();
		$file_path  = trailingslashit( $backup_dir ) . 'transfer_session_' . sanitize_file_name( $transfer_id ) . '.json';

		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		$content = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $content || '' === $content ) {
			return false;
		}

		$session = json_decode( $content, true );

		return is_array( $session ) ? $session : false;
	}

	/**
	 * Find transfer session file by searching known backup directories.
	 *
	 * This is a fallback when the backup directory has changed during DB import.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @return array|false Session data or false if not found.
	 */
	private function find_transfer_session_file( $transfer_id ) {
		if ( empty( $transfer_id ) ) {
			return false;
		}

		$filename = 'transfer_session_' . sanitize_file_name( $transfer_id ) . '.json';

		// Search in known backup directories, plus any asenha-backups-* directories under wp-content.
		$search_dirs = array(
			$this->helper->get_backup_directory(),
		);

		$backup_prefix = $this->helper->get_backup_dir_prefix();
		$pattern       = WP_CONTENT_DIR . '/' . $backup_prefix . '*';
		$dirs          = glob( $pattern, GLOB_ONLYDIR );

		// Some hosts may have `glob()` disabled or constrained by `open_basedir`.
		// Fall back to scanning WP_CONTENT_DIR for directories that match the prefix.
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}

					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $backup_prefix ) ) {
						continue;
					}

					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$dirs = array();
			}
		}

		if ( is_array( $dirs ) ) {
			$search_dirs = array_merge( $search_dirs, $dirs );
		}

		// Also check if there's a dir mapping file (like restore uses).
		$mapping_file = WP_CONTENT_DIR . '/asenha-restore-dirs.json';
		if ( file_exists( $mapping_file ) ) {
			$mapping_content = file_get_contents( $mapping_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false !== $mapping_content ) {
				$mapping = json_decode( $mapping_content, true );
				if ( is_array( $mapping ) && isset( $mapping[ $transfer_id ] ) && is_string( $mapping[ $transfer_id ] ) ) {
					array_unshift( $search_dirs, $mapping[ $transfer_id ] );
				}
			}
		}

		// Remove duplicates.
		$search_dirs = array_unique( $search_dirs );

		foreach ( $search_dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}

			$file_path = trailingslashit( $dir ) . $filename;

			if ( file_exists( $file_path ) ) {
				$content = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

				if ( false !== $content && '' !== $content ) {
					$session = json_decode( $content, true );

					if ( is_array( $session ) ) {
						return $session;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Delete transfer session file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @return bool True on success, false on failure.
	 */
	public function delete_transfer_session_file( $transfer_id ) {
		$transfer_id = sanitize_text_field( (string) $transfer_id );
		if ( empty( $transfer_id ) ) {
			return false;
		}

		$filename = 'transfer_session_' . sanitize_file_name( $transfer_id ) . '.json';
		$backup_dirs = array(
			$this->helper->get_backup_directory(),
		);

		$session = $this->get_receive_session( $transfer_id );
		if ( is_array( $session ) && ! empty( $session['backup_dir'] ) && is_string( $session['backup_dir'] ) ) {
			$backup_dirs[] = (string) $session['backup_dir'];
		}

		$backup_prefix = $this->helper->get_backup_dir_prefix();
		$pattern       = WP_CONTENT_DIR . '/' . $backup_prefix . '*';
		$dirs          = glob( $pattern, GLOB_ONLYDIR );
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}
					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $backup_prefix ) ) {
						continue;
					}
					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$dirs = array();
			}
		}
		if ( is_array( $dirs ) ) {
			$backup_dirs = array_merge( $backup_dirs, $dirs );
		}

		$backup_dirs = array_unique( array_filter( $backup_dirs ) );

		foreach ( $backup_dirs as $backup_dir ) {
			if ( ! is_dir( $backup_dir ) ) {
				continue;
			}

			$file_path = trailingslashit( $backup_dir ) . $filename;
			if ( file_exists( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $file_path );
			}
		}

		return true;
	}

	/**
	 * Delete transfer receive artifacts (download zip + lock) from known backup directories.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param array  $session     Optional transfer receive session.
	 * @return array Deletion results.
	 */
	private function cleanup_receive_download_artifacts( $transfer_id, $session = array() ) {
		$transfer_id = sanitize_text_field( (string) $transfer_id );
		if ( empty( $transfer_id ) ) {
			return array(
				'transfer_receive_zip' => false,
				'transfer_lock_file'   => false,
			);
		}

		$candidate_dirs = array(
			$this->helper->get_backup_directory(),
		);
		if ( is_array( $session ) && ! empty( $session['backup_dir'] ) && is_string( $session['backup_dir'] ) ) {
			$candidate_dirs[] = (string) $session['backup_dir'];
		}

		$backup_prefix = $this->helper->get_backup_dir_prefix();
		$pattern       = WP_CONTENT_DIR . '/' . $backup_prefix . '*';
		$dirs          = glob( $pattern, GLOB_ONLYDIR );
		if ( ! is_array( $dirs ) ) {
			$dirs = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}
					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $backup_prefix ) ) {
						continue;
					}
					$dirs[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$dirs = array();
			}
		}
		if ( is_array( $dirs ) ) {
			$candidate_dirs = array_merge( $candidate_dirs, $dirs );
		}

		$candidate_dirs = array_unique( array_filter( $candidate_dirs ) );
		$expected_zip   = 'transfer_receive_' . sanitize_file_name( $transfer_id ) . '.zip';
		$expected_lock  = 'transfer_lock_' . sanitize_file_name( $transfer_id ) . '.lock';
		$deleted        = array(
			'transfer_receive_zip' => false,
			'transfer_lock_file'   => false,
		);

		foreach ( $candidate_dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}

			$zip_path = trailingslashit( $dir ) . $expected_zip;
			if ( file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$deleted['transfer_receive_zip'] = (bool) wp_delete_file( $zip_path ) || $deleted['transfer_receive_zip'];
			}

			$lock_path = trailingslashit( $dir ) . $expected_lock;
			if ( file_exists( $lock_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$deleted['transfer_lock_file'] = (bool) wp_delete_file( $lock_path ) || $deleted['transfer_lock_file'];
			}
		}

		return $deleted;
	}

	/**
	 * Validate incoming transfer request (for source site)
	 *
	 * @param string $package_id Package ID.
	 * @param string $token      Transfer token.
	 * @param string $signature  Request signature.
	 * @return bool|WP_Error True if valid, WP_Error otherwise.
	 */
	public function validate_transfer_request( $package_id, $token, $signature ) {
		$session = $this->get_send_session( $package_id );

		if ( false === $session ) {
			return new WP_Error( 'session_not_found', __( 'Transfer session not found or expired.', 'admin-site-enhancements' ) );
		}

		// Verify token
		if ( ! hash_equals( $session['token'], $token ) ) {
			return new WP_Error( 'invalid_token', __( 'Invalid transfer token.', 'admin-site-enhancements' ) );
		}

		// Check expiry
		if ( $session['expires_at'] < time() ) {
			return new WP_Error( 'session_expired', __( 'Transfer session has expired.', 'admin-site-enhancements' ) );
		}

		// Verify signature
		$signature_data = get_site_url() . '|' . $token . '|' . $session['expires_at'] . '|' . $package_id;
		$expected_signature = hash_hmac( 'sha256', $signature_data, wp_salt( 'auth' ) );

		if ( ! hash_equals( $expected_signature, $signature ) ) {
			return new WP_Error( 'invalid_signature', __( 'Invalid transfer signature.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Mark transfer session as used (one-time use)
	 *
	 * @param string $package_id Package ID.
	 */
	public function mark_session_used( $package_id ) {
		$session = $this->get_send_session( $package_id );

		if ( false !== $session ) {
			$session['status'] = 'used';
			$session['used_at'] = time();
			set_transient( 'asenha_transfer_session_' . $package_id, $session, 300 ); // Keep for 5 minutes after use

			// Keep file-based session in sync for the short post-use window.
			$backup_dir = isset( $session['backup_dir'] ) && is_string( $session['backup_dir'] )
				? (string) $session['backup_dir']
				: $this->helper->get_backup_directory();
			$this->save_send_session_file( $package_id, $session, $backup_dir );
			$this->helper->delete_operation_secret( $package_id, $backup_dir );
		}
	}

	/**
	 * Cancel a transfer
	 *
	 * @since 8.7.0
	 * Also cleans up file-based session and public progress file.
	 *
	 * @param string $transfer_id Transfer ID (receive) or package_id (send).
	 * @param string $type        'send' or 'receive'.
	 * @return bool True on success.
	 */
	public function cancel_transfer( $transfer_id, $type = 'receive' ) {
		if ( 'send' === $type ) {
			delete_transient( 'asenha_transfer_session_' . $transfer_id );
			$this->delete_send_session_file( $transfer_id );
		} else {
			// Get session first to retrieve public progress file path.
			$session = $this->get_receive_session( $transfer_id );

			// Delete transient.
			delete_transient( 'asenha_transfer_receive_' . $transfer_id );

			// Delete file-based session.
			$this->delete_transfer_session_file( $transfer_id );
			$this->cleanup_receive_download_artifacts( $transfer_id, is_array( $session ) ? $session : array() );

			// Delete public progress file if available.
			if ( false !== $session && ! empty( $session['public_progress_relpath'] ) ) {
				$this->helper->delete_public_restore_progress_file( $session['public_progress_relpath'] );
			}
			$this->helper->delete_operation_secret( $transfer_id );
		}

		$this->logger->log( 'migration', 'cancelled', __( 'Transfer cancelled', 'admin-site-enhancements' ), array(
			'transfer_id' => $transfer_id,
			'type'        => $type,
		) );

		return true;
	}

	/**
	 * Check if a hostname is localhost
	 *
	 * @param string $host Hostname to check.
	 * @return bool True if localhost.
	 */
	private function is_localhost_host( $host ) {
		$localhost_identifiers = array(
			'localhost',
			'127.0.0.1',
			'::1',
		);

		if ( in_array( $host, $localhost_identifiers, true ) ) {
			return true;
		}

		$local_tlds = array( '.local', '.test', '.dev', '.localhost' );
		foreach ( $local_tlds as $tld ) {
			if ( substr( $host, -strlen( $tld ) ) === $tld ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get chunk size
	 *
	 * @return int Chunk size in bytes.
	 */
	public function get_chunk_size() {
		return $this->chunk_size;
	}

	/**
	 * Set chunk size
	 *
	 * @param int $size Chunk size in bytes.
	 */
	public function set_chunk_size( $size ) {
		$this->chunk_size = max( 102400, (int) $size ); // Minimum 100KB
	}
}

