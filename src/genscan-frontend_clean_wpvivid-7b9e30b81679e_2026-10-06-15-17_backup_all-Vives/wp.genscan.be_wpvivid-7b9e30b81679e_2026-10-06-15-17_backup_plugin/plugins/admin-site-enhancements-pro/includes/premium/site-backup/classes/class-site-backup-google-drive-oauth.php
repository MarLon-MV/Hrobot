<?php
/**
 * Site Backup Google Drive OAuth Handlers
 *
 * Handles OAuth 2.0 connect/callback/disconnect for Google Drive remote locations.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Google_Drive_OAuth
 */
class ASENHA_Site_Backup_Google_Drive_OAuth {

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
		$this->helper = class_exists( 'ASENHA_Site_Backup_Helper' ) ? new ASENHA_Site_Backup_Helper() : null;
	}

	/**
	 * Initialize handlers.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_post_asenha_site_backup_gdrive_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_asenha_site_backup_gdrive_callback', array( $this, 'handle_callback' ) );
		add_action( 'admin_post_asenha_site_backup_gdrive_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_asenha_site_backup_gdrive_reset_folder', array( $this, 'handle_reset_folder' ) );
	}

	/**
	 * Start OAuth connect flow.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function handle_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$this->verify_nonce_or_die();

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_die( esc_html__( 'Remote locations are not available.', 'admin-site-enhancements' ) );
		}

		$location_id = isset( $_GET['location_id'] ) ? sanitize_text_field( wp_unslash( $_GET['location_id'] ) ) : '';
		if ( '' === $location_id ) {
			wp_die( esc_html__( 'Invalid request.', 'admin-site-enhancements' ) );
		}

		if ( $this->helper instanceof ASENHA_Site_Backup_Helper && $this->helper->is_localhost() ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_localhost_blocked', $location_id );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$remote    = $locations->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'google_drive' !== (string) $remote['type'] ) {
			wp_die( esc_html__( 'Google Drive location not found.', 'admin-site-enhancements' ) );
		}

		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$client_id     = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
		$client_secret = $locations->get_google_drive_client_secret_plaintext( $location_id );

		if ( '' === $client_id || '' === $client_secret ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_missing_client', $location_id );
		}

		$redirect_uri = admin_url( 'admin-post.php?action=asenha_site_backup_gdrive_callback' );

		$state_id  = wp_generate_uuid4();
		$transient = 'asenha_site_backup_gdrive_state_' . $state_id;
		set_transient(
			$transient,
			array(
				'user_id'     => get_current_user_id(),
				'location_id' => $location_id,
				'return_url'  => $this->get_return_url_from_request(),
				'created_at'  => time(),
			),
			10 * MINUTE_IN_SECONDS
		);

		$scopes = array(
			'https://www.googleapis.com/auth/drive.file',
			'openid',
			'email',
			'profile',
		);

		$auth_url = add_query_arg(
			array(
				'client_id'              => $client_id,
				'redirect_uri'           => $redirect_uri,
				'response_type'          => 'code',
				'scope'                  => implode( ' ', $scopes ),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state_id,
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);

		wp_redirect( $auth_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * OAuth callback handler.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function handle_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';

		if ( '' === $state || '' === $code ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_callback_invalid' );
		}

		$transient = 'asenha_site_backup_gdrive_state_' . $state;
		$st        = get_transient( $transient );
		delete_transient( $transient );

		if ( ! is_array( $st ) || empty( $st['location_id'] ) || empty( $st['user_id'] ) ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_state_invalid' );
		}
		if ( (int) $st['user_id'] !== (int) get_current_user_id() ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_state_invalid', sanitize_text_field( (string) $st['location_id'] ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_Google_Drive_Client' ) ) {
			wp_die( esc_html__( 'Google Drive integration is not available.', 'admin-site-enhancements' ) );
		}

		$location_id = sanitize_text_field( (string) $st['location_id'] );
		$return_url  = isset( $st['return_url'] ) ? esc_url_raw( (string) $st['return_url'] ) : '';
		$return_url  = '' !== $return_url ? $return_url : $this->get_default_return_url();

		$locations = new ASENHA_Site_Backup_Locations();
		$remote    = $locations->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'google_drive' !== (string) $remote['type'] ) {
			$this->safe_redirect_with_notice( $return_url, 'gdrive_location_missing', $location_id );
		}

		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$client_id     = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
		$client_secret = $locations->get_google_drive_client_secret_plaintext( $location_id );
		if ( '' === $client_id || '' === $client_secret ) {
			$this->safe_redirect_with_notice( $return_url, 'gdrive_missing_client', $location_id );
		}

		$redirect_uri = admin_url( 'admin-post.php?action=asenha_site_backup_gdrive_callback' );

		$client = new ASENHA_Site_Backup_Google_Drive_Client();
		$tokens = $client->exchange_code_for_tokens( $client_id, $client_secret, $code, $redirect_uri );
		if ( is_wp_error( $tokens ) ) {
			$this->safe_redirect_with_notice( $return_url, 'gdrive_token_failed', $location_id );
		}

		$access_token = isset( $tokens['access_token'] ) ? (string) $tokens['access_token'] : '';
		$refresh_token = isset( $tokens['refresh_token'] ) ? (string) $tokens['refresh_token'] : '';
		$scope = isset( $tokens['scope'] ) ? sanitize_text_field( (string) $tokens['scope'] ) : 'https://www.googleapis.com/auth/drive.file openid email profile';

		// If Google didn't return a refresh token, keep existing one (if any). First-time connect requires it.
		if ( '' === $refresh_token ) {
			$existing_refresh = $locations->get_google_drive_refresh_token_plaintext( $location_id );
			if ( '' === $existing_refresh ) {
				$this->safe_redirect_with_notice( $return_url, 'gdrive_missing_refresh_token', $location_id );
			}
		}

		$userinfo = $client->get_userinfo( $access_token );
		$email = is_wp_error( $userinfo ) ? '' : ( isset( $userinfo['email'] ) ? (string) $userinfo['email'] : '' );
		$name  = is_wp_error( $userinfo ) ? '' : ( isset( $userinfo['name'] ) ? (string) $userinfo['name'] : '' );

		$existing_folder_id = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';
		$folder_name = isset( $cfg['folder_name'] ) ? sanitize_text_field( (string) $cfg['folder_name'] ) : '';
		if ( '' === $folder_name ) {
			$folder_name = $this->build_default_folder_name();
		}

		$app_props = array(
			'asenha' => '1',
			'type'   => 'site_backup_folder',
		);

		$folder = $client->ensure_backups_folder( $access_token, $existing_folder_id, $folder_name, $app_props );
		if ( is_wp_error( $folder ) ) {
			$this->safe_redirect_with_notice( $return_url, 'gdrive_folder_failed', $location_id );
		}

		$config_updates = array(
			'scope'          => $scope,
			'connected_email'=> $email,
			'connected_name' => $name,
			'connected_at'   => time(),
			'folder_id'      => isset( $folder['id'] ) ? sanitize_text_field( (string) $folder['id'] ) : '',
			'folder_name'    => isset( $folder['name'] ) ? sanitize_text_field( (string) $folder['name'] ) : $folder_name,
		);
		if ( '' !== $refresh_token ) {
			$config_updates['_refresh_token_raw'] = $refresh_token;
		}

		$updated = $locations->update_remote_location( $location_id, array( 'config' => $config_updates ) );
		if ( is_wp_error( $updated ) ) {
			$this->safe_redirect_with_notice( $return_url, 'gdrive_save_failed', $location_id );
		}

		$this->safe_redirect_with_notice( $return_url, 'gdrive_connected', $location_id );
	}

	/**
	 * Disconnect a Google Drive location (clears refresh token + connected metadata).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$this->verify_nonce_or_die();

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_die( esc_html__( 'Remote locations are not available.', 'admin-site-enhancements' ) );
		}

		$location_id = isset( $_GET['location_id'] ) ? sanitize_text_field( wp_unslash( $_GET['location_id'] ) ) : '';
		if ( '' === $location_id ) {
			wp_die( esc_html__( 'Invalid request.', 'admin-site-enhancements' ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$updated   = $locations->update_remote_location(
			$location_id,
			array(
				'config' => array(
					'_refresh_token_clear' => true,
				),
			)
		);

		$this->safe_redirect_with_notice( $this->get_return_url_from_request(), is_wp_error( $updated ) ? 'gdrive_disconnect_failed' : 'gdrive_disconnected', $location_id );
	}

	/**
	 * Reset (recreate) the dedicated backups folder for a Google Drive location.
	 *
	 * This creates a new folder and updates the stored folder_id/folder_name.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function handle_reset_folder() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$this->verify_nonce_or_die();

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_Google_Drive_Client' ) ) {
			wp_die( esc_html__( 'Google Drive integration is not available.', 'admin-site-enhancements' ) );
		}

		$location_id = isset( $_GET['location_id'] ) ? sanitize_text_field( wp_unslash( $_GET['location_id'] ) ) : '';
		if ( '' === $location_id ) {
			wp_die( esc_html__( 'Invalid request.', 'admin-site-enhancements' ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$remote    = $locations->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'google_drive' !== (string) $remote['type'] ) {
			wp_die( esc_html__( 'Google Drive location not found.', 'admin-site-enhancements' ) );
		}

		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$client_id     = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
		$client_secret = $locations->get_google_drive_client_secret_plaintext( $location_id );
		$refresh_token = $locations->get_google_drive_refresh_token_plaintext( $location_id );
		if ( '' === $client_id || '' === $client_secret || '' === $refresh_token ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_not_connected', $location_id );
		}

		$client = new ASENHA_Site_Backup_Google_Drive_Client();
		$tok    = $client->refresh_access_token( $client_id, $client_secret, $refresh_token );
		if ( is_wp_error( $tok ) ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_token_failed', $location_id );
		}
		$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
		if ( '' === $access_token ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_token_failed', $location_id );
		}

		$folder_name = $this->build_default_folder_name();
		$app_props   = array(
			'asenha' => '1',
			'type'   => 'site_backup_folder',
			'reset'  => '1',
		);

		$new_folder = $client->create_folder( $access_token, $folder_name, $app_props );
		if ( is_wp_error( $new_folder ) ) {
			$this->safe_redirect_with_notice( $this->get_return_url_from_request(), 'gdrive_folder_failed', $location_id );
		}

		$updated = $locations->update_remote_location(
			$location_id,
			array(
				'config' => array(
					'folder_id'   => isset( $new_folder['id'] ) ? (string) $new_folder['id'] : '',
					'folder_name' => isset( $new_folder['name'] ) ? (string) $new_folder['name'] : $folder_name,
				),
			)
		);
		$this->safe_redirect_with_notice( $this->get_return_url_from_request(), is_wp_error( $updated ) ? 'gdrive_save_failed' : 'gdrive_folder_reset', $location_id );
	}

	/**
	 * Verify the module nonce or die.
	 *
	 * We reuse the existing module nonce (`asenha_site_backup_nonce`) used by the admin UI.
	 *
	 * @return void
	 */
	private function verify_nonce_or_die() {
		$nonce = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'asenha_site_backup_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'admin-site-enhancements' ) );
		}
	}

	/**
	 * Get a validated return URL from request.
	 *
	 * @return string
	 */
	private function get_return_url_from_request() {
		$default = $this->get_default_return_url();
		$raw     = isset( $_GET['return_url'] ) ? (string) wp_unslash( $_GET['return_url'] ) : '';
		$raw     = esc_url_raw( $raw );
		if ( '' === $raw ) {
			return $default;
		}

		$validated = wp_validate_redirect( $raw, $default );
		return $validated ? $validated : $default;
	}

	/**
	 * Default return URL.
	 *
	 * @return string
	 */
	private function get_default_return_url() {
		return admin_url( 'tools.php?page=asenha-backup-migration&tab=backup' );
	}

	/**
	 * Persist a notice-derived connection message/state to the given location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param string $notice_code Notice code.
	 * @return void
	 */
	private function persist_notice_to_location( $location_id, $notice_code ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$notice_code = sanitize_key( (string) $notice_code );
		if ( '' === $location_id || '' === $notice_code ) {
			return;
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			return;
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$remote    = $locations->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'google_drive' !== (string) $remote['type'] ) {
			return;
		}

		$message = $this->get_notice_message( $notice_code );

		// Default: treat notices as not connected unless explicitly a success code.
		$state = 'not_connected';
		if ( in_array( $notice_code, array( 'gdrive_connected', 'gdrive_folder_reset' ), true ) ) {
			$state   = 'connected';
			$message = '';
		} elseif ( 'gdrive_disconnected' === $notice_code ) {
			$state   = 'not_connected';
			$message = '';
		} elseif ( in_array( $notice_code, array( 'gdrive_save_failed', 'gdrive_disconnect_failed' ), true ) ) {
			// Don't override state on save/disconnect bookkeeping failures.
			$state = '';
		}

		$config_updates = array(
			'connection_message'    => $message,
			'connection_updated_at' => time(),
		);
		if ( '' !== $state ) {
			$config_updates['connection_state'] = $state;
		}

		$locations->update_remote_location(
			$location_id,
			array(
				'config' => $config_updates,
			)
		);
	}

	/**
	 * Map a notice code to a short, translatable message.
	 *
	 * @since 8.7.0
	 *
	 * @param string $notice_code Notice code.
	 * @return string
	 */
	private function get_notice_message( $notice_code ) {
		$notice_code = sanitize_key( (string) $notice_code );

		switch ( $notice_code ) {
			case 'gdrive_localhost_blocked':
				return __( 'Google Drive connect is not available on localhost.', 'admin-site-enhancements' );
			case 'gdrive_missing_client':
				return __( 'Google Drive client ID and client secret are required.', 'admin-site-enhancements' );
			case 'gdrive_callback_invalid':
			case 'gdrive_state_invalid':
				return __( 'Google Drive authorization failed. Please try connecting again.', 'admin-site-enhancements' );
			case 'gdrive_location_missing':
				return __( 'Google Drive location was not found.', 'admin-site-enhancements' );
			case 'gdrive_token_failed':
				return __( 'Failed to obtain Google Drive tokens. Please try again.', 'admin-site-enhancements' );
			case 'gdrive_missing_refresh_token':
				return __( 'Google Drive did not return a refresh token. Please revoke access and try again.', 'admin-site-enhancements' );
			case 'gdrive_folder_failed':
				return __( 'Failed to create or access the Google Drive backups folder.', 'admin-site-enhancements' );
			case 'gdrive_save_failed':
				return __( 'Failed to save Google Drive connection details.', 'admin-site-enhancements' );
			case 'gdrive_disconnect_failed':
				return __( 'Failed to disconnect Google Drive. Please try again.', 'admin-site-enhancements' );
			case 'gdrive_not_connected':
				return __( 'Google Drive is not connected for this location.', 'admin-site-enhancements' );
		}

		return __( 'Google Drive connection failed. Please try again.', 'admin-site-enhancements' );
	}

	/**
	 * Redirect to a URL and attach a notice code.
	 *
	 * @param string $url         Base URL.
	 * @param string $notice_code Notice code string.
	 * @param string $location_id Location ID, when known.
	 * @return void
	 */
	private function safe_redirect_with_notice( $url, $notice_code, $location_id = '' ) {
		$url         = esc_url_raw( (string) $url );
		$notice_code = sanitize_key( (string) $notice_code );
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $url ) {
			$url = $this->get_default_return_url();
		}

		if ( '' !== $location_id ) {
			$this->persist_notice_to_location( $location_id, $notice_code );
		}

		$args = array(
			'asenha_gdrive_notice' => $notice_code,
		);
		if ( '' !== $location_id ) {
			$args['asenha_location_id'] = $location_id;
		}

		$target = add_query_arg(
			$args,
			$url
		);

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Build default folder name.
	 *
	 * @return string
	 */
	private function build_default_folder_name() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? $host : '';
		$host = trim( $host );

		$name = __( 'ASE Backups', 'admin-site-enhancements' );
		if ( '' !== $host ) {
			$name .= ' - ' . $host;
		}

		return sanitize_text_field( $name );
	}
}

