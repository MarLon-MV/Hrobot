<?php
/**
 * Site Backup Admin Class
 *
 * Handles admin-related functionality including AJAX handlers.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Admin
 */
class ASENHA_Site_Backup_Admin {

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Upload helper instance (chunked upload support).
	 *
	 * @since 8.7.0
	 *
	 * @var ASENHA_Site_Backup_Upload
	 */
	private $upload;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
		$this->upload = new ASENHA_Site_Backup_Upload();
	}

	/**
	 * Sanitize a backup filename (basename only) without mutating dot segments.
	 *
	 * We intentionally do NOT use sanitize_file_name() here because WordPress can
	 * rewrite intermediate dot segments (e.g. `.parts` in `*.zip.parts.json`),
	 * which breaks multipart file lookups and suffix validation.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Raw filename.
	 * @return string Sanitized basename or empty string on invalid input.
	 */
	private function sanitize_backup_filename_basename( $filename ) {
		$filename = sanitize_text_field( (string) $filename );
		$filename = wp_basename( $filename );
		$filename = (string) $filename;

		if ( '' === $filename ) {
			return '';
		}

		// Disallow traversal-like sequences even after basename normalization.
		if ( false !== strpos( $filename, '..' ) ) {
			return '';
		}

		// Strict allowlist.
		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $filename ) ) {
			return '';
		}

		return $filename;
	}

	/**
	 * Get a sanitized filename (basename only) from request arrays.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $source Request source array (e.g. $_GET/$_POST).
	 * @param string $key    Key name.
	 * @return string Sanitized basename or empty string.
	 */
	private function get_request_filename_basename( $source, $key ) {
		if ( ! is_array( $source ) || empty( $key ) || ! isset( $source[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = wp_unslash( $source[ $key ] );
		return $this->sanitize_backup_filename_basename( (string) $raw );
	}

	/**
	 * Build shared log details for backup operations.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id     Backup ID.
	 * @param string $backup_type   Backup type.
	 * @param array  $backup_state  Backup state.
	 * @param array  $extra_details Optional extra details.
	 * @return array<string,mixed>
	 */
	private function get_backup_log_details( $backup_id, $backup_type, $backup_state = array(), $extra_details = array() ) {
		$details = array(
			'backup_id'     => $backup_id,
			'type'          => sanitize_key( (string) $backup_type ),
			'backup_method' => $this->helper->normalize_backup_method(
				( is_array( $backup_state ) && isset( $backup_state['backup_method'] ) ) ? $backup_state['backup_method'] : 'baseline'
			),
		);

		if ( is_array( $backup_state ) && ! empty( $backup_state['policy_id'] ) ) {
			$pid = sanitize_text_field( (string) $backup_state['policy_id'] );
			if ( '' !== $pid && wp_is_uuid( $pid ) ) {
				$details['policy_id'] = $pid;
			}
		}

		if ( ! empty( $extra_details ) ) {
			$details = array_merge( $details, $extra_details );
		}

		return $details;
	}

	/**
	 * Build SQL-entry-specific archive diagnostics from backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param array $backup_state Backup state snapshot.
	 * @return array<string,mixed>
	 */
	private function get_database_sql_archive_diagnostics( $backup_state ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();

		$details = array(
			'archive_layout'        => isset( $backup_state['archive_layout'] ) ? sanitize_key( (string) $backup_state['archive_layout'] ) : '',
			'archive_chunked_phase' => isset( $backup_state['archive_chunked_phase'] ) ? sanitize_key( (string) $backup_state['archive_chunked_phase'] ) : '',
			'archive_offset'        => isset( $backup_state['archive_offset'] ) ? (int) $backup_state['archive_offset'] : 0,
			'archive_total'         => isset( $backup_state['archive_total'] ) ? (int) $backup_state['archive_total'] : 0,
			'archive_added_files'   => isset( $backup_state['archive_added_files'] ) ? (int) $backup_state['archive_added_files'] : 0,
			'archive_missing_files' => isset( $backup_state['archive_missing_files'] ) ? (int) $backup_state['archive_missing_files'] : 0,
			'archive_failed_files'  => isset( $backup_state['archive_failed_files'] ) ? (int) $backup_state['archive_failed_files'] : 0,
			'archive_skipped_lines' => isset( $backup_state['archive_skipped_lines'] ) ? (int) $backup_state['archive_skipped_lines'] : 0,
		);

		if ( isset( $backup_state['archive_database_sql_status'] ) ) {
			$details['archive_database_sql_status'] = sanitize_key( (string) $backup_state['archive_database_sql_status'] );
		}

		if ( isset( $backup_state['archive_database_sql_queue_line'] ) ) {
			$details['archive_database_sql_queue_line'] = (int) $backup_state['archive_database_sql_queue_line'];
		}

		if ( isset( $backup_state['archive_database_sql_export_size'] ) ) {
			$details['archive_database_sql_export_size'] = (int) $backup_state['archive_database_sql_export_size'];
		}

		if ( isset( $backup_state['archive_database_sql_verify_min_size'] ) ) {
			$details['archive_database_sql_verify_min_size'] = (int) $backup_state['archive_database_sql_verify_min_size'];
		}

		if ( isset( $backup_state['archive_database_sql_issue'] ) && is_array( $backup_state['archive_database_sql_issue'] ) && ! empty( $backup_state['archive_database_sql_issue'] ) ) {
			$details['archive_database_sql_issue'] = $backup_state['archive_database_sql_issue'];
		}

		if ( isset( $backup_state['archive_database_sql_temp_file_diagnostics'] ) && is_array( $backup_state['archive_database_sql_temp_file_diagnostics'] ) && ! empty( $backup_state['archive_database_sql_temp_file_diagnostics'] ) ) {
			$details['archive_database_sql_temp_file_diagnostics'] = $backup_state['archive_database_sql_temp_file_diagnostics'];
		}

		if ( isset( $backup_state['archive_volatile_sample'] ) && is_array( $backup_state['archive_volatile_sample'] ) && ! empty( $backup_state['archive_volatile_sample'] ) ) {
			$details['volatile_sample'] = array_slice( array_values( $backup_state['archive_volatile_sample'] ), 0, 20 );
		}

		return $details;
	}

	/**
	 * Determine whether backup state already records a terminal SQL archive failure.
	 *
	 * @since 8.7.0
	 *
	 * @param array $backup_state Backup state snapshot.
	 * @return bool
	 */
	private function has_terminal_database_sql_archive_failure( $backup_state ) {
		if ( ! is_array( $backup_state ) ) {
			return false;
		}

		$backup_type = isset( $backup_state['type'] ) ? sanitize_key( (string) $backup_state['type'] ) : '';
		if ( ! in_array( $backup_type, array( 'full', 'database' ), true ) ) {
			return false;
		}

		$status = isset( $backup_state['archive_database_sql_status'] ) ? sanitize_key( (string) $backup_state['archive_database_sql_status'] ) : '';
		return in_array( $status, array( 'missing', 'failed', 'skipped' ), true );
	}

	/**
	 * Build orphan-recovery failure messages for database.sql archive issues.
	 *
	 * @since 8.7.0
	 *
	 * @param array $backup_state Backup state snapshot.
	 * @return array{raw_error_message:string,user_error_message:string}
	 */
	private function get_orphan_database_sql_failure_messages( $backup_state ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$status       = isset( $backup_state['archive_database_sql_status'] ) ? sanitize_key( (string) $backup_state['archive_database_sql_status'] ) : '';
		$issue        = isset( $backup_state['archive_database_sql_issue'] ) && is_array( $backup_state['archive_database_sql_issue'] )
			? $backup_state['archive_database_sql_issue']
			: array();
		$reason       = isset( $issue['reason'] ) ? sanitize_key( (string) $issue['reason'] ) : '';

		$raw_error_message = __( 'database.sql was never confirmed inside the archive before final verification.', 'admin-site-enhancements' );
		$user_error_message = __( 'Backup did not finish adding database.sql to the archive before the server stopped the process. This usually happens due to PHP execution time limits or host resource limits. Please increase PHP/server limits and try again.', 'admin-site-enhancements' );

		if ( 'missing' === $status ) {
			$raw_error_message = __( 'database.sql was missing from the temporary export when the archive was finalized.', 'admin-site-enhancements' );
		} elseif ( 'failed' === $status ) {
			switch ( $reason ) {
				case 'size_changed':
					$raw_error_message  = __( 'database.sql changed size after export and failed archive validation.', 'admin-site-enhancements' );
					$user_error_message = __( 'Backup created the temporary database dump, but its size changed before the archive step could validate it. This is often caused by filesystem/cache lag or the server still touching the file after export. Please try again or contact your hosting provider.', 'admin-site-enhancements' );
					break;
				case 'missing':
					$raw_error_message = __( 'database.sql disappeared during archive validation before it could be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'open_failed':
					$raw_error_message  = __( 'database.sql could not be opened for archive validation before it could be added to the archive.', 'admin-site-enhancements' );
					$user_error_message = __( 'Backup created the temporary database dump, but the server could not reopen it for archive validation. This is usually caused by host filesystem or resource limits. Please increase PHP/server limits and try again.', 'admin-site-enhancements' );
					break;
				case 'not_readable':
					$raw_error_message = __( 'database.sql is no longer readable, so it could not be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'not_regular_file':
				case 'symlink':
					$raw_error_message = __( 'database.sql no longer looks like a regular local file, so it could not be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'read_incomplete':
					$raw_error_message = __( 'database.sql could not be read completely during archive validation.', 'admin-site-enhancements' );
					break;
				case 'filtered_not_ok':
					$raw_error_message = __( 'database.sql was rejected by archive source validation filters before it could be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'addfile_failed':
					$raw_error_message = __( 'The server failed to add database.sql to the archive.', 'admin-site-enhancements' );
					break;
				default:
					$raw_error_message  = __( 'database.sql failed validation before it could be added to the archive.', 'admin-site-enhancements' );
					$user_error_message = __( 'Backup created the temporary database dump, but the server could not validate it for archiving before the process stopped. Please increase PHP/server limits and try again.', 'admin-site-enhancements' );
					break;
			}
		} elseif ( 'skipped' === $status ) {
			$raw_error_message = __( 'database.sql was skipped while the archive queue was being processed.', 'admin-site-enhancements' );
		}

		return array(
			'raw_error_message'  => $raw_error_message,
			'user_error_message' => $user_error_message,
		);
	}

	/**
	 * Sanitize backup worker spawn diagnostics for state/log storage.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $diagnostics Raw diagnostics.
	 * @return array<string,mixed>
	 */
	private function sanitize_backup_spawn_diagnostics( $diagnostics ) {
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();
		if ( empty( $diagnostics ) ) {
			return array();
		}

		$clean = array(
			'summary'                       => isset( $diagnostics['summary'] ) ? sanitize_text_field( (string) $diagnostics['summary'] ) : '',
			'updated_at'                    => isset( $diagnostics['updated_at'] ) ? (int) $diagnostics['updated_at'] : time(),
			'handshake_attempted'           => ! empty( $diagnostics['handshake_attempted'] ),
			'worker_seen_after_handshake'   => ! empty( $diagnostics['worker_seen_after_handshake'] ),
			'attempts'                      => array(),
		);

		$attempts = isset( $diagnostics['attempts'] ) && is_array( $diagnostics['attempts'] ) ? $diagnostics['attempts'] : array();
		$attempts = array_slice( $attempts, -8 );

		foreach ( $attempts as $attempt ) {
			if ( ! is_array( $attempt ) ) {
				continue;
			}

			$entry = array(
				'mode'         => isset( $attempt['mode'] ) ? sanitize_key( (string) $attempt['mode'] ) : '',
				'round'        => isset( $attempt['round'] ) ? max( 0, (int) $attempt['round'] ) : 0,
				'route_family' => isset( $attempt['route_family'] ) ? sanitize_key( (string) $attempt['route_family'] ) : '',
				'candidate'    => isset( $attempt['candidate'] ) ? esc_url_raw( (string) $attempt['candidate'] ) : '',
				'result'       => isset( $attempt['result'] ) ? sanitize_key( (string) $attempt['result'] ) : '',
			);

			if ( isset( $attempt['http_code'] ) ) {
				$entry['http_code'] = (int) $attempt['http_code'];
			}
			if ( isset( $attempt['error_code'] ) ) {
				$entry['error_code'] = sanitize_key( (string) $attempt['error_code'] );
			}
			if ( isset( $attempt['error_message'] ) ) {
				$entry['error_message'] = sanitize_text_field( (string) $attempt['error_message'] );
			}
			if ( isset( $attempt['response_source'] ) ) {
				$entry['response_source'] = sanitize_key( (string) $attempt['response_source'] );
			}
			if ( isset( $attempt['response_hint'] ) ) {
				$entry['response_hint'] = sanitize_key( (string) $attempt['response_hint'] );
			}
			if ( isset( $attempt['response_message'] ) ) {
				$entry['response_message'] = sanitize_text_field( (string) $attempt['response_message'] );
			}

			$clean['attempts'][] = $entry;
		}

		if ( empty( $clean['summary'] ) && empty( $clean['attempts'] ) ) {
			return array();
		}

		return $clean;
	}

	/**
	 * Persist latest spawn diagnostics without overwriting worker progress.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $backup_id    Backup ID.
	 * @param array<string,mixed> $backup_state Fallback state.
	 * @return array<string,mixed>
	 */
	private function persist_backup_spawn_diagnostics( $backup_id, $backup_state ) {
		$backup_id    = sanitize_text_field( (string) $backup_id );
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$diagnostics  = $this->sanitize_backup_spawn_diagnostics( $this->helper->get_last_backup_spawn_diagnostics() );
		if ( '' === $backup_id || empty( $diagnostics ) ) {
			return $backup_state;
		}

		$current_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $current_state ) {
			$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $current_state || ! is_array( $current_state ) ) {
			$current_state = $backup_state;
		}

		$status = isset( $current_state['status'] ) ? sanitize_key( (string) $current_state['status'] ) : '';
		$step   = isset( $current_state['current_step'] ) ? sanitize_key( (string) $current_state['current_step'] ) : '';
		if ( 'starting' !== $status || 'initializing' !== $step ) {
			return $current_state;
		}

		$current_state['loopback_spawn_diagnostics'] = $diagnostics;
		if ( ! empty( $diagnostics['summary'] ) ) {
			$current_state['loopback_spawn_diagnostic_summary'] = $diagnostics['summary'];
		}

		$backup_dir = isset( $current_state['backup_dir'] ) ? (string) $current_state['backup_dir'] : $this->helper->get_backup_directory();
		set_transient( 'asenha_backup_state_' . $backup_id, $current_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $current_state, $backup_dir );

		return $current_state;
	}

	/**
	 * Build a user-facing initialization failure message with safe diagnostics.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $backup_state Backup state.
	 * @return string
	 */
	private function get_backup_init_failure_message( $backup_state ) {
		$message = __( 'Backup could not start: the worker did not run after multiple retries. Verify that the server allows loopback HTTP requests to wp-admin/admin-ajax.php (action asenha_process_backup_async). In access logs, HTTP 403 on that action means authentication failed; no request usually means the loopback never reached WordPress.', 'admin-site-enhancements' );
		$summary = '';

		if ( is_array( $backup_state ) ) {
			if ( ! empty( $backup_state['loopback_spawn_diagnostic_summary'] ) ) {
				$summary = sanitize_text_field( (string) $backup_state['loopback_spawn_diagnostic_summary'] );
			} elseif ( ! empty( $backup_state['loopback_spawn_diagnostics']['summary'] ) ) {
				$summary = sanitize_text_field( (string) $backup_state['loopback_spawn_diagnostics']['summary'] );
			}
		}

		if ( '' === $summary ) {
			return $message;
		}

		return sprintf(
			/* translators: 1: backup startup failure message, 2: sanitized loopback diagnostic hint. */
			__( '%1$s Diagnostic hint: %2$s', 'admin-site-enhancements' ),
			$message,
			$summary
		);
	}

	/**
	 * Get a user-facing log message for one policy guardrail reason.
	 *
	 * @since 8.7.0
	 *
	 * @param string $reason Guardrail reason slug.
	 * @return string
	 */
	private function get_policy_guardrail_log_message( $reason ) {
		$reason = sanitize_key( (string) $reason );

		switch ( $reason ) {
			case 'active_run':
				return __( 'Policy run skipped because another backup is still active.', 'admin-site-enhancements' );
			case 'active_run_watchdog_respawned':
				return __( 'Policy backup watchdog respawned a stalled backup worker.', 'admin-site-enhancements' );
			case 'active_run_watchdog_failed':
				return __( 'Policy backup watchdog marked a stalled backup as failed.', 'admin-site-enhancements' );
			case 'worker_spawn_failed':
				return __( 'Policy backup worker handoff failed.', 'admin-site-enhancements' );
			case 'below_interval':
				return __( 'Policy run skipped because the incremental interval has not elapsed yet.', 'admin-site-enhancements' );
			case 'max_incrementals_reached':
				return __( 'Policy run skipped because the next baseline run is due.', 'admin-site-enhancements' );
			case 'retry_suppressed_actual_start':
				return __( 'Policy retry suppressed because the backup already appears to have started.', 'admin-site-enhancements' );
			case 'retry_suppressed_recent_success':
				return __( 'Policy start failure suppressed because a successful backup archive already exists for this run window.', 'admin-site-enhancements' );
			case 'schedule_corrected_after_success':
				return __( 'Policy schedule corrected after a successful backup removed a stale retry schedule.', 'admin-site-enhancements' );
			default:
				return __( 'Policy run guardrail applied.', 'admin-site-enhancements' );
		}
	}

	/**
	 * Load one backup state snapshot from transient or file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @return array<string,mixed>|false
	 */
	private function get_policy_backup_state_snapshot( $backup_id ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id ) {
			return false;
		}

		$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $backup_state ) {
			$backup_state = $this->helper->find_backup_state_file( $backup_id );
		}

		return is_array( $backup_state ) ? $backup_state : false;
	}

	/**
	 * Persist one backup state snapshot to transient and file.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $backup_id    Backup ID.
	 * @param array<string,mixed> $backup_state Backup state.
	 * @return void
	 */
	private function persist_policy_backup_state_snapshot( $backup_id, $backup_state ) {
		$backup_id    = sanitize_text_field( (string) $backup_id );
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		if ( '' === $backup_id || empty( $backup_state ) ) {
			return;
		}

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : '';
		if ( '' === $backup_dir ) {
			$backup_dir = $this->helper->get_backup_directory();
		}

		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
	}

	/**
	 * Get the last known activity timestamp for one backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $backup_state Backup state.
	 * @return int
	 */
	private function get_policy_backup_last_activity_timestamp( $backup_state ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();

		$heartbeat_at = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
		$updated_at   = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		$started_at   = isset( $backup_state['started_at'] ) ? (int) $backup_state['started_at'] : 0;

		return max( $heartbeat_at, $updated_at, $started_at );
	}

	/**
	 * Get stale threshold for one policy backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $backup_id    Backup ID.
	 * @param array<string,mixed> $backup_state Backup state.
	 * @return int
	 */
	private function get_policy_backup_stale_threshold_seconds( $backup_id, $backup_state ) {
		$backup_id    = sanitize_text_field( (string) $backup_id );
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$status       = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';

		$stall_threshold = (int) apply_filters( 'asenha_site_backup_stall_threshold_seconds', 90, $backup_id );
		$stall_threshold = max( 60, $stall_threshold );

		if ( 'starting' === $status ) {
			$threshold = max( 3 * MINUTE_IN_SECONDS, 2 * $stall_threshold );
		} else {
			$threshold = max( 5 * MINUTE_IN_SECONDS, 3 * $stall_threshold );
		}

		/**
		 * Filters how long a policy-owned backup can stay idle before watchdog recovery runs.
		 *
		 * @since 8.7.0
		 *
		 * @param int                $threshold    Threshold in seconds.
		 * @param string             $backup_id    Backup ID.
		 * @param array<string,mixed> $backup_state Backup state.
		 */
		$threshold = (int) apply_filters( 'asenha_policy_backup_stale_threshold_seconds', $threshold, $backup_id, $backup_state );

		return max( 2 * MINUTE_IN_SECONDS, $threshold );
	}

	/**
	 * Determine whether one backup worker lock is currently held.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  Backup ID.
	 * @param string $backup_dir Backup directory.
	 * @return bool
	 */
	private function is_policy_backup_worker_lock_active( $backup_id, $backup_dir ) {
		$backup_id  = sanitize_text_field( (string) $backup_id );
		$backup_dir = (string) $backup_dir;
		if ( '' === $backup_id || '' === $backup_dir ) {
			return false;
		}

		$lock_file = trailingslashit( $backup_dir ) . 'backup_lock_' . sanitize_file_name( $backup_id ) . '.lock';
		if ( ! file_exists( $lock_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $lock_file, 'c' );
		if ( false === $handle ) {
			return true;
		}

		$lock_active = ! flock( $handle, LOCK_EX | LOCK_NB );
		if ( ! $lock_active ) {
			flock( $handle, LOCK_UN );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return $lock_active;
	}

	/**
	 * Mark one policy backup as failed and emit the related notification hook.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $backup_id    Backup ID.
	 * @param array<string,mixed> $backup_state Backup state.
	 * @param string              $message      Failure message.
	 * @param string              $context      Failure context.
	 * @return array<string,mixed>
	 */
	private function fail_policy_backup_state( $backup_id, $backup_state, $message, $context ) {
		$backup_id    = sanitize_text_field( (string) $backup_id );
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$message      = sanitize_text_field( (string) $message );
		$context      = sanitize_key( (string) $context );

		if ( '' === $backup_id ) {
			return $backup_state;
		}

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		$backup_type = isset( $backup_state['type'] ) ? sanitize_key( (string) $backup_state['type'] ) : 'full';

		$backup_state['status']       = 'failed';
		$backup_state['current_step'] = 'error';
		$backup_state['message']      = $message;
		$backup_state['error']        = $message;
		$backup_state['updated_at']   = time();
		$backup_state['heartbeat_at'] = time();
		$backup_state['sub_progress'] = array(
			'current' => 0,
			'total'   => 0,
			'label'   => 'error',
		);
		$backup_state['watchdog_failure_context'] = $context;

		$this->persist_policy_backup_state_snapshot( $backup_id, $backup_state );
		$this->helper->delete_backup_lock_file( $backup_id, $backup_dir );

		if ( class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'backup',
				'failed',
				$message,
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$backup_state,
					array(
						'policy_id' => isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '',
						'context'   => $context,
					)
				)
			);
		}

		do_action( 'asenha_site_backup_policy_backup_failed', $backup_id, $backup_state, $context );

		return $backup_state;
	}

	/**
	 * Register a shutdown callback so policy-owned backups become failed + logged on PHP fatals,
	 * memory exhaustion, or max execution time (when shutdown runs).
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @return void
	 */
	private function register_policy_backup_fatal_shutdown_handler( $backup_id ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id || ! wp_is_uuid( $backup_id ) ) {
			return;
		}

		$admin = $this;
		register_shutdown_function(
			static function () use ( $admin, $backup_id ) {
				$admin->handle_policy_backup_fatal_shutdown( $backup_id );
			}
		);
	}

	/**
	 * If the last PHP error was fatal (or memory/time limit), mark the policy backup failed and log.
	 *
	 * Called from register_shutdown_function only.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @return void
	 */
	public function handle_policy_backup_fatal_shutdown( $backup_id ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id || ! wp_is_uuid( $backup_id ) ) {
			return;
		}

		$error = error_get_last();
		if ( ! is_array( $error ) ) {
			return;
		}

		$err_type = isset( $error['type'] ) ? (int) $error['type'] : 0;
		$message  = isset( $error['message'] ) ? (string) $error['message'] : '';

		$fatal_types = array(
			E_ERROR,
			E_PARSE,
			E_CORE_ERROR,
			E_COMPILE_ERROR,
			E_USER_ERROR,
		);

		$is_fatal_type = in_array( $err_type, $fatal_types, true );
		$msg_lower     = strtolower( $message );
		$is_memory     = ( false !== strpos( $msg_lower, 'allowed memory size' ) || false !== strpos( $msg_lower, 'out of memory' ) );
		$is_timeout    = ( false !== strpos( $msg_lower, 'maximum execution time' ) || false !== strpos( $msg_lower, 'exceeded max execution' ) );

		if ( ! $is_fatal_type && ! $is_memory && ! $is_timeout ) {
			return;
		}

		$backup_state = $this->get_policy_backup_state_snapshot( $backup_id );
		if ( ! is_array( $backup_state ) ) {
			return;
		}

		$policy_id = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
		if ( ! in_array( $status, array( 'starting', 'running' ), true ) ) {
			return;
		}

		if ( $is_memory ) {
			$user_message = __( 'The backup failed due to PHP memory exhaustion.', 'admin-site-enhancements' );
		} elseif ( $is_timeout ) {
			$user_message = __( 'The backup failed due to PHP maximum execution time.', 'admin-site-enhancements' );
		} else {
			$user_message = __( 'The backup failed due to a fatal PHP error.', 'admin-site-enhancements' );
		}

		$this->fail_policy_backup_state( $backup_id, $backup_state, $user_message, 'policy_backup_php_shutdown' );
	}

	/**
	 * Attempt watchdog recovery for one stalled policy backup.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $policy_id Policy ID.
	 * @param array<string,mixed> $activity  Recent activity snapshot.
	 * @return array<string,mixed>
	 */
	private function maybe_recover_stalled_policy_backup_activity( $policy_id, $activity ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$activity  = is_array( $activity ) ? $activity : array();
		$backup_id = isset( $activity['backup_id'] ) ? sanitize_text_field( (string) $activity['backup_id'] ) : '';

		$result = array(
			'blocked' => false,
			'logged'  => false,
			'context' => array(),
		);

		if ( '' === $policy_id || '' === $backup_id ) {
			return $result;
		}

		$backup_state = $this->get_policy_backup_state_snapshot( $backup_id );
		if ( ! is_array( $backup_state ) ) {
			return $result;
		}

		$state_policy_id = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
		$status          = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
		if ( '' !== $state_policy_id && $state_policy_id !== $policy_id ) {
			return $result;
		}
		if ( ! in_array( $status, array( 'starting', 'running' ), true ) ) {
			return $result;
		}

		if ( false === $this->get_stored_policy( $policy_id ) ) {
			$this->cancel_deleted_policy_backup_states( $policy_id );
			$result['logged']                    = true;
			$result['context']['policy_deleted'] = 1;
			return $result;
		}

		$last_activity = max(
			$this->get_policy_backup_last_activity_timestamp( $backup_state ),
			isset( $activity['ref_at'] ) ? (int) $activity['ref_at'] : 0
		);
		$stale_threshold = $this->get_policy_backup_stale_threshold_seconds( $backup_id, $backup_state );
		$stale_for       = ( $last_activity > 0 ) ? max( 0, time() - $last_activity ) : $stale_threshold;
		$backup_dir      = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();

		$result['context'] = array(
			'backup_id'         => $backup_id,
			'status'            => $status,
			'started_at'        => isset( $backup_state['started_at'] ) ? (int) $backup_state['started_at'] : 0,
			'updated_at'        => isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0,
			'heartbeat_at'      => isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0,
			'current_step'      => isset( $backup_state['current_step'] ) ? sanitize_key( (string) $backup_state['current_step'] ) : '',
			'stale_threshold'   => $stale_threshold,
			'stale_for_seconds' => $stale_for,
		);

		if ( $last_activity > 0 && $stale_for < $stale_threshold ) {
			$result['blocked'] = true;
			return $result;
		}

		if ( $this->is_policy_backup_worker_lock_active( $backup_id, $backup_dir ) ) {
			$result['blocked']                 = true;
			$result['context']['lock_active'] = 1;
			return $result;
		}

		$watchdog_last_at = isset( $backup_state['policy_watchdog_last_at'] ) ? (int) $backup_state['policy_watchdog_last_at'] : 0;
		if ( $watchdog_last_at > 0 && ( time() - $watchdog_last_at ) < 2 * MINUTE_IN_SECONDS ) {
			$result['blocked'] = true;
			$result['logged']  = true;
			return $result;
		}

		$attempts = isset( $backup_state['policy_watchdog_recovery_attempts'] ) ? (int) $backup_state['policy_watchdog_recovery_attempts'] : 0;
		$result['context']['watchdog_attempts'] = $attempts;
		if ( $attempts >= 3 ) {
			$message      = __( 'Scheduled backup stalled repeatedly and was marked as failed so the next policy run can retry.', 'admin-site-enhancements' );
			$backup_state = $this->fail_policy_backup_state( $backup_id, $backup_state, $message, 'policy_watchdog_stale_backup' );
			$this->log_policy_run_guardrail(
				$policy_id,
				'active_run_watchdog_failed',
				array_merge(
					$result['context'],
					array(
						'failure_context' => 'policy_watchdog_stale_backup',
					)
				)
			);
			$result['logged'] = true;
			return $result;
		}

		$backup_type = isset( $backup_state['type'] ) ? sanitize_key( (string) $backup_state['type'] ) : 'full';
		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			$backup_type = 'full';
		}

		$backup_state['policy_watchdog_last_at']           = time();
		$backup_state['policy_watchdog_recovery_attempts'] = $attempts + 1;
		$backup_state['updated_at']                        = time();
		$backup_state['heartbeat_at']                      = time();
		$backup_state['message']                           = __( 'Recovering stalled scheduled backup', 'admin-site-enhancements' );
		$this->persist_policy_backup_state_snapshot( $backup_id, $backup_state );

		$spawned = $this->helper->spawn_backup_request_detailed( $backup_id, $backup_type );
		$backup_state = $this->persist_backup_spawn_diagnostics( $backup_id, $backup_state );
		if ( is_wp_error( $spawned ) ) {
			$error_message = sanitize_text_field( (string) $spawned->get_error_message() );
			if ( '' === $error_message ) {
				$error_message = __( 'Failed to respawn the stalled backup worker.', 'admin-site-enhancements' );
			}

			$backup_state = $this->fail_policy_backup_state( $backup_id, $backup_state, $error_message, 'policy_watchdog_respawn_failed' );
			$this->log_policy_run_guardrail(
				$policy_id,
				'active_run_watchdog_failed',
				array_merge(
					$result['context'],
					array(
						'failure_context' => 'policy_watchdog_respawn_failed',
						'error_code'      => sanitize_key( (string) $spawned->get_error_code() ),
						'error_message'   => $error_message,
						'spawn_summary'   => isset( $backup_state['loopback_spawn_diagnostic_summary'] ) ? sanitize_text_field( (string) $backup_state['loopback_spawn_diagnostic_summary'] ) : '',
					)
				)
			);
			$result['logged'] = true;
			return $result;
		}

		$this->log_policy_run_guardrail(
			$policy_id,
			'active_run_watchdog_respawned',
			array_merge(
				$result['context'],
				array(
					'watchdog_attempts' => $attempts + 1,
					'spawn_summary'     => isset( $backup_state['loopback_spawn_diagnostic_summary'] ) ? sanitize_text_field( (string) $backup_state['loopback_spawn_diagnostic_summary'] ) : '',
				)
			)
		);

		$result['blocked'] = true;
		$result['logged']  = true;
		return $result;
	}

	/**
	 * Get policy storage helper.
	 *
	 * @since 8.7.0
	 *
	 * @return ASENHA_Site_Backup_Policies|false
	 */
	private function get_policy_store() {
		if ( ! class_exists( 'ASENHA_Site_Backup_Policies' ) ) {
			return false;
		}

		return new ASENHA_Site_Backup_Policies();
	}

	/**
	 * Get one stored policy by ID.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return array<string,mixed>|false
	 */
	private function get_stored_policy( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return false;
		}

		$policy = $store->get_policy( $policy_id );
		return is_array( $policy ) ? $policy : false;
	}

	/**
	 * Mark active backup states for a deleted policy as cancelled.
	 *
	 * This prevents watchdog recovery or delayed workers from reviving a policy
	 * that no longer exists in storage.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return int
	 */
	private function cancel_deleted_policy_backup_states( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return 0;
		}

		$state_files = $this->get_backup_watchdog_state_files();
		if ( empty( $state_files ) ) {
			return 0;
		}

		$cancelled_count = 0;
		foreach ( $state_files as $state_file ) {
			if ( ! is_string( $state_file ) || '' === $state_file || ! file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				continue;
			}

			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content || '' === $content ) {
				continue;
			}

			$backup_state = json_decode( (string) $content, true );
			if ( ! is_array( $backup_state ) ) {
				continue;
			}

			$state_policy_id = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
			if ( $state_policy_id !== $policy_id ) {
				continue;
			}

			$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
			if ( in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
				continue;
			}

			$backup_id = isset( $backup_state['id'] ) ? sanitize_text_field( (string) $backup_state['id'] ) : '';
			if ( '' === $backup_id ) {
				$filename = basename( $state_file );
				if ( preg_match( '/^backup_state_(.+)\.json$/', $filename, $matches ) ) {
					$backup_id = sanitize_text_field( (string) $matches[1] );
				}
			}

			if ( '' === $backup_id || ! wp_is_uuid( $backup_id ) ) {
				continue;
			}

			$backup_state['status']            = 'cancelled';
			$backup_state['current_step']      = 'cancelled';
			$backup_state['message']           = __( 'Backup cancelled because its policy was deleted.', 'admin-site-enhancements' );
			$backup_state['updated_at']        = time();
			$backup_state['heartbeat_at']      = time();
			$backup_state['cancellation_time'] = time();
			$backup_state['cancelled_reason']  = 'policy_deleted';
			$backup_state['sub_progress']      = array(
				'current' => 0,
				'total'   => 0,
				'label'   => 'cancelled',
			);

			$transient_key = 'asenha_backup_state_' . $backup_id;
			delete_transient( $transient_key );
			set_transient( $transient_key, $backup_state, HOUR_IN_SECONDS );
			$state_backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $state_backup_dir );
			wp_cache_delete( $transient_key, 'transient' );
			wp_cache_delete( '_transient_' . $transient_key, 'options' );

			$cancelled_count++;
		}

		return $cancelled_count;
	}

	/**
	 * Clear in-memory/runtime state for a deleted policy.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return void
	 */
	private function clear_deleted_policy_runtime_state( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		delete_transient( 'asenha_policy_run_token_' . $policy_id );
		$this->release_policy_run_lock( $policy_id );
		$this->cancel_deleted_policy_backup_states( $policy_id );
	}

	/**
	 * Remove scheduled policy events whose policy IDs no longer exist.
	 *
	 * @since 8.7.0
	 *
	 * @param array<int,array<string,mixed>> $policies Current stored policies.
	 * @return void
	 */
	private function cleanup_orphaned_policy_schedules( $policies ) {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return;
		}

		$known_policy_ids = array();
		foreach ( (array) $policies as $policy ) {
			if ( ! is_array( $policy ) || empty( $policy['id'] ) ) {
				continue;
			}

			$policy_id = sanitize_text_field( (string) $policy['id'] );
			if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
				continue;
			}

			$known_policy_ids[ $policy_id ] = true;
		}

		$cron = _get_cron_array();
		if ( ! is_array( $cron ) || empty( $cron ) ) {
			return;
		}

		$policy_hooks = array(
			'asenha_run_backup_policy',
			'asenha_enforce_backup_policy_retention',
		);

		foreach ( $cron as $timestamp => $cron_hooks ) {
			if ( ! is_array( $cron_hooks ) ) {
				continue;
			}

			foreach ( $policy_hooks as $hook ) {
				if ( empty( $cron_hooks[ $hook ] ) || ! is_array( $cron_hooks[ $hook ] ) ) {
					continue;
				}

				foreach ( $cron_hooks[ $hook ] as $event ) {
					if ( ! is_array( $event ) || empty( $event['args'] ) || ! is_array( $event['args'] ) ) {
						continue;
					}

					$event_policy_id = isset( $event['args'][0] ) ? sanitize_text_field( (string) $event['args'][0] ) : '';
					if ( '' === $event_policy_id || ! wp_is_uuid( $event_policy_id ) ) {
						continue;
					}

					if ( isset( $known_policy_ids[ $event_policy_id ] ) ) {
						continue;
					}

					wp_unschedule_event( (int) $timestamp, $hook, $event['args'] );
				}
			}
		}
	}

	/**
	 * Verify whether this start-backup request is an internal policy run.
	 *
	 * @since 8.7.0
	 *
	 * @return bool
	 */
	private function is_valid_internal_policy_start_request() {
		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		$token     = isset( $_POST['policy_run_token'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_run_token'] ) ) : '';

		if ( '' === $policy_id || '' === $token || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$transient_key = 'asenha_policy_run_token_' . $policy_id;
		$stored_token  = get_transient( $transient_key );
		$stored_token  = is_string( $stored_token ) ? $stored_token : '';

		if ( '' === $stored_token ) {
			return false;
		}

		$is_valid = hash_equals( $stored_token, $token );
		if ( ! $is_valid ) {
			return false;
		}

		if ( false === $this->get_stored_policy( $policy_id ) ) {
			delete_transient( $transient_key );
			return false;
		}

		delete_transient( $transient_key );

		return true;
	}

	/**
	 * Verify whether this delete-backup request is an internal policy cleanup call.
	 *
	 * @since 8.7.0
	 *
	 * @return bool
	 */
	private function is_valid_internal_policy_delete_request() {
		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		$token     = isset( $_POST['policy_delete_token'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_delete_token'] ) ) : '';
		$filename  = $this->get_request_filename_basename( $_POST, 'filename' );

		if ( '' === $policy_id || '' === $token || '' === $filename || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$transient_key = 'asenha_policy_delete_token_' . md5( $policy_id . '|' . $filename );
		$stored_token  = get_transient( $transient_key );
		$stored_token  = is_string( $stored_token ) ? $stored_token : '';

		if ( '' === $stored_token ) {
			return false;
		}

		$is_valid = hash_equals( $stored_token, $token );
		if ( $is_valid ) {
			delete_transient( $transient_key );
		}

		return $is_valid;
	}

	/**
	 * Normalize a filename for base/parent matching in imported flows.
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
		$filename = $this->sanitize_backup_filename_basename( (string) $filename );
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
	 * Build a stable chain grouping key for an entry.
	 *
	 * Prefer chain_id (unique), otherwise fall back to base_filename.
	 * template_scope_hash is included when present to avoid accidental cross-scope grouping.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $meta Entry meta.
	 * @return string Chain key or empty string.
	 */
	private function build_chain_key_from_meta( $meta ) {
		$meta = is_array( $meta ) ? $meta : array();

		$chain_id = isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '';
		$base     = isset( $meta['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
		$th       = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';

		$key = '';
		if ( '' !== $chain_id ) {
			$key = 'cid:' . $chain_id;
		} elseif ( '' !== $base ) {
			$key = 'base:' . $this->normalize_imported_basename_for_match( $base );
		}

		if ( '' === $key ) {
			return '';
		}

		if ( '' !== $th ) {
			$key .= '|th:' . $th;
		}

		return $key;
	}

	/**
	 * Determine whether an index entry is present in a location.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $entry Entry meta.
	 * @param string             $location_id Location ID.
	 * @return bool
	 */
	private function is_entry_present_in_location( $entry, $location_id ) {
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $location_id || ! is_array( $entry ) ) {
			return false;
		}
		$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
		return ! empty( $locations[ $location_id ] );
	}

	/**
	 * Record remote absence and clean up local sidecars when no locations remain.
	 *
	 * @since 8.7.0
	 *
	 * @param string               $location_id      Location ID.
	 * @param string               $filename         Backup filename.
	 * @param array<string,string> $snapshots_by_fn  Snapshot basename map by filename.
	 * @param array<string,string> $backup_ids_by_fn Backup ID map by filename.
	 * @param string               $backup_dir       Local backup directory.
	 * @param string|false         $backup_dir_real  Realpath of local backup directory.
	 * @return void
	 */
	private function record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $filename, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return;
		}

		$location_id = sanitize_text_field( (string) $location_id );
		$filename    = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $location_id || '' === $filename ) {
			return;
		}

		$index = new ASENHA_Site_Backup_Archives_Index();
		$index->record_backup_absent_from_location( $location_id, $filename );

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

		// Keep snapshot sidecars while the backup still exists in at least one location.
		if ( ! empty( $remaining_locations ) ) {
			return;
		}

		$snapshot_basename = '';
		if ( is_array( $snapshots_by_fn ) && ! empty( $snapshots_by_fn[ $filename ] ) ) {
			$snapshot_basename = $this->sanitize_backup_filename_basename( (string) $snapshots_by_fn[ $filename ] );
		}
		$backup_id_for_secret = '';
		if ( is_array( $backup_ids_by_fn ) && ! empty( $backup_ids_by_fn[ $filename ] ) ) {
			$backup_id_for_secret = sanitize_text_field( (string) $backup_ids_by_fn[ $filename ] );
		}
		$can_cleanup_secret = ( '' !== $backup_id_for_secret && wp_is_uuid( $backup_id_for_secret ) );

		if ( '' === $snapshot_basename && ! $can_cleanup_secret ) {
			return;
		}

		$backup_dir = (string) $backup_dir;
		if ( '' === $backup_dir || ! is_dir( $backup_dir ) ) {
			$backup_dir      = (string) $this->helper->get_backup_directory();
			$backup_dir_real = is_dir( $backup_dir ) ? realpath( $backup_dir ) : false;
		}
		if ( '' === $backup_dir || ! is_dir( $backup_dir ) || false === $backup_dir_real ) {
			return;
		}

		if ( '' !== $snapshot_basename ) {
			$snapshot_path = trailingslashit( $backup_dir ) . $snapshot_basename;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( file_exists( $snapshot_path ) ) {
				$snapshot_real = realpath( $snapshot_path );
				if ( false !== $snapshot_real && 0 === strpos( $snapshot_real, $backup_dir_real ) ) {
					wp_delete_file( $snapshot_path );
				}
			}
		}

		if ( $can_cleanup_secret ) {
			$this->helper->delete_operation_secret( $backup_id_for_secret, $backup_dir );
		}
	}

	/**
	 * Read chain metadata from a local ZIP's manifest.json (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $zip_path Absolute path to ZIP.
	 * @return array<string,mixed> Chain meta (may be empty).
	 */
	private function read_chain_meta_from_local_zip_manifest( $zip_path ) {
		$zip_path = (string) $zip_path;
		if ( '' === $zip_path || ! class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			return array();
		}

		$archive = new ASENHA_Site_Backup_Archive();
		$manifest = $archive->read_manifest( $zip_path );
		if ( is_wp_error( $manifest ) || ! is_array( $manifest ) ) {
			return array();
		}

		return array(
			'backup_method'       => isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : '',
			'base_filename'       => isset( $manifest['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '',
			'parent_filename'     => isset( $manifest['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $manifest['parent_filename'] ) : '',
			'sequence'            => isset( $manifest['sequence'] ) ? max( 0, (int) $manifest['sequence'] ) : 0,
			'chain_id'            => isset( $manifest['chain_id'] ) ? sanitize_text_field( (string) $manifest['chain_id'] ) : '',
			'template_scope_hash' => isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '',
		);
	}

	/**
	 * Resolve cascade-delete targets from the archives index (preferred).
	 *
	 * @since 8.7.0
	 *
	 * @param string              $filename    Target filename.
	 * @param string              $location_id Location scope (e.g. 'local' or a remote UUID).
	 * @param array<string,array> $by_backup   Index map filename => entry.
	 * @return array<int,string> Ordered list of filenames to delete.
	 */
	private function resolve_cascade_delete_targets_from_index( $filename, $location_id, $by_backup ) {
		$filename    = $this->sanitize_backup_filename_basename( (string) $filename );
		$location_id = sanitize_text_field( (string) $location_id );
		$by_backup   = is_array( $by_backup ) ? $by_backup : array();

		if ( '' === $filename || '' === $location_id ) {
			return array( $filename );
		}
		if ( empty( $by_backup[ $filename ] ) || ! is_array( $by_backup[ $filename ] ) ) {
			return array( $filename );
		}

		$entry = $by_backup[ $filename ];
		$chain_key = $this->build_chain_key_from_meta( $entry );
		if ( '' === $chain_key ) {
			return array( $filename );
		}

		// Gather chain members present in this location.
		$members = array();
		foreach ( $by_backup as $fn => $meta ) {
			if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
				continue;
			}
			$fn = $this->sanitize_backup_filename_basename( (string) $fn );
			if ( '' === $fn ) {
				continue;
			}
			if ( ! $this->is_entry_present_in_location( $meta, $location_id ) ) {
				continue;
			}
			if ( $chain_key !== $this->build_chain_key_from_meta( $meta ) ) {
				continue;
			}

			$members[ $fn ] = $meta;
		}

		if ( empty( $members ) ) {
			return array( $filename );
		}

		// Determine whether the target is baseline or incremental.
		$bm = isset( $entry['backup_method'] ) ? sanitize_key( (string) $entry['backup_method'] ) : '';
		$parsed = $this->helper->get_backup_type_from_filename( $filename );
		$is_inc = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
		if ( '' === $bm ) {
			$bm = $is_inc ? 'incremental' : 'baseline';
		}

		$targets = array();

		if ( 'baseline' === $bm ) {
			$targets = array_keys( $members );
		} else {
			$target_seq = isset( $entry['sequence'] ) ? max( 0, (int) $entry['sequence'] ) : 0;

			// Prefer sequence-based downstream selection when possible (also deletes broken/gapped downstream).
			if ( $target_seq > 0 ) {
				foreach ( $members as $fn => $meta ) {
					$seq = isset( $meta['sequence'] ) ? max( 0, (int) $meta['sequence'] ) : 0;
					$member_bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
					if ( '' === $member_bm ) {
						$p = $this->helper->get_backup_type_from_filename( $fn );
						$member_bm = ( is_array( $p ) && ! empty( $p['is_incremental'] ) ) ? 'incremental' : 'baseline';
					}
					if ( 'incremental' !== $member_bm ) {
						continue;
					}
					if ( $seq >= $target_seq ) {
						$targets[] = $fn;
					}
				}
			} else {
				// Fallback: walk descendants using parent_filename pointers.
				$children = array();
				foreach ( $members as $fn => $meta ) {
					$pf = isset( $meta['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['parent_filename'] ) : '';
					if ( '' === $pf ) {
						continue;
					}
					if ( ! isset( $children[ $pf ] ) ) {
						$children[ $pf ] = array();
					}
					$children[ $pf ][] = $fn;
				}

				$queue = array( $filename );
				$seen  = array();
				while ( ! empty( $queue ) ) {
					$cur = array_shift( $queue );
					$cur = $this->sanitize_backup_filename_basename( (string) $cur );
					if ( '' === $cur || isset( $seen[ $cur ] ) ) {
						continue;
					}
					$seen[ $cur ] = true;
					$targets[] = $cur;

					if ( isset( $children[ $cur ] ) ) {
						foreach ( (array) $children[ $cur ] as $ch ) {
							$queue[] = $ch;
						}
					}
				}
			}
		}

		$targets = array_values( array_unique( array_filter( array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $targets ) ) ) );
		if ( empty( $targets ) ) {
			$targets = array( $filename );
		}

		// Sort for deterministic UI updates: baseline first, then increasing sequence, then filename.
		usort(
			$targets,
			function( $a, $b ) use ( $members ) {
				$am = isset( $members[ $a ] ) && is_array( $members[ $a ] ) ? $members[ $a ] : array();
				$bm = isset( $members[ $b ] ) && is_array( $members[ $b ] ) ? $members[ $b ] : array();

				$a_bm = isset( $am['backup_method'] ) ? sanitize_key( (string) $am['backup_method'] ) : '';
				$b_bm = isset( $bm['backup_method'] ) ? sanitize_key( (string) $bm['backup_method'] ) : '';
				$a_is_base = ( 'baseline' === $a_bm );
				$b_is_base = ( 'baseline' === $b_bm );
				if ( $a_is_base !== $b_is_base ) {
					return $a_is_base ? -1 : 1;
				}

				$as = isset( $am['sequence'] ) ? (int) $am['sequence'] : 0;
				$bs = isset( $bm['sequence'] ) ? (int) $bm['sequence'] : 0;
				if ( $as !== $bs ) {
					return $as - $bs;
				}

				return strcmp( (string) $a, (string) $b );
			}
		);

		return $targets;
	}

	/**
	 * Resolve cascade-delete targets by scanning the local backup directory (fallback).
	 *
	 * This is used primarily for imported backups (Migration tab) which are not part of
	 * the archives index seeding.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Target filename (basename).
	 * @param string $backup_dir Local backup directory path.
	 * @return array<int,string> Ordered list of filenames to delete.
	 */
	private function resolve_cascade_delete_targets_from_filesystem( $filename, $backup_dir ) {
		$filename  = $this->sanitize_backup_filename_basename( (string) $filename );
		$backup_dir = (string) $backup_dir;
		if ( '' === $filename || '' === $backup_dir || ! is_dir( $backup_dir ) ) {
			return array( $filename );
		}

		$files = $this->helper->get_backup_files();
		$files = is_array( $files ) ? $files : array();

		$by_fn = array();
		foreach ( $files as $f ) {
			if ( ! is_array( $f ) || empty( $f['filename'] ) || empty( $f['path'] ) ) {
				continue;
			}
			$fn = $this->sanitize_backup_filename_basename( (string) $f['filename'] );
			if ( '' === $fn ) {
				continue;
			}

			$meta = array(
				'backup_method'       => isset( $f['backup_method'] ) ? sanitize_key( (string) $f['backup_method'] ) : '',
				'base_filename'       => isset( $f['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $f['base_filename'] ) : '',
				'parent_filename'     => isset( $f['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $f['parent_filename'] ) : '',
				'sequence'            => array_key_exists( 'sequence', $f ) ? max( 0, (int) $f['sequence'] ) : 0,
				'chain_id'            => isset( $f['chain_id'] ) ? sanitize_text_field( (string) $f['chain_id'] ) : '',
				'template_scope_hash' => isset( $f['template_scope_hash'] ) ? sanitize_text_field( (string) $f['template_scope_hash'] ) : '',
			);

			// Best-effort: fill chain meta from manifest for ZIPs (imported + incrementals).
			$parsed = $this->helper->get_backup_type_from_filename( $fn );
			$is_inc = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
			$needs_probe = false;
			if ( $is_inc ) {
				$needs_probe = ( '' === $meta['backup_method'] || '' === $meta['base_filename'] || '' === $meta['chain_id'] || $meta['sequence'] <= 0 );
			} elseif ( 0 === strpos( $fn, 'imported_' ) ) {
				$needs_probe = ( '' === $meta['backup_method'] || '' === $meta['base_filename'] || '' === $meta['chain_id'] );
			}

			if ( $needs_probe && preg_match( '/\\.zip$/i', $fn ) ) {
				$manifest_meta = $this->read_chain_meta_from_local_zip_manifest( (string) $f['path'] );
				if ( ! empty( $manifest_meta ) ) {
					foreach ( $manifest_meta as $k => $v ) {
						if ( ! isset( $meta[ $k ] ) || '' === (string) $meta[ $k ] || 0 === (int) $meta[ $k ] ) {
							$meta[ $k ] = $v;
						}
					}
				}
			}

			// Default missing backup_method based on filename.
			if ( '' === $meta['backup_method'] ) {
				$meta['backup_method'] = $is_inc ? 'incremental' : 'baseline';
			}
			if ( 'baseline' === $meta['backup_method'] && '' === $meta['base_filename'] ) {
				$meta['base_filename'] = $fn;
			}

			$by_fn[ $fn ] = $meta;
		}

		if ( empty( $by_fn[ $filename ] ) ) {
			return array( $filename );
		}

		$entry = $by_fn[ $filename ];
		$chain_key = $this->build_chain_key_from_meta( $entry );
		if ( '' === $chain_key ) {
			return array( $filename );
		}

		$members = array();
		foreach ( $by_fn as $fn => $meta ) {
			if ( $chain_key === $this->build_chain_key_from_meta( $meta ) ) {
				$members[ $fn ] = $meta;
			}
		}
		if ( empty( $members ) ) {
			return array( $filename );
		}

		$targets = array();
		if ( 'baseline' === ( isset( $entry['backup_method'] ) ? sanitize_key( (string) $entry['backup_method'] ) : 'baseline' ) ) {
			$targets = array_keys( $members );
		} else {
			$target_seq = isset( $entry['sequence'] ) ? max( 0, (int) $entry['sequence'] ) : 0;
			if ( $target_seq > 0 ) {
				foreach ( $members as $fn => $meta ) {
					$member_bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
					if ( 'incremental' !== $member_bm ) {
						continue;
					}
					$seq = isset( $meta['sequence'] ) ? max( 0, (int) $meta['sequence'] ) : 0;
					if ( $seq >= $target_seq ) {
						$targets[] = $fn;
					}
				}
			} else {
				// Fallback: walk descendants by parent pointers.
				$children = array();
				foreach ( $members as $fn => $meta ) {
					$pf = isset( $meta['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['parent_filename'] ) : '';
					if ( '' === $pf ) {
						continue;
					}
					if ( ! isset( $children[ $pf ] ) ) {
						$children[ $pf ] = array();
					}
					$children[ $pf ][] = $fn;
				}

				$queue = array( $filename );
				$seen  = array();
				while ( ! empty( $queue ) ) {
					$cur = array_shift( $queue );
					$cur = $this->sanitize_backup_filename_basename( (string) $cur );
					if ( '' === $cur || isset( $seen[ $cur ] ) ) {
						continue;
					}
					$seen[ $cur ] = true;
					$targets[] = $cur;

					if ( isset( $children[ $cur ] ) ) {
						foreach ( (array) $children[ $cur ] as $ch ) {
							$queue[] = $ch;
						}
					}
				}
			}
		}

		$targets = array_values( array_unique( array_filter( array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $targets ) ) ) );
		if ( empty( $targets ) ) {
			$targets = array( $filename );
		}

		usort(
			$targets,
			function( $a, $b ) use ( $members ) {
				$am = isset( $members[ $a ] ) && is_array( $members[ $a ] ) ? $members[ $a ] : array();
				$bm = isset( $members[ $b ] ) && is_array( $members[ $b ] ) ? $members[ $b ] : array();

				$a_bm = isset( $am['backup_method'] ) ? sanitize_key( (string) $am['backup_method'] ) : '';
				$b_bm = isset( $bm['backup_method'] ) ? sanitize_key( (string) $bm['backup_method'] ) : '';
				$a_is_base = ( 'baseline' === $a_bm );
				$b_is_base = ( 'baseline' === $b_bm );
				if ( $a_is_base !== $b_is_base ) {
					return $a_is_base ? -1 : 1;
				}

				$as = isset( $am['sequence'] ) ? (int) $am['sequence'] : 0;
				$bs = isset( $bm['sequence'] ) ? (int) $bm['sequence'] : 0;
				if ( $as !== $bs ) {
					return $as - $bs;
				}

				return strcmp( (string) $a, (string) $b );
			}
		);

		return $targets;
	}

	/**
	 * Resolve cascade-delete targets for a request.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename    Target filename.
	 * @param string $location_id Location scope (e.g. 'local' or remote UUID).
	 * @return array<int,string> Ordered filenames to delete.
	 */
	private function resolve_cascade_delete_targets( $filename, $location_id ) {
		$filename    = $this->sanitize_backup_filename_basename( (string) $filename );
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $filename || '' === $location_id ) {
			return array( $filename );
		}

		// Prefer index-based resolution when possible.
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			$by_backup = $index->get_backups();
			$targets = $this->resolve_cascade_delete_targets_from_index( $filename, $location_id, $by_backup );
			if ( ! empty( $targets ) && 1 !== count( $targets ) ) {
				return $targets;
			}

			// If the index didn't yield a chain (common for imported backups), fall back to filesystem scan for local only.
			if ( 'local' === $location_id ) {
				$backup_dir = (string) $this->helper->get_backup_directory();
				$fs_targets = $this->resolve_cascade_delete_targets_from_filesystem( $filename, $backup_dir );
				if ( ! empty( $fs_targets ) ) {
					return $fs_targets;
				}
			}

			return $targets;
		}

		// No index: local-only best-effort filesystem scan.
		if ( 'local' === $location_id ) {
			$backup_dir = (string) $this->helper->get_backup_directory();
			return $this->resolve_cascade_delete_targets_from_filesystem( $filename, $backup_dir );
		}

		return array( $filename );
	}

	/**
	 * Normalize a site URL for storage/origin configuration.
	 *
	 * @since 8.7.0
	 *
	 * @param string $url Raw URL.
	 * @return string Normalized URL or empty string.
	 */
	private function normalize_site_url( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$url = untrailingslashit( $url );
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Determine whether a host should be treated as localhost/dev.
	 *
	 * @since 8.7.0
	 *
	 * @param string $host Hostname (no scheme).
	 * @return bool
	 */
	private function is_localhost_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '' === $host ) {
			return false;
		}
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		$local_tlds = array( '.local', '.test', '.dev', '.localhost', '.invalid', '.example' );
		foreach ( $local_tlds as $tld ) {
			if ( substr( $host, -strlen( $tld ) ) === $tld ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Connect to a storage site and fetch storage base URL for this origin.
	 *
	 * @since 8.7.0
	 *
	 * @param string $storage_site_url Storage site base URL.
	 * @param string $origin_secret_key Per-origin secret key generated on storage site.
	 * @return array|WP_Error
	 */
	private function connect_to_storage_site( $storage_site_url, $origin_secret_key ) {
		$storage_site_url  = $this->normalize_site_url( (string) $storage_site_url );
		$origin_secret_key = sanitize_text_field( (string) $origin_secret_key );

		if ( '' === $storage_site_url || '' === $origin_secret_key ) {
			return new WP_Error( 'asenha_wp_site_missing_connect', __( 'Storage site URL and secret key are required.', 'admin-site-enhancements' ) );
		}

		$parsed = wp_parse_url( $storage_site_url );
		$scheme = is_array( $parsed ) && isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
		$host   = is_array( $parsed ) && isset( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $this->is_localhost_host( $host ) ) ) {
			return new WP_Error( 'asenha_wp_site_https_required', __( 'Storage site URL must use HTTPS.', 'admin-site-enhancements' ) );
		}

		$endpoint = trailingslashit( $storage_site_url ) . 'wp-json/asenha/v1/storage/connect';

		$payload = array(
			'origin_secret_key' => $origin_secret_key,
			'origin_site_url'   => get_site_url(),
			'origin_content_url'=> content_url(),
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$data     = json_decode( (string) $raw_body, true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return $this->build_wp_site_connect_error( $code, $raw_body, $endpoint );
		}

		$storage_origin_id = isset( $data['origin_id'] ) ? sanitize_text_field( (string) $data['origin_id'] ) : '';
		$storage_base_url  = isset( $data['storage_base_url'] ) ? esc_url_raw( (string) $data['storage_base_url'] ) : '';
		$storage_rel_path  = isset( $data['storage_rel_path'] ) ? sanitize_text_field( (string) $data['storage_rel_path'] ) : '';

		if ( '' === $storage_origin_id || ! wp_is_uuid( $storage_origin_id ) || '' === $storage_base_url ) {
			return new WP_Error( 'asenha_wp_site_connect_failed', __( 'Storage site returned an invalid response.', 'admin-site-enhancements' ) );
		}

		return array(
			'storage_origin_id' => $storage_origin_id,
			'storage_base_url'  => untrailingslashit( $storage_base_url ),
			'storage_rel_path'  => $storage_rel_path,
		);
	}

	/**
	 * Build a WP_Error from a storage site connect HTTP response.
	 *
	 * @since 8.8.8
	 *
	 * @param int    $code     HTTP status code.
	 * @param string $raw_body Response body.
	 * @param string $endpoint Requested endpoint URL.
	 * @return WP_Error
	 */
	private function build_wp_site_connect_error( $code, $raw_body, $endpoint ) {
		$code     = (int) $code;
		$endpoint = esc_url_raw( (string) $endpoint );
		$data     = json_decode( (string) $raw_body, true );
		$is_json  = is_array( $data );

		$error_data = array(
			'http_status' => $code,
			'endpoint'    => $endpoint,
		);

		if ( $is_json && isset( $data['code'] ) ) {
			$error_data['rest_code'] = sanitize_key( (string) $data['code'] );
		}

		if ( ! $is_json ) {
			if ( $code >= 200 && $code < 300 ) {
				return new WP_Error(
					'asenha_wp_site_connect_failed',
					__( 'Storage site returned an invalid response.', 'admin-site-enhancements' ),
					$error_data
				);
			}

			return new WP_Error(
				'asenha_wp_site_connect_failed',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'HTTP %d: storage site returned a non-JSON response (possible firewall or caching).', 'admin-site-enhancements' ),
					$code
				),
				$error_data
			);
		}

		if ( $code >= 200 && $code < 300 ) {
			return new WP_Error(
				'asenha_wp_site_connect_failed',
				__( 'Storage site returned an invalid response.', 'admin-site-enhancements' ),
				$error_data
			);
		}

		$rest_code = isset( $data['code'] ) ? sanitize_key( (string) $data['code'] ) : '';
		$rest_msg  = isset( $data['message'] ) ? wp_strip_all_tags( (string) $data['message'] ) : '';
		$message   = $this->map_wp_site_storage_connect_error_message( $rest_code, $rest_msg, $code );

		$error_code = 'asenha_wp_site_connect_failed';
		if ( '' !== $rest_code ) {
			$error_code = 'asenha_wp_site_' . $rest_code;
		}

		return new WP_Error( $error_code, $message, $error_data );
	}

	/**
	 * Map storage site REST error codes to actionable connect messages.
	 *
	 * @since 8.8.8
	 *
	 * @param string $rest_code    REST error code from storage site.
	 * @param string $rest_message REST error message from storage site.
	 * @param int    $http_code    HTTP status code.
	 * @return string
	 */
	private function map_wp_site_storage_connect_error_message( $rest_code, $rest_message, $http_code ) {
		$rest_code    = sanitize_key( (string) $rest_code );
		$rest_message = trim( (string) $rest_message );
		$http_code    = (int) $http_code;

		switch ( $rest_code ) {
			case 'origin_mismatch':
				$origin_host = '';
				$parsed      = wp_parse_url( get_site_url() );
				if ( is_array( $parsed ) && ! empty( $parsed['host'] ) ) {
					$origin_host = strtolower( (string) $parsed['host'] );
				}
				if ( '' !== $origin_host ) {
					return sprintf(
						/* translators: %s: origin site hostname */
						__( 'Origin site URL does not match this secret key. This site reports its URL host as "%s". On the storage site, open the Storage tab and ensure the origin was added with the exact same host.', 'admin-site-enhancements' ),
						$origin_host
					);
				}
				return __( 'Origin site URL does not match this secret key. On the storage site, open the Storage tab and ensure the origin was added with the exact same site URL host as this site (Settings → General).', 'admin-site-enhancements' );

			case 'invalid_credentials':
				return __( 'Invalid origin secret key. Regenerate the key on the storage site and paste it into this location, then save and test again.', 'admin-site-enhancements' );

			case 'missing_credentials':
				return __( 'Missing origin secret key. Paste the secret key from the storage site into this location, then save and test again.', 'admin-site-enhancements' );

			case 'https_required':
				return __( 'HTTPS is required on the storage site. Ensure the storage site uses HTTPS and that SSL is detected correctly behind any reverse proxy.', 'admin-site-enhancements' );

			case 'rest_no_route':
				return __( 'Storage site REST route not found. Ensure Site Backup and Migration is enabled on the storage site and ASE Pro is up to date. This is a POST-only route, so a browser GET request is not a valid existence check.', 'admin-site-enhancements' );
		}

		if ( '' !== $rest_message ) {
			return $rest_message;
		}

		if ( $http_code > 0 ) {
			return sprintf(
				/* translators: %d: HTTP status code */
				__( 'Storage site connect request failed (HTTP %d).', 'admin-site-enhancements' ),
				$http_code
			);
		}

		return __( 'Failed to connect to the storage site.', 'admin-site-enhancements' );
	}

	/**
	 * Log a failed WP-site remote location connection test.
	 *
	 * @since 8.8.8
	 *
	 * @param string        $location_id      Remote location ID.
	 * @param string        $storage_site_url Storage site URL.
	 * @param string        $message          User-facing failure message.
	 * @param WP_Error|null $error            Optional connect error with diagnostic data.
	 * @return void
	 */
	private function log_wp_site_location_connect_failure( $location_id, $storage_site_url, $message, $error = null ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$details = array(
			'location_id'      => sanitize_text_field( (string) $location_id ),
			'location_type'    => 'wp_site',
			'storage_site_url' => esc_url_raw( untrailingslashit( (string) $storage_site_url ) ),
		);

		if ( $error instanceof WP_Error ) {
			$error_data = $error->get_error_data();
			if ( is_array( $error_data ) ) {
				foreach ( array( 'http_status', 'rest_code', 'endpoint' ) as $key ) {
					if ( isset( $error_data[ $key ] ) && '' !== (string) $error_data[ $key ] ) {
						$details[ $key ] = $error_data[ $key ];
					}
				}
			}
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log( 'location', 'failed', (string) $message, $details );
	}

	/**
	 * Get storage settings from admin_site_enhancements_extra.
	 *
	 * @since 8.7.0
	 *
	 * @return array
	 */
	private function get_storage_settings_raw() {
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		$storage = array();
		if ( isset( $options['site_backup']['storage'] ) && is_array( $options['site_backup']['storage'] ) ) {
			$storage = $options['site_backup']['storage'];
		}
		if ( ! isset( $storage['origins'] ) || ! is_array( $storage['origins'] ) ) {
			$storage['origins'] = array();
		}
		return $storage;
	}

	/**
	 * Save storage settings back into admin_site_enhancements_extra.
	 *
	 * @since 8.7.0
	 *
	 * @param array $storage Storage settings.
	 * @return bool
	 */
	private function save_storage_settings_raw( $storage ) {
		$storage = is_array( $storage ) ? $storage : array();
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		$options['site_backup']['storage'] = $storage;
		return (bool) update_option( ASENHA_SLUG_U . '_extra', $options );
	}

	/**
	 * Queue a storage->origin deletion notification for retry (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param string $origin_id  Storage origin ID.
	 * @param string $filename   Backup filename (zip or meta).
	 * @param string $last_error Last error string.
	 * @return void
	 */
	private function queue_storage_notify_deleted( $origin_id, $filename, $last_error ) {
		$origin_id  = sanitize_text_field( (string) $origin_id );
		$filename   = $this->sanitize_backup_filename_basename( (string) $filename );
		$last_error = sanitize_text_field( (string) $last_error );

		if ( '' === $origin_id || '' === $filename ) {
			return;
		}

		$storage = $this->get_storage_settings_raw();
		if ( ! isset( $storage['notify_queue'] ) || ! is_array( $storage['notify_queue'] ) ) {
			$storage['notify_queue'] = array();
		}

		$key = substr( md5( $origin_id . '|' . $filename ), 0, 20 );
		$now = time();
		$item = isset( $storage['notify_queue'][ $key ] ) && is_array( $storage['notify_queue'][ $key ] )
			? $storage['notify_queue'][ $key ]
			: array(
				'origin_id'     => $origin_id,
				'filename'      => $filename,
				'attempts'      => 0,
				'created_at'    => $now,
			);

		$item['attempts']      = isset( $item['attempts'] ) ? max( 0, (int) $item['attempts'] ) + 1 : 1;
		$item['last_error']    = $last_error;
		$item['last_attempt']  = $now;
		$item['next_attempt']  = $now + min( 3600, (int) pow( 2, min( 6, (int) $item['attempts'] ) ) * 60 );

		$storage['notify_queue'][ $key ] = $item;
		$this->save_storage_settings_raw( $storage );

		if ( ! wp_next_scheduled( 'asenha_storage_notify_queue_process' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'asenha_storage_notify_queue_process' );
		}
	}

	/**
	 * Notify origin site that a stored archive has been deleted on the storage site.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $origin   Origin record.
	 * @param string $filename Backup filename (zip or meta).
	 * @return true|WP_Error
	 */
	private function notify_origin_storage_deleted( $origin, $filename ) {
		$origin   = is_array( $origin ) ? $origin : array();
		$origin_id  = isset( $origin['origin_id'] ) ? sanitize_text_field( (string) $origin['origin_id'] ) : '';
		$origin_url = isset( $origin['origin_site_url'] ) ? esc_url_raw( (string) $origin['origin_site_url'] ) : '';
		$origin_url = untrailingslashit( $origin_url );
		$filename   = $this->sanitize_backup_filename_basename( (string) $filename );

		if ( '' === $origin_id || '' === $origin_url || '' === $filename ) {
			return new WP_Error( 'asenha_storage_notify_invalid', __( 'Invalid origin notification parameters.', 'admin-site-enhancements' ) );
		}

		$crypto = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( ASENHA_SLUG_U . '_extra' ) : null;
		$payload = ( isset( $origin['secret_payload'] ) && is_array( $origin['secret_payload'] ) ) ? $origin['secret_payload'] : array();
		$secret  = '';
		if ( $crypto instanceof ASENHA_Site_Backup_Crypto ) {
			$secret = $crypto->decrypt_secret( $payload );
		} elseif ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ) {
			$secret = (string) $payload['plaintext'];
		}
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return new WP_Error( 'asenha_storage_notify_missing_secret', __( 'Origin secret key is missing.', 'admin-site-enhancements' ) );
		}

		$endpoint = trailingslashit( $origin_url ) . 'wp-json/asenha/v1/storage/notify-deleted';
		$payload  = array(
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
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'asenha_storage_notify_failed', __( 'Origin notification failed.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * AJAX: Add a new origin site to the Storage tab list.
	 *
	 * Generates a per-origin secret key which must be treated like a password.
	 *
	 * @since 8.7.0
	 */
	public function ajax_storage_add_origin() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$origin_site_url = isset( $_POST['origin_site_url'] ) ? $this->normalize_site_url( wp_unslash( $_POST['origin_site_url'] ) ) : '';
		if ( '' === $origin_site_url ) {
			wp_send_json_error( array( 'message' => __( 'Origin site URL is required.', 'admin-site-enhancements' ) ) );
		}

		$parsed = wp_parse_url( $origin_site_url );
		$scheme = is_array( $parsed ) && isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
		$host   = is_array( $parsed ) && isset( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';

		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $this->is_localhost_host( $host ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Origin site URL must use HTTPS.', 'admin-site-enhancements' ) ) );
		}

		$storage = $this->get_storage_settings_raw();
		$origins = isset( $storage['origins'] ) && is_array( $storage['origins'] ) ? $storage['origins'] : array();

		// Prevent duplicates by URL.
		foreach ( (array) $origins as $o ) {
			if ( ! is_array( $o ) || empty( $o['origin_site_url'] ) ) {
				continue;
			}
			$existing = $this->normalize_site_url( (string) $o['origin_site_url'] );
			if ( '' !== $existing && $existing === $origin_site_url ) {
				wp_send_json_error( array( 'message' => __( 'This origin site is already added.', 'admin-site-enhancements' ) ) );
			}
		}

		$origin_id   = wp_generate_uuid4();
		$secret_key  = wp_generate_password( 32, false, false );
		$crypto      = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( ASENHA_SLUG_U . '_extra' ) : null;
		$payload     = ( $crypto instanceof ASENHA_Site_Backup_Crypto ) ? $crypto->encrypt_secret( $secret_key ) : array(
			'method'     => 'none',
			'plaintext'  => (string) $secret_key,
			'created_at' => time(),
		);

		$shortid = substr( str_replace( '-', '', (string) $origin_id ), 0, 8 );
		$subdir  = 'origin-' . $shortid;

		// Ensure storage directories exist for this origin (best-effort).
		$origin_dir = $this->helper->ensure_storage_origin_directory( $subdir );
		if ( is_wp_error( $origin_dir ) ) {
			wp_send_json_error( array( 'message' => $origin_dir->get_error_message() ) );
		}
		$storage['storage_hash'] = $this->helper->get_or_create_storage_hash();

		$now = time();
		$origins[] = array(
			'origin_id'          => (string) $origin_id,
			'origin_site_url'    => (string) $origin_site_url,
			'secret_payload'     => is_array( $payload ) ? $payload : array(),
			'storage_subdir'     => (string) $subdir,
			'created_at'         => (int) $now,
			'updated_at'         => (int) $now,
			'secret_rotated_at'  => (int) $now,
		);

		$storage['origins'] = array_values( $origins );
		$this->save_storage_settings_raw( $storage );

		wp_send_json_success(
			array(
				'origin' => array(
					'origin_id'       => (string) $origin_id,
					'origin_site_url' => (string) $origin_site_url,
					'secret_key'      => (string) $secret_key,
				),
			)
		);
	}

	/**
	 * AJAX: Regenerate (rotate) a per-origin secret key on the Storage tab.
	 *
	 * @since 8.7.0
	 */
	public function ajax_storage_regenerate_origin_key() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$origin_id = isset( $_POST['origin_id'] ) ? sanitize_text_field( wp_unslash( $_POST['origin_id'] ) ) : '';
		if ( '' === $origin_id ) {
			wp_send_json_error( array( 'message' => __( 'Origin ID is required.', 'admin-site-enhancements' ) ) );
		}

		$storage = $this->get_storage_settings_raw();
		$origins = isset( $storage['origins'] ) && is_array( $storage['origins'] ) ? $storage['origins'] : array();

		$found = false;
		$secret_key = wp_generate_password( 32, false, false );
		$crypto      = class_exists( 'ASENHA_Site_Backup_Crypto' ) ? new ASENHA_Site_Backup_Crypto( ASENHA_SLUG_U . '_extra' ) : null;
		$payload     = ( $crypto instanceof ASENHA_Site_Backup_Crypto ) ? $crypto->encrypt_secret( $secret_key ) : array(
			'method'     => 'none',
			'plaintext'  => (string) $secret_key,
			'created_at' => time(),
		);

		foreach ( $origins as $i => $o ) {
			if ( ! is_array( $o ) || empty( $o['origin_id'] ) ) {
				continue;
			}
			if ( $origin_id !== (string) $o['origin_id'] ) {
				continue;
			}
			$found = true;
			$origins[ $i ]['secret_payload']    = is_array( $payload ) ? $payload : array();
			$origins[ $i ]['secret_rotated_at'] = time();
			$origins[ $i ]['updated_at']        = time();
			break;
		}

		if ( ! $found ) {
			wp_send_json_error( array( 'message' => __( 'Origin site not found.', 'admin-site-enhancements' ) ) );
		}

		$storage['origins'] = array_values( $origins );
		$this->save_storage_settings_raw( $storage );

		wp_send_json_success(
			array(
				'secret_key' => (string) $secret_key,
			)
		);
	}

	/**
	 * AJAX: Delete a stored archive for an origin on the Storage tab.
	 *
	 * This deletes the actual artifact files from the storage directory.
	 *
	 * @since 8.7.0
	 */
	public function ajax_storage_delete_archive() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$origin_id = isset( $_POST['origin_id'] ) ? sanitize_text_field( wp_unslash( $_POST['origin_id'] ) ) : '';
		$filename  = isset( $_POST['filename'] ) ? $this->sanitize_backup_filename_basename( wp_unslash( $_POST['filename'] ) ) : '';
		if ( '' === $origin_id || '' === $filename ) {
			wp_send_json_error( array( 'message' => __( 'Origin ID and filename are required.', 'admin-site-enhancements' ) ) );
		}

		$storage = $this->get_storage_settings_raw();
		$origins = isset( $storage['origins'] ) && is_array( $storage['origins'] ) ? $storage['origins'] : array();

		$origin = null;
		foreach ( (array) $origins as $o ) {
			if ( is_array( $o ) && isset( $o['origin_id'] ) && (string) $o['origin_id'] === $origin_id ) {
				$origin = $o;
				break;
			}
		}
		if ( ! is_array( $origin ) ) {
			wp_send_json_error( array( 'message' => __( 'Origin site not found.', 'admin-site-enhancements' ) ) );
		}

		$storage_hash = isset( $storage['storage_hash'] ) ? sanitize_text_field( (string) $storage['storage_hash'] ) : '';
		if ( '' === $storage_hash ) {
			wp_send_json_error( array( 'message' => __( 'Storage directory is not initialized.', 'admin-site-enhancements' ) ) );
		}

		$storage_root_dir = WP_CONTENT_DIR . '/asenha-storage-' . $storage_hash;
		$subdir           = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';
		if ( '' === $subdir ) {
			$shortid = substr( str_replace( '-', '', (string) $origin_id ), 0, 8 );
			$subdir  = 'origin-' . $shortid;
		}
		$origin_dir = rtrim( (string) $storage_root_dir, '/\\' ) . '/' . $subdir;
		if ( ! is_dir( $origin_dir ) ) {
			wp_send_json_error( array( 'message' => __( 'Storage folder for this origin site was not found.', 'admin-site-enhancements' ) ) );
		}

		$deleted_artifacts = array();
		$missing_artifacts = array();
		$deleted_filenames = array();

		// Scan origin directory for candidate archives so we can cascade-delete chains.
		$by_fn = array();
		try {
			$it = new DirectoryIterator( $origin_dir );
			foreach ( $it as $entry ) {
				if ( $entry->isDot() || ! $entry->isFile() ) {
					continue;
				}

				$name = (string) $entry->getFilename();
				$is_zip  = (bool) preg_match( '/\\.zip$/i', $name );
				$is_meta = (bool) preg_match( '/\\.parts\\.json$/i', $name );
				if ( ! $is_zip && ! $is_meta ) {
					continue;
				}

				$fn = $this->sanitize_backup_filename_basename( $name );
				if ( '' === $fn ) {
					continue;
				}

				$meta = array(
					'backup_method'       => '',
					'base_filename'       => '',
					'parent_filename'     => '',
					'sequence'            => 0,
					'chain_id'            => '',
					'template_scope_hash' => '',
					'is_multipart'        => (bool) $is_meta,
					'multipart_parts'     => array(),
				);

				$abs = $entry->getPathname();

				if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$mm        = $multipart->read_meta_file( $abs );
					if ( is_array( $mm ) ) {
						if ( isset( $mm['parts'] ) && is_array( $mm['parts'] ) ) {
							$meta['multipart_parts'] = $mm['parts'];
						}
						$meta['backup_method']       = isset( $mm['backup_method'] ) ? sanitize_key( (string) $mm['backup_method'] ) : '';
						$meta['base_filename']       = isset( $mm['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $mm['base_filename'] ) : '';
						$meta['parent_filename']     = isset( $mm['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $mm['parent_filename'] ) : '';
						$meta['sequence']            = isset( $mm['sequence'] ) ? max( 0, (int) $mm['sequence'] ) : 0;
						$meta['chain_id']            = isset( $mm['chain_id'] ) ? sanitize_text_field( (string) $mm['chain_id'] ) : '';
						$meta['template_scope_hash'] = isset( $mm['template_scope_hash'] ) ? sanitize_text_field( (string) $mm['template_scope_hash'] ) : '';
					}
				} elseif ( $is_zip && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
					$archive  = new ASENHA_Site_Backup_Archive();
					$manifest = $archive->read_manifest( $abs );
					if ( is_array( $manifest ) ) {
						$meta['backup_method']       = isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : '';
						$meta['base_filename']       = isset( $manifest['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '';
						$meta['parent_filename']     = isset( $manifest['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $manifest['parent_filename'] ) : '';
						$meta['sequence']            = isset( $manifest['sequence'] ) ? max( 0, (int) $manifest['sequence'] ) : 0;
						$meta['chain_id']            = isset( $manifest['chain_id'] ) ? sanitize_text_field( (string) $manifest['chain_id'] ) : '';
						$meta['template_scope_hash'] = isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '';
					}
				}

				// Default missing method based on filename type.
				$parsed = $this->helper->get_backup_type_from_filename( $fn );
				$is_inc = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
				if ( '' === $meta['backup_method'] ) {
					$meta['backup_method'] = $is_inc ? 'incremental' : 'baseline';
				}
				if ( 'baseline' === $meta['backup_method'] && '' === $meta['base_filename'] ) {
					$meta['base_filename'] = $fn;
				}

				$by_fn[ $fn ] = $meta;
			}
		} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Best-effort only.
		}

		if ( empty( $by_fn[ $filename ] ) || ! is_array( $by_fn[ $filename ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Archive not found.', 'admin-site-enhancements' ) ) );
		}

		$target_meta = $by_fn[ $filename ];
		$chain_key   = $this->build_chain_key_from_meta( $target_meta );

		$members = array();
		if ( '' !== $chain_key ) {
			foreach ( $by_fn as $fn => $meta ) {
				if ( $chain_key === $this->build_chain_key_from_meta( $meta ) ) {
					$members[ $fn ] = $meta;
				}
			}
		}
		if ( empty( $members ) ) {
			$members = array( $filename => $target_meta );
		}

		// Determine cascade targets within this origin directory.
		$targets = array();
		$bm = isset( $target_meta['backup_method'] ) ? sanitize_key( (string) $target_meta['backup_method'] ) : '';
		if ( '' === $bm ) {
			$p = $this->helper->get_backup_type_from_filename( $filename );
			$bm = ( is_array( $p ) && ! empty( $p['is_incremental'] ) ) ? 'incremental' : 'baseline';
		}

		if ( 'baseline' === $bm ) {
			$targets = array_keys( $members );
		} else {
			$target_seq = isset( $target_meta['sequence'] ) ? max( 0, (int) $target_meta['sequence'] ) : 0;
			if ( $target_seq > 0 ) {
				foreach ( $members as $fn => $meta ) {
					$member_bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
					if ( 'incremental' !== $member_bm ) {
						continue;
					}
					$seq = isset( $meta['sequence'] ) ? max( 0, (int) $meta['sequence'] ) : 0;
					if ( $seq >= $target_seq ) {
						$targets[] = $fn;
					}
				}
			} else {
				// Fallback: walk descendants by parent pointers.
				$children = array();
				foreach ( $members as $fn => $meta ) {
					$pf = isset( $meta['parent_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['parent_filename'] ) : '';
					if ( '' === $pf ) {
						continue;
					}
					if ( ! isset( $children[ $pf ] ) ) {
						$children[ $pf ] = array();
					}
					$children[ $pf ][] = $fn;
				}

				$queue = array( $filename );
				$seen  = array();
				while ( ! empty( $queue ) ) {
					$cur = array_shift( $queue );
					$cur = $this->sanitize_backup_filename_basename( (string) $cur );
					if ( '' === $cur || isset( $seen[ $cur ] ) ) {
						continue;
					}
					$seen[ $cur ] = true;
					$targets[] = $cur;
					if ( isset( $children[ $cur ] ) ) {
						foreach ( (array) $children[ $cur ] as $ch ) {
							$queue[] = $ch;
						}
					}
				}
			}
		}

		$targets = array_values( array_unique( array_filter( array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $targets ) ) ) );
		if ( empty( $targets ) ) {
			$targets = array( $filename );
		}

		// Deterministic order: baseline first, then increasing sequence.
		usort(
			$targets,
			function( $a, $b ) use ( $members ) {
				$am = isset( $members[ $a ] ) && is_array( $members[ $a ] ) ? $members[ $a ] : array();
				$bm = isset( $members[ $b ] ) && is_array( $members[ $b ] ) ? $members[ $b ] : array();

				$a_bm = isset( $am['backup_method'] ) ? sanitize_key( (string) $am['backup_method'] ) : '';
				$b_bm = isset( $bm['backup_method'] ) ? sanitize_key( (string) $bm['backup_method'] ) : '';
				$a_is_base = ( 'baseline' === $a_bm );
				$b_is_base = ( 'baseline' === $b_bm );
				if ( $a_is_base !== $b_is_base ) {
					return $a_is_base ? -1 : 1;
				}

				$as = isset( $am['sequence'] ) ? (int) $am['sequence'] : 0;
				$bs = isset( $bm['sequence'] ) ? (int) $bm['sequence'] : 0;
				if ( $as !== $bs ) {
					return $as - $bs;
				}

				return strcmp( (string) $a, (string) $b );
			}
		);

		$notify_queued_any = false;
		$notify_errors     = array();

		foreach ( $targets as $tfn ) {
			$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
			if ( '' === $tfn ) {
				continue;
			}

			$is_meta = (bool) preg_match( '/\\.parts\\.json$/i', $tfn );
			if ( $is_meta ) {
				$meta_path = trailingslashit( $origin_dir ) . $tfn;
				$parts     = array();
				if ( isset( $members[ $tfn ] ) && is_array( $members[ $tfn ] ) && ! empty( $members[ $tfn ]['multipart_parts'] ) && is_array( $members[ $tfn ]['multipart_parts'] ) ) {
					$parts = $members[ $tfn ]['multipart_parts'];
				}

				// Delete parts first (best-effort), then delete meta.
				foreach ( (array) $parts as $p ) {
					if ( ! is_array( $p ) || empty( $p['name'] ) ) {
						continue;
					}
					$part_name = $this->sanitize_backup_filename_basename( (string) $p['name'] );
					if ( '' === $part_name ) {
						continue;
					}
					$part_path = trailingslashit( $origin_dir ) . $part_name;
					if ( file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $part_path );
						if ( ! file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							$deleted_artifacts[] = $part_name;
						}
					} else {
						$missing_artifacts[] = $part_name;
					}
				}

				if ( file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $meta_path );
					if ( ! file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						$deleted_artifacts[] = $tfn;
					}
				} else {
					$missing_artifacts[] = $tfn;
				}
			} else {
				$zip_path = trailingslashit( $origin_dir ) . $tfn;
				if ( file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $zip_path );
					if ( ! file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						$deleted_artifacts[] = $tfn;
					}
				} else {
					$missing_artifacts[] = $tfn;
				}
			}

			$deleted_filenames[] = $tfn;

			$notify = $this->notify_origin_storage_deleted( $origin, $tfn );
			if ( is_wp_error( $notify ) ) {
				$notify_error = $notify->get_error_message();
				$this->queue_storage_notify_deleted( $origin_id, $tfn, $notify_error );
				$notify_queued_any = true;
				$notify_errors[ $tfn ] = $notify_error;
			}
		}

		wp_send_json_success(
			array(
				'deleted'           => true,
				'deleted_filenames' => array_values( array_unique( array_filter( $deleted_filenames ) ) ),
				'deleted_artifacts' => array_values( array_unique( $deleted_artifacts ) ),
				'missing_artifacts' => array_values( array_unique( $missing_artifacts ) ),
				'origin_notified'   => ! $notify_queued_any,
				'notify_queued'     => $notify_queued_any,
				'notify_error'      => $notify_errors,
			)
		);
	}

	/**
	 * AJAX: Delete an origin site from the Storage tab list.
	 *
	 * This is only allowed when the origin has no stored backup artifacts remaining.
	 *
	 * @since 8.7.0
	 */
	public function ajax_storage_delete_origin() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$origin_id = isset( $_POST['origin_id'] ) ? sanitize_text_field( wp_unslash( $_POST['origin_id'] ) ) : '';
		if ( '' === $origin_id ) {
			wp_send_json_error( array( 'message' => __( 'Origin ID is required.', 'admin-site-enhancements' ) ) );
		}

		$storage = $this->get_storage_settings_raw();
		$origins = isset( $storage['origins'] ) && is_array( $storage['origins'] ) ? $storage['origins'] : array();

		$origin_index = null;
		$origin       = null;
		foreach ( (array) $origins as $i => $o ) {
			if ( is_array( $o ) && isset( $o['origin_id'] ) && (string) $o['origin_id'] === $origin_id ) {
				$origin_index = $i;
				$origin       = $o;
				break;
			}
		}
		if ( null === $origin_index || ! is_array( $origin ) ) {
			wp_send_json_error( array( 'message' => __( 'Origin site not found.', 'admin-site-enhancements' ) ) );
		}

		$storage_hash = isset( $storage['storage_hash'] ) ? sanitize_text_field( (string) $storage['storage_hash'] ) : '';
		if ( '' === $storage_hash ) {
			wp_send_json_error( array( 'message' => __( 'Storage directory is not initialized.', 'admin-site-enhancements' ) ) );
		}

		$storage_root_dir = WP_CONTENT_DIR . '/asenha-storage-' . $storage_hash;
		$subdir           = isset( $origin['storage_subdir'] ) ? sanitize_file_name( (string) $origin['storage_subdir'] ) : '';
		if ( '' === $subdir ) {
			$shortid = substr( str_replace( '-', '', (string) $origin_id ), 0, 8 );
			$subdir  = 'origin-' . $shortid;
		}
		$origin_dir = rtrim( (string) $storage_root_dir, '/\\' ) . '/' . $subdir;

		// Hard check: origin must not have any stored archives (zip / meta / parts).
		$found_artifacts = array();
		if ( is_dir( $origin_dir ) ) {
			try {
				$iterator = new DirectoryIterator( $origin_dir );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isFile() ) {
						continue;
					}
					$name = (string) $entry->getFilename();
					if ( preg_match( '/\\.zip$/i', $name ) || preg_match( '/\\.parts\\.json$/i', $name ) || preg_match( '/\\.part\\d+$/i', $name ) ) {
						$found_artifacts[] = $this->sanitize_backup_filename_basename( $name );
					}
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Best-effort only.
			}
		}
		$found_artifacts = array_values( array_filter( array_unique( $found_artifacts ) ) );
		if ( ! empty( $found_artifacts ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'This origin site still has stored backup archives. Please delete all archives first, then try again.', 'admin-site-enhancements' ),
				)
			);
		}

		// Remove origin.
		unset( $origins[ $origin_index ] );
		$storage['origins'] = array_values( $origins );

		// Purge queued notifications for this origin (best-effort).
		if ( isset( $storage['notify_queue'] ) && is_array( $storage['notify_queue'] ) ) {
			foreach ( $storage['notify_queue'] as $k => $item ) {
				if ( is_array( $item ) && isset( $item['origin_id'] ) && (string) $item['origin_id'] === $origin_id ) {
					unset( $storage['notify_queue'][ $k ] );
				}
			}
		}

		$this->save_storage_settings_raw( $storage );

		// Best-effort delete the origin directory (protection files), if present.
		if ( is_dir( $origin_dir ) ) {
			if ( function_exists( 'asenha_site_backup_delete_directory_safe' ) ) {
				asenha_site_backup_delete_directory_safe( $origin_dir, WP_CONTENT_DIR );
			} else {
				// Fallback (best-effort): remove folder only if empty.
				@rmdir( $origin_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}

		wp_send_json_success(
			array(
				'deleted'   => true,
				'origin_id' => $origin_id,
			)
		);
	}

	/**
	 * Initialize admin hooks
	 */
	public function init() {
		// Policy failure notification hook from backup runtime.
		add_action( 'asenha_site_backup_policy_backup_failed', array( $this, 'handle_policy_backup_failure_notification' ), 10, 3 );

		// AJAX handlers for backup operations
		add_action( 'wp_ajax_asenha_start_backup', array( $this, 'ajax_start_backup' ) );
		add_action( 'wp_ajax_asenha_step_backup_worker', array( $this, 'ajax_step_backup_worker' ) );
		add_action( 'wp_ajax_asenha_get_incremental_baselines', array( $this, 'ajax_get_incremental_baselines' ) );
		add_action( 'wp_ajax_asenha_get_backup_progress', array( $this, 'ajax_get_backup_progress' ) );
		add_action( 'wp_ajax_asenha_cancel_backup', array( $this, 'ajax_cancel_backup' ) );
		add_action( 'wp_ajax_asenha_check_cancel_status', array( $this, 'ajax_check_cancel_status' ) );
		add_action( 'wp_ajax_asenha_delete_backup', array( $this, 'ajax_delete_backup' ) );
		add_action( 'wp_ajax_asenha_delete_backup_from_location', array( $this, 'ajax_delete_backup_from_location' ) );
		add_action( 'wp_ajax_asenha_download_backup', array( $this, 'ajax_download_backup' ) );
		add_action( 'wp_ajax_asenha_download_backup_meta', array( $this, 'ajax_download_backup_meta' ) );
		add_action( 'wp_ajax_asenha_download_backup_part', array( $this, 'ajax_download_backup_part' ) );
		add_action( 'wp_ajax_asenha_download_backup_from_location', array( $this, 'ajax_download_backup_from_location' ) );
		add_action( 'wp_ajax_asenha_get_backup_list', array( $this, 'ajax_get_backup_list' ) );
		add_action( 'wp_ajax_asenha_save_backup_archive_note', array( $this, 'ajax_save_backup_archive_note' ) );
		add_action( 'wp_ajax_asenha_get_backup_templates', array( $this, 'ajax_get_backup_templates' ) );
		add_action( 'wp_ajax_asenha_create_backup_template', array( $this, 'ajax_create_backup_template' ) );
		add_action( 'wp_ajax_asenha_update_backup_template', array( $this, 'ajax_update_backup_template' ) );
		add_action( 'wp_ajax_asenha_delete_backup_template', array( $this, 'ajax_delete_backup_template' ) );
		add_action( 'wp_ajax_asenha_get_backup_policies', array( $this, 'ajax_get_backup_policies' ) );
		add_action( 'wp_ajax_asenha_create_backup_policy', array( $this, 'ajax_create_backup_policy' ) );
		add_action( 'wp_ajax_asenha_update_backup_policy', array( $this, 'ajax_update_backup_policy' ) );
		add_action( 'wp_ajax_asenha_delete_backup_policy', array( $this, 'ajax_delete_backup_policy' ) );
		add_action( 'wp_ajax_asenha_toggle_backup_policy', array( $this, 'ajax_toggle_backup_policy' ) );
		add_action( 'wp_ajax_asenha_estimate_backup_policy_storage', array( $this, 'ajax_estimate_backup_policy_storage' ) );
		add_action( 'wp_ajax_asenha_preview_backup_policy_first_run', array( $this, 'ajax_preview_backup_policy_first_run' ) );
		add_action( 'wp_ajax_asenha_run_backup_policy_now', array( $this, 'ajax_run_backup_policy_now' ) );
		add_action( 'wp_ajax_asenha_list_wp_content_children', array( $this, 'ajax_list_wp_content_children' ) );
		add_action( 'wp_ajax_asenha_scan_wp_content_for_templates', array( $this, 'ajax_scan_wp_content_for_templates' ) );
		add_action( 'wp_ajax_asenha_get_db_tables_list', array( $this, 'ajax_get_db_tables_list' ) );
		add_action( 'wp_ajax_asenha_get_backup_locations', array( $this, 'ajax_get_backup_locations' ) );
		add_action( 'wp_ajax_asenha_save_sftp_location', array( $this, 'ajax_save_sftp_location' ) );
		add_action( 'wp_ajax_asenha_create_backup_location', array( $this, 'ajax_create_backup_location' ) );
		add_action( 'wp_ajax_asenha_update_backup_location', array( $this, 'ajax_update_backup_location' ) );
		add_action( 'wp_ajax_asenha_delete_backup_location', array( $this, 'ajax_delete_backup_location' ) );
		add_action( 'wp_ajax_asenha_toggle_backup_location', array( $this, 'ajax_toggle_backup_location' ) );
		add_action( 'wp_ajax_asenha_test_backup_location', array( $this, 'ajax_test_backup_location' ) );
		add_action( 'wp_ajax_asenha_sftp_list_children', array( $this, 'ajax_sftp_list_children' ) );
		add_action( 'wp_ajax_asenha_sftp_create_folder', array( $this, 'ajax_sftp_create_folder' ) );
		add_action( 'wp_ajax_asenha_sftp_delete_folder', array( $this, 'ajax_sftp_delete_folder' ) );

		// AJAX handlers for Storage tab (storage site).
		add_action( 'wp_ajax_asenha_storage_add_origin', array( $this, 'ajax_storage_add_origin' ) );
		add_action( 'wp_ajax_asenha_storage_regenerate_origin_key', array( $this, 'ajax_storage_regenerate_origin_key' ) );
		add_action( 'wp_ajax_asenha_storage_delete_archive', array( $this, 'ajax_storage_delete_archive' ) );
		add_action( 'wp_ajax_asenha_storage_delete_origin', array( $this, 'ajax_storage_delete_origin' ) );

		// AJAX handlers for restore operations
		add_action( 'wp_ajax_asenha_start_restore', array( $this, 'ajax_start_restore' ) );
		add_action( 'wp_ajax_asenha_get_restore_progress', array( $this, 'ajax_get_restore_progress' ) );
		add_action( 'wp_ajax_asenha_continue_restore', array( $this, 'ajax_continue_restore' ) );
		add_action( 'wp_ajax_asenha_upload_backup', array( $this, 'ajax_upload_backup' ) );

		// Chunked upload handlers (used by Restore and Migration tabs).
		add_action( 'wp_ajax_asenha_init_backup_upload', array( $this, 'ajax_init_backup_upload' ) );
		add_action( 'wp_ajax_asenha_upload_backup_chunk', array( $this, 'ajax_upload_backup_chunk' ) );
		add_action( 'wp_ajax_asenha_get_backup_upload_status', array( $this, 'ajax_get_backup_upload_status' ) );
		add_action( 'wp_ajax_asenha_finalize_backup_upload', array( $this, 'ajax_finalize_backup_upload' ) );
		add_action( 'wp_ajax_asenha_abort_backup_upload', array( $this, 'ajax_abort_backup_upload' ) );

		// Async processing handlers (for loopback requests when Action Scheduler unavailable)
		add_action( 'wp_ajax_asenha_process_backup_async', array( $this, 'ajax_process_backup_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_process_backup_async', array( $this, 'ajax_process_backup_async' ) );
		add_action( 'wp_ajax_asenha_process_restore_async', array( $this, 'ajax_process_restore_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_process_restore_async', array( $this, 'ajax_process_restore_async' ) );

		// Nopriv handler for restore progress (works even after DB restore invalidates session)
		add_action( 'wp_ajax_nopriv_asenha_get_restore_progress_noauth', array( $this, 'ajax_get_restore_progress_noauth' ) );
		add_action( 'wp_ajax_asenha_get_restore_progress_noauth', array( $this, 'ajax_get_restore_progress_noauth' ) );
		add_action( 'wp_ajax_nopriv_asenha_continue_restore_noauth', array( $this, 'ajax_continue_restore_noauth' ) );
		add_action( 'wp_ajax_asenha_continue_restore_noauth', array( $this, 'ajax_continue_restore_noauth' ) );
		add_action( 'wp_ajax_nopriv_asenha_cleanup_restore_artifacts_noauth', array( $this, 'ajax_cleanup_restore_artifacts_noauth' ) );
		add_action( 'wp_ajax_asenha_cleanup_restore_artifacts_noauth', array( $this, 'ajax_cleanup_restore_artifacts_noauth' ) );

		// AJAX handlers for migration operations
		add_action( 'wp_ajax_asenha_detect_package_info', array( $this, 'ajax_detect_package_info' ) );
		add_action( 'wp_ajax_asenha_start_migration', array( $this, 'ajax_start_migration' ) );
		add_action( 'wp_ajax_asenha_get_migration_progress', array( $this, 'ajax_get_migration_progress' ) );
		add_action( 'wp_ajax_asenha_create_export_package', array( $this, 'ajax_create_export_package' ) );
		add_action( 'wp_ajax_asenha_process_migration_async', array( $this, 'ajax_process_migration_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_process_migration_async', array( $this, 'ajax_process_migration_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_get_migration_progress_noauth', array( $this, 'ajax_get_migration_progress_noauth' ) );
		add_action( 'wp_ajax_asenha_get_migration_progress_noauth', array( $this, 'ajax_get_migration_progress_noauth' ) );
		// Nopriv handler to (re)kick the standalone Migration DB Runner during DB import.
		add_action( 'wp_ajax_nopriv_asenha_kick_migration_db_runner_noauth', array( $this, 'ajax_kick_migration_db_runner_noauth' ) );
		add_action( 'wp_ajax_asenha_kick_migration_db_runner_noauth', array( $this, 'ajax_kick_migration_db_runner_noauth' ) );
		// Nopriv handler to (re)kick the general migration worker during file/search-replace phases.
		add_action( 'wp_ajax_nopriv_asenha_kick_migration_worker_noauth', array( $this, 'ajax_kick_migration_worker_noauth' ) );
		add_action( 'wp_ajax_asenha_kick_migration_worker_noauth', array( $this, 'ajax_kick_migration_worker_noauth' ) );

		// AJAX handlers for importing full backup archive from a public URL.
		add_action( 'wp_ajax_asenha_start_import_from_url', array( $this, 'ajax_start_import_from_url' ) );
		add_action( 'wp_ajax_asenha_get_import_from_url_progress', array( $this, 'ajax_get_import_from_url_progress' ) );
		add_action( 'wp_ajax_asenha_step_import_from_url', array( $this, 'ajax_step_import_from_url' ) );
		add_action( 'wp_ajax_asenha_process_import_from_url_async', array( $this, 'ajax_process_import_from_url_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_process_import_from_url_async', array( $this, 'ajax_process_import_from_url_async' ) );

		// AJAX handlers for direct transfer operations
		add_action( 'wp_ajax_asenha_generate_transfer_key', array( $this, 'ajax_generate_transfer_key' ) );
		add_action( 'wp_ajax_asenha_initiate_transfer', array( $this, 'ajax_initiate_transfer' ) );
		add_action( 'wp_ajax_asenha_get_transfer_progress', array( $this, 'ajax_get_transfer_progress' ) );
		add_action( 'wp_ajax_asenha_cancel_transfer', array( $this, 'ajax_cancel_transfer' ) );
		add_action( 'wp_ajax_asenha_process_transfer_async', array( $this, 'ajax_process_transfer_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_process_transfer_async', array( $this, 'ajax_process_transfer_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_get_transfer_progress_noauth', array( $this, 'ajax_get_transfer_progress_noauth' ) );
		add_action( 'wp_ajax_asenha_get_transfer_progress_noauth', array( $this, 'ajax_get_transfer_progress_noauth' ) );
		add_action( 'wp_ajax_nopriv_asenha_cleanup_transfer_artifacts_noauth', array( $this, 'ajax_cleanup_transfer_artifacts_noauth' ) );
		add_action( 'wp_ajax_asenha_cleanup_transfer_artifacts_noauth', array( $this, 'ajax_cleanup_transfer_artifacts_noauth' ) );

		// AJAX handler for async transfer package creation (source site)
		add_action( 'wp_ajax_asenha_create_transfer_package_async', array( $this, 'ajax_create_transfer_package_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_create_transfer_package_async', array( $this, 'ajax_create_transfer_package_async' ) );

		// AJAX handler for log operations
		add_action( 'wp_ajax_asenha_clear_logs', array( $this, 'ajax_clear_logs' ) );
		add_action( 'wp_ajax_asenha_save_log_max_entries', array( $this, 'ajax_save_log_max_entries' ) );

		// AJAX handlers for cleanup operations (Clean Up tab)
		add_action( 'wp_ajax_asenha_scan_cleanup_artifacts', array( $this, 'ajax_scan_cleanup_artifacts' ) );
		add_action( 'wp_ajax_asenha_delete_cleanup_artifact', array( $this, 'ajax_delete_cleanup_artifact' ) );
		add_action( 'wp_ajax_asenha_delete_cleanup_group', array( $this, 'ajax_delete_cleanup_group' ) );
		add_action( 'wp_ajax_asenha_delete_all_cleanup_artifacts', array( $this, 'ajax_delete_all_cleanup_artifacts' ) );

		// AJAX handler for emergency restore script download
		add_action( 'wp_ajax_asenha_download_restore_script', array( $this, 'ajax_download_restore_script' ) );
		add_action( 'wp_ajax_asenha_install_restore_script', array( $this, 'ajax_install_restore_script' ) );
		add_action( 'wp_ajax_asenha_uninstall_restore_script', array( $this, 'ajax_uninstall_restore_script' ) );

		// AJAX handlers for Sync operations (Sync tab)
		add_action( 'wp_ajax_asenha_sync_connect', array( $this, 'ajax_sync_connect' ) );
		add_action( 'wp_ajax_asenha_sync_disconnect', array( $this, 'ajax_sync_disconnect' ) );
		add_action( 'wp_ajax_asenha_sync_get_source_inventory', array( $this, 'ajax_sync_get_source_inventory' ) );
		add_action( 'wp_ajax_asenha_sync_resolve_posts_scope', array( $this, 'ajax_sync_resolve_posts_scope' ) );
		add_action( 'wp_ajax_asenha_sync_search_destination_users', array( $this, 'ajax_sync_search_destination_users' ) );
		add_action( 'wp_ajax_asenha_sync_list_source_wp_content_children', array( $this, 'ajax_sync_list_source_wp_content_children' ) );
		add_action( 'wp_ajax_asenha_sync_save_permissions', array( $this, 'ajax_sync_save_permissions' ) );
		add_action( 'wp_ajax_asenha_sync_regenerate_key', array( $this, 'ajax_sync_regenerate_key' ) );
		add_action( 'wp_ajax_asenha_sync_start', array( $this, 'ajax_sync_start' ) );
		add_action( 'wp_ajax_asenha_sync_get_progress', array( $this, 'ajax_sync_get_progress' ) );
		add_action( 'wp_ajax_nopriv_asenha_sync_get_progress_noauth', array( $this, 'ajax_sync_get_progress_noauth' ) );
		add_action( 'wp_ajax_asenha_sync_get_progress_noauth', array( $this, 'ajax_sync_get_progress_noauth' ) );
		add_action( 'wp_ajax_asenha_sync_cancel', array( $this, 'ajax_sync_cancel' ) );
		add_action( 'wp_ajax_asenha_sync_process_async', array( $this, 'ajax_sync_process_async' ) );
		add_action( 'wp_ajax_nopriv_asenha_sync_process_async', array( $this, 'ajax_sync_process_async' ) );

		// Backup watchdog: mirrors the progress-poll archive recovery path for
		// background/policy backups when no admin browser is polling status.
		$this->maybe_schedule_backup_watchdog_for_active_states();

		// Admin notices
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'admin_init', array( $this, 'maybe_delete_leftover_db_runner_scripts' ) );
	}

	/**
	 * Register a 1-minute interval used by the sync watchdog.
	 *
	 * @param array $schedules Existing WP-Cron schedules.
	 * @return array
	 */
	public function add_sync_watchdog_schedule( $schedules ) {
		if ( function_exists( 'asenha_site_backup_add_sync_watchdog_schedule' ) ) {
			return asenha_site_backup_add_sync_watchdog_schedule( $schedules );
		}

		if ( ! isset( $schedules['asenha_sync_minutely'] ) ) {
			$schedules['asenha_sync_minutely'] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => __( 'Every Minute (ASENHA Sync Watchdog)', 'admin-site-enhancements' ),
			);
		}
		return $schedules;
	}

	/**
	 * WP-Cron callback for the sync watchdog. Delegates to the sync service.
	 *
	 * @return void
	 */
	public function sync_watchdog_tick() {
		$sync = new ASENHA_Site_Backup_Sync();
		$sync->watchdog_tick();
	}

	/**
	 * Ensure the backup watchdog has a scheduled WP-Cron event.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function ensure_backup_watchdog_scheduled() {
		if ( function_exists( 'asenha_site_backup_ensure_watchdog_scheduled' ) ) {
			asenha_site_backup_ensure_watchdog_scheduled();
			return;
		}

		$legacy_event = wp_get_scheduled_event( 'asenha_site_backup_watchdog' );
		if ( $legacy_event && ! empty( $legacy_event->schedule ) && 'asenha_backup_minutely' === (string) $legacy_event->schedule ) {
			wp_clear_scheduled_hook( 'asenha_site_backup_watchdog' );
		}

		if ( ! wp_next_scheduled( 'asenha_site_backup_watchdog' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'asenha_site_backup_watchdog' );
		}
	}

	/**
	 * Reset idle bookkeeping for the backup watchdog.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function reset_backup_watchdog_idle_marker() {
		delete_option( 'asenha_site_backup_watchdog_idle_since' );
		delete_option( 'asenha_site_backup_watchdog_idle_ticks' );
	}

	/**
	 * Unschedule the backup watchdog only after several confirmed idle ticks.
	 *
	 * A single scan can miss state during long policy runs because of path changes,
	 * file visibility timing, or transient JSON read failures. Keep the safety net
	 * alive unless idleness is stable across multiple cron ticks.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function maybe_unschedule_backup_watchdog() {
		$now        = time();
		$idle_since = (int) get_option( 'asenha_site_backup_watchdog_idle_since', 0 );
		$idle_ticks = (int) get_option( 'asenha_site_backup_watchdog_idle_ticks', 0 );

		if ( $idle_since <= 0 ) {
			$idle_since = $now;
		}

		$idle_ticks++;
		update_option( 'asenha_site_backup_watchdog_idle_since', $idle_since, false );
		update_option( 'asenha_site_backup_watchdog_idle_ticks', $idle_ticks, false );

		if ( $idle_ticks < 5 || ( $now - $idle_since ) < ( 5 * MINUTE_IN_SECONDS ) ) {
			$this->ensure_backup_watchdog_scheduled();
			return;
		}

		wp_clear_scheduled_hook( 'asenha_site_backup_watchdog' );
		$this->reset_backup_watchdog_idle_marker();
	}

	/**
	 * Get candidate directories that may contain backup state files.
	 *
	 * @since 8.7.0
	 *
	 * @return array<int,string>
	 */
	private function get_backup_watchdog_directories() {
		$dirs        = array();
		$current_dir = $this->helper->get_backup_directory();
		if ( '' !== $current_dir && is_dir( $current_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			$dirs[] = $current_dir;
		}

		$prefix = method_exists( $this->helper, 'get_backup_dir_prefix' ) ? $this->helper->get_backup_dir_prefix() : 'asenha-backups-';
		$found  = glob( trailingslashit( WP_CONTENT_DIR ) . $prefix . '*', GLOB_ONLYDIR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_glob
		if ( ! is_array( $found ) ) {
			$found = array();
			try {
				$iterator = new DirectoryIterator( WP_CONTENT_DIR );
				foreach ( $iterator as $entry ) {
					if ( $entry->isDot() || ! $entry->isDir() ) {
						continue;
					}

					$name = $entry->getFilename();
					if ( 0 !== strpos( $name, $prefix ) ) {
						continue;
					}

					$found[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$found = array();
			}
		}

		foreach ( $found as $dir ) {
			if ( is_string( $dir ) && '' !== $dir && is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
				$dirs[] = $dir;
			}
		}

		return array_values( array_unique( array_map( 'untrailingslashit', $dirs ) ) );
	}

	/**
	 * Get all known backup state files for watchdog scanning.
	 *
	 * @since 8.7.0
	 *
	 * @return array<int,string>
	 */
	private function get_backup_watchdog_state_files() {
		$state_files = array();
		$dirs        = $this->get_backup_watchdog_directories();

		foreach ( $dirs as $dir ) {
			$files = glob( trailingslashit( $dir ) . 'backup_state_*.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_glob
			if ( ! is_array( $files ) ) {
				$files = array();
				try {
					$iterator = new DirectoryIterator( $dir );
					foreach ( $iterator as $entry ) {
						if ( $entry->isDot() || ! $entry->isFile() ) {
							continue;
						}

						$name = $entry->getFilename();
						if ( 0 !== strpos( $name, 'backup_state_' ) || '.json' !== substr( $name, -5 ) ) {
							continue;
						}

						$files[] = $entry->getPathname();
					}
				} catch ( Exception $e ) {
					$files = array();
				}
			}

			foreach ( $files as $file ) {
				if ( is_string( $file ) && '' !== $file ) {
					$state_files[] = $file;
				}
			}
		}

		return array_values( array_unique( $state_files ) );
	}

	/**
	 * Re-schedule the watchdog when active backup states already exist.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function maybe_schedule_backup_watchdog_for_active_states() {
		$state_files = $this->get_backup_watchdog_state_files();
		if ( empty( $state_files ) ) {
			return;
		}

		foreach ( $state_files as $state_file ) {
			if ( ! is_string( $state_file ) || '' === $state_file || ! file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				continue;
			}

			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content || '' === $content ) {
				continue;
			}

			$backup_state = json_decode( (string) $content, true );
			if ( ! is_array( $backup_state ) ) {
				continue;
			}

			$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
			if ( in_array( $status, array( 'starting', 'running' ), true ) ) {
				$this->reset_backup_watchdog_idle_marker();
				$this->ensure_backup_watchdog_scheduled();
				return;
			}
		}
	}

	/**
	 * Determine whether an archive state is old enough for watchdog recovery checks.
	 *
	 * This mirrors the stale-age gate used by maybe_resume_stalled_backup_archive() without
	 * mutating heartbeat state before that method performs its safety checks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param array  $backup_state Backup state.
	 * @return bool
	 */
	private function is_backup_archive_state_stale_for_watchdog( $backup_id, $backup_state ) {
		if ( empty( $backup_id ) || ! is_array( $backup_state ) ) {
			return false;
		}

		if ( empty( $backup_state['status'] ) || 'running' !== (string) $backup_state['status'] ) {
			return false;
		}

		if ( empty( $backup_state['current_step'] ) || 'archive' !== (string) $backup_state['current_step'] ) {
			return false;
		}

		$heartbeat_at = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
		$updated_at   = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		$last_activity = max( $heartbeat_at, $updated_at );
		if ( $last_activity <= 0 ) {
			return false;
		}

		$stall_threshold = (int) apply_filters( 'asenha_site_backup_stall_threshold_seconds', 90, $backup_id );
		return ( time() - $last_activity ) >= $stall_threshold;
	}

	/**
	 * Determine whether a database-export state is old enough for watchdog recovery checks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param array  $backup_state Backup state.
	 * @return bool
	 */
	private function is_backup_database_state_stale_for_watchdog( $backup_id, $backup_state ) {
		if ( empty( $backup_id ) || ! is_array( $backup_state ) ) {
			return false;
		}

		if ( empty( $backup_state['status'] ) || 'running' !== (string) $backup_state['status'] ) {
			return false;
		}

		if ( empty( $backup_state['current_step'] ) || 'database' !== (string) $backup_state['current_step'] ) {
			return false;
		}

		$heartbeat_at  = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
		$updated_at    = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		$last_activity = max( $heartbeat_at, $updated_at );
		if ( $last_activity <= 0 ) {
			return false;
		}

		$stall_threshold = (int) apply_filters( 'asenha_site_backup_stall_threshold_seconds', 90, $backup_id );
		return ( time() - $last_activity ) >= $stall_threshold;
	}

	/**
	 * Log a compact watchdog tick summary.
	 *
	 * @since 8.7.0
	 *
	 * @param array $details Tick counters and scheduling details.
	 * @return void
	 */
	private function log_backup_watchdog_tick_outcome( $details ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$details = is_array( $details ) ? $details : array();
		$logger  = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			'info',
			__( 'Backup watchdog tick completed.', 'admin-site-enhancements' ),
			$details
		);
	}

	/**
	 * WP-Cron callback that resumes stale archive workers when no UI is polling.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function backup_watchdog_tick() {
		$backup_dir  = $this->helper->get_backup_directory();
		$state_files = $this->get_backup_watchdog_state_files();
		$stats       = array(
			'state_files'                   => count( $state_files ),
			'active_count'                  => 0,
			'ambiguous_count'               => 0,
			'stale_database_count'          => 0,
			'stale_archive_count'           => 0,
			'stale_without_respawn_count'   => 0,
			'respawn_attempted_count'       => 0,
			'respawn_succeeded_count'       => 0,
			'respawn_failed_count'          => 0,
			'next_single_event_timestamp'   => 0,
		);

		if ( empty( $state_files ) ) {
			$this->maybe_unschedule_backup_watchdog();
			$stats['next_single_event_timestamp'] = (int) wp_next_scheduled( 'asenha_site_backup_watchdog' );
			$this->log_backup_watchdog_tick_outcome( $stats );
			return;
		}

		$active_found      = false;
		$ambiguous         = false;
		$ambiguous_recent  = false;
		$ambiguous_max_age = 6 * HOUR_IN_SECONDS;
		$now               = time();

		foreach ( $state_files as $state_file ) {
			if ( ! is_string( $state_file ) || '' === $state_file || ! file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				continue;
			}

			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content || '' === $content ) {
				$ambiguous = true;
				$stats['ambiguous_count']++;
				$mtime = filemtime( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filemtime
				if ( false !== $mtime && ( $now - (int) $mtime ) < $ambiguous_max_age ) {
					$ambiguous_recent = true;
				}
				continue;
			}

			$backup_state = json_decode( (string) $content, true );
			if ( ! is_array( $backup_state ) ) {
				$ambiguous = true;
				$stats['ambiguous_count']++;
				$mtime = filemtime( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filemtime
				if ( false !== $mtime && ( $now - (int) $mtime ) < $ambiguous_max_age ) {
					$ambiguous_recent = true;
				}
				continue;
			}

			$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
			if ( ! in_array( $status, array( 'starting', 'running' ), true ) ) {
				continue;
			}

			$state_policy_id = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
			if ( '' !== $state_policy_id && false === $this->get_stored_policy( $state_policy_id ) ) {
				$this->cancel_deleted_policy_backup_states( $state_policy_id );
				continue;
			}

			$active_found = true;
			$stats['active_count']++;
			$backup_id    = isset( $backup_state['id'] ) ? sanitize_text_field( (string) $backup_state['id'] ) : '';
			if ( '' === $backup_id ) {
				$filename = basename( (string) $state_file );
				if ( preg_match( '/^backup_state_(.+)\.json$/', $filename, $matches ) ) {
					$backup_id = sanitize_text_field( (string) $matches[1] );
				}
			}

			if ( '' === $backup_id || ! wp_is_uuid( $backup_id ) ) {
				continue;
			}

			$before_init_attempts = isset( $backup_state['init_recovery_attempts'] ) ? max( 0, (int) $backup_state['init_recovery_attempts'] ) : 0;
			$backup_state         = $this->maybe_recover_stalled_backup_initializing( $backup_id, $backup_state, 'watchdog' );
			$after_init_attempts  = isset( $backup_state['init_recovery_attempts'] ) ? max( 0, (int) $backup_state['init_recovery_attempts'] ) : 0;
			$init_respawned       = ( $after_init_attempts > $before_init_attempts );

			if ( $init_respawned ) {
				$stats['respawn_attempted_count']++;
				$stats['respawn_succeeded_count']++;
				$state_backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $backup_dir;
				set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
				$this->helper->save_backup_state_file( $backup_id, $backup_state, $state_backup_dir );
				continue;
			}

			$is_stale_database     = $this->is_backup_database_state_stale_for_watchdog( $backup_id, $backup_state );
			$is_stale_archive      = $this->is_backup_archive_state_stale_for_watchdog( $backup_id, $backup_state );
			$before_db_attempts    = isset( $backup_state['db_resume_attempts'] ) ? max( 0, (int) $backup_state['db_resume_attempts'] ) : 0;
			$before_attempts       = isset( $backup_state['archive_resume_attempts'] ) ? max( 0, (int) $backup_state['archive_resume_attempts'] ) : 0;
			$before_heartbeat_at   = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
			$before_updated_at     = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
			$before_last_activity  = max( $before_heartbeat_at, $before_updated_at );
			if ( $is_stale_database ) {
				$stats['stale_database_count']++;
			}
			if ( $is_stale_archive ) {
				$stats['stale_archive_count']++;
			}

			$backup_state  = $this->maybe_resume_stalled_backup_database( $backup_id, $backup_state );
			$after_db_attempts_mid = isset( $backup_state['db_resume_attempts'] ) ? max( 0, (int) $backup_state['db_resume_attempts'] ) : 0;
			if ( $after_db_attempts_mid > $before_db_attempts ) {
				$stats['respawn_attempted_count']++;
				$after_heartbeat_at = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
				$after_status       = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
				if ( 'failed' === $after_status || $after_heartbeat_at <= $before_last_activity ) {
					$stats['respawn_failed_count']++;
				} else {
					$stats['respawn_succeeded_count']++;
				}
				$state_backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $backup_dir;
				set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
				$this->helper->save_backup_state_file( $backup_id, $backup_state, $state_backup_dir );
				continue;
			}

			$updated_state = $this->maybe_resume_stalled_backup_archive( $backup_id, $backup_state );
			if ( is_array( $updated_state ) ) {
				$after_db_attempts   = isset( $updated_state['db_resume_attempts'] ) ? max( 0, (int) $updated_state['db_resume_attempts'] ) : 0;
				$after_attempts      = isset( $updated_state['archive_resume_attempts'] ) ? max( 0, (int) $updated_state['archive_resume_attempts'] ) : 0;
				$after_heartbeat_at  = isset( $updated_state['heartbeat_at'] ) ? (int) $updated_state['heartbeat_at'] : 0;
				$after_status        = isset( $updated_state['status'] ) ? sanitize_key( (string) $updated_state['status'] ) : '';
				$respawn_attempted   = ( $after_attempts > $before_attempts ) || ( $after_db_attempts > $before_db_attempts );

				if ( $respawn_attempted ) {
					$stats['respawn_attempted_count']++;
					if ( 'failed' === $after_status || $after_heartbeat_at <= $before_last_activity ) {
						$stats['respawn_failed_count']++;
					} else {
						$stats['respawn_succeeded_count']++;
					}
				} elseif ( $is_stale_archive || $is_stale_database ) {
					$stats['stale_without_respawn_count']++;
					if ( 'failed' === $after_status ) {
						$stats['respawn_failed_count']++;
					}
				}

				$state_backup_dir = isset( $updated_state['backup_dir'] ) ? (string) $updated_state['backup_dir'] : $backup_dir;
				set_transient( 'asenha_backup_state_' . $backup_id, $updated_state, HOUR_IN_SECONDS );
				$this->helper->save_backup_state_file( $backup_id, $updated_state, $state_backup_dir );
			}
		}

		if ( $active_found ) {
			$this->reset_backup_watchdog_idle_marker();
			$this->ensure_backup_watchdog_scheduled();
		} elseif ( $ambiguous && $ambiguous_recent ) {
			$this->reset_backup_watchdog_idle_marker();
			$this->ensure_backup_watchdog_scheduled();
		} else {
			$this->maybe_unschedule_backup_watchdog();
		}

		$stats['next_single_event_timestamp'] = (int) wp_next_scheduled( 'asenha_site_backup_watchdog' );
		$this->log_backup_watchdog_tick_outcome( $stats );
	}

	/**
	 * Log a rate-limited diagnostic when restore progress state can't be found.
	 *
	 * This helps diagnose cases where the restore continues in the background but the UI
	 * freezes because the progress endpoints can't locate the restore state JSON file.
	 *
	 * Note: This method must be safe to call even during/after database restore when
	 * transients or DB writes may be unreliable.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id Restore ID.
	 * @param string $context    Context string (e.g. 'noauth', 'auth', 'continue_noauth').
	 * @return void
	 */
	private function maybe_log_restore_progress_not_found( $restore_id, $context ) {
		if ( empty( $restore_id ) ) {
			return;
		}

		// Best-effort rate limiting (may fail if DB is temporarily unavailable).
		$rate_key = 'asenha_restore_state_not_found_' . substr( md5( $context . '|' . $restore_id ), 0, 20 );
		$logged   = get_transient( $rate_key );
		if ( false !== $logged ) {
			return;
		}
		set_transient( $rate_key, 1, 10 * MINUTE_IN_SECONDS );

		$mapping_file       = WP_CONTENT_DIR . '/asenha-restore-dirs.json';
		$mapping_file_exist = file_exists( $mapping_file );
		$mapped_dir         = $this->helper->get_restore_dir_mapping( $restore_id );
		$mapped_dir_exist   = ( false !== $mapped_dir && is_string( $mapped_dir ) && is_dir( $mapped_dir ) );

		$expected_state_file = '';
		$expected_exist      = false;
		if ( false !== $mapped_dir && is_string( $mapped_dir ) ) {
			$expected_state_file = trailingslashit( $mapped_dir ) . 'restore_state_' . sanitize_file_name( $restore_id ) . '.json';
			$expected_exist      = file_exists( $expected_state_file );
		}

		$details = array(
			'backup_id'           => $restore_id, // Store in backup_id column for easier correlation.
			'restore_id'          => $restore_id,
			'context'             => sanitize_text_field( $context ),
			'mapping_file_exists' => $mapping_file_exist,
			'mapped_dir_found'    => ( false !== $mapped_dir ),
			'mapped_dir_exists'   => $mapped_dir_exist,
			'expected_state_file' => $expected_state_file,
			'expected_file_exists'=> $expected_exist,
		);

		// Log to the plugin logs table if available (best-effort).
		if ( class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'restore',
				'warning',
				__( 'Restore progress state could not be found while restore may still be running.', 'admin-site-enhancements' ),
				$details
			);
		}

		// Also log to PHP error log (best-effort) for hosts where DB logging is unavailable.
		if ( function_exists( 'error_log' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ASE Backup: restore progress state not found - ' . wp_json_encode( $details ) );
		}
	}

	/**
	 * AJAX: Start a backup
	 */
	public function ajax_start_backup() {
		$is_internal_policy_run = $this->is_valid_internal_policy_start_request();

		// Verify nonce/capabilities for regular admin requests.
		if ( ! $is_internal_policy_run ) {
			if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
				wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
			}
		}

		// Get backup type
		$backup_type = isset( $_POST['backup_type'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_type'] ) ) : 'full';
		$policy_id   = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		if ( '' !== $policy_id && ! wp_is_uuid( $policy_id ) ) {
			$policy_id = '';
		}
		$policy_title = '';
		if ( '' !== $policy_id ) {
			$policy = $this->get_stored_policy( $policy_id );
			if ( $is_internal_policy_run && false === $policy ) {
				wp_send_json_error( array( 'message' => __( 'Policy not found.', 'admin-site-enhancements' ) ) );
			}

			if ( is_array( $policy ) && ! empty( $policy['title'] ) ) {
				$policy_title = sanitize_text_field( (string) $policy['title'] );
			}
		}
		$backup_method = isset( $_POST['backup_method'] ) ? sanitize_key( (string) wp_unslash( $_POST['backup_method'] ) ) : 'baseline';
		$base_filename = $this->get_request_filename_basename( $_POST, 'base_filename' );
		$multipart_enabled   = ! empty( $_POST['multipart_enabled'] );
		$multipart_part_bytes = isset( $_POST['multipart_part_bytes'] ) ? (int) wp_unslash( $_POST['multipart_part_bytes'] ) : 0;
		$zip_diagnostic_mode = false;
		if ( ! $is_internal_policy_run && isset( $_POST['zip_diagnostic_mode'] ) && (int) wp_unslash( $_POST['zip_diagnostic_mode'] ) === 1 ) {
			$zip_diagnostic_mode = true;
		}

		$archive_encryption_enabled = ! empty( $_POST['archive_encryption_enabled'] );
		$archive_encryption_algo = $archive_encryption_enabled ? 'aes-256' : '';
		$archive_encryption_passphrase = isset( $_POST['archive_encryption_passphrase'] ) ? (string) wp_unslash( $_POST['archive_encryption_passphrase'] ) : '';
		$archive_encryption_passphrase_confirm = isset( $_POST['archive_encryption_passphrase_confirm'] ) ? (string) wp_unslash( $_POST['archive_encryption_passphrase_confirm'] ) : '';
		$archive_encryption_secret_for_backup = '';
		$backup_note = '';
		if ( ! $is_internal_policy_run && 'incremental' !== $backup_method && isset( $_POST['backup_note'] ) ) {
			$raw_backup_note = (string) wp_unslash( $_POST['backup_note'] );
			if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
				$archives_index = new ASENHA_Site_Backup_Archives_Index();
				$backup_note    = $archives_index->normalize_backup_note_for_storage( $raw_backup_note );
			} else {
				$backup_note = wp_kses_post( $raw_backup_note );
			}
		}

		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup type.', 'admin-site-enhancements' ) ) );
		}

		// Incremental backup is supported for Full and Files only.
		if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
			$backup_method = 'baseline';
		}
		if ( 'database' === $backup_type ) {
			$backup_method = 'baseline';
			$base_filename = '';
		}

		// Optional: apply template exclusions.
		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		$template_pattern       = 'exclude';
		$included_tables        = array();
		$included_wp_content_paths = array();
		$excluded_tables = array();
		$excluded_wp_content_paths = array();
		$db_is_complete = true;

		if ( '' !== $template_id ) {
			global $wpdb;
			$templates = new ASENHA_Site_Backup_Templates();
			$template  = $templates->get_template( $template_id );
			if ( false === $template ) {
				wp_send_json_error( array( 'message' => __( 'Template not found.', 'admin-site-enhancements' ) ) );
			}

			$template_type = isset( $template['type'] ) ? (string) $template['type'] : '';
			if ( $template_type !== $backup_type ) {
				wp_send_json_error( array( 'message' => __( 'Template type does not match the selected backup type.', 'admin-site-enhancements' ) ) );
			}

			$template_pattern = isset( $template['pattern'] ) ? sanitize_text_field( (string) $template['pattern'] ) : 'exclude';
			if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
				$template_pattern = 'exclude';
			}

			// Stored selection lists (historically named "excluded_*"; semantics depend on pattern).
			$selected_tables = array();
			if ( isset( $template['excluded_tables'] ) && is_array( $template['excluded_tables'] ) ) {
				$selected_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_tables'] ) ) );
			}
			$selected_wp_content_paths = array();
			if ( isset( $template['excluded_wp_content_paths'] ) && is_array( $template['excluded_wp_content_paths'] ) ) {
				$selected_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_wp_content_paths'] ) ) );
			}

			if ( 'include' === $template_pattern ) {
				$included_tables           = $selected_tables;
				$included_wp_content_paths = $selected_wp_content_paths;
				$excluded_tables           = array();
				$excluded_wp_content_paths = array();
			} else {
				$excluded_tables           = $selected_tables;
				$excluded_wp_content_paths = $selected_wp_content_paths;
				$included_tables           = array();
				$included_wp_content_paths = array();
			}

			// Enforce type constraints even if template payload contains irrelevant keys.
			if ( 'database' === $backup_type ) {
				$included_wp_content_paths = array();
				$excluded_wp_content_paths = array();
			}
			if ( 'files' === $backup_type ) {
				$included_tables = array();
				$excluded_tables = array();
				$db_is_complete  = true;
			} else {
				if ( 'include' === $template_pattern ) {
					$db_handler = new ASENHA_Site_Backup_DB_Handler();
					$tables     = $db_handler->get_tables();

					$all_keys = array();
					foreach ( (array) $tables as $full ) {
						$full = (string) $full;
						if ( '' === $full ) {
							continue;
						}
						$key = $full;
						if ( '' !== $wpdb->prefix && 0 === strpos( $full, $wpdb->prefix ) ) {
							$key = substr( $full, strlen( $wpdb->prefix ) );
						}
						$all_keys[] = $key;
					}
					$all_keys = array_values( array_unique( $all_keys ) );

					$included_set = array();
					foreach ( (array) $included_tables as $k ) {
						$k = sanitize_text_field( (string) $k );
						if ( '' !== $k ) {
							$included_set[ $k ] = true;
						}
					}

					$db_is_complete = true;
					foreach ( $all_keys as $k ) {
						if ( empty( $included_set[ $k ] ) ) {
							$db_is_complete = false;
							break;
						}
					}
				} else {
					$db_is_complete = empty( $excluded_tables );
				}
			}
		}

		// Compute a stable template scope hash for incremental chaining.
		$template_scope_hash = $this->helper->compute_template_scope_hash(
			$backup_type,
			$template_pattern,
			$included_tables,
			$included_wp_content_paths,
			$excluded_tables,
			$excluded_wp_content_paths
		);
		if ( '' === $template_scope_hash ) {
			// Very defensive fallback (should not occur).
			$template_scope_hash = hash( 'sha256', wp_json_encode( array( $backup_type, $template_pattern, $included_tables, $included_wp_content_paths, $excluded_tables, $excluded_wp_content_paths ) ) );
		}

		// Validate multipart settings (opt-in only). For incrementals, values may be overwritten from baseline later.
		$allowed_part_sizes = array(
			10 * 1024 * 1024,
			100 * 1024 * 1024,
			256 * 1024 * 1024,
			512 * 1024 * 1024,
		);
		if ( $multipart_enabled && ! in_array( $multipart_part_bytes, $allowed_part_sizes, true ) ) {
			$multipart_part_bytes = 256 * 1024 * 1024;
		}

		if ( 'incremental' !== $backup_method && $archive_encryption_enabled ) {
			if ( '' === $archive_encryption_passphrase ) {
				wp_send_json_error( array( 'message' => __( 'Please enter an archive encryption passphrase.', 'admin-site-enhancements' ) ) );
			}

			if ( '' !== $archive_encryption_passphrase_confirm && $archive_encryption_passphrase !== $archive_encryption_passphrase_confirm ) {
				wp_send_json_error( array( 'message' => __( 'Archive encryption passphrases do not match.', 'admin-site-enhancements' ) ) );
			}
			$archive_encryption_secret_for_backup = $archive_encryption_passphrase;
		}

		// Destination selection (Backup tab > Create).
		$location_local  = ! isset( $_POST['location_local'] ) || ! empty( $_POST['location_local'] );
		$location_remote = ! empty( $_POST['location_remote'] );

		$remote_ids_raw = array();
		if ( isset( $_POST['location_remote_location_ids'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$remote_ids_raw = wp_unslash( $_POST['location_remote_location_ids'] );
		}
		$remote_ids_raw = is_array( $remote_ids_raw ) ? $remote_ids_raw : array();
		$remote_ids     = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $remote_ids_raw ) ) ) );

		$valid_remote_ids = array();
		// For incrementals we enforce destinations based on the selected baseline later.
		if ( 'incremental' !== $backup_method ) {
			if ( ! $location_local && ( ! $location_remote || empty( $remote_ids ) ) ) {
				wp_send_json_error( array( 'message' => __( 'Please select at least one destination (Local storage and/or one or more remote locations).', 'admin-site-enhancements' ) ) );
			}
		}

		if ( $location_remote && 'incremental' !== $backup_method ) {
			if ( empty( $remote_ids ) ) {
				wp_send_json_error( array( 'message' => __( 'Please select at least one remote location.', 'admin-site-enhancements' ) ) );
			}

			if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
				wp_send_json_error( array( 'message' => __( 'Remote locations are not available.', 'admin-site-enhancements' ) ) );
			}

			$locations_store = new ASENHA_Site_Backup_Locations();
			foreach ( $remote_ids as $location_id ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' === $location_id ) {
					continue;
				}

				$remote = $locations_store->get_remote_location( $location_id );
				if ( false === $remote || ! is_array( $remote ) ) {
					wp_send_json_error( array( 'message' => __( 'One or more selected remote locations were not found.', 'admin-site-enhancements' ) ) );
				}

				$type    = isset( $remote['type'] ) ? (string) $remote['type'] : '';
				$enabled = ! empty( $remote['enabled'] );
				if ( ! $enabled ) {
					wp_send_json_error( array( 'message' => __( 'One or more selected remote locations are not available for backups.', 'admin-site-enhancements' ) ) );
				}

				$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
				$connection_state = isset( $cfg['connection_state'] ) ? sanitize_key( (string) $cfg['connection_state'] ) : '';

				if ( 'sftp' === $type ) {
					if ( 'connected' !== $connection_state ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected SFTP locations are not connected. Please edit the location, click Test connection, then try again.', 'admin-site-enhancements' ),
							)
						);
					}

					$safe = $locations_store->get_sftp_settings_safe( $location_id );
					if ( is_wp_error( $safe ) ) {
						wp_send_json_error( array( 'message' => $safe->get_error_message() ) );
					}

					$pw_set = isset( $safe['password_is_set'] ) ? (bool) $safe['password_is_set'] : false;
					if ( ! $pw_set ) {
						wp_send_json_error( array( 'message' => __( 'One or more selected SFTP locations are missing a password. Please edit the location and save the password, then try again.', 'admin-site-enhancements' ) ) );
					}
				} elseif ( 'webdav' === $type ) {
					if ( 'connected' !== $connection_state ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected WebDAV locations are not connected. Please edit the location, click Test connection, then try again.', 'admin-site-enhancements' ),
							)
						);
					}

					$safe = $locations_store->get_webdav_settings_safe( $location_id );
					if ( is_wp_error( $safe ) ) {
						wp_send_json_error( array( 'message' => $safe->get_error_message() ) );
					}

					$pw_set = isset( $safe['password_is_set'] ) ? (bool) $safe['password_is_set'] : false;
					if ( ! $pw_set ) {
						wp_send_json_error( array( 'message' => __( 'One or more selected WebDAV locations are missing a password. Please edit the location and save the password, then try again.', 'admin-site-enhancements' ) ) );
					}
				} elseif ( 'wp_site' === $type ) {
					if ( 'connected' !== $connection_state ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected WP Site locations are not connected. Please edit the location, click Test connection, then try again.', 'admin-site-enhancements' ),
							)
						);
					}

					$storage_site_url  = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
					$storage_origin_id = isset( $cfg['storage_origin_id'] ) ? sanitize_text_field( (string) $cfg['storage_origin_id'] ) : '';
					$storage_base_url  = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';

					$storage_site_url = untrailingslashit( $storage_site_url );
					$storage_base_url = untrailingslashit( $storage_base_url );

					if ( '' === $storage_site_url || '' === $storage_origin_id || '' === $storage_base_url || ! wp_is_uuid( $storage_origin_id ) ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected WP Site locations are not fully configured. Please edit the location and save it again.', 'admin-site-enhancements' ),
							)
						);
					}

					$secret = $locations_store->get_wp_site_secret_plaintext( $location_id );
					if ( '' === $secret ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected WP Site locations are missing a secret key. Please edit the location and re-save the secret key, then try again.', 'admin-site-enhancements' ),
							)
						);
					}
				} elseif ( 'google_drive' === $type ) {
					$client_id = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
					$client_secret = $locations_store->get_google_drive_client_secret_plaintext( $location_id );
					$refresh_token = $locations_store->get_google_drive_refresh_token_plaintext( $location_id );

					if ( '' === $client_id || '' === $client_secret ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected Google Drive locations are missing client credentials. Please edit the location and save the Client ID and Client secret, then try again.', 'admin-site-enhancements' ),
							)
						);
					}
					if ( '' === $refresh_token ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected Google Drive locations are not connected. Please edit the location, click Connect, then try again.', 'admin-site-enhancements' ),
							)
						);
					}
				} elseif ( 'dropbox' === $type ) {
					$app_key      = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
					$app_secret   = $locations_store->get_dropbox_app_secret_plaintext( $location_id );
					$refresh_token = $locations_store->get_dropbox_refresh_token_plaintext( $location_id );

					if ( '' === $app_key || '' === $app_secret ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected Dropbox locations are missing app credentials. Please edit the location and save the App key and App secret, then try again.', 'admin-site-enhancements' ),
							)
						);
					}
					if ( '' === $refresh_token ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected Dropbox locations are not connected. Please edit the location, click Connect, then try again.', 'admin-site-enhancements' ),
							)
						);
					}
				} elseif ( in_array( $type, array( 's3', 's3_compatible' ), true ) ) {
					$type_label = ( 's3_compatible' === $type ) ? __( 'S3-compatible storage', 'admin-site-enhancements' ) : __( 'Amazon S3', 'admin-site-enhancements' );
					if ( 'connected' !== $connection_state ) {
						wp_send_json_error(
							array(
								/* translators: %s: remote storage type label */
								'message' => sprintf( __( 'One or more selected %s locations are not connected. Please edit the location, click Test connection, then try again.', 'admin-site-enhancements' ), $type_label ),
							)
						);
					}

					$bucket        = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
					$region        = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
					$access_key_id = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
					$endpoint_url  = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';

					if ( '' === $bucket || '' === $access_key_id ) {
						wp_send_json_error(
							array(
								/* translators: %s: remote storage type label */
								'message' => sprintf( __( 'One or more selected %s locations are missing required credentials. Please edit the location and save the bucket and access key ID, then try again.', 'admin-site-enhancements' ), $type_label ),
							)
						);
					}
					if ( 's3_compatible' === $type && '' === $endpoint_url ) {
						wp_send_json_error(
							array(
								'message' => __( 'One or more selected S3-compatible storage locations are missing an endpoint URL. Please edit the location and save it again.', 'admin-site-enhancements' ),
							)
						);
					}

					$bucket = strtolower( trim( (string) $bucket ) );
					if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket ) ) {
						wp_send_json_error(
							array(
								'message' => ( 's3_compatible' === $type )
									? __( 'One or more selected S3-compatible storage locations have an invalid bucket. Please edit the location and save it again.', 'admin-site-enhancements' )
									: __( 'One or more selected Amazon S3 locations have an invalid bucket. Bucket must be a bucket name (not an ARN). Please edit the location and save it again.', 'admin-site-enhancements' ),
							)
						);
					}

					$secret_access_key = ( 's3_compatible' === $type )
						? $locations_store->get_s3_compatible_secret_access_key_plaintext( $location_id )
						: $locations_store->get_s3_secret_access_key_plaintext( $location_id );
					if ( '' === $secret_access_key ) {
						wp_send_json_error(
							array(
								'message' => ( 's3_compatible' === $type )
									? __( 'One or more selected S3-compatible storage locations are missing the secret access key. Please edit the location and re-save the secret access key, then try again.', 'admin-site-enhancements' )
									: __( 'One or more selected Amazon S3 locations are missing the secret access key. Please edit the location and re-save the secret access key, then try again.', 'admin-site-enhancements' ),
							)
						);
					}

					$region = sanitize_text_field( (string) $region );
				} else {
					wp_send_json_error( array( 'message' => __( 'One or more selected remote locations are not available for backups.', 'admin-site-enhancements' ) ) );
				}

				$valid_remote_ids[] = $location_id;
			}
		}

		// Check if backup directory is writable
		if ( ! $this->helper->is_backup_directory_writable() ) {
			// Try to create it
			$result = $this->helper->create_backup_directory();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
		}

		// Generate backup ID
		$backup_id = wp_generate_uuid4();
		$backup_dir = $this->helper->get_backup_directory();

		// Resolve incremental baseline + parent snapshot if requested.
		$chain_id            = '';
		$resolved_base       = '';
		$resolved_parent     = '';
		$resolved_parent_snapshot_path = '';
		$sequence            = 0;

		if ( 'incremental' === $backup_method ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
				wp_send_json_error( array( 'message' => __( 'Incremental backups are not available.', 'admin-site-enhancements' ) ) );
			}

			$index = new ASENHA_Site_Backup_Archives_Index();
			$backups = $index->get_backups();
			$policy_scoped_incremental = ( '' !== $policy_id );
			$policy_baseline_required_message = __( 'No eligible baseline backup found for this template scope. Please run a baseline backup first.', 'admin-site-enhancements' );
			if ( $policy_scoped_incremental ) {
				$policy_label = '' !== $policy_title ? $policy_title : $policy_id;
				$policy_baseline_required_message = sprintf(
					/* translators: %s: backup policy title or ID */
					__( 'No eligible baseline backup found for backup policy "%s". Please run a baseline backup for this policy first.', 'admin-site-enhancements' ),
					$policy_label
				);
			}

			// Find eligible baselines for this scope.
			$eligible_baselines = array();
			foreach ( (array) $backups as $fn => $meta ) {
				if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
					continue;
				}

				$ts = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
				if ( '' === $ts || $ts !== $template_scope_hash ) {
					continue;
				}

				$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
				$parsed = $this->helper->get_backup_type_from_filename( $fn );
				$is_inc = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );

				// Treat missing backup_method as baseline for non-incremental filenames (legacy).
				if ( '' === $bm ) {
					$bm = $is_inc ? 'incremental' : 'baseline';
				}

				if ( 'baseline' !== $bm ) {
					continue;
				}

				$ptype = is_array( $parsed ) && isset( $parsed['type'] ) ? (string) $parsed['type'] : 'unknown';
				if ( $ptype !== $backup_type ) {
					continue;
				}
				if ( $policy_scoped_incremental ) {
					$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
					if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
						continue;
					}
				}

				$snap = isset( $meta['wp_content_snapshot'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['wp_content_snapshot'] ) : '';
				if ( '' === $snap ) {
					continue;
				}
				$snap_path = trailingslashit( $backup_dir ) . $snap;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( ! file_exists( $snap_path ) ) {
					continue;
				}

				$eligible_baselines[ $fn ] = $meta;
			}

			if ( empty( $eligible_baselines ) ) {
				wp_send_json_error(
					array(
						'message' => $policy_baseline_required_message,
					)
				);
			}

			// Resolve baseline (explicit selection or newest).
			if ( '' !== $base_filename ) {
				if ( empty( $eligible_baselines[ $base_filename ] ) ) {
					$selected_baseline_error = __( 'Selected baseline is not eligible for incremental backup.', 'admin-site-enhancements' );
					if ( $policy_scoped_incremental ) {
						$selected_baseline_error = __( 'Selected baseline is not eligible for this backup policy incremental run.', 'admin-site-enhancements' );
					}
					wp_send_json_error(
						array(
							'message' => $selected_baseline_error,
						)
					);
				}
				$resolved_base = $base_filename;
			} else {
				$newest_fn = '';
				$newest_at = 0;
				foreach ( $eligible_baselines as $fn => $meta ) {
					$at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
					if ( $at >= $newest_at ) {
						$newest_at = $at;
						$newest_fn = $fn;
					}
				}
				$resolved_base = (string) $newest_fn;
			}

			if ( '' === $resolved_base ) {
				wp_send_json_error( array( 'message' => __( 'Failed to resolve a baseline backup.', 'admin-site-enhancements' ) ) );
			}

			$base_meta = isset( $eligible_baselines[ $resolved_base ] ) && is_array( $eligible_baselines[ $resolved_base ] ) ? $eligible_baselines[ $resolved_base ] : array();
			if ( $policy_scoped_incremental ) {
				$resolved_base_policy_id = isset( $base_meta['policy_id'] ) ? sanitize_text_field( (string) $base_meta['policy_id'] ) : '';
				if ( '' === $resolved_base_policy_id || $resolved_base_policy_id !== $policy_id ) {
					wp_send_json_error(
						array(
							'message' => $policy_baseline_required_message,
						)
					);
				}
			}

			/*
			 * Enforce archive encryption settings for incremental backups based on the selected baseline.
			 *
			 * Requirement: incrementals must inherit baseline encryption mode. For encrypted baselines,
			 * reuse the baseline operation secret server-side without exposing plaintext in client payloads.
			 */
			$baseline_encryption_meta = $this->get_archive_encryption_meta_from_index_entry( $base_meta );
			if ( empty( $baseline_encryption_meta['archive_encryption_enabled'] ) && empty( $baseline_encryption_meta['archive_passphrase_required'] ) ) {
				$base_artifact = trailingslashit( $backup_dir ) . $this->sanitize_backup_filename_basename( (string) $resolved_base );
				$artifact_meta = $this->get_archive_encryption_meta_from_artifact( $base_artifact, $resolved_base );
				if ( is_array( $artifact_meta ) ) {
					$baseline_encryption_meta = $artifact_meta;
				}
			}

			$baseline_encryption_enabled = ! empty( $baseline_encryption_meta['archive_encryption_enabled'] ) || ! empty( $baseline_encryption_meta['archive_passphrase_required'] );
			$archive_encryption_enabled  = (bool) $baseline_encryption_enabled;
			$archive_encryption_algo     = $archive_encryption_enabled
				? ( ! empty( $baseline_encryption_meta['archive_encryption_algo'] ) ? sanitize_key( (string) $baseline_encryption_meta['archive_encryption_algo'] ) : 'aes-256' )
				: '';
			$archive_encryption_secret_for_backup = '';

			if ( $archive_encryption_enabled ) {
				$base_backup_id = isset( $base_meta['backup_id'] ) ? sanitize_text_field( (string) $base_meta['backup_id'] ) : '';
				if ( '' === $base_backup_id || ! wp_is_uuid( $base_backup_id ) ) {
					$base_artifact_path = trailingslashit( $backup_dir ) . $this->sanitize_backup_filename_basename( (string) $resolved_base );
					$base_backup_id     = $this->get_backup_id_from_artifact( $base_artifact_path, $resolved_base );
				}
				$base_secret    = false;
				if ( '' !== $base_backup_id && wp_is_uuid( $base_backup_id ) ) {
					$base_secret = $this->helper->get_operation_secret( $base_backup_id, $backup_dir );
					if ( false === $base_secret || '' === $base_secret ) {
						$base_secret = $this->helper->find_operation_secret( $base_backup_id );
					}
				}

				if ( false === $base_secret || '' === $base_secret ) {
					wp_send_json_error(
						array(
							'message' => __( 'Selected baseline is encrypted, but its archive passphrase secret could not be found. Please run a new baseline backup first.', 'admin-site-enhancements' ),
						)
					);
				}

				$archive_encryption_secret_for_backup = (string) $base_secret;
			}

			/*
			 * Enforce multipart settings for incremental backups based on the selected baseline.
			 *
			 * Requirement: incrementals must use the same "Split large backups" setting and part size
			 * as the baseline selection.
			 */
			$meta_suffix = '.parts.json';
			$is_multipart_meta = ( $meta_suffix === substr( (string) $resolved_base, -strlen( $meta_suffix ) ) );
			$baseline_multipart_enabled = isset( $base_meta['multipart_enabled'] ) ? (bool) $base_meta['multipart_enabled'] : $is_multipart_meta;
			$baseline_multipart_part_bytes = isset( $base_meta['multipart_part_bytes'] ) ? max( 0, (int) $base_meta['multipart_part_bytes'] ) : 0;

			// Fallback for older multipart baselines: parse local meta file to get part_bytes.
			if ( $is_multipart_meta && $baseline_multipart_part_bytes <= 0 && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$meta_path = trailingslashit( $backup_dir ) . $this->sanitize_backup_filename_basename( (string) $resolved_base );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( file_exists( $meta_path ) ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$mm = $multipart->read_meta_file( $meta_path );
					if ( is_array( $mm ) && isset( $mm['part_bytes'] ) ) {
						$baseline_multipart_part_bytes = max( 0, (int) $mm['part_bytes'] );
					}
				}
			}

			$multipart_enabled    = (bool) $baseline_multipart_enabled;
			$multipart_part_bytes = $multipart_enabled ? (int) $baseline_multipart_part_bytes : 0;

			// Validate part size (align with pre-validated part sizes).
			$allowed_part_sizes = array(
				10 * 1024 * 1024,
				100 * 1024 * 1024,
				256 * 1024 * 1024,
				512 * 1024 * 1024,
			);
			if ( $multipart_enabled && ! in_array( $multipart_part_bytes, $allowed_part_sizes, true ) ) {
				$multipart_part_bytes = 256 * 1024 * 1024;
			}

			/*
			 * Enforce destinations for incremental backups based on the selected baseline.
			 *
			 * Requirement: lock incrementals to the baseline's locations. If any baseline remote
			 * location is unavailable, fall back to Local-only (per product decision).
			 */
			$baseline_locations = isset( $base_meta['locations'] ) && is_array( $base_meta['locations'] ) ? $base_meta['locations'] : array();
			$baseline_has_local = ! empty( $baseline_locations['local'] );
			$baseline_remote_ids = array();
			foreach ( array_keys( $baseline_locations ) as $lid ) {
				$lid = sanitize_text_field( (string) $lid );
				if ( '' === $lid || 'local' === $lid ) {
					continue;
				}
				$baseline_remote_ids[] = $lid;
			}
			$baseline_remote_ids = array_values( array_unique( array_filter( $baseline_remote_ids ) ) );

			// Default to baseline settings.
			$location_local  = (bool) $baseline_has_local;
			$location_remote = ! empty( $baseline_remote_ids );
			$valid_remote_ids = array();

			if ( $location_remote ) {
				// Validate that ALL baseline remote locations are available; otherwise fall back to Local-only.
				$all_remote_ok = true;
				if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
					$all_remote_ok = false;
				} else {
					$locations_store = new ASENHA_Site_Backup_Locations();
					foreach ( $baseline_remote_ids as $location_id ) {
						$location_id = sanitize_text_field( (string) $location_id );
						if ( '' === $location_id ) {
							$all_remote_ok = false;
							break;
						}

						$remote = $locations_store->get_remote_location( $location_id );
						if ( false === $remote || ! is_array( $remote ) ) {
							$all_remote_ok = false;
							break;
						}

						$type    = isset( $remote['type'] ) ? (string) $remote['type'] : '';
						$enabled = ! empty( $remote['enabled'] );
						if ( ! $enabled ) {
							$all_remote_ok = false;
							break;
						}

						$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
						$connection_state = isset( $cfg['connection_state'] ) ? sanitize_key( (string) $cfg['connection_state'] ) : '';

						if ( 'sftp' === $type ) {
							if ( 'connected' !== $connection_state ) {
								$all_remote_ok = false;
								break;
							}
							$safe = $locations_store->get_sftp_settings_safe( $location_id );
							if ( is_wp_error( $safe ) ) {
								$all_remote_ok = false;
								break;
							}
							$pw_set = isset( $safe['password_is_set'] ) ? (bool) $safe['password_is_set'] : false;
							if ( ! $pw_set ) {
								$all_remote_ok = false;
								break;
							}
						} elseif ( 'webdav' === $type ) {
							if ( 'connected' !== $connection_state ) {
								$all_remote_ok = false;
								break;
							}
							$safe = $locations_store->get_webdav_settings_safe( $location_id );
							if ( is_wp_error( $safe ) ) {
								$all_remote_ok = false;
								break;
							}
							$pw_set = isset( $safe['password_is_set'] ) ? (bool) $safe['password_is_set'] : false;
							if ( ! $pw_set ) {
								$all_remote_ok = false;
								break;
							}
						} elseif ( 'wp_site' === $type ) {
							if ( 'connected' !== $connection_state ) {
								$all_remote_ok = false;
								break;
							}
							$storage_site_url  = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
							$storage_origin_id = isset( $cfg['storage_origin_id'] ) ? sanitize_text_field( (string) $cfg['storage_origin_id'] ) : '';
							$storage_base_url  = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';
							$storage_site_url = untrailingslashit( $storage_site_url );
							$storage_base_url = untrailingslashit( $storage_base_url );
							if ( '' === $storage_site_url || '' === $storage_origin_id || '' === $storage_base_url || ! wp_is_uuid( $storage_origin_id ) ) {
								$all_remote_ok = false;
								break;
							}
							$secret = $locations_store->get_wp_site_secret_plaintext( $location_id );
							if ( '' === $secret ) {
								$all_remote_ok = false;
								break;
							}
						} elseif ( 'google_drive' === $type ) {
							$client_id = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
							$client_secret = $locations_store->get_google_drive_client_secret_plaintext( $location_id );
							$refresh_token = $locations_store->get_google_drive_refresh_token_plaintext( $location_id );
							if ( '' === $client_id || '' === $client_secret || '' === $refresh_token ) {
								$all_remote_ok = false;
								break;
							}
						} elseif ( 'dropbox' === $type ) {
							$app_key      = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
							$app_secret   = $locations_store->get_dropbox_app_secret_plaintext( $location_id );
							$refresh_token = $locations_store->get_dropbox_refresh_token_plaintext( $location_id );
							if ( '' === $app_key || '' === $app_secret || '' === $refresh_token ) {
								$all_remote_ok = false;
								break;
							}
						} elseif ( in_array( $type, array( 's3', 's3_compatible' ), true ) ) {
							if ( 'connected' !== $connection_state ) {
								$all_remote_ok = false;
								break;
							}
							$bucket        = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
							$region        = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
							$access_key_id = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
							$endpoint_url  = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
							if ( '' === $bucket || '' === $access_key_id ) {
								$all_remote_ok = false;
								break;
							}
							if ( 's3_compatible' === $type && '' === $endpoint_url ) {
								$all_remote_ok = false;
								break;
							}
							$bucket = strtolower( trim( (string) $bucket ) );
							if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket ) ) {
								$all_remote_ok = false;
								break;
							}
							$secret_access_key = ( 's3_compatible' === $type )
								? $locations_store->get_s3_compatible_secret_access_key_plaintext( $location_id )
								: $locations_store->get_s3_secret_access_key_plaintext( $location_id );
							if ( '' === $secret_access_key ) {
								$all_remote_ok = false;
								break;
							}
							$region = sanitize_text_field( (string) $region );
						} else {
							$all_remote_ok = false;
							break;
						}

						$valid_remote_ids[] = $location_id;
					}
				}

				$all_remote_ok = $all_remote_ok && ( count( $valid_remote_ids ) === count( $baseline_remote_ids ) );
				if ( ! $all_remote_ok ) {
					// Fallback policy: Local-only.
					$location_local   = true;
					$location_remote  = false;
					$valid_remote_ids = array();
				}
			}

			// Ensure at least one destination (defensive).
			if ( ! $location_local && ( ! $location_remote || empty( $valid_remote_ids ) ) ) {
				$location_local   = true;
				$location_remote  = false;
				$valid_remote_ids = array();
			}

			$base_chain_id = isset( $base_meta['chain_id'] ) ? sanitize_text_field( (string) $base_meta['chain_id'] ) : '';
			if ( '' === $base_chain_id ) {
				$base_chain_id = 'chain_' . substr( sha1( $template_scope_hash . '|' . $resolved_base ), 0, 20 );
			}
			$chain_id = $base_chain_id;

			// Find the latest recovery point for this baseline (baseline itself or its incrementals).
			$parent_fn = $resolved_base;
			$parent_at = isset( $base_meta['created_at'] ) ? (int) $base_meta['created_at'] : 0;
			$max_seq   = 0;
			$parent_snap = isset( $base_meta['wp_content_snapshot'] ) ? $this->sanitize_backup_filename_basename( (string) $base_meta['wp_content_snapshot'] ) : '';

			foreach ( (array) $backups as $fn => $meta ) {
				if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
					continue;
				}
				$ts = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
				if ( '' === $ts || $ts !== $template_scope_hash ) {
					continue;
				}
				if ( $policy_scoped_incremental ) {
					$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
					if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
						continue;
					}
				}
				$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
				if ( 'incremental' !== $bm ) {
					continue;
				}
				$bf = isset( $meta['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
				if ( '' === $bf || $bf !== $resolved_base ) {
					continue;
				}
				$parsed = $this->helper->get_backup_type_from_filename( $fn );
				$ptype  = is_array( $parsed ) && isset( $parsed['type'] ) ? (string) $parsed['type'] : 'unknown';
				if ( $ptype !== $backup_type ) {
					continue;
				}

				$seq = isset( $meta['sequence'] ) ? (int) $meta['sequence'] : 0;
				if ( $seq > $max_seq ) {
					$max_seq = $seq;
				}
				$at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
				if ( $at >= $parent_at ) {
					$snap = isset( $meta['wp_content_snapshot'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['wp_content_snapshot'] ) : '';
					if ( '' !== $snap ) {
						$snap_path = trailingslashit( $backup_dir ) . $snap;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						if ( file_exists( $snap_path ) ) {
							$parent_at   = $at;
							$parent_fn   = $fn;
							$parent_snap = $snap;
						}
					}
				}
			}

			$resolved_parent = (string) $parent_fn;
			$resolved_parent_snapshot_path = ( '' !== $parent_snap ) ? ( trailingslashit( $backup_dir ) . $parent_snap ) : '';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( '' === $resolved_parent_snapshot_path || ! file_exists( $resolved_parent_snapshot_path ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Parent snapshot index for incremental backup could not be found. Please run a new baseline backup.', 'admin-site-enhancements' ),
					)
				);
			}

			$sequence = max( 0, (int) $max_seq ) + 1;
		}

		if ( $archive_encryption_enabled ) {
			if (
				! class_exists( 'ZipArchive' )
				|| ! defined( 'ZipArchive::EM_AES_256' )
				|| ! method_exists( 'ZipArchive', 'setEncryptionName' )
				|| ! method_exists( 'ZipArchive', 'setPassword' )
			) {
				wp_send_json_error( array( 'message' => __( 'Archive encryption is not supported on this server.', 'admin-site-enhancements' ) ) );
			}

			if ( '' === $archive_encryption_secret_for_backup ) {
				wp_send_json_error( array( 'message' => __( 'Failed to securely resolve the archive encryption passphrase.', 'admin-site-enhancements' ) ) );
			}

			$saved_secret = $this->helper->save_operation_secret( $backup_id, $archive_encryption_secret_for_backup, $backup_dir );
			if ( ! $saved_secret ) {
				wp_send_json_error( array( 'message' => __( 'Failed to securely store the archive encryption passphrase.', 'admin-site-enhancements' ) ) );
			}
		}

		// Store backup state
		$backup_state = array(
			'id'         => $backup_id,
			'type'       => $backup_type,
			'backup_method' => $backup_method,
			'template_scope_hash' => $template_scope_hash,
			'status'     => 'starting',
			'progress'   => 0,
			'started_at' => time(),
			'current_step' => 'initializing',
			'message'    => __( 'Initializing backup', 'admin-site-enhancements' ),
			'backup_dir' => $backup_dir,
			'template_id' => $template_id,
			'template_pattern' => $template_pattern,
			'included_tables' => $included_tables,
			'included_wp_content_paths' => $included_wp_content_paths,
			'excluded_tables' => $excluded_tables,
			'excluded_wp_content_paths' => $excluded_wp_content_paths,
			'db_is_complete' => (bool) $db_is_complete,
			'chain_id'   => $chain_id,
			'base_filename' => $resolved_base,
			'parent_filename' => $resolved_parent,
			'sequence'   => (int) $sequence,
			'parent_snapshot_path' => $resolved_parent_snapshot_path,
			'multipart_enabled' => $multipart_enabled,
			'multipart_part_bytes' => $multipart_enabled ? $multipart_part_bytes : 0,
			// Split only when the backup exceeds the selected part size.
			'multipart_threshold_bytes' => $multipart_enabled ? $multipart_part_bytes : 0,
			'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
			'archive_encryption_algo'    => $archive_encryption_enabled ? $archive_encryption_algo : '',
			'archive_passphrase_required'=> (bool) $archive_encryption_enabled,
			'policy_id' => $policy_id,
			'policy_title' => $policy_title,
			'zip_diagnostic_mode' => (bool) $zip_diagnostic_mode,
			'locations' => array(
				'local_enabled'      => (bool) $location_local,
				'remote_location_ids'=> array_values( array_unique( array_filter( $valid_remote_ids ) ) ),
			),
		);

		if ( '' !== trim( wp_strip_all_tags( $backup_note ) ) ) {
			$backup_state['note'] = $backup_note;
		}

		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
		$this->ensure_backup_watchdog_scheduled();

		if ( '' !== $policy_id && wp_is_uuid( $policy_id ) ) {
			$this->register_policy_backup_fatal_shutdown_handler( $backup_id );
		}

		// Spawn async request via non-blocking loopback
		// This allows the response to return immediately while backup runs in background
		$cron_or_cli = ( function_exists( 'asenha_site_backup_is_cron_or_cli_context' ) && asenha_site_backup_is_cron_or_cli_context() );
		$force_browser_stepper = (bool) apply_filters( 'asenha_site_backup_force_browser_stepper', false, $backup_id, $backup_state );

		if ( $force_browser_stepper && ! $cron_or_cli ) {
			$spawned = new WP_Error(
				'asenha_async_backup_spawn_failed',
				__( 'The backup worker loopback request failed.', 'admin-site-enhancements' )
			);
		} else {
			$spawned = $this->helper->spawn_backup_request_detailed( $backup_id, $backup_type );
			$backup_state = $this->persist_backup_spawn_diagnostics( $backup_id, $backup_state );
			if ( is_wp_error( $spawned ) && '' !== $policy_id && wp_is_uuid( $policy_id ) && ! $cron_or_cli ) {
				$grace_microseconds = (int) apply_filters( 'asenha_policy_backup_spawn_confirm_grace_microseconds', 2500000, $backup_id, $backup_state, $policy_id );
				$grace_microseconds = max( 400000, $grace_microseconds );
				if ( $this->helper->maybe_confirm_backup_worker_started( $backup_id, $grace_microseconds ) ) {
					$spawned = true;
				}
			}
		}
		if ( is_wp_error( $spawned ) && $cron_or_cli ) {
			// Persist starting and let the watchdog respawn; do not block or fail the cron process.
			wp_send_json_success( array(
				'backup_id' => $backup_id,
				'message'   => __( 'Backup started.', 'admin-site-enhancements' ),
			) );
		}
		if ( is_wp_error( $spawned ) ) {
			$error_message = sanitize_text_field( (string) $spawned->get_error_message() );
			if ( '' === $error_message ) {
				$error_message = __( 'Failed to start the backup worker.', 'admin-site-enhancements' );
			}

			$spawn_summary = isset( $backup_state['loopback_spawn_diagnostic_summary'] ) ? sanitize_text_field( (string) $backup_state['loopback_spawn_diagnostic_summary'] ) : '';

			// Interactive admin requests: hand off to the browser-driven stepper instead of failing.
			$backup_state['browser_stepper'] = true;
			$backup_state['message']         = __( 'Backup worker handoff failed; continuing in browser-driven mode.', 'admin-site-enhancements' );
			$backup_state['updated_at']      = time();
			$backup_state['heartbeat_at']    = time();
			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

			wp_send_json_success(
				array(
					'backup_id'           => $backup_id,
					'message'             => __( 'Backup started.', 'admin-site-enhancements' ),
					'spawn_failed'        => true,
					'spawn_error_code'    => sanitize_key( (string) $spawned->get_error_code() ),
					'spawn_error_message' => $error_message,
					'spawn_summary'       => $spawn_summary,
				)
			);
		}

		wp_send_json_success( array(
			'backup_id' => $backup_id,
			'message'   => __( 'Backup started.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * AJAX: Get eligible incremental baselines for a given backup type + template.
	 *
	 * Used by the Backup > Create template picker to populate the "Baseline" dropdown
	 * when the user selects the Incremental method.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_get_incremental_baselines() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$backup_type = isset( $_POST['backup_type'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['backup_type'] ) ) : 'full';
		if ( ! in_array( $backup_type, array( 'full', 'files' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup type.', 'admin-site-enhancements' ) ) );
		}

		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['template_id'] ) ) : '';
		$template_pattern       = 'exclude';
		$included_tables        = array();
		$included_wp_content_paths = array();
		$excluded_tables = array();
		$excluded_wp_content_paths = array();

		if ( '' !== $template_id ) {
			$templates = new ASENHA_Site_Backup_Templates();
			$template  = $templates->get_template( $template_id );
			if ( false === $template || ! is_array( $template ) ) {
				wp_send_json_error( array( 'message' => __( 'Template not found.', 'admin-site-enhancements' ) ) );
			}

			$template_type = isset( $template['type'] ) ? (string) $template['type'] : '';
			if ( $template_type !== $backup_type ) {
				wp_send_json_error( array( 'message' => __( 'Template type does not match the selected backup type.', 'admin-site-enhancements' ) ) );
			}

			$template_pattern = isset( $template['pattern'] ) ? sanitize_text_field( (string) $template['pattern'] ) : 'exclude';
			if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
				$template_pattern = 'exclude';
			}

			// Stored selection lists (historically named "excluded_*"; semantics depend on pattern).
			$selected_tables = array();
			if ( isset( $template['excluded_tables'] ) && is_array( $template['excluded_tables'] ) ) {
				$selected_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_tables'] ) ) );
			}
			$selected_wp_content_paths = array();
			if ( isset( $template['excluded_wp_content_paths'] ) && is_array( $template['excluded_wp_content_paths'] ) ) {
				$selected_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_wp_content_paths'] ) ) );
			}

			if ( 'include' === $template_pattern ) {
				$included_tables           = $selected_tables;
				$included_wp_content_paths = $selected_wp_content_paths;
				$excluded_tables           = array();
				$excluded_wp_content_paths = array();
			} else {
				$excluded_tables           = $selected_tables;
				$excluded_wp_content_paths = $selected_wp_content_paths;
				$included_tables           = array();
				$included_wp_content_paths = array();
			}
		}

		$template_scope_hash = $this->helper->compute_template_scope_hash(
			$backup_type,
			$template_pattern,
			$included_tables,
			$included_wp_content_paths,
			$excluded_tables,
			$excluded_wp_content_paths
		);
		if ( '' === $template_scope_hash ) {
			wp_send_json_error( array( 'message' => __( 'Failed to compute template scope.', 'admin-site-enhancements' ) ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			wp_send_json_error( array( 'message' => __( 'Archives index is not available.', 'admin-site-enhancements' ) ) );
		}

		$backup_dir = (string) $this->helper->get_backup_directory();
		$index = new ASENHA_Site_Backup_Archives_Index();
		$backups = $index->get_backups();

		$baselines = array();
		foreach ( (array) $backups as $fn => $meta ) {
			if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
				continue;
			}
			$ts = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
			if ( '' === $ts || $ts !== $template_scope_hash ) {
				continue;
			}

			$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			$parsed = $this->helper->get_backup_type_from_filename( $fn );
			$is_inc = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
			if ( '' === $bm ) {
				$bm = $is_inc ? 'incremental' : 'baseline';
			}
			if ( 'baseline' !== $bm ) {
				continue;
			}

			$ptype = is_array( $parsed ) && isset( $parsed['type'] ) ? (string) $parsed['type'] : 'unknown';
			if ( $ptype !== $backup_type ) {
				continue;
			}

			$snap = isset( $meta['wp_content_snapshot'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['wp_content_snapshot'] ) : '';
			if ( '' === $snap ) {
				continue;
			}
			$snap_path = trailingslashit( $backup_dir ) . $snap;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( ! file_exists( $snap_path ) ) {
				continue;
			}

			// Baseline multipart (split) settings, used to lock incremental split UI.
			$meta_suffix = '.parts.json';
			$is_multipart_meta = ( $meta_suffix === substr( (string) $fn, -strlen( $meta_suffix ) ) );
			$multipart_enabled = isset( $meta['multipart_enabled'] ) ? (bool) $meta['multipart_enabled'] : $is_multipart_meta;
			$multipart_part_bytes = isset( $meta['multipart_part_bytes'] ) ? max( 0, (int) $meta['multipart_part_bytes'] ) : 0;
			$encryption_meta = $this->get_archive_encryption_meta_from_index_entry( $meta );

			// Fallback for older multipart entries: read local meta file (part_bytes) if present.
			if ( $is_multipart_meta && $multipart_part_bytes <= 0 && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$meta_path = trailingslashit( $backup_dir ) . $this->sanitize_backup_filename_basename( (string) $fn );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( file_exists( $meta_path ) ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$mm = $multipart->read_meta_file( $meta_path );
					if ( is_array( $mm ) && isset( $mm['part_bytes'] ) ) {
						$multipart_part_bytes = max( 0, (int) $mm['part_bytes'] );
					}
				}
			}

			if ( empty( $encryption_meta['archive_encryption_enabled'] ) && empty( $encryption_meta['archive_passphrase_required'] ) ) {
				$artifact_path  = trailingslashit( $backup_dir ) . $this->sanitize_backup_filename_basename( (string) $fn );
				$artifact_meta  = $this->get_archive_encryption_meta_from_artifact( $artifact_path, $fn );
				if ( is_array( $artifact_meta ) ) {
					$encryption_meta = $artifact_meta;
				}
			}

			// Destinations used by the baseline archive (used to lock incremental destinations).
			$locations = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
			$has_local = ! empty( $locations['local'] );
			$remote_location_ids = array();
			foreach ( array_keys( $locations ) as $location_id ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' === $location_id || 'local' === $location_id ) {
					continue;
				}
				$remote_location_ids[] = $location_id;
			}
			$remote_location_ids = array_values( array_unique( array_filter( $remote_location_ids ) ) );

			$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
			$baselines[] = array(
				'filename'   => $fn,
				'created_at' => $created_at,
				'created_human' => $created_at > 0
					? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $created_at )
					: '',
				'size'       => isset( $meta['size'] ) ? (int) $meta['size'] : 0,
				'size_human' => isset( $meta['size'] ) ? $this->helper->format_bytes( (int) $meta['size'] ) : '',
				'multipart'  => array(
					'enabled'   => (bool) $multipart_enabled,
					'part_bytes'=> (int) $multipart_part_bytes,
				),
				'encryption' => array(
					'enabled'             => ! empty( $encryption_meta['archive_encryption_enabled'] ) || ! empty( $encryption_meta['archive_passphrase_required'] ),
					'algo'                => ! empty( $encryption_meta['archive_encryption_algo'] ) ? sanitize_key( (string) $encryption_meta['archive_encryption_algo'] ) : '',
					'passphrase_required' => ! empty( $encryption_meta['archive_passphrase_required'] ) || ! empty( $encryption_meta['archive_encryption_enabled'] ),
				),
				'destinations' => array(
					'local_enabled'      => (bool) $has_local,
					'remote_location_ids'=> $remote_location_ids,
				),
			);
		}

		if ( ! empty( $baselines ) ) {
			usort( $baselines, function( $a, $b ) {
				$am = isset( $a['created_at'] ) ? (int) $a['created_at'] : 0;
				$bm = isset( $b['created_at'] ) ? (int) $b['created_at'] : 0;
				return $bm - $am;
			} );
		}

		$auto = '';
		if ( ! empty( $baselines ) && is_array( $baselines[0] ) && ! empty( $baselines[0]['filename'] ) ) {
			$auto = (string) $baselines[0]['filename'];
		}

		wp_send_json_success( array(
			'template_scope_hash' => $template_scope_hash,
			'baselines'           => $baselines,
			'auto_selected'       => $auto,
		) );
	}

	/**
	 * AJAX: Get backup progress
	 *
	 * Returns the current backup state. Also includes fallback detection for
	 * orphaned completed backups where the PHP process was terminated during
	 * $zip->close() but the archive was actually completed successfully.
	 */
	public function ajax_get_backup_progress() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( empty( $backup_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup ID.', 'admin-site-enhancements' ) ) );
		}

		$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );

		if ( false === $backup_state ) {
			// Fall back to file-based state. This is critical on hosts where transients
			// are stored in an external object cache and may not be shared/persistent.
			$backup_state = $this->helper->find_backup_state_file( $backup_id );

			if ( false === $backup_state || ! is_array( $backup_state ) ) {
				wp_send_json_error( array( 'message' => __( 'Backup not found or expired.', 'admin-site-enhancements' ) ) );
			}

			// Best-effort: re-seed transient for the next poll.
			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		}

		// Re-spawn loopback worker if stuck in starting/initializing (slow IIS, loopback blocks, etc.).
		$backup_state = $this->maybe_recover_stalled_backup_initializing( $backup_id, $backup_state, 'poll' );

		// Auto-resume stalled database workers before archive fallback logic.
		$backup_state = $this->maybe_resume_stalled_backup_database( $backup_id, $backup_state );

		// Auto-resume stalled archive workers (best-effort).
		// On low-resource hosts, PHP may be terminated mid-archive. If the state is stale and
		// no worker lock is held, we can re-spawn the loopback worker to continue from the
		// persisted queue/offset instead of failing at ~95%.
		$backup_state = $this->maybe_resume_stalled_backup_archive( $backup_id, $backup_state );

		// Fallback detection for orphaned completed backups (only after resume attempt).
		$backup_state = $this->detect_orphaned_completed_backup( $backup_id, $backup_state );

		// Keep file-based state in sync (best-effort).
		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : '';
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

		// If the UI has successfully polled a completed state once, we can immediately
		// clean up backup artifacts. Use a shutdown callback so the JSON response is
		// produced before we delete the state file/transient.
		$status = isset( $backup_state['status'] ) ? (string) $backup_state['status'] : '';
		if ( 'completed' === $status ) {
			if ( empty( $backup_dir ) ) {
				$backup_dir = $this->helper->get_backup_directory();
			}

			static $cleanup_registered = false;
			if ( ! $cleanup_registered ) {
				$cleanup_registered = true;

				register_shutdown_function(
					function() use ( $backup_id, $backup_dir ) {
						$did_cleanup = asenha_site_backup_cleanup_backup_artifacts( $backup_id, $backup_dir, false );
						if ( true === $did_cleanup ) {
							// Cleanup succeeded; remove any scheduled cron fallback for this backup.
							wp_clear_scheduled_hook( 'asenha_cleanup_backup_state', array( $backup_id, $backup_dir ) );
						}
					}
				);
			}
		}

		wp_send_json_success( $backup_state );
	}

	/**
	 * Build a compact archive progress cursor for stall retry accounting.
	 *
	 * @since 8.7.0
	 *
	 * @param array $backup_state Backup state.
	 * @return string
	 */
	private function build_archive_stall_cursor( $backup_state ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();

		$archive_layout        = isset( $backup_state['archive_layout'] ) ? (string) $backup_state['archive_layout'] : '';
		$archive_chunked_phase = isset( $backup_state['archive_chunked_phase'] ) ? (string) $backup_state['archive_chunked_phase'] : '';

		if ( 'chunked' === $archive_layout && 'pack' === $archive_chunked_phase ) {
			$pack_chunk_index          = isset( $backup_state['archive_pack_chunk_index'] ) ? max( 0, (int) $backup_state['archive_pack_chunk_index'] ) : 0;
			$pack_offset               = isset( $backup_state['archive_pack_offset'] ) ? max( 0, (int) $backup_state['archive_pack_offset'] ) : 0;
			$pack_entry_in_chunk_index = isset( $backup_state['archive_pack_entry_in_chunk_index'] ) ? max( 0, (int) $backup_state['archive_pack_entry_in_chunk_index'] ) : 0;

			return 'pack:' . $pack_chunk_index . ':' . $pack_offset . ':' . $pack_entry_in_chunk_index;
		}

		$archive_offset = isset( $backup_state['archive_offset'] ) ? max( 0, (int) $backup_state['archive_offset'] ) : 0;
		$archive_total  = isset( $backup_state['archive_total'] ) ? max( 0, (int) $backup_state['archive_total'] ) : 0;

		return 'append:' . $archive_offset . ':' . $archive_total;
	}

	/**
	 * Build a compact database-export progress cursor for stall retry accounting.
	 *
	 * @since 8.7.0
	 *
	 * @param array $backup_state Backup state.
	 * @return string
	 */
	private function build_database_stall_cursor( $backup_state ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$db_cursor    = isset( $backup_state['db_cursor'] ) && is_array( $backup_state['db_cursor'] )
			? $backup_state['db_cursor']
			: array();

		$table_index   = isset( $db_cursor['table_index'] ) ? max( 0, (int) $db_cursor['table_index'] ) : 0;
		$rows_exported = isset( $db_cursor['rows_exported'] ) ? max( 0, (int) $db_cursor['rows_exported'] ) : 0;
		$offset        = isset( $db_cursor['offset'] ) ? max( 0, (int) $db_cursor['offset'] ) : 0;
		$last_pk       = ( isset( $db_cursor['last_pk'] ) && null !== $db_cursor['last_pk'] && '' !== $db_cursor['last_pk'] )
			? (int) $db_cursor['last_pk']
			: 0;
		$pk_column     = isset( $db_cursor['pk_column'] ) ? sanitize_key( (string) $db_cursor['pk_column'] ) : '';
		$table_started = ! empty( $db_cursor['table_started'] ) ? 1 : 0;

		return 'db:' . $table_index . ':' . $rows_exported . ':' . $offset . ':' . $pk_column . ':' . $last_pk . ':' . $table_started;
	}

	/**
	 * Best-effort: resume a stalled backup database-export worker.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param array  $backup_state Backup state.
	 * @return array
	 */
	private function maybe_resume_stalled_backup_database( $backup_id, $backup_state ) {
		if ( empty( $backup_id ) || ! is_array( $backup_state ) ) {
			return $backup_state;
		}
		if ( ! empty( $backup_state['browser_stepper'] ) ) {
			return $backup_state;
		}
		if ( $this->has_terminal_database_sql_archive_failure( $backup_state ) ) {
			return $backup_state;
		}

		if ( empty( $backup_state['status'] ) || 'running' !== (string) $backup_state['status'] ) {
			return $backup_state;
		}

		if ( empty( $backup_state['current_step'] ) || 'database' !== (string) $backup_state['current_step'] ) {
			return $backup_state;
		}

		$heartbeat_at  = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
		$updated_at    = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		$last_activity = max( $heartbeat_at, $updated_at );
		$stall_threshold = (int) apply_filters( 'asenha_site_backup_stall_threshold_seconds', 90, $backup_id );
		if ( $last_activity <= 0 || ( time() - $last_activity ) < $stall_threshold ) {
			return $backup_state;
		}

		$temp_dir = isset( $backup_state['temp_dir'] ) ? (string) $backup_state['temp_dir'] : '';
		if ( '' === $temp_dir || ! is_dir( $temp_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			return $backup_state;
		}

		$backup_dir  = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		$backup_type = ! empty( $backup_state['type'] ) ? sanitize_text_field( (string) $backup_state['type'] ) : 'full';

		$lock_file = $backup_dir . '/backup_lock_' . sanitize_file_name( $backup_id ) . '.lock';
		$lock_free = true;
		if ( file_exists( $lock_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = fopen( $lock_file, 'c' );
			if ( false !== $handle ) {
				if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
					$lock_free = false;
				} else {
					flock( $handle, LOCK_UN );
				}
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		if ( ! $lock_free ) {
			return $backup_state;
		}

		$stall_cursor      = $this->build_database_stall_cursor( $backup_state );
		$last_stall_cursor = isset( $backup_state['db_last_stall_cursor'] ) ? (string) $backup_state['db_last_stall_cursor'] : '';
		$raw_attempts      = isset( $backup_state['db_resume_attempts'] ) ? max( 0, (int) $backup_state['db_resume_attempts'] ) : 0;
		$attempts          = ( '' !== $stall_cursor && $stall_cursor === $last_stall_cursor ) ? $raw_attempts : 0;

		if ( $attempts >= 3 ) {
			$backup_state['status']       = 'failed';
			$backup_state['current_step'] = 'error';
			$backup_state['message']      = __( 'Backup stalled repeatedly while exporting the database. Please try again or contact your hosting provider.', 'admin-site-enhancements' );
			$backup_state['error']        = $backup_state['message'];
			$backup_state['updated_at']   = time();
			$backup_state['heartbeat_at'] = time();
			$backup_state['db_last_stall_cursor'] = $stall_cursor;

			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
			return $backup_state;
		}

		$backup_state['db_resume_attempts']  = $attempts + 1;
		$backup_state['db_last_stall_cursor'] = $stall_cursor;
		$backup_state['updated_at']          = time();
		$backup_state['heartbeat_at']        = time();
		$backup_state['message']             = __( 'Resuming database export', 'admin-site-enhancements' );
		$backup_state['sub_progress']        = array_merge(
			isset( $backup_state['sub_progress'] ) && is_array( $backup_state['sub_progress'] ) ? $backup_state['sub_progress'] : array(),
			array(
				'database_stall_resume' => true,
			)
		);

		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

		$spawn_result = $this->helper->spawn_backup_request_detailed( $backup_id, $backup_type );
		$backup_state = $this->persist_backup_spawn_diagnostics( $backup_id, $backup_state );
		if ( is_wp_error( $spawn_result ) ) {
			$backup_state['message']      = __( 'Backup worker handoff failed; retrying shortly.', 'admin-site-enhancements' );
			$backup_state['updated_at']   = $last_activity;
			$backup_state['heartbeat_at'] = $last_activity;

			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
		}

		return $backup_state;
	}

	/**
	 * Recover a backup stuck in starting/initializing when the async loopback worker never advances state.
	 *
	 * Host diagnostics: if backups stay on "Initializing backup", check the access log for requests to
	 * admin-ajax.php with action asenha_process_backup_async — HTTP 403 means the worker rejected auth;
	 * missing log lines usually mean loopback from the server to itself never reached WordPress.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param array  $backup_state Current backup state.
	 * @param string $source       poll|watchdog.
	 * @return array Updated backup state.
	 */
	private function maybe_recover_stalled_backup_initializing( $backup_id, $backup_state, $source = 'poll' ) {
		if ( empty( $backup_id ) || ! is_array( $backup_state ) ) {
			return $backup_state;
		}

		if ( ! empty( $backup_state['browser_stepper'] ) ) {
			return $backup_state;
		}

		$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
		$step   = isset( $backup_state['current_step'] ) ? sanitize_key( (string) $backup_state['current_step'] ) : '';
		if ( 'starting' !== $status || 'initializing' !== $step ) {
			return $backup_state;
		}

		$started_at = isset( $backup_state['started_at'] ) ? (int) $backup_state['started_at'] : 0;
		if ( $started_at <= 0 ) {
			return $backup_state;
		}

		$worker_seen_at = isset( $backup_state['worker_seen_at'] ) ? (int) $backup_state['worker_seen_at'] : 0;
		$now            = time();

		$no_worker_threshold    = (int) apply_filters( 'asenha_site_backup_init_stale_seconds_no_worker', 45, $backup_id );
		$worker_stuck_threshold = (int) apply_filters( 'asenha_site_backup_init_stale_seconds_worker_seen', 90, $backup_id );

		if ( $worker_seen_at <= 0 ) {
			if ( ( $now - $started_at ) < $no_worker_threshold ) {
				return $backup_state;
			}
		} elseif ( ( $now - $worker_seen_at ) < $worker_stuck_threshold ) {
			return $backup_state;
		}

		$max_attempts = (int) apply_filters( 'asenha_site_backup_init_recovery_max_attempts', 8, $backup_id );
		$attempts     = isset( $backup_state['init_recovery_attempts'] ) ? (int) $backup_state['init_recovery_attempts'] : 0;

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();

		if ( $attempts >= $max_attempts ) {
			$backup_state['status']        = 'failed';
			$backup_state['current_step']  = 'error';
			$backup_state['message']       = $this->get_backup_init_failure_message( $backup_state );
			$backup_state['error']         = $backup_state['message'];
			$backup_state['updated_at']    = $now;
			$backup_state['heartbeat_at']  = $now;
			$backup_state['sub_progress']  = array(
				'current' => 0,
				'total'   => 0,
				'label'   => 'error',
			);
			$this->helper->delete_backup_lock_file( $backup_id, $backup_dir );
			$this->helper->delete_operation_secret( $backup_id, $backup_dir );
			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
			return $backup_state;
		}

		if ( 'poll' === $source ) {
			$throttle_key = 'asenha_backup_init_recover_poll_' . $backup_id;
			if ( false !== get_transient( $throttle_key ) ) {
				return $backup_state;
			}
			set_transient( $throttle_key, 1, 12 );
		}

		$backup_type = isset( $backup_state['type'] ) ? sanitize_key( (string) $backup_state['type'] ) : 'full';
		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			$backup_type = 'full';
		}

		$backup_state['init_recovery_attempts'] = $attempts + 1;
		$backup_state['init_last_recovery_at']  = $now;
		$backup_state['message']                = __( 'Retrying backup worker connection...', 'admin-site-enhancements' );
		$backup_state['updated_at']             = $now;
		$backup_state['heartbeat_at']           = $now;

		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

		$spawn_result = $this->helper->spawn_backup_request_detailed( $backup_id, $backup_type );
		$backup_state = $this->persist_backup_spawn_diagnostics( $backup_id, $backup_state );

		if ( is_wp_error( $spawn_result ) && class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'backup',
				'warning',
				$spawn_result->get_error_message(),
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$backup_state,
					array(
						'failure_context' => 'init_recovery_spawn_failed',
						'spawn_error_code' => sanitize_key( (string) $spawn_result->get_error_code() ),
						'spawn_summary'   => isset( $backup_state['loopback_spawn_diagnostic_summary'] ) ? sanitize_text_field( (string) $backup_state['loopback_spawn_diagnostic_summary'] ) : '',
					)
				)
			);
		}

		return $backup_state;
	}

	/**
	 * Log an archive watchdog event.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param string $backup_type  Backup type.
	 * @param array  $backup_state Backup state.
	 * @param string $status       Log status.
	 * @param string $message      Log message.
	 * @param array  $extra        Extra log details.
	 * @return void
	 */
	private function log_archive_watchdog_event( $backup_id, $backup_type, $backup_state, $status, $message, $extra = array() ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$extra        = is_array( $extra ) ? $extra : array();

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			(string) $status,
			(string) $message,
			$this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$backup_state,
				array_merge(
					array(
						'failure_context' => 'archive_watchdog',
					),
					$extra
				)
			)
		);
	}

	/**
	 * Best-effort: resume a stalled backup archive worker if conditions indicate it's safe.
	 *
	 * Handles both (1) single/chunked append — queue not finished — and (2) chunked high-compatibility
	 * pack/merge, where the file queue is already exhausted but chunk ZIPs are still being merged.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @param array  $backup_state Backup state.
	 * @return array Backup state (possibly updated).
	 */
	private function maybe_resume_stalled_backup_archive( $backup_id, $backup_state ) {
		if ( empty( $backup_id ) || ! is_array( $backup_state ) ) {
			return $backup_state;
		}
		if ( ! empty( $backup_state['browser_stepper'] ) ) {
			return $backup_state;
		}
		if ( $this->has_terminal_database_sql_archive_failure( $backup_state ) ) {
			return $backup_state;
		}

		if ( empty( $backup_state['status'] ) || 'running' !== $backup_state['status'] ) {
			return $backup_state;
		}

		if ( empty( $backup_state['current_step'] ) || 'archive' !== $backup_state['current_step'] ) {
			return $backup_state;
		}

		// Use heartbeat_at for stall detection (updated during archiving).
		// Falls back to updated_at for backwards compatibility.
		$heartbeat_at = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
		$updated_at   = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		$last_activity = max( $heartbeat_at, $updated_at );

		// Allow 90 seconds for stall detection to account for intermediate flush cycles
		// and large file compression times.
		$stall_threshold = (int) apply_filters( 'asenha_site_backup_stall_threshold_seconds', 90, $backup_id );
		if ( $last_activity <= 0 || ( time() - $last_activity ) < $stall_threshold ) {
			return $backup_state;
		}

		$archive_layout        = isset( $backup_state['archive_layout'] ) ? (string) $backup_state['archive_layout'] : '';
		$archive_chunked_phase = isset( $backup_state['archive_chunked_phase'] ) ? (string) $backup_state['archive_chunked_phase'] : '';
		$archive_total         = isset( $backup_state['archive_total'] ) ? (int) $backup_state['archive_total'] : 0;
		$archive_offset        = isset( $backup_state['archive_offset'] ) ? (int) $backup_state['archive_offset'] : 0;
		$queue_path            = isset( $backup_state['archive_queue_path'] ) ? (string) $backup_state['archive_queue_path'] : '';

		$resumable              = false;
		$is_chunked_pack_resume = false;

		// Chunked high-compatibility merge: append is finished (`archive_offset >= archive_total`) but chunks are
		// still being merged into the final ZIP. The append-only stall check below would wrongly skip resume.
		if ( 'chunked' === $archive_layout && 'pack' === $archive_chunked_phase ) {
			$chunks_files = isset( $backup_state['archive_chunks_files'] ) && is_array( $backup_state['archive_chunks_files'] )
				? array_values( $backup_state['archive_chunks_files'] )
				: array();
			$total_chunks       = count( $chunks_files );
			$pack_chunk_index      = isset( $backup_state['archive_pack_chunk_index'] ) ? max( 0, (int) $backup_state['archive_pack_chunk_index'] ) : 0;
			$pack_cdh_path         = isset( $backup_state['archive_pack_cdh_path'] ) ? trim( (string) $backup_state['archive_pack_cdh_path'] ) : '';

			if ( $total_chunks <= 0 || '' === $pack_cdh_path ) {
				return $backup_state;
			}

			// Cursor sanity: merged index equals count when all chunks are drained — pack should finalize or state
			// should move to done; do not spawn a phantom worker beyond the documented merge window.
			if ( $pack_chunk_index >= $total_chunks ) {
				return $backup_state;
			}

			$resumable              = true;
			$is_chunked_pack_resume = true;

		} elseif ( $archive_total <= 0 || $archive_offset >= $archive_total || empty( $queue_path ) || ! file_exists( $queue_path ) ) {

			return $backup_state;

		} else {

			$resumable = true;

		}

		if ( ! $resumable ) {
			return $backup_state;
		}

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		$backup_type = ! empty( $backup_state['type'] ) ? sanitize_text_field( (string) $backup_state['type'] ) : 'full';

		// If we can acquire the lock, no worker is currently running.
		$lock_file = $backup_dir . '/backup_lock_' . sanitize_file_name( $backup_id ) . '.lock';
		$lock_free = true;
		if ( file_exists( $lock_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = fopen( $lock_file, 'c' );
			if ( false !== $handle ) {
				if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
					$lock_free = false;
				} else {
					flock( $handle, LOCK_UN );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
			}
		}

		if ( ! $lock_free ) {
			return $backup_state;
		}

		$stall_cursor       = $this->build_archive_stall_cursor( $backup_state );
		$last_stall_cursor  = isset( $backup_state['archive_last_stall_cursor'] ) ? (string) $backup_state['archive_last_stall_cursor'] : '';
		$raw_attempts       = isset( $backup_state['archive_resume_attempts'] ) ? max( 0, (int) $backup_state['archive_resume_attempts'] ) : 0;
		$attempts           = ( '' !== $stall_cursor && $stall_cursor === $last_stall_cursor ) ? $raw_attempts : 0;
		$heartbeat_age      = $last_activity > 0 ? max( 0, time() - $last_activity ) : 0;
		$watchdog_log_extra = array(
			'archive_phase'              => $archive_chunked_phase,
			'archive_layout'             => $archive_layout,
			'archive_stall_cursor'       => $stall_cursor,
			'archive_last_stall_cursor'  => $last_stall_cursor,
			'archive_resume_attempts'    => $attempts,
			'heartbeat_age_seconds'      => $heartbeat_age,
			'archive_offset'             => $archive_offset,
			'archive_total'              => $archive_total,
			'archive_pack_chunk_index'   => isset( $backup_state['archive_pack_chunk_index'] ) ? (int) $backup_state['archive_pack_chunk_index'] : 0,
			'archive_pack_total_chunks'  => isset( $backup_state['archive_chunks_files'] ) && is_array( $backup_state['archive_chunks_files'] ) ? count( $backup_state['archive_chunks_files'] ) : 0,
			'archive_pack_offset'        => isset( $backup_state['archive_pack_offset'] ) ? (int) $backup_state['archive_pack_offset'] : 0,
			'archive_pack_cdh_size'      => isset( $backup_state['archive_pack_cdh_size'] ) ? (int) $backup_state['archive_pack_cdh_size'] : 0,
		);

		// A worker may have advanced the cursor after this stall snapshot was loaded.
		// Do not fail the run or write that older snapshot back over the newer cursor.
		$latest_stall_state = $this->helper->find_backup_state_file( $backup_id );
		if ( is_array( $latest_stall_state ) ) {
			$latest_stall_cursor = $this->build_archive_stall_cursor( $latest_stall_state );
			if ( '' !== $stall_cursor && $latest_stall_cursor !== $stall_cursor ) {
				return $latest_stall_state;
			}
		}

		if ( $attempts >= 3 ) {
			// Mark as failed after max resume attempts with helpful error message.
			$backup_state['status']       = 'failed';
			$backup_state['current_step'] = 'error';
			/* translators: Shown after automatic resume of a stalled archive (append or merge) failed repeatedly. */
			$backup_state['message']      = __( 'Backup stalled after multiple resume attempts while creating or merging the archive. Your server may be terminating long-running processes. Please try again or contact your hosting provider.', 'admin-site-enhancements' );
			$backup_state['error']        = $backup_state['message'];
			$backup_state['updated_at']   = time();
			$backup_state['archive_last_stall_cursor'] = $stall_cursor;

			$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
			$this->log_archive_watchdog_event(
				$backup_id,
				$backup_type,
				$backup_state,
				'failed',
				$backup_state['message'],
				array_merge(
					$watchdog_log_extra,
					array(
						'archive_resume_attempts' => $attempts,
					)
				)
			);
			$this->maybe_send_policy_backup_failure_notification_email( $backup_id, $backup_state, 'archive_stall' );

			return $backup_state;
		}

		// Update state first (so UI can show activity), then spawn.
		$backup_state['archive_resume_attempts'] = $attempts + 1;
		$backup_state['archive_last_stall_cursor'] = $stall_cursor;
		$backup_state['updated_at']             = time();
		$backup_state['heartbeat_at']           = time();

		if ( $is_chunked_pack_resume ) {
			/* translators: Backup status shown after the UI stalled and a new worker run is spawned to merge high-compatibility chunk ZIPs into the final archive. */
			$backup_state['message'] = __( 'Resuming merged archive chunks', 'admin-site-enhancements' );
			$prev_sub                = isset( $backup_state['sub_progress'] ) && is_array( $backup_state['sub_progress'] )
				? $backup_state['sub_progress']
				: array();
			$merge_pack_idx           = isset( $backup_state['archive_pack_chunk_index'] ) ? max( 0, (int) $backup_state['archive_pack_chunk_index'] ) : 0;
			$merge_chunks_files_raw   = isset( $backup_state['archive_chunks_files'] ) && is_array( $backup_state['archive_chunks_files'] )
				? $backup_state['archive_chunks_files']
				: array();
			$merge_chunks_total       = count( $merge_chunks_files_raw );
			$merge_pack_entry_resume  = isset( $backup_state['archive_pack_entry_in_chunk_index'] ) ? max( 0, (int) $backup_state['archive_pack_entry_in_chunk_index'] ) : 0;

			$backup_state['sub_progress'] = array_merge(
				$prev_sub,
				array(
					'label'                    => 'merging',
					'archive_stall_resume'     => true,
					'pack_resume_chunk_index'  => $merge_pack_idx,
					'pack_resume_total_chunks' => $merge_chunks_total,
					'pack_resume_entry_index'  => $merge_pack_entry_resume,
				)
			);
		} else {
			$backup_state['message'] = __( 'Resuming archive', 'admin-site-enhancements' );
		}

		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

		$spawn_result = $this->helper->spawn_backup_request_detailed( $backup_id, $backup_type );
		$backup_state = $this->persist_backup_spawn_diagnostics( $backup_id, $backup_state );
		if ( is_wp_error( $spawn_result ) ) {
			$backup_state['message']      = __( 'Backup worker handoff failed; retrying shortly.', 'admin-site-enhancements' );
			$backup_state['updated_at']   = $last_activity;
			$backup_state['heartbeat_at'] = $last_activity;

			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
			$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

			$this->log_archive_watchdog_event(
				$backup_id,
				$backup_type,
				$backup_state,
				'warning',
				$spawn_result->get_error_message(),
				array_merge(
					$watchdog_log_extra,
					array(
						'archive_resume_attempts' => $backup_state['archive_resume_attempts'],
						'spawn_error_code'        => $spawn_result->get_error_code(),
						'spawn_error_message'     => $spawn_result->get_error_message(),
					)
				)
			);
		}

		return $backup_state;
	}

	/**
	 * Detect and recover orphaned completed backups.
	 *
	 * When a backup process is terminated during the archive phase (either 'finalizing' while
	 * adding files, or 'closing' during $zip->close()), the transient state may be left stale.
	 * However, the ZIP file might still complete successfully due to OS buffering.
	 *
	 * This method detects such scenarios by checking if:
	 * 1. The backup is stuck in 'finalizing' or 'closing' phase
	 * 2. The backup file exists and is a valid ZIP archive
	 * 3. Sufficient time has passed (indicating the process likely died)
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    The backup ID.
	 * @param array  $backup_state The current backup state.
	 * @return array The updated backup state.
	 */
	private function detect_orphaned_completed_backup( $backup_id, $backup_state ) {
		// Only check if backup is running and in archive phase
		$sub_progress = isset( $backup_state['sub_progress'] ) ? $backup_state['sub_progress'] : array();
		$label = isset( $sub_progress['label'] ) ? $sub_progress['label'] : '';

		// Must be running and in archive phase (finalizing or closing)
		if ( 'running' !== $backup_state['status'] ) {
			return $backup_state;
		}

		// Check for both 'finalizing' (adding files) and 'closing' (writing central directory) phases
		if ( ! in_array( $label, array( 'finalizing', 'closing' ), true ) ) {
			return $backup_state;
		}

		// Never "recover" a backup that is still mid-queue. If the archive queue is not fully
		// processed, we must allow the resume logic to spawn a worker instead of treating
		// a partial ZIP as completed.
		$archive_total  = isset( $backup_state['archive_total'] ) ? (int) $backup_state['archive_total'] : 0;
		$archive_offset = isset( $backup_state['archive_offset'] ) ? (int) $backup_state['archive_offset'] : 0;
		if ( $archive_total > 0 && $archive_offset < $archive_total ) {
			return $backup_state;
		}

		// Check if the backup file exists and appears complete
		$filename = isset( $backup_state['filename'] ) ? $backup_state['filename'] : '';
		if ( empty( $filename ) ) {
			return $backup_state;
		}

		$filename = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return $backup_state;
		}

		$candidate_dirs   = array();
		$state_backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : '';
		if ( '' !== $state_backup_dir ) {
			$candidate_dirs[] = $state_backup_dir;
		}
		$candidate_dirs[] = (string) $this->helper->get_backup_directory();
		$candidate_dirs   = array_values( array_unique( array_filter( $candidate_dirs ) ) );

		$backup_path = '';
		$backup_dir  = '';
		foreach ( $candidate_dirs as $dir ) {
			if ( '' === $dir ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$candidate_path = trailingslashit( $dir ) . $filename;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( file_exists( $candidate_path ) ) {
				$backup_path = $candidate_path;
				$backup_dir  = $dir;
				break;
			}
		}

		if ( '' === $backup_path || ! file_exists( $backup_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return $backup_state;
		}

		// Get file info
		clearstatcache( true, $backup_path );
		$file_mtime = filemtime( $backup_path );

		// Check if file hasn't been modified for at least 30 seconds
		// This indicates the backup process has stopped writing
		$time_since_modified = time() - $file_mtime;
		if ( $time_since_modified < 30 ) {
			return $backup_state;
		}

		// For 'closing' phase, also check the closing_at timestamp
		if ( 'closing' === $label ) {
			$closing_at = isset( $backup_state['closing_at'] ) ? (int) $backup_state['closing_at'] : 0;
			if ( $closing_at > 0 && ( time() - $closing_at ) < 30 ) {
				return $backup_state;
			}
		}

		// File exists and hasn't been modified for 30+ seconds - check if it's a valid archive
		$archive     = new ASENHA_Site_Backup_Archive();
		$backup_type = isset( $backup_state['type'] ) ? (string) $backup_state['type'] : 'full';
		$archive_layout        = isset( $backup_state['archive_layout'] ) ? (string) $backup_state['archive_layout'] : '';
		$archive_chunked_phase = isset( $backup_state['archive_chunked_phase'] ) ? (string) $backup_state['archive_chunked_phase'] : '';
		$archive_added_files   = isset( $backup_state['archive_added_files'] ) ? (int) $backup_state['archive_added_files'] : 0;
		$archive_missing_files = isset( $backup_state['archive_missing_files'] ) ? (int) $backup_state['archive_missing_files'] : 0;
		$archive_failed_files  = isset( $backup_state['archive_failed_files'] ) ? (int) $backup_state['archive_failed_files'] : 0;
		$archive_skipped_lines = isset( $backup_state['archive_skipped_lines'] ) ? (int) $backup_state['archive_skipped_lines'] : 0;
		$archive_accounted_for = $archive_added_files + $archive_missing_files + $archive_failed_files + $archive_skipped_lines;
		$requires_database     = in_array( $backup_type, array( 'full', 'database' ), true );
		$database_sql_status   = isset( $backup_state['archive_database_sql_status'] ) ? sanitize_key( (string) $backup_state['archive_database_sql_status'] ) : '';
		$database_sql_known    = '' !== $database_sql_status;

		if ( 'chunked' === $archive_layout && 'done' !== $archive_chunked_phase ) {
			return $backup_state;
		}

		if ( $archive_total > 0 && $archive_accounted_for < $archive_total ) {
			return $backup_state;
		}

		if ( $requires_database && $database_sql_known && in_array( $database_sql_status, array( 'missing', 'failed', 'skipped' ), true ) ) {
			if ( $time_since_modified < 60 ) {
				return $backup_state;
			}

			$messages = $this->get_orphan_database_sql_failure_messages( $backup_state );
			if ( file_exists( $backup_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $backup_path );
			}

			$logger = new ASENHA_Site_Backup_Logger();
			$backup_method = ( isset( $backup_state['backup_method'] ) ) ? $backup_state['backup_method'] : 'baseline';
			$logger->log(
				'backup',
				'failed',
				sprintf(
					/* translators: %1$s: backup type, %2$s: error message */
					__( '%1$s backup failed: %2$s', 'admin-site-enhancements' ),
					$this->helper->get_backup_log_type_label( $backup_type, $backup_method ),
					$messages['raw_error_message']
				),
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$backup_state,
					array_merge(
						array(
							'filename'        => $filename,
							'error'           => $messages['raw_error_message'],
							'failure_context' => 'archive_orphaned_database_sql',
						),
						$this->get_database_sql_archive_diagnostics( $backup_state )
					)
				)
			);

			$failed_state = array_merge( $backup_state, array(
				'status'       => 'failed',
				'current_step' => 'archive',
				'message'      => $messages['user_error_message'],
				'error'        => $messages['user_error_message'],
				'sub_progress' => array(
					'current' => 0,
					'total'   => 0,
					'label'   => 'failed',
				),
			) );

			set_transient( 'asenha_backup_state_' . $backup_id, $failed_state, HOUR_IN_SECONDS );
			$backup_dir = isset( $failed_state['backup_dir'] ) ? (string) $failed_state['backup_dir'] : '';
			$this->helper->save_backup_state_file( $backup_id, $failed_state, $backup_dir );
			$this->maybe_send_policy_backup_failure_notification_email( $backup_id, $failed_state, 'archive_orphaned_failed' );

			return $failed_state;
		}

		if ( $requires_database && $database_sql_known && 'archived' !== $database_sql_status ) {
			return $backup_state;
		}

		$verify_throttle_seconds = (int) apply_filters( 'asenha_site_backup_orphan_verify_throttle_seconds', 10, $backup_id );
		$verify_throttle_seconds = max( 5, $verify_throttle_seconds );
		$verify_throttle_key     = 'asenha_backup_orphan_verify_' . md5( (string) $backup_id );
		if ( false !== get_transient( $verify_throttle_key ) ) {
			return $backup_state;
		}
		set_transient( $verify_throttle_key, 1, $verify_throttle_seconds );

		$verify_args = array(
			// Use strict verification here so incomplete archives are never marked completed.
			'expected_file_count'       => $archive_total,
			'require_database'          => in_array( $backup_type, array( 'full', 'database' ), true ),
			'fail_on_missing_or_failed' => true,
		);
		$min_sql = $this->helper->get_min_database_sql_uncompressed_bytes_for_verify( $backup_state );
		if ( $min_sql > 0 ) {
			$verify_args['min_database_sql_uncompressed_bytes'] = $min_sql;
		}

		$manifest_counters_repaired = false;
		$verify_result              = $archive->verify_archive( $backup_path, $verify_args );

		if ( is_wp_error( $verify_result ) ) {
			$raw_error_message  = $verify_result->get_error_message();
			$user_error_message = $raw_error_message;

			// If strict verification failed due to missing counters, attempt a best-effort
			// manifest repair using persisted state counters, then re-verify.
			if ( 'manifest_missing_counters' === $verify_result->get_error_code() ) {
				$can_repair = (
					$archive_total > 0
					&& $archive_offset >= $archive_total
					&& isset( $backup_state['archive_added_files'], $backup_state['archive_missing_files'], $backup_state['archive_failed_files'] )
				);

				if ( $can_repair ) {
					$repair = $archive->update_manifest_counters( $backup_path, array(
						'expected_file_count'       => $archive_total,
						'archived_file_count'       => (int) $backup_state['archive_added_files'],
						'missing_file_count'        => (int) $backup_state['archive_missing_files'],
						'failed_additions_count'    => (int) $backup_state['archive_failed_files'],
						// skipped_lines_count is new in 8.7.x; default to 0 so older state without the field still reconciles.
						'skipped_lines_count'       => isset( $backup_state['archive_skipped_lines'] ) ? (int) $backup_state['archive_skipped_lines'] : 0,
					) );

					if ( ! is_wp_error( $repair ) ) {
						$verify_result = $archive->verify_archive( $backup_path, $verify_args );
						if ( ! is_wp_error( $verify_result ) ) {
							// Manifest repaired and archive verified strictly (true) or soft-passed (counter array).
							// Both are acceptable here; ! is_wp_error handles both since arrays are not WP_Errors.
							$raw_error_message       = '';
							$user_error_message      = '';
							$manifest_counters_repaired = true;
						}
					}
				}

				// If we still have a verification error, do not mark as completed.
				if ( is_wp_error( $verify_result ) ) {
					return $backup_state;
				}
			}

			// Manifest repair may have cleared $verify_result; only run failure handling on real errors.
			if ( is_wp_error( $verify_result ) ) {
				// If the archive is missing manifest.json, it's effectively an incomplete ZIP.
				// This commonly occurs when the server terminates the backup process during archive creation.
				if ( 'invalid_backup' === $verify_result->get_error_code() ) {
					$user_error_message = __( 'Backup did not finish creating the archive (incomplete ZIP). This is usually caused by server timeouts or resource limits. Please increase PHP/server limits and try again.', 'admin-site-enhancements' );
				}

				// Archive is incomplete or corrupt - backup truly failed
				// Only mark as failed if the file has been stale for at least 60 seconds
				// This gives enough time for slow servers to finish writing
				if ( $time_since_modified >= 60 ) {
					// Delete the incomplete archive file
					if ( file_exists( $backup_path ) ) {
						wp_delete_file( $backup_path );
					}

					// Log failure
					$logger = new ASENHA_Site_Backup_Logger();
					$backup_method = ( isset( $backup_state['backup_method'] ) ) ? $backup_state['backup_method'] : 'baseline';
					$failure_details = array(
						'filename' => $filename,
						'error'    => $raw_error_message,
					);
					if ( in_array( $verify_result->get_error_code(), array( 'database_missing', 'database_stat_failed', 'database_sql_too_small' ), true ) ) {
						$failure_details = array_merge(
							$failure_details,
							array(
								'failure_context' => 'archive_orphaned_verify',
							),
							$this->get_database_sql_archive_diagnostics( $backup_state )
						);
					}
					$logger->log(
						'backup',
						'failed',
						sprintf(
							/* translators: %1$s: backup type, %2$s: error message */
							__( '%1$s backup failed: %2$s', 'admin-site-enhancements' ),
							$this->helper->get_backup_log_type_label( $backup_type, $backup_method ),
							__( 'Server terminated the backup process before completion. This usually happens due to PHP execution time limits on your server.', 'admin-site-enhancements' )
						),
						$this->get_backup_log_details(
							$backup_id,
							$backup_type,
							$backup_state,
							$failure_details
						)
					);

					// Update state to failed - keep current_step as 'archive' so UI shows failure on correct step
					$failed_state = array_merge( $backup_state, array(
						'status'       => 'failed',
						'current_step' => 'archive', // Keep as 'archive' so failure shows on "Creating archive" step
						'message'      => __( 'Backup failed: Server terminated the process before completion. This usually happens due to PHP execution time limits. Please try again or contact your hosting provider to increase limits.', 'admin-site-enhancements' ),
						'error'        => $user_error_message,
						'sub_progress' => array(
							'current' => 0,
							'total'   => 0,
							'label'   => 'failed',
						),
					) );

					// Save the updated state
					set_transient( 'asenha_backup_state_' . $backup_id, $failed_state, HOUR_IN_SECONDS );
					$backup_dir = isset( $failed_state['backup_dir'] ) ? (string) $failed_state['backup_dir'] : '';
					$this->helper->save_backup_state_file( $backup_id, $failed_state, $backup_dir );
					$this->maybe_send_policy_backup_failure_notification_email( $backup_id, $failed_state, 'archive_orphaned_failed' );

					return $failed_state;
				}

				return $backup_state;
			}
		}

		// Archive is valid - the backup actually completed successfully
		// Update the state to 'completed' and write the log entry
		$file_size = filesize( $backup_path );
		$backup_type = isset( $backup_state['type'] ) ? $backup_state['type'] : 'full';

		// Get completed stats from state for log message
		$completed_stats = isset( $backup_state['completed_stats'] ) ? $backup_state['completed_stats'] : array();

		$logger = new ASENHA_Site_Backup_Logger();
		if ( ! empty( $manifest_counters_repaired ) ) {
			$logger->log(
				'backup',
				'warning',
				__( 'Orphaned backup recovery: manifest completeness counters were repaired from saved state before marking the archive complete.', 'admin-site-enhancements' ),
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$backup_state,
					array(
						'filename'                   => $filename,
						'manifest_counters_repaired' => true,
						'recovered'                  => true,
					)
				)
			);
		}
		$completion_log = $this->helper->get_backup_completion_log_data(
			$backup_type,
			isset( $backup_state['backup_method'] ) ? $backup_state['backup_method'] : 'baseline',
			$file_size,
			$completed_stats
		);
		$logger->log(
			'backup',
			'completed',
			$completion_log['message'],
			$this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$backup_state,
				array_merge(
					array(
						'filename'  => $filename,
						'size'      => $file_size,
						'recovered' => true,
					),
					$completion_log['details']
				)
			)
		);

		// Update state to completed
		$updated_state = array_merge( $backup_state, array(
			'status'          => 'completed',
			'current_step'    => 'completed',
			'message'         => __( 'Backup completed successfully!', 'admin-site-enhancements' ),
			'progress'        => 100,
			'completed_at'    => time(),
			'file_size'       => $file_size,
			'file_size_human' => $this->helper->format_bytes( $file_size ),
			'sub_progress'    => array(
				'current' => 0,
				'total'   => 0,
				'label'   => 'done',
			),
		) );

		// Save the updated state
		set_transient( 'asenha_backup_state_' . $backup_id, $updated_state, HOUR_IN_SECONDS );
		$backup_dir = isset( $updated_state['backup_dir'] ) ? (string) $updated_state['backup_dir'] : '';
		$this->helper->save_backup_state_file( $backup_id, $updated_state, $backup_dir );

		// Schedule delayed cleanup of backup artifacts (state/lock/temp).
		// Keep the final state available briefly so the UI can read it.
		if ( empty( $backup_dir ) ) {
			$backup_dir = $this->helper->get_backup_directory();
		}
		$updated_state['cleanup_scheduled_at'] = time();
		set_transient( 'asenha_backup_state_' . $backup_id, $updated_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $updated_state, $backup_dir );

		$next = wp_next_scheduled( 'asenha_cleanup_backup_state', array( $backup_id, $backup_dir ) );
		if ( false === $next ) {
			wp_schedule_single_event(
				time() + ( 2 * MINUTE_IN_SECONDS ),
				'asenha_cleanup_backup_state',
				array( $backup_id, $backup_dir )
			);
		}

		return $updated_state;
	}

	/**
	 * AJAX: Cancel a backup
	 *
	 * This method sets the cancellation flag. The background process will detect
	 * this flag, perform cleanup, and update the state to 'cleanup_complete'.
	 * JavaScript will poll for this state before showing the success message.
	 */
	public function ajax_cancel_backup() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( empty( $backup_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup ID.', 'admin-site-enhancements' ) ) );
		}

		$transient_key = 'asenha_backup_state_' . $backup_id;

		// Force fresh read by clearing object cache
		wp_cache_delete( $transient_key, 'transient' );
		wp_cache_delete( '_transient_' . $transient_key, 'options' );

		// Get backup state before marking as cancelled
		$backup_state = get_transient( $transient_key );

		if ( ! $backup_state ) {
			$backup_state = $this->helper->find_backup_state_file( $backup_id );
		}

		if ( ! $backup_state || ! is_array( $backup_state ) ) {
			wp_send_json_error( array( 'message' => __( 'Backup not found.', 'admin-site-enhancements' ) ) );
		}

		// Update backup state to cancelled immediately
		// This signals the background process to stop
		// The background process will handle cleanup and set 'cleanup_complete' flag
		$backup_state['status']            = 'cancelled';
		$backup_state['message']           = __( 'Cancelling backup', 'admin-site-enhancements' );
		$backup_state['cancellation_time'] = time();
		$backup_dir                        = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : '';

		// Delete and re-set transient to ensure cache is properly invalidated
		// This ensures the background process sees the updated status
		delete_transient( $transient_key );
		set_transient( $transient_key, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

		// Clear cache again after setting to ensure it's invalidated for all processes
		wp_cache_delete( $transient_key, 'transient' );
		wp_cache_delete( '_transient_' . $transient_key, 'options' );

		// Return immediately - cleanup will be done by background process
		// JavaScript will poll for cleanup_complete flag
		wp_send_json_success( array(
			'message'   => __( 'Cancellation requested. Waiting for cleanup', 'admin-site-enhancements' ),
			'backup_id' => $backup_id,
		) );
	}

	/**
	 * AJAX: Check cancellation cleanup status
	 *
	 * Called by JavaScript to verify that the background process has stopped
	 * and cleanup is complete before showing success message.
	 */
	public function ajax_check_cancel_status() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( empty( $backup_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup ID.', 'admin-site-enhancements' ) ) );
		}

		$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $backup_state ) {
			$backup_state = $this->helper->find_backup_state_file( $backup_id );
		}

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		$temp_dir     = $backup_dir . '/temp_' . $backup_id;

		// Check if cleanup is complete
		// Cleanup is complete when:
		// 1. The transient is deleted (process finished cleanup)
		// 2. OR the cleanup_complete flag is set
		// 3. OR temp directory no longer exists AND enough time has passed

		if ( false === $backup_state ) {
			// No state found anywhere => cleanup complete.
			wp_send_json_success( array(
				'cleanup_complete' => true,
				'message'          => __( 'Backup cancelled.', 'admin-site-enhancements' ),
			) );
			return;
		}

		if ( ! empty( $backup_state['cleanup_complete'] ) ) {
			// Cleanup flag set by background process
			// Now we can delete the transient
			delete_transient( 'asenha_backup_state_' . $backup_id );
			$this->helper->delete_backup_state_file( $backup_id, $backup_dir );
			wp_send_json_success( array(
				'cleanup_complete' => true,
				'message'          => __( 'Backup cancelled.', 'admin-site-enhancements' ),
			) );
			return;
		}

		// Check if temp directory still exists
		$temp_exists = is_dir( $temp_dir );

		// Check if ZIP file is still being written
		$zip_exists = false;
		if ( ! empty( $backup_state['filename'] ) ) {
			$backup_path = $backup_dir . '/' . $backup_state['filename'];
			$zip_exists  = file_exists( $backup_path );
		}

		// If cancellation was requested more than 30 seconds ago and temp is gone,
		// assume cleanup is complete (background process may have finished)
		$cancellation_time = isset( $backup_state['cancellation_time'] ) ? $backup_state['cancellation_time'] : 0;
		$time_elapsed      = time() - $cancellation_time;

		if ( $time_elapsed > 30 && ! $temp_exists && ! $zip_exists ) {
			// Cleanup appears complete, clean up transient
			$logger = new ASENHA_Site_Backup_Logger();
			$backup_type = isset( $backup_state['type'] ) ? $backup_state['type'] : 'unknown';
			$logger->log(
				'backup',
				'cancelled',
				__( 'Backup cancelled by user', 'admin-site-enhancements' ),
				$this->get_backup_log_details( $backup_id, $backup_type, $backup_state )
			);
			delete_transient( 'asenha_backup_state_' . $backup_id );
			$this->helper->delete_backup_state_file( $backup_id, $backup_dir );
			wp_send_json_success( array(
				'cleanup_complete' => true,
				'message'          => __( 'Backup cancelled.', 'admin-site-enhancements' ),
			) );
			return;
		}

		// If too much time has passed (e.g., 60 seconds), force cleanup
		if ( $time_elapsed > 60 ) {
			$this->force_cleanup( $backup_id, $backup_state );
			wp_send_json_success( array(
				'cleanup_complete' => true,
				'message'          => __( 'Backup cancelled.', 'admin-site-enhancements' ),
			) );
			return;
		}

		// Still waiting for background process
		wp_send_json_success( array(
			'cleanup_complete' => false,
			'message'          => __( 'Cancelling', 'admin-site-enhancements' ),
			'temp_exists'      => $temp_exists,
			'zip_exists'       => $zip_exists,
			'time_elapsed'     => $time_elapsed,
		) );
	}

	/**
	 * Force cleanup of backup files
	 *
	 * Called when background process appears stuck or unresponsive.
	 *
	 * @param string $backup_id    Backup ID.
	 * @param array  $backup_state Current backup state.
	 */
	private function force_cleanup( $backup_id, $backup_state ) {
		$backup_dir   = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		$temp_dir     = $backup_dir . '/temp_' . $backup_id;
		$file_handler = new ASENHA_Site_Backup_File_Handler();

		// Delete temporary directory if it exists
		if ( is_dir( $temp_dir ) ) {
			$file_handler->delete_directory( $temp_dir );
		}

		// Delete partial backup ZIP file if filename is known
		if ( ! empty( $backup_state['filename'] ) ) {
			$backup_path = $backup_dir . '/' . $backup_state['filename'];
			if ( file_exists( $backup_path ) ) {
				wp_delete_file( $backup_path );
			}
		}

		// Log the forced cancellation
		$logger = new ASENHA_Site_Backup_Logger();
		$backup_type = isset( $backup_state['type'] ) ? $backup_state['type'] : 'unknown';
		$logger->log(
			'backup',
			'cancelled',
			__( 'Backup cancelled (forced cleanup)', 'admin-site-enhancements' ),
			$this->get_backup_log_details( $backup_id, $backup_type, $backup_state )
		);

		// Delete file-based state too (best-effort).
		$this->helper->delete_backup_state_file( $backup_id, $backup_dir );

		// Delete the transient
		delete_transient( 'asenha_backup_state_' . $backup_id );
	}

	/**
	 * AJAX: Save a backup archive note (per-chain, stored on baseline).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_save_backup_archive_note() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$filename = $this->get_request_filename_basename( $_POST, 'filename' );
		$baseline_filename = $this->get_request_filename_basename( $_POST, 'baseline_filename' );
		if ( '' === $baseline_filename ) {
			$baseline_filename = $filename;
		}
		if ( '' === $baseline_filename ) {
			wp_send_json_error( array( 'message' => __( 'Invalid filename.', 'admin-site-enhancements' ) ) );
		}

		$context   = isset( $_POST['context'] ) ? sanitize_key( (string) wp_unslash( $_POST['context'] ) ) : 'local';
		$origin_id = isset( $_POST['origin_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['origin_id'] ) ) : '';
		$raw_note  = isset( $_POST['note'] ) ? (string) wp_unslash( $_POST['note'] ) : '';

		$saved     = false;
		$has_note  = false;
		$note_html = '';
		if ( 'storage' === $context ) {
			if ( '' === $origin_id || ! class_exists( 'ASENHA_Site_Backup_Storage_API' ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid storage context.', 'admin-site-enhancements' ) ) );
			}
			$storage_api = new ASENHA_Site_Backup_Storage_API();
			$note        = $storage_api->normalize_storage_backup_note_for_storage( $raw_note );
			$saved       = $storage_api->update_storage_backup_note( $origin_id, $baseline_filename, $note );
			$has_note    = $storage_api->storage_backup_note_is_nonempty( $note );
			$note_html   = $has_note ? $storage_api->format_storage_backup_note_for_display( $note ) : '';
		} elseif ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index     = new ASENHA_Site_Backup_Archives_Index();
			$note      = $index->normalize_backup_note_for_storage( $raw_note );
			$saved     = $index->update_backup_note( $baseline_filename, $note );
			$has_note  = $index->backup_note_is_nonempty( $note );
			$note_html = $has_note ? $index->format_backup_note_for_display( $note ) : '';
		}

		if ( ! $saved ) {
			wp_send_json_error( array( 'message' => __( 'Failed to save backup note.', 'admin-site-enhancements' ) ) );
		}

		wp_send_json_success(
			array(
				'has_note'  => $has_note,
				'note_html' => $note_html,
			)
		);
	}

	/**
	 * AJAX: Delete a backup
	 */
	public function ajax_delete_backup() {
		$is_internal_policy_delete = $this->is_valid_internal_policy_delete_request();

		// Verify nonce/capabilities for regular admin requests.
		if ( ! $is_internal_policy_delete ) {
			if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
				wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
			}
		}

		$filename = $this->get_request_filename_basename( $_POST, 'filename' );

		if ( empty( $filename ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid filename.', 'admin-site-enhancements' ) ) );
		}

		$result = $this->delete_backup_local_internal( $filename );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();
			wp_send_json_error(
				array(
					'message'           => $result->get_error_message(),
					'deleted_filenames' => isset( $data['deleted_filenames'] ) && is_array( $data['deleted_filenames'] ) ? array_values( array_unique( array_filter( $data['deleted_filenames'] ) ) ) : array(),
					'missing_filenames' => isset( $data['missing_filenames'] ) && is_array( $data['missing_filenames'] ) ? array_values( array_unique( array_filter( $data['missing_filenames'] ) ) ) : array(),
				)
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Delete one backup from local storage (chain-aware).
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Backup filename.
	 * @return array<string,mixed>|WP_Error
	 */
	private function delete_backup_local_internal( $filename ) {
		$filename = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return new WP_Error( 'asenha_invalid_filename', __( 'Invalid filename.', 'admin-site-enhancements' ) );
		}

		$backup_dir      = (string) $this->helper->get_backup_directory();
		$backup_dir_real = realpath( $backup_dir );

		// Resolve cascade targets (base + incrementals, or incremental + downstream) for local deletion.
		$targets = $this->resolve_cascade_delete_targets( $filename, 'local' );
		$targets = is_array( $targets ) ? $targets : array( $filename );
		$targets = array_values(
			array_unique(
				array_filter(
					array_map( array( $this, 'sanitize_backup_filename_basename' ), $targets )
				)
			)
		);
		if ( empty( $targets ) ) {
			$targets = array( $filename );
		}

		// Best-effort: capture sidecar artifacts from index before we mutate it.
		$snapshots_by_fn = array();
		$artifacts_by_fn = array();
		$backup_ids_by_fn = array();
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index     = new ASENHA_Site_Backup_Archives_Index();
			$by_backup = $index->get_backups();
			foreach ( $targets as $tfn ) {
				if ( empty( $by_backup[ $tfn ] ) || ! is_array( $by_backup[ $tfn ] ) ) {
					continue;
				}
				$meta = $by_backup[ $tfn ];
				if ( ! empty( $meta['wp_content_snapshot'] ) ) {
					$snapshots_by_fn[ $tfn ] = $this->sanitize_backup_filename_basename( (string) $meta['wp_content_snapshot'] );
				}
				if ( ! empty( $meta['artifacts'] ) && is_array( $meta['artifacts'] ) ) {
					$artifacts_by_fn[ $tfn ] = $meta['artifacts'];
				}
				if ( ! empty( $meta['backup_id'] ) ) {
					$backup_ids_by_fn[ $tfn ] = sanitize_text_field( (string) $meta['backup_id'] );
				}
			}
		}

		$deleted = array();
		$missing = array();

		foreach ( $targets as $tfn ) {
			$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
			if ( '' === $tfn ) {
				continue;
			}

			$file_path = $backup_dir . '/' . $tfn;

			// If the file is gone, treat as idempotent delete: update index + proceed.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( ! file_exists( $file_path ) ) {
				$missing[] = $tfn;
				if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
					$index = new ASENHA_Site_Backup_Archives_Index();
					$index->record_local_backup_deleted( $tfn );
				}
				$backup_id_for_secret = isset( $backup_ids_by_fn[ $tfn ] ) ? sanitize_text_field( (string) $backup_ids_by_fn[ $tfn ] ) : '';
				if ( '' !== $backup_id_for_secret && wp_is_uuid( $backup_id_for_secret ) ) {
					$this->helper->delete_operation_secret( $backup_id_for_secret, $backup_dir );
				}
				$deleted[] = $tfn;
				continue;
			}

			// Verify file is within backup directory.
			$file_real = realpath( $file_path );
			if ( false === $file_real || false === $backup_dir_real || 0 !== strpos( $file_real, $backup_dir_real ) ) {
				return new WP_Error( 'asenha_backup_not_found', __( 'Backup file not found.', 'admin-site-enhancements' ), array( 'deleted_filenames' => $deleted, 'missing_filenames' => $missing ) );
			}

			// Multipart delete: when deleting a *.parts.json logical backup, also delete all part files.
			$meta_suffix = '.parts.json';
			$is_meta     = ( $meta_suffix === substr( $tfn, -strlen( $meta_suffix ) ) );
			if ( $is_meta ) {
				$parts = array();

				// Preferred: read the meta file (if present).
				if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta      = $multipart->read_meta_file( $file_path );
					if ( is_array( $meta ) && ! empty( $meta['parts'] ) && is_array( $meta['parts'] ) ) {
						$parts = $meta['parts'];
					}
				}

				// Fallback: expand from archives index artifacts list (best-effort).
				if ( empty( $parts ) && ! empty( $artifacts_by_fn[ $tfn ] ) && is_array( $artifacts_by_fn[ $tfn ] ) ) {
					foreach ( (array) $artifacts_by_fn[ $tfn ] as $artifact ) {
						$artifact = $this->sanitize_backup_filename_basename( (string) $artifact );
						if ( '' === $artifact || $artifact === $tfn ) {
							continue;
						}
						if ( preg_match( '/\\.part\\d+$/i', $artifact ) ) {
							$parts[] = array( 'name' => $artifact );
						}
					}
				}

				foreach ( (array) $parts as $p ) {
					if ( is_array( $p ) ) {
						$part_name = isset( $p['name'] ) ? $this->sanitize_backup_filename_basename( (string) $p['name'] ) : '';
					} else {
						$part_name = $this->sanitize_backup_filename_basename( (string) $p );
					}

					if ( '' === $part_name ) {
						continue;
					}

					$part_path = $backup_dir . '/' . $part_name;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( file_exists( $part_path ) ) {
						$part_real = realpath( $part_path );
						if ( false !== $part_real && false !== $backup_dir_real && 0 === strpos( $part_real, $backup_dir_real ) ) {
							wp_delete_file( $part_path );
						}
					}
				}
			}

			// Delete the main file itself (zip or meta).
			if ( ! wp_delete_file( $file_path ) ) {
				return new WP_Error(
					'asenha_delete_backup_failed',
					__( 'Failed to delete backup.', 'admin-site-enhancements' ),
					array(
						'deleted_filenames' => $deleted,
						'missing_filenames' => $missing,
					)
				);
			}

			// Update archive bookkeeping (local).
			if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
				$index = new ASENHA_Site_Backup_Archives_Index();
				$index->record_local_backup_deleted( $tfn );
			}

			// Best-effort: delete wp-content snapshot sidecar index for this backup (incremental support).
			$wp_content_snapshot = isset( $snapshots_by_fn[ $tfn ] ) ? $this->sanitize_backup_filename_basename( (string) $snapshots_by_fn[ $tfn ] ) : '';
			if ( '' !== $wp_content_snapshot ) {
				$snapshot_path = $backup_dir . '/' . $wp_content_snapshot;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( file_exists( $snapshot_path ) ) {
					$snapshot_real = realpath( $snapshot_path );
					if ( false !== $snapshot_real && false !== $backup_dir_real && 0 === strpos( $snapshot_real, $backup_dir_real ) ) {
						wp_delete_file( $snapshot_path );
					}
				}
			}

			$backup_id_for_secret = isset( $backup_ids_by_fn[ $tfn ] ) ? sanitize_text_field( (string) $backup_ids_by_fn[ $tfn ] ) : '';
			if ( '' !== $backup_id_for_secret && wp_is_uuid( $backup_id_for_secret ) ) {
				$this->helper->delete_operation_secret( $backup_id_for_secret, $backup_dir );
			}

			$deleted[] = $tfn;
		}

		$deleted = array_values( array_unique( array_filter( $deleted ) ) );
		$missing = array_values( array_unique( array_filter( $missing ) ) );

		// Log the deletion (chain-aware).
		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'delete',
			'completed',
			__( 'Backup deleted', 'admin-site-enhancements' ),
			array(
				'filename'          => $filename,
				'deleted_filenames' => $deleted,
				'missing_filenames' => $missing,
			)
		);

		return array(
			'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
			'deleted_filenames' => $deleted,
			'missing_filenames' => $missing,
		);
	}

	/**
	 * AJAX: Delete a backup from a specific location (remote).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_delete_backup_from_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$filename    = $this->get_request_filename_basename( $_POST, 'filename' );
		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';

		$result = $this->delete_backup_from_location_internal( $filename, $location_id );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();
			wp_send_json_error(
				array(
					'message'           => $result->get_error_message(),
					'deleted_filenames' => isset( $data['deleted_filenames'] ) && is_array( $data['deleted_filenames'] ) ? array_values( array_unique( array_filter( $data['deleted_filenames'] ) ) ) : array(),
				)
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Delete one backup from a remote location (chain-aware).
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename    Backup filename.
	 * @param string $location_id Remote location ID.
	 * @return array<string,mixed>|WP_Error
	 */
	private function delete_backup_from_location_internal( $filename, $location_id ) {
		$filename    = $this->sanitize_backup_filename_basename( (string) $filename );
		$location_id = sanitize_text_field( (string) $location_id );

		if ( '' === $filename ) {
			return new WP_Error( 'asenha_invalid_filename', __( 'Invalid filename.', 'admin-site-enhancements' ) );
		}
		if ( '' === $location_id || 'local' === $location_id ) {
			return new WP_Error( 'asenha_invalid_location', __( 'Invalid location.', 'admin-site-enhancements' ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			return new WP_Error( 'asenha_locations_unavailable', __( 'Remote locations are not available.', 'admin-site-enhancements' ) );
		}

		$locations_store = new ASENHA_Site_Backup_Locations();
		$remote          = $locations_store->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) ) {
			return new WP_Error( 'asenha_remote_location_not_found', __( 'Remote location not found.', 'admin-site-enhancements' ) );
		}
		$remote_type = isset( $remote['type'] ) ? (string) $remote['type'] : '';
		if ( empty( $remote['enabled'] ) ) {
			return new WP_Error( 'asenha_remote_location_unavailable', __( 'Remote location is not available.', 'admin-site-enhancements' ) );
		}

		// Cascade delete targets: base + all incrementals, or incremental + downstream (in this location only).
		$targets = $this->resolve_cascade_delete_targets( $filename, $location_id );
		$targets = is_array( $targets ) ? $targets : array( $filename );
		$targets = array_values(
			array_unique(
				array_filter(
					array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $targets )
				)
			)
		);
		if ( empty( $targets ) ) {
			$targets = array( $filename );
		}

		// Index snapshot for artifact expansion (multipart) where needed.
		$by_backup_for_delete = array();
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			$by_backup_for_delete = $index->get_backups();
			$by_backup_for_delete = is_array( $by_backup_for_delete ) ? $by_backup_for_delete : array();
		}
		$snapshots_by_fn  = array();
		$backup_ids_by_fn = array();
		foreach ( (array) $targets as $tfn ) {
			if ( ! isset( $by_backup_for_delete[ $tfn ] ) || ! is_array( $by_backup_for_delete[ $tfn ] ) ) {
				continue;
			}
			$meta = $by_backup_for_delete[ $tfn ];
			if ( ! empty( $meta['backup_id'] ) ) {
				$backup_ids_by_fn[ $tfn ] = sanitize_text_field( (string) $meta['backup_id'] );
			}
			if ( empty( $meta['wp_content_snapshot'] ) || ! is_string( $meta['wp_content_snapshot'] ) ) {
				continue;
			}
			$snapshot_basename = $this->sanitize_backup_filename_basename( $meta['wp_content_snapshot'] );
			if ( '' !== $snapshot_basename ) {
				$snapshots_by_fn[ $tfn ] = $snapshot_basename;
			}
		}
		$backup_dir      = (string) $this->helper->get_backup_directory();
		$backup_dir_real = is_dir( $backup_dir ) ? realpath( $backup_dir ) : false;

		/*
		 * A remote deletion failure can mean that the remote artifact is already
		 * gone, or that the location is temporarily unreachable. In either case,
		 * keep the local index from retaining a stale remote-location membership.
		 * The local archive itself is not removed by record_remote_absence...().
		 */
		$build_delete_error = function ( $code, $message, $failure_targets = array(), $error_data = array() ) use ( $filename, $location_id, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real ) {
			$error_data = is_array( $error_data ) ? $error_data : array();
			$known_deleted = isset( $error_data['deleted_filenames'] ) && is_array( $error_data['deleted_filenames'] )
				? $error_data['deleted_filenames']
				: array();
			$failure_targets = is_array( $failure_targets ) ? $failure_targets : array( $failure_targets );
			$failure_targets = array_merge( $known_deleted, $failure_targets );
			if ( empty( $failure_targets ) ) {
				$failure_targets = array( $filename );
			}

			$reconciled = array();
			foreach ( $failure_targets as $failure_filename ) {
				$failure_filename = $this->sanitize_backup_filename_basename( (string) $failure_filename );
				if ( '' === $failure_filename || in_array( $failure_filename, $reconciled, true ) ) {
					continue;
				}

				$this->record_remote_absence_and_maybe_cleanup_snapshot(
					$location_id,
					$failure_filename,
					$snapshots_by_fn,
					$backup_ids_by_fn,
					$backup_dir,
					$backup_dir_real
				);
				$reconciled[] = $failure_filename;
			}

			$error_data['deleted_filenames'] = array_values( array_unique( array_filter( $reconciled ) ) );

			return new WP_Error( $code, $message, $error_data );
		};

		if ( 'wp_site' === $remote_type ) {
			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$storage_site_url = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
			$storage_site_url = untrailingslashit( $storage_site_url );
			if ( '' === $storage_site_url ) {
				return $build_delete_error( 'asenha_storage_url_missing', __( 'Storage site URL is missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}
			$secret = $locations_store->get_wp_site_secret_plaintext( $location_id );
			if ( '' === $secret ) {
				return $build_delete_error( 'asenha_storage_secret_missing', __( 'Secret key is missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$endpoint = trailingslashit( $storage_site_url ) . 'wp-json/asenha/v1/storage/delete';
			$deleted  = array();

			foreach ( (array) $targets as $tfn ) {
				$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
				if ( '' === $tfn ) {
					continue;
				}

				$payload = array(
					'origin_secret_key' => $secret,
					'filename'          => $tfn,
				);
				$response = wp_remote_post(
					$endpoint,
					array(
						'timeout'     => 20,
						'redirection' => 3,
						'sslverify'   => true,
						'headers'     => array( 'Content-Type' => 'application/json' ),
						'body'        => wp_json_encode( $payload ),
					)
				);
				if ( is_wp_error( $response ) ) {
					return $build_delete_error( 'asenha_wp_site_delete_failed', $response->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
				}
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( $code < 200 || $code >= 300 ) {
					return $build_delete_error( 'asenha_wp_site_delete_failed', __( 'Failed to delete archive from the storage site.', 'admin-site-enhancements' ), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
				}

				$this->record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $tfn, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real );
				$deleted[] = $tfn;
			}

			return array(
				'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
				'deleted_filenames' => array_values( array_unique( array_filter( $deleted ) ) ),
			);
		}

		if ( 'google_drive' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Google_Drive_Client' ) ) {
				return $build_delete_error( 'asenha_google_drive_client_unavailable', __( 'Google Drive client is not available.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$client_id     = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
			$client_secret = $locations_store->get_google_drive_client_secret_plaintext( $location_id );
			$refresh_token = $locations_store->get_google_drive_refresh_token_plaintext( $location_id );
			$folder_id     = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';
			if ( '' === $client_id || '' === $client_secret ) {
				return $build_delete_error( 'asenha_google_drive_credentials_missing', __( 'Google Drive client credentials are missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}
			if ( '' === $refresh_token ) {
				return $build_delete_error( 'asenha_google_drive_refresh_missing', __( 'Google Drive is not connected for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}
			if ( '' === $folder_id ) {
				return $build_delete_error( 'asenha_google_drive_folder_missing', __( 'Google Drive folder is not configured for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$gclient = new ASENHA_Site_Backup_Google_Drive_Client();
			$tok     = $gclient->refresh_access_token( $client_id, $client_secret, $refresh_token );
			if ( is_wp_error( $tok ) ) {
				return $build_delete_error( 'asenha_google_drive_token_failed', $tok->get_error_message(), array( $filename ) );
			}
			$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
			if ( '' === $access_token ) {
				return $build_delete_error( 'asenha_google_drive_token_missing', __( 'Failed to obtain Google Drive access token.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$deleted = array();
			foreach ( (array) $targets as $tfn ) {
				$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
				if ( '' === $tfn ) {
					continue;
				}
				$artifacts = array( $tfn );
				if ( isset( $by_backup_for_delete[ $tfn ] ) && is_array( $by_backup_for_delete[ $tfn ] ) && ! empty( $by_backup_for_delete[ $tfn ]['artifacts'] ) && is_array( $by_backup_for_delete[ $tfn ]['artifacts'] ) ) {
					$artifacts = $by_backup_for_delete[ $tfn ]['artifacts'];
				}
				$artifacts = array_values(
					array_unique(
						array_filter(
							array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $artifacts )
						)
					)
				);
				if ( empty( $artifacts ) ) {
					$artifacts = array( $tfn );
				}

				foreach ( $artifacts as $artifact ) {
					$artifact = $this->sanitize_backup_filename_basename( (string) $artifact );
					if ( '' === $artifact ) {
						continue;
					}
					$found = $gclient->find_file_in_folder_by_name( $access_token, $folder_id, $artifact, 'files(id,name)' );
					if ( is_wp_error( $found ) ) {
						return $build_delete_error( 'asenha_google_drive_delete_failed', $found->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
					}
					if ( false === $found ) {
						continue;
					}
					$file_id = isset( $found['id'] ) ? sanitize_text_field( (string) $found['id'] ) : '';
					if ( '' === $file_id ) {
						continue;
					}
					$del = $gclient->delete_file( $access_token, $file_id );
					if ( is_wp_error( $del ) ) {
						return $build_delete_error( 'asenha_google_drive_delete_failed', $del->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
					}
				}

				$this->record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $tfn, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real );
				$deleted[] = $tfn;
			}

			return array(
				'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
				'deleted_filenames' => array_values( array_unique( array_filter( $deleted ) ) ),
			);
		}

		if ( 'dropbox' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Dropbox_Client' ) ) {
				return $build_delete_error( 'asenha_dropbox_client_unavailable', __( 'Dropbox client is not available.', 'admin-site-enhancements' ), array( $filename ) );
			}
			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$app_key       = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
			$app_secret    = $locations_store->get_dropbox_app_secret_plaintext( $location_id );
			$refresh_token = $locations_store->get_dropbox_refresh_token_plaintext( $location_id );
			$folder_path   = isset( $cfg['folder_path'] ) ? sanitize_text_field( (string) $cfg['folder_path'] ) : '';
			if ( '' === $app_key || '' === $app_secret ) {
				return $build_delete_error( 'asenha_dropbox_credentials_missing', __( 'Dropbox app credentials are missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}
			if ( '' === $refresh_token ) {
				return $build_delete_error( 'asenha_dropbox_refresh_missing', __( 'Dropbox is not connected for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}
			if ( '' === $folder_path ) {
				return $build_delete_error( 'asenha_dropbox_folder_missing', __( 'Dropbox folder is not configured for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$dclient = new ASENHA_Site_Backup_Dropbox_Client();
			$tok     = $dclient->refresh_access_token( $app_key, $app_secret, $refresh_token );
			if ( is_wp_error( $tok ) ) {
				return $build_delete_error( 'asenha_dropbox_token_failed', $tok->get_error_message(), array( $filename ) );
			}
			$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
			if ( '' === $access_token ) {
				return $build_delete_error( 'asenha_dropbox_token_missing', __( 'Failed to obtain Dropbox access token.', 'admin-site-enhancements' ), array( $filename ) );
			}
			$folder_path = '/' . ltrim( $folder_path, '/' );
			$folder_path = rtrim( $folder_path, '/' );

			$deleted = array();
			foreach ( (array) $targets as $tfn ) {
				$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
				if ( '' === $tfn ) {
					continue;
				}
				$artifacts = array( $tfn );
				if ( isset( $by_backup_for_delete[ $tfn ] ) && is_array( $by_backup_for_delete[ $tfn ] ) && ! empty( $by_backup_for_delete[ $tfn ]['artifacts'] ) && is_array( $by_backup_for_delete[ $tfn ]['artifacts'] ) ) {
					$artifacts = $by_backup_for_delete[ $tfn ]['artifacts'];
				}
				$artifacts = array_values(
					array_unique(
						array_filter(
							array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $artifacts )
						)
					)
				);
				if ( empty( $artifacts ) ) {
					$artifacts = array( $tfn );
				}

				foreach ( $artifacts as $artifact ) {
					$artifact = $this->sanitize_backup_filename_basename( (string) $artifact );
					if ( '' === $artifact ) {
						continue;
					}
					$remote_path = ( '' === $folder_path || '/' === $folder_path ) ? ( '/' . $artifact ) : ( $folder_path . '/' . $artifact );
					$del = $dclient->delete_path( $access_token, $remote_path );
					if ( is_wp_error( $del ) && 'asenha_dropbox_not_found' !== $del->get_error_code() ) {
						return $build_delete_error( 'asenha_dropbox_delete_failed', $del->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
					}
				}

				$this->record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $tfn, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real );
				$deleted[] = $tfn;
			}

			return array(
				'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
				'deleted_filenames' => array_values( array_unique( array_filter( $deleted ) ) ),
			);
		}

		if ( in_array( $remote_type, array( 's3', 's3_compatible' ), true ) ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_S3_Client' ) ) {
				return $build_delete_error(
					'asenha_s3_client_unavailable',
					's3_compatible' === $remote_type
						? __( 'S3-compatible storage client is not available.', 'admin-site-enhancements' )
						: __( 'Amazon S3 client is not available.', 'admin-site-enhancements' ),
					array( $filename )
				);
			}
			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$bucket          = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
			$region          = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
			$prefix          = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
			$access_key_id   = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
			$endpoint_url    = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
			$force_path_style = ! empty( $cfg['force_path_style'] );
			$secret_access_key = ( 's3_compatible' === $remote_type )
				? $locations_store->get_s3_compatible_secret_access_key_plaintext( $location_id )
				: $locations_store->get_s3_secret_access_key_plaintext( $location_id );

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
			if ( 's3_compatible' === $remote_type && '' === $endpoint_url ) {
				return $build_delete_error( 'asenha_s3_credentials_missing', __( 'S3-compatible endpoint URL is missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}
			if ( '' === $bucket || '' === $access_key_id || '' === $secret_access_key ) {
				return $build_delete_error(
					'asenha_s3_credentials_missing',
					's3_compatible' === $remote_type
						? __( 'S3-compatible storage credentials are missing for this location.', 'admin-site-enhancements' )
						: __( 'Amazon S3 credentials are missing for this location.', 'admin-site-enhancements' ),
					array( $filename )
				);
			}

			$s3      = new ASENHA_Site_Backup_S3_Client();
			$connection_settings = array(
				'endpoint_url'     => $endpoint_url,
				'force_path_style' => $force_path_style,
			);
			$deleted = array();
			foreach ( (array) $targets as $tfn ) {
				$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
				if ( '' === $tfn ) {
					continue;
				}
				$artifacts = array( $tfn );
				if ( isset( $by_backup_for_delete[ $tfn ] ) && is_array( $by_backup_for_delete[ $tfn ] ) && ! empty( $by_backup_for_delete[ $tfn ]['artifacts'] ) && is_array( $by_backup_for_delete[ $tfn ]['artifacts'] ) ) {
					$artifacts = $by_backup_for_delete[ $tfn ]['artifacts'];
				}
				$artifacts = array_values(
					array_unique(
						array_filter(
							array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $artifacts )
						)
					)
				);
				if ( empty( $artifacts ) ) {
					$artifacts = array( $tfn );
				}

				foreach ( $artifacts as $artifact ) {
					$artifact = $this->sanitize_backup_filename_basename( (string) $artifact );
					if ( '' === $artifact ) {
						continue;
					}
					$key = ( '' !== $prefix ) ? ( $prefix . '/' . $artifact ) : $artifact;
					$del = $s3->delete_object( $bucket, $region, $key, $access_key_id, $secret_access_key, $connection_settings );
					if ( is_wp_error( $del ) ) {
						return $build_delete_error( 'asenha_s3_delete_failed', $del->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
					}
				}

				$this->record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $tfn, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real );
				$deleted[] = $tfn;
			}

			return array(
				'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
				'deleted_filenames' => array_values( array_unique( array_filter( $deleted ) ) ),
			);
		}

		if ( 'webdav' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_WebDAV_Client' ) ) {
				return $build_delete_error( 'asenha_webdav_client_unavailable', __( 'WebDAV client is not available.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$safe = $locations_store->get_webdav_settings_safe( $location_id );
			if ( is_wp_error( $safe ) ) {
				return $build_delete_error( 'asenha_webdav_settings_invalid', $safe->get_error_message(), array( $filename ) );
			}

			$password = $locations_store->get_webdav_password_plaintext( $location_id );
			if ( '' === $password ) {
				return $build_delete_error( 'asenha_webdav_password_missing', __( 'WebDAV password is missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
			}

			$base_url   = isset( $safe['base_url'] ) ? esc_url_raw( (string) $safe['base_url'] ) : '';
			$username   = isset( $safe['username'] ) ? sanitize_text_field( (string) $safe['username'] ) : '';
			$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';
			$client     = new ASENHA_Site_Backup_WebDAV_Client();
			$deleted    = array();

			foreach ( (array) $targets as $tfn ) {
				$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
				if ( '' === $tfn ) {
					continue;
				}

				$artifacts = array( $tfn );
				if ( isset( $by_backup_for_delete[ $tfn ] ) && is_array( $by_backup_for_delete[ $tfn ] ) && ! empty( $by_backup_for_delete[ $tfn ]['artifacts'] ) && is_array( $by_backup_for_delete[ $tfn ]['artifacts'] ) ) {
					$artifacts = $by_backup_for_delete[ $tfn ]['artifacts'];
				}
				$artifacts = array_values(
					array_unique(
						array_filter(
							array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $artifacts )
						)
					)
				);
				if ( empty( $artifacts ) ) {
					$artifacts = array( $tfn );
				}

				foreach ( $artifacts as $artifact ) {
					$artifact = $this->sanitize_backup_filename_basename( (string) $artifact );
					if ( '' === $artifact ) {
						continue;
					}

					$remote_path = ( '/' === $remote_dir ) ? ( '/' . $artifact ) : ( rtrim( $remote_dir, '/' ) . '/' . $artifact );
					$del         = $client->delete_path( $base_url, $username, $password, $remote_path );
					if ( is_wp_error( $del ) && 'asenha_webdav_not_found' !== $del->get_error_code() ) {
						return $build_delete_error( 'asenha_webdav_delete_failed', $del->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
					}
				}

				$this->record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $tfn, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real );
				$deleted[] = $tfn;
			}

			return array(
				'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
				'deleted_filenames' => array_values( array_unique( array_filter( $deleted ) ) ),
			);
		}

		if ( 'sftp' !== $remote_type ) {
			return $build_delete_error( 'asenha_remote_location_unavailable', __( 'Remote location is not available.', 'admin-site-enhancements' ), array( $filename ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			return $build_delete_error( 'asenha_sftp_client_unavailable', __( 'SFTP client is not available.', 'admin-site-enhancements' ), array( $filename ) );
		}

		$safe = $locations_store->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $safe ) ) {
			return $build_delete_error( 'asenha_sftp_settings_invalid', $safe->get_error_message(), array( $filename ) );
		}
		$password = $locations_store->get_sftp_password_plaintext( $location_id );
		if ( '' === $password ) {
			return $build_delete_error( 'asenha_sftp_password_missing', __( 'SFTP password is missing for this location.', 'admin-site-enhancements' ), array( $filename ) );
		}

		$host       = isset( $safe['host'] ) ? (string) $safe['host'] : '';
		$port       = isset( $safe['port'] ) ? (int) $safe['port'] : 22;
		$username   = isset( $safe['username'] ) ? (string) $safe['username'] : '';
		$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';
		$client     = new ASENHA_Site_Backup_SFTP_Client();
		$ok         = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $ok ) ) {
			return $build_delete_error( 'asenha_sftp_connect_failed', $ok->get_error_message(), array( $filename ) );
		}

		$deleted = array();
		foreach ( (array) $targets as $tfn ) {
			$tfn = $this->sanitize_backup_filename_basename( (string) $tfn );
			if ( '' === $tfn ) {
				continue;
			}

			$artifacts = array( $tfn );
			if ( isset( $by_backup_for_delete[ $tfn ] ) && is_array( $by_backup_for_delete[ $tfn ] ) && ! empty( $by_backup_for_delete[ $tfn ]['artifacts'] ) && is_array( $by_backup_for_delete[ $tfn ]['artifacts'] ) ) {
				$artifacts = $by_backup_for_delete[ $tfn ]['artifacts'];
			}

			$meta_suffix = '.parts.json';
			if ( $meta_suffix === substr( $tfn, -strlen( $meta_suffix ) ) && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$meta_path = $backup_dir . '/' . $tfn;
				if ( file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta      = $multipart->read_meta_file( $meta_path );
					if ( is_array( $meta ) && ! empty( $meta['parts'] ) && is_array( $meta['parts'] ) ) {
						$expanded = array( $tfn );
						foreach ( $meta['parts'] as $p ) {
							if ( ! is_array( $p ) || empty( $p['name'] ) ) {
								continue;
							}
							$part_name = $this->sanitize_backup_filename_basename( (string) $p['name'] );
							if ( '' !== $part_name ) {
								$expanded[] = $part_name;
							}
						}
						$artifacts = $expanded;
					}
				}
			}

			$artifacts = array_values(
				array_unique(
					array_filter(
						array_map( array( $this, 'sanitize_backup_filename_basename' ), (array) $artifacts )
					)
				)
			);
			if ( empty( $artifacts ) ) {
				$artifacts = array( $tfn );
			}

			foreach ( $artifacts as $artifact ) {
				$artifact = $this->sanitize_backup_filename_basename( (string) $artifact );
				if ( '' === $artifact ) {
					continue;
				}
				$remote_path = ( '/' === $remote_dir ) ? ( '/' . $artifact ) : ( rtrim( $remote_dir, '/' ) . '/' . $artifact );
				$res = $client->delete_file( $remote_path );
				if ( is_wp_error( $res ) ) {
					$stat = $client->stat_file( $remote_path );
					if ( ! is_wp_error( $stat ) ) {
						return $build_delete_error( 'asenha_sftp_delete_failed', $res->get_error_message(), array( $tfn ), array( 'deleted_filenames' => $deleted ) );
					}
				}
			}

			$this->record_remote_absence_and_maybe_cleanup_snapshot( $location_id, $tfn, $snapshots_by_fn, $backup_ids_by_fn, $backup_dir, $backup_dir_real );
			$deleted[] = $tfn;
		}

		return array(
			'message'           => __( 'Backup deleted successfully.', 'admin-site-enhancements' ),
			'deleted_filenames' => array_values( array_unique( array_filter( $deleted ) ) ),
		);
	}

	/**
	 * Download a backup artifact from a remote location.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_download_backup_from_location() {
		// Verify nonce.
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'asenha_site_backup_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'admin-site-enhancements' ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$location_id = isset( $_GET['location_id'] ) ? sanitize_text_field( wp_unslash( $_GET['location_id'] ) ) : '';
		$artifact    = $this->get_request_filename_basename( $_GET, 'artifact' );
		if ( '' === $location_id || 'local' === $location_id || '' === $artifact ) {
			wp_die( esc_html__( 'Invalid request.', 'admin-site-enhancements' ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_die( esc_html__( 'Remote locations are not available.', 'admin-site-enhancements' ) );
		}

		$locations_store = new ASENHA_Site_Backup_Locations();
		$remote          = $locations_store->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) ) {
			wp_die( esc_html__( 'Remote location not found.', 'admin-site-enhancements' ) );
		}

		$remote_type = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
		if ( 'wp_site' === $remote_type ) {
			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$base = isset( $cfg['storage_base_url'] ) ? esc_url_raw( (string) $cfg['storage_base_url'] ) : '';
			$base = untrailingslashit( $base );
			if ( '' === $base ) {
				wp_die( esc_html__( 'Storage base URL is missing for this location.', 'admin-site-enhancements' ) );
			}
			$url = $base . '/' . rawurlencode( $artifact );

			nocache_headers();
			// Use wp_redirect (storage URL is expected to be public).
			wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}

		if ( in_array( $remote_type, array( 's3', 's3_compatible' ), true ) ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_S3_Client' ) ) {
				wp_die(
					esc_html(
						's3_compatible' === $remote_type
							? __( 'S3-compatible storage client is not available.', 'admin-site-enhancements' )
							: __( 'Amazon S3 client is not available.', 'admin-site-enhancements' )
					)
				);
			}

			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$bucket          = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
			$region          = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
			$prefix          = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
			$access_key_id   = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
			$endpoint_url    = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
			$force_path_style = ! empty( $cfg['force_path_style'] );
			$secret_access_key = ( 's3_compatible' === $remote_type )
				? $locations_store->get_s3_compatible_secret_access_key_plaintext( $location_id )
				: $locations_store->get_s3_secret_access_key_plaintext( $location_id );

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

			if ( 's3_compatible' === $remote_type && '' === $endpoint_url ) {
				wp_die( esc_html__( 'S3-compatible endpoint URL is missing for this location.', 'admin-site-enhancements' ) );
			}
			if ( '' === $bucket || '' === $access_key_id || '' === $secret_access_key ) {
				wp_die(
					esc_html(
						's3_compatible' === $remote_type
							? __( 'S3-compatible storage credentials are missing for this location.', 'admin-site-enhancements' )
							: __( 'Amazon S3 credentials are missing for this location.', 'admin-site-enhancements' )
					)
				);
			}

			$key = ( '' !== $prefix ) ? ( $prefix . '/' . $artifact ) : $artifact;

			$s3  = new ASENHA_Site_Backup_S3_Client();
			$url = $s3->presign_get_url(
				$bucket,
				$region,
				$key,
				$access_key_id,
				$secret_access_key,
				300,
				array(
					'endpoint_url'     => $endpoint_url,
					'force_path_style' => $force_path_style,
				)
			);
			if ( is_wp_error( $url ) ) {
				wp_die( esc_html( $url->get_error_message() ) );
			}

			nocache_headers();
			// Use wp_redirect (S3 URL is external).
			wp_redirect( (string) $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}

		if ( 'google_drive' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Google_Drive_Client' ) ) {
				wp_die( esc_html__( 'Google Drive client is not available.', 'admin-site-enhancements' ) );
			}

			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$client_id     = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
			$client_secret = $locations_store->get_google_drive_client_secret_plaintext( $location_id );
			$refresh_token = $locations_store->get_google_drive_refresh_token_plaintext( $location_id );
			$folder_id     = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';

			if ( '' === $client_id || '' === $client_secret ) {
				wp_die( esc_html__( 'Google Drive client credentials are missing for this location.', 'admin-site-enhancements' ) );
			}
			if ( '' === $refresh_token ) {
				wp_die( esc_html__( 'Google Drive is not connected for this location.', 'admin-site-enhancements' ) );
			}
			if ( '' === $folder_id ) {
				wp_die( esc_html__( 'Google Drive folder is not configured for this location.', 'admin-site-enhancements' ) );
			}

			$gclient = new ASENHA_Site_Backup_Google_Drive_Client();
			$tok     = $gclient->refresh_access_token( $client_id, $client_secret, $refresh_token );
			if ( is_wp_error( $tok ) ) {
				wp_die( esc_html( $tok->get_error_message() ) );
			}
			$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
			if ( '' === $access_token ) {
				wp_die( esc_html__( 'Failed to obtain Google Drive access token.', 'admin-site-enhancements' ) );
			}

			$found = $gclient->find_file_in_folder_by_name( $access_token, $folder_id, $artifact, 'files(id,name,size)' );
			if ( is_wp_error( $found ) ) {
				wp_die( esc_html( $found->get_error_message() ) );
			}
			if ( false === $found || empty( $found['id'] ) ) {
				wp_die( esc_html__( 'Backup file not found.', 'admin-site-enhancements' ) );
			}
			$file_id = sanitize_text_field( (string) $found['id'] );

			set_time_limit( 0 );
			$tmp = wp_tempnam( $artifact );
			if ( ! $tmp ) {
				wp_die( esc_html__( 'Failed to prepare download.', 'admin-site-enhancements' ) );
			}

			$dl = $gclient->download_file_to_path( $access_token, $file_id, $tmp );
			if ( is_wp_error( $dl ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				wp_die( esc_html( $dl->get_error_message() ) );
			}

			clearstatcache( true, $tmp );
			$this->serve_backup_artifact_file( $tmp, $artifact, $this->get_backup_artifact_content_type( $artifact ), true );
		}

		if ( 'dropbox' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Dropbox_Client' ) ) {
				wp_die( esc_html__( 'Dropbox client is not available.', 'admin-site-enhancements' ) );
			}

			$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
			$app_key       = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
			$app_secret    = $locations_store->get_dropbox_app_secret_plaintext( $location_id );
			$refresh_token = $locations_store->get_dropbox_refresh_token_plaintext( $location_id );
			$folder_path   = isset( $cfg['folder_path'] ) ? sanitize_text_field( (string) $cfg['folder_path'] ) : '';

			if ( '' === $app_key || '' === $app_secret ) {
				wp_die( esc_html__( 'Dropbox app credentials are missing for this location.', 'admin-site-enhancements' ) );
			}
			if ( '' === $refresh_token ) {
				wp_die( esc_html__( 'Dropbox is not connected for this location.', 'admin-site-enhancements' ) );
			}
			if ( '' === $folder_path ) {
				wp_die( esc_html__( 'Dropbox folder is not configured for this location.', 'admin-site-enhancements' ) );
			}

			$folder_path = '/' . ltrim( $folder_path, '/' );
			$folder_path = rtrim( $folder_path, '/' );
			$remote_path = ( '' === $folder_path || '/' === $folder_path ) ? ( '/' . $artifact ) : ( $folder_path . '/' . $artifact );

			$dclient = new ASENHA_Site_Backup_Dropbox_Client();
			$tok     = $dclient->refresh_access_token( $app_key, $app_secret, $refresh_token );
			if ( is_wp_error( $tok ) ) {
				wp_die( esc_html( $tok->get_error_message() ) );
			}
			$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
			if ( '' === $access_token ) {
				wp_die( esc_html__( 'Failed to obtain Dropbox access token.', 'admin-site-enhancements' ) );
			}

			set_time_limit( 0 );
			$tmp = wp_tempnam( $artifact );
			if ( ! $tmp ) {
				wp_die( esc_html__( 'Failed to prepare download.', 'admin-site-enhancements' ) );
			}

			$dl = $dclient->download_path_to_file( $access_token, $remote_path, $tmp );
			if ( is_wp_error( $dl ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				wp_die( esc_html( $dl->get_error_message() ) );
			}

			clearstatcache( true, $tmp );
			$this->serve_backup_artifact_file( $tmp, $artifact, $this->get_backup_artifact_content_type( $artifact ), true );
		}

		if ( 'webdav' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_WebDAV_Client' ) ) {
				wp_die( esc_html__( 'WebDAV client is not available.', 'admin-site-enhancements' ) );
			}

			$safe = $locations_store->get_webdav_settings_safe( $location_id );
			if ( is_wp_error( $safe ) ) {
				wp_die( esc_html( $safe->get_error_message() ) );
			}

			$password = $locations_store->get_webdav_password_plaintext( $location_id );
			if ( '' === $password ) {
				wp_die( esc_html__( 'WebDAV password is missing for this location.', 'admin-site-enhancements' ) );
			}

			$base_url   = isset( $safe['base_url'] ) ? esc_url_raw( (string) $safe['base_url'] ) : '';
			$username   = isset( $safe['username'] ) ? sanitize_text_field( (string) $safe['username'] ) : '';
			$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';
			$remote_path = ( '/' === $remote_dir ) ? ( '/' . $artifact ) : ( rtrim( $remote_dir, '/' ) . '/' . $artifact );

			$client = new ASENHA_Site_Backup_WebDAV_Client();

			set_time_limit( 0 );
			$tmp = wp_tempnam( $artifact );
			if ( ! $tmp ) {
				wp_die( esc_html__( 'Failed to prepare download.', 'admin-site-enhancements' ) );
			}

			$dl = $client->download_file_to_path( $base_url, $username, $password, $remote_path, $tmp );
			if ( is_wp_error( $dl ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				wp_die( esc_html( $dl->get_error_message() ) );
			}

			clearstatcache( true, $tmp );
			$this->serve_backup_artifact_file( $tmp, $artifact, $this->get_backup_artifact_content_type( $artifact ), true );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			wp_die( esc_html__( 'SFTP client is not available.', 'admin-site-enhancements' ) );
		}

		$safe = $locations_store->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $safe ) ) {
			wp_die( esc_html( $safe->get_error_message() ) );
		}
		$password = $locations_store->get_sftp_password_plaintext( $location_id );
		if ( '' === $password ) {
			wp_die( esc_html__( 'SFTP password is missing for this location.', 'admin-site-enhancements' ) );
		}

		$host      = isset( $safe['host'] ) ? (string) $safe['host'] : '';
		$port      = isset( $safe['port'] ) ? (int) $safe['port'] : 22;
		$username  = isset( $safe['username'] ) ? (string) $safe['username'] : '';
		$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$ok     = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $ok ) ) {
			wp_die( esc_html( $ok->get_error_message() ) );
		}

		$remote_path = ( '/' === $remote_dir ) ? ( '/' . $artifact ) : ( rtrim( $remote_dir, '/' ) . '/' . $artifact );
		$stat = $client->stat_file( $remote_path );
		if ( is_wp_error( $stat ) ) {
			wp_die( esc_html__( 'Backup file not found.', 'admin-site-enhancements' ) );
		}
		$remote_size = isset( $stat['size'] ) ? max( 0, (int) $stat['size'] ) : 0;

		// Download remote file to a temporary local file, then serve it.
		// (This avoids having to rely on SFTP stream wrappers being seekable for direct passthrough.)
		set_time_limit( 0 );
		$tmp = wp_tempnam( $artifact );
		if ( ! $tmp ) {
			wp_die( esc_html__( 'Failed to prepare download.', 'admin-site-enhancements' ) );
		}

		$offset = 0;
		while ( $offset < $remote_size ) {
			$res = $client->download_file_chunked( $remote_path, $tmp, $offset, 8 * 1024 * 1024, 20 );
			if ( is_wp_error( $res ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				wp_die( esc_html( $res->get_error_message() ) );
			}
			$offset = isset( $res['next_offset'] ) ? (int) $res['next_offset'] : $offset;
			if ( ! empty( $res['done'] ) ) {
				break;
			}
		}

		clearstatcache( true, $tmp );
		$this->serve_backup_artifact_file( $tmp, $artifact, $this->get_backup_artifact_content_type( $artifact ), true );
	}

	/**
	 * Guess artifact content type from filename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Filename.
	 * @return string MIME type.
	 */
	private function get_backup_artifact_content_type( $filename ) {
		$meta_suffix = '.parts.json';
		if ( $meta_suffix === substr( (string) $filename, -strlen( $meta_suffix ) ) ) {
			return 'application/json';
		}
		if ( 'zip' === strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
			return 'application/zip';
		}

		return 'application/octet-stream';
	}

	/**
	 * Serve a backup artifact file via PHP streaming.
	 *
	 * Used as a fallback when direct static URLs are unavailable, and for remote
	 * location downloads that proxy through a temporary local file.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path    Absolute file path.
	 * @param string $filename     Download filename.
	 * @param string $content_type MIME type.
	 * @param bool   $delete_after Whether to delete the file after streaming.
	 * @return void
	 */
	private function serve_backup_artifact_file( $file_path, $filename, $content_type = 'application/octet-stream', $delete_after = false ) {
		if ( ! is_readable( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			wp_die( esc_html__( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@ini_set( 'zlib.output_compression', 'Off' );

		clearstatcache( true, $file_path );
		$filesize = (int) filesize( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Pragma: public' );
		header( 'Content-Length: ' . $filesize );

		$handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			wp_die( esc_html__( 'Failed to read backup file.', 'admin-site-enhancements' ) );
		}

		$chunk_size = 1024 * 1024;
		while ( ! feof( $handle ) ) {
			$buffer = fread( $handle, $chunk_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $buffer ) {
				break;
			}
			echo $buffer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( function_exists( 'flush' ) ) {
				flush();
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( $delete_after ) {
			@unlink( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		exit;
	}

	/**
	 * Download a multipart metadata file (*.parts.json).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_download_backup_meta() {
		// Verify nonce.
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'asenha_site_backup_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'admin-site-enhancements' ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$filename = $this->get_request_filename_basename( $_GET, 'filename' );
		$meta_suffix = '.parts.json';
		if ( empty( $filename ) || $meta_suffix !== substr( $filename, -strlen( $meta_suffix ) ) ) {
			wp_die( esc_html__( 'Invalid filename.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$file_path  = $backup_dir . '/' . $filename;

		if ( ! file_exists( $file_path ) || strpos( realpath( $file_path ), realpath( $backup_dir ) ) !== 0 ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_die( esc_html__( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		$this->serve_backup_artifact_file( $file_path, $filename, 'application/json' );
	}

	/**
	 * Download a multipart part file for a given metadata file.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_download_backup_part() {
		// Verify nonce.
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'asenha_site_backup_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'admin-site-enhancements' ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$meta_filename = $this->get_request_filename_basename( $_GET, 'meta' );
		$part_index    = isset( $_GET['part'] ) ? absint( wp_unslash( $_GET['part'] ) ) : 0;

		$meta_suffix = '.parts.json';
		if ( empty( $meta_filename ) || $meta_suffix !== substr( $meta_filename, -strlen( $meta_suffix ) ) || $part_index <= 0 ) {
			wp_die( esc_html__( 'Invalid parameters.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$meta_path  = $backup_dir . '/' . $meta_filename;

		if ( ! file_exists( $meta_path ) || strpos( realpath( $meta_path ), realpath( $backup_dir ) ) !== 0 ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_die( esc_html__( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			wp_die( esc_html__( 'Multipart support not available.', 'admin-site-enhancements' ) );
		}

		$multipart = new ASENHA_Site_Backup_Multipart();
		$meta      = $multipart->read_meta_file( $meta_path );
		if ( is_wp_error( $meta ) ) {
			wp_die( esc_html__( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
		}

		$parts = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();
		$idx0  = $part_index - 1;
		if ( ! isset( $parts[ $idx0 ] ) || ! is_array( $parts[ $idx0 ] ) || empty( $parts[ $idx0 ]['name'] ) ) {
			wp_die( esc_html__( 'Part not found.', 'admin-site-enhancements' ) );
		}

		$part_name = sanitize_file_name( (string) $parts[ $idx0 ]['name'] );
		if ( empty( $part_name ) ) {
			wp_die( esc_html__( 'Part not found.', 'admin-site-enhancements' ) );
		}

		$part_path = $backup_dir . '/' . $part_name;
		if ( ! file_exists( $part_path ) || strpos( realpath( $part_path ), realpath( $backup_dir ) ) !== 0 ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_die( esc_html__( 'Part not found.', 'admin-site-enhancements' ) );
		}

		$this->serve_backup_artifact_file( $part_path, $part_name, $this->get_backup_artifact_content_type( $part_name ) );
	}

	/**
	 * AJAX: Download a backup
	 */
	public function ajax_download_backup() {
		// Verify nonce
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'asenha_site_backup_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'admin-site-enhancements' ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		$filename = $this->get_request_filename_basename( $_GET, 'filename' );

		if ( empty( $filename ) ) {
			wp_die( esc_html__( 'Invalid filename.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$file_path = $backup_dir . '/' . $filename;

		// Verify file exists and is in backup directory
		if ( ! file_exists( $file_path ) || strpos( realpath( $file_path ), realpath( $backup_dir ) ) !== 0 ) {
			wp_die( esc_html__( 'Backup file not found.', 'admin-site-enhancements' ) );
		}

		$this->serve_backup_artifact_file( $file_path, $filename, $this->get_backup_artifact_content_type( $filename ) );
	}

	/**
	 * AJAX: Clear all logs
	 */
	public function ajax_clear_logs() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$result = $logger->clear_logs();

		if ( false !== $result ) {
			wp_send_json_success( array( 'message' => __( 'Logs cleared successfully.', 'admin-site-enhancements' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to clear logs.', 'admin-site-enhancements' ) ) );
		}
	}

	/**
	 * AJAX: Save maximum log entries retention (site-wide).
	 */
	public function ajax_save_log_max_entries() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$requested = isset( $_POST['max_entries'] ) ? absint( wp_unslash( $_POST['max_entries'] ) ) : 0;
		$allowed   = ASENHA_Site_Backup_Logger::get_log_max_entries_allowed_values();
		if ( ! in_array( $requested, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid value.', 'admin-site-enhancements' ) ) );
		}

		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		$options['site_backup']['log_max_entries'] = $requested;
		update_option( ASENHA_SLUG_U . '_extra', $options );

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->trim_logs_to_max_entries( $requested );

		wp_send_json_success( array( 'message' => __( 'Settings saved.', 'admin-site-enhancements' ) ) );
	}

	/**
	 * Get the transient key for cleanup scan results for current user.
	 *
	 * @return string
	 */
	private function get_cleanup_scan_cache_key() {
		$user_id = get_current_user_id();
		return 'asenha_site_backup_cleanup_scan_' . (int) $user_id;
	}

	/**
	 * Load scan cache (best-effort).
	 *
	 * @return array|false
	 */
	private function get_cleanup_scan_cache() {
		$cache = get_transient( $this->get_cleanup_scan_cache_key() );
		return is_array( $cache ) ? $cache : false;
	}

	/**
	 * AJAX: Scan for cleanup artifacts (grouped).
	 */
	public function ajax_scan_cleanup_artifacts() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$cleanup = new ASENHA_Site_Backup_Cleanup();
		$result  = $cleanup->scan();

		// Cache scan results briefly to validate subsequent delete requests without re-scanning.
		set_transient( $this->get_cleanup_scan_cache_key(), $result, 10 * MINUTE_IN_SECONDS );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Delete a single cleanup artifact (or invalid related zip).
	 */
	public function ajax_delete_cleanup_artifact() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$root_id  = isset( $_POST['root_id'] ) ? sanitize_text_field( wp_unslash( $_POST['root_id'] ) ) : '';
		$rel_path = isset( $_POST['rel_path'] ) ? sanitize_text_field( wp_unslash( $_POST['rel_path'] ) ) : '';
		$kind     = isset( $_POST['kind'] ) ? sanitize_text_field( wp_unslash( $_POST['kind'] ) ) : 'artifact';
		$group_id = isset( $_POST['group_id'] ) ? sanitize_text_field( wp_unslash( $_POST['group_id'] ) ) : '';

		if ( empty( $root_id ) || empty( $rel_path ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid artifact parameters.', 'admin-site-enhancements' ) ) );
		}

		$cleanup = new ASENHA_Site_Backup_Cleanup();

		if ( 'zip' === $kind ) {
			// Only allow deletion of invalid/corrupt zips that were returned by the last scan.
			$cache = $this->get_cleanup_scan_cache();
			$allowed = false;
			if ( is_array( $cache ) && ! empty( $cache['groups'] ) && ! empty( $group_id ) ) {
				foreach ( (array) $cache['groups'] as $g ) {
					if ( ! is_array( $g ) || empty( $g['id'] ) || (string) $g['id'] !== (string) $group_id ) {
						continue;
					}
					foreach ( (array) $g['related_zips'] as $zip ) {
						if ( ! is_array( $zip ) ) {
							continue;
						}
						if ( (string) $zip['root_id'] === (string) $root_id && (string) $zip['rel_path'] === (string) $rel_path && ! empty( $zip['deletable'] ) ) {
							$allowed = true;
							break 2;
						}
					}
				}
			}

			if ( ! $allowed ) {
				wp_send_json_error( array( 'message' => __( 'This zip archive is not eligible for deletion.', 'admin-site-enhancements' ) ) );
			}

			$result = $cleanup->delete_invalid_zip( $root_id, $rel_path );
		} else {
			$result = $cleanup->delete_artifact( $root_id, $rel_path );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Invalidate scan cache after deletion (best-effort).
		delete_transient( $this->get_cleanup_scan_cache_key() );

		wp_send_json_success( array( 'message' => __( 'Deleted successfully.', 'admin-site-enhancements' ) ) );
	}

	/**
	 * AJAX: Delete all artifacts within a specific group (and invalid related zips).
	 */
	public function ajax_delete_cleanup_group() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$group_id = isset( $_POST['group_id'] ) ? sanitize_text_field( wp_unslash( $_POST['group_id'] ) ) : '';
		if ( empty( $group_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid group.', 'admin-site-enhancements' ) ) );
		}

		$cache = $this->get_cleanup_scan_cache();
		if ( false === $cache ) {
			// No cache available: re-scan.
			$cleanup = new ASENHA_Site_Backup_Cleanup();
			$cache   = $cleanup->scan();
			set_transient( $this->get_cleanup_scan_cache_key(), $cache, 10 * MINUTE_IN_SECONDS );
		}

		$target_group = null;
		foreach ( (array) $cache['groups'] as $g ) {
			if ( is_array( $g ) && isset( $g['id'] ) && (string) $g['id'] === (string) $group_id ) {
				$target_group = $g;
				break;
			}
		}

		if ( ! is_array( $target_group ) ) {
			wp_send_json_error( array( 'message' => __( 'Group not found.', 'admin-site-enhancements' ) ) );
		}

		$cleanup = new ASENHA_Site_Backup_Cleanup();
		$deleted = 0;
		$errors  = array();

		// Delete artifacts (top-level nodes).
		foreach ( (array) $target_group['tree'] as $node ) {
			if ( ! is_array( $node ) || empty( $node['root_id'] ) || empty( $node['rel_path'] ) ) {
				continue;
			}
			$res = $cleanup->delete_artifact( (string) $node['root_id'], (string) $node['rel_path'] );
			if ( is_wp_error( $res ) ) {
				$errors[] = $res->get_error_message();
				continue;
			}
			$deleted++;
		}

		// Delete invalid related zips.
		foreach ( (array) $target_group['related_zips'] as $zip ) {
			if ( ! is_array( $zip ) || empty( $zip['deletable'] ) ) {
				continue;
			}
			if ( empty( $zip['root_id'] ) || empty( $zip['rel_path'] ) ) {
				continue;
			}
			$res = $cleanup->delete_invalid_zip( (string) $zip['root_id'], (string) $zip['rel_path'] );
			if ( is_wp_error( $res ) ) {
				$errors[] = $res->get_error_message();
				continue;
			}
			$deleted++;
		}

		delete_transient( $this->get_cleanup_scan_cache_key() );

		if ( ! empty( $errors ) ) {
			wp_send_json_error( array(
				/* translators: %d: deleted items count */
				'message' => sprintf( __( 'Deleted %d item(s), but some items could not be deleted.', 'admin-site-enhancements' ), $deleted ),
				'errors'  => $errors,
			) );
		}

		wp_send_json_success( array(
			/* translators: %d: deleted items count */
			'message' => sprintf( __( 'Deleted %d item(s).', 'admin-site-enhancements' ), $deleted ),
		) );
	}

	/**
	 * AJAX: Delete all cleanup artifacts (and invalid related zips).
	 */
	public function ajax_delete_all_cleanup_artifacts() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$cleanup = new ASENHA_Site_Backup_Cleanup();
		$scan    = $cleanup->scan();

		$deleted = 0;
		$errors  = array();

		foreach ( (array) $scan['groups'] as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( (array) $group['tree'] as $node ) {
				if ( ! is_array( $node ) || empty( $node['root_id'] ) || empty( $node['rel_path'] ) ) {
					continue;
				}
				$res = $cleanup->delete_artifact( (string) $node['root_id'], (string) $node['rel_path'] );
				if ( is_wp_error( $res ) ) {
					$errors[] = $res->get_error_message();
					continue;
				}
				$deleted++;
			}

			foreach ( (array) $group['related_zips'] as $zip ) {
				if ( ! is_array( $zip ) || empty( $zip['deletable'] ) ) {
					continue;
				}
				if ( empty( $zip['root_id'] ) || empty( $zip['rel_path'] ) ) {
					continue;
				}
				$res = $cleanup->delete_invalid_zip( (string) $zip['root_id'], (string) $zip['rel_path'] );
				if ( is_wp_error( $res ) ) {
					$errors[] = $res->get_error_message();
					continue;
				}
				$deleted++;
			}
		}

		delete_transient( $this->get_cleanup_scan_cache_key() );

		if ( ! empty( $errors ) ) {
			wp_send_json_error( array(
				/* translators: %d: deleted items count */
				'message' => sprintf( __( 'Deleted %d item(s), but some items could not be deleted.', 'admin-site-enhancements' ), $deleted ),
				'errors'  => $errors,
			) );
		}

		wp_send_json_success( array(
			/* translators: %d: deleted items count */
			'message' => sprintf( __( 'Deleted %d item(s).', 'admin-site-enhancements' ), $deleted ),
		) );
	}

	/**
	 * AJAX: Get backup list
	 */
	public function ajax_get_backup_list() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$files = $this->helper->get_backup_files();

		wp_send_json_success( array(
			'backups' => $files,
			'total_size' => $this->helper->format_bytes( $this->helper->get_backup_directory_size() ),
		) );
	}

	/**
	 * AJAX: Get backup templates.
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_backup_templates() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		if ( '' !== $type && ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			$type = '';
		}

		$store     = new ASENHA_Site_Backup_Templates();
		$templates = $store->get_templates();

		if ( '' !== $type ) {
			$templates = array_values( array_filter( $templates, function( $tpl ) use ( $type ) {
				return ( is_array( $tpl ) && isset( $tpl['type'] ) && $type === (string) $tpl['type'] );
			} ) );
		}

		wp_send_json_success( array(
			'templates' => $templates,
		) );
	}

	/**
	 * AJAX: Create backup template.
	 *
	 * @since 8.7.0
	 */
	public function ajax_create_backup_template() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$type  = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'full';
		if ( ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			$type = 'full';
		}

		$pattern = isset( $_POST['pattern'] ) ? sanitize_text_field( wp_unslash( $_POST['pattern'] ) ) : 'exclude';
		if ( ! in_array( $pattern, array( 'exclude', 'include' ), true ) ) {
			$pattern = 'exclude';
		}

		if ( '' === $title ) {
			wp_send_json_error( array( 'message' => __( 'Template title is required.', 'admin-site-enhancements' ) ) );
		}

		$excluded_tables = isset( $_POST['excluded_tables'] ) && is_array( $_POST['excluded_tables'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['excluded_tables'] ) )
			: array();
		$excluded_paths = isset( $_POST['excluded_wp_content_paths'] ) && is_array( $_POST['excluded_wp_content_paths'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['excluded_wp_content_paths'] ) )
			: array();

		if ( 'database' === $type ) {
			$excluded_paths = array();
		}
		if ( 'files' === $type ) {
			$excluded_tables = array();
		}

		$store  = new ASENHA_Site_Backup_Templates();
		$result = $store->create_template( array(
			'title'                   => $title,
			'type'                    => $type,
			'pattern'                 => $pattern,
			'excluded_tables'          => $excluded_tables,
			'excluded_wp_content_paths' => $excluded_paths,
		) );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'template' => $result,
		) );
	}

	/**
	 * AJAX: Update backup template.
	 *
	 * @since 8.7.0
	 */
	public function ajax_update_backup_template() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		if ( '' === $template_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid template ID.', 'admin-site-enhancements' ) ) );
		}

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$type  = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		if ( '' !== $type && ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			$type = '';
		}

		$pattern = isset( $_POST['pattern'] ) ? sanitize_text_field( wp_unslash( $_POST['pattern'] ) ) : '';
		if ( '' !== $pattern && ! in_array( $pattern, array( 'exclude', 'include' ), true ) ) {
			$pattern = '';
		}

		$updates = array();
		if ( '' !== $title ) {
			$updates['title'] = $title;
		}
		if ( '' !== $type ) {
			$updates['type'] = $type;
		}
		if ( '' !== $pattern ) {
			$updates['pattern'] = $pattern;
		}

		if ( isset( $_POST['excluded_tables'] ) && is_array( $_POST['excluded_tables'] ) ) {
			$updates['excluded_tables'] = array_map( 'sanitize_text_field', wp_unslash( $_POST['excluded_tables'] ) );
		}
		if ( isset( $_POST['excluded_wp_content_paths'] ) && is_array( $_POST['excluded_wp_content_paths'] ) ) {
			$updates['excluded_wp_content_paths'] = array_map( 'sanitize_text_field', wp_unslash( $_POST['excluded_wp_content_paths'] ) );
		}

		// Enforce type-specific constraints if type is being updated.
		$final_type = $type;
		if ( '' === $final_type ) {
			$store = new ASENHA_Site_Backup_Templates();
			$tpl   = $store->get_template( $template_id );
			$final_type = ( is_array( $tpl ) && isset( $tpl['type'] ) ) ? (string) $tpl['type'] : 'full';
		}
		if ( 'database' === $final_type ) {
			$updates['excluded_wp_content_paths'] = array();
		}
		if ( 'files' === $final_type ) {
			$updates['excluded_tables'] = array();
		}

		$store  = new ASENHA_Site_Backup_Templates();
		$result = $store->update_template( $template_id, $updates );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'template' => $result,
		) );
	}

	/**
	 * AJAX: Delete backup template.
	 *
	 * @since 8.7.0
	 */
	public function ajax_delete_backup_template() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		if ( '' === $template_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid template ID.', 'admin-site-enhancements' ) ) );
		}

		$store  = new ASENHA_Site_Backup_Templates();
		$result = $store->delete_template( $template_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'deleted' => true,
		) );
	}

	/**
	 * Get successful policy run stats from archives index entries.
	 *
	 * Uses completed archive records as source-of-truth for successful policy runs.
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,array<string,mixed>> Map keyed by policy ID.
	 */
	private function get_policy_successful_run_stats_from_archives_index() {
		$stats_by_policy_id = array();

		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return $stats_by_policy_id;
		}

		$archives_index  = new ASENHA_Site_Backup_Archives_Index();
		$indexed_backups = $archives_index->get_backups();
		foreach ( (array) $indexed_backups as $indexed_backup_filename => $indexed_backup_meta ) {
			if ( ! is_array( $indexed_backup_meta ) ) {
				continue;
			}

			$entry_policy_id = isset( $indexed_backup_meta['policy_id'] ) ? sanitize_text_field( (string) $indexed_backup_meta['policy_id'] ) : '';
			if ( '' === $entry_policy_id ) {
				continue;
			}

			$entry_created_at = isset( $indexed_backup_meta['created_at'] ) ? (int) $indexed_backup_meta['created_at'] : 0;
			if ( $entry_created_at <= 0 ) {
				continue;
			}

			$entry_backup_method = isset( $indexed_backup_meta['backup_method'] ) ? sanitize_key( (string) $indexed_backup_meta['backup_method'] ) : '';
			if ( ! in_array( $entry_backup_method, array( 'baseline', 'incremental' ), true ) ) {
				$entry_filename = $this->sanitize_backup_filename_basename( (string) $indexed_backup_filename );
				$parsed_type    = $this->helper->get_backup_type_from_filename( $entry_filename );
				$entry_backup_method = ( is_array( $parsed_type ) && ! empty( $parsed_type['is_incremental'] ) ) ? 'incremental' : 'baseline';
			}

			if ( ! isset( $stats_by_policy_id[ $entry_policy_id ] ) || ! is_array( $stats_by_policy_id[ $entry_policy_id ] ) ) {
				$stats_by_policy_id[ $entry_policy_id ] = array(
					'first_successful_at'   => 0,
					'last_successful_at'    => 0,
					'last_successful_method' => '',
					'successful_runs_count' => 0,
				);
			}

			$policy_stats = $stats_by_policy_id[ $entry_policy_id ];

			$policy_stats['successful_runs_count'] = isset( $policy_stats['successful_runs_count'] )
				? ( (int) $policy_stats['successful_runs_count'] + 1 )
				: 1;

			$first_successful_at = isset( $policy_stats['first_successful_at'] ) ? (int) $policy_stats['first_successful_at'] : 0;
			if ( $first_successful_at <= 0 || $entry_created_at < $first_successful_at ) {
				$policy_stats['first_successful_at'] = $entry_created_at;
			}

			$last_successful_at = isset( $policy_stats['last_successful_at'] ) ? (int) $policy_stats['last_successful_at'] : 0;
			if ( $entry_created_at >= $last_successful_at ) {
				$policy_stats['last_successful_at']     = $entry_created_at;
				$policy_stats['last_successful_method'] = $entry_backup_method;
			}

			$stats_by_policy_id[ $entry_policy_id ] = $policy_stats;
		}

		return $stats_by_policy_id;
	}

	/**
	 * Determine whether a policy start failure should be treated as stale noise.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy    Policy payload.
	 * @param string              $run_type  Requested run type.
	 * @param WP_Error            $error     Start failure object.
	 * @param int                 $failed_at Failure timestamp.
	 * @return array{suppress:bool,archive?:array<string,mixed>,reason?:string}
	 */
	private function should_suppress_policy_start_failure( $policy, $run_type, $error, $failed_at = 0 ) {
		if ( ! ( $error instanceof WP_Error ) ) {
			return array( 'suppress' => false );
		}

		$error_code = sanitize_key( (string) $error->get_error_code() );
		if ( ! in_array( $error_code, array( 'asenha_policy_start_failed', 'asenha_policy_start_invalid_response' ), true ) ) {
			return array( 'suppress' => false );
		}

		return $this->get_policy_start_failure_suppression_context( $policy, $run_type, $failed_at );
	}

	/**
	 * Find a successful archive that satisfies the current policy run window.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy    Policy payload.
	 * @param string              $run_type  Requested run type.
	 * @param int                 $failed_at Failure timestamp.
	 * @return array{suppress:bool,archive?:array<string,mixed>,reason?:string}
	 */
	private function get_policy_start_failure_suppression_context( $policy, $run_type, $failed_at = 0 ) {
		$policy    = is_array( $policy ) ? $policy : array();
		$run_type  = sanitize_key( (string) $run_type );
		$failed_at = max( 0, (int) $failed_at );
		if ( $failed_at <= 0 ) {
			$failed_at = time();
		}

		$archive = $this->find_policy_success_archive_for_start_failure( $policy, $run_type, $failed_at );
		if ( ! is_array( $archive ) ) {
			return array( 'suppress' => false );
		}

		return array(
			'suppress' => true,
			'archive'  => $archive,
			'reason'   => isset( $archive['suppression_reason'] ) ? sanitize_key( (string) $archive['suppression_reason'] ) : 'recent_success',
		);
	}

	/**
	 * Locate the best matching successful archive for one policy start failure.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy    Policy payload.
	 * @param string              $run_type  Requested run type.
	 * @param int                 $failed_at Failure timestamp.
	 * @return array<string,mixed>|false
	 */
	private function find_policy_success_archive_for_start_failure( $policy, $run_type, $failed_at ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return false;
		}

		$policy = is_array( $policy ) ? $policy : array();
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$policy_type     = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		$expected_method = ( 'incremental' === sanitize_key( (string) $run_type ) ) ? 'incremental' : 'baseline';
		$last_run_at     = isset( $policy['last_run_at'] ) ? max( 0, (int) $policy['last_run_at'] ) : 0;
		$now             = time();

		$reference_for_next = $last_run_at > 0 ? $last_run_at : $failed_at;
		$computed_next      = $this->compute_policy_next_run_timestamp( $policy, $reference_for_next );
		$is_stale_retry     = ( $computed_next > ( $now + HOUR_IN_SECONDS ) );

		if ( $is_stale_retry && $last_run_at > 0 ) {
			$window_start       = max( 0, $last_run_at - 15 * MINUTE_IN_SECONDS );
			$window_end         = $now + MINUTE_IN_SECONDS;
			$suppression_reason = 'stale_retry_satisfied';
		} else {
			$window_start       = max( 0, $failed_at - 2 * HOUR_IN_SECONDS );
			$window_end         = $failed_at + 30 * MINUTE_IN_SECONDS;
			$suppression_reason = 'same_run_window';
		}

		$archives_index  = new ASENHA_Site_Backup_Archives_Index();
		$indexed_backups = $archives_index->get_backups();
		$best_match      = false;
		$best_created_at = 0;

		foreach ( (array) $indexed_backups as $indexed_backup_filename => $indexed_backup_meta ) {
			if ( ! is_array( $indexed_backup_meta ) ) {
				continue;
			}

			$entry_policy_id = isset( $indexed_backup_meta['policy_id'] ) ? sanitize_text_field( (string) $indexed_backup_meta['policy_id'] ) : '';
			if ( $entry_policy_id !== $policy_id ) {
				continue;
			}

			$entry_created_at = isset( $indexed_backup_meta['created_at'] ) ? (int) $indexed_backup_meta['created_at'] : 0;
			if ( $entry_created_at <= 0 || $entry_created_at < $window_start || $entry_created_at > $window_end ) {
				continue;
			}

			$entry_filename = $this->sanitize_backup_filename_basename( (string) $indexed_backup_filename );
			$parsed_type    = $this->helper->get_backup_type_from_filename( $entry_filename );
			$entry_type     = 'full';
			if ( is_array( $parsed_type ) ) {
				if ( ! empty( $parsed_type['is_database_only'] ) ) {
					$entry_type = 'database';
				} elseif ( ! empty( $parsed_type['is_files_only'] ) ) {
					$entry_type = 'files';
				}
			}
			if ( $entry_type !== $policy_type ) {
				continue;
			}

			$entry_backup_method = isset( $indexed_backup_meta['backup_method'] ) ? sanitize_key( (string) $indexed_backup_meta['backup_method'] ) : '';
			if ( ! in_array( $entry_backup_method, array( 'baseline', 'incremental' ), true ) ) {
				$entry_backup_method = ( is_array( $parsed_type ) && ! empty( $parsed_type['is_incremental'] ) ) ? 'incremental' : 'baseline';
			}
			if ( $entry_backup_method !== $expected_method ) {
				continue;
			}

			if ( $entry_created_at >= $best_created_at ) {
				$best_created_at = $entry_created_at;
				$best_match      = array(
					'filename'           => $entry_filename,
					'created_at'         => $entry_created_at,
					'backup_method'      => $entry_backup_method,
					'backup_id'          => isset( $indexed_backup_meta['backup_id'] ) ? sanitize_text_field( (string) $indexed_backup_meta['backup_id'] ) : '',
					'suppression_reason' => $suppression_reason,
				);
			}
		}

		return is_array( $best_match ) ? $best_match : false;
	}

	/**
	 * Log policy failure notification send/suppress events to backup logs.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $policy_id Policy ID.
	 * @param string              $event     Event slug.
	 * @param array<string,mixed> $context   Optional context payload.
	 * @return void
	 */
	private function log_policy_failure_notification_event( $policy_id, $event, $context = array() ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$event     = sanitize_key( (string) $event );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) || '' === $event || ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$messages = array(
			'sent'                     => __( 'Policy failure notification email sent.', 'admin-site-enhancements' ),
			'suppressed_stale_success' => __( 'Policy failure notification suppressed because a successful backup archive already exists for this run window.', 'admin-site-enhancements' ),
			'suppressed_cooldown'      => __( 'Policy failure notification suppressed by email cooldown.', 'admin-site-enhancements' ),
		);
		$message = isset( $messages[ $event ] ) ? $messages[ $event ] : __( 'Policy failure notification event recorded.', 'admin-site-enhancements' );

		$normalized_context = array(
			'policy_id' => $policy_id,
			'event'     => $event,
		);
		foreach ( (array) $context as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( is_scalar( $value ) || null === $value ) {
				$normalized_context[ $key ] = is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value
					? $value
					: sanitize_text_field( (string) $value );
			}
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			'info',
			$message,
			$normalized_context
		);
	}

	/**
	 * Compare latest baseline full backup size to historical median for one policy (archives index).
	 *
	 * Surfaces a UI warning when the newest indexed baseline is much smaller than prior baselines.
	 *
	 * @since 8.7.0
	 *
	 * @param string               $policy_id       Policy UUID.
	 * @param string               $policy_type     Policy backup type (full|database|files).
	 * @param array<string,array>  $indexed_backups Archives index map (filename => meta).
	 * @return array<string,mixed>
	 */
	private function get_policy_baseline_archive_size_health( $policy_id, $policy_type, $indexed_backups ) {
		$empty = array(
			'warning'            => false,
			'code'                 => '',
			'message'              => '',
			'latest_bytes'         => 0,
			'median_prior_bytes'   => 0,
		);

		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return $empty;
		}

		if ( 'full' !== sanitize_key( (string) $policy_type ) ) {
			return $empty;
		}

		$indexed_backups = is_array( $indexed_backups ) ? $indexed_backups : array();

		$rows = array();
		foreach ( $indexed_backups as $fn => $meta ) {
			if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
				continue;
			}

			$entry_policy = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
			if ( $entry_policy !== $policy_id ) {
				continue;
			}

			$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			if ( 'baseline' !== $bm ) {
				continue;
			}

			$parsed = $this->helper->get_backup_type_from_filename( $fn );
			if ( is_array( $parsed ) && ! empty( $parsed['is_incremental'] ) ) {
				continue;
			}

			$ftype = is_array( $parsed ) && isset( $parsed['type'] ) ? (string) $parsed['type'] : '';
			if ( '' !== $ftype && 'full' !== $ftype ) {
				continue;
			}

			$created = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
			$size    = isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0;
			if ( $created <= 0 || $size <= 0 ) {
				continue;
			}

			$rows[] = array(
				'created_at' => $created,
				'size'       => $size,
			);
		}

		if ( count( $rows ) < 3 ) {
			return $empty;
		}

		usort(
			$rows,
			static function( $a, $b ) {
				return ( (int) $b['created_at'] <=> (int) $a['created_at'] );
			}
		);

		$latest_size = (int) $rows[0]['size'];
		$historical  = array();
		for ( $i = 1, $n = count( $rows ); $i < $n; $i++ ) {
			$historical[] = (int) $rows[ $i ]['size'];
		}

		sort( $historical, SORT_NUMERIC );
		$mid_index = (int) floor( ( count( $historical ) - 1 ) / 2 );
		$median_prior = isset( $historical[ $mid_index ] ) ? (int) $historical[ $mid_index ] : 0;

		$min_median_bytes = 5 * 1024 * 1024;
		if ( $median_prior < $min_median_bytes ) {
			return $empty;
		}

		if ( $latest_size >= (int) round( $median_prior * 0.65 ) ) {
			return $empty;
		}

		return array(
			'warning'            => true,
			'code'               => 'latest_baseline_much_smaller_than_history',
			'message'            => sprintf(
				/* translators: 1: formatted latest backup size, 2: formatted median size of prior baselines */
				__( 'Latest complete backup for this policy is unusually small compared to prior runs (latest %1$s vs typical ~%2$s). Check backup archives and operation logs.', 'admin-site-enhancements' ),
				$this->helper->format_bytes( $latest_size ),
				$this->helper->format_bytes( $median_prior )
			),
			'latest_bytes'       => $latest_size,
			'median_prior_bytes' => $median_prior,
		);
	}

	/**
	 * AJAX: Get backup policies.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_get_backup_policies() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$policies = $store->get_policies_safe();
		$date_format = (string) get_option( 'date_format' );
		$time_format = (string) get_option( 'time_format' );
		if ( '' === $date_format ) {
			$date_format = 'Y-m-d';
		}
		if ( '' === $time_format ) {
			$time_format = 'H:i';
		}
		$wp_timezone = wp_timezone();
		$format_run_datetime = static function( $timestamp ) use ( $date_format, $time_format, $wp_timezone ) {
			$timestamp = max( 0, (int) $timestamp );
			if ( $timestamp <= 0 ) {
				return array(
					'available' => false,
					'date'      => '-',
					'time'      => '-',
				);
			}

			return array(
				'available' => true,
				'date'      => wp_date( $date_format, $timestamp, $wp_timezone ),
				'time'      => wp_date( $time_format, $timestamp, $wp_timezone ),
			);
		};

		$template_titles_by_id = array();
		if ( class_exists( 'ASENHA_Site_Backup_Templates' ) ) {
			$template_store = new ASENHA_Site_Backup_Templates();
			$templates      = $template_store->get_templates();
			foreach ( (array) $templates as $template ) {
				if ( ! is_array( $template ) || empty( $template['id'] ) ) {
					continue;
				}
				$tpl_id = sanitize_text_field( (string) $template['id'] );
				if ( '' === $tpl_id ) {
					continue;
				}
				$template_titles_by_id[ $tpl_id ] = isset( $template['title'] ) ? sanitize_text_field( (string) $template['title'] ) : '';
			}
		}

		$remote_locations_by_id = array();
		if ( class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			$locations_store = new ASENHA_Site_Backup_Locations();
			$locations_safe  = $locations_store->get_locations_safe();
			$remotes         = isset( $locations_safe['remotes'] ) && is_array( $locations_safe['remotes'] ) ? $locations_safe['remotes'] : array();
			foreach ( $remotes as $remote ) {
				if ( ! is_array( $remote ) || empty( $remote['id'] ) ) {
					continue;
				}
				$remote_id = sanitize_text_field( (string) $remote['id'] );
				if ( '' === $remote_id ) {
					continue;
				}
				$remote_type  = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
				$remote_title = isset( $remote['title'] ) ? sanitize_text_field( (string) $remote['title'] ) : '';
				$label        = $this->helper->format_remote_location_label( $remote_type, $remote_title );
				$type_label   = $this->helper->get_remote_location_type_label( $remote_type );
				$title_label  = $remote_title;
				if ( '' === $title_label ) {
					$title_label = __( 'Untitled', 'admin-site-enhancements' );
				}
				if ( '' === $label ) {
					$label = $title_label;
				}
				$remote_locations_by_id[ $remote_id ] = array(
					'label'      => $label,
					'type'       => $remote_type,
					'type_label' => $type_label,
					'title'      => $title_label,
				);
			}
		}

		$all_failure_notification_user_ids = array();
		foreach ( (array) $policies as $policy ) {
			if ( ! is_array( $policy ) ) {
				continue;
			}

			$user_ids = isset( $policy['failure_notification_user_ids'] ) ? $policy['failure_notification_user_ids'] : array();
			$user_ids = $this->normalize_policy_failure_notification_user_ids( $user_ids );
			if ( ! empty( $user_ids ) ) {
				$all_failure_notification_user_ids = array_merge( $all_failure_notification_user_ids, $user_ids );
			}
		}
		$failure_notification_users_by_id = $this->get_policy_failure_notification_users_by_id( $all_failure_notification_user_ids );

		$successful_run_stats_by_policy_id = $this->get_policy_successful_run_stats_from_archives_index();

		$indexed_backups_for_policy_health = array();
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$archives_index_for_policy_health = new ASENHA_Site_Backup_Archives_Index();
			$indexed_backups_for_policy_health = $archives_index_for_policy_health->get_backups();
		}

		$policies_with_estimates = array();
		foreach ( (array) $policies as $policy ) {
			if ( ! is_array( $policy ) ) {
				continue;
			}
			$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';

			$template_id = isset( $policy['template_id'] ) ? sanitize_text_field( (string) $policy['template_id'] ) : '';
			$policy['template_title'] = ( '' !== $template_id && isset( $template_titles_by_id[ $template_id ] ) )
				? $template_titles_by_id[ $template_id ]
				: '';

			$remote_locations = array();
			$policy_locations = isset( $policy['locations'] ) && is_array( $policy['locations'] ) ? $policy['locations'] : array();
			$remote_ids       = isset( $policy_locations['remote_location_ids'] ) && is_array( $policy_locations['remote_location_ids'] )
				? $policy_locations['remote_location_ids']
				: array();
			foreach ( $remote_ids as $remote_id_raw ) {
				$remote_id = sanitize_text_field( (string) $remote_id_raw );
				if ( '' === $remote_id ) {
					continue;
				}
				$remote_meta  = isset( $remote_locations_by_id[ $remote_id ] ) && is_array( $remote_locations_by_id[ $remote_id ] ) ? $remote_locations_by_id[ $remote_id ] : array();
				$remote_label = isset( $remote_meta['label'] ) ? sanitize_text_field( (string) $remote_meta['label'] ) : $remote_id;
				$remote_type  = isset( $remote_meta['type'] ) ? sanitize_key( (string) $remote_meta['type'] ) : '';
				$type_label   = isset( $remote_meta['type_label'] ) ? sanitize_text_field( (string) $remote_meta['type_label'] ) : '';
				$title_label  = isset( $remote_meta['title'] ) ? sanitize_text_field( (string) $remote_meta['title'] ) : '';
				if ( '' === $type_label && '' !== $remote_type ) {
					$type_label = $this->helper->get_remote_location_type_label( $remote_type );
				}
				if ( '' === $title_label && '' !== $remote_label ) {
					$title_label = $remote_label;
				}
				$remote_locations[] = array(
					'id'         => $remote_id,
					'label'      => $remote_label,
					'type'       => $remote_type,
					'type_label' => $type_label,
					'title'      => $title_label,
				);
			}
			$policy['remote_locations'] = $remote_locations;

			$policy_failure_notification_user_ids = isset( $policy['failure_notification_user_ids'] ) ? $policy['failure_notification_user_ids'] : array();
			$policy_failure_notification_user_ids = $this->normalize_policy_failure_notification_user_ids( $policy_failure_notification_user_ids );
			$policy_failure_notification_users = array();
			foreach ( $policy_failure_notification_user_ids as $user_id ) {
				if ( isset( $failure_notification_users_by_id[ $user_id ] ) && is_array( $failure_notification_users_by_id[ $user_id ] ) ) {
					$policy_failure_notification_user = $failure_notification_users_by_id[ $user_id ];
					$full_email                       = isset( $policy_failure_notification_user['email'] ) ? sanitize_email( (string) $policy_failure_notification_user['email'] ) : '';
					$masked_email                     = $this->helper->mask_email_for_display( $full_email );
					$display_name                     = isset( $policy_failure_notification_user['display_name'] ) ? sanitize_text_field( (string) $policy_failure_notification_user['display_name'] ) : '';

					if ( '' === $display_name || $display_name === $full_email ) {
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

					$policy_failure_notification_user['display_name'] = $display_name;
					$policy_failure_notification_user['email']        = $masked_email;
					$policy_failure_notification_user['label']        = sanitize_text_field( $label );

					$policy_failure_notification_users[] = $policy_failure_notification_user;
				}
			}
			$policy['failure_notification_user_ids'] = $policy_failure_notification_user_ids;
			$policy['failure_notification_users']    = $policy_failure_notification_users;

			$policy_type_key = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
			$policy['archives_size_health']          = $this->get_policy_baseline_archive_size_health(
				$policy_id,
				$policy_type_key,
				$indexed_backups_for_policy_health
			);

			$successful_run_stats = ( '' !== $policy_id && isset( $successful_run_stats_by_policy_id[ $policy_id ] ) && is_array( $successful_run_stats_by_policy_id[ $policy_id ] ) )
				? $successful_run_stats_by_policy_id[ $policy_id ]
				: array();
			$last_run_at = isset( $policy['last_run_at'] ) ? (int) $policy['last_run_at'] : 0;
			$next_run_at = isset( $policy['next_run_at'] ) ? (int) $policy['next_run_at'] : 0;
			$total_runs  = isset( $policy['run_count'] ) ? max( 0, (int) $policy['run_count'] ) : 0;
			$successful_runs_count = isset( $successful_run_stats['successful_runs_count'] ) ? max( 0, (int) $successful_run_stats['successful_runs_count'] ) : 0;
			if ( $successful_runs_count > 0 ) {
				$total_runs = $successful_runs_count;
			}

			$last_run_method = $this->infer_policy_last_run_method( $policy );
			$last_successful_run_at = isset( $successful_run_stats['last_successful_at'] ) ? max( 0, (int) $successful_run_stats['last_successful_at'] ) : 0;
			$last_successful_run_method = isset( $successful_run_stats['last_successful_method'] ) ? sanitize_key( (string) $successful_run_stats['last_successful_method'] ) : '';
			if ( $last_successful_run_at > 0 ) {
				$last_run_at = $last_successful_run_at;
				if ( in_array( $last_successful_run_method, array( 'baseline', 'incremental' ), true ) ) {
					$last_run_method = $last_successful_run_method;
				}
			}

			$next_run_method = ( $next_run_at > 0 ) ? $this->determine_policy_method_for_timestamp( $policy, $next_run_at ) : '';
			$last_run_display = $format_run_datetime( $last_run_at );
			$next_run_display = $format_run_datetime( $next_run_at );
			$last_run_display['method'] = $last_run_method;
			$next_run_display['method'] = $next_run_method;
			$first_successful_run_at = isset( $successful_run_stats['first_successful_at'] ) ? max( 0, (int) $successful_run_stats['first_successful_at'] ) : 0;
			$first_successful_run_display = $format_run_datetime( $first_successful_run_at );
			$first_successful_run_display['timestamp'] = $first_successful_run_at;
			$policy['runs_display'] = array(
				'total_runs'            => $total_runs,
				'last_run'              => $last_run_display,
				'next_run'              => $next_run_display,
				'first_successful_run'  => $first_successful_run_display,
			);

			$policy['storage_estimate'] = $this->estimate_policy_storage_requirement( $policy );
			$current_usage = $this->get_policy_current_storage_usage( $policy );
			if ( is_array( $policy['storage_estimate'] ) && is_array( $current_usage ) ) {
				$policy['storage_estimate']['current_total_bytes'] = isset( $current_usage['current_total_bytes'] ) ? (int) $current_usage['current_total_bytes'] : 0;
				$policy['storage_estimate']['current_total_human'] = isset( $current_usage['current_total_human'] ) ? sanitize_text_field( (string) $current_usage['current_total_human'] ) : '';
			}
			$policies_with_estimates[]  = $policy;
		}

		wp_send_json_success(
			array(
				'policies' => $policies_with_estimates,
			)
		);
	}

	/**
	 * AJAX: Create backup policy.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_create_backup_policy() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$payload = $this->get_policy_payload_from_request();
		$payload['next_run_at'] = 0;
		$valid   = $this->validate_policy_payload_for_save( $payload, array() );
		if ( is_wp_error( $valid ) ) {
			wp_send_json_error( array( 'message' => $valid->get_error_message() ) );
		}

		$result = $store->create_policy( $payload );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		if ( ! empty( $result['enabled'] ) ) {
			$this->sync_policy_schedule_for_policy( $result );
		}

		$safe = $store->get_policy_safe( isset( $result['id'] ) ? (string) $result['id'] : '' );
		if ( false === $safe ) {
			$safe = $result;
			if ( is_array( $safe ) ) {
				unset( $safe['archive_encryption_passphrase_payload'] );
				$safe['archive_encryption_passphrase_is_set'] = ! empty( $result['archive_encryption_enabled'] );
			}
		}
		if ( is_array( $safe ) ) {
			$safe['storage_estimate'] = $this->estimate_policy_storage_requirement( $safe );
		}

		wp_send_json_success(
			array(
				'policy' => $safe,
			)
		);
	}

	/**
	 * AJAX: Update backup policy.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_update_backup_policy() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid policy ID.', 'admin-site-enhancements' ) ) );
		}

		$existing = $store->get_policy( $policy_id );
		if ( false === $existing || ! is_array( $existing ) ) {
			wp_send_json_error( array( 'message' => __( 'Policy not found.', 'admin-site-enhancements' ) ) );
		}

		$payload = $this->get_policy_payload_from_request();
		$payload['next_run_at'] = 0;
		$valid   = $this->validate_policy_payload_for_save( $payload, $existing );
		if ( is_wp_error( $valid ) ) {
			wp_send_json_error( array( 'message' => $valid->get_error_message() ) );
		}

		$result = $store->update_policy( $policy_id, $payload );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$schedule_changed = $this->did_policy_schedule_fields_change( $existing, $result );
		if ( $schedule_changed ) {
			$backup_method = isset( $result['backup_method'] ) ? sanitize_key( (string) $result['backup_method'] ) : 'baseline';
			if ( 'incremental' === $backup_method ) {
				$reset_result = $store->update_policy(
					$policy_id,
					array(
						'next_run_at'         => 0,
						'last_baseline_at'    => 0,
						'last_incremental_at' => 0,
						'last_run_type'       => '',
					)
				);
				if ( is_wp_error( $reset_result ) ) {
					wp_send_json_error( array( 'message' => $reset_result->get_error_message() ) );
				}
				$result = $reset_result;
			}

			$this->clear_policy_run_schedule( $policy_id );
		}

		if ( ! empty( $result['enabled'] ) ) {
			$this->sync_policy_schedule_for_policy( $result );
		} else {
			$this->clear_policy_schedule( $policy_id );
		}

		$safe = $store->get_policy_safe( $policy_id );
		if ( is_array( $safe ) ) {
			$safe['storage_estimate'] = $this->estimate_policy_storage_requirement( $safe );
		}

		wp_send_json_success(
			array(
				'policy' => $safe,
			)
		);
	}

	/**
	 * AJAX: Delete backup policy.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_delete_backup_policy() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid policy ID.', 'admin-site-enhancements' ) ) );
		}

		$result = $store->delete_policy( $policy_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$this->clear_policy_schedule( $policy_id );
		$this->clear_deleted_policy_runtime_state( $policy_id );

		wp_send_json_success(
			array(
				'deleted' => true,
			)
		);
	}

	/**
	 * AJAX: Toggle policy enabled/disabled.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_toggle_backup_policy() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		$enabled   = ! empty( $_POST['enabled'] );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid policy ID.', 'admin-site-enhancements' ) ) );
		}

		$result = $store->update_policy(
			$policy_id,
			array(
				'enabled' => (bool) $enabled,
			)
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		if ( $enabled ) {
			$this->sync_policy_schedule_for_policy( $result );
		} else {
			$this->clear_policy_schedule( $policy_id );
		}

		$safe = $store->get_policy_safe( $policy_id );
		if ( is_array( $safe ) ) {
			$safe['storage_estimate'] = $this->estimate_policy_storage_requirement( $safe );
		}

		wp_send_json_success(
			array(
				'policy' => $safe,
			)
		);
	}

	/**
	 * AJAX: Estimate policy storage requirement.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_estimate_backup_policy_storage() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$policy = array();
		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		if ( '' !== $policy_id ) {
			$found = $store->get_policy( $policy_id );
			if ( false !== $found && is_array( $found ) ) {
				$policy = $found;
			}
		}

		if ( empty( $policy ) ) {
			$policy = $this->get_policy_payload_from_request();
		}
		if ( ! is_array( $policy ) || empty( $policy ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid policy payload.', 'admin-site-enhancements' ) ) );
		}

		$estimate = $this->estimate_policy_storage_requirement( $policy );
		wp_send_json_success(
			array(
				'estimate' => $estimate,
			)
		);
	}

	/**
	 * AJAX: Preview policy first run based on current payload.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_preview_backup_policy_first_run() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			wp_send_json_error( array( 'message' => __( 'Policy storage is not available.', 'admin-site-enhancements' ) ) );
		}

		$policy = array();
		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		if ( '' !== $policy_id ) {
			$found = $store->get_policy( $policy_id );
			if ( false !== $found && is_array( $found ) ) {
				$policy = $found;
			}
		}

		if ( empty( $policy ) ) {
			$policy = $this->get_policy_payload_from_request();
		}
		if ( ! is_array( $policy ) || empty( $policy ) ) {
			$fallback_upcoming_runs = array(
				array(
					'available' => false,
					'timestamp' => 0,
					'formatted' => '',
					'method'    => '',
				),
				array(
					'available' => false,
					'timestamp' => 0,
					'formatted' => '',
					'method'    => '',
				),
				array(
					'available' => false,
					'timestamp' => 0,
					'formatted' => '',
					'method'    => '',
				),
			);
			wp_send_json_success(
				array(
					'first_run' => array(
						'available' => false,
						'timestamp' => 0,
						'formatted' => '',
						'method'    => '',
					),
					'second_run' => array(
						'available' => false,
						'timestamp' => 0,
						'formatted' => '',
						'method'    => '',
					),
					'upcoming_runs' => $fallback_upcoming_runs,
				)
			);
		}

		// Force a "first run" computation from current settings, independent of historical runs.
		$policy['next_run_at'] = 0;
		$policy['last_run_at'] = 0;
		$policy['last_baseline_at'] = 0;
		$policy['last_incremental_at'] = 0;

		$upcoming_runs = $this->build_policy_upcoming_runs_preview( $policy, 3 );
		$first_run     = isset( $upcoming_runs[0] ) && is_array( $upcoming_runs[0] )
			? $upcoming_runs[0]
			: array(
				'available' => false,
				'timestamp' => 0,
				'formatted' => '',
				'method'    => '',
			);
		$second_run    = isset( $upcoming_runs[1] ) && is_array( $upcoming_runs[1] )
			? $upcoming_runs[1]
			: array(
				'available' => false,
				'timestamp' => 0,
				'formatted' => '',
				'method'    => '',
			);

		wp_send_json_success(
			array(
				'first_run'     => $first_run,
				'second_run'    => $second_run,
				'upcoming_runs' => $upcoming_runs,
			)
		);
	}

	/**
	 * AJAX: Run a policy immediately.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_run_backup_policy_now() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$policy_id = isset( $_POST['policy_id'] ) ? sanitize_text_field( wp_unslash( $_POST['policy_id'] ) ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid policy ID.', 'admin-site-enhancements' ) ) );
		}

		$result = $this->run_backup_policy_event( $policy_id, true );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Run one policy execution cycle.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @param bool   $force     Whether to force an immediate run.
	 * @return array<string,mixed>|WP_Error
	 */
	public function run_backup_policy_event( $policy_id, $force = false ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$force     = (bool) $force;
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return new WP_Error( 'asenha_invalid_policy_id', __( 'Invalid policy ID.', 'admin-site-enhancements' ) );
		}

		if ( ! $this->acquire_policy_run_lock( $policy_id, ASENHA_SITE_BACKUP_POLICY_RUN_LOCK_TTL ) ) {
			return new WP_Error( 'asenha_policy_run_locked', __( 'A backup run for this policy is already in progress.', 'admin-site-enhancements' ) );
		}

		$keep_lock = false;
		try {
			$store = $this->get_policy_store();
			if ( false === $store ) {
				return new WP_Error( 'asenha_policy_store_unavailable', __( 'Policy storage is not available.', 'admin-site-enhancements' ) );
			}

			$policy = $store->get_policy( $policy_id );
			if ( false === $policy || ! is_array( $policy ) ) {
				$this->clear_policy_schedule( $policy_id );
				$this->clear_deleted_policy_runtime_state( $policy_id );
				return new WP_Error( 'asenha_policy_not_found', __( 'Policy not found.', 'admin-site-enhancements' ) );
			}

			if ( empty( $policy['enabled'] ) && ! $force ) {
				$this->clear_policy_schedule( $policy_id );
				return new WP_Error( 'asenha_policy_disabled', __( 'Policy is disabled.', 'admin-site-enhancements' ) );
			}

			$active_policy_backup = $this->get_recent_policy_backup_activity( $policy_id, 2 * DAY_IN_SECONDS, true );
			if ( is_array( $active_policy_backup ) ) {
				$guardrail = $this->maybe_recover_stalled_policy_backup_activity( $policy_id, $active_policy_backup );
				if ( ! empty( $guardrail['blocked'] ) ) {
					if ( empty( $guardrail['logged'] ) ) {
						$this->log_policy_run_guardrail(
							$policy_id,
							'active_run',
							isset( $guardrail['context'] ) && is_array( $guardrail['context'] ) ? $guardrail['context'] : array()
						);
					}

					return new WP_Error( 'asenha_policy_run_locked', __( 'A backup run for this policy is already in progress.', 'admin-site-enhancements' ) );
				}

				$active_policy_backup = $this->get_recent_policy_backup_activity( $policy_id, 2 * DAY_IN_SECONDS, true );
			}

			$policy = $this->get_stored_policy( $policy_id );
			if ( false === $policy ) {
				$this->clear_policy_schedule( $policy_id );
				$this->clear_deleted_policy_runtime_state( $policy_id );
				return new WP_Error( 'asenha_policy_not_found', __( 'Policy not found.', 'admin-site-enhancements' ) );
			}

			if ( is_array( $active_policy_backup ) ) {
				return new WP_Error( 'asenha_policy_run_locked', __( 'A backup run for this policy is already in progress.', 'admin-site-enhancements' ) );
			}

			$run_decision_meta = array();
			$run_type          = $this->determine_policy_run_type( $policy, $force, $run_decision_meta );
			if ( '' === $run_type ) {
				$skip_reason  = isset( $run_decision_meta['skip_reason'] ) ? sanitize_key( (string) $run_decision_meta['skip_reason'] ) : '';
				$skip_context = isset( $run_decision_meta['skip_context'] ) && is_array( $run_decision_meta['skip_context'] ) ? $run_decision_meta['skip_context'] : array();
				$next_guardrail_run_at = 0;
				if ( 'below_interval' === $skip_reason && ! empty( $skip_context['next_incremental_at'] ) ) {
					$next_guardrail_run_at = (int) $skip_context['next_incremental_at'];
				}
				if ( 'max_incrementals_reached' === $skip_reason && ! empty( $skip_context['next_baseline_at'] ) ) {
					$next_guardrail_run_at = (int) $skip_context['next_baseline_at'];
				}

				if ( $next_guardrail_run_at > time() ) {
					$store->set_next_run_at( $policy_id, $next_guardrail_run_at );
					$this->schedule_policy_event( $policy_id, $next_guardrail_run_at );
				} else {
					$this->sync_policy_schedule_for_policy( $policy );
				}

				if ( in_array( $skip_reason, array( 'below_interval', 'max_incrementals_reached' ), true ) ) {
					$this->log_policy_run_guardrail( $policy_id, $skip_reason, $skip_context );
				}
				return new WP_Error( 'asenha_policy_not_due', __( 'Policy is not due yet.', 'admin-site-enhancements' ) );
			}

			$prune_result = $this->maybe_prune_policy_backups_for_storage( $policy, $run_type );
			if ( is_wp_error( $prune_result ) ) {
				$this->maybe_send_policy_failure_notification_for_policy_error( $policy, $run_type, $prune_result, 'policy_preflight_failed' );
				if ( ! $force ) {
					$this->schedule_policy_retry_after_failure( $policy, $run_type, $prune_result );
				}
				return $prune_result;
			}

			$started = $this->dispatch_policy_backup_start_request( $policy, $run_type );
			if ( is_wp_error( $started ) ) {
				$recent_started = $this->get_recent_policy_backup_activity( $policy_id, 30 * MINUTE_IN_SECONDS, false );
				if ( is_array( $recent_started ) ) {
					$this->log_policy_run_guardrail(
						$policy_id,
						'retry_suppressed_actual_start',
						array(
							'backup_id'    => isset( $recent_started['backup_id'] ) ? (string) $recent_started['backup_id'] : '',
							'status'       => isset( $recent_started['status'] ) ? (string) $recent_started['status'] : '',
							'detected_at'  => isset( $recent_started['started_at'] ) ? (int) $recent_started['started_at'] : 0,
							'error_code'   => sanitize_key( (string) $started->get_error_code() ),
							'error_reason' => sanitize_text_field( (string) $started->get_error_message() ),
						)
					);
					$started = array(
						'backup_id' => isset( $recent_started['backup_id'] ) ? sanitize_text_field( (string) $recent_started['backup_id'] ) : '',
						'message'   => __( 'Policy backup start was detected despite an invalid internal response.', 'admin-site-enhancements' ),
					);
				} else {
					$suppress = $this->should_suppress_policy_start_failure( $policy, $run_type, $started, time() );
					if ( ! empty( $suppress['suppress'] ) ) {
						$archive = isset( $suppress['archive'] ) && is_array( $suppress['archive'] ) ? $suppress['archive'] : array();
						$this->log_policy_run_guardrail(
							$policy_id,
							'retry_suppressed_recent_success',
							array_merge(
								$archive,
								array(
									'error_code'   => sanitize_key( (string) $started->get_error_code() ),
									'error_reason' => sanitize_text_field( (string) $started->get_error_message() ),
									'reason'       => isset( $suppress['reason'] ) ? sanitize_key( (string) $suppress['reason'] ) : 'recent_success',
								)
							)
						);
						$this->finalize_policy_schedule_after_successful_backup( $policy_id );

						return array(
							'policy_id'   => $policy_id,
							'run_type'    => $run_type,
							'backup_id'   => isset( $archive['backup_id'] ) ? sanitize_text_field( (string) $archive['backup_id'] ) : '',
							'next_run_at' => isset( $policy['next_run_at'] ) ? (int) $policy['next_run_at'] : 0,
							'message'     => __( 'Policy run already satisfied by an existing successful backup archive.', 'admin-site-enhancements' ),
						);
					}
				}
			}
			if ( is_wp_error( $started ) ) {
				$this->maybe_send_policy_failure_notification_for_policy_error( $policy, $run_type, $started, 'policy_start_failed' );
				if ( ! $force ) {
					$this->schedule_policy_retry_after_failure( $policy, $run_type, $started );
				}
				return $started;
			}

			$run_at  = time();
			$updated = $store->set_last_run_meta( $policy_id, $run_type, $run_at );
			if ( is_wp_error( $updated ) ) {
				if ( ! $force ) {
					$this->schedule_policy_retry_after_failure( $policy, $run_type, $updated );
				}
				return $updated;
			}

			$updated = is_array( $updated ) ? $updated : $policy;
			$next_run_at = $this->compute_policy_next_run_timestamp( $updated, $run_at );
			$store->set_next_run_at( $policy_id, $next_run_at );
			$this->schedule_policy_event( $policy_id, $next_run_at );
			// Fallback retention schedule from run-start; completion scheduling will refresh this to a shorter delay.
			$this->schedule_policy_retention_enforcement( $policy_id, 2 * HOUR_IN_SECONDS );

			$keep_lock = true;
			$this->refresh_policy_run_lock( $policy_id );

			return array(
				'policy_id'   => $policy_id,
				'run_type'    => $run_type,
				'backup_id'   => isset( $started['backup_id'] ) ? (string) $started['backup_id'] : '',
				'next_run_at' => (int) $next_run_at,
				'message'     => __( 'Policy backup started.', 'admin-site-enhancements' ),
			);
		} finally {
			if ( ! $keep_lock ) {
				$this->release_policy_run_lock( $policy_id );
			}
		}
	}

	/**
	 * Get lock key for one policy run.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return string
	 */
	private function get_policy_run_lock_key( $policy_id ) {
		if ( function_exists( 'asenha_site_backup_policy_run_lock_key' ) ) {
			return asenha_site_backup_policy_run_lock_key( $policy_id );
		}

		$policy_id = sanitize_text_field( (string) $policy_id );
		return 'asenha_policy_run_lock_' . md5( $policy_id );
	}

	/**
	 * Acquire an atomic lock for one policy run.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id    Policy ID.
	 * @param int    $ttl_seconds  Lock TTL in seconds.
	 * @return bool
	 */
	private function acquire_policy_run_lock( $policy_id, $ttl_seconds = 7200 ) {
		if ( function_exists( 'asenha_site_backup_acquire_policy_run_lock' ) ) {
			return asenha_site_backup_acquire_policy_run_lock( $policy_id, $ttl_seconds );
		}

		$policy_id   = sanitize_text_field( (string) $policy_id );
		$ttl_seconds = max( 60, (int) $ttl_seconds );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$lock_key = $this->get_policy_run_lock_key( $policy_id );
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
	 * Whether a policy run lock is currently held.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return bool
	 */
	private function is_policy_run_locked( $policy_id ) {
		if ( function_exists( 'asenha_site_backup_is_policy_run_locked' ) ) {
			return asenha_site_backup_is_policy_run_locked( $policy_id );
		}

		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$existing     = get_option( $this->get_policy_run_lock_key( $policy_id ), array() );
		$existing_exp = ( is_array( $existing ) && isset( $existing['expires_at'] ) ) ? (int) $existing['expires_at'] : 0;
		return $existing_exp > time();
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
	private function refresh_policy_run_lock( $policy_id, $ttl_seconds = 7200 ) {
		if ( function_exists( 'asenha_site_backup_refresh_policy_run_lock' ) ) {
			asenha_site_backup_refresh_policy_run_lock( $policy_id, $ttl_seconds );
			return;
		}

		$policy_id   = sanitize_text_field( (string) $policy_id );
		$ttl_seconds = max( 60, (int) $ttl_seconds );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		$lock_key = $this->get_policy_run_lock_key( $policy_id );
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
	private function release_policy_run_lock( $policy_id ) {
		if ( function_exists( 'asenha_site_backup_release_policy_run_lock' ) ) {
			asenha_site_backup_release_policy_run_lock( $policy_id );
			return;
		}

		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		delete_option( $this->get_policy_run_lock_key( $policy_id ) );
	}

	/**
	 * Log policy run guardrail decisions with lightweight throttling.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $policy_id Policy ID.
	 * @param string              $reason    Guardrail reason.
	 * @param array<string,mixed> $context   Optional context payload.
	 * @return void
	 */
	private function log_policy_run_guardrail( $policy_id, $reason, $context = array() ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$reason    = sanitize_key( (string) $reason );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) || '' === $reason ) {
			return;
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$throttle_key = 'asenha_policy_guardrail_log_' . md5( $policy_id . '|' . $reason );
		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}
		set_transient( $throttle_key, 1, MINUTE_IN_SECONDS );

		$normalized_context = array();
		foreach ( (array) $context as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			if ( is_scalar( $value ) || null === $value ) {
				if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
					$normalized_context[ $key ] = $value;
				} else {
					$normalized_context[ $key ] = sanitize_text_field( (string) $value );
				}
			}
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			'info',
			$this->get_policy_guardrail_log_message( $reason ),
			array_merge(
				array(
					'policy_id' => $policy_id,
					'reason'    => $reason,
				),
				$normalized_context
			)
		);
	}

	/**
	 * Get a recent backup activity entry for one policy from state files.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id      Policy ID.
	 * @param int    $window_seconds Lookback window in seconds.
	 * @param bool   $active_only    Whether to return only starting/running states.
	 * @return array<string,mixed>|false
	 */
	private function get_recent_policy_backup_activity( $policy_id, $window_seconds = 300, $active_only = false ) {
		$policy_id      = sanitize_text_field( (string) $policy_id );
		$window_seconds = max( 60, (int) $window_seconds );
		$active_only    = (bool) $active_only;
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$backup_dir = $this->helper->get_backup_directory();
		if ( '' === $backup_dir || ! is_dir( $backup_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			return false;
		}

		$state_files = $this->get_backup_watchdog_state_files();
		if ( empty( $state_files ) ) {
			$state_files = glob( trailingslashit( $backup_dir ) . 'backup_state_*.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_glob
		}
		if ( ! is_array( $state_files ) || empty( $state_files ) ) {
			return false;
		}

		$cutoff         = time() - $window_seconds;
		$latest_activity = false;
		$latest_ref_at   = 0;
		$allowed_statuses = $active_only
			? array( 'starting', 'running' )
			: array( 'starting', 'running', 'completed' );

		foreach ( $state_files as $state_file ) {
			if ( ! is_string( $state_file ) || '' === $state_file || ! file_exists( $state_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				continue;
			}

			$content = file_get_contents( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $content || '' === $content ) {
				continue;
			}

			$state = json_decode( (string) $content, true );
			if ( ! is_array( $state ) ) {
				continue;
			}

			$state_policy_id = isset( $state['policy_id'] ) ? sanitize_text_field( (string) $state['policy_id'] ) : '';
			if ( '' === $state_policy_id || $state_policy_id !== $policy_id ) {
				continue;
			}

			$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
			if ( ! in_array( $status, $allowed_statuses, true ) ) {
				continue;
			}

			$started_at = isset( $state['started_at'] ) ? (int) $state['started_at'] : 0;
			$updated_at = isset( $state['updated_at'] ) ? (int) $state['updated_at'] : 0;
			$ref_at     = max( $started_at, $updated_at );
			if ( $ref_at <= 0 ) {
				$mtime = filemtime( $state_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filemtime
				$ref_at = ( false !== $mtime ) ? (int) $mtime : 0;
			}
			if ( $ref_at < $cutoff ) {
				continue;
			}

			$backup_id = isset( $state['id'] ) ? sanitize_text_field( (string) $state['id'] ) : '';
			if ( '' === $backup_id ) {
				$filename = basename( (string) $state_file );
				if ( preg_match( '/^backup_state_(.+)\.json$/', $filename, $matches ) ) {
					$backup_id = sanitize_text_field( (string) $matches[1] );
				}
			}

			if ( $ref_at >= $latest_ref_at ) {
				$latest_ref_at   = $ref_at;
				$latest_activity = array(
					'backup_id'  => $backup_id,
					'status'     => $status,
					'started_at' => $started_at,
					'updated_at' => $updated_at,
					'heartbeat_at' => isset( $state['heartbeat_at'] ) ? (int) $state['heartbeat_at'] : 0,
					'type'       => isset( $state['type'] ) ? sanitize_key( (string) $state['type'] ) : '',
					'current_step' => isset( $state['current_step'] ) ? sanitize_key( (string) $state['current_step'] ) : '',
					'ref_at'     => $ref_at,
				);
			}
		}

		return is_array( $latest_activity ) ? $latest_activity : false;
	}

	/**
	 * Schedule one delayed retry after policy run failure.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy   Policy payload.
	 * @param string              $run_type Requested run type.
	 * @param WP_Error            $error    Failure object.
	 * @return void
	 */
	private function schedule_policy_retry_after_failure( $policy, $run_type, $error ) {
		$policy   = is_array( $policy ) ? $policy : array();
		$run_type = sanitize_key( (string) $run_type );
		if ( ! ( $error instanceof WP_Error ) ) {
			return;
		}

		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		$failed_at = time();
		$suppress  = $this->should_suppress_policy_start_failure( $policy, $run_type, $error, $failed_at );
		if ( ! empty( $suppress['suppress'] ) ) {
			$archive = isset( $suppress['archive'] ) && is_array( $suppress['archive'] ) ? $suppress['archive'] : array();
			$this->log_policy_run_guardrail(
				$policy_id,
				'retry_suppressed_recent_success',
				array_merge(
					$archive,
					array(
						'error_code' => sanitize_key( (string) $error->get_error_code() ),
						'reason'     => isset( $suppress['reason'] ) ? sanitize_key( (string) $suppress['reason'] ) : 'recent_success',
					)
				)
			);
			return;
		}

		$recent_started = $this->get_recent_policy_backup_activity( $policy_id, 30 * MINUTE_IN_SECONDS, false );
		if ( is_array( $recent_started ) ) {
			$this->log_policy_run_guardrail(
				$policy_id,
				'retry_suppressed_actual_start',
				array(
					'backup_id'  => isset( $recent_started['backup_id'] ) ? (string) $recent_started['backup_id'] : '',
					'status'     => isset( $recent_started['status'] ) ? (string) $recent_started['status'] : '',
					'started_at' => isset( $recent_started['started_at'] ) ? (int) $recent_started['started_at'] : 0,
					'error_code' => sanitize_key( (string) $error->get_error_code() ),
				)
			);
			return;
		}

		$store = $this->get_policy_store();
		$fresh_policy = false;
		if ( false !== $store ) {
			$fresh_policy = $store->get_policy( $policy_id );
		}
		if ( false !== $store && ( false === $fresh_policy || ! is_array( $fresh_policy ) ) ) {
			$this->clear_policy_schedule( $policy_id );
			$this->clear_deleted_policy_runtime_state( $policy_id );
			return;
		}

		if ( is_array( $fresh_policy ) ) {
			$policy = $fresh_policy;
		}

		$now         = time();
		$next_run_at = isset( $policy['next_run_at'] ) ? max( 0, (int) $policy['next_run_at'] ) : 0;
		$last_run_at = isset( $policy['last_run_at'] ) ? max( 0, (int) $policy['last_run_at'] ) : 0;
		$computed_next = $this->compute_policy_next_run_timestamp(
			$policy,
			$last_run_at > 0 ? $last_run_at : $now
		);

		// Preserve a legitimate far-future schedule instead of clobbering it with a near-term retry.
		if ( $next_run_at > ( $now + HOUR_IN_SECONDS ) ) {
			$this->schedule_policy_event( $policy_id, $next_run_at );
			return;
		}
		if ( $computed_next > ( $now + HOUR_IN_SECONDS ) && $next_run_at <= ( $now + HOUR_IN_SECONDS ) ) {
			if ( false !== $store ) {
				$store->set_next_run_at( $policy_id, $computed_next );
			}
			$this->schedule_policy_event( $policy_id, $computed_next );
			return;
		}

		$retry_delay_seconds = (int) apply_filters( 'asenha_policy_run_retry_delay_seconds', 5 * MINUTE_IN_SECONDS, $policy, $error );
		$retry_delay_seconds = max( 2 * MINUTE_IN_SECONDS, $retry_delay_seconds );
		$retry_at            = $now + $retry_delay_seconds;

		if ( false !== $store ) {
			$store->set_next_run_at( $policy_id, $retry_at );
		}
		$this->schedule_policy_event( $policy_id, $retry_at );
		$error->add_data(
			array(
				'retry_at' => $retry_at,
			),
			$error->get_error_code()
		);
	}

	/**
	 * Reconcile scheduled events for all policies.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function reconcile_policy_schedules() {
		$store = $this->get_policy_store();
		if ( false === $store ) {
			return;
		}

		$policies = $store->get_policies();
		$this->cleanup_orphaned_policy_schedules( $policies );
		foreach ( (array) $policies as $policy ) {
			if ( ! is_array( $policy ) || empty( $policy['id'] ) ) {
				continue;
			}
			$policy_id = sanitize_text_field( (string) $policy['id'] );
			if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
				continue;
			}

			if ( empty( $policy['enabled'] ) ) {
				$this->clear_policy_schedule( $policy_id );
				continue;
			}

			$this->sync_policy_schedule_for_policy( $policy );
		}
	}

	/**
	 * Parse policy payload from AJAX request.
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,mixed>
	 */
	private function get_policy_payload_from_request() {
		if ( ! isset( $_POST['policy'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = wp_unslash( $_POST['policy'] );
		if ( is_array( $raw ) ) {
			return $raw;
		}

		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Validate policy payload before save.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $payload  Raw payload.
	 * @param array<string,mixed> $existing Existing policy.
	 * @return true|WP_Error
	 */
	private function validate_policy_payload_for_save( $payload, $existing = array() ) {
		$payload  = is_array( $payload ) ? $payload : array();
		$existing = is_array( $existing ) ? $existing : array();

		$title = isset( $payload['title'] ) ? sanitize_text_field( (string) $payload['title'] ) : '';
		if ( '' === $title && empty( $existing ) ) {
			return new WP_Error( 'asenha_policy_title_required', __( 'Policy title is required.', 'admin-site-enhancements' ) );
		}

		$type = isset( $payload['type'] ) ? sanitize_key( (string) $payload['type'] ) : ( isset( $existing['type'] ) ? sanitize_key( (string) $existing['type'] ) : 'full' );
		if ( ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			return new WP_Error( 'asenha_policy_type_invalid', __( 'Invalid policy type.', 'admin-site-enhancements' ) );
		}

		$backup_method = isset( $payload['backup_method'] ) ? sanitize_key( (string) $payload['backup_method'] ) : ( isset( $existing['backup_method'] ) ? sanitize_key( (string) $existing['backup_method'] ) : 'baseline' );
		if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
			$backup_method = 'baseline';
		}
		if ( 'database' === $type && 'incremental' === $backup_method ) {
			return new WP_Error( 'asenha_policy_method_invalid', __( 'Database-only policies can only use complete backups.', 'admin-site-enhancements' ) );
		}

		$template_id = isset( $payload['template_id'] ) ? sanitize_text_field( (string) $payload['template_id'] ) : '';
		if ( '' !== $template_id ) {
			$templates = new ASENHA_Site_Backup_Templates();
			$template  = $templates->get_template( $template_id );
			if ( false === $template || ! is_array( $template ) ) {
				return new WP_Error( 'asenha_policy_template_invalid', __( 'Template not found.', 'admin-site-enhancements' ) );
			}
			$template_type = isset( $template['type'] ) ? sanitize_key( (string) $template['type'] ) : '';
			if ( '' !== $template_type && $template_type !== $type ) {
				return new WP_Error( 'asenha_policy_template_type_mismatch', __( 'Template type does not match policy type.', 'admin-site-enhancements' ) );
			}
		}

		$locations = isset( $payload['locations'] ) && is_array( $payload['locations'] ) ? $payload['locations'] : array();
		$local_enabled = ! empty( $locations['local_enabled'] );
		$remote_ids = array();
		if ( isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] ) ) {
			$remote_ids = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $locations['remote_location_ids'] ) ) ) );
		}
		if ( ! $local_enabled && empty( $remote_ids ) ) {
			return new WP_Error( 'asenha_policy_destinations_required', __( 'Select at least one destination.', 'admin-site-enhancements' ) );
		}

		if ( ! empty( $remote_ids ) ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
				return new WP_Error( 'asenha_policy_locations_unavailable', __( 'Remote locations are not available.', 'admin-site-enhancements' ) );
			}

			$locations_store = new ASENHA_Site_Backup_Locations();
			foreach ( $remote_ids as $location_id ) {
				$remote = $locations_store->get_remote_location( $location_id );
				if ( false === $remote || ! is_array( $remote ) || empty( $remote['enabled'] ) ) {
					return new WP_Error( 'asenha_policy_remote_invalid', __( 'One or more selected remote locations are not available.', 'admin-site-enhancements' ) );
				}
			}
		}

		$failure_notification_user_ids = isset( $payload['failure_notification_user_ids'] )
			? $payload['failure_notification_user_ids']
			: ( isset( $existing['failure_notification_user_ids'] ) ? $existing['failure_notification_user_ids'] : array() );
		$failure_notification_user_ids = $this->normalize_policy_failure_notification_user_ids( $failure_notification_user_ids );
		if ( ! empty( $failure_notification_user_ids ) ) {
			$notification_users = $this->get_policy_failure_notification_users_by_id( $failure_notification_user_ids );
			if ( count( $notification_users ) !== count( $failure_notification_user_ids ) ) {
				return new WP_Error( 'asenha_policy_failure_notification_users_invalid', __( 'One or more selected failure notification users are not valid administrators.', 'admin-site-enhancements' ) );
			}
		}

		$archive_encryption_enabled = ! empty( $payload['archive_encryption_enabled'] );
		if ( $archive_encryption_enabled ) {
			$new_passphrase = isset( $payload['archive_encryption_passphrase'] ) ? (string) $payload['archive_encryption_passphrase'] : '';
			$confirm        = isset( $payload['archive_encryption_passphrase_confirm'] ) ? (string) $payload['archive_encryption_passphrase_confirm'] : '';
			$has_existing_payload = ! empty( $existing['archive_encryption_passphrase_payload'] ) && is_array( $existing['archive_encryption_passphrase_payload'] );

			if ( '' === $new_passphrase && ! $has_existing_payload ) {
				return new WP_Error( 'asenha_policy_passphrase_required', __( 'Please enter an archive encryption passphrase.', 'admin-site-enhancements' ) );
			}
			if ( '' !== $confirm && '' !== $new_passphrase && $confirm !== $new_passphrase ) {
				return new WP_Error( 'asenha_policy_passphrase_mismatch', __( 'Archive passphrases do not match.', 'admin-site-enhancements' ) );
			}
		}

		return true;
	}

	/**
	 * Determine whether policy schedule-defining fields changed.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $existing Existing policy.
	 * @param array<string,mixed> $updated  Updated policy.
	 * @return bool
	 */
	private function did_policy_schedule_fields_change( $existing, $updated ) {
		$existing = is_array( $existing ) ? $existing : array();
		$updated  = is_array( $updated ) ? $updated : array();

		$existing_frequency = isset( $existing['frequency_key'] ) ? sanitize_key( (string) $existing['frequency_key'] ) : '';
		$updated_frequency  = isset( $updated['frequency_key'] ) ? sanitize_key( (string) $updated['frequency_key'] ) : '';
		if ( $existing_frequency !== $updated_frequency ) {
			return true;
		}

		$existing_schedule = isset( $existing['schedule_time'] ) && is_array( $existing['schedule_time'] ) ? $existing['schedule_time'] : array();
		$updated_schedule  = isset( $updated['schedule_time'] ) && is_array( $updated['schedule_time'] ) ? $updated['schedule_time'] : array();

		return wp_json_encode( $existing_schedule ) !== wp_json_encode( $updated_schedule );
	}

	/**
	 * Normalize policy failure-notification user IDs.
	 *
	 * @since 8.7.0
	 *
	 * @param mixed $user_ids Raw user IDs.
	 * @return array<int,int>
	 */
	private function normalize_policy_failure_notification_user_ids( $user_ids ) {
		$user_ids = is_array( $user_ids ) ? $user_ids : array();
		return array_values(
			array_unique(
				array_filter(
					array_map(
						'absint',
						$user_ids
					)
				)
			)
		);
	}

	/**
	 * Get policy failure-notification users indexed by user ID.
	 *
	 * Includes only users that can manage options.
	 *
	 * @since 8.7.0
	 *
	 * @param array<int,mixed> $user_ids User IDs.
	 * @return array<int,array<string,mixed>>
	 */
	private function get_policy_failure_notification_users_by_id( $user_ids ) {
		$user_ids = $this->normalize_policy_failure_notification_user_ids( $user_ids );
		if ( empty( $user_ids ) ) {
			return array();
		}

		$users = get_users(
			array(
				'include' => $user_ids,
				'fields'  => array( 'ID', 'display_name', 'user_email' ),
				'number'  => count( $user_ids ),
			)
		);
		if ( ! is_array( $users ) || empty( $users ) ) {
			return array();
		}

		$users_by_id = array();
		foreach ( $users as $user ) {
			$user_id      = 0;
			$display_name = '';
			$email        = '';

			if ( $user instanceof WP_User ) {
				$user_id      = (int) $user->ID;
				$display_name = sanitize_text_field( (string) $user->display_name );
				$email        = sanitize_email( (string) $user->user_email );
			} elseif ( is_object( $user ) ) {
				$user_id      = isset( $user->ID ) ? (int) $user->ID : 0;
				$display_name = isset( $user->display_name ) ? sanitize_text_field( (string) $user->display_name ) : '';
				$email        = isset( $user->user_email ) ? sanitize_email( (string) $user->user_email ) : '';
			} elseif ( is_array( $user ) ) {
				$user_id      = isset( $user['ID'] ) ? (int) $user['ID'] : 0;
				$display_name = isset( $user['display_name'] ) ? sanitize_text_field( (string) $user['display_name'] ) : '';
				$email        = isset( $user['user_email'] ) ? sanitize_email( (string) $user['user_email'] ) : '';
			}

			if ( $user_id <= 0 ) {
				continue;
			}

			$user_object = ( $user instanceof WP_User ) ? $user : get_userdata( $user_id );
			if ( ! ( $user_object instanceof WP_User ) || ! user_can( $user_object, 'manage_options' ) ) {
				continue;
			}

			if ( '' === $display_name ) {
				$display_name = sanitize_text_field( (string) $user_object->display_name );
			}
			if ( '' === $email ) {
				$email = sanitize_email( (string) $user_object->user_email );
			}
			if ( '' === $display_name ) {
				$display_name = '' !== $email ? $email : (string) $user_id;
			}

			$label = '' !== $email
				? sprintf(
					/* translators: %1$s: user display name, %2$s: user email address. */
					_x( '%1$s (%2$s)', 'user display name with email', 'admin-site-enhancements' ),
					$display_name,
					$email
				)
				: $display_name;

			$users_by_id[ $user_id ] = array(
				'id'           => $user_id,
				'display_name' => $display_name,
				'email'        => $email,
				'label'        => sanitize_text_field( $label ),
			);
		}

		return $users_by_id;
	}

	/**
	 * Handle policy backup failure event dispatched by backup runtime.
	 *
	 * @since 8.7.0
	 *
	 * @param string               $backup_id    Backup ID.
	 * @param array<string,mixed>  $backup_state Backup state.
	 * @param string               $context      Failure context.
	 * @return void
	 */
	public function handle_policy_backup_failure_notification( $backup_id, $backup_state = array(), $context = '' ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$policy_id    = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
		if ( '' !== $policy_id && wp_is_uuid( $policy_id ) ) {
			$this->release_policy_run_lock( $policy_id );
		}

		$this->maybe_send_policy_backup_failure_notification_email( $backup_id, $backup_state, $context );
	}

	/**
	 * Get policy failure-notification recipient emails.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy payload.
	 * @return array<int,string>
	 */
	private function get_policy_failure_notification_recipient_emails( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$user_ids = isset( $policy['failure_notification_user_ids'] ) ? $policy['failure_notification_user_ids'] : array();
		$user_ids = $this->normalize_policy_failure_notification_user_ids( $user_ids );
		if ( empty( $user_ids ) ) {
			return array();
		}

		$users_by_id = $this->get_policy_failure_notification_users_by_id( $user_ids );
		$emails      = array();
		foreach ( $user_ids as $user_id ) {
			if ( ! isset( $users_by_id[ $user_id ] ) || ! is_array( $users_by_id[ $user_id ] ) ) {
				continue;
			}

			$email = isset( $users_by_id[ $user_id ]['email'] ) ? sanitize_email( (string) $users_by_id[ $user_id ]['email'] ) : '';
			if ( '' !== $email ) {
				$emails[] = $email;
			}
		}

		return array_values( array_unique( $emails ) );
	}

	/**
	 * Format policy failure notification date/time using site settings.
	 *
	 * @since 8.7.0
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function format_policy_failure_notification_datetime( $timestamp ) {
		$timestamp = max( 0, (int) $timestamp );
		if ( $timestamp <= 0 ) {
			return __( 'Not available', 'admin-site-enhancements' );
		}

		$date_format = (string) get_option( 'date_format', 'Y-m-d' );
		$time_format = (string) get_option( 'time_format', 'H:i:s' );
		if ( '' === $date_format ) {
			$date_format = 'Y-m-d';
		}
		if ( '' === $time_format ) {
			$time_format = 'H:i:s';
		}

		return wp_date( $date_format . ' ' . $time_format, $timestamp, wp_timezone() );
	}

	/**
	 * Build backup destination summary for failure notification.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $backup_state Backup state.
	 * @return string
	 */
	private function build_policy_failure_notification_locations_summary( $backup_state ) {
		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		$locations    = isset( $backup_state['locations'] ) && is_array( $backup_state['locations'] ) ? $backup_state['locations'] : array();

		$labels = array();
		if ( ! empty( $locations['local_enabled'] ) ) {
			$labels[] = __( 'Local storage', 'admin-site-enhancements' );
		}

		$remote_ids = isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] )
			? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $locations['remote_location_ids'] ) ) ) )
			: array();

		if ( ! empty( $remote_ids ) && class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			$locations_store = new ASENHA_Site_Backup_Locations();
			foreach ( $remote_ids as $remote_id ) {
				$remote = $locations_store->get_remote_location( $remote_id );
				if ( false === $remote || ! is_array( $remote ) ) {
					$labels[] = $remote_id;
					continue;
				}

				$remote_type  = isset( $remote['type'] ) ? sanitize_key( (string) $remote['type'] ) : '';
				$remote_title = isset( $remote['title'] ) ? sanitize_text_field( (string) $remote['title'] ) : '';
				$remote_label = $this->helper->format_remote_location_label( $remote_type, $remote_title );
				$labels[]     = '' !== $remote_label ? $remote_label : $remote_id;
			}
		} elseif ( ! empty( $remote_ids ) ) {
			$labels = array_merge( $labels, $remote_ids );
		}

		if ( empty( $labels ) ) {
			return __( 'Not available', 'admin-site-enhancements' );
		}

		return implode( ', ', $labels );
	}

	/**
	 * Send a backup policy notification email and ensure it is logged in Email Delivery.
	 *
	 * @since 8.8.5
	 *
	 * @param array<int,string>|string $recipient_emails Recipient email address(es).
	 * @param string                   $subject          Email subject.
	 * @param string                   $message          Email message body.
	 * @return bool
	 */
	private function send_policy_notification_email( $recipient_emails, $subject, $message ) {
		$mail_args = array(
			'to'      => $recipient_emails,
			'subject' => $subject,
			'message' => $message,
		);

		$sent = wp_mail( $recipient_emails, $subject, $message );

		if ( function_exists( 'asenha_get_email_delivery__premium_only' ) ) {
			$email_delivery = asenha_get_email_delivery__premium_only();
			if ( $email_delivery instanceof \ASENHA\Classes\Email_Delivery ) {
				$error_message = '';
				if ( ! $sent ) {
					$error_message = __( 'Email could not be sent.', 'admin-site-enhancements' );
				}

				$email_delivery->ensure_email_delivery_logged_after_send__premium_only(
					$mail_args,
					(bool) $sent,
					$error_message,
					'site_backup_policy'
				);
			}
		}

		return (bool) $sent;
	}

	/**
	 * Send one policy backup failure email for a failed backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $backup_id    Backup ID.
	 * @param array<string,mixed> $backup_state Backup state.
	 * @param string              $context      Failure context.
	 * @return bool
	 */
	private function maybe_send_policy_backup_failure_notification_email( $backup_id, $backup_state = array(), $context = '' ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id || ! wp_is_uuid( $backup_id ) ) {
			return false;
		}

		$dedupe_key = 'asenha_policy_failure_email_sent_' . $backup_id;
		if ( false !== get_transient( $dedupe_key ) ) {
			return false;
		}

		$backup_state = is_array( $backup_state ) ? $backup_state : array();
		if ( empty( $backup_state ) ) {
			$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
			if ( false === $backup_state ) {
				$backup_state = $this->helper->find_backup_state_file( $backup_id );
			}
		}
		if ( ! is_array( $backup_state ) ) {
			return false;
		}

		$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
		if ( 'failed' !== $status ) {
			return false;
		}

		$policy_id = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return false;
		}

		$policy = $store->get_policy( $policy_id );
		if ( false === $policy || ! is_array( $policy ) ) {
			return false;
		}

		$recipient_emails = $this->get_policy_failure_notification_recipient_emails( $policy );
		if ( empty( $recipient_emails ) ) {
			return false;
		}

		$policy_title = isset( $policy['title'] ) ? sanitize_text_field( (string) $policy['title'] ) : __( 'Backup policy', 'admin-site-enhancements' );
		$backup_type  = isset( $backup_state['type'] ) ? sanitize_key( (string) $backup_state['type'] ) : 'full';
		$backup_method = isset( $backup_state['backup_method'] ) ? sanitize_key( (string) $backup_state['backup_method'] ) : 'baseline';
		$current_step = isset( $backup_state['current_step'] ) ? sanitize_key( (string) $backup_state['current_step'] ) : '';
		$error_message = isset( $backup_state['error'] ) ? sanitize_text_field( (string) $backup_state['error'] ) : '';
		if ( '' === $error_message ) {
			$error_message = isset( $backup_state['message'] ) ? sanitize_text_field( (string) $backup_state['message'] ) : '';
		}
		if ( '' === $error_message ) {
			$error_message = __( 'Unknown backup error.', 'admin-site-enhancements' );
		}

		$started_at = isset( $backup_state['started_at'] ) ? (int) $backup_state['started_at'] : 0;
		$failed_at  = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		if ( $failed_at <= 0 ) {
			$failed_at = time();
		}

		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = sprintf(
			/* translators: %s: policy title */
			__( 'Backup policy failed: %s', 'admin-site-enhancements' ),
			$policy_title
		);
		$lines = array(
			sprintf(
				/* translators: %s: site name */
				__( 'Site: %s', 'admin-site-enhancements' ),
				$site_name
			),
			sprintf(
				/* translators: %s: site URL */
				__( 'URL: %s', 'admin-site-enhancements' ),
				home_url()
			),
			'',
			sprintf(
				/* translators: %s: policy title */
				__( 'Policy: %s', 'admin-site-enhancements' ),
				$policy_title
			),
			sprintf(
				/* translators: %s: policy ID */
				__( 'Policy ID: %s', 'admin-site-enhancements' ),
				$policy_id
			),
			sprintf(
				/* translators: %s: backup ID */
				__( 'Backup ID: %s', 'admin-site-enhancements' ),
				$backup_id
			),
			sprintf(
				/* translators: %s: backup type */
				__( 'Backup type: %s', 'admin-site-enhancements' ),
				$backup_type
			),
			sprintf(
				/* translators: %s: backup method */
				__( 'Backup method: %s', 'admin-site-enhancements' ),
				$backup_method
			),
			sprintf(
				/* translators: %s: locations summary */
				__( 'Destinations: %s', 'admin-site-enhancements' ),
				$this->build_policy_failure_notification_locations_summary( $backup_state )
			),
			sprintf(
				/* translators: %s: current step */
				__( 'Failed step: %s', 'admin-site-enhancements' ),
				'' !== $current_step ? $current_step : __( 'Unknown', 'admin-site-enhancements' )
			),
			sprintf(
				/* translators: %s: error message */
				__( 'Failure reason: %s', 'admin-site-enhancements' ),
				$error_message
			),
			sprintf(
				/* translators: %s: started at datetime */
				__( 'Started at: %s', 'admin-site-enhancements' ),
				$this->format_policy_failure_notification_datetime( $started_at )
			),
			sprintf(
				/* translators: %s: when the failure occurred (localized datetime). */
				__( 'Failed at: %s', 'admin-site-enhancements' ),
				$this->format_policy_failure_notification_datetime( $failed_at )
			),
		);

		$context = sanitize_key( (string) $context );
		if ( '' !== $context ) {
			$lines[] = sprintf(
				/* translators: %s: failure context */
				__( 'Failure context: %s', 'admin-site-enhancements' ),
				$context
			);
		}

		$sent = $this->send_policy_notification_email( $recipient_emails, $subject, implode( "\n", $lines ) );
		set_transient( $dedupe_key, $sent ? 'sent' : 'attempted', 14 * DAY_IN_SECONDS );

		return (bool) $sent;
	}

	/**
	 * Send policy failure notification email when a run fails before backup starts.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy   Policy.
	 * @param string              $run_type Run type.
	 * @param WP_Error            $error    Failure object.
	 * @param string              $context  Failure context.
	 * @return bool
	 */
	private function maybe_send_policy_failure_notification_for_policy_error( $policy, $run_type, $error, $context = '' ) {
		$policy   = is_array( $policy ) ? $policy : array();
		$run_type = sanitize_key( (string) $run_type );
		$context  = sanitize_key( (string) $context );

		if ( ! ( $error instanceof WP_Error ) ) {
			return false;
		}

		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$fresh_policy = $this->get_stored_policy( $policy_id );
		if ( false === $fresh_policy ) {
			$this->clear_policy_schedule( $policy_id );
			$this->clear_deleted_policy_runtime_state( $policy_id );
			return false;
		}

		$policy = $fresh_policy;

		$recipient_emails = $this->get_policy_failure_notification_recipient_emails( $policy );
		if ( empty( $recipient_emails ) ) {
			return false;
		}

		$error_code    = sanitize_key( (string) $error->get_error_code() );
		$error_message = sanitize_text_field( (string) $error->get_error_message() );
		if ( '' === $error_message ) {
			$error_message = __( 'Unknown backup error.', 'admin-site-enhancements' );
		}

		if ( 'policy_start_failed' === $context ) {
			$suppress = $this->should_suppress_policy_start_failure( $policy, $run_type, $error, time() );
			if ( ! empty( $suppress['suppress'] ) ) {
				$archive = isset( $suppress['archive'] ) && is_array( $suppress['archive'] ) ? $suppress['archive'] : array();
				$this->log_policy_failure_notification_event(
					$policy_id,
					'suppressed_stale_success',
					array_merge(
						$archive,
						array(
							'error_code'    => $error_code,
							'error_message' => $error_message,
							'context'       => $context,
							'reason'        => isset( $suppress['reason'] ) ? sanitize_key( (string) $suppress['reason'] ) : 'recent_success',
						)
					)
				);
				return false;
			}
		}

		$policy_title = isset( $policy['title'] ) ? sanitize_text_field( (string) $policy['title'] ) : __( 'Backup policy', 'admin-site-enhancements' );

		$subject = sprintf(
			/* translators: %s: policy title */
			__( 'Backup policy run failed: %s', 'admin-site-enhancements' ),
			$policy_title
		);

		$lines = array(
			sprintf(
				/* translators: %s: site URL */
				__( 'Site URL: %s', 'admin-site-enhancements' ),
				home_url()
			),
			sprintf(
				/* translators: %s: policy title */
				__( 'Policy: %s', 'admin-site-enhancements' ),
				$policy_title
			),
			sprintf(
				/* translators: %s: policy ID */
				__( 'Policy ID: %s', 'admin-site-enhancements' ),
				$policy_id
			),
			sprintf(
				/* translators: %s: run type */
				__( 'Requested run type: %s', 'admin-site-enhancements' ),
				'' !== $run_type ? $run_type : 'baseline'
			),
			sprintf(
				/* translators: %s: error code */
				__( 'Error code: %s', 'admin-site-enhancements' ),
				'' !== $error_code ? $error_code : __( 'Unknown', 'admin-site-enhancements' )
			),
			sprintf(
				/* translators: %s: error message */
				__( 'Error message: %s', 'admin-site-enhancements' ),
				$error_message
			),
			sprintf(
				/* translators: %s: when the failure occurred (localized datetime). */
				__( 'Failed at: %s', 'admin-site-enhancements' ),
				$this->format_policy_failure_notification_datetime( time() )
			),
		);

		if ( '' !== $context ) {
			$lines[] = sprintf(
				/* translators: %s: failure context */
				__( 'Failure context: %s', 'admin-site-enhancements' ),
				$context
			);
		}

		$error_data = $error->get_error_data( $error->get_error_code() );
		if ( is_array( $error_data ) && isset( $error_data['retry_at'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: retry datetime */
				__( 'Next retry at: %s', 'admin-site-enhancements' ),
				$this->format_policy_failure_notification_datetime( (int) $error_data['retry_at'] )
			);
		}

		// Cooldown duplicate "policy start failed" emails (same policy + error signature).
		if ( 'policy_start_failed' === $context ) {
			$cooldown_seconds = (int) apply_filters( 'asenha_policy_start_failed_email_cooldown_seconds', HOUR_IN_SECONDS, $policy_id, $error_code, $error_message, $context );
			$cooldown_seconds = max( 300, $cooldown_seconds );
			$dedupe_key         = 'asenha_policy_start_fail_email_' . md5( $policy_id . '|' . $error_code . '|' . $error_message );
			if ( false !== get_transient( $dedupe_key ) ) {
				$this->log_policy_failure_notification_event(
					$policy_id,
					'suppressed_cooldown',
					array(
						'error_code'    => $error_code,
						'error_message' => $error_message,
						'context'       => $context,
					)
				);
				return false;
			}

			$sent = $this->send_policy_notification_email( $recipient_emails, $subject, implode( "\n", $lines ) );
			if ( $sent ) {
				set_transient( $dedupe_key, 1, $cooldown_seconds );
				$this->log_policy_failure_notification_event(
					$policy_id,
					'sent',
					array(
						'error_code'    => $error_code,
						'error_message' => $error_message,
						'context'       => $context,
						'subject'       => $subject,
					)
				);
			}
			return $sent;
		}

		$sent = $this->send_policy_notification_email( $recipient_emails, $subject, implode( "\n", $lines ) );
		if ( $sent && 'policy_start_failed' === $context ) {
			$this->log_policy_failure_notification_event(
				$policy_id,
				'sent',
				array(
					'error_code'    => $error_code,
					'error_message' => $error_message,
					'context'       => $context,
					'subject'       => $subject,
				)
			);
		}
		return $sent;
	}

	/**
	 * Calculate current stored backup size for a policy.
	 *
	 * Includes complete and incremental backups belonging to the policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<string,mixed>
	 */
	private function get_policy_current_storage_usage( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		$current_total_bytes = 0;

		if ( '' !== $policy_id && class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index   = new ASENHA_Site_Backup_Archives_Index();
			$backups = $index->get_backups();

			foreach ( (array) $backups as $filename => $meta ) {
				if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
					continue;
				}

				$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
				if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
					continue;
				}

				$size = isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0;
				if ( $size <= 0 ) {
					continue;
				}

				$current_total_bytes += $size;
			}
		}

		return array(
			'current_total_bytes' => (int) max( 0, $current_total_bytes ),
			'current_total_human' => $this->helper->format_bytes( max( 0, $current_total_bytes ) ),
		);
	}

	/**
	 * Get normalized schedule characteristics for a policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed>                 $policy Policy.
	 * @param ASENHA_Site_Backup_Policies|false|null $store  Policy store.
	 * @return array<string,int|string|bool>
	 */
	private function get_policy_schedule_characteristics( $policy, $store = false ) {
		$policy = is_array( $policy ) ? $policy : array();

		if ( false === $store || null === $store ) {
			$store = $this->get_policy_store();
		}

		if ( false === $store ) {
			return array(
				'available'                    => false,
				'policy_method'                => 'baseline',
				'complete_interval_seconds'    => 0,
				'incremental_interval_seconds' => 0,
				'incrementals_per_complete'    => 0,
			);
		}

		$policy_method = $this->get_policy_effective_backup_method( $policy );
		if ( 'incremental' === $policy_method ) {
			$defs = $store->get_incremental_frequency_definitions();
			$key  = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : 'baseline_weekly_inc_daily';
			$def  = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : $defs['baseline_weekly_inc_daily'];

			$baseline_seconds    = isset( $def['baseline_seconds'] ) ? max( HOUR_IN_SECONDS, (int) $def['baseline_seconds'] ) : WEEK_IN_SECONDS;
			$incremental_seconds = isset( $def['incremental_seconds'] ) ? max( 10 * MINUTE_IN_SECONDS, (int) $def['incremental_seconds'] ) : DAY_IN_SECONDS;
			$incrementals_per_complete = isset( $def['max_incrementals'] )
				? max( 0, (int) $def['max_incrementals'] )
				: max( 1, (int) ceil( $baseline_seconds / $incremental_seconds ) );

			return array(
				'available'                    => true,
				'policy_method'                => 'incremental',
				'complete_interval_seconds'    => $baseline_seconds,
				'incremental_interval_seconds' => $incremental_seconds,
				'incrementals_per_complete'    => $incrementals_per_complete,
			);
		}

		$defs = $store->get_complete_frequency_definitions();
		$key  = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : 'weekly';
		$def  = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : $defs['weekly'];
		$seconds = isset( $def['seconds'] ) ? max( HOUR_IN_SECONDS, (int) $def['seconds'] ) : WEEK_IN_SECONDS;

		return array(
			'available'                    => true,
			'policy_method'                => 'baseline',
			'complete_interval_seconds'    => $seconds,
			'incremental_interval_seconds' => 0,
			'incrementals_per_complete'    => 0,
		);
	}

	/**
	 * Get normalized retention math for a policy.
	 *
	 * Period retention is converted into a capped retained-chain count so the
	 * newest retained chain is included within the configured period budget.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed>                 $policy Policy.
	 * @param ASENHA_Site_Backup_Policies|false|null $store  Policy store.
	 * @return array<string,int|string|bool>
	 */
	private function get_policy_retention_profile( $policy, $store = false ) {
		$policy = is_array( $policy ) ? $policy : array();

		if ( false === $store || null === $store ) {
			$store = $this->get_policy_store();
		}

		if ( false === $store ) {
			return array(
				'available'                    => false,
				'mode'                         => 'period',
				'period_key'                   => '3_months',
				'period_seconds'               => 0,
				'complete_count'               => 0,
				'keep_all'                     => false,
				'is_unbounded'                 => false,
				'retained_chain_count'         => 0,
				'policy_method'                => 'baseline',
				'complete_interval_seconds'    => 0,
				'incremental_interval_seconds' => 0,
				'incrementals_per_complete'    => 0,
			);
		}

		$schedule = $this->get_policy_schedule_characteristics( $policy, $store );
		if ( empty( $schedule['available'] ) ) {
			return array(
				'available'                    => false,
				'mode'                         => 'period',
				'period_key'                   => '3_months',
				'period_seconds'               => 0,
				'complete_count'               => 0,
				'keep_all'                     => false,
				'is_unbounded'                 => false,
				'retained_chain_count'         => 0,
				'policy_method'                => 'baseline',
				'complete_interval_seconds'    => 0,
				'incremental_interval_seconds' => 0,
				'incrementals_per_complete'    => 0,
			);
		}

		$retention = isset( $policy['retention'] ) && is_array( $policy['retention'] ) ? $policy['retention'] : array();
		$mode = isset( $retention['mode'] ) ? sanitize_key( (string) $retention['mode'] ) : 'period';
		$period_key = isset( $retention['period_key'] ) ? sanitize_key( (string) $retention['period_key'] ) : '3_months';
		$complete_count = isset( $retention['complete_count'] ) ? max( 1, (int) $retention['complete_count'] ) : 10;
		$keep_all = ! empty( $retention['keep_all'] );
		$period_defs = $store->get_retention_period_definitions();
		$period_seconds = isset( $period_defs[ $period_key ] ) ? (int) $period_defs[ $period_key ] : ( 3 * MONTH_IN_SECONDS );
		$retained_chain_count = 0;
		$is_unbounded = false;

		if ( 'count' === $mode ) {
			if ( $keep_all ) {
				$is_unbounded = true;
			} else {
				$retained_chain_count = $complete_count;
			}
		} else {
			if ( $period_seconds <= 0 ) {
				$is_unbounded = true;
			} else {
				$complete_interval_seconds = isset( $schedule['complete_interval_seconds'] ) ? max( HOUR_IN_SECONDS, (int) $schedule['complete_interval_seconds'] ) : DAY_IN_SECONDS;
				$retained_chain_count      = max( 1, (int) ceil( $period_seconds / $complete_interval_seconds ) );
			}
		}

		return array(
			'available'                    => true,
			'mode'                         => $mode,
			'period_key'                   => $period_key,
			'period_seconds'               => max( 0, $period_seconds ),
			'complete_count'               => $complete_count,
			'keep_all'                     => (bool) $keep_all,
			'is_unbounded'                 => (bool) $is_unbounded,
			'retained_chain_count'         => (int) max( 0, $retained_chain_count ),
			'policy_method'                => isset( $schedule['policy_method'] ) ? (string) $schedule['policy_method'] : 'baseline',
			'complete_interval_seconds'    => isset( $schedule['complete_interval_seconds'] ) ? (int) $schedule['complete_interval_seconds'] : 0,
			'incremental_interval_seconds' => isset( $schedule['incremental_interval_seconds'] ) ? (int) $schedule['incremental_interval_seconds'] : 0,
			'incrementals_per_complete'    => isset( $schedule['incrementals_per_complete'] ) ? (int) $schedule['incrementals_per_complete'] : 0,
		);
	}

	/**
	 * Get total size of a policy chain from index metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $chain Chain metadata.
	 * @return int
	 */
	private function get_policy_chain_total_bytes( $chain ) {
		$chain = is_array( $chain ) ? $chain : array();
		$total = 0;
		$entries = isset( $chain['entries'] ) && is_array( $chain['entries'] ) ? $chain['entries'] : array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$size = isset( $entry['size'] ) ? max( 0, (int) $entry['size'] ) : 0;
			if ( $size <= 0 ) {
				continue;
			}

			$total += $size;
		}

		return (int) max( 0, $total );
	}

	/**
	 * Estimate policy storage requirement.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<string,mixed>
	 */
	private function estimate_policy_storage_requirement( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$policy_type = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		$policy_method = $this->get_policy_effective_backup_method( $policy );
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';

		$baseline_sample = 0;
		$incremental_sample = 0;
		$baseline_peak_sample = 0;
		$incremental_peak_sample = 0;
		$latest_baseline_at = 0;
		$latest_incremental_at = 0;
		$candidates_found = 0;
		$chain_scan_entries = array();

		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			$backups = $index->get_backups();

			$matched_entries = array();
			$fallback_entries = array();

			foreach ( (array) $backups as $filename => $meta ) {
				if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
					continue;
				}

				$type_meta = $this->helper->get_backup_type_from_filename( $filename );
				$type_code = is_array( $type_meta ) && isset( $type_meta['type'] ) ? sanitize_key( (string) $type_meta['type'] ) : '';
				if ( '' === $type_code || $type_code !== $policy_type ) {
					continue;
				}

				$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
				if ( '' !== $policy_id && '' !== $entry_policy_id && $entry_policy_id === $policy_id ) {
					$matched_entries[] = array( 'filename' => $filename, 'meta' => $meta, 'type_meta' => $type_meta );
				} else {
					$fallback_entries[] = array( 'filename' => $filename, 'meta' => $meta, 'type_meta' => $type_meta );
				}
			}

			$scan_entries = ! empty( $matched_entries ) ? $matched_entries : $fallback_entries;
			foreach ( $scan_entries as $entry ) {
				$meta = isset( $entry['meta'] ) && is_array( $entry['meta'] ) ? $entry['meta'] : array();
				$type_meta = isset( $entry['type_meta'] ) && is_array( $entry['type_meta'] ) ? $entry['type_meta'] : array();
				$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
				$size = isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0;
				if ( $size <= 0 ) {
					continue;
				}
				$candidates_found++;

				$backup_method = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
				$is_incremental = ! empty( $type_meta['is_incremental'] );
				if ( '' === $backup_method ) {
					$backup_method = $is_incremental ? 'incremental' : 'baseline';
				}

				$chain_scan_entries[] = array(
					'filename'      => isset( $entry['filename'] ) ? (string) $entry['filename'] : '',
					'chain_id'      => isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '',
					'base_filename' => isset( $meta['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '',
					'backup_method' => $backup_method,
					'created_at'    => $created_at,
					'size'          => $size,
				);

				if ( 'incremental' === $backup_method ) {
					if ( $size > $incremental_peak_sample ) {
						$incremental_peak_sample = $size;
					}
					if ( $created_at >= $latest_incremental_at ) {
						$latest_incremental_at = $created_at;
						$incremental_sample = $size;
					}
				} else {
					if ( $size > $baseline_peak_sample ) {
						$baseline_peak_sample = $size;
					}
					if ( $created_at >= $latest_baseline_at ) {
						$latest_baseline_at = $created_at;
						$baseline_sample = $size;
					}
				}
			}
		}

		$baseline_sample = max( $baseline_sample, $baseline_peak_sample );
		$incremental_sample = max( $incremental_sample, $incremental_peak_sample );

		if ( $baseline_sample <= 0 ) {
			return array(
				'available' => false,
				'reason'    => 'not_enough_data',
			);
		}

		$is_unbounded = false;
		$estimated_total_bytes = 0;
		$estimated_complete_count = 0;
		$estimated_incremental_count = 0;

		$retention = isset( $policy['retention'] ) && is_array( $policy['retention'] ) ? $policy['retention'] : array();
		$retention_mode = isset( $retention['mode'] ) ? sanitize_key( (string) $retention['mode'] ) : 'period';
		$retention_count = isset( $retention['complete_count'] ) ? max( 1, (int) $retention['complete_count'] ) : 10;

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return array(
				'available' => false,
				'reason'    => 'policy_store_unavailable',
			);
		}

		$retention_profile = $this->get_policy_retention_profile( $policy, $store );
		if ( empty( $retention_profile['available'] ) ) {
			return array(
				'available' => false,
				'reason'    => 'retention_profile_unavailable',
			);
		}

		if ( 'incremental' === $policy_method ) {
			if ( $incremental_sample <= 0 ) {
				$incremental_sample = (int) max( 1, round( $baseline_sample * 0.25 ) );
			}

			$incrementals_per_complete = isset( $retention_profile['incrementals_per_complete'] ) ? max( 0, (int) $retention_profile['incrementals_per_complete'] ) : 0;

			if ( 'count' === $retention_mode ) {
				if ( ! empty( $retention_profile['is_unbounded'] ) ) {
					$is_unbounded = true;
				} else {
					$estimated_complete_count = isset( $retention_profile['retained_chain_count'] ) ? max( 1, (int) $retention_profile['retained_chain_count'] ) : $retention_count;
					$estimated_incremental_count = $incrementals_per_complete * $estimated_complete_count;
				}
			} else {
				if ( ! empty( $retention_profile['is_unbounded'] ) ) {
					$is_unbounded = true;
				} else {
					$estimated_complete_count = isset( $retention_profile['retained_chain_count'] ) ? max( 1, (int) $retention_profile['retained_chain_count'] ) : 1;
					$estimated_incremental_count = $incrementals_per_complete * $estimated_complete_count;
				}
			}

			if ( ! $is_unbounded ) {
				$estimated_total_bytes = ( $estimated_complete_count * $baseline_sample ) + ( $estimated_incremental_count * $incremental_sample );
			}
		} else {
			if ( 'count' === $retention_mode ) {
				if ( ! empty( $retention_profile['is_unbounded'] ) ) {
					$is_unbounded = true;
				} else {
					$estimated_complete_count = isset( $retention_profile['retained_chain_count'] ) ? max( 1, (int) $retention_profile['retained_chain_count'] ) : $retention_count;
				}
			} else {
				if ( ! empty( $retention_profile['is_unbounded'] ) ) {
					$is_unbounded = true;
				} else {
					$estimated_complete_count = isset( $retention_profile['retained_chain_count'] ) ? max( 1, (int) $retention_profile['retained_chain_count'] ) : 1;
				}
			}

			if ( ! $is_unbounded ) {
				$estimated_total_bytes = $estimated_complete_count * $baseline_sample;
			}
		}

		if ( ! $is_unbounded && $estimated_complete_count > 0 && ! empty( $chain_scan_entries ) ) {
			$actual_chains = $this->get_policy_chain_map( $chain_scan_entries );
			if ( count( $actual_chains ) >= $estimated_complete_count ) {
				$actual_retained_bytes = 0;
				for ( $i = 0; $i < $estimated_complete_count; $i++ ) {
					if ( ! isset( $actual_chains[ $i ] ) || ! is_array( $actual_chains[ $i ] ) ) {
						continue;
					}

					$actual_retained_bytes += $this->get_policy_chain_total_bytes( $actual_chains[ $i ] );
				}

				if ( $actual_retained_bytes > $estimated_total_bytes ) {
					$estimated_total_bytes = $actual_retained_bytes;
				}
			}
		}

		$available_bytes = 0;
		if ( class_exists( 'ASENHA_Site_Backup_Storage_Local' ) ) {
			$storage_local = new ASENHA_Site_Backup_Storage_Local();
			$usage = $storage_local->get_usage();
			if ( is_array( $usage ) && isset( $usage['available'] ) ) {
				$available_bytes = max( 0, (int) $usage['available'] );
			}
		}

		$fits_local = null;
		if ( ! $is_unbounded && $available_bytes > 0 ) {
			$fits_local = ( $estimated_total_bytes <= $available_bytes );
		}

		return array(
			'available'                   => true,
			'is_unbounded'                => (bool) $is_unbounded,
			'estimated_total_bytes'       => (int) max( 0, $estimated_total_bytes ),
			'estimated_total_human'       => $is_unbounded ? '' : $this->helper->format_bytes( max( 0, $estimated_total_bytes ) ),
			'estimated_complete_count'    => (int) max( 0, $estimated_complete_count ),
			'estimated_incremental_count' => (int) max( 0, $estimated_incremental_count ),
			'baseline_sample_bytes'       => (int) max( 0, $baseline_sample ),
			'baseline_sample_human'       => $this->helper->format_bytes( max( 0, $baseline_sample ) ),
			'incremental_sample_bytes'    => (int) max( 0, $incremental_sample ),
			'incremental_sample_human'    => $incremental_sample > 0 ? $this->helper->format_bytes( max( 0, $incremental_sample ) ) : '',
			'local_available_bytes'       => (int) $available_bytes,
			'local_available_human'       => $this->helper->format_bytes( (int) $available_bytes ),
			'fits_local'                  => $fits_local,
			'candidates_found'            => (int) $candidates_found,
		);
	}

	/**
	 * Get effective policy backup method based on method + type constraints.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return string
	 */
	private function get_policy_effective_backup_method( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$method = isset( $policy['backup_method'] ) ? sanitize_key( (string) $policy['backup_method'] ) : 'baseline';
		if ( ! in_array( $method, array( 'baseline', 'incremental' ), true ) ) {
			$method = 'baseline';
		}

		$type = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		if ( 'database' === $type ) {
			$method = 'baseline';
		}

		return $method;
	}

	/**
	 * Infer method for the last completed policy run.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return string
	 */
	private function infer_policy_last_run_method( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$last_run_at = isset( $policy['last_run_at'] ) ? max( 0, (int) $policy['last_run_at'] ) : 0;
		if ( $last_run_at <= 0 ) {
			return '';
		}

		$last_run_type = isset( $policy['last_run_type'] ) ? sanitize_key( (string) $policy['last_run_type'] ) : '';
		if ( in_array( $last_run_type, array( 'baseline', 'incremental' ), true ) ) {
			return $last_run_type;
		}

		$effective_method = $this->get_policy_effective_backup_method( $policy );
		if ( 'incremental' !== $effective_method ) {
			return 'baseline';
		}

		$last_baseline_at = isset( $policy['last_baseline_at'] ) ? max( 0, (int) $policy['last_baseline_at'] ) : 0;
		$last_incremental_at = isset( $policy['last_incremental_at'] ) ? max( 0, (int) $policy['last_incremental_at'] ) : 0;
		if ( $last_incremental_at > 0 && abs( $last_run_at - $last_incremental_at ) <= 60 && $last_incremental_at >= $last_baseline_at ) {
			return 'incremental';
		}

		return 'baseline';
	}

	/**
	 * Determine the run method for a scheduled run timestamp.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy        Policy.
	 * @param int                 $run_timestamp Run timestamp.
	 * @return string
	 */
	private function determine_policy_method_for_timestamp( $policy, $run_timestamp = 0 ) {
		$policy = is_array( $policy ) ? $policy : array();
		$run_timestamp = max( 0, (int) $run_timestamp );
		$method = $this->get_policy_effective_backup_method( $policy );
		if ( 'incremental' !== $method ) {
			return 'baseline';
		}

		$schedule_state = $this->get_policy_incremental_schedule_state( $policy );
		$last_baseline_at = isset( $schedule_state['last_baseline_at'] ) ? (int) $schedule_state['last_baseline_at'] : 0;
		$next_baseline_at = isset( $schedule_state['next_baseline_at'] ) ? (int) $schedule_state['next_baseline_at'] : 0;
		$next_incremental_at = isset( $schedule_state['next_incremental_at'] ) ? (int) $schedule_state['next_incremental_at'] : 0;
		$next_run_method = isset( $schedule_state['next_run_method'] ) ? sanitize_key( (string) $schedule_state['next_run_method'] ) : 'baseline';
		$max_reached = ! empty( $schedule_state['max_reached'] );

		if ( $last_baseline_at <= 0 ) {
			return 'baseline';
		}

		if ( $run_timestamp > 0 ) {
			if ( $next_baseline_at > 0 && abs( $run_timestamp - $next_baseline_at ) <= 60 ) {
				return 'baseline';
			}
			if ( $max_reached && $next_baseline_at > 0 ) {
				return 'baseline';
			}
			if ( $next_incremental_at > 0 && abs( $run_timestamp - $next_incremental_at ) <= 60 ) {
				return 'incremental';
			}
		}

		return in_array( $next_run_method, array( 'baseline', 'incremental' ), true ) ? $next_run_method : 'baseline';
	}

	/**
	 * Resolve incremental schedule state for one policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<string,int|string|bool>
	 */
	private function get_policy_incremental_schedule_state( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$state  = array(
			'baseline_seconds'                 => WEEK_IN_SECONDS,
			'incremental_seconds'              => DAY_IN_SECONDS,
			'max_incrementals'                 => 0,
			'last_baseline_at'                 => 0,
			'last_incremental_at'              => 0,
			'incremental_count_since_baseline' => 0,
			'next_baseline_at'                 => 0,
			'next_incremental_at'              => 0,
			'next_run_at'                      => 0,
			'next_run_method'                  => 'baseline',
			'incremental_anchor'               => 0,
			'elapsed_since_anchor'             => 0,
			'baseline_due'                     => false,
			'incremental_due'                  => false,
			'max_reached'                      => false,
		);

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return $state;
		}

		$defs = $store->get_incremental_frequency_definitions();
		$key  = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : 'baseline_weekly_inc_daily';
		$def  = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : $defs['baseline_weekly_inc_daily'];

		$baseline_seconds    = isset( $def['baseline_seconds'] ) ? max( HOUR_IN_SECONDS, (int) $def['baseline_seconds'] ) : WEEK_IN_SECONDS;
		$incremental_seconds = isset( $def['incremental_seconds'] ) ? max( 10 * MINUTE_IN_SECONDS, (int) $def['incremental_seconds'] ) : DAY_IN_SECONDS;
		$max_incrementals    = $this->get_incremental_frequency_max_runs( $baseline_seconds, $incremental_seconds, $def );

		$policy_last_baseline_at    = isset( $policy['last_baseline_at'] ) ? max( 0, (int) $policy['last_baseline_at'] ) : 0;
		$policy_last_incremental_at = isset( $policy['last_incremental_at'] ) ? max( 0, (int) $policy['last_incremental_at'] ) : 0;
		$policy_last_run_type       = isset( $policy['last_run_type'] ) ? sanitize_key( (string) $policy['last_run_type'] ) : '';

		$success_stats = $this->get_policy_incremental_success_stats( $policy );
		$last_baseline_success_at = isset( $success_stats['last_baseline_success_at'] ) ? max( 0, (int) $success_stats['last_baseline_success_at'] ) : 0;
		$last_incremental_success_at = isset( $success_stats['last_incremental_success_at'] ) ? max( 0, (int) $success_stats['last_incremental_success_at'] ) : 0;
		$incremental_count_since_baseline = isset( $success_stats['incremental_count_since_baseline'] ) ? max( 0, (int) $success_stats['incremental_count_since_baseline'] ) : 0;

		$last_baseline_at    = max( $policy_last_baseline_at, $last_baseline_success_at );
		$last_incremental_at = max( $policy_last_incremental_at, $last_incremental_success_at );
		$effective_last_incremental_at = ( $last_incremental_at >= $last_baseline_at ) ? $last_incremental_at : 0;

		if ( isset( $policy['__asenha_incremental_count_since_baseline'] ) ) {
			$incremental_count_since_baseline = max( 0, (int) $policy['__asenha_incremental_count_since_baseline'] );
		} else {
			// Include the most recent started run so next-run scheduling does not wait for the archives index to catch up.
			if ( 'baseline' === $policy_last_run_type && $policy_last_baseline_at > $last_baseline_success_at ) {
				$incremental_count_since_baseline = 0;
			} elseif ( 'incremental' === $policy_last_run_type && $policy_last_incremental_at > $last_incremental_success_at && $policy_last_incremental_at >= $last_baseline_at ) {
				$incremental_count_since_baseline++;
			}
		}

		$state['baseline_seconds']                 = $baseline_seconds;
		$state['incremental_seconds']              = $incremental_seconds;
		$state['max_incrementals']                 = $max_incrementals;
		$state['last_baseline_at']                 = $last_baseline_at;
		$state['last_incremental_at']              = $effective_last_incremental_at;
		$state['incremental_count_since_baseline'] = $incremental_count_since_baseline;

		if ( $last_baseline_at <= 0 ) {
			return $state;
		}

		$next_baseline_at = $this->compute_policy_next_baseline_timestamp( $policy, $last_baseline_at, $baseline_seconds );
		// A fresh baseline starts a new chain even if older incremental metadata still exists.
		$incremental_anchor = ( $effective_last_incremental_at > 0 ) ? $effective_last_incremental_at : $last_baseline_at;
		$next_incremental_at = $incremental_anchor + $incremental_seconds;
		$max_reached = ( $max_incrementals > 0 && $incremental_count_since_baseline >= $max_incrementals );
		$now = time();

		$state['next_baseline_at']     = $next_baseline_at;
		$state['next_incremental_at']  = $next_incremental_at;
		$state['incremental_anchor']   = $incremental_anchor;
		$state['elapsed_since_anchor'] = max( 0, $now - $incremental_anchor );
		$state['baseline_due']         = ( $next_baseline_at > 0 && $now >= $next_baseline_at );
		$state['incremental_due']      = ( $next_incremental_at > 0 && $now >= $next_incremental_at );
		$state['max_reached']          = $max_reached;

		if ( $max_reached && $next_baseline_at > 0 ) {
			$state['next_run_at']     = $next_baseline_at;
			$state['next_run_method'] = 'baseline';
			return $state;
		}

		if ( $next_baseline_at > 0 && ( $next_incremental_at <= 0 || $next_baseline_at <= $next_incremental_at ) ) {
			$state['next_run_at']     = $next_baseline_at;
			$state['next_run_method'] = 'baseline';
			return $state;
		}

		$state['next_run_at']     = $next_incremental_at;
		$state['next_run_method'] = 'incremental';
		return $state;
	}

	/**
	 * Simulate policy state after a run for preview projections.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy        Policy.
	 * @param string              $run_method    Run method.
	 * @param int                 $run_timestamp Run timestamp.
	 * @return array<string,mixed>
	 */
	private function simulate_policy_state_after_run( $policy, $run_method, $run_timestamp ) {
		$policy = is_array( $policy ) ? $policy : array();
		$run_method = sanitize_key( (string) $run_method );
		if ( ! in_array( $run_method, array( 'baseline', 'incremental' ), true ) ) {
			$run_method = 'baseline';
		}

		$run_timestamp = max( 0, (int) $run_timestamp );
		if ( $run_timestamp <= 0 ) {
			return $policy;
		}

		$policy['last_run_at'] = $run_timestamp;
		$policy['next_run_at'] = 0;
		$policy['last_run_type'] = $run_method;
		if ( 'baseline' === $run_method ) {
			$policy['last_baseline_at'] = $run_timestamp;
			$policy['__asenha_incremental_count_since_baseline'] = 0;
		}
		if ( 'incremental' === $run_method ) {
			$policy['last_incremental_at'] = $run_timestamp;
			$incremental_count = isset( $policy['__asenha_incremental_count_since_baseline'] ) ? max( 0, (int) $policy['__asenha_incremental_count_since_baseline'] ) : 0;
			$policy['__asenha_incremental_count_since_baseline'] = $incremental_count + 1;
		}

		return $policy;
	}

	/**
	 * Build upcoming runs preview payload for policy modal.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @param int                 $limit  Number of runs to project.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_policy_upcoming_runs_preview( $policy, $limit = 3 ) {
		$policy = is_array( $policy ) ? $policy : array();
		$limit  = max( 1, min( 10, (int) $limit ) );
		$preview_format = trim( (string) get_option( 'date_format' ) . ' - ' . (string) get_option( 'time_format' ) );
		if ( '' === $preview_format ) {
			$preview_format = 'F j, Y - H:i';
		}

		$upcoming_runs = array();
		$projected_policy = $policy;
		if ( 'incremental' === $this->get_policy_effective_backup_method( $projected_policy ) ) {
			$schedule_state = $this->get_policy_incremental_schedule_state( $projected_policy );
			$projected_policy['last_baseline_at'] = isset( $schedule_state['last_baseline_at'] ) ? (int) $schedule_state['last_baseline_at'] : 0;
			$projected_policy['last_incremental_at'] = isset( $schedule_state['last_incremental_at'] ) ? (int) $schedule_state['last_incremental_at'] : 0;
			$projected_policy['__asenha_incremental_count_since_baseline'] = isset( $schedule_state['incremental_count_since_baseline'] ) ? max( 0, (int) $schedule_state['incremental_count_since_baseline'] ) : 0;
		}
		$reference_time = time();
		for ( $i = 0; $i < $limit; $i++ ) {
			$run_timestamp = $this->compute_policy_next_run_timestamp( $projected_policy, $reference_time );
			$run_timestamp = max( 0, (int) $run_timestamp );
			$run_available = ( $run_timestamp > 0 );
			$run_method = '';
			if ( $run_available ) {
				$run_method = $this->determine_policy_method_for_timestamp( $projected_policy, $run_timestamp );
			}

			$upcoming_runs[] = array(
				'available' => $run_available,
				'timestamp' => $run_timestamp,
				'formatted' => $run_available ? wp_date( $preview_format, $run_timestamp, wp_timezone() ) : '',
				'method'    => $run_method,
			);

			if ( ! $run_available ) {
				$reference_time = $reference_time + MINUTE_IN_SECONDS;
				continue;
			}

			$projected_policy = $this->simulate_policy_state_after_run( $projected_policy, $run_method, $run_timestamp );
			$reference_time   = $run_timestamp;
		}

		return $upcoming_runs;
	}

	/**
	 * Determine run type for a policy at current moment.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @param bool                $force  Whether this run is forced.
	 * @param array<string,mixed> $decision_meta Optional output decision metadata.
	 * @return string 'baseline', 'incremental', or empty string when not due.
	 */
	private function determine_policy_run_type( $policy, $force = false, &$decision_meta = array() ) {
		$policy         = is_array( $policy ) ? $policy : array();
		$force          = (bool) $force;
		$decision_meta  = array(
			'skip_reason'  => '',
			'skip_context' => array(),
		);

		$method = isset( $policy['backup_method'] ) ? sanitize_key( (string) $policy['backup_method'] ) : 'baseline';
		$type   = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		if ( 'database' === $type ) {
			$method = 'baseline';
		}

		$now = time();
		if ( 'incremental' !== $method ) {
			if ( $force ) {
				return 'baseline';
			}
			$next_run_at = isset( $policy['next_run_at'] ) ? (int) $policy['next_run_at'] : 0;
			return ( $next_run_at > 0 && $next_run_at > $now ) ? '' : 'baseline';
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return 'baseline';
		}
		$schedule_state = $this->get_policy_incremental_schedule_state( $policy );
		$last_baseline_at = isset( $schedule_state['last_baseline_at'] ) ? (int) $schedule_state['last_baseline_at'] : 0;
		$last_incremental_at = isset( $schedule_state['last_incremental_at'] ) ? (int) $schedule_state['last_incremental_at'] : 0;
		$incremental_count_since_baseline = isset( $schedule_state['incremental_count_since_baseline'] ) ? max( 0, (int) $schedule_state['incremental_count_since_baseline'] ) : 0;
		$max_incrementals = isset( $schedule_state['max_incrementals'] ) ? max( 0, (int) $schedule_state['max_incrementals'] ) : 0;
		$next_baseline_at = isset( $schedule_state['next_baseline_at'] ) ? (int) $schedule_state['next_baseline_at'] : 0;
		$next_incremental_at = isset( $schedule_state['next_incremental_at'] ) ? (int) $schedule_state['next_incremental_at'] : 0;
		$elapsed_since_anchor = isset( $schedule_state['elapsed_since_anchor'] ) ? max( 0, (int) $schedule_state['elapsed_since_anchor'] ) : 0;
		$incremental_seconds = isset( $schedule_state['incremental_seconds'] ) ? max( 10 * MINUTE_IN_SECONDS, (int) $schedule_state['incremental_seconds'] ) : DAY_IN_SECONDS;
		$baseline_due = ! empty( $schedule_state['baseline_due'] );
		$incremental_due = ! empty( $schedule_state['incremental_due'] );
		$max_reached = ! empty( $schedule_state['max_reached'] );

		if ( $last_baseline_at <= 0 ) {
			return 'baseline';
		}

		if ( $baseline_due ) {
			return 'baseline';
		}
		if ( $max_reached ) {
			$decision_meta = array(
				'skip_reason'  => 'max_incrementals_reached',
				'skip_context' => array(
					'incremental_count' => $incremental_count_since_baseline,
					'max_incrementals'  => $max_incrementals,
					'last_baseline_at'  => $last_baseline_at,
					'next_baseline_at'  => $next_baseline_at,
				),
			);
			return '';
		}
		if ( $incremental_due ) {
			if ( ! $this->policy_has_eligible_incremental_baseline( $policy ) ) {
				$decision_meta['skip_context']['incremental_to_baseline_reason'] = 'no_eligible_baseline_in_index';
				return 'baseline';
			}
			return 'incremental';
		}

		$decision_meta = array(
			'skip_reason'  => 'below_interval',
			'skip_context' => array(
				'elapsed_seconds'      => $elapsed_since_anchor,
				'required_seconds'     => $incremental_seconds,
				'last_incremental_at'  => $last_incremental_at,
				'last_baseline_at'     => $last_baseline_at,
				'next_incremental_at'  => $next_incremental_at,
				'forced'               => $force ? 1 : 0,
			),
		);

		return '';
	}

	/**
	 * Resolve template scope hash for a policy (same inputs as the start-backup incremental flow).
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<string,string>|WP_Error Array with template_scope_hash and backup_type, or error.
	 */
	private function resolve_policy_template_scope_hash_for_incremental( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();

		$backup_type = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		if ( ! in_array( $backup_type, array( 'full', 'files' ), true ) ) {
			return new WP_Error(
				'asenha_policy_incremental_scope_unsupported',
				__( 'Incremental baseline eligibility is only evaluated for full and files backup types.', 'admin-site-enhancements' )
			);
		}

		$template_id = isset( $policy['template_id'] ) ? sanitize_text_field( (string) $policy['template_id'] ) : '';
		$template_pattern          = 'exclude';
		$included_tables           = array();
		$included_wp_content_paths = array();
		$excluded_tables           = array();
		$excluded_wp_content_paths = array();

		if ( '' !== $template_id ) {
			global $wpdb;
			$templates = new ASENHA_Site_Backup_Templates();
			$template  = $templates->get_template( $template_id );
			if ( false === $template || ! is_array( $template ) ) {
				return new WP_Error(
					'asenha_policy_template_not_found',
					__( 'Backup template for this policy could not be loaded.', 'admin-site-enhancements' )
				);
			}

			$template_type = isset( $template['type'] ) ? (string) $template['type'] : '';
			if ( $template_type !== $backup_type ) {
				return new WP_Error(
					'asenha_policy_template_type_mismatch',
					__( 'Backup template type does not match the policy backup type.', 'admin-site-enhancements' )
				);
			}

			$template_pattern = isset( $template['pattern'] ) ? sanitize_text_field( (string) $template['pattern'] ) : 'exclude';
			if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
				$template_pattern = 'exclude';
			}

			$selected_tables = array();
			if ( isset( $template['excluded_tables'] ) && is_array( $template['excluded_tables'] ) ) {
				$selected_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_tables'] ) ) );
			}
			$selected_wp_content_paths = array();
			if ( isset( $template['excluded_wp_content_paths'] ) && is_array( $template['excluded_wp_content_paths'] ) ) {
				$selected_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_wp_content_paths'] ) ) );
			}

			if ( 'include' === $template_pattern ) {
				$included_tables           = $selected_tables;
				$included_wp_content_paths = $selected_wp_content_paths;
				$excluded_tables           = array();
				$excluded_wp_content_paths = array();
			} else {
				$excluded_tables           = $selected_tables;
				$excluded_wp_content_paths = $selected_wp_content_paths;
				$included_tables           = array();
				$included_wp_content_paths = array();
			}

			if ( 'database' === $backup_type ) {
				$included_wp_content_paths = array();
				$excluded_wp_content_paths = array();
			}
			if ( 'files' === $backup_type ) {
				$included_tables = array();
				$excluded_tables = array();
			}
		}

		$template_scope_hash = $this->helper->compute_template_scope_hash(
			$backup_type,
			$template_pattern,
			$included_tables,
			$included_wp_content_paths,
			$excluded_tables,
			$excluded_wp_content_paths
		);
		if ( '' === $template_scope_hash ) {
			$template_scope_hash = hash(
				'sha256',
				wp_json_encode(
					array(
						$backup_type,
						$template_pattern,
						$included_tables,
						$included_wp_content_paths,
						$excluded_tables,
						$excluded_wp_content_paths,
					)
				)
			);
		}

		return array(
			'template_scope_hash' => (string) $template_scope_hash,
			'backup_type'         => $backup_type,
		);
	}

	/**
	 * Whether the archives index contains at least one baseline usable for policy incremental runs.
	 *
	 * Mirrors eligibility rules in ajax_start_backup() for policy-scoped incrementals.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return bool
	 */
	private function policy_has_eligible_incremental_baseline( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();

		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return false;
		}

		$scope = $this->resolve_policy_template_scope_hash_for_incremental( $policy );
		if ( is_wp_error( $scope ) ) {
			return false;
		}

		$template_scope_hash = isset( $scope['template_scope_hash'] ) ? (string) $scope['template_scope_hash'] : '';
		$backup_type           = isset( $scope['backup_type'] ) ? sanitize_key( (string) $scope['backup_type'] ) : 'full';
		if ( '' === $template_scope_hash ) {
			return false;
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return false;
		}

		$backup_dir = (string) $this->helper->get_backup_directory();
		$index      = new ASENHA_Site_Backup_Archives_Index();
		$backups    = $index->get_backups();

		foreach ( (array) $backups as $fn => $meta ) {
			if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
				continue;
			}

			$ts = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
			if ( '' === $ts || $ts !== $template_scope_hash ) {
				continue;
			}

			$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			$parsed = $this->helper->get_backup_type_from_filename( $fn );
			$is_inc = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );

			if ( '' === $bm ) {
				$bm = $is_inc ? 'incremental' : 'baseline';
			}

			if ( 'baseline' !== $bm ) {
				continue;
			}

			$ptype = is_array( $parsed ) && isset( $parsed['type'] ) ? (string) $parsed['type'] : 'unknown';
			if ( $ptype !== $backup_type ) {
				continue;
			}

			$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
			if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
				continue;
			}

			$snap = isset( $meta['wp_content_snapshot'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['wp_content_snapshot'] ) : '';
			if ( '' === $snap ) {
				continue;
			}
			$snap_path = trailingslashit( $backup_dir ) . $snap;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( ! file_exists( $snap_path ) ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Resolve max incremental runs per baseline window for one frequency definition.
	 *
	 * @since 8.7.0
	 *
	 * @param int                 $baseline_seconds    Baseline interval in seconds.
	 * @param int                 $incremental_seconds Incremental interval in seconds.
	 * @param array<string,mixed> $definition          Frequency definition.
	 * @return int
	 */
	private function get_incremental_frequency_max_runs( $baseline_seconds, $incremental_seconds, $definition = array() ) {
		$baseline_seconds    = max( HOUR_IN_SECONDS, (int) $baseline_seconds );
		$incremental_seconds = max( 10 * MINUTE_IN_SECONDS, (int) $incremental_seconds );
		$definition          = is_array( $definition ) ? $definition : array();

		$max_incrementals = isset( $definition['max_incrementals'] ) ? (int) $definition['max_incrementals'] : 0;
		if ( $max_incrementals > 0 ) {
			return $max_incrementals;
		}

		return max( 1, (int) ceil( $baseline_seconds / $incremental_seconds ) );
	}

	/**
	 * Get successful incremental run stats for one policy from archives index.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<string,int>
	 */
	private function get_policy_incremental_success_stats( $policy ) {
		$stats = array(
			'last_baseline_success_at'       => 0,
			'last_incremental_success_at'    => 0,
			'incremental_count_since_baseline' => 0,
		);

		$policy    = is_array( $policy ) ? $policy : array();
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return $stats;
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return $stats;
		}

		$policy_type = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		if ( ! in_array( $policy_type, array( 'full', 'files', 'database' ), true ) ) {
			$policy_type = 'full';
		}

		$index   = new ASENHA_Site_Backup_Archives_Index();
		$backups = $index->get_backups();
		if ( ! is_array( $backups ) || empty( $backups ) ) {
			return $stats;
		}

		$latest_baseline_at = 0;
		foreach ( $backups as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
				continue;
			}

			$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
			if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
				continue;
			}

			$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
			if ( $created_at <= 0 ) {
				continue;
			}

			$parsed = $this->helper->get_backup_type_from_filename( $filename );
			$entry_type = is_array( $parsed ) && isset( $parsed['type'] ) ? sanitize_key( (string) $parsed['type'] ) : '';
			if ( '' !== $entry_type && $entry_type !== $policy_type ) {
				continue;
			}

			$backup_method = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
				$backup_method = ( is_array( $parsed ) && ! empty( $parsed['is_incremental'] ) ) ? 'incremental' : 'baseline';
			}

			if ( 'baseline' !== $backup_method ) {
				continue;
			}

			$latest_baseline_at = max( $latest_baseline_at, $created_at );
		}

		$stats['last_baseline_success_at'] = (int) $latest_baseline_at;
		if ( $latest_baseline_at <= 0 ) {
			return $stats;
		}

		$last_incremental_at = 0;
		$incremental_count   = 0;
		foreach ( $backups as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
				continue;
			}

			$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
			if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
				continue;
			}

			$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
			if ( $created_at < $latest_baseline_at ) {
				continue;
			}

			$parsed = $this->helper->get_backup_type_from_filename( $filename );
			$entry_type = is_array( $parsed ) && isset( $parsed['type'] ) ? sanitize_key( (string) $parsed['type'] ) : '';
			if ( '' !== $entry_type && $entry_type !== $policy_type ) {
				continue;
			}

			$backup_method = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
				$backup_method = ( is_array( $parsed ) && ! empty( $parsed['is_incremental'] ) ) ? 'incremental' : 'baseline';
			}
			if ( 'incremental' !== $backup_method ) {
				continue;
			}

			$incremental_count++;
			$last_incremental_at = max( $last_incremental_at, $created_at );
		}

		$stats['last_incremental_success_at']      = (int) $last_incremental_at;
		$stats['incremental_count_since_baseline'] = (int) max( 0, $incremental_count );
		return $stats;
	}

	/**
	 * Compute next run timestamp for a policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy   Policy.
	 * @param int                 $from_time Reference time.
	 * @return int
	 */
	private function compute_policy_next_run_timestamp( $policy, $from_time = 0 ) {
		$policy = is_array( $policy ) ? $policy : array();
		$from_time = max( 0, (int) $from_time );
		if ( $from_time <= 0 ) {
			$from_time = time();
		}

		$method = isset( $policy['backup_method'] ) ? sanitize_key( (string) $policy['backup_method'] ) : 'baseline';
		$type   = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		if ( 'database' === $type ) {
			$method = 'baseline';
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return $from_time + WEEK_IN_SECONDS;
		}

		if ( 'incremental' !== $method ) {
			$defs = $store->get_complete_frequency_definitions();
			$key  = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : 'weekly';
			$def  = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : $defs['weekly'];
			$seconds = isset( $def['seconds'] ) ? max( HOUR_IN_SECONDS, (int) $def['seconds'] ) : WEEK_IN_SECONDS;
			$category = $this->get_policy_frequency_category( $policy );
			$schedule_time = $this->get_policy_schedule_time( $policy, $category );
			$month_step = $this->get_policy_month_interval_step( $policy );
			$last_run_at = isset( $policy['last_run_at'] ) ? max( 0, (int) $policy['last_run_at'] ) : 0;

			if ( in_array( $category, array( 'yearly', 'monthly' ), true ) ) {
				$reference_time = $last_run_at > 0 ? $last_run_at : $from_time;
				$anchor_month_step = $month_step;
				if ( 'monthly' === $category && $last_run_at <= 0 ) {
					// For first run, resolve the nearest applicable month first.
					$anchor_month_step = 1;
				}
				$next = $this->compute_policy_initial_anchor_timestamp( $reference_time, $category, $schedule_time, $anchor_month_step );
				return ( $next > $from_time ) ? $next : ( $from_time + MINUTE_IN_SECONDS );
			}

			if ( $last_run_at <= 0 ) {
				$next = $this->compute_policy_initial_anchor_timestamp( $from_time, $category, $schedule_time, $month_step );
				return ( $next > $from_time ) ? $next : ( $from_time + MINUTE_IN_SECONDS );
			}

			return max( $from_time + MINUTE_IN_SECONDS, $last_run_at + $seconds );
		}

		$last_baseline_at    = isset( $policy['last_baseline_at'] ) ? max( 0, (int) $policy['last_baseline_at'] ) : 0;
		$category = $this->get_policy_frequency_category( $policy );
		$schedule_time = $this->get_policy_schedule_time( $policy, $category );
		$month_step = $this->get_policy_month_interval_step( $policy );

		if ( $last_baseline_at <= 0 ) {
			$initial_month_step = ( 'monthly' === $category ) ? 1 : $month_step;
			$next = $this->compute_policy_initial_anchor_timestamp( $from_time, $category, $schedule_time, $initial_month_step );
			return ( $next > $from_time ) ? $next : ( $from_time + MINUTE_IN_SECONDS );
		}

		$schedule_state = $this->get_policy_incremental_schedule_state( $policy );
		$next = isset( $schedule_state['next_run_at'] ) ? (int) $schedule_state['next_run_at'] : 0;
		return ( $next > $from_time ) ? $next : ( $from_time + MINUTE_IN_SECONDS );
	}

	/**
	 * Resolve frequency category for schedule-time controls.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return string
	 */
	private function get_policy_frequency_category( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$method = isset( $policy['backup_method'] ) ? sanitize_key( (string) $policy['backup_method'] ) : 'baseline';
		$key = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : '';

		if ( 'incremental' === $method ) {
			$map = array(
				'baseline_yearly_inc_every_2_months'          => 'yearly',
				'baseline_every_6_months_inc_monthly'         => 'monthly',
				'baseline_every_3_months_inc_every_2_weeks'   => 'monthly',
				'baseline_monthly_inc_every_5_days'           => 'monthly',
				'baseline_every_2_weeks_inc_every_3_days'     => 'weekly',
				'baseline_weekly_inc_daily'                   => 'weekly',
				'baseline_every_3_days_inc_every_12_hours'    => 'weekly',
				'baseline_daily_inc_every_4_hours'            => 'daily',
				'baseline_every_12_hours_inc_every_2_hours'   => 'high_frequency',
				'baseline_every_8_hours_inc_hourly'           => 'high_frequency',
				'baseline_every_6_hours_inc_hourly'           => 'high_frequency',
				'baseline_every_4_hours_inc_every_30_minutes' => 'high_frequency',
				'baseline_every_2_hours_inc_every_30_minutes' => 'high_frequency',
				'baseline_hourly_inc_every_10_minutes'        => 'high_frequency',
			);
			return isset( $map[ $key ] ) ? $map[ $key ] : 'daily';
		}

		$map = array(
			'yearly'         => 'yearly',
			'every_6_months' => 'monthly',
			'every_3_months' => 'monthly',
			'monthly'        => 'monthly',
			'every_2_weeks'  => 'weekly',
			'weekly'         => 'weekly',
			'every_3_days'   => 'weekly',
			'daily'          => 'daily',
			'every_12_hours' => 'high_frequency',
			'every_8_hours'  => 'high_frequency',
			'every_6_hours'  => 'high_frequency',
			'every_4_hours'  => 'high_frequency',
			'every_2_hours'  => 'high_frequency',
			'hourly'         => 'high_frequency',
		);

		return isset( $map[ $key ] ) ? $map[ $key ] : 'daily';
	}

	/**
	 * Resolve month-step for monthly cadences.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return int
	 */
	private function get_policy_month_interval_step( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$method = isset( $policy['backup_method'] ) ? sanitize_key( (string) $policy['backup_method'] ) : 'baseline';
		$key = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : '';

		if ( 'incremental' === $method ) {
			$map = array(
				'baseline_every_6_months_inc_monthly'       => 6,
				'baseline_every_3_months_inc_every_2_weeks' => 3,
				'baseline_monthly_inc_every_5_days'         => 1,
			);
			return isset( $map[ $key ] ) ? (int) $map[ $key ] : 1;
		}

		$map = array(
			'every_6_months' => 6,
			'every_3_months' => 3,
			'monthly'        => 1,
		);
		return isset( $map[ $key ] ) ? (int) $map[ $key ] : 1;
	}

	/**
	 * Get sanitized schedule-time anchor for policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy   Policy.
	 * @param string              $category Frequency category.
	 * @return array<string,int|string>
	 */
	private function get_policy_schedule_time( $policy, $category ) {
		$policy = is_array( $policy ) ? $policy : array();
		$category = sanitize_key( (string) $category );
		$raw = isset( $policy['schedule_time'] ) && is_array( $policy['schedule_time'] ) ? $policy['schedule_time'] : array();

		$now_site_ts = (int) current_time( 'timestamp' );
		$default_month = (int) wp_date( 'n', $now_site_ts );
		$default_day = (int) wp_date( 'j', $now_site_ts );
		$default_weekday = (int) wp_date( 'N', $now_site_ts );
		$current_hour = (int) wp_date( 'G', $now_site_ts );
		$default_hour = 3;
		$default_next_hour = ( $current_hour + 1 ) % 24;

		$month = isset( $raw['month'] ) ? (int) $raw['month'] : $default_month;
		$day = isset( $raw['day'] ) ? (int) $raw['day'] : $default_day;
		$weekday = isset( $raw['weekday'] ) ? (int) $raw['weekday'] : $default_weekday;
		$hour = isset( $raw['hour'] ) ? (int) $raw['hour'] : ( 'high_frequency' === $category ? $default_next_hour : $default_hour );
		$minute = isset( $raw['minute'] ) ? (int) $raw['minute'] : 0;
		$anchor = isset( $raw['anchor'] ) ? sanitize_key( (string) $raw['anchor'] ) : 'weekday';
		if ( ! in_array( $anchor, array( 'weekday', 'date' ), true ) ) {
			$anchor = 'weekday';
		}
		if ( 'weekly' !== $category ) {
			$anchor = 'weekday';
		}

		$month = max( 1, min( 12, $month ) );
		$day = max( 1, min( 31, $day ) );
		$weekday = max( 1, min( 7, $weekday ) );
		$hour = max( 0, min( 23, $hour ) );
		if ( ! in_array( $minute, array( 0, 15, 30, 45 ), true ) ) {
			$minute = 0;
		}

		return array(
			'mode'    => $category,
			'anchor'  => $anchor,
			'month'   => (int) $month,
			'day'     => (int) $day,
			'weekday' => (int) $weekday,
			'hour'    => (int) $hour,
			'minute'  => (int) $minute,
		);
	}

	/**
	 * Build date-time with safe day-of-month bounds.
	 *
	 * @since 8.7.0
	 *
	 * @param int          $year   Year.
	 * @param int          $month  Month (1-12).
	 * @param int          $day    Day (1-31).
	 * @param int          $hour   Hour (0-23).
	 * @param int          $minute Minute (0, 15, 30, or 45).
	 * @param DateTimeZone $timezone Site timezone.
	 * @return DateTimeImmutable
	 */
	private function build_policy_anchor_datetime( $year, $month, $day, $hour, $minute, $timezone ) {
		$year = max( 1970, (int) $year );
		$month = max( 1, min( 12, (int) $month ) );
		$day = max( 1, min( 31, (int) $day ) );
		$hour = max( 0, min( 23, (int) $hour ) );
		$minute = in_array( (int) $minute, array( 0, 15, 30, 45 ), true ) ? (int) $minute : 0;

		$base = new DateTimeImmutable( 'now', $timezone );
		$base = $base->setDate( $year, $month, 1 )->setTime( $hour, $minute, 0 );
		$max_day = (int) $base->format( 't' );
		$safe_day = max( 1, min( $max_day, $day ) );

		return $base->setDate( $year, $month, $safe_day )->setTime( $hour, $minute, 0 );
	}

	/**
	 * Compute initial anchor timestamp at or after reference time.
	 *
	 * @since 8.7.0
	 *
	 * @param int                 $from_time     Reference Unix timestamp.
	 * @param string              $category      Frequency category.
	 * @param array<string,mixed> $schedule_time Schedule-time payload.
	 * @param int                 $month_step    Month increment for monthly category.
	 * @return int
	 */
	private function compute_policy_initial_anchor_timestamp( $from_time, $category, $schedule_time, $month_step = 1 ) {
		$from_time = max( 0, (int) $from_time );
		if ( $from_time <= 0 ) {
			$from_time = time();
		}
		$category = sanitize_key( (string) $category );
		$schedule_time = is_array( $schedule_time ) ? $schedule_time : array();
		$month_step = max( 1, (int) $month_step );

		$timezone = wp_timezone();
		$from_dt = ( new DateTimeImmutable( '@' . $from_time ) )->setTimezone( $timezone );
		$month = isset( $schedule_time['month'] ) ? max( 1, min( 12, (int) $schedule_time['month'] ) ) : (int) $from_dt->format( 'n' );
		$day = isset( $schedule_time['day'] ) ? max( 1, min( 31, (int) $schedule_time['day'] ) ) : (int) $from_dt->format( 'j' );
		$weekday = isset( $schedule_time['weekday'] ) ? max( 1, min( 7, (int) $schedule_time['weekday'] ) ) : (int) $from_dt->format( 'N' );
		$hour = isset( $schedule_time['hour'] ) ? max( 0, min( 23, (int) $schedule_time['hour'] ) ) : (int) $from_dt->format( 'G' );
		$minute = isset( $schedule_time['minute'] ) && in_array( (int) $schedule_time['minute'], array( 0, 15, 30, 45 ), true ) ? (int) $schedule_time['minute'] : 0;

		if ( 'yearly' === $category ) {
			$year = (int) $from_dt->format( 'Y' );
			$candidate = $this->build_policy_anchor_datetime( $year, $month, $day, $hour, $minute, $timezone );
			$guard = 0;
			while ( $candidate->getTimestamp() <= $from_time && $guard < 10 ) {
				++$year;
				$candidate = $this->build_policy_anchor_datetime( $year, $month, $day, $hour, $minute, $timezone );
				++$guard;
			}
			return $candidate->getTimestamp();
		}

		if ( 'monthly' === $category ) {
			$year = (int) $from_dt->format( 'Y' );
			$current_month = (int) $from_dt->format( 'n' );
			$candidate = $this->build_policy_anchor_datetime( $year, $current_month, $day, $hour, $minute, $timezone );
			$guard = 0;
			while ( $candidate->getTimestamp() <= $from_time && $guard < 240 ) {
				$current_month += $month_step;
				while ( $current_month > 12 ) {
					$current_month -= 12;
					++$year;
				}
				$candidate = $this->build_policy_anchor_datetime( $year, $current_month, $day, $hour, $minute, $timezone );
				++$guard;
			}
			return $candidate->getTimestamp();
		}

		if ( 'weekly' === $category ) {
			$anchor = isset( $schedule_time['anchor'] ) ? sanitize_key( (string) $schedule_time['anchor'] ) : 'weekday';
			if ( 'date' === $anchor ) {
				$year = (int) $from_dt->format( 'Y' );
				$candidate = $this->build_policy_anchor_datetime( $year, $month, $day, $hour, $minute, $timezone );
				$guard = 0;
				while ( $candidate->getTimestamp() <= $from_time && $guard < 10 ) {
					++$year;
					$candidate = $this->build_policy_anchor_datetime( $year, $month, $day, $hour, $minute, $timezone );
					++$guard;
				}
				return $candidate->getTimestamp();
			}

			$base = $from_dt->setTime( $hour, $minute, 0 );
			$current_weekday = (int) $base->format( 'N' );
			$delta = ( $weekday - $current_weekday + 7 ) % 7;
			$candidate = $base->modify( '+' . $delta . ' days' );
			if ( $candidate->getTimestamp() <= $from_time ) {
				$candidate = $candidate->modify( '+7 days' );
			}
			return $candidate->getTimestamp();
		}

		$candidate = $from_dt->setTime( $hour, $minute, 0 );
		if ( $candidate->getTimestamp() <= $from_time ) {
			$candidate = $candidate->modify( '+1 day' );
		}

		return $candidate->getTimestamp();
	}

	/**
	 * Compute next baseline timestamp for incremental policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy           Policy.
	 * @param int                 $last_baseline_at Last baseline timestamp.
	 * @param int                 $baseline_seconds Baseline interval in seconds.
	 * @return int
	 */
	private function compute_policy_next_baseline_timestamp( $policy, $last_baseline_at, $baseline_seconds ) {
		$policy = is_array( $policy ) ? $policy : array();
		$last_baseline_at = max( 0, (int) $last_baseline_at );
		$baseline_seconds = max( HOUR_IN_SECONDS, (int) $baseline_seconds );
		if ( $last_baseline_at <= 0 ) {
			return time() + $baseline_seconds;
		}

		$category = $this->get_policy_frequency_category( $policy );
		$schedule_time = $this->get_policy_schedule_time( $policy, $category );
		$month_step = $this->get_policy_month_interval_step( $policy );

		// Wall-clock alignment for calendar-based cadences; high_frequency stays interval-based (sub-daily).
		if ( in_array( $category, array( 'yearly', 'monthly', 'weekly', 'daily' ), true ) ) {
			return $this->compute_policy_initial_anchor_timestamp( $last_baseline_at, $category, $schedule_time, $month_step );
		}

		return $last_baseline_at + $baseline_seconds;
	}

	/**
	 * Schedule a single policy event.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id  Policy ID.
	 * @param int    $timestamp  Unix timestamp.
	 * @return void
	 */
	private function schedule_policy_event( $policy_id, $timestamp ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$timestamp = (int) $timestamp;
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		$now              = time();
		$next             = wp_next_scheduled( 'asenha_run_backup_policy', array( $policy_id ) );
		$next             = ( false !== $next ) ? (int) $next : 0;
		$target_timestamp = $timestamp;

		// Keep already-overdue queued events intact so WP-Cron can execute them.
		if ( $next > 0 && $next <= $now && $target_timestamp <= $now ) {
			$this->log_policy_schedule_decision(
				$policy_id,
				'kept_overdue',
				array(
					'requested_timestamp' => $target_timestamp,
					'existing_timestamp'  => $next,
				)
			);
			return;
		}

		if ( $target_timestamp <= $now ) {
			$target_timestamp = $now + 2 * MINUTE_IN_SECONDS;
		}

		if ( $next > 0 && abs( $next - $target_timestamp ) <= 60 ) {
			return;
		}

		if ( $next > 0 ) {
			$this->clear_policy_run_schedule( $policy_id );
			wp_schedule_single_event( $target_timestamp, 'asenha_run_backup_policy', array( $policy_id ) );
			$this->log_policy_schedule_decision(
				$policy_id,
				'rescheduled_drift',
				array(
					'requested_timestamp' => $timestamp,
					'previous_timestamp'  => $next,
					'scheduled_timestamp' => $target_timestamp,
				)
			);
			return;
		}

		wp_schedule_single_event( $target_timestamp, 'asenha_run_backup_policy', array( $policy_id ) );
		$this->log_policy_schedule_decision(
			$policy_id,
			'scheduled_missing',
			array(
				'requested_timestamp' => $timestamp,
				'scheduled_timestamp' => $target_timestamp,
			)
		);
	}

	/**
	 * Clear only scheduled run events for one policy.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return void
	 */
	private function clear_policy_run_schedule( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		wp_clear_scheduled_hook( 'asenha_run_backup_policy', array( $policy_id ) );
	}

	/**
	 * Clear scheduled events for one policy.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return void
	 */
	private function clear_policy_schedule( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		wp_clear_scheduled_hook( 'asenha_run_backup_policy', array( $policy_id ) );
		wp_clear_scheduled_hook( 'asenha_enforce_backup_policy_retention', array( $policy_id ) );
	}

	/**
	 * Ensure schedule state for a policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return void
	 */
	private function sync_policy_schedule_for_policy( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		if ( empty( $policy['enabled'] ) ) {
			$this->clear_policy_schedule( $policy_id );
			return;
		}

		if ( $this->is_policy_run_locked( $policy_id ) ) {
			$this->log_policy_schedule_decision(
				$policy_id,
				'kept_active_run',
				array(
					'reason' => 'run_lock',
				)
			);
			return;
		}

		$active_policy_backup = $this->get_recent_policy_backup_activity( $policy_id, 2 * DAY_IN_SECONDS, true );
		if ( is_array( $active_policy_backup ) ) {
			$this->log_policy_schedule_decision(
				$policy_id,
				'kept_active_run',
				array(
					'reason'    => 'active_state',
					'backup_id' => isset( $active_policy_backup['backup_id'] ) ? (string) $active_policy_backup['backup_id'] : '',
					'status'    => isset( $active_policy_backup['status'] ) ? (string) $active_policy_backup['status'] : '',
				)
			);
			return;
		}

		$store                 = $this->get_policy_store();
		$now                   = time();
		$existing_scheduled_at = wp_next_scheduled( 'asenha_run_backup_policy', array( $policy_id ) );
		$existing_scheduled_at = ( false !== $existing_scheduled_at ) ? (int) $existing_scheduled_at : 0;
		$next_run_at = isset( $policy['next_run_at'] ) ? (int) $policy['next_run_at'] : 0;
		if ( $next_run_at <= 0 ) {
			if ( $existing_scheduled_at > 0 ) {
				if ( $existing_scheduled_at <= $now ) {
					$this->log_policy_schedule_decision(
						$policy_id,
						'kept_overdue',
						array(
							'next_run_at'         => $next_run_at,
							'existing_timestamp'  => $existing_scheduled_at,
						)
					);
					return;
				}

				if ( false !== $store ) {
					$store->set_next_run_at( $policy_id, $existing_scheduled_at );
				}
				return;
			}

			$next_run_at = $this->compute_policy_next_run_timestamp( $policy, time() );
			if ( false !== $store ) {
				$store->set_next_run_at( $policy_id, $next_run_at );
			}
		} elseif ( $next_run_at <= $now ) {
			if ( $existing_scheduled_at > 0 && $existing_scheduled_at <= $now ) {
				$this->log_policy_schedule_decision(
					$policy_id,
					'kept_overdue',
					array(
						'next_run_at'         => $next_run_at,
						'existing_timestamp'  => $existing_scheduled_at,
					)
				);
				return;
			}

			if ( $existing_scheduled_at > $now ) {
				if ( false !== $store && abs( $existing_scheduled_at - $next_run_at ) > 60 ) {
					$store->set_next_run_at( $policy_id, $existing_scheduled_at );
				}
				return;
			}

			$next_run_at = $now + 2 * MINUTE_IN_SECONDS;
			if ( false !== $store ) {
				$store->set_next_run_at( $policy_id, $next_run_at );
			}
		}

		$this->schedule_policy_event( $policy_id, $next_run_at );
	}

	/**
	 * Record policy schedule diagnostics with lightweight per-policy throttling.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $policy_id Policy ID.
	 * @param string              $decision  Scheduler decision slug.
	 * @param array<string,mixed> $context   Optional context payload.
	 * @return void
	 */
	private function log_policy_schedule_decision( $policy_id, $decision, $context = array() ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$decision  = sanitize_key( (string) $decision );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) || '' === $decision ) {
			return;
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$throttle_key = 'asenha_policy_schedule_log_' . md5( $policy_id . '|' . $decision );
		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}
		set_transient( $throttle_key, 1, 5 * MINUTE_IN_SECONDS );

		$normalized_context = array();
		foreach ( (array) $context as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			if ( is_scalar( $value ) || null === $value ) {
				if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
					$normalized_context[ $key ] = $value;
				} else {
					$normalized_context[ $key ] = sanitize_text_field( (string) $value );
				}
			}
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'backup',
			'info',
			__( 'Policy schedule reconciled.', 'admin-site-enhancements' ),
			array_merge(
				array(
					'policy_id' => $policy_id,
					'decision'  => $decision,
				),
				$normalized_context
			)
		);
	}

	/**
	 * Dispatch an internal request to the existing start-backup AJAX endpoint.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy   Policy.
	 * @param string              $run_type Run type.
	 * @return array<string,mixed>|WP_Error
	 */
	private function dispatch_policy_backup_start_request( $policy, $run_type ) {
		$policy   = is_array( $policy ) ? $policy : array();
		$run_type = sanitize_key( (string) $run_type );
		if ( ! in_array( $run_type, array( 'baseline', 'incremental' ), true ) ) {
			$run_type = 'baseline';
		}

		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return new WP_Error( 'asenha_invalid_policy_id', __( 'Invalid policy ID.', 'admin-site-enhancements' ) );
		}

		$fresh_policy = $this->get_stored_policy( $policy_id );
		if ( false === $fresh_policy ) {
			$this->clear_policy_schedule( $policy_id );
			$this->clear_deleted_policy_runtime_state( $policy_id );
			return new WP_Error( 'asenha_policy_not_found', __( 'Policy not found.', 'admin-site-enhancements' ) );
		}

		$policy = $fresh_policy;

		$locations = isset( $policy['locations'] ) && is_array( $policy['locations'] ) ? $policy['locations'] : array();
		$remote_ids = isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] )
			? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $locations['remote_location_ids'] ) ) ) )
			: array();
		$local_enabled = ! empty( $locations['local_enabled'] );

		if ( ! $local_enabled && empty( $remote_ids ) ) {
			$local_enabled = true;
		}

		$body = array(
			'action'                    => 'asenha_start_backup',
			'backup_type'               => isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full',
			'backup_method'             => ( 'incremental' === $run_type ) ? 'incremental' : 'baseline',
			'template_id'               => isset( $policy['template_id'] ) ? sanitize_text_field( (string) $policy['template_id'] ) : '',
			'multipart_enabled'         => ! empty( $policy['multipart_enabled'] ) ? 1 : 0,
			'multipart_part_bytes'      => isset( $policy['multipart_part_bytes'] ) ? (int) $policy['multipart_part_bytes'] : ( 256 * 1024 * 1024 ),
			'archive_encryption_enabled'=> ! empty( $policy['archive_encryption_enabled'] ) ? 1 : 0,
			'location_local'            => $local_enabled ? 1 : 0,
			'location_remote'           => ! empty( $remote_ids ) ? 1 : 0,
			'location_remote_location_ids' => $remote_ids,
			'policy_id'                 => $policy_id,
		);

		if ( ! empty( $policy['archive_encryption_enabled'] ) && 'baseline' === $run_type ) {
			$store = $this->get_policy_store();
			if ( false === $store ) {
				return new WP_Error( 'asenha_policy_store_unavailable', __( 'Policy storage is not available.', 'admin-site-enhancements' ) );
			}
			$passphrase = $store->get_policy_archive_passphrase_plaintext( $policy );
			if ( '' === $passphrase ) {
				return new WP_Error( 'asenha_policy_passphrase_missing', __( 'Archive encryption passphrase could not be resolved for this policy.', 'admin-site-enhancements' ) );
			}
			$body['archive_encryption_passphrase'] = $passphrase;
			$body['archive_encryption_passphrase_confirm'] = $passphrase;
		}

		$token = wp_generate_password( 48, false, false );
		$token_key = 'asenha_policy_run_token_' . $policy_id;
		set_transient( $token_key, $token, 5 * MINUTE_IN_SECONDS );
		$body['policy_run_token'] = $token;

		$result = $this->run_policy_start_backup_request_in_process( $body );
		delete_transient( $token_key );

		return $result;
	}

	/**
	 * Run start-backup AJAX handler in-process and parse JSON response.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $request_body Request body for asenha_start_backup.
	 * @return array<string,mixed>|WP_Error
	 */
	private function run_policy_start_backup_request_in_process( $request_body ) {
		$request_body = is_array( $request_body ) ? $request_body : array();
		$request_body['action'] = 'asenha_start_backup';

		$previous_post    = $_POST;
		$previous_request = $_REQUEST;
		$raw_body         = '';
		$captured_error   = null;
		$sentinel         = '__asenha_policy_start_backup_ajax_die__';

		$wp_doing_ajax_filter = static function( $is_doing_ajax ) {
			return true;
		};

		$wp_die_handler = static function( $message = '', $title = '', $args = array() ) use ( $sentinel ) {
			throw new RuntimeException( $sentinel );
		};

		$wp_die_ajax_handler_filter = static function( $handler ) use ( $wp_die_handler ) {
			return $wp_die_handler;
		};

		add_filter( 'wp_doing_ajax', $wp_doing_ajax_filter, 9999 );
		add_filter( 'wp_die_ajax_handler', $wp_die_ajax_handler_filter, 9999 );

		ob_start();
		try {
			$_POST    = $request_body;
			$_REQUEST = array_merge( is_array( $previous_request ) ? $previous_request : array(), $request_body );
			$this->ajax_start_backup();
		} catch ( RuntimeException $e ) {
			if ( $sentinel !== $e->getMessage() ) {
				$captured_error = $e->getMessage();
			}
		} finally {
			$raw_body = (string) ob_get_clean();
			$_POST    = $previous_post;
			$_REQUEST = $previous_request;
			remove_filter( 'wp_doing_ajax', $wp_doing_ajax_filter, 9999 );
			remove_filter( 'wp_die_ajax_handler', $wp_die_ajax_handler_filter, 9999 );
		}

		if ( null !== $captured_error ) {
			return new WP_Error(
				'asenha_policy_start_runtime_error',
				sanitize_text_field( (string) $captured_error )
			);
		}

		$decoded = $this->decode_policy_start_response_payload( $raw_body );
		if ( ! is_array( $decoded ) ) {
			$request_policy_id = isset( $request_body['policy_id'] ) ? sanitize_text_field( (string) $request_body['policy_id'] ) : '';
			if ( '' !== $request_policy_id && wp_is_uuid( $request_policy_id ) ) {
				$recent_started = $this->get_recent_policy_backup_activity( $request_policy_id, 30 * MINUTE_IN_SECONDS, false );
				if ( is_array( $recent_started ) ) {
					return array(
						'backup_id' => isset( $recent_started['backup_id'] ) ? sanitize_text_field( (string) $recent_started['backup_id'] ) : '',
						'message'   => __( 'Policy backup start was detected despite a malformed AJAX response.', 'admin-site-enhancements' ),
					);
				}
			}
			return new WP_Error( 'asenha_policy_start_invalid_response', __( 'Invalid response while starting policy backup.', 'admin-site-enhancements' ) );
		}

		if ( empty( $decoded['success'] ) ) {
			$msg = '';
			if ( isset( $decoded['data']['message'] ) ) {
				$msg = sanitize_text_field( (string) $decoded['data']['message'] );
			}
			if ( '' === $msg ) {
				$msg = __( 'Failed to start policy backup.', 'admin-site-enhancements' );
			}
			$start_error = new WP_Error( 'asenha_policy_start_failed', $msg );
			$request_policy_id = isset( $request_body['policy_id'] ) ? sanitize_text_field( (string) $request_body['policy_id'] ) : '';
			if ( '' !== $request_policy_id && wp_is_uuid( $request_policy_id ) ) {
				$store  = $this->get_policy_store();
				$policy = ( false !== $store ) ? $store->get_policy( $request_policy_id ) : false;
				if ( is_array( $policy ) ) {
					$backup_method = isset( $request_body['backup_method'] ) ? sanitize_key( (string) $request_body['backup_method'] ) : 'baseline';
					$run_type      = ( 'incremental' === $backup_method ) ? 'incremental' : 'baseline';
					$suppress      = $this->should_suppress_policy_start_failure( $policy, $run_type, $start_error, time() );
					if ( ! empty( $suppress['suppress'] ) ) {
						$archive = isset( $suppress['archive'] ) && is_array( $suppress['archive'] ) ? $suppress['archive'] : array();
						return array(
							'backup_id' => isset( $archive['backup_id'] ) ? sanitize_text_field( (string) $archive['backup_id'] ) : '',
							'message'   => __( 'Policy backup start failure suppressed because a successful archive already exists for this run window.', 'admin-site-enhancements' ),
						);
					}
				}
			}
			return $start_error;
		}

		$data = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();
		return array(
			'backup_id' => isset( $data['backup_id'] ) ? sanitize_text_field( (string) $data['backup_id'] ) : '',
			'message'   => isset( $data['message'] ) ? sanitize_text_field( (string) $data['message'] ) : '',
		);
	}

	/**
	 * Decode policy start AJAX payload from potentially noisy output.
	 *
	 * @since 8.7.0
	 *
	 * @param string $raw_body Raw buffered output.
	 * @return array<string,mixed>|false
	 */
	private function decode_policy_start_response_payload( $raw_body ) {
		$raw_body = trim( (string) $raw_body );
		if ( '' === $raw_body ) {
			return false;
		}

		$decoded = json_decode( $raw_body, true );
		if ( is_array( $decoded ) && array_key_exists( 'success', $decoded ) ) {
			return $decoded;
		}

		$start_pos = strpos( $raw_body, '{"success"' );
		if ( false === $start_pos ) {
			$start_pos = strpos( $raw_body, '{"success":' );
		}
		if ( false === $start_pos ) {
			return false;
		}

		$candidate = substr( $raw_body, (int) $start_pos );
		if ( '' === $candidate ) {
			return false;
		}

		$end_pos = strrpos( $candidate, '}' );
		if ( false !== $end_pos ) {
			$candidate = substr( $candidate, 0, $end_pos + 1 );
		}

		$decoded = json_decode( (string) $candidate, true );
		if ( is_array( $decoded ) && array_key_exists( 'success', $decoded ) ) {
			return $decoded;
		}

		return false;
	}

	/**
	 * Schedule a delayed retention enforcement event for a policy.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @param int    $delay_seconds Delay in seconds.
	 * @return void
	 */
	public function schedule_policy_retention_enforcement( $policy_id, $delay_seconds = 300 ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$delay_seconds = max( 60, (int) $delay_seconds );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		if ( false === $this->get_stored_policy( $policy_id ) ) {
			$this->clear_policy_schedule( $policy_id );
			return;
		}

		wp_clear_scheduled_hook( 'asenha_enforce_backup_policy_retention', array( $policy_id ) );
		wp_schedule_single_event( time() + $delay_seconds, 'asenha_enforce_backup_policy_retention', array( $policy_id ) );
	}

	/**
	 * Schedule policy retention after backup completion.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @param int    $delay_seconds Delay in seconds.
	 * @return void
	 */
	public function schedule_policy_retention_after_completion( $policy_id, $delay_seconds = 120 ) {
		$this->schedule_policy_retention_enforcement( $policy_id, $delay_seconds );
	}

	/**
	 * Restore the intended future policy schedule after a successful backup.
	 *
	 * Clears stale near-term retry schedules that may remain after a successful run.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return void
	 */
	public function finalize_policy_schedule_after_successful_backup( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return;
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return;
		}

		$policy = $store->get_policy( $policy_id );
		if ( false === $policy || ! is_array( $policy ) || empty( $policy['enabled'] ) ) {
			return;
		}

		$now         = time();
		$last_run_at = isset( $policy['last_run_at'] ) ? max( 0, (int) $policy['last_run_at'] ) : 0;
		$next_run_at = isset( $policy['next_run_at'] ) ? max( 0, (int) $policy['next_run_at'] ) : 0;
		$computed_next = $this->compute_policy_next_run_timestamp(
			$policy,
			$last_run_at > 0 ? $last_run_at : $now
		);

		$existing_scheduled_at = wp_next_scheduled( 'asenha_run_backup_policy', array( $policy_id ) );
		$existing_scheduled_at = ( false !== $existing_scheduled_at ) ? (int) $existing_scheduled_at : 0;

		$needs_correction = false;
		$target_next_run  = $next_run_at;

		if ( $computed_next > ( $now + HOUR_IN_SECONDS ) ) {
			if ( $next_run_at <= ( $now + HOUR_IN_SECONDS ) || abs( $next_run_at - $computed_next ) > 60 ) {
				$needs_correction = true;
				$target_next_run  = $computed_next;
			}
		}

		if ( ! $needs_correction && $existing_scheduled_at > 0 && $existing_scheduled_at <= $now && $computed_next > ( $now + HOUR_IN_SECONDS ) ) {
			$needs_correction = true;
			$target_next_run  = $computed_next;
		}

		if ( ! $needs_correction ) {
			return;
		}

		$store->set_next_run_at( $policy_id, $target_next_run );
		$this->schedule_policy_event( $policy_id, $target_next_run );
		$this->log_policy_run_guardrail(
			$policy_id,
			'schedule_corrected_after_success',
			array(
				'previous_next_run_at' => $next_run_at,
				'corrected_next_run_at' => $target_next_run,
				'existing_scheduled_at' => $existing_scheduled_at,
			)
		);
	}

	/**
	 * Delete one local backup for policy retention.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @param string $filename  Backup filename.
	 * @return true|WP_Error
	 */
	private function dispatch_policy_delete_backup_request( $policy_id, $filename ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		$filename  = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) || '' === $filename ) {
			return new WP_Error( 'asenha_policy_delete_invalid', __( 'Invalid policy delete request.', 'admin-site-enhancements' ) );
		}

		$deleted = $this->delete_backup_local_internal( $filename );
		if ( is_wp_error( $deleted ) ) {
			return new WP_Error( 'asenha_policy_delete_failed', $deleted->get_error_message(), $deleted->get_error_data() );
		}

		return true;
	}

	/**
	 * Delete one remote backup for policy retention.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id    Policy ID.
	 * @param string $filename     Backup filename.
	 * @param string $location_id  Remote location ID.
	 * @return true|WP_Error
	 */
	private function dispatch_policy_delete_backup_from_location_request( $policy_id, $filename, $location_id ) {
		$policy_id   = sanitize_text_field( (string) $policy_id );
		$filename    = $this->sanitize_backup_filename_basename( (string) $filename );
		$location_id = sanitize_text_field( (string) $location_id );

		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) || '' === $filename || '' === $location_id || 'local' === $location_id ) {
			return new WP_Error( 'asenha_policy_remote_delete_invalid', __( 'Invalid remote policy delete request.', 'admin-site-enhancements' ) );
		}

		$deleted = $this->delete_backup_from_location_internal( $filename, $location_id );
		if ( is_wp_error( $deleted ) ) {
			return new WP_Error( 'asenha_policy_remote_delete_failed', $deleted->get_error_message(), $deleted->get_error_data() );
		}

		return true;
	}

	/**
	 * Get policy-owned backup entries across all locations.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function get_policy_owned_entries( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return array();
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return array();
		}

		$index   = new ASENHA_Site_Backup_Archives_Index();
		$backups = $index->get_backups();
		$entries = array();

		foreach ( (array) $backups as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
				continue;
			}

			$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
			if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
				continue;
			}

			$locations_raw = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
			$locations     = array();
			foreach ( $locations_raw as $entry_location_id => $present ) {
				$entry_location_id = sanitize_text_field( (string) $entry_location_id );
				if ( '' === $entry_location_id || empty( $present ) ) {
					continue;
				}
				$locations[] = $entry_location_id;
			}
			$locations = array_values( array_unique( array_filter( $locations ) ) );
			if ( empty( $locations ) ) {
				continue;
			}

			$type_meta      = $this->helper->get_backup_type_from_filename( $filename );
			$backup_method  = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			if ( '' === $backup_method ) {
				$backup_method = ( is_array( $type_meta ) && ! empty( $type_meta['is_incremental'] ) ) ? 'incremental' : 'baseline';
			}

			$entries[] = array(
				'filename'      => $filename,
				'created_at'    => isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0,
				'size'          => isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0,
				'backup_method' => $backup_method,
				'chain_id'      => isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '',
				'base_filename' => isset( $meta['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '',
				'locations'     => $locations,
			);
		}

		return $entries;
	}

	/**
	 * Get policy-owned local backup entries.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function get_policy_owned_local_entries( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return array();
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return array();
		}

		$index = new ASENHA_Site_Backup_Archives_Index();
		$backups = $index->get_backups();
		$entries = array();

		foreach ( (array) $backups as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
				continue;
			}

			$entry_policy_id = isset( $meta['policy_id'] ) ? sanitize_text_field( (string) $meta['policy_id'] ) : '';
			if ( '' === $entry_policy_id || $entry_policy_id !== $policy_id ) {
				continue;
			}

			$locations = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
			if ( empty( $locations['local'] ) ) {
				continue;
			}

			$type_meta = $this->helper->get_backup_type_from_filename( $filename );
			$backup_method = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
			if ( '' === $backup_method ) {
				$backup_method = ( is_array( $type_meta ) && ! empty( $type_meta['is_incremental'] ) ) ? 'incremental' : 'baseline';
			}

			$entries[] = array(
				'filename'       => $filename,
				'created_at'     => isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0,
				'size'           => isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0,
				'backup_method'  => $backup_method,
				'chain_id'       => isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '',
				'base_filename'  => isset( $meta['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '',
			);
		}

		return $entries;
	}

	/**
	 * Build chain map for policy-owned entries.
	 *
	 * @since 8.7.0
	 *
	 * @param array<int,array<string,mixed>> $entries Entries.
	 * @return array<int,array<string,mixed>>
	 */
	private function get_policy_chain_map( $entries ) {
		$entries = is_array( $entries ) ? $entries : array();
		$chains = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['filename'] ) ) {
				continue;
			}

			$filename = $this->sanitize_backup_filename_basename( (string) $entry['filename'] );
			if ( '' === $filename ) {
				continue;
			}

			$chain_id = isset( $entry['chain_id'] ) ? sanitize_text_field( (string) $entry['chain_id'] ) : '';
			$base_filename = isset( $entry['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $entry['base_filename'] ) : '';
			$backup_method = isset( $entry['backup_method'] ) ? sanitize_key( (string) $entry['backup_method'] ) : 'baseline';

			$chain_key = '';
			if ( '' !== $chain_id ) {
				$chain_key = 'cid:' . $chain_id;
			} elseif ( '' !== $base_filename ) {
				$chain_key = 'base:' . $base_filename;
			} elseif ( 'incremental' === $backup_method ) {
				$chain_key = 'inc:' . $filename;
			} else {
				$chain_key = 'base:' . $filename;
			}

			if ( ! isset( $chains[ $chain_key ] ) || ! is_array( $chains[ $chain_key ] ) ) {
				$chains[ $chain_key ] = array(
					'key'       => $chain_key,
					'baseline'  => '',
					'entries'   => array(),
					'latest_at' => 0,
				);
			}

			$chains[ $chain_key ]['entries'][] = $entry;
			if ( 'baseline' === $backup_method && empty( $chains[ $chain_key ]['baseline'] ) ) {
				$chains[ $chain_key ]['baseline'] = $filename;
			}

			$created_at = isset( $entry['created_at'] ) ? (int) $entry['created_at'] : 0;
			if ( $created_at > (int) $chains[ $chain_key ]['latest_at'] ) {
				$chains[ $chain_key ]['latest_at'] = $created_at;
			}
		}

		foreach ( $chains as $chain_key => $chain ) {
			if ( ! is_array( $chain ) ) {
				continue;
			}
			if ( empty( $chain['baseline'] ) && ! empty( $chain['entries'] ) && is_array( $chain['entries'] ) ) {
				usort(
					$chain['entries'],
					function ( $a, $b ) {
						$am = isset( $a['created_at'] ) ? (int) $a['created_at'] : 0;
						$bm = isset( $b['created_at'] ) ? (int) $b['created_at'] : 0;
						return $am - $bm;
					}
				);
				$first = reset( $chain['entries'] );
				if ( is_array( $first ) && ! empty( $first['filename'] ) ) {
					$chain['baseline'] = $this->sanitize_backup_filename_basename( (string) $first['filename'] );
				}
			}
			$chains[ $chain_key ] = $chain;
		}

		$list = array_values( $chains );
		usort(
			$list,
			function ( $a, $b ) {
				$am = isset( $a['latest_at'] ) ? (int) $a['latest_at'] : 0;
				$bm = isset( $b['latest_at'] ) ? (int) $b['latest_at'] : 0;
				return $bm - $am;
			}
		);

		return $list;
	}

	/**
	 * Build list of delete targets by retention rules.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<int,string>
	 */
	private function get_policy_retention_delete_targets( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return array();
		}

		$entries = $this->get_policy_owned_entries( $policy_id );
		if ( empty( $entries ) ) {
			return array();
		}

		$chains = $this->get_policy_chain_map( $entries );
		if ( empty( $chains ) ) {
			return array();
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return array();
		}

		$retention_profile = $this->get_policy_retention_profile( $policy, $store );
		if ( empty( $retention_profile['available'] ) ) {
			return array();
		}
		if ( ! empty( $retention_profile['is_unbounded'] ) ) {
			return array();
		}

		$retained_chain_count = isset( $retention_profile['retained_chain_count'] ) ? max( 1, (int) $retention_profile['retained_chain_count'] ) : 1;
		$delete_targets = array();
		$idx = 0;
		foreach ( $chains as $chain ) {
			if ( ! is_array( $chain ) ) {
				continue;
			}
			$idx++;
			if ( $idx <= $retained_chain_count ) {
				continue;
			}

			$baseline = isset( $chain['baseline'] ) ? $this->sanitize_backup_filename_basename( (string) $chain['baseline'] ) : '';
			if ( '' !== $baseline ) {
				$delete_targets[] = $baseline;
				continue;
			}
			$entries_in_chain = isset( $chain['entries'] ) && is_array( $chain['entries'] ) ? $chain['entries'] : array();
			foreach ( $entries_in_chain as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['filename'] ) ) {
					continue;
				}
				$delete_targets[] = $this->sanitize_backup_filename_basename( (string) $entry['filename'] );
			}
		}

		return array_values( array_unique( array_filter( $delete_targets ) ) );
	}

	/**
	 * Best-effort storage-pressure pruning for a policy.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $policy   Policy.
	 * @param string              $run_type Planned run type.
	 * @return true|WP_Error
	 */
	private function maybe_prune_policy_backups_for_storage( $policy, $run_type ) {
		$policy   = is_array( $policy ) ? $policy : array();
		$run_type = sanitize_key( (string) $run_type );
		$policy_id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return true;
		}

		$locations = isset( $policy['locations'] ) && is_array( $policy['locations'] ) ? $policy['locations'] : array();
		$local_enabled = ! empty( $locations['local_enabled'] );
		if ( ! $local_enabled ) {
			return true;
		}

		$estimate = $this->estimate_policy_storage_requirement( $policy );
		$needed_bytes = 0;
		if ( 'incremental' === $run_type && ! empty( $estimate['incremental_sample_bytes'] ) ) {
			$needed_bytes = max( 1, (int) $estimate['incremental_sample_bytes'] );
		} elseif ( ! empty( $estimate['baseline_sample_bytes'] ) ) {
			$needed_bytes = max( 1, (int) $estimate['baseline_sample_bytes'] );
		}
		if ( $needed_bytes <= 0 ) {
			return true;
		}

		$available = 0;
		if ( class_exists( 'ASENHA_Site_Backup_Storage_Local' ) ) {
			$storage_local = new ASENHA_Site_Backup_Storage_Local();
			$usage = $storage_local->get_usage();
			if ( is_array( $usage ) && isset( $usage['available'] ) ) {
				$available = max( 0, (int) $usage['available'] );
			}
		}
		if ( $available <= 0 ) {
			return true;
		}
		if ( $available >= $needed_bytes ) {
			return true;
		}

		$entries = $this->get_policy_owned_local_entries( $policy_id );
		$chains  = $this->get_policy_chain_map( $entries );
		if ( empty( $chains ) ) {
			return new WP_Error( 'asenha_policy_storage_full', __( 'Local storage is full and no old policy backups are available for pruning.', 'admin-site-enhancements' ) );
		}

		// Oldest first.
		usort(
			$chains,
			function ( $a, $b ) {
				$am = isset( $a['latest_at'] ) ? (int) $a['latest_at'] : 0;
				$bm = isset( $b['latest_at'] ) ? (int) $b['latest_at'] : 0;
				return $am - $bm;
			}
		);

		foreach ( $chains as $chain ) {
			if ( $available >= $needed_bytes ) {
				break;
			}
			if ( ! is_array( $chain ) ) {
				continue;
			}

			$target = isset( $chain['baseline'] ) ? $this->sanitize_backup_filename_basename( (string) $chain['baseline'] ) : '';
			if ( '' === $target ) {
				$entries_in_chain = isset( $chain['entries'] ) && is_array( $chain['entries'] ) ? $chain['entries'] : array();
				$first_entry = reset( $entries_in_chain );
				if ( is_array( $first_entry ) && ! empty( $first_entry['filename'] ) ) {
					$target = $this->sanitize_backup_filename_basename( (string) $first_entry['filename'] );
				}
			}
			if ( '' === $target ) {
				continue;
			}

			$deleted = $this->dispatch_policy_delete_backup_request( $policy_id, $target );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}

			if ( class_exists( 'ASENHA_Site_Backup_Storage_Local' ) ) {
				$storage_local = new ASENHA_Site_Backup_Storage_Local();
				$usage = $storage_local->get_usage();
				if ( is_array( $usage ) && isset( $usage['available'] ) ) {
					$available = max( 0, (int) $usage['available'] );
				}
			}
		}

		if ( $available < $needed_bytes ) {
			return new WP_Error( 'asenha_policy_storage_still_full', __( 'Local storage is still insufficient after pruning old policy backups.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Enforce retention for a policy.
	 *
	 * @since 8.7.0
	 *
	 * @param string $policy_id Policy ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function enforce_policy_retention( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id || ! wp_is_uuid( $policy_id ) ) {
			return new WP_Error( 'asenha_invalid_policy_id', __( 'Invalid policy ID.', 'admin-site-enhancements' ) );
		}

		$store = $this->get_policy_store();
		if ( false === $store ) {
			return new WP_Error( 'asenha_policy_store_unavailable', __( 'Policy storage is not available.', 'admin-site-enhancements' ) );
		}

		$policy = $store->get_policy( $policy_id );
		if ( false === $policy || ! is_array( $policy ) ) {
			$this->clear_policy_schedule( $policy_id );
			return new WP_Error( 'asenha_policy_not_found', __( 'Policy not found.', 'admin-site-enhancements' ) );
		}

		$entries = $this->get_policy_owned_entries( $policy_id );
		$locations_by_filename = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['filename'] ) ) {
				continue;
			}
			$entry_filename = $this->sanitize_backup_filename_basename( (string) $entry['filename'] );
			if ( '' === $entry_filename ) {
				continue;
			}
			$entry_locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
			$entry_locations = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_text_field', $entry_locations )
					)
				)
			);
			if ( empty( $entry_locations ) ) {
				continue;
			}
			$locations_by_filename[ $entry_filename ] = $entry_locations;
		}

		$targets = $this->get_policy_retention_delete_targets( $policy );
		$deleted = array();
		$deleted_by_location = array();
		$failed_deletions    = array();

		foreach ( $targets as $target ) {
			$target = $this->sanitize_backup_filename_basename( (string) $target );
			if ( '' === $target ) {
				continue;
			}

			$target_locations = isset( $locations_by_filename[ $target ] ) && is_array( $locations_by_filename[ $target ] )
				? $locations_by_filename[ $target ]
				: array( 'local' );

			$target_deleted = false;
			foreach ( $target_locations as $location_id ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' === $location_id ) {
					continue;
				}

				if ( 'local' === $location_id ) {
					$result = $this->dispatch_policy_delete_backup_request( $policy_id, $target );
				} else {
					$result = $this->dispatch_policy_delete_backup_from_location_request( $policy_id, $target, $location_id );
				}

				if ( is_wp_error( $result ) ) {
					$failed_deletions[] = array(
						'filename'      => $target,
						'location_id'   => $location_id,
						'error_code'    => sanitize_key( (string) $result->get_error_code() ),
						'error_message' => sanitize_text_field( (string) $result->get_error_message() ),
					);
					continue;
				}

				if ( ! isset( $deleted_by_location[ $location_id ] ) || ! is_array( $deleted_by_location[ $location_id ] ) ) {
					$deleted_by_location[ $location_id ] = array();
				}
				$deleted_by_location[ $location_id ][] = $target;
				$target_deleted = true;
			}

			if ( $target_deleted ) {
				$deleted[] = $target;
			}
		}

		foreach ( $deleted_by_location as $location_id => $filenames ) {
			$deleted_by_location[ $location_id ] = array_values( array_unique( array_filter( $filenames ) ) );
		}

		if ( ! empty( $failed_deletions ) ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'backup',
				'warning',
				__( 'Policy retention enforcement completed with partial failures.', 'admin-site-enhancements' ),
				array(
					'policy_id'        => $policy_id,
					'targets'          => array_values( array_unique( array_filter( $targets ) ) ),
					'failed_deletions' => $failed_deletions,
				)
			);
		}

		return array(
			'policy_id'           => $policy_id,
			'deleted_filenames'   => array_values( array_unique( array_filter( $deleted ) ) ),
			'deleted_by_location' => $deleted_by_location,
			'failed_deletions'    => $failed_deletions,
		);
	}

	/**
	 * AJAX: Get database tables list (for template UI).
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_db_tables_list() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		global $wpdb;
		$db_handler = new ASENHA_Site_Backup_DB_Handler();
		$tables     = $db_handler->get_tables();

		$list = array();
		foreach ( (array) $tables as $full ) {
			$full = (string) $full;
			if ( '' === $full ) {
				continue;
			}
			$key = $full;
			if ( '' !== $wpdb->prefix && 0 === strpos( $full, $wpdb->prefix ) ) {
				$key = substr( $full, strlen( $wpdb->prefix ) );
			}
			$list[] = array(
				'key'  => $key,
				'full' => $full,
			);
		}

		usort( $list, function( $a, $b ) {
			$ak = isset( $a['key'] ) ? (string) $a['key'] : '';
			$bk = isset( $b['key'] ) ? (string) $b['key'] : '';
			return strcasecmp( $ak, $bk );
		} );

		wp_send_json_success( array(
			'db_prefix' => isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '',
			'tables'    => $list,
		) );
	}

	/**
	 * AJAX: List children under wp-content for the template tree browser.
	 *
	 * @since 8.7.0
	 */
	public function ajax_list_wp_content_children() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$rel_dir = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$offset  = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit   = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 200;
		$limit   = max( 1, min( 500, $limit ) );

		$templates = new ASENHA_Site_Backup_Templates();
		$rel_dir   = $templates->normalize_wp_content_rel_path( $rel_dir );
		$rel_dir   = trim( (string) $rel_dir, '/' );

		$base_real = realpath( WP_CONTENT_DIR );
		if ( false === $base_real ) {
			wp_send_json_error( array( 'message' => __( 'wp-content directory not found.', 'admin-site-enhancements' ) ) );
		}
		$base_real = rtrim( wp_normalize_path( $base_real ), '/' );

		$abs = $base_real;
		if ( '' !== $rel_dir ) {
			$abs = $base_real . '/' . $rel_dir;
		}
		$abs_real = realpath( $abs );
		if ( false === $abs_real ) {
			wp_send_json_error( array( 'message' => __( 'Directory not found.', 'admin-site-enhancements' ) ) );
		}
		$abs_real = rtrim( wp_normalize_path( $abs_real ), '/' );
		if ( 0 !== strpos( $abs_real, $base_real ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid directory.', 'admin-site-enhancements' ) ) );
		}

		$file_handler         = new ASENHA_Site_Backup_File_Handler();
		$excluded_dirs        = array_map( 'strtolower', (array) $file_handler->get_excluded_directories() );
		$excluded_basenames   = (array) $file_handler->get_excluded_files();
		$backup_dir_prefix    = $this->helper->get_backup_dir_prefix();

		$dirs  = array();
		$files = array();

		try {
			$it = new DirectoryIterator( $abs_real );
			foreach ( $it as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}

				$name = $entry->getFilename();
				if ( '' === $name ) {
					continue;
				}

				// Exclude hidden entries from tree (they are always excluded in backups anyway).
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

				$always_excluded = false;
				$reason          = '';

				if ( $is_dir ) {
					$lower = strtolower( $name );
					if ( 'cache' === $lower ) {
						if ( ASENHA_Site_Backup_File_Handler::is_reserved_wp_content_cache_tree_path( $child_rel ) ) {
							$always_excluded = true;
							$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
						}
					} elseif ( 'upgrade' === $lower ) {
						if ( ASENHA_Site_Backup_File_Handler::is_reserved_wp_content_upgrade_tree_path( $child_rel ) ) {
							$always_excluded = true;
							$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
						}
					} elseif ( in_array( $lower, $excluded_dirs, true ) ) {
						$always_excluded = true;
						$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
					}
					if ( '' !== $backup_dir_prefix && 0 === strpos( $lower, strtolower( $backup_dir_prefix ) ) ) {
						$always_excluded = true;
						$reason          = __( 'Backups directory is always excluded.', 'admin-site-enhancements' );
					}
				} elseif ( $is_file ) {
					if ( in_array( $name, $excluded_basenames, true ) ) {
						$always_excluded = true;
						$reason          = __( 'Always excluded by backup rules.', 'admin-site-enhancements' );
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
					$item['has_children'] = true; // Best-effort; JS will lazy-load.
					$dirs[] = $item;
				} else {
					$item['has_children'] = false;
					$files[] = $item;
				}
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		usort( $dirs, function( $a, $b ) {
			return strcasecmp( (string) $a['name'], (string) $b['name'] );
		} );
		usort( $files, function( $a, $b ) {
			return strcasecmp( (string) $a['name'], (string) $b['name'] );
		} );

		$all   = array_merge( $dirs, $files );
		$total = count( $all );
		$slice = array_slice( $all, $offset, $limit );
		$next  = $offset + count( $slice );

		wp_send_json_success( array(
			'path'     => $rel_dir,
			'offset'   => $offset,
			'limit'    => $limit,
			'total'    => $total,
			'has_more' => $next < $total,
			'items'    => $slice,
		) );
	}

	/**
	 * AJAX: Scan wp-content and compute per-template included/excluded counts.
	 *
	 * Performs a fresh scan of WP_CONTENT_DIR and counts folders/files that would be
	 * included for each template based on its excluded wp-content paths.
	 *
	 * System exclusions match the backup rules (dotfiles, excluded basenames/dirs, backups dir prefix).
	 *
	 * @since 8.7.0
	 */
	public function ajax_scan_wp_content_for_templates() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$raw_templates = isset( $_POST['templates'] ) ? wp_unslash( $_POST['templates'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$decoded       = json_decode( (string) $raw_templates, true );

		if ( empty( $decoded ) || ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid templates payload.', 'admin-site-enhancements' ) ) );
		}

		$templates_store = new ASENHA_Site_Backup_Templates();
		$template_rules  = array();

		foreach ( $decoded as $tpl ) {
			if ( ! is_array( $tpl ) ) {
				continue;
			}

			$id = isset( $tpl['id'] ) ? sanitize_text_field( (string) $tpl['id'] ) : '';
			if ( '' === $id ) {
				continue;
			}

			$type = isset( $tpl['type'] ) ? sanitize_text_field( (string) $tpl['type'] ) : 'full';
			if ( ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
				$type = 'full';
			}

			$pattern = isset( $tpl['pattern'] ) ? sanitize_text_field( (string) $tpl['pattern'] ) : 'exclude';
			if ( ! in_array( $pattern, array( 'exclude', 'include' ), true ) ) {
				$pattern = 'exclude';
			}

			$excluded_paths = array();
			if ( isset( $tpl['excluded_wp_content_paths'] ) && is_array( $tpl['excluded_wp_content_paths'] ) ) {
				foreach ( $tpl['excluded_wp_content_paths'] as $p ) {
					$norm = $templates_store->normalize_wp_content_rel_path( (string) $p );
					if ( '' !== $norm ) {
						$excluded_paths[] = $norm;
					}
				}
			}

			$excluded_dir_prefixes = array();
			$excluded_files        = array();
			$included_dir_prefixes = array();
			$included_files        = array();
			$included_traversal_dirs = array();

			foreach ( array_values( array_unique( $excluded_paths ) ) as $p ) {
				$p = (string) $p;
				if ( '' === $p ) {
					continue;
				}
				// Directory prefixes are stored with trailing slash.
				if ( '/' === substr( $p, -1 ) ) {
					if ( 'include' === $pattern ) {
						$included_dir_prefixes[] = $p;

						// Add ancestors for traversal (e.g. 'plugins/foo/' => 'plugins/').
						$trimmed = trim( $p, '/' );
						if ( '' !== $trimmed ) {
							$parts = explode( '/', $trimmed );
							$acc   = '';
							foreach ( $parts as $part ) {
								$acc = ( '' === $acc ) ? $part : $acc . '/' . $part;
								$included_traversal_dirs[ $acc . '/' ] = true;
							}
						}
					} else {
						$excluded_dir_prefixes[] = $p;
					}
					continue;
				}
				if ( 'include' === $pattern ) {
					$included_files[ $p ] = true;

					// Add parent directories for traversal.
					$parent = dirname( $p );
					if ( '.' !== $parent && '' !== $parent ) {
						$parent = str_replace( '\\', '/', $parent );
						$parent = trim( $parent, '/' );
						if ( '' !== $parent ) {
							$parts = explode( '/', $parent );
							$acc   = '';
							foreach ( $parts as $part ) {
								$acc = ( '' === $acc ) ? $part : $acc . '/' . $part;
								$included_traversal_dirs[ $acc . '/' ] = true;
							}
						}
					}
				} else {
					$excluded_files[ $p ] = true;
				}
			}

			$template_rules[ $id ] = array(
				'type'                 => $type,
				'pattern'              => $pattern,
				'excluded_dir_prefixes' => array_values( array_unique( $excluded_dir_prefixes ) ),
				'excluded_files'        => $excluded_files,
				'included_dir_prefixes' => array_values( array_unique( $included_dir_prefixes ) ),
				'included_files'        => $included_files,
				'included_traversal_dirs' => $included_traversal_dirs,
			);
		}

		if ( empty( $template_rules ) ) {
			wp_send_json_success(
				array(
					'totals'      => array( 'dirs' => 0, 'files' => 0 ),
					'by_template' => array(),
				)
			);
		}

		$base_real = realpath( WP_CONTENT_DIR );
		if ( false === $base_real ) {
			wp_send_json_error( array( 'message' => __( 'wp-content directory not found.', 'admin-site-enhancements' ) ) );
		}
		$base_real = rtrim( wp_normalize_path( (string) $base_real ), '/' );

		$file_handler       = new ASENHA_Site_Backup_File_Handler();
		$excluded_dirs      = array_values(
			array_filter(
				array_map( 'strtolower', (array) $file_handler->get_excluded_directories() ),
				function( $dir ) {
					return 'uploads' !== (string) $dir;
				}
			)
		);
		$excluded_basenames = (array) $file_handler->get_excluded_files();
		$backup_dir_prefix  = (string) $this->helper->get_backup_dir_prefix();

		$totals = array(
			'dirs'  => 0,
			'files' => 0,
		);

		$by_template = array();
		foreach ( $template_rules as $template_id => $rules ) {
			$by_template[ $template_id ] = array(
				'included_dirs'  => 0,
				'included_files' => 0,
				'excluded_dirs'  => 0,
				'excluded_files' => 0,
			);
		}

		$should_skip_system = function( $entry ) use ( $excluded_dirs, $excluded_basenames, $backup_dir_prefix, $base_real ) {
			if ( ! $entry instanceof SplFileInfo ) {
				return true;
			}

			// Avoid scanning symlinks.
			if ( method_exists( $entry, 'isLink' ) && $entry->isLink() ) {
				return true;
			}

			$name = $entry->getFilename();
			if ( '' === $name ) {
				return true;
			}

			// Hidden entries are always excluded (dotfiles / dotdirs).
			if ( 0 === strpos( $name, '.' ) ) {
				return true;
			}

			if ( $entry->isDir() ) {
				$lower = strtolower( $name );
				if ( 'cache' === $lower ) {
					$pathname = wp_normalize_path( (string) $entry->getPathname() );
					$prefix   = $base_real . '/';
					if ( 0 === strpos( $pathname, $prefix ) ) {
						$rel_skip = ltrim( substr( $pathname, strlen( $base_real ) ), '/' );
						$rel_skip = str_replace( '\\', '/', $rel_skip );
						if ( ASENHA_Site_Backup_File_Handler::is_reserved_wp_content_cache_tree_path( $rel_skip ) ) {
							return true;
						}
					}
					return false;
				}
				if ( 'upgrade' === $lower ) {
					$pathname = wp_normalize_path( (string) $entry->getPathname() );
					$prefix   = $base_real . '/';
					if ( 0 === strpos( $pathname, $prefix ) ) {
						$rel_skip = ltrim( substr( $pathname, strlen( $base_real ) ), '/' );
						$rel_skip = str_replace( '\\', '/', $rel_skip );
						if ( ASENHA_Site_Backup_File_Handler::is_reserved_wp_content_upgrade_tree_path( $rel_skip ) ) {
							return true;
						}
					}
					return false;
				}
				if ( in_array( $lower, $excluded_dirs, true ) ) {
					return true;
				}
				if ( '' !== $backup_dir_prefix && 0 === strpos( $lower, strtolower( $backup_dir_prefix ) ) ) {
					return true;
				}
				return false;
			}

			if ( $entry->isFile() ) {
				if ( in_array( $name, $excluded_basenames, true ) ) {
					return true;
				}
				return false;
			}

			return true;
		};

		$is_excluded_for_template = function( $template_id, $rel_path, $is_dir ) use ( $template_rules ) {
			if ( '' === $template_id || '' === $rel_path || empty( $template_rules[ $template_id ] ) ) {
				return false;
			}

			$rules = $template_rules[ $template_id ];
			$rel   = (string) $rel_path;
			$rel   = str_replace( '\\', '/', $rel );

			$pattern = isset( $rules['pattern'] ) ? (string) $rules['pattern'] : 'exclude';
			if ( 'include' === $pattern ) {
				// Include-only mode: anything not selected is considered excluded.
				if ( $is_dir ) {
					$dir_rel = rtrim( $rel, '/' ) . '/';

					// Allow traversal through ancestors of included paths.
					if ( isset( $rules['included_traversal_dirs'][ $dir_rel ] ) ) {
						return false;
					}

					// Included directory subtree.
					foreach ( (array) $rules['included_dir_prefixes'] as $prefix ) {
						$prefix = (string) $prefix;
						if ( '' === $prefix ) {
							continue;
						}
						if ( 0 === strpos( $dir_rel, $prefix ) ) {
							return false;
						}
					}

					return true;
				}

				// File: exact match or within included directory prefix.
				if ( isset( $rules['included_files'][ $rel ] ) ) {
					return false;
				}
				foreach ( (array) $rules['included_dir_prefixes'] as $prefix ) {
					$prefix = (string) $prefix;
					if ( '' === $prefix ) {
						continue;
					}
					if ( 0 === strpos( $rel, $prefix ) ) {
						return false;
					}
				}

				return true;
			}

			if ( $is_dir ) {
				$dir_rel = rtrim( $rel, '/' ) . '/';
				foreach ( (array) $rules['excluded_dir_prefixes'] as $prefix ) {
					$prefix = (string) $prefix;
					if ( '' === $prefix ) {
						continue;
					}
					if ( 0 === strpos( $dir_rel, $prefix ) ) {
						return true;
					}
				}
				return false;
			}

			// File: exact match or within excluded directory prefix.
			if ( isset( $rules['excluded_files'][ $rel ] ) ) {
				return true;
			}
			foreach ( (array) $rules['excluded_dir_prefixes'] as $prefix ) {
				$prefix = (string) $prefix;
				if ( '' === $prefix ) {
					continue;
				}
				if ( 0 === strpos( $rel, $prefix ) ) {
					return true;
				}
			}

			return false;
		};

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $base_real, RecursiveDirectoryIterator::SKIP_DOTS ),
					function( $current ) use ( $should_skip_system ) {
						return ! $should_skip_system( $current );
					}
				),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $entry ) {
				if ( ! $entry instanceof SplFileInfo ) {
					continue;
				}
				if ( ! $entry->isDir() && ! $entry->isFile() ) {
					continue;
				}

				// Relative path inside wp-content.
				$rel = (string) $iterator->getSubPathName();
				$rel = str_replace( '\\', '/', $rel );
				$rel = ltrim( $rel, '/' );
				if ( '' === $rel ) {
					continue;
				}

				if ( $entry->isDir() ) {
					$totals['dirs']++;
				} else {
					$totals['files']++;
				}

				foreach ( array_keys( $template_rules ) as $template_id ) {
					$is_dir    = $entry->isDir();
					$excluded  = $is_excluded_for_template( $template_id, $rel, $is_dir );

					if ( $is_dir ) {
						if ( $excluded ) {
							$by_template[ $template_id ]['excluded_dirs']++;
						} else {
							$by_template[ $template_id ]['included_dirs']++;
						}
					} else {
						if ( $excluded ) {
							$by_template[ $template_id ]['excluded_files']++;
						} else {
							$by_template[ $template_id ]['included_files']++;
						}
					}
				}
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		wp_send_json_success(
			array(
				'totals'      => $totals,
				'by_template' => $by_template,
			)
		);
	}

	/**
	 * AJAX: Get backup locations settings.
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_backup_locations() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$local_path = (string) $this->helper->get_backup_directory();
		$local_path = wp_normalize_path( $local_path );

		$locations = class_exists( 'ASENHA_Site_Backup_Locations' ) ? new ASENHA_Site_Backup_Locations() : null;
		$index     = class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ? new ASENHA_Site_Backup_Archives_Index() : null;

		$locations_safe  = is_object( $locations ) ? $locations->get_locations_safe() : array( 'version' => 2, 'local' => array( 'id' => 'local', 'enabled' => true ), 'remotes' => array() );
		$counts          = array();
		if ( is_object( $index ) ) {
			$index->ensure_seeded_from_local( $this->helper );
			$counts = $index->get_location_counts();
		}
		$can_delete      = array();

		$can_delete['local'] = false;
		if ( isset( $locations_safe['remotes'] ) && is_array( $locations_safe['remotes'] ) && is_object( $index ) ) {
			foreach ( $locations_safe['remotes'] as $remote ) {
				if ( ! is_array( $remote ) || empty( $remote['id'] ) ) {
					continue;
				}
				$rid = sanitize_text_field( (string) $remote['id'] );
				if ( '' === $rid ) {
					continue;
				}
				$can_delete[ $rid ] = $index->can_delete_location( $rid );
			}
		}

		// Back-compat: expose the first SFTP remote as `sftp` (old UI).
		$sftp = array();
		$sftp_location_id = '';
		if ( is_object( $locations ) && isset( $locations_safe['remotes'] ) && is_array( $locations_safe['remotes'] ) ) {
			foreach ( $locations_safe['remotes'] as $remote ) {
				$type = isset( $remote['type'] ) ? (string) $remote['type'] : '';
				$rid  = isset( $remote['id'] ) ? (string) $remote['id'] : '';
				if ( 'sftp' === $type && '' !== $rid ) {
					$sftp_location_id = $rid;
					if ( isset( $remote['config'] ) && is_array( $remote['config'] ) ) {
						$sftp = $remote['config'];
					}
					break;
				}
			}
		}

		wp_send_json_success(
			array(
				'local' => array(
					'path'     => $local_path,
					'writable' => (bool) $this->helper->is_backup_directory_writable(),
					'enabled'  => isset( $locations_safe['local']['enabled'] ) ? (bool) $locations_safe['local']['enabled'] : true,
				),
				'locations'       => $locations_safe,
				'location_counts' => $counts,
				'can_delete'      => $can_delete,
				'sftp'            => $sftp,
				'sftp_location_id'=> $sftp_location_id,
			)
		);
	}

	/**
	 * AJAX: Save SFTP location settings.
	 *
	 * @since 8.7.0
	 */
	public function ajax_save_sftp_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$host     = isset( $_POST['host'] ) ? sanitize_text_field( wp_unslash( $_POST['host'] ) ) : '';
		$port     = isset( $_POST['port'] ) ? absint( wp_unslash( $_POST['port'] ) ) : 22;
		$username = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
		$path     = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		// Password should not be sanitized as text; keep raw (after unslash) to preserve special characters.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_send_json_error( array( 'message' => __( 'Locations manager is not available.', 'admin-site-enhancements' ) ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		if ( '' === $location_id ) {
			// Back-compat: use the first SFTP remote or create one.
			$safe = $locations->get_locations_safe();
			if ( isset( $safe['remotes'] ) && is_array( $safe['remotes'] ) ) {
				foreach ( $safe['remotes'] as $remote ) {
					if ( is_array( $remote ) && 'sftp' === ( isset( $remote['type'] ) ? (string) $remote['type'] : '' ) && ! empty( $remote['id'] ) ) {
						$location_id = sanitize_text_field( (string) $remote['id'] );
						break;
					}
				}
			}
			if ( '' === $location_id ) {
				$created = $locations->create_remote_location(
					'sftp',
					'',
					array(
						'host'          => $host,
						'port'          => $port,
						'username'      => $username,
						'path'          => $path,
						'_password_raw' => $password,
					)
				);
				if ( is_wp_error( $created ) ) {
					wp_send_json_error( array( 'message' => $created->get_error_message() ) );
				}
				$location_id = isset( $created['id'] ) ? sanitize_text_field( (string) $created['id'] ) : '';
			}
		}

		$result = $locations->save_sftp_settings(
			$location_id,
			array(
				'host'     => $host,
				'port'     => $port,
				'username' => $username,
				'password' => $password,
				'path'     => $path,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'location_id' => $location_id,
				'sftp'        => $result,
			)
		);
	}

	/**
	 * AJAX: Create a new backup location (remote).
	 *
	 * @since 8.7.0
	 */
	public function ajax_create_backup_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_send_json_error( array( 'message' => __( 'Locations manager is not available.', 'admin-site-enhancements' ) ) );
		}

		$type  = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $title ) {
			wp_send_json_error( array( 'message' => __( 'Location title is required.', 'admin-site-enhancements' ) ) );
		}

		$config = array();
		if ( 'sftp' === $type ) {
			$config['host']     = isset( $_POST['host'] ) ? sanitize_text_field( wp_unslash( $_POST['host'] ) ) : '';
			$config['port']     = isset( $_POST['port'] ) ? absint( wp_unslash( $_POST['port'] ) ) : 22;
			$config['username'] = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
			$config['path']     = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$config['_password_raw'] = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		} elseif ( 'webdav' === $type ) {
			$config['base_url'] = isset( $_POST['base_url'] ) ? esc_url_raw( wp_unslash( $_POST['base_url'] ) ) : '';
			$config['username'] = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
			$config['path']     = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '/';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$config['_password_raw'] = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		} elseif ( 'wp_site' === $type ) {
			$storage_site_url = isset( $_POST['storage_site_url'] ) ? esc_url_raw( wp_unslash( $_POST['storage_site_url'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$secret_key       = isset( $_POST['secret_key'] ) ? (string) wp_unslash( $_POST['secret_key'] ) : '';
			if ( '' === $storage_site_url || '' === $secret_key ) {
				wp_send_json_error( array( 'message' => __( 'Storage site URL and secret key are required.', 'admin-site-enhancements' ) ) );
			}

			$config['storage_site_url']  = $storage_site_url;
			$config['storage_origin_id'] = '';
			$config['storage_base_url']  = '';
			$config['_secret_raw']       = $secret_key;
		} elseif ( 'google_drive' === $type ) {
			$config['client_id'] = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$config['_client_secret_raw'] = isset( $_POST['client_secret'] ) ? (string) wp_unslash( $_POST['client_secret'] ) : '';
		} elseif ( 'dropbox' === $type ) {
			$config['app_key'] = isset( $_POST['app_key'] ) ? sanitize_text_field( wp_unslash( $_POST['app_key'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$config['_app_secret_raw'] = isset( $_POST['app_secret'] ) ? (string) wp_unslash( $_POST['app_secret'] ) : '';
		} elseif ( 's3' === $type ) {
			$config['bucket']        = isset( $_POST['bucket'] ) ? sanitize_text_field( wp_unslash( $_POST['bucket'] ) ) : '';
			$config['region']        = isset( $_POST['region'] ) ? sanitize_text_field( wp_unslash( $_POST['region'] ) ) : '';
			$config['prefix']        = isset( $_POST['prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['prefix'] ) ) : '';
			$config['access_key_id'] = isset( $_POST['access_key_id'] ) ? sanitize_text_field( wp_unslash( $_POST['access_key_id'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$secret_access_key       = isset( $_POST['secret_access_key'] ) ? (string) wp_unslash( $_POST['secret_access_key'] ) : '';

			if ( '' === $config['bucket'] || '' === $config['access_key_id'] || '' === $secret_access_key ) {
				wp_send_json_error( array( 'message' => __( 'S3 bucket, access key ID and secret access key are required.', 'admin-site-enhancements' ) ) );
			}

			$config['_secret_access_key_raw'] = $secret_access_key;
		} elseif ( 's3_compatible' === $type ) {
			$config['endpoint_url']     = isset( $_POST['endpoint_url'] ) ? esc_url_raw( wp_unslash( $_POST['endpoint_url'] ) ) : '';
			$config['bucket']           = isset( $_POST['bucket'] ) ? sanitize_text_field( wp_unslash( $_POST['bucket'] ) ) : '';
			$config['region']           = isset( $_POST['region'] ) ? sanitize_text_field( wp_unslash( $_POST['region'] ) ) : '';
			$config['prefix']           = isset( $_POST['prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['prefix'] ) ) : '';
			$config['access_key_id']    = isset( $_POST['access_key_id'] ) ? sanitize_text_field( wp_unslash( $_POST['access_key_id'] ) ) : '';
			$config['force_path_style'] = ! empty( $_POST['force_path_style'] );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$secret_access_key          = isset( $_POST['secret_access_key'] ) ? (string) wp_unslash( $_POST['secret_access_key'] ) : '';

			if ( '' === $config['endpoint_url'] || '' === $config['bucket'] || '' === $config['access_key_id'] || '' === $secret_access_key ) {
				wp_send_json_error( array( 'message' => __( 'S3-compatible endpoint URL, bucket, access key ID and secret access key are required.', 'admin-site-enhancements' ) ) );
			}

			$config['_secret_access_key_raw'] = $secret_access_key;
		}

		// Reset connection status on save for testable location types.
		if ( in_array( $type, array( 's3', 's3_compatible', 'sftp', 'webdav', 'wp_site' ), true ) ) {
			$config['connection_state']      = 'not_tested';
			$config['connection_message']    = '';
			$config['connection_updated_at'] = time();
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$result    = $locations->create_remote_location( $type, $title, $config );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'location' => $result ) );
	}

	/**
	 * AJAX: Update an existing backup location (remote).
	 *
	 * @since 8.7.0
	 */
	public function ajax_update_backup_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_send_json_error( array( 'message' => __( 'Locations manager is not available.', 'admin-site-enhancements' ) ) );
		}

		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		if ( '' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'Location ID is required.', 'admin-site-enhancements' ) ) );
		}

		$updates = array();
		if ( isset( $_POST['title'] ) ) {
			$updates['title'] = sanitize_text_field( wp_unslash( $_POST['title'] ) );
		}
		if ( isset( $_POST['enabled'] ) ) {
			$updates['enabled'] = ! empty( $_POST['enabled'] );
		}

		$config_updates = array();
		$type           = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
		if ( 'sftp' === $type ) {
			if ( isset( $_POST['host'] ) ) {
				$config_updates['host'] = sanitize_text_field( wp_unslash( $_POST['host'] ) );
			}
			if ( isset( $_POST['port'] ) ) {
				$config_updates['port'] = absint( wp_unslash( $_POST['port'] ) );
			}
			if ( isset( $_POST['username'] ) ) {
				$config_updates['username'] = sanitize_text_field( wp_unslash( $_POST['username'] ) );
			}
			if ( isset( $_POST['path'] ) ) {
				$config_updates['path'] = sanitize_text_field( wp_unslash( $_POST['path'] ) );
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$config_updates['_password_raw'] = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		} elseif ( 'webdav' === $type ) {
			if ( isset( $_POST['base_url'] ) ) {
				$config_updates['base_url'] = esc_url_raw( wp_unslash( $_POST['base_url'] ) );
			}
			if ( isset( $_POST['username'] ) ) {
				$config_updates['username'] = sanitize_text_field( wp_unslash( $_POST['username'] ) );
			}
			if ( isset( $_POST['path'] ) ) {
				$config_updates['path'] = sanitize_text_field( wp_unslash( $_POST['path'] ) );
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$config_updates['_password_raw'] = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		} elseif ( 'wp_site' === $type ) {
			$locations_store = new ASENHA_Site_Backup_Locations();
			$existing        = $locations_store->get_remote_location( $location_id );
			$existing_cfg    = ( is_array( $existing ) && isset( $existing['config'] ) && is_array( $existing['config'] ) ) ? $existing['config'] : array();

			$storage_site_url = isset( $_POST['storage_site_url'] ) ? esc_url_raw( wp_unslash( $_POST['storage_site_url'] ) ) : '';
			if ( '' === $storage_site_url && isset( $existing_cfg['storage_site_url'] ) ) {
				$storage_site_url = esc_url_raw( (string) $existing_cfg['storage_site_url'] );
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$secret_key_input = isset( $_POST['secret_key'] ) ? (string) wp_unslash( $_POST['secret_key'] ) : '';
			$secret_for_save = $secret_key_input;
			if ( '' === $secret_for_save ) {
				$secret_for_save = $locations_store->get_wp_site_secret_plaintext( $location_id );
			}

			if ( '' === $storage_site_url ) {
				wp_send_json_error( array( 'message' => __( 'Storage site URL is required.', 'admin-site-enhancements' ) ) );
			}
			if ( '' === $secret_for_save ) {
				wp_send_json_error( array( 'message' => __( 'Secret key is required. Please re-enter and save it.', 'admin-site-enhancements' ) ) );
			}

			$config_updates['storage_site_url']  = $storage_site_url;
			$config_updates['storage_origin_id'] = '';
			$config_updates['storage_base_url']  = '';
			if ( '' !== $secret_key_input ) {
				$config_updates['_secret_raw'] = $secret_key_input;
			}
		} elseif ( 'google_drive' === $type ) {
			if ( isset( $_POST['client_id'] ) ) {
				$config_updates['client_id'] = sanitize_text_field( wp_unslash( $_POST['client_id'] ) );
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$client_secret_input = isset( $_POST['client_secret'] ) ? (string) wp_unslash( $_POST['client_secret'] ) : '';
			if ( '' !== $client_secret_input ) {
				$config_updates['_client_secret_raw'] = $client_secret_input;
			}
		} elseif ( 'dropbox' === $type ) {
			if ( isset( $_POST['app_key'] ) ) {
				$config_updates['app_key'] = sanitize_text_field( wp_unslash( $_POST['app_key'] ) );
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$app_secret_input = isset( $_POST['app_secret'] ) ? (string) wp_unslash( $_POST['app_secret'] ) : '';
			if ( '' !== $app_secret_input ) {
				$config_updates['_app_secret_raw'] = $app_secret_input;
			}
		} elseif ( 's3' === $type ) {
			if ( isset( $_POST['bucket'] ) ) {
				$config_updates['bucket'] = sanitize_text_field( wp_unslash( $_POST['bucket'] ) );
			}
			if ( isset( $_POST['region'] ) ) {
				$config_updates['region'] = sanitize_text_field( wp_unslash( $_POST['region'] ) );
			}
			if ( isset( $_POST['prefix'] ) ) {
				$config_updates['prefix'] = sanitize_text_field( wp_unslash( $_POST['prefix'] ) );
			}
			if ( isset( $_POST['access_key_id'] ) ) {
				$config_updates['access_key_id'] = sanitize_text_field( wp_unslash( $_POST['access_key_id'] ) );
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$secret_access_key_input = isset( $_POST['secret_access_key'] ) ? (string) wp_unslash( $_POST['secret_access_key'] ) : '';
			if ( '' !== $secret_access_key_input ) {
				$config_updates['_secret_access_key_raw'] = $secret_access_key_input;
			}
		} elseif ( 's3_compatible' === $type ) {
			if ( isset( $_POST['endpoint_url'] ) ) {
				$config_updates['endpoint_url'] = esc_url_raw( wp_unslash( $_POST['endpoint_url'] ) );
			}
			if ( isset( $_POST['bucket'] ) ) {
				$config_updates['bucket'] = sanitize_text_field( wp_unslash( $_POST['bucket'] ) );
			}
			if ( isset( $_POST['region'] ) ) {
				$config_updates['region'] = sanitize_text_field( wp_unslash( $_POST['region'] ) );
			}
			if ( isset( $_POST['prefix'] ) ) {
				$config_updates['prefix'] = sanitize_text_field( wp_unslash( $_POST['prefix'] ) );
			}
			if ( isset( $_POST['access_key_id'] ) ) {
				$config_updates['access_key_id'] = sanitize_text_field( wp_unslash( $_POST['access_key_id'] ) );
			}
			$config_updates['force_path_style'] = ! empty( $_POST['force_path_style'] );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$secret_access_key_input = isset( $_POST['secret_access_key'] ) ? (string) wp_unslash( $_POST['secret_access_key'] ) : '';
			if ( '' !== $secret_access_key_input ) {
				$config_updates['_secret_access_key_raw'] = $secret_access_key_input;
			}
		}

		// Reset connection status on save for testable location types.
		if ( in_array( $type, array( 's3', 's3_compatible', 'sftp', 'webdav', 'wp_site' ), true ) ) {
			$config_updates['connection_state']      = 'not_tested';
			$config_updates['connection_message']    = '';
			$config_updates['connection_updated_at'] = time();
		}
		if ( ! empty( $config_updates ) ) {
			$updates['config'] = $config_updates;
		}

		$locations = isset( $locations_store ) && ( $locations_store instanceof ASENHA_Site_Backup_Locations )
			? $locations_store
			: new ASENHA_Site_Backup_Locations();
		$result = $locations->update_remote_location( $location_id, $updates );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'location' => $result ) );
	}

	/**
	 * AJAX: Delete a backup location (remote).
	 *
	 * Removal/deletion is only allowed when the archive count for that location is 0,
	 * determined via bookkeeping (no remote scan).
	 *
	 * @since 8.7.0
	 */
	public function ajax_delete_backup_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			wp_send_json_error( array( 'message' => __( 'Locations manager is not available.', 'admin-site-enhancements' ) ) );
		}

		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		if ( '' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'Location ID is required.', 'admin-site-enhancements' ) ) );
		}
		if ( 'local' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'Local storage cannot be removed.', 'admin-site-enhancements' ) ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		$remote    = $locations->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) ) {
			wp_send_json_error( array( 'message' => __( 'Remote location not found.', 'admin-site-enhancements' ) ) );
		}
		$remote_type = isset( $remote['type'] ) ? (string) $remote['type'] : '';

		$index = new ASENHA_Site_Backup_Archives_Index();
		$index->ensure_seeded_from_local( $this->helper );
		if ( 'wp_site' === $remote_type ) {
			// WP-site locations can be removed even when archives are still indexed (do not delete remote files).
			$index->purge_location( $location_id );
		} elseif ( ! $index->can_delete_location( $location_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This location cannot be deleted because it still has backup archives stored there.', 'admin-site-enhancements' ) ) );
		}

		$result = $locations->delete_remote_location( $location_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'deleted' => true ) );
	}

	/**
	 * AJAX: Toggle enabled state for a backup location (local or remote).
	 *
	 * @since 8.7.0
	 */
	public function ajax_toggle_backup_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_send_json_error( array( 'message' => __( 'Locations manager is not available.', 'admin-site-enhancements' ) ) );
		}

		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		$enabled     = ! empty( $_POST['enabled'] );
		if ( '' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'Location ID is required.', 'admin-site-enhancements' ) ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		if ( 'local' === $location_id ) {
			$local = $locations->set_local_enabled( $enabled );
			wp_send_json_success( array( 'location' => array( 'id' => 'local', 'enabled' => (bool) $local['enabled'] ) ) );
		}

		$result = $locations->update_remote_location( $location_id, array( 'enabled' => $enabled ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'location' => $result ) );
	}

	/**
	 * AJAX: Test a remote backup location configuration.
	 *
	 * Currently supported: Amazon S3, SFTP and WP Site.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_test_backup_location() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}
		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			wp_send_json_error( array( 'message' => __( 'Remote locations are not available.', 'admin-site-enhancements' ) ) );
		}

		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		if ( '' === $location_id || 'local' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid location.', 'admin-site-enhancements' ) ) );
		}

		$locations_store = new ASENHA_Site_Backup_Locations();
		$remote          = $locations_store->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) ) {
			wp_send_json_error( array( 'message' => __( 'Remote location not found.', 'admin-site-enhancements' ) ) );
		}
		if ( empty( $remote['enabled'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Remote location is not available.', 'admin-site-enhancements' ) ) );
		}

		$remote_type = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';
		$supported = array( 's3', 's3_compatible', 'sftp', 'webdav', 'wp_site' );
		if ( ! in_array( $remote_type, $supported, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Test is not available for this location type.', 'admin-site-enhancements' ) ) );
		}

		$update_connection_meta = function( $state, $message, $extra_config = array() ) use ( $locations_store, $location_id ) {
			$extra_config = is_array( $extra_config ) ? $extra_config : array();
			$extra_config = array_merge(
				$extra_config,
				array(
					'connection_state'      => (string) $state,
					'connection_message'    => (string) $message,
					'connection_updated_at' => time(),
				)
			);

			$updated = $locations_store->update_remote_location(
				$location_id,
				array(
					'config' => $extra_config,
				)
			);
			return is_wp_error( $updated ) ? null : $updated;
		};

		$fail = function( $message ) use ( $update_connection_meta ) {
			$update_connection_meta( 'not_connected', (string) $message );
			wp_send_json_error( array( 'message' => (string) $message ) );
		};

		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		if ( in_array( $remote_type, array( 's3', 's3_compatible' ), true ) ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_S3_Client' ) ) {
				$fail(
					's3_compatible' === $remote_type
						? __( 'S3-compatible storage client is not available.', 'admin-site-enhancements' )
						: __( 'Amazon S3 client is not available.', 'admin-site-enhancements' )
				);
			}

			$bucket          = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
			$region          = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
			$prefix          = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
			$access_key_id   = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
			$endpoint_url    = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
			$force_path_style = ! empty( $cfg['force_path_style'] );
			$secret_access_key = ( 's3_compatible' === $remote_type )
				? $locations_store->get_s3_compatible_secret_access_key_plaintext( $location_id )
				: $locations_store->get_s3_secret_access_key_plaintext( $location_id );

			$bucket = strtolower( trim( $bucket ) );
			$region = strtolower( trim( $region ) );
			if ( '' === $region ) {
				$region = ( 's3_compatible' === $remote_type ) ? 'auto' : 'us-east-1';
			}

			$prefix = str_replace( '\\', '/', (string) $prefix );
			$prefix = preg_replace( '#/+#', '/', $prefix );
			$prefix = trim( $prefix );
			$prefix = ltrim( $prefix, '/' );
			$prefix = rtrim( $prefix, '/' );

			if ( 's3_compatible' === $remote_type && '' === $endpoint_url ) {
				$fail( __( 'S3-compatible endpoint URL is missing for this location.', 'admin-site-enhancements' ) );
			}

			if ( '' === $bucket || '' === $access_key_id || '' === $secret_access_key ) {
				$fail(
					's3_compatible' === $remote_type
						? __( 'S3-compatible storage credentials are missing for this location.', 'admin-site-enhancements' )
						: __( 'Amazon S3 credentials are missing for this location.', 'admin-site-enhancements' )
				);
			}

			// Write a small test object and delete it.
			$test_name = '.asenha-site-backup-test-' . gmdate( 'Ymd-His' ) . '.txt';
			$key       = ( '' !== $prefix ) ? ( $prefix . '/' . $test_name ) : $test_name;
			$body      = 'ASE Site Backup test: ' . gmdate( 'c' );

			$s3 = new ASENHA_Site_Backup_S3_Client();
			$connection_settings = array(
				'endpoint_url'     => $endpoint_url,
				'force_path_style' => $force_path_style,
			);
			$put = $s3->put_object( $bucket, $region, $key, $access_key_id, $secret_access_key, $body, 'text/plain', $connection_settings );
			if ( is_wp_error( $put ) ) {
				$fail( $put->get_error_message() );
			}

			$del = $s3->delete_object( $bucket, $region, $key, $access_key_id, $secret_access_key, $connection_settings );
			if ( is_wp_error( $del ) ) {
				$fail( $del->get_error_message() );
			}

			$updated = $update_connection_meta( 'connected', '' );
			wp_send_json_success(
				array(
					'message'  => __( 'Test succeeded.', 'admin-site-enhancements' ),
					'location' => $updated,
				)
			);
		}

		if ( 'sftp' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
				$fail( __( 'SFTP client is not available.', 'admin-site-enhancements' ) );
			}

			$safe = $locations_store->get_sftp_settings_safe( $location_id );
			if ( is_wp_error( $safe ) ) {
				$fail( $safe->get_error_message() );
			}

			$password = $locations_store->get_sftp_password_plaintext( $location_id );
			if ( '' === $password ) {
				$fail( __( 'SFTP password is missing for this location.', 'admin-site-enhancements' ) );
			}

			$host       = isset( $safe['host'] ) ? (string) $safe['host'] : '';
			$port       = isset( $safe['port'] ) ? (int) $safe['port'] : 22;
			$username   = isset( $safe['username'] ) ? (string) $safe['username'] : '';
			$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';

			$client = new ASENHA_Site_Backup_SFTP_Client();
			$ok     = $client->connect( $host, $port, $username, $password );
			if ( is_wp_error( $ok ) ) {
				$fail( $ok->get_error_message() );
			}

			$mk = $client->ensure_dir_recursive( $remote_dir );
			if ( is_wp_error( $mk ) ) {
				$fail( $mk->get_error_message() );
			}

			$suffix = '.asenha-site-backup-test-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
			$test_dir = ( '/' === $remote_dir ) ? ( '/' . $suffix ) : ( rtrim( $remote_dir, '/' ) . '/' . $suffix );

			$created = $client->create_directory( $test_dir );
			if ( is_wp_error( $created ) ) {
				$fail( $created->get_error_message() );
			}

			$deleted = $client->delete_directory_recursive_safe( $test_dir );
			if ( is_wp_error( $deleted ) ) {
				$fail( $deleted->get_error_message() );
			}

			$updated = $update_connection_meta( 'connected', '' );
			wp_send_json_success(
				array(
					'message'  => __( 'Test succeeded.', 'admin-site-enhancements' ),
					'location' => $updated,
				)
			);
		}

		if ( 'webdav' === $remote_type ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_WebDAV_Client' ) ) {
				$fail( __( 'WebDAV client is not available.', 'admin-site-enhancements' ) );
			}

			$safe = $locations_store->get_webdav_settings_safe( $location_id );
			if ( is_wp_error( $safe ) ) {
				$fail( $safe->get_error_message() );
			}

			$password = $locations_store->get_webdav_password_plaintext( $location_id );
			if ( '' === $password ) {
				$fail( __( 'WebDAV password is missing for this location.', 'admin-site-enhancements' ) );
			}

			$base_url   = isset( $safe['base_url'] ) ? esc_url_raw( (string) $safe['base_url'] ) : '';
			$username   = isset( $safe['username'] ) ? sanitize_text_field( (string) $safe['username'] ) : '';
			$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';

			$client = new ASENHA_Site_Backup_WebDAV_Client();
			$mk     = $client->ensure_dir_recursive( $base_url, $username, $password, $remote_dir );
			if ( is_wp_error( $mk ) ) {
				$fail( $mk->get_error_message() );
			}

			$suffix   = '.asenha-site-backup-test-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
			$test_dir = ( '/' === $remote_dir ) ? ( '/' . $suffix ) : ( rtrim( $remote_dir, '/' ) . '/' . $suffix );

			$created = $client->create_directory( $base_url, $username, $password, $test_dir );
			if ( is_wp_error( $created ) ) {
				$fail( $created->get_error_message() );
			}

			$deleted = $client->delete_path( $base_url, $username, $password, $test_dir );
			if ( is_wp_error( $deleted ) && 'asenha_webdav_not_found' !== $deleted->get_error_code() ) {
				$fail( $deleted->get_error_message() );
			}

			$updated = $update_connection_meta( 'connected', '' );
			wp_send_json_success(
				array(
					'message'  => __( 'Test succeeded.', 'admin-site-enhancements' ),
					'location' => $updated,
				)
			);
		}

		// WP Site.
		$storage_site_url = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
		$storage_site_url = untrailingslashit( $storage_site_url );
		$wp_site_fail = function( $message, $error = null ) use ( $fail, $location_id, $storage_site_url ) {
			$this->log_wp_site_location_connect_failure( $location_id, $storage_site_url, (string) $message, $error );
			$fail( (string) $message );
		};

		if ( '' === $storage_site_url ) {
			$wp_site_fail( __( 'Storage site URL is missing for this location.', 'admin-site-enhancements' ) );
		}
		$secret = $locations_store->get_wp_site_secret_plaintext( $location_id );
		if ( '' === $secret ) {
			$wp_site_fail( __( 'Secret key is missing for this location.', 'admin-site-enhancements' ) );
		}

		$connect = $this->connect_to_storage_site( $storage_site_url, $secret );
		if ( is_wp_error( $connect ) ) {
			$wp_site_fail( $connect->get_error_message(), $connect );
		}

		$origin_id = isset( $connect['storage_origin_id'] ) ? sanitize_text_field( (string) $connect['storage_origin_id'] ) : '';
		$base_url  = isset( $connect['storage_base_url'] ) ? esc_url_raw( (string) $connect['storage_base_url'] ) : '';
		if ( '' === $origin_id || '' === $base_url ) {
			$wp_site_fail( __( 'Storage site returned an invalid response.', 'admin-site-enhancements' ) );
		}

		$updated = $update_connection_meta(
			'connected',
			'',
			array(
				'storage_origin_id' => $origin_id,
				'storage_base_url'  => $base_url,
			)
		);
		wp_send_json_success(
			array(
				'message'  => __( 'Test succeeded.', 'admin-site-enhancements' ),
				'location' => $updated,
			)
		);
	}

	/**
	 * AJAX: List children of an SFTP directory for the folder picker.
	 *
	 * @since 8.7.0
	 */
	public function ajax_sftp_list_children() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$raw_path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		$offset   = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit    = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 200;
		$limit    = max( 1, min( 500, $limit ) );

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			wp_send_json_error( array( 'message' => __( 'SFTP listing is not available.', 'admin-site-enhancements' ) ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		if ( '' === $location_id ) {
			// Back-compat: use the first SFTP remote.
			$safe = $locations->get_locations_safe();
			if ( isset( $safe['remotes'] ) && is_array( $safe['remotes'] ) ) {
				foreach ( $safe['remotes'] as $remote ) {
					if ( is_array( $remote ) && 'sftp' === ( isset( $remote['type'] ) ? (string) $remote['type'] : '' ) && ! empty( $remote['id'] ) ) {
						$location_id = sanitize_text_field( (string) $remote['id'] );
						break;
					}
				}
			}
		}
		if ( '' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'SFTP location is not configured.', 'admin-site-enhancements' ) ) );
		}

		$remote = $locations->get_remote_location( $location_id );
		if ( false === $remote || ! is_array( $remote ) || empty( $remote['type'] ) || 'sftp' !== (string) $remote['type'] ) {
			wp_send_json_error( array( 'message' => __( 'SFTP location is not configured.', 'admin-site-enhancements' ) ) );
		}
		if ( empty( $remote['enabled'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Remote location is not available.', 'admin-site-enhancements' ) ) );
		}
		$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
		$state = isset( $cfg['connection_state'] ) ? sanitize_key( (string) $cfg['connection_state'] ) : '';
		if ( 'connected' !== $state ) {
			wp_send_json_error( array( 'message' => __( 'Please test the SFTP connection before browsing folders.', 'admin-site-enhancements' ) ) );
		}

		$sftp = $locations->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $sftp ) ) {
			wp_send_json_error( array( 'message' => $sftp->get_error_message() ) );
		}
		$password     = $locations->get_sftp_password_plaintext( $location_id );
		$created_dirs = $locations->get_sftp_created_dirs( $location_id );

		$host     = isset( $sftp['host'] ) ? (string) $sftp['host'] : '';
		$port     = isset( $sftp['port'] ) ? (int) $sftp['port'] : 22;
		$username = isset( $sftp['username'] ) ? (string) $sftp['username'] : '';
		$base     = $locations->get_sftp_browse_base_path_from_username( $username );

		if ( '' === $host || '' === $username ) {
			wp_send_json_error( array( 'message' => __( 'Please save valid SFTP settings (including password) before browsing folders.', 'admin-site-enhancements' ) ) );
		}
		if ( '' === $password ) {
			if ( ! empty( $sftp['password_is_set'] ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'This SFTP password can\'t be used on this site after migration. Please edit the location and re-save the password.', 'admin-site-enhancements' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Please save valid SFTP settings (including password) before browsing folders.', 'admin-site-enhancements' ) ) );
		}

		$path = $locations->normalize_remote_path( $raw_path );
		$path = $locations->clamp_remote_path_to_base( $path, $base );

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$connected = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $connected ) ) {
			wp_send_json_error( array( 'message' => $connected->get_error_message() ) );
		}

		$list = $client->list_dir( $path );
		if ( is_wp_error( $list ) ) {
			// If base is inaccessible, return a clearer message.
			if ( $path === $base ) {
				wp_send_json_error(
					array(
						/* translators: %s: base directory path */
						'message' => sprintf( __( 'Base folder %s is not accessible.', 'admin-site-enhancements' ), $base ),
					)
				);
			}
			wp_send_json_error( array( 'message' => $list->get_error_message() ) );
		}

		$items = ( is_array( $list ) && isset( $list['items'] ) && is_array( $list['items'] ) ) ? $list['items'] : array();
		$total = count( $items );
		$slice = array_slice( $items, $offset, $limit );
		foreach ( $slice as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$rel_path = isset( $item['rel_path'] ) && is_string( $item['rel_path'] ) ? (string) $item['rel_path'] : '';
			$slice[ $idx ]['can_delete'] = ( '' !== $rel_path && in_array( $rel_path, $created_dirs, true ) );
		}
		$next  = $offset + count( $slice );

		wp_send_json_success(
			array(
				'location_id' => $location_id,
				'path'     => $path,
				'offset'   => $offset,
				'limit'    => $limit,
				'total'    => $total,
				'has_more' => $next < $total,
				'items'    => $slice,
			)
		);
	}

	/**
	 * AJAX: Create a folder on SFTP (within base path).
	 *
	 * @since 8.7.0
	 */
	public function ajax_sftp_create_folder() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			wp_send_json_error( array( 'message' => __( 'SFTP is not available.', 'admin-site-enhancements' ) ) );
		}

		$raw_parent = isset( $_POST['parent_path'] ) ? sanitize_text_field( wp_unslash( $_POST['parent_path'] ) ) : '';
		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		$name       = isset( $_POST['folder_name'] ) ? sanitize_text_field( wp_unslash( $_POST['folder_name'] ) ) : '';
		$name       = trim( $name );

		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Folder name is required.', 'admin-site-enhancements' ) ) );
		}
		if ( strlen( $name ) > 64 ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_strlen
			wp_send_json_error( array( 'message' => __( 'Folder name is too long.', 'admin-site-enhancements' ) ) );
		}
		if ( '.' === $name || '..' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Invalid folder name.', 'admin-site-enhancements' ) ) );
		}
		if ( '' !== $name && '.' === $name[0] ) {
			wp_send_json_error( array( 'message' => __( 'Folder name must not start with a dot.', 'admin-site-enhancements' ) ) );
		}
		if ( false !== strpos( $name, '/' ) || false !== strpos( $name, '\\' ) || false !== strpos( $name, "\0" ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid folder name.', 'admin-site-enhancements' ) ) );
		}

		$locations = new ASENHA_Site_Backup_Locations();
		if ( '' === $location_id ) {
			$safe = $locations->get_locations_safe();
			if ( isset( $safe['remotes'] ) && is_array( $safe['remotes'] ) ) {
				foreach ( $safe['remotes'] as $remote ) {
					if ( is_array( $remote ) && 'sftp' === ( isset( $remote['type'] ) ? (string) $remote['type'] : '' ) && ! empty( $remote['id'] ) ) {
						$location_id = sanitize_text_field( (string) $remote['id'] );
						break;
					}
				}
			}
		}
		if ( '' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'SFTP location is not configured.', 'admin-site-enhancements' ) ) );
		}

		$sftp = $locations->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $sftp ) ) {
			wp_send_json_error( array( 'message' => $sftp->get_error_message() ) );
		}
		$password  = $locations->get_sftp_password_plaintext( $location_id );

		$host     = isset( $sftp['host'] ) ? (string) $sftp['host'] : '';
		$port     = isset( $sftp['port'] ) ? (int) $sftp['port'] : 22;
		$username = isset( $sftp['username'] ) ? (string) $sftp['username'] : '';
		$base     = $locations->get_sftp_browse_base_path_from_username( $username );

		if ( '' === $host || '' === $username ) {
			wp_send_json_error( array( 'message' => __( 'Please save valid SFTP settings (including password) before creating folders.', 'admin-site-enhancements' ) ) );
		}
		if ( '' === $password ) {
			if ( ! empty( $sftp['password_is_set'] ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'This SFTP password can\'t be used on this site after migration. Please edit the location and re-save the password.', 'admin-site-enhancements' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Please save valid SFTP settings (including password) before creating folders.', 'admin-site-enhancements' ) ) );
		}

		$parent = $locations->normalize_remote_path( $raw_parent );
		$parent = $locations->clamp_remote_path_to_base( $parent, $base );

		$new_path = rtrim( $parent, '/' ) . '/' . $name;
		$new_path = $locations->normalize_remote_path( $new_path );
		$new_path = $locations->clamp_remote_path_to_base( $new_path, $base );

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$connected = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $connected ) ) {
			wp_send_json_error( array( 'message' => $connected->get_error_message() ) );
		}

		$created = $client->create_directory( $new_path );
		if ( is_wp_error( $created ) ) {
			wp_send_json_error( array( 'message' => $created->get_error_message() ) );
		}

		$locations->add_sftp_created_dir( $location_id, $new_path );

		wp_send_json_success(
			array(
				'location_id' => $location_id,
				'created_path' => $new_path,
				'parent_path'  => $parent,
			)
		);
	}

	/**
	 * AJAX: Delete a folder on SFTP (recursive), but only if created via ASE UI.
	 *
	 * @since 8.7.0
	 */
	public function ajax_sftp_delete_folder() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
			wp_send_json_error( array( 'message' => __( 'SFTP is not available.', 'admin-site-enhancements' ) ) );
		}

		$raw_path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';

		$locations = new ASENHA_Site_Backup_Locations();
		if ( '' === $location_id ) {
			$safe = $locations->get_locations_safe();
			if ( isset( $safe['remotes'] ) && is_array( $safe['remotes'] ) ) {
				foreach ( $safe['remotes'] as $remote ) {
					if ( is_array( $remote ) && 'sftp' === ( isset( $remote['type'] ) ? (string) $remote['type'] : '' ) && ! empty( $remote['id'] ) ) {
						$location_id = sanitize_text_field( (string) $remote['id'] );
						break;
					}
				}
			}
		}
		if ( '' === $location_id ) {
			wp_send_json_error( array( 'message' => __( 'SFTP location is not configured.', 'admin-site-enhancements' ) ) );
		}

		$sftp = $locations->get_sftp_settings_safe( $location_id );
		if ( is_wp_error( $sftp ) ) {
			wp_send_json_error( array( 'message' => $sftp->get_error_message() ) );
		}
		$password  = $locations->get_sftp_password_plaintext( $location_id );

		$host     = isset( $sftp['host'] ) ? (string) $sftp['host'] : '';
		$port     = isset( $sftp['port'] ) ? (int) $sftp['port'] : 22;
		$username = isset( $sftp['username'] ) ? (string) $sftp['username'] : '';
		$base     = $locations->get_sftp_browse_base_path_from_username( $username );

		if ( '' === $host || '' === $username ) {
			wp_send_json_error( array( 'message' => __( 'Please save valid SFTP settings (including password) before deleting folders.', 'admin-site-enhancements' ) ) );
		}
		if ( '' === $password ) {
			if ( ! empty( $sftp['password_is_set'] ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'This SFTP password can\'t be used on this site after migration. Please edit the location and re-save the password.', 'admin-site-enhancements' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Please save valid SFTP settings (including password) before deleting folders.', 'admin-site-enhancements' ) ) );
		}

		$path = $locations->normalize_remote_path( $raw_path );
		$path = $locations->clamp_remote_path_to_base( $path, $base );

		if ( $path === $base ) {
			wp_send_json_error( array( 'message' => __( 'The base folder cannot be deleted.', 'admin-site-enhancements' ) ) );
		}

		$created_dirs = $locations->get_sftp_created_dirs( $location_id );
		if ( ! in_array( $path, $created_dirs, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Only folders created via ASE can be deleted.', 'admin-site-enhancements' ) ) );
		}

		$client = new ASENHA_Site_Backup_SFTP_Client();
		$connected = $client->connect( $host, $port, $username, $password );
		if ( is_wp_error( $connected ) ) {
			wp_send_json_error( array( 'message' => $connected->get_error_message() ) );
		}

		$deleted = $client->delete_directory_recursive_safe( $path );
		if ( is_wp_error( $deleted ) ) {
			wp_send_json_error( array( 'message' => $deleted->get_error_message() ) );
		}

		$locations->remove_sftp_created_dir( $location_id, $path );

		$parent = dirname( $path );
		$parent = '.' === $parent ? $base : $locations->normalize_remote_path( $parent );
		$parent = $locations->clamp_remote_path_to_base( $parent, $base );

		wp_send_json_success(
			array(
				'location_id' => $location_id,
				'deleted_path' => $path,
				'parent_path'  => $parent,
			)
		);
	}

	/**
	 * Detect backup ID metadata from a local artifact.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path Absolute artifact path.
	 * @param string $filename  Optional artifact filename.
	 * @return string Backup ID when available, empty string otherwise.
	 */
	private function get_backup_id_from_artifact( $file_path, $filename = '' ) {
		$file_path = (string) $file_path;
		$filename  = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			$filename = basename( $file_path );
			$filename = $this->sanitize_backup_filename_basename( $filename );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( '' === $filename || '' === $file_path || ! file_exists( $file_path ) ) {
			return '';
		}

		$meta_suffix       = '.parts.json';
		$is_multipart_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );

		if ( $is_multipart_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart      = new ASENHA_Site_Backup_Multipart();
			$multipart_meta = $multipart->read_meta_file( $file_path );
			if ( is_array( $multipart_meta ) ) {
				if ( ! empty( $multipart_meta['backup_id'] ) ) {
					$backup_id = sanitize_text_field( (string) $multipart_meta['backup_id'] );
					if ( wp_is_uuid( $backup_id ) ) {
						return $backup_id;
					}
				}

				// Best-effort: if split metadata omits backup_id, probe the original ZIP manifest when present.
				if ( ! empty( $multipart_meta['original_zip_name'] ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
					$zip_basename = $this->sanitize_backup_filename_basename( (string) $multipart_meta['original_zip_name'] );
					if ( '' !== $zip_basename ) {
						$zip_path = trailingslashit( dirname( $file_path ) ) . $zip_basename;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						if ( file_exists( $zip_path ) ) {
							$archive  = new ASENHA_Site_Backup_Archive();
							$manifest = $archive->read_manifest( $zip_path );
							if ( is_array( $manifest ) && ! empty( $manifest['backup_id'] ) ) {
								$backup_id = sanitize_text_field( (string) $manifest['backup_id'] );
								if ( wp_is_uuid( $backup_id ) ) {
									return $backup_id;
								}
							}
						}
					}
				}
			}
		} elseif ( preg_match( '/\.zip$/i', $filename ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			$archive  = new ASENHA_Site_Backup_Archive();
			$manifest = $archive->read_manifest( $file_path );
			if ( is_array( $manifest ) && ! empty( $manifest['backup_id'] ) ) {
				$backup_id = sanitize_text_field( (string) $manifest['backup_id'] );
				if ( wp_is_uuid( $backup_id ) ) {
					return $backup_id;
				}
			}
		}

		return '';
	}

	/**
	 * Detect archive encryption metadata from a local artifact.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path Absolute artifact path.
	 * @param string $filename  Optional artifact filename.
	 * @return array{
	 *     archive_encryption_enabled: bool,
	 *     archive_encryption_algo: string,
	 *     archive_passphrase_required: bool
	 * }
	 */
	private function get_archive_encryption_meta_from_artifact( $file_path, $filename = '' ) {
		$meta = array(
			'archive_encryption_enabled' => false,
			'archive_encryption_algo' => '',
			'archive_passphrase_required' => false,
		);

		$file_path = (string) $file_path;
		$filename  = $this->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			$filename = basename( $file_path );
			$filename = $this->sanitize_backup_filename_basename( $filename );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( '' === $filename || '' === $file_path || ! file_exists( $file_path ) ) {
			return $meta;
		}

		$meta_suffix       = '.parts.json';
		$is_multipart_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );

		if ( $is_multipart_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart      = new ASENHA_Site_Backup_Multipart();
			$multipart_meta = $multipart->read_meta_file( $file_path );
			if ( is_array( $multipart_meta ) ) {
				$meta['archive_encryption_enabled'] = ! empty( $multipart_meta['archive_encryption_enabled'] );
				$meta['archive_encryption_algo'] = ! empty( $multipart_meta['archive_encryption_algo'] ) ? sanitize_key( (string) $multipart_meta['archive_encryption_algo'] ) : '';
				$meta['archive_passphrase_required'] = ! empty( $multipart_meta['archive_passphrase_required'] ) || $meta['archive_encryption_enabled'];
			}
		} elseif ( preg_match( '/\.zip$/i', $filename ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			$archive  = new ASENHA_Site_Backup_Archive();
			$manifest = $archive->read_manifest( $file_path );
			if ( is_array( $manifest ) ) {
				$meta['archive_encryption_enabled'] = ! empty( $manifest['archive_encryption_enabled'] );
				$meta['archive_encryption_algo'] = ! empty( $manifest['archive_encryption_algo'] ) ? sanitize_key( (string) $manifest['archive_encryption_algo'] ) : '';
				$meta['archive_passphrase_required'] = ! empty( $manifest['archive_passphrase_required'] ) || $meta['archive_encryption_enabled'];
			}
		}

		if ( $meta['archive_encryption_enabled'] && '' === $meta['archive_encryption_algo'] ) {
			$meta['archive_encryption_algo'] = 'aes-256';
		}

		return $meta;
	}

	/**
	 * Sanitize archive encryption metadata from index entry.
	 *
	 * @since 8.7.0
	 *
	 * @param array $entry Index entry.
	 * @return array Sanitized metadata.
	 */
	private function get_archive_encryption_meta_from_index_entry( $entry ) {
		$entry = is_array( $entry ) ? $entry : array();
		$meta  = array(
			'archive_encryption_enabled' => ! empty( $entry['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $entry['archive_encryption_algo'] ) ? sanitize_key( (string) $entry['archive_encryption_algo'] ) : '',
			'archive_passphrase_required' => ! empty( $entry['archive_passphrase_required'] ),
		);
		if ( $meta['archive_encryption_enabled'] && '' === $meta['archive_encryption_algo'] ) {
			$meta['archive_encryption_algo'] = 'aes-256';
		}
		if ( $meta['archive_encryption_enabled'] && ! $meta['archive_passphrase_required'] ) {
			$meta['archive_passphrase_required'] = true;
		}
		return $meta;
	}

	/**
	 * AJAX: Start restore
	 */
	public function ajax_start_restore() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$filename = $this->get_request_filename_basename( $_POST, 'filename' );
		$components = isset( $_POST['components'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['components'] ) ) : array( 'all' );
		$location_id = isset( $_POST['location_id'] ) ? sanitize_text_field( wp_unslash( $_POST['location_id'] ) ) : '';
		$archive_passphrase = isset( $_POST['archive_passphrase'] ) ? (string) wp_unslash( $_POST['archive_passphrase'] ) : '';
		if ( '' === $archive_passphrase && isset( $_POST['archive_encryption_passphrase'] ) ) {
			$archive_passphrase = (string) wp_unslash( $_POST['archive_encryption_passphrase'] );
		}

		if ( empty( $filename ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid filename.', 'admin-site-enhancements' ) ) );
		}

		$import_database = in_array( 'all', $components, true ) || in_array( 'database', $components, true );
		if ( ! $import_database ) {
			wp_send_json_error( array( 'message' => __( 'Migration requires database import. Please include the Database component or select All.', 'admin-site-enhancements' ) ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$file_path = $backup_dir . '/' . $filename;

		$is_remote_restore = ( '' !== $location_id && 'local' !== $location_id );
		$source_location_label = '';
		$archive_index_entry = array();

		if ( $is_remote_restore ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
				wp_send_json_error( array( 'message' => __( 'Remote locations are not available.', 'admin-site-enhancements' ) ) );
			}

			if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
				wp_send_json_error( array( 'message' => __( 'Remote restore is not available.', 'admin-site-enhancements' ) ) );
			}

			$locations_store = new ASENHA_Site_Backup_Locations();
			$remote          = $locations_store->get_remote_location( $location_id );
			if ( false === $remote || ! is_array( $remote ) ) {
				wp_send_json_error( array( 'message' => __( 'Remote location not found.', 'admin-site-enhancements' ) ) );
			}

			// Verify the selected backup is recorded as present in this location.
			$index = new ASENHA_Site_Backup_Archives_Index();
			$known_locations = $index->get_backup_locations( $filename );
			if ( empty( $known_locations ) || ! in_array( $location_id, (array) $known_locations, true ) ) {
				wp_send_json_error( array( 'message' => __( 'Backup not found in the selected location.', 'admin-site-enhancements' ) ) );
			}
			$indexed_backups = $index->get_backups();
			if ( isset( $indexed_backups[ $filename ] ) && is_array( $indexed_backups[ $filename ] ) ) {
				$archive_index_entry = $indexed_backups[ $filename ];
			}

			$rtype  = isset( $remote['type'] ) ? (string) $remote['type'] : 'sftp';
			if ( ! class_exists( 'ASENHA_Site_Backup_Remote_Retriever' ) || ! ASENHA_Site_Backup_Remote_Retriever::is_supported_type( $rtype ) ) {
				wp_send_json_error( array( 'message' => __( 'Remote restore is not supported for this location type.', 'admin-site-enhancements' ) ) );
			}
			$rtitle = isset( $remote['title'] ) ? (string) $remote['title'] : '';
			$source_location_label = $this->helper->format_remote_location_label( $rtype, $rtitle );
		}

		// Verify local file exists (remote restores will retrieve the archive first).
		if ( ! $is_remote_restore && ! file_exists( $file_path ) ) {
			wp_send_json_error( array( 'message' => __( 'Backup file not found.', 'admin-site-enhancements' ) ) );
		}

		$archive_encryption_meta = array(
			'archive_encryption_enabled' => false,
			'archive_encryption_algo' => '',
			'archive_passphrase_required' => false,
		);
		if ( $is_remote_restore && ! empty( $archive_index_entry ) ) {
			$archive_encryption_meta = $this->get_archive_encryption_meta_from_index_entry( $archive_index_entry );
		} elseif ( ! $is_remote_restore ) {
			$archive_encryption_meta = $this->get_archive_encryption_meta_from_artifact( $file_path, $filename );
		}

		if ( ! empty( $archive_encryption_meta['archive_passphrase_required'] ) && '' === $archive_passphrase ) {
			wp_send_json_error( array( 'message' => __( 'Please enter the archive passphrase to restore this backup.', 'admin-site-enhancements' ) ) );
		}
		if (
			( ! empty( $archive_encryption_meta['archive_passphrase_required'] ) || '' !== $archive_passphrase )
			&& ( ! class_exists( 'ZipArchive' ) || ! method_exists( 'ZipArchive', 'setPassword' ) )
		) {
			wp_send_json_error( array( 'message' => __( 'Archive decryption is not supported on this server.', 'admin-site-enhancements' ) ) );
		}

		// Hard-block broken incremental chains early (defense in depth).
		$parsed = $this->helper->get_backup_type_from_filename( $filename );
		$is_incremental = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
		if ( $is_incremental ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
				wp_send_json_error( array( 'message' => __( 'Incremental restore is not available.', 'admin-site-enhancements' ) ) );
			}

			$loc_for_check = $is_remote_restore ? $location_id : 'local';
			$index   = new ASENHA_Site_Backup_Archives_Index();

			if ( ! $is_remote_restore && method_exists( $index, 'reconcile_local_from_filesystem' ) ) {
				$index->reconcile_local_from_filesystem( $this->helper );
			}

			$backups = $index->get_backups();
			$entry   = ( isset( $backups[ $filename ] ) && is_array( $backups[ $filename ] ) ) ? $backups[ $filename ] : array();

			if ( ! $is_remote_restore ) {
				$repaired_entry = $index->repair_local_backup_entry_metadata( $filename, $this->helper );
				if ( is_array( $repaired_entry ) && ! empty( $repaired_entry ) ) {
					$backups = $index->get_backups();
					$entry   = ( isset( $backups[ $filename ] ) && is_array( $backups[ $filename ] ) ) ? $backups[ $filename ] : $repaired_entry;
				}
			}

			$base_filename = isset( $entry['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $entry['base_filename'] ) : '';
			$target_seq    = isset( $entry['sequence'] ) ? max( 0, (int) $entry['sequence'] ) : 0;
			$template_scope_hash = isset( $entry['template_scope_hash'] ) ? sanitize_text_field( (string) $entry['template_scope_hash'] ) : '';
			if ( '' === $base_filename || $target_seq <= 0 || '' === $template_scope_hash ) {
				wp_send_json_error(
					array(
						'message' => __( 'Invalid incremental backup metadata. Please restore the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ),
					)
				);
			}

			// Baseline must be present in the selected location.
			$base_entry = ( isset( $backups[ $base_filename ] ) && is_array( $backups[ $base_filename ] ) ) ? $backups[ $base_filename ] : array();
			$base_locations = isset( $base_entry['locations'] ) && is_array( $base_entry['locations'] ) ? $base_entry['locations'] : array();
			if ( empty( $base_locations[ $loc_for_check ] ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Cannot restore this incremental backup because the baseline archive is missing in the selected location.', 'admin-site-enhancements' ),
					)
				);
			}

			$have_seq = array();
			foreach ( (array) $backups as $fn => $meta ) {
				if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
					continue;
				}
				$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
				if ( 'incremental' !== $bm ) {
					continue;
				}
				$bf = isset( $meta['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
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
				$locations = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
				if ( empty( $locations[ $loc_for_check ] ) ) {
					continue;
				}
				$have_seq[ $seq ] = true;
			}

			for ( $s = 1; $s <= $target_seq; $s++ ) {
				if ( empty( $have_seq[ $s ] ) ) {
					wp_send_json_error(
						array(
							/* translators: %d: missing incremental sequence number */
							'message' => sprintf( __( 'Cannot restore: incremental #%d is missing. Please restore the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ), (int) $s ),
						)
					);
				}
			}
		}

		// Fast-fail for local restores: basename must match this site; ZIPs must match manifest identity.
		if ( ! $is_remote_restore ) {
			if ( ! $this->helper->restore_backup_basename_matches_current_site( $filename ) ) {
				wp_send_json_error( array(
					'message' => __( 'This backup filename does not match the current site. Use the Migration tab to import backups from other sites.', 'admin-site-enhancements' ),
					'code'    => 'foreign_backup_filename',
				) );
			}
			$is_multipart_meta_only = (bool) preg_match( '/\.parts\.json$/i', $filename );
			if ( ! $is_multipart_meta_only ) {
				$archive              = new ASENHA_Site_Backup_Archive();
				$manifest_preflight = $archive->read_manifest( $file_path, $archive_passphrase );
				if ( is_wp_error( $manifest_preflight ) ) {
					wp_send_json_error( array(
						'message' => $manifest_preflight->get_error_message(),
						'code'    => $manifest_preflight->get_error_code(),
					) );
				}
				$mcheck = $this->helper->validate_backup_manifest_matches_current_site( $manifest_preflight );
				if ( is_wp_error( $mcheck ) ) {
					wp_send_json_error( array(
						'message' => $mcheck->get_error_message(),
						'code'    => $mcheck->get_error_code(),
					) );
				}
			}
		}

		// Generate restore ID
		$restore_id = wp_generate_uuid4();
		if ( '' !== $archive_passphrase ) {
			$saved_secret = $this->helper->save_operation_secret( $restore_id, $archive_passphrase, $backup_dir );
			if ( ! $saved_secret ) {
				wp_send_json_error( array( 'message' => __( 'Failed to securely store the archive passphrase.', 'admin-site-enhancements' ) ) );
			}
		}

		// Create a tokenized, web-accessible progress JSON file path so the browser can
		// continue polling progress even when admin-ajax.php is temporarily unavailable
		// during database restore (core tables being dropped/recreated).
		$public_progress_token   = wp_generate_password( 20, false, false );
		$public_progress_relpath = 'asenha-restore-progress/restore_progress_' . $restore_id . '_' . $public_progress_token . '.json';
		$public_progress_url     = $this->helper->wp_content_relpath_to_url( $public_progress_relpath );

		// Persist restore_id -> backup_dir mapping in a fixed location (WP_CONTENT_DIR)
		// so progress polling can reliably find the state file even if the database
		// is restored and backup_hash/options change mid-restore.
		$this->helper->save_restore_dir_mapping( $restore_id, $backup_dir );

		// Store restore state with backup_dir to ensure consistent state file location
		// even after database restore potentially changes the backup_hash option
		$restore_state = array(
			'id'           => $restore_id,
			'filename'     => $filename,
			'components'   => $components,
			'status'       => 'starting',
			'progress'     => 0,
			'started_at'   => time(),
			'current_step' => 'initializing',
			'message'      => __( 'Initializing restore', 'admin-site-enhancements' ),
			'backup_dir'   => $backup_dir, // Store backup_dir for use after DB restore
			'archive_encryption_enabled' => ! empty( $archive_encryption_meta['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $archive_encryption_meta['archive_encryption_algo'] ) ? $archive_encryption_meta['archive_encryption_algo'] : '',
			'archive_passphrase_required' => ! empty( $archive_encryption_meta['archive_passphrase_required'] ),
			'public_progress_relpath' => $public_progress_relpath,
			'public_progress_url'     => $public_progress_url,
		);
		if ( $is_remote_restore ) {
			$restore_state['source_location_id'] = $location_id;
			$restore_state['source_location_label'] = $source_location_label;
		}

		// Save to transient (database)
		set_transient( 'asenha_restore_state_' . $restore_id, $restore_state, HOUR_IN_SECONDS );

		// Also save to file (persists through database restore)
		$this->helper->save_restore_state_file( $restore_id, $restore_state, $backup_dir );

		// Initialize the public (static) progress file so the browser can immediately
		// begin polling it if admin-ajax.php becomes unavailable during DB restore.
		$public_payload = array(
			'id'           => $restore_id,
			'status'       => 'starting',
			'progress'     => 0,
			'current_step' => 'initializing',
			'last_update'  => time(),
			'sub_progress' => array(
				'label' => 'starting',
			),
		);
		$this->helper->write_public_restore_progress_file( $public_progress_relpath, $public_payload );

		// Spawn async request via non-blocking loopback
		// This allows the response to return immediately while restore runs in background
		$this->helper->spawn_restore_request( $restore_id, $filename, $components );

		wp_send_json_success( array(
			'restore_id' => $restore_id,
			'message'    => __( 'Restore started.', 'admin-site-enhancements' ),
			'public_progress_url' => $public_progress_url,
		) );
	}

	/**
	 * AJAX: Get restore progress
	 *
	 * Tries to get restore state from transient first, then falls back to file-based state.
	 * This ensures progress can be tracked even after database restore invalidates transients.
	 *
	 * Uses find_restore_state_file() which checks the directory mapping file,
	 * current backup_dir, and searches all backup directories as fallback.
	 */
	public function ajax_get_restore_progress() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$restore_id = isset( $_POST['restore_id'] ) ? sanitize_text_field( wp_unslash( $_POST['restore_id'] ) ) : '';

		if ( empty( $restore_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore ID.', 'admin-site-enhancements' ) ) );
		}

		$restore_state = false;

		// State-file-first: the file persists through database restore and cache/session issues.
		// Use the mapping file fast-path first to avoid full directory scans on every poll.
		$mapped_dir = $this->helper->get_restore_dir_mapping( $restore_id );
		if ( false !== $mapped_dir ) {
			$restore_state = $this->helper->get_restore_state_file( $restore_id, $mapped_dir );
		}

		// If not found via mapping, try the multi-location finder (mapping/current/all dirs).
		if ( false === $restore_state ) {
			$restore_state = $this->helper->find_restore_state_file( $restore_id );
		}

		// Best-effort fallback: some hosts may prevent file writes; try transient last.
		if ( false === $restore_state ) {
			$transient_state = get_transient( 'asenha_restore_state_' . $restore_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$restore_state = $transient_state;
			}
		}

		if ( false === $restore_state ) {
			$this->maybe_log_restore_progress_not_found( $restore_id, 'auth' );
			wp_send_json_error( array( 'message' => __( 'Restore not found or expired.', 'admin-site-enhancements' ) ) );
		}

		wp_send_json_success( $restore_state );
	}

	/**
	 * AJAX: Get restore progress without authentication
	 *
	 * This endpoint is used when the normal authenticated endpoint fails
	 * (e.g., after database restore invalidates session tokens).
	 * Security is provided by the restore_id (UUID) which acts as a secret token.
	 *
	 * After database restore, the backup_hash option may change, causing
	 * get_backup_directory() to return a different path. We handle this by:
	 * 1. First checking the transient (which is updated by the restore process)
	 * 2. Using find_restore_state_file() which checks the directory mapping file,
	 *    current backup_dir, and searches all backup directories as fallback
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_restore_progress_noauth() {
		$restore_id = isset( $_POST['restore_id'] ) ? sanitize_text_field( wp_unslash( $_POST['restore_id'] ) ) : '';

		// Validate restore_id format (must be a valid UUID)
		if ( empty( $restore_id ) || ! wp_is_uuid( $restore_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore ID.', 'admin-site-enhancements' ) ) );
		}

		$restore_state = false;

		// State-file-first: the file persists through database restore and auth/session issues.
		// Use the mapping file fast-path first to avoid full directory scans on every poll.
		$mapped_dir = $this->helper->get_restore_dir_mapping( $restore_id );
		if ( false !== $mapped_dir ) {
			$restore_state = $this->helper->get_restore_state_file( $restore_id, $mapped_dir );
		}

		// If not found via mapping, try the multi-location finder (mapping/current/all dirs).
		if ( false === $restore_state ) {
			$restore_state = $this->helper->find_restore_state_file( $restore_id );
		}

		// Best-effort fallback: some hosts may prevent file writes; try transient last.
		if ( false === $restore_state ) {
			$transient_state = get_transient( 'asenha_restore_state_' . $restore_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$restore_state = $transient_state;
			}
		}

		if ( false === $restore_state ) {
			$this->maybe_log_restore_progress_not_found( $restore_id, 'noauth' );
			wp_send_json_error( array( 'message' => __( 'Restore not found or expired.', 'admin-site-enhancements' ) ) );
		}

		wp_send_json_success( $restore_state );
	}

	/**
	 * AJAX: Continue restore (authenticated).
	 *
	 * Runs a small portion of the restore in the current request. This is used
	 * as a fallback when loopback requests are unreliable.
	 *
	 * @since 8.7.0
	 */
	public function ajax_continue_restore() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$restore_id = isset( $_POST['restore_id'] ) ? sanitize_text_field( wp_unslash( $_POST['restore_id'] ) ) : '';
		if ( empty( $restore_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore ID.', 'admin-site-enhancements' ) ) );
		}

		$restore_state = $this->helper->find_restore_state_file( $restore_id );
		if ( false === $restore_state || ! is_array( $restore_state ) ) {
			$this->maybe_log_restore_progress_not_found( $restore_id, 'continue_auth' );
			wp_send_json_error( array( 'message' => __( 'Restore not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$filename   = ! empty( $restore_state['filename'] ) ? $this->sanitize_backup_filename_basename( $restore_state['filename'] ) : '';
		$components = ( ! empty( $restore_state['components'] ) && is_array( $restore_state['components'] ) ) ? array_map( 'sanitize_text_field', $restore_state['components'] ) : array( 'all' );

		$restore = new ASENHA_Site_Backup_Restore();
		$restore->process_restore( $restore_id, $filename, $components, false );

		// Return the latest state (file-first).
		$updated_state = $this->helper->find_restore_state_file( $restore_id );
		if ( false === $updated_state ) {
			wp_send_json_error( array( 'message' => __( 'Restore state unavailable.', 'admin-site-enhancements' ) ) );
		}

		wp_send_json_success( $updated_state );
	}

	/**
	 * AJAX: Continue restore without authentication.
	 *
	 * Security is provided by the restore_id (UUID) which acts as a secret token.
	 * This endpoint is used when auth/session tokens are invalidated during DB restore
	 * or when loopback requests are unreliable.
	 *
	 * @since 8.7.0
	 */
	public function ajax_continue_restore_noauth() {
		$restore_id = isset( $_POST['restore_id'] ) ? sanitize_text_field( wp_unslash( $_POST['restore_id'] ) ) : '';

		// Validate restore_id format (must be a valid UUID).
		if ( empty( $restore_id ) || ! wp_is_uuid( $restore_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore ID.', 'admin-site-enhancements' ) ) );
		}

		$restore_state = $this->helper->find_restore_state_file( $restore_id );
		if ( false === $restore_state || ! is_array( $restore_state ) ) {
			$this->maybe_log_restore_progress_not_found( $restore_id, 'continue_noauth' );
			wp_send_json_error( array( 'message' => __( 'Restore not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$filename   = ! empty( $restore_state['filename'] ) ? $this->sanitize_backup_filename_basename( $restore_state['filename'] ) : '';
		$components = ( ! empty( $restore_state['components'] ) && is_array( $restore_state['components'] ) ) ? array_map( 'sanitize_text_field', $restore_state['components'] ) : array( 'all' );

		$restore = new ASENHA_Site_Backup_Restore();
		$restore->process_restore( $restore_id, $filename, $components, false );

		// Return the latest state (file-first).
		$updated_state = $this->helper->find_restore_state_file( $restore_id );
		if ( false === $updated_state ) {
			wp_send_json_error( array( 'message' => __( 'Restore state unavailable.', 'admin-site-enhancements' ) ) );
		}

		wp_send_json_success( $updated_state );
	}

	/**
	 * AJAX (noauth): Cleanup restore artifacts.
	 *
	 * Best-effort helper used after restore completion when auth/session tokens may be invalidated.
	 * Security is provided by the restore_id (UUID) which acts as an unguessable token.
	 *
	 * This does not replace the scheduled cleanup hook or the plugins_loaded GC fallback; it is
	 * an additional fast path once the UI has confirmed completion.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_cleanup_restore_artifacts_noauth() {
		$restore_id = isset( $_POST['restore_id'] ) ? sanitize_text_field( wp_unslash( $_POST['restore_id'] ) ) : '';

		// Validate restore_id format (must be a valid UUID).
		if ( empty( $restore_id ) || ! wp_is_uuid( $restore_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore ID.', 'admin-site-enhancements' ) ) );
		}

		// Only allow cleanup when the restore is in a final status.
		$state = $this->helper->find_restore_state_file( $restore_id );
		if ( false === $state || ! is_array( $state ) ) {
			wp_send_json_error( array( 'message' => __( 'Restore not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$status   = isset( $state['status'] ) ? (string) $state['status'] : '';
		$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
		if ( ! $is_final ) {
			wp_send_json_error( array( 'message' => __( 'Restore is still running.', 'admin-site-enhancements' ) ) );
		}

		$backup_dir = $this->helper->get_restore_dir_mapping( $restore_id );
		$backup_dir = ( false !== $backup_dir && is_string( $backup_dir ) ) ? $backup_dir : '';

		$cleaned = asenha_site_backup_cleanup_restore_artifacts( $restore_id, $backup_dir );

		wp_send_json_success( array(
			'cleanup' => (bool) $cleaned,
		) );
	}

	/**
	 * AJAX (noauth): Cleanup transfer artifacts.
	 *
	 * Best-effort helper used after transfer completion when auth/session tokens may be invalidated.
	 * Security is provided by the transfer_id (UUID) which acts as an unguessable token.
	 *
	 * This complements the scheduled migration cleanup hook and the plugins_loaded GC fallback.
	 * It is safe to call once the UI has confirmed completion (final state).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_cleanup_transfer_artifacts_noauth() {
		$transfer_id = isset( $_POST['transfer_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transfer_id'] ) ) : '';

		// Validate transfer_id format (must be a valid UUID).
		if ( empty( $transfer_id ) || ! wp_is_uuid( $transfer_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid transfer ID.', 'admin-site-enhancements' ) ) );
		}

		$transfer = new ASENHA_Site_Backup_Transfer();
		$session  = $transfer->get_receive_session( $transfer_id );
		if ( false === $session || ! is_array( $session ) ) {
			wp_send_json_error( array( 'message' => __( 'Transfer session not found or expired.', 'admin-site-enhancements' ) ) );
		}

		// Only allow cleanup when the transfer is in a final status.
		$status   = isset( $session['status'] ) ? (string) $session['status'] : '';
		$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );

		// If the receive session status wasn’t persisted as final, fall back to checking the migration state.
		if ( ! $is_final ) {
			$migration_id = isset( $session['migration_id'] ) ? sanitize_text_field( (string) $session['migration_id'] ) : '';
			if ( ! empty( $migration_id ) && wp_is_uuid( $migration_id ) ) {
				$migration_state = false;

				// Prefer mapping fast-path, then fallback to multi-location finder.
				$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
				if ( false !== $mapped_dir ) {
					$migration_state = $this->helper->get_restore_state_file( $migration_id, (string) $mapped_dir );
				}
				if ( false === $migration_state ) {
					$migration_state = $this->helper->find_restore_state_file( $migration_id );
				}

				if ( is_array( $migration_state ) ) {
					$m_status = isset( $migration_state['status'] ) ? (string) $migration_state['status'] : '';
					if ( in_array( $m_status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
						$is_final = true;
					}
				}
			}
		}

		if ( ! $is_final ) {
			wp_send_json_error( array( 'message' => __( 'Transfer is still running.', 'admin-site-enhancements' ) ) );
		}

		$deleted = array(
			'transfer_session_file' => false,
			'transfer_receive_zip'  => false,
			'transfer_lock_file'    => false,
			'public_progress_file'  => false,
		);

		// Delete transient (best-effort; may be unavailable after DB import).
		delete_transient( 'asenha_transfer_receive_' . $transfer_id );
		$this->helper->delete_operation_secret( $transfer_id );

		// Delete public progress JSON file under wp-content (tokenized static polling fallback).
		if ( ! empty( $session['public_progress_relpath'] ) && is_string( $session['public_progress_relpath'] ) ) {
			$deleted['public_progress_file'] = (bool) $this->helper->delete_public_restore_progress_file( (string) $session['public_progress_relpath'] );
			$this->helper->cleanup_public_progress_directory_if_empty( 'asenha-restore-progress' );
		}

		// Build candidate backup dirs to search for transfer artifacts.
		$candidate_dirs = array();
		if ( ! empty( $session['backup_dir'] ) && is_string( $session['backup_dir'] ) ) {
			$candidate_dirs[] = (string) $session['backup_dir'];
		}

		// Also consider the current backup dir, and any mapped migration dir (DB import may change backup_hash).
		$candidate_dirs[] = $this->helper->get_backup_directory();
		if ( ! empty( $session['migration_id'] ) && is_string( $session['migration_id'] ) ) {
			$mapped_dir = $this->helper->get_restore_dir_mapping( (string) $session['migration_id'] );
			if ( false !== $mapped_dir && is_string( $mapped_dir ) ) {
				$candidate_dirs[] = $mapped_dir;
			}
		}

		// Add all asenha-backups-* dirs under wp-content as a fallback.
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
			$candidate_dirs = array_merge( $candidate_dirs, $dirs );
		}

		$candidate_dirs = array_values( array_unique( array_filter( $candidate_dirs ) ) );

		$expected_session_file = 'transfer_session_' . sanitize_file_name( $transfer_id ) . '.json';
		$expected_zip_file     = 'transfer_receive_' . sanitize_file_name( $transfer_id ) . '.zip';
		$expected_lock_file    = 'transfer_lock_' . sanitize_file_name( $transfer_id ) . '.lock';

		foreach ( $candidate_dirs as $dir ) {
			$dir = (string) $dir;
			if ( empty( $dir ) || ! is_dir( $dir ) ) {
				continue;
			}

			$dir = rtrim( $dir, '/\\' );

			$session_path = $dir . DIRECTORY_SEPARATOR . $expected_session_file;
			if ( ! $deleted['transfer_session_file'] && file_exists( $session_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$deleted['transfer_session_file'] = (bool) wp_delete_file( $session_path );
			}

			$zip_path = $dir . DIRECTORY_SEPARATOR . $expected_zip_file;
			if ( ! $deleted['transfer_receive_zip'] && file_exists( $zip_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$deleted['transfer_receive_zip'] = (bool) wp_delete_file( $zip_path );
			}

			$lock_path = $dir . DIRECTORY_SEPARATOR . $expected_lock_file;
			if ( ! $deleted['transfer_lock_file'] && file_exists( $lock_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$deleted['transfer_lock_file'] = (bool) wp_delete_file( $lock_path );
			}

			if ( $deleted['transfer_session_file'] && $deleted['transfer_receive_zip'] && $deleted['transfer_lock_file'] ) {
				break;
			}
		}

		wp_send_json_success( array(
			'cleanup'  => true,
			'deleted'  => $deleted,
			'status'   => $status,
		) );
	}

	/**
	 * AJAX: Upload backup file
	 */
	public function ajax_upload_backup() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		// Check if file was uploaded
		if ( ! isset( $_FILES['backup_file'] ) || empty( $_FILES['backup_file']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No file uploaded.', 'admin-site-enhancements' ) ) );
		}

		$file = $_FILES['backup_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		// Validate file type
		$file_type = wp_check_filetype( $file['name'] );
		if ( 'zip' !== $file_type['ext'] ) {
			wp_send_json_error( array( 'message' => __( 'Invalid file type. Only ZIP files are allowed.', 'admin-site-enhancements' ) ) );
		}

		// Get upload source (migration or restore)
		$upload_source = isset( $_POST['upload_source'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_source'] ) ) : 'restore';

		// Move file to backup directory
		$backup_dir = $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();

		$filename = sanitize_file_name( $file['name'] );

		// Prefix with 'imported_' for migration uploads to distinguish from local backups
		if ( 'migration' === $upload_source && 0 !== strpos( $filename, 'imported_' ) ) {
			$filename = 'imported_' . $filename;
		}

		$destination = $backup_dir . '/' . $filename;

		// Check if file already exists
		if ( file_exists( $destination ) ) {
			$filename = pathinfo( $filename, PATHINFO_FILENAME ) . '_' . time() . '.zip';
			$destination = $backup_dir . '/' . $filename;
		}

		if ( 'restore' === $upload_source && ! $this->helper->restore_backup_basename_matches_current_site( $filename ) ) {
			wp_send_json_error( array(
				'message' => __( 'This backup filename does not match the current site. Use the Migration tab to import backups from other sites.', 'admin-site-enhancements' ),
				'code'    => 'foreign_backup_filename',
			) );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @move_uploaded_file( $file['tmp_name'], $destination ) ) {
			wp_send_json_error( array( 'message' => __( 'Failed to save uploaded file.', 'admin-site-enhancements' ) ) );
		}

		// Log the upload
		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log( 'upload', 'completed', __( 'Backup uploaded', 'admin-site-enhancements' ), array(
			'filename' => $filename,
			'size'     => $file['size'],
		) );

		wp_send_json_success( array(
			'message'  => __( 'Backup uploaded successfully.', 'admin-site-enhancements' ),
			'filename' => $filename,
			'size'     => $this->helper->format_bytes( $file['size'] ),
		) );
	}

	/**
	 * AJAX: Initialize chunked backup upload session.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_init_backup_upload() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		// IMPORTANT: do not use sanitize_file_name() here. WordPress mutates intermediate dot segments
		// (e.g. `.parts` in `*.zip.parts.json`), which breaks multipart uploads. The upload handler will
		// perform the appropriate sanitization based on multipart/non-multipart mode.
		$original_filename = isset( $_POST['original_filename'] ) ? sanitize_text_field( wp_unslash( $_POST['original_filename'] ) ) : '';
		$file_size         = isset( $_POST['file_size'] ) ? (int) wp_unslash( $_POST['file_size'] ) : 0;
		$upload_source     = isset( $_POST['upload_source'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_source'] ) ) : 'restore';
		$is_multipart      = ! empty( $_POST['is_multipart'] );

		$result = $this->upload->init_upload( $original_filename, $file_size, $upload_source, $is_multipart );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Append one upload chunk to the current session.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_upload_backup_chunk() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$upload_id     = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		$chunk_offset  = isset( $_POST['chunk_offset'] ) ? (int) wp_unslash( $_POST['chunk_offset'] ) : 0;

		if ( empty( $upload_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid upload ID.', 'admin-site-enhancements' ) ) );
		}

		if ( ! isset( $_FILES['chunk'] ) || empty( $_FILES['chunk']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No upload chunk received.', 'admin-site-enhancements' ) ) );
		}

		$chunk = $_FILES['chunk']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! empty( $chunk['error'] ) && UPLOAD_ERR_OK !== (int) $chunk['error'] ) {
			wp_send_json_error( array(
				'message' => __( 'Upload chunk failed.', 'admin-site-enhancements' ),
				'error'   => (int) $chunk['error'],
			) );
		}

		$result = $this->upload->append_chunk( $upload_id, $chunk_offset, $chunk['tmp_name'] );
		if ( is_wp_error( $result ) ) {
			$payload = array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			);
			$data = $result->get_error_data();
			if ( is_array( $data ) ) {
				$payload = array_merge( $payload, $data );
			}
			wp_send_json_error( $payload );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Get upload status (bytes_received) for resume logic.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_get_backup_upload_status() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$upload_id = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';

		$result = $this->upload->get_status( $upload_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Finalize chunked upload (rename .part to final .zip).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_finalize_backup_upload() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$upload_id = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';

		$result = $this->upload->finalize( $upload_id );
		if ( is_wp_error( $result ) ) {
			$payload = array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			);
			$data = $result->get_error_data();
			if ( is_array( $data ) ) {
				$payload = array_merge( $payload, $data );
			}
			wp_send_json_error( $payload );
		}

		wp_send_json_success( array(
			'message'  => __( 'Backup uploaded successfully.', 'admin-site-enhancements' ),
			'filename' => $result['final_filename'],
			'size'     => $this->helper->format_bytes( (int) $result['final_size'] ),
		) );
	}

	/**
	 * AJAX: Abort chunked upload and delete partial files.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_abort_backup_upload() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$upload_id = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		$result    = $this->upload->abort( $upload_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			) );
		}

		wp_send_json_success( array(
			'message' => __( 'Upload aborted.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * Read a backup worker request value from POST first, then legacy query args.
	 *
	 * @since 8.7.0
	 *
	 * @param string $key     Request key.
	 * @param string $default Default value.
	 * @return string
	 */
	private function get_backup_worker_request_value( $key, $default = '' ) {
		$key = sanitize_key( (string) $key );
		if ( '' === $key ) {
			return sanitize_text_field( (string) $default );
		}

		if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( '' !== $value ) {
				return $value;
			}
		}

		if ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$value = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' !== $value ) {
				return $value;
			}
		}

		$header_value = $this->get_backup_worker_header_value( $key );
		if ( '' !== $header_value ) {
			return $header_value;
		}

		return sanitize_text_field( (string) $default );
	}

	/**
	 * Read a backup worker value from request headers.
	 *
	 * @since 8.7.0
	 *
	 * @param string $key Request key.
	 * @return string
	 */
	private function get_backup_worker_header_value( $key ) {
		$key = sanitize_key( (string) $key );
		$map = array(
			'backup_id'    => 'X-ASE-Backup-ID',
			'backup_type'  => 'X-ASE-Backup-Type',
			'worker_token' => 'X-ASE-Backup-Worker-Token',
		);

		if ( empty( $map[ $key ] ) ) {
			return '';
		}

		$server_key = 'HTTP_' . strtoupper( str_replace( '-', '_', $map[ $key ] ) );
		if ( empty( $_SERVER[ $server_key ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) );
	}

	/**
	 * Read a backup worker value from a REST request.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request REST request.
	 * @param string          $key     Request key.
	 * @param string          $default Default value.
	 * @return string
	 */
	private function get_backup_worker_rest_request_value( $request, $key, $default = '' ) {
		$key = sanitize_key( (string) $key );
		if ( '' === $key || ! $request instanceof WP_REST_Request ) {
			return sanitize_text_field( (string) $default );
		}

		$value = $request->get_param( $key );
		if ( null === $value ) {
			$header_value = $this->get_backup_worker_rest_header_value( $request, $key );
			return '' !== $header_value ? $header_value : sanitize_text_field( (string) $default );
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			return sanitize_text_field( (string) $default );
		}

		$value = sanitize_text_field( (string) $value );
		if ( '' !== $value ) {
			return $value;
		}

		$header_value = $this->get_backup_worker_rest_header_value( $request, $key );
		return '' !== $header_value ? $header_value : sanitize_text_field( (string) $default );
	}

	/**
	 * Read a backup worker value from REST headers.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request REST request.
	 * @param string          $key     Request key.
	 * @return string
	 */
	private function get_backup_worker_rest_header_value( $request, $key ) {
		$key = sanitize_key( (string) $key );
		if ( ! $request instanceof WP_REST_Request ) {
			return '';
		}

		$map = array(
			'backup_id'    => 'X-ASE-Backup-ID',
			'backup_type'  => 'X-ASE-Backup-Type',
			'worker_token' => 'X-ASE-Backup-Worker-Token',
		);

		if ( empty( $map[ $key ] ) ) {
			return '';
		}

		$value = $request->get_header( $map[ $key ] );
		if ( '' === $value ) {
			return '';
		}

		return sanitize_text_field( (string) $value );
	}

	/**
	 * Validate backup worker HMAC/nonce credentials.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param string $nonce        Nonce fallback.
	 * @param string $worker_token HMAC worker token.
	 * @return bool
	 */
	private function is_backup_worker_request_authorized( $backup_id, $nonce, $worker_token ) {
		$backup_id    = sanitize_text_field( (string) $backup_id );
		$nonce        = sanitize_text_field( (string) $nonce );
		$worker_token = sanitize_text_field( (string) $worker_token );

		if ( '' === $backup_id ) {
			return false;
		}

		if ( '' !== $worker_token && $this->helper->verify_backup_worker_token( $backup_id, $worker_token ) ) {
			return true;
		}

		return ( '' !== $nonce && wp_verify_nonce( $nonce, 'asenha_async_backup_' . $backup_id ) );
	}

	/**
	 * Build a validated backup worker context.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id    Backup ID.
	 * @param string $backup_type  Backup type.
	 * @param string $nonce        Nonce fallback.
	 * @param string $worker_token HMAC worker token.
	 * @return array<string,mixed>|WP_Error
	 */
	private function get_backup_worker_context( $backup_id, $backup_type, $nonce, $worker_token ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' === $backup_id || ! $this->is_backup_worker_request_authorized( $backup_id, $nonce, $worker_token ) ) {
			return new WP_Error( 'asenha_backup_worker_forbidden', __( 'Security check failed.', 'admin-site-enhancements' ), array( 'status' => 403 ) );
		}

		$backup_type = sanitize_key( (string) $backup_type );
		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			$backup_type = 'full';
		}

		$backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $backup_state ) {
			$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $backup_state || ! is_array( $backup_state ) ) {
			return new WP_Error( 'asenha_backup_worker_invalid_state', __( 'Invalid backup request.', 'admin-site-enhancements' ), array( 'status' => 400 ) );
		}

		// Prefer values from persisted state (reduces dependency on request args).
		if ( ! empty( $backup_state['type'] ) ) {
			$backup_type = sanitize_key( (string) $backup_state['type'] );
		}

		return array(
			'backup_id'    => $backup_id,
			'backup_type'  => $backup_type,
			'backup_state' => $backup_state,
		);
	}

	/**
	 * Run the validated backup worker.
	 *
	 * @since 8.7.0
	 *
	 * @param string              $backup_id    Backup ID.
	 * @param string              $backup_type  Backup type.
	 * @param array<string,mixed> $backup_state Backup state.
	 * @return true|WP_Error
	 */
	private function run_backup_worker_context( $backup_id, $backup_type, $backup_state ) {
		$backup_id    = sanitize_text_field( (string) $backup_id );
		$backup_type  = sanitize_key( (string) $backup_type );
		$backup_state = is_array( $backup_state ) ? $backup_state : array();

		$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
		if ( ! empty( $backup_state['browser_stepper'] ) || in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
			return true;
		}

		$policy_id_async = isset( $backup_state['policy_id'] ) ? sanitize_text_field( (string) $backup_state['policy_id'] ) : '';
		if ( '' !== $policy_id_async && wp_is_uuid( $policy_id_async ) ) {
			$this->register_policy_backup_fatal_shutdown_handler( $backup_id );
		}

		// Let the worker continue if the loopback client disconnects (IIS/FastCGI, proxies).
		ignore_user_abort( true );

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		// Re-read immediately before this write. The state passed in was loaded earlier in the
		// request, and saving it wholesale would rewind a pack cursor another worker already advanced.
		$latest_backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( is_array( $latest_backup_state ) ) {
			$backup_state = $latest_backup_state;
		}
		$now_ts     = time();
		$backup_state['worker_seen_at'] = $now_ts;
		$backup_state['heartbeat_at']   = $now_ts;
		$backup_state['updated_at']     = $now_ts;
		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );
		if ( function_exists( 'asenha_site_backup_sync_policy_run_lock_from_backup_state' ) ) {
			asenha_site_backup_sync_policy_run_lock_from_backup_state( $backup_state );
		}

		// Increase execution time limit for backup process.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$backup = new ASENHA_Site_Backup_Backup();
		$result = $backup->process_backup( $backup_id, $backup_type );

		if ( is_wp_error( $result ) ) {
			$error_message = sanitize_text_field( (string) $result->get_error_message() );
			if ( '' === $error_message ) {
				$error_message = __( 'Backup worker failed to run.', 'admin-site-enhancements' );
			}

			$fail_state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $fail_state ) {
				$fail_state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			if ( is_array( $fail_state ) ) {
				$fail_dir = isset( $fail_state['backup_dir'] ) ? (string) $fail_state['backup_dir'] : $this->helper->get_backup_directory();
				$fail_state['status']        = 'failed';
				$fail_state['current_step']  = 'error';
				$fail_state['message']       = $error_message;
				$fail_state['error']         = $error_message;
				$fail_state['updated_at']    = time();
				$fail_state['heartbeat_at']  = time();
				$fail_state['sub_progress']  = array(
					'current' => 0,
					'total'   => 0,
					'label'   => 'error',
				);
				set_transient( 'asenha_backup_state_' . $backup_id, $fail_state, HOUR_IN_SECONDS );
				$this->helper->save_backup_state_file( $backup_id, $fail_state, $fail_dir );
			}

			return $result;
		}

		return true;
	}

	/**
	 * Register the REST fallback route for backup workers.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function register_backup_worker_rest_route() {
		register_rest_route(
			'asenha/v1',
			'/backup/worker',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_process_backup_worker' ),
				'permission_callback' => array( $this, 'rest_validate_backup_worker_permission' ),
			)
		);
	}

	/**
	 * Validate REST backup worker permission with the worker token.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	public function rest_validate_backup_worker_permission( $request ) {
		$backup_id    = $this->get_backup_worker_rest_request_value( $request, 'backup_id' );
		$nonce        = $this->get_backup_worker_rest_request_value( $request, 'nonce' );
		$worker_token = $this->get_backup_worker_rest_request_value( $request, 'worker_token' );
		$backup_type  = $this->get_backup_worker_rest_request_value( $request, 'backup_type', 'full' );

		$context = $this->get_backup_worker_context( $backup_id, $backup_type, $nonce, $worker_token );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		return true;
	}

	/**
	 * REST fallback: process backup worker.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_process_backup_worker( $request ) {
		$backup_id    = $this->get_backup_worker_rest_request_value( $request, 'backup_id' );
		$nonce        = $this->get_backup_worker_rest_request_value( $request, 'nonce' );
		$worker_token = $this->get_backup_worker_rest_request_value( $request, 'worker_token' );
		$backup_type  = $this->get_backup_worker_rest_request_value( $request, 'backup_type', 'full' );

		$context = $this->get_backup_worker_context( $backup_id, $backup_type, $nonce, $worker_token );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		$result = $this->run_backup_worker_context( $context['backup_id'], $context['backup_type'], $context['backup_state'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'success'   => true,
				'backup_id' => $context['backup_id'],
			),
			200
		);
	}

	/**
	 * AJAX: Process backup asynchronously (loopback handler)
	 *
	 * This endpoint is called via non-blocking loopback request when
	 * Action Scheduler is not available. It runs the backup process
	 * in a separate PHP request.
	 *
	 * @since 8.7.0
	 */
	public function ajax_process_backup_async() {
		$backup_id    = $this->get_backup_worker_request_value( 'backup_id' );
		$nonce        = $this->get_backup_worker_request_value( 'nonce' );
		$worker_token = $this->get_backup_worker_request_value( 'worker_token' );
		$backup_type = $this->get_backup_worker_request_value( 'backup_type', 'full' );

		$context = $this->get_backup_worker_context( $backup_id, $backup_type, $nonce, $worker_token );
		if ( is_wp_error( $context ) ) {
			$error_data = $context->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 400;
			$status = $status > 0 ? $status : 400;
			wp_die( esc_html( $context->get_error_message() ), esc_html__( 'Backup worker request failed', 'admin-site-enhancements' ), array( 'response' => $status ) );
		}

		$this->run_backup_worker_context( $context['backup_id'], $context['backup_type'], $context['backup_state'] );

		wp_die(); // End the request cleanly
	}

	/**
	 * AJAX: Run one bounded backup chunk inline (browser-driven stepper).
	 *
	 * Used when loopback worker spawn fails (e.g. WordPress Studio / php-wasm
	 * serializing PHP workers) so the admin browser can drive the backup.
	 *
	 * @since 8.7.0
	 */
	public function ajax_step_backup_worker() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		if ( '' === $backup_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid backup ID.', 'admin-site-enhancements' ) ) );
		}

		$backup_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $backup_state ) {
			$backup_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $backup_state || ! is_array( $backup_state ) ) {
			wp_send_json_error( array( 'message' => __( 'Backup not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$status = isset( $backup_state['status'] ) ? sanitize_key( (string) $backup_state['status'] ) : '';
		if ( in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
			wp_send_json_success( $backup_state );
		}

		$backup_dir = isset( $backup_state['backup_dir'] ) ? (string) $backup_state['backup_dir'] : $this->helper->get_backup_directory();
		$heartbeat_at  = isset( $backup_state['heartbeat_at'] ) ? (int) $backup_state['heartbeat_at'] : 0;
		$updated_at    = isset( $backup_state['updated_at'] ) ? (int) $backup_state['updated_at'] : 0;
		$last_activity = max( $heartbeat_at, $updated_at );
		$lock_active   = $this->is_policy_backup_worker_lock_active( $backup_id, $backup_dir );

		if ( $lock_active && $last_activity > 0 && ( time() - $last_activity ) < 30 ) {
			$backup_state['worker_active'] = true;
			wp_send_json_success( $backup_state );
		}

		$backup_type = isset( $backup_state['type'] ) ? sanitize_key( (string) $backup_state['type'] ) : 'full';
		if ( ! in_array( $backup_type, array( 'full', 'database', 'files' ), true ) ) {
			$backup_type = 'full';
		}

		$first_stepper_activation = empty( $backup_state['browser_stepper'] );
		$now_ts                   = time();
		$backup_state['browser_stepper'] = true;
		$backup_state['worker_seen_at']  = $now_ts;
		$backup_state['heartbeat_at']    = $now_ts;
		$backup_state['updated_at']      = $now_ts;
		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );
		$this->helper->save_backup_state_file( $backup_id, $backup_state, $backup_dir );

		if ( $first_stepper_activation && class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'backup',
				'info',
				__( 'Backup switched to browser-driven worker mode because loopback spawn did not start the worker.', 'admin-site-enhancements' ),
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$backup_state,
					array(
						'failure_context' => 'browser_stepper_activated',
					)
				)
			);
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$backup = new ASENHA_Site_Backup_Backup();
		try {
			$result = $backup->process_backup( $backup_id, $backup_type, false );
		} catch ( Throwable $e ) {
			$result = new WP_Error(
				'asenha_backup_stepper_exception',
				sanitize_text_field( (string) $e->getMessage() )
			);
		}

		if ( is_wp_error( $result ) && 'backup_cancelled' !== $result->get_error_code() ) {
			$error_message = sanitize_text_field( (string) $result->get_error_message() );
			if ( '' === $error_message ) {
				$error_message = __( 'Backup worker failed to run.', 'admin-site-enhancements' );
			}

			$fail_state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $fail_state ) {
				$fail_state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			if ( is_array( $fail_state ) ) {
				$fail_status = isset( $fail_state['status'] ) ? sanitize_key( (string) $fail_state['status'] ) : '';
				if ( ! in_array( $fail_status, array( 'failed', 'cancelled', 'completed' ), true ) ) {
					$fail_dir = isset( $fail_state['backup_dir'] ) ? (string) $fail_state['backup_dir'] : $this->helper->get_backup_directory();
					$fail_state['status']        = 'failed';
					$fail_state['current_step']  = 'error';
					$fail_state['message']       = $error_message;
					$fail_state['error']         = $error_message;
					$fail_state['updated_at']    = time();
					$fail_state['heartbeat_at']  = time();
					$fail_state['sub_progress']  = array(
						'current' => 0,
						'total'   => 0,
						'label'   => 'error',
					);
					set_transient( 'asenha_backup_state_' . $backup_id, $fail_state, HOUR_IN_SECONDS );
					$this->helper->save_backup_state_file( $backup_id, $fail_state, $fail_dir );
				}
			}
		}

		$fresh_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $fresh_state ) {
			$fresh_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( ! is_array( $fresh_state ) ) {
			$fresh_state = $backup_state;
		}

		wp_send_json_success( $fresh_state );
	}

	/**
	 * AJAX: Process restore asynchronously (loopback handler)
	 *
	 * This endpoint is called via non-blocking loopback request when
	 * Action Scheduler is not available. It runs the restore process
	 * in a separate PHP request.
	 *
	 * @since 8.7.0
	 */
	public function ajax_process_restore_async() {
		// Verify nonce (using GET since this is a loopback request)
		$restore_id = isset( $_GET['restore_id'] ) ? sanitize_text_field( wp_unslash( $_GET['restore_id'] ) ) : '';
		$nonce      = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

		if ( empty( $restore_id ) || ! wp_verify_nonce( $nonce, 'asenha_async_restore_' . $restore_id ) ) {
			wp_die( 'Security check failed.', 'Forbidden', array( 'response' => 403 ) );
		}

		// Ensure the script continues even if user disconnects (e.g., nginx 502 gateway timeout).
		// This is critical for database restores that exceed gateway timeout limits.
		ignore_user_abort( true );

		$filename       = $this->get_request_filename_basename( $_GET, 'filename' );
		$components_str = isset( $_GET['components'] ) ? sanitize_text_field( wp_unslash( $_GET['components'] ) ) : 'all';
		$components     = explode( ',', $components_str );

		// Verify restore state exists (confirms this is a legitimate request).
		// State-file-first so the async worker can continue even if transients are unavailable.
		$restore_state = $this->helper->find_restore_state_file( $restore_id );
		if ( false === $restore_state ) {
			$restore_state = get_transient( 'asenha_restore_state_' . $restore_id );
		}
		if ( false === $restore_state || ! is_array( $restore_state ) ) {
			wp_die( 'Invalid restore request.', 'Bad Request', array( 'response' => 400 ) );
		}

		// Prefer values from persisted state (reduces dependency on query args).
		if ( ! empty( $restore_state['filename'] ) ) {
			$filename = $this->sanitize_backup_filename_basename( $restore_state['filename'] );
		}
		if ( ! empty( $restore_state['components'] ) && is_array( $restore_state['components'] ) ) {
			$components = array_map( 'sanitize_text_field', $restore_state['components'] );
		}

		// Increase execution time limit for restore process
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Run the restore.
		try {
			$restore = new ASENHA_Site_Backup_Restore();
			$result  = $restore->process_restore( $restore_id, $filename, $components, true );
			if ( is_wp_error( $result ) ) {
				$this->mark_async_restore_failed( $restore_id, $restore_state, $result->get_error_message() );
			}
		} catch ( Throwable $e ) {
			$this->log_async_restore_throwable( $restore_id, $filename, $e );
			$this->mark_async_restore_failed( $restore_id, $restore_state, $this->get_async_restore_throwable_user_message( $e ) );
		}

		wp_die(); // End the request cleanly
	}

	/**
	 * Mark an async restore as failed when the loopback worker exits before the restore engine can update state.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id    Restore ID.
	 * @param array  $restore_state Existing restore state.
	 * @param string $message       Failure message.
	 * @return void
	 */
	private function mark_async_restore_failed( $restore_id, $restore_state, $message ) {
		$restore_id    = sanitize_text_field( (string) $restore_id );
		$restore_state = is_array( $restore_state ) ? $restore_state : array();
		$message       = trim( preg_replace( '/\s+/', ' ', (string) $message ) );
		if ( '' === $message ) {
			$message = __( 'Restore failed before it could continue.', 'admin-site-enhancements' );
		}
		$message = substr( sanitize_text_field( $message ), 0, 800 );

		$backup_dir = ! empty( $restore_state['backup_dir'] ) && is_string( $restore_state['backup_dir'] )
			? (string) $restore_state['backup_dir']
			: '';
		if ( '' === $backup_dir ) {
			try {
				$mapped_dir = $this->helper->get_restore_dir_mapping( $restore_id );
				if ( is_string( $mapped_dir ) ) {
					$backup_dir = $mapped_dir;
				}
			} catch ( Throwable $e ) {
				$backup_dir = '';
			}
		}

		$updates = array(
			'status'       => 'failed',
			'current_step' => 'error',
			'message'      => $message,
			'error'        => $message,
			'last_update'  => time(),
		);
		$restore_state = array_merge( $restore_state, $updates );

		try {
			set_transient( 'asenha_restore_state_' . $restore_id, $restore_state, HOUR_IN_SECONDS );
		} catch ( Throwable $e ) {
			// Best-effort failure reporting only.
		}

		try {
			if ( ! empty( $backup_dir ) ) {
				$this->helper->save_restore_state_file( $restore_id, $restore_state, $backup_dir );
			}
		} catch ( Throwable $e ) {
			// Best-effort failure reporting only.
		}

		if ( ! empty( $restore_state['public_progress_relpath'] ) && is_string( $restore_state['public_progress_relpath'] ) ) {
			try {
				$this->helper->write_public_restore_progress_file(
					$restore_state['public_progress_relpath'],
					array(
						'id'           => $restore_id,
						'status'       => 'failed',
						'progress'     => isset( $restore_state['progress'] ) ? (int) $restore_state['progress'] : 0,
						'current_step' => 'error',
						'message'      => $message,
						'error'        => $message,
						'last_update'  => time(),
						'sub_progress' => array(
							'label' => 'error',
						),
					)
				);
			} catch ( Throwable $e ) {
				// Best-effort failure reporting only.
			}
		}
	}

	/**
	 * Log an uncaught async restore Throwable with details useful for diagnosis.
	 *
	 * @since 8.7.0
	 *
	 * @param string    $restore_id Restore ID.
	 * @param string    $filename   Backup filename.
	 * @param Throwable $throwable  Throwable instance.
	 * @return void
	 */
	private function log_async_restore_throwable( $restore_id, $filename, Throwable $throwable ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		try {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'restore',
				'failed',
				__( 'Async restore worker failed before the restore engine could complete.', 'admin-site-enhancements' ),
				array(
					'restore_id'        => sanitize_text_field( (string) $restore_id ),
					'filename'          => $this->sanitize_backup_filename_basename( (string) $filename ),
					'throwable_class'   => get_class( $throwable ),
					'throwable_message' => $this->redact_async_restore_diagnostic_value( $throwable->getMessage() ),
					'throwable_file'    => $throwable->getFile(),
					'throwable_line'    => (int) $throwable->getLine(),
				)
			);
		} catch ( Throwable $e ) {
			// Avoid masking the original async restore failure.
		}
	}

	/**
	 * Build a safe user-facing message for an uncaught async restore Throwable.
	 *
	 * @since 8.7.0
	 *
	 * @param Throwable $throwable Throwable instance.
	 * @return string
	 */
	private function get_async_restore_throwable_user_message( Throwable $throwable ) {
		$message = trim( preg_replace( '/\s+/', ' ', (string) $throwable->getMessage() ) );
		$message = sanitize_text_field( $message );

		if ( '' !== $message && $this->is_async_restore_message_safe_for_ui( $message ) ) {
			/* translators: %s: sanitized restore failure message. */
			return sprintf( __( 'Restore failed before it could continue: %s', 'admin-site-enhancements' ), $message );
		}

		return __( 'Restore failed before it could continue. Please check the backup logs for details.', 'admin-site-enhancements' );
	}

	/**
	 * Check if a Throwable message is safe enough to show in the UI.
	 *
	 * @since 8.7.0
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private function is_async_restore_message_safe_for_ui( $message ) {
		$message = (string) $message;
		if ( '' === $message ) {
			return false;
		}

		$sensitive_patterns = array(
			'/\b(access|refresh|bearer|token|secret|password|passphrase|authorization)\b/i',
			'/[A-Za-z]:\\\\/',
			'#/(?:Users|home|var|private|tmp|wp-content)/#i',
			'#https?://#i',
		);

		foreach ( $sensitive_patterns as $pattern ) {
			if ( preg_match( $pattern, $message ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Redact sensitive-looking values before writing diagnostics to the backup log.
	 *
	 * @since 8.7.0
	 *
	 * @param string $value Diagnostic value.
	 * @return string
	 */
	private function redact_async_restore_diagnostic_value( $value ) {
		$value = (string) $value;
		$value = preg_replace( '/(access_token|refresh_token|token|secret|password|passphrase|authorization)(["\'\s:=]+)[^"\'\s,&]+/i', '$1$2[redacted]', $value );
		return sanitize_text_field( (string) $value );
	}

	/**
	 * AJAX: Detect package information
	 *
	 * Analyzes an uploaded/selected package and returns its metadata
	 * including source URL for search/replace configuration.
	 *
	 * @since 8.7.0
	 */
	public function ajax_detect_package_info() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$filename = $this->get_request_filename_basename( $_POST, 'filename' );

		if ( empty( $filename ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid filename.', 'admin-site-enhancements' ) ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$package_path = $backup_dir . '/' . $filename;

		// Verify file exists
		if ( ! file_exists( $package_path ) ) {
			wp_send_json_error( array( 'message' => __( 'Package file not found.', 'admin-site-enhancements' ) ) );
		}

		// Multipart package: return a minimal info payload (manifest is inside the assembled ZIP and will
		// be auto-detected during migration import). This avoids expensive assembly during preview.
		$meta_suffix = '.parts.json';
		if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $package_path );
			if ( is_wp_error( $meta ) ) {
				wp_send_json_error( array( 'message' => $meta->get_error_message() ) );
			}

			$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
			$created_at  = isset( $meta['created_at'] ) ? (string) $meta['created_at'] : '';
			$parts       = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();

			$source_url     = isset( $meta['site_url'] ) ? esc_url_raw( (string) $meta['site_url'] ) : '';
			$source_home_url = isset( $meta['home_url'] ) ? esc_url_raw( (string) $meta['home_url'] ) : '';
			$source_path    = isset( $meta['abspath'] ) ? (string) $meta['abspath'] : '';
			$source_wp_version = isset( $meta['wp_version'] ) ? sanitize_text_field( (string) $meta['wp_version'] ) : '';
			$source_db_prefix  = isset( $meta['db_prefix'] ) ? sanitize_text_field( (string) $meta['db_prefix'] ) : '';

			$url_change_detected = false;
			if ( ! empty( $source_url ) && $source_url !== get_site_url() ) {
				$url_change_detected = true;
			}

			$path_change_detected = false;
			if ( ! empty( $source_path ) && $source_path !== ABSPATH ) {
				$path_change_detected = true;
			}

			wp_send_json_success( array(
				'url_change_detected'      => $url_change_detected,
				'path_change_detected'     => $path_change_detected,
				'source_url'               => $source_url,
				'destination_url'          => get_site_url(),
				'source_path'              => $source_path,
				'destination_path'         => ABSPATH,
				'source_home_url'          => $source_home_url,
				'destination_home_url'     => get_home_url(),
				'source_wp_version'        => $source_wp_version,
				'source_db_prefix'         => $source_db_prefix,
				'package_type'             => __( 'Multi-part', 'admin-site-enhancements' ),
				'created_at'               => $created_at ? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), strtotime( $created_at ) ) : '',
				'multipart'                => array(
					'total_bytes'  => $total_bytes,
					'total_parts'  => count( $parts ),
				),
			) );
		}

		// Detect package info
		$migrate = new ASENHA_Site_Backup_Migrate();
		$info = $migrate->detect_url_changes( $package_path );

		if ( is_wp_error( $info ) ) {
			wp_send_json_error( array( 'message' => $info->get_error_message() ) );
		}

		wp_send_json_success( $info );
	}

	/**
	 * AJAX: Start migration
	 *
	 * Initiates the migration import process with search/replace configuration.
	 *
	 * @since 8.7.0
	 */
	public function ajax_start_migration() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$filename = $this->get_request_filename_basename( $_POST, 'filename' );
		$components = isset( $_POST['components'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['components'] ) ) : array( 'all' );
		$old_url = isset( $_POST['old_url'] ) ? esc_url_raw( wp_unslash( $_POST['old_url'] ) ) : '';
		$new_url = isset( $_POST['new_url'] ) ? esc_url_raw( wp_unslash( $_POST['new_url'] ) ) : get_site_url();
		$old_path = isset( $_POST['old_path'] ) ? sanitize_text_field( wp_unslash( $_POST['old_path'] ) ) : '';
		$new_path = isset( $_POST['new_path'] ) ? sanitize_text_field( wp_unslash( $_POST['new_path'] ) ) : '';
		$archive_passphrase = isset( $_POST['archive_passphrase'] ) ? (string) wp_unslash( $_POST['archive_passphrase'] ) : '';
		if ( '' === $archive_passphrase && isset( $_POST['archive_encryption_passphrase'] ) ) {
			$archive_passphrase = (string) wp_unslash( $_POST['archive_encryption_passphrase'] );
		}
		$old_path = trim( (string) $old_path );
		$new_path = trim( (string) $new_path );
		if ( '' !== $old_path ) {
			$old_path = wp_normalize_path( $old_path );
		}
		if ( '' !== $new_path ) {
			$new_path = wp_normalize_path( $new_path );
		}

		if ( empty( $filename ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid filename.', 'admin-site-enhancements' ) ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$file_path = $backup_dir . '/' . $filename;

		// Verify file exists
		if ( ! file_exists( $file_path ) ) {
			wp_send_json_error( array( 'message' => __( 'Package file not found.', 'admin-site-enhancements' ) ) );
		}

		$archive_encryption_meta = $this->get_archive_encryption_meta_from_artifact( $file_path, $filename );
		if ( ! empty( $archive_encryption_meta['archive_passphrase_required'] ) && '' === $archive_passphrase ) {
			wp_send_json_error( array( 'message' => __( 'Please enter the archive passphrase to import this package.', 'admin-site-enhancements' ) ) );
		}
		if (
			( ! empty( $archive_encryption_meta['archive_passphrase_required'] ) || '' !== $archive_passphrase )
			&& ( ! class_exists( 'ZipArchive' ) || ! method_exists( 'ZipArchive', 'setPassword' ) )
		) {
			wp_send_json_error( array( 'message' => __( 'Archive decryption is not supported on this server.', 'admin-site-enhancements' ) ) );
		}

		// Hard-block broken incremental chains early (defense in depth).
		$parsed = $this->helper->get_backup_type_from_filename( $filename );
		$is_incremental = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
		$backup_method  = '';
		$chain_id       = '';
		$base_filename  = '';
		$target_seq     = 0;
		$template_scope_hash = '';

		$meta_suffix = '.parts.json';
		$is_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );
		if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart = new ASENHA_Site_Backup_Multipart();
			$mm        = $multipart->read_meta_file( $file_path );
			if ( is_array( $mm ) ) {
				if ( isset( $mm['migration_source_options_sidecar'] ) ) {
					wp_send_json_error( array( 'message' => __( 'This archive uses an obsolete migration settings payload format and cannot be imported. Please create a new full backup and try again.', 'admin-site-enhancements' ) ) );
				}

				$backup_method       = isset( $mm['backup_method'] ) ? sanitize_key( (string) $mm['backup_method'] ) : '';
				$chain_id            = isset( $mm['chain_id'] ) ? sanitize_text_field( (string) $mm['chain_id'] ) : '';
				$base_filename        = isset( $mm['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $mm['base_filename'] ) : '';
				$target_seq           = isset( $mm['sequence'] ) ? max( 0, (int) $mm['sequence'] ) : 0;
				$template_scope_hash  = isset( $mm['template_scope_hash'] ) ? sanitize_text_field( (string) $mm['template_scope_hash'] ) : '';
			}
		} elseif ( class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			$archive  = new ASENHA_Site_Backup_Archive();
			$manifest = $archive->read_manifest( $file_path );
			if ( is_array( $manifest ) ) {
				if ( isset( $manifest['migration_source_options_sidecar'] ) ) {
					wp_send_json_error( array( 'message' => __( 'This archive uses an obsolete migration settings payload format and cannot be imported. Please create a new full backup and try again.', 'admin-site-enhancements' ) ) );
				}
				$missing_core_tables = $this->helper->get_missing_wordpress_core_tables_from_manifest( $manifest );
				if ( ! empty( $missing_core_tables ) ) {
					wp_send_json_error(
						array(
							'message' => sprintf(
								/* translators: %s: comma-separated list of missing WordPress core table keys. */
								__( 'Migration requires a database export that includes all required WordPress core tables. Missing tables: %s.', 'admin-site-enhancements' ),
								implode( ', ', $missing_core_tables )
							),
						)
					);
				}

				$backup_method       = isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : '';
				$chain_id            = isset( $manifest['chain_id'] ) ? sanitize_text_field( (string) $manifest['chain_id'] ) : '';
				$base_filename        = isset( $manifest['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '';
				$target_seq           = isset( $manifest['sequence'] ) ? max( 0, (int) $manifest['sequence'] ) : 0;
				$template_scope_hash  = isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '';
			}
		}

		if ( '' === $backup_method ) {
			$backup_method = $is_incremental ? 'incremental' : 'baseline';
		}

		if ( 'incremental' === $backup_method ) {
			if ( $target_seq <= 0 || '' === $template_scope_hash || ( '' === $chain_id && '' === $base_filename ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Invalid incremental package metadata. Please import the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ),
					)
				);
			}

			$group_key = '';
			if ( '' !== $chain_id ) {
				$group_key = 'cid:' . $chain_id;
			} else {
				$group_key = 'base:' . $this->normalize_imported_basename_for_match( $base_filename );
			}
			if ( '' !== $template_scope_hash ) {
				$group_key .= '|th:' . $template_scope_hash;
			}

			$baseline_present = false;
			$have_seq         = array();

			// Scan imported artifacts in backup_dir for this chain.
			try {
				$it = new DirectoryIterator( $backup_dir );
				foreach ( $it as $entry ) {
					if ( $entry->isDot() || ! $entry->isFile() ) {
						continue;
					}
					$name = (string) $entry->getFilename();
					if ( '' === $name ) {
						continue;
					}

					// Migration imports are stored as imported_*.
					if ( 0 !== strpos( $name, 'imported_' ) ) {
						continue;
					}

					$fn = $this->sanitize_backup_filename_basename( $name );
					if ( '' === $fn ) {
						continue;
					}

					$abs = $entry->getPathname();
					$bm  = '';
					$cid = '';
					$bf  = '';
					$ts  = '';
					$seq = 0;

					$is_meta2 = ( $meta_suffix === substr( $fn, -strlen( $meta_suffix ) ) );
					if ( $is_meta2 && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
						$multipart2 = new ASENHA_Site_Backup_Multipart();
						$mm2        = $multipart2->read_meta_file( $abs );
						if ( is_array( $mm2 ) ) {
							$bm  = isset( $mm2['backup_method'] ) ? sanitize_key( (string) $mm2['backup_method'] ) : '';
							$cid = isset( $mm2['chain_id'] ) ? sanitize_text_field( (string) $mm2['chain_id'] ) : '';
							$bf  = isset( $mm2['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $mm2['base_filename'] ) : '';
							$ts  = isset( $mm2['template_scope_hash'] ) ? sanitize_text_field( (string) $mm2['template_scope_hash'] ) : '';
							$seq = isset( $mm2['sequence'] ) ? max( 0, (int) $mm2['sequence'] ) : 0;
						}
					} elseif ( preg_match( '/\\.zip$/i', $fn ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
						$archive2  = new ASENHA_Site_Backup_Archive();
						$man2      = $archive2->read_manifest( $abs );
						if ( is_array( $man2 ) ) {
							$bm  = isset( $man2['backup_method'] ) ? sanitize_key( (string) $man2['backup_method'] ) : '';
							$cid = isset( $man2['chain_id'] ) ? sanitize_text_field( (string) $man2['chain_id'] ) : '';
							$bf  = isset( $man2['base_filename'] ) ? $this->sanitize_backup_filename_basename( (string) $man2['base_filename'] ) : '';
							$ts  = isset( $man2['template_scope_hash'] ) ? sanitize_text_field( (string) $man2['template_scope_hash'] ) : '';
							$seq = isset( $man2['sequence'] ) ? max( 0, (int) $man2['sequence'] ) : 0;
						}
					}

					// Default missing method from filename.
					if ( '' === $bm ) {
						$p2 = $this->helper->get_backup_type_from_filename( $fn );
						$bm = ( is_array( $p2 ) && ! empty( $p2['is_incremental'] ) ) ? 'incremental' : 'baseline';
					}

					$k = '';
					if ( '' !== $cid ) {
						$k = 'cid:' . $cid;
					} elseif ( '' !== $bf ) {
						$k = 'base:' . $this->normalize_imported_basename_for_match( $bf );
					}
					if ( '' !== $ts ) {
						$k .= '|th:' . $ts;
					}

					if ( '' === $k || $k !== $group_key ) {
						continue;
					}

					if ( 'baseline' === $bm ) {
						$baseline_present = true;
					} elseif ( 'incremental' === $bm && $seq > 0 && $seq <= $target_seq ) {
						$have_seq[ $seq ] = true;
					}
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Best-effort only.
			}

			if ( ! $baseline_present ) {
				wp_send_json_error(
					array(
						'message' => __( 'Cannot migrate this incremental package because the baseline archive is missing.', 'admin-site-enhancements' ),
					)
				);
			}

			for ( $s = 1; $s <= $target_seq; $s++ ) {
				if ( empty( $have_seq[ $s ] ) ) {
					wp_send_json_error(
						array(
							/* translators: %d: missing incremental sequence number */
							'message' => sprintf( __( 'Cannot migrate: incremental #%d is missing. Please import the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ), (int) $s ),
						)
					);
				}
			}
		}

		// Generate migration ID
		$migration_id = wp_generate_uuid4();
		if ( '' !== $archive_passphrase ) {
			$saved_secret = $this->helper->save_operation_secret( $migration_id, $archive_passphrase, $backup_dir );
			if ( ! $saved_secret ) {
				wp_send_json_error( array( 'message' => __( 'Failed to securely store the archive passphrase.', 'admin-site-enhancements' ) ) );
			}
		}

		// Create a tokenized, web-accessible progress JSON file path so the browser can
		// continue polling progress even when admin-ajax.php is temporarily unavailable
		// during database import (core tables being dropped/recreated).
		$public_progress_token   = wp_generate_password( 20, false, false );
		$public_progress_relpath = 'asenha-migration-progress/migration_progress_' . $migration_id . '_' . $public_progress_token . '.json';
		$public_progress_url     = $this->helper->wp_content_relpath_to_url( $public_progress_relpath );

		// Persist migration_id -> backup_dir mapping in a fixed location (WP_CONTENT_DIR)
		// so progress polling can reliably find the state file even if the database
		// is imported and backup_hash/options change mid-migration.
		$this->helper->save_restore_dir_mapping( $migration_id, $backup_dir );
		// Build search/replace config
		$search_replace_config = array(
			'old_url'  => $old_url,
			'new_url'  => $new_url,
			'old_path' => $old_path,
			'new_path' => $new_path,
		);

		// Store migration state
		$migration_state = array(
			'id'                      => $migration_id,
			'filename'                => $filename,
			'components'              => $components,
			'search_replace_config'   => $search_replace_config,
			'status'                  => 'starting',
			'finalized'               => false,
			'progress'                => 0,
			'started_at'              => time(),
			'current_step'            => 'initializing',
			'message'                 => __( 'Initializing migration', 'admin-site-enhancements' ),
			'backup_dir'              => $backup_dir,
			'archive_encryption_enabled' => ! empty( $archive_encryption_meta['archive_encryption_enabled'] ),
			'archive_encryption_algo' => ! empty( $archive_encryption_meta['archive_encryption_algo'] ) ? $archive_encryption_meta['archive_encryption_algo'] : '',
			'archive_passphrase_required' => ! empty( $archive_encryption_meta['archive_passphrase_required'] ),
			'public_progress_relpath' => $public_progress_relpath,
			'public_progress_url'     => $public_progress_url,
		);

		set_transient( 'asenha_migration_state_' . $migration_id, $migration_state, HOUR_IN_SECONDS );

		// Also save to file for reliability
		$this->helper->save_restore_state_file( $migration_id, $migration_state, $backup_dir );

		// Initialize the public (static) progress file so the browser can immediately
		// begin polling it if admin-ajax.php becomes unavailable during DB import.
		$public_payload = array(
			'id'           => $migration_id,
			'status'       => 'starting',
			'finalized'    => false,
			'progress'     => 0,
			'current_step' => 'initializing',
			'last_update'  => time(),
			'sub_progress' => array(
				'label' => 'starting',
			),
		);
		$this->helper->write_public_migration_progress_file( $public_progress_relpath, $public_payload );

		// Spawn async request
		$this->helper->spawn_migration_request( $migration_id, $filename, $components, $search_replace_config );

		wp_send_json_success( array(
			'migration_id' => $migration_id,
			'message'      => __( 'Migration started.', 'admin-site-enhancements' ),
			'public_progress_url' => $public_progress_url,
		) );
	}

	/**
	 * AJAX: Get migration progress
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_migration_progress() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$migration_id = isset( $_POST['migration_id'] ) ? sanitize_text_field( wp_unslash( $_POST['migration_id'] ) ) : '';

		if ( empty( $migration_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid migration ID.', 'admin-site-enhancements' ) ) );
		}

		$migration_state = false;

		// State-file-first: the file persists through database import and auth/session issues.
		// Use the mapping file fast-path first to avoid full directory scans on every poll.
		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}

		// If not found via mapping, try the multi-location finder (mapping/current/all dirs).
		if ( false === $migration_state ) {
			$migration_state = $this->helper->find_restore_state_file( $migration_id );
		}

		// Best-effort fallback: some hosts may prevent file writes; try transient last.
		if ( false === $migration_state ) {
			$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$migration_state = $transient_state;
			}
		}

		if ( false === $migration_state ) {
			wp_send_json_error( array( 'message' => __( 'Migration not found or expired.', 'admin-site-enhancements' ) ) );
		}

		// Stall-detection keepalive: if the migration worker appears stalled (last_update
		// is older than 60 seconds and status is still running/starting), re-spawn the
		// migration worker. This ensures that even if a single loopback spawn fails,
		// the next progress poll will restart the chain.
		if ( is_array( $migration_state ) ) {
			$this->maybe_respawn_stalled_migration( $migration_id, $migration_state );
			$this->maybe_tick_stalled_migration_from_poll( $migration_id, $migration_state );

			$refreshed_migration_state = false;
			if ( false !== $mapped_dir && is_string( $mapped_dir ) && '' !== $mapped_dir ) {
				$refreshed_migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
			}
			if ( false === $refreshed_migration_state ) {
				$refreshed_migration_state = $this->helper->find_restore_state_file( $migration_id );
			}
			if ( false === $refreshed_migration_state ) {
				$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
				if ( false !== $transient_state && is_array( $transient_state ) ) {
					$refreshed_migration_state = $transient_state;
				}
			}
			if ( false !== $refreshed_migration_state && is_array( $refreshed_migration_state ) ) {
				$migration_state = $refreshed_migration_state;
			}
		}

		// Best-effort: if the UI has successfully polled a final state once, schedule a cron cleanup
		// as a fallback (e.g., tab closed immediately after completion). This complements the
		// UI-triggered cleanup + plugins_loaded GC.
		if ( is_array( $migration_state ) ) {
			$status   = isset( $migration_state['status'] ) ? (string) $migration_state['status'] : '';
			$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
			if ( $is_final ) {
				$backup_dir_for_cleanup = '';
				if ( false !== $mapped_dir && is_string( $mapped_dir ) && '' !== $mapped_dir ) {
					$backup_dir_for_cleanup = $mapped_dir;
				} elseif ( ! empty( $migration_state['backup_dir'] ) && is_string( $migration_state['backup_dir'] ) ) {
					$backup_dir_for_cleanup = (string) $migration_state['backup_dir'];
				} else {
					$backup_dir_for_cleanup = (string) $this->helper->get_backup_directory();
				}
				$backup_dir_for_cleanup = rtrim( $backup_dir_for_cleanup, "/\\ \t\n\r\0\x0B" );

				$next = wp_next_scheduled( 'asenha_cleanup_restore_state', array( $migration_id, $backup_dir_for_cleanup ) );
				if ( false === $next ) {
					wp_schedule_single_event(
						time() + ( 2 * MINUTE_IN_SECONDS ),
						'asenha_cleanup_restore_state',
						array( $migration_id, $backup_dir_for_cleanup )
					);
				}
			}
		}

		wp_send_json_success( $migration_state );
	}

	/**
	 * AJAX: Get migration progress without authentication
	 *
	 * Used after database restore invalidates session.
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_migration_progress_noauth() {
		$migration_id = isset( $_POST['migration_id'] ) ? sanitize_text_field( wp_unslash( $_POST['migration_id'] ) ) : '';

		// Validate migration_id format (must be a valid UUID)
		if ( empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid migration ID.', 'admin-site-enhancements' ) ) );
		}

		$migration_state = false;

		// State-file-first: the file persists through database import and auth/session issues.
		// Use the mapping file fast-path first to avoid full directory scans on every poll.
		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}

		// If not found via mapping, try the multi-location finder (mapping/current/all dirs).
		if ( false === $migration_state ) {
			$migration_state = $this->helper->find_restore_state_file( $migration_id );
		}

		// Best-effort fallback: some hosts may prevent file writes; try transient last.
		if ( false === $migration_state ) {
			$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$migration_state = $transient_state;
			}
		}

		if ( false === $migration_state ) {
			wp_send_json_error( array( 'message' => __( 'Migration not found or expired.', 'admin-site-enhancements' ) ) );
		}

		// Stall-detection keepalive (same as authenticated endpoint).
		if ( is_array( $migration_state ) ) {
			$this->maybe_respawn_stalled_migration( $migration_id, $migration_state );
			$this->maybe_tick_stalled_migration_from_poll( $migration_id, $migration_state );

			$refreshed_migration_state = false;
			$mapped_dir_for_refresh    = $this->helper->get_restore_dir_mapping( $migration_id );
			if ( false !== $mapped_dir_for_refresh ) {
				$refreshed_migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir_for_refresh );
			}
			if ( false === $refreshed_migration_state ) {
				$refreshed_migration_state = $this->helper->find_restore_state_file( $migration_id );
			}
			if ( false === $refreshed_migration_state ) {
				$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
				if ( false !== $transient_state && is_array( $transient_state ) ) {
					$refreshed_migration_state = $transient_state;
				}
			}
			if ( false !== $refreshed_migration_state && is_array( $refreshed_migration_state ) ) {
				$migration_state = $refreshed_migration_state;
			}
		}

		// Best-effort cron fallback: schedule cleanup after the UI has seen a final state.
		if ( is_array( $migration_state ) ) {
			$status   = isset( $migration_state['status'] ) ? (string) $migration_state['status'] : '';
			$is_final = in_array( $status, array( 'completed', 'failed', 'cancelled' ), true );
			if ( $is_final ) {
				$backup_dir_for_cleanup = '';
				$mapped_dir_for_cleanup = $this->helper->get_restore_dir_mapping( $migration_id );
				if ( false !== $mapped_dir_for_cleanup && is_string( $mapped_dir_for_cleanup ) && '' !== $mapped_dir_for_cleanup ) {
					$backup_dir_for_cleanup = $mapped_dir_for_cleanup;
				} elseif ( ! empty( $migration_state['backup_dir'] ) && is_string( $migration_state['backup_dir'] ) ) {
					$backup_dir_for_cleanup = (string) $migration_state['backup_dir'];
				} else {
					$backup_dir_for_cleanup = (string) $this->helper->get_backup_directory();
				}
				$backup_dir_for_cleanup = rtrim( $backup_dir_for_cleanup, "/\\ \t\n\r\0\x0B" );

				$next = wp_next_scheduled( 'asenha_cleanup_restore_state', array( $migration_id, $backup_dir_for_cleanup ) );
				if ( false === $next ) {
					wp_schedule_single_event(
						time() + ( 2 * MINUTE_IN_SECONDS ),
						'asenha_cleanup_restore_state',
						array( $migration_id, $backup_dir_for_cleanup )
					);
				}
			}
		}

		wp_send_json_success( $migration_state );
	}

	/**
	 * Re-spawn the migration worker if the migration appears stalled.
	 *
	 * Called during progress polling to detect and recover from broken loopback
	 * chains. If the migration state has not been updated for more than 60 seconds
	 * and the status is still running/starting (not a final state), a new worker
	 * is spawned as a keepalive.
	 *
	 * Rate-limited to one re-spawn per 45 seconds per migration to avoid flooding
	 * the server with duplicate workers.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id    Migration ID (UUID).
	 * @param array  $migration_state Current migration state array.
	 * @return void
	 */
	private function maybe_respawn_stalled_migration( $migration_id, $migration_state ) {
		if ( ! is_array( $migration_state ) || empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			return;
		}

		$status      = isset( $migration_state['status'] ) ? (string) $migration_state['status'] : '';
		$last_update = isset( $migration_state['last_update'] ) ? (int) $migration_state['last_update'] : 0;
		$now         = time();

		// Only act on non-final, active states.
		$active_statuses = array( 'running', 'starting' );
		if ( ! in_array( $status, $active_statuses, true ) ) {
			return;
		}

		// Database step uses a dedicated keepalive path that can re-kick the standalone runner.
		$current_step = isset( $migration_state['current_step'] ) ? (string) $migration_state['current_step'] : '';
		if ( 'database' === $current_step ) {
			$this->maybe_kick_stalled_migration_db_runner_from_poll( $migration_id, $migration_state );
			return;
		}

		// Adaptive thresholds: the files step uses shorter stale/throttle durations
		// because each chunk targets ~20 seconds, so a broken loopback chain is
		// detectable sooner than for heavier steps like search-replace or cleanup.
		$stale_threshold   = ( 'files' === $current_step ) ? 30 : 60;
		$throttle_duration = ( 'files' === $current_step ) ? 20 : 45;

		if ( $last_update <= 0 || ( $now - $last_update ) < $stale_threshold ) {
			return;
		}

		// Rate-limit: use a transient to avoid spawning multiple keepalive workers.
		$throttle_key = 'asenha_migration_keepalive_' . $migration_id;
		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}

		set_transient( $throttle_key, 1, $throttle_duration );
		error_log( 'ASE Migration Keepalive: respawn requested for migration_id=' . $migration_id . ', step=' . $current_step . ', source=progress_poll, stale_seconds=' . ( $now - $last_update ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		// Re-spawn the migration worker.
		$spawned = $this->helper->spawn_migration_request( $migration_id );
		if ( ! $spawned ) {
			error_log( 'ASE Migration Keepalive: spawn failed for migration_id=' . $migration_id . ', step=' . $current_step . ', last_update=' . $last_update ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Re-kick Migration DB runner when database-step state appears stale.
	 *
	 * This server-side fallback complements browser keepalive and helps when runner
	 * self-spawn loopback is unreliable on specific hosts.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id    Migration ID (UUID).
	 * @param array  $migration_state Current migration state array.
	 * @return void
	 */
	private function maybe_kick_stalled_migration_db_runner_from_poll( $migration_id, $migration_state ) {
		if ( ! is_array( $migration_state ) || empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			return;
		}

		$status       = isset( $migration_state['status'] ) ? (string) $migration_state['status'] : '';
		$current_step = isset( $migration_state['current_step'] ) ? (string) $migration_state['current_step'] : '';
		$last_update  = isset( $migration_state['last_update'] ) ? (int) $migration_state['last_update'] : 0;
		$now          = time();

		if ( ! in_array( $status, array( 'running', 'starting' ), true ) || 'database' !== $current_step ) {
			return;
		}

		$stale_threshold = 30;
		if ( $last_update <= 0 || ( $now - $last_update ) < $stale_threshold ) {
			return;
		}

		$throttle_key = 'asenha_migration_db_runner_keepalive_' . $migration_id;
		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}
		set_transient( $throttle_key, 1, 8 );

		$runner_url      = ! empty( $migration_state['db_runner_url'] ) ? esc_url_raw( (string) $migration_state['db_runner_url'] ) : '';
		$runner_token    = ! empty( $migration_state['db_runner_token'] ) ? (string) $migration_state['db_runner_token'] : '';
		$runner_filename = ! empty( $migration_state['db_runner_filename'] ) ? sanitize_file_name( (string) $migration_state['db_runner_filename'] ) : '';

		if ( ! empty( $runner_filename ) ) {
			$normalized_runner_url = $this->helper->normalize_migration_db_runner_url( $runner_filename, $runner_url );
			if ( ! empty( $normalized_runner_url ) ) {
				$runner_url = $normalized_runner_url;
			}
		}

		if ( empty( $runner_url ) || empty( $runner_token ) ) {
			return;
		}

		$sent = $this->helper->spawn_migration_db_runner_request( $runner_url, $migration_id, $runner_token );
		if ( ! $sent ) {
			error_log( 'ASE Migration DB Runner Keepalive: kick failed for migration_id=' . $migration_id . ', stale_seconds=' . ( $now - $last_update ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		$migration_state['db_runner_url']          = $runner_url;
		$migration_state['db_runner_kick_last_at'] = $now;
		$migration_state['db_runner_kick_count']   = isset( $migration_state['db_runner_kick_count'] ) ? ( (int) $migration_state['db_runner_kick_count'] + 1 ) : 1;

		@set_transient( 'asenha_migration_state_' . $migration_id, $migration_state, HOUR_IN_SECONDS ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$backup_dir = '';
		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir && is_string( $mapped_dir ) && '' !== $mapped_dir ) {
			$backup_dir = $mapped_dir;
		} elseif ( ! empty( $migration_state['backup_dir'] ) && is_string( $migration_state['backup_dir'] ) ) {
			$backup_dir = (string) $migration_state['backup_dir'];
		}
		if ( '' !== $backup_dir ) {
			$this->helper->save_restore_state_file( $migration_id, $migration_state, $backup_dir );
		}
	}

	/**
	 * Run one bounded migration chunk directly from a progress poll request.
	 *
	 * This is a fallback when loopback worker chaining is unreliable. It is throttled
	 * and only runs for stale active migrations outside the database step.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id    Migration ID (UUID).
	 * @param array  $migration_state Current migration state.
	 * @return void
	 */
	private function maybe_tick_stalled_migration_from_poll( $migration_id, $migration_state ) {
		if ( ! is_array( $migration_state ) || empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			return;
		}

		$status      = isset( $migration_state['status'] ) ? (string) $migration_state['status'] : '';
		$current_step = isset( $migration_state['current_step'] ) ? (string) $migration_state['current_step'] : '';
		$last_update = isset( $migration_state['last_update'] ) ? (int) $migration_state['last_update'] : 0;
		$now         = time();

		if ( ! in_array( $status, array( 'running', 'starting' ), true ) ) {
			return;
		}
		if ( 'database' === $current_step ) {
			return;
		}

		$stale_threshold = ( 'files' === $current_step ) ? 30 : 60;
		if ( $last_update <= 0 || ( $now - $last_update ) < $stale_threshold ) {
			return;
		}

		$tick_throttle_key = 'asenha_migration_poll_tick_' . $migration_id;
		if ( false !== get_transient( $tick_throttle_key ) ) {
			return;
		}
		set_transient( $tick_throttle_key, 1, 10 );
		error_log( 'ASE Migration Poll Tick: direct tick requested for migration_id=' . $migration_id . ', step=' . $current_step . ', source=progress_poll, stale_seconds=' . ( $now - $last_update ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		// Files extract is long-running; never run it inline inside a progress poll.
		// Spawn an async worker instead (migration lock prevents duplicate work).
		if ( 'files' === $current_step ) {
			$spawned = $this->helper->spawn_migration_request( $migration_id );
			error_log( 'ASE Migration Poll Tick: files step spawn-only for migration_id=' . $migration_id . ', spawned=' . ( $spawned ? '1' : '0' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return;
		}

		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		$this->helper->register_migration_fatal_recorder(
			$migration_id,
			( false !== $mapped_dir ) ? (string) $mapped_dir : ''
		);

		$filename = isset( $migration_state['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $migration_state['filename'] ) : '';
		$components = ( isset( $migration_state['components'] ) && is_array( $migration_state['components'] ) )
			? array_map( 'sanitize_text_field', $migration_state['components'] )
			: array( 'all' );
		$search_replace_config = ( isset( $migration_state['search_replace_config'] ) && is_array( $migration_state['search_replace_config'] ) )
			? $migration_state['search_replace_config']
			: array();

		$migrate = new ASENHA_Site_Backup_Migrate();
		$result  = $migrate->process_migration( $migration_id, $filename, $components, $search_replace_config, false );

		if ( is_wp_error( $result ) ) {
			error_log( 'ASE Migration Poll Tick: failed for migration_id=' . $migration_id . ', step=' . $current_step . ', error=' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		} else {
			error_log( 'ASE Migration Poll Tick: completed one bounded chunk for migration_id=' . $migration_id . ', step=' . $current_step ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * AJAX (noauth): Kick the standalone Migration DB Runner.
	 *
	 * This is used as a keepalive mechanism when the runner's self-spawn loopback
	 * fails on certain hosts. It is intentionally a noauth endpoint because the
	 * database import phase can invalidate auth/session state.
	 *
	 * Security model:
	 * - Requires an unguessable migration UUID (issued when migration starts).
	 * - Only kicks when state indicates we're in the database step and the runner
	 *   URL + token are present.
	 * - Rate-limited per migration_id via state file.
	 *
	 * @since 8.7.0
	 */
	public function ajax_kick_migration_db_runner_noauth() {
		$migration_id = isset( $_POST['migration_id'] ) ? sanitize_text_field( wp_unslash( $_POST['migration_id'] ) ) : '';

		// Validate migration_id format (must be a valid UUID).
		if ( empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid migration ID.', 'admin-site-enhancements' ) ) );
		}

		$migration_state = false;

		// State-file-first: use the mapping file fast-path first to avoid scans.
		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}

		if ( false === $migration_state ) {
			$migration_state = $this->helper->find_restore_state_file( $migration_id );
		}

		if ( false === $migration_state ) {
			$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$migration_state = $transient_state;
			}
		}

		if ( false === $migration_state || ! is_array( $migration_state ) ) {
			wp_send_json_error( array( 'message' => __( 'Migration not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$current_step = isset( $migration_state['current_step'] ) ? sanitize_key( (string) $migration_state['current_step'] ) : '';
		if ( 'database' !== $current_step ) {
			wp_send_json_success(
				array(
					'kicked'  => false,
					'message' => __( 'Migration is not in the database import step.', 'admin-site-enhancements' ),
				)
			);
		}

		$runner_url      = ! empty( $migration_state['db_runner_url'] ) ? esc_url_raw( (string) $migration_state['db_runner_url'] ) : '';
		$runner_token    = ! empty( $migration_state['db_runner_token'] ) ? (string) $migration_state['db_runner_token'] : '';
		$runner_filename = ! empty( $migration_state['db_runner_filename'] ) ? sanitize_file_name( (string) $migration_state['db_runner_filename'] ) : '';

		if ( ! empty( $runner_filename ) ) {
			$normalized_runner_url = $this->helper->normalize_migration_db_runner_url( $runner_filename, $runner_url );
			if ( ! empty( $normalized_runner_url ) ) {
				$runner_url = $normalized_runner_url;
				$migration_state['db_runner_url'] = $runner_url;
			}
		}

		if ( empty( $runner_url ) || empty( $runner_token ) ) {
			wp_send_json_success(
				array(
					'kicked'  => false,
					'message' => __( 'Migration DB runner is not available.', 'admin-site-enhancements' ),
				)
			);
		}

		// Rate limit kicks to avoid hammering the server.
		$now     = time();
		$last_at = isset( $migration_state['db_runner_kick_last_at'] ) ? (int) $migration_state['db_runner_kick_last_at'] : 0;
		if ( $last_at > 0 && ( $now - $last_at ) < 5 ) {
			wp_send_json_success(
				array(
					'kicked'      => false,
					'throttled'   => true,
					'message'     => __( 'Kick throttled.', 'admin-site-enhancements' ),
					'next_allowed' => ( $last_at + 5 ),
				)
			);
		}

		$sent = $this->helper->spawn_migration_db_runner_request( $runner_url, $migration_id, $runner_token );

		// Persist the kick timestamp for rate limiting, best-effort.
		$migration_state['db_runner_kick_last_at'] = $now;
		$migration_state['db_runner_kick_count']  = isset( $migration_state['db_runner_kick_count'] ) ? ( (int) $migration_state['db_runner_kick_count'] + 1 ) : 1;

		@set_transient( 'asenha_migration_state_' . $migration_id, $migration_state, HOUR_IN_SECONDS ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		// Save to file as well (survives DB import) if we can resolve the backup dir.
		$backup_dir = '';
		if ( false !== $mapped_dir && is_string( $mapped_dir ) && '' !== $mapped_dir ) {
			$backup_dir = $mapped_dir;
		} elseif ( ! empty( $migration_state['backup_dir'] ) && is_string( $migration_state['backup_dir'] ) ) {
			$backup_dir = (string) $migration_state['backup_dir'];
		}
		if ( '' !== $backup_dir ) {
			$this->helper->save_restore_state_file( $migration_id, $migration_state, $backup_dir );
		}

		wp_send_json_success(
			array(
				'kicked'  => (bool) $sent,
				'sent'    => (bool) $sent,
				'message' => $sent ? __( 'Migration DB runner kick sent.', 'admin-site-enhancements' ) : __( 'Failed to send Migration DB runner kick.', 'admin-site-enhancements' ),
			)
		);
	}

	/**
	 * AJAX: Re-kick the general migration worker during non-database phases.
	 *
	 * When the loopback `wp_remote_post` used by `spawn_migration_request()` fails
	 * after a file-extraction or search/replace chunk, the migration is permanently stuck.
	 * The JS poller detects this stall via `last_update` not advancing and calls this
	 * handler to re-spawn the migration worker.
	 *
	 * This is intentionally a noauth endpoint because it mirrors the pattern used by
	 * `ajax_kick_migration_db_runner_noauth()` and the migration worker itself
	 * (`asenha_process_migration_async`) which is also registered as nopriv.
	 *
	 * Security model:
	 * - Requires an unguessable migration UUID (issued when migration starts).
	 * - Only kicks when state indicates a non-final, non-database step.
	 * - Requires `last_update` to be at least 30 seconds stale (prevents abuse).
	 * - Rate-limited per migration_id via state file.
	 *
	 * @since 8.7.0
	 */
	public function ajax_kick_migration_worker_noauth() {
		$migration_id = isset( $_POST['migration_id'] ) ? sanitize_text_field( wp_unslash( $_POST['migration_id'] ) ) : '';

		// Validate migration_id format (must be a valid UUID).
		if ( empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid migration ID.', 'admin-site-enhancements' ) ) );
		}

		$migration_state = false;

		// State-file-first: use the mapping file fast-path first to avoid scans.
		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}

		if ( false === $migration_state ) {
			$migration_state = $this->helper->find_restore_state_file( $migration_id );
		}

		if ( false === $migration_state ) {
			$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$migration_state = $transient_state;
			}
		}

		if ( false === $migration_state || ! is_array( $migration_state ) ) {
			wp_send_json_error( array( 'message' => __( 'Migration not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$current_step = isset( $migration_state['current_step'] ) ? sanitize_key( (string) $migration_state['current_step'] ) : '';

		// Only kick non-database, non-final steps. The DB runner has its own kick handler.
		$final_steps = array( 'completed', 'failed', 'cancelled', 'redirect', 'database', '' );
		if ( in_array( $current_step, $final_steps, true ) ) {
			wp_send_json_success(
				array(
					'kicked'  => false,
					'message' => sprintf(
						/* translators: %s: current migration step name */
						__( 'Migration is in the "%s" step; worker kick not applicable.', 'admin-site-enhancements' ),
						$current_step
					),
				)
			);
		}

		// Stale guard: only kick when last_update is at least 30 seconds old.
		$last_update = isset( $migration_state['last_update'] ) ? (int) $migration_state['last_update'] : 0;
		$now         = time();
		if ( $last_update > 0 && ( $now - $last_update ) < 30 ) {
			wp_send_json_success(
				array(
					'kicked'  => false,
					'message' => __( 'Migration worker is still active (last_update is recent).', 'admin-site-enhancements' ),
				)
			);
		}

		// Rate limit kicks to avoid hammering the server.
		$last_kick_at = isset( $migration_state['worker_kick_last_at'] ) ? (int) $migration_state['worker_kick_last_at'] : 0;
		if ( $last_kick_at > 0 && ( $now - $last_kick_at ) < 10 ) {
			wp_send_json_success(
				array(
					'kicked'    => false,
					'throttled' => true,
					'message'   => __( 'Worker kick throttled.', 'admin-site-enhancements' ),
				)
			);
		}

		$sent = $this->helper->spawn_migration_request( $migration_id );

		// Persist the kick timestamp for rate limiting, best-effort.
		$migration_state['worker_kick_last_at'] = $now;
		$migration_state['worker_kick_count']   = isset( $migration_state['worker_kick_count'] ) ? ( (int) $migration_state['worker_kick_count'] + 1 ) : 1;

		// Resolve backup dir early so we can re-read the latest state file below.
		$backup_dir = '';
		if ( false !== $mapped_dir && is_string( $mapped_dir ) && '' !== $mapped_dir ) {
			$backup_dir = $mapped_dir;
		} elseif ( ! empty( $migration_state['backup_dir'] ) && is_string( $migration_state['backup_dir'] ) ) {
			$backup_dir = (string) $migration_state['backup_dir'];
		}

		// Monotonic flag guard: re-read the state file to pick up files_extract_done
		// that a concurrent worker may have set to true since our initial read.
		// This prevents this write-back from reverting the flag to false.
		if ( '' !== $backup_dir ) {
			$fresh_state = $this->helper->get_restore_state_file( $migration_id, $backup_dir );
			if ( is_array( $fresh_state ) && ! empty( $fresh_state['files_extract_done'] ) ) {
				$migration_state['files_extract_done'] = true;
			}
		}

		@set_transient( 'asenha_migration_state_' . $migration_id, $migration_state, HOUR_IN_SECONDS ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		// Save to file as well (survives DB import).
		if ( '' !== $backup_dir ) {
			$this->helper->save_restore_state_file( $migration_id, $migration_state, $backup_dir );
		}

		wp_send_json_success(
			array(
				'kicked'  => (bool) $sent,
				'sent'    => (bool) $sent,
				'message' => $sent ? __( 'Migration worker kick sent.', 'admin-site-enhancements' ) : __( 'Failed to send migration worker kick.', 'admin-site-enhancements' ),
			)
		);
	}

	/**
	 * AJAX: Create export package
	 *
	 * Creates a migration export package (same as full backup but with migration metadata).
	 *
	 * @since 8.7.0
	 */
	public function ajax_create_export_package() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		// Check if backup directory is writable
		if ( ! $this->helper->is_backup_directory_writable() ) {
			$result = $this->helper->create_backup_directory();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
		}

		// Generate backup ID and use full backup process
		$backup_id = wp_generate_uuid4();

		// Store backup state
		$backup_state = array(
			'id'           => $backup_id,
			'type'         => 'full',
			'status'       => 'starting',
			'progress'     => 0,
			'started_at'   => time(),
			'current_step' => 'initializing',
			'message'      => __( 'Creating export package', 'admin-site-enhancements' ),
		);

		set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );

		// Spawn async request via non-blocking loopback
		$this->helper->spawn_backup_request( $backup_id, 'full' );

		wp_send_json_success( array(
			'backup_id' => $backup_id,
			'message'   => __( 'Export package creation started.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * AJAX: Process migration asynchronously (loopback handler)
	 *
	 * @since 8.7.0
	 */
	public function ajax_process_migration_async() {
		// Verify migration worker token (using GET since this is a loopback request).
		// Uses a migration-bound HMAC token instead of wp_verify_nonce() so that
		// verification does not depend on user session/cookie state. This prevents
		// loopback continuations from failing when sessions expire during long
		// transfers or multi-chunk file imports.
		$migration_id = isset( $_GET['migration_id'] ) ? sanitize_text_field( wp_unslash( $_GET['migration_id'] ) ) : '';
		$worker_token = isset( $_GET['worker_token'] ) ? sanitize_text_field( wp_unslash( $_GET['worker_token'] ) ) : '';

		if ( empty( $migration_id ) || ! $this->helper->verify_migration_worker_token( $migration_id, $worker_token ) ) {
			wp_die( 'Security check failed.', 'Forbidden', array( 'response' => 403 ) );
		}

		// Ensure the script continues even if user disconnects (e.g., nginx 502 gateway timeout).
		// This is critical for large database imports that exceed gateway timeout limits.
		ignore_user_abort( true );

		// Match other long-running site-backup workers.
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$filename       = $this->get_request_filename_basename( $_GET, 'filename' );
		$components_str = isset( $_GET['components'] ) ? sanitize_text_field( wp_unslash( $_GET['components'] ) ) : 'all';
		$components     = explode( ',', $components_str );
		$old_url        = isset( $_GET['old_url'] ) ? esc_url_raw( wp_unslash( $_GET['old_url'] ) ) : '';
		$new_url        = isset( $_GET['new_url'] ) ? esc_url_raw( wp_unslash( $_GET['new_url'] ) ) : '';

		// Verify migration state exists (state-file-first).
		// This allows chunked migration workers to continue even when wp_options/transients
		// are unavailable during database import.
		$migration_state = false;
		$mapped_dir      = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}
		if ( false === $migration_state ) {
			$migration_state = $this->helper->find_restore_state_file( $migration_id );
		}
		if ( false === $migration_state ) {
			$migration_state = get_transient( 'asenha_migration_state_' . $migration_id );
		}
		if ( false === $migration_state || ! is_array( $migration_state ) ) {
			wp_die( 'Invalid migration request.', 'Bad Request', array( 'response' => 400 ) );
		}

		// Prefer values from persisted state (reduces dependency on query args).
		if ( ! empty( $migration_state['filename'] ) ) {
			$filename = $this->sanitize_backup_filename_basename( $migration_state['filename'] );
		}
		if ( ! empty( $migration_state['components'] ) && is_array( $migration_state['components'] ) ) {
			$components = array_map( 'sanitize_text_field', $migration_state['components'] );
		}
		if ( ! empty( $migration_state['search_replace_config'] ) && is_array( $migration_state['search_replace_config'] ) ) {
			$old_url = isset( $migration_state['search_replace_config']['old_url'] ) ? (string) $migration_state['search_replace_config']['old_url'] : $old_url;
			$new_url = isset( $migration_state['search_replace_config']['new_url'] ) ? (string) $migration_state['search_replace_config']['new_url'] : $new_url;
		}

		// Increase execution time limit
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Record uncaught fatals into restore state + public progress (diagnostic only).
		// Does not catch pre-bootstrap auto_prepend fatals.
		$this->helper->register_migration_fatal_recorder(
			$migration_id,
			( false !== $mapped_dir ) ? (string) $mapped_dir : ''
		);

		// Build search/replace config
		$search_replace_config = array(
			'old_url' => $old_url,
			'new_url' => $new_url,
		);

		// Run the migration
		$migrate = new ASENHA_Site_Backup_Migrate();
		$migrate->process_migration( $migration_id, $filename, $components, $search_replace_config, true );

		// Check migration result and add log entry similar to site-to-site migration
		$final_state = false;
		$mapped_dir  = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$final_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}
		if ( false === $final_state ) {
			$final_state = $this->helper->find_restore_state_file( $migration_id );
		}
		if ( false === $final_state ) {
			$final_state = get_transient( 'asenha_migration_state_' . $migration_id );
		}
		if ( $final_state && 'completed' === $final_state['status'] ) {
			$logger = new ASENHA_Site_Backup_Logger();

			// Clear all logs from imported site (they are not relevant to target site)
			$logger->clear_logs();

			// Add single log entry for successful import
			$source_url = ! empty( $old_url ) ? $old_url : '';
			if ( ! empty( $source_url ) ) {
				$log_message = sprintf(
					/* translators: %s: source URL */
					__( 'Site successfully imported from %s', 'admin-site-enhancements' ),
					$source_url
				);
			} else {
				$log_message = sprintf(
					/* translators: %s: filename */
					__( 'Site successfully imported from backup archive (%s)', 'admin-site-enhancements' ),
					$filename
				);
			}

			$logger->log(
				'migration',
				'completed',
				$log_message,
				array(
					'source_url' => $source_url,
					'filename'   => $filename,
				)
			);
		}

		wp_die(); // End the request cleanly
	}

	/**
	 * AJAX: Start importing full backup archive from a public URL.
	 *
	 * Downloads the remote archive asynchronously and stores it as an imported archive
	 * in the backup directory. The UI polls progress via ajax_get_import_from_url_progress().
	 *
	 * @since 8.7.0
	 */
	public function ajax_start_import_from_url() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$url_raw = isset( $_POST['url'] ) ? trim( (string) wp_unslash( $_POST['url'] ) ) : '';
		$url     = $url_raw;
		$transfer_context = isset( $_POST['transfer_context'] ) ? sanitize_key( wp_unslash( $_POST['transfer_context'] ) ) : 'migration';
		if ( 'restore' !== $transfer_context ) {
			$transfer_context = 'migration';
		}
		// Allow custom asenha-sftp:// references (do not run through esc_url_raw()).
		if ( 0 !== strpos( strtolower( $url_raw ), 'asenha-sftp://' ) ) {
			$url = esc_url_raw( $url_raw );
		}
		if ( empty( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid URL.', 'admin-site-enhancements' ) ) );
		}

		$remote_import = new ASENHA_Site_Backup_Remote_Import();
		$result        = $remote_import->start_job( $url, $transfer_context );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$job_id = isset( $result['job_id'] ) ? (string) $result['job_id'] : '';
		if ( empty( $job_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Failed to start transfer.', 'admin-site-enhancements' ) ) );
		}

		$force_import_url_stepper = (bool) apply_filters( 'asenha_site_backup_force_import_url_stepper', false, $job_id );
		if ( ! $force_import_url_stepper ) {
			$force_import_url_stepper = (bool) apply_filters( 'asenha_site_backup_force_browser_stepper', false, $job_id, array() );
		}

		$spawned = false;
		if ( ! $force_import_url_stepper ) {
			$spawned = $this->spawn_import_from_url_request( $job_id );
		}

		wp_send_json_success( array(
			'job_id'           => $job_id,
			'filename'         => isset( $result['filename'] ) ? (string) $result['filename'] : '',
			'transfer_context' => $transfer_context,
			'spawn_failed'     => ( ! $spawned ),
			'message'          => __( 'Transfer started.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * AJAX: Get import-from-URL progress.
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_import_from_url_progress() {
		// Verify nonce.
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid job ID.', 'admin-site-enhancements' ) ) );
		}

		$remote_import = new ASENHA_Site_Backup_Remote_Import();
		$state         = method_exists( $remote_import, 'get_state_safe' )
			? $remote_import->get_state_safe( $job_id )
			: $remote_import->get_state( $job_id );
		if ( false === $state ) {
			wp_send_json_error( array( 'message' => __( 'Transfer not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$this->maybe_schedule_import_url_job_cleanup( $remote_import, $job_id, $state );

		// Detect stalled download workers and respawn them automatically.
		$this->maybe_respawn_stalled_import_url_download( $job_id, $state );

		wp_send_json_success( $state );
	}

	/**
	 * AJAX: Run one bounded import-from-URL download chunk inline (browser-driven stepper).
	 *
	 * Used when loopback workers cannot run concurrently (e.g. WordPress Studio / php-wasm).
	 *
	 * @since 8.7.0
	 */
	public function ajax_step_import_from_url() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid job ID.', 'admin-site-enhancements' ) ) );
		}

		$remote_import = new ASENHA_Site_Backup_Remote_Import();
		$state         = $remote_import->get_state( $job_id );
		if ( false === $state || ! is_array( $state ) ) {
			wp_send_json_error( array( 'message' => __( 'Transfer not found or expired.', 'admin-site-enhancements' ) ) );
		}

		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		if ( in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
			$this->maybe_schedule_import_url_job_cleanup( $remote_import, $job_id, $state );
			wp_send_json_success( $this->get_import_from_url_state_for_js( $remote_import, $job_id, $state ) );
		}

		$last_update = isset( $state['last_update'] ) ? (int) $state['last_update'] : 0;
		$lock_active = $remote_import->is_worker_lock_active( $job_id );
		$fresh_secs  = class_exists( 'ASENHA_Site_Backup_Remote_Import', false )
			? (int) ASENHA_Site_Backup_Remote_Import::URL_IMPORT_WORKER_FRESH_SECONDS
			: 30;
		if ( $lock_active && $last_update > 0 && ( time() - $last_update ) < $fresh_secs ) {
			$payload                  = $this->get_import_from_url_state_for_js( $remote_import, $job_id, $state );
			$payload['worker_active'] = true;
			wp_send_json_success( $payload );
		}

		$takeover = isset( $_POST['takeover'] ) && ( 1 === absint( wp_unslash( $_POST['takeover'] ) ) );
		if ( empty( $state['browser_stepper'] ) && ! $takeover ) {
			wp_send_json_success( $this->get_import_from_url_state_for_js( $remote_import, $job_id, $state ) );
		}

		$first_stepper = empty( $state['browser_stepper'] );
		$remote_import->mark_browser_stepper( $job_id );

		if ( $first_stepper && class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'migration',
				'info',
				__( 'URL transfer switched to browser-driven worker mode because loopback download did not advance.', 'admin-site-enhancements' ),
				array(
					'job_id' => $job_id,
				)
			);
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		wp_raise_memory_limit( 'admin' );

		try {
			$remote_import->process_job( $job_id, false );
		} catch ( Throwable $e ) {
			$fresh       = $remote_import->get_state( $job_id );
			$fail_status = ( is_array( $fresh ) && isset( $fresh['status'] ) ) ? sanitize_key( (string) $fresh['status'] ) : '';
			if ( ! in_array( $fail_status, array( 'failed', 'cancelled', 'completed' ), true ) ) {
				$error_message = sanitize_text_field( (string) $e->getMessage() );
				if ( '' === $error_message ) {
					$error_message = __( 'URL transfer worker failed to run.', 'admin-site-enhancements' );
				}
				$remote_import->mark_failed( $job_id, $error_message );
			}
		}

		$fresh_state = $remote_import->get_state( $job_id );
		if ( ! is_array( $fresh_state ) ) {
			$fresh_state = $state;
		}

		$this->maybe_schedule_import_url_job_cleanup( $remote_import, $job_id, $fresh_state );

		wp_send_json_success( $this->get_import_from_url_state_for_js( $remote_import, $job_id, $fresh_state ) );
	}

	/**
	 * Schedule import-from-URL job artifact cleanup after a terminal JSON response.
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Remote_Import $remote_import Remote import instance.
	 * @param string                            $job_id        Job ID.
	 * @param array                            $state         Job state.
	 * @return void
	 */
	private function maybe_schedule_import_url_job_cleanup( $remote_import, $job_id, $state ) {
		if ( ! is_array( $state ) ) {
			return;
		}

		$status = isset( $state['status'] ) ? (string) $state['status'] : '';
		if ( ! in_array( $status, array( 'completed', 'failed' ), true ) ) {
			return;
		}

		static $import_url_cleanup_registered = array();
		if ( ! empty( $import_url_cleanup_registered[ $job_id ] ) ) {
			return;
		}

		$import_url_cleanup_registered[ $job_id ] = true;
		$backup_dir = $this->helper->get_backup_directory();
		register_shutdown_function(
			function() use ( $remote_import, $job_id, $backup_dir ) {
				$remote_import->cleanup_job_artifacts( $job_id, $backup_dir );
			}
		);
	}

	/**
	 * State payload for import-from-URL JS (redacts SFTP secrets).
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Remote_Import $remote_import Remote import instance.
	 * @param string                            $job_id        Job ID.
	 * @param array                            $fallback      Fallback state.
	 * @return array
	 */
	private function get_import_from_url_state_for_js( $remote_import, $job_id, $fallback ) {
		$safe = method_exists( $remote_import, 'get_state_safe' )
			? $remote_import->get_state_safe( $job_id )
			: false;
		if ( is_array( $safe ) ) {
			return $safe;
		}

		return is_array( $fallback ) ? $fallback : array();
	}

	/**
	 * AJAX: Process import-from-URL asynchronously (loopback handler).
	 *
	 * @since 8.7.0
	 */
	public function ajax_process_import_from_url_async() {
		$job_id = isset( $_GET['job_id'] ) ? sanitize_text_field( wp_unslash( $_GET['job_id'] ) ) : '';
		$nonce  = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

		if ( empty( $job_id ) || ! wp_is_uuid( $job_id ) || ! wp_verify_nonce( $nonce, 'asenha_async_import_from_url_' . $job_id ) ) {
			wp_die( 'Security check failed.', 'Forbidden', array( 'response' => 403 ) );
		}

		$remote_import = new ASENHA_Site_Backup_Remote_Import();
		$state         = $remote_import->get_state( $job_id );
		if ( ! is_array( $state ) ) {
			wp_die();
		}

		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		if ( ! empty( $state['browser_stepper'] ) || in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
			wp_die();
		}

		ignore_user_abort( true );

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		wp_raise_memory_limit( 'admin' );

		$remote_import->process_job( $job_id, true );

		$after = $remote_import->get_state( $job_id );
		if ( $this->import_url_job_needs_continuation( $after ) && empty( $after['browser_stepper'] ) ) {
			$this->spawn_import_from_url_request( $job_id );
		}

		wp_die(); // End the request cleanly.
	}

	/**
	 * Whether an import-from-URL job is still active and needs another worker tick.
	 *
	 * @since 8.7.0
	 *
	 * @param array|false $state Job state.
	 * @return bool
	 */
	private function import_url_job_needs_continuation( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}

		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';

		return in_array( $status, array( 'starting', 'downloading' ), true );
	}

	/**
	 * Detect and respawn a stalled import-from-URL download worker.
	 *
	 * Called from the progress poller. If the download worker's last_update is older
	 * than the stale threshold and the status is still active, respawn the async
	 * loopback request so the download can resume from where it left off.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID (UUID).
	 * @param array  $state  Current job state from the state file.
	 */
	private function maybe_respawn_stalled_import_url_download( $job_id, $state ) {
		if ( ! is_array( $state ) || empty( $job_id ) || ! wp_is_uuid( $job_id ) ) {
			return;
		}

		if ( ! empty( $state['browser_stepper'] ) ) {
			return;
		}

		$status = isset( $state['status'] ) ? (string) $state['status'] : '';

		// Only act on active download states.
		if ( ! in_array( $status, array( 'downloading', 'starting' ), true ) ) {
			return;
		}

		$last_update = isset( $state['last_update'] ) ? (int) $state['last_update'] : 0;
		$now         = time();

		// Normal mode: legacy 60s (minimal). High-compatibility: must exceed longest single in-flight HTTP phase
		// (stream uses URL_IMPORT_STREAM_HTTP_TIMEOUT without heartbeat between pulses; range chunks use RANGE timeout).
		// Without high-compat heartbeats/lock, slow URL imports may respawn a duplicate worker; enable high-compatibility for reliability.
		$stale_threshold = 60;
		if ( function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' ) && asenha_site_backup_is_high_compatibility_mode_enabled() ) {
			$stale_threshold = 180;
			if ( class_exists( 'ASENHA_Site_Backup_Remote_Import', false ) ) {
				$stale_threshold = max(
					60,
					(int) ASENHA_Site_Backup_Remote_Import::URL_IMPORT_RANGE_HTTP_TIMEOUT + 30,
					(int) ASENHA_Site_Backup_Remote_Import::URL_IMPORT_STREAM_HTTP_TIMEOUT + 30
				);
			}
		}
		if ( $last_update <= 0 || ( $now - $last_update ) < $stale_threshold ) {
			return;
		}

		// Rate-limit: use a transient to avoid spawning multiple workers.
		$throttle_key = 'asenha_import_url_keepalive_' . $job_id;
		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}

		// Set a 45-second throttle to prevent rapid re-spawns.
		set_transient( $throttle_key, 1, 45 );

		// Re-spawn the download worker.
		$this->spawn_import_from_url_request( $job_id );
	}

	/**
	 * AJAX: Generate transfer key
	 *
	 * @since 8.7.0
	 */
	public function ajax_generate_transfer_key() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		// Check if localhost (direct transfer not available)
		$server_info = $this->helper->get_server_info();
		if ( $server_info['is_localhost'] ) {
			wp_send_json_error( array( 'message' => __( 'Direct transfer is not available on localhost environments.', 'admin-site-enhancements' ) ) );
		}

		// Get options
		$expiry = isset( $_POST['expiry'] ) ? absint( $_POST['expiry'] ) : 3600;
		$components = isset( $_POST['components'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['components'] ) ) : array( 'all' );
		$template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
		$multipart_enabled    = ! empty( $_POST['multipart_enabled'] );
		$multipart_part_bytes = isset( $_POST['multipart_part_bytes'] ) ? (int) wp_unslash( $_POST['multipart_part_bytes'] ) : 0;
		$archive_encryption_enabled = ! empty( $_POST['archive_encryption_enabled'] );
		$archive_passphrase = isset( $_POST['archive_passphrase'] ) ? (string) wp_unslash( $_POST['archive_passphrase'] ) : '';
		$archive_passphrase_confirm = isset( $_POST['archive_passphrase_confirm'] ) ? (string) wp_unslash( $_POST['archive_passphrase_confirm'] ) : '';

		// Optional: apply template exclusions to the transfer package (source-side backup creation).
		$template_pattern       = 'exclude';
		$included_tables        = array();
		$included_wp_content_paths = array();
		$excluded_tables           = array();
		$excluded_wp_content_paths = array();
		$db_is_complete            = true;

		if ( '' !== $template_id ) {
			global $wpdb;
			$templates = new ASENHA_Site_Backup_Templates();
			$template  = $templates->get_template( $template_id );
			if ( false === $template ) {
				wp_send_json_error( array( 'message' => __( 'Template not found.', 'admin-site-enhancements' ) ) );
			}

			$template_type = isset( $template['type'] ) ? (string) $template['type'] : '';
			if ( 'full' !== $template_type ) {
				wp_send_json_error( array( 'message' => __( 'Template type does not match the transfer package type.', 'admin-site-enhancements' ) ) );
			}

			$template_pattern = isset( $template['pattern'] ) ? sanitize_text_field( (string) $template['pattern'] ) : 'exclude';
			if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
				$template_pattern = 'exclude';
			}

			$selected_tables = array();
			if ( isset( $template['excluded_tables'] ) && is_array( $template['excluded_tables'] ) ) {
				$selected_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_tables'] ) ) );
			}
			$selected_wp_content_paths = array();
			if ( isset( $template['excluded_wp_content_paths'] ) && is_array( $template['excluded_wp_content_paths'] ) ) {
				$selected_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $template['excluded_wp_content_paths'] ) ) );
			}

			if ( 'include' === $template_pattern ) {
				$included_tables           = $selected_tables;
				$included_wp_content_paths = $selected_wp_content_paths;
				$excluded_tables           = array();
				$excluded_wp_content_paths = array();
			} else {
				$excluded_tables           = $selected_tables;
				$excluded_wp_content_paths = $selected_wp_content_paths;
				$included_tables           = array();
				$included_wp_content_paths = array();
			}

			if ( 'include' === $template_pattern ) {
				$db_handler = new ASENHA_Site_Backup_DB_Handler();
				$tables     = $db_handler->get_tables();

				$all_keys = array();
				foreach ( (array) $tables as $full ) {
					$full = (string) $full;
					if ( '' === $full ) {
						continue;
					}
					$key = $full;
					if ( '' !== $wpdb->prefix && 0 === strpos( $full, $wpdb->prefix ) ) {
						$key = substr( $full, strlen( $wpdb->prefix ) );
					}
					$all_keys[] = $key;
				}
				$all_keys = array_values( array_unique( $all_keys ) );

				$included_set = array();
				foreach ( (array) $included_tables as $k ) {
					$k = sanitize_text_field( (string) $k );
					if ( '' !== $k ) {
						$included_set[ $k ] = true;
					}
				}

				$db_is_complete = true;
				foreach ( $all_keys as $k ) {
					if ( empty( $included_set[ $k ] ) ) {
						$db_is_complete = false;
						break;
					}
				}
			} else {
				$db_is_complete = empty( $excluded_tables );
			}
		}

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
				wp_send_json_error( array( 'message' => __( 'Please enter an archive passphrase for transfer package encryption.', 'admin-site-enhancements' ) ) );
			}
			if ( '' !== $archive_passphrase_confirm && $archive_passphrase !== $archive_passphrase_confirm ) {
				wp_send_json_error( array( 'message' => __( 'Archive passphrases do not match.', 'admin-site-enhancements' ) ) );
			}
		}

		// Ensure the backup directory exists/writable (needed for reliable transfer session persistence).
		if ( ! $this->helper->is_backup_directory_writable() ) {
			$result = $this->helper->create_backup_directory();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
		}

		// Generate transfer key
		$transfer = new ASENHA_Site_Backup_Transfer();
		$result = $transfer->generate_transfer_key( array(
			'expiry'     => $expiry,
			'components' => $components,
			'template_id' => $template_id,
			'template_pattern' => $template_pattern,
			'included_tables' => $included_tables,
			'included_wp_content_paths' => $included_wp_content_paths,
			'excluded_tables' => $excluded_tables,
			'excluded_wp_content_paths' => $excluded_wp_content_paths,
			'db_is_complete' => (bool) $db_is_complete,
			'multipart_enabled'    => $multipart_enabled,
			'multipart_part_bytes' => $multipart_part_bytes,
			'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
			'archive_passphrase' => $archive_passphrase,
		) );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Initiate transfer (as receiving site)
	 *
	 * @since 8.7.0
	 */
	public function ajax_initiate_transfer() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$transfer_key = isset( $_POST['transfer_key'] ) ? sanitize_text_field( wp_unslash( $_POST['transfer_key'] ) ) : '';
		$archive_passphrase = isset( $_POST['archive_passphrase'] ) ? (string) wp_unslash( $_POST['archive_passphrase'] ) : '';

		if ( empty( $transfer_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Transfer key is required.', 'admin-site-enhancements' ) ) );
		}

		// Log transfer initiation attempt
		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log( 'migration', 'info', __( 'Transfer initiation started', 'admin-site-enhancements' ), array(
			'key_length' => strlen( $transfer_key ),
		) );

		// Initiate the transfer
		$transfer = new ASENHA_Site_Backup_Transfer();
		$result = $transfer->initiate_receive( $transfer_key );

		if ( is_wp_error( $result ) ) {
			$logger->log( 'migration', 'failed', sprintf(
				/* translators: %s: error message */
				__( 'Transfer key validation failed: %s', 'admin-site-enhancements' ),
				$result->get_error_message()
			) );
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Log successful key validation
		$logger->log( 'migration', 'info', __( 'Transfer key validated, connecting to source', 'admin-site-enhancements' ), array(
			'transfer_id' => $result['transfer_id'],
			'source_url'  => $result['source_url'],
		) );
		if ( '' !== $archive_passphrase ) {
			$backup_dir = $this->helper->get_backup_directory();
			$saved_secret = $this->helper->save_operation_secret( $result['transfer_id'], $archive_passphrase, $backup_dir );
			if ( ! $saved_secret ) {
				wp_send_json_error( array( 'message' => __( 'Failed to securely store the archive passphrase.', 'admin-site-enhancements' ) ) );
			}
		}

		// Connect to source site (non-blocking - returns quickly if package needs to be created)
		$connect_result = $transfer->connect_to_source( $result['transfer_id'], false );

		if ( is_wp_error( $connect_result ) ) {
			$logger->log( 'migration', 'failed', sprintf(
				/* translators: %1$s: source URL, %2$s: error message */
				__( 'Failed to connect to source site %1$s: %2$s', 'admin-site-enhancements' ),
				$result['source_url'],
				$connect_result->get_error_message()
			), array(
				'transfer_id' => $result['transfer_id'],
			) );
			wp_send_json_error( array( 'message' => $connect_result->get_error_message() ) );
		}

		// Check if source site is preparing package (needs polling in async handler)
		$needs_polling = isset( $connect_result['needs_polling'] ) && $connect_result['needs_polling'];
		$archive_passphrase_required = ! empty( $connect_result['archive_passphrase_required'] );
		if ( $archive_passphrase_required && '' === $archive_passphrase ) {
			$transfer->update_receive_session( $result['transfer_id'], array(
				'status' => 'failed',
				'error'  => __( 'Archive passphrase is required by the source package. Enter it before starting the transfer.', 'admin-site-enhancements' ),
			) );
			wp_send_json_error( array( 'message' => __( 'Archive passphrase is required by the source package. Enter it before starting the transfer.', 'admin-site-enhancements' ) ) );
		}

		if ( $needs_polling ) {
			// Source site is creating package - spawn async handler to poll and download
			$logger->log( 'migration', 'info', __( 'Source site is creating package, spawning async handler', 'admin-site-enhancements' ), array(
				'transfer_id' => $result['transfer_id'],
				'source_url'  => $result['source_url'],
			) );

			// Spawn async request - it will poll for package status then download
			$spawn_result = $this->spawn_transfer_request( $result['transfer_id'] );

			if ( ! $spawn_result ) {
				$logger->log( 'migration', 'warning', __( 'Failed to spawn async transfer request', 'admin-site-enhancements' ), array(
					'transfer_id' => $result['transfer_id'],
				) );
			}

			// Return immediately with creating status - UI will poll for progress
			wp_send_json_success( array(
				'transfer_id'         => $result['transfer_id'],
				'source_url'          => $result['source_url'],
				'package_id'          => $result['package_id'],
				'public_progress_url' => isset( $result['public_progress_url'] ) ? $result['public_progress_url'] : '',
				'package_info'        => array(
					'status'       => 'creating',
					'total_chunks' => 0,
					'total_bytes'  => 0,
				),
			) );
			return;
		}

		// Package is already ready - log and spawn download
		$logger->log( 'migration', 'info', __( 'Connected to source site, starting download', 'admin-site-enhancements' ), array(
			'transfer_id'  => $result['transfer_id'],
			'source_url'   => $result['source_url'],
			'total_chunks' => isset( $connect_result['total_chunks'] ) ? $connect_result['total_chunks'] : 0,
			'total_bytes'  => isset( $connect_result['total_bytes'] ) ? $connect_result['total_bytes'] : 0,
		) );

		// Spawn async request to start downloading chunks
		$spawn_result = $this->spawn_transfer_request( $result['transfer_id'] );

		if ( ! $spawn_result ) {
			$logger->log( 'migration', 'warning', __( 'Failed to spawn async transfer request, transfer may not proceed', 'admin-site-enhancements' ), array(
				'transfer_id' => $result['transfer_id'],
			) );
		}

		wp_send_json_success( array(
			'transfer_id'         => $result['transfer_id'],
			'source_url'          => $result['source_url'],
			'package_id'          => $result['package_id'],
			'public_progress_url' => isset( $result['public_progress_url'] ) ? $result['public_progress_url'] : '',
			'package_info'        => $connect_result,
		) );
	}

	/**
	 * AJAX: Get transfer progress
	 *
	 * Calculates and returns transfer progress based on transfer status and migration state.
	 * Progress is divided into phases:
	 * - Connecting: 0-5%
	 * - Downloading: 5-25%
	 * - Migration (preparing through cleanup): 25-100%
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_transfer_progress() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$transfer_id = isset( $_POST['transfer_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transfer_id'] ) ) : '';

		if ( empty( $transfer_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Transfer ID is required.', 'admin-site-enhancements' ) ) );
		}

		// Clear object cache to ensure fresh read of transfer session
		$transient_key = 'asenha_transfer_receive_' . $transfer_id;
		wp_cache_delete( $transient_key, 'transient' );
		wp_cache_delete( '_transient_' . $transient_key, 'options' );

		$transfer = new ASENHA_Site_Backup_Transfer();
		$session  = $transfer->get_receive_session( $transfer_id );

		if ( false === $session ) {
			wp_send_json_error( array( 'message' => __( 'Transfer session not found.', 'admin-site-enhancements' ) ) );
		}

		// Browser-driven fallback worker:
		// - Poll source package-status (throttled) to populate creating_sub_progress.
		// - Download a small bounded chunk batch once ready, to progress even if loopback is blocked.
		$session = $this->maybe_tick_transfer_from_browser_poll( $transfer_id, $transfer, $session, true );
		$this->maybe_respawn_stalled_transfer_migration_from_session( $session );

		$result = $this->calculate_transfer_progress(
			$session,
			array(
				// Authenticated admins may receive runner details so the UI can keep the DB runner alive
				// even if admin-ajax becomes unavailable during core table replacement.
				'include_runner_details' => true,
			)
		);
		if ( isset( $result['status'] ) && in_array( (string) $result['status'], array( 'completed', 'failed', 'cancelled' ), true ) ) {
			$this->cleanup_transfer_lock_artifacts( $transfer_id, $session );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Calculate transfer progress from session state.
	 *
	 * Progress phases (v8.3.0+):
	 * - Connecting: 0-2%
	 * - Creating: 2-5% (package being created on source site)
	 * - Downloading: 5-20%
	 * - Migration phases: 20-100% (extracting->files->search_replace->database->cleanup)
	 *
	 * @param array $session Transfer session data.
	 * @return array Progress data including status, current_step, and progress percentage.
	 */
	private function calculate_transfer_progress( $session, $args = array() ) {
		$args                   = is_array( $args ) ? $args : array();
		$include_runner_details = ! empty( $args['include_runner_details'] );

		$status       = isset( $session['status'] ) ? $session['status'] : 'connecting';
		$current_step = isset( $session['current_step'] ) ? $session['current_step'] : 'connecting';
		$progress     = 0;
		$error        = isset( $session['error'] ) ? $session['error'] : '';
		$redirect_url      = '';
		$redirect_countdown = 0;
		$sub_progress = array();
		$search_replace_stats      = array();
		$database_stats            = array();
		$files_step_stats          = array();
		$search_replace_step_stats = array();
		$migration_id        = '';
		$public_progress_url = '';
		$migration_last_update = 0;
		$db_runner_url          = '';
		$db_runner_token        = '';

		// Calculate progress based on status and step.
		if ( 'connecting' === $status ) {
			// Connecting phase: 0-2%.
			$progress     = 2;
			$current_step = 'connecting';
		} elseif ( 'creating' === $status ) {
			// Creating package phase: 2-5% (package being created on source site).
			$progress     = 5;
			$current_step = 'creating';
			// Include sub_progress from source site's archive creation for progress display
			if ( isset( $session['creating_sub_progress'] ) ) {
				$sub_progress = $session['creating_sub_progress'];
			}
		} elseif ( 'connected' === $status ) {
			// Package is ready on the source site. The loopback worker may not have set
			// status=downloading yet, but we should not regress the UI back to "creating".
			$progress     = 5;
			$current_step = 'downloading';
		} elseif ( 'downloading' === $status ) {
			// Downloading phase: 5-20% based on chunks.
			$current_step = 'downloading';
			if ( isset( $session['total_chunks'] ) && $session['total_chunks'] > 0 ) {
				$chunk_progress = ( $session['chunks_received'] / $session['total_chunks'] );
				$progress       = 5 + round( $chunk_progress * 15 ); // 5-20%.
			} else {
				$progress = 5;
			}
		} elseif ( 'migrating' === $status ) {
			// Migration phase: 20-100% based on migration state.
			$migration_id = isset( $session['migration_id'] ) ? $session['migration_id'] : '';
			if ( ! empty( $migration_id ) ) {
				$migration_state = false;

				// State-file-first: the file persists through database import and auth/session issues.
				// Use the mapping file fast-path first to avoid full directory scans on every poll.
				$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
				if ( false !== $mapped_dir ) {
					$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
				}

				// If not found via mapping, try the multi-location finder (mapping/current/all dirs).
				if ( false === $migration_state ) {
					$migration_state = $this->helper->find_restore_state_file( $migration_id );
				}

				// Best-effort fallback: some hosts may prevent file writes; try transient last.
				if ( false === $migration_state ) {
					$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
					if ( false !== $transient_state && is_array( $transient_state ) ) {
						$migration_state = $transient_state;
					}
				}

				if ( false !== $migration_state && isset( $migration_state['progress'] ) ) {
					$migration_last_update = isset( $migration_state['last_update'] ) ? (int) $migration_state['last_update'] : 0;

					// Only include runner URL/token for authenticated admin polling (never for noauth/static).
					if ( $include_runner_details && ! empty( $migration_state['db_runner_url'] ) && ! empty( $migration_state['db_runner_token'] ) ) {
						$db_runner_url   = esc_url_raw( (string) $migration_state['db_runner_url'] );
						$db_runner_token = (string) $migration_state['db_runner_token'];
					}

					// Map migration progress (0-100) to transfer progress (20-100).
					$migration_progress = (int) $migration_state['progress'];
					$progress           = 20 + round( $migration_progress * 0.80 ); // 20-100%.

					// Use migration's current step, but normalize to transfer-recognized steps
					// so the transfer UI doesn't regress to "Connecting to source" on unknown values.
					$current_step     = isset( $migration_state['current_step'] ) ? sanitize_key( (string) $migration_state['current_step'] ) : 'extracting';
					$legacy_redirect  = false;
					if ( 'preparing' === $current_step || 'initializing' === $current_step ) {
						$current_step = 'extracting';
					}
					if ( 'redirect' === $current_step ) {
						// Transfer no longer has a separate 'redirect' checkpoint; treat it as finalizing.
						$current_step    = 'cleanup';
						$legacy_redirect = true;
					}

					$transfer_migration_steps = array( 'extracting', 'files', 'search_replace', 'database', 'cleanup' );
					if ( ! in_array( $current_step, $transfer_migration_steps, true ) ) {
						$current_step = 'extracting';
					}

					// Pass through sub_progress from migration state
					if ( isset( $migration_state['sub_progress'] ) ) {
						$sub_progress = $migration_state['sub_progress'];
					}

					// Pass through search_replace_stats from migration state (persists across steps)
					if ( isset( $migration_state['search_replace_stats'] ) ) {
						$search_replace_stats = $migration_state['search_replace_stats'];
					}
					
					// Pass through pre-analyzed database totals when available (used by UI for reliable completion summaries).
					if ( isset( $migration_state['database_stats'] ) && is_array( $migration_state['database_stats'] ) ) {
						$public_db_stats = array();
						$total_tables    = isset( $migration_state['database_stats']['total_tables'] ) ? (int) $migration_state['database_stats']['total_tables'] : 0;
						$total_rows      = isset( $migration_state['database_stats']['total_rows'] ) ? (int) $migration_state['database_stats']['total_rows'] : 0;
						if ( $total_tables > 0 ) {
							$public_db_stats['total_tables'] = $total_tables;
						}
						if ( $total_rows > 0 ) {
							$public_db_stats['total_rows'] = $total_rows;
						}
						if ( ! empty( $public_db_stats ) ) {
							$database_stats = $public_db_stats;
						}
					}

					// Pass through persisted files step stats so the JS poller can populate
					// completion summaries even if it never observed the files step in-progress
					// (common on small sites where steps complete faster than the 1s poll interval).
					if ( isset( $migration_state['files_step_stats'] ) && is_array( $migration_state['files_step_stats'] ) ) {
						$files_step_stats = array(
							'files_imported' => isset( $migration_state['files_step_stats']['files_imported'] ) ? (int) $migration_state['files_step_stats']['files_imported'] : 0,
							'total_files'    => isset( $migration_state['files_step_stats']['total_files'] ) ? (int) $migration_state['files_step_stats']['total_files'] : 0,
						);
					}

					// Pass through persisted search/replace step stats for step-jump detection.
					if ( isset( $migration_state['search_replace_step_stats'] ) && is_array( $migration_state['search_replace_step_stats'] ) ) {
						$search_replace_step_stats = array(
							'url_replacements'  => isset( $migration_state['search_replace_step_stats']['url_replacements'] ) ? (int) $migration_state['search_replace_step_stats']['url_replacements'] : 0,
							'path_replacements' => isset( $migration_state['search_replace_step_stats']['path_replacements'] ) ? (int) $migration_state['search_replace_step_stats']['path_replacements'] : 0,
							'serialized_fixes'  => isset( $migration_state['search_replace_step_stats']['serialized_fixes'] ) ? (int) $migration_state['search_replace_step_stats']['serialized_fixes'] : 0,
						);
					}

					// Pass through tokenized static progress URL so the browser can keep polling
					// even when admin-ajax.php becomes unavailable during DB import.
					if ( ! empty( $migration_state['public_progress_url'] ) && is_string( $migration_state['public_progress_url'] ) ) {
						$public_progress_url = $migration_state['public_progress_url'];
					}

					// Check for completion.
					if ( $legacy_redirect || ( isset( $migration_state['status'] ) && 'completed' === $migration_state['status'] ) ) {
						$status           = 'completed';
						$progress         = 100;
						$current_step     = 'cleanup';
						$redirect_url     = isset( $migration_state['redirect_url'] ) ? $migration_state['redirect_url'] : wp_login_url();
						$redirect_countdown = isset( $migration_state['redirect_countdown'] ) ? $migration_state['redirect_countdown'] : 60;
					}
					// Use migration's public_progress_url during migrating phase for static polling.
					// The transfer's public JSON stops being updated once migration starts,
					// so we need to point to the migration's actively-updated public JSON file.
					if ( ! empty( $migration_state['public_progress_url'] ) ) {
						$session['public_progress_url'] = $migration_state['public_progress_url'];
					}
				} else {
					$progress     = 20;
					$current_step = 'extracting';
				}
			} else {
				$progress     = 20;
				$current_step = 'extracting';
			}
		} elseif ( 'completed' === $status ) {
			$progress     = 100;
			$current_step = 'cleanup';
			$redirect_url = wp_login_url();
			$redirect_countdown = 60;
		} elseif ( 'failed' === $status ) {
			// Keep current step and progress for failed state.
			$progress = isset( $session['progress'] ) ? $session['progress'] : 0;
		}

		// Prefer migration last_update during transfer's migrating phase so the UI keepalive
		// reflects the DB runner heartbeat rather than the (often stale) transfer session timestamp.
		$last_update = isset( $session['last_update'] ) ? (int) $session['last_update'] : time();
		if ( $migration_last_update > 0 ) {
			$last_update = max( $last_update, $migration_last_update );
		}

		$result = array(
			'status'          => $status,
			'current_step'    => $current_step,
			'progress'        => $progress,
			'chunks_received' => $session['chunks_received'] ?? 0,
			'total_chunks'    => $session['total_chunks'] ?? 0,
			'bytes_received'  => $session['bytes_received'] ?? 0,
			'total_bytes'     => $session['total_bytes'] ?? 0,
			'last_update'     => $last_update,
			'error'           => $error,
		);

		// Include public_progress_url for static polling fallback.
		if ( ! empty( $session['public_progress_url'] ) ) {
			$result['public_progress_url'] = $session['public_progress_url'];
		}

		// Prefer migration's public_progress_url during migrating phase (it stays actively updated).
		if ( ! empty( $public_progress_url ) ) {
			$result['public_progress_url'] = $public_progress_url;
		}

		if ( ! empty( $migration_id ) ) {
			$result['migration_id'] = $migration_id;
		}

		// Include sub_progress if available
		if ( ! empty( $sub_progress ) ) {
			$result['sub_progress'] = $sub_progress;
		}

		// Include search_replace_stats if available (persists across steps)
		if ( ! empty( $search_replace_stats ) ) {
			$result['search_replace_stats'] = $search_replace_stats;
		}
		
		// Include pre-analyzed database totals if available.
		if ( ! empty( $database_stats ) ) {
			$result['database_stats'] = $database_stats;
		}

		// Include persisted files step stats for step-jump detection on small/fast sites.
		if ( ! empty( $files_step_stats ) ) {
			$result['files_step_stats'] = $files_step_stats;
		}

		// Include persisted search/replace step stats for step-jump detection on small/fast sites.
		if ( ! empty( $search_replace_step_stats ) ) {
			$result['search_replace_step_stats'] = $search_replace_step_stats;
		}

		// Include redirect info when in redirect phase
		if ( ! empty( $redirect_url ) ) {
			$result['redirect_url']       = $redirect_url;
			$result['redirect_countdown'] = $redirect_countdown;
		}

		// Auth-only: surface runner URL/token so the transfer UI can direct-ping the runner if needed.
		if ( $include_runner_details && '' !== $db_runner_url && '' !== $db_runner_token ) {
			$result['db_runner_url']   = $db_runner_url;
			$result['db_runner_token'] = $db_runner_token;
		}

		return $result;
	}

	/**
	 * Map transfer session status to transfer step.
	 *
	 * @param string $status Session status.
	 * @return string Transfer step name.
	 */
	private function map_transfer_status_to_step( $status ) {
		$status_to_step = array(
			'connecting'  => 'connecting',
			'connected'   => 'connecting',
			'downloading' => 'downloading',
			'migrating'   => 'extracting',
			'completed'   => 'cleanup',
			'failed'      => 'connecting',
		);

		return isset( $status_to_step[ $status ] ) ? $status_to_step[ $status ] : 'connecting';
	}

	/**
	 * Delete transfer download lock files from known backup directories.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @param array  $session     Optional receive session data.
	 * @return bool True when a lock file is deleted.
	 */
	private function cleanup_transfer_lock_artifacts( $transfer_id, $session = array() ) {
		$transfer_id = sanitize_text_field( (string) $transfer_id );
		if ( '' === $transfer_id ) {
			return false;
		}

		$candidate_dirs = array();
		if ( is_array( $session ) && ! empty( $session['backup_dir'] ) && is_string( $session['backup_dir'] ) ) {
			$candidate_dirs[] = (string) $session['backup_dir'];
		}

		$candidate_dirs[] = $this->helper->get_backup_directory();
		if ( is_array( $session ) && ! empty( $session['migration_id'] ) && is_string( $session['migration_id'] ) ) {
			$mapped_dir = $this->helper->get_restore_dir_mapping( (string) $session['migration_id'] );
			if ( false !== $mapped_dir && is_string( $mapped_dir ) ) {
				$candidate_dirs[] = $mapped_dir;
			}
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

		$candidate_dirs = array_values( array_unique( array_filter( $candidate_dirs ) ) );
		$lock_filename  = 'transfer_lock_' . sanitize_file_name( $transfer_id ) . '.lock';
		$deleted_any    = false;

		foreach ( $candidate_dirs as $dir ) {
			$dir = rtrim( (string) $dir, '/\\' );
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}

			$lock_path = $dir . DIRECTORY_SEPARATOR . $lock_filename;
			if ( file_exists( $lock_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$deleted_any = (bool) wp_delete_file( $lock_path ) || $deleted_any;
			}
		}

		return $deleted_any;
	}

	/**
	 * AJAX: Cancel transfer
	 *
	 * @since 8.7.0
	 */
	public function ajax_cancel_transfer() {
		// Verify nonce
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
		}

		$transfer_id = isset( $_POST['transfer_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transfer_id'] ) ) : '';
		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : 'receive';

		if ( empty( $transfer_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Transfer ID is required.', 'admin-site-enhancements' ) ) );
		}

		$transfer = new ASENHA_Site_Backup_Transfer();

		// Get session before cancelling to retrieve source site credentials
		$session = $transfer->get_receive_session( $transfer_id );

		// Notify source site if we have valid session data (for 'receive' type cancellations)
		if ( 'receive' === $type && false !== $session && isset( $session['source_url'], $session['package_id'], $session['token'], $session['signature'] ) ) {
			$cancel_url = trailingslashit( $session['source_url'] ) . 'wp-json/asenha/v1/transfer/cancel';
			wp_remote_post( $cancel_url, array(
				'timeout'   => 10,
				'sslverify' => ! $this->helper->is_localhost(),
				'body'      => array(
					'package_id' => $session['package_id'],
					'token'      => $session['token'],
					'signature'  => $session['signature'],
				),
			) );
		}

		// Cancel on target site (this logs and deletes session)
		$transfer->cancel_transfer( $transfer_id, $type );
		$this->cleanup_transfer_lock_artifacts( $transfer_id, is_array( $session ) ? $session : array() );

		wp_send_json_success( array( 'message' => __( 'Transfer cancelled.', 'admin-site-enhancements' ) ) );
	}

	/**
	 * AJAX: Get transfer progress without authentication
	 *
	 * This endpoint is used when the normal authenticated endpoint fails
	 * (e.g., after database restore invalidates session tokens).
	 * Security is provided by the transfer_id (UUID) which acts as a secret token.
	 *
	 * @since 8.7.0
	 */
	public function ajax_get_transfer_progress_noauth() {
		$transfer_id = isset( $_POST['transfer_id'] ) ? sanitize_text_field( wp_unslash( $_POST['transfer_id'] ) ) : '';

		// Validate transfer_id format (must be a valid UUID)
		if ( empty( $transfer_id ) || ! wp_is_uuid( $transfer_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid transfer ID.', 'admin-site-enhancements' ) ) );
		}

		// Clear object cache to ensure fresh read of transfer session
		$transient_key = 'asenha_transfer_receive_' . $transfer_id;
		wp_cache_delete( $transient_key, 'transient' );
		wp_cache_delete( '_transient_' . $transient_key, 'options' );

		$transfer = new ASENHA_Site_Backup_Transfer();
		$session  = $transfer->get_receive_session( $transfer_id );

		if ( false === $session ) {
			wp_send_json_error( array( 'message' => __( 'Transfer session not found.', 'admin-site-enhancements' ) ) );
		}

		// No-auth progress endpoint: allow source polling for "creating" sub-progress only.
		$session = $this->maybe_tick_transfer_from_browser_poll( $transfer_id, $transfer, $session, false );
		$this->maybe_respawn_stalled_transfer_migration_from_session( $session );

		// Use the same progress calculation as the authenticated endpoint
		$result = $this->calculate_transfer_progress( $session );
		if ( isset( $result['status'] ) && in_array( (string) $result['status'], array( 'completed', 'failed', 'cancelled' ), true ) ) {
			$this->cleanup_transfer_lock_artifacts( $transfer_id, $session );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Keep transfer migration alive when the migration worker appears stalled.
	 *
	 * @since 8.7.0
	 *
	 * @param array $session Transfer receive session.
	 * @return void
	 */
	private function maybe_respawn_stalled_transfer_migration_from_session( $session ) {
		if ( ! is_array( $session ) ) {
			return;
		}

		$status = isset( $session['status'] ) ? (string) $session['status'] : '';
		if ( 'migrating' !== $status ) {
			return;
		}

		$migration_id = isset( $session['migration_id'] ) ? sanitize_text_field( (string) $session['migration_id'] ) : '';
		if ( empty( $migration_id ) || ! wp_is_uuid( $migration_id ) ) {
			return;
		}

		$migration_state = false;
		$mapped_dir      = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$migration_state = $this->helper->get_restore_state_file( $migration_id, $mapped_dir );
		}
		if ( false === $migration_state ) {
			$migration_state = $this->helper->find_restore_state_file( $migration_id );
		}
		if ( false === $migration_state ) {
			$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
			if ( false !== $transient_state && is_array( $transient_state ) ) {
				$migration_state = $transient_state;
			}
		}

		if ( is_array( $migration_state ) ) {
			$this->maybe_respawn_stalled_migration( $migration_id, $migration_state );
			$this->maybe_tick_stalled_migration_from_poll( $migration_id, $migration_state );
		}
	}

	/**
	 * Browser-driven transfer tick (fallback when loopback is blocked/unreliable).
	 *
	 * This runs inside the normal progress polling request and is intentionally bounded so it
	 * won't hold the browser request for long.
	 *
	 * @since 8.7.0
	 *
	 * @param string                 $transfer_id     Transfer ID.
	 * @param ASENHA_Site_Backup_Transfer $transfer       Transfer object.
	 * @param array                  $session         Current transfer receive session.
	 * @param bool                   $allow_download  Whether downloading/migration kickoff is allowed.
	 * @return array Updated session (best effort).
	 */
	private function maybe_tick_transfer_from_browser_poll( $transfer_id, $transfer, $session, $allow_download ) {
		if ( ! is_array( $session ) ) {
			return $session;
		}

		$status       = isset( $session['status'] ) ? (string) $session['status'] : '';
		$total_chunks = isset( $session['total_chunks'] ) ? (int) $session['total_chunks'] : 0;
		$now          = time();

		$has_source_creds = (
			! empty( $session['source_url'] ) &&
			! empty( $session['package_id'] ) &&
			! empty( $session['token'] ) &&
			! empty( $session['signature'] )
		);

		// A) Creating: poll source /transfer/package-status once per throttle interval to populate sub-progress.
		$creating_sub_progress_empty = ( ! isset( $session['creating_sub_progress'] ) || empty( $session['creating_sub_progress'] ) );
		if ( $has_source_creds && ( 'creating' === $status ) && ( $creating_sub_progress_empty || $total_chunks <= 0 ) ) {
			$throttle_sec        = 4;
			$last_source_poll_at = isset( $session['source_poll_last_at'] ) ? (int) $session['source_poll_last_at'] : 0;
			if ( $last_source_poll_at <= 0 || ( $now - $last_source_poll_at ) >= $throttle_sec ) {
				$source_status = $this->fetch_source_package_status_once( $session );
				if ( is_array( $source_status ) ) {
					$updates = array(
						'source_poll_last_at' => $now,
					);

					$source_state = isset( $source_status['status'] ) ? (string) $source_status['status'] : '';

					if ( 'preparing' === $source_state ) {
						$updates['status']       = 'creating';
						$updates['current_step'] = 'creating';
						if ( isset( $source_status['progress'] ) ) {
							$updates['creating_progress'] = (int) $source_status['progress'];
						}
						if ( isset( $source_status['sub_progress'] ) && is_array( $source_status['sub_progress'] ) ) {
							$updates['creating_sub_progress'] = $source_status['sub_progress'];
						}
					} elseif ( 'ready' === $source_state ) {
						$updates['status']       = 'connected';
						$updates['current_step'] = 'downloading';
						$updates['total_chunks'] = isset( $source_status['total_chunks'] ) ? (int) $source_status['total_chunks'] : 0;
						$updates['total_bytes']  = isset( $source_status['total_bytes'] ) ? (int) $source_status['total_bytes'] : 0;
						if ( isset( $source_status['chunk_size'] ) ) {
							$updates['chunk_size'] = (int) $source_status['chunk_size'];
						}

						// Fetch package-info once so we have stable site_url/home_url/wp_version for migration config.
						$pkg_info = $this->fetch_source_package_info_once( $session );
						if ( is_array( $pkg_info ) ) {
							$updates['package_info'] = $pkg_info;
						}
					} elseif ( 'failed' === $source_state ) {
						$updates['status'] = 'failed';
						$updates['error']  = isset( $source_status['message'] ) ? (string) $source_status['message'] : __( 'Package creation failed on source site.', 'admin-site-enhancements' );
					}

					if ( count( $updates ) > 1 ) {
						$transfer->update_receive_session( $transfer_id, $updates );
						$session = array_merge( $session, $updates );
						$status  = isset( $session['status'] ) ? (string) $session['status'] : $status;
						$total_chunks = isset( $session['total_chunks'] ) ? (int) $session['total_chunks'] : $total_chunks;
					} else {
						$transfer->update_receive_session( $transfer_id, $updates );
						$session = array_merge( $session, $updates );
					}
				}
			}
		}

		// B) Downloading: if package is ready, download a small bounded batch per poll.
		if ( $allow_download && $has_source_creds ) {
			$total_chunks    = isset( $session['total_chunks'] ) ? (int) $session['total_chunks'] : 0;
			$chunks_received = isset( $session['chunks_received'] ) ? (int) $session['chunks_received'] : 0;

			if ( $total_chunks > 0 && $chunks_received < $total_chunks ) {
				$async_worker_last_at      = isset( $session['async_worker_last_at'] ) ? (int) $session['async_worker_last_at'] : 0;
				$async_worker_stale_after = 20;
				$async_worker_is_fresh    = ( $async_worker_last_at > 0 && ( $now - $async_worker_last_at ) < $async_worker_stale_after );

				// Browser downloader should remain a fallback. If async is active, avoid writing chunks here.
				if ( ! $async_worker_is_fresh ) {
					$tick_throttle_sec = 2;
					$last_tick_at      = isset( $session['tick_last_at'] ) ? (int) $session['tick_last_at'] : 0;
					if ( $last_tick_at <= 0 || ( $now - $last_tick_at ) >= $tick_throttle_sec ) {
						$batch = $this->download_transfer_chunks_batch( $transfer_id, $transfer, $session, 3, 8 );
						if ( is_wp_error( $batch ) ) {
							$transfer->update_receive_session( $transfer_id, array(
								'status' => 'failed',
								'error'  => $batch->get_error_message(),
							) );
							$session['status'] = 'failed';
							$session['error']  = $batch->get_error_message();
							return $session;
						}

						$session = $batch;

						// If download is complete, kick off migration initialization (same logic as async worker).
						$total_chunks    = isset( $session['total_chunks'] ) ? (int) $session['total_chunks'] : 0;
						$chunks_received = isset( $session['chunks_received'] ) ? (int) $session['chunks_received'] : 0;
						if ( $total_chunks > 0 && $chunks_received >= $total_chunks ) {
							// Re-read the session from storage to check whether the async worker
							// has already started or is starting a migration (race condition guard).
							$latest_session = $transfer->get_receive_session( $transfer_id );
							if ( is_array( $latest_session ) ) {
								$has_migration  = ! empty( $latest_session['migration_id'] ) && wp_is_uuid( (string) $latest_session['migration_id'] );
								$migration_pending = ! empty( $latest_session['migration_pending'] );
								if ( $has_migration || $migration_pending ) {
									// Async worker already handled migration initialization; skip.
									$session = array_merge( $session, $latest_session );
									return $session;
								}
							}

							$migrated = $this->maybe_start_migration_after_download( $transfer_id, $transfer, $session );
							if ( is_wp_error( $migrated ) ) {
								$transfer->update_receive_session( $transfer_id, array(
									'status' => 'failed',
									'error'  => $migrated->get_error_message(),
								) );
								$session['status'] = 'failed';
								$session['error']  = $migrated->get_error_message();
								return $session;
							}
							$session = $migrated;
						}
					}
				}
			}
		}

		return $session;
	}

	/**
	 * Fetch source /transfer/package-status once (no long-poll).
	 *
	 * @since 8.7.0
	 *
	 * @param array $session Transfer receive session (must include source_url/package_id/token/signature).
	 * @return array|WP_Error Decoded response array on success.
	 */
	private function fetch_source_package_status_once( $session ) {
		$url = trailingslashit( $session['source_url'] ) . 'wp-json/asenha/v1/transfer/package-status';

		$response = wp_remote_post( $url, array(
			'timeout'   => 12,
			'sslverify' => ! $this->helper->is_localhost(),
			'body'      => array(
				'package_id' => $session['package_id'],
				'token'      => $session['token'],
				'signature'  => $session['signature'],
			),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'asenha_source_status_failed', __( 'Failed to fetch package status from source site.', 'admin-site-enhancements' ) );
		}

		return $data;
	}

	/**
	 * Fetch source /transfer/package-info once (used to capture stable site_url/home_url/etc).
	 *
	 * @since 8.7.0
	 *
	 * @param array $session Transfer receive session (must include source_url/package_id/token/signature).
	 * @return array|WP_Error Decoded response array on success.
	 */
	private function fetch_source_package_info_once( $session ) {
		$url = trailingslashit( $session['source_url'] ) . 'wp-json/asenha/v1/transfer/package-info';

		$response = wp_remote_post( $url, array(
			'timeout'   => 12,
			'sslverify' => ! $this->helper->is_localhost(),
			'body'      => array(
				'package_id' => $session['package_id'],
				'token'      => $session['token'],
				'signature'  => $session['signature'],
			),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'asenha_source_info_failed', __( 'Failed to fetch package info from source site.', 'admin-site-enhancements' ) );
		}

		return $data;
	}

	/**
	 * Download a small bounded batch of chunks and append to the local transfer zip.
	 *
	 * @since 8.7.0
	 *
	 * @param string                     $transfer_id Transfer ID.
	 * @param ASENHA_Site_Backup_Transfer $transfer    Transfer object.
	 * @param array                      $session     Transfer receive session.
	 * @param int                        $max_chunks  Max chunks per tick.
	 * @param int                        $max_seconds Max seconds per tick.
	 * @return array|WP_Error Updated session on success.
	 */
	private function download_transfer_chunks_batch( $transfer_id, $transfer, $session, $max_chunks, $max_seconds ) {
		$total_chunks = isset( $session['total_chunks'] ) ? (int) $session['total_chunks'] : 0;
		if ( $total_chunks <= 0 ) {
			return new WP_Error( 'asenha_invalid_package_info', __( 'Invalid package information.', 'admin-site-enhancements' ) );
		}

		$backup_dir = $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();

		// Prevent overlapping browser ticks (multiple tabs/polls).
		$lock_file   = $backup_dir . '/transfer_lock_' . sanitize_file_name( $transfer_id ) . '.lock';
		$lock_handle = fopen( $lock_file, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $lock_handle ) {
			return new WP_Error( 'asenha_transfer_lock_failed', __( 'Failed to acquire transfer lock.', 'admin-site-enhancements' ) );
		}
		if ( ! flock( $lock_handle, LOCK_EX | LOCK_NB ) ) {
			// Another tick/worker is already downloading. Keep UI responsive.
			$lock_busy_log_key = 'asenha_transfer_browser_lock_busy_' . $transfer_id;
			if ( false === get_transient( $lock_busy_log_key ) ) {
				$logger = new ASENHA_Site_Backup_Logger();
				$logger->log(
					'transfer',
					'info',
					__( 'Transfer lock busy; skipped overlapping browser tick.', 'admin-site-enhancements' ),
					array(
						'transfer_id' => $transfer_id,
					)
				);
				set_transient( $lock_busy_log_key, 1, 30 );
			}
			fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $session;
		}

		$package_file = $backup_dir . '/transfer_receive_' . $transfer_id . '.zip';

		$starting_chunk  = isset( $session['chunks_received'] ) ? (int) $session['chunks_received'] : 0;
		$bytes_received  = isset( $session['bytes_received'] ) ? (int) $session['bytes_received'] : 0;
		$file_mode       = ( $starting_chunk > 0 ) ? 'ab' : 'wb';
		$file_handle     = fopen( $package_file, $file_mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $file_handle ) {
			flock( $lock_handle, LOCK_UN );
			fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'asenha_transfer_file_failed', __( 'Failed to create or resume package file.', 'admin-site-enhancements' ) );
		}

		$connection_info = array(
			'source_url' => $session['source_url'],
			'package_id' => $session['package_id'],
			'token'      => $session['token'],
			'signature'  => $session['signature'],
		);

		$chunks_received = $starting_chunk;
		$deadline        = microtime( true ) + max( 1, (int) $max_seconds );
		$max_chunks      = max( 1, (int) $max_chunks );

		// Ensure status is downloading while we tick.
		$transfer->update_receive_session( $transfer_id, array(
			'status'       => 'downloading',
			'current_step' => 'downloading',
		) );

		for ( $chunk_id = $starting_chunk; $chunk_id < $total_chunks; $chunk_id++ ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			if ( ( $chunk_id - $starting_chunk ) >= $max_chunks ) {
				break;
			}

			$chunk_result = $transfer->download_chunk_direct( $connection_info, $chunk_id );
			if ( is_wp_error( $chunk_result ) ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				flock( $lock_handle, LOCK_UN );
				fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return $chunk_result;
			}

			fwrite( $file_handle, $chunk_result['data'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$bytes_received += (int) $chunk_result['size'];
			$chunks_received++;
			unset( $chunk_result );
		}

		fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$updates = array(
			'chunks_received' => $chunks_received,
			'bytes_received'  => $bytes_received,
			'tick_last_at'    => time(),
			'status'          => 'downloading',
			'current_step'    => 'downloading',
		);

		$transfer->update_receive_session( $transfer_id, $updates );

		flock( $lock_handle, LOCK_UN );
		fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array_merge( $session, $updates );
	}

	/**
	 * Bootstrap migration state and worker after transfer download is complete.
	 *
	 * Shared by browser fallback kickoff and async transfer worker to keep the
	 * transfer->migration handoff logic consistent.
	 *
	 * @since 8.7.0
	 *
	 * @param string                     $transfer_id Transfer ID.
	 * @param ASENHA_Site_Backup_Transfer $transfer    Transfer object.
	 * @param array                      $session     Transfer receive session.
	 * @param array                      $args        Optional arguments.
	 * @return array|WP_Error Updated receive session on success.
	 */
	private function bootstrap_transfer_migration_after_download( $transfer_id, $transfer, $session, $args = array() ) {
		$args = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'set_migration_pending' => false,
				'refresh_session'       => true,
			)
		);

		$backup_dir   = $this->helper->get_backup_directory();
		$package_file = $backup_dir . '/transfer_receive_' . $transfer_id . '.zip';

		// Verify the downloaded file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $package_file ) || filesize( $package_file ) <= 0 ) {
			return new WP_Error( 'asenha_transfer_empty', __( 'Downloaded package is empty or corrupted.', 'admin-site-enhancements' ) );
		}

		if ( ! empty( $args['refresh_session'] ) ) {
			$fresh_session = $transfer->get_receive_session( $transfer_id );
			if ( is_array( $fresh_session ) ) {
				$session = $fresh_session;
			}
		}

		$package_size    = (int) filesize( $package_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		$total_bytes     = isset( $session['total_bytes'] ) ? (int) $session['total_bytes'] : 0;
		$bytes_received  = isset( $session['bytes_received'] ) ? (int) $session['bytes_received'] : 0;
		$minimum_zip_len = 22; // EOCD record length for an empty ZIP archive.

		// Reconcile stale session counters with the downloaded file size before checks.
		if ( $package_size > $bytes_received ) {
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'transfer',
				'warning',
				__( 'Transfer bytes counter reconciled from downloaded package size.', 'admin-site-enhancements' ),
				array(
					'transfer_id'            => $transfer_id,
					'session_bytes_received' => (int) $bytes_received,
					'package_size'           => (int) $package_size,
					'total_bytes'            => (int) $total_bytes,
				)
			);

			$bytes_received = $package_size;
			$transfer->update_receive_session(
				$transfer_id,
				array(
					'bytes_received'       => $bytes_received,
					'async_worker_last_at' => time(),
				)
			);
		}

		// Package file size is authoritative for transfer completeness.
		if ( $total_bytes > 0 && $package_size < $total_bytes ) {
			return new WP_Error( 'asenha_transfer_truncated', __( 'Downloaded package appears truncated.', 'admin-site-enhancements' ) );
		}

		if ( $package_size < $minimum_zip_len ) {
			return new WP_Error( 'asenha_transfer_invalid_zip', __( 'Downloaded package is too small to be a valid ZIP archive.', 'admin-site-enhancements' ) );
		}

		if ( ! $this->has_valid_zip_signature( $package_file ) ) {
			return new WP_Error( 'asenha_transfer_invalid_zip', __( 'Downloaded package is not a valid ZIP archive.', 'admin-site-enhancements' ) );
		}

		$existing_migration_id = isset( $session['migration_id'] ) ? sanitize_text_field( (string) $session['migration_id'] ) : '';
		if ( ! empty( $existing_migration_id ) && wp_is_uuid( $existing_migration_id ) ) {
			$transfer->update_receive_session(
				$transfer_id,
				array(
					'status'            => 'migrating',
					'current_step'      => 'extracting',
					'migration_pending' => false,
				)
			);
			return array_merge(
				$session,
				array(
					'status'            => 'migrating',
					'current_step'      => 'extracting',
					'migration_id'      => $existing_migration_id,
					'migration_pending' => false,
				)
			);
		}

		// If migration initialization is already in-flight, avoid duplicate bootstrap.
		$migration_pending = ! empty( $session['migration_pending'] );
		if ( $migration_pending ) {
			$last_update = isset( $session['last_update'] ) ? (int) $session['last_update'] : 0;
			$pending_age = ( $last_update > 0 ) ? ( time() - $last_update ) : 0;
			if ( $last_update > 0 && $pending_age < 60 ) {
				return array_merge(
					$session,
					array(
						'status'       => 'migrating',
						'current_step' => 'extracting',
					)
				);
			}
		}

		// Update status to migrating and optionally mark migration as pending to avoid races.
		$status_update = array(
			'status'       => 'migrating',
			'current_step' => 'extracting',
		);
		if ( ! empty( $args['set_migration_pending'] ) ) {
			$status_update['migration_pending'] = true;
		}
		$transfer->update_receive_session( $transfer_id, $status_update );

		// Build search/replace config.
		$package_info = isset( $session['package_info'] ) && is_array( $session['package_info'] ) ? $session['package_info'] : array();
		$source_url   = isset( $package_info['site_url'] ) ? (string) $package_info['site_url'] : '';
		if ( '' === $source_url && isset( $session['source_url'] ) ) {
			$source_url = (string) $session['source_url'];
		}
		$source_path  = isset( $package_info['abspath'] ) ? (string) $package_info['abspath'] : '';
		$new_url      = get_site_url();
		$new_path     = ABSPATH;
		if ( '' !== $source_path ) {
			$source_path = wp_normalize_path( $source_path );
		}
		if ( '' !== $new_path ) {
			$new_path = wp_normalize_path( $new_path );
		}

		$search_replace_config = array(
			'old_url'  => $source_url,
			'new_url'  => $new_url,
			'old_path' => $source_path,
			'new_path' => $new_path,
		);

		$archive_encryption_enabled = ! empty( $package_info['archive_encryption_enabled'] ) || ! empty( $session['archive_encryption_enabled'] );
		$archive_encryption_algo    = ! empty( $package_info['archive_encryption_algo'] )
			? sanitize_key( (string) $package_info['archive_encryption_algo'] )
			: ( ! empty( $session['archive_encryption_algo'] ) ? sanitize_key( (string) $session['archive_encryption_algo'] ) : '' );
		$archive_passphrase_required = ! empty( $package_info['archive_passphrase_required'] ) || ! empty( $session['archive_passphrase_required'] ) || $archive_encryption_enabled;
		$archive_passphrase          = '';
		if ( $archive_passphrase_required ) {
			$archive_passphrase = $this->helper->get_operation_secret( $transfer_id, $backup_dir );
			if ( false === $archive_passphrase || '' === $archive_passphrase ) {
				$archive_passphrase = $this->helper->find_operation_secret( $transfer_id );
			}
			if ( false === $archive_passphrase || '' === $archive_passphrase ) {
				return new WP_Error( 'archive_passphrase_required', __( 'Archive passphrase is required by the source package. Enter it before starting the transfer.', 'admin-site-enhancements' ) );
			}
		}

		$migration_id = wp_generate_uuid4();
		$filename     = basename( $package_file );
		if ( '' !== $archive_passphrase ) {
			$saved_secret = $this->helper->save_operation_secret( $migration_id, $archive_passphrase, $backup_dir );
			if ( ! $saved_secret ) {
				return new WP_Error( 'archive_passphrase_store_failed', __( 'Failed to securely store the archive passphrase for migration.', 'admin-site-enhancements' ) );
			}
		}

		$components = array( 'all' );
		if ( isset( $session['components'] ) && is_array( $session['components'] ) && ! empty( $session['components'] ) ) {
			$components = array_map( 'sanitize_text_field', $session['components'] );
		}

		$public_progress_token   = wp_generate_password( 20, false, false );
		$public_progress_relpath = 'asenha-migration-progress/migration_progress_' . $migration_id . '_' . $public_progress_token . '.json';
		$public_progress_url     = $this->helper->wp_content_relpath_to_url( $public_progress_relpath );

		$this->helper->save_restore_dir_mapping( $migration_id, $backup_dir );

		$migration_state = array(
			'id'                         => $migration_id,
			'transfer_id'                => $transfer_id,
			'components'                 => $components,
			'search_replace_config'      => $search_replace_config,
			'status'                     => 'starting',
			'finalized'                  => false,
			'progress'                   => 0,
			'started_at'                 => time(),
			'current_step'               => 'extracting',
			'message'                    => __( 'Initializing migration', 'admin-site-enhancements' ),
			'filename'                   => $filename,
			'backup_dir'                 => $backup_dir,
			'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
			'archive_encryption_algo'    => $archive_encryption_enabled ? ( $archive_encryption_algo ? $archive_encryption_algo : 'aes-256' ) : '',
			'archive_passphrase_required' => (bool) $archive_passphrase_required,
			'public_progress_relpath'    => $public_progress_relpath,
			'public_progress_url'        => $public_progress_url,
		);

		set_transient( 'asenha_migration_state_' . $migration_id, $migration_state, HOUR_IN_SECONDS );
		$this->helper->save_restore_state_file( $migration_id, $migration_state, $backup_dir );

		$public_payload = array(
			'id'           => $migration_id,
			'status'       => 'starting',
			'finalized'    => false,
			'progress'     => 0,
			'current_step' => 'extracting',
			'last_update'  => time(),
			'sub_progress' => array(
				'label' => 'starting',
			),
		);
		$this->helper->write_public_migration_progress_file( $public_progress_relpath, $public_payload );

		$transfer->update_receive_session(
			$transfer_id,
			array(
				'migration_id'      => $migration_id,
				'status'            => 'migrating',
				'current_step'      => 'extracting',
				'migration_pending' => false,
			)
		);

		$spawned = $this->helper->spawn_migration_request( $migration_id, $filename, $components, $search_replace_config );
		if ( ! $spawned ) {
			$error_message = __( 'Failed to start migration worker.', 'admin-site-enhancements' );
			$failed_state  = array_merge(
				$migration_state,
				array(
					'status'      => 'failed',
					'error'       => $error_message,
					'message'     => $error_message,
					'current_step' => 'extracting',
				)
			);

			$transfer->update_receive_session(
				$transfer_id,
				array(
					'status'            => 'failed',
					'error'             => $error_message,
					'migration_pending' => false,
				)
			);

			set_transient( 'asenha_migration_state_' . $migration_id, $failed_state, HOUR_IN_SECONDS );
			$this->helper->save_restore_state_file( $migration_id, $failed_state, $backup_dir );
			$this->helper->write_public_migration_progress_file(
				$public_progress_relpath,
				array(
					'id'           => $migration_id,
					'status'       => 'failed',
					'finalized'    => false,
					'progress'     => 0,
					'current_step' => 'extracting',
					'last_update'  => time(),
					'error'        => $error_message,
				)
			);

			return new WP_Error( 'asenha_migration_spawn_failed', $error_message );
		}

		return array_merge(
			$session,
			array(
				'status'              => 'migrating',
				'current_step'        => 'extracting',
				'migration_id'        => $migration_id,
				'public_progress_url' => $public_progress_url,
			)
		);
	}

	/**
	 * Initialize migration after download completes (same logic as async transfer worker, but without exiting).
	 *
	 * @since 8.7.0
	 *
	 * @param string                     $transfer_id Transfer ID.
	 * @param ASENHA_Site_Backup_Transfer $transfer    Transfer object.
	 * @param array                      $session     Transfer receive session.
	 * @return array|WP_Error Updated session on success.
	 */
	private function maybe_start_migration_after_download( $transfer_id, $transfer, $session ) {
		return $this->bootstrap_transfer_migration_after_download(
			$transfer_id,
			$transfer,
			$session,
			array(
				'set_migration_pending' => false,
				'refresh_session'       => true,
			)
		);
	}

	/**
	 * Determine whether a file starts with a valid ZIP signature.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path Absolute file path.
	 * @return bool True when the signature matches a ZIP local/empty/spanned header.
	 */
	private function has_valid_zip_signature( $file_path ) {
		$file_path = (string) $file_path;
		if ( '' === $file_path || ! file_exists( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return false;
		}

		$handle = fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return false;
		}

		$signature = fread( $handle, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $signature || strlen( $signature ) < 4 ) {
			return false;
		}

		return in_array( $signature, array( "PK\x03\x04", "PK\x05\x06", "PK\x07\x08" ), true );
	}

	/**
	 * Spawn an asynchronous import-from-URL request via non-blocking loopback.
	 *
	 * @since 8.7.0
	 *
	 * @param string $job_id Job ID.
	 * @return bool True if request was sent, false on failure.
	 */
	private function spawn_import_from_url_request( $job_id ) {
		$job_id = sanitize_text_field( (string) $job_id );
		if ( empty( $job_id ) ) {
			return false;
		}

		$url = add_query_arg(
			array(
				'action' => 'asenha_process_import_from_url_async',
				'job_id' => $job_id,
				'nonce'  => wp_create_nonce( 'asenha_async_import_from_url_' . $job_id ),
			),
			admin_url( 'admin-ajax.php' )
		);

		$args = array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		$response = wp_remote_post( $url, $args );
		return ! is_wp_error( $response );
	}

	/**
	 * Spawn an asynchronous transfer request via non-blocking loopback.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id Transfer ID.
	 * @return bool True if request was sent, false on failure.
	 */
	private function spawn_transfer_request( $transfer_id ) {
		$url = add_query_arg(
			array(
				'action'      => 'asenha_process_transfer_async',
				'transfer_id' => $transfer_id,
				'nonce'       => wp_create_nonce( 'asenha_async_transfer_' . $transfer_id ),
			),
			admin_url( 'admin-ajax.php' )
		);

		$args = array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		$response = wp_remote_post( $url, $args );

		return ! is_wp_error( $response );
	}

	/**
	 * AJAX: Process transfer asynchronously (loopback handler)
	 *
	 * Downloads chunks from the source site and assembles the package file,
	 * then triggers migration on completion.
	 *
	 * @since 8.7.0
	 */
	public function ajax_process_transfer_async() {
		// Verify nonce (using GET since this is a loopback request)
		$transfer_id = isset( $_GET['transfer_id'] ) ? sanitize_text_field( wp_unslash( $_GET['transfer_id'] ) ) : '';
		$nonce       = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

		if ( empty( $transfer_id ) || ! wp_verify_nonce( $nonce, 'asenha_async_transfer_' . $transfer_id ) ) {
			wp_die( 'Security check failed.', 'Forbidden', array( 'response' => 403 ) );
		}

		// Ensure the script continues even if user disconnects
		ignore_user_abort( true );

		// Increase execution time limit
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Increase memory limit for large transfers
		wp_raise_memory_limit( 'admin' );

		$transfer = new ASENHA_Site_Backup_Transfer();
		$session  = $transfer->get_receive_session( $transfer_id );

		if ( false === $session ) {
			wp_die( 'Transfer session not found.', 'Bad Request', array( 'response' => 400 ) );
		}

		// Check if package is still being created on source site (needs polling)
		$session_status = isset( $session['status'] ) ? $session['status'] : '';
		if ( 'creating' === $session_status || ( ! isset( $session['total_chunks'] ) || 0 === (int) $session['total_chunks'] ) ) {
			// Poll for package status (with poll_if_preparing = true)
			$connect_result = $transfer->connect_to_source( $transfer_id, true );

			if ( is_wp_error( $connect_result ) ) {
				$logger = new ASENHA_Site_Backup_Logger();
				$logger->log( 'migration', 'failed', sprintf(
					/* translators: %s: error message */
					__( 'Failed to get package info: %s', 'admin-site-enhancements' ),
					$connect_result->get_error_message()
				), array( 'transfer_id' => $transfer_id ) );
				wp_die( $connect_result->get_error_message(), 'Error', array( 'response' => 500 ) );
			}

			// Refresh session with updated package info
			$session = $transfer->get_receive_session( $transfer_id );
		}

		$total_chunks = isset( $session['total_chunks'] ) ? (int) $session['total_chunks'] : 0;
		$total_bytes  = isset( $session['total_bytes'] ) ? (int) $session['total_bytes'] : 0;

		if ( $total_chunks <= 0 ) {
			$error_message = __( 'Invalid package information.', 'admin-site-enhancements' );
			$transfer->update_receive_session( $transfer_id, array(
				'status' => 'failed',
				'error'  => $error_message,
			) );

			// Log transfer failure
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'transfer',
				'failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Transfer failed: %s', 'admin-site-enhancements' ),
					$error_message
				),
				array(
					'transfer_id' => $transfer_id,
					'source_url'  => isset( $session['source_url'] ) ? $session['source_url'] : '',
				)
			);

			wp_die( 'Invalid package information.', 'Bad Request', array( 'response' => 400 ) );
		}

		// Extract connection info once - don't re-read transient during download loop
		$connection_info = array(
			'source_url'  => $session['source_url'],
			'package_id'  => $session['package_id'],
			'token'       => $session['token'],
			'signature'   => $session['signature'],
		);

		// Update status to downloading
		$transfer->update_receive_session( $transfer_id, array(
			'status'               => 'downloading',
			'current_step'         => 'downloading',
			'async_worker_last_at' => time(),
		) );

		// Prepare the output file path.
		$backup_dir   = $this->helper->get_backup_directory();
		$this->helper->create_backup_directory();
		$package_file = $backup_dir . '/transfer_receive_' . $transfer_id . '.zip';

		// Use the same transfer lock file as browser fallback to prevent concurrent writers.
		$lock_file   = $backup_dir . '/transfer_lock_' . sanitize_file_name( $transfer_id ) . '.lock';
		$lock_handle = fopen( $lock_file, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $lock_handle ) {
			$error_message = __( 'Failed to acquire transfer lock.', 'admin-site-enhancements' );
			$transfer->update_receive_session(
				$transfer_id,
				array(
					'status' => 'failed',
					'error'  => $error_message,
				)
			);
			wp_die( esc_html( $error_message ), 'Server Error', array( 'response' => 500 ) );
		}

		if ( ! flock( $lock_handle, LOCK_EX | LOCK_NB ) ) {
			// Another worker is downloading. Exit quietly and let the active worker continue.
			$lock_busy_log_key = 'asenha_transfer_lock_busy_' . $transfer_id;
			if ( false === get_transient( $lock_busy_log_key ) ) {
				$logger = new ASENHA_Site_Backup_Logger();
				$logger->log(
					'transfer',
					'info',
					__( 'Transfer lock busy; skipped overlapping async worker.', 'admin-site-enhancements' ),
					array(
						'transfer_id' => $transfer_id,
					)
				);
				set_transient( $lock_busy_log_key, 1, 30 );
			}
			fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			wp_die();
		}

		// Get the memory limit in bytes for batch processing check
		$memory_limit_bytes = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		// Leave 50MB headroom for safety
		$memory_threshold = $memory_limit_bytes - ( 50 * 1024 * 1024 );

		// Check if we're resuming from a previous batch (chunks already downloaded).
		// Reconcile session progress with actual file size to avoid accidental truncation.
		$starting_chunk = isset( $session['chunks_received'] ) ? (int) $session['chunks_received'] : 0;
		$bytes_received = isset( $session['bytes_received'] ) ? (int) $session['bytes_received'] : 0;
		$session_chunk_size = isset( $session['chunk_size'] ) ? (int) $session['chunk_size'] : 0;
		$derived_chunk_size = 0;
		if ( $total_chunks > 0 && $total_bytes > 0 ) {
			$derived_chunk_size = (int) ceil( $total_bytes / max( 1, $total_chunks ) );
		}
		if ( $session_chunk_size > 0 ) {
			$chunk_size = $session_chunk_size;
		} elseif ( $derived_chunk_size > 0 ) {
			$chunk_size = $derived_chunk_size;
		} else {
			$chunk_size = 1024 * 1024;
		}
		$chunk_size     = max( 1, (int) $chunk_size );
		$disk_bytes     = 0;
		$starting_chunk_from_disk = 0;
		$force_progress_reset = false;

		if ( file_exists( $package_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$disk_bytes = (int) filesize( $package_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $disk_bytes < 0 ) {
				$disk_bytes = 0;
			}
		}

		if ( $disk_bytes > 0 ) {
			$starting_chunk_from_disk = (int) floor( $disk_bytes / $chunk_size );
		}

		$starting_chunk = max( 0, (int) $starting_chunk );
		if ( $disk_bytes > 0 ) {
			// Prefer on-disk progress as source of truth when session counters drift.
			$starting_chunk = $starting_chunk_from_disk;
			$bytes_received = max( $bytes_received, $disk_bytes );
		} elseif ( $starting_chunk > 0 ) {
			$starting_chunk = 0;
			$bytes_received = 0;
			$force_progress_reset = true;
		} elseif ( $bytes_received > 0 ) {
			$bytes_received = 0;
			$force_progress_reset = true;
		}

		if ( $starting_chunk > $total_chunks ) {
			$starting_chunk = $total_chunks;
		}

		if ( $disk_bytes > 0 && $bytes_received < $disk_bytes ) {
			$bytes_received = $disk_bytes;
		}

		$file_mode = ( $starting_chunk > 0 || $disk_bytes > 0 ) ? 'ab' : 'wb';

		$transfer->update_receive_session(
			$transfer_id,
			array(
				'chunks_received'      => $starting_chunk,
				'bytes_received'       => $bytes_received,
				'allow_progress_reset' => $force_progress_reset,
				'async_worker_last_at' => time(),
			)
		);

		$transfer_logger = new ASENHA_Site_Backup_Logger();
		$transfer_logger->log(
			'transfer',
			'info',
			__( 'Transfer download resume state initialized.', 'admin-site-enhancements' ),
			array(
				'transfer_id'          => $transfer_id,
				'total_chunks'         => (int) $total_chunks,
				'total_bytes'          => (int) $total_bytes,
				'resolved_chunk_size'  => (int) $chunk_size,
				'starting_chunk'       => (int) $starting_chunk,
				'bytes_received'       => (int) $bytes_received,
				'disk_bytes'           => (int) $disk_bytes,
			)
		);

		// Open file with the correct mode (append for resume, write for new).
		$file_handle = fopen( $package_file, $file_mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $file_handle ) {
			$error_message = $starting_chunk > 0
				? __( 'Failed to resume download.', 'admin-site-enhancements' )
				: __( 'Failed to create package file.', 'admin-site-enhancements' );
			$transfer->update_receive_session( $transfer_id, array(
				'status' => 'failed',
				'error'  => $error_message,
			) );

			// Log transfer failure
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'transfer',
				'failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Transfer failed: %s', 'admin-site-enhancements' ),
					$error_message
				),
				array(
					'transfer_id' => $transfer_id,
					'source_url'  => isset( $session['source_url'] ) ? $session['source_url'] : '',
				)
			);

			flock( $lock_handle, LOCK_UN );
			fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			wp_die( esc_html( $error_message ), 'Server Error', array( 'response' => 500 ) );
		}

		$chunks_received = $starting_chunk;

		for ( $chunk_id = $starting_chunk; $chunk_id < $total_chunks; $chunk_id++ ) {
			// Download chunk using stored connection info (no transient reads)
			$chunk_result = $transfer->download_chunk_direct( $connection_info, $chunk_id );

			if ( is_wp_error( $chunk_result ) ) {
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_delete_file( $package_file );

				$error_message = $chunk_result->get_error_message();
				$transfer->update_receive_session( $transfer_id, array(
					'status' => 'failed',
					'error'  => $error_message,
				) );

				// Log transfer failure
				$logger = new ASENHA_Site_Backup_Logger();
				$logger->log(
					'transfer',
					'failed',
					sprintf(
						/* translators: %s: error message */
						__( 'Transfer failed: %s', 'admin-site-enhancements' ),
						$error_message
					),
					array(
						'transfer_id' => $transfer_id,
						'source_url'  => isset( $session['source_url'] ) ? $session['source_url'] : '',
					)
				);

				flock( $lock_handle, LOCK_UN );
				fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_die( 'Chunk download failed: ' . esc_html( $error_message ), 'Server Error', array( 'response' => 500 ) );
			}

			// Write chunk data to file immediately
			fwrite( $file_handle, $chunk_result['data'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			// Track progress locally
			$chunk_size = $chunk_result['size'];
			$bytes_received += $chunk_size;
			$chunks_received++;

			// Free memory from chunk data immediately after writing to file
			unset( $chunk_result );

			// Force garbage collection every 10 chunks to prevent memory accumulation
			// This is necessary because PHP's GC doesn't run often enough during long loops
			if ( $chunks_received % 10 === 0 ) {
				gc_collect_cycles();
			}

			// Update progress every 5 chunks or on the last chunk (reduces transient writes)
			if ( $chunks_received % 5 === 0 || $chunks_received === $total_chunks ) {
				$transfer->update_receive_session( $transfer_id, array(
					'chunks_received'      => $chunks_received,
					'bytes_received'       => $bytes_received,
					'async_worker_last_at' => time(),
				) );
			}

			// BATCH RESTART: Check memory usage and spawn continuation if approaching limit
			// This ensures large downloads complete even with limited memory
			$current_memory = memory_get_usage( true );
			if ( $current_memory > $memory_threshold && $chunks_received < $total_chunks ) {
				// Close the file handle
				fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				// Update session with current progress
				$transfer->update_receive_session( $transfer_id, array(
					'chunks_received'      => $chunks_received,
					'bytes_received'       => $bytes_received,
					'batch_restart'        => true,
					'async_worker_last_at' => time(),
				) );

				// Spawn a new async request to continue downloading
				$this->spawn_transfer_request( $transfer_id );

				// Exit this process cleanly - new process will continue
				flock( $lock_handle, LOCK_UN );
				fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_die();
			}
		}

		fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		flock( $lock_handle, LOCK_UN );
		fclose( $lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// Verify the downloaded file
		if ( ! file_exists( $package_file ) || filesize( $package_file ) <= 0 ) {
			$error_message = __( 'Downloaded package is empty or corrupted.', 'admin-site-enhancements' );
			$transfer->update_receive_session( $transfer_id, array(
				'status' => 'failed',
				'error'  => $error_message,
			) );

			// Log transfer failure
			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'transfer',
				'failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Transfer failed: %s', 'admin-site-enhancements' ),
					$error_message
				),
				array(
					'transfer_id' => $transfer_id,
					'source_url'  => isset( $session['source_url'] ) ? $session['source_url'] : '',
				)
			);

			wp_die( 'Downloaded package is empty or corrupted.', 'Server Error', array( 'response' => 500 ) );
		}

		$final_size = (int) filesize( $package_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( $final_size > $bytes_received ) {
			$bytes_received = $final_size;
		}
		$transfer->update_receive_session(
			$transfer_id,
			array(
				'chunks_received'      => min( $total_chunks, max( $chunks_received, $starting_chunk ) ),
				'bytes_received'       => $bytes_received,
				'async_worker_last_at' => time(),
			)
		);

		$logger     = new ASENHA_Site_Backup_Logger();
		$logger->log(
			'transfer',
			'info',
			sprintf(
				/* translators: 1: expected total bytes, 2: received bytes, 3: final file size */
				__( 'Transfer download completed. Expected: %1$d bytes, received: %2$d bytes, file size: %3$d bytes.', 'admin-site-enhancements' ),
				(int) $total_bytes,
				(int) $bytes_received,
				(int) $final_size
			),
			array(
				'transfer_id'         => $transfer_id,
				'source_url'          => isset( $session['source_url'] ) ? $session['source_url'] : '',
				'total_chunks'        => (int) $total_chunks,
				'chunks_received'     => (int) $chunks_received,
				'resolved_chunk_size' => (int) $chunk_size,
				'starting_chunk'      => (int) $starting_chunk,
				'disk_bytes'          => (int) $disk_bytes,
			)
		);

		$migration_bootstrap = $this->bootstrap_transfer_migration_after_download(
			$transfer_id,
			$transfer,
			$session,
			array(
				'set_migration_pending' => true,
				'refresh_session'       => true,
			)
		);
		if ( is_wp_error( $migration_bootstrap ) ) {
			$error_message = $migration_bootstrap->get_error_message();
			$transfer->update_receive_session(
				$transfer_id,
				array(
					'status'            => 'failed',
					'error'             => $error_message,
					'migration_pending' => false,
				)
			);

			$logger = new ASENHA_Site_Backup_Logger();
			$logger->log(
				'transfer',
				'failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Transfer failed: %s', 'admin-site-enhancements' ),
					$error_message
				),
				array(
					'transfer_id' => $transfer_id,
					'source_url'  => isset( $session['source_url'] ) ? $session['source_url'] : '',
				)
			);
		}

		// IMPORTANT: Do not delete the downloaded package file here.
		// Migration may continue in follow-up workers and/or the standalone DB runner.
		// Transfer finalization (including deletion + notifying source) is handled at completion.

		wp_die(); // End the request cleanly.
	}

	/**
	 * AJAX: Create transfer package asynchronously (source site loopback handler)
	 *
	 * This handler creates the backup package on the source site in a separate
	 * PHP process with unlimited execution time. Called via loopback request
	 * when target site requests package info.
	 *
	 * @since 8.7.0
	 */
	public function ajax_create_transfer_package_async() {
		// Verify nonce (using GET since this is a loopback request)
		$package_id = isset( $_GET['package_id'] ) ? sanitize_text_field( wp_unslash( $_GET['package_id'] ) ) : '';
		$nonce      = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

		if ( empty( $package_id ) || ! wp_verify_nonce( $nonce, 'asenha_async_transfer_package_' . $package_id ) ) {
			wp_die( 'Security check failed.', 'Forbidden', array( 'response' => 403 ) );
		}

		// Ensure the script continues even if user disconnects
		ignore_user_abort( true );

		// CRITICAL: Remove execution time limit for large backups
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Increase memory limit for large backups
		wp_raise_memory_limit( 'admin' );

		// Get transfer session to retrieve components
		$transfer = new ASENHA_Site_Backup_Transfer();
		$session  = $transfer->get_send_session( $package_id );

		if ( false === $session ) {
			wp_die( 'Transfer session not found.', 'Bad Request', array( 'response' => 400 ) );
		}

		$components = isset( $session['components'] ) ? $session['components'] : array( 'all' );

		// Create the transfer package
		$transfer_api = new ASENHA_Site_Backup_Transfer_API();
		$result = $transfer_api->create_transfer_package_async( $package_id, $components );

		if ( is_wp_error( $result ) ) {
			wp_die( $result->get_error_message(), 'Error', array( 'response' => 500 ) );
		}

		wp_die(); // End the request cleanly
	}

	/**
	 * AJAX: Download emergency restore script
	 *
	 * Generates and serves a standalone PHP script that can restore backups
	 * when the WordPress admin is inaccessible.
	 *
	 * @since 8.7.0
	 */
	public function ajax_download_restore_script() {
		// Verify nonce
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'asenha_site_backup_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'admin-site-enhancements' ) );
		}

		// Check capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) );
		}

		// Generate random token for filename
		$token = wp_generate_password( 16, false, false );

		// Get backup directory path
		$backup_dir = $this->helper->get_backup_directory();

		// Get database credentials
		$db_host            = DB_HOST;
		$db_name            = DB_NAME;
		$db_user            = DB_USER;
		$database_password  = DB_PASSWORD;
		$db_prefix          = $GLOBALS['wpdb']->prefix;
		$db_charset         = defined( 'DB_CHARSET' ) ? DB_CHARSET : 'utf8mb4';
		$db_collate         = ASENHA_Site_Backup_DB_Handler::get_target_collate();

		// Get absolute path to WordPress root
		$abspath = ABSPATH;

		// Build the script content
		$script_content = $this->build_emergency_restore_script( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate );
		if ( is_wp_error( $script_content ) ) {
			wp_die( esc_html( $script_content->get_error_message() ) );
		}

		// Set headers for file download
		$filename = 'emergency-restore-' . $token . '.php';
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Pragma: public' );
		header( 'Content-Length: ' . strlen( $script_content ) );

		// Clean output buffer
		if ( ob_get_level() ) {
			ob_end_clean();
		}

		// Output script content
		echo $script_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		exit;
	}

	/**
	 * AJAX: Install emergency restore script into the WordPress root folder (ABSPATH).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_install_restore_script() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ), 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ), 403 );
		}

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			wp_send_json_error( array( 'message' => __( 'Filesystem is not available.', 'admin-site-enhancements' ) ), 500 );
		}

		// Get backup directory path and database credentials.
		$backup_dir         = $this->helper->get_backup_directory();
		$db_host            = DB_HOST;
		$db_name            = DB_NAME;
		$db_user            = DB_USER;
		$database_password  = DB_PASSWORD;
		$db_prefix          = $GLOBALS['wpdb']->prefix;
		$db_charset         = defined( 'DB_CHARSET' ) ? DB_CHARSET : 'utf8mb4';
		$db_collate         = ASENHA_Site_Backup_DB_Handler::get_target_collate();
		$abspath            = ABSPATH;

		// Generate random token for filename (avoid collisions).
		$attempts = 0;
		$filename = '';
		$token    = '';
		do {
			$attempts++;
			$token    = wp_generate_password( 16, false, false );
			$filename = 'emergency-restore-' . $token . '.php';
			$path     = trailingslashit( ABSPATH ) . $filename;
		} while ( $wp_filesystem->exists( $path ) && $attempts < 5 );

		// Build the script content.
		$script_content = $this->build_emergency_restore_script( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate );
		if ( is_wp_error( $script_content ) ) {
			wp_send_json_error( array( 'message' => $script_content->get_error_message() ), 500 );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;
		if ( ! $wp_filesystem->put_contents( $target_path, $script_content, FS_CHMOD_FILE ) ) {
			wp_send_json_error( array( 'message' => __( 'Failed to write restore script to the WordPress root folder.', 'admin-site-enhancements' ) ), 500 );
		}

		// Persist filename so the UI can access/uninstall it later.
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		$options['site_backup']['restore_script_filename'] = $filename;
		update_option( ASENHA_SLUG_U . '_extra', $options );

		if ( isset( $this->helper ) && method_exists( $this->helper, 'is_mysql_database' ) && ! $this->helper->is_mysql_database() ) {
			$sqlite_runner_filename = 'asenha-emergency-sqlite-' . $token . '.php';
			$loaded                 = ASENHA_Site_Backup_Helper::load_script_generator();
			if ( ! is_wp_error( $loaded ) ) {
				$sqlite_runner_content = ASENHA_Site_Backup_Script_Generator::generate_emergency_sqlite_runner_script_content( $token, $abspath, $backup_dir );
				if ( ! is_wp_error( $sqlite_runner_content ) ) {
					$this->helper->install_emergency_sqlite_runner_script( $sqlite_runner_filename, $sqlite_runner_content );
				}
			}
		}

		$url = site_url( '/' . ltrim( $filename, '/' ) );

		wp_send_json_success(
			array(
				'installed' => true,
				'filename'  => $filename,
				'url'       => $url,
				'message'   => __( 'Restore script installed.', 'admin-site-enhancements' ),
			)
		);
	}

	/**
	 * AJAX: Uninstall emergency restore script from the WordPress root folder (ABSPATH).
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	public function ajax_uninstall_restore_script() {
		if ( ! check_ajax_referer( 'asenha_site_backup_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ), 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ), 403 );
		}

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			wp_send_json_error( array( 'message' => __( 'Filesystem is not available.', 'admin-site-enhancements' ) ), 500 );
		}

		$options          = get_option( ASENHA_SLUG_U . '_extra', array() );
		$stored_filename  = '';
		if ( isset( $options['site_backup']['restore_script_filename'] ) ) {
			$stored_filename = sanitize_file_name( (string) $options['site_backup']['restore_script_filename'] );
		}

		$filename = $stored_filename;
		if ( empty( $filename ) && isset( $_POST['filename'] ) ) {
			$filename = sanitize_file_name( wp_unslash( $_POST['filename'] ) );
		}

		if ( empty( $filename ) ) {
			wp_send_json_error( array( 'message' => __( 'No restore script filename provided.', 'admin-site-enhancements' ) ), 400 );
		}

		// Strict validation to avoid deleting arbitrary files.
		if ( 1 !== preg_match( '/^emergency-restore-[A-Za-z0-9]+\.php$/', $filename ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore script filename.', 'admin-site-enhancements' ) ), 400 );
		}

		$target_path = trailingslashit( ABSPATH ) . $filename;
		if ( $wp_filesystem->exists( $target_path ) && ! $this->is_emergency_restore_script_file( $target_path ) ) {
			wp_send_json_error( array( 'message' => __( 'The specified file does not appear to be an ASE restore script.', 'admin-site-enhancements' ) ), 400 );
		}

		if ( $wp_filesystem->exists( $target_path ) ) {
			$deleted = $wp_filesystem->delete( $target_path, false, 'f' );
			if ( ! $deleted ) {
				wp_send_json_error( array( 'message' => __( 'Failed to remove restore script from the WordPress root folder.', 'admin-site-enhancements' ) ), 500 );
			}
		}

		if ( 1 === preg_match( '/^emergency-restore-([A-Za-z0-9]+)\.php$/', $filename, $token_match ) ) {
			$sqlite_runner_filename = 'asenha-emergency-sqlite-' . $token_match[1] . '.php';
			$this->helper->uninstall_emergency_sqlite_runner_script( $sqlite_runner_filename );
		}

		// Clear persisted filename.
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		unset( $options['site_backup']['restore_script_filename'] );
		update_option( ASENHA_SLUG_U . '_extra', $options );

		wp_send_json_success(
			array(
				'installed' => false,
				'filename'  => '',
				'url'       => '',
				'message'   => __( 'Restore script removed.', 'admin-site-enhancements' ),
			)
		);
	}

	/**
	 * Check whether a file in ABSPATH is an ASE Emergency Restore Script.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Absolute file path.
	 * @return bool True if signature matches, false otherwise.
	 */
	private function is_emergency_restore_script_file( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return false;
		}

		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			return false;
		}

		// Read only the first few KB to check signature.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = file_get_contents( $path, false, null, 0, 8192 );
		if ( false === $head ) {
			return false;
		}

		return ( false !== strpos( $head, 'ASE Emergency Restore Script' ) );
	}

	/**
	 * Build emergency restore script content via the lazy-loaded generator.
	 *
	 * @since 9.1.3
	 *
	 * @param string $token             Security token.
	 * @param string $backup_dir        Backup directory path.
	 * @param string $abspath           WordPress root path.
	 * @param string $db_host           Database host.
	 * @param string $db_name           Database name.
	 * @param string $db_user           Database user.
	 * @param string $database_password Database password.
	 * @param string $db_prefix         Database table prefix.
	 * @param string $db_charset        Database charset.
	 * @param string $db_collate        Destination collation.
	 * @return string|WP_Error
	 */
	private function build_emergency_restore_script( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate ) {
		$loaded = ASENHA_Site_Backup_Helper::load_script_generator();
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		return ASENHA_Site_Backup_Script_Generator::generate_restore_script_content(
			$token,
			$backup_dir,
			$abspath,
			$db_host,
			$db_name,
			$db_user,
			$database_password,
			$db_prefix,
			$db_charset,
			$db_collate,
			array(
				'site_slug' => $this->helper->get_site_slug_for_backup_filename(),
				'is_mysql'  => $this->helper->is_mysql_database(),
			)
		);
	}

	/**
	 * Display admin notices.
	 */
	public function admin_notices() {
		$this->maybe_show_leftover_db_runner_notice();

		// Check if backup directory is writable
		$screen = get_current_screen();
		if ( $screen && 'tools_page_asenha-backup-migration' === $screen->id ) {
			if ( ! $this->helper->is_backup_directory_writable() ) {
				$result = $this->helper->create_backup_directory();
				if ( is_wp_error( $result ) ) {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'Warning: Backup directory is not writable. Please check file permissions.', 'admin-site-enhancements' );
					echo '</p></div>';
				}
			}

			// Show localhost notice if applicable
			$server_info = $this->helper->get_server_info();
			if ( $server_info['is_localhost'] ) {
				echo '<div class="notice notice-info is-dismissible"><p>';
				echo esc_html__( 'You are running WordPress on a local development environment. Some cloud storage features may not be available.', 'admin-site-enhancements' );
				echo '</p></div>';
			}

			$waf_notice = get_option( 'asenha_site_backup_waf_gate_notice', array() );
			if ( is_array( $waf_notice ) && ! empty( $waf_notice['backup_basename'] ) ) {
				$dismiss = isset( $_GET['asenha_dismiss_waf_gate_notice'] ) ? sanitize_key( wp_unslash( $_GET['asenha_dismiss_waf_gate_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( '1' === $dismiss && current_user_can( 'manage_options' ) ) {
					check_admin_referer( 'asenha_dismiss_waf_gate_notice' );
					delete_option( 'asenha_site_backup_waf_gate_notice' );
				} else {
					$dismiss_url = wp_nonce_url(
						add_query_arg( 'asenha_dismiss_waf_gate_notice', '1' ),
						'asenha_dismiss_waf_gate_notice'
					);
					echo '<div class="notice notice-warning"><p>';
					echo esc_html(
						sprintf(
							/* translators: %s: backup filename for the original Wordfence WAF loader */
							__( 'Wordfence Extended Protection was paused during migration. The original loader was saved as %s. Re-optimize Wordfence after validating this site.', 'admin-site-enhancements' ),
							(string) $waf_notice['backup_basename']
						)
					);
					echo ' <a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss', 'admin-site-enhancements' ) . '</a>';
					echo '</p></div>';
				}
			}
		}
	}

	/**
	 * Show a global warning when leftover DB runner scripts remain in ABSPATH.
	 *
	 * @since 9.1.1
	 *
	 * @return void
	 */
	private function maybe_show_leftover_db_runner_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$leftovers = $this->helper->get_leftover_db_runner_scripts();
		if ( empty( $leftovers ) ) {
			return;
		}

		$filenames    = array_keys( $leftovers );
		$count        = count( $filenames );
		$delete_after = 0;
		foreach ( $leftovers as $meta ) {
			$candidate = isset( $meta['delete_after'] ) ? (int) $meta['delete_after'] : 0;
			if ( $candidate > 0 && ( 0 === $delete_after || $candidate < $delete_after ) ) {
				$delete_after = $candidate;
			}
		}

		$formatted_when = ( $delete_after > 0 )
			? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $delete_after )
			: '';
		$filename_list  = implode( ', ', $filenames );

		$delete_url = wp_nonce_url(
			add_query_arg( 'asenha_delete_leftover_db_runners', '1' ),
			'asenha_delete_leftover_db_runners'
		);

		echo '<div class="notice notice-warning asenha-leftover-db-runner-notice" id="asenha-leftover-db-runner-notice"><p>';

		if ( 1 === $count ) {
			if ( '' !== $formatted_when ) {
				echo esc_html(
					sprintf(
						/* translators: 1: leftover runner filename, 2: scheduled deletion datetime */
						__( 'ASE Pro found a leftover database import runner script in the WordPress root directory (%1$s). This file contains database credentials and will be deleted automatically on %2$s.', 'admin-site-enhancements' ),
						$filename_list,
						$formatted_when
					)
				);
			} else {
				echo esc_html(
					sprintf(
						/* translators: %s: leftover runner filename */
						__( 'ASE Pro found a leftover database import runner script in the WordPress root directory (%s). This file contains database credentials and should be deleted.', 'admin-site-enhancements' ),
						$filename_list
					)
				);
			}
		} else {
			if ( '' !== $formatted_when ) {
				echo esc_html(
					sprintf(
						/* translators: 1: comma-separated leftover runner filenames, 2: scheduled deletion datetime */
						__( 'ASE Pro found leftover database import runner scripts in the WordPress root directory (%1$s). These files contain database credentials and will be deleted automatically on %2$s.', 'admin-site-enhancements' ),
						$filename_list,
						$formatted_when
					)
				);
			} else {
				echo esc_html(
					sprintf(
						/* translators: %s: comma-separated leftover runner filenames */
						__( 'ASE Pro found leftover database import runner scripts in the WordPress root directory (%s). These files contain database credentials and should be deleted.', 'admin-site-enhancements' ),
						$filename_list
					)
				);
			}
		}

		echo ' <a href="' . esc_url( $delete_url ) . '">' . esc_html__( 'Delete now', 'admin-site-enhancements' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Handle immediate deletion of leftover DB runner scripts from the admin notice.
	 *
	 * @since 9.1.1
	 *
	 * @return void
	 */
	public function maybe_delete_leftover_db_runner_scripts() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$requested = isset( $_GET['asenha_delete_leftover_db_runners'] ) ? sanitize_key( wp_unslash( $_GET['asenha_delete_leftover_db_runners'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '1' !== $requested ) {
			return;
		}

		check_admin_referer( 'asenha_delete_leftover_db_runners' );

		$this->helper->sweep_leftover_db_runner_scripts(
			array(
				'force_scan' => true,
				'delete_now' => true,
			)
		);

		$redirect = wp_get_referer();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url();
		}

		$redirect = remove_query_arg(
			array(
				'asenha_delete_leftover_db_runners',
				'_wpnonce',
			),
			$redirect
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	// =========================================================================
	// Sync AJAX Handlers
	// =========================================================================

	/**
	 * AJAX: Connect to a remote site for sync
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_connect() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$connection_info = isset( $_POST['connection_info'] ) ? sanitize_textarea_field( wp_unslash( $_POST['connection_info'] ) ) : '';

		if ( empty( $connection_info ) ) {
			wp_send_json_error( array( 'message' => __( 'Connection info is required.', 'admin-site-enhancements' ) ) );
		}

		$sync   = new ASENHA_Site_Backup_Sync();
		$result = $sync->connect( $connection_info );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Parse the connection info for storage in the session.
		$parsed = $sync->parse_connection_info( $connection_info );
		if ( is_wp_error( $parsed ) ) {
			wp_send_json_error( array( 'message' => $parsed->get_error_message() ) );
		}

		// Store connection data in a transient for the sync session.
		$session_data = array(
			'rest_url'   => $parsed['rest_url'],
			'secret_key' => $parsed['secret_key'],
			'site_info'  => isset( $result['site_info'] ) ? $result['site_info'] : array(),
			'connected_at' => time(),
		);
		set_transient( 'asenha_sync_session_' . get_current_user_id(), $session_data, HOUR_IN_SECONDS );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Disconnect from remote sync site
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_disconnect() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		delete_transient( 'asenha_sync_session_' . get_current_user_id() );
		wp_send_json_success();
	}

	/**
	 * AJAX: List source-site wp-content children for Sync manual selection tree.
	 *
	 * Source is direction-based:
	 * - push: local site wp-content
	 * - pull: remote site wp-content via sync REST endpoint
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_list_source_wp_content_children() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$direction = isset( $_POST['direction'] ) ? sanitize_text_field( wp_unslash( $_POST['direction'] ) ) : 'pull';
		if ( ! in_array( $direction, array( 'pull', 'push' ), true ) ) {
			$direction = 'pull';
		}

		$rel_dir = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$offset  = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit   = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 200;
		$limit   = max( 1, min( 500, $limit ) );

		if ( 'push' === $direction ) {
			$payload = $this->get_sync_wp_content_children_payload( $rel_dir, $offset, $limit );
			if ( is_wp_error( $payload ) ) {
				wp_send_json_error( array( 'message' => $payload->get_error_message() ) );
			}

			wp_send_json_success( $payload );
		}

		$session = get_transient( 'asenha_sync_session_' . get_current_user_id() );
		if ( empty( $session ) || ! is_array( $session ) || empty( $session['rest_url'] ) || empty( $session['secret_key'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Not connected to a remote site. Please connect first.', 'admin-site-enhancements' ) ) );
		}

		$sync      = new ASENHA_Site_Backup_Sync();
		$rest_url  = esc_url_raw( (string) $session['rest_url'] );
		$secret_key = sanitize_text_field( (string) $session['secret_key'] );

		$remote_response = $sync->remote_request(
			'files/wp-content-children',
			array(
				'path'   => $rel_dir,
				'offset' => $offset,
				'limit'  => $limit,
			),
			$rest_url,
			$secret_key
		);

		if ( is_wp_error( $remote_response ) ) {
			wp_send_json_error( array( 'message' => $remote_response->get_error_message() ) );
		}

		if ( ! is_array( $remote_response ) || empty( $remote_response['success'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Failed to load source wp-content tree.', 'admin-site-enhancements' ) ) );
		}

		unset( $remote_response['success'] );
		wp_send_json_success( $remote_response );
	}

	/**
	 * Build sync-aware wp-content children payload for local source listing.
	 *
	 * Rules:
	 * - themes/plugins are handled by dedicated scopes, so they are always excluded here.
	 * - uploads is selectable, but media-library year-based paths (uploads/YYYY/...) are excluded.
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
			return new WP_Error( 'wp_content_missing', __( 'wp-content directory not found.', 'admin-site-enhancements' ) );
		}
		$base_real = rtrim( wp_normalize_path( $base_real ), '/' );

		$abs = $base_real;
		if ( '' !== $rel_dir ) {
			$abs = $base_real . '/' . $rel_dir;
		}

		$abs_real = realpath( $abs );
		if ( false === $abs_real ) {
			return new WP_Error( 'directory_not_found', __( 'Directory not found.', 'admin-site-enhancements' ) );
		}
		$abs_real = rtrim( wp_normalize_path( $abs_real ), '/' );
		if ( 0 !== strpos( $abs_real, $base_real ) ) {
			return new WP_Error( 'invalid_directory', __( 'Invalid directory.', 'admin-site-enhancements' ) );
		}

		$file_handler       = new ASENHA_Site_Backup_File_Handler();
		$excluded_dirs      = array_map( 'strtolower', (array) $file_handler->get_excluded_directories() );
		$excluded_basenames = (array) $file_handler->get_excluded_files();
		$backup_prefix      = strtolower( (string) $this->helper->get_backup_dir_prefix() );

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
			return new WP_Error( 'scan_failed', $e->getMessage() );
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
	 * AJAX: Get source inventory for sync selectors
	 *
	 * Source is direction-based:
	 * - push: local site inventory
	 * - pull: remote site inventory
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_get_source_inventory() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$direction = isset( $_POST['direction'] ) ? sanitize_text_field( wp_unslash( $_POST['direction'] ) ) : 'pull';
		if ( ! in_array( $direction, array( 'pull', 'push' ), true ) ) {
			$direction = 'pull';
		}

		if ( 'push' === $direction ) {
			$posts_inventory = array();
			$posts_providers = array();
			if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
				$posts_coordinator = new ASENHA_Site_Backup_Sync_Posts();
				$posts_data        = $posts_coordinator->get_inventory();
				if ( ! is_wp_error( $posts_data ) && is_array( $posts_data ) && isset( $posts_data['items'] ) ) {
					$posts_inventory = $this->normalize_sync_posts_inventory( $posts_data['items'] );
					$posts_providers = isset( $posts_data['providers'] ) && is_array( $posts_data['providers'] ) ? $posts_data['providers'] : array();
				}
			}

			wp_send_json_success(
				array(
					'direction'        => 'push',
					'tables'           => $this->get_sync_local_db_inventory(),
					'themes'           => $this->get_sync_local_theme_inventory(),
					'plugins'          => $this->get_sync_local_plugin_inventory(),
					'posts'            => $posts_inventory,
					'posts_providers'  => $posts_providers,
				)
			);
		}

		$session = get_transient( 'asenha_sync_session_' . get_current_user_id() );
		if ( empty( $session ) || ! is_array( $session ) || empty( $session['rest_url'] ) || empty( $session['secret_key'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Not connected to a remote site. Please connect first.', 'admin-site-enhancements' ) ) );
		}

		$sync      = new ASENHA_Site_Backup_Sync();
		$rest_url  = esc_url_raw( (string) $session['rest_url'] );
		$secret_key = sanitize_text_field( (string) $session['secret_key'] );

		$remote_tables_response = $sync->remote_request(
			'db/tables',
			array( 'action' => 'list_tables' ),
			$rest_url,
			$secret_key
		);
		if ( is_wp_error( $remote_tables_response ) ) {
			wp_send_json_error( array( 'message' => $remote_tables_response->get_error_message() ) );
		}

		$remote_items_response = $sync->remote_request(
			'files/items',
			array(
				'scopes' => array( 'themes', 'plugins', 'posts', 'posts_providers' ),
			),
			$rest_url,
			$secret_key
		);
		if ( is_wp_error( $remote_items_response ) ) {
			wp_send_json_error( array( 'message' => $remote_items_response->get_error_message() ) );
		}

		$remote_site_info          = isset( $session['site_info'] ) && is_array( $session['site_info'] ) ? $session['site_info'] : array();
		$remote_db_prefix          = isset( $remote_site_info['table_prefix'] ) ? sanitize_text_field( (string) $remote_site_info['table_prefix'] ) : '';
		$remote_tables_data        = isset( $remote_tables_response['tables'] ) && is_array( $remote_tables_response['tables'] ) ? $remote_tables_response['tables'] : array();
		$remote_themes_data        = isset( $remote_items_response['themes'] ) && is_array( $remote_items_response['themes'] ) ? $remote_items_response['themes'] : array();
		$remote_plugins_data       = isset( $remote_items_response['plugins'] ) && is_array( $remote_items_response['plugins'] ) ? $remote_items_response['plugins'] : array();
		$remote_posts_data         = isset( $remote_items_response['posts'] ) && is_array( $remote_items_response['posts'] ) ? $remote_items_response['posts'] : array();
		$remote_posts_providers    = isset( $remote_items_response['posts_providers'] ) && is_array( $remote_items_response['posts_providers'] ) ? $remote_items_response['posts_providers'] : array();

		wp_send_json_success(
			array(
				'direction'        => 'pull',
				'tables'           => $this->normalize_sync_db_inventory( $remote_tables_data, $remote_db_prefix ),
				'themes'           => $this->normalize_sync_theme_inventory( $remote_themes_data ),
				'plugins'          => $this->normalize_sync_plugin_inventory( $remote_plugins_data ),
				'posts'            => $this->normalize_sync_posts_inventory( $remote_posts_data ),
				'posts_providers'  => $remote_posts_providers,
			)
		);
	}

	/**
	 * AJAX: Resolve a guided Posts dependency preview.
	 *
	 * Push previews are resolved locally. Pull previews are sent to the remote
	 * source through the existing signed REST transport.
	 */
	public function ajax_sync_resolve_posts_scope() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$direction           = isset( $_POST['direction'] ) ? sanitize_key( (string) wp_unslash( $_POST['direction'] ) ) : 'pull';
		$provider_id         = isset( $_POST['provider'] ) ? sanitize_key( (string) wp_unslash( $_POST['provider'] ) ) : 'ase_cct';
		$selected_post_types = isset( $_POST['selected_post_types'] ) ? (array) wp_unslash( $_POST['selected_post_types'] ) : array();
		$selected_post_types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $selected_post_types ) ) ) );

		if ( ! in_array( $direction, array( 'pull', 'push' ), true ) ) {
			$direction = 'pull';
		}

		if ( empty( $selected_post_types ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one post type from the active Posts provider.', 'admin-site-enhancements' ) ) );
		}

		if ( 'push' === $direction ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
				wp_send_json_error( array( 'message' => __( 'Guided Posts sync is not available on this site.', 'admin-site-enhancements' ) ) );
			}

			$coordinator = new ASENHA_Site_Backup_Sync_Posts();
			$scope       = $coordinator->resolve_scope( $selected_post_types, '', $provider_id, true );
			if ( is_wp_error( $scope ) ) {
				wp_send_json_error( array( 'message' => $scope->get_error_message() ) );
			}

			wp_send_json_success(
				array(
					'direction' => 'push',
					'scope'     => $coordinator->get_transport_summary( $scope ),
				)
			);
		}

		$session = get_transient( 'asenha_sync_session_' . get_current_user_id() );
		if ( empty( $session ) || ! is_array( $session ) || empty( $session['rest_url'] ) || empty( $session['secret_key'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Not connected to a remote site. Please connect first.', 'admin-site-enhancements' ) ) );
		}

		$sync       = new ASENHA_Site_Backup_Sync();
		$remote     = $sync->remote_request(
			'posts/resolve-scope',
			array(
				'provider'             => $provider_id,
				'selected_post_types'  => $selected_post_types,
				'include_details'     => false,
			),
			esc_url_raw( (string) $session['rest_url'] ),
			sanitize_text_field( (string) $session['secret_key'] )
		);

		if ( is_wp_error( $remote ) ) {
			wp_send_json_error( array( 'message' => $remote->get_error_message() ) );
		}

		$scope = isset( $remote['scope'] ) && is_array( $remote['scope'] ) ? $remote['scope'] : array();
		if ( empty( $scope ) ) {
			wp_send_json_error( array( 'message' => __( 'The source site returned an empty Posts dependency preview.', 'admin-site-enhancements' ) ) );
		}

		wp_send_json_success(
			array(
				'direction' => 'pull',
				'scope'     => $scope,
			)
		);
	}

	/**
	 * Normalize the guided Posts inventory exposed to the browser.
	 *
	 * Only provider-owned labels, slugs, and counts are returned. The complete
	 * dependency graph remains server-side until a sync is validated and starts.
	 *
	 * @param array $items Raw provider inventory.
	 * @return array
	 */
	private function normalize_sync_posts_inventory( $items ) {
		$list = array();

		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$slug = isset( $item['slug'] ) ? sanitize_key( (string) $item['slug'] ) : '';
			$provider = sanitize_key( (string) ( isset( $item['provider'] ) ? $item['provider'] : 'ase_cct' ) );
			if ( '' === $slug || '' === $provider ) {
				continue;
			}

			$list[] = array(
				'provider'   => $provider,
				'provider_label' => sanitize_text_field( (string) ( isset( $item['provider_label'] ) ? $item['provider_label'] : ( 'wordpress_core' === $provider ? 'WordPress Core' : ( 'acf' === $provider ? 'ACF' : ( 'meta_box' === $provider ? 'Meta Box' : 'ASE' ) ) ) ) ),
				'slug'       => $slug,
				'name'       => sanitize_text_field( (string) ( isset( $item['name'] ) ? $item['name'] : $slug ) ),
				'post_count' => absint( isset( $item['post_count'] ) ? $item['post_count'] : 0 ),
				'edition'    => sanitize_text_field( (string) ( isset( $item['edition'] ) ? $item['edition'] : '' ) ),
				'version'    => sanitize_text_field( (string) ( isset( $item['version'] ) ? $item['version'] : '' ) ),
			);
		}

		usort(
			$list,
			function( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		return $list;
	}

	/**
	 * Get normalized local database inventory for Sync selectors.
	 *
	 * @return array
	 */
	private function get_sync_local_db_inventory() {
		global $wpdb;

		$db_handler = new ASENHA_Site_Backup_DB_Handler();
		$tables     = $db_handler->get_tables();

		return $this->normalize_sync_db_inventory( $tables, isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' );
	}

	/**
	 * Get normalized local themes inventory for Sync selectors.
	 *
	 * @return array
	 */
	private function get_sync_local_theme_inventory() {
		$themes     = wp_get_themes();
		$stylesheet = get_stylesheet();
		$template   = get_template();
		$list       = array();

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

			$list[ $slug ] = array(
				'slug'   => $slug,
				'name'   => sanitize_text_field( $name ),
				'active' => ( $slug === $stylesheet || $slug === $template ),
			);
		}

		$list = array_values( $list );
		usort(
			$list,
			function( $a, $b ) {
				$an = isset( $a['name'] ) ? (string) $a['name'] : '';
				$bn = isset( $b['name'] ) ? (string) $b['name'] : '';
				return strcasecmp( $an, $bn );
			}
		);

		return $list;
	}

	/**
	 * Get normalized local plugins inventory for Sync selectors.
	 *
	 * @return array
	 */
	private function get_sync_local_plugin_inventory() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed_plugins = get_plugins();
		$active_plugins    = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		$network_active    = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$active_set        = array_fill_keys( array_merge( $active_plugins, array_map( 'strval', $network_active ) ), true );
		$list_by_slug      = array();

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
			if ( isset( $list_by_slug[ $slug ] ) ) {
				if ( $is_active ) {
					$list_by_slug[ $slug ]['active'] = true;
				}
				continue;
			}

			$list_by_slug[ $slug ] = array(
				'slug'   => $slug,
				'name'   => $name,
				'active' => $is_active,
			);
		}

		$list = array_values( $list_by_slug );
		usort(
			$list,
			function( $a, $b ) {
				$an = isset( $a['name'] ) ? (string) $a['name'] : '';
				$bn = isset( $b['name'] ) ? (string) $b['name'] : '';
				return strcasecmp( $an, $bn );
			}
		);

		return $list;
	}

	/**
	 * Normalize DB table inventory from local/remote payload.
	 *
	 * @param array  $tables    Raw tables payload.
	 * @param string $db_prefix Optional DB prefix used for short-name extraction.
	 * @return array
	 */
	private function normalize_sync_db_inventory( $tables, $db_prefix = '' ) {
		$list = array();

		foreach ( (array) $tables as $table ) {
			$full = '';
			$key  = '';

			if ( is_array( $table ) ) {
				if ( isset( $table['name'] ) ) {
					$full = sanitize_text_field( (string) $table['name'] );
				} elseif ( isset( $table['full'] ) ) {
					$full = sanitize_text_field( (string) $table['full'] );
				}

				if ( isset( $table['short_name'] ) ) {
					$key = sanitize_text_field( (string) $table['short_name'] );
				} elseif ( isset( $table['key'] ) ) {
					$key = sanitize_text_field( (string) $table['key'] );
				}
			} else {
				$full = sanitize_text_field( (string) $table );
			}

			if ( '' === $key ) {
				if ( '' !== $full && '' !== $db_prefix && 0 === strpos( $full, $db_prefix ) ) {
					$key = substr( $full, strlen( $db_prefix ) );
				} else {
					$key = $full;
				}
			}

			if ( '' === $full ) {
				$full = $key;
			}

			if ( '' === $key ) {
				continue;
			}

			$list[ $key ] = array(
				'key'  => $key,
				'full' => $full,
			);
		}

		$list = array_values( $list );
		usort(
			$list,
			function( $a, $b ) {
				$ak = isset( $a['key'] ) ? (string) $a['key'] : '';
				$bk = isset( $b['key'] ) ? (string) $b['key'] : '';
				return strcasecmp( $ak, $bk );
			}
		);

		return $list;
	}

	/**
	 * Normalize themes inventory from remote payload.
	 *
	 * @param array $themes Raw themes payload.
	 * @return array
	 */
	private function normalize_sync_theme_inventory( $themes ) {
		$list_by_slug = array();

		foreach ( (array) $themes as $theme ) {
			if ( ! is_array( $theme ) ) {
				continue;
			}

			$slug = isset( $theme['slug'] ) ? sanitize_text_field( (string) $theme['slug'] ) : '';
			if ( '' === $slug ) {
				continue;
			}

			$name = isset( $theme['name'] ) ? sanitize_text_field( (string) $theme['name'] ) : '';
			if ( '' === $name ) {
				$name = $slug;
			}

			$list_by_slug[ $slug ] = array(
				'slug'   => $slug,
				'name'   => $name,
				'active' => ! empty( $theme['active'] ),
			);
		}

		$list = array_values( $list_by_slug );
		usort(
			$list,
			function( $a, $b ) {
				$an = isset( $a['name'] ) ? (string) $a['name'] : '';
				$bn = isset( $b['name'] ) ? (string) $b['name'] : '';
				return strcasecmp( $an, $bn );
			}
		);

		return $list;
	}

	/**
	 * Normalize plugins inventory from remote payload.
	 *
	 * @param array $plugins Raw plugins payload.
	 * @return array
	 */
	private function normalize_sync_plugin_inventory( $plugins ) {
		$list_by_slug = array();

		foreach ( (array) $plugins as $plugin ) {
			if ( ! is_array( $plugin ) ) {
				continue;
			}

			$slug = isset( $plugin['slug'] ) ? sanitize_text_field( (string) $plugin['slug'] ) : '';
			if ( '' === $slug ) {
				continue;
			}

			$name = isset( $plugin['name'] ) ? sanitize_text_field( (string) $plugin['name'] ) : '';
			if ( '' === $name ) {
				$name = $slug;
			}

			$is_active = ! empty( $plugin['active'] );
			if ( isset( $list_by_slug[ $slug ] ) ) {
				if ( $is_active ) {
					$list_by_slug[ $slug ]['active'] = true;
				}
				continue;
			}

			$list_by_slug[ $slug ] = array(
				'slug'   => $slug,
				'name'   => $name,
				'active' => $is_active,
			);
		}

		$list = array_values( $list_by_slug );
		usort(
			$list,
			function( $a, $b ) {
				$an = isset( $a['name'] ) ? (string) $a['name'] : '';
				$bn = isset( $b['name'] ) ? (string) $b['name'] : '';
				return strcasecmp( $an, $bn );
			}
		);

		return $list;
	}

	/**
	 * Determine if a selected table key references the posts table.
	 *
	 * @param string $table_key Selected table key/full name.
	 * @return bool
	 */
	private function sync_table_matches_posts( $table_key ) {
		$table_key = sanitize_text_field( (string) $table_key );
		if ( '' === $table_key ) {
			return false;
		}

		if ( 'posts' === $table_key ) {
			return true;
		}

		return (bool) preg_match( '/_posts$/', $table_key );
	}

	/**
	 * Determine if posts table should be considered in-scope for sync.
	 *
	 * @param string $db_tables_mode DB tables mode: all|selected.
	 * @param array  $selected_tables Selected table keys.
	 * @return bool
	 */
	private function is_sync_posts_table_in_scope( $db_tables_mode, $selected_tables ) {
		if ( 'all' === $db_tables_mode ) {
			return true;
		}

		foreach ( (array) $selected_tables as $selected_table ) {
			if ( $this->sync_table_matches_posts( $selected_table ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine if a selected table key references the postmeta table.
	 *
	 * @param string $table_key Selected table key/full name.
	 * @return bool
	 */
	private function sync_table_matches_postmeta( $table_key ) {
		$table_key = sanitize_text_field( (string) $table_key );
		if ( '' === $table_key ) {
			return false;
		}

		if ( 'postmeta' === $table_key ) {
			return true;
		}

		return (bool) preg_match( '/_postmeta$/', $table_key );
	}

	/**
	 * Determine if postmeta table should be considered in-scope for sync.
	 *
	 * @param string $db_tables_mode DB tables mode: all|selected.
	 * @param array  $selected_tables Selected table keys.
	 * @return bool
	 */
	private function is_sync_postmeta_table_in_scope( $db_tables_mode, $selected_tables ) {
		if ( 'all' === $db_tables_mode ) {
			return true;
		}

		foreach ( (array) $selected_tables as $selected_table ) {
			if ( $this->sync_table_matches_postmeta( $selected_table ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * AJAX: Save sync permissions
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_save_permissions() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$allow_pull = isset( $_POST['allow_pull'] ) && '1' === $_POST['allow_pull'];
		$allow_push = isset( $_POST['allow_push'] ) && '1' === $_POST['allow_push'];

		$sync     = new ASENHA_Site_Backup_Sync();
		$settings = $sync->get_settings();
		$settings['allow_pull'] = $allow_pull;
		$settings['allow_push'] = $allow_push;
		$sync->save_settings( $settings );

		wp_send_json_success( array( 'message' => __( 'Permissions saved.', 'admin-site-enhancements' ) ) );
	}

	/**
	 * AJAX: Regenerate sync secret key
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_regenerate_key() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$sync = new ASENHA_Site_Backup_Sync();
		$sync->get_or_create_secret_key( true );
		$connection_info = $sync->get_connection_info();

		wp_send_json_success( array(
			'connection_info' => $connection_info,
			'message'         => __( 'Secret key regenerated. Previous connections will no longer work.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * AJAX: Start a sync operation
	 *
	 * Initiates the sync and spawns an async worker.
	 *
	 * @since 8.7.0
	 */
	/**
	 * Search authors on the destination site for guided Posts sync.
	 *
	 * Pull searches this site. Push asks the connected remote site.
	 *
	 * @return void
	 */
	public function ajax_sync_search_destination_users() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$session = get_transient( 'asenha_sync_session_' . get_current_user_id() );
		if ( empty( $session ) || ! is_array( $session ) ) {
			wp_send_json_error( array( 'message' => __( 'Not connected to a remote site. Please connect first.', 'admin-site-enhancements' ) ) );
		}

		$direction = isset( $_REQUEST['direction'] ) ? sanitize_key( wp_unslash( $_REQUEST['direction'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search    = isset( $_REQUEST['search'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $direction, array( 'pull', 'push' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a sync direction before searching for an author.', 'admin-site-enhancements' ) ) );
		}

		if ( 'push' === $direction ) {
			$sync   = new ASENHA_Site_Backup_Sync();
			$remote = $sync->remote_request(
				'users/search',
				array( 'search' => $search ),
				esc_url_raw( (string) $session['rest_url'] ),
				sanitize_text_field( (string) $session['secret_key'] ),
				array( 'timeout' => 30 )
			);
			if ( is_wp_error( $remote ) ) {
				wp_send_json_error( array( 'message' => $remote->get_error_message() ) );
			}
			$users = isset( $remote['users'] ) && is_array( $remote['users'] ) ? $remote['users'] : array();
			wp_send_json_success( array( 'users' => $users ) );
		}

		wp_send_json_success( array(
			'users' => ASENHA_Site_Backup_Sync_API::search_sync_destination_users( $search ),
		) );
	}

	/**
	 * Confirm the chosen destination author exists before a guided Posts sync starts.
	 *
	 * @param int    $author_id Destination user ID.
	 * @param string $direction pull or push.
	 * @param array  $session   Connected remote session.
	 * @return int|WP_Error The confirmed user ID, or an error.
	 */
	private function resolve_posts_destination_author( $author_id, $direction, $session ) {
		$author_id = absint( $author_id );
		if ( $author_id <= 0 ) {
			return new WP_Error( 'posts_destination_author_required', __( 'Select an author on the destination.', 'admin-site-enhancements' ) );
		}

		if ( 'push' === $direction ) {
			$sync   = new ASENHA_Site_Backup_Sync();
			$remote = $sync->remote_request(
				'users/search',
				array( 'user_id' => $author_id ),
				esc_url_raw( (string) $session['rest_url'] ),
				sanitize_text_field( (string) $session['secret_key'] ),
				array( 'timeout' => 30 )
			);
			if ( is_wp_error( $remote ) ) {
				return $remote;
			}
			$users = isset( $remote['users'] ) && is_array( $remote['users'] ) ? $remote['users'] : array();
			foreach ( $users as $user ) {
				if ( is_array( $user ) && absint( isset( $user['id'] ) ? $user['id'] : 0 ) === $author_id ) {
					return $author_id;
				}
			}
			return new WP_Error( 'posts_destination_author_missing', __( 'The selected destination author does not exist.', 'admin-site-enhancements' ) );
		}

		if ( ! get_userdata( $author_id ) ) {
			return new WP_Error( 'posts_destination_author_missing', __( 'The selected destination author does not exist.', 'admin-site-enhancements' ) );
		}

		return $author_id;
	}

	public function ajax_sync_start() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		// Get the sync session.
		$session = get_transient( 'asenha_sync_session_' . get_current_user_id() );
		if ( empty( $session ) || ! is_array( $session ) ) {
			wp_send_json_error( array( 'message' => __( 'Not connected to a remote site. Please connect first.', 'admin-site-enhancements' ) ) );
		}

		$direction = isset( $_POST['direction'] ) ? sanitize_text_field( wp_unslash( $_POST['direction'] ) ) : 'pull';
		if ( ! in_array( $direction, array( 'pull', 'push' ), true ) ) {
			$direction = 'pull';
		}

		if ( ! empty( $_POST['sync_posts'] ) ) {
			$this->ajax_sync_start_posts( $direction, $session );
			return;
		}

		$db_tables_mode = isset( $_POST['sync_db_tables_mode'] ) ? sanitize_key( wp_unslash( $_POST['sync_db_tables_mode'] ) ) : 'all';
		if ( ! in_array( $db_tables_mode, array( 'all', 'selected' ), true ) ) {
			$db_tables_mode = 'all';
		}

		$themes_filter_mode = isset( $_POST['sync_themes_filter'] ) ? sanitize_key( wp_unslash( $_POST['sync_themes_filter'] ) ) : 'all';
		if ( ! in_array( $themes_filter_mode, array( 'all', 'active', 'selected' ), true ) ) {
			$themes_filter_mode = 'all';
		}

		$plugins_filter_mode = isset( $_POST['sync_plugins_filter'] ) ? sanitize_key( wp_unslash( $_POST['sync_plugins_filter'] ) ) : 'all';
		if ( ! in_array( $plugins_filter_mode, array( 'all', 'active', 'selected', 'except' ), true ) ) {
			$plugins_filter_mode = 'all';
		}

		$other_wp_content_mode = isset( $_POST['sync_other_wp_content_mode'] ) ? sanitize_key( wp_unslash( $_POST['sync_other_wp_content_mode'] ) ) : 'all';
		if ( ! in_array( $other_wp_content_mode, array( 'all', 'manual' ), true ) ) {
			$other_wp_content_mode = 'all';
		}

		$selected_tables = isset( $_POST['selected_tables'] ) && is_array( $_POST['selected_tables'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['selected_tables'] ) ) : array();
		$selected_tables = array_values( array_unique( array_filter( $selected_tables ) ) );
		if ( 'selected' !== $db_tables_mode ) {
			$selected_tables = array();
		}

		$selected_themes = isset( $_POST['selected_themes'] ) && is_array( $_POST['selected_themes'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['selected_themes'] ) ) : array();
		$selected_themes = array_values( array_unique( array_filter( $selected_themes ) ) );
		if ( 'selected' !== $themes_filter_mode ) {
			$selected_themes = array();
		}

		$selected_plugins = isset( $_POST['selected_plugins'] ) && is_array( $_POST['selected_plugins'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['selected_plugins'] ) ) : array();
		$selected_plugins = array_values( array_unique( array_filter( $selected_plugins ) ) );
		if ( ! in_array( $plugins_filter_mode, array( 'selected', 'except' ), true ) ) {
			$selected_plugins = array();
		}

		$sync_database = ! empty( $_POST['sync_database'] );
		$sync_media    = ! empty( $_POST['sync_media'] );
		$sync_other_wp_content = ! empty( $_POST['sync_other_wp_content'] );
		$register_media_attachments = ! empty( $_POST['register_media_attachments'] );

		// Keep the shared worker's legacy scope keys neutral for the manual
		// Site components flow. Guided Posts uses its own start handler below.
		$post_type_filter_applicable = false;
		$post_types_filter_mode      = 'all';
		$selected_post_types         = array();
		$asenha_cpt_in_scope         = false;
		$asenha_cpt_defs_mode        = 'all';
		$selected_asenha_cpt_defs    = array();
		$taxonomies_in_scope         = false;
		$taxonomies_filter_mode      = 'all';
		$selected_taxonomies         = array();
		$asenha_ctax_in_scope        = false;
		$asenha_ctax_defs_mode       = 'all';
		$selected_asenha_ctax_defs   = array();
		$asenha_cfgroup_in_scope     = false;
		$asenha_cfgroup_defs_mode    = 'all';
		$selected_asenha_cfgroup_defs = array();

		$sync_media_mode = isset( $_POST['sync_media_mode'] ) ? sanitize_key( wp_unslash( $_POST['sync_media_mode'] ) ) : 'all';
		if ( ! in_array( $sync_media_mode, array( 'all', 'new' ), true ) ) {
			$sync_media_mode = 'all';
		}

		$posts_in_scope   = $this->is_sync_posts_table_in_scope( $db_tables_mode, $selected_tables );
		$postmeta_in_scope = $this->is_sync_postmeta_table_in_scope( $db_tables_mode, $selected_tables );
		$force_register_media_attachments = $sync_media && $sync_database && $posts_in_scope && $postmeta_in_scope;

		$selected_other_wp_content_paths = array();
		if ( $sync_other_wp_content && 'manual' === $other_wp_content_mode ) {
			$templates          = new ASENHA_Site_Backup_Templates();
			$file_handler       = new ASENHA_Site_Backup_File_Handler();
			$excluded_dirs      = array_values(
				array_filter(
					array_map( 'strtolower', (array) $file_handler->get_excluded_directories() ),
					function( $dir ) {
						return 'uploads' !== (string) $dir;
					}
				)
			);
			$excluded_basenames = (array) $file_handler->get_excluded_files();
			$backup_prefix      = strtolower( (string) $this->helper->get_backup_dir_prefix() );
			$raw_selected_paths = isset( $_POST['selected_other_wp_content_paths'] ) && is_array( $_POST['selected_other_wp_content_paths'] )
				? wp_unslash( $_POST['selected_other_wp_content_paths'] )
				: array();

			foreach ( $raw_selected_paths as $raw_path ) {
				if ( ! is_scalar( $raw_path ) ) {
					continue;
				}

				$raw_path     = sanitize_text_field( (string) $raw_path );
				$is_directory = ( '/' === substr( $raw_path, -1 ) );
				$normalized   = $templates->normalize_wp_content_rel_path( $raw_path );
				$normalized   = trim( (string) $normalized, '/' );
				if ( '' === $normalized ) {
					continue;
				}

				$normalized_lower = strtolower( $normalized );
				$parts            = explode( '/', $normalized_lower );
				$first_segment    = isset( $parts[0] ) ? (string) $parts[0] : '';
				$basename         = basename( $normalized );

				if ( in_array( $first_segment, array( 'themes', 'plugins', 'asenha-restore-progress', 'asenha-migration-progress' ), true ) ) {
					continue;
				}

				if ( 'cache' === $first_segment ) {
					continue;
				}

				if ( in_array( $first_segment, $excluded_dirs, true ) ) {
					continue;
				}

				if ( '' !== $backup_prefix && 0 === strpos( $first_segment, $backup_prefix ) ) {
					continue;
				}

				if ( function_exists( 'asenha_site_backup_should_exclude_wp_content_storage' ) && asenha_site_backup_should_exclude_wp_content_storage( $normalized ) ) {
					continue;
				}

				if ( in_array( $basename, $excluded_basenames, true ) ) {
					continue;
				}

				if ( $this->is_sync_wp_content_media_library_rel_path( $normalized ) ) {
					continue;
				}

				$selected_other_wp_content_paths[] = $is_directory ? ( $normalized . '/' ) : $normalized;
			}

			$selected_other_wp_content_paths = array_values( array_unique( array_filter( $selected_other_wp_content_paths ) ) );
		}

		if ( ! $sync_other_wp_content ) {
			$other_wp_content_mode = 'all';
		}

		if ( $force_register_media_attachments ) {
			$register_media_attachments = true;
		}

		$sync_id = wp_generate_password( 16, false );
		$sync    = new ASENHA_Site_Backup_Sync();

		// Preserve options can be intentionally empty (sync active state from source),
		// so track whether the field was explicitly submitted by the UI.
		$preserve_options_present = ! empty( $_POST['preserve_options_present'] );
		if ( $preserve_options_present ) {
			$preserve_options = isset( $_POST['preserve_options'] ) && is_array( $_POST['preserve_options'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['preserve_options'] ) )
				: array();
		} elseif ( isset( $_POST['preserve_options'] ) && is_array( $_POST['preserve_options'] ) ) {
			// Backward compatibility: honor posted preserve options from older clients
			// even when they don't send the explicit presence marker.
			$preserve_options = array_map( 'sanitize_text_field', wp_unslash( $_POST['preserve_options'] ) );
		} else {
			// Fallback for legacy clients that send neither marker nor preserve list.
			$preserve_options = array( ASENHA_SLUG_U, 'siteurl', 'home' );
		}

		$preserve_options = array_values( array_unique( $preserve_options ) );

		// ASE settings preservation maps to both main and extra option payloads.
		$ase_extra_option = ASENHA_SLUG_U . '_extra';
		if ( in_array( ASENHA_SLUG_U, $preserve_options, true ) || in_array( $ase_extra_option, $preserve_options, true ) ) {
			if ( ! in_array( ASENHA_SLUG_U, $preserve_options, true ) ) {
				$preserve_options[] = ASENHA_SLUG_U;
			}
			if ( ! in_array( $ase_extra_option, $preserve_options, true ) ) {
				$preserve_options[] = $ase_extra_option;
			}
		}

		// Theme preservation must keep both stylesheet + template in sync.
		if ( in_array( 'stylesheet', $preserve_options, true ) || in_array( 'template', $preserve_options, true ) ) {
			if ( ! in_array( 'stylesheet', $preserve_options, true ) ) {
				$preserve_options[] = 'stylesheet';
			}
			if ( ! in_array( 'template', $preserve_options, true ) ) {
				$preserve_options[] = 'template';
			}
			// Legacy option used by older WordPress versions/themes.
			if ( ! in_array( 'current_theme', $preserve_options, true ) ) {
				$preserve_options[] = 'current_theme';
			}
		}

		$preserve_options = array_values( array_unique( $preserve_options ) );

		// Build options from POST data.
		$options = array(
			'sync_database'     => $sync_database,
			'sync_media'        => $sync_media,
			'sync_other_wp_content' => $sync_other_wp_content,
			'register_media_attachments' => $register_media_attachments,
			'sync_themes'       => ! empty( $_POST['sync_themes'] ),
			'sync_plugins'      => ! empty( $_POST['sync_plugins'] ),
			'selected_tables'   => $selected_tables,
			'preserve_options'  => $preserve_options,
			'custom_pairs'      => array(),
			'delete_orphaned'   => ! empty( $_POST['delete_orphaned'] ),
			'file_filters'      => array(
				'media'   => array(
					'mode'  => $sync_media_mode,
					'paths' => array(),
				),
				'themes'  => array(
					'mode'     => $themes_filter_mode,
					'selected' => $selected_themes,
				),
				'plugins' => array(
					'mode'     => $plugins_filter_mode,
					'selected' => $selected_plugins,
				),
				'other_wp_content' => array(
					'mode'     => $other_wp_content_mode,
					'selected' => $selected_other_wp_content_paths,
				),
			),
			'post_types_filter' => array(
				'enabled'  => $post_type_filter_applicable,
				'mode'     => $post_types_filter_mode,
				'selected' => $selected_post_types,
			),
			'asenha_cpt_definitions_filter' => array(
				'enabled'  => $asenha_cpt_in_scope,
				'mode'     => $asenha_cpt_defs_mode,
				'selected' => $selected_asenha_cpt_defs,
			),
			'taxonomies_filter' => array(
				'enabled'  => (bool) $taxonomies_in_scope,
				'mode'     => $taxonomies_filter_mode,
				'selected' => $selected_taxonomies,
			),
			'asenha_ctax_definitions_filter' => array(
				'enabled'  => $asenha_ctax_in_scope,
				'mode'     => $asenha_ctax_defs_mode,
				'selected' => $selected_asenha_ctax_defs,
			),
			'asenha_cfgroup_definitions_filter' => array(
				'enabled'  => $asenha_cfgroup_in_scope,
				'mode'     => $asenha_cfgroup_defs_mode,
				'selected' => $selected_asenha_cfgroup_defs,
			),
		);

		if ( ! empty( $options['sync_database'] ) && 'selected' === $db_tables_mode && empty( $selected_tables ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select at least one table.', 'admin-site-enhancements' ) ) );
		}

		if ( ! empty( $options['sync_themes'] ) && 'selected' === $themes_filter_mode && empty( $selected_themes ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select at least one theme.', 'admin-site-enhancements' ) ) );
		}

		if ( ! empty( $options['sync_plugins'] ) && 'selected' === $plugins_filter_mode && empty( $selected_plugins ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select at least one plugin.', 'admin-site-enhancements' ) ) );
		}

		if ( ! empty( $options['sync_other_wp_content'] ) && 'manual' === $other_wp_content_mode && empty( $selected_other_wp_content_paths ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select at least one wp-content item.', 'admin-site-enhancements' ) ) );
		}

		// Parse custom replace pairs.
		if ( ! empty( $_POST['custom_pairs'] ) && is_array( $_POST['custom_pairs'] ) ) {
			foreach ( $_POST['custom_pairs'] as $pair ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( is_array( $pair ) && ! empty( $pair['search'] ) && ! empty( $pair['replace'] ) ) {
					$options['custom_pairs'][] = array(
						'search'  => sanitize_text_field( wp_unslash( $pair['search'] ) ),
						'replace' => sanitize_text_field( wp_unslash( $pair['replace'] ) ),
					);
				}
			}
		}

		// Parse exclusion patterns.
		if ( ! empty( $_POST['exclusion_patterns'] ) ) {
			$patterns = sanitize_textarea_field( wp_unslash( $_POST['exclusion_patterns'] ) );
			$exclusions = array_values( array_filter( array_map( 'trim', explode( "\n", $patterns ) ) ) );
			$options['file_filters']['exclusions'] = $exclusions;
			foreach ( array( 'media', 'themes', 'plugins', 'other_wp_content' ) as $scope ) {
				if ( ! isset( $options['file_filters'][ $scope ] ) || ! is_array( $options['file_filters'][ $scope ] ) ) {
					$options['file_filters'][ $scope ] = array();
				}
				$options['file_filters'][ $scope ]['exclusions'] = $exclusions;
			}
		}

		// Save initial sync state.
		$sync->save_sync_state( $sync_id, array(
			'status'    => 'initializing',
			'phase'     => 'init',
			'progress'  => 0,
			'direction' => $direction,
			'message'   => __( 'Initializing sync...', 'admin-site-enhancements' ),
		) );
		$sync->write_public_progress( $sync_id, array(
			'status'    => 'initializing',
			'phase'     => 'init',
			'progress'  => 0,
			'direction' => $direction,
			'message'   => __( 'Initializing sync...', 'admin-site-enhancements' ),
		) );

		// Store sync params in transient for the async worker.
		$sync_params = array(
			'sync_id'     => $sync_id,
			'direction'   => $direction,
			'remote_info' => $session,
			'options'     => $options,
		);
		// Lifetime is intentionally generous (12h): the resumable worker can
		// span many short-lived FPM processes and the watchdog may respawn it
		// long after the original request completes. Cleanup happens in
		// `cleanup_on_terminal()` on terminal status, not by transient expiry.
		set_transient( 'asenha_sync_params_' . $sync_id, $sync_params, 12 * HOUR_IN_SECONDS );

		// Ensure the watchdog cron is scheduled. It's harmless to schedule
		// per-start because `wp_schedule_event` is a no-op when the hook is
		// already queued.
		$sync->ensure_watchdog_scheduled();

		// Spawn async worker.
		$worker_url = admin_url( 'admin-ajax.php' );
		wp_remote_post( $worker_url, array(
			'timeout'   => 1,
			'blocking'  => false,
			'sslverify' => false,
			'body'      => array(
				'action'  => 'asenha_sync_process_async',
				'sync_id' => $sync_id,
			),
		) );

		wp_send_json_success( array(
			'sync_id' => $sync_id,
			'message' => __( 'Sync started.', 'admin-site-enhancements' ),
		) );
	}

	/**
	 * Start the guided Posts sync mode.
	 *
	 * This branch deliberately runs before the generic component parser. It
	 * converts the selected provider types into the same internal options used
	 * by the existing database/media worker while ignoring all hidden manual
	 * component values.
	 *
	 * @param string $direction Sync direction.
	 * @param array  $session   Authenticated sync session.
	 * @return void
	 */
	private function ajax_sync_start_posts( $direction, $session ) {
		$provider_id = isset( $_POST['posts_provider'] ) ? sanitize_key( (string) wp_unslash( $_POST['posts_provider'] ) ) : 'ase_cct';
		$posts_destination_mode = isset( $_POST['posts_destination_mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['posts_destination_mode'] ) ) : 'replace';
		if ( 'keep' !== $posts_destination_mode ) {
			$posts_destination_mode = 'replace';
		}
		$posts_destination_author_id = isset( $_POST['posts_destination_author_id'] ) ? absint( wp_unslash( $_POST['posts_destination_author_id'] ) ) : 0;
		$author_check                = $this->resolve_posts_destination_author( $posts_destination_author_id, $direction, $session );
		if ( is_wp_error( $author_check ) ) {
			wp_send_json_error( array( 'message' => $author_check->get_error_message() ) );
		}
		$posts_destination_author_id = absint( $author_check );
		$raw_types   = isset( $_POST['selected_posts'] ) && is_array( $_POST['selected_posts'] ) ? wp_unslash( $_POST['selected_posts'] ) : array();
		$selected    = array();
		foreach ( $raw_types as $raw_type ) {
			if ( ! is_scalar( $raw_type ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $raw_type );
			if ( '' !== $slug ) {
				$selected[] = $slug;
			}
		}
		$selected = array_values( array_unique( $selected ) );

		if ( empty( $provider_id ) || empty( $selected ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one post type from the active Posts provider.', 'admin-site-enhancements' ) ) );
		}

		$sync_id = wp_generate_password( 16, false );
		$scope   = array();

		if ( 'push' === $direction ) {
			if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ) {
				wp_send_json_error( array( 'message' => __( 'Guided Posts sync is not available on this site.', 'admin-site-enhancements' ) ) );
			}

			$coordinator = new ASENHA_Site_Backup_Sync_Posts();
			$scope       = $coordinator->resolve_scope( $selected, $sync_id, $provider_id, true );
			if ( is_wp_error( $scope ) ) {
				wp_send_json_error( array( 'message' => $scope->get_error_message() ) );
			}
		} else {
			$sync      = new ASENHA_Site_Backup_Sync();
			$remote    = $sync->remote_request(
				'posts/resolve-scope',
				array(
					'provider'            => $provider_id,
					'selected_post_types' => $selected,
					'sync_id'             => $sync_id,
					'include_details'     => true,
				),
				esc_url_raw( (string) $session['rest_url'] ),
				sanitize_text_field( (string) $session['secret_key'] ),
				array( 'timeout' => 120 )
			);
			if ( is_wp_error( $remote ) ) {
				wp_send_json_error( array( 'message' => $remote->get_error_message() ) );
			}
			$scope = isset( $remote['scope'] ) && is_array( $remote['scope'] ) ? $remote['scope'] : array();
			if ( empty( $scope ) ) {
				wp_send_json_error( array( 'message' => __( 'The source site returned an empty Posts dependency graph.', 'admin-site-enhancements' ) ) );
			}
		}

		$scope = $this->normalize_guided_posts_scope( $scope, $selected, $provider_id );
		if ( is_wp_error( $scope ) ) {
			wp_send_json_error( array( 'message' => $scope->get_error_message() ) );
		}

		$coordinator  = class_exists( 'ASENHA_Site_Backup_Sync_Posts' ) ? new ASENHA_Site_Backup_Sync_Posts() : null;
		if ( $coordinator ) {
			$destination_capabilities = 'push' === $direction
				? ( isset( $session['site_info']['posts_providers'] ) && is_array( $session['site_info']['posts_providers'] ) ? $session['site_info']['posts_providers'] : array( $provider_id => array( 'installed' => false ) ) )
				: array( $provider_id => $coordinator->get_provider_capabilities( $provider_id ) );
			if ( 'wordpress_core' === $provider_id ) {
				$destination_capabilities['custom_content_types'] = 'push' === $direction
					? ! empty( $session['site_info']['custom_content_types'] )
					: ( function_exists( 'get_option' ) && is_array( get_option( ASENHA_SLUG_U, array() ) ) && ! empty( get_option( ASENHA_SLUG_U, array() )['custom_content_types'] ) );
			}
			$capability_check = $coordinator->validate_destination_capabilities( $provider_id, $scope, $destination_capabilities );
			if ( is_wp_error( $capability_check ) ) {
				wp_send_json_error( array( 'message' => $capability_check->get_error_message() ) );
			}
		}
		$scope_summary = $coordinator ? $coordinator->get_transport_summary( $scope ) : $scope;
		$scope_key     = 'asenha_sync_posts_scope_' . $sync_id;
		set_transient( $scope_key, $scope, 12 * HOUR_IN_SECONDS );

		$definitions = isset( $scope['definitions'] ) && is_array( $scope['definitions'] ) ? $scope['definitions'] : array();
		$taxonomies  = isset( $scope['taxonomies'] ) ? array_values( (array) $scope['taxonomies'] ) : array();
		$cpt_defs    = isset( $definitions['cpt'] ) ? array_values( (array) $definitions['cpt'] ) : array();
		$ctax_defs   = isset( $definitions['ctax'] ) ? array_values( (array) $definitions['ctax'] ) : array();
		$cfgroup_defs = isset( $definitions['cfgroup'] ) ? array_values( (array) $definitions['cfgroup'] ) : array();
		$selected_tables = isset( $scope['selected_tables'] ) ? array_values( (array) $scope['selected_tables'] ) : array( 'posts', 'postmeta' );
		$database_types  = isset( $scope['database_post_types'] ) ? array_values( (array) $scope['database_post_types'] ) : array();

		$options = array(
			'posts_mode'       => true,
			'posts_provider'   => $provider_id,
			'posts_destination_mode' => $posts_destination_mode,
			'posts_destination_author_id' => $posts_destination_author_id,
			'posts_scope_key'  => $scope_key,
			'posts_scope'      => $scope_summary,
			'posts_provider_scope' => isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] ) ? $scope['provider_scope'] : array(),
			'content_post_types' => $selected,
			'sync_database'    => true,
			'sync_media'       => true,
			'sync_other_wp_content' => false,
			'register_media_attachments' => true,
			'sync_themes'      => false,
			'sync_plugins'     => false,
			'selected_tables'  => $selected_tables,
			'preserve_options' => array( ASENHA_SLUG_U, ASENHA_SLUG_U . '_extra', 'siteurl', 'home', 'active_plugins', 'stylesheet', 'template', 'current_theme' ),
			'custom_pairs'     => array(),
			'delete_orphaned'  => false,
			'file_filters'     => array(
				'media' => array(
					'mode'  => 'used_by_posts',
					'paths' => array(),
				),
				'themes' => array( 'mode' => 'all', 'selected' => array() ),
				'plugins' => array( 'mode' => 'all', 'selected' => array() ),
				'other_wp_content' => array( 'mode' => 'all', 'selected' => array() ),
			),
			'post_types_filter' => array(
				'enabled'  => true,
				'mode'     => 'selected',
				'selected' => $database_types,
			),
			'asenha_cpt_definitions_filter' => array(
				'enabled'  => ! empty( $cpt_defs ),
				'mode'     => 'selected',
				'selected' => $cpt_defs,
			),
			'taxonomies_filter' => array(
				'enabled'  => ! empty( $taxonomies ),
				'mode'     => 'selected',
				'selected' => $taxonomies,
			),
			'scoped_terms_active' => ! empty( $taxonomies ),
			'asenha_ctax_definitions_filter' => array(
				'enabled'  => ! empty( $ctax_defs ),
				'mode'     => 'selected',
				'selected' => $ctax_defs,
			),
			'asenha_cfgroup_definitions_filter' => array(
				'enabled'  => ! empty( $cfgroup_defs ),
				'mode'     => 'selected',
				'selected' => $cfgroup_defs,
			),
		);

		$sync = new ASENHA_Site_Backup_Sync();
		$sync->save_sync_state(
			$sync_id,
			array(
				'status'    => 'initializing',
				'phase'     => 'init',
				'progress'  => 0,
				'direction' => $direction,
				'message'   => __( 'Preparing guided Posts sync...', 'admin-site-enhancements' ),
			)
		);
		$sync->write_public_progress(
			$sync_id,
			array(
				'status'    => 'initializing',
				'phase'     => 'init',
				'progress'  => 0,
				'direction' => $direction,
				'message'   => __( 'Preparing guided Posts sync...', 'admin-site-enhancements' ),
			)
		);
		set_transient(
			'asenha_sync_params_' . $sync_id,
			array(
				'sync_id'     => $sync_id,
				'direction'   => $direction,
				'remote_info' => $session,
				'options'     => $options,
			),
			12 * HOUR_IN_SECONDS
		);
		$sync->ensure_watchdog_scheduled();

		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 1,
				'blocking'  => false,
				'sslverify' => false,
				'body'      => array(
					'action'  => 'asenha_sync_process_async',
					'sync_id' => $sync_id,
				),
			)
		);

		wp_send_json_success(
			array(
				'sync_id' => $sync_id,
				'message' => __( 'Guided Posts sync started.', 'admin-site-enhancements' ),
			)
		);
	}

	/**
	 * Normalize provider output before turning it into worker options.
	 *
	 * @param array  $scope      Provider graph or signed remote summary.
	 * @param array  $selected   Selected content post types.
	 * @param string $provider_id Provider ID.
	 * @return array|WP_Error
	 */
	private function normalize_guided_posts_scope( $scope, $selected, $provider_id = 'ase_cct' ) {
		$scope    = is_array( $scope ) ? $scope : array();
		$selected = $this->normalize_guided_posts_slug_list( $selected );
		$provider_id = sanitize_key( (string) $provider_id );
		if ( empty( $selected ) ) {
			return new WP_Error( 'posts_scope_empty', __( 'Select at least one post type from the active Posts provider.', 'admin-site-enhancements' ) );
		}

		$scope_provider = isset( $scope['provider'] ) ? sanitize_key( (string) $scope['provider'] ) : '';
		if ( '' !== $scope_provider && $scope_provider !== $provider_id ) {
			return new WP_Error( 'posts_scope_provider_mismatch', __( 'The source returned a Posts scope for a different provider.', 'admin-site-enhancements' ) );
		}

		$raw_definitions = isset( $scope['definitions'] ) && is_array( $scope['definitions'] ) ? $scope['definitions'] : array();
		if ( 'wordpress_core' === $provider_id ) {
			return $this->normalize_guided_posts_wordpress_core_scope( $scope, $selected );
		} elseif ( 'acf' === $provider_id ) {
			$definitions = array(
				'acf_post_types'   => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_post_types'] ) ? $raw_definitions['acf_post_types'] : array() ),
				'acf_taxonomies'   => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_taxonomies'] ) ? $raw_definitions['acf_taxonomies'] : array() ),
				'acf_field_groups' => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_field_groups'] ) ? $raw_definitions['acf_field_groups'] : array() ),
				'acf_fields'       => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_fields'] ) ? $raw_definitions['acf_fields'] : array() ),
			);
			if ( empty( $definitions['acf_post_types'] ) && empty( $definitions['acf_field_groups'] ) && empty( $definitions['acf_fields'] ) ) {
				return new WP_Error( 'posts_scope_invalid', __( 'The source did not return a valid ACF post-type definition for the selected post types.', 'admin-site-enhancements' ) );
			}
		} elseif ( 'meta_box' === $provider_id ) {
			$definitions = array(
				'meta_box'            => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['meta_box'] ) ? $raw_definitions['meta_box'] : array() ),
				'meta_box_post_types' => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['meta_box_post_types'] ) ? $raw_definitions['meta_box_post_types'] : array() ),
				'meta_box_taxonomies' => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['meta_box_taxonomies'] ) ? $raw_definitions['meta_box_taxonomies'] : array() ),
			);
		} else {
			$raw_cpt_defs        = isset( $raw_definitions['cpt'] ) && is_array( $raw_definitions['cpt'] ) ? $raw_definitions['cpt'] : array();
			$normalized_cpt_defs = $this->normalize_guided_posts_slug_list( $raw_cpt_defs );
			if ( empty( $normalized_cpt_defs ) || ! empty( array_diff( $selected, $normalized_cpt_defs ) ) ) {
				return new WP_Error( 'posts_scope_invalid', __( 'The source did not return valid ASE Custom Content Type definitions for the selected post types.', 'admin-site-enhancements' ) );
			}
			$definitions = array(
				'cpt'     => $normalized_cpt_defs,
				'ctax'    => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['ctax'] ) ? $raw_definitions['ctax'] : array() ),
				'cfgroup' => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['cfgroup'] ) ? $raw_definitions['cfgroup'] : array() ),
			);
		}
		$taxonomies = $this->normalize_guided_posts_slug_list( isset( $scope['taxonomies'] ) ? $scope['taxonomies'] : array() );
		$database_types = array_values( array_unique( array_merge( $selected, array( 'revision', 'attachment' ) ) ) );
		if ( 'acf' === $provider_id ) {
			$allowed_acf_types   = array( 'acf-post-type', 'acf-taxonomy', 'acf-field-group', 'acf-field' );
			$source_database_types = $this->normalize_guided_posts_slug_list( isset( $scope['database_post_types'] ) ? $scope['database_post_types'] : array() );
			$database_types       = array_merge( $database_types, array_intersect( $allowed_acf_types, $source_database_types ) );
		} elseif ( 'meta_box' === $provider_id ) {
			$source_database_types = $this->normalize_guided_posts_slug_list( isset( $scope['database_post_types'] ) ? $scope['database_post_types'] : array() );
			$meta_box_definition_types = array(
				'meta-box'     => 'meta_box',
				'mb-post-type' => 'meta_box_post_types',
				'mb-taxonomy'  => 'meta_box_taxonomies',
			);
			foreach ( $meta_box_definition_types as $definition_post_type => $definition_key ) {
				if ( ! empty( $definitions[ $definition_key ] ) && ( empty( $source_database_types ) || in_array( $definition_post_type, $source_database_types, true ) ) ) {
					$database_types[] = $definition_post_type;
				}
			}
		} else {
			if ( ! empty( $definitions['cpt'] ) ) {
				$database_types[] = 'asenha_cpt';
			}
			if ( ! empty( $definitions['ctax'] ) ) {
				$database_types[] = 'asenha_ctax';
			}
			if ( ! empty( $definitions['cfgroup'] ) ) {
				$database_types[] = 'asenha_cfgroup';
			}
		}
		$database_types = array_values( array_unique( $database_types ) );

		$term_scope = isset( $scope['term_scope'] ) && is_array( $scope['term_scope'] ) ? $scope['term_scope'] : array();
		$term_scope = array(
			'term_taxonomy_ids' => $this->normalize_guided_posts_id_list( isset( $term_scope['term_taxonomy_ids'] ) ? $term_scope['term_taxonomy_ids'] : array() ),
			'term_ids'          => $this->normalize_guided_posts_id_list( isset( $term_scope['term_ids'] ) ? $term_scope['term_ids'] : array() ),
		);
		$media_scope = isset( $scope['media_scope'] ) && is_array( $scope['media_scope'] ) ? $scope['media_scope'] : array();
		$relative_paths = array();
		foreach ( (array) ( isset( $media_scope['relative_paths'] ) ? $media_scope['relative_paths'] : array() ) as $relative_path ) {
			if ( ! is_scalar( $relative_path ) ) {
				continue;
			}
			$relative_path = ltrim( str_replace( '\\', '/', sanitize_text_field( (string) $relative_path ) ), '/' );
			if ( '' === $relative_path || false !== strpos( $relative_path, '../' ) || '..' === $relative_path ) {
				continue;
			}
			$relative_paths[] = $relative_path;
		}
		$media_scope = array(
			'attachment_ids' => $this->normalize_guided_posts_id_list( isset( $media_scope['attachment_ids'] ) ? $media_scope['attachment_ids'] : array() ),
			'relative_paths' => array_values( array_unique( $relative_paths ) ),
		);

		$allowed_tables = array( 'posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' );
		if ( 'ase_cct' === $provider_id ) {
			$allowed_tables = array_merge( $allowed_tables, array( 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' ) );
		}
		$selected_tables = isset( $scope['selected_tables'] ) ? array_values( array_intersect( $allowed_tables, $this->normalize_guided_posts_slug_list( $scope['selected_tables'] ) ) ) : array();
		if ( empty( $selected_tables ) ) {
			$selected_tables = array( 'posts', 'postmeta' );
			if ( ! empty( $taxonomies ) ) {
				$selected_tables = array_merge( $selected_tables, array( 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' ) );
			}
			if ( 'ase_cct' === $provider_id && ! empty( $definitions['cfgroup'] ) ) {
				$selected_tables = array_merge( $selected_tables, array( 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' ) );
			}
		}

		$warnings = isset( $scope['warnings'] ) && is_array( $scope['warnings'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', $scope['warnings'] ) ) ) : array();
		if ( 'acf' === $provider_id ) {
			$provider_scope = $this->normalize_guided_posts_provider_scope( isset( $scope['provider_scope'] ) ? $scope['provider_scope'] : array(), $definitions, $taxonomies );
		} elseif ( 'meta_box' === $provider_id ) {
			$provider_scope = $this->normalize_guided_posts_meta_box_scope( isset( $scope['provider_scope'] ) ? $scope['provider_scope'] : array(), $definitions, $taxonomies );
		} else {
			$provider_scope = array();
		}
		return array(
			'version'             => 1,
			'provider'            => $provider_id,
			'selected_post_types' => $selected,
			'content_post_types'  => $selected,
			'database_post_types' => $database_types,
			'selected_tables'     => array_values( array_unique( $selected_tables ) ),
			'taxonomies'          => $taxonomies,
			'definitions'         => $definitions,
			'term_scope'          => $term_scope,
			'media_scope'         => $media_scope,
			'provider_scope'      => $provider_scope,
			'capabilities'        => isset( $scope['capabilities'] ) && is_array( $scope['capabilities'] ) ? $scope['capabilities'] : array(),
			'counts'               => isset( $scope['counts'] ) && is_array( $scope['counts'] ) ? $scope['counts'] : array(),
			'warnings'             => $warnings,
		);
	}

	/**
	 * Normalize a composed WordPress Core Posts scope.
	 *
	 * The composite provider is the only provider allowed to carry nested
	 * contributor scopes. Each contributor is normalized with its existing
	 * provider rules and its definition keys are intersected with the
	 * top-level graph before the worker receives the scope.
	 *
	 * @param array $scope    Raw composite scope.
	 * @param array $selected Selected native post types.
	 * @return array|WP_Error
	 */
	private function normalize_guided_posts_wordpress_core_scope( $scope, $selected ) {
		$scope    = is_array( $scope ) ? $scope : array();
		$selected = $this->normalize_guided_posts_slug_list( $selected );
		if ( empty( $selected ) || ! empty( array_diff( $selected, array( 'post', 'page' ) ) ) ) {
			return new WP_Error(
				'posts_scope_invalid',
				__( 'WordPress Core Posts scopes may contain only the built-in Post and Page post types.', 'admin-site-enhancements' )
			);
		}

		$raw_definitions = isset( $scope['definitions'] ) && is_array( $scope['definitions'] ) ? $scope['definitions'] : array();
		$definition_keys  = array(
			'cpt'                 => array(),
			'ctax'                => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['ctax'] ) ? $raw_definitions['ctax'] : array() ),
			'cfgroup'             => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['cfgroup'] ) ? $raw_definitions['cfgroup'] : array() ),
			'acf_post_types'      => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_post_types'] ) ? $raw_definitions['acf_post_types'] : array() ),
			'acf_taxonomies'      => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_taxonomies'] ) ? $raw_definitions['acf_taxonomies'] : array() ),
			'acf_field_groups'    => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_field_groups'] ) ? $raw_definitions['acf_field_groups'] : array() ),
			'acf_fields'          => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['acf_fields'] ) ? $raw_definitions['acf_fields'] : array() ),
			'meta_box'            => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['meta_box'] ) ? $raw_definitions['meta_box'] : array() ),
			'meta_box_post_types' => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['meta_box_post_types'] ) ? $raw_definitions['meta_box_post_types'] : array() ),
			'meta_box_taxonomies' => $this->normalize_guided_posts_slug_list( isset( $raw_definitions['meta_box_taxonomies'] ) ? $raw_definitions['meta_box_taxonomies'] : array() ),
		);

		$taxonomies = $this->normalize_guided_posts_slug_list( isset( $scope['taxonomies'] ) ? $scope['taxonomies'] : array() );
		$raw_provider_scope = isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] ) ? $scope['provider_scope'] : array();
		if ( array_key_exists( 'contributors', $raw_provider_scope ) && ! is_array( $raw_provider_scope['contributors'] ) ) {
			return new WP_Error(
				'posts_scope_invalid_contributor',
				__( 'The WordPress Core scope contains an invalid attached-field contribution list.', 'admin-site-enhancements' )
			);
		}
		$raw_contributors    = isset( $raw_provider_scope['contributors'] ) && is_array( $raw_provider_scope['contributors'] ) ? $raw_provider_scope['contributors'] : array();
		$contributors        = array();
		$definition_post_types = array();

		foreach ( $raw_contributors as $contributor_id => $contributor_scope ) {
			$contributor_id = sanitize_key( $contributor_id );
			if ( ! in_array( $contributor_id, array( 'acf', 'meta_box' ), true ) ) {
				return new WP_Error(
					'posts_scope_invalid_contributor',
					__( 'The WordPress Core scope contains an unsupported attached-field provider.', 'admin-site-enhancements' )
				);
			}
			if ( ! is_array( $contributor_scope ) ) {
				return new WP_Error(
					'posts_scope_invalid_contributor',
					__( 'The WordPress Core scope contains an invalid attached-field contribution.', 'admin-site-enhancements' )
				);
			}

			$contributor_post_types = isset( $contributor_scope['content_post_types'] )
				? $this->normalize_guided_posts_slug_list( $contributor_scope['content_post_types'] )
				: $selected;
			if ( empty( $contributor_post_types ) ) {
				$contributor_post_types = $selected;
			}
			$contributor_post_types = array_values( array_intersect( $contributor_post_types, $selected ) );
			if ( empty( $contributor_post_types ) ) {
				continue;
			}

			if ( 'acf' === $contributor_id ) {
				$definition_type_map = array(
					'acf-post-type'   => 'acf_post_types',
					'acf-taxonomy'    => 'acf_taxonomies',
					'acf-field-group' => 'acf_field_groups',
					'acf-field'       => 'acf_fields',
				);
				$contributor_definitions = array();
				foreach ( $definition_type_map as $definition_post_type => $definition_key ) {
					$selected_definition_keys = isset( $definition_keys[ $definition_key ] ) ? $definition_keys[ $definition_key ] : array();
					if ( isset( $contributor_scope['definition_post_types'][ $definition_post_type ] ) ) {
						$selected_definition_keys = array_values(
							array_intersect(
								$selected_definition_keys,
								$this->normalize_guided_posts_slug_list( $contributor_scope['definition_post_types'][ $definition_post_type ] )
							)
						);
					}
					$contributor_definitions[ $definition_key ] = $selected_definition_keys;
				}
				$normalized_contributor = $this->normalize_guided_posts_provider_scope(
					$contributor_scope,
					$contributor_definitions,
					$taxonomies
				);
			} else {
				$definition_type_map = array(
					'meta-box'     => 'meta_box',
					'mb-post-type' => 'meta_box_post_types',
					'mb-taxonomy'  => 'meta_box_taxonomies',
				);
				$contributor_definitions = array();
				foreach ( $definition_type_map as $definition_post_type => $definition_key ) {
					$selected_definition_keys = isset( $definition_keys[ $definition_key ] ) ? $definition_keys[ $definition_key ] : array();
					if ( isset( $contributor_scope['definition_post_types'][ $definition_post_type ] ) ) {
						$selected_definition_keys = array_values(
							array_intersect(
								$selected_definition_keys,
								$this->normalize_guided_posts_slug_list( $contributor_scope['definition_post_types'][ $definition_post_type ] )
							)
						);
					}
					$contributor_definitions[ $definition_key ] = $selected_definition_keys;
				}
				$normalized_contributor = $this->normalize_guided_posts_meta_box_scope(
					$contributor_scope,
					$contributor_definitions,
					$taxonomies
				);
			}

			$normalized_definition_post_types = array();
			foreach ( $definition_type_map as $definition_post_type => $definition_key ) {
				$normalized_keys = isset( $normalized_contributor['definition_post_types'][ $definition_post_type ] )
					? $this->normalize_guided_posts_slug_list( $normalized_contributor['definition_post_types'][ $definition_post_type] )
					: array();
				$normalized_keys = array_values( array_intersect( $normalized_keys, $definition_keys[ $definition_key ] ) );
				if ( ! empty( $normalized_keys ) ) {
					$normalized_contributor['definition_post_types'][ $definition_post_type] = $normalized_keys;
					$definition_post_types[ $definition_post_type ] = array_values(
						array_unique(
							array_merge(
								isset( $definition_post_types[ $definition_post_type ] ) ? $definition_post_types[ $definition_post_type ] : array(),
								$normalized_keys
							)
						)
					);
				} else {
					unset( $normalized_contributor['definition_post_types'][ $definition_post_type] );
				}
				$definition_keys[ $definition_key ] = $normalized_keys;
				if ( ! empty( $normalized_keys ) ) {
					$normalized_definition_post_types[ $definition_post_type ] = $normalized_keys;
				}
			}
			$normalized_contributor['definition_post_types'] = $normalized_definition_post_types;
			$normalized_contributor['content_post_types'] = $contributor_post_types;
			$contributors[ $contributor_id ] = $normalized_contributor;
		}

		$source_database_types = $this->normalize_guided_posts_slug_list( isset( $scope['database_post_types'] ) ? $scope['database_post_types'] : array() );
		$database_types        = array( 'post', 'page', 'revision', 'attachment' );
		$definition_type_map   = array(
			'acf-post-type'   => 'acf_post_types',
			'acf-taxonomy'    => 'acf_taxonomies',
			'acf-field-group' => 'acf_field_groups',
			'acf-field'       => 'acf_fields',
			'meta-box'        => 'meta_box',
			'mb-post-type'    => 'meta_box_post_types',
			'mb-taxonomy'     => 'meta_box_taxonomies',
		);
		foreach ( $definition_type_map as $definition_post_type => $definition_key ) {
			if ( empty( $definition_keys[ $definition_key ] ) ) {
				continue;
			}
			if ( empty( $source_database_types ) || in_array( $definition_post_type, $source_database_types, true ) ) {
				$database_types[] = $definition_post_type;
			}
		}
		if ( ! empty( $definition_keys['ctax'] ) ) {
			$database_types[] = 'asenha_ctax';
		}
		if ( ! empty( $definition_keys['cfgroup'] ) ) {
			$database_types[] = 'asenha_cfgroup';
		}
		$database_types = array_values( array_unique( $database_types ) );

		$allowed_tables = array( 'posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' );
		$selected_tables = array();
		foreach ( isset( $scope['selected_tables'] ) ? (array) $scope['selected_tables'] : array() as $table ) {
			$table = sanitize_key( $table );
			foreach ( $allowed_tables as $allowed_table ) {
				if ( $table === $allowed_table || ( '' !== $table && substr( $table, -strlen( '_' . $allowed_table ) ) === '_' . $allowed_table ) ) {
					$selected_tables[] = $allowed_table;
				}
			}
		}
		$selected_tables = array_values( array_unique( $selected_tables ) );
		if ( empty( $selected_tables ) ) {
			$selected_tables = array( 'posts', 'postmeta' );
			if ( ! empty( $taxonomies ) ) {
				$selected_tables = array_merge( $selected_tables, array( 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' ) );
			}
			if ( ! empty( $definition_keys['cfgroup'] ) ) {
				$selected_tables = array_merge( $selected_tables, array( 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' ) );
			}
		}
		if ( empty( $definition_keys['cfgroup'] ) ) {
			$selected_tables = array_values( array_diff( $selected_tables, array( 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' ) ) );
		}

		$term_scope = isset( $scope['term_scope'] ) && is_array( $scope['term_scope'] ) ? $scope['term_scope'] : array();
		$term_scope = array(
			'term_taxonomy_ids' => $this->normalize_guided_posts_id_list( isset( $term_scope['term_taxonomy_ids'] ) ? $term_scope['term_taxonomy_ids'] : array() ),
			'term_ids'          => $this->normalize_guided_posts_id_list( isset( $term_scope['term_ids'] ) ? $term_scope['term_ids'] : array() ),
		);
		$media_scope = isset( $scope['media_scope'] ) && is_array( $scope['media_scope'] ) ? $scope['media_scope'] : array();
		$relative_paths = array();
		foreach ( isset( $media_scope['relative_paths'] ) ? (array) $media_scope['relative_paths'] : array() as $relative_path ) {
			if ( ! is_scalar( $relative_path ) ) {
				continue;
			}
			$relative_path = ltrim( str_replace( '\\', '/', sanitize_text_field( (string) $relative_path ) ), '/' );
			if ( '' !== $relative_path && false === strpos( $relative_path, '../' ) && '..' !== $relative_path ) {
				$relative_paths[] = $relative_path;
			}
		}
		$media_scope = array(
			'attachment_ids' => $this->normalize_guided_posts_id_list( isset( $media_scope['attachment_ids'] ) ? $media_scope['attachment_ids'] : array() ),
			'relative_paths' => array_values( array_unique( $relative_paths ) ),
		);

		$counts = array();
		foreach ( isset( $scope['counts'] ) && is_array( $scope['counts'] ) ? $scope['counts'] : array() as $count_key => $count_value ) {
			$count_key = sanitize_key( $count_key );
			if ( 'contributors' === $count_key && is_array( $count_value ) ) {
				$counts['contributors'] = array();
				foreach ( $count_value as $contributor_id => $contributor_counts ) {
					$contributor_id = sanitize_key( $contributor_id );
					if ( '' === $contributor_id || ! is_array( $contributor_counts ) ) {
						continue;
					}
					$counts['contributors'][ $contributor_id ] = array();
					foreach ( $contributor_counts as $contributor_count_key => $contributor_count_value ) {
						$contributor_count_key = sanitize_key( $contributor_count_key );
						if ( '' !== $contributor_count_key && is_scalar( $contributor_count_value ) ) {
							$counts['contributors'][ $contributor_id ][ $contributor_count_key ] = absint( $contributor_count_value );
						}
					}
				}
				continue;
			}
			$counts[ $count_key ] = is_scalar( $count_value ) ? absint( $count_value ) : array();
		}
		$warnings = isset( $scope['warnings'] ) && is_array( $scope['warnings'] )
			? array_values( array_filter( array_map( 'sanitize_text_field', $scope['warnings'] ) ) )
			: array();

		return array(
			'version'            => 1,
			'provider'           => 'wordpress_core',
			'selected_post_types'=> $selected,
			'content_post_types' => $selected,
			'database_post_types'=> $database_types,
			'selected_tables'    => $selected_tables,
			'taxonomies'         => $taxonomies,
			'definitions'        => $definition_keys,
			'provider_scope'     => array(
				'provider'              => 'wordpress_core',
				'definition_post_types' => $definition_post_types,
				'ase_cct_required'      => ! empty( $raw_provider_scope['ase_cct_required'] ) || ! empty( $definition_keys['cfgroup'] ) || ! empty( $definition_keys['ctax'] ),
				'contributors'          => $contributors,
			),
			'term_scope'         => $term_scope,
			'media_scope'        => $media_scope,
			'capabilities'       => isset( $scope['capabilities'] ) && is_array( $scope['capabilities'] ) ? $scope['capabilities'] : array(),
			'counts'             => $counts,
			'warnings'           => $warnings,
		);
	}

	/**
	 * Normalize provider-owned ACF scope data from the signed source graph.
	 *
	 * @param array $scope       Raw ACF provider scope.
	 * @param array $definitions Normalized definition keys.
	 * @param array $taxonomies  Normalized taxonomy slugs.
	 * @return array
	 */
	private function normalize_guided_posts_provider_scope( $scope, $definitions, $taxonomies ) {
		$scope = is_array( $scope ) ? $scope : array();
		$definition_post_types = array();
		$raw_definition_types  = isset( $scope['definition_post_types'] ) && is_array( $scope['definition_post_types'] ) ? $scope['definition_post_types'] : array();
		foreach ( $raw_definition_types as $post_type => $keys ) {
			$post_type = sanitize_key( $post_type );
			if ( '' === $post_type || 'acf-ui-options-page' === $post_type ) {
				continue;
			}
			$definition_post_types[ $post_type ] = $this->normalize_guided_posts_slug_list( $keys );
		}

		$field_names = array();
		foreach ( array( 'media', 'taxonomy', 'relationship' ) as $category ) {
			$field_names[ $category ] = $this->normalize_guided_posts_slug_list(
				isset( $scope['field_names'][ $category ] ) ? $scope['field_names'][ $category ] : array()
			);
		}
		$field_types = array();
		$raw_field_types = isset( $scope['field_types'] ) && is_array( $scope['field_types'] ) ? $scope['field_types'] : array();
		foreach ( $raw_field_types as $key => $type ) {
			$key  = sanitize_key( $key );
			$type = sanitize_key( $type );
			if ( '' !== $key && '' !== $type ) {
				$field_types[ $key ] = $type;
			}
		}
		$field_names_by_key = array();
		$raw_field_names_by_key = isset( $scope['field_names_by_key'] ) && is_array( $scope['field_names_by_key'] ) ? $scope['field_names_by_key'] : array();
		foreach ( $raw_field_names_by_key as $key => $name ) {
			$key  = sanitize_key( $key );
			$name = sanitize_key( $name );
			if ( '' !== $key && '' !== $name ) {
				$field_names_by_key[ $key ] = $name;
			}
		}

		return array(
			'provider'                 => 'acf',
			'definition_post_types'    => $definition_post_types,
			'excluded_post_types'      => array( 'acf-ui-options-page' ),
			'post_type_keys'           => isset( $definitions['acf_post_types'] ) ? $definitions['acf_post_types'] : array(),
			'taxonomy_keys'            => isset( $definitions['acf_taxonomies'] ) ? $definitions['acf_taxonomies'] : array(),
			'field_group_keys'         => isset( $definitions['acf_field_groups'] ) ? $definitions['acf_field_groups'] : array(),
			'field_keys'               => isset( $definitions['acf_fields'] ) ? $definitions['acf_fields'] : array(),
			'field_types'              => $field_types,
			'field_names'              => $field_names,
			'field_names_by_key'       => $field_names_by_key,
			'taxonomies'               => $taxonomies,
			'requires_pro'             => ! empty( $scope['requires_pro'] ),
			'required_pro_field_types' => $this->normalize_guided_posts_slug_list( isset( $scope['required_pro_field_types'] ) ? $scope['required_pro_field_types'] : array() ),
			'definition_counts'        => isset( $scope['definition_counts'] ) && is_array( $scope['definition_counts'] ) ? array_map( 'absint', $scope['definition_counts'] ) : array(),
		);
	}

	/**
	 * Normalize provider-owned Meta Box scope data from the signed source graph.
	 *
	 * The field schema is retained in the server-side scope because nested
	 * clone/group values cannot be discovered safely from field names alone.
	 * Only field metadata needed for dependency resolution and media repair is
	 * accepted; arbitrary Builder settings are discarded.
	 *
	 * @param array $scope       Raw Meta Box provider scope.
	 * @param array $definitions Normalized definition keys.
	 * @param array $taxonomies  Normalized taxonomy slugs.
	 * @return array
	 */
	private function normalize_guided_posts_meta_box_scope( $scope, $definitions, $taxonomies ) {
		$scope = is_array( $scope ) ? $scope : array();
		$definition_post_types = array();
		$raw_definition_types  = isset( $scope['definition_post_types'] ) && is_array( $scope['definition_post_types'] ) ? $scope['definition_post_types'] : array();
		$definition_type_map = array(
			'meta-box'     => 'meta_box',
			'mb-post-type' => 'meta_box_post_types',
			'mb-taxonomy'  => 'meta_box_taxonomies',
		);
		foreach ( $definition_type_map as $definition_post_type => $definition_key ) {
			$selected_definition_keys = isset( $definitions[ $definition_key ] ) ? $this->normalize_guided_posts_slug_list( $definitions[ $definition_key ] ) : array();
			if ( isset( $raw_definition_types[ $definition_post_type ] ) ) {
				$raw_keys = $this->normalize_guided_posts_slug_list( $raw_definition_types[ $definition_post_type ] );
				$definition_post_types[ $definition_post_type ] = ! empty( $selected_definition_keys )
					? array_values( array_intersect( $raw_keys, $selected_definition_keys ) )
					: $raw_keys;
			} elseif ( ! empty( $selected_definition_keys ) ) {
				$definition_post_types[ $definition_post_type ] = $selected_definition_keys;
			}
		}

		$field_names = array();
		foreach ( array( 'media', 'taxonomy', 'taxonomy_advanced', 'relationship' ) as $category ) {
			$field_names[ $category ] = $this->normalize_guided_posts_slug_list(
				isset( $scope['field_names'][ $category ] ) ? $scope['field_names'][ $category ] : array()
			);
		}

		$field_types = array();
		foreach ( isset( $scope['field_types'] ) && is_array( $scope['field_types'] ) ? $scope['field_types'] : array() as $key => $type ) {
			$key  = sanitize_key( $key );
			$type = sanitize_key( $type );
			if ( '' !== $key && '' !== $type ) {
				$field_types[ $key ] = $type;
			}
		}

		$field_names_by_key = array();
		foreach ( isset( $scope['field_names_by_key'] ) && is_array( $scope['field_names_by_key'] ) ? $scope['field_names_by_key'] : array() as $key => $name ) {
			$key  = sanitize_key( $key );
			$name = sanitize_key( $name );
			if ( '' !== $key && '' !== $name ) {
				$field_names_by_key[ $key ] = $name;
			}
		}

		return array(
			'provider'              => 'meta_box',
			'definition_post_types' => $definition_post_types,
			'excluded_post_types'   => array( 'mb-relationship', 'mb-settings-page' ),
			'group_keys'            => isset( $definitions['meta_box'] ) ? $definitions['meta_box'] : array(),
			'post_type_keys'        => isset( $definitions['meta_box_post_types'] ) ? $definitions['meta_box_post_types'] : array(),
			'taxonomy_keys'         => isset( $definitions['meta_box_taxonomies'] ) ? $definitions['meta_box_taxonomies'] : array(),
			'field_types'           => $field_types,
			'field_names'           => $field_names,
			'field_names_by_key'    => $field_names_by_key,
			'field_schema'          => $this->normalize_guided_posts_meta_box_field_schema( isset( $scope['field_schema'] ) ? $scope['field_schema'] : array() ),
			'taxonomies'            => $taxonomies,
			'requires_aio'          => ! empty( $scope['requires_aio'] ),
			'required_extensions'   => $this->normalize_guided_posts_slug_list( isset( $scope['required_extensions'] ) ? $scope['required_extensions'] : array() ),
			'required_field_types'  => $this->normalize_guided_posts_slug_list( isset( $scope['required_field_types'] ) ? $scope['required_field_types'] : array() ),
			'definition_counts'     => isset( $scope['definition_counts'] ) && is_array( $scope['definition_counts'] ) ? array_map( 'absint', $scope['definition_counts'] ) : array(),
		);
	}

	/**
	 * Normalize a nested Meta Box field schema.
	 *
	 * @param mixed $schema Raw schema.
	 * @param int   $depth Recursion depth.
	 * @return array
	 */
	private function normalize_guided_posts_meta_box_field_schema( $schema, $depth = 0 ) {
		if ( $depth > 20 || ! is_array( $schema ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $schema as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id = sanitize_key( isset( $field['id'] ) ? $field['id'] : $key );
			if ( '' === $id ) {
				continue;
			}
			$type = sanitize_key( isset( $field['type'] ) ? $field['type'] : '' );
			if ( '' === $type ) {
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
				'taxonomy'          => $this->normalize_guided_posts_slug_list( isset( $field['taxonomy'] ) ? $field['taxonomy'] : array() ),
				'fields'            => $this->normalize_guided_posts_meta_box_field_schema( isset( $field['fields'] ) ? $field['fields'] : array(), $depth + 1 ),
				'contains_media'    => ! empty( $field['contains_media'] ),
				'contains_taxonomy_advanced' => ! empty( $field['contains_taxonomy_advanced'] ),
				'contains_relationship' => ! empty( $field['contains_relationship'] ),
			);
		}

		return $normalized;
	}

	/**
	 * Normalize scalar slug values from a provider graph.
	 *
	 * @param array $values Raw values.
	 * @return array
	 */
	private function normalize_guided_posts_slug_list( $values ) {
		$normalized = array();
		foreach ( (array) $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = sanitize_key( (string) $value );
			if ( '' !== $value ) {
				$normalized[] = $value;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Normalize positive numeric IDs from a provider graph.
	 *
	 * @param array $values Raw values.
	 * @return array
	 */
	private function normalize_guided_posts_id_list( $values ) {
		$normalized = array();
		foreach ( (array) $values as $value ) {
			if ( ! is_scalar( $value ) || ! is_numeric( $value ) ) {
				continue;
			}
			$value = absint( $value );
			if ( $value > 0 ) {
				$normalized[] = $value;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * AJAX: Get sync progress
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_get_progress() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$sync_id = isset( $_POST['sync_id'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_id'] ) ) : '';
		if ( empty( $sync_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Sync ID is required.', 'admin-site-enhancements' ) ) );
		}

		$sync     = new ASENHA_Site_Backup_Sync();
		$progress = $sync->read_public_progress( $sync_id );

		if ( false === $progress ) {
			// Fall back to state file.
			$progress = $sync->get_sync_state( $sync_id );
		}

		if ( false === $progress ) {
			wp_send_json_error( array( 'message' => __( 'Sync not found.', 'admin-site-enhancements' ) ) );
		}

		// Piggyback the watchdog on the polling endpoint. When the UI is open
		// we get a respawn check at the polling cadence (typically 1-2s),
		// which is much faster than the 60s WP-Cron tick.
		$sync->maybe_respawn_stalled_sync( $sync_id, is_array( $progress ) ? $progress : null );

		$this->maybe_cleanup_sync_artifacts( $sync, $sync_id, $progress );

		wp_send_json_success( $progress );
	}

	/**
	 * AJAX: Get sync progress without authentication
	 *
	 * Used after pull database swap invalidates the current session.
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_get_progress_noauth() {
		$sync_id = isset( $_POST['sync_id'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_id'] ) ) : '';
		if ( empty( $sync_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Sync ID is required.', 'admin-site-enhancements' ) ) );
		}

		$sync     = new ASENHA_Site_Backup_Sync();
		$progress = $sync->read_public_progress( $sync_id );

		if ( false === $progress ) {
			// Fall back to state file.
			$progress = $sync->get_sync_state( $sync_id );
		}

		if ( false === $progress ) {
			wp_send_json_error( array( 'message' => __( 'Sync not found.', 'admin-site-enhancements' ) ) );
		}

		// Piggyback the watchdog on the polling endpoint. See above.
		$sync->maybe_respawn_stalled_sync( $sync_id, is_array( $progress ) ? $progress : null );

		$this->maybe_cleanup_sync_artifacts( $sync, $sync_id, $progress );

		wp_send_json_success( $progress );
	}

	/**
	 * Cleanup sync artifacts when sync has reached a terminal state.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync     Sync service.
	 * @param string                  $sync_id  Sync operation ID.
	 * @param array                   $progress Sync progress payload.
	 * @return void
	 */
	private function maybe_cleanup_sync_artifacts( $sync, $sync_id, $progress ) {
		if ( ! is_array( $progress ) ) {
			return;
		}

		$status = isset( $progress['status'] ) ? sanitize_key( (string) $progress['status'] ) : '';
		if ( ! in_array( $status, array( 'completed', 'completed_with_errors', 'failed', 'cancelled' ), true ) ) {
			return;
		}

		$sync->cleanup( $sync_id );
	}

	/**
	 * AJAX: Cancel a running sync
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_cancel() {
		check_ajax_referer( 'asenha_site_backup_nonce', '_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'admin-site-enhancements' ) ) );
		}

		$sync_id = isset( $_POST['sync_id'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_id'] ) ) : '';
		if ( empty( $sync_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Sync ID is required.', 'admin-site-enhancements' ) ) );
		}

		$sync = new ASENHA_Site_Backup_Sync();
		$sync->cancel_sync( $sync_id );

		wp_send_json_success( array( 'message' => __( 'Sync cancellation requested.', 'admin-site-enhancements' ) ) );
	}

	/**
	 * AJAX: Async sync worker (no auth required - self-fires)
	 *
	 * @since 8.7.0
	 */
	public function ajax_sync_process_async() {
		// Relax PHP-side execution caps (web-server-level caps are why we
		// also use the bounded worker pattern below).
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@set_time_limit( 0 );
		// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Blacklisted
		@ini_set( 'memory_limit', '512M' );
		ignore_user_abort( true );

		$sync_id = isset( $_POST['sync_id'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_id'] ) ) : '';
		if ( empty( $sync_id ) ) {
			wp_die();
		}

		$params = get_transient( 'asenha_sync_params_' . $sync_id );
		if ( empty( $params ) || ! is_array( $params ) ) {
			wp_die();
		}

		// Refresh the params transient TTL so multi-hour syncs that span
		// many bounded-worker respawns don't lose their startup config.
		// CRUCIAL: do NOT delete the transient here - successor workers
		// must be able to re-read it. It is only deleted when the sync
		// reaches a terminal state, via cleanup_on_terminal().
		set_transient( 'asenha_sync_params_' . $sync_id, $params, 12 * HOUR_IN_SECONDS );

		$sync = new ASENHA_Site_Backup_Sync();

		// Single-writer lock so two parallel respawns (e.g., browser poll
		// piggyback + cron watchdog firing within the same second) can't
		// trample each other and corrupt the cursor.
		if ( ! $sync->acquire_worker_lock( $sync_id ) ) {
			wp_die();
		}

		try {
			$worker_started = microtime( true );
			$worker_chunks  = 0;
			$budget_seconds = $sync->worker_budget_seconds();
			$max_chunks     = $sync->worker_max_chunks();

			// Yield closure - the database/files phases call this after
			// every chunk to decide whether to keep running or to persist
			// the cursor and let a successor worker continue.
			$should_yield = function() use ( $worker_started, &$worker_chunks, $budget_seconds, $max_chunks ) {
				$worker_chunks++;
				if ( $worker_chunks >= $max_chunks ) {
					return true;
				}
				return ( microtime( true ) - $worker_started ) >= $budget_seconds;
			};

			$outcome = $sync->execute_resumable( $sync_id, $params, $should_yield );

			if ( is_array( $outcome ) && ! empty( $outcome['yield'] ) ) {
				// Release the worker lock BEFORE firing the non-blocking
				// loopback so a successor landing on a sibling PHP-FPM
				// worker can acquire the lock immediately instead of
				// silently wp_die'ing on a race with our `finally` block.
				// The `finally` below is idempotent (delete_option is a
				// no-op if the row is already gone), so keeping it there
				// still catches the crash path where the try block threw
				// before reaching this reorder.
				$sync->release_worker_lock( $sync_id );
				$sync->spawn_next_worker( $sync_id );
			} elseif ( is_array( $outcome ) && ! empty( $outcome['done'] ) ) {
				$sync->cleanup_on_terminal( $sync_id );
			}
		} catch ( Exception $e ) {
			$sync->restore_plugin_quarantine_if_needed( $sync_id );
			$sync->save_sync_state( $sync_id, array(
				'status'   => 'failed',
				'progress' => 0,
				'message'  => $e->getMessage(),
			) );
			$sync->write_public_progress( $sync_id, array(
				'status'   => 'failed',
				'progress' => 0,
				'message'  => $e->getMessage(),
			) );
			$sync->cleanup_on_terminal( $sync_id );
		} catch ( Throwable $t ) {
			$sync->restore_plugin_quarantine_if_needed( $sync_id );
			// PHP 7+ fatals - same handling as Exception so a parse/type
			// error in a downstream method can't strand the sync in a
			// half-locked state.
			$sync->save_sync_state( $sync_id, array(
				'status'   => 'failed',
				'progress' => 0,
				'message'  => $t->getMessage(),
			) );
			$sync->write_public_progress( $sync_id, array(
				'status'   => 'failed',
				'progress' => 0,
				'message'  => $t->getMessage(),
			) );
			$sync->cleanup_on_terminal( $sync_id );
		} finally {
			$sync->release_worker_lock( $sync_id );
		}

		wp_die();
	}
}
