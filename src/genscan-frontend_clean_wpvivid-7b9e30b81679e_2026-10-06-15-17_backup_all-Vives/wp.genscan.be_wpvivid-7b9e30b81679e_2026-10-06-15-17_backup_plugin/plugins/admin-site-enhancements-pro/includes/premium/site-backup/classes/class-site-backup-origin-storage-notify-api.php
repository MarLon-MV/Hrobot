<?php
/**
 * Site Backup Origin Storage Notify API
 *
 * REST endpoint on the origin site used by a storage site to notify that a stored
 * archive has been deleted, so the origin can update its local archives index.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Origin_Storage_Notify_API
 */
class ASENHA_Site_Backup_Origin_Storage_Notify_API {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	private $namespace = 'asenha/v1';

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
	 * Init.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/storage/notify-deleted',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_notify_deleted' ),
				'permission_callback' => array( $this, 'validate_permission' ),
				'args'                => array(
					'storage_site_url' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
					'storage_origin_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'origin_secret_key' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'filename' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Validate request permission (secret-key based).
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function validate_permission( $request ) {
		// Require HTTPS unless localhost.
		if ( ! is_ssl() && ! $this->helper->is_localhost() ) {
			return new WP_Error( 'https_required', __( 'HTTPS is required for storage notifications.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			return new WP_Error( 'locations_unavailable', __( 'Locations manager is not available.', 'admin-site-enhancements' ), array( 'status' => 500 ) );
		}

		$storage_site_url = esc_url_raw( (string) $request->get_param( 'storage_site_url' ) );
		$storage_site_url = untrailingslashit( $storage_site_url );
		$storage_origin_id = sanitize_text_field( (string) $request->get_param( 'storage_origin_id' ) );
		$origin_secret_key = sanitize_text_field( (string) $request->get_param( 'origin_secret_key' ) );
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $request->get_param( 'filename' ) );

		if ( '' === $storage_site_url || '' === $storage_origin_id || '' === $origin_secret_key || '' === $filename ) {
			return new WP_Error( 'invalid_args', __( 'Invalid notification parameters.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}
		if ( ! wp_is_uuid( $storage_origin_id ) ) {
			return new WP_Error( 'invalid_args', __( 'Invalid origin id.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/\\.zip$/i', $filename ) && ! preg_match( '/\\.parts\\.json$/i', $filename ) ) {
			return new WP_Error( 'invalid_args', __( 'Invalid filename.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$raw = $locations->get_locations();
		$remotes = isset( $raw['remotes'] ) && is_array( $raw['remotes'] ) ? $raw['remotes'] : array();

		foreach ( (array) $remotes as $remote ) {
			if ( ! is_array( $remote ) || empty( $remote['id'] ) || empty( $remote['type'] ) || 'wp_site' !== (string) $remote['type'] ) {
				continue;
			}
			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$site_url = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
			$site_url = untrailingslashit( $site_url );
			$oid      = isset( $cfg['storage_origin_id'] ) ? sanitize_text_field( (string) $cfg['storage_origin_id'] ) : '';
			if ( '' === $site_url || '' === $oid ) {
				continue;
			}
			if ( $site_url !== $storage_site_url || $oid !== $storage_origin_id ) {
				continue;
			}

			$plain = $locations->get_wp_site_secret_plaintext( (string) $remote['id'] );
			if ( '' !== $plain && hash_equals( (string) $plain, (string) $origin_secret_key ) ) {
				return true;
			}
		}

		return new WP_Error( 'invalid_credentials', __( 'Invalid notification credentials.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
	}

	/**
	 * Handle notification: mark archive absent from matching wp_site location(s).
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_notify_deleted( $request ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return new WP_Error( 'unavailable', __( 'Required components are not available.', 'admin-site-enhancements' ), array( 'status' => 500 ) );
		}

		$storage_site_url = esc_url_raw( (string) $request->get_param( 'storage_site_url' ) );
		$storage_site_url = untrailingslashit( $storage_site_url );
		$storage_origin_id = sanitize_text_field( (string) $request->get_param( 'storage_origin_id' ) );
		$origin_secret_key = sanitize_text_field( (string) $request->get_param( 'origin_secret_key' ) );
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $request->get_param( 'filename' ) );

		$locations = new ASENHA_Site_Backup_Locations();
		$raw = $locations->get_locations();
		$remotes = isset( $raw['remotes'] ) && is_array( $raw['remotes'] ) ? $raw['remotes'] : array();

		$matched = array();
		foreach ( (array) $remotes as $remote ) {
			if ( ! is_array( $remote ) || empty( $remote['id'] ) || empty( $remote['type'] ) || 'wp_site' !== (string) $remote['type'] ) {
				continue;
			}
			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$site_url = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
			$site_url = untrailingslashit( $site_url );
			$oid      = isset( $cfg['storage_origin_id'] ) ? sanitize_text_field( (string) $cfg['storage_origin_id'] ) : '';
			if ( $site_url !== $storage_site_url || $oid !== $storage_origin_id ) {
				continue;
			}
			$plain = $locations->get_wp_site_secret_plaintext( (string) $remote['id'] );
			if ( '' !== $plain && hash_equals( (string) $plain, (string) $origin_secret_key ) ) {
				$matched[] = (string) $remote['id'];
			}
		}

		if ( empty( $matched ) ) {
			return new WP_Error( 'not_found', __( 'No matching remote location found.', 'admin-site-enhancements' ), array( 'status' => 404 ) );
		}

		$index = new ASENHA_Site_Backup_Archives_Index();
		$backup_id_for_secret = '';
		$by_backup_before     = $index->get_backups();
		if ( isset( $by_backup_before[ $filename ] ) && is_array( $by_backup_before[ $filename ] ) && ! empty( $by_backup_before[ $filename ]['backup_id'] ) ) {
			$backup_id_for_secret = sanitize_text_field( (string) $by_backup_before[ $filename ]['backup_id'] );
		}

		foreach ( $matched as $location_id ) {
			$index->record_backup_absent_from_location( $location_id, $filename );
		}

		$remaining_locations = array();
		$by_backup_after     = $index->get_backups();
		if ( isset( $by_backup_after[ $filename ] ) && is_array( $by_backup_after[ $filename ] ) ) {
			$entry_locations = isset( $by_backup_after[ $filename ]['locations'] ) && is_array( $by_backup_after[ $filename ]['locations'] )
				? $by_backup_after[ $filename ]['locations']
				: array();
			foreach ( $entry_locations as $entry_location_id => $present ) {
				$entry_location_id = sanitize_text_field( (string) $entry_location_id );
				if ( '' !== $entry_location_id && ! empty( $present ) ) {
					$remaining_locations[] = $entry_location_id;
				}
			}
			$remaining_locations = array_values( array_unique( $remaining_locations ) );
		}

		if ( empty( $remaining_locations ) && '' !== $backup_id_for_secret && wp_is_uuid( $backup_id_for_secret ) ) {
			$this->helper->delete_operation_secret( $backup_id_for_secret, $this->helper->get_backup_directory() );
		}

		return rest_ensure_response(
			array(
				'updated'      => true,
				'locations'    => $matched,
				'filename'     => $filename,
			)
		);
	}
}

