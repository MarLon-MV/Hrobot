<?php
/**
 * Site Backup File Handler Class
 *
 * Handles file operations for backup and restore.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_File_Handler
 */
class ASENHA_Site_Backup_File_Handler {

	/**
	 * Current scan root for get_files_list() (normalized).
	 *
	 * Used by filter_callback() to compute a relative path for template-based exclusions.
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	private $scan_root = '';

	/**
	 * wp-content relative paths to exclude for the current scan.
	 *
	 * Paths are stored relative to the scan root (typically WP_CONTENT_DIR) using forward slashes.
	 * Directory paths should end with a trailing slash.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $excluded_wp_content_paths = array();

	/**
	 * wp-content relative paths to include for the current scan (allowlist).
	 *
	 * When non-empty, only selected files and selected directory subtrees are included.
	 *
	 * Paths are stored relative to the scan root (typically WP_CONTENT_DIR) using forward slashes.
	 * Directory paths should end with a trailing slash.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $included_wp_content_paths = array();

	/**
	 * Runtime-generated wp-content file paths to exclude from backup.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $runtime_excluded_wp_content_paths = array();

	/**
	 * Included directory prefixes (with trailing slash) for fast prefix checks.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $included_wp_content_dir_prefixes = array();

	/**
	 * Included file relative paths lookup map for O(1) exact match checks.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string,bool>
	 */
	private $included_wp_content_files = array();

	/**
	 * Allowed directory prefixes for traversal (ancestors of included paths).
	 *
	 * Stored as a lookup map of `dir/` => true to avoid repeated string scans.
	 *
	 * @since 8.7.0
	 *
	 * @var array<string,bool>
	 */
	private $included_wp_content_traversal_dirs = array();

	/**
	 * Directories to exclude from backup
	 *
	 * @var array
	 */
	private $excluded_directories = array(
		'upgrade',
		'updraft',
		'backup',
		'backups',
		'wflogs',
		'ai1wm-backups',
		'backupwordpress',
		'pb_backupbuddy',
		'asenha-backups',
		// Runtime progress artifacts (web-accessible tokenized JSON files).
		'asenha-restore-progress',
		'asenha-migration-progress',
	);

	/**
	 * Files to exclude from backup
	 *
	 * @var array
	 */
	private $excluded_files = array(
		'.htaccess',
		'wp-config.php',
		'debug.log',
		'error_log',
		// Restore runtime/mapping artifacts. These must never be backed up/restored as they are
		// environment-specific and can break restore progress polling if overwritten mid-restore.
		'asenha-restore-dirs.json',
		'asenha-restore-dirs.json.tmp',
		'.git',
		'.gitignore',
		'.DS_Store',
		'Thumbs.db',
	);

	/**
	 * Helper instance
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
		$this->runtime_excluded_wp_content_paths = $this->get_runtime_excluded_wp_content_paths();

		// Add backup directory to exclusions
		$backup_dir = basename( $this->helper->get_backup_directory() );
		if ( ! in_array( $backup_dir, $this->excluded_directories, true ) ) {
			$this->excluded_directories[] = $backup_dir;
		}
	}

	/**
	 * Get runtime-generated wp-content paths that should never be queued for backup.
	 *
	 * @since 8.7.0
	 *
	 * @return string[]
	 */
	private function get_runtime_excluded_wp_content_paths() {
		$paths = array();

		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== trim( WP_DEBUG_LOG ) ) {
			$debug_log_path = wp_normalize_path( (string) WP_DEBUG_LOG );
			if ( ! $this->is_absolute_path( $debug_log_path ) ) {
				$debug_log_path = wp_normalize_path( trailingslashit( ABSPATH ) . ltrim( $debug_log_path, '/\\' ) );
			}

			$wp_content_dir = wp_normalize_path( untrailingslashit( (string) WP_CONTENT_DIR ) );
			if ( '' !== $wp_content_dir && 0 === strpos( $debug_log_path, $wp_content_dir . '/' ) ) {
				$rel = ltrim( substr( $debug_log_path, strlen( $wp_content_dir ) ), '/' );
				$rel = str_replace( '\\', '/', $rel );
				if ( '' !== $rel && ! preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
					$paths[] = $rel;
				}
			}
		}

		/**
		 * Filters exact wp-content-relative runtime file paths excluded from backups.
		 *
		 * Intended for volatile log files such as a custom WP_DEBUG_LOG location.
		 *
		 * @since 8.7.0
		 *
		 * @param string[] $paths Exact wp-content-relative file paths.
		 */
		$paths = apply_filters( 'asenha_site_backup_runtime_excluded_wp_content_paths', $paths );
		$paths = is_array( $paths ) ? $paths : array();

		$normalized = array();
		foreach ( $paths as $path ) {
			$path = str_replace( '\\', '/', sanitize_text_field( (string) $path ) );
			$path = trim( $path, '/' );
			if ( '' === $path || preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
				continue;
			}

			$normalized[] = $path;
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Determine whether a filesystem path is absolute.
	 *
	 * @since 8.7.0
	 *
	 * @param string $path Filesystem path.
	 * @return bool
	 */
	private function is_absolute_path( $path ) {
		$path = (string) $path;
		return ( 0 === strpos( $path, '/' ) || 1 === preg_match( '#^[A-Za-z]:/#', $path ) );
	}

	/**
	 * Whether a path relative to wp-content lies under the reserved top-level cache directory only.
	 *
	 * Matches restore/archive eligibility: `cache` is a system exclusion as a direct child of
	 * wp-content (`cache` or `cache/...`), not folders named `cache` nested under plugins/themes.
	 *
	 * @param string $wp_content_relative_path Path relative to wp-content using forward slashes.
	 * @return bool
	 */
	public static function is_reserved_wp_content_cache_tree_path( $wp_content_relative_path ) {
		$wp_content_relative_path = str_replace( '\\', '/', (string) $wp_content_relative_path );
		$wp_content_relative_path = trim( $wp_content_relative_path, '/' );
		if ( '' === $wp_content_relative_path ) {
			return false;
		}
		return ( 'cache' === $wp_content_relative_path || 0 === strpos( $wp_content_relative_path, 'cache/' ) );
	}

	/**
	 * Whether a path relative to wp-content lies under the reserved top-level upgrade directory only.
	 *
	 * Matches WordPress core's temporary `wp-content/upgrade/` used during updates. Folders named
	 * `upgrade` nested under plugins/themes (e.g. Elementor `core/upgrade/`) must remain backupable.
	 *
	 * @param string $wp_content_relative_path Path relative to wp-content using forward slashes.
	 * @return bool
	 */
	public static function is_reserved_wp_content_upgrade_tree_path( $wp_content_relative_path ) {
		$wp_content_relative_path = str_replace( '\\', '/', (string) $wp_content_relative_path );
		$wp_content_relative_path = trim( $wp_content_relative_path, '/' );
		if ( '' === $wp_content_relative_path ) {
			return false;
		}
		return ( 'upgrade' === $wp_content_relative_path || 0 === strpos( $wp_content_relative_path, 'upgrade/' ) );
	}

	/**
	 * Get list of files to backup
	 *
	 * @param string        $directory         Directory to scan.
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 *                                         Receives: (int $count) - current file count.
	 * @param array         $args              Optional. Args:
	 *                                         - include_meta: (bool) When true, also return per-file metadata as
	 *                                           files_meta[path] = [size, mtime].
	 * @return array|WP_Error Array with 'files' (array of paths) and 'total_size' (int bytes), and optionally
	 *                        'files_meta' when include_meta is true, or WP_Error on failure.
	 */
	public function get_files_list( $directory, $progress_callback = null, $args = array() ) {
		if ( ! is_dir( $directory ) ) {
			return new WP_Error( 'invalid_directory', __( 'Invalid directory.', 'admin-site-enhancements' ) );
		}

		$args = is_array( $args ) ? $args : array();
		$include_meta = ! empty( $args['include_meta'] );

		$this->scan_root = wp_normalize_path( untrailingslashit( (string) $directory ) );

		$files      = array();
		$files_meta = array();
		$count      = 0;
		$total_size = 0;
		$last_callback_count = 0;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS ),
					array( $this, 'filter_callback' )
				),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$path = $file->getPathname();
					$files[]     = $path;
					$total_size += $file->getSize();
					if ( $include_meta ) {
						$meta = array(
							'size'  => (int) $file->getSize(),
							'mtime' => (int) $file->getMTime(),
						);
						$files_meta[ $path ] = $meta;

						// Also store a normalized-key entry for cross-platform comparisons.
						$norm = wp_normalize_path( (string) $path );
						if ( '' !== $norm ) {
							$files_meta[ $norm ] = $meta;
						}
					}
					$count++;

					// Call progress callback every 100 files to avoid too many updates
					if ( is_callable( $progress_callback ) && ( $count - $last_callback_count ) >= 100 ) {
						call_user_func( $progress_callback, $count );
						$last_callback_count = $count;
					}
				}
			}

			// Final callback with total count
			if ( is_callable( $progress_callback ) && $count !== $last_callback_count ) {
				call_user_func( $progress_callback, $count );
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'scan_failed', $e->getMessage() );
		}

		$result = array(
			'files'      => $files,
			'total_size' => $total_size,
		);
		if ( $include_meta ) {
			$result['files_meta'] = $files_meta;
		}

		return $result;
	}

	/**
	 * Read a wp-content snapshot index (JSONL) into a map.
	 *
	 * Format: one JSON array per line: [rel_path, size, mtime]
	 * where rel_path is wp-content relative (no leading slash).
	 *
	 * @since 8.7.0
	 *
	 * @param string $snapshot_path Absolute path to snapshot JSONL.
	 * @return array|WP_Error Map with:
	 *                        - files: array<string,array{size:int,mtime:int}>
	 *                        - total_files: int
	 *                        - total_bytes: int
	 */
	public function read_wp_content_snapshot_index_jsonl( $snapshot_path ) {
		$snapshot_path = (string) $snapshot_path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( '' === $snapshot_path || ! file_exists( $snapshot_path ) ) {
			return new WP_Error( 'snapshot_not_found', __( 'Snapshot index file not found.', 'admin-site-enhancements' ) );
		}

		$map         = array();
		$total_files = 0;
		$total_bytes = 0;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $snapshot_path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'snapshot_open_failed', __( 'Failed to open snapshot index file.', 'admin-site-enhancements' ) );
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
				if ( ! is_array( $entry ) || count( $entry ) < 1 ) {
					continue;
				}
				$rel  = isset( $entry[0] ) ? (string) $entry[0] : '';
				$size = isset( $entry[1] ) ? (int) $entry[1] : 0;
				$mtime = isset( $entry[2] ) ? (int) $entry[2] : 0;

				$rel = str_replace( '\\', '/', $rel );
				$rel = ltrim( $rel, '/' );
				if ( '' === $rel || preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
					continue;
				}
				$size = max( 0, $size );
				$mtime = max( 0, $mtime );

				$map[ $rel ] = array(
					'size'  => $size,
					'mtime' => $mtime,
				);
				$total_files++;
				$total_bytes += $size;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		return array(
			'files'       => $map,
			'total_files' => (int) $total_files,
			'total_bytes' => (int) $total_bytes,
		);
	}

	/**
	 * Write a wp-content snapshot index (JSONL) for the current scan.
	 *
	 * @since 8.7.0
	 *
	 * @param string $wp_content_dir Absolute WP_CONTENT_DIR.
	 * @param array  $files          Absolute file paths.
	 * @param array  $files_meta     Optional per-file meta from get_files_list(include_meta=true).
	 * @param string $snapshot_path  Absolute output path.
	 * @return array|WP_Error Stats: total_files,total_bytes
	 */
	public function write_wp_content_snapshot_index_jsonl( $wp_content_dir, $files, $files_meta, $snapshot_path ) {
		$wp_content_dir = wp_normalize_path( untrailingslashit( (string) $wp_content_dir ) );
		$snapshot_path  = (string) $snapshot_path;
		$files          = is_array( $files ) ? $files : array();
		$files_meta     = is_array( $files_meta ) ? $files_meta : array();

		if ( '' === $wp_content_dir || ! is_dir( $wp_content_dir ) ) {
			return new WP_Error( 'invalid_wp_content', __( 'Invalid wp-content directory.', 'admin-site-enhancements' ) );
		}
		if ( '' === $snapshot_path ) {
			return new WP_Error( 'invalid_snapshot_path', __( 'Invalid snapshot path.', 'admin-site-enhancements' ) );
		}
		$parent = dirname( $snapshot_path );
		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return new WP_Error( 'snapshot_dir_failed', __( 'Failed to create snapshot directory.', 'admin-site-enhancements' ) );
		}

		$total_files = 0;
		$total_bytes = 0;
		$prefix = $wp_content_dir . '/';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $snapshot_path, 'wb' );
		if ( false === $handle ) {
			return new WP_Error( 'snapshot_write_failed', __( 'Failed to write snapshot index file.', 'admin-site-enhancements' ) );
		}

		try {
			foreach ( (array) $files as $abs ) {
				$abs = wp_normalize_path( (string) $abs );
				if ( '' === $abs || 0 !== strpos( $abs, $prefix ) ) {
					continue;
				}
				$rel = ltrim( substr( $abs, strlen( $wp_content_dir ) ), '/' );
				$rel = str_replace( '\\', '/', $rel );
				if ( '' === $rel || preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
					continue;
				}

				$size  = 0;
				$mtime = 0;
				if ( isset( $files_meta[ $abs ] ) && is_array( $files_meta[ $abs ] ) ) {
					$size  = isset( $files_meta[ $abs ]['size'] ) ? (int) $files_meta[ $abs ]['size'] : 0;
					$mtime = isset( $files_meta[ $abs ]['mtime'] ) ? (int) $files_meta[ $abs ]['mtime'] : 0;
				} elseif ( isset( $files_meta[ (string) $abs ] ) && is_array( $files_meta[ (string) $abs ] ) ) {
					$size  = isset( $files_meta[ (string) $abs ]['size'] ) ? (int) $files_meta[ (string) $abs ]['size'] : 0;
					$mtime = isset( $files_meta[ (string) $abs ]['mtime'] ) ? (int) $files_meta[ (string) $abs ]['mtime'] : 0;
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( file_exists( $abs ) ) {
						$size  = (int) filesize( $abs );
						$mtime = (int) filemtime( $abs );
					}
				}
				$size  = max( 0, (int) $size );
				$mtime = max( 0, (int) $mtime );

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, wp_json_encode( array( $rel, $size, $mtime ) ) . "\n" );
				$total_files++;
				$total_bytes += $size;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		return array(
			'total_files' => (int) $total_files,
			'total_bytes' => (int) $total_bytes,
		);
	}

	/**
	 * Compute an incremental delta (changed + deleted) against a parent snapshot index.
	 *
	 * @since 8.7.0
	 *
	 * @param string $wp_content_dir       Absolute WP_CONTENT_DIR.
	 * @param array  $current_files        Absolute file paths in current scope.
	 * @param array  $current_files_meta   Optional meta from get_files_list(include_meta=true).
	 * @param string $parent_snapshot_path Absolute path to parent snapshot JSONL.
	 * @param string $snapshot_out_path    Absolute path to write current snapshot JSONL.
	 * @return array|WP_Error Delta payload:
	 *                        - changed_files: array<string,string> Map of archive rel => abs path
	 *                        - deleted_paths: string[] wp-content relative paths
	 *                        - delta_stats: array{changed_files:int,changed_bytes:int,deleted_files:int,deleted_bytes:int}
	 *                        - snapshot_stats: array{total_files:int,total_bytes:int}
	 */
	public function compute_wp_content_delta_against_snapshot( $wp_content_dir, $current_files, $current_files_meta, $parent_snapshot_path, $snapshot_out_path ) {
		$wp_content_dir = wp_normalize_path( untrailingslashit( (string) $wp_content_dir ) );
		$current_files  = is_array( $current_files ) ? $current_files : array();
		$current_files_meta = is_array( $current_files_meta ) ? $current_files_meta : array();
		$parent_snapshot_path = (string) $parent_snapshot_path;
		$snapshot_out_path    = (string) $snapshot_out_path;

		$parent = $this->read_wp_content_snapshot_index_jsonl( $parent_snapshot_path );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$parent_map = isset( $parent['files'] ) && is_array( $parent['files'] ) ? $parent['files'] : array();

		$changed = array();
		$changed_bytes = 0;
		$deleted = array();
		$deleted_bytes = 0;

		// Write the current snapshot while computing delta (single pass).
		if ( '' === $snapshot_out_path ) {
			return new WP_Error( 'invalid_snapshot_path', __( 'Invalid snapshot path.', 'admin-site-enhancements' ) );
		}
		$snapshot_parent = dirname( $snapshot_out_path );
		if ( ! is_dir( $snapshot_parent ) && ! wp_mkdir_p( $snapshot_parent ) ) {
			return new WP_Error( 'snapshot_dir_failed', __( 'Failed to create snapshot directory.', 'admin-site-enhancements' ) );
		}

		$total_files = 0;
		$total_bytes = 0;

		$prefix = $wp_content_dir . '/';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$snap_handle = fopen( $snapshot_out_path, 'wb' );
		if ( false === $snap_handle ) {
			return new WP_Error( 'snapshot_write_failed', __( 'Failed to write snapshot index file.', 'admin-site-enhancements' ) );
		}

		try {
		foreach ( (array) $current_files as $abs ) {
			$abs = wp_normalize_path( (string) $abs );
			if ( '' === $abs || 0 !== strpos( $abs, $prefix ) ) {
				continue;
			}
			$rel = ltrim( substr( $abs, strlen( $wp_content_dir ) ), '/' );
			$rel = str_replace( '\\', '/', $rel );
			if ( '' === $rel || preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
				continue;
			}

			$size  = 0;
			$mtime = 0;
			if ( isset( $current_files_meta[ $abs ] ) && is_array( $current_files_meta[ $abs ] ) ) {
				$size  = isset( $current_files_meta[ $abs ]['size'] ) ? (int) $current_files_meta[ $abs ]['size'] : 0;
				$mtime = isset( $current_files_meta[ $abs ]['mtime'] ) ? (int) $current_files_meta[ $abs ]['mtime'] : 0;
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( file_exists( $abs ) ) {
					$size  = (int) filesize( $abs );
					$mtime = (int) filemtime( $abs );
				}
			}
			$size  = max( 0, (int) $size );
			$mtime = max( 0, (int) $mtime );

			// Persist snapshot line.
			$line = wp_json_encode( array( $rel, $size, $mtime ) );
			if ( false !== $line && '' !== $line ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $snap_handle, $line . "\n" );
			}
			$total_files++;
			$total_bytes += $size;

			$is_changed = false;
			if ( empty( $parent_map[ $rel ] ) || ! is_array( $parent_map[ $rel ] ) ) {
				$is_changed = true; // new file.
			} else {
				$prev_size  = isset( $parent_map[ $rel ]['size'] ) ? (int) $parent_map[ $rel ]['size'] : 0;
				$prev_mtime = isset( $parent_map[ $rel ]['mtime'] ) ? (int) $parent_map[ $rel ]['mtime'] : 0;
				if ( $prev_size !== $size || $prev_mtime !== $mtime ) {
					$is_changed = true;
				}
				unset( $parent_map[ $rel ] ); // matched or changed; not deleted.
			}

			if ( $is_changed ) {
				$changed[ 'wp-content/' . $rel ] = $abs;
				$changed_bytes += $size;
			}
		}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $snap_handle );
		}

		// Remaining parent_map entries are deleted files in-scope.
		foreach ( $parent_map as $rel => $info ) {
			$rel = (string) $rel;
			$rel = str_replace( '\\', '/', $rel );
			$rel = ltrim( $rel, '/' );
			if ( '' === $rel || preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
				continue;
			}
			$deleted[] = $rel;
			$sz = ( is_array( $info ) && isset( $info['size'] ) ) ? (int) $info['size'] : 0;
			$deleted_bytes += max( 0, $sz );
		}
		$deleted = array_values( array_unique( array_filter( $deleted ) ) );
		sort( $deleted, SORT_STRING );

		return array(
			'changed_files' => $changed,
			'deleted_paths' => $deleted,
			'delta_stats'   => array(
				'changed_files' => (int) count( $changed ),
				'changed_bytes' => (int) $changed_bytes,
				'deleted_files' => (int) count( $deleted ),
				'deleted_bytes' => (int) $deleted_bytes,
			),
			'snapshot_stats' => array(
				'total_files' => (int) $total_files,
				'total_bytes' => (int) $total_bytes,
			),
		);
	}

	/**
	 * Filter callback for directory iterator
	 *
	 * @param SplFileInfo                    $current  Current file/directory.
	 * @param string                         $key      Current key.
	 * @param RecursiveCallbackFilterIterator $iterator Iterator instance.
	 * @return bool Whether to include the file/directory.
	 */
	public function filter_callback( $current, $key, $iterator ) {
		$filename = $current->getFilename();

		$is_dir  = $current->isDir();
		$is_file = $current->isFile();
		$rel     = '';

		if ( ! empty( $this->scan_root ) ) {
			$pathname = wp_normalize_path( (string) $current->getPathname() );
			$prefix   = $this->scan_root . '/';
			if ( 0 === strpos( $pathname, $prefix ) ) {
				$rel = ltrim( substr( $pathname, strlen( $this->scan_root ) ), '/' );
				$rel = str_replace( '\\', '/', $rel );
			}
		}

		if ( '' !== $rel && $this->is_wp_content_path_excluded( $rel, $is_file ) ) {
			return false;
		}

		// Exclude specific files
		if ( in_array( $filename, $this->excluded_files, true ) ) {
			return false;
		}

		// Exclude hidden files (starting with .)
		if ( 0 === strpos( $filename, '.' ) && '.' !== $filename && '..' !== $filename ) {
			return false;
		}

		// Exclude specific directories by basename (name match at each depth).
		// `cache` and `upgrade` are only the top-level wp-content trees (see reserved-path helpers);
		// nested plugin/theme folders with those names are not auto-excluded.
		if ( $is_dir ) {
			$dir_name = strtolower( $filename );
			if ( 'cache' === $dir_name ) {
				if ( '' !== $rel && self::is_reserved_wp_content_cache_tree_path( $rel ) ) {
					return false;
				}
			} elseif ( 'upgrade' === $dir_name ) {
				if ( '' !== $rel && self::is_reserved_wp_content_upgrade_tree_path( $rel ) ) {
					return false;
				}
			} elseif ( in_array( $dir_name, $this->excluded_directories, true ) ) {
				return false;
			}
			// Also check for backup directories with dynamic hash suffix (asenha-backups-*).
			$backup_dir_prefix = $this->helper->get_backup_dir_prefix();
			if ( 0 === strpos( $dir_name, strtolower( $backup_dir_prefix ) ) ) {
				return false;
			}
			// Also check for storage directories with dynamic hash suffix (asenha-storage-*).
			if ( function_exists( 'asenha_site_backup_should_exclude_wp_content_storage' ) && asenha_site_backup_should_exclude_wp_content_storage( $rel ) ) {
				return false;
			}
		}

		// Exclude files under ASE storage directories (asenha-storage-*).
		if ( $is_file && '' !== $rel ) {
			if ( function_exists( 'asenha_site_backup_should_exclude_wp_content_storage' ) && asenha_site_backup_should_exclude_wp_content_storage( $rel ) ) {
				return false;
			}
		}

		// Include-only mode: only include selected wp-content paths.
		if ( '' !== $rel && ! empty( $this->included_wp_content_paths ) ) {
			if ( $is_dir ) {
				$dir_rel = rtrim( $rel, '/' ) . '/';

				// Allow traversal into ancestors of included paths and into included directories.
				if ( isset( $this->included_wp_content_traversal_dirs[ $dir_rel ] ) ) {
					return true;
				}

				// Allow traversal inside included directory subtrees (descendants).
				foreach ( (array) $this->included_wp_content_dir_prefixes as $dir_prefix ) {
					$dir_prefix = (string) $dir_prefix;
					if ( '' === $dir_prefix ) {
						continue;
					}
					// Descendant: e.g. dir_rel = 'plugins/akismet/' and dir_prefix = 'plugins/'.
					if ( 0 === strpos( $dir_rel, $dir_prefix ) ) {
						return true;
					}
					// Ancestor (robustness): e.g. dir_rel = 'plugins/' and dir_prefix = 'plugins/akismet/'.
					if ( 0 === strpos( $dir_prefix, $dir_rel ) ) {
						return true;
					}
				}

				// Not on the allowed traversal path; exclude this directory subtree.
				return false;
			}

			if ( $is_file ) {
				// Exact file include.
				if ( isset( $this->included_wp_content_files[ $rel ] ) ) {
					return true;
				}

				// Directory subtree include.
				foreach ( (array) $this->included_wp_content_dir_prefixes as $dir_prefix ) {
					$dir_prefix = (string) $dir_prefix;
					if ( '' !== $dir_prefix && 0 === strpos( $rel, $dir_prefix ) ) {
						return true;
					}
				}

				// Not selected; exclude.
				return false;
			}
		}

		return true;
	}

	/**
	 * Set wp-content relative paths to exclude for scanning.
	 *
	 * @since 8.7.0
	 *
	 * @param string[] $paths Relative paths (e.g. 'uploads/cache/', 'plugins/foo/bar.php').
	 * @return void
	 */
	public function set_excluded_wp_content_paths( $paths ) {
		$paths = is_array( $paths ) ? $paths : array();

		$normalized = array();
		foreach ( $paths as $path ) {
			$path = (string) $path;
			$path = str_replace( '\\', '/', $path );
			$path = ltrim( $path, '/' );
			$path = preg_replace( '#/+#', '/', $path );

			if ( '' === $path ) {
				continue;
			}

			// Disallow traversal.
			if ( preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
				continue;
			}

			$normalized[] = $path;
		}

		$this->excluded_wp_content_paths = array_values( array_unique( $normalized ) );
	}

	/**
	 * Add wp-content relative paths to the current exclusion list.
	 *
	 * @since 8.8.2
	 *
	 * @param string[] $paths Relative paths (e.g. 'uploads/cache/', 'plugins/foo/').
	 * @return void
	 */
	public function add_excluded_wp_content_paths( $paths ) {
		$paths = is_array( $paths ) ? $paths : array();
		if ( empty( $paths ) ) {
			return;
		}

		$this->set_excluded_wp_content_paths(
			array_merge(
				$this->excluded_wp_content_paths,
				$paths
			)
		);
	}

	/**
	 * Determine whether a wp-content relative path is excluded.
	 *
	 * @since 8.8.2
	 *
	 * @param string $relative_path Relative path within wp-content.
	 * @param bool   $is_file       Whether the path points to a file.
	 * @return bool
	 */
	private function is_wp_content_path_excluded( $relative_path, $is_file = true ) {
		$relative_path = str_replace( '\\', '/', (string) $relative_path );
		$relative_path = ltrim( $relative_path, '/' );
		$relative_path = preg_replace( '#/+#', '/', $relative_path );

		if ( '' === $relative_path || preg_match( '#(^|/)\.\.(?:/|$)#', $relative_path ) ) {
			return false;
		}

		if ( $is_file && in_array( $relative_path, $this->runtime_excluded_wp_content_paths, true ) ) {
			return true;
		}

		if ( empty( $this->excluded_wp_content_paths ) ) {
			return false;
		}

		foreach ( $this->excluded_wp_content_paths as $excluded ) {
			$excluded = (string) $excluded;
			if ( '' === $excluded ) {
				continue;
			}

			if ( '/' === substr( $excluded, -1 ) ) {
				$dir_prefix = rtrim( $excluded, '/' );
				if ( $relative_path === $dir_prefix || 0 === strpos( $relative_path, $dir_prefix . '/' ) ) {
					return true;
				}
				continue;
			}

			if ( $relative_path === $excluded ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Set wp-content relative paths to include for scanning (allowlist).
	 *
	 * @since 8.7.0
	 *
	 * @param string[] $paths Relative paths (e.g. 'uploads/', 'plugins/foo/bar.php').
	 * @return void
	 */
	public function set_included_wp_content_paths( $paths ) {
		$paths = is_array( $paths ) ? $paths : array();

		$normalized = array();
		foreach ( $paths as $path ) {
			$path = (string) $path;
			$path = str_replace( '\\', '/', $path );
			$path = ltrim( $path, '/' );
			$path = preg_replace( '#/+#', '/', $path );

			if ( '' === $path ) {
				continue;
			}

			// Disallow traversal.
			if ( preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
				continue;
			}

			$normalized[] = $path;
		}

		$normalized = array_values( array_unique( $normalized ) );

		$dir_prefixes = array();
		$files        = array();
		$traverse     = array();

		foreach ( $normalized as $rel ) {
			$rel = (string) $rel;
			if ( '' === $rel ) {
				continue;
			}

			if ( '/' === substr( $rel, -1 ) ) {
				$dir_prefix = $rel;
				$dir_prefixes[] = $dir_prefix;

				// Add ancestors for traversal (e.g. 'plugins/foo/' => 'plugins/').
				$trimmed = trim( $dir_prefix, '/' );
				if ( '' !== $trimmed ) {
					$parts = explode( '/', $trimmed );
					$acc   = '';
					foreach ( $parts as $part ) {
						$acc = ( '' === $acc ) ? $part : $acc . '/' . $part;
						$traverse[ $acc . '/' ] = true;
					}
				}
				continue;
			}

			$files[ $rel ] = true;

			// Add parent directories for traversal (e.g. 'plugins/foo.php' => 'plugins/').
			$parent = dirname( $rel );
			if ( '.' !== $parent && '' !== $parent ) {
				$parent = str_replace( '\\', '/', $parent );
				$parent = trim( $parent, '/' );
				if ( '' !== $parent ) {
					$parts = explode( '/', $parent );
					$acc   = '';
					foreach ( $parts as $part ) {
						$acc = ( '' === $acc ) ? $part : $acc . '/' . $part;
						$traverse[ $acc . '/' ] = true;
					}
				}
			}
		}

		$this->included_wp_content_paths          = $normalized;
		$this->included_wp_content_dir_prefixes   = array_values( array_unique( $dir_prefixes ) );
		$this->included_wp_content_files          = $files;
		$this->included_wp_content_traversal_dirs = $traverse;
	}

	/**
	 * Copy files from source to destination
	 *
	 * @param string $source      Source directory.
	 * @param string $destination Destination directory.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function copy_files( $source, $destination ) {
		if ( ! is_dir( $source ) ) {
			return new WP_Error( 'invalid_source', __( 'Source directory does not exist.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem->is_dir( $destination ) ) {
			if ( ! wp_mkdir_p( $destination ) ) {
				return new WP_Error( 'create_dir_failed', __( 'Failed to create destination directory.', 'admin-site-enhancements' ) );
			}
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$dest_path = $destination . '/' . $iterator->getSubPathName();

			if ( $item->isDir() ) {
				if ( ! $wp_filesystem->is_dir( $dest_path ) ) {
					wp_mkdir_p( $dest_path );
				}
			} else {
				$wp_filesystem->copy( $item->getPathname(), $dest_path, true );
			}
		}

		return true;
	}

	/**
	 * Copy directory contents recursively
	 *
	 * Copies all files and subdirectories from source to destination.
	 * Used by migration to copy themes, plugins, and uploads.
	 *
	 * @param string        $source            Source directory path.
	 * @param string        $destination       Destination directory path.
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 *                                         Receives: (int $current, int $total).
	 * @param int           $current_offset    Current file offset for progress tracking.
	 * @param int           $total_files       Total files across all directories.
	 * @return array|WP_Error Array with 'success' and 'files_copied' on success, WP_Error on failure.
	 */
	public function copy_directory( $source, $destination, $progress_callback = null, $current_offset = 0, $total_files = 0 ) {
		if ( ! is_dir( $source ) ) {
			return new WP_Error( 'invalid_source', __( 'Source directory does not exist.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Create destination directory if it doesn't exist
		if ( ! $wp_filesystem->is_dir( $destination ) ) {
			if ( ! wp_mkdir_p( $destination ) ) {
				return new WP_Error( 'create_dir_failed', __( 'Failed to create destination directory.', 'admin-site-enhancements' ) );
			}
		}

		$files_copied = 0;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				$relative_path = $iterator->getSubPathName();
				$dest_path     = $destination . '/' . $relative_path;

				if ( $item->isDir() ) {
					// Create directory if it doesn't exist
					if ( ! $wp_filesystem->is_dir( $dest_path ) ) {
						wp_mkdir_p( $dest_path );
					}
				} else {
					// Ensure parent directory exists
					$parent_dir = dirname( $dest_path );
					if ( ! $wp_filesystem->is_dir( $parent_dir ) ) {
						wp_mkdir_p( $parent_dir );
					}

					// Copy file, overwriting if exists
					$wp_filesystem->copy( $item->getPathname(), $dest_path, true );
					$files_copied++;

					// Call progress callback if provided (every 10 files to reduce overhead)
					if ( is_callable( $progress_callback ) && 0 === $files_copied % 10 ) {
						call_user_func( $progress_callback, $current_offset + $files_copied, $total_files );
					}
				}
			}

			// Final progress callback
			if ( is_callable( $progress_callback ) && $files_copied > 0 ) {
				call_user_func( $progress_callback, $current_offset + $files_copied, $total_files );
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'copy_failed', $e->getMessage() );
		}

		return array(
			'success'      => true,
			'files_copied' => $files_copied,
		);
	}

	/**
	 * Count files in a directory recursively
	 *
	 * @param string $directory Directory to count files in.
	 * @return int Number of files.
	 */
	public function count_files_in_directory( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return 0;
		}

		$count = 0;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$count++;
				}
			}
		} catch ( Exception $e ) {
			return 0;
		}

		return $count;
	}

	/**
	 * Restore files from backup
	 *
	 * Restores files from extracted backup to destination directory with optional
	 * progress tracking. Skips the backup directory to prevent overwriting backups.
	 *
	 * @param string        $source              Source directory (extracted backup).
	 * @param string        $destination         Destination directory (wp-content).
	 * @param callable|null $progress_callback   Optional callback for progress updates.
	 *                                           Receives: (int $current, int $total).
	 * @param int           $manifest_file_count Optional file count from manifest for consistent progress display.
	 * @return array|WP_Error Array with 'success' and 'files_restored' on success, WP_Error on failure.
	 */
	public function restore_files( $source, $destination, $progress_callback = null, $manifest_file_count = 0 ) {
		if ( ! is_dir( $source ) ) {
			return new WP_Error( 'invalid_source', __( 'Source directory does not exist.', 'admin-site-enhancements' ) );
		}

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Exclude any ASE backup directories from being restored.
		// Backups are stored under wp-content/{asenha-backups-*}. If we only exclude the
		// current backup directory name, a restore from a different backup_hash could
		// mistakenly copy the entire backups folder from inside the archive, causing
		// huge file restore work and apparent freezes/timeouts.
		$backup_dir_prefix = $this->helper->get_backup_dir_prefix();

		// Use manifest file count if provided, otherwise count from extracted directory
		$total_files = $manifest_file_count;
		if ( $total_files <= 0 ) {
			try {
				$count_iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::LEAVES_ONLY
				);

				foreach ( $count_iterator as $file ) {
					if ( $file->isFile() ) {
						$relative_path = $count_iterator->getSubPathName();
						$normalized    = str_replace( '\\', '/', $relative_path );

						// Skip files in any backup directory (asenha-backups-*)
						$has_backup_dir_segment = (bool) preg_match(
							'#(^|/)' . preg_quote( $backup_dir_prefix, '#' ) . '[^/]*(/|$)#',
							$normalized
						);
						if ( ! $has_backup_dir_segment ) {
							$total_files++;
						}
					}
				}
			} catch ( Exception $e ) {
				// Continue without accurate count
				$total_files = 0;
			}
		}

		$files_restored = 0;

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$relative_path = $iterator->getSubPathName();
			$dest_path     = $destination . '/' . $relative_path;

			// Skip any backup directory (asenha-backups-*)
			$normalized            = str_replace( '\\', '/', $relative_path );
			// Never restore the restore-dir mapping file. If a backup package contains an old copy,
			// restoring it would overwrite the current site’s mapping and break progress polling
			// while the restore continues in the background.
			if ( 'asenha-restore-dirs.json' === $normalized || 'asenha-restore-dirs.json.tmp' === $normalized ) {
				continue;
			}
			$has_backup_dir_segment = (bool) preg_match(
				'#(^|/)' . preg_quote( $backup_dir_prefix, '#' ) . '[^/]*(/|$)#',
				$normalized
			);
			if ( $has_backup_dir_segment ) {
				continue;
			}

			if ( $item->isDir() ) {
				if ( ! $wp_filesystem->is_dir( $dest_path ) ) {
					wp_mkdir_p( $dest_path );
				}
			} else {
				// Ensure parent directory exists
				$parent_dir = dirname( $dest_path );
				if ( ! $wp_filesystem->is_dir( $parent_dir ) ) {
					wp_mkdir_p( $parent_dir );
				}

				$wp_filesystem->copy( $item->getPathname(), $dest_path, true );
				$files_restored++;

				// Call progress callback if provided (every 10 files to reduce overhead)
				if ( is_callable( $progress_callback ) && 0 === $files_restored % 10 ) {
					call_user_func( $progress_callback, $files_restored, $total_files );
				}

				// Add a small delay every 100 files to prevent PHP timeout
				// and allow the state file to be polled by the frontend
				if ( 0 === $files_restored % 100 ) {
					usleep( 50000 ); // 50ms pause every 100 files
				}
			}
		}

		// Final progress callback - use manifest total for consistency if available
		$final_total = $manifest_file_count > 0 ? $manifest_file_count : $files_restored;
		if ( is_callable( $progress_callback ) && $files_restored > 0 ) {
			call_user_func( $progress_callback, $files_restored, $final_total );
		}

		return array(
			'success'        => true,
			'files_restored' => $files_restored,
		);
	}

	/**
	 * Restore files from backup in chunks.
	 *
	 * This method is designed to make restore operations resilient on hosts that
	 * enforce hard request timeouts (PHP-FPM, web server timeouts, etc.). It
	 * restores up to $max_files files per call and returns the next offset so the
	 * caller can resume in a subsequent request.
	 *
	 * @since 8.7.0
	 *
	 * @param string        $source            Source directory (extracted backup wp-content).
	 * @param string        $destination       Destination directory (WP_CONTENT_DIR).
	 * @param int           $start_offset      Number of (non-excluded) files to skip before restoring.
	 * @param int           $max_files         Maximum number of files to restore in this call.
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 *                                         Receives: (int $current, int $total).
	 * @param int           $total_files       Total files to restore (excluding excluded dirs).
	 * @return array|WP_Error Array with chunk result on success, WP_Error on failure.
	 */
	public function restore_files_chunked( $source, $destination, $start_offset, $max_files, $progress_callback = null, $total_files = 0 ) {
		if ( ! is_dir( $source ) ) {
			return new WP_Error( 'invalid_source', __( 'Source directory does not exist.', 'admin-site-enhancements' ) );
		}

		$start_offset = max( 0, (int) $start_offset );
		$max_files    = max( 1, (int) $max_files );
		$total_files  = max( 0, (int) $total_files );

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Exclude any ASE backup directories from being restored.
		$backup_dir_prefix = $this->helper->get_backup_dir_prefix();

		$files_restored_in_chunk = 0;
		$files_skipped           = 0;
		$last_file               = '';
		$hit_chunk_limit         = false;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isDir() ) {
					continue;
				}

				$relative_path = $iterator->getSubPathName();
				$normalized    = str_replace( '\\', '/', $relative_path );

				// Never restore the restore-dir mapping file. If a backup package contains an old copy,
				// restoring it would overwrite the current site’s mapping and break progress polling
				// while the restore continues in the background.
				if ( 'asenha-restore-dirs.json' === $normalized || 'asenha-restore-dirs.json.tmp' === $normalized ) {
					continue;
				}

				// Skip any backup directory (asenha-backups-*)
				$has_backup_dir_segment = (bool) preg_match(
					'#(^|/)' . preg_quote( $backup_dir_prefix, '#' ) . '[^/]*(/|$)#',
					$normalized
				);
				if ( $has_backup_dir_segment ) {
					continue;
				}

				// Skip until we reach the start offset.
				if ( $files_skipped < $start_offset ) {
					$files_skipped++;
					continue;
				}

				$dest_path = $destination . '/' . $relative_path;

				// Ensure parent directory exists.
				$parent_dir = dirname( $dest_path );
				if ( ! $wp_filesystem->is_dir( $parent_dir ) ) {
					wp_mkdir_p( $parent_dir );
				}

				// Copy file, overwriting if exists.
				$copied = $wp_filesystem->copy( $item->getPathname(), $dest_path, true );
				if ( false === $copied ) {
					return new WP_Error(
						'copy_failed',
						sprintf(
							/* translators: %s: relative file path */
							__( 'Failed to restore file: %s', 'admin-site-enhancements' ),
							$relative_path
						)
					);
				}

				$files_restored_in_chunk++;
				$last_file = $relative_path;

				// Call progress callback if provided (every 10 files to reduce overhead).
				if ( is_callable( $progress_callback ) && 0 === $files_restored_in_chunk % 10 ) {
					$current = $start_offset + $files_restored_in_chunk;
					call_user_func( $progress_callback, $current, $total_files );
				}

				if ( $files_restored_in_chunk >= $max_files ) {
					$hit_chunk_limit = true;
					break;
				}
			}

			// Final progress callback for this chunk.
			if ( is_callable( $progress_callback ) && $files_restored_in_chunk > 0 ) {
				$current = $start_offset + $files_restored_in_chunk;
				call_user_func( $progress_callback, $current, $total_files );
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'copy_failed', $e->getMessage() );
		}

		// Next offset is based on how many eligible files we skipped + restored.
		// This prevents stalling when $start_offset was higher than the actual eligible file count.
		$next_offset = $files_skipped + $files_restored_in_chunk;

		// Completion should be based on iterator exhaustion, not the manifest total.
		// The manifest file_count can differ by a small amount due to exclusion rules.
		$done = ! $hit_chunk_limit;

		return array(
			'success'                 => true,
			'files_restored_in_chunk' => $files_restored_in_chunk,
			'next_offset'             => $next_offset,
			'done'                    => $done,
			'last_file'               => $last_file,
		);
	}

	/**
	 * Build a persisted restore queue (JSONL) of eligible wp-content file paths.
	 *
	 * This prevents O(n²) behavior when restoring in multiple requests, by scanning
	 * the extracted source tree only once and then restoring from a flat queue.
	 *
	 * Queue format: one JSON string per line, containing the relative path inside wp-content.
	 *
	 * @since 8.7.0
	 *
	 * @param string $source_dir          Extracted wp-content directory (e.g. $temp_dir . '/wp-content').
	 * @param string $queue_path          Absolute path to queue file to write.
	 * @param bool   $respect_exclusions  Optional. When true, apply filter_callback() exclusions (e.g. excluded directories).
	 * @return int|WP_Error Total queued file count, or WP_Error on failure.
	 */
	public function write_restore_queue_file( $source_dir, $queue_path, $respect_exclusions = false ) {
		if ( ! is_dir( $source_dir ) ) {
			return new WP_Error( 'invalid_source', __( 'Source directory does not exist.', 'admin-site-enhancements' ) );
		}

		$respect_exclusions = (bool) $respect_exclusions;

		$queue_dir = dirname( $queue_path );
		if ( ! is_dir( $queue_dir ) ) {
			wp_mkdir_p( $queue_dir );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'wb' );
		if ( false === $handle ) {
			return new WP_Error( 'queue_write_failed', __( 'Failed to create restore queue file.', 'admin-site-enhancements' ) );
		}

		$backup_dir_prefix = $this->helper->get_backup_dir_prefix();
		$total             = 0;

		try {
			$inner_iterator = new RecursiveDirectoryIterator( $source_dir, RecursiveDirectoryIterator::SKIP_DOTS );
			if ( $respect_exclusions ) {
				$inner_iterator = new RecursiveCallbackFilterIterator( $inner_iterator, array( $this, 'filter_callback' ) );
			}

			$iterator = new RecursiveIteratorIterator( $inner_iterator, RecursiveIteratorIterator::SELF_FIRST );

			foreach ( $iterator as $item ) {
				if ( $item->isDir() ) {
					continue;
				}

				$relative_path = $iterator->getSubPathName();
				$normalized    = str_replace( '\\', '/', $relative_path );

				if ( $this->is_wp_content_path_excluded( $normalized, true ) ) {
					continue;
				}

				// Never restore mapping/progress artifacts if present in an old archive.
				if ( 'asenha-restore-dirs.json' === $normalized || 'asenha-restore-dirs.json.tmp' === $normalized ) {
					continue;
				}

				// Skip any backup directory (asenha-backups-*)
				$has_backup_dir_segment = (bool) preg_match(
					'#(^|/)' . preg_quote( $backup_dir_prefix, '#' ) . '[^/]*(/|$)#',
					$normalized
				);
				if ( $has_backup_dir_segment ) {
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, wp_json_encode( $relative_path ) . "\n" );
				$total++;
			}
		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return new WP_Error( 'queue_write_failed', $e->getMessage() );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return $total;
	}

	/**
	 * Restore files from a persisted queue file in chunks, resuming by byte offset.
	 *
	 * @since 8.7.0
	 *
	 * @param string        $source_dir       Extracted wp-content directory.
	 * @param string        $destination_dir  Destination wp-content directory.
	 * @param string        $queue_path       JSONL queue file path.
	 * @param int           $byte_offset      Byte offset into queue file to resume from.
	 * @param int           $max_files        Maximum files to restore in this call.
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 * @param int           $total_files      Total queued files (for progress display).
	 * @return array|WP_Error Array with next_byte_offset/done/files_restored_in_chunk/last_file.
	 */
	public function restore_files_from_queue_chunked( $source_dir, $destination_dir, $queue_path, $byte_offset, $max_files, $progress_callback = null, $total_files = 0 ) {
		if ( ! is_dir( $source_dir ) ) {
			return new WP_Error( 'invalid_source', __( 'Source directory does not exist.', 'admin-site-enhancements' ) );
		}
		if ( empty( $queue_path ) || ! file_exists( $queue_path ) ) {
			return new WP_Error( 'queue_not_found', __( 'Restore queue file not found.', 'admin-site-enhancements' ) );
		}

		$byte_offset = max( 0, (int) $byte_offset );
		$max_files   = max( 1, (int) $max_files );
		$total_files = max( 0, (int) $total_files );

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		$files_restored_in_chunk = 0;
		$last_file               = '';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'queue_open_failed', __( 'Failed to open restore queue file.', 'admin-site-enhancements' ) );
		}

		// Seek to byte offset for O(1) resume.
		if ( 0 !== $byte_offset ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
			fseek( $handle, $byte_offset );
		}

		while ( ! feof( $handle ) ) {
			if ( $files_restored_in_chunk >= $max_files ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}

			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$relative_path = json_decode( $line, true );
			if ( empty( $relative_path ) || ! is_string( $relative_path ) ) {
				continue;
			}

			$source_path = $source_dir . '/' . $relative_path;
			$dest_path   = $destination_dir . '/' . $relative_path;

			// Ensure parent directory exists.
			$parent_dir = dirname( $dest_path );
			if ( ! $wp_filesystem->is_dir( $parent_dir ) ) {
				wp_mkdir_p( $parent_dir );
			}

			$copied = $wp_filesystem->copy( $source_path, $dest_path, true );
			if ( false === $copied ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				return new WP_Error(
					'copy_failed',
					sprintf(
						/* translators: %s: relative file path */
						__( 'Failed to restore file: %s', 'admin-site-enhancements' ),
						$relative_path
					)
				);
			}

			$files_restored_in_chunk++;
			$last_file = $relative_path;

			// Progress callback is intentionally not called here. The caller maintains and persists
			// the overall offset across requests and should update progress in its own state.
		}

		// Current byte offset for next chunk.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_ftell
		$next_byte_offset = ftell( $handle );
		$done             = feof( $handle );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return array(
			'success'                 => true,
			'files_restored_in_chunk' => $files_restored_in_chunk,
			'next_byte_offset'        => (int) $next_byte_offset,
			'done'                    => $done,
			'last_file'               => $last_file,
		);
	}

	/**
	 * Build a serialized lookup map of restored wp-content relative paths.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restored_list_path Path to JSONL file of restored relative paths.
	 * @param string $map_path           Path to write serialized map file.
	 * @return int|WP_Error Number of entries written, or WP_Error.
	 */
	public function build_restored_files_map( $restored_list_path, $map_path ) {
		if ( empty( $restored_list_path ) || ! file_exists( $restored_list_path ) ) {
			return new WP_Error( 'restored_list_not_found', __( 'Restored files list not found.', 'admin-site-enhancements' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $restored_list_path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'restored_list_open_failed', __( 'Failed to open restored files list.', 'admin-site-enhancements' ) );
		}

		$map   = array();
		$count = 0;

		while ( ! feof( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$rel = json_decode( $line, true );
			if ( empty( $rel ) || ! is_string( $rel ) ) {
				continue;
			}
			$map[ $rel ] = true;
			$count++;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$map_dir = dirname( $map_path );
		if ( ! is_dir( $map_dir ) ) {
			wp_mkdir_p( $map_dir );
		}

		$written = file_put_contents( $map_path, serialize( $map ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $written ) {
			return new WP_Error( 'restored_map_write_failed', __( 'Failed to write restored files map.', 'admin-site-enhancements' ) );
		}

		return $count;
	}

	/**
	 * Load a restored-files map from disk.
	 *
	 * @since 8.7.0
	 *
	 * @param string $map_path Serialized map path.
	 * @return array|WP_Error Associative array map, or WP_Error.
	 */
	private function load_restored_files_map( $map_path ) {
		if ( empty( $map_path ) || ! file_exists( $map_path ) ) {
			return new WP_Error( 'restored_map_not_found', __( 'Restored files map not found.', 'admin-site-enhancements' ) );
		}

		$raw = file_get_contents( $map_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $raw || '' === $raw ) {
			return new WP_Error( 'restored_map_read_failed', __( 'Failed to read restored files map.', 'admin-site-enhancements' ) );
		}

		$map = @unserialize( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $map ) ) {
			return new WP_Error( 'restored_map_invalid', __( 'Restored files map is invalid.', 'admin-site-enhancements' ) );
		}

		return $map;
	}

	/**
	 * Deactivate active plugins that are not present in the restored wp-content map.
	 *
	 * This prevents subsequent chunked requests from loading partially deleted plugins
	 * during sync-delete, which can cause fatals before restore resumes.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restored_map_path Serialized restored-files map path.
	 * @return array|WP_Error Deactivation summary, or WP_Error.
	 */
	public function deactivate_plugins_missing_from_restored_map( $restored_map_path ) {
		$restored_map = $this->load_restored_files_map( $restored_map_path );
		if ( is_wp_error( $restored_map ) ) {
			return $restored_map;
		}

		$result = array(
			'active_removed'      => array(),
			'sitewide_removed'    => array(),
			'current_plugin_kept' => array(),
		);

		$active_plugins = get_option( 'active_plugins', array() );
		if ( ! is_array( $active_plugins ) ) {
			$active_plugins = array();
		}

		$current_plugin_dir = '';
		if ( defined( 'ASENHA_PATH' ) ) {
			$current_plugin_dir = basename( untrailingslashit( (string) ASENHA_PATH ) );
			$current_plugin_dir = strtolower( (string) $current_plugin_dir );
		}

		$updated_active_plugins = array();
		foreach ( $active_plugins as $plugin_file ) {
			$plugin_file = $this->sanitize_plugin_basename( $plugin_file );
			if ( '' === $plugin_file ) {
				continue;
			}

			$plugin_dir = strtolower( dirname( $plugin_file ) );
			if ( '' !== $current_plugin_dir && $plugin_dir === $current_plugin_dir ) {
				$updated_active_plugins[]        = $plugin_file;
				$result['current_plugin_kept'][] = $plugin_file;
				continue;
			}

			if ( isset( $restored_map[ 'plugins/' . $plugin_file ] ) ) {
				$updated_active_plugins[] = $plugin_file;
				continue;
			}

			$result['active_removed'][] = $plugin_file;
		}

		$active_plugins_changed = ( array_values( $updated_active_plugins ) !== array_values( $active_plugins ) );
		if ( $active_plugins_changed ) {
			update_option( 'active_plugins', array_values( $updated_active_plugins ) );
		}

		if ( is_multisite() ) {
			$sitewide_plugins = get_site_option( 'active_sitewide_plugins', array() );
			if ( ! is_array( $sitewide_plugins ) ) {
				$sitewide_plugins = array();
			}

			$sitewide_changed = false;
			foreach ( array_keys( $sitewide_plugins ) as $plugin_file ) {
				$normalized_plugin_file = $this->sanitize_plugin_basename( $plugin_file );
				if ( '' === $normalized_plugin_file ) {
					continue;
				}

				$plugin_dir = strtolower( dirname( $normalized_plugin_file ) );
				if ( '' !== $current_plugin_dir && $plugin_dir === $current_plugin_dir ) {
					$result['current_plugin_kept'][] = $normalized_plugin_file;
					continue;
				}

				if ( isset( $restored_map[ 'plugins/' . $normalized_plugin_file ] ) ) {
					continue;
				}

				unset( $sitewide_plugins[ $plugin_file ] );
				$sitewide_changed = true;
				$result['sitewide_removed'][] = $normalized_plugin_file;
			}

			if ( $sitewide_changed ) {
				update_site_option( 'active_sitewide_plugins', $sitewide_plugins );
			}
		}

		if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}

		$result['active_removed']   = array_values( array_unique( $result['active_removed'] ) );
		$result['sitewide_removed'] = array_values( array_unique( $result['sitewide_removed'] ) );
		$result['current_plugin_kept'] = array_values( array_unique( $result['current_plugin_kept'] ) );

		return $result;
	}

	/**
	 * Sanitize plugin basename relative to wp-content/plugins.
	 *
	 * @since 8.7.0
	 *
	 * @param string $plugin_file Plugin basename (e.g. foo/bar.php).
	 * @return string Sanitized basename or empty string when invalid.
	 */
	private function sanitize_plugin_basename( $plugin_file ) {
		$plugin_file = str_replace( '\\', '/', (string) $plugin_file );
		$plugin_file = ltrim( $plugin_file, '/' );
		$plugin_file = preg_replace( '#/+#', '/', $plugin_file );

		if ( '' === $plugin_file || preg_match( '#(^|/)\.\.(?:/|$)#', $plugin_file ) ) {
			return '';
		}

		if ( '.php' !== substr( strtolower( $plugin_file ), -4 ) ) {
			return '';
		}

		return (string) $plugin_file;
	}

	/**
	 * Whether a wp-content-relative path must not be sync-deleted.
	 *
	 * Migration/restore skip importing destination bootstrap drop-ins (and, on
	 * SQLite, the Studio/Playground MU integration). Those files are therefore
	 * absent from the restored-files map and would otherwise be queued as extras.
	 *
	 * @since 9.1.2
	 *
	 * @param string $normalized Forward-slash relative path from wp-content.
	 * @return bool True to keep the destination file.
	 */
	private function is_sync_delete_bootstrap_path_preserved( $normalized ) {
		$normalized = str_replace( '\\', '/', (string) $normalized );
		$normalized = ltrim( $normalized, '/' );

		if ( '' === $normalized ) {
			return false;
		}

		// Always keep a destination db.php drop-in (SQLite, HyperDB, etc.).
		if ( 'db.php' === $normalized ) {
			return true;
		}

		$is_mysql = true;
		if ( isset( $this->helper ) && method_exists( $this->helper, 'is_mysql_database' ) ) {
			$is_mysql = (bool) $this->helper->is_mysql_database();
		}

		if ( $is_mysql ) {
			return false;
		}

		if ( 'database' === $normalized || 0 === strpos( $normalized, 'database/' ) ) {
			return true;
		}

		if ( 0 === strpos( $normalized, 'mu-plugins/' ) && false !== stripos( $normalized, 'sqlite' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Build a deletion queue (JSONL) of destination wp-content files that are not present
	 * in the restored files map, respecting exclusion rules.
	 *
	 * @since 8.7.0
	 *
	 * @param string $destination_dir Destination wp-content directory (WP_CONTENT_DIR).
	 * @param string $restored_map_path Path to serialized restored files map.
	 * @param string $queue_path Queue file to write (JSONL of relative paths within wp-content).
	 * @return int|WP_Error Total queued deletions, or WP_Error.
	 */
	public function build_delete_queue_wp_content( $destination_dir, $restored_map_path, $queue_path ) {
		if ( ! is_dir( $destination_dir ) ) {
			return new WP_Error( 'invalid_destination', __( 'Destination directory does not exist.', 'admin-site-enhancements' ) );
		}

		$restored_map = $this->load_restored_files_map( $restored_map_path );
		if ( is_wp_error( $restored_map ) ) {
			return $restored_map;
		}

		$queue_dir = dirname( $queue_path );
		if ( ! is_dir( $queue_dir ) ) {
			wp_mkdir_p( $queue_dir );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'wb' );
		if ( false === $handle ) {
			return new WP_Error( 'queue_write_failed', __( 'Failed to create delete queue file.', 'admin-site-enhancements' ) );
		}

		$queued = 0;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $destination_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
					array( $this, 'filter_callback' )
				),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isDir() ) {
					continue;
				}

				$relative_path = $iterator->getSubPathName();
				$normalized    = str_replace( '\\', '/', $relative_path );

				// Never delete runtime/mapping artifacts (even if not in restored list).
				if ( 'asenha-restore-dirs.json' === $normalized || 'asenha-restore-dirs.json.tmp' === $normalized ) {
					continue;
				}

				// Never delete migration runtime mu-plugins during sync-delete.
				// The worker re-kicks migration when plugins fatal during bootstrap;
				// the quarantine guard keeps ASE-only active_plugins during mutation.
				if (
					'mu-plugins/000-asenha-migration-worker.php' === $normalized
					|| 'mu-plugins/000-asenha-migration-quarantine.php' === $normalized
				) {
					continue;
				}

				if ( $this->is_sync_delete_bootstrap_path_preserved( $normalized ) ) {
					continue;
				}

				if ( $this->is_wp_content_path_excluded( $normalized, true ) ) {
					continue;
				}

				// Keep restored files.
				if ( isset( $restored_map[ $relative_path ] ) ) {
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, wp_json_encode( $relative_path ) . "\n" );
				$queued++;
			}
		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return new WP_Error( 'queue_write_failed', $e->getMessage() );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return $queued;
	}

	/**
	 * Delete files from a deletion queue (JSONL) in chunks, resuming by byte offset.
	 *
	 * @since 8.7.0
	 *
	 * @param string $destination_dir Destination wp-content directory.
	 * @param string $queue_path Queue file path.
	 * @param int    $byte_offset Byte offset to resume.
	 * @param int    $max_files Max files to delete this call.
	 * @return array|WP_Error Chunk result array or WP_Error.
	 */
	public function delete_from_queue_chunked( $destination_dir, $queue_path, $byte_offset, $max_files ) {
		if ( ! is_dir( $destination_dir ) ) {
			return new WP_Error( 'invalid_destination', __( 'Destination directory does not exist.', 'admin-site-enhancements' ) );
		}
		if ( empty( $queue_path ) || ! file_exists( $queue_path ) ) {
			return new WP_Error( 'queue_not_found', __( 'Delete queue file not found.', 'admin-site-enhancements' ) );
		}

		$byte_offset = max( 0, (int) $byte_offset );
		$max_files   = max( 1, (int) $max_files );

		// Initialize WP_Filesystem.
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		$deleted_in_chunk = 0;
		$last_deleted     = '';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'queue_open_failed', __( 'Failed to open delete queue file.', 'admin-site-enhancements' ) );
		}
		if ( 0 !== $byte_offset ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
			fseek( $handle, $byte_offset );
		}

		while ( ! feof( $handle ) ) {
			if ( $deleted_in_chunk >= $max_files ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$relative_path = json_decode( $line, true );
			if ( empty( $relative_path ) || ! is_string( $relative_path ) ) {
				continue;
			}

			$dest_path = $destination_dir . '/' . $relative_path;
			if ( file_exists( $dest_path ) ) {
				$deleted = $wp_filesystem->delete( $dest_path, false, 'f' );
				if ( false === $deleted ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					return new WP_Error(
						'delete_failed',
						sprintf(
							/* translators: %s: relative file path */
							__( 'Failed to delete file: %s', 'admin-site-enhancements' ),
							$relative_path
						)
					);
				}

				// Best-effort: prune empty parent directories (e.g. deleted plugins/themes).
				$parent_rel = str_replace( '\\', '/', dirname( $relative_path ) );
				if ( '.' !== $parent_rel && DIRECTORY_SEPARATOR !== $parent_rel ) {
					$this->prune_empty_parent_directories( $destination_dir, $parent_rel, $wp_filesystem );
				}
			}

			$deleted_in_chunk++;
			$last_deleted = $relative_path;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_ftell
		$next_byte_offset = ftell( $handle );
		$done             = feof( $handle );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return array(
			'success'          => true,
			'deleted_in_chunk' => $deleted_in_chunk,
			'next_byte_offset' => (int) $next_byte_offset,
			'done'             => $done,
			'last_file'        => $last_deleted,
		);
	}

	/**
	 * Whether a staged theme directory contains at least one file.
	 *
	 * @since 9.1.3
	 *
	 * @param string $staged_dir Absolute staged theme directory.
	 * @return bool
	 */
	private function staged_theme_has_files( $staged_dir ) {
		if ( ! is_dir( $staged_dir ) ) {
			return false;
		}

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $staged_dir, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					return true;
				}
			}
		} catch ( Exception $e ) {
			return false;
		}

		return false;
	}

	/**
	 * Move a directory.
	 *
	 * Uses WP_Filesystem when it can move directories, then PHP rename.
	 * The caller restores the previous tree if this returns false.
	 *
	 * @since 9.1.3
	 *
	 * @param string $from          Source directory.
	 * @param string $to            Destination directory.
	 * @param object $wp_filesystem Filesystem instance, if initialized.
	 * @return bool
	 */
	private function move_theme_directory( $from, $to, $wp_filesystem ) {
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'move' ) ) {
			$moved = (bool) $wp_filesystem->move( $from, $to, true );
			if ( $moved ) {
				return true;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		return @rename( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Replace a live theme directory with a fully staged copy.
	 *
	 * The live directory stays in place until the staged tree is ready. If
	 * moving the staged tree into place fails, the previous live directory is
	 * put back. The previous tree is removed only after the swap succeeds.
	 *
	 * @since 9.1.3
	 *
	 * @param string $staged_dir      Absolute path of the staged theme directory.
	 * @param string $live_themes_dir Absolute path of wp-content/themes.
	 * @param string $slug            Theme directory slug.
	 * @return true|WP_Error
	 */
	public function commit_staged_theme_directory( $staged_dir, $live_themes_dir, $slug ) {
		$slug = (string) $slug;
		if ( ! $this->is_content_directory_slug( $slug ) ) {
			return new WP_Error(
				'theme_staging_commit_failed',
				__( 'Invalid theme directory slug.', 'admin-site-enhancements' )
			);
		}

		$staged_dir      = wp_normalize_path( untrailingslashit( (string) $staged_dir ) );
		$live_themes_dir = wp_normalize_path( untrailingslashit( (string) $live_themes_dir ) );
		if (
			'' === $staged_dir
			|| '' === $live_themes_dir
			|| preg_match( '#(^|/)\.\.(?:/|$)#', $staged_dir )
			|| preg_match( '#(^|/)\.\.(?:/|$)#', $live_themes_dir )
			|| basename( $staged_dir ) !== $slug
		) {
			return new WP_Error(
				'theme_staging_commit_failed',
				__( 'Invalid theme staging path.', 'admin-site-enhancements' )
			);
		}

		$live_dir = $live_themes_dir . '/' . $slug;
		if ( $staged_dir === $live_dir || 0 === strpos( $staged_dir, $live_dir . '/' ) ) {
			return new WP_Error(
				'theme_staging_commit_failed',
				__( 'Theme staging path overlaps the live theme directory.', 'admin-site-enhancements' )
			);
		}

		if ( ! $this->staged_theme_has_files( $staged_dir ) ) {
			return new WP_Error(
				'theme_staging_commit_failed',
				sprintf(
					/* translators: %s: theme directory slug */
					__( 'Staged theme directory is missing or empty for %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( ! is_dir( $live_themes_dir ) && ! wp_mkdir_p( $live_themes_dir ) ) {
			return new WP_Error(
				'theme_staging_commit_failed',
				__( 'Failed to create the WordPress themes directory.', 'admin-site-enhancements' )
			);
		}

		if ( file_exists( $live_dir ) && ! is_dir( $live_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error(
				'theme_staging_commit_failed',
				sprintf(
					/* translators: %s: theme directory slug */
					__( 'Live theme path exists but is not a directory: %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		$outgoing_suffix = function_exists( 'wp_generate_password' )
			? wp_generate_password( 8, false, false )
			: substr( bin2hex( random_bytes( 4 ) ), 0, 8 );
		$outgoing_suffix = preg_replace( '/[^A-Za-z0-9]/', '', (string) $outgoing_suffix );
		if ( '' === $outgoing_suffix ) {
			$outgoing_suffix = substr( bin2hex( random_bytes( 4 ) ), 0, 8 );
		}

		$outgoing_dir     = '';
		$live_moved_aside = false;
		if ( is_dir( $live_dir ) ) {
			$outgoing_dir = $live_dir . '.asenha-outgoing-' . $outgoing_suffix;
			if ( ! $this->move_theme_directory( $live_dir, $outgoing_dir, $wp_filesystem ) ) {
				return new WP_Error(
					'theme_staging_commit_failed',
					sprintf(
						/* translators: %s: theme directory slug */
						__( 'Failed to move the live theme directory aside: %s.', 'admin-site-enhancements' ),
						$slug
					)
				);
			}
			$live_moved_aside = true;
		}

		if ( ! $this->move_theme_directory( $staged_dir, $live_dir, $wp_filesystem ) ) {
			if ( $live_moved_aside && '' !== $outgoing_dir && is_dir( $outgoing_dir ) ) {
				$this->move_theme_directory( $outgoing_dir, $live_dir, $wp_filesystem );
			}

			return new WP_Error(
				'theme_staging_commit_failed',
				sprintf(
					/* translators: %s: theme directory slug */
					__( 'Failed to commit the staged theme directory: %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( '' !== $outgoing_dir && is_dir( $outgoing_dir ) ) {
			$this->delete_directory( $outgoing_dir );
		}

		return true;
	}

	/**
	 * Delete plugin and theme directories that are absent from the restored backup.
	 *
	 * Sync-delete skips hidden files, including LiteSpeed Cache's data/.htaccess.
	 * After the plugin's visible files are removed, the directory remains, so
	 * WordPress neither lists the plugin nor allows it to be installed again.
	 * This sweep removes those leftover directories, including dotfiles.
	 *
	 * Directories that contain any restored file are left in place. The running
	 * ASE plugin directories are always preserved. Additional plugin or theme
	 * directory names may be passed in $preserve.
	 *
	 * @since 9.1.3
	 *
	 * @param string $wp_content_dir   Destination wp-content directory.
	 * @param string $restored_map_path Serialized restored-files map path.
	 * @param array  $preserve          Optional. {
	 *     @type string[] $plugins Extra plugin directory names to keep.
	 *     @type string[] $themes  Theme directory names to keep, such as the
	 *                             migration quarantine theme.
	 * }
	 * @return true|WP_Error True on success, or WP_Error when a directory cannot be removed.
	 */
	public function delete_absent_plugin_and_theme_directories( $wp_content_dir, $restored_map_path, $preserve = array() ) {
		if ( ! is_dir( $wp_content_dir ) ) {
			return new WP_Error( 'invalid_destination', __( 'Destination directory does not exist.', 'admin-site-enhancements' ) );
		}

		$restored_map = $this->load_restored_files_map( $restored_map_path );
		if ( is_wp_error( $restored_map ) ) {
			return $restored_map;
		}

		$preserve         = is_array( $preserve ) ? $preserve : array();
		$preserve_plugins = isset( $preserve['plugins'] ) ? (array) $preserve['plugins'] : array();
		$preserve_themes  = isset( $preserve['themes'] ) ? (array) $preserve['themes'] : array();

		$roots = array(
			'plugins' => $this->get_preserved_plugin_directory_slug_map( $preserve_plugins ),
			'themes'  => $this->get_content_directory_slug_map( $preserve_themes ),
		);

		foreach ( $roots as $root => $preserved_slugs ) {
			$result = $this->delete_absent_child_directories(
				$wp_content_dir,
				$root,
				$this->get_restored_map_child_directory_slugs( $restored_map, $root ),
				$preserved_slugs
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Plugin directory names that must survive sync-delete.
	 *
	 * Always includes the ASE plugin folders used by free and pro installs.
	 * Extra names are merged in so a caller can preserve the live folder when
	 * its basename differs.
	 *
	 * @since 9.1.3
	 *
	 * @param array $extra Additional plugin directory names.
	 * @return array<string,bool> Slug lookup.
	 */
	private function get_preserved_plugin_directory_slug_map( $extra ) {
		$names = array(
			'admin-site-enhancements',
			'admin-site-enhancements-pro',
			'admin-site-enhancements-freemium',
		);

		if ( is_array( $extra ) ) {
			$names = array_merge( $names, $extra );
		}

		return $this->get_content_directory_slug_map( $names );
	}

	/**
	 * Build a lookup of valid content-directory slugs.
	 *
	 * @since 9.1.3
	 *
	 * @param array $slugs Raw directory names.
	 * @return array<string,bool> Slug lookup.
	 */
	private function get_content_directory_slug_map( $slugs ) {
		$map = array();
		foreach ( (array) $slugs as $slug ) {
			$slug = (string) $slug;
			if ( ! $this->is_content_directory_slug( $slug ) ) {
				continue;
			}
			$map[ $slug ] = true;
		}

		return $map;
	}

	/**
	 * Whether a plugin or theme directory name is safe to address.
	 *
	 * @since 9.1.3
	 *
	 * @param string $slug Directory name.
	 * @return bool
	 */
	private function is_content_directory_slug( $slug ) {
		$slug = (string) $slug;
		if ( '' === $slug || ( isset( $slug[0] ) && '.' === $slug[0] ) ) {
			return false;
		}

		return (bool) preg_match( '/^[A-Za-z0-9._-]+$/', $slug );
	}

	/**
	 * Directory slugs under a wp-content root that appear in the restored-files map.
	 *
	 * A slug is present when any map path is `{root}/{slug}/...`. Single-file
	 * plugins (`plugins/hello.php`) do not count as directories.
	 *
	 * @since 9.1.3
	 *
	 * @param array  $restored_map Restored files map.
	 * @param string $root         `plugins` or `themes`.
	 * @return array<string,bool> Slug lookup.
	 */
	private function get_restored_map_child_directory_slugs( $restored_map, $root ) {
		$slugs  = array();
		$prefix = $root . '/';

		foreach ( array_keys( (array) $restored_map ) as $path ) {
			$path = str_replace( '\\', '/', (string) $path );
			$path = ltrim( $path, '/' );
			if ( 0 !== strpos( $path, $prefix ) ) {
				continue;
			}

			$rest  = substr( $path, strlen( $prefix ) );
			$slash = strpos( $rest, '/' );
			if ( false === $slash || 0 === $slash ) {
				continue;
			}

			$slug = substr( $rest, 0, $slash );
			if ( ! $this->is_content_directory_slug( $slug ) ) {
				continue;
			}

			$slugs[ $slug ] = true;
		}

		return $slugs;
	}

	/**
	 * Delete direct child directories of a wp-content root that are not in the restored map.
	 *
	 * @since 9.1.3
	 *
	 * @param string              $wp_content_dir  Destination wp-content directory.
	 * @param string              $root            `plugins` or `themes`.
	 * @param array<string,bool>  $present_slugs   Slugs that exist in the restored map.
	 * @param array<string,bool>  $preserved_slugs Slugs that must be kept even when absent.
	 * @return true|WP_Error
	 */
	private function delete_absent_child_directories( $wp_content_dir, $root, $present_slugs, $preserved_slugs ) {
		$abs_root = wp_normalize_path( untrailingslashit( (string) $wp_content_dir ) . '/' . $root );
		if ( ! is_dir( $abs_root ) ) {
			return true;
		}

		$parent_real = realpath( $abs_root );
		if ( false === $parent_real ) {
			return new WP_Error(
				'directory_read_failed',
				sprintf(
					/* translators: %s: wp-content relative directory */
					__( 'Failed to read directory: %s', 'admin-site-enhancements' ),
					$root
				)
			);
		}

		$parent_prefix = trailingslashit( wp_normalize_path( $parent_real ) );

		try {
			$iterator = new DirectoryIterator( $abs_root );
		} catch ( Exception $e ) {
			return new WP_Error(
				'directory_read_failed',
				sprintf(
					/* translators: %s: wp-content relative directory */
					__( 'Failed to read directory: %s', 'admin-site-enhancements' ),
					$root
				)
			);
		}

		$to_delete = array();
		foreach ( $iterator as $item ) {
			if ( ! $item->isDir() || $item->isDot() ) {
				continue;
			}

			$entry = $item->getFilename();
			if ( ! $this->is_content_directory_slug( $entry ) ) {
				continue;
			}

			if ( isset( $preserved_slugs[ $entry ] ) || isset( $present_slugs[ $entry ] ) ) {
				continue;
			}

			$to_delete[] = array(
				'entry' => $entry,
				'child' => $item->getPathname(),
			);
		}

		foreach ( $to_delete as $target ) {
			$entry      = $target['entry'];
			$child      = $target['child'];
			$relative   = $root . '/' . $entry;
			$child_real = realpath( $child );
			if ( false === $child_real ) {
				return new WP_Error(
					'delete_failed',
					sprintf(
						/* translators: %s: wp-content relative directory */
						__( 'Failed to delete directory: %s', 'admin-site-enhancements' ),
						$relative
					)
				);
			}

			$child_norm = trailingslashit( wp_normalize_path( $child_real ) );
			if ( 0 !== strpos( $child_norm, $parent_prefix ) ) {
				return new WP_Error(
					'delete_failed',
					sprintf(
						/* translators: %s: wp-content relative directory */
						__( 'Failed to delete directory: %s', 'admin-site-enhancements' ),
						$relative
					)
				);
			}

			if ( ! $this->delete_directory( $child ) ) {
				return new WP_Error(
					'delete_failed',
					sprintf(
						/* translators: %s: wp-content relative directory */
						__( 'Failed to delete directory: %s', 'admin-site-enhancements' ),
						$relative
					)
				);
			}

			clearstatcache( true, $child );
			if ( is_dir( $child ) ) {
				return new WP_Error(
					'delete_failed',
					sprintf(
						/* translators: %s: wp-content relative directory */
						__( 'Failed to delete directory: %s', 'admin-site-enhancements' ),
						$relative
					)
				);
			}
		}

		return true;
	}

	/**
	 * Prune empty parent directories after a file delete (best-effort).
	 *
	 * Stops at the wp-content root and never traverses outside destination.
	 *
	 * @param string $destination_dir Destination wp-content directory.
	 * @param string $parent_rel_dir  Parent directory relative to wp-content.
	 * @param object $wp_filesystem   Initialized WP_Filesystem instance.
	 * @return void
	 */
	private function prune_empty_parent_directories( $destination_dir, $parent_rel_dir, $wp_filesystem ) {
		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'dirlist' ) ) {
			return;
		}

		$destination_root = wp_normalize_path( untrailingslashit( (string) $destination_dir ) );
		$parent_rel_dir   = str_replace( '\\', '/', (string) $parent_rel_dir );
		$parent_rel_dir   = trim( $parent_rel_dir, '/' );

		if ( '' === $destination_root || '' === $parent_rel_dir ) {
			return;
		}

		$destination_prefix = trailingslashit( $destination_root );

		while ( '' !== $parent_rel_dir && '.' !== $parent_rel_dir && DIRECTORY_SEPARATOR !== $parent_rel_dir ) {
			if ( preg_match( '#(^|/)\.\.(?:/|$)#', $parent_rel_dir ) ) {
				break;
			}

			if ( $this->is_excluded_wp_content_directory_for_prune( $parent_rel_dir ) ) {
				break;
			}

			$abs_dir = wp_normalize_path( $destination_root . '/' . $parent_rel_dir );

			if ( 0 !== strpos( trailingslashit( $abs_dir ), $destination_prefix ) ) {
				break;
			}

			if ( ! is_dir( $abs_dir ) ) {
				break;
			}

			$children = $wp_filesystem->dirlist( $abs_dir, true, false );
			if ( false === $children || ! is_array( $children ) ) {
				break;
			}

			if ( ! empty( $children ) ) {
				break;
			}

			$removed = $wp_filesystem->delete( $abs_dir, false, 'd' );
			if ( false === $removed ) {
				break;
			}

			$parent_rel_dir = trim( str_replace( '\\', '/', dirname( $parent_rel_dir ) ), '/' );
		}
	}

	/**
	 * Determine whether pruning should stop for a wp-content relative directory path.
	 *
	 * @param string $wp_content_rel_dir Directory path relative to wp-content.
	 * @return bool
	 */
	private function is_excluded_wp_content_directory_for_prune( $wp_content_rel_dir ) {
		$wp_content_rel_dir = str_replace( '\\', '/', (string) $wp_content_rel_dir );
		$wp_content_rel_dir = trim( $wp_content_rel_dir, '/' );

		if ( '' === $wp_content_rel_dir ) {
			return false;
		}

		$backup_dir_prefix = strtolower( (string) $this->helper->get_backup_dir_prefix() );
		$segments          = explode( '/', $wp_content_rel_dir );

		foreach ( $segments as $idx => $seg ) {
			$seg = trim( (string) $seg );
			if ( '' === $seg ) {
				continue;
			}

			// Hidden directories are always excluded.
			if ( isset( $seg[0] ) && '.' === $seg[0] ) {
				return true;
			}

			$seg_lower = strtolower( $seg );
			if ( 'cache' === $seg_lower || 'upgrade' === $seg_lower ) {
				// Top-level wp-content/cache and wp-content/upgrade only.
				if ( 0 === (int) $idx ) {
					return true;
				}
				continue;
			}

			if ( in_array( $seg_lower, $this->excluded_directories, true ) ) {
				return true;
			}

			// Exclude dynamically suffixed ASE backup directories (asenha-backups-*).
			if ( '' !== $backup_dir_prefix && 0 === strpos( $seg_lower, $backup_dir_prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete directory recursively
	 *
	 * @param string $directory Directory to delete.
	 * @return bool True on success.
	 */
	public function delete_directory( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return true;
		}

		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		return $wp_filesystem->delete( $directory, true );
	}

	/**
	 * Get directory size
	 *
	 * @param string $directory Directory path.
	 * @return int Size in bytes.
	 */
	public function get_directory_size( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return 0;
		}

		$size = 0;
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			$size += $file->getSize();
		}

		return $size;
	}

	/**
	 * Set excluded directories
	 *
	 * @param array $directories Array of directory names to exclude.
	 */
	public function set_excluded_directories( $directories ) {
		$this->excluded_directories = array_merge( $this->excluded_directories, $directories );
	}

	/**
	 * Get excluded directories
	 *
	 * @return array Array of excluded directory names.
	 */
	public function get_excluded_directories() {
		return $this->excluded_directories;
	}

	/**
	 * Set excluded files
	 *
	 * @param array $files Array of file names to exclude.
	 */
	public function set_excluded_files( $files ) {
		$this->excluded_files = array_merge( $this->excluded_files, $files );
	}

	/**
	 * Get excluded files
	 *
	 * @return array Array of excluded file names.
	 */
	public function get_excluded_files() {
		return $this->excluded_files;
	}

	/**
	 * Replace ABSPATH wordfence-waf.php with a no-op migration gate.
	 *
	 * Moves the existing loader to a backup basename, then writes a minimal
	 * PHP gate at the original path so an active auto_prepend_file keeps
	 * resolving to a known-safe file.
	 *
	 * @since 8.9.1
	 *
	 * @param string $backup_basename Destination basename for the original loader
	 *                                (e.g. wordfence-waf.php.asenha-migration.bak).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function install_wordfence_migration_gate( $backup_basename ) {
		$backup_basename = (string) $backup_basename;
		if ( 'wordfence-waf.php.asenha-migration.bak' !== $backup_basename ) {
			return new WP_Error(
				'waf_gate_invalid_backup',
				__( 'Invalid Wordfence migration gate backup filename.', 'admin-site-enhancements' )
			);
		}

		$source_path = trailingslashit( ABSPATH ) . 'wordfence-waf.php';
		$backup_path = trailingslashit( ABSPATH ) . $backup_basename;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) ) {
			return new WP_Error(
				'waf_gate_filesystem_unavailable',
				__( 'WordPress filesystem API is unavailable.', 'admin-site-enhancements' )
			);
		}

		$source_exists = method_exists( $wp_filesystem, 'exists' )
			? (bool) $wp_filesystem->exists( $source_path )
			: file_exists( $source_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

		if ( ! $source_exists ) {
			return new WP_Error(
				'waf_gate_source_missing',
				__( 'Wordfence WAF loader was not found in the site root.', 'admin-site-enhancements' )
			);
		}

		$backup_exists = method_exists( $wp_filesystem, 'exists' )
			? (bool) $wp_filesystem->exists( $backup_path )
			: file_exists( $backup_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

		if ( ! $backup_exists ) {
			$moved = false;
			if ( method_exists( $wp_filesystem, 'move' ) ) {
				$moved = (bool) $wp_filesystem->move( $source_path, $backup_path, true );
			}
			if ( ! $moved ) {
				return new WP_Error(
					'waf_gate_move_failed',
					__( 'Failed to back up the Wordfence WAF loader before installing the migration gate.', 'admin-site-enhancements' )
				);
			}
		}

		$gate_contents = "<?php\n"
			. "/**\n"
			. " * ASE Migration: temporary Wordfence WAF gate (auto-generated).\n"
			. " *\n"
			. " * Wordfence Extended Protection is paused. Re-optimize Wordfence\n"
			. " * after validating the migrated site.\n"
			. " *\n"
			. " * @package Admin_and_Site_Enhancements\n"
			. " */\n"
			. "// Intentionally empty: prevents loading a half-replaced Wordfence plugin tree.\n";

		$written = false;
		if ( method_exists( $wp_filesystem, 'put_contents' ) ) {
			$written = (bool) $wp_filesystem->put_contents( $source_path, $gate_contents, FS_CHMOD_FILE );
		}

		if ( ! $written ) {
			return new WP_Error(
				'waf_gate_write_failed',
				__( 'Failed to write the Wordfence migration gate.', 'admin-site-enhancements' )
			);
		}

		return true;
	}

	/**
	 * Rename live destination bootstrap drop-ins aside for migration safety.
	 *
	 * @since 8.9.1
	 *
	 * @param string[] $preserve Optional. Basenames to leave in place (e.g. db.php on SQLite).
	 * @return array{renamed:string[],skipped:string[],errors:string[]} Result lists of basenames.
	 */
	public function neutralize_destination_bootstrap_dropins( $preserve = array() ) {
		$dropins = array(
			'object-cache.php',
			'advanced-cache.php',
			'db.php',
			'sunrise.php',
			'maintenance.php',
			'php-error.php',
			'fatal-error-handler.php',
			'blog-deleted.php',
			'blog-inactive.php',
			'blog-suspended.php',
		);

		$preserve = array_values(
			array_filter(
				array_map( 'strtolower', array_map( 'strval', (array) $preserve ) )
			)
		);

		$result = array(
			'renamed' => array(),
			'skipped' => array(),
			'errors'  => array(),
		);

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'move' ) ) {
			$result['errors'][] = 'filesystem_unavailable';
			return $result;
		}

		$wp_content = trailingslashit( WP_CONTENT_DIR );
		foreach ( $dropins as $basename ) {
			if ( in_array( strtolower( (string) $basename ), $preserve, true ) ) {
				$result['skipped'][] = $basename;
				continue;
			}

			$source = $wp_content . $basename;
			$backup = $source . '.asenha-migration.bak';

			$source_exists = method_exists( $wp_filesystem, 'exists' )
				? (bool) $wp_filesystem->exists( $source )
				: file_exists( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$backup_exists = method_exists( $wp_filesystem, 'exists' )
				? (bool) $wp_filesystem->exists( $backup )
				: file_exists( $backup ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

			if ( ! $source_exists ) {
				if ( $backup_exists ) {
					$result['skipped'][] = $basename;
				}
				continue;
			}

			if ( $backup_exists ) {
				// Already neutralized in a prior chunk; leave backup, remove live if still present.
				$wp_filesystem->move( $source, $backup, true );
				$result['renamed'][] = $basename;
				continue;
			}

			if ( $wp_filesystem->move( $source, $backup, true ) ) {
				$result['renamed'][] = $basename;
			} else {
				$result['errors'][] = $basename;
			}
		}

		return $result;
	}

	/**
	 * Rename non-ASE destination mu-plugins aside for migration safety.
	 *
	 * Preserves ASE-generated migration worker/quarantine MU plugins.
	 *
	 * @since 8.9.1
	 *
	 * @param string[] $preserve Optional. Basenames (or substrings, case-insensitive) to leave in place.
	 * @return array{renamed:string[],skipped:string[],errors:string[]} Result lists of basenames.
	 */
	public function neutralize_destination_mu_plugins( $preserve = array() ) {
		$result = array(
			'renamed' => array(),
			'skipped' => array(),
			'errors'  => array(),
		);

		$mu_dir = trailingslashit( WP_CONTENT_DIR ) . 'mu-plugins';
		if ( ! is_dir( $mu_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			return $result;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'move' ) ) {
			$result['errors'][] = 'filesystem_unavailable';
			return $result;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir
		$entries = @scandir( $mu_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $entries ) ) {
			return $result;
		}

		$preserve = array_values(
			array_filter(
				array_map( 'strtolower', array_map( 'strval', (array) $preserve ) )
			)
		);

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			// Preserve ASE-generated migration MU plugins (000-asenha-migration-*.php).
			if ( 0 === strpos( $entry, '000-asenha-migration-' ) && '.php' === substr( $entry, -4 ) ) {
				$result['skipped'][] = $entry;
				continue;
			}
			$entry_lower = strtolower( (string) $entry );
			$preserve_mu = false;
			foreach ( $preserve as $needle ) {
				if ( '' !== $needle && false !== strpos( $entry_lower, $needle ) ) {
					$preserve_mu = true;
					break;
				}
			}
			if ( $preserve_mu ) {
				$result['skipped'][] = $entry;
				continue;
			}
			if ( false !== strpos( $entry, '.asenha-migration.bak' ) ) {
				$result['skipped'][] = $entry;
				continue;
			}

			$source = trailingslashit( $mu_dir ) . $entry;
			if ( is_dir( $source ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
				// Only rename top-level PHP loaders; directory MU plugins are rare and
				// typically loaded via a sibling PHP file which we rename separately.
				continue;
			}

			$backup = $source . '.asenha-migration.bak';
			$source_exists = method_exists( $wp_filesystem, 'exists' )
				? (bool) $wp_filesystem->exists( $source )
				: file_exists( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$backup_exists = method_exists( $wp_filesystem, 'exists' )
				? (bool) $wp_filesystem->exists( $backup )
				: file_exists( $backup ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

			if ( ! $source_exists ) {
				if ( $backup_exists ) {
					$result['skipped'][] = $entry;
				}
				continue;
			}

			if ( $wp_filesystem->move( $source, $backup, true ) ) {
				$result['renamed'][] = $entry;
			} else {
				$result['errors'][] = $entry;
			}
		}

		return $result;
	}
}
