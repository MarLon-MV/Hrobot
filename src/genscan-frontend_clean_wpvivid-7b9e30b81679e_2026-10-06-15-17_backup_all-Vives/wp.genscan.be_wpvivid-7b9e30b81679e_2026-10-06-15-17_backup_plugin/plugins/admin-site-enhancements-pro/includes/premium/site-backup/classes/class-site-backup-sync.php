<?php
/**
 * Site Backup Sync Orchestrator Class
 *
 * Manages push/pull sync sessions between two WordPress sites,
 * coordinating database sync, file sync, and finalization.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync
 */
class ASENHA_Site_Backup_Sync {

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
	 * Sync DB handler instance
	 *
	 * @var ASENHA_Site_Backup_Sync_DB
	 */
	private $sync_db;

	/**
	 * Sync Files handler instance
	 *
	 * @var ASENHA_Site_Backup_Sync_Files
	 */
	private $sync_files;

	/**
	 * Per-component byte costs used to weight the overall progress bar.
	 *
	 * Populated from $cursor['weights'] on every worker invocation via
	 * apply_cursor_weights() so both fresh workers and successor workers
	 * see the same weights. Shape matches compute_sync_cost_weights():
	 *
	 *   array(
	 *       'database'         => array( 'bytes' => int, 'rows'  => int ),
	 *       'media'            => array( 'bytes' => int, 'files' => int ),
	 *       'themes'           => array( 'bytes' => int, 'files' => int ),
	 *       'plugins'          => array( 'bytes' => int, 'files' => int ),
	 *       'other_wp_content' => array( 'bytes' => int, 'files' => int ),
	 *       'total_bytes'      => int,
	 *   )
	 *
	 * Empty until the preparing phase has run. When empty the aggregator
	 * falls back to the legacy equal-weight mean.
	 *
	 * @var array
	 */
	private $sync_weights = array();

	/**
	 * Temporary table prefix used during sync
	 *
	 * @var string
	 */
	const TEMP_TABLE_PREFIX = '_sync_';

	/**
	 * Option name for sync settings
	 *
	 * @var string
	 */
	const SETTINGS_OPTION = 'asenha_sync_settings';

	/**
	 * Option read by the temporary MU quarantine guard.
	 *
	 * @var string
	 */
	const PLUGIN_QUARANTINE_GUARD_OPTION = 'asenha_sync_plugin_quarantine_guard';

	/**
	 * Temporary MU plugin filename used to enforce quarantine before regular plugins load.
	 *
	 * @var string
	 */
	const PLUGIN_QUARANTINE_GUARD_FILE = '000-asenha-sync-quarantine.php';

	/**
	 * Default HTTP timeout for sync requests (in seconds)
	 *
	 * @var int
	 */
	const DEFAULT_TIMEOUT = 60;

	/**
	 * Default batch size for database rows per chunk
	 *
	 * @var int
	 */
	const DEFAULT_DB_BATCH_SIZE = 100;

	/**
	 * Default HTTP timeout for a single DB import-chunk request (in seconds).
	 *
	 * Kept deliberately smaller than the top-level DEFAULT_TIMEOUT so that a
	 * remote target whose PHP-FPM is hung on a chunk can't pin the source
	 * worker down longer than one bounded worker budget. A stuck chunk will
	 * surface as a WP_Error within this window and get retried by the
	 * watchdog respawn loop instead of silently taking the whole sync down.
	 *
	 * @var int
	 */
	const DEFAULT_CHUNK_REMOTE_TIMEOUT = 60;

	/**
	 * Wall-clock budget (in seconds) for one bounded worker invocation.
	 *
	 * Default (50s) assumes a capable host and still stays below the common
	 * 60s nginx fastcgi_read_timeout / PHP-FPM request_terminate_timeout
	 * ceilings, as well as Cloudflare's 100s edge cap, so a single worker
	 * round completes before any web-server-level timeout can kill it.
	 *
	 * When the Site Backup and Migration "high-compatibility mode" setting
	 * is enabled, this is filtered down to a safer 25s via
	 * `asenha_sync_worker_budget_seconds` (see site-backup.php), which suits
	 * restrictive shared hosts with aggressive FPM/LiteSpeed limits.
	 *
	 * @var int
	 */
	const SYNC_WORKER_BUDGET_SECONDS = 50;

	/**
	 * Max number of chunks processed per bounded worker invocation.
	 *
	 * Secondary safety cap alongside the wall-clock budget, protecting
	 * against fast chunks accumulating memory even when the wall-clock
	 * budget hasn't been exhausted.
	 *
	 * Default (250) suits capable hosts. When the Site Backup and Migration
	 * "high-compatibility mode" setting is enabled, this is filtered down
	 * to 50 via `asenha_sync_worker_max_chunks` (see site-backup.php) to
	 * keep per-worker memory usage low on constrained environments.
	 *
	 * @var int
	 */
	const SYNC_WORKER_MAX_CHUNKS = 250;

	/**
	 * Progress file staleness threshold (in seconds) before the watchdog
	 * will respawn the worker for a sync in a non-terminal state.
	 *
	 * Default (15s) is safe because `is_worker_lock_held()` is consulted
	 * FIRST inside `maybe_respawn_stalled_sync()` and short-circuits while
	 * a live worker holds its lock - so slow 60s remote-HTTP chunks, or an
	 * in-progress fresh worker that hasn't yet written its first heartbeat,
	 * cannot false-positive-respawn. The threshold only ever fires when a
	 * worker has actually gone away (lock released, successor loopback
	 * never took over), which is exactly the "smoother progress on larger
	 * tables" recovery case.
	 *
	 * When the Site Backup and Migration "high-compatibility mode" setting
	 * is enabled, this is filtered up to 30s via the
	 * `asenha_sync_stall_threshold_seconds` filter registered in
	 * site-backup.php. 30s is a quarter of the legacy 120s value but still
	 * several multiples of any realistic lock-handoff gap on slow hosts.
	 *
	 * @var int
	 */
	const SYNC_STALL_THRESHOLD_SECONDS = 15;

	/**
	 * Maximum number of watchdog respawns per sync_id. Once exceeded the
	 * sync is marked failed with a clear stall message to prevent an
	 * unrecoverable loop on a truly broken target/source.
	 *
	 * @var int
	 */
	const SYNC_MAX_WATCHDOG_RESPAWNS = 20;

	/**
	 * Worker lock TTL (in seconds). A crashed worker that never released
	 * its lock will have the lock auto-expire after this window so the
	 * watchdog can respawn a fresh worker instead of being jammed forever.
	 *
	 * @var int
	 */
	const SYNC_WORKER_LOCK_TTL_SECONDS = 300;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper     = new ASENHA_Site_Backup_Helper();
		$this->logger     = new ASENHA_Site_Backup_Logger();
		$this->sync_db    = new ASENHA_Site_Backup_Sync_DB();
		$this->sync_files = new ASENHA_Site_Backup_Sync_Files();
	}

	/**
	 * Get sync settings
	 *
	 * @return array Sync settings.
	 */
	public function get_settings() {
		$defaults = array(
			'secret_key'        => '',
			'allow_pull'        => false,
			'allow_push'        => false,
			'compatibility'     => true,
			'allowed_plugins'   => array(),
			'db_batch_size'     => self::DEFAULT_DB_BATCH_SIZE,
			'timeout'           => self::DEFAULT_TIMEOUT,
		);

		$settings = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		return wp_parse_args( $settings, $defaults );
	}

	/**
	 * Save sync settings
	 *
	 * @param array $settings Settings to save.
	 * @return bool True on success.
	 */
	public function save_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return false;
		}
		return update_option( self::SETTINGS_OPTION, $settings );
	}

	/**
	 * Generate or retrieve the sync secret key for this site
	 *
	 * @param bool $regenerate Force regeneration of the key.
	 * @return string The secret key.
	 */
	public function get_or_create_secret_key( $regenerate = false ) {
		$settings = $this->get_settings();

		if ( ! $regenerate && ! empty( $settings['secret_key'] ) ) {
			return $settings['secret_key'];
		}

		$key = wp_generate_password( 40, false );
		$settings['secret_key'] = $key;
		$this->save_settings( $settings );

		return $key;
	}

	/**
	 * Get the connection info string for this site
	 *
	 * The connection info is a base64-encoded JSON containing the site URL and secret key.
	 * Other sites paste this to connect.
	 *
	 * @return string Connection info string.
	 */
	public function get_connection_info() {
		$key = $this->get_or_create_secret_key();

		$info = array(
			'site_url'   => get_site_url(),
			'rest_url'   => get_rest_url( null, 'asenha/v1/sync/' ),
			'secret_key' => $key,
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( wp_json_encode( $info ) );
	}

	/**
	 * Parse a connection info string from a remote site
	 *
	 * @param string $connection_info Base64-encoded connection info.
	 * @return array|WP_Error Parsed info or error.
	 */
	public function parse_connection_info( $connection_info ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$decoded = base64_decode( $connection_info, true );
		if ( false === $decoded ) {
			return new WP_Error( 'invalid_connection_info', __( 'Invalid connection info format.', 'admin-site-enhancements' ) );
		}

		$info = json_decode( $decoded, true );
		if ( ! is_array( $info ) ) {
			return new WP_Error( 'invalid_connection_info', __( 'Could not parse connection info.', 'admin-site-enhancements' ) );
		}

		if ( empty( $info['site_url'] ) || empty( $info['secret_key'] ) ) {
			return new WP_Error( 'missing_fields', __( 'Connection info is missing required fields.', 'admin-site-enhancements' ) );
		}

		if ( empty( $info['rest_url'] ) ) {
			$info['rest_url'] = trailingslashit( $info['site_url'] ) . 'wp-json/asenha/v1/sync/';
		}

		return $info;
	}

	/**
	 * Sign a request payload with HMAC-SHA256
	 *
	 * @param array  $payload    Request payload.
	 * @param string $secret_key Secret key to sign with.
	 * @return string HMAC signature.
	 */
	public function sign_payload( $payload, $secret_key ) {
		$data = wp_json_encode( $payload );
		return hash_hmac( 'sha256', $data, $secret_key );
	}

	/**
	 * Verify an HMAC signature
	 *
	 * @param array  $payload    Request payload.
	 * @param string $signature  HMAC signature to verify.
	 * @param string $secret_key Secret key.
	 * @return bool True if valid.
	 */
	public function verify_signature( $payload, $signature, $secret_key ) {
		$expected = $this->sign_payload( $payload, $secret_key );
		return hash_equals( $expected, $signature );
	}

	/**
	 * Connect to a remote site
	 *
	 * @param string $connection_info Base64-encoded connection info from the remote site.
	 * @return array|WP_Error Remote site info or error.
	 */
	public function connect( $connection_info ) {
		$remote = $this->parse_connection_info( $connection_info );
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}

		$payload = array(
			'action'     => 'connect',
			'site_url'   => get_site_url(),
			'home_url'   => get_home_url(),
			'abspath'    => ABSPATH,
			'wp_content' => WP_CONTENT_DIR,
			'upload_dir' => wp_get_upload_dir()['basedir'],
			'wp_version' => get_bloginfo( 'version' ),
			'php_version' => phpversion(),
			'timestamp'  => time(),
		);

		$signature = $this->sign_payload( $payload, $remote['secret_key'] );

		$response = wp_remote_post(
			$remote['rest_url'] . 'connect',
			array(
				'timeout'     => self::DEFAULT_TIMEOUT,
				'redirection' => 3,
				'sslverify'   => ! $this->helper->is_localhost(),
				'headers'     => array(
					'Content-Type'   => 'application/json',
					'X-ASE-Sync'     => '1',
					'X-ASE-Sig'      => $signature,
				),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'connection_failed',
				sprintf(
					/* translators: %s: Error message */
					__( 'Could not connect to remote site: %s', 'admin-site-enhancements' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = isset( $body['message'] ) ? $body['message'] : __( 'Unknown error from remote site.', 'admin-site-enhancements' );
			return new WP_Error( 'connection_refused', $message );
		}

		if ( ! is_array( $body ) || empty( $body['success'] ) ) {
			return new WP_Error( 'invalid_response', __( 'Invalid response from remote site.', 'admin-site-enhancements' ) );
		}

		return $body;
	}

	/**
	 * Send a signed request to the remote site
	 *
	 * @param string $endpoint   REST API endpoint path (relative to sync base).
	 * @param array  $payload    Request payload.
	 * @param string $rest_url   Remote REST URL base.
	 * @param string $secret_key Remote secret key.
	 * @param array  $args       Additional wp_remote_post args.
	 * @return array|WP_Error Response body or error.
	 */
	public function remote_request( $endpoint, $payload, $rest_url, $secret_key, $args = array() ) {
		$signature = $this->sign_payload( $payload, $secret_key );
		$body_json = wp_json_encode( $payload );

		$headers = array(
			'Content-Type'    => 'application/json',
			'X-ASE-Sync'      => '1',
			'X-ASE-Sig'       => $signature,
			'Accept-Encoding' => 'gzip',
		);

		$defaults = array(
			'timeout'     => self::DEFAULT_TIMEOUT,
			'redirection' => 3,
			'sslverify'   => ! $this->helper->is_localhost(),
			'headers'     => $headers,
			'body'        => $body_json,
		);

		// Merge but preserve headers from $args.
		if ( isset( $args['headers'] ) && is_array( $args['headers'] ) ) {
			$defaults['headers'] = array_merge( $defaults['headers'], $args['headers'] );
			unset( $args['headers'] );
		}

		$request_args = wp_parse_args( $args, $defaults );
		$url = rtrim( $rest_url, '/' ) . '/' . ltrim( $endpoint, '/' );

		$response = wp_remote_post( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$body     = json_decode( $raw_body, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = isset( $body['message'] ) ? $body['message'] : __( 'Request failed.', 'admin-site-enhancements' );

			$error_data = array(
				'status'   => $code,
				'endpoint' => $endpoint,
			);
			if ( isset( $body['code'] ) ) {
				$error_data['rest_code'] = $body['code'];
			}
			if ( isset( $body['data'] ) ) {
				$error_data['rest_data'] = $body['data'];
			}

			return new WP_Error( 'request_failed', $message, $error_data );
		}

		// Guard against silently-successful responses where the target sent
		// headers with a 2xx status, started streaming the body, but was
		// killed mid-output by PHP/PHP-FPM/WAF/edge timeouts. In that case
		// `$raw_body` is non-empty but cannot be JSON-decoded. Without this
		// check the caller would receive an empty array() and treat a broken
		// operation (notably `db/finalize`) as a successful no-op.
		if ( '' !== trim( (string) $raw_body ) && null === $body ) {
			return new WP_Error(
				'invalid_response',
				__( 'Remote response could not be decoded (likely truncated or killed mid-request).', 'admin-site-enhancements' ),
				array(
					'status'      => $code,
					'endpoint'    => $endpoint,
					'raw_preview' => substr( (string) $raw_body, 0, 256 ),
				)
			);
		}

		return is_array( $body ) ? $body : array();
	}

	/**
	 * Send a raw (non-JSON) request to the remote site for file transfers
	 *
	 * @param string $endpoint   REST API endpoint path.
	 * @param string $body       Raw body data.
	 * @param string $rest_url   Remote REST URL base.
	 * @param string $secret_key Remote secret key.
	 * @param array  $headers    Additional headers.
	 * @return string|WP_Error Response body string or error.
	 */
	public function remote_raw_request( $endpoint, $body, $rest_url, $secret_key, $headers = array() ) {
		$signature = hash_hmac( 'sha256', $body, $secret_key );

		$default_headers = array(
			'Content-Type' => 'application/octet-stream',
			'X-ASE-Sync'   => '1',
			'X-ASE-Sig'    => $signature,
		);

		$url = rtrim( $rest_url, '/' ) . '/' . ltrim( $endpoint, '/' );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => self::DEFAULT_TIMEOUT * 3,
				'redirection' => 3,
				'sslverify'   => ! $this->helper->is_localhost(),
				'headers'     => array_merge( $default_headers, $headers ),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$resp_body = json_decode( wp_remote_retrieve_body( $response ), true );
			$message   = isset( $resp_body['message'] ) ? $resp_body['message'] : __( 'File transfer failed.', 'admin-site-enhancements' );
			return new WP_Error( 'transfer_failed', $message, array(
				'status'   => $code,
				'endpoint' => $endpoint,
			) );
		}

		return wp_remote_retrieve_body( $response );
	}

	/**
	 * Get the auto-detected find/replace pairs based on local and remote site info
	 *
	 * @param array $local_info  Local site info.
	 * @param array $remote_info Remote site info.
	 * @return array Array of find/replace pairs.
	 */
	public function get_auto_replace_pairs( $local_info, $remote_info ) {
		$pairs = array();

		// Site URL replacement.
		$local_site_url  = untrailingslashit( isset( $local_info['site_url'] ) ? $local_info['site_url'] : get_site_url() );
		$remote_site_url = untrailingslashit( isset( $remote_info['site_url'] ) ? $remote_info['site_url'] : '' );

		if ( ! empty( $remote_site_url ) && $local_site_url !== $remote_site_url ) {
			$pairs[] = array(
				'search'  => $remote_site_url,
				'replace' => $local_site_url,
			);

			// Also handle protocol variants.
			$local_no_proto  = preg_replace( '#^https?://#', '', $local_site_url );
			$remote_no_proto = preg_replace( '#^https?://#', '', $remote_site_url );
			if ( $local_no_proto !== $remote_no_proto ) {
				$pairs[] = array(
					'search'  => '//' . $remote_no_proto,
					'replace' => '//' . $local_no_proto,
				);
			}
		}

		// Home URL replacement (if different from site URL).
		$local_home_url  = untrailingslashit( isset( $local_info['home_url'] ) ? $local_info['home_url'] : get_home_url() );
		$remote_home_url = untrailingslashit( isset( $remote_info['home_url'] ) ? $remote_info['home_url'] : '' );

		if ( ! empty( $remote_home_url ) && $remote_home_url !== $remote_site_url && $local_home_url !== $remote_home_url ) {
			$pairs[] = array(
				'search'  => $remote_home_url,
				'replace' => $local_home_url,
			);
		}

		// ABSPATH replacement.
		$local_abspath  = rtrim( isset( $local_info['abspath'] ) ? $local_info['abspath'] : ABSPATH, '/' );
		$remote_abspath = rtrim( isset( $remote_info['abspath'] ) ? $remote_info['abspath'] : '', '/' );

		if ( ! empty( $remote_abspath ) && $local_abspath !== $remote_abspath ) {
			$pairs[] = array(
				'search'  => $remote_abspath,
				'replace' => $local_abspath,
			);
		}

		// wp-content path replacement.
		$local_content  = rtrim( isset( $local_info['wp_content'] ) ? $local_info['wp_content'] : WP_CONTENT_DIR, '/' );
		$remote_content = rtrim( isset( $remote_info['wp_content'] ) ? $remote_info['wp_content'] : '', '/' );

		if ( ! empty( $remote_content ) && $local_content !== $remote_content ) {
			$already_covered = false;
			foreach ( $pairs as $pair ) {
				if ( ! empty( $pair['search'] ) && strpos( $remote_content, $pair['search'] ) === 0 ) {
					$already_covered = true;
					break;
				}
			}
			if ( ! $already_covered ) {
				$pairs[] = array(
					'search'  => $remote_content,
					'replace' => $local_content,
				);
			}
		}

		// Upload dir replacement.
		$local_upload  = rtrim( isset( $local_info['upload_dir'] ) ? $local_info['upload_dir'] : wp_get_upload_dir()['basedir'], '/' );
		$remote_upload = rtrim( isset( $remote_info['upload_dir'] ) ? $remote_info['upload_dir'] : '', '/' );

		if ( ! empty( $remote_upload ) && $local_upload !== $remote_upload ) {
			$already_covered = false;
			foreach ( $pairs as $pair ) {
				if ( ! empty( $pair['search'] ) && strpos( $remote_upload, $pair['search'] ) === 0 ) {
					$already_covered = true;
					break;
				}
			}
			if ( ! $already_covered ) {
				$pairs[] = array(
					'search'  => $remote_upload,
					'replace' => $local_upload,
				);
			}
		}

		return $pairs;
	}

	/**
	 * Save sync state to a file (survives DB changes during sync)
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @param array  $state   State data.
	 * @return bool True on success.
	 */
	public function save_sync_state( $sync_id, $state ) {
		$backup_dir = $this->helper->get_backup_directory();
		if ( empty( $backup_dir ) ) {
			return false;
		}

		if ( ! is_dir( $backup_dir ) ) {
			$this->helper->create_backup_directory();
		}

		$state['last_update'] = time();
		$state_file = $backup_dir . '/sync_state_' . sanitize_file_name( $sync_id ) . '.json';

		return $this->helper->atomic_write_json_file( $state_file, $state );
	}

	/**
	 * Read sync state from file
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return array|false State data or false.
	 */
	public function get_sync_state( $sync_id ) {
		$backup_dir = $this->helper->get_backup_directory();
		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return false;
		}

		$state_file = $backup_dir . '/sync_state_' . sanitize_file_name( $sync_id ) . '.json';
		if ( ! file_exists( $state_file ) ) {
			return false;
		}

		$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return false;
		}

		$state = json_decode( $content, true );
		return is_array( $state ) ? $state : false;
	}

	/**
	 * Delete sync state file
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function delete_sync_state( $sync_id ) {
		$backup_dir = $this->helper->get_backup_directory();
		if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
			return;
		}

		$state_file = $backup_dir . '/sync_state_' . sanitize_file_name( $sync_id ) . '.json';
		if ( file_exists( $state_file ) ) {
			wp_delete_file( $state_file );
		}
	}

	/**
	 * Write public sync progress file for the UI to poll
	 *
	 * @param string $sync_id  Unique sync session ID.
	 * @param array  $progress Progress data.
	 * @return bool True on success.
	 */
	public function write_public_progress( $sync_id, $progress ) {
		$progress_dir = WP_CONTENT_DIR . '/asenha-sync-progress';
		if ( ! is_dir( $progress_dir ) ) {
			wp_mkdir_p( $progress_dir );
			// Protect the directory.
			$index_file = $progress_dir . '/index.php';
			if ( ! file_exists( $index_file ) ) {
				file_put_contents( $index_file, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		$progress_file = $progress_dir . '/sync_' . sanitize_file_name( $sync_id ) . '.json';
		$progress['timestamp'] = time();

		return (bool) file_put_contents( $progress_file, wp_json_encode( $progress ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Read public sync progress
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return array|false Progress data or false.
	 */
	public function read_public_progress( $sync_id ) {
		$progress_file = WP_CONTENT_DIR . '/asenha-sync-progress/sync_' . sanitize_file_name( $sync_id ) . '.json';
		if ( ! file_exists( $progress_file ) ) {
			return false;
		}

		$content = file_get_contents( $progress_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return false;
		}

		$data = json_decode( $content, true );
		return is_array( $data ) ? $data : false;
	}

	/**
	 * Delete public sync progress file
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function delete_public_progress( $sync_id ) {
		$progress_dir  = WP_CONTENT_DIR . '/asenha-sync-progress';
		$progress_file = $progress_dir . '/sync_' . sanitize_file_name( $sync_id ) . '.json';
		if ( file_exists( $progress_file ) ) {
			wp_delete_file( $progress_file );
		}

		$this->cleanup_public_sync_progress_directory();
	}

	/**
	 * Delete public sync progress directory if it has no remaining sync files.
	 *
	 * @return void
	 */
	private function cleanup_public_sync_progress_directory() {
		$progress_dir = WP_CONTENT_DIR . '/asenha-sync-progress';
		if ( ! is_dir( $progress_dir ) ) {
			return;
		}

		$sync_progress_files = glob( $progress_dir . '/sync_*.json' );
		if ( is_array( $sync_progress_files ) && ! empty( $sync_progress_files ) ) {
			// Another sync is still active.
			return;
		}

		try {
			$iterator = new DirectoryIterator( $progress_dir );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				if ( $entry->isFile() && in_array( $entry->getFilename(), array( 'index.php', '.index.html' ), true ) ) {
					continue;
				}

				// Keep the directory if unknown entries are present.
				return;
			}
		} catch ( Exception $e ) {
			return;
		}

		foreach ( array( 'index.php', '.index.html' ) as $protection_file ) {
			$protection_path = $progress_dir . '/' . $protection_file;
			if ( file_exists( $protection_path ) ) {
				wp_delete_file( $protection_path );
			}
		}

		$wp_content_real  = realpath( WP_CONTENT_DIR );
		$progress_dir_real = realpath( $progress_dir );
		if ( false === $wp_content_real || false === $progress_dir_real ) {
			return;
		}
		$wp_content_real   = rtrim( str_replace( '\\', '/', $wp_content_real ), '/' );
		$progress_dir_real = rtrim( str_replace( '\\', '/', $progress_dir_real ), '/' );
		if ( 0 !== strpos( $progress_dir_real, $wp_content_real . '/' ) ) {
			return;
		}

		$file_handler = new ASENHA_Site_Backup_File_Handler();
		$deleted      = $file_handler->delete_directory( $progress_dir );
		if ( ( true !== $deleted && is_dir( $progress_dir ) ) && function_exists( 'asenha_site_backup_delete_directory_safe' ) ) {
			asenha_site_backup_delete_directory_safe( $progress_dir, WP_CONTENT_DIR );
		}
	}

	/**
	 * Build the option name that stores a resumable sync cursor.
	 *
	 * The cursor is persisted to `wp_options` (autoload=no) so it survives
	 * PHP-FPM worker death, OOM kills, and MySQL reconnections. That is what
	 * allows a bounded-worker respawn to continue exactly where the previous
	 * worker was cut off.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return string
	 */
	private function cursor_option_name( $sync_id ) {
		return 'asenha_sync_cursor_' . sanitize_key( $sync_id );
	}

	/**
	 * Build the option name that stores the single-worker lock for a sync.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return string
	 */
	private function lock_option_name( $sync_id ) {
		return 'asenha_sync_lock_' . sanitize_key( $sync_id );
	}

	/**
	 * Build the transient key that stores the params for a sync session.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return string
	 */
	private function params_transient_key( $sync_id ) {
		$sync_id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $sync_id );
		return 'asenha_sync_params_' . $sync_id;
	}

	/**
	 * Load the sync cursor for a sync session.
	 *
	 * Returns an empty array when no cursor has been saved yet so callers can
	 * treat absence and initial state identically.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return array
	 */
	public function get_sync_cursor( $sync_id ) {
		$cursor = get_option( $this->cursor_option_name( $sync_id ), array() );
		if ( ! is_array( $cursor ) ) {
			$cursor = array();
		}
		return $cursor;
	}

	/**
	 * Persist the sync cursor for a sync session.
	 *
	 * Uses `update_option` with autoload=false so that these potentially
	 * large intermediate cursors never get loaded on every WP request.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @param array  $cursor  Cursor data.
	 * @return bool True on success.
	 */
	public function save_sync_cursor( $sync_id, $cursor ) {
		if ( ! is_array( $cursor ) ) {
			$cursor = array();
		}
		$cursor['last_heartbeat_at'] = time();
		return (bool) update_option( $this->cursor_option_name( $sync_id ), $cursor, false );
	}

	/**
	 * Delete the sync cursor for a sync session.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function delete_sync_cursor( $sync_id ) {
		delete_option( $this->cursor_option_name( $sync_id ) );
	}

	/**
	 * Acquire a single-writer lock for a bounded worker invocation.
	 *
	 * Uses `add_option` as an atomic claim primitive. The stored value also
	 * records a wall-clock expiry so a worker that died without releasing
	 * the lock (OOM, SIGKILL, segfault) can have its stale lock overtaken
	 * by a fresh worker after SYNC_WORKER_LOCK_TTL_SECONDS.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return bool True when the lock was acquired.
	 */
	public function acquire_worker_lock( $sync_id ) {
		$lock_name = $this->lock_option_name( $sync_id );
		$now       = time();
		$token     = wp_generate_password( 16, false, false );
		$expires   = $now + (int) self::SYNC_WORKER_LOCK_TTL_SECONDS;

		$acquired = add_option(
			$lock_name,
			array(
				'token'   => $token,
				'expires' => $expires,
			),
			'',
			'no'
		);

		if ( $acquired ) {
			return true;
		}

		// Lock already exists. Honour it unless it is past its TTL.
		$existing = get_option( $lock_name, array() );
		if ( ! is_array( $existing ) || empty( $existing['expires'] ) || (int) $existing['expires'] < $now ) {
			// Stale lock - forcibly overwrite with our claim.
			update_option(
				$lock_name,
				array(
					'token'   => $token,
					'expires' => $expires,
				),
				'no'
			);
			return true;
		}

		return false;
	}

	/**
	 * Release the single-writer lock for a bounded worker invocation.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function release_worker_lock( $sync_id ) {
		delete_option( $this->lock_option_name( $sync_id ) );
	}

	/**
	 * Determine whether a worker lock is currently held for a sync session.
	 *
	 * Treats expired lock records as "not held" so the watchdog can respawn
	 * without waiting for the stale lock to be manually cleared.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return bool
	 */
	public function is_worker_lock_held( $sync_id ) {
		$existing = get_option( $this->lock_option_name( $sync_id ), array() );
		if ( ! is_array( $existing ) || empty( $existing['expires'] ) ) {
			return false;
		}
		return ( (int) $existing['expires'] >= time() );
	}

	/**
	 * Spawn the next bounded worker invocation for a sync session.
	 *
	 * Uses a non-blocking loopback POST to `admin-ajax.php` identical to
	 * the initial spawn in `ajax_sync_start`. The target action
	 * (`asenha_sync_process_async`) is registered for both authenticated
	 * and nopriv contexts so this works even when the pull swap has
	 * invalidated the source site's login cookies.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function spawn_next_worker( $sync_id ) {
		// Forensic breadcrumb so the next stall is diagnosable from logs:
		// pairs the respawn with the cursor state that triggered it.
		$cursor = $this->get_sync_cursor( $sync_id );
		$this->logger->log( 'sync', 'debug', __( 'Sync worker respawn', 'admin-site-enhancements' ), array(
			'sync_id'      => $sync_id,
			'phase'        => isset( $cursor['phase'] ) ? $cursor['phase'] : 'unknown',
			'db_table_idx' => isset( $cursor['db']['table_index'] ) ? (int) $cursor['db']['table_index'] : 0,
			'db_offset'    => isset( $cursor['db']['offset'] ) ? (int) $cursor['db']['offset'] : 0,
			'files_scope'  => isset( $cursor['files']['scope'] ) ? (string) $cursor['files']['scope'] : '',
		) );

		$worker_url = admin_url( 'admin-ajax.php' );
		wp_remote_post(
			$worker_url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
				'body'      => array(
					'action'  => 'asenha_sync_process_async',
					'sync_id' => $sync_id,
				),
			)
		);
	}

	/**
	 * Terminal cleanup for a finished sync.
	 *
	 * Called when the pipeline reaches a terminal status
	 * (completed / completed_with_errors / failed / cancelled). Removes the
	 * cursor, the params transient, the worker lock, and the watchdog
	 * state option so no stale keys linger in `wp_options`.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function cleanup_on_terminal( $sync_id ) {
		$this->delete_sync_cursor( $sync_id );
		delete_transient( $this->params_transient_key( $sync_id ) );
		delete_transient( 'asenha_sync_posts_scope_' . sanitize_text_field( (string) $sync_id ) );
		delete_option( $this->lock_option_name( $sync_id ) );
		delete_option( 'asenha_sync_watchdog_' . sanitize_key( $sync_id ) );
	}

	/**
	 * Get (and increment if requested) the watchdog respawn count for a sync.
	 *
	 * @param string $sync_id   Unique sync session ID.
	 * @param bool   $increment When true, increment the stored counter.
	 * @return int
	 */
	public function get_watchdog_respawn_count( $sync_id, $increment = false ) {
		$key   = 'asenha_sync_watchdog_' . sanitize_key( $sync_id );
		$count = (int) get_option( $key, 0 );
		if ( $increment ) {
			$count++;
			update_option( $key, $count, false );
		}
		return $count;
	}

	/**
	 * Wall-clock seconds after which a sync is considered stalled.
	 *
	 * Filterable via `asenha_sync_stall_threshold_seconds`. A hard 15s floor
	 * is enforced so third-party filters cannot drive the threshold below
	 * several multiples of the browser progress-poll cadence (2s), which
	 * would risk the piggyback watchdog oscillating between successive
	 * polls.
	 *
	 * @return int
	 */
	public function stall_threshold_seconds() {
		$threshold = (int) apply_filters( 'asenha_sync_stall_threshold_seconds', self::SYNC_STALL_THRESHOLD_SECONDS );
		if ( $threshold < 15 ) {
			$threshold = 15;
		}
		return $threshold;
	}

	/**
	 * Per-worker wall-clock budget in seconds.
	 *
	 * Filterable via `asenha_sync_worker_budget_seconds`.
	 *
	 * @return int
	 */
	public function worker_budget_seconds() {
		$budget = (int) apply_filters( 'asenha_sync_worker_budget_seconds', self::SYNC_WORKER_BUDGET_SECONDS );
		if ( $budget < 5 ) {
			$budget = 5;
		}
		return $budget;
	}

	/**
	 * Per-worker max-chunks budget.
	 *
	 * Filterable via `asenha_sync_worker_max_chunks`.
	 *
	 * @return int
	 */
	public function worker_max_chunks() {
		$max = (int) apply_filters( 'asenha_sync_worker_max_chunks', self::SYNC_WORKER_MAX_CHUNKS );
		if ( $max < 1 ) {
			$max = 1;
		}
		return $max;
	}

	/**
	 * Compute a safe db_batch_size for the current host.
	 *
	 * When the source's PHP memory_limit is small or the remote reports a
	 * small post_max_size, auto-downscale the batch so a single chunk
	 * payload can never blow past either limit. This protects sites on
	 * unknown or shared hosts from OOM kills and 413 errors.
	 *
	 * @param array $site_info Remote site info (may contain `post_max_size`).
	 * @return int
	 */
	public function determine_safe_db_batch_size( $site_info = array() ) {
		$settings   = $this->get_settings();
		$batch_size = isset( $settings['db_batch_size'] ) ? absint( $settings['db_batch_size'] ) : self::DEFAULT_DB_BATCH_SIZE;
		if ( $batch_size < 10 ) {
			$batch_size = self::DEFAULT_DB_BATCH_SIZE;
		}

		$memory_limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory_limit > 0 && $memory_limit < ( 256 * 1024 * 1024 ) ) {
			$batch_size = min( $batch_size, 25 );
		}

		$remote_post_max = isset( $site_info['post_max_size'] ) ? absint( $site_info['post_max_size'] ) : 0;
		if ( $remote_post_max > 0 && $remote_post_max < ( 8 * 1024 * 1024 ) ) {
			$batch_size = min( $batch_size, 25 );
		}

		return max( 1, $batch_size );
	}

	/**
	 * Initialize normalized sync component state.
	 *
	 * @param array $options Sync options.
	 * @return array
	 */
	private function initialize_sync_components( $options ) {
		$components = array(
			'database' => array(
				'active'       => ! empty( $options['sync_database'] ),
				'status'       => ! empty( $options['sync_database'] ) ? 'pending' : 'skipped',
				'progress'     => 0,
				'table'        => '',
				'table_rows'   => 0,
				'table_rows_processed' => 0,
				'table_rows_total' => 0,
				'table_rows_incremental' => false,
				'table_index'  => 0,
				'total_tables' => 0,
				'tables_synced' => 0,
				'tables_count' => 0,
				'rows_count'   => 0,
			),
			'posts'    => array(
				'active'             => ! empty( $options['posts_mode'] ),
				'status'             => ! empty( $options['posts_mode'] ) ? 'pending' : 'skipped',
				'progress'           => 0,
				'selected_post_types'=> ! empty( $options['content_post_types'] ) ? array_values( (array) $options['content_post_types'] ) : array(),
				'posts_count'        => 0,
				'revisions_count'    => 0,
				'definitions_count'  => 0,
				'terms_count'        => 0,
				'fields_count'       => 0,
				'media_files_count'  => 0,
				'warnings'           => array(),
			),
			'media'    => array(
				'active'            => ! empty( $options['sync_media'] ),
				'status'            => ! empty( $options['sync_media'] ) ? 'pending' : 'skipped',
				'progress'          => 0,
				'current_files'     => 0,
				'total_files'       => 0,
				'files_transferred' => 0,
				'bytes_transferred' => 0,
			),
			'themes'   => array(
				'active'             => ! empty( $options['sync_themes'] ),
				'status'             => ! empty( $options['sync_themes'] ) ? 'pending' : 'skipped',
				'progress'           => 0,
				'current_files'      => 0,
				'total_files'        => 0,
				'files_transferred'  => 0,
				'bytes_transferred'  => 0,
				'entities_completed' => 0,
				'entities_total'     => 0,
			),
			'plugins'  => array(
				'active'             => ! empty( $options['sync_plugins'] ),
				'status'             => ! empty( $options['sync_plugins'] ) ? 'pending' : 'skipped',
				'progress'           => 0,
				'current_files'      => 0,
				'total_files'        => 0,
				'files_transferred'  => 0,
				'bytes_transferred'  => 0,
				'entities_completed' => 0,
				'entities_total'     => 0,
			),
			'other_wp_content' => array(
				'active'            => ! empty( $options['sync_other_wp_content'] ),
				'status'            => ! empty( $options['sync_other_wp_content'] ) ? 'pending' : 'skipped',
				'progress'          => 0,
				'current_files'     => 0,
				'total_files'       => 0,
				'files_transferred' => 0,
				'bytes_transferred' => 0,
			),
		);

		return $components;
	}

	/**
	 * Apply the normalized guided Posts scope to its progress component.
	 *
	 * @param array $components Sync components.
	 * @param array $scope      Provider graph or summary.
	 * @param bool  $resolved   Whether dependency resolution succeeded.
	 * @return array
	 */
	private function apply_posts_scope_component( $components, $scope, $resolved = true ) {
		if ( empty( $components['posts']['active'] ) ) {
			return $components;
		}

		$scope  = is_array( $scope ) ? $scope : array();
		$display_counts = $this->get_guided_posts_display_counts( $scope );

		$components['posts']['posts_count']       = $display_counts['posts'];
		$components['posts']['revisions_count']   = $display_counts['revisions'];
		$components['posts']['definitions_count'] = $display_counts['definitions'];
		$components['posts']['terms_count']       = $display_counts['terms'];
		$components['posts']['fields_count']      = $display_counts['fields'];
		$components['posts']['media_files_count'] = $display_counts['media_files'];
		$components['posts']['warnings']          = isset( $scope['warnings'] ) && is_array( $scope['warnings'] ) ? array_values( array_map( 'sanitize_text_field', $scope['warnings'] ) ) : array();
		$components['posts']['status']             = $resolved ? 'completed' : 'failed';
		$components['posts']['progress']           = $resolved ? 100 : 0;

		return $components;
	}

	/**
	 * Normalize provider-specific guided Posts counts for display.
	 *
	 * @param array $scope Provider scope or transport summary.
	 * @return array
	 */
	private function get_guided_posts_display_counts( $scope ) {
		$scope  = is_array( $scope ) ? $scope : array();
		$counts = isset( $scope['counts'] ) && is_array( $scope['counts'] ) ? $scope['counts'] : array();
		$terms  = isset( $scope['term_scope'] ) && is_array( $scope['term_scope'] ) ? $scope['term_scope'] : array();
		$media  = isset( $scope['media_scope'] ) && is_array( $scope['media_scope'] ) ? $scope['media_scope'] : array();
		$provider = isset( $scope['provider'] ) ? sanitize_key( (string) $scope['provider'] ) : '';

		if ( 'wordpress_core' === $provider ) {
			$definitions = absint( isset( $counts['definitions'] ) ? $counts['definitions'] : 0 );
			$fields      = absint( isset( $counts['field_values'] ) ? $counts['field_values'] : 0 );
		} elseif ( 'acf' === $provider ) {
			$definitions = absint( isset( $counts['acf_post_type_definitions'] ) ? $counts['acf_post_type_definitions'] : 0 )
				+ absint( isset( $counts['acf_taxonomy_definitions'] ) ? $counts['acf_taxonomy_definitions'] : 0 )
				+ absint( isset( $counts['acf_field_groups'] ) ? $counts['acf_field_groups'] : 0 )
				+ absint( isset( $counts['acf_fields'] ) ? $counts['acf_fields'] : 0 );
			$fields = absint( isset( $counts['acf_field_values'] ) ? $counts['acf_field_values'] : 0 )
				+ absint( isset( $counts['acf_term_field_values'] ) ? $counts['acf_term_field_values'] : 0 );
		} elseif ( 'meta_box' === $provider ) {
			$definitions = absint( isset( $counts['meta_box_definitions'] ) ? $counts['meta_box_definitions'] : 0 );
			$fields      = absint( isset( $counts['meta_box_field_values'] ) ? $counts['meta_box_field_values'] : 0 );
		} else {
			$definitions = absint( isset( $counts['cpt_definitions'] ) ? $counts['cpt_definitions'] : 0 )
				+ absint( isset( $counts['ctax_definitions'] ) ? $counts['ctax_definitions'] : 0 )
				+ absint( isset( $counts['cfgroup_definitions'] ) ? $counts['cfgroup_definitions'] : 0 );
			$fields = absint( isset( $counts['cfgroup_values'] ) ? $counts['cfgroup_values'] : 0 )
				+ absint( isset( $counts['cfgroup_term_values'] ) ? $counts['cfgroup_term_values'] : 0 );
		}

		return array(
			'posts'       => absint( isset( $counts['posts'] ) ? $counts['posts'] : 0 ),
			'revisions'   => absint( isset( $counts['revisions'] ) ? $counts['revisions'] : 0 ),
			'definitions' => $definitions,
			'terms'       => absint( isset( $counts['terms'] ) ? $counts['terms'] : ( isset( $terms['term_count'] ) ? $terms['term_count'] : 0 ) ),
			'fields'      => $fields,
			'media_files' => absint( isset( $counts['media_files'] ) ? $counts['media_files'] : ( isset( $media['file_count'] ) ? $media['file_count'] : count( (array) ( isset( $media['relative_paths'] ) ? $media['relative_paths'] : array() ) ) ) ),
		);
	}

	/**
	 * Normalize physical destination rows affected by a guided Posts sync.
	 *
	 * @param array  $stats    Scoped database finalize stats.
	 * @param string $provider Posts provider ID.
	 * @return array
	 */
	private function get_guided_posts_destination_row_counts( $stats, $provider = '' ) {
		$stats    = is_array( $stats ) ? $stats : array();
		$provider = sanitize_key( (string) $provider );
		$metadata_rows = absint( isset( $stats['postmeta_deleted'] ) ? $stats['postmeta_deleted'] : 0 )
			+ absint( isset( $stats['termmeta_deleted'] ) ? $stats['termmeta_deleted'] : 0 );

		if ( in_array( $provider, array( 'ase_cct', 'wordpress_core' ), true ) ) {
			$metadata_rows += absint( isset( $stats['cfgroup_values_deleted'] ) ? $stats['cfgroup_values_deleted'] : 0 )
				+ absint( isset( $stats['cfgroup_values_for_terms_deleted'] ) ? $stats['cfgroup_values_for_terms_deleted'] : 0 );
		}

		return array(
			'post_rows'               => absint( isset( $stats['posts_deleted'] ) ? $stats['posts_deleted'] : 0 ),
			'metadata_rows'           => $metadata_rows,
			'term_relationship_rows'  => absint( isset( $stats['term_relationships_deleted'] ) ? $stats['term_relationships_deleted'] : 0 ),
		);
	}

	/**
	 * Seed a fresh $components array from the last published public progress JSON.
	 *
	 * Used on resumable-worker respawns so that re-entering a phase does not
	 * momentarily clobber the UI with a zero-valued component snapshot. The
	 * previous worker's last chunk payload has accurate counters (tables
	 * synced, rows, per-table progress, total_tables, etc.); carrying them
	 * forward into the fresh in-memory components keeps the overall bar,
	 * the sub-message, and the counters stable until the new worker's first
	 * chunk callback lands.
	 *
	 * The current run's "active" flag is preserved from $components because
	 * it is derived from the sync options of the current request and must
	 * not be silently flipped by stale snapshot data. Every other field in
	 * each component entry is shallow-merged from the previous snapshot.
	 *
	 * @param array  $components Freshly initialized components.
	 * @param string $sync_id    Unique sync session ID.
	 * @return array Seeded components (unchanged if no previous snapshot).
	 */
	private function seed_components_from_public_progress( array $components, $sync_id ) {
		$previous = $this->read_public_progress( $sync_id );
		if ( ! is_array( $previous ) || empty( $previous['components'] ) || ! is_array( $previous['components'] ) ) {
			return $components;
		}

		foreach ( $previous['components'] as $key => $prev ) {
			if ( ! isset( $components[ $key ] ) || ! is_array( $prev ) ) {
				continue;
			}
			// Preserve the "active" flag computed from current options; carry
			// forward every other field the previous payload reported.
			$active              = ! empty( $components[ $key ]['active'] );
			$components[ $key ]  = array_merge( $components[ $key ], $prev );
			$components[ $key ]['active'] = $active;
		}

		return $components;
	}

	/**
	 * Normalize a percentage to the 0-100 range.
	 *
	 * @param mixed $progress Raw percentage.
	 * @return float
	 */
	private function normalize_component_progress( $progress ) {
		$progress = (float) $progress;
		if ( $progress < 0 ) {
			$progress = 0;
		}
		if ( $progress > 100 ) {
			$progress = 100;
		}

		return $progress;
	}

	/**
	 * Calculate overall progress from active components.
	 *
	 * @param array $components Component state.
	 * @return float
	 */
	private function calculate_overall_components_progress( $components ) {
		// Prefer bytes-weighted aggregation when the preparing phase has
		// populated $this->sync_weights. Each component contributes to the
		// overall bar in proportion to its share of total_bytes, which
		// prevents situations where a small phase (e.g. "plugins") moves
		// the bar as much as a massive phase (e.g. a multi-GB media push)
		// under the legacy equal-weight mean.
		$total_bytes = isset( $this->sync_weights['total_bytes'] ) ? (float) $this->sync_weights['total_bytes'] : 0;
		if ( $total_bytes > 0 ) {
			$all_covered  = true;
			$weighted_sum = 0.0;

			foreach ( $components as $key => $component ) {
				if ( empty( $component['active'] ) ) {
					continue;
				}
				$component_bytes = isset( $this->sync_weights[ $key ]['bytes'] ) ? (float) $this->sync_weights[ $key ]['bytes'] : 0;
				if ( $component_bytes <= 0 ) {
					// Active component with unknown cost: we cannot trust
					// the weighted sum to cover the full workload, so fall
					// back to the equal-mean path below.
					$all_covered = false;
					break;
				}
				$progress      = isset( $component['progress'] ) ? $this->normalize_component_progress( $component['progress'] ) : 0;
				$weighted_sum += ( $progress * $component_bytes ) / $total_bytes;
			}

			if ( $all_covered ) {
				if ( $weighted_sum < 0 ) {
					$weighted_sum = 0;
				} elseif ( $weighted_sum > 100 ) {
					$weighted_sum = 100;
				}
				return round( $weighted_sum, 2 );
			}
		}

		// Fallback: legacy equal-weight mean. Used for sessions whose
		// cursor predates the weights subtree or whose preparing phase
		// could not determine byte costs for one or more active components.
		$active_count = 0;
		$progress_sum = 0;

		foreach ( $components as $component ) {
			if ( empty( $component['active'] ) ) {
				continue;
			}

			$progress_sum += isset( $component['progress'] ) ? $this->normalize_component_progress( $component['progress'] ) : 0;
			$active_count++;
		}

		if ( 0 === $active_count ) {
			return 100;
		}

		return round( $progress_sum / $active_count, 2 );
	}

	/**
	 * Load cursor-persisted weights into $this->sync_weights.
	 *
	 * Called at the top of execute_resumable() and at the start of each
	 * phase method so both fresh workers and respawned successor workers
	 * see the same per-component byte costs and feed the weighted
	 * aggregator consistently.
	 *
	 * @param array $cursor Current cursor.
	 * @return void
	 */
	private function apply_cursor_weights( $cursor ) {
		if ( is_array( $cursor ) && isset( $cursor['weights'] ) && is_array( $cursor['weights'] ) ) {
			$this->sync_weights = $cursor['weights'];
		}
	}

	/**
	 * Build sync progress payload with aggregated overall percentage.
	 *
	 * @param string $status     Sync status.
	 * @param string $phase      Sync phase.
	 * @param string $message    Progress message.
	 * @param string $direction  Sync direction.
	 * @param array  $components Component state.
	 * @param array  $extra      Additional payload keys.
	 * @return array
	 */
	private function build_sync_progress_payload( $status, $phase, $message, $direction, $components, $extra = array() ) {
		$payload = array(
			'status'     => $status,
			'phase'      => $phase,
			'progress'   => $this->calculate_overall_components_progress( $components ),
			'direction'  => $direction,
			'message'    => $message,
			'components' => $components,
		);

		// Surface the per-component byte costs alongside the component
		// state so the UI (and any future client-side smoothing) has
		// visibility into how each phase contributes to the overall bar.
		// Payload stays minimal when the preparing phase hasn't run yet.
		if ( ! empty( $this->sync_weights ) ) {
			$payload['weights'] = $this->sync_weights;
		}

		if ( is_array( $extra ) && ! empty( $extra ) ) {
			foreach ( $extra as $key => $value ) {
				$payload[ $key ] = $value;
			}
		}

		return $payload;
	}

	/**
	 * Apply database progress callback payload to component state.
	 *
	 * @param array $components    Component state.
	 * @param array $progress_data Callback payload.
	 * @return array
	 */
	private function apply_database_component_progress( $components, $progress_data ) {
		if ( empty( $components['database']['active'] ) ) {
			return $components;
		}

		$progress = isset( $progress_data['progress'] ) ? $this->normalize_component_progress( $progress_data['progress'] ) : 0;

		$components['database']['progress'] = $progress;
		$components['database']['status']   = ( $progress >= 100 ) ? 'completed' : 'running';

		$sub_progress = isset( $progress_data['sub_progress'] ) && is_array( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array();
		if ( isset( $sub_progress['table'] ) ) {
			$components['database']['table'] = sanitize_text_field( $sub_progress['table'] );
		}
		if ( isset( $sub_progress['table_rows'] ) ) {
			$components['database']['table_rows'] = absint( $sub_progress['table_rows'] );
		}
		if ( isset( $sub_progress['table_rows_processed'] ) ) {
			$components['database']['table_rows_processed'] = absint( $sub_progress['table_rows_processed'] );
		}
		if ( isset( $sub_progress['table_rows_total'] ) ) {
			$components['database']['table_rows_total'] = absint( $sub_progress['table_rows_total'] );
		}
		if ( isset( $sub_progress['table_rows_incremental'] ) ) {
			$components['database']['table_rows_incremental'] = in_array( $sub_progress['table_rows_incremental'], array( true, 1, '1', 'true', 'yes' ), true );
		}
		if ( isset( $sub_progress['table_index'] ) ) {
			$components['database']['table_index'] = absint( $sub_progress['table_index'] );
		}
		if ( isset( $sub_progress['total_tables'] ) ) {
			$components['database']['total_tables'] = absint( $sub_progress['total_tables'] );
		}
		if ( isset( $sub_progress['tables_synced'] ) ) {
			$components['database']['tables_synced'] = absint( $sub_progress['tables_synced'] );
		}
		if ( isset( $sub_progress['rows_count'] ) ) {
			$components['database']['rows_count'] = absint( $sub_progress['rows_count'] );
		}

		return $components;
	}

	/**
	 * Mark database component complete with summary counts.
	 *
	 * @param array $components   Component state.
	 * @param int   $tables_count Tables synced.
	 * @param int   $rows_count   Rows synced.
	 * @return array
	 */
	private function complete_database_component( $components, $tables_count, $rows_count ) {
		if ( empty( $components['database']['active'] ) ) {
			return $components;
		}

		$tables_count = absint( $tables_count );
		$rows_count   = absint( $rows_count );

		$components['database']['status']       = 'completed';
		$components['database']['progress']     = 100;
		$components['database']['tables_count'] = $tables_count;
		$components['database']['rows_count']   = $rows_count;
		$components['database']['table_rows']   = 0;
		$components['database']['table_rows_processed'] = 0;
		$components['database']['table_rows_total'] = 0;
		$components['database']['table_rows_incremental'] = false;
		$components['database']['tables_synced'] = $tables_count;

		if ( $tables_count > 0 ) {
			if ( empty( $components['database']['total_tables'] ) ) {
				$components['database']['total_tables'] = $tables_count;
			}
			$components['database']['table_index'] = $components['database']['total_tables'];
		}

		return $components;
	}

	/**
	 * Apply files progress callback payload to file components.
	 *
	 * @param array $components    Component state.
	 * @param array $progress_data Callback payload.
	 * @return array
	 */
	private function apply_files_component_progress( $components, $progress_data ) {
		$file_scopes = array( 'media', 'themes', 'plugins', 'other_wp_content' );
		$scope_data  = isset( $progress_data['components'] ) && is_array( $progress_data['components'] ) ? $progress_data['components'] : array();

		foreach ( $file_scopes as $scope ) {
			if ( empty( $components[ $scope ]['active'] ) ) {
				continue;
			}

			if ( isset( $scope_data[ $scope ] ) && is_array( $scope_data[ $scope ] ) ) {
				$incoming = $scope_data[ $scope ];

				// Skip scopes the files sub-system explicitly reports as
				// inactive in the current phase (e.g. themes / plugins /
				// other_wp_content during files_media, or media during
				// files_code). Without this guard, the sub-system's
				// active=false / status='skipped' / progress=0 entries
				// overwrite the seed_components_from_public_progress()
				// state, collapsing overall weighted progress from ~84%
				// back to ~22% at the start of the files_media phase.
				if ( array_key_exists( 'active', $incoming ) && empty( $incoming['active'] ) ) {
					continue;
				}

				if ( isset( $incoming['status'] ) ) {
					$components[ $scope ]['status'] = sanitize_key( $incoming['status'] );
				}
				if ( isset( $incoming['progress'] ) ) {
					$components[ $scope ]['progress'] = $this->normalize_component_progress( $incoming['progress'] );
				}
				if ( isset( $incoming['current_files'] ) ) {
					$components[ $scope ]['current_files'] = absint( $incoming['current_files'] );
				}
				if ( isset( $incoming['total_files'] ) ) {
					$components[ $scope ]['total_files'] = absint( $incoming['total_files'] );
				}
				if ( isset( $incoming['files_transferred'] ) ) {
					$components[ $scope ]['files_transferred'] = absint( $incoming['files_transferred'] );
					$components[ $scope ]['current_files']     = absint( $incoming['files_transferred'] );
				}
				if ( isset( $incoming['bytes_transferred'] ) ) {
					$components[ $scope ]['bytes_transferred'] = absint( $incoming['bytes_transferred'] );
				}

				if ( in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
					if ( isset( $incoming['entities_completed'] ) ) {
						$components[ $scope ]['entities_completed'] = absint( $incoming['entities_completed'] );
					}
					if ( isset( $incoming['entities_total'] ) ) {
						$components[ $scope ]['entities_total'] = absint( $incoming['entities_total'] );
					}
					if ( 'completed' === $components[ $scope ]['status'] && $components[ $scope ]['entities_total'] > 0 ) {
						$components[ $scope ]['entities_completed'] = $components[ $scope ]['entities_total'];
					}
				}
			}
		}

		$sub_progress = isset( $progress_data['sub_progress'] ) && is_array( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array();
		if ( ! empty( $sub_progress['scope'] ) ) {
			$scope = sanitize_key( $sub_progress['scope'] );
			if ( in_array( $scope, $file_scopes, true ) && ! empty( $components[ $scope ]['active'] ) ) {
				if ( isset( $sub_progress['current_files'] ) ) {
					$components[ $scope ]['current_files']     = absint( $sub_progress['current_files'] );
					$components[ $scope ]['files_transferred'] = absint( $sub_progress['current_files'] );
				}
				if ( isset( $sub_progress['total_files'] ) ) {
					$components[ $scope ]['total_files'] = absint( $sub_progress['total_files'] );
				}
				if ( isset( $sub_progress['bytes_transferred'] ) ) {
					$components[ $scope ]['bytes_transferred'] = absint( $sub_progress['bytes_transferred'] );
				}
				if ( isset( $sub_progress['entities_completed'] ) && in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
					$components[ $scope ]['entities_completed'] = absint( $sub_progress['entities_completed'] );
				}
				if ( isset( $sub_progress['entities_total'] ) && in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
					$components[ $scope ]['entities_total'] = absint( $sub_progress['entities_total'] );
				}
			}
		}

		return $components;
	}

	/**
	 * Mark file components complete using file sync summaries.
	 *
	 * @param array $components    Component state.
	 * @param array $scope_results Per-scope file summary.
	 * @return array
	 */
	private function complete_files_components( $components, $scope_results ) {
		foreach ( array( 'media', 'themes', 'plugins', 'other_wp_content' ) as $scope ) {
			if ( empty( $components[ $scope ]['active'] ) ) {
				continue;
			}

			$summary = ( isset( $scope_results[ $scope ] ) && is_array( $scope_results[ $scope ] ) ) ? $scope_results[ $scope ] : array();

			$failed_files_estimate = isset( $summary['failed_files_estimate'] ) ? absint( $summary['failed_files_estimate'] ) : 0;
			$components[ $scope ]['status']   = ( $failed_files_estimate > 0 ) ? 'completed_with_errors' : 'completed';
			$components[ $scope ]['progress'] = 100;

			if ( isset( $summary['files_count'] ) ) {
				$components[ $scope ]['files_transferred'] = absint( $summary['files_count'] );
				$components[ $scope ]['current_files']     = absint( $summary['files_count'] );
			}
			if ( isset( $summary['total_files'] ) ) {
				$components[ $scope ]['total_files'] = absint( $summary['total_files'] );
			}
			if ( $components[ $scope ]['total_files'] < $components[ $scope ]['current_files'] ) {
				$components[ $scope ]['total_files'] = $components[ $scope ]['current_files'];
			}
			if ( isset( $summary['bytes_transferred'] ) ) {
				$components[ $scope ]['bytes_transferred'] = absint( $summary['bytes_transferred'] );
			}
			if ( isset( $summary['failed_batches'] ) ) {
				$components[ $scope ]['failed_batches'] = absint( $summary['failed_batches'] );
			}
			$components[ $scope ]['failed_files_estimate'] = $failed_files_estimate;

			if ( in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
				$entities_total = 0;
				if ( isset( $summary['entities_total'] ) ) {
					$entities_total = absint( $summary['entities_total'] );
				} elseif ( isset( $summary['entities_count'] ) ) {
					$entities_total = absint( $summary['entities_count'] );
				}

				if ( $entities_total > 0 ) {
					$components[ $scope ]['entities_total']     = $entities_total;
					$components[ $scope ]['entities_completed'] = $entities_total;
				}
			}
		}

		return $components;
	}

	/**
	 * Get translated scope label for sync result messaging.
	 *
	 * @param string $scope Scope key.
	 * @return string
	 */
	private function get_sync_scope_label( $scope ) {
		switch ( sanitize_key( $scope ) ) {
			case 'media':
				return __( 'media library', 'admin-site-enhancements' );
			case 'themes':
				return __( 'themes', 'admin-site-enhancements' );
			case 'plugins':
				return __( 'plugins', 'admin-site-enhancements' );
			case 'other_wp_content':
				return __( 'other wp-content files', 'admin-site-enhancements' );
			default:
				return sanitize_text_field( (string) $scope );
		}
	}

	/**
	 * Append per-scope partial transfer failures to the result error list.
	 *
	 * @param array  $result        Result payload (by reference).
	 * @param array  $scope_results Scope summaries from file sync.
	 * @param string $direction     Sync direction: pull|push.
	 * @return void
	 */
	private function append_scope_failures_to_result( &$result, $scope_results, $direction ) {
		if ( ! is_array( $scope_results ) ) {
			return;
		}

		$action = ( 'pull' === $direction ) ? __( 'Pull', 'admin-site-enhancements' ) : __( 'Push', 'admin-site-enhancements' );

		foreach ( array( 'media', 'themes', 'plugins', 'other_wp_content' ) as $scope ) {
			if ( ! isset( $scope_results[ $scope ] ) || ! is_array( $scope_results[ $scope ] ) ) {
				continue;
			}

			$summary               = $scope_results[ $scope ];
			$failed_files_estimate = isset( $summary['failed_files_estimate'] ) ? absint( $summary['failed_files_estimate'] ) : 0;
			$total_files           = isset( $summary['total_files'] ) ? absint( $summary['total_files'] ) : 0;
			$files_count           = isset( $summary['files_count'] ) ? absint( $summary['files_count'] ) : 0;
			$failed_batches        = isset( $summary['failed_batches'] ) ? absint( $summary['failed_batches'] ) : 0;
			$last_error            = isset( $summary['last_error'] ) ? sanitize_text_field( (string) $summary['last_error'] ) : '';

			if ( $failed_files_estimate <= 0 && $total_files <= $files_count ) {
				continue;
			}

			$error_message = sprintf(
				/* translators: 1: sync action, 2: scope label, 3: transferred files, 4: total files, 5: failed batch count */
				__( '%1$s %2$s sync completed with partial transfer: %3$d of %4$d files transferred (%5$d failed batches).', 'admin-site-enhancements' ),
				$action,
				$this->get_sync_scope_label( $scope ),
				$files_count,
				$total_files,
				$failed_batches
			);

			if ( ! empty( $last_error ) ) {
				$error_message .= ' ' . sprintf(
					/* translators: %s: error message */
					__( 'Last error: %s', 'admin-site-enhancements' ),
					$last_error
				);
			}

			$result['errors'][] = $error_message;
		}
	}

	/**
	 * Force all active components into terminal completed state.
	 *
	 * @param array $components Component state.
	 * @return array
	 */
	private function finalize_components_for_completion( $components ) {
		foreach ( $components as $key => $component ) {
			if ( empty( $component['active'] ) ) {
				continue;
			}

			if ( 'completed_with_errors' !== $components[ $key ]['status'] ) {
				$components[ $key ]['status'] = 'completed';
			}
			$components[ $key ]['progress'] = 100;

			if ( 'database' === $key ) {
				if ( empty( $components[ $key ]['total_tables'] ) && ! empty( $components[ $key ]['tables_count'] ) ) {
					$components[ $key ]['total_tables'] = absint( $components[ $key ]['tables_count'] );
				}
				if ( ! empty( $components[ $key ]['total_tables'] ) ) {
					$components[ $key ]['table_index'] = absint( $components[ $key ]['total_tables'] );
				}
			}

			if ( in_array( $key, array( 'media', 'themes', 'plugins', 'other_wp_content' ), true ) ) {
				if ( $components[ $key ]['total_files'] < $components[ $key ]['files_transferred'] ) {
					$components[ $key ]['total_files'] = absint( $components[ $key ]['files_transferred'] );
				}
				$components[ $key ]['current_files'] = absint( $components[ $key ]['files_transferred'] );
			}

			if ( in_array( $key, array( 'themes', 'plugins' ), true ) && ! empty( $components[ $key ]['entities_total'] ) ) {
				$components[ $key ]['entities_completed'] = absint( $components[ $key ]['entities_total'] );
			}
		}

		return $components;
	}

	/**
	 * Resolve the scoped media set for the "Only files used by selected posts"
	 * media sync mode.
	 *
	 * On pull, the source of truth is the remote site so we delegate to the
	 * REST endpoint; on push, the source of truth is the local site so we
	 * run the resolver directly.
	 *
	 * @param string $direction     pull|push.
	 * @param string $rest_url      Remote REST URL (used for pull).
	 * @param string $secret_key    Remote secret key (used for pull).
	 * @param array  $options       Sync options (needs post_types_filter).
	 * @return array|WP_Error Array with attachment_ids and relative_paths, or WP_Error.
	 */
	private function resolve_scoped_media_for_sync( $direction, $rest_url, $secret_key, $options ) {
		$mode     = isset( $options['post_types_filter']['mode'] ) ? (string) $options['post_types_filter']['mode'] : 'all';
		$selected = ! empty( $options['content_post_types'] )
			? (array) $options['content_post_types']
			: ( isset( $options['post_types_filter']['selected'] ) ? (array) $options['post_types_filter']['selected'] : array() );

		if ( 'pull' === $direction ) {
			$response = $this->remote_request(
				'sync/posts/resolve-media-scope',
				array(
					'post_types_filter_mode' => $mode,
					'selected_post_types'    => $selected,
				),
				$rest_url,
				$secret_key,
				array( 'timeout' => 120 )
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			return array(
				'attachment_ids' => isset( $response['attachment_ids'] ) ? array_values( array_map( 'intval', (array) $response['attachment_ids'] ) ) : array(),
				'relative_paths' => isset( $response['relative_paths'] ) ? array_values( array_map( 'strval', (array) $response['relative_paths'] ) ) : array(),
			);
		}

		// Push: resolve locally against this site.
		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Media' ) ) {
			return new WP_Error(
				'scoped_media_resolver_missing',
				__( 'Scoped media resolver class is missing.', 'admin-site-enhancements' )
			);
		}
		$resolver = new ASENHA_Site_Backup_Sync_Scoped_Media();
		$resolved = $resolver->resolve_for_post_types( $mode, $selected );

		return array(
			'attachment_ids' => isset( $resolved['attachment_ids'] ) ? array_values( array_map( 'intval', (array) $resolved['attachment_ids'] ) ) : array(),
			'relative_paths' => isset( $resolved['relative_paths'] ) ? array_values( array_map( 'strval', (array) $resolved['relative_paths'] ) ) : array(),
		);
	}

	/**
	 * Resolve the scoped taxonomy term set when the "Taxonomies" scoped term
	 * sync flow is active (post types filter is selected/except AND posts
	 * are in scope). Pulls use the remote REST endpoint as the source of
	 * truth; pushes run the resolver locally.
	 *
	 * @param string $direction  pull|push.
	 * @param string $rest_url   Remote REST URL (used for pull).
	 * @param string $secret_key Remote secret key (used for pull).
	 * @param array  $options    Sync options (needs post_types_filter + taxonomies_filter).
	 * @return array|WP_Error Resolver output or WP_Error.
	 */
	private function resolve_scoped_terms_for_sync( $direction, $rest_url, $secret_key, $options ) {
		$post_types_mode     = isset( $options['post_types_filter']['mode'] ) ? (string) $options['post_types_filter']['mode'] : 'all';
		$selected_post_types = ! empty( $options['content_post_types'] )
			? (array) $options['content_post_types']
			: ( isset( $options['post_types_filter']['selected'] ) ? (array) $options['post_types_filter']['selected'] : array() );
		$taxonomies_mode     = isset( $options['taxonomies_filter']['mode'] ) ? (string) $options['taxonomies_filter']['mode'] : 'all';
		$selected_taxonomies = isset( $options['taxonomies_filter']['selected'] ) ? (array) $options['taxonomies_filter']['selected'] : array();

		if ( 'pull' === $direction ) {
			$response = $this->remote_request(
				'sync/posts/resolve-terms-scope',
				array(
					'post_types_filter_mode' => $post_types_mode,
					'selected_post_types'    => $selected_post_types,
					'taxonomies_filter_mode' => $taxonomies_mode,
					'selected_taxonomies'    => $selected_taxonomies,
				),
				$rest_url,
				$secret_key,
				array( 'timeout' => 120 )
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			return array(
				'term_taxonomy_ids'         => isset( $response['term_taxonomy_ids'] ) ? array_values( array_map( 'intval', (array) $response['term_taxonomy_ids'] ) ) : array(),
				'term_ids'                  => isset( $response['term_ids'] ) ? array_values( array_map( 'intval', (array) $response['term_ids'] ) ) : array(),
				'term_image_attachment_ids' => isset( $response['term_image_attachment_ids'] ) ? array_values( array_map( 'intval', (array) $response['term_image_attachment_ids'] ) ) : array(),
				'taxonomy_slugs'            => isset( $response['taxonomy_slugs'] ) ? array_values( array_map( 'sanitize_key', (array) $response['taxonomy_slugs'] ) ) : array(),
			);
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Terms' ) ) {
			return new WP_Error(
				'scoped_terms_resolver_missing',
				__( 'Scoped terms resolver class is missing.', 'admin-site-enhancements' )
			);
		}

		$resolver = new ASENHA_Site_Backup_Sync_Scoped_Terms();
		$resolved = $resolver->resolve_for_scope(
			$post_types_mode,
			$selected_post_types,
			array(),
			array(),
			$taxonomies_mode,
			$selected_taxonomies
		);

		return array(
			'term_taxonomy_ids'         => isset( $resolved['term_taxonomy_ids'] ) ? array_values( array_map( 'intval', (array) $resolved['term_taxonomy_ids'] ) ) : array(),
			'term_ids'                  => isset( $resolved['term_ids'] ) ? array_values( array_map( 'intval', (array) $resolved['term_ids'] ) ) : array(),
			'term_image_attachment_ids' => isset( $resolved['term_image_attachment_ids'] ) ? array_values( array_map( 'intval', (array) $resolved['term_image_attachment_ids'] ) ) : array(),
			'taxonomy_slugs'            => isset( $resolved['taxonomy_slugs'] ) ? array_values( array_map( 'sanitize_key', (array) $resolved['taxonomy_slugs'] ) ) : array(),
		);
	}

	/**
	 * Merge newly discovered term-image attachment IDs (and their upload
	 * relative paths) into the scoped media set so that term thumbnails
	 * travel with media sync when the "Only files used by selected posts"
	 * media mode is active.
	 *
	 * Also computes deterministic relative paths from attachment metadata for
	 * the new IDs and appends them to `$options['file_filters']['media']['paths']`.
	 *
	 * This runs after `resolve_scoped_media_for_sync()` so it can top up the
	 * media manifest with term-image paths that wouldn't be discovered by
	 * scanning post content alone.
	 *
	 * Pull flows cannot call attachment_url_to_postid() for remote URLs here,
	 * so the resolver already supplies attachment IDs; we just need to
	 * resolve remote-side relative paths via the attachment meta fetched
	 * during file-manifest resolution (no-op here - the media manifest will
	 * pick them up by ID on the remote side). For push flows the attachment
	 * IDs correspond to the local site, so we can compute relative paths
	 * from `get_attached_file()`.
	 *
	 * @param string $direction            pull|push.
	 * @param int[]  $existing_ids         Current attachment IDs (by reference).
	 * @param array  $existing_paths       Current relative paths (by reference).
	 * @param int[]  $term_image_ids       Term-image attachment IDs from the resolver.
	 * @return array { attachment_ids: int[], relative_paths: string[] }
	 */
	private function merge_term_images_into_scoped_media( $direction, $existing_ids, $existing_paths, $term_image_ids ) {
		$existing_ids   = array_values( array_unique( array_map( 'intval', (array) $existing_ids ) ) );
		$existing_paths = array_values( array_unique( array_map( 'strval', (array) $existing_paths ) ) );
		$term_image_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $term_image_ids ),
					function( $id ) { return $id > 0; }
				)
			)
		);

		if ( empty( $term_image_ids ) ) {
			return array(
				'attachment_ids' => $existing_ids,
				'relative_paths' => $existing_paths,
			);
		}

		$merged_ids = array_values( array_unique( array_merge( $existing_ids, $term_image_ids ) ) );

		$new_paths = array();
		if ( 'push' === $direction ) {
			$uploads  = wp_get_upload_dir();
			$base_dir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
			foreach ( $term_image_ids as $attachment_id ) {
				$file = get_attached_file( $attachment_id );
				if ( ! is_string( $file ) || '' === $file ) {
					continue;
				}
				if ( '' !== $base_dir && 0 === strpos( $file, $base_dir ) ) {
					$rel = ltrim( substr( $file, strlen( $base_dir ) ), '/' );
					if ( '' !== $rel ) {
						$new_paths[] = $rel;
					}
				}
			}
		}

		$merged_paths = array_values( array_unique( array_merge( $existing_paths, $new_paths ) ) );

		return array(
			'attachment_ids' => $merged_ids,
			'relative_paths' => $merged_paths,
		);
	}

	/**
	 * Execute a full Pull sync operation
	 *
	 * Pulls database and/or files from a remote site to this site.
	 *
	 * @param string $sync_id         Unique sync session ID.
	 * @param array  $remote_info     Remote connection info (rest_url, secret_key, site_info).
	 * @param array  $options         Sync options (what to sync, tables, file scopes, etc.).
	 * @return array|WP_Error Result summary or error.
	 */
	public function execute_pull( $sync_id, $remote_info, $options ) {
		$rest_url    = $remote_info['rest_url'];
		$secret_key  = $remote_info['secret_key'];
		$site_info   = isset( $remote_info['site_info'] ) ? $remote_info['site_info'] : array();
		$sync_db     = ( ! empty( $options['sync_database'] ) );
		$sync_media  = ( ! empty( $options['sync_media'] ) );
		$sync_themes = ( ! empty( $options['sync_themes'] ) );
		$sync_plugins = ( ! empty( $options['sync_plugins'] ) );
		$sync_other_wp_content = ( ! empty( $options['sync_other_wp_content'] ) );
		$direction   = 'pull';
		$components  = $this->initialize_sync_components( $options );
		$this->sync_db->set_scoped_terms_active(
			! empty( $options['posts_mode'] )
		);
		$this->sync_db->set_posts_destination_mode(
			isset( $options['posts_destination_mode'] ) ? $options['posts_destination_mode'] : 'replace'
		);
		$this->sync_db->set_posts_destination_author_id(
			isset( $options['posts_destination_author_id'] ) ? $options['posts_destination_author_id'] : 0
		);

		$local_info = array(
			'site_url'   => get_site_url(),
			'home_url'   => get_home_url(),
			'abspath'    => ABSPATH,
			'wp_content' => WP_CONTENT_DIR,
			'upload_dir' => wp_get_upload_dir()['basedir'],
		);

		$replace_pairs = $this->get_auto_replace_pairs( $local_info, $site_info );
		if ( ! empty( $options['custom_pairs'] ) && is_array( $options['custom_pairs'] ) ) {
			$replace_pairs = array_merge( $replace_pairs, $options['custom_pairs'] );
		}

		$preserve_options = isset( $options['preserve_options'] ) ? (array) $options['preserve_options'] : array( ASENHA_SLUG_U, ASENHA_SLUG_U . '_extra', self::SETTINGS_OPTION );
		$ase_extra_option = ASENHA_SLUG_U . '_extra';
		if ( in_array( ASENHA_SLUG_U, $preserve_options, true ) || in_array( $ase_extra_option, $preserve_options, true ) ) {
			if ( ! in_array( ASENHA_SLUG_U, $preserve_options, true ) ) {
				$preserve_options[] = ASENHA_SLUG_U;
			}
			if ( ! in_array( $ase_extra_option, $preserve_options, true ) ) {
				$preserve_options[] = $ase_extra_option;
			}
		}

		// Always preserve sync settings and site URLs locally to prevent
		// secret key overwrite (which breaks subsequent sync) and URL corruption.
		foreach ( array( self::SETTINGS_OPTION, 'siteurl', 'home' ) as $required_option ) {
			if ( ! in_array( $required_option, $preserve_options, true ) ) {
				$preserve_options[] = $required_option;
			}
		}

		$result = array(
			'sync_id'           => $sync_id,
			'direction'         => $direction,
			'db_synced'         => false,
			'files_synced'      => false,
			'tables_count'      => 0,
			'rows_count'        => 0,
			'files_count'       => 0,
			'bytes_transferred' => 0,
			'scopes'            => array(),
			'errors'            => array(),
		);

		// Phase 0: Resolve scoped media set when the "Only files used by
		// selected posts" media mode is active. This must run before DB sync
		// so the attachment branch can be ID-restricted, and before file sync
		// so the media manifest can be filtered by the resolved allowlist.
		$scoped_attachment_ids = array();
		$media_mode            = isset( $options['file_filters']['media']['mode'] ) ? (string) $options['file_filters']['media']['mode'] : 'all';
		$scoped_media_paths    = array();
		if ( 'used_by_posts' === $media_mode && ! empty( $options['posts_mode'] ) ) {
			$resolve_payload = $this->build_sync_progress_payload(
				'running',
				'preparing',
				__( 'Resolving attachments in use...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $resolve_payload );
			$this->write_public_progress( $sync_id, $resolve_payload );

			$scoped = $this->resolve_scoped_media_for_sync( $direction, $rest_url, $secret_key, $options );
			if ( is_wp_error( $scoped ) ) {
				$result['errors'][] = $scoped->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Scoped media resolution failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $scoped->get_error_message(),
				) );
			} else {
				$scoped_attachment_ids = isset( $scoped['attachment_ids'] ) ? (array) $scoped['attachment_ids'] : array();
				$scoped_media_paths    = isset( $scoped['relative_paths'] ) ? (array) $scoped['relative_paths'] : array();

				if ( ! isset( $options['file_filters'] ) || ! is_array( $options['file_filters'] ) ) {
					$options['file_filters'] = array();
				}
				if ( ! isset( $options['file_filters']['media'] ) || ! is_array( $options['file_filters']['media'] ) ) {
					$options['file_filters']['media'] = array( 'mode' => 'used_by_posts', 'paths' => array() );
				}
				$options['file_filters']['media']['paths'] = $scoped_media_paths;
			}
		}

		// Phase 0b: Resolve scoped taxonomy terms when the Taxonomies scope
		// flow is active. The resolver runs even when the dropdown mode is
		// `all` because the presence of the `taxonomies_filter.enabled` flag
		// (set server-side only when post-types filter is selected/except
		// AND posts are in scope) is what gates the scoped-term behavior.
		$scoped_term_taxonomy_ids = array();
		$scoped_term_ids          = array();
		$taxonomies_enabled       = ! empty( $options['posts_mode'] ) && ! empty( $options['taxonomies_filter']['enabled'] );
		if ( $taxonomies_enabled ) {
			$resolve_terms_payload = $this->build_sync_progress_payload(
				'running',
				'preparing',
				__( 'Resolving taxonomy terms in use...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $resolve_terms_payload );
			$this->write_public_progress( $sync_id, $resolve_terms_payload );

			$scoped_terms = $this->resolve_scoped_terms_for_sync( $direction, $rest_url, $secret_key, $options );
			if ( is_wp_error( $scoped_terms ) ) {
				$result['errors'][] = $scoped_terms->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Scoped taxonomy term resolution failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $scoped_terms->get_error_message(),
				) );
			} else {
				$scoped_term_taxonomy_ids = isset( $scoped_terms['term_taxonomy_ids'] ) ? (array) $scoped_terms['term_taxonomy_ids'] : array();
				$scoped_term_ids          = isset( $scoped_terms['term_ids'] ) ? (array) $scoped_terms['term_ids'] : array();
				$term_image_ids           = isset( $scoped_terms['term_image_attachment_ids'] ) ? (array) $scoped_terms['term_image_attachment_ids'] : array();

				if ( ! empty( $term_image_ids ) && 'used_by_posts' === $media_mode ) {
					$merged = $this->merge_term_images_into_scoped_media( $direction, $scoped_attachment_ids, $scoped_media_paths, $term_image_ids );
					$scoped_attachment_ids = isset( $merged['attachment_ids'] ) ? (array) $merged['attachment_ids'] : $scoped_attachment_ids;
					$scoped_media_paths    = isset( $merged['relative_paths'] ) ? (array) $merged['relative_paths'] : $scoped_media_paths;
					if ( isset( $options['file_filters']['media']['paths'] ) ) {
						$options['file_filters']['media']['paths'] = $scoped_media_paths;
					}
				}
			}
		}

		// Phase 1: File Pull (themes, plugins, other_wp_content only).
		//
		// Non-media code files are pulled before the database so that
		// code (plugins / themes / other wp-content) lands while the
		// local DB still references the pre-sync state. The database
		// pull then overwrites local DB so code and data are coherent.
		// The media phase is deferred to Phase 3 so its attachment
		// record registration operates against the post-DB-sync
		// wp_posts, preventing duplicated attachment rows.
		$code_file_scopes = array();
		if ( $sync_themes ) {
			$code_file_scopes[] = 'themes';
		}
		if ( $sync_plugins ) {
			$code_file_scopes[] = 'plugins';
		}
		if ( $sync_other_wp_content ) {
			$code_file_scopes[] = 'other_wp_content';
		}

		$media_file_scopes = array();
		if ( $sync_media ) {
			$media_file_scopes[] = 'media';
		}

		// Shared closure: run one file-phase pass for the given scopes.
		// Keeps result accumulation consistent across Phase 1 (code)
		// and Phase 3 (media) without duplicating the inner block.
		$run_file_pull_phase = function( $phase_scopes ) use ( $sync_id, $rest_url, $secret_key, &$options, &$components, $direction, &$result ) {
			if ( empty( $phase_scopes ) ) {
				return;
			}

			foreach ( $phase_scopes as $scope ) {
				if ( isset( $components[ $scope ] ) && 'pending' === $components[ $scope ]['status'] ) {
					$components[ $scope ]['status'] = 'running';
				}
			}

			$file_start_payload = $this->build_sync_progress_payload(
				'running',
				'files',
				__( 'Pulling files...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $file_start_payload );
			$this->write_public_progress( $sync_id, $file_start_payload );

			$files_result = $this->sync_files->pull_files(
				$sync_id,
				$rest_url,
				$secret_key,
				$phase_scopes,
				$options,
				function( $progress_data ) use ( $sync_id, &$components, $direction ) {
					$components = $this->apply_files_component_progress( $components, $progress_data );
					$message    = isset( $progress_data['message'] ) ? $progress_data['message'] : __( 'Pulling files...', 'admin-site-enhancements' );
					$payload    = $this->build_sync_progress_payload(
						'running',
						'files',
						$message,
						$direction,
						$components,
						array(
							'sub_progress' => isset( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array(),
						)
					);
					$this->write_public_progress( $sync_id, $payload );
				}
			);

			if ( is_wp_error( $files_result ) ) {
				foreach ( $phase_scopes as $scope ) {
					if ( isset( $components[ $scope ] ) && ! empty( $components[ $scope ]['active'] ) ) {
						$components[ $scope ]['status'] = 'failed';
					}
				}
				$result['errors'][] = $files_result->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'File pull failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $files_result->get_error_message(),
				) );
				return;
			}

			$phase_scopes_summary = isset( $files_result['scopes'] ) && is_array( $files_result['scopes'] ) ? $files_result['scopes'] : array();
			$prior_scopes_summary = isset( $result['scopes'] ) && is_array( $result['scopes'] ) ? $result['scopes'] : array();

			$result['files_synced']      = true;
			$result['files_count']       = (int) ( isset( $result['files_count'] ) ? $result['files_count'] : 0 ) + (int) ( isset( $files_result['files_count'] ) ? $files_result['files_count'] : 0 );
			$result['bytes_transferred'] = (int) ( isset( $result['bytes_transferred'] ) ? $result['bytes_transferred'] : 0 ) + (int) ( isset( $files_result['bytes_transferred'] ) ? $files_result['bytes_transferred'] : 0 );
			$result['scopes']            = array_merge( $prior_scopes_summary, $phase_scopes_summary );
			$components                  = $this->complete_files_components( $components, $phase_scopes_summary );
			$this->append_scope_failures_to_result( $result, $phase_scopes_summary, $direction );
		};

		$run_file_pull_phase( $code_file_scopes );

		// Phase 2: Database Pull (runs after code files so the DB lands
		// on top of a filesystem that already matches the source, and
		// before the media phase so apply_media_attachment_records()
		// can resolve paths against the freshly synced attachment rows).
		if ( $sync_db ) {
			$components['database']['status'] = 'running';
			$db_start_payload = $this->build_sync_progress_payload(
				'running',
				'database',
				__( 'Pulling database...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $db_start_payload );
			$this->write_public_progress( $sync_id, $db_start_payload );

			$asenha_cpt_defs_scope = array(
				'mode'           => isset( $options['asenha_cpt_definitions_filter']['mode'] ) ? (string) $options['asenha_cpt_definitions_filter']['mode'] : 'all',
				'selected_slugs' => isset( $options['asenha_cpt_definitions_filter']['selected'] ) ? (array) $options['asenha_cpt_definitions_filter']['selected'] : array(),
			);

			$asenha_ctax_defs_scope = array(
				'mode'           => isset( $options['asenha_ctax_definitions_filter']['mode'] ) ? (string) $options['asenha_ctax_definitions_filter']['mode'] : 'all',
				'selected_slugs' => isset( $options['asenha_ctax_definitions_filter']['selected'] ) ? (array) $options['asenha_ctax_definitions_filter']['selected'] : array(),
			);

			$asenha_cfgroup_defs_scope = array(
				'mode'           => isset( $options['asenha_cfgroup_definitions_filter']['mode'] ) ? (string) $options['asenha_cfgroup_definitions_filter']['mode'] : 'all',
				'selected_slugs' => isset( $options['asenha_cfgroup_definitions_filter']['selected'] ) ? (array) $options['asenha_cfgroup_definitions_filter']['selected'] : array(),
			);

			$selected_post_types = $this->omit_unscoped_attachments_from_post_types(
				$options,
				isset( $options['post_types_filter']['selected'] ) ? (array) $options['post_types_filter']['selected'] : array(),
				$scoped_attachment_ids
			);

			$db_result = $this->sync_db->pull_database(
				$sync_id,
				$rest_url,
				$secret_key,
				$replace_pairs,
				$preserve_options,
				isset( $options['selected_tables'] ) ? $options['selected_tables'] : array(),
				isset( $options['post_types_filter']['mode'] ) ? (string) $options['post_types_filter']['mode'] : 'all',
				$selected_post_types,
				function( $progress_data ) use ( $sync_id, &$components, $direction ) {
					$components = $this->apply_database_component_progress( $components, $progress_data );
					$message    = isset( $progress_data['message'] ) ? $progress_data['message'] : __( 'Pulling database...', 'admin-site-enhancements' );
					$payload    = $this->build_sync_progress_payload(
						'running',
						'database',
						$message,
						$direction,
						$components,
						array(
							'sub_progress' => isset( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array(),
						)
					);
					$this->write_public_progress( $sync_id, $payload );
				},
				$scoped_attachment_ids,
				$asenha_cpt_defs_scope,
				$scoped_term_taxonomy_ids,
				$scoped_term_ids,
				$asenha_ctax_defs_scope,
				$asenha_cfgroup_defs_scope
			);

			if ( is_wp_error( $db_result ) ) {
				$components['database']['status'] = 'failed';
				$result['errors'][] = $db_result->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Database pull failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $db_result->get_error_message(),
				) );
			} else {
				$result['db_synced']    = true;
				$result['tables_count'] = isset( $db_result['tables_count'] ) ? $db_result['tables_count'] : 0;
				$result['rows_count']   = isset( $db_result['rows_count'] ) ? $db_result['rows_count'] : 0;
				$components = $this->complete_database_component(
					$components,
					$result['tables_count'],
					$result['rows_count']
				);
			}
		}

		// Phase 3: Media file pull. Runs after the database so
		// apply_media_attachment_records() resolves attachment paths
		// against the post-DB-sync wp_posts, preventing duplicated
		// attachment rows in scoped media syncs.
		$run_file_pull_phase( $media_file_scopes );

		// Phase 4: Finalize.
		$final_status = empty( $result['errors'] ) ? 'completed' : 'completed_with_errors';
		$components   = $this->finalize_components_for_completion( $components );
		$final_payload = $this->build_sync_progress_payload(
			$final_status,
			'complete',
			__( 'Sync completed.', 'admin-site-enhancements' ),
			$direction,
			$components,
			array(
				'result' => $result,
			)
		);
		$this->save_sync_state( $sync_id, $final_payload );
		$this->write_public_progress( $sync_id, $final_payload );

		$this->logger->log( 'sync', 'info', __( 'Pull sync completed', 'admin-site-enhancements' ), array(
			'sync_id' => $sync_id,
			'result'  => $result,
		) );

		return $result;
	}

	/**
	 * Execute a full Push sync operation
	 *
	 * Pushes database and/or files from this site to a remote site.
	 *
	 * @param string $sync_id         Unique sync session ID.
	 * @param array  $remote_info     Remote connection info (rest_url, secret_key, site_info).
	 * @param array  $options         Sync options.
	 * @return array|WP_Error Result summary or error.
	 */
	public function execute_push( $sync_id, $remote_info, $options ) {
		$rest_url     = $remote_info['rest_url'];
		$secret_key   = $remote_info['secret_key'];
		$site_info    = isset( $remote_info['site_info'] ) ? $remote_info['site_info'] : array();
		$sync_db      = ( ! empty( $options['sync_database'] ) );
		$sync_media   = ( ! empty( $options['sync_media'] ) );
		$sync_themes  = ( ! empty( $options['sync_themes'] ) );
		$sync_plugins = ( ! empty( $options['sync_plugins'] ) );
		$sync_other_wp_content = ( ! empty( $options['sync_other_wp_content'] ) );
		$direction    = 'push';
		$components   = $this->initialize_sync_components( $options );
		$this->sync_db->set_scoped_terms_active(
			! empty( $options['posts_mode'] )
		);
		$this->sync_db->set_posts_destination_mode(
			isset( $options['posts_destination_mode'] ) ? $options['posts_destination_mode'] : 'replace'
		);
		$this->sync_db->set_posts_destination_author_id(
			isset( $options['posts_destination_author_id'] ) ? $options['posts_destination_author_id'] : 0
		);

		$remote_post_max_size = isset( $site_info['post_max_size'] ) ? absint( $site_info['post_max_size'] ) : 0;
		if ( $remote_post_max_size > 0 ) {
			// Keep payload below remote post_max_size to avoid 413 errors.
			$this->sync_files->set_max_batch_size( max( 262144, (int) floor( $remote_post_max_size * 0.75 ) ) );
		}

		$local_info = array(
			'site_url'   => get_site_url(),
			'home_url'   => get_home_url(),
			'abspath'    => ABSPATH,
			'wp_content' => WP_CONTENT_DIR,
			'upload_dir' => wp_get_upload_dir()['basedir'],
		);

		// For Push, we swap search/replace direction: local -> remote.
		$replace_pairs = $this->get_auto_replace_pairs( $site_info, $local_info );
		if ( ! empty( $options['custom_pairs'] ) && is_array( $options['custom_pairs'] ) ) {
			$replace_pairs = array_merge( $replace_pairs, $options['custom_pairs'] );
		}

		$preserve_options = isset( $options['preserve_options'] ) ? (array) $options['preserve_options'] : array( ASENHA_SLUG_U, ASENHA_SLUG_U . '_extra', self::SETTINGS_OPTION );
		$ase_extra_option = ASENHA_SLUG_U . '_extra';
		if ( in_array( ASENHA_SLUG_U, $preserve_options, true ) || in_array( $ase_extra_option, $preserve_options, true ) ) {
			if ( ! in_array( ASENHA_SLUG_U, $preserve_options, true ) ) {
				$preserve_options[] = ASENHA_SLUG_U;
			}
			if ( ! in_array( $ase_extra_option, $preserve_options, true ) ) {
				$preserve_options[] = $ase_extra_option;
			}
		}

		// Always preserve sync settings and site URLs on the remote to prevent
		// secret key overwrite (which breaks file sync) and URL corruption.
		foreach ( array( self::SETTINGS_OPTION, 'siteurl', 'home' ) as $required_option ) {
			if ( ! in_array( $required_option, $preserve_options, true ) ) {
				$preserve_options[] = $required_option;
			}
		}

		$result = array(
			'sync_id'           => $sync_id,
			'direction'         => $direction,
			'db_synced'         => false,
			'files_synced'      => false,
			'tables_count'      => 0,
			'rows_count'        => 0,
			'files_count'       => 0,
			'bytes_transferred' => 0,
			'scopes'            => array(),
			'errors'            => array(),
		);

		// Phase 0: Resolve scoped media set when the "Only files used by
		// selected posts" media mode is active. This must run before DB sync
		// so the attachment branch can be ID-restricted, and before file sync
		// so the media manifest can be filtered by the resolved allowlist.
		$scoped_attachment_ids = array();
		$media_mode            = isset( $options['file_filters']['media']['mode'] ) ? (string) $options['file_filters']['media']['mode'] : 'all';
		$scoped_media_paths    = array();
		if ( 'used_by_posts' === $media_mode && ! empty( $options['posts_mode'] ) ) {
			$resolve_payload = $this->build_sync_progress_payload(
				'running',
				'preparing',
				__( 'Resolving attachments in use...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $resolve_payload );
			$this->write_public_progress( $sync_id, $resolve_payload );

			$scoped = $this->resolve_scoped_media_for_sync( $direction, $rest_url, $secret_key, $options );
			if ( is_wp_error( $scoped ) ) {
				$result['errors'][] = $scoped->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Scoped media resolution failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $scoped->get_error_message(),
				) );
			} else {
				$scoped_attachment_ids = isset( $scoped['attachment_ids'] ) ? (array) $scoped['attachment_ids'] : array();
				$scoped_media_paths    = isset( $scoped['relative_paths'] ) ? (array) $scoped['relative_paths'] : array();

				if ( ! isset( $options['file_filters'] ) || ! is_array( $options['file_filters'] ) ) {
					$options['file_filters'] = array();
				}
				if ( ! isset( $options['file_filters']['media'] ) || ! is_array( $options['file_filters']['media'] ) ) {
					$options['file_filters']['media'] = array( 'mode' => 'used_by_posts', 'paths' => array() );
				}
				$options['file_filters']['media']['paths'] = $scoped_media_paths;
			}
		}

		// Phase 0b: Resolve scoped taxonomy terms when the Taxonomies scope
		// flow is active. Mirrors the pull-side resolve step.
		$scoped_term_taxonomy_ids = array();
		$scoped_term_ids          = array();
		$taxonomies_enabled       = ! empty( $options['posts_mode'] ) && ! empty( $options['taxonomies_filter']['enabled'] );
		if ( $taxonomies_enabled ) {
			$resolve_terms_payload = $this->build_sync_progress_payload(
				'running',
				'preparing',
				__( 'Resolving taxonomy terms in use...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $resolve_terms_payload );
			$this->write_public_progress( $sync_id, $resolve_terms_payload );

			$scoped_terms = $this->resolve_scoped_terms_for_sync( $direction, $rest_url, $secret_key, $options );
			if ( is_wp_error( $scoped_terms ) ) {
				$result['errors'][] = $scoped_terms->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Scoped taxonomy term resolution failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $scoped_terms->get_error_message(),
				) );
			} else {
				$scoped_term_taxonomy_ids = isset( $scoped_terms['term_taxonomy_ids'] ) ? (array) $scoped_terms['term_taxonomy_ids'] : array();
				$scoped_term_ids          = isset( $scoped_terms['term_ids'] ) ? (array) $scoped_terms['term_ids'] : array();
				$term_image_ids           = isset( $scoped_terms['term_image_attachment_ids'] ) ? (array) $scoped_terms['term_image_attachment_ids'] : array();

				if ( ! empty( $term_image_ids ) && 'used_by_posts' === $media_mode ) {
					$merged = $this->merge_term_images_into_scoped_media( $direction, $scoped_attachment_ids, $scoped_media_paths, $term_image_ids );
					$scoped_attachment_ids = isset( $merged['attachment_ids'] ) ? (array) $merged['attachment_ids'] : $scoped_attachment_ids;
					$scoped_media_paths    = isset( $merged['relative_paths'] ) ? (array) $merged['relative_paths'] : $scoped_media_paths;
					if ( isset( $options['file_filters']['media']['paths'] ) ) {
						$options['file_filters']['media']['paths'] = $scoped_media_paths;
					}
				}
			}
		}

		// Phase 1: File Push (themes, plugins, other_wp_content only).
		//
		// Non-media code files are pushed before the database so the
		// remote's new code (plugins / themes / other wp-content) lands
		// while its DB still reflects the pre-sync state. The database
		// push then overwrites the remote DB so code and data are
		// coherent. The media phase is deferred to Phase 3 so its
		// attachment record registration operates against the post-DB
		// wp_posts on the remote, preventing duplicated attachment rows.
		$code_file_scopes = array();
		if ( $sync_themes ) {
			$code_file_scopes[] = 'themes';
		}
		if ( $sync_plugins ) {
			$code_file_scopes[] = 'plugins';
		}
		if ( $sync_other_wp_content ) {
			$code_file_scopes[] = 'other_wp_content';
		}

		$media_file_scopes = array();
		if ( $sync_media ) {
			$media_file_scopes[] = 'media';
		}

		// Shared closure: run one file-phase pass for the given scopes.
		// Keeps result accumulation consistent across Phase 1 (code)
		// and Phase 3 (media) without duplicating the inner block.
		$run_file_push_phase = function( $phase_scopes ) use ( $sync_id, $rest_url, $secret_key, &$options, &$components, $direction, &$result ) {
			if ( empty( $phase_scopes ) ) {
				return;
			}

			foreach ( $phase_scopes as $scope ) {
				if ( isset( $components[ $scope ] ) && 'pending' === $components[ $scope ]['status'] ) {
					$components[ $scope ]['status'] = 'running';
				}
			}

			$file_start_payload = $this->build_sync_progress_payload(
				'running',
				'files',
				__( 'Pushing files...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $file_start_payload );
			$this->write_public_progress( $sync_id, $file_start_payload );

			$files_result = $this->sync_files->push_files(
				$sync_id,
				$rest_url,
				$secret_key,
				$phase_scopes,
				$options,
				function( $progress_data ) use ( $sync_id, &$components, $direction ) {
					$components = $this->apply_files_component_progress( $components, $progress_data );
					$message    = isset( $progress_data['message'] ) ? $progress_data['message'] : __( 'Pushing files...', 'admin-site-enhancements' );
					$payload    = $this->build_sync_progress_payload(
						'running',
						'files',
						$message,
						$direction,
						$components,
						array(
							'sub_progress' => isset( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array(),
						)
					);
					$this->write_public_progress( $sync_id, $payload );
				}
			);

			if ( is_wp_error( $files_result ) ) {
				foreach ( $phase_scopes as $scope ) {
					if ( isset( $components[ $scope ] ) && ! empty( $components[ $scope ]['active'] ) ) {
						$components[ $scope ]['status'] = 'failed';
					}
				}
				$result['errors'][] = $files_result->get_error_message();
				return;
			}

			$phase_scopes_summary = isset( $files_result['scopes'] ) && is_array( $files_result['scopes'] ) ? $files_result['scopes'] : array();
			$prior_scopes_summary = isset( $result['scopes'] ) && is_array( $result['scopes'] ) ? $result['scopes'] : array();

			$result['files_synced']      = true;
			$result['files_count']       = (int) ( isset( $result['files_count'] ) ? $result['files_count'] : 0 ) + (int) ( isset( $files_result['files_count'] ) ? $files_result['files_count'] : 0 );
			$result['bytes_transferred'] = (int) ( isset( $result['bytes_transferred'] ) ? $result['bytes_transferred'] : 0 ) + (int) ( isset( $files_result['bytes_transferred'] ) ? $files_result['bytes_transferred'] : 0 );
			$result['scopes']            = array_merge( $prior_scopes_summary, $phase_scopes_summary );
			$components                  = $this->complete_files_components( $components, $phase_scopes_summary );
			$this->append_scope_failures_to_result( $result, $phase_scopes_summary, $direction );
		};

		$run_file_push_phase( $code_file_scopes );

		// Phase 2: Database Push (runs after code files so the remote
		// DB lands on top of a filesystem that already matches the
		// source, and before the media phase so the remote's
		// apply_media_attachment_records() can resolve paths against
		// the freshly synced attachment rows).
		if ( $sync_db ) {
			$components['database']['status'] = 'running';
			$db_start_payload = $this->build_sync_progress_payload(
				'running',
				'database',
				__( 'Pushing database...', 'admin-site-enhancements' ),
				$direction,
				$components
			);
			$this->save_sync_state( $sync_id, $db_start_payload );
			$this->write_public_progress( $sync_id, $db_start_payload );

			$asenha_cpt_defs_scope = array(
				'mode'           => isset( $options['asenha_cpt_definitions_filter']['mode'] ) ? (string) $options['asenha_cpt_definitions_filter']['mode'] : 'all',
				'selected_slugs' => isset( $options['asenha_cpt_definitions_filter']['selected'] ) ? (array) $options['asenha_cpt_definitions_filter']['selected'] : array(),
			);

			$asenha_ctax_defs_scope = array(
				'mode'           => isset( $options['asenha_ctax_definitions_filter']['mode'] ) ? (string) $options['asenha_ctax_definitions_filter']['mode'] : 'all',
				'selected_slugs' => isset( $options['asenha_ctax_definitions_filter']['selected'] ) ? (array) $options['asenha_ctax_definitions_filter']['selected'] : array(),
			);

			$asenha_cfgroup_defs_scope = array(
				'mode'           => isset( $options['asenha_cfgroup_definitions_filter']['mode'] ) ? (string) $options['asenha_cfgroup_definitions_filter']['mode'] : 'all',
				'selected_slugs' => isset( $options['asenha_cfgroup_definitions_filter']['selected'] ) ? (array) $options['asenha_cfgroup_definitions_filter']['selected'] : array(),
			);

			$selected_post_types = $this->omit_unscoped_attachments_from_post_types(
				$options,
				isset( $options['post_types_filter']['selected'] ) ? (array) $options['post_types_filter']['selected'] : array(),
				$scoped_attachment_ids
			);

			$db_result = $this->sync_db->push_database(
				$sync_id,
				$rest_url,
				$secret_key,
				$replace_pairs,
				$preserve_options,
				isset( $options['selected_tables'] ) ? $options['selected_tables'] : array(),
				isset( $options['post_types_filter']['mode'] ) ? (string) $options['post_types_filter']['mode'] : 'all',
				$selected_post_types,
				function( $progress_data ) use ( $sync_id, &$components, $direction ) {
					$components = $this->apply_database_component_progress( $components, $progress_data );
					$message    = isset( $progress_data['message'] ) ? $progress_data['message'] : __( 'Pushing database...', 'admin-site-enhancements' );
					$payload    = $this->build_sync_progress_payload(
						'running',
						'database',
						$message,
						$direction,
						$components,
						array(
							'sub_progress' => isset( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array(),
						)
					);
					$this->write_public_progress( $sync_id, $payload );
				},
				$scoped_attachment_ids,
				$asenha_cpt_defs_scope,
				$scoped_term_taxonomy_ids,
				$scoped_term_ids,
				$asenha_ctax_defs_scope,
				$asenha_cfgroup_defs_scope
			);

			if ( is_wp_error( $db_result ) ) {
				$components['database']['status'] = 'failed';
				$result['errors'][] = $db_result->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Database push failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $db_result->get_error_message(),
				) );
			} else {
				$result['db_synced']    = true;
				$result['tables_count'] = isset( $db_result['tables_count'] ) ? $db_result['tables_count'] : 0;
				$result['rows_count']   = isset( $db_result['rows_count'] ) ? $db_result['rows_count'] : 0;
				$components = $this->complete_database_component(
					$components,
					$result['tables_count'],
					$result['rows_count']
				);
			}
		}

		// Phase 3: Media file push. Runs after the database so the
		// remote apply_media_attachment_records() resolves attachment
		// paths against the post-DB-sync wp_posts, preventing
		// duplicated attachment rows in scoped media syncs.
		$run_file_push_phase( $media_file_scopes );

		// Phase 4: Finalize.
		$final_status = empty( $result['errors'] ) ? 'completed' : 'completed_with_errors';
		$components   = $this->finalize_components_for_completion( $components );
		$final_payload = $this->build_sync_progress_payload(
			$final_status,
			'complete',
			__( 'Sync completed.', 'admin-site-enhancements' ),
			$direction,
			$components,
			array(
				'result' => $result,
			)
		);
		$this->save_sync_state( $sync_id, $final_payload );
		$this->write_public_progress( $sync_id, $final_payload );

		$this->logger->log( 'sync', 'info', __( 'Push sync completed', 'admin-site-enhancements' ), array(
			'sync_id' => $sync_id,
			'result'  => $result,
		) );

		return $result;
	}

	/**
	 * Cancel a running sync operation
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return bool True on success.
	 */
	public function cancel_sync( $sync_id ) {
		$this->restore_plugin_quarantine_if_needed( $sync_id );

		$state = $this->get_sync_state( $sync_id );
		if ( is_array( $state ) && isset( $state['status'] ) && 'running' === $state['status'] ) {
			$this->save_sync_state( $sync_id, array(
				'status'   => 'cancelled',
				'phase'    => isset( $state['phase'] ) ? $state['phase'] : 'unknown',
				'progress' => isset( $state['progress'] ) ? $state['progress'] : 0,
				'message'  => __( 'Sync cancelled by user.', 'admin-site-enhancements' ),
			) );
			$this->write_public_progress( $sync_id, array(
				'status'   => 'cancelled',
				'progress' => isset( $state['progress'] ) ? $state['progress'] : 0,
				'message'  => __( 'Sync cancelled by user.', 'admin-site-enhancements' ),
			) );

			// Rollback temp tables if any exist.
			$this->sync_db->rollback_temp_tables();

			return true;
		}
		return false;
	}

	/**
	 * Restore plugin quarantine when a sync exits before DB completion.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function restore_plugin_quarantine_if_needed( $sync_id ) {
		$cursor = $this->get_sync_cursor( $sync_id );
		if ( empty( $cursor['plugin_quarantine']['active'] ) ) {
			return;
		}

		$db_completed = ! empty( $cursor['plugin_quarantine']['db_completed'] ) || ! empty( $cursor['result']['db_synced'] );
		if ( $db_completed ) {
			return;
		}

		$plugin_files_touched = ! empty( $cursor['plugin_quarantine']['plugin_files_touched'] )
			|| ! empty( $cursor['plugin_quarantine']['plugin_files_started'] );
		if ( $plugin_files_touched ) {
			$this->logger->log( 'sync', 'warning', __( 'Plugin quarantine kept active after code sync failure', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'reason'  => 'plugin_files_touched',
			) );

			$params      = get_transient( $this->params_transient_key( $sync_id ) );
			$params      = is_array( $params ) ? $params : array();
			$direction   = isset( $params['direction'] ) ? (string) $params['direction'] : ( isset( $cursor['direction'] ) ? (string) $cursor['direction'] : 'push' );
			$remote_info = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
			$rest_url    = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
			$secret_key  = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';

			if ( 'push' === $direction && '' !== $rest_url && '' !== $secret_key ) {
				$result = $this->remote_request(
					'plugins/quarantine-restore',
					array(
						'sync_id'          => $sync_id,
						'keep_quarantined' => true,
						'reason'           => 'plugin_files_touched',
					),
					$rest_url,
					$secret_key,
					array( 'timeout' => 20 )
				);
				if ( is_wp_error( $result ) ) {
					$result = $this->normalize_plugin_quarantine_route_error( $result );
					$this->logger->log( 'sync', 'warning', __( 'Plugin quarantine restore failed', 'admin-site-enhancements' ), array(
						'sync_id' => $sync_id,
						'error'   => $result->get_error_message(),
					) );
				}
			} else {
				$this->restore_local_quarantine_active_state( $sync_id );
			}

			return;
		}

		$params      = get_transient( $this->params_transient_key( $sync_id ) );
		$params      = is_array( $params ) ? $params : array();
		$direction   = isset( $params['direction'] ) ? (string) $params['direction'] : ( isset( $cursor['direction'] ) ? (string) $cursor['direction'] : 'push' );
		$remote_info = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
		$rest_url    = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
		$secret_key  = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';

		if ( 'push' === $direction && '' !== $rest_url && '' !== $secret_key ) {
			$result = $this->remote_request(
				'plugins/quarantine-restore',
				array( 'sync_id' => $sync_id ),
				$rest_url,
				$secret_key,
				array( 'timeout' => 20 )
			);
			if ( is_wp_error( $result ) ) {
				$result = $this->normalize_plugin_quarantine_route_error( $result );
				$this->logger->log( 'sync', 'warning', __( 'Plugin quarantine restore failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $result->get_error_message(),
				) );
			}
		} else {
			$this->restore_local_plugin_quarantine( $sync_id, false );
		}
	}

	/**
	 * Determine whether plugin quarantine should run for this sync.
	 *
	 * @param array $options Sync options.
	 * @return bool
	 */
	private function should_use_plugin_quarantine( $options ) {
		return ! empty( $options['sync_plugins'] ) && ! empty( $options['sync_database'] );
	}

	/**
	 * Convert missing quarantine routes into an actionable upgrade message.
	 *
	 * Older destination sites do not expose the quarantine endpoints, and
	 * WordPress reports that as the generic `rest_no_route` message.
	 *
	 * @param WP_Error $error Remote request error.
	 * @return WP_Error
	 */
	private function normalize_plugin_quarantine_route_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return $error;
		}

		$data      = $error->get_error_data();
		$rest_code = is_array( $data ) && isset( $data['rest_code'] ) ? (string) $data['rest_code'] : '';
		$endpoint  = is_array( $data ) && isset( $data['endpoint'] ) ? (string) $data['endpoint'] : '';
		if ( 'rest_no_route' !== $rest_code || false === strpos( $endpoint, 'plugins/quarantine-' ) ) {
			return $error;
		}

		return new WP_Error(
			'plugin_quarantine_route_missing',
			__( 'The destination site does not expose the plugin quarantine sync endpoints. Update ASE Pro on the destination site, reconnect, then run the sync again.', 'admin-site-enhancements' ),
			$data
		);
	}

	/**
	 * Start plugin quarantine on the destination if needed.
	 *
	 * @param string $sync_id     Sync ID.
	 * @param array  $params      Sync params.
	 * @param array  $cursor      Current cursor.
	 * @param array  $file_scopes Current file scopes.
	 * @return array|WP_Error Updated cursor or error.
	 */
	private function start_plugin_quarantine_if_needed( $sync_id, $params, $cursor, $file_scopes ) {
		if ( ! in_array( 'plugins', (array) $file_scopes, true ) ) {
			return $cursor;
		}

		$options = isset( $params['options'] ) ? (array) $params['options'] : array();
		if ( ! $this->should_use_plugin_quarantine( $options ) ) {
			return $cursor;
		}

		if ( ! empty( $cursor['plugin_quarantine']['active'] ) ) {
			return $cursor;
		}

		$direction   = isset( $params['direction'] ) ? (string) $params['direction'] : 'push';
		$remote_info = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
		$rest_url    = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
		$secret_key  = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';
		$source      = $this->get_source_plugin_activation_state( $direction, $rest_url, $secret_key );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		if ( 'push' === $direction ) {
			$result = $this->remote_request(
				'plugins/quarantine-start',
				array(
					'sync_id'                 => $sync_id,
					'source_active_plugins'   => $source['active_plugins'],
					'source_sitewide_plugins' => $source['active_sitewide_plugins'],
				),
				$rest_url,
				$secret_key,
				array( 'timeout' => 20 )
			);
			if ( is_wp_error( $result ) ) {
				return $this->normalize_plugin_quarantine_route_error( $result );
			}
		} else {
			$result = $this->start_local_plugin_quarantine( $sync_id, $source['active_plugins'], $source['active_sitewide_plugins'] );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$verification = $this->verify_plugin_quarantine_enforced( $sync_id, $direction, $rest_url, $secret_key, $result );
		if ( is_wp_error( $verification ) ) {
			$this->logger->log( 'sync', 'error', __( 'Plugin quarantine enforcement verification failed', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'error'   => $verification->get_error_message(),
			) );
			return $verification;
		}

		$cursor['plugin_quarantine'] = array(
			'active'                  => true,
			'db_completed'            => false,
			'released'                => false,
			'guard_verified'          => true,
			'source_active_plugins'   => $source['active_plugins'],
			'source_sitewide_plugins' => $source['active_sitewide_plugins'],
			'started_at'              => time(),
		);
		$this->save_sync_cursor( $sync_id, $cursor );

		$this->logger->log( 'sync', 'info', __( 'Plugin quarantine started', 'admin-site-enhancements' ), array(
			'sync_id'       => $sync_id,
			'direction'     => $direction,
			'source_active' => count( $source['active_plugins'] ) + count( $source['active_sitewide_plugins'] ),
		) );

		return $cursor;
	}

	/**
	 * Mark the destination quarantine as past the DB commit point.
	 *
	 * @param string $sync_id Sync ID.
	 * @param array  $cursor  Current cursor.
	 * @return array
	 */
	private function mark_plugin_quarantine_db_completed( $sync_id, $cursor ) {
		if ( empty( $cursor['plugin_quarantine']['active'] ) ) {
			return $cursor;
		}

		$cursor['plugin_quarantine']['db_completed'] = true;
		$this->save_sync_cursor( $sync_id, $cursor );

		return $cursor;
	}

	/**
	 * Finish plugin quarantine after all sync components completed.
	 *
	 * @param string $sync_id Sync ID.
	 * @param array  $cursor  Current cursor.
	 * @return array Result data.
	 */
	private function finish_plugin_quarantine_if_needed( $sync_id, $cursor ) {
		if ( empty( $cursor['plugin_quarantine']['active'] ) || ! empty( $cursor['plugin_quarantine']['released'] ) ) {
			return array( 'skipped' => true );
		}

		$source_active   = isset( $cursor['plugin_quarantine']['source_active_plugins'] ) ? (array) $cursor['plugin_quarantine']['source_active_plugins'] : array();
		$source_sitewide = isset( $cursor['plugin_quarantine']['source_sitewide_plugins'] ) ? (array) $cursor['plugin_quarantine']['source_sitewide_plugins'] : array();
		$direction       = isset( $cursor['direction'] ) ? (string) $cursor['direction'] : 'push';
		$params          = get_transient( $this->params_transient_key( $sync_id ) );
		$params          = is_array( $params ) ? $params : array();
		$remote_info     = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
		$rest_url        = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
		$secret_key      = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';

		if ( 'push' === $direction ) {
			if ( '' === $rest_url || '' === $secret_key ) {
				return array(
					'released' => false,
					'error'    => __( 'Could not release plugin quarantine because sync connection parameters were unavailable.', 'admin-site-enhancements' ),
				);
			}

			$result = $this->remote_request(
				'plugins/quarantine-finish',
				array(
					'sync_id'                 => $sync_id,
					'source_active_plugins'   => $source_active,
					'source_sitewide_plugins' => $source_sitewide,
					'verify_after'            => true,
				),
				$rest_url,
				$secret_key,
				array( 'timeout' => 40 )
			);
			if ( is_wp_error( $result ) ) {
				$result = $this->normalize_plugin_quarantine_route_error( $result );
				return array(
					'released' => false,
					'error'    => $result->get_error_message(),
				);
			}
		} else {
			$result = $this->finish_local_plugin_quarantine( $sync_id, $source_active, $source_sitewide );
		}

		if ( ! empty( $result['released'] ) ) {
			$cursor['plugin_quarantine']['released'] = true;
			$this->save_sync_cursor( $sync_id, $cursor );
		}

		return is_array( $result ) ? $result : array( 'released' => false );
	}

	/**
	 * Get intended source active plugin state.
	 *
	 * @param string $direction  Sync direction.
	 * @param string $rest_url   Remote REST URL.
	 * @param string $secret_key Remote secret key.
	 * @return array|WP_Error
	 */
	private function get_source_plugin_activation_state( $direction, $rest_url, $secret_key ) {
		if ( 'pull' === $direction ) {
			$response = $this->remote_request(
				'plugins/quarantine-status',
				array( 'sync_id' => '' ),
				$rest_url,
				$secret_key,
				array( 'timeout' => 20 )
			);
			if ( is_wp_error( $response ) ) {
				return $this->normalize_plugin_quarantine_route_error( $response );
			}
			return array(
				'active_plugins'          => isset( $response['active_plugins'] ) ? $this->sanitize_plugin_list( $response['active_plugins'] ) : array(),
				'active_sitewide_plugins' => isset( $response['active_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $response['active_sitewide_plugins'] ) : array(),
			);
		}

		return array(
			'active_plugins'          => $this->sanitize_plugin_list( get_option( 'active_plugins', array() ) ),
			'active_sitewide_plugins' => $this->sanitize_sitewide_plugin_map( is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array() ),
		);
	}

	/**
	 * Start local plugin quarantine for pull syncs.
	 *
	 * @param string $sync_id         Sync ID.
	 * @param array  $source_active   Intended regular active plugins.
	 * @param array  $source_sitewide Intended network-active plugins.
	 * @return array|WP_Error
	 */
	private function start_local_plugin_quarantine( $sync_id, $source_active, $source_sitewide ) {
		$current_active   = $this->sanitize_plugin_list( get_option( 'active_plugins', array() ) );
		$current_sitewide = $this->sanitize_sitewide_plugin_map( is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array() );
		$quarantine       = $this->build_quarantine_plugin_state( $this->get_self_plugin_basenames(), $current_active, $current_sitewide );

		update_option( 'active_plugins', $quarantine['active_plugins'] );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $quarantine['sitewide_plugins'] );
		}
		wp_cache_flush();

		$guard_result = $this->install_plugin_quarantine_guard( $sync_id, $quarantine['active_plugins'], $quarantine['sitewide_plugins'] );
		if ( is_wp_error( $guard_result ) ) {
			update_option( 'active_plugins', $current_active );
			if ( is_multisite() ) {
				update_site_option( 'active_sitewide_plugins', $current_sitewide );
			}
			wp_cache_flush();

			return $guard_result;
		}

		update_option(
			$this->plugin_quarantine_option_name( $sync_id ),
			array(
				'sync_id'                     => $sync_id,
				'created_at'                  => time(),
				'quarantined'                 => true,
				'target_active_plugins'       => $current_active,
				'target_sitewide_plugins'     => $current_sitewide,
				'quarantine_active_plugins'   => $quarantine['active_plugins'],
				'quarantine_sitewide_plugins' => $quarantine['sitewide_plugins'],
				'intended_active_plugins'     => $this->sanitize_plugin_list( $source_active ),
				'intended_sitewide_plugins'   => $this->sanitize_sitewide_plugin_map( $source_sitewide ),
			),
			false
		);

		return array( 'success' => true, 'quarantined' => true );
	}

	/**
	 * Finish local plugin quarantine for pull syncs.
	 *
	 * @param string $sync_id         Sync ID.
	 * @param array  $source_active   Intended regular active plugins.
	 * @param array  $source_sitewide Intended network-active plugins.
	 * @return array
	 */
	private function finish_local_plugin_quarantine( $sync_id, $source_active, $source_sitewide ) {
		$active   = $this->filter_existing_plugin_list( $source_active );
		$sitewide = $this->filter_existing_sitewide_plugin_map( $source_sitewide );
		$this->ensure_self_plugin_present( $active, $sitewide );

		update_option( 'active_plugins', $active );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $sitewide );
		}
		$this->disable_plugin_quarantine_guard_state();
		wp_cache_flush();

		$verify_error = $this->verify_local_plugin_bootstrap();
		if ( '' !== $verify_error ) {
			$this->restore_local_quarantine_active_state( $sync_id );
			return array(
				'released'    => false,
				'quarantined' => true,
				'error'       => $verify_error,
			);
		}

		$this->remove_plugin_quarantine_guard();

		return array(
			'released'  => true,
			'active'    => $active,
			'sitewide'  => $sitewide,
		);
	}

	/**
	 * Restore local plugin state before DB completion, or quarantine state after release failure.
	 *
	 * @param string $sync_id      Sync ID.
	 * @param bool   $force_target Restore original target state even after DB.
	 * @return void
	 */
	private function restore_local_plugin_quarantine( $sync_id, $force_target = false ) {
		$state = get_option( $this->plugin_quarantine_option_name( $sync_id ), array() );
		if ( ! is_array( $state ) ) {
			return;
		}

		if ( $force_target ) {
			$active   = isset( $state['target_active_plugins'] ) ? $this->sanitize_plugin_list( $state['target_active_plugins'] ) : array();
			$sitewide = isset( $state['target_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['target_sitewide_plugins'] ) : array();
		} else {
			$active   = isset( $state['target_active_plugins'] ) ? $this->sanitize_plugin_list( $state['target_active_plugins'] ) : array();
			$sitewide = isset( $state['target_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['target_sitewide_plugins'] ) : array();
		}

		update_option( 'active_plugins', $active );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $sitewide );
		}
		$this->remove_plugin_quarantine_guard();
		wp_cache_flush();
	}

	/**
	 * Restore the ASE-only local quarantine active state.
	 *
	 * @param string $sync_id Sync ID.
	 * @return void
	 */
	private function restore_local_quarantine_active_state( $sync_id ) {
		$state = get_option( $this->plugin_quarantine_option_name( $sync_id ), array() );
		if ( ! is_array( $state ) ) {
			return;
		}

		update_option( 'active_plugins', isset( $state['quarantine_active_plugins'] ) ? $this->sanitize_plugin_list( $state['quarantine_active_plugins'] ) : $this->get_self_plugin_basenames() );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', isset( $state['quarantine_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['quarantine_sitewide_plugins'] ) : array() );
		}
		$this->install_plugin_quarantine_guard(
			$sync_id,
			isset( $state['quarantine_active_plugins'] ) ? $this->sanitize_plugin_list( $state['quarantine_active_plugins'] ) : $this->get_self_plugin_basenames(),
			isset( $state['quarantine_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['quarantine_sitewide_plugins'] ) : array()
		);
		wp_cache_flush();
	}

	/**
	 * Build the local option name that stores plugin quarantine state.
	 *
	 * @param string $sync_id Sync ID.
	 * @return string
	 */
	private function plugin_quarantine_option_name( $sync_id ) {
		return 'asenha_sync_plugin_quarantine_' . sanitize_key( $sync_id );
	}

	/**
	 * Verify that quarantine will be enforced on the next bootstrap.
	 *
	 * @param string $sync_id Sync ID.
	 * @param string $direction Sync direction.
	 * @param string $rest_url Remote REST URL.
	 * @param string $secret_key Remote secret key.
	 * @param array  $start_result Quarantine start response.
	 * @return true|WP_Error
	 */
	private function verify_plugin_quarantine_enforced( $sync_id, $direction, $rest_url, $secret_key, $start_result ) {
		$expected_active   = isset( $start_result['active'] ) ? $this->sanitize_plugin_list( $start_result['active'] ) : $this->get_self_plugin_basenames();
		$expected_sitewide = isset( $start_result['sitewide'] ) ? $this->sanitize_sitewide_plugin_map( $start_result['sitewide'] ) : array();

		if ( 'push' === $direction ) {
			$status = $this->remote_request(
				'plugins/quarantine-status',
				array( 'sync_id' => $sync_id ),
				$rest_url,
				$secret_key,
				array( 'timeout' => 20 )
			);
			if ( is_wp_error( $status ) ) {
				return $this->normalize_plugin_quarantine_route_error( $status );
			}

			$effective_active   = isset( $status['effective_active_plugins'] ) ? $this->sanitize_plugin_list( $status['effective_active_plugins'] ) : array();
			$effective_sitewide = isset( $status['effective_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $status['effective_sitewide_plugins'] ) : array();
			$guard              = isset( $status['guard'] ) && is_array( $status['guard'] ) ? $status['guard'] : array();

			if ( empty( $guard['enabled'] ) || empty( $guard['file_exists'] ) ) {
				return new WP_Error(
					'plugin_quarantine_guard_not_active',
					__( 'The destination could not confirm that the plugin quarantine MU guard is active.', 'admin-site-enhancements' )
				);
			}
		} else {
			$effective_active   = $this->sanitize_plugin_list( get_option( 'active_plugins', array() ) );
			$effective_sitewide = $this->sanitize_sitewide_plugin_map( is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array() );
			$guard              = $this->get_plugin_quarantine_guard_status();

			if ( empty( $guard['enabled'] ) || empty( $guard['file_exists'] ) ) {
				return new WP_Error(
					'plugin_quarantine_guard_not_active',
					__( 'This site could not confirm that the plugin quarantine MU guard is active.', 'admin-site-enhancements' )
				);
			}
		}

		if ( ! $this->plugin_lists_match( $expected_active, $effective_active ) || ! $this->sitewide_plugin_maps_match( $expected_sitewide, $effective_sitewide ) ) {
			return new WP_Error(
				'plugin_quarantine_not_enforced',
				__( 'Plugin quarantine could not be verified before file transfer. The destination may still load non-ASE plugins during sync.', 'admin-site-enhancements' ),
				array(
					'expected_active'    => $expected_active,
					'effective_active'   => $effective_active,
					'expected_sitewide'  => $expected_sitewide,
					'effective_sitewide' => $effective_sitewide,
				)
			);
		}

		return true;
	}

	/**
	 * Compare plugin lists without order sensitivity.
	 *
	 * @param array $left First plugin list.
	 * @param array $right Second plugin list.
	 * @return bool
	 */
	private function plugin_lists_match( $left, $right ) {
		$left  = $this->sanitize_plugin_list( $left );
		$right = $this->sanitize_plugin_list( $right );
		sort( $left );
		sort( $right );

		return $left === $right;
	}

	/**
	 * Compare sitewide plugin maps by plugin basename.
	 *
	 * @param array $left First sitewide map.
	 * @param array $right Second sitewide map.
	 * @return bool
	 */
	private function sitewide_plugin_maps_match( $left, $right ) {
		$left_keys  = array_keys( $this->sanitize_sitewide_plugin_map( $left ) );
		$right_keys = array_keys( $this->sanitize_sitewide_plugin_map( $right ) );
		sort( $left_keys );
		sort( $right_keys );

		return $left_keys === $right_keys;
	}

	/**
	 * Install the temporary MU-plugin guard that enforces ASE-only loading.
	 *
	 * @param string $sync_id Sync ID.
	 * @param array  $active_plugins Quarantine active plugins.
	 * @param array  $sitewide_plugins Quarantine sitewide plugins.
	 * @return array|WP_Error
	 */
	private function install_plugin_quarantine_guard( $sync_id, $active_plugins, $sitewide_plugins ) {
		$active_plugins   = $this->sanitize_plugin_list( $active_plugins );
		$sitewide_plugins = $this->sanitize_sitewide_plugin_map( $sitewide_plugins );

		update_option(
			self::PLUGIN_QUARANTINE_GUARD_OPTION,
			array(
				'enabled'          => true,
				'sync_id'          => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $sync_id ),
				'active_plugins'   => $active_plugins,
				'sitewide_plugins' => $sitewide_plugins,
				'updated_at'       => time(),
			),
			false
		);
		$this->flush_plugin_quarantine_guard_cache();

		$wp_filesystem = $this->get_wp_filesystem();
		if ( is_wp_error( $wp_filesystem ) ) {
			return $wp_filesystem;
		}

		$mu_dir = trailingslashit( WP_CONTENT_DIR ) . 'mu-plugins';
		if ( ! $wp_filesystem->is_dir( $mu_dir ) && ! $wp_filesystem->mkdir( $mu_dir, defined( 'FS_CHMOD_DIR' ) ? FS_CHMOD_DIR : false ) ) {
			return new WP_Error(
				'plugin_quarantine_guard_install_failed',
				__( 'Could not create the mu-plugins directory needed for sync plugin quarantine.', 'admin-site-enhancements' )
			);
		}

		$guard_file = $this->plugin_quarantine_guard_file_path();
		if ( ! $wp_filesystem->put_contents( $guard_file, $this->plugin_quarantine_guard_contents(), defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : false ) ) {
			return new WP_Error(
				'plugin_quarantine_guard_install_failed',
				__( 'Could not write the temporary MU plugin needed for sync plugin quarantine.', 'admin-site-enhancements' )
			);
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $guard_file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		return array( 'installed' => true, 'file' => $guard_file );
	}

	/**
	 * Disable guard state without deleting the MU file.
	 *
	 * @return void
	 */
	private function disable_plugin_quarantine_guard_state() {
		delete_option( self::PLUGIN_QUARANTINE_GUARD_OPTION );
		$this->flush_plugin_quarantine_guard_cache();
	}

	/**
	 * Remove the temporary MU-plugin guard.
	 *
	 * @return void
	 */
	private function remove_plugin_quarantine_guard() {
		$this->disable_plugin_quarantine_guard_state();

		$wp_filesystem = $this->get_wp_filesystem();
		if ( is_wp_error( $wp_filesystem ) ) {
			return;
		}

		$guard_file = $this->plugin_quarantine_guard_file_path();
		if ( $wp_filesystem->exists( $guard_file ) ) {
			$wp_filesystem->delete( $guard_file, false, 'f' );
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $guard_file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Return the current guard status.
	 *
	 * @return array
	 */
	private function get_plugin_quarantine_guard_status() {
		$wp_filesystem = $this->get_wp_filesystem();
		$guard_file    = $this->plugin_quarantine_guard_file_path();
		$state         = get_option( self::PLUGIN_QUARANTINE_GUARD_OPTION, array() );

		return array(
			'enabled'     => is_array( $state ) && ! empty( $state['enabled'] ),
			'file_exists' => ! is_wp_error( $wp_filesystem ) && $wp_filesystem->exists( $guard_file ),
			'sync_id'     => is_array( $state ) && isset( $state['sync_id'] ) ? (string) $state['sync_id'] : '',
		);
	}

	/**
	 * Clear object-cache entries for the guard option.
	 *
	 * @return void
	 */
	private function flush_plugin_quarantine_guard_cache() {
		wp_cache_delete( self::PLUGIN_QUARANTINE_GUARD_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Initialize and return WP_Filesystem.
	 *
	 * @return WP_Filesystem_Base|WP_Error
	 */
	private function get_wp_filesystem() {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return new WP_Error(
				'filesystem_unavailable',
				__( 'WordPress filesystem access is not available.', 'admin-site-enhancements' )
			);
		}

		return $wp_filesystem;
	}

	/**
	 * Return the absolute path to the quarantine guard MU plugin.
	 *
	 * @return string
	 */
	private function plugin_quarantine_guard_file_path() {
		return trailingslashit( WP_CONTENT_DIR ) . 'mu-plugins/' . self::PLUGIN_QUARANTINE_GUARD_FILE;
	}

	/**
	 * Return the temporary MU-plugin source.
	 *
	 * @return string
	 */
	private function plugin_quarantine_guard_contents() {
		$loaded = ASENHA_Site_Backup_Helper::load_script_generator();
		if ( is_wp_error( $loaded ) ) {
			return '';
		}

		$script = ASENHA_Site_Backup_Script_Generator::generate_sync_plugin_quarantine_guard_script();
		return is_wp_error( $script ) ? '' : $script;
	}

	/**
	 * Sanitize a plugin basename.
	 *
	 * @param mixed $plugin_file Plugin basename.
	 * @return string
	 */
	private function sanitize_plugin_basename( $plugin_file ) {
		$plugin_file = str_replace( '\\', '/', (string) $plugin_file );
		$plugin_file = ltrim( $plugin_file, '/' );
		$plugin_file = preg_replace( '#/+#', '/', $plugin_file );
		$plugin_file = sanitize_text_field( $plugin_file );
		if ( '' === $plugin_file || false !== strpos( $plugin_file, '..' ) ) {
			return '';
		}
		if ( '.php' !== strtolower( substr( $plugin_file, -4 ) ) ) {
			return '';
		}
		return $plugin_file;
	}

	/**
	 * Sanitize a list of plugin basenames.
	 *
	 * @param mixed $plugins Raw plugin list.
	 * @return array
	 */
	private function sanitize_plugin_list( $plugins ) {
		$sanitized = array();
		foreach ( (array) $plugins as $plugin_file ) {
			$plugin_file = $this->sanitize_plugin_basename( $plugin_file );
			if ( '' !== $plugin_file ) {
				$sanitized[] = $plugin_file;
			}
		}
		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Sanitize network-active plugin map.
	 *
	 * @param mixed $plugins Raw plugin map or list.
	 * @return array
	 */
	private function sanitize_sitewide_plugin_map( $plugins ) {
		$sanitized = array();
		foreach ( (array) $plugins as $plugin_file => $activated_at ) {
			if ( is_int( $plugin_file ) ) {
				$plugin_file  = $activated_at;
				$activated_at = time();
			}
			$plugin_file = $this->sanitize_plugin_basename( $plugin_file );
			if ( '' === $plugin_file ) {
				continue;
			}
			$sanitized[ $plugin_file ] = is_numeric( $activated_at ) ? (int) $activated_at : time();
		}
		return $sanitized;
	}

	/**
	 * Return installed plugin basenames as a lookup table.
	 *
	 * @return array
	 */
	private function get_installed_plugin_lookup() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return array_fill_keys( array_map( 'strval', array_keys( (array) get_plugins() ) ), true );
	}

	/**
	 * Keep only plugin basenames that exist on disk.
	 *
	 * @param array $plugins Plugin basenames.
	 * @return array
	 */
	private function filter_existing_plugin_list( $plugins ) {
		$installed = $this->get_installed_plugin_lookup();
		return array_values(
			array_filter(
				$this->sanitize_plugin_list( $plugins ),
				function ( $plugin_file ) use ( $installed ) {
					return isset( $installed[ $plugin_file ] );
				}
			)
		);
	}

	/**
	 * Keep only network-active plugin basenames that exist on disk.
	 *
	 * @param array $plugins Network-active plugin map.
	 * @return array
	 */
	private function filter_existing_sitewide_plugin_map( $plugins ) {
		$installed = $this->get_installed_plugin_lookup();
		$filtered  = array();
		foreach ( $this->sanitize_sitewide_plugin_map( $plugins ) as $plugin_file => $activated_at ) {
			if ( isset( $installed[ $plugin_file ] ) ) {
				$filtered[ $plugin_file ] = $activated_at;
			}
		}
		return $filtered;
	}

	/**
	 * Resolve ASE plugin basename(s) that must stay active during quarantine.
	 *
	 * @return array
	 */
	private function get_self_plugin_basenames() {
		$self = array();
		if ( defined( 'ASENHA_PATH' ) ) {
			$self[] = plugin_basename( trailingslashit( ASENHA_PATH ) . 'admin-site-enhancements.php' );
		}
		foreach ( $this->sanitize_plugin_list( get_option( 'active_plugins', array() ) ) as $plugin_file ) {
			if ( false !== strpos( $plugin_file, 'admin-site-enhancements' ) ) {
				$self[] = $plugin_file;
			}
		}
		if ( is_multisite() ) {
			foreach ( array_keys( $this->sanitize_sitewide_plugin_map( get_site_option( 'active_sitewide_plugins', array() ) ) ) as $plugin_file ) {
				if ( false !== strpos( $plugin_file, 'admin-site-enhancements' ) ) {
					$self[] = $plugin_file;
				}
			}
		}
		return $this->filter_existing_plugin_list( $self );
	}

	/**
	 * Build ASE-only regular and network-active plugin lists.
	 *
	 * @param array $self_plugins     ASE plugin basenames.
	 * @param array $current_active   Current regular active plugins.
	 * @param array $current_sitewide Current network-active plugin map.
	 * @return array
	 */
	private function build_quarantine_plugin_state( $self_plugins, $current_active, $current_sitewide ) {
		$active   = array();
		$sitewide = array();
		foreach ( $this->sanitize_plugin_list( $self_plugins ) as $plugin_file ) {
			if ( isset( $current_sitewide[ $plugin_file ] ) ) {
				$sitewide[ $plugin_file ] = $current_sitewide[ $plugin_file ];
			} else {
				$active[] = $plugin_file;
			}
		}

		if ( empty( $active ) && empty( $sitewide ) ) {
			$active = $this->sanitize_plugin_list( $self_plugins );
		}

		return array(
			'active_plugins'   => array_values( array_unique( $active ) ),
			'sitewide_plugins' => $sitewide,
		);
	}

	/**
	 * Ensure ASE remains active after final release.
	 *
	 * @param array $active_plugins   Regular active plugins.
	 * @param array $sitewide_plugins Network-active plugin map.
	 * @return void
	 */
	private function ensure_self_plugin_present( &$active_plugins, &$sitewide_plugins ) {
		foreach ( $this->get_self_plugin_basenames() as $plugin_file ) {
			if ( in_array( $plugin_file, $active_plugins, true ) || isset( $sitewide_plugins[ $plugin_file ] ) ) {
				continue;
			}
			$active_plugins[] = $plugin_file;
			break;
		}
		$active_plugins = array_values( array_unique( $active_plugins ) );
	}

	/**
	 * Verify the current local active-plugin state can bootstrap a sync health request.
	 *
	 * @return string Empty on success, error message on failure.
	 */
	private function verify_local_plugin_bootstrap() {
		$settings = $this->get_settings();
		if ( empty( $settings['secret_key'] ) ) {
			return __( 'Could not verify plugin bootstrap because sync is not configured.', 'admin-site-enhancements' );
		}

		$payload   = array( 'probe' => 1 );
		$signature = $this->sign_payload( $payload, $settings['secret_key'] );
		$response  = wp_remote_post(
			rest_url( 'asenha/v1/sync/health' ),
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => ! $this->helper->is_localhost(),
				'headers'     => array(
					'Content-Type' => 'application/json',
					'X-ASE-Sync'   => '1',
					'X-ASE-Sig'    => $signature,
				),
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$body = wp_strip_all_tags( wp_remote_retrieve_body( $response ) );
			return sprintf(
				/* translators: 1: HTTP status code, 2: response body preview */
				__( 'The source plugin set caused a bootstrap failure during verification (HTTP %1$d): %2$s', 'admin-site-enhancements' ),
				$code,
				substr( $body, 0, 160 )
			);
		}

		return '';
	}

	/**
	 * Check if a sync is cancelled (for long-running operations to check)
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return bool True if cancelled.
	 */
	public function is_cancelled( $sync_id ) {
		$state = $this->get_sync_state( $sync_id );
		return ( is_array( $state ) && isset( $state['status'] ) && 'cancelled' === $state['status'] );
	}

	/**
	 * Determine whether a sync's progress is stale and respawn its worker.
	 *
	 * Called both from the watchdog cron tick and as a piggyback on every
	 * frontend progress poll. The piggyback path is what gives users
	 * sub-minute recovery when the UI is open; the cron path picks up
	 * stalled syncs whose UI tab has been closed.
	 *
	 * Respawns are capped so a truly broken sync (e.g., unreachable remote)
	 * eventually resolves to `failed` instead of looping forever.
	 *
	 * @param string     $sync_id  Unique sync session ID.
	 * @param array|null $progress Pre-loaded progress payload (avoids a re-read on the hot path).
	 * @return bool True when a respawn was triggered.
	 */
	public function maybe_respawn_stalled_sync( $sync_id, $progress = null ) {
		if ( empty( $sync_id ) ) {
			return false;
		}

		// Cursor existence is the canonical "sync is mid-flight" signal.
		// If there's no cursor the sync is either not started yet or
		// already cleaned up - either way, nothing to respawn.
		$cursor = $this->get_sync_cursor( $sync_id );
		if ( empty( $cursor ) ) {
			return false;
		}

		if ( null === $progress ) {
			$progress = $this->read_public_progress( $sync_id );
		}

		// Don't respawn syncs that have already reached a terminal state.
		if ( is_array( $progress ) && isset( $progress['status'] ) ) {
			$status = sanitize_key( (string) $progress['status'] );
			if ( in_array( $status, array( 'completed', 'completed_with_errors', 'failed', 'cancelled' ), true ) ) {
				return false;
			}
		}

		// A live worker is already grinding through chunks; don't pile on.
		if ( $this->is_worker_lock_held( $sync_id ) ) {
			return false;
		}

		// Decide staleness from whichever timestamp is newest. Cursor's
		// `last_heartbeat_at` is updated on every chunk; progress JSON
		// `timestamp` is updated on every UI write. The former is more
		// reliable for tight-loop chunking; the latter is more reliable
		// for phases that don't write cursor deltas.
		$now             = time();
		$cursor_heartbeat = isset( $cursor['last_heartbeat_at'] ) ? (int) $cursor['last_heartbeat_at'] : 0;
		$progress_ts      = ( is_array( $progress ) && isset( $progress['timestamp'] ) ) ? (int) $progress['timestamp'] : 0;
		$last_activity   = max( $cursor_heartbeat, $progress_ts );

		if ( $last_activity > 0 && ( $now - $last_activity ) < $this->stall_threshold_seconds() ) {
			return false;
		}

		$respawn_count = $this->get_watchdog_respawn_count( $sync_id );
		if ( $respawn_count >= self::SYNC_MAX_WATCHDOG_RESPAWNS ) {
			// Mark the sync as failed; the next progress poll will see
			// the terminal status and trigger cleanup.
			$failed_payload = array(
				'status'   => 'failed',
				'progress' => isset( $progress['progress'] ) ? $progress['progress'] : 0,
				'message'  => sprintf(
					/* translators: %d: number of respawn attempts */
					__( 'Sync watchdog gave up after %d respawn attempts. The remote site or PHP process may be unrecoverable. Check the sync logs for details.', 'admin-site-enhancements' ),
					$respawn_count
				),
			);
			$this->save_sync_state( $sync_id, $failed_payload );
			$this->write_public_progress( $sync_id, $failed_payload );
			$this->logger->log( 'sync', 'error', __( 'Sync watchdog respawn cap exceeded', 'admin-site-enhancements' ), array(
				'sync_id'        => $sync_id,
				'respawn_count'  => $respawn_count,
				'last_activity'  => $last_activity,
			) );
			return false;
		}

		$this->get_watchdog_respawn_count( $sync_id, true );
		$this->logger->log( 'sync', 'warning', __( 'Sync watchdog respawning stalled worker', 'admin-site-enhancements' ), array(
			'sync_id'        => $sync_id,
			'respawn_count'  => $respawn_count + 1,
			'idle_seconds'   => $now - $last_activity,
			'phase'          => isset( $cursor['phase'] ) ? $cursor['phase'] : 'unknown',
		) );
		$this->spawn_next_worker( $sync_id );
		return true;
	}

	/**
	 * WP-Cron hook handler: walk every active sync cursor and respawn any
	 * whose progress timestamp is older than the stall threshold.
	 *
	 * Registered via `wp_schedule_event` against the
	 * `asenha_sync_watchdog` hook on a 1-minute schedule.
	 *
	 * @return void
	 */
	public function watchdog_tick() {
		global $wpdb;

		// Walk all active sync cursors. We use a direct query here because
		// `wp_load_alloptions()` only returns autoloaded options, and we
		// deliberately store cursors with autoload=no.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 100", $wpdb->esc_like( 'asenha_sync_cursor_' ) . '%' ) );
		if ( empty( $rows ) ) {
			// No active syncs - unschedule the cron event so we don't
			// keep ticking forever on an idle site.
			$next = wp_next_scheduled( 'asenha_sync_watchdog' );
			if ( $next ) {
				wp_unschedule_event( $next, 'asenha_sync_watchdog' );
			}
			return;
		}

		foreach ( $rows as $row ) {
			$option_name = isset( $row->option_name ) ? (string) $row->option_name : '';
			if ( '' === $option_name ) {
				continue;
			}
			$sync_id = substr( $option_name, strlen( 'asenha_sync_cursor_' ) );
			if ( empty( $sync_id ) ) {
				continue;
			}
			$this->maybe_respawn_stalled_sync( $sync_id );
		}
	}

	/**
	 * Ensure the watchdog cron is registered. Called from `ajax_sync_start`.
	 *
	 * Idempotent - safe to call once per sync start without leaking events.
	 *
	 * @return void
	 */
	public function ensure_watchdog_scheduled() {
		if ( ! wp_next_scheduled( 'asenha_sync_watchdog' ) ) {
			wp_schedule_event( time() + 60, 'asenha_sync_minutely', 'asenha_sync_watchdog' );
		}
	}

	/**
	 * Bounded, resumable orchestrator.
	 *
	 * This is the entrypoint a bounded worker (ajax_sync_process_async)
	 * calls instead of `execute_push` / `execute_pull`. It:
	 *
	 *   - Loads (or initializes) the cursor for $sync_id.
	 *   - Walks the pipeline by phase (`preparing` -> `database` -> `files`
	 *     -> `complete`), only resuming work that has not yet been done.
	 *   - Wraps the progress callback so every `cursor_delta` emitted by a
	 *     phase handler is persisted to the option store immediately, so a
	 *     successor worker can pick up exactly where this one left off if
	 *     this worker's PHP process gets killed mid-chunk.
	 *   - Returns `array('done' => false, 'yield' => true)` when the worker
	 *     budget is exhausted (caller spawns a successor) or
	 *     `array('done' => true, 'result' => ...)` when the pipeline reaches
	 *     a terminal status (caller calls `cleanup_on_terminal()`).
	 *
	 * @param string   $sync_id      Unique sync session ID.
	 * @param array    $params       Sync params (direction, remote_info, options) - exactly the
	 *                               payload `ajax_sync_start` writes into the params transient.
	 * @param callable $should_yield `function(): bool` - returns true when the bounded worker has
	 *                               exhausted its wall-clock or chunk budget and must yield.
	 * @return array
	 */
	public function execute_resumable( $sync_id, $params, $should_yield ) {
		$direction = isset( $params['direction'] ) ? (string) $params['direction'] : 'pull';
		$cursor    = $this->get_sync_cursor( $sync_id );

		// Rehydrate per-component byte costs so every worker (fresh or
		// respawned) feeds the overall-progress aggregator with the same
		// weights that the preparing phase originally computed.
		$this->apply_cursor_weights( $cursor );

		if ( empty( $cursor ) ) {
			$cursor = array(
				'direction'         => $direction,
				'phase'             => 'preparing',
				'started_at'        => time(),
				'last_heartbeat_at' => time(),
				'db'                => array(),
				'files'             => array(),
				'result'            => array(
					'sync_id'           => $sync_id,
					'direction'         => $direction,
					'db_synced'         => false,
					'files_synced'      => false,
					'tables_count'      => 0,
					'rows_count'        => 0,
					'files_count'       => 0,
					'bytes_transferred' => 0,
					'scopes'            => array(),
					'errors'            => array(),
				),
			);
			$this->save_sync_cursor( $sync_id, $cursor );
		}

		$phase = isset( $cursor['phase'] ) ? (string) $cursor['phase'] : 'preparing';

		// Backward-compat: cursors persisted by builds prior to the
		// files_code / files_media split carry `phase = 'files'`. Treat
		// those as the new `files_code` phase so an in-flight sync can
		// resume cleanly without losing its cursor state.
		if ( 'files' === $phase ) {
			$phase           = 'files_code';
			$cursor['phase'] = 'files_code';
			$this->save_sync_cursor( $sync_id, $cursor );
		}

		// Phase: preparing (resolve scoped media + scoped terms).
		if ( 'preparing' === $phase ) {
			$prepared = $this->execute_phase_preparing( $sync_id, $params, $cursor );
			if ( is_wp_error( $prepared ) ) {
				return $this->finalize_sync_result( $sync_id, $cursor, $prepared );
			}
			$cursor = $prepared;
			$cursor['phase'] = 'files_code';
			$this->save_sync_cursor( $sync_id, $cursor );

			// preparing just wrote $cursor['weights']; refresh the in-memory
			// copy so this worker's remaining phases (files_code / database /
			// files_media) use the weighted aggregator immediately rather
			// than waiting for a respawn to pick them up.
			$this->apply_cursor_weights( $cursor );

			if ( call_user_func( $should_yield ) ) {
				return array( 'done' => false, 'yield' => true );
			}
			$phase = 'files_code';
		}

		// Phase: files_code (resumable between batches).
		//
		// Ordering note: code files (themes / plugins / other_wp_content)
		// run before database so the destination's code is coherent with
		// the source code before we overwrite the DB at the final commit
		// point. If this phase fails mid-flight (e.g. a bootstrap fatal
		// from a partially-written plugin), the remote DB is still intact
		// - a far more recoverable failure mode than replacing the DB
		// first and leaving the filesystem in a mixed state.
		if ( 'files_code' === $phase ) {
			$files_outcome = $this->execute_phase_files_code( $sync_id, $params, $cursor, $should_yield );
			if ( is_array( $files_outcome ) && ! empty( $files_outcome['yield'] ) ) {
				return array( 'done' => false, 'yield' => true );
			}
			if ( is_wp_error( $files_outcome ) ) {
				return $this->finalize_sync_result( $sync_id, $cursor, $files_outcome );
			}
			$cursor = $files_outcome;
			$cursor['phase'] = 'database';
			$this->save_sync_cursor( $sync_id, $cursor );

			if ( call_user_func( $should_yield ) ) {
				return array( 'done' => false, 'yield' => true );
			}
			$phase = 'database';
		}

		// Phase: database (resumable per chunk). Runs after the code
		// files have landed and before the media files so attachment
		// records inserted by the DB phase are in place when the media
		// phase calls apply_media_attachment_records().
		if ( 'database' === $phase ) {
			$db_outcome = $this->execute_phase_database( $sync_id, $params, $cursor, $should_yield );
			if ( is_array( $db_outcome ) && ! empty( $db_outcome['yield'] ) ) {
				return array( 'done' => false, 'yield' => true );
			}
			if ( is_wp_error( $db_outcome ) ) {
				return $this->finalize_sync_result( $sync_id, $cursor, $db_outcome );
			}
			$cursor = $db_outcome;
			$cursor['phase'] = 'files_media';
			$this->save_sync_cursor( $sync_id, $cursor );

			if ( call_user_func( $should_yield ) ) {
				return array( 'done' => false, 'yield' => true );
			}
			$phase = 'files_media';
		}

		// Phase: files_media (resumable between batches). Runs last so
		// apply_media_attachment_records() path lookups resolve against
		// the post-DB-sync wp_posts, preventing duplicate attachment
		// rows when scoped sync would otherwise update a stale pre-sync
		// attachment that the DB phase then re-inserts from source.
		if ( 'files_media' === $phase ) {
			$media_outcome = $this->execute_phase_files_media( $sync_id, $params, $cursor, $should_yield );
			if ( is_array( $media_outcome ) && ! empty( $media_outcome['yield'] ) ) {
				return array( 'done' => false, 'yield' => true );
			}
			if ( is_wp_error( $media_outcome ) ) {
				return $this->finalize_sync_result( $sync_id, $cursor, $media_outcome );
			}
			$cursor = $media_outcome;
			$cursor['phase'] = 'complete';
			$this->save_sync_cursor( $sync_id, $cursor );
			$phase = 'complete';
		}

		// Phase: complete.
		return $this->finalize_sync_result( $sync_id, $cursor, isset( $cursor['result'] ) ? $cursor['result'] : array() );
	}

	/**
	 * Phase handler: preparing. Resolves scoped attachment + term sets.
	 *
	 * This runs at most once per sync because the resolved IDs are
	 * persisted into the cursor so a subsequent worker won't re-compute
	 * potentially expensive resolver queries.
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @param array  $params  Sync params.
	 * @param array  $cursor  Current cursor.
	 * @return array|WP_Error Updated cursor or error.
	 */
	private function execute_phase_preparing( $sync_id, $params, $cursor ) {
		$direction   = isset( $params['direction'] ) ? (string) $params['direction'] : 'pull';
		$remote_info = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
		$options     = isset( $params['options'] ) ? (array) $params['options'] : array();
		$rest_url    = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
		$secret_key  = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';
		$site_info   = isset( $remote_info['site_info'] ) ? (array) $remote_info['site_info'] : array();

		// Push: tighten the file batch ceiling for the remote's post_max_size.
		if ( 'push' === $direction ) {
			$remote_post_max_size = isset( $site_info['post_max_size'] ) ? absint( $site_info['post_max_size'] ) : 0;
			if ( $remote_post_max_size > 0 ) {
				$this->sync_files->set_max_batch_size( max( 262144, (int) floor( $remote_post_max_size * 0.75 ) ) );
			}
		}

		$components = $this->initialize_sync_components( $options );

		// Mirror the publishable "Preparing..." progress writes from
		// execute_push / execute_pull so the UI sees responsive updates.
		$this->write_public_progress(
			$sync_id,
			$this->build_sync_progress_payload(
				'running',
				'preparing',
				__( 'Preparing sync...', 'admin-site-enhancements' ),
				$direction,
				$components
			)
		);

		$scoped_attachment_ids   = array();
		$scoped_media_paths      = array();
		$scoped_term_taxonomy_ids = array();
		$scoped_term_ids          = array();
		$preparing_errors         = array();
		$posts_scope_cached       = false;
		$posts_scope_for_progress = isset( $options['posts_scope'] ) && is_array( $options['posts_scope'] ) ? $options['posts_scope'] : array();
		$is_guided_posts          = ! empty( $options['posts_mode'] );
		$posts_provider_scope     = isset( $options['posts_provider_scope'] ) && is_array( $options['posts_provider_scope'] ) ? $options['posts_provider_scope'] : array();

		// Guided Posts starts with a full source graph captured by the start
		// request. Reuse that snapshot so a resumed worker cannot discover a
		// different set after source content changes between requests.
		if ( ! empty( $options['posts_mode'] ) && ! empty( $options['posts_scope_key'] ) ) {
			$cached_posts_scope = get_transient( sanitize_key( (string) $options['posts_scope_key'] ) );
			if ( is_array( $cached_posts_scope ) ) {
				$posts_scope_cached       = true;
				$posts_scope_for_progress = $cached_posts_scope;
				$posts_provider_scope     = isset( $cached_posts_scope['provider_scope'] ) && is_array( $cached_posts_scope['provider_scope'] ) ? $cached_posts_scope['provider_scope'] : $posts_provider_scope;
				$cached_media_scope       = isset( $cached_posts_scope['media_scope'] ) && is_array( $cached_posts_scope['media_scope'] ) ? $cached_posts_scope['media_scope'] : array();
				$cached_term_scope        = isset( $cached_posts_scope['term_scope'] ) && is_array( $cached_posts_scope['term_scope'] ) ? $cached_posts_scope['term_scope'] : array();
				$scoped_attachment_ids    = isset( $cached_media_scope['attachment_ids'] ) ? array_values( array_map( 'intval', (array) $cached_media_scope['attachment_ids'] ) ) : array();
				$scoped_media_paths       = isset( $cached_media_scope['relative_paths'] ) ? array_values( array_map( 'strval', (array) $cached_media_scope['relative_paths'] ) ) : array();
				$scoped_term_taxonomy_ids = isset( $cached_term_scope['term_taxonomy_ids'] ) ? array_values( array_map( 'intval', (array) $cached_term_scope['term_taxonomy_ids'] ) ) : array();
				$scoped_term_ids          = isset( $cached_term_scope['term_ids'] ) ? array_values( array_map( 'intval', (array) $cached_term_scope['term_ids'] ) ) : array();
			}
		}
		if ( $is_guided_posts && ! $posts_scope_cached ) {
			$preparing_errors[] = __( 'The guided Posts dependency snapshot is unavailable. Start the sync again so the source scope can be resolved safely.', 'admin-site-enhancements' );
		}

		$media_mode = isset( $options['file_filters']['media']['mode'] ) ? (string) $options['file_filters']['media']['mode'] : 'all';
		if ( 'used_by_posts' === $media_mode && $is_guided_posts && ! $posts_scope_cached ) {
			$this->write_public_progress(
				$sync_id,
				$this->build_sync_progress_payload(
					'running',
					'preparing',
					__( 'Resolving attachments in use...', 'admin-site-enhancements' ),
					$direction,
					$components
				)
			);

			$scoped = $this->resolve_scoped_media_for_sync( $direction, $rest_url, $secret_key, $options );
			if ( is_wp_error( $scoped ) ) {
				$preparing_errors[] = $scoped->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Scoped media resolution failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $scoped->get_error_message(),
				) );
			} else {
				$scoped_attachment_ids = isset( $scoped['attachment_ids'] ) ? (array) $scoped['attachment_ids'] : array();
				$scoped_media_paths    = isset( $scoped['relative_paths'] ) ? (array) $scoped['relative_paths'] : array();
			}
		}

		$taxonomies_enabled = ! empty( $options['posts_mode'] ) && ! empty( $options['taxonomies_filter']['enabled'] );
		if ( $taxonomies_enabled && $is_guided_posts && ! $posts_scope_cached ) {
			$this->write_public_progress(
				$sync_id,
				$this->build_sync_progress_payload(
					'running',
					'preparing',
					__( 'Resolving taxonomy terms in use...', 'admin-site-enhancements' ),
					$direction,
					$components
				)
			);

			$scoped_terms = $this->resolve_scoped_terms_for_sync( $direction, $rest_url, $secret_key, $options );
			if ( is_wp_error( $scoped_terms ) ) {
				$preparing_errors[] = $scoped_terms->get_error_message();
				$this->logger->log( 'sync', 'error', __( 'Scoped taxonomy term resolution failed', 'admin-site-enhancements' ), array(
					'sync_id' => $sync_id,
					'error'   => $scoped_terms->get_error_message(),
				) );
			} else {
				$scoped_term_taxonomy_ids = isset( $scoped_terms['term_taxonomy_ids'] ) ? (array) $scoped_terms['term_taxonomy_ids'] : array();
				$scoped_term_ids          = isset( $scoped_terms['term_ids'] ) ? (array) $scoped_terms['term_ids'] : array();
				$term_image_ids           = isset( $scoped_terms['term_image_attachment_ids'] ) ? (array) $scoped_terms['term_image_attachment_ids'] : array();

				if ( ! empty( $term_image_ids ) && 'used_by_posts' === $media_mode ) {
					$merged                  = $this->merge_term_images_into_scoped_media( $direction, $scoped_attachment_ids, $scoped_media_paths, $term_image_ids );
					$scoped_attachment_ids   = isset( $merged['attachment_ids'] ) ? (array) $merged['attachment_ids'] : $scoped_attachment_ids;
					$scoped_media_paths      = isset( $merged['relative_paths'] ) ? (array) $merged['relative_paths'] : $scoped_media_paths;
				}
			}
		}

		// Stash the resolved scopes on the cursor so the database and files
		// phases (which may run in subsequent worker invocations) consume
		// the same set of IDs without rerunning the resolver.
		//
		// We also persist a snapshot of the caller-supplied $options so
		// finalize_sync_result() can rebuild the components array with
		// correct `active` flags when the sync reaches a terminal state.
		// Without this snapshot the final UI payload loses every
		// component's active flag, which collapses the progress bar to 0%
		// and hides the per-component summary lines.
		$cursor['preparing'] = array(
			'scoped_attachment_ids'    => $scoped_attachment_ids,
			'scoped_media_paths'       => $scoped_media_paths,
			'scoped_term_taxonomy_ids' => $scoped_term_taxonomy_ids,
			'scoped_term_ids'          => $scoped_term_ids,
			'media_mode'               => $media_mode,
			'provider_scope'           => $posts_provider_scope,
			'options_snapshot'         => $options,
		);

		if ( ! empty( $options['posts_mode'] ) ) {
			$components = $this->initialize_sync_components( $options );
			$components = $this->seed_components_from_public_progress( $components, $sync_id );
			$components = $this->apply_posts_scope_component( $components, $posts_scope_for_progress, empty( $preparing_errors ) );
			$this->write_public_progress(
				$sync_id,
				$this->build_sync_progress_payload(
					'running',
					'preparing',
					__( 'Guided Posts scope resolved.', 'admin-site-enhancements' ),
					$direction,
					$components
				)
			);
		}

		if ( ! empty( $preparing_errors ) && $is_guided_posts ) {
			$cursor['result']['errors'] = isset( $cursor['result']['errors'] ) ? array_merge( (array) $cursor['result']['errors'], $preparing_errors ) : $preparing_errors;
			return new WP_Error( 'sync_preparation_failed', implode( ' ', $preparing_errors ) );
		}

		// Enumerate per-component byte costs so the overall progress bar can
		// weight each phase by its share of the total workload. All phases
		// are normalized in bytes:
		//   - database: SUM(Data_length) from SHOW TABLE STATUS for selected
		//     BASE TABLEs (via sync_db->get_tables_with_info() on push, or
		//     the remote db/tables endpoint on pull, which mirrors the same
		//     shape).
		//   - files (media / themes / plugins / other_wp_content): per-scope
		//     total_size from sync_files->generate_manifest(). We call it
		//     once per active scope and discard the files array to avoid
		//     holding the full manifest in memory.
		// Persisted into $cursor['weights'] so successor workers don't
		// re-enumerate and so the aggregator can restore the weights on
		// any respawn.
		$cursor['weights'] = $this->compute_sync_cost_weights( $direction, $rest_url, $secret_key, $options, $scoped_media_paths );

		if ( ! empty( $preparing_errors ) ) {
			$cursor['result']['errors'] = isset( $cursor['result']['errors'] ) ? array_merge( (array) $cursor['result']['errors'], $preparing_errors ) : $preparing_errors;
		}

		return $cursor;
	}

	/**
	 * Compute per-component byte costs for the overall progress aggregator.
	 *
	 * All costs are normalized in bytes so a single weighted formula can
	 * drive the overall bar across DB, media, themes, plugins, and other
	 * wp-content. Any component whose cost cannot be determined lands at
	 * zero and is excluded from the weighted sum; the aggregator falls
	 * back to the equal-weight mean if fewer than all active components
	 * have known costs.
	 *
	 * @param string $direction          'push' or 'pull'.
	 * @param string $rest_url           Remote REST URL (used on pull).
	 * @param string $secret_key         Remote secret key (used on pull).
	 * @param array  $options            Sync options.
	 * @param array  $scoped_media_paths Uploads-relative paths when media
	 *                                   filter mode is used_by_posts.
	 * @return array
	 */
	private function compute_sync_cost_weights( $direction, $rest_url, $secret_key, $options, $scoped_media_paths ) {
		$weights = array(
			'database'         => array( 'bytes' => 0, 'rows' => 0 ),
			'media'            => array( 'bytes' => 0, 'files' => 0 ),
			'themes'           => array( 'bytes' => 0, 'files' => 0 ),
			'plugins'          => array( 'bytes' => 0, 'files' => 0 ),
			'other_wp_content' => array( 'bytes' => 0, 'files' => 0 ),
			'total_bytes'      => 0,
		);

		if ( ! empty( $options['sync_database'] ) ) {
			$tables = array();
			if ( 'pull' === $direction ) {
				// The remote db/tables endpoint returns the same shape as
				// get_tables_with_info() locally, so sizing the pull by
				// remote byte/row counts is a drop-in mirror of the push path.
				$resp = $this->remote_request( 'db/tables', array( 'action' => 'list_tables' ), $rest_url, $secret_key );
				if ( ! is_wp_error( $resp ) && isset( $resp['tables'] ) && is_array( $resp['tables'] ) ) {
					$tables = $resp['tables'];
				}
			} else {
				$tables = $this->sync_db->get_tables_with_info();
			}

			$selected_tables = isset( $options['selected_tables'] ) ? (array) $options['selected_tables'] : array();

			foreach ( $tables as $t ) {
				if ( ! is_array( $t ) ) {
					continue;
				}
				$table_type = isset( $t['type'] ) ? (string) $t['type'] : '';
				if ( 'BASE TABLE' !== $table_type ) {
					continue;
				}
				$table_name  = isset( $t['name'] ) ? (string) $t['name'] : '';
				$table_short = isset( $t['short_name'] ) ? (string) $t['short_name'] : '';
				if ( ! empty( $selected_tables )
					&& ! in_array( $table_name, $selected_tables, true )
					&& ! in_array( $table_short, $selected_tables, true ) ) {
					continue;
				}
				$weights['database']['bytes'] += isset( $t['data_size'] ) ? (int) $t['data_size'] : 0;
				$weights['database']['rows']  += isset( $t['row_count'] ) ? (int) $t['row_count'] : 0;
			}
		}

		// Build the file-filters argument once, mirroring how push_files()
		// and pull_files() derive it from $options so the manifest scan
		// respects the same exclusions / selected sets the phase itself
		// will later apply.
		$file_filters = isset( $options['file_filters'] ) ? (array) $options['file_filters'] : array();
		if ( isset( $options['file_filters']['media']['mode'] )
			&& 'used_by_posts' === $options['file_filters']['media']['mode']
			&& ! empty( $options['posts_mode'] )
			&& ! empty( $scoped_media_paths ) ) {
			if ( ! isset( $file_filters['media'] ) || ! is_array( $file_filters['media'] ) ) {
				$file_filters['media'] = array();
			}
			$file_filters['media']['paths'] = (array) $scoped_media_paths;
		}

		foreach ( array( 'media', 'themes', 'plugins', 'other_wp_content' ) as $scope ) {
			if ( empty( $options[ 'sync_' . $scope ] ) ) {
				continue;
			}
			$manifest = $this->sync_files->generate_manifest( array( $scope ), $file_filters );
			if ( is_array( $manifest ) ) {
				$weights[ $scope ]['bytes'] = isset( $manifest['total_size'] ) ? (int) $manifest['total_size'] : 0;
				$weights[ $scope ]['files'] = isset( $manifest['file_count'] ) ? (int) $manifest['file_count'] : 0;
				// Discard the per-file array explicitly so PHP can release
				// the memory before the next scope is scanned.
				unset( $manifest );
			}
		}

		$weights['total_bytes'] = (int) $weights['database']['bytes']
			+ (int) $weights['media']['bytes']
			+ (int) $weights['themes']['bytes']
			+ (int) $weights['plugins']['bytes']
			+ (int) $weights['other_wp_content']['bytes'];

		return $weights;
	}

	/**
	 * Drop attachment from a guided Posts scope when no attachment IDs were resolved.
	 *
	 * An empty ID list otherwise means the attachment branch is not limited, so
	 * every destination attachment would be deleted. Site-components sync is
	 * unchanged: an explicitly selected attachment post type still syncs the
	 * whole media library.
	 *
	 * @param array $options               Sync options.
	 * @param array $selected_post_types   Selected post type slugs.
	 * @param array $scoped_attachment_ids Resolved attachment IDs.
	 * @return array Selected post type slugs, without attachment when the guided scope is empty.
	 */
	private function omit_unscoped_attachments_from_post_types( $options, $selected_post_types, $scoped_attachment_ids ) {
		$options             = is_array( $options ) ? $options : array();
		$selected_post_types = array_values( (array) $selected_post_types );
		$media_mode          = isset( $options['file_filters']['media']['mode'] ) ? (string) $options['file_filters']['media']['mode'] : 'all';
		$positive_ids        = array_filter(
			array_map( 'intval', (array) $scoped_attachment_ids ),
			static function( $id ) {
				return $id > 0;
			}
		);

		if ( empty( $options['posts_mode'] ) || 'used_by_posts' !== $media_mode || ! empty( $positive_ids ) ) {
			return $selected_post_types;
		}

		return array_values(
			array_filter(
				$selected_post_types,
				static function( $post_type ) {
					return 'attachment' !== sanitize_key( (string) $post_type );
				}
			)
		);
	}

	/**
	 * Phase handler: database. Calls push_database / pull_database with the
	 * cursor + should_yield wired in.
	 *
	 * @param string   $sync_id      Unique sync session ID.
	 * @param array    $params       Sync params.
	 * @param array    $cursor       Current cursor.
	 * @param callable $should_yield Yield check.
	 * @return array|WP_Error Updated cursor, yield sentinel, or error.
	 */
	private function execute_phase_database( $sync_id, $params, $cursor, $should_yield ) {
		$direction   = isset( $params['direction'] ) ? (string) $params['direction'] : 'pull';
		$options     = isset( $params['options'] ) ? (array) $params['options'] : array();
		$remote_info = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
		$rest_url    = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
		$secret_key  = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';
		$site_info   = isset( $remote_info['site_info'] ) ? (array) $remote_info['site_info'] : array();

		// Defense-in-depth: ensure $this->sync_weights reflects the current
		// cursor even on paths that call this method without going through
		// execute_resumable() first.
		$this->apply_cursor_weights( $cursor );

		$sync_db = ! empty( $options['sync_database'] );
		if ( ! $sync_db ) {
			// Database phase disabled - nothing to do.
			return $cursor;
		}

		// Inject remote site info so the DB layer can right-size each chunk
		// against the remote's `post_max_size` and avoid 413 / proxy rejects.
		$this->sync_db->set_remote_site_info( $site_info );

		$preparing               = isset( $cursor['preparing'] ) ? (array) $cursor['preparing'] : array();
		$scoped_attachment_ids   = isset( $preparing['scoped_attachment_ids'] ) ? (array) $preparing['scoped_attachment_ids'] : array();
		$scoped_term_taxonomy_ids = isset( $preparing['scoped_term_taxonomy_ids'] ) ? (array) $preparing['scoped_term_taxonomy_ids'] : array();
		$scoped_term_ids          = isset( $preparing['scoped_term_ids'] ) ? (array) $preparing['scoped_term_ids'] : array();
		$provider_scope           = isset( $preparing['provider_scope'] ) && is_array( $preparing['provider_scope'] ) ? $preparing['provider_scope'] : array();

		$local_info = array(
			'site_url'   => get_site_url(),
			'home_url'   => get_home_url(),
			'abspath'    => ABSPATH,
			'wp_content' => WP_CONTENT_DIR,
			'upload_dir' => wp_get_upload_dir()['basedir'],
		);

		// Push and pull use mirrored search/replace direction.
		$replace_pairs = ( 'push' === $direction )
			? $this->get_auto_replace_pairs( $site_info, $local_info )
			: $this->get_auto_replace_pairs( $local_info, $site_info );

		if ( ! empty( $options['custom_pairs'] ) && is_array( $options['custom_pairs'] ) ) {
			$replace_pairs = array_merge( $replace_pairs, $options['custom_pairs'] );
		}

		$preserve_options = isset( $options['preserve_options'] ) ? (array) $options['preserve_options'] : array( ASENHA_SLUG_U, ASENHA_SLUG_U . '_extra', self::SETTINGS_OPTION );
		$ase_extra_option = ASENHA_SLUG_U . '_extra';
		if ( in_array( ASENHA_SLUG_U, $preserve_options, true ) || in_array( $ase_extra_option, $preserve_options, true ) ) {
			if ( ! in_array( ASENHA_SLUG_U, $preserve_options, true ) ) {
				$preserve_options[] = ASENHA_SLUG_U;
			}
			if ( ! in_array( $ase_extra_option, $preserve_options, true ) ) {
				$preserve_options[] = $ase_extra_option;
			}
		}
		foreach ( array( self::SETTINGS_OPTION, 'siteurl', 'home' ) as $required_option ) {
			if ( ! in_array( $required_option, $preserve_options, true ) ) {
				$preserve_options[] = $required_option;
			}
		}
		if ( ! empty( $cursor['plugin_quarantine']['active'] ) ) {
			foreach ( array( 'active_plugins', self::PLUGIN_QUARANTINE_GUARD_OPTION, $this->plugin_quarantine_option_name( $sync_id ) ) as $quarantine_option ) {
				if ( ! in_array( $quarantine_option, $preserve_options, true ) ) {
					$preserve_options[] = $quarantine_option;
				}
			}
		}

		$asenha_cpt_defs_scope = array(
			'mode'           => isset( $options['asenha_cpt_definitions_filter']['mode'] ) ? (string) $options['asenha_cpt_definitions_filter']['mode'] : 'all',
			'selected_slugs' => isset( $options['asenha_cpt_definitions_filter']['selected'] ) ? (array) $options['asenha_cpt_definitions_filter']['selected'] : array(),
		);
		$asenha_ctax_defs_scope = array(
			'mode'           => isset( $options['asenha_ctax_definitions_filter']['mode'] ) ? (string) $options['asenha_ctax_definitions_filter']['mode'] : 'all',
			'selected_slugs' => isset( $options['asenha_ctax_definitions_filter']['selected'] ) ? (array) $options['asenha_ctax_definitions_filter']['selected'] : array(),
		);
		$asenha_cfgroup_defs_scope = array(
			'mode'           => isset( $options['asenha_cfgroup_definitions_filter']['mode'] ) ? (string) $options['asenha_cfgroup_definitions_filter']['mode'] : 'all',
			'selected_slugs' => isset( $options['asenha_cfgroup_definitions_filter']['selected'] ) ? (array) $options['asenha_cfgroup_definitions_filter']['selected'] : array(),
		);

		$components = $this->initialize_sync_components( $options );

		// Always seed components from the last published progress snapshot
		// so the files phase's completed component state (media / themes /
		// plugins / other_wp_content with status=completed, progress=100,
		// populated file + byte counters) survives the clean Files->DB
		// transition. Without this, a fresh DB-phase entry would publish
		// payloads with media/themes/plugins reset to status=pending and
		// zero counters, producing a visible regression in the UI.
		//
		// seed_components_from_public_progress() preserves each
		// component's current `active` flag (computed from $options) so
		// this is safe even when public progress is stale or missing.
		$components = $this->seed_components_from_public_progress( $components, $sync_id );

		// Belt-and-braces: if the seed did not restore the files-complete
		// state (e.g. the public progress file was cleaned up between
		// phases, or the cursor was loaded without a public progress
		// write), reconstruct the completed files scopes from the
		// cursor's accumulated result. This mirrors the DB reconstruction
		// block previously present in execute_phase_files() for the
		// reverse ordering.
		//
		// The media scope is excluded from reconstruction here (unless
		// it is already in the cursor's result scopes) because media
		// now runs AFTER the database phase in the new phase order:
		// preparing -> files_code -> database -> files_media -> complete.
		// Marking media "completed" at DB entry would lie to the UI and
		// erase the files_media phase's live progress line. Legacy
		// in-flight cursors from the old build may still carry media
		// under $cursor['result']['scopes'], in which case we keep the
		// prior behavior.
		if ( ! empty( $cursor['result']['files_synced'] ) ) {
			$scope_results_for_recon = ( isset( $cursor['result']['scopes'] ) && is_array( $cursor['result']['scopes'] ) )
				? $cursor['result']['scopes']
				: array();
			$media_in_prior_result   = array_key_exists( 'media', $scope_results_for_recon );

			$reconstruction_scopes = array( 'themes', 'plugins', 'other_wp_content' );
			if ( $media_in_prior_result ) {
				$reconstruction_scopes[] = 'media';
			}

			$needs_files_reconstruction = false;
			foreach ( $reconstruction_scopes as $scope ) {
				if ( empty( $components[ $scope ]['active'] ) ) {
					continue;
				}
				$scope_status = isset( $components[ $scope ]['status'] ) ? (string) $components[ $scope ]['status'] : '';
				if ( 'completed' !== $scope_status && 'completed_with_errors' !== $scope_status ) {
					$needs_files_reconstruction = true;
					break;
				}
			}
			if ( $needs_files_reconstruction ) {
				// If media is still pending (fresh run under the new
				// phase order), temporarily mask its active flag so
				// complete_files_components() does not promote it.
				$media_active_backup = null;
				if ( ! $media_in_prior_result && isset( $components['media']['active'] ) ) {
					$media_active_backup          = $components['media']['active'];
					$components['media']['active'] = false;
				}

				$components = $this->complete_files_components( $components, $scope_results_for_recon );

				if ( null !== $media_active_backup ) {
					$components['media']['active'] = $media_active_backup;
				}
			}
		}

		// After the seed / reconstruction, the DB component may still be
		// pending (this is its first activation). Flip it to running so
		// any payload we build before the first chunk callback is
		// consistent.
		$components['database']['status'] = 'running';

		// Detect resume-into-mid-phase: if the cursor already has any
		// database progress markers, this is a successor worker and we
		// must not clobber the last published chunk payload with a fresh
		// zero-valued start payload (which would cause a visible revert
		// to 0% / "Pushed 0 of 0 tables (0 rows)" in the UI until the
		// first chunk callback of the new worker arrives).
		$db_cursor_state = ( is_array( $cursor ) && isset( $cursor['db'] ) && is_array( $cursor['db'] ) )
			? $cursor['db']
			: array();
		$is_resuming_db_phase = ! empty( $db_cursor_state ) && (
			! empty( $db_cursor_state['sub_phase'] )
			|| ! empty( $db_cursor_state['table_index'] )
			|| ! empty( $db_cursor_state['total_pushed'] )
			|| ! empty( $db_cursor_state['tables_synced'] )
		);

		// Initial "Pushing/Pulling database..." callback so the UI doesn't
		// look frozen between phases. Only write it on fresh phase entry;
		// on resume we deliberately leave the previous worker's last
		// accurate payload in place.
		$db_start_payload = $this->build_sync_progress_payload(
			'running',
			'database',
			'push' === $direction ? __( 'Pushing database...', 'admin-site-enhancements' ) : __( 'Pulling database...', 'admin-site-enhancements' ),
			$direction,
			$components
		);
		if ( ! $is_resuming_db_phase ) {
			$this->save_sync_state( $sync_id, $db_start_payload );
			$this->write_public_progress( $sync_id, $db_start_payload );
		}

		// Wrap the progress callback so we capture every cursor_delta and
		// persist the cursor immediately.
		$current_cursor = $cursor;
		$progress_cb    = function( $progress_data ) use ( $sync_id, &$components, $direction, &$current_cursor ) {
			$components = $this->apply_database_component_progress( $components, $progress_data );
			$message    = isset( $progress_data['message'] ) ? $progress_data['message'] : __( 'Syncing database...', 'admin-site-enhancements' );
			$payload    = $this->build_sync_progress_payload(
				'running',
				'database',
				$message,
				$direction,
				$components,
				array(
					'sub_progress' => isset( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array(),
				)
			);
			$this->write_public_progress( $sync_id, $payload );

			if ( isset( $progress_data['cursor_delta'] ) && is_array( $progress_data['cursor_delta'] ) ) {
				$current_cursor['db'] = array_merge(
					isset( $current_cursor['db'] ) ? (array) $current_cursor['db'] : array(),
					$progress_data['cursor_delta']
				);
				$this->save_sync_cursor( $sync_id, $current_cursor );
			}

			if ( isset( $progress_data['forensics'] ) && is_array( $progress_data['forensics'] ) ) {
				$this->logger->log( 'sync', 'debug', __( 'Sync chunk processed', 'admin-site-enhancements' ), array_merge(
					array( 'sync_id' => $sync_id ),
					$progress_data['forensics']
				) );
			}
		};

		$selected_tables    = isset( $options['selected_tables'] ) ? $options['selected_tables'] : array();
		$post_types_mode    = isset( $options['post_types_filter']['mode'] ) ? (string) $options['post_types_filter']['mode'] : 'all';
		$selected_post_types = $this->omit_unscoped_attachments_from_post_types(
			$options,
			isset( $options['post_types_filter']['selected'] ) ? (array) $options['post_types_filter']['selected'] : array(),
			$scoped_attachment_ids
		);
		$this->sync_db->set_scoped_terms_active(
			! empty( $options['posts_mode'] )
		);
		$this->sync_db->set_posts_destination_mode(
			isset( $options['posts_destination_mode'] ) ? $options['posts_destination_mode'] : 'replace'
		);
		$this->sync_db->set_posts_destination_author_id(
			isset( $options['posts_destination_author_id'] ) ? $options['posts_destination_author_id'] : 0
		);

		if ( 'push' === $direction ) {
			$db_result = $this->sync_db->push_database(
				$sync_id, $rest_url, $secret_key, $replace_pairs, $preserve_options,
				$selected_tables, $post_types_mode, $selected_post_types, $progress_cb,
				$scoped_attachment_ids, $asenha_cpt_defs_scope,
				$scoped_term_taxonomy_ids, $scoped_term_ids,
				$asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope,
				$current_cursor, $should_yield, $provider_scope
			);
		} else {
			$db_result = $this->sync_db->pull_database(
				$sync_id, $rest_url, $secret_key, $replace_pairs, $preserve_options,
				$selected_tables, $post_types_mode, $selected_post_types, $progress_cb,
				$scoped_attachment_ids, $asenha_cpt_defs_scope,
				$scoped_term_taxonomy_ids, $scoped_term_ids,
				$asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope,
				$current_cursor, $should_yield, $provider_scope
			);
		}

		// Yield - bubble up so the worker can spawn its successor.
		if ( is_array( $db_result ) && ! empty( $db_result['yield'] ) ) {
			if ( isset( $db_result['cursor']['db'] ) ) {
				$current_cursor['db'] = array_merge(
					isset( $current_cursor['db'] ) ? (array) $current_cursor['db'] : array(),
					(array) $db_result['cursor']['db']
				);
				$this->save_sync_cursor( $sync_id, $current_cursor );
			}
			return array( 'yield' => true );
		}

		if ( is_wp_error( $db_result ) ) {
			$current_cursor['result']['errors'][] = $db_result->get_error_message();
			$this->logger->log( 'sync', 'error', __( 'Database sync failed', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'error'   => $db_result->get_error_message(),
			) );
			$this->save_sync_cursor( $sync_id, $current_cursor );
			return $db_result;
		}

		$current_cursor['result']['db_synced']    = true;
		$current_cursor['result']['tables_count'] = isset( $db_result['tables_count'] ) ? (int) $db_result['tables_count'] : 0;
		$current_cursor['result']['rows_count']   = isset( $db_result['rows_count'] ) ? (int) $db_result['rows_count'] : 0;
		$current_cursor['result']['database_finalize_stats'] = isset( $db_result['finalize_stats'] ) && is_array( $db_result['finalize_stats'] )
			? $db_result['finalize_stats']
			: array();
		$current_cursor                           = $this->mark_plugin_quarantine_db_completed( $sync_id, $current_cursor );
		// Reset db sub-state so next phase's cursor is clean.
		$current_cursor['db'] = array( 'sub_phase' => 'done' );
		return $current_cursor;
	}

	/**
	 * Thin wrapper: run the files phase for non-media scopes only
	 * (themes, plugins, other_wp_content).
	 *
	 * @param string   $sync_id      Unique sync session ID.
	 * @param array    $params       Sync params.
	 * @param array    $cursor       Current cursor.
	 * @param callable $should_yield Yield check.
	 * @return array|WP_Error Updated cursor, yield sentinel, or error.
	 */
	private function execute_phase_files_code( $sync_id, $params, $cursor, $should_yield ) {
		return $this->execute_phase_files( $sync_id, $params, $cursor, $should_yield, 'code' );
	}

	/**
	 * Thin wrapper: run the files phase for the media scope only.
	 *
	 * Runs after the database phase so apply_media_attachment_records()
	 * resolves attachment records against the post-DB-sync wp_posts state.
	 *
	 * @param string   $sync_id      Unique sync session ID.
	 * @param array    $params       Sync params.
	 * @param array    $cursor       Current cursor.
	 * @param callable $should_yield Yield check.
	 * @return array|WP_Error Updated cursor, yield sentinel, or error.
	 */
	private function execute_phase_files_media( $sync_id, $params, $cursor, $should_yield ) {
		$outcome = $this->execute_phase_files( $sync_id, $params, $cursor, $should_yield, 'media' );
		if ( is_wp_error( $outcome ) || ( is_array( $outcome ) && ! empty( $outcome['yield'] ) ) ) {
			return $outcome;
		}

		$options = isset( $params['options'] ) && is_array( $params['options'] ) ? $params['options'] : array();
		$posts_provider = isset( $options['posts_provider'] ) ? sanitize_key( (string) $options['posts_provider'] ) : '';
		if ( empty( $options['posts_mode'] ) || '' === $posts_provider ) {
			return $outcome;
		}

		$direction   = isset( $params['direction'] ) ? sanitize_key( (string) $params['direction'] ) : 'pull';
		$remote_info = isset( $params['remote_info'] ) && is_array( $params['remote_info'] ) ? $params['remote_info'] : array();
		$rest_url    = isset( $remote_info['rest_url'] ) ? esc_url_raw( (string) $remote_info['rest_url'] ) : '';
		$secret_key  = isset( $remote_info['secret_key'] ) ? sanitize_text_field( (string) $remote_info['secret_key'] ) : '';
		$scope = array();
		if ( ! empty( $options['posts_scope_key'] ) ) {
			$stored_scope = get_transient( sanitize_key( (string) $options['posts_scope_key'] ) );
			if ( is_array( $stored_scope ) ) {
				$scope = $stored_scope;
			}
		}
		if ( empty( $scope ) && isset( $options['posts_scope'] ) && is_array( $options['posts_scope'] ) ) {
			$scope = $options['posts_scope'];
		}

		$attachment_id_map = isset( $outcome['result']['media_attachment_id_map'] ) && is_array( $outcome['result']['media_attachment_id_map'] )
			? $outcome['result']['media_attachment_id_map']
			: array();
		$coordinator = class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ? new ASENHA_Site_Backup_Sync_Posts() : null;
		if ( empty( $scope ) ) {
			return $outcome;
		}

		$provider_scope = isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] )
			? $scope['provider_scope']
			: ( isset( $options['posts_provider_scope'] ) && is_array( $options['posts_provider_scope'] ) ? $options['posts_provider_scope'] : array() );
		if ( 'wordpress_core' === $posts_provider && ! $this->has_guided_posts_media_repair_scope( $provider_scope ) ) {
			return $outcome;
		}

		$repair = null;
		if ( 'push' === $direction && in_array( $posts_provider, array( 'acf', 'meta_box', 'wordpress_core' ), true ) ) {
			$content_post_types = isset( $scope['content_post_types'] ) && is_array( $scope['content_post_types'] )
				? $scope['content_post_types']
				: ( isset( $scope['selected_post_types'] ) && is_array( $scope['selected_post_types'] ) ? $scope['selected_post_types'] : ( isset( $options['content_post_types'] ) ? (array) $options['content_post_types'] : array() ) );
			$content_post_types = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', $content_post_types )
					)
				)
			);

			if ( '' === $rest_url || '' === $secret_key || empty( $provider_scope ) || empty( $content_post_types ) ) {
				$repair = new WP_Error(
					'posts_media_repair_remote_unavailable',
					__( 'The destination media-repair request could not be prepared for the guided Posts provider.', 'admin-site-enhancements' )
				);
			} else {
				$remote_repair = $this->remote_request(
					'posts/repair-media',
					array(
						'sync_id'            => $sync_id,
						'posts_provider'     => $posts_provider,
						'content_post_types' => $content_post_types,
						'provider_scope'     => $provider_scope,
						'attachment_id_map'  => $attachment_id_map,
					),
					$rest_url,
					$secret_key,
					array( 'timeout' => 120 )
				);

				if ( is_wp_error( $remote_repair ) ) {
					$repair = $remote_repair;
				} elseif ( ! isset( $remote_repair['repair'] ) || ! is_array( $remote_repair['repair'] ) ) {
					$repair = new WP_Error(
						'posts_media_repair_invalid_response',
						__( 'The destination returned an invalid guided Posts media-repair response.', 'admin-site-enhancements' )
					);
				} else {
					$repair = $remote_repair['repair'];
				}
			}
		} elseif ( $coordinator ) {
			$repair = $coordinator->repair_media_references( $posts_provider, $scope, $attachment_id_map );
		}

		if ( null === $repair ) {
			return $outcome;
		}
		if ( is_wp_error( $repair ) ) {
			$outcome['result']['errors'] = isset( $outcome['result']['errors'] ) && is_array( $outcome['result']['errors'] ) ? $outcome['result']['errors'] : array();
			$outcome['result']['errors'][] = $repair->get_error_message();
			return $outcome;
		}

		$outcome['result']['posts_media_repair'] = $repair;
		if ( 'acf' === $posts_provider ) {
			$outcome['result']['acf_media_repair'] = $repair;
		}
		if ( 'wordpress_core' === $posts_provider ) {
			$outcome['result']['wordpress_core_media_repair'] = $repair;
		}
		if ( ! empty( $repair['warnings'] ) ) {
			$outcome['result']['errors'] = isset( $outcome['result']['errors'] ) && is_array( $outcome['result']['errors'] ) ? $outcome['result']['errors'] : array();
			$outcome['result']['errors'] = array_merge( $outcome['result']['errors'], (array) $repair['warnings'] );
		}

		return $outcome;
	}

	/**
	 * Determine whether a guided Posts provider owns media values requiring repair.
	 *
	 * Core Posts and Pages use generic media discovery. Provider-specific media
	 * repair is only needed when the composite scope contains an attached ACF or
	 * Meta Box contributor.
	 *
	 * @param array $provider_scope Resolved provider scope.
	 * @return bool
	 */
	private function has_guided_posts_media_repair_scope( $provider_scope ) {
		if ( ! is_array( $provider_scope ) ) {
			return false;
		}

		return isset( $provider_scope['contributors'] )
			&& is_array( $provider_scope['contributors'] )
			&& ! empty( $provider_scope['contributors'] );
	}

	/**
	 * Phase handler: files. Calls push_files / pull_files with the
	 * cursor + should_yield wired in.
	 *
	 * The $phase_scope_filter parameter splits the work between two
	 * phases so media can run after the database phase while themes /
	 * plugins / other_wp_content run before it.
	 *
	 * @param string   $sync_id            Unique sync session ID.
	 * @param array    $params             Sync params.
	 * @param array    $cursor             Current cursor.
	 * @param callable $should_yield       Yield check.
	 * @param string   $phase_scope_filter Either 'code' (themes / plugins /
	 *                                     other_wp_content) or 'media'.
	 *                                     Defaults to 'code' for backward
	 *                                     compatibility with any residual
	 *                                     callers.
	 * @return array|WP_Error Updated cursor, yield sentinel, or error.
	 */
	private function execute_phase_files( $sync_id, $params, $cursor, $should_yield, $phase_scope_filter = 'code' ) {
		$direction = isset( $params['direction'] ) ? (string) $params['direction'] : 'pull';
		$options   = isset( $params['options'] ) ? (array) $params['options'] : array();
		$remote_info = isset( $params['remote_info'] ) ? (array) $params['remote_info'] : array();
		$rest_url    = isset( $remote_info['rest_url'] ) ? (string) $remote_info['rest_url'] : '';
		$secret_key  = isset( $remote_info['secret_key'] ) ? (string) $remote_info['secret_key'] : '';

		// Normalize the per-phase scope filter.
		$phase_scope_filter = ( 'media' === $phase_scope_filter ) ? 'media' : 'code';

		// Defense-in-depth: re-apply weights so the aggregator has the same
		// per-scope byte costs that the preparing phase computed, even when
		// this method is entered via a respawned worker.
		$this->apply_cursor_weights( $cursor );

		// Apply scoped media paths into options if preparing resolved any.
		$preparing = isset( $cursor['preparing'] ) ? (array) $cursor['preparing'] : array();
		$scoped_media_paths = isset( $preparing['scoped_media_paths'] ) ? (array) $preparing['scoped_media_paths'] : array();
		$media_mode         = isset( $preparing['media_mode'] ) ? (string) $preparing['media_mode'] : 'all';
		if ( 'used_by_posts' === $media_mode && ! empty( $options['posts_mode'] ) && ! empty( $scoped_media_paths ) ) {
			if ( ! isset( $options['file_filters'] ) || ! is_array( $options['file_filters'] ) ) {
				$options['file_filters'] = array();
			}
			if ( ! isset( $options['file_filters']['media'] ) || ! is_array( $options['file_filters']['media'] ) ) {
				$options['file_filters']['media'] = array( 'mode' => 'used_by_posts', 'paths' => array() );
			}
			$options['file_filters']['media']['paths'] = $scoped_media_paths;
		}

		// Whitelist of scope names this phase is allowed to process.
		$allowed_scopes = ( 'media' === $phase_scope_filter )
			? array( 'media' )
			: array( 'themes', 'plugins', 'other_wp_content' );

		$file_scopes = array();
		if ( ! empty( $options['sync_media'] ) && in_array( 'media', $allowed_scopes, true ) ) {
			$file_scopes[] = 'media';
		}
		if ( ! empty( $options['sync_themes'] ) && in_array( 'themes', $allowed_scopes, true ) ) {
			$file_scopes[] = 'themes';
		}
		if ( ! empty( $options['sync_plugins'] ) && in_array( 'plugins', $allowed_scopes, true ) ) {
			$file_scopes[] = 'plugins';
		}
		if ( ! empty( $options['sync_other_wp_content'] ) && in_array( 'other_wp_content', $allowed_scopes, true ) ) {
			$file_scopes[] = 'other_wp_content';
		}

		if ( empty( $file_scopes ) ) {
			return $cursor;
		}

		if ( 'code' === $phase_scope_filter ) {
			$quarantine_cursor = $this->start_plugin_quarantine_if_needed( $sync_id, $params, $cursor, $file_scopes );
			if ( is_wp_error( $quarantine_cursor ) ) {
				return $quarantine_cursor;
			}
			$cursor = $quarantine_cursor;
		}

		$components = $this->initialize_sync_components( $options );

		// Seed components from the last public progress snapshot so a
		// respawn that re-enters the files phase mid-flight does not
		// clobber the prior worker's last accurate payload with a fresh
		// zero-valued state. On first entry (no prior public progress
		// write) this is a no-op that preserves the just-initialized
		// `active` flags.
		//
		// Note: files now runs BEFORE database in the sync sequence (see
		// execute_resumable()), so no DB-completed state needs to be
		// preserved here.
		$components = $this->seed_components_from_public_progress( $components, $sync_id );

		// Decide whether the files phase has already been in flight
		// BEFORE we flip pending scope statuses to running below, so the
		// newly-flipped 'running' status doesn't spuriously look like a
		// resume. A scope is "in flight" if the seeded snapshot already
		// reports per-scope progress markers or a non-pending status.
		$files_already_in_flight = false;
		foreach ( array( 'media', 'themes', 'plugins', 'other_wp_content' ) as $scope ) {
			if ( empty( $components[ $scope ]['active'] ) ) {
				continue;
			}
			$scope_status = isset( $components[ $scope ]['status'] ) ? (string) $components[ $scope ]['status'] : '';
			if ( in_array( $scope_status, array( 'running', 'completed', 'completed_with_errors' ), true ) ) {
				$files_already_in_flight = true;
				break;
			}
			if ( ! empty( $components[ $scope ]['files_transferred'] )
				|| ! empty( $components[ $scope ]['bytes_transferred'] )
				|| ! empty( $components[ $scope ]['entities_completed'] ) ) {
				$files_already_in_flight = true;
				break;
			}
		}

		foreach ( $file_scopes as $scope ) {
			if ( isset( $components[ $scope ] ) && 'pending' === $components[ $scope ]['status'] ) {
				$components[ $scope ]['status'] = 'running';
			}
		}

		// Publish the "Pushing/Pulling files..." start payload only when
		// the files phase has not already been in flight. On a mid-flight
		// respawn we keep the prior worker's last accurate payload and
		// skip the zero-valued start write so the UI does not momentarily
		// regress.
		$file_start_payload = $this->build_sync_progress_payload(
			'running',
			'files',
			'push' === $direction ? __( 'Pushing files...', 'admin-site-enhancements' ) : __( 'Pulling files...', 'admin-site-enhancements' ),
			$direction,
			$components
		);

		if ( ! $files_already_in_flight ) {
			$this->save_sync_state( $sync_id, $file_start_payload );
			$this->write_public_progress( $sync_id, $file_start_payload );
		}

		$current_cursor = $cursor;
		if ( 'code' === $phase_scope_filter && in_array( 'plugins', $file_scopes, true ) && ! empty( $current_cursor['plugin_quarantine']['active'] ) ) {
			$current_cursor['plugin_quarantine']['plugin_files_started'] = true;
			$current_cursor['plugin_quarantine']['plugin_files_touched'] = true;
			$this->save_sync_cursor( $sync_id, $current_cursor );
		}

		$progress_cb    = function( $progress_data ) use ( $sync_id, &$components, $direction, &$current_cursor ) {
			$components = $this->apply_files_component_progress( $components, $progress_data );
			$message    = isset( $progress_data['message'] ) ? $progress_data['message'] : __( 'Syncing files...', 'admin-site-enhancements' );
			$payload    = $this->build_sync_progress_payload(
				'running',
				'files',
				$message,
				$direction,
				$components,
				array(
					'sub_progress' => isset( $progress_data['sub_progress'] ) ? $progress_data['sub_progress'] : array(),
				)
			);
			$this->write_public_progress( $sync_id, $payload );

			if ( isset( $progress_data['cursor_delta'] ) && is_array( $progress_data['cursor_delta'] ) ) {
				$current_cursor['files'] = array_merge(
					isset( $current_cursor['files'] ) ? (array) $current_cursor['files'] : array(),
					$progress_data['cursor_delta']
				);
				$this->save_sync_cursor( $sync_id, $current_cursor );
			}

			if ( isset( $progress_data['forensics'] ) && is_array( $progress_data['forensics'] ) ) {
				$this->logger->log( 'sync', 'debug', __( 'Sync chunk processed', 'admin-site-enhancements' ), array_merge(
					array( 'sync_id' => $sync_id ),
					$progress_data['forensics']
				) );
			}
		};

		if ( 'push' === $direction ) {
			$files_result = $this->sync_files->push_files( $sync_id, $rest_url, $secret_key, $file_scopes, $options, $progress_cb, $current_cursor, $should_yield );
		} else {
			$files_result = $this->sync_files->pull_files( $sync_id, $rest_url, $secret_key, $file_scopes, $options, $progress_cb, $current_cursor, $should_yield );
		}

		if ( is_array( $files_result ) && ! empty( $files_result['yield'] ) ) {
			$yield_cursor = isset( $files_result['cursor'] ) && is_array( $files_result['cursor'] ) ? $files_result['cursor'] : array();
			$persist      = false;

			if ( isset( $yield_cursor['files'] ) ) {
				$current_cursor['files'] = array_merge(
					isset( $current_cursor['files'] ) ? (array) $current_cursor['files'] : array(),
					(array) $yield_cursor['files']
				);
				$persist = true;
			}

			// Carry the per-scope runtime snapshot into the top-level
			// cursor so the next respawn's push_files()/pull_files() can
			// seed initialize_scope_runtime() from it. Without this,
			// scopes completed in an earlier respawn lose their counters
			// and the final summary reports bogus "0 of N" partial
			// transfers for any scope the resume guard then skips.
			//
			// Merge per-scope instead of replacing so a yielded media
			// snapshot (phase = files_media) does not clobber the
			// themes / plugins / other_wp_content entries saved during
			// the earlier files_code phase.
			if ( isset( $yield_cursor['files_scope_runtime'] ) && is_array( $yield_cursor['files_scope_runtime'] ) ) {
				$existing_runtime = isset( $current_cursor['files_scope_runtime'] ) && is_array( $current_cursor['files_scope_runtime'] )
					? $current_cursor['files_scope_runtime']
					: array();
				$current_cursor['files_scope_runtime'] = array_merge(
					$existing_runtime,
					(array) $yield_cursor['files_scope_runtime']
				);
				$persist = true;
			}

			if ( $persist ) {
				$this->save_sync_cursor( $sync_id, $current_cursor );
			}

			return array( 'yield' => true );
		}

		if ( is_wp_error( $files_result ) ) {
			$current_cursor['result']['errors'][] = $files_result->get_error_message();
			$this->logger->log( 'sync', 'error', __( 'File sync failed', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'error'   => $files_result->get_error_message(),
			) );
			$this->save_sync_cursor( $sync_id, $current_cursor );
			return $files_result;
		}

		// Accumulate counters across both files phases (files_code +
		// files_media). If we overwrote here, the later phase would
		// clobber the earlier phase's totals and per-scope summaries in
		// the final UI payload.
		$phase_files_count  = isset( $files_result['files_count'] ) ? (int) $files_result['files_count'] : 0;
		$phase_bytes        = isset( $files_result['bytes_transferred'] ) ? (int) $files_result['bytes_transferred'] : 0;
		$phase_scopes       = isset( $files_result['scopes'] ) && is_array( $files_result['scopes'] ) ? $files_result['scopes'] : array();

		$prior_files_count = isset( $current_cursor['result']['files_count'] ) ? (int) $current_cursor['result']['files_count'] : 0;
		$prior_bytes       = isset( $current_cursor['result']['bytes_transferred'] ) ? (int) $current_cursor['result']['bytes_transferred'] : 0;
		$prior_scopes      = isset( $current_cursor['result']['scopes'] ) && is_array( $current_cursor['result']['scopes'] )
			? $current_cursor['result']['scopes']
			: array();

		$current_cursor['result']['files_synced']      = true;
		$current_cursor['result']['files_count']       = $prior_files_count + $phase_files_count;
		$current_cursor['result']['bytes_transferred'] = $prior_bytes + $phase_bytes;
		if ( isset( $files_result['attachment_id_map'] ) && is_array( $files_result['attachment_id_map'] ) ) {
			$current_cursor['result']['media_attachment_id_map'] = $files_result['attachment_id_map'];
		}
		// Merge by scope name; code and media scopes never collide, so
		// the later phase just extends the scopes map.
		$current_cursor['result']['scopes']            = array_merge( $prior_scopes, $phase_scopes );

		// Only examine the current phase's scope summaries so we don't
		// re-append the same partial-transfer error entry when the
		// later phase runs.
		$this->append_scope_failures_to_result( $current_cursor['result'], $phase_scopes, $direction );
		return $current_cursor;
	}

	/**
	 * Write the terminal progress payload and return the orchestrator outcome.
	 *
	 * @param string         $sync_id Unique sync session ID.
	 * @param array          $cursor  Final cursor.
	 * @param array|WP_Error $result  Final result data or fatal error.
	 * @return array
	 */
	private function finalize_sync_result( $sync_id, $cursor, $result ) {
		$direction = isset( $cursor['direction'] ) ? (string) $cursor['direction'] : 'pull';

		// Initialize components from params for the final UI payload.
		$options    = isset( $cursor['preparing']['options_snapshot'] ) ? (array) $cursor['preparing']['options_snapshot'] : array();
		$components = $this->initialize_sync_components( $options );

		if ( is_wp_error( $result ) ) {
			$this->restore_plugin_quarantine_if_needed( $sync_id );

			$message     = $result->get_error_message();
			$error_code  = (string) $result->get_error_code();
			$error_data  = $result->get_error_data();

			// Surface the error_code + error_data so the admin UI can
			// render an actionable remediation block (e.g. for the
			// `remote_bootstrap_fatal` code we expose the remote file:line
			// of the fatal and a deep-link to plugins.php).
			$extra_payload = array(
				'result' => isset( $cursor['result'] ) ? $cursor['result'] : array( 'errors' => array( $message ) ),
			);
			if ( '' !== $error_code ) {
				$extra_payload['error_code'] = $error_code;
			}
			if ( ! empty( $error_data ) ) {
				$extra_payload['error_data'] = $error_data;
			}
			if ( ! empty( $options['posts_mode'] ) ) {
				$failed_posts_scope          = isset( $options['posts_scope'] ) && is_array( $options['posts_scope'] ) ? $options['posts_scope'] : array();
				$extra_payload['result']['posts_scope'] = $failed_posts_scope;
				$components                  = $this->apply_posts_scope_component( $components, $failed_posts_scope, false );
			}

			$failed_payload = $this->build_sync_progress_payload(
				'failed',
				'complete',
				$message,
				$direction,
				$components,
				$extra_payload
			);
			$this->save_sync_state( $sync_id, $failed_payload );
			$this->write_public_progress( $sync_id, $failed_payload );
			$this->logger->log( 'sync', 'error', __( 'Sync failed', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'error'   => $message,
			) );
			return array( 'done' => true, 'result' => $result );
		}

		$summary       = is_array( $result ) ? $result : ( isset( $cursor['result'] ) ? (array) $cursor['result'] : array() );
		$release_result = $this->finish_plugin_quarantine_if_needed( $sync_id, $cursor );
		if ( empty( $release_result['skipped'] ) ) {
			$summary['plugin_quarantine'] = $release_result;
			if ( empty( $release_result['released'] ) ) {
				$release_error = isset( $release_result['error'] ) ? (string) $release_result['error'] : __( 'The destination plugins remain quarantined because the final plugin release could not be verified.', 'admin-site-enhancements' );
				$summary['errors'] = isset( $summary['errors'] ) && is_array( $summary['errors'] ) ? $summary['errors'] : array();
				$summary['errors'][] = $release_error;
			}
		}
		if ( ! empty( $options['posts_mode'] ) ) {
			$summary['posts_scope'] = isset( $options['posts_scope'] ) && is_array( $options['posts_scope'] ) ? $options['posts_scope'] : array();
			$posts_provider = isset( $summary['posts_scope']['provider'] )
				? (string) $summary['posts_scope']['provider']
				: ( isset( $options['posts_provider'] ) ? (string) $options['posts_provider'] : '' );
			$summary['posts_destination_rows'] = $this->get_guided_posts_destination_row_counts(
				isset( $summary['database_finalize_stats'] ) ? $summary['database_finalize_stats'] : array(),
				$posts_provider
			);
			$components             = $this->apply_posts_scope_component( $components, $summary['posts_scope'], true );
		}
		$final_status  = empty( $summary['errors'] ) ? 'completed' : 'completed_with_errors';

		// Rehydrate per-component completion counters from the cursor's
		// accumulated result so the final UI payload matches what the UI
		// was showing during the run. Without this, components retain
		// their zero-initialized counters and finalize_components_for_completion()
		// is left with nothing to promote - the per-component "Pushed …"
		// summary lines disappear and the overall progress aggregator
		// returns 0% (every active component stays at progress=0 with
		// zeroed totals).
		if ( ! empty( $summary['db_synced'] ) ) {
			$components = $this->complete_database_component(
				$components,
				isset( $summary['tables_count'] ) ? (int) $summary['tables_count'] : 0,
				isset( $summary['rows_count'] )   ? (int) $summary['rows_count']   : 0
			);
		}
		if ( ! empty( $summary['files_synced'] ) ) {
			$scope_results = isset( $summary['scopes'] ) && is_array( $summary['scopes'] ) ? $summary['scopes'] : array();
			$components    = $this->complete_files_components( $components, $scope_results );
		}

		$components    = $this->finalize_components_for_completion( $components );
		$final_payload = $this->build_sync_progress_payload(
			$final_status,
			'complete',
			__( 'Sync completed.', 'admin-site-enhancements' ),
			$direction,
			$components,
			array( 'result' => $summary )
		);
		$this->save_sync_state( $sync_id, $final_payload );
		$this->write_public_progress( $sync_id, $final_payload );
		$this->logger->log( 'sync', 'info', __( 'Sync completed', 'admin-site-enhancements' ), array(
			'sync_id' => $sync_id,
			'result'  => $summary,
		) );

		return array( 'done' => true, 'result' => $summary );
	}

	/**
	 * Cleanup sync artifacts (state files, progress files, temp tables)
	 *
	 * @param string $sync_id Unique sync session ID.
	 * @return void
	 */
	public function cleanup( $sync_id ) {
		$this->sync_db->rollback_temp_tables();
		delete_transient( 'asenha_sync_posts_scope_' . sanitize_text_field( (string) $sync_id ) );
		$this->delete_sync_state( $sync_id );
		$this->delete_public_progress( $sync_id );
		$this->cleanup_on_terminal( $sync_id );

		$this->logger->log( 'sync', 'info', __( 'Sync artifacts cleaned up', 'admin-site-enhancements' ), array(
			'sync_id' => $sync_id,
		) );
	}
}
