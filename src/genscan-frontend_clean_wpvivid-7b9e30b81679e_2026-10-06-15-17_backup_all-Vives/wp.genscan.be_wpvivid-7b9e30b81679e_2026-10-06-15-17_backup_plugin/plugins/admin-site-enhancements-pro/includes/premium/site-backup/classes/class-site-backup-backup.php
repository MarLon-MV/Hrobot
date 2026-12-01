<?php
/**
 * Site Backup Backup Engine Class
 *
 * Handles the core backup functionality.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Backup
 */
class ASENHA_Site_Backup_Backup {

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * File handler instance
	 *
	 * @var ASENHA_Site_Backup_File_Handler
	 */
	private $file_handler;

	/**
	 * DB handler instance
	 *
	 * @var ASENHA_Site_Backup_DB_Handler
	 */
	private $db_handler;

	/**
	 * Archive handler instance
	 *
	 * @var ASENHA_Site_Backup_Archive
	 */
	private $archive;

	/**
	 * Logger instance
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
		$this->file_handler = new ASENHA_Site_Backup_File_Handler();
		$this->db_handler = new ASENHA_Site_Backup_DB_Handler();
		$this->archive = new ASENHA_Site_Backup_Archive();
		$this->logger = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Initialize backup hooks
	 */
	public function init() {
		// Reserved for future scheduled backup hooks
	}

	/**
	 * Current backup ID for progress callbacks
	 *
	 * @var string
	 */
	private $current_backup_id = '';

	/**
	 * Build a short, non-secret diagnostic summary for a failed remote receive request.
	 *
	 * @since 8.7.0
	 *
	 * @param string $endpoint   Storage endpoint URL.
	 * @param int    $http_code  HTTP response code.
	 * @param mixed  $headers    Response headers.
	 * @param string $body       Response body.
	 * @param string $artifact   Artifact basename.
	 * @param string $source_url Source URL.
	 * @return array<string,mixed>
	 */
	private function build_storage_receive_diagnostics( $endpoint, $http_code, $headers, $body, $artifact, $source_url ) {
		$endpoint  = esc_url_raw( (string) $endpoint );
		$artifact  = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
		$source_url = esc_url_raw( (string) $source_url );
		$http_code = (int) $http_code;

		$ep = wp_parse_url( $endpoint );
		$endpoint_safe = '';
		if ( is_array( $ep ) ) {
			$endpoint_safe = ( isset( $ep['host'] ) ? (string) $ep['host'] : '' ) . ( isset( $ep['path'] ) ? (string) $ep['path'] : '' );
			$endpoint_safe = ltrim( $endpoint_safe, '/' );
		}

		$src = wp_parse_url( $source_url );
		$src_host = is_array( $src ) && isset( $src['host'] ) ? (string) $src['host'] : '';

		$headers_out = array();
		if ( is_object( $headers ) ) {
			// Requests_Utility_CaseInsensitiveDictionary.
			foreach ( array( 'content-type', 'server', 'cf-ray' ) as $k ) {
				if ( isset( $headers[ $k ] ) ) {
					$headers_out[ $k ] = (string) $headers[ $k ];
				}
			}
		} elseif ( is_array( $headers ) ) {
			foreach ( array( 'content-type', 'server', 'cf-ray' ) as $k ) {
				if ( isset( $headers[ $k ] ) ) {
					$headers_out[ $k ] = (string) $headers[ $k ];
				}
			}
		}

		$body = (string) $body;
		$body_trim = trim( preg_replace( '/\\s+/', ' ', $body ) );
		if ( strlen( $body_trim ) > 200 ) {
			$body_trim = substr( $body_trim, 0, 200 ) . '…';
		}

		return array(
			'endpoint'   => $endpoint_safe,
			'http_code'  => $http_code,
			'headers'    => $headers_out,
			'body_head'  => $body_trim,
			'artifact'   => $artifact,
			'source_host'=> $src_host,
		);
	}

	/**
	 * Build shared log details for backup operations.
	 *
	 * @since 8.7.0
	 *
	 * @param string     $backup_id     Backup ID.
	 * @param string     $backup_type   Backup type.
	 * @param array|bool $state         Optional backup state.
	 * @param array      $extra_details Optional extra details.
	 * @return array<string,mixed>
	 */
	private function get_backup_log_details( $backup_id, $backup_type, $state = false, $extra_details = array() ) {
		if ( false === $state ) {
			$state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $state ) {
				$state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
		}

		$details = array(
			'backup_id'     => $backup_id,
			'type'          => sanitize_key( (string) $backup_type ),
			'backup_method' => $this->helper->normalize_backup_method(
				( is_array( $state ) && isset( $state['backup_method'] ) ) ? $state['backup_method'] : 'baseline'
			),
		);

		if ( is_array( $state ) && ! empty( $state['policy_id'] ) ) {
			$pid = sanitize_text_field( (string) $state['policy_id'] );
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
	 * Return a capped archive volatile-file sample from backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state Backup state.
	 * @return array<int,mixed>
	 */
	private function get_capped_archive_volatile_sample_from_state( $state ) {
		if ( ! is_array( $state ) || ! isset( $state['archive_volatile_sample'] ) || ! is_array( $state['archive_volatile_sample'] ) ) {
			return array();
		}

		return array_slice( array_values( $state['archive_volatile_sample'] ), 0, 20 );
	}

	/**
	 * Return a capped volatile-file sample from verify counter data.
	 *
	 * @since 8.7.0
	 *
	 * @param array $counter_data Verify counter payload.
	 * @return array<int,mixed>
	 */
	private function get_capped_volatile_sample_from_counter_data( array $counter_data ) {
		if ( ! isset( $counter_data['volatile_sample'] ) || ! is_array( $counter_data['volatile_sample'] ) ) {
			return array();
		}

		return array_slice( array_values( $counter_data['volatile_sample'] ), 0, 20 );
	}

	/**
	 * Determine whether a backup type requires a database.sql archive entry.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_type Backup type.
	 * @return bool
	 */
	private function backup_type_requires_database_archive_entry( $backup_type ) {
		return in_array( sanitize_key( (string) $backup_type ), array( 'full', 'database' ), true );
	}

	/**
	 * Build SQL-entry-specific archive diagnostics from backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state Backup state snapshot.
	 * @return array<string,mixed>
	 */
	private function get_database_sql_archive_diagnostics( $state ) {
		$state = is_array( $state ) ? $state : array();

		$details = array(
			'archive_layout'        => isset( $state['archive_layout'] ) ? sanitize_key( (string) $state['archive_layout'] ) : '',
			'archive_chunked_phase' => isset( $state['archive_chunked_phase'] ) ? sanitize_key( (string) $state['archive_chunked_phase'] ) : '',
			'archive_offset'        => isset( $state['archive_offset'] ) ? (int) $state['archive_offset'] : 0,
			'archive_total'         => isset( $state['archive_total'] ) ? (int) $state['archive_total'] : 0,
			'archive_added_files'   => isset( $state['archive_added_files'] ) ? (int) $state['archive_added_files'] : 0,
			'archive_missing_files' => isset( $state['archive_missing_files'] ) ? (int) $state['archive_missing_files'] : 0,
			'archive_failed_files'  => isset( $state['archive_failed_files'] ) ? (int) $state['archive_failed_files'] : 0,
			'archive_skipped_lines' => isset( $state['archive_skipped_lines'] ) ? (int) $state['archive_skipped_lines'] : 0,
		);

		if ( isset( $state['archive_database_sql_status'] ) ) {
			$details['archive_database_sql_status'] = sanitize_key( (string) $state['archive_database_sql_status'] );
		}

		if ( isset( $state['archive_database_sql_added'] ) ) {
			$details['archive_database_sql_added'] = ! empty( $state['archive_database_sql_added'] );
		}

		if ( isset( $state['archive_database_sql_queue_line'] ) ) {
			$details['archive_database_sql_queue_line'] = (int) $state['archive_database_sql_queue_line'];
		}

		if ( isset( $state['archive_database_sql_export_size'] ) ) {
			$details['archive_database_sql_export_size'] = (int) $state['archive_database_sql_export_size'];
		}

		if ( isset( $state['archive_database_sql_verify_min_size'] ) ) {
			$details['archive_database_sql_verify_min_size'] = (int) $state['archive_database_sql_verify_min_size'];
		}

		if ( isset( $state['archive_database_sql_issue'] ) && is_array( $state['archive_database_sql_issue'] ) && ! empty( $state['archive_database_sql_issue'] ) ) {
			$details['archive_database_sql_issue'] = $this->sanitize_value_for_backup_operation_log( $state['archive_database_sql_issue'] );
		}

		if ( isset( $state['archive_database_sql_temp_file_diagnostics'] ) && is_array( $state['archive_database_sql_temp_file_diagnostics'] ) && ! empty( $state['archive_database_sql_temp_file_diagnostics'] ) ) {
			$details['archive_database_sql_temp_file_diagnostics'] = $this->sanitize_value_for_backup_operation_log( $state['archive_database_sql_temp_file_diagnostics'] );
		}

		$volatile_sample = $this->get_capped_archive_volatile_sample_from_state( $state );
		if ( ! empty( $volatile_sample ) ) {
			$details['volatile_sample'] = $volatile_sample;
		}

		return $details;
	}

	/**
	 * Extract a database.sql issue entry from an archive volatile sample.
	 *
	 * @since 8.7.0
	 *
	 * @param array<int,mixed> $volatile_sample Volatile sample entries.
	 * @return array<string,mixed>
	 */
	private function get_database_sql_issue_from_volatile_sample( array $volatile_sample ) {
		foreach ( $volatile_sample as $sample_entry ) {
			if ( ! is_array( $sample_entry ) ) {
				continue;
			}

			$relative = isset( $sample_entry['relative'] ) ? (string) $sample_entry['relative'] : '';
			if ( 'database.sql' !== $relative ) {
				continue;
			}

			$kind = isset( $sample_entry['kind'] ) ? sanitize_key( (string) $sample_entry['kind'] ) : '';
			if ( ! in_array( $kind, array( 'missing', 'failed', 'skipped' ), true ) ) {
				continue;
			}

			$issue = array(
				'kind'     => $kind,
				'relative' => 'database.sql',
			);

			if ( isset( $sample_entry['queue_line'] ) ) {
				$issue['queue_line'] = (int) $sample_entry['queue_line'];
			}

			if ( isset( $sample_entry['reason'] ) ) {
				$issue['reason'] = sanitize_key( (string) $sample_entry['reason'] );
			}

			if ( isset( $sample_entry['size'] ) ) {
				$issue['size'] = (int) $sample_entry['size'];
			}

			if ( isset( $sample_entry['expected'] ) ) {
				$issue['expected'] = (int) $sample_entry['expected'];
			}

			if ( isset( $sample_entry['size_tolerance'] ) ) {
				$issue['size_tolerance'] = (int) $sample_entry['size_tolerance'];
			}

			return $issue;
		}

		return array();
	}

	/**
	 * Capture best-effort temp-file diagnostics for database.sql before cleanup removes it.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state             Backup state snapshot.
	 * @param string     $fallback_temp_dir Optional temp dir when state is stale.
	 * @return array<string,mixed>
	 */
	private function get_database_sql_temp_file_diagnostics( $state, $fallback_temp_dir = '' ) {
		$state    = is_array( $state ) ? $state : array();
		$temp_dir = isset( $state['temp_dir'] ) ? (string) $state['temp_dir'] : '';
		if ( '' === $temp_dir && '' !== $fallback_temp_dir ) {
			$temp_dir = (string) $fallback_temp_dir;
		}
		if ( '' === $temp_dir ) {
			return array();
		}

		$sql_file = rtrim( $temp_dir, '/\\' ) . '/database.sql';
		clearstatcache( true, $sql_file );

		$exists = file_exists( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		$diag   = array(
			'path'   => $sql_file,
			'exists' => $exists,
		);

		if ( ! $exists ) {
			return $diag;
		}

		$is_file          = is_file( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_file
		$diag['is_file']  = $is_file;
		$diag['readable'] = is_readable( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
		if ( $is_file ) {
			$diag['size'] = (int) @filesize( $sql_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_read_file_size
		}

		return $diag;
	}

	/**
	 * Merge live temp-file diagnostics for database.sql into a backup state snapshot.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state             Backup state snapshot.
	 * @param string     $fallback_temp_dir Optional temp dir when state is stale.
	 * @return array<string,mixed>
	 */
	private function with_database_sql_temp_file_diagnostics( $state, $fallback_temp_dir = '' ) {
		$state = is_array( $state ) ? $state : array();
		$diag  = $this->get_database_sql_temp_file_diagnostics( $state, $fallback_temp_dir );
		if ( ! empty( $diag ) ) {
			$state['archive_database_sql_temp_file_diagnostics'] = $diag;
		}

		return $state;
	}

	/**
	 * Determine whether the current backup state already recorded a terminal SQL archive failure.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state Backup state snapshot.
	 * @return bool
	 */
	private function has_terminal_database_sql_archive_failure( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}

		$backup_type = isset( $state['type'] ) ? (string) $state['type'] : $this->current_backup_type;
		if ( ! $this->backup_type_requires_database_archive_entry( $backup_type ) ) {
			return false;
		}

		$status = isset( $state['archive_database_sql_status'] ) ? sanitize_key( (string) $state['archive_database_sql_status'] ) : '';
		return in_array( $status, array( 'missing', 'failed', 'skipped' ), true );
	}

	/**
	 * Track whether the mandatory database.sql entry was queued, archived, or failed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_type         Backup type.
	 * @param array  $state               Backup state snapshot.
	 * @param int    $next_offset         Queue offset after the current append pass.
	 * @param array  $chunk_sample        Volatile sample emitted by the append pass.
	 * @param bool   $database_sql_added  Whether this append pass successfully added database.sql.
	 * @return array<string,mixed>
	 */
	private function build_database_sql_archive_state_updates( $backup_type, $state, $next_offset, $chunk_sample, $database_sql_added = false ) {
		if ( ! $this->backup_type_requires_database_archive_entry( $backup_type ) ) {
			return array();
		}

		$state        = is_array( $state ) ? $state : array();
		$chunk_sample = is_array( $chunk_sample ) ? $chunk_sample : array();
		$updates      = array();
		$issue        = $this->get_database_sql_issue_from_volatile_sample( $chunk_sample );

		if ( ! empty( $issue ) ) {
			$updates['archive_database_sql_status'] = isset( $issue['kind'] ) ? sanitize_key( (string) $issue['kind'] ) : 'failed';
			$updates['archive_database_sql_issue']  = $issue;
			return $updates;
		}

		$current_status = isset( $state['archive_database_sql_status'] ) ? sanitize_key( (string) $state['archive_database_sql_status'] ) : '';
		if ( in_array( $current_status, array( 'missing', 'failed', 'skipped' ), true ) ) {
			return array();
		}

		$queue_line = isset( $state['archive_database_sql_queue_line'] ) ? (int) $state['archive_database_sql_queue_line'] : 2;
		if ( $queue_line <= 0 ) {
			$queue_line = 2;
		}

		// Confirm from a real add, or from having processed past the SQL queue line with no
		// missing/failed/skipped sample for that entry (the line was consumed successfully).
		if ( $database_sql_added || (int) $next_offset >= $queue_line ) {
			$updates['archive_database_sql_status'] = 'archived';
			$updates['archive_database_sql_issue']  = array();
			if ( $database_sql_added ) {
				$updates['archive_database_sql_added'] = true;
			}
		}

		return $updates;
	}

	/**
	 * Verify that database.sql exists and looks complete before archive creation starts.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id     Backup ID.
	 * @param string $backup_type   Backup type.
	 * @param string $database_path Absolute path to the exported SQL file.
	 * @return array<string,mixed>|WP_Error
	 */
	private function validate_database_sql_ready_for_archive( $backup_id, $backup_type, $database_path ) {
		if ( ! $this->backup_type_requires_database_archive_entry( $backup_type ) ) {
			return array(
				'status'                       => 'not_required',
				'queue_line'                   => 0,
				'actual_size'                  => 0,
				'expected_size'                => 0,
				'verify_min_uncompressed_bytes' => 0,
			);
		}

		$database_path = (string) $database_path;
		$details       = array(
			'database_path' => $database_path,
		);

		if ( '' === $database_path ) {
			return new WP_Error(
				'database_sql_precheck_missing',
				__( 'Database export did not produce database.sql before archive creation.', 'admin-site-enhancements' ),
				$details
			);
		}

		clearstatcache( true, $database_path );
		if ( ! file_exists( $database_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error(
				'database_sql_precheck_missing',
				__( 'database.sql is missing before archive creation starts.', 'admin-site-enhancements' ),
				$details
			);
		}

		$actual_size = (int) filesize( $database_path );
		$details['actual_size'] = $actual_size;
		if ( $actual_size <= 0 ) {
			return new WP_Error(
				'database_sql_precheck_empty',
				__( 'database.sql is empty before archive creation starts.', 'admin-site-enhancements' ),
				$details
			);
		}

		$state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $state ) {
			$state = $this->helper->find_backup_state_file( $backup_id );
		}

		$expected_size = 0;
		if (
			is_array( $state )
			&& isset( $state['completed_stats']['database'] )
			&& is_array( $state['completed_stats']['database'] )
			&& isset( $state['completed_stats']['database']['sql_file_size'] )
		) {
			$expected_size = max( 0, (int) $state['completed_stats']['database']['sql_file_size'] );
		}

		$min_sql_bytes = $this->helper->get_min_database_sql_uncompressed_bytes_for_verify( $state );
		$details['expected_size'] = $expected_size;
		$details['verify_min_uncompressed_bytes'] = $min_sql_bytes;

		if ( $min_sql_bytes > 0 && $actual_size < $min_sql_bytes ) {
			return new WP_Error(
				'database_sql_precheck_size_mismatch',
				__( 'database.sql appears incomplete before archive creation starts.', 'admin-site-enhancements' ),
				$details
			);
		}

		return array(
			'status'                        => 'queued',
			'queue_line'                    => 2,
			'actual_size'                   => $actual_size,
			'expected_size'                 => $expected_size,
			'verify_min_uncompressed_bytes' => $min_sql_bytes,
		);
	}

	/**
	 * Convert tracked SQL-entry state into a clearer pre-verification failure.
	 *
	 * @since 8.7.0
	 *
	 * @param string     $backup_type Backup type.
	 * @param array|bool $state       Backup state snapshot.
	 * @return WP_Error|false
	 */
	private function get_required_database_sql_archive_error( $backup_type, $state ) {
		if ( ! $this->backup_type_requires_database_archive_entry( $backup_type ) ) {
			return false;
		}

		$status = is_array( $state ) && isset( $state['archive_database_sql_status'] )
			? sanitize_key( (string) $state['archive_database_sql_status'] )
			: '';
		if ( 'archived' === $status || 'not_required' === $status ) {
			return false;
		}

		$issue   = ( is_array( $state ) && isset( $state['archive_database_sql_issue'] ) && is_array( $state['archive_database_sql_issue'] ) ) ? $state['archive_database_sql_issue'] : array();
		$message = __( 'database.sql was never confirmed inside the archive before final verification.', 'admin-site-enhancements' );

		if ( 'missing' === $status ) {
			$message = __( 'database.sql was missing from the temporary export when the archive was finalized.', 'admin-site-enhancements' );
		} elseif ( 'failed' === $status ) {
			$reason = isset( $issue['reason'] ) ? sanitize_key( (string) $issue['reason'] ) : '';
			switch ( $reason ) {
				case 'size_changed':
					$message = __( 'database.sql changed size after export and failed archive validation.', 'admin-site-enhancements' );
					break;
				case 'missing':
					$message = __( 'database.sql disappeared during archive validation before it could be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'open_failed':
					$message = __( 'database.sql could not be opened for archive validation before it could be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'not_readable':
					$message = __( 'database.sql is no longer readable, so it could not be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'not_regular_file':
				case 'symlink':
					$message = __( 'database.sql no longer looks like a regular local file, so it could not be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'read_incomplete':
					$message = __( 'database.sql could not be read completely during archive validation.', 'admin-site-enhancements' );
					break;
				case 'filtered_not_ok':
					$message = __( 'database.sql was rejected by archive source validation filters before it could be added to the archive.', 'admin-site-enhancements' );
					break;
				case 'addfile_failed':
					$message = __( 'The server failed to add database.sql to the archive.', 'admin-site-enhancements' );
					break;
				default:
					$message = __( 'database.sql failed validation before it could be added to the archive.', 'admin-site-enhancements' );
					break;
			}
		} elseif ( 'skipped' === $status ) {
			$message = __( 'database.sql was skipped while the archive queue was being processed.', 'admin-site-enhancements' );
		}

		return new WP_Error(
			'database_sql_not_archived',
			$message,
			$this->get_database_sql_archive_diagnostics( $state )
		);
	}

	/**
	 * Recursively sanitize values for storage in backup operation log details.
	 *
	 * @since 8.7.0
	 *
	 * @param mixed $value    Value to sanitize.
	 * @param int   $depth    Current recursion depth.
	 * @return mixed Serializable/scalar-friendly value.
	 */
	private function sanitize_value_for_backup_operation_log( $value, $depth = 0 ) {
		$max_depth  = 8;
		$max_string = 4000;
		$max_list   = 150;

		if ( $depth > $max_depth ) {
			return '[max depth]';
		}

		if ( is_null( $value ) || is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$s = $value;
			if ( strlen( $s ) > $max_string ) {
				$s = substr( $s, 0, $max_string ) . '…';
			}
			return $s;
		}

		if ( is_array( $value ) ) {
			$out  = array();
			$keys = array_keys( $value );
			if ( count( $keys ) > $max_list ) {
				$keys = array_slice( $keys, 0, $max_list );
				$out['_truncated'] = true;
			}
			foreach ( $keys as $k ) {
				$k_safe = is_string( $k ) ? $k : (string) $k;
				if ( strlen( $k_safe ) > 128 ) {
					$k_safe = substr( $k_safe, 0, 128 ) . '…';
				}
				$out[ $k_safe ] = $this->sanitize_value_for_backup_operation_log( $value[ $k ], $depth + 1 );
			}
			return $out;
		}

		if ( is_object( $value ) ) {
			return '[object ' . get_class( $value ) . ']';
		}

		return (string) $value;
	}

	/**
	 * Build structured payload from a WP_Error for backup operation logs.
	 *
	 * @since 8.7.0
	 *
	 * @param WP_Error $error Error object.
	 * @return array{error_code:string,error_data:mixed,error_messages:array}
	 */
	private function build_wp_error_log_payload( $error ) {
		if ( ! ( $error instanceof WP_Error ) ) {
			return array(
				'error_code'      => 'invalid',
				'error_data'      => null,
				'error_messages'  => array(),
			);
		}

		$codes     = $error->get_error_codes();
		$messages  = array();
		foreach ( (array) $codes as $c ) {
			$messages[ (string) $c ] = $error->get_error_message( $c );
		}

		$primary = (string) $error->get_error_code();
		$data    = $error->get_error_data( $primary );
		if ( ( null === $data || false === $data ) && ! empty( $codes ) ) {
			$data = $error->get_error_data( $codes[0] );
		}

		if ( is_wp_error( $data ) ) {
			$data = $this->build_wp_error_log_payload( $data );
		} else {
			$data = $this->sanitize_value_for_backup_operation_log( $data );
		}

		return array(
			'error_code'      => $primary,
			'error_data'      => $data,
			'error_messages'  => $this->sanitize_value_for_backup_operation_log( $messages ),
		);
	}

	/**
	 * Log a structured WP_Error and suppress duplicate failure logging in the exception handler.
	 *
	 * @since 8.7.0
	 *
	 * @param string   $backup_id   Backup id.
	 * @param string   $backup_type Backup type.
	 * @param array    $state       Backup state snapshot.
	 * @param WP_Error $error       Error from archive or related layer.
	 * @param string   $context     Short context key (e.g. archive_append, archive_manifest, archive_verify).
	 * @return void
	 */
	private function log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $error, $context = 'archive' ) {
		if ( ! ( $error instanceof WP_Error ) ) {
			return;
		}
		$this->backup_failure_log_suppressed = true;
		$payload = $this->build_wp_error_log_payload( $error );
		$extra_details = array(
			'failure_context' => (string) $context,
			'wp_error'        => $payload,
		);

		$error_data = isset( $payload['error_data'] ) && is_array( $payload['error_data'] ) ? $payload['error_data'] : array();
		if (
			array_key_exists( 'volatile_sample', $error_data )
			|| array_key_exists( 'missing_file_count', $error_data )
			|| array_key_exists( 'failed_additions_count', $error_data )
			|| array_key_exists( 'skipped_lines_count', $error_data )
		) {
			$extra_details['volatile_sample'] = $this->get_capped_volatile_sample_from_counter_data( $error_data );
		}

		$db_related_failure = (
			in_array(
				isset( $payload['error_code'] ) ? (string) $payload['error_code'] : '',
				array(
					'database_missing',
					'database_stat_failed',
					'database_sql_too_small',
					'database_sql_precheck_missing',
					'database_sql_precheck_empty',
					'database_sql_precheck_size_mismatch',
					'database_sql_not_archived',
				),
				true
			)
		);
		$state_for_log = $db_related_failure ? $this->with_database_sql_temp_file_diagnostics( $state ) : ( is_array( $state ) ? $state : array() );
		if ( $db_related_failure ) {
			$extra_details = array_merge( $extra_details, $this->get_database_sql_archive_diagnostics( $state_for_log ) );
		}

		$this->logger->log(
			'backup',
			'failed',
			$error->get_error_message(),
			$this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$state_for_log,
				$extra_details
			)
		);
	}

	/**
	 * Resolve verify-archive volatile diagnostic args from backup state.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state Backup state snapshot (for archive_volatile_sample).
	 * @return array Args to merge into the verify_archive() $args parameter.
	 */
	private function build_verify_volatile_diagnostic_args( $state ) {
		return array(
			'volatile_sample' => $this->get_capped_archive_volatile_sample_from_state( $state ),
		);
	}

	/**
	 * Resolve verify-archive volatile-tolerance args.
	 *
	 * Builds the optional 'volatile_tolerance_max' verify_archive() arg when verify-time
	 * tolerance is enabled for volatile files.
	 * The tolerance ceiling is the larger of the absolute threshold and the percentage of
	 * archive_total. Diagnostic samples are passed independently so strict failures are logged too.
	 *
	 * @since 8.7.0
	 *
	 * @param int   $archive_total Total expected files (used for the percentage threshold).
	 * @return array Args to merge into the verify_archive() $args parameter. Empty when tolerance is off.
	 */
	private function build_verify_volatile_tolerance_args( $archive_total ) {
		if ( ! function_exists( 'asenha_site_backup_get_archive_volatile_tolerance_settings' ) ) {
			return array();
		}
		$settings = asenha_site_backup_get_archive_volatile_tolerance_settings();
		$settings = is_array( $settings ) ? $settings : array();
		$tolerate = ! empty( $settings['archive_verify_tolerate_volatile_files'] );
		if ( ! $tolerate ) {
			return array();
		}
		$abs_threshold = isset( $settings['archive_verify_volatile_abs_threshold'] ) ? (int) $settings['archive_verify_volatile_abs_threshold'] : 50;
		$pct_threshold = isset( $settings['archive_verify_volatile_pct_threshold'] ) ? (float) $settings['archive_verify_volatile_pct_threshold'] : 0.5;
		$abs_threshold = max( 0, $abs_threshold );
		$pct_threshold = max( 0.0, (float) $pct_threshold );
		$pct_ceiling   = (int) ceil( ( $pct_threshold / 100.0 ) * max( 0, (int) $archive_total ) );
		$tolerance_max = max( $abs_threshold, $pct_ceiling );

		return array(
			'volatile_tolerance_max' => $tolerance_max,
		);
	}

	/**
	 * Emit a warning-style structured log entry for a tolerated verify soft-pass.
	 *
	 * verify_archive() returns the counter array (instead of true) when the user opted into
	 * tolerance and the count of (missing + failed + skipped) is at or below the tolerance
	 * ceiling. This helper centralizes the log payload so both the single-archive and chunked
	 * verify gates emit the same message format.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id     Backup id.
	 * @param string $backup_type   Backup type.
	 * @param array  $state         Backup state snapshot.
	 * @param array  $counter_data  Verify counters (volatile_total, missing/failed/skipped, sample, etc.).
	 * @param string $context       Short context key (archive_verify or archive_verify_chunked).
	 * @return void
	 */
	private function log_verify_volatile_soft_pass( $backup_id, $backup_type, $state, array $counter_data, $context ) {
		$missing  = isset( $counter_data['missing_file_count'] ) ? (int) $counter_data['missing_file_count'] : 0;
		$failed   = isset( $counter_data['failed_additions_count'] ) ? (int) $counter_data['failed_additions_count'] : 0;
		$skipped  = isset( $counter_data['skipped_lines_count'] ) ? (int) $counter_data['skipped_lines_count'] : 0;
		$volatile = isset( $counter_data['volatile_total'] ) ? (int) $counter_data['volatile_total'] : ( $missing + $failed + $skipped );
		$ceiling  = isset( $counter_data['tolerance_max'] ) ? (int) $counter_data['tolerance_max'] : 0;

		$message = sprintf(
			/* translators: 1: total volatile file count, 2: missing, 3: failed, 4: skipped, 5: tolerance ceiling */
			__( 'Backup archive completed with %1$d volatile file(s) omitted: %2$d missing, %3$d failed, %4$d skipped (tolerance %5$d). The archive passed integrity checks and remains usable. Open the affected file sample for details.', 'admin-site-enhancements' ),
			$volatile,
			$missing,
			$failed,
			$skipped,
			$ceiling
		);

		$this->logger->log(
			'backup',
			'warning',
			$message,
			$this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$state,
				array(
					'verify_context'    => (string) $context,
					'verify_counters'   => $counter_data,
					'volatile_sample'   => $this->get_capped_volatile_sample_from_counter_data( $counter_data ),
					'volatile_tolerated' => true,
				)
			)
		);
	}

	/**
	 * Current backup type for progress calculations
	 *
	 * @var string
	 */
	private $current_backup_type = '';

	/**
	 * Backup worker lock handle.
	 *
	 * @since 8.7.0
	 *
	 * @var resource|null
	 */
	private $backup_lock_handle = null;

	/**
	 * When true, the catch block skips duplicate failure logging (structured log already emitted).
	 *
	 * @since 8.7.0
	 *
	 * @var bool
	 */
	private $backup_failure_log_suppressed = false;

	/**
	 * Token this chunked-archive worker claimed in backup state.
	 *
	 * Empty when this request is not a chunked append or pack worker. A mismatch with the
	 * on-disk token means a newer worker owns the backup and this one must not fail it.
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private $chunked_worker_token = '';

	/**
	 * Epoch value this worker tried to claim (previous epoch + 1).
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $chunked_worker_epoch_claimed = 0;

	/**
	 * Pack cursor this worker observed when it started. Null when it never entered chunked archive work.
	 *
	 * @since 8.7.0
	 *
	 * @var int|null
	 */
	private $chunked_worker_start_pack_index = null;

	/**
	 * Pack byte offset observed when this chunked worker started.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $chunked_worker_start_pack_offset = 0;

	/**
	 * In-chunk entry cursor observed when this chunked worker started.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $chunked_worker_start_pack_entry = 0;

	/**
	 * Append queue offset observed when this chunked worker started. Null outside chunked append/pack.
	 *
	 * @since 8.7.0
	 *
	 * @var int|null
	 */
	private $chunked_worker_start_append_offset = null;

	/**
	 * Number of recorded chunk files observed when this chunked worker started.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	private $chunked_worker_start_chunks_count = 0;

	/**
	 * Progress weight distribution by backup type
	 *
	 * @var array
	 */
	private $progress_weights = array(
		'full' => array(
			'preparing' => array( 'start' => 0, 'end' => 2 ),
			'files'     => array( 'start' => 2, 'end' => 9 ),
			'database'  => array( 'start' => 9, 'end' => 20 ),
			'archive'   => array( 'start' => 20, 'end' => 90 ),
			'sending'   => array( 'start' => 90, 'end' => 95 ),
			'cleanup'   => array( 'start' => 95, 'end' => 100 ),
		),
		'database' => array(
			'preparing' => array( 'start' => 0, 'end' => 1 ),
			'database'  => array( 'start' => 1, 'end' => 20 ),
			'archive'   => array( 'start' => 20, 'end' => 90 ),
			'sending'   => array( 'start' => 90, 'end' => 95 ),
			'cleanup'   => array( 'start' => 95, 'end' => 100 ),
		),
		'files' => array(
			'preparing' => array( 'start' => 0, 'end' => 2 ),
			'files'     => array( 'start' => 2, 'end' => 20 ),
			'archive'   => array( 'start' => 20, 'end' => 90 ),
			'sending'   => array( 'start' => 90, 'end' => 95 ),
			'cleanup'   => array( 'start' => 95, 'end' => 100 ),
		),
	);

	/**
	 * Calculate progress percentage based on step and sub-progress
	 *
	 * @param string $step        Current step name.
	 * @param float  $sub_percent Sub-progress percentage (0-100) within the step.
	 * @return int Overall progress percentage.
	 */
	private function calculate_progress( $step, $sub_percent = 0 ) {
		$weights = $this->progress_weights[ $this->current_backup_type ] ?? $this->progress_weights['full'];
		
		if ( ! isset( $weights[ $step ] ) ) {
			return 0;
		}

		$start = $weights[ $step ]['start'];
		$end   = $weights[ $step ]['end'];
		$range = $end - $start;

		return (int) round( $start + ( $range * ( $sub_percent / 100 ) ) );
	}

	/**
	 * Process backup
	 *
	 * @param string $backup_id   Backup ID.
	 * @param string $backup_type Backup type (full, database, files).
	 * @param bool   $allow_spawn Whether to spawn follow-up loopback requests for chunked phases.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function process_backup( $backup_id, $backup_type, $allow_spawn = true ) {
		// Store for use in callbacks
		$this->current_backup_id   = $backup_id;
		$this->current_backup_type = $backup_type;

		// Get backup state (transient first, fallback to file-based state).
		$state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $state ) {
			$state = $this->helper->find_backup_state_file( $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			return new WP_Error( 'backup_not_found', __( 'Backup not found.', 'admin-site-enhancements' ) );
		}

		// Initialize paths for cleanup.
		$backup_dir  = isset( $state['backup_dir'] ) ? (string) $state['backup_dir'] : $this->helper->get_backup_directory();
		$temp_dir    = $backup_dir . '/temp_' . $backup_id;
		$backup_path = '';
		$filename    = '';

		// Check if cancelled
		if ( isset( $state['status'] ) && 'cancelled' === $state['status'] ) {
			return new WP_Error( 'backup_cancelled', __( 'Backup was cancelled.', 'admin-site-enhancements' ) );
		}

		if ( isset( $state['status'] ) && 'failed' === (string) $state['status'] ) {
			$message = isset( $state['error'] ) && '' !== (string) $state['error']
				? (string) $state['error']
				: __( 'Backup already failed.', 'admin-site-enhancements' );
			return new WP_Error( 'backup_failed', $message );
		}

		if ( isset( $state['status'] ) && 'completed' === (string) $state['status'] ) {
			return true;
		}

		if ( $this->has_terminal_database_sql_archive_failure( $state ) ) {
			$database_sql_error = $this->get_required_database_sql_archive_error( $backup_type, $state );
			if ( is_wp_error( $database_sql_error ) ) {
				return $database_sql_error;
			}
		}

		// Apply template-based exclusions (if present).
		$included_tables = array();
		if ( isset( $state['included_tables'] ) && is_array( $state['included_tables'] ) ) {
			$included_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $state['included_tables'] ) ) );
		}
		if ( ! empty( $included_tables ) ) {
			$this->db_handler->set_included_tables( $included_tables );
		}

		$excluded_tables = array();
		if ( isset( $state['excluded_tables'] ) && is_array( $state['excluded_tables'] ) ) {
			$excluded_tables = array_values( array_filter( array_map( 'sanitize_text_field', (array) $state['excluded_tables'] ) ) );
		}
		if ( ! empty( $excluded_tables ) ) {
			$this->db_handler->set_excluded_tables( $excluded_tables );
		}

		$included_wp_content_paths = array();
		if ( isset( $state['included_wp_content_paths'] ) && is_array( $state['included_wp_content_paths'] ) ) {
			$included_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $state['included_wp_content_paths'] ) ) );
		}
		if ( ! empty( $included_wp_content_paths ) ) {
			$this->file_handler->set_included_wp_content_paths( $included_wp_content_paths );
		}

		$excluded_wp_content_paths = array();
		if ( isset( $state['excluded_wp_content_paths'] ) && is_array( $state['excluded_wp_content_paths'] ) ) {
			$excluded_wp_content_paths = array_values( array_filter( array_map( 'sanitize_text_field', (array) $state['excluded_wp_content_paths'] ) ) );
		}
		if ( ! empty( $excluded_wp_content_paths ) ) {
			$this->file_handler->set_excluded_wp_content_paths( $excluded_wp_content_paths );
		}

		try {
			// Resume: if a prior request was splitting the completed archive into multipart parts,
			// continue the splitting step without re-running the earlier phases.
			if ( $this->is_resumable_multipart_split_state( $state ) ) {
				$backup_path = isset( $state['backup_path'] ) ? (string) $state['backup_path'] : '';
				$filename    = isset( $state['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $state['filename'] ) : '';
				$temp_dir    = isset( $state['temp_dir'] ) ? (string) $state['temp_dir'] : $temp_dir;

				$final = $this->maybe_handle_multipart_after_archive( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
				if ( false === $final ) {
					// Splitting will continue in subsequent loopback requests.
					return true;
				}

				$sent = $this->maybe_send_backup_to_remote_locations(
					$backup_id,
					$backup_type,
					$backup_dir,
					$temp_dir,
					$final['final_filename'],
					$final['final_size'],
					$allow_spawn
				);
				if ( false === $sent ) {
					return true;
				}

				return $this->finalize_backup_after_archive(
					$backup_id,
					$backup_type,
					$backup_dir,
					$temp_dir,
					$final['final_filename'],
					$final['final_size']
				);
			}

			// Resume: if a prior request already prepared the archive queue, continue the archive step
			// without re-running file scan / DB export. This is critical for chunked archive creation.
			if ( $this->is_resumable_archive_state( $state ) ) {
				return $this->continue_from_archive_phase( $backup_id, $backup_type, $backup_dir, $temp_dir, $state, $allow_spawn );
			}

			// Safety net: never fall through to a fresh files/DB/archive-setup path while the
			// archive step is still in progress (including chunked pack after the queue is done).
			if ( $this->is_in_progress_archive_step( $state ) ) {
				return $this->continue_from_archive_phase( $backup_id, $backup_type, $backup_dir, $temp_dir, $state, $allow_spawn );
			}

			// Resume: if a prior request was sending the completed archive to remote locations,
			// continue the sending step without re-running the earlier phases.
			if ( $this->is_resumable_sending_state( $state ) ) {
				$temp_dir = isset( $state['temp_dir'] ) ? (string) $state['temp_dir'] : $temp_dir;

				$final_filename = isset( $state['sending_final_filename'] ) ? (string) $state['sending_final_filename'] : '';
				$final_size     = isset( $state['sending_final_size'] ) ? (int) $state['sending_final_size'] : 0;
				if ( '' === $final_filename && isset( $state['filename'] ) ) {
					$final_filename = (string) $state['filename'];
				}
				if ( $final_size <= 0 && isset( $state['file_size'] ) ) {
					$final_size = (int) $state['file_size'];
				}

				$sent = $this->maybe_send_backup_to_remote_locations(
					$backup_id,
					$backup_type,
					$backup_dir,
					$temp_dir,
					$final_filename,
					$final_size,
					$allow_spawn
				);
				if ( false === $sent ) {
					return true;
				}

				return $this->finalize_backup_after_archive(
					$backup_id,
					$backup_type,
					$backup_dir,
					$temp_dir,
					$final_filename,
					$final_size
				);
			}

			// Resume: if a prior worker died during the database phase, continue the SQL export
			// from the last persisted DB cursor instead of starting the entire backup over.
			if ( $this->is_resumable_database_state( $state ) ) {
				$temp_dir         = isset( $state['temp_dir'] ) ? (string) $state['temp_dir'] : $temp_dir;
				$backup_path      = isset( $state['backup_path'] ) ? (string) $state['backup_path'] : '';
				$filename         = isset( $state['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $state['filename'] ) : '';
				$files_to_archive = $this->rebuild_files_to_archive_from_state( $backup_type, $state, $temp_dir );
				if ( is_wp_error( $files_to_archive ) ) {
					throw new Exception( $files_to_archive->get_error_message() );
				}

				$db_progress_callback = array( $this, 'database_progress_callback' );
				$db_resume_state      = ( isset( $state['db_cursor'] ) && is_array( $state['db_cursor'] ) ) ? $state['db_cursor'] : array();
				$db_result            = $this->db_handler->export_database( $temp_dir, $db_progress_callback, $db_resume_state );
				if ( is_wp_error( $db_result ) ) {
					throw new Exception( $db_result->get_error_message() );
				}

				$files_to_archive['database.sql'] = $db_result['file_path'];
				$this->complete_database_export_phase( $backup_id, $db_result );
				$sql_precheck = $this->validate_database_sql_ready_for_archive( $backup_id, $backup_type, $db_result['file_path'] );
				if ( is_wp_error( $sql_precheck ) ) {
					$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $sql_precheck, 'archive_precheck' );
					throw new Exception( $sql_precheck->get_error_message() );
				}

				$latest_state = $this->helper->find_backup_state_file( $backup_id );
				if ( false === $latest_state ) {
					$latest_state = get_transient( 'asenha_backup_state_' . $backup_id );
				}
				if ( $this->is_chunked_pack_or_done_phase( $latest_state ) ) {
					return $this->continue_from_archive_phase( $backup_id, $backup_type, $backup_dir, $temp_dir, is_array( $latest_state ) ? $latest_state : $state, $allow_spawn );
				}

				$manifest = $this->create_manifest( $backup_id, $backup_type, $files_to_archive );
				$manifest_file = $temp_dir . '/manifest.json';

				$manifest_written = $this->helper->atomic_write_json_file( $manifest_file, $manifest );
				clearstatcache( true, $manifest_file );
				if ( ! $manifest_written || ! file_exists( $manifest_file ) || (int) filesize( $manifest_file ) <= 0 ) {
					$this->log_manifest_write_failure_diagnostics( $manifest_file, $temp_dir, $backup_id );
					throw new Exception(
						__( 'Failed to write manifest.json. If this persists, check server error logs for details (disk space, permissions, or I/O errors).', 'admin-site-enhancements' )
					);
				}
				$files_to_archive['manifest.json'] = $manifest_file;

				$queue_path    = $temp_dir . '/archive_queue.jsonl';
				$expected_meta = $this->write_archive_queue_file( $queue_path, $files_to_archive );
				$expected_size = ( is_array( $expected_meta ) && isset( $expected_meta['expected_size'] ) )
					? (int) $expected_meta['expected_size']
					: 0;
				$total_files_to_archive = (int) count( $files_to_archive );

				$this->assert_sufficient_disk_space_for_backup_archive( $temp_dir, $backup_dir, $expected_size, $backup_id );

				$this->update_state( $backup_id, array_merge(
					$this->get_fresh_chunked_archive_state_reset(),
					array(
					'current_step'       => 'archive',
					'message'            => __( 'Creating archive', 'admin-site-enhancements' ),
					'progress'           => $this->calculate_progress( 'archive', 0 ),
					'temp_dir'           => $temp_dir,
					'archive_queue_path' => $queue_path,
					'archive_total'      => $total_files_to_archive,
					'archive_offset'     => 0,
					'archive_added_files'   => 0,
					'archive_missing_files' => 0,
					'archive_failed_files'  => 0,
					'archive_skipped_lines' => 0,
					'archive_volatile_sample' => array(),
					'expected_zip_size'  => $expected_size,
					'archive_total_bytes_store'        => ( is_array( $expected_meta ) && isset( $expected_meta['total_bytes_store'] ) ) ? (int) $expected_meta['total_bytes_store'] : 0,
					'archive_total_bytes_compressible' => ( is_array( $expected_meta ) && isset( $expected_meta['total_bytes_compressible'] ) ) ? (int) $expected_meta['total_bytes_compressible'] : 0,
					'archive_processed_bytes_store'        => 0,
					'archive_processed_bytes_compressible' => 0,
					'archive_zip_overhead_base'        => ( is_array( $expected_meta ) && isset( $expected_meta['overhead_base'] ) ) ? (int) $expected_meta['overhead_base'] : 1024,
					'archive_zip_overhead_per_file'    => ( is_array( $expected_meta ) && isset( $expected_meta['overhead_per_file'] ) ) ? (int) $expected_meta['overhead_per_file'] : 100,
					'updated_at'         => time(),
					'archive_resume_attempts' => 0,
					'archive_database_sql_status'          => isset( $sql_precheck['status'] ) ? sanitize_key( (string) $sql_precheck['status'] ) : 'queued',
					'archive_database_sql_queue_line'      => isset( $sql_precheck['queue_line'] ) ? (int) $sql_precheck['queue_line'] : 2,
					'archive_database_sql_export_size'     => isset( $sql_precheck['actual_size'] ) ? (int) $sql_precheck['actual_size'] : 0,
					'archive_database_sql_verify_min_size' => isset( $sql_precheck['verify_min_uncompressed_bytes'] ) ? (int) $sql_precheck['verify_min_uncompressed_bytes'] : 0,
					'archive_database_sql_issue'           => array(),
					'sub_progress'       => array(
						'current'       => 0,
						'total'         => $total_files_to_archive,
						'label'         => 'finalizing',
						'zip_size'      => 0,
						'expected_size' => $expected_size,
					),
					)
				) );

				$archive_done = $this->process_archive_phase_chunked( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
				if ( true !== $archive_done ) {
					return true;
				}
				$final = $this->maybe_handle_multipart_after_archive( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
				if ( false === $final ) {
					return true;
				}

				$sent = $this->maybe_send_backup_to_remote_locations(
					$backup_id,
					$backup_type,
					$backup_dir,
					$temp_dir,
					$final['final_filename'],
					$final['final_size'],
					$allow_spawn
				);
				if ( false === $sent ) {
					return true;
				}

				return $this->finalize_backup_after_archive(
					$backup_id,
					$backup_type,
					$backup_dir,
					$temp_dir,
					$final['final_filename'],
					$final['final_size']
				);
			}

			// Update state to running - preparing phase
			$this->update_state( $backup_id, array(
				'status'       => 'running',
				'current_step' => 'preparing',
				'message'      => __( 'Preparing backup', 'admin-site-enhancements' ),
				'progress'     => $this->calculate_progress( 'preparing', 0 ),
				'sub_progress' => array(
					'current' => 0,
					'total'   => 0,
					'label'   => 'starting',
				),
			) );

			// Check for cancellation before starting
			if ( $this->is_cancelled( $backup_id ) ) {
				throw new Exception( 'BACKUP_CANCELLED' );
			}

			// Create backup directory
			$result = $this->helper->create_backup_directory();
			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			$current_state_for_filename = get_transient( 'asenha_backup_state_' . $backup_id );
			if ( false === $current_state_for_filename ) {
				$current_state_for_filename = $this->helper->find_backup_state_file( $backup_id );
			}
			$backup_method_for_filename = ( is_array( $current_state_for_filename ) && ! empty( $current_state_for_filename['backup_method'] ) )
				? sanitize_key( (string) $current_state_for_filename['backup_method'] )
				: 'baseline';
			if ( ! in_array( $backup_method_for_filename, array( 'baseline', 'incremental' ), true ) ) {
				$backup_method_for_filename = 'baseline';
			}

			$filename    = $this->helper->generate_backup_filename( $backup_type, $backup_method_for_filename );
			$backup_path = $backup_dir . '/' . $filename;

			// Store backup path in state for cleanup reference
			// Also set baseline chain metadata once the filename is known.
			$baseline_meta = array();
			if ( 'baseline' === $backup_method_for_filename ) {
				$baseline_meta = array(
					'base_filename'   => $filename,
					'parent_filename' => '',
					'sequence'        => 0,
				);
				if ( empty( $current_state_for_filename['chain_id'] ) ) {
					$baseline_meta['chain_id'] = wp_generate_uuid4();
				}
			}

			$this->update_state( $backup_id, array_merge(
				array(
				'backup_path' => $backup_path,
				'filename'    => $filename,
				'temp_dir'    => $temp_dir,
				),
				$baseline_meta
			) );

			// Create temp directory for backup files
			if ( ! wp_mkdir_p( $temp_dir ) ) {
				throw new Exception( __( 'Failed to create temporary directory.', 'admin-site-enhancements' ) );
			}

			// Update preparing progress to complete
			$this->update_state( $backup_id, array(
				'progress'     => $this->calculate_progress( 'preparing', 100 ),
				'sub_progress' => array(
					'current' => 1,
					'total'   => 1,
					'label'   => 'done',
				),
			) );

			$files_to_archive = array();

			// Check for cancellation before files backup
			if ( $this->is_cancelled( $backup_id ) ) {
				throw new Exception( 'BACKUP_CANCELLED' );
			}

			// Files backup
			if ( in_array( $backup_type, array( 'full', 'files' ), true ) ) {
				$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
				if ( false === $current_state ) {
					$current_state = $this->helper->find_backup_state_file( $backup_id );
				}
				$backup_method = ( is_array( $current_state ) && ! empty( $current_state['backup_method'] ) ) ? sanitize_key( (string) $current_state['backup_method'] ) : 'baseline';
				if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
					$backup_method = 'baseline';
				}

				$this->update_state( $backup_id, array(
					'current_step' => 'files',
					'message'      => __( 'Collecting files', 'admin-site-enhancements' ),
					'progress'     => $this->calculate_progress( 'files', 0 ),
					'sub_progress' => array(
						'current' => 0,
						'total'   => 0,
						'label'   => 'starting',
					),
				) );

				// Create progress callback for file collection
				$files_progress_callback = array( $this, 'files_progress_callback' );

				// Get list of files to backup (returns array with 'files' and 'total_size').
				// For incremental backups we also need mtime metadata for delta computation.
				$files_result = $this->file_handler->get_files_list(
					WP_CONTENT_DIR,
					$files_progress_callback,
					array( 'include_meta' => true )
				);

				if ( is_wp_error( $files_result ) ) {
					throw new Exception( $files_result->get_error_message() );
				}

				$wp_content_files = $files_result['files'];
				$files_size       = $files_result['total_size'];
				$wp_content_files_meta = isset( $files_result['files_meta'] ) && is_array( $files_result['files_meta'] ) ? $files_result['files_meta'] : array();

				// Create wp-content folder in temp
				$temp_wp_content = $temp_dir . '/wp-content';
				wp_mkdir_p( $temp_wp_content );

				$total_files = count( $wp_content_files );

				// Get existing completed_stats to preserve previously stored stats (e.g. DB stats, when present)
				$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
				if ( false === $current_state ) {
					$current_state = $this->helper->find_backup_state_file( $backup_id );
				}
				$completed_stats  = isset( $current_state['completed_stats'] ) ? $current_state['completed_stats'] : array();
				$completed_stats['files'] = array(
					'total_files' => $total_files,
					'files_size'  => $files_size,
				);

				// Persist a wp-content snapshot index sidecar for incremental chaining.
				$snapshot_basename = 'wp-content-snapshot_' . sanitize_file_name( (string) $backup_id ) . '.jsonl';
				$snapshot_path     = trailingslashit( $backup_dir ) . $snapshot_basename;

				// Baseline vs incremental behavior:
				// - baseline: archive all scanned files
				// - incremental: archive only changed files and include a deletion manifest
				if ( 'incremental' === $backup_method ) {
					$parent_snapshot_path = ( is_array( $current_state ) && ! empty( $current_state['parent_snapshot_path'] ) ) ? (string) $current_state['parent_snapshot_path'] : '';

					$delta = $this->file_handler->compute_wp_content_delta_against_snapshot(
						WP_CONTENT_DIR,
						$wp_content_files,
						$wp_content_files_meta,
						$parent_snapshot_path,
						$snapshot_path
					);
					if ( is_wp_error( $delta ) ) {
						throw new Exception( $delta->get_error_message() );
					}

					$deleted_paths = isset( $delta['deleted_paths'] ) && is_array( $delta['deleted_paths'] ) ? $delta['deleted_paths'] : array();
					$delta_stats   = isset( $delta['delta_stats'] ) && is_array( $delta['delta_stats'] ) ? $delta['delta_stats'] : array();

					$deleted_manifest_path = $temp_dir . '/deleted_files.json';
					$deleted_json = wp_json_encode( array_values( $deleted_paths ), JSON_PRETTY_PRINT );
					if ( false === $deleted_json ) {
						$deleted_json = '[]';
					}
					file_put_contents( $deleted_manifest_path, $deleted_json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

					// Add changed files only.
					$changed_files = isset( $delta['changed_files'] ) && is_array( $delta['changed_files'] ) ? $delta['changed_files'] : array();
					foreach ( $changed_files as $relative_path => $abs_path ) {
						$files_to_archive[ (string) $relative_path ] = (string) $abs_path;
					}
					// Add deletion manifest.
					$files_to_archive['deleted_files.json'] = $deleted_manifest_path;

					// Enrich completed_stats with delta stats for UI summaries.
					$completed_stats['files']['delta_stats'] = array(
						'changed_files' => isset( $delta_stats['changed_files'] ) ? (int) $delta_stats['changed_files'] : 0,
						'changed_bytes' => isset( $delta_stats['changed_bytes'] ) ? (int) $delta_stats['changed_bytes'] : 0,
						'deleted_files' => isset( $delta_stats['deleted_files'] ) ? (int) $delta_stats['deleted_files'] : 0,
						'deleted_bytes' => isset( $delta_stats['deleted_bytes'] ) ? (int) $delta_stats['deleted_bytes'] : 0,
					);

					$this->update_state( $backup_id, array(
						'message'      => __( 'Scanning files', 'admin-site-enhancements' ),
						'progress'     => $this->calculate_progress( 'files', 100 ),
						'wp_content_snapshot' => $snapshot_basename,
						'wp_content_snapshot_path' => $snapshot_path,
						'sub_progress' => array(
							'current'     => $total_files,
							'total'       => $total_files,
							'label'       => 'collected',
							'total_files' => $total_files,
							'files_size'  => $files_size,
						),
						'completed_stats' => $completed_stats,
					) );
				} else {
					$snapshot_stats = $this->file_handler->write_wp_content_snapshot_index_jsonl(
						WP_CONTENT_DIR,
						$wp_content_files,
						$wp_content_files_meta,
						$snapshot_path
					);
					if ( is_wp_error( $snapshot_stats ) ) {
						throw new Exception( $snapshot_stats->get_error_message() );
					}

					$this->update_state( $backup_id, array(
						'message'      => __( 'Scanning files', 'admin-site-enhancements' ),
						'progress'     => $this->calculate_progress( 'files', 100 ),
						'wp_content_snapshot' => $snapshot_basename,
						'wp_content_snapshot_path' => $snapshot_path,
						'sub_progress' => array(
							'current'     => $total_files,
							'total'       => $total_files,
							'label'       => 'collected',
							'total_files' => $total_files,
							'files_size'  => $files_size,
						),
						// Store completed stats - preserving database stats and adding files stats
						'completed_stats' => $completed_stats,
					) );

					// Add all files to archive list.
					foreach ( $wp_content_files as $file ) {
						$relative_path = 'wp-content' . str_replace( WP_CONTENT_DIR, '', $file );
						$files_to_archive[ $relative_path ] = $file;
					}
				}
			}

			if ( in_array( $backup_type, array( 'full', 'files' ), true ) ) {
				$files_queue_path = $temp_dir . '/files_to_archive.jsonl';
				$queue_written    = $this->write_files_to_archive_queue_file( $files_queue_path, $files_to_archive );
				if ( is_wp_error( $queue_written ) ) {
					throw new Exception( $queue_written->get_error_message() );
				}

				$this->update_state( $backup_id, array(
					'files_queue_path' => $files_queue_path,
				) );
			}

			// Check for cancellation before database backup
			if ( $this->is_cancelled( $backup_id ) ) {
				throw new Exception( 'BACKUP_CANCELLED' );
			}

			// Database backup
			if ( in_array( $backup_type, array( 'full', 'database' ), true ) ) {
				$this->update_state( $backup_id, array(
					'current_step' => 'database',
					'message'      => __( 'Exporting database', 'admin-site-enhancements' ),
					'progress'     => $this->calculate_progress( 'database', 0 ),
					'updated_at'   => time(),
					'heartbeat_at' => time(),
					'db_cursor'    => array(),
					'db_resume_attempts' => 0,
					'db_last_stall_cursor' => '',
					'sub_progress' => array(
						'current' => 0,
						'total'   => 0,
						'label'   => 'starting',
					),
				) );

				// Create progress callback for database export
				$db_progress_callback = array( $this, 'database_progress_callback' );

				$db_result = $this->db_handler->export_database( $temp_dir, $db_progress_callback );
				if ( is_wp_error( $db_result ) ) {
					throw new Exception( $db_result->get_error_message() );
				}
				$files_to_archive['database.sql'] = $db_result['file_path'];
				$this->complete_database_export_phase( $backup_id, $db_result );
				$sql_precheck = $this->validate_database_sql_ready_for_archive( $backup_id, $backup_type, $db_result['file_path'] );
				if ( is_wp_error( $sql_precheck ) ) {
					$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $sql_precheck, 'archive_precheck' );
					throw new Exception( $sql_precheck->get_error_message() );
				}
			}

			// Check for cancellation before archive creation
			if ( $this->is_cancelled( $backup_id ) ) {
				throw new Exception( 'BACKUP_CANCELLED' );
			}

			$latest_state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $latest_state ) {
				$latest_state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			if ( $this->is_chunked_pack_or_done_phase( $latest_state ) ) {
				return $this->continue_from_archive_phase( $backup_id, $backup_type, $backup_dir, $temp_dir, is_array( $latest_state ) ? $latest_state : $state, $allow_spawn );
			}

			// Create manifest file (atomic write via helper: temp + rename + size verify).
			$manifest = $this->create_manifest( $backup_id, $backup_type, $files_to_archive );
			$manifest_file = $temp_dir . '/manifest.json';

			$manifest_written = $this->helper->atomic_write_json_file( $manifest_file, $manifest );
			clearstatcache( true, $manifest_file );
			if ( ! $manifest_written || ! file_exists( $manifest_file ) || (int) filesize( $manifest_file ) <= 0 ) {
				$this->log_manifest_write_failure_diagnostics( $manifest_file, $temp_dir, $backup_id );
				throw new Exception(
					__( 'Failed to write manifest.json. If this persists, check server error logs for details (disk space, permissions, or I/O errors).', 'admin-site-enhancements' )
				);
			}
			$files_to_archive['manifest.json'] = $manifest_file;

			// Prepare a resumable archive queue on disk so ZIP creation can continue across
			// multiple short loopback requests (survives hard PHP timeouts on low-resource hosts).
			$queue_path    = $temp_dir . '/archive_queue.jsonl';
			$expected_meta = $this->write_archive_queue_file( $queue_path, $files_to_archive );
			$expected_size = ( is_array( $expected_meta ) && isset( $expected_meta['expected_size'] ) )
				? (int) $expected_meta['expected_size']
				: 0;
			$total_files_to_archive = (int) count( $files_to_archive );

			$this->assert_sufficient_disk_space_for_backup_archive( $temp_dir, $backup_dir, $expected_size, $backup_id );

			$this->update_state( $backup_id, array_merge(
				$this->get_fresh_chunked_archive_state_reset(),
				array(
				'current_step'       => 'archive',
				'message'            => __( 'Creating archive', 'admin-site-enhancements' ),
				'progress'           => $this->calculate_progress( 'archive', 0 ),
				'temp_dir'           => $temp_dir,
				'archive_queue_path' => $queue_path,
				'archive_total'      => $total_files_to_archive,
				'archive_offset'     => 0,
				'archive_added_files'   => 0,
				'archive_missing_files' => 0,
				'archive_failed_files'  => 0,
				'archive_skipped_lines' => 0,
				'archive_volatile_sample' => array(),
				'expected_zip_size'  => $expected_size,
				// Bytes breakdown for dynamic expected size estimation (updated during archiving).
				'archive_total_bytes_store'        => ( is_array( $expected_meta ) && isset( $expected_meta['total_bytes_store'] ) ) ? (int) $expected_meta['total_bytes_store'] : 0,
				'archive_total_bytes_compressible' => ( is_array( $expected_meta ) && isset( $expected_meta['total_bytes_compressible'] ) ) ? (int) $expected_meta['total_bytes_compressible'] : 0,
				'archive_processed_bytes_store'        => 0,
				'archive_processed_bytes_compressible' => 0,
				'archive_zip_overhead_base'        => ( is_array( $expected_meta ) && isset( $expected_meta['overhead_base'] ) ) ? (int) $expected_meta['overhead_base'] : 1024,
				'archive_zip_overhead_per_file'    => ( is_array( $expected_meta ) && isset( $expected_meta['overhead_per_file'] ) ) ? (int) $expected_meta['overhead_per_file'] : 100,
				'updated_at'         => time(),
				'archive_resume_attempts' => 0,
				'archive_database_sql_status'          => isset( $sql_precheck['status'] ) ? sanitize_key( (string) $sql_precheck['status'] ) : ( $this->backup_type_requires_database_archive_entry( $backup_type ) ? 'queued' : 'not_required' ),
				'archive_database_sql_queue_line'      => isset( $sql_precheck['queue_line'] ) ? (int) $sql_precheck['queue_line'] : ( $this->backup_type_requires_database_archive_entry( $backup_type ) ? 2 : 0 ),
				'archive_database_sql_export_size'     => isset( $sql_precheck['actual_size'] ) ? (int) $sql_precheck['actual_size'] : 0,
				'archive_database_sql_verify_min_size' => isset( $sql_precheck['verify_min_uncompressed_bytes'] ) ? (int) $sql_precheck['verify_min_uncompressed_bytes'] : 0,
				'archive_database_sql_issue'           => array(),
				'sub_progress'       => array(
					'current'       => 0,
					'total'         => $total_files_to_archive,
					'label'         => 'finalizing',
					'zip_size'      => 0,
					'expected_size' => $expected_size,
				),
				)
			) );

			$archive_done = $this->process_archive_phase_chunked( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
			if ( true !== $archive_done ) {
				// Archive will continue in subsequent loopback requests.
				return true;
			}
			$final = $this->maybe_handle_multipart_after_archive( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
			if ( false === $final ) {
				// Splitting will continue in subsequent loopback requests.
				return true;
			}

			$sent = $this->maybe_send_backup_to_remote_locations(
				$backup_id,
				$backup_type,
				$backup_dir,
				$temp_dir,
				$final['final_filename'],
				$final['final_size'],
				$allow_spawn
			);
			if ( false === $sent ) {
				return true;
			}

			return $this->finalize_backup_after_archive(
				$backup_id,
				$backup_type,
				$backup_dir,
				$temp_dir,
				$final['final_filename'],
				$final['final_size']
			);

		} catch ( Throwable $e ) {
			// Best-effort: remove any stored operation secret for this backup.
			$this->helper->delete_operation_secret( $backup_id, $backup_dir );
			$database_sql_temp_diag = $this->get_database_sql_temp_file_diagnostics( $state, $temp_dir );

			// Check if this was a cancellation
			if ( 'BACKUP_CANCELLED' === $e->getMessage() || $this->is_cancelled( $backup_id ) ) {
				// Always cleanup temp directory if it exists
				if ( is_dir( $temp_dir ) ) {
					$this->file_handler->delete_directory( $temp_dir );
				}

				// Always cleanup partial ZIP file if it exists
				if ( ! empty( $backup_path ) && file_exists( $backup_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $backup_path );
				}

				// Best-effort: remove any leftover backup worker lock file.
				$this->helper->delete_backup_lock_file( $backup_id, $backup_dir );

				// Update state to cancelled with cleanup_complete flag
				// This signals to the polling JavaScript that cleanup is done
				$this->update_state( $backup_id, array(
					'status'           => 'cancelled',
					'current_step'     => 'cancelled',
					'message'          => __( 'Backup cancelled by user.', 'admin-site-enhancements' ),
					'cleanup_complete' => true,
					'sub_progress'     => array(
						'current' => 0,
						'total'   => 0,
						'label'   => 'cancelled',
					),
				) );

				// Log cancellation
				$this->logger->log(
					'backup',
					'cancelled',
					__( 'Backup cancelled by user', 'admin-site-enhancements' ),
					$this->get_backup_log_details( $backup_id, $backup_type )
				);

				return new WP_Error( 'backup_cancelled', __( 'Backup was cancelled.', 'admin-site-enhancements' ) );
			}

			// A stale chunked worker must not mark the backup failed or delete the temp directory
			// another worker is still merging. The lock check also covers a successor that
			// already holds backup_lock_<id>.lock.
			if ( $this->is_stale_chunked_archive_worker( $backup_id, $backup_dir ) ) {
				$stale_state = $this->read_authoritative_backup_state( $backup_id );
				$this->logger->log(
					'backup',
					'warning',
					__( 'A backup worker stopped because another worker already moved past its archive cursor.', 'admin-site-enhancements' ),
					$this->get_backup_log_details(
						$backup_id,
						$backup_type,
						$stale_state,
						array(
							'worker_error'              => $e->getMessage(),
							'worker_pack_chunk_index'   => $this->chunked_worker_start_pack_index,
							'worker_pack_offset'        => $this->chunked_worker_start_pack_offset,
							'saved_pack_chunk_index'    => isset( $stale_state['archive_pack_chunk_index'] ) ? (int) $stale_state['archive_pack_chunk_index'] : 0,
							'saved_pack_offset'         => isset( $stale_state['archive_pack_offset'] ) ? (int) $stale_state['archive_pack_offset'] : 0,
							'saved_archive_offset'      => isset( $stale_state['archive_offset'] ) ? (int) $stale_state['archive_offset'] : 0,
						)
					)
				);
				if ( null !== $this->backup_lock_handle ) {
					$this->release_backup_lock();
				}
				return true;
			}

			// Handle other errors
			$failed_state_updates = array(
				'status'       => 'failed',
				'current_step' => 'error',
				'message'      => $e->getMessage(),
				'error'        => $e->getMessage(),
				'sub_progress' => array(
					'current' => 0,
					'total'   => 0,
					'label'   => 'error',
				),
			);
			if ( ! empty( $database_sql_temp_diag ) ) {
				$failed_state_updates['archive_database_sql_temp_file_diagnostics'] = $database_sql_temp_diag;
			}
			$this->update_state( $backup_id, $failed_state_updates );

			// Always cleanup temp directory if it exists
			if ( is_dir( $temp_dir ) ) {
				$this->file_handler->delete_directory( $temp_dir );
			}

			// Always cleanup partial ZIP file if it exists
			if ( ! empty( $backup_path ) && file_exists( $backup_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				// Safety-first: if we already reached the remote sending phase, never delete the local archive on error.
				$state_for_cleanup = $this->helper->find_backup_state_file( $backup_id );
				if ( false === $state_for_cleanup ) {
					$state_for_cleanup = get_transient( 'asenha_backup_state_' . $backup_id );
				}
				$step_for_cleanup = ( is_array( $state_for_cleanup ) && isset( $state_for_cleanup['current_step'] ) ) ? (string) $state_for_cleanup['current_step'] : '';
				$sending_status   = ( is_array( $state_for_cleanup ) && isset( $state_for_cleanup['sending_status'] ) ) ? (string) $state_for_cleanup['sending_status'] : '';

				if ( 'sending' !== $step_for_cleanup && 'sending' !== $sending_status ) {
					wp_delete_file( $backup_path );
				}
			}

			// Best-effort: remove any leftover backup worker lock file.
			$this->helper->delete_backup_lock_file( $backup_id, $backup_dir );
			if ( null !== $this->backup_lock_handle ) {
				$this->release_backup_lock();
			}

			$failed_state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $failed_state ) {
				$failed_state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			do_action(
				'asenha_site_backup_policy_backup_failed',
				$backup_id,
				is_array( $failed_state ) ? $failed_state : array(),
				'backup_runtime_exception'
			);

			// Log failure (skipped when a structured failure log was already written, e.g. passphrase diagnostics).
			if ( ! $this->backup_failure_log_suppressed ) {
				$this->logger->log(
					'backup',
					'failed',
					$e->getMessage(),
					$this->get_backup_log_details(
						$backup_id,
						$backup_type,
						is_array( $failed_state ) ? $failed_state : array()
					)
				);
			}
			$this->backup_failure_log_suppressed = false;

			return new WP_Error( 'backup_failed', $e->getMessage() );
		}
	}

	/**
	 * Determine whether we can resume a previously started archive phase.
	 *
	 * Append (single or chunked) remains resumable only while the file queue is unfinished.
	 * Chunked pack/done stay resumable after `archive_offset >= archive_total` so a later
	 * worker can merge chunks or continue post-archive steps instead of restarting files/DB.
	 *
	 * @since 8.7.0
	 *
	 * @param array $state Backup state.
	 * @return bool
	 */
	private function is_resumable_archive_state( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		if ( $this->has_terminal_database_sql_archive_failure( $state ) ) {
			return false;
		}
		// Do not resume archive creation when we are in multipart splitting phase.
		if ( ! empty( $state['multipart_status'] ) && 'splitting' === (string) $state['multipart_status'] ) {
			return false;
		}
		if ( empty( $state['backup_path'] ) || empty( $state['archive_total'] ) ) {
			return false;
		}
		if ( empty( $state['temp_dir'] ) || ! is_string( $state['temp_dir'] ) ) {
			return false;
		}
		if ( empty( $state['current_step'] ) || 'archive' !== $state['current_step'] ) {
			return false;
		}
		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		if ( ! in_array( $status, array( 'starting', 'running' ), true ) ) {
			return false;
		}

		$temp_dir = (string) $state['temp_dir'];
		if ( ! is_dir( $temp_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			return false;
		}

		$archive_layout = isset( $state['archive_layout'] ) ? (string) $state['archive_layout'] : '';
		$phase          = isset( $state['archive_chunked_phase'] ) ? (string) $state['archive_chunked_phase'] : '';

		if ( 'chunked' === $archive_layout && 'done' === $phase ) {
			return true;
		}

		if ( 'chunked' === $archive_layout && 'pack' === $phase ) {
			$chunks_files = isset( $state['archive_chunks_files'] ) && is_array( $state['archive_chunks_files'] )
				? array_values( $state['archive_chunks_files'] )
				: array();
			$cdh_path = isset( $state['archive_pack_cdh_path'] ) ? trim( (string) $state['archive_pack_cdh_path'] ) : '';
			return ( ! empty( $chunks_files ) && '' !== $cdh_path );
		}

		if ( empty( $state['archive_queue_path'] ) ) {
			return false;
		}

		$archive_offset = isset( $state['archive_offset'] ) ? (int) $state['archive_offset'] : 0;
		$archive_total  = isset( $state['archive_total'] ) ? (int) $state['archive_total'] : 0;
		if ( $archive_total <= 0 || $archive_offset >= $archive_total ) {
			return false;
		}
		$queue_path = (string) $state['archive_queue_path'];
		return file_exists( $queue_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
	}

	/**
	 * Whether backup state is still in the archive step (any layout/phase).
	 *
	 * Used as a fail-closed safety net so a worker never restarts files/DB while
	 * archive creation, pack, or post-pack finalization is in progress.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state Backup state.
	 * @return bool
	 */
	private function is_in_progress_archive_step( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		if ( $this->has_terminal_database_sql_archive_failure( $state ) ) {
			return false;
		}
		if ( ! empty( $state['multipart_status'] ) && 'splitting' === (string) $state['multipart_status'] ) {
			return false;
		}
		if ( empty( $state['current_step'] ) || 'archive' !== (string) $state['current_step'] ) {
			return false;
		}
		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		return in_array( $status, array( 'starting', 'running' ), true );
	}

	/**
	 * Whether the backup is in the chunked pack or post-pack done phase.
	 *
	 * @since 8.7.0
	 *
	 * @param array|bool $state Backup state.
	 * @return bool
	 */
	private function is_chunked_pack_or_done_phase( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		$layout = isset( $state['archive_layout'] ) ? (string) $state['archive_layout'] : '';
		$phase  = isset( $state['archive_chunked_phase'] ) ? (string) $state['archive_chunked_phase'] : '';
		return ( 'chunked' === $layout && in_array( $phase, array( 'pack', 'done' ), true ) );
	}

	/**
	 * Chunked pack/chunk keys to clear when truly starting a new archive queue.
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,mixed>
	 */
	private function get_fresh_chunked_archive_state_reset() {
		return array(
			'archive_chunked_phase'             => 'append',
			'archive_chunks_dir'                => '',
			'archive_chunks_files'              => array(),
			'archive_chunks_index'              => 1,
			'archive_chunks_total_size'         => 0,
			'archive_pack_chunk_index'          => 0,
			'archive_pack_offset'               => 0,
			'archive_pack_entry_in_chunk_index' => 0,
			'archive_pack_cdh_path'             => '',
			'archive_pack_entries_count'        => 0,
			'archive_pack_cdh_size'             => 0,
			'archive_database_sql_added'        => false,
		);
	}

	/**
	 * Continue an in-progress archive phase and run post-archive steps.
	 *
	 * @since 8.7.0
	 *
	 * @param string     $backup_id
	 * @param string     $backup_type
	 * @param string     $backup_dir
	 * @param string     $temp_dir     Fallback temp dir.
	 * @param array|bool $state        Backup state snapshot.
	 * @param bool       $allow_spawn
	 * @return bool True when this worker should exit (work finished or handed off).
	 * @throws Exception On unrecoverable errors.
	 */
	private function continue_from_archive_phase( $backup_id, $backup_type, $backup_dir, $temp_dir, $state, $allow_spawn ) {
		$fresh = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $fresh ) {
			$fresh = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( is_array( $fresh ) ) {
			$state = $fresh;
		}
		$state = is_array( $state ) ? $state : array();

		$backup_path = isset( $state['backup_path'] ) ? (string) $state['backup_path'] : '';
		$filename    = isset( $state['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $state['filename'] ) : '';
		if ( isset( $state['temp_dir'] ) && is_string( $state['temp_dir'] ) && '' !== $state['temp_dir'] ) {
			$temp_dir = (string) $state['temp_dir'];
		}

		$archive_done = $this->process_archive_phase_chunked( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
		if ( true !== $archive_done ) {
			return true;
		}

		$final = $this->maybe_handle_multipart_after_archive( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn );
		if ( false === $final ) {
			return true;
		}

		$sent = $this->maybe_send_backup_to_remote_locations(
			$backup_id,
			$backup_type,
			$backup_dir,
			$temp_dir,
			$final['final_filename'],
			$final['final_size'],
			$allow_spawn
		);
		if ( false === $sent ) {
			return true;
		}

		return $this->finalize_backup_after_archive(
			$backup_id,
			$backup_type,
			$backup_dir,
			$temp_dir,
			$final['final_filename'],
			$final['final_size']
		);
	}

	/**
	 * If SQL archive status is still queued, confirm database.sql from the merged ZIP.
	 *
	 * @since 8.7.0
	 *
	 * @param string     $backup_id   Backup ID.
	 * @param string     $backup_path Absolute archive path.
	 * @param string     $backup_type Backup type.
	 * @param array|bool $state       Backup state snapshot.
	 * @return array<string,mixed>
	 */
	private function maybe_confirm_queued_database_sql_from_archive( $backup_id, $backup_path, $backup_type, $state ) {
		$state = is_array( $state ) ? $state : array();
		if ( ! $this->backup_type_requires_database_archive_entry( $backup_type ) ) {
			return $state;
		}

		$status = isset( $state['archive_database_sql_status'] ) ? sanitize_key( (string) $state['archive_database_sql_status'] ) : '';
		if ( in_array( $status, array( 'archived', 'not_required', 'missing', 'failed', 'skipped' ), true ) ) {
			return $state;
		}

		$backup_path = (string) $backup_path;
		if ( '' === $backup_path || ! file_exists( $backup_path ) || ! class_exists( 'ZipArchive' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return $state;
		}

		$zip    = new ZipArchive();
		$opened = $zip->open( $backup_path, ZipArchive::CHECKCONS );
		if ( true !== $opened ) {
			return $state;
		}

		$database_index = $zip->locateName( 'database.sql' );
		$uncompressed   = 0;
		if ( false !== $database_index ) {
			$db_stat      = $zip->statIndex( $database_index );
			$uncompressed = ( is_array( $db_stat ) && isset( $db_stat['size'] ) ) ? (int) $db_stat['size'] : 0;
		}
		$zip->close();

		if ( false === $database_index ) {
			return $state;
		}

		$min_sql = $this->helper->get_min_database_sql_uncompressed_bytes_for_verify( $state );
		if ( $min_sql > 0 && $uncompressed < $min_sql ) {
			return $state;
		}

		$updates = array(
			'archive_database_sql_status' => 'archived',
			'archive_database_sql_issue'  => array(),
			'archive_database_sql_added'  => true,
		);
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( '' !== $backup_id ) {
			$this->update_state( $backup_id, $updates );
		}

		return array_merge( $state, $updates );
	}

	/**
	 * Determine whether we can resume a previously started database export phase.
	 *
	 * @since 8.7.0
	 *
	 * @param array $state Backup state.
	 * @return bool
	 */
	private function is_resumable_database_state( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		if ( $this->has_terminal_database_sql_archive_failure( $state ) ) {
			return false;
		}

		if ( empty( $state['current_step'] ) || 'database' !== (string) $state['current_step'] ) {
			return false;
		}

		if ( empty( $state['temp_dir'] ) || ! is_string( $state['temp_dir'] ) ) {
			return false;
		}

		return is_dir( (string) $state['temp_dir'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
	}

	/**
	 * Persist the files-to-archive mapping so later phases can resume safely.
	 *
	 * @since 8.7.0
	 *
	 * @param string $queue_path        Absolute JSONL path.
	 * @param array  $files_to_archive  Map of archive relative path => absolute path.
	 * @return true|WP_Error
	 */
	private function write_files_to_archive_queue_file( $queue_path, $files_to_archive ) {
		$queue_path       = (string) $queue_path;
		$files_to_archive = is_array( $files_to_archive ) ? $files_to_archive : array();

		if ( '' === $queue_path ) {
			return new WP_Error( 'files_queue_invalid_path', __( 'Invalid files queue path.', 'admin-site-enhancements' ) );
		}

		$parent = dirname( $queue_path );
		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return new WP_Error( 'files_queue_parent_missing', __( 'Failed to create the files queue directory.', 'admin-site-enhancements' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'wb' );
		if ( false === $handle ) {
			return new WP_Error( 'files_queue_open_failed', __( 'Failed to write the files queue.', 'admin-site-enhancements' ) );
		}

		try {
			foreach ( $files_to_archive as $archive_rel_path => $absolute_path ) {
				$archive_rel_path = str_replace( '\\', '/', ltrim( (string) $archive_rel_path, '/' ) );
				$absolute_path    = (string) $absolute_path;
				if ( '' === $archive_rel_path || '' === $absolute_path ) {
					continue;
				}

				$line = wp_json_encode( array( $archive_rel_path, $absolute_path ) );
				if ( false === $line ) {
					continue;
				}

				fwrite( $handle, $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return true;
	}

	/**
	 * Read a persisted files-to-archive mapping from JSONL.
	 *
	 * @since 8.7.0
	 *
	 * @param string $queue_path Absolute JSONL path.
	 * @return array|WP_Error
	 */
	private function read_files_to_archive_queue_file( $queue_path ) {
		$queue_path = (string) $queue_path;
		if ( '' === $queue_path || ! file_exists( $queue_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'files_queue_missing', __( 'Files queue not found.', 'admin-site-enhancements' ) );
		}

		$files_to_archive = array();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'files_queue_read_failed', __( 'Failed to read the files queue.', 'admin-site-enhancements' ) );
		}

		try {
			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
				$line = fgets( $handle );
				if ( false === $line ) {
					break;
				}

				$line = trim( (string) $line );
				if ( '' === $line ) {
					continue;
				}

				$entry = json_decode( $line, true );
				if ( ! is_array( $entry ) || count( $entry ) < 2 ) {
					continue;
				}

				$archive_rel_path = isset( $entry[0] ) ? str_replace( '\\', '/', ltrim( (string) $entry[0], '/' ) ) : '';
				$absolute_path    = isset( $entry[1] ) ? (string) $entry[1] : '';
				if ( '' === $archive_rel_path || '' === $absolute_path ) {
					continue;
				}

				$files_to_archive[ $archive_rel_path ] = $absolute_path;
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $files_to_archive;
	}

	/**
	 * Rebuild the file archive list for a resumed backup run.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_type Backup type.
	 * @param array  $state       Backup state.
	 * @param string $temp_dir    Backup temp directory.
	 * @return array|WP_Error
	 */
	private function rebuild_files_to_archive_from_state( $backup_type, $state, $temp_dir ) {
		$backup_type = sanitize_key( (string) $backup_type );
		$state       = is_array( $state ) ? $state : array();
		$temp_dir    = (string) $temp_dir;

		if ( ! in_array( $backup_type, array( 'full', 'files' ), true ) ) {
			return array();
		}

		$queue_path = isset( $state['files_queue_path'] ) ? (string) $state['files_queue_path'] : '';
		if ( '' !== $queue_path && file_exists( $queue_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return $this->read_files_to_archive_queue_file( $queue_path );
		}

		// Best-effort fallback for older in-flight baseline backups started before the queue file existed.
		$backup_method = isset( $state['backup_method'] ) ? sanitize_key( (string) $state['backup_method'] ) : 'baseline';
		if ( 'baseline' === $backup_method && ! empty( $state['wp_content_snapshot_path'] ) ) {
			$snapshot = $this->file_handler->read_wp_content_snapshot_index_jsonl( (string) $state['wp_content_snapshot_path'] );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}

			$files_to_archive = array();
			$snapshot_files   = isset( $snapshot['files'] ) && is_array( $snapshot['files'] ) ? $snapshot['files'] : array();
			foreach ( array_keys( $snapshot_files ) as $relative_path ) {
				$relative_path = str_replace( '\\', '/', ltrim( (string) $relative_path, '/' ) );
				if ( '' === $relative_path ) {
					continue;
				}

				$absolute_path = wp_normalize_path( trailingslashit( WP_CONTENT_DIR ) . $relative_path );
				$files_to_archive[ 'wp-content/' . $relative_path ] = $absolute_path;
			}

			return $files_to_archive;
		}

		// Incremental backups need the exact changed-file queue; guessing would corrupt the archive contents.
		return new WP_Error(
			'files_queue_unavailable',
			__( 'The backup cannot resume because the persisted files queue is missing. Please start a new backup.', 'admin-site-enhancements' )
		);
	}

	/**
	 * Persist the final database export stats and clear the resumable DB cursor.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @param array  $db_result Database export result.
	 * @return void
	 */
	private function complete_database_export_phase( $backup_id, $db_result ) {
		$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $current_state ) {
			$current_state = $this->helper->find_backup_state_file( $backup_id );
		}
		$completed_stats = isset( $current_state['completed_stats'] ) ? $current_state['completed_stats'] : array();

		$completed_stats['database'] = array(
			'table_count'    => isset( $db_result['table_count'] ) ? (int) $db_result['table_count'] : 0,
			'row_count'      => isset( $db_result['row_count'] ) ? (int) $db_result['row_count'] : 0,
			'db_size'        => isset( $db_result['db_size'] ) ? (int) $db_result['db_size'] : 0,
			'sql_file_size'  => isset( $db_result['sql_file_size'] ) ? (int) $db_result['sql_file_size'] : 0,
			'table_rows'     => isset( $db_result['table_rows'] ) ? $db_result['table_rows'] : array(),
		);

		$this->update_state( $backup_id, array(
			'message'      => __( 'Database export completed.', 'admin-site-enhancements' ),
			'progress'     => $this->calculate_progress( 'database', 100 ),
			'updated_at'   => time(),
			'heartbeat_at' => time(),
			'db_cursor'    => array(),
			'db_resume_attempts'  => 0,
			'db_last_stall_cursor' => '',
			'sub_progress' => array(
				'current'       => isset( $db_result['table_count'] ) ? (int) $db_result['table_count'] : 0,
				'total'         => isset( $db_result['row_count'] ) ? (int) $db_result['row_count'] : 0,
				'label'         => 'done',
				'table_count'   => isset( $db_result['table_count'] ) ? (int) $db_result['table_count'] : 0,
				'row_count'     => isset( $db_result['row_count'] ) ? (int) $db_result['row_count'] : 0,
				'db_size'       => isset( $db_result['db_size'] ) ? (int) $db_result['db_size'] : 0,
				'sql_file_size' => isset( $db_result['sql_file_size'] ) ? (int) $db_result['sql_file_size'] : 0,
			),
			'completed_stats' => $completed_stats,
		) );
	}

	/**
	 * Determine whether we can resume multipart splitting of a completed archive.
	 *
	 * @since 8.7.0
	 *
	 * @param array $state Backup state.
	 * @return bool
	 */
	private function is_resumable_multipart_split_state( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		if ( empty( $state['multipart_status'] ) || 'splitting' !== (string) $state['multipart_status'] ) {
			return false;
		}
		if ( empty( $state['backup_path'] ) || empty( $state['filename'] ) ) {
			return false;
		}
		if ( empty( $state['multipart_part_bytes'] ) ) {
			return false;
		}
		$zip_path = (string) $state['backup_path'];
		return ( file_exists( $zip_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
	}

	/**
	 * Determine whether we can resume a previously started remote sending phase.
	 *
	 * @since 8.7.0
	 *
	 * @param array $state Backup state.
	 * @return bool
	 */
	private function is_resumable_sending_state( $state ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		if ( empty( $state['current_step'] ) || 'sending' !== (string) $state['current_step'] ) {
			return false;
		}
		if ( empty( $state['sending_status'] ) || 'sending' !== (string) $state['sending_status'] ) {
			return false;
		}
		if ( empty( $state['sending_location_ids'] ) || ! is_array( $state['sending_location_ids'] ) ) {
			return false;
		}
		if ( empty( $state['sending_artifacts'] ) || ! is_array( $state['sending_artifacts'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Send the completed backup archive to selected remote locations (SFTP).
	 *
	 * Returns false when sending should continue in another loopback request.
	 * Returns true when sending completed or when sending is not required.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $final_filename
	 * @param int    $final_size
	 * @param bool   $allow_spawn
	 * @return bool
	 * @throws Exception On unrecoverable errors.
	 */
	private function maybe_send_backup_to_remote_locations( $backup_id, $backup_type, $backup_dir, $temp_dir, $final_filename, $final_size, $allow_spawn ) {
		// Refresh state (file-first).
		$state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $state ) {
			$state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			throw new Exception( __( 'Backup state not found.', 'admin-site-enhancements' ) );
		}

		$locations = ( isset( $state['locations'] ) && is_array( $state['locations'] ) ) ? $state['locations'] : array();
		$remote_ids = ( isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] ) )
			? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $locations['remote_location_ids'] ) ) ) )
			: array();

		if ( empty( $remote_ids ) ) {
			return true;
		}

		// Initialize sending state if needed.
		if ( empty( $state['sending_status'] ) || 'sending' !== (string) $state['sending_status'] ) {
			$artifacts = $this->build_local_artifacts_list_for_sending( $backup_id, $backup_dir, $final_filename );
			if ( is_wp_error( $artifacts ) ) {
				throw new Exception( $artifacts->get_error_message() );
			}

			$total_bytes_per_location = 0;
			foreach ( $artifacts as $a ) {
				if ( is_array( $a ) && isset( $a['size'] ) ) {
					$total_bytes_per_location += max( 0, (int) $a['size'] );
				}
			}

			// Initialize per-location sending state (round-robin).
			$now = time();
			$progress_by_location = array();
			foreach ( $remote_ids as $rid ) {
				$rid = sanitize_text_field( (string) $rid );
				if ( '' === $rid ) {
					continue;
				}
				$progress_by_location[ $rid ] = array(
					'status'          => 'pending', // pending|sending|completed|failed
					'file_index'       => 0,
					'offset'           => 0,
					'stall_count'      => 0,
					'last_offset'      => 0,
					'last_progress_at' => (int) $now,
					'error'            => '',
					'index_recorded'   => false,
				);
			}

			$this->update_state( $backup_id, array(
				'current_step'            => 'sending',
				'sending_status'          => 'sending',
				'sending_location_ids'    => $remote_ids,
				'sending_location_index'  => 0,
				'sending_artifacts'       => $artifacts,
				'sending_artifact_index'  => 0,
				'sending_artifact_offset' => 0,
				'sending_bytes_by_location' => array(),
				'sending_progress_by_location' => $progress_by_location,
				'sending_rr_cursor'       => 0,
				'sending_errors_by_location' => array(),
				'sending_total_bytes_per_location' => (int) $total_bytes_per_location,
				'sending_final_filename'  => (string) $final_filename,
				'sending_final_size'      => (int) $final_size,
				'temp_dir'                => (string) $temp_dir,
				'updated_at'              => time(),
				'message'                 => __( 'Sending archive to remote locations', 'admin-site-enhancements' ),
				'progress'                => $this->calculate_progress( 'sending', 0 ),
				'sub_progress'            => array(
					'label'           => 'sending',
					'current'         => 0,
					'total'           => max( 1, (int) $total_bytes_per_location ) * max( 1, count( $remote_ids ) ),
					'remote_transfers'=> array(),
				),
			) );

			// Re-read state after initialization.
			$state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $state ) {
				$state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			if ( false === $state || ! is_array( $state ) ) {
				throw new Exception( __( 'Backup state not found.', 'admin-site-enhancements' ) );
			}

			// Operation log: remote send phase started (structured for diagnostics).
			$remote_labels = array();
			if ( class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
				$locations_store_start = new ASENHA_Site_Backup_Locations();
				foreach ( $remote_ids as $rid_start ) {
					$rid_start = sanitize_text_field( (string) $rid_start );
					if ( '' === $rid_start ) {
						continue;
					}
					$rrow = $locations_store_start->get_remote_location( $rid_start );
					$rt   = ( is_array( $rrow ) && isset( $rrow['type'] ) ) ? sanitize_text_field( (string) $rrow['type'] ) : '';
					$ttl  = ( is_array( $rrow ) && isset( $rrow['title'] ) ) ? sanitize_text_field( (string) $rrow['title'] ) : '';
					$remote_labels[ $rid_start ] = $this->helper->format_remote_location_label( $rt, $ttl );
				}
			}

			$this->logger->log(
				'backup',
				'running',
				sprintf(
					/* translators: %d: number of remote destinations */
					_n(
						'Sending backup archive to %d remote location.',
						'Sending backup archive to %d remote locations.',
						count( $remote_ids ),
						'admin-site-enhancements'
					),
					count( $remote_ids )
				),
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$state,
					array(
						'sending_phase'              => 'started',
						'remote_location_count'      => count( $remote_ids ),
						'remote_location_ids'        => array_values( array_map( 'sanitize_text_field', (array) $remote_ids ) ),
						'remote_location_labels'     => $remote_labels,
						'sending_artifact_count'     => count( $artifacts ),
						'sending_bytes_per_location' => (int) $total_bytes_per_location,
					)
				)
			);
		}

		// Process sending (resumable).
		$done = $this->process_sending_phase_chunked( $backup_id, $backup_type, $backup_dir, $allow_spawn );
		return ( true === $done );
	}

	/**
	 * Build a list of local artifact files to send to remote.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_dir
	 * @param string $final_filename
	 * @return array|WP_Error Array of {name, path, size}.
	 */
	private function build_local_artifacts_list_for_sending( $backup_id, $backup_dir, $final_filename ) {
		$backup_dir     = (string) $backup_dir;
		$final_filename = $this->helper->sanitize_backup_filename_basename( (string) $final_filename );

		if ( '' === $final_filename ) {
			return new WP_Error( 'asenha_sending_invalid_filename', __( 'Invalid backup filename.', 'admin-site-enhancements' ) );
		}

		$meta_suffix = '.parts.json';
		$is_meta     = ( $meta_suffix === substr( $final_filename, -strlen( $meta_suffix ) ) );

		$artifacts = array();
		$main_path = trailingslashit( $backup_dir ) . $final_filename;

		if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $main_path );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
			if ( ! is_array( $meta ) || empty( $meta['parts'] ) || ! is_array( $meta['parts'] ) ) {
				return new WP_Error( 'asenha_sending_invalid_meta', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
			}

			clearstatcache( true, $main_path );
			$meta_size = ( file_exists( $main_path ) ) ? (int) filesize( $main_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

			$artifacts[] = array(
				'name' => $final_filename,
				'path' => $main_path,
				'size' => max( 0, $meta_size ),
			);

			foreach ( $meta['parts'] as $p ) {
				if ( ! is_array( $p ) || empty( $p['name'] ) ) {
					return new WP_Error( 'asenha_sending_invalid_meta', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
				}
				$part_name = $this->helper->sanitize_backup_filename_basename( (string) $p['name'] );
				if ( '' === $part_name ) {
					return new WP_Error( 'asenha_sending_invalid_meta', __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
				}
				$part_path = trailingslashit( $backup_dir ) . $part_name;
				$part_size = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( ! file_exists( $part_path ) ) {
					return new WP_Error( 'asenha_sending_missing_part', __( 'Backup part file not found.', 'admin-site-enhancements' ) );
				}
				if ( $part_size <= 0 ) {
					clearstatcache( true, $part_path );
					$part_size = (int) filesize( $part_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				}

				$artifacts[] = array(
					'name' => $part_name,
					'path' => $part_path,
					'size' => max( 0, (int) $part_size ),
				);
			}

			return $artifacts;
		}

		// Single archive ZIP.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $main_path ) ) {
			return new WP_Error( 'asenha_sending_missing_file', __( 'Backup file not found.', 'admin-site-enhancements' ) );
		}
		clearstatcache( true, $main_path );
		$size = (int) filesize( $main_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		$artifacts[] = array(
			'name' => $final_filename,
			'path' => $main_path,
			'size' => max( 0, $size ),
		);

		return $artifacts;
	}

	/**
	 * Write operation log when the remote sending phase has finished (all locations completed or failed).
	 *
	 * @since 8.7.0
	 *
	 * @param string               $backup_id              Backup UUID.
	 * @param string               $backup_type            Backup type slug.
	 * @param array                $state                  Backup state snapshot for log context.
	 * @param array                $location_ids           Remote location IDs.
	 * @param array                $progress_by_location   Per-location progress entries.
	 * @param bool                 $any_failed             Whether any location failed.
	 * @param array                $errors_by_location     Map of location_id => error string.
	 */
	private function log_remote_sending_phase_finished( $backup_id, $backup_type, array $state, array $location_ids, array $progress_by_location, $any_failed, array $errors_by_location ) {
		$any_failed        = (bool) $any_failed;
		$sending_status    = $any_failed ? 'completed_with_errors' : 'completed';
		$remote_status_map = array();

		foreach ( $location_ids as $lid_log ) {
			$lid_log = sanitize_text_field( (string) $lid_log );
			if ( '' === $lid_log ) {
				continue;
			}
			$p_log = isset( $progress_by_location[ $lid_log ] ) && is_array( $progress_by_location[ $lid_log ] ) ? $progress_by_location[ $lid_log ] : array();
			$remote_status_map[ $lid_log ] = isset( $p_log['status'] ) ? sanitize_key( (string) $p_log['status'] ) : 'unknown';
		}

		$this->logger->log(
			'backup',
			$any_failed ? 'warning' : 'completed',
			$any_failed
				? __( 'Backup remote upload finished with one or more failures.', 'admin-site-enhancements' )
				: __( 'Backup archive uploaded to all remote locations.', 'admin-site-enhancements' ),
			$this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$state,
				array(
					'sending_phase'              => 'finished',
					'sending_status'             => $sending_status,
					'remote_location_status_map' => $remote_status_map,
					'sending_errors_by_location' => $errors_by_location,
				)
			)
		);
	}

	/**
	 * Process remote sending in resumable chunks, respawning loopback requests as needed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param bool   $allow_spawn
	 * @return bool True when sending is complete; false otherwise.
	 * @throws Exception On unrecoverable errors.
	 */
	private function process_sending_phase_chunked( $backup_id, $backup_type, $backup_dir, $allow_spawn ) {
		// Acquire a per-backup non-blocking lock to prevent concurrent workers.
		if ( ! $this->acquire_backup_lock( $backup_id, $backup_dir ) ) {
			// Another worker is already running; exit quietly.
			return false;
		}

		try {
			// Refresh state (file-first).
			$state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $state ) {
				$state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			if ( false === $state || ! is_array( $state ) ) {
				throw new Exception( __( 'Backup state not found.', 'admin-site-enhancements' ) );
			}

			// Check for cancellation before sending.
			if ( $this->is_cancelled( $backup_id ) ) {
				throw new Exception( 'BACKUP_CANCELLED' );
			}

			$location_ids = isset( $state['sending_location_ids'] ) && is_array( $state['sending_location_ids'] )
				? array_values( array_filter( array_map( 'sanitize_text_field', (array) $state['sending_location_ids'] ) ) )
				: array();
			$artifacts = isset( $state['sending_artifacts'] ) && is_array( $state['sending_artifacts'] ) ? $state['sending_artifacts'] : array();

			// Legacy sequential indices (used only for backward-compatible initialization).
			$legacy_loc_index  = isset( $state['sending_location_index'] ) ? max( 0, (int) $state['sending_location_index'] ) : 0;
			$legacy_file_index = isset( $state['sending_artifact_index'] ) ? max( 0, (int) $state['sending_artifact_index'] ) : 0;
			$legacy_offset     = isset( $state['sending_artifact_offset'] ) ? max( 0, (int) $state['sending_artifact_offset'] ) : 0;

			$gdrive_sessions = isset( $state['sending_gdrive_sessions'] ) && is_array( $state['sending_gdrive_sessions'] ) ? $state['sending_gdrive_sessions'] : array();
			$dropbox_sessions = isset( $state['sending_dropbox_sessions'] ) && is_array( $state['sending_dropbox_sessions'] ) ? $state['sending_dropbox_sessions'] : array();
			$s3_sessions = isset( $state['sending_s3_sessions'] ) && is_array( $state['sending_s3_sessions'] ) ? $state['sending_s3_sessions'] : array();
			$rr_cursor       = isset( $state['sending_rr_cursor'] ) ? max( 0, (int) $state['sending_rr_cursor'] ) : 0;
			$progress_by_location = isset( $state['sending_progress_by_location'] ) && is_array( $state['sending_progress_by_location'] ) ? $state['sending_progress_by_location'] : array();

			$total_per_location = isset( $state['sending_total_bytes_per_location'] ) ? max( 0, (int) $state['sending_total_bytes_per_location'] ) : 0;
			if ( $total_per_location <= 0 ) {
				foreach ( $artifacts as $a ) {
					if ( is_array( $a ) && isset( $a['size'] ) ) {
						$total_per_location += max( 0, (int) $a['size'] );
					}
				}
			}
			$total_overall = max( 1, $total_per_location ) * max( 1, count( $location_ids ) );

			if ( empty( $location_ids ) || empty( $artifacts ) ) {
				// Nothing to send.
				$this->update_state( $backup_id, array(
					'sending_status' => 'completed',
					'updated_at'     => time(),
				) );
				return true;
			}

			// Per-request budgets.
			$time_budget_seconds = (int) apply_filters( 'asenha_site_backup_sftp_send_time_budget_seconds', 15, $backup_id, $backup_type );
			$byte_budget         = (int) apply_filters( 'asenha_site_backup_sftp_send_bytes_per_request', 16 * 1024 * 1024, $backup_id, $backup_type );
			$time_budget_seconds = max( 3, $time_budget_seconds );
			$byte_budget         = max( 1024 * 1024, $byte_budget );

			if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
				throw new Exception( __( 'Remote locations are not available.', 'admin-site-enhancements' ) );
			}

			$locations_store = new ASENHA_Site_Backup_Locations();

			// Backward-compatible initialization from legacy sequential fields.
			$now = time();
			if ( empty( $progress_by_location ) ) {
				$progress_by_location = array();
				$count_artifacts      = count( $artifacts );
				foreach ( $location_ids as $i => $lid ) {
					$lid = sanitize_text_field( (string) $lid );
					if ( '' === $lid ) {
						continue;
					}
					$entry = array(
						'status'          => 'pending', // pending|sending|completed|failed
						'file_index'       => 0,
						'offset'           => 0,
						'stall_count'      => 0,
						'last_offset'      => 0,
						'last_progress_at' => (int) $now,
						'error'            => '',
						'index_recorded'   => false,
					);

					if ( $i < $legacy_loc_index ) {
						$entry['status']     = 'completed';
						$entry['file_index'] = (int) $count_artifacts;
						$entry['offset']     = 0;
					} elseif ( $i === $legacy_loc_index ) {
						$entry['status']      = 'sending';
						$entry['file_index']  = (int) $legacy_file_index;
						$entry['offset']      = (int) $legacy_offset;
						$entry['last_offset'] = (int) $legacy_offset;
					}

					$progress_by_location[ $lid ] = $entry;
				}

				// Start scanning from where the legacy sender was working.
				$rr_cursor = (int) $legacy_loc_index;
			}

			// Ensure all locations have a progress entry.
			foreach ( $location_ids as $lid ) {
				$lid = sanitize_text_field( (string) $lid );
				if ( '' === $lid ) {
					continue;
				}
				if ( ! isset( $progress_by_location[ $lid ] ) || ! is_array( $progress_by_location[ $lid ] ) ) {
					$progress_by_location[ $lid ] = array(
						'status'          => 'pending',
						'file_index'       => 0,
						'offset'           => 0,
						'stall_count'      => 0,
						'last_offset'      => 0,
						'last_progress_at' => (int) $now,
						'error'            => '',
						'index_recorded'   => false,
					);
				}
			}

			// Best-effort labels for UI sub-progress (one per location).
			$labels_by_id = array();
			foreach ( $location_ids as $lid ) {
				$lid = (string) $lid;
				if ( '' === $lid ) {
					continue;
				}
				$r = $locations_store->get_remote_location( $lid );
				if ( false === $r || ! is_array( $r ) ) {
					continue;
				}
				$t = isset( $r['title'] ) ? sanitize_text_field( (string) $r['title'] ) : '';
				$rt = isset( $r['type'] ) ? sanitize_text_field( (string) $r['type'] ) : '';
				if ( '' === $rt ) {
					$rt = 'sftp';
				}
				$labels_by_id[ $lid ] = $this->helper->format_remote_location_label( $rt, $t );
			}

			// Helper: build index payload (artifact names + multipart parts).
			$final_filename_raw   = isset( $state['sending_final_filename'] ) ? (string) $state['sending_final_filename'] : '';
			$final_size_for_index = isset( $state['sending_final_size'] ) ? (int) $state['sending_final_size'] : 0;
			if ( '' === $final_filename_raw && isset( $state['filename'] ) ) {
				$final_filename_raw = (string) $state['filename'];
			}
			if ( $final_size_for_index <= 0 && isset( $state['file_size'] ) ) {
				$final_size_for_index = (int) $state['file_size'];
			}
			$final_filename_for_index = $this->helper->sanitize_backup_filename_basename( $final_filename_raw );
			if ( '' === $final_filename_for_index ) {
				$final_filename_for_index = sanitize_file_name( $final_filename_raw );
			}
			$final_size_for_index = max( 0, (int) $final_size_for_index );

			$artifact_names  = array();
			$multipart_parts = array();
			$meta_suffix     = '.parts.json';
			$is_multipart    = ( $meta_suffix === substr( (string) $final_filename_for_index, -strlen( $meta_suffix ) ) );
			foreach ( $artifacts as $a ) {
				if ( is_array( $a ) && isset( $a['name'] ) ) {
					$n = $this->helper->sanitize_backup_filename_basename( (string) $a['name'] );
					if ( '' !== $n ) {
						$artifact_names[] = $n;
						if ( $is_multipart && preg_match( '/\\.part(\\d+)$/', $n, $m ) ) {
							$part_index = isset( $m[1] ) ? (int) $m[1] : 0;
							if ( $part_index > 0 ) {
								$multipart_parts[] = array(
									'index' => (int) $part_index,
									'name'  => $n,
									'size'  => isset( $a['size'] ) ? max( 0, (int) $a['size'] ) : 0,
								);
							}
						}
					}
				}
			}
			$artifact_names = array_values( array_unique( array_filter( $artifact_names ) ) );
			if ( ! empty( $multipart_parts ) ) {
				usort( $multipart_parts, function( $a, $b ) {
					$ai = isset( $a['index'] ) ? (int) $a['index'] : 0;
					$bi = isset( $b['index'] ) ? (int) $b['index'] : 0;
					return $ai - $bi;
				} );
			}

			// Index metadata (chain/template) for incremental backups.
			$index_meta = array(
				'backup_id' => $backup_id,
			);
			if ( ! empty( $state['backup_method'] ) ) {
				$index_meta['backup_method'] = sanitize_key( (string) $state['backup_method'] );
			}
			if ( ! empty( $state['chain_id'] ) ) {
				$index_meta['chain_id'] = sanitize_text_field( (string) $state['chain_id'] );
			}
			if ( ! empty( $state['base_filename'] ) ) {
				$index_meta['base_filename'] = (string) $state['base_filename'];
			}
			if ( ! empty( $state['parent_filename'] ) ) {
				$index_meta['parent_filename'] = (string) $state['parent_filename'];
			}
			if ( array_key_exists( 'sequence', $state ) ) {
				$index_meta['sequence'] = (int) $state['sequence'];
			}
			if ( ! empty( $state['template_id'] ) ) {
				$index_meta['template_id'] = sanitize_text_field( (string) $state['template_id'] );
			}
			if ( ! empty( $state['template_scope_hash'] ) ) {
				$index_meta['template_scope_hash'] = sanitize_text_field( (string) $state['template_scope_hash'] );
			}
			if ( ! empty( $state['policy_id'] ) ) {
				$index_meta['policy_id'] = sanitize_text_field( (string) $state['policy_id'] );
			}
			if ( ! empty( $state['policy_title'] ) ) {
				$index_meta['policy_title'] = sanitize_text_field( (string) $state['policy_title'] );
			}
			if ( ! empty( $state['wp_content_snapshot'] ) ) {
				$index_meta['wp_content_snapshot'] = (string) $state['wp_content_snapshot'];
			}
			$index_meta['archive_encryption_enabled'] = ! empty( $state['archive_encryption_enabled'] );
			$index_meta['archive_passphrase_required'] = ! empty( $state['archive_passphrase_required'] ) || ! empty( $state['archive_encryption_enabled'] );
			if ( ! empty( $state['archive_encryption_algo'] ) ) {
				$index_meta['archive_encryption_algo'] = sanitize_key( (string) $state['archive_encryption_algo'] );
			}

			// Select next eligible location in round-robin order.
			$count_locations = count( $location_ids );
			$cursor          = ( $count_locations > 0 ) ? ( $rr_cursor % $count_locations ) : 0;
			$target_idx      = -1;
			$loc_id          = '';

			for ( $scan = 0; $scan < $count_locations; $scan++ ) {
				$idx = ( $cursor + $scan ) % $count_locations;
				$lid = sanitize_text_field( (string) $location_ids[ $idx ] );
				if ( '' === $lid ) {
					continue;
				}

				$p = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
				$status = isset( $p['status'] ) ? (string) $p['status'] : 'pending';
				$file_i = isset( $p['file_index'] ) ? max( 0, (int) $p['file_index'] ) : 0;

				// Normalize completed entries.
				if ( $file_i >= count( $artifacts ) && ! in_array( $status, array( 'completed', 'failed' ), true ) ) {
					$p['status']     = 'completed';
					$p['file_index'] = count( $artifacts );
					$p['offset']     = 0;
					$progress_by_location[ $lid ] = $p;
					continue;
				}

				if ( in_array( $status, array( 'completed', 'failed' ), true ) ) {
					continue;
				}

				$target_idx = (int) $idx;
				$loc_id     = (string) $lid;
				break;
			}

			// If no eligible locations remain, we are done (completed or completed_with_errors).
			if ( '' === $loc_id || $target_idx < 0 ) {
				$any_failed = false;
				foreach ( $location_ids as $lid ) {
					$lid = sanitize_text_field( (string) $lid );
					if ( '' === $lid ) {
						continue;
					}
					$p = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
					$s = isset( $p['status'] ) ? (string) $p['status'] : '';
					if ( 'failed' === $s ) {
						$any_failed = true;
						break;
					}
				}

				// Best-effort: record any completed locations that have not been recorded yet.
				if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
					$index = new ASENHA_Site_Backup_Archives_Index();
					foreach ( $location_ids as $lid ) {
						$lid = sanitize_text_field( (string) $lid );
						if ( '' === $lid ) {
							continue;
						}
						$p = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
						$s = isset( $p['status'] ) ? (string) $p['status'] : '';
						$recorded = ! empty( $p['index_recorded'] );
						if ( 'completed' === $s && ! $recorded && '' !== $final_filename_for_index ) {
							$index->record_backup_present_in_location( $lid, $final_filename_for_index, $final_size_for_index, time(), $artifact_names, $multipart_parts, $index_meta );
							$p['index_recorded'] = true;
							$progress_by_location[ $lid ] = $p;
						}
					}
				}

				$bytes_by_location  = array();
				$errors_by_location = array();
				foreach ( $location_ids as $lid ) {
					$lid = sanitize_text_field( (string) $lid );
					if ( '' === $lid ) {
						continue;
					}
					$p = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
					if ( ! empty( $p['error'] ) && is_string( $p['error'] ) ) {
						$errors_by_location[ $lid ] = (string) $p['error'];
					}
					$st = isset( $p['status'] ) ? (string) $p['status'] : 'pending';
					if ( 'completed' === $st ) {
						$bytes_by_location[ $lid ] = (int) $total_per_location;
						continue;
					}
					$file_i = isset( $p['file_index'] ) ? max( 0, (int) $p['file_index'] ) : 0;
					$off    = isset( $p['offset'] ) ? max( 0, (int) $p['offset'] ) : 0;

					$sent = 0;
					for ( $i = 0; $i < $file_i; $i++ ) {
						if ( isset( $artifacts[ $i ] ) && is_array( $artifacts[ $i ] ) && isset( $artifacts[ $i ]['size'] ) ) {
							$sent += max( 0, (int) $artifacts[ $i ]['size'] );
						}
					}
					$cur_size = 0;
					if ( isset( $artifacts[ $file_i ] ) && is_array( $artifacts[ $file_i ] ) && isset( $artifacts[ $file_i ]['size'] ) ) {
						$cur_size = max( 0, (int) $artifacts[ $file_i ]['size'] );
					}
					$sent += min( $cur_size > 0 ? $cur_size : $off, $off );
					$bytes_by_location[ $lid ] = max( 0, (int) $sent );
				}

				$remote_transfers = array();
				foreach ( $location_ids as $lid ) {
					$lid = sanitize_text_field( (string) $lid );
					if ( '' === $lid ) {
						continue;
					}
					$p = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
					$st = isset( $p['status'] ) ? (string) $p['status'] : 'pending';
					$suffix = '';
					if ( 'pending' === $st ) {
						$suffix = ' (' . __( 'queued', 'admin-site-enhancements' ) . ')';
					} elseif ( 'sending' === $st ) {
						$suffix = ' (' . __( 'sending', 'admin-site-enhancements' ) . ')';
					} elseif ( 'completed' === $st ) {
						$suffix = ' (' . __( 'completed', 'admin-site-enhancements' ) . ')';
					} elseif ( 'failed' === $st ) {
						$suffix = ' (' . __( 'failed', 'admin-site-enhancements' ) . ')';
					}

					$base_label = isset( $labels_by_id[ $lid ] ) ? (string) $labels_by_id[ $lid ] : __( 'Remote', 'admin-site-enhancements' );
					$sent_bytes = isset( $bytes_by_location[ $lid ] ) ? max( 0, (int) $bytes_by_location[ $lid ] ) : 0;
					$remote_transfers[] = array(
						'label'      => $base_label . $suffix,
						'bytes_sent' => $sent_bytes,
						'total_bytes'=> max( 0, (int) $total_per_location ),
						'location_id'=> $lid,
					);
				}

				$sending_status = $any_failed ? 'completed_with_errors' : 'completed';

				$this->update_state( $backup_id, array(
					'current_step'                => 'sending',
					'message'                     => __( 'Sending archive to remote locations', 'admin-site-enhancements' ),
					'progress'                    => $this->calculate_progress( 'sending', 100 ),
					'updated_at'                  => time(),
					'heartbeat_at'                => time(),
					'sending_status'              => $sending_status,
					'sending_bytes_by_location'   => $bytes_by_location,
					'sending_progress_by_location'=> $progress_by_location,
					'sending_rr_cursor'           => (int) $rr_cursor,
					'sending_errors_by_location'  => $errors_by_location,
					'sending_gdrive_sessions'     => $gdrive_sessions,
					'sending_dropbox_sessions'    => $dropbox_sessions,
					'sending_s3_sessions'         => $s3_sessions,
					'sending_total_bytes_per_location' => (int) $total_per_location,
					'sub_progress'                => array(
						'label'            => 'sending',
						'current'          => (int) $total_overall,
						'total'            => (int) $total_overall,
						'remote_transfers' => $remote_transfers,
					),
				) );

				$this->log_remote_sending_phase_finished(
					$backup_id,
					$backup_type,
					$state,
					$location_ids,
					$progress_by_location,
					$any_failed,
					$errors_by_location
				);

				return true;
			}

			// Process one chunk for the selected location.
			$p = isset( $progress_by_location[ $loc_id ] ) && is_array( $progress_by_location[ $loc_id ] ) ? $progress_by_location[ $loc_id ] : array();
			$file_index      = isset( $p['file_index'] ) ? max( 0, (int) $p['file_index'] ) : 0;
			$offset          = isset( $p['offset'] ) ? max( 0, (int) $p['offset'] ) : 0;
			$stall_count     = isset( $p['stall_count'] ) ? max( 0, (int) $p['stall_count'] ) : 0;
			$last_progress_at = isset( $p['last_progress_at'] ) ? max( 0, (int) $p['last_progress_at'] ) : (int) $now;

			if ( $file_index >= count( $artifacts ) ) {
				$p['status']     = 'completed';
				$p['file_index'] = count( $artifacts );
				$p['offset']     = 0;
				$progress_by_location[ $loc_id ] = $p;
			} else {
				$p['status'] = 'sending';
				$progress_by_location[ $loc_id ] = $p;

				$artifact = isset( $artifacts[ $file_index ] ) && is_array( $artifacts[ $file_index ] ) ? $artifacts[ $file_index ] : array();
				$artifact_name = isset( $artifact['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $artifact['name'] ) : '';
				$artifact_path = isset( $artifact['path'] ) ? (string) $artifact['path'] : '';
				$artifact_size = isset( $artifact['size'] ) ? max( 0, (int) $artifact['size'] ) : 0;

				if ( '' === $artifact_name || '' === $artifact_path ) {
					$p['status'] = 'failed';
					$p['error']  = __( 'Invalid sending configuration.', 'admin-site-enhancements' );
					$progress_by_location[ $loc_id ] = $p;
				} else {
					$remote = $locations_store->get_remote_location( $loc_id );
					if ( false === $remote || ! is_array( $remote ) ) {
						$p['status'] = 'failed';
						$p['error']  = __( 'Remote location not found.', 'admin-site-enhancements' );
						$progress_by_location[ $loc_id ] = $p;
					} else {
						$remote_type = isset( $remote['type'] ) ? sanitize_text_field( (string) $remote['type'] ) : '';

						$next_offset = $offset;
						$file_done   = false;
						$loc_error   = '';

						try {
							if ( 'sftp' === $remote_type ) {
								if ( ! class_exists( 'ASENHA_Site_Backup_SFTP_Client' ) ) {
									throw new Exception( __( 'SFTP client is not available.', 'admin-site-enhancements' ) );
								}

								$safe = $locations_store->get_sftp_settings_safe( $loc_id );
								if ( is_wp_error( $safe ) ) {
									throw new Exception( $safe->get_error_message() );
								}
								$password = $locations_store->get_sftp_password_plaintext( $loc_id );
								if ( '' === $password ) {
									throw new Exception( __( 'SFTP password is missing for the selected remote location.', 'admin-site-enhancements' ) );
								}

								$host       = isset( $safe['host'] ) ? (string) $safe['host'] : '';
								$port       = isset( $safe['port'] ) ? (int) $safe['port'] : 22;
								$username   = isset( $safe['username'] ) ? (string) $safe['username'] : '';
								$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';

								$client = new ASENHA_Site_Backup_SFTP_Client();
								$ok     = $client->connect( $host, $port, $username, $password );
								if ( is_wp_error( $ok ) ) {
									throw new Exception( $ok->get_error_message() );
								}

								$mk = $client->ensure_dir_recursive( $remote_dir );
								if ( is_wp_error( $mk ) ) {
									throw new Exception( $mk->get_error_message() );
								}

								$remote_path = ( '/' === $remote_dir ) ? ( '/' . $artifact_name ) : ( rtrim( $remote_dir, '/' ) . '/' . $artifact_name );

								$res = $client->upload_file_chunked( $artifact_path, $remote_path, $offset, $byte_budget, $time_budget_seconds );
								if ( is_wp_error( $res ) ) {
									throw new Exception( $res->get_error_message() );
								}

								$next_offset = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : $offset;
								$file_done   = ! empty( $res['done'] );
							} elseif ( 'webdav' === $remote_type ) {
								if ( ! class_exists( 'ASENHA_Site_Backup_WebDAV_Client' ) ) {
									throw new Exception( __( 'WebDAV client is not available.', 'admin-site-enhancements' ) );
								}

								$safe = $locations_store->get_webdav_settings_safe( $loc_id );
								if ( is_wp_error( $safe ) ) {
									throw new Exception( $safe->get_error_message() );
								}

								$password = $locations_store->get_webdav_password_plaintext( $loc_id );
								if ( '' === $password ) {
									throw new Exception( __( 'WebDAV password is missing for the selected remote location.', 'admin-site-enhancements' ) );
								}

								$base_url   = isset( $safe['base_url'] ) ? esc_url_raw( (string) $safe['base_url'] ) : '';
								$username   = isset( $safe['username'] ) ? sanitize_text_field( (string) $safe['username'] ) : '';
								$remote_dir = isset( $safe['path'] ) ? (string) $safe['path'] : '/';

								$client = new ASENHA_Site_Backup_WebDAV_Client();
								$mk     = $client->ensure_dir_recursive( $base_url, $username, $password, $remote_dir );
								if ( is_wp_error( $mk ) ) {
									throw new Exception( $mk->get_error_message() );
								}

								$remote_path = ( '/' === $remote_dir ) ? ( '/' . $artifact_name ) : ( rtrim( $remote_dir, '/' ) . '/' . $artifact_name );
								$content_type = 'application/octet-stream';
								if ( '.parts.json' === substr( $artifact_name, -strlen( '.parts.json' ) ) ) {
									$content_type = 'application/json';
								} elseif ( 'zip' === strtolower( (string) pathinfo( $artifact_name, PATHINFO_EXTENSION ) ) ) {
									$content_type = 'application/zip';
								}

								$res = $client->upload_file_from_path( $base_url, $username, $password, $remote_path, $artifact_path, $content_type );
								if ( is_wp_error( $res ) ) {
									throw new Exception( $res->get_error_message() );
								}

								$next_offset = (int) $artifact_size;
								$file_done   = true;
							} elseif ( 'wp_site' === $remote_type ) {
								$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
								$storage_site_url = isset( $cfg['storage_site_url'] ) ? esc_url_raw( (string) $cfg['storage_site_url'] ) : '';
								$storage_site_url = untrailingslashit( $storage_site_url );
								if ( '' === $storage_site_url ) {
									throw new Exception( __( 'Storage site URL is missing for the selected remote location.', 'admin-site-enhancements' ) );
								}

								$secret = $locations_store->get_wp_site_secret_plaintext( $loc_id );
								if ( '' === $secret ) {
									throw new Exception( __( 'Secret key is missing for the selected remote location.', 'admin-site-enhancements' ) );
								}

								// Build a public URL to the local backup artifact (required for storage "pull").
								$wp_content = rtrim( wp_normalize_path( (string) WP_CONTENT_DIR ), '/' );
								$dir_norm   = rtrim( wp_normalize_path( (string) $backup_dir ), '/' );
								if ( 0 !== strpos( $dir_norm . '/', $wp_content . '/' ) ) {
									throw new Exception( __( 'Unable to build a public URL for this backup directory. Please ensure backups are stored under wp-content for WP-site storage.', 'admin-site-enhancements' ) );
								}
								$rel_dir = ltrim( substr( $dir_norm, strlen( $wp_content ) ), '/' );
								if ( '' === $rel_dir ) {
									$source_url = content_url( '/' . rawurlencode( $artifact_name ) );
								} else {
									$source_url = content_url( '/' . $rel_dir . '/' . rawurlencode( $artifact_name ) );
								}

								$endpoint = trailingslashit( $storage_site_url ) . 'wp-json/asenha/v1/storage/receive';
								$payload  = array(
									'origin_secret_key' => $secret,
									'source_url'        => $source_url,
									'artifact_basename' => $artifact_name,
								);

								$sending_final_filename = isset( $state['sending_final_filename'] )
									? $this->helper->sanitize_backup_filename_basename( (string) $state['sending_final_filename'] )
									: '';
								if ( '' === $sending_final_filename && isset( $state['filename'] ) ) {
									$sending_final_filename = $this->helper->sanitize_backup_filename_basename( (string) $state['filename'] );
								}
								$backup_method_for_note = isset( $state['backup_method'] )
									? sanitize_key( (string) $state['backup_method'] )
									: 'baseline';
								$backup_note_for_storage = isset( $state['note'] ) ? (string) $state['note'] : '';
								if (
									'incremental' !== $backup_method_for_note
									&& '' !== $sending_final_filename
									&& $artifact_name === $sending_final_filename
									&& '' !== trim( wp_strip_all_tags( $backup_note_for_storage ) )
								) {
									if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
										$archives_index_for_note = new ASENHA_Site_Backup_Archives_Index();
										$payload['note']         = $archives_index_for_note->normalize_backup_note_for_storage( $backup_note_for_storage );
									} else {
										$payload['note'] = wp_kses_post( $backup_note_for_storage );
									}
								}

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
									throw new Exception( $response->get_error_message() );
								}
								$code = (int) wp_remote_retrieve_response_code( $response );
								$body = wp_remote_retrieve_body( $response );
								$data = json_decode( (string) $body, true );
								if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
									// Try to surface WP REST API error messages when present.
									$msg = '';
									if ( is_array( $data ) && isset( $data['message'] ) && is_string( $data['message'] ) && '' !== trim( $data['message'] ) ) {
										$msg = (string) $data['message'];
									}

									if ( '' === $msg ) {
										$ct = '';
										$headers = wp_remote_retrieve_headers( $response );
										if ( is_object( $headers ) && isset( $headers['content-type'] ) ) {
											$ct = (string) $headers['content-type'];
										} elseif ( is_array( $headers ) && isset( $headers['content-type'] ) ) {
											$ct = (string) $headers['content-type'];
										}
										if ( '' !== $ct && false !== stripos( $ct, 'text/html' ) ) {
											/* translators: %d: HTTP status code */
											$msg = sprintf( __( 'Storage receive failed (HTTP %d): unexpected HTML response.', 'admin-site-enhancements' ), $code );
										} else {
											/* translators: %d: HTTP status code */
											$msg = sprintf( __( 'Storage receive failed (HTTP %d).', 'admin-site-enhancements' ), $code );
										}
									}

									// Log non-secret diagnostics for troubleshooting.
									$diag = $this->build_storage_receive_diagnostics( $endpoint, $code, wp_remote_retrieve_headers( $response ), (string) $body, $artifact_name, $source_url );
									$this->logger->log(
										'backup',
										'error',
										$msg,
										$this->get_backup_log_details(
											$backup_id,
											$backup_type,
											false,
											array(
												'location_id' => $loc_id,
												'details'     => $diag,
											)
										)
									);

									throw new Exception( $msg );
								}

								$status = isset( $data['status'] ) ? (string) $data['status'] : '';
								$bytes_received = isset( $data['bytes_received'] ) ? max( 0, (int) $data['bytes_received'] ) : 0;
								$next_offset    = $bytes_received;
								$file_done      = ( 'completed' === $status );
							} elseif ( in_array( $remote_type, array( 's3', 's3_compatible' ), true ) ) {
								if ( ! class_exists( 'ASENHA_Site_Backup_S3_Client' ) ) {
									throw new Exception(
										's3_compatible' === $remote_type
											? __( 'S3-compatible storage client is not available.', 'admin-site-enhancements' )
											: __( 'Amazon S3 client is not available.', 'admin-site-enhancements' )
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
									? $locations_store->get_s3_compatible_secret_access_key_plaintext( $loc_id )
									: $locations_store->get_s3_secret_access_key_plaintext( $loc_id );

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
									throw new Exception( __( 'S3-compatible endpoint URL is missing for the selected remote location.', 'admin-site-enhancements' ) );
								}
								if ( '' === $bucket || '' === $access_key_id || '' === $secret_access_key ) {
									throw new Exception(
										's3_compatible' === $remote_type
											? __( 'S3-compatible storage credentials are missing for the selected remote location.', 'admin-site-enhancements' )
											: __( 'Amazon S3 credentials are missing for the selected remote location.', 'admin-site-enhancements' )
									);
								}

								$key = ( '' !== $prefix ) ? ( $prefix . '/' . $artifact_name ) : $artifact_name;

								// Content-Type best-effort.
								$content_type = 'application/octet-stream';
								if ( '.parts.json' === substr( $artifact_name, -strlen( '.parts.json' ) ) ) {
									$content_type = 'application/json';
								} elseif ( 'zip' === strtolower( (string) pathinfo( $artifact_name, PATHINFO_EXTENSION ) ) ) {
									$content_type = 'application/zip';
								}

								$s3 = isset( $s3 ) && ( $s3 instanceof ASENHA_Site_Backup_S3_Client ) ? $s3 : new ASENHA_Site_Backup_S3_Client();
								$connection_settings = array(
									'endpoint_url'     => $endpoint_url,
									'force_path_style' => $force_path_style,
								);
								$min_part = (int) $s3->get_multipart_min_part_bytes();

								// For small artifacts (including metadata), use PutObject (overwrite is OK).
								if ( $artifact_size >= 0 && $artifact_size < $min_part ) {
									$ok = $s3->put_object_from_file( $bucket, $region, $key, $access_key_id, $secret_access_key, $artifact_path, $content_type, $connection_settings );
									if ( is_wp_error( $ok ) ) {
										throw new Exception( $ok->get_error_message() );
									}
									$next_offset = (int) $artifact_size;
									$file_done   = true;
								} else {
									$session_key = $loc_id . '|' . $artifact_name;
									$sess = isset( $s3_sessions[ $session_key ] ) && is_array( $s3_sessions[ $session_key ] ) ? $s3_sessions[ $session_key ] : array();

									$upload_id   = isset( $sess['upload_id'] ) ? sanitize_text_field( (string) $sess['upload_id'] ) : '';
									$part_bytes  = isset( $sess['part_bytes'] ) ? max( 0, (int) $sess['part_bytes'] ) : 0;
									$parts       = isset( $sess['parts'] ) && is_array( $sess['parts'] ) ? $sess['parts'] : array();
									$part_number = isset( $sess['next_part_number'] ) ? max( 1, (int) $sess['next_part_number'] ) : 1;

									// S3 requires >= 5MB for non-final parts. Ensure per-request budget honours this.
									$s3_byte_budget = max( (int) $byte_budget, (int) $min_part );

									if ( $part_bytes <= 0 ) {
										$part_bytes = min( 64 * 1024 * 1024, $s3_byte_budget );
										$part_bytes = max( (int) $min_part, (int) $part_bytes );
									}

									// If resuming but we lost session state, restart from offset 0 (overwrite semantics).
									if ( $offset > 0 && '' === $upload_id ) {
										$offset      = 0;
										$next_offset = 0;
										$part_number = 1;
										$parts       = array();
									}

									// Start a new multipart upload when needed.
									if ( '' === $upload_id || 0 === $offset ) {
										$upload_id = $s3->create_multipart_upload( $bucket, $region, $key, $access_key_id, $secret_access_key, $content_type, $connection_settings );
										if ( is_wp_error( $upload_id ) ) {
											throw new Exception( $upload_id->get_error_message() );
										}
										$upload_id   = sanitize_text_field( (string) $upload_id );
										$part_number = 1;
										$parts       = array();
									}

									$remaining = max( 0, (int) $artifact_size - (int) $offset );
									if ( $remaining <= 0 ) {
										$file_done   = true;
										$next_offset = (int) $artifact_size;
									} else {
										$len = min( (int) $part_bytes, (int) $s3_byte_budget, (int) $remaining );
										$is_last = ( $len >= $remaining );
										if ( ! $is_last && $len < $min_part ) {
											$len = min( (int) $remaining, (int) $min_part );
										}

										$res = $s3->upload_part_from_file( $bucket, $region, $key, $upload_id, $part_number, $access_key_id, $secret_access_key, $artifact_path, $offset, $len, $connection_settings );
										if ( is_wp_error( $res ) ) {
											throw new Exception( $res->get_error_message() );
										}

										$etag = isset( $res['etag'] ) ? sanitize_text_field( (string) $res['etag'] ) : '';
										if ( '' !== $etag ) {
											$parts[] = array(
												'part_number' => (int) $part_number,
												'etag'        => $etag,
											);
										}

										$next_offset = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : (int) $offset;
										$file_done   = ( $next_offset >= (int) $artifact_size );
										$part_number++;
									}

									// Persist (or clear) the multipart session state.
									if ( $file_done ) {
										$ok = $s3->complete_multipart_upload( $bucket, $region, $key, $upload_id, $parts, $access_key_id, $secret_access_key, $connection_settings );
										if ( is_wp_error( $ok ) ) {
											throw new Exception( $ok->get_error_message() );
										}
										unset( $s3_sessions[ $session_key ] );
									} else {
										$s3_sessions[ $session_key ] = array(
											'upload_id'         => $upload_id,
											'part_bytes'        => (int) $part_bytes,
											'next_part_number'  => (int) $part_number,
											'parts'             => $parts,
										);
									}
								}
							} elseif ( 'google_drive' === $remote_type ) {
								if ( ! class_exists( 'ASENHA_Site_Backup_Google_Drive_Client' ) ) {
									throw new Exception( __( 'Google Drive client is not available.', 'admin-site-enhancements' ) );
								}

								$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
								$client_id = isset( $cfg['client_id'] ) ? sanitize_text_field( (string) $cfg['client_id'] ) : '';
								$client_secret = $locations_store->get_google_drive_client_secret_plaintext( $loc_id );
								$refresh_token = $locations_store->get_google_drive_refresh_token_plaintext( $loc_id );

								if ( '' === $client_id || '' === $client_secret ) {
									throw new Exception( __( 'Google Drive client credentials are missing for the selected remote location.', 'admin-site-enhancements' ) );
								}
								if ( '' === $refresh_token ) {
									throw new Exception( __( 'Google Drive is not connected for the selected remote location.', 'admin-site-enhancements' ) );
								}

								// Cache access token to reduce refresh calls during long sends.
								$access_token = '';
								$token_cache_key = 'asenha_gdrive_access_token_' . $loc_id;
								$token_cache = get_transient( $token_cache_key );
								if ( is_array( $token_cache ) && ! empty( $token_cache['access_token'] ) && ! empty( $token_cache['expires_at'] ) ) {
									$expires_at = (int) $token_cache['expires_at'];
									if ( $expires_at > ( time() + 60 ) ) {
										$access_token = (string) $token_cache['access_token'];
									}
								}
								if ( '' === $access_token ) {
									$gclient = new ASENHA_Site_Backup_Google_Drive_Client();
									$tok = $gclient->refresh_access_token( $client_id, $client_secret, $refresh_token );
									if ( is_wp_error( $tok ) ) {
										throw new Exception( $tok->get_error_message() );
									}
									$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
									$expires_in   = isset( $tok['expires_in'] ) ? max( 0, (int) $tok['expires_in'] ) : 0;
									if ( '' === $access_token ) {
										throw new Exception( __( 'Failed to obtain Google Drive access token.', 'admin-site-enhancements' ) );
									}
									if ( $expires_in > 0 ) {
										set_transient(
											$token_cache_key,
											array(
												'access_token' => $access_token,
												'expires_at'   => time() + $expires_in,
											),
											max( 60, $expires_in )
										);
									}
								}

								$folder_id   = isset( $cfg['folder_id'] ) ? sanitize_text_field( (string) $cfg['folder_id'] ) : '';
								$folder_name = isset( $cfg['folder_name'] ) ? sanitize_text_field( (string) $cfg['folder_name'] ) : '';
								if ( '' === $folder_name ) {
									$folder_name = __( 'ASE Backups', 'admin-site-enhancements' );
								}

								$gclient = isset( $gclient ) && ( $gclient instanceof ASENHA_Site_Backup_Google_Drive_Client )
									? $gclient
									: new ASENHA_Site_Backup_Google_Drive_Client();

								$app_props = array(
									'asenha' => '1',
									'type'   => 'site_backup_folder',
								);
								$folder = $gclient->ensure_backups_folder( $access_token, $folder_id, $folder_name, $app_props );
								if ( is_wp_error( $folder ) ) {
									throw new Exception( $folder->get_error_message() );
								}
								$folder_id_new = isset( $folder['id'] ) ? sanitize_text_field( (string) $folder['id'] ) : '';
								$folder_name_new = isset( $folder['name'] ) ? sanitize_text_field( (string) $folder['name'] ) : $folder_name;
								if ( '' !== $folder_id_new && $folder_id_new !== $folder_id ) {
									// Best-effort persist the folder ID so subsequent runs don't recreate folders.
									$locations_store->update_remote_location( $loc_id, array(
										'config' => array(
											'folder_id'   => $folder_id_new,
											'folder_name' => $folder_name_new,
										),
									) );
									$folder_id = $folder_id_new;
								}
								if ( '' === $folder_id ) {
									throw new Exception( __( 'Google Drive folder is not available for the selected remote location.', 'admin-site-enhancements' ) );
								}

								$session_key = $loc_id . '|' . $artifact_name;
								$session_url = isset( $gdrive_sessions[ $session_key ] ) && is_string( $gdrive_sessions[ $session_key ] ) ? (string) $gdrive_sessions[ $session_key ] : '';

								if ( '' === $session_url || 0 === $offset ) {
									$mime = 'application/octet-stream';
									if ( '.parts.json' === substr( $artifact_name, -strlen( '.parts.json' ) ) ) {
										$mime = 'application/json';
									} elseif ( 'zip' === strtolower( (string) pathinfo( $artifact_name, PATHINFO_EXTENSION ) ) ) {
										$mime = 'application/zip';
									}
									$session_url = $gclient->start_resumable_upload( $access_token, $artifact_name, $folder_id, max( 1, (int) $artifact_size ), $mime );
									if ( is_wp_error( $session_url ) ) {
										throw new Exception( $session_url->get_error_message() );
									}
									$gdrive_sessions[ $session_key ] = (string) $session_url;
								}

								$res = $gclient->upload_resumable_chunk( $session_url, $artifact_path, $offset, $byte_budget, max( 1, (int) $artifact_size ) );
								if ( is_wp_error( $res ) ) {
									throw new Exception( $res->get_error_message() );
								}
								$next_offset = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : $offset;
								$file_done   = ! empty( $res['done'] );
								if ( $file_done ) {
									unset( $gdrive_sessions[ $session_key ] );
								}
							} elseif ( 'dropbox' === $remote_type ) {
								if ( ! class_exists( 'ASENHA_Site_Backup_Dropbox_Client' ) ) {
									throw new Exception( __( 'Dropbox client is not available.', 'admin-site-enhancements' ) );
								}

								$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
								$app_key      = isset( $cfg['app_key'] ) ? sanitize_text_field( (string) $cfg['app_key'] ) : '';
								$app_secret   = $locations_store->get_dropbox_app_secret_plaintext( $loc_id );
								$refresh_token = $locations_store->get_dropbox_refresh_token_plaintext( $loc_id );

								if ( '' === $app_key || '' === $app_secret ) {
									throw new Exception( __( 'Dropbox app credentials are missing for the selected remote location.', 'admin-site-enhancements' ) );
								}
								if ( '' === $refresh_token ) {
									throw new Exception( __( 'Dropbox is not connected for the selected remote location.', 'admin-site-enhancements' ) );
								}

								// Cache access token to reduce refresh calls during long sends.
								$access_token = '';
								$token_cache_key = 'asenha_dropbox_access_token_' . $loc_id;
								$token_cache = get_transient( $token_cache_key );
								if ( is_array( $token_cache ) && ! empty( $token_cache['access_token'] ) && ! empty( $token_cache['expires_at'] ) ) {
									$expires_at = (int) $token_cache['expires_at'];
									if ( $expires_at > ( time() + 60 ) ) {
										$access_token = (string) $token_cache['access_token'];
									}
								}
								if ( '' === $access_token ) {
									$dclient = new ASENHA_Site_Backup_Dropbox_Client();
									$tok = $dclient->refresh_access_token( $app_key, $app_secret, $refresh_token );
									if ( is_wp_error( $tok ) ) {
										throw new Exception( $tok->get_error_message() );
									}
									$access_token = isset( $tok['access_token'] ) ? (string) $tok['access_token'] : '';
									$expires_in   = isset( $tok['expires_in'] ) ? max( 0, (int) $tok['expires_in'] ) : 0;
									if ( '' === $access_token ) {
										throw new Exception( __( 'Failed to obtain Dropbox access token.', 'admin-site-enhancements' ) );
									}
									if ( $expires_in > 0 ) {
										set_transient(
											$token_cache_key,
											array(
												'access_token' => $access_token,
												'expires_at'   => time() + $expires_in,
											),
											max( 60, $expires_in )
										);
									}
								}

								$folder_path = isset( $cfg['folder_path'] ) ? sanitize_text_field( (string) $cfg['folder_path'] ) : '';
								if ( '' === $folder_path ) {
									$folder_path = '/' . sanitize_text_field( __( 'ASE Backups', 'admin-site-enhancements' ) );
								}
								$folder_path = '/' . ltrim( $folder_path, '/' );
								$folder_path = rtrim( $folder_path, '/' );

								$dclient = isset( $dclient ) && ( $dclient instanceof ASENHA_Site_Backup_Dropbox_Client )
									? $dclient
									: new ASENHA_Site_Backup_Dropbox_Client();

								$folder = $dclient->ensure_backups_folder( $access_token, $folder_path );
								if ( is_wp_error( $folder ) ) {
									throw new Exception( $folder->get_error_message() );
								}
								$folder_path_new = isset( $folder['path_display'] ) ? sanitize_text_field( (string) $folder['path_display'] ) : $folder_path;
								$folder_id_new   = isset( $folder['id'] ) ? sanitize_text_field( (string) $folder['id'] ) : '';

								$persist = array();
								if ( '' !== $folder_path_new && $folder_path_new !== $folder_path ) {
									$persist['folder_path'] = $folder_path_new;
								}
								if ( '' !== $folder_id_new && ( ! isset( $cfg['folder_id'] ) || $folder_id_new !== sanitize_text_field( (string) $cfg['folder_id'] ) ) ) {
									$persist['folder_id'] = $folder_id_new;
								}
								if ( ! empty( $persist ) ) {
									// Best-effort persist folder selection so subsequent runs don’t recreate folders.
									$locations_store->update_remote_location( $loc_id, array(
										'config' => $persist,
									) );
								}
								$folder_path = '' !== $folder_path_new ? $folder_path_new : $folder_path;
								if ( '' === $folder_path ) {
									throw new Exception( __( 'Dropbox folder is not available for the selected remote location.', 'admin-site-enhancements' ) );
								}

								$session_key = $loc_id . '|' . $artifact_name;
								$session_id  = isset( $dropbox_sessions[ $session_key ] ) && is_string( $dropbox_sessions[ $session_key ] ) ? sanitize_text_field( (string) $dropbox_sessions[ $session_key ] ) : '';

								$dest_path = ( '/' === $folder_path ) ? ( '/' . $artifact_name ) : ( rtrim( $folder_path, '/' ) . '/' . $artifact_name );

								$res = $dclient->upload_session_send_chunk( $access_token, $session_id, $artifact_path, $offset, $byte_budget, max( 1, (int) $artifact_size ), $dest_path );
								if ( is_wp_error( $res ) ) {
									throw new Exception( $res->get_error_message() );
								}

								$next_offset = isset( $res['next_offset'] ) ? max( 0, (int) $res['next_offset'] ) : $offset;
								$file_done   = ! empty( $res['done'] );

								$new_session_id = isset( $res['session_id'] ) ? sanitize_text_field( (string) $res['session_id'] ) : $session_id;
								if ( '' !== $new_session_id ) {
									$dropbox_sessions[ $session_key ] = $new_session_id;
								}
								if ( $file_done ) {
									unset( $dropbox_sessions[ $session_key ] );
								}
							} else {
								throw new Exception( __( 'Unsupported remote location type.', 'admin-site-enhancements' ) );
							}
						} catch ( Exception $e ) {
							$loc_error = $e->getMessage();

							// Best-effort cleanup: abort any in-flight S3 multipart upload for this artifact.
							if ( in_array( $remote_type, array( 's3', 's3_compatible' ), true ) && class_exists( 'ASENHA_Site_Backup_S3_Client' ) ) {
								$session_key = $loc_id . '|' . $artifact_name;
								$sess = isset( $s3_sessions[ $session_key ] ) && is_array( $s3_sessions[ $session_key ] ) ? $s3_sessions[ $session_key ] : array();
								$upload_id = isset( $sess['upload_id'] ) ? sanitize_text_field( (string) $sess['upload_id'] ) : '';

								if ( '' !== $upload_id && is_array( $remote ) ) {
									$cfg = isset( $remote['config'] ) && is_array( $remote['config'] ) ? $remote['config'] : array();
									$bucket          = isset( $cfg['bucket'] ) ? sanitize_text_field( (string) $cfg['bucket'] ) : '';
									$region          = isset( $cfg['region'] ) ? sanitize_text_field( (string) $cfg['region'] ) : '';
									$prefix          = isset( $cfg['prefix'] ) ? sanitize_text_field( (string) $cfg['prefix'] ) : '';
									$access_key_id   = isset( $cfg['access_key_id'] ) ? sanitize_text_field( (string) $cfg['access_key_id'] ) : '';
									$endpoint_url    = isset( $cfg['endpoint_url'] ) ? esc_url_raw( (string) $cfg['endpoint_url'] ) : '';
									$force_path_style = ! empty( $cfg['force_path_style'] );
									$secret_access_key = ( 's3_compatible' === $remote_type )
										? $locations_store->get_s3_compatible_secret_access_key_plaintext( $loc_id )
										: $locations_store->get_s3_secret_access_key_plaintext( $loc_id );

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
									$key = ( '' !== $prefix ) ? ( $prefix . '/' . $artifact_name ) : $artifact_name;

									if ( '' !== $bucket && '' !== $access_key_id && '' !== $secret_access_key && '' !== $key ) {
										$s3 = new ASENHA_Site_Backup_S3_Client();
										$s3->abort_multipart_upload(
											$bucket,
											$region,
											$key,
											$upload_id,
											$access_key_id,
											$secret_access_key,
											array(
												'endpoint_url'     => $endpoint_url,
												'force_path_style' => $force_path_style,
											)
										);
									}
								}

								unset( $s3_sessions[ $session_key ] );
							}
						}

						// Per-location error: mark failed and continue other locations.
						if ( '' !== $loc_error ) {
							$p['status'] = 'failed';
							$p['error']  = (string) $loc_error;
							$progress_by_location[ $loc_id ] = $p;
							$this->logger->log(
								'backup',
								'warning',
								$loc_error,
								$this->get_backup_log_details(
									$backup_id,
									$backup_type,
									false,
									array(
										'location_id' => $loc_id,
										'remote_type' => $remote_type,
									)
								)
							);
						} else {
							// Stall detection: if an attempted send does not advance offset for long enough, fail the location.
							$stall_attempts = (int) apply_filters( 'asenha_site_backup_remote_send_stall_attempts', 6, $backup_id, $backup_type, $loc_id );
							$stall_seconds  = (int) apply_filters( 'asenha_site_backup_remote_send_stall_seconds', 60, $backup_id, $backup_type, $loc_id );
							$stall_attempts = max( 3, $stall_attempts );
							$stall_seconds  = max( 15, $stall_seconds );

							if ( ! $file_done && $next_offset <= $offset ) {
								$stall_count++;
							} else {
								$stall_count      = 0;
								$last_progress_at = time();
								$p['last_offset'] = (int) $next_offset;
							}

							if ( $stall_count >= $stall_attempts && ( time() - $last_progress_at ) >= $stall_seconds ) {
								$p['status'] = 'failed';
								/* translators: %s: remote location label */
								$p['error']  = sprintf( __( 'Remote sending stalled for %s.', 'admin-site-enhancements' ), ( $labels_by_id[ $loc_id ] ?? __( 'Remote', 'admin-site-enhancements' ) ) );
								$progress_by_location[ $loc_id ] = $p;
								$this->logger->log(
									'backup',
									'warning',
									$p['error'],
									$this->get_backup_log_details(
										$backup_id,
										$backup_type,
										false,
										array(
											'location_id' => $loc_id,
											'remote_type' => $remote_type,
										)
									)
								);
							} else {
								// Advance offsets / indices for this location.
								if ( $file_done ) {
									$file_index++;
									$next_offset = 0;
								}

								$p['file_index']       = (int) $file_index;
								$p['offset']           = (int) $next_offset;
								$p['stall_count']      = (int) $stall_count;
								$p['last_progress_at'] = (int) $last_progress_at;
								$p['status']           = ( $file_index >= count( $artifacts ) ) ? 'completed' : 'sending';

								// Record per-location completion immediately.
								if ( 'completed' === $p['status'] && empty( $p['index_recorded'] ) && class_exists( 'ASENHA_Site_Backup_Archives_Index' ) && '' !== $final_filename_for_index ) {
									$index = new ASENHA_Site_Backup_Archives_Index();
									$index->record_backup_present_in_location( $loc_id, $final_filename_for_index, $final_size_for_index, time(), $artifact_names, $multipart_parts, $index_meta );
									$p['index_recorded'] = true;
								}

								$progress_by_location[ $loc_id ] = $p;
							}
						}
					}
				}
			}

			// Advance round-robin cursor to the next location (wraps).
			if ( $count_locations > 0 && $target_idx >= 0 ) {
				$rr_cursor = ( (int) $target_idx + 1 ) % $count_locations;
			}

			// Compute bytes sent per location and errors map for UI/state.
			$bytes_by_location  = array();
			$errors_by_location = array();
			$any_failed         = false;
			$done_count         = 0;
			$total_locations_nonempty = 0;

			foreach ( $location_ids as $lid ) {
				$lid = sanitize_text_field( (string) $lid );
				if ( '' === $lid ) {
					continue;
				}
				$total_locations_nonempty++;

				$pp = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
				$st = isset( $pp['status'] ) ? (string) $pp['status'] : 'pending';

				$file_i = isset( $pp['file_index'] ) ? max( 0, (int) $pp['file_index'] ) : 0;
				if ( $file_i >= count( $artifacts ) && 'failed' !== $st ) {
					$st = 'completed';
					$pp['status']     = 'completed';
					$pp['file_index'] = count( $artifacts );
					$pp['offset']     = 0;
					$progress_by_location[ $lid ] = $pp;
				}

				if ( 'failed' === $st ) {
					$any_failed = true;
					$done_count++;
				} elseif ( 'completed' === $st ) {
					$done_count++;
				}

				if ( ! empty( $pp['error'] ) && is_string( $pp['error'] ) ) {
					$errors_by_location[ $lid ] = (string) $pp['error'];
				}

				if ( 'completed' === $st ) {
					$bytes_by_location[ $lid ] = (int) $total_per_location;
					continue;
				}

				$off = isset( $pp['offset'] ) ? max( 0, (int) $pp['offset'] ) : 0;
				$sent = 0;
				for ( $i = 0; $i < $file_i; $i++ ) {
					if ( isset( $artifacts[ $i ] ) && is_array( $artifacts[ $i ] ) && isset( $artifacts[ $i ]['size'] ) ) {
						$sent += max( 0, (int) $artifacts[ $i ]['size'] );
					}
				}
				$cur_size = 0;
				if ( isset( $artifacts[ $file_i ] ) && is_array( $artifacts[ $file_i ] ) && isset( $artifacts[ $file_i ]['size'] ) ) {
					$cur_size = max( 0, (int) $artifacts[ $file_i ]['size'] );
				}
				$sent += min( $cur_size > 0 ? $cur_size : $off, $off );
				$bytes_by_location[ $lid ] = max( 0, (int) $sent );
			}

			$is_done = ( $total_locations_nonempty > 0 ) ? ( $done_count >= $total_locations_nonempty ) : true;

			// Overall sent bytes (sum per location).
			$overall_sent = 0;
			foreach ( $location_ids as $lid ) {
				$lid = sanitize_text_field( (string) $lid );
				if ( '' === $lid ) {
					continue;
				}
				$overall_sent += isset( $bytes_by_location[ $lid ] ) ? max( 0, (int) $bytes_by_location[ $lid ] ) : 0;
			}
			$overall_sent = min( $overall_sent, $total_overall );
			$percent      = $total_overall > 0 ? ( $overall_sent / $total_overall ) * 100 : 0;
			if ( $is_done ) {
				$percent      = 100;
				$overall_sent = (int) $total_overall;
			}

			// Build sub-progress for UI (per location), with status suffixes.
			$remote_transfers = array();
			foreach ( $location_ids as $lid ) {
				$lid = sanitize_text_field( (string) $lid );
				if ( '' === $lid ) {
					continue;
				}
				$pp = isset( $progress_by_location[ $lid ] ) && is_array( $progress_by_location[ $lid ] ) ? $progress_by_location[ $lid ] : array();
				$st = isset( $pp['status'] ) ? (string) $pp['status'] : 'pending';
				$suffix = '';
				if ( 'pending' === $st ) {
					$suffix = ' (' . __( 'queued', 'admin-site-enhancements' ) . ')';
				} elseif ( 'sending' === $st ) {
					$suffix = ' (' . __( 'sending', 'admin-site-enhancements' ) . ')';
				} elseif ( 'completed' === $st ) {
					$suffix = ' (' . __( 'completed', 'admin-site-enhancements' ) . ')';
				} elseif ( 'failed' === $st ) {
					$suffix = ' (' . __( 'failed', 'admin-site-enhancements' ) . ')';
				}

				$base_label = isset( $labels_by_id[ $lid ] ) ? (string) $labels_by_id[ $lid ] : __( 'Remote', 'admin-site-enhancements' );
				$sent_bytes = isset( $bytes_by_location[ $lid ] ) ? max( 0, (int) $bytes_by_location[ $lid ] ) : 0;
				$remote_transfers[] = array(
					'label'      => $base_label . $suffix,
					'bytes_sent' => $sent_bytes,
					'total_bytes'=> max( 0, (int) $total_per_location ),
					'location_id'=> $lid,
				);
			}

			$this->update_state( $backup_id, array(
				'current_step'                 => 'sending',
				'message'                      => __( 'Sending archive to remote locations', 'admin-site-enhancements' ),
				'progress'                     => $this->calculate_progress( 'sending', $percent ),
				'updated_at'                   => time(),
				'heartbeat_at'                 => time(),
				'sending_status'               => $is_done ? ( $any_failed ? 'completed_with_errors' : 'completed' ) : 'sending',
				'sending_location_index'       => (int) $target_idx,
				'sending_artifact_index'       => ( '' !== $loc_id && isset( $progress_by_location[ $loc_id ]['file_index'] ) ) ? (int) $progress_by_location[ $loc_id ]['file_index'] : 0,
				'sending_artifact_offset'      => ( '' !== $loc_id && isset( $progress_by_location[ $loc_id ]['offset'] ) ) ? (int) $progress_by_location[ $loc_id ]['offset'] : 0,
				'sending_bytes_by_location'    => $bytes_by_location,
				'sending_progress_by_location' => $progress_by_location,
				'sending_rr_cursor'            => (int) $rr_cursor,
				'sending_errors_by_location'   => $errors_by_location,
				'sending_gdrive_sessions'      => $gdrive_sessions,
				'sending_dropbox_sessions'     => $dropbox_sessions,
				'sending_s3_sessions'          => $s3_sessions,
				'sending_total_bytes_per_location' => (int) $total_per_location,
				'sub_progress'                 => array(
					'label'            => 'sending',
					'current'          => (int) $overall_sent,
					'total'            => (int) $total_overall,
					'remote_transfers' => $remote_transfers,
				),
			) );

			// Done?
			if ( $is_done ) {
				$this->log_remote_sending_phase_finished(
					$backup_id,
					$backup_type,
					$state,
					$location_ids,
					$progress_by_location,
					$any_failed,
					$errors_by_location
				);
				return true;
			}

			// Continue in a subsequent request.
			if ( $allow_spawn ) {
				$this->release_backup_lock();
				$this->helper->spawn_backup_request( $backup_id, $backup_type );
			}
			return false;
		} finally {
			$this->release_backup_lock();
		}
	}

	/**
	 * Decide whether to split the completed ZIP into multipart parts; if so, process splitting chunked.
	 *
	 * Returns false when splitting should continue in another loopback request.
	 * Returns an array with final_filename/final_size when no splitting is needed or when splitting completed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $backup_path
	 * @param string $filename
	 * @param bool   $allow_spawn
	 * @return array|false
	 * @throws Exception On unrecoverable errors.
	 */
	private function maybe_handle_multipart_after_archive( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn ) {
		$backup_path = (string) $backup_path;
		$filename_raw = (string) $filename;
		$filename     = $this->helper->sanitize_backup_filename_basename( $filename_raw );
		if ( '' === $filename ) {
			// Fallback (best-effort). Avoid sanitize_file_name() for multipart names whenever possible.
			$filename = sanitize_file_name( $filename_raw );
		}

		// Refresh state (file-first) so we use the latest settings and offset.
		$state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $state ) {
			$state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			throw new Exception( __( 'Backup state not found.', 'admin-site-enhancements' ) );
		}

		// Determine whether multipart splitting is enabled for this backup.
		$multipart_enabled = ! empty( $state['multipart_enabled'] );
		$part_bytes        = isset( $state['multipart_part_bytes'] ) ? (int) $state['multipart_part_bytes'] : 0;
		$threshold_bytes   = isset( $state['multipart_threshold_bytes'] ) ? (int) $state['multipart_threshold_bytes'] : 0;

		// Filters provide best-effort defaults when UI/settings are not present.
		$multipart_enabled = (bool) apply_filters( 'asenha_site_backup_multipart_enabled', $multipart_enabled, $backup_id, $backup_type );
		$part_bytes        = (int) apply_filters( 'asenha_site_backup_multipart_part_bytes', $part_bytes, $backup_id, $backup_type );
		$threshold_bytes   = (int) apply_filters( 'asenha_site_backup_multipart_threshold_bytes', $threshold_bytes, $backup_id, $backup_type );

		if ( $part_bytes <= 0 ) {
			// Default to 256MB when enabled but not configured.
			$part_bytes = 256 * 1024 * 1024;
		}
		if ( $threshold_bytes <= 0 ) {
			// Default threshold equals part size.
			$threshold_bytes = $part_bytes;
		}

		// Ensure we have a ZIP size to compare against threshold.
		clearstatcache( true, $backup_path );
		$zip_size = ( file_exists( $backup_path ) ) ? (int) filesize( $backup_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

		// If already completed multipart earlier, return the logical final.
		if ( ! empty( $state['multipart_status'] ) && 'completed' === (string) $state['multipart_status'] && ! empty( $state['multipart_meta_filename'] ) ) {
			$final_filename_raw = (string) $state['multipart_meta_filename'];
			$final_filename     = $this->helper->sanitize_backup_filename_basename( $final_filename_raw );
			if ( '' === $final_filename ) {
				// Fallback (best-effort). Avoid sanitize_file_name() for multipart names whenever possible.
				$final_filename = sanitize_file_name( $final_filename_raw );
			}
			$final_size     = isset( $state['multipart_total_bytes'] ) ? (int) $state['multipart_total_bytes'] : 0;
			return array(
				'is_multipart'   => true,
				'final_filename' => $final_filename ? $final_filename : $filename,
				'final_size'     => $final_size > 0 ? $final_size : $zip_size,
			);
		}

		// Not enabled or not large enough: keep single ZIP.
		if ( ! $multipart_enabled || $zip_size <= 0 || $zip_size < $threshold_bytes ) {
			return array(
				'is_multipart'   => false,
				'final_filename' => $filename,
				'final_size'     => $zip_size,
			);
		}

		// Start or continue splitting.
		$split_offset = isset( $state['multipart_split_offset'] ) ? (int) $state['multipart_split_offset'] : 0;

		// Update state to indicate multipart splitting phase (used for resume detection).
		if ( empty( $state['multipart_status'] ) || 'splitting' !== (string) $state['multipart_status'] ) {
			$this->update_state( $backup_id, array(
				'multipart_status'          => 'splitting',
				'multipart_enabled'         => true,
				'multipart_part_bytes'      => $part_bytes,
				'multipart_threshold_bytes' => $threshold_bytes,
				'multipart_split_offset'    => max( 0, $split_offset ),
			) );
		}

		$multipart = new ASENHA_Site_Backup_Multipart();
		$meta      = $multipart->build_meta_from_zip( $backup_path, $backup_type, $part_bytes );
		if ( is_wp_error( $meta ) ) {
			throw new Exception( $meta->get_error_message() );
		}

		// Configure per-request budgets.
		$time_budget_seconds = (int) apply_filters( 'asenha_site_backup_multipart_split_time_budget_seconds', 15, $backup_id, $backup_type );
		$byte_budget         = (int) apply_filters( 'asenha_site_backup_multipart_split_bytes_per_request', 16 * 1024 * 1024, $backup_id, $backup_type ); // 16MB.
		$time_budget_seconds = max( 3, $time_budget_seconds );
		$byte_budget         = max( 1024 * 1024, $byte_budget );

		$split_done = $this->process_multipart_split_phase_chunked(
			$backup_id,
			$backup_type,
			$backup_dir,
			$backup_path,
			$meta,
			$split_offset,
			$time_budget_seconds,
			$byte_budget,
			$allow_spawn
		);

		if ( false === $split_done ) {
			// Will continue in subsequent request.
			return false;
		}

		// Splitting completed: write metadata + delete original ZIP.
		$meta_filename = $multipart->write_meta_file( $backup_dir, $meta );
		if ( is_wp_error( $meta_filename ) ) {
			throw new Exception( $meta_filename->get_error_message() );
		}

		// Validate part files exist with expected sizes (best-effort).
		foreach ( (array) $meta['parts'] as $p ) {
			if ( ! is_array( $p ) || empty( $p['name'] ) ) {
				throw new Exception( __( 'Multipart metadata is invalid.', 'admin-site-enhancements' ) );
			}
			$part_name = sanitize_file_name( (string) $p['name'] );
			$part_size = isset( $p['size'] ) ? (int) $p['size'] : 0;
			$part_path = trailingslashit( $backup_dir ) . $part_name;
			if ( ! file_exists( $part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				throw new Exception( __( 'Backup part file not found after splitting.', 'admin-site-enhancements' ) );
			}
			clearstatcache( true, $part_path );
			$actual = (int) filesize( $part_path );
			if ( $part_size > 0 && $actual !== $part_size ) {
				throw new Exception( __( 'Backup part file is incomplete after splitting.', 'admin-site-enhancements' ) );
			}
		}

		// Delete the original ZIP now that parts and metadata are complete.
		if ( file_exists( $backup_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $backup_path );
		}

		$meta_basename = $this->helper->sanitize_backup_filename_basename( (string) $meta_filename );
		if ( '' === $meta_basename ) {
			// Fallback (best-effort). Avoid sanitize_file_name() for multipart names whenever possible.
			$meta_basename = sanitize_file_name( (string) $meta_filename );
		}

		$this->update_state( $backup_id, array(
			'multipart_status'        => 'completed',
			'multipart_meta_filename' => (string) $meta_filename,
			// Point backup_path at the logical artifact so transfer recovery and other flows can find it.
			'backup_path'             => trailingslashit( $backup_dir ) . $meta_basename,
			'multipart_total_bytes'   => isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : $zip_size,
			'multipart_parts_count'   => isset( $meta['parts'] ) ? count( (array) $meta['parts'] ) : 0,
			'multipart_split_offset'  => isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : $zip_size,
		) );

		return array(
			'is_multipart'   => true,
			'final_filename' => (string) $meta_filename,
			'final_size'     => isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : $zip_size,
		);
	}

	/**
	 * Process multipart split in resumable chunks, respawning loopback requests as needed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $backup_path
	 * @param array  $meta
	 * @param int    $offset
	 * @param int    $time_budget_seconds
	 * @param int    $byte_budget
	 * @param bool   $allow_spawn
	 * @return bool True when splitting is complete; false otherwise.
	 * @throws Exception On unrecoverable errors.
	 */
	private function process_multipart_split_phase_chunked( $backup_id, $backup_type, $backup_dir, $backup_path, $meta, $offset, $time_budget_seconds, $byte_budget, $allow_spawn ) {
		// Acquire a per-backup non-blocking lock to prevent concurrent workers.
		if ( ! $this->acquire_backup_lock( $backup_id, $backup_dir ) ) {
			// Another worker is already running; exit quietly.
			return false;
		}

		try {
			$backup_path = (string) $backup_path;
			if ( empty( $backup_path ) || ! file_exists( $backup_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				throw new Exception( __( 'Backup file not found.', 'admin-site-enhancements' ) );
			}
			if ( ! is_array( $meta ) ) {
				throw new Exception( __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
			}

			$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
			$offset      = max( 0, (int) $offset );

			// Update progress in the archive step so the UI stays consistent (no new step).
			$file_percent = $total_bytes > 0 ? ( $offset / max( $total_bytes, 1 ) ) * 100 : 0;
			$this->update_state( $backup_id, array(
				'current_step' => 'archive',
				'message'      => __( 'Splitting archive', 'admin-site-enhancements' ),
				'progress'     => $this->calculate_progress( 'archive', $file_percent ),
				'multipart_status'       => 'splitting',
				'multipart_split_offset' => $offset,
				'sub_progress' => array(
					'label'   => 'splitting',
					'current' => $offset,
					'total'   => $total_bytes,
				),
			) );

			$multipart = new ASENHA_Site_Backup_Multipart();
			$result    = $multipart->split_zip_chunked(
				$backup_path,
				$backup_dir,
				$meta,
				$offset,
				$time_budget_seconds,
				$byte_budget
			);

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			$next_offset = isset( $result['next_offset'] ) ? (int) $result['next_offset'] : $offset;
			$done        = ! empty( $result['done'] );

			$file_percent = $total_bytes > 0 ? ( $next_offset / max( $total_bytes, 1 ) ) * 100 : 0;
			$this->update_state( $backup_id, array(
				'progress'             => $this->calculate_progress( 'archive', $file_percent ),
				'multipart_split_offset' => $next_offset,
				'sub_progress' => array(
					'label'   => 'splitting',
					'current' => $next_offset,
					'total'   => $total_bytes,
				),
			) );

			if ( ! $done ) {
				// Release lock BEFORE spawning the next request.
				if ( $allow_spawn ) {
					$this->release_backup_lock();
					$this->helper->spawn_backup_request( $backup_id, $backup_type );
				}
				return false;
			}

			return true;
		} finally {
			$this->release_backup_lock();
		}
	}

	/**
	 * Finalize a backup after archive creation (and optional multipart splitting).
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $final_filename
	 * @param int    $final_size
	 * @return bool
	 */
	private function finalize_backup_after_archive( $backup_id, $backup_type, $backup_dir, $temp_dir, $final_filename, $final_size ) {
		$final_filename_raw = (string) $final_filename;
		$final_filename     = $this->helper->sanitize_backup_filename_basename( $final_filename_raw );
		if ( '' === $final_filename ) {
			// Fallback (best-effort). Avoid sanitize_file_name() for multipart names whenever possible.
			$final_filename = sanitize_file_name( $final_filename_raw );
		}
		$final_size     = max( 0, (int) $final_size );

		// Cleanup temp directory.
		$this->update_state( $backup_id, array(
			'current_step' => 'cleanup',
			'message'      => __( 'Cleaning up', 'admin-site-enhancements' ),
			'progress'     => $this->calculate_progress( 'cleanup', 0 ),
			'sub_progress' => array(
				'current' => 0,
				'total'   => 0,
				'label'   => 'finishing',
			),
		) );

		if ( ! empty( $temp_dir ) && is_dir( $temp_dir ) ) {
			$this->file_handler->delete_directory( $temp_dir );
		}

		// Optional: delete local archive artifacts when Local storage is not selected.
		// Safety-first: only delete after remote sending is completed.
		$current_state = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $current_state ) {
			$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( is_array( $current_state ) ) {
			$locations = ( isset( $current_state['locations'] ) && is_array( $current_state['locations'] ) ) ? $current_state['locations'] : array();
			$local_enabled = ! isset( $locations['local_enabled'] ) || (bool) $locations['local_enabled'];
			$remote_ids = ( isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] ) )
				? array_values( array_filter( array_map( 'sanitize_text_field', (array) $locations['remote_location_ids'] ) ) )
				: array();
			$sending_status = isset( $current_state['sending_status'] ) ? (string) $current_state['sending_status'] : '';

			if ( ! $local_enabled ) {
				$sending_ok = empty( $remote_ids ) || ( 'completed' === $sending_status );
				if ( $sending_ok ) {
					$artifacts = array();
					if ( isset( $current_state['sending_artifacts'] ) && is_array( $current_state['sending_artifacts'] ) ) {
						$artifacts = $current_state['sending_artifacts'];
					} else {
						$artifacts = $this->build_local_artifacts_list_for_sending( $backup_id, $backup_dir, $final_filename );
						if ( is_wp_error( $artifacts ) ) {
							$artifacts = array();
						}
					}

					$deleted_any = false;
					foreach ( (array) $artifacts as $a ) {
						if ( ! is_array( $a ) || empty( $a['path'] ) ) {
							continue;
						}
						$path = (string) $a['path'];
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						if ( $path && file_exists( $path ) ) {
							wp_delete_file( $path );
							$deleted_any = true;
						}
					}

					if ( $deleted_any ) {
						$this->update_state( $backup_id, array(
							'local_archive_deleted' => true,
							'updated_at'           => time(),
						) );
					}
				}
			}
		}

		// Update completed state.
		$completed_message = __( 'Backup completed successfully!', 'admin-site-enhancements' );
		$state_for_message = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $state_for_message ) {
			$state_for_message = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		$sending_status_for_message = ( is_array( $state_for_message ) && isset( $state_for_message['sending_status'] ) ) ? (string) $state_for_message['sending_status'] : '';
		if ( 'completed_with_errors' === $sending_status_for_message ) {
			$completed_message = __( 'Backup completed (some remote uploads failed).', 'admin-site-enhancements' );
		}

		$this->update_state( $backup_id, array(
			'status'          => 'completed',
			'current_step'    => 'completed',
			'message'         => $completed_message,
			'progress'        => 100,
			'completed_at'    => time(),
			// Schedule delayed cleanup of backup artifacts (state/lock/temp).
			// Keep the final state available briefly so the UI can read it.
			'cleanup_scheduled_at' => time(),
			'filename'        => $final_filename,
			'file_size'       => $final_size,
			'file_size_human' => $this->helper->format_bytes( $final_size ),
			'sub_progress'    => array(
				'current' => 0,
				'total'   => 0,
				'label'   => 'done',
			),
		) );

		// Best-effort: remove any leftover backup worker lock file now that we are complete.
		// Keep the final state available briefly so the UI can read it; full cleanup is delayed.
		$this->helper->delete_backup_lock_file( $backup_id, $backup_dir );

		// Schedule cleanup (single event) two minutes after completion.
		$next = wp_next_scheduled( 'asenha_cleanup_backup_state', array( $backup_id, $backup_dir ) );
		if ( false === $next ) {
			wp_schedule_single_event(
				time() + ( 2 * MINUTE_IN_SECONDS ),
				'asenha_cleanup_backup_state',
				array( $backup_id, $backup_dir )
			);
		}

		// Get completed stats from state for log message.
		$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $current_state ) {
			$current_state = $this->helper->find_backup_state_file( $backup_id );
		}
		$completed_stats = isset( $current_state['completed_stats'] ) ? $current_state['completed_stats'] : array();

		$backup_method  = ( is_array( $current_state ) && isset( $current_state['backup_method'] ) ) ? $current_state['backup_method'] : 'baseline';
		$completion_log = $this->helper->get_backup_completion_log_data( $backup_type, $backup_method, $final_size, $completed_stats );

		$this->logger->log(
			'backup',
			'completed',
			$completion_log['message'],
			$this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$current_state,
				array_merge(
					array(
						'filename' => $final_filename,
						'size'     => $final_size,
					),
					$completion_log['details']
				)
			)
		);

		// Update archive bookkeeping (local).
		$local_deleted = false;
		$final_state_for_index = $this->helper->find_backup_state_file( $backup_id );
		if ( false === $final_state_for_index ) {
			$final_state_for_index = get_transient( 'asenha_backup_state_' . $backup_id );
		}
		if ( is_array( $final_state_for_index ) && ! empty( $final_state_for_index['local_archive_deleted'] ) ) {
			$local_deleted = true;
		}

		// Index metadata (chain/template) for incremental backups.
		$index_meta = array(
			'backup_id' => $backup_id,
		);
		if ( is_array( $final_state_for_index ) ) {
			if ( ! empty( $final_state_for_index['backup_method'] ) ) {
				$index_meta['backup_method'] = sanitize_key( (string) $final_state_for_index['backup_method'] );
			}
			if ( ! empty( $final_state_for_index['chain_id'] ) ) {
				$index_meta['chain_id'] = sanitize_text_field( (string) $final_state_for_index['chain_id'] );
			}
			if ( ! empty( $final_state_for_index['base_filename'] ) ) {
				$index_meta['base_filename'] = (string) $final_state_for_index['base_filename'];
			}
			if ( ! empty( $final_state_for_index['parent_filename'] ) ) {
				$index_meta['parent_filename'] = (string) $final_state_for_index['parent_filename'];
			}
			if ( array_key_exists( 'sequence', $final_state_for_index ) ) {
				$index_meta['sequence'] = (int) $final_state_for_index['sequence'];
			}
			if ( ! empty( $final_state_for_index['template_id'] ) ) {
				$index_meta['template_id'] = sanitize_text_field( (string) $final_state_for_index['template_id'] );
			}
			if ( ! empty( $final_state_for_index['template_scope_hash'] ) ) {
				$index_meta['template_scope_hash'] = sanitize_text_field( (string) $final_state_for_index['template_scope_hash'] );
			}
			if ( ! empty( $final_state_for_index['policy_id'] ) ) {
				$index_meta['policy_id'] = sanitize_text_field( (string) $final_state_for_index['policy_id'] );
			}
			if ( ! empty( $final_state_for_index['policy_title'] ) ) {
				$index_meta['policy_title'] = sanitize_text_field( (string) $final_state_for_index['policy_title'] );
			}
			if ( ! empty( $final_state_for_index['wp_content_snapshot'] ) ) {
				$index_meta['wp_content_snapshot'] = (string) $final_state_for_index['wp_content_snapshot'];
			}
			$index_meta['archive_encryption_enabled'] = ! empty( $final_state_for_index['archive_encryption_enabled'] );
			$index_meta['archive_passphrase_required'] = ! empty( $final_state_for_index['archive_passphrase_required'] ) || ! empty( $final_state_for_index['archive_encryption_enabled'] );
			if ( ! empty( $final_state_for_index['archive_encryption_algo'] ) ) {
				$index_meta['archive_encryption_algo'] = sanitize_key( (string) $final_state_for_index['archive_encryption_algo'] );
			}

			// Preserve "Split large backups" settings (used to lock incremental split settings).
			$index_meta['multipart_enabled'] = ! empty( $final_state_for_index['multipart_enabled'] );
			if ( array_key_exists( 'multipart_part_bytes', $final_state_for_index ) ) {
				$index_meta['multipart_part_bytes'] = max( 0, (int) $final_state_for_index['multipart_part_bytes'] );
			}

			$backup_method_for_note = isset( $final_state_for_index['backup_method'] ) ? sanitize_key( (string) $final_state_for_index['backup_method'] ) : 'baseline';
			if ( 'incremental' !== $backup_method_for_note && ! empty( $final_state_for_index['note'] ) ) {
				$index_meta['note'] = wp_kses_post( (string) $final_state_for_index['note'] );
			}
		}
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) && ! $local_deleted ) {
			$index = new ASENHA_Site_Backup_Archives_Index();
			$index->record_local_backup_created_with_meta( $final_filename, $final_size, time(), $index_meta );
		}

		// Update archive bookkeeping (remote locations) after successful sending.
		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) && is_array( $final_state_for_index ) ) {
			$locations = ( isset( $final_state_for_index['locations'] ) && is_array( $final_state_for_index['locations'] ) ) ? $final_state_for_index['locations'] : array();
			$remote_ids = ( isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] ) )
				? array_values( array_filter( array_map( 'sanitize_text_field', (array) $locations['remote_location_ids'] ) ) )
				: array();
			$sending_status = isset( $final_state_for_index['sending_status'] ) ? (string) $final_state_for_index['sending_status'] : '';

			if ( ! empty( $remote_ids ) && 'completed' === $sending_status ) {
				$artifact_names = array();
				$multipart_parts = array();
				$meta_suffix     = '.parts.json';
				$is_multipart    = ( $meta_suffix === substr( (string) $final_filename, -strlen( $meta_suffix ) ) );
				if ( isset( $final_state_for_index['sending_artifacts'] ) && is_array( $final_state_for_index['sending_artifacts'] ) ) {
					foreach ( $final_state_for_index['sending_artifacts'] as $a ) {
						if ( is_array( $a ) && isset( $a['name'] ) ) {
							$n = $this->helper->sanitize_backup_filename_basename( (string) $a['name'] );
							if ( '' !== $n ) {
								$artifact_names[] = $n;

								// Persist multipart part sizes into the archives index even when local storage is not used.
								if ( $is_multipart && preg_match( '/\\.part(\\d+)$/', $n, $m ) ) {
									$part_index = isset( $m[1] ) ? (int) $m[1] : 0;
									if ( $part_index > 0 ) {
										$multipart_parts[] = array(
											'index' => (int) $part_index,
											'name'  => $n,
											'size'  => isset( $a['size'] ) ? max( 0, (int) $a['size'] ) : 0,
										);
									}
								}
							}
						}
					}
				} else {
					$artifact_names[] = $this->helper->sanitize_backup_filename_basename( (string) $final_filename );
				}
				$artifact_names = array_values( array_unique( array_filter( $artifact_names ) ) );
				if ( ! empty( $multipart_parts ) ) {
					usort( $multipart_parts, function( $a, $b ) {
						$ai = isset( $a['index'] ) ? (int) $a['index'] : 0;
						$bi = isset( $b['index'] ) ? (int) $b['index'] : 0;
						return $ai - $bi;
					} );
				}

				$index = new ASENHA_Site_Backup_Archives_Index();
				foreach ( $remote_ids as $location_id ) {
					$location_id = sanitize_text_field( (string) $location_id );
					if ( '' === $location_id ) {
						continue;
					}
					$index->record_backup_present_in_location( $location_id, $final_filename, $final_size, time(), $artifact_names, $multipart_parts, $index_meta );
				}

				// If local archive was deleted, ensure index doesn't show it for local.
				if ( $local_deleted ) {
					$index->record_backup_absent_from_location( 'local', $final_filename );
				}
			}
		}

		// Primary retention scheduling: queue enforcement after backup completion for policy-based runs.
		if ( is_array( $final_state_for_index ) && ! empty( $final_state_for_index['policy_id'] ) && class_exists( 'ASENHA_Site_Backup_Admin' ) ) {
			$policy_id = sanitize_text_field( (string) $final_state_for_index['policy_id'] );
			if ( '' !== $policy_id && wp_is_uuid( $policy_id ) ) {
				$admin = new ASENHA_Site_Backup_Admin();
				$admin->schedule_policy_retention_after_completion( $policy_id, 2 * MINUTE_IN_SECONDS );
				$admin->finalize_policy_schedule_after_successful_backup( $policy_id );
			}
		}

		return true;
	}

	/**
	 * Write a resumable archive queue file (JSONL) and return an expected ZIP size estimate
	 * plus bytes metadata for dynamic estimation during archiving.
	 *
	 * Queue format: one JSON array per line:
	 * - New: [relative_path, absolute_path, size, is_compressible]
	 * - Legacy: [relative_path, absolute_path]
	 *
	 * @since 8.7.0
	 *
	 * @param string $queue_path      Absolute path to write.
	 * @param array  $files_to_archive Array of files (relative_path => absolute_path).
	 * @return array Expected ZIP size + metadata.
	 * @throws Exception When queue file cannot be written.
	 */
	private function write_archive_queue_file( $queue_path, $files_to_archive ) {
		$dir = dirname( $queue_path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new Exception( __( 'Failed to create archive queue directory.', 'admin-site-enhancements' ) );
		}

		$no_compress_extensions = $this->helper->get_no_compress_extensions();
		$total_size            = 0;
		$total_bytes_store      = 0;
		$total_bytes_compressible = 0;
		$file_count            = (int) count( $files_to_archive );

		$temp_file = $queue_path . '.tmp.' . wp_rand();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $temp_file, 'w' );
		if ( false === $handle ) {
			throw new Exception( __( 'Failed to create archive queue file.', 'admin-site-enhancements' ) );
		}

		// Ensure manifest/database are queued first for faster validity checks.
		$ordered = array();
		if ( isset( $files_to_archive['manifest.json'] ) ) {
			$ordered['manifest.json'] = $files_to_archive['manifest.json'];
		}
		if ( isset( $files_to_archive['database.sql'] ) ) {
			$ordered['database.sql'] = $files_to_archive['database.sql'];
		}
		foreach ( $files_to_archive as $rel => $abs ) {
			if ( 'manifest.json' === $rel || 'database.sql' === $rel ) {
				continue;
			}
			$ordered[ $rel ] = $abs;
		}

		foreach ( $ordered as $relative_path => $absolute_path ) {
			$size           = 0;
			$is_compressible = true;

			// Best-effort metadata + expected size estimate (skip missing files).
			if ( file_exists( $absolute_path ) ) {
				$size      = (int) filesize( $absolute_path );
				$extension = strtolower( pathinfo( $absolute_path, PATHINFO_EXTENSION ) );
				$is_compressible = ! in_array( $extension, $no_compress_extensions, true );
			}

			// Queue format: [relative_path, absolute_path, size, is_compressible]
			// This enables dynamic expected size estimation during archiving.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite(
				$handle,
				wp_json_encode(
					array(
						(string) $relative_path,
						(string) $absolute_path,
						(int) $size,
						(bool) $is_compressible,
					)
				) . "\n"
			);

			if ( $size > 0 ) {
				if ( $is_compressible ) {
					$total_bytes_compressible += $size;
					$total_size += (int) ( $size * ASENHA_Site_Backup_Archive::COMPRESSION_RATIO );
				} else {
					$total_bytes_store += $size;
					$total_size += $size;
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$renamed = rename( $temp_file, $queue_path );
		if ( ! $renamed ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_file );
			throw new Exception( __( 'Failed to write archive queue file.', 'admin-site-enhancements' ) );
		}

		clearstatcache( true, $queue_path );

		// Add overhead for ZIP headers and central directory.
		$overhead_base     = 1024;
		$overhead_per_file = 100;
		$overhead          = $overhead_base + ( $file_count * $overhead_per_file );
		$expected          = max( $total_size + $overhead, 1024 );

		/**
		 * Return both the best-effort expected ZIP size and a bytes breakdown so the
		 * archive worker can refine the estimate based on observed compression.
		 *
		 * @since 8.7.0
		 *
		 * @return array {
		 *     @type int $expected_size            Expected ZIP size in bytes.
		 *     @type int $total_bytes_store        Total bytes expected to be stored (no compression).
		 *     @type int $total_bytes_compressible Total bytes expected to be compressed (DEFLATE).
		 *     @type int $overhead_base            Base ZIP overhead estimate.
		 *     @type int $overhead_per_file        Per-file ZIP overhead estimate.
		 * }
		 */
		return array(
			'expected_size'            => (int) $expected,
			'total_bytes_store'        => (int) $total_bytes_store,
			'total_bytes_compressible' => (int) $total_bytes_compressible,
			'overhead_base'            => (int) $overhead_base,
			'overhead_per_file'        => (int) $overhead_per_file,
		);
	}

	/**
	 * Log diagnostics when manifest.json cannot be written (for support / host debugging).
	 *
	 * @since 8.7.0
	 *
	 * @param string $manifest_file Absolute path to manifest.json.
	 * @param string $temp_dir      Temp directory path.
	 * @param string $backup_id     Backup ID.
	 * @return void
	 */
	private function log_manifest_write_failure_diagnostics( $manifest_file, $temp_dir, $backup_id ) {
		$manifest_file = (string) $manifest_file;
		$temp_dir      = (string) $temp_dir;
		$backup_id     = sanitize_text_field( (string) $backup_id );

		$dir = dirname( $manifest_file );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(
			'ASE Backup: manifest write failed — '
			. wp_json_encode(
				array(
					'backup_id'          => $backup_id,
					'manifest_file'      => $manifest_file,
					'temp_dir'           => $temp_dir,
					'dir_is_writable'    => ( '' !== $dir && is_dir( $dir ) ) ? (bool) is_writable( $dir ) : null,
					'temp_is_writable'   => ( '' !== $temp_dir && is_dir( $temp_dir ) ) ? (bool) is_writable( $temp_dir ) : null,
					'free_temp_bytes'    => ( '' !== $temp_dir && is_dir( $temp_dir ) && function_exists( 'disk_free_space' ) ) ? @disk_free_space( $temp_dir ) : null,
					'last_php_error'     => function_exists( 'error_get_last' ) ? error_get_last() : null,
				)
			)
		);
	}

	/**
	 * Fail early if the backup volume likely cannot hold the estimated archive size.
	 *
	 * @since 8.7.0
	 *
	 * @param string $temp_dir          Temp working directory.
	 * @param string $backup_dir        Directory containing the output archive.
	 * @param int    $expected_zip_size Estimated final ZIP size (bytes).
	 * @param string $backup_id         Backup ID.
	 * @return void
	 * @throws Exception When free space is below the required threshold.
	 */
	private function assert_sufficient_disk_space_for_backup_archive( $temp_dir, $backup_dir, $expected_zip_size, $backup_id ) {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return;
		}

		$expected_zip_size = max( 0, (int) $expected_zip_size );
		$backup_dir        = (string) $backup_dir;
		$temp_dir          = (string) $temp_dir;
		$backup_id         = sanitize_text_field( (string) $backup_id );

		$margin_bytes = (int) apply_filters( 'asenha_site_backup_disk_preflight_margin_bytes', 32 * 1024 * 1024, $backup_id, $expected_zip_size );
		$margin_bytes = max( 8 * 1024 * 1024, $margin_bytes );

		$mult = (float) apply_filters( 'asenha_site_backup_disk_preflight_expected_multiplier', 1.1, $backup_id, $expected_zip_size );
		$mult = max( 1.0, $mult );

		// When estimate is unknown (0), assume a conservative minimum for the check only.
		$effective_expected = $expected_zip_size > 0 ? $expected_zip_size : ( 32 * 1024 * 1024 );
		$required           = (int) ceil( $effective_expected * $mult ) + $margin_bytes;

		$check_paths = array( $backup_dir );
		$backup_real = ( '' !== $backup_dir && is_dir( $backup_dir ) ) ? @realpath( $backup_dir ) : false;
		$temp_real   = ( '' !== $temp_dir && is_dir( $temp_dir ) ) ? @realpath( $temp_dir ) : false;
		if ( $temp_real && $backup_real && $temp_real !== $backup_real ) {
			$check_paths[] = $temp_dir;
		}

		$check_paths = array_values( array_unique( array_filter( $check_paths ) ) );

		foreach ( $check_paths as $path ) {
			if ( '' === $path || ! is_dir( $path ) ) {
				continue;
			}
			$free = @disk_free_space( $path );
			if ( false === $free ) {
				continue;
			}
			$free = (int) $free;
			if ( $free < $required ) {
				throw new Exception(
					sprintf(
						/* translators: 1: Human readable required space, 2: Human readable free space, 3: Path checked */
						__( 'Not enough free disk space to create this backup safely (needs about %1$s on the same volume as %3$s; about %2$s available). Free space or move the backup directory.', 'admin-site-enhancements' ),
						$this->helper->format_bytes( $required ),
						$this->helper->format_bytes( $free ),
						$path
					)
				);
			}
		}
	}

	/**
	 * Fail early if the backup volume likely cannot hold the merged archive that is about to be packed.
	 *
	 * This is the chunked-pack-phase counterpart to assert_sufficient_disk_space_for_backup_archive().
	 * Unlike the pre-archive check, here we already know the exact total bytes of the on-disk chunk
	 * staging files (archive_chunks_total_size). With chunk eviction enabled during pack, peak transient
	 * disk usage approaches (largest single chunk) + (merged archive size). Without eviction it would
	 * be (sum of all chunks) + (merged archive size). We use a conservative 1.10 multiplier on the
	 * total chunks size plus a 32 MB margin to cover both shapes safely.
	 *
	 * @since 8.7.0
	 *
	 * @param string $temp_dir          Temp working directory (where chunk staging lives).
	 * @param string $backup_dir        Directory containing the output archive.
	 * @param int    $chunks_total_size Total bytes of the on-disk chunk-{NNN}.zip files.
	 * @param string $backup_id         Backup ID.
	 * @return void
	 * @throws Exception When free space is below the required threshold.
	 */
	private function assert_sufficient_disk_space_for_pack( $temp_dir, $backup_dir, $chunks_total_size, $backup_id ) {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return;
		}

		$chunks_total_size = max( 0, (int) $chunks_total_size );
		if ( 0 === $chunks_total_size ) {
			return;
		}

		$backup_dir = (string) $backup_dir;
		$temp_dir   = (string) $temp_dir;
		$backup_id  = sanitize_text_field( (string) $backup_id );

		$margin_bytes = (int) apply_filters( 'asenha_site_backup_pack_preflight_margin_bytes', 32 * 1024 * 1024, $backup_id, $chunks_total_size );
		$margin_bytes = max( 8 * 1024 * 1024, $margin_bytes );

		$mult = (float) apply_filters( 'asenha_site_backup_pack_preflight_expected_multiplier', 1.10, $backup_id, $chunks_total_size );
		$mult = max( 1.0, $mult );

		$required = (int) ceil( $chunks_total_size * $mult ) + $margin_bytes;

		$check_paths = array( $backup_dir );
		$backup_real = ( '' !== $backup_dir && is_dir( $backup_dir ) ) ? @realpath( $backup_dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$temp_real   = ( '' !== $temp_dir && is_dir( $temp_dir ) ) ? @realpath( $temp_dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $temp_real && $backup_real && $temp_real !== $backup_real ) {
			$check_paths[] = $temp_dir;
		}

		$check_paths = array_values( array_unique( array_filter( $check_paths ) ) );

		foreach ( $check_paths as $path ) {
			if ( '' === $path || ! is_dir( $path ) ) {
				continue;
			}
			$free = @disk_free_space( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $free ) {
				continue;
			}
			$free = (int) $free;
			if ( $free < $required ) {
				throw new Exception(
					sprintf(
						/* translators: 1: Human readable required space, 2: Human readable free space, 3: Path checked */
						__( 'Not enough free disk space to merge the backup archive chunks (needs about %1$s on the same volume as %3$s; about %2$s available). Free space on your hosting account, raise your account quota, or move the backup directory and try again.', 'admin-site-enhancements' ),
						$this->helper->format_bytes( $required ),
						$this->helper->format_bytes( $free ),
						$path
					)
				);
			}
		}
	}

	/**
	 * Process the archive phase in resumable chunks, respawning loopback requests as needed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $backup_path
	 * @param string $filename
	 * @param bool   $allow_spawn
	 * @return bool True when archive is complete; false otherwise (worker should exit early).
	 * @throws Exception On unrecoverable errors.
	 */
	private function process_archive_phase_chunked( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn ) {
		// Acquire a per-backup non-blocking lock to prevent concurrent workers.
		if ( ! $this->acquire_backup_lock( $backup_id, $backup_dir ) ) {
			// Another worker is already running; exit quietly.
			return false;
		}

		try {
			// Refresh state (file-first) so we use the latest offset.
			$state = $this->helper->find_backup_state_file( $backup_id );
			if ( false === $state ) {
				$state = get_transient( 'asenha_backup_state_' . $backup_id );
			}
			if ( false === $state || ! is_array( $state ) ) {
				throw new Exception( __( 'Backup state not found.', 'admin-site-enhancements' ) );
			}

			// Decide archive layout once per backup, then route the request to the matching path.
			$archive_layout = isset( $state['archive_layout'] ) ? (string) $state['archive_layout'] : '';
			if ( '' === $archive_layout ) {
				// If this backup is mid-archive on the legacy (pre-chunked) code path, keep it on the
				// single-archive layout so we never mix raw fwrite chunks with libzip-appended bytes
				// already written into $backup_path.
				$resumed_in_progress = isset( $state['archive_offset'] ) && (int) $state['archive_offset'] > 0;
				if ( $resumed_in_progress ) {
					$archive_layout = 'single';
				} else {
					$archive_layout = $this->resolve_archive_layout( $backup_id, $backup_type );
				}
				$this->update_state( $backup_id, array( 'archive_layout' => $archive_layout ) );
				$state['archive_layout'] = $archive_layout;
			}

			if ( 'chunked' === $archive_layout ) {
				$phase = isset( $state['archive_chunked_phase'] ) ? (string) $state['archive_chunked_phase'] : 'append';
				if ( 'done' === $phase ) {
					// Pack already finished in a prior request; let the caller proceed to finalization.
					return true;
				}
				if ( 'pack' === $phase ) {
					return $this->run_chunked_pack_request( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn, $state );
				}
				return $this->run_chunked_append_request( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn, $state );
			}

			return $this->run_archive_append_request_single( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn, $state );
		} finally {
			$this->release_backup_lock();
		}
	}

	/**
	 * Resolve the archive layout to use for this backup.
	 *
	 * The chunked layout is enabled only when high-compatibility mode is active and the
	 * `chunked_archive_enabled` tunable is on (filterable). Once decided, this is sticky
	 * for the lifetime of this backup so resumed requests stay on the same layout.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id   Backup ID.
	 * @param string $backup_type Backup type.
	 * @return string `chunked` or `single`.
	 */
	private function resolve_archive_layout( $backup_id, $backup_type ) {
		$high_compat = (
			function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' )
			&& asenha_site_backup_is_high_compatibility_mode_enabled()
		);
		$chunked_enabled = false;
		if ( $high_compat && function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$chunked_enabled = (bool) asenha_site_backup_get_high_compatibility_value( 'chunked_archive_enabled', false );
		}
		$chunked_enabled = (bool) apply_filters( 'asenha_site_backup_chunked_archive_enabled', $chunked_enabled, $backup_id, $backup_type );

		return $chunked_enabled ? 'chunked' : 'single';
	}

	/**
	 * Run a single-archive (default) append request.
	 *
	 * Mirrors the previous body of process_archive_phase_chunked unchanged.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $backup_path
	 * @param string $filename
	 * @param bool   $allow_spawn
	 * @param array  $state Refreshed backup state (already loaded by the caller).
	 * @return bool True when archive is complete; false otherwise.
	 * @throws Exception On unrecoverable errors.
	 */
	private function run_archive_append_request_single( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn, $state ) {
		$queue_path   = isset( $state['archive_queue_path'] ) ? (string) $state['archive_queue_path'] : '';
		$archive_total  = isset( $state['archive_total'] ) ? (int) $state['archive_total'] : 0;
		$archive_offset = isset( $state['archive_offset'] ) ? (int) $state['archive_offset'] : 0;
		$expected_size  = isset( $state['expected_zip_size'] ) ? (int) $state['expected_zip_size'] : 0;
		$archive_added_files  = isset( $state['archive_added_files'] ) ? (int) $state['archive_added_files'] : 0;
		$archive_missing_files = isset( $state['archive_missing_files'] ) ? (int) $state['archive_missing_files'] : 0;
		$archive_failed_files  = isset( $state['archive_failed_files'] ) ? (int) $state['archive_failed_files'] : 0;
		$archive_skipped_lines = isset( $state['archive_skipped_lines'] ) ? (int) $state['archive_skipped_lines'] : 0;
		$archive_volatile_sample = $this->get_capped_archive_volatile_sample_from_state( $state );
		$archive_total_bytes_store        = isset( $state['archive_total_bytes_store'] ) ? (int) $state['archive_total_bytes_store'] : 0;
		$archive_total_bytes_compressible = isset( $state['archive_total_bytes_compressible'] ) ? (int) $state['archive_total_bytes_compressible'] : 0;
		$archive_processed_bytes_store        = isset( $state['archive_processed_bytes_store'] ) ? (int) $state['archive_processed_bytes_store'] : 0;
		$archive_processed_bytes_compressible = isset( $state['archive_processed_bytes_compressible'] ) ? (int) $state['archive_processed_bytes_compressible'] : 0;
		$zip_overhead_base     = isset( $state['archive_zip_overhead_base'] ) ? (int) $state['archive_zip_overhead_base'] : 1024;
		$zip_overhead_per_file = isset( $state['archive_zip_overhead_per_file'] ) ? (int) $state['archive_zip_overhead_per_file'] : 100;
		$dynamic_estimate_enabled = (
			isset( $state['archive_total_bytes_store'] )
			|| isset( $state['archive_total_bytes_compressible'] )
			|| isset( $state['archive_processed_bytes_store'] )
			|| isset( $state['archive_processed_bytes_compressible'] )
			|| isset( $state['archive_zip_overhead_base'] )
			|| isset( $state['archive_zip_overhead_per_file'] )
		);
		$archive_encryption_enabled = ! empty( $state['archive_encryption_enabled'] );
		$zip_diagnostic_mode        = ! empty( $state['zip_diagnostic_mode'] );
		$archive_encryption_context = array(
			'enabled'    => false,
			'passphrase' => '',
		);

		if ( empty( $queue_path ) || ! file_exists( $queue_path ) || $archive_total <= 0 ) {
			throw new Exception( __( 'Archive queue is missing or invalid.', 'admin-site-enhancements' ) );
		}

		if ( $archive_encryption_enabled ) {
			$archive_encryption_context = $this->prepare_archive_encryption_context( $backup_id, $backup_type, $backup_dir, $state );
		}

		// Compute current archive-step progress based on offset so we don't regress each chunk.
		$file_percent = $archive_total > 0 ? ( $archive_offset / max( $archive_total, 1 ) ) * 100 : 0;

		// Preserve last-known ZIP size so the UI doesn't flash back to "0 B / ~X (0%)"
		// at the start of each chunked loopback request before we calculate the new zip_size.
		$prev_zip_size = 0;
		if ( isset( $state['sub_progress'] ) && is_array( $state['sub_progress'] ) && isset( $state['sub_progress']['zip_size'] ) ) {
			$prev_zip_size = (int) $state['sub_progress']['zip_size'];
		} elseif ( ! empty( $backup_path ) && file_exists( $backup_path ) ) {
			clearstatcache( true, $backup_path );
			$prev_zip_size = (int) filesize( $backup_path );
		}

		$this->update_state( $backup_id, array(
			'current_step' => 'archive',
			'message'      => __( 'Creating archive', 'admin-site-enhancements' ),
			'progress'     => $this->calculate_progress( 'archive', $file_percent ),
			'updated_at'   => time(),
			'heartbeat_at' => time(), // Heartbeat for stall detection.
			// Archive completeness counters (accumulated across chunks).
			'archive_added_files'   => $archive_added_files,
			'archive_missing_files' => $archive_missing_files,
			'archive_failed_files'  => $archive_failed_files,
			'archive_skipped_lines' => $archive_skipped_lines,
			'archive_volatile_sample' => $archive_volatile_sample,
			'sub_progress' => array(
				'label'         => 'finalizing',
				'current'       => $archive_offset,
				'total'         => $archive_total,
				'zip_size'      => $prev_zip_size,
				'expected_size' => $expected_size,
			),
		) );

		// Configure per-request budget.
		$time_budget_seconds = (int) apply_filters( 'asenha_site_backup_archive_time_budget_seconds', 15, $backup_id, $backup_type );
		$max_files           = (int) apply_filters( 'asenha_site_backup_archive_files_per_request', 250, $backup_id, $backup_type );
		$time_budget_seconds = max( 3, $time_budget_seconds );
		$max_files           = max( 1, $max_files );

		$no_compress_extensions = $this->helper->get_no_compress_extensions();

		$result = $this->archive->append_from_queue(
			$backup_path,
			$queue_path,
			$archive_offset,
			$archive_total,
			$no_compress_extensions,
			$expected_size,
			$time_budget_seconds,
			$max_files,
			array( $this, 'is_cancelled' ),
			$backup_id,
			array( $this, 'archive_progress_callback' ),
			$archive_encryption_context,
			$zip_diagnostic_mode
		);

		if ( is_wp_error( $result ) ) {
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $result, 'archive_append' );
			throw new Exception( $result->get_error_message() );
		}

		$next_offset = isset( $result['next_offset'] ) ? (int) $result['next_offset'] : $archive_offset;
		$zip_size    = isset( $result['zip_size'] ) ? (int) $result['zip_size'] : 0;
		$done        = ! empty( $result['done'] );
		$chunk_added  = isset( $result['added_files'] ) ? (int) $result['added_files'] : 0;
		$chunk_missing = isset( $result['missing_files'] ) ? (int) $result['missing_files'] : 0;
		$chunk_failed  = isset( $result['failed_additions'] ) ? (int) $result['failed_additions'] : 0;
		$chunk_skipped = isset( $result['skipped_lines'] ) ? (int) $result['skipped_lines'] : 0;
		$chunk_sample  = ( isset( $result['volatile_sample'] ) && is_array( $result['volatile_sample'] ) ) ? $result['volatile_sample'] : array();
		$database_sql_added = ! empty( $result['database_sql_added'] );
		$chunk_added_bytes_store        = isset( $result['added_bytes_store'] ) ? (int) $result['added_bytes_store'] : 0;
		$chunk_added_bytes_compressible = isset( $result['added_bytes_compressible'] ) ? (int) $result['added_bytes_compressible'] : 0;
		$chunk_missing_bytes_store        = isset( $result['missing_bytes_store'] ) ? (int) $result['missing_bytes_store'] : 0;
		$chunk_missing_bytes_compressible = isset( $result['missing_bytes_compressible'] ) ? (int) $result['missing_bytes_compressible'] : 0;
		$chunk_failed_bytes_store        = isset( $result['failed_bytes_store'] ) ? (int) $result['failed_bytes_store'] : 0;
		$chunk_failed_bytes_compressible = isset( $result['failed_bytes_compressible'] ) ? (int) $result['failed_bytes_compressible'] : 0;

		$archive_added_files  += $chunk_added;
		$archive_missing_files += $chunk_missing;
		$archive_failed_files  += $chunk_failed;
		$archive_skipped_lines += $chunk_skipped;

		if ( ! empty( $chunk_sample ) ) {
			foreach ( $chunk_sample as $sample_entry ) {
				if ( count( $archive_volatile_sample ) >= 20 ) {
					break;
				}
				if ( is_array( $sample_entry ) ) {
					$archive_volatile_sample[] = $sample_entry;
				}
			}
		}

		if ( $dynamic_estimate_enabled ) {
			// Track bytes for dynamic expected size estimation.
			$archive_processed_bytes_store        += max( 0, $chunk_added_bytes_store );
			$archive_processed_bytes_compressible += max( 0, $chunk_added_bytes_compressible );

			// Exclude missing/failed files from the totals so the estimate converges toward reality.
			$archive_total_bytes_store = max(
				0,
				$archive_total_bytes_store - max( 0, $chunk_missing_bytes_store ) - max( 0, $chunk_failed_bytes_store )
			);
			$archive_total_bytes_compressible = max(
				0,
				$archive_total_bytes_compressible - max( 0, $chunk_missing_bytes_compressible ) - max( 0, $chunk_failed_bytes_compressible )
			);

			// Recompute expected ZIP size using observed compression ratio (once per chunk).
			$expected_final_file_count = max( 0, $archive_total - $archive_missing_files - $archive_failed_files );
			$zip_overhead_total        = max( 0, $zip_overhead_base ) + ( $expected_final_file_count * max( 0, $zip_overhead_per_file ) );
			$zip_overhead_so_far       = max( 0, $zip_overhead_base ) + ( $archive_added_files * max( 0, $zip_overhead_per_file ) );

			$ratio = ASENHA_Site_Backup_Archive::COMPRESSION_RATIO;
			$min_compressible_sample_bytes = 1024 * 1024; // 1MB.
			if ( $archive_processed_bytes_compressible >= $min_compressible_sample_bytes && $zip_size > 0 ) {
				// Approximate compressed payload bytes by removing overhead and stored payload bytes.
				$compressed_payload_estimate = $zip_size - $zip_overhead_so_far - $archive_processed_bytes_store;
				if ( $compressed_payload_estimate > 0 ) {
					$observed_ratio = $compressed_payload_estimate / max( 1, $archive_processed_bytes_compressible );
					// Clamp to a safe range to avoid extreme/jittery estimates.
					$ratio = min( 1.5, max( 0.05, (float) $observed_ratio ) );
				}
			}

			$expected_size = (int) max(
				$zip_size,
				$zip_overhead_total
					+ $archive_total_bytes_store
					+ ( $archive_total_bytes_compressible * $ratio )
			);
		}

		$file_percent = $archive_total > 0 ? ( $next_offset / max( $archive_total, 1 ) ) * 100 : 0;
		$database_sql_state_updates = $this->build_database_sql_archive_state_updates( $backup_type, $state, $next_offset, $chunk_sample, $database_sql_added );

		$archive_state_updates = array(
			'archive_offset' => $next_offset,
			'archive_total'  => $archive_total,
			// Archive completeness counters (accumulated across chunks).
			'archive_added_files'   => $archive_added_files,
			'archive_missing_files' => $archive_missing_files,
			'archive_failed_files'  => $archive_failed_files,
			'archive_skipped_lines' => $archive_skipped_lines,
			'archive_volatile_sample' => $archive_volatile_sample,
			'updated_at'     => time(),
			'progress'       => $this->calculate_progress( 'archive', $file_percent ),
			'sub_progress'   => array(
				'label'         => 'finalizing',
				'current'       => $next_offset,
				'total'         => $archive_total,
				'zip_size'      => $zip_size,
				'expected_size' => $expected_size,
			),
		);

		if ( $dynamic_estimate_enabled ) {
			$archive_state_updates['archive_total_bytes_store']        = $archive_total_bytes_store;
			$archive_state_updates['archive_total_bytes_compressible'] = $archive_total_bytes_compressible;
			$archive_state_updates['archive_processed_bytes_store']        = $archive_processed_bytes_store;
			$archive_state_updates['archive_processed_bytes_compressible'] = $archive_processed_bytes_compressible;
			$archive_state_updates['expected_zip_size'] = $expected_size;
		}
		if ( ! empty( $database_sql_state_updates ) ) {
			$archive_state_updates = array_merge( $archive_state_updates, $database_sql_state_updates );
		}

		$this->update_state( $backup_id, $archive_state_updates );
		$state_for_verify = is_array( $state ) ? array_merge( $state, $archive_state_updates ) : $archive_state_updates;

		if ( ! $done ) {
			// Release lock BEFORE spawning the next request (same pattern as restore chunking).
			if ( $allow_spawn ) {
				$this->release_backup_lock();
				$this->helper->spawn_backup_request( $backup_id, $backup_type );
			}
			return false;
		}

		// Rewrite manifest.json inside the archive to include final archive counters.
		$rewrite = $this->archive->update_manifest_counters( $backup_path, array(
			'expected_file_count'       => $archive_total,
			'archived_file_count'       => $archive_added_files,
			'missing_file_count'        => $archive_missing_files,
			'failed_additions_count'    => $archive_failed_files,
			'skipped_lines_count'       => $archive_skipped_lines,
		) );
		if ( is_wp_error( $rewrite ) ) {
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state_for_verify, $rewrite, 'archive_manifest' );
			throw new Exception( $rewrite->get_error_message() );
		}

		$state_for_verify = $this->maybe_confirm_queued_database_sql_from_archive( $backup_id, $backup_path, $backup_type, $state_for_verify );
		$database_sql_archive_error = $this->get_required_database_sql_archive_error( $backup_type, $state_for_verify );
		if ( is_wp_error( $database_sql_archive_error ) ) {
			$sql_status = isset( $state_for_verify['archive_database_sql_status'] ) ? sanitize_key( (string) $state_for_verify['archive_database_sql_status'] ) : '';
			if ( ! in_array( $sql_status, array( 'missing', 'failed', 'skipped' ), true ) ) {
				$database_sql_archive_error = new WP_Error(
					'database_missing',
					__( 'Archive is missing database.sql.', 'admin-site-enhancements' ),
					$this->get_database_sql_archive_diagnostics( $state_for_verify )
				);
			}
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state_for_verify, $database_sql_archive_error, 'archive_database_sql_preverify' );
			throw new Exception( $database_sql_archive_error->get_error_message() );
		}

		// Final verification: ensure the archive is structurally valid and complete.
		$verify_args = array(
			'expected_file_count'        => $archive_total,
			'require_database'           => in_array( $backup_type, array( 'full', 'database' ), true ),
			'fail_on_missing_or_failed'  => true,
		);
		$min_sql = $this->helper->get_min_database_sql_uncompressed_bytes_for_verify( $state );
		if ( $min_sql > 0 ) {
			$verify_args['min_database_sql_uncompressed_bytes'] = $min_sql;
		}
		// Optional verify-time tolerance for volatile files (cache plugins, sessions, transient files
		// removed during the backup window).
		$verify_args = array_merge(
			$verify_args,
			$this->build_verify_volatile_diagnostic_args( $state_for_verify ),
			$this->build_verify_volatile_tolerance_args( $archive_total )
		);

		$verify = $this->archive->verify_archive( $backup_path, $verify_args );
		if ( is_wp_error( $verify ) ) {
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state_for_verify, $verify, 'archive_verify' );
			throw new Exception( $verify->get_error_message() );
		}
		// Soft-pass: verify_archive() returns the counter array (instead of true) when missing/failed/skipped
		// were within the tolerance ceiling. We treat it as success but log a warning so the operator can
		// review the affected paths in the structured log.
		if ( is_array( $verify ) ) {
			$this->log_verify_volatile_soft_pass( $backup_id, $backup_type, $state_for_verify, $verify, 'archive_verify' );
		}

		return true;
	}

	/**
	 * Run a single chunked-append request.
	 *
	 * Each request creates one fresh chunk-{NNN}.zip in the chunks staging directory,
	 * advances the queue offset, and persists state. When the queue is exhausted the
	 * manifest counters are written into chunk-001 (small, safe to close) and the
	 * backup transitions into the chunked pack phase.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $backup_path
	 * @param string $filename
	 * @param bool   $allow_spawn
	 * @param array  $state Refreshed backup state.
	 * @return bool False if the worker should exit and another request will continue; true on full completion.
	 * @throws Exception On unrecoverable errors.
	 */
	private function run_chunked_append_request( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn, $state ) {
		if ( ! $this->claim_chunked_archive_worker( $backup_id ) ) {
			return false;
		}

		$queue_path     = isset( $state['archive_queue_path'] ) ? (string) $state['archive_queue_path'] : '';
		$archive_total  = isset( $state['archive_total'] ) ? (int) $state['archive_total'] : 0;
		$archive_offset = isset( $state['archive_offset'] ) ? (int) $state['archive_offset'] : 0;
		$expected_size  = isset( $state['expected_zip_size'] ) ? (int) $state['expected_zip_size'] : 0;
		$archive_added_files   = isset( $state['archive_added_files'] ) ? (int) $state['archive_added_files'] : 0;
		$archive_missing_files = isset( $state['archive_missing_files'] ) ? (int) $state['archive_missing_files'] : 0;
		$archive_failed_files  = isset( $state['archive_failed_files'] ) ? (int) $state['archive_failed_files'] : 0;
		$archive_skipped_lines = isset( $state['archive_skipped_lines'] ) ? (int) $state['archive_skipped_lines'] : 0;
		$archive_volatile_sample = isset( $state['archive_volatile_sample'] ) && is_array( $state['archive_volatile_sample'] )
			? array_values( $state['archive_volatile_sample'] )
			: array();

		$archive_encryption_enabled = ! empty( $state['archive_encryption_enabled'] );
		$zip_diagnostic_mode        = ! empty( $state['zip_diagnostic_mode'] );
		$archive_encryption_context = array(
			'enabled'    => false,
			'passphrase' => '',
		);

		if ( empty( $queue_path ) || ! file_exists( $queue_path ) || $archive_total <= 0 ) {
			throw new Exception( __( 'Archive queue is missing or invalid.', 'admin-site-enhancements' ) );
		}

		if ( $archive_encryption_enabled ) {
			$archive_encryption_context = $this->prepare_archive_encryption_context( $backup_id, $backup_type, $backup_dir, $state );
		}

		// Set up the chunks staging directory and the running chunk index.
		$chunks_dir = isset( $state['archive_chunks_dir'] ) ? (string) $state['archive_chunks_dir'] : '';
		if ( '' === $chunks_dir ) {
			$chunks_dir = rtrim( $temp_dir, '/\\' ) . '/archive_chunks';
		}
		if ( ! is_dir( $chunks_dir ) && ! wp_mkdir_p( $chunks_dir ) ) {
			throw new Exception( __( 'Failed to create archive chunks staging directory.', 'admin-site-enhancements' ) );
		}

		$chunks_files = isset( $state['archive_chunks_files'] ) && is_array( $state['archive_chunks_files'] )
			? array_values( $state['archive_chunks_files'] )
			: array();
		$chunks_total_size = isset( $state['archive_chunks_total_size'] ) ? (int) $state['archive_chunks_total_size'] : 0;
		// Chunks are 1-based; chunks_index is the next chunk to write.
		$chunks_index = isset( $state['archive_chunks_index'] ) ? max( 1, (int) $state['archive_chunks_index'] ) : 1;

		// Refresh the UI before the work to keep heartbeat fresh and zip_size stable.
		$file_percent = $archive_total > 0 ? ( $archive_offset / max( $archive_total, 1 ) ) * 100 : 0;
		$prev_zip_size = $chunks_total_size;
		if ( 0 === $prev_zip_size && isset( $state['sub_progress'] ) && is_array( $state['sub_progress'] ) && isset( $state['sub_progress']['zip_size'] ) ) {
			$prev_zip_size = (int) $state['sub_progress']['zip_size'];
		}

		$this->update_state( $backup_id, array(
			'current_step'                 => 'archive',
			'message'                      => __( 'Creating archive', 'admin-site-enhancements' ),
			'progress'                     => $this->calculate_progress( 'archive', $file_percent ),
			'updated_at'                   => time(),
			'heartbeat_at'                 => time(),
			'archive_layout'               => 'chunked',
			'archive_chunked_phase'        => 'append',
			'archive_chunks_dir'           => $chunks_dir,
			'archive_chunks_index'         => $chunks_index,
			'archive_added_files'          => $archive_added_files,
			'archive_missing_files'        => $archive_missing_files,
			'archive_failed_files'         => $archive_failed_files,
			'sub_progress'                 => array(
				'label'         => 'finalizing',
				'current'       => $archive_offset,
				'total'         => $archive_total,
				'zip_size'      => $prev_zip_size,
				'expected_size' => $expected_size,
			),
		) );

		// Resolve per-request budgets (chunked path uses the same files-per-request and time budget filters).
		$time_budget_seconds = (int) apply_filters( 'asenha_site_backup_archive_time_budget_seconds', 15, $backup_id, $backup_type );
		$max_files           = (int) apply_filters( 'asenha_site_backup_archive_files_per_request', 250, $backup_id, $backup_type );
		$time_budget_seconds = max( 3, $time_budget_seconds );
		$max_files           = max( 1, $max_files );

		$chunk_size_budget_bytes = 0;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$chunk_size_budget_bytes = (int) asenha_site_backup_get_high_compatibility_value( 'chunked_archive_chunk_size_bytes', 128 * 1024 * 1024 );
		}
		$chunk_size_budget_bytes = (int) apply_filters( 'asenha_site_backup_chunked_archive_chunk_size_bytes', $chunk_size_budget_bytes, $backup_id, $backup_type );
		$chunk_size_budget_bytes = max( 16 * 1024 * 1024, (int) $chunk_size_budget_bytes );

		// Hard cap on per-entry size for the chunked path. Files exceeding this size
		// would either re-enter the libzip close-failure size class or trigger ZIP64.
		$max_entry_size_bytes = 0;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$max_entry_size_bytes = (int) asenha_site_backup_get_high_compatibility_value( 'chunked_archive_max_entry_size_bytes', 1024 * 1024 * 1024 );
		}
		$max_entry_size_bytes = (int) apply_filters( 'asenha_site_backup_chunked_archive_max_entry_size_bytes', $max_entry_size_bytes, $backup_id, $backup_type );
		// Floor: never allow a cap below 64 MB to avoid bailing on routine media files.
		if ( $max_entry_size_bytes > 0 ) {
			$max_entry_size_bytes = max( 64 * 1024 * 1024, $max_entry_size_bytes );
		}

		// Higher per-entry cap reserved for database.sql, which is highly compressible (mysqldump
		// output deflates 8-15 times typically) and mandatory for restore. The global 1 GB cap
		// would otherwise reject multi-GB dumps whose resulting chunk would actually be small.
		$database_sql_max_entry_size_bytes = 0;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$database_sql_max_entry_size_bytes = (int) asenha_site_backup_get_high_compatibility_value(
				'chunked_archive_database_sql_max_entry_size_bytes',
				( 4 * 1024 * 1024 * 1024 ) - ( 4 * 1024 * 1024 )
			);
		}
		$database_sql_max_entry_size_bytes = (int) apply_filters(
			'asenha_site_backup_chunked_archive_database_sql_max_entry_size_bytes',
			$database_sql_max_entry_size_bytes,
			$backup_id,
			$backup_type
		);
		// Floor: SQL cap must never be lower than the global per-entry cap. A 0 means "fall back
		// to the global cap", so the call site treats it as no-special-case for database.sql.
		if ( $database_sql_max_entry_size_bytes > 0 && $max_entry_size_bytes > 0 ) {
			$database_sql_max_entry_size_bytes = max( $max_entry_size_bytes, $database_sql_max_entry_size_bytes );
		}
		// Ceiling: cannot exceed the ZIP32 per-entry uncompressed-size 32-bit field (0xFFFFFFFF).
		// We use a 4 MB safety margin so the LFH/CDH uncompressed_size field stays well clear of
		// the 32-bit boundary even after future internal arithmetic.
		$zip32_entry_ceiling = ( 4 * 1024 * 1024 * 1024 ) - ( 4 * 1024 * 1024 );
		if ( $database_sql_max_entry_size_bytes > $zip32_entry_ceiling ) {
			$database_sql_max_entry_size_bytes = $zip32_entry_ceiling;
		}

		$no_compress_extensions = $this->helper->get_no_compress_extensions();

		// Another worker may have committed this chunk index while we were preparing the request.
		// Do not reopen that zip with OVERWRITE, or a failed close would delete a chunk pack still needs.
		$fresh_append_state = $this->read_authoritative_backup_state( $backup_id );
		$fresh_chunks_files = ( isset( $fresh_append_state['archive_chunks_files'] ) && is_array( $fresh_append_state['archive_chunks_files'] ) )
			? array_values( $fresh_append_state['archive_chunks_files'] )
			: array();
		$fresh_chunks_index = isset( $fresh_append_state['archive_chunks_index'] ) ? max( 1, (int) $fresh_append_state['archive_chunks_index'] ) : 1;
		if ( $fresh_chunks_index > $chunks_index || null !== $this->find_recorded_chunk_by_index( $fresh_chunks_files, $chunks_index ) ) {
			if ( $allow_spawn ) {
				$this->release_backup_lock();
				$this->helper->spawn_backup_request( $backup_id, $backup_type );
			}
			return false;
		}

		$result = $this->archive->append_to_chunked_archive(
			$chunks_dir,
			$chunks_index,
			$queue_path,
			$archive_offset,
			$archive_total,
			$no_compress_extensions,
			$time_budget_seconds,
			$max_files,
			$chunk_size_budget_bytes,
			array( $this, 'is_cancelled' ),
			$backup_id,
			$archive_encryption_context,
			$zip_diagnostic_mode,
			$max_entry_size_bytes,
			$database_sql_max_entry_size_bytes
		);

		if ( is_wp_error( $result ) ) {
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $result, 'archive_append_chunked' );
			throw new Exception( $result->get_error_message() );
		}

		$next_offset    = isset( $result['next_offset'] ) ? (int) $result['next_offset'] : $archive_offset;
		$queue_done     = ! empty( $result['done'] );
		$chunk_path     = isset( $result['chunk_path'] ) ? (string) $result['chunk_path'] : '';
		$chunk_size     = isset( $result['chunk_size'] ) ? (int) $result['chunk_size'] : 0;
		$chunk_added    = isset( $result['added_files'] ) ? (int) $result['added_files'] : 0;
		$chunk_missing  = isset( $result['missing_files'] ) ? (int) $result['missing_files'] : 0;
		$chunk_failed   = isset( $result['failed_additions'] ) ? (int) $result['failed_additions'] : 0;
		$chunk_skipped  = isset( $result['skipped_lines'] ) ? (int) $result['skipped_lines'] : 0;
		$chunk_sample   = ( isset( $result['volatile_sample'] ) && is_array( $result['volatile_sample'] ) ) ? $result['volatile_sample'] : array();
		$database_sql_added = ! empty( $result['database_sql_added'] );

		$archive_added_files   += $chunk_added;
		$archive_missing_files += $chunk_missing;
		$archive_failed_files  += $chunk_failed;
		$archive_skipped_lines += $chunk_skipped;

		// Append chunked sample entries (capped at 20 across the whole append phase).
		if ( ! empty( $chunk_sample ) ) {
			foreach ( $chunk_sample as $sample_entry ) {
				if ( count( $archive_volatile_sample ) >= 20 ) {
					break;
				}
				if ( is_array( $sample_entry ) ) {
					$archive_volatile_sample[] = $sample_entry;
				}
			}
		}

		// Record the just-written chunk and advance the chunk index for the next request.
		// An empty trailing request (no queue lines consumed and no files added) is not a chunk.
		// A close that reports success without leaving a real zip must fail here, before pack
		// discovers a hole in archive_chunks_files.
		$queue_offset_start = $archive_offset;
		$queue_offset_end   = $next_offset;
		if ( '' !== $chunk_path ) {
			clearstatcache( true, $chunk_path );
		}
		if ( '' !== $chunk_path && file_exists( $chunk_path ) ) {
			$chunk_size = (int) filesize( $chunk_path );
		} else {
			$chunk_size = 0;
		}
		$chunk_range_empty = ( $queue_offset_end <= $queue_offset_start );
		if ( 0 === $chunk_added && $chunk_range_empty ) {
			if ( '' !== $chunk_path && file_exists( $chunk_path ) ) {
				wp_delete_file( $chunk_path );
			}
		} elseif ( '' === $chunk_path || ! file_exists( $chunk_path ) || $chunk_size < 22 ) {
			throw new Exception( __( 'Failed to write a backup chunk archive to disk. Check that the hosting account has free disk space, then try again.', 'admin-site-enhancements' ) );
		} else {
			$chunks_files[]     = array(
				'path'               => $chunk_path,
				'size'               => $chunk_size,
				'file_count'         => $chunk_added,
				'index'              => $chunks_index,
				'queue_offset_start' => $queue_offset_start,
				'queue_offset_end'   => $queue_offset_end,
			);
			$chunks_total_size += max( 0, $chunk_size );
			$chunks_index++;
		}

		$file_percent = $archive_total > 0 ? ( $next_offset / max( $archive_total, 1 ) ) * 100 : 0;
		$database_sql_state_updates = $this->build_database_sql_archive_state_updates( $backup_type, $state, $next_offset, $chunk_sample, $database_sql_added );

		$state_updates = array(
			'archive_offset'             => $next_offset,
			'archive_total'              => $archive_total,
			'archive_added_files'        => $archive_added_files,
			'archive_missing_files'      => $archive_missing_files,
			'archive_failed_files'       => $archive_failed_files,
			'archive_skipped_lines'      => $archive_skipped_lines,
			'archive_volatile_sample'    => $archive_volatile_sample,
			'archive_chunks_files'       => $chunks_files,
			'archive_chunks_total_size'  => $chunks_total_size,
			'archive_chunks_index'       => $chunks_index,
			'updated_at'                 => time(),
			'heartbeat_at'               => time(),
			'progress'                   => $this->calculate_progress( 'archive', $file_percent ),
			'sub_progress'               => array(
				'label'         => 'finalizing',
				'current'       => $next_offset,
				'total'         => $archive_total,
				'zip_size'      => $chunks_total_size,
				'expected_size' => $expected_size,
			),
		);
		if ( ! empty( $database_sql_state_updates ) ) {
			$state_updates = array_merge( $state_updates, $database_sql_state_updates );
		}
		$this->update_state( $backup_id, $state_updates );

		if ( ! $queue_done ) {
			if ( $allow_spawn ) {
				$this->release_backup_lock();
				$this->helper->spawn_backup_request( $backup_id, $backup_type );
			}
			return false;
		}

		// Queue exhausted: stamp final manifest counters into the chunk that holds manifest.json,
		// then transition to the pack phase. The first non-empty chunk is the one that contains
		// the manifest because manifest.json is always queued first.
		$manifest_chunk_path = '';
		foreach ( $chunks_files as $chunk_meta ) {
			if ( is_array( $chunk_meta ) && isset( $chunk_meta['path'] ) && (int) ( isset( $chunk_meta['file_count'] ) ? $chunk_meta['file_count'] : 0 ) > 0 ) {
				$manifest_chunk_path = (string) $chunk_meta['path'];
				break;
			}
		}
		if ( '' === $manifest_chunk_path ) {
			throw new Exception( __( 'No archive chunks were produced; cannot finalize archive.', 'admin-site-enhancements' ) );
		}

		// Update manifest counters inside the small chunk archive (close on a small ZIP is safe).
		$rewrite = $this->archive->update_manifest_counters( $manifest_chunk_path, array(
			'expected_file_count'       => $archive_total,
			'archived_file_count'       => $archive_added_files,
			'missing_file_count'        => $archive_missing_files,
			'failed_additions_count'    => $archive_failed_files,
			'skipped_lines_count'       => $archive_skipped_lines,
		) );
		if ( is_wp_error( $rewrite ) ) {
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $rewrite, 'archive_manifest_chunk' );
			throw new Exception( $rewrite->get_error_message() );
		}

		// Refresh the chunk size after the manifest update (the file may have grown slightly).
		clearstatcache( true, $manifest_chunk_path );
		$updated_chunk_size = file_exists( $manifest_chunk_path ) ? (int) filesize( $manifest_chunk_path ) : 0;
		if ( $updated_chunk_size > 0 ) {
			$total_size_diff = 0;
			foreach ( $chunks_files as $idx => $meta ) {
				if ( ! is_array( $meta ) || ! isset( $meta['path'] ) ) {
					continue;
				}
				if ( (string) $meta['path'] !== $manifest_chunk_path ) {
					continue;
				}
				$prev_size = isset( $meta['size'] ) ? (int) $meta['size'] : 0;
				$total_size_diff = $updated_chunk_size - $prev_size;
				$chunks_files[ $idx ]['size'] = $updated_chunk_size;
				break;
			}
			if ( 0 !== $total_size_diff ) {
				$chunks_total_size = max( 0, $chunks_total_size + $total_size_diff );
			}
		}

		// Transition to the pack phase. Pack starts at chunk_index=0, offset=0, with a fresh CDH staging file.
		$cdh_path = rtrim( $chunks_dir, '/\\' ) . '/cdh_staging.bin';

		$this->update_state( $backup_id, array(
			'archive_chunked_phase'             => 'pack',
			'archive_chunks_files'              => $chunks_files,
			'archive_chunks_total_size'         => $chunks_total_size,
			'archive_pack_chunk_index'          => 0,
			'archive_pack_offset'               => 0,
			'archive_pack_entry_in_chunk_index' => 0,
			'archive_pack_cdh_path'             => $cdh_path,
			'archive_pack_entries_count'        => 0,
			'archive_pack_cdh_size'             => 0,
			'updated_at'                        => time(),
			'heartbeat_at'                      => time(),
			'sub_progress'                      => array(
				'label'         => 'merging',
				'current'       => 0,
				'total'         => count( $chunks_files ),
				'zip_size'      => 0,
				'expected_size' => $chunks_total_size,
			),
		) );

		if ( $allow_spawn ) {
			$this->release_backup_lock();
			$this->helper->spawn_backup_request( $backup_id, $backup_type );
		}

		return false;
	}

	/**
	 * Run a single chunked-pack request.
	 *
	 * Linearly merges previously-built chunk-{NNN}.zip files into the final $backup_path
	 * archive using raw fwrite. State is persisted at chunk boundaries so the request can
	 * resume across HTTP requests without re-copying entries.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param string $temp_dir
	 * @param string $backup_path
	 * @param string $filename
	 * @param bool   $allow_spawn
	 * @param array  $state Refreshed backup state.
	 * @return bool True when the merged archive has been built and verified; false otherwise.
	 * @throws Exception On unrecoverable errors.
	 */
	private function run_chunked_pack_request( $backup_id, $backup_type, $backup_dir, $temp_dir, $backup_path, $filename, $allow_spawn, $state ) {
		if ( ! $this->claim_chunked_archive_worker( $backup_id ) ) {
			return false;
		}

		$archive_total = isset( $state['archive_total'] ) ? (int) $state['archive_total'] : 0;
		$chunks_files  = isset( $state['archive_chunks_files'] ) && is_array( $state['archive_chunks_files'] )
			? array_values( $state['archive_chunks_files'] )
			: array();
		if ( empty( $chunks_files ) ) {
			throw new Exception( __( 'No archive chunks are available to merge.', 'admin-site-enhancements' ) );
		}

		$pack_chunk_index          = isset( $state['archive_pack_chunk_index'] ) ? max( 0, (int) $state['archive_pack_chunk_index'] ) : 0;
		$pack_offset               = isset( $state['archive_pack_offset'] ) ? max( 0, (int) $state['archive_pack_offset'] ) : 0;
		$pack_cdh_path             = isset( $state['archive_pack_cdh_path'] ) ? (string) $state['archive_pack_cdh_path'] : '';
		$pack_entries              = isset( $state['archive_pack_entries_count'] ) ? max( 0, (int) $state['archive_pack_entries_count'] ) : 0;
		$pack_cdh_size             = isset( $state['archive_pack_cdh_size'] ) ? max( 0, (int) $state['archive_pack_cdh_size'] ) : 0;
		$pack_entry_in_chunk_index = isset( $state['archive_pack_entry_in_chunk_index'] ) ? max( 0, (int) $state['archive_pack_entry_in_chunk_index'] ) : 0;
		$archive_added_files   = isset( $state['archive_added_files'] ) ? (int) $state['archive_added_files'] : 0;
		$archive_missing_files = isset( $state['archive_missing_files'] ) ? (int) $state['archive_missing_files'] : 0;
		$archive_failed_files  = isset( $state['archive_failed_files'] ) ? (int) $state['archive_failed_files'] : 0;
		$chunks_total_size     = isset( $state['archive_chunks_total_size'] ) ? (int) $state['archive_chunks_total_size'] : 0;
		$chunks_dir            = isset( $state['archive_chunks_dir'] ) ? (string) $state['archive_chunks_dir'] : '';

		if ( '' === $pack_cdh_path ) {
			throw new Exception( __( 'Pack staging path is missing.', 'admin-site-enhancements' ) );
		}

		// Disk-space preflight on the first pack request only. We have an authoritative
		// chunks_total_size at this point (recorded during the append phase), so the check is
		// far more accurate than the pre-archive estimate. This does NOT see per-account quota
		// caps (LiteSpeed/cPanel etc.) but it catches the common volume-free-space cases and
		// gives a clear, actionable error message if the underlying volume is itself too tight.
		$is_first_pack_request = ( 0 === $pack_chunk_index && 0 === $pack_offset && 0 === $pack_cdh_size );
		if ( $is_first_pack_request ) {
			$this->assert_sufficient_disk_space_for_pack( $temp_dir, $backup_dir, $chunks_total_size, $backup_id );
		}

		// UI hint for this request.
		$total_chunks = count( $chunks_files );
		$pack_percent = $total_chunks > 0 ? ( $pack_chunk_index / max( 1, $total_chunks ) ) * 100 : 0;

		if ( $pack_chunk_index > 0 ) {
			$this->cleanup_drained_pack_orphan_chunks( $chunks_files, $pack_chunk_index, $chunks_dir );
		}

		$this->update_state( $backup_id, array(
			'current_step'                 => 'archive',
			'message'                      => __( 'Merging archive chunks', 'admin-site-enhancements' ),
			'progress'                     => $this->calculate_progress( 'archive', max( 90, (float) $pack_percent ) ),
			'updated_at'                   => time(),
			'heartbeat_at'                 => time(),
			'archive_layout'               => 'chunked',
			'archive_chunked_phase'        => 'pack',
			'sub_progress'                 => array(
				'label'         => 'merging',
				'current'       => $pack_chunk_index,
				'total'         => $total_chunks,
				'zip_size'      => $pack_offset,
				'expected_size' => $chunks_total_size,
			),
		) );

		// Time budget for this pack request.
		$pack_time_budget = 15;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$pack_time_budget = (int) asenha_site_backup_get_high_compatibility_value( 'chunked_archive_pack_time_budget_seconds', 15 );
		}
		$pack_time_budget = (int) apply_filters( 'asenha_site_backup_chunked_archive_pack_time_budget', $pack_time_budget, $backup_id, $backup_type );
		$pack_time_budget = max( 3, (int) $pack_time_budget );

		$pack_state = array(
			'pack_offset'               => $pack_offset,
			'pack_chunk_index'          => $pack_chunk_index,
			'pack_entry_in_chunk_index' => $pack_entry_in_chunk_index,
			'cdh_path'                  => $pack_cdh_path,
			'entries_count'             => $pack_entries,
			'cdh_size'                  => $pack_cdh_size,
		);

		// Per-chunk completion hook. Owns BOTH persistence and eviction so they happen in the
		// correct order: persist the new pack state first, then delete the just-drained chunk
		// file. This sequencing keeps the resume model safe even if the worker dies between
		// the two steps (the chunk file simply remains as a harmless orphan that the regular
		// post-pack cleanup will collect on the next run).
		$total_chunks_c = $total_chunks;
		$chunks_size_c  = $chunks_total_size;
		$chunks_dir_c   = $chunks_dir;
		$on_chunk_complete = function ( array $progress, $completed_chunk_path, $completed_chunk_meta ) use ( $backup_id, $total_chunks_c, $chunks_size_c, $chunks_dir_c ) {
			$pack_chunk_index_now = isset( $progress['pack_chunk_index'] ) ? (int) $progress['pack_chunk_index'] : 0;
			$pack_offset_now      = isset( $progress['pack_offset'] ) ? (int) $progress['pack_offset'] : 0;
			$pct_now              = $total_chunks_c > 0 ? ( $pack_chunk_index_now / max( 1, $total_chunks_c ) ) * 100 : 0;

			// A faster worker may already have persisted a cursor past this chunk and evicted it.
			// Writing our older cursor would rewind pack onto a deleted zip, so leave state and the file alone.
			$saved_before = $this->read_authoritative_backup_state( $backup_id );
			$saved_index  = isset( $saved_before['archive_pack_chunk_index'] ) ? (int) $saved_before['archive_pack_chunk_index'] : 0;
			$saved_offset = isset( $saved_before['archive_pack_offset'] ) ? (int) $saved_before['archive_pack_offset'] : 0;
			$saved_entry  = isset( $saved_before['archive_pack_entry_in_chunk_index'] ) ? (int) $saved_before['archive_pack_entry_in_chunk_index'] : 0;
			if ( $this->compare_pack_cursors( $saved_index, $saved_offset, $saved_entry, $pack_chunk_index_now, $pack_offset_now, 0 ) >= 0 ) {
				return;
			}

			// Step 1: durably persist the new pack state.
			$this->update_state(
				$backup_id,
				array(
					'archive_pack_chunk_index'          => $pack_chunk_index_now,
					'archive_pack_offset'               => $pack_offset_now,
					'archive_pack_entry_in_chunk_index' => 0,
					'archive_pack_entries_count'        => isset( $progress['entries_count'] ) ? (int) $progress['entries_count'] : 0,
					'archive_pack_cdh_size'             => isset( $progress['cdh_size'] ) ? (int) $progress['cdh_size'] : 0,
					'archive_resume_attempts'           => 0,
					'archive_last_stall_cursor'         => '',
					'updated_at'                        => time(),
					'heartbeat_at'                      => time(),
					'progress'                          => $this->calculate_progress( 'archive', max( 90.0, (float) $pct_now ) ),
					'sub_progress'                      => array(
						'label'         => 'merging',
						'current'       => $pack_chunk_index_now,
						'total'         => $total_chunks_c,
						'zip_size'      => $pack_offset_now,
						'expected_size' => $chunks_size_c,
					),
				)
			);

			// Step 2: evict only when this completion is the persisted cursor. If a faster worker
			// is already past this chunk, that worker owns eviction. If our write did not stick,
			// the zip is still required for resume.
			$saved_after  = $this->read_authoritative_backup_state( $backup_id );
			$after_index  = isset( $saved_after['archive_pack_chunk_index'] ) ? (int) $saved_after['archive_pack_chunk_index'] : 0;
			$after_offset = isset( $saved_after['archive_pack_offset'] ) ? (int) $saved_after['archive_pack_offset'] : 0;
			$after_entry  = isset( $saved_after['archive_pack_entry_in_chunk_index'] ) ? (int) $saved_after['archive_pack_entry_in_chunk_index'] : 0;
			if ( 0 !== $this->compare_pack_cursors( $after_index, $after_offset, $after_entry, $pack_chunk_index_now, $pack_offset_now, 0 ) ) {
				return;
			}

			$this->evict_drained_pack_chunk(
				(string) $completed_chunk_path,
				is_array( $completed_chunk_meta ) ? $completed_chunk_meta : array(),
				$chunks_dir_c,
				$pack_chunk_index_now
			);
		};

		$initial_pack_stall_cursor = $this->build_chunked_pack_stall_cursor( $pack_chunk_index, $pack_offset, $pack_entry_in_chunk_index );
		$pack_recovery_attempts    = 0;
		$result                    = null;
		while ( true ) {
			$result = $this->archive->pack_chunks_into_archive(
				$backup_path,
				$chunks_files,
				$pack_state,
				$pack_time_budget,
				$on_chunk_complete
			);
			if ( ! is_wp_error( $result ) || 'pack_chunk_missing' !== $result->get_error_code() ) {
				break;
			}
			if ( $pack_recovery_attempts >= 3 ) {
				break;
			}

			$missing_pack_index = $pack_chunk_index;
			$missing_error_data = $result->get_error_data();
			if ( is_array( $missing_error_data ) && isset( $missing_error_data['chunk_index'] ) ) {
				$missing_pack_index = (int) $missing_error_data['chunk_index'];
			}

			$recovery = $this->recover_missing_pack_chunk(
				$backup_id,
				$backup_type,
				$backup_dir,
				$temp_dir,
				$state,
				$chunks_files,
				$missing_pack_index,
				$pack_offset,
				$pack_entry_in_chunk_index,
				$result
			);
			if ( 'stale' === $recovery ) {
				return false;
			}
			if ( 'recovered' !== $recovery ) {
				break;
			}

			$pack_recovery_attempts++;
			$refreshed_pack = $this->read_authoritative_backup_state( $backup_id );
			if ( isset( $refreshed_pack['archive_chunks_files'] ) && is_array( $refreshed_pack['archive_chunks_files'] ) ) {
				$chunks_files = array_values( $refreshed_pack['archive_chunks_files'] );
			}
			$pack_chunk_index          = isset( $refreshed_pack['archive_pack_chunk_index'] ) ? (int) $refreshed_pack['archive_pack_chunk_index'] : $pack_chunk_index;
			$pack_offset               = isset( $refreshed_pack['archive_pack_offset'] ) ? (int) $refreshed_pack['archive_pack_offset'] : $pack_offset;
			$pack_entry_in_chunk_index = isset( $refreshed_pack['archive_pack_entry_in_chunk_index'] ) ? (int) $refreshed_pack['archive_pack_entry_in_chunk_index'] : 0;
			$pack_entries              = isset( $refreshed_pack['archive_pack_entries_count'] ) ? (int) $refreshed_pack['archive_pack_entries_count'] : $pack_entries;
			$pack_cdh_size             = isset( $refreshed_pack['archive_pack_cdh_size'] ) ? (int) $refreshed_pack['archive_pack_cdh_size'] : $pack_cdh_size;
			$pack_state                = array(
				'pack_offset'               => $pack_offset,
				'pack_chunk_index'          => $pack_chunk_index,
				'pack_entry_in_chunk_index' => $pack_entry_in_chunk_index,
				'cdh_path'                  => $pack_cdh_path,
				'entries_count'             => $pack_entries,
				'cdh_size'                  => $pack_cdh_size,
			);
		}

		if ( is_wp_error( $result ) ) {
			// Always log the structured error first so diagnostics are preserved verbatim.
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state, $result, 'archive_pack' );

			// If the underlying I/O failure looks like a per-account quota or volume-space
			// exhaustion, surface a clear, actionable message to the user instead of the generic
			// "Failed to write entry data into the merged archive" line. Retrying without freeing
			// space is futile (errno=28/122 are hard, persistent failures), so the message guides
			// the user to the correct remediation.
			$err_data = $result->get_error_data();
			$flag     = is_array( $err_data ) && isset( $err_data['quota_or_space_exceeded'] ) ? (string) $err_data['quota_or_space_exceeded'] : 'none';
			if ( 'quota' === $flag || 'space' === $flag ) {
				throw new Exception( __( 'Your hosting account ran out of available disk space while merging the backup archive. Either free up space on your hosting account, or contact your hosting provider to raise your account\'s disk quota, then try again.', 'admin-site-enhancements' ) );
			}

			throw new Exception( $result->get_error_message() );
		}

		$pack_chunk_index          = isset( $result['pack_chunk_index'] ) ? (int) $result['pack_chunk_index'] : $pack_chunk_index;
		$pack_offset               = isset( $result['pack_offset'] ) ? (int) $result['pack_offset'] : $pack_offset;
		$pack_entry_in_chunk_index = isset( $result['pack_entry_in_chunk_index'] ) ? max( 0, (int) $result['pack_entry_in_chunk_index'] ) : 0;
		$pack_entries              = isset( $result['entries_count'] ) ? (int) $result['entries_count'] : $pack_entries;
		$pack_cdh_size             = isset( $result['cdh_size'] ) ? (int) $result['cdh_size'] : $pack_cdh_size;
		$pack_done                 = ! empty( $result['done'] );
		$final_size                = isset( $result['final_size'] ) ? (int) $result['final_size'] : 0;

		$pack_percent_after = $total_chunks > 0 ? ( $pack_chunk_index / max( 1, $total_chunks ) ) * 100 : 0;
		$pack_stall_cursor_after = $this->build_chunked_pack_stall_cursor( $pack_chunk_index, $pack_offset, $pack_entry_in_chunk_index );

		$pack_state_updates = array(
			'archive_pack_chunk_index'          => $pack_chunk_index,
			'archive_pack_offset'               => $pack_offset,
			'archive_pack_entry_in_chunk_index' => $pack_entry_in_chunk_index,
			'archive_pack_entries_count'        => $pack_entries,
			'archive_pack_cdh_size'             => $pack_cdh_size,
			'updated_at'                        => time(),
			'heartbeat_at'                      => time(),
			'progress'                          => $this->calculate_progress( 'archive', max( 90, (float) $pack_percent_after ) ),
			'sub_progress'                      => array(
				'label'         => 'merging',
				'current'       => $pack_chunk_index,
				'total'         => $total_chunks,
				'zip_size'      => $pack_offset,
				'expected_size' => $chunks_total_size,
			),
		);
		if ( $pack_stall_cursor_after !== $initial_pack_stall_cursor ) {
			$pack_state_updates['archive_resume_attempts']   = 0;
			$pack_state_updates['archive_last_stall_cursor'] = '';
		}

		$this->update_state( $backup_id, $pack_state_updates );
		$state_for_verify = is_array( $state ) ? array_merge( $state, $pack_state_updates ) : $pack_state_updates;

		if ( ! $pack_done ) {
			if ( $allow_spawn ) {
				$this->release_backup_lock();
				$this->helper->spawn_backup_request( $backup_id, $backup_type );
			}
			return false;
		}

		$state_for_verify = $this->maybe_confirm_queued_database_sql_from_archive( $backup_id, $backup_path, $backup_type, $state_for_verify );
		$database_sql_archive_error = $this->get_required_database_sql_archive_error( $backup_type, $state_for_verify );
		if ( is_wp_error( $database_sql_archive_error ) ) {
			$sql_status = isset( $state_for_verify['archive_database_sql_status'] ) ? sanitize_key( (string) $state_for_verify['archive_database_sql_status'] ) : '';
			if ( ! in_array( $sql_status, array( 'missing', 'failed', 'skipped' ), true ) ) {
				$database_sql_archive_error = new WP_Error(
					'database_missing',
					__( 'Archive is missing database.sql.', 'admin-site-enhancements' ),
					$this->get_database_sql_archive_diagnostics( $state_for_verify )
				);
			}
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state_for_verify, $database_sql_archive_error, 'archive_database_sql_preverify_chunked' );
			throw new Exception( $database_sql_archive_error->get_error_message() );
		}

		// Pack complete. Verify the merged archive (read-only) and clean up the chunks staging dir.
		$verify_args = array(
			'expected_file_count'        => $archive_total,
			'require_database'           => in_array( $backup_type, array( 'full', 'database' ), true ),
			'fail_on_missing_or_failed'  => true,
		);
		$min_sql = $this->helper->get_min_database_sql_uncompressed_bytes_for_verify( $state );
		if ( $min_sql > 0 ) {
			$verify_args['min_database_sql_uncompressed_bytes'] = $min_sql;
		}
		// Optional verify-time tolerance for volatile files. Pulls the per-append sample collected
		// during run_chunked_append_request() out of state and passes it through so verify_archive()
		// can attach a representative sample of affected paths to its error/log payload.
		$verify_args = array_merge(
			$verify_args,
			$this->build_verify_volatile_diagnostic_args( $state_for_verify ),
			$this->build_verify_volatile_tolerance_args( $archive_total )
		);

		$verify = $this->archive->verify_archive( $backup_path, $verify_args );
		if ( is_wp_error( $verify ) ) {
			$this->log_structured_wp_error_for_backup_failure( $backup_id, $backup_type, $state_for_verify, $verify, 'archive_verify_chunked' );
			throw new Exception( $verify->get_error_message() );
		}
		if ( is_array( $verify ) ) {
			$this->log_verify_volatile_soft_pass( $backup_id, $backup_type, $state_for_verify, $verify, 'archive_verify_chunked' );
		}

		$this->cleanup_chunked_archive_staging( $state_for_verify );

		// Final progress UI. The downstream finalize_backup_after_archive flow expects the
		// merged archive to exist at $backup_path and will continue with multipart/sending.
		$this->update_state( $backup_id, array(
			'archive_chunked_phase'        => 'done',
			'archive_chunks_files'         => array(),
			'archive_chunks_index'         => 0,
			'archive_resume_attempts'      => 0,
			'archive_last_stall_cursor'    => '',
			'file_size'                    => $final_size,
			'file_size_human'              => $this->helper->format_bytes( $final_size ),
			'updated_at'                   => time(),
			'sub_progress'                 => array(
				'label'         => 'finalizing',
				'current'       => $archive_total,
				'total'         => $archive_total,
				'zip_size'      => $final_size,
				'expected_size' => $final_size,
			),
		) );

		return true;
	}

	/**
	 * Resolve the archive encryption context for a backup, throwing on missing passphrase.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id
	 * @param string $backup_type
	 * @param string $backup_dir
	 * @param array  $state
	 * @return array { enabled: bool, passphrase: string }
	 * @throws Exception When the passphrase cannot be resolved.
	 */
	private function prepare_archive_encryption_context( $backup_id, $backup_type, $backup_dir, $state ) {
		$passphrase = $this->helper->get_operation_secret( $backup_id, $backup_dir );
		if ( false === $passphrase || '' === $passphrase ) {
			$passphrase = $this->helper->find_operation_secret( $backup_id );
		}
		if ( false === $passphrase || '' === $passphrase ) {
			$secret_basename = 'operation_secret_' . sanitize_file_name( $backup_id ) . '.json';
			$secret_path     = ( '' !== $backup_dir ) ? trailingslashit( $backup_dir ) . $secret_basename : '';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$secret_file_exists = ( '' !== $secret_path && file_exists( $secret_path ) );
			$policy_id          = isset( $state['policy_id'] ) ? sanitize_text_field( (string) $state['policy_id'] ) : '';
			$log_details        = $this->get_backup_log_details(
				$backup_id,
				$backup_type,
				$state,
				array_merge(
					array(
						'error_code'                       => 'archive_passphrase_unavailable',
						'operation_secret_file_exists'     => (bool) $secret_file_exists,
						'resolved_backup_dir'              => (string) $backup_dir,
						'openssl_encrypt_available'        => function_exists( 'openssl_encrypt' ),
						'openssl_decrypt_available'        => function_exists( 'openssl_decrypt' ),
					),
					( '' !== $policy_id && wp_is_uuid( $policy_id ) ) ? array( 'policy_id' => $policy_id ) : array()
				)
			);
			$this->backup_failure_log_suppressed = true;
			$this->logger->log(
				'backup',
				'failed',
				__( 'Archive encryption passphrase is unavailable.', 'admin-site-enhancements' ),
				$log_details
			);
			throw new Exception( __( 'Archive encryption passphrase is unavailable.', 'admin-site-enhancements' ) );
		}

		return array(
			'enabled'    => true,
			'passphrase' => $passphrase,
		);
	}

	/**
	 * Build a compact chunked-pack cursor for stall retry bookkeeping.
	 *
	 * @since 8.7.0
	 *
	 * @param int $pack_chunk_index          Next chunk metadata index to merge.
	 * @param int $pack_offset               Bytes already merged into the final archive.
	 * @param int $pack_entry_in_chunk_index Entry cursor inside the current chunk.
	 * @return string
	 */
	private function build_chunked_pack_stall_cursor( $pack_chunk_index, $pack_offset, $pack_entry_in_chunk_index ) {
		return 'pack:' . max( 0, (int) $pack_chunk_index ) . ':' . max( 0, (int) $pack_offset ) . ':' . max( 0, (int) $pack_entry_in_chunk_index );
	}

	/**
	 * Delete orphaned chunk files that have already been drained into the merged archive.
	 *
	 * A worker can be terminated after pack state is persisted but before the just-drained chunk
	 * is evicted. Those files are harmless, but cleaning them keeps the staging directory aligned
	 * with the persisted cursor and reduces disk pressure on long-running backups.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $chunks_files      Chunk metadata list.
	 * @param int    $pack_chunk_index  Persisted next chunk index. Entries before this are drained.
	 * @param string $chunks_dir        Chunks staging directory.
	 * @return int Number of orphan chunks deleted.
	 */
	private function cleanup_drained_pack_orphan_chunks( $chunks_files, $pack_chunk_index, $chunks_dir ) {
		if ( ! is_array( $chunks_files ) || empty( $chunks_files ) ) {
			return 0;
		}

		$pack_chunk_index = max( 0, (int) $pack_chunk_index );
		if ( $pack_chunk_index <= 0 ) {
			return 0;
		}

		$chunks_dir = (string) $chunks_dir;
		if ( '' === $chunks_dir ) {
			return 0;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$chunks_dir_real = is_dir( $chunks_dir ) ? @realpath( $chunks_dir ) : false;
		if ( false === $chunks_dir_real ) {
			return 0;
		}

		$deleted = 0;
		$limit   = min( $pack_chunk_index, count( $chunks_files ) );
		for ( $i = 0; $i < $limit; $i++ ) {
			$chunk_meta = isset( $chunks_files[ $i ] ) && is_array( $chunks_files[ $i ] ) ? $chunks_files[ $i ] : array();
			$chunk_path = isset( $chunk_meta['path'] ) ? (string) $chunk_meta['path'] : '';
			if ( '' === $chunk_path || ! file_exists( $chunk_path ) ) {
				continue;
			}

			$evict = (bool) apply_filters( 'asenha_site_backup_chunked_pack_evict_chunks', true, $pack_chunk_index, $chunk_path );
			if ( ! $evict ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$chunk_real = @realpath( $chunk_path );
			if ( false === $chunk_real ) {
				continue;
			}

			if ( 0 !== strpos( $chunk_real, rtrim( $chunks_dir_real, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
				continue;
			}

			wp_delete_file( $chunk_path );
			clearstatcache( true, $chunk_path );
			if ( ! file_exists( $chunk_path ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Recover a chunk zip that pack still needs, or report that this worker is stale.
	 *
	 * @since 8.7.0
	 *
	 * @param string   $backup_id           Backup ID.
	 * @param string   $backup_type         Backup type.
	 * @param string   $backup_dir          Backup directory.
	 * @param string   $temp_dir            Temp directory.
	 * @param array    $state               Backup state snapshot from the start of this request.
	 * @param array    $chunks_files        Chunk metadata list in pack order.
	 * @param int      $pack_chunk_index    Metadata index pack was reading.
	 * @param int      $pack_offset         Merged offset this worker had reached.
	 * @param int      $pack_entry          In-chunk entry this worker had reached.
	 * @param WP_Error $error               pack_chunk_missing error. Diagnostics are attached in place on failure.
	 * @return string stale, recovered, or failed.
	 */
	private function recover_missing_pack_chunk( $backup_id, $backup_type, $backup_dir, $temp_dir, $state, $chunks_files, $pack_chunk_index, $pack_offset, $pack_entry, $error ) {
		unset( $temp_dir );
		$saved = $this->read_authoritative_backup_state( $backup_id );
		$chunk_meta = ( isset( $chunks_files[ $pack_chunk_index ] ) && is_array( $chunks_files[ $pack_chunk_index ] ) )
			? $chunks_files[ $pack_chunk_index ]
			: array();
		$chunk_path = isset( $chunk_meta['path'] ) ? (string) $chunk_meta['path'] : '';
		if ( $error instanceof WP_Error ) {
			$error_data = $error->get_error_data();
			if ( is_array( $error_data ) && ! empty( $error_data['chunk_path'] ) ) {
				$chunk_path = (string) $error_data['chunk_path'];
			}
		}

		$saved_token = isset( $saved['archive_worker_token'] ) ? (string) $saved['archive_worker_token'] : '';
		$saved_epoch = isset( $saved['archive_worker_epoch'] ) ? (int) $saved['archive_worker_epoch'] : 0;
		$token_lost  = ( '' !== $this->chunked_worker_token && '' !== $saved_token && $saved_token !== $this->chunked_worker_token );
		$epoch_lost  = ( $this->chunked_worker_epoch_claimed > 0 && $saved_epoch > $this->chunked_worker_epoch_claimed );
		$cursor_past = $this->saved_pack_cursor_is_past_chunk( $saved, $pack_chunk_index, $pack_offset, $pack_entry );
		if ( $token_lost || $epoch_lost || $cursor_past ) {
			$this->logger->log(
				'backup',
				'warning',
				__( 'A backup worker stopped because another worker already merged past a missing chunk archive.', 'admin-site-enhancements' ),
				$this->get_backup_log_details(
					$backup_id,
					$backup_type,
					$saved,
					array(
						'chunk_path'              => $chunk_path,
						'worker_pack_chunk_index' => (int) $pack_chunk_index,
						'worker_pack_offset'      => (int) $pack_offset,
						'saved_pack_chunk_index'  => isset( $saved['archive_pack_chunk_index'] ) ? (int) $saved['archive_pack_chunk_index'] : 0,
						'saved_pack_offset'       => isset( $saved['archive_pack_offset'] ) ? (int) $saved['archive_pack_offset'] : 0,
					)
				)
			);
			return 'stale';
		}

		$file_count = isset( $chunk_meta['file_count'] ) ? (int) $chunk_meta['file_count'] : -1;
		$has_range  = isset( $chunk_meta['queue_offset_start'], $chunk_meta['queue_offset_end'] );
		$q_start    = $has_range ? (int) $chunk_meta['queue_offset_start'] : 0;
		$q_end      = $has_range ? (int) $chunk_meta['queue_offset_end'] : 0;
		if ( isset( $chunk_meta['file_count'] ) && 0 === $file_count && $has_range && $q_end <= $q_start ) {
			$this->update_state(
				$backup_id,
				array(
					'archive_pack_chunk_index'          => (int) $pack_chunk_index + 1,
					'archive_pack_entry_in_chunk_index' => 0,
					'updated_at'                        => time(),
					'heartbeat_at'                      => time(),
				)
			);
			return 'recovered';
		}

		$queue_path = isset( $saved['archive_queue_path'] ) ? (string) $saved['archive_queue_path'] : '';
		if ( '' === $queue_path && isset( $state['archive_queue_path'] ) ) {
			$queue_path = (string) $state['archive_queue_path'];
		}
		$queue_ready = ( '' !== $queue_path && file_exists( $queue_path ) );
		if ( $has_range && $q_end > $q_start && $queue_ready ) {
			$rebuilt = $this->rebuild_missing_chunk_from_queue(
				$backup_id,
				$backup_type,
				$backup_dir,
				$saved,
				$chunk_meta,
				$chunk_path,
				$pack_chunk_index,
				$q_start,
				$q_end,
				$queue_path
			);
			if ( ! is_wp_error( $rebuilt ) ) {
				return 'recovered';
			}
			if ( $error instanceof WP_Error ) {
				$existing = $error->get_error_data();
				if ( ! is_array( $existing ) ) {
					$existing = array();
				}
				$error->add_data(
					array_merge(
						$existing,
						$this->build_missing_chunk_pack_diagnostics( $chunks_files, $pack_chunk_index, $chunk_meta, $saved, $chunk_path ),
						array(
							'rebuild_error_code'    => $rebuilt->get_error_code(),
							'rebuild_error_message' => $rebuilt->get_error_message(),
						)
					)
				);
			}
			return 'failed';
		}

		if ( $error instanceof WP_Error ) {
			$existing = $error->get_error_data();
			if ( ! is_array( $existing ) ) {
				$existing = array();
			}
			$error->add_data(
				array_merge(
					$existing,
					$this->build_missing_chunk_pack_diagnostics( $chunks_files, $pack_chunk_index, $chunk_meta, $saved, $chunk_path )
				)
			);
		}
		return 'failed';
	}

	/**
	 * Rewrite one recorded chunk zip from its archive-queue slice.
	 *
	 * @since 8.7.0
	 *
	 * @param string               $backup_id        Backup ID.
	 * @param string               $backup_type      Backup type.
	 * @param string               $backup_dir       Backup directory.
	 * @param array<string,mixed>  $state            Authoritative backup state.
	 * @param array<string,mixed>  $chunk_meta       Chunk metadata.
	 * @param string               $chunk_path       Expected chunk zip path.
	 * @param int                  $pack_chunk_index Metadata index being rebuilt.
	 * @param int                  $queue_start      Inclusive queue line.
	 * @param int                  $queue_end        Exclusive queue line.
	 * @param string               $queue_path       Archive queue JSONL path.
	 * @return true|WP_Error
	 */
	private function rebuild_missing_chunk_from_queue( $backup_id, $backup_type, $backup_dir, array $state, array $chunk_meta, $chunk_path, $pack_chunk_index, $queue_start, $queue_end, $queue_path ) {
		if ( '' !== $chunk_path && file_exists( $chunk_path ) ) {
			clearstatcache( true, $chunk_path );
			if ( (int) filesize( $chunk_path ) >= 22 ) {
				return true;
			}
		}

		$chunks_dir = isset( $state['archive_chunks_dir'] ) ? (string) $state['archive_chunks_dir'] : '';
		if ( '' === $chunks_dir && '' !== $chunk_path ) {
			$chunks_dir = dirname( $chunk_path );
		}
		if ( '' === $chunks_dir || ! is_dir( $chunks_dir ) ) {
			return new WP_Error( 'pack_chunk_rebuild_dir_missing', __( 'Archive chunks directory is missing.', 'admin-site-enhancements' ) );
		}

		$chunk_index = isset( $chunk_meta['index'] ) ? (int) $chunk_meta['index'] : ( (int) $pack_chunk_index + 1 );
		if ( $chunk_index < 1 ) {
			$chunk_index = (int) $pack_chunk_index + 1;
		}

		$archive_total = isset( $state['archive_total'] ) ? (int) $state['archive_total'] : 0;
		$encryption    = array(
			'enabled'    => false,
			'passphrase' => '',
		);
		if ( ! empty( $state['archive_encryption_enabled'] ) ) {
			$encryption = $this->prepare_archive_encryption_context( $backup_id, $backup_type, $backup_dir, $state );
		}

		$max_entry_size_bytes = 1024 * 1024 * 1024;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$max_entry_size_bytes = (int) asenha_site_backup_get_high_compatibility_value( 'chunked_archive_max_entry_size_bytes', $max_entry_size_bytes );
		}
		$max_entry_size_bytes = (int) apply_filters( 'asenha_site_backup_chunked_archive_max_entry_size_bytes', $max_entry_size_bytes, $backup_id, $backup_type );
		if ( $max_entry_size_bytes > 0 ) {
			$max_entry_size_bytes = max( 64 * 1024 * 1024, $max_entry_size_bytes );
		}

		$database_sql_max_entry_size_bytes = ( 4 * 1024 * 1024 * 1024 ) - ( 4 * 1024 * 1024 );
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$database_sql_max_entry_size_bytes = (int) asenha_site_backup_get_high_compatibility_value( 'chunked_archive_database_sql_max_entry_size_bytes', $database_sql_max_entry_size_bytes );
		}
		$database_sql_max_entry_size_bytes = (int) apply_filters(
			'asenha_site_backup_chunked_archive_database_sql_max_entry_size_bytes',
			$database_sql_max_entry_size_bytes,
			$backup_id,
			$backup_type
		);
		if ( $database_sql_max_entry_size_bytes > 0 && $max_entry_size_bytes > 0 ) {
			$database_sql_max_entry_size_bytes = max( $max_entry_size_bytes, $database_sql_max_entry_size_bytes );
		}
		$zip32_entry_ceiling = ( 4 * 1024 * 1024 * 1024 ) - ( 4 * 1024 * 1024 );
		if ( $database_sql_max_entry_size_bytes > $zip32_entry_ceiling ) {
			$database_sql_max_entry_size_bytes = $zip32_entry_ceiling;
		}

		$rebuilt = $this->archive->append_to_chunked_archive(
			$chunks_dir,
			$chunk_index,
			$queue_path,
			(int) $queue_start,
			max( (int) $archive_total, (int) $queue_end ),
			$this->helper->get_no_compress_extensions(),
			3600,
			max( 1, (int) $queue_end - (int) $queue_start ),
			0,
			array( $this, 'is_cancelled' ),
			$backup_id,
			$encryption,
			! empty( $state['zip_diagnostic_mode'] ),
			$max_entry_size_bytes,
			$database_sql_max_entry_size_bytes,
			(int) $queue_end,
			true
		);
		if ( is_wp_error( $rebuilt ) ) {
			return $rebuilt;
		}

		$rebuilt_path = isset( $rebuilt['chunk_path'] ) ? (string) $rebuilt['chunk_path'] : $chunk_path;
		if ( '' === $rebuilt_path || ! file_exists( $rebuilt_path ) ) {
			return new WP_Error( 'pack_chunk_rebuild_missing', __( 'Rebuilding the missing chunk archive did not produce a zip file.', 'admin-site-enhancements' ) );
		}
		if ( '' !== $chunk_path && wp_normalize_path( $rebuilt_path ) !== wp_normalize_path( $chunk_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			$copied = copy( $rebuilt_path, $chunk_path );
			if ( ! $copied || ! file_exists( $chunk_path ) ) {
				return new WP_Error( 'pack_chunk_rebuild_copy_failed', __( 'Rebuilding the missing chunk archive did not produce a zip file.', 'admin-site-enhancements' ) );
			}
			$rebuilt_path = $chunk_path;
		}
		clearstatcache( true, $rebuilt_path );
		if ( (int) filesize( $rebuilt_path ) < 22 ) {
			return new WP_Error( 'pack_chunk_rebuild_too_small', __( 'Rebuilding the missing chunk archive produced an incomplete zip file.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Diagnostics recorded before a missing chunk fails the backup.
	 *
	 * @since 8.7.0
	 *
	 * @param array<int,mixed>     $chunks_files      Chunk metadata in pack order.
	 * @param int                  $pack_chunk_index  Metadata index that was missing.
	 * @param array<string,mixed>  $chunk_meta        Metadata for the missing chunk.
	 * @param array<string,mixed>  $saved_state       Authoritative backup state.
	 * @param string               $chunk_path        Missing chunk path.
	 * @return array<string,mixed>
	 */
	private function build_missing_chunk_pack_diagnostics( $chunks_files, $pack_chunk_index, array $chunk_meta, array $saved_state, $chunk_path ) {
		$pack_chunk_index = (int) $pack_chunk_index;
		$previous_path    = '';
		$next_path        = '';
		if ( $pack_chunk_index > 0 && isset( $chunks_files[ $pack_chunk_index - 1 ] ) && is_array( $chunks_files[ $pack_chunk_index - 1 ] ) ) {
			$previous_path = isset( $chunks_files[ $pack_chunk_index - 1 ]['path'] ) ? (string) $chunks_files[ $pack_chunk_index - 1 ]['path'] : '';
		}
		if ( isset( $chunks_files[ $pack_chunk_index + 1 ] ) && is_array( $chunks_files[ $pack_chunk_index + 1 ] ) ) {
			$next_path = isset( $chunks_files[ $pack_chunk_index + 1 ]['path'] ) ? (string) $chunks_files[ $pack_chunk_index + 1 ]['path'] : '';
		}

		$chunks_dir = isset( $saved_state['archive_chunks_dir'] ) ? (string) $saved_state['archive_chunks_dir'] : '';
		if ( '' === $chunks_dir && '' !== $chunk_path ) {
			$chunks_dir = dirname( $chunk_path );
		}
		$zip_count = 0;
		if ( '' !== $chunks_dir && is_dir( $chunks_dir ) ) {
			$matches = glob( trailingslashit( $chunks_dir ) . 'chunk-*.zip' );
			if ( is_array( $matches ) ) {
				$zip_count = count( $matches );
			}
		}

		return array(
			'chunk_path'               => (string) $chunk_path,
			'chunk_index'              => $pack_chunk_index,
			'chunk_file_index'         => isset( $chunk_meta['index'] ) ? (int) $chunk_meta['index'] : 0,
			'file_count'               => isset( $chunk_meta['file_count'] ) ? (int) $chunk_meta['file_count'] : -1,
			'queue_offset_start'       => isset( $chunk_meta['queue_offset_start'] ) ? (int) $chunk_meta['queue_offset_start'] : null,
			'queue_offset_end'         => isset( $chunk_meta['queue_offset_end'] ) ? (int) $chunk_meta['queue_offset_end'] : null,
			'previous_chunk_path'      => $previous_path,
			'previous_chunk_exists'    => ( '' !== $previous_path && file_exists( $previous_path ) ),
			'next_chunk_path'          => $next_path,
			'next_chunk_exists'        => ( '' !== $next_path && file_exists( $next_path ) ),
			'chunk_zip_count'          => $zip_count,
			'saved_pack_chunk_index'   => isset( $saved_state['archive_pack_chunk_index'] ) ? (int) $saved_state['archive_pack_chunk_index'] : 0,
			'saved_pack_offset'        => isset( $saved_state['archive_pack_offset'] ) ? (int) $saved_state['archive_pack_offset'] : 0,
			'queue_file_exists'        => ( isset( $saved_state['archive_queue_path'] ) && is_string( $saved_state['archive_queue_path'] ) && '' !== $saved_state['archive_queue_path'] && file_exists( $saved_state['archive_queue_path'] ) ),
		);
	}

	/**
	 * Evict (delete) a chunk-{NNN}.zip file once it has been fully drained into the merged archive.
	 *
	 * The eviction is gated by the `asenha_site_backup_chunked_pack_evict_chunks` filter (default true)
	 * so it can be turned off for debugging. We require that the resolved chunk path lies under the
	 * resolved chunks staging directory before deleting, to make path-traversal exploits impossible
	 * even if a malicious filter mutates the chunk metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param string $chunk_path        Filesystem path of the just-drained chunk.
	 * @param array  $chunk_meta        Original chunk metadata (may carry a 'dir' key).
	 * @param string $fallback_dir      Chunks staging directory inferred from state.
	 * @param int    $next_chunk_index  Next pack_chunk_index value, passed through to the filter.
	 * @return void
	 */
	public function evict_drained_pack_chunk( $chunk_path, array $chunk_meta, $fallback_dir, $next_chunk_index ) {
		$chunk_path = (string) $chunk_path;
		if ( '' === $chunk_path ) {
			return;
		}

		$evict = (bool) apply_filters( 'asenha_site_backup_chunked_pack_evict_chunks', true, (int) $next_chunk_index, $chunk_path );
		if ( ! $evict ) {
			return;
		}

		$chunks_dir = isset( $chunk_meta['dir'] ) ? (string) $chunk_meta['dir'] : '';
		if ( '' === $chunks_dir ) {
			$chunks_dir = (string) $fallback_dir;
		}
		if ( '' === $chunks_dir ) {
			$chunks_dir = dirname( $chunk_path );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$chunk_real      = file_exists( $chunk_path ) ? @realpath( $chunk_path ) : false;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$chunks_dir_real = ( '' !== $chunks_dir && is_dir( $chunks_dir ) ) ? @realpath( $chunks_dir ) : false;

		if ( false === $chunk_real || false === $chunks_dir_real ) {
			return;
		}

		// Defense-in-depth: refuse to delete unless the chunk path resolves under the chunks staging dir.
		if ( 0 !== strpos( $chunk_real, rtrim( $chunks_dir_real, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
			return;
		}

		if ( file_exists( $chunk_path ) ) {
			wp_delete_file( $chunk_path );
			clearstatcache( true, $chunk_path );
		}
	}

	/**
	 * Best-effort cleanup of the chunked archive staging directory after a successful pack.
	 *
	 * @since 8.7.0
	 *
	 * @param array $state Backup state at the time of cleanup.
	 * @return void
	 */
	private function cleanup_chunked_archive_staging( $state ) {
		$chunks_dir = isset( $state['archive_chunks_dir'] ) ? (string) $state['archive_chunks_dir'] : '';
		if ( '' === $chunks_dir || ! is_dir( $chunks_dir ) ) {
			return;
		}

		// Use the file handler's recursive delete first; fall back to the safe-delete helper for hosts that
		// flake on individual unlink/rmdir calls.
		$deleted = false;
		if ( $this->file_handler && method_exists( $this->file_handler, 'delete_directory' ) ) {
			$deleted = (bool) $this->file_handler->delete_directory( $chunks_dir );
		}
		if ( ! $deleted && is_dir( $chunks_dir ) && function_exists( 'asenha_site_backup_delete_directory_safe' ) ) {
			$base_dir = isset( $state['backup_dir'] ) && is_string( $state['backup_dir'] ) && '' !== $state['backup_dir']
				? (string) $state['backup_dir']
				: $this->helper->get_backup_directory();
			asenha_site_backup_delete_directory_safe( $chunks_dir, $base_dir );
		}
	}

	/**
	 * Acquire a non-blocking lock for a backup worker.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  Backup ID.
	 * @param string $backup_dir Backup directory.
	 * @return bool True if lock acquired, false if another worker holds it.
	 */
	private function acquire_backup_lock( $backup_id, $backup_dir ) {
		if ( empty( $backup_dir ) ) {
			return false;
		}

		$lock_file = $backup_dir . '/backup_lock_' . sanitize_file_name( $backup_id ) . '.lock';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $lock_file, 'c' );
		if ( false === $handle ) {
			return false;
		}

		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return false;
		}

		$this->backup_lock_handle = $handle;
		return true;
	}

	/**
	 * Release the backup worker lock if held.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function release_backup_lock() {
		if ( null === $this->backup_lock_handle ) {
			return;
		}
		flock( $this->backup_lock_handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $this->backup_lock_handle );
		$this->backup_lock_handle = null;
	}


	/**
	 * Progress callback for database export
	 *
	 * @param int    $current    Current table index.
	 * @param int    $total      Total number of tables.
	 * @param string $table_name Current table name.
	 * @param int    $table_rows    Optional. Exact row count for the current table.
	 * @param int    $rows_exported Optional. Rows exported in the current table.
	 * @param array  $cursor        Optional resumable DB cursor for the current table.
	 * @throws Exception If backup is cancelled.
	 */
	public function database_progress_callback( $current, $total, $table_name, $table_rows = 0, $rows_exported = 0, $cursor = array() ) {
		if ( empty( $this->current_backup_id ) ) {
			return;
		}

		// Check for cancellation
		if ( $this->is_cancelled( $this->current_backup_id ) ) {
			throw new Exception( 'BACKUP_CANCELLED' );
		}

		$table_rows    = max( 0, (int) $table_rows );
		$rows_exported = max( 0, (int) $rows_exported );
		$cursor        = is_array( $cursor ) ? $cursor : array();
		$table_fraction = ( $table_rows > 0 ) ? min( 1, $rows_exported / $table_rows ) : 0;
		$tables_done    = max( 0, ( (int) $current ) - 1 );
		$sub_percent    = $total > 0 ? ( ( $tables_done + $table_fraction ) / $total ) * 100 : 0;

		// Best-effort: include current exported SQL size for live progress feedback.
		// This is especially useful during long-running exports of large tables.
		$sql_file_size = 0;
		$current_state = get_transient( 'asenha_backup_state_' . $this->current_backup_id );
		if ( false === $current_state ) {
			$current_state = $this->helper->find_backup_state_file( $this->current_backup_id );
		}
		if ( is_array( $current_state ) ) {
			$temp_dir  = isset( $current_state['temp_dir'] ) ? (string) $current_state['temp_dir'] : '';
			$backup_dir = isset( $current_state['backup_dir'] ) ? (string) $current_state['backup_dir'] : $this->helper->get_backup_directory();

			$sql_file = '';
			if ( '' !== $temp_dir ) {
				$sql_file = rtrim( $temp_dir, '/\\' ) . '/database.sql';
			} else {
				$sql_file = rtrim( $backup_dir, '/\\' ) . '/temp_' . $this->current_backup_id . '/database.sql';
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( '' !== $sql_file && file_exists( $sql_file ) ) {
				clearstatcache( true, $sql_file );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$sql_file_size = (int) filesize( $sql_file );
			}
		}

		$db_cursor = array(
			'table_index'    => max( 1, (int) $current ),
			'table_name'     => isset( $cursor['table_name'] ) ? (string) $cursor['table_name'] : (string) $table_name,
			'table_short_name' => isset( $cursor['table_short_name'] ) ? (string) $cursor['table_short_name'] : (string) $table_name,
			'table_rows'     => $table_rows,
			'rows_exported'  => $rows_exported,
			'offset'         => isset( $cursor['offset'] ) ? max( 0, (int) $cursor['offset'] ) : $rows_exported,
			'pk_column'      => isset( $cursor['pk_column'] ) ? (string) $cursor['pk_column'] : '',
			'last_pk'        => ( isset( $cursor['last_pk'] ) && null !== $cursor['last_pk'] && '' !== $cursor['last_pk'] ) ? (int) $cursor['last_pk'] : null,
			'table_started'  => ! empty( $cursor['table_started'] ),
		);

		$this->update_state( $this->current_backup_id, array(
			'progress'     => $this->calculate_progress( 'database', $sub_percent ),
			'updated_at'   => time(),
			'heartbeat_at' => time(),
			'db_cursor'    => $db_cursor,
			'sub_progress' => array(
				'current'     => $current,
				'total'       => $total,
				'label'       => $table_name,
				'table_rows'  => $table_rows,
				'table_rows_exported' => $rows_exported,
				'sql_file_size' => (int) $sql_file_size,
			),
		) );
	}

	/**
	 * Progress callback for file collection
	 *
	 * @param int $count Current file count.
	 * @throws Exception If backup is cancelled.
	 */
	public function files_progress_callback( $count ) {
		if ( empty( $this->current_backup_id ) ) {
			return;
		}

		// Check for cancellation
		if ( $this->is_cancelled( $this->current_backup_id ) ) {
			throw new Exception( 'BACKUP_CANCELLED' );
		}

		$this->update_state( $this->current_backup_id, array(
			'sub_progress' => array(
				'current' => $count,
				'total'   => 0,
				'label'   => 'collecting',
			),
		) );
	}

	/**
	 * Progress callback for archive creation using ZipArchive.
	 *
	 * Uses 'finalizing' phase for progress updates with actual ZIP size,
	 * 'closing' phase as a checkpoint before $zip->close() (in case process is terminated),
	 * and 'cancellation_check' phase for frequent cancellation checks only.
	 *
	 * @param string $phase         Current phase: 'finalizing' for progress updates,
	 *                              'closing' for pre-close checkpoint,
	 *                              'cancellation_check' for cancellation checks only.
	 * @param int    $current       Current file count processed.
	 * @param int    $total         Total file count.
	 * @param int    $zip_size      Current actual ZIP file size in bytes (-1 for cancellation check or closing phase).
	 * @param int    $expected_size Expected final ZIP size in bytes.
	 * @throws Exception If backup is cancelled.
	 */
	public function archive_progress_callback( $phase, $current, $total, $zip_size, $expected_size ) {
		if ( empty( $this->current_backup_id ) ) {
			return;
		}

		// Check for cancellation - always check regardless of phase
		if ( $this->is_cancelled( $this->current_backup_id ) ) {
			throw new Exception( 'BACKUP_CANCELLED' );
		}

		// Handle 'closing' phase - this is a checkpoint before $zip->close()
		// The close operation writes the ZIP's central directory and can be slow for large archives
		// If the process is terminated during close, this state helps detect orphaned completed backups
		if ( 'closing' === $phase ) {
			$this->update_state( $this->current_backup_id, array(
				'progress'       => $this->calculate_progress( 'archive', 100 ),
				'closing_at'     => time(), // Timestamp when closing started
				'heartbeat_at'   => time(), // Heartbeat for stall detection.
				'sub_progress'   => array(
					'current'       => $current,
					'total'         => $total,
					'label'         => 'closing',
					'expected_size' => $expected_size,
				),
			) );
			return;
		}

		// If this is a cancellation check only (zip_size = -1), don't update state
		if ( 'cancellation_check' === $phase || -1 === $zip_size ) {
			return;
		}

		// Progress is based on file count (0-100% of archive step).
		// The actual zip_size is reported for display.
		$file_percent = $total > 0 ? ( $current / $total ) * 100 : 0;

		$this->update_state( $this->current_backup_id, array(
			'progress'     => $this->calculate_progress( 'archive', $file_percent ),
			'heartbeat_at' => time(), // Heartbeat for stall detection.
			'sub_progress' => array(
				'current'       => $current,
				'total'         => $total,
				'label'         => 'finalizing',
				'zip_size'      => $zip_size,
				'expected_size' => $expected_size,
			),
		) );
	}

	/**
	 * Read backup state from the state file, then the transient.
	 *
	 * File state is the source of truth for chunk cursors. The transient can lag behind
	 * another worker and must not be allowed to rewind pack or append progress.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @return array<string,mixed>
	 */
	private function read_authoritative_backup_state( $backup_id ) {
		$state = $this->helper->find_backup_state_file( $backup_id );
		if ( is_array( $state ) ) {
			return $state;
		}
		$state = get_transient( 'asenha_backup_state_' . $backup_id );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Compare two chunked-pack cursors.
	 *
	 * A higher chunk index is always ahead. At the same index, the larger merged offset is ahead.
	 * The in-chunk entry index only breaks a tie when the offset is also equal.
	 *
	 * @since 8.7.0
	 *
	 * @param int $index_a  Chunk index A.
	 * @param int $offset_a Merged offset A.
	 * @param int $entry_a  In-chunk entry A.
	 * @param int $index_b  Chunk index B.
	 * @param int $offset_b Merged offset B.
	 * @param int $entry_b  In-chunk entry B.
	 * @return int 1 when A is ahead, -1 when B is ahead, 0 when equal.
	 */
	private function compare_pack_cursors( $index_a, $offset_a, $entry_a, $index_b, $offset_b, $entry_b ) {
		$index_a  = (int) $index_a;
		$offset_a = (int) $offset_a;
		$entry_a  = (int) $entry_a;
		$index_b  = (int) $index_b;
		$offset_b = (int) $offset_b;
		$entry_b  = (int) $entry_b;

		if ( $index_a !== $index_b ) {
			return ( $index_a > $index_b ) ? 1 : -1;
		}
		if ( $offset_a !== $offset_b ) {
			return ( $offset_a > $offset_b ) ? 1 : -1;
		}
		if ( $entry_a !== $entry_b ) {
			return ( $entry_a > $entry_b ) ? 1 : -1;
		}
		return 0;
	}

	/**
	 * Rank chunked archive phases so a stale worker cannot move pack back to append.
	 *
	 * @since 8.7.0
	 *
	 * @param string $phase archive_chunked_phase value.
	 * @return int
	 */
	private function chunked_archive_phase_rank( $phase ) {
		switch ( (string) $phase ) {
			case 'done':
				return 3;
			case 'pack':
				return 2;
			case 'append':
				return 1;
			default:
				return 0;
		}
	}

	/**
	 * Keep the further-ahead chunked archive cursor when merging a state update.
	 *
	 * A slower worker's transient can still hold an older chunk list or pack index. Writing
	 * that snapshot back would point pack at a chunk zip the faster worker already deleted.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $state     Merged state about to be saved.
	 * @param array<string,mixed> $file_state State already stored in the backup state file.
	 * @return array<string,mixed>
	 */
	private function merge_ahead_chunked_archive_cursors( array $state, array $file_state ) {
		$file_phase = isset( $file_state['archive_chunked_phase'] ) ? (string) $file_state['archive_chunked_phase'] : '';
		$state_phase = isset( $state['archive_chunked_phase'] ) ? (string) $state['archive_chunked_phase'] : '';
		if ( $this->chunked_archive_phase_rank( $file_phase ) > $this->chunked_archive_phase_rank( $state_phase ) ) {
			$state['archive_chunked_phase'] = $file_phase;
		}

		$file_index  = isset( $file_state['archive_pack_chunk_index'] ) ? (int) $file_state['archive_pack_chunk_index'] : 0;
		$file_offset = isset( $file_state['archive_pack_offset'] ) ? (int) $file_state['archive_pack_offset'] : 0;
		$file_entry  = isset( $file_state['archive_pack_entry_in_chunk_index'] ) ? (int) $file_state['archive_pack_entry_in_chunk_index'] : 0;
		$state_index  = isset( $state['archive_pack_chunk_index'] ) ? (int) $state['archive_pack_chunk_index'] : 0;
		$state_offset = isset( $state['archive_pack_offset'] ) ? (int) $state['archive_pack_offset'] : 0;
		$state_entry  = isset( $state['archive_pack_entry_in_chunk_index'] ) ? (int) $state['archive_pack_entry_in_chunk_index'] : 0;
		if ( $this->compare_pack_cursors( $file_index, $file_offset, $file_entry, $state_index, $state_offset, $state_entry ) > 0 ) {
			$state['archive_pack_chunk_index']          = $file_index;
			$state['archive_pack_offset']               = $file_offset;
			$state['archive_pack_entry_in_chunk_index'] = $file_entry;
			if ( isset( $file_state['archive_pack_entries_count'] ) ) {
				$state['archive_pack_entries_count'] = (int) $file_state['archive_pack_entries_count'];
			}
			if ( isset( $file_state['archive_pack_cdh_size'] ) ) {
				$state['archive_pack_cdh_size'] = (int) $file_state['archive_pack_cdh_size'];
			}
		}

		$file_chunks = ( isset( $file_state['archive_chunks_files'] ) && is_array( $file_state['archive_chunks_files'] ) )
			? $file_state['archive_chunks_files']
			: array();
		$state_chunks = ( isset( $state['archive_chunks_files'] ) && is_array( $state['archive_chunks_files'] ) )
			? $state['archive_chunks_files']
			: array();
		if ( count( $file_chunks ) > count( $state_chunks ) ) {
			$state['archive_chunks_files'] = $file_chunks;
			if ( isset( $file_state['archive_chunks_total_size'] ) ) {
				$state['archive_chunks_total_size'] = (int) $file_state['archive_chunks_total_size'];
			}
		}

		$file_chunks_index  = isset( $file_state['archive_chunks_index'] ) ? (int) $file_state['archive_chunks_index'] : 0;
		$state_chunks_index = isset( $state['archive_chunks_index'] ) ? (int) $state['archive_chunks_index'] : 0;
		if ( $file_chunks_index > $state_chunks_index ) {
			$state['archive_chunks_index'] = $file_chunks_index;
		}

		$file_archive_offset  = isset( $file_state['archive_offset'] ) ? (int) $file_state['archive_offset'] : 0;
		$state_archive_offset = isset( $state['archive_offset'] ) ? (int) $state['archive_offset'] : 0;
		if ( $file_archive_offset > $state_archive_offset ) {
			$state['archive_offset'] = $file_archive_offset;
		}

		$file_epoch  = isset( $file_state['archive_worker_epoch'] ) ? (int) $file_state['archive_worker_epoch'] : 0;
		$state_epoch = isset( $state['archive_worker_epoch'] ) ? (int) $state['archive_worker_epoch'] : 0;
		if ( $file_epoch > $state_epoch ) {
			$state['archive_worker_epoch'] = $file_epoch;
			if ( isset( $file_state['archive_worker_token'] ) ) {
				$state['archive_worker_token'] = (string) $file_state['archive_worker_token'];
			}
		}

		return $state;
	}

	/**
	 * Claim ownership of the next chunked-archive worker epoch.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id Backup ID.
	 * @return bool True when this worker's token is the one stored after the claim.
	 */
	private function claim_chunked_archive_worker( $backup_id ) {
		$file  = $this->read_authoritative_backup_state( $backup_id );
		$epoch = isset( $file['archive_worker_epoch'] ) ? (int) $file['archive_worker_epoch'] : 0;
		$token = wp_generate_password( 12, false, false );

		$this->chunked_worker_token         = $token;
		$this->chunked_worker_epoch_claimed = $epoch + 1;
		$this->chunked_worker_start_pack_index    = isset( $file['archive_pack_chunk_index'] ) ? (int) $file['archive_pack_chunk_index'] : 0;
		$this->chunked_worker_start_pack_offset   = isset( $file['archive_pack_offset'] ) ? (int) $file['archive_pack_offset'] : 0;
		$this->chunked_worker_start_pack_entry    = isset( $file['archive_pack_entry_in_chunk_index'] ) ? (int) $file['archive_pack_entry_in_chunk_index'] : 0;
		$this->chunked_worker_start_append_offset = isset( $file['archive_offset'] ) ? (int) $file['archive_offset'] : 0;
		$this->chunked_worker_start_chunks_count  = ( isset( $file['archive_chunks_files'] ) && is_array( $file['archive_chunks_files'] ) )
			? count( $file['archive_chunks_files'] )
			: 0;

		$this->update_state(
			$backup_id,
			array(
				'archive_worker_epoch' => $epoch + 1,
				'archive_worker_token' => $token,
			)
		);

		$after       = $this->read_authoritative_backup_state( $backup_id );
		$saved_token = isset( $after['archive_worker_token'] ) ? (string) $after['archive_worker_token'] : '';
		$saved_epoch = isset( $after['archive_worker_epoch'] ) ? (int) $after['archive_worker_epoch'] : 0;

		return ( $saved_token === $token && $saved_epoch <= $this->chunked_worker_epoch_claimed );
	}

	/**
	 * Whether a saved pack cursor is already past a chunk this worker still expected to read.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $saved_state Saved backup state.
	 * @param int                 $chunk_index Chunk metadata index that was missing.
	 * @param int                 $pack_offset Offset this worker had reached.
	 * @param int                 $pack_entry  In-chunk entry this worker had reached.
	 * @return bool
	 */
	private function saved_pack_cursor_is_past_chunk( array $saved_state, $chunk_index, $pack_offset, $pack_entry ) {
		$saved_index  = isset( $saved_state['archive_pack_chunk_index'] ) ? (int) $saved_state['archive_pack_chunk_index'] : 0;
		$saved_offset = isset( $saved_state['archive_pack_offset'] ) ? (int) $saved_state['archive_pack_offset'] : 0;
		$saved_entry  = isset( $saved_state['archive_pack_entry_in_chunk_index'] ) ? (int) $saved_state['archive_pack_entry_in_chunk_index'] : 0;

		return $this->compare_pack_cursors( $saved_index, $saved_offset, $saved_entry, (int) $chunk_index, (int) $pack_offset, (int) $pack_entry ) > 0
			&& $saved_index > (int) $chunk_index;
	}

	/**
	 * Whether this request is a stale chunked-archive worker and must not fail the backup.
	 *
	 * Also acquires the backup lock when this worker is the current owner and the lock is free,
	 * so the failure cleanup that follows cannot race a successor. The lock stays held for the
	 * caller to release after cleanup.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_id  Backup ID.
	 * @param string $backup_dir Backup directory that holds the lock file.
	 * @return bool
	 */
	private function is_stale_chunked_archive_worker( $backup_id, $backup_dir ) {
		if ( '' === $this->chunked_worker_token && null === $this->chunked_worker_start_pack_index ) {
			return false;
		}

		$file = $this->read_authoritative_backup_state( $backup_id );
		if ( '' !== $this->chunked_worker_token ) {
			$file_token = isset( $file['archive_worker_token'] ) ? (string) $file['archive_worker_token'] : '';
			$file_epoch = isset( $file['archive_worker_epoch'] ) ? (int) $file['archive_worker_epoch'] : 0;
			if ( ( '' !== $file_token && $file_token !== $this->chunked_worker_token ) || ( $this->chunked_worker_epoch_claimed > 0 && $file_epoch > $this->chunked_worker_epoch_claimed ) ) {
				return true;
			}
		}

		if ( null !== $this->chunked_worker_start_pack_index ) {
			$saved_index  = isset( $file['archive_pack_chunk_index'] ) ? (int) $file['archive_pack_chunk_index'] : 0;
			$saved_offset = isset( $file['archive_pack_offset'] ) ? (int) $file['archive_pack_offset'] : 0;
			$saved_entry  = isset( $file['archive_pack_entry_in_chunk_index'] ) ? (int) $file['archive_pack_entry_in_chunk_index'] : 0;
			if ( $this->compare_pack_cursors( $saved_index, $saved_offset, $saved_entry, (int) $this->chunked_worker_start_pack_index, (int) $this->chunked_worker_start_pack_offset, (int) $this->chunked_worker_start_pack_entry ) > 0 ) {
				return true;
			}
		}

		if ( null !== $this->chunked_worker_start_append_offset ) {
			$saved_offset = isset( $file['archive_offset'] ) ? (int) $file['archive_offset'] : 0;
			$saved_count  = ( isset( $file['archive_chunks_files'] ) && is_array( $file['archive_chunks_files'] ) ) ? count( $file['archive_chunks_files'] ) : 0;
			if ( $saved_offset > (int) $this->chunked_worker_start_append_offset && $saved_count > (int) $this->chunked_worker_start_chunks_count ) {
				return true;
			}
		}

		if ( null === $this->backup_lock_handle && ! $this->acquire_backup_lock( $backup_id, $backup_dir ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Find a recorded chunk entry by its 1-based chunk index.
	 *
	 * @since 8.7.0
	 *
	 * @param array<int,mixed> $chunks_files Recorded chunk metadata.
	 * @param int              $chunk_index  1-based chunk index.
	 * @return array<string,mixed>|null
	 */
	private function find_recorded_chunk_by_index( $chunks_files, $chunk_index ) {
		if ( ! is_array( $chunks_files ) ) {
			return null;
		}
		$chunk_index = (int) $chunk_index;
		foreach ( $chunks_files as $chunk_meta ) {
			if ( ! is_array( $chunk_meta ) ) {
				continue;
			}
			$recorded_index = isset( $chunk_meta['index'] ) ? (int) $chunk_meta['index'] : 0;
			if ( $recorded_index === $chunk_index ) {
				return $chunk_meta;
			}
		}
		return null;
	}

	/**
	 * Update backup state
	 *
	 * @param string $backup_id Backup ID.
	 * @param array  $updates   State updates.
	 */
	private function update_state( $backup_id, $updates ) {
		$state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $state ) {
			$state = $this->helper->find_backup_state_file( $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			return;
		}

		// Preserve stable sub_progress stats across step transitions.
		//
		// The backup engine overwrites sub_progress frequently (files scan, DB export, archiving),
		// but some fields are useful to keep around for richer UI status (especially transfer UI
		// during package creation). Carry these forward unless the caller explicitly overwrites them.
		if ( isset( $updates['sub_progress'] ) && is_array( $updates['sub_progress'] ) ) {
			$prev_sub_progress = isset( $state['sub_progress'] ) && is_array( $state['sub_progress'] )
				? $state['sub_progress']
				: array();

			$carry_keys = array(
				// Files scan summary.
				'total_files',
				'files_size',

				// Database export summary.
				'table_count',
				'row_count',
				'db_size',
				'sql_file_size',
			);

			foreach ( $carry_keys as $key ) {
				if ( ! array_key_exists( $key, $updates['sub_progress'] ) && array_key_exists( $key, $prev_sub_progress ) ) {
					$updates['sub_progress'][ $key ] = $prev_sub_progress[ $key ];
				}
			}
		}

		// Check if cancelled - only allow updates that include cancelled status or cleanup_complete flag
		if ( 'cancelled' === $state['status'] ) {
			$allowed = false;
			// Allow if updating to cancelled status
			if ( isset( $updates['status'] ) && 'cancelled' === $updates['status'] ) {
				$allowed = true;
			}
			// Allow if setting cleanup_complete flag
			if ( isset( $updates['cleanup_complete'] ) ) {
				$allowed = true;
			}
			if ( ! $allowed ) {
				return;
			}
		}

		$state = array_merge( $state, $updates );

		// Never let a slower worker rewind chunked append/pack progress that is already on disk.
		$file_state = $this->helper->find_backup_state_file( $backup_id );
		if ( is_array( $file_state ) ) {
			$state = $this->merge_ahead_chunked_archive_cursors( $state, $file_state );
		}

		// Best-effort: update transient (may be unreliable under some object cache setups).
		set_transient( 'asenha_backup_state_' . $backup_id, $state, HOUR_IN_SECONDS );

		// Always write file-based state for reliable polling.
		$backup_dir = isset( $state['backup_dir'] ) ? (string) $state['backup_dir'] : '';
		$this->helper->save_backup_state_file( $backup_id, $state, $backup_dir );

		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';
		if ( in_array( $status, array( 'starting', 'running' ), true ) ) {
			$this->ensure_backup_watchdog_scheduled();
		}

		if ( function_exists( 'asenha_site_backup_sync_policy_run_lock_from_backup_state' ) ) {
			asenha_site_backup_sync_policy_run_lock_from_backup_state( $state );
		}
	}

	/**
	 * Ensure the background backup watchdog remains scheduled while a backup is active.
	 *
	 * Long policy backups can run without an open progress UI. Scheduling from state updates
	 * makes the watchdog self-healing if WP-Cron drops or misses the previous event.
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

		if ( wp_next_scheduled( 'asenha_site_backup_watchdog' ) ) {
			return;
		}

		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'asenha_site_backup_watchdog' );
	}

	/**
	 * Check if the backup has been cancelled
	 *
	 * Forces a fresh read from the database by clearing the object cache first.
	 * This is critical because the cancellation is set by a different PHP process
	 * (the AJAX cancel request) and the background backup process might have
	 * a stale cached copy of the transient.
	 *
	 * @param string $backup_id Backup ID.
	 * @return bool True if cancelled, false otherwise.
	 */
	public function is_cancelled( $backup_id ) {
		$transient_key = 'asenha_backup_state_' . $backup_id;

		// Force fresh read by clearing object cache for this transient
		// This ensures the background process sees cancellation set by another request
		wp_cache_delete( $transient_key, 'transient' );
		wp_cache_delete( '_transient_' . $transient_key, 'options' );

		$state = get_transient( $transient_key );
		if ( false === $state ) {
			$state = $this->helper->find_backup_state_file( $backup_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			return false;
		}
		return isset( $state['status'] ) && 'cancelled' === $state['status'];
	}

	/**
	 * Cleanup backup files and resources
	 *
	 * Deletes temporary directory and partial backup ZIP file.
	 *
	 * @param string      $backup_id   Backup ID.
	 * @param string|null $backup_path Optional. Path to partial backup ZIP file.
	 * @return bool True on success.
	 */
	public function cleanup_backup( $backup_id, $backup_path = null ) {
		$state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $state ) {
			$state = $this->helper->find_backup_state_file( $backup_id );
		}

		$backup_dir = ( is_array( $state ) && ! empty( $state['backup_dir'] ) ) ? (string) $state['backup_dir'] : $this->helper->get_backup_directory();
		$temp_dir   = $backup_dir . '/temp_' . $backup_id;

		// Delete temporary directory if it exists
		if ( is_dir( $temp_dir ) ) {
			$this->file_handler->delete_directory( $temp_dir );
		}

		// Delete partial backup ZIP if path provided and file exists
		if ( ! empty( $backup_path ) && file_exists( $backup_path ) ) {
			wp_delete_file( $backup_path );
		}

		// Also try to find and delete any partial ZIP matching this backup ID pattern
		// Backup files are named: {site}_{type}_{date}_{random}.zip
		// We need to check the backup state for the filename
		if ( $state && is_array( $state ) && ! empty( $state['filename'] ) ) {
			$potential_path = $backup_dir . '/' . $state['filename'];
			if ( file_exists( $potential_path ) ) {
				wp_delete_file( $potential_path );
			}
		}

		// Log the cancellation cleanup
		$backup_type = ( is_array( $state ) && ! empty( $state['type'] ) ) ? (string) $state['type'] : 'unknown';

		$this->logger->log(
			'backup',
			'cancelled',
			__( 'Backup cancelled by user', 'admin-site-enhancements' ),
			$this->get_backup_log_details( $backup_id, $backup_type, $state )
		);

		// Delete the transient
		delete_transient( 'asenha_backup_state_' . $backup_id );
		// Delete file-based backup state too.
		$this->helper->delete_backup_state_file( $backup_id, $backup_dir );

		// Delete worker lock file (best-effort).
		$this->helper->delete_backup_lock_file( $backup_id, $backup_dir );
		$this->helper->delete_operation_secret( $backup_id, $backup_dir );

		return true;
	}

	/**
	 * Create backup manifest
	 *
	 * @param string $backup_id   Backup ID.
	 * @param string $backup_type Backup type.
	 * @param array  $files       Files in backup.
	 * @return array Manifest data
	 */
	private function create_manifest( $backup_id, $backup_type, $files ) {
		global $wp_version, $wpdb;

		$server_info = $this->helper->get_server_info();

		// Get database and files stats from completed_stats (set during export phases)
		$current_state = get_transient( 'asenha_backup_state_' . $backup_id );
		if ( false === $current_state ) {
			$current_state = $this->helper->find_backup_state_file( $backup_id );
		}

		$completed_stats = ( is_array( $current_state ) && isset( $current_state['completed_stats'] ) ) ? $current_state['completed_stats'] : array();
		$db_table_count  = isset( $completed_stats['database']['table_count'] ) ? $completed_stats['database']['table_count'] : 0;
		$db_row_count    = isset( $completed_stats['database']['row_count'] ) ? $completed_stats['database']['row_count'] : 0;
		$db_size         = isset( $completed_stats['database']['db_size'] ) ? $completed_stats['database']['db_size'] : 0;
		$db_table_rows   = isset( $completed_stats['database']['table_rows'] ) ? $completed_stats['database']['table_rows'] : array();
		$files_size      = isset( $completed_stats['files']['files_size'] ) ? $completed_stats['files']['files_size'] : 0;
		$files_delta_stats = isset( $completed_stats['files']['delta_stats'] ) && is_array( $completed_stats['files']['delta_stats'] )
			? $completed_stats['files']['delta_stats']
			: array();

		$template_id = ( is_array( $current_state ) && isset( $current_state['template_id'] ) ) ? sanitize_text_field( (string) $current_state['template_id'] ) : '';
		$template_scope_hash = ( is_array( $current_state ) && isset( $current_state['template_scope_hash'] ) ) ? sanitize_text_field( (string) $current_state['template_scope_hash'] ) : '';
		$template_pattern = ( is_array( $current_state ) && isset( $current_state['template_pattern'] ) ) ? sanitize_key( (string) $current_state['template_pattern'] ) : '';
		if ( ! in_array( $template_pattern, array( 'exclude', 'include' ), true ) ) {
			$template_pattern = '';
		}

		$included_tables = ( is_array( $current_state ) && isset( $current_state['included_tables'] ) && is_array( $current_state['included_tables'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $current_state['included_tables'] ) ) )
			: array();
		$included_wp_content_paths = ( is_array( $current_state ) && isset( $current_state['included_wp_content_paths'] ) && is_array( $current_state['included_wp_content_paths'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $current_state['included_wp_content_paths'] ) ) )
			: array();

		$backup_method = ( is_array( $current_state ) && isset( $current_state['backup_method'] ) ) ? sanitize_key( (string) $current_state['backup_method'] ) : 'baseline';
		if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
			$backup_method = 'baseline';
		}
		$chain_id = ( is_array( $current_state ) && isset( $current_state['chain_id'] ) ) ? sanitize_text_field( (string) $current_state['chain_id'] ) : '';
		$base_filename = ( is_array( $current_state ) && isset( $current_state['base_filename'] ) ) ? $this->helper->sanitize_backup_filename_basename( (string) $current_state['base_filename'] ) : '';
		$parent_filename = ( is_array( $current_state ) && isset( $current_state['parent_filename'] ) ) ? $this->helper->sanitize_backup_filename_basename( (string) $current_state['parent_filename'] ) : '';
		$sequence = ( is_array( $current_state ) && isset( $current_state['sequence'] ) ) ? (int) $current_state['sequence'] : 0;
		$policy_id = ( is_array( $current_state ) && isset( $current_state['policy_id'] ) ) ? sanitize_text_field( (string) $current_state['policy_id'] ) : '';
		$policy_title = ( is_array( $current_state ) && isset( $current_state['policy_title'] ) ) ? sanitize_text_field( (string) $current_state['policy_title'] ) : '';

		$db_is_complete = ( is_array( $current_state ) && isset( $current_state['db_is_complete'] ) ) ? (bool) $current_state['db_is_complete'] : true;
		$db_excluded_tables = ( is_array( $current_state ) && isset( $current_state['excluded_tables'] ) && is_array( $current_state['excluded_tables'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $current_state['excluded_tables'] ) ) )
			: array();
		$files_excluded_paths = ( is_array( $current_state ) && isset( $current_state['excluded_wp_content_paths'] ) && is_array( $current_state['excluded_wp_content_paths'] ) )
			? array_values( array_filter( array_map( 'sanitize_text_field', (array) $current_state['excluded_wp_content_paths'] ) ) )
			: array();
		$archive_encryption_enabled = ( is_array( $current_state ) && ! empty( $current_state['archive_encryption_enabled'] ) );
		$archive_encryption_algo = ( is_array( $current_state ) && ! empty( $current_state['archive_encryption_algo'] ) )
			? sanitize_key( (string) $current_state['archive_encryption_algo'] )
			: '';

		return array(
			'version'          => '1.0',
			'ase_version'      => ASENHA_VERSION,
			'backup_id'        => $backup_id,
			'backup_type'      => $backup_type,
			'type'             => $backup_type, // Alias for migration validation.
			'backup_method'    => $backup_method,
			'chain_id'         => $chain_id,
			'base_filename'    => $base_filename,
			'parent_filename'  => $parent_filename,
			'sequence'         => (int) $sequence,
			'policy_id'        => $policy_id,
			'policy_title'     => $policy_title,
			'created_at'       => gmdate( 'Y-m-d H:i:s' ),
			'site_url'         => get_site_url(),
			'home_url'         => get_home_url(),
			// WordPress root path. Used for migration path search/replace when the site is moved.
			'abspath'          => ABSPATH,
			'wp_version'       => $wp_version,
			'php_version'      => PHP_VERSION,
			'db_prefix'        => $wpdb->prefix,
			'db_charset'       => $wpdb->charset,
			'db_collate'       => $wpdb->collate,
			'db_table_count'   => $db_table_count,
			'db_row_count'     => $db_row_count,
			'db_table_rows'    => $db_table_rows,
			'db_is_complete'   => $db_is_complete,
			'db_excluded_tables' => $db_excluded_tables,
			'db_size'          => $db_size,
			'web_server'       => $server_info['web_server'],
			'is_multisite'     => is_multisite(),
			'active_theme'     => get_stylesheet(),
			'active_plugins'   => get_option( 'active_plugins', array() ),
			'file_count'       => count( $files ),
			'files_size'       => $files_size,
			'template_id'      => $template_id,
			'template_scope_hash' => $template_scope_hash,
			'template_pattern' => $template_pattern,
			'included_tables'  => $included_tables,
			'included_wp_content_paths' => $included_wp_content_paths,
			'files_excluded_paths' => $files_excluded_paths,
			'archive_encryption_enabled' => (bool) $archive_encryption_enabled,
			'archive_encryption_algo' => $archive_encryption_enabled ? ( $archive_encryption_algo ? $archive_encryption_algo : 'aes-256' ) : '',
			'archive_passphrase_required' => (bool) $archive_encryption_enabled,
			'delta_stats'      => $files_delta_stats,
		);
	}
}

