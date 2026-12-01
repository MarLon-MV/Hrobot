<?php
/**
 * Site Backup Search and Replace Engine Class
 *
 * Handles search and replace operations in the database with full support
 * for serialized data (WordPress options, widget settings, etc.).
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Search_Replace
 */
class ASENHA_Site_Backup_Search_Replace {

	/**
	 * Tables to exclude from search/replace
	 *
	 * @var array
	 */
	private $excluded_tables = array();

	/**
	 * Batch size for database operations
	 *
	 * @var int
	 */
	private $batch_size = 1000;

	/**
	 * Case sensitive search flag
	 *
	 * @var bool
	 */
	private $case_sensitive = true;

	/**
	 * Dry run mode flag
	 *
	 * @var bool
	 */
	private $dry_run = false;

	/**
	 * Statistics from last operation
	 *
	 * @var array
	 */
	private $stats = array();

	/**
	 * Progress callback function
	 *
	 * @var callable|null
	 */
	private $progress_callback = null;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->reset_stats();
	}

	/**
	 * Reset statistics
	 */
	private function reset_stats() {
		$this->stats = array(
			'tables_processed'  => 0,
			'rows_processed'    => 0,
			'rows_changed'      => 0,
			'cells_changed'     => 0,
			'errors'            => array(),
			'changes_preview'   => array(),
		);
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
	 * Set batch size for processing
	 *
	 * @param int $size Number of rows per batch.
	 */
	public function set_batch_size( $size ) {
		$this->batch_size = max( 100, (int) $size );
	}

	/**
	 * Set case sensitivity
	 *
	 * @param bool $case_sensitive Whether search should be case sensitive.
	 */
	public function set_case_sensitive( $case_sensitive ) {
		$this->case_sensitive = (bool) $case_sensitive;
	}

	/**
	 * Set dry run mode
	 *
	 * @param bool $dry_run Whether to perform a dry run (no actual changes).
	 */
	public function set_dry_run( $dry_run ) {
		$this->dry_run = (bool) $dry_run;
	}

	/**
	 * Set progress callback
	 *
	 * @param callable $callback Callback function receiving (int $current, int $total, string $table).
	 */
	public function set_progress_callback( $callback ) {
		$this->progress_callback = $callback;
	}

	/**
	 * Get statistics from last operation
	 *
	 * @return array Statistics array.
	 */
	public function get_stats() {
		return $this->stats;
	}

	/**
	 * Perform search and replace in the database
	 *
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @param array  $tables  Optional. Specific tables to process (with prefix). Empty for all.
	 * @return array|WP_Error Statistics array on success, WP_Error on failure.
	 */
	public function replace_in_database( $search, $replace, $tables = array() ) {
		global $wpdb;

		$this->reset_stats();

		if ( empty( $search ) ) {
			return new WP_Error( 'empty_search', __( 'Search string cannot be empty.', 'admin-site-enhancements' ) );
		}

		if ( $search === $replace ) {
			return new WP_Error( 'same_strings', __( 'Search and replace strings are identical.', 'admin-site-enhancements' ) );
		}

		// Get tables to process
		if ( empty( $tables ) ) {
			$tables = $this->get_tables_to_process();
		}

		$total_tables = count( $tables );
		$current_table = 0;

		foreach ( $tables as $table ) {
			$current_table++;

			// Call progress callback
			if ( is_callable( $this->progress_callback ) ) {
				call_user_func( $this->progress_callback, $current_table, $total_tables, $table );
			}

			$result = $this->replace_in_table( $table, $search, $replace );

			if ( is_wp_error( $result ) ) {
				$this->stats['errors'][] = array(
					'table'   => $table,
					'message' => $result->get_error_message(),
				);
			}

			$this->stats['tables_processed']++;
		}

		return $this->stats;
	}

	/**
	 * Perform search and replace in a single table
	 *
	 * @param string $table   Table name (with prefix).
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	private function replace_in_table( $table, $search, $replace ) {
		global $wpdb;

		// Get table structure
		$columns = $this->get_table_columns( $table );
		if ( is_wp_error( $columns ) ) {
			return $columns;
		}

		// Get primary key
		$primary_key = $this->get_primary_key( $table );
		if ( empty( $primary_key ) ) {
			// Tables without primary key - try to use first column
			$primary_key = array_keys( $columns )[0] ?? null;
			if ( empty( $primary_key ) ) {
				return new WP_Error( 'no_primary_key', sprintf(
					/* translators: %s: table name */
					__( 'Could not identify key column for table %s.', 'admin-site-enhancements' ),
					$table
				) );
			}
		}

		// Get text-based columns only
		$text_columns = array_filter( $columns, function( $type ) {
			return $this->is_text_column( $type );
		} );

		if ( empty( $text_columns ) ) {
			return true; // No text columns to process
		}

		// Count rows
		$row_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $row_count ) {
			return true; // Empty table
		}

		// Process in batches
		$offset = 0;
		$column_list = '`' . $primary_key . '`, `' . implode( '`, `', array_keys( $text_columns ) ) . '`';

		while ( $offset < $row_count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$column_list} FROM `{$table}` LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$this->batch_size,
					$offset
				),
				ARRAY_A
			);

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$this->stats['rows_processed']++;
				$updates = array();
				$row_changed = false;

				foreach ( array_keys( $text_columns ) as $column ) {
					if ( ! isset( $row[ $column ] ) || null === $row[ $column ] ) {
						continue;
					}

					$original_value = $row[ $column ];
					$new_value = $this->replace_value( $original_value, $search, $replace );

					if ( $new_value !== $original_value ) {
						$updates[ $column ] = $new_value;
						$row_changed = true;
						$this->stats['cells_changed']++;

						// Store preview for dry run
						if ( $this->dry_run && count( $this->stats['changes_preview'] ) < 50 ) {
							$this->stats['changes_preview'][] = array(
								'table'    => $table,
								'column'   => $column,
								'row_id'   => $row[ $primary_key ],
								'old'      => $this->truncate_for_preview( $original_value ),
								'new'      => $this->truncate_for_preview( $new_value ),
							);
						}
					}
				}

				if ( $row_changed ) {
					$this->stats['rows_changed']++;

					// Apply updates unless dry run
					if ( ! $this->dry_run && ! empty( $updates ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->update(
							$table,
							$updates,
							array( $primary_key => $row[ $primary_key ] )
						);
					}
				}
			}

			$offset += $this->batch_size;
		}

		return true;
	}

	/**
	 * Replace value with serialized data support
	 *
	 * @param string $value   Original value.
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @return string Modified value.
	 */
	public function replace_value( $value, $search, $replace ) {
		// Check if value might be serialized
		if ( $this->is_serialized( $value ) ) {
			return $this->replace_in_serialized( $value, $search, $replace );
		}

		// Check if value might be JSON
		if ( $this->is_json( $value ) ) {
			return $this->replace_in_json( $value, $search, $replace );
		}

		// Regular string replacement
		return $this->str_replace( $search, $replace, $value );
	}

	/**
	 * Replace in serialized data
	 *
	 * @param string $data    Serialized data string.
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @return string Modified serialized data.
	 */
	public function replace_in_serialized( $data, $search, $replace ) {
		// Attempt to unserialize
		$unserialized = @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $unserialized && 'b:0;' !== $data ) {
			// Not valid serialized data, treat as string
			return $this->str_replace( $search, $replace, $data );
		}

		// Blobs that unserialize to (or nest anywhere) a
		// __PHP_Incomplete_Class cannot be rebuilt via dynamic property
		// access on PHP 8.1+ - the NUL-prefixed keys PHP uses to store
		// the original class's private/protected properties trigger a
		// fatal "Cannot access property starting with \"\\0\"". Route
		// those rows to a byte-safe string-level rewrite that preserves
		// the serialized envelope while still applying the search/
		// replace to every contained string body.
		if ( $this->contains_incomplete_class( $unserialized ) ) {
			return $this->replace_in_serialized_string_safe( $data, $search, $replace );
		}

		try {
			// Recursively process the unserialized data
			$modified = $this->replace_recursive( $unserialized, $search, $replace );

			// Re-serialize
			return serialize( $modified ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		} catch ( \Throwable $e ) {
			// Defense-in-depth: if anything inside the recursion still
			// raises (e.g. a deeper NUL-keyed object the scanner didn't
			// detect), fall back to the byte-safe string rewrite so the
			// sync doesn't abort on a single row.
			return $this->replace_in_serialized_string_safe( $data, $search, $replace );
		}
	}

	/**
	 * Byte-safe string-level search/replace on a PHP-serialized string.
	 *
	 * Rewrites every `s:N:"..."` string span in the serialized blob by
	 * running search/replace on the string body and recomputing N via
	 * strlen() (byte count, matching PHP's serialize format). Used as
	 * a fallback when the blob contains a __PHP_Incomplete_Class that
	 * we can't safely rebuild via dynamic property assignment on PHP
	 * 8.1+. Leaves non-string markers (a:, O:, i:, d:, b:, N;, etc.)
	 * untouched so the resulting blob remains valid PHP-serialized
	 * data and downstream unserialize() still produces the same shape.
	 *
	 * @param string $data    Serialized data string.
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @return string Modified serialized data, or unchanged original on regex failure.
	 */
	private function replace_in_serialized_string_safe( $data, $search, $replace ) {
		if ( ! is_string( $data ) || '' === $data ) {
			return $data;
		}

		// Non-greedy `.*?` plus the /s flag so string bodies containing
		// newlines, NUL bytes, or other binary content still match.
		$rewritten = preg_replace_callback(
			'/s:(\d+):"(.*?)";/s',
			function ( $matches ) use ( $search, $replace ) {
				$modified = $this->str_replace( $search, $replace, $matches[2] );
				return 's:' . strlen( $modified ) . ':"' . $modified . '";';
			},
			$data
		);

		// preg_replace_callback() returns null on regex engine failure
		// (PCRE backtrack / recursion limits). Preserve the original
		// blob rather than corrupting the row.
		return ( null === $rewritten ) ? $data : $rewritten;
	}

	/**
	 * Recursively determine whether an unserialized payload contains
	 * (or is) a __PHP_Incomplete_Class instance anywhere in its tree.
	 *
	 * Scanning with a depth cap avoids pathologically deep structures
	 * stalling the worker; the try/catch in replace_in_serialized()
	 * still backstops any NUL-key fatal that slips past this scan.
	 *
	 * @param mixed $value     Value to scan.
	 * @param int   $depth     Current recursion depth (internal).
	 * @return bool True on the first __PHP_Incomplete_Class hit.
	 */
	private function contains_incomplete_class( $value, $depth = 0 ) {
		if ( $depth > 50 ) {
			return false;
		}

		if ( $value instanceof \__PHP_Incomplete_Class ) {
			return true;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( $this->contains_incomplete_class( $item, $depth + 1 ) ) {
					return true;
				}
			}
			return false;
		}

		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $item ) {
				if ( $this->contains_incomplete_class( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Replace in JSON data
	 *
	 * @param string $data    JSON data string.
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @return string Modified JSON data.
	 */
	public function replace_in_json( $data, $search, $replace ) {
		$decoded = json_decode( $data, true );

		if ( null === $decoded && 'null' !== strtolower( trim( $data ) ) ) {
			// Not valid JSON, treat as string
			return $this->str_replace( $search, $replace, $data );
		}

		// Recursively process the decoded data
		$modified = $this->replace_recursive( $decoded, $search, $replace );

		// Re-encode with same flags
		$flags = JSON_UNESCAPED_SLASHES;
		if ( strpos( $data, '\\u' ) === false ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}

		return wp_json_encode( $modified, $flags );
	}

	/**
	 * Recursively replace in arrays and objects
	 *
	 * @param mixed  $data    Data to process.
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @return mixed Modified data.
	 */
	private function replace_recursive( $data, $search, $replace ) {
		if ( is_string( $data ) ) {
			// Check for nested serialization
			if ( $this->is_serialized( $data ) ) {
				return $this->replace_in_serialized( $data, $search, $replace );
			}

			// Check for nested JSON
			if ( $this->is_json( $data ) ) {
				return $this->replace_in_json( $data, $search, $replace );
			}

			// Regular string replacement
			return $this->str_replace( $search, $replace, $data );
		}

		if ( is_array( $data ) ) {
			$result = array();
			foreach ( $data as $key => $value ) {
				// Also replace in keys if they're strings
				$new_key = is_string( $key ) ? $this->str_replace( $search, $replace, $key ) : $key;
				$result[ $new_key ] = $this->replace_recursive( $value, $search, $replace );
			}
			return $result;
		}

		if ( is_object( $data ) ) {
			// Objects unserialized from classes that aren't loaded at sync
			// time come back as __PHP_Incomplete_Class. Its property bag
			// exposes the ORIGINAL class's private/protected property
			// names still wrapped in their PHP-serialization prefixes
			// ("\0ClassName\0prop" / "\0*\0prop"), and dynamic property
			// assignment with those keys is a fatal Error on PHP 8.1+.
			// Leave such objects untouched here; replace_in_serialized()
			// detects them upfront and routes to the byte-safe string-
			// level rewrite instead.
			if ( $data instanceof \__PHP_Incomplete_Class ) {
				return $data;
			}

			$vars = get_object_vars( $data );

			// Defense-in-depth: any object whose property bag leaks a
			// NUL-prefixed key is also unsafe to rebuild via dynamic
			// assignment on PHP 8.1+, even if it isn't formally flagged
			// as __PHP_Incomplete_Class.
			foreach ( $vars as $var_key => $unused_value ) {
				if ( is_string( $var_key ) && 0 === strncmp( $var_key, "\0", 1 ) ) {
					return $data;
				}
			}

			$result = new stdClass();
			foreach ( $vars as $key => $value ) {
				$new_key = is_string( $key ) ? $this->str_replace( $search, $replace, $key ) : $key;
				$result->$new_key = $this->replace_recursive( $value, $search, $replace );
			}
			return $result;
		}

		// Non-string scalar values (int, float, bool, null) - return as-is
		return $data;
	}

	/**
	 * Perform string replacement with case sensitivity option
	 *
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @param string $subject String to search in.
	 * @return string Modified string.
	 */
	private function str_replace( $search, $replace, $subject ) {
		if ( $this->case_sensitive ) {
			return str_replace( $search, $replace, $subject );
		}

		return str_ireplace( $search, $replace, $subject );
	}

	/**
	 * Check if a value is serialized
	 *
	 * @param string $data Value to check.
	 * @return bool True if serialized.
	 */
	private function is_serialized( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}

		$data = trim( $data );

		if ( empty( $data ) ) {
			return false;
		}

		// Check for serialized patterns
		if ( 'N;' === $data ) {
			return true;
		}

		if ( preg_match( '/^[aOsbi]:[0-9]+/', $data ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Check if a value is JSON
	 *
	 * @param string $data Value to check.
	 * @return bool True if JSON.
	 */
	private function is_json( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}

		$data = trim( $data );

		if ( empty( $data ) ) {
			return false;
		}

		// Quick check for JSON-like structure
		$first_char = $data[0];
		$last_char = $data[ strlen( $data ) - 1 ];

		if ( ( '{' === $first_char && '}' === $last_char ) || ( '[' === $first_char && ']' === $last_char ) ) {
			json_decode( $data );
			return ( json_last_error() === JSON_ERROR_NONE );
		}

		return false;
	}

	/**
	 * Check if column type is text-based
	 *
	 * @param string $type Column type.
	 * @return bool True if text-based column.
	 */
	private function is_text_column( $type ) {
		$type = strtolower( $type );

		$text_types = array(
			'char',
			'varchar',
			'text',
			'tinytext',
			'mediumtext',
			'longtext',
			'blob',
			'tinyblob',
			'mediumblob',
			'longblob',
			'enum',
			'set',
		);

		foreach ( $text_types as $text_type ) {
			if ( strpos( $type, $text_type ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get all tables with WordPress prefix
	 *
	 * @return array Array of table names.
	 */
	private function get_tables_to_process() {
		global $wpdb;

		$tables = $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Filter out excluded tables
		$result = array();
		foreach ( $tables as $table ) {
			$table_name = str_replace( $wpdb->prefix, '', $table );
			if ( ! in_array( $table_name, $this->excluded_tables, true ) ) {
				$result[] = $table;
			}
		}

		return $result;
	}

	/**
	 * Get table columns with types
	 *
	 * @param string $table Table name.
	 * @return array|WP_Error Array of column => type, or WP_Error on failure.
	 */
	private function get_table_columns( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A );

		if ( empty( $columns ) ) {
			return new WP_Error( 'no_columns', sprintf(
				/* translators: %s: table name */
				__( 'Could not get columns for table %s.', 'admin-site-enhancements' ),
				$table
			) );
		}

		$result = array();
		foreach ( $columns as $column ) {
			$result[ $column['Field'] ] = $column['Type'];
		}

		return $result;
	}

	/**
	 * Get primary key column for a table
	 *
	 * @param string $table Table name.
	 * @return string|null Primary key column name, or null if not found.
	 */
	private function get_primary_key( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$keys = $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A );

		if ( ! empty( $keys ) ) {
			return $keys[0]['Column_name'];
		}

		return null;
	}

	/**
	 * Truncate value for preview display
	 *
	 * @param string $value Value to truncate.
	 * @param int    $length Maximum length.
	 * @return string Truncated value.
	 */
	private function truncate_for_preview( $value, $length = 100 ) {
		if ( strlen( $value ) <= $length ) {
			return $value;
		}

		return substr( $value, 0, $length ) . '...';
	}

	/**
	 * Get a preview of changes that would be made
	 *
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @param int    $limit   Maximum number of preview items.
	 * @return array|WP_Error Preview array or WP_Error on failure.
	 */
	public function get_replacement_preview( $search, $replace, $limit = 50 ) {
		$this->set_dry_run( true );
		$result = $this->replace_in_database( $search, $replace );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'total_rows_changed' => $this->stats['rows_changed'],
			'total_cells_changed' => $this->stats['cells_changed'],
			'preview' => array_slice( $this->stats['changes_preview'], 0, $limit ),
		);
	}

	/**
	 * Replace URLs in the database
	 *
	 * Convenience method for URL replacement during migration.
	 *
	 * @param string $old_url Old site URL.
	 * @param string $new_url New site URL.
	 * @return array|WP_Error Statistics array on success, WP_Error on failure.
	 */
	public function replace_urls( $old_url, $new_url ) {
		// Normalize URLs (remove trailing slashes)
		$old_url = untrailingslashit( $old_url );
		$new_url = untrailingslashit( $new_url );

		// Store combined stats
		$combined_stats = array(
			'tables_processed' => 0,
			'rows_processed'   => 0,
			'rows_changed'     => 0,
			'cells_changed'    => 0,
			'errors'           => array(),
		);

		// Replace variations of the URL
		$replacements = array(
			// Standard URL
			$old_url => $new_url,
			// URL-encoded version
			rawurlencode( $old_url ) => rawurlencode( $new_url ),
			// JSON-escaped version (backslashes)
			str_replace( '/', '\\/', $old_url ) => str_replace( '/', '\\/', $new_url ),
		);

		// Also handle protocol variations
		$old_parsed = wp_parse_url( $old_url );
		$new_parsed = wp_parse_url( $new_url );

		if ( isset( $old_parsed['scheme'] ) && isset( $new_parsed['scheme'] ) ) {
			// Add protocol-relative version
			$old_relative = '//' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
			$new_relative = '//' . $new_parsed['host'] . ( isset( $new_parsed['path'] ) ? $new_parsed['path'] : '' );
			$replacements[ $old_relative ] = $new_relative;

			// Add opposite protocol version
			$old_opposite = ( 'https' === $old_parsed['scheme'] ? 'http' : 'https' ) . '://' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
			$replacements[ $old_opposite ] = $new_url;
		}

		foreach ( $replacements as $search => $replace ) {
			if ( $search === $replace ) {
				continue;
			}

			$result = $this->replace_in_database( $search, $replace );

			if ( is_wp_error( $result ) ) {
				$combined_stats['errors'][] = $result->get_error_message();
				continue;
			}

			// Accumulate stats
			$combined_stats['tables_processed'] = max( $combined_stats['tables_processed'], $this->stats['tables_processed'] );
			$combined_stats['rows_processed'] += $this->stats['rows_processed'];
			$combined_stats['rows_changed'] += $this->stats['rows_changed'];
			$combined_stats['cells_changed'] += $this->stats['cells_changed'];
			$combined_stats['errors'] = array_merge( $combined_stats['errors'], $this->stats['errors'] );
		}

		return $combined_stats;
	}

	/**
	 * Replace paths in the database
	 *
	 * Convenience method for path replacement during migration.
	 *
	 * @param string $old_path Old file path.
	 * @param string $new_path New file path.
	 * @return array|WP_Error Statistics array on success, WP_Error on failure.
	 */
	public function replace_paths( $old_path, $new_path ) {
		// Normalize paths
		$old_path = wp_normalize_path( untrailingslashit( $old_path ) );
		$new_path = wp_normalize_path( untrailingslashit( $new_path ) );

		return $this->replace_in_database( $old_path, $new_path );
	}

	/**
	 * Replace URLs and paths in an SQL file
	 *
	 * Performs search/replace on an SQL file before import, properly handling
	 * serialized data by updating string length prefixes.
	 *
	 * @since 8.7.0
	 *
	 * @param string $sql_file Path to the SQL file.
	 * @param string $old_url  Old site URL.
	 * @param string $new_url  New site URL.
	 * @param string $old_path Optional. Old file path (ABSPATH).
	 * @param string $new_path Optional. New file path (ABSPATH).
	 * @return array|WP_Error Statistics array on success, WP_Error on failure.
	 */
	public function replace_in_sql_file( $sql_file, $old_url, $new_url, $old_path = '', $new_path = '' ) {
		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error( 'file_not_found', __( 'SQL file not found.', 'admin-site-enhancements' ) );
		}

		// Read the SQL file
		$sql_content = file_get_contents( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $sql_content ) {
			return new WP_Error( 'file_read_failed', __( 'Failed to read SQL file.', 'admin-site-enhancements' ) );
		}

		$stats = array(
			'url_replacements'  => 0,
			'path_replacements' => 0,
			'serialized_fixes'  => 0,
			'errors'            => array(),
		);

		// Normalize URLs
		$old_url = untrailingslashit( $old_url );
		$new_url = untrailingslashit( $new_url );

		// Build URL replacement pairs
		$url_replacements = array();

		if ( ! empty( $old_url ) && ! empty( $new_url ) && $old_url !== $new_url ) {
			// Standard URL
			$url_replacements[ $old_url ] = $new_url;

			// URL-encoded version
			$url_replacements[ rawurlencode( $old_url ) ] = rawurlencode( $new_url );

			// JSON-escaped version (forward slashes escaped)
			$url_replacements[ str_replace( '/', '\\/', $old_url ) ] = str_replace( '/', '\\/', $new_url );

			// Handle protocol variations
			$old_parsed = wp_parse_url( $old_url );
			$new_parsed = wp_parse_url( $new_url );

			if ( isset( $old_parsed['scheme'] ) && isset( $new_parsed['scheme'] ) && isset( $old_parsed['host'] ) && isset( $new_parsed['host'] ) ) {
				// Protocol-relative version
				$old_relative = '//' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
				$new_relative = '//' . $new_parsed['host'] . ( isset( $new_parsed['path'] ) ? $new_parsed['path'] : '' );
				$url_replacements[ $old_relative ] = $new_relative;

				// Opposite protocol version
				$old_opposite = ( 'https' === $old_parsed['scheme'] ? 'http' : 'https' ) . '://' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
				$url_replacements[ $old_opposite ] = $new_url;
			}
		}

		// Build path replacement pairs
		$path_replacements = array();

		if ( ! empty( $old_path ) && ! empty( $new_path ) && $old_path !== $new_path ) {
			$old_path = wp_normalize_path( untrailingslashit( $old_path ) );
			$new_path = wp_normalize_path( untrailingslashit( $new_path ) );

			$path_replacements[ $old_path ] = $new_path;

			// Also handle Windows-style paths that might be in the SQL
			$path_replacements[ str_replace( '/', '\\', $old_path ) ] = str_replace( '/', '\\', $new_path );
		}

		// Perform replacements with serialized string length fixing
		foreach ( $url_replacements as $search => $replace ) {
			if ( $search === $replace ) {
				continue;
			}

			$count = 0;
			$sql_content = $this->replace_in_sql_content( $sql_content, $search, $replace, $count );
			$stats['url_replacements'] += $count;
		}

		foreach ( $path_replacements as $search => $replace ) {
			if ( $search === $replace ) {
				continue;
			}

			$count = 0;
			$sql_content = $this->replace_in_sql_content( $sql_content, $search, $replace, $count );
			$stats['path_replacements'] += $count;
		}

		// Fix serialized string lengths throughout the SQL
		$sql_content = $this->fix_serialized_lengths_in_sql( $sql_content, $stats );

		// Write the modified SQL back to the file
		$result = file_put_contents( $sql_file, $sql_content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false === $result ) {
			return new WP_Error( 'file_write_failed', __( 'Failed to write modified SQL file.', 'admin-site-enhancements' ) );
		}

		return $stats;
	}

	/**
	 * Replace string in SQL content
	 *
	 * @param string $content SQL content.
	 * @param string $search  String to search for.
	 * @param string $replace String to replace with.
	 * @param int    $count   Reference to count of replacements made.
	 * @return string Modified SQL content.
	 */
	private function replace_in_sql_content( $content, $search, $replace, &$count ) {
		$count = 0;
		$content = str_replace( $search, $replace, $content, $count );
		return $content;
	}

	/**
	 * Fix serialized string lengths in SQL content
	 *
	 * After performing search/replace, serialized strings may have incorrect
	 * length prefixes. This method scans for serialized string patterns and
	 * fixes the length values.
	 *
	 * @param string $sql_content SQL content to fix.
	 * @param array  $stats       Reference to statistics array.
	 * @return string Fixed SQL content.
	 */
	private function fix_serialized_lengths_in_sql( $sql_content, &$stats ) {
		// Pattern to match serialized strings: s:NUMBER:"STRING";
		// In exported SQL, the delimiter quotes are typically escaped by MySQL escaping: s:NUMBER:\"STRING\";
		// This pattern supports both forms by allowing an optional backslash before the delimiter quotes.
		// IMPORTANT: Uses lazy *? quantifier (not greedy *) to prevent overshooting across adjacent
		// serialized entries. With greedy *, the pattern consumes \" as content (via \\.) and spans
		// multiple entries into one match, actively corrupting the serialized data.
		$pattern = '/s:(\d+):(\\\\?)"((?:[^"\\\\]|\\\\.)*?)\2";/';

		$fixed_content = preg_replace_callback(
			$pattern,
			function ( $matches ) use ( &$stats ) {
				$declared_length = (int) $matches[1];
				$quote_escape    = (string) $matches[2]; // '' or '\'.
				$string_value    = (string) $matches[3];

				// Compute the actual byte length after MySQL string-literal unescaping.
				// Export uses $wpdb->_real_escape(), which turns control characters into sequences like \n, \r, \t, \Z.
				// The serialized length must match the bytes that will be stored after SQL import.
				$unescaped     = $this->mysql_unescape_for_serialized_length( $string_value );
				$actual_length = strlen( $unescaped );

				if ( $declared_length !== $actual_length ) {
					$stats['serialized_fixes']++;
					return 's:' . $actual_length . ':' . $quote_escape . '"' . $string_value . $quote_escape . '";';
				}

				return $matches[0];
			},
			$sql_content
		);

		// Handle case where preg_replace_callback returns null on error.
		if ( null === $fixed_content ) {
			if ( ! isset( $stats['serialized_pcre_errors'] ) ) {
				$stats['serialized_pcre_errors'] = 0;
			}
			$stats['serialized_pcre_errors']++;
			return $sql_content;
		}

		return $fixed_content;
	}

	/**
	 * Unescape a MySQL string-literal fragment for serialized length calculations.
	 *
	 * The SQL exporter uses `$wpdb->_real_escape()` which behaves like `mysqli_real_escape_string()`.
	 * That escaping converts some characters into backslash sequences (e.g. newline -> `\n`,
	 * carriage return -> `\r`, tab -> `\t`, Ctrl+Z -> `\Z`, NUL -> `\0`) and escapes quotes/backslashes.
	 *
	 * When we compute `s:<len>:` values for PHP serialized strings embedded in the SQL file,
	 * we must measure the byte length *after* MySQL has interpreted those backslash escapes.
	 *
	 * @since 8.7.0
	 *
	 * @param string $value MySQL-escaped string fragment.
	 * @return string Unescaped string.
	 */
	private function mysql_unescape_for_serialized_length( $value ) {
		if ( ! is_string( $value ) || false === strpos( $value, '\\' ) ) {
			return (string) $value;
		}

		$result = '';
		$length = strlen( $value );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $value[ $i ];

			if ( '\\' !== $char || $i + 1 >= $length ) {
				$result .= $char;
				continue;
			}

			$i++;
			$next = $value[ $i ];

			switch ( $next ) {
				case '0':
					$result .= "\0";
					break;

				case 'b':
					$result .= "\x08";
					break;

				case 'n':
					$result .= "\n";
					break;

				case 'r':
					$result .= "\r";
					break;

				case 't':
					$result .= "\t";
					break;

				case 'Z':
					$result .= chr( 26 );
					break;

				case '\\':
				case "'":
				case '"':
					// Common MySQL escapes.
					$result .= $next;
					break;

				default:
					// MySQL treats backslash as an escape for the next character; for unknown escapes, it drops the backslash.
					$result .= $next;
					break;
			}
		}

		return $result;
	}

	/**
	 * Replace URLs and paths in an SQL file using streaming
	 *
	 * Processes the SQL file line-by-line to avoid memory exhaustion with large files.
	 * This is the recommended method for SQL files larger than 50 MB.
	 *
	 * @since 8.7.0
	 *
	 * @param string        $sql_file          Path to the SQL file.
	 * @param string        $old_url           Old site URL.
	 * @param string        $new_url           New site URL.
	 * @param string        $old_path          Optional. Old file path (ABSPATH).
	 * @param string        $new_path          Optional. New file path (ABSPATH).
	 * @param callable|null $progress_callback Optional. Callback receiving (int $bytes_processed, int $total_bytes).
	 * @return array|WP_Error Statistics array on success, WP_Error on failure.
	 */
	public function replace_in_sql_file_streaming( $sql_file, $old_url, $new_url, $old_path = '', $new_path = '', $progress_callback = null ) {
		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error( 'file_not_found', __( 'SQL file not found.', 'admin-site-enhancements' ) );
		}

		// Get file size for progress tracking
		clearstatcache( true, $sql_file );
		$file_size = (int) filesize( $sql_file );

		if ( 0 === $file_size ) {
			return new WP_Error( 'empty_file', __( 'SQL file is empty.', 'admin-site-enhancements' ) );
		}

		$stats = array(
			'url_replacements'  => 0,
			'path_replacements' => 0,
			'serialized_fixes'  => 0,
			'bytes_processed'   => 0,
			'errors'            => array(),
		);

		// Build all replacement pairs upfront
		$replacements = $this->build_all_replacement_pairs( $old_url, $new_url, $old_path, $new_path );

		if ( empty( $replacements['url'] ) && empty( $replacements['path'] ) ) {
			// Nothing to replace
			return $stats;
		}

		// Open source file for reading
		$handle_in = fopen( $sql_file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle_in ) {
			return new WP_Error( 'file_open_failed', __( 'Failed to open SQL file for reading.', 'admin-site-enhancements' ) );
		}

		// Create temporary file for writing
		$temp_file = $sql_file . '.tmp.' . wp_generate_password( 8, false, false );
		$handle_out = fopen( $temp_file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle_out ) {
			fclose( $handle_in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'temp_file_failed', __( 'Failed to create temporary file for writing.', 'admin-site-enhancements' ) );
		}

		// Progress tracking
		$bytes_processed = 0;
		$last_progress_update = 0;
		$progress_interval = max( 1048576, (int) ( $file_size / 100 ) ); // Update every 1MB or 1%

		// Process file line by line
		while ( ( $line = fgets( $handle_in ) ) !== false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$line_length = strlen( $line );
			$bytes_processed += $line_length;
			$line_had_replacements = false;

			// Perform URL replacements
			foreach ( $replacements['url'] as $search => $replace ) {
				$count = 0;
				$line = str_replace( $search, $replace, $line, $count );
				$stats['url_replacements'] += $count;
				if ( $count > 0 ) {
					$line_had_replacements = true;
				}
			}

			// Perform path replacements
			foreach ( $replacements['path'] as $search => $replace ) {
				$count = 0;
				$line = str_replace( $search, $replace, $line, $count );
				$stats['path_replacements'] += $count;
				if ( $count > 0 ) {
					$line_had_replacements = true;
				}
			}

			// Fix serialized string lengths in this line
			// Only process lines that look like they might contain serialized data
			// and that actually had URL/path replacements. Length prefixes are only invalidated by replacements.
			if ( $line_had_replacements && false !== strpos( $line, 's:' ) ) {
				$line = $this->fix_serialized_lengths_in_line( $line, $stats );
			}

			// Write processed line
			$write_result = fwrite( $handle_out, $line ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === $write_result ) {
				fclose( $handle_in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle_out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $temp_file );
				return new WP_Error( 'write_failed', __( 'Failed to write to temporary file.', 'admin-site-enhancements' ) );
			}

			// Progress callback (throttled to avoid excessive calls)
			if ( is_callable( $progress_callback ) && ( $bytes_processed - $last_progress_update ) >= $progress_interval ) {
				call_user_func( $progress_callback, $bytes_processed, $file_size );
				$last_progress_update = $bytes_processed;
			}
		}

		// Close file handles
		fclose( $handle_in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle_out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// Atomic rename: replace original with processed file
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$rename_result = rename( $temp_file, $sql_file );
		if ( false === $rename_result ) {
			// Fallback: try copy then delete
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			$copy_result = copy( $temp_file, $sql_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_file );

			if ( false === $copy_result ) {
				return new WP_Error( 'rename_failed', __( 'Failed to replace original SQL file with processed version.', 'admin-site-enhancements' ) );
			}
		}

		$stats['bytes_processed'] = $bytes_processed;

		// Final progress callback
		if ( is_callable( $progress_callback ) ) {
			call_user_func( $progress_callback, $file_size, $file_size );
		}

		return $stats;
	}

	/**
	 * Build all URL and path replacement pairs
	 *
	 * Creates arrays of search => replace pairs for URLs and paths,
	 * including all variations (encoded, escaped, protocol-relative, etc.).
	 *
	 * @since 8.7.0
	 *
	 * @param string $old_url  Old site URL.
	 * @param string $new_url  New site URL.
	 * @param string $old_path Old file path.
	 * @param string $new_path New file path.
	 * @return array Array with 'url' and 'path' keys containing replacement pairs.
	 */
	private function build_all_replacement_pairs( $old_url, $new_url, $old_path, $new_path ) {
		$result = array(
			'url'  => array(),
			'path' => array(),
		);

		// Build URL replacement pairs
		$old_url = untrailingslashit( $old_url );
		$new_url = untrailingslashit( $new_url );

		if ( ! empty( $old_url ) && ! empty( $new_url ) && $old_url !== $new_url ) {
			// Standard URL
			$result['url'][ $old_url ] = $new_url;

			// URL-encoded version
			$result['url'][ rawurlencode( $old_url ) ] = rawurlencode( $new_url );

			// JSON-escaped version (forward slashes escaped)
			$result['url'][ str_replace( '/', '\\/', $old_url ) ] = str_replace( '/', '\\/', $new_url );

			// Double-escaped JSON version (for nested JSON in serialized data)
			$result['url'][ str_replace( '/', '\\\\/', $old_url ) ] = str_replace( '/', '\\\\/', $new_url );

			// Handle protocol variations
			$old_parsed = wp_parse_url( $old_url );
			$new_parsed = wp_parse_url( $new_url );

			if ( isset( $old_parsed['scheme'], $new_parsed['scheme'], $old_parsed['host'], $new_parsed['host'] ) ) {
				// Protocol-relative version
				$old_relative = '//' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
				$new_relative = '//' . $new_parsed['host'] . ( isset( $new_parsed['path'] ) ? $new_parsed['path'] : '' );
				$result['url'][ $old_relative ] = $new_relative;

				// JSON-escaped protocol-relative
				$result['url'][ str_replace( '/', '\\/', $old_relative ) ] = str_replace( '/', '\\/', $new_relative );

				// Opposite protocol version
				$old_opposite = ( 'https' === $old_parsed['scheme'] ? 'http' : 'https' ) . '://' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
				$result['url'][ $old_opposite ] = $new_url;

				// JSON-escaped opposite protocol
				$result['url'][ str_replace( '/', '\\/', $old_opposite ) ] = str_replace( '/', '\\/', $new_url );
			}
		}

		// Build path replacement pairs
		if ( ! empty( $old_path ) && ! empty( $new_path ) && $old_path !== $new_path ) {
			$old_path = wp_normalize_path( untrailingslashit( $old_path ) );
			$new_path = wp_normalize_path( untrailingslashit( $new_path ) );

			$result['path'][ $old_path ] = $new_path;

			// JSON-escaped paths
			$result['path'][ str_replace( '/', '\\/', $old_path ) ] = str_replace( '/', '\\/', $new_path );

			// Double-escaped paths (for nested JSON)
			$result['path'][ str_replace( '/', '\\\\/', $old_path ) ] = str_replace( '/', '\\\\/', $new_path );

			// Windows-style paths that might be in the SQL
			$result['path'][ str_replace( '/', '\\', $old_path ) ] = str_replace( '/', '\\', $new_path );

			// Escaped Windows-style paths
			$result['path'][ str_replace( '/', '\\\\', $old_path ) ] = str_replace( '/', '\\\\', $new_path );
		}

		return $result;
	}

	/**
	 * Fix serialized string lengths in a single line
	 *
	 * Scans a line for serialized string patterns (s:NUMBER:"STRING";) and
	 * fixes incorrect length values that result from search/replace.
	 *
	 * @since 8.7.0
	 *
	 * @param string $line  Line to process.
	 * @param array  $stats Reference to statistics array.
	 * @return string Line with fixed serialized lengths.
	 */
	private function fix_serialized_lengths_in_line( $line, &$stats ) {
		// Primary: use the iterative length-aware parser. It walks the serialized format
		// using declared s:N: lengths to find exact string boundaries, making it immune
		// to the \" delimiter ambiguity that plagues regex approaches in SQL-escaped data.
		return $this->fix_serialized_lengths_iterative( $line, $stats );
	}

	/**
	 * Fix serialized string lengths using a regex-based approach (fallback).
	 *
	 * Uses a lazy-quantifier regex to match s:NUMBER:"STRING"; patterns.
	 * The lazy *? quantifier is critical -- greedy * would overshoot across adjacent
	 * SQL-escaped serialized entries because \" is ambiguous (both content and delimiter).
	 *
	 * This method is kept as a reference and potential fallback. The iterative parser
	 * in fix_serialized_lengths_iterative() is the primary/preferred approach.
	 *
	 * @since 8.7.0
	 *
	 * @param string $line  Line to process.
	 * @param array  $stats Reference to statistics array.
	 * @return string Line with fixed serialized lengths.
	 */
	private function fix_serialized_lengths_in_line_regex( $line, &$stats ) {
		// IMPORTANT: Uses lazy *? quantifier (not greedy *) to prevent overshooting across adjacent
		// serialized entries. With greedy *, the pattern consumes \" as content (via \\.) and spans
		// multiple entries into one match, actively corrupting the serialized data.
		$pattern = '/s:(\d+):(\\\\?)"((?:[^"\\\\]|\\\\.)*?)\2";/';

		$fixed_line = preg_replace_callback(
			$pattern,
			function ( $matches ) use ( &$stats ) {
				$declared_length = (int) $matches[1];
				$quote_escape    = (string) $matches[2]; // '' or '\'.
				$string_value    = (string) $matches[3];

				// Compute the actual byte length after MySQL string-literal unescaping.
				$unescaped     = $this->mysql_unescape_for_serialized_length( $string_value );
				$actual_length = strlen( $unescaped );

				if ( $declared_length !== $actual_length ) {
					$stats['serialized_fixes']++;
					return 's:' . $actual_length . ':' . $quote_escape . '"' . $string_value . $quote_escape . '";';
				}

				return $matches[0];
			},
			$line
		);

		// Handle case where preg_replace_callback returns null on error.
		if ( null === $fixed_line ) {
			if ( ! isset( $stats['serialized_pcre_errors'] ) ) {
				$stats['serialized_pcre_errors'] = 0;
			}
			$stats['serialized_pcre_errors']++;
			return $line;
		}

		return $fixed_line;
	}

	/**
	 * Fix serialized string lengths using an iterative length-aware parser.
	 *
	 * Walks the line scanning for `s:N:\"...\";` (or `s:N:"...";`) patterns and uses
	 * the declared byte length N to find exact string boundaries. After locating each
	 * serialized string entry, it recomputes the correct byte length after MySQL
	 * unescaping and patches the `s:N:` prefix if it differs.
	 *
	 * This approach is fundamentally immune to the `\"` delimiter ambiguity that breaks
	 * regex-based fixers: in SQL-escaped serialized data, `\"` appears both as content
	 * within strings AND as the structural closing delimiter. A regex cannot distinguish
	 * between these two uses, but this parser does not need to — it uses the declared
	 * length to count bytes and find the exact end position.
	 *
	 * IMPORTANT: The declared length N may be stale (wrong) after URL/path search-replace
	 * changed string contents. The parser cannot blindly trust N to find the end. Instead,
	 * it scans forward from the opening quote looking for the closing delimiter pattern
	 * (`\";` or `";` depending on SQL-escape mode), and at each candidate position it
	 * verifies structural consistency with the surrounding serialized data.
	 *
	 * @since 8.7.0
	 *
	 * @param string $line  SQL line to process.
	 * @param array  $stats Reference to statistics array.
	 * @return string Line with fixed serialized string lengths.
	 */
	private function fix_serialized_lengths_iterative( $line, &$stats ) {
		$len = strlen( $line );
		if ( $len < 6 ) { // Minimum: s:0:"";
			return $line;
		}

		$result = '';
		$pos    = 0;

		while ( $pos < $len ) {
			// Scan for next 's:' that could start a serialized string token.
			$s_pos = strpos( $line, 's:', $pos );
			if ( false === $s_pos ) {
				// No more candidates. Copy remainder and stop.
				$result .= substr( $line, $pos );
				break;
			}

			// Copy everything before this 's:' to the result unchanged.
			if ( $s_pos > $pos ) {
				$result .= substr( $line, $pos, $s_pos - $pos );
			}

			// --- Try to parse a valid s:NUMBER:\"...\"; or s:NUMBER:"..."; token ---

			// Extract digit sequence after 's:'.
			$digit_start = $s_pos + 2;
			$digit_end   = $digit_start;
			while ( $digit_end < $len && $digit_end - $digit_start < 10 && ctype_digit( $line[ $digit_end ] ) ) {
				$digit_end++;
			}

			// Must have at least one digit followed by ':'.
			if ( $digit_end === $digit_start || $digit_end >= $len || ':' !== $line[ $digit_end ] ) {
				// Not a valid s:N: pattern. Copy 's' and advance past it.
				$result .= 's';
				$pos = $s_pos + 1;
				continue;
			}

			$declared   = (int) substr( $line, $digit_start, $digit_end - $digit_start );
			$colon2_pos = $digit_end; // position of the second ':'

			// After the second colon, expect an optional backslash then a double-quote.
			$cursor    = $colon2_pos + 1;
			$quote_esc = '';
			if ( $cursor < $len && '\\' === $line[ $cursor ] ) {
				$quote_esc = '\\';
				$cursor++;
			}
			if ( $cursor >= $len || '"' !== $line[ $cursor ] ) {
				// Not followed by \" or " — not a serialized string. Copy 's' and advance.
				$result .= 's';
				$pos = $s_pos + 1;
				continue;
			}

			// $cursor now points to the opening double-quote.
			$content_start = $cursor + 1;

			// Determine the closing delimiter pattern we are looking for.
			// In SQL-escaped mode (quote_esc = '\'):  the closing is  \"  ;
			// In unescaped mode  (quote_esc = ''):    the closing is  "   ;
			$close_delim = $quote_esc . '";';

			// Scan forward from content_start looking for the closing delimiter.
			// We try each candidate position (nearest first) and verify that the
			// content between the opening and closing quotes has the right structure.
			$scan       = $content_start;
			$found_end  = false;
			$content_end = 0; // position of the char just before the closing delimiter

			while ( $scan < $len ) {
				// Find the next occurrence of the closing delimiter.
				$candidate = strpos( $line, $close_delim, $scan );
				if ( false === $candidate ) {
					// No closing delimiter found. This is not a valid serialized string.
					break;
				}

				// In SQL-escaped mode, the closing delimiter is \"; which starts with \.
				// We must ensure this \ is not itself escaped (i.e., preceded by another \
				// forming \\). Count consecutive backslashes before the candidate.
				if ( '' !== $quote_esc ) {
					$bs_count = 0;
					$bs_check = $candidate - 1;
					while ( $bs_check >= $content_start && '\\' === $line[ $bs_check ] ) {
						$bs_count++;
						$bs_check--;
					}
					// The candidate's leading \ is part of the closing delimiter only if
					// there is an EVEN number of backslashes before it (meaning the preceding
					// backslashes pair off as \\ escapes, leaving this one unescaped).
					if ( $bs_count % 2 !== 0 ) {
						// The \ at $candidate is escaped (preceded by an odd number of \).
						// Skip past this candidate and keep searching.
						$scan = $candidate + 1;
						continue;
					}
				}

				// Candidate looks structurally valid. Extract the content between the
				// opening quote and this closing delimiter.
				$content_end       = $candidate;
				$raw_content       = substr( $line, $content_start, $content_end - $content_start );
				$unescaped_content = $this->mysql_unescape_for_serialized_length( $raw_content );
				$actual_length     = strlen( $unescaped_content );

				// Additional structural verification: after the closing \"; (or ";),
				// the next character should be one that is valid in serialized data context:
				// another type marker (s, i, b, d, a, O, N, C, R, r), a closing brace },
				// a closing quote ', end of line, or comma (SQL value separator).
				$after_close_pos = $content_end + strlen( $close_delim );
				$structurally_valid = true;
				if ( $after_close_pos < $len ) {
					$after_char = $line[ $after_close_pos ];
					// Valid next characters in serialized context or SQL tuple context.
					$valid_after = array(
						's', 'i', 'b', 'd', 'a', 'O', 'N', 'C', 'R', 'r', // serialized type markers
						'}',  // closing brace of array/object
						"'",  // closing SQL string quote
						')',  // closing SQL VALUES tuple
						',',  // SQL tuple separator
						"\n", // end of line
						"\r", // carriage return
					);
					if ( ! in_array( $after_char, $valid_after, true ) ) {
						// The character after the closing delimiter is not valid in context.
						// This candidate is likely a false match (content that happens to
						// contain the delimiter pattern). Keep searching.
						$scan = $candidate + 1;
						continue;
					}
				}

				$found_end = true;
				break;
			}

			if ( ! $found_end ) {
				// Could not find a valid closing delimiter. This 's:' was not a
				// complete serialized string token. Copy 's' and advance.
				$result .= 's';
				$pos = $s_pos + 1;
				continue;
			}

			// We have a valid serialized string token. Build the replacement.
			if ( $declared !== $actual_length ) {
				$stats['serialized_fixes']++;
				$result .= 's:' . $actual_length . ':' . $quote_esc . '"' . $raw_content . $close_delim;
			} else {
				// Length is already correct. Copy the original token unchanged.
				$result .= substr( $line, $s_pos, ( $content_end + strlen( $close_delim ) ) - $s_pos );
			}

			// Advance past the entire token.
			$pos = $content_end + strlen( $close_delim );
		}

		return $result;
	}

	/**
	 * Get URL replacement pairs for SQL file replacement
	 *
	 * Builds an array of search => replace pairs for all URL variations
	 * that should be replaced during migration.
	 *
	 * @param string $old_url Old site URL.
	 * @param string $new_url New site URL.
	 * @return array Array of search => replace pairs.
	 */
	public function get_url_replacement_pairs( $old_url, $new_url ) {
		$old_url = untrailingslashit( $old_url );
		$new_url = untrailingslashit( $new_url );

		$pairs = array();

		if ( empty( $old_url ) || empty( $new_url ) || $old_url === $new_url ) {
			return $pairs;
		}

		// Standard URL
		$pairs[ $old_url ] = $new_url;

		// URL-encoded version
		$pairs[ rawurlencode( $old_url ) ] = rawurlencode( $new_url );

		// JSON-escaped version
		$pairs[ str_replace( '/', '\\/', $old_url ) ] = str_replace( '/', '\\/', $new_url );

		// Protocol variations
		$old_parsed = wp_parse_url( $old_url );
		$new_parsed = wp_parse_url( $new_url );

		if ( isset( $old_parsed['scheme'] ) && isset( $new_parsed['scheme'] ) && isset( $old_parsed['host'] ) && isset( $new_parsed['host'] ) ) {
			// Protocol-relative
			$old_relative = '//' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
			$new_relative = '//' . $new_parsed['host'] . ( isset( $new_parsed['path'] ) ? $new_parsed['path'] : '' );
			$pairs[ $old_relative ] = $new_relative;

			// Opposite protocol
			$old_opposite = ( 'https' === $old_parsed['scheme'] ? 'http' : 'https' ) . '://' . $old_parsed['host'] . ( isset( $old_parsed['path'] ) ? $old_parsed['path'] : '' );
			$pairs[ $old_opposite ] = $new_url;
		}

		return $pairs;
	}
}

