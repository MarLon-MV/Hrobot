<?php
/**
 * Site Backup Admin Page Class
 *
 * Handles the dedicated admin page under Tools > Backup and Migration.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Admin_Page
 */
class ASENHA_Site_Backup_Admin_Page {

	/**
	 * Page slug
	 *
	 * @var string
	 */
	private $page_slug = 'asenha-backup-migration';

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Cached policy titles keyed by policy ID.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string,string>|null
	 */
	private $policy_titles_by_id = null;

	/**
	 * Select option value for filtering archives created outside of backup policies (manual runs).
	 * Not a UUID; must not collide with policy_id values.
	 *
	 * @var string
	 */
	private const ARCHIVE_POLICY_FILTER_VALUE_MANUAL = '__asenha_manual__';

	/**
	 * Select option value for filtering archives that have a non-empty note.
	 *
	 * @var string
	 */
	private const ARCHIVE_POLICY_FILTER_VALUE_WITH_NOTES = '__asenha_with_notes__';

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
	}

	/**
	 * Initialize the admin page
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	/**
	 * Add admin menu
	 */
	public function add_admin_menu() {
		$hook_suffix = add_submenu_page(
			'tools.php',
			__( 'Backup and Migration', 'admin-site-enhancements' ),
			__( 'Backup and Migration', 'admin-site-enhancements' ),
			'manage_options',
			$this->page_slug,
			array( $this, 'render_page' )
		);

		if ( false !== $hook_suffix ) {
			add_action( 'load-' . $hook_suffix, array( $this, 'register_screen_options_filter' ) );
		}
	}

	/**
	 * Register filter to hide Screen Options for this module page.
	 *
	 * @return void
	 */
	public function register_screen_options_filter() {
		add_filter( 'screen_options_show_screen', array( $this, 'hide_screen_options' ), 10, 2 );
	}

	/**
	 * Hide Screen Options on Backup and Migration page only.
	 *
	 * @param bool      $show_screen Whether to show screen options.
	 * @param WP_Screen $screen      Current screen object.
	 * @return bool
	 */
	public function hide_screen_options( $show_screen, $screen ) {
		if ( is_object( $screen ) && isset( $screen->id ) && 'tools_page_' . $this->page_slug === $screen->id ) {
			return false;
		}

		return $show_screen;
	}

	/**
	 * Enqueue scripts and styles
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_scripts( $hook ) {
		if ( 'tools_page_' . $this->page_slug !== $hook ) {
			return;
		}
		global $wpdb;
		$restore_script_status = $this->helper->get_emergency_restore_script_status();

		$policy_failure_notification_enhancer = '';
		$admin_style_dependencies             = array();
		$admin_script_dependencies            = array( 'jquery', 'wp-date' );

		$select2_style_relative_path = 'includes/premium/form-builder/assets/css/select2.min.css';
		$select2_script_relative_path = 'includes/premium/form-builder/assets/js/select2.min.js';
		$chosen_style_relative_path  = 'includes/premium/form-builder/assets/css/chosen.css';
		$chosen_script_relative_path = 'includes/premium/form-builder/assets/js/chosen.jquery.js';

		$select2_style_absolute_path = ASENHA_PATH . $select2_style_relative_path;
		$select2_script_absolute_path = ASENHA_PATH . $select2_script_relative_path;
		$chosen_style_absolute_path  = ASENHA_PATH . $chosen_style_relative_path;
		$chosen_script_absolute_path = ASENHA_PATH . $chosen_script_relative_path;

		if ( file_exists( $select2_style_absolute_path ) ) {
			wp_enqueue_style(
				'asenha-site-backup-select2',
				ASENHA_URL . $select2_style_relative_path,
				array(),
				ASENHA_SITE_BACKUP_VERSION
			);
			$admin_style_dependencies[] = 'asenha-site-backup-select2';
		}

		if ( file_exists( $select2_script_absolute_path ) ) {
			wp_enqueue_script(
				'asenha-site-backup-select2',
				ASENHA_URL . $select2_script_relative_path,
				array( 'jquery' ),
				ASENHA_SITE_BACKUP_VERSION,
				true
			);
			$admin_script_dependencies[]          = 'asenha-site-backup-select2';
			$policy_failure_notification_enhancer = 'select2';
		} elseif ( file_exists( $chosen_script_absolute_path ) ) {
			wp_enqueue_script(
				'asenha-site-backup-chosen',
				ASENHA_URL . $chosen_script_relative_path,
				array( 'jquery' ),
				ASENHA_SITE_BACKUP_VERSION,
				true
			);
			$admin_script_dependencies[]          = 'asenha-site-backup-chosen';
			$policy_failure_notification_enhancer = 'chosen';

			if ( file_exists( $chosen_style_absolute_path ) ) {
				wp_enqueue_style(
					'asenha-site-backup-chosen',
					ASENHA_URL . $chosen_style_relative_path,
					array(),
					ASENHA_SITE_BACKUP_VERSION
				);
				$admin_style_dependencies[] = 'asenha-site-backup-chosen';
			}
		}

		wp_enqueue_style(
			'asenha-site-backup-admin',
			ASENHA_SITE_BACKUP_URL . 'assets/css/site-backup-admin.css',
			$admin_style_dependencies,
			ASENHA_SITE_BACKUP_VERSION
		);

		$admin_script_version = ASENHA_SITE_BACKUP_VERSION;
		$admin_script_path    = ASENHA_SITE_BACKUP_PATH . 'assets/js/site-backup-admin.js';
		if ( file_exists( $admin_script_path ) ) {
			$admin_script_version .= '-' . filemtime( $admin_script_path );
		}

		if ( user_can_richedit() ) {
			wp_enqueue_style( 'editor-buttons' );

			if ( function_exists( 'wp_enqueue_editor' ) ) {
				wp_enqueue_editor();
			}

			$archive_notes_script_path = ASENHA_SITE_BACKUP_PATH . 'assets/js/site-backup-archive-notes.js';
			$archive_notes_script_version = ASENHA_SITE_BACKUP_VERSION;
			if ( file_exists( $archive_notes_script_path ) ) {
				$archive_notes_script_version .= '-' . filemtime( $archive_notes_script_path );
			}

			wp_enqueue_script(
				'asenha-site-backup-archive-notes',
				ASENHA_SITE_BACKUP_URL . 'assets/js/site-backup-archive-notes.js',
				array( 'jquery', 'editor', 'wp-util' ),
				$archive_notes_script_version,
				true
			);
			$admin_script_dependencies[] = 'asenha-site-backup-archive-notes';
		}

		wp_enqueue_script(
			'asenha-site-backup-admin',
			ASENHA_SITE_BACKUP_URL . 'assets/js/site-backup-admin.js',
			$admin_script_dependencies,
			$admin_script_version,
			true
		);

		// Chunked upload defaults (filterable). The client may automatically reduce chunk size on HTTP 413.
		$chunk_bytes = (int) apply_filters( 'asenha_site_backup_upload_chunk_bytes', 2 * 1024 * 1024 ); // 2MB.
		if ( $chunk_bytes <= 0 ) {
			$chunk_bytes = 2 * 1024 * 1024;
		}
		$min_chunk_bytes = 256 * 1024; // 256KB.
		if ( $chunk_bytes < $min_chunk_bytes ) {
			$chunk_bytes = $min_chunk_bytes;
		}

		// Google Drive: origin-only URL for "Authorized JavaScript origins".
		$gdrive_js_origin = '';
		$gdrive_site_url  = get_site_url();
		$parsed           = wp_parse_url( (string) $gdrive_site_url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			$parsed = wp_parse_url( (string) get_home_url() );
		}
		if ( is_array( $parsed ) && ! empty( $parsed['host'] ) ) {
			$scheme = isset( $parsed['scheme'] ) && is_string( $parsed['scheme'] ) && '' !== $parsed['scheme'] ? $parsed['scheme'] : 'https';
			$host   = (string) $parsed['host'];
			$port   = isset( $parsed['port'] ) ? (int) $parsed['port'] : 0;
			$gdrive_js_origin = $scheme . '://' . $host . ( $port > 0 ? ( ':' . $port ) : '' );
			$gdrive_js_origin = esc_url_raw( $gdrive_js_origin );
		}

		$clock_date_format = (string) get_option( 'date_format', '' );
		$clock_time_format = (string) get_option( 'time_format', '' );
		if ( '' !== $clock_date_format && '' !== $clock_time_format ) {
			$clock_format = $clock_date_format . ', ' . $clock_time_format;
		} else {
			$clock_format = trim( $clock_date_format . ' ' . $clock_time_format );
		}
		if ( '' === $clock_format ) {
			$clock_format = 'Y-m-d H:i:s';
		}

		$clock_timezone = wp_timezone_string();
		if ( '' === $clock_timezone ) {
			$clock_gmt_offset = (float) get_option( 'gmt_offset', 0 );
			$clock_sign       = $clock_gmt_offset < 0 ? '-' : '+';
			$clock_abs_offset = abs( $clock_gmt_offset );
			$clock_hours      = (int) floor( $clock_abs_offset );
			$clock_minutes    = (int) round( ( $clock_abs_offset - $clock_hours ) * 60 );
			if ( 60 === $clock_minutes ) {
				$clock_hours++;
				$clock_minutes = 0;
			}
			$clock_timezone   = sprintf( '%s%02d:%02d', $clock_sign, $clock_hours, $clock_minutes );
		}

		$policy_failure_notification_users = $this->get_policy_failure_notification_users();
		$local_posts_providers             = array();
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
			$posts_coordinator = new ASENHA_Site_Backup_Sync_Posts();
			foreach ( $posts_coordinator->get_provider_ids() as $provider_id ) {
				$local_posts_providers[ $provider_id ] = $posts_coordinator->get_provider_capabilities( $provider_id );
			}
		}

		// Localize script
		wp_localize_script( 'asenha-site-backup-admin', 'asenhaSiteBackup', array(
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'adminPostUrl'    => admin_url( 'admin-post.php' ),
			'gdriveRedirectUri' => admin_url( 'admin-post.php?action=asenha_site_backup_gdrive_callback' ),
			'dropboxRedirectUri' => admin_url( 'admin-post.php?action=asenha_site_backup_dropbox_callback' ),
			'gdriveJavascriptOrigin' => $gdrive_js_origin,
			'nonce'           => wp_create_nonce( 'asenha_site_backup_nonce' ),
			'downloadUrl'     => admin_url( 'admin-ajax.php?action=asenha_download_backup' ),
			'loginUrl'        => wp_login_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=restore' ) ),
			'currentSiteUrl'  => get_site_url(),
			'currentHomeUrl'  => get_home_url(),
			'currentAbspath'  => ABSPATH,
			'siteUrl'         => get_site_url(),
			'abspath'         => ABSPATH,
			'restoreScript'   => $restore_script_status,
			'clock'           => array(
				'dateFormat'     => $clock_date_format,
				'timeFormat'     => $clock_time_format,
				'dateTimeFormat' => $clock_format,
				'timezone'       => $clock_timezone,
				'serverNow'      => time(),
			),
			// Used client-side to display DB table names without the WordPress table prefix.
			'dbPrefix'        => isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '',
			// Used client-side to detect multisite core tables (e.g. wp_3_posts) and network tables (e.g. wp_blogs).
			'dbBasePrefix'    => isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '',
			'postsProviders'  => $local_posts_providers,
			'upload'          => array(
				'maxBytes'      => (int) wp_max_upload_size(),
				'chunkBytes'    => (int) $chunk_bytes,
				'minChunkBytes' => (int) $min_chunk_bytes,
				'maxRetries'    => 3,
			),
			'strings'         => array(
				'confirmDelete'       => __( 'Are you sure you want to delete this backup? Deleting a baseline also deletes all incrementals in the same location. Deleting an incremental also deletes all downstream incrementals in the same location.', 'admin-site-enhancements' ),
				'confirmRestore'      => __( 'Are you sure you want to restore from this backup? This will overwrite your current site data.', 'admin-site-enhancements' ),
				'confirmMigration'    => __( 'Are you sure you want to import this backup archive? This will overwrite your current site data.', 'admin-site-enhancements' ),
				'confirmCleanupDeleteItem'  => __( 'Are you sure you want to delete this artifact?', 'admin-site-enhancements' ),
				'confirmCleanupDeleteGroup' => __( 'Are you sure you want to delete all artifacts for this operation?', 'admin-site-enhancements' ),
				'confirmCleanupDeleteAll'   => __( 'Are you sure you want to delete all artifacts? This cannot be undone.', 'admin-site-enhancements' ),
				'scanningArtifacts'         => __( 'Scanning', 'admin-site-enhancements' ),
				'noArtifactsFound'          => __( 'No artifacts found.', 'admin-site-enhancements' ),
				'cleanupGroupsLabel'        => __( 'groups', 'admin-site-enhancements' ),
				'cleanupItemsLabel'         => __( 'items', 'admin-site-enhancements' ),
				'cleanupArtifactsLabel'     => __( 'artifacts', 'admin-site-enhancements' ),
				'cleanupInvalidZipsLabel'   => __( 'invalid related zips', 'admin-site-enhancements' ),
				'cleanupDelete'             => __( 'Delete', 'admin-site-enhancements' ),
				'cleanupDeleteGroup'        => __( 'Delete group', 'admin-site-enhancements' ),
				'cleanupRelatedArchives'    => __( 'Related backup archives', 'admin-site-enhancements' ),
				'cleanupFilename'           => __( 'Filename', 'admin-site-enhancements' ),
				'cleanupSize'               => __( 'Size', 'admin-site-enhancements' ),
				'cleanupAge'                => __( 'Age', 'admin-site-enhancements' ),
				'cleanupStatus'             => __( 'Status', 'admin-site-enhancements' ),
				'cleanupActions'            => __( 'Actions', 'admin-site-enhancements' ),
				'cleanupValid'              => __( 'Valid', 'admin-site-enhancements' ),
				'cleanupInvalid'            => __( 'Invalid', 'admin-site-enhancements' ),
				'cleanupUnknown'            => __( 'Unknown', 'admin-site-enhancements' ),
				'backupUrlCopied'     => __( 'Backup URL copied to clipboard.', 'admin-site-enhancements' ),
				'copyFailed'          => __( 'Failed to copy URL to clipboard.', 'admin-site-enhancements' ),
				'copied'              => __( 'Copied', 'admin-site-enhancements' ),
				'backupStarted'       => __( 'Backup started', 'admin-site-enhancements' ),
				'backupCompleted'     => __( 'Backup completed successfully!', 'admin-site-enhancements' ),
				'backupFailed'        => __( 'Backup failed.', 'admin-site-enhancements' ),
				'backupCancelled'     => __( 'Backup cancelled.', 'admin-site-enhancements' ),
				'backupStepperMode'   => __( 'Loopback requests appear blocked on this server; running the backup in browser-driven mode.', 'admin-site-enhancements' ),
				'backupStepperRetryFailed' => __( 'Browser-driven backup steps could not continue after several retries. Progress polling is still running; you can wait or cancel and try again.', 'admin-site-enhancements' ),
				'importUrlStepperMode' => __( 'Loopback requests appear blocked on this server; downloading the archive in browser-driven mode.', 'admin-site-enhancements' ),
				'importUrlStepperRetryFailed' => __( 'Browser-driven download steps could not continue after several retries. You can wait or try transferring again.', 'admin-site-enhancements' ),
				'cancelling'          => __( 'Cancelling', 'admin-site-enhancements' ),
				'cancel'              => __( 'Cancel', 'admin-site-enhancements' ),
				'restoreStarted'      => __( 'Restore started', 'admin-site-enhancements' ),
				'restoreCompleted'    => __( 'Restore completed successfully!', 'admin-site-enhancements' ),
				'restoreFailed'       => __( 'Restore failed.', 'admin-site-enhancements' ),
				'uploadStarting'      => __( 'Starting upload', 'admin-site-enhancements' ),
				'uploading'           => __( 'Uploading', 'admin-site-enhancements' ),
				'uploadFinalizing'    => __( 'Finalizing upload', 'admin-site-enhancements' ),
				'uploadRetrying'      => __( 'Retrying upload', 'admin-site-enhancements' ),
				/* translators: %1$s: current file number, %2$s: total files, %3$s: total size (human), %4$s: filename, %5$s: file size (human) */
				'uploadingFilesAggregate' => __( 'Uploading %1$s of %2$s files (%3$s total): %4$s (%5$s)', 'admin-site-enhancements' ),
				'uploadCompleted'     => __( 'Upload completed!', 'admin-site-enhancements' ),
				'uploadFailed'        => __( 'Upload failed.', 'admin-site-enhancements' ),
				'upload413Hint'       => __( 'Upload rejected by server (HTTP 413). Please lower the chunk size or adjust your server/proxy request size limit.', 'admin-site-enhancements' ),
				'noBackups'           => __( 'No backups found.', 'admin-site-enhancements' ),
				'confirmClearLogs'    => __( 'Are you sure you want to clear all logs?', 'admin-site-enhancements' ),
				'confirmInstallRestoreScript'   => __( 'Install the emergency restore script into the WordPress root folder (ABSPATH)?', 'admin-site-enhancements' ),
				'confirmUninstallRestoreScript' => __( 'Remove the emergency restore script from the WordPress root folder (ABSPATH)?', 'admin-site-enhancements' ),
				'logsCleared'         => __( 'Logs cleared successfully.', 'admin-site-enhancements' ),
				'logMaxEntriesSaved'  => __( 'Settings saved.', 'admin-site-enhancements' ),
				'logMaxEntriesSaveFailed' => __( 'Could not save log retention setting.', 'admin-site-enhancements' ),
				'noLogs'              => __( 'No logs found.', 'admin-site-enhancements' ),
				'processing'          => __( 'Processing', 'admin-site-enhancements' ),
				'failed'              => __( 'Failed', 'admin-site-enhancements' ),
				'restoreScriptInstalled'   => __( 'Restore script installed.', 'admin-site-enhancements' ),
				'restoreScriptUninstalled' => __( 'Restore script removed.', 'admin-site-enhancements' ),
				'restoreScriptInstallFailed'   => __( 'Failed to install restore script.', 'admin-site-enhancements' ),
				'restoreScriptUninstallFailed' => __( 'Failed to remove restore script.', 'admin-site-enhancements' ),
				'elapsed'             => __( 'Elapsed:', 'admin-site-enhancements' ),
				'remaining'           => __( 'Remaining:', 'admin-site-enhancements' ),
				'migrationStarted'    => __( 'Migration started', 'admin-site-enhancements' ),
				'migrationCompleted'  => __( 'Migration completed successfully!', 'admin-site-enhancements' ),
				'migrationFailed'     => __( 'Migration failed.', 'admin-site-enhancements' ),
				'migrationFailedGeneric' => __( 'Migration failed. Please reload the page and check the logs for details.', 'admin-site-enhancements' ),
				'detectingPackage'    => __( 'Analyzing', 'admin-site-enhancements' ),
				'packageReady'        => __( 'Archive ready for import.', 'admin-site-enhancements' ),
				'urlChangeDetected'   => __( 'URL change detected. Search and replace will be performed.', 'admin-site-enhancements' ),
				'generateTransferKeyNow' => __( 'Generate Transfer Key Now', 'admin-site-enhancements' ),
				'transferKeyGenerated' => __( 'Transfer key generated. Copy it to the destination site.', 'admin-site-enhancements' ),
				'transferKeyExpired'  => __( 'Transfer key has expired. Generate a new one.', 'admin-site-enhancements' ),
				'transferStarted'     => __( 'Transfer started', 'admin-site-enhancements' ),
				'transferCompleted'   => __( 'Transfer completed successfully!', 'admin-site-enhancements' ),
				'transferFailed'      => __( 'Transfer failed.', 'admin-site-enhancements' ),
				'backupMethodLabel'   => __( 'Backup method', 'admin-site-enhancements' ),
				'backupMethodBaseline' => __( 'Baseline', 'admin-site-enhancements' ),
				'backupMethodIncremental' => __( 'Incremental (since baseline)', 'admin-site-enhancements' ),
				'incrementalFromBaselineLabel' => __( 'Incremental from a baseline (complete backup)', 'admin-site-enhancements' ),
				'baselineLabel'       => __( 'Baseline to use', 'admin-site-enhancements' ),
				'incrementalLabelSingular' => __( 'incremental', 'admin-site-enhancements' ),
				'incrementalLabelPlural' => __( 'incrementals', 'admin-site-enhancements' ),
				'latestLabel'         => __( 'Latest', 'admin-site-enhancements' ),
				/* translators: %1$d: incremental count, %2$s: incremental label, %3$s: total size, %4$s: latest label, %5$s: latest timestamp */
				'incrementalsSummaryTpl' => __( '%1$d %2$s | %3$s | %4$s: %5$s', 'admin-site-enhancements' ),
				'storageBaselineSingular' => __( 'baseline', 'admin-site-enhancements' ),
				'storageBaselinePlural'   => __( 'baselines', 'admin-site-enhancements' ),
				'storageArchivesOldestLabel' => __( 'Oldest', 'admin-site-enhancements' ),
				/* translators: %1$d: baseline count, %2$s: baseline label (singular or plural), %3$d: incremental count, %4$s: incremental label, %5$s: Oldest label, %6$s: oldest datetime, %7$s: Latest label, %8$s: latest datetime */
				'storageOriginArchivesSummaryTpl' => __( '%1$d %2$s | %3$d %4$s | %5$s: %6$s | %7$s: %8$s', 'admin-site-enhancements' ),
				'storageOriginArchivesToggleAria' => __( 'Show or hide backup archives for this site', 'admin-site-enhancements' ),
				'chooseBaseline'      => __( 'Choose a baseline', 'admin-site-enhancements' ),
				'loadingBaselines'    => __( 'Loading baselines…', 'admin-site-enhancements' ),
				'noEligibleBaselines' => __( 'No eligible baseline found. Run a baseline backup first.', 'admin-site-enhancements' ),
				'incrementalDestinationsLockedHint' => __( 'Locations are locked to match the selected baseline.', 'admin-site-enhancements' ),
				'incrementalDestinationsFallbackLocalOnly' => __( 'Some baseline remote locations are unavailable; this incremental will be stored locally only.', 'admin-site-enhancements' ),
				'incrementalMultipartLockedHint' => __( 'Split settings are locked to match the selected baseline.', 'admin-site-enhancements' ),
				'incrementalEncryptionLockedHint' => __( 'Archive encryption is locked to match the selected baseline.', 'admin-site-enhancements' ),
				'incrementalEncryptionReusePassphraseHint' => __( 'Archive encryption is locked to match the selected baseline. The baseline passphrase will be reused automatically.', 'admin-site-enhancements' ),
				'storageOriginUrlRequired' => __( 'Please enter an origin site URL.', 'admin-site-enhancements' ),
				'storageOriginAdded'       => __( 'Origin site added.', 'admin-site-enhancements' ),
				'storageOriginAddFailed'   => __( 'Failed to add origin site.', 'admin-site-enhancements' ),
				'storageOriginKeyRegenerated' => __( 'Secret key regenerated.', 'admin-site-enhancements' ),
				'storageOriginKeyRegenFailed' => __( 'Failed to regenerate secret key.', 'admin-site-enhancements' ),
				'storageSecretLabel'       => __( 'Secret key (treat this like a password).', 'admin-site-enhancements' ),
				'storageRegenerate'        => __( 'Regenerate', 'admin-site-enhancements' ),
				'storageArchivesHeading'   => __( 'Backup Archives', 'admin-site-enhancements' ),
				'storageArchivesPlaceholder' => __( 'Archive listing and actions will appear here.', 'admin-site-enhancements' ),
				'confirmStorageDeleteArchive' => __( 'Are you sure you want to delete this stored backup archive?', 'admin-site-enhancements' ),
				'storageArchiveDeleted'       => __( 'Archive deleted.', 'admin-site-enhancements' ),
				'storageDeleteSite'           => __( 'Delete Site', 'admin-site-enhancements' ),
				'storageManageSecretKey'      => __( 'Manage secret key', 'admin-site-enhancements' ),
				'storageDeleteStorageForThisSite' => __( 'Delete storage', 'admin-site-enhancements' ),
				'storageDeleteOriginBlocked'  => __( 'To delete storage for this site, you must delete all backup archives for this site first.', 'admin-site-enhancements' ),
				'confirmStorageDeleteOrigin'  => __( 'Are you sure you want to delete this origin site?', 'admin-site-enhancements' ),
				'storageOriginDeleted'        => __( 'Origin site deleted.', 'admin-site-enhancements' ),
				'storageExpandAllArchives'    => __( 'Expand All Archives', 'admin-site-enhancements' ),
				'storageCollapseAllArchives'  => __( 'Collapse All Archives', 'admin-site-enhancements' ),
				'expandNotes'                 => __( 'Expand Notes', 'admin-site-enhancements' ),
				'collapseNotes'               => __( 'Collapse Notes', 'admin-site-enhancements' ),
				'archiveNotePlaceholder'      => __( 'No note for this backup.', 'admin-site-enhancements' ),
				'archiveNoteEdit'             => __( 'Edit', 'admin-site-enhancements' ),
				'archiveNoteSave'             => __( 'Save', 'admin-site-enhancements' ),
				'archiveNoteCancel'           => __( 'Cancel', 'admin-site-enhancements' ),
				'archiveNoteToggleAria'       => __( 'Show or hide backup note', 'admin-site-enhancements' ),
				'archivePolicyFilterWithNotes' => __( 'With notes', 'admin-site-enhancements' ),
				'backupNotesLegend'           => __( 'Notes', 'admin-site-enhancements' ),
				'archiveNoteSaveFailed'       => __( 'Failed to save backup note.', 'admin-site-enhancements' ),
				'storageSortByLabel'          => __( 'Sort by', 'admin-site-enhancements' ),
				'storageSortBySiteName'       => __( 'Site name', 'admin-site-enhancements' ),
				'storageSortByTotalSize'      => __( 'Total size', 'admin-site-enhancements' ),
				'storageSortByRecency'        => __( 'Recency', 'admin-site-enhancements' ),
				'storageCopyThisStorageSiteUrl' => __( 'Copy This Storage Site URL', 'admin-site-enhancements' ),
				'secretCopied'           	 => __( 'Secret key copied to clipboard.', 'admin-site-enhancements' ),
				'locationTypeWpSiteShort'    => __( 'Another WordPress site', 'admin-site-enhancements' ),
				'locationTypeWpSite'      	 => __( 'Another WordPress site', 'admin-site-enhancements' ),
				'locationTypeWpSiteLabel'    => __( 'WP Site', 'admin-site-enhancements' ),
				// Amazon S3 location.
				'locationTypeS3'             => __( 'Amazon S3', 'admin-site-enhancements' ),
				's3Bucket'                   => __( 'Bucket', 'admin-site-enhancements' ),
				's3Region'                   => __( 'Region', 'admin-site-enhancements' ),
				's3Prefix'                   => __( 'Prefix', 'admin-site-enhancements' ),
				's3PrefixHelp'               => __( 'Optional. Objects will be stored under this prefix (folder).', 'admin-site-enhancements' ),
				's3AccessKeyId'              => __( 'Access Key ID', 'admin-site-enhancements' ),
				's3SecretAccessKey'          => __( 'Secret Access Key', 'admin-site-enhancements' ),
				's3SecretHintSet'            => __( 'Secret access key is set. Leave blank to keep the existing secret.', 'admin-site-enhancements' ),
				'testConnection'             => __( 'Test connection', 'admin-site-enhancements' ),
				's3TestConnection'           => __( 'Test Connection', 'admin-site-enhancements' ),
				's3TestingConnection'        => __( 'Testing…', 'admin-site-enhancements' ),
				's3TestSaveFirst'            => __( 'Please save this location before testing.', 'admin-site-enhancements' ),
				's3TestPermissionsHelp'      => __( 'Requires permission to put and delete objects in the bucket/prefix.', 'admin-site-enhancements' ),
				's3IamUsersLinkText'         => __( 'Create an IAM user and an access key first', 'admin-site-enhancements' ),
				's3PolicyJsonLabel'          => __( 'Policy JSON', 'admin-site-enhancements' ),
				's3PolicyInlinePolicyHelp'   => __( 'Create inline policy for the IAM user and copy the JSON there before clicking Test Connection.', 'admin-site-enhancements' ),
				// S3-compatible storage location.
				'locationTypeS3Compatible'   => __( 'S3-compatible storage', 'admin-site-enhancements' ),
				's3CompatibleEndpointUrl'    => __( 'Endpoint URL', 'admin-site-enhancements' ),
				's3CompatibleEndpointUrlHelp'=> __( 'Enter the full HTTPS endpoint URL for the storage service, e.g. https://<account>.r2.cloudflarestorage.com', 'admin-site-enhancements' ),
				's3CompatiblePathStyle'      => __( 'Use path-style requests', 'admin-site-enhancements' ),
				's3CompatiblePathStyleHelp'  => __( 'Enable this if your provider requires bucket names in the URL path instead of the hostname.', 'admin-site-enhancements' ),
				's3CompatibleSecretHintSet'  => __( 'Secret access key is set. Leave blank to keep the existing secret.', 'admin-site-enhancements' ),
				's3CompatibleTestSaveFirst'  => __( 'Please save this S3-compatible storage location before testing.', 'admin-site-enhancements' ),
				// Google Drive location.
				'locationTypeGoogleDrive'    => __( 'Google Drive', 'admin-site-enhancements' ),
				'gdriveClientId'             => __( 'Client ID', 'admin-site-enhancements' ),
				'gdriveClientSecret'         => __( 'Client secret', 'admin-site-enhancements' ),
				'gdriveClientSecretHintSet'  => __( 'Client secret is set. Leave blank to keep the existing secret.', 'admin-site-enhancements' ),
				'gdriveJavascriptOriginLabel'=> __( 'JavaScript origin', 'admin-site-enhancements' ),
				'gdriveJavascriptOriginHelp' => __( 'Add this exact URL to your Google Cloud OAuth client’s “Authorized JavaScript origins”.', 'admin-site-enhancements' ),
				'gdriveGettingCredentialsLink' => __( 'Getting your client ID and secret', 'admin-site-enhancements' ),
				'gdriveRedirectUriLabel'     => __( 'Redirect URI', 'admin-site-enhancements' ),
				'gdriveRedirectUriHelp'      => __( 'Add this exact URL to your Google Cloud OAuth client’s “Authorized redirect URIs”.', 'admin-site-enhancements' ),
				'gdriveConnect'              => __( 'Connect', 'admin-site-enhancements' ),
				'gdriveDisconnect'           => __( 'Disconnect', 'admin-site-enhancements' ),
				'gdriveResetFolder'          => __( 'Reset folder', 'admin-site-enhancements' ),
				'gdriveFolder'               => __( 'Folder', 'admin-site-enhancements' ),
				'gdriveOpenFolder'           => __( 'Open folder', 'admin-site-enhancements' ),
				'gdriveNotConnected'         => __( 'Not connected. Ensure Google Drive API is enabled in your Google Cloud project.', 'admin-site-enhancements' ),
				'gdriveConnectedAsPrefix'    => __( 'Connected as:', 'admin-site-enhancements' ),
				'gdriveSaveFirst'            => __( 'Please save this location before connecting.', 'admin-site-enhancements' ),
				'gdriveActionFailed'         => __( 'Google Drive action failed.', 'admin-site-enhancements' ),
				// Dropbox location.
				'locationTypeDropbox'        => __( 'Dropbox', 'admin-site-enhancements' ),
				'dropboxRedirectUriLabel'    => __( 'Redirect URI', 'admin-site-enhancements' ),
				'dropboxRedirectUriHelp'     => __( 'Add this exact URL to your Dropbox app’s “Redirect URIs”.', 'admin-site-enhancements' ),
				'dropboxAppKey'              => __( 'App key', 'admin-site-enhancements' ),
				'dropboxAppSecret'           => __( 'App secret', 'admin-site-enhancements' ),
				'dropboxAppSecretHintSet'    => __( 'App secret is set. Leave blank to keep the existing secret.', 'admin-site-enhancements' ),
				'dropboxGettingCredentialsLink' => __( 'Create an app to get the key and secret', 'admin-site-enhancements' ),
				'dropboxConnect'             => __( 'Connect', 'admin-site-enhancements' ),
				'dropboxDisconnect'          => __( 'Disconnect', 'admin-site-enhancements' ),
				'dropboxResetFolder'         => __( 'Reset folder', 'admin-site-enhancements' ),
				'dropboxFolder'              => __( 'Folder', 'admin-site-enhancements' ),
				'dropboxNotConnected'        => __( 'Not connected. Make sure files.metadata.read, files.content.write and files.content.read permissions are enabled in the app.', 'admin-site-enhancements' ),
				'dropboxConnectedAsPrefix'   => __( 'Connected as:', 'admin-site-enhancements' ),
				'dropboxSaveFirst'           => __( 'Please save this location before connecting.', 'admin-site-enhancements' ),
				'dropboxActionFailed'        => __( 'Dropbox action failed.', 'admin-site-enhancements' ),
				'storageSiteUrl'          => __( 'Storage site URL', 'admin-site-enhancements' ),
				'originSecretKey'         => __( 'Origin secret key', 'admin-site-enhancements' ),
				'originSecretKeyHelp'     => __( 'Paste the secret key generated on the storage site’s Storage tab for this origin site.', 'admin-site-enhancements' ),
				'originSecretHintSet'     => __( 'Secret key is set. Leave blank to keep the existing key.', 'admin-site-enhancements' ),
				'urlRequired'         => __( 'Please enter a URL.', 'admin-site-enhancements' ),
				'urlMustBeZipOrMeta'  => __( 'Please enter a direct .zip / .parts.json URL, or an asenha-sftp:// reference.', 'admin-site-enhancements' ),
				'multipartMissingMeta'   => __( 'Please include the .parts.json metadata file.', 'admin-site-enhancements' ),
				'multipartMultipleMeta'  => __( 'Please select exactly one .parts.json metadata file.', 'admin-site-enhancements' ),
				'multipartMissingParts'  => __( 'Please include all .partNNN files for this backup.', 'admin-site-enhancements' ),
				/* translators: %1$d: number of parts */
				'multipartUploadingSummary' => __( 'Uploading multi-part backup: %1$d parts + meta', 'admin-site-enhancements' ),
				'uploadMultipleNotSupported' => __( 'Please upload one backup archive at a time.', 'admin-site-enhancements' ),
				'downloadStarting'    => __( 'Starting download', 'admin-site-enhancements' ),
				'downloadCompleted'   => __( 'Download completed!', 'admin-site-enhancements' ),
				'connecting'          => __( 'Connecting to source site', 'admin-site-enhancements' ),
				'connectionFailed'    => __( 'Failed to connect to source site.', 'admin-site-enhancements' ),
				/* translators: Completion UI strings */
				'reloadPrompt'        => __( 'Click the button below to reload the page and log in again.', 'admin-site-enhancements' ),
				'reloadPromptBackup'  => __( 'Click the button below to reload and see the updated backup list.', 'admin-site-enhancements' ),
				'reloadPromptRestore' => __( 'Click the button below to reload the page.', 'admin-site-enhancements' ),
				'reloadNow'           => __( 'Reload Now', 'admin-site-enhancements' ),
				'loginPromptRestore'  => __( 'Click the button below to log in again.', 'admin-site-enhancements' ),
				'loginNow'            => __( 'Log In Now', 'admin-site-enhancements' ),
				'templateIncluded'    => __( 'Included', 'admin-site-enhancements' ),
				'templateExcluded'    => __( 'Excluded', 'admin-site-enhancements' ),
				'defaultTemplateTitleFull' => __( 'All database tables and files', 'admin-site-enhancements' ),
				'defaultTemplateTitleDatabase' => __( 'All database tables', 'admin-site-enhancements' ),
				'defaultTemplateTitleFiles' => __( 'All files in wp-content', 'admin-site-enhancements' ),
				'templateType'        => __( 'Type', 'admin-site-enhancements' ),
				'templateTitle'       => __( 'Title', 'admin-site-enhancements' ),
				'templateLabel'       => __( 'Template', 'admin-site-enhancements' ),
				'searchTablesPlaceholder' => __( 'Search tables…', 'admin-site-enhancements' ),
				'templateTitleRequired' => __( 'Template title is required.', 'admin-site-enhancements' ),
				'noTemplates'         => __( 'No templates found.', 'admin-site-enhancements' ),
				'noTables'            => __( 'No tables found.', 'admin-site-enhancements' ),
				/* translators: %s: number of database tables (comma-formatted) */
				'templateTablesCountSingle' => __( '%s table', 'admin-site-enhancements' ),
				/* translators: %s: number of database tables (comma-formatted) */
				'templateTablesCountPlural' => __( '%s tables', 'admin-site-enhancements' ),
				/* translators: %s: number of files (comma-formatted) */
				'templateFilesCountSingle'  => __( '%s file', 'admin-site-enhancements' ),
				/* translators: %s: number of files (comma-formatted) */
				'templateFilesCountPlural'  => __( '%s files', 'admin-site-enhancements' ),
				'alwaysExcluded'      => __( 'Always excluded', 'admin-site-enhancements' ),
				'templatePattern'     => __( 'Pattern', 'admin-site-enhancements' ),
				'templatePatternExcludeSelected' => __( 'Exclude selected', 'admin-site-enhancements' ),
				'templatePatternIncludeSelected' => __( 'Include selected', 'admin-site-enhancements' ),
				'templatePatternColumn' => __( 'Pattern', 'admin-site-enhancements' ),
				'templatePatternExclusion' => __( 'Exclusion', 'admin-site-enhancements' ),
				'templatePatternInclusion' => __( 'Inclusion', 'admin-site-enhancements' ),
				'calculating'         => __( 'Calculating…', 'admin-site-enhancements' ),
				/* translators: %1$d: excluded tables count, %2$d: total tables count */
				'dbTablesExcludedSummary' => __( 'Excluded: %1$d of %2$d tables', 'admin-site-enhancements' ),
				/* translators: %1$d: included tables count, %2$d: total tables count */
				'dbTablesIncludedSummary' => __( 'Included: %1$d of %2$d tables', 'admin-site-enhancements' ),
				'dbBulkSelectLabel'   => __( 'Select:', 'admin-site-enhancements' ),
				'dbBulkCoreWpTables'  => __( 'core WP tables', 'admin-site-enhancements' ),
				'dbBulkAseTables'     => __( 'ASE tables', 'admin-site-enhancements' ),
				'dbBulkOtherNonCoreNonAseTables' => __( 'tables other than core WP tables and ASE tables', 'admin-site-enhancements' ),
				'dbBulkNone'          => __( 'none', 'admin-site-enhancements' ),
				'templateTabDatabase' => __( 'Database', 'admin-site-enhancements' ),
				'templateTabFiles'    => __( 'Files', 'admin-site-enhancements' ),
				'editTemplate'    		=> __( 'Edit Backup Template', 'admin-site-enhancements' ),
				'createTemplate'    	=> __( 'Create Backup Template', 'admin-site-enhancements' ),
				'editTemplateShort'    => __( 'Edit template', 'admin-site-enhancements' ),
				'createTemplateShort'  => __( 'Create template', 'admin-site-enhancements' ),
				'chooseTemplate'        => __( 'Choose a template', 'admin-site-enhancements' ),
				'chooseTemplateShort'   => __( 'Backup template', 'admin-site-enhancements' ),
				'startBackup'           => __( 'Backup Now', 'admin-site-enhancements' ),
				'createPolicy'          => __( 'Create Backup Policy', 'admin-site-enhancements' ),
				'editPolicy'            => __( 'Edit Backup Policy', 'admin-site-enhancements' ),
				'policyTitle'           => __( 'Policy title', 'admin-site-enhancements' ),
				'policyTitleAndStatus'  => __( 'Title & Status', 'admin-site-enhancements' ),
				'policyBackup'          => __( 'Backup', 'admin-site-enhancements' ),
				'policyType'            => __( 'What to backup', 'admin-site-enhancements' ),
				'policyBackupMethod'    => __( 'Backup method', 'admin-site-enhancements' ),
				'policyLocations'       => __( 'Locations', 'admin-site-enhancements' ),
				'policyFrequency'       => __( 'Frequency', 'admin-site-enhancements' ),
				'policyFrequencyRetention' => __( 'Frequency & Retention', 'admin-site-enhancements' ),
				'policyTime'            => __( 'Time', 'admin-site-enhancements' ),
				'policyTimeDayPrefix'   => __( 'Day', 'admin-site-enhancements' ),
				'policyTimePickStartDate' => __( 'Pick a start date', 'admin-site-enhancements' ),
				'policyNextRunsLabel'   => __( 'Next runs', 'admin-site-enhancements' ),
				'policyFirstRunLabel'   => __( 'Next run', 'admin-site-enhancements' ),
				'policyFirstSuccessfulRunLabel' => __( 'First run', 'admin-site-enhancements' ),
				'policySecondRunLabel'  => __( 'Subsequent run', 'admin-site-enhancements' ),
				'policyFirstRunLoading' => __( 'Calculating…', 'admin-site-enhancements' ),
				'policyFirstRunUnavailable' => __( 'Not available.', 'admin-site-enhancements' ),
				'policyMethodCompleteShort' => __( 'Complete', 'admin-site-enhancements' ),
				'policyMethodIncrementalShort' => __( 'Incremental', 'admin-site-enhancements' ),
				'policyRetention'       => __( 'Retention', 'admin-site-enhancements' ),
				'policyStorage'         => __( 'Storage', 'admin-site-enhancements' ),
				'policyStorageEstimate' => __( 'Storage requirements estimate', 'admin-site-enhancements' ),
				'policyEstimatedLabel'  => __( 'Estimated:', 'admin-site-enhancements' ),
				'policyCurrentLabel'    => __( 'Current', 'admin-site-enhancements' ),
				'policyMaximumLabel'    => __( 'Estimated max', 'admin-site-enhancements' ),
				'policyNextRun'         => __( 'Next run', 'admin-site-enhancements' ),
				'policyRuns'            => __( 'Runs', 'admin-site-enhancements' ),
				'policyRunsInTotal'     => __( 'runs in total', 'admin-site-enhancements' ),
				'policyLastRun'         => __( 'Last run', 'admin-site-enhancements' ),
				'policyNextRunLabel'    => __( 'Next run', 'admin-site-enhancements' ),
				'policyEnabled'         => __( 'Enabled', 'admin-site-enhancements' ),
				'policyRunNow'          => __( 'Run Now', 'admin-site-enhancements' ),
				'policyNoPolicies'      => __( 'No policies found.', 'admin-site-enhancements' ),
				/* translators: %s: number of enabled backup policies (formatted per locale). */
				'policyStatusEnabledSingular' => __( '%s backup policy enabled', 'admin-site-enhancements' ),
				/* translators: %s: number of enabled backup policies (formatted per locale). */
				'policyStatusEnabledPlural'   => __( '%s backup policies enabled', 'admin-site-enhancements' ),
				'policyStatusNoneEnabled'     => __( 'No backup policies enabled.', 'admin-site-enhancements' ),
				'policyStatusCreateNow'       => __( 'Create one now', 'admin-site-enhancements' ),
				'policySaved'           => __( 'Policy saved.', 'admin-site-enhancements' ),
				'policyDeleted'         => __( 'Policy deleted.', 'admin-site-enhancements' ),
				'policyDeleteConfirm'   => __( 'Are you sure you want to delete this policy?', 'admin-site-enhancements' ),
				'policyEstimateUnavailable' => __( 'Not enough data yet.', 'admin-site-enhancements' ),
				'policyDatabaseForcesCompleteOnly' => __( 'Database-only policies can only use complete backups.', 'admin-site-enhancements' ),
				'localStorageLabel'     => __( 'Local storage', 'admin-site-enhancements' ),
				'policySplitEncrypt'    => __( 'Split / Encrypt', 'admin-site-enhancements' ),
				'policySplitLargeBackups' => __( 'Split large backups', 'admin-site-enhancements' ),
				'policySplitShort'      => __( 'Split', 'admin-site-enhancements' ),
				'policyEncryptArchive'  => __( 'Encrypt backup archive (AES-256)', 'admin-site-enhancements' ),
				'policyEncryptedShort'  => __( 'Encrypted', 'admin-site-enhancements' ),
				'policyArchivePassphrase' => __( 'Archive passphrase', 'admin-site-enhancements' ),
				'policyArchivePassphraseConfirm' => __( 'Confirm passphrase', 'admin-site-enhancements' ),
				'policyExistingPassphraseHint' => __( 'A passphrase is already saved for this policy. Leave fields blank to keep it.', 'admin-site-enhancements' ),
				'policyRetentionModePeriod' => __( 'Period', 'admin-site-enhancements' ),
				'policyRetentionModeCount' => __( 'Count', 'admin-site-enhancements' ),
				'policyKeepAsManyAsPossible' => __( 'Keep as many complete backup chains as possible', 'admin-site-enhancements' ),
				'policyFailureNotification' => __( 'Failure notification', 'admin-site-enhancements' ),
				'policyFailureNotificationUsers' => __( 'Notify these administrator users if this policy run fails', 'admin-site-enhancements' ),
				'policyFailureNotificationPlaceholder' => __( 'Select admin users', 'admin-site-enhancements' ),
				'policyFailureNotificationNoUsers' => __( 'No admin users found.', 'admin-site-enhancements' ),
				'policyCompleteBackupsLabel' => __( 'complete backups', 'admin-site-enhancements' ),
				'backupHeadingFull'     => __( 'Full Backup', 'admin-site-enhancements' ),
				'backupHeadingDatabase' => __( 'Database Backup', 'admin-site-enhancements' ),
				'backupHeadingFiles'    => __( 'Files Backup', 'admin-site-enhancements' ),
				// Locations (Backup > Locations).
				'location'              => __( 'Location', 'admin-site-enhancements' ),
				'enabled'               => __( 'Enabled', 'admin-site-enhancements' ),
				'status'                => __( 'Status', 'admin-site-enhancements' ),
				'actions'               => __( 'Actions', 'admin-site-enhancements' ),
				'edit'                  => __( 'Edit', 'admin-site-enhancements' ),
				'remove'                => __( 'Remove', 'admin-site-enhancements' ),
				'delete'                => __( 'Delete', 'admin-site-enhancements' ),
				'deleted'               => __( 'Deleted', 'admin-site-enhancements' ),
				'copy'                  => __( 'Copy', 'admin-site-enhancements' ),
				'save'                  => __( 'Save', 'admin-site-enhancements' ),
				'untitled'              => __( 'Untitled', 'admin-site-enhancements' ),
				'addLocation'           => __( 'Add Location', 'admin-site-enhancements' ),
				'editLocation'          => __( 'Edit Location', 'admin-site-enhancements' ),
				'close'              	=> __( 'Close', 'admin-site-enhancements' ),
				'dismiss'               => __( 'Dismiss', 'admin-site-enhancements' ),
				'expired'               => __( 'Expired', 'admin-site-enhancements' ),
				'importSite'            => __( 'Import Site', 'admin-site-enhancements' ),
				'packageTypeFull'       => __( 'Full', 'admin-site-enhancements' ),
				'locationType'          => __( 'Type', 'admin-site-enhancements' ),
				'locationTitle'         => __( 'Title', 'admin-site-enhancements' ),
				'locationTitleRequired' => __( 'Location title is required.', 'admin-site-enhancements' ),
				'locationSaved'         => __( 'Location saved. Please test the connection.', 'admin-site-enhancements' ),
				'locationSavedTestNotice' => __( 'Test the connection to make this location available as a backup destination.', 'admin-site-enhancements' ),
				'locationDeleteBlocked' => __( 'Cannot delete: backups exist in this location.', 'admin-site-enhancements' ),
				'locationTypeSftp'       => __( 'SFTP', 'admin-site-enhancements' ),
				'locationTypeWebdav'     => __( 'WebDAV', 'admin-site-enhancements' ),
				'remoteLocation'         => __( 'Remote location', 'admin-site-enhancements' ),
				'noRemoteLocations'     => __( 'No remote locations yet.', 'admin-site-enhancements' ),
				'noConnectedRemoteLocations' => __( 'No enabled and connected remote locations.', 'admin-site-enhancements' ),
				'browseFolders'         => __( 'Browse folders', 'admin-site-enhancements' ),
				'webdavUrl'             => __( 'WebDAV URL', 'admin-site-enhancements' ),
				'webdavUrlHelp'         => __( 'Enter the full HTTPS WebDAV endpoint URL, for example https://cloud.example.com/remote.php/dav/files/username', 'admin-site-enhancements' ),
				'host'                  => __( 'Host', 'admin-site-enhancements' ),
				'port'                  => __( 'Port', 'admin-site-enhancements' ),
				'username'              => __( 'Username', 'admin-site-enhancements' ),
				'password'              => __( 'Password', 'admin-site-enhancements' ),
				'path'                  => __( 'Path', 'admin-site-enhancements' ),
				'sftpPasswordHintSet'   => __( 'Password is set. Leave blank to keep the existing password.', 'admin-site-enhancements' ),
				'webdavPasswordHintSet' => __( 'Password is set. Leave blank to keep the existing password.', 'admin-site-enhancements' ),
				'webdavPathHelp'        => __( 'Optional folder path inside the WebDAV root where backup files should be stored.', 'admin-site-enhancements' ),
				'webdavTestSaveFirst'   => __( 'Please save this WebDAV location before testing.', 'admin-site-enhancements' ),
				'sftpSaveSuccess'       => __( 'SFTP settings saved.', 'admin-site-enhancements' ),
				'sftpSaveFailed'        => __( 'Failed to save SFTP settings.', 'admin-site-enhancements' ),
				'sftpBrowseRequiresSave'=> __( 'Please enter SFTP host and username and save settings before browsing.', 'admin-site-enhancements' ),
				'sftpBrowseRequiresTest'=> __( 'Please test the SFTP connection before browsing folders.', 'admin-site-enhancements' ),
				'sftpBrowseLoadFailed'  => __( 'Failed to load remote folders. Make sure SFTP settings are saved (including password).', 'admin-site-enhancements' ),
				'sftpSelectFolderTitle' => __( 'Select SFTP folder', 'admin-site-enhancements' ),
				'sftpSelectFolderDesc'  => __( 'Browse the remote server and select a folder.', 'admin-site-enhancements' ),
				'selectedLabel'         => __( 'Selected:', 'admin-site-enhancements' ),
				'sftpUseThisPath'       => __( 'Use this path', 'admin-site-enhancements' ),
				'loading'               => __( 'Loading…', 'admin-site-enhancements' ),
				'loadMore'              => __( 'Load more…', 'admin-site-enhancements' ),
				'failedToLoad'          => __( 'Failed to load.', 'admin-site-enhancements' ),
				'failedToLoadRemoteLocations' => __( 'Failed to load remote locations.', 'admin-site-enhancements' ),
				'failedToLoadTemplates' => __( 'Failed to load templates.', 'admin-site-enhancements' ),
				'failedToLoadTables'    => __( 'Failed to load tables.', 'admin-site-enhancements' ),
				'failedToLoadWpContent' => __( 'Failed to load wp-content.', 'admin-site-enhancements' ),
				'requestFailed'         => __( 'Request failed.', 'admin-site-enhancements' ),
				'createFolder'          => __( 'Create folder', 'admin-site-enhancements' ),
				'createFolderPrompt'    => __( 'Folder name', 'admin-site-enhancements' ),
				'createFolderNameRequired' => __( 'Folder name is required.', 'admin-site-enhancements' ),
				'createFolderSuccess'   => __( 'Folder created.', 'admin-site-enhancements' ),
				'createFolderFailed'    => __( 'Failed to create folder.', 'admin-site-enhancements' ),
				/* translators: generic delete folder confirmation prompt */
				'deleteFolderConfirm'   => __( 'Delete this folder and all of its contents?', 'admin-site-enhancements' ),
				'deleteFolderSuccess'   => __( 'Folder deleted.', 'admin-site-enhancements' ),
				'deleteFolderFailed'    => __( 'Failed to delete folder.', 'admin-site-enhancements' ),
				'toggleFolderAriaLabel' => __( 'Toggle folder', 'admin-site-enhancements' ),
				/* translators: %s: connection failure reason */
				'connectionStatusNotConnectedWithReason' => __( 'Not connected: %s', 'admin-site-enhancements' ),
				'connectionStatusNotAvailableDisabled'   => __( 'Not available (disabled)', 'admin-site-enhancements' ),
				'connectionStatusConnected'              => __( 'Connected', 'admin-site-enhancements' ),
				'connectionStatusConnectedDot'           => __( 'Connected.', 'admin-site-enhancements' ),
				'connectionStatusNotConnected'           => __( 'Not connected', 'admin-site-enhancements' ),
				'connectionStatusNotConnectedDot'        => __( 'Not connected.', 'admin-site-enhancements' ),
				'connectionStatusNotTestedDot'           => __( 'Not tested.', 'admin-site-enhancements' ),
				'locationTestSaveFirst'                  => __( 'Please save this location before testing.', 'admin-site-enhancements' ),
				'testSucceeded'                          => __( 'Test succeeded.', 'admin-site-enhancements' ),
				'testFailed'                             => __( 'Test failed.', 'admin-site-enhancements' ),
				'failedToSaveLocation'                   => __( 'Failed to save location.', 'admin-site-enhancements' ),
				'failedToUpdateLocation'                 => __( 'Failed to update location.', 'admin-site-enhancements' ),
				'failedToDeleteLocation'                 => __( 'Failed to delete location.', 'admin-site-enhancements' ),
				'failedToCancelBackup'                   => __( 'Failed to cancel backup.', 'admin-site-enhancements' ),
				'failedToDeleteArchive'                  => __( 'Failed to delete archive.', 'admin-site-enhancements' ),
				'failedToDeleteOriginSite'               => __( 'Failed to delete origin site.', 'admin-site-enhancements' ),
				'invalidArtifactParameters'              => __( 'Invalid artifact parameters.', 'admin-site-enhancements' ),
				'invalidArchiveParameters'               => __( 'Invalid archive parameters.', 'admin-site-enhancements' ),
				'invalidGroup'                           => __( 'Invalid group.', 'admin-site-enhancements' ),
				'noBackupFileSpecified'                  => __( 'No backup file specified.', 'admin-site-enhancements' ),
				'selectPackageFirst'                     => __( 'Please select a package first.', 'admin-site-enhancements' ),
				'transferKeyCopied'                      => __( 'Transfer key copied to clipboard.', 'admin-site-enhancements' ),
				'failedToGenerateTransferKey'            => __( 'Failed to generate transfer key.', 'admin-site-enhancements' ),
				'transferKeyRequired'                    => __( 'Please enter a transfer key.', 'admin-site-enhancements' ),
				'backupArchivePassphraseRequired'        => __( 'Please enter an archive encryption passphrase.', 'admin-site-enhancements' ),
				'archivePassphraseMismatch'              => __( 'Archive passphrases do not match.', 'admin-site-enhancements' ),
				'restoreArchivePassphrasePrompt'         => __( 'This restore point is encrypted. Enter the archive passphrase, then click Restore again.', 'admin-site-enhancements' ),
				'restoreArchivePassphraseRetryPrompt'    => __( 'The archive passphrase was incorrect. Enter the correct passphrase, then click Restore again.', 'admin-site-enhancements' ),
				'transferArchivePassphraseRequired'      => __( 'Please enter an archive passphrase for transfer package encryption.', 'admin-site-enhancements' ),
				'transferArchivePassphraseMismatch'      => __( 'Archive passphrases do not match.', 'admin-site-enhancements' ),
				'migrationArchivePassphraseRequired'     => __( 'Please enter the archive passphrase to import this package.', 'admin-site-enhancements' ),
				'transferCancelled'                      => __( 'Transfer cancelled.', 'admin-site-enhancements' ),
				/* translators: %1$s: current archive number, %2$s: total archives */
				'importUrlDownloadingArchive'            => __( 'Downloading archive %1$s of %2$s', 'admin-site-enhancements' ),
				/* translators: %1$s: current file number, %2$s: total files */
				'importUrlDownloadingFiles'              => __( 'Downloading %1$s of %2$s files', 'admin-site-enhancements' ),
				/* translators: %1$s: total size (e.g., 123.45 MB) */
				'importUrlTotalSuffix'                   => __( '(%1$s total)', 'admin-site-enhancements' ),
				'transferPreparingImportTakingLonger'    => __( 'Preparing import is taking longer than expected. The transfer may still be running. Trying a fallback polling path in the background.', 'admin-site-enhancements' ),
				'restoreFilesTakingLonger'               => __( 'Restoring files is taking longer than expected. The restore may still be running. If this persists, check your server error log.', 'admin-site-enhancements' ),
				'restoreFilesStuck'                      => __( 'Restore appears to be stuck while restoring files. Please check your server error log and try again.', 'admin-site-enhancements' ),
				'templateNotFound'                       => __( 'Template not found.', 'admin-site-enhancements' ),
				'failedToDeleteTemplate'                 => __( 'Failed to delete template.', 'admin-site-enhancements' ),
				'failedToSaveTemplate'                   => __( 'Failed to save template.', 'admin-site-enhancements' ),
				'templateSaved'                          => __( 'Template saved.', 'admin-site-enhancements' ),
				// Sync tab strings.
				'syncCopied'              => __( 'Copied!', 'admin-site-enhancements' ),
				'syncSaved'               => __( 'Saved!', 'admin-site-enhancements' ),
				'syncRegenerateConfirm'   => __( 'Regenerate the secret key? Existing connections will stop working.', 'admin-site-enhancements' ),
				'syncEnterConnectionInfo' => __( 'Please paste the connection info from the remote site.', 'admin-site-enhancements' ),
				'syncConnectionFailed'    => __( 'Connection failed. Please check the connection info and try again.', 'admin-site-enhancements' ),
				'syncConnectedToPrefix'   => __( 'Connected to', 'admin-site-enhancements' ),
				'syncWordPressVersionShort' => __( 'WP ', 'admin-site-enhancements' ),
				'syncPhpVersionShort'     => __( 'PHP ', 'admin-site-enhancements' ),
				'syncDirectionDisallowedByRemote' => __( 'Disallowed', 'admin-site-enhancements' ),
				'syncNotConnected'        => __( 'Please connect to a remote site first.', 'admin-site-enhancements' ),
				'syncSelectWhatToSync'    => __( 'Please choose what to sync.', 'admin-site-enhancements' ),
				'syncSelectComponent'     => __( 'Please select at least one component to sync.', 'admin-site-enhancements' ),
				'syncPushConfirm'         => __( 'This will overwrite data on the remote site. Continue?', 'admin-site-enhancements' ),
				'syncPullConfirm'         => __( 'This will overwrite data on this site. Continue?', 'admin-site-enhancements' ),
				'syncInitializing'        => __( 'Initializing...', 'admin-site-enhancements' ),
				'syncStartFailed'         => __( 'Failed to start sync.', 'admin-site-enhancements' ),
				'syncCancelled'           => __( 'Sync cancelled.', 'admin-site-enhancements' ),
				'syncFailed'              => __( 'Sync failed.', 'admin-site-enhancements' ),
				'syncRemoteBootstrapFatalTitle'   => __( 'Remote WordPress is crashing during bootstrap.', 'admin-site-enhancements' ),
				// file path and line number where the remote fatal occurred
				/* translators: %s: error message */
				'syncRemoteBootstrapFatalLastError' => __( 'Last error: %s', 'admin-site-enhancements' ),
				/* translators: %s: error message */
				'syncRemoteBootstrapFatalMessageFmt' => __( 'Remote error: %s', 'admin-site-enhancements' ),
				'syncRemoteBootstrapFatalStep1'   => __( 'Open the destination\'s Plugins screen, deactivate the plugin causing the fatal, then resume the sync.', 'admin-site-enhancements' ),
				'syncRemoteBootstrapFatalOpenPlugins' => __( 'Open destination plugins screen', 'admin-site-enhancements' ),
				'syncPluginQuarantineKept' => __( 'Plugins remain quarantined so the destination can stay recoverable. Review the plugin error, then retry releasing plugins from the destination.', 'admin-site-enhancements' ),
				'syncPluginQuarantineReleased' => __( 'Destination plugins released after sync.', 'admin-site-enhancements' ),
				'syncCompleted'           => __( 'Sync completed.', 'admin-site-enhancements' ),
				'syncYes'                 => __( 'Yes', 'admin-site-enhancements' ),
				'syncNo'                  => __( 'No', 'admin-site-enhancements' ),
				'syncSearch'              => __( 'Search', 'admin-site-enhancements' ),
				'syncReplace'             => __( 'Replace', 'admin-site-enhancements' ),
				'syncLoadingList'         => __( 'Loading list...', 'admin-site-enhancements' ),
				'syncInventoryLoadFailed' => __( 'Failed to load the source list. Please try again.', 'admin-site-enhancements' ),
				'syncPostsLoading'        => __( 'Loading Posts providers...', 'admin-site-enhancements' ),
				'syncPostsEmpty'          => __( 'No provider-defined post types are available on the source site.', 'admin-site-enhancements' ),
				'syncPostsSelectType'     => __( 'Select at least one post type from the active Posts provider.', 'admin-site-enhancements' ),
				'syncPostsProviderASE'    => __( 'ASE', 'admin-site-enhancements' ),
				'syncPostsProviderACF'    => __( 'ACF', 'admin-site-enhancements' ),
				'syncPostsProviderACFPro' => __( 'ACF Pro', 'admin-site-enhancements' ),
				'syncPostsProviderMetaBox' => __( 'Meta Box', 'admin-site-enhancements' ),
				'syncPostsProviderMetaBoxAIO' => __( 'Meta Box AIO', 'admin-site-enhancements' ),
				'syncPostsProviderWordPressCore' => __( 'WordPress Core', 'admin-site-enhancements' ),
				'syncPostsContributorASE' => __( 'ASE Custom Field Groups', 'admin-site-enhancements' ),
				'syncPostsContributorACF' => __( 'ACF field groups', 'admin-site-enhancements' ),
				'syncPostsContributorMetaBox' => __( 'Meta Box field groups', 'admin-site-enhancements' ),
				/* translators: %1$s: contributor label, %2$d: group count, %3$d: field count. */
				'syncPostsContributorSummary' => __( '%1$s: %2$d groups, %3$d fields', 'admin-site-enhancements' ),
				/* translators: %1$s: contributor label. */
				'syncPostsContributorCapabilityMissing' => __( '%1$s is not available on the destination.', 'admin-site-enhancements' ),
				/* translators: %1$s: contributor label. */
				'syncPostsContributorCapabilityAIO' => __( '%1$s requires Meta Box AIO on the destination.', 'admin-site-enhancements' ),
				'syncPostsContributorCapabilityPro' => __( '%1$s requires ACF Pro on the destination.', 'admin-site-enhancements' ),
				'syncPostsContributorCapabilityASE' => __( 'ASE Custom Field Groups require the Custom Content Types module on the destination.', 'admin-site-enhancements' ),
				/* translators: %1$s: contributor label, %2$s: required extensions. */
				'syncPostsContributorCapabilityExtensions' => __( '%1$s requires destination extensions: %2$s.', 'admin-site-enhancements' ),
				/* translators: %1$s: contributor label, %2$s: required field types. */
				'syncPostsContributorCapabilityFieldTypes' => __( '%1$s requires destination field types: %2$s.', 'admin-site-enhancements' ),
				'syncPostsProviderStatus' => __( '%1$s available (%2$s)', 'admin-site-enhancements' ),
				'syncPostsProviderRequiredPro' => __( 'ACF Pro field types required: %1$s', 'admin-site-enhancements' ),
				'syncPostsProviderRequiredAIO' => __( 'Meta Box AIO extensions required: %1$s', 'admin-site-enhancements' ),
				'syncPostsProviderSourceCapability' => __( 'Source capability: %1$s', 'admin-site-enhancements' ),
				'syncPostsProviderDestinationCapability' => __( 'Destination capability: %1$s', 'admin-site-enhancements' ),
				'syncPostsProviderCapabilityUnknown' => __( 'Not reported', 'admin-site-enhancements' ),
				'syncPostsProviderCapabilityMissing' => __( 'Meta Box is not active on the destination.', 'admin-site-enhancements' ),
				'syncPostsProviderCapabilityAIORequired' => __( 'Meta Box AIO is required on the destination for this scope.', 'admin-site-enhancements' ),
				'syncPostsProviderCapabilityExtensionsMissing' => __( 'Destination Meta Box extensions missing: %1$s', 'admin-site-enhancements' ),
				'syncPostsProviderCapabilityTypesMissing' => __( 'Destination Meta Box field types missing: %1$s', 'admin-site-enhancements' ),
				'syncPostsProviderCapabilityReady' => __( 'Destination capability check passed.', 'admin-site-enhancements' ),
				'syncPostsPreviewLoading' => __( 'Resolving related posts, terms, custom fields, and media...', 'admin-site-enhancements' ),
				'syncPostsPreviewFailed'  => __( 'Could not resolve the Posts dependency preview.', 'admin-site-enhancements' ),
				'syncPostsPreviewNeeded'  => __( 'Select a post type to preview the related data.', 'admin-site-enhancements' ),
				'syncPostsPreviewEmpty'   => __( 'No related data was found for the selected post types.', 'admin-site-enhancements' ),
				'syncPostsSourceAuthoritative' => __( 'Sync covers the selected post types: posts from the source are added or updated, and posts found only on the destination follow the choice below. Other content is left unchanged.', 'admin-site-enhancements' ),
				'syncPostsAuthorPlaceholder' => __( 'Search authors', 'admin-site-enhancements' ),
				'syncPostsAuthorRequired' => __( 'Select an author on the destination.', 'admin-site-enhancements' ),
				'syncPostsAuthorNoResults' => __( 'No authors found.', 'admin-site-enhancements' ),
				'syncPostsKeepDestination' => __( 'Posts of the selected types are updated when the same ID exists on the destination, and posts that exist only on the source are added. Posts that exist only on the destination are left in place, including their revisions. Configurations removed on the source are still removed on the destination.', 'admin-site-enhancements' ),
				'syncPostsUnsupported'    => __( 'No supported provider-defined post types are available on the source site.', 'admin-site-enhancements' ),
				'syncPostsCountPosts'     => __( 'Posts', 'admin-site-enhancements' ),
				'syncPostsCountRevisions' => __( 'Revisions', 'admin-site-enhancements' ),
				'syncPostsCountTaxonomies' => __( 'Taxonomies', 'admin-site-enhancements' ),
				'syncPostsCountTerms'     => __( 'Terms', 'admin-site-enhancements' ),
				'syncPostsCountDefinitions' => __( 'Configurations', 'admin-site-enhancements' ),
				'syncPostsCountFields'    => __( 'Custom-field values', 'admin-site-enhancements' ),
				'syncPostsCountMedia'     => __( 'Media files', 'admin-site-enhancements' ),
				'syncPostsCountTooltipLabel' => __( 'More information about this count', 'admin-site-enhancements' ),
				'syncPostsCountDefinitionsTooltip' => __( 'Custom post types, custom taxonomies, custom field groups, custom fields, and other configuration records needed to interpret the selected content.', 'admin-site-enhancements' ),
				'syncPostsCountFieldsTooltip' => __( 'Values saved in custom fields for the selected content and related records.', 'admin-site-enhancements' ),
				'syncPostsCountMediaTooltip' => __( 'Uploaded files referenced by the selected content, including custom-field media.', 'admin-site-enhancements' ),
				'syncPostsSelectedTypes'  => __( 'Selected post types:', 'admin-site-enhancements' ),
				'syncPostsWarnings'       => __( 'Warnings', 'admin-site-enhancements' ),
				'syncPostsProgressTpl'    => __( '%1$s Posts scope: preparing dependencies', 'admin-site-enhancements' ),
				'syncPostsCompletedTpl'   => __( '%1$s source Posts scope: %2$d posts, %3$d terms, %4$d configurations, %5$d field values, %6$d media files', 'admin-site-enhancements' ),
				'syncPostsResultLabel'    => __( 'Source Posts scope:', 'admin-site-enhancements' ),
				'syncPostsResultTpl'      => __( '%1$d posts, %2$d terms, %3$d configurations, %4$d field values, %5$d media files', 'admin-site-enhancements' ),
				'syncPostsReplacementLabel' => __( 'Destination database rows updated:', 'admin-site-enhancements' ),
				'syncPostsReplacementTpl' => __( '%1$d post rows, %2$d metadata rows, %3$d term relationship rows', 'admin-site-enhancements' ),
				'syncPostsConfirm'        => __( 'This will sync the selected provider-defined post types and automatically replace the matching scope on the destination. Continue?', 'admin-site-enhancements' ),
				'syncPostsConfirmKeep'    => __( 'This will update destination posts that share an ID with the source, add posts that exist only on the source, and leave posts that exist only on the destination. Configurations removed on the source are still removed. Continue?', 'admin-site-enhancements' ),
				'syncNoTablesAvailable'   => __( 'No tables found.', 'admin-site-enhancements' ),
				'syncCoreTablesHeading'   => __( 'WordPress core tables', 'admin-site-enhancements' ),
				'syncAseTablesHeading'    => __( 'ASE tables', 'admin-site-enhancements' ),
				'syncOtherTablesHeading'  => __( 'Other tables', 'admin-site-enhancements' ),
				'syncSelectAll'           => __( 'Select all', 'admin-site-enhancements' ),
				'syncSelectNone'          => __( 'Select none', 'admin-site-enhancements' ),
				'syncNoThemesAvailable'   => __( 'No themes found.', 'admin-site-enhancements' ),
				'syncNoPluginsAvailable'  => __( 'No plugins found.', 'admin-site-enhancements' ),
				'syncNoOtherWpContentAvailable' => __( 'No eligible wp-content files found.', 'admin-site-enhancements' ),
				'syncSelectAtLeastOneTable'  => __( 'Please select at least one table.', 'admin-site-enhancements' ),
				'syncSelectAtLeastOneTheme'  => __( 'Please select at least one theme.', 'admin-site-enhancements' ),
				'syncSelectAtLeastOnePlugin' => __( 'Please select at least one plugin.', 'admin-site-enhancements' ),
				'syncSelectAtLeastOneOtherWpContent' => __( 'Please select at least one wp-content item.', 'admin-site-enhancements' ),
				'syncActive'              => __( 'active', 'admin-site-enhancements' ),
				'syncTable'               => __( 'Table', 'admin-site-enhancements' ),
				'syncPulling'             => __( 'Pulling', 'admin-site-enhancements' ),
				'syncPushing'             => __( 'Pushing', 'admin-site-enhancements' ),
				'syncPulled'              => __( 'Pulled', 'admin-site-enhancements' ),
				'syncPushed'              => __( 'Pushed', 'admin-site-enhancements' ),
				'syncMediaLibrary'        => __( 'media library', 'admin-site-enhancements' ),
				'syncOtherWpContent'      => __( 'other wp-content files', 'admin-site-enhancements' ),
				'syncDbSynced'            => __( 'Database synced', 'admin-site-enhancements' ),
				'syncTables'              => __( 'tables', 'admin-site-enhancements' ),
				'syncRows'                => __( 'rows', 'admin-site-enhancements' ),
				'syncFilesSynced'         => __( 'Files synced', 'admin-site-enhancements' ),
				'syncFiles'               => __( 'files', 'admin-site-enhancements' ),
				'syncErrors'              => __( 'Errors', 'admin-site-enhancements' ),
				'syncDbPhase'             => __( 'Database', 'admin-site-enhancements' ),
				'syncFilesPhase'          => __( 'Files', 'admin-site-enhancements' ),
				/* translators: 1: present-tense verb (Pushing/Pulling), 2: current table index, 3: total tables, 4: table name */
				'syncDbProgressTpl'       => __( '%1$s table %2$d of %3$d: %4$s', 'admin-site-enhancements' ),
				/* translators: 1: past-tense verb (Pushed/Pulled), 2: synced table count, 3: total table count, 4: synced row count */
				'syncDbRunningTpl'        => __( '%1$s %2$d of %3$d database tables (%4$s rows)', 'admin-site-enhancements' ),
				/* translators: 1: past-tense verb (Pushed/Pulled), 2: table count, 3: row count */
				'syncDbCompletedTpl'      => __( '%1$s %2$d database tables (%3$d rows)', 'admin-site-enhancements' ),
				/* translators: 1: present-tense verb (Pushing/Pulling), 2: current file count, 3: total file count */
				'syncMediaProgressTpl'    => __( '%1$s media library: %2$d of %3$d files', 'admin-site-enhancements' ),
				/* translators: 1: past-tense verb (Pushed/Pulled), 2: file count, 3: size in MB */
				'syncMediaCompletedTpl'   => __( '%1$s media library (%2$d files, %3$s)', 'admin-site-enhancements' ),
				/* translators: 1: present-tense verb (Pushing/Pulling), 2: current themes, 3: total themes */
				'syncThemesProgressTpl'   => __( '%1$s themes: %2$d of %3$d themes', 'admin-site-enhancements' ),
				/* translators: 1: past-tense verb (Pushed/Pulled), 2: themes count, 3: file count, 4: size in MB */
				'syncThemesCompletedTpl'  => __( '%1$s %2$d themes (%3$d files, %4$s)', 'admin-site-enhancements' ),
				/* translators: 1: present-tense verb (Pushing/Pulling), 2: current plugins, 3: total plugins */
				'syncPluginsProgressTpl'  => __( '%1$s plugins: %2$d of %3$d plugins', 'admin-site-enhancements' ),
				/* translators: 1: past-tense verb (Pushed/Pulled), 2: plugins count, 3: file count, 4: size in MB */
				'syncPluginsCompletedTpl' => __( '%1$s %2$d plugins (%3$d files, %4$s)', 'admin-site-enhancements' ),
				/* translators: 1: present-tense verb (Pushing/Pulling), 2: current file count, 3: total file count */
				'syncOtherWpContentProgressTpl' => __( '%1$s other wp-content files: %2$d of %3$d files', 'admin-site-enhancements' ),
				/* translators: 1: past-tense verb (Pushed/Pulled), 2: file count, 3: size in MB */
				'syncOtherWpContentCompletedTpl' => __( '%1$s other wp-content files (%2$d files, %3$s)', 'admin-site-enhancements' ),
			),
			'policyOptions'   => array(
				'types' => array(
					array(
						'value' => 'full',
						'label' => __( 'Database and files', 'admin-site-enhancements' ),
					),
					array(
						'value' => 'database',
						'label' => __( 'Database only', 'admin-site-enhancements' ),
					),
					array(
						'value' => 'files',
						'label' => __( 'Files only', 'admin-site-enhancements' ),
					),
				),
				'methods' => array(
					array(
						'value' => 'baseline',
						'label' => __( 'Complete backups only', 'admin-site-enhancements' ),
					),
					array(
						'value' => 'incremental',
						'label' => __( 'Complete backups with incrementals', 'admin-site-enhancements' ),
					),
				),
				'frequencies_complete' => array(
					array( 'value' => 'yearly', 'label' => __( 'Once a year', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_6_months', 'label' => __( 'Once every 6 months', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_3_months', 'label' => __( 'Once every 3 months', 'admin-site-enhancements' ) ),
					array( 'value' => 'monthly', 'label' => __( 'Once every month', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_2_weeks', 'label' => __( 'Once every 2 weeks', 'admin-site-enhancements' ) ),
					array( 'value' => 'weekly', 'label' => __( 'Once every week', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_3_days', 'label' => __( 'Once every 3 days', 'admin-site-enhancements' ) ),
					array( 'value' => 'daily', 'label' => __( 'Once every day', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_12_hours', 'label' => __( 'Once every 12 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_8_hours', 'label' => __( 'Once every 8 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_6_hours', 'label' => __( 'Once every 6 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_4_hours', 'label' => __( 'Once every 4 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'every_2_hours', 'label' => __( 'Once every 2 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'hourly', 'label' => __( 'Once every hour', 'admin-site-enhancements' ) ),
				),
				'frequencies_incremental' => array(
					array( 'value' => 'baseline_yearly_inc_every_2_months', 'label' => __( 'Complete backups every year with incrementals every 2 months', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_6_months_inc_monthly', 'label' => __( 'Complete backups every 6 months with incrementals every month', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_3_months_inc_every_2_weeks', 'label' => __( 'Complete backups every 3 months with incrementals every 2 weeks', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_monthly_inc_every_5_days', 'label' => __( 'Complete backups every month with incrementals every 5 days', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_2_weeks_inc_every_3_days', 'label' => __( 'Complete backups every 2 weeks with incrementals every 3 days', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_weekly_inc_daily', 'label' => __( 'Complete backups every week with incrementals every day', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_3_days_inc_every_12_hours', 'label' => __( 'Complete backups every 3 days with incrementals every 12 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_daily_inc_every_4_hours', 'label' => __( 'Complete backups every day with incrementals every 4 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_12_hours_inc_every_2_hours', 'label' => __( 'Complete backups every 12 hours with incrementals every 2 hours', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_8_hours_inc_hourly', 'label' => __( 'Complete backups every 8 hours with incrementals every hour', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_6_hours_inc_hourly', 'label' => __( 'Complete backups every 6 hours with incrementals every hour', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_4_hours_inc_every_30_minutes', 'label' => __( 'Complete backups every 4 hours with incrementals every 30 minutes', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_every_2_hours_inc_every_30_minutes', 'label' => __( 'Complete backups every 2 hours with incrementals every 30 minutes', 'admin-site-enhancements' ) ),
					array( 'value' => 'baseline_hourly_inc_every_10_minutes', 'label' => __( 'Complete backups every hour with incrementals every 10 minutes', 'admin-site-enhancements' ) ),
				),
				'retention_periods' => array(
					array( 'value' => 'keep_forever', 'label' => __( 'Keep for as long as possible', 'admin-site-enhancements' ) ),
					array( 'value' => '3_years', 'label' => __( '3 years', 'admin-site-enhancements' ) ),
					array( 'value' => '2_years', 'label' => __( '2 years', 'admin-site-enhancements' ) ),
					array( 'value' => '1_year', 'label' => __( '1 year', 'admin-site-enhancements' ) ),
					array( 'value' => '9_months', 'label' => __( '9 months', 'admin-site-enhancements' ) ),
					array( 'value' => '6_months', 'label' => __( '6 months', 'admin-site-enhancements' ) ),
					array( 'value' => '3_months', 'label' => __( '3 months', 'admin-site-enhancements' ) ),
					array( 'value' => '2_months', 'label' => __( '2 months', 'admin-site-enhancements' ) ),
					array( 'value' => '1_month', 'label' => __( '1 month', 'admin-site-enhancements' ) ),
					array( 'value' => '2_weeks', 'label' => __( '2 weeks', 'admin-site-enhancements' ) ),
					array( 'value' => '1_week', 'label' => __( '1 week', 'admin-site-enhancements' ) ),
					array( 'value' => '3_days', 'label' => __( '3 days', 'admin-site-enhancements' ) ),
					array( 'value' => '1_day', 'label' => __( '1 day', 'admin-site-enhancements' ) ),
				),
				'time_months' => array(
					array( 'value' => 1, 'label' => __( 'January', 'admin-site-enhancements' ) ),
					array( 'value' => 2, 'label' => __( 'February', 'admin-site-enhancements' ) ),
					array( 'value' => 3, 'label' => __( 'March', 'admin-site-enhancements' ) ),
					array( 'value' => 4, 'label' => __( 'April', 'admin-site-enhancements' ) ),
					array( 'value' => 5, 'label' => __( 'May', 'admin-site-enhancements' ) ),
					array( 'value' => 6, 'label' => __( 'June', 'admin-site-enhancements' ) ),
					array( 'value' => 7, 'label' => __( 'July', 'admin-site-enhancements' ) ),
					array( 'value' => 8, 'label' => __( 'August', 'admin-site-enhancements' ) ),
					array( 'value' => 9, 'label' => __( 'September', 'admin-site-enhancements' ) ),
					array( 'value' => 10, 'label' => __( 'October', 'admin-site-enhancements' ) ),
					array( 'value' => 11, 'label' => __( 'November', 'admin-site-enhancements' ) ),
					array( 'value' => 12, 'label' => __( 'December', 'admin-site-enhancements' ) ),
				),
				'time_weekdays' => array(
					array( 'value' => 1, 'label' => __( 'Monday', 'admin-site-enhancements' ) ),
					array( 'value' => 2, 'label' => __( 'Tuesday', 'admin-site-enhancements' ) ),
					array( 'value' => 3, 'label' => __( 'Wednesday', 'admin-site-enhancements' ) ),
					array( 'value' => 4, 'label' => __( 'Thursday', 'admin-site-enhancements' ) ),
					array( 'value' => 5, 'label' => __( 'Friday', 'admin-site-enhancements' ) ),
					array( 'value' => 6, 'label' => __( 'Saturday', 'admin-site-enhancements' ) ),
					array( 'value' => 7, 'label' => __( 'Sunday', 'admin-site-enhancements' ) ),
				),
				'time_pick_start_date' => __( 'Pick a start date', 'admin-site-enhancements' ),
			),
			'policyFailureNotificationUsers' => $policy_failure_notification_users,
			'policyFailureNotificationEnhancer' => $policy_failure_notification_enhancer,
			'checkpoints'     => array(
				'backup'  => array(
					'preparing' => __( 'Preparing backup', 'admin-site-enhancements' ),
					'files'     => __( 'Scanning files', 'admin-site-enhancements' ),
					'database'  => __( 'Exporting database', 'admin-site-enhancements' ),
					'archive'   => __( 'Creating archive', 'admin-site-enhancements' ),
					'sending'   => __( 'Sending archive to remote locations', 'admin-site-enhancements' ),
					'cleanup'   => __( 'Finalizing', 'admin-site-enhancements' ),
				),
			'restore' => array(
				'preparing'  => __( 'Preparing restore', 'admin-site-enhancements' ),
				'retrieving' => __( 'Retrieving archive', 'admin-site-enhancements' ),
				'files'      => __( 'Restoring files', 'admin-site-enhancements' ),
				'database'   => __( 'Restoring database', 'admin-site-enhancements' ),
				'cleanup'    => __( 'Finalizing', 'admin-site-enhancements' ),
			),
				'migration' => array(
					'extracting'     => __( 'Preparing import', 'admin-site-enhancements' ),
					'files'          => __( 'Importing files', 'admin-site-enhancements' ),
					'search_replace' => __( 'Search and replace', 'admin-site-enhancements' ),
					'database'       => __( 'Importing database', 'admin-site-enhancements' ),
					'cleanup'        => __( 'Finalizing', 'admin-site-enhancements' ),
				),
				'transfer' => array(
					'connecting'     => __( 'Connecting to source', 'admin-site-enhancements' ),
					'creating'       => __( 'Creating full backup archive', 'admin-site-enhancements' ),
					'downloading'    => __( 'Downloading archive', 'admin-site-enhancements' ),
					'extracting'     => __( 'Preparing import', 'admin-site-enhancements' ),
					'files'          => __( 'Importing files', 'admin-site-enhancements' ),
					'search_replace' => __( 'Search and replace', 'admin-site-enhancements' ),
					'database'       => __( 'Importing database', 'admin-site-enhancements' ),
					'cleanup'        => __( 'Finalizing', 'admin-site-enhancements' ),
					'redirect'       => __( 'Finalizing', 'admin-site-enhancements' ),
				),
			),
			'subProgress'     => array(
				/* translators: Sub-progress indicator when a step is starting */
				'starting'          => __( 'Starting', 'admin-site-enhancements' ),
				/* translators: Sub-progress indicator during restore when database integrity verification is running */
				'verifyingDatabaseIntegrity' => __( 'Verifying database integrity', 'admin-site-enhancements' ),
				/* translators: %1$d: current table number, %2$d: total tables, %3$s: table name, %4$s: table row count (comma-formatted), %5$s: exported SQL file size so far (e.g., 23.2 MB) */
				'tableOf'           => __( '%3$s (%4$s rows) => table %1$d / %2$d (DB SQL %5$s)', 'admin-site-enhancements' ),
				/* translators: %1$s: number of tables (comma-formatted), %2$s: number of rows (comma-formatted), %3$s: database size (e.g., 4.35 MB) */
				'databaseStats'     => __( 'Exported %1$s tables with %2$s rows (%3$s)', 'admin-site-enhancements' ),
				/* translators: %1$s: number of files found (comma-formatted), %2$s: files size (e.g., 128.45 MB) */
				'filesFound'        => __( 'Found %1$s files (%2$s)', 'admin-site-enhancements' ),
				/* translators: %1$s: changed files count, %2$s: changed bytes (e.g., 5.2 MB), %3$s: deleted files count, %4$s: deleted bytes (e.g., 1.1 MB) */
				'filesDeltaSummary' => __( 'Changed %1$s (%2$s), deleted %3$s (%4$s)', 'admin-site-enhancements' ),
				/* translators: %1$d: current file number, %2$d: total files - Legacy label */
				'archivingFile'     => __( 'File %1$d / %2$d', 'admin-site-enhancements' ),
				/* translators: %1$d: current file number, %2$d: total files - Queueing files to archive phase */
				'addingFile'        => __( 'Queueing %1$d of %2$d files', 'admin-site-enhancements' ),
				/* translators: %1$s: current archive size, %2$s: expected archive size, %3$s: percentage - Finalizing archive phase */
				'finalizingArchive' => __( 'Archiving %1$s / ~%2$s (%3$s%)', 'admin-site-enhancements' ),
				/* translators: %1$s: file count, %2$s: files size, %3$s: table count, %4$s: row count, %5$s: exported SQL size, %6$s: current archive size, %7$s: expected archive size, %8$s: percentage - Transfer creating step, enriched archiving progress */
				'transferArchivingSummary' => __( 'Archiving %1$s files (%2$s) + database with %3$s tables and %4$s rows (%5$s) => %6$s / ~%7$s (%8$s%)', 'admin-site-enhancements' ),
				/* translators: Closing archive phase (writing central directory) - can take time for large archives */
				'closingArchive'    => __( 'Closing archive', 'admin-site-enhancements' ),
				/* translators: Sub-progress indicator while assembling a multi-part archive for restore/migration */
				'assemblingArchive' => __( 'Assembling archive', 'admin-site-enhancements' ),
				/* translators: %1$s: bytes assembled so far (e.g., 10.25 MB), %2$s: total bytes (e.g., 45.00 MB), %3$s: percentage */
				'assemblingArchiveProgress' => __( 'Assembling archive %1$s / %2$s (%3$s%)', 'admin-site-enhancements' ),
				/* translators: %1$s: file count, %2$s: files size, %3$s: current table name, %4$s: current table row count, %5$s: current table index, %6$s: total tables, %7$s: percentage, %8$s: exported SQL size so far - Transfer creating step while source exports database */
				'transferCreatingDbExport' => __( 'Found %1$s files (%2$s). Exporting database: %3$s (%4$s rows), %5$s / %6$s tables (%7$s%), SQL: %8$s', 'admin-site-enhancements' ),
				/* translators: %1$s: extracted size, %2$s: total archive size, %3$s: percentage - Extracting archive phase */
				'extractingProgress' => __( '%1$s / ~%2$s (%3$s%)', 'admin-site-enhancements' ),
				/* translators: %s: total size extracted - Completion note for extraction phase */
				'extractionComplete' => __( 'Extracted %s', 'admin-site-enhancements' ),
			/* translators: Sub-progress indicator while decrypting and extracting archive contents */
			'decryptingAndExtracting' => __( 'Decrypting and extracting', 'admin-site-enhancements' ),
			/* translators: Sub-progress indicator while extracting control files from archive */
			'extractingControlFiles' => __( 'Extracting control files', 'admin-site-enhancements' ),
			/* translators: %1$d: current archive number, %2$d: total archives in chain - Collapsing incremental archives progress */
			'collapsingIncrementals' => __( 'Collapsing incrementals: %1$d / %2$d archives', 'admin-site-enhancements' ),
			/* translators: %1$d: current file, %2$d: total files - Building collapsed archive progress */
			'buildingCollapsedArchive' => __( 'Building collapsed archive: %1$d / %2$d files', 'admin-site-enhancements' ),
			/* translators: %s: total assembled archive size. */
			'assembledArchive' => __( 'Assembled %s archive', 'admin-site-enhancements' ),
			/* translators: %d: number of archives collapsed into one. */
			'collapsedArchives' => __( 'Collapsed %d archives into one', 'admin-site-enhancements' ),
			/* translators: %d: number of archives after multipart assembly and incremental collapse. */
			'assembledAndCollapsed' => __( 'Assembled and collapsed %d archives', 'admin-site-enhancements' ),
			/* translators: Sub-progress indicator when processing */
			'processing'        => __( 'Processing', 'admin-site-enhancements' ),
				/* translators: Sub-progress indicator when finishing */
				'finishing'         => __( 'Finishing', 'admin-site-enhancements' ),
				/* translators: Sub-progress indicator when done */
				'done'              => __( 'Done', 'admin-site-enhancements' ),
				/* translators: %1$s: number of URL replacements, %2$s: number of path replacements, %3$s: number of serialized string fixes */
				'searchReplaceStats' => __( '%1$s URL and %2$s path replacements, %3$s serialized string fixes', 'admin-site-enhancements' ),
				/* translators: %1$s: downloaded size, %2$s: total size, %3$s: percentage */
				'downloadProgress'  => __( '%1$s / %2$s (%3$s%)', 'admin-site-enhancements' ),
				/* translators: %s: archive size. */
				'packageCreated'    => _x( 'Created %s archive', 'transfer package completion', 'admin-site-enhancements' ),
				/* translators: %1$s: archive size, %2$s: file count, %3$s: files size, %4$s: table count, %5$s: row count, %6$s: database size (exported SQL size preferred) - Completion note for creating transfer package step */
				'packageCreatedWithStats' => __( 'Created %1$s archive from %2$s files (%3$s) and database with %4$s tables and %5$s rows (%6$s)', 'admin-site-enhancements' ),
				/* translators: %s: archive size. */
				'archiveCreated'    => _x( 'Created %s archive', 'backup archive completion', 'admin-site-enhancements' ),
				/* translators: %s: downloaded size - Completion note for download step */
				'downloadComplete'  => __( 'Downloaded %s', 'admin-site-enhancements' ),
				/* translators: %1$d: current file, %2$d: total files, %3$s: percentage. */
				'importingFiles'    => _x( '%1$d / %2$d files (%3$s%)', 'file import progress', 'admin-site-enhancements' ),
				/* translators: %1$d: current file, %2$d: total files, %3$s: percentage. */
				'cleaningExtraFiles' => _x( 'Cleaning up extra files: %1$d / %2$d (%3$s%)', 'file cleanup progress', 'admin-site-enhancements' ),
				/* translators: %d: number of files imported - Completion note for file import */
				'filesImported'     => __( 'Imported %d files', 'admin-site-enhancements' ),
				/* translators: %1$d: current file, %2$d: total files, %3$s: percentage. */
				'restoringFiles'    => _x( '%1$d / %2$d files (%3$s%)', 'file restore progress', 'admin-site-enhancements' ),
				/* translators: %d: number of files restored - Completion note for file restore */
				'filesRestored'     => __( 'Restored %d files', 'admin-site-enhancements' ),
				/* translators: %1$d: current table, %2$d: total tables, %3$s: percentage, %4$s: table name, %5$s: table rows (comma-formatted) - Table import/restore progress */
				'importingTables'   => __( '%4$s (%5$s rows) => %1$d / %2$d tables (%3$s%)', 'admin-site-enhancements' ),
				/* translators: Label for per-table row progress displayed during database import/restore */
				'rowsLabel'         => __( 'rows', 'admin-site-enhancements' ),
				/* translators: %1$d: number of tables, %2$s: number of rows (comma-formatted) - Completion note for database restore */
				'tablesRestored'    => __( 'Restored %1$d tables with %2$s rows', 'admin-site-enhancements' ),
				/* translators: %1$d: number of tables, %2$s: number of rows (comma-formatted) - Completion note for database import (migration) */
				'tablesImported'    => __( 'Imported %1$d tables with %2$s rows', 'admin-site-enhancements' ),
				/* translators: %s: destination collation name (e.g. utf8mb4_unicode_ci) */
				'collationRemapNote' => __( 'Adjusted MySQL 8 collations to %s for this server', 'admin-site-enhancements' ),
				/* translators: %d: number of remote locations */
				'sentToRemoteLocationsSingle' => __( 'Sent to %d remote location', 'admin-site-enhancements' ),
				/* translators: %d: number of remote locations */
				'sentToRemoteLocationsPlural' => __( 'Sent to %d remote locations', 'admin-site-enhancements' ),
			),
			'archiveNoteEditorSettings' => $this->get_archive_note_editor_settings(),
			'archiveNoteEditorContentCss' => includes_url( 'css/dashicons.css' ) . ',' . includes_url( 'js/tinymce/skins/wordpress/wp-content.css' ),
		) );
	}

	/**
	 * TinyMCE settings for archive note editors (matches CCT Instructions editor).
	 *
	 * @since 8.7.0
	 *
	 * @return array
	 */
	private function get_archive_note_editor_settings() {
		return array(
			'tinymce'      => array(
				'height'                       => 120,
				'wpautop'                      => true,
				'add_unload_trigger'           => false,
				'branding'                     => false,
				'browser_spellcheck'           => true,
				'convert_urls'                 => false,
				'end_container_on_empty_block' => true,
				'entities'                     => '38,amp,60,lt,62,gt',
				'entity_encoding'              => 'raw',
				'fix_list_elements'            => true,
				'indent'                       => false,
				'keep_styles'                  => false,
				'menubar'                      => false,
				'plugins'                      => 'lists,paste,tabfocus,fullscreen,wordpress,wpautoresize,wplink,wpdialogs',
				'relative_urls'                => false,
				'remove_script_host'           => false,
				'resize'                       => 'vertical',
				'skin'                         => 'lightgray',
				'theme'                        => 'modern',
				'wp_autoresize_on'             => true,
				'wp_keep_scroll_position'      => true,
				'toolbar1'                     => 'bold,italic,underline,strikethrough,bullist,numlist,link,unlink,undo,redo,removeformat,fullscreen',
				'toolbar2'                     => '',
			),
			'quicktags'    => false,
			'mediaButtons' => false,
		);
	}

	/**
	 * Normalize a user row for policy failure notifications.
	 *
	 * @since 8.7.0
	 *
	 * @param mixed $user User row from get_users().
	 * @return array<string,mixed>
	 */
	private function normalize_policy_failure_notification_user_row( $user ) {
		$user_id      = 0;
		$display_name = '';
		$email        = '';

		if ( $user instanceof WP_User ) {
			$user_id      = (int) $user->ID;
			$display_name = sanitize_text_field( (string) $user->display_name );
			$email        = sanitize_email( (string) $user->user_email );
		} elseif ( is_object( $user ) ) {
			$user_id      = isset( $user->ID ) ? (int) $user->ID : ( isset( $user->id ) ? (int) $user->id : 0 );
			$display_name = isset( $user->display_name ) ? sanitize_text_field( (string) $user->display_name ) : '';
			$email        = isset( $user->user_email ) ? sanitize_email( (string) $user->user_email ) : ( isset( $user->email ) ? sanitize_email( (string) $user->email ) : '' );
		} elseif ( is_array( $user ) ) {
			$user_id      = isset( $user['ID'] ) ? (int) $user['ID'] : ( isset( $user['id'] ) ? (int) $user['id'] : 0 );
			$display_name = isset( $user['display_name'] ) ? sanitize_text_field( (string) $user['display_name'] ) : '';
			$email        = isset( $user['user_email'] ) ? sanitize_email( (string) $user['user_email'] ) : ( isset( $user['email'] ) ? sanitize_email( (string) $user['email'] ) : '' );
		}

		return array(
			'id'    => $user_id,
			'name'  => $display_name,
			'email' => $email,
		);
	}

	/**
	 * Get users eligible for policy failure notification.
	 *
	 * @since 8.7.0
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function get_policy_failure_notification_users() {
		$users = get_users(
			array(
				'capability' => 'manage_options',
				'fields'     => array( 'ID', 'display_name', 'user_email' ),
				'orderby'    => 'display_name',
				'order'      => 'ASC',
				'number'     => -1,
			)
		);
		if ( ! is_array( $users ) || empty( $users ) ) {
			$users = get_users(
				array(
					'fields'  => array( 'ID', 'display_name', 'user_email' ),
					'orderby' => 'display_name',
					'order'   => 'ASC',
					'number'  => -1,
				)
			);
		}

		$options       = array();
		$seen_user_ids = array();
		foreach ( (array) $users as $user ) {
			$parsed_user = $this->normalize_policy_failure_notification_user_row( $user );
			$user_id     = isset( $parsed_user['id'] ) ? (int) $parsed_user['id'] : 0;
			if ( $user_id <= 0 || in_array( $user_id, $seen_user_ids, true ) ) {
				continue;
			}

			$user_object = ( $user instanceof WP_User ) ? $user : get_userdata( $user_id );
			if ( ! ( $user_object instanceof WP_User ) || ! user_can( $user_object, 'manage_options' ) ) {
				continue;
			}

			$display_name = isset( $parsed_user['name'] ) ? (string) $parsed_user['name'] : '';
			$email        = isset( $parsed_user['email'] ) ? (string) $parsed_user['email'] : '';
			if ( '' === $display_name ) {
				$display_name = sanitize_text_field( (string) $user_object->display_name );
			}
			if ( '' === $email ) {
				$email = sanitize_email( (string) $user_object->user_email );
			}
			if ( '' === $display_name ) {
				$display_name = '' !== $email ? $email : (string) $user_id;
			}
			if ( '' === $display_name && '' === $email ) {
				continue;
			}

			$masked_email = $this->helper->mask_email_for_display( $email );
			if ( '' === $display_name || $display_name === $email ) {
				$display_name = '' !== $masked_email ? $masked_email : $display_name;
			}

			$label = $display_name;
			if ( '' !== $masked_email && $display_name !== $masked_email ) {
				$label = sprintf(
					/* translators: %1$s: user display name, %2$s: user email address. */
					_x( '%1$s (%2$s)', 'user display name with email', 'admin-site-enhancements' ),
					$display_name,
					$masked_email
				);
			}

			$options[] = array(
				'id'    => $user_id,
				'name'  => $display_name,
				'email' => $masked_email,
				'text'  => sanitize_text_field( $label ),
			);
			$seen_user_ids[] = $user_id;
		}

		return $options;
	}

	/**
	 * Render the admin page
	 */
	public function render_page() {
		$current_tab        = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'backup';
		$server_info        = $this->helper->get_server_info();
		$clock_date_format  = (string) get_option( 'date_format', '' );
		$clock_time_format  = (string) get_option( 'time_format', '' );
		if ( '' !== $clock_date_format && '' !== $clock_time_format ) {
			$clock_display_form = $clock_date_format . ', ' . $clock_time_format;
		} else {
			$clock_display_form = trim( $clock_date_format . ' ' . $clock_time_format );
		}
		if ( '' === $clock_display_form ) {
			$clock_display_form = 'Y-m-d H:i:s';
		}
		$clock_display_value = wp_date( $clock_display_form );
		$clock_iso_value     = wp_date( 'c' );
		?>
		<div class="wrap asenha-site-backup-wrap">
			<h1><?php esc_html_e( 'Backup and Migration', 'admin-site-enhancements' ); ?></h1>

			<nav class="nav-tab-wrapper asenha-site-backup-tabs">
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=backup' ) ); ?>" 
				   class="nav-tab <?php echo 'backup' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Backup', 'admin-site-enhancements' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=restore' ) ); ?>" 
				   class="nav-tab <?php echo 'restore' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=migration' ) ); ?>" 
				   class="nav-tab <?php echo 'migration' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Migrate', 'admin-site-enhancements' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=sync' ) ); ?>" 
				   class="nav-tab <?php echo 'sync' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Sync', 'admin-site-enhancements' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=storage' ) ); ?>" 
				   class="nav-tab <?php echo 'storage' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Storage', 'admin-site-enhancements' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=cleanup' ) ); ?>" 
				   class="nav-tab <?php echo 'cleanup' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Clean Up', 'admin-site-enhancements' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=' . $this->page_slug . '&tab=logs' ) ); ?>" 
				   class="nav-tab <?php echo 'logs' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Logs', 'admin-site-enhancements' ); ?>
				</a>
				<time id="asenha-site-backup-live-clock" class="asenha-site-backup-live-clock" datetime="<?php echo esc_attr( $clock_iso_value ); ?>" aria-live="polite" aria-atomic="true">
					<?php echo esc_html( $clock_display_value ); ?>
				</time>
			</nav>

			<div class="asenha-site-backup-content">
				<?php
				switch ( $current_tab ) {
					case 'restore':
						$this->render_restore_tab();
						break;
				case 'migration':
					$this->render_migration_tab();
					break;
				case 'sync':
					$this->render_sync_tab();
					break;
				case 'storage':
						$this->render_storage_tab();
						break;
					case 'cleanup':
						$this->render_cleanup_tab();
						break;
					case 'logs':
						$this->render_logs_tab();
						break;
					default:
						$this->render_backup_tab();
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Get normalized encryption metadata from an archive row.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @return array<string,mixed>
	 */
	private function get_archive_row_encryption_meta( $file ) {
		$file = is_array( $file ) ? $file : array();

		$archive_encryption_enabled  = ! empty( $file['archive_encryption_enabled'] );
		$archive_passphrase_required = ! empty( $file['archive_passphrase_required'] ) || $archive_encryption_enabled;
		$archive_encryption_algo     = isset( $file['archive_encryption_algo'] )
			? sanitize_key( (string) $file['archive_encryption_algo'] )
			: '';

		if ( $archive_encryption_enabled && '' === $archive_encryption_algo ) {
			$archive_encryption_algo = 'aes-256';
		}

		$is_encrypted_archive = ! empty( $file['is_encrypted_archive'] ) || $archive_encryption_enabled || $archive_passphrase_required;

		return array(
			'archive_encryption_enabled'  => (bool) $archive_encryption_enabled,
			'archive_encryption_algo'     => $archive_encryption_algo,
			'archive_passphrase_required' => (bool) $archive_passphrase_required,
			'is_encrypted_archive'        => (bool) $is_encrypted_archive,
		);
	}

	/**
	 * Read best-effort encryption metadata from a local archive artifact.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Backup directory.
	 * @param string $filename   Archive filename (basename).
	 * @return array<string,mixed>
	 */
	private function get_archive_encryption_meta_from_local_artifact( $backup_dir, $filename ) {
		$defaults = array(
			'archive_encryption_enabled'  => false,
			'archive_encryption_algo'     => '',
			'archive_passphrase_required' => false,
			'is_encrypted_archive'        => false,
		);

		$backup_dir = (string) $backup_dir;
		$filename   = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $backup_dir || '' === $filename ) {
			return $defaults;
		}

		$file_path = trailingslashit( $backup_dir ) . $filename;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $file_path ) ) {
			return $defaults;
		}

		static $cache = array();
		$cache_key = $file_path;
		if ( isset( $cache[ $cache_key ] ) && is_array( $cache[ $cache_key ] ) ) {
			return $cache[ $cache_key ];
		}

		$meta_suffix = '.parts.json';
		$raw_meta    = array();
		if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) ) {
			if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$multipart = new ASENHA_Site_Backup_Multipart();
				$meta      = $multipart->read_meta_file( $file_path );
				if ( is_array( $meta ) ) {
					$raw_meta = $meta;
				}
			}
		} elseif ( preg_match( '/\\.zip$/i', $filename ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			$archive  = new ASENHA_Site_Backup_Archive();
			$manifest = $archive->read_manifest( $file_path );
			if ( is_array( $manifest ) ) {
				$raw_meta = $manifest;
			}
		}

		$archive_encryption_enabled  = ! empty( $raw_meta['archive_encryption_enabled'] );
		$archive_passphrase_required = ! empty( $raw_meta['archive_passphrase_required'] ) || $archive_encryption_enabled;
		$archive_encryption_algo     = isset( $raw_meta['archive_encryption_algo'] )
			? sanitize_key( (string) $raw_meta['archive_encryption_algo'] )
			: '';
		if ( $archive_encryption_enabled && '' === $archive_encryption_algo ) {
			$archive_encryption_algo = 'aes-256';
		}

		$meta = array(
			'archive_encryption_enabled'  => (bool) $archive_encryption_enabled,
			'archive_encryption_algo'     => $archive_encryption_algo,
			'archive_passphrase_required' => (bool) $archive_passphrase_required,
			'is_encrypted_archive'        => (bool) ( $archive_encryption_enabled || $archive_passphrase_required ),
		);

		$cache[ $cache_key ] = $meta;
		return $meta;
	}

	/**
	 * Enrich archive rows with normalized encryption metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $files      Archive rows.
	 * @param string $backup_dir Backup directory.
	 * @return array<int,array<string,mixed>>
	 */
	private function enrich_archive_rows_with_local_encryption_meta( $files, $backup_dir ) {
		$files      = is_array( $files ) ? $files : array();
		$backup_dir = (string) $backup_dir;

		foreach ( $files as $index => $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}

			$row_meta = $this->get_archive_row_encryption_meta( $file );
			if ( ! $row_meta['is_encrypted_archive'] ) {
				$filename = isset( $file['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] ) : '';
				if ( '' !== $filename ) {
					$artifact_meta = $this->get_archive_encryption_meta_from_local_artifact( $backup_dir, $filename );
					if ( ! empty( $artifact_meta['is_encrypted_archive'] ) ) {
						$row_meta = $artifact_meta;
					}
				}
			}

			$files[ $index ]['archive_encryption_enabled']  = ! empty( $row_meta['archive_encryption_enabled'] );
			$files[ $index ]['archive_encryption_algo']     = isset( $row_meta['archive_encryption_algo'] ) ? sanitize_key( (string) $row_meta['archive_encryption_algo'] ) : '';
			$files[ $index ]['archive_passphrase_required'] = ! empty( $row_meta['archive_passphrase_required'] );
			$files[ $index ]['is_encrypted_archive']        = ! empty( $row_meta['is_encrypted_archive'] );
		}

		return array_values( $files );
	}

	/**
	 * Get a map of policy titles keyed by policy ID.
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,string>
	 */
	private function get_policy_titles_by_id() {
		if ( is_array( $this->policy_titles_by_id ) ) {
			return $this->policy_titles_by_id;
		}

		$this->policy_titles_by_id = array();
		if ( ! class_exists( 'ASENHA_Site_Backup_Policies' ) ) {
			return $this->policy_titles_by_id;
		}

		$policy_store = new ASENHA_Site_Backup_Policies();
		$policies     = $policy_store->get_policies();
		foreach ( (array) $policies as $policy ) {
			if ( ! is_array( $policy ) ) {
				continue;
			}

			$policy_id    = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
			$policy_title = isset( $policy['title'] ) ? sanitize_text_field( (string) $policy['title'] ) : '';
			if ( '' === $policy_id || '' === $policy_title ) {
				continue;
			}

			$this->policy_titles_by_id[ $policy_id ] = $policy_title;
		}

		return $this->policy_titles_by_id;
	}

	/**
	 * Resolve archive row policy title.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @return string
	 */
	private function resolve_archive_row_policy_title( $file ) {
		$file = is_array( $file ) ? $file : array();

		$policy_title = isset( $file['policy_title'] ) ? sanitize_text_field( (string) $file['policy_title'] ) : '';
		if ( '' !== $policy_title ) {
			return $policy_title;
		}

		$policy_id = isset( $file['policy_id'] ) ? sanitize_text_field( (string) $file['policy_id'] ) : '';
		if ( '' === $policy_id ) {
			return '';
		}

		$policy_titles = $this->get_policy_titles_by_id();
		if ( isset( $policy_titles[ $policy_id ] ) ) {
			return (string) $policy_titles[ $policy_id ];
		}

		return '';
	}

	/**
	 * Collect unique backup policy options from chain base rows for archive list filters.
	 *
	 * @since 8.7.0
	 *
	 * @param array $chains Output of group_archives_into_chains().
	 * @return array{policies: array<int, array{id: string, title: string}>, include_manual: bool}
	 */
	private function collect_archive_policy_filter_options_from_chains( $chains ) {
		$by_id = array();
		$include_manual = false;
		$include_with_notes = false;
		foreach ( (array) $chains as $chain ) {
			$file = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
			if ( empty( $file ) ) {
				continue;
			}
			if ( ! empty( $file['has_note'] ) ) {
				$include_with_notes = true;
			}
			$policy_id = isset( $file['policy_id'] ) ? sanitize_text_field( (string) $file['policy_id'] ) : '';
			if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
				$include_manual = true;
				continue;
			}
			if ( isset( $by_id[ $policy_id ] ) ) {
				continue;
			}
			$title = $this->resolve_archive_row_policy_title( $file );
			if ( '' === $title ) {
				$title = __( 'Unknown policy', 'admin-site-enhancements' );
			}
			$by_id[ $policy_id ] = $title;
		}
		natcasesort( $by_id );
		$out = array();
		foreach ( $by_id as $id => $title ) {
			$out[] = array(
				'id'    => $id,
				'title' => $title,
			);
		}
		return array(
			'policies'           => $out,
			'include_manual'     => $include_manual,
			'include_with_notes' => $include_with_notes,
		);
	}

	/**
	 * Enrich archive rows with per-chain note metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $rows      Archive rows.
	 * @param string $context   local|storage.
	 * @param string $origin_id Storage origin ID when context is storage.
	 * @return array
	 */
	private function enrich_archive_rows_with_notes( $rows, $context = 'local', $origin_id = '' ) {
		$rows      = is_array( $rows ) ? $rows : array();
		$context   = sanitize_key( (string) $context );
		$origin_id = sanitize_text_field( (string) $origin_id );

		$archives_index = null;
		$storage_api    = null;
		if ( 'storage' === $context && class_exists( 'ASENHA_Site_Backup_Storage_API' ) ) {
			$storage_api = new ASENHA_Site_Backup_Storage_API();
		} elseif ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$archives_index = new ASENHA_Site_Backup_Archives_Index();
		}

		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$note               = '';
			$baseline_filename  = '';
			if ( 'storage' === $context && $storage_api instanceof ASENHA_Site_Backup_Storage_API ) {
				$note              = $storage_api->resolve_storage_chain_note( $origin_id, $row );
				$baseline_filename = $storage_api->resolve_storage_chain_note_baseline_filename( $row );
			} elseif ( $archives_index instanceof ASENHA_Site_Backup_Archives_Index ) {
				$note              = $archives_index->resolve_chain_note( $row );
				$baseline_filename = $archives_index->resolve_chain_note_baseline_filename( $row );
			}

			$has_note = '' !== trim( wp_strip_all_tags( (string) $note ) );
			$rows[ $i ]['note']                  = $note;
			$rows[ $i ]['note_baseline_filename'] = $baseline_filename;
			$rows[ $i ]['has_note']               = $has_note;
		}

		return $rows;
	}

	/**
	 * Whether a chain baseline row has a non-empty note.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @return bool
	 */
	private function archive_row_has_note( $file ) {
		$file = is_array( $file ) ? $file : array();
		return ! empty( $file['has_note'] );
	}

	/**
	 * Render policy filter dropdown for Backup / Restore archive toolbars.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $archive_filter From collect_archive_policy_filter_options_from_chains(): keys policies, include_manual.
	 * @param string $select_id      HTML id for the select element.
	 * @return void
	 */
	private function render_archive_policy_filter_markup( $archive_filter, $select_id ) {
		$archive_filter = is_array( $archive_filter ) ? $archive_filter : array();
		$options        = isset( $archive_filter['policies'] ) && is_array( $archive_filter['policies'] ) ? $archive_filter['policies'] : array();
		$include_manual = ! empty( $archive_filter['include_manual'] );
		$include_with_notes = ! empty( $archive_filter['include_with_notes'] );
		$select_id      = (string) $select_id;
		if ( '' === $select_id ) {
			return;
		}
		?>
		<span class="asenha-archive-policy-filter-wrap">
			<label class="screen-reader-text" for="<?php echo esc_attr( $select_id ); ?>"><?php esc_html_e( 'Filter by policy', 'admin-site-enhancements' ); ?></label>
			<select id="<?php echo esc_attr( $select_id ); ?>" class="asenha-archive-policy-filter" data-manual-filter-value="<?php echo esc_attr( self::ARCHIVE_POLICY_FILTER_VALUE_MANUAL ); ?>" data-with-notes-filter-value="<?php echo esc_attr( self::ARCHIVE_POLICY_FILTER_VALUE_WITH_NOTES ); ?>">
				<option value=""><?php esc_html_e( 'All policies', 'admin-site-enhancements' ); ?></option>
				<?php foreach ( $options as $opt ) : ?>
					<?php
					if ( ! is_array( $opt ) || empty( $opt['id'] ) ) {
						continue;
					}
					?>
					<option value="<?php echo esc_attr( (string) $opt['id'] ); ?>"><?php echo esc_html( (string) $opt['title'] ); ?></option>
				<?php endforeach; ?>
				<?php if ( $include_manual ) : ?>
					<option value="<?php echo esc_attr( self::ARCHIVE_POLICY_FILTER_VALUE_MANUAL ); ?>"><?php esc_html_e( 'Manual backups', 'admin-site-enhancements' ); ?></option>
				<?php endif; ?>
				<?php if ( $include_with_notes ) : ?>
					<option value="<?php echo esc_attr( self::ARCHIVE_POLICY_FILTER_VALUE_WITH_NOTES ); ?>"><?php esc_html_e( 'With notes', 'admin-site-enhancements' ); ?></option>
				<?php endif; ?>
			</select>
		</span>
		<?php
	}

	/**
	 * Render archive filename cell content.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @param array $args Optional args.
	 * @return void
	 */
	private function render_archive_filename_cell( $file, $args = array() ) {
		$file = is_array( $file ) ? $file : array();
		$args = is_array( $args ) ? $args : array();

		$filename = isset( $file['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] ) : '';
		$filename = ( '' !== $filename ) ? $filename : ( isset( $file['filename'] ) ? (string) $file['filename'] : '' );

		$broken_reason   = isset( $args['broken_reason'] ) ? sanitize_text_field( (string) $args['broken_reason'] ) : '';
		$encryption_meta = $this->get_archive_row_encryption_meta( $file );
		$multipart_label = __( 'This archive has multiple parts', 'admin-site-enhancements' );
		$encrypted_label = __( 'This archive is encrypted', 'admin-site-enhancements' );
		$policy_title    = $this->resolve_archive_row_policy_title( $file );
		$policy_label    = '';
		if ( '' !== $policy_title ) {
			$policy_label = sprintf(
				/* translators: %s: backup policy title */
				__( 'This archive is created by the backup policy: %s', 'admin-site-enhancements' ),
				$policy_title
			);
		}

		?>
		<span class="asenha-filename-cell">
			<strong class="asenha-filename-text" data-full="<?php echo esc_attr( $filename ); ?>">
				<?php echo esc_html( $filename ); ?>
			</strong>
			<?php if ( '' !== $broken_reason ) : ?>
				<div class="asenha-chain-sub-label">
					<?php echo esc_html( $broken_reason ); ?>
				</div>
			<?php endif; ?>
			<?php if ( ! empty( $file['is_multipart'] ) ) : ?>
				<span class="asenha-archive-multipart-indicator"
					title="<?php echo esc_attr( $multipart_label ); ?>"
					aria-label="<?php echo esc_attr( $multipart_label ); ?>"
					role="img">
					<svg xmlns="http://www.w3.org/2000/svg" width="14px" height="14px" viewBox="0 0 24 24"><rect width="5.33" height="18" x="16.67" y="3" fill="#50575e" rx="1" ry="1"/><rect width="5.33" height="18" x="9.33" y="3" fill="#50575e" rx="1" ry="1"/><rect width="5.33" height="18" x="2" y="3" fill="#50575e" rx="1" ry="1"/></svg>
					<span class="screen-reader-text"><?php echo esc_html( $multipart_label ); ?></span>
				</span>
			<?php endif; ?>
			<?php if ( ! empty( $encryption_meta['is_encrypted_archive'] ) ) : ?>
				<span class="asenha-archive-encrypted-indicator"
					title="<?php echo esc_attr( $encrypted_label ); ?>"
					aria-label="<?php echo esc_attr( $encrypted_label ); ?>"
					role="img">
					<svg xmlns="http://www.w3.org/2000/svg" width="14px" height="14px" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="#50575e" d="M11.991 0a.883.883 0 0 0-.871.817v3.02a.883.883 0 0 0 .88.884a.883.883 0 0 0 .88-.88V.816A.883.883 0 0 0 11.991 0m7.705 3.109a.88.88 0 0 0-.521.174L16.8 5.231a.88.88 0 0 0 .559 1.563a.88.88 0 0 0 .56-.2l2.37-1.951a.88.88 0 0 0-.594-1.534M4.32 3.122a.883.883 0 0 0-.611 1.52l2.37 1.951a.88.88 0 0 0 .56.2v-.002a.88.88 0 0 0 .56-1.56L4.828 3.283a.9.9 0 0 0-.508-.16zm7.66 3.228a5.046 5.046 0 0 0-5.026 5.045v1.488H5.787a.967.967 0 0 0-.965.964v9.189a.967.967 0 0 0 .965.964h12.426a.967.967 0 0 0 .964-.964v-9.19a.967.967 0 0 0-.964-.963h-1.168v-1.488A5.046 5.046 0 0 0 11.98 6.35m.012 2.893a2.15 2.15 0 0 1 2.16 2.152v1.488H9.847v-1.488a2.15 2.15 0 0 1 2.145-2.152m7.382.503a.883.883 0 1 0 .07 1.763h3.027a.883.883 0 0 0 0-1.76h-3.027zM1.529 9.75a.883.883 0 0 0 0 1.76h2.999a.883.883 0 0 0 0-1.76zm10.46 6.774a1.28 1.28 0 0 1 .64 2.393v1.245a.63.63 0 0 1-1.259 0v-1.245a1.28 1.28 0 0 1 .619-2.393"/></svg>
					<span class="screen-reader-text"><?php echo esc_html( $encrypted_label ); ?></span>
				</span>
			<?php endif; ?>
			<?php if ( '' !== $policy_label ) : ?>
				<span class="asenha-archive-policy-indicator"
					title="<?php echo esc_attr( $policy_label ); ?>"
					aria-label="<?php echo esc_attr( $policy_label ); ?>"
					role="img">
					<svg xmlns="http://www.w3.org/2000/svg" width="14px" height="14px" viewBox="0 0 24 24"><path fill="#50575e" d="m12 1l8.217 1.826a1 1 0 0 1 .783.976v9.987a6 6 0 0 1-2.672 4.992L12 23l-6.328-4.219A6 6 0 0 1 3 13.79V3.802a1 1 0 0 1 .783-.976zm4.452 7.222l-4.95 4.949l-2.828-2.828l-1.414 1.414L11.503 16l6.364-6.364z"/></svg>
					<span class="screen-reader-text"><?php echo esc_html( $policy_label ); ?></span>
				</span>
			<?php endif; ?>
		</span>
		<?php
	}

	/**
	 * Render archive note toggle button (sticky-note icon).
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @param array $args Optional args: note_panel_id.
	 * @return void
	 */
	private function render_archive_note_toggle( $file, $args = array() ) {
		$file = is_array( $file ) ? $file : array();
		$args = is_array( $args ) ? $args : array();

		$note_panel_id   = isset( $args['note_panel_id'] ) ? sanitize_html_class( (string) $args['note_panel_id'] ) : '';
		$has_note        = $this->archive_row_has_note( $file );
		$note_toggle_cls = 'asenha-archive-note-toggle';
		if ( $has_note ) {
			$note_toggle_cls .= ' asenha-archive-note-toggle--has-note';
		}
		$note_toggle_aria = __( 'Show or hide backup note', 'admin-site-enhancements' );
		?>
		<button
			type="button"
			class="<?php echo esc_attr( $note_toggle_cls ); ?>"
			aria-expanded="false"
			<?php if ( '' !== $note_panel_id ) : ?>
				aria-controls="<?php echo esc_attr( $note_panel_id ); ?>"
			<?php endif; ?>
			aria-label="<?php echo esc_attr( $note_toggle_aria ); ?>"
			title="<?php echo esc_attr( $note_toggle_aria ); ?>"
		>
			<svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 26 26">
				<path d="M0 0h26v26H0z" fill="none" />
				<path fill="currentColor" d="M4 0C1.795 0 0 1.795 0 4v18c0 2.205 1.795 4 4 4h13c1.063 0 2.539-1.535 4.25-3.281c.24-.244.47-.473.719-.719c.246-.248.506-.51.75-.75C24.466 19.538 26 18.063 26 17V4c0-2.205-1.795-4-4-4zm0 2h18a2 2 0 0 1 2 2v13c0 .995-1.002 1-2 1h-3c-.551 0-1 .449-1 1v3.063c0 .887.002 1.753-.719 1.937H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2m2.813 6A1.001 1.001 0 0 0 7 10h12a1 1 0 1 0 0-2H7a1 1 0 0 0-.094 0a1 1 0 0 0-.093 0m0 5A1.001 1.001 0 0 0 7 15h10a1 1 0 1 0 0-2H7a1 1 0 0 0-.094 0a1 1 0 0 0-.093 0" />
			</svg>
			<span class="screen-reader-text"><?php echo esc_html( $note_toggle_aria ); ?></span>
		</button>
		<?php
	}

	/**
	 * Render archive note panel and inline editor below a filename cell.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @param array $args Optional args: note_panel_id, note_context, origin_id.
	 * @return void
	 */
	private function render_archive_note_block( $file, $args = array() ) {
		$file = is_array( $file ) ? $file : array();
		$args = is_array( $args ) ? $args : array();

		$note_panel_id = isset( $args['note_panel_id'] ) ? sanitize_html_class( (string) $args['note_panel_id'] ) : '';
		if ( '' === $note_panel_id ) {
			$note_panel_id = 'asenha-archive-note-' . wp_generate_password( 8, false, false );
		}

		$note_context = isset( $args['note_context'] ) ? sanitize_key( (string) $args['note_context'] ) : 'local';
		if ( ! in_array( $note_context, array( 'local', 'storage' ), true ) ) {
			$note_context = 'local';
		}
		$origin_id = isset( $args['origin_id'] ) ? sanitize_text_field( (string) $args['origin_id'] ) : '';

		$filename          = isset( $file['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] ) : '';
		$baseline_filename = isset( $file['note_baseline_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['note_baseline_filename'] ) : '';
		if ( '' === $baseline_filename ) {
			$baseline_filename = $filename;
		}

		$note     = isset( $file['note'] ) ? (string) $file['note'] : '';
		$has_note = $this->archive_row_has_note( $file );
		$editor_id = 'asenha_archive_note_edit_' . preg_replace( '/[^a-z0-9_-]/i', '_', $note_panel_id );
		?>
		<div
			id="<?php echo esc_attr( $note_panel_id ); ?>"
			class="asenha-archive-note-panel"
			hidden
		>
			<div class="asenha-archive-note-panel-inner">
				<button type="button" class="button button-small asenha-archive-note-edit" title="<?php esc_attr_e( 'Edit', 'admin-site-enhancements' ); ?>" aria-label="<?php esc_attr_e( 'Edit', 'admin-site-enhancements' ); ?>">
					<span class="dashicons dashicons-edit" aria-hidden="true"></span>
				</button>
				<div class="asenha-archive-note-content">
					<?php if ( $has_note ) : ?>
						<?php echo wp_kses_post( $note ); ?>
					<?php else : ?>
						<p class="asenha-archive-note-placeholder"><?php esc_html_e( 'No note for this backup.', 'admin-site-enhancements' ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<div
			class="asenha-archive-note-editor-wrap"
			hidden
			data-filename="<?php echo esc_attr( $filename ); ?>"
			data-baseline-filename="<?php echo esc_attr( $baseline_filename ); ?>"
			data-context="<?php echo esc_attr( $note_context ); ?>"
			data-origin-id="<?php echo esc_attr( $origin_id ); ?>"
			data-note-panel-id="<?php echo esc_attr( $note_panel_id ); ?>"
		>
			<div class="asenha-archive-note-editor asenha-archive-note-editor-pending">
				<textarea
					id="<?php echo esc_attr( $editor_id ); ?>"
					class="asenha-archive-note-textarea"
					rows="4"
				><?php echo esc_textarea( $note ); ?></textarea>
			</div>
			<p class="asenha-archive-note-editor-actions">
				<button type="button" class="button button-primary asenha-archive-note-save"><?php esc_html_e( 'Save', 'admin-site-enhancements' ); ?></button>
				<button type="button" class="button button-secondary asenha-archive-note-cancel"><?php esc_html_e( 'Cancel', 'admin-site-enhancements' ); ?></button>
			</p>
		</div>
		<?php
	}

	/**
	 * Render filename column content including note toggle, panel, and editor.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file Archive row.
	 * @param array $args Optional args for filename cell and note block. Supports show_notes (bool, default true).
	 * @return void
	 */
	private function render_archive_filename_column_content( $file, $args = array() ) {
		$file = is_array( $file ) ? $file : array();
		$args = is_array( $args ) ? $args : array();

		if ( array_key_exists( 'show_notes', $args ) && empty( $args['show_notes'] ) ) {
			$this->render_archive_filename_cell( $file, $args );
			return;
		}

		$filename = isset( $file['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] ) : '';
		if ( '' === $filename ) {
			$filename = isset( $file['filename'] ) ? (string) $file['filename'] : '';
		}

		if ( empty( $args['note_panel_id'] ) && '' !== $filename ) {
			$args['note_panel_id'] = 'asenha-archive-note-' . md5( $filename );
		}

		?>
		<div class="asenha-archive-filename-column">
			<div class="asenha-archive-filename-main">
				<?php $this->render_archive_note_toggle( $file, $args ); ?>
				<?php $this->render_archive_filename_cell( $file, $args ); ?>
			</div>
			<?php $this->render_archive_note_block( $file, $args ); ?>
		</div>
		<?php
	}

	/**
	 * Render Storage tab.
	 *
	 * The Storage tab is used on a \"storage\" WordPress site to manage per-origin secrets
	 * and (in a later step) browse stored backup archives for each origin.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function render_storage_tab() {
		$storage_root_ok = $this->helper->ensure_storage_root_directory();

		$option_key = ASENHA_SLUG_U . '_extra';
		$options    = get_option( $option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$storage = array();
		if ( isset( $options['site_backup']['storage'] ) && is_array( $options['site_backup']['storage'] ) ) {
			$storage = $options['site_backup']['storage'];
		}

		$origins = array();
		if ( isset( $storage['origins'] ) ) {
			if ( is_array( $storage['origins'] ) ) {
				$origins = $storage['origins'];
			}
		}

		$storage_hash     = isset( $storage['storage_hash'] ) ? sanitize_text_field( (string) $storage['storage_hash'] ) : '';
		$storage_root_rel = ( '' !== $storage_hash ) ? ( 'asenha-storage-' . $storage_hash ) : '';
		$storage_root_dir = ( '' !== $storage_root_rel ) ? ( WP_CONTENT_DIR . '/' . $storage_root_rel ) : '';
		$storage_root_url = ( '' !== $storage_root_rel ) ? content_url( '/' . $storage_root_rel ) : '';
		$storage_site_url_for_copy = untrailingslashit( get_site_url() );

		$crypto = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( $option_key ) : null;

		// Precompute per-origin archives list and totals so we can render the grand total
		// next to the Storage tab's "Backup Archives" heading without a second filesystem pass.
		$origins_prepared          = array();
		$archives_total_bytes_all  = 0;
		foreach ( (array) $origins as $origin ) {
			if ( ! is_array( $origin ) ) {
				continue;
			}

			$origin_id  = isset( $origin['origin_id'] ) ? sanitize_text_field( (string) $origin['origin_id'] ) : '';
			$origin_url = isset( $origin['origin_site_url'] ) ? esc_url_raw( (string) $origin['origin_site_url'] ) : '';
			if ( '' === $origin_id || '' === $origin_url ) {
				continue;
			}

			$origin_url_no_protocol = str_replace( array( 'https://', 'http://' ), array( '', '' ), $origin_url );

			$secret_payload = ( isset( $origin['secret_payload'] ) && is_array( $origin['secret_payload'] ) ) ? $origin['secret_payload'] : array();
			$secret_plain   = '';
			if ( $crypto instanceof ASENHA_Site_Backup_Crypto ) {
				$secret_plain = $crypto->decrypt_secret( $secret_payload );
			} elseif ( isset( $secret_payload['plaintext'] ) && is_string( $secret_payload['plaintext'] ) ) {
				$secret_plain = (string) $secret_payload['plaintext'];
			}
			$secret_plain = (string) $secret_plain;

			$subdir = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';
			if ( '' === $subdir ) {
				$shortid = substr( str_replace( '-', '', (string) $origin_id ), 0, 8 );
				$subdir  = 'origin-' . $shortid;
			}

			$origin_dir_error = '';
			$origin_dir       = '';
			if ( '' !== $storage_root_dir ) {
				$origin_dir_res = $this->helper->ensure_storage_origin_directory( $subdir );
				if ( is_wp_error( $origin_dir_res ) ) {
					$origin_dir_error = $origin_dir_res->get_error_message();
				} else {
					$origin_dir = (string) $origin_dir_res;
				}
			}

			$origin_url_base = ( '' !== $storage_root_url ) ? ( rtrim( $storage_root_url, '/\\' ) . '/' . $subdir ) : '';

			$archives                  = array();
			$origin_archives_total_bytes = 0;
			if ( '' !== $origin_dir && is_dir( $origin_dir ) ) {
				try {
					$iterator = new DirectoryIterator( $origin_dir );
					foreach ( $iterator as $entry ) {
						if ( $entry->isDot() || ! $entry->isFile() ) {
							continue;
						}

						$name    = $entry->getFilename();
						$is_zip  = (bool) preg_match( '/\\.zip$/i', (string) $name );
						$is_meta = (bool) preg_match( '/\\.parts\\.json$/i', (string) $name );
						if ( ! $is_zip && ! $is_meta ) {
							continue;
						}

						$filename = $this->helper->sanitize_backup_filename_basename( (string) $name );
						if ( '' === $filename ) {
							continue;
						}

						$mtime = (int) $entry->getMTime();
						$type  = $this->helper->get_backup_type_from_filename( $filename );

						$is_multipart     = $is_meta;
						$total_bytes      = (int) $entry->getSize();
						$multipart_parts  = array();
						$backup_method    = '';
						$base_filename    = '';
						$parent_filename  = '';
						$sequence         = 0;
						$chain_id         = '';
						$template_scope_hash = '';
						$policy_id        = '';
						$policy_title     = '';
						$archive_encryption_enabled  = false;
						$archive_encryption_algo     = '';
						$archive_passphrase_required = false;

						if ( $is_multipart && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
							$multipart = new ASENHA_Site_Backup_Multipart();
							$meta_path = $entry->getPathname();
							$meta      = $multipart->read_meta_file( $meta_path );
							if ( is_array( $meta ) ) {
								$total_bytes     = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : $total_bytes;
								$multipart_parts = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();

								// Best-effort: chain metadata (new multipart archives going forward).
								$backup_method = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
								$base_filename = isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
								$parent_filename = isset( $meta['parent_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['parent_filename'] ) : '';
								$sequence = isset( $meta['sequence'] ) ? max( 0, (int) $meta['sequence'] ) : 0;
								$chain_id = isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '';
								$template_scope_hash = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
								$policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
								$policy_title = isset( $meta['policy_title'] ) ? sanitize_text_field( (string) $meta['policy_title'] ) : '';
								$archive_encryption_enabled  = ! empty( $meta['archive_encryption_enabled'] );
								$archive_encryption_algo     = isset( $meta['archive_encryption_algo'] ) ? sanitize_key( (string) $meta['archive_encryption_algo'] ) : '';
								$archive_passphrase_required = ! empty( $meta['archive_passphrase_required'] ) || $archive_encryption_enabled;
							}
						}

						if ( ! $is_multipart && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
							$archive  = new ASENHA_Site_Backup_Archive();
							$manifest = $archive->read_manifest( $entry->getPathname() );
							if ( is_array( $manifest ) ) {
								$policy_id = isset( $manifest['policy_id'] ) ? sanitize_text_field( (string) $manifest['policy_id'] ) : '';
								$policy_title = isset( $manifest['policy_title'] ) ? sanitize_text_field( (string) $manifest['policy_title'] ) : '';
								$archive_encryption_enabled  = ! empty( $manifest['archive_encryption_enabled'] );
								$archive_encryption_algo     = isset( $manifest['archive_encryption_algo'] ) ? sanitize_key( (string) $manifest['archive_encryption_algo'] ) : '';
								$archive_passphrase_required = ! empty( $manifest['archive_passphrase_required'] ) || $archive_encryption_enabled;
							}
						}

						if ( $archive_encryption_enabled && '' === $archive_encryption_algo ) {
							$archive_encryption_algo = 'aes-256';
						}

						$origin_archives_total_bytes += max( 0, (int) $total_bytes );

						$archives[] = array(
							'filename'        => $filename,
							'path'            => $entry->getPathname(),
							'size'            => (int) $total_bytes,
							'size_human'      => $this->helper->format_bytes( (int) $total_bytes ),
							'modified'        => $mtime,
							'modified_human'  => wp_date(
								get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
								$mtime
							),
							'type'            => isset( $type['type'] ) ? (string) $type['type'] : 'unknown',
							'type_label'      => isset( $type['label'] ) ? (string) $type['label'] : __( 'Unknown', 'admin-site-enhancements' ),
							'is_multipart'    => (bool) $is_multipart,
							'multipart_parts' => is_array( $multipart_parts ) ? $multipart_parts : array(),
							'backup_method'   => $backup_method,
							'base_filename'   => $base_filename,
							'parent_filename' => $parent_filename,
							'sequence'        => $sequence,
							'chain_id'        => $chain_id,
							'template_scope_hash' => $template_scope_hash,
							'policy_id'       => $policy_id,
							'policy_title'    => $policy_title,
							'archive_encryption_enabled'  => (bool) $archive_encryption_enabled,
							'archive_encryption_algo'     => $archive_encryption_algo,
							'archive_passphrase_required' => (bool) $archive_passphrase_required,
							'is_encrypted_archive'        => (bool) ( $archive_encryption_enabled || $archive_passphrase_required ),
						);
					}
				} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Best-effort only.
				}
			}

			if ( ! empty( $archives ) ) {
				usort(
					$archives,
					function( $a, $b ) {
						$am = is_array( $a ) && isset( $a['modified'] ) ? (int) $a['modified'] : 0;
						$bm = is_array( $b ) && isset( $b['modified'] ) ? (int) $b['modified'] : 0;
						return $bm - $am;
					}
				);
				$archives = $this->enrich_archive_rows_with_notes( $archives, 'storage', $origin_id );
			}

			$archives_total_bytes_all += max( 0, (int) $origin_archives_total_bytes );

			$origins_prepared[] = array(
				'origin_id'             => $origin_id,
				'origin_url'            => $origin_url,
				'origin_url_no_protocol'=> $origin_url_no_protocol,
				'secret_plain'          => $secret_plain,
				'origin_dir'            => $origin_dir,
				'origin_dir_error'      => $origin_dir_error,
				'origin_url_base'       => $origin_url_base,
				'archives'              => $archives,
				'archives_total_bytes'  => (int) $origin_archives_total_bytes,
			);
		}

		if ( ! empty( $origins_prepared ) ) {
			usort(
				$origins_prepared,
				static function( $a, $b ) {
					$as = isset( $a['origin_url_no_protocol'] ) ? (string) $a['origin_url_no_protocol'] : '';
					$bs = isset( $b['origin_url_no_protocol'] ) ? (string) $b['origin_url_no_protocol'] : '';
					return strcasecmp( $as, $bs );
				}
			);
		}

		$storage_rollup_site_count = count( $origins_prepared );
		$storage_rollup_oldest_ts  = null;
		$storage_rollup_latest_ts  = null;
		foreach ( (array) $origins_prepared as $rollup_origin ) {
			if ( ! is_array( $rollup_origin ) || empty( $rollup_origin['archives'] ) || ! is_array( $rollup_origin['archives'] ) ) {
				continue;
			}
			foreach ( $rollup_origin['archives'] as $arch_row ) {
				if ( ! is_array( $arch_row ) ) {
					continue;
				}
				$m = isset( $arch_row['modified'] ) ? (int) $arch_row['modified'] : 0;
				if ( $m <= 0 ) {
					continue;
				}
				if ( null === $storage_rollup_oldest_ts || $m < $storage_rollup_oldest_ts ) {
					$storage_rollup_oldest_ts = $m;
				}
				if ( null === $storage_rollup_latest_ts || $m > $storage_rollup_latest_ts ) {
					$storage_rollup_latest_ts = $m;
				}
			}
		}

		$storage_rollup_date_format = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
		/* translators: Em dash placeholder when no archive date is available. */
		$storage_rollup_dash = __( '—', 'admin-site-enhancements' );
		if ( null !== $storage_rollup_oldest_ts && $storage_rollup_oldest_ts > 0 ) {
			$storage_rollup_oldest_human = wp_date( $storage_rollup_date_format, $storage_rollup_oldest_ts );
		} else {
			$storage_rollup_oldest_human = $storage_rollup_dash;
		}
		if ( null !== $storage_rollup_latest_ts && $storage_rollup_latest_ts > 0 ) {
			$storage_rollup_latest_human = wp_date( $storage_rollup_date_format, $storage_rollup_latest_ts );
		} else {
			$storage_rollup_latest_human = $storage_rollup_dash;
		}

		$storage_rollup_sites_label = sprintf(
			/* translators: %s: Number of configured origin sites (formatted per locale). */
			_n( '%s site', '%s sites', $storage_rollup_site_count, 'admin-site-enhancements' ),
			number_format_i18n( $storage_rollup_site_count )
		);
		?>
		<div class="asenha-storage-tab" id="asenha-storage-tab">
			<div class="asenha-backup-section asenha-storage-origins">
				<h2><?php esc_html_e( 'Backup Storage', 'admin-site-enhancements' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'You can use this website as a remote location for backing up other websites.', 'admin-site-enhancements' ); ?>
				</p>
				<?php if ( is_wp_error( $storage_root_ok ) ) : ?>
					<div class="notice notice-error inline">
						<p><?php echo esc_html( $storage_root_ok->get_error_message() ); ?></p>
					</div>
				<?php endif; ?>

				<p>
					<button type="button" class="button" id="asenha-storage-show-add-origin">
						<?php esc_html_e( 'Add New Site to Backup', 'admin-site-enhancements' ); ?>
					</button>
				</p>

				<div id="asenha-storage-add-origin-form" style="display:none;">
					<table class="form-table">
						<tr>
							<th scope="row">
								<label for="asenha-storage-origin-site-url">
									<?php esc_html_e( 'Origin site URL', 'admin-site-enhancements' ); ?>
								</label>
							</th>
							<td>
								<input
									type="url"
									class="regular-text"
									id="asenha-storage-origin-site-url"
									placeholder="https://www.example.com"
									autocomplete="off"
								/>
								<p class="description">
									<?php esc_html_e( 'Enter the full origin site URL (including https://).', 'admin-site-enhancements' ); ?>
								</p>
								<p>
									<button type="button" class="button button-primary" id="asenha-storage-add-origin-submit">
										<?php esc_html_e( 'Add Site', 'admin-site-enhancements' ); ?>
									</button>
									<button type="button" class="button" id="asenha-storage-add-origin-cancel">
										<?php esc_html_e( 'Cancel', 'admin-site-enhancements' ); ?>
									</button>
									<span class="spinner" id="asenha-storage-add-origin-spinner" style="float:none; display:none;"></span>
								</p>
							</td>
						</tr>
					</table>
				</div>
				
				<div class="asenha-backup-archives-header asenha-storage-backup-archives-header">
					<h2>
						<?php esc_html_e( 'Backup Archives', 'admin-site-enhancements' ); ?>
						<span class="asenha-total-size" id="asenha-storage-archives-grand-total"><?php echo esc_html( $this->helper->format_bytes( (int) $archives_total_bytes_all ) ); ?></span>
						<?php if ( ! empty( $origins_prepared ) ) : ?>
						<span class="asenha-storage-backup-archives-rollup">
							<span class="asenha-storage-backup-archives-rollup-icon" aria-hidden="true">&#9654;</span>
							<span class="asenha-storage-backup-archives-rollup-meta">
								<?php echo esc_html( $storage_rollup_sites_label ); ?>
								<span class="asenha-storage-backup-archives-rollup-sep" aria-hidden="true"> | </span>
								<?php
								/* translators: 1: "Oldest:" label, 2: backup date/time or an em dash when none. */
								printf(
									'%1$s %2$s',
									esc_html( __( 'Oldest:', 'admin-site-enhancements' ) ),
									esc_html( $storage_rollup_oldest_human )
								);
								?>
								<span class="asenha-storage-backup-archives-rollup-sep" aria-hidden="true"> | </span>
								<?php
								/* translators: 1: "Latest:" label, 2: backup date/time or an em dash when none. */
								printf(
									'%1$s %2$s',
									esc_html( __( 'Latest:', 'admin-site-enhancements' ) ),
									esc_html( $storage_rollup_latest_human )
								);
								?>
							</span>
						</span>
						<?php endif; ?>
					</h2>
					<div class="asenha-backup-archives-actions">
						<div class="asenha-storage-origins-sort-wrap">
							<label for="asenha-storage-origins-sort" class="asenha-storage-origins-sort-label">
								<?php esc_html_e( 'Sort by', 'admin-site-enhancements' ); ?>
							</label>
							<select
								id="asenha-storage-origins-sort"
								class="asenha-storage-origins-sort"
								<?php echo empty( $origins_prepared ) ? ' disabled' : ''; ?>
								aria-label="<?php echo esc_attr__( 'Sort backup archives by', 'admin-site-enhancements' ); ?>"
							>
								<option value="site_name"><?php esc_html_e( 'Site name', 'admin-site-enhancements' ); ?></option>
								<option value="total_size"><?php esc_html_e( 'Total size', 'admin-site-enhancements' ); ?></option>
								<option value="recency"><?php esc_html_e( 'Recency', 'admin-site-enhancements' ); ?></option>
							</select>
						</div>
						<button
							type="button"
							id="asenha-storage-expand-all-archives"
							class="button"
							aria-expanded="false"
							<?php echo empty( $origins_prepared ) ? ' disabled' : ''; ?>
						>
							<?php esc_html_e( 'Expand All Archives', 'admin-site-enhancements' ); ?>
						</button>
					</div>
				</div>

				<hr />

				<div id="asenha-storage-origins-list">
					<?php if ( empty( $origins_prepared ) ) : ?>
						<p class="description"><?php esc_html_e( 'No origin sites yet. Click “Add New Site to Backup” to add one.', 'admin-site-enhancements' ); ?></p>
					<?php else : ?>
						<?php foreach ( (array) $origins_prepared as $origin ) : ?>
							<?php
							if ( ! is_array( $origin ) ) {
								continue;
							}
							$origin_id  = isset( $origin['origin_id'] ) ? sanitize_text_field( (string) $origin['origin_id'] ) : '';
							$origin_url = isset( $origin['origin_url'] ) ? esc_url_raw( (string) $origin['origin_url'] ) : '';
							$origin_url_no_protocol = isset( $origin['origin_url_no_protocol'] ) ? (string) $origin['origin_url_no_protocol'] : '';
							if ( '' === $origin_id || '' === $origin_url ) {
								continue;
							}
							$secret_plain = isset( $origin['secret_plain'] ) ? (string) $origin['secret_plain'] : '';
							$origin_archives_total_bytes = isset( $origin['archives_total_bytes'] ) ? max( 0, (int) $origin['archives_total_bytes'] ) : 0;
							$secret_panel_id   = 'asenha-storage-secret-panel-' . $origin_id;
							$archives_panel_id = 'asenha-storage-origin-archives-' . $origin_id;

							$origin_dir_error = isset( $origin['origin_dir_error'] ) ? (string) $origin['origin_dir_error'] : '';
							$origin_dir       = isset( $origin['origin_dir'] ) ? (string) $origin['origin_dir'] : '';
							$origin_url_base  = isset( $origin['origin_url_base'] ) ? (string) $origin['origin_url_base'] : '';
							$archives         = ( isset( $origin['archives'] ) && is_array( $origin['archives'] ) ) ? $origin['archives'] : array();

							$chains = array();
							if ( '' !== $storage_root_rel && '' === $origin_dir_error && '' !== $origin_dir && is_dir( $origin_dir ) && ! empty( $archives ) ) {
								$chains = $this->group_archives_into_chains(
									$archives,
									array(
										'backup_dir'           => $origin_dir,
										'allow_manifest_probe' => true,
									)
								);
							}
							$storage_archives_summary_stats = $this->build_storage_origin_archives_summary_stats( $chains );
							$storage_archives_summary_label = $this->format_storage_origin_archives_summary_label( $storage_archives_summary_stats );
							$storage_archives_latest_ts       = isset( $storage_archives_summary_stats['latest_ts'] ) ? max( 0, (int) $storage_archives_summary_stats['latest_ts'] ) : 0;
							$origin_policy_filter_options     = $this->collect_archive_policy_filter_options_from_chains( $chains );
							$origin_has_incrementals          = false;
							foreach ( (array) $chains as $origin_chain ) {
								if ( ! empty( $origin_chain['incrementals'] ) && is_array( $origin_chain['incrementals'] ) ) {
									$origin_has_incrementals = true;
									break;
								}
							}
							?>
							<div class="asenha-storage-origin" data-origin-id="<?php echo esc_attr( $origin_id ); ?>" data-archives-total-bytes="<?php echo esc_attr( (string) $origin_archives_total_bytes ); ?>" data-archives-latest-ts="<?php echo esc_attr( (string) $storage_archives_latest_ts ); ?>">
								<div class="asenha-storage-origin-title-wrap">
									<h3 class="asenha-storage-origin-title">
										<a href="<?php echo esc_attr( $origin_url ); ?>"><?php echo esc_html( $origin_url_no_protocol ); ?></a>
									</h3>
									<span class="asenha-total-size"><?php echo esc_html( $this->helper->format_bytes( $origin_archives_total_bytes ) ); ?></span>
									<button
										type="button"
										class="asenha-storage-origin-archives-toggle"
										aria-expanded="false"
										aria-controls="<?php echo esc_attr( $archives_panel_id ); ?>"
										aria-label="<?php echo esc_attr__( 'Show or hide backup archives for this site', 'admin-site-enhancements' ); ?>"
									><?php echo esc_html( $storage_archives_summary_label ); ?></button>
									<div class="asenha-storage-origin-links">
										<a
											href="#"
											class="asenha-storage-origin-manage-secret"
											aria-expanded="false"
											aria-controls="<?php echo esc_attr( $secret_panel_id ); ?>"
										>
											<?php esc_html_e( 'Manage secret key', 'admin-site-enhancements' ); ?>
										</a>
										<a
											href="#"
											class="asenha-storage-origin-delete-storage"
											data-origin-id="<?php echo esc_attr( $origin_id ); ?>"
										>
											<?php esc_html_e( 'Delete storage', 'admin-site-enhancements' ); ?>
										</a>
									</div>
								</div>

								<div class="asenha-storage-secret-panel" id="<?php echo esc_attr( $secret_panel_id ); ?>">
									<p class="description">
										<?php echo wp_kses_post( '<strong>Secret key</strong> (treat this like a password).', 'admin-site-enhancements' ); ?>
									</p>
									<div class="asenha-storage-secret-row">
										<input
											type="text"
											class="regular-text code asenha-storage-origin-secret"
											readonly
											value="<?php echo esc_attr( $secret_plain ); ?>"
										/>
										<button
											type="button"
											class="button asenha-storage-origin-regenerate"
											data-origin-id="<?php echo esc_attr( $origin_id ); ?>"
										>
											<?php esc_html_e( 'Regenerate', 'admin-site-enhancements' ); ?>
										</button>
										<button
											type="button"
											class="button asenha-copy-text"
											data-copy-source="input.asenha-storage-origin-secret"
										>
											<?php esc_html_e( 'Copy Secret Key', 'admin-site-enhancements' ); ?>
										</button>
										<button
											type="button"
											class="button asenha-copy-backup-url"
											data-url="<?php echo esc_attr( $storage_site_url_for_copy ); ?>"
										>
											<?php esc_html_e( 'Copy This Storage Site URL', 'admin-site-enhancements' ); ?>
										</button>
										<span class="spinner asenha-storage-origin-spinner" style="float:none; display:none;"></span>
									</div>
								</div>

								<div id="<?php echo esc_attr( $archives_panel_id ); ?>" class="asenha-storage-origin-archives-panel" hidden>
								<?php if ( ! empty( $archives ) ) : ?>
									<div class="asenha-storage-origin-archives-toolbar">
										<?php $this->render_archive_policy_filter_markup( $origin_policy_filter_options, 'asenha-storage-archives-policy-filter-' . $origin_id ); ?>
										<?php if ( $origin_has_incrementals ) : ?>
											<button type="button"
												class="button button-secondary asenha-toggle-all-incrementals"
												data-expand-label="<?php echo esc_attr__( 'Expand Incrementals', 'admin-site-enhancements' ); ?>"
												data-collapse-label="<?php echo esc_attr__( 'Collapse Incrementals', 'admin-site-enhancements' ); ?>">
												<?php esc_html_e( 'Expand Incrementals', 'admin-site-enhancements' ); ?>
											</button>
										<?php endif; ?>
										<button type="button"
											class="button button-secondary asenha-toggle-all-notes"
											data-expand-label="<?php echo esc_attr__( 'Expand Notes', 'admin-site-enhancements' ); ?>"
											data-collapse-label="<?php echo esc_attr__( 'Collapse Notes', 'admin-site-enhancements' ); ?>">
											<?php esc_html_e( 'Expand Notes', 'admin-site-enhancements' ); ?>
										</button>
									</div>
								<?php endif; ?>
								<div class="asenha-storage-origin-archives">
									<?php if ( '' === $storage_root_rel ) : ?>
										<p class="description">
											<?php esc_html_e( 'Storage directory is not initialized yet.', 'admin-site-enhancements' ); ?>
										</p>
									<?php elseif ( '' !== $origin_dir_error ) : ?>
										<div class="notice notice-error inline">
											<p><?php echo esc_html( $origin_dir_error ); ?></p>
										</div>
									<?php elseif ( '' === $origin_dir || ! is_dir( $origin_dir ) ) : ?>
										<p class="description">
											<?php esc_html_e( 'No archives found for this origin site yet.', 'admin-site-enhancements' ); ?>
										</p>
									<?php elseif ( empty( $archives ) ) : ?>
										<p class="description">
											<?php esc_html_e( 'No archives found for this origin site yet.', 'admin-site-enhancements' ); ?>
										</p>
									<?php else : ?>
										<?php $chain_index = 0; ?>
										<table class="wp-list-table widefat fixed striped asenha-storage-archives-table">
											<thead>
												<tr>
													<th class="column-type"><?php esc_html_e( 'Type', 'admin-site-enhancements' ); ?></th>
													<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
													<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
													<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
													<th class="column-actions"><?php esc_html_e( 'Actions', 'admin-site-enhancements' ); ?></th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ( (array) $chains as $chain ) : ?>
													<?php
													$file         = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
													$incrementals = isset( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ? $chain['incrementals'] : array();
													$base_role    = isset( $chain['base_role'] ) ? (string) $chain['base_role'] : 'baseline';
													$stripe_class = ( 0 === ( $chain_index % 2 ) ) ? 'asenha-chain-stripe-odd' : 'asenha-chain-stripe-even';

													if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
														continue;
													}
													$filename = $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] );
													if ( '' === $filename ) {
														continue;
													}
													$file_url = ( '' !== $origin_url_base ) ? ( $origin_url_base . '/' . rawurlencode( $filename ) ) : '';
													$copy_url = $file_url;
													$copy_url_chain_entries = array();
													if ( 'baseline' === $base_role && ! empty( $incrementals ) ) {
														$copy_url_chain_entries = $this->build_progressive_chain_copy_url_entries( $file_url, $file, $incrementals );
													}
													?>
													<?php
													$base_modified_ts = isset( $file['modified'] ) ? max( 0, (int) $file['modified'] ) : 0;
													$base_modified_human = isset( $file['modified_human'] ) ? (string) $file['modified_human'] : '';
													if ( '' === $base_modified_human && $base_modified_ts > 0 ) {
														$base_modified_human = wp_date(
															get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
															$base_modified_ts
														);
													}
													$base_size_bytes = isset( $file['size'] ) ? max( 0, (int) $file['size'] ) : 0;
													?>
													<?php
													$base_policy_id = isset( $file['policy_id'] ) ? sanitize_text_field( (string) $file['policy_id'] ) : '';
													$base_has_note  = $this->archive_row_has_note( $file ) ? '1' : '0';
													?>
													<tr class="asenha-chain-base-row <?php echo esc_attr( $stripe_class ); ?>" data-origin-id="<?php echo esc_attr( $origin_id ); ?>" data-filename="<?php echo esc_attr( $filename ); ?>" data-size-bytes="<?php echo esc_attr( (string) $base_size_bytes ); ?>" data-modified-ts="<?php echo esc_attr( (string) $base_modified_ts ); ?>" data-modified-human="<?php echo esc_attr( $base_modified_human ); ?>" data-chain-base-role="<?php echo esc_attr( $base_role ); ?>" data-policy-id="<?php echo esc_attr( $base_policy_id ); ?>" data-has-note="<?php echo esc_attr( $base_has_note ); ?>">
														<td class="column-type">
															<?php if ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) ) : ?>
																<?php esc_html_e( 'Incremental', 'admin-site-enhancements' ); ?>
															<?php else : ?>
																<?php echo esc_html( isset( $file['type_label'] ) ? (string) $file['type_label'] : __( 'Unknown', 'admin-site-enhancements' ) ); ?>
															<?php endif; ?>
														</td>
														<td class="column-filename">
															<?php
															$file_for_display = $file;
															$file_for_display['filename'] = $filename;
															$this->render_archive_filename_column_content(
																$file_for_display,
																array(
																	'broken_reason' => ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) && ! empty( $chain['broken_reason'] ) ) ? (string) $chain['broken_reason'] : '',
																	'note_context'  => 'storage',
																	'origin_id'     => $origin_id,
																	'show_notes'    => ( 'baseline' === $base_role ),
																)
															);
															?>
														</td>
														<td class="column-size"><?php echo esc_html( isset( $file['size_human'] ) ? (string) $file['size_human'] : '' ); ?></td>
														<td class="column-date"><?php echo esc_html( isset( $file['modified_human'] ) ? (string) $file['modified_human'] : '' ); ?></td>
														<td class="column-actions">
															<?php if ( ! empty( $file['is_multipart'] ) && ! empty( $file['multipart_parts'] ) && is_array( $file['multipart_parts'] ) ) : ?>
																<details class="asenha-multipart-download">
																	<summary class="button button-small">
																		<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																	</summary>
																	<ul class="asenha-multipart-parts-list">
																		<li class="asenha-multipart-download-meta">
																			<a href="<?php echo esc_url( $file_url ); ?>">
																				<?php esc_html_e( 'Metadata file', 'admin-site-enhancements' ); ?>
																			</a>
																		</li>
																		<?php foreach ( (array) $file['multipart_parts'] as $part ) : ?>
																			<?php
																			if ( ! is_array( $part ) || empty( $part['name'] ) ) {
																				continue;
																			}
																			$part_name = $this->helper->sanitize_backup_filename_basename( (string) $part['name'] );
																			if ( '' === $part_name ) {
																				continue;
																			}
																			$part_size = isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
																			$part_index = isset( $part['index'] ) ? (int) $part['index'] : 0;
																			$part_url = ( '' !== $origin_url_base ) ? ( $origin_url_base . '/' . rawurlencode( $part_name ) ) : '';
																			?>
																			<li>
																				<a href="<?php echo esc_url( $part_url ); ?>">
																					<?php
																					if ( $part_index > 0 ) {
																						printf(
																							/* translators: %s: part number (e.g. 001) */
																							esc_html__( 'part%s', 'admin-site-enhancements' ),
																							esc_html( str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) )
																						);
																					} else {
																						echo esc_html( $part_name );
																					}
																					?>
																				</a>
																				<?php if ( $part_size > 0 ) : ?>
																					<span class="asenha-multipart-part-size">
																						<?php echo esc_html( $this->helper->format_bytes( $part_size ) ); ?>
																					</span>
																				<?php endif; ?>
																			</li>
																		<?php endforeach; ?>
																	</ul>
																</details>
															<?php else : ?>
																<a href="<?php echo esc_url( $file_url ); ?>" class="button button-small">
																	<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																</a>
															<?php endif; ?>
															<?php if ( count( $copy_url_chain_entries ) > 1 ) : ?>
																<?php $this->render_copy_url_chain_action_popup( $copy_url_chain_entries ); ?>
															<?php elseif ( '' !== $copy_url ) : ?>
																<button type="button" class="button button-small asenha-copy-backup-url" data-url="<?php echo esc_url( $copy_url ); ?>">
																	<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
																</button>
															<?php endif; ?>
															<button type="button" class="button button-small asenha-storage-delete-archive" data-origin-id="<?php echo esc_attr( $origin_id ); ?>" data-filename="<?php echo esc_attr( $filename ); ?>">
																<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
															</button>
														</td>
													</tr>

													<?php if ( ! empty( $incrementals ) ) : ?>
														<?php $incrementals_summary = $this->get_incrementals_summary_label( $incrementals, 'storage' ); ?>
														<tr class="asenha-chain-incrementals-row asenha-chain-incrementals-row-storage <?php echo esc_attr( $stripe_class ); ?>">
															<td colspan="5">
																<div class="asenha-chain-incrementals-grid asenha-chain-incrementals-grid-storage">
																	<div class="asenha-chain-incrementals-spacer" aria-hidden="true"></div>
																	<details class="asenha-chain-incrementals">
																		<summary><?php echo esc_html( $incrementals_summary ); ?></summary>
																		<div class="asenha-chain-incrementals-body">
																			<table class="widefat fixed asenha-chain-incrementals-table asenha-chain-incrementals-table-storage">
																				<colgroup>
																					<col class="asenha-inc-col-filename" />
																					<col class="asenha-inc-col-size" />
																					<col class="asenha-inc-col-date" />
																					<col class="asenha-inc-col-actions" />
																				</colgroup>
																				<thead class="screen-reader-text">
																					<tr>
																						<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
																						<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
																						<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
																						<th class="column-actions"><?php esc_html_e( 'Actions', 'admin-site-enhancements' ); ?></th>
																					</tr>
																				</thead>
																				<tbody>
																					<?php foreach ( (array) $incrementals as $inc ) : ?>
																						<?php
																						if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
																							continue;
																						}
																						$inc_filename = $this->helper->sanitize_backup_filename_basename( (string) $inc['filename'] );
																						if ( '' === $inc_filename ) {
																							continue;
																						}
																						$inc_url              = ( '' !== $origin_url_base ) ? ( $origin_url_base . '/' . rawurlencode( $inc_filename ) ) : '';
																						$inc_row_summary_meta = $this->get_incremental_row_summary_meta( $inc, 'storage' );
																						?>
																						<tr data-origin-id="<?php echo esc_attr( $origin_id ); ?>" data-filename="<?php echo esc_attr( $inc_filename ); ?>" data-size-bytes="<?php echo esc_attr( (string) $inc_row_summary_meta['size_bytes'] ); ?>" data-modified-ts="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_ts'] ); ?>" data-modified-human="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_human'] ); ?>" data-locations="<?php echo esc_attr( implode( ',', (array) $inc_row_summary_meta['locations'] ) ); ?>">
																							<td class="column-filename">
																								<?php
																								$inc_for_display = $inc;
																								$inc_for_display['filename'] = $inc_filename;
																								$this->render_archive_filename_column_content(
																									$inc_for_display,
																									array(
																										'note_context' => 'storage',
																										'origin_id'    => $origin_id,
																										'show_notes'   => false,
																									)
																								);
																								?>
																							</td>
																							<td class="column-size"><?php echo esc_html( isset( $inc['size_human'] ) ? (string) $inc['size_human'] : '' ); ?></td>
																							<td class="column-date"><?php echo esc_html( isset( $inc['modified_human'] ) ? (string) $inc['modified_human'] : '' ); ?></td>
																							<td class="column-actions">
																								<?php if ( ! empty( $inc['is_multipart'] ) && ! empty( $inc['multipart_parts'] ) && is_array( $inc['multipart_parts'] ) ) : ?>
																									<details class="asenha-multipart-download">
																										<summary class="button button-small">
																											<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																										</summary>
																										<ul class="asenha-multipart-parts-list">
																											<li class="asenha-multipart-download-meta">
																												<a href="<?php echo esc_url( $inc_url ); ?>">
																													<?php esc_html_e( 'Metadata file', 'admin-site-enhancements' ); ?>
																												</a>
																											</li>
																											<?php foreach ( (array) $inc['multipart_parts'] as $part ) : ?>
																												<?php
																												if ( ! is_array( $part ) || empty( $part['name'] ) ) {
																													continue;
																												}
																												$part_name  = $this->helper->sanitize_backup_filename_basename( (string) $part['name'] );
																												$part_size  = isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
																												$part_index = isset( $part['index'] ) ? (int) $part['index'] : 0;
																												if ( '' === $part_name ) {
																													continue;
																												}
																												$part_url = ( '' !== $origin_url_base ) ? ( $origin_url_base . '/' . rawurlencode( $part_name ) ) : '';
																												?>
																												<li>
																													<a href="<?php echo esc_url( $part_url ); ?>">
																														<?php
																														if ( $part_index > 0 ) {
																															printf(
																																/* translators: %s: part number (e.g. 001) */
																																esc_html__( 'part%s', 'admin-site-enhancements' ),
																																esc_html( str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) )
																															);
																														} else {
																															echo esc_html( $part_name );
																														}
																														?>
																													</a>
																													<?php if ( $part_size > 0 ) : ?>
																														<span class="asenha-multipart-part-size">
																															<?php echo esc_html( $this->helper->format_bytes( $part_size ) ); ?>
																														</span>
																													<?php endif; ?>
																												</li>
																											<?php endforeach; ?>
																										</ul>
																									</details>
																								<?php else : ?>
																									<a href="<?php echo esc_url( $inc_url ); ?>" class="button button-small">
																										<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																									</a>
																								<?php endif; ?>

																								<button type="button" class="button button-small asenha-storage-delete-archive" data-origin-id="<?php echo esc_attr( $origin_id ); ?>" data-filename="<?php echo esc_attr( $inc_filename ); ?>">
																									<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
																								</button>

																								<?php if ( '' !== $inc_url ) : ?>
																									<button type="button" class="button button-small asenha-copy-backup-url" data-url="<?php echo esc_url( $inc_url ); ?>">
																										<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
																									</button>
																								<?php endif; ?>
																							</td>
																						</tr>
																					<?php endforeach; ?>
																				</tbody>
																			</table>
																		</div>
																	</details>
																</div>
															</td>
														</tr>
													<?php endif; ?>

													<?php $chain_index++; ?>
												<?php endforeach; ?>
											</tbody>
										</table>
									<?php endif; ?>
								</div>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Backup tab
	 */
	private function render_backup_tab() {
		$backup_subtab = isset( $_GET['backup_subtab'] ) ? sanitize_text_field( wp_unslash( $_GET['backup_subtab'] ) ) : 'create';
		if ( ! in_array( $backup_subtab, array( 'create', 'templates', 'locations', 'policies' ), true ) ) {
			$backup_subtab = 'create';
		}

		$base_url = admin_url( 'tools.php?page=' . $this->page_slug . '&tab=backup' );

		$backup_dir = (string) $this->helper->get_backup_directory();
		$backup_files_local = $this->helper->get_backup_files();
		// Filter to only show local backups (exclude imported backups).
		$backup_files_local = array_filter( $backup_files_local, function( $file ) {
			return is_array( $file ) && isset( $file['source'] ) && 'local' === $file['source'];
		} );

		// Build archive list from the archives index (includes remote-only backups).
		$backup_files = array();
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			$index->ensure_seeded_from_local( $this->helper );
			$index->reconcile_local_from_filesystem( $this->helper );
			$by_backup = $index->get_backups();

			foreach ( $by_backup as $key => $meta ) {
				if ( ! is_string( $key ) || '' === $key || ! is_array( $meta ) ) {
					continue;
				}
				$filename = isset( $meta['filename'] )
					? $this->helper->sanitize_backup_filename_basename( (string) $meta['filename'] )
					: $this->helper->sanitize_backup_filename_basename( (string) $key );
				if ( '' === $filename ) {
					continue;
				}
				$size      = isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0;
				$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
				if ( $created_at <= 0 ) {
					$created_at = time();
				}
				$locations = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
				$artifacts = isset( $meta['artifacts'] ) && is_array( $meta['artifacts'] ) ? $meta['artifacts'] : array();

				$is_multipart = false;
				$multipart_parts = array();
				$multipart_parts_index = isset( $meta['multipart_parts'] ) && is_array( $meta['multipart_parts'] ) ? $meta['multipart_parts'] : array();
				$meta_suffix = '.parts.json';
				if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) ) {
					$is_multipart = true;

					// Prefer multipart part metadata recorded in the archives index (works even for remote-only entries).
					if ( ! empty( $multipart_parts_index ) ) {
						$multipart_parts = $multipart_parts_index;
					} else {
						// Fallback: parse local meta file if present (shows actual part sizes).
						$meta_path = trailingslashit( $backup_dir ) . $filename;
						if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) && file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							$multipart = new ASENHA_Site_Backup_Multipart();
							$parsed    = $multipart->read_meta_file( $meta_path );
							if ( is_array( $parsed ) && ! empty( $parsed['parts'] ) && is_array( $parsed['parts'] ) ) {
								$multipart_parts = $parsed['parts'];
							}
						}
					}

					// Last resort: derive part list from recorded artifacts (names only).
					if ( empty( $multipart_parts ) && ! empty( $artifacts ) ) {
						foreach ( (array) $artifacts as $artifact ) {
							$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
							if ( '' === $artifact || $artifact === $filename ) {
								continue;
							}
							if ( preg_match( '/\\.part(\\d+)$/', $artifact, $m ) ) {
								$multipart_parts[] = array(
									'index' => (int) $m[1],
									'name'  => $artifact,
									'size'  => 0,
								);
							}
						}
					}

					// Normalize parts list to ensure safe names and stable ordering.
					$normalized_parts = array();
					foreach ( (array) $multipart_parts as $p ) {
						if ( ! is_array( $p ) ) {
							continue;
						}
						$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
						$part_name  = isset( $p['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $p['name'] ) : '';
						$part_size  = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
						if ( $part_index <= 0 || '' === $part_name ) {
							continue;
						}
						$normalized_parts[] = array(
							'index' => (int) $part_index,
							'name'  => $part_name,
							'size'  => (int) $part_size,
						);
					}
					usort( $normalized_parts, function( $a, $b ) {
						$ai = isset( $a['index'] ) ? (int) $a['index'] : 0;
						$bi = isset( $b['index'] ) ? (int) $b['index'] : 0;
						return $ai - $bi;
					} );
					$multipart_parts = $normalized_parts;
				}

				$type = $this->helper->get_backup_type_from_filename( $filename );
				$type_code  = isset( $type['type'] ) ? (string) $type['type'] : 'full';
				$type_label = isset( $type['label'] ) ? (string) $type['label'] : $type_code;

				$backup_files[] = array(
					'filename'       => $filename,
					'size'           => $size,
					'size_human'     => $this->helper->format_bytes( $size ),
					'modified'       => $created_at,
					'modified_human' => wp_date(
						get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
						$created_at
					),
					'type'           => $type_code,
					'type_label'     => $type_label,
					'backup_method'  => isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '',
					'chain_id'       => isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '',
					'base_filename'  => isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '',
					'parent_filename'=> isset( $meta['parent_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['parent_filename'] ) : '',
					'sequence'       => isset( $meta['sequence'] ) ? (int) $meta['sequence'] : 0,
					'source'         => 'local',
					'is_multipart'   => $is_multipart,
					'multipart_parts'=> $multipart_parts,
					'locations'      => $locations,
					'archive_encryption_enabled'  => ! empty( $meta['archive_encryption_enabled'] ),
					'archive_encryption_algo'     => ! empty( $meta['archive_encryption_algo'] ) ? sanitize_key( (string) $meta['archive_encryption_algo'] ) : '',
					'archive_passphrase_required' => ! empty( $meta['archive_passphrase_required'] ) || ! empty( $meta['archive_encryption_enabled'] ),
					'is_encrypted_archive'        => ! empty( $meta['archive_encryption_enabled'] ) || ! empty( $meta['archive_passphrase_required'] ),
					'policy_id'      => isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '',
					'policy_title'   => isset( $meta['policy_title'] ) ? sanitize_text_field( (string) $meta['policy_title'] ) : '',
					'artifacts'      => $artifacts,
				);
			}

			usort( $backup_files, function( $a, $b ) {
				$am = isset( $a['modified'] ) ? (int) $a['modified'] : 0;
				$bm = isset( $b['modified'] ) ? (int) $b['modified'] : 0;
				return $bm - $am;
			} );
		} else {
			// Fallback: local-only scan.
			$backup_files = array_values( $backup_files_local );
			foreach ( $backup_files as $i => $file ) {
				if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
					continue;
				}
				$backup_files[ $i ]['locations'] = array( 'local' => true );
				$backup_files[ $i ]['artifacts'] = array( sanitize_file_name( (string) $file['filename'] ) );
			}
		}
		$backup_files = $this->enrich_archive_rows_with_local_encryption_meta( $backup_files, $backup_dir );
		$backup_files = $this->enrich_archive_rows_with_notes( $backup_files, 'local' );

		$total_size = 0;
		foreach ( (array) $backup_files as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$filename = isset( $row['filename'] )
				? $this->helper->sanitize_backup_filename_basename( (string) $row['filename'] )
				: '';
			if ( '' === $filename || 0 === strpos( $filename, 'imported_' ) ) {
				continue;
			}

			$total_size += isset( $row['size'] ) ? max( 0, (int) $row['size'] ) : 0;
		}
		$chains = array();
		$has_incrementals = false;
		if ( ! empty( $backup_files ) ) {
			$chains = $this->group_archives_into_chains(
				$backup_files,
				array(
					'backup_dir' => $backup_dir,
					'allow_manifest_probe' => true,
				)
			);
			foreach ( $chains as $chain ) {
				if ( ! empty( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ) {
					$has_incrementals = true;
					break;
				}
			}
		}
		$archive_policy_filter_options = $this->collect_archive_policy_filter_options_from_chains( $chains );
		?>
		<div class="asenha-backup-tab">
			<nav class="asenha-backup-subtabs" aria-label="<?php esc_attr_e( 'Backup subtabs', 'admin-site-enhancements' ); ?>">
				<a class="asenha-backup-subtab-link <?php echo 'create' === $backup_subtab ? 'is-active' : ''; ?>"
					href="<?php echo esc_url( $base_url . '&backup_subtab=create' ); ?>">
					<?php esc_html_e( 'Archives', 'admin-site-enhancements' ); ?>
				</a>
				<span class="asenha-backup-subtab-sep" aria-hidden="true">|</span>
				<a class="asenha-backup-subtab-link <?php echo 'templates' === $backup_subtab ? 'is-active' : ''; ?>"
					href="<?php echo esc_url( $base_url . '&backup_subtab=templates' ); ?>">
					<?php esc_html_e( 'Templates', 'admin-site-enhancements' ); ?>
				</a>
				<span class="asenha-backup-subtab-sep" aria-hidden="true">|</span>
				<a class="asenha-backup-subtab-link <?php echo 'locations' === $backup_subtab ? 'is-active' : ''; ?>"
					href="<?php echo esc_url( $base_url . '&backup_subtab=locations' ); ?>">
					<?php esc_html_e( 'Locations', 'admin-site-enhancements' ); ?>
				</a>
				<span class="asenha-backup-subtab-sep" aria-hidden="true">|</span>
				<a class="asenha-backup-subtab-link <?php echo 'policies' === $backup_subtab ? 'is-active' : ''; ?>"
					href="<?php echo esc_url( $base_url . '&backup_subtab=policies' ); ?>">
					<?php esc_html_e( 'Policies', 'admin-site-enhancements' ); ?>
				</a>
				<?php
				$enabled_policy_count = 0;
				if ( class_exists( 'ASENHA_Site_Backup_Policies' ) ) {
					$policy_store = new ASENHA_Site_Backup_Policies();
					$policies     = $policy_store->get_policies();
					foreach ( (array) $policies as $policy ) {
						if ( is_array( $policy ) && ! empty( $policy['enabled'] ) ) {
							$enabled_policy_count++;
						}
					}
				}

				$policies_subtab_url         = $base_url . '&backup_subtab=policies';
				$enabled_status_tpl_singular = __( '%s backup policy enabled', 'admin-site-enhancements' );
				$enabled_status_tpl_plural   = __( '%s backup policies enabled', 'admin-site-enhancements' );
				$none_enabled_status_text    = __( 'No backup policies enabled.', 'admin-site-enhancements' );
				$create_now_text             = __( 'Create one now', 'admin-site-enhancements' );
				?>
				<div
					id="asenha-backup-policy-status"
					class="asenha-backup-subtabs-status <?php echo $enabled_policy_count > 0 ? 'is-success' : 'is-warning'; ?>"
					data-enabled-singular="<?php echo esc_attr( $enabled_status_tpl_singular ); ?>"
					data-enabled-plural="<?php echo esc_attr( $enabled_status_tpl_plural ); ?>"
					data-none-enabled="<?php echo esc_attr( $none_enabled_status_text ); ?>"
					data-create-label="<?php echo esc_attr( $create_now_text ); ?>"
					data-policies-url="<?php echo esc_url( $policies_subtab_url ); ?>"
					aria-live="polite">
					<?php if ( $enabled_policy_count > 0 ) : ?>
						<span class="dashicons dashicons-yes-alt asenha-backup-subtabs-status-icon" aria-hidden="true"></span>
						<span class="asenha-backup-subtabs-status-text">
							<?php
							echo esc_html(
								sprintf(
									_n(
										'%s backup policy enabled',
										'%s backup policies enabled',
										$enabled_policy_count,
										'admin-site-enhancements'
									),
									number_format_i18n( $enabled_policy_count )
								)
							);
							?>
						</span>
					<?php else : ?>
						<span class="dashicons dashicons-warning asenha-backup-subtabs-status-icon" aria-hidden="true"></span>
						<span class="asenha-backup-subtabs-status-text"><?php echo esc_html( $none_enabled_status_text ); ?></span>
						<a class="asenha-backup-subtabs-status-link" href="<?php echo esc_url( $policies_subtab_url ); ?>">
							<?php echo esc_html( $create_now_text ); ?>
						</a>
					<?php endif; ?>
				</div>
			</nav>

			<?php if ( 'templates' === $backup_subtab ) : ?>
				<div class="asenha-backup-subtab-view asenha-backup-subtab-view-templates">
					<div class="asenha-backup-section asenha-backup-templates">
						<h2><?php esc_html_e( 'Backup Templates', 'admin-site-enhancements' ); ?></h2>
						<p class="description">
							<?php esc_html_e( 'Create and manage backup templates to exclude selected database tables and wp-content folders/files.', 'admin-site-enhancements' ); ?>
						</p>

						<div class="asenha-templates-actions">
							<button type="button" class="button button-primary" id="asenha-create-backup-template">
								<?php esc_html_e( 'Create Template', 'admin-site-enhancements' ); ?>
							</button>
						</div>

						<div class="asenha-templates-list-wrapper" id="asenha-backup-templates-list">
							<!-- Templates list will be populated by JavaScript -->
						</div>
					</div>
				</div>
			<?php elseif ( 'locations' === $backup_subtab ) : ?>
				<?php $this->render_locations_subtab(); ?>
			<?php elseif ( 'policies' === $backup_subtab ) : ?>
				<?php $this->render_policies_subtab(); ?>
			<?php else : ?>
			<!-- Quick Backup Section -->
			<div class="asenha-backup-section asenha-quick-backup">
				<h2><?php esc_html_e( 'Create Backup', 'admin-site-enhancements' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Create a backup of your site. Choose the type of backup you want to create.', 'admin-site-enhancements' ); ?></p>
				
				<div class="asenha-backup-buttons">
					<button type="button" class="button button-primary asenha-start-backup" data-type="full">
						<?php esc_html_e( 'Full Backup', 'admin-site-enhancements' ); ?>
					</button>
					<button type="button" class="button asenha-start-backup" data-type="database">
						<?php esc_html_e( 'Database Only', 'admin-site-enhancements' ); ?>
					</button>
					<button type="button" class="button asenha-start-backup" data-type="files">
						<?php esc_html_e( 'Files Only', 'admin-site-enhancements' ); ?>
					</button>
				</div>

				<div class="asenha-backup-template-picker" id="asenha-backup-template-picker" style="display:none;">
					<div class="asenha-template-picker-dynamic">
						<!-- Template picker (heading + template selector) will be populated by JavaScript -->
					</div>

					<div class="asenha-backup-options">
						<div class="asenha-backup-options-multipart">
							<label for="asenha-multipart-enabled">
								<input type="checkbox" id="asenha-multipart-enabled" value="1" /> 
								<?php esc_html_e( 'Split large backups', 'admin-site-enhancements' ); ?>
							</label>
							<select id="asenha-multipart-part-bytes" disabled>
								<option value="<?php echo esc_attr( 10 * 1024 * 1024 ); ?>"><?php esc_html_e( '10 MB parts', 'admin-site-enhancements' ); ?></option>
								<option value="<?php echo esc_attr( 100 * 1024 * 1024 ); ?>"><?php esc_html_e( '100 MB parts', 'admin-site-enhancements' ); ?></option>
								<option value="<?php echo esc_attr( 256 * 1024 * 1024 ); ?>" selected><?php esc_html_e( '256 MB parts', 'admin-site-enhancements' ); ?></option>
								<option value="<?php echo esc_attr( 512 * 1024 * 1024 ); ?>"><?php esc_html_e( '512 MB parts', 'admin-site-enhancements' ); ?></option>
							</select>
							<p class="description asenha-multipart-description">
								<?php esc_html_e( 'When enabled, backups larger than the selected size will be stored as multiple part files plus a small metadata file.', 'admin-site-enhancements' ); ?>
							</p>
						</div>
						<div class="asenha-backup-options-encryption">
							<label for="asenha-backup-archive-encryption-enabled">
								<input type="checkbox" id="asenha-backup-archive-encryption-enabled" value="1" checked />
								<?php esc_html_e( 'Encrypt backup archive (AES-256)', 'admin-site-enhancements' ); ?>
							</label>
							<div class="asenha-backup-archive-encryption-fields" id="asenha-backup-archive-encryption-fields" style="display:none;">
								<div class="asenha-archive-passphrase-row">
									<label class="screen-reader-text" for="asenha-backup-archive-passphrase">
										<?php esc_html_e( 'Archive passphrase', 'admin-site-enhancements' ); ?>
									</label>
									<input type="password" id="asenha-backup-archive-passphrase" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="<?php esc_attr_e( 'Archive passphrase', 'admin-site-enhancements' ); ?>">

									<label class="screen-reader-text" for="asenha-backup-archive-passphrase-confirm">
										<?php esc_html_e( 'Confirm passphrase', 'admin-site-enhancements' ); ?>
									</label>
									<input type="password" id="asenha-backup-archive-passphrase-confirm" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="<?php esc_attr_e( 'Confirm passphrase', 'admin-site-enhancements' ); ?>">
								</div>
								<p class="description">
									<?php esc_html_e( 'Use this passphrase when restoring or importing this encrypted archive.', 'admin-site-enhancements' ); ?>
								</p>
							</div>
						</div>

						<!-- Advanced Options (ZIP diagnostics for next manual backup) -->
						<div class="asenha-backup-advanced">
							<h4>
								<a href="#" id="asenha-backup-toggle-advanced" class="asenha-backup-toggle-link"><?php esc_html_e( 'Advanced Options', 'admin-site-enhancements' ); ?> <span class="asenha-backup-toggle-arrow" aria-hidden="true">&#9660;</span></a>
							</h4>
							<div id="asenha-backup-advanced-options" class="asenha-backup-advanced-options-inner" style="display:none;">
								<div class="asenha-backup-zip-diagnostic-row">
									<label for="asenha-backup-zip-diagnostic-mode">
										<input type="checkbox" id="asenha-backup-zip-diagnostic-mode" value="1" />
										<?php esc_html_e( 'Enable ZIP diagnostic mode for next backup', 'admin-site-enhancements' ); ?>
									</label>
									<span class="asenha-backup-zip-diagnostic-tooltip-wrap">
										<button
											type="button"
											class="asenha-backup-zip-diagnostic-tooltip-toggle"
											aria-label="<?php esc_attr_e( 'More information about ZIP diagnostic mode', 'admin-site-enhancements' ); ?>"
											aria-describedby="asenha-backup-zip-diagnostic-tooltip-content"
										>
											<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
										</button>
										<span class="asenha-backup-zip-diagnostic-tooltip-content" id="asenha-backup-zip-diagnostic-tooltip-content" role="tooltip">
											<?php esc_html_e( 'Slower. Used to identify files that cause archive finalization failures.', 'admin-site-enhancements' ); ?>
										</span>
									</span>
								</div>
							</div>
						</div>

						<fieldset class="asenha-backup-destination" id="asenha-backup-destination">
							<legend><?php esc_html_e( 'Locations', 'admin-site-enhancements' ); ?></legend>
							<div class="asenha-backup-destination-choices">
								<label for="asenha-backup-destination-local">
									<input type="checkbox" id="asenha-backup-destination-local" value="1" checked>
									<?php esc_html_e( 'Local storage', 'admin-site-enhancements' ); ?>
								</label>
								<label for="asenha-backup-destination-remote">
									<input type="checkbox" id="asenha-backup-destination-remote" value="1">
									<?php esc_html_e( 'Remote locations', 'admin-site-enhancements' ); ?>
								</label>
							</div>

							<div class="asenha-backup-destination-remotes" id="asenha-backup-destination-remotes" style="display:none;">
								<p class="description asenha-backup-destination-remotes-hint">
									<?php esc_html_e( 'Select one or more remote locations to send the backup archive after it is created.', 'admin-site-enhancements' ); ?>
								</p>
								<div class="asenha-backup-destination-remotes-list" id="asenha-backup-destination-remotes-list">
									<!-- Remote destination checkboxes will be populated by JavaScript -->
								</div>
							</div>
						</fieldset>

						<fieldset class="asenha-backup-notes-fieldset" id="asenha-backup-notes-fieldset">
							<legend><?php esc_html_e( 'Notes', 'admin-site-enhancements' ); ?></legend>
							<?php if ( user_can_richedit() ) : ?>
								<div class="asenha-backup-notes-editor asenha-archive-note-editor-pending">
									<textarea id="asenha-backup-note" class="asenha-archive-note-textarea" rows="4"></textarea>
								</div>
							<?php else : ?>
								<textarea id="asenha-backup-note" class="asenha-archive-note-textarea large-text" rows="4"></textarea>
							<?php endif; ?>
						</fieldset>
					</div>

					<div class="asenha-template-picker-actions">
						<!-- Template picker actions (Backup Now + Cancel) will be populated by JavaScript -->
					</div>
				</div>

				<!-- Progress Section -->
				<div class="asenha-backup-progress" style="display: none;">
					<div class="asenha-progress-wrapper">
						<!-- Circular Progress Indicator with Time -->
						<div class="asenha-progress-indicator">
							<div class="asenha-circular-progress">
								<svg viewBox="0 0 36 36">
									<path class="asenha-circle-bg" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
									<path class="asenha-circle-progress" stroke-dasharray="0, 100" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
								</svg>
								<span class="asenha-progress-percent">0%</span>
							</div>
							<div class="asenha-progress-time">
								<div class="asenha-time-elapsed">
									<span class="asenha-time-label"><?php esc_html_e( 'Elapsed:', 'admin-site-enhancements' ); ?></span>
									<span class="asenha-time-value">0s</span>
								</div>
								<div class="asenha-time-remaining">
									<span class="asenha-time-label"><?php esc_html_e( 'Remaining:', 'admin-site-enhancements' ); ?></span>
									<span class="asenha-time-value">--</span>
								</div>
							</div>
						</div>
						<!-- Checklist -->
						<div class="asenha-progress-checklist">
							<!-- Checkpoints will be populated by JavaScript based on backup type -->
						</div>
					</div>
					<button type="button" class="button asenha-cancel-backup" style="display: none;">
						<?php esc_html_e( 'Cancel', 'admin-site-enhancements' ); ?>
					</button>
				</div>
			</div>

			<!-- Backup Archives Section -->
			<div class="asenha-backup-section asenha-backup-history" data-archives-total-bytes="<?php echo esc_attr( (string) (int) $total_size ); ?>">
				<div class="asenha-backup-archives-header">
					<h2>
						<?php esc_html_e( 'Backup Archives', 'admin-site-enhancements' ); ?>
						<span class="asenha-total-size" id="asenha-backup-archives-grand-total"><?php echo esc_html( $this->helper->format_bytes( $total_size ) ); ?></span>
					</h2>
					<div class="asenha-backup-archives-actions">
						<?php if ( ! empty( $backup_files ) ) : ?>
							<?php $this->render_archive_policy_filter_markup( $archive_policy_filter_options, 'asenha-backup-archives-policy-filter' ); ?>
							<button type="button"
								class="button button-secondary asenha-toggle-all-locations"
								data-expand-label="<?php echo esc_attr__( 'Expand Locations', 'admin-site-enhancements' ); ?>"
								data-collapse-label="<?php echo esc_attr__( 'Collapse Locations', 'admin-site-enhancements' ); ?>">
								<?php esc_html_e( 'Expand Locations', 'admin-site-enhancements' ); ?>
							</button>
						<?php endif; ?>
						<?php if ( $has_incrementals ) : ?>
							<button type="button"
								class="button button-secondary asenha-toggle-all-incrementals"
								data-expand-label="<?php echo esc_attr__( 'Expand Incrementals', 'admin-site-enhancements' ); ?>"
								data-collapse-label="<?php echo esc_attr__( 'Collapse Incrementals', 'admin-site-enhancements' ); ?>">
								<?php esc_html_e( 'Expand Incrementals', 'admin-site-enhancements' ); ?>
							</button>
						<?php endif; ?>
						<?php if ( ! empty( $backup_files ) ) : ?>
							<button type="button"
								class="button button-secondary asenha-toggle-all-notes"
								data-expand-label="<?php echo esc_attr__( 'Expand Notes', 'admin-site-enhancements' ); ?>"
								data-collapse-label="<?php echo esc_attr__( 'Collapse Notes', 'admin-site-enhancements' ); ?>">
								<?php esc_html_e( 'Expand Notes', 'admin-site-enhancements' ); ?>
							</button>
						<?php endif; ?>
					</div>
				</div>

				<div class="asenha-backup-list-wrapper">
					<?php if ( empty( $backup_files ) ) : ?>
						<p class="asenha-no-backups"><?php esc_html_e( 'No backups found.', 'admin-site-enhancements' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped asenha-backup-list">
							<thead>
								<tr>
									<th class="column-type"><?php esc_html_e( 'Type', 'admin-site-enhancements' ); ?></th>
									<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
									<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
									<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
									<th class="column-locations"><?php esc_html_e( 'Locations', 'admin-site-enhancements' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								$locations_store = class_exists( 'ASENHA_Site_Backup_Locations' ) ? new ASENHA_Site_Backup_Locations() : null;
								$locations_safe  = ( $locations_store instanceof ASENHA_Site_Backup_Locations ) ? $locations_store->get_locations_safe() : array();
								$remote_locations_safe = ( isset( $locations_safe['remotes'] ) && is_array( $locations_safe['remotes'] ) ) ? $locations_safe['remotes'] : array();
								$remote_by_id = array();
								foreach ( $remote_locations_safe as $r ) {
									if ( ! is_array( $r ) || empty( $r['id'] ) ) {
										continue;
									}
									$rid = sanitize_text_field( (string) $r['id'] );
									if ( '' !== $rid ) {
										$remote_by_id[ $rid ] = $r;
									}
								}
								$chain_index = 0;
								?>
								<?php foreach ( $chains as $chain ) : ?>
									<?php
									$file         = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
									$incrementals = isset( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ? $chain['incrementals'] : array();
									$base_role    = isset( $chain['base_role'] ) ? (string) $chain['base_role'] : 'baseline';
									$stripe_class = ( 0 === ( $chain_index % 2 ) ) ? 'asenha-chain-stripe-odd' : 'asenha-chain-stripe-even';

									if ( empty( $file ) || empty( $file['filename'] ) ) {
										continue;
									}

									$backup_public_url = $this->helper->get_backup_artifact_public_url( (string) $file['filename'] );
									$backup_copy_url = $backup_public_url;
									$backup_copy_chain_entries = array();
									if ( 'baseline' === $base_role && ! empty( $incrementals ) ) {
										$local_incrementals = array();
										foreach ( $incrementals as $popup_incremental ) {
											if ( ! is_array( $popup_incremental ) || empty( $popup_incremental['filename'] ) ) {
												continue;
											}
											$popup_incremental_locations = isset( $popup_incremental['locations'] ) && is_array( $popup_incremental['locations'] ) ? $popup_incremental['locations'] : array( 'local' => true );
											if ( empty( $popup_incremental_locations['local'] ) ) {
												continue;
											}
											$local_incrementals[] = $popup_incremental;
										}
										$backup_copy_chain_entries = $this->build_progressive_chain_copy_url_entries( $backup_public_url, $file, $local_incrementals );
									}
									$base_policy_id = isset( $file['policy_id'] ) ? sanitize_text_field( (string) $file['policy_id'] ) : '';
									$base_has_note  = $this->archive_row_has_note( $file ) ? '1' : '0';
									?>
									<tr class="asenha-chain-base-row <?php echo esc_attr( $stripe_class ); ?>" data-filename="<?php echo esc_attr( $file['filename'] ); ?>" data-size-bytes="<?php echo esc_attr( (string) max( 0, (int) $file['size'] ) ); ?>" data-policy-id="<?php echo esc_attr( $base_policy_id ); ?>" data-has-note="<?php echo esc_attr( $base_has_note ); ?>">
										<td class="column-type">
											<?php if ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) ) : ?>
												<div class="asenha-type-main"><?php esc_html_e( 'Incremental', 'admin-site-enhancements' ); ?></div>
											<?php else : ?>
												<div class="asenha-type-main"><?php echo esc_html( isset( $file['type_label'] ) ? (string) $file['type_label'] : '' ); ?></div>
											<?php endif; ?>
										</td>
										<td class="column-filename">
											<?php
											$this->render_archive_filename_column_content(
												$file,
												array(
													'broken_reason' => ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) && ! empty( $chain['broken_reason'] ) ) ? (string) $chain['broken_reason'] : '',
													'note_context'  => 'local',
													'show_notes'    => ( 'baseline' === $base_role ),
												)
											);
											?>
										</td>
										<td class="column-size"><?php echo esc_html( $file['size_human'] ); ?></td>
										<td class="column-date"><?php echo esc_html( $file['modified_human'] ); ?></td>
										<td class="column-locations">
											<?php
											$file_locations = isset( $file['locations'] ) && is_array( $file['locations'] ) ? $file['locations'] : array( 'local' => true );
											$location_type_labels = $this->get_location_type_labels_for_display( $file_locations, $remote_by_id );
											$locations_summary    = ! empty( $location_type_labels ) ? implode( ', ', $location_type_labels ) : '-';
											$artifact_names = isset( $file['artifacts'] ) && is_array( $file['artifacts'] ) ? $file['artifacts'] : array();
											if ( empty( $artifact_names ) ) {
												$artifact_names = array( $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] ) );
												if ( ! empty( $file['is_multipart'] ) && ! empty( $file['multipart_parts'] ) && is_array( $file['multipart_parts'] ) ) {
													foreach ( $file['multipart_parts'] as $p ) {
														if ( ! is_array( $p ) || empty( $p['name'] ) ) {
															continue;
														}
														$pn = $this->helper->sanitize_backup_filename_basename( (string) $p['name'] );
														if ( '' !== $pn ) {
															$artifact_names[] = $pn;
														}
													}
												}
											}
											$artifact_names = array_values(
												array_unique(
													array_filter(
														array_map(
															array( $this->helper, 'sanitize_backup_filename_basename' ),
															(array) $artifact_names
														)
													)
												)
											);
											?>

											<details class="asenha-backup-locations-toggle">
												<summary class="asenha-backup-locations-summary">
													<span class="asenha-backup-locations-summary-text"><?php echo esc_html( $locations_summary ); ?></span>
												</summary>
												<div class="asenha-backup-locations-detail">
													<div class="asenha-backup-locations">
												<?php if ( ! empty( $file_locations['local'] ) ) : ?>
													<div class="asenha-backup-location" data-location-id="local">
														<span class="asenha-backup-location-label">
															<?php esc_html_e( 'Local', 'admin-site-enhancements' ); ?>
														</span>
														<span class="asenha-backup-location-actions">
															<?php if ( ! empty( $file['is_multipart'] ) ) : ?>
																<details class="asenha-multipart-download">
																	<summary class="button button-small">
																		<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																	</summary>
																	<ul class="asenha-multipart-parts-list">
																		<li class="asenha-multipart-download-meta">
																			<a href="<?php echo esc_url( $this->helper->get_local_backup_download_meta_url( (string) $file['filename'] ) ); ?>" download>
																				<?php esc_html_e( 'Metadata file', 'admin-site-enhancements' ); ?>
																			</a>
																		</li>
																		<?php if ( ! empty( $file['multipart_parts'] ) && is_array( $file['multipart_parts'] ) ) : ?>
																			<?php foreach ( $file['multipart_parts'] as $part ) : ?>
																				<?php
																				if ( ! is_array( $part ) ) {
																					continue;
																				}
																				$part_index = isset( $part['index'] ) ? (int) $part['index'] : 0;
																				if ( $part_index <= 0 ) {
																					continue;
																				}
																				$part_size = isset( $part['size'] ) ? (int) $part['size'] : 0;
																				$part_name = isset( $part['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $part['name'] ) : '';
																				?>
																				<li>
																					<a href="<?php echo esc_url( $this->helper->get_local_backup_download_part_url( (string) $file['filename'], $part_index, $part_name ) ); ?>"<?php echo '' !== $part_name ? ' download="' . esc_attr( $part_name ) . '"' : ''; ?>>
																						<?php
																						printf(
																							/* translators: %s: part number (e.g. 001) */
																							esc_html__( 'part%s', 'admin-site-enhancements' ),
																							esc_html( str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) )
																						);
																						?>
																					</a>
																					<?php if ( $part_size > 0 ) : ?>
																						<span class="asenha-multipart-part-size">
																							<?php echo esc_html( $this->helper->format_bytes( $part_size ) ); ?>
																						</span>
																					<?php endif; ?>
																				</li>
																			<?php endforeach; ?>
																		<?php endif; ?>
																	</ul>
																</details>
															<?php else : ?>
																<a href="<?php echo esc_url( $this->helper->get_local_backup_download_url( (string) $file['filename'] ) ); ?>" class="button button-small" download="<?php echo esc_attr( (string) $file['filename'] ); ?>">
																	<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																</a>
															<?php endif; ?>
															<?php if ( count( $backup_copy_chain_entries ) > 1 ) : ?>
																<?php $this->render_copy_url_chain_action_popup( $backup_copy_chain_entries ); ?>
															<?php else : ?>
																<button type="button" class="button button-small asenha-copy-backup-url" data-url="<?php echo esc_url( $backup_copy_url ); ?>">
																	<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
																</button>
															<?php endif; ?>
															<button type="button" class="button button-small asenha-delete-backup" data-filename="<?php echo esc_attr( $file['filename'] ); ?>">
																<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
															</button>
														</span>
													</div>
												<?php endif; ?>

												<?php foreach ( array_keys( $file_locations ) as $location_id ) : ?>
													<?php
													$location_id = sanitize_text_field( (string) $location_id );
													if ( '' === $location_id || 'local' === $location_id ) {
														continue;
													}

													$remote_label = __( 'Remote location', 'admin-site-enhancements' );
													$remote_type  = 'sftp';
													if ( isset( $remote_by_id[ $location_id ] ) && is_array( $remote_by_id[ $location_id ] ) ) {
														$r = $remote_by_id[ $location_id ];
														$remote_type = isset( $r['type'] ) ? sanitize_text_field( (string) $r['type'] ) : 'sftp';

														$rtype  = $this->get_archive_location_type_label( $remote_type );
														$rtitle = isset( $r['title'] ) ? sanitize_text_field( (string) $r['title'] ) : '';
														if ( '' === $rtitle ) {
															$rtitle = __( 'Untitled', 'admin-site-enhancements' );
														}

														$remote_label = '<span>' . esc_html( $rtype ) . '</span> - ' . esc_html( $rtitle );
													}

													$copy_url = '';
													$copy_url_title = '';
													$copy_url_chain_entries = array();
													if ( $locations_store instanceof ASENHA_Site_Backup_Locations ) {
														if ( 'wp_site' === $remote_type ) {
															$remote_full = $locations_store->get_remote_location( $location_id );
															$cfg = ( is_array( $remote_full ) && isset( $remote_full['config'] ) && is_array( $remote_full['config'] ) ) ? $remote_full['config'] : array();
															$base = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';
															$base = untrailingslashit( $base );
															if ( '' !== $base ) {
																$copy_url = $base . '/' . rawurlencode( (string) $file['filename'] );
																if ( 'baseline' === $base_role && ! empty( $incrementals ) ) {
																	$location_incrementals = array();
																	foreach ( $incrementals as $popup_incremental ) {
																		if ( ! is_array( $popup_incremental ) || empty( $popup_incremental['filename'] ) ) {
																			continue;
																		}
																		$popup_incremental_locations = isset( $popup_incremental['locations'] ) && is_array( $popup_incremental['locations'] ) ? $popup_incremental['locations'] : array();
																		if ( empty( $popup_incremental_locations[ $location_id ] ) ) {
																			continue;
																		}
																		$location_incrementals[] = $popup_incremental;
																	}
																	$copy_url_chain_entries = $this->build_progressive_chain_copy_url_entries( $copy_url, $file, $location_incrementals );
																}
															}
														} else {
															$safe = $locations_store->get_sftp_settings_safe( $location_id );
															if ( ! is_wp_error( $safe ) ) {
																$password = $locations_store->get_sftp_password_plaintext( $location_id );
																if ( '' !== $password ) {
																	$payload = array(
																		'v'         => 1,
																		'type'      => 'sftp',
																		'host'      => isset( $safe['host'] ) ? (string) $safe['host'] : '',
																		'port'      => isset( $safe['port'] ) ? (int) $safe['port'] : 22,
																		'username'  => isset( $safe['username'] ) ? (string) $safe['username'] : '',
																		'password'  => $password,
																		'path'      => isset( $safe['path'] ) ? (string) $safe['path'] : '/',
																		'filename'  => (string) $file['filename'],
																		'artifacts' => $artifact_names,
																	);
																	$json = wp_json_encode( $payload );
																	$b64  = rtrim( strtr( base64_encode( (string) $json ), '+/', '-_' ), '=' );
																	$copy_url = 'asenha-sftp://' . $b64;
																	$copy_url_title = __( 'Warning: the copied value contains SFTP credentials (including password). Treat it like a secret.', 'admin-site-enhancements' );
																}
															}
														}
													}
													?>

													<div class="asenha-backup-location" data-location-id="<?php echo esc_attr( $location_id ); ?>">
														<span class="asenha-backup-location-label">
															<?php echo wp_kses_post( $remote_label ); ?>
														</span>
														<span class="asenha-backup-location-actions">
															<?php if ( ! empty( $file['is_multipart'] ) && count( $artifact_names ) > 1 ) : ?>
																<details class="asenha-multipart-download">
																	<summary class="button button-small">
																		<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																	</summary>
																	<ul class="asenha-multipart-parts-list">
																		<li class="asenha-multipart-download-meta">
																			<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asenha_download_backup_from_location&location_id=' . rawurlencode( $location_id ) . '&artifact=' . rawurlencode( $file['filename'] ) ), 'asenha_site_backup_nonce', 'nonce' ) ); ?>">
																				<?php esc_html_e( 'Metadata file', 'admin-site-enhancements' ); ?>
																			</a>
																		</li>
																		<?php
																		$remote_parts = array();
																		if ( ! empty( $file['multipart_parts'] ) && is_array( $file['multipart_parts'] ) ) {
																			$remote_parts = $file['multipart_parts'];
																		} else {
																			// Fallback: build from artifacts (names only, no sizes).
																			foreach ( $artifact_names as $artifact ) {
																				$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
																				if ( '' === $artifact || $artifact === $file['filename'] ) {
																					continue;
																				}
																				if ( ! preg_match( '/\\.part(\\d+)$/', $artifact, $m ) ) {
																					continue;
																				}
																				$remote_parts[] = array(
																					'index' => (int) $m[1],
																					'name'  => $artifact,
																					'size'  => 0,
																				);
																			}
																		}

																		// Ensure stable ordering.
																		usort( $remote_parts, function( $a, $b ) {
																			$ai = is_array( $a ) && isset( $a['index'] ) ? (int) $a['index'] : 0;
																			$bi = is_array( $b ) && isset( $b['index'] ) ? (int) $b['index'] : 0;
																			return $ai - $bi;
																		} );
																		?>

																		<?php foreach ( (array) $remote_parts as $part ) : ?>
																			<?php
																			if ( ! is_array( $part ) ) {
																				continue;
																			}
																			$part_index = isset( $part['index'] ) ? (int) $part['index'] : 0;
																			$part_name  = isset( $part['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $part['name'] ) : '';
																			$part_size  = isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
																			if ( $part_index <= 0 || '' === $part_name ) {
																				continue;
																			}
																			?>
																			<li>
																				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asenha_download_backup_from_location&location_id=' . rawurlencode( $location_id ) . '&artifact=' . rawurlencode( $part_name ) ), 'asenha_site_backup_nonce', 'nonce' ) ); ?>">
																					<?php
																					printf(
																						/* translators: %s: part number (e.g. 001) */
																						esc_html__( 'part%s', 'admin-site-enhancements' ),
																						esc_html( str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) )
																					);
																					?>
																				</a>
																				<?php if ( $part_size > 0 ) : ?>
																					<span class="asenha-multipart-part-size">
																						<?php echo esc_html( $this->helper->format_bytes( $part_size ) ); ?>
																					</span>
																				<?php endif; ?>
																			</li>
																		<?php endforeach; ?>
																	</ul>
																</details>
															<?php else : ?>
																<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asenha_download_backup_from_location&location_id=' . rawurlencode( $location_id ) . '&artifact=' . rawurlencode( $file['filename'] ) ), 'asenha_site_backup_nonce', 'nonce' ) ); ?>" class="button button-small">
																	<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																</a>
															<?php endif; ?>
															<?php if ( count( $copy_url_chain_entries ) > 1 ) : ?>
																<?php $this->render_copy_url_chain_action_popup( $copy_url_chain_entries ); ?>
															<?php elseif ( '' !== $copy_url ) : ?>
																<button type="button" class="button button-small asenha-copy-backup-url"
																	data-url="<?php echo esc_attr( $copy_url ); ?>"
																	<?php if ( '' !== $copy_url_title ) : ?>
																		title="<?php echo esc_attr( $copy_url_title ); ?>"
																	<?php endif; ?>
																>
																	<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
																</button>
															<?php endif; ?>
															<button type="button" class="button button-small asenha-delete-backup" data-filename="<?php echo esc_attr( $file['filename'] ); ?>" data-location-id="<?php echo esc_attr( $location_id ); ?>">
																<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
															</button>
														</span>
													</div>
												<?php endforeach; ?>
													</div>
												</div>
											</details>
										</td>
									</tr>
									<?php if ( ! empty( $incrementals ) ) : ?>
										<?php $incrementals_summary = $this->get_incrementals_summary_label( $incrementals, 'local' ); ?>
										<tr class="asenha-chain-incrementals-row asenha-chain-incrementals-row-backup <?php echo esc_attr( $stripe_class ); ?>">
											<td colspan="5">
												<div class="asenha-chain-incrementals-grid asenha-chain-incrementals-grid-backup">
													<div class="asenha-chain-incrementals-spacer" aria-hidden="true"></div>
													<details class="asenha-chain-incrementals">
														<summary><?php echo esc_html( $incrementals_summary ); ?></summary>
														<div class="asenha-chain-incrementals-body">
															<table class="widefat fixed asenha-chain-incrementals-table asenha-chain-incrementals-table-archives">
																<colgroup>
																	<col class="asenha-inc-col-filename" />
																	<col class="asenha-inc-col-size" />
																	<col class="asenha-inc-col-date" />
																	<col class="asenha-inc-col-locations" />
																</colgroup>
																<thead class="screen-reader-text">
																	<tr>
																		<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
																		<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
																		<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
																		<th class="column-locations"><?php esc_html_e( 'Locations', 'admin-site-enhancements' ); ?></th>
																	</tr>
																</thead>
																<tbody>
																	<?php foreach ( $incrementals as $inc ) : ?>
																		<?php
																		if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
																			continue;
																		}
																		$inc_backup_public_url = $this->helper->get_backup_artifact_public_url( (string) $inc['filename'] );
																		$inc_row_summary_meta  = $this->get_incremental_row_summary_meta( $inc, 'local' );
																		?>
																		<tr data-filename="<?php echo esc_attr( $inc['filename'] ); ?>" data-size-bytes="<?php echo esc_attr( (string) $inc_row_summary_meta['size_bytes'] ); ?>" data-modified-ts="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_ts'] ); ?>" data-modified-human="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_human'] ); ?>" data-locations="<?php echo esc_attr( implode( ',', (array) $inc_row_summary_meta['locations'] ) ); ?>">
																			<td class="column-filename">
																				<?php
																				$this->render_archive_filename_column_content(
																					$inc,
																					array(
																						'note_context' => 'local',
																						'show_notes'   => false,
																					)
																				);
																				?>
																			</td>
																			<td class="column-size"><?php echo esc_html( isset( $inc['size_human'] ) ? (string) $inc['size_human'] : '' ); ?></td>
																			<td class="column-date"><?php echo esc_html( isset( $inc['modified_human'] ) ? (string) $inc['modified_human'] : '' ); ?></td>
																			<td class="column-locations">
																				<?php
																				$file_locations = isset( $inc['locations'] ) && is_array( $inc['locations'] ) ? $inc['locations'] : array( 'local' => true );
																				$location_type_labels = $this->get_location_type_labels_for_display( $file_locations, $remote_by_id );
																				$locations_summary    = ! empty( $location_type_labels ) ? implode( ', ', $location_type_labels ) : '-';
																				$artifact_names = isset( $inc['artifacts'] ) && is_array( $inc['artifacts'] ) ? $inc['artifacts'] : array();
																				if ( empty( $artifact_names ) ) {
																					$artifact_names = array( $this->helper->sanitize_backup_filename_basename( (string) $inc['filename'] ) );
																					if ( ! empty( $inc['is_multipart'] ) && ! empty( $inc['multipart_parts'] ) && is_array( $inc['multipart_parts'] ) ) {
																						foreach ( $inc['multipart_parts'] as $p ) {
																							if ( ! is_array( $p ) || empty( $p['name'] ) ) {
																								continue;
																							}
																							$pn = $this->helper->sanitize_backup_filename_basename( (string) $p['name'] );
																							if ( '' !== $pn ) {
																								$artifact_names[] = $pn;
																							}
																						}
																					}
																				}
																				$artifact_names = array_values(
																					array_unique(
																						array_filter(
																							array_map(
																								array( $this->helper, 'sanitize_backup_filename_basename' ),
																								(array) $artifact_names
																							)
																						)
																					)
																				);
																				?>

																				<details class="asenha-backup-locations-toggle">
																					<summary class="asenha-backup-locations-summary">
																						<span class="asenha-backup-locations-summary-text"><?php echo esc_html( $locations_summary ); ?></span>
																					</summary>
																					<div class="asenha-backup-locations-detail">
																						<div class="asenha-backup-locations">
																					<?php if ( ! empty( $file_locations['local'] ) ) : ?>
																						<div class="asenha-backup-location" data-location-id="local">
																							<span class="asenha-backup-location-label">
																								<?php esc_html_e( 'Local', 'admin-site-enhancements' ); ?>
																							</span>
																							<span class="asenha-backup-location-actions">
																								<?php if ( ! empty( $inc['is_multipart'] ) ) : ?>
																									<details class="asenha-multipart-download">
																										<summary class="button button-small">
																											<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																										</summary>
																										<ul class="asenha-multipart-parts-list">
																											<li class="asenha-multipart-download-meta">
																												<a href="<?php echo esc_url( $this->helper->get_local_backup_download_meta_url( (string) $inc['filename'] ) ); ?>" download>
																													<?php esc_html_e( 'Metadata file', 'admin-site-enhancements' ); ?>
																												</a>
																											</li>
																											<?php if ( ! empty( $inc['multipart_parts'] ) && is_array( $inc['multipart_parts'] ) ) : ?>
																												<?php foreach ( $inc['multipart_parts'] as $part ) : ?>
																													<?php
																													if ( ! is_array( $part ) ) {
																														continue;
																													}
																													$part_index = isset( $part['index'] ) ? (int) $part['index'] : 0;
																													if ( $part_index <= 0 ) {
																														continue;
																													}
																													$part_size = isset( $part['size'] ) ? (int) $part['size'] : 0;
																													$part_name = isset( $part['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $part['name'] ) : '';
																													?>
																													<li>
																														<a href="<?php echo esc_url( $this->helper->get_local_backup_download_part_url( (string) $inc['filename'], $part_index, $part_name ) ); ?>"<?php echo '' !== $part_name ? ' download="' . esc_attr( $part_name ) . '"' : ''; ?>>
																															<?php
																															printf(
																																/* translators: %s: part number (e.g. 001) */
																																esc_html__( 'part%s', 'admin-site-enhancements' ),
																																esc_html( str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) )
																															);
																															?>
																														</a>
																														<?php if ( $part_size > 0 ) : ?>
																															<span class="asenha-multipart-part-size">
																																<?php echo esc_html( $this->helper->format_bytes( $part_size ) ); ?>
																															</span>
																														<?php endif; ?>
																													</li>
																												<?php endforeach; ?>
																											<?php endif; ?>
																										</ul>
																									</details>
																								<?php else : ?>
																									<a href="<?php echo esc_url( $this->helper->get_local_backup_download_url( (string) $inc['filename'] ) ); ?>" class="button button-small" download="<?php echo esc_attr( (string) $inc['filename'] ); ?>">
																										<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																									</a>
																								<?php endif; ?>
																								<button type="button" class="button button-small asenha-copy-backup-url" data-url="<?php echo esc_url( $inc_backup_public_url ); ?>">
																									<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
																								</button>
																								<button type="button" class="button button-small asenha-delete-backup" data-filename="<?php echo esc_attr( $inc['filename'] ); ?>">
																									<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
																								</button>
																							</span>
																						</div>
																					<?php endif; ?>

																					<?php foreach ( array_keys( $file_locations ) as $location_id ) : ?>
																						<?php
																						$location_id = sanitize_text_field( (string) $location_id );
																						if ( '' === $location_id || 'local' === $location_id ) {
																							continue;
																						}

																						$remote_label = __( 'Remote location', 'admin-site-enhancements' );
																						$remote_type  = 'sftp';
																						if ( isset( $remote_by_id[ $location_id ] ) && is_array( $remote_by_id[ $location_id ] ) ) {
																							$r          = $remote_by_id[ $location_id ];
																							$remote_type = isset( $r['type'] ) ? sanitize_text_field( (string) $r['type'] ) : 'sftp';

																							$rtype  = $this->get_archive_location_type_label( $remote_type );
																							$rtitle = isset( $r['title'] ) ? sanitize_text_field( (string) $r['title'] ) : '';
																							if ( '' === $rtitle ) {
																								$rtitle = __( 'Untitled', 'admin-site-enhancements' );
																							}

																							$remote_label = '<span>' . esc_html( $rtype ) . '</span> - ' . esc_html( $rtitle );
																						}

																						$copy_url = '';
																						$copy_url_title = '';
																						if ( $locations_store instanceof ASENHA_Site_Backup_Locations ) {
																							if ( 'wp_site' === $remote_type ) {
																								$remote_full = $locations_store->get_remote_location( $location_id );
																								$cfg = ( is_array( $remote_full ) && isset( $remote_full['config'] ) && is_array( $remote_full['config'] ) ) ? $remote_full['config'] : array();
																								$base = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';
																								$base = untrailingslashit( $base );
																								if ( '' !== $base ) {
																									$copy_url = $base . '/' . rawurlencode( (string) $inc['filename'] );
																								}
																							} else {
																								$safe = $locations_store->get_sftp_settings_safe( $location_id );
																								if ( ! is_wp_error( $safe ) ) {
																									$password = $locations_store->get_sftp_password_plaintext( $location_id );
																									if ( '' !== $password ) {
																										$payload = array(
																											'v'         => 1,
																											'type'      => 'sftp',
																											'host'      => isset( $safe['host'] ) ? (string) $safe['host'] : '',
																											'port'      => isset( $safe['port'] ) ? (int) $safe['port'] : 22,
																											'username'  => isset( $safe['username'] ) ? (string) $safe['username'] : '',
																											'password'  => $password,
																											'path'      => isset( $safe['path'] ) ? (string) $safe['path'] : '/',
																											'filename'  => (string) $inc['filename'],
																											'artifacts' => $artifact_names,
																										);
																										$json = wp_json_encode( $payload );
																										$b64  = rtrim( strtr( base64_encode( (string) $json ), '+/', '-_' ), '=' );
																										$copy_url = 'asenha-sftp://' . $b64;
																										$copy_url_title = __( 'Warning: the copied value contains SFTP credentials (including password). Treat it like a secret.', 'admin-site-enhancements' );
																									}
																								}
																							}
																						}
																						?>

																						<div class="asenha-backup-location" data-location-id="<?php echo esc_attr( $location_id ); ?>">
																							<span class="asenha-backup-location-label">
																								<?php echo wp_kses_post( $remote_label ); ?>
																							</span>
																							<span class="asenha-backup-location-actions">
																								<?php if ( ! empty( $inc['is_multipart'] ) && count( $artifact_names ) > 1 ) : ?>
																									<details class="asenha-multipart-download">
																										<summary class="button button-small">
																											<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																										</summary>
																										<ul class="asenha-multipart-parts-list">
																											<li class="asenha-multipart-download-meta">
																												<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asenha_download_backup_from_location&location_id=' . rawurlencode( $location_id ) . '&artifact=' . rawurlencode( $inc['filename'] ) ), 'asenha_site_backup_nonce', 'nonce' ) ); ?>">
																													<?php esc_html_e( 'Metadata file', 'admin-site-enhancements' ); ?>
																												</a>
																											</li>
																											<?php
																											$remote_parts = array();
																											if ( ! empty( $inc['multipart_parts'] ) && is_array( $inc['multipart_parts'] ) ) {
																												$remote_parts = $inc['multipart_parts'];
																											} else {
																												// Fallback: build from artifacts (names only, no sizes).
																												foreach ( $artifact_names as $artifact ) {
																													$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
																													if ( '' === $artifact || $artifact === $inc['filename'] ) {
																														continue;
																													}
																													if ( ! preg_match( '/\\.part(\\d+)$/', $artifact, $m ) ) {
																														continue;
																													}
																													$remote_parts[] = array(
																														'index' => (int) $m[1],
																														'name'  => $artifact,
																														'size'  => 0,
																													);
																												}
																											}

																											// Ensure stable ordering.
																											usort( $remote_parts, function( $a, $b ) {
																												$ai = is_array( $a ) && isset( $a['index'] ) ? (int) $a['index'] : 0;
																												$bi = is_array( $b ) && isset( $b['index'] ) ? (int) $b['index'] : 0;
																												return $ai - $bi;
																											} );
																											?>

																											<?php foreach ( (array) $remote_parts as $part ) : ?>
																												<?php
																												if ( ! is_array( $part ) ) {
																													continue;
																												}
																												$part_index = isset( $part['index'] ) ? (int) $part['index'] : 0;
																												$part_name  = isset( $part['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $part['name'] ) : '';
																												$part_size  = isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
																												if ( $part_index <= 0 || '' === $part_name ) {
																													continue;
																												}
																												?>
																												<li>
																													<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asenha_download_backup_from_location&location_id=' . rawurlencode( $location_id ) . '&artifact=' . rawurlencode( $part_name ) ), 'asenha_site_backup_nonce', 'nonce' ) ); ?>">
																														<?php
																														printf(
																															/* translators: %s: part number (e.g. 001) */
																															esc_html__( 'part%s', 'admin-site-enhancements' ),
																															esc_html( str_pad( (string) $part_index, 3, '0', STR_PAD_LEFT ) )
																														);
																														?>
																													</a>
																													<?php if ( $part_size > 0 ) : ?>
																														<span class="asenha-multipart-part-size">
																															<?php echo esc_html( $this->helper->format_bytes( $part_size ) ); ?>
																														</span>
																													<?php endif; ?>
																												</li>
																											<?php endforeach; ?>
																										</ul>
																									</details>
																								<?php else : ?>
																									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=asenha_download_backup_from_location&location_id=' . rawurlencode( $location_id ) . '&artifact=' . rawurlencode( $inc['filename'] ) ), 'asenha_site_backup_nonce', 'nonce' ) ); ?>" class="button button-small">
																										<?php esc_html_e( 'Download', 'admin-site-enhancements' ); ?>
																									</a>
																								<?php endif; ?>
																								<?php if ( '' !== $copy_url ) : ?>
																									<button type="button" class="button button-small asenha-copy-backup-url"
																										data-url="<?php echo esc_attr( $copy_url ); ?>"
																										<?php if ( '' !== $copy_url_title ) : ?>
																											title="<?php echo esc_attr( $copy_url_title ); ?>"
																										<?php endif; ?>
																									>
																										<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
																									</button>
																								<?php endif; ?>
																								<button type="button" class="button button-small asenha-delete-backup" data-filename="<?php echo esc_attr( $inc['filename'] ); ?>" data-location-id="<?php echo esc_attr( $location_id ); ?>">
																									<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
																								</button>
																							</span>
																						</div>
																					<?php endforeach; ?>
																						</div>
																					</div>
																				</details>
																			</td>
																		</tr>
																	<?php endforeach; ?>
																</tbody>
															</table>
														</div>
													</details>
												</div>
											</td>
										</tr>
									<?php endif; ?>
									<?php $chain_index++; ?>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render Backup ▸ Locations subtab.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function render_locations_subtab() {
		$backup_dir      = (string) $this->helper->get_backup_directory();
		$is_writable     = (bool) $this->helper->is_backup_directory_writable();
		$backup_dir_norm = wp_normalize_path( untrailingslashit( $backup_dir ) );
		$backup_dir_out  = $backup_dir_norm;

		// Display paths relative to ABSPATH (avoid exposing server filesystem paths).
		$abspath_norm = wp_normalize_path( trailingslashit( ABSPATH ) );
		if ( 0 === strpos( $backup_dir_norm, $abspath_norm ) ) {
			$backup_dir_out = '/' . ltrim( substr( $backup_dir_norm, strlen( $abspath_norm ) ), '/' );
		}

		$local_enabled = true;
		if ( class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			$locations = new ASENHA_Site_Backup_Locations();
			$safe      = $locations->get_locations_safe();
			if ( is_array( $safe ) && isset( $safe['local']['enabled'] ) ) {
				$local_enabled = (bool) $safe['local']['enabled'];
			}
		}
		?>
		<div class="asenha-backup-subtab-view asenha-backup-subtab-view-locations">
			<div class="asenha-backup-section asenha-backup-locations">
				<h2><?php esc_html_e( 'Backup Locations', 'admin-site-enhancements' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Configure where backup archives should be stored.', 'admin-site-enhancements' ); ?>
				</p>

				<?php $this->render_location_local_card( $backup_dir_out, $is_writable, $local_enabled ); ?>
				<?php $this->render_locations_remote_list_container(); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Backup ▸ Policies subtab.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function render_policies_subtab() {
		$policy_wp_cron_url  = untrailingslashit( get_site_url() ) . '/wp-cron.php?doing_wp_cron';
		$wp_config_end_marker = "/* That's all, stop editing! Happy publishing. */";
		?>
		<div class="asenha-backup-subtab-view asenha-backup-subtab-view-policies">
			<div class="asenha-backup-section asenha-backup-policies">
				<h2><?php esc_html_e( 'Backup Policies', 'admin-site-enhancements' ); ?></h2>
				<p class="description">
					<?php
					/* translators: Button text that reveals cron optimization guidance. */
					printf(
						wp_kses(
							__( 'Create and manage recurring backup policies for automatic backups, retention, and storage planning. <button type="button" class="button-link asenha-policies-cron-guidance-trigger" id="asenha-policies-cron-guidance-trigger" aria-expanded="false" aria-controls="asenha-policies-cron-guidance">Find out</button> how to ensure policy runs are on schedule.', 'admin-site-enhancements' ),
							array(
								'button' => array(
									'type'          => array(),
									'class'         => array(),
									'id'            => array(),
									'aria-expanded' => array(),
									'aria-controls' => array(),
								),
							)
						)
					);
					?>
				</p>

				<div class="notice notice-info inline is-dismissible asenha-policies-cron-guidance" id="asenha-policies-cron-guidance" hidden>
					<div class="asenha-policies-cron-guidance-header">
						<h3 id="asenha-policies-cron-guidance-heading" tabindex="-1"><?php esc_html_e( 'Ensuring Backup Policy Runs Are on Schedule', 'admin-site-enhancements' ); ?></h3>
						<button type="button" class="notice-dismiss asenha-policies-cron-guidance-dismiss" id="asenha-policies-cron-guidance-dismiss">
							<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'admin-site-enhancements' ); ?></span>
						</button>
					</div>
					<ol>
						<li>
							<p>
								<?php
								printf(
									wp_kses(
										/* translators: %s: URL to the WordPress Cron handbook. */
										__( 'Disable <a href="%s" target="_blank" rel="noopener noreferrer">WP-Cron</a> by adding the following line in wp-config.php:', 'admin-site-enhancements' ),
										array(
											'a' => array(
												'href'   => array(),
												'target' => array(),
												'rel'    => array(),
											),
										)
									),
									esc_url( 'https://developer.wordpress.org/plugins/cron/' )
								);
								?>
							</p>
							<pre class="asenha-policies-cron-guidance-code"><code>define( 'DISABLE_WP_CRON', true );</code></pre>
							<p>
								<?php esc_html_e( 'Place it above the', 'admin-site-enhancements' ); ?>
								<code><?php echo esc_html( $wp_config_end_marker ); ?></code>
								<?php esc_html_e( 'line.', 'admin-site-enhancements' ); ?>
							</p>
						</li>
						<li>
							<p>
								<?php
								printf(
									wp_kses(
										/* translators: 1: Current site's wp-cron.php URL, 2: cron-job.org URL, 3: uptime monitoring services URL. */
										__( 'Use a real cron that periodically loads or calls the <code>%1$s</code> URL. You can use <a href="%2$s" target="_blank" rel="noopener noreferrer">cron-job.org</a> (free), an <a href="%3$s" target="_blank" rel="noopener noreferrer">uptime monitoring service</a> (usually has a free tier) or your server/hosting cron scheduler. You can set the interval to 15 minutes, or lower.', 'admin-site-enhancements' ),
										array(
											'code' => array(),
											'a'    => array(
												'href'   => array(),
												'target' => array(),
												'rel'    => array(),
											),
										)
									),
									esc_html( $policy_wp_cron_url ),
									esc_url( 'https://cron-job.org/en/' ),
									esc_url( 'https://www.google.com/search?q=uptime+monitoring+service' )
								);
								?>
							</p>
						</li>
					</ol>
				</div>

				<div class="asenha-policies-actions">
					<button type="button" class="button button-primary" id="asenha-create-backup-policy">
						<?php esc_html_e( 'Create Policy', 'admin-site-enhancements' ); ?>
					</button>
				</div>

				<div class="asenha-policies-list-wrapper" id="asenha-backup-policies-list">
					<!-- Policies list will be populated by JavaScript -->
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Local Storage location card.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir_out Local backup directory (safe output).
	 * @param bool   $is_writable    Whether the directory is writable.
	 * @param bool   $enabled        Whether local storage is enabled.
	 * @return void
	 */
	private function render_location_local_card( $backup_dir_out, $is_writable, $enabled ) {
		?>
		<div class="asenha-location-card asenha-location-card-local" data-location-id="local">
			<div class="asenha-location-card-header">
				<h3><?php esc_html_e( 'Local Storage', 'admin-site-enhancements' ); ?></h3>
				<label class="asenha-location-toggle" for="asenha-location-local-enabled">
					<input type="checkbox"
						id="asenha-location-local-enabled"
						class="asenha-location-enabled"
						data-location-id="local"
						value="1"
						<?php checked( (bool) $enabled ); ?>>
					<span class="asenha-location-toggle-label"><?php esc_html_e( 'Enabled', 'admin-site-enhancements' ); ?></span>
				</label>
			</div>

			<div class="asenha-location-card-body asenha-location-details">
				<p class="description">
					<?php esc_html_e( 'Backups created by this site are stored in the directory below.', 'admin-site-enhancements' ); ?>
				</p>

				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Path', 'admin-site-enhancements' ); ?></th>
						<td>
							<code class="asenha-location-path"><?php echo esc_html( (string) $backup_dir_out ); ?></code>
							<?php if ( $is_writable ) : ?>
								<p class="description"><?php esc_html_e( 'Status: writable', 'admin-site-enhancements' ); ?></p>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'Status: not writable', 'admin-site-enhancements' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Remote Locations list container (populated by JS).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function render_locations_remote_list_container() {
		?>
		<div class="asenha-location-card asenha-location-card-remotes">
			<div class="asenha-location-card-header">
				<h3><?php esc_html_e( 'Remote Locations', 'admin-site-enhancements' ); ?></h3>
				<button type="button" class="button button-primary" id="asenha-add-backup-location">
					<?php esc_html_e( 'Add Location', 'admin-site-enhancements' ); ?>
				</button>
			</div>

			<div class="asenha-location-card-body">
				<p class="description">
					<?php esc_html_e( 'Add one or more remote storage destinations for your backups.', 'admin-site-enhancements' ); ?>
				</p>
				<div id="asenha-remote-locations-list">
					<!-- Remote locations list will be populated by JavaScript -->
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Build progressive copy URL entries for a chain popup.
	 *
	 * @since 8.7.0
	 *
	 * @param string $base_copy_url Base archive URL.
	 * @param array  $base_file     Baseline archive row data.
	 * @param array  $incrementals  Incrementals in chain order.
	 * @return array<int,array<string,string>>
	 */
	private function build_progressive_chain_copy_url_entries( $base_copy_url, $base_file, $incrementals ) {
		$base_copy_url = esc_url_raw( (string) $base_copy_url );
		if ( '' === $base_copy_url ) {
			return array();
		}

		$entries = array(
			array(
				'label' => __( 'Baseline', 'admin-site-enhancements' ),
				'date'  => isset( $base_file['modified_human'] ) ? (string) $base_file['modified_human'] : '-',
				'url'   => $base_copy_url,
			),
		);

		$progressive_incrementals = array();
		$last_progressive_url     = $base_copy_url;
		$incremental_index        = 0;

		foreach ( (array) $incrementals as $incremental ) {
			if ( ! is_array( $incremental ) || empty( $incremental['filename'] ) ) {
				continue;
			}

			$incremental_filename = $this->helper->sanitize_backup_filename_basename( (string) $incremental['filename'] );
			if ( ! $this->is_chain_copy_filename_allowed( $incremental_filename ) ) {
				continue;
			}

			$incremental['filename'] = $incremental_filename;
			$progressive_incrementals[] = $incremental;

			$progressive_url = $this->build_chain_aware_copy_url( $base_copy_url, $base_file, $progressive_incrementals );
			if ( '' === $progressive_url || $progressive_url === $last_progressive_url ) {
				continue;
			}

			$incremental_index++;
			$entries[] = array(
				'label' => sprintf(
					/* translators: %d: incremental sequence number in chain */
					__( 'Incremental #%d', 'admin-site-enhancements' ),
					absint( $incremental_index )
				),
				'date'  => isset( $incremental['modified_human'] ) ? (string) $incremental['modified_human'] : '-',
				'url'   => $progressive_url,
			);

			$last_progressive_url = $progressive_url;
		}

		return $entries;
	}

	/**
	 * Render a chain-aware copy URL popup action.
	 *
	 * @since 8.7.0
	 *
	 * @param array $copy_entries Popup entries.
	 * @return void
	 */
	private function render_copy_url_chain_action_popup( $copy_entries ) {
		if ( ! is_array( $copy_entries ) || count( $copy_entries ) <= 1 ) {
			return;
		}
		?>
		<details class="asenha-multipart-download asenha-chain-action-popup">
			<summary class="button button-small">
				<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
			</summary>
			<ul class="asenha-multipart-parts-list asenha-chain-action-popup-list">
				<?php foreach ( $copy_entries as $copy_entry ) : ?>
					<?php
					if ( ! is_array( $copy_entry ) || empty( $copy_entry['url'] ) ) {
						continue;
					}
					$entry_label = isset( $copy_entry['label'] ) ? (string) $copy_entry['label'] : '';
					$entry_date  = isset( $copy_entry['date'] ) ? (string) $copy_entry['date'] : '-';
					$entry_url   = (string) $copy_entry['url'];
					?>
					<li class="asenha-chain-action-popup-item">
						<span class="asenha-chain-action-popup-meta">
							<span class="asenha-chain-action-popup-title"><?php echo esc_html( $entry_label ); ?></span>
							<span class="asenha-chain-action-popup-date"><?php echo esc_html( $entry_date ); ?></span>
						</span>
						<button type="button" class="button button-small asenha-chain-action-popup-action asenha-copy-backup-url" data-url="<?php echo esc_attr( $entry_url ); ?>">
							<?php esc_html_e( 'Copy URL', 'admin-site-enhancements' ); ?>
						</button>
					</li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php
	}

	/**
	 * Build a chain-aware copy URL for baseline archives.
	 *
	 * Appends an `asenha_chain` token (base64url JSON) containing the ordered
	 * logical archive filenames in the chain: baseline first, then incrementals.
	 *
	 * @since 8.7.0
	 *
	 * @param string $copy_url     Base copy URL.
	 * @param array  $base_file    Baseline archive row data.
	 * @param array  $incrementals Incremental archive row data.
	 * @return string
	 */
	private function build_chain_aware_copy_url( $copy_url, $base_file, $incrementals ) {
		$copy_url = esc_url_raw( (string) $copy_url );
		if ( '' === $copy_url ) {
			return '';
		}

		$parsed = wp_parse_url( $copy_url );
		$scheme = is_array( $parsed ) && isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return $copy_url;
		}

		$entries = array();
		$seen    = array();
		$max_items = 32;

		$base_filename = ( is_array( $base_file ) && isset( $base_file['filename'] ) )
			? $this->helper->sanitize_backup_filename_basename( (string) $base_file['filename'] )
			: '';
		if ( $this->is_chain_copy_filename_allowed( $base_filename ) ) {
			$entries[] = $base_filename;
			$seen[ $base_filename ] = true;
		}

		foreach ( (array) $incrementals as $inc ) {
			if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
				continue;
			}
			$inc_filename = $this->helper->sanitize_backup_filename_basename( (string) $inc['filename'] );
			if ( ! $this->is_chain_copy_filename_allowed( $inc_filename ) ) {
				continue;
			}
			if ( isset( $seen[ $inc_filename ] ) ) {
				continue;
			}
			$entries[] = $inc_filename;
			$seen[ $inc_filename ] = true;
			if ( count( $entries ) >= $max_items ) {
				break;
			}
		}

		// No incremental chain to append.
		if ( count( $entries ) <= 1 ) {
			return $copy_url;
		}

		$payload = array(
			'v'        => 1,
			'archives' => $entries,
		);
		$json = wp_json_encode( $payload );
		if ( false === $json || '' === $json ) {
			return $copy_url;
		}

		$token = rtrim( strtr( base64_encode( (string) $json ), '+/', '-_' ), '=' );
		if ( '' === $token ) {
			return $copy_url;
		}

		return esc_url_raw( add_query_arg( 'asenha_chain', $token, $copy_url ) );
	}

	/**
	 * Check whether a filename is valid for chain copy token payload.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Archive filename (basename).
	 * @return bool
	 */
	private function is_chain_copy_filename_allowed( $filename ) {
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return false;
		}
		if ( preg_match( '/\.parts\.json$/i', $filename ) ) {
			return true;
		}
		if ( preg_match( '/\.zip$/i', $filename ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Best-effort: read chain metadata from manifest.json inside a ZIP archive.
	 *
	 * This is used primarily for imported archives (Migration tab) where the archives index
	 * may not contain chain fields.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_dir Backup directory.
	 * @param string $filename   Archive filename (basename).
	 * @return array<string,mixed> Meta array (may be empty).
	 */
	private function read_chain_meta_from_zip_manifest( $backup_dir, $filename ) {
		$backup_dir = (string) $backup_dir;
		$filename   = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $backup_dir || '' === $filename ) {
			return array();
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return array();
		}
		$path = trailingslashit( $backup_dir ) . $filename;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $path ) ) {
			return array();
		}
		if ( ! preg_match( '/\\.zip$/i', $filename ) ) {
			return array();
		}

		static $cache = array();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$cache_key = $filename . '|' . (int) @filemtime( $path );
		if ( isset( $cache[ $cache_key ] ) && is_array( $cache[ $cache_key ] ) ) {
			return $cache[ $cache_key ];
		}

		$zip    = new ZipArchive();
		$opened = $zip->open( $path );
		if ( true !== $opened ) {
			$cache[ $cache_key ] = array();
			return array();
		}

		$raw = $zip->getFromName( 'manifest.json' );
		$zip->close();
		if ( false === $raw || '' === $raw ) {
			$cache[ $cache_key ] = array();
			return array();
		}

		$manifest = json_decode( (string) $raw, true );
		if ( ! is_array( $manifest ) ) {
			$cache[ $cache_key ] = array();
			return array();
		}

		$meta = array(
			'backup_method'       => isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : '',
			'base_filename'       => isset( $manifest['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '',
			'parent_filename'     => isset( $manifest['parent_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $manifest['parent_filename'] ) : '',
			'sequence'            => isset( $manifest['sequence'] ) ? (int) $manifest['sequence'] : 0,
			'chain_id'            => isset( $manifest['chain_id'] ) ? sanitize_text_field( (string) $manifest['chain_id'] ) : '',
			'template_scope_hash' => isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '',
			'policy_id'           => isset( $manifest['policy_id'] ) ? sanitize_text_field( (string) $manifest['policy_id'] ) : '',
			'policy_title'        => isset( $manifest['policy_title'] ) ? sanitize_text_field( (string) $manifest['policy_title'] ) : '',
		);

		$cache[ $cache_key ] = $meta;
		return $meta;
	}

	/**
	 * Normalize a filename for origin/base matching in imported flows.
	 *
	 * Migration uploads are prefixed with `imported_` on disk; chain metadata inside
	 * manifest.json typically references the original (unprefixed) basenames.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Filename.
	 * @return string Normalized filename.
	 */
	private function normalize_imported_basename_for_match( $filename ) {
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return '';
		}
		if ( 0 === strpos( $filename, 'imported_' ) ) {
			$filename = substr( $filename, strlen( 'imported_' ) );

			// Multipart-from-URL imports use a per-job prefix: imported_<8hex>_...
			// Strip the job prefix so base matching works against manifest/meta basenames.
			if ( preg_match( '/^[0-9a-f]{8}_/i', $filename ) ) {
				$filename = preg_replace( '/^[0-9a-f]{8}_/i', '', $filename );
			}
		}
		return $filename;
	}

	/**
	 * Get effective incremental size in bytes.
	 *
	 * For multipart incrementals, prefer the sum of part sizes when available.
	 *
	 * @since 8.7.0
	 *
	 * @param array $incremental Incremental archive entry.
	 * @return int Effective size in bytes.
	 */
	private function get_incremental_effective_size_bytes( $incremental ) {
		$incremental = is_array( $incremental ) ? $incremental : array();
		$size_bytes  = isset( $incremental['size'] ) ? max( 0, (int) $incremental['size'] ) : 0;

		if ( ! empty( $incremental['is_multipart'] ) && ! empty( $incremental['multipart_parts'] ) && is_array( $incremental['multipart_parts'] ) ) {
			$parts_bytes = 0;
			foreach ( (array) $incremental['multipart_parts'] as $part ) {
				if ( ! is_array( $part ) ) {
					continue;
				}
				$parts_bytes += isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
			}
			if ( $parts_bytes > 0 ) {
				$size_bytes = $parts_bytes;
			}
		}

		return max( 0, (int) $size_bytes );
	}

	/**
	 * Get normalized location IDs for an incremental summary.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $incremental          Incremental archive entry.
	 * @param string $fallback_location_id Fallback location ID when metadata is unavailable.
	 * @return array<int,string> Unique, normalized location IDs.
	 */
	private function get_incremental_location_ids_for_summary( $incremental, $fallback_location_id = 'local' ) {
		$incremental          = is_array( $incremental ) ? $incremental : array();
		$fallback_location_id = sanitize_text_field( (string) $fallback_location_id );
		$location_ids         = array();

		if ( isset( $incremental['locations'] ) && is_array( $incremental['locations'] ) ) {
			foreach ( array_keys( $incremental['locations'] ) as $location_id ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' === $location_id ) {
					continue;
				}
				$location_ids[] = $location_id;
			}
		}

		if ( empty( $location_ids ) ) {
			if ( '' === $fallback_location_id ) {
				$fallback_location_id = 'local';
			}
			$location_ids[] = $fallback_location_id;
		}

		return array_values( array_unique( $location_ids ) );
	}

	/**
	 * Build location type labels for backup/restore location summaries.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file_locations Location map keyed by location ID.
	 * @param array $remote_by_id   Remote locations keyed by ID.
	 * @return array<int,string> Unique, ordered labels.
	 */
	private function get_location_type_labels_for_display( $file_locations, $remote_by_id ) {
		$file_locations = is_array( $file_locations ) ? $file_locations : array();
		$remote_by_id   = is_array( $remote_by_id ) ? $remote_by_id : array();
		$type_labels    = array();

		if ( ! empty( $file_locations['local'] ) ) {
			$type_labels[] = $this->get_archive_location_type_label( 'local' );
		}

		foreach ( array_keys( $file_locations ) as $location_id ) {
			$location_id = sanitize_text_field( (string) $location_id );
			if ( '' === $location_id || 'local' === $location_id ) {
				continue;
			}

			$remote_type = 'sftp';
			if ( isset( $remote_by_id[ $location_id ] ) && is_array( $remote_by_id[ $location_id ] ) ) {
				$remote = $remote_by_id[ $location_id ];
				$remote_type = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : 'sftp';
			}

			$type_labels[] = $this->get_archive_location_type_label( $remote_type );
		}

		$ordered_labels = array();
		$seen_labels    = array();
		foreach ( $type_labels as $type_label ) {
			$type_label = sanitize_text_field( (string) $type_label );
			if ( '' === $type_label ) {
				continue;
			}
			if ( isset( $seen_labels[ $type_label ] ) ) {
				continue;
			}

			$seen_labels[ $type_label ] = true;
			$ordered_labels[]           = $type_label;
		}

		return $ordered_labels;
	}

	/**
	 * Get an archive-specific short label for a location type.
	 *
	 * @since 8.7.0
	 *
	 * @param string $type Location type.
	 * @return string
	 */
	private function get_archive_location_type_label( $type ) {
		$type = sanitize_key( (string) $type );

		if ( 'local' === $type ) {
			return __( 'Local', 'admin-site-enhancements' );
		}

		if ( 's3_compatible' === $type ) {
			return __( 'S3-compatible', 'admin-site-enhancements' );
		}

		return $this->helper->get_remote_location_type_label( $type );
	}

	/**
	 * Format an archive-specific remote location label.
	 *
	 * @since 8.7.0
	 *
	 * @param string $type  Remote location type.
	 * @param string $title Remote location title.
	 * @return string
	 */
	private function format_archive_remote_location_label( $type, $title ) {
		$type_label = $this->get_archive_location_type_label( $type );
		$title      = sanitize_text_field( (string) $title );

		if ( '' === $title ) {
			$title = __( 'Untitled', 'admin-site-enhancements' );
		}

		return $type_label . ' - ' . $title;
	}

	/**
	 * Build summary-relevant metadata for an incremental row.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $incremental          Incremental archive entry.
	 * @param string $fallback_location_id Fallback location ID when metadata is unavailable.
	 * @return array<string,mixed>
	 */
	private function get_incremental_row_summary_meta( $incremental, $fallback_location_id = 'local' ) {
		$incremental    = is_array( $incremental ) ? $incremental : array();
		$modified_ts    = isset( $incremental['modified'] ) ? max( 0, (int) $incremental['modified'] ) : 0;
		$modified_human = isset( $incremental['modified_human'] ) ? (string) $incremental['modified_human'] : '';

		if ( '' === $modified_human && $modified_ts > 0 ) {
			$modified_human = wp_date(
				get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
				$modified_ts
			);
		}

		return array(
			'size_bytes'     => $this->get_incremental_effective_size_bytes( $incremental ),
			'modified_ts'    => (int) $modified_ts,
			'modified_human' => $modified_human,
			'locations'      => $this->get_incremental_location_ids_for_summary( $incremental, $fallback_location_id ),
		);
	}

	/**
	 * Build summary label for a chain's contiguous incrementals.
	 *
	 * Format: "N incrementals | x MB | Latest: {date}".
	 *
	 * @since 8.7.0
	 *
	 * @param array  $incrementals         Contiguous incrementals list.
	 * @param string $fallback_location_id Fallback location ID when metadata is unavailable.
	 * @return string Summary label.
	 */
	private function get_incrementals_summary_label( $incrementals, $fallback_location_id = 'local' ) {
		$incrementals = is_array( $incrementals ) ? $incrementals : array();
		if ( empty( $incrementals ) ) {
			return '';
		}

		$location_stats = array();
		$latest_ts      = 0;
		$latest_human   = '';
		$count          = 0;

		foreach ( $incrementals as $incremental ) {
			if ( ! is_array( $incremental ) || empty( $incremental['filename'] ) ) {
				continue;
			}

			$count++;
			$row_meta       = $this->get_incremental_row_summary_meta( $incremental, $fallback_location_id );
			$size_bytes     = isset( $row_meta['size_bytes'] ) ? max( 0, (int) $row_meta['size_bytes'] ) : 0;
			$location_ids   = isset( $row_meta['locations'] ) && is_array( $row_meta['locations'] ) ? $row_meta['locations'] : array();
			$modified_ts    = isset( $row_meta['modified_ts'] ) ? max( 0, (int) $row_meta['modified_ts'] ) : 0;
			$modified_human = isset( $row_meta['modified_human'] ) ? (string) $row_meta['modified_human'] : '';

			if ( $modified_ts > $latest_ts ) {
				$latest_ts    = $modified_ts;
				$latest_human = $modified_human;
			}

			foreach ( $location_ids as $location_id ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' === $location_id ) {
					continue;
				}

				if ( ! isset( $location_stats[ $location_id ] ) || ! is_array( $location_stats[ $location_id ] ) ) {
					$location_stats[ $location_id ] = array(
						'count' => 0,
						'bytes' => 0,
					);
				}
				$location_stats[ $location_id ]['count'] += 1;
				$location_stats[ $location_id ]['bytes'] += $size_bytes;
			}
		}

		if ( $count <= 0 ) {
			return '';
		}

		$best_location_id = '';
		$best_count       = -1;
		$best_bytes       = -1;
		foreach ( $location_stats as $location_id => $stats ) {
			$loc_count = isset( $stats['count'] ) ? max( 0, (int) $stats['count'] ) : 0;
			$loc_bytes = isset( $stats['bytes'] ) ? max( 0, (int) $stats['bytes'] ) : 0;

			$is_better = false;
			if ( $loc_count > $best_count ) {
				$is_better = true;
			} elseif ( $loc_count === $best_count && $loc_bytes > $best_bytes ) {
				$is_better = true;
			} elseif ( $loc_count === $best_count && $loc_bytes === $best_bytes ) {
				$best_is_local = ( 'local' === $best_location_id );
				$loc_is_local  = ( 'local' === $location_id );
				if ( $loc_is_local && ! $best_is_local ) {
					$is_better = true;
				} elseif ( $loc_is_local === $best_is_local ) {
					if ( '' === $best_location_id || strcmp( (string) $location_id, (string) $best_location_id ) < 0 ) {
						$is_better = true;
					}
				}
			}

			if ( $is_better ) {
				$best_location_id = (string) $location_id;
				$best_count       = $loc_count;
				$best_bytes       = $loc_bytes;
			}
		}

		$total_size_human  = $this->helper->format_bytes( max( 0, (int) $best_bytes ) );
		$incremental_label = ( 1 === $count )
			? __( 'incremental', 'admin-site-enhancements' )
			: __( 'incrementals', 'admin-site-enhancements' );

		if ( '' === $latest_human ) {
			if ( $latest_ts > 0 ) {
				$latest_human = wp_date(
					get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
					$latest_ts
				);
			} else {
				$latest_human = '-';
			}
		}

		return sprintf(
			/* translators: %1$d: incremental count, %2$s: incremental label, %3$s: total size, %4$s: latest label, %5$s: latest timestamp */
			__( '%1$d %2$s | %3$s | %4$s: %5$s', 'admin-site-enhancements' ),
			(int) $count,
			$incremental_label,
			$total_size_human,
			__( 'Latest', 'admin-site-enhancements' ),
			$latest_human
		);
	}

	/**
	 * Build aggregate stats for the Storage tab per-origin archives summary line.
	 *
	 * @since 8.7.0
	 *
	 * @param array $chains Output of group_archives_into_chains().
	 * @return array{baseline_count:int,incremental_count:int,oldest_human:string,latest_human:string,latest_ts:int}
	 */
	private function build_storage_origin_archives_summary_stats( $chains ) {
		$chains = is_array( $chains ) ? $chains : array();
		$baseline_count    = 0;
		$incremental_count = 0;
		$timestamps        = array();

		foreach ( $chains as $chain ) {
			if ( ! is_array( $chain ) ) {
				continue;
			}
			$base_role    = isset( $chain['base_role'] ) ? (string) $chain['base_role'] : 'baseline';
			$base         = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
			$incrementals = isset( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ? $chain['incrementals'] : array();

			if ( 'baseline' === $base_role ) {
				++$baseline_count;
			} elseif ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) ) {
				++$incremental_count;
			}

			$incremental_count += count( $incrementals );

			if ( ! empty( $base['filename'] ) ) {
				$ts = isset( $base['modified'] ) ? max( 0, (int) $base['modified'] ) : 0;
				if ( $ts > 0 ) {
					$timestamps[] = $ts;
				}
			}
			foreach ( $incrementals as $inc ) {
				if ( ! is_array( $inc ) ) {
					continue;
				}
				$ts = isset( $inc['modified'] ) ? max( 0, (int) $inc['modified'] ) : 0;
				if ( $ts > 0 ) {
					$timestamps[] = $ts;
				}
			}
		}

		$oldest_human = '-';
		$latest_human = '-';
		$latest_ts    = 0;
		if ( ! empty( $timestamps ) ) {
			$oldest_ts = min( $timestamps );
			$latest_ts = max( $timestamps );
			$df        = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
			$oldest_human = wp_date( $df, $oldest_ts );
			$latest_human = wp_date( $df, $latest_ts );
		}

		return array(
			'baseline_count'    => (int) $baseline_count,
			'incremental_count' => (int) $incremental_count,
			'oldest_human'      => (string) $oldest_human,
			'latest_human'      => (string) $latest_human,
			'latest_ts'         => (int) $latest_ts,
		);
	}

	/**
	 * Format the Storage tab per-origin archives summary toggle label.
	 *
	 * @since 8.7.0
	 *
	 * @param array $stats From build_storage_origin_archives_summary_stats().
	 * @return string
	 */
	private function format_storage_origin_archives_summary_label( $stats ) {
		$stats = is_array( $stats ) ? $stats : array();
		$bc    = isset( $stats['baseline_count'] ) ? max( 0, (int) $stats['baseline_count'] ) : 0;
		$ic    = isset( $stats['incremental_count'] ) ? max( 0, (int) $stats['incremental_count'] ) : 0;
		$old_h = isset( $stats['oldest_human'] ) ? (string) $stats['oldest_human'] : '-';
		$new_h = isset( $stats['latest_human'] ) ? (string) $stats['latest_human'] : '-';

		$baseline_word = ( 1 === $bc )
			? __( 'baseline', 'admin-site-enhancements' )
			: __( 'baselines', 'admin-site-enhancements' );
		$incremental_word = ( 1 === $ic )
			? __( 'incremental', 'admin-site-enhancements' )
			: __( 'incrementals', 'admin-site-enhancements' );

		return sprintf(
			/* translators: %1$d: baseline count, %2$s: baseline label (singular or plural), %3$d: incremental count, %4$s: incremental label, %5$s: Oldest label, %6$s: oldest datetime, %7$s: Latest label, %8$s: latest datetime */
			__( '%1$d %2$s | %3$d %4$s | %5$s: %6$s | %7$s: %8$s', 'admin-site-enhancements' ),
			$bc,
			$baseline_word,
			$ic,
			$incremental_word,
			__( 'Oldest', 'admin-site-enhancements' ),
			$old_h,
			__( 'Latest', 'admin-site-enhancements' ),
			$new_h
		);
	}

	/**
	 * Group backup archives into baseline + incrementals chains.
	 *
	 * Output preserves every input entry. When an incremental backup cannot be associated
	 * with a baseline, it is returned as a standalone chain where the base role is
	 * `incremental_orphan`.
	 *
	 * @since 8.7.0
	 *
	 * @param array $files List of archive entries (as built by render_*_tab).
	 * @param array $args  Optional args:
	 *                     - backup_dir (string) Backup directory for manifest probing.
	 *                     - allow_manifest_probe (bool) Whether to fill chain meta from manifest.json (ZIP only).
	 * @return array<int,array{base:array, incrementals:array<int,array>, base_role:string}>
	 */
	private function group_archives_into_chains( $files, $args = array() ) {
		$files = is_array( $files ) ? $files : array();
		$args  = is_array( $args ) ? $args : array();

		$backup_dir           = isset( $args['backup_dir'] ) ? (string) $args['backup_dir'] : (string) $this->helper->get_backup_directory();
		$allow_manifest_probe = ! empty( $args['allow_manifest_probe'] );

		$by_filename = array();
		$chain_id_to_group_key = array();
		$base_to_group_key     = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
				continue;
			}
			$filename = $this->helper->sanitize_backup_filename_basename( (string) $file['filename'] );
			if ( '' === $filename ) {
				continue;
			}
			$file['filename'] = $filename;

			$parsed         = $this->helper->get_backup_type_from_filename( $filename );
			$is_incremental = ( is_array( $parsed ) && ! empty( $parsed['is_incremental'] ) );

			// Best-effort: fill chain meta from manifest (local ZIPs only), when we are missing linking keys.
			if ( $allow_manifest_probe ) {
				$bm  = isset( $file['backup_method'] ) ? sanitize_key( (string) $file['backup_method'] ) : '';
				$bf  = isset( $file['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['base_filename'] ) : '';
				$cid = isset( $file['chain_id'] ) ? sanitize_text_field( (string) $file['chain_id'] ) : '';
				$seq = array_key_exists( 'sequence', $file ) ? (int) $file['sequence'] : 0;

				$needs_probe = false;
				if ( $is_incremental ) {
					$needs_probe = ( '' === $bm || '' === $bf || '' === $cid || $seq <= 0 );
				} elseif ( 0 === strpos( $filename, 'imported_' ) ) {
					$needs_probe = ( '' === $bm || '' === $bf || '' === $cid );
				}

				if ( $needs_probe ) {
					$meta = $this->read_chain_meta_from_zip_manifest( $backup_dir, $filename );
					if ( is_array( $meta ) && ! empty( $meta ) ) {
						foreach ( $meta as $k => $v ) {
							if ( ! isset( $file[ $k ] ) || '' === (string) $file[ $k ] || 0 === (int) $file[ $k ] ) {
								$file[ $k ] = $v;
							}
						}
					}
				}
			}

			$backup_method = isset( $file['backup_method'] ) ? sanitize_key( (string) $file['backup_method'] ) : '';
			if ( '' === $backup_method ) {
				$backup_method = $is_incremental ? 'incremental' : 'baseline';
			}

			$base_filename = isset( $file['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $file['base_filename'] ) : '';
			if ( 'baseline' === $backup_method ) {
				// Baselines map to themselves when not explicitly set.
				if ( '' === $base_filename ) {
					$base_filename = $filename;
				}
			}

			$chain_id = isset( $file['chain_id'] ) ? sanitize_text_field( (string) $file['chain_id'] ) : '';
			$base_key_norm = ( '' !== $base_filename ) ? $this->normalize_imported_basename_for_match( $base_filename ) : '';

			// Compute group key: prefer chain_id, fallback to base filename.
			$group_key = '';
			if ( '' !== $chain_id ) {
				$group_key = 'cid:' . $chain_id;
			} elseif ( '' !== $base_key_norm ) {
				$group_key = 'base:' . $base_key_norm;
			} else {
				$group_key = 'file:' . $filename;
			}

			$file['_chain_backup_method'] = $backup_method;
			$file['_chain_base_filename'] = $base_filename;
			$file['_chain_chain_id']      = $chain_id;
			$file['_chain_group_key']     = $group_key;
			$file['_chain_sequence']      = isset( $file['sequence'] ) ? (int) $file['sequence'] : 0;
			$file['_chain_modified']      = isset( $file['modified'] ) ? (int) $file['modified'] : 0;

			$by_filename[ $filename ] = $file;

			// Baseline maps: let incrementals resolve chain_id/base_filename to the same group key.
			if ( 'baseline' === $backup_method ) {
				if ( '' !== $chain_id ) {
					$chain_id_to_group_key[ $chain_id ] = $group_key;
				}
				if ( '' !== $base_key_norm ) {
					$base_to_group_key[ $base_key_norm ] = $group_key;
				}
			}
		}

		$chains_by_key = array();
		foreach ( $by_filename as $filename => $file ) {
			$method = isset( $file['_chain_backup_method'] ) ? (string) $file['_chain_backup_method'] : 'baseline';

			if ( 'incremental' === $method ) {
				$base_filename = isset( $file['_chain_base_filename'] ) ? (string) $file['_chain_base_filename'] : '';
				$chain_id      = isset( $file['_chain_chain_id'] ) ? (string) $file['_chain_chain_id'] : '';

				$base_key_norm = ( '' !== $base_filename ) ? $this->normalize_imported_basename_for_match( $base_filename ) : '';

				$group_key = '';
				if ( '' !== $chain_id && isset( $chain_id_to_group_key[ $chain_id ] ) ) {
					$group_key = (string) $chain_id_to_group_key[ $chain_id ];
				} elseif ( '' !== $base_key_norm && isset( $base_to_group_key[ $base_key_norm ] ) ) {
					$group_key = (string) $base_to_group_key[ $base_key_norm ];
				} elseif ( '' !== $chain_id ) {
					$group_key = 'cid:' . $chain_id;
				} elseif ( '' !== $base_key_norm ) {
					$group_key = 'base:' . $base_key_norm;
				}

				if ( '' === $group_key ) {
					// Orphan incremental -> standalone chain.
					$chains_by_key[ $filename ] = array(
						'base'         => $file,
						'incrementals' => array(),
						'base_role'    => 'incremental_orphan',
					);
					continue;
				}
				if ( ! isset( $chains_by_key[ $group_key ] ) ) {
					$chains_by_key[ $group_key ] = array(
						'base'         => array(),
						'incrementals' => array(),
						'base_role'    => 'baseline',
					);
				}
				$chains_by_key[ $group_key ]['incrementals'][] = $file;
				continue;
			}

			$group_key = isset( $file['_chain_group_key'] ) ? (string) $file['_chain_group_key'] : '';
			if ( '' === $group_key ) {
				$group_key = 'file:' . $filename;
			}

			if ( ! isset( $chains_by_key[ $group_key ] ) ) {
				$chains_by_key[ $group_key ] = array(
					'base'         => $file,
					'incrementals' => array(),
					'base_role'    => 'baseline',
				);
			} else {
				// Prefer an actual baseline entry as base.
				$chains_by_key[ $group_key ]['base']      = $file;
				$chains_by_key[ $group_key ]['base_role'] = 'baseline';
			}
		}

		// Normalize output ordering.
		$out = array();
		foreach ( $chains_by_key as $base_key => $chain ) {
			$base         = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
			$incrementals = isset( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ? $chain['incrementals'] : array();

			// If baseline is missing, treat ALL incrementals as orphaned standalone entries
			// (restore/import should be blocked for these in the UI).
			if ( empty( $base ) ) {
				$incrementals = array_values( array_filter( $incrementals, function( $i ) {
					return is_array( $i ) && ! empty( $i['filename'] );
				} ) );
				if ( empty( $incrementals ) ) {
					continue;
				}

				// Sort incrementals by sequence asc (fallback: modified asc).
				usort( $incrementals, function( $a, $b ) {
					$as = is_array( $a ) && isset( $a['_chain_sequence'] ) ? (int) $a['_chain_sequence'] : 0;
					$bs = is_array( $b ) && isset( $b['_chain_sequence'] ) ? (int) $b['_chain_sequence'] : 0;
					if ( $as > 0 && $bs > 0 && $as !== $bs ) {
						return $as - $bs;
					}
					$am = is_array( $a ) && isset( $a['_chain_modified'] ) ? (int) $a['_chain_modified'] : 0;
					$bm = is_array( $b ) && isset( $b['_chain_modified'] ) ? (int) $b['_chain_modified'] : 0;
					return $am - $bm;
				} );

				foreach ( $incrementals as $inc ) {
					if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
						continue;
					}
					$out[] = array(
						'base'         => $inc,
						'incrementals' => array(),
						'base_role'    => 'incremental_orphan',
						'broken_reason'=> __( 'Orphan incremental (baseline missing)', 'admin-site-enhancements' ),
						'_chain_latest_modified' => isset( $inc['_chain_modified'] ) ? (int) $inc['_chain_modified'] : ( isset( $inc['modified'] ) ? (int) $inc['modified'] : 0 ),
					);
				}
				continue;
			}

			// Sort incrementals by sequence asc (fallback: modified asc).
			usort( $incrementals, function( $a, $b ) {
				$as = is_array( $a ) && isset( $a['_chain_sequence'] ) ? (int) $a['_chain_sequence'] : 0;
				$bs = is_array( $b ) && isset( $b['_chain_sequence'] ) ? (int) $b['_chain_sequence'] : 0;
				if ( $as > 0 && $bs > 0 && $as !== $bs ) {
					return $as - $bs;
				}
				$am = is_array( $a ) && isset( $a['_chain_modified'] ) ? (int) $a['_chain_modified'] : 0;
				$bm = is_array( $b ) && isset( $b['_chain_modified'] ) ? (int) $b['_chain_modified'] : 0;
				return $am - $bm;
			} );

			/*
			 * Broken chain detection:
			 * - Prefer `sequence` for contiguity (1..N). Anything after the first gap is treated as broken.
			 * - Any incremental with missing/non-positive sequence is treated as broken (best-effort safety).
			 *
			 * Broken incrementals are returned as standalone rows so users can delete them,
			 * and UI can block restore/import for those rows.
			 */
			$contiguous_incrementals = array();
			$broken_incrementals     = array();

			$by_seq  = array();
			$unseq   = array();
			foreach ( (array) $incrementals as $inc ) {
				if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
					continue;
				}
				$seq = isset( $inc['_chain_sequence'] ) ? (int) $inc['_chain_sequence'] : 0;
				if ( $seq > 0 && ! isset( $by_seq[ $seq ] ) ) {
					$by_seq[ $seq ] = $inc;
				} elseif ( $seq > 0 ) {
					// Duplicate sequence -> treat as broken/unreliable.
					$broken_incrementals[] = $inc;
				} else {
					$unseq[] = $inc;
				}
			}

			$expected = 1;
			while ( isset( $by_seq[ $expected ] ) ) {
				$contiguous_incrementals[] = $by_seq[ $expected ];
				unset( $by_seq[ $expected ] );
				$expected++;
			}

			// Anything beyond the first gap is broken.
			foreach ( $by_seq as $seq => $inc ) {
				$broken_incrementals[] = $inc;
			}
			foreach ( $unseq as $inc ) {
				$broken_incrementals[] = $inc;
			}

			// Only keep the contiguous prefix in the chain's nested incrementals list.
			$incrementals = $contiguous_incrementals;

			$out[] = array(
				'base'         => $base,
				'incrementals' => $incrementals,
				'base_role'    => empty( $chain['base'] ) ? 'incremental_orphan' : ( isset( $chain['base_role'] ) ? (string) $chain['base_role'] : 'baseline' ),
				'_chain_latest_modified' => (int) max(
					isset( $base['modified'] ) ? (int) $base['modified'] : 0,
					array_reduce( $incrementals, function( $carry, $i ) {
						$m = is_array( $i ) && isset( $i['_chain_modified'] ) ? (int) $i['_chain_modified'] : 0;
						return max( (int) $carry, $m );
					}, 0 )
				),
			);

			// Emit broken incrementals as standalone entries (deleteable, but not usable for restore/import).
			if ( ! empty( $broken_incrementals ) ) {
				$missing_seq = (int) $expected;
				$reason = sprintf(
					/* translators: %d: missing incremental sequence number */
					__( 'Broken chain (missing incremental #%d)', 'admin-site-enhancements' ),
					max( 1, $missing_seq )
				);

				foreach ( $broken_incrementals as $inc ) {
					if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
						continue;
					}
					$out[] = array(
						'base'         => $inc,
						'incrementals' => array(),
						'base_role'    => 'broken_incremental',
						'broken_reason'=> $reason,
						'_chain_latest_modified' => isset( $inc['_chain_modified'] ) ? (int) $inc['_chain_modified'] : ( isset( $inc['modified'] ) ? (int) $inc['modified'] : 0 ),
					);
				}
			}
		}

		// Sort chains by latest recovery point (base or incremental) desc.
		usort( $out, function( $a, $b ) {
			$am = is_array( $a ) && isset( $a['_chain_latest_modified'] ) ? (int) $a['_chain_latest_modified'] : 0;
			$bm = is_array( $b ) && isset( $b['_chain_latest_modified'] ) ? (int) $b['_chain_latest_modified'] : 0;
			return $bm - $am;
		} );

		return $out;
	}

	/**
	 * Render Restore tab
	 */
	private function render_restore_tab() {
		$backup_dir = (string) $this->helper->get_backup_directory();

		// Build archive list from the archives index (includes remote-only backups).
		$backup_files = array();
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			$index->ensure_seeded_from_local( $this->helper );
			$index->reconcile_local_from_filesystem( $this->helper );
			$by_backup = $index->get_backups();

			foreach ( $by_backup as $key => $meta ) {
				if ( ! is_string( $key ) || '' === $key || ! is_array( $meta ) ) {
					continue;
				}
				$filename = isset( $meta['filename'] )
					? $this->helper->sanitize_backup_filename_basename( (string) $meta['filename'] )
					: $this->helper->sanitize_backup_filename_basename( (string) $key );
				if ( '' === $filename ) {
					continue;
				}
				$size       = isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0;
				$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
				if ( $created_at <= 0 ) {
					$created_at = time();
				}
				$locations = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
				$artifacts = isset( $meta['artifacts'] ) && is_array( $meta['artifacts'] ) ? $meta['artifacts'] : array();

				$is_multipart        = false;
				$multipart_parts     = array();
				$multipart_parts_idx = isset( $meta['multipart_parts'] ) && is_array( $meta['multipart_parts'] ) ? $meta['multipart_parts'] : array();

				$meta_suffix = '.parts.json';
				if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) ) {
					$is_multipart = true;
					if ( ! empty( $multipart_parts_idx ) ) {
						$multipart_parts = $multipart_parts_idx;
					} else {
						$meta_path = trailingslashit( $backup_dir ) . $filename;
						if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) && file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							$multipart = new ASENHA_Site_Backup_Multipart();
							$parsed    = $multipart->read_meta_file( $meta_path );
							if ( is_array( $parsed ) && ! empty( $parsed['parts'] ) && is_array( $parsed['parts'] ) ) {
								$multipart_parts = $parsed['parts'];
							}
						}
					}

					// Last resort: derive part list from recorded artifacts (names only).
					if ( empty( $multipart_parts ) && ! empty( $artifacts ) ) {
						foreach ( (array) $artifacts as $artifact ) {
							$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
							if ( '' === $artifact || $artifact === $filename ) {
								continue;
							}
							if ( preg_match( '/\\.part(\\d+)$/', $artifact, $m ) ) {
								$multipart_parts[] = array(
									'index' => (int) $m[1],
									'name'  => $artifact,
									'size'  => 0,
								);
							}
						}
					}

					// Normalize parts list to ensure safe names and stable ordering.
					$normalized_parts = array();
					foreach ( (array) $multipart_parts as $p ) {
						if ( ! is_array( $p ) ) {
							continue;
						}
						$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
						$part_name  = isset( $p['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $p['name'] ) : '';
						$part_size  = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
						if ( $part_index <= 0 || '' === $part_name ) {
							continue;
						}
						$normalized_parts[] = array(
							'index' => (int) $part_index,
							'name'  => $part_name,
							'size'  => (int) $part_size,
						);
					}
					usort( $normalized_parts, function( $a, $b ) {
						$ai = isset( $a['index'] ) ? (int) $a['index'] : 0;
						$bi = isset( $b['index'] ) ? (int) $b['index'] : 0;
						return $ai - $bi;
					} );
					$multipart_parts = $normalized_parts;
				}

				$type       = $this->helper->get_backup_type_from_filename( $filename );
				$type_code  = isset( $type['type'] ) ? (string) $type['type'] : 'full';
				$type_label = isset( $type['label'] ) ? (string) $type['label'] : $type_code;

				$backup_files[] = array(
					'filename'        => $filename,
					'size'            => $size,
					'size_human'      => $this->helper->format_bytes( $size ),
					'modified'        => $created_at,
					'modified_human'  => wp_date(
						get_option( 'date_format' ) . ', ' . get_option( 'time_format' ),
						$created_at
					),
					'restore_basename_matches_site' => $this->helper->restore_backup_basename_matches_current_site( $filename ),
					'type'            => $type_code,
					'type_label'      => $type_label,
					'backup_method'   => isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '',
					'chain_id'        => isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '',
					'base_filename'   => isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '',
					'parent_filename' => isset( $meta['parent_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['parent_filename'] ) : '',
					'sequence'        => isset( $meta['sequence'] ) ? (int) $meta['sequence'] : 0,
					'source'          => 'local',
					'is_multipart'    => $is_multipart,
					'multipart_parts' => $multipart_parts,
					'locations'       => $locations,
					'archive_encryption_enabled'  => ! empty( $meta['archive_encryption_enabled'] ),
					'archive_encryption_algo'     => ! empty( $meta['archive_encryption_algo'] ) ? sanitize_key( (string) $meta['archive_encryption_algo'] ) : '',
					'archive_passphrase_required' => ! empty( $meta['archive_passphrase_required'] ) || ! empty( $meta['archive_encryption_enabled'] ),
					'is_encrypted_archive'        => ! empty( $meta['archive_encryption_enabled'] ) || ! empty( $meta['archive_passphrase_required'] ),
					'policy_id'       => isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '',
					'policy_title'    => isset( $meta['policy_title'] ) ? sanitize_text_field( (string) $meta['policy_title'] ) : '',
					'artifacts'       => $artifacts,
				);
			}

			usort( $backup_files, function( $a, $b ) {
				$am = isset( $a['modified'] ) ? (int) $a['modified'] : 0;
				$bm = isset( $b['modified'] ) ? (int) $b['modified'] : 0;
				return $bm - $am;
			} );
		} else {
			// Fallback: local-only scan.
			$backup_files = $this->helper->get_backup_files();
			$backup_files = array_filter( $backup_files, function( $file ) {
				return is_array( $file ) && isset( $file['source'] ) && 'local' === $file['source'];
			} );
			$backup_files = array_values( $backup_files );
			foreach ( $backup_files as $i => $file ) {
				if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
					continue;
				}
				$backup_files[ $i ]['locations'] = array( 'local' => true );
				$backup_files[ $i ]['artifacts'] = array( sanitize_file_name( (string) $file['filename'] ) );
				$backup_files[ $i ]['restore_basename_matches_site'] = $this->helper->restore_backup_basename_matches_current_site( (string) $file['filename'] );
			}
		}
		$backup_files = $this->enrich_archive_rows_with_local_encryption_meta( $backup_files, $backup_dir );
		$backup_files = $this->enrich_archive_rows_with_notes( $backup_files, 'local' );
		$chains = array();
		$has_incrementals = false;
		if ( ! empty( $backup_files ) ) {
			$chains = $this->group_archives_into_chains(
				$backup_files,
				array(
					'backup_dir' => $backup_dir,
					'allow_manifest_probe' => true,
				)
			);
			foreach ( $chains as $chain ) {
				if ( ! empty( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ) {
					$has_incrementals = true;
					break;
				}
			}
		}
		$archive_policy_filter_options = $this->collect_archive_policy_filter_options_from_chains( $chains );
		$restore_script_status    = $this->helper->get_emergency_restore_script_status();
		$restore_script_installed = ( isset( $restore_script_status['installed'] ) && true === $restore_script_status['installed'] );
		$restore_script_url       = isset( $restore_script_status['url'] ) ? (string) $restore_script_status['url'] : '';
		$restore_script_filename  = isset( $restore_script_status['filename'] ) ? (string) $restore_script_status['filename'] : '';
		?>
		<div class="asenha-restore-tab">
			<!-- Select Backup Source -->
			<div class="asenha-backup-section">
				<h2><?php esc_html_e( 'Restore from Backup', 'admin-site-enhancements' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Select a backup to restore or upload a backup file.', 'admin-site-enhancements' ); ?></p>
				<?php if ( ! empty( $backup_files ) ) : ?>
					<div id="asenha-restore-passphrase-host" class="asenha-restore-passphrase-host" aria-hidden="true">
						<div class="asenha-archive-passphrase-field asenha-restore-archive-passphrase-field" style="display: none;">
							<label for="asenha-restore-archive-passphrase"><?php esc_html_e( 'Archive passphrase (required)', 'admin-site-enhancements' ); ?></label>
							<input type="password" id="asenha-restore-archive-passphrase" class="regular-text" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Enter passphrase', 'admin-site-enhancements' ); ?>">
							<p class="description asenha-restore-archive-passphrase-message"><?php esc_html_e( 'This restore point is encrypted. Enter the archive passphrase, then click Restore again.', 'admin-site-enhancements' ); ?></p>
						</div>
					</div>
				<?php endif; ?>

				<!-- Upload Section -->
				<div class="asenha-upload-section">
					<h3><?php esc_html_e( 'Import Backup Archive', 'admin-site-enhancements' ); ?></h3>
					<div class="asenha-import-actions-row">
						<button type="button" class="button asenha-toggle-upload-section" id="asenha-show-upload-backup">
							<?php esc_html_e( 'Upload a Backup Archive', 'admin-site-enhancements' ); ?>
						</button>
						<button type="button" class="button" id="asenha-show-restore-url-transfer">
							<?php esc_html_e( 'Transfer a Backup Archive from URL', 'admin-site-enhancements' ); ?>
						</button>
					</div>
					<div class="asenha-restore-url-transfer-wrapper" style="display: none;">
						<p class="description">
							<?php esc_html_e( 'Paste a backup archive URL copied from another site, such as the source site’s Storage tab. The archive will be downloaded to this site and added to the restore list below.', 'admin-site-enhancements' ); ?>
						</p>
						<div class="asenha-import-url-transfer-controls">
							<label class="screen-reader-text" for="asenha-restore-url-transfer-input">
								<?php esc_html_e( 'Backup archive URL', 'admin-site-enhancements' ); ?>
							</label>
							<input type="text"
								id="asenha-restore-url-transfer-input"
								class="regular-text"
								placeholder="https://example.com/.../backup.zip (or .../backup.zip.parts.json, or asenha-sftp://...)"
								autocomplete="off"
								inputmode="text">
							<button type="button" class="button button-primary" id="asenha-start-restore-url-transfer">
								<?php esc_html_e( 'Transfer', 'admin-site-enhancements' ); ?>
							</button>
						</div>
						<div class="asenha-upload-progress asenha-restore-url-transfer-progress" style="display: none;">
							<div class="asenha-progress-bar">
								<div class="asenha-progress-fill" style="width: 0%;"></div>
							</div>
							<span class="asenha-upload-message"><?php esc_html_e( 'Downloading', 'admin-site-enhancements' ); ?></span>
						</div>
					</div>
					<div class="asenha-upload-dropzone-wrapper" style="display: none;">
						<div class="asenha-upload-dropzone" id="asenha-upload-dropzone">
							<span class="dashicons dashicons-upload"></span>
							<p><?php esc_html_e( 'Drag and drop backup files here, or click to select', 'admin-site-enhancements' ); ?></p>
							<input type="file" id="asenha-backup-upload" multiple accept=".zip,.json" style="display: none;">
							<button type="button" class="button" id="asenha-select-file"><?php esc_html_e( 'Select File', 'admin-site-enhancements' ); ?></button>
						</div>
						<div class="asenha-upload-progress" style="display: none;">
							<div class="asenha-progress-bar">
								<div class="asenha-progress-fill" style="width: 0%;"></div>
							</div>
							<span class="asenha-upload-message"><?php esc_html_e( 'Uploading', 'admin-site-enhancements' ); ?></span>
						</div>
					</div>
				</div>

				<!-- Backup Archives -->
				<div class="asenha-local-backups-section">
					<div class="asenha-backup-archives-header">
						<h3><?php esc_html_e( 'Backup Archives', 'admin-site-enhancements' ); ?></h3>
						<div class="asenha-backup-archives-actions">
							<?php if ( ! empty( $backup_files ) ) : ?>
								<?php $this->render_archive_policy_filter_markup( $archive_policy_filter_options, 'asenha-restore-archives-policy-filter' ); ?>
							<?php endif; ?>
							<?php if ( $has_incrementals ) : ?>
								<button type="button"
									class="button button-secondary asenha-toggle-all-incrementals"
									data-expand-label="<?php echo esc_attr__( 'Expand Incrementals', 'admin-site-enhancements' ); ?>"
									data-collapse-label="<?php echo esc_attr__( 'Collapse Incrementals', 'admin-site-enhancements' ); ?>">
									<?php esc_html_e( 'Expand Incrementals', 'admin-site-enhancements' ); ?>
								</button>
							<?php endif; ?>
							<?php if ( ! empty( $backup_files ) ) : ?>
								<button type="button"
									class="button button-secondary asenha-toggle-all-notes"
									data-expand-label="<?php echo esc_attr__( 'Expand Notes', 'admin-site-enhancements' ); ?>"
									data-collapse-label="<?php echo esc_attr__( 'Collapse Notes', 'admin-site-enhancements' ); ?>">
									<?php esc_html_e( 'Expand Notes', 'admin-site-enhancements' ); ?>
								</button>
								<button type="button"
									class="button button-primary asenha-toggle-all-locations"
									data-expand-label="<?php echo esc_attr__( 'Choose Restore Point', 'admin-site-enhancements' ); ?>"
									data-collapse-label="<?php echo esc_attr__( 'Collapse Locations', 'admin-site-enhancements' ); ?>">
									<?php esc_html_e( 'Choose Restore Point', 'admin-site-enhancements' ); ?>
								</button>
							<?php endif; ?>
						</div>
					</div>
					<?php if ( empty( $backup_files ) ) : ?>
						<p class="asenha-no-backups"><?php esc_html_e( 'No backups found.', 'admin-site-enhancements' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped asenha-local-backups-list">
							<thead>
								<tr>
									<th class="column-type"><?php esc_html_e( 'Type', 'admin-site-enhancements' ); ?></th>
									<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
									<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
									<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
									<th class="column-locations"><?php esc_html_e( 'Locations', 'admin-site-enhancements' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								$locations_store = class_exists( 'ASENHA_Site_Backup_Locations' ) ? new ASENHA_Site_Backup_Locations() : null;
								$locations_safe  = ( $locations_store instanceof ASENHA_Site_Backup_Locations ) ? $locations_store->get_locations_safe() : array();
								$remote_locations_safe = ( isset( $locations_safe['remotes'] ) && is_array( $locations_safe['remotes'] ) ) ? $locations_safe['remotes'] : array();
								$remote_by_id = array();
								foreach ( $remote_locations_safe as $r ) {
									if ( ! is_array( $r ) || empty( $r['id'] ) ) {
										continue;
									}
									$rid = sanitize_text_field( (string) $r['id'] );
									if ( '' !== $rid ) {
										$remote_by_id[ $rid ] = $r;
									}
								}
								$chain_index = 0;
								?>
								<?php foreach ( $chains as $chain ) : ?>
									<?php
									$file         = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
									$incrementals = isset( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ? $chain['incrementals'] : array();
									$base_role    = isset( $chain['base_role'] ) ? (string) $chain['base_role'] : 'baseline';
									$stripe_class = ( 0 === ( $chain_index % 2 ) ) ? 'asenha-chain-stripe-odd' : 'asenha-chain-stripe-even';
									$restore_disabled = in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true );
									$restore_disabled_title = $restore_disabled
										? __( 'This backup cannot be restored because the baseline or an earlier incremental is missing.', 'admin-site-enhancements' )
										: '';

									if ( empty( $file ) || empty( $file['filename'] ) ) {
										continue;
									}
									$base_policy_id = isset( $file['policy_id'] ) ? sanitize_text_field( (string) $file['policy_id'] ) : '';
									$base_has_note  = $this->archive_row_has_note( $file ) ? '1' : '0';
									?>
									<tr class="asenha-chain-base-row <?php echo esc_attr( $stripe_class ); ?><?php echo empty( $file['restore_basename_matches_site'] ) ? ' asenha-restore-archive-basename-foreign' : ''; ?>" data-type="<?php echo esc_attr( $file['type'] ); ?>"
										data-filename="<?php echo esc_attr( $file['filename'] ); ?>"
										data-policy-id="<?php echo esc_attr( $base_policy_id ); ?>"
										data-has-note="<?php echo esc_attr( $base_has_note ); ?>"
										data-size="<?php echo esc_attr( $file['size_human'] ); ?>"
										data-date="<?php echo esc_attr( $file['modified_human'] ); ?>"
										data-restore-basename-matches-site="<?php echo ! empty( $file['restore_basename_matches_site'] ) ? '1' : '0'; ?>"
										data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
										data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>">
										<td class="column-type">
											<?php if ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) ) : ?>
												<div class="asenha-type-main"><?php esc_html_e( 'Incremental', 'admin-site-enhancements' ); ?></div>
											<?php else : ?>
												<div class="asenha-type-main"><?php echo esc_html( isset( $file['type_label'] ) ? (string) $file['type_label'] : '' ); ?></div>
											<?php endif; ?>
										</td>
										<td class="column-filename">
											<?php
											$this->render_archive_filename_column_content(
												$file,
												array(
													'broken_reason' => ( $restore_disabled && ! empty( $chain['broken_reason'] ) ) ? (string) $chain['broken_reason'] : '',
													'note_context'  => 'local',
													'show_notes'    => ( 'baseline' === $base_role ),
												)
											);
											?>
										</td>
										<td class="column-size"><?php echo esc_html( $file['size_human'] ); ?></td>
										<td class="column-date"><?php echo esc_html( $file['modified_human'] ); ?></td>
										<td class="column-locations">
											<?php
											$file_locations = isset( $file['locations'] ) && is_array( $file['locations'] ) ? $file['locations'] : array( 'local' => true );
											$location_type_labels = $this->get_location_type_labels_for_display( $file_locations, $remote_by_id );
											$locations_summary    = ! empty( $location_type_labels ) ? implode( ', ', $location_type_labels ) : '-';
											?>
											<details class="asenha-backup-locations-toggle">
												<summary class="asenha-backup-locations-summary">
													<span class="asenha-backup-locations-summary-text"><?php echo esc_html( $locations_summary ); ?></span>
												</summary>
												<div class="asenha-backup-locations-detail">
													<div class="asenha-backup-locations">
												<?php if ( ! empty( $file_locations['local'] ) ) : ?>
													<div class="asenha-backup-location">
														<span class="asenha-backup-location-label">
															<?php esc_html_e( 'Local', 'admin-site-enhancements' ); ?>
														</span>
														<span class="asenha-backup-location-actions">
															<?php if ( ! $restore_disabled ) : ?>
																<details class="asenha-multipart-download asenha-chain-action-popup">
																	<summary class="button button-small button-primary">
																		<?php esc_html_e( 'Choose Restore Point', 'admin-site-enhancements' ); ?>
																	</summary>
																	<ul class="asenha-multipart-parts-list asenha-chain-action-popup-list">
																		<li class="asenha-chain-action-popup-item">
																			<span class="asenha-chain-action-popup-meta">
																				<span class="asenha-chain-action-popup-title"><?php esc_html_e( 'Baseline', 'admin-site-enhancements' ); ?></span>
																				<span class="asenha-chain-action-popup-date"><?php echo esc_html( isset( $file['modified_human'] ) ? (string) $file['modified_human'] : '-' ); ?></span>
																			</span>
																			<button type="button" class="button button-small button-primary asenha-chain-action-popup-action asenha-select-restore-backup"
																				data-filename="<?php echo esc_attr( $file['filename'] ); ?>"
																				data-type="<?php echo esc_attr( isset( $file['type'] ) ? (string) $file['type'] : 'full' ); ?>"
																				data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																				data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																				<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
																			</button>
																		</li>
																		<?php $popup_incremental_index = 0; ?>
																		<?php foreach ( $incrementals as $popup_incremental ) : ?>
																			<?php
																			if ( ! is_array( $popup_incremental ) || empty( $popup_incremental['filename'] ) ) {
																				continue;
																			}
																			$popup_incremental_locations = isset( $popup_incremental['locations'] ) && is_array( $popup_incremental['locations'] ) ? $popup_incremental['locations'] : array( 'local' => true );
																			if ( empty( $popup_incremental_locations['local'] ) ) {
																				continue;
																			}
																			$popup_incremental_index++;
																			$popup_incremental_type = isset( $popup_incremental['type'] ) ? (string) $popup_incremental['type'] : ( isset( $file['type'] ) ? (string) $file['type'] : 'full' );
																			?>
																			<li class="asenha-chain-action-popup-item">
																				<span class="asenha-chain-action-popup-meta">
																					<span class="asenha-chain-action-popup-title">
																						<?php
																						printf(
																							/* translators: %d: incremental sequence number in chain */
																							esc_html__( 'Incremental #%d', 'admin-site-enhancements' ),
																							absint( $popup_incremental_index )
																						);
																						?>
																					</span>
																					<span class="asenha-chain-action-popup-date"><?php echo esc_html( isset( $popup_incremental['modified_human'] ) ? (string) $popup_incremental['modified_human'] : '-' ); ?></span>
																				</span>
																				<button type="button" class="button button-small button-primary asenha-chain-action-popup-action asenha-select-restore-backup"
																					data-filename="<?php echo esc_attr( $popup_incremental['filename'] ); ?>"
																					data-type="<?php echo esc_attr( $popup_incremental_type ); ?>"
																					data-archive-passphrase-required="<?php echo ( ! empty( $popup_incremental['archive_passphrase_required'] ) || ! empty( $popup_incremental['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																					data-is-encrypted-archive="<?php echo ! empty( $popup_incremental['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																					<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
																				</button>
																			</li>
																		<?php endforeach; ?>
																	</ul>
																</details>
															<?php else : ?>
																<button type="button" class="button button-small button-primary asenha-select-restore-backup"
																	data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																	data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>"
																	<?php if ( $restore_disabled ) : ?>
																		disabled="disabled" aria-disabled="true" title="<?php echo esc_attr( $restore_disabled_title ); ?>"
																	<?php endif; ?>
																>
																	<?php esc_html_e( 'Choose Restore Point', 'admin-site-enhancements' ); ?>
																</button>
															<?php endif; ?>
														</span>
													</div>
												<?php endif; ?>

												<?php foreach ( array_keys( $file_locations ) as $location_id ) : ?>
													<?php
													$location_id = sanitize_text_field( (string) $location_id );
													if ( '' === $location_id || 'local' === $location_id ) {
														continue;
													}

													$remote_label = __( 'Remote location', 'admin-site-enhancements' );
													if ( isset( $remote_by_id[ $location_id ] ) && is_array( $remote_by_id[ $location_id ] ) ) {
														$r      = $remote_by_id[ $location_id ];
														$rtitle = isset( $r['title'] ) ? (string) $r['title'] : '';
														$remote_label = $this->format_archive_remote_location_label(
															isset( $r['type'] ) ? (string) $r['type'] : 'sftp',
															$rtitle
														);
													}
													?>
													<div class="asenha-backup-location">
														<span class="asenha-backup-location-label">
															<?php echo esc_html( $remote_label ); ?>
														</span>
														<span class="asenha-backup-location-actions">
															<?php if ( ! $restore_disabled ) : ?>
																<details class="asenha-multipart-download asenha-chain-action-popup">
																	<summary class="button button-small button-primary">
																		<?php esc_html_e( 'Choose Restore Point', 'admin-site-enhancements' ); ?>
																	</summary>
																	<ul class="asenha-multipart-parts-list asenha-chain-action-popup-list">
																		<li class="asenha-chain-action-popup-item">
																			<span class="asenha-chain-action-popup-meta">
																				<span class="asenha-chain-action-popup-title"><?php esc_html_e( 'Baseline', 'admin-site-enhancements' ); ?></span>
																				<span class="asenha-chain-action-popup-date"><?php echo esc_html( isset( $file['modified_human'] ) ? (string) $file['modified_human'] : '-' ); ?></span>
																			</span>
																			<button type="button" class="button button-small button-primary asenha-chain-action-popup-action asenha-select-restore-backup"
																				data-location-id="<?php echo esc_attr( $location_id ); ?>"
																				data-filename="<?php echo esc_attr( $file['filename'] ); ?>"
																				data-type="<?php echo esc_attr( isset( $file['type'] ) ? (string) $file['type'] : 'full' ); ?>"
																				data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																				data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																				<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
																			</button>
																		</li>
																		<?php $popup_incremental_index = 0; ?>
																		<?php foreach ( $incrementals as $popup_incremental ) : ?>
																			<?php
																			if ( ! is_array( $popup_incremental ) || empty( $popup_incremental['filename'] ) ) {
																				continue;
																			}
																			$popup_incremental_locations = isset( $popup_incremental['locations'] ) && is_array( $popup_incremental['locations'] ) ? $popup_incremental['locations'] : array();
																			if ( empty( $popup_incremental_locations[ $location_id ] ) ) {
																				continue;
																			}
																			$popup_incremental_index++;
																			$popup_incremental_type = isset( $popup_incremental['type'] ) ? (string) $popup_incremental['type'] : ( isset( $file['type'] ) ? (string) $file['type'] : 'full' );
																			?>
																			<li class="asenha-chain-action-popup-item">
																				<span class="asenha-chain-action-popup-meta">
																					<span class="asenha-chain-action-popup-title">
																						<?php
																						printf(
																							/* translators: %d: incremental sequence number in chain */
																							esc_html__( 'Incremental #%d', 'admin-site-enhancements' ),
																							absint( $popup_incremental_index )
																						);
																						?>
																					</span>
																					<span class="asenha-chain-action-popup-date"><?php echo esc_html( isset( $popup_incremental['modified_human'] ) ? (string) $popup_incremental['modified_human'] : '-' ); ?></span>
																				</span>
																				<button type="button" class="button button-small button-primary asenha-chain-action-popup-action asenha-select-restore-backup"
																					data-location-id="<?php echo esc_attr( $location_id ); ?>"
																					data-filename="<?php echo esc_attr( $popup_incremental['filename'] ); ?>"
																					data-type="<?php echo esc_attr( $popup_incremental_type ); ?>"
																					data-archive-passphrase-required="<?php echo ( ! empty( $popup_incremental['archive_passphrase_required'] ) || ! empty( $popup_incremental['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																					data-is-encrypted-archive="<?php echo ! empty( $popup_incremental['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																					<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
																				</button>
																			</li>
																		<?php endforeach; ?>
																	</ul>
																</details>
															<?php else : ?>
																<button type="button" class="button button-small button-primary asenha-select-restore-backup"
																	data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																	data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>"
																	<?php if ( $restore_disabled ) : ?>
																		disabled="disabled" aria-disabled="true" title="<?php echo esc_attr( $restore_disabled_title ); ?>"
																	<?php endif; ?>
																	data-location-id="<?php echo esc_attr( $location_id ); ?>">
																	<?php esc_html_e( 'Choose Restore Point', 'admin-site-enhancements' ); ?>
																</button>
															<?php endif; ?>
														</span>
													</div>
												<?php endforeach; ?>
													</div>
												</div>
											</details>
										</td>
									</tr>
									<?php if ( ! empty( $incrementals ) ) : ?>
										<?php $incrementals_summary = $this->get_incrementals_summary_label( $incrementals, 'local' ); ?>
										<tr class="asenha-chain-incrementals-row asenha-chain-incrementals-row-restore <?php echo esc_attr( $stripe_class ); ?>">
											<td colspan="5">
												<div class="asenha-chain-incrementals-grid asenha-chain-incrementals-grid-restore">
													<div class="asenha-chain-incrementals-spacer" aria-hidden="true"></div>
													<details class="asenha-chain-incrementals">
														<summary><?php echo esc_html( $incrementals_summary ); ?></summary>
														<div class="asenha-chain-incrementals-body">
															<table class="widefat fixed asenha-chain-incrementals-table asenha-chain-incrementals-table-archives">
																<colgroup>
																	<col class="asenha-inc-col-filename" />
																	<col class="asenha-inc-col-size" />
																	<col class="asenha-inc-col-date" />
																	<col class="asenha-inc-col-locations" />
																</colgroup>
																<thead class="screen-reader-text">
																	<tr>
																		<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
																		<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
																		<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
																		<th class="column-locations"><?php esc_html_e( 'Locations', 'admin-site-enhancements' ); ?></th>
																	</tr>
																</thead>
																<tbody>
																	<?php foreach ( $incrementals as $inc ) : ?>
																		<?php
																		if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
																			continue;
																		}
																		$inc_type             = isset( $inc['type'] ) ? (string) $inc['type'] : ( isset( $file['type'] ) ? (string) $file['type'] : 'full' );
																		$inc_row_summary_meta = $this->get_incremental_row_summary_meta( $inc, 'local' );
																		$inc_basename_ok      = ! empty( $inc['restore_basename_matches_site'] )
																			? (bool) $inc['restore_basename_matches_site']
																			: $this->helper->restore_backup_basename_matches_current_site( $inc['filename'] );
																		?>
																		<tr class="<?php echo $inc_basename_ok ? '' : 'asenha-restore-archive-basename-foreign'; ?>" data-type="<?php echo esc_attr( $inc_type ); ?>" data-filename="<?php echo esc_attr( $inc['filename'] ); ?>" data-size-bytes="<?php echo esc_attr( (string) $inc_row_summary_meta['size_bytes'] ); ?>" data-modified-ts="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_ts'] ); ?>" data-modified-human="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_human'] ); ?>" data-locations="<?php echo esc_attr( implode( ',', (array) $inc_row_summary_meta['locations'] ) ); ?>" data-restore-basename-matches-site="<?php echo $inc_basename_ok ? '1' : '0'; ?>" data-archive-passphrase-required="<?php echo ( ! empty( $inc['archive_passphrase_required'] ) || ! empty( $inc['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>" data-is-encrypted-archive="<?php echo ! empty( $inc['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																			<td class="column-filename">
																				<?php
																				$this->render_archive_filename_column_content(
																					$inc,
																					array(
																						'note_context' => 'local',
																						'show_notes'   => false,
																					)
																				);
																				?>
																			</td>
																			<td class="column-size"><?php echo esc_html( isset( $inc['size_human'] ) ? (string) $inc['size_human'] : '' ); ?></td>
																			<td class="column-date"><?php echo esc_html( isset( $inc['modified_human'] ) ? (string) $inc['modified_human'] : '' ); ?></td>
																			<td class="column-locations">
																				<?php
																				$file_locations = isset( $inc['locations'] ) && is_array( $inc['locations'] ) ? $inc['locations'] : array( 'local' => true );
																				$location_type_labels = $this->get_location_type_labels_for_display( $file_locations, $remote_by_id );
																				$locations_summary    = ! empty( $location_type_labels ) ? implode( ', ', $location_type_labels ) : '-';
																				?>
																				<details class="asenha-backup-locations-toggle">
																					<summary class="asenha-backup-locations-summary">
																						<span class="asenha-backup-locations-summary-text"><?php echo esc_html( $locations_summary ); ?></span>
																					</summary>
																					<div class="asenha-backup-locations-detail">
																						<div class="asenha-backup-locations">
																					<?php if ( ! empty( $file_locations['local'] ) ) : ?>
																						<div class="asenha-backup-location">
																							<span class="asenha-backup-location-label">
																								<?php esc_html_e( 'Local', 'admin-site-enhancements' ); ?>
																							</span>
																							<span class="asenha-backup-location-actions">
																								<button type="button"
																									class="button button-small button-primary asenha-select-restore-backup"
																									data-filename="<?php echo esc_attr( $inc['filename'] ); ?>"
																									data-type="<?php echo esc_attr( $inc_type ); ?>"
																									data-archive-passphrase-required="<?php echo ( ! empty( $inc['archive_passphrase_required'] ) || ! empty( $inc['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																									data-is-encrypted-archive="<?php echo ! empty( $inc['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																									<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
																								</button>
																							</span>
																						</div>
																					<?php endif; ?>

																					<?php foreach ( array_keys( $file_locations ) as $location_id ) : ?>
																						<?php
																						$location_id = sanitize_text_field( (string) $location_id );
																						if ( '' === $location_id || 'local' === $location_id ) {
																							continue;
																						}

																						$remote_label = __( 'Remote location', 'admin-site-enhancements' );
																						if ( isset( $remote_by_id[ $location_id ] ) && is_array( $remote_by_id[ $location_id ] ) ) {
																							$r      = $remote_by_id[ $location_id ];
																							$rtitle = isset( $r['title'] ) ? (string) $r['title'] : '';
																							$remote_label = $this->format_archive_remote_location_label(
																								isset( $r['type'] ) ? (string) $r['type'] : 'sftp',
																								$rtitle
																							);
																						}
																						?>
																						<div class="asenha-backup-location">
																							<span class="asenha-backup-location-label">
																								<?php echo esc_html( $remote_label ); ?>
																							</span>
																							<span class="asenha-backup-location-actions">
																								<button type="button"
																									class="button button-small button-primary asenha-select-restore-backup"
																									data-location-id="<?php echo esc_attr( $location_id ); ?>"
																									data-filename="<?php echo esc_attr( $inc['filename'] ); ?>"
																									data-type="<?php echo esc_attr( $inc_type ); ?>"
																									data-archive-passphrase-required="<?php echo ( ! empty( $inc['archive_passphrase_required'] ) || ! empty( $inc['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																									data-is-encrypted-archive="<?php echo ! empty( $inc['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																									<?php esc_html_e( 'Restore', 'admin-site-enhancements' ); ?>
																								</button>
																							</span>
																						</div>
																					<?php endforeach; ?>
																						</div>
																					</div>
																				</details>
																			</td>
																		</tr>
																	<?php endforeach; ?>
																</tbody>
															</table>
														</div>
													</details>
												</div>
											</td>
										</tr>
									<?php endif; ?>
									<?php $chain_index++; ?>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>

				<!-- Restore Progress -->
				<div class="asenha-restore-progress" style="display: none;">
					<div class="asenha-progress-wrapper">
						<!-- Circular Progress Indicator with Time -->
						<div class="asenha-progress-indicator">
							<div class="asenha-circular-progress">
								<svg viewBox="0 0 36 36">
									<path class="asenha-circle-bg" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
									<path class="asenha-circle-progress" stroke-dasharray="0, 100" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
								</svg>
								<span class="asenha-progress-percent">0%</span>
							</div>
							<div class="asenha-progress-time">
								<div class="asenha-time-elapsed">
									<span class="asenha-time-label"><?php esc_html_e( 'Elapsed:', 'admin-site-enhancements' ); ?></span>
									<span class="asenha-time-value">0s</span>
								</div>
								<div class="asenha-time-remaining">
									<span class="asenha-time-label"><?php esc_html_e( 'Remaining:', 'admin-site-enhancements' ); ?></span>
									<span class="asenha-time-value">--</span>
								</div>
							</div>
						</div>
						<!-- Checklist -->
						<div class="asenha-progress-checklist">
							<!-- Checkpoints will be populated by JavaScript based on restore options -->
						</div>
					</div>
				</div>
			</div>

			<!-- Emergency Restore Script Toggle Link -->
			<div class="asenha-restore-script-toggle">
				<a href="#" id="asenha-show-restore-script">
					<?php esc_html_e( 'Emergency restore script', 'admin-site-enhancements' ); ?> <span class="asenha-restore-script-toggle-arrow">&#9660;</span>
				</a>
			</div>

			<!-- Emergency Restore Script Section (hidden by default) -->
			<div class="asenha-backup-section asenha-restore-script-section" style="display: none;">
				<h3><?php esc_html_e( 'Emergency Restore Script', 'admin-site-enhancements' ); ?></h3>
				<p class="description">
					<?php esc_html_e( 'A standalone PHP script that can restore your site when the WordPress admin is inaccessible. Upload / install the script to your WordPress root folder and access it via browser.', 'admin-site-enhancements' ); ?>
				</p>
				<div class="asenha-restore-script-notice">
					<span class="dashicons dashicons-warning"></span>
					<span><?php esc_html_e( 'Important: Delete / uninstall the restore script after use for security.', 'admin-site-enhancements' ); ?></span>
				</div>
				<div class="asenha-restore-script-actions">
					<button type="button" class="button" id="asenha-download-restore-script">
						<?php esc_html_e( 'Download Restore Script', 'admin-site-enhancements' ); ?>
					</button>
					<button type="button" class="button" id="asenha-install-restore-script" style="<?php echo $restore_script_installed ? 'display: none;' : 'display: inline-flex;'; ?>">
						<?php esc_html_e( 'Install Restore Script', 'admin-site-enhancements' ); ?>
					</button>
					<a class="button" id="asenha-access-restore-script" href="<?php echo esc_url( $restore_script_url ); ?>" target="_blank" rel="noopener noreferrer" style="<?php echo $restore_script_installed ? 'display: inline-flex;' : 'display: none;'; ?>">
						<?php esc_html_e( 'Access Restore Script', 'admin-site-enhancements' ); ?>
					</a>
					<button type="button" class="button" id="asenha-uninstall-restore-script" data-filename="<?php echo esc_attr( $restore_script_filename ); ?>" style="<?php echo $restore_script_installed ? 'display: inline-flex;' : 'display: none;'; ?>">
						<?php esc_html_e( 'Uninstall Restore Script', 'admin-site-enhancements' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Migration tab
	 */
	private function render_migration_tab() {
		$server_info = $this->helper->get_server_info();
		$backup_files = $this->helper->get_backup_files();
		// Filter to only include imported full backup archives (uploaded from another site)
		$full_backup_files = array_values( array_filter( $backup_files, function( $file ) {
			return 'full' === $file['type'] && 'imported' === $file['source'];
		} ) );
		$full_backup_files = $this->enrich_archive_rows_with_local_encryption_meta(
			$full_backup_files,
			(string) $this->helper->get_backup_directory()
		);
		$full_backup_files = $this->enrich_archive_rows_with_notes( $full_backup_files, 'local' );
		?>
		<div class="asenha-migration-tab">
			<div class="asenha-backup-section">
				<h2><?php esc_html_e( 'Site Migration', 'admin-site-enhancements' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Transfer your site directly to another location or import a full backup archive from another site.', 'admin-site-enhancements' ); ?></p>

				<?php if ( $server_info['is_localhost'] ) : ?>
					<div class="notice notice-info inline">
						<p><?php esc_html_e( 'Direct site-to-site transfer is not available on localhost. Use a full backup archive to migrate your site.', 'admin-site-enhancements' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( ! $server_info['is_localhost'] ) : ?>
				<!-- Direct Transfer Section (moved to top) -->
				<div class="asenha-migration-direct">
					<h3><?php esc_html_e( 'Direct Site-to-Site Transfer', 'admin-site-enhancements' ); ?></h3>
					<p><?php esc_html_e( 'Transfer directly between two sites without downloading/uploading files.', 'admin-site-enhancements' ); ?></p>
					
					<div class="asenha-direct-transfer-options">
						<div class="asenha-transfer-send">
							<h4><?php esc_html_e( 'Send to Another Site', 'admin-site-enhancements' ); ?></h4>
							<p><?php esc_html_e( 'Generate a transfer key to send this site to another WordPress installation.', 'admin-site-enhancements' ); ?></p>
							
							<button type="button" class="button" id="asenha-generate-transfer-key">
								<?php esc_html_e( 'Generate Transfer Key', 'admin-site-enhancements' ); ?>
							</button>

							<div class="asenha-backup-template-picker asenha-transfer-template-picker" id="asenha-transfer-template-picker" style="display:none;">
								<div class="asenha-template-picker-dynamic">
									<!-- Template picker (template selector) will be populated by JavaScript -->
								</div>

								<div class="asenha-transfer-send-options">
									<label for="asenha-transfer-multipart-enabled">
										<input type="checkbox" id="asenha-transfer-multipart-enabled" value="1" />
										<?php esc_html_e( 'Split large transfers', 'admin-site-enhancements' ); ?>
									</label>
									<select id="asenha-transfer-multipart-part-bytes" disabled>
										<option value="<?php echo esc_attr( 10 * 1024 * 1024 ); ?>"><?php esc_html_e( '10 MB parts', 'admin-site-enhancements' ); ?></option>
										<option value="<?php echo esc_attr( 100 * 1024 * 1024 ); ?>"><?php esc_html_e( '100 MB parts', 'admin-site-enhancements' ); ?></option>
										<option value="<?php echo esc_attr( 256 * 1024 * 1024 ); ?>" selected><?php esc_html_e( '256 MB parts', 'admin-site-enhancements' ); ?></option>
										<option value="<?php echo esc_attr( 512 * 1024 * 1024 ); ?>"><?php esc_html_e( '512 MB parts', 'admin-site-enhancements' ); ?></option>
									</select>
									<p class="description asenha-transfer-multipart-description">
										<?php esc_html_e( 'When enabled, large transfer packages will be stored as multiple part files plus a small metadata file for transfer to the other site.', 'admin-site-enhancements' ); ?>
									</p>

									<label for="asenha-transfer-archive-encryption-enabled">
										<input type="checkbox" id="asenha-transfer-archive-encryption-enabled" value="1" checked />
										<?php esc_html_e( 'Encrypt transfer package archive (AES-256)', 'admin-site-enhancements' ); ?>
									</label>
									<div class="asenha-transfer-archive-encryption-fields" id="asenha-transfer-archive-encryption-fields" style="display:none;">
										<div class="asenha-archive-passphrase-row">
											<label class="screen-reader-text" for="asenha-transfer-archive-passphrase">
												<?php esc_html_e( 'Archive passphrase', 'admin-site-enhancements' ); ?>
											</label>
											<input type="password" id="asenha-transfer-archive-passphrase" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="<?php esc_attr_e( 'Archive passphrase', 'admin-site-enhancements' ); ?>">

											<label class="screen-reader-text" for="asenha-transfer-archive-passphrase-confirm">
												<?php esc_html_e( 'Confirm passphrase', 'admin-site-enhancements' ); ?>
											</label>
											<input type="password" id="asenha-transfer-archive-passphrase-confirm" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="<?php esc_attr_e( 'Confirm passphrase', 'admin-site-enhancements' ); ?>">
										</div>
										<p class="description">
											<?php esc_html_e( 'Use this passphrase on the destination site when receiving this transfer.', 'admin-site-enhancements' ); ?>
										</p>
									</div>
								</div>

								<div class="asenha-template-picker-actions">
									<!-- Transfer template picker actions (Generate Transfer Key Now + Cancel) will be populated by JavaScript -->
								</div>
							</div>
														
							<!-- Transfer Key Display (hidden by default) -->
							<div class="asenha-transfer-key-display" style="display: none;">
								<div class="asenha-transfer-key-box">
									<input type="text" id="asenha-generated-transfer-key" class="large-text" readonly>
									<button type="button" class="button" id="asenha-copy-transfer-key">
										<?php esc_html_e( 'Copy', 'admin-site-enhancements' ); ?>
									</button>
								</div>
								<p class="description asenha-transfer-key-expiry">
									<?php esc_html_e( 'Key expires in:', 'admin-site-enhancements' ); ?>
									<span class="asenha-expiry-countdown">60:00</span>
								</p>
							</div>
						</div>
						
						<div class="asenha-transfer-receive">
							<h4><?php esc_html_e( 'Receive from Another Site', 'admin-site-enhancements' ); ?></h4>
							<p><?php esc_html_e( 'Enter a transfer key from the source site to receive the data.', 'admin-site-enhancements' ); ?></p>
							<div class="asenha-transfer-receive-input">
								<input type="text" id="asenha-transfer-key-input" class="regular-text" placeholder="<?php esc_attr_e( 'Paste transfer key here', 'admin-site-enhancements' ); ?>">
								<button type="button" class="button button-primary" id="asenha-start-transfer">
									<?php esc_html_e( 'Connect & Transfer', 'admin-site-enhancements' ); ?>
								</button>
							</div>
							<div class="asenha-transfer-receive-passphrase asenha-transfer-receive-passphrase-hidden">
								<label for="asenha-transfer-receive-archive-passphrase"><?php esc_html_e( 'Archive passphrase', 'admin-site-enhancements' ); ?></label>
								<input type="password" id="asenha-transfer-receive-archive-passphrase" class="regular-text" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Enter passphrase', 'admin-site-enhancements' ); ?>">
							</div>
							
							<!-- Connection Status -->
							<div class="asenha-transfer-connection-status" style="display: none;">
								<span class="spinner is-active"></span>
								<span class="asenha-connection-message"><?php esc_html_e( 'Connecting', 'admin-site-enhancements' ); ?></span>
							</div>
						</div>
					</div>

					<!-- Transfer Progress -->
					<div class="asenha-transfer-progress" style="display: none;">
						<div class="asenha-progress-wrapper">
							<div class="asenha-progress-indicator">
								<div class="asenha-circular-progress">
									<svg viewBox="0 0 36 36">
										<path class="asenha-circle-bg" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
										<path class="asenha-circle-progress" stroke-dasharray="0, 100" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
									</svg>
									<span class="asenha-progress-percent">0%</span>
								</div>
								<div class="asenha-progress-time">
									<div class="asenha-time-elapsed">
										<span class="asenha-time-label"><?php esc_html_e( 'Elapsed:', 'admin-site-enhancements' ); ?></span>
										<span class="asenha-time-value">0s</span>
									</div>
									<div class="asenha-time-remaining">
										<span class="asenha-time-label"><?php esc_html_e( 'Remaining:', 'admin-site-enhancements' ); ?></span>
										<span class="asenha-time-value">--</span>
									</div>
								</div>
							</div>
							<div class="asenha-progress-checklist"></div>
						</div>
						<button type="button" class="button" id="asenha-cancel-transfer">
							<?php esc_html_e( 'Cancel Transfer', 'admin-site-enhancements' ); ?>
						</button>
					</div>
				</div>
				<?php endif; ?>

				<!-- Import Section -->
				<div class="asenha-migration-import">
					<h3><?php esc_html_e( 'Import Full Backup Archive', 'admin-site-enhancements' ); ?></h3>
					<p><?php esc_html_e( 'Upload or transfer a full backup archive from another WordPress site or select from existing uploads.', 'admin-site-enhancements' ); ?></p>
					
					<!-- Upload Package -->
					<div class="asenha-import-upload-section">
						<div class="asenha-import-actions-row">
							<button type="button" class="button asenha-toggle-upload-section" id="asenha-show-import-dropzone">
								<?php esc_html_e( 'Upload Full Backup Archive', 'admin-site-enhancements' ); ?>
							</button>

							<button type="button" class="button" id="asenha-show-import-url-transfer">
								<?php esc_html_e( 'Transfer Full Backup Archive from URL', 'admin-site-enhancements' ); ?>
							</button>
						</div>

						<div class="asenha-import-url-transfer-wrapper" style="display: none;">
							<p class="description">
								<?php esc_html_e( 'Paste the full backup archive URL (copied from the source site’s “Copy URL” button). The archive will be downloaded to this site and added to the list below.', 'admin-site-enhancements' ); ?>
							</p>
							<div class="asenha-import-url-transfer-controls">
								<label class="screen-reader-text" for="asenha-import-url-transfer-input">
									<?php esc_html_e( 'Full backup archive URL', 'admin-site-enhancements' ); ?>
								</label>
								<input type="text"
									id="asenha-import-url-transfer-input"
									class="regular-text"
									placeholder="https://example.com/.../backup.zip (or .../backup.zip.parts.json, or asenha-sftp://...)"
									autocomplete="off"
									inputmode="text">
								<button type="button" class="button button-primary" id="asenha-start-import-url-transfer">
									<?php esc_html_e( 'Transfer', 'admin-site-enhancements' ); ?>
								</button>
							</div>
							<div class="asenha-upload-progress asenha-import-url-transfer-progress" style="display: none;">
								<div class="asenha-progress-bar">
									<div class="asenha-progress-fill" style="width: 0%;"></div>
								</div>
								<span class="asenha-upload-message"><?php esc_html_e( 'Downloading', 'admin-site-enhancements' ); ?></span>
							</div>
						</div>

						<div class="asenha-import-dropzone-wrapper" style="display: none;">
							<div class="asenha-upload-dropzone" id="asenha-import-dropzone">
								<span class="dashicons dashicons-upload"></span>
								<p><?php esc_html_e( 'Drag and drop a full backup ZIP, or all multi-part files (parts + .parts.json) here, or click to select', 'admin-site-enhancements' ); ?></p>
								<p class="description asenha-import-multipart-tip">
									<?php esc_html_e( 'Tip: If your file picker hides .part files, switch the file type filter to “All files”.', 'admin-site-enhancements' ); ?>
								</p>
								<input type="file" id="asenha-import-upload" multiple accept=".zip,.json" style="display: none;">
								<button type="button" class="button" id="asenha-select-import-file"><?php esc_html_e( 'Select file(s)', 'admin-site-enhancements' ); ?></button>
							</div>
							<div class="asenha-upload-progress" style="display: none;">
								<div class="asenha-progress-bar">
									<div class="asenha-progress-fill" style="width: 0%;"></div>
								</div>
								<span class="asenha-upload-message"><?php esc_html_e( 'Uploading', 'admin-site-enhancements' ); ?></span>
							</div>
						</div>
					</div>

					<!-- Full Backup Archives Table -->
					<div class="asenha-full-backup-archives-section">
						<div class="asenha-full-backup-archives-header">
							<h4><?php esc_html_e( 'Imported Backup Archives', 'admin-site-enhancements' ); ?></h4>
							<?php if ( ! empty( $full_backup_files ) ) : ?>
								<a href="#" class="asenha-toggle-all-notes"
									data-expand-label="<?php echo esc_attr__( 'Expand Notes', 'admin-site-enhancements' ); ?>"
									data-collapse-label="<?php echo esc_attr__( 'Collapse Notes', 'admin-site-enhancements' ); ?>">
									<?php esc_html_e( 'Expand Notes', 'admin-site-enhancements' ); ?>
								</a>
							<?php endif; ?>
						</div>
						<?php if ( empty( $full_backup_files ) ) : ?>
							<p class="asenha-no-backups"><?php esc_html_e( 'No imported backup archives found. Upload a full backup archive from another site.', 'admin-site-enhancements' ); ?></p>
						<?php else : ?>
							<?php
							$chains = $this->group_archives_into_chains(
								$full_backup_files,
								array(
									'backup_dir'            => (string) $this->helper->get_backup_directory(),
									'allow_manifest_probe'  => true,
								)
							);
							?>
							<table class="wp-list-table widefat fixed striped asenha-full-backup-archives-list">
								<thead>
									<tr>
										<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
										<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
										<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
										<th class="column-actions"><?php esc_html_e( 'Actions', 'admin-site-enhancements' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php $chain_index = 0; ?>
									<?php foreach ( $chains as $chain ) : ?>
										<?php
										$file         = isset( $chain['base'] ) && is_array( $chain['base'] ) ? $chain['base'] : array();
										$incrementals = isset( $chain['incrementals'] ) && is_array( $chain['incrementals'] ) ? $chain['incrementals'] : array();
										$base_role    = isset( $chain['base_role'] ) ? (string) $chain['base_role'] : 'baseline';
										$stripe_class = ( 0 === ( $chain_index % 2 ) ) ? 'asenha-chain-stripe-odd' : 'asenha-chain-stripe-even';
										$import_disabled = in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true );
										$import_disabled_title = $import_disabled
											? __( 'This archive cannot be imported because the baseline or an earlier incremental is missing.', 'admin-site-enhancements' )
											: '';
										if ( empty( $file ) || empty( $file['filename'] ) ) {
											continue;
										}
										?>
										<tr class="asenha-chain-base-row <?php echo esc_attr( $stripe_class ); ?>" data-filename="<?php echo esc_attr( $file['filename'] ); ?>" 
											data-size="<?php echo esc_attr( $file['size_human'] ); ?>" 
											data-date="<?php echo esc_attr( $file['modified_human'] ); ?>"
											data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
											data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>">
											<td class="column-filename">
												<?php
												$this->render_archive_filename_column_content(
													$file,
													array(
														'note_context' => 'local',
														'show_notes'   => ( 'baseline' === $base_role ),
													)
												);
												?>
												<div class="asenha-chain-sub-label">
													<?php if ( in_array( $base_role, array( 'incremental_orphan', 'broken_incremental' ), true ) ) : ?>
														<?php echo esc_html( ! empty( $chain['broken_reason'] ) ? (string) $chain['broken_reason'] : __( 'Incremental', 'admin-site-enhancements' ) ); ?>
													<?php else : ?>
														<?php esc_html_e( '(Base)', 'admin-site-enhancements' ); ?>
													<?php endif; ?>
												</div>
											</td>
											<td class="column-size"><?php echo esc_html( $file['size_human'] ); ?></td>
											<td class="column-date"><?php echo esc_html( $file['modified_human'] ); ?></td>
											<td class="column-actions">
												<?php if ( ! $import_disabled && ! empty( $incrementals ) ) : ?>
													<details class="asenha-multipart-download asenha-chain-action-popup">
														<summary class="button button-small button-primary">
															<?php esc_html_e( 'Import Site', 'admin-site-enhancements' ); ?>
														</summary>
														<ul class="asenha-multipart-parts-list asenha-chain-action-popup-list">
															<li class="asenha-chain-action-popup-item">
																<span class="asenha-chain-action-popup-meta">
																	<span class="asenha-chain-action-popup-title"><?php esc_html_e( 'Baseline', 'admin-site-enhancements' ); ?></span>
																	<span class="asenha-chain-action-popup-date"><?php echo esc_html( isset( $file['modified_human'] ) ? (string) $file['modified_human'] : '-' ); ?></span>
																</span>
																<button type="button" class="button button-small button-primary asenha-chain-action-popup-action asenha-import-site-btn"
																		data-filename="<?php echo esc_attr( $file['filename'] ); ?>"
																		data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																		data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																	<?php esc_html_e( 'Import Site', 'admin-site-enhancements' ); ?>
																</button>
															</li>
															<?php $popup_incremental_index = 0; ?>
															<?php foreach ( $incrementals as $popup_incremental ) : ?>
																<?php
																if ( ! is_array( $popup_incremental ) || empty( $popup_incremental['filename'] ) ) {
																	continue;
																}
																$popup_incremental_index++;
																?>
																<li class="asenha-chain-action-popup-item">
																	<span class="asenha-chain-action-popup-meta">
																		<span class="asenha-chain-action-popup-title">
																			<?php
																			printf(
																				/* translators: %d: incremental sequence number in chain */
																				esc_html__( 'Incremental #%d', 'admin-site-enhancements' ),
																				absint( $popup_incremental_index )
																			);
																			?>
																		</span>
																		<span class="asenha-chain-action-popup-date"><?php echo esc_html( isset( $popup_incremental['modified_human'] ) ? (string) $popup_incremental['modified_human'] : '-' ); ?></span>
																	</span>
																	<button type="button" class="button button-small button-primary asenha-chain-action-popup-action asenha-import-site-btn"
																			data-filename="<?php echo esc_attr( $popup_incremental['filename'] ); ?>"
																			data-archive-passphrase-required="<?php echo ( ! empty( $popup_incremental['archive_passphrase_required'] ) || ! empty( $popup_incremental['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																			data-is-encrypted-archive="<?php echo ! empty( $popup_incremental['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																		<?php esc_html_e( 'Import Site', 'admin-site-enhancements' ); ?>
																	</button>
																</li>
															<?php endforeach; ?>
														</ul>
													</details>
												<?php else : ?>
													<button type="button" class="button button-small button-primary asenha-import-site-btn" 
															<?php if ( $import_disabled ) : ?>
																disabled="disabled" aria-disabled="true" title="<?php echo esc_attr( $import_disabled_title ); ?>"
															<?php endif; ?>
															data-filename="<?php echo esc_attr( $file['filename'] ); ?>"
															data-archive-passphrase-required="<?php echo ( ! empty( $file['archive_passphrase_required'] ) || ! empty( $file['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
															data-is-encrypted-archive="<?php echo ! empty( $file['is_encrypted_archive'] ) ? '1' : '0'; ?>">
														<?php esc_html_e( 'Import Site', 'admin-site-enhancements' ); ?>
													</button>
												<?php endif; ?>
												<button type="button" class="button button-small asenha-delete-backup" 
														data-filename="<?php echo esc_attr( $file['filename'] ); ?>">
													<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
												</button>
											</td>
										</tr>
										<?php if ( ! empty( $incrementals ) ) : ?>
											<?php $incrementals_summary = $this->get_incrementals_summary_label( $incrementals, 'local' ); ?>
											<tr class="asenha-chain-incrementals-row asenha-chain-incrementals-row-migration <?php echo esc_attr( $stripe_class ); ?>">
												<td colspan="4">
													<div class="asenha-chain-incrementals-grid asenha-chain-incrementals-grid-migration">
														<details class="asenha-chain-incrementals">
															<summary><?php echo esc_html( $incrementals_summary ); ?></summary>
															<div class="asenha-chain-incrementals-body">
																<table class="widefat fixed asenha-chain-incrementals-table asenha-chain-incrementals-table-migration">
																	<colgroup>
																		<col class="asenha-inc-col-filename" />
																		<col class="asenha-inc-col-size" />
																		<col class="asenha-inc-col-date" />
																		<col class="asenha-inc-col-actions" />
																	</colgroup>
																	<thead class="screen-reader-text">
																		<tr>
																			<th class="column-filename"><?php esc_html_e( 'Filename', 'admin-site-enhancements' ); ?></th>
																			<th class="column-size"><?php esc_html_e( 'Size', 'admin-site-enhancements' ); ?></th>
																			<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
																			<th class="column-actions"><?php esc_html_e( 'Actions', 'admin-site-enhancements' ); ?></th>
																		</tr>
																	</thead>
																	<tbody>
																		<?php foreach ( $incrementals as $inc ) : ?>
																			<?php
																			if ( ! is_array( $inc ) || empty( $inc['filename'] ) ) {
																				continue;
																			}
																			$inc_row_summary_meta = $this->get_incremental_row_summary_meta( $inc, 'local' );
																			?>
																			<tr data-filename="<?php echo esc_attr( $inc['filename'] ); ?>" data-size-bytes="<?php echo esc_attr( (string) $inc_row_summary_meta['size_bytes'] ); ?>" data-modified-ts="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_ts'] ); ?>" data-modified-human="<?php echo esc_attr( (string) $inc_row_summary_meta['modified_human'] ); ?>" data-locations="<?php echo esc_attr( implode( ',', (array) $inc_row_summary_meta['locations'] ) ); ?>" data-archive-passphrase-required="<?php echo ( ! empty( $inc['archive_passphrase_required'] ) || ! empty( $inc['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>" data-is-encrypted-archive="<?php echo ! empty( $inc['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																				<td class="column-filename">
																					<?php
																					$this->render_archive_filename_column_content(
																						$inc,
																						array(
																							'note_context' => 'local',
																							'show_notes'   => false,
																						)
																					);
																					?>
																					<div class="asenha-chain-sub-label">
																						<?php esc_html_e( 'Incremental', 'admin-site-enhancements' ); ?>
																					</div>
																				</td>
																				<td class="column-size"><?php echo esc_html( isset( $inc['size_human'] ) ? (string) $inc['size_human'] : '' ); ?></td>
																				<td class="column-date"><?php echo esc_html( isset( $inc['modified_human'] ) ? (string) $inc['modified_human'] : '' ); ?></td>
																				<td class="column-actions">
																					<button type="button" class="button button-small button-primary asenha-import-site-btn"
																							data-filename="<?php echo esc_attr( $inc['filename'] ); ?>"
																							data-archive-passphrase-required="<?php echo ( ! empty( $inc['archive_passphrase_required'] ) || ! empty( $inc['archive_encryption_enabled'] ) ) ? '1' : '0'; ?>"
																							data-is-encrypted-archive="<?php echo ! empty( $inc['is_encrypted_archive'] ) ? '1' : '0'; ?>">
																						<?php esc_html_e( 'Import Site', 'admin-site-enhancements' ); ?>
																					</button>
																					<button type="button" class="button button-small asenha-delete-backup"
																							data-filename="<?php echo esc_attr( $inc['filename'] ); ?>">
																						<?php esc_html_e( 'Delete', 'admin-site-enhancements' ); ?>
																					</button>
																				</td>
																			</tr>
																		<?php endforeach; ?>
																	</tbody>
																</table>
															</div>
														</details>
													</div>
												</td>
											</tr>
										<?php endif; ?>
										<?php $chain_index++; ?>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</div>

					<!-- Package Info (shown after package is selected/uploaded) -->
					<div class="asenha-package-info" style="display: none;">
						<h4><?php esc_html_e( 'Archive Information', 'admin-site-enhancements' ); ?></h4>
						<table class="asenha-package-info-table">
							<tr>
								<th><?php esc_html_e( 'WordPress Version:', 'admin-site-enhancements' ); ?></th>
								<td class="asenha-package-wp-version">-</td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Created:', 'admin-site-enhancements' ); ?></th>
								<td class="asenha-package-created">-</td>
							</tr>
						</table>

						<!-- Search and Replace Configuration -->
						<div class="asenha-search-replace-config">
							<h4><?php esc_html_e( 'Search and Replace', 'admin-site-enhancements' ); ?></h4>
							<p class="description"><?php esc_html_e( 'URLs and paths are auto-detected from the package.', 'admin-site-enhancements' ); ?></p>
							
							<table class="form-table asenha-search-replace-table">
								<tr class="asenha-search-replace-pair-row">
									<td colspan="2">
										<div class="asenha-search-replace-pair">
											<div class="asenha-search-replace-field">
												<label for="asenha-migration-old-url"><?php esc_html_e( 'Old URL', 'admin-site-enhancements' ); ?></label>
												<input type="text" id="asenha-migration-old-url" class="regular-text" placeholder="https://old-site.com" readonly="readonly">
												<p class="description"><?php esc_html_e( 'The original site URL from the backup archive.', 'admin-site-enhancements' ); ?></p>
											</div>
											<div class="asenha-search-replace-field">
												<label for="asenha-migration-new-url"><?php esc_html_e( 'New URL', 'admin-site-enhancements' ); ?></label>
												<input type="text" id="asenha-migration-new-url" class="regular-text" value="<?php echo esc_attr( get_site_url() ); ?>" readonly="readonly">
												<p class="description"><?php esc_html_e( 'The URL of this site (usually auto-filled).', 'admin-site-enhancements' ); ?></p>
											</div>
										</div>
									</td>
								</tr>
								<tr class="asenha-search-replace-pair-row">
									<td colspan="2">
										<div class="asenha-search-replace-pair">
											<div class="asenha-search-replace-field">
												<label for="asenha-migration-old-path"><?php esc_html_e( 'Old path', 'admin-site-enhancements' ); ?></label>
												<input type="text" id="asenha-migration-old-path" class="regular-text" placeholder="/var/www/html/" readonly="readonly">
												<p class="description"><?php esc_html_e( 'The original WordPress root path (ABSPATH) from the backup archive.', 'admin-site-enhancements' ); ?></p>
											</div>
											<div class="asenha-search-replace-field">
												<label for="asenha-migration-new-path"><?php esc_html_e( 'New path', 'admin-site-enhancements' ); ?></label>
												<input type="text" id="asenha-migration-new-path" class="regular-text" value="<?php echo esc_attr( ABSPATH ); ?>" readonly="readonly">
												<p class="description"><?php esc_html_e( 'The WordPress root path (ABSPATH) of this site (usually auto-filled).', 'admin-site-enhancements' ); ?></p>
											</div>
										</div>
									</td>
								</tr>
								<tr class="asenha-migration-archive-passphrase-field" style="display: none;">
									<td colspan="2">
										<div class="asenha-search-replace-field">
											<label for="asenha-migration-archive-passphrase"><?php esc_html_e( 'Archive passphrase', 'admin-site-enhancements' ); ?></label>
											<input type="password" id="asenha-migration-archive-passphrase" class="regular-text" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Enter archive passphrase', 'admin-site-enhancements' ); ?>">
										</div>
									</td>
								</tr>
							</table>
						</div>

						<!-- Start Migration Button -->
						<div class="asenha-import-actions">
							<button type="button" class="button button-primary" id="asenha-start-migration">
								<?php esc_html_e( 'Start Migration', 'admin-site-enhancements' ); ?>
							</button>
							<button type="button" class="button" id="asenha-cancel-migration-setup">
								<?php esc_html_e( 'Cancel', 'admin-site-enhancements' ); ?>
							</button>
						</div>
					</div>

					<!-- Migration Progress -->
					<div class="asenha-migration-progress" style="display: none;">
						<div class="asenha-progress-wrapper">
							<div class="asenha-progress-indicator">
								<div class="asenha-circular-progress">
									<svg viewBox="0 0 36 36">
										<path class="asenha-circle-bg" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
										<path class="asenha-circle-progress" stroke-dasharray="0, 100" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"/>
									</svg>
									<span class="asenha-progress-percent">0%</span>
								</div>
								<div class="asenha-progress-time">
									<div class="asenha-time-elapsed">
										<span class="asenha-time-label"><?php esc_html_e( 'Elapsed:', 'admin-site-enhancements' ); ?></span>
										<span class="asenha-time-value">0s</span>
									</div>
									<div class="asenha-time-remaining">
										<span class="asenha-time-label"><?php esc_html_e( 'Remaining:', 'admin-site-enhancements' ); ?></span>
										<span class="asenha-time-value">--</span>
									</div>
								</div>
							</div>
							<div class="asenha-progress-checklist"></div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Sync tab
	 *
	 * Provides push/pull sync operations between two WordPress sites.
	 *
	 * @since 8.7.0
	 */
	private function render_sync_tab() {
		$sync     = new ASENHA_Site_Backup_Sync();
		$settings = $sync->get_settings();
		$connection_info = $sync->get_connection_info();
		?>
		<div class="asenha-sync-tab">
			<div class="asenha-backup-section">
				<h2><?php esc_html_e( 'Site Sync', 'admin-site-enhancements' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Push or pull database and files directly between two WordPress sites without creating intermediate archives.', 'admin-site-enhancements' ); ?></p>
			</div>

			<!-- Permissions -->
			<div class="asenha-backup-section asenha-sync-permissions-section">
				<div class="asenha-sync-permissions">
					<h4><?php esc_html_e( 'Permissions', 'admin-site-enhancements' ); ?></h4>
					<p class="description"><?php esc_html_e( 'Control what remote sites can do when they connect to this site.', 'admin-site-enhancements' ); ?></p>

					<label class="asenha-sync-permission-toggle">
						<input type="checkbox" id="asenha-sync-allow-pull" value="1" <?php checked( $settings['allow_pull'] ); ?> />
						<?php esc_html_e( 'Allow Pull', 'admin-site-enhancements' ); ?>
						<span class="description"><?php esc_html_e( '(Remote sites can pull data from this site)', 'admin-site-enhancements' ); ?></span>
					</label>

					<label class="asenha-sync-permission-toggle">
						<input type="checkbox" id="asenha-sync-allow-push" value="1" <?php checked( $settings['allow_push'] ); ?> />
						<?php esc_html_e( 'Allow Push', 'admin-site-enhancements' ); ?>
						<span class="description"><?php esc_html_e( '(Remote sites can push data to this site)', 'admin-site-enhancements' ); ?></span>
					</label>

					<button type="button" class="button" id="asenha-sync-save-permissions">
						<?php esc_html_e( 'Save Permissions', 'admin-site-enhancements' ); ?>
					</button>
				</div>
			</div>

			<div class="asenha-sync-connection-columns">
				<!-- Connect to Remote Site Section -->
				<div class="asenha-backup-section asenha-sync-remote-section">
					<h3><?php esc_html_e( 'Connect to Remote Site', 'admin-site-enhancements' ); ?></h3>
					<p class="description" id="asenha-sync-connect-helper-description"><?php esc_html_e( 'Paste the connection info from the remote site to establish a connection.', 'admin-site-enhancements' ); ?></p>

					<div class="asenha-sync-remote-connect">
						<textarea id="asenha-sync-remote-connection-info" class="large-text" rows="2" placeholder="<?php esc_attr_e( 'Paste connection info from the remote site here...', 'admin-site-enhancements' ); ?>"></textarea>
						<div class="asenha-sync-remote-connect-actions" id="asenha-sync-remote-connect-actions">
							<button type="button" class="button button-primary" id="asenha-sync-connect">
								<?php esc_html_e( 'Connect', 'admin-site-enhancements' ); ?>
							</button>
							<span class="spinner" id="asenha-sync-connect-spinner"></span>
						</div>
					</div>

					<!-- Remote site info (shown after connection) -->
					<div class="asenha-sync-remote-info" id="asenha-sync-remote-info" style="display:none;">
						<div class="asenha-sync-remote-info-line">
							<p class="asenha-sync-remote-summary" id="asenha-sync-remote-summary">-</p>
							<button type="button" class="button" id="asenha-sync-disconnect">
								<?php esc_html_e( 'Disconnect', 'admin-site-enhancements' ); ?>
							</button>
						</div>
					</div>
				</div>

				<!-- Connection Info Section -->
				<div class="asenha-backup-section asenha-sync-connection-section">
					<h3><?php esc_html_e( 'This Site\'s Connection Info', 'admin-site-enhancements' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Share this connection info with the other site to allow it to connect.', 'admin-site-enhancements' ); ?></p>

					<div class="asenha-sync-connection-info-box">
						<textarea id="asenha-sync-local-connection-info" class="large-text" rows="2" readonly><?php echo esc_textarea( $connection_info ); ?></textarea>
						<div class="asenha-sync-connection-actions">
							<button type="button" class="button" id="asenha-sync-copy-connection-info">
								<?php esc_html_e( 'Copy', 'admin-site-enhancements' ); ?>
							</button>
							<button type="button" class="button" id="asenha-sync-regenerate-key">
								<?php esc_html_e( 'Regenerate Key', 'admin-site-enhancements' ); ?>
							</button>
						</div>
					</div>
				</div>
			</div>

			<!-- Sync Operation Section (shown after connection) -->
			<div class="asenha-backup-section asenha-sync-operation-section" id="asenha-sync-operation-section" style="display:none;">
				<h3><?php esc_html_e( 'Sync Operation', 'admin-site-enhancements' ); ?></h3>

				<!-- Direction -->
				<div class="asenha-sync-direction">
					<h4><?php esc_html_e( 'Direction', 'admin-site-enhancements' ); ?></h4>
					<label class="asenha-sync-direction-option">
						<input type="radio" name="asenha_sync_direction" value="pull" checked />
						<strong><?php esc_html_e( 'Pull', 'admin-site-enhancements' ); ?></strong>
						<span class="description"><?php esc_html_e( '(Replace local data with remote data)', 'admin-site-enhancements' ); ?></span>
						<span class="asenha-sync-direction-disallowed" id="asenha-sync-direction-pull-disallowed" style="display:none;"></span>
					</label>
					<label class="asenha-sync-direction-option">
						<input type="radio" name="asenha_sync_direction" value="push" />
						<strong><?php esc_html_e( 'Push', 'admin-site-enhancements' ); ?></strong>
						<span class="description"><?php esc_html_e( '(Replace remote data with local data)', 'admin-site-enhancements' ); ?></span>
						<span class="asenha-sync-direction-disallowed" id="asenha-sync-direction-push-disallowed" style="display:none;"></span>
					</label>
				</div>

				<!-- What to Sync -->
				<div class="asenha-sync-components">
					<h4><?php esc_html_e( 'What to Sync', 'admin-site-enhancements' ); ?></h4>

					<div class="asenha-sync-mode">
						<label class="asenha-sync-mode-option">
							<input type="radio" name="asenha_sync_mode" value="components" />
							<strong><?php esc_html_e( 'Site components', 'admin-site-enhancements' ); ?></strong>
						</label>

						<div id="asenha-sync-components-panel" style="display:none;">
						<label class="asenha-sync-component" id="asenha-sync-database-label">
							<input type="checkbox" id="asenha-sync-database" value="1" />
							<?php esc_html_e( 'Database', 'admin-site-enhancements' ); ?>
						</label>
						<div class="asenha-sync-sub-options" id="asenha-sync-db-options" style="display:none;">
							<h5 id="asenha-sync-asenha-db-tables-heading" class="asenha-sync-subsection-heading">
								<?php esc_html_e( 'Tables', 'admin-site-enhancements' ); ?>
							</h5>
							<select id="asenha-sync-db-tables-mode" name="asenha_sync_db_tables" class="asenha-sync-scope-select" aria-labelledby="asenha-sync-db-tables-heading">
								<option value="all" selected><?php esc_html_e( 'All tables', 'admin-site-enhancements' ); ?></option>
								<option value="selected"><?php esc_html_e( 'Selected tables only', 'admin-site-enhancements' ); ?></option>
							</select>
							<div class="asenha-sync-table-selector" id="asenha-sync-table-selector" style="display:none;">
								<p class="description"><?php esc_html_e( 'Table list will be loaded after connecting.', 'admin-site-enhancements' ); ?></p>
							</div>
							<!-- Find & Replace -->
							<div class="asenha-sync-find-replace asenha-sync-collapsible-section" id="asenha-sync-find-replace" style="display:none;">
								<h4>
									<a href="#" id="asenha-sync-toggle-find-replace" class="asenha-sync-toggle-link">
										<?php esc_html_e( 'Find & Replace', 'admin-site-enhancements' ); ?> <span class="asenha-sync-toggle-arrow">&#9660;</span>
									</a>
								</h4>
								<div id="asenha-sync-find-replace-options" class="asenha-sync-collapsible-content" style="display:none;">
									<p class="description"><?php esc_html_e( 'URL and path replacements are auto-detected. You can add custom pairs below.', 'admin-site-enhancements' ); ?></p>
									<div id="asenha-sync-replace-pairs">
										<!-- Auto-populated by JavaScript after connection -->
									</div>
									<button type="button" class="button" id="asenha-sync-add-replace-pair">
										<?php esc_html_e( 'Add Custom Pair', 'admin-site-enhancements' ); ?>
									</button>
								</div>
							</div>

							<!-- Options to Preserve -->
							<div class="asenha-sync-preserve-options asenha-sync-collapsible-section" id="asenha-sync-preserve-options" style="display:none;">
								<h4>
									<a href="#" id="asenha-sync-toggle-preserve-options" class="asenha-sync-toggle-link">
										<?php esc_html_e( 'Options to Preserve', 'admin-site-enhancements' ); ?> <span class="asenha-sync-toggle-arrow">&#9660;</span>
									</a>
								</h4>
								<div id="asenha-sync-preserve-options-content" class="asenha-sync-collapsible-content" style="display:none;">
									<p class="description"><?php esc_html_e( 'These options will be preserved on the destination site after sync. They will not be overwritten by the source site options.', 'admin-site-enhancements' ); ?></p>
									<label>
										<input type="checkbox" name="asenha_sync_preserve[]" value="active_plugins" />
										<?php esc_html_e( 'Active plugins', 'admin-site-enhancements' ); ?>
									</label>
									<label>
										<input type="checkbox" name="asenha_sync_preserve[]" value="stylesheet" />
										<?php esc_html_e( 'Active theme (stylesheet + template)', 'admin-site-enhancements' ); ?>
									</label>
									<label>
										<input type="checkbox" name="asenha_sync_preserve[]" value="<?php echo esc_attr( ASENHA_SLUG_U ); ?>" />
										<?php esc_html_e( 'ASE settings (module toggles + module configuration)', 'admin-site-enhancements' ); ?>
									</label>
								</div>
							</div>
						</div>

						<label class="asenha-sync-component" id="asenha-sync-media-label">
							<input type="checkbox" id="asenha-sync-media" value="1" />
							<?php esc_html_e( 'Media Library', 'admin-site-enhancements' ); ?>
						</label>
						<div class="asenha-sync-sub-options" id="asenha-sync-media-options" style="display:none;">
							<select id="asenha-sync-media-mode" name="asenha_sync_media_filter" class="asenha-sync-scope-select" aria-labelledby="asenha-sync-media-label">
								<option value="all" selected><?php esc_html_e( 'All media files', 'admin-site-enhancements' ); ?></option>
								<option value="new"><?php esc_html_e( 'Only new and updated files', 'admin-site-enhancements' ); ?></option>
							</select>
							<div class="sync-register-media-attachments-row">
								<label class="sync-register-media-attachments" for="asenha-sync-register-media-attachments">
									<input type="checkbox" id="asenha-sync-register-media-attachments" value="1" />
									<?php esc_html_e( 'Register transferred files in Media Library', 'admin-site-enhancements' ); ?>
								</label>
								<span class="asenha-sync-register-media-tooltip-wrap">
									<button
										type="button"
										class="asenha-sync-register-media-tooltip-toggle"
										aria-label="<?php esc_attr_e( 'More information about media registration requirements', 'admin-site-enhancements' ); ?>"
										aria-describedby="asenha-sync-register-media-tooltip-content"
									>
										<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
									</button>
									<span class="asenha-sync-register-media-tooltip-content" id="asenha-sync-register-media-tooltip-content" role="tooltip">
										<?php esc_html_e( 'Without database sync scope, will reuse source attachment records when available (title, caption, alt text, and metadata). Registration is required when the posts and postmeta tables are included in database sync scope.', 'admin-site-enhancements' ); ?>
									</span>
								</span>
							</div>
						</div>

						<label class="asenha-sync-component" id="asenha-sync-themes-label">
							<input type="checkbox" id="asenha-sync-themes" value="1" />
							<?php esc_html_e( 'Themes', 'admin-site-enhancements' ); ?>
						</label>
						<div class="asenha-sync-sub-options" id="asenha-sync-themes-options" style="display:none;">
							<select id="asenha-sync-themes-mode" name="asenha_sync_themes_filter" class="asenha-sync-scope-select" aria-labelledby="asenha-sync-themes-label">
								<option value="all" selected><?php esc_html_e( 'All themes', 'admin-site-enhancements' ); ?></option>
								<option value="active"><?php esc_html_e( 'Active theme only', 'admin-site-enhancements' ); ?></option>
								<option value="selected"><?php esc_html_e( 'Selected themes only', 'admin-site-enhancements' ); ?></option>
							</select>
							<div class="asenha-sync-item-selector" id="asenha-sync-theme-selector" style="display:none;">
								<p class="description"><?php esc_html_e( 'Theme list will be loaded after connecting.', 'admin-site-enhancements' ); ?></p>
							</div>
						</div>

						<label class="asenha-sync-component" id="asenha-sync-plugins-label">
							<input type="checkbox" id="asenha-sync-plugins" value="1" />
							<?php esc_html_e( 'Plugins', 'admin-site-enhancements' ); ?>
						</label>
						<div class="asenha-sync-sub-options" id="asenha-sync-plugins-options" style="display:none;">
							<select id="asenha-sync-plugins-mode" name="asenha_sync_plugins_filter" class="asenha-sync-scope-select" aria-labelledby="asenha-sync-plugins-label">
								<option value="all" selected><?php esc_html_e( 'All plugins', 'admin-site-enhancements' ); ?></option>
								<option value="active"><?php esc_html_e( 'Active plugins only', 'admin-site-enhancements' ); ?></option>
								<option value="selected"><?php esc_html_e( 'Selected plugins only', 'admin-site-enhancements' ); ?></option>
								<option value="except"><?php esc_html_e( 'All plugins except selected', 'admin-site-enhancements' ); ?></option>
							</select>
							<div class="asenha-sync-item-selector" id="asenha-sync-plugin-selector" style="display:none;">
								<p class="description"><?php esc_html_e( 'Plugin list will be loaded after connecting.', 'admin-site-enhancements' ); ?></p>
							</div>
						</div>

						<label class="asenha-sync-component" id="asenha-sync-other-wp-content-label">
							<input type="checkbox" id="asenha-sync-other-wp-content" value="1" />
							<?php esc_html_e( 'Other Files in wp-content', 'admin-site-enhancements' ); ?>
						</label>
						<div class="asenha-sync-sub-options" id="asenha-sync-other-wp-content-options" style="display:none;">
							<select id="asenha-sync-other-wp-content-mode" name="asenha_sync_other_wp_content_filter" class="asenha-sync-scope-select" aria-labelledby="asenha-sync-other-wp-content-label">
								<option value="all" selected><?php esc_html_e( 'All files', 'admin-site-enhancements' ); ?></option>
								<option value="manual"><?php esc_html_e( 'Selected files only', 'admin-site-enhancements' ); ?></option>
							</select>
							<div class="asenha-sync-item-selector" id="asenha-sync-other-wp-content-selector" style="display:none;">
								<div class="asenha-sync-wp-content-tree" id="asenha-sync-other-wp-content-tree"></div>
							</div>
						</div>
						</div><!-- #asenha-sync-components-panel -->

						<label class="asenha-sync-mode-option">
							<input type="radio" name="asenha_sync_mode" value="posts" />
							<strong><?php esc_html_e( 'Posts', 'admin-site-enhancements' ); ?></strong>
							<span class="description"><?php esc_html_e( '(Sync posts and the data they use)', 'admin-site-enhancements' ); ?></span>
						</label>

						<div class="asenha-sync-sub-options asenha-sync-posts-options" id="asenha-sync-posts-options" style="display:none;">
							<p class="description"><?php esc_html_e( 'Select one or more provider-defined post types. Related configurations, terms, custom fields, revisions, and used media are included automatically.', 'admin-site-enhancements' ); ?></p>
							<div class="asenha-sync-posts-provider-selector" id="asenha-sync-posts-provider-selector-wrap" style="display:none;">
								<label for="asenha-sync-posts-provider"><strong><?php esc_html_e( 'Posts provider', 'admin-site-enhancements' ); ?></strong></label>
								<select id="asenha-sync-posts-provider" name="asenha_sync_posts_provider"></select>
							</div>
							<div class="asenha-sync-posts-selector" id="asenha-sync-posts-selector" aria-live="polite">
								<p class="description"><?php esc_html_e( 'The source post types will be loaded after connecting.', 'admin-site-enhancements' ); ?></p>
							</div>
							<div class="asenha-sync-posts-preview" id="asenha-sync-posts-preview" aria-live="polite" style="display:none;">
								<p class="asenha-sync-posts-selected-types" id="asenha-sync-posts-selected-types"></p>
								<div class="asenha-sync-posts-preview-content"></div>
							</div>
							<fieldset class="asenha-sync-posts-destination" id="asenha-sync-posts-destination" style="display:none;">
								<legend><?php esc_html_e( 'After this sync, posts of the selected types on the destination will', 'admin-site-enhancements' ); ?></legend>
								<label class="asenha-sync-posts-destination-option">
									<input type="radio" name="asenha_sync_posts_destination_mode" value="replace" checked />
									<strong><?php esc_html_e( 'Match the source exactly. Posts found only on the destination are removed.', 'admin-site-enhancements' ); ?></strong>
								</label>
								<label class="asenha-sync-posts-destination-option">
									<input type="radio" name="asenha_sync_posts_destination_mode" value="keep" />
									<strong><?php esc_html_e( 'Remain in place when they exist only on the destination, while posts from the source are added or updated.', 'admin-site-enhancements' ); ?></strong>
								</label>
							</fieldset>
							<div class="asenha-sync-posts-author" id="asenha-sync-posts-author" style="display:none;">
								<label for="asenha-sync-posts-author-select"><strong><?php esc_html_e( 'Assign these posts to an author on the destination', 'admin-site-enhancements' ); ?></strong></label>
								<div class="asenha-sync-posts-author-control">
									<select id="asenha-sync-posts-author-select" class="asenha-sync-posts-author-select" name="asenha_sync_posts_destination_author">
										<option value=""></option>
									</select>
								</div>
							</div>
						</div>
					</div>
				</div>

				<!-- Exclusion Patterns -->
				<div class="asenha-sync-exclusions asenha-sync-collapsible-section" id="asenha-sync-exclusions" style="display:none;">
					<h4>
						<a href="#" id="asenha-sync-toggle-exclusions" class="asenha-sync-toggle-link">
							<?php esc_html_e( 'File Exclusion Patterns', 'admin-site-enhancements' ); ?> <span class="asenha-sync-toggle-arrow">&#9660;</span>
						</a>
					</h4>
					<div id="asenha-sync-exclusions-options" class="asenha-sync-collapsible-content" style="display:none;">
						<p class="description"><?php esc_html_e( 'One pattern per line. Supports .gitignore-style patterns.', 'admin-site-enhancements' ); ?></p>
						<textarea id="asenha-sync-exclusion-patterns" class="large-text" rows="4" placeholder="node_modules/&#10;.git/&#10;*.log"></textarea>
					</div>
				</div>

				<!-- Advanced Options -->
				<div class="asenha-sync-advanced">
					<h4>
						<a href="#" id="asenha-sync-toggle-advanced" class="asenha-sync-toggle-link"><?php esc_html_e( 'Advanced Options', 'admin-site-enhancements' ); ?> <span class="asenha-sync-toggle-arrow">&#9660;</span></a>
					</h4>
					<div id="asenha-sync-advanced-options" style="display:none;">
						<label>
							<input type="checkbox" id="asenha-sync-compatibility-mode" value="1" checked />
							<?php esc_html_e( 'Compatibility mode', 'admin-site-enhancements' ); ?>
							<span class="description"><?php esc_html_e( '(Reduce plugin loading during sync for better performance)', 'admin-site-enhancements' ); ?></span>
						</label>
						<label id="asenha-sync-delete-orphaned-label">
							<input type="checkbox" id="asenha-sync-delete-orphaned" value="1" />
							<?php esc_html_e( 'Delete orphaned files', 'admin-site-enhancements' ); ?>
							<span class="description"><?php esc_html_e( '(Remove files on destination that don\'t exist on source)', 'admin-site-enhancements' ); ?></span>
						</label>
					</div>
				</div>

				<!-- Action Buttons -->
				<div class="asenha-sync-actions">
					<button type="button" class="button button-primary button-hero" id="asenha-sync-start">
						<?php esc_html_e( 'Start Sync', 'admin-site-enhancements' ); ?>
					</button>
					<button type="button" class="button" id="asenha-sync-cancel" style="display:none;">
						<?php esc_html_e( 'Cancel', 'admin-site-enhancements' ); ?>
					</button>
				</div>

				<!-- Progress Section -->
				<div class="asenha-sync-progress" id="asenha-sync-progress" style="display:none;">
					<h4><?php esc_html_e( 'Sync Progress', 'admin-site-enhancements' ); ?></h4>
					<div class="asenha-sync-progress-bar-container">
						<div class="asenha-sync-progress-bar" id="asenha-sync-progress-bar">
							<span class="asenha-sync-progress-pct" id="asenha-sync-progress-pct">0%</span>
						</div>
					</div>
					<div class="asenha-sync-progress-meta">
						<p class="asenha-sync-progress-message" id="asenha-sync-progress-message"><?php esc_html_e( 'Initializing...', 'admin-site-enhancements' ); ?></p>
						<p class="asenha-sync-progress-time" id="asenha-sync-progress-time"></p>
					</div>
					<div class="asenha-sync-progress-details" id="asenha-sync-progress-details"></div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Clean Up tab
	 *
	 * @since 8.7.0
	 */
	private function render_cleanup_tab() {
		?>
		<div class="asenha-cleanup-tab">
			<div class="asenha-backup-section">
				<h2><?php esc_html_e( 'Clean Up', 'admin-site-enhancements' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Scan for leftover artifacts from backup, restore, migration, transfer and sync operations. You can delete artifacts individually, by operation group, or delete all artifacts. Valid backup archives are not deleted; invalid/corrupt related archives can be removed.', 'admin-site-enhancements' ); ?>
				</p>

				<div class="asenha-cleanup-actions">
					<button type="button" class="button button-primary" id="asenha-scan-cleanup-artifacts">
						<?php esc_html_e( 'Scan for artifacts', 'admin-site-enhancements' ); ?>
					</button>
					<button type="button" class="button" id="asenha-delete-all-cleanup-artifacts" disabled>
						<?php esc_html_e( 'Delete all artifacts', 'admin-site-enhancements' ); ?>
					</button>
					<span class="spinner" id="asenha-cleanup-scan-spinner" style="float:none; display:none;"></span>
				</div>

				<div class="asenha-cleanup-summary" id="asenha-cleanup-summary" style="display:none;"></div>

				<div class="asenha-cleanup-results" id="asenha-cleanup-results" style="display:none;">
					<!-- Results will be rendered by JavaScript -->
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Get allowed values for logs per-page selector.
	 *
	 * @return array<int>
	 */
	private function get_logs_per_page_options() {
		$options = array( 10, 25, 50, 100 );

		/**
		 * Filter logs per-page options in Backup and Migration > Logs.
		 *
		 * @param array<int> $options Allowed per-page values.
		 */
		$options = apply_filters( 'asenha_site_backup_logs_per_page_options', $options );

		if ( ! is_array( $options ) ) {
			$options = array( 10, 25, 50, 100 );
		}

		$options = array_map( 'absint', $options );
		$options = array_filter(
			$options,
			static function( $value ) {
				return $value > 0;
			}
		);
		$options = array_values( array_unique( $options ) );
		sort( $options, SORT_NUMERIC );

		if ( empty( $options ) ) {
			$options = array( 10 );
		}

		if ( ! in_array( 10, $options, true ) ) {
			$options[] = 10;
			sort( $options, SORT_NUMERIC );
		}

		return $options;
	}

	/**
	 * Resolve logs per-page value and persist selection per user.
	 *
	 * @param array<int> $allowed_values Allowed per-page values.
	 * @return int
	 */
	private function get_logs_per_page( $allowed_values ) {
		$default_per_page = 10;
		$user_id          = get_current_user_id();
		$saved_per_page   = $default_per_page;

		if ( $user_id > 0 ) {
			$user_value = absint( (string) get_user_meta( $user_id, 'asenha_site_backup_logs_per_page', true ) );
			if ( in_array( $user_value, $allowed_values, true ) ) {
				$saved_per_page = $user_value;
			}
		}

		$requested_per_page = isset( $_GET['log_per_page'] ) ? absint( wp_unslash( $_GET['log_per_page'] ) ) : 0;
		if ( in_array( $requested_per_page, $allowed_values, true ) ) {
			$saved_per_page = $requested_per_page;
			if ( $user_id > 0 ) {
				update_user_meta( $user_id, 'asenha_site_backup_logs_per_page', $saved_per_page );
			}
		}

		return $saved_per_page;
	}

	/**
	 * Allowed values for maximum log entries to retain (site-wide).
	 *
	 * @return array<int>
	 */
	private function get_log_max_entries_options() {
		return ASENHA_Site_Backup_Logger::get_log_max_entries_allowed_values();
	}

	/**
	 * Convert machine key to human-readable log label.
	 *
	 * @param string $value Raw operation/status key.
	 * @return string
	 */
	private function get_log_label( $value ) {
		$value = sanitize_key( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', $value ) );
	}

	/**
	 * Extract volatile sample details from a decoded log row.
	 *
	 * @param array<string,mixed> $log Log row.
	 * @return array<string,mixed>|null Sample context, or null when this log has no archive completeness diagnostics.
	 */
	private function get_log_volatile_sample_context( $log ) {
		if ( ! is_array( $log ) || ! isset( $log['details'] ) || ! is_array( $log['details'] ) ) {
			return null;
		}

		$details = $log['details'];
		$sample  = array();
		$has_context = false;

		if ( array_key_exists( 'volatile_sample', $details ) ) {
			$has_context = true;
			$sample = is_array( $details['volatile_sample'] ) ? array_values( $details['volatile_sample'] ) : array();
		}

		$counter_sources = array();
		if ( isset( $details['wp_error']['error_data'] ) && is_array( $details['wp_error']['error_data'] ) ) {
			$counter_sources[] = $details['wp_error']['error_data'];
		}
		if ( isset( $details['verify_counters'] ) && is_array( $details['verify_counters'] ) ) {
			$counter_sources[] = $details['verify_counters'];
		}

		foreach ( $counter_sources as $source ) {
			if (
				array_key_exists( 'volatile_sample', $source )
				|| array_key_exists( 'missing_file_count', $source )
				|| array_key_exists( 'failed_additions_count', $source )
				|| array_key_exists( 'skipped_lines_count', $source )
			) {
				$has_context = true;
				if ( empty( $sample ) && isset( $source['volatile_sample'] ) && is_array( $source['volatile_sample'] ) ) {
					$sample = array_values( $source['volatile_sample'] );
				}
			}
		}

		if ( ! $has_context ) {
			return null;
		}

		return array(
			'sample' => array_slice( $sample, 0, 20 ),
		);
	}

	/**
	 * Render the Logs tab affected file sample toggle for archive volatile samples.
	 *
	 * @param array<string,mixed> $log Log row.
	 * @return void
	 */
	private function render_log_structured_details_toggle( $log ) {
		$context = $this->get_log_volatile_sample_context( $log );
		if ( null === $context ) {
			return;
		}

		$sample = isset( $context['sample'] ) && is_array( $context['sample'] ) ? $context['sample'] : array();
		?>
		<details class="asenha-log-structured-details">
			<summary><?php esc_html_e( 'Affected file sample', 'admin-site-enhancements' ); ?></summary>
			<div class="asenha-log-structured-panel">
				<?php if ( empty( $sample ) ) : ?>
					<p class="asenha-log-structured-empty"><?php esc_html_e( 'No affected file sample was recorded for this log entry.', 'admin-site-enhancements' ); ?></p>
				<?php else : ?>
					<ol class="asenha-log-volatile-sample">
						<?php foreach ( $sample as $sample_entry ) : ?>
							<?php
							$kind       = is_array( $sample_entry ) && isset( $sample_entry['kind'] ) ? sanitize_key( (string) $sample_entry['kind'] ) : '';
							$relative   = is_array( $sample_entry ) && isset( $sample_entry['relative'] ) ? (string) $sample_entry['relative'] : '';
							$queue_line = is_array( $sample_entry ) && isset( $sample_entry['queue_line'] ) ? absint( $sample_entry['queue_line'] ) : 0;
							$reason     = is_array( $sample_entry ) && isset( $sample_entry['reason'] ) ? sanitize_key( (string) $sample_entry['reason'] ) : '';
							?>
							<li>
								<?php if ( '' !== $kind ) : ?>
									<span class="asenha-log-volatile-kind"><?php echo esc_html( $this->get_log_label( $kind ) ); ?></span>
								<?php endif; ?>
								<code><?php echo esc_html( $relative ); ?></code>
								<?php if ( $queue_line > 0 ) : ?>
									<span class="asenha-log-volatile-meta">
										<?php
										printf(
											/* translators: %d: archive queue line number. */
											esc_html__( 'Queue line %d', 'admin-site-enhancements' ),
											(int) $queue_line
										);
										?>
									</span>
								<?php endif; ?>
								<?php if ( '' !== $reason ) : ?>
									<span class="asenha-log-volatile-meta"><?php echo esc_html( $this->get_log_label( $reason ) ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Max seconds between adjacent consecutive "Policy schedule reconciled" rows (newer to older) to merge for display.
	 */
	private const POLICY_SCHEDULE_RECONCILED_LOG_MERGE_MAX_GAP_SECONDS = 600;

	/**
	 * Unix timestamp for a site-local MySQL datetime string (same interpretation as mysql2date()).
	 *
	 * @param string $mysql_datetime Value from backup log created_at.
	 * @return int|false
	 */
	private function get_log_mysql_datetime_unix( $mysql_datetime ) {
		$dt = date_create( (string) $mysql_datetime, wp_timezone() );
		return ( $dt instanceof DateTimeInterface ) ? $dt->getTimestamp() : false;
	}

	/**
	 * Merge consecutive display rows for "Policy schedule reconciled." when timestamps are close.
	 *
	 * @param array<int,array<string,mixed>> $logs Log rows from ASENHA_Site_Backup_Logger::get_logs().
	 * @return array<int,array<string,mixed>>
	 */
	private function merge_consecutive_policy_schedule_reconciled_logs( array $logs ) {
		if ( count( $logs ) < 2 ) {
			return $logs;
		}

		$merged = array();
		$n      = count( $logs );
		$i      = 0;

		while ( $i < $n ) {
			$row = $logs[ $i ];
			if ( ! $this->is_policy_schedule_reconciled_log_row( $row ) ) {
				$merged[] = $row;
				++$i;
				continue;
			}

			$run = array( $row );
			$j   = $i + 1;

			while ( $j < $n ) {
				$next = $logs[ $j ];
				if ( ! $this->is_policy_schedule_reconciled_log_row( $next ) ) {
					break;
				}

				$prev_ts = $this->get_log_mysql_datetime_unix( (string) $run[ count( $run ) - 1 ]['created_at'] );
				$next_ts = $this->get_log_mysql_datetime_unix( (string) $next['created_at'] );
				if ( false === $prev_ts || false === $next_ts ) {
					break;
				}

				$gap_seconds = $prev_ts - $next_ts;
				if ( $gap_seconds < 0 ) {
					break;
				}
				if ( $gap_seconds > self::POLICY_SCHEDULE_RECONCILED_LOG_MERGE_MAX_GAP_SECONDS ) {
					break;
				}

				$run[] = $next;
				++$j;
			}

			if ( 1 === count( $run ) ) {
				$merged[] = $run[0];
			} else {
				$merged[] = $this->build_merged_policy_schedule_reconciled_log_row( $run );
			}

			$i = $j;
		}

		return $merged;
	}

	/**
	 * Whether a log row is a mergeable "Policy schedule reconciled." entry.
	 *
	 * @param array<string,mixed> $row Log row.
	 * @return bool
	 */
	private function is_policy_schedule_reconciled_log_row( $row ) {
		if ( ! is_array( $row ) ) {
			return false;
		}

		$operation = isset( $row['operation'] ) ? sanitize_key( (string) $row['operation'] ) : '';
		$status    = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : '';
		if ( 'backup' !== $operation || 'info' !== $status ) {
			return false;
		}

		$message   = isset( $row['message'] ) ? (string) $row['message'] : '';
		$localized = __( 'Policy schedule reconciled.', 'admin-site-enhancements' );
		$english   = 'Policy schedule reconciled.';

		return ( $message === $localized || $message === $english );
	}

	/**
	 * Build one display row from a run of mergeable policy schedule logs (newest row first).
	 *
	 * @param array<int,array<string,mixed>> $run Merged run, newest first.
	 * @return array<string,mixed>
	 */
	private function build_merged_policy_schedule_reconciled_log_row( array $run ) {
		$first = $run[0];
		$count = count( $run );

		$unique_timestamps = array();
		foreach ( $run as $r ) {
			$ca = isset( $r['created_at'] ) ? (string) $r['created_at'] : '';
			if ( '' !== $ca ) {
				$unique_timestamps[ $ca ] = true;
			}
		}

		$keys = array_keys( $unique_timestamps );
		sort( $keys, SORT_STRING );

		$time_format = get_option( 'time_format' );

		$formatted_times = array();
		foreach ( $keys as $datetime ) {
			$formatted = mysql2date( $time_format, $datetime );
			if ( false === $formatted ) {
				continue;
			}
			$formatted_times[] = $formatted;
		}
		$formatted_times = array_values( array_unique( $formatted_times, SORT_REGULAR ) );

		// Same DB timestamp, or distinct seconds that still format identically (e.g. no seconds in time_format).
		if ( count( $formatted_times ) <= 1 ) {
			$note = sprintf(
				/* translators: %d: number of identical log entries. */
				_n( 'Note: %d time at the same timestamp.', 'Note: %d times at the same timestamp.', $count, 'admin-site-enhancements' ),
				$count
			);
		} else {
			// Pattern must start with %l or wp_sprintf_l returns the pattern unchanged (e.g. 'and' only).
			$list = wp_sprintf_l( '%l', $formatted_times );
			$note = sprintf(
				/* translators: 1: number of log entries, 2: localized list of times (e.g. "8:00 AM, 8:01 AM and 8:02 AM"). */
				__( 'Note: %1$d times at %2$s.', 'admin-site-enhancements' ),
				$count,
				$list
			);
		}

		$base_msg = isset( $first['message'] ) ? (string) $first['message'] : __( 'Policy schedule reconciled.', 'admin-site-enhancements' );
		$first['message'] = $base_msg . ' ' . $note;

		return $first;
	}

	/**
	 * Render Logs tab
	 */
	private function render_logs_tab() {
		$logger = new ASENHA_Site_Backup_Logger();

		$operation_options = $logger->get_distinct_operations();
		$status_options    = $logger->get_distinct_statuses();

		$selected_operation = isset( $_GET['log_operation'] ) ? sanitize_key( wp_unslash( $_GET['log_operation'] ) ) : '';
		$selected_status    = isset( $_GET['log_status'] ) ? sanitize_key( wp_unslash( $_GET['log_status'] ) ) : '';
		$search_message     = isset( $_GET['log_message'] ) ? sanitize_text_field( wp_unslash( $_GET['log_message'] ) ) : '';
		$search_message     = trim( $search_message );
		$paged              = isset( $_GET['log_paged'] ) ? max( 1, absint( wp_unslash( $_GET['log_paged'] ) ) ) : 1;

		if ( ! in_array( $selected_operation, $operation_options, true ) ) {
			$selected_operation = '';
		}
		if ( ! in_array( $selected_status, $status_options, true ) ) {
			$selected_status = '';
		}

		$per_page_options = $this->get_logs_per_page_options();
		$per_page         = $this->get_logs_per_page( $per_page_options );

		$log_max_entries_options = $this->get_log_max_entries_options();
		$log_max_entries         = $logger->get_stored_log_max_entries();

		$filters = array();
		if ( '' !== $selected_operation ) {
			$filters['operation'] = $selected_operation;
		}
		if ( '' !== $selected_status ) {
			$filters['status'] = $selected_status;
		}
		if ( '' !== $search_message ) {
			$filters['message'] = $search_message;
		}

		$total_logs  = $logger->get_logs_count( $filters );
		$total_pages = max( 1, (int) ceil( $total_logs / $per_page ) );
		if ( $paged > $total_pages ) {
			$paged = $total_pages;
		}
		$offset = ( $paged - 1 ) * $per_page;
		$logs   = $logger->get_logs( $per_page, $offset, $filters );

		// Merged rows are display-only; get_logs_count() and pagination totals still reflect raw DB rows.
		$logs = $this->merge_consecutive_policy_schedule_reconciled_logs( $logs );

		$base_query_args = array(
			'page'         => $this->page_slug,
			'tab'          => 'logs',
			'log_per_page' => $per_page,
		);
		if ( '' !== $selected_operation ) {
			$base_query_args['log_operation'] = $selected_operation;
		}
		if ( '' !== $selected_status ) {
			$base_query_args['log_status'] = $selected_status;
		}
		if ( '' !== $search_message ) {
			$base_query_args['log_message'] = $search_message;
		}

		$reset_url = admin_url( 'tools.php?page=' . $this->page_slug . '&tab=logs' );
		$item_text = sprintf(
			/* translators: %s: total logs count. */
			_n( '%s item', '%s items', $total_logs, 'admin-site-enhancements' ),
			number_format_i18n( $total_logs )
		);

		$pagination_links = array();
		if ( $total_pages > 1 ) {
			$pagination_links = paginate_links(
				array(
					'base'      => add_query_arg( array_merge( $base_query_args, array( 'log_paged' => '%#%' ) ), admin_url( 'tools.php' ) ),
					'format'    => '',
					'current'   => $paged,
					'total'     => $total_pages,
					'type'      => 'array',
					'mid_size'  => 1,
					'end_size'  => 1,
					'prev_text' => '&lsaquo;',
					'next_text' => '&rsaquo;',
				)
			);
		}
		?>
		<div class="asenha-logs-tab">
			<div class="asenha-backup-section">
				<div class="asenha-logs-heading-row">
					<div class="asenha-logs-heading-text">
						<h2><?php esc_html_e( 'Operation Logs', 'admin-site-enhancements' ); ?></h2>
						<p class="description"><?php esc_html_e( 'View the history of backup, restore, and migration operations.', 'admin-site-enhancements' ); ?></p>
					</div>
					<div class="asenha-logs-max-entries-field">
						<label for="asenha-log-max-entries"><?php esc_html_e( 'Maximum number of entries to keep', 'admin-site-enhancements' ); ?></label>
						<select
							id="asenha-log-max-entries"
							class="asenha-log-max-entries-select"
							data-asenha-log-max-prev="<?php echo esc_attr( (string) $log_max_entries ); ?>"
						>
							<?php foreach ( $log_max_entries_options as $max_option ) : ?>
								<option value="<?php echo esc_attr( (string) $max_option ); ?>" <?php selected( $log_max_entries, $max_option ); ?>>
									<?php echo esc_html( number_format_i18n( $max_option ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<div class="asenha-logs-toolbar">
					<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="asenha-logs-filters-form">
						<input type="hidden" name="page" value="<?php echo esc_attr( $this->page_slug ); ?>" />
						<input type="hidden" name="tab" value="logs" />
						<div class="asenha-logs-filters-row">
							<div class="asenha-logs-filter-field">
								<label for="asenha-log-operation-filter"><?php esc_html_e( 'Operation', 'admin-site-enhancements' ); ?></label>
								<select name="log_operation" id="asenha-log-operation-filter">
									<option value=""><?php esc_html_e( 'All operations', 'admin-site-enhancements' ); ?></option>
									<?php foreach ( $operation_options as $operation_option ) : ?>
										<option value="<?php echo esc_attr( $operation_option ); ?>" <?php selected( $selected_operation, $operation_option ); ?>>
											<?php echo esc_html( $this->get_log_label( $operation_option ) ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="asenha-logs-filter-field">
								<label for="asenha-log-status-filter"><?php esc_html_e( 'Status', 'admin-site-enhancements' ); ?></label>
								<select name="log_status" id="asenha-log-status-filter">
									<option value=""><?php esc_html_e( 'All statuses', 'admin-site-enhancements' ); ?></option>
									<?php foreach ( $status_options as $status_option ) : ?>
										<option value="<?php echo esc_attr( $status_option ); ?>" <?php selected( $selected_status, $status_option ); ?>>
											<?php echo esc_html( $this->get_log_label( $status_option ) ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="asenha-logs-filter-field asenha-logs-filter-field-search">
								<label for="asenha-log-message-filter"><?php esc_html_e( 'Message', 'admin-site-enhancements' ); ?></label>
								<input
									type="search"
									name="log_message"
									id="asenha-log-message-filter"
									value="<?php echo esc_attr( $search_message ); ?>"
									placeholder="<?php esc_attr_e( 'Search message...', 'admin-site-enhancements' ); ?>"
								/>
							</div>
							<div class="asenha-logs-filter-field">
								<label for="asenha-log-per-page"><?php esc_html_e( 'Entries per page', 'admin-site-enhancements' ); ?></label>
								<select name="log_per_page" id="asenha-log-per-page">
									<?php foreach ( $per_page_options as $per_page_option ) : ?>
										<option value="<?php echo esc_attr( $per_page_option ); ?>" <?php selected( $per_page, $per_page_option ); ?>>
											<?php echo esc_html( number_format_i18n( $per_page_option ) ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="asenha-logs-filter-actions">
								<button type="submit" class="button"><?php esc_html_e( 'Apply Filters', 'admin-site-enhancements' ); ?></button>
								<a href="<?php echo esc_url( $reset_url ); ?>" class="button"><?php esc_html_e( 'Reset', 'admin-site-enhancements' ); ?></a>
							</div>
						</div>
					</form>

					<div class="asenha-logs-actions">
						<button type="button" class="button" id="asenha-clear-logs">
							<?php esc_html_e( 'Clear Logs', 'admin-site-enhancements' ); ?>
						</button>
					</div>
				</div>

				<div class="asenha-logs-list-wrapper">
					<?php if ( empty( $logs ) ) : ?>
						<p class="asenha-no-logs"><?php esc_html_e( 'No logs found.', 'admin-site-enhancements' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped asenha-logs-list">
							<thead>
								<tr>
									<th class="column-date"><?php esc_html_e( 'Date', 'admin-site-enhancements' ); ?></th>
									<th class="column-operation"><?php esc_html_e( 'Operation', 'admin-site-enhancements' ); ?></th>
									<th class="column-status"><?php esc_html_e( 'Status', 'admin-site-enhancements' ); ?></th>
									<th class="column-message"><?php esc_html_e( 'Message', 'admin-site-enhancements' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $logs as $log ) : ?>
									<?php
									$log_status      = isset( $log['status'] ) ? sanitize_key( (string) $log['status'] ) : '';
									$log_created_at  = isset( $log['created_at_formatted'] ) ? (string) $log['created_at_formatted'] : '';
									$log_operation   = isset( $log['operation'] ) ? $this->get_log_label( $log['operation'] ) : '';
									$log_status_text = $this->get_log_label( $log_status );
									$log_message     = isset( $log['message'] ) ? (string) $log['message'] : '';
									?>
									<tr class="asenha-log-<?php echo esc_attr( $log_status ); ?>">
										<td class="column-date"><?php echo esc_html( $log_created_at ); ?></td>
										<td class="column-operation"><?php echo esc_html( $log_operation ); ?></td>
										<td class="column-status">
											<span class="asenha-status-badge asenha-status-<?php echo esc_attr( $log_status ); ?>">
												<?php echo esc_html( $log_status_text ); ?>
											</span>
										</td>
										<td class="column-message">
											<?php echo esc_html( $log_message ); ?>
											<?php $this->render_log_structured_details_toggle( $log ); ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>

				<div class="asenha-logs-pagination tablenav bottom">
					<div class="tablenav-pages">
						<span class="displaying-num"><?php echo esc_html( $item_text ); ?></span>
						<?php if ( ! empty( $pagination_links ) && is_array( $pagination_links ) ) : ?>
							<span class="pagination-links">
								<?php foreach ( $pagination_links as $pagination_link ) : ?>
									<?php echo wp_kses_post( $pagination_link ); ?>
								<?php endforeach; ?>
							</span>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}

