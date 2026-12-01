<?php
/**
 * Site Backup Storage REST API
 *
 * Provides REST API endpoints for \"storage site\" operations used by origin sites:
 * - Connect (discover storage base URL)
 * - Receive (pull an artifact from origin into storage, resumable)
 * - Delete (delete stored artifacts for an origin)
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Storage_API
 */
class ASENHA_Site_Backup_Storage_API {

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
	 * Initialize.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/storage/connect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_connect' ),
				'permission_callback' => array( $this, 'validate_storage_permission' ),
				'args'                => array(
					'origin_secret_key' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'origin_site_url' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
					'origin_content_url' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/storage/receive',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_receive' ),
				'permission_callback' => array( $this, 'validate_storage_permission' ),
				'args'                => array(
					'origin_secret_key' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source_url' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
					'artifact_basename' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'note' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'wp_kses_post',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/storage/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_delete' ),
				'permission_callback' => array( $this, 'validate_storage_permission' ),
				'args'                => array(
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
	 * Validate request authentication for storage endpoints.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function validate_storage_permission( $request ) {
		// Require HTTPS unless localhost.
		if ( ! is_ssl() && ! $this->helper->is_localhost() ) {
			return new WP_Error(
				'https_required',
				__( 'HTTPS is required for storage operations. Please ensure your site uses HTTPS.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		$secret = $request->get_param( 'origin_secret_key' );
		$secret = sanitize_text_field( (string) $secret );
		if ( '' === $secret ) {
			return new WP_Error( 'missing_credentials', __( 'Missing origin secret key.', 'admin-site-enhancements' ), array( 'status' => 401 ) );
		}

		$origin = $this->find_origin_by_secret_key( $secret );
		if ( false === $origin ) {
			return new WP_Error( 'invalid_credentials', __( 'Invalid origin secret key.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Handle storage connect request.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_connect( $request ) {
		$secret = sanitize_text_field( (string) $request->get_param( 'origin_secret_key' ) );
		$origin = $this->find_origin_by_secret_key( $secret );
		if ( false === $origin ) {
			return new WP_Error( 'invalid_credentials', __( 'Invalid origin secret key.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		// Optional origin URL check (host must match stored origin host).
		$provided_origin_url = $request->get_param( 'origin_site_url' );
		$provided_origin_url = esc_url_raw( (string) $provided_origin_url );
		if ( '' !== $provided_origin_url ) {
			$provided_origin_url = untrailingslashit( $provided_origin_url );
			$prov = wp_parse_url( $provided_origin_url );
			$stored = wp_parse_url( (string) $origin['origin_site_url'] );
			$prov_host = is_array( $prov ) && isset( $prov['host'] ) ? strtolower( (string) $prov['host'] ) : '';
			$stored_host = is_array( $stored ) && isset( $stored['host'] ) ? strtolower( (string) $stored['host'] ) : '';
			if ( '' !== $prov_host && '' !== $stored_host && $prov_host !== $stored_host ) {
				return new WP_Error( 'origin_mismatch', __( 'Origin site URL does not match this secret key.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
			}
		}

		/*
		 * Record an allowlist of origin hosts for SSRF protection.
		 *
		 * Some sites serve wp-content from a different host (CDN/subdomain). We allow the origin to
		 * provide an optional content URL at connect time and store its host as an allowed source_url host.
		 */
		$allowed_hosts = array();
		$stored = wp_parse_url( (string) $origin['origin_site_url'] );
		$stored_host = is_array( $stored ) && isset( $stored['host'] ) ? strtolower( (string) $stored['host'] ) : '';
		if ( '' !== $stored_host ) {
			$allowed_hosts[] = $stored_host;
		}

		$provided_content_url = $request->get_param( 'origin_content_url' );
		$provided_content_url = esc_url_raw( (string) $provided_content_url );
		if ( '' !== $provided_content_url ) {
			$provided_content_url = untrailingslashit( $provided_content_url );
			$pc = wp_parse_url( $provided_content_url );
			$pc_host = is_array( $pc ) && isset( $pc['host'] ) ? strtolower( (string) $pc['host'] ) : '';
			if ( '' !== $pc_host ) {
				$allowed_hosts[] = $pc_host;
			}
		}

		$allowed_hosts = array_values( array_unique( array_filter( $allowed_hosts ) ) );
		if ( ! empty( $allowed_hosts ) && ! empty( $origin['origin_id'] ) ) {
			$this->update_origin_allowed_hosts( (string) $origin['origin_id'], $allowed_hosts );
		}

		$subdir = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';
		if ( '' === $subdir ) {
			$shortid = substr( str_replace( '-', '', (string) $origin['origin_id'] ), 0, 8 );
			$subdir  = 'origin-' . $shortid;
		}

		$dir = $this->helper->ensure_storage_origin_directory( $subdir );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$hash = $this->helper->get_or_create_storage_hash();
		$rel  = 'asenha-storage-' . $hash . '/' . $subdir;
		$base = content_url( '/' . $rel );

		return rest_ensure_response(
			array(
				'origin_id'         => (string) $origin['origin_id'],
				'storage_rel_path'  => (string) $rel,
				'storage_base_url'  => (string) $base,
			)
		);
	}

	/**
	 * Persist allowed source hosts for an origin record (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $origin_id Origin ID.
	 * @param array  $hosts     Allowed hostnames.
	 * @return void
	 */
	private function update_origin_allowed_hosts( $origin_id, $hosts ) {
		$origin_id = sanitize_text_field( (string) $origin_id );
		$hosts     = is_array( $hosts ) ? $hosts : array();
		if ( '' === $origin_id || empty( $hosts ) ) {
			return;
		}

		$clean = array();
		foreach ( $hosts as $h ) {
			$h = strtolower( trim( (string) $h ) );
			if ( '' !== $h ) {
				$clean[] = $h;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		if ( empty( $clean ) ) {
			return;
		}

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			return;
		}
		if ( empty( $options['site_backup']['storage']['origins'] ) || ! is_array( $options['site_backup']['storage']['origins'] ) ) {
			return;
		}

		$changed = false;
		foreach ( $options['site_backup']['storage']['origins'] as $i => $o ) {
			if ( ! is_array( $o ) || empty( $o['origin_id'] ) ) {
				continue;
			}
			if ( (string) $o['origin_id'] !== $origin_id ) {
				continue;
			}
			$options['site_backup']['storage']['origins'][ $i ]['allowed_hosts'] = $clean;
			$options['site_backup']['storage']['origins'][ $i ]['updated_at'] = time();
			$changed = true;
			break;
		}

		if ( $changed ) {
			update_option( ASENHA_SLUG_U . '_extra', $options );
		}
	}

	/**
	 * Handle receive request (one resumable step).
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_receive( $request ) {
		$secret = sanitize_text_field( (string) $request->get_param( 'origin_secret_key' ) );
		$origin = $this->find_origin_by_secret_key( $secret );
		if ( false === $origin ) {
			return new WP_Error( 'invalid_credentials', __( 'Invalid origin secret key.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$source_url = esc_url_raw( (string) $request->get_param( 'source_url' ) );
		$artifact   = $this->helper->sanitize_backup_filename_basename( (string) $request->get_param( 'artifact_basename' ) );
		if ( '' === $source_url || '' === $artifact ) {
			return new WP_Error( 'invalid_args', __( 'Invalid receive parameters.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}
		if (
			! preg_match( '/\\.zip$/i', $artifact )
			&& ! preg_match( '/\\.parts\\.json$/i', $artifact )
			&& ! preg_match( '/\\.part\\d+$/i', $artifact )
		) {
			return new WP_Error( 'invalid_artifact', __( 'Invalid artifact filename.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		// SSRF mitigation: restrict source_url host to registered allowlist for this origin.
		$src = wp_parse_url( $source_url );
		$src_host = is_array( $src ) && isset( $src['host'] ) ? strtolower( (string) $src['host'] ) : '';

		$allowed_hosts = array();
		if ( isset( $origin['allowed_hosts'] ) && is_array( $origin['allowed_hosts'] ) ) {
			foreach ( $origin['allowed_hosts'] as $h ) {
				$h = strtolower( trim( (string) $h ) );
				if ( '' !== $h ) {
					$allowed_hosts[] = $h;
				}
			}
		}
		if ( empty( $allowed_hosts ) ) {
			$stored = wp_parse_url( (string) $origin['origin_site_url'] );
			$stored_host = is_array( $stored ) && isset( $stored['host'] ) ? strtolower( (string) $stored['host'] ) : '';
			if ( '' !== $stored_host ) {
				$allowed_hosts[] = $stored_host;
			}
		}
		$allowed_hosts = array_values( array_unique( array_filter( $allowed_hosts ) ) );

		if ( '' === $src_host || empty( $allowed_hosts ) || ! in_array( $src_host, $allowed_hosts, true ) ) {
			return new WP_Error( 'origin_host_mismatch', __( 'Source URL host does not match the registered origin site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$src_path = is_array( $src ) && isset( $src['path'] ) ? (string) $src['path'] : '';
		$src_base = $this->helper->sanitize_backup_filename_basename( wp_basename( $src_path ) );
		if ( '' !== $src_base && $src_base !== $artifact ) {
			return new WP_Error( 'artifact_mismatch', __( 'Artifact filename does not match source URL.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$receiver = class_exists( 'ASENHA_Site_Backup_Storage_Receiver' ) ? new ASENHA_Site_Backup_Storage_Receiver() : null;
		if ( ! ( $receiver instanceof ASENHA_Site_Backup_Storage_Receiver ) ) {
			return new WP_Error( 'receiver_unavailable', __( 'Storage receiver is unavailable.', 'admin-site-enhancements' ), array( 'status' => 500 ) );
		}

		$note = $request->get_param( 'note' );
		$note = is_string( $note ) ? $this->normalize_storage_backup_note_for_storage( $note ) : '';

		$res = $receiver->receive_artifact_step( $origin, $source_url, $artifact );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		// Update storage archives index when the logical archive is received (zip or meta).
		if ( is_array( $res ) && ! empty( $res['status'] ) && 'completed' === (string) $res['status'] ) {
			$this->update_storage_archives_index_for_received_artifact( $origin, $artifact, $note );
		}

		return rest_ensure_response( $res );
	}

	/**
	 * Handle delete request.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_delete( $request ) {
		$secret = sanitize_text_field( (string) $request->get_param( 'origin_secret_key' ) );
		$origin = $this->find_origin_by_secret_key( $secret );
		if ( false === $origin ) {
			return new WP_Error( 'invalid_credentials', __( 'Invalid origin secret key.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$filename = $this->helper->sanitize_backup_filename_basename( (string) $request->get_param( 'filename' ) );
		if ( '' === $filename ) {
			return new WP_Error( 'invalid_args', __( 'Invalid filename.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/\\.zip$/i', $filename ) && ! preg_match( '/\\.parts\\.json$/i', $filename ) ) {
			return new WP_Error( 'invalid_args', __( 'Invalid filename.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$subdir = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';
		if ( '' === $subdir ) {
			$shortid = substr( str_replace( '-', '', (string) $origin['origin_id'] ), 0, 8 );
			$subdir  = 'origin-' . $shortid;
		}
		$origin_dir = $this->helper->ensure_storage_origin_directory( $subdir );
		if ( is_wp_error( $origin_dir ) ) {
			return $origin_dir;
		}
		$origin_dir = (string) $origin_dir;

		$deleted = array();
		$missing = array();

		$is_meta = (bool) preg_match( '/\\.parts\\.json$/i', $filename );
		if ( $is_meta ) {
			$meta_path = trailingslashit( $origin_dir ) . $filename;
			$parts = array();
			if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) && file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$multipart = new ASENHA_Site_Backup_Multipart();
				$meta      = $multipart->read_meta_file( $meta_path );
				if ( is_array( $meta ) && ! empty( $meta['parts'] ) && is_array( $meta['parts'] ) ) {
					$parts = $meta['parts'];
				}
			}
			foreach ( (array) $parts as $p ) {
				if ( ! is_array( $p ) || empty( $p['name'] ) ) {
					continue;
				}
				$pn = $this->helper->sanitize_backup_filename_basename( (string) $p['name'] );
				if ( '' === $pn ) {
					continue;
				}
				$pp = trailingslashit( $origin_dir ) . $pn;
				if ( file_exists( $pp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $pp );
					if ( ! file_exists( $pp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						$deleted[] = $pn;
					}
				} else {
					$missing[] = $pn;
				}
			}
			if ( file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $meta_path );
				if ( ! file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$deleted[] = $filename;
				}
			} else {
				$missing[] = $filename;
			}
		} else {
			$zip_path = trailingslashit( $origin_dir ) . $filename;
			if ( file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $zip_path );
				if ( ! file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$deleted[] = $filename;
				}
			} else {
				$missing[] = $filename;
			}
		}

		$this->remove_storage_archives_index_entry( $origin, $filename );

		return rest_ensure_response(
			array(
				'deleted'           => true,
				'deleted_artifacts' => array_values( array_unique( $deleted ) ),
				'missing_artifacts' => array_values( array_unique( $missing ) ),
			)
		);
	}

	/**
	 * Find an origin record by secret key.
	 *
	 * @since 8.7.0
	 *
	 * @param string $secret_key Secret key.
	 * @return array|false Origin record or false.
	 */
	private function find_origin_by_secret_key( $secret_key ) {
		$secret_key = (string) $secret_key;
		if ( '' === $secret_key ) {
			return false;
		}

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			return false;
		}
		if ( empty( $options['site_backup']['storage']['origins'] ) || ! is_array( $options['site_backup']['storage']['origins'] ) ) {
			return false;
		}

		$crypto = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( ASENHA_SLUG_U . '_extra' ) : null;
		foreach ( (array) $options['site_backup']['storage']['origins'] as $o ) {
			if ( ! is_array( $o ) || empty( $o['origin_id'] ) || empty( $o['origin_site_url'] ) ) {
				continue;
			}
			$payload = isset( $o['secret_payload'] ) && is_array( $o['secret_payload'] ) ? $o['secret_payload'] : array();
			$plain   = '';
			if ( $crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$plain = $crypto->decrypt_secret( $payload );
			} elseif ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ) {
				$plain = (string) $payload['plaintext'];
			}
			if ( '' !== $plain && hash_equals( (string) $plain, (string) $secret_key ) ) {
				return $o;
			}
		}

		return false;
	}

	/**
	 * Record a received artifact into storage archives index (best-effort).
	 *
	 * Only records the logical archive files (zip or meta).
	 *
	 * @since 8.7.0
	 *
	 * @param array  $origin   Origin record.
	 * @param string $artifact Artifact basename received.
	 * @param string $note     Optional backup note from origin site.
	 * @return void
	 */
	private function update_storage_archives_index_for_received_artifact( $origin, $artifact, $note = '' ) {
		$origin   = is_array( $origin ) ? $origin : array();
		$origin_id = isset( $origin['origin_id'] ) ? sanitize_text_field( (string) $origin['origin_id'] ) : '';
		$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
		if ( '' === $origin_id || '' === $artifact ) {
			return;
		}

		$is_zip  = (bool) preg_match( '/\\.zip$/i', $artifact );
		$is_meta = (bool) preg_match( '/\\.parts\\.json$/i', $artifact );
		if ( ! $is_zip && ! $is_meta ) {
			return;
		}

		$subdir = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';
		if ( '' === $subdir ) {
			$shortid = substr( str_replace( '-', '', (string) $origin_id ), 0, 8 );
			$subdir  = 'origin-' . $shortid;
		}
		$origin_dir = $this->helper->ensure_storage_origin_directory( $subdir );
		if ( is_wp_error( $origin_dir ) ) {
			return;
		}
		$origin_dir = (string) $origin_dir;
		$path = trailingslashit( $origin_dir ) . $artifact;
		if ( ! file_exists( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return;
		}

		$entry = array(
			'filename'    => $artifact,
			'size'        => (int) filesize( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			'created_at'  => (int) filemtime( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			'is_multipart'=> false,
			'artifacts'   => array( $artifact ),
			'multipart_parts' => array(),
		);

		if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $path );
			if ( is_array( $meta ) ) {
				$entry['is_multipart'] = true;
				$entry['size']         = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : $entry['size'];
				$parts = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();
				$clean_parts = array();
				$artifacts   = array( $artifact );
				foreach ( (array) $parts as $p ) {
					if ( ! is_array( $p ) || empty( $p['name'] ) ) {
						continue;
					}
					$pn = $this->helper->sanitize_backup_filename_basename( (string) $p['name'] );
					if ( '' === $pn ) {
						continue;
					}
					$pi = isset( $p['index'] ) ? (int) $p['index'] : 0;
					$ps = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
					$clean_parts[] = array(
						'index' => $pi,
						'name'  => $pn,
						'size'  => $ps,
					);
					$artifacts[] = $pn;
				}
				$entry['multipart_parts'] = $clean_parts;
				$entry['artifacts']       = array_values( array_unique( array_filter( $artifacts ) ) );
			}
		}

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		if ( ! isset( $options['site_backup']['storage'] ) || ! is_array( $options['site_backup']['storage'] ) ) {
			$options['site_backup']['storage'] = array();
		}
		if ( ! isset( $options['site_backup']['storage']['archives_index'] ) || ! is_array( $options['site_backup']['storage']['archives_index'] ) ) {
			$options['site_backup']['storage']['archives_index'] = array();
		}
		if ( ! isset( $options['site_backup']['storage']['archives_index'][ $origin_id ] ) || ! is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ] ) ) {
			$options['site_backup']['storage']['archives_index'][ $origin_id ] = array();
		}
		if ( ! isset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] ) || ! is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] ) ) {
			$options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] = array();
		}

		$existing_entry = isset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $artifact ] )
			&& is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $artifact ] )
			? $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $artifact ]
			: array();
		$note = $this->normalize_storage_backup_note_for_storage( $note );
		if ( $this->storage_backup_note_is_nonempty( $note ) ) {
			$entry['note'] = $note;
		} elseif ( isset( $existing_entry['note'] ) && $this->storage_backup_note_is_nonempty( (string) $existing_entry['note'] ) ) {
			$entry['note'] = $this->normalize_storage_backup_note_for_storage( (string) $existing_entry['note'] );
		}

		$options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $artifact ] = $entry;
		update_option( ASENHA_SLUG_U . '_extra', $options );
	}

	/**
	 * Get storage archives index entry for an origin + filename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $origin_id Origin ID.
	 * @param string $filename  Baseline filename.
	 * @return array
	 */
	public function get_storage_archive_index_entry( $origin_id, $filename ) {
		$origin_id = sanitize_text_field( (string) $origin_id );
		$filename  = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $origin_id || '' === $filename ) {
			return array();
		}

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			return array();
		}

		$entry = isset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $filename ] )
			&& is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $filename ] )
			? $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $filename ]
			: array();

		return is_array( $entry ) ? $entry : array();
	}

	/**
	 * Whether a storage backup note string contains displayable content.
	 *
	 * @since 8.7.0
	 *
	 * @param string $note Note HTML.
	 * @return bool
	 */
	public function storage_backup_note_is_nonempty( $note ) {
		return '' !== trim( wp_strip_all_tags( (string) $note ) );
	}

	/**
	 * Normalize storage backup note HTML for storage.
	 *
	 * @since 8.7.0
	 *
	 * @param string $note Raw note content.
	 * @return string Sanitized note HTML.
	 */
	public function normalize_storage_backup_note_for_storage( $note ) {
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			return $index->normalize_backup_note_for_storage( $note );
		}

		$note = wp_kses_post( (string) $note );
		if ( ! $this->storage_backup_note_is_nonempty( $note ) ) {
			return '';
		}

		if ( ! preg_match( '/<(p|div|ul|ol|li|h[1-6]|blockquote|table)\b/i', $note ) ) {
			$note = wpautop( $note );
		}

		return $note;
	}

	/**
	 * Format storage backup note for read-only display.
	 *
	 * @since 8.7.0
	 *
	 * @param string $note Raw or stored note content.
	 * @return string Sanitized note HTML for display.
	 */
	public function format_storage_backup_note_for_display( $note ) {
		return $this->normalize_storage_backup_note_for_storage( $note );
	}

	/**
	 * Get the note for a storage baseline archive.
	 *
	 * @since 8.7.0
	 *
	 * @param string $origin_id Origin ID.
	 * @param string $filename  Baseline filename.
	 * @return string
	 */
	public function get_storage_backup_note( $origin_id, $filename ) {
		$entry = $this->get_storage_archive_index_entry( $origin_id, $filename );
		return isset( $entry['note'] ) ? (string) $entry['note'] : '';
	}

	/**
	 * Resolve per-chain note for a storage archive row.
	 *
	 * @since 8.7.0
	 *
	 * @param string $origin_id Origin ID.
	 * @param array  $file_row  Archive row.
	 * @return string
	 */
	public function resolve_storage_chain_note( $origin_id, $file_row ) {
		$file_row = is_array( $file_row ) ? $file_row : array();
		$baseline = isset( $file_row['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file_row['filename'] ) : '';
		$method   = isset( $file_row['backup_method'] ) ? sanitize_key( (string) $file_row['backup_method'] ) : '';

		if ( 'incremental' === $method && ! empty( $file_row['base_filename'] ) ) {
			$baseline = $this->helper->sanitize_backup_filename_basename( (string) $file_row['base_filename'] );
		}

		if ( '' === $baseline ) {
			return '';
		}

		return $this->get_storage_backup_note( $origin_id, $baseline );
	}

	/**
	 * Resolve baseline filename that owns a storage chain note.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file_row Archive row.
	 * @return string
	 */
	public function resolve_storage_chain_note_baseline_filename( $file_row ) {
		$file_row = is_array( $file_row ) ? $file_row : array();
		$baseline = isset( $file_row['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file_row['filename'] ) : '';
		$method   = isset( $file_row['backup_method'] ) ? sanitize_key( (string) $file_row['backup_method'] ) : '';

		if ( 'incremental' === $method && ! empty( $file_row['base_filename'] ) ) {
			$baseline = $this->helper->sanitize_backup_filename_basename( (string) $file_row['base_filename'] );
		}

		return $baseline;
	}

	/**
	 * Update or clear a storage baseline archive note.
	 *
	 * @since 8.7.0
	 *
	 * @param string $origin_id         Origin ID.
	 * @param string $baseline_filename Baseline filename.
	 * @param string $note              Note HTML.
	 * @return bool
	 */
	public function update_storage_backup_note( $origin_id, $baseline_filename, $note ) {
		$origin_id         = sanitize_text_field( (string) $origin_id );
		$baseline_filename = $this->helper->sanitize_backup_filename_basename( (string) $baseline_filename );
		if ( '' === $origin_id || '' === $baseline_filename ) {
			return false;
		}

		$note = $this->normalize_storage_backup_note_for_storage( $note );

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		if ( ! isset( $options['site_backup']['storage'] ) || ! is_array( $options['site_backup']['storage'] ) ) {
			$options['site_backup']['storage'] = array();
		}
		if ( ! isset( $options['site_backup']['storage']['archives_index'] ) || ! is_array( $options['site_backup']['storage']['archives_index'] ) ) {
			$options['site_backup']['storage']['archives_index'] = array();
		}
		if ( ! isset( $options['site_backup']['storage']['archives_index'][ $origin_id ] ) || ! is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ] ) ) {
			$options['site_backup']['storage']['archives_index'][ $origin_id ] = array();
		}
		if ( ! isset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] ) || ! is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] ) ) {
			$options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] = array();
		}

		$entry = isset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $baseline_filename ] )
			&& is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $baseline_filename ] )
			? $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $baseline_filename ]
			: array();

		if ( empty( $entry ) ) {
			$entry = array(
				'filename'   => $baseline_filename,
				'size'       => 0,
				'created_at' => time(),
			);
		}

		$entry['note'] = $note;
		$options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $baseline_filename ] = $entry;
		update_option( ASENHA_SLUG_U . '_extra', $options );

		return true;
	}

	/**
	 * Remove a storage archives index entry (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param array  $origin   Origin record.
	 * @param string $filename Archive filename (zip or meta).
	 * @return void
	 */
	private function remove_storage_archives_index_entry( $origin, $filename ) {
		$origin   = is_array( $origin ) ? $origin : array();
		$origin_id = isset( $origin['origin_id'] ) ? sanitize_text_field( (string) $origin['origin_id'] ) : '';
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $origin_id || '' === $filename ) {
			return;
		}

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			return;
		}
		if ( empty( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] ) || ! is_array( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'] ) ) {
			return;
		}

		if ( isset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $filename ] ) ) {
			unset( $options['site_backup']['storage']['archives_index'][ $origin_id ]['by_backup'][ $filename ] );
			update_option( ASENHA_SLUG_U . '_extra', $options );
		}
	}
}

