<?php
/**
 * Site Backup Database Handler Class
 *
 * Handles database export and import operations.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_DB_Handler
 */
class ASENHA_Site_Backup_DB_Handler {

	/**
	 * Default row fetch size for manual database export.
	 *
	 * Large tables such as wp_postmeta become progressively slower with deep OFFSET
	 * scans and are expensive to escape/concatenate in PHP. Keeping the fetch size
	 * smaller gives us more frequent checkpoints and steadier SQL file growth.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	const DEFAULT_EXPORT_FETCH_BATCH_SIZE = 250;

	/**
	 * Soft byte cap per INSERT statement written to database.sql.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	const DEFAULT_EXPORT_INSERT_BYTES_LIMIT = 524288;

	/**
	 * Tables to exclude from backup
	 *
	 * @var array
	 */
	private $excluded_tables = array();

	/**
	 * Tables to include in backup (allowlist).
	 *
	 * When non-empty, only tables/views whose manifest key is present here will be exported.
	 * Keys use the same convention as the template UI:
	 * - WordPress-prefixed tables: short name (prefix removed), e.g. 'posts'
	 * - Non-prefixed tables: full name, e.g. 'some_plugin_table'
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $included_tables = array();

	/**
	 * Batch size for database operations
	 *
	 * @var int
	 */
	private $batch_size = 1000;

	/**
	 * Number of MySQL 8 collation remaps applied in the last charset conversion.
	 *
	 * @since 8.9.1
	 *
	 * @var int
	 */
	private $last_collation_remap_count = 0;

	/**
	 * Target collation used for the last MySQL 8 collation remapping pass.
	 *
	 * @since 8.9.1
	 *
	 * @var string
	 */
	private $last_collation_remap_target = '';

	/**
	 * Constructor
	 */
	public function __construct() {
		// No tables excluded by default. Use set_excluded_tables() to customize if needed.
		$this->excluded_tables = array();
		$this->included_tables = array();
	}

	/**
	 * Export database to SQL file
	 *
	 * @param string        $directory         Directory to save the SQL file.
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 *                                         Receives: (int $current, int $total, string $table_name, int $table_rows).
	 *                                         Resumable exporters may also pass
	 *                                         (int $rows_exported, array $cursor) as
	 *                                         5th and 6th arguments when supported.
	 * @param array         $resume_state      Optional resumable export cursor.
	 * @return array|WP_Error Array with file_path, table_count, row_count, table_rows, and db_size on success, or WP_Error on failure.
	 */
	public function export_database( $directory, $progress_callback = null, $resume_state = array() ) {
		global $wpdb;

		$sql_file     = $directory . '/database.sql';
		$resume_state = $this->normalize_database_export_resume_state( $resume_state );
		$is_resuming  = $this->can_resume_database_export( $sql_file, $resume_state );

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Open file for writing / append when resuming.
		$handle = fopen( $sql_file, $is_resuming ? 'ab' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new WP_Error( 'file_open_failed', __( 'Failed to create SQL file.', 'admin-site-enhancements' ) );
		}

		// Track total row count across all tables
		$total_row_count = 0;

		// Track per-table row counts for verification during restore
		$table_row_counts = array();

		try {
			if ( ! $is_resuming ) {
				fwrite( $handle, $this->build_database_export_header() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$this->flush_database_export_handle( $handle );
			}

			// Get all tables and views with their types using SHOW FULL TABLES.
			// This returns rows with table name and table type (BASE TABLE or VIEW).
			// Export the active WordPress prefix plus non-prefixed plugin tables (e.g. ahc_*),
			// but skip leftover WordPress table sets that use a different prefix (e.g. wp_*
			// on a site whose $table_prefix is LvPlrfEp). Those leftovers collide after remap.
			$db_name_escaped = $this->escape_mysql_identifier( DB_NAME );
			$tables_result   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				"SHOW FULL TABLES FROM `{$db_name_escaped}`", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_N
			);

			$schema_table_names = array();
			foreach ( $tables_result as $row ) {
				if ( isset( $row[0] ) && is_string( $row[0] ) && '' !== $row[0] ) {
					$schema_table_names[] = $row[0];
				}
			}
			$detected_wp_prefixes = self::detect_wordpress_table_prefixes( $schema_table_names );
			$leftover_wp_prefixes = self::detect_leftover_wordpress_prefixes( $schema_table_names, $wpdb->prefix );
			$skipped_leftover     = array();

			// Separate tables from views
			$tables_to_export = array();
			$views_to_export  = array();

			foreach ( $tables_result as $row ) {
				$table_name       = $row[0];
				$table_type       = isset( $row[1] ) ? $row[1] : 'BASE TABLE';
				$table_short_name = $this->maybe_strip_table_prefix( $table_name, $wpdb->prefix );

				// Include-only mode: export only selected tables/views.
				if ( ! empty( $this->included_tables ) && ! in_array( $table_short_name, $this->included_tables, true ) ) {
					continue;
				}

				// Skip excluded tables/views
				if ( in_array( $table_short_name, $this->excluded_tables, true ) ) {
					continue;
				}

				// Default full backups skip leftover WordPress prefixes. An explicit include
				// list remains an override so a template can still select those tables.
				$explicitly_included = ( ! empty( $this->included_tables ) && in_array( $table_short_name, $this->included_tables, true ) );
				if ( ! $explicitly_included && self::table_belongs_to_leftover_wordpress_prefix( $table_name, $leftover_wp_prefixes, $detected_wp_prefixes ) ) {
					$skipped_leftover[] = $table_name;
					continue;
				}

				if ( 'VIEW' === $table_type ) {
					$views_to_export[] = $table_name;
				} else {
					$tables_to_export[] = $table_name;
				}
			}

			if ( ! empty( $skipped_leftover ) ) {
				$this->log_prefix_table_skip(
					'backup',
					sprintf(
						/* translators: 1: comma-separated leftover prefixes, 2: table count */
						__( 'Skipped leftover WordPress tables with prefix(es) %1$s (%2$d objects). They are not part of the active site prefix and would overwrite remapped tables on restore/migration.', 'admin-site-enhancements' ),
						implode( ', ', $leftover_wp_prefixes ),
						count( $skipped_leftover )
					),
					array(
						'prefixes' => $leftover_wp_prefixes,
						'tables'   => $skipped_leftover,
					)
				);
			}

			// Progress counters are based on BASE TABLE only (views are excluded from the table counter).
			// Views are still exported and restored, but they do not affect the "tables" current/total.
			$total_tables  = count( $tables_to_export );
			$current_table = 0;

			// Determine if the callback supports receiving the per-table row count as a 4th argument.
			// This prevents fatal errors when a callback only declares 3 parameters (PHP 8+).
			$progress_callback_supports_table_rows = false;
			if ( is_callable( $progress_callback ) ) {
				$progress_callback_supports_table_rows = $this->callable_accepts_arg_count( $progress_callback, 4 );
			}
			$progress_callback_supports_export_cursor = false;
			if ( is_callable( $progress_callback ) ) {
				$progress_callback_supports_export_cursor = $this->callable_accepts_arg_count( $progress_callback, 6 );
			}

			// Export tables first (with data)
			foreach ( $tables_to_export as $table ) {
				$current_table++;
				$table_short_name = $this->maybe_strip_table_prefix( $table, $wpdb->prefix );

				// Count rows once per table (exact) and reuse this value for both UI progress and export batching.
				$table_row_count = $this->get_table_row_count( $table );
				$total_row_count += $table_row_count;
				$table_row_counts[ $table_short_name ] = $table_row_count;

				// Skip tables that were already fully exported before a resumed worker died.
				if ( $is_resuming && $current_table < $resume_state['table_index'] ) {
					continue;
				}

				$strategy               = $this->probe_chunking_strategy( $table );
				$pk_column              = ( 'keyset' === $strategy['mode'] ) ? (string) $strategy['pk_column'] : '';
				$is_resumed_same_table  = (
					$is_resuming
					&& $current_table === $resume_state['table_index']
					&& (
						'' === $resume_state['table_name']
						|| $table === $resume_state['table_name']
						|| $table_short_name === $resume_state['table_name']
					)
				);
				$table_resume_state     = array(
					'table_started' => $is_resumed_same_table ? ! empty( $resume_state['table_started'] ) : false,
					'rows_exported' => $is_resumed_same_table ? min( max( 0, (int) $resume_state['rows_exported'] ), $table_row_count ) : 0,
					'offset'        => $is_resumed_same_table ? max( 0, (int) $resume_state['offset'] ) : 0,
					'pk_column'     => $pk_column,
					'last_pk'       => (
						$is_resumed_same_table
						&& '' !== $pk_column
						&& $resume_state['pk_column'] === $pk_column
						&& null !== $resume_state['last_pk']
					) ? (int) $resume_state['last_pk'] : null,
				);

				$table_progress_callback = null;
				if ( is_callable( $progress_callback ) ) {
					$table_progress_callback = function( $rows_exported, $cursor = array() ) use ( $progress_callback, $progress_callback_supports_table_rows, $progress_callback_supports_export_cursor, $current_table, $total_tables, $table, $table_short_name, $table_row_count ) {
						$cursor = is_array( $cursor ) ? $cursor : array();
						$cursor = array_merge(
							array(
								'table_index'      => $current_table,
								'table_name'       => $table,
								'table_short_name' => $table_short_name,
								'table_rows'       => $table_row_count,
							),
							$cursor
						);

						if ( $progress_callback_supports_export_cursor ) {
							call_user_func(
								$progress_callback,
								$current_table,
								$total_tables,
								$table_short_name,
								$table_row_count,
								(int) $rows_exported,
								$cursor
							);
							return;
						}

						if ( $progress_callback_supports_table_rows ) {
							call_user_func( $progress_callback, $current_table, $total_tables, $table_short_name, $table_row_count );
							return;
						}

						call_user_func( $progress_callback, $current_table, $total_tables, $table_short_name );
					};
				}

				$table_result = $this->export_table( $handle, $table, $table_row_count, $table_progress_callback, $table_resume_state );
				if ( is_wp_error( $table_result ) ) {
					throw new Exception( $table_result->get_error_message() );
				}
			}

			// Export views after all tables (views may depend on tables)
			// Views don't have their own data - they query from underlying tables
			if ( ! empty( $views_to_export ) ) {
				fwrite( $handle, "-- --------------------------------------------------------\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "-- Views\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "-- --------------------------------------------------------\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

				foreach ( $views_to_export as $view ) {
					$view_short_name = $this->maybe_strip_table_prefix( $view, $wpdb->prefix );

					// Call progress callback (views have 0 rows).
					// Keep the current table counter unchanged (BASE TABLE only), so progress may show 100%
					// while views are being exported.
					if ( is_callable( $progress_callback ) ) {
						if ( $progress_callback_supports_table_rows ) {
							call_user_func( $progress_callback, $current_table, $total_tables, $view_short_name, 0 );
						} else {
							call_user_func( $progress_callback, $current_table, $total_tables, $view_short_name );
						}
					}

					$this->export_view( $handle, $view );

					// Views don't contribute to row count, but track them for reference
					$table_row_counts[ $view_short_name ] = 0;
				}
			}

			// Write footer
			$footer = "\nCOMMIT;\n\n";
			$footer .= "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n";
			$footer .= "/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n";
			$footer .= "/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n";

			fwrite( $handle, $footer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$this->flush_database_export_handle( $handle );

		} catch ( Exception $e ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'export_failed', $e->getMessage() );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// Determine the exported SQL file size (bytes) for UI summaries.
		// This is different from the database storage size (information_schema) and more relevant to backups.
		clearstatcache( true, $sql_file );
		$sql_file_size = ( file_exists( $sql_file ) ) ? (int) filesize( $sql_file ) : 0;

		return array(
			'file_path'   => $sql_file,
			'table_count' => $total_tables,
			'row_count'   => $total_row_count,
			'table_rows'  => $table_row_counts,
			'db_size'     => $this->get_database_size(),
			'sql_file_size' => $sql_file_size,
		);
	}

	/**
	 * Export a single table
	 *
	 * @param resource      $handle             File handle.
	 * @param string        $table              Table name.
	 * @param int|null      $row_count          Optional. Precomputed row count to reuse (exact). When null, it will be queried.
	 * @param callable|null $progress_callback  Optional resumable progress callback.
	 * @param array         $resume_state       Optional per-table export cursor.
	 * @return array|WP_Error Export result or error.
	 */
	private function export_table( $handle, $table, $row_count = null, $progress_callback = null, $resume_state = array() ) {
		global $wpdb;

		$resume_state  = is_array( $resume_state ) ? $resume_state : array();
		$table_started = ! empty( $resume_state['table_started'] );
		$rows_exported = isset( $resume_state['rows_exported'] ) ? max( 0, (int) $resume_state['rows_exported'] ) : 0;
		$offset        = isset( $resume_state['offset'] ) ? max( 0, (int) $resume_state['offset'] ) : 0;
		$pk_column     = isset( $resume_state['pk_column'] ) ? (string) $resume_state['pk_column'] : '';
		$last_pk       = ( isset( $resume_state['last_pk'] ) && null !== $resume_state['last_pk'] ) ? (int) $resume_state['last_pk'] : null;
		$use_keyset    = ( '' !== $pk_column );

		if ( null === $row_count ) {
			$row_count = $this->get_table_row_count( $table );
		} else {
			$row_count = (int) $row_count;
		}
		$rows_exported = min( $rows_exported, $row_count );
		if ( ! $use_keyset ) {
			$offset = max( $offset, $rows_exported );
		}

		// Table structure.
		if ( ! $table_started ) {
			$create_table = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $create_table ) {
				fwrite( $handle, "-- --------------------------------------------------------\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "--\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "-- Table structure for table `{$table}`\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "--\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "DROP TABLE IF EXISTS `{$table}`;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, $create_table[1] . ";\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}

			if ( $row_count > 0 ) {
				fwrite( $handle, "--\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "-- Dumping data for table `{$table}`\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, "--\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}

			$table_started = true;
			$this->flush_database_export_handle( $handle );

			if ( is_callable( $progress_callback ) ) {
				call_user_func(
					$progress_callback,
					$rows_exported,
					array(
						'table_started' => true,
						'rows_exported' => $rows_exported,
						'offset'        => $offset,
						'pk_column'     => $pk_column,
						'last_pk'       => $use_keyset ? $last_pk : null,
					)
				);
			}
		}

		if ( $row_count > 0 ) {
			// Get columns
			$columns            = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$column_names       = array_column( $columns, 'Field' );
			$column_list        = '`' . implode( '`, `', $column_names ) . '`';
			$column_types       = $this->get_export_column_types( $columns );
			$fetch_batch_size   = $this->get_database_export_fetch_batch_size();
			$insert_bytes_limit = $this->get_database_export_insert_bytes_limit();

			while ( $rows_exported < $row_count ) {
				if ( method_exists( $wpdb, 'check_connection' ) && ! $wpdb->check_connection( false ) ) {
					$wpdb->db_connect();
				}

				if ( $use_keyset ) {
					if ( null === $last_pk ) {
						$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
							$wpdb->prepare(
								"SELECT * FROM `{$table}` ORDER BY `{$pk_column}` ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								$fetch_batch_size
							),
							ARRAY_A
						);
					} else {
						$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
							$wpdb->prepare(
								"SELECT * FROM `{$table}` WHERE `{$pk_column}` > %d ORDER BY `{$pk_column}` ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								$last_pk,
								$fetch_batch_size
							),
							ARRAY_A
						);
					}
				} else {
					$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->prepare(
							"SELECT * FROM `{$table}` LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$fetch_batch_size,
							$offset
						),
						ARRAY_A
					);
				}

				if ( empty( $rows ) ) {
					break;
				}

				$values_buffer       = array();
				$values_buffer_bytes = 0;
				$buffer_last_pk      = $last_pk;

				foreach ( $rows as $row ) {
					$values = array();
					foreach ( $row as $column_name => $value ) {
						$column_type = isset( $column_types[ $column_name ] ) ? $column_types[ $column_name ] : '';
						$values[]    = $this->format_export_value( $value, $column_type );
					}

					$row_sql   = '(' . implode( ', ', $values ) . ')';
					$row_bytes = strlen( $row_sql ) + 2;
					$row_pk    = null;
					if ( $use_keyset && isset( $row[ $pk_column ] ) ) {
						$row_pk = (int) $row[ $pk_column ];
					}

					if ( ! empty( $values_buffer ) && ( $values_buffer_bytes + $row_bytes ) > $insert_bytes_limit ) {
						$this->write_database_export_insert_statement( $handle, $table, $column_list, $values_buffer );
						$rows_exported += count( $values_buffer );
						$offset         = $rows_exported;
						if ( $use_keyset ) {
							$last_pk = $buffer_last_pk;
						}

						if ( is_callable( $progress_callback ) ) {
							call_user_func(
								$progress_callback,
								$rows_exported,
								array(
									'table_started' => true,
									'rows_exported' => $rows_exported,
									'offset'        => $offset,
									'pk_column'     => $pk_column,
									'last_pk'       => $use_keyset ? $last_pk : null,
								)
							);
						}

						$values_buffer       = array();
						$values_buffer_bytes = 0;
					}

					$values_buffer[]       = $row_sql;
					$values_buffer_bytes  += $row_bytes;
					if ( $use_keyset && null !== $row_pk ) {
						$buffer_last_pk = $row_pk;
					}
				}

				if ( ! empty( $values_buffer ) ) {
					$this->write_database_export_insert_statement( $handle, $table, $column_list, $values_buffer );
					$rows_exported += count( $values_buffer );
					$offset         = $rows_exported;
					if ( $use_keyset ) {
						$last_pk = $buffer_last_pk;
					}

					if ( is_callable( $progress_callback ) ) {
						call_user_func(
							$progress_callback,
							$rows_exported,
							array(
								'table_started' => true,
								'rows_exported' => $rows_exported,
								'offset'        => $offset,
								'pk_column'     => $pk_column,
								'last_pk'       => $use_keyset ? $last_pk : null,
							)
						);
					}
				}

				if ( method_exists( $wpdb, 'flush' ) ) {
					$wpdb->flush();
				}

				if ( count( $rows ) < $fetch_batch_size ) {
					break;
				}
			}
		}

		fwrite( $handle, "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->flush_database_export_handle( $handle );

		return array(
			'rows_exported' => $rows_exported,
			'offset'        => $offset,
			'pk_column'     => $pk_column,
			'last_pk'       => $use_keyset ? $last_pk : null,
			'table_started' => $table_started,
		);
	}

	/**
	 * Export a single view (definition only, no data)
	 *
	 * Views don't store their own data - they query from underlying tables.
	 * We only export the view definition (CREATE VIEW statement).
	 *
	 * @param resource $handle File handle.
	 * @param string   $view   View name.
	 * @return void
	 */
	private function export_view( $handle, $view ) {
		global $wpdb;

		// Get view definition using SHOW CREATE VIEW
		$create_view = $wpdb->get_row( "SHOW CREATE VIEW `{$view}`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $create_view && isset( $create_view['Create View'] ) ) {
			fwrite( $handle, "--\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $handle, "-- Structure for view `{$view}`\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $handle, "--\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			// Drop any existing view or table with the same name
			fwrite( $handle, "DROP VIEW IF EXISTS `{$view}`;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $handle, "DROP TABLE IF EXISTS `{$view}`;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			// Strip DEFINER from CREATE VIEW for portability.
			// Many hosts block creating views with a different definer unless the DB user has SUPER/SET USER.
			// Removing DEFINER lets MySQL default to the current user and avoids privilege-related restore/migration failures.
			$create_view_sql = (string) $create_view['Create View'];
			$create_view_sql = preg_replace( '/\s+DEFINER\s*=\s*`?[^`]+`?@`?[^`]+`?\s+/i', ' ', $create_view_sql );
			$create_view_sql = trim( preg_replace( '/\s+/', ' ', (string) $create_view_sql ) );

			// Write the CREATE VIEW statement
			fwrite( $handle, $create_view_sql . ";\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}

		// Note: Views don't have their own data, so we don't export any INSERT statements
	}

	/**
	 * Build a column => type map from DESCRIBE results for export formatting.
	 *
	 * @param array $columns Table columns from DESCRIBE.
	 * @return array<string, string> Column type map keyed by column name.
	 */
	private function get_export_column_types( $columns ) {
		$column_types = array();

		foreach ( $columns as $column ) {
			if ( ! isset( $column['Field'], $column['Type'] ) ) {
				continue;
			}

			$column_types[ $column['Field'] ] = strtolower( (string) $column['Type'] );
		}

		return $column_types;
	}

	/**
	 * Format a single database value for SQL export.
	 *
	 * Binary-like columns are exported as hex literals so the SQL file remains
	 * text-safe even when the source table stores arbitrary bytes.
	 *
	 * @param mixed  $value       Column value.
	 * @param string $column_type MySQL column type from DESCRIBE.
	 * @return string SQL-ready literal.
	 */
	private function format_export_value( $value, $column_type ) {
		global $wpdb;

		if ( null === $value ) {
			return 'NULL';
		}

		if ( $this->is_binary_export_column_type( $column_type ) ) {
			$hex_value = bin2hex( (string) $value );

			// MySQL accepts X'' for empty binary strings, while non-empty values use 0x...
			return ( '' === $hex_value ) ? "X''" : '0x' . strtoupper( $hex_value );
		}

		// Escape the value for MySQL, then remove WordPress placeholder escape
		// so % characters are preserved in the SQL file for cross-site compatibility.
		// WordPress _real_escape() converts % to a site-specific hash placeholder,
		// which won't be recognized when restored on a different site.
		$escaped = $wpdb->_real_escape( $value );

		return "'" . $wpdb->remove_placeholder_escape( $escaped ) . "'";
	}

	/**
	 * Check if a column type should be exported as a hex literal.
	 *
	 * @param string $column_type MySQL column type from DESCRIBE.
	 * @return bool True when the column stores binary-like bytes.
	 */
	private function is_binary_export_column_type( $column_type ) {
		$column_type  = strtolower( trim( (string) $column_type ) );
		$binary_types = array(
			'binary',
			'varbinary',
			'tinyblob',
			'mediumblob',
			'longblob',
			'blob',
			'bit',
		);

		foreach ( $binary_types as $binary_type ) {
			if ( 0 === strpos( $column_type, $binary_type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get exact row count for a table.
	 *
	 * @param string $table Full table name (including prefix).
	 * @return int Exact row count.
	 */
	private function get_table_row_count( $table ) {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Probe a table's schema to decide whether keyset pagination is safe.
	 *
	 * Tables with a single-column integer primary key can use an indexed
	 * seek cursor (`WHERE pk > :last_pk ORDER BY pk ASC LIMIT N`) which
	 * avoids the deep OFFSET slowdown common on huge wp_postmeta tables.
	 *
	 * @since 8.7.0
	 *
	 * @param string $table_name Full table name.
	 * @return array{
	 *     mode:string,
	 *     pk_column:string
	 * }
	 */
	public function probe_chunking_strategy( $table_name ) {
		global $wpdb;

		if ( '' === $table_name || preg_match( '/[^a-zA-Z0-9_]/', $table_name ) ) {
			return array(
				'mode'      => 'offset',
				'pk_column' => '',
			);
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT k.COLUMN_NAME, c.DATA_TYPE
				 FROM information_schema.KEY_COLUMN_USAGE k
				 JOIN information_schema.COLUMNS c
				   ON c.TABLE_SCHEMA = k.TABLE_SCHEMA
				  AND c.TABLE_NAME   = k.TABLE_NAME
				  AND c.COLUMN_NAME  = k.COLUMN_NAME
				 WHERE k.TABLE_SCHEMA = %s
				   AND k.TABLE_NAME   = %s
				   AND k.CONSTRAINT_NAME = 'PRIMARY'
				 ORDER BY k.ORDINAL_POSITION
				 LIMIT 2",
				DB_NAME,
				$table_name
			),
			ARRAY_A
		);

		if ( empty( $rows ) || count( $rows ) > 1 ) {
			return array(
				'mode'      => 'offset',
				'pk_column' => '',
			);
		}

		$pk_row    = $rows[0];
		$pk_column = isset( $pk_row['COLUMN_NAME'] ) ? (string) $pk_row['COLUMN_NAME'] : '';
		$data_type = isset( $pk_row['DATA_TYPE'] ) ? strtolower( (string) $pk_row['DATA_TYPE'] ) : '';

		if ( '' === $pk_column || ! in_array( $data_type, array( 'tinyint', 'smallint', 'mediumint', 'int', 'bigint' ), true ) ) {
			return array(
				'mode'      => 'offset',
				'pk_column' => '',
			);
		}

		return array(
			'mode'      => 'keyset',
			'pk_column' => $pk_column,
		);
	}

	/**
	 * Normalize a resumable database export cursor.
	 *
	 * @since 8.7.0
	 *
	 * @param array $resume_state Raw resume state.
	 * @return array
	 */
	private function normalize_database_export_resume_state( $resume_state ) {
		$resume_state = is_array( $resume_state ) ? $resume_state : array();

		return array(
			'table_index'    => isset( $resume_state['table_index'] ) ? max( 1, (int) $resume_state['table_index'] ) : 0,
			'table_name'     => isset( $resume_state['table_name'] ) ? (string) $resume_state['table_name'] : '',
			'rows_exported'  => isset( $resume_state['rows_exported'] ) ? max( 0, (int) $resume_state['rows_exported'] ) : 0,
			'offset'         => isset( $resume_state['offset'] ) ? max( 0, (int) $resume_state['offset'] ) : 0,
			'pk_column'      => isset( $resume_state['pk_column'] ) ? (string) $resume_state['pk_column'] : '',
			'last_pk'        => ( isset( $resume_state['last_pk'] ) && null !== $resume_state['last_pk'] && '' !== $resume_state['last_pk'] ) ? (int) $resume_state['last_pk'] : null,
			'table_started'  => ! empty( $resume_state['table_started'] ),
		);
	}

	/**
	 * Determine whether a database.sql file can be resumed safely.
	 *
	 * @since 8.7.0
	 *
	 * @param string $sql_file     SQL export path.
	 * @param array  $resume_state Normalized resume state.
	 * @return bool
	 */
	private function can_resume_database_export( $sql_file, $resume_state ) {
		return (
			! empty( $resume_state['table_index'] )
			&& '' !== (string) $sql_file
			&& file_exists( $sql_file ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		);
	}

	/**
	 * Build the standard SQL export header.
	 *
	 * @since 8.7.0
	 *
	 * @return string
	 */
	private function build_database_export_header() {
		global $wpdb;

		$header = "-- ASE Site Backup Database Export\n";
		$header .= "-- Generated: " . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header .= "-- WordPress Version: " . get_bloginfo( 'version' ) . "\n";
		$header .= "-- Database: " . DB_NAME . "\n";
		$header .= "-- Table Prefix: " . $wpdb->prefix . "\n";
		$header .= "-- --------------------------------------------------------\n\n";
		$header .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
		$header .= "SET AUTOCOMMIT = 0;\n";
		$header .= "START TRANSACTION;\n";
		$header .= "SET time_zone = \"+00:00\";\n\n";
		$header .= "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n";
		$header .= "/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n";
		$header .= "/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n";
		$header .= "/*!40101 SET NAMES " . $wpdb->charset . " */;\n\n";

		return $header;
	}

	/**
	 * Flush the SQL export handle so filesize-based progress stays current.
	 *
	 * @since 8.7.0
	 *
	 * @param resource $handle SQL file handle.
	 * @return void
	 */
	private function flush_database_export_handle( $handle ) {
		if ( is_resource( $handle ) ) {
			fflush( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush
		}
	}

	/**
	 * Get the fetch batch size for manual database export.
	 *
	 * @since 8.7.0
	 *
	 * @return int
	 */
	private function get_database_export_fetch_batch_size() {
		$size = (int) min( $this->batch_size, self::DEFAULT_EXPORT_FETCH_BATCH_SIZE );
		return max( 25, $size );
	}

	/**
	 * Get the soft INSERT byte cap for manual database export.
	 *
	 * @since 8.7.0
	 *
	 * @return int
	 */
	private function get_database_export_insert_bytes_limit() {
		return max( 65536, (int) self::DEFAULT_EXPORT_INSERT_BYTES_LIMIT );
	}

	/**
	 * Write one INSERT statement to the SQL export file.
	 *
	 * @since 8.7.0
	 *
	 * @param resource $handle      SQL file handle.
	 * @param string   $table       Table name.
	 * @param string   $column_list Backtick-escaped column list.
	 * @param array    $values      Row SQL fragments.
	 * @return void
	 */
	private function write_database_export_insert_statement( $handle, $table, $column_list, $values ) {
		if ( empty( $values ) ) {
			return;
		}

		fwrite( $handle, "INSERT INTO `{$table}` ({$column_list}) VALUES\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $handle, implode( ",\n", (array) $values ) . ";\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->flush_database_export_handle( $handle );
	}

	/**
	 * Check if a callable accepts at least N positional arguments (or is variadic).
	 *
	 * @param callable $callable      Callback to inspect.
	 * @param int      $required_args Required number of arguments.
	 * @return bool True if callable can accept at least $required_args arguments, otherwise false.
	 */
	private function callable_accepts_arg_count( $callable, $required_args ) {
		try {
			if ( is_array( $callable ) && isset( $callable[0], $callable[1] ) ) {
				$reflection = new ReflectionMethod( $callable[0], (string) $callable[1] );
			} elseif ( is_string( $callable ) && false !== strpos( $callable, '::' ) ) {
				$reflection = new ReflectionMethod( $callable );
			} else {
				$reflection = new ReflectionFunction( $callable );
			}
		} catch ( Exception $e ) {
			return false;
		}

		if ( $reflection->isVariadic() ) {
			return true;
		}

		return $reflection->getNumberOfParameters() >= (int) $required_args;
	}

	/**
	 * Import database from SQL file
	 *
	 * For regular restore operations, this method handles table prefix replacement
	 * and basic URL replacement in the SQL file. For migrations requiring proper
	 * serialized data handling, use import_database_for_migration() instead.
	 *
	 * Tables are imported one-by-one with a 250ms delay between each for better
	 * UX visibility during the restore/import process. After import, row counts
	 * are verified against the manifest and failed tables are retried with
	 * single-row INSERT mode.
	 *
	 * @param string        $sql_file          Path to SQL file.
	 * @param array         $manifest          Backup manifest.
	 * @param callable|null $progress_callback Optional. Progress callback function.
	 *                                         Receives: (int $current_table, int $total_tables, int $rows_imported, string $phase).
	 *                                         Phase values: 'importing' (during table import), 'done' (import complete),
	 *                                         'verifying' (during verification/retry).
	 * @return array|WP_Error Array with import stats on success, WP_Error on failure.
	 */
	public function import_database( $sql_file, $manifest = array(), $progress_callback = null ) {
		global $wpdb;

		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error( 'file_not_found', __( 'SQL file not found.', 'admin-site-enhancements' ) );
		}

		// Read SQL file
		$sql = file_get_contents( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $sql ) {
			return new WP_Error( 'file_read_failed', __( 'Failed to read SQL file.', 'admin-site-enhancements' ) );
		}

		$source_db_prefix = isset( $manifest['db_prefix'] ) ? (string) $manifest['db_prefix'] : '';
		$collision_names  = array();
		if ( '' !== $source_db_prefix && $source_db_prefix !== $wpdb->prefix ) {
			$original_statements = $this->split_sql_statements( $sql );
			$filtered            = self::filter_sql_statements_for_prefix_collisions( $original_statements, $source_db_prefix, $wpdb->prefix );
			$collision_names     = self::build_prefix_collision_table_names(
				array_filter(
					array_map( array( 'ASENHA_Site_Backup_DB_Handler', 'extract_sql_statement_table_name' ), $original_statements )
				),
				$source_db_prefix,
				$wpdb->prefix
			);
			if ( ! empty( $filtered['skipped'] ) ) {
				$this->log_prefix_table_skip(
					'restore',
					sprintf(
						/* translators: 1: table count, 2: comma-separated table names */
						__( 'Skipped %1$d leftover table(s) that would overwrite remapped data: %2$s', 'admin-site-enhancements' ),
						count( $filtered['skipped'] ),
						implode( ', ', $filtered['skipped'] )
					),
					array(
						'tables' => $filtered['skipped'],
					)
				);
				$sql = implode( ";\n", $filtered['statements'] );
				if ( '' !== $sql ) {
					$sql .= ';';
				}
			}
		}

		// Replace table prefix if different (identifier + allowlisted keys only).
		if ( '' !== $source_db_prefix && $source_db_prefix !== $wpdb->prefix ) {
			$sql = self::remap_sql_table_prefix( $sql, $source_db_prefix, $wpdb->prefix );
		}

		// Replace site URL if different
		if ( ! empty( $manifest['site_url'] ) && $manifest['site_url'] !== get_site_url() ) {
			$old_url = $manifest['site_url'];
			$new_url = get_site_url();
			$sql = str_replace( $old_url, $new_url, $sql );
		}

		// Replace home URL if different
		if ( ! empty( $manifest['home_url'] ) && $manifest['home_url'] !== get_home_url() ) {
			$old_url = $manifest['home_url'];
			$new_url = get_home_url();
			$sql = str_replace( $old_url, $new_url, $sql );
		}

		// Convert utf8 to utf8mb4 in CREATE TABLE statements for 4-byte UTF-8 support
		$sql = $this->convert_charset_to_utf8mb4( $sql );

		// Split SQL into individual statements
		$statements = $this->split_sql_statements( $sql );

		// Group statements by table for sequential processing
		$table_groups = $this->group_statements_by_table( $statements );
		// Track DB objects (tables/views) referenced by the SQL file (full names, including prefix).
		// We'll use this list to remove any leftover prefixed objects that are NOT in the backup.
		$sql_objects  = array();
		foreach ( $table_groups as $table_data ) {
			if ( ! empty( $table_data['table_name'] ) && is_string( $table_data['table_name'] ) ) {
				$sql_objects[ $table_data['table_name'] ] = true;
			}
		}
		// Count BASE TABLE groups only (exclude views from the table counter).
		$total_tables = 0;
		foreach ( $table_groups as $table_data ) {
			if ( empty( $table_data['statements'] ) || ! is_array( $table_data['statements'] ) ) {
				continue;
			}
			foreach ( $table_data['statements'] as $statement ) {
				$statement = trim( (string) $statement );
				if ( '' === $statement ) {
					continue;
				}
				if ( preg_match( '/^CREATE\\s+TABLE/i', $statement ) ) {
					$total_tables++;
					break;
				}
			}
		}
		$total_rows   = 0;

		// Get expected row counts from manifest for progress display
		$expected_counts = isset( $manifest['db_table_rows'] ) ? $manifest['db_table_rows'] : array();
		$expected_counts = self::filter_manifest_row_counts_for_prefix_collisions( $expected_counts, $collision_names );

		// Track BASE TABLE progress separately (views are executed but excluded from the table counter).
		$tables_completed = 0;

		// Process each table one by one
		foreach ( $table_groups as $table_index => $table_data ) {
			$table_name    = isset( $table_data['table_name'] ) ? $table_data['table_name'] : '';
			$is_base_table = false;
			if ( ! empty( $table_data['statements'] ) && is_array( $table_data['statements'] ) ) {
				foreach ( $table_data['statements'] as $statement ) {
					$statement = trim( (string) $statement );
					if ( '' === $statement ) {
						continue;
					}
					if ( preg_match( '/^CREATE\\s+TABLE/i', $statement ) ) {
						$is_base_table = true;
						break;
					}
				}
			}

			// Only advance the counter for BASE TABLE groups.
			$current_table = $tables_completed + ( $is_base_table ? 1 : 0 );

			// Convert to the manifest key for expected_counts lookup (prefixed tables are stored without the prefix).
			$table_key     = $this->maybe_strip_table_prefix( $table_name, $wpdb->prefix );
			$expected_rows = isset( $expected_counts[ $table_key ] ) ? (int) $expected_counts[ $table_key ] : 0;

			// Execute all statements for this table (DROP, CREATE, INSERTs)
			foreach ( $table_data['statements'] as $statement_index => $statement ) {
				$statement = trim( (string) $statement );
				if ( '' === $statement ) {
					continue;
				}

				// Execute statement with chunking for large multi-row INSERT/REPLACE variants.
				// For huge multi-row INSERTs split into hundreds of chunks, emit periodic keepalive
				// progress updates so the UI doesn't appear stalled.
				$chunk_keepalive_callback = null;
				if ( is_callable( $progress_callback ) && preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO/i', $statement ) ) {
					$last_keepalive_at = microtime( true );
					$chunk_keepalive_callback = static function( $rows_affected_in_statement ) use ( &$total_rows, $progress_callback, $current_table, $total_tables, $table_name, $expected_rows, &$last_keepalive_at ) {
						$now = microtime( true );
						// Throttle to avoid excessive state writes (public JSON + state file).
						if ( ( $now - $last_keepalive_at ) < 0.5 ) { // 500ms
							return;
						}
						$last_keepalive_at = $now;
						call_user_func(
							$progress_callback,
							$current_table,
							$total_tables,
							(int) $total_rows + (int) $rows_affected_in_statement,
							'importing',
							$table_name,
							0,
							$expected_rows
						);
					};
				}
				$result = $this->execute_statement_with_chunking( $statement, $chunk_keepalive_callback );

				if ( false === $result ) {
					// Log error but continue.
					error_log( 'ASE Site Backup: SQL error - ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				} elseif ( is_int( $result ) && preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO/i', $statement ) ) {
					// Track rows inserted/replaced (supports INSERT, INSERT IGNORE, REPLACE).
					$total_rows += $result;
				}

				// Heartbeat: during long tables, periodically update progress so public JSON keeps changing.
				// This prevents UI freeze when a single table contains many statements or a huge INSERT.
				if ( is_callable( $progress_callback ) && 0 === ( $statement_index % 10 ) ) {
					call_user_func( $progress_callback, $current_table, $total_tables, $total_rows, 'importing', $table_name, 0, $expected_rows );
				}
			}

			// Call progress callback AFTER processing this table
			// This ensures progress accurately reflects completed work
			if ( is_callable( $progress_callback ) ) {
				call_user_func( $progress_callback, $current_table, $total_tables, $total_rows, 'importing', $table_name, 0, $expected_rows );
			}

			// Add 150ms delay between tables for smoother progress updates
			// Shorter delay allows faster polling to capture more progress updates
			// Skip delay after the last table
			if ( $current_table < $total_tables ) {
				usleep( 150000 ); // 150ms = 150,000 microseconds
			}

			// Mark BASE TABLE group as completed after executing its statements.
			if ( $is_base_table ) {
				$tables_completed = $current_table;
			}
		}

		// Final progress callback with 'done' phase - indicates all tables are imported
		// This allows the frontend to see the import completion before verification starts
		if ( is_callable( $progress_callback ) && $total_tables > 0 ) {
			call_user_func( $progress_callback, $total_tables, $total_tables, $total_rows, 'done' );
		}

		// Add delay after final import callback before verification
		// This ensures the state file is written and can be polled by the frontend
		usleep( 500000 ); // 500ms for frontend to capture the 'done' state

		// Verification and retry phase
		// Only verify if manifest contains per-table row counts
		$verification_result = array(
			'verified'         => false,
			'mismatched'       => array(),
			'retried'          => array(),
			'retry_successful' => array(),
		);

		$expected_counts = isset( $manifest['db_table_rows'] ) ? $manifest['db_table_rows'] : array();
		$expected_counts = self::filter_manifest_row_counts_for_prefix_collisions( $expected_counts, $collision_names );

		if ( ! empty( $expected_counts ) ) {
			$verification_result['verified'] = true;
			$max_retries                     = 3;
			$retry_count                     = 0;

			// Signal verification phase start
			if ( is_callable( $progress_callback ) ) {
				call_user_func( $progress_callback, 0, $total_tables, $total_rows, 'verifying' );
			}

			// Initial verification
			$mismatched = $this->verify_table_row_counts( $expected_counts );

			// Track verification progress
			$verified_count = $total_tables - count( $mismatched );

			// Update progress after initial verification
			if ( is_callable( $progress_callback ) ) {
				call_user_func( $progress_callback, $verified_count, $total_tables, $total_rows, 'verifying' );
			}

			// Retry loop for mismatched tables
			while ( ! empty( $mismatched ) && $retry_count < $max_retries ) {
				$retry_count++;
				$verification_result['retried'] = array_keys( $mismatched );

				foreach ( $mismatched as $table_name => $counts ) {
					// Log the retry attempt
					error_log( sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
						'ASE Site Backup: Retrying table %s (attempt %d) - expected %d rows, got %d',
						$table_name,
						$retry_count,
						$counts['expected'],
						$counts['actual']
					) );

					// Use single-row mode on retry attempts > 1
					$use_single_row = ( $retry_count > 1 );

					$reimport_result = $this->reimport_table( $sql_file, $table_name, $use_single_row, $manifest );

					if ( ! is_wp_error( $reimport_result ) && ! empty( $reimport_result['success'] ) ) {
						// Update total rows count
						$total_rows += $reimport_result['rows_imported'];
					}
				}

				// Re-verify after retry
				$mismatched = $this->verify_table_row_counts( $expected_counts );

				// Update verification progress
				$verified_count = $total_tables - count( $mismatched );
				if ( is_callable( $progress_callback ) ) {
					call_user_func( $progress_callback, $verified_count, $total_tables, $total_rows, 'verifying' );
				}

				// Track which tables are now successful
				foreach ( $verification_result['retried'] as $table_name ) {
					if ( ! isset( $mismatched[ $table_name ] ) ) {
						$verification_result['retry_successful'][] = $table_name;
					}
				}
			}

			// Store final mismatched tables
			$verification_result['mismatched'] = $mismatched;

			// Log final verification result
			if ( ! empty( $mismatched ) ) {
				error_log( 'ASE Site Backup: Some tables could not be fully restored: ' . implode( ', ', array_keys( $mismatched ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		// Remove prefixed DB objects that are not present in the SQL file.
		//
		// IMPORTANT: Do not drop missing tables/views when restoring from a partial database backup
		// (i.e. when some tables were intentionally excluded during backup creation).
		// Otherwise, excluded tables would be deleted from the destination site.
		//
		// Guardrail: if we couldn't detect any SQL objects, do not drop anything.
		$db_is_complete = true;
		if ( is_array( $manifest ) ) {
			if ( isset( $manifest['db_is_complete'] ) && false === (bool) $manifest['db_is_complete'] ) {
				$db_is_complete = false;
			}
			if ( ! empty( $manifest['db_excluded_tables'] ) && is_array( $manifest['db_excluded_tables'] ) ) {
				$db_is_complete = false;
			}
		}

		$cleanup_result = array(
			'skipped' => true,
			'reason'  => 'partial_database_backup',
		);
		if ( $db_is_complete ) {
			$cleanup_result = $this->drop_prefixed_db_objects_not_in_sql( $wpdb->prefix, array_keys( $sql_objects ) );
		}
		if ( is_wp_error( $cleanup_result ) ) {
			return $cleanup_result;
		}

		$prefix_key_remap = array(
			'options'  => 0,
			'usermeta' => 0,
		);
		if ( '' !== $source_db_prefix && $source_db_prefix !== $wpdb->prefix ) {
			$prefix_key_remap = $this->remap_prefix_scoped_option_and_meta_keys( $source_db_prefix, $wpdb->prefix );
		}

		return array(
			'success'                 => true,
			'tables_imported'         => $total_tables,
			'rows_imported'           => $total_rows,
			'verification'            => $verification_result,
			'cleanup'                 => $cleanup_result,
			'prefix_key_remap'        => $prefix_key_remap,
			'collation_remap_count'   => (int) $this->last_collation_remap_count,
			'collation_remap_target'  => (string) $this->last_collation_remap_target,
		);
	}

	/**
	 * Import database from SQL file using streaming (line-by-line)
	 *
	 * This method is optimized for large SQL files (500+ MB) that would cause
	 * memory exhaustion with the regular import_database() method. It reads
	 * the file line-by-line using fgets() instead of loading the entire file
	 * into memory.
	 *
	 * Features:
	 * - Constant memory usage (~10-100 KB vs 500+ MB)
	 * - Immediate progress updates as tables complete
	 * - All exception handlers from emergency restore script
	 * - PHP 8.1+ compatible with mysqli exception mode disabled
	 * - Direct mysqli connection for better control
	 * - Resumable via byte offset for chunked imports
	 * - Time-boxed execution to avoid gateway timeouts
	 *
	 * @since 8.7.0
	 * Added $options parameter for resumable/time-boxed imports.
	 *
	 * @param string        $sql_file          Path to SQL file.
	 * @param array         $manifest          Backup manifest.
	 * @param callable|null $progress_callback Optional. Progress callback function.
	 *                                         Receives: (int $current_table, int $total_tables, int $rows_imported, string $phase).
	 * @param array         $options           Optional. Import options for resumable/time-boxed execution:
	 *                                         - 'byte_offset' (int) File position to resume from (default 0).
	 *                                         - 'time_limit' (int) Max seconds before yielding (default 0 = no limit).
	 *                                         - 'tables_completed' (int) Tables already completed in previous chunks.
	 *                                         - 'rows_imported' (int) Rows already imported in previous chunks.
	 *                                         - 'sql_objects' (array) SQL objects tracked from previous chunks.
	 * @return array|WP_Error Array with import stats on success, WP_Error on failure.
	 *                        When 'chunked' is true in result, more chunks remain to process.
	 */
	public function import_database_streaming( $sql_file, $manifest = array(), $progress_callback = null, $options = array() ) {
		global $wpdb;

		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error( 'file_not_found', __( 'SQL file not found.', 'admin-site-enhancements' ) );
		}

		$helper     = new ASENHA_Site_Backup_Helper();
		$use_mysqli = $helper->is_mysql_database();
		$mysqli     = null;

		if ( $use_mysqli ) {
			// PHP 8.1+ compatibility - disable mysqli exception mode
			// This ensures consistent error handling across PHP versions
			mysqli_report( MYSQLI_REPORT_OFF );

			$connection = $helper->parse_mysql_connection_args( defined( 'DB_HOST' ) ? DB_HOST : 'localhost' );
			$mysqli     = $helper->connect_mysqli(
				$connection['host'],
				defined( 'DB_USER' ) ? DB_USER : '',
				defined( 'DB_PASSWORD' ) ? DB_PASSWORD : '',
				defined( 'DB_NAME' ) ? DB_NAME : '',
				$connection['port'],
				$connection['socket']
			);

			if ( $mysqli->connect_error ) {
				return new WP_Error( 'db_connect_failed', $mysqli->connect_error );
			}

			// UTF-8 support for emojis and special characters
			$mysqli->set_charset( 'utf8mb4' );

			// Prevent FK constraint errors during restore
			$mysqli->query( 'SET FOREIGN_KEY_CHECKS = 0' );
			// Preserve auto-increment columns with value 0
			$mysqli->query( 'SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO"' );
		}

		// Open file for streaming
		$handle = fopen( $sql_file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			$this->streaming_close_connection( $mysqli );
			return new WP_Error( 'file_open_failed', __( 'Failed to open SQL file.', 'admin-site-enhancements' ) );
		}

		// Parse options for resumable/time-boxed imports
		$byte_offset      = isset( $options['byte_offset'] ) ? (int) $options['byte_offset'] : 0;
		$time_limit       = isset( $options['time_limit'] ) ? (int) $options['time_limit'] : 0;
		$tables_completed = isset( $options['tables_completed'] ) ? (int) $options['tables_completed'] : 0;
		$rows_imported    = isset( $options['rows_imported'] ) ? (int) $options['rows_imported'] : 0;
		$prev_sql_objects = isset( $options['sql_objects'] ) && is_array( $options['sql_objects'] ) ? $options['sql_objects'] : array();
		$collation_remap_count  = isset( $options['collation_remap_count'] ) ? (int) $options['collation_remap_count'] : 0;
		$collation_remap_target = isset( $options['collation_remap_target'] ) && is_string( $options['collation_remap_target'] )
			? $options['collation_remap_target']
			: self::get_target_collate();
		$target_collate = $collation_remap_target;

		// Seek to resume position if this is a continuation chunk
		if ( $byte_offset > 0 ) {
			fseek( $handle, $byte_offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
		}

		// Track start time for time-boxed execution
		$start_time     = microtime( true );
		$time_limit_hit = false;

		// Track current and previous byte positions for checkpointing.
		// $prev_statement_end_pos is used when a timeout occurs mid-statement (during chunked INSERT),
		// allowing the checkpoint to point BEFORE the statement so it can be retried on resume.
		$prev_statement_end_pos = $byte_offset;
		$last_statement_end_pos = $byte_offset;

		// Replacement configuration
		$old_prefix            = isset( $manifest['db_prefix'] ) ? (string) $manifest['db_prefix'] : '';
		$need_prefix_replace   = ( '' !== $old_prefix && $old_prefix !== $wpdb->prefix );
		$old_site_url          = isset( $manifest['site_url'] ) ? $manifest['site_url'] : '';
		$old_home_url          = isset( $manifest['home_url'] ) ? $manifest['home_url'] : '';
		$new_site_url          = get_site_url();
		$new_home_url          = get_home_url();
		$need_site_url_replace = ! empty( $old_site_url ) && $old_site_url !== $new_site_url;
		$need_home_url_replace = ! empty( $old_home_url ) && $old_home_url !== $new_home_url;

		$collision_names          = array();
		$skipped_collision_tables = array();
		if ( $need_prefix_replace ) {
			$dumped_names    = self::collect_dumped_table_names_from_sql_file( $sql_file );
			$collision_names = self::build_prefix_collision_table_names( $dumped_names, $old_prefix, $wpdb->prefix );
		}

		// Progress tracking - use manifest for total tables, account for previous chunks
		$total_tables  = isset( $manifest['db_table_count'] ) ? (int) $manifest['db_table_count'] : 0;
		$current_table = $tables_completed;
		$total_rows    = $rows_imported;

		// Track current table info for checkpoint (so UI can display progress during timeout).
		$current_table_name    = '';
		$current_expected_rows = 0;

		// Get expected row counts from manifest for progress display
		$expected_counts = isset( $manifest['db_table_rows'] ) ? $manifest['db_table_rows'] : array();
		$expected_counts = self::filter_manifest_row_counts_for_prefix_collisions( $expected_counts, $collision_names );

		// Track DB objects (tables/views) referenced by the SQL file (full names, including prefix).
		// Merge with objects from previous chunks if resuming.
		$sql_objects = $prev_sql_objects;

		// SQL parsing state
		$current_statement = '';
		$in_string         = false;
		$string_char       = '';

		// Read file line by line
		while ( ( $line = fgets( $handle ) ) !== false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			// Per-line URL replacements (memory efficient). Prefix remap happens at statement
			// level so leftover tables can be skipped using original names.
			if ( $need_site_url_replace ) {
				$line = str_replace( $old_site_url, $new_site_url, $line );
			}
			if ( $need_home_url_replace ) {
				$line = str_replace( $old_home_url, $new_home_url, $line );
			}

			$trimmed_line = trim( $line );

			// Skip empty lines
			if ( empty( $trimmed_line ) ) {
				continue;
			}

			// Skip comment lines (-- style) when not in a statement
			if ( empty( $current_statement ) && ! $in_string ) {
				if ( 0 === strpos( $trimmed_line, '--' ) ) {
					continue;
				}
				// Skip single-line block comments
				if ( 0 === strpos( $trimmed_line, '/*' ) && false !== strpos( $trimmed_line, '*/' ) ) {
					continue;
				}
			}

			// Process line character by character
			$len = strlen( $line );
			for ( $i = 0; $i < $len; $i++ ) {
				$char = $line[ $i ];

				// Handle string literals with proper escape detection
				if ( ( "'" === $char || '"' === $char ) && ! $this->is_escaped( $line, $i ) ) {
					if ( ! $in_string ) {
						$in_string   = true;
						$string_char = $char;
					} elseif ( $char === $string_char ) {
						$in_string = false;
					}
				}

				// Check for inline comment start (-- outside of string)
				if ( ! $in_string && '-' === $char && $i + 1 < $len && '-' === $line[ $i + 1 ] ) {
					// Skip rest of line (it's a comment)
					break;
				}

				// Check for statement delimiter
				if ( ';' === $char && ! $in_string ) {
					// Save previous position before updating (used for retry checkpoint on mid-statement timeout).
					$prev_statement_end_pos = $last_statement_end_pos;
					// Update byte position to after this statement (for resume checkpointing)
					$last_statement_end_pos = ftell( $handle );

					$statement = trim( $current_statement );
					$current_statement = '';

					if ( empty( $statement ) ) {
						continue;
					}

					// Skip certain statements
					if ( preg_match( '/^(SET|START|COMMIT|\/\*!)/i', $statement ) ) {
						continue;
					}

					$original_table_name = self::extract_sql_statement_table_name( $statement );
					if ( '' !== $original_table_name && self::should_skip_prefix_collision_table( $original_table_name, $old_prefix, $wpdb->prefix, $collision_names ) ) {
						if ( empty( $skipped_collision_tables[ $original_table_name ] ) ) {
							$skipped_collision_tables[ $original_table_name ] = true;
							$this->log_prefix_table_skip(
								'restore',
								sprintf(
									/* translators: %s: table name */
									__( 'Skipped leftover table that would overwrite remapped data: %s', 'admin-site-enhancements' ),
									$original_table_name
								),
								array(
									'table' => $original_table_name,
								)
							);
						}
						continue;
					}

					if ( $need_prefix_replace ) {
						$statement = self::remap_sql_table_prefix( $statement, $old_prefix, $wpdb->prefix );
					}

					// Convert utf8 charset to utf8mb4 in CREATE TABLE statements
					if ( preg_match( '/^CREATE\s+TABLE/i', $statement ) ) {
						$statement = preg_replace(
							'/CHARSET\s*=\s*utf8([^m]|$)/i',
							'CHARSET=utf8mb4$1',
							$statement
						);
						$statement = preg_replace(
							'/CHARACTER SET utf8([^m]|$)/i',
							'CHARACTER SET utf8mb4$1',
							$statement
						);
						$statement = preg_replace(
							'/COLLATE(\s*=?\s*)utf8_(\w+)/i',
							'COLLATE$1utf8mb4_$2',
							$statement
						);
						$normalized = self::normalize_mysql8_collations( $statement, $target_collate );
						$statement  = $normalized['sql'];
						if ( $normalized['remap_count'] > 0 ) {
							$collation_remap_count += (int) $normalized['remap_count'];
							$collation_remap_target = (string) $normalized['target'];
						}
					}

					// Track SQL objects for cleanup (tables/views that should exist after restore).
					if ( preg_match( '/^DROP\s+VIEW\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $drop_view_matches ) ) {
						$sql_objects[ $drop_view_matches[1] ] = true;
					}
					if ( preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $drop_table_matches ) ) {
						$sql_objects[ $drop_table_matches[1] ] = true;
					}
					if ( preg_match( '/^CREATE\s+TABLE\s+`?([^`\s(]+)`?/i', $statement, $create_table_matches ) ) {
						$sql_objects[ $create_table_matches[1] ] = true;
					}

					// Track table progress via DROP TABLE statements
					if ( preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $drop_matches ) ) {
						$current_table++;
						$table_name    = $drop_matches[1];
						// Convert to the manifest key for expected_counts lookup (prefixed tables are stored without the prefix).
						$table_key     = $this->maybe_strip_table_prefix( $table_name, $wpdb->prefix );
						$expected_rows = isset( $expected_counts[ $table_key ] ) ? (int) $expected_counts[ $table_key ] : 0;

						// Track for checkpoint so UI can display progress during timeout.
						$current_table_name    = $table_name;
						$current_expected_rows = $expected_rows;

						// Call progress callback with table name and expected rows
						if ( is_callable( $progress_callback ) ) {
							call_user_func( $progress_callback, $current_table, $total_tables, $total_rows, 'importing', $table_name, 0, $expected_rows );
						}
					}

					// Pre-drop before CREATE VIEW (proactive prevention)
					if ( preg_match( '/^CREATE\s+(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*`?[^`]+`?@`?[^`]+`?\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?(?:OR\s+REPLACE\s+)?VIEW\s+`?([^\s`(]+)`?/i', $statement, $view_matches ) ) {
						$view_name = $view_matches[1];
						// Track view name for cleanup list.
						$sql_objects[ $view_name ] = true;
						$this->streaming_exec_raw( $mysqli, "DROP VIEW IF EXISTS `{$view_name}`" );
						$this->streaming_exec_raw( $mysqli, "DROP TABLE IF EXISTS `{$view_name}`" );
					}

					// Execute statement with exception handling.
					// Pass time context so chunked INSERT can yield before gateway timeout.
					// For huge multi-row INSERTs split into hundreds of chunks, emit periodic keepalive
					// progress updates so the UI doesn't appear stalled on a single table.
					$chunk_keepalive_callback = null;
					if ( is_callable( $progress_callback ) ) {
						$last_keepalive_at = microtime( true );
						$chunk_keepalive_callback = static function( $rows_affected_in_statement ) use ( &$total_rows, $progress_callback, $current_table, $total_tables, &$current_table_name, &$current_expected_rows, &$last_keepalive_at ) {
							$now = microtime( true );
							// Throttle to avoid excessive state writes (public JSON + state file).
							if ( ( $now - $last_keepalive_at ) < 0.5 ) { // 500ms
								return;
							}
							$last_keepalive_at = $now;
							call_user_func(
								$progress_callback,
								$current_table,
								$total_tables,
								(int) $total_rows + (int) $rows_affected_in_statement,
								'importing',
								$current_table_name,
								0,
								(int) $current_expected_rows
							);
						};
					}
					$exec_result = $this->execute_streaming_statement( $mysqli, $statement, $wpdb->prefix, $time_limit, $start_time, $chunk_keepalive_callback );

					// Handle timeout from chunked INSERT (mid-statement timeout).
					// This occurs when a large INSERT (e.g., 194K rows = 972 chunks) times out between chunks.
					// We checkpoint BEFORE the statement so it can be fully retried on resume.
					if ( is_array( $exec_result ) && ! empty( $exec_result['timeout'] ) ) {
						$total_rows += isset( $exec_result['rows'] ) ? (int) $exec_result['rows'] : 0;

						// Close resources.
						fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						$this->streaming_close_connection( $mysqli );

						// Return checkpoint pointing BEFORE this statement (for retry).
						// On resume, the entire statement re-executes, but duplicate handling
						// (INSERT → REPLACE INTO on duplicate key) ensures no data loss.
						return array(
							'success'               => true,
							'chunked'               => true,
							'byte_offset'           => $prev_statement_end_pos, // Retry from BEFORE this statement
							'tables_completed'      => max( $tables_completed, $current_table - 1 ), // Never regress below previous checkpoint
							'rows_imported'         => $total_rows,
							'current_table_name'    => $current_table_name,
							'current_expected_rows' => $current_expected_rows,
							'chunk_index'           => isset( $exec_result['chunk_index'] ) ? (int) $exec_result['chunk_index'] : 0,
							'chunk_count'           => isset( $exec_result['chunk_count'] ) ? (int) $exec_result['chunk_count'] : 0,
							'sql_objects'           => $sql_objects,
							'verification'          => array(
								'verified'   => false,
								'mismatched' => array(),
							),
						);
					}

					if ( is_wp_error( $exec_result ) ) {
						// Log error but continue with other statements
						error_log( 'ASE Site Backup: ' . $exec_result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					} elseif ( is_int( $exec_result ) && $exec_result > 0 ) {
						// Track rows for INSERT/REPLACE statements
						$total_rows += $exec_result;
					}

					// Check time limit for chunked imports (check after each statement)
					if ( $time_limit > 0 && ( microtime( true ) - $start_time ) >= $time_limit ) {
						$time_limit_hit = true;
						break 2; // Break out of both the character loop and the line loop
					}

				} else {
					$current_statement .= $char;
				}
			}
		}

		// If time limit was hit, return checkpoint data for continuation
		if ( $time_limit_hit ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->streaming_close_connection( $mysqli );

			// Return checkpoint data for continuation
			return array(
				'success'               => true,
				'chunked'               => true, // Indicates more chunks remain
				'byte_offset'           => $last_statement_end_pos,
				'tables_completed'      => $current_table,
				'rows_imported'         => $total_rows,
				'current_table_name'    => $current_table_name,
				'current_expected_rows' => $current_expected_rows,
				'sql_objects'           => $sql_objects,
				'collation_remap_count'  => (int) $collation_remap_count,
				'collation_remap_target' => (string) $collation_remap_target,
				'verification'          => array(
					'verified'   => false,
					'mismatched' => array(),
				),
			);
		}

		// Execute any remaining statement (only if not interrupted by time limit)
		$statement = trim( $current_statement );
		if ( ! empty( $statement ) && ! preg_match( '/^(SET|START|COMMIT|\/\*!)/i', $statement ) ) {
			$original_table_name = self::extract_sql_statement_table_name( $statement );
			$skip_remaining      = ( '' !== $original_table_name && self::should_skip_prefix_collision_table( $original_table_name, $old_prefix, $wpdb->prefix, $collision_names ) );
			if ( $skip_remaining ) {
				if ( empty( $skipped_collision_tables[ $original_table_name ] ) ) {
					$skipped_collision_tables[ $original_table_name ] = true;
					$this->log_prefix_table_skip(
						'restore',
						sprintf(
							/* translators: %s: table name */
							__( 'Skipped leftover table that would overwrite remapped data: %s', 'admin-site-enhancements' ),
							$original_table_name
						),
						array(
							'table' => $original_table_name,
						)
					);
				}
			} else {
				if ( $need_prefix_replace ) {
					$statement = self::remap_sql_table_prefix( $statement, $old_prefix, $wpdb->prefix );
				}
				// Convert utf8 charset to utf8mb4 in CREATE TABLE statements
			if ( preg_match( '/^CREATE\s+TABLE/i', $statement ) ) {
				$statement = preg_replace( '/CHARSET\s*=\s*utf8([^m]|$)/i', 'CHARSET=utf8mb4$1', $statement );
				$statement = preg_replace( '/CHARACTER SET utf8([^m]|$)/i', 'CHARACTER SET utf8mb4$1', $statement );
				$statement = preg_replace( '/COLLATE(\s*=?\s*)utf8_(\w+)/i', 'COLLATE$1utf8mb4_$2', $statement );
				$normalized = self::normalize_mysql8_collations( $statement, $target_collate );
				$statement  = $normalized['sql'];
				if ( $normalized['remap_count'] > 0 ) {
					$collation_remap_count += (int) $normalized['remap_count'];
					$collation_remap_target = (string) $normalized['target'];
				}
			}

			// Track SQL objects for cleanup (tables/views that should exist after restore).
			if ( preg_match( '/^DROP\s+VIEW\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $drop_view_matches ) ) {
				$sql_objects[ $drop_view_matches[1] ] = true;
			}
			if ( preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $drop_table_matches ) ) {
				$sql_objects[ $drop_table_matches[1] ] = true;
			}
			if ( preg_match( '/^CREATE\s+TABLE\s+`?([^`\s(]+)`?/i', $statement, $create_table_matches ) ) {
				$sql_objects[ $create_table_matches[1] ] = true;
			}

			// Pre-drop before CREATE VIEW
			if ( preg_match( '/^CREATE\s+(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*`?[^`]+`?@`?[^`]+`?\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?(?:OR\s+REPLACE\s+)?VIEW\s+`?([^\s`(]+)`?/i', $statement, $view_matches ) ) {
				$view_name = $view_matches[1];
				// Track view name for cleanup list.
				$sql_objects[ $view_name ] = true;
				$this->streaming_exec_raw( $mysqli, "DROP VIEW IF EXISTS `{$view_name}`" );
				$this->streaming_exec_raw( $mysqli, "DROP TABLE IF EXISTS `{$view_name}`" );
			}

			$exec_result = $this->execute_streaming_statement( $mysqli, $statement, $wpdb->prefix );
			if ( is_int( $exec_result ) && $exec_result > 0 ) {
				$total_rows += $exec_result;
			}
			} // end skip-remaining else
		}

		// Remove prefixed DB objects that are not present in the SQL file.
		//
		// IMPORTANT: Do not drop missing tables/views when restoring from a partial database backup
		// (i.e. when some tables were intentionally excluded during backup creation).
		// Otherwise, excluded tables would be deleted from the destination site.
		//
		// Do this BEFORE re-enabling foreign key checks, so drops won't fail due to constraints.
		$db_is_complete = true;
		if ( is_array( $manifest ) ) {
			if ( isset( $manifest['db_is_complete'] ) && false === (bool) $manifest['db_is_complete'] ) {
				$db_is_complete = false;
			}
			if ( ! empty( $manifest['db_excluded_tables'] ) && is_array( $manifest['db_excluded_tables'] ) ) {
				$db_is_complete = false;
			}
		}

		$cleanup_result = array(
			'skipped' => true,
			'reason'  => 'partial_database_backup',
		);
		if ( $db_is_complete ) {
			$cleanup_result = $this->drop_prefixed_db_objects_not_in_sql( $wpdb->prefix, array_keys( $sql_objects ), $mysqli );
		}
		if ( is_wp_error( $cleanup_result ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->streaming_close_connection( $mysqli );
			return $cleanup_result;
		}

		// Re-enable foreign key checks (MySQL only; SQLite ignores these session commands).
		if ( $mysqli instanceof mysqli ) {
			$mysqli->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->streaming_close_connection( $mysqli );

		$prefix_key_remap = array(
			'options'  => 0,
			'usermeta' => 0,
		);
		if ( $need_prefix_replace ) {
			$prefix_key_remap = $this->remap_prefix_scoped_option_and_meta_keys( $old_prefix, $wpdb->prefix );
		}

		// Final progress callback with 'done' phase
		if ( is_callable( $progress_callback ) && $total_tables > 0 ) {
			call_user_func( $progress_callback, $current_table, $total_tables, $total_rows, 'done' );
		}

		// Add delay for frontend to capture the 'done' state
		usleep( 500000 ); // 500ms

		return array(
			'success'                => true,
			'chunked'                => false, // Import complete
			'tables_imported'        => $current_table,
			'rows_imported'          => $total_rows,
			'collation_remap_count'  => (int) $collation_remap_count,
			'collation_remap_target' => (string) $collation_remap_target,
			'prefix_key_remap'       => $prefix_key_remap,
			'verification'           => array(
				'verified'   => false,
				'mismatched' => array(),
			),
			'cleanup'                => $cleanup_result,
		);
	}

	/**
	 * Drop prefixed database objects (tables/views) that are not present in the SQL file.
	 *
	 * This is used during restore to ensure no leftover tables remain after import.
	 * Safety: only affects objects whose names start with $prefix.
	 *
	 * Guardrail: if $keep_objects is empty (unable to detect objects from SQL), no drops occur.
	 *
	 * @since 8.7.0
	 *
	 * @param string     $prefix       Table prefix to scope to (e.g. 'wp_').
	 * @param string[]   $keep_objects Full object names (including prefix) that must be kept.
	 * @param mysqli|nil $mysqli       Optional. If provided, use this connection for queries.
	 * @return array|WP_Error Cleanup stats on success, or WP_Error on failure.
	 */
	private function drop_prefixed_db_objects_not_in_sql( $prefix, $keep_objects, $mysqli = null ) {
		global $wpdb;

		$prefix = (string) $prefix;
		if ( '' === $prefix || 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) ) {
			return new WP_Error( 'asenha_invalid_db_prefix', __( 'Invalid database table prefix for cleanup.', 'admin-site-enhancements' ) );
		}

		$keep_set = array();
		if ( is_array( $keep_objects ) ) {
			foreach ( $keep_objects as $name ) {
				if ( ! is_string( $name ) || '' === $name ) {
					continue;
				}
				// Only keep objects under the target prefix.
				if ( 0 !== strpos( $name, $prefix ) ) {
					continue;
				}
				$keep_set[ $name ] = true;
			}
		}

		// Guardrail: if we can't detect any objects from SQL, do not drop anything.
		if ( empty( $keep_set ) ) {
			return array(
				'skipped' => true,
				'reason'  => 'no_sql_objects_detected',
			);
		}

		$objects = $this->get_db_objects_for_prefix( $prefix, $mysqli );
		if ( is_wp_error( $objects ) ) {
			return $objects;
		}

		$extra_objects = array();
		foreach ( $objects as $object_name => $object_type ) {
			if ( empty( $keep_set[ $object_name ] ) ) {
				$extra_objects[ $object_name ] = $object_type;
			}
		}

		// Nothing extra to drop.
		if ( empty( $extra_objects ) ) {
			return array(
				'skipped'        => false,
				'extra_detected' => 0,
				'dropped'        => 0,
			);
		}

		$failed  = array();
		$dropped = 0;

		// Ensure FK checks are disabled during cleanup.
		if ( $mysqli instanceof mysqli ) {
			$mysqli->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		}

		foreach ( $extra_objects as $object_name => $object_type ) {
			$res = $this->drop_db_object( $object_name, $object_type, $mysqli );
			if ( is_wp_error( $res ) ) {
				$failed[ $object_name ] = $res->get_error_message();
				continue;
			}
			$dropped++;
		}

		// Re-enable FK checks.
		if ( $mysqli instanceof mysqli ) {
			$mysqli->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		}

		if ( ! empty( $failed ) ) {
			return new WP_Error(
				'asenha_db_cleanup_failed',
				__( 'Failed to drop one or more leftover database tables/views during restore cleanup.', 'admin-site-enhancements' ),
				array(
					'failed' => $failed,
				)
			);
		}

		return array(
			'skipped'        => false,
			'extra_detected' => count( $extra_objects ),
			'dropped'        => $dropped,
		);
	}

	/**
	 * Get database objects (tables/views) for a given prefix.
	 *
	 * @since 8.7.0
	 *
	 * @param string     $prefix Table prefix (literal).
	 * @param mysqli|nil $mysqli Optional. If provided, use this connection for queries.
	 * @return array|WP_Error Map of object_name => object_type ('BASE TABLE' or 'VIEW') on success.
	 */
	private function get_db_objects_for_prefix( $prefix, $mysqli = null ) {
		global $wpdb;

		$prefix = (string) $prefix;

		if ( $mysqli instanceof mysqli ) {
			$like       = addcslashes( $prefix, '\\%_' ) . '%';
			$like_esc   = $mysqli->real_escape_string( $like );
			$result     = $mysqli->query( "SHOW FULL TABLES LIKE '{$like_esc}'" );
			if ( false === $result ) {
				return new WP_Error( 'asenha_db_list_failed', __( 'Failed to list database tables/views for cleanup.', 'admin-site-enhancements' ) );
			}

			$objects = array();
			while ( $row = $result->fetch_array( MYSQLI_NUM ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysql_fetch_array
				if ( empty( $row[0] ) ) {
					continue;
				}
				$objects[ (string) $row[0] ] = isset( $row[1] ) ? (string) $row[1] : 'BASE TABLE';
			}
			$result->free(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysql_free_result

			return $objects;
		}

		// Use wpdb. IMPORTANT: escape '_' and '%' so the prefix is treated as literal in LIKE.
		$pattern = $wpdb->esc_like( $prefix ) . '%';
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SHOW FULL TABLES LIKE %s',
				$pattern
			),
			ARRAY_N
		);

		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'asenha_db_list_failed', __( 'Failed to list database tables/views for cleanup.', 'admin-site-enhancements' ) );
		}

		$objects = array();
		foreach ( $rows as $row ) {
			if ( empty( $row[0] ) ) {
				continue;
			}
			$objects[ (string) $row[0] ] = isset( $row[1] ) ? (string) $row[1] : 'BASE TABLE';
		}

		return $objects;
	}

	/**
	 * Drop a database object (table or view).
	 *
	 * @since 8.7.0
	 *
	 * @param string     $object_name Full object name.
	 * @param string     $object_type Object type as returned by SHOW FULL TABLES (e.g. 'VIEW').
	 * @param mysqli|nil $mysqli      Optional. If provided, use this connection for queries.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function drop_db_object( $object_name, $object_type, $mysqli = null ) {
		global $wpdb;

		$object_name = (string) $object_name;
		if ( '' === $object_name ) {
			return new WP_Error( 'asenha_invalid_object_name', __( 'Invalid database object name.', 'admin-site-enhancements' ) );
		}

		$escaped_name = $this->escape_mysql_identifier( $object_name );

		// For safety, always try to drop view first when object_type indicates VIEW.
		if ( 'VIEW' === strtoupper( (string) $object_type ) ) {
			if ( $mysqli instanceof mysqli ) {
				if ( false === $mysqli->query( "DROP VIEW IF EXISTS `{$escaped_name}`" ) ) {
					return new WP_Error( 'asenha_drop_failed', $mysqli->error );
				}
				if ( false === $mysqli->query( "DROP TABLE IF EXISTS `{$escaped_name}`" ) ) {
					return new WP_Error( 'asenha_drop_failed', $mysqli->error );
				}
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$res1 = $wpdb->query( "DROP VIEW IF EXISTS `{$escaped_name}`" );
			if ( false === $res1 ) {
				return new WP_Error( 'asenha_drop_failed', $wpdb->last_error );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$res2 = $wpdb->query( "DROP TABLE IF EXISTS `{$escaped_name}`" );
			if ( false === $res2 ) {
				return new WP_Error( 'asenha_drop_failed', $wpdb->last_error );
			}
			return true;
		}

		if ( $mysqli instanceof mysqli ) {
			if ( false === $mysqli->query( "DROP TABLE IF EXISTS `{$escaped_name}`" ) ) {
				return new WP_Error( 'asenha_drop_failed', $mysqli->error );
			}
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$res = $wpdb->query( "DROP TABLE IF EXISTS `{$escaped_name}`" );
		if ( false === $res ) {
			return new WP_Error( 'asenha_drop_failed', $wpdb->last_error );
		}

		return true;
	}

	/**
	 * Escape a MySQL identifier for use inside backticks.
	 *
	 * @since 8.7.0
	 *
	 * @param string $identifier Identifier to escape.
	 * @return string Escaped identifier (safe to wrap in backticks).
	 */
	private function escape_mysql_identifier( $identifier ) {
		return str_replace( '`', '``', (string) $identifier );
	}

	/**
	 * Close a streaming mysqli connection when one was opened.
	 *
	 * @since 9.1.1
	 *
	 * @param mysqli|null $mysqli Connection or null on SQLite.
	 * @return void
	 */
	private function streaming_close_connection( $mysqli ) {
		if ( $mysqli instanceof mysqli ) {
			$mysqli->close();
		}
	}

	/**
	 * Execute a raw SQL statement on mysqli or $wpdb.
	 *
	 * @since 9.1.1
	 *
	 * @param mysqli|null $mysqli Connection or null on SQLite.
	 * @param string      $sql    SQL statement.
	 * @return mixed Query result.
	 */
	private function streaming_exec_raw( $mysqli, $sql ) {
		if ( $mysqli instanceof mysqli ) {
			return $mysqli->query( $sql );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->query( $sql );
	}

	/**
	 * Last driver error for a streaming import connection.
	 *
	 * @since 9.1.1
	 *
	 * @param mysqli|null $mysqli Connection or null on SQLite.
	 * @return string
	 */
	private function streaming_last_error( $mysqli ) {
		if ( $mysqli instanceof mysqli ) {
			return (string) $mysqli->error;
		}

		global $wpdb;

		return (string) $wpdb->last_error;
	}

	/**
	 * Last driver errno for a streaming import connection.
	 *
	 * @since 9.1.1
	 *
	 * @param mysqli|null $mysqli Connection or null on SQLite.
	 * @return int
	 */
	private function streaming_last_errno( $mysqli ) {
		if ( $mysqli instanceof mysqli ) {
			return (int) $mysqli->errno;
		}

		return 0;
	}

	/**
	 * Affected row count for a streaming import connection.
	 *
	 * @since 9.1.1
	 *
	 * @param mysqli|null $mysqli Connection or null on SQLite.
	 * @return int
	 */
	private function streaming_affected_rows( $mysqli ) {
		if ( $mysqli instanceof mysqli ) {
			return (int) $mysqli->affected_rows;
		}

		global $wpdb;

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Execute a SQL statement with exception handling for streaming import
	 *
	 * Handles common SQL errors gracefully:
	 * - Duplicate key in options table: retry as REPLACE INTO
	 * - View already exists: drop and retry
	 * - INSERT into non-insertable view: skip gracefully
	 *
	 * For large multi-row INSERT statements, this method splits them into 200-row chunks
	 * and checks the time limit between chunks to allow checkpoint saving before gateway timeouts.
	 *
	 * @since 8.7.0
	 *
	 * @param mysqli|null $mysqli     MySQLi connection, or null to execute via $wpdb (SQLite).
	 * @param string      $statement  SQL statement to execute.
	 * @param string      $prefix     Current database table prefix.
	 * @param int         $time_limit Optional. Max seconds allowed before yielding (default 0 = no limit).
	 * @param float       $start_time Optional. Microtime when execution started (default 0).
	 * @return int|array|WP_Error Number of affected rows on success, array with 'timeout' key if time limit hit,
	 *                            or WP_Error on failure.
	 */
	private function execute_streaming_statement( $mysqli, $statement, $prefix, $time_limit = 0, $start_time = 0, $chunk_progress_callback = null ) {
		// Sanitize CREATE VIEW statements for portability across hosts.
		// Views can include DEFINER=... which requires SUPER/SET USER on many hosts when the definer differs.
		// Removing DEFINER allows MySQL to default to the current user and prevents privilege-related failures.
		$is_create_view     = false;
		$create_view_name   = '';
		$sanitized_statement = $statement;
		if ( preg_match( '/^CREATE\s+(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*`?[^`]+`?@`?[^`]+`?\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?(?:OR\s+REPLACE\s+)?VIEW\s+`?([^\s`(]+)`?/i', $statement, $vm ) ) {
			$is_create_view   = true;
			$create_view_name = isset( $vm[1] ) ? (string) $vm[1] : '';
			$sanitized_statement = preg_replace( '/\s+DEFINER\s*=\s*`?[^`]+`?@`?[^`]+`?\s+/i', ' ', (string) $sanitized_statement );
			$sanitized_statement = trim( preg_replace( '/\s+/', ' ', (string) $sanitized_statement ) );
		}

		// Chunk large multi-row INSERT/REPLACE statements to prevent long-running queries
		// that bypass the time limit check and cause gateway timeouts.
		// This mirrors the logic in execute_statement_with_chunking() but uses mysqli or $wpdb.
		if ( preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO\b/i', $statement )
			 && false === stripos( $statement, ' ON DUPLICATE KEY' )
			 && false !== stripos( $statement, ' VALUES' ) ) {

			$chunks = $this->split_multi_row_insert_into_chunks( $statement, 200 );

			// Only use chunking if we actually got multiple chunks (statement has many rows).
			if ( ! empty( $chunks ) && count( $chunks ) > 1 ) {
				// Check if we have enough time remaining BEFORE modifying the table.
				// If time limit is already exceeded, skip this INSERT and let next worker handle it fresh.
				// This prevents the DELETE-then-timeout loop where we keep deleting rows we just inserted.
				if ( $time_limit > 0 && ( microtime( true ) - $start_time ) >= $time_limit ) {
					return array(
						'rows'    => 0,
						'timeout' => true,
					);
				}

				// DELETE the table before chunked INSERT to prevent duplicate slowdown.
				// When we retry a large INSERT after timeout, any previously-inserted rows would cause
				// duplicate key errors that get converted to slow REPLACE INTO operations. By deleting
				// first, each retry starts fresh with fast INSERT operations.
				// This is safe because:
				// - We just verified we have time remaining (won't timeout immediately after delete)
				// - On first pass: table is empty anyway (just created), DELETE is a no-op
				// - On retry: clears partial data, allows fresh start with no duplicate overhead
				if ( preg_match( '/^(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?([^`\s(]+)`?/i', $statement, $table_matches ) ) {
					$table_name = $table_matches[1];
					$this->streaming_exec_raw( $mysqli, "DELETE FROM `{$table_name}`" );
				}

				$total_affected = 0;
				$chunk_index    = 0;
				$chunk_count    = count( $chunks );

				foreach ( $chunks as $chunk ) {
					$chunk_index++;
					$result = $this->streaming_exec_raw( $mysqli, $chunk );

					if ( false === $result ) {
						$error_msg = $this->streaming_last_error( $mysqli );

						// Handle duplicate key errors by retrying as REPLACE INTO.
						if ( preg_match( '/Duplicate entry .* for key/i', $error_msg ) || false !== stripos( $error_msg, 'UNIQUE constraint failed' ) ) {
							$replace_chunk = preg_replace( '/^INSERT(\s+IGNORE)?\s+INTO/i', 'REPLACE INTO', $chunk );
							$retry_result  = $this->streaming_exec_raw( $mysqli, $replace_chunk );

							if ( false !== $retry_result ) {
								$total_affected += $this->streaming_affected_rows( $mysqli );
								continue;
							}
							// If retry also failed, log and continue with other chunks.
							error_log( 'ASE Site Backup: Chunked INSERT retry failed - ' . $this->streaming_last_error( $mysqli ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
							continue;
						}

						// Log other errors but continue with remaining chunks.
						error_log( 'ASE Site Backup: Chunked INSERT error - ' . $error_msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
						continue;
					}

					$total_affected += is_int( $result ) ? $result : $this->streaming_affected_rows( $mysqli );
					// Keepalive progress callback (cumulative rows for this statement).
					if ( is_callable( $chunk_progress_callback ) ) {
						call_user_func( $chunk_progress_callback, $total_affected );
					}

					// Check time limit between chunks to allow checkpoint saving before gateway timeouts.
					// This is critical for large tables (e.g., 194K rows = 972 chunks) that would otherwise
					// run for 97+ seconds and get killed by nginx before the parent can save a checkpoint.
					if ( $time_limit > 0 && ( microtime( true ) - $start_time ) >= $time_limit ) {
						return array(
							'rows'        => $total_affected,
							'timeout'     => true,
							'chunk_index' => $chunk_index,
							'chunk_count' => $chunk_count,
						);
					}
				}

				return $total_affected;
			}
		}

		// Non-chunked execution (single-row statements, non-INSERT, or chunking not needed).
		try {
			// Use sanitized statement for CREATE VIEW (no change for other statements).
			$exec_sql     = $is_create_view ? $sanitized_statement : $statement;
			$query_result = $this->streaming_exec_raw( $mysqli, $exec_sql );

			if ( false === $query_result ) {
				$error_msg = $this->streaming_last_error( $mysqli );
				$errno     = $this->streaming_last_errno( $mysqli );

				// 1. Duplicate key in options table - retry as REPLACE INTO.
				// Accept legacy "for key 'option_name'" and MySQL 8/MariaDB qualified
				// "for key 'wp_options.option_name'" (plus errno 1062 as fallback).
				if ( ( preg_match( '/Duplicate entry .+ for key [\'"`]?(?:\S+\.)?option_name/i', $error_msg ) || 1062 === $errno || false !== stripos( $error_msg, 'UNIQUE constraint failed' ) ) &&
					 preg_match( '/^INSERT\s+(IGNORE\s+)?INTO\s+`?' . preg_quote( $prefix, '/' ) . 'options`?/i', $statement ) ) {

					$replace_statement = preg_replace( '/^INSERT(\s+IGNORE)?\s+INTO/i', 'REPLACE INTO', $statement );
					$retry_result = $this->streaming_exec_raw( $mysqli, $replace_statement );

					if ( false !== $retry_result ) {
						return is_int( $retry_result ) ? $retry_result : $this->streaming_affected_rows( $mysqli );
					} else {
						return new WP_Error( 'sql_error', 'SQL Error (retry failed): ' . $this->streaming_last_error( $mysqli ) );
					}
				}
				// 2. Generic duplicate PRIMARY key error - retry as REPLACE INTO
				// This handles cases where restore is interrupted and resumed, causing some rows
				// to be re-inserted. Using REPLACE INTO ensures backup data takes precedence.
				elseif ( ( preg_match( '/Duplicate entry .* for key .PRIMARY/i', $error_msg ) || false !== stripos( $error_msg, 'UNIQUE constraint failed' ) ) &&
						 preg_match( '/^INSERT\s+(IGNORE\s+)?INTO/i', $statement ) ) {

					$replace_statement = preg_replace( '/^INSERT(\s+IGNORE)?\s+INTO/i', 'REPLACE INTO', $statement );
					$retry_result = $this->streaming_exec_raw( $mysqli, $replace_statement );

					if ( false !== $retry_result ) {
						return is_int( $retry_result ) ? $retry_result : $this->streaming_affected_rows( $mysqli );
					} else {
						return new WP_Error( 'sql_error', 'SQL Error (PRIMARY key retry failed): ' . $this->streaming_last_error( $mysqli ) );
					}
				}
				// 3. View already exists - drop and retry
				elseif ( preg_match( '/Table .* already exists/i', $error_msg ) &&
						 preg_match( '/^CREATE\s+(?:ALGORITHM|OR\s+REPLACE\s+)?.*VIEW/i', $statement ) ) {

					if ( preg_match( '/VIEW\s+`?([^\s`(]+)`?/i', $statement, $view_matches ) ) {
						$view_name = $view_matches[1];
						$this->streaming_exec_raw( $mysqli, "DROP VIEW IF EXISTS `{$view_name}`" );
						$this->streaming_exec_raw( $mysqli, "DROP TABLE IF EXISTS `{$view_name}`" );
						// Retry using sanitized SQL to avoid DEFINER-related privilege issues.
						$retry_result = $this->streaming_exec_raw( $mysqli, $sanitized_statement );

						if ( false !== $retry_result ) {
							return 0;
						} else {
							return new WP_Error( 'sql_error', 'SQL Error (view retry failed): ' . $this->streaming_last_error( $mysqli ) );
						}
					} else {
						return new WP_Error( 'sql_error', 'SQL Error: ' . $error_msg );
					}
				}
				// 4. INSERT into non-insertable view - skip gracefully
				elseif ( preg_match( '/not insertable-into/i', $error_msg ) &&
						 preg_match( '/^INSERT\s+/i', $statement ) ) {
					// Skip - views don't store data
					return 0;
				}
				// 5. Privilege error while creating view (SUPER / SET USER required).
				// Treat as non-fatal: best-effort retry (with DEFINER stripped), then skip with warning.
				elseif (
					$is_create_view
					&& (
						1227 === $errno
						|| preg_match( '/\bSUPER\b|\bSET USER\b/i', $error_msg )
					)
				) {
					// If we didn't already run sanitized SQL, retry it once.
					if ( $sanitized_statement !== $statement ) {
						$retry_result = $this->streaming_exec_raw( $mysqli, $sanitized_statement );
						if ( false !== $retry_result ) {
							return 0;
						}
					}

					$warn = sprintf(
						'ASE Site Backup: Skipped view %s due to privilege error: %s',
						( '' !== $create_view_name ) ? $create_view_name : '(unknown)',
						$error_msg
					);
					$warn = substr( preg_replace( '/\s+/', ' ', (string) $warn ), 0, 500 );
					error_log( $warn ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					return 0;
				}
				else {
					return new WP_Error( 'sql_error', 'SQL Error: ' . $error_msg . ' | Statement: ' . substr( $statement, 0, 200 ) );
				}
			}

			// Success - return affected rows for INSERT/REPLACE tracking
			if ( preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO/i', $statement ) ) {
				return is_int( $query_result ) ? $query_result : $this->streaming_affected_rows( $mysqli );
			}

			return 0;

		} catch ( Exception $e ) {
			return new WP_Error( 'sql_exception', 'SQL Exception: ' . $e->getMessage() );
		}
	}

	/**
	 * Group SQL statements by table
	 *
	 * Organizes SQL statements into groups, where each group contains all statements
	 * related to a single table (DROP TABLE, CREATE TABLE, and INSERT statements).
	 * This enables sequential table-by-table import with progress tracking.
	 *
	 * @since 8.7.0
	 *
	 * @param array $statements Array of SQL statements.
	 * @return array Array of table groups, each with 'table_name' and 'statements' keys.
	 */
	private function group_statements_by_table( $statements ) {
		$table_groups    = array();
		$current_table   = '';
		$current_group   = array(
			'table_name'  => '',
			'statements'  => array(),
		);

		foreach ( $statements as $statement ) {
			$statement = trim( $statement );
			if ( empty( $statement ) ) {
				continue;
			}

			// Skip SET and START/COMMIT statements for compatibility
			if ( preg_match( '/^(SET|START|COMMIT|\/\*!)/i', $statement ) ) {
				continue;
			}

			// Check for DROP TABLE statement - this starts a new table group
			if ( preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $matches ) ) {
				// Save previous group if it has statements
				if ( ! empty( $current_group['statements'] ) ) {
					$table_groups[] = $current_group;
				}
				// Start new group
				$current_table = $matches[1];
				$current_group = array(
					'table_name'  => $current_table,
					'statements'  => array( $statement ),
				);
				continue;
			}

			// Check for CREATE TABLE statement
			if ( preg_match( '/^CREATE\s+TABLE\s+`?([^`\s(]+)`?/i', $statement, $matches ) ) {
				$table_name = $matches[1];
				// If this is a different table than current, start new group
				if ( $table_name !== $current_table ) {
					if ( ! empty( $current_group['statements'] ) ) {
						$table_groups[] = $current_group;
					}
					$current_table = $table_name;
					$current_group = array(
						'table_name'  => $current_table,
						'statements'  => array(),
					);
				}
				$current_group['statements'][] = $statement;
				continue;
			}

			// Check for INSERT / INSERT IGNORE / REPLACE statement.
			if ( preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO\s+`?([^`\s(]+)`?/i', $statement, $matches ) ) {
				$table_name = $matches[3];
				// If this is a different table than current, start new group
				if ( $table_name !== $current_table ) {
					if ( ! empty( $current_group['statements'] ) ) {
						$table_groups[] = $current_group;
					}
					$current_table = $table_name;
					$current_group = array(
						'table_name'  => $current_table,
						'statements'  => array(),
					);
				}
				$current_group['statements'][] = $statement;
				continue;
			}

			// Any other statement - add to current group
			if ( ! empty( $statement ) ) {
				$current_group['statements'][] = $statement;
			}
		}

		// Don't forget the last group
		if ( ! empty( $current_group['statements'] ) ) {
			$table_groups[] = $current_group;
		}

		return $table_groups;
	}

	/**
	 * Import database from SQL file for migration
	 *
	 * This method imports the database and then performs proper search/replace
	 * operations that correctly handle serialized data (WordPress options,
	 * widget settings, etc.).
	 *
	 * @since 8.7.0
	 *
	 * @param string        $sql_file              Path to SQL file.
	 * @param array         $manifest              Backup manifest.
	 * @param array         $search_replace_config Optional. Search/replace configuration.
	 *                                             Keys: 'old_url', 'new_url', 'old_path', 'new_path'.
	 * @param callable|null $progress_callback     Optional. Progress callback function.
	 * @return array|WP_Error Array with stats on success, WP_Error on failure.
	 */
	public function import_database_for_migration( $sql_file, $manifest = array(), $search_replace_config = array(), $progress_callback = null ) {
		global $wpdb;

		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error( 'file_not_found', __( 'SQL file not found.', 'admin-site-enhancements' ) );
		}

		// Read SQL file
		$sql = file_get_contents( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $sql ) {
			return new WP_Error( 'file_read_failed', __( 'Failed to read SQL file.', 'admin-site-enhancements' ) );
		}

		// Only replace table prefix in SQL file - URL replacement will be done properly after import.
		// Use identifier-safe remapping so serialized roles/capabilities are not corrupted.
		$source_db_prefix = isset( $manifest['db_prefix'] ) ? (string) $manifest['db_prefix'] : '';
		if ( '' !== $source_db_prefix && $source_db_prefix !== $wpdb->prefix ) {
			$original_statements = $this->split_sql_statements( $sql );
			$filtered            = self::filter_sql_statements_for_prefix_collisions( $original_statements, $source_db_prefix, $wpdb->prefix );
			if ( ! empty( $filtered['skipped'] ) ) {
				$this->log_prefix_table_skip(
					'migration',
					sprintf(
						/* translators: 1: table count, 2: comma-separated table names */
						__( 'Skipped %1$d leftover table(s) that would overwrite remapped data: %2$s', 'admin-site-enhancements' ),
						count( $filtered['skipped'] ),
						implode( ', ', $filtered['skipped'] )
					),
					array(
						'tables' => $filtered['skipped'],
					)
				);
				$sql = implode( ";\n", $filtered['statements'] );
				if ( '' !== $sql ) {
					$sql .= ';';
				}
			}
			$sql = self::remap_sql_table_prefix( $sql, $source_db_prefix, $wpdb->prefix );
		}

		// Convert utf8 to utf8mb4 in CREATE TABLE statements for 4-byte UTF-8 support
		$sql = $this->convert_charset_to_utf8mb4( $sql );

		// Split SQL into individual statements
		$statements = $this->split_sql_statements( $sql );

		// Execute statements
		$errors = array();
		foreach ( $statements as $statement ) {
			$statement = trim( $statement );
			if ( empty( $statement ) ) {
				continue;
			}

			// Skip SET and START/COMMIT statements for compatibility
			if ( preg_match( '/^(SET|START|COMMIT|\/\*!)/i', $statement ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$result = $wpdb->query( $statement );

			if ( false === $result ) {
				$errors[] = $wpdb->last_error;
			}
		}

		$prefix_key_remap = array(
			'options'  => 0,
			'usermeta' => 0,
		);
		if ( '' !== $source_db_prefix && $source_db_prefix !== $wpdb->prefix ) {
			$prefix_key_remap = $this->remap_prefix_scoped_option_and_meta_keys( $source_db_prefix, $wpdb->prefix );
		}

		// Now perform search/replace using the proper serialization-aware engine
		$search_replace_stats = array(
			'url_changes'  => array(),
			'path_changes' => array(),
		);

		// Auto-detect URLs from manifest if not provided
		$old_url = isset( $search_replace_config['old_url'] ) ? $search_replace_config['old_url'] : '';
		$new_url = isset( $search_replace_config['new_url'] ) ? $search_replace_config['new_url'] : '';

		if ( empty( $old_url ) && ! empty( $manifest['site_url'] ) ) {
			$old_url = $manifest['site_url'];
		}

		if ( empty( $new_url ) ) {
			$new_url = get_site_url();
		}

		// Perform URL replacement if needed
		if ( ! empty( $old_url ) && ! empty( $new_url ) && $old_url !== $new_url ) {
			$search_replace = new ASENHA_Site_Backup_Search_Replace();

			if ( is_callable( $progress_callback ) ) {
				$search_replace->set_progress_callback( $progress_callback );
			}

			$url_result = $search_replace->replace_urls( $old_url, $new_url );

			if ( ! is_wp_error( $url_result ) ) {
				$search_replace_stats['url_changes'] = $url_result;
			}
		}

		// Perform path replacement if provided
		$old_path = isset( $search_replace_config['old_path'] ) ? $search_replace_config['old_path'] : '';
		$new_path = isset( $search_replace_config['new_path'] ) ? $search_replace_config['new_path'] : '';

		if ( empty( $old_path ) && ! empty( $manifest['abspath'] ) ) {
			$old_path = $manifest['abspath'];
		}

		if ( empty( $new_path ) ) {
			$new_path = ABSPATH;
		}

		if ( ! empty( $old_path ) && ! empty( $new_path ) && $old_path !== $new_path ) {
			$search_replace = new ASENHA_Site_Backup_Search_Replace();

			if ( is_callable( $progress_callback ) ) {
				$search_replace->set_progress_callback( $progress_callback );
			}

			$path_result = $search_replace->replace_paths( $old_path, $new_path );

			if ( ! is_wp_error( $path_result ) ) {
				$search_replace_stats['path_changes'] = $path_result;
			}
		}

		return array(
			'success'              => true,
			'sql_errors'           => $errors,
			'prefix_key_remap'     => $prefix_key_remap,
			'search_replace_stats' => $search_replace_stats,
		);
	}

	/**
	 * Get search/replace preview for migration
	 *
	 * Returns a preview of changes that would be made during migration
	 * without actually modifying the database.
	 *
	 * @since 8.7.0
	 *
	 * @param string $old_url Old site URL.
	 * @param string $new_url New site URL.
	 * @param int    $limit   Maximum number of preview items.
	 * @return array|WP_Error Preview data or WP_Error on failure.
	 */
	public function get_migration_preview( $old_url, $new_url, $limit = 50 ) {
		$search_replace = new ASENHA_Site_Backup_Search_Replace();
		return $search_replace->get_replacement_preview( $old_url, $new_url, $limit );
	}

	/**
	 * Split SQL into individual statements
	 *
	 * Strips both single-line (--) and multi-line comments while respecting
	 * string boundaries to avoid corrupting data containing comment-like patterns.
	 *
	 * @param string $sql SQL content.
	 * @return array Array of SQL statements.
	 */
	private function split_sql_statements( $sql ) {
		// First pass: strip comments while respecting string context
		$cleaned_sql = '';
		$in_string   = false;
		$string_char = '';
		$length      = strlen( $sql );
		$i           = 0;

		while ( $i < $length ) {
			$char = $sql[ $i ];

			// Check for string start/end (handle escaped quotes with backslash)
			if ( ( '"' === $char || "'" === $char ) && ! $this->is_escaped( $sql, $i ) ) {
				if ( ! $in_string ) {
					$in_string   = true;
					$string_char = $char;
				} elseif ( $char === $string_char ) {
					$in_string = false;
				}
				$cleaned_sql .= $char;
				$i++;
				continue;
			}

			// If inside a string, just add the character
			if ( $in_string ) {
				$cleaned_sql .= $char;
				$i++;
				continue;
			}

			// Outside string: check for single-line comment (--)
			if ( '-' === $char && $i + 1 < $length && '-' === $sql[ $i + 1 ] ) {
				// Skip until end of line
				while ( $i < $length && "\n" !== $sql[ $i ] && "\r" !== $sql[ $i ] ) {
					$i++;
				}
				// Keep the newline for formatting
				if ( $i < $length ) {
					$cleaned_sql .= $sql[ $i ];
					$i++;
				}
				continue;
			}

			// Outside string: check for multi-line comment (/* ... */)
			if ( '/' === $char && $i + 1 < $length && '*' === $sql[ $i + 1 ] ) {
				$i += 2; // Skip /*
				while ( $i + 1 < $length ) {
					if ( '*' === $sql[ $i ] && '/' === $sql[ $i + 1 ] ) {
						$i += 2; // Skip */
						break;
					}
					$i++;
				}
				continue;
			}

			// Regular character outside string and comment
			$cleaned_sql .= $char;
			$i++;
		}

		// Second pass: split by semicolon, respecting quotes
		$statements        = array();
		$current_statement = '';
		$in_string         = false;
		$string_char       = '';
		$length            = strlen( $cleaned_sql );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $cleaned_sql[ $i ];

			// Check for string start/end
			if ( ( '"' === $char || "'" === $char ) && ! $this->is_escaped( $cleaned_sql, $i ) ) {
				if ( ! $in_string ) {
					$in_string   = true;
					$string_char = $char;
				} elseif ( $char === $string_char ) {
					$in_string = false;
				}
			}

			// Check for statement end
			if ( ';' === $char && ! $in_string ) {
				$trimmed = trim( $current_statement );
				if ( ! empty( $trimmed ) ) {
					$statements[] = $trimmed;
				}
				$current_statement = '';
			} else {
				$current_statement .= $char;
			}
		}

		// Add last statement if any
		$current_statement = trim( $current_statement );
		if ( ! empty( $current_statement ) ) {
			$statements[] = $current_statement;
		}

		return $statements;
	}

	/**
	 * Check if a character at position is escaped by backslash(es)
	 *
	 * Counts consecutive backslashes before the position.
	 * An odd number means the character is escaped.
	 *
	 * @param string $sql SQL string.
	 * @param int    $pos Position to check.
	 * @return bool True if escaped, false otherwise.
	 */
	private function is_escaped( $sql, $pos ) {
		if ( 0 === $pos ) {
			return false;
		}

		// Count consecutive backslashes before this position
		$backslash_count = 0;
		$check_pos       = $pos - 1;

		while ( $check_pos >= 0 && '\\' === $sql[ $check_pos ] ) {
			$backslash_count++;
			$check_pos--;
		}

		// Odd number of backslashes means the character is escaped
		return ( $backslash_count % 2 ) === 1;
	}

	/**
	 * Get the manifest key for a table/view name.
	 *
	 * Historically, ASE stored per-table row counts in the manifest using the "short name"
	 * (without the WordPress table prefix). When we include non-prefixed tables, we keep this
	 * convention for prefixed tables, but leave non-prefixed tables unchanged.
	 *
	 * IMPORTANT: Only strips when the prefix is a LEADING prefix to avoid mangling table names
	 * that contain the prefix substring elsewhere.
	 *
	 * @since 8.7.0
	 *
	 * @param string $name   Full table/view name.
	 * @param string $prefix WordPress table prefix (e.g. 'wp_').
	 * @return string Manifest key for this object.
	 */
	private function maybe_strip_table_prefix( $name, $prefix ) {
		$name   = (string) $name;
		$prefix = (string) $prefix;

		if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
			return substr( $name, strlen( $prefix ) );
		}

		return $name;
	}

	/**
	 * WordPress core table suffixes used to fingerprint leftover table prefixes.
	 *
	 * @since 9.1.1
	 *
	 * @return string[] Longest-first so `commentmeta` matches before `comments`.
	 */
	public static function get_wordpress_core_table_suffixes() {
		return array(
			'term_relationships',
			'term_taxonomy',
			'commentmeta',
			'postmeta',
			'termmeta',
			'usermeta',
			'comments',
			'options',
			'links',
			'posts',
			'terms',
			'users',
		);
	}

	/**
	 * Detect WordPress table prefixes in a schema (options + users fingerprint).
	 *
	 * @since 9.1.1
	 *
	 * @param string[] $table_names Full table names.
	 * @return string[] Detected prefixes, longest first.
	 */
	public static function detect_wordpress_table_prefixes( $table_names ) {
		$suffixes = self::get_wordpress_core_table_suffixes();
		$found    = array();

		foreach ( (array) $table_names as $table ) {
			$table = (string) $table;
			if ( '' === $table ) {
				continue;
			}
			foreach ( $suffixes as $suffix ) {
				$suffix_len = strlen( $suffix );
				$table_len  = strlen( $table );
				if ( $table_len <= $suffix_len ) {
					continue;
				}
				if ( substr( $table, -$suffix_len ) !== $suffix ) {
					continue;
				}
				$prefix = substr( $table, 0, $table_len - $suffix_len );
				if ( '' === $prefix ) {
					continue;
				}
				if ( ! isset( $found[ $prefix ] ) ) {
					$found[ $prefix ] = array();
				}
				$found[ $prefix ][ $suffix ] = true;
				break;
			}
		}

		$prefixes = array();
		foreach ( $found as $prefix => $matched ) {
			if ( ! empty( $matched['options'] ) && ! empty( $matched['users'] ) ) {
				$prefixes[] = (string) $prefix;
			}
		}

		usort(
			$prefixes,
			static function( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);

		return $prefixes;
	}

	/**
	 * Detect leftover WordPress prefixes (not the active $wpdb->prefix).
	 *
	 * @since 9.1.1
	 *
	 * @param string[] $table_names    Full table names.
	 * @param string   $active_prefix  Current WordPress table prefix.
	 * @return string[] Leftover prefixes, longest first.
	 */
	public static function detect_leftover_wordpress_prefixes( $table_names, $active_prefix ) {
		$active_prefix = (string) $active_prefix;
		$leftover      = array();

		foreach ( self::detect_wordpress_table_prefixes( $table_names ) as $prefix ) {
			if ( $prefix !== $active_prefix ) {
				$leftover[] = $prefix;
			}
		}

		return $leftover;
	}

	/**
	 * Whether a table/view belongs to a leftover WordPress prefix.
	 *
	 * Uses the longest matching detected WordPress prefix so `wp2_posts` is not
	 * treated as leftover `wp_` when `wp2_` is also a WordPress prefix.
	 *
	 * @since 9.1.1
	 *
	 * @param string   $table_name            Full table/view name.
	 * @param string[] $leftover_prefixes     Leftover prefixes.
	 * @param string[] $all_wp_prefixes       Optional. All detected WP prefixes including active.
	 * @return bool
	 */
	public static function table_belongs_to_leftover_wordpress_prefix( $table_name, $leftover_prefixes, $all_wp_prefixes = array() ) {
		$table_name        = (string) $table_name;
		$leftover_prefixes = array_values( array_filter( array_map( 'strval', (array) $leftover_prefixes ) ) );
		if ( '' === $table_name || empty( $leftover_prefixes ) ) {
			return false;
		}

		$candidates = array_values(
			array_unique(
				array_merge(
					$leftover_prefixes,
					array_map( 'strval', (array) $all_wp_prefixes )
				)
			)
		);
		usort(
			$candidates,
			static function( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);

		foreach ( $candidates as $prefix ) {
			if ( '' === $prefix ) {
				continue;
			}
			if ( 0 !== strpos( $table_name, $prefix ) ) {
				continue;
			}
			return in_array( $prefix, $leftover_prefixes, true );
		}

		return false;
	}

	/**
	 * Extract the table/view name from a DROP/CREATE/INSERT SQL statement.
	 *
	 * @since 9.1.1
	 *
	 * @param string $statement SQL statement.
	 * @return string Table/view name or empty string.
	 */
	public static function extract_sql_statement_table_name( $statement ) {
		$statement = trim( (string) $statement );
		if ( '' === $statement ) {
			return '';
		}

		if ( preg_match( '/^DROP\s+(?:TABLE|VIEW)\s+IF\s+EXISTS\s+`?([^`;\s]+)`?/i', $statement, $matches ) ) {
			return (string) $matches[1];
		}
		if ( preg_match( '/^CREATE\s+TABLE\s+`?([^`\s(]+)`?/i', $statement, $matches ) ) {
			return (string) $matches[1];
		}
		if ( preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO\s+`?([^`\s(]+)`?/i', $statement, $matches ) ) {
			return (string) $matches[3];
		}
		if ( preg_match( '/^CREATE\s+(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*`?[^`]+`?@`?[^`]+`?\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?(?:OR\s+REPLACE\s+)?VIEW\s+`?([^\s`(]+)`?/i', $statement, $matches ) ) {
			return (string) $matches[1];
		}

		return '';
	}

	/**
	 * Collect dumped table/view names from DROP/CREATE lines in a SQL file.
	 *
	 * @since 9.1.1
	 *
	 * @param string $sql_file Path to SQL dump.
	 * @return string[] Unique original table/view names.
	 */
	public static function collect_dumped_table_names_from_sql_file( $sql_file ) {
		$names = array();
		if ( ! is_string( $sql_file ) || '' === $sql_file || ! file_exists( $sql_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return $names;
		}

		$handle = fopen( $sql_file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return $names;
		}

		while ( ( $line = fgets( $handle ) ) !== false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$trim = ltrim( (string) $line );
			if ( '' === $trim || 0 === strpos( $trim, '--' ) || 0 === strpos( $trim, '/*' ) ) {
				continue;
			}
			$name = self::extract_sql_statement_table_name( $trim );
			if ( '' === $name && preg_match( '/^(?:DROP\s+(?:TABLE|VIEW)\s+IF\s+EXISTS|CREATE\s+TABLE)\s+`([^`]+)`/i', $trim, $matches ) ) {
				$name = (string) $matches[1];
			}
			if ( '' !== $name ) {
				$names[ $name ] = true;
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array_keys( $names );
	}

	/**
	 * Build destination table names that remapped source-prefix tables will occupy.
	 *
	 * @since 9.1.1
	 *
	 * @param string[] $table_names   Original dump table names.
	 * @param string   $source_prefix Source WordPress prefix.
	 * @param string   $dest_prefix   Destination WordPress prefix.
	 * @return array<string,bool> Collision names as keys.
	 */
	public static function build_prefix_collision_table_names( $table_names, $source_prefix, $dest_prefix ) {
		$source_prefix = (string) $source_prefix;
		$dest_prefix   = (string) $dest_prefix;
		$collision     = array();

		if ( '' === $source_prefix || '' === $dest_prefix || $source_prefix === $dest_prefix ) {
			return $collision;
		}

		foreach ( (array) $table_names as $name ) {
			$name = (string) $name;
			if ( '' === $name || 0 !== strpos( $name, $source_prefix ) ) {
				continue;
			}
			$collision[ $dest_prefix . substr( $name, strlen( $source_prefix ) ) ] = true;
		}

		return $collision;
	}

	/**
	 * Whether an original dump table should be skipped because it would overwrite remapped data.
	 *
	 * @since 9.1.1
	 *
	 * @param string             $original_table_name Original (pre-remap) table name.
	 * @param string             $source_prefix       Source WordPress prefix.
	 * @param string             $dest_prefix         Destination WordPress prefix.
	 * @param array<string,bool> $collision_names     Destination names occupied by remapped source tables.
	 * @return bool
	 */
	public static function should_skip_prefix_collision_table( $original_table_name, $source_prefix, $dest_prefix, $collision_names ) {
		$original_table_name = (string) $original_table_name;
		$source_prefix       = (string) $source_prefix;
		$dest_prefix         = (string) $dest_prefix;

		if ( '' === $original_table_name || '' === $source_prefix || '' === $dest_prefix || $source_prefix === $dest_prefix ) {
			return false;
		}
		if ( 0 === strpos( $original_table_name, $source_prefix ) ) {
			return false;
		}

		return isset( $collision_names[ $original_table_name ] );
	}

	/**
	 * Drop dump statements whose original table names collide after prefix remap.
	 *
	 * @since 9.1.1
	 *
	 * @param string[]                $statements     SQL statements (original names).
	 * @param string                  $source_prefix  Source WordPress prefix.
	 * @param string                  $dest_prefix    Destination WordPress prefix.
	 * @param array<string,bool>|null $collision_names Optional precomputed collision set.
	 * @return array{statements:string[],skipped:string[]}
	 */
	public static function filter_sql_statements_for_prefix_collisions( $statements, $source_prefix, $dest_prefix, $collision_names = null ) {
		$statements    = is_array( $statements ) ? $statements : array();
		$source_prefix = (string) $source_prefix;
		$dest_prefix   = (string) $dest_prefix;
		$skipped       = array();

		if ( null === $collision_names ) {
			$names = array();
			foreach ( $statements as $statement ) {
				$name = self::extract_sql_statement_table_name( $statement );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			$collision_names = self::build_prefix_collision_table_names( $names, $source_prefix, $dest_prefix );
		}

		if ( empty( $collision_names ) ) {
			return array(
				'statements' => $statements,
				'skipped'    => array(),
			);
		}

		$kept = array();
		foreach ( $statements as $statement ) {
			$name = self::extract_sql_statement_table_name( $statement );
			if ( '' !== $name && self::should_skip_prefix_collision_table( $name, $source_prefix, $dest_prefix, $collision_names ) ) {
				$skipped[ $name ] = true;
				continue;
			}
			$kept[] = $statement;
		}

		return array(
			'statements' => $kept,
			'skipped'    => array_keys( $skipped ),
		);
	}

	/**
	 * Remove leftover-collision keys from manifest row-count maps.
	 *
	 * Old dumps stored leftover `wp_users` under the full name `wp_users` while the
	 * remapped live table uses the short key `users`.
	 *
	 * @since 9.1.1
	 *
	 * @param array              $expected_counts Manifest db_table_rows.
	 * @param array<string,bool> $collision_names Collision destination names.
	 * @return array
	 */
	public static function filter_manifest_row_counts_for_prefix_collisions( $expected_counts, $collision_names ) {
		if ( empty( $expected_counts ) || ! is_array( $expected_counts ) || empty( $collision_names ) || ! is_array( $collision_names ) ) {
			return is_array( $expected_counts ) ? $expected_counts : array();
		}

		foreach ( array_keys( $expected_counts ) as $key ) {
			if ( isset( $collision_names[ (string) $key ] ) ) {
				unset( $expected_counts[ $key ] );
			}
		}

		return $expected_counts;
	}

	/**
	 * Log leftover-prefix / collision skips.
	 *
	 * @since 9.1.1
	 *
	 * @param string $operation backup|restore|migration.
	 * @param string $message   Log message.
	 * @param array  $details   Extra details.
	 * @return void
	 */
	private function log_prefix_table_skip( $operation, $message, $details = array() ) {
		$message = (string) $message;
		error_log( 'ASE Site Backup: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		if ( ! class_exists( 'ASENHA_Site_Backup_Logger' ) ) {
			return;
		}

		$logger = new ASENHA_Site_Backup_Logger();
		$logger->log( (string) $operation, 'info', $message, is_array( $details ) ? $details : array() );
	}

	/**
	 * Option name suffixes that WordPress scopes to the table prefix.
	 *
	 * @since 9.0.2
	 *
	 * @return string[]
	 */
	public static function get_prefix_scoped_option_suffixes() {
		return array(
			'user_roles',
		);
	}

	/**
	 * Usermeta key suffixes that WordPress scopes to the table prefix.
	 *
	 * @since 9.0.2
	 *
	 * @return string[]
	 */
	public static function get_prefix_scoped_usermeta_suffixes() {
		return array(
			'capabilities',
			'user_level',
			'user-settings',
			'user-settings-time',
			'dashboard_quick_press_last_post_id',
			'media_library_mode',
		);
	}

	/**
	 * Remap a SQL fragment's table prefix without rewriting serialized value bodies.
	 *
	 * Blanket str_replace( $old_prefix, $new_prefix ) corrupts serialized roles/capabilities
	 * when values contain the old prefix as a substring (e.g. WPML's
	 * `wpml_manage_wp_menus_sync`) and also mangles core meta keys like `_wp_attached_file`.
	 *
	 * This remapper only touches:
	 * - Backticked SQL identifiers (`{old}posts` → `{new}posts`)
	 * - Exact quoted allowlisted option_name / meta_key literals
	 * - Multisite-style quoted usermeta keys (`'{old}{blog_id}_{suffix}'`)
	 *
	 * @since 9.0.2
	 *
	 * @param string $sql        SQL fragment (line, statement, or full dump).
	 * @param string $old_prefix Source table prefix from the backup manifest.
	 * @param string $new_prefix Destination WordPress table prefix.
	 * @return string Remapped SQL fragment.
	 */
	public static function remap_sql_table_prefix( $sql, $old_prefix, $new_prefix ) {
		$sql        = (string) $sql;
		$old_prefix = (string) $old_prefix;
		$new_prefix = (string) $new_prefix;

		if ( '' === $old_prefix || '' === $new_prefix || $old_prefix === $new_prefix ) {
			return $sql;
		}

		// Table/view/index identifiers in ASE dumps are always backticked.
		$sql = str_replace( '`' . $old_prefix, '`' . $new_prefix, $sql );

		foreach ( self::get_prefix_scoped_option_suffixes() as $suffix ) {
			$suffix = (string) $suffix;
			if ( '' === $suffix ) {
				continue;
			}
			$sql = str_replace(
				"'" . $old_prefix . $suffix . "'",
				"'" . $new_prefix . $suffix . "'",
				$sql
			);
		}

		foreach ( self::get_prefix_scoped_usermeta_suffixes() as $suffix ) {
			$suffix = (string) $suffix;
			if ( '' === $suffix ) {
				continue;
			}
			$sql = str_replace(
				"'" . $old_prefix . $suffix . "'",
				"'" . $new_prefix . $suffix . "'",
				$sql
			);

			// Multisite: '{old}{blog_id}_capabilities' → '{new}{blog_id}_capabilities'.
			$pattern     = "/'" . preg_quote( $old_prefix, '/' ) . "(\\d+)_" . preg_quote( $suffix, '/' ) . "'/";
			$replacement = "'" . $new_prefix . '$1_' . $suffix . "'";
			$rewritten   = preg_replace( $pattern, $replacement, $sql );
			if ( is_string( $rewritten ) ) {
				$sql = $rewritten;
			}
		}

		return $sql;
	}

	/**
	 * Post-import safety net: rename prefix-scoped option/meta keys left with the source prefix.
	 *
	 * Prefer remapping keys during SQL import via remap_sql_table_prefix(). This method repairs
	 * any leftovers after tables already live under $wpdb->prefix.
	 *
	 * @since 9.0.2
	 *
	 * @param string $old_prefix Source table prefix from the backup manifest.
	 * @param string $new_prefix Destination WordPress table prefix (usually $wpdb->prefix).
	 * @return array{options:int,usermeta:int} Rows updated.
	 */
	public function remap_prefix_scoped_option_and_meta_keys( $old_prefix, $new_prefix ) {
		global $wpdb;

		$old_prefix = (string) $old_prefix;
		$new_prefix = (string) $new_prefix;
		$stats      = array(
			'options'  => 0,
			'usermeta' => 0,
		);

		if ( '' === $old_prefix || '' === $new_prefix || $old_prefix === $new_prefix ) {
			return $stats;
		}

		foreach ( self::get_prefix_scoped_option_suffixes() as $suffix ) {
			$suffix = (string) $suffix;
			if ( '' === $suffix ) {
				continue;
			}
			$old_name = $old_prefix . $suffix;
			$new_name = $new_prefix . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_name = %s WHERE option_name = %s",
					$new_name,
					$old_name
				)
			);
			if ( false !== $result ) {
				$stats['options'] += (int) $result;
			}
		}

		foreach ( self::get_prefix_scoped_usermeta_suffixes() as $suffix ) {
			$suffix = (string) $suffix;
			if ( '' === $suffix ) {
				continue;
			}
			$old_key = $old_prefix . $suffix;
			$new_key = $new_prefix . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->usermeta} SET meta_key = %s WHERE meta_key = %s",
					$new_key,
					$old_key
				)
			);
			if ( false !== $result ) {
				$stats['usermeta'] += (int) $result;
			}

			// Multisite-style keys: {old}{blog_id}_{suffix}.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT umeta_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
					$wpdb->esc_like( $old_prefix ) . '%_' . $suffix
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || empty( $rows ) ) {
				continue;
			}

			$pattern = '/^' . preg_quote( $old_prefix, '/' ) . '(\d+)_' . preg_quote( $suffix, '/' ) . '$/';
			foreach ( $rows as $row ) {
				$umeta_id = isset( $row['umeta_id'] ) ? absint( $row['umeta_id'] ) : 0;
				$meta_key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
				if ( $umeta_id <= 0 || '' === $meta_key ) {
					continue;
				}
				if ( ! preg_match( $pattern, $meta_key, $matches ) ) {
					continue;
				}
				$remapped = $new_prefix . $matches[1] . '_' . $suffix;
				if ( $remapped === $meta_key ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->update(
					$wpdb->usermeta,
					array( 'meta_key' => $remapped ),
					array( 'umeta_id' => $umeta_id ),
					array( '%s' ),
					array( '%d' )
				);
				if ( false !== $updated ) {
					$stats['usermeta'] += (int) $updated;
				}
			}
		}

		return $stats;
	}

	/**
	 * Set excluded tables
	 *
	 * @param array $tables Array of table names (without prefix) to exclude.
	 */
	public function set_excluded_tables( $tables ) {
		$this->excluded_tables = $tables;
	}

	/**
	 * Set included tables (allowlist).
	 *
	 * @since 8.7.0
	 *
	 * @param string[] $tables Array of table keys (manifest keys) to include.
	 * @return void
	 */
	public function set_included_tables( $tables ) {
		$tables = is_array( $tables ) ? $tables : array();
		$normalized = array();
		foreach ( $tables as $t ) {
			$t = sanitize_text_field( (string) $t );
			if ( '' !== $t ) {
				$normalized[] = $t;
			}
		}
		$this->included_tables = array_values( array_unique( $normalized ) );
	}

	/**
	 * Get excluded tables
	 *
	 * @return array Array of excluded table names.
	 */
	public function get_excluded_tables() {
		return $this->excluded_tables;
	}

	/**
	 * Get included tables (allowlist).
	 *
	 * @since 8.7.0
	 *
	 * @return string[] Array of included table keys.
	 */
	public function get_included_tables() {
		return $this->included_tables;
	}

	/**
	 * Set batch size
	 *
	 * @param int $size Number of rows per batch.
	 */
	public function set_batch_size( $size ) {
		$this->batch_size = (int) $size;
	}

	/**
	 * Get all tables in the current database (excludes views)
	 *
	 * @return array Array of full table names.
	 */
	public function get_tables() {
		global $wpdb;

		// Use SHOW FULL TABLES to distinguish between tables and views.
		// Includes the active WordPress prefix plus non-prefixed plugin tables, but not
		// leftover WordPress table sets under a different prefix.
		$db_name_escaped = $this->escape_mysql_identifier( DB_NAME );
		$tables_result   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SHOW FULL TABLES FROM `{$db_name_escaped}`", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_N
		);

		$tables = array();
		foreach ( $tables_result as $row ) {
			$table_type = isset( $row[1] ) ? $row[1] : 'BASE TABLE';
			// Only include base tables, not views
			if ( 'BASE TABLE' === $table_type ) {
				$tables[] = $row[0];
			}
		}

		$detected_wp_prefixes = self::detect_wordpress_table_prefixes( $tables );
		$leftover_wp_prefixes = self::detect_leftover_wordpress_prefixes( $tables, isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' );
		if ( empty( $leftover_wp_prefixes ) ) {
			return $tables;
		}

		$filtered = array();
		foreach ( $tables as $table ) {
			if ( self::table_belongs_to_leftover_wordpress_prefix( $table, $leftover_wp_prefixes, $detected_wp_prefixes ) ) {
				continue;
			}
			$filtered[] = $table;
		}

		return $filtered;
	}

	/**
	 * Get database size
	 *
	 * @return int Size in bytes.
	 */
	public function get_database_size() {
		global $wpdb;

		$size = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s',
				DB_NAME
			)
		);

		return (int) $size;
	}

	/**
	 * Get row counts for all tables in the current database
	 *
	 * Returns an array mapping a manifest table key to row counts. For WordPress-prefixed
	 * tables, the key is the short name (prefix removed). For non-prefixed tables, the key
	 * is the full table name.
	 *
	 * @since 8.7.0
	 *
	 * @return array Associative array of manifest_table_key => row_count.
	 */
	public function get_table_row_counts() {
		global $wpdb;

		$tables = $this->get_tables();
		$counts = array();

		foreach ( $tables as $table ) {
			$short_name = $this->maybe_strip_table_prefix( $table, $wpdb->prefix );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
			$counts[ $short_name ] = (int) $count;
		}

		return $counts;
	}

	/**
	 * Verify table row counts against expected values
	 *
	 * Compares the current row counts of all tables against the expected
	 * counts from the backup manifest. Returns an array of tables that
	 * have mismatched row counts.
	 *
	 * @since 8.7.0
	 *
	 * @param array $expected_counts Associative array of table_short_name => expected_row_count.
	 * @return array Array of mismatched tables with 'expected' and 'actual' counts.
	 *               Empty array if all counts match.
	 */
	public function verify_table_row_counts( $expected_counts ) {
		if ( empty( $expected_counts ) || ! is_array( $expected_counts ) ) {
			return array();
		}

		$current    = $this->get_table_row_counts();
		$mismatched = array();

		foreach ( $expected_counts as $table => $expected ) {
			$actual = isset( $current[ $table ] ) ? $current[ $table ] : 0;

			if ( $actual !== (int) $expected ) {
				$mismatched[ $table ] = array(
					'expected' => (int) $expected,
					'actual'   => $actual,
				);
			}
		}

		return $mismatched;
	}

	/**
	 * Re-import a specific table from the SQL file
	 *
	 * Extracts and executes all statements for a specific table from the SQL file.
	 * Can optionally use single-row INSERT mode to isolate failing rows.
	 *
	 * @since 8.7.0
	 *
	 * @param string $sql_file            Path to the SQL file.
	 * @param string $table_name          Table name (with or without prefix).
	 * @param bool   $use_single_row_mode Whether to convert multi-value INSERTs to single-row INSERTs.
	 * @param array  $manifest            Optional. Backup manifest for prefix replacement.
	 * @return array|WP_Error Array with rows_imported count on success, WP_Error on failure.
	 */
	public function reimport_table( $sql_file, $table_name, $use_single_row_mode = false, $manifest = array() ) {
		global $wpdb;

		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error( 'file_not_found', __( 'SQL file not found.', 'admin-site-enhancements' ) );
		}

		// Read SQL file
		$sql = file_get_contents( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $sql ) {
			return new WP_Error( 'file_read_failed', __( 'Failed to read SQL file.', 'admin-site-enhancements' ) );
		}

		$source_db_prefix = isset( $manifest['db_prefix'] ) ? (string) $manifest['db_prefix'] : '';
		if ( '' !== $source_db_prefix && $source_db_prefix !== $wpdb->prefix ) {
			$original_statements = $this->split_sql_statements( $sql );
			$filtered            = self::filter_sql_statements_for_prefix_collisions( $original_statements, $source_db_prefix, $wpdb->prefix );
			if ( ! empty( $filtered['skipped'] ) ) {
				$sql = implode( ";\n", $filtered['statements'] );
				if ( '' !== $sql ) {
					$sql .= ';';
				}
			}
			$sql = self::remap_sql_table_prefix( $sql, $source_db_prefix, $wpdb->prefix );
		}

		// Determine the full table name to re-import.
		// - For WordPress-prefixed tables, the manifest key is the short name (prefix removed),
		//   so we must re-add $wpdb->prefix.
		// - For non-prefixed tables, the manifest key is the full table name, so we must NOT add a prefix.
		$full_table_name = (string) $table_name;
		if ( '' !== $wpdb->prefix && 0 === strpos( $full_table_name, $wpdb->prefix ) ) {
			// Already a full prefixed name.
		} else {
			$candidate_full     = $full_table_name;
			$candidate_prefixed = $wpdb->prefix . $full_table_name;

			// Prefer whichever name appears in the SQL file.
			// Exported dumps always reference objects using backticks.
			if ( false !== strpos( $sql, '`' . $candidate_full . '`' ) ) {
				$full_table_name = $candidate_full;
			} elseif ( false !== strpos( $sql, '`' . $candidate_prefixed . '`' ) ) {
				$full_table_name = $candidate_prefixed;
			} else {
				// Back-compat fallback: assume this was a prefixed table short name.
				$full_table_name = $candidate_prefixed;
			}
		}

		$short_table_name = $this->maybe_strip_table_prefix( $full_table_name, $wpdb->prefix );

		// Split SQL into statements
		$statements = $this->split_sql_statements( $sql );

		// Extract statements for this specific table
		$table_statements = $this->extract_table_statements( $statements, $full_table_name );

		if ( empty( $table_statements ) ) {
			return new WP_Error( 'table_not_found', sprintf(
				/* translators: %s: table name */
				__( 'Table %s not found in SQL file.', 'admin-site-enhancements' ),
				$full_table_name
			) );
		}

		$rows_imported = 0;
		$errors        = array();

		// Execute statements
		foreach ( $table_statements as $statement ) {
			$statement = trim( $statement );
			if ( empty( $statement ) ) {
				continue;
			}

			// Check if this is an INSERT/REPLACE statement and we're using single-row mode.
			if ( $use_single_row_mode && preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO/i', $statement ) ) {
				// Convert multi-value INSERT to single-row INSERTs
				$single_row_statements = $this->convert_to_single_row_inserts( $statement );

				foreach ( $single_row_statements as $single_statement ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$result = $wpdb->query( $single_statement );

					if ( false === $result ) {
						// Log individual row error but continue
						$errors[] = array(
							'statement' => substr( $single_statement, 0, 200 ) . '...',
							'error'     => $wpdb->last_error,
						);
					} elseif ( is_int( $result ) ) {
						$rows_imported += $result;
					}
				}
			} else {
				// Execute statement as-is (DROP, CREATE, or regular INSERT)
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$result = $wpdb->query( $statement );

				if ( false === $result ) {
					$errors[] = array(
						'statement' => substr( $statement, 0, 200 ) . '...',
						'error'     => $wpdb->last_error,
					);
				} elseif ( preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO/i', $statement ) && is_int( $result ) ) {
					$rows_imported += $result;
				}
			}
		}

		return array(
			'success'       => empty( $errors ),
			'table'         => $short_table_name,
			'rows_imported' => $rows_imported,
			'errors'        => $errors,
		);
	}

	/**
	 * Extract statements for a specific table from all statements
	 *
	 * Returns all DROP TABLE, CREATE TABLE, and INSERT statements for the specified table.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $statements      Array of SQL statements.
	 * @param string $full_table_name Full table name including prefix.
	 * @return array Array of statements for this table.
	 */
	private function extract_table_statements( $statements, $full_table_name ) {
		$table_statements = array();
		$escaped_name     = preg_quote( $full_table_name, '/' );

		foreach ( $statements as $statement ) {
			$statement = trim( $statement );
			if ( empty( $statement ) ) {
				continue;
			}

			// Match DROP TABLE for this table
			if ( preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?' . $escaped_name . '`?/i', $statement ) ) {
				$table_statements[] = $statement;
				continue;
			}

			// Match CREATE TABLE for this table
			if ( preg_match( '/^CREATE\s+TABLE\s+`?' . $escaped_name . '`?[\s(]/i', $statement ) ) {
				$table_statements[] = $statement;
				continue;
			}

			// Match INSERT/INSERT IGNORE/REPLACE INTO for this table.
			if ( preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO\s+`?' . $escaped_name . '`?[\s(]/i', $statement ) ) {
				$table_statements[] = $statement;
				continue;
			}
		}

		return $table_statements;
	}

	/**
	 * Convert a multi-value INSERT statement to single-row INSERT statements
	 *
	 * Parses an INSERT statement with multiple value sets and returns an array
	 * of INSERT statements, each inserting a single row.
	 *
	 * @since 8.7.0
	 *
	 * @param string $statement Multi-value INSERT statement.
	 * @return array Array of single-row INSERT statements.
	 */
	private function convert_to_single_row_inserts( $statement ) {
		// Match the INSERT INTO ... VALUES part
		if ( ! preg_match( '/^((INSERT|REPLACE)\s+(IGNORE\s+)?INTO\s+`?[^`\s(]+`?\s*\([^)]+\)\s*VALUES)\s*/i', $statement, $matches ) ) {
			// Can't parse, return original statement
			return array( $statement );
		}

		$insert_prefix = $matches[1];
		$values_part   = substr( $statement, strlen( $matches[0] ) );

		// Parse individual value sets - they are parentheses-delimited
		$value_sets          = array();
		$current_value_set   = '';
		$in_string           = false;
		$string_char         = '';
		$paren_depth         = 0;
		$length              = strlen( $values_part );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $values_part[ $i ];

			// Handle string context
			if ( ( '"' === $char || "'" === $char ) && ! $this->is_escaped( $values_part, $i ) ) {
				if ( ! $in_string ) {
					$in_string   = true;
					$string_char = $char;
				} elseif ( $char === $string_char ) {
					$in_string = false;
				}
			}

			// Track parentheses (only when not in string)
			if ( ! $in_string ) {
				if ( '(' === $char ) {
					$paren_depth++;
				} elseif ( ')' === $char ) {
					$paren_depth--;
				}
			}

			// Check for value set delimiter (comma at depth 0)
			if ( ',' === $char && ! $in_string && 0 === $paren_depth ) {
				// End of a value set
				$trimmed = trim( $current_value_set );
				if ( ! empty( $trimmed ) ) {
					$value_sets[] = $trimmed;
				}
				$current_value_set = '';
				continue;
			}

			$current_value_set .= $char;
		}

		// Add the last value set
		$trimmed = trim( $current_value_set );
		if ( ! empty( $trimmed ) ) {
			// Remove trailing semicolon if present
			$trimmed = rtrim( $trimmed, ';' );
			$value_sets[] = $trimmed;
		}

		// Create individual INSERT statements
		$single_statements = array();
		foreach ( $value_sets as $value_set ) {
			$single_statements[] = $insert_prefix . "\n" . $value_set;
		}

		return $single_statements;
	}

	/**
	 * Execute a SQL statement, splitting large multi-row INSERT/REPLACE statements into smaller chunks.
	 *
	 * This prevents long-running single queries from blocking progress updates during database import.
	 *
	 * @since 8.7.0
	 *
	 * @param string $statement SQL statement.
	 * @return int|false Affected rows (sum for chunked statements) or false on failure.
	 */
	private function execute_statement_with_chunking( $statement, $chunk_progress_callback = null ) {
		global $wpdb;

		$statement = trim( (string) $statement );
		if ( '' === $statement ) {
			return 0;
		}

		// Only chunk multi-row INSERT/REPLACE statements. Everything else executes as-is.
		if ( ! preg_match( '/^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO\b/i', $statement ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return $wpdb->query( $statement );
		}

		// Statements with ON DUPLICATE KEY UPDATE are not chunked (requires special handling).
		if ( false !== stripos( $statement, ' ON DUPLICATE KEY' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return $wpdb->query( $statement );
		}

		// If there isn't a VALUES list, execute as-is.
		if ( false === stripos( $statement, ' VALUES' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return $wpdb->query( $statement );
		}

		$chunks = $this->split_multi_row_insert_into_chunks( $statement, 200 );
		if ( empty( $chunks ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return $wpdb->query( $statement );
		}

		$total_affected = 0;
		foreach ( $chunks as $sql_chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$res = $wpdb->query( $sql_chunk );
			if ( false === $res ) {
				return false;
			}
			if ( is_int( $res ) ) {
				$total_affected += $res;
			}
			// Keepalive progress callback (cumulative rows for this statement).
			if ( is_callable( $chunk_progress_callback ) ) {
				call_user_func( $chunk_progress_callback, $total_affected );
			}
		}

		return $total_affected;
	}

	/**
	 * Split a multi-row INSERT/REPLACE statement into smaller statements with N rows each.
	 *
	 * Assumes VALUES list uses parentheses groups separated by commas.
	 *
	 * @since 8.7.0
	 *
	 * @param string $statement      Full statement (trailing ';' optional).
	 * @param int    $rows_per_chunk Rows per chunk.
	 * @return string[] Chunked statements.
	 */
	private function split_multi_row_insert_into_chunks( $statement, $rows_per_chunk ) {
		$rows_per_chunk = max( 1, (int) $rows_per_chunk );

		// Normalize trailing semicolon.
		$statement = rtrim( (string) $statement );
		$statement = rtrim( $statement, ';' );

		// Split at the first " VALUES".
		$pos = stripos( $statement, ' VALUES' );
		if ( false === $pos ) {
			return array();
		}

		$head   = substr( $statement, 0, $pos + 7 ); // includes " VALUES"
		$values = trim( substr( $statement, $pos + 7 ) );

		if ( '' === $values ) {
			return array();
		}

		// Split on top-level commas between (...) groups, not inside strings/parentheses.
		$rows       = array();
		$buf        = '';
		$depth      = 0;
		$in_string  = false;
		$string_char = '';
		$len        = strlen( $values );

		for ( $i = 0; $i < $len; $i++ ) {
			$char = $values[ $i ];

			if ( ( "'" === $char || '"' === $char ) && ! $this->is_escaped( $values, $i ) ) {
				if ( ! $in_string ) {
					$in_string   = true;
					$string_char = $char;
				} elseif ( $char === $string_char ) {
					$in_string = false;
				}
			}

			if ( ! $in_string ) {
				if ( '(' === $char ) {
					$depth++;
				} elseif ( ')' === $char && $depth > 0 ) {
					$depth--;
				}

				// Row boundary: comma at top level between (...) groups.
				if ( ',' === $char && 0 === $depth ) {
					$row = trim( $buf );
					if ( '' !== $row ) {
						$rows[] = $row;
					}
					$buf = '';
					continue;
				}
			}

			$buf .= $char;
		}

		$last = trim( $buf );
		if ( '' !== $last ) {
			$rows[] = $last;
		}

		if ( empty( $rows ) ) {
			return array();
		}

		if ( count( $rows ) <= $rows_per_chunk ) {
			return array( $head . ' ' . implode( ',', $rows ) . ';' );
		}

		$chunks = array();
		for ( $offset = 0; $offset < count( $rows ); $offset += $rows_per_chunk ) {
			$slice    = array_slice( $rows, $offset, $rows_per_chunk );
			$chunks[] = $head . ' ' . implode( ',', $slice ) . ';';
		}

		return $chunks;
	}

	/**
	 * Resolve the destination utf8mb4 collation for SQL import remapping.
	 *
	 * Prefer DB_COLLATE, then $wpdb->collate, then a widely supported fallback.
	 *
	 * @since 8.9.1
	 *
	 * @return string Destination collation name (e.g. utf8mb4_unicode_ci).
	 */
	public static function get_target_collate() {
		global $wpdb;

		if ( defined( 'DB_COLLATE' ) && is_string( DB_COLLATE ) && '' !== DB_COLLATE && 0 === stripos( DB_COLLATE, 'utf8mb4_' ) ) {
			return DB_COLLATE;
		}

		if ( isset( $wpdb->collate ) && is_string( $wpdb->collate ) && '' !== $wpdb->collate && 0 === stripos( $wpdb->collate, 'utf8mb4_' ) ) {
			return $wpdb->collate;
		}

		return 'utf8mb4_unicode_ci';
	}

	/**
	 * Remap MySQL 8 utf8mb4_*0900* collations to a destination-compatible collation.
	 *
	 * MySQL 8.0+ defaults to utf8mb4_0900_ai_ci, which MariaDB and MySQL 5.7 reject
	 * with errno 1273 (Unknown collation). Binary 0900 collations map to utf8mb4_bin;
	 * all others map to $target_collate. No rewrite when the found name already matches.
	 *
	 * @since 8.9.1
	 *
	 * @param string $sql            SQL statement or content.
	 * @param string $target_collate Destination collation (utf8mb4_*). Empty uses get_target_collate().
	 * @return array{sql:string,remap_count:int,target:string} Rewritten SQL and remap stats.
	 */
	public static function normalize_mysql8_collations( $sql, $target_collate = '' ) {
		$sql = (string) $sql;

		if ( '' === $target_collate || 0 !== stripos( $target_collate, 'utf8mb4_' ) ) {
			$target_collate = self::get_target_collate();
		}

		$remap_count = 0;
		$rewritten   = preg_replace_callback(
			'/utf8mb4_[a-z0-9_]*0900_[a-z0-9_]+/i',
			static function( $matches ) use ( $target_collate, &$remap_count ) {
				$found = (string) $matches[0];
				$replacement = preg_match( '/_bin$/i', $found ) ? 'utf8mb4_bin' : $target_collate;
				if ( 0 === strcasecmp( $found, $replacement ) ) {
					return $found;
				}
				$remap_count++;
				return $replacement;
			},
			$sql
		);

		if ( ! is_string( $rewritten ) ) {
			$rewritten = $sql;
		}

		return array(
			'sql'         => $rewritten,
			'remap_count' => (int) $remap_count,
			'target'      => $target_collate,
		);
	}

	/**
	 * Convert utf8 charset references to utf8mb4 in CREATE TABLE statements
	 *
	 * This ensures 4-byte UTF-8 characters (emojis, special symbols) can be
	 * stored during restore operations. The conversion is safe because utf8mb4
	 * is fully backward compatible with utf8.
	 *
	 * Also remaps MySQL 8 utf8mb4_*0900* collations to the destination collation.
	 *
	 * @since 8.7.0
	 *
	 * @param string $sql SQL content.
	 * @return string SQL with utf8 converted to utf8mb4 in table definitions.
	 */
	private function convert_charset_to_utf8mb4( $sql ) {
		// Convert CHARSET=utf8 to CHARSET=utf8mb4 (but not already utf8mb4)
		$sql = preg_replace(
			'/CHARSET\s*=\s*utf8([^m]|$)/i',
			'CHARSET=utf8mb4$1',
			$sql
		);

		// Convert CHARACTER SET utf8 to CHARACTER SET utf8mb4
		$sql = preg_replace(
			'/CHARACTER SET utf8([^m]|$)/i',
			'CHARACTER SET utf8mb4$1',
			$sql
		);

		// Convert COLLATE utf8_* to COLLATE utf8mb4_*
		$sql = preg_replace(
			'/COLLATE\s*=?\s*utf8_(\w+)/i',
			'COLLATE=utf8mb4_$1',
			$sql
		);

		// Remap MySQL 8 0900 collations unsupported on MariaDB / MySQL 5.7.
		$normalized                        = self::normalize_mysql8_collations( $sql );
		$this->last_collation_remap_count  = (int) $normalized['remap_count'];
		$this->last_collation_remap_target = (string) $normalized['target'];

		return $normalized['sql'];
	}
}
