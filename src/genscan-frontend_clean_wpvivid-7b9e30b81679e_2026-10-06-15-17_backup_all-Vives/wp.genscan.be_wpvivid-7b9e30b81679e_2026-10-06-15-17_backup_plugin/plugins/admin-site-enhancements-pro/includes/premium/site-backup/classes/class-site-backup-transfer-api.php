<?php
/**
 * Site Backup Transfer REST API Class
 *
 * Provides REST API endpoints for direct site-to-site transfer.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Transfer_API
 */
class ASENHA_Site_Backup_Transfer_API {

	/**
	 * REST API namespace
	 *
	 * @var string
	 */
	private $namespace = 'asenha/v1';

	/**
	 * Transfer handler instance
	 *
	 * @var ASENHA_Site_Backup_Transfer
	 */
	private $transfer;

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Backup handler instance
	 *
	 * @var ASENHA_Site_Backup_Backup
	 */
	private $backup;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->transfer = new ASENHA_Site_Backup_Transfer();
		$this->helper   = new ASENHA_Site_Backup_Helper();
	}

	/**
	 * Initialize the REST API
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes
	 */
	public function register_routes() {
		// Connect endpoint - establish connection with transfer key
		register_rest_route( $this->namespace, '/transfer/connect', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_connect' ),
			'permission_callback' => array( $this, 'validate_transfer_permission' ),
			'args'                => array(
				'package_id' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'token'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature'  => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// Package status endpoint - check if package is ready (for async creation)
		register_rest_route( $this->namespace, '/transfer/package-status', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_package_status' ),
			'permission_callback' => array( $this, 'validate_transfer_permission' ),
			'args'                => array(
				'package_id' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'token'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature'  => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// Package info endpoint - get package metadata
		register_rest_route( $this->namespace, '/transfer/package-info', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_package_info' ),
			'permission_callback' => array( $this, 'validate_transfer_permission' ),
			'args'                => array(
				'package_id' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'token'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature'  => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// Chunk download endpoint
		register_rest_route( $this->namespace, '/transfer/chunk/(?P<chunk_id>\d+)', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_chunk_download' ),
			'permission_callback' => array( $this, 'validate_transfer_permission' ),
			'args'                => array(
				'chunk_id'   => array(
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'package_id' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'token'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature'  => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// Transfer complete endpoint
		register_rest_route( $this->namespace, '/transfer/complete', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_complete' ),
			'permission_callback' => array( $this, 'validate_transfer_permission' ),
			'args'                => array(
				'package_id' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'token'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature'  => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );

		// Transfer cancel endpoint
		register_rest_route( $this->namespace, '/transfer/cancel', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_cancel' ),
			'permission_callback' => array( $this, 'validate_transfer_permission' ),
			'args'                => array(
				'package_id' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'token'      => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature'  => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		) );
	}

	/**
	 * Validate transfer permission
	 *
	 * Since transfers use token-based authentication, we only check
	 * that the request comes from the same origin or is properly signed.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if valid, WP_Error otherwise.
	 */
	public function validate_transfer_permission( $request ) {
		$package_id = $request->get_param( 'package_id' );
		$token      = $request->get_param( 'token' );
		$signature  = $request->get_param( 'signature' );

		if ( empty( $package_id ) || empty( $token ) || empty( $signature ) ) {
			return new WP_Error(
				'missing_credentials',
				__( 'Missing transfer credentials.', 'admin-site-enhancements' ),
				array( 'status' => 401 )
			);
		}

		// Validate the request
		$result = $this->transfer->validate_transfer_request( $package_id, $token, $signature );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle connect request
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function handle_connect( $request ) {
		$package_id = $request->get_param( 'package_id' );

		$session = $this->transfer->get_send_session( $package_id );

		if ( false === $session ) {
			return new WP_Error(
				'session_not_found',
				__( 'Transfer session not found.', 'admin-site-enhancements' ),
				array( 'status' => 404 )
			);
		}

		// Check if already used (one-time use)
		if ( isset( $session['status'] ) && 'used' === $session['status'] ) {
			return new WP_Error(
				'session_used',
				__( 'Transfer key has already been used.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		return rest_ensure_response( array(
			'success'     => true,
			'site_url'    => get_site_url(),
			'home_url'    => get_home_url(),
			'wp_version'  => get_bloginfo( 'version' ),
			'components'  => $session['components'],
			'ase_version' => ASENHA_SITE_BACKUP_VERSION,
		) );
	}

	/**
	 * Handle package info request
	 *
	 * If the package doesn't exist, spawns async creation and returns 'preparing' status.
	 * The target site should poll /transfer/package-status until ready.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function handle_package_info( $request ) {
		$package_id = $request->get_param( 'package_id' );

		$session = $this->transfer->get_send_session( $package_id );

		if ( false === $session ) {
			return new WP_Error(
				'session_not_found',
				__( 'Transfer session not found.', 'admin-site-enhancements' ),
				array( 'status' => 404 )
			);
		}

		// If the session already has a package file and it exists, the package is ready.
		$session_package_file = isset( $session['package_file'] ) ? (string) $session['package_file'] : '';
		if ( ! empty( $session_package_file ) && file_exists( $session_package_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$file_size    = (int) filesize( $session_package_file );
			$chunk_size   = $this->transfer->get_chunk_size();
			$total_chunks = (int) ceil( $file_size / max( 1, $chunk_size ) );

			// Update session.
			$session['total_chunks'] = $total_chunks;
			$session['total_bytes']  = $file_size;
			$session['package_file'] = $session_package_file;
			$session['status']       = 'ready';
			$this->transfer->update_send_session( $package_id, $session );

			return rest_ensure_response( array(
				'success'      => true,
				'status'       => 'ready',
				'multipart'    => false,
				'total_bytes'  => $file_size,
				'total_chunks' => $total_chunks,
				'chunk_size'   => $chunk_size,
				'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
				'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
				'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
				'site_url'     => get_site_url(),
				'home_url'     => get_home_url(),
				'wp_version'   => get_bloginfo( 'version' ),
				'db_prefix'    => $GLOBALS['wpdb']->prefix,
				'abspath'      => ABSPATH,
			) );
		}

		// Multipart package: meta file + parts. Treat meta as the package and serve bytes from parts.
		$session_package_meta = isset( $session['package_meta'] ) ? (string) $session['package_meta'] : '';
		if ( ! empty( $session_package_meta ) && file_exists( $session_package_meta ) && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $session_package_meta );
			if ( is_wp_error( $meta ) ) {
				return new WP_Error(
					'package_invalid',
					$meta->get_error_message(),
					array( 'status' => 500 )
				);
			}

			$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
			$chunk_size  = $this->transfer->get_chunk_size();
			$total_chunks = (int) ceil( $total_bytes / max( 1, $chunk_size ) );

			$session['total_chunks']       = $total_chunks;
			$session['total_bytes']        = $total_bytes;
			$session['package_meta']       = $session_package_meta;
			$session['package_is_multipart'] = true;
			$session['status']             = 'ready';
			$this->transfer->update_send_session( $package_id, $session );

			return rest_ensure_response( array(
				'success'      => true,
				'status'       => 'ready',
				'multipart'    => true,
				'total_bytes'  => $total_bytes,
				'total_chunks' => $total_chunks,
				'chunk_size'   => $chunk_size,
				'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
				'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
				'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
				'site_url'     => get_site_url(),
				'home_url'     => get_home_url(),
				'wp_version'   => get_bloginfo( 'version' ),
				'db_prefix'    => $GLOBALS['wpdb']->prefix,
				'abspath'      => ABSPATH,
				'meta_filename'=> wp_basename( $session_package_meta ),
				'parts_count'  => isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? count( $meta['parts'] ) : 0,
			) );
		}

		// Package not ready yet; ensure package creation is in progress.
		$package_state = get_transient( 'asenha_transfer_package_state_' . $package_id );

		if ( false === $package_state ) {
			// Object cache may drop the transient on some hosts; attempt recovery from the file-backed send session
			// before spawning a duplicate package creation.
			$package_state = $this->maybe_recover_package_state_from_send_session( $package_id, $session );
		}

		if ( false === $package_state ) {
			// Start async package creation.
			$target_url = $request->get_param( 'target_url' );
			$this->spawn_async_package_creation( $package_id, $session['components'], $target_url );

			return rest_ensure_response( array(
				'success'     => true,
				'status'      => 'preparing',
				'message'     => __( 'Package creation started. Please poll /transfer/package-status for progress.', 'admin-site-enhancements' ),
				'retry_after' => 5,
			) );
		}

		// Package creation failed.
		if ( is_array( $package_state ) && isset( $package_state['status'] ) && 'failed' === $package_state['status'] ) {
			return new WP_Error(
				'package_creation_failed',
				isset( $package_state['error'] ) ? $package_state['error'] : __( 'Package creation failed.', 'admin-site-enhancements' ),
				array( 'status' => 500 )
			);
		}

		// If backup is already completed, bind the completed backup file as the package_file and return ready.
		$backup_id = ( is_array( $package_state ) && ! empty( $package_state['backup_id'] ) ) ? sanitize_text_field( (string) $package_state['backup_id'] ) : '';
		if ( ! empty( $backup_id ) && wp_is_uuid( $backup_id ) ) {
			$backup_state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $backup_state ) {
				$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
			}

			$recovered = $this->maybe_recover_ready_package_from_backup_state( $package_id, $session, $backup_id, $backup_state, $package_state );
			if ( is_array( $recovered ) ) {
				return rest_ensure_response( $recovered );
			}
		}

		// Otherwise report that creation is in progress.
		$message      = is_array( $package_state ) && ! empty( $package_state['message'] ) ? (string) $package_state['message'] : __( 'Creating backup package', 'admin-site-enhancements' );
		$progress     = is_array( $package_state ) && isset( $package_state['progress'] ) ? (int) $package_state['progress'] : 0;
		$current_step = is_array( $package_state ) && ! empty( $package_state['current_step'] ) ? (string) $package_state['current_step'] : 'creating';

		$response_data = array(
			'success'      => true,
			'status'       => 'preparing',
			'message'      => $message,
			'progress'     => $progress,
			'current_step' => $current_step,
			'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
			'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
			'retry_after'  => 3,
		);

		// Optional: include enriched sub_progress for early UI feedback.
		// This helps the target site show file stats and live SQL size immediately,
		// even before it begins polling /transfer/package-status.
		if ( ! empty( $backup_id ) && ! empty( $backup_state ) && is_array( $backup_state ) ) {
			$sub_progress = array();

			if ( isset( $backup_state['sub_progress'] ) && is_array( $backup_state['sub_progress'] ) ) {
				$sub_progress = $backup_state['sub_progress'];
			}

			// Enrich with safe summary fields (no paths/tokens).
			$completed_stats = isset( $backup_state['completed_stats'] ) && is_array( $backup_state['completed_stats'] )
				? $backup_state['completed_stats']
				: array();

			if ( ! empty( $completed_stats['files'] ) && is_array( $completed_stats['files'] ) ) {
				$total_files = isset( $completed_stats['files']['total_files'] ) ? (int) $completed_stats['files']['total_files'] : 0;
				$files_size  = isset( $completed_stats['files']['files_size'] ) ? (int) $completed_stats['files']['files_size'] : 0;
				if ( $total_files > 0 ) {
					$sub_progress['total_files'] = $total_files;
				}
				if ( $files_size > 0 ) {
					$sub_progress['files_size'] = $files_size;
				}
			}

			if ( ! empty( $completed_stats['database'] ) && is_array( $completed_stats['database'] ) ) {
				$table_count = isset( $completed_stats['database']['table_count'] ) ? (int) $completed_stats['database']['table_count'] : 0;
				$row_count   = isset( $completed_stats['database']['row_count'] ) ? (int) $completed_stats['database']['row_count'] : 0;
				$db_size     = isset( $completed_stats['database']['db_size'] ) ? (int) $completed_stats['database']['db_size'] : 0;

				if ( $table_count > 0 ) {
					$sub_progress['table_count'] = $table_count;
				}
				if ( $row_count > 0 ) {
					$sub_progress['row_count'] = $row_count;
				}
				if ( $db_size > 0 ) {
					$sub_progress['db_size'] = $db_size;
				}
			}

			// Live SQL size during DB export: stat the growing database.sql file.
			$temp_dir  = isset( $backup_state['temp_dir'] ) ? (string) $backup_state['temp_dir'] : '';
			$backup_dir_from_state = ! empty( $backup_state['backup_dir'] ) && is_string( $backup_state['backup_dir'] )
				? (string) $backup_state['backup_dir']
				: $this->helper->get_backup_directory();

			$sql_file = '';
			if ( '' !== $temp_dir ) {
				$sql_file = rtrim( $temp_dir, '/\\' ) . '/database.sql';
			} elseif ( '' !== $backup_dir_from_state ) {
				$sql_file = rtrim( $backup_dir_from_state, '/\\' ) . '/temp_' . $backup_id . '/database.sql';
			}

			$sql_file_size = 0;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( '' !== $sql_file && file_exists( $sql_file ) ) {
				clearstatcache( true, $sql_file );
				$sql_file_size = (int) filesize( $sql_file );
			}

			if ( $sql_file_size > 0 ) {
				$sub_progress['sql_file_size'] = $sql_file_size;
			}

			if ( ! empty( $sub_progress ) ) {
				$response_data['sub_progress'] = $sub_progress;
			}
		}

		return rest_ensure_response( $response_data );
	}

	/**
	 * Handle package status request
	 *
	 * Returns the current status of async package creation.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function handle_package_status( $request ) {
		$package_id = $request->get_param( 'package_id' );

		$session = $this->transfer->get_send_session( $package_id );

		if ( false === $session ) {
			return new WP_Error(
				'session_not_found',
				__( 'Transfer session not found.', 'admin-site-enhancements' ),
				array( 'status' => 404 )
			);
		}

		// If the session already has a package file and it exists, the package is ready.
		$session_package_file = isset( $session['package_file'] ) ? (string) $session['package_file'] : '';
		if ( ! empty( $session_package_file ) && file_exists( $session_package_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$file_size    = (int) filesize( $session_package_file );
			$chunk_size   = $this->transfer->get_chunk_size();
			$total_chunks = (int) ceil( $file_size / max( 1, $chunk_size ) );

			$session['total_chunks'] = $total_chunks;
			$session['total_bytes']  = $file_size;
			$session['package_file'] = $session_package_file;
			$session['status']       = 'ready';
			$this->transfer->update_send_session( $package_id, $session );

			delete_transient( 'asenha_transfer_package_state_' . $package_id );

			return rest_ensure_response( array(
				'success'      => true,
				'status'       => 'ready',
				'multipart'    => false,
				'total_bytes'  => $file_size,
				'total_chunks' => $total_chunks,
				'chunk_size'   => $chunk_size,
				'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
				'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
				'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
				'site_url'     => get_site_url(),
				'home_url'     => get_home_url(),
				'wp_version'   => get_bloginfo( 'version' ),
				'db_prefix'    => $GLOBALS['wpdb']->prefix,
				'abspath'      => ABSPATH,
			) );
		}

		// Multipart package: meta file + parts.
		$session_package_meta = isset( $session['package_meta'] ) ? (string) $session['package_meta'] : '';
		if ( ! empty( $session_package_meta ) && file_exists( $session_package_meta ) && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $session_package_meta );
			if ( is_wp_error( $meta ) ) {
				return new WP_Error(
					'package_invalid',
					$meta->get_error_message(),
					array( 'status' => 500 )
				);
			}

			$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
			$chunk_size  = $this->transfer->get_chunk_size();
			$total_chunks = (int) ceil( $total_bytes / max( 1, $chunk_size ) );

			$session['total_chunks']        = $total_chunks;
			$session['total_bytes']         = $total_bytes;
			$session['package_meta']        = $session_package_meta;
			$session['package_is_multipart']= true;
			$session['status']              = 'ready';
			$this->transfer->update_send_session( $package_id, $session );

			delete_transient( 'asenha_transfer_package_state_' . $package_id );

			return rest_ensure_response( array(
				'success'      => true,
				'status'       => 'ready',
				'multipart'    => true,
				'total_bytes'  => $total_bytes,
				'total_chunks' => $total_chunks,
				'chunk_size'   => $chunk_size,
				'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
				'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
				'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
				'site_url'     => get_site_url(),
				'home_url'     => get_home_url(),
				'wp_version'   => get_bloginfo( 'version' ),
				'db_prefix'    => $GLOBALS['wpdb']->prefix,
				'abspath'      => ABSPATH,
				'meta_filename'=> wp_basename( $session_package_meta ),
				'parts_count'  => isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? count( $meta['parts'] ) : 0,
			) );
		}

		// Check package creation state
		$package_state = get_transient( 'asenha_transfer_package_state_' . $package_id );

		if ( false === $package_state ) {
			// Object cache may drop the transient on some hosts; attempt recovery from the file-backed send session
			// before treating this as "not started".
			$package_state = $this->maybe_recover_package_state_from_send_session( $package_id, $session );
		}

		if ( false === $package_state ) {
			// No state and no file - creation hasn't started or state expired
			return rest_ensure_response( array(
				'success'     => true,
				'status'      => 'not_started',
				'message'     => __( 'Package creation has not started. Call /transfer/package-info to start.', 'admin-site-enhancements' ),
				'retry_after' => 5,
			) );
		}

		if ( 'failed' === $package_state['status'] ) {
			return new WP_Error(
				'package_creation_failed',
				isset( $package_state['error'] ) ? $package_state['error'] : __( 'Package creation failed.', 'admin-site-enhancements' ),
				array( 'status' => 500 )
			);
		}

		// If we have a backup_id, use the backup state to determine readiness/progress.
		$backup_id = isset( $package_state['backup_id'] ) ? sanitize_text_field( (string) $package_state['backup_id'] ) : '';
		if ( ! empty( $backup_id ) && wp_is_uuid( $backup_id ) ) {
			$backup_state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $backup_state ) {
				$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
			}

			$recovered = $this->maybe_recover_ready_package_from_backup_state( $package_id, $session, $backup_id, $backup_state, $package_state );
			if ( is_array( $recovered ) ) {
				return rest_ensure_response( $recovered );
			}

			// Still running - prefer the backup state's progress/message for UI.
			if ( is_array( $backup_state ) ) {
				$package_state['progress']     = isset( $backup_state['progress'] ) ? (int) $backup_state['progress'] : ( isset( $package_state['progress'] ) ? (int) $package_state['progress'] : 0 );
				$package_state['current_step'] = ! empty( $backup_state['current_step'] ) ? (string) $backup_state['current_step'] : ( isset( $package_state['current_step'] ) ? (string) $package_state['current_step'] : 'creating' );
				$package_state['message']      = ! empty( $backup_state['message'] ) ? (string) $backup_state['message'] : ( isset( $package_state['message'] ) ? (string) $package_state['message'] : '' );
				if ( isset( $backup_state['sub_progress'] ) ) {
					$package_state['sub_progress'] = $backup_state['sub_progress'];
				}

				// Enrich sub_progress with safe summary fields so the target UI can show meaningful
				// progress during package creation even when the backup engine overwrites sub_progress.
				if ( ! isset( $package_state['sub_progress'] ) || ! is_array( $package_state['sub_progress'] ) ) {
					$package_state['sub_progress'] = array();
				}

				$completed_stats = isset( $backup_state['completed_stats'] ) && is_array( $backup_state['completed_stats'] )
					? $backup_state['completed_stats']
					: array();

				// Files stats (available after file scan completes; stays in completed_stats).
				if ( ! empty( $completed_stats['files'] ) && is_array( $completed_stats['files'] ) ) {
					$total_files = isset( $completed_stats['files']['total_files'] ) ? (int) $completed_stats['files']['total_files'] : 0;
					$files_size  = isset( $completed_stats['files']['files_size'] ) ? (int) $completed_stats['files']['files_size'] : 0;
					if ( $total_files > 0 ) {
						$package_state['sub_progress']['total_files'] = $total_files;
					}
					if ( $files_size > 0 ) {
						$package_state['sub_progress']['files_size'] = $files_size;
					}
				}

				// Database totals (available once DB export completes; used for enriched archive message).
				if ( ! empty( $completed_stats['database'] ) && is_array( $completed_stats['database'] ) ) {
					$table_count = isset( $completed_stats['database']['table_count'] ) ? (int) $completed_stats['database']['table_count'] : 0;
					$row_count   = isset( $completed_stats['database']['row_count'] ) ? (int) $completed_stats['database']['row_count'] : 0;
					$db_size     = isset( $completed_stats['database']['db_size'] ) ? (int) $completed_stats['database']['db_size'] : 0;

					if ( $table_count > 0 ) {
						$package_state['sub_progress']['table_count'] = $table_count;
					}
					if ( $row_count > 0 ) {
						$package_state['sub_progress']['row_count'] = $row_count;
					}
					if ( $db_size > 0 ) {
						$package_state['sub_progress']['db_size'] = $db_size;
					}
				}

				// Live SQL size during DB export: stat the growing database.sql file.
				$temp_dir  = isset( $backup_state['temp_dir'] ) ? (string) $backup_state['temp_dir'] : '';
				$backup_dir_from_state = ! empty( $backup_state['backup_dir'] ) && is_string( $backup_state['backup_dir'] )
					? (string) $backup_state['backup_dir']
					: $this->helper->get_backup_directory();

				$sql_file = '';
				if ( '' !== $temp_dir ) {
					$sql_file = rtrim( $temp_dir, '/\\' ) . '/database.sql';
				} elseif ( '' !== $backup_dir_from_state ) {
					$sql_file = rtrim( $backup_dir_from_state, '/\\' ) . '/temp_' . $backup_id . '/database.sql';
				}

				$sql_file_size = 0;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( '' !== $sql_file && file_exists( $sql_file ) ) {
					clearstatcache( true, $sql_file );
					$sql_file_size = (int) filesize( $sql_file );
				}

				if ( $sql_file_size > 0 ) {
					$package_state['sub_progress']['sql_file_size'] = $sql_file_size;
				}
			} else {
				// Optional hardening: If we have a backup_id but no readable backup state,
				// probe for the growing database.sql file and return minimal sub_progress so
				// the target UI can show a non-empty creating sub-line.
				$backup_dir_guess = ! empty( $session['backup_dir'] ) && is_string( $session['backup_dir'] )
					? (string) $session['backup_dir']
					: $this->helper->get_backup_directory();

				$sql_file_guess = '';
				if ( ! empty( $backup_dir_guess ) ) {
					$sql_file_guess = rtrim( $backup_dir_guess, '/\\' ) . '/temp_' . $backup_id . '/database.sql';
				}

				$sql_file_size = 0;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( '' !== $sql_file_guess && file_exists( $sql_file_guess ) ) {
					clearstatcache( true, $sql_file_guess );
					$sql_file_size = (int) filesize( $sql_file_guess );
				}

				if ( $sql_file_size > 0 ) {
					$package_state['progress']     = isset( $package_state['progress'] ) ? (int) $package_state['progress'] : 0;
					$package_state['current_step'] = isset( $package_state['current_step'] ) ? (string) $package_state['current_step'] : 'database';
					$package_state['message']      = isset( $package_state['message'] ) ? (string) $package_state['message'] : __( 'Exporting database', 'admin-site-enhancements' );
					$package_state['sub_progress'] = array(
						'label'         => 'database',
						'total'         => 1,
						'current'       => 1,
						'table_rows'    => 0,
						'sql_file_size' => $sql_file_size,
					);
				}
			}
		}

		// Still running - build response with backup progress details if available
		$response_data = array(
			'success'      => true,
			'status'       => 'preparing',
			'message'      => isset( $package_state['message'] ) ? $package_state['message'] : __( 'Creating backup package', 'admin-site-enhancements' ),
			'progress'     => isset( $package_state['progress'] ) ? $package_state['progress'] : 0,
			'current_step' => isset( $package_state['current_step'] ) ? $package_state['current_step'] : 'creating',
			'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
			'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
			'retry_after'  => 3,
		);

		// Include sub_progress from backup state if available (for archive progress display)
		if ( isset( $package_state['sub_progress'] ) ) {
			$response_data['sub_progress'] = $package_state['sub_progress'];
		}

		return rest_ensure_response( $response_data );
	}

	/**
	 * Attempt to recover an orphaned-completed backup and treat it as ready for transfer.
	 *
	 * This is used by /transfer/package-info and /transfer/package-status so that a transfer
	 * does not stall when the backup ZIP has actually been fully created, but the backup state
	 * was left as "running" (e.g. process terminated during ZipArchive::close()).
	 *
	 * Notes:
	 * - We only attempt verification once the archive queue reports fully processed
	 *   (archive_offset >= archive_total). This prevents treating partial ZIPs as ready.
	 * - We use strict verification and (if needed) attempt a best-effort manifest counter repair,
	 *   mirroring the backup UI orphan-recovery logic.
	 *
	 * @param string     $package_id   Transfer package ID.
	 * @param array      $session      Transfer send session (passed by reference, will be updated).
	 * @param string     $backup_id    Backup ID.
	 * @param array|bool $backup_state Backup state array (or false if not found).
	 * @param array|bool $package_state Transfer package transient state (or false if not found).
	 * @return array|false Ready response payload array, or false if not ready/recoverable.
	 */
	private function maybe_recover_ready_package_from_backup_state( $package_id, &$session, $backup_id, $backup_state, $package_state ) {
		if ( ! is_array( $session ) ) {
			return false;
		}

		if ( ! is_array( $backup_state ) ) {
			return false;
		}

		$status = isset( $backup_state['status'] ) ? (string) $backup_state['status'] : '';

		// Important: if the backup engine is currently splitting a large ZIP into parts, do NOT treat the ZIP
		// as "orphaned completed". The splitter may delete the ZIP once parts are complete, which would break
		// an in-flight transfer that started downloading the ZIP.
		$multipart_status = isset( $backup_state['multipart_status'] ) ? (string) $backup_state['multipart_status'] : '';
		if ( 'splitting' === $multipart_status ) {
			return false;
		}

		$backup_dir_from_state = ! empty( $backup_state['backup_dir'] ) && is_string( $backup_state['backup_dir'] )
			? (string) $backup_state['backup_dir']
			: $this->helper->get_backup_directory();

		$backup_file = '';
		// Prefer the multipart metadata file (if present) so transfers bind to the logical package.
		if ( ! empty( $backup_state['multipart_meta_filename'] ) && is_string( $backup_state['multipart_meta_filename'] ) ) {
			$meta_basename = $this->helper->sanitize_backup_filename_basename( (string) $backup_state['multipart_meta_filename'] );
			if ( '' !== $meta_basename ) {
				$meta_path = trailingslashit( $backup_dir_from_state ) . $meta_basename;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( file_exists( $meta_path ) ) {
					$backup_file = $meta_path;
				}
			}
		}

		if ( '' === $backup_file && ! empty( $backup_state['backup_path'] ) && is_string( $backup_state['backup_path'] ) ) {
			$backup_file = (string) $backup_state['backup_path'];
		} elseif ( '' === $backup_file && ! empty( $backup_state['filename'] ) ) {
			$backup_file = trailingslashit( $backup_dir_from_state ) . $this->helper->sanitize_backup_filename_basename( (string) $backup_state['filename'] );
		}

		if ( empty( $backup_file ) || ! file_exists( $backup_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return false;
		}

		$archive_total  = isset( $backup_state['archive_total'] ) ? (int) $backup_state['archive_total'] : 0;
		$archive_offset = isset( $backup_state['archive_offset'] ) ? (int) $backup_state['archive_offset'] : 0;

		// Fast path: if backup is already completed, just bind and return ready.
		if ( 'completed' === $status ) {
			$chunk_size   = $this->transfer->get_chunk_size();
			$meta_suffix  = '.parts.json';
			$is_meta      = ( $meta_suffix === substr( $backup_file, -strlen( $meta_suffix ) ) );
			$file_size    = (int) filesize( $backup_file );
			$total_bytes  = $file_size;
			$is_multipart = false;

			if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$multipart = new ASENHA_Site_Backup_Multipart();
				$meta      = $multipart->read_meta_file( $backup_file );
				if ( is_array( $meta ) && isset( $meta['total_bytes'] ) ) {
					$total_bytes  = (int) $meta['total_bytes'];
					$is_multipart = true;
				}
			}

			$total_chunks = (int) ceil( $total_bytes / max( 1, $chunk_size ) );

			$session['total_chunks']        = $total_chunks;
			$session['total_bytes']         = $total_bytes;
			$session['status']              = 'ready';
			$session['package_is_multipart']= $is_multipart;
			if ( $is_multipart ) {
				$session['package_meta'] = $backup_file;
				unset( $session['package_file'] );
			} else {
				$session['package_file'] = $backup_file;
			}
			$this->transfer->update_send_session( $package_id, $session );

			delete_transient( 'asenha_transfer_package_state_' . $package_id );

			return array(
				'success'      => true,
				'status'       => 'ready',
				'multipart'    => $is_multipart,
				'total_bytes'  => $total_bytes,
				'total_chunks' => $total_chunks,
				'chunk_size'   => $chunk_size,
				'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
				'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
				'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
				'site_url'     => get_site_url(),
				'home_url'     => get_home_url(),
				'wp_version'   => get_bloginfo( 'version' ),
				'db_prefix'    => $GLOBALS['wpdb']->prefix,
				'abspath'      => ABSPATH,
			);
		}

		// Only attempt orphaned completion recovery if backup is still marked running and the queue is fully processed.
		if ( 'running' !== $status ) {
			return false;
		}
		if ( $archive_total <= 0 || $archive_offset < $archive_total ) {
			return false;
		}

		// Throttle verification attempts to avoid expensive work on every poll.
		$now                   = time();
		$verify_throttle_sec   = 10;
		$last_verify_attempt_at = is_array( $package_state ) && isset( $package_state['verify_last_attempt_at'] ) ? (int) $package_state['verify_last_attempt_at'] : 0;
		if ( $last_verify_attempt_at > 0 && ( $now - $last_verify_attempt_at ) < $verify_throttle_sec ) {
			return false;
		}
		$this->update_package_state( $package_id, array( 'verify_last_attempt_at' => $now ) );

		$archive     = new ASENHA_Site_Backup_Archive();
		$backup_type = isset( $backup_state['type'] ) ? (string) $backup_state['type'] : 'full';

		$verify_args = array(
			'expected_file_count'       => $archive_total,
			'require_database'          => in_array( $backup_type, array( 'full', 'database' ), true ),
			'fail_on_missing_or_failed' => true,
		);
		$min_sql = $this->helper->get_min_database_sql_uncompressed_bytes_for_verify( $backup_state );
		if ( $min_sql > 0 ) {
			$verify_args['min_database_sql_uncompressed_bytes'] = $min_sql;
		}

		$verify_result = $archive->verify_archive( $backup_file, $verify_args );

		if ( is_wp_error( $verify_result ) && 'manifest_missing_counters' === $verify_result->get_error_code() ) {
			$can_repair = isset( $backup_state['archive_added_files'], $backup_state['archive_missing_files'], $backup_state['archive_failed_files'] );

			if ( $can_repair ) {
				$repair = $archive->update_manifest_counters( $backup_file, array(
					'expected_file_count'    => $archive_total,
					'archived_file_count'    => (int) $backup_state['archive_added_files'],
					'missing_file_count'     => (int) $backup_state['archive_missing_files'],
					'failed_additions_count' => (int) $backup_state['archive_failed_files'],
					// skipped_lines_count is new in 8.7.x; default to 0 so older state without the field still reconciles.
					'skipped_lines_count'    => isset( $backup_state['archive_skipped_lines'] ) ? (int) $backup_state['archive_skipped_lines'] : 0,
				) );

				if ( ! is_wp_error( $repair ) ) {
					$verify_result = $archive->verify_archive( $backup_file, $verify_args );
				}
			}
		}

		// Verification failed; keep reporting "preparing" (no error details in REST responses).
		if ( is_wp_error( $verify_result ) ) {
			return false;
		}

		// Archive verified strictly - treat as completed for transfer purposes.
		$file_size    = (int) filesize( $backup_file );
		$chunk_size   = $this->transfer->get_chunk_size();
		$total_chunks = (int) ceil( $file_size / max( 1, $chunk_size ) );

		$session['total_chunks'] = $total_chunks;
		$session['total_bytes']  = $file_size;
		$session['package_file'] = $backup_file;
		$session['status']       = 'ready';
		$this->transfer->update_send_session( $package_id, $session );

		// Persist recovered completion to backup state so subsequent polls are cheap and UI stays consistent.
		$backup_dir_for_state = dirname( $backup_file );
		$recovered_state      = array_merge( $backup_state, array(
			'status'          => 'completed',
			'current_step'    => 'completed',
			'message'         => __( 'Backup completed successfully!', 'admin-site-enhancements' ),
			'progress'        => 100,
			'completed_at'    => $now,
			'file_size'       => $file_size,
			'file_size_human' => method_exists( $this->helper, 'format_bytes' ) ? $this->helper->format_bytes( $file_size ) : size_format( $file_size, 2 ),
			'backup_path'     => $backup_file,
			'sub_progress'    => array(
				'current' => 0,
				'total'   => 0,
				'label'   => 'done',
			),
			'recovered'       => true,
		) );
		set_transient( 'asenha_backup_state_' . $backup_id, $recovered_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $recovered_state, $backup_dir_for_state );

		delete_transient( 'asenha_transfer_package_state_' . $package_id );

		return array(
			'success'      => true,
			'status'       => 'ready',
			'total_bytes'  => $file_size,
			'total_chunks' => $total_chunks,
			'chunk_size'   => $chunk_size,
			'archive_encryption_enabled' => ! empty( $session['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '',
			'archive_passphrase_required' => ( ! empty( $session['archive_passphrase_required'] ) || ! empty( $session['archive_encryption_enabled'] ) ),
			'site_url'     => get_site_url(),
			'home_url'     => get_home_url(),
			'wp_version'   => get_bloginfo( 'version' ),
			'db_prefix'    => $GLOBALS['wpdb']->prefix,
			'abspath'      => ABSPATH,
		);
	}

	/**
	 * Spawn async package creation request
	 *
	 * Fires a non-blocking loopback request to create the package in the background.
	 *
	 * @param string $package_id  Package ID.
	 * @param array  $components  Components to include.
	 * @param string $target_url  Target site URL for logging.
	 */
	private function spawn_async_package_creation( $package_id, $components, $target_url = '' ) {
		// Initialize package state
		$package_state = array(
			'package_id'   => $package_id,
			'status'       => 'running',
			'progress'     => 0,
			'current_step' => 'starting',
			'message'      => __( 'Initializing package creation', 'admin-site-enhancements' ),
			'started_at'   => time(),
			'target_url'   => $target_url,
		);
		set_transient( 'asenha_transfer_package_state_' . $package_id, $package_state, HOUR_IN_SECONDS );

		// Generate nonce for the async request
		$nonce = wp_create_nonce( 'asenha_async_transfer_package_' . $package_id );

		// Build the async request URL
		$async_url = add_query_arg(
			array(
				'action'     => 'asenha_create_transfer_package_async',
				'package_id' => $package_id,
				'nonce'      => $nonce,
			),
			admin_url( 'admin-ajax.php' )
		);

		// Fire non-blocking request
		wp_remote_post(
			$async_url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
				'cookies'   => $_COOKIE,
			)
		);
	}

	/**
	 * Best-effort: recover missing package paths in a send session.
	 *
	 * This is used to recover from edge cases where:
	 * - the original ZIP has been deleted after multipart splitting, but the send session still points to it, or
	 * - the send session lost `package_meta`/`package_is_multipart` due to timing/state persistence issues.
	 *
	 * @since 8.7.0
	 *
	 * @param string $package_id Package ID.
	 * @param array  $session    Send session array.
	 * @return array|false Updated session array, or false if not recoverable.
	 */
	private function maybe_recover_send_session_package( $package_id, $session ) {
		if ( empty( $package_id ) || ! is_array( $session ) ) {
			return false;
		}

		$backup_id = ! empty( $session['backup_id'] ) ? sanitize_text_field( (string) $session['backup_id'] ) : '';
		if ( empty( $backup_id ) || ! wp_is_uuid( $backup_id ) ) {
			return false;
		}

		$backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $backup_state ) {
			$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $backup_state || ! is_array( $backup_state ) ) {
			return false;
		}

		$backup_dir = ! empty( $backup_state['backup_dir'] ) && is_string( $backup_state['backup_dir'] )
			? (string) $backup_state['backup_dir']
			: ( ! empty( $session['backup_dir'] ) && is_string( $session['backup_dir'] ) ? (string) $session['backup_dir'] : $this->helper->get_backup_directory() );

		$meta_suffix = '.parts.json';

		// Prefer multipart meta if the backup indicates it.
		$meta_path = '';
		if ( ! empty( $backup_state['multipart_meta_filename'] ) && is_string( $backup_state['multipart_meta_filename'] ) ) {
			$meta_basename = $this->helper->sanitize_backup_filename_basename( (string) $backup_state['multipart_meta_filename'] );
			if ( '' !== $meta_basename ) {
				$meta_path = trailingslashit( $backup_dir ) . $meta_basename;
			}
		} elseif ( ! empty( $backup_state['backup_path'] ) && is_string( $backup_state['backup_path'] ) && $meta_suffix === substr( (string) $backup_state['backup_path'], -strlen( $meta_suffix ) ) ) {
			$meta_path = (string) $backup_state['backup_path'];
		} elseif ( ! empty( $backup_state['filename'] ) && is_string( $backup_state['filename'] ) && $meta_suffix === substr( (string) $backup_state['filename'], -strlen( $meta_suffix ) ) ) {
			$meta_basename = $this->helper->sanitize_backup_filename_basename( (string) $backup_state['filename'] );
			if ( '' !== $meta_basename ) {
				$meta_path = trailingslashit( $backup_dir ) . $meta_basename;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( '' !== $meta_path && file_exists( $meta_path ) && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $meta_path );
			if ( is_array( $meta ) && isset( $meta['total_bytes'] ) ) {
				$chunk_size             = $this->transfer->get_chunk_size();
				$total_bytes            = (int) $meta['total_bytes'];
				$session['total_bytes'] = $total_bytes;
				$session['total_chunks'] = (int) ceil( $total_bytes / max( 1, $chunk_size ) );
				$session['package_is_multipart'] = true;
				$session['package_meta']         = $meta_path;
				unset( $session['package_file'] );
				$session['backup_id']  = $backup_id;
				$session['backup_dir'] = $backup_dir;
				$this->transfer->update_send_session( $package_id, $session );
				return $session;
			}
		}

		// Fallback: try to recover a single ZIP package path from backup_path/filename.
		$zip_path = '';
		if ( ! empty( $backup_state['backup_path'] ) && is_string( $backup_state['backup_path'] ) ) {
			$zip_path = (string) $backup_state['backup_path'];
		} elseif ( ! empty( $backup_state['filename'] ) && is_string( $backup_state['filename'] ) ) {
			$zip_basename = $this->helper->sanitize_backup_filename_basename( (string) $backup_state['filename'] );
			if ( '' !== $zip_basename ) {
				$zip_path = trailingslashit( $backup_dir ) . $zip_basename;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( '' !== $zip_path && file_exists( $zip_path ) ) {
			$chunk_size              = $this->transfer->get_chunk_size();
			$file_size               = (int) filesize( $zip_path );
			$session['total_bytes']  = $file_size;
			$session['total_chunks'] = (int) ceil( $file_size / max( 1, $chunk_size ) );
			$session['package_is_multipart'] = false;
			unset( $session['package_meta'] );
			$session['package_file'] = $zip_path;
			$session['backup_id']  = $backup_id;
			$session['backup_dir'] = $backup_dir;
			$this->transfer->update_send_session( $package_id, $session );
			return $session;
		}

		return false;
	}

	/**
	 * Handle chunk download request
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function handle_chunk_download( $request ) {
		$package_id = $request->get_param( 'package_id' );
		$chunk_id   = $request->get_param( 'chunk_id' );

		$session = $this->transfer->get_send_session( $package_id );

		if ( false === $session ) {
			return new WP_Error(
				'session_not_found',
				__( 'Transfer session not found.', 'admin-site-enhancements' ),
				array( 'status' => 404 )
			);
		}

		$chunk_size = $this->transfer->get_chunk_size();
		$offset = $chunk_id * $chunk_size;

		$chunk_data = false;
		$logical_total_bytes = 0;

		$meta_suffix = '.parts.json';

		// Two-attempt strategy:
		// - attempt 0: use session as-is
		// - attempt 1: recover session package paths and retry (best-effort)
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$package_meta = isset( $session['package_meta'] ) ? (string) $session['package_meta'] : '';
			$is_multipart = ! empty( $session['package_is_multipart'] ) || ( ! empty( $package_meta ) && $meta_suffix === substr( $package_meta, -strlen( $meta_suffix ) ) );

			if ( $is_multipart ) {
				// Multipart package: read from parts via logical offset mapping.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( empty( $package_meta ) || ! file_exists( $package_meta ) || ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
					if ( 0 === $attempt ) {
						$recovered = $this->maybe_recover_send_session_package( $package_id, $session );
						if ( is_array( $recovered ) ) {
							$session = $recovered;
							continue;
						}
					}

					return new WP_Error(
						'package_not_found',
						__( 'Transfer package not found.', 'admin-site-enhancements' ),
						array( 'status' => 404 )
					);
				}

				$multipart = new ASENHA_Site_Backup_Multipart();
				$meta      = $multipart->read_meta_file( $package_meta );
				if ( is_wp_error( $meta ) ) {
					return new WP_Error(
						'package_invalid',
						$meta->get_error_message(),
						array( 'status' => 500 )
					);
				}
				$logical_total_bytes = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : 0;
				if ( $logical_total_bytes > 0 && $offset >= $logical_total_bytes ) {
					return new WP_Error(
						'chunk_out_of_range',
						__( 'Requested chunk is out of range.', 'admin-site-enhancements' ),
						array( 'status' => 416 )
					);
				}

				$backup_dir_for_parts = dirname( $package_meta );
				$chunk_data = $multipart->read_stream_slice( $meta, $backup_dir_for_parts, $offset, $chunk_size );
				if ( is_wp_error( $chunk_data ) ) {
					return new WP_Error(
						'chunk_read_error',
						$chunk_data->get_error_message(),
						array( 'status' => 500 )
					);
				}

				break;
			}

			// Single-file package: read directly from ZIP.
			$package_file = isset( $session['package_file'] ) ? (string) $session['package_file'] : '';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( empty( $package_file ) || ! file_exists( $package_file ) ) {
				if ( 0 === $attempt ) {
					$recovered = $this->maybe_recover_send_session_package( $package_id, $session );
					if ( is_array( $recovered ) ) {
						$session = $recovered;
						continue;
					}
				}

				return new WP_Error(
					'package_not_found',
					__( 'Transfer package not found.', 'admin-site-enhancements' ),
					array( 'status' => 404 )
				);
			}
			$file_size = (int) filesize( $package_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$logical_total_bytes = max( 0, $file_size );
			if ( $logical_total_bytes > 0 && $offset >= $logical_total_bytes ) {
				return new WP_Error(
					'chunk_out_of_range',
					__( 'Requested chunk is out of range.', 'admin-site-enhancements' ),
					array( 'status' => 416 )
				);
			}

			$handle = fopen( $package_file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $handle ) {
				return new WP_Error(
					'file_read_error',
					__( 'Failed to read package file.', 'admin-site-enhancements' ),
					array( 'status' => 500 )
				);
			}

			fseek( $handle, $offset );
			$chunk_data = fread( $handle, $chunk_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( false === $chunk_data || ( '' === $chunk_data && $offset < $logical_total_bytes ) ) {
				return new WP_Error(
					'chunk_read_error',
					__( 'Failed to read chunk data.', 'admin-site-enhancements' ),
					array( 'status' => 500 )
				);
			}

			break;
		}

		if ( false === $chunk_data ) {
			return new WP_Error(
				'chunk_read_error',
				__( 'Failed to read chunk data.', 'admin-site-enhancements' ),
				array( 'status' => 500 )
			);
		}
		if ( '' === $chunk_data && $logical_total_bytes > 0 && $offset < $logical_total_bytes ) {
			return new WP_Error(
				'chunk_read_error',
				__( 'Failed to read chunk data.', 'admin-site-enhancements' ),
				array( 'status' => 500 )
			);
		}

		// Update session progress
		$session['chunks_sent'] = ( $session['chunks_sent'] ?? 0 ) + 1;
		$this->transfer->update_send_session( $package_id, $session );

		// Return chunk as JSON with base64-encoded data
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return rest_ensure_response( array(
			'chunk_id' => $chunk_id,
			'data'     => base64_encode( $chunk_data ),
			'checksum' => md5( $chunk_data ),
			'size'     => strlen( $chunk_data ),
		) );
	}

	/**
	 * Handle transfer complete request
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function handle_complete( $request ) {
		$package_id = $request->get_param( 'package_id' );

		$session = $this->transfer->get_send_session( $package_id );

		if ( false === $session ) {
			return new WP_Error(
				'session_not_found',
				__( 'Transfer session not found.', 'admin-site-enhancements' ),
				array( 'status' => 404 )
			);
		}

		// Mark session as used
		$this->transfer->mark_session_used( $package_id );

		// Clean up transfer package
		$package_meta = isset( $session['package_meta'] ) ? (string) $session['package_meta'] : '';
		$meta_suffix  = '.parts.json';
		$is_multipart = ! empty( $session['package_is_multipart'] ) || ( ! empty( $package_meta ) && $meta_suffix === substr( $package_meta, -strlen( $meta_suffix ) ) );
		if ( $is_multipart && ! empty( $package_meta ) ) {
			$this->delete_multipart_package_files( $package_meta );
		} elseif ( isset( $session['package_file'] ) && file_exists( $session['package_file'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $session['package_file'] );
		}

		// Best-effort: clean up source backup artifacts once transfer is finalized.
		// This removes the temp_<backup_id> directory, backup_state_<backup_id>.json and backup_lock_<backup_id>.lock.
		$backup_id  = isset( $session['backup_id'] ) ? sanitize_text_field( (string) $session['backup_id'] ) : '';
		$backup_dir = isset( $session['backup_dir'] ) ? (string) $session['backup_dir'] : '';
		if ( ! empty( $backup_id ) && wp_is_uuid( $backup_id ) && ! empty( $backup_dir ) && is_dir( $backup_dir ) && function_exists( 'asenha_site_backup_cleanup_backup_artifacts' ) ) {
			asenha_site_backup_cleanup_backup_artifacts( $backup_id, $backup_dir, true );
		}

		// Log completion with target URL
		$logger = new ASENHA_Site_Backup_Logger();
		// Get target URL from request body (preferred) or fall back to HTTP_REFERER
		$target_url = $request->get_param( 'target_url' );
		if ( empty( $target_url ) && isset( $_SERVER['HTTP_REFERER'] ) ) {
			// Fallback to HTTP_REFERER for backward compatibility
			$parsed = wp_parse_url( sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) );
			$target_url = isset( $parsed['host'] ) ? $parsed['host'] : '';
		}
		$logger->log(
			'migration',
			'completed',
			sprintf(
				/* translators: %s: target site URL */
				__( 'Migration to target site [%s] completed', 'admin-site-enhancements' ),
				$target_url ? esc_url( $target_url ) : __( 'unknown', 'admin-site-enhancements' )
			),
			array( 'package_id' => $package_id, 'target_url' => $target_url )
		);

		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'Transfer completed successfully.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * Handle transfer cancel request
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object.
	 */
	public function handle_cancel( $request ) {
		$package_id = $request->get_param( 'package_id' );

		$session = $this->transfer->get_send_session( $package_id );

		// Clean up transfer package if exists
		if ( false !== $session && is_array( $session ) ) {
			$package_meta = isset( $session['package_meta'] ) ? (string) $session['package_meta'] : '';
			$meta_suffix  = '.parts.json';
			$is_multipart = ! empty( $session['package_is_multipart'] ) || ( ! empty( $package_meta ) && $meta_suffix === substr( $package_meta, -strlen( $meta_suffix ) ) );
			if ( $is_multipart && ! empty( $package_meta ) ) {
				$this->delete_multipart_package_files( $package_meta );
			} elseif ( isset( $session['package_file'] ) && file_exists( $session['package_file'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $session['package_file'] );
			}
		}

		// Cancel the transfer
		$this->transfer->cancel_transfer( $package_id, 'send' );

		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'Transfer cancelled.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * Delete multipart package files (meta + parts).
	 *
	 * @since 8.7.0
	 *
	 * @param string $meta_path Absolute path to the metadata file.
	 * @return void
	 */
	private function delete_multipart_package_files( $meta_path ) {
		$meta_path = (string) $meta_path;
		if ( empty( $meta_path ) || ! file_exists( $meta_path ) || ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return;
		}

		$backup_dir = dirname( $meta_path );
		$multipart  = new ASENHA_Site_Backup_Multipart();
		$meta       = $multipart->read_meta_file( $meta_path );

		if ( is_array( $meta ) && ! empty( $meta['parts'] ) && is_array( $meta['parts'] ) ) {
			foreach ( $meta['parts'] as $p ) {
				if ( ! is_array( $p ) || empty( $p['name'] ) ) {
					continue;
				}
				$part_name = sanitize_file_name( (string) $p['name'] );
				if ( empty( $part_name ) ) {
					continue;
				}
				$part_path = $backup_dir . '/' . $part_name;
				// Safety: only delete within the same directory as the meta file.
				if ( file_exists( $part_path ) && 0 === strpos( realpath( $part_path ), realpath( $backup_dir ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $part_path );
				}
			}
		}

		// Finally delete the meta file itself.
		wp_delete_file( $meta_path );
	}

	/**
	 * Create a transfer package (async version)
	 *
	 * Creates a backup package specifically for transfer.
	 * This method is designed to be called from the async AJAX handler
	 * with unlimited execution time.
	 *
	 * @param string $package_id Package ID.
	 * @param array  $components Components to include.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function create_transfer_package_async( $package_id, $components ) {
		$package_state = get_transient( 'asenha_transfer_package_state_' . $package_id );
		$target_url    = is_array( $package_state ) && isset( $package_state['target_url'] ) ? (string) $package_state['target_url'] : '';

		// Determine multipart settings for this transfer (mirrors Backup tab behavior).
		$send_session          = $this->transfer->get_send_session( $package_id );
		$multipart_enabled     = ( is_array( $send_session ) && ! empty( $send_session['multipart_enabled'] ) );
		$multipart_part_bytes  = ( is_array( $send_session ) && isset( $send_session['multipart_part_bytes'] ) ) ? (int) $send_session['multipart_part_bytes'] : 0;
		$multipart_threshold_bytes = 0;
		$archive_encryption_enabled = ( is_array( $send_session ) && ! empty( $send_session['archive_encryption_enabled'] ) );
		$archive_encryption_algo = ( is_array( $send_session ) && ! empty( $send_session['archive_encryption_algo'] ) )
			? sanitize_key( (string) $send_session['archive_encryption_algo'] )
			: '';
		$archive_passphrase_required = ( is_array( $send_session ) && ! empty( $send_session['archive_passphrase_required'] ) ) || $archive_encryption_enabled;
		if ( $archive_encryption_enabled && '' === $archive_encryption_algo ) {
			$archive_encryption_algo = 'aes-256';
		}

		// Determine template settings for this transfer (mirrors Backup tab behavior).
		$template_id = ( is_array( $send_session ) && isset( $send_session['template_id'] ) ) ? sanitize_text_field( (string) $send_session['template_id'] ) : '';
		$template_pattern = ( is_array( $send_session ) && isset( $send_session['template_pattern'] ) ) ? sanitize_text_field( (string) $send_session['template_pattern'] ) : 'exclude';
		if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
			$template_pattern = 'exclude';
		}

		$included_tables = ( is_array( $send_session ) && isset( $send_session['included_tables'] ) && is_array( $send_session['included_tables'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $send_session['included_tables'] ) ) )
			: array();
		$included_wp_content_paths = ( is_array( $send_session ) && isset( $send_session['included_wp_content_paths'] ) && is_array( $send_session['included_wp_content_paths'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $send_session['included_wp_content_paths'] ) ) )
			: array();

		$excluded_tables = ( is_array( $send_session ) && isset( $send_session['excluded_tables'] ) && is_array( $send_session['excluded_tables'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $send_session['excluded_tables'] ) ) )
			: array();
		$excluded_wp_content_paths = ( is_array( $send_session ) && isset( $send_session['excluded_wp_content_paths'] ) && is_array( $send_session['excluded_wp_content_paths'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $send_session['excluded_wp_content_paths'] ) ) )
			: array();
		$db_is_complete = ( is_array( $send_session ) && isset( $send_session['db_is_complete'] ) ) ? (bool) $send_session['db_is_complete'] : true;
		if ( ! empty( $excluded_tables ) ) {
			$db_is_complete = false;
		}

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
		if ( $multipart_enabled && $multipart_part_bytes > 0 ) {
			$multipart_threshold_bytes = $multipart_part_bytes;
		}

		// Prefer reusing the same backup_id for the same package_id so we do not create
		// multiple overlapping backups when this handler is triggered more than once.
		$backup_id = is_array( $package_state ) && ! empty( $package_state['backup_id'] )
			? sanitize_text_field( (string) $package_state['backup_id'] )
			: '';
		if ( empty( $backup_id ) || ! wp_is_uuid( $backup_id ) ) {
			$backup_id = wp_generate_uuid4();

			$backup_dir = $this->helper->get_backup_directory();

			// Initialize backup state (the backup engine will overwrite/extend this).
			$backup_state = array(
				'id'           => $backup_id,
				'type'         => 'full',
				'status'       => 'running',
				'progress'     => 0,
				'started_at'   => time(),
				'current_step' => 'preparing',
				'backup_dir'   => $backup_dir,
				'template_id'  => $template_id,
				'template_pattern' => $template_pattern,
				'included_tables'  => $included_tables,
				'included_wp_content_paths' => $included_wp_content_paths,
				'excluded_tables' => $excluded_tables,
				'excluded_wp_content_paths' => $excluded_wp_content_paths,
				'db_is_complete' => (bool) $db_is_complete,
				'multipart_enabled'         => $multipart_enabled,
				'multipart_part_bytes'      => $multipart_part_bytes,
				'multipart_threshold_bytes' => $multipart_threshold_bytes,
				'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
				'archive_encryption_algo' => $archive_encryption_enabled ? $archive_encryption_algo : '',
				'archive_passphrase_required' => (bool) $archive_passphrase_required,
			);
			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			// Ensure file-based state exists immediately for hosts with unreliable object cache persistence.
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

			// Link backup_id to package_id for progress tracking.
			$this->update_package_state( $package_id, array(
				'backup_id'    => $backup_id,
				'status'       => 'running',
				'current_step' => 'backup',
				'message'      => __( 'Creating backup', 'admin-site-enhancements' ),
				'started_at'   => time(),
				'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
				'archive_encryption_algo' => $archive_encryption_enabled ? $archive_encryption_algo : '',
				'archive_passphrase_required' => (bool) $archive_passphrase_required,
			) );

			// Log migration initiation on origin site (once per package_id).
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'migration',
				'started',
				sprintf(
					/* translators: %s: target site URL */
					__( 'Migration to target site [%s] initiated', 'admin-site-enhancements' ),
					$target_url ? esc_url( $target_url ) : __( 'unknown', 'admin-site-enhancements' )
				),
				array( 'package_id' => $package_id, 'target_url' => $target_url )
			);
		}

		// Persist backup context into the send session so /transfer/complete can cleanup backup artifacts.
		$send_session = $this->transfer->get_send_session( $package_id );
		if ( false !== $send_session && is_array( $send_session ) && ! empty( $backup_id ) && wp_is_uuid( $backup_id ) ) {
			$send_session['backup_id']  = $backup_id;
			$send_session['backup_dir'] = $this->helper->get_backup_directory();
			$this->transfer->update_send_session( $package_id, $send_session );
		}

		// Kick off (or resume) the backup. The archive phase is chunked and may continue
		// in subsequent loopback requests spawned by the backup engine.
		// Ensure template exclusions are present in the backup state for this transfer.
		$current_backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $current_backup_state ) {
			$current_backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( is_array( $current_backup_state ) ) {
			$current_backup_state['template_id']              = $template_id;
			$current_backup_state['template_pattern']         = $template_pattern;
			$current_backup_state['included_tables']          = $included_tables;
			$current_backup_state['included_wp_content_paths'] = $included_wp_content_paths;
			$current_backup_state['excluded_tables']          = $excluded_tables;
			$current_backup_state['excluded_wp_content_paths'] = $excluded_wp_content_paths;
			$current_backup_state['db_is_complete']           = (bool) $db_is_complete;
			$current_backup_state['archive_encryption_enabled'] = (bool) $archive_encryption_enabled;
			$current_backup_state['archive_encryption_algo'] = $archive_encryption_enabled ? $archive_encryption_algo : '';
			$current_backup_state['archive_passphrase_required'] = (bool) $archive_passphrase_required;

			set_transient( 'asenha_backup_state_' . $backup_id, $current_backup_state, HOUR_IN_SECONDS );
			$backup_dir_for_state = ( ! empty( $current_backup_state['backup_dir'] ) && is_string( $current_backup_state['backup_dir'] ) )
				? (string) $current_backup_state['backup_dir']
				: $this->helper->get_backup_directory();
			$this->helper->save_backup_state_file( $backup_id, $current_backup_state, $backup_dir_for_state );
		}

		if ( $archive_encryption_enabled ) {
			$backup_dir_for_secret = ( is_array( $current_backup_state ) && ! empty( $current_backup_state['backup_dir'] ) )
				? (string) $current_backup_state['backup_dir']
				: $this->helper->get_backup_directory();
			$passphrase = $this->helper->get_operation_secret( $backup_id, $backup_dir_for_secret );
			if ( false === $passphrase || '' === $passphrase ) {
				$passphrase = $this->helper->get_operation_secret( $package_id, $backup_dir_for_secret );
				if ( false === $passphrase || '' === $passphrase ) {
					$this->update_package_state( $package_id, array(
						'status' => 'failed',
						'error'  => __( 'Transfer package passphrase is missing.', 'admin-site-enhancements' ),
					) );
					return new WP_Error( 'archive_passphrase_required', __( 'Transfer package passphrase is missing.', 'admin-site-enhancements' ) );
				}
				$this->helper->save_operation_secret( $backup_id, $passphrase, $backup_dir_for_secret );
			}
		}

		$backup  = new ASENHA_Site_Backup_Backup();
		$result  = $backup->process_backup( $backup_id, 'full' );

		if ( is_wp_error( $result ) ) {
			$this->update_package_state( $package_id, array(
				'status' => 'failed',
				'error'  => $result->get_error_message(),
			) );
			return $result;
		}

		// Snapshot progress from the backup state (file-first).
		$backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $backup_state ) {
			$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}

		if ( is_array( $backup_state ) ) {
			$status       = isset( $backup_state['status'] ) ? (string) $backup_state['status'] : 'running';
			$progress     = isset( $backup_state['progress'] ) ? (int) $backup_state['progress'] : 0;
			$current_step = ! empty( $backup_state['current_step'] ) ? (string) $backup_state['current_step'] : 'creating';
			$message      = ! empty( $backup_state['message'] ) ? (string) $backup_state['message'] : __( 'Creating backup', 'admin-site-enhancements' );

			$updates = array(
				'backup_id'    => $backup_id,
				'status'       => ( 'completed' === $status ) ? 'completed' : 'running',
				'progress'     => ( 'completed' === $status ) ? 100 : $progress,
				'current_step' => $current_step,
				'message'      => $message,
			);
			if ( isset( $backup_state['sub_progress'] ) ) {
				$updates['sub_progress'] = $backup_state['sub_progress'];
			}
			$this->update_package_state( $package_id, $updates );

			// When the backup is completed, bind the completed backup file as the transfer package_file.
			// This avoids renaming a partial ZIP and prevents the “2MB migration zip” issue.
			if ( 'completed' === $status ) {
			$backup_dir_from_state = ( ! empty( $backup_state['backup_dir'] ) && is_string( $backup_state['backup_dir'] ) )
				? (string) $backup_state['backup_dir']
				: $this->helper->get_backup_directory();
			$collapse_requires_passphrase = ( ! empty( $backup_state['archive_passphrase_required'] ) || ! empty( $backup_state['archive_encryption_enabled'] ) );
			$collapse_archive_passphrase  = '';
			if ( $collapse_requires_passphrase ) {
				$collapse_archive_passphrase = $this->helper->get_operation_secret( $backup_id, $backup_dir_from_state );
				if ( false === $collapse_archive_passphrase || '' === $collapse_archive_passphrase ) {
					$this->update_package_state( $package_id, array(
						'status' => 'failed',
						'error'  => __( 'Transfer package passphrase is missing.', 'admin-site-enhancements' ),
					) );
					return new WP_Error( 'archive_passphrase_required', __( 'Transfer package passphrase is missing.', 'admin-site-enhancements' ) );
				}
			}

				$backup_file = '';

			// Prefer multipart meta file if present.
			if ( ! empty( $backup_state['multipart_meta_filename'] ) && is_string( $backup_state['multipart_meta_filename'] ) ) {
				$meta_basename = $this->helper->sanitize_backup_filename_basename( (string) $backup_state['multipart_meta_filename'] );
				if ( '' !== $meta_basename ) {
					$meta_path = trailingslashit( $backup_dir_from_state ) . $meta_basename;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( file_exists( $meta_path ) ) {
						$backup_file = $meta_path;
					}
				}
			}

			if ( '' === $backup_file && ! empty( $backup_state['backup_path'] ) && is_string( $backup_state['backup_path'] ) ) {
				$backup_file = (string) $backup_state['backup_path'];
			} elseif ( '' === $backup_file && ! empty( $backup_state['filename'] ) ) {
				$backup_file = trailingslashit( $backup_dir_from_state ) . $this->helper->sanitize_backup_filename_basename( (string) $backup_state['filename'] );
				}

				// If an incremental backup was created for transfer, collapse it into a full snapshot ZIP
				// before binding it as the transfer package.
				$backup_method = isset( $backup_state['backup_method'] ) ? sanitize_key( (string) $backup_state['backup_method'] ) : 'baseline';
				if ( 'incremental' === $backup_method ) {
					$base_filename = isset( $backup_state['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $backup_state['base_filename'] ) : '';
					$target_seq    = isset( $backup_state['sequence'] ) ? max( 0, (int) $backup_state['sequence'] ) : 0;
					$template_scope_hash = isset( $backup_state['template_scope_hash'] ) ? sanitize_text_field( (string) $backup_state['template_scope_hash'] ) : '';
					$target_filename = isset( $backup_state['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $backup_state['filename'] ) : '';

					if ( '' !== $base_filename && $target_seq > 0 && '' !== $template_scope_hash && '' !== $target_filename && class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
						$index = new ASENHA_Site_Backup_Archives_Index();
						$backups = $index->get_backups();

						$incrementals = array();
						foreach ( (array) $backups as $fn => $meta ) {
							if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
								continue;
							}
							$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
							if ( 'incremental' !== $bm ) {
								continue;
							}
							$bf = isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
							if ( '' === $bf || $bf !== $base_filename ) {
								continue;
							}
							$ts = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
							if ( '' === $ts || $ts !== $template_scope_hash ) {
								continue;
							}
							$seq = isset( $meta['sequence'] ) ? (int) $meta['sequence'] : 0;
							if ( $seq <= 0 || $seq > $target_seq ) {
								continue;
							}
							$incrementals[] = array(
								'filename' => $fn,
								'sequence' => $seq,
							);
						}
						usort( $incrementals, function( $a, $b ) {
							$ai = isset( $a['sequence'] ) ? (int) $a['sequence'] : 0;
							$bi = isset( $b['sequence'] ) ? (int) $b['sequence'] : 0;
							return $ai - $bi;
						} );

						// Hard block if the chain is not contiguous up to the requested recovery point.
						$have_seq = array();
						foreach ( (array) $incrementals as $row ) {
							if ( is_array( $row ) && isset( $row['sequence'] ) ) {
								$have_seq[ (int) $row['sequence'] ] = true;
							}
						}
						for ( $s = 1; $s <= $target_seq; $s++ ) {
							if ( empty( $have_seq[ $s ] ) ) {
								throw new Exception(
									sprintf(
										/* translators: %d: missing incremental sequence number */
										__( 'Transfer failed: incremental #%d is missing. Please transfer the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ),
										(int) $s
									)
								);
							}
						}

						$chain = array( $base_filename );
						foreach ( $incrementals as $row ) {
							if ( is_array( $row ) && ! empty( $row['filename'] ) ) {
								$chain[] = (string) $row['filename'];
							}
						}

						$archive   = new ASENHA_Site_Backup_Archive();
						$multipart = class_exists( 'ASENHA_Site_Backup_Multipart' ) ? new ASENHA_Site_Backup_Multipart() : null;

						$staging_dir = trailingslashit( $backup_dir_from_state ) . 'transfer_collapse_' . sanitize_file_name( (string) $package_id );
						if ( ! is_dir( $staging_dir ) ) {
							wp_mkdir_p( $staging_dir );
						}

						$assembled = array();
						foreach ( $chain as $fn ) {
							$fn = $this->helper->sanitize_backup_filename_basename( (string) $fn );
							if ( '' === $fn ) {
								continue;
							}
							$path = trailingslashit( $backup_dir_from_state ) . $fn;
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							if ( ! file_exists( $path ) ) {
								continue;
							}
							$is_meta = ( '.parts.json' === substr( $fn, -strlen( '.parts.json' ) ) );
							if ( ! $is_meta ) {
								$assembled[ $fn ] = $path;
								continue;
							}
							if ( ! ( $multipart instanceof ASENHA_Site_Backup_Multipart ) ) {
								continue;
							}
							$zip_path = trailingslashit( $staging_dir ) . 'assembled_' . md5( $fn ) . '.zip';
							$off = 0;
							do {
								$meta = $multipart->read_meta_file( $path );
								if ( is_wp_error( $meta ) ) {
									break;
								}
								$time_budget_seconds = 30;
								$byte_budget         = 16 * 1024 * 1024; // 16MB.
								$parts_dir           = dirname( $path );
								$res = $multipart->assemble_to_zip_chunked( $meta, $parts_dir, $zip_path, $off, $time_budget_seconds, $byte_budget );
								if ( is_wp_error( $res ) ) {
									break;
								}
								$off = isset( $res['next_offset'] ) ? (int) $res['next_offset'] : $off;
								$done = ! empty( $res['done'] );
							} while ( ! $done );
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							if ( file_exists( $zip_path ) ) {
								// Defensive: ensure assembled ZIP is actually complete.
								$expected = is_array( $meta ) && isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : 0;
								$actual   = (int) filesize( $zip_path );
								if ( $expected > 0 && $actual < $expected ) {
									continue;
								}
								$assembled[ $fn ] = $zip_path;
							}
						}

						// Extract baseline then apply incrementals in order into staging.
						$excluded_prefixes = array(
							'cache/',
							'upgrade/',
							'updraft/',
							'backup/',
							'backups/',
							'wflogs/',
							'ai1wm-backups/',
							'backupwordpress/',
							'pb_backupbuddy/',
							'asenha-backups/',
							'asenha-restore-progress/',
							'asenha-migration-progress/',
						);

						$target_manifest = array();
						$tmp_manifest_dir = trailingslashit( $staging_dir ) . 'tmp_manifest';
						wp_mkdir_p( $tmp_manifest_dir );

						foreach ( $chain as $idx => $fn ) {
							$fn = $this->helper->sanitize_backup_filename_basename( (string) $fn );
							if ( '' === $fn || empty( $assembled[ $fn ] ) ) {
								continue;
							}
							$zip_path = (string) $assembled[ $fn ];

							// Apply wp-content changes.
							$ex = $archive->extract_wp_content_chunked( $zip_path, $staging_dir, 0, 1000000, 600, '', null, $collapse_archive_passphrase );
							if ( is_wp_error( $ex ) ) {
								continue;
							}

							// Apply deletion manifest for incrementals.
							if ( $idx > 0 ) {
								$del_dir = trailingslashit( $staging_dir ) . 'tmp_deleted_' . $idx;
								wp_mkdir_p( $del_dir );
								$del_res = $archive->extract_entries( $zip_path, $del_dir, array( 'deleted_files.json' ), $collapse_archive_passphrase );
								if ( ! is_wp_error( $del_res ) ) {
									$del_file = $del_dir . '/deleted_files.json';
									// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
									if ( file_exists( $del_file ) ) {
										$raw = file_get_contents( $del_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
										$list = json_decode( (string) $raw, true );
										if ( is_array( $list ) ) {
											foreach ( $list as $rel ) {
												$rel = str_replace( '\\', '/', (string) $rel );
												$rel = ltrim( $rel, '/' );
												if ( '' === $rel || preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
													continue;
												}
												foreach ( $excluded_prefixes as $pref ) {
													if ( 0 === strpos( $rel, $pref ) ) {
														continue 2;
													}
												}
												$abs = trailingslashit( $staging_dir ) . 'wp-content/' . $rel;
												// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
												if ( file_exists( $abs ) && is_file( $abs ) ) {
													wp_delete_file( $abs );
												}
											}
										}
									}
								}

								// For full packages, extract latest database.sql.
								$archive->extract_entries( $zip_path, $staging_dir, array( 'database.sql' ), $collapse_archive_passphrase );
							}

							// Capture target manifest from the final recovery point.
							if ( $fn === $target_filename ) {
								$man_res = $archive->extract_entries( $zip_path, $tmp_manifest_dir, array( 'manifest.json' ), $collapse_archive_passphrase );
								if ( ! is_wp_error( $man_res ) ) {
									$mf = $tmp_manifest_dir . '/manifest.json';
									// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
									$target_manifest = json_decode( (string) file_get_contents( $mf ), true );
								}
							}
						}

						if ( is_array( $target_manifest ) && ! empty( $target_manifest ) ) {
							$target_manifest['backup_method']   = 'baseline';
							$target_manifest['base_filename']   = '';
							$target_manifest['parent_filename'] = '';
							$target_manifest['sequence']        = 0;
							$target_manifest['delta_stats']     = array();
							$target_manifest['collapsed_from']  = array(
								'base'   => $base_filename,
								'target' => $target_filename,
								'chain'  => $chain,
							);
							$target_manifest['created_at']      = gmdate( 'Y-m-d H:i:s' );
							$manifest_out = wp_json_encode( $target_manifest, JSON_PRETTY_PRINT );
							if ( false === $manifest_out ) {
								$manifest_out = wp_json_encode( $target_manifest );
							}
							file_put_contents( trailingslashit( $staging_dir ) . 'manifest.json', (string) $manifest_out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
						}

						// Build collapsed ZIP for transfer.
						$collapsed_transfer_path = trailingslashit( $backup_dir_from_state ) . 'transfer_' . sanitize_file_name( (string) $package_id ) . '.zip';
						if ( class_exists( 'ZipArchive' ) ) {
							$zip = new ZipArchive();
							if ( true === $zip->open( $collapsed_transfer_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
								if ( $collapse_requires_passphrase ) {
									$zip->setPassword( $collapse_archive_passphrase );
								}
								$it = new RecursiveIteratorIterator(
									new RecursiveDirectoryIterator( $staging_dir, RecursiveDirectoryIterator::SKIP_DOTS )
								);
								$prefix = wp_normalize_path( trailingslashit( $staging_dir ) );
								foreach ( $it as $f ) {
									if ( ! $f->isFile() ) {
										continue;
									}
									$abs = wp_normalize_path( (string) $f->getPathname() );
									$rel = ltrim( substr( $abs, strlen( $prefix ) ), '/' );
									$rel = str_replace( '\\', '/', $rel );
									if ( '' !== $rel ) {
										$zip->addFile( $abs, $rel );
										if ( $collapse_requires_passphrase && 'manifest.json' !== (string) $rel && defined( 'ZipArchive::EM_AES_256' ) && method_exists( $zip, 'setEncryptionName' ) ) {
											$zip->setEncryptionName( $rel, ZipArchive::EM_AES_256 );
										}
									}
								}
								$zip->close();
								$backup_file = $collapsed_transfer_path;
							}
						}

						// Best-effort cleanup of staging directory.
						if ( class_exists( 'ASENHA_Site_Backup_File_Handler' ) ) {
							$fh = new ASENHA_Site_Backup_File_Handler();
							$fh->delete_directory( $staging_dir );
						}
					}
				}

				if ( ! empty( $backup_file ) && file_exists( $backup_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$chunk_size   = $this->transfer->get_chunk_size();
					$meta_suffix  = '.parts.json';
					$is_meta      = ( $meta_suffix === substr( $backup_file, -strlen( $meta_suffix ) ) );
					$file_size    = (int) filesize( $backup_file );
					$total_bytes  = $file_size;
					$is_multipart = false;

					if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
						$multipart = new ASENHA_Site_Backup_Multipart();
						$meta      = $multipart->read_meta_file( $backup_file );
						if ( is_array( $meta ) && isset( $meta['total_bytes'] ) ) {
							$total_bytes  = (int) $meta['total_bytes'];
							$is_multipart = true;
						}
					}

					$total_chunks = (int) ceil( $total_bytes / max( 1, $chunk_size ) );

					$session = $this->transfer->get_send_session( $package_id );
					if ( false !== $session && is_array( $session ) ) {
						$backup_dir_for_session = ( ! empty( $backup_state['backup_dir'] ) && is_string( $backup_state['backup_dir'] ) )
							? (string) $backup_state['backup_dir']
							: $this->helper->get_backup_directory();

						$session['total_chunks'] = $total_chunks;
						$session['total_bytes']  = $total_bytes;
						$session['package_is_multipart'] = $is_multipart;
						if ( $is_multipart ) {
							$session['package_meta'] = $backup_file;
							unset( $session['package_file'] );
						} else {
							$session['package_file'] = $backup_file;
						}
						$session['status']       = 'ready';
						$session['backup_id']    = $backup_id;
						$session['backup_dir']   = $backup_dir_for_session;
						$this->transfer->update_send_session( $package_id, $session );
					}
				}
			}
		}

		// Note: Do NOT rename or delete any files here. Readiness is derived from the completed backup state.
		return true;
	}

	/**
	 * Attempt to reconstruct package creation state from the file-backed send session.
	 *
	 * Some environments use a non-persistent or non-shared object cache, which can cause the
	 * `asenha_transfer_package_state_{package_id}` transient to disappear mid-transfer. When that
	 * happens, the source must NOT assume package creation has not started (or it may spawn a
	 * duplicate backup/archive).
	 *
	 * @param string $package_id  Transfer package ID.
	 * @param array  $send_session Transfer send session data (already file-backed).
	 * @return array|false Recovered package state array, or false if not recoverable.
	 */
	private function maybe_recover_package_state_from_send_session( $package_id, $send_session ) {
		if ( ! is_array( $send_session ) ) {
			return false;
		}

		$backup_id = ! empty( $send_session['backup_id'] ) ? sanitize_text_field( (string) $send_session['backup_id'] ) : '';
		if ( empty( $backup_id ) || ! wp_is_uuid( $backup_id ) ) {
			return false;
		}

		$backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $backup_state ) {
			$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}

		$progress     = 0;
		$current_step = 'creating';
		$message      = __( 'Creating backup package', 'admin-site-enhancements' );
		$sub_progress = array();

		if ( is_array( $backup_state ) ) {
			$progress     = isset( $backup_state['progress'] ) ? (int) $backup_state['progress'] : 0;
			$current_step = ! empty( $backup_state['current_step'] ) ? (string) $backup_state['current_step'] : 'creating';
			$message      = ! empty( $backup_state['message'] ) ? (string) $backup_state['message'] : $message;

			if ( isset( $backup_state['sub_progress'] ) && is_array( $backup_state['sub_progress'] ) ) {
				$sub_progress = $backup_state['sub_progress'];
			}
		}

		$package_state = array(
			'status'       => 'running',
			'backup_id'     => $backup_id,
			'progress'      => $progress,
			'current_step'  => $current_step,
			'message'       => $message,
			'recovered'     => true,
			'recovered_at'  => time(),
		);

		if ( ! empty( $sub_progress ) ) {
			$package_state['sub_progress'] = $sub_progress;
		}

		set_transient( 'asenha_transfer_package_state_' . $package_id, $package_state, HOUR_IN_SECONDS );

		return $package_state;
	}

	/**
	 * Update package creation state
	 *
	 * @param string $package_id Package ID.
	 * @param array  $updates    State updates to merge.
	 */
	private function update_package_state( $package_id, $updates ) {
		$state = get_transient( 'asenha_transfer_package_state_' . $package_id );
		if ( false === $state ) {
			$state = array();
		}
		$state = array_merge( $state, $updates );
		set_transient( 'asenha_transfer_package_state_' . $package_id, $state, HOUR_IN_SECONDS );
	}
}

