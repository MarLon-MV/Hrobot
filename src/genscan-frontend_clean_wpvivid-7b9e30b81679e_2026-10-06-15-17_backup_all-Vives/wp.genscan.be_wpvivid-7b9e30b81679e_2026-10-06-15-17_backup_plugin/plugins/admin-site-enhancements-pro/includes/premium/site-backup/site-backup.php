<?php
/**
 * Site Backup and Migration Module
 *
 * This file is part of the premium version of Admin Site Enhancements
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'ASENHA_SITE_BACKUP_VERSION', ASENHA_VERSION );
define( 'ASENHA_SITE_BACKUP_PATH', plugin_dir_path( __FILE__ ) );
define( 'ASENHA_SITE_BACKUP_URL', plugin_dir_url( __FILE__ ) );

// Require module classes
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-helper.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-cleanup.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-upload.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-multipart.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-templates.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-policies.php';
$asenha_site_backup_admin_file = ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-admin.php';
if ( is_readable( $asenha_site_backup_admin_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
	require_once $asenha_site_backup_admin_file;
} else {
	add_action( 'admin_notices', 'asenha_site_backup_missing_core_file_notice' );
}
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-admin-page.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-google-drive-oauth.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-dropbox-oauth.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-backup.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-restore.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-file-handler.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-db-handler.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-archive.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-logger.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-crypto.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-locations.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-archives-index.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-sftp-client.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-webdav-client.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-google-drive-client.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-dropbox-client.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-s3-client.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-site-backup-remote-retriever.php';
require_once ASENHA_SITE_BACKUP_PATH . 'locations/class-storage-local.php';

// Migration feature classes
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-search-replace.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-migrate.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-remote-import.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-transfer.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-transfer-api.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-storage-receiver.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-storage-api.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-origin-storage-notify-api.php';

// Sync feature classes (push/pull site-to-site sync)
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-fatal-recorder.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-api.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-db.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-files.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-scoped-media.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-scoped-terms.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/interface-site-backup-sync-posts-provider.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/interface-site-backup-sync-posts-attached-provider.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-posts-provider-ase-cct.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-posts-provider-acf.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-posts-provider-meta-box.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-posts-provider-wordpress-core.php';
require_once ASENHA_SITE_BACKUP_PATH . 'classes/class-site-backup-sync-posts.php';

/**
 * Admin notice when a host scanner has quarantined a boot-critical Site Backup file.
 *
 * @since 9.1.3
 *
 * @return void
 */
function asenha_site_backup_missing_core_file_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'ASE Site Backup could not load because a plugin file is missing. Host malware scanners sometimes quarantine this file as a false positive (SiteGround STR|wp_bdoor_configincl, Imunify360 php.bkdr, Defender “Suspicious Code”). Restore the file from the plugin zip and whitelist it. Do not delete it.', 'admin-site-enhancements' );
	echo '</p></div>';
}

/**
 * Default TTL for a policy run lock that should outlive the start callback.
 *
 * Refreshed from backup worker heartbeats until the backup completes or fails.
 *
 * @since 8.7.0
 */
define( 'ASENHA_SITE_BACKUP_POLICY_RUN_LOCK_TTL', 2 * HOUR_IN_SECONDS );

/**
 * Whether this request is WP-Cron or WP-CLI.
 *
 * CLI cron (`php wp-cron.php`) has no max_execution_time, so expensive bootstrap
 * work and blocking loopbacks can keep the process alive until the next server
 * cron starts another copy.
 *
 * @since 8.7.0
 *
 * @return bool
 */
function asenha_site_backup_is_cron_or_cli_context() {
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return true;
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return true;
	}
	return false;
}

/**
 * Get the option key for one policy run lock.
 *
 * @since 8.7.0
 *
 * @param string $policy_id Policy ID.
 * @return string
 */
function asenha_site_backup_policy_run_lock_key( $policy_id ) {
	$policy_id = sanitize_text_field( (string) $policy_id );
	return 'asenha_policy_run_lock_' . md5( $policy_id );
}

/**
 * Whether a policy run lock is currently held.
 *
 * @since 8.7.0
 *
 * @param string $policy_id Policy ID.
 * @return bool
 */
function asenha_site_backup_is_policy_run_locked( $policy_id ) {
	$policy_id = sanitize_text_field( (string) $policy_id );
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return false;
	}

	$existing     = get_option( asenha_site_backup_policy_run_lock_key( $policy_id ), array() );
	$existing_exp = ( is_array( $existing ) && isset( $existing['expires_at'] ) ) ? (int) $existing['expires_at'] : 0;
	return $existing_exp > time();
}

/**
 * Acquire an atomic lock for one policy run.
 *
 * @since 8.7.0
 *
 * @param string $policy_id   Policy ID.
 * @param int    $ttl_seconds Lock TTL in seconds.
 * @return bool
 */
function asenha_site_backup_acquire_policy_run_lock( $policy_id, $ttl_seconds = ASENHA_SITE_BACKUP_POLICY_RUN_LOCK_TTL ) {
	$policy_id   = sanitize_text_field( (string) $policy_id );
	$ttl_seconds = max( 60, (int) $ttl_seconds );
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return false;
	}

	$lock_key = asenha_site_backup_policy_run_lock_key( $policy_id );
	$now      = time();
	$payload  = array(
		'policy_id'   => $policy_id,
		'acquired_at' => $now,
		'expires_at'  => $now + $ttl_seconds,
	);

	if ( add_option( $lock_key, $payload, '', false ) ) {
		return true;
	}

	$existing     = get_option( $lock_key, array() );
	$existing_exp = ( is_array( $existing ) && isset( $existing['expires_at'] ) ) ? (int) $existing['expires_at'] : 0;
	if ( $existing_exp > $now ) {
		return false;
	}

	delete_option( $lock_key );
	return (bool) add_option( $lock_key, $payload, '', false );
}

/**
 * Extend a policy run lock from worker heartbeats.
 *
 * @since 8.7.0
 *
 * @param string $policy_id   Policy ID.
 * @param int    $ttl_seconds Lock TTL in seconds.
 * @return void
 */
function asenha_site_backup_refresh_policy_run_lock( $policy_id, $ttl_seconds = ASENHA_SITE_BACKUP_POLICY_RUN_LOCK_TTL ) {
	$policy_id   = sanitize_text_field( (string) $policy_id );
	$ttl_seconds = max( 60, (int) $ttl_seconds );
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return;
	}

	$lock_key = asenha_site_backup_policy_run_lock_key( $policy_id );
	$now      = time();
	$existing = get_option( $lock_key, array() );
	$payload  = array(
		'policy_id'    => $policy_id,
		'acquired_at'  => ( is_array( $existing ) && isset( $existing['acquired_at'] ) ) ? (int) $existing['acquired_at'] : $now,
		'expires_at'   => $now + $ttl_seconds,
		'refreshed_at' => $now,
	);
	update_option( $lock_key, $payload, false );
}

/**
 * Release lock for one policy run.
 *
 * @since 8.7.0
 *
 * @param string $policy_id Policy ID.
 * @return void
 */
function asenha_site_backup_release_policy_run_lock( $policy_id ) {
	$policy_id = sanitize_text_field( (string) $policy_id );
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return;
	}

	delete_option( asenha_site_backup_policy_run_lock_key( $policy_id ) );
}

/**
 * Refresh or release a policy run lock based on backup state.
 *
 * @since 8.7.0
 *
 * @param array<string,mixed> $state Backup state.
 * @return void
 */
function asenha_site_backup_sync_policy_run_lock_from_backup_state( $state ) {
	if ( ! is_array( $state ) ) {
		return;
	}

	$policy_id = isset( $state['policy_id'] ) ? sanitize_text_field( (string) $state['policy_id'] ) : '';
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return;
	}

	$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
	if ( in_array( $status, array( 'starting', 'running' ), true ) ) {
		asenha_site_backup_refresh_policy_run_lock( $policy_id );
		return;
	}

	if ( in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
		asenha_site_backup_release_policy_run_lock( $policy_id );
	}
}

/**
 * Register the 1-minute interval used by the sync watchdog on every request.
 *
 * Admin-only registration left WP-Cron and WP-CLI without this recurrence, which
 * produced invalid_schedule errors when listing or rescheduling events.
 *
 * @since 8.7.0
 *
 * @param array<string,array<string,mixed>> $schedules Existing WP-Cron schedules.
 * @return array<string,array<string,mixed>>
 */
function asenha_site_backup_add_sync_watchdog_schedule( $schedules ) {
	$schedules = is_array( $schedules ) ? $schedules : array();
	if ( ! isset( $schedules['asenha_sync_minutely'] ) ) {
		$schedules['asenha_sync_minutely'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every Minute (ASENHA Sync Watchdog)', 'admin-site-enhancements' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'asenha_site_backup_add_sync_watchdog_schedule' );

/**
 * Always-loaded cron callback for the sync watchdog.
 *
 * @since 8.7.0
 *
 * @return void
 */
function asenha_site_backup_sync_watchdog_callback() {
	if ( ! class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
		return;
	}

	$admin = new ASENHA_Site_Backup_Admin();
	$admin->sync_watchdog_tick();
}
add_action( 'asenha_sync_watchdog', 'asenha_site_backup_sync_watchdog_callback' );

/**
 * Ensure the policy/archive watchdog has a single WP-Cron event scheduled.
 *
 * The backup watchdog intentionally uses a self-rescheduling single event so it
 * does not depend on a custom recurrence being registered in the cron runner.
 *
 * @since 8.7.0
 *
 * @param int $delay Delay in seconds before the watchdog should run.
 * @return int|false Scheduled timestamp, or false when scheduling failed.
 */
function asenha_site_backup_ensure_watchdog_scheduled( $delay = MINUTE_IN_SECONDS ) {
	$legacy_event = wp_get_scheduled_event( 'asenha_site_backup_watchdog' );
	if ( $legacy_event && ! empty( $legacy_event->schedule ) && 'asenha_backup_minutely' === (string) $legacy_event->schedule ) {
		wp_clear_scheduled_hook( 'asenha_site_backup_watchdog' );
	}

	$next = wp_next_scheduled( 'asenha_site_backup_watchdog' );
	if ( $next ) {
		return (int) $next;
	}

	$delay     = max( MINUTE_IN_SECONDS, (int) $delay );
	$timestamp = time() + $delay;

	if ( wp_schedule_single_event( $timestamp, 'asenha_site_backup_watchdog' ) ) {
		return $timestamp;
	}

	return false;
}

/**
 * Migrate old recurring watchdog events before WP-Cron tries to reschedule them.
 *
 * @since 8.7.0
 *
 * @return void
 */
function asenha_site_backup_migrate_legacy_watchdog_schedule() {
	$legacy_event = wp_get_scheduled_event( 'asenha_site_backup_watchdog' );
	if ( ! $legacy_event || empty( $legacy_event->schedule ) || 'asenha_backup_minutely' !== (string) $legacy_event->schedule ) {
		return;
	}

	wp_clear_scheduled_hook( 'asenha_site_backup_watchdog' );
	asenha_site_backup_ensure_watchdog_scheduled();
}
add_action( 'init', 'asenha_site_backup_migrate_legacy_watchdog_schedule', 1 );

/**
 * Always-loaded cron callback for the backup watchdog.
 *
 * @since 8.7.0
 *
 * @return void
 */
function asenha_site_backup_watchdog_callback() {
	if ( ! class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
		return;
	}

	$admin = new ASENHA_Site_Backup_Admin();
	$admin->backup_watchdog_tick();
}
add_action( 'asenha_site_backup_watchdog', 'asenha_site_backup_watchdog_callback' );

/**
 * Get the Site Backup high-compatibility mode settings.
 *
 * @since 8.7.0
 *
 * @return array<string, int|bool> Compatibility mode state and override values.
 */
function asenha_site_backup_get_high_compatibility_settings() {
	static $settings = null;

	if ( null !== $settings ) {
		return $settings;
	}

	$options = get_option( ASENHA_SLUG_U, array() );
	$enabled = ! empty( $options['site_backup_migration_high_compatibility_mode'] );

	$settings = array(
		'enabled'                    => $enabled,
		'upload_chunk_bytes'         => 512 * 1024,
		'archive_time_budget'        => 5,
		'archive_files_per_request'  => 50,
		'multipart_split_time_budget'=> 5,
		'multipart_split_byte_budget'=> 2 * 1024 * 1024,
		'sftp_send_time_budget'      => 5,
		'sftp_send_byte_budget'      => 2 * 1024 * 1024,
		'remote_retrieve_time_budget' => 10,
		'remote_retrieve_byte_budget' => 4 * 1024 * 1024,
		'remote_retrieve_http_chunk_bytes' => 512 * 1024,
		'remote_retrieve_oneshot_max_bytes' => 0,
		'stall_threshold'            => 180,
		'remote_send_stall_seconds'  => 120,
		'remote_send_stall_attempts' => 10,
		'files_chunk_size'           => 100,
		'files_time_budget'          => 10,
		'transfer_chunk_size'        => 256 * 1024,
		// Minimum cURL connect timeout (seconds) for Import from URL when high-compatibility mode is on.
		'url_import_connect_timeout' => 90,
		// Safer per-worker wall-clock budget for the bounded sync worker when high-compatibility mode is on.
		'sync_worker_budget_seconds' => 25,
		// Safer per-worker max-chunks cap for the bounded sync worker when high-compatibility mode is on.
		'sync_worker_max_chunks'     => 50,
		// More lenient watchdog stall threshold (still a quarter of the legacy 120s) for hosts with slow loopback dispatch.
		'sync_stall_threshold_seconds' => 30,
		// Store large JS/CSS without DEFLATE to reduce ZipArchive::close() pressure on slow hosts (0 = feature off when high-compat disabled).
		'archive_store_large_asset_bytes' => 1 * 1024 * 1024,
		// Close/reopen less often during archive queue appends to reduce append-mode ZIP finalization pressure.
		'archive_intermediate_flush_interval' => 100,
		// Read small files into memory and add via addFromString() (0 = off when high-compat disabled).
		'archive_add_from_string_max_bytes'      => 256 * 1024,
		// Optional small text-like files with DEFLATE; disabled by default (0 = do not use addFromString for compressible text).
		'archive_add_from_string_text_max_bytes' => 0,
		// Per-chunk archive build (avoids libzip's append-mode rewrite-and-rename failure once an archive grows past ~500MB).
		// When enabled, each chunked HTTP request writes a fresh chunk-{NNN}.zip into a staging directory,
		// then a separate pack phase merges those chunks into the final archive via raw fwrite (no ZipArchive::close on the merged file).
		'chunked_archive_enabled'                => true,
		// Soft size budget (bytes) for each chunk-{NNN}.zip during the chunked append phase.
		'chunked_archive_chunk_size_bytes'       => 128 * 1024 * 1024,
		// Per-HTTP-request time budget for the pack phase (raw fwrite linear merge of chunk ZIPs into the final archive).
		'chunked_archive_pack_time_budget_seconds' => 15,
		// Hard cap on per-entry size for the chunked append path. Files exceeding this size
		// would force a ZipArchive::close() on a chunk in the same size class as the historical
		// libzip rewrite-and-rename failure, or trigger ZIP64 (which the raw merger rejects). Default: 1 GB.
		'chunked_archive_max_entry_size_bytes'   => 1024 * 1024 * 1024,
		// Higher per-entry cap reserved for database.sql in the chunked path. The dump is highly
		// compressible (deflate ratios of 8-15 times are typical for mysqldump output) and is
		// mandatory for restore, so the global 1 GB raw-size cap unfairly rejects multi-GB dumps
		// whose resulting chunk would actually be small. Default: just under the ZIP32 per-entry
		// uncompressed limit (0xFFFFFFFF) with a 4 MB safety margin.
		'chunked_archive_database_sql_max_entry_size_bytes' => ( 4 * 1024 * 1024 * 1024 ) - ( 4 * 1024 * 1024 ),
		// High-compatibility override values for verify-time volatile file tolerance.
		// General defaults are resolved by asenha_site_backup_get_archive_volatile_tolerance_settings().
		'archive_verify_tolerate_volatile_files'   => true,
		// Absolute threshold: pass if (missing + failed + skipped) <= this number.
		'archive_verify_volatile_abs_threshold'    => 50,
		// Percentage threshold: OR pass if percentage of total files is <= this percent.
		'archive_verify_volatile_pct_threshold'    => 0.5,
	);

	return $settings;
}

/**
 * Determine whether Site Backup high-compatibility mode is enabled.
 *
 * @since 8.7.0
 *
 * @return bool
 */
function asenha_site_backup_is_high_compatibility_mode_enabled() {
	$settings = asenha_site_backup_get_high_compatibility_settings();

	return ! empty( $settings['enabled'] );
}

/**
 * Determine whether asenha-storage-* content should be included in backup/restore/migration.
 *
 * @since 8.7.0
 *
 * @return bool
 */
function asenha_site_backup_is_storage_content_included() {
	static $included = null;

	if ( null !== $included ) {
		return $included;
	}

	$options  = get_option( ASENHA_SLUG_U, array() );
	$included = ! empty( $options['site_backup_migration_include_storage_content'] );

	return $included;
}

/**
 * Determine whether a wp-content-relative path is under asenha-storage-*.
 *
 * @since 8.7.0
 *
 * @param string $wp_content_rel Path relative to wp-content.
 * @return bool
 */
function asenha_site_backup_path_contains_storage_dir( $wp_content_rel ) {
	$wp_content_rel = str_replace( '\\', '/', (string) $wp_content_rel );
	$wp_content_rel = ltrim( $wp_content_rel, '/' );

	if ( '' === $wp_content_rel ) {
		return false;
	}

	$storage_dir_prefix = 'asenha-storage-';

	return (bool) preg_match(
		'#(^|/)' . preg_quote( $storage_dir_prefix, '#' ) . '[^/]*(/|$)#',
		$wp_content_rel
	);
}

/**
 * Determine whether asenha-storage-* paths should be excluded from backup/restore/migration.
 *
 * @since 8.7.0
 *
 * @param string $wp_content_rel Path relative to wp-content.
 * @return bool
 */
function asenha_site_backup_should_exclude_wp_content_storage( $wp_content_rel ) {
	if ( asenha_site_backup_is_storage_content_included() ) {
		return false;
	}

	return asenha_site_backup_path_contains_storage_dir( $wp_content_rel );
}

/**
 * Get a Site Backup runtime value, optionally overridden by high-compatibility mode.
 *
 * @since 8.7.0
 *
 * @param string     $key     Settings key.
 * @param int|string $default Default value.
 * @return int|string
 */
function asenha_site_backup_get_high_compatibility_value( $key, $default ) {
	$settings = asenha_site_backup_get_high_compatibility_settings();

	if ( empty( $settings['enabled'] ) || ! array_key_exists( $key, $settings ) ) {
		return $default;
	}

	return $settings[ $key ];
}

/**
 * Get verify-time tolerance settings for volatile archive files.
 *
 * This applies outside high-compatibility mode too, because transient logs, sessions,
 * and cache files can change or disappear during any backup run.
 *
 * @since 8.7.0
 *
 * @return array<string, bool|float|int> Volatile archive tolerance settings.
 */
function asenha_site_backup_get_archive_volatile_tolerance_settings() {
	$settings = array(
		'archive_verify_tolerate_volatile_files' => true,
		'archive_verify_volatile_abs_threshold'  => 50,
		'archive_verify_volatile_pct_threshold'  => 0.5,
	);

	$high_compat_settings = asenha_site_backup_get_high_compatibility_settings();
	if ( ! empty( $high_compat_settings['enabled'] ) ) {
		foreach ( array_keys( $settings ) as $key ) {
			if ( array_key_exists( $key, $high_compat_settings ) ) {
				$settings[ $key ] = $high_compat_settings[ $key ];
			}
		}
	}

	/**
	 * Filters verify-time tolerance settings for volatile archive files.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string, bool|float|int> $settings Tolerance settings.
	 */
	$settings = apply_filters( 'asenha_site_backup_archive_volatile_tolerance_settings', $settings );
	$settings = is_array( $settings ) ? $settings : array();

	return array(
		'archive_verify_tolerate_volatile_files' => ! empty( $settings['archive_verify_tolerate_volatile_files'] ),
		'archive_verify_volatile_abs_threshold'  => isset( $settings['archive_verify_volatile_abs_threshold'] ) ? max( 0, (int) $settings['archive_verify_volatile_abs_threshold'] ) : 50,
		'archive_verify_volatile_pct_threshold'  => isset( $settings['archive_verify_volatile_pct_threshold'] ) ? max( 0.0, (float) $settings['archive_verify_volatile_pct_threshold'] ) : 0.5,
	);
}

add_filter( 'asenha_site_backup_upload_chunk_bytes', function( $chunk_bytes ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'upload_chunk_bytes', $chunk_bytes );
} );

add_filter( 'asenha_site_backup_archive_time_budget_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'archive_time_budget', $seconds );
} );

add_filter( 'asenha_site_backup_archive_files_per_request', function( $max_files ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'archive_files_per_request', $max_files );
} );

add_filter( 'asenha_site_backup_multipart_split_time_budget_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'multipart_split_time_budget', $seconds );
} );

add_filter( 'asenha_site_backup_multipart_split_bytes_per_request', function( $bytes ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'multipart_split_byte_budget', $bytes );
} );

add_filter( 'asenha_site_backup_sftp_send_time_budget_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'sftp_send_time_budget', $seconds );
} );

add_filter( 'asenha_site_backup_sftp_send_bytes_per_request', function( $bytes ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'sftp_send_byte_budget', $bytes );
} );

/**
 * Get the byte budget for one remote restore retrieve tick.
 *
 * @since 8.7.0
 *
 * @return int
 */
function asenha_site_backup_get_remote_retrieve_byte_budget() {
	$default = 32 * 1024 * 1024;
	return (int) asenha_site_backup_get_high_compatibility_value( 'remote_retrieve_byte_budget', $default );
}

/**
 * Get the time budget for one remote restore retrieve tick.
 *
 * @since 8.7.0
 *
 * @return int
 */
function asenha_site_backup_get_remote_retrieve_time_budget() {
	$default = 45;
	return (int) asenha_site_backup_get_high_compatibility_value( 'remote_retrieve_time_budget', $default );
}

/**
 * Get the HTTP range size used during remote restore retrieval.
 *
 * @since 8.7.0
 *
 * @return int
 */
function asenha_site_backup_get_remote_retrieve_http_chunk_bytes() {
	$default = 4 * 1024 * 1024;
	return (int) asenha_site_backup_get_high_compatibility_value( 'remote_retrieve_http_chunk_bytes', $default );
}

/**
 * Get the maximum artifact size eligible for one-shot remote retrieval.
 *
 * @since 8.7.0
 *
 * @return int
 */
function asenha_site_backup_get_remote_retrieve_oneshot_max_bytes() {
	$default = 64 * 1024 * 1024;
	return (int) asenha_site_backup_get_high_compatibility_value( 'remote_retrieve_oneshot_max_bytes', $default );
}

add_filter( 'asenha_site_backup_stall_threshold_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'stall_threshold', $seconds );
} );

add_filter( 'asenha_site_backup_remote_send_stall_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'remote_send_stall_seconds', $seconds );
} );

add_filter( 'asenha_site_backup_remote_send_stall_attempts', function( $attempts ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'remote_send_stall_attempts', $attempts );
} );

add_filter( 'asenha_sync_worker_budget_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'sync_worker_budget_seconds', $seconds );
} );

add_filter( 'asenha_sync_worker_max_chunks', function( $chunks ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'sync_worker_max_chunks', $chunks );
} );

add_filter( 'asenha_sync_stall_threshold_seconds', function( $seconds ) {
	return (int) asenha_site_backup_get_high_compatibility_value( 'sync_stall_threshold_seconds', $seconds );
} );

/**
 * Cron callback to cleanup restore state after completion.
 *
 * Scheduled to run after a delay to allow the frontend to read the final state.
 *
 * @since 8.7.0
 *
 * @param string $restore_id The unique restore ID.
 * @param string $backup_dir The backup directory path where the state file is stored.
 */
function asenha_cleanup_restore_state_callback( $restore_id, $backup_dir ) {
	asenha_site_backup_cleanup_restore_artifacts( $restore_id, $backup_dir );
}
add_action( 'asenha_cleanup_restore_state', 'asenha_cleanup_restore_state_callback', 10, 2 );

/**
 * Safely delete a directory (recursive) using WP_Filesystem when possible,
 * with a last-resort PHP recursive delete fallback scoped to a base directory.
 *
 * This is needed because WP_Filesystem can fail to delete directories on some
 * hosts/environments (credentials, permissions, FS_METHOD), leaving temp_*
 * directories behind even after a backup/restore completes.
 *
 * @since 8.7.0
 *
 * @param string $directory Absolute directory path to delete.
 * @param string $base_dir  Absolute base directory. $directory must be within this path.
 * @return bool True on success or if directory does not exist; false on failure.
 */
function asenha_site_backup_delete_directory_safe( $directory, $base_dir ) {
	$directory = (string) $directory;
	$base_dir  = (string) $base_dir;

	if ( empty( $directory ) || empty( $base_dir ) ) {
		return false;
	}

	if ( ! is_dir( $directory ) ) {
		return true;
	}

	$base_real = realpath( $base_dir );
	$dir_real  = realpath( $directory );

	// Safety: only delete directories within the backup directory.
	if ( false === $base_real || false === $dir_real ) {
		return false;
	}

	$base_real = rtrim( str_replace( '\\', '/', $base_real ), '/' );
	$dir_real  = rtrim( str_replace( '\\', '/', $dir_real ), '/' );

	if ( 0 !== strpos( $dir_real, $base_real . '/' ) && $dir_real !== $base_real ) {
		return false;
	}

	// Prefer WP_Filesystem deletion first.
	$file_handler = new ASENHA_Site_Backup_File_Handler();
	$deleted      = $file_handler->delete_directory( $directory );
	if ( true === $deleted || ! is_dir( $directory ) ) {
		return true;
	}

	// Fallback: PHP recursive delete (scoped and last-resort).
	try {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			$path = $item->getPathname();
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@rmdir( $path );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		@rmdir( $directory );
	} catch ( Exception $e ) {
		return false;
	}

	return ! is_dir( $directory );
}

/**
 * Cleanup helper for restore artifacts.
 *
 * Removes temp directory, state file/transient, lock files, and the restore directory mapping entry.
 *
 * This is used by:
 * - the WP-Cron cleanup hook (`asenha_cleanup_restore_state`)
 * - the orphaned/failed cleanup GC on `plugins_loaded`
 * - (optionally) a UI-triggered best-effort cleanup call after completion
 *
 * @since 8.7.0
 *
 * @param string $restore_id Restore ID.
 * @param string $backup_dir Optional. Backup directory path where the state/lock files are stored.
 * @return bool True when cleanup succeeded (or nothing to do), false when skipped/failed.
 */
function asenha_site_backup_cleanup_restore_artifacts( $restore_id, $backup_dir = '' ) {
	$restore_id = sanitize_text_field( (string) $restore_id );
	$backup_dir = (string) $backup_dir;

	if ( empty( $restore_id ) ) {
		return false;
	}

	$helper       = new ASENHA_Site_Backup_Helper();
	$file_handler = new ASENHA_Site_Backup_File_Handler();

	// Resolve backup dir (prefer explicit, then mapping).
	if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
		$mapped_dir = $helper->get_restore_dir_mapping( $restore_id );
		if ( false !== $mapped_dir && is_string( $mapped_dir ) && is_dir( $mapped_dir ) ) {
			$backup_dir = $mapped_dir;
		}
	}

	// Try to read state for cleanup hints (temp_dir/public progress file).
	$state = false;
	if ( ! empty( $backup_dir ) && is_dir( $backup_dir ) ) {
		$state = $helper->get_restore_state_file( $restore_id, $backup_dir );
	}
	if ( false === $state ) {
		$state = get_transient( 'asenha_restore_state_' . $restore_id );
	}

	// Delete temp directory if it exists (stored in state by restore process).
	if ( is_array( $state ) && ! empty( $state['temp_dir'] ) && is_string( $state['temp_dir'] ) && is_dir( $state['temp_dir'] ) ) {
		if ( ! empty( $backup_dir ) && is_dir( $backup_dir ) ) {
			asenha_site_backup_delete_directory_safe( $state['temp_dir'], $backup_dir );
		} else {
			$file_handler->delete_directory( $state['temp_dir'] );
		}
	}

	// Delete tokenized public progress file (static JSON under wp-content).
	// Note: both restore and migration reuse the same cleanup hook.
	if ( is_array( $state ) && ! empty( $state['public_progress_relpath'] ) && is_string( $state['public_progress_relpath'] ) ) {
		$helper->delete_public_migration_progress_file( $state['public_progress_relpath'] );

		// Optionally delete the now-empty public progress directory (ignore index.php).
		$progress_dirname = dirname( (string) $state['public_progress_relpath'] );
		$helper->cleanup_public_progress_directory_if_empty( $progress_dirname );
	}

	// Uninstall the standalone DB runner in ABSPATH when the job's state still names it.
	if ( is_array( $state ) && ! empty( $state['db_runner_filename'] ) && is_string( $state['db_runner_filename'] ) ) {
		$helper->uninstall_db_runner_script_by_filename( $state['db_runner_filename'] );
	}

	if ( ! empty( $backup_dir ) && is_dir( $backup_dir ) ) {
		// Standard restore temp directory pattern.
		$standard_temp_dir = $backup_dir . '/restore_' . sanitize_file_name( $restore_id );
		if ( is_dir( $standard_temp_dir ) ) {
			asenha_site_backup_delete_directory_safe( $standard_temp_dir, $backup_dir );
		}

		// Atomic plugin-extract staging used by migration and restore files steps.
		if ( class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			$archive = new ASENHA_Site_Backup_Archive();
			$archive->cleanup_incoming_extract_directory( $backup_dir );
		}

		// Delete collapsed incremental archives generated during restore/migration flows.
		$backup_dir_real = realpath( $backup_dir );
		foreach ( array( 'collapsed_restore_', 'collapsed_migration_' ) as $collapsed_prefix ) {
			$collapsed_basename = $helper->sanitize_backup_filename_basename( $collapsed_prefix . $restore_id . '.zip' );
			if ( '' === $collapsed_basename ) {
				continue;
			}

			$collapsed_path = trailingslashit( $backup_dir ) . $collapsed_basename;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( ! file_exists( $collapsed_path ) ) {
				continue;
			}

			$collapsed_real = realpath( $collapsed_path );
			if ( false !== $collapsed_real && false !== $backup_dir_real && 0 === strpos( $collapsed_real, $backup_dir_real ) ) {
				wp_delete_file( $collapsed_path );
			}
		}

		// Delete state file (file-first).
		$helper->delete_restore_state_file( $restore_id, $backup_dir );

		// Delete restore worker lock file.
		$helper->delete_restore_lock_file( $restore_id, $backup_dir );

		// Best-effort: delete migration worker lock file if present.
		// Migrations reuse the restore state file naming, but have separate lock file prefixes.
		$migration_lock = $backup_dir . '/migration_lock_' . sanitize_file_name( $restore_id ) . '.lock';
		if ( file_exists( $migration_lock ) ) {
			wp_delete_file( $migration_lock );
		}

		// Delete restore DB runner lock file if present.
		$db_runner_lock = $backup_dir . '/restore_db_runner_lock_' . sanitize_file_name( $restore_id ) . '.lock';
		if ( file_exists( $db_runner_lock ) ) {
			wp_delete_file( $db_runner_lock );
		}

		// Best-effort: delete migration DB runner lock file if present.
		$migration_db_runner_lock = $backup_dir . '/migration_db_runner_lock_' . sanitize_file_name( $restore_id ) . '.lock';
		if ( file_exists( $migration_db_runner_lock ) ) {
			wp_delete_file( $migration_db_runner_lock );
		}
	}

	// Delete transients (best-effort; may be unavailable after DB restore).
	delete_transient( 'asenha_restore_state_' . $restore_id );
	delete_transient( 'asenha_migration_state_' . $restore_id );
	$helper->delete_operation_secret( $restore_id, $backup_dir );

	// Delete restore ID mapping entry (file lives under wp-content to survive DB restore).
	$helper->delete_restore_dir_mapping( $restore_id );

	// Best-effort: cleanup orphaned atomic-write temp mapping file.
	$mapping_tmp_file = WP_CONTENT_DIR . '/asenha-restore-dirs.json.tmp';
	if ( file_exists( $mapping_tmp_file ) ) {
		wp_delete_file( $mapping_tmp_file );
	}

	return true;
}

/**
 * Cleanup helper for backup artifacts.
 *
 * Removes temp directory, state file/transient and lock file for a given backup_id.
 *
 * @since 8.7.0
 *
 * @param string $backup_id                 Backup ID.
 * @param string $backup_dir                Backup directory path.
 * @param bool   $allow_missing_final_state Optional. If true, cleanup may proceed even if the
 *                                         backup state cannot be read (used by stale GC).
 * @return bool True when cleanup succeeded (or nothing to do), false when skipped/failed.
 */
function asenha_site_backup_cleanup_backup_artifacts( $backup_id, $backup_dir, $allow_missing_final_state = false ) {
	$backup_id  = sanitize_text_field( (string) $backup_id );
	$backup_dir = (string) $backup_dir;

	if ( empty( $backup_id ) || empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
		return false;
	}

	$helper = new ASENHA_Site_Backup_Helper();

	// Try to read state (file-first).
	$state = $helper->get_backup_state_file( $backup_id, $backup_dir );
	if ( false === $state ) {
		$state = get_transient( 'asenha_backup_state_' . $backup_id );
	}

	$status = ( is_array( $state ) && ! empty( $state['status'] ) ) ? (string) $state['status'] : '';
	$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );

	if ( ! $is_final && ! $allow_missing_final_state ) {
		return false;
	}

	// Best-effort: if a worker is still holding the lock, skip cleanup.
	$lock_file = $backup_dir . '/backup_lock_' . sanitize_file_name( $backup_id ) . '.lock';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$lock_handle = file_exists( $lock_file ) ? @fopen( $lock_file, 'c' ) : false;
	if ( false !== $lock_handle ) {
		$can_lock = @flock( $lock_handle, LOCK_EX | LOCK_NB );
		if ( false === $can_lock ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $lock_handle );
			return false;
		}
		@flock( $lock_handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $lock_handle );
	}

	$temp_dir = $backup_dir . '/temp_' . $backup_id;
	if ( is_dir( $temp_dir ) ) {
		asenha_site_backup_delete_directory_safe( $temp_dir, $backup_dir );
	}

	// Delete transient + file-based state.
	delete_transient( 'asenha_backup_state_' . $backup_id );
	$helper->delete_backup_state_file( $backup_id, $backup_dir );

	// Delete lock file (best-effort).
	$helper->delete_backup_lock_file( $backup_id, $backup_dir );

	// Delete sensitive passphrase material only for failed/cancelled backups.
	// Completed backups may be used as encrypted incremental baselines.
	if ( in_array( $status, array( 'failed', 'cancelled' ), true ) ) {
		$helper->delete_operation_secret( $backup_id, $backup_dir );
	}

	// Delete the snapshot sidecar only for failed/cancelled backups.
	// Completed backups can still be needed as incremental parents.
	if ( in_array( $status, array( 'failed', 'cancelled' ), true ) && is_array( $state ) ) {
		$snapshot_basename = '';
		if ( ! empty( $state['wp_content_snapshot'] ) && is_string( $state['wp_content_snapshot'] ) ) {
			$snapshot_basename = $helper->sanitize_backup_filename_basename( $state['wp_content_snapshot'] );
		} elseif ( ! empty( $state['wp_content_snapshot_path'] ) && is_string( $state['wp_content_snapshot_path'] ) ) {
			$snapshot_basename = $helper->sanitize_backup_filename_basename( wp_basename( $state['wp_content_snapshot_path'] ) );
		}

		if ( '' !== $snapshot_basename ) {
			$snapshot_path = trailingslashit( $backup_dir ) . $snapshot_basename;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( file_exists( $snapshot_path ) ) {
				$backup_dir_real = realpath( $backup_dir );
				$snapshot_real   = realpath( $snapshot_path );
				if ( false !== $snapshot_real && false !== $backup_dir_real && 0 === strpos( $snapshot_real, $backup_dir_real ) ) {
					wp_delete_file( $snapshot_path );
				}
			}
		}
	}

	$logger = new ASENHA_Site_Backup_Logger();
	$logger->log( 'backup', 'info', __( 'Cleaned up backup artifacts', 'admin-site-enhancements' ), array(
		'backup_id' => $backup_id,
		'status'    => $status,
	) );

	return true;
}

/**
 * Cron callback to cleanup backup state after completion.
 *
 * Scheduled to run after a delay to allow the frontend to read the final state.
 *
 * @since 8.7.0
 *
 * @param string $backup_id The unique backup ID.
 * @param string $backup_dir The backup directory path where the state file is stored.
 */
function asenha_cleanup_backup_state_callback( $backup_id, $backup_dir ) {
	asenha_site_backup_cleanup_backup_artifacts( $backup_id, $backup_dir, false );
}
add_action( 'asenha_cleanup_backup_state', 'asenha_cleanup_backup_state_callback', 10, 2 );

/**
 * Cron callback to execute one backup policy run.
 *
 * @since 8.7.0
 *
 * @param string $policy_id Policy ID.
 * @return void
 */
function asenha_run_backup_policy_callback( $policy_id ) {
	$policy_id = sanitize_text_field( (string) $policy_id );
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return;
	}

	if ( ! class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
		return;
	}

	$admin  = new ASENHA_Site_Backup_Admin();
	$result = $admin->run_backup_policy_event( $policy_id, false );

	if ( is_wp_error( $result ) ) {
		$error_code = (string) $result->get_error_code();
		if ( in_array( $error_code, array( 'asenha_policy_not_due', 'asenha_policy_run_locked' ), true ) ) {
			return;
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			'error',
			__( 'Policy backup run failed.', 'admin-site-enhancements' ),
			array(
				'policy_id'  => $policy_id,
				'error_code' => $error_code,
				'error'      => $result->get_error_message(),
				'error_data' => $result->get_error_data( $error_code ),
			)
		);
	}
}
add_action( 'asenha_run_backup_policy', 'asenha_run_backup_policy_callback', 10, 1 );

/**
 * Cron callback to enforce retention for a backup policy.
 *
 * @since 8.7.0
 *
 * @param string $policy_id Policy ID.
 * @return void
 */
function asenha_enforce_backup_policy_retention_callback( $policy_id ) {
	$policy_id = sanitize_text_field( (string) $policy_id );
	if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
		return;
	}

	if ( ! class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
		return;
	}

	$admin  = new ASENHA_Site_Backup_Admin();
	$result = $admin->enforce_policy_retention( $policy_id );
	$logger = new ASENHA_Site_Backup_Logger();

	if ( is_wp_error( $result ) ) {
		$logger->log(
			'backup',
			'error',
			__( 'Policy retention enforcement failed.', 'admin-site-enhancements' ),
			array(
				'policy_id' => $policy_id,
				'error'     => $result->get_error_message(),
			)
		);
		return;
	}

	if ( is_array( $result ) ) {
		$failed_deletions = isset( $result['failed_deletions'] ) && is_array( $result['failed_deletions'] ) ? $result['failed_deletions'] : array();
		if ( ! empty( $failed_deletions ) ) {
			$logger->log(
				'backup',
				'warning',
				__( 'Policy retention enforcement completed with partial failures.', 'admin-site-enhancements' ),
				array(
					'policy_id'         => $policy_id,
					'failed_deletions'  => $failed_deletions,
					'deleted_filenames' => isset( $result['deleted_filenames'] ) && is_array( $result['deleted_filenames'] ) ? $result['deleted_filenames'] : array(),
				)
			);
		}
	}
}
add_action( 'asenha_enforce_backup_policy_retention', 'asenha_enforce_backup_policy_retention_callback', 10, 1 );

/**
 * Check for and cleanup orphaned migration/restore state files
 *
 * This function runs on plugins_loaded to handle:
 * 1. Orphaned migrations where the background PHP process crashed after database import
 * 2. Completed migrations/restores where WP-Cron cleanup failed (e.g., after database import)
 *
 * For crashed migrations: Scans for state files with cleanup_pending: true older than 1 hour.
 * For completed migrations: Scans for state files with cleanup_scheduled_at older than 2 minutes.
 *
 * @since 8.7.0
 */
function asenha_check_orphaned_migration_cleanup() {
	if ( asenha_site_backup_is_cron_or_cli_context() ) {
		return;
	}

	$helper     = new ASENHA_Site_Backup_Helper();
	$backup_dir = $helper->get_backup_directory();

	$file_handler      = new ASENHA_Site_Backup_File_Handler();
	$backup_dir_prefix = $helper->get_backup_dir_prefix();

	$one_hour_ago     = time() - HOUR_IN_SECONDS;
	$six_hours_ago    = time() - ( 6 * HOUR_IN_SECONDS );
	$ten_minutes_ago  = time() - ( 10 * MINUTE_IN_SECONDS );
	$fifteen_minutes_ago = time() - ( 15 * MINUTE_IN_SECONDS );

	// Build a list of candidate backup dirs that may contain restore_state_*.json.
	// This must be resilient to backup_hash changing after DB restore (backup dir path changes).
	$backup_dirs = array();
	if ( ! empty( $backup_dir ) && is_dir( $backup_dir ) ) {
		$backup_dirs[] = $backup_dir;
	}

	// Add mapped backup dirs from wp-content/asenha-restore-dirs.json (survives DB restore).
	$mapping_file = WP_CONTENT_DIR . '/asenha-restore-dirs.json';
	if ( file_exists( $mapping_file ) ) {
		$content = file_get_contents( $mapping_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false !== $content && '' !== $content ) {
			$mappings = json_decode( (string) $content, true );
			if ( is_array( $mappings ) ) {
				foreach ( $mappings as $id => $data ) {
					if ( ! is_array( $data ) || empty( $data['backup_dir'] ) || ! is_string( $data['backup_dir'] ) ) {
						continue;
					}
					$mapped_dir = (string) $data['backup_dir'];
					if ( ! is_dir( $mapped_dir ) ) {
						continue;
					}
					// Safety: only consider dirs under wp-content with our expected prefix.
					$base_real = realpath( WP_CONTENT_DIR );
					$dir_real  = realpath( $mapped_dir );
					if ( false === $base_real || false === $dir_real ) {
						continue;
					}
					$base_real = rtrim( str_replace( '\\', '/', $base_real ), '/' );
					$dir_real  = rtrim( str_replace( '\\', '/', $dir_real ), '/' );
					if ( 0 !== strpos( $dir_real, $base_real . '/' ) ) {
						continue;
					}
					if ( 0 !== strpos( basename( $dir_real ), $backup_dir_prefix ) ) {
						continue;
					}
					$backup_dirs[] = $dir_real;
				}
			}
		}
	}

	// Add all asenha-backups-* dirs under wp-content as a fallback.
	$pattern = WP_CONTENT_DIR . '/' . $backup_dir_prefix . '*';
	$dirs    = glob( $pattern, GLOB_ONLYDIR );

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
				if ( 0 !== strpos( $name, $backup_dir_prefix ) ) {
					continue;
				}
				$dirs[] = $entry->getPathname();
			}
		} catch ( Exception $e ) {
			$dirs = array();
		}
	}

	if ( is_array( $dirs ) ) {
		foreach ( $dirs as $dir ) {
			if ( is_string( $dir ) && is_dir( $dir ) ) {
				$backup_dirs[] = $dir;
			}
		}
	}

	$backup_dirs = array_values( array_unique( array_filter( $backup_dirs ) ) );

	// Collect restore_state_*.json files across all candidate backup dirs.
	$state_files = array();
	foreach ( $backup_dirs as $dir ) {
		$dir = (string) $dir;
		if ( empty( $dir ) || ! is_dir( $dir ) ) {
			continue;
		}

		$matches = glob( $dir . '/restore_state_*.json' );
		if ( is_array( $matches ) ) {
			foreach ( $matches as $path ) {
				if ( is_string( $path ) && file_exists( $path ) ) {
					$state_files[] = $path;
				}
			}
			continue;
		}

		// glob() unavailable: scan directory entries for restore_state_*.json.
		try {
			$iterator = new DirectoryIterator( $dir );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() || ! $entry->isFile() ) {
					continue;
				}
				$name = $entry->getFilename();
				if ( 0 !== strpos( $name, 'restore_state_' ) || '.json' !== substr( $name, -5 ) ) {
					continue;
				}
				$state_files[] = $entry->getPathname();
			}
		} catch ( Exception $e ) {
			// Best-effort only.
		}
	}

	$state_files = array_values( array_unique( array_filter( $state_files ) ) );

	foreach ( $state_files as $state_file ) {
		$backup_dir_for_state = dirname( (string) $state_file );

		// Read the state file
		$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			continue;
		}

		$state = json_decode( $content, true );
		if ( ! is_array( $state ) ) {
			continue;
		}

		$file_mtime = filemtime( $state_file );

		// Extract ID from filename (restore_state_XXXXX.json)
		$filename = basename( $state_file );
		$state_id = '';
		if ( preg_match( '/^restore_state_(.+)\.json$/', $filename, $matches ) ) {
			$state_id = $matches[1];
		}

		// Check for completed or failed migrations/restores and clean them up
		$is_completed = isset( $state['status'] ) && 'completed' === $state['status'];
		$is_failed    = isset( $state['status'] ) && 'failed' === $state['status'];

		if ( $is_completed || $is_failed ) {
			// IMPORTANT: Do not delete completed/failed state files immediately.
			// During database restore, WordPress bootstrap (admin-ajax.php) can intermittently fail
			// while core tables are being replaced. The UI may only be able to read the final
			// \"completed\" state after things stabilize. If we delete the state file too quickly,
			// the restore continues in the background but the UI freezes with \"Restore not found\".
			// Keep a grace window so the UI can reliably read the final state after DB restore stabilizes.
			// The WP-Cron cleanup is scheduled with a delay, so align the fallback GC window accordingly.
			if ( false !== $file_mtime && $file_mtime >= $fifteen_minutes_ago ) {
				continue;
			}

			if ( ! empty( $state_id ) ) {
				asenha_site_backup_cleanup_restore_artifacts( $state_id, $backup_dir_for_state );
			}
			continue;
		}

		// Check for stuck 'cleanup' phase states (older than 5 minutes)
		// This handles cases where the PHP script timed out during cleanup
		$five_minutes_ago = time() - ( 5 * MINUTE_IN_SECONDS );
		$is_cleanup_stuck = isset( $state['current_step'] ) && 'cleanup' === $state['current_step'];
		$is_running       = isset( $state['status'] ) && 'running' === $state['status'];

		if ( $is_cleanup_stuck && $is_running && false !== $file_mtime && $file_mtime < $five_minutes_ago ) {
			// State has been stuck in cleanup for over 5 minutes
			// The restore likely completed but the script timed out
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log( 'restore', 'info', __( 'Cleaned up stuck restore process (cleanup phase timeout)', 'admin-site-enhancements' ), array(
				'restore_id'  => $state_id,
				'state_file'  => basename( $state_file ),
				'stuck_since' => $file_mtime,
			) );

			if ( ! empty( $state_id ) ) {
				asenha_site_backup_cleanup_restore_artifacts( $state_id, $backup_dir_for_state );
			}
			continue;
		}

		// Check for stale in-progress states (older than 6 hours with no updates).
		// This handles cases where the PHP process crashed/timed out and never reached a final status.
		$status   = isset( $state['status'] ) ? (string) $state['status'] : '';
		$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
		$last_update = isset( $state['last_update'] ) ? (int) $state['last_update'] : 0;
		if ( $last_update <= 0 && false !== $file_mtime ) {
			$last_update = (int) $file_mtime;
		}

		if ( ! $is_final && $last_update > 0 && $last_update < $six_hours_ago ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log( 'restore', 'info', __( 'Cleaned up stale restore process (no updates for 6 hours)', 'admin-site-enhancements' ), array(
				'restore_id'   => $state_id,
				'state_file'   => basename( $state_file ),
				'last_update'  => $last_update,
				'status'       => $status,
			) );

			if ( ! empty( $state_id ) ) {
				asenha_site_backup_cleanup_restore_artifacts( $state_id, $backup_dir_for_state );
			}
			continue;
		}

		// Check if cleanup is pending and has cleanup paths (orphaned migration)
		$cleanup_pending   = isset( $state['cleanup_pending'] ) && $state['cleanup_pending'];
		$cleanup_completed = isset( $state['cleanup_completed'] ) && $state['cleanup_completed'];
		$has_cleanup_paths = isset( $state['cleanup_paths'] ) && is_array( $state['cleanup_paths'] );

		if ( false !== $file_mtime && $file_mtime < $one_hour_ago ) {
			if ( $cleanup_pending && ! $cleanup_completed && $has_cleanup_paths ) {
				// Perform cleanup of temp directory
				if ( ! empty( $state['cleanup_paths']['temp_dir'] ) && is_dir( $state['cleanup_paths']['temp_dir'] ) ) {
					$file_handler->delete_directory( $state['cleanup_paths']['temp_dir'] );

					// Log the cleanup
					$logger = new ASENHA_Site_Backup_Logger();
					$logger->log( 'migration', 'info', __( 'Cleaned up orphaned migration temp directory', 'admin-site-enhancements' ), array(
						'temp_dir'   => $state['cleanup_paths']['temp_dir'],
						'state_file' => basename( $state_file ),
					) );
				}

				// Update state file to mark cleanup completed
				$state['cleanup_pending']   = false;
				$state['cleanup_completed'] = true;

				file_put_contents( $state_file, wp_json_encode( $state, JSON_PRETTY_PRINT ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		// Clean up very old state files (older than 24 hours)
		$twenty_four_hours_ago = time() - ( 24 * HOUR_IN_SECONDS );
		if ( false !== $file_mtime && $file_mtime < $twenty_four_hours_ago ) {
			if ( ! empty( $state_id ) ) {
				// Delete associated transients
				delete_transient( 'asenha_migration_state_' . $state_id );
				delete_transient( 'asenha_restore_state_' . $state_id );
				delete_transient( 'asenha_transfer_session_' . $state_id );
			}

			// Delete the state file and lock files (best-effort).
			wp_delete_file( $state_file );
			if ( ! empty( $state_id ) ) {
				$helper->delete_restore_lock_file( $state_id, $backup_dir_for_state );
				$db_runner_lock = $backup_dir_for_state . '/restore_db_runner_lock_' . sanitize_file_name( $state_id ) . '.lock';
				if ( file_exists( $db_runner_lock ) ) {
					wp_delete_file( $db_runner_lock );
				}
			}
		}
	}

	// Collect import_url_state_*.json files across all candidate backup dirs.
	$import_state_files = array();
	foreach ( $backup_dirs as $dir ) {
		$dir = (string) $dir;
		if ( empty( $dir ) || ! is_dir( $dir ) ) {
			continue;
		}

		$matches = glob( $dir . '/import_url_state_*.json' );
		if ( is_array( $matches ) ) {
			foreach ( $matches as $path ) {
				if ( is_string( $path ) && file_exists( $path ) ) {
					$import_state_files[] = $path;
				}
			}
			continue;
		}

		// glob() unavailable: scan directory entries for import_url_state_*.json.
		try {
			$iterator = new DirectoryIterator( $dir );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() || ! $entry->isFile() ) {
					continue;
				}
				$name = $entry->getFilename();
				if ( 0 !== strpos( $name, 'import_url_state_' ) || '.json' !== substr( $name, -5 ) ) {
					continue;
				}
				$import_state_files[] = $entry->getPathname();
			}
		} catch ( Exception $e ) {
			// Best-effort only.
		}
	}

	$import_state_files = array_values( array_unique( array_filter( $import_state_files ) ) );
	if ( ! empty( $import_state_files ) ) {
		$remote_import = new ASENHA_Site_Backup_Remote_Import();

		foreach ( $import_state_files as $state_file ) {
			$backup_dir_for_state = dirname( (string) $state_file );

			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content ) {
				continue;
			}

			$state = json_decode( $content, true );
			if ( ! is_array( $state ) ) {
				continue;
			}

			$file_mtime = filemtime( $state_file );

			// Extract ID from filename (import_url_state_XXXXX.json)
			$filename = basename( $state_file );
			$job_id   = '';
			if ( preg_match( '/^import_url_state_(.+)\.json$/', $filename, $matches ) ) {
				$job_id = $matches[1];
			}
			if ( empty( $job_id ) ) {
				continue;
			}

			$status     = isset( $state['status'] ) ? (string) $state['status'] : '';
			$is_final   = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
			$last_update = isset( $state['last_update'] ) ? (int) $state['last_update'] : 0;
			if ( $last_update <= 0 && false !== $file_mtime ) {
				$last_update = (int) $file_mtime;
			}

			if ( $is_final ) {
				// Keep a grace window so the UI can read the final state before GC deletes it.
				if ( false !== $file_mtime && $file_mtime >= $fifteen_minutes_ago ) {
					continue;
				}
				$remote_import->cleanup_job_artifacts( $job_id, $backup_dir_for_state );
				continue;
			}

			// Prune stale in-progress states (older than 6 hours with no updates).
			if ( $last_update > 0 && $last_update < $six_hours_ago ) {
				$remote_import->cleanup_job_artifacts( $job_id, $backup_dir_for_state );
				continue;
			}
		}
	}

	// Lightweight wp-content remnants GC (mapping/progress) for cases where WP-Cron didn't run.
	// 1) Clean up orphaned atomic-write temp mapping file, but only if it's not very recent.
	$mapping_tmp_file = WP_CONTENT_DIR . '/asenha-restore-dirs.json.tmp';
	if ( file_exists( $mapping_tmp_file ) ) {
		$mapping_tmp_mtime = filemtime( $mapping_tmp_file );
		if ( false !== $mapping_tmp_mtime && $mapping_tmp_mtime < $ten_minutes_ago ) {
			wp_delete_file( $mapping_tmp_file );
		}
	}

	// 2) Prune stale mappings from wp-content/asenha-restore-dirs.json (older than 6 hours).
	$helper->cleanup_stale_restore_dir_mappings( $six_hours_ago );

	// 3) Delete stale public restore progress JSON files older than 6 hours.
	$helper->cleanup_stale_public_restore_progress_files( $six_hours_ago );
	$helper->cleanup_public_progress_directory_if_empty( 'asenha-restore-progress' );

	// 4) Detect leftover ABSPATH DB runner scripts, surface them via admin notice, then delete after grace.
	$helper->sweep_leftover_db_runner_scripts();
}
add_action( 'plugins_loaded', 'asenha_check_orphaned_migration_cleanup', 15 );

/**
 * Check for and cleanup orphaned/stale backup artifacts.
 *
 * This is a fallback when WP-Cron is disabled or fails to run the scheduled
 * cleanup hook for completed backups.
 *
 * @since 8.7.0
 */
function asenha_check_orphaned_backup_cleanup() {
	if ( asenha_site_backup_is_cron_or_cli_context() ) {
		return;
	}

	$helper     = new ASENHA_Site_Backup_Helper();
	$backup_dir = $helper->get_backup_directory();

	if ( empty( $backup_dir ) || ! is_dir( $backup_dir ) ) {
		return;
	}

	$now                 = time();
	$cleanup_grace_window = 15 * MINUTE_IN_SECONDS;
	$temp_stale_cutoff    = 60 * MINUTE_IN_SECONDS;

	// 1) Cleanup old completed/failed/cancelled backup states.
	$state_files = glob( $backup_dir . '/backup_state_*.json' );
	if ( is_array( $state_files ) ) {
		foreach ( $state_files as $state_file ) {
			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content ) {
				continue;
			}

			$state = json_decode( $content, true );
			if ( ! is_array( $state ) ) {
				continue;
			}

			$file_mtime = filemtime( $state_file );
			$filename   = basename( $state_file );
			$backup_id  = '';
			if ( preg_match( '/^backup_state_(.+)\.json$/', $filename, $matches ) ) {
				$backup_id = (string) $matches[1];
			}
			if ( empty( $backup_id ) ) {
				continue;
			}

			$status = isset( $state['status'] ) ? (string) $state['status'] : '';
			$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
			if ( ! $is_final ) {
				continue;
			}

			$cleanup_scheduled_at = isset( $state['cleanup_scheduled_at'] ) ? (int) $state['cleanup_scheduled_at'] : 0;
			$is_overdue_by_schedule = ( $cleanup_scheduled_at > 0 && $cleanup_scheduled_at < ( $now - $cleanup_grace_window ) );
			$is_old_by_mtime        = ( false !== $file_mtime && $file_mtime < ( $now - $temp_stale_cutoff ) );

			if ( $is_overdue_by_schedule || $is_old_by_mtime ) {
				asenha_site_backup_cleanup_backup_artifacts( $backup_id, $backup_dir, false );
			}
		}
	}

	// 2) Cleanup orphaned temp_* directories older than 60 minutes with no active running state.
	try {
		$iterator = new DirectoryIterator( $backup_dir );
		foreach ( $iterator as $entry ) {
			if ( $entry->isDot() || ! $entry->isDir() ) {
				continue;
			}

			$name = $entry->getFilename();
			if ( 0 !== strpos( $name, 'temp_' ) ) {
				continue;
			}

			$mtime = $entry->getMTime();
			if ( $mtime >= ( $now - $temp_stale_cutoff ) ) {
				continue;
			}

			$backup_id = substr( $name, 5 ); // Remove 'temp_' prefix.
			if ( empty( $backup_id ) ) {
				continue;
			}

			$state = $helper->get_backup_state_file( $backup_id, $backup_dir );
			if ( false === $state ) {
				$state = get_transient( 'asenha_backup_state_' . $backup_id );
			}

			$is_running = ( is_array( $state ) && isset( $state['status'] ) && 'running' === $state['status'] );
			if ( $is_running ) {
				continue;
			}

			asenha_site_backup_cleanup_backup_artifacts( $backup_id, $backup_dir, true );
		}
	} catch ( Exception $e ) {
		// Best-effort only.
	}
}
add_action( 'plugins_loaded', 'asenha_check_orphaned_backup_cleanup', 16 );

/**
 * Mark one-time default policy seeding as completed.
 *
 * @since 8.7.0
 *
 * @return bool
 */
function asenha_site_backup_mark_policy_defaults_seeded() {
	$options = get_option( ASENHA_SLUG_U . '_extra', array() );
	if ( ! is_array( $options ) ) {
		$options = array();
	}
	if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
		$options['site_backup'] = array();
	}
	if ( ! empty( $options['site_backup']['policy_defaults_seeded'] ) ) {
		return true;
	}

	$options['site_backup']['policy_defaults_seeded'] = true;
	return (bool) update_option( ASENHA_SLUG_U . '_extra', $options );
}

/**
 * Seed default backup policies once when the module is first enabled.
 *
 * @since 8.7.0
 *
 * @return void
 */
function asenha_site_backup_seed_default_policies_once() {
	if ( ! class_exists( 'ASENHA_Site_Backup_Policies' ) ) {
		return;
	}

	$options = get_option( ASENHA_SLUG_U . '_extra', array() );
	if ( ! is_array( $options ) ) {
		$options = array();
	}
	if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
		$options['site_backup'] = array();
	}
	if ( ! empty( $options['site_backup']['policy_defaults_seeded'] ) ) {
		return;
	}

	$store    = new ASENHA_Site_Backup_Policies();
	$policies = $store->get_policies();
	if ( ! empty( $policies ) ) {
		asenha_site_backup_mark_policy_defaults_seeded();
		return;
	}

	// Default policies include failure notifications to the current administrator.
	if ( ! is_admin() || ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$current_user_id = get_current_user_id();
	if ( $current_user_id <= 0 ) {
		return;
	}

	$local_only_locations = array(
		'local_enabled'      => true,
		'remote_location_ids' => array(),
	);

	$primary_policy = array(
		'title'                         => __( 'Primary', 'admin-site-enhancements' ),
		'enabled'                       => true,
		'type'                          => 'full',
		'template_id'                   => '',
		'backup_method'                 => 'incremental',
		'multipart_enabled'             => true,
		'multipart_part_bytes'          => 256 * 1024 * 1024,
		'archive_encryption_enabled'    => false,
		'locations'                     => $local_only_locations,
		'frequency_key'                 => 'baseline_weekly_inc_daily',
		'schedule_time'                 => array(
			'mode'    => 'weekly',
			'weekday' => 1,
			'hour'    => 3,
			'minute'  => 0,
		),
		'retention'                     => array(
			'mode'           => 'period',
			'period_key'     => '1_month',
			'complete_count' => 10,
			'keep_all'       => false,
		),
		'failure_notification_user_ids' => array( (int) $current_user_id ),
	);

	$secondary_policy = array(
		'title'                         => __( 'Secondary', 'admin-site-enhancements' ),
		'enabled'                       => false,
		'type'                          => 'full',
		'template_id'                   => '',
		'backup_method'                 => 'baseline',
		'multipart_enabled'             => true,
		'multipart_part_bytes'          => 256 * 1024 * 1024,
		'archive_encryption_enabled'    => false,
		'locations'                     => $local_only_locations,
		'frequency_key'                 => 'monthly',
		'schedule_time'                 => array(
			'mode'   => 'monthly',
			'day'    => 1,
			'hour'   => 2,
			'minute' => 0,
		),
		'retention'                     => array(
			'mode'           => 'period',
			'period_key'     => '3_months',
			'complete_count' => 10,
			'keep_all'       => false,
		),
		'failure_notification_user_ids' => array( (int) $current_user_id ),
	);

	$created_policy_ids = array();

	$created_primary = $store->create_policy( $primary_policy );
	if ( is_wp_error( $created_primary ) || ! is_array( $created_primary ) || empty( $created_primary['id'] ) ) {
		return;
	}
	$created_policy_ids[] = sanitize_text_field( (string) $created_primary['id'] );

	$created_secondary = $store->create_policy( $secondary_policy );
	if ( is_wp_error( $created_secondary ) || ! is_array( $created_secondary ) || empty( $created_secondary['id'] ) ) {
		// Best effort rollback to avoid saving only one default policy.
		foreach ( $created_policy_ids as $created_policy_id ) {
			$store->delete_policy( $created_policy_id );
		}
		return;
	}

	asenha_site_backup_mark_policy_defaults_seeded();
}

/**
 * Initialize Site Backup module
 */
function asenha_site_backup_init() {
	if ( ! class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
		return;
	}

	// Ensure the backup logs table exists
	// This handles the case when the module is enabled via settings toggle
	// (activation hook is not fired in this scenario)
	$logger = new ASENHA_Site_Backup_Logger();
	if ( ! $logger->table_exists() ) {
		$logger->create_table();
	}

	// Initialize helper (server detection, etc.)
	$helper = new ASENHA_Site_Backup_Helper();
	$helper->init();

	// Register REST worker fallback on every request so wp-json loopbacks can dispatch.
	$backup_worker_rest_admin = new ASENHA_Site_Backup_Admin();
	add_action( 'rest_api_init', array( $backup_worker_rest_admin, 'register_backup_worker_rest_route' ) );
	
	// Initialize admin features
	if ( is_admin() ) {
		$admin = new ASENHA_Site_Backup_Admin();
		$admin->init();
		
		$admin_page = new ASENHA_Site_Backup_Admin_Page();
		$admin_page->init();

		// Google Drive OAuth handlers (remote location).
		if ( class_exists( 'ASENHA_Site_Backup_Google_Drive_OAuth' ) ) {
			$gdrive = new ASENHA_Site_Backup_Google_Drive_OAuth();
			$gdrive->init();
		}

		// Dropbox OAuth handlers (remote location).
		if ( class_exists( 'ASENHA_Site_Backup_Dropbox_OAuth' ) ) {
			$dropbox = new ASENHA_Site_Backup_Dropbox_OAuth();
			$dropbox->init();
		}
	}
	
	// Initialize backup engine
	$backup = new ASENHA_Site_Backup_Backup();
	$backup->init();

	// Seed default policies once so first-time users start with sane automation defaults.
	asenha_site_backup_seed_default_policies_once();

	// Keep policy schedules in sync even when no admin page is loaded.
	// Throttle reconciliation to at most once every 5 minutes on normal requests
	// to reduce overhead on wp-cron.php requests and prevent log noise from
	// per-request reconciliation when a policy event is overdue.
	$reconcile_throttle_key = 'asenha_policy_reconcile_last';
	$should_reconcile       = false;

	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		// Always reconcile during cron so the policy event is present before dispatch.
		$should_reconcile = true;
	} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
		// WP-CLI listing/bootstrap must stay cheap; do not rewrite schedules here.
		$should_reconcile = false;
	} elseif ( is_admin() && isset( $_GET['page'] ) && 'admin-site-enhancements' === $_GET['page'] ) {
		// Always reconcile on the ASE settings page for immediate feedback.
		$should_reconcile = true;
	} elseif ( false === get_transient( $reconcile_throttle_key ) ) {
		// Throttled reconciliation for all other requests (front-end, REST, etc.).
		$should_reconcile = true;
	}

	if ( $should_reconcile ) {
		if ( class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
			$policy_admin = new ASENHA_Site_Backup_Admin();
			$policy_admin->reconcile_policy_schedules();
		}
		set_transient( $reconcile_throttle_key, 1, 5 * MINUTE_IN_SECONDS );
	}
	
	// Initialize restore engine
	$restore = new ASENHA_Site_Backup_Restore();
	$restore->init();

	// Initialize Transfer REST API (for direct site-to-site transfers)
	$transfer_api = new ASENHA_Site_Backup_Transfer_API();
	$transfer_api->init();

	// Initialize Storage REST API (for wp_site storage operations)
	$storage_api = new ASENHA_Site_Backup_Storage_API();
	$storage_api->init();

	// Initialize Origin notify API (storage -> origin deletions)
	$origin_notify_api = new ASENHA_Site_Backup_Origin_Storage_Notify_API();
	$origin_notify_api->init();

	// Initialize Sync REST API (push/pull site-to-site sync)
	$sync_api = new ASENHA_Site_Backup_Sync_API();
	$sync_api->init();
}

/**
 * Cleanup stale sync state files and progress files.
 *
 * Removes sync_state_*.json files older than 6 hours and
 * public progress files older than 1 hour. Also removes the public
 * sync progress directory when no sync progress files remain.
 *
 * @since 8.7.0
 */
function asenha_check_orphaned_sync_cleanup() {
	if ( asenha_site_backup_is_cron_or_cli_context() ) {
		return;
	}

	$helper     = new ASENHA_Site_Backup_Helper();
	$backup_dir = $helper->get_backup_directory();

	if ( ! empty( $backup_dir ) && is_dir( $backup_dir ) ) {
		$six_hours_ago = time() - ( 6 * HOUR_IN_SECONDS );

		$state_files = glob( $backup_dir . '/sync_state_*.json' );
		if ( is_array( $state_files ) ) {
			foreach ( $state_files as $state_file ) {
				$mtime = filemtime( $state_file );
				if ( false !== $mtime && $mtime < $six_hours_ago ) {
					wp_delete_file( $state_file );
				}
			}
		}
	}

	// Clean up public progress files.
	$progress_dir = WP_CONTENT_DIR . '/asenha-sync-progress';
	if ( is_dir( $progress_dir ) ) {
		$one_hour_ago = time() - HOUR_IN_SECONDS;

		$progress_files = glob( $progress_dir . '/sync_*.json' );
		if ( is_array( $progress_files ) ) {
			foreach ( $progress_files as $progress_file ) {
				$mtime = filemtime( $progress_file );
				if ( false !== $mtime && $mtime < $one_hour_ago ) {
					wp_delete_file( $progress_file );
				}
			}
		}

		$remaining_sync_files = glob( $progress_dir . '/sync_*.json' );
		if ( is_array( $remaining_sync_files ) && ! empty( $remaining_sync_files ) ) {
			return;
		}

		$has_unknown_entries = false;
		try {
			$iterator = new DirectoryIterator( $progress_dir );
			foreach ( $iterator as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				if ( $entry->isFile() && in_array( $entry->getFilename(), array( 'index.php', '.index.html' ), true ) ) {
					continue;
				}
				$has_unknown_entries = true;
				break;
			}
		} catch ( Exception $e ) {
			$has_unknown_entries = true;
		}

		if ( $has_unknown_entries ) {
			return;
		}

		foreach ( array( 'index.php', '.index.html' ) as $protection_file ) {
			$protection_path = $progress_dir . '/' . $protection_file;
			if ( file_exists( $protection_path ) ) {
				wp_delete_file( $protection_path );
			}
		}

		$wp_content_real   = realpath( WP_CONTENT_DIR );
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
}
add_action( 'plugins_loaded', 'asenha_check_orphaned_sync_cleanup', 17 );
add_action( 'plugins_loaded', 'asenha_site_backup_init', 20 );

/**
 * Process queued storage->origin deletion notifications (best-effort).
 *
 * @since 8.7.0
 *
 * @return void
 */
function asenha_storage_notify_queue_process_callback() {
	$options = get_option( ASENHA_SLUG_U . '_extra', array() );
	if ( ! is_array( $options ) ) {
		return;
	}
	if ( empty( $options['site_backup']['storage'] ) || ! is_array( $options['site_backup']['storage'] ) ) {
		return;
	}

	$storage = $options['site_backup']['storage'];
	$queue   = isset( $storage['notify_queue'] ) && is_array( $storage['notify_queue'] ) ? $storage['notify_queue'] : array();
	if ( empty( $queue ) ) {
		return;
	}

	$helper = new ASENHA_Site_Backup_Helper();
	$crypto = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( ASENHA_SLUG_U . '_extra' ) : null;
	$now    = time();

	$origins = isset( $storage['origins'] ) && is_array( $storage['origins'] ) ? $storage['origins'] : array();
	$new_queue = array();

	foreach ( $queue as $key => $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$origin_id = isset( $item['origin_id'] ) ? sanitize_text_field( (string) $item['origin_id'] ) : '';
		$filename  = isset( $item['filename'] ) ? $helper->sanitize_backup_filename_basename( (string) $item['filename'] ) : '';
		$next_attempt = isset( $item['next_attempt'] ) ? (int) $item['next_attempt'] : 0;
		if ( '' === $origin_id || '' === $filename ) {
			continue;
		}
		if ( $next_attempt > 0 && $next_attempt > $now ) {
			$new_queue[ (string) $key ] = $item;
			continue;
		}

		// Find origin record.
		$origin = null;
		foreach ( (array) $origins as $o ) {
			if ( is_array( $o ) && isset( $o['origin_id'] ) && (string) $o['origin_id'] === $origin_id ) {
				$origin = $o;
				break;
			}
		}
		if ( ! is_array( $origin ) ) {
			continue;
		}

		$origin_url = isset( $origin['origin_site_url'] ) ? esc_url_raw( (string) $origin['origin_site_url'] ) : '';
		$origin_url = untrailingslashit( $origin_url );
		if ( '' === $origin_url ) {
			continue;
		}

		$payload = isset( $origin['secret_payload'] ) && is_array( $origin['secret_payload'] ) ? $origin['secret_payload'] : array();
		$secret  = '';
		if ( $crypto instanceof ASENHA_Site_Backup_Crypto ) {
			$secret = $crypto->decrypt_secret( $payload );
		} elseif ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ) {
			$secret = (string) $payload['plaintext'];
		}
		$secret = (string) $secret;
		if ( '' === $secret ) {
			continue;
		}

		$endpoint = trailingslashit( $origin_url ) . 'wp-json/asenha/v1/storage/notify-deleted';
		$body = array(
			'storage_site_url'  => get_site_url(),
			'storage_origin_id' => $origin_id,
			'origin_secret_key' => $secret,
			'filename'          => $filename,
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/json',
				),
				'body'        => wp_json_encode( $body ),
			)
		);

		$ok = false;
		$error = '';
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$ok   = ( $code >= 200 && $code < 300 );
			if ( ! $ok ) {
				$error = __( 'Origin notification failed.', 'admin-site-enhancements' );
			}
		}

		if ( $ok ) {
			continue; // Remove from queue.
		}

		$attempts = isset( $item['attempts'] ) ? max( 0, (int) $item['attempts'] ) + 1 : 1;
		$item['attempts']     = $attempts;
		$item['last_error']   = sanitize_text_field( (string) $error );
		$item['last_attempt'] = $now;
		$item['next_attempt'] = $now + min( 3600, (int) pow( 2, min( 6, $attempts ) ) * 60 );
		$new_queue[ (string) $key ] = $item;
	}

	$storage['notify_queue'] = $new_queue;
	$options['site_backup']['storage'] = $storage;
	update_option( ASENHA_SLUG_U . '_extra', $options );

	if ( ! empty( $new_queue ) && ! wp_next_scheduled( 'asenha_storage_notify_queue_process' ) ) {
		wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'asenha_storage_notify_queue_process' );
	}
}
add_action( 'asenha_storage_notify_queue_process', 'asenha_storage_notify_queue_process_callback' );

/**
 * Activation hook - create backup directory and database table
 */
function asenha_site_backup_activate() {
	// Create backup directory
	$helper = new ASENHA_Site_Backup_Helper();
	$helper->create_backup_directory();
	
	// Create database table for logs
	$logger = new ASENHA_Site_Backup_Logger();
	$logger->create_table();
}

/**
 * Deactivation hook
 */
function asenha_site_backup_deactivate() {
	// Clean up transients
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_asenha_backup_state_%' OR option_name LIKE '_transient_timeout_asenha_backup_state_%'" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_asenha_restore_state_%' OR option_name LIKE '_transient_timeout_asenha_restore_state_%'" );
}

