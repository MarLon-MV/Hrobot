<?php
/**
 * Site Backup Sync REST API Class
 *
 * Provides REST API endpoints for push/pull sync operations
 * between two WordPress sites.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync_API
 */
class ASENHA_Site_Backup_Sync_API {

	/**
	 * REST API namespace
	 *
	 * @var string
	 */
	private $namespace = 'asenha/v1';

	/**
	 * Sync orchestrator instance
	 *
	 * @var ASENHA_Site_Backup_Sync
	 */
	private $sync;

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
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Logger instance.
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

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
	 * Constructor
	 */
	public function __construct() {
		$this->sync       = new ASENHA_Site_Backup_Sync();
		$this->sync_db    = new ASENHA_Site_Backup_Sync_DB();
		$this->sync_files = new ASENHA_Site_Backup_Sync_Files();
		$this->helper     = new ASENHA_Site_Backup_Helper();
		$this->logger     = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Initialize the REST API
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Arm fatal capture as early as possible so bootstrap/dispatch
		// fatals in our sync routes land in the uploads log for
		// the health probe to surface.
		add_action( 'rest_api_init', array( 'ASENHA_Site_Backup_Sync_Fatal_Recorder', 'arm' ), 1 );

		// Compatibility mode: reduce plugin loading during sync API requests.
		$this->maybe_enable_compatibility_mode();
	}

	/**
	 * Enable compatibility mode for sync API requests
	 *
	 * When the X-ASE-Sync header is present, filter active_plugins to reduce
	 * overhead, memory usage, and potential conflicts during sync.
	 *
	 * @since 8.7.0
	 */
	private function maybe_enable_compatibility_mode() {
		// Only apply to REST API requests with the sync header.
		if ( ! isset( $_SERVER['HTTP_X_ASE_SYNC'] ) ) {
			return;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( false === strpos( $request_uri, 'asenha/v1/sync' ) ) {
			return;
		}

		$settings = $this->sync->get_settings();
		if ( empty( $settings['compatibility'] ) ) {
			return;
		}

		$allowed_plugins = isset( $settings['allowed_plugins'] ) ? (array) $settings['allowed_plugins'] : array();

		add_filter( 'option_active_plugins', function( $plugins ) use ( $allowed_plugins ) {
			if ( ! is_array( $plugins ) ) {
				return $plugins;
			}

			$essential_plugins = array();
			foreach ( $plugins as $plugin ) {
				// Always keep ASE itself.
				if ( false !== strpos( $plugin, 'admin-site-enhancements' ) ) {
					$essential_plugins[] = $plugin;
					continue;
				}

				// Keep explicitly allowed plugins.
				foreach ( $allowed_plugins as $allowed ) {
					if ( false !== strpos( $plugin, $allowed ) ) {
						$essential_plugins[] = $plugin;
						break;
					}
				}
			}

			return $essential_plugins;
		} );

		// Prevent active theme from loading template functions during sync.
		add_filter( 'template', function( $template ) {
			return $template;
		}, 99999 );
	}

	/**
	 * Raise execution time, abort behavior, and memory limits for heavy sync
	 * REST handlers.
	 *
	 * Host environments vary widely in how they cap long-running PHP requests:
	 * some rely on PHP's `max_execution_time` (overridable by `set_time_limit`),
	 * others on PHP-FPM `request_terminate_timeout`, web-server FastCGI
	 * timeouts, or edge/CDN timeouts. Calling this helper at the top of every
	 * heavy handler removes the PHP-level cap and reduces the risk that a
	 * synchronous operation (e.g. DB finalize, file receive) is killed mid-flight.
	 *
	 * Works in tandem with the chunked finalize driver, which additionally
	 * respects a per-call wall-clock budget so the request always returns
	 * before any web-server or edge timeout fires.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function raise_request_limits() {
		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
	}

	/**
	 * Delete every cached file-manifest transient keyed to a sync_id
	 *
	 * Every cache entry written by `handle_files_manifest()` is stored under
	 * `asenha_sync_manifest_{sync_id}_{hash}`. On sync completion (or
	 * cancellation) the initiator calls the same endpoint with
	 * `cleanup=true` so the remote can purge all variants for that sync
	 * in one shot instead of waiting for the 1-hour TTL.
	 *
	 * Uses a direct `$wpdb` query to enumerate matching transient option
	 * rows because WordPress core doesn't expose a wildcard transient
	 * delete API. Adds `DirectDatabaseQuery` ignore comments per the
	 * house style since there is no cache layer to consult and no higher-
	 * level WordPress API that matches the LIKE-based lookup.
	 *
	 * @param string $sync_id Sanitized sync session ID.
	 * @return int Number of transients deleted.
	 */
	private function delete_manifest_cache_for_sync( $sync_id ) {
		global $wpdb;

		$sync_id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $sync_id );
		if ( '' === $sync_id ) {
			return 0;
		}

		$prefix       = '_transient_asenha_sync_manifest_' . $sync_id . '_';
		$timeout_pref = '_transient_timeout_asenha_sync_manifest_' . $sync_id . '_';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( $prefix ) . '%'
		) );

		$deleted = 0;
		if ( is_array( $names ) ) {
			foreach ( $names as $option_name ) {
				// Strip the `_transient_` prefix and hand off to core so
				// the matching `_transient_timeout_*` row is also removed
				// and any object-cache tier stays consistent.
				$transient_name = substr( (string) $option_name, strlen( '_transient_' ) );
				if ( delete_transient( $transient_name ) ) {
					$deleted++;
				}
			}
		}

		// Best-effort orphan timeout cleanup for rows left behind by earlier
		// plugin versions that may have written only the timeout row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( $timeout_pref ) . '%'
		) );

		return $deleted;
	}

	/**
	 * Register REST API routes
	 */
	public function register_routes() {
		// Connection endpoints.
		register_rest_route( $this->namespace, '/sync/connect', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_connect' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/disconnect', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_disconnect' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Database sync endpoints.
		register_rest_route( $this->namespace, '/sync/db/tables', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_db_tables' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/db/export-chunk', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_db_export_chunk' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/db/import-chunk', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_db_import_chunk' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/db/finalize', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_db_finalize' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/db/rollback', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_db_rollback' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// One-shot admin-triggered recovery for orphan tables left behind by a
		// past cross-prefix sync (source and target prefixes differed).
		// Requires an authenticated admin session on the target site; this is
		// NOT a site-to-site HMAC endpoint.
		register_rest_route( $this->namespace, '/sync/db/cleanup-orphans', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_db_cleanup_orphans' ),
			'permission_callback' => array( $this, 'validate_admin_cleanup_permission' ),
		) );

		// File sync endpoints.
		register_rest_route( $this->namespace, '/sync/files/manifest', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_manifest' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/items', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_items' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/wp-content-children', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_wp_content_children' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/attachment-records', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_attachment_records' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/batch', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_batch' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/receive-batch', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_receive_batch' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/apply-attachment-records', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_apply_attachment_records' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/files/delete-batch', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_files_delete_batch' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Scoped media discovery (used by the "Only files used by selected posts" media mode).
		register_rest_route( $this->namespace, '/sync/posts/resolve-media-scope', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_resolve_media_scope' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Scoped taxonomy terms discovery (used by the "Taxonomies" scoped term sync mode).
		register_rest_route( $this->namespace, '/sync/posts/resolve-terms-scope', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_resolve_terms_scope' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Guided Posts dependency preview. The response intentionally contains
		// summary counts only; the worker resolves and retains its own scope.
		register_rest_route( $this->namespace, '/sync/posts/resolve-scope', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_resolve_posts_scope' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Provider-owned media repair after a push has registered attachment
		// records on the remote destination.
		register_rest_route( $this->namespace, '/sync/posts/repair-media', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_repair_posts_media' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Destination author search for guided Posts sync. The caller is
		// authenticated by X-ASE-Sig, the same as the other sync routes.
		register_rest_route( $this->namespace, '/sync/users/search', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_sync_users_search' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Progress endpoint.
		register_rest_route( $this->namespace, '/sync/progress', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_progress' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Belt-and-braces OPcache reset endpoint, called by the source at
		// the end of the files phase. Guarantees that any stale opcodes
		// still referencing plugin files overwritten during the push are
		// dropped before the next full request bootstrap.
		register_rest_route( $this->namespace, '/sync/opcache/reset', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_opcache_reset' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Plugin quarantine endpoints. These keep the destination loading
		// only ASE while code files and database are temporarily out of sync.
		register_rest_route( $this->namespace, '/sync/plugins/quarantine-start', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_plugins_quarantine_start' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/plugins/quarantine-finish', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_plugins_quarantine_finish' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/plugins/quarantine-restore', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_plugins_quarantine_restore' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		register_rest_route( $this->namespace, '/sync/plugins/quarantine-status', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_plugins_quarantine_status' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );

		// Remote health probe: returns bootstrap/PHP/OPcache state plus
		// the last few captured fatals so the source can diagnose a
		// broken remote and emit an actionable remediation error instead
		// of the generic WSOD.
		register_rest_route( $this->namespace, '/sync/health', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle_sync_health' ),
			'permission_callback' => array( $this, 'validate_sync_permission' ),
		) );
	}

	/**
	 * Validate sync API permission via HMAC signature
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return bool|WP_Error True if valid, WP_Error otherwise.
	 */
	public function validate_sync_permission( $request ) {
		$signature = $request->get_header( 'X-ASE-Sig' );
		if ( empty( $signature ) ) {
			return new WP_Error(
				'missing_signature',
				__( 'Missing request signature.', 'admin-site-enhancements' ),
				array( 'status' => 401 )
			);
		}

		$settings = $this->sync->get_settings();
		if ( empty( $settings['secret_key'] ) ) {
			return new WP_Error(
				'sync_not_configured',
				__( 'Sync is not configured on this site.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		// Handle gzip-compressed request bodies (defense-in-depth).
		$content_encoding = $request->get_header( 'Content-Encoding' );
		if ( 'gzip' === $content_encoding && function_exists( 'gzdecode' ) ) {
			$raw_body     = $request->get_body();
			$decompressed = gzdecode( $raw_body );

			if ( false === $decompressed ) {
				return new WP_Error(
					'decompression_failed',
					__( 'Could not decompress gzip request body.', 'admin-site-enhancements' ),
					array( 'status' => 400 )
				);
			}

			$decoded = json_decode( $decompressed, true );
			if ( is_array( $decoded ) ) {
				if ( ! $this->sync->verify_signature( $decoded, $signature, $settings['secret_key'] ) ) {
					$this->log_invalid_signature_attempt( $request, $signature, $settings['secret_key'], 'gzip_json', $decoded );
					return new WP_Error(
						'invalid_signature',
						__( 'Invalid request signature.', 'admin-site-enhancements' ),
						array( 'status' => 401 )
					);
				}
				return true;
			}

			return new WP_Error(
				'invalid_compressed_body',
				__( 'Compressed body does not contain valid JSON.', 'admin-site-enhancements' ),
				array( 'status' => 400 )
			);
		}

		$content_type = $request->get_content_type();
		$is_json      = ( isset( $content_type['value'] ) && 'application/json' === $content_type['value'] );

		if ( $is_json ) {
			$body    = $request->get_json_params();
			$payload = is_array( $body ) ? $body : array();
			if ( ! $this->sync->verify_signature( $payload, $signature, $settings['secret_key'] ) ) {
				$this->log_invalid_signature_attempt( $request, $signature, $settings['secret_key'], 'json', $payload );
				return new WP_Error(
					'invalid_signature',
					__( 'Invalid request signature.', 'admin-site-enhancements' ),
					array( 'status' => 401 )
				);
			}
		} else {
			$raw_body = $request->get_body();
			$expected = hash_hmac( 'sha256', $raw_body, $settings['secret_key'] );
			if ( ! hash_equals( $expected, $signature ) ) {
				$this->log_invalid_signature_attempt( $request, $signature, $settings['secret_key'], 'raw', array(), strlen( (string) $raw_body ) );
				return new WP_Error(
					'invalid_signature',
					__( 'Invalid request signature.', 'admin-site-enhancements' ),
					array( 'status' => 401 )
				);
			}
		}

		return true;
	}

	/**
	 * Log non-secret diagnostics for a failed sync request signature.
	 *
	 * @param WP_REST_Request $request           REST request object.
	 * @param string          $signature         Request signature.
	 * @param string          $secret_key        Local sync secret key.
	 * @param string          $verification_mode Signature verification mode.
	 * @param array           $payload           Decoded JSON payload, when available.
	 * @param int|null        $raw_body_bytes    Raw body byte length for non-JSON requests.
	 * @return void
	 */
	private function log_invalid_signature_attempt( $request, $signature, $secret_key, $verification_mode, $payload = array(), $raw_body_bytes = null ) {
		$payload = is_array( $payload ) ? $payload : array();
		$sync_id = isset( $payload['sync_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $payload['sync_id'] ) : '';

		$content_type = $request->get_content_type();
		$content_type = isset( $content_type['value'] ) ? (string) $content_type['value'] : '';

		$details = array(
			'route'                 => method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '',
			'method'                => method_exists( $request, 'get_method' ) ? (string) $request->get_method() : '',
			'sync_id'               => $sync_id,
			'verification_mode'     => sanitize_key( (string) $verification_mode ),
			'content_type'          => sanitize_text_field( $content_type ),
			'payload_keys'          => array_values( array_map( 'sanitize_key', array_keys( $payload ) ) ),
			'secret_fingerprint'    => substr( hash( 'sha256', 'asenha-sync-secret|' . (string) $secret_key ), 0, 12 ),
			'signature_fingerprint' => substr( hash( 'sha256', (string) $signature ), 0, 12 ),
		);

		if ( null !== $raw_body_bytes ) {
			$details['raw_body_bytes'] = max( 0, (int) $raw_body_bytes );
		}

		$this->logger->log( 'sync', 'warning', __( 'Invalid sync request signature', 'admin-site-enhancements' ), $details );
	}

	/**
	 * Handle connection handshake
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_connect( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		$action = isset( $params['action'] ) ? sanitize_text_field( $params['action'] ) : '';
		if ( 'connect' !== $action ) {
			return new WP_Error( 'invalid_action', __( 'Invalid action.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		// HTTPS enforcement (skip for localhost).
		if ( ! is_ssl() && ! $this->helper->is_localhost() ) {
			return new WP_Error(
				'https_required',
				__( 'HTTPS is required for sync operations.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		// Rate limiting: max 10 connection attempts per 5 minutes per IP.
		$client_ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$rate_key   = 'asenha_sync_rate_' . md5( $client_ip );
		$attempts   = (int) get_transient( $rate_key );
		if ( $attempts >= 10 ) {
			return new WP_Error(
				'rate_limited',
				__( 'Too many connection attempts. Please try again later.', 'admin-site-enhancements' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $rate_key, $attempts + 1, 5 * MINUTE_IN_SECONDS );

		// Check permissions.
		if ( ! $settings['allow_pull'] && ! $settings['allow_push'] ) {
			return new WP_Error(
				'sync_disabled',
				__( 'Both Pull and Push are disabled on this site. Enable at least one in the Sync settings.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		global $wpdb;

		$upload_dir = wp_get_upload_dir();

		$ase_options              = get_option( ASENHA_SLUG_U, array() );
		$custom_content_types_on  = is_array( $ase_options ) && ! empty( $ase_options['custom_content_types'] );
		$posts_providers          = array();
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
			$posts_coordinator = new ASENHA_Site_Backup_Sync_Posts();
			foreach ( $posts_coordinator->get_provider_ids() as $provider_id ) {
				$posts_providers[ $provider_id ] = $posts_coordinator->get_provider_capabilities( $provider_id );
			}
		}

		return rest_ensure_response( array(
			'success'   => true,
			'site_info' => array(
				'site_url'            => get_site_url(),
				'home_url'            => get_home_url(),
				'abspath'             => ABSPATH,
				'wp_content'          => WP_CONTENT_DIR,
				'upload_dir'          => $upload_dir['basedir'],
				'table_prefix'        => $wpdb->prefix,
				'wp_version'          => get_bloginfo( 'version' ),
				'php_version'         => phpversion(),
				'charset'             => $wpdb->charset,
				'collate'             => $wpdb->collate,
				'allow_pull'          => (bool) $settings['allow_pull'],
				'allow_push'          => (bool) $settings['allow_push'],
				'post_max_size'       => $this->get_post_max_size(),
				'is_ssl'              => is_ssl(),
				'custom_content_types' => (bool) $custom_content_types_on,
				'posts_providers'    => $posts_providers,
			),
		) );
	}

	/**
	 * Handle disconnect / cleanup
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response Response.
	 */
	public function handle_disconnect( $request ) {
		$params  = $request->get_json_params();
		$sync_id = isset( $params['sync_id'] ) ? sanitize_text_field( $params['sync_id'] ) : '';

		if ( ! empty( $sync_id ) ) {
			$this->sync_db->rollback_temp_tables();
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Handle database tables list request
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_db_tables( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$tables = $this->sync_db->get_tables_with_info();
		return rest_ensure_response( array(
			'success' => true,
			'tables'  => $tables,
		) );
	}

	/**
	 * Handle database export chunk (used during Pull)
	 *
	 * The initiator requests rows from this site's database.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_db_export_chunk( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$table_name = isset( $params['table_name'] ) ? sanitize_text_field( $params['table_name'] ) : '';
		$offset     = isset( $params['offset'] ) ? absint( $params['offset'] ) : 0;
		$batch_size = isset( $params['batch_size'] ) ? absint( $params['batch_size'] ) : ASENHA_Site_Backup_Sync::DEFAULT_DB_BATCH_SIZE;

		if ( empty( $table_name ) ) {
			return new WP_Error( 'missing_table', __( 'Table name is required.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$replace_pairs = array();
		if ( ! empty( $params['replace_pairs'] ) && is_array( $params['replace_pairs'] ) ) {
			$replace_pairs = $params['replace_pairs'];
		}

		$post_types_filter_mode = isset( $params['post_types_filter_mode'] ) ? sanitize_key( $params['post_types_filter_mode'] ) : 'all';
		if ( ! in_array( $post_types_filter_mode, array( 'all', 'selected', 'except' ), true ) ) {
			$post_types_filter_mode = 'all';
		}

		$selected_post_types = array();
		if ( ! empty( $params['selected_post_types'] ) && is_array( $params['selected_post_types'] ) ) {
			$selected_post_types = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', $params['selected_post_types'] )
					)
				)
			);
		}

		$scoped_attachment_ids = array();
		if ( ! empty( $params['scoped_attachment_ids'] ) && is_array( $params['scoped_attachment_ids'] ) ) {
			$scoped_attachment_ids = array_values(
				array_unique(
					array_filter(
						array_map( 'intval', $params['scoped_attachment_ids'] ),
						function( $id ) { return $id > 0; }
					)
				)
			);
		}

		$asenha_cpt_defs_scope     = $this->parse_asenha_cpt_defs_scope_params( $params );
		$asenha_ctax_defs_scope    = $this->parse_asenha_ctax_defs_scope_params( $params );
		$asenha_cfgroup_defs_scope = $this->parse_asenha_cfgroup_defs_scope_params( $params );
		$provider_scope            = $this->parse_guided_posts_provider_scope( $params );
		$provider_check            = $this->validate_guided_posts_provider_request( $params, $provider_scope );
		if ( is_wp_error( $provider_check ) ) {
			return $provider_check;
		}

		$scoped_term_taxonomy_ids = $this->parse_positive_int_id_list( isset( $params['scoped_term_taxonomy_ids'] ) ? $params['scoped_term_taxonomy_ids'] : array() );
		$scoped_term_ids          = $this->parse_positive_int_id_list( isset( $params['scoped_term_ids'] ) ? $params['scoped_term_ids'] : array() );
		$this->sync_db->set_scoped_terms_active( ! empty( $params['scoped_terms_active'] ) );
		$this->sync_db->set_posts_destination_mode( isset( $params['posts_destination_mode'] ) ? $params['posts_destination_mode'] : 'replace' );
		$this->sync_db->set_posts_destination_author_id( isset( $params['posts_destination_author_id'] ) ? $params['posts_destination_author_id'] : 0 );

		// Keyset pagination handshake. The initiator can:
		//   - Pass `pk_column` empty on the first chunk: we auto-probe
		//     the table here and echo our choice back. The initiator
		//     then carries it across subsequent chunks.
		//   - Pass `pk_column` non-empty: trust the initiator's choice
		//     (validated below) and run keyset directly.
		// `last_pk` / `cached_total_rows` use null when missing so the
		// underlying export_table_chunk() falls back to its "first
		// chunk" logic (live count, no PK cursor).
		//
		// We deliberately avoid sanitize_key() here: it lowercases its
		// input and would silently break tables whose PK column is
		// defined in mixed/upper case (`ID`, etc.). The regex alone is
		// a sufficient safe-identifier check because the column name
		// is always backtick-wrapped on the SQL side.
		$pk_column_raw = isset( $params['pk_column'] ) ? trim( (string) $params['pk_column'] ) : '';
		$pk_column     = ( '' !== $pk_column_raw && preg_match( '/^[A-Za-z0-9_]+$/', $pk_column_raw ) ) ? $pk_column_raw : '';
		$last_pk   = ( isset( $params['last_pk'] ) && '' !== $params['last_pk'] && null !== $params['last_pk'] )
			? (int) $params['last_pk']
			: null;
		$cached_total_rows = ( isset( $params['cached_total_rows'] ) && '' !== $params['cached_total_rows'] && null !== $params['cached_total_rows'] )
			? (int) $params['cached_total_rows']
			: null;

		// Auto-probe on first chunk when the initiator did not pre-
		// negotiate a PK. Skipping the probe when last_pk is provided
		// avoids re-probing on every chunk after the handshake.
		if ( '' === $pk_column && null === $last_pk ) {
			$strategy = $this->sync_db->probe_chunking_strategy( $table_name );
			if ( 'keyset' === $strategy['mode'] ) {
				$pk_column = (string) $strategy['pk_column'];
			}
		}

		$result = $this->sync_db->export_table_chunk( $table_name, $offset, $batch_size, $replace_pairs, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $scoped_term_taxonomy_ids, $scoped_term_ids, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $pk_column, $last_pk, $cached_total_rows, $provider_scope );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array(
			'success'       => true,
			'statements'    => $result['statements'],
			'has_more'      => $result['has_more'],
			'next_offset'   => $result['next_offset'],
			// New keyset fields. Older initiators that don't read these
			// continue to use OFFSET via `next_offset`.
			'next_last_pk'  => isset( $result['next_last_pk'] ) ? $result['next_last_pk'] : null,
			'pk_column'     => isset( $result['pk_column'] ) ? (string) $result['pk_column'] : '',
			'rows_in_chunk' => $result['rows_in_chunk'],
			'total_rows'    => isset( $result['total_rows'] ) ? (int) $result['total_rows'] : 0,
		) );
	}

	/**
	 * Handle database import chunk (used during Push)
	 *
	 * The initiator sends SQL statements to insert into temp tables on this site.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_db_import_chunk( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$statements   = isset( $params['statements'] ) ? $params['statements'] : array();
		$table_name   = isset( $params['table_name'] ) ? sanitize_text_field( $params['table_name'] ) : '';
		$short_name   = isset( $params['short_name'] ) ? sanitize_text_field( $params['short_name'] ) : '';
		$create_table = isset( $params['create_table'] ) ? (bool) $params['create_table'] : false;
		$table_schema = isset( $params['table_schema'] ) ? $params['table_schema'] : '';

		if ( empty( $table_name ) ) {
			return new WP_Error( 'missing_table', __( 'Table name is required.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		if ( ! is_array( $statements ) ) {
			return new WP_Error( 'invalid_statements', __( 'Statements must be an array.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		// Backwards-compat: older source builds won't send `short_name`. If so,
		// derive a best-effort short name by stripping the leading identifier
		// segment (e.g. `wp_`, `iwp888c_`) from the full source table name. If
		// the source and target share the same prefix, the downstream logic
		// behaves identically to the legacy code path.
		if ( '' === $short_name && '' !== $table_name ) {
			$short_name = preg_replace( '/^[a-zA-Z0-9]+_/', '', $table_name );
			if ( ! is_string( $short_name ) || '' === $short_name ) {
				$short_name = $table_name;
			}
		}

		$result = $this->sync_db->import_chunk_to_temp( $table_name, $statements, $create_table, $table_schema, $short_name );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array(
			'success'       => true,
			'rows_imported' => $result['rows_imported'],
		) );
	}

	/**
	 * Handle database finalize (atomic table swap)
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_db_finalize( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		// Continuation call: the source passes back a `finalize_id` returned
		// from a previous call. Execute one more step window and return
		// progress info. This is the common case for every iteration after
		// the first one in the source's polling loop.
		$finalize_id = isset( $params['finalize_id'] ) ? preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $params['finalize_id'] ) : '';
		if ( '' !== $finalize_id ) {
			$progress = $this->sync_db->execute_finalize_step_window( $finalize_id );
			if ( is_wp_error( $progress ) ) {
				return $progress;
			}

			return rest_ensure_response( array_merge(
				array(
					'success'     => true,
					'finalize_id' => $finalize_id,
				),
				$progress
			) );
		}

		$preserve_options = isset( $params['preserve_options'] ) ? (array) $params['preserve_options'] : array( 'active_plugins' );
		$post_types_filter_mode = isset( $params['post_types_filter_mode'] ) ? sanitize_key( $params['post_types_filter_mode'] ) : 'all';
		if ( ! in_array( $post_types_filter_mode, array( 'all', 'selected', 'except' ), true ) ) {
			$post_types_filter_mode = 'all';
		}

		$selected_post_types = array();
		if ( ! empty( $params['selected_post_types'] ) && is_array( $params['selected_post_types'] ) ) {
			$selected_post_types = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', $params['selected_post_types'] )
					)
				)
			);
		}

		$scoped_attachment_ids = array();
		if ( ! empty( $params['scoped_attachment_ids'] ) && is_array( $params['scoped_attachment_ids'] ) ) {
			$scoped_attachment_ids = array_values(
				array_unique(
					array_filter(
						array_map( 'intval', $params['scoped_attachment_ids'] ),
						function( $id ) { return $id > 0; }
					)
				)
			);
		}

		$asenha_cpt_defs_scope     = $this->parse_asenha_cpt_defs_scope_params( $params );
		$asenha_ctax_defs_scope    = $this->parse_asenha_ctax_defs_scope_params( $params );
		$asenha_cfgroup_defs_scope = $this->parse_asenha_cfgroup_defs_scope_params( $params );
		$provider_scope            = $this->parse_guided_posts_provider_scope( $params );
		$provider_check            = $this->validate_guided_posts_provider_request( $params, $provider_scope );
		if ( is_wp_error( $provider_check ) ) {
			return $provider_check;
		}

		$scoped_term_taxonomy_ids = $this->parse_positive_int_id_list( isset( $params['scoped_term_taxonomy_ids'] ) ? $params['scoped_term_taxonomy_ids'] : array() );
		$scoped_term_ids          = $this->parse_positive_int_id_list( isset( $params['scoped_term_ids'] ) ? $params['scoped_term_ids'] : array() );
		$this->sync_db->set_scoped_terms_active( ! empty( $params['scoped_terms_active'] ) );
		$this->sync_db->set_posts_destination_mode( isset( $params['posts_destination_mode'] ) ? $params['posts_destination_mode'] : 'replace' );
		$this->sync_db->set_posts_destination_author_id( isset( $params['posts_destination_author_id'] ) ? $params['posts_destination_author_id'] : 0 );

		// First call: build the finalize plan and return the id so the source
		// can poll via subsequent calls. Running no steps here keeps the
		// initial request cheap and avoids mixing "build plan" and "run work"
		// in a single response, which makes the protocol easier to reason
		// about on both sides.
		$plan = $this->sync_db->build_finalize_plan( array(
			'preserve_options'          => $preserve_options,
			'post_types_filter_mode'    => $post_types_filter_mode,
			'selected_post_types'       => $selected_post_types,
			'scoped_attachment_ids'     => $scoped_attachment_ids,
			'asenha_cpt_defs_scope'     => $asenha_cpt_defs_scope,
			'scoped_term_taxonomy_ids'  => $scoped_term_taxonomy_ids,
			'scoped_term_ids'           => $scoped_term_ids,
			'scoped_terms_active'       => ! empty( $params['scoped_terms_active'] ),
			'asenha_ctax_defs_scope'    => $asenha_ctax_defs_scope,
			'asenha_cfgroup_defs_scope' => $asenha_cfgroup_defs_scope,
			'provider_scope'            => $provider_scope,
		) );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		return rest_ensure_response( array(
			'success'         => true,
			'finalize_id'     => $plan['finalize_id'],
			'total_steps'     => (int) $plan['total_steps'],
			'completed_steps' => 0,
			'remaining_steps' => (int) $plan['total_steps'],
			'tables_swapped'  => 0,
			'done'            => false,
		) );
	}

	/**
	 * Handle database rollback (drop temp tables)
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response Response.
	 */
	public function handle_db_rollback( $request ) {
		$this->raise_request_limits();

		$cleanup_result = $this->sync_db->rollback_temp_tables( true );
		if ( is_wp_error( $cleanup_result ) ) {
			return $cleanup_result;
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Validate permission for the admin-triggered orphan cleanup endpoint
	 *
	 * Requires both the `manage_options` capability AND a valid WP nonce.
	 * This endpoint can drop tables on the target site, so we lock it to
	 * an authenticated admin session on that site.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return bool|WP_Error True if authorized, WP_Error otherwise.
	 */
	public function validate_admin_cleanup_permission( $request ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You are not allowed to run the orphan-tables cleanup.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( empty( $nonce ) || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'invalid_nonce',
				__( 'Invalid nonce for orphan-tables cleanup.', 'admin-site-enhancements' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle the admin-triggered orphan-tables cleanup action
	 *
	 * Accepts JSON body parameters:
	 * - `confirm`             (bool)   Must be `true` to actually drop tables. Otherwise dry-run.
	 * - `source_prefix_hint`  (string) Optional. Restrict cleanup to this prefix (e.g. `wp_`).
	 * - `dry_run`             (bool)   Optional. Default true. When true, only return the list.
	 *
	 * Response body always contains the `orphans` list of candidate tables,
	 * a `dropped` count, and the effective `dry_run` flag.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response Response.
	 */
	public function handle_db_cleanup_orphans( $request ) {
		$this->raise_request_limits();

		$params             = $request->get_json_params();
		$confirm            = isset( $params['confirm'] ) ? (bool) $params['confirm'] : false;
		$source_prefix_hint = isset( $params['source_prefix_hint'] ) ? sanitize_text_field( (string) $params['source_prefix_hint'] ) : '';
		$dry_run            = isset( $params['dry_run'] ) ? (bool) $params['dry_run'] : true;

		// Safety gate: the broader "drop source-prefixed originals" path only
		// fires when the caller sent confirm=true AND dry_run=false.
		$summary = $this->sync_db->cleanup_orphan_source_prefixed_tables( $confirm, $source_prefix_hint, $dry_run );

		// Also always refresh the sync-temp cleanup (drops any `sync_*` left
		// behind) as part of the same admin action, mirroring the existing
		// rollback endpoint's behaviour.
		if ( $confirm && ! $dry_run ) {
			$summary['temp_tables_dropped'] = $this->sync_db->rollback_temp_tables();
		} else {
			$summary['temp_tables_dropped'] = 0;
		}

		return rest_ensure_response( array(
			'success' => true,
			'summary' => $summary,
		) );
	}

	/**
	 * Parse ASE Custom Post Type Definitions scope params from a REST request body.
	 *
	 * Accepts `asenha_cpt_defs_mode` (allowlist `all|selected|except`) and
	 * `selected_asenha_cpt_slugs` (array of sanitized cpt_key slugs). Returns
	 * a normalized array with keys `mode` and `selected_slugs` that is safe
	 * to forward to the DB helpers.
	 *
	 * @param array $params Decoded request params.
	 * @return array{mode:string,selected_slugs:array<int,string>}
	 */
	private function parse_asenha_cpt_defs_scope_params( $params ) {
		$mode = 'all';
		if ( isset( $params['asenha_cpt_defs_mode'] ) ) {
			$raw_mode = sanitize_key( (string) $params['asenha_cpt_defs_mode'] );
			if ( in_array( $raw_mode, array( 'all', 'selected', 'except' ), true ) ) {
				$mode = $raw_mode;
			}
		}

		$selected_slugs = array();
		if ( ! empty( $params['selected_asenha_cpt_slugs'] ) && is_array( $params['selected_asenha_cpt_slugs'] ) ) {
			$selected_slugs = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', $params['selected_asenha_cpt_slugs'] )
					)
				)
			);
		}

		return array(
			'mode'           => $mode,
			'selected_slugs' => $selected_slugs,
		);
	}

	/**
	 * Parse ASE Custom Taxonomy Definitions scope params from a REST request body.
	 *
	 * Accepts `asenha_ctax_defs_mode` (allowlist `all|selected|except`) and
	 * `selected_asenha_ctax_slugs` (array of sanitized ctax_key slugs). Returns
	 * a normalized array with keys `mode` and `selected_slugs` that is safe
	 * to forward to the DB helpers.
	 *
	 * @param array $params Decoded request params.
	 * @return array{mode:string,selected_slugs:array<int,string>}
	 */
	private function parse_asenha_ctax_defs_scope_params( $params ) {
		$mode = 'all';
		if ( isset( $params['asenha_ctax_defs_mode'] ) ) {
			$raw_mode = sanitize_key( (string) $params['asenha_ctax_defs_mode'] );
			if ( in_array( $raw_mode, array( 'all', 'selected', 'except' ), true ) ) {
				$mode = $raw_mode;
			}
		}

		$selected_slugs = array();
		if ( ! empty( $params['selected_asenha_ctax_slugs'] ) && is_array( $params['selected_asenha_ctax_slugs'] ) ) {
			$selected_slugs = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', $params['selected_asenha_ctax_slugs'] )
					)
				)
			);
		}

		return array(
			'mode'           => $mode,
			'selected_slugs' => $selected_slugs,
		);
	}

	/**
	 * Parse ASE Custom Field Group Definitions scope params from a REST request body.
	 *
	 * Accepts `asenha_cfgroup_defs_mode` (allowlist `all|selected|except`) and
	 * `selected_asenha_cfgroup_slugs` (array of sanitized asenha_cfgroup
	 * post_name slugs). Returns a normalized array with keys `mode` and
	 * `selected_slugs` that is safe to forward to the DB helpers.
	 *
	 * @param array $params Decoded request params.
	 * @return array{mode:string,selected_slugs:array<int,string>}
	 */
	private function parse_asenha_cfgroup_defs_scope_params( $params ) {
		$mode = 'all';
		if ( isset( $params['asenha_cfgroup_defs_mode'] ) ) {
			$raw_mode = sanitize_key( (string) $params['asenha_cfgroup_defs_mode'] );
			if ( in_array( $raw_mode, array( 'all', 'selected', 'except' ), true ) ) {
				$mode = $raw_mode;
			}
		}

		$selected_slugs = array();
		if ( ! empty( $params['selected_asenha_cfgroup_slugs'] ) && is_array( $params['selected_asenha_cfgroup_slugs'] ) ) {
			$selected_slugs = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', $params['selected_asenha_cfgroup_slugs'] )
					)
				)
			);
		}

		return array(
			'mode'           => $mode,
			'selected_slugs' => $selected_slugs,
		);
	}

	/**
	 * Parse the provider-owned ACF scope sent with a guided database request.
	 *
	 * The payload is already authenticated by the signed REST request, but
	 * still receives a strict shape/identifier normalization before it reaches
	 * SQL generation.
	 *
	 * @param array $params Decoded request params.
	 * @return array
	 */
	private function parse_guided_posts_provider_scope( $params ) {
		$provider = isset( $params['posts_provider'] ) ? sanitize_key( (string) $params['posts_provider'] ) : '';
		if ( 'wordpress_core' === $provider ) {
			$raw_scope = isset( $params['provider_scope'] ) && is_array( $params['provider_scope'] ) ? $params['provider_scope'] : array();
			$result    = array(
				'provider'              => 'wordpress_core',
				'definition_post_types' => array(),
				'contributors'          => array(),
				'ase_cct_required'      => ! empty( $raw_scope['ase_cct_required'] ),
				'invalid_contributors'  => array(),
				'invalid_scope'        => array_key_exists( 'provider_scope', $params ) && ! is_array( $params['provider_scope'] ),
			);
			if ( array_key_exists( 'contributors', $raw_scope ) && ! is_array( $raw_scope['contributors'] ) ) {
				$result['invalid_scope'] = true;
			}
			$raw_contributors = isset( $raw_scope['contributors'] ) && is_array( $raw_scope['contributors'] ) ? $raw_scope['contributors'] : array();
			foreach ( $raw_contributors as $contributor_id => $contributor_scope ) {
				$contributor_id = sanitize_key( $contributor_id );
				if ( ! in_array( $contributor_id, array( 'acf', 'meta_box' ), true ) || ! is_array( $contributor_scope ) ) {
					$result['invalid_contributors'][] = $contributor_id;
					continue;
				}
				if ( array_key_exists( 'content_post_types', $contributor_scope ) && ! is_array( $contributor_scope['content_post_types'] ) ) {
					$result['invalid_scope'] = true;
					continue;
				}
				$fragment = $this->parse_guided_posts_provider_scope(
					array(
						'posts_provider' => $contributor_id,
						'provider_scope' => $contributor_scope,
					)
				);
				$fragment['content_post_types'] = isset( $contributor_scope['content_post_types'] ) && is_array( $contributor_scope['content_post_types'] )
					? array_values( array_unique( array_filter( array_map( 'sanitize_key', $contributor_scope['content_post_types'] ) ) ) )
					: array();
				$result['contributors'][ $contributor_id ] = $fragment;
				foreach ( isset( $fragment['definition_post_types'] ) && is_array( $fragment['definition_post_types'] ) ? $fragment['definition_post_types'] : array() as $post_type => $keys ) {
					$post_type = sanitize_key( $post_type );
					if ( '' === $post_type ) {
						continue;
					}
					$result['definition_post_types'][ $post_type ] = array_values(
						array_unique(
							array_merge(
								isset( $result['definition_post_types'][ $post_type ] ) ? $result['definition_post_types'][ $post_type ] : array(),
								array_filter( array_map( 'sanitize_key', (array) $keys ) )
							)
						)
					);
				}
			}
			return $result;
		}
		if ( ! in_array( $provider, array( 'acf', 'meta_box' ), true ) ) {
			return array();
		}

		$raw = isset( $params['provider_scope'] ) && is_array( $params['provider_scope'] ) ? $params['provider_scope'] : array();
		$result = array(
			'provider'              => $provider,
			'definition_post_types' => array(),
			'field_types'           => array(),
			'field_names'           => array(),
			'field_names_by_key'    => array(),
			'requires_pro'          => 'acf' === $provider && ! empty( $raw['requires_pro'] ),
			'required_pro_field_types' => array(),
			'requires_aio'          => 'meta_box' === $provider && ! empty( $raw['requires_aio'] ),
			'required_extensions'   => array(),
			'required_field_types'  => array(),
			'field_schema'          => array(),
			'excluded_post_types'   => array(),
			'definition_counts'     => array(),
		);

		$raw_definition_types = isset( $raw['definition_post_types'] ) && is_array( $raw['definition_post_types'] ) ? $raw['definition_post_types'] : array();
		foreach ( $raw_definition_types as $post_type => $keys ) {
			$post_type = sanitize_key( $post_type );
			$allowed_definition_types = 'meta_box' === $provider
				? array( 'meta-box', 'mb-post-type', 'mb-taxonomy' )
				: array( 'acf-post-type', 'acf-taxonomy', 'acf-field-group', 'acf-field' );
			if ( '' === $post_type || ! in_array( $post_type, $allowed_definition_types, true ) ) {
				continue;
			}
			$result['definition_post_types'][ $post_type ] = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', (array) $keys )
					)
				)
			);
		}

		$field_categories = 'meta_box' === $provider
			? array( 'media', 'taxonomy', 'taxonomy_advanced', 'relationship' )
			: array( 'media', 'taxonomy', 'relationship' );
		foreach ( $field_categories as $category ) {
			$result['field_names'][ $category ] = array_values(
				array_unique(
					array_filter(
						array_map(
							'sanitize_key',
							isset( $raw['field_names'][ $category ] ) ? (array) $raw['field_names'][ $category ] : array()
						)
					)
				)
			);
		}
		foreach ( isset( $raw['field_types'] ) && is_array( $raw['field_types'] ) ? $raw['field_types'] : array() as $key => $type ) {
			$key  = sanitize_key( $key );
			$type = sanitize_key( $type );
			if ( '' !== $key && '' !== $type ) {
				$result['field_types'][ $key ] = $type;
			}
		}
		foreach ( isset( $raw['field_names_by_key'] ) && is_array( $raw['field_names_by_key'] ) ? $raw['field_names_by_key'] : array() as $key => $name ) {
			$key  = sanitize_key( $key );
			$name = sanitize_key( $name );
			if ( '' !== $key && '' !== $name ) {
				$result['field_names_by_key'][ $key ] = $name;
			}
		}
		$result['required_pro_field_types'] = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) ( isset( $raw['required_pro_field_types'] ) ? $raw['required_pro_field_types'] : array() ) )
				)
			)
		);
		if ( 'meta_box' === $provider ) {
			$result['required_extensions'] = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', (array) ( isset( $raw['required_extensions'] ) ? $raw['required_extensions'] : array() ) )
					)
				)
			);
			$result['required_field_types'] = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', (array) ( isset( $raw['required_field_types'] ) ? $raw['required_field_types'] : array() ) )
					)
				)
			);
			$result['excluded_post_types'] = array( 'mb-relationship', 'mb-settings-page' );
			$result['definition_counts']   = isset( $raw['definition_counts'] ) && is_array( $raw['definition_counts'] ) ? array_map( 'absint', $raw['definition_counts'] ) : array();
			$result['field_schema']        = $this->normalize_meta_box_field_schema_for_transport( isset( $raw['field_schema'] ) ? $raw['field_schema'] : array() );
		}

		return $result;
	}

	/**
	 * Normalize the nested Meta Box field schema accepted by database workers.
	 *
	 * @param mixed $schema Raw field schema.
	 * @param int   $depth Recursion depth.
	 * @return array
	 */
	private function normalize_meta_box_field_schema_for_transport( $schema, $depth = 0 ) {
		if ( $depth > 20 || ! is_array( $schema ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $schema as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id   = sanitize_key( isset( $field['id'] ) ? $field['id'] : $key );
			$type = sanitize_key( isset( $field['type'] ) ? $field['type'] : '' );
			if ( '' === $id || '' === $type ) {
				continue;
			}
			$normalized[ $id ] = array(
				'id'                => $id,
				'type'              => $type,
				'clone'             => ! empty( $field['clone'] ),
				'clone_as_multiple' => ! empty( $field['clone_as_multiple'] ),
				'multiple'          => ! empty( $field['multiple'] ),
				'save_field'        => ! isset( $field['save_field'] ) || ! empty( $field['save_field'] ),
				'storage_type'      => sanitize_key( isset( $field['storage_type'] ) ? $field['storage_type'] : '' ),
				'taxonomy'          => array_values(
					array_unique(
						array_filter(
							array_map( 'sanitize_key', (array) ( isset( $field['taxonomy'] ) ? $field['taxonomy'] : array() ) )
						)
					)
				),
				'fields'            => $this->normalize_meta_box_field_schema_for_transport( isset( $field['fields'] ) ? $field['fields'] : array(), $depth + 1 ),
				'contains_media'    => ! empty( $field['contains_media'] ),
				'contains_taxonomy_advanced' => ! empty( $field['contains_taxonomy_advanced'] ),
				'contains_relationship' => ! empty( $field['contains_relationship'] ),
			);
		}

		return $normalized;
	}

	/**
	 * Re-check provider availability on the receiving site.
	 *
	 * The initiator performs the same check during the start handshake. The
	 * REST destination repeats it so a stale signed request cannot silently
	 * import a Meta Box definition into a site that cannot register it.
	 *
	 * @param array $params         Decoded request params.
	 * @param array $provider_scope Normalized provider scope.
	 * @return true|WP_Error
	 */
	private function validate_guided_posts_provider_request( $params, $provider_scope ) {
		$provider_id = isset( $params['posts_provider'] ) ? sanitize_key( (string) $params['posts_provider'] ) : '';
		if ( 'wordpress_core' === $provider_id ) {
			if ( ! empty( $provider_scope['invalid_scope'] ) ) {
				return new WP_Error(
					'posts_provider_invalid_scope',
					__( 'The WordPress Core scope has an invalid shape.', 'admin-site-enhancements' )
				);
			}
			if ( ! empty( $provider_scope['invalid_contributors'] ) ) {
				return new WP_Error(
					'posts_provider_invalid_contributor',
					__( 'The WordPress Core scope contains an unsupported attached-field provider.', 'admin-site-enhancements' )
				);
			}
			$selected_core_types = isset( $params['content_post_types'] ) && is_array( $params['content_post_types'] )
				? $params['content_post_types']
				: ( isset( $params['selected_post_types'] ) && is_array( $params['selected_post_types'] ) ? $params['selected_post_types'] : array() );
			$selected_core_types = array_values(
				array_unique(
					array_intersect(
						array_filter( array_map( 'sanitize_key', $selected_core_types ) ),
						array( 'post', 'page' )
					)
				)
			);
			foreach ( isset( $provider_scope['contributors'] ) && is_array( $provider_scope['contributors'] ) ? $provider_scope['contributors'] : array() as $contributor_scope ) {
				$contributor_post_types = isset( $contributor_scope['content_post_types'] ) && is_array( $contributor_scope['content_post_types'] )
					? array_values(
						array_unique(
							array_filter(
								array_map( 'sanitize_key', $contributor_scope['content_post_types'] )
							)
						)
					)
					: array();
				if ( ! empty( $selected_core_types ) && ! empty( array_diff( $contributor_post_types, $selected_core_types ) ) ) {
					return new WP_Error(
						'posts_provider_invalid_type',
						__( 'An attached-field contribution is outside the selected WordPress Core post types.', 'admin-site-enhancements' )
					);
				}
			}
			if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
				return new WP_Error(
					'posts_provider_unavailable',
					__( 'The selected Posts provider is not available on the destination site.', 'admin-site-enhancements' )
				);
			}
			$coordinator  = new ASENHA_Site_Backup_Sync_Posts();
			$capabilities = $coordinator->get_provider_capabilities( $provider_id );
			$destination  = array( 'wordpress_core' => $capabilities );
			$ase_options  = get_option( ASENHA_SLUG_U, array() );
			$destination['custom_content_types'] = is_array( $ase_options ) && ! empty( $ase_options['custom_content_types'] );
			$check = $coordinator->validate_destination_capabilities(
				$provider_id,
				array(
					'provider'       => $provider_id,
					'definitions'    => array(
						'cfgroup' => ! empty( $provider_scope['ase_cct_required'] ) ? array( 'attached' ) : array(),
						'ctax'    => array(),
					),
					'provider_scope' => $provider_scope,
				),
				$destination
			);
			return $check;
		}
		if ( ! in_array( $provider_id, array( 'acf', 'meta_box' ), true ) ) {
			return true;
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
			return new WP_Error(
				'posts_provider_unavailable',
				__( 'The selected Posts provider is not available on the destination site.', 'admin-site-enhancements' )
			);
		}

		$coordinator  = new ASENHA_Site_Backup_Sync_Posts();
		$capabilities = $coordinator->get_provider_capabilities( $provider_id );
		$scope        = array(
			'provider'        => $provider_id,
			'provider_scope'  => is_array( $provider_scope ) ? $provider_scope : array(),
		);
		$check = $coordinator->validate_destination_capabilities(
			$provider_id,
			$scope,
			array( $provider_id => $capabilities )
		);
		return $check;
	}

	/**
	 * Normalize an arbitrary request parameter into a deduped list of positive
	 * integer IDs. Used by the db/export-chunk and db/finalize handlers to
	 * sanitize the new scoped_term_taxonomy_ids / scoped_term_ids payloads
	 * before they reach the DB scoping helpers.
	 *
	 * @param mixed $raw Raw request value (array or scalar).
	 * @return int[] Sanitized positive integer IDs.
	 */
	private function parse_positive_int_id_list( $raw ) {
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return array();
		}

		return array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $raw ),
					function( $id ) {
						return $id > 0;
					}
				)
			)
		);
	}

	/**
	 * Normalize a source-to-destination attachment ID map received by a
	 * provider media-repair request.
	 *
	 * @param mixed $raw Raw attachment map.
	 * @return array<string,int> Sanitized attachment ID map.
	 */
	private function parse_guided_posts_attachment_id_map( $raw ) {
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return array();
		}

		$map = array();
		foreach ( $raw as $source_id => $destination_id ) {
			$source_id      = absint( $source_id );
			$destination_id = absint( $destination_id );
			if ( $source_id <= 0 || $destination_id <= 0 ) {
				continue;
			}
			$map[ (string) $source_id ] = $destination_id;
		}

		return $map;
	}

	/**
	 * Handle file scope items list request (themes/plugins)
	 *
	 * Returns lightweight metadata for selector UIs.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_items( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] && ! $settings['allow_push'] ) {
			return new WP_Error( 'sync_disabled', __( 'Sync is disabled on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$scopes = isset( $params['scopes'] ) ? (array) $params['scopes'] : array( 'themes', 'plugins', 'posts', 'posts_providers' );
		$scopes = array_values( array_unique( array_map( 'sanitize_key', $scopes ) ) );

		$response = array(
			'success'          => true,
			'themes'           => array(),
			'plugins'          => array(),
			'posts'            => array(),
			'posts_providers'  => array(),
		);

		if ( in_array( 'posts', $scopes, true ) && class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
			$posts_coordinator = new ASENHA_Site_Backup_Sync_Posts();
			$posts_inventory   = $posts_coordinator->get_inventory();
			if ( ! is_wp_error( $posts_inventory ) && is_array( $posts_inventory ) && isset( $posts_inventory['items'] ) ) {
				$response['posts'] = array_values( (array) $posts_inventory['items'] );
				$response['posts_providers'] = isset( $posts_inventory['providers'] ) && is_array( $posts_inventory['providers'] ) ? $posts_inventory['providers'] : array();
			}
		}

		if ( in_array( 'themes', $scopes, true ) ) {
			$themes     = wp_get_themes();
			$stylesheet = get_stylesheet();
			$template   = get_template();
			$theme_list = array();

			foreach ( $themes as $slug => $theme ) {
				$slug = sanitize_text_field( (string) $slug );
				if ( '' === $slug ) {
					continue;
				}

				$name = '';
				if ( is_object( $theme ) && method_exists( $theme, 'get' ) ) {
					$name = (string) $theme->get( 'Name' );
				}
				if ( '' === $name ) {
					$name = $slug;
				}

				$theme_list[] = array(
					'slug'   => $slug,
					'name'   => sanitize_text_field( $name ),
					'active' => ( $slug === $stylesheet || $slug === $template ),
				);
			}

			usort(
				$theme_list,
				function( $a, $b ) {
					$an = isset( $a['name'] ) ? (string) $a['name'] : '';
					$bn = isset( $b['name'] ) ? (string) $b['name'] : '';
					return strcasecmp( $an, $bn );
				}
			);

			$response['themes'] = $theme_list;
		}

		if ( in_array( 'plugins', $scopes, true ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$installed_plugins = get_plugins();
			$active_plugins    = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
			$network_active    = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
			$active_set        = array_fill_keys( array_merge( $active_plugins, array_map( 'strval', $network_active ) ), true );
			$plugin_by_slug    = array();

			foreach ( (array) $installed_plugins as $plugin_file => $plugin_data ) {
				$plugin_file = sanitize_text_field( (string) $plugin_file );
				if ( '' === $plugin_file ) {
					continue;
				}

				$parts = explode( '/', $plugin_file );
				$slug  = sanitize_text_field( (string) $parts[0] );
				if ( '' === $slug ) {
					continue;
				}

				$name = '';
				if ( is_array( $plugin_data ) && isset( $plugin_data['Name'] ) ) {
					$name = sanitize_text_field( (string) $plugin_data['Name'] );
				}
				if ( '' === $name ) {
					$name = $slug;
				}

				$is_active = isset( $active_set[ $plugin_file ] );
				if ( isset( $plugin_by_slug[ $slug ] ) ) {
					if ( $is_active ) {
						$plugin_by_slug[ $slug ]['active'] = true;
					}
					continue;
				}

				$plugin_by_slug[ $slug ] = array(
					'slug'   => $slug,
					'name'   => $name,
					'active' => $is_active,
				);
			}

			$plugin_list = array_values( $plugin_by_slug );
			usort(
				$plugin_list,
				function( $a, $b ) {
					$an = isset( $a['name'] ) ? (string) $a['name'] : '';
					$bn = isset( $b['name'] ) ? (string) $b['name'] : '';
					return strcasecmp( $an, $bn );
				}
			);

			$response['plugins'] = $plugin_list;
		}

		return rest_ensure_response( $response );
	}

	/**
	 * Handle wp-content children listing request used by Sync manual selection tree.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_wp_content_children( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] && ! $settings['allow_push'] ) {
			return new WP_Error( 'sync_disabled', __( 'Sync is disabled on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$rel_dir = isset( $params['path'] ) ? sanitize_text_field( (string) $params['path'] ) : '';
		$offset  = isset( $params['offset'] ) ? absint( $params['offset'] ) : 0;
		$limit   = isset( $params['limit'] ) ? absint( $params['limit'] ) : 200;
		$limit   = max( 1, min( 500, $limit ) );

		$payload = $this->get_sync_wp_content_children_payload( $rel_dir, $offset, $limit );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		return rest_ensure_response(
			array_merge(
				array(
					'success' => true,
				),
				$payload
			)
		);
	}

	/**
	 * Build sync-aware wp-content children payload.
	 *
	 * Rules:
	 * - themes/plugins are handled by dedicated scopes, so mark them always excluded.
	 * - uploads is selectable, but media-library year-based paths under uploads are excluded.
	 * - backup/progress dirs and file-handler exclusions are always excluded.
	 * - asenha-storage-* is excluded unless the include-storage setting is enabled.
	 *
	 * @param string $rel_dir Relative directory under wp-content.
	 * @param int    $offset  Pagination offset.
	 * @param int    $limit   Pagination limit.
	 * @return array|WP_Error
	 */
	private function get_sync_wp_content_children_payload( $rel_dir, $offset, $limit ) {
		$templates = new ASENHA_Site_Backup_Templates();
		$rel_dir   = $templates->normalize_wp_content_rel_path( $rel_dir );
		$rel_dir   = trim( (string) $rel_dir, '/' );

		$base_real = realpath( WP_CONTENT_DIR );
		if ( false === $base_real ) {
			return new WP_Error( 'wp_content_missing', __( 'wp-content directory not found.', 'admin-site-enhancements' ), array( 'status' => 500 ) );
		}
		$base_real = rtrim( wp_normalize_path( $base_real ), '/' );

		$abs = $base_real;
		if ( '' !== $rel_dir ) {
			$abs = $base_real . '/' . $rel_dir;
		}

		$abs_real = realpath( $abs );
		if ( false === $abs_real ) {
			return new WP_Error( 'directory_not_found', __( 'Directory not found.', 'admin-site-enhancements' ), array( 'status' => 404 ) );
		}
		$abs_real = rtrim( wp_normalize_path( $abs_real ), '/' );
		if ( 0 !== strpos( $abs_real, $base_real ) ) {
			return new WP_Error( 'invalid_directory', __( 'Invalid directory.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$file_handler      = new ASENHA_Site_Backup_File_Handler();
		$excluded_dirs     = array_values(
			array_filter(
				array_map( 'strtolower', (array) $file_handler->get_excluded_directories() ),
				function( $dir ) {
					return 'uploads' !== (string) $dir;
				}
			)
		);
		$excluded_basenames = (array) $file_handler->get_excluded_files();
		$backup_prefix     = strtolower( (string) $this->helper->get_backup_dir_prefix() );

		$dirs  = array();
		$files = array();

		try {
			$iterator = new DirectoryIterator( $abs_real );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}

				$name = $entry->getFilename();
				if ( '' === $name ) {
					continue;
				}

				// Hidden files/dirs are not shown and are treated as excluded by backup rules.
				if ( 0 === strpos( $name, '.' ) ) {
					continue;
				}

				$is_dir  = $entry->isDir();
				$is_file = $entry->isFile();
				if ( ! $is_dir && ! $is_file ) {
					continue;
				}

				$child_rel = ( '' === $rel_dir ) ? $name : ( $rel_dir . '/' . $name );
				$child_rel = str_replace( '\\', '/', $child_rel );
				$segments  = explode( '/', strtolower( $child_rel ) );
				$first_seg = isset( $segments[0] ) ? (string) $segments[0] : '';

				$always_excluded = false;
				$reason          = '';

				if ( in_array( $first_seg, array( 'themes', 'plugins' ), true ) ) {
					$always_excluded = true;
					$reason          = __( 'Handled by dedicated sync scope.', 'admin-site-enhancements' );
				}

				if ( ! $always_excluded && $this->is_sync_wp_content_media_library_rel_path( $child_rel ) ) {
					$always_excluded = true;
					$reason          = __( 'Managed by Media Library sync scope.', 'admin-site-enhancements' );
				}

				if ( $is_dir ) {
					$lower_name = strtolower( $name );
					if ( ! $always_excluded && 'cache' === $lower_name ) {
						if ( ASENHA_Site_Backup_File_Handler::is_reserved_wp_content_cache_tree_path( $child_rel ) ) {
							$always_excluded = true;
							$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
						}
					} elseif ( ! $always_excluded && 'upgrade' === $lower_name ) {
						if ( ASENHA_Site_Backup_File_Handler::is_reserved_wp_content_upgrade_tree_path( $child_rel ) ) {
							$always_excluded = true;
							$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
						}
					} elseif ( ! $always_excluded && in_array( $lower_name, $excluded_dirs, true ) ) {
						$always_excluded = true;
						$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
					}

					if ( ! $always_excluded && '' !== $backup_prefix && 0 === strpos( $first_seg, $backup_prefix ) ) {
						$always_excluded = true;
						$reason          = __( 'Backups directory is always excluded.', 'admin-site-enhancements' );
					}

					if ( ! $always_excluded && function_exists( 'asenha_site_backup_should_exclude_wp_content_storage' ) && asenha_site_backup_should_exclude_wp_content_storage( $child_rel ) ) {
						$always_excluded = true;
						$reason          = __( 'Storage directory is excluded by backup settings.', 'admin-site-enhancements' );
					}
				} elseif ( $is_file ) {
					if ( ! $always_excluded && in_array( $name, $excluded_basenames, true ) ) {
						$always_excluded = true;
						$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
					}

					if ( ! $always_excluded && '' !== $backup_prefix && 0 === strpos( $first_seg, $backup_prefix ) ) {
						$always_excluded = true;
						$reason          = __( 'Backups directory is always excluded.', 'admin-site-enhancements' );
					}

					if ( ! $always_excluded && function_exists( 'asenha_site_backup_should_exclude_wp_content_storage' ) && asenha_site_backup_should_exclude_wp_content_storage( $child_rel ) ) {
						$always_excluded = true;
						$reason          = __( 'Storage directory is excluded by backup settings.', 'admin-site-enhancements' );
					}
				}

				$item = array(
					'name'            => $name,
					'rel_path'        => $child_rel,
					'type'            => $is_dir ? 'dir' : 'file',
					'always_excluded' => $always_excluded,
					'reason'          => $reason,
				);

				if ( $is_dir ) {
					$item['has_children'] = true; // Best effort, children are lazy-loaded by UI.
					$dirs[]               = $item;
				} else {
					$item['has_children'] = false;
					$files[]              = $item;
				}
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'scan_failed', $e->getMessage(), array( 'status' => 500 ) );
		}

		usort(
			$dirs,
			function( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);
		usort(
			$files,
			function( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		$all   = array_merge( $dirs, $files );
		$total = count( $all );
		$slice = array_slice( $all, $offset, $limit );
		$next  = $offset + count( $slice );

		return array(
			'path'     => $rel_dir,
			'offset'   => $offset,
			'limit'    => $limit,
			'total'    => $total,
			'has_more' => $next < $total,
			'items'    => $slice,
		);
	}

	/**
	 * Determine whether a wp-content relative path belongs to Media Library layout.
	 *
	 * This marks uploads year-based trees (uploads/YYYY/...) as media-library-managed.
	 *
	 * @param string $rel_path wp-content relative path.
	 * @return bool
	 */
	private function is_sync_wp_content_media_library_rel_path( $rel_path ) {
		$rel_path = str_replace( '\\', '/', (string) $rel_path );
		$rel_path = trim( $rel_path, '/' );
		if ( '' === $rel_path ) {
			return false;
		}

		$parts = explode( '/', $rel_path );
		if ( ! isset( $parts[0] ) || 'uploads' !== strtolower( (string) $parts[0] ) ) {
			return false;
		}

		if ( ! isset( $parts[1] ) ) {
			return false;
		}

		return ( 1 === preg_match( '/^\d{4}$/', (string) $parts[1] ) );
	}

	/**
	 * Handle file manifest request
	 *
	 * Scans the filesystem for every requested scope and returns a file
	 * metadata manifest the initiator site uses to compute the transfer
	 * delta. For large sites (10k+ files) this is the heaviest read-only
	 * endpoint in the sync API, so we:
	 *
	 * 1. Raise PHP time/memory limits up front so a stock `max_execution_time`
	 *    ceiling does not fatally abort the scan.
	 * 2. Register a shutdown guard that converts any remaining fatal error
	 *    (out-of-memory, SIGALRM on shared hosts, etc.) into a clean JSON 503
	 *    with a `manifest_scan_failed` code so the initiator can retry with
	 *    exponential backoff instead of receiving the HTML "critical error"
	 *    page and failing the whole sync.
	 * 3. Cache the response in a per-sync transient so worker respawns on the
	 *    initiator side do not force the remote to rescan thousands of files
	 *    every time `push_files()` / `pull_files()` re-enters.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_manifest( $request ) {
		$this->raise_request_limits();

		// Shutdown guard: if the scan fatals after we have already started
		// writing response output - or before headers have been sent - emit
		// a retryable JSON 503 instead of WP's HTML fatal-error template so
		// the initiator can recover via its retry loop.
		$fatal_guard_active = true;
		register_shutdown_function( function () use ( &$fatal_guard_active ) {
			if ( ! $fatal_guard_active ) {
				return;
			}
			$err = error_get_last();
			if ( ! $err || ! in_array( $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
				return;
			}
			if ( ! headers_sent() ) {
				status_header( 503 );
				@header( 'Content-Type: application/json; charset=utf-8' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			echo wp_json_encode( array(
				'code'    => 'manifest_scan_failed',
				'message' => __( 'Remote manifest scan exceeded PHP limits. Retry in smaller steps.', 'admin-site-enhancements' ),
				'data'    => array(
					'status'    => 503,
					'retryable' => true,
				),
			) );
		} );

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] && ! $settings['allow_push'] ) {
			$fatal_guard_active = false;
			return new WP_Error( 'sync_disabled', __( 'Sync is disabled on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$scopes  = isset( $params['scopes'] ) ? (array) $params['scopes'] : array( 'media' );
		$filters = isset( $params['filters'] ) ? (array) $params['filters'] : array();

		// Accept an optional sync_id so worker respawns on the initiator
		// side can reuse a cached manifest instead of forcing a fresh scan
		// every time. Sanitize to match the server-wide sync_id shape.
		$sync_id = isset( $params['sync_id'] ) ? (string) $params['sync_id'] : '';
		$sync_id = preg_replace( '/[^A-Za-z0-9_-]/', '', $sync_id );

		// Cleanup mode: the initiator calls this endpoint with cleanup=true
		// after its files phase completes (or the sync is cancelled) so the
		// remote drops every cached manifest transient keyed to this sync_id
		// in one shot. Returns immediately without doing a scan. Hardcoding
		// cleanup here (instead of adding a new REST route) reuses the
		// existing permission callback and keeps the API surface minimal.
		if ( ! empty( $params['cleanup'] ) && '' !== $sync_id ) {
			$deleted = $this->delete_manifest_cache_for_sync( $sync_id );
			$fatal_guard_active = false;
			return rest_ensure_response( array(
				'success' => true,
				'deleted' => (int) $deleted,
			) );
		}

		// Explicit "give me a fresh scan" override for troubleshooting or
		// when the caller knows the filesystem has changed mid-sync.
		$force_fresh = ! empty( $params['fresh'] );

		// Opt-in compact wire shape: shrinks JSON by ~40% by using short
		// keys (p/s/h/c) for every file entry. Drops peak memory during
		// `wp_json_encode()` on very large manifests.
		$compact = ! empty( $params['compact'] );

		$cache_key = '';
		if ( '' !== $sync_id ) {
			// Key the cache by sync_id + a stable hash of the scope+filter
			// selection + the wire shape so compact and full-key callers
			// don't cross-contaminate. Keeping the prefix uniform makes
			// bulk cleanup on sync completion easy.
			$cache_key = 'asenha_sync_manifest_' . $sync_id . '_' . md5( (string) wp_json_encode( array( $scopes, $filters, $compact ) ) );

			if ( ! $force_fresh ) {
				$cached = get_transient( $cache_key );
				if ( is_array( $cached ) && isset( $cached['manifest'] ) ) {
					$fatal_guard_active = false;
					return rest_ensure_response( $cached );
				}
			}
		}

		$manifest = $this->sync_files->generate_manifest( $scopes, $filters );
		if ( is_wp_error( $manifest ) ) {
			$fatal_guard_active = false;
			return $manifest;
		}

		$wire_files = $compact
			? $this->sync_files->convert_manifest_to_compact( $manifest['files'] )
			: $manifest['files'];

		$response_payload = array(
			'success'    => true,
			'manifest'   => $wire_files,
			'total_size' => $manifest['total_size'],
			'file_count' => $manifest['file_count'],
			'compact'    => (bool) $compact,
			'cached'     => false,
		);

		// Persist the scan for the lifetime of the sync so subsequent
		// respawns short-circuit to the transient branch above.
		if ( '' !== $cache_key ) {
			$cacheable              = $response_payload;
			$cacheable['cached']    = true;
			set_transient( $cache_key, $cacheable, HOUR_IN_SECONDS );
		}

		$fatal_guard_active = false;
		return rest_ensure_response( $response_payload );
	}

	/**
	 * Resolve the set of attachment IDs and uploads-relative file paths that
	 * are referenced by a set of posts matching a given post-types filter.
	 *
	 * Used by pull-direction sync when the media mode is "used_by_posts" so
	 * that the destination site can ask the source site which attachments to
	 * pull and restrict both the file manifest and the attachment DB scope
	 * accordingly.
	 *
	 * Expected JSON body:
	 *   {
	 *     "post_types_filter_mode": "selected" | "except",
	 *     "selected_post_types":    ["post", "page", ...]
	 *   }
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_resolve_media_scope( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		// This endpoint is only meaningful for the pull direction, where the
		// destination site asks the source site (this site) to discover the
		// attachment set. Push-direction resolution happens locally and does
		// not call this endpoint.
		if ( empty( $settings['allow_pull'] ) ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$mode = isset( $params['post_types_filter_mode'] ) ? sanitize_key( (string) $params['post_types_filter_mode'] ) : 'selected';
		if ( ! in_array( $mode, array( 'selected', 'except' ), true ) ) {
			return new WP_Error( 'invalid_mode', __( 'Invalid post-types filter mode.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$selected = isset( $params['selected_post_types'] ) ? (array) $params['selected_post_types'] : array();
		$selected = array_values( array_filter( array_map( 'sanitize_key', $selected ) ) );

		$resolver = new ASENHA_Site_Backup_Sync_Scoped_Media();
		$result   = $resolver->resolve_for_post_types( $mode, $selected );

		$attachment_ids = isset( $result['attachment_ids'] ) ? array_values( array_map( 'intval', (array) $result['attachment_ids'] ) ) : array();
		$relative_paths = isset( $result['relative_paths'] ) ? array_values( array_map( 'strval', (array) $result['relative_paths'] ) ) : array();

		// Defense-in-depth: strip any path that slips through containing
		// traversal or absolute-path indicators, even though the resolver is
		// already supposed to reject them in normalize_uploads_relative_path().
		$relative_paths = array_values(
			array_filter(
				$relative_paths,
				function( $path ) {
					$path = (string) $path;
					if ( '' === $path ) {
						return false;
					}
					if ( false !== strpos( $path, '..' ) ) {
						return false;
					}
					if ( 0 === strpos( $path, '/' ) ) {
						return false;
					}
					if ( preg_match( '#^[a-zA-Z]:#', $path ) ) {
						return false;
					}
					return true;
				}
			)
		);

		// Do not leak internal post IDs list back to the destination; they are
		// only useful locally during resolution.
		return rest_ensure_response( array(
			'success'          => true,
			'attachment_ids'   => $attachment_ids,
			'relative_paths'   => $relative_paths,
			'attachment_count' => isset( $result['attachment_count'] ) ? (int) $result['attachment_count'] : count( $attachment_ids ),
		) );
	}

	/**
	 * Handle scoped-terms discovery request.
	 *
	 * Called by the destination site during a pull sync to ask this (source)
	 * site which term_taxonomy rows, terms, and term-image attachments should
	 * travel with the scoped posts. Uses the same HMAC auth as the scoped-media
	 * endpoint, and respects the `allow_pull` permission flag for the same
	 * reason (this endpoint is only meaningful to the pulling destination).
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_resolve_terms_scope( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( empty( $settings['allow_pull'] ) ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$post_types_mode = isset( $params['post_types_filter_mode'] ) ? sanitize_key( (string) $params['post_types_filter_mode'] ) : 'selected';
		if ( ! in_array( $post_types_mode, array( 'selected', 'except' ), true ) ) {
			return new WP_Error( 'invalid_mode', __( 'Invalid post-types filter mode.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$selected_post_types = isset( $params['selected_post_types'] ) ? (array) $params['selected_post_types'] : array();
		$selected_post_types = array_values( array_filter( array_map( 'sanitize_key', $selected_post_types ) ) );

		$taxonomies_mode = isset( $params['taxonomies_filter_mode'] ) ? sanitize_key( (string) $params['taxonomies_filter_mode'] ) : 'all';
		if ( ! in_array( $taxonomies_mode, array( 'all', 'selected', 'except' ), true ) ) {
			$taxonomies_mode = 'all';
		}

		$selected_taxonomies = isset( $params['selected_taxonomies'] ) ? (array) $params['selected_taxonomies'] : array();
		$selected_taxonomies = array_values( array_filter( array_map( 'sanitize_key', $selected_taxonomies ) ) );

		// Defense-in-depth: validate slugs exist as registered taxonomies on the
		// source site. Unknown slugs are dropped silently so the caller doesn't
		// get a confusing 400 when only a subset is known.
		$selected_taxonomies = array_values(
			array_filter(
				$selected_taxonomies,
				function( $slug ) {
					return get_taxonomy( $slug ) ? true : false;
				}
			)
		);

		// Collapse to 'all' when selected/except has nothing left after filtering.
		if ( 'all' !== $taxonomies_mode && empty( $selected_taxonomies ) ) {
			$taxonomies_mode = 'all';
		}

		$resolver = new ASENHA_Site_Backup_Sync_Scoped_Terms();
		$result   = $resolver->resolve_for_scope(
			$post_types_mode,
			$selected_post_types,
			array(),
			array(),
			$taxonomies_mode,
			$selected_taxonomies
		);

		$term_taxonomy_ids         = isset( $result['term_taxonomy_ids'] ) ? array_values( array_map( 'intval', (array) $result['term_taxonomy_ids'] ) ) : array();
		$term_ids                  = isset( $result['term_ids'] ) ? array_values( array_map( 'intval', (array) $result['term_ids'] ) ) : array();
		$term_image_attachment_ids = isset( $result['term_image_attachment_ids'] ) ? array_values( array_map( 'intval', (array) $result['term_image_attachment_ids'] ) ) : array();
		$taxonomy_slugs            = isset( $result['taxonomy_slugs'] ) ? array_values( array_map( 'sanitize_key', (array) $result['taxonomy_slugs'] ) ) : array();
		$counts                    = isset( $result['counts'] ) && is_array( $result['counts'] ) ? $result['counts'] : array();

		return rest_ensure_response( array(
			'success'                   => true,
			'term_taxonomy_ids'         => $term_taxonomy_ids,
			'term_ids'                  => $term_ids,
			'term_image_attachment_ids' => $term_image_attachment_ids,
			'taxonomy_slugs'            => $taxonomy_slugs,
			'counts'                    => $counts,
		) );
	}

	/**
	 * Handle authenticated guided Posts dependency preview.
	 *
	 * This is a source-side discovery endpoint for pull operations. It uses the
	 * same provider coordinator as local push discovery. Browser previews receive
	 * summary counts, while the authenticated server-to-server start request may
	 * request the complete graph for the resumable worker.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_resolve_posts_scope( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();
		if ( empty( $settings['allow_pull'] ) ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$provider_id        = isset( $params['provider'] ) ? sanitize_key( (string) $params['provider'] ) : 'ase_cct';
		$selected_post_types = isset( $params['selected_post_types'] ) ? (array) $params['selected_post_types'] : array();
		$selected_post_types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $selected_post_types ) ) ) );
		$sync_id             = isset( $params['sync_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $params['sync_id'] ) : '';

		if ( empty( $selected_post_types ) ) {
			return new WP_Error( 'posts_scope_empty', __( 'Select at least one post type from the active Posts provider.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
			return new WP_Error( 'posts_provider_unavailable', __( 'Guided Posts sync is not available on this source site.', 'admin-site-enhancements' ), array( 'status' => 501 ) );
		}

		$coordinator     = new ASENHA_Site_Backup_Sync_Posts();
		$include_details = array_key_exists( 'include_details', (array) $params ) && ! empty( $params['include_details'] );
		$scope            = $coordinator->resolve_scope( $selected_post_types, $sync_id, $provider_id, $include_details );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'scope'   => $include_details ? $scope : $coordinator->get_transport_summary( $scope ),
			)
		);
	}

	/**
	 * Repair provider-owned media references after a push.
	 *
	 * Pushes write the destination database and register destination
	 * attachment posts remotely. The destination therefore owns the
	 * source-to-destination attachment ID map and must repair provider values
	 * on this site, rather than the push initiator repairing its own rows.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_repair_posts_media( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();
		if ( empty( $settings['allow_push'] ) ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$provider_id = isset( $params['posts_provider'] ) ? sanitize_key( (string) $params['posts_provider'] ) : '';
		if ( ! in_array( $provider_id, array( 'acf', 'meta_box', 'wordpress_core' ), true ) ) {
			return new WP_Error( 'posts_provider_invalid', __( 'The selected Posts provider cannot repair media references.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$selected_post_types = isset( $params['content_post_types'] ) && is_array( $params['content_post_types'] )
			? $params['content_post_types']
			: ( isset( $params['selected_post_types'] ) && is_array( $params['selected_post_types'] ) ? $params['selected_post_types'] : array() );
		$selected_post_types = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', $selected_post_types )
				)
			)
		);
		if ( empty( $selected_post_types ) ) {
			return new WP_Error( 'posts_scope_empty', __( 'At least one content post type is required for media repair.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}
		if ( 'wordpress_core' === $provider_id && ! empty( array_diff( $selected_post_types, array( 'post', 'page' ) ) ) ) {
			return new WP_Error(
				'posts_provider_invalid_type',
				__( 'WordPress Core media repair only supports the built-in Post and Page post types.', 'admin-site-enhancements' ),
				array( 'status' => 400 )
			);
		}

		$provider_scope = $this->parse_guided_posts_provider_scope( $params );
		$provider_check = $this->validate_guided_posts_provider_request( $params, $provider_scope );
		if ( is_wp_error( $provider_check ) ) {
			return $provider_check;
		}

		$scope = array(
			'version'             => 1,
			'provider'            => $provider_id,
			'selected_post_types' => $selected_post_types,
			'content_post_types'  => $selected_post_types,
			'provider_scope'      => $provider_scope,
		);
		$attachment_id_map = $this->parse_guided_posts_attachment_id_map(
			isset( $params['attachment_id_map'] ) ? $params['attachment_id_map'] : array()
		);

		$coordinator = new ASENHA_Site_Backup_Sync_Posts();
		$repair      = $coordinator->repair_media_references( $provider_id, $scope, $attachment_id_map );
		if ( is_wp_error( $repair ) ) {
			return $repair;
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'repair'  => is_array( $repair ) ? $repair : array(),
			)
		);
	}

	/**
	 * Handle source attachment record request for media file paths.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_attachment_records( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$scope = isset( $params['scope'] ) ? sanitize_key( $params['scope'] ) : 'media';
		if ( 'media' !== $scope ) {
			return new WP_Error( 'invalid_scope', __( 'Attachment records are only available for media scope.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$file_paths = isset( $params['file_paths'] ) ? (array) $params['file_paths'] : array();
		if ( empty( $file_paths ) ) {
			return rest_ensure_response( array(
				'success' => true,
				'records' => array(),
			) );
		}

		$records = $this->sync_files->get_media_attachment_records( $file_paths );
		if ( is_wp_error( $records ) ) {
			return $records;
		}

		return rest_ensure_response( array(
			'success' => true,
			'records' => $records,
		) );
	}

	/**
	 * Handle file batch download (used during Pull)
	 *
	 * Packs requested files into a binary envelope and streams them back.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_batch( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_pull'] ) {
			return new WP_Error( 'pull_disabled', __( 'Pull is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$file_paths = isset( $params['file_paths'] ) ? (array) $params['file_paths'] : array();
		$scope      = isset( $params['scope'] ) ? sanitize_text_field( $params['scope'] ) : 'media';

		if ( empty( $file_paths ) ) {
			return new WP_Error( 'no_files', __( 'No files requested.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$payload = $this->sync_files->pack_files_for_transfer( $file_paths, $scope );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		// Stream the binary payload directly.
		$response = new WP_REST_Response();
		$response->set_status( 200 );
		$response->set_headers( array(
			'Content-Type'   => 'application/octet-stream',
			'Content-Length' => strlen( $payload ),
			'X-ASE-Files'    => count( $file_paths ),
		) );

		// We need to output the raw binary payload, so we hook into the serve step.
		add_filter( 'rest_pre_serve_request', function( $served, $result ) use ( $payload ) {
			echo $payload; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return true;
		}, 10, 2 );

		return $response;
	}

	/**
	 * Handle file batch receive (used during Push)
	 *
	 * Receives a binary envelope of files and writes them to disk.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_receive_batch( $request ) {
		$this->raise_request_limits();

		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$scope    = $request->get_header( 'X-ASE-Scope' );
		$scope    = ! empty( $scope ) ? sanitize_text_field( $scope ) : 'media';
		$sync_id  = $request->get_header( 'X-ASE-Sync-ID' );
		$sync_id  = sanitize_text_field( (string) $sync_id );
		$sync_id  = preg_replace( '/[^A-Za-z0-9_-]/', '', $sync_id );
		$raw_body = $request->get_body();

		if ( empty( $raw_body ) ) {
			return new WP_Error( 'empty_payload', __( 'Empty file payload.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		// Chunked large-file mode: the source indicates chunk transfers via
		// `X-ASE-Append`. In chunked mode the envelope holds only a slice
		// of the final file, so we append-stream into a sibling `.part`
		// file and only rename the sealed file into place when the source
		// flags `X-ASE-File-Complete: 1` on the final chunk. This keeps
		// large plugin files atomic end-to-end across many requests.
		$append_header         = $request->get_header( 'X-ASE-Append' );
		$file_complete_header  = $request->get_header( 'X-ASE-File-Complete' );
		$is_chunked_mode       = ( '' !== (string) $append_header && null !== $append_header );
		$is_append_chunk       = ( '1' === (string) $append_header );
		$is_final_chunk        = ( '1' === (string) $file_complete_header );

		if ( $is_chunked_mode ) {
			$result = $this->sync_files->append_chunk_to_staged_file( $raw_body, $scope, $sync_id, $is_append_chunk, $is_final_chunk );
		} else {
			$result = $this->sync_files->unpack_and_write_files( $raw_body, $scope, $sync_id );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Plugin-boundary reset: when the source flags this batch as the
		// last for a given plugin, flush OPcache once so no downstream
		// request can execute a mixed old/new opcode graph for that plugin.
		$is_plugin_boundary = ( '1' === (string) $request->get_header( 'X-ASE-Plugin-Boundary' ) );
		if ( 'plugins' === $scope && $is_plugin_boundary && function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Manifest scan is transient-cached per sync_id on Push targets. Writes
		// mutate the filesystem — drop cache so the next initiator manifest
		// request rescans instead of recomputing delta against stale metadata
		// (fixes runaway replays under high-compat bounded workers).
		if ( '' !== $sync_id ) {
			$this->delete_manifest_cache_for_sync( $sync_id );
		}

		return rest_ensure_response( array(
			'success'       => true,
			'files_written' => isset( $result['files_written'] ) ? (int) $result['files_written'] : 0,
			'bytes_written' => isset( $result['bytes_written'] ) ? (int) $result['bytes_written'] : 0,
		) );
	}

	/**
	 * Handle attachment record apply request on destination.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_apply_attachment_records( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$scope = isset( $params['scope'] ) ? sanitize_key( $params['scope'] ) : 'media';
		if ( 'media' !== $scope ) {
			return new WP_Error( 'invalid_scope', __( 'Attachment registration is only available for media scope.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$file_paths       = isset( $params['file_paths'] ) ? (array) $params['file_paths'] : array();
		$records          = isset( $params['records'] ) && is_array( $params['records'] ) ? $params['records'] : array();
		$register_missing = ! isset( $params['register_missing'] ) ? true : ! empty( $params['register_missing'] );

		if ( empty( $file_paths ) ) {
			return rest_ensure_response( array(
				'success' => true,
				'result'  => array(
					'processed' => 0,
				),
			) );
		}

		$result = $this->sync_files->apply_media_attachment_records( $file_paths, $records, $register_missing );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array(
			'success' => true,
			'result'  => $result,
		) );
	}

	/**
	 * Handle file delete batch
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_files_delete_batch( $request ) {
		$this->raise_request_limits();

		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$file_paths = isset( $params['file_paths'] ) ? (array) $params['file_paths'] : array();
		$scope      = isset( $params['scope'] ) ? sanitize_text_field( $params['scope'] ) : 'media';

		if ( empty( $file_paths ) ) {
			return rest_ensure_response( array( 'success' => true, 'files_deleted' => 0 ) );
		}

		$result = $this->sync_files->delete_files( $file_paths, $scope );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array(
			'success'       => true,
			'files_deleted' => $result['files_deleted'],
		) );
	}

	/**
	 * Handle progress request
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response Response.
	 */
	/**
	 * Search destination users for the guided Posts author picker.
	 *
	 * Returns display name and login only. Email addresses are omitted.
	 * A user_id limits the result to that one account so the caller can
	 * confirm the chosen author still exists.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function handle_sync_users_search( $request ) {
		$params  = $request->get_json_params();
		$search  = isset( $params['search'] ) ? sanitize_text_field( (string) $params['search'] ) : '';
		$user_id = isset( $params['user_id'] ) ? absint( $params['user_id'] ) : 0;

		return rest_ensure_response( array(
			'success' => true,
			'users'   => self::search_sync_destination_users( $search, $user_id ),
		) );
	}

	/**
	 * Search users on the current site for a guided Posts destination author.
	 *
	 * @param string $search  Display name or login fragment. Ignored when $user_id is set.
	 * @param int    $user_id Exact user ID to confirm. Zero searches instead.
	 * @return array[] List of { id: int, text: string }.
	 */
	public static function search_sync_destination_users( $search, $user_id = 0 ) {
		$user_id = absint( $user_id );
		$search  = sanitize_text_field( (string) $search );
		$args    = array(
			'number'  => 20,
			'orderby' => 'display_name',
			'order'   => 'ASC',
			'fields'  => array( 'ID', 'display_name', 'user_login' ),
		);

		if ( $user_id > 0 ) {
			$args['include'] = array( $user_id );
			$args['number']  = 1;
		} elseif ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'display_name' );
		}

		$query = new WP_User_Query( $args );
		$users = array();
		foreach ( (array) $query->get_results() as $user ) {
			$id = isset( $user->ID ) ? absint( $user->ID ) : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$login   = isset( $user->user_login ) ? (string) $user->user_login : '';
			$display = isset( $user->display_name ) ? (string) $user->display_name : '';
			if ( '' === $display ) {
				$display = $login;
			}
			$users[] = array(
				'id'   => $id,
				'text' => $display . ' (' . $login . ')',
			);
		}

		return $users;
	}

	public function handle_progress( $request ) {
		$params  = $request->get_json_params();
		$sync_id = isset( $params['sync_id'] ) ? sanitize_text_field( $params['sync_id'] ) : '';

		if ( empty( $sync_id ) ) {
			return rest_ensure_response( array( 'success' => false, 'message' => __( 'Sync ID required.', 'admin-site-enhancements' ) ) );
		}

		$progress = $this->sync->read_public_progress( $sync_id );
		if ( false === $progress ) {
			return rest_ensure_response( array( 'success' => false, 'message' => __( 'No progress data found.', 'admin-site-enhancements' ) ) );
		}

		return rest_ensure_response( array(
			'success'  => true,
			'progress' => $progress,
		) );
	}

	/**
	 * Handle end-of-files-phase OPcache reset request
	 *
	 * Belt-and-braces endpoint that calls `opcache_reset()` once the
	 * files phase has fully drained on the source side. Complements the
	 * per-file `opcache_invalidate()` and per-plugin-boundary
	 * `opcache_reset()` by guaranteeing the destination's opcode cache
	 * is coherent with disk before the post-sync phase runs any of the
	 * just-written plugin/theme code.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response        Response with reset status.
	 */
	public function handle_opcache_reset( $request ) {
		unset( $request );

		$was_reset = false;
		if ( function_exists( 'opcache_reset' ) ) {
			$was_reset = (bool) @opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		return rest_ensure_response( array(
			'success' => true,
			'reset'   => $was_reset,
			'enabled' => function_exists( 'opcache_reset' ),
		) );
	}

	/**
	 * Start destination plugin quarantine for a push sync.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_plugins_quarantine_start( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$sync_id = isset( $params['sync_id'] ) ? $this->sanitize_sync_id( $params['sync_id'] ) : '';
		if ( '' === $sync_id ) {
			return new WP_Error( 'missing_sync_id', __( 'Sync ID is required.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$state = $this->get_plugin_quarantine_state( $sync_id );
		if ( ! empty( $state['quarantined'] ) ) {
			$guard_result = $this->install_plugin_quarantine_guard(
				$sync_id,
				isset( $state['quarantine_active_plugins'] ) ? $this->sanitize_plugin_list( $state['quarantine_active_plugins'] ) : array(),
				isset( $state['quarantine_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['quarantine_sitewide_plugins'] ) : array()
			);
			if ( is_wp_error( $guard_result ) ) {
				return $guard_result;
			}

			return rest_ensure_response( array(
				'success'         => true,
				'quarantined'     => true,
				'already'         => true,
				'guard_installed' => true,
				'active'          => isset( $state['quarantine_active_plugins'] ) ? $state['quarantine_active_plugins'] : array(),
				'sitewide'        => isset( $state['quarantine_sitewide_plugins'] ) ? $state['quarantine_sitewide_plugins'] : array(),
			) );
		}

		$current_active   = $this->sanitize_plugin_list( $this->get_raw_active_plugins_option() );
		$current_sitewide = $this->sanitize_sitewide_plugin_map( $this->get_raw_active_sitewide_plugins_option() );
		$self_plugins     = $this->get_self_plugin_basenames();
		$quarantine       = $this->build_quarantine_plugin_state( $self_plugins, $current_active, $current_sitewide );
		$intended_active  = isset( $params['source_active_plugins'] ) ? $this->sanitize_plugin_list( $params['source_active_plugins'] ) : array();
		$intended_sitewide = isset( $params['source_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $params['source_sitewide_plugins'] ) : array();

		update_option( 'active_plugins', $quarantine['active_plugins'] );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $quarantine['sitewide_plugins'] );
		}
		wp_cache_flush();

		$state = array(
			'sync_id'                    => $sync_id,
			'created_at'                 => time(),
			'updated_at'                 => time(),
			'quarantined'                => true,
			'db_completed'               => false,
			'released'                   => false,
			'target_active_plugins'      => $current_active,
			'target_sitewide_plugins'    => $current_sitewide,
			'quarantine_active_plugins'  => $quarantine['active_plugins'],
			'quarantine_sitewide_plugins' => $quarantine['sitewide_plugins'],
			'intended_active_plugins'    => $intended_active,
			'intended_sitewide_plugins'  => $intended_sitewide,
		);
		$this->save_plugin_quarantine_state( $sync_id, $state );

		$guard_result = $this->install_plugin_quarantine_guard( $sync_id, $quarantine['active_plugins'], $quarantine['sitewide_plugins'] );
		if ( is_wp_error( $guard_result ) ) {
			update_option( 'active_plugins', $current_active );
			if ( is_multisite() ) {
				update_site_option( 'active_sitewide_plugins', $current_sitewide );
			}
			wp_cache_flush();

			$state['quarantined']            = false;
			$state['quarantine_guard_error'] = $guard_result->get_error_message();
			$this->save_plugin_quarantine_state( $sync_id, $state );
			return $guard_result;
		}

		return rest_ensure_response( array(
			'success'             => true,
			'quarantined'         => true,
			'guard_installed'     => true,
			'active'              => $quarantine['active_plugins'],
			'sitewide'            => $quarantine['sitewide_plugins'],
			'intended_active'     => $intended_active,
			'intended_sitewide'   => $intended_sitewide,
			'deactivated_count'   => max( 0, count( $current_active ) + count( $current_sitewide ) - count( $quarantine['active_plugins'] ) - count( $quarantine['sitewide_plugins'] ) ),
		) );
	}

	/**
	 * Finish plugin quarantine by applying the source active-plugin state.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_plugins_quarantine_finish( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$sync_id = isset( $params['sync_id'] ) ? $this->sanitize_sync_id( $params['sync_id'] ) : '';
		if ( '' === $sync_id ) {
			return new WP_Error( 'missing_sync_id', __( 'Sync ID is required.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$state = $this->get_plugin_quarantine_state( $sync_id );
		if ( empty( $state ) ) {
			return rest_ensure_response( array(
				'success' => true,
				'released' => false,
				'skipped' => true,
				'message' => __( 'Plugin quarantine state was not found.', 'admin-site-enhancements' ),
			) );
		}

		$intended_active = isset( $params['source_active_plugins'] )
			? $this->sanitize_plugin_list( $params['source_active_plugins'] )
			: ( isset( $state['intended_active_plugins'] ) ? $this->sanitize_plugin_list( $state['intended_active_plugins'] ) : array() );
		$intended_sitewide = isset( $params['source_sitewide_plugins'] )
			? $this->sanitize_sitewide_plugin_map( $params['source_sitewide_plugins'] )
			: ( isset( $state['intended_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['intended_sitewide_plugins'] ) : array() );

		$intended_active   = $this->filter_existing_plugin_list( $intended_active );
		$intended_sitewide = $this->filter_existing_sitewide_plugin_map( $intended_sitewide );
		$this->ensure_self_plugin_present( $intended_active, $intended_sitewide );

		update_option( 'active_plugins', $intended_active );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $intended_sitewide );
		}
		$this->disable_plugin_quarantine_guard_state();
		wp_cache_flush();

		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$verify_after = ! isset( $params['verify_after'] ) || ! empty( $params['verify_after'] );
		$verify_error = $verify_after ? $this->verify_current_plugin_bootstrap() : '';

		$state['updated_at']                = time();
		$state['db_completed']              = true;
		$state['release_attempted']         = true;
		$state['released_active_plugins']   = $intended_active;
		$state['released_sitewide_plugins'] = $intended_sitewide;

		if ( '' !== $verify_error ) {
			$state['released']      = false;
			$state['release_error'] = $verify_error;
			update_option( 'active_plugins', isset( $state['quarantine_active_plugins'] ) ? $this->sanitize_plugin_list( $state['quarantine_active_plugins'] ) : $this->get_self_plugin_basenames() );
			if ( is_multisite() ) {
				update_site_option( 'active_sitewide_plugins', isset( $state['quarantine_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['quarantine_sitewide_plugins'] ) : array() );
			}
			$guard_result = $this->install_plugin_quarantine_guard(
				$sync_id,
				isset( $state['quarantine_active_plugins'] ) ? $this->sanitize_plugin_list( $state['quarantine_active_plugins'] ) : $this->get_self_plugin_basenames(),
				isset( $state['quarantine_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['quarantine_sitewide_plugins'] ) : array()
			);
			if ( is_wp_error( $guard_result ) ) {
				$state['quarantine_guard_error'] = $guard_result->get_error_message();
			}
			wp_cache_flush();
			$this->save_plugin_quarantine_state( $sync_id, $state );

			return rest_ensure_response( array(
				'success'       => true,
				'released'      => false,
				'quarantined'   => true,
				'guard_active'  => ! is_wp_error( $guard_result ),
				'error'         => $verify_error,
				'active'        => $this->get_raw_active_plugins_option(),
				'sitewide'      => $this->get_raw_active_sitewide_plugins_option(),
			) );
		}

		$state['released'] = true;
		$state['quarantined'] = false;
		$this->remove_plugin_quarantine_guard();
		$this->save_plugin_quarantine_state( $sync_id, $state );

		return rest_ensure_response( array(
			'success'     => true,
			'released'    => true,
			'quarantined' => false,
			'active'      => $intended_active,
			'sitewide'    => $intended_sitewide,
		) );
	}

	/**
	 * Restore the target's pre-sync plugin state when sync fails before DB commit.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function handle_plugins_quarantine_restore( $request ) {
		$params   = $request->get_json_params();
		$settings = $this->sync->get_settings();

		if ( ! $settings['allow_push'] ) {
			return new WP_Error( 'push_disabled', __( 'Push is not allowed on this site.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$sync_id = isset( $params['sync_id'] ) ? $this->sanitize_sync_id( $params['sync_id'] ) : '';
		if ( '' === $sync_id ) {
			return new WP_Error( 'missing_sync_id', __( 'Sync ID is required.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		$state = $this->get_plugin_quarantine_state( $sync_id );
		if ( empty( $state ) ) {
			return rest_ensure_response( array( 'success' => true, 'restored' => false, 'skipped' => true ) );
		}

		$force = ! empty( $params['force'] );
		$keep_quarantined = ! empty( $params['keep_quarantined'] );
		if ( $keep_quarantined && ! $force ) {
			$state['updated_at']        = time();
			$state['kept_quarantined']  = true;
			$state['restore_deferred']  = true;
			$state['restore_deferred_reason'] = isset( $params['reason'] ) ? sanitize_text_field( wp_unslash( $params['reason'] ) ) : 'plugin_files_touched';
			$guard_result = $this->install_plugin_quarantine_guard(
				$sync_id,
				isset( $state['quarantine_active_plugins'] ) ? $this->sanitize_plugin_list( $state['quarantine_active_plugins'] ) : $this->get_self_plugin_basenames(),
				isset( $state['quarantine_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['quarantine_sitewide_plugins'] ) : array()
			);
			if ( is_wp_error( $guard_result ) ) {
				$state['quarantine_guard_error'] = $guard_result->get_error_message();
			}
			$this->save_plugin_quarantine_state( $sync_id, $state );

			return rest_ensure_response( array(
				'success'            => true,
				'restored'           => false,
				'kept_quarantined'   => true,
				'guard_active'       => ! is_wp_error( $guard_result ),
				'message'            => __( 'Plugin files were already modified; keeping plugin quarantine active.', 'admin-site-enhancements' ),
			) );
		}

		if ( ! empty( $state['db_completed'] ) && ! $force ) {
			return rest_ensure_response( array(
				'success' => true,
				'restored' => false,
				'kept_quarantined' => true,
				'message' => __( 'Database already completed; keeping plugin quarantine active.', 'admin-site-enhancements' ),
			) );
		}

		$target_active   = isset( $state['target_active_plugins'] ) ? $this->sanitize_plugin_list( $state['target_active_plugins'] ) : array();
		$target_sitewide = isset( $state['target_sitewide_plugins'] ) ? $this->sanitize_sitewide_plugin_map( $state['target_sitewide_plugins'] ) : array();
		update_option( 'active_plugins', $target_active );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $target_sitewide );
		}
		$this->remove_plugin_quarantine_guard();
		wp_cache_flush();

		$state['updated_at'] = time();
		$state['restored']   = true;
		$state['quarantined'] = false;
		$this->save_plugin_quarantine_state( $sync_id, $state );

		return rest_ensure_response( array(
			'success'  => true,
			'restored' => true,
			'active'   => $target_active,
			'sitewide' => $target_sitewide,
		) );
	}

	/**
	 * Return current plugin quarantine and active-plugin state.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response Response.
	 */
	public function handle_plugins_quarantine_status( $request ) {
		$params  = $request->get_json_params();
		$sync_id = isset( $params['sync_id'] ) ? $this->sanitize_sync_id( $params['sync_id'] ) : '';
		$state   = '' !== $sync_id ? $this->get_plugin_quarantine_state( $sync_id ) : array();

		return rest_ensure_response( array(
			'success'                 => true,
			'active_plugins'          => $this->sanitize_plugin_list( $this->get_raw_active_plugins_option() ),
			'active_sitewide_plugins' => $this->sanitize_sitewide_plugin_map( $this->get_raw_active_sitewide_plugins_option() ),
			'effective_active_plugins' => $this->sanitize_plugin_list( get_option( 'active_plugins', array() ) ),
			'effective_sitewide_plugins' => $this->sanitize_sitewide_plugin_map( is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array() ),
			'guard'                   => $this->get_plugin_quarantine_guard_status(),
			'quarantine'              => $state,
		) );
	}

	/**
	 * Handle sync health probe request
	 *
	 * Cheap, read-only endpoint the source uses after a retryable manifest/
	 * batch failure to check whether the remote's WP bootstrap is still
	 * functional. If the remote is crashing on bootstrap, this endpoint
	 * itself will 500 and the registered fatal recorder will capture the
	 * exact file:line that fataled.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response        Health payload.
	 */
	public function handle_sync_health( $request ) {
		unset( $request );

		$start_ms = microtime( true );

		$opcache_config  = function_exists( 'opcache_get_configuration' ) ? @opcache_get_configuration() : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$opcache_enabled = false;
		$opcache_validate_timestamps = null;
		if ( is_array( $opcache_config ) && isset( $opcache_config['directives'] ) && is_array( $opcache_config['directives'] ) ) {
			$opcache_enabled             = ! empty( $opcache_config['directives']['opcache.enable'] );
			$opcache_validate_timestamps = isset( $opcache_config['directives']['opcache.validate_timestamps'] )
				? (bool) $opcache_config['directives']['opcache.validate_timestamps']
				: null;
		}

		$last_fatals = array();
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Fatal_Recorder' ) ) {
			$last_fatals = ASENHA_Site_Backup_Sync_Fatal_Recorder::read_recent( 5 );
		}

		$active_plugins_count = 0;
		$active_plugins_count += count( (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$sitewide = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active_plugins_count += count( $sitewide );
		}

		$time_ms = (int) round( ( microtime( true ) - $start_ms ) * 1000 );

		return rest_ensure_response( array(
			'ok'                          => true,
			'wp_version'                  => get_bloginfo( 'version' ),
			'php_version'                 => PHP_VERSION,
			'opcache_enabled'             => $opcache_enabled,
			'opcache_validate_timestamps' => $opcache_validate_timestamps,
			'memory_limit'                => ini_get( 'memory_limit' ),
			'max_execution_time'          => ini_get( 'max_execution_time' ),
			'post_max_size'               => ini_get( 'post_max_size' ),
			'last_fatals'                 => $last_fatals,
			'active_plugins_count'        => $active_plugins_count,
			'time_ms'                     => $time_ms,
		) );
	}

	/**
	 * Sanitize a sync ID for option-key usage.
	 *
	 * @param mixed $sync_id Raw sync ID.
	 * @return string
	 */
	private function sanitize_sync_id( $sync_id ) {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $sync_id );
	}

	/**
	 * Build the option name that stores plugin quarantine state.
	 *
	 * @param string $sync_id Sync ID.
	 * @return string
	 */
	private function plugin_quarantine_option_name( $sync_id ) {
		return 'asenha_sync_plugin_quarantine_' . sanitize_key( $sync_id );
	}

	/**
	 * Read plugin quarantine state.
	 *
	 * @param string $sync_id Sync ID.
	 * @return array
	 */
	private function get_plugin_quarantine_state( $sync_id ) {
		$state = get_option( $this->plugin_quarantine_option_name( $sync_id ), array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Persist plugin quarantine state.
	 *
	 * @param string $sync_id Sync ID.
	 * @param array  $state   State data.
	 * @return void
	 */
	private function save_plugin_quarantine_state( $sync_id, $state ) {
		update_option( $this->plugin_quarantine_option_name( $sync_id ), is_array( $state ) ? $state : array(), false );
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
				'sync_id'          => $this->sanitize_sync_id( $sync_id ),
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
	 * Leaving the file in place until release verification succeeds lets us
	 * re-enable quarantine quickly if the source plugin set cannot bootstrap.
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
			'enabled' => is_array( $state ) && ! empty( $state['enabled'] ),
			'file_exists' => ! is_wp_error( $wp_filesystem ) && $wp_filesystem->exists( $guard_file ),
			'sync_id' => is_array( $state ) && isset( $state['sync_id'] ) ? (string) $state['sync_id'] : '',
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
	 * Read active_plugins without option filters.
	 *
	 * Sync compatibility mode filters `option_active_plugins` during REST
	 * requests, but quarantine must snapshot the real stored value.
	 *
	 * @return array
	 */
	private function get_raw_active_plugins_option() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				'active_plugins'
			)
		);

		$plugins = maybe_unserialize( $value );
		return is_array( $plugins ) ? $plugins : array();
	}

	/**
	 * Read active_sitewide_plugins without option filters.
	 *
	 * @return array
	 */
	private function get_raw_active_sitewide_plugins_option() {
		if ( ! is_multisite() ) {
			return array();
		}

		global $wpdb;

		$network_id = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s LIMIT 1",
				$network_id,
				'active_sitewide_plugins'
			)
		);

		$plugins = maybe_unserialize( $value );
		return is_array( $plugins ) ? $plugins : array();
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
		foreach ( $this->sanitize_plugin_list( $this->get_raw_active_plugins_option() ) as $plugin_file ) {
			if ( false !== strpos( $plugin_file, 'admin-site-enhancements' ) ) {
				$self[] = $plugin_file;
			}
		}
		if ( is_multisite() ) {
			foreach ( array_keys( $this->sanitize_sitewide_plugin_map( $this->get_raw_active_sitewide_plugins_option() ) ) as $plugin_file ) {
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
	 * Verify the current active-plugin state can bootstrap a sync health request.
	 *
	 * @return string Empty on success, error message on failure.
	 */
	private function verify_current_plugin_bootstrap() {
		$settings = $this->sync->get_settings();
		if ( empty( $settings['secret_key'] ) ) {
			return __( 'Could not verify plugin bootstrap because sync is not configured.', 'admin-site-enhancements' );
		}

		$payload   = array( 'probe' => 1 );
		$signature = $this->sync->sign_payload( $payload, $settings['secret_key'] );
		$response  = wp_remote_post(
			rest_url( trailingslashit( $this->namespace ) . 'sync/health' ),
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
	 * Get the server's post_max_size in bytes
	 *
	 * @return int post_max_size in bytes.
	 */
	private function get_post_max_size() {
		$val = ini_get( 'post_max_size' );
		if ( empty( $val ) ) {
			return 8 * 1024 * 1024; // Default 8MB.
		}

		$val  = trim( $val );
		$unit = strtolower( substr( $val, -1 ) );
		$num  = (int) $val;

		switch ( $unit ) {
			case 'g':
				$num *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$num *= 1024 * 1024;
				break;
			case 'k':
				$num *= 1024;
				break;
		}

		return $num;
	}
}
