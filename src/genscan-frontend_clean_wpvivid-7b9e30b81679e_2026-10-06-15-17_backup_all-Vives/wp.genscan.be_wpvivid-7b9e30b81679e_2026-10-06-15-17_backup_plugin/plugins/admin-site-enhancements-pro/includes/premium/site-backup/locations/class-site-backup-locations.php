<?php
/**
 * Site Backup Locations Settings
 *
 * Stores and sanitizes settings related to backup locations (e.g. SFTP).
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Locations
 */
class ASENHA_Site_Backup_Locations {

	/**
	 * Locations schema version.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $locations_version = 2;

	/**
	 * Local location ID (reserved).
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private $local_location_id = 'local';

	/**
	 * Option key used by ASE for "extra" settings.
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Crypto helper.
	 *
	 * @var ASENHA_Site_Backup_Crypto
	 */
	private $crypto;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->option_key = ASENHA_SLUG_U . '_extra';
		$this->crypto     = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( $this->option_key ) : null;
	}

	/**
	 * Get raw locations settings array (v2).
	 *
	 * Auto-migrates legacy v1 structure (single `locations['sftp']`) into v2 on first read.
	 *
	 * @return array
	 */
	public function get_locations() {
		return $this->get_locations_v2_raw();
	}

	/**
	 * Get locations settings safe for returning to the browser.
	 *
	 * Does not include secret plaintexts (e.g. SFTP passwords).
	 *
	 * @since 8.7.0
	 *
	 * @return array{version:int, local:array, remotes:array}
	 */
	public function get_locations_safe() {
		$locations = $this->get_locations_v2_raw();

		$local_enabled = true;
		if ( isset( $locations['local']['enabled'] ) ) {
			$local_enabled = (bool) $locations['local']['enabled'];
		}

		$remotes_safe = array();
		$remotes      = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();
		foreach ( $remotes as $remote ) {
			if ( ! is_array( $remote ) ) {
				continue;
			}
			$remotes_safe[] = $this->sanitize_remote_location_safe( $remote );
		}

		return array(
			'version' => (int) $this->locations_version,
			'local'   => array(
				'id'      => $this->local_location_id,
				'enabled' => (bool) $local_enabled,
			),
			'remotes' => $remotes_safe,
		);
	}

	/**
	 * Create a new remote location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $type   Location type (e.g. sftp).
	 * @param string $title  Location title.
	 * @param array  $config Type-specific config.
	 * @return array|WP_Error Remote location (safe) or WP_Error.
	 */
	public function create_remote_location( $type, $title, $config ) {
		$type   = sanitize_text_field( (string) $type );
		$title  = sanitize_text_field( (string) $title );
		$config = is_array( $config ) ? $config : array();

		if ( '' === $type ) {
			return new WP_Error( 'asenha_location_type_required', __( 'Location type is required.', 'admin-site-enhancements' ) );
		}

		$now = time();
		$id  = wp_generate_uuid4();

		$remote = array(
			'id'         => $id,
			'type'       => $type,
			'title'      => $title,
			'enabled'    => true,
			'config'     => array(),
			'created_at' => $now,
			'updated_at' => $now,
		);

		$remote = $this->sanitize_remote_location_for_storage( $remote, array(), $config );
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}

		$locations = $this->get_locations_v2_raw();
		$remotes   = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();
		$remotes[] = $remote;
		$locations['remotes'] = array_values( $remotes );

		$this->save_locations_v2_raw( $locations );

		return $this->sanitize_remote_location_safe( $remote );
	}

	/**
	 * Update an existing remote location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @param array  $updates     Top-level updates (title, enabled) and/or config.
	 * @return array|WP_Error Updated remote location (safe) or WP_Error.
	 */
	public function update_remote_location( $location_id, $updates ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$updates     = is_array( $updates ) ? $updates : array();

		if ( '' === $location_id ) {
			return new WP_Error( 'asenha_location_id_required', __( 'Location ID is required.', 'admin-site-enhancements' ) );
		}

		$locations = $this->get_locations_v2_raw();
		$remotes   = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();

		$found  = false;
		$stored = array();

		foreach ( $remotes as $idx => $remote ) {
			if ( ! is_array( $remote ) || empty( $remote['id'] ) ) {
				continue;
			}
			if ( $location_id !== (string) $remote['id'] ) {
				continue;
			}

			$found = true;

			$title = isset( $updates['title'] ) ? sanitize_text_field( (string) $updates['title'] ) : ( isset( $remote['title'] ) ? (string) $remote['title'] : '' );
			$enabled = isset( $updates['enabled'] ) ? (bool) $updates['enabled'] : ( ! empty( $remote['enabled'] ) );
			$config_updates = isset( $updates['config'] ) && is_array( $updates['config'] ) ? (array) $updates['config'] : array();

			$merged = array_merge( $remote, array(
				'id'         => $location_id,
				'title'      => $title,
				'enabled'    => $enabled,
				'updated_at' => time(),
			) );

			$merged = $this->sanitize_remote_location_for_storage( $merged, $remote, $config_updates );
			if ( is_wp_error( $merged ) ) {
				return $merged;
			}

			$remotes[ $idx ] = $merged;
			$stored          = $merged;
			break;
		}

		if ( ! $found ) {
			return new WP_Error( 'asenha_location_not_found', __( 'Location not found.', 'admin-site-enhancements' ) );
		}

		$locations['remotes'] = array_values( $remotes );
		$this->save_locations_v2_raw( $locations );

		return $this->sanitize_remote_location_safe( $stored );
	}

	/**
	 * Delete a remote location by ID.
	 *
	 * Note: “cannot delete if count > 0” is enforced by the caller using the archive index.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return true|WP_Error
	 */
	public function delete_remote_location( $location_id ) {
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $location_id ) {
			return new WP_Error( 'asenha_location_id_required', __( 'Location ID is required.', 'admin-site-enhancements' ) );
		}

		$locations = $this->get_locations_v2_raw();
		$remotes   = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();

		$kept    = array();
		$deleted = false;
		foreach ( $remotes as $remote ) {
			if ( is_array( $remote ) && isset( $remote['id'] ) && $location_id === (string) $remote['id'] ) {
				$deleted = true;
				continue;
			}
			$kept[] = $remote;
		}

		if ( ! $deleted ) {
			return new WP_Error( 'asenha_location_not_found', __( 'Location not found.', 'admin-site-enhancements' ) );
		}

		$locations['remotes'] = array_values( $kept );
		$this->save_locations_v2_raw( $locations );
		return true;
	}

	/**
	 * Set enabled state for local location.
	 *
	 * @since 8.7.0
	 *
	 * @param bool $enabled Enabled state.
	 * @return array Local safe.
	 */
	public function set_local_enabled( $enabled ) {
		$enabled  = (bool) $enabled;
		$locations = $this->get_locations_v2_raw();
		if ( ! isset( $locations['local'] ) || ! is_array( $locations['local'] ) ) {
			$locations['local'] = array();
		}
		$locations['local']['enabled'] = $enabled;
		$this->save_locations_v2_raw( $locations );
		return array(
			'id'      => $this->local_location_id,
			'enabled' => $enabled,
		);
	}

	/**
	 * Get a remote location by ID.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return array|false Remote location array (stored form) or false.
	 */
	public function get_remote_location( $location_id ) {
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $location_id ) {
			return false;
		}
		$locations = $this->get_locations_v2_raw();
		$remotes   = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();
		foreach ( $remotes as $remote ) {
			if ( is_array( $remote ) && isset( $remote['id'] ) && $location_id === (string) $remote['id'] ) {
				return $remote;
			}
		}
		return false;
	}

	/**
	 * Merge preserved remote location records after a database restore.
	 *
	 * This is intentionally narrow: it only adds missing remote records by ID and
	 * never overwrites a current record that survived or was restored from the DB.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,array> $preserved_remotes Stored-form remote records keyed by ID.
	 * @return string[] IDs added back to the locations option.
	 */
	public function merge_preserved_remote_locations( $preserved_remotes ) {
		$preserved_remotes = is_array( $preserved_remotes ) ? $preserved_remotes : array();
		if ( empty( $preserved_remotes ) ) {
			return array();
		}

		$locations = $this->get_locations_v2_raw();
		$remotes   = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();
		$existing  = array();

		foreach ( $remotes as $remote ) {
			if ( ! is_array( $remote ) || empty( $remote['id'] ) ) {
				continue;
			}

			$remote_id = sanitize_text_field( (string) $remote['id'] );
			if ( '' !== $remote_id ) {
				$existing[ $remote_id ] = true;
			}
		}

		$added = array();
		foreach ( $preserved_remotes as $remote_id => $remote ) {
			$remote_id = sanitize_text_field( (string) $remote_id );
			if ( '' === $remote_id || ! is_array( $remote ) || ! empty( $existing[ $remote_id ] ) ) {
				continue;
			}

			$remote['id'] = $remote_id;
			$sanitized = $this->sanitize_remote_location_for_storage( $remote, $remote, array() );
			if ( is_wp_error( $sanitized ) || empty( $sanitized['id'] ) ) {
				continue;
			}

			$remotes[] = $sanitized;
			$existing[ $remote_id ] = true;
			$added[] = $remote_id;
		}

		if ( ! empty( $added ) ) {
			$locations['remotes'] = array_values( $remotes );
			$this->save_locations_v2_raw( $locations );
		}

		return array_values( array_unique( $added ) );
	}

	/**
	 * Get stored SFTP settings for a remote location (safe for returning to the browser).
	 *
	 * Does not include the SFTP password plaintext.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return array|WP_Error
	 */
	public function get_sftp_settings_safe( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'sftp' !== (string) $remote['type'] ) {
			return new WP_Error( 'asenha_location_not_sftp', __( 'Invalid SFTP location.', 'admin-site-enhancements' ) );
		}

		$sftp = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();

		$host     = isset( $sftp['host'] ) ? (string) $sftp['host'] : '';
		$port     = isset( $sftp['port'] ) ? (int) $sftp['port'] : 22;
		$username = isset( $sftp['username'] ) ? (string) $sftp['username'] : '';
		$path     = isset( $sftp['path'] ) ? (string) $sftp['path'] : '';

		$host     = sanitize_text_field( $host );
		$port     = ( $port > 0 && $port <= 65535 ) ? $port : 22;
		$username = sanitize_text_field( $username );
		$path     = $this->normalize_remote_path( $path );
		$base_path = $this->get_sftp_browse_base_path_from_username( $username );

		$pw_payload = isset( $sftp['password'] ) && is_array( $sftp['password'] ) ? $sftp['password'] : array();
		$pw_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
			? $this->crypto->payload_has_secret( $pw_payload )
			: ( isset( $pw_payload['plaintext'] ) && '' !== (string) $pw_payload['plaintext'] );

		return array(
			'host'            => $host,
			'port'            => $port,
			'username'        => $username,
			'path'            => $path,
			'base_path'       => $base_path,
			'password_is_set' => (bool) $pw_is_set,
		);
	}

	/**
	 * Save SFTP settings for a remote location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @param array $input Raw settings input.
	 * @return array|WP_Error Saved safe settings array or WP_Error.
	 */
	public function save_sftp_settings( $location_id, $input ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$input = is_array( $input ) ? $input : array();

		$existing_remote = $this->get_remote_location( $location_id );
		if ( false === $existing_remote || ! is_array( $existing_remote ) || empty( $existing_remote['type'] ) || 'sftp' !== (string) $existing_remote['type'] ) {
			return new WP_Error( 'asenha_location_not_sftp', __( 'Invalid SFTP location.', 'admin-site-enhancements' ) );
		}
		$existing_sftp = isset( $existing_remote['config'] ) && is_array( $existing_remote['config'] ) ? $existing_remote['config'] : array();

		$host     = isset( $input['host'] ) ? sanitize_text_field( (string) $input['host'] ) : '';
		$port     = isset( $input['port'] ) ? absint( $input['port'] ) : 22;
		$username = isset( $input['username'] ) ? sanitize_text_field( (string) $input['username'] ) : '';
		$path     = isset( $input['path'] ) ? (string) $input['path'] : '';
		$path     = $this->normalize_remote_path( $path );
		$base_path = $this->get_sftp_browse_base_path_from_username( $username );

		$password_raw = isset( $input['password'] ) && is_string( $input['password'] ) ? $input['password'] : '';

		if ( '' === $host ) {
			return new WP_Error( 'asenha_sftp_missing_host', __( 'SFTP host is required.', 'admin-site-enhancements' ) );
		}
		if ( $port <= 0 || $port > 65535 ) {
			$port = 22;
		}
		if ( '' === $username ) {
			return new WP_Error( 'asenha_sftp_missing_username', __( 'SFTP username is required.', 'admin-site-enhancements' ) );
		}

		// Clamp the saved path to /home/{username} to prevent browsing outside.
		$path = $this->clamp_remote_path_to_base( $path, $base_path );

		// If SFTP identity changed, reset created_dirs allowlist (security).
		$identity_old = $this->build_sftp_identity( $existing_sftp );
		$identity_new = $this->build_sftp_identity(
			array(
				'host'     => $host,
				'port'     => $port,
				'username' => $username,
			)
		);
		$created_dirs = ( isset( $existing_sftp['created_dirs'] ) && is_array( $existing_sftp['created_dirs'] ) ) ? $existing_sftp['created_dirs'] : array();
		if ( '' !== $identity_old && $identity_old !== $identity_new ) {
			$created_dirs = array();
		}

		// Password: if empty, keep existing encrypted payload (do not erase silently).
		$password_payload = ( isset( $existing_sftp['password'] ) && is_array( $existing_sftp['password'] ) ) ? $existing_sftp['password'] : array();
		if ( '' !== $password_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$password_payload = $this->crypto->encrypt_secret( $password_raw );
			} else {
				$password_payload = array(
					'method'    => 'none',
					'plaintext' => $password_raw,
					'created_at'=> time(),
				);
			}
		}

		// Update stored remote config.
		$new_cfg = array(
			'host'     => $host,
			'port'     => $port,
			'username' => $username,
			'path'     => $path,
			'password' => $password_payload,
			'identity' => $identity_new,
			'created_dirs' => array_values( array_unique( array_filter( array_map( array( $this, 'normalize_remote_path' ), $created_dirs ) ) ) ),
		);
		$updated = $this->update_remote_location(
			$location_id,
			array(
				'config' => $new_cfg,
			)
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		return $this->get_sftp_settings_safe( $location_id );
	}

	/**
	 * Get SFTP password plaintext (server-side use only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string
	 */
	public function get_sftp_password_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'sftp' !== (string) $remote['type'] ) {
			return '';
		}
		$sftp    = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $sftp['password'] ) && is_array( $sftp['password'] ) ? $sftp['password'] : array();

		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return $this->crypto->decrypt_secret( $payload );
		}

		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get stored WebDAV settings for a remote location (safe for returning to the browser).
	 *
	 * Does not include the WebDAV password plaintext.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return array|WP_Error
	 */
	public function get_webdav_settings_safe( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'webdav' !== (string) $remote['type'] ) {
			return new WP_Error( 'asenha_location_not_webdav', __( 'Invalid WebDAV location.', 'admin-site-enhancements' ) );
		}

		$webdav = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();

		$base_url = isset( $webdav['base_url'] ) ? esc_url_raw( (string) $webdav['base_url'] ) : '';
		$username = isset( $webdav['username'] ) ? sanitize_text_field( (string) $webdav['username'] ) : '';
		$path     = isset( $webdav['path'] ) ? (string) $webdav['path'] : '';
		$path     = $this->normalize_remote_path( $path );

		$pw_payload = isset( $webdav['password'] ) && is_array( $webdav['password'] ) ? $webdav['password'] : array();
		$pw_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
			? $this->crypto->payload_has_secret( $pw_payload )
			: ( isset( $pw_payload['plaintext'] ) && '' !== (string) $pw_payload['plaintext'] );

		return array(
			'base_url'        => untrailingslashit( $base_url ),
			'username'        => $username,
			'path'            => $path,
			'password_is_set' => (bool) $pw_is_set,
		);
	}

	/**
	 * Get WebDAV password plaintext (server-side use only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string
	 */
	public function get_webdav_password_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'webdav' !== (string) $remote['type'] ) {
			return '';
		}

		$webdav  = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $webdav['password'] ) && is_array( $webdav['password'] ) ? $webdav['password'] : array();

		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}

		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Normalize a remote path.
	 *
	 * - Uses forward slashes
	 * - Ensures leading slash
	 * - Removes trailing slash (except for root '/')
	 * - Rejects traversal segments
	 *
	 * @param string $path Raw path.
	 * @return string Normalized path (defaults to '/').
	 */
	public function normalize_remote_path( $path ) {
		$path = is_string( $path ) ? $path : '';
		$path = trim( $path );
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );

		// Disallow null bytes.
		if ( false !== strpos( $path, "\0" ) ) {
			return '/';
		}

		// Disallow traversal.
		if ( preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
			return '/';
		}

		if ( '' === $path ) {
			return '/';
		}
		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}

		// Trim trailing slash except for root.
		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
		}

		return $path;
	}

	/**
	 * Get the base path to use for SFTP browsing for a given username.
	 *
	 * Base is `/home/{username}` (normalized), to avoid exposing server-wide directories.
	 *
	 * @since 8.7.0
	 *
	 * @param string $username Raw username.
	 * @return string Normalized base path.
	 */
	public function get_sftp_browse_base_path_from_username( $username ) {
		$username = is_string( $username ) ? $username : '';
		$username = str_replace( array( '/', '\\', "\0" ), '', $username );
		$username = trim( $username );

		if ( '' === $username ) {
			return '/home';
		}

		return $this->normalize_remote_path( '/home/' . $username );
	}

	/**
	 * Clamp a remote path to a base directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Remote path.
	 * @param string $base Base path.
	 * @return string Clamped path.
	 */
	public function clamp_remote_path_to_base( $path, $base ) {
		$path = $this->normalize_remote_path( $path );
		$base = $this->normalize_remote_path( $base );

		if ( '' === $base || '/' === $base ) {
			return $path;
		}

		if ( $path === $base ) {
			return $path;
		}

		if ( 0 === strpos( $path, $base . '/' ) ) {
			return $path;
		}

		return $base;
	}

	/**
	 * Get the allowlist of SFTP directories created via ASE UI (per location).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return array
	 */
	public function get_sftp_created_dirs( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		$sftp   = ( is_array( $remote ) && isset( $remote['config'] ) && is_array( $remote['config'] ) ) ? $remote['config'] : array();
		$dirs   = ( isset( $sftp['created_dirs'] ) && is_array( $sftp['created_dirs'] ) ) ? $sftp['created_dirs'] : array();
		$dirs      = array_values( array_unique( array_filter( array_map( array( $this, 'normalize_remote_path' ), $dirs ) ) ) );
		return $dirs;
	}

	/**
	 * Add a created directory path to the allowlist.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @param string $path Directory path.
	 * @return void
	 */
	public function add_sftp_created_dir( $location_id, $path ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$path = $this->normalize_remote_path( (string) $path );
		if ( '' === $path || '/' === $path ) {
			return;
		}

		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'sftp' !== (string) $remote['type'] ) {
			return;
		}

		$cfg  = ( isset( $remote['config'] ) && is_array( $remote['config'] ) ) ? $remote['config'] : array();
		$dirs = ( isset( $cfg['created_dirs'] ) && is_array( $cfg['created_dirs'] ) ) ? $cfg['created_dirs'] : array();
		$dirs[] = $path;
		$cfg['created_dirs'] = array_values( array_unique( array_filter( array_map( array( $this, 'normalize_remote_path' ), $dirs ) ) ) );

		$this->update_remote_location(
			$location_id,
			array(
				'config' => $cfg,
			)
		);
	}

	/**
	 * Remove a created directory (and optionally all descendants) from the allowlist.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @param string $path Directory path.
	 * @return void
	 */
	public function remove_sftp_created_dir( $location_id, $path ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$path = $this->normalize_remote_path( (string) $path );
		if ( '' === $path || '/' === $path ) {
			return;
		}

		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'sftp' !== (string) $remote['type'] ) {
			return;
		}

		$cfg  = ( isset( $remote['config'] ) && is_array( $remote['config'] ) ) ? $remote['config'] : array();
		$dirs = ( isset( $cfg['created_dirs'] ) && is_array( $cfg['created_dirs'] ) ) ? $cfg['created_dirs'] : array();
		$dirs = array_values( array_unique( array_filter( array_map( array( $this, 'normalize_remote_path' ), $dirs ) ) ) );
		$dirs = array_values(
			array_filter(
				$dirs,
				function( $p ) use ( $path ) {
					$p = (string) $p;
					if ( $p === $path ) {
						return false;
					}
					if ( 0 === strpos( $p, $path . '/' ) ) {
						return false;
					}
					return true;
				}
			)
		);
		$cfg['created_dirs'] = $dirs;

		$this->update_remote_location(
			$location_id,
			array(
				'config' => $cfg,
			)
		);
	}

	/**
	 * Get raw v2 locations and auto-migrate if needed.
	 *
	 * @since 8.7.0
	 *
	 * @return array
	 */
	private function get_locations_v2_raw() {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$raw = array();
		if ( isset( $options['site_backup']['locations'] ) && is_array( $options['site_backup']['locations'] ) ) {
			$raw = $options['site_backup']['locations'];
		}

		// Already v2.
		if ( isset( $raw['version'] ) && (int) $raw['version'] >= (int) $this->locations_version && isset( $raw['remotes'] ) && is_array( $raw['remotes'] ) ) {
			$v2 = $this->sanitize_locations_v2_for_storage( $raw );

			// Best-effort one-time upgrade: re-encrypt legacy SFTP password payloads to portable KDF.
			$upgrade = $this->maybe_upgrade_sftp_password_payloads_to_portable_kdf( $v2 );
			if ( is_array( $upgrade ) && ! empty( $upgrade['changed'] ) && isset( $upgrade['locations'] ) && is_array( $upgrade['locations'] ) ) {
				$options['site_backup']['locations'] = $upgrade['locations'];
				update_option( $this->option_key, $options );
				return $upgrade['locations'];
			}

			return $v2;
		}

		// Legacy v1: single `sftp` object under locations.
		$now = time();
		$v2 = array(
			'version' => (int) $this->locations_version,
			'local'   => array(
				'enabled' => true,
			),
			'remotes' => array(),
		);

		if ( isset( $raw['sftp'] ) && is_array( $raw['sftp'] ) ) {
			$legacy_sftp = $raw['sftp'];
			$host     = isset( $legacy_sftp['host'] ) ? sanitize_text_field( (string) $legacy_sftp['host'] ) : '';
			$username = isset( $legacy_sftp['username'] ) ? sanitize_text_field( (string) $legacy_sftp['username'] ) : '';
			$enabled  = ( '' !== $host && '' !== $username );

			$v2_remote = array(
				'id'         => wp_generate_uuid4(),
				'type'       => 'sftp',
				'title'      => '',
				'enabled'    => $enabled,
				'config'     => $legacy_sftp,
				'created_at' => $now,
				'updated_at' => $now,
			);
			$v2_remote = $this->sanitize_remote_location_for_storage( $v2_remote, array(), array() );
			if ( ! is_wp_error( $v2_remote ) ) {
				$v2['remotes'][] = $v2_remote;
			}
		}

		$v2 = $this->sanitize_locations_v2_for_storage( $v2 );

		$options['site_backup']['locations'] = $v2;
		update_option( $this->option_key, $options );

		return $v2;
	}

	/**
	 * Persist v2 locations to option.
	 *
	 * @since 8.7.0
	 *
	 * @param array $locations Locations v2.
	 * @return void
	 */
	private function save_locations_v2_raw( $locations ) {
		$locations = $this->sanitize_locations_v2_for_storage( $locations );

		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$options['site_backup']['locations'] = $locations;
		update_option( $this->option_key, $options );
	}

	/**
	 * Best-effort upgrade for legacy SFTP password payloads.
	 *
	 * For older installs, SFTP passwords may have been encrypted using a key derived
	 * from wp-config salts. That breaks after DB-based migrations/imports where salts
	 * change. When we can still decrypt the password on the current site, re-encrypt it
	 * using the portable KDF so it remains usable after migrations.
	 *
	 * This performs no writes unless at least one payload is upgraded.
	 *
	 * @since 8.7.0
	 *
	 * @param array $locations Locations v2 array (sanitized for storage).
	 * @return array{changed:bool, locations:array}
	 */
	private function maybe_upgrade_sftp_password_payloads_to_portable_kdf( $locations ) {
		$locations = is_array( $locations ) ? $locations : array();

		if ( ! ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) ) {
			return array(
				'changed'   => false,
				'locations' => $locations,
			);
		}

		if ( ! isset( $locations['remotes'] ) || ! is_array( $locations['remotes'] ) ) {
			return array(
				'changed'   => false,
				'locations' => $locations,
			);
		}

		$changed = false;

		foreach ( $locations['remotes'] as $idx => $remote ) {
			if ( ! is_array( $remote ) ) {
				continue;
			}
			if ( empty( $remote['type'] ) || 'sftp' !== (string) $remote['type'] ) {
				continue;
			}

			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$payload = isset( $cfg['password'] ) && is_array( $cfg['password'] ) ? $cfg['password'] : array();
			if ( ! $this->crypto->payload_has_secret( $payload ) ) {
				continue;
			}

			$kdf = ( isset( $payload['kdf'] ) && is_string( $payload['kdf'] ) ) ? sanitize_key( (string) $payload['kdf'] ) : '';
			if ( '' === $kdf ) {
				$kdf = ASENHA_Site_Backup_Crypto::KDF_WP_SALT_V1;
			}

			// Already portable; nothing to do.
			if ( ASENHA_Site_Backup_Crypto::KDF_DB_SALT_V1 === $kdf ) {
				continue;
			}

			$plaintext = $this->crypto->decrypt_secret( $payload );
			if ( '' === $plaintext ) {
				// Not decryptable on this site; cannot upgrade.
				continue;
			}

			$new_payload = $this->crypto->encrypt_secret( $plaintext );
			if ( empty( $new_payload ) || ! is_array( $new_payload ) ) {
				continue;
			}

			$cfg['password'] = $new_payload;
			$remote['config'] = $cfg;
			$locations['remotes'][ $idx ] = $remote;
			$changed = true;
		}

		return array(
			'changed'   => (bool) $changed,
			'locations' => $locations,
		);
	}

	/**
	 * Sanitize the v2 locations array for storage.
	 *
	 * @since 8.7.0
	 *
	 * @param array $locations Locations.
	 * @return array
	 */
	private function sanitize_locations_v2_for_storage( $locations ) {
		$locations = is_array( $locations ) ? $locations : array();

		$local_enabled = true;
		if ( isset( $locations['local']['enabled'] ) ) {
			$local_enabled = (bool) $locations['local']['enabled'];
		}

		$remotes = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();
		$clean   = array();
		foreach ( $remotes as $remote ) {
			if ( ! is_array( $remote ) ) {
				continue;
			}
			$san = $this->sanitize_remote_location_for_storage( $remote, $remote, array() );
			if ( is_wp_error( $san ) ) {
				continue;
			}
			$clean[] = $san;
		}

		return array(
			'version' => (int) $this->locations_version,
			'local'   => array(
				'enabled' => (bool) $local_enabled,
			),
			'remotes' => array_values( $clean ),
		);
	}

	/**
	 * Sanitize a remote location for storage (type-specific).
	 *
	 * @since 8.7.0
	 *
	 * @param array $remote          Remote location candidate.
	 * @param array $existing_remote Existing stored remote (for password/created_dirs carry-over).
	 * @param array $config_updates  Config updates (merged into existing config).
	 * @return array|WP_Error
	 */
	private function sanitize_remote_location_for_storage( $remote, $existing_remote, $config_updates ) {
		$remote          = is_array( $remote ) ? $remote : array();
		$existing_remote = is_array( $existing_remote ) ? $existing_remote : array();
		$config_updates  = is_array( $config_updates ) ? $config_updates : array();

		$id      = isset( $remote['id'] ) ? sanitize_text_field( (string) $remote['id'] ) : '';
		$type    = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
		$title   = isset( $remote['title'] ) ? sanitize_text_field( (string) $remote['title'] ) : '';
		$enabled = isset( $remote['enabled'] ) ? (bool) $remote['enabled'] : true;

		$created_at = isset( $remote['created_at'] ) ? (int) $remote['created_at'] : 0;
		$updated_at = isset( $remote['updated_at'] ) ? (int) $remote['updated_at'] : 0;
		if ( $created_at <= 0 ) {
			$created_at = time();
		}
		if ( $updated_at <= 0 ) {
			$updated_at = time();
		}

		if ( '' === $id ) {
			return new WP_Error( 'asenha_location_id_required', __( 'Location ID is required.', 'admin-site-enhancements' ) );
		}
		if ( '' === $type ) {
			return new WP_Error( 'asenha_location_type_required', __( 'Location type is required.', 'admin-site-enhancements' ) );
		}

		$existing_cfg = ( isset( $existing_remote['config'] ) && is_array( $existing_remote['config'] ) ) ? $existing_remote['config'] : array();
		$cfg          = ( isset( $remote['config'] ) && is_array( $remote['config'] ) ) ? $remote['config'] : $existing_cfg;
		$cfg          = array_merge( $cfg, $config_updates );
		$merged_cfg   = $cfg;

		if ( 'sftp' === $type ) {
			$cfg = $this->sanitize_sftp_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} elseif ( 'webdav' === $type ) {
			$cfg = $this->sanitize_webdav_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} elseif ( 'wp_site' === $type ) {
			$cfg = $this->sanitize_wp_site_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} elseif ( 's3' === $type ) {
			$cfg = $this->sanitize_s3_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} elseif ( 's3_compatible' === $type ) {
			$cfg = $this->sanitize_s3_compatible_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} elseif ( 'google_drive' === $type ) {
			$cfg = $this->sanitize_google_drive_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} elseif ( 'dropbox' === $type ) {
			$cfg = $this->sanitize_dropbox_config_for_storage( $cfg, $existing_cfg );
			if ( is_wp_error( $cfg ) ) {
				return $cfg;
			}
		} else {
			return new WP_Error( 'asenha_location_type_invalid', __( 'Invalid location type.', 'admin-site-enhancements' ) );
		}

		// Persist connection status metadata (non-secret) for all location types.
		$cfg = array_merge(
			$cfg,
			$this->sanitize_connection_meta_for_storage( $merged_cfg, $existing_cfg )
		);

		return array(
			'id'         => $id,
			'type'       => $type,
			'title'      => $title,
			'enabled'    => (bool) $enabled,
			'config'     => $cfg,
			'created_at' => $created_at,
			'updated_at' => $updated_at,
		);
	}

	/**
	 * Sanitize a remote location for safe output.
	 *
	 * @since 8.7.0
	 *
	 * @param array $remote Stored remote.
	 * @return array
	 */
	private function sanitize_remote_location_safe( $remote ) {
		$remote = is_array( $remote ) ? $remote : array();

		$id      = isset( $remote['id'] ) ? sanitize_text_field( (string) $remote['id'] ) : '';
		$type    = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
		$title   = isset( $remote['title'] ) ? sanitize_text_field( (string) $remote['title'] ) : '';
		$enabled = ! empty( $remote['enabled'] );

		$created_at = isset( $remote['created_at'] ) ? (int) $remote['created_at'] : 0;
		$updated_at = isset( $remote['updated_at'] ) ? (int) $remote['updated_at'] : 0;

		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$config_safe = array();

		if ( 'sftp' === $type ) {
			$host     = isset( $cfg['host'] ) ? sanitize_text_field( (string) $cfg['host'] ) : '';
			$port     = isset( $cfg['port'] ) ? (int) $cfg['port'] : 22;
			$username = isset( $cfg['username'] ) ? sanitize_text_field( (string) $cfg['username'] ) : '';
			$path     = isset( $cfg['path'] ) ? (string) $cfg['path'] : '';
			$path     = $this->normalize_remote_path( $path );
			$base_path = $this->get_sftp_browse_base_path_from_username( $username );

			$pw_payload = isset( $cfg['password'] ) && is_array( $cfg['password'] ) ? $cfg['password'] : array();
			$pw_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $pw_payload )
				: ( isset( $pw_payload['plaintext'] ) && '' !== (string) $pw_payload['plaintext'] );

			$config_safe = array(
				'host'            => $host,
				'port'            => ( $port > 0 && $port <= 65535 ) ? $port : 22,
				'username'        => $username,
				'path'            => $path,
				'base_path'       => $base_path,
				'password_is_set' => (bool) $pw_is_set,
			);
		} elseif ( 'webdav' === $type ) {
			$base_url = isset( $cfg['base_url'] ) ? esc_url_raw( (string) $cfg['base_url'] ) : '';
			$username = isset( $cfg['username'] ) ? sanitize_text_field( (string) $cfg['username'] ) : '';
			$path     = isset( $cfg['path'] ) ? (string) $cfg['path'] : '';
			$path     = $this->normalize_remote_path( $path );

			$pw_payload = isset( $cfg['password'] ) && is_array( $cfg['password'] ) ? $cfg['password'] : array();
			$pw_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $pw_payload )
				: ( isset( $pw_payload['plaintext'] ) && '' !== (string) $pw_payload['plaintext'] );

			$config_safe = array(
				'base_url'        => untrailingslashit( $base_url ),
				'username'        => $username,
				'path'            => $path,
				'password_is_set' => (bool) $pw_is_set,
			);
		} elseif ( 'wp_site' === $type ) {
			$storage_site_url  = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
			$storage_origin_id = isset( $cfg['storage_origin_id'] ) ? sanitize_text_field( (string) $cfg['storage_origin_id'] ) : '';
			$storage_base_url  = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';

			$secret_payload = isset( $cfg['secret'] ) && is_array( $cfg['secret'] ) ? $cfg['secret'] : array();
			$secret_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $secret_payload )
				: ( isset( $secret_payload['plaintext'] ) && '' !== (string) $secret_payload['plaintext'] );

			$config_safe = array(
				'storage_site_url'  => $storage_site_url,
				'storage_origin_id' => $storage_origin_id,
				'storage_base_url'  => $storage_base_url,
				'secret_is_set'     => (bool) $secret_is_set,
			);
		} elseif ( 's3' === $type ) {
			$bucket        = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
			$region        = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
			$prefix        = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
			$access_key_id = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';

			$bucket = strtolower( trim( $bucket ) );
			$region = strtolower( trim( $region ) );
			if ( '' === $region ) {
				$region = 'us-east-1';
			}

			$prefix = str_replace( '\\', '/', (string) $prefix );
			$prefix = preg_replace( '#/+#', '/', $prefix );
			$prefix = trim( $prefix );
			$prefix = ltrim( $prefix, '/' );
			$prefix = rtrim( $prefix, '/' );

			$secret_payload = isset( $cfg['secret_access_key'] ) && is_array( $cfg['secret_access_key'] ) ? $cfg['secret_access_key'] : array();
			$secret_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $secret_payload )
				: ( isset( $secret_payload['plaintext'] ) && '' !== (string) $secret_payload['plaintext'] );

			$config_safe = array(
				'bucket'                  => $bucket,
				'region'                  => $region,
				'prefix'                  => $prefix,
				'access_key_id'           => $access_key_id,
				'secret_access_key_is_set'=> (bool) $secret_is_set,
			);
		} elseif ( 's3_compatible' === $type ) {
			$endpoint_url   = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
			$bucket         = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
			$region         = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
			$prefix         = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
			$access_key_id  = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
			$force_path_style = ! empty( $cfg['force_path_style'] );

			$bucket = strtolower( trim( $bucket ) );
			$region = strtolower( trim( $region ) );
			if ( '' === $region ) {
				$region = 'auto';
			}

			$prefix = str_replace( '\\', '/', (string) $prefix );
			$prefix = preg_replace( '#/+#', '/', $prefix );
			$prefix = trim( $prefix );
			$prefix = ltrim( $prefix, '/' );
			$prefix = rtrim( $prefix, '/' );

			$secret_payload = isset( $cfg['secret_access_key'] ) && is_array( $cfg['secret_access_key'] ) ? $cfg['secret_access_key'] : array();
			$secret_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $secret_payload )
				: ( isset( $secret_payload['plaintext'] ) && '' !== (string) $secret_payload['plaintext'] );

			$config_safe = array(
				'endpoint_url'            => $endpoint_url,
				'bucket'                  => $bucket,
				'region'                  => $region,
				'prefix'                  => $prefix,
				'access_key_id'           => $access_key_id,
				'force_path_style'        => (bool) $force_path_style,
				'secret_access_key_is_set'=> (bool) $secret_is_set,
			);
		} elseif ( 'google_drive' === $type ) {
			$client_id      = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
			$connected_email = isset( $cfg['connected_email'] ) ? sanitize_email( (string) $cfg['connected_email'] ) : '';
			$connected_name  = isset( $cfg['connected_name'] ) ? sanitize_text_field( (string) $cfg['connected_name'] ) : '';
			$connected_at    = isset( $cfg['connected_at'] ) ? max( 0, (int) $cfg['connected_at'] ) : 0;
			$scope           = isset( $cfg['scope'] ) ? sanitize_text_field( (string) $cfg['scope'] ) : '';
			$folder_id       = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';
			$folder_name     = isset( $cfg['folder_name'] ) ? sanitize_text_field( (string) $cfg['folder_name'] ) : '';

			$client_secret_payload = isset( $cfg['client_secret'] ) && is_array( $cfg['client_secret'] ) ? $cfg['client_secret'] : array();
			$client_secret_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $client_secret_payload )
				: ( isset( $client_secret_payload['plaintext'] ) && '' !== (string) $client_secret_payload['plaintext'] );

			$refresh_payload = isset( $cfg['refresh_token'] ) && is_array( $cfg['refresh_token'] ) ? $cfg['refresh_token'] : array();
			$refresh_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $refresh_payload )
				: ( isset( $refresh_payload['plaintext'] ) && '' !== (string) $refresh_payload['plaintext'] );

			$folder_url = '';
			if ( '' !== $folder_id ) {
				$folder_url = esc_url_raw( 'https://drive.google.com/drive/folders/' . rawurlencode( $folder_id ) );
			}

			$config_safe = array(
				'client_id'            => $client_id,
				'client_secret_is_set' => (bool) $client_secret_is_set,
				'refresh_token_is_set' => (bool) $refresh_is_set,
				'connected_email'      => $connected_email,
				'connected_name'       => $connected_name,
				'connected_at'         => $connected_at,
				'scope'                => $scope,
				'folder_id'            => $folder_id,
				'folder_name'          => $folder_name,
				'folder_url'           => $folder_url,
			);
		} elseif ( 'dropbox' === $type ) {
			$app_key        = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
			$connected_email = isset( $cfg['connected_email'] ) ? sanitize_email( (string) $cfg['connected_email'] ) : '';
			$connected_name  = isset( $cfg['connected_name'] ) ? sanitize_text_field( (string) $cfg['connected_name'] ) : '';
			$connected_at    = isset( $cfg['connected_at'] ) ? max( 0, (int) $cfg['connected_at'] ) : 0;
			$account_id      = isset( $cfg['account_id'] ) ? sanitize_text_field( (string) $cfg['account_id'] ) : '';
			$scope           = isset( $cfg['scope'] ) ? sanitize_text_field( (string) $cfg['scope'] ) : '';
			$folder_path     = isset( $cfg['folder_path'] ) ? sanitize_text_field( (string) $cfg['folder_path'] ) : '';
			$folder_id       = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';

			$app_secret_payload = isset( $cfg['app_secret'] ) && is_array( $cfg['app_secret'] ) ? $cfg['app_secret'] : array();
			$app_secret_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $app_secret_payload )
				: ( isset( $app_secret_payload['plaintext'] ) && '' !== (string) $app_secret_payload['plaintext'] );

			$refresh_payload = isset( $cfg['refresh_token'] ) && is_array( $cfg['refresh_token'] ) ? $cfg['refresh_token'] : array();
			$refresh_is_set  = ( $this->crypto instanceof ASENHA_Site_Backup_Crypto )
				? $this->crypto->payload_has_secret( $refresh_payload )
				: ( isset( $refresh_payload['plaintext'] ) && '' !== (string) $refresh_payload['plaintext'] );

			if ( '' !== $folder_path ) {
				$folder_path = '/' . ltrim( $folder_path, '/' );
				$folder_path = rtrim( $folder_path, '/' );
			}

			$config_safe = array(
				'app_key'            => $app_key,
				'app_secret_is_set'  => (bool) $app_secret_is_set,
				'refresh_token_is_set' => (bool) $refresh_is_set,
				'connected_email'    => $connected_email,
				'connected_name'     => $connected_name,
				'connected_at'       => $connected_at,
				'account_id'         => $account_id,
				'scope'              => $scope,
				'folder_path'        => $folder_path,
				'folder_id'          => $folder_id,
			);
		}

		// Always include connection status metadata in safe output (non-secret).
		$config_safe = array_merge(
			is_array( $config_safe ) ? $config_safe : array(),
			$this->sanitize_connection_meta_for_safe_output( $cfg )
		);

		return array(
			'id'         => $id,
			'type'       => $type,
			'title'      => $title,
			'enabled'    => (bool) $enabled,
			'config'     => $config_safe,
			'created_at' => $created_at,
			'updated_at' => $updated_at,
		);
	}

	/**
	 * Sanitize connection metadata fields for storage (non-secret).
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate (merged) config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array{
	 *     connection_state:string,
	 *     connection_message:string,
	 *     connection_updated_at:int
	 * }
	 */
	private function sanitize_connection_meta_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$allowed_states = array( 'not_tested', 'connected', 'not_connected' );

		$state = '';
		if ( array_key_exists( 'connection_state', $cfg ) ) {
			$state = sanitize_key( (string) $cfg['connection_state'] );
		} elseif ( array_key_exists( 'connection_state', $existing_cfg ) ) {
			$state = sanitize_key( (string) $existing_cfg['connection_state'] );
		}
		if ( '' !== $state && ! in_array( $state, $allowed_states, true ) ) {
			$state = '';
		}

		$message = '';
		if ( array_key_exists( 'connection_message', $cfg ) ) {
			$message = sanitize_text_field( (string) $cfg['connection_message'] );
		} elseif ( array_key_exists( 'connection_message', $existing_cfg ) ) {
			$message = sanitize_text_field( (string) $existing_cfg['connection_message'] );
		}

		$updated_at = 0;
		if ( array_key_exists( 'connection_updated_at', $cfg ) ) {
			$updated_at = max( 0, (int) $cfg['connection_updated_at'] );
		} elseif ( array_key_exists( 'connection_updated_at', $existing_cfg ) ) {
			$updated_at = max( 0, (int) $existing_cfg['connection_updated_at'] );
		}

		return array(
			'connection_state'      => $state,
			'connection_message'    => $message,
			'connection_updated_at' => (int) $updated_at,
		);
	}

	/**
	 * Sanitize connection metadata fields for safe output (non-secret).
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg Stored config.
	 * @return array{
	 *     connection_state:string,
	 *     connection_message:string,
	 *     connection_updated_at:int
	 * }
	 */
	private function sanitize_connection_meta_for_safe_output( $cfg ) {
		$cfg = is_array( $cfg ) ? $cfg : array();

		$allowed_states = array( 'not_tested', 'connected', 'not_connected' );

		$state = isset( $cfg['connection_state'] ) ? sanitize_key( (string) $cfg['connection_state'] ) : '';
		if ( '' !== $state && ! in_array( $state, $allowed_states, true ) ) {
			$state = '';
		}

		$message = isset( $cfg['connection_message'] ) ? sanitize_text_field( (string) $cfg['connection_message'] ) : '';
		$updated_at = isset( $cfg['connection_updated_at'] ) ? max( 0, (int) $cfg['connection_updated_at'] ) : 0;

		return array(
			'connection_state'      => $state,
			'connection_message'    => $message,
			'connection_updated_at' => (int) $updated_at,
		);
	}

	/**
	 * Sanitize WP-site config for storage.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_wp_site_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$storage_site_url  = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
		$storage_site_url  = untrailingslashit( $storage_site_url );
		$parsed            = wp_parse_url( $storage_site_url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return new WP_Error( 'asenha_wp_site_invalid_url', __( 'Invalid storage site URL.', 'admin-site-enhancements' ) );
		}

		$storage_origin_id = isset( $cfg['storage_origin_id'] ) ? sanitize_text_field( (string) $cfg['storage_origin_id'] ) : '';
		if ( '' !== $storage_origin_id && ! wp_is_uuid( $storage_origin_id ) ) {
			$storage_origin_id = '';
		}

		$storage_base_url = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';
		$storage_base_url = untrailingslashit( $storage_base_url );
		if ( '' !== $storage_base_url ) {
			$base_parsed = wp_parse_url( $storage_base_url );
			$base_host   = is_array( $base_parsed ) && isset( $base_parsed['host'] ) ? strtolower( (string) $base_parsed['host'] ) : '';
			$stored_host = is_array( $parsed ) && isset( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';
			if ( '' !== $base_host && '' !== $stored_host && $base_host !== $stored_host ) {
				$storage_base_url = '';
			}
		}

		// Secret update uses a transient-like input key to avoid storing plaintext.
		$secret_raw = isset( $cfg['_secret_raw'] ) && is_string( $cfg['_secret_raw'] ) ? (string) $cfg['_secret_raw'] : '';

		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		$existing_secret_payload  = ( isset( $existing_cfg['secret'] ) && is_array( $existing_cfg['secret'] ) ) ? $existing_cfg['secret'] : array();
		$candidate_secret_payload = ( isset( $cfg['secret'] ) && is_array( $cfg['secret'] ) ) ? $cfg['secret'] : array();

		$secret_payload = array();
		if ( $payload_has_secret( $existing_secret_payload ) ) {
			$secret_payload = $existing_secret_payload;
		} elseif ( $payload_has_secret( $candidate_secret_payload ) ) {
			$secret_payload = $candidate_secret_payload;
		}

		if ( '' !== $secret_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$secret_payload = $this->crypto->encrypt_secret( $secret_raw );
			} else {
				$secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $secret_raw,
					'created_at' => time(),
				);
			}
		}

		return array(
			'storage_site_url'  => $storage_site_url,
			'storage_origin_id' => $storage_origin_id,
			'storage_base_url'  => $storage_base_url,
			'secret'            => $secret_payload,
		);
	}

	/**
	 * Sanitize Google Drive config for storage.
	 *
	 * - Preserves existing encrypted secrets when raw inputs are blank.
	 * - Allows explicit clearing of the refresh token (disconnect semantics).
	 * - Clears refresh token + connected metadata when OAuth client credentials change.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_google_drive_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$client_id = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
		$existing_client_id = isset( $existing_cfg['client_id'] ) ? sanitize_text_field( (string) $existing_cfg['client_id'] ) : '';

		// Secrets update uses transient-like raw keys to avoid storing plaintext.
		$client_secret_raw = isset( $cfg['_client_secret_raw'] ) && is_string( $cfg['_client_secret_raw'] ) ? (string) $cfg['_client_secret_raw'] : '';
		$refresh_raw       = isset( $cfg['_refresh_token_raw'] ) && is_string( $cfg['_refresh_token_raw'] ) ? (string) $cfg['_refresh_token_raw'] : '';
		$clear_refresh     = ! empty( $cfg['_refresh_token_clear'] );

		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		// Client secret payload (encrypted).
		$existing_client_secret_payload  = ( isset( $existing_cfg['client_secret'] ) && is_array( $existing_cfg['client_secret'] ) ) ? $existing_cfg['client_secret'] : array();
		$candidate_client_secret_payload = ( isset( $cfg['client_secret'] ) && is_array( $cfg['client_secret'] ) ) ? $cfg['client_secret'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_client_secret_plain   = ( isset( $cfg['client_secret'] ) && is_string( $cfg['client_secret'] ) ) ? (string) $cfg['client_secret'] : '';

		$client_secret_payload = array();
		if ( $payload_has_secret( $existing_client_secret_payload ) ) {
			$client_secret_payload = $existing_client_secret_payload;
		} elseif ( $payload_has_secret( $candidate_client_secret_payload ) ) {
			$client_secret_payload = $candidate_client_secret_payload;
		} elseif ( '' !== $candidate_client_secret_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$client_secret_payload = $this->crypto->encrypt_secret( $candidate_client_secret_plain );
			} else {
				$client_secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_client_secret_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $client_secret_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$client_secret_payload = $this->crypto->encrypt_secret( $client_secret_raw );
			} else {
				$client_secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $client_secret_raw,
					'created_at' => time(),
				);
			}
		}

		// Refresh token payload (encrypted).
		$existing_refresh_payload  = ( isset( $existing_cfg['refresh_token'] ) && is_array( $existing_cfg['refresh_token'] ) ) ? $existing_cfg['refresh_token'] : array();
		$candidate_refresh_payload = ( isset( $cfg['refresh_token'] ) && is_array( $cfg['refresh_token'] ) ) ? $cfg['refresh_token'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_refresh_plain   = ( isset( $cfg['refresh_token'] ) && is_string( $cfg['refresh_token'] ) ) ? (string) $cfg['refresh_token'] : '';

		$refresh_payload = array();
		if ( $payload_has_secret( $existing_refresh_payload ) ) {
			$refresh_payload = $existing_refresh_payload;
		} elseif ( $payload_has_secret( $candidate_refresh_payload ) ) {
			$refresh_payload = $candidate_refresh_payload;
		} elseif ( '' !== $candidate_refresh_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$refresh_payload = $this->crypto->encrypt_secret( $candidate_refresh_plain );
			} else {
				$refresh_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_refresh_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $refresh_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$refresh_payload = $this->crypto->encrypt_secret( $refresh_raw );
			} else {
				$refresh_payload = array(
					'method'     => 'none',
					'plaintext'  => $refresh_raw,
					'created_at' => time(),
				);
			}
		}

		// If OAuth client identity changed, clear refresh token + connected metadata (must re-connect).
		$client_id_changed     = ( '' !== $existing_client_id && '' !== $client_id && $existing_client_id !== $client_id );
		$client_secret_changed = ( '' !== $client_secret_raw );
		if ( $client_id_changed || $client_secret_changed ) {
			$refresh_payload = array();
			$clear_refresh   = true;
		}

		if ( $clear_refresh ) {
			$refresh_payload = array();
		}

		$scope = isset( $cfg['scope'] ) ? sanitize_text_field( (string) $cfg['scope'] ) : ( isset( $existing_cfg['scope'] ) ? sanitize_text_field( (string) $existing_cfg['scope'] ) : '' );

		$connected_email = isset( $cfg['connected_email'] ) ? sanitize_email( (string) $cfg['connected_email'] ) : ( isset( $existing_cfg['connected_email'] ) ? sanitize_email( (string) $existing_cfg['connected_email'] ) : '' );
		$connected_name  = isset( $cfg['connected_name'] ) ? sanitize_text_field( (string) $cfg['connected_name'] ) : ( isset( $existing_cfg['connected_name'] ) ? sanitize_text_field( (string) $existing_cfg['connected_name'] ) : '' );
		$connected_at    = isset( $cfg['connected_at'] ) ? max( 0, (int) $cfg['connected_at'] ) : ( isset( $existing_cfg['connected_at'] ) ? max( 0, (int) $existing_cfg['connected_at'] ) : 0 );

		$folder_id   = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : ( isset( $existing_cfg['folder_id'] ) ? sanitize_text_field( (string) $existing_cfg['folder_id'] ) : '' );
		$folder_name = isset( $cfg['folder_name'] ) ? sanitize_text_field( (string) $cfg['folder_name'] ) : ( isset( $existing_cfg['folder_name'] ) ? sanitize_text_field( (string) $existing_cfg['folder_name'] ) : '' );

		// If we've cleared refresh token, also clear connected metadata and folder selection.
		if ( $clear_refresh ) {
			$connected_email = '';
			$connected_name  = '';
			$connected_at    = 0;
			$folder_id       = '';
			$folder_name     = '';
			$scope           = '';
		}

		return array(
			'client_id'      => $client_id,
			'client_secret'  => $client_secret_payload,
			'refresh_token'  => $refresh_payload,
			'connected_email'=> $connected_email,
			'connected_name' => $connected_name,
			'connected_at'   => $connected_at,
			'scope'          => $scope,
			'folder_id'      => $folder_id,
			'folder_name'    => $folder_name,
		);
	}

	/**
	 * Sanitize Dropbox config for storage.
	 *
	 * - Preserves existing encrypted secrets when raw inputs are blank.
	 * - Allows explicit clearing of the refresh token (disconnect semantics).
	 * - Clears refresh token + connected metadata when OAuth client credentials change.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_dropbox_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$app_key          = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
		$existing_app_key = isset( $existing_cfg['app_key'] ) ? sanitize_text_field( (string) $existing_cfg['app_key'] ) : '';

		// Secrets update uses transient-like raw keys to avoid storing plaintext.
		$app_secret_raw = isset( $cfg['_app_secret_raw'] ) && is_string( $cfg['_app_secret_raw'] ) ? (string) $cfg['_app_secret_raw'] : '';
		$refresh_raw    = isset( $cfg['_refresh_token_raw'] ) && is_string( $cfg['_refresh_token_raw'] ) ? (string) $cfg['_refresh_token_raw'] : '';
		$clear_refresh  = ! empty( $cfg['_refresh_token_clear'] );

		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		// App secret payload (encrypted).
		$existing_app_secret_payload  = ( isset( $existing_cfg['app_secret'] ) && is_array( $existing_cfg['app_secret'] ) ) ? $existing_cfg['app_secret'] : array();
		$candidate_app_secret_payload = ( isset( $cfg['app_secret'] ) && is_array( $cfg['app_secret'] ) ) ? $cfg['app_secret'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_app_secret_plain   = ( isset( $cfg['app_secret'] ) && is_string( $cfg['app_secret'] ) ) ? (string) $cfg['app_secret'] : '';

		$app_secret_payload = array();
		if ( $payload_has_secret( $existing_app_secret_payload ) ) {
			$app_secret_payload = $existing_app_secret_payload;
		} elseif ( $payload_has_secret( $candidate_app_secret_payload ) ) {
			$app_secret_payload = $candidate_app_secret_payload;
		} elseif ( '' !== $candidate_app_secret_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$app_secret_payload = $this->crypto->encrypt_secret( $candidate_app_secret_plain );
			} else {
				$app_secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_app_secret_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $app_secret_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$app_secret_payload = $this->crypto->encrypt_secret( $app_secret_raw );
			} else {
				$app_secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $app_secret_raw,
					'created_at' => time(),
				);
			}
		}

		// Refresh token payload (encrypted).
		$existing_refresh_payload  = ( isset( $existing_cfg['refresh_token'] ) && is_array( $existing_cfg['refresh_token'] ) ) ? $existing_cfg['refresh_token'] : array();
		$candidate_refresh_payload = ( isset( $cfg['refresh_token'] ) && is_array( $cfg['refresh_token'] ) ) ? $cfg['refresh_token'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_refresh_plain   = ( isset( $cfg['refresh_token'] ) && is_string( $cfg['refresh_token'] ) ) ? (string) $cfg['refresh_token'] : '';

		$refresh_payload = array();
		if ( $payload_has_secret( $existing_refresh_payload ) ) {
			$refresh_payload = $existing_refresh_payload;
		} elseif ( $payload_has_secret( $candidate_refresh_payload ) ) {
			$refresh_payload = $candidate_refresh_payload;
		} elseif ( '' !== $candidate_refresh_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$refresh_payload = $this->crypto->encrypt_secret( $candidate_refresh_plain );
			} else {
				$refresh_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_refresh_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $refresh_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$refresh_payload = $this->crypto->encrypt_secret( $refresh_raw );
			} else {
				$refresh_payload = array(
					'method'     => 'none',
					'plaintext'  => $refresh_raw,
					'created_at' => time(),
				);
			}
		}

		// If OAuth client identity changed, clear refresh token + connected metadata (must re-connect).
		$app_key_changed     = ( '' !== $existing_app_key && '' !== $app_key && $existing_app_key !== $app_key );
		$app_secret_changed  = ( '' !== $app_secret_raw );
		if ( $app_key_changed || $app_secret_changed ) {
			$refresh_payload = array();
			$clear_refresh   = true;
		}

		if ( $clear_refresh ) {
			$refresh_payload = array();
		}

		$scope = isset( $cfg['scope'] ) ? sanitize_text_field( (string) $cfg['scope'] ) : ( isset( $existing_cfg['scope'] ) ? sanitize_text_field( (string) $existing_cfg['scope'] ) : '' );

		$connected_email = isset( $cfg['connected_email'] ) ? sanitize_email( (string) $cfg['connected_email'] ) : ( isset( $existing_cfg['connected_email'] ) ? sanitize_email( (string) $existing_cfg['connected_email'] ) : '' );
		$connected_name  = isset( $cfg['connected_name'] ) ? sanitize_text_field( (string) $cfg['connected_name'] ) : ( isset( $existing_cfg['connected_name'] ) ? sanitize_text_field( (string) $existing_cfg['connected_name'] ) : '' );
		$connected_at    = isset( $cfg['connected_at'] ) ? max( 0, (int) $cfg['connected_at'] ) : ( isset( $existing_cfg['connected_at'] ) ? max( 0, (int) $existing_cfg['connected_at'] ) : 0 );
		$account_id      = isset( $cfg['account_id'] ) ? sanitize_text_field( (string) $cfg['account_id'] ) : ( isset( $existing_cfg['account_id'] ) ? sanitize_text_field( (string) $existing_cfg['account_id'] ) : '' );

		$folder_path = isset( $cfg['folder_path'] ) ? sanitize_text_field( (string) $cfg['folder_path'] ) : ( isset( $existing_cfg['folder_path'] ) ? sanitize_text_field( (string) $existing_cfg['folder_path'] ) : '' );
		$folder_id   = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : ( isset( $existing_cfg['folder_id'] ) ? sanitize_text_field( (string) $existing_cfg['folder_id'] ) : '' );

		if ( '' !== $folder_path ) {
			$folder_path = '/' . ltrim( $folder_path, '/' );
			$folder_path = rtrim( $folder_path, '/' );
		}

		// If we've cleared refresh token, also clear connected metadata and folder selection.
		if ( $clear_refresh ) {
			$connected_email = '';
			$connected_name  = '';
			$connected_at    = 0;
			$account_id      = '';
			$folder_path     = '';
			$folder_id       = '';
			$scope           = '';
		}

		return array(
			'app_key'         => $app_key,
			'app_secret'      => $app_secret_payload,
			'refresh_token'   => $refresh_payload,
			'connected_email' => $connected_email,
			'connected_name'  => $connected_name,
			'connected_at'    => $connected_at,
			'account_id'      => $account_id,
			'scope'           => $scope,
			'folder_path'     => $folder_path,
			'folder_id'       => $folder_id,
		);
	}

	/**
	 * Sanitize Amazon S3 config for storage.
	 *
	 * - Preserves existing encrypted secret access key when raw input is blank.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_s3_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$bucket        = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : ( isset( $existing_cfg['bucket'] ) ? sanitize_text_field( (string) $existing_cfg['bucket'] ) : '' );
		$region        = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : ( isset( $existing_cfg['region'] ) ? sanitize_text_field( (string) $existing_cfg['region'] ) : '' );
		$prefix        = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : ( isset( $existing_cfg['prefix'] ) ? sanitize_text_field( (string) $existing_cfg['prefix'] ) : '' );
		$access_key_id = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : ( isset( $existing_cfg['access_key_id'] ) ? sanitize_text_field( (string) $existing_cfg['access_key_id'] ) : '' );

		$bucket = strtolower( trim( (string) $bucket ) );
		// Normalize common bucket inputs to bucket name.
		// - arn:aws:s3:::my-bucket => my-bucket
		// - s3://my-bucket         => my-bucket
		if ( 1 === preg_match( '#^arn:aws:s3:::(?P<bucket>[a-z0-9][a-z0-9.-]{1,61}[a-z0-9])$#', $bucket, $m ) ) {
			$bucket = isset( $m['bucket'] ) ? (string) $m['bucket'] : $bucket;
		} elseif ( 1 === preg_match( '#^s3://(?P<bucket>[^/]+)$#', $bucket, $m ) ) {
			$bucket = isset( $m['bucket'] ) ? strtolower( trim( (string) $m['bucket'] ) ) : $bucket;
		}

		// Bucket must be a bucket name (not an ARN).
		if ( '' !== $bucket && 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket ) ) {
			return new WP_Error(
				'asenha_s3_invalid_bucket',
				__( 'S3 bucket must be a bucket name (not an ARN).', 'admin-site-enhancements' )
			);
		}
		$region = strtolower( trim( (string) $region ) );
		if ( '' === $region ) {
			$region = 'us-east-1';
		}

		$prefix = str_replace( '\\', '/', (string) $prefix );
		$prefix = preg_replace( '#/+#', '/', $prefix );
		$prefix = trim( $prefix );
		$prefix = str_replace( "\0", '', $prefix );
		$prefix = ltrim( $prefix, '/' );
		$prefix = rtrim( $prefix, '/' );
		if ( preg_match( '#(^|/)\.\.(?:/|$)#', $prefix ) ) {
			$prefix = '';
		}

		if ( '' === $bucket ) {
			return new WP_Error( 'asenha_s3_missing_bucket', __( 'S3 bucket is required.', 'admin-site-enhancements' ) );
		}
		if ( '' === $access_key_id ) {
			return new WP_Error( 'asenha_s3_missing_access_key', __( 'S3 access key ID is required.', 'admin-site-enhancements' ) );
		}

		// Secret update uses a transient-like input key to avoid storing plaintext.
		$secret_raw = isset( $cfg['_secret_access_key_raw'] ) && is_string( $cfg['_secret_access_key_raw'] ) ? (string) $cfg['_secret_access_key_raw'] : '';

		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		$existing_secret_payload  = ( isset( $existing_cfg['secret_access_key'] ) && is_array( $existing_cfg['secret_access_key'] ) ) ? $existing_cfg['secret_access_key'] : array();
		$candidate_secret_payload = ( isset( $cfg['secret_access_key'] ) && is_array( $cfg['secret_access_key'] ) ) ? $cfg['secret_access_key'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_secret_plain   = ( isset( $cfg['secret_access_key'] ) && is_string( $cfg['secret_access_key'] ) ) ? (string) $cfg['secret_access_key'] : '';

		$secret_payload = array();
		if ( $payload_has_secret( $existing_secret_payload ) ) {
			$secret_payload = $existing_secret_payload;
		} elseif ( $payload_has_secret( $candidate_secret_payload ) ) {
			$secret_payload = $candidate_secret_payload;
		} elseif ( '' !== $candidate_secret_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$secret_payload = $this->crypto->encrypt_secret( $candidate_secret_plain );
			} else {
				$secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_secret_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $secret_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$secret_payload = $this->crypto->encrypt_secret( $secret_raw );
			} else {
				$secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $secret_raw,
					'created_at' => time(),
				);
			}
		}

		return array(
			'bucket'            => $bucket,
			'region'            => $region,
			'prefix'            => $prefix,
			'access_key_id'     => $access_key_id,
			'secret_access_key' => $secret_payload,
		);
	}

	/**
	 * Sanitize S3-compatible config for storage.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_s3_compatible_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$endpoint_url = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : ( isset( $existing_cfg['endpoint_url'] ) ? esc_url_raw( (string) $existing_cfg['endpoint_url'] ) : '' );
		$bucket       = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : ( isset( $existing_cfg['bucket'] ) ? sanitize_text_field( (string) $existing_cfg['bucket'] ) : '' );
		$region       = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : ( isset( $existing_cfg['region'] ) ? sanitize_text_field( (string) $existing_cfg['region'] ) : '' );
		$prefix       = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : ( isset( $existing_cfg['prefix'] ) ? sanitize_text_field( (string) $existing_cfg['prefix'] ) : '' );
		$access_key_id = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : ( isset( $existing_cfg['access_key_id'] ) ? sanitize_text_field( (string) $existing_cfg['access_key_id'] ) : '' );
		$force_path_style = array_key_exists( 'force_path_style', $cfg )
			? ! empty( $cfg['force_path_style'] )
			: ! empty( $existing_cfg['force_path_style'] );

		$endpoint_url = untrailingslashit( $endpoint_url );
		$endpoint     = wp_parse_url( $endpoint_url );
		$scheme       = is_array( $endpoint ) && isset( $endpoint['scheme'] ) ? strtolower( (string) $endpoint['scheme'] ) : '';
		$host         = is_array( $endpoint ) && isset( $endpoint['host'] ) ? (string) $endpoint['host'] : '';
		if ( '' === $endpoint_url || '' === $scheme || '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'asenha_s3_compatible_invalid_endpoint', __( 'S3-compatible endpoint URL is invalid.', 'admin-site-enhancements' ) );
		}

		$bucket = strtolower( trim( (string) $bucket ) );
		if ( 1 === preg_match( '#^s3://(?P<bucket>[^/]+)$#', $bucket, $m ) ) {
			$bucket = isset( $m['bucket'] ) ? strtolower( trim( (string) $m['bucket'] ) ) : $bucket;
		}
		if ( '' !== $bucket && 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket ) ) {
			return new WP_Error(
				'asenha_s3_compatible_invalid_bucket',
				__( 'S3-compatible bucket must be a valid bucket name.', 'admin-site-enhancements' )
			);
		}

		$region = strtolower( trim( (string) $region ) );
		if ( '' === $region ) {
			$region = 'auto';
		}
		if ( 'auto' !== $region && 1 !== preg_match( '/^[a-z0-9-]+$/', $region ) ) {
			return new WP_Error( 'asenha_s3_compatible_invalid_region', __( 'S3-compatible region is invalid.', 'admin-site-enhancements' ) );
		}

		$prefix = str_replace( '\\', '/', (string) $prefix );
		$prefix = preg_replace( '#/+#', '/', $prefix );
		$prefix = trim( $prefix );
		$prefix = str_replace( "\0", '', $prefix );
		$prefix = ltrim( $prefix, '/' );
		$prefix = rtrim( $prefix, '/' );
		if ( preg_match( '#(^|/)\.\.(?:/|$)#', $prefix ) ) {
			$prefix = '';
		}

		if ( '' === $bucket ) {
			return new WP_Error( 'asenha_s3_compatible_missing_bucket', __( 'S3-compatible bucket is required.', 'admin-site-enhancements' ) );
		}
		if ( '' === $access_key_id ) {
			return new WP_Error( 'asenha_s3_compatible_missing_access_key', __( 'S3-compatible access key ID is required.', 'admin-site-enhancements' ) );
		}

		$secret_raw = isset( $cfg['_secret_access_key_raw'] ) && is_string( $cfg['_secret_access_key_raw'] ) ? (string) $cfg['_secret_access_key_raw'] : '';

		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		$existing_secret_payload  = ( isset( $existing_cfg['secret_access_key'] ) && is_array( $existing_cfg['secret_access_key'] ) ) ? $existing_cfg['secret_access_key'] : array();
		$candidate_secret_payload = ( isset( $cfg['secret_access_key'] ) && is_array( $cfg['secret_access_key'] ) ) ? $cfg['secret_access_key'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_secret_plain   = ( isset( $cfg['secret_access_key'] ) && is_string( $cfg['secret_access_key'] ) ) ? (string) $cfg['secret_access_key'] : '';

		$secret_payload = array();
		if ( $payload_has_secret( $existing_secret_payload ) ) {
			$secret_payload = $existing_secret_payload;
		} elseif ( $payload_has_secret( $candidate_secret_payload ) ) {
			$secret_payload = $candidate_secret_payload;
		} elseif ( '' !== $candidate_secret_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$secret_payload = $this->crypto->encrypt_secret( $candidate_secret_plain );
			} else {
				$secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_secret_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $secret_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$secret_payload = $this->crypto->encrypt_secret( $secret_raw );
			} else {
				$secret_payload = array(
					'method'     => 'none',
					'plaintext'  => $secret_raw,
					'created_at' => time(),
				);
			}
		}

		return array(
			'endpoint_url'      => $endpoint_url,
			'bucket'            => $bucket,
			'region'            => $region,
			'prefix'            => $prefix,
			'access_key_id'     => $access_key_id,
			'force_path_style'  => (bool) $force_path_style,
			'secret_access_key' => $secret_payload,
		);
	}

	/**
	 * Get decrypted Google Drive client secret for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string Client secret plaintext or empty string on failure.
	 */
	public function get_google_drive_client_secret_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'google_drive' !== (string) $remote['type'] ) {
			return '';
		}
		$cfg     = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['client_secret'] ) && is_array( $cfg['client_secret'] ) ? $cfg['client_secret'] : array();
		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}
		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get decrypted Google Drive refresh token for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string Refresh token plaintext or empty string on failure.
	 */
	public function get_google_drive_refresh_token_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'google_drive' !== (string) $remote['type'] ) {
			return '';
		}
		$cfg     = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['refresh_token'] ) && is_array( $cfg['refresh_token'] ) ? $cfg['refresh_token'] : array();
		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}
		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get decrypted Dropbox app secret for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string App secret plaintext or empty string on failure.
	 */
	public function get_dropbox_app_secret_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'dropbox' !== (string) $remote['type'] ) {
			return '';
		}
		$cfg     = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['app_secret'] ) && is_array( $cfg['app_secret'] ) ? $cfg['app_secret'] : array();
		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}
		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get decrypted Dropbox refresh token for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string Refresh token plaintext or empty string on failure.
	 */
	public function get_dropbox_refresh_token_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'dropbox' !== (string) $remote['type'] ) {
			return '';
		}
		$cfg     = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['refresh_token'] ) && is_array( $cfg['refresh_token'] ) ? $cfg['refresh_token'] : array();
		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}
		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get decrypted Amazon S3 secret access key for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string Secret access key plaintext or empty string on failure.
	 */
	public function get_s3_secret_access_key_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 's3' !== (string) $remote['type'] ) {
			return '';
		}

		$cfg     = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['secret_access_key'] ) && is_array( $cfg['secret_access_key'] ) ? $cfg['secret_access_key'] : array();

		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}

		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get decrypted S3-compatible secret access key for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string Secret access key plaintext or empty string on failure.
	 */
	public function get_s3_compatible_secret_access_key_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 's3_compatible' !== (string) $remote['type'] ) {
			return '';
		}

		$cfg     = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['secret_access_key'] ) && is_array( $cfg['secret_access_key'] ) ? $cfg['secret_access_key'] : array();

		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}

		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Get decrypted WP-site secret key for a remote location (server-side only).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Remote location ID.
	 * @return string Secret key plaintext or empty string on failure.
	 */
	public function get_wp_site_secret_plaintext( $location_id ) {
		$remote = $this->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'wp_site' !== (string) $remote['type'] ) {
			return '';
		}
		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$payload = isset( $cfg['secret'] ) && is_array( $cfg['secret'] ) ? $cfg['secret'] : array();
		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			return (string) $this->crypto->decrypt_secret( $payload );
		}
		return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
	}

	/**
	 * Sanitize SFTP config for storage.
	 *
	 * - Preserves existing encrypted password when password is blank.
	 * - Resets created_dirs allowlist when identity changes.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_sftp_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$host     = isset( $cfg['host'] ) ? sanitize_text_field( (string) $cfg['host'] ) : '';
		$port     = isset( $cfg['port'] ) ? absint( $cfg['port'] ) : 22;
		$username = isset( $cfg['username'] ) ? sanitize_text_field( (string) $cfg['username'] ) : '';
		$path     = isset( $cfg['path'] ) ? (string) $cfg['path'] : '';
		$path     = $this->normalize_remote_path( $path );
		$base_path = $this->get_sftp_browse_base_path_from_username( $username );

		// Password update uses a transient-like input key to avoid storing plaintext.
		$password_raw = isset( $cfg['_password_raw'] ) && is_string( $cfg['_password_raw'] ) ? (string) $cfg['_password_raw'] : '';

		// Clamp the saved path to /home/{username} to prevent browsing outside.
		$path = $this->clamp_remote_path_to_base( $path, $base_path );

		$identity_old = $this->build_sftp_identity( $existing_cfg );
		$identity_new = $this->build_sftp_identity(
			array(
				'host'     => $host,
				'port'     => $port,
				'username' => $username,
			)
		);

		$created_dirs = ( isset( $existing_cfg['created_dirs'] ) && is_array( $existing_cfg['created_dirs'] ) ) ? $existing_cfg['created_dirs'] : array();
		if ( '' !== $identity_old && $identity_old !== $identity_new ) {
			$created_dirs = array();
		}
		if ( isset( $cfg['created_dirs'] ) && is_array( $cfg['created_dirs'] ) ) {
			// Accept caller-provided list (still normalized).
			$created_dirs = $cfg['created_dirs'];
		}

		/*
		 * Password payload:
		 * - Prefer existing stored encrypted payload when present.
		 * - Fall back to candidate payload if supplied (important for v1->v2 migration).
		 * - As a legacy fallback, accept a plaintext string in $cfg['password'] and encrypt it.
		 */
		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		$existing_password_payload  = ( isset( $existing_cfg['password'] ) && is_array( $existing_cfg['password'] ) ) ? $existing_cfg['password'] : array();
		$candidate_password_payload = ( isset( $cfg['password'] ) && is_array( $cfg['password'] ) ) ? $cfg['password'] : array();
		// Legacy: some older versions may have stored plaintext string under `password`.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_password_plain   = ( isset( $cfg['password'] ) && is_string( $cfg['password'] ) ) ? (string) $cfg['password'] : '';

		$password_payload = array();
		if ( $payload_has_secret( $existing_password_payload ) ) {
			$password_payload = $existing_password_payload;
		} elseif ( $payload_has_secret( $candidate_password_payload ) ) {
			$password_payload = $candidate_password_payload;
		} elseif ( '' !== $candidate_password_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$password_payload = $this->crypto->encrypt_secret( $candidate_password_plain );
			} else {
				$password_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_password_plain,
					'created_at' => time(),
				);
			}
		}
		if ( '' !== $password_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$password_payload = $this->crypto->encrypt_secret( $password_raw );
			} else {
				$password_payload = array(
					'method'     => 'none',
					'plaintext'  => $password_raw,
					'created_at' => time(),
				);
			}
		}

		$out = array(
			'host'        => $host,
			'port'        => ( $port > 0 && $port <= 65535 ) ? $port : 22,
			'username'    => $username,
			'path'        => $path,
			'password'    => $password_payload,
			'identity'    => $identity_new,
			'created_dirs' => array_values( array_unique( array_filter( array_map( array( $this, 'normalize_remote_path' ), (array) $created_dirs ) ) ) ),
		);

		return $out;
	}

	/**
	 * Sanitize WebDAV config for storage.
	 *
	 * - Preserves the existing encrypted password when password input is blank.
	 *
	 * @since 8.7.0
	 *
	 * @param array $cfg          Candidate config.
	 * @param array $existing_cfg Existing stored config.
	 * @return array|WP_Error
	 */
	private function sanitize_webdav_config_for_storage( $cfg, $existing_cfg ) {
		$cfg          = is_array( $cfg ) ? $cfg : array();
		$existing_cfg = is_array( $existing_cfg ) ? $existing_cfg : array();

		$base_url = isset( $cfg['base_url'] ) ? esc_url_raw( (string) $cfg['base_url'] ) : ( isset( $existing_cfg['base_url'] ) ? esc_url_raw( (string) $existing_cfg['base_url'] ) : '' );
		$username = isset( $cfg['username'] ) ? sanitize_text_field( (string) $cfg['username'] ) : ( isset( $existing_cfg['username'] ) ? sanitize_text_field( (string) $existing_cfg['username'] ) : '' );
		$path     = isset( $cfg['path'] ) ? (string) $cfg['path'] : ( isset( $existing_cfg['path'] ) ? (string) $existing_cfg['path'] : '/' );
		$path     = $this->normalize_remote_path( $path );

		$base_url = untrailingslashit( $base_url );
		$parsed   = wp_parse_url( $base_url );
		$scheme   = is_array( $parsed ) && isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
		$host     = is_array( $parsed ) && isset( $parsed['host'] ) ? (string) $parsed['host'] : '';

		if ( '' === $base_url || '' === $scheme || '' === $host || 'https' !== $scheme ) {
			return new WP_Error( 'asenha_webdav_invalid_url', __( 'WebDAV URL must be a valid HTTPS URL.', 'admin-site-enhancements' ) );
		}

		if ( '' === $username ) {
			return new WP_Error( 'asenha_webdav_missing_username', __( 'WebDAV username is required.', 'admin-site-enhancements' ) );
		}

		$password_raw = isset( $cfg['_password_raw'] ) && is_string( $cfg['_password_raw'] ) ? (string) $cfg['_password_raw'] : '';

		$payload_has_secret = function( $payload ) {
			$payload = is_array( $payload ) ? $payload : array();
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				return $this->crypto->payload_has_secret( $payload );
			}
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		};

		$existing_password_payload  = ( isset( $existing_cfg['password'] ) && is_array( $existing_cfg['password'] ) ) ? $existing_cfg['password'] : array();
		$candidate_password_payload = ( isset( $cfg['password'] ) && is_array( $cfg['password'] ) ) ? $cfg['password'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$candidate_password_plain   = ( isset( $cfg['password'] ) && is_string( $cfg['password'] ) ) ? (string) $cfg['password'] : '';

		$password_payload = array();
		if ( $payload_has_secret( $existing_password_payload ) ) {
			$password_payload = $existing_password_payload;
		} elseif ( $payload_has_secret( $candidate_password_payload ) ) {
			$password_payload = $candidate_password_payload;
		} elseif ( '' !== $candidate_password_plain ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$password_payload = $this->crypto->encrypt_secret( $candidate_password_plain );
			} else {
				$password_payload = array(
					'method'     => 'none',
					'plaintext'  => $candidate_password_plain,
					'created_at' => time(),
				);
			}
		}

		if ( '' !== $password_raw ) {
			if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$password_payload = $this->crypto->encrypt_secret( $password_raw );
			} else {
				$password_payload = array(
					'method'     => 'none',
					'plaintext'  => $password_raw,
					'created_at' => time(),
				);
			}
		}

		return array(
			'base_url' => $base_url,
			'username' => $username,
			'path'     => $path,
			'password' => $password_payload,
		);
	}

	/**
	 * Build an identity string for the current SFTP connection settings.
	 *
	 * @since 8.7.0
	 *
	 * @param array $sftp SFTP settings array.
	 * @return string
	 */
	private function build_sftp_identity( $sftp ) {
		$sftp = is_array( $sftp ) ? $sftp : array();
		$host = isset( $sftp['host'] ) ? sanitize_text_field( (string) $sftp['host'] ) : '';
		$port = isset( $sftp['port'] ) ? absint( $sftp['port'] ) : 22;
		$user = isset( $sftp['username'] ) ? sanitize_text_field( (string) $sftp['username'] ) : '';
		if ( '' === $host || '' === $user ) {
			return '';
		}
		if ( $port <= 0 || $port > 65535 ) {
			$port = 22;
		}
		return strtolower( $host ) . ':' . (string) $port . ':' . strtolower( $user );
	}
}

