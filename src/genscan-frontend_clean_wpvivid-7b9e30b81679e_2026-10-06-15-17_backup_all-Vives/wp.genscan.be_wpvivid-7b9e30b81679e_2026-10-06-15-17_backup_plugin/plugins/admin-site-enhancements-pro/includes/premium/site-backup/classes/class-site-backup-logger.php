<?php
/**
 * Site Backup Logger Class
 *
 * Handles logging of backup, restore, and migration operations.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Logger
 */
class ASENHA_Site_Backup_Logger {

	/**
	 * Default maximum number of log rows to retain (site-wide setting).
	 *
	 * @var int
	 */
	private const LOG_MAX_ENTRIES_DEFAULT = 5000;

	/**
	 * Option key under admin_site_enhancements_extra.site_backup.
	 *
	 * @var string
	 */
	private const LOG_MAX_ENTRIES_OPTION_KEY = 'log_max_entries';

	/**
	 * Table name
	 *
	 * @var string
	 */
	private $table_name;

	/**
	 * Constructor
	 */
	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'asenha_backup_logs';
	}

	/**
	 * Create the logs table
	 */
	public function create_table() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$this->table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			backup_id varchar(64) DEFAULT NULL,
			operation varchar(32) NOT NULL,
			status varchar(32) NOT NULL,
			message text NOT NULL,
			details longtext DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY backup_id (backup_id),
			KEY operation (operation),
			KEY status (status),
			KEY created_at (created_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		delete_transient( 'asenha_backup_logs_table_exists' );
	}

	/**
	 * Log an operation
	 *
	 * @param string $operation Operation type (backup, restore, migration, delete, upload).
	 * @param string $status    Status (started, running, completed, failed, warning).
	 * @param string $message   Log message.
	 * @param array  $details   Additional details.
	 * @return int|false Insert ID or false on failure.
	 */
	public function log( $operation, $status, $message, $details = array() ) {
		global $wpdb;

		$backup_id = isset( $details['backup_id'] ) ? $details['backup_id'] : null;
		unset( $details['backup_id'] );

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$this->table_name,
			array(
				'backup_id'   => $backup_id,
				'operation'   => $operation,
				'status'      => $status,
				'message'     => $message,
				'details'     => ! empty( $details ) ? wp_json_encode( $details ) : null,
				'created_at'  => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $result ) {
			return false;
		}

		$this->maybe_trim_logs_to_max_entries();

		return $wpdb->insert_id;
	}

	/**
	 * Allowed values for maximum log entries (site-wide retention cap).
	 *
	 * @return array<int>
	 */
	public static function get_log_max_entries_allowed_values() {
		$options = array( 100, 500, 1000, 2500, 5000, 10000, 25000, 50000, 100000 );

		/**
		 * Filter allowed max log entry counts for Backup and Migration > Logs.
		 *
		 * @param array<int> $options Allowed values.
		 */
		$options = apply_filters( 'asenha_site_backup_log_max_entries_options', $options );

		if ( ! is_array( $options ) ) {
			$options = array( 100, 500, 1000, 2500, 5000, 10000, 25000, 50000, 100000 );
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
			$options = array( self::LOG_MAX_ENTRIES_DEFAULT );
		}

		return $options;
	}

	/**
	 * Default max log entries when the option is unset or invalid.
	 *
	 * @return int
	 */
	public static function get_log_max_entries_default() {
		return self::LOG_MAX_ENTRIES_DEFAULT;
	}

	/**
	 * Read stored max log entries from ASE extra option (validated against allowlist).
	 *
	 * @return int
	 */
	public function get_stored_log_max_entries() {
		$options = get_option( ASENHA_SLUG_U . '_extra', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$raw = isset( $options['site_backup'][ self::LOG_MAX_ENTRIES_OPTION_KEY ] )
			? absint( (string) $options['site_backup'][ self::LOG_MAX_ENTRIES_OPTION_KEY ] )
			: 0;

		$allowed = self::get_log_max_entries_allowed_values();
		if ( in_array( $raw, $allowed, true ) ) {
			return $raw;
		}

		return self::get_log_max_entries_default();
	}

	/**
	 * Trim the log table so at most $max rows remain (newest by id).
	 *
	 * @param int $max Maximum rows to keep.
	 * @return int|false Rows deleted, or false on failure.
	 */
	public function trim_logs_to_max_entries( $max ) {
		global $wpdb;

		$max = absint( $max );
		$allowed = self::get_log_max_entries_allowed_values();
		if ( ! in_array( $max, $allowed, true ) ) {
			$max = self::get_log_max_entries_default();
		}

		$table = $this->table_name;

		// Prefer a single DELETE without COUNT; fallback for DBs that reject nested deletes.
		$sql = $wpdb->prepare(
			"DELETE FROM {$table} WHERE id < (
				SELECT cutoff_id FROM (
					SELECT MIN(inner_id) AS cutoff_id FROM (
						SELECT id AS inner_id FROM {$table} ORDER BY id DESC LIMIT %d
					) AS innermost
				) AS mid
			)",
			$max
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$deleted = $wpdb->query( $sql );

		if ( false === $deleted ) {
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $count > $max ) {
				$limit = $count - $max;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $limit ) );
			} else {
				$deleted = 0;
			}
		}

		return $deleted;
	}

	/**
	 * Enforce stored max entries after a new log row (keeps table bounded during heavy logging).
	 *
	 * @return void
	 */
	private function maybe_trim_logs_to_max_entries() {
		$max = $this->get_stored_log_max_entries();
		$this->trim_logs_to_max_entries( $max );
	}

	/**
	 * Get logs
	 *
	 * @param int    $limit     Number of logs to retrieve.
	 * @param int    $offset    Offset for pagination.
	 * @param array  $filters   Filters (operation, status, message, date_from, date_to).
	 * @return array Array of log entries.
	 */
	public function get_logs( $limit = 50, $offset = 0, $filters = array() ) {
		global $wpdb;

		$where = array( '1=1' );
		$values = array();

		// Apply filters
		if ( ! empty( $filters['operation'] ) ) {
			$where[] = 'operation = %s';
			$values[] = $filters['operation'];
		}

		if ( ! empty( $filters['status'] ) ) {
			$where[] = 'status = %s';
			$values[] = $filters['status'];
		}

		if ( ! empty( $filters['message'] ) ) {
			$where[] = 'message LIKE %s';
			$values[] = '%' . $wpdb->esc_like( $filters['message'] ) . '%';
		}

		if ( ! empty( $filters['date_from'] ) ) {
			$where[] = 'created_at >= %s';
			$values[] = $filters['date_from'];
		}

		if ( ! empty( $filters['date_to'] ) ) {
			$where[] = 'created_at <= %s';
			$values[] = $filters['date_to'];
		}

		$where_clause = implode( ' AND ', $where );
		$values[] = $limit;
		$values[] = $offset;

		$sql = "SELECT * FROM {$this->table_name} WHERE {$where_clause} ORDER BY created_at DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );

		// Decode details and format dates
		$date_format = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
		foreach ( $results as &$row ) {
			if ( ! empty( $row['details'] ) ) {
				$row['details'] = json_decode( $row['details'], true );
			}
			// Format date according to WordPress settings (created_at is stored as site-local MySQL datetime).
			if ( ! empty( $row['created_at'] ) ) {
				$row['created_at_formatted'] = mysql2date( $date_format, $row['created_at'] );
			}
		}

		return $results;
	}

	/**
	 * Get logs count
	 *
	 * @param array $filters Filters (operation, status, message, date_from, date_to).
	 * @return int Count of matching logs.
	 */
	public function get_logs_count( $filters = array() ) {
		global $wpdb;

		$where = array( '1=1' );
		$values = array();

		// Apply filters
		if ( ! empty( $filters['operation'] ) ) {
			$where[] = 'operation = %s';
			$values[] = $filters['operation'];
		}

		if ( ! empty( $filters['status'] ) ) {
			$where[] = 'status = %s';
			$values[] = $filters['status'];
		}

		if ( ! empty( $filters['message'] ) ) {
			$where[] = 'message LIKE %s';
			$values[] = '%' . $wpdb->esc_like( $filters['message'] ) . '%';
		}

		if ( ! empty( $filters['date_from'] ) ) {
			$where[] = 'created_at >= %s';
			$values[] = $filters['date_from'];
		}

		if ( ! empty( $filters['date_to'] ) ) {
			$where[] = 'created_at <= %s';
			$values[] = $filters['date_to'];
		}

		$where_clause = implode( ' AND ', $where );

		if ( ! empty( $values ) ) {
			$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_clause}", $values ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$sql = "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_clause}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Get unique operation types used in logs.
	 *
	 * @return array<string>
	 */
	public function get_distinct_operations() {
		return $this->get_distinct_column_values( 'operation' );
	}

	/**
	 * Get unique status types used in logs.
	 *
	 * @return array<string>
	 */
	public function get_distinct_statuses() {
		return $this->get_distinct_column_values( 'status' );
	}

	/**
	 * Get distinct values from a supported log column.
	 *
	 * @param string $column Column name (operation|status).
	 * @return array<string>
	 */
	private function get_distinct_column_values( $column ) {
		global $wpdb;

		$column = sanitize_key( (string) $column );
		if ( ! in_array( $column, array( 'operation', 'status' ), true ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT DISTINCT {$column} FROM {$this->table_name} WHERE {$column} <> '' ORDER BY {$column} ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_col( $sql );
		if ( ! is_array( $results ) ) {
			return array();
		}

		$results = array_filter(
			array_map(
				static function( $value ) {
					return sanitize_key( (string) $value );
				},
				$results
			)
		);

		return array_values( array_unique( $results ) );
	}

	/**
	 * Get log by backup ID
	 *
	 * @param string $backup_id Backup ID.
	 * @return array|null Log entries or null.
	 */
	public function get_logs_by_backup_id( $backup_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table_name} WHERE backup_id = %s ORDER BY created_at ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$backup_id
			),
			ARRAY_A
		);

		return $results;
	}

	/**
	 * Clear all logs
	 *
	 * @return int|false Number of deleted rows or false on failure.
	 */
	public function clear_logs() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->query( "TRUNCATE TABLE {$this->table_name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete old logs
	 *
	 * @param int $days Number of days to keep.
	 * @return int|false Number of deleted rows or false on failure.
	 */
	public function delete_old_logs( $days = 30 ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table_name} WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$days
			)
		);
	}

	/**
	 * Export all log rows for preservation across database restore.
	 *
	 * Returns rows without the auto-increment id so they can be re-inserted later.
	 *
	 * @since 8.8.2
	 *
	 * @return array<int, array<string, string|null>>
	 */
	public function export_rows_for_preservation() {
		global $wpdb;

		if ( ! $this->table_exists() ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_results(
			"SELECT backup_id, operation, status, message, details, created_at FROM {$this->table_name} ORDER BY id ASC",
			ARRAY_A
		);

		if ( ! is_array( $results ) ) {
			return array();
		}

		$rows = array();
		foreach ( $results as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$operation = isset( $row['operation'] ) ? sanitize_key( (string) $row['operation'] ) : '';
			$status    = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : '';
			if ( '' === $operation || '' === $status ) {
				continue;
			}

			$backup_id = isset( $row['backup_id'] ) ? sanitize_text_field( (string) $row['backup_id'] ) : '';
			$rows[]    = array(
				'backup_id'  => '' !== $backup_id ? $backup_id : null,
				'operation'  => $operation,
				'status'     => $status,
				'message'    => isset( $row['message'] ) ? (string) $row['message'] : '',
				'details'    => isset( $row['details'] ) && '' !== (string) $row['details'] ? (string) $row['details'] : null,
				'created_at' => isset( $row['created_at'] ) ? (string) $row['created_at'] : current_time( 'mysql' ),
			);
		}

		return $rows;
	}

	/**
	 * Replace the log table contents with preserved rows from a restore snapshot.
	 *
	 * @since 8.8.2
	 *
	 * @param array<int, array<string, string|null>> $rows Preserved log rows.
	 * @return bool True on success, false on failure.
	 */
	public function replace_with_preserved_rows( array $rows ) {
		global $wpdb;

		if ( ! $this->table_exists() ) {
			$this->create_table();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$truncated = $wpdb->query( "TRUNCATE TABLE {$this->table_name}" );
		if ( false === $truncated ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$operation = isset( $row['operation'] ) ? sanitize_key( (string) $row['operation'] ) : '';
			$status    = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : '';
			if ( '' === $operation || '' === $status ) {
				continue;
			}

			$backup_id = isset( $row['backup_id'] ) ? sanitize_text_field( (string) $row['backup_id'] ) : '';
			$created_at = isset( $row['created_at'] ) ? (string) $row['created_at'] : current_time( 'mysql' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$inserted = $wpdb->insert(
				$this->table_name,
				array(
					'backup_id'  => '' !== $backup_id ? $backup_id : null,
					'operation'  => $operation,
					'status'     => $status,
					'message'    => isset( $row['message'] ) ? (string) $row['message'] : '',
					'details'    => isset( $row['details'] ) && '' !== (string) $row['details'] ? (string) $row['details'] : null,
					'created_at' => $created_at,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s' )
			);

			if ( false === $inserted ) {
				return false;
			}
		}

		$this->trim_logs_to_max_entries( $this->get_stored_log_max_entries() );

		return true;
	}

	/**
	 * Check if table exists
	 *
	 * @return bool True if table exists.
	 */
	public function table_exists() {
		static $exists = null;

		if ( null !== $exists ) {
			return $exists;
		}

		$cached = get_transient( 'asenha_backup_logs_table_exists' );
		if ( '1' === $cached ) {
			$exists = true;
			return true;
		}

		global $wpdb;

		$table_name = $this->table_name;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$table_name
			)
		);

		$exists = ( $result === $table_name );
		if ( $exists ) {
			set_transient( 'asenha_backup_logs_table_exists', '1', DAY_IN_SECONDS );
		}

		return $exists;
	}
}

