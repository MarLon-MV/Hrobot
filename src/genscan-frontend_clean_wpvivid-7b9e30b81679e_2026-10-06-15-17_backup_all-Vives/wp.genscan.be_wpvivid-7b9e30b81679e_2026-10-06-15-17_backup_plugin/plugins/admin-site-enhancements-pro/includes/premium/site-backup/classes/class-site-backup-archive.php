<?php
/**
 * Site Backup Archive Handler Class
 *
 * Handles ZIP archive creation and extraction with smart compression.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Archive
 */
class ASENHA_Site_Backup_Archive {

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
	}

	/**
	 * Directory names (under wp-content) that should never be restored or considered
	 * for deletion during "sync" restores.
	 *
	 * These mirror the backup exclusions in ASENHA_Site_Backup_File_Handler to avoid:
	 * - restoring huge caches/backups that are intentionally excluded from archives
	 * - deleting runtime progress artifacts which would break restore polling
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $wp_content_excluded_directories = array(
		'cache',
		'upgrade',
		'updraft',
		'backup',
		'backups',
		'wflogs',
		'ai1wm-backups',
		'backupwordpress',
		'pb_backupbuddy',
		'asenha-backups',
		'asenha-restore-progress',
		'asenha-migration-progress',
	);

	/**
	 * File basenames (anywhere under wp-content) that should never be restored.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $wp_content_excluded_basenames = array(
		'.htaccess',
		'wp-config.php',
		'debug.log',
		'error_log',
		'asenha-restore-dirs.json',
		'asenha-restore-dirs.json.tmp',
		'.git',
		'.gitignore',
		'.DS_Store',
		'Thumbs.db',
	);

	/**
	 * Relative path prefixes (within wp-content) that should not be restored.
	 *
	 * This is a runtime-configurable exclusion list intended for narrow, contextual
	 * cases (e.g., migration imports should not overwrite the currently-running ASE
	 * plugin files mid-migration).
	 *
	 * Prefixes should be given as `wp-content` relative paths WITHOUT a leading slash,
	 * e.g. `plugins/admin-site-enhancements-freemium/`.
	 *
	 * @since 8.7.0
	 *
	 * @var string[]
	 */
	private $wp_content_excluded_path_prefixes = array();

	/**
	 * Exact relative paths (within wp-content) that should not be restored.
	 *
	 * Unlike prefixes, these match only the exact relative path (e.g. `object-cache.php`)
	 * and do not match identically named files nested under plugins/themes.
	 *
	 * @since 8.9.1
	 *
	 * @var string[]
	 */
	private $wp_content_excluded_exact_paths = array();

	/**
	 * Directory name under a backup dir used to stage plugin-directory extracts
	 * before atomically replacing the live plugins/{slug} tree.
	 *
	 * @since 8.9.1
	 */
	const INCOMING_EXTRACT_DIRNAME = 'incoming-extract';

	/**
	 * Add wp-content relative path prefixes to exclude from restore.
	 *
	 * @since 8.7.0
	 *
	 * @param array $prefixes Array of `wp-content` relative prefixes (no leading slash).
	 * @return void
	 */
	public function add_wp_content_excluded_path_prefixes( $prefixes ) {
		if ( ! is_array( $prefixes ) ) {
			return;
		}

		foreach ( $prefixes as $prefix ) {
			$prefix = str_replace( '\\', '/', (string) $prefix );
			$prefix = ltrim( $prefix, '/' );
			if ( '' === $prefix ) {
				continue;
			}

			// Normalize to directory-style prefixes for stable starts-with checks.
			if ( '/' !== substr( $prefix, -1 ) ) {
				$prefix .= '/';
			}

			$this->wp_content_excluded_path_prefixes[] = $prefix;
		}

		$this->wp_content_excluded_path_prefixes = array_values(
			array_unique( array_filter( $this->wp_content_excluded_path_prefixes ) )
		);
	}

	/**
	 * Add exact wp-content relative paths to exclude from restore.
	 *
	 * @since 8.9.1
	 *
	 * @param array $paths Array of exact `wp-content` relative paths (no leading slash).
	 * @return void
	 */
	public function add_wp_content_excluded_exact_paths( $paths ) {
		if ( ! is_array( $paths ) ) {
			return;
		}

		foreach ( $paths as $path ) {
			$path = str_replace( '\\', '/', (string) $path );
			$path = ltrim( $path, '/' );
			if ( '' === $path || '/' === substr( $path, -1 ) ) {
				continue;
			}
			$this->wp_content_excluded_exact_paths[] = $path;
		}

		$this->wp_content_excluded_exact_paths = array_values(
			array_unique( array_filter( $this->wp_content_excluded_exact_paths ) )
		);
	}

	/**
	 * Compression ratio estimate for compressible files.
	 * Text-based files typically compress to ~30-40% of original size.
	 *
	 * @var float
	 */
	const COMPRESSION_RATIO = 0.267;

	/**
	 * Number of files to add per batch before closing archive to check size.
	 * Lower = more frequent progress updates but slower overall (more open/close cycles).
	 * Higher = faster but less frequent updates.
	 *
	 * @var int
	 */
	const FILES_PER_BATCH = 250;

	/**
	 * Number of files to process before checking for cancellation.
	 * This is more frequent than FILES_PER_BATCH to ensure responsive cancellation.
	 * The callback is called with zip_size = -1 to indicate cancellation check only.
	 *
	 * @var int
	 */
	const CANCELLATION_CHECK_INTERVAL = 10;

	/**
	 * Number of files to add before closing/reopening the archive during append_from_queue().
	 * This allows intermediate progress updates by flushing data to disk and getting actual ZIP size.
	 * Lower = more frequent updates but slower (more open/close cycles).
	 * Higher = faster but less frequent updates.
	 *
	 * @since 8.7.0
	 *
	 * @var int
	 */
	const INTERMEDIATE_FLUSH_INTERVAL = 50;

	/**
	 * Normalize archive encryption context.
	 *
	 * @since 8.7.0
	 *
	 * @param array $archive_encryption Encryption settings.
	 * @return array
	 */
	private function normalize_archive_encryption_context( $archive_encryption ) {
		$archive_encryption = is_array( $archive_encryption ) ? $archive_encryption : array();
		$enabled            = ! empty( $archive_encryption['enabled'] );
		$passphrase         = isset( $archive_encryption['passphrase'] ) ? (string) $archive_encryption['passphrase'] : '';

		return array(
			'enabled'    => (bool) $enabled && '' !== $passphrase,
			'passphrase' => $passphrase,
		);
	}

	/**
	 * Determine if host ZipArchive supports AES entry encryption.
	 *
	 * @since 8.7.0
	 *
	 * @return bool
	 */
	private function is_zip_aes_encryption_supported() {
		return class_exists( 'ZipArchive' )
			&& defined( 'ZipArchive::EM_AES_256' )
			&& method_exists( 'ZipArchive', 'setEncryptionName' )
			&& method_exists( 'ZipArchive', 'setPassword' );
	}

	/**
	 * Determine whether a specific ZIP entry should be encrypted.
	 *
	 * Manifest stays plaintext for metadata preflight and multipart preview flows.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path ZIP entry path.
	 * @return bool
	 */
	private function should_encrypt_archive_entry( $relative_path ) {
		return ( 'manifest.json' !== (string) $relative_path );
	}

	/**
	 * Choose ZipArchive compression method for a file (DEFLATE vs STORE).
	 *
	 * When high-compatibility mode is enabled, large `.js` / `.css` files are stored without
	 * DEFLATE to reduce CPU/libzip work during `ZipArchive::close()` on shared or low-resource hosts.
	 *
	 * @since 8.7.0
	 *
	 * @param string   $absolute_path          Server path to the source file.
	 * @param string   $relative_path          Path inside the ZIP.
	 * @param int      $entry_size             File size in bytes.
	 * @param string[] $no_compress_extensions Extensions that are always stored (no compression).
	 * @return int ZipArchive::CM_DEFLATE or ZipArchive::CM_STORE.
	 */
	private function get_archive_entry_compression_method( $absolute_path, $relative_path, $entry_size, $no_compress_extensions ) {
		$absolute_path          = (string) $absolute_path;
		$relative_path          = (string) $relative_path;
		$entry_size             = max( 0, (int) $entry_size );
		$no_compress_extensions = is_array( $no_compress_extensions ) ? $no_compress_extensions : array();

		$extension = strtolower( pathinfo( $absolute_path, PATHINFO_EXTENSION ) );
		if ( in_array( $extension, $no_compress_extensions, true ) ) {
			return ZipArchive::CM_STORE;
		}

		$threshold = 0;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$threshold = (int) asenha_site_backup_get_high_compatibility_value( 'archive_store_large_asset_bytes', 0 );
		}

		/**
		 * Minimum file size (bytes) for storing large JS/CSS without DEFLATE when high-compatibility mode is on.
		 *
		 * Return `0` or a negative value to disable this behavior (falls back to DEFLATE for those files).
		 *
		 * @since 8.7.0
		 *
		 * @param int    $threshold    Bytes from high-compatibility settings (0 when mode is off).
		 * @param string $extension    Lowercase file extension.
		 * @param string $absolute_path Absolute filesystem path.
		 * @param string $relative_path ZIP entry path.
		 * @param int    $entry_size   File size in bytes.
		 */
		$threshold = (int) apply_filters( 'asenha_site_backup_archive_store_large_asset_min_bytes', $threshold, $extension, $absolute_path, $relative_path, $entry_size );
		$threshold = max( 0, $threshold );

		if (
			$threshold > 0
			&& $entry_size >= $threshold
			&& in_array( $extension, array( 'js', 'css' ), true )
		) {
			return ZipArchive::CM_STORE;
		}

		return ZipArchive::CM_DEFLATE;
	}

	/**
	 * Get a stable diagnostic label for a ZipArchive compression method.
	 *
	 * @since 8.7.0
	 *
	 * @param int $compression_method ZipArchive compression method.
	 * @return string
	 */
	private function get_archive_compression_method_label( $compression_method ) {
		$compression_method = (int) $compression_method;
		if ( ZipArchive::CM_STORE === $compression_method ) {
			return 'store';
		}
		if ( ZipArchive::CM_DEFLATE === $compression_method ) {
			return 'deflate';
		}

		return 'method_' . $compression_method;
	}

	/**
	 * Default text-like extensions eligible for optional addFromString with DEFLATE.
	 *
	 * @since 8.7.0
	 *
	 * @return string[]
	 */
	private function get_add_from_string_text_eligible_extensions() {
		$list = array( 'txt', 'json', 'xml', 'csv', 'log', 'md', 'html', 'htm', 'js', 'css', 'map', 'svg' );
		$list = (array) apply_filters( 'asenha_site_backup_archive_add_from_string_text_extensions', $list );
		$list = array_map( 'strtolower', $list );
		return array_values( array_unique( array_filter( array_map( 'strval', $list ) ) ) );
	}

	/**
	 * When high-compatibility mode is on, choose addFile() vs addFromString() for an entry.
	 *
	 * @since 8.7.0
	 *
	 * @param string   $absolute_path     Source path.
	 * @param string   $relative_path     ZIP entry name.
	 * @param int      $entry_size        File size in bytes.
	 * @param int      $compression_method ZipArchive::CM_DEFLATE or CM_STORE.
	 * @param bool     $zip_diagnostic_mode Whether backup ZIP diagnostic mode is on.
	 * @return array{strategy:string,max_read_bytes:int} strategy is add_file, add_from_string_store, or add_from_string_text.
	 */
	private function resolve_archive_add_entry( $absolute_path, $relative_path, $entry_size, $compression_method, $zip_diagnostic_mode = false ) {
		$out = array(
			'strategy'       => 'add_file',
			'max_read_bytes' => 0,
			'reason'         => 'default_add_file',
		);
		$high_compatibility_enabled = ( function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' ) && asenha_site_backup_is_high_compatibility_mode_enabled() );
		$zip_diagnostic_mode        = (bool) $zip_diagnostic_mode;

		if ( ! $high_compatibility_enabled && ! $zip_diagnostic_mode ) {
			$out['reason'] = 'high_compatibility_disabled';
			return $out;
		}

		$entry_size             = max( 0, (int) $entry_size );
		$compression_method     = (int) $compression_method;
		$absolute_path          = (string) $absolute_path;
		$relative_path          = (string) $relative_path;
		$extension              = strtolower( pathinfo( $absolute_path, PATHINFO_EXTENSION ) );

		$store_max = $zip_diagnostic_mode ? 256 * 1024 : 0;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$store_max = (int) asenha_site_backup_get_high_compatibility_value( 'archive_add_from_string_max_bytes', $store_max );
		}
		/**
		 * Max file size to read for addFromString when the entry is stored (CM_STORE).
		 *
		 * @since 8.7.0
		 *
		 * @param int    $max_bytes     From high-compatibility settings (0 when off).
		 * @param int    $compression_method CM_STORE or CM_DEFLATE.
		 * @param string $extension     Lowercase extension.
		 * @param string $absolute_path Absolute path.
		 * @param string $relative_path ZIP path.
		 * @param int    $entry_size   Bytes.
		 * @param bool   $zip_diagnostic_mode Whether ZIP diagnostic mode is active.
		 */
		$store_max = (int) apply_filters( 'asenha_site_backup_archive_add_from_string_max_bytes', $store_max, $compression_method, $extension, $absolute_path, $relative_path, $entry_size, $zip_diagnostic_mode );
		$store_max = max( 0, $store_max );

		if ( ZipArchive::CM_STORE === $compression_method && $entry_size > 0 && $entry_size <= $store_max ) {
			$out['strategy']       = 'add_from_string_store';
			$out['max_read_bytes'] = $store_max;
			$out['reason']         = $high_compatibility_enabled ? 'high_compatibility_stored_snapshot' : 'diagnostic_stored_snapshot';
			return $out;
		}

		$text_max = 0;
		if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$text_max = (int) asenha_site_backup_get_high_compatibility_value( 'archive_add_from_string_text_max_bytes', 0 );
		}
		/**
		 * Max file size for optional addFromString on small DEFLATE text-like files.
		 *
		 * @since 8.7.0
		 *
		 * @param int    $max_bytes     From settings, default 0 (disabled).
		 * @param string $extension
		 * @param string $absolute_path
		 * @param string $relative_path
		 * @param int    $entry_size
		 * @param bool   $zip_diagnostic_mode
		 */
		$text_max = (int) apply_filters( 'asenha_site_backup_archive_add_from_string_text_max_bytes', $text_max, $extension, $absolute_path, $relative_path, $entry_size, $zip_diagnostic_mode );
		$text_max = max( 0, $text_max );
		$text_exts = $this->get_add_from_string_text_eligible_extensions();

		if ( ZipArchive::CM_DEFLATE === $compression_method
			&& $text_max > 0
			&& $entry_size > 0
			&& $entry_size <= $text_max
			&& in_array( $extension, $text_exts, true )
		) {
			$out['strategy']       = 'add_from_string_text';
			$out['max_read_bytes'] = $text_max;
			$out['reason']         = 'high_compatibility_text_snapshot';
		}
		return $out;
	}

	/**
	 * Read a local file into a string with a max byte cap (for addFromString snapshot path).
	 *
	 * @since 8.7.0
	 *
	 * @param string $absolute_path Server path.
	 * @param int    $max_bytes     Maximum bytes to allow (inclusive); must be >= file size.
	 * @return string|WP_Error
	 */
	private function read_local_file_into_string_capped( $absolute_path, $max_bytes ) {
		$path = (string) $absolute_path;
		$max  = max( 0, (int) $max_bytes );
		if ( '' === $path || $max <= 0 ) {
			return new WP_Error( 'asenha_zip_read_cap', 'Invalid read cap.' );
		}
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'asenha_zip_read_inaccessible', 'File not readable for snapshot read.' );
		}
		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_read_file_size
		if ( $size < 0 || $size > $max ) {
			return new WP_Error( 'asenha_zip_read_too_large', 'File size exceeds addFromString cap.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'asenha_zip_read_open', 'Failed to open file for addFromString.' );
		}
		$out     = '';
		$left    = $size;
		while ( $left > 0 ) {
			$chunk_n = (int) min( 1024 * 1024, $left );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $handle, $chunk_n );
			if ( false === $chunk || strlen( $chunk ) !== $chunk_n ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				return new WP_Error( 'asenha_zip_read_incomplete', 'Incomplete read for addFromString.' );
			}
			$out  .= $chunk;
			$left -= $chunk_n;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		if ( strlen( $out ) !== $size ) {
			return new WP_Error( 'asenha_zip_read_mismatch', 'Size mismatch after read for addFromString.' );
		}
		return $out;
	}

	/**
	 * Add one file to an open ZipArchive using high-compatibility add strategy.
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip
	 * @param string     $absolute_path
	 * @param string     $relative_path
	 * @param array      $add_entry     From resolve_archive_add_entry().
	 * @return array{ok:bool,add_strategy:string,reason?:string,wp_error?:WP_Error}
	 */
	private function add_zip_entry_with_high_compat_strategy( $zip, $absolute_path, $relative_path, $add_entry ) {
		$strategy = isset( $add_entry['strategy'] ) ? (string) $add_entry['strategy'] : 'add_file';
		$max_b    = isset( $add_entry['max_read_bytes'] ) ? (int) $add_entry['max_read_bytes'] : 0;
		$out      = array(
			'ok'          => false,
			'add_strategy'=> 'add_file',
		);
		if ( 'add_file' === $strategy ) {
			$ok = $zip->addFile( $absolute_path, $relative_path );
			$out['ok']            = ( false !== $ok );
			$out['add_strategy']  = 'add_file';
			if ( ! $out['ok'] ) {
				$out['reason'] = 'add_file_failed';
			}
			return $out;
		}
		$out['add_strategy'] = $strategy;
		$data = $this->read_local_file_into_string_capped( $absolute_path, $max_b );
		if ( is_wp_error( $data ) ) {
			$out['reason']   = 'read_for_add_from_string_failed';
			$out['wp_error'] = $data;
			return $out;
		}
		if ( ! method_exists( $zip, 'addFromString' ) ) {
			$ok = $zip->addFile( $absolute_path, $relative_path );
			$out['ok']          = ( false !== $ok );
			$out['add_strategy'] = 'add_file';
			$out['reason']     = $out['ok'] ? '' : 'add_file_failed_after_no_add_from_string';
			return $out;
		}
		$ok = $zip->addFromString( $relative_path, $data );
		$out['ok']   = ( false !== $ok );
		$out['reason'] = $out['ok'] ? '' : 'add_from_string_failed';
		return $out;
	}

	/**
	 * Validate a source file before ZipArchive::addFile() to avoid failures at close() time.
	 *
	 * @since 8.7.0
	 *
	 * @param string $absolute_path Server path.
	 * @param int    $expected_size Queued file size; 0 if unknown.
	 * @param array  $options         Optional. Keys: read_through (bool) — full read up to read_through_max_bytes (diagnostic).
	 * @return array{ok:bool,reason?:string,size?:int,expected?:int}
	 */
	private function validate_archive_source_file( $absolute_path, $expected_size = 0, $options = array() ) {
		$options = is_array( $options ) ? $options : array();
		$path    = (string) $absolute_path;
		if ( '' === $path ) {
			return array( 'ok' => false, 'reason' => 'empty_path' );
		}

		if ( (bool) apply_filters( 'asenha_site_backup_skip_archive_source_validation', false, $path ) ) {
			clearstatcache( true, $path );
			$sz = file_exists( $path ) ? (int) @filesize( $path ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_read_file_size
			return array( 'ok' => true, 'size' => $sz );
		}

		clearstatcache( true, $path );

		if ( ! file_exists( $path ) ) {
			return array( 'ok' => false, 'reason' => 'missing' );
		}

		$reject_symlinks = (bool) apply_filters( 'asenha_site_backup_archive_reject_symlinks', true, $path );
		if ( $reject_symlinks && function_exists( 'is_link' ) && is_link( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_link
			return array( 'ok' => false, 'reason' => 'symlink' );
		}

		if ( ! is_file( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_file
			return array( 'ok' => false, 'reason' => 'not_regular_file' );
		}

		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_readable
			return array( 'ok' => false, 'reason' => 'not_readable' );
		}

		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_read_file_size
		$expected_size = (int) $expected_size;
		// database.sql is generated moments before queueing and later verified again by the ZIP
		// presence/min-size checks, so allow a small size tolerance here to avoid false negatives
		// on hosts with stat/cache jitter while keeping ordinary archive sources strict.
		$default_size_tol = ( 'database.sql' === wp_basename( $path ) ) ? 1024 * 1024 : 0;
		$size_tol         = (int) apply_filters( 'asenha_site_backup_archive_size_tolerance_bytes', $default_size_tol, $path, $expected_size );
		$size_tol        = max( 0, $size_tol );
		if ( $expected_size > 0 && abs( $size - $expected_size ) > $size_tol ) {
			return array(
				'ok'            => false,
				'reason'        => 'size_changed',
				'size'          => $size,
				'expected'      => $expected_size,
				'size_tolerance'=> $size_tol,
			);
		}

		$skip_open_test    = (bool) apply_filters( 'asenha_site_backup_skip_archive_read_open_test', false, $path, $size );
		$want_read_through = ! empty( $options['read_through'] );
		/**
		 * Maximum file size (bytes) for full read-through validation before addFile() (diagnostic / suspected bad file windows).
		 *
		 * @since 8.7.0
		 *
		 * @param int    $default Default 5MB.
		 * @param string $path    File path.
		 * @param array  $options Options passed to validate_archive_source_file().
		 */
		$read_through_max = (int) apply_filters( 'asenha_site_backup_archive_read_through_max_bytes', 5 * 1024 * 1024, $path, $options );
		$read_through_max = max( 0, $read_through_max );

		if ( ! $skip_open_test ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = @fopen( $path, 'rb' );
			if ( false === $handle ) {
				return array( 'ok' => false, 'reason' => 'open_failed', 'size' => $size );
			}

			if ( $want_read_through && $size > 0 && $size <= $read_through_max ) {
				$remaining = $size;
				while ( $remaining > 0 ) {
					$chunk_size = (int) min( 1024 * 1024, $remaining );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					$chunk = fread( $handle, $chunk_size );
					if ( false === $chunk || strlen( $chunk ) !== (int) min( $chunk_size, $remaining ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $handle );
						return array( 'ok' => false, 'reason' => 'read_incomplete', 'size' => $size );
					}
					$remaining -= (int) strlen( $chunk );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		$ok = (bool) apply_filters( 'asenha_site_backup_archive_source_file_validated', true, $path, $size );
		if ( ! $ok ) {
			return array( 'ok' => false, 'reason' => 'filtered_not_ok', 'size' => $size );
		}

		return array( 'ok' => true, 'size' => $size );
	}

	/**
	 * Build a volatile-sample entry for archive source validation failures.
	 *
	 * @since 8.7.0
	 *
	 * @param string $relative_path Archive-relative path.
	 * @param int    $queue_line    Queue line number.
	 * @param array  $validation    Validation result from validate_archive_source_file().
	 * @return array<string,mixed>
	 */
	private function build_archive_validation_failure_sample_entry( $relative_path, $queue_line, $validation ) {
		$validation = is_array( $validation ) ? $validation : array();
		$entry      = array(
			'kind'       => 'failed',
			'relative'   => (string) $relative_path,
			'queue_line' => (int) $queue_line,
			'reason'     => isset( $validation['reason'] ) ? sanitize_key( (string) $validation['reason'] ) : 'validation_failed',
		);

		if ( isset( $validation['size'] ) ) {
			$entry['size'] = (int) $validation['size'];
		}

		if ( isset( $validation['expected'] ) ) {
			$entry['expected'] = (int) $validation['expected'];
		}

		if ( isset( $validation['size_tolerance'] ) ) {
			$entry['size_tolerance'] = (int) $validation['size_tolerance'];
		}

		return $entry;
	}

	/**
	 * Return libzip status string for a ZipArchive instance, if available.
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip Open ZipArchive. After a failed `close()`, the handle may be invalid and
	 *                        `getStatusString()` is unreliable (often "Invalid or uninitialized Zip object").
	 * @return string
	 */
	private function get_zip_object_status_string( $zip ) {
		if ( ! is_object( $zip ) || ! ( $zip instanceof ZipArchive ) ) {
			return '';
		}
		if ( ! method_exists( $zip, 'getStatusString' ) ) {
			return '';
		}
		$s = (string) $zip->getStatusString();
		return trim( $s );
	}

	/**
	 * Whether a status string is too generic to show after close() failed.
	 *
	 * @since 8.7.0
	 *
	 * @param string $status String from getStatusString() before close(), or similar.
	 * @return bool
	 */
	private function is_uninformative_zip_status_for_failed_close( $status ) {
		$s = strtolower( trim( (string) $status ) );
		if ( '' === $s ) {
			return true;
		}
		$needles = array( 'invalid or uninitialized zip object', 'no error' );
		/**
		 * Status substrings to suppress in user-facing error (already lowercased and trimmed for comparison).
		 *
		 * @since 8.7.0
		 *
		 * @param string[] $needles Substrings; match if the status string equals a needle.
		 * @param string   $status  Original (non-forced) status from before close.
		 */
		$needles = array_map( 'strtolower', (array) apply_filters( 'asenha_site_backup_uninformative_zip_statuses', $needles, (string) $status ) );
		foreach ( $needles as $n ) {
			$n = trim( (string) $n );
			if ( '' !== $n && $s === $n ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build a WP_Error when ZipArchive::close() fails, with diagnostics.
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip                 Zip instance (archived in error data only; do not read status from it after a failed close()).
	 * @param string     $error_code         Error code, e.g. zip_close_failed.
	 * @param string     $base_message       Translated base message.
	 * @param string     $archive_path       Destination archive file path.
	 * @param string     $pre_close_status   getStatusString() before close() — do not use getStatusString() after a failed close().
	 * @param array      $diagnostic_context Optional. Keys: close_context, queue_range_start, queue_range_end, flush_entry_count,
	 *                                       last_relative_path, last_absolute_path, flush_entries, create_batch_start, create_batch_end.
	 * @return WP_Error
	 */
	private function build_zip_close_failed_error( $zip, $error_code, $base_message, $archive_path, $pre_close_status = '', $diagnostic_context = array() ) {
		$status_raw    = trim( (string) $pre_close_status );
		$archive_path  = (string) $archive_path;
		$dir           = $archive_path !== '' ? dirname( $archive_path ) : '';
		$free          = ( '' !== $dir && is_string( $dir ) ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$message       = (string) $base_message;
		$status_for_msg = ( ! $this->is_uninformative_zip_status_for_failed_close( $status_raw ) ) ? $status_raw : '';
		$ctx           = is_array( $diagnostic_context ) ? $diagnostic_context : array();

		if ( '' !== $status_for_msg ) {
			$message .= ' ' . sprintf(
				/* translators: %s: ZIP status string */
				__( 'ZIP status: %s', 'admin-site-enhancements' ),
				$status_for_msg
			);
		}

		if ( false !== $free ) {
			$message .= ' ' . sprintf(
				/* translators: %s: human-readable free space on the volume */
				__( 'Free space on this volume: %s.', 'admin-site-enhancements' ),
				size_format( (float) $free )
			);
		}

		$q_start = isset( $ctx['queue_range_start'] ) ? (int) $ctx['queue_range_start'] : 0;
		$q_end   = isset( $ctx['queue_range_end'] ) ? (int) $ctx['queue_range_end'] : 0;
		if ( $q_start > 0 && $q_end > 0 && $q_end >= $q_start ) {
			$message .= ' ' . sprintf(
				/* translators: 1: first queue line number, 2: last queue line number */
				__( 'This happened while finalizing a batch of queued files (lines %1$d–%2$d in the archive queue).', 'admin-site-enhancements' ),
				$q_start,
				$q_end
			);
		}

		$cb_start = isset( $ctx['create_batch_start'] ) ? (int) $ctx['create_batch_start'] : 0;
		$cb_end   = isset( $ctx['create_batch_end'] ) ? (int) $ctx['create_batch_end'] : 0;
		if ( $cb_start > 0 && $cb_end > 0 && $cb_end >= $cb_start ) {
			$message .= ' ' . sprintf(
				/* translators: 1: first file index in the batch, 2: last file index in the batch */
				__( 'This happened while finalizing a batch in the file list (files %1$d–%2$d).', 'admin-site-enhancements' ),
				$cb_start,
				$cb_end
			);
		}

		$last_rel = isset( $ctx['last_relative_path'] ) ? (string) $ctx['last_relative_path'] : '';
		if ( '' !== $last_rel ) {
			$message .= ' ' . sprintf(
				/* translators: %s: path of a file inside the backup archive (ZIP entry name) */
				__( 'Last file added in that batch: %s', 'admin-site-enhancements' ),
				esc_html( $last_rel )
			);
		}
		$last_add_strategy = isset( $ctx['last_add_strategy'] ) ? (string) $ctx['last_add_strategy'] : '';
		if ( ! empty( $ctx['zip_diagnostic_mode'] ) && '' !== $last_add_strategy ) {
			$message .= ' ' . sprintf(
				/* translators: %s: strategy used to add the last ZIP entry, e.g. add_file or add_from_string_store */
				__( 'Last ZIP add strategy: %s.', 'admin-site-enhancements' ),
				esc_html( $last_add_strategy )
			);
		}

		$err = new WP_Error( $error_code, $message );

		$data = array(
			'zip_status'         => ( '' !== $status_raw ? $status_raw : null ),
			'disk_free_bytes'    => ( false !== $free ? (int) $free : null ),
			'archive_path'       => $archive_path,
			'close_context'      => isset( $ctx['close_context'] ) ? (string) $ctx['close_context'] : null,
			'high_compatibility_enabled' => isset( $ctx['high_compatibility_enabled'] ) ? (bool) $ctx['high_compatibility_enabled'] : null,
			'zip_diagnostic_mode'        => isset( $ctx['zip_diagnostic_mode'] ) ? (bool) $ctx['zip_diagnostic_mode'] : null,
			'archive_size_before_close'  => isset( $ctx['archive_size_before_close'] ) ? (int) $ctx['archive_size_before_close'] : null,
			'queue_range_start'  => ( $q_start > 0 ? $q_start : null ),
			'queue_range_end'    => ( $q_end > 0 ? $q_end : null ),
			'create_batch_start' => ( $cb_start > 0 ? $cb_start : null ),
			'create_batch_end'   => ( $cb_end > 0 ? $cb_end : null ),
			'flush_entry_count'  => isset( $ctx['flush_entry_count'] ) ? (int) $ctx['flush_entry_count'] : null,
			'last_relative_path' => ( '' !== $last_rel ? $last_rel : null ),
			'last_absolute_path' => isset( $ctx['last_absolute_path'] ) && '' !== (string) $ctx['last_absolute_path'] ? (string) $ctx['last_absolute_path'] : null,
		);
		if ( '' !== $last_add_strategy ) {
			$data['last_add_strategy'] = $last_add_strategy;
		}
		if ( ! empty( $ctx['last_add_strategy_reason'] ) ) {
			$data['last_add_strategy_reason'] = (string) $ctx['last_add_strategy_reason'];
		}
		if ( ! empty( $ctx['last_compression_method'] ) ) {
			$data['last_compression_method'] = (string) $ctx['last_compression_method'];
		}
		if ( isset( $ctx['last_snapshot_max_bytes'] ) ) {
			$data['last_snapshot_max_bytes'] = (int) $ctx['last_snapshot_max_bytes'];
		}
		if ( ! empty( $ctx['flush_entries'] ) && is_array( $ctx['flush_entries'] ) ) {
			$data['flush_entries'] = $ctx['flush_entries'];
		}
		if ( isset( $ctx['last_validation_reason'] ) && '' !== (string) $ctx['last_validation_reason'] ) {
			$data['last_validation_reason'] = (string) $ctx['last_validation_reason'];
		}

		$err->add_data( array_filter( $data, static function( $v ) {
			return null !== $v;
		} ) );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$log_data = array(
				'code'                 => $error_code,
				'zip_status_pre_close' => $status_raw,
				'disk_free_bytes'      => ( false !== $free ? (int) $free : null ),
				'archive_path'         => $archive_path,
			) + (array) $ctx;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ASENHA Site Backup: ZipArchive::close() failed. ' . wp_json_encode( $log_data ) );
		}

		return $err;
	}

	/**
	 * Fail fast if the volume for the archive path likely cannot hold the estimated ZIP.
	 *
	 * Skipped when expected size is unknown (0) unless a filter sets a minimum.
	 *
	 * @since 8.7.0
	 *
	 * @param string $archive_path  Absolute path to the .zip being written.
	 * @param int    $expected_size Estimated final archive size in bytes.
	 * @return true|WP_Error
	 */
	private function check_archive_volume_free_space( $archive_path, $expected_size ) {
		$archive_path  = (string) $archive_path;
		$expected_size = max( 0, (int) $expected_size );

		if ( '' === $archive_path ) {
			return new WP_Error( 'zip_path_empty', __( 'Archive path is empty.', 'admin-site-enhancements' ) );
		}

		$dir = dirname( $archive_path );
		$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $free ) {
			$require_known = (bool) apply_filters( 'asenha_site_backup_disk_preflight_require_known_free_space', false, $archive_path, $expected_size );
			if ( $require_known ) {
				return new WP_Error(
					'disk_free_space_unavailable',
					__( 'Could not determine free disk space for the backup location. Check server configuration or choose another storage path.', 'admin-site-enhancements' )
				);
			}
			return true;
		}

		$free = (int) $free;
		$ratio = (float) apply_filters( 'asenha_site_backup_disk_preflight_size_ratio', 1.1, $expected_size, $archive_path );
		$ratio = max( 1.0, $ratio );
		$required_from_estimate = (int) ceil( $expected_size * $ratio );
		$min_free_override      = (int) apply_filters( 'asenha_site_backup_disk_preflight_min_free_bytes', 0, $expected_size, $archive_path );
		$min_free_override      = max( 0, $min_free_override );
		$required               = max( $required_from_estimate, $min_free_override );

		/**
		 * Final required free bytes; default is the larger of (estimate * ratio) and the min-override.
		 *
		 * @since 8.7.0
		 *
		 * @param int    $required      Bytes required to start/continue the archive.
		 * @param int    $expected_size Estimated backup size in bytes.
		 * @param string $archive_path  Path to the ZIP file.
		 */
		$required = (int) apply_filters( 'asenha_site_backup_disk_preflight_required_bytes', $required, $expected_size, $archive_path );
		$required = max( 0, $required );

		// No estimate, no min override, and no post-filter requirement: skip preflight.
		if ( 0 === $expected_size && 0 === $min_free_override && 0 === $required ) {
			return true;
		}

		if ( $free < $required ) {
			return new WP_Error(
				'insufficient_disk_space',
				sprintf(
					/* translators: 1: required human-readable size, 2: available human-readable size */
					__( 'Not enough free disk space to create the backup archive. At least about %1$s is recommended for the estimated backup size, but only %2$s is available. Free space, change the backup location, or reduce what is included, then try again.', 'admin-site-enhancements' ),
					size_format( (float) $required ),
					size_format( (float) $free )
				)
			);
		}

		return true;
	}

	/**
	 * Close a ZipArchive once, capturing status before close for error messages.
	 *
	 * Only a single `close()` is performed: calling `close()` again after a failure can leave the
	 * handle invalid and makes `getStatusString()` misleading (e.g. "Invalid or uninitialized Zip object").
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip            Open archive.
	 * @param string     $archive_path   Same path as passed to open() (for future filters).
	 * @param string     $context        Context: intermediate|final|batch|create_final|manifest.
	 * @return array{ok:bool,pre_close_status:string} Result and status from before close().
	 */
	private function try_close_zip_archive( $zip, $archive_path, $context = 'intermediate' ) {
		$pre_close_status = $this->get_zip_object_status_string( $zip );
		$ok               = (bool) $zip->close();
		$result           = array(
			'ok'               => $ok,
			'pre_close_status' => $pre_close_status,
		);
		/**
		 * Result of a single ZipArchive::close() with pre-close status.
		 *
		 * @since 8.7.0
		 *
		 * @param array      $result        Keys: ok, pre_close_status.
		 * @param ZipArchive $zip          The archive (already closed if ok is true).
		 * @param string     $archive_path Archive path.
		 * @param string     $context      intermediate|final|batch|create_final|manifest.
		 */
		return apply_filters( 'asenha_site_backup_try_close_zip_result', $result, $zip, (string) $archive_path, (string) $context );
	}

	/**
	 * Rebuild a partial queue archive after an intermediate append-mode close failure.
	 *
	 * This fallback writes to a sibling temporary ZIP and replaces the partial archive only
	 * after the temporary archive closes successfully. It is intentionally capped because a
	 * full rebuild can be expensive on large sites.
	 *
	 * @since 8.7.0
	 *
	 * @param string $archive_path                Destination archive path.
	 * @param string $queue_path                  JSONL archive queue path.
	 * @param int    $target_offset               Last queue line to include.
	 * @param array  $no_compress_extensions      Extensions that should be stored.
	 * @param array  $archive_encryption          Encryption context.
	 * @param bool   $zip_diagnostic_mode         Whether ZIP diagnostic mode is on.
	 * @param bool   $high_compatibility_enabled  Whether high-compatibility mode is on.
	 * @return array|WP_Error
	 */
	private function maybe_rebuild_archive_after_intermediate_close_failure( $archive_path, $queue_path, $target_offset, $no_compress_extensions, $archive_encryption, $zip_diagnostic_mode, $high_compatibility_enabled ) {
		$target_offset = max( 0, (int) $target_offset );
		if ( $target_offset <= 0 ) {
			return new WP_Error( 'zip_rebuild_invalid_offset', 'Archive rebuild skipped because the queue offset is invalid.' );
		}

		$default_enabled = (bool) $zip_diagnostic_mode || (bool) $high_compatibility_enabled;
		$enabled = (bool) apply_filters(
			'asenha_site_backup_rebuild_after_intermediate_close_failure',
			$default_enabled,
			(string) $archive_path,
			(string) $queue_path,
			$target_offset,
			(bool) $zip_diagnostic_mode,
			(bool) $high_compatibility_enabled
		);
		if ( ! $enabled ) {
			return new WP_Error( 'zip_rebuild_disabled', 'Archive rebuild fallback is disabled.' );
		}

		$max_lines = (int) apply_filters(
			'asenha_site_backup_rebuild_after_close_failure_max_lines',
			1000,
			(string) $archive_path,
			(string) $queue_path,
			(bool) $zip_diagnostic_mode,
			(bool) $high_compatibility_enabled
		);
		$max_lines = max( 0, $max_lines );
		if ( $max_lines > 0 && $target_offset > $max_lines ) {
			return new WP_Error( 'zip_rebuild_too_large', 'Archive rebuild skipped because the queue offset exceeds the fallback cap.' );
		}

		return $this->rebuild_archive_from_queue_to_offset(
			(string) $archive_path,
			(string) $queue_path,
			$target_offset,
			is_array( $no_compress_extensions ) ? $no_compress_extensions : array(),
			is_array( $archive_encryption ) ? $archive_encryption : array(),
			(bool) $zip_diagnostic_mode
		);
	}

	/**
	 * Rebuild an archive from the queue through a target offset using a fresh ZIP.
	 *
	 * @since 8.7.0
	 *
	 * @param string $archive_path           Destination archive path.
	 * @param string $queue_path             JSONL archive queue path.
	 * @param int    $target_offset          Last queue line to include.
	 * @param array  $no_compress_extensions Extensions that should be stored.
	 * @param array  $archive_encryption     Encryption context.
	 * @param bool   $zip_diagnostic_mode    Whether ZIP diagnostic mode is on.
	 * @return array|WP_Error
	 */
	private function rebuild_archive_from_queue_to_offset( $archive_path, $queue_path, $target_offset, $no_compress_extensions, $archive_encryption, $zip_diagnostic_mode ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', 'ZipArchive class is not available.' );
		}

		$archive_path  = (string) $archive_path;
		$queue_path    = (string) $queue_path;
		$target_offset = max( 0, (int) $target_offset );
		if ( '' === $archive_path || '' === $queue_path || ! file_exists( $queue_path ) ) {
			return new WP_Error( 'zip_rebuild_queue_missing', 'Archive rebuild queue is missing.' );
		}

		$encryption_context = $this->normalize_archive_encryption_context( is_array( $archive_encryption ) ? $archive_encryption : array() );
		if ( ! empty( $archive_encryption['enabled'] ) && ! $encryption_context['enabled'] ) {
			return new WP_Error( 'zip_rebuild_encryption_missing_passphrase', 'Archive rebuild skipped because the encryption passphrase is unavailable.' );
		}
		if ( $encryption_context['enabled'] && ! $this->is_zip_aes_encryption_supported() ) {
			return new WP_Error( 'zip_rebuild_encryption_not_supported', 'Archive rebuild skipped because AES-256 encryption is unavailable.' );
		}

		$temp_path = $archive_path . '.rebuild-' . wp_generate_password( 8, false, false );
		$zip       = new ZipArchive();
		$opened    = $zip->open( $temp_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		if ( true !== $opened ) {
			return new WP_Error( 'zip_rebuild_open_failed', 'Failed to open temporary archive for rebuild.' );
		}
		if ( $encryption_context['enabled'] ) {
			$zip->setPassword( $encryption_context['passphrase'] );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'r' );
		if ( false === $handle ) {
			$zip->close();
			wp_delete_file( $temp_path );
			return new WP_Error( 'zip_rebuild_queue_open_failed', 'Failed to open archive rebuild queue.' );
		}

		$line_number = 0;
		while ( $line_number < $target_offset ) {
			$line = fgets( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			if ( false === $line ) {
				break;
			}
			$line_number++;
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$entry = json_decode( $line, true );
			if ( ! is_array( $entry ) || count( $entry ) < 2 ) {
				continue;
			}

			$relative_path = (string) $entry[0];
			$absolute_path = (string) $entry[1];
			$entry_size    = isset( $entry[2] ) ? (int) $entry[2] : 0;
			if ( '' === $relative_path || '' === $absolute_path || ! file_exists( $absolute_path ) ) {
				continue;
			}

			if ( $entry_size <= 0 ) {
				$entry_size = (int) filesize( $absolute_path );
			}

			$validation_options = $zip_diagnostic_mode ? array( 'read_through' => true ) : array();
			$validation         = $this->validate_archive_source_file( $absolute_path, $entry_size, $validation_options );
			if ( empty( $validation['ok'] ) ) {
				continue;
			}
			if ( isset( $validation['size'] ) && (int) $validation['size'] >= 0 ) {
				$entry_size = (int) $validation['size'];
			}

			$compression_method = $this->get_archive_entry_compression_method( $absolute_path, $relative_path, $entry_size, $no_compress_extensions );
			$add_entry          = $this->resolve_archive_add_entry( $absolute_path, $relative_path, $entry_size, $compression_method, $zip_diagnostic_mode );
			$add_result         = $this->add_zip_entry_with_high_compat_strategy( $zip, $absolute_path, $relative_path, $add_entry );
			if ( empty( $add_result['ok'] ) ) {
				continue;
			}

			if ( method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( $relative_path, $compression_method );
			}
			if ( $encryption_context['enabled'] && $this->should_encrypt_archive_entry( $relative_path ) ) {
				$encrypted = $zip->setEncryptionName( $relative_path, ZipArchive::EM_AES_256 );
				if ( false === $encrypted ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					$zip->close();
					wp_delete_file( $temp_path );
					return new WP_Error( 'zip_rebuild_encrypt_failed', 'Failed to encrypt one or more rebuilt archive entries.' );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$close_out = $this->try_close_zip_archive( $zip, $temp_path, 'rebuild' );
		if ( empty( $close_out['ok'] ) ) {
			wp_delete_file( $temp_path );
			return new WP_Error( 'zip_rebuild_close_failed', 'Temporary archive rebuild failed during close.' );
		}

		wp_delete_file( $archive_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$renamed = @rename( $temp_path, $archive_path );
		if ( ! $renamed ) {
			wp_delete_file( $temp_path );
			return new WP_Error( 'zip_rebuild_replace_failed', 'Failed to replace archive with rebuilt copy.' );
		}

		clearstatcache( true, $archive_path );
		return array(
			'ok'       => true,
			'zip_size' => file_exists( $archive_path ) ? (int) filesize( $archive_path ) : 0,
			'lines'    => $line_number,
		);
	}

	/**
	 * Build a relative path inside the chunks staging directory for a 1-based chunk index.
	 *
	 * Chunk filenames use zero-padded numbers (chunk-001.zip, chunk-002.zip, ...). When the chunk index
	 * exceeds 999 we still produce a deterministic, sortable filename (e.g. chunk-01000.zip) without padding loss.
	 *
	 * @since 8.7.0
	 *
	 * @param string $chunks_dir   Absolute chunks directory path (must already exist).
	 * @param int    $chunk_index  1-based chunk index.
	 * @return string Absolute path to the chunk-{NNN}.zip file.
	 */
	private function build_chunk_archive_path( $chunks_dir, $chunk_index ) {
		$chunks_dir   = (string) $chunks_dir;
		$chunk_index  = max( 0, (int) $chunk_index );
		$basename_num = ( $chunk_index < 1000 ) ? str_pad( (string) $chunk_index, 3, '0', STR_PAD_LEFT ) : (string) $chunk_index;

		return rtrim( $chunks_dir, '/\\' ) . '/chunk-' . $basename_num . '.zip';
	}

	/**
	 * Append files to a fresh chunk-{NNN}.zip from the JSONL queue, within a time/size/file budget.
	 *
	 * This is the high-compatibility-mode counterpart of `append_from_queue()`. Instead of repeatedly
	 * reopening the same ZIP across HTTP requests (which forces libzip to rewrite the full archive on every
	 * close, the demonstrated root cause of the ~500 MB silent close failure), each request writes a brand-new
	 * small chunk ZIP. The chunk ZIPs are merged into the final archive later by `pack_chunks_into_archive()`.
	 *
	 * Stops when any of the following is true:
	 * - chunk size budget hit (filterable via `asenha_site_backup_chunked_archive_chunk_size_bytes`),
	 * - $max_files hit,
	 * - time budget hit,
	 * - queue exhausted.
	 *
	 * On chunk close failure, the partially written chunk file is overwritten on the next retry (the queue
	 * offset is unchanged), so the existing intermediate-rebuild fallback is unnecessary on this path.
	 *
	 * @since 8.7.0
	 *
	 * @param string        $chunks_dir            Absolute chunks staging directory (created by the caller).
	 * @param int           $chunk_index           1-based index of the chunk being written this request.
	 * @param string        $queue_path            JSONL archive queue path.
	 * @param int           $offset                Current queue offset.
	 * @param int           $total                 Total number of queue entries.
	 * @param array         $no_compress_extensions Extensions that should be stored (no compression).
	 * @param int           $time_budget_seconds   Time budget for this chunk (seconds).
	 * @param int           $max_files             Max files to add in this chunk.
	 * @param int           $chunk_size_budget_bytes Soft size budget for this chunk in bytes; 0 disables size budget.
	 * @param callable|null $cancel_callback       Optional cancellation callback (called periodically).
	 * @param mixed         $cancel_arg            Argument passed to cancellation callback.
	 * @param array         $archive_encryption    Encryption context (enabled, passphrase).
	 * @param bool          $zip_diagnostic_mode   Diagnostic-mode flag.
	 * @param int           $max_entry_size_bytes  Hard per-entry size cap; 0 disables the cap. Files larger than the cap return a WP_Error.
	 * @param int           $database_sql_max_entry_size_bytes Higher per-entry cap reserved for database.sql; 0 means use $max_entry_size_bytes for it too.
	 * @param int           $queue_end_offset     Exclusive queue line to stop at. 0 means stop only on the usual budgets or EOF.
	 * @param bool          $ignore_chunk_budgets When true, do not stop early for time or size budgets. Used to rebuild one recorded slice.
	 * @return array|WP_Error Array of {next_offset, done, chunk_path, chunk_size, file_count, counters}, or WP_Error on failure.
	 */
	public function append_to_chunked_archive(
		$chunks_dir,
		$chunk_index,
		$queue_path,
		$offset,
		$total,
		$no_compress_extensions,
		$time_budget_seconds,
		$max_files,
		$chunk_size_budget_bytes,
		$cancel_callback = null,
		$cancel_arg = null,
		$archive_encryption = array(),
		$zip_diagnostic_mode = false,
		$max_entry_size_bytes = 0,
		$database_sql_max_entry_size_bytes = 0,
		$queue_end_offset = 0,
		$ignore_chunk_budgets = false
	) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		$chunks_dir              = (string) $chunks_dir;
		$queue_path              = (string) $queue_path;
		$offset                  = max( 0, (int) $offset );
		$total                   = max( 0, (int) $total );
		$time_budget_seconds     = max( 1, (int) $time_budget_seconds );
		$max_files               = max( 1, (int) $max_files );
		$chunk_size_budget_bytes = max( 0, (int) $chunk_size_budget_bytes );
		$zip_diagnostic_mode     = (bool) $zip_diagnostic_mode;
		$chunk_index             = max( 1, (int) $chunk_index );
		$max_entry_size_bytes    = max( 0, (int) $max_entry_size_bytes );
		$database_sql_max_entry_size_bytes = max( 0, (int) $database_sql_max_entry_size_bytes );
		$queue_end_offset        = max( 0, (int) $queue_end_offset );
		$ignore_chunk_budgets    = (bool) $ignore_chunk_budgets;

		if ( '' === $chunks_dir || ! is_dir( $chunks_dir ) ) {
			return new WP_Error( 'chunks_dir_missing', __( 'Archive chunks directory is missing.', 'admin-site-enhancements' ) );
		}
		if ( '' === $queue_path || ! file_exists( $queue_path ) ) {
			return new WP_Error( 'queue_not_found', __( 'Archive queue file not found.', 'admin-site-enhancements' ) );
		}

		$encryption_context = $this->normalize_archive_encryption_context( $archive_encryption );
		if ( ! empty( $archive_encryption['enabled'] ) && ! $encryption_context['enabled'] ) {
			return new WP_Error( 'zip_encryption_missing_passphrase', __( 'Archive encryption passphrase is required.', 'admin-site-enhancements' ) );
		}
		if ( $encryption_context['enabled'] && ! $this->is_zip_aes_encryption_supported() ) {
			return new WP_Error( 'zip_encryption_not_supported', __( 'Archive encryption requires ZipArchive AES-256 support on this server.', 'admin-site-enhancements' ) );
		}

		$chunk_path = $this->build_chunk_archive_path( $chunks_dir, $chunk_index );

		// Always start each chunk fresh to avoid append-mode rewrite-and-rename behavior.
		$zip      = new ZipArchive();
		$opened   = $zip->open( $chunk_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		if ( true !== $opened ) {
			return new WP_Error(
				'chunk_zip_open_failed',
				sprintf(
					/* translators: %d: ZipArchive error code */
					__( 'Failed to open chunk archive for writing (error code: %d).', 'admin-site-enhancements' ),
					(int) $opened
				)
			);
		}
		if ( $encryption_context['enabled'] ) {
			$zip->setPassword( $encryption_context['passphrase'] );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'r' );
		if ( false === $handle ) {
			$zip->close();
			return new WP_Error( 'queue_open_failed', __( 'Failed to open archive queue file.', 'admin-site-enhancements' ) );
		}

		// Skip already-processed lines from prior chunks/requests.
		for ( $i = 0; $i < $offset; $i++ ) {
			$skipped = fgets( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			if ( false === $skipped ) {
				break;
			}
		}

		$start_time         = microtime( true );
		$close_reserve      = 2.0; // Leave time for close() inside this request.
		$processed_in_chunk = 0;
		$next_offset        = $offset;
		$eof_reached        = false;

		$added_files                = 0;
		$missing_files              = 0;
		$failed_additions           = 0;
		$skipped_lines              = 0; // Silent-skip counter: queue lines that advance the offset but produce no add/missing/failed.
		$added_bytes_store          = 0;
		$added_bytes_compressible   = 0;
		$missing_bytes_store        = 0;
		$missing_bytes_compressible = 0;
		$failed_bytes_store         = 0;
		$failed_bytes_compressible  = 0;
		$chunk_window_entries       = array(); // Track recent successful adds for close-failure diagnostics.
		$volatile_sample            = array(); // Sample of {kind, relative} for missing/failed/skipped, capped at 20.
		$database_sql_added         = false;

		// We never write data descriptors when we close() each chunk fresh; libzip rewrites the LFH with proper sizes.
		// That is what makes the pack phase below safe to copy LFH+data byte-for-byte without rewriting CRCs.

		// A rebuild passes an exclusive queue end so this request writes that slice only, ignoring the per-request file cap.
		while ( ! $eof_reached && ( $queue_end_offset > 0 ? $next_offset < $queue_end_offset : $processed_in_chunk < $max_files ) ) {
			if (
				is_callable( $cancel_callback )
				&& ( 0 === $processed_in_chunk % self::CANCELLATION_CHECK_INTERVAL )
				&& call_user_func( $cancel_callback, $cancel_arg )
			) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				$zip->close();
				wp_delete_file( $chunk_path );
				return new WP_Error( 'backup_cancelled', 'BACKUP_CANCELLED' );
			}

			$line = fgets( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			if ( false === $line ) {
				$eof_reached = true;
				break;
			}

			$next_offset++;
			$line = trim( $line );
			if ( '' === $line ) {
				$skipped_lines++;
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'skipped', 'relative' => '(empty queue line)', 'queue_line' => $next_offset );
				}
				continue;
			}

			$entry = json_decode( $line, true );
			if ( ! is_array( $entry ) || count( $entry ) < 2 ) {
				$skipped_lines++;
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'skipped', 'relative' => '(malformed queue line)', 'queue_line' => $next_offset );
				}
				continue;
			}

			$relative_path = (string) $entry[0];
			$absolute_path = (string) $entry[1];
			$entry_size    = isset( $entry[2] ) ? (int) $entry[2] : 0;
			if ( '' === $relative_path || '' === $absolute_path ) {
				$skipped_lines++;
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'skipped', 'relative' => '(empty path in queue line)', 'queue_line' => $next_offset );
				}
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$file_exists = file_exists( $absolute_path );
			if ( $file_exists && $entry_size <= 0 ) {
				$entry_size = (int) filesize( $absolute_path );
			}

			$compression_method     = $this->get_archive_entry_compression_method( $absolute_path, $relative_path, $entry_size, $no_compress_extensions );
			$entry_is_compressible  = ( ZipArchive::CM_DEFLATE === $compression_method );

			if ( ! $file_exists ) {
				$missing_files++;
				if ( $entry_size > 0 ) {
					if ( $entry_is_compressible ) {
						$missing_bytes_compressible += $entry_size;
					} else {
						$missing_bytes_store += $entry_size;
					}
				}
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'missing', 'relative' => $relative_path, 'queue_line' => $next_offset );
				}
				$processed_in_chunk++;
				continue;
			}

			$validation_options = $zip_diagnostic_mode ? array( 'read_through' => true ) : array();
			$validation         = $this->validate_archive_source_file( $absolute_path, $entry_size, $validation_options );
			$source_ok          = ! empty( $validation['ok'] );
			if ( $source_ok && isset( $validation['size'] ) && (int) $validation['size'] >= 0 ) {
				$entry_size = (int) $validation['size'];
			}

			$compression_method    = $this->get_archive_entry_compression_method( $absolute_path, $relative_path, $entry_size, $no_compress_extensions );
			$entry_is_compressible = ( ZipArchive::CM_DEFLATE === $compression_method );

			// Hard cap: refuse to process a single file too large for the chunked path. Files exceeding
			// this threshold would either re-enter the libzip close-failure size class (~500MB+) or trigger
			// ZIP64 inside a chunk, which the raw merger explicitly rejects. Bail here with a clear,
			// actionable error rather than letting a generic pack-time failure surface later.
			//
			// database.sql is special-cased with a much higher cap because it is highly compressible
			// (mysqldump output deflates 8-15 times typically) and is mandatory for restore: the global
			// 1 GB raw-size cap would otherwise reject multi-GB dumps whose resulting chunk would be small.
			$is_database_sql_entry = ( 'database.sql' === $relative_path );
			$effective_entry_cap   = $max_entry_size_bytes;
			if ( $is_database_sql_entry && $database_sql_max_entry_size_bytes > 0 ) {
				$effective_entry_cap = $database_sql_max_entry_size_bytes;
			}

			if ( $effective_entry_cap > 0 && $entry_size > $effective_entry_cap ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				$zip->close();
				if ( file_exists( $chunk_path ) ) {
					wp_delete_file( $chunk_path );
				}

				if ( $is_database_sql_entry ) {
					$error_message = sprintf(
						/* translators: 1: file size, 2: configured max size */
						__( 'The database dump (%1$s) exceeds the per-entry size limit for database.sql in high-compatibility mode (%2$s). Disable high-compatibility mode for this backup, or raise the limit via the asenha_site_backup_chunked_archive_database_sql_max_entry_size_bytes filter.', 'admin-site-enhancements' ),
						size_format( $entry_size ),
						size_format( $effective_entry_cap )
					);
				} else {
					$error_message = sprintf(
						/* translators: 1: archive entry path, 2: file size, 3: configured max size */
						__( 'Cannot archive %1$s (%2$s) in high-compatibility mode because it exceeds the per-entry size limit (%3$s). Disable high-compatibility mode for this backup, or exclude this file from the backup.', 'admin-site-enhancements' ),
						$relative_path,
						size_format( $entry_size ),
						size_format( $effective_entry_cap )
					);
				}

				return new WP_Error(
					'chunk_entry_too_large',
					$error_message,
					array(
						'high_compatibility_enabled' => true,
						'queue_line'                 => $next_offset,
						'relative_path'              => $relative_path,
						'absolute_path'              => $absolute_path,
						'entry_size_bytes'           => $entry_size,
						'max_entry_size_bytes'       => $effective_entry_cap,
						'is_database_sql'            => $is_database_sql_entry,
					)
				);
			}

			// Pre-add size check: if this entry would push the chunk above the soft size budget AND the
			// chunk already has at least one entry, defer the entry to the next chunk so oversized files
			// always live alone in their own chunk. This is what keeps each chunk's ZipArchive::close()
			// safely under the historical libzip failure size class.
			if (
				! $ignore_chunk_budgets
				&& $chunk_size_budget_bytes > 0
				&& $processed_in_chunk > 0
				&& $entry_size > 0
			) {
				$entry_projected_bytes = $entry_is_compressible
					? (int) ( $entry_size * self::COMPRESSION_RATIO )
					: $entry_size;
				$projected_after_add = $added_bytes_store
					+ (int) ( $added_bytes_compressible * self::COMPRESSION_RATIO )
					+ $entry_projected_bytes;

				if ( $projected_after_add > $chunk_size_budget_bytes ) {
					// Don't consume this queue line; the next chunk picks it up as its first entry.
					// The next request reopens the queue and seeks to $offset, so a simple rewind is sufficient.
					$next_offset--;
					break;
				}
			}

			$add_entry         = $this->resolve_archive_add_entry( $absolute_path, $relative_path, $entry_size, $compression_method, $zip_diagnostic_mode );
			$used_add_strategy = 'add_file';
			$used_add_strategy_reason = isset( $add_entry['reason'] ) ? (string) $add_entry['reason'] : '';
			$snapshot_max_bytes = isset( $add_entry['max_read_bytes'] ) ? (int) $add_entry['max_read_bytes'] : 0;
			$added             = false;

			if ( $source_ok ) {
				$add_result        = $this->add_zip_entry_with_high_compat_strategy( $zip, $absolute_path, $relative_path, $add_entry );
				$added             = ! empty( $add_result['ok'] );
				$used_add_strategy = isset( $add_result['add_strategy'] ) ? (string) $add_result['add_strategy'] : 'add_file';
				if ( ! empty( $add_result['reason'] ) ) {
					$used_add_strategy_reason = (string) $add_result['reason'];
				}
			} else {
				$failed_additions++;
				$fb = $entry_size > 0 ? $entry_size : ( isset( $validation['size'] ) ? (int) $validation['size'] : 0 );
				if ( $fb > 0 ) {
					if ( $entry_is_compressible ) {
						$failed_bytes_compressible += $fb;
					} else {
						$failed_bytes_store += $fb;
					}
				}
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = $this->build_archive_validation_failure_sample_entry( $relative_path, $next_offset, $validation );
				}
			}

			if ( $source_ok && ! $added ) {
				$failed_additions++;
				if ( $entry_size > 0 ) {
					if ( $entry_is_compressible ) {
						$failed_bytes_compressible += $entry_size;
					} else {
						$failed_bytes_store += $entry_size;
					}
				}
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'failed', 'relative' => $relative_path, 'queue_line' => $next_offset, 'reason' => 'addfile_failed' );
				}
			} elseif ( $source_ok && $added ) {
				$added_files++;
				if ( 'database.sql' === $relative_path ) {
					$database_sql_added = true;
				}
				if ( $entry_size > 0 ) {
					if ( $entry_is_compressible ) {
						$added_bytes_compressible += $entry_size;
					} else {
						$added_bytes_store += $entry_size;
					}
				}
				$chunk_window_entries[] = array(
					'queue_line'         => $next_offset,
					'relative'           => $relative_path,
					'absolute'           => $absolute_path,
					'size'               => $entry_size,
					'compression_method' => $this->get_archive_compression_method_label( $compression_method ),
					'add_strategy'       => $used_add_strategy,
					'add_strategy_reason' => $used_add_strategy_reason,
					'snapshot_max_bytes' => $snapshot_max_bytes,
				);
				if ( count( $chunk_window_entries ) > 50 ) {
					$chunk_window_entries = array_values( array_slice( $chunk_window_entries, -50 ) );
				}
			}

			if ( $source_ok && $added && method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( $relative_path, $compression_method );
			}
			if ( $source_ok && $added && $encryption_context['enabled'] && $this->should_encrypt_archive_entry( $relative_path ) ) {
				$encrypted = $zip->setEncryptionName( $relative_path, ZipArchive::EM_AES_256 );
				if ( false === $encrypted ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					$zip->close();
					wp_delete_file( $chunk_path );
					return new WP_Error( 'zip_encrypt_failed', __( 'Failed to encrypt one or more archive entries.', 'admin-site-enhancements' ) );
				}
			}

			$processed_in_chunk++;

			// Soft chunk size budget: stop when added bytes (best-effort estimate) exceed the budget.
			// Rebuilds of a recorded queue slice ignore this so the replacement zip contains the same lines.
			if ( ! $ignore_chunk_budgets && $chunk_size_budget_bytes > 0 ) {
				$projected_chunk_size = $added_bytes_store + (int) ( $added_bytes_compressible * self::COMPRESSION_RATIO );
				if ( $projected_chunk_size >= $chunk_size_budget_bytes ) {
					break;
				}
			}

			if ( ! $ignore_chunk_budgets && ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - $close_reserve ) ) {
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$done = false;
		if ( $total > 0 ) {
			$done = ( $next_offset >= $total );
		} elseif ( $eof_reached ) {
			$done = true;
		}

		$close_out = $this->try_close_zip_archive( $zip, $chunk_path, 'chunked_chunk' );
		if ( ! $close_out['ok'] ) {
			// Chunks are small (<= chunk_size_budget_bytes) so silent close() should be very rare here.
			// Best-effort: remove any partial chunk file so the next retry overwrites cleanly.
			if ( file_exists( $chunk_path ) ) {
				wp_delete_file( $chunk_path );
			}
			$first_e = reset( $chunk_window_entries );
			$last_e  = end( $chunk_window_entries );
			$fs      = ( is_array( $first_e ) && isset( $first_e['queue_line'] ) ) ? (int) $first_e['queue_line'] : 0;
			$fe      = ( is_array( $last_e ) && isset( $last_e['queue_line'] ) ) ? (int) $last_e['queue_line'] : 0;
			return $this->build_zip_close_failed_error(
				$zip,
				'chunk_zip_close_failed',
				__( 'Failed to finalize a backup chunk archive (ZipArchive::close() failed). The chunk will be retried; if this persists, contact your host.', 'admin-site-enhancements' ),
				$chunk_path,
				$close_out['pre_close_status'],
				array(
					'close_context'             => 'chunked_chunk',
					'high_compatibility_enabled' => true,
					'zip_diagnostic_mode'       => $zip_diagnostic_mode,
					'queue_range_start'          => ( $fs > 0 ? $fs : null ),
					'queue_range_end'            => ( $fe > 0 ? $fe : null ),
					'flush_entry_count'          => count( $chunk_window_entries ),
					'last_relative_path'         => is_array( $last_e ) && isset( $last_e['relative'] ) ? (string) $last_e['relative'] : '',
					'last_absolute_path'         => is_array( $last_e ) && isset( $last_e['absolute'] ) ? (string) $last_e['absolute'] : '',
					'last_add_strategy'          => is_array( $last_e ) && isset( $last_e['add_strategy'] ) ? (string) $last_e['add_strategy'] : '',
					'last_add_strategy_reason'   => is_array( $last_e ) && isset( $last_e['add_strategy_reason'] ) ? (string) $last_e['add_strategy_reason'] : '',
					'last_compression_method'    => is_array( $last_e ) && isset( $last_e['compression_method'] ) ? (string) $last_e['compression_method'] : '',
					'last_snapshot_max_bytes'    => is_array( $last_e ) && isset( $last_e['snapshot_max_bytes'] ) ? (int) $last_e['snapshot_max_bytes'] : 0,
					'flush_entries'              => $chunk_window_entries,
				)
			);
		}

		clearstatcache( true, $chunk_path );
		$chunk_size = file_exists( $chunk_path ) ? (int) filesize( $chunk_path ) : 0;

		return array(
			'next_offset'                => $next_offset,
			'done'                       => $done,
			'chunk_path'                 => $chunk_path,
			'chunk_size'                 => $chunk_size,
			'file_count'                 => $added_files,
			'added_files'                => $added_files,
			'missing_files'              => $missing_files,
			'failed_additions'           => $failed_additions,
			'skipped_lines'              => $skipped_lines,
			'added_bytes_store'          => $added_bytes_store,
			'added_bytes_compressible'   => $added_bytes_compressible,
			'missing_bytes_store'        => $missing_bytes_store,
			'missing_bytes_compressible' => $missing_bytes_compressible,
			'failed_bytes_store'         => $failed_bytes_store,
			'failed_bytes_compressible'  => $failed_bytes_compressible,
			'volatile_sample'            => $volatile_sample,
			'database_sql_added'         => $database_sql_added,
		);
	}

	/**
	 * Locate and read the End Of Central Directory record at the end of a chunk ZIP.
	 *
	 * Scans backwards from EOF looking for the EOCD signature (0x06054b50). Tolerates a small ZIP comment.
	 *
	 * @since 8.7.0
	 *
	 * @param resource $handle Open file handle (rb).
	 * @param int      $file_size Total file size.
	 * @return array|WP_Error Array with eocd_offset, total_entries, cd_size, cd_offset, comment_length.
	 */
	private function read_chunk_eocd_record( $handle, $file_size ) {
		$file_size = (int) $file_size;
		if ( $file_size < 22 ) {
			return new WP_Error( 'chunk_eocd_too_small', 'Chunk archive is smaller than EOCD record.' );
		}

		// EOCD is 22 bytes minimum; comment can be up to 65535 bytes. Search the last 64KB + 22B.
		$search_size  = (int) min( $file_size, 22 + 0xFFFF );
		$search_start = $file_size - $search_size;
		fseek( $handle, $search_start ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
		$buffer = fread( $handle, $search_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( false === $buffer ) {
			return new WP_Error( 'chunk_eocd_read_failed', 'Failed to read EOCD search window.' );
		}

		$signature = "\x50\x4b\x05\x06";
		$pos       = strrpos( $buffer, $signature );
		if ( false === $pos ) {
			return new WP_Error( 'chunk_eocd_signature_missing', 'EOCD signature not found in chunk archive.' );
		}

		// Validate the comment length matches remaining bytes (defends against false-positive signature inside data).
		if ( $pos + 22 > strlen( $buffer ) ) {
			return new WP_Error( 'chunk_eocd_truncated', 'EOCD record is truncated.' );
		}
		$record         = substr( $buffer, $pos, 22 );
		$record_unpack  = unpack( 'Vsig/vdisk/vcd_disk/vdisk_entries/ventries/Vcd_size/Vcd_offset/vcomment_len', $record );
		if ( ! is_array( $record_unpack ) ) {
			return new WP_Error( 'chunk_eocd_unpack_failed', 'Failed to parse EOCD record.' );
		}
		$comment_len = (int) $record_unpack['comment_len'];
		if ( $pos + 22 + $comment_len !== strlen( $buffer ) ) {
			// Try other earlier candidates by walking backwards (rare with our chunks, but be safe).
			$alt_pos = $pos;
			while ( true ) {
				$alt_pos = strrpos( substr( $buffer, 0, $alt_pos ), $signature );
				if ( false === $alt_pos ) {
					break;
				}
				if ( $alt_pos + 22 > strlen( $buffer ) ) {
					continue;
				}
				$alt_record = substr( $buffer, $alt_pos, 22 );
				$alt_unpack = unpack( 'Vsig/vdisk/vcd_disk/vdisk_entries/ventries/Vcd_size/Vcd_offset/vcomment_len', $alt_record );
				if ( ! is_array( $alt_unpack ) ) {
					continue;
				}
				if ( $alt_pos + 22 + (int) $alt_unpack['comment_len'] === strlen( $buffer ) ) {
					$pos           = $alt_pos;
					$record_unpack = $alt_unpack;
					break;
				}
			}
		}

		$entries  = (int) $record_unpack['entries'];
		$cd_size  = (int) $record_unpack['cd_size'];
		$cd_offset = (int) $record_unpack['cd_offset'];
		// Detect ZIP64 sentinel values; we abort here so the caller can fall back to the single-archive flow.
		if ( 0xFFFF === $entries || 0xFFFFFFFF === $cd_size || 0xFFFFFFFF === $cd_offset ) {
			return new WP_Error( 'chunk_eocd_zip64', 'Chunk archive uses ZIP64 records, which are not supported by the chunked path.' );
		}

		return array(
			'eocd_offset'    => $search_start + $pos,
			'total_entries'  => $entries,
			'cd_size'        => $cd_size,
			'cd_offset'      => $cd_offset,
			'comment_length' => (int) $record_unpack['comment_len'],
		);
	}

	/**
	 * Read all Central Directory Header entries from an open chunk ZIP handle.
	 *
	 * Returns an ordered list of entries with their raw CDH bytes plus the parsed local-header offset and
	 * compressed size we need to copy entry data from the chunk.
	 *
	 * @since 8.7.0
	 *
	 * @param resource $handle    Open chunk file handle.
	 * @param int      $cd_offset Central directory absolute offset within the chunk.
	 * @param int      $cd_size   Central directory size in bytes.
	 * @param int      $entries   Total entry count expected.
	 * @return array|WP_Error List of entries [ {raw_cdh, name_length, extra_length, comment_length, comp_size, lfh_offset, gp_flag} ] or WP_Error.
	 */
	private function read_chunk_cdh_entries( $handle, $cd_offset, $cd_size, $entries ) {
		fseek( $handle, $cd_offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
		$cd_buffer = fread( $handle, $cd_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( false === $cd_buffer || strlen( $cd_buffer ) !== (int) $cd_size ) {
			return new WP_Error( 'chunk_cdh_read_failed', 'Failed to read central directory bytes from chunk.' );
		}

		$out      = array();
		$pos      = 0;
		$cd_total = strlen( $cd_buffer );

		for ( $i = 0; $i < $entries; $i++ ) {
			if ( $pos + 46 > $cd_total ) {
				return new WP_Error( 'chunk_cdh_truncated', 'Chunk central directory entry is truncated.' );
			}
			$header        = substr( $cd_buffer, $pos, 46 );
			$header_unpack = unpack(
				'Vsig/vversion_made/vversion_needed/vgp_flag/vmethod/vmtime/vmdate/Vcrc/Vcomp_size/Vuncomp_size/vname_len/vextra_len/vcomment_len/vdisk_no/vint_attrs/Vext_attrs/Voffset',
				$header
			);
			if ( ! is_array( $header_unpack ) ) {
				return new WP_Error( 'chunk_cdh_unpack_failed', 'Failed to parse a central directory entry.' );
			}
			if ( 0x02014b50 !== (int) $header_unpack['sig'] ) {
				return new WP_Error( 'chunk_cdh_bad_signature', 'Bad central directory signature in chunk.' );
			}

			$name_len    = (int) $header_unpack['name_len'];
			$extra_len   = (int) $header_unpack['extra_len'];
			$comment_len = (int) $header_unpack['comment_len'];
			$total_len   = 46 + $name_len + $extra_len + $comment_len;
			if ( $pos + $total_len > $cd_total ) {
				return new WP_Error( 'chunk_cdh_entry_truncated', 'Chunk central directory entry data is truncated.' );
			}

			$comp_size = (int) $header_unpack['comp_size'];
			$lfh_off   = (int) $header_unpack['offset'];
			$gp_flag   = (int) $header_unpack['gp_flag'];
			// Bail to single-archive flow if a chunk entry is ZIP64-extended.
			if ( 0xFFFFFFFF === $comp_size || 0xFFFFFFFF === $lfh_off || 0xFFFFFFFF === (int) $header_unpack['uncomp_size'] ) {
				return new WP_Error( 'chunk_cdh_zip64_entry', 'Chunk contains a ZIP64-extended entry, which the chunked path does not support.' );
			}
			// The merged archive copies LFH + entry data byte-for-byte without rewriting CRCs or appending data descriptors.
			// Bail when an entry uses a data descriptor (gp_flag bit 3) so we never produce a malformed merged archive.
			if ( 0 !== ( $gp_flag & 0x0008 ) ) {
				return new WP_Error( 'chunk_cdh_data_descriptor', 'Chunk contains a data-descriptor entry, which the chunked merge path does not support.' );
			}

			$out[] = array(
				'raw_cdh'      => substr( $cd_buffer, $pos, $total_len ),
				'name_length'  => $name_len,
				'extra_length' => $extra_len,
				'comment_length' => $comment_len,
				'comp_size'    => $comp_size,
				'lfh_offset'   => $lfh_off,
				'gp_flag'      => $gp_flag,
			);
			$pos += $total_len;
		}

		return $out;
	}

	/**
	 * Write all bytes to a stream, looping on partial writes and retrying on transient failures.
	 *
	 * PHP's fwrite() is documented to potentially return fewer bytes than requested even on success;
	 * on shared hosts with cluster/network file systems (NFS/Gluster/Ceph) under I/O load, both
	 * partial writes and brief zero/false returns are routine. This helper loops until all bytes
	 * are written or up to $max_retries consecutive false/zero returns occur (with $retry_delay_ms
	 * between retries) — at which point it gives up and returns false.
	 *
	 * Buffer-size assumption: callers should pass per-call buffers <= 1 MB. The substr() copy inside
	 * the retry loop scales with the remaining bytes, and typical high-compatibility mode hosts run
	 * with memory_limit = 128M. Keeping per-call buffers <= 1 MB caps the worst-case retry-storm
	 * transient memory under ~5 MB even with 3 stacked retries.
	 *
	 * @since 8.7.0
	 *
	 * @param resource $handle         Open writable stream.
	 * @param string   $data           Bytes to write.
	 * @param int      $max_retries    Number of retries on consecutive false/zero returns. Default 3.
	 * @param int      $retry_delay_ms Delay between retries (milliseconds). Default 100.
	 * @return int|false Total bytes written on success; false if a hard write failure persisted past retries.
	 */
	private function write_all_bytes( $handle, $data, $max_retries = 3, $retry_delay_ms = 100 ) {
		$length = strlen( $data );
		if ( 0 === $length ) {
			return 0;
		}
		$offset                    = 0;
		$consecutive_zero_or_false = 0;
		while ( $offset < $length ) {
			$piece = substr( $data, $offset );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$w = fwrite( $handle, $piece );
			if ( false === $w || 0 === $w ) {
				$consecutive_zero_or_false++;
				if ( $consecutive_zero_or_false > $max_retries ) {
					return false;
				}
				usleep( max( 0, (int) $retry_delay_ms ) * 1000 );
				continue;
			}
			$consecutive_zero_or_false = 0;
			$offset                   += (int) $w;
		}
		return $offset;
	}

	/**
	 * Read exactly $length bytes from a stream, looping on partial reads.
	 *
	 * Loops on partial reads and tolerates up to $max_retries consecutive false/empty returns with
	 * a $retry_delay_ms sleep between retries. An empty return when feof() is true is treated as
	 * an unexpected short-read and bails. Cluster/network file systems can return partial reads
	 * mid-file under I/O load, so a strict equality check on a single fread() is unsafe.
	 *
	 * @since 8.7.0
	 *
	 * @param resource $handle         Open readable stream.
	 * @param int      $length         Exact number of bytes to read.
	 * @param int      $max_retries    Number of retries on consecutive false/empty returns. Default 3.
	 * @param int      $retry_delay_ms Delay between retries (milliseconds). Default 100.
	 * @return string|false The exact bytes on success; false on hard read failure or unexpected EOF.
	 */
	private function read_exact_bytes( $handle, $length, $max_retries = 3, $retry_delay_ms = 100 ) {
		$length = (int) $length;
		if ( $length <= 0 ) {
			return '';
		}
		$buf                       = '';
		$consecutive_zero_or_false = 0;
		while ( strlen( $buf ) < $length ) {
			$need = $length - strlen( $buf );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$r = fread( $handle, $need );
			if ( false === $r || '' === $r ) {
				if ( '' === $r && feof( $handle ) ) {
					return false;
				}
				$consecutive_zero_or_false++;
				if ( $consecutive_zero_or_false > $max_retries ) {
					return false;
				}
				usleep( max( 0, (int) $retry_delay_ms ) * 1000 );
				continue;
			}
			$consecutive_zero_or_false = 0;
			$buf                      .= $r;
		}
		return $buf;
	}

	/**
	 * Build structured diagnostic data for a pack-phase I/O failure.
	 *
	 * Captures host/runtime context (PHP last error, free disk space at the target volume, SAPI name)
	 * alongside any caller-supplied context (chunk_index, chunk_path, pack_offset, bytes_attempted,
	 * bytes_written, target_path, etc.) so that pack-phase WP_Errors carry enough information to
	 * triage similar failures from logs alone.
	 *
	 * @since 8.7.0
	 *
	 * @param array $context Caller-supplied context.
	 * @return array Context merged with disk_free_bytes, php_last_error_message, php_last_error_type, sapi_name.
	 */
	private function build_pack_io_error_context( array $context ) {
		$disk_free = -1;
		if ( ! empty( $context['target_path'] ) ) {
			$dir = dirname( (string) $context['target_path'] );
			if ( '' !== $dir && is_dir( $dir ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$df = @disk_free_space( $dir );
				if ( false !== $df ) {
					$disk_free = (int) $df;
				}
			}
		}
		$last_err   = error_get_last();
		$last_msg   = isset( $last_err['message'] ) ? (string) $last_err['message'] : '';

		// Detect quota/space-exhaustion failures from the most recent PHP error message. fwrite()
		// surfaces the underlying errno via the warning text on Linux: errno=28 is ENOSPC ("No space
		// left on device"), errno=122 is EDQUOT ("Disk quota exceeded"). Surfacing this as a derived
		// flag lets the orchestrator turn the generic "Failed to write entry data" into an actionable
		// user-facing message.
		$quota_or_space_exceeded = 'none';
		if ( '' !== $last_msg ) {
			if ( false !== stripos( $last_msg, 'Disk quota exceeded' ) || false !== stripos( $last_msg, 'errno=122' ) ) {
				$quota_or_space_exceeded = 'quota';
			} elseif ( false !== stripos( $last_msg, 'No space left on device' ) || false !== stripos( $last_msg, 'errno=28' ) ) {
				$quota_or_space_exceeded = 'space';
			}
		}

		return array_merge(
			$context,
			array(
				'php_last_error_message'   => $last_msg,
				'php_last_error_type'      => isset( $last_err['type'] ) ? (int) $last_err['type'] : 0,
				'disk_free_bytes'          => $disk_free,
				'sapi_name'                => function_exists( 'php_sapi_name' ) ? (string) php_sapi_name() : '',
				'quota_or_space_exceeded'  => $quota_or_space_exceeded,
			)
		);
	}

	/**
	 * Pack a list of completed chunk-{NNN}.zip archives into the final $backup_path using raw fwrite.
	 *
	 * This intentionally avoids `ZipArchive::close()` on the merged file. Instead it copies each chunk's
	 * Local File Header + entry data byte-for-byte to the merged archive, then writes a single Central
	 * Directory + EOCD at the end via `fwrite`. `fclose()` on a flat fwrite stream is a buffer flush, not
	 * a rewrite/rename, so it does not trigger the silent-close failure that `ZipArchive::close()` does
	 * in libzip's append mode on the affected hosting environments.
	 *
	 * The pack is resumable across HTTP requests:
	 * - `pack_offset` is the next byte to write in $backup_path.
	 * - `pack_chunk_index` is the next 0-based index into $chunks_files to process (process_archive_phase_chunked
	 *   builds the ordered list of chunk paths in archive_chunks_files, and chunked_chunks_index is the count of
	 *   chunks produced).
	 * - `pack_entry_in_chunk_index` is the per-chunk resume cursor: the 0-based index of the next entry to
	 *   process within the current chunk after a mid-chunk time-budget yield. Always reset to 0 once the
	 *   chunk is fully consumed.
	 * - `cdh_path` is a staging file holding accumulated, offset-adjusted Central Directory bytes.
	 * - `entries_count` is the running entry count.
	 *
	 * On time-budget exhaustion, the method persists progress and returns done=false. On final completion it
	 * appends the staged CDH followed by the EOCD record and returns done=true.
	 *
	 * After each chunk has been fully drained into the merged archive, the optional `$on_chunk_complete`
	 * callback is invoked. The orchestrator uses this hook to durably persist the new pack state and
	 * (best-effort) evict the just-drained chunk file from disk in that order. Persisting before evicting
	 * keeps resume safe: if the worker dies between persistence and eviction the chunk file simply remains
	 * on disk as harmless orphan; if it dies before either step the persisted state still references the
	 * old `pack_chunk_index` and the chunk file is also still on disk. Eviction caps peak transient disk
	 * usage at roughly (largest single chunk) + (merged archive size so far), which is critical on shared
	 * hosts where the per-user disk quota is much smaller than the underlying volume's free space.
	 *
	 * @since 8.7.0
	 *
	 * @param string        $backup_path         Final backup ZIP path being assembled.
	 * @param array         $chunks_files        Ordered list of chunk metadata (each item has 'path').
	 * @param array         $pack_state          Mutable pack state with keys: pack_offset, pack_chunk_index,
	 *                                           pack_entry_in_chunk_index, cdh_path, entries_count, cdh_size.
	 * @param int           $time_budget_seconds Per-request time budget for the pack phase.
	 * @param callable|null $on_chunk_complete   Optional hook invoked after each chunk is fully drained.
	 *                                           Signature: function( array $progress, string $completed_chunk_path,
	 *                                           array $completed_chunk_meta ) : void. Receives the new pack state
	 *                                           keys (pack_offset, pack_chunk_index, pack_entry_in_chunk_index,
	 *                                           entries_count, cdh_size). Use it to persist state and evict the
	 *                                           drained chunk in that order.
	 * @return array|WP_Error On success: {done, pack_offset, pack_chunk_index, pack_entry_in_chunk_index,
	 *                                      entries_count, cdh_size, final_size}. WP_Error on failure.
	 */
	public function pack_chunks_into_archive( $backup_path, $chunks_files, $pack_state, $time_budget_seconds, $on_chunk_complete = null ) {
		$backup_path         = (string) $backup_path;
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );

		if ( '' === $backup_path ) {
			return new WP_Error( 'pack_archive_path_missing', __( 'Final archive path is missing for chunked pack.', 'admin-site-enhancements' ) );
		}

		if ( ! is_array( $chunks_files ) || empty( $chunks_files ) ) {
			return new WP_Error( 'pack_no_chunks', __( 'No archive chunks are available to pack.', 'admin-site-enhancements' ) );
		}

		$pack_offset        = isset( $pack_state['pack_offset'] ) ? (int) $pack_state['pack_offset'] : 0;
		$pack_chunk_index   = isset( $pack_state['pack_chunk_index'] ) ? (int) $pack_state['pack_chunk_index'] : 0;
		$cdh_path           = isset( $pack_state['cdh_path'] ) ? (string) $pack_state['cdh_path'] : '';
		$entries_count      = isset( $pack_state['entries_count'] ) ? (int) $pack_state['entries_count'] : 0;
		$cdh_size           = isset( $pack_state['cdh_size'] ) ? (int) $pack_state['cdh_size'] : 0;
		// Mid-chunk resume: how many entries of the *current* chunk have already been packed by a prior request.
		// Always reset to 0 once a chunk is fully consumed, so each new chunk starts from its first entry.
		$resume_entry_index = isset( $pack_state['pack_entry_in_chunk_index'] ) ? max( 0, (int) $pack_state['pack_entry_in_chunk_index'] ) : 0;

		if ( '' === $cdh_path ) {
			return new WP_Error( 'pack_cdh_path_missing', __( 'CDH staging file path is missing for chunked pack.', 'admin-site-enhancements' ) );
		}

		// On first call, create $backup_path empty (truncate) and create empty CDH staging.
		if ( 0 === $pack_chunk_index && 0 === $pack_offset && 0 === $cdh_size ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$truncate = fopen( $backup_path, 'wb' );
			if ( false === $truncate ) {
				return new WP_Error( 'pack_archive_open_failed', __( 'Failed to create the merged archive file.', 'admin-site-enhancements' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $truncate );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$cdh_init = fopen( $cdh_path, 'wb' );
			if ( false === $cdh_init ) {
				return new WP_Error( 'pack_cdh_create_failed', __( 'Failed to create the central directory staging file.', 'admin-site-enhancements' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $cdh_init );
		} else {
			// On resume, truncate $backup_path back to the recorded pack_offset to recover from a partial write.
			clearstatcache( true, $backup_path );
			if ( ! file_exists( $backup_path ) ) {
				return new WP_Error( 'pack_archive_missing_on_resume', __( 'Final archive file is missing on pack resume.', 'admin-site-enhancements' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$resume_handle = fopen( $backup_path, 'rb+' );
			if ( false === $resume_handle ) {
				return new WP_Error( 'pack_archive_open_failed_on_resume', __( 'Failed to reopen the merged archive on pack resume.', 'admin-site-enhancements' ) );
			}
			ftruncate( $resume_handle, $pack_offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_ftruncate
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $resume_handle );

			// Truncate CDH staging to the recorded size so we cleanly drop any half-staged entries from a prior partial run.
			clearstatcache( true, $cdh_path );
			if ( file_exists( $cdh_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$cdh_resume = fopen( $cdh_path, 'rb+' );
				if ( false === $cdh_resume ) {
					return new WP_Error( 'pack_cdh_open_failed_on_resume', __( 'Failed to reopen the central directory staging file on pack resume.', 'admin-site-enhancements' ) );
				}
				ftruncate( $cdh_resume, $cdh_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_ftruncate
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $cdh_resume );
			} else {
				// CDH staging file is missing on resume; rebuild from scratch is unsafe — abort with an explicit error.
				return new WP_Error( 'pack_cdh_missing_on_resume', __( 'Central directory staging file is missing on pack resume.', 'admin-site-enhancements' ) );
			}
		}

		// Open final archive for binary append.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out_handle = fopen( $backup_path, 'rb+' );
		if ( false === $out_handle ) {
			return new WP_Error( 'pack_archive_append_failed', __( 'Failed to open the merged archive for writing.', 'admin-site-enhancements' ) );
		}
		fseek( $out_handle, $pack_offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek

		// CDH staging is opened for binary append. We never seek backward in this file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$cdh_handle = fopen( $cdh_path, 'ab' );
		if ( false === $cdh_handle ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out_handle );
			return new WP_Error( 'pack_cdh_open_failed', __( 'Failed to open the central directory staging file for writing.', 'admin-site-enhancements' ) );
		}

		$start_time = microtime( true );
		// 1 MB raw copy buffer. Intentionally capped at 1 MB: write_all_bytes() / read_exact_bytes() may allocate
		// a substr() copy of the remaining buffer on each retry, and high-compatibility hosts typically run with
		// memory_limit = 128M (e.g. LiteSpeed shared hosts where the partial-write failures originated). Raising
		// this above 1 MB without raising memory_limit can amplify memory pressure under retry storms.
		$copy_buffer = 1024 * 1024;

		$total_chunks = count( $chunks_files );
		$done         = false;

		while ( $pack_chunk_index < $total_chunks ) {
			if ( ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - 1.0 ) ) {
				break;
			}

			$chunk_meta = $chunks_files[ $pack_chunk_index ];
			$chunk_path = is_array( $chunk_meta ) && isset( $chunk_meta['path'] ) ? (string) $chunk_meta['path'] : '';
			if ( '' === $chunk_path || ! file_exists( $chunk_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out_handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $cdh_handle );
				return new WP_Error(
					'pack_chunk_missing',
					sprintf(
						/* translators: %s: chunk archive path */
						__( 'A chunk archive is missing during pack: %s', 'admin-site-enhancements' ),
						$chunk_path
					),
					array(
						'chunk_path'  => $chunk_path,
						'chunk_index' => $pack_chunk_index,
					)
				);
			}

			clearstatcache( true, $chunk_path );
			$chunk_size = (int) filesize( $chunk_path );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$in_handle = fopen( $chunk_path, 'rb' );
			if ( false === $in_handle ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out_handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $cdh_handle );
				return new WP_Error( 'pack_chunk_open_failed', __( 'Failed to open a chunk archive for reading.', 'admin-site-enhancements' ) );
			}

			$eocd = $this->read_chunk_eocd_record( $in_handle, $chunk_size );
			if ( is_wp_error( $eocd ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in_handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out_handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $cdh_handle );
				return $eocd;
			}

			$cdh_entries = $this->read_chunk_cdh_entries(
				$in_handle,
				(int) $eocd['cd_offset'],
				(int) $eocd['cd_size'],
				(int) $eocd['total_entries']
			);
			if ( is_wp_error( $cdh_entries ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in_handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out_handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $cdh_handle );
				return $cdh_entries;
			}

			foreach ( $cdh_entries as $entry_index => $entry ) {
				// Mid-chunk resume: skip entries already written by a prior pack request.
				if ( $entry_index < $resume_entry_index ) {
					continue;
				}

				// Per-entry time-budget yield. We only yield *between* entries of the resumed run, never on the
				// very first entry (entry_index == resume_entry_index), so we always make forward progress even
				// if the budget is already nearly used up at request start.
				if ( $entry_index > $resume_entry_index
					&& ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - 1.0 ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_handle );

					clearstatcache( true, $backup_path );
					$final_size = file_exists( $backup_path ) ? (int) filesize( $backup_path ) : 0;

					return array(
						'done'                      => false,
						'pack_offset'               => $pack_offset,
						'pack_chunk_index'          => $pack_chunk_index,
						'pack_entry_in_chunk_index' => (int) $entry_index,
						'entries_count'             => $entries_count,
						'cdh_size'                  => $cdh_size,
						'final_size'                => $final_size,
					);
				}

				// Read LFH (30 bytes) at lfh_offset, then name+extra, then compressed data.
				fseek( $in_handle, (int) $entry['lfh_offset'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
				$lfh = $this->read_exact_bytes( $in_handle, 30 );
				if ( false === $lfh ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_handle );
					return new WP_Error(
						'pack_lfh_read_failed',
						__( 'Failed to read a local file header from a chunk archive.', 'admin-site-enhancements' ),
						$this->build_pack_io_error_context( array(
							'pack_offset'      => $pack_offset,
							'chunk_index'      => $pack_chunk_index,
							'chunk_path'       => $chunk_path,
							'target_path'      => $backup_path,
							'lfh_offset'       => (int) $entry['lfh_offset'],
							'bytes_attempted'  => 30,
							'entry_index'      => (int) $entry_index,
							'entry_relative'   => isset( $entry['name'] ) ? (string) $entry['name'] : '',
						) )
					);
				}
				$lfh_unpack = unpack( 'Vsig/vversion_needed/vgp_flag/vmethod/vmtime/vmdate/Vcrc/Vcomp_size/Vuncomp_size/vname_len/vextra_len', $lfh );
				if ( ! is_array( $lfh_unpack ) || 0x04034b50 !== (int) $lfh_unpack['sig'] ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_handle );
					return new WP_Error( 'pack_lfh_bad_signature', __( 'A local file header signature is missing in a chunk archive.', 'admin-site-enhancements' ) );
				}
				$lfh_name_len  = (int) $lfh_unpack['name_len'];
				$lfh_extra_len = (int) $lfh_unpack['extra_len'];
				$lfh_total_len = 30 + $lfh_name_len + $lfh_extra_len;

				$lfh_name_extra = '';
				if ( ( $lfh_name_len + $lfh_extra_len ) > 0 ) {
					$lfh_name_extra = $this->read_exact_bytes( $in_handle, $lfh_name_len + $lfh_extra_len );
					if ( false === $lfh_name_extra ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $in_handle );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $out_handle );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $cdh_handle );
						return new WP_Error(
							'pack_lfh_name_extra_read_failed',
							__( 'Failed to read local file header name/extra fields from a chunk archive.', 'admin-site-enhancements' ),
							$this->build_pack_io_error_context( array(
								'pack_offset'      => $pack_offset,
								'chunk_index'      => $pack_chunk_index,
								'chunk_path'       => $chunk_path,
								'target_path'      => $backup_path,
								'bytes_attempted'  => $lfh_name_len + $lfh_extra_len,
								'entry_index'      => (int) $entry_index,
								'entry_relative'   => isset( $entry['name'] ) ? (string) $entry['name'] : '',
							) )
						);
					}
				}

				// Capture the position where this entry will live in the merged archive.
				$entry_merged_offset = $pack_offset;

				// Write LFH + name + extra to the merged archive.
				$lfh_block = $lfh . $lfh_name_extra;
				$written   = $this->write_all_bytes( $out_handle, $lfh_block );
				if ( false === $written || $written !== strlen( $lfh_block ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_handle );
					return new WP_Error(
						'pack_lfh_write_failed',
						__( 'Failed to write a local file header into the merged archive.', 'admin-site-enhancements' ),
						$this->build_pack_io_error_context( array(
							'pack_offset'     => $pack_offset,
							'chunk_index'     => $pack_chunk_index,
							'chunk_path'      => $chunk_path,
							'target_path'     => $backup_path,
							'bytes_attempted' => strlen( $lfh_block ),
							'bytes_written'   => is_int( $written ) ? $written : 0,
							'entry_index'     => (int) $entry_index,
							'entry_relative'  => isset( $entry['name'] ) ? (string) $entry['name'] : '',
						) )
					);
				}
				$pack_offset += $lfh_total_len;

				// Copy the compressed data byte-for-byte using a buffered raw copy.
				$bytes_remaining = (int) $entry['comp_size'];
				while ( $bytes_remaining > 0 ) {
					$read_size = (int) min( $copy_buffer, $bytes_remaining );
					$data      = $this->read_exact_bytes( $in_handle, $read_size );
					if ( false === $data ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $in_handle );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $out_handle );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $cdh_handle );
						return new WP_Error(
							'pack_entry_read_failed',
							__( 'Failed to read entry data from a chunk archive.', 'admin-site-enhancements' ),
							$this->build_pack_io_error_context( array(
								'pack_offset'     => $pack_offset,
								'chunk_index'     => $pack_chunk_index,
								'chunk_path'      => $chunk_path,
								'target_path'     => $backup_path,
								'bytes_attempted' => $read_size,
								'bytes_remaining' => $bytes_remaining,
								'entry_index'     => (int) $entry_index,
								'entry_relative'  => isset( $entry['name'] ) ? (string) $entry['name'] : '',
							) )
						);
					}
					$wrote = $this->write_all_bytes( $out_handle, $data );
					if ( false === $wrote || $wrote !== $read_size ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $in_handle );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $out_handle );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $cdh_handle );
						return new WP_Error(
							'pack_entry_write_failed',
							__( 'Failed to write entry data into the merged archive.', 'admin-site-enhancements' ),
							$this->build_pack_io_error_context( array(
								'pack_offset'     => $pack_offset,
								'chunk_index'     => $pack_chunk_index,
								'chunk_path'      => $chunk_path,
								'target_path'     => $backup_path,
								'bytes_attempted' => $read_size,
								'bytes_written'   => is_int( $wrote ) ? $wrote : 0,
								'bytes_remaining' => $bytes_remaining,
								'entry_index'     => (int) $entry_index,
								'entry_relative'  => isset( $entry['name'] ) ? (string) $entry['name'] : '',
							) )
						);
					}
					$pack_offset      += $read_size;
					$bytes_remaining  -= $read_size;
				}

				// Build a CDH entry whose only modification is the local-header offset (last 4 bytes before name/extra/comment).
				$raw_cdh = $entry['raw_cdh'];
				if ( $entry_merged_offset >= 0xFFFFFFFF ) {
					// Refuse: the chunked path does not implement ZIP64 in CDH offsets. The pack would otherwise produce a non-conformant archive.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_handle );
					return new WP_Error( 'pack_offset_exceeds_zip32', __( 'The merged archive exceeds 4 GB. The chunked path does not support archives larger than 4 GB; turn off high-compatibility mode for this backup.', 'admin-site-enhancements' ) );
				}
				// CDH layout (offsets within the 46-byte fixed prefix): the 4-byte local header offset is at offset 42.
				$raw_cdh = substr_replace( $raw_cdh, pack( 'V', $entry_merged_offset ), 42, 4 );

				$cdh_written = $this->write_all_bytes( $cdh_handle, $raw_cdh );
				if ( false === $cdh_written || $cdh_written !== strlen( $raw_cdh ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_handle );
					return new WP_Error(
						'pack_cdh_write_failed',
						__( 'Failed to stage a central directory entry during pack.', 'admin-site-enhancements' ),
						$this->build_pack_io_error_context( array(
							'pack_offset'     => $pack_offset,
							'chunk_index'     => $pack_chunk_index,
							'chunk_path'      => $chunk_path,
							'target_path'     => $cdh_path,
							'bytes_attempted' => strlen( $raw_cdh ),
							'bytes_written'   => is_int( $cdh_written ) ? $cdh_written : 0,
							'entry_index'     => (int) $entry_index,
							'entry_relative'  => isset( $entry['name'] ) ? (string) $entry['name'] : '',
						) )
					);
				}
				$entries_count++;
				$cdh_size += strlen( $raw_cdh );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in_handle );

			// Chunk fully consumed: reset the per-chunk resume index so the next chunk starts from its first entry.
			$resume_entry_index = 0;
			$pack_chunk_index++;

			// Notify the orchestrator. The orchestrator is responsible for (1) durably persisting the
			// new pack state and (2) evicting the just-drained chunk file, in that order. We must not
			// touch the chunk file from inside this method: persistence-then-eviction sequencing must
			// be controlled by the caller so a worker that dies in between never strands the pack
			// state ahead of the disk reality.
			if ( is_callable( $on_chunk_complete ) ) {
				$progress = array(
					'pack_offset'               => $pack_offset,
					'pack_chunk_index'          => $pack_chunk_index,
					'pack_entry_in_chunk_index' => 0,
					'entries_count'             => $entries_count,
					'cdh_size'                  => $cdh_size,
				);
				call_user_func( $on_chunk_complete, $progress, $chunk_path, is_array( $chunk_meta ) ? $chunk_meta : array() );
			}
		}

		if ( $pack_chunk_index >= $total_chunks ) {
			// All entries have been streamed. Append staged CDH and write the EOCD record.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $cdh_handle );

			$cd_start_offset = $pack_offset;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$cdh_read = fopen( $cdh_path, 'rb' );
			if ( false === $cdh_read ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out_handle );
				return new WP_Error( 'pack_cdh_open_for_append_failed', __( 'Failed to open the central directory staging file for the merge step.', 'admin-site-enhancements' ) );
			}

			$cd_total_size = 0;
			while ( ! feof( $cdh_read ) ) {
				// fread() in a streaming-merge loop is allowed to return fewer than $copy_buffer bytes mid-file,
				// so we use a non-strict raw fread() here (any short read is fine — feof() drives loop termination).
				// We *do* defend against a hard false return.
				$buf = fread( $cdh_read, $copy_buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $buf ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $cdh_read );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out_handle );
					return new WP_Error(
						'pack_cdh_read_failed',
						__( 'Failed to read the central directory staging file during merge.', 'admin-site-enhancements' ),
						$this->build_pack_io_error_context( array(
							'pack_offset'     => $pack_offset,
							'chunk_index'     => $pack_chunk_index,
							'cdh_path'        => $cdh_path,
							'target_path'     => $backup_path,
							'bytes_attempted' => $copy_buffer,
						) )
					);
				}
				$len = strlen( $buf );
				if ( $len > 0 ) {
					$wrote = $this->write_all_bytes( $out_handle, $buf );
					if ( false === $wrote || $wrote !== $len ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $cdh_read );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $out_handle );
						return new WP_Error(
							'pack_cdh_append_failed',
							__( 'Failed to append the central directory into the merged archive.', 'admin-site-enhancements' ),
							$this->build_pack_io_error_context( array(
								'pack_offset'     => $pack_offset,
								'chunk_index'     => $pack_chunk_index,
								'cdh_path'        => $cdh_path,
								'target_path'     => $backup_path,
								'bytes_attempted' => $len,
								'bytes_written'   => is_int( $wrote ) ? $wrote : 0,
							) )
						);
					}
					$cd_total_size += $len;
					$pack_offset   += $len;
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $cdh_read );

			// Write a non-ZIP64 EOCD; pack_offset is guaranteed < 4 GB at this point because we abort on entry offset overflow above.
			$eocd_record = pack(
				'VvvvvVVv',
				0x06054b50, // Signature.
				0,           // This disk.
				0,           // Disk where CD starts.
				$entries_count, // Total number of CDH records on this disk.
				$entries_count, // Total number of CDH records.
				$cd_total_size, // Size of CDH.
				$cd_start_offset, // Offset of CDH.
				0 // Comment length.
			);

			$wrote_eocd = $this->write_all_bytes( $out_handle, $eocd_record );
			if ( false === $wrote_eocd || $wrote_eocd !== strlen( $eocd_record ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out_handle );
				return new WP_Error(
					'pack_eocd_write_failed',
					__( 'Failed to write the End Of Central Directory record into the merged archive.', 'admin-site-enhancements' ),
					$this->build_pack_io_error_context( array(
						'pack_offset'     => $pack_offset,
						'target_path'     => $backup_path,
						'bytes_attempted' => strlen( $eocd_record ),
						'bytes_written'   => is_int( $wrote_eocd ) ? $wrote_eocd : 0,
					) )
				);
			}
			$pack_offset += strlen( $eocd_record );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out_handle );

			// Best-effort: remove staging CDH; caller will also clean up the chunks dir.
			if ( file_exists( $cdh_path ) ) {
				wp_delete_file( $cdh_path );
			}

			$done = true;
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $cdh_handle );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out_handle );
		}

		clearstatcache( true, $backup_path );
		$final_size = file_exists( $backup_path ) ? (int) filesize( $backup_path ) : 0;

		return array(
			'done'                      => $done,
			'pack_offset'               => $pack_offset,
			'pack_chunk_index'          => $pack_chunk_index,
			// Always reset between-chunk; on completion ($done=true) and on between-chunk yield this is 0.
			'pack_entry_in_chunk_index' => 0,
			'entries_count'             => $entries_count,
			'cdh_size'                  => $cdh_size,
			'final_size'                => $final_size,
		);
	}

	/**
	 * Detect whether archive has encrypted entries.
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip Open ZipArchive instance.
	 * @return bool
	 */
	private function archive_has_encrypted_entries( $zip ) {
		$num_files = (int) $zip->numFiles;
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat || ! is_array( $stat ) ) {
				continue;
			}
			$enc_method = isset( $stat['encryption_method'] ) ? (int) $stat['encryption_method'] : 0;
			if ( $enc_method > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Append files to a ZIP archive from a JSONL queue in resumable chunks.
	 *
	 * This is designed to run within a short time budget per request, then return
	 * the next offset so a subsequent loopback request can continue.
	 *
	 * Queue format: one JSON array per line: [relative_path, absolute_path]
	 *
	 * @since 8.7.0
	 *
	 * @param string        $archive_path          Path to the ZIP archive.
	 * @param string        $queue_path            Path to the JSONL queue file.
	 * @param int           $offset                Current queue offset (lines already processed).
	 * @param int           $total                 Total number of queue entries.
	 * @param array         $no_compress_extensions Extensions that should be stored (no compression).
	 * @param int           $expected_size         Expected final ZIP size estimate (for progress display).
	 * @param int           $time_budget_seconds   Time budget for this chunk (seconds).
	 * @param int           $max_files             Max files to add in this chunk.
	 * @param callable|null $cancel_callback       Optional cancellation callback (called periodically).
	 * @param mixed         $cancel_arg            Argument passed to cancellation callback.
	 * @param callable|null $progress_callback     Optional progress callback (used for final 'closing' checkpoint).
	 * @param array         $archive_encryption    Encryption context.
	 * @param bool          $zip_diagnostic_mode   When true, flush after every file and optionally read-through validate sources.
	 * @return array|WP_Error Array with next_offset/done/zip_size and counters, or WP_Error on failure.
	 */
	public function append_from_queue( $archive_path, $queue_path, $offset, $total, $no_compress_extensions, $expected_size, $time_budget_seconds, $max_files, $cancel_callback = null, $cancel_arg = null, $progress_callback = null, $archive_encryption = array(), $zip_diagnostic_mode = false ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		if ( empty( $queue_path ) || ! file_exists( $queue_path ) ) {
			return new WP_Error( 'queue_not_found', __( 'Archive queue file not found.', 'admin-site-enhancements' ) );
		}

		$offset              = max( 0, (int) $offset );
		$total               = max( 0, (int) $total );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );
		$max_files           = max( 1, (int) $max_files );
		$zip_diagnostic_mode = (bool) $zip_diagnostic_mode;
		$high_compatibility_enabled = ( function_exists( 'asenha_site_backup_is_high_compatibility_mode_enabled' ) && asenha_site_backup_is_high_compatibility_mode_enabled() );
		$encryption_context  = $this->normalize_archive_encryption_context( $archive_encryption );

		if ( ! empty( $archive_encryption['enabled'] ) && ! $encryption_context['enabled'] ) {
			return new WP_Error( 'zip_encryption_missing_passphrase', __( 'Archive encryption passphrase is required.', 'admin-site-enhancements' ) );
		}

		if ( $encryption_context['enabled'] && ! $this->is_zip_aes_encryption_supported() ) {
			return new WP_Error( 'zip_encryption_not_supported', __( 'Archive encryption requires ZipArchive AES-256 support on this server.', 'admin-site-enhancements' ) );
		}

		// Preflight free space when starting a new archive (offset 0). Skip on resume so we do not false-fail after partial growth.
		if ( 0 === $offset ) {
			$preflight = $this->check_archive_volume_free_space( $archive_path, (int) $expected_size );
			if ( is_wp_error( $preflight ) ) {
				return $preflight;
			}
		}

		$start_time          = microtime( true );
		$close_reserve       = 2.0; // Leave time for ZipArchive::close().
		$processed_in_chunk  = 0;
		$next_offset         = $offset;
		$eof_reached         = false;
		$missing_files       = 0;
		$failed_additions    = 0;
		$added_files         = 0;
		$skipped_lines       = 0; // Silent-skip counter: queue lines that advance the offset but produce no add/missing/failed.
		$added_bytes_store         = 0;
		$added_bytes_compressible  = 0;
		$missing_bytes_store       = 0;
		$missing_bytes_compressible = 0;
		$failed_bytes_store        = 0;
		$failed_bytes_compressible = 0;
		$files_since_flush         = 0; // Track files added since last intermediate flush.
		$flush_window_entries      = array(); // Successful addFile() calls since the last successful flush (for close() diagnostics).
		$volatile_sample           = array(); // Sample of {kind, relative} for missing/failed/skipped, capped at 20.
		$database_sql_added        = false;
		/**
		 * How many queue lines to process before closing the ZIP for progress. Lower = easier diagnosis of bad files, slower.
		 *
		 * @since 8.7.0
		 *
		 * @param int    $default            Default: INTERMEDIATE_FLUSH_INTERVAL, or 1 when ZIP diagnostic mode is on.
		 * @param string $archive_path     Destination .zip path.
		 * @param string $backup_id        Same as cancel callback argument (backup UUID) when provided.
		 * @param bool   $zip_diagnostic     Whether one-file-per-flush diagnostic mode is active.
		 */
		$default_flush = $zip_diagnostic_mode ? 1 : self::INTERMEDIATE_FLUSH_INTERVAL;
		if ( ! $zip_diagnostic_mode && function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
			$default_flush = (int) asenha_site_backup_get_high_compatibility_value( 'archive_intermediate_flush_interval', $default_flush );
		}
		$cancel_id     = ( is_string( $cancel_arg ) && '' !== $cancel_arg ) ? (string) $cancel_arg : '';
		$flush_interval = (int) apply_filters( 'asenha_site_backup_archive_intermediate_flush_interval', $default_flush, $archive_path, $cancel_id, $zip_diagnostic_mode );
		$flush_interval = max( 1, $flush_interval );

		$zip = new ZipArchive();
		$zip_open = false;
		$flags = ( 0 === $offset ) ? ( ZipArchive::CREATE | ZipArchive::OVERWRITE ) : ZipArchive::CREATE;
		$result = $zip->open( $archive_path, $flags );
		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive for writing (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}
		$zip_open = true;

		if ( $encryption_context['enabled'] ) {
			$zip->setPassword( $encryption_context['passphrase'] );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $queue_path, 'r' );
		if ( false === $handle ) {
			$zip->close();
			return new WP_Error( 'queue_open_failed', __( 'Failed to open archive queue file.', 'admin-site-enhancements' ) );
		}

		// Skip already processed lines.
		for ( $i = 0; $i < $offset; $i++ ) {
			$skipped = fgets( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			if ( false === $skipped ) {
				$eof_reached = true;
				break;
			}
		}

		while ( ! $eof_reached && $processed_in_chunk < $max_files ) {
			// Check cancellation periodically.
			if (
				is_callable( $cancel_callback )
				&& ( 0 === $processed_in_chunk % self::CANCELLATION_CHECK_INTERVAL )
				&& call_user_func( $cancel_callback, $cancel_arg )
			) {
				// Signal cancellation to caller.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				$zip->close();
				return new WP_Error( 'backup_cancelled', 'BACKUP_CANCELLED' );
			}

			$line = fgets( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
			if ( false === $line ) {
				$eof_reached = true;
				break;
			}

			$next_offset++;
			$line = trim( $line );
			if ( '' === $line ) {
				$skipped_lines++;
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'skipped', 'relative' => '(empty queue line)', 'queue_line' => $next_offset );
				}
				continue;
			}

			$entry = json_decode( $line, true );
			if ( ! is_array( $entry ) || count( $entry ) < 2 ) {
				$skipped_lines++;
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'skipped', 'relative' => '(malformed queue line)', 'queue_line' => $next_offset );
				}
				continue;
			}

			$relative_path = (string) $entry[0];
			$absolute_path = (string) $entry[1];
			$entry_size    = isset( $entry[2] ) ? (int) $entry[2] : 0;

			if ( '' === $relative_path || '' === $absolute_path ) {
				$skipped_lines++;
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'skipped', 'relative' => '(empty path in queue line)', 'queue_line' => $next_offset );
				}
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$file_exists = file_exists( $absolute_path );
			// If queue did not store size metadata, compute it now (best-effort).
			if ( $file_exists && $entry_size <= 0 ) {
				$entry_size = (int) filesize( $absolute_path );
			}

			$compression_method     = $this->get_archive_entry_compression_method( $absolute_path, $relative_path, $entry_size, $no_compress_extensions );
			$entry_is_compressible = ( ZipArchive::CM_DEFLATE === $compression_method );

			if ( ! $file_exists ) {
				// Keep progress moving even if a file disappeared after the queue was built.
				$missing_files++;
				if ( $entry_size > 0 ) {
					if ( $entry_is_compressible ) {
						$missing_bytes_compressible += $entry_size;
					} else {
						$missing_bytes_store += $entry_size;
					}
				}
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'missing', 'relative' => $relative_path, 'queue_line' => $next_offset );
				}
				$processed_in_chunk++;
				continue;
			}

			$validation_options = $zip_diagnostic_mode ? array( 'read_through' => true ) : array();
			$validation         = $this->validate_archive_source_file( $absolute_path, $entry_size, $validation_options );
			$source_ok          = ! empty( $validation['ok'] );
			if ( $source_ok && isset( $validation['size'] ) && (int) $validation['size'] >= 0 ) {
				$entry_size = (int) $validation['size'];
			}

			// Re-evaluate after validation updates size (e.g. corrected filesize).
			$compression_method     = $this->get_archive_entry_compression_method( $absolute_path, $relative_path, $entry_size, $no_compress_extensions );
			$entry_is_compressible = ( ZipArchive::CM_DEFLATE === $compression_method );

			$add_entry         = $this->resolve_archive_add_entry( $absolute_path, $relative_path, $entry_size, $compression_method, $zip_diagnostic_mode );
			$added             = false;
			$used_add_strategy = 'add_file';
			$used_add_strategy_reason = isset( $add_entry['reason'] ) ? (string) $add_entry['reason'] : '';
			$snapshot_max_bytes = isset( $add_entry['max_read_bytes'] ) ? (int) $add_entry['max_read_bytes'] : 0;
			if ( $source_ok ) {
				$add_result         = $this->add_zip_entry_with_high_compat_strategy( $zip, $absolute_path, $relative_path, $add_entry );
				$added              = ! empty( $add_result['ok'] );
				$used_add_strategy  = isset( $add_result['add_strategy'] ) ? (string) $add_result['add_strategy'] : 'add_file';
				if ( ! empty( $add_result['reason'] ) ) {
					$used_add_strategy_reason = (string) $add_result['reason'];
				}
			} else {
				$failed_additions++;
				$fb = $entry_size > 0 ? $entry_size : ( isset( $validation['size'] ) ? (int) $validation['size'] : 0 );
				if ( $fb > 0 ) {
					if ( $entry_is_compressible ) {
						$failed_bytes_compressible += $fb;
					} else {
						$failed_bytes_store += $fb;
					}
				}
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = $this->build_archive_validation_failure_sample_entry( $relative_path, $next_offset, $validation );
				}
			}

			if ( $source_ok && ! $added ) {
				$failed_additions++;
				if ( $entry_size > 0 ) {
					if ( $entry_is_compressible ) {
						$failed_bytes_compressible += $entry_size;
					} else {
						$failed_bytes_store += $entry_size;
					}
				}
				if ( count( $volatile_sample ) < 20 ) {
					$volatile_sample[] = array( 'kind' => 'failed', 'relative' => $relative_path, 'queue_line' => $next_offset, 'reason' => 'addfile_failed' );
				}
			} elseif ( $source_ok && $added ) {
				$added_files++;
				if ( 'database.sql' === $relative_path ) {
					$database_sql_added = true;
				}
				if ( $entry_size > 0 ) {
					if ( $entry_is_compressible ) {
						$added_bytes_compressible += $entry_size;
					} else {
						$added_bytes_store += $entry_size;
					}
				}
				$flush_window_entries[] = array(
					'queue_line'   => $next_offset,
					'relative'     => $relative_path,
					'absolute'     => $absolute_path,
					'size'         => $entry_size,
					'compression_method' => $this->get_archive_compression_method_label( $compression_method ),
					'add_strategy' => $used_add_strategy,
					'add_strategy_reason' => $used_add_strategy_reason,
					'snapshot_max_bytes'  => $snapshot_max_bytes,
					'high_compatibility_enabled' => $high_compatibility_enabled,
					'zip_diagnostic_mode'        => $zip_diagnostic_mode,
				);
				if ( count( $flush_window_entries ) > $flush_interval * 2 ) {
					$flush_window_entries = array_values( array_slice( $flush_window_entries, -$flush_interval ) );
				}
			}

			if ( $source_ok && $added && method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( $relative_path, $compression_method );
			}

			if ( $source_ok && $added && $encryption_context['enabled'] && $this->should_encrypt_archive_entry( $relative_path ) ) {
				$encrypted = $zip->setEncryptionName( $relative_path, ZipArchive::EM_AES_256 );
				if ( false === $encrypted ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					$zip->close();
					return new WP_Error( 'zip_encrypt_failed', __( 'Failed to encrypt one or more archive entries.', 'admin-site-enhancements' ) );
				}
			}

			$processed_in_chunk++;
			$files_since_flush++;

			// Intermediate flush: close and reopen the archive periodically to get actual ZIP size.
			// This provides real-time progress updates and prevents the UI from appearing stuck.
			if ( $files_since_flush >= $flush_interval ) {
				clearstatcache( true, $archive_path );
				$archive_size_before_close = file_exists( $archive_path ) ? (int) filesize( $archive_path ) : 0;
				$close_out = $this->try_close_zip_archive( $zip, $archive_path, 'intermediate' );
				$zip_open  = false;
				if ( ! $close_out['ok'] ) {
					$q_start = $next_offset - $files_since_flush + 1;
					$q_end   = $next_offset;
					$last_e  = end( $flush_window_entries );
					$rebuild = $this->maybe_rebuild_archive_after_intermediate_close_failure(
						$archive_path,
						$queue_path,
						$next_offset,
						$no_compress_extensions,
						$archive_encryption,
						$zip_diagnostic_mode,
						$high_compatibility_enabled
					);
					if ( ! is_wp_error( $rebuild ) && ! empty( $rebuild['ok'] ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $handle );
						return array(
							'next_offset' => $next_offset,
							'done'        => ( $total > 0 ? $next_offset >= $total : false ),
							'zip_size'    => isset( $rebuild['zip_size'] ) ? (int) $rebuild['zip_size'] : 0,
							'added_files'      => $added_files,
							'missing_files'    => $missing_files,
							'failed_additions' => $failed_additions,
							'skipped_lines'    => $skipped_lines,
							'added_bytes_store'        => $added_bytes_store,
							'added_bytes_compressible' => $added_bytes_compressible,
							'missing_bytes_store'        => $missing_bytes_store,
							'missing_bytes_compressible' => $missing_bytes_compressible,
							'failed_bytes_store'        => $failed_bytes_store,
							'failed_bytes_compressible' => $failed_bytes_compressible,
							'volatile_sample'           => $volatile_sample,
							'database_sql_added'        => $database_sql_added,
						);
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					return $this->build_zip_close_failed_error(
						$zip,
						'zip_close_failed',
						__( 'Failed to flush the backup archive to disk (ZipArchive::close() failed during incremental write). Try again or contact your host if this persists.', 'admin-site-enhancements' ),
						$archive_path,
						$close_out['pre_close_status'],
						array(
							'close_context'         => 'intermediate',
							'high_compatibility_enabled' => $high_compatibility_enabled,
							'zip_diagnostic_mode'  => $zip_diagnostic_mode,
							'archive_size_before_close' => $archive_size_before_close,
							'queue_range_start'     => $q_start,
							'queue_range_end'       => $q_end,
							'flush_entry_count'     => count( $flush_window_entries ),
							'last_relative_path'    => is_array( $last_e ) && isset( $last_e['relative'] ) ? (string) $last_e['relative'] : '',
							'last_absolute_path'    => is_array( $last_e ) && isset( $last_e['absolute'] ) ? (string) $last_e['absolute'] : '',
							'last_add_strategy'     => is_array( $last_e ) && isset( $last_e['add_strategy'] ) ? (string) $last_e['add_strategy'] : '',
							'last_add_strategy_reason' => is_array( $last_e ) && isset( $last_e['add_strategy_reason'] ) ? (string) $last_e['add_strategy_reason'] : '',
							'last_compression_method' => is_array( $last_e ) && isset( $last_e['compression_method'] ) ? (string) $last_e['compression_method'] : '',
							'last_snapshot_max_bytes' => is_array( $last_e ) && isset( $last_e['snapshot_max_bytes'] ) ? (int) $last_e['snapshot_max_bytes'] : 0,
							'recovery_attempted'    => true,
							'recovery_error'        => is_wp_error( $rebuild ) ? $rebuild->get_error_message() : '',
							'flush_entries'         => $flush_window_entries,
						)
					);
				}

				// Get actual current archive size.
				clearstatcache( true, $archive_path );
				$current_zip_size = file_exists( $archive_path ) ? (int) filesize( $archive_path ) : 0;

				// Call progress callback with actual size.
				if ( is_callable( $progress_callback ) ) {
					call_user_func( $progress_callback, 'finalizing', $next_offset, $total, $current_zip_size, $expected_size );
				}

				if ( $processed_in_chunk >= $max_files || ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - $close_reserve ) ) {
					$files_since_flush    = 0;
					$flush_window_entries = array();
					break;
				}

				// Reopen archive in append mode (CREATE without OVERWRITE appends to existing).
				$zip = new ZipArchive();
				$reopen_result = $zip->open( $archive_path, ZipArchive::CREATE );
				if ( true !== $reopen_result ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $handle );
					return new WP_Error( 'zip_reopen_failed', __( 'Failed to reopen archive for appending.', 'admin-site-enhancements' ) );
				}
				$zip_open = true;

				if ( $encryption_context['enabled'] ) {
					$zip->setPassword( $encryption_context['passphrase'] );
				}

				$files_since_flush    = 0;
				$flush_window_entries = array();
			}

			// Stop when we hit the budget (reserve time for close()).
			if ( ( microtime( true ) - $start_time ) >= ( $time_budget_seconds - $close_reserve ) ) {
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$done = false;
		if ( $total > 0 ) {
			$done = ( $next_offset >= $total );
		} elseif ( $eof_reached ) {
			$done = true;
		}

		// For the final chunk, emit a 'closing' checkpoint before ZipArchive::close().
		if ( $done && is_callable( $progress_callback ) ) {
			call_user_func( $progress_callback, 'closing', $next_offset, $total, -1, $expected_size );
		}

		if ( $zip_open ) {
			clearstatcache( true, $archive_path );
			$archive_size_before_close = file_exists( $archive_path ) ? (int) filesize( $archive_path ) : 0;
			$close_out = $this->try_close_zip_archive( $zip, $archive_path, 'final' );
			if ( ! $close_out['ok'] ) {
				$first_e = reset( $flush_window_entries );
				$last_e  = end( $flush_window_entries );
				$fs      = ( is_array( $first_e ) && isset( $first_e['queue_line'] ) ) ? (int) $first_e['queue_line'] : 0;
				$fe      = ( is_array( $last_e ) && isset( $last_e['queue_line'] ) ) ? (int) $last_e['queue_line'] : 0;
				return $this->build_zip_close_failed_error(
					$zip,
					'zip_close_failed',
					__( 'Failed to finalize the backup archive (ZipArchive::close() failed). The archive may be incomplete; try running the backup again.', 'admin-site-enhancements' ),
					$archive_path,
					$close_out['pre_close_status'],
					array(
						'close_context'       => 'final',
						'high_compatibility_enabled' => $high_compatibility_enabled,
						'zip_diagnostic_mode' => $zip_diagnostic_mode,
						'archive_size_before_close' => $archive_size_before_close,
						'queue_range_start'  => ( $fs > 0 ? $fs : null ),
						'queue_range_end'     => ( $fe > 0 ? $fe : null ),
						'flush_entry_count'   => count( $flush_window_entries ),
						'last_relative_path'  => is_array( $last_e ) && isset( $last_e['relative'] ) ? (string) $last_e['relative'] : '',
						'last_absolute_path'  => is_array( $last_e ) && isset( $last_e['absolute'] ) ? (string) $last_e['absolute'] : '',
						'last_add_strategy'   => is_array( $last_e ) && isset( $last_e['add_strategy'] ) ? (string) $last_e['add_strategy'] : '',
						'last_add_strategy_reason' => is_array( $last_e ) && isset( $last_e['add_strategy_reason'] ) ? (string) $last_e['add_strategy_reason'] : '',
						'last_compression_method' => is_array( $last_e ) && isset( $last_e['compression_method'] ) ? (string) $last_e['compression_method'] : '',
						'last_snapshot_max_bytes' => is_array( $last_e ) && isset( $last_e['snapshot_max_bytes'] ) ? (int) $last_e['snapshot_max_bytes'] : 0,
						'flush_entries'       => $flush_window_entries,
					)
				);
			}
		}

		clearstatcache( true, $archive_path );
		$zip_size = file_exists( $archive_path ) ? (int) filesize( $archive_path ) : 0;

		return array(
			'next_offset' => $next_offset,
			'done'        => $done,
			'zip_size'    => $zip_size,
			'added_files'      => $added_files,
			'missing_files'    => $missing_files,
			'failed_additions' => $failed_additions,
			'skipped_lines'    => $skipped_lines,
			'added_bytes_store'        => $added_bytes_store,
			'added_bytes_compressible' => $added_bytes_compressible,
			'missing_bytes_store'        => $missing_bytes_store,
			'missing_bytes_compressible' => $missing_bytes_compressible,
			'failed_bytes_store'        => $failed_bytes_store,
			'failed_bytes_compressible' => $failed_bytes_compressible,
			'volatile_sample'           => $volatile_sample,
			'database_sql_added'        => $database_sql_added,
		);
	}

	/**
	 * Create ZIP archive using ZipArchive with periodic close/reopen for size tracking.
	 *
	 * Adds files in batches, closing the archive after each batch to flush data
	 * to disk and check the actual file size. Then reopens in append mode to
	 * continue adding files. This provides real incremental progress updates.
	 *
	 * @param string        $archive_path      Path to the archive file to create.
	 * @param array         $files             Array of files to add (relative_path => absolute_path).
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 *                                         Receives: (string $phase, int $current, int $total, int $zip_size, int $expected_size).
	 *                                         Phase is 'finalizing' for progress updates, or 'cancellation_check' for
	 *                                         frequent cancellation checks (zip_size will be -1 in this case).
	 *                                         May throw Exception to cancel.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 * @throws Exception If cancelled via progress callback.
	 */
	public function create_archive( $archive_path, $files, $progress_callback = null, $archive_encryption = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		$encryption_context = $this->normalize_archive_encryption_context( $archive_encryption );
		if ( ! empty( $archive_encryption['enabled'] ) && ! $encryption_context['enabled'] ) {
			return new WP_Error( 'zip_encryption_missing_passphrase', __( 'Archive encryption passphrase is required.', 'admin-site-enhancements' ) );
		}
		if ( $encryption_context['enabled'] && ! $this->is_zip_aes_encryption_supported() ) {
			return new WP_Error( 'zip_encryption_not_supported', __( 'Archive encryption requires ZipArchive AES-256 support on this server.', 'admin-site-enhancements' ) );
		}

		// Get list of extensions to not compress
		$no_compress_extensions = $this->helper->get_no_compress_extensions();

		// Calculate estimated total archive size
		$expected_size = $this->calculate_expected_size( $files, $no_compress_extensions );

		$preflight = $this->check_archive_volume_free_space( $archive_path, (int) $expected_size );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}

		// Delete existing archive if present
		if ( file_exists( $archive_path ) ) {
			wp_delete_file( $archive_path );
		}

		$total_files   = count( $files );
		$current_file  = 0;
		$batch_count   = 0;
		$is_first_open         = true;
		$last_added_relative   = '';
		$last_add_strategy_tag = '';

		try {
			// Initial progress callback - starting at 0
			if ( is_callable( $progress_callback ) ) {
				call_user_func( $progress_callback, 'finalizing', 0, $total_files, 0, $expected_size );
			}

			// Open archive for creation
			$zip = new ZipArchive();
			$result = $zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

			if ( true !== $result ) {
				return new WP_Error( 'zip_open_failed', __( 'Failed to create archive.', 'admin-site-enhancements' ) );
			}

			if ( $encryption_context['enabled'] ) {
				$zip->setPassword( $encryption_context['passphrase'] );
			}

			// Process files
			foreach ( $files as $relative_path => $absolute_path ) {
				$current_file++;

				// Check for cancellation more frequently than batch updates
				// Check on first file and then every CANCELLATION_CHECK_INTERVAL files
				// Call with zip_size = -1 to indicate cancellation check only (no state update)
				if ( is_callable( $progress_callback ) && ( 1 === $current_file || 0 === $current_file % self::CANCELLATION_CHECK_INTERVAL ) ) {
					call_user_func( $progress_callback, 'cancellation_check', $current_file, $total_files, -1, $expected_size );
				}

				if ( ! file_exists( $absolute_path ) ) {
					continue;
				}

				$queue_size = (int) filesize( $absolute_path );
				$validation = $this->validate_archive_source_file( $absolute_path, $queue_size );
				if ( ! $validation['ok'] ) {
					continue;
				}

				// Determine compression method (high-compat: large JS/CSS may be stored without DEFLATE).
				$compression_method = $this->get_archive_entry_compression_method( $absolute_path, (string) $relative_path, $queue_size, $no_compress_extensions );

				$add_entry = $this->resolve_archive_add_entry( $absolute_path, (string) $relative_path, $queue_size, $compression_method, false );
				$add_res   = $this->add_zip_entry_with_high_compat_strategy( $zip, $absolute_path, (string) $relative_path, $add_entry );
				if ( empty( $add_res['ok'] ) ) {
					continue;
				}
				$used_strategy       = isset( $add_res['add_strategy'] ) ? (string) $add_res['add_strategy'] : 'add_file';
				$last_added_relative = (string) $relative_path;
				$last_add_strategy_tag = $used_strategy;

				// Set compression method (available in PHP 7.0+)
				if ( method_exists( $zip, 'setCompressionName' ) ) {
					$zip->setCompressionName( $relative_path, $compression_method );
				}

				if ( $encryption_context['enabled'] && $this->should_encrypt_archive_entry( $relative_path ) ) {
					$encrypted = $zip->setEncryptionName( $relative_path, ZipArchive::EM_AES_256 );
					if ( false === $encrypted ) {
						$zip->close();
						return new WP_Error( 'zip_encrypt_failed', __( 'Failed to encrypt one or more archive entries.', 'admin-site-enhancements' ) );
					}
				}

				$batch_count++;

				// After each batch, close and reopen to flush to disk and check size
				if ( $batch_count >= self::FILES_PER_BATCH && $current_file < $total_files ) {
					$close_out = $this->try_close_zip_archive( $zip, $archive_path, 'batch' );
					if ( ! $close_out['ok'] ) {
						return $this->build_zip_close_failed_error(
							$zip,
							'zip_close_failed',
							__( 'Failed to flush the backup archive to disk while building the file list (ZipArchive::close() failed). Try again or contact your host if this persists.', 'admin-site-enhancements' ),
							$archive_path,
							$close_out['pre_close_status'],
							array(
								'close_context'        => 'batch',
								'create_batch_start'   => max( 1, (int) $current_file - self::FILES_PER_BATCH + 1 ),
								'create_batch_end'     => (int) $current_file,
								'last_relative_path'   => (string) $last_added_relative,
								'last_add_strategy'    => (string) $last_add_strategy_tag,
							)
						);
					}

					// Get actual current archive size
					clearstatcache( true, $archive_path );
					$current_size = file_exists( $archive_path ) ? filesize( $archive_path ) : 0;

					// Call progress callback with actual size
					if ( is_callable( $progress_callback ) ) {
						call_user_func( $progress_callback, 'finalizing', $current_file, $total_files, $current_size, $expected_size );
					}

					// Reopen archive in append mode (CREATE without OVERWRITE appends to existing)
					$zip = new ZipArchive();
					$result = $zip->open( $archive_path, ZipArchive::CREATE );

					if ( true !== $result ) {
						return new WP_Error( 'zip_reopen_failed', __( 'Failed to reopen archive for appending.', 'admin-site-enhancements' ) );
					}

					if ( $encryption_context['enabled'] ) {
						$zip->setPassword( $encryption_context['passphrase'] );
					}

					// Reset batch counter
					$batch_count = 0;
				}
			}

			// Signal that we're about to close (finalize) the archive
			// This creates a checkpoint in case the process is terminated during close
			// The close() operation writes the ZIP's central directory and can be slow for large archives
			if ( is_callable( $progress_callback ) ) {
				call_user_func( $progress_callback, 'closing', $total_files, $total_files, -1, $expected_size );
			}

			// Final close - this writes the central directory and can take time for large archives
			$close_out = $this->try_close_zip_archive( $zip, $archive_path, 'create_final' );
			if ( ! $close_out['ok'] ) {
				return $this->build_zip_close_failed_error(
					$zip,
					'zip_close_failed',
					__( 'Failed to finalize the backup archive (ZipArchive::close() failed). The archive may be incomplete; try running the backup again.', 'admin-site-enhancements' ),
					$archive_path,
					$close_out['pre_close_status'],
					array(
						'close_context'        => 'create_final',
						'last_relative_path'  => (string) $last_added_relative,
						'last_add_strategy'   => (string) $last_add_strategy_tag,
					)
				);
			}

			// Get final size
			clearstatcache( true, $archive_path );
			$final_size = file_exists( $archive_path ) ? filesize( $archive_path ) : 0;

			// Final callback with actual completed size
			if ( is_callable( $progress_callback ) ) {
				call_user_func( $progress_callback, 'finalizing', $total_files, $total_files, $final_size, $expected_size );
			}

			return true;

		} catch ( Exception $e ) {
			// Close ZIP handle if open
			if ( isset( $zip ) && $zip instanceof ZipArchive ) {
				$zip->close();
			}

			// Delete the partial ZIP file on error
			if ( file_exists( $archive_path ) ) {
				wp_delete_file( $archive_path );
			}

			// Re-throw the exception to be handled by caller
			throw $e;
		}
	}

	/**
	 * Calculate expected archive size based on files to be added.
	 *
	 * Estimates compression for compressible files and no compression for
	 * already-compressed file types.
	 *
	 * @param array $files                  Array of files (relative_path => absolute_path).
	 * @param array $no_compress_extensions Array of extensions that won't be compressed.
	 * @return int Estimated archive size in bytes.
	 */
	private function calculate_expected_size( $files, $no_compress_extensions ) {
		$total_size = 0;

		foreach ( $files as $relative_path => $absolute_path ) {
			if ( ! file_exists( $absolute_path ) ) {
				continue;
			}

			$file_size = (int) filesize( $absolute_path );
			$rel        = (string) $relative_path;

			$method = $this->get_archive_entry_compression_method( $absolute_path, $rel, $file_size, $no_compress_extensions );
			if ( ZipArchive::CM_STORE === $method ) {
				$total_size += $file_size;
			} else {
				$total_size += (int) ( $file_size * self::COMPRESSION_RATIO );
			}
		}

		// Add overhead for ZIP headers and central directory (~1KB per 100 files + base overhead)
		$file_count = count( $files );
		$overhead   = 1024 + ( $file_count * 100 );
		$total_size += $overhead;

		return max( $total_size, 1024 ); // Minimum 1KB
	}

	/**
	 * Number of files to extract before calling progress callback.
	 * Lower = more frequent progress updates but slightly slower overall.
	 * Higher = faster but less frequent updates.
	 *
	 * @var int
	 */
	const EXTRACT_PROGRESS_INTERVAL = 50;

	/**
	 * Determine whether a ZIP entry path is an eligible wp-content file to restore.
	 *
	 * @since 8.7.0
	 *
	 * @param string $zip_name ZIP entry name.
	 * @return bool True if eligible file, false otherwise.
	 */
	private function is_eligible_wp_content_file_entry( $zip_name ) {
		$zip_name = str_replace( '\\', '/', (string) $zip_name );

		// Only wp-content entries.
		if ( 0 !== strpos( $zip_name, 'wp-content/' ) ) {
			return false;
		}

		// Skip directories.
		if ( '/' === substr( $zip_name, -1 ) ) {
			return false;
		}

		// Basic traversal/absolute protection.
		if ( 0 === strpos( $zip_name, '/' ) || preg_match( '#(^|/)\.\.(/|$)#', $zip_name ) ) {
			return false;
		}

		$wp_content_rel = substr( $zip_name, strlen( 'wp-content/' ) );
		$wp_content_rel = ltrim( $wp_content_rel, '/' );
		if ( '' === $wp_content_rel ) {
			return false;
		}

		// Runtime-configured excluded path prefixes (within wp-content).
		if ( ! empty( $this->wp_content_excluded_path_prefixes ) ) {
			foreach ( $this->wp_content_excluded_path_prefixes as $excluded_prefix ) {
				if ( '' !== $excluded_prefix && 0 === strpos( $wp_content_rel, $excluded_prefix ) ) {
					return false;
				}
			}
		}

		// Runtime-configured exact relative paths (root drop-ins, etc.).
		if ( ! empty( $this->wp_content_excluded_exact_paths ) && in_array( $wp_content_rel, $this->wp_content_excluded_exact_paths, true ) ) {
			return false;
		}

		// Exclude basenames (runtime/mapping artifacts, etc).
		$basename = wp_basename( $wp_content_rel );
		if ( in_array( $basename, $this->wp_content_excluded_basenames, true ) ) {
			return false;
		}

		// Exclude directories by first segment.
		$first_segment = strtolower( strtok( $wp_content_rel, '/' ) );
		if ( $first_segment && in_array( $first_segment, $this->wp_content_excluded_directories, true ) ) {
			return false;
		}

		// Exclude any ASE backup directories (asenha-backups-*), even if nested.
		$backup_dir_prefix = $this->helper->get_backup_dir_prefix();
		$has_backup_dir_segment = (bool) preg_match(
			'#(^|/)' . preg_quote( $backup_dir_prefix, '#' ) . '[^/]*(/|$)#',
			$wp_content_rel
		);
		if ( $has_backup_dir_segment ) {
			return false;
		}

		// Exclude any ASE storage directories (asenha-storage-*), even if nested.
		if ( function_exists( 'asenha_site_backup_should_exclude_wp_content_storage' ) && asenha_site_backup_should_exclude_wp_content_storage( $wp_content_rel ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Count eligible wp-content files inside an archive.
	 *
	 * @since 8.7.0
	 *
	 * @param string $archive_path Path to the archive file.
	 * @return int|WP_Error Eligible file count, or WP_Error on failure.
	 */
	public function count_eligible_wp_content_files( $archive_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}
		if ( ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $archive_path );
		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		$count = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat || empty( $stat['name'] ) ) {
				continue;
			}
			if ( $this->is_eligible_wp_content_file_entry( $stat['name'] ) ) {
				$count++;
			}
		}

		$zip->close();
		return $count;
	}

	/**
	 * Extract specific entries from a ZIP archive to a destination directory.
	 *
	 * Intended to quickly extract small control files like manifest.json (and optionally
	 * database.sql) without bulk-extracting the entire archive.
	 *
	 * @since 8.7.0
	 *
	 * @param string   $archive_path Path to archive.
	 * @param string   $destination  Destination directory.
	 * @param string[] $entries      ZIP entry names to extract.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function extract_entries( $archive_path, $destination, $entries, $passphrase = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}
		if ( ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		if ( ! is_dir( $destination ) && ! wp_mkdir_p( $destination ) ) {
			return new WP_Error( 'create_dir_failed', __( 'Failed to create destination directory.', 'admin-site-enhancements' ) );
		}

		$entries = array_filter( array_map( 'strval', (array) $entries ) );
		if ( empty( $entries ) ) {
			return true;
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $archive_path );
		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		$passphrase = (string) $passphrase;
		if ( '' !== $passphrase ) {
			$zip->setPassword( $passphrase );
		}

		$extracted = $zip->extractTo( $destination, $entries );
		$has_encrypted_entries = $this->archive_has_encrypted_entries( $zip );
		$zip->close();

		if ( ! $extracted ) {
			if ( $has_encrypted_entries && '' === $passphrase ) {
				return new WP_Error( 'archive_passphrase_required', __( 'This archive is encrypted. Please provide the archive passphrase.', 'admin-site-enhancements' ) );
			}
			if ( $has_encrypted_entries && '' !== $passphrase ) {
				return new WP_Error( 'archive_passphrase_invalid', __( 'Failed to decrypt archive entries. Please verify the archive passphrase.', 'admin-site-enhancements' ) );
			}
			return new WP_Error( 'extract_failed', __( 'Failed to extract archive entries.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Extract one wp-content directory prefix into a staging root.
	 *
	 * Ignores the restore exclusion list. Migration uses that so a safe theme
	 * skipped during the main extract can be staged after sync-delete.
	 *
	 * @since 9.1.3
	 *
	 * @param string $archive_path    Path to the ZIP archive.
	 * @param string $staging_root    Directory that receives `wp-content/...` entries.
	 * @param string $relative_prefix wp-content relative prefix, e.g. `themes/twentytwentyfive/`.
	 * @param string $passphrase      Optional archive passphrase.
	 * @return array|WP_Error {
	 *     @type bool $found Whether the archive contained at least one file under the prefix.
	 *     @type int  $files Number of files extracted.
	 * }
	 */
	public function stage_wp_content_prefix( $archive_path, $staging_root, $relative_prefix, $passphrase = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}
		if ( ! file_exists( $archive_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		$relative_prefix = str_replace( '\\', '/', (string) $relative_prefix );
		$relative_prefix = ltrim( $relative_prefix, '/' );
		$relative_prefix = preg_replace( '#/+#', '/', $relative_prefix );
		if ( '' !== $relative_prefix && '/' !== substr( $relative_prefix, -1 ) ) {
			$relative_prefix .= '/';
		}
		if ( ! preg_match( '#^themes/[A-Za-z0-9_-]+/$#', $relative_prefix ) ) {
			return new WP_Error( 'invalid_theme_prefix', __( 'Invalid theme path for migration restore.', 'admin-site-enhancements' ) );
		}

		$staging_root = untrailingslashit( (string) $staging_root );
		if ( '' === $staging_root || preg_match( '#(^|/)\.\.(?:/|$)#', $staging_root ) ) {
			return new WP_Error( 'invalid_destination', __( 'Invalid theme staging directory.', 'admin-site-enhancements' ) );
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $archive_path );
		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				sprintf(
					/* translators: %d: ZipArchive error code */
					__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
					$result
				)
			);
		}

		$passphrase = (string) $passphrase;
		if ( '' !== $passphrase ) {
			$zip->setPassword( $passphrase );
		}

		$zip_prefix = 'wp-content/' . $relative_prefix;
		$names      = array();
		$num_files  = (int) $zip->numFiles;
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat || empty( $stat['name'] ) ) {
				continue;
			}

			$original_name = (string) $stat['name'];
			$name          = str_replace( '\\', '/', $original_name );
			if ( '/' === substr( $name, -1 ) ) {
				continue;
			}
			if ( 0 !== strpos( $name, $zip_prefix ) ) {
				continue;
			}
			if ( preg_match( '#(^|/)\.\.(?:/|$)#', $name ) ) {
				continue;
			}

			$names[] = $original_name;
		}

		if ( empty( $names ) ) {
			$zip->close();
			return array(
				'found' => false,
				'files' => 0,
			);
		}

		if ( ! is_dir( $staging_root ) && ! wp_mkdir_p( $staging_root ) ) {
			$zip->close();
			return new WP_Error( 'create_dir_failed', __( 'Failed to create the theme staging directory.', 'admin-site-enhancements' ) );
		}

		$extracted     = true;
		$has_encrypted = $this->archive_has_encrypted_entries( $zip );
		foreach ( array_chunk( $names, 100 ) as $batch ) {
			if ( ! $zip->extractTo( $staging_root, $batch ) ) {
				$extracted = false;
				break;
			}
		}
		$zip->close();

		if ( ! $extracted ) {
			if ( $has_encrypted && '' === $passphrase ) {
				return new WP_Error( 'archive_passphrase_required', __( 'This archive is encrypted. Please provide the archive passphrase.', 'admin-site-enhancements' ) );
			}
			if ( $has_encrypted && '' !== $passphrase ) {
				return new WP_Error( 'archive_passphrase_invalid', __( 'Failed to decrypt archive entries. Please verify the archive passphrase.', 'admin-site-enhancements' ) );
			}
			return new WP_Error( 'extract_failed', __( 'Failed to extract the migration safe theme.', 'admin-site-enhancements' ) );
		}

		return array(
			'found' => true,
			'files' => count( $names ),
		);
	}

	/**
	 * Absolute path of the incoming-extract staging directory for a backup dir.
	 *
	 * @since 8.9.1
	 *
	 * @param string $backup_dir Backup directory path.
	 * @return string Staging directory path, or empty string when $backup_dir is empty.
	 */
	public function get_incoming_extract_directory( $backup_dir ) {
		$backup_dir = untrailingslashit( (string) $backup_dir );
		if ( '' === $backup_dir ) {
			return '';
		}

		return $backup_dir . '/' . self::INCOMING_EXTRACT_DIRNAME;
	}

	/**
	 * Delete the incoming-extract staging directory under a backup dir.
	 *
	 * Safe no-op when the directory is missing. Only deletes when the resolved
	 * path stays inside $backup_dir.
	 *
	 * @since 8.9.1
	 *
	 * @param string $backup_dir Backup directory path.
	 * @return bool True when deleted or nothing to do.
	 */
	public function cleanup_incoming_extract_directory( $backup_dir ) {
		$backup_dir = untrailingslashit( (string) $backup_dir );
		$incoming   = $this->get_incoming_extract_directory( $backup_dir );
		if ( '' === $backup_dir || '' === $incoming || ! is_dir( $incoming ) ) {
			return true;
		}

		$backup_real   = realpath( $backup_dir );
		$incoming_real = realpath( $incoming );
		if ( false === $backup_real || false === $incoming_real ) {
			return true;
		}

		$backup_prefix = $backup_real . DIRECTORY_SEPARATOR;
		if ( 0 !== strpos( $incoming_real, $backup_prefix ) ) {
			return false;
		}

		$file_handler = new ASENHA_Site_Backup_File_Handler();
		return (bool) $file_handler->delete_directory( $incoming );
	}

	/**
	 * Plugin directory slug for a wp-content-relative path, or empty for non-dir plugins.
	 *
	 * `plugins/elementor/elementor.php` → `elementor`.
	 * `plugins/hello.php` (single-file plugin) → empty (direct extract).
	 *
	 * @since 8.9.1
	 *
	 * @param string $wp_content_rel Path relative to wp-content (no leading slash).
	 * @return string Plugin directory slug, or empty string.
	 */
	public function get_wp_content_plugin_dir_slug( $wp_content_rel ) {
		$rel = str_replace( '\\', '/', (string) $wp_content_rel );
		$rel = ltrim( $rel, '/' );
		if ( 0 !== strpos( $rel, 'plugins/' ) ) {
			return '';
		}

		$rest  = substr( $rel, strlen( 'plugins/' ) );
		$slash = strpos( $rest, '/' );
		if ( false === $slash ) {
			return '';
		}

		$slug = substr( $rest, 0, $slash );
		return $this->sanitize_plugin_dir_slug( $slug );
	}

	/**
	 * Allowlist a plugin directory slug from zip or persisted restore state.
	 *
	 * @since 8.9.1
	 *
	 * @param string $slug Raw slug.
	 * @return string Sanitized slug, or empty string when invalid.
	 */
	private function sanitize_plugin_dir_slug( $slug ) {
		$slug = (string) $slug;
		if ( '' === $slug || '.' === $slug || '..' === $slug ) {
			return '';
		}

		if ( ! preg_match( '/^[A-Za-z0-9._-]+$/', $slug ) ) {
			return '';
		}

		return $slug;
	}

	/**
	 * Attach the in-progress plugin staging slug to a WP_Error for resume persistence.
	 *
	 * @since 8.9.1
	 *
	 * @param WP_Error $error Error object.
	 * @param string   $slug  Current plugin staging slug.
	 * @return WP_Error
	 */
	private function with_plugin_staging_slug_error( $error, $slug ) {
		if ( ! is_wp_error( $error ) ) {
			return $error;
		}

		$data = $error->get_error_data();
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$data['plugin_staging_slug'] = (string) $slug;
		$error->add_data( $data );

		return $error;
	}

	/**
	 * Flush the in-progress extract batch and reset batch buffers.
	 *
	 * @since 8.9.1
	 *
	 * @param ZipArchive    $zip              Open ZipArchive instance.
	 * @param string        $destination      Destination parent directory.
	 * @param array         $batch_names      ZIP entry names (by ref, reset on success).
	 * @param array         $batch_rel_paths  wp-content relative paths (by ref, reset on success).
	 * @param array         $batch_indexes    ZipArchive indexes (by ref, reset on success).
	 * @param resource|null $list_handle      JSONL handle, or null.
	 * @param int           $files_extracted  Running extracted-file count (by ref).
	 * @param string        $last_file        Last restored relative path (by ref).
	 * @return true|WP_Error
	 */
	private function flush_and_reset_extract_batch( $zip, $destination, array &$batch_names, array &$batch_rel_paths, array &$batch_indexes, $list_handle, &$files_extracted, &$last_file ) {
		if ( empty( $batch_names ) ) {
			return true;
		}

		if ( '' === (string) $destination ) {
			return new WP_Error( 'invalid_destination', __( 'Invalid destination directory.', 'admin-site-enhancements' ) );
		}

		$flush_result = $this->flush_extract_batch(
			$zip,
			$destination,
			$batch_names,
			$batch_rel_paths,
			$list_handle,
			$batch_indexes
		);
		if ( is_wp_error( $flush_result ) ) {
			return $flush_result;
		}

		$files_extracted += count( $batch_names );
		$last_file        = (string) end( $batch_rel_paths );
		$batch_names      = array();
		$batch_rel_paths  = array();
		$batch_indexes    = array();

		return true;
	}

	/**
	 * Uncompressed size of a ZIP entry, or null when unavailable.
	 *
	 * @since 8.9.1
	 *
	 * @param ZipArchive $zip         Open ZipArchive instance.
	 * @param int        $entry_index ZipArchive index, or -1.
	 * @param string     $entry_name  ZIP entry name.
	 * @return int|null
	 */
	private function get_zip_entry_uncompressed_size( $zip, $entry_index, $entry_name ) {
		$entry_index = (int) $entry_index;
		if ( $entry_index >= 0 ) {
			$stat = $zip->statIndex( $entry_index );
			if ( is_array( $stat ) && isset( $stat['size'] ) ) {
				return (int) $stat['size'];
			}
		}

		$stat = $zip->statName( (string) $entry_name );
		if ( is_array( $stat ) && isset( $stat['size'] ) ) {
			return (int) $stat['size'];
		}

		return null;
	}

	/**
	 * Whether an extracted destination file exists and matches the ZIP uncompressed size.
	 *
	 * A pre-existing file at the destination is not treated as success unless its
	 * size matches the archive entry.
	 *
	 * @since 8.9.1
	 *
	 * @param string   $target_path   Absolute destination path.
	 * @param int|null $expected_size Uncompressed ZIP size, or null when unknown.
	 * @return bool
	 */
	private function extracted_file_matches_zip( $target_path, $expected_size ) {
		if ( ! is_file( $target_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_file
			return false;
		}

		if ( null === $expected_size ) {
			return true;
		}

		clearstatcache( true, $target_path );
		$actual = filesize( $target_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filesize
		if ( false === $actual ) {
			return false;
		}

		return (int) $actual === (int) $expected_size;
	}

	/**
	 * Whether a staged plugin directory contains at least one extracted file.
	 *
	 * @since 8.9.1
	 *
	 * @param string $staged_dir Absolute staged plugin directory.
	 * @return bool
	 */
	private function staged_plugin_has_extracted_files( $staged_dir ) {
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
	 * Replace the live plugins/{slug} directory with a fully staged copy.
	 *
	 * Live path remains the previous complete tree (or absent) until this swap.
	 * On failure the previous live directory is restored when possible.
	 *
	 * @since 8.9.1
	 *
	 * @param string $staging_root      Incoming-extract root.
	 * @param string $wp_content_parent Destination parent (dirname(WP_CONTENT_DIR)).
	 * @param string $slug              Plugin directory slug.
	 * @return true|WP_Error
	 */
	private function commit_staged_plugin_directory( $staging_root, $wp_content_parent, $slug ) {
		$slug = $this->sanitize_plugin_dir_slug( $slug );
		if ( '' === $slug ) {
			return new WP_Error(
				'plugin_staging_commit_failed',
				__( 'Invalid plugin directory slug for atomic extract.', 'admin-site-enhancements' )
			);
		}

		$staging_root      = untrailingslashit( (string) $staging_root );
		$wp_content_parent = untrailingslashit( (string) $wp_content_parent );
		$staged_dir        = $staging_root . '/wp-content/plugins/' . $slug;
		$live_plugins_dir  = $wp_content_parent . '/wp-content/plugins';
		$live_dir          = $live_plugins_dir . '/' . $slug;

		if ( ! is_dir( $staged_dir ) ) {
			// Already committed: staged tree was moved to the live path, then the request
			// crashed before clearing files_plugin_staging_slug.
			if ( is_dir( $live_dir ) ) {
				return true;
			}

			return new WP_Error(
				'plugin_staging_commit_failed',
				sprintf(
					/* translators: %s: plugin directory slug */
					__( 'Staged plugin directory is missing for %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( ! $this->staged_plugin_has_extracted_files( $staged_dir ) ) {
			return new WP_Error(
				'plugin_staging_commit_failed',
				sprintf(
					/* translators: %s: plugin directory slug */
					__( 'Staged plugin directory is empty for %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( ! is_dir( $live_plugins_dir ) && ! wp_mkdir_p( $live_plugins_dir ) ) {
			return new WP_Error(
				'plugin_staging_commit_failed',
				__( 'Failed to create the WordPress plugins directory.', 'admin-site-enhancements' )
			);
		}

		if ( file_exists( $live_dir ) && ! is_dir( $live_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return new WP_Error(
				'plugin_staging_commit_failed',
				sprintf(
					/* translators: %s: plugin directory slug */
					__( 'Live plugin path exists but is not a directory: %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'move' ) ) {
			return new WP_Error(
				'plugin_staging_commit_failed',
				__( 'WordPress filesystem API is unavailable.', 'admin-site-enhancements' )
			);
		}

		$outgoing_dir        = '';
		$live_moved_aside    = false;
		$outgoing_suffix     = wp_generate_password( 8, false, false );
		$outgoing_candidate  = $live_dir . '.asenha-outgoing-' . $outgoing_suffix;

		if ( is_dir( $live_dir ) ) {
			$moved_aside = (bool) $wp_filesystem->move( $live_dir, $outgoing_candidate, true );
			if ( ! $moved_aside ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$moved_aside = @rename( $live_dir, $outgoing_candidate ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			if ( ! $moved_aside ) {
				return new WP_Error(
					'plugin_staging_commit_failed',
					sprintf(
						/* translators: %s: plugin directory slug */
						__( 'Failed to move the live plugin directory aside: %s.', 'admin-site-enhancements' ),
						$slug
					)
				);
			}
			$outgoing_dir     = $outgoing_candidate;
			$live_moved_aside = true;
		}

		$moved_in = (bool) $wp_filesystem->move( $staged_dir, $live_dir, true );
		if ( ! $moved_in ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$moved_in = @rename( $staged_dir, $live_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! $moved_in ) {
			if ( $live_moved_aside && '' !== $outgoing_dir && is_dir( $outgoing_dir ) ) {
				$restored = (bool) $wp_filesystem->move( $outgoing_dir, $live_dir, true );
				if ( ! $restored ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
					@rename( $outgoing_dir, $live_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}

			return new WP_Error(
				'plugin_staging_commit_failed',
				sprintf(
					/* translators: %s: plugin directory slug */
					__( 'Failed to commit the staged plugin directory: %s.', 'admin-site-enhancements' ),
					$slug
				)
			);
		}

		if ( '' !== $outgoing_dir && is_dir( $outgoing_dir ) ) {
			if ( method_exists( $wp_filesystem, 'delete' ) ) {
				$wp_filesystem->delete( $outgoing_dir, true );
			} else {
				$file_handler = new ASENHA_Site_Backup_File_Handler();
				$file_handler->delete_directory( $outgoing_dir );
			}
		}

		return true;
	}

	/**
	 * Extract eligible wp-content files from a ZIP archive directly to the WordPress
	 * content directory parent in resumable chunks.
	 *
	 * This avoids the expensive two-pass "extract to temp then copy" flow and prevents
	 * O(n²) directory rescans by resuming via ZipArchive index offsets.
	 *
	 * @since 8.7.0
	 *
	 * @param string        $archive_path              Path to archive.
	 * @param string        $wp_content_parent         Destination parent directory (dirname(WP_CONTENT_DIR)).
	 * @param int           $start_index               ZipArchive index to start from.
	 * @param int           $max_files                 Maximum eligible files to extract this call.
	 * @param int           $time_budget_seconds       Soft time budget for this call.
	 * @param string        $restored_files_list_path  Optional JSONL file path to append restored relative paths (within wp-content).
	 * @param callable|null $progress_callback         Optional callback invoked during extraction.
	 *                                                 Signature: function( int $next_index, int $num_files, bool $is_flushed, string $plugin_staging_slug ).
	 *                                                 Heartbeats pass $is_flushed = false (refresh only).
	 *                                                 Successful batch flushes pass $is_flushed = true so
	 *                                                 callers can safely persist the ZIP resume index.
	 * @param string        $passphrase                Optional archive passphrase.
	 * @param array         $options                   Optional extract behavior:
	 *                                                 - plugin_staging_root (string) Staging root for plugin directories
	 *                                                   (typically `{backup_dir}/incoming-extract`). Empty disables staging.
	 *                                                 - plugin_staging_slug (string) In-progress plugin slug to resume.
	 * @return array|WP_Error Array with next_index/done/files_extracted/last_file/plugin_staging_slug, or WP_Error.
	 */
	public function extract_wp_content_chunked( $archive_path, $wp_content_parent, $start_index, $max_files, $time_budget_seconds, $restored_files_list_path = '', $progress_callback = null, $passphrase = '', $options = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}
		if ( ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		$start_index         = max( 0, (int) $start_index );
		$max_files           = max( 1, (int) $max_files );
		$time_budget_seconds = max( 1, (int) $time_budget_seconds );

		$wp_content_parent = untrailingslashit( (string) $wp_content_parent );
		if ( '' === $wp_content_parent || ! is_dir( $wp_content_parent ) ) {
			return new WP_Error( 'invalid_destination', __( 'Invalid destination directory.', 'admin-site-enhancements' ) );
		}

		// Preflight writeability check. We extract to $wp_content_parent so that ZIP paths
		// like "wp-content/uploads/..." resolve correctly.
		if ( function_exists( 'wp_is_writable' ) && ! wp_is_writable( $wp_content_parent ) ) {
			return new WP_Error( 'destination_not_writable', __( 'Destination directory is not writable.', 'admin-site-enhancements' ) );
		}

		$options               = is_array( $options ) ? $options : array();
		$plugin_staging_root   = isset( $options['plugin_staging_root'] ) ? untrailingslashit( wp_normalize_path( (string) $options['plugin_staging_root'] ) ) : '';
		$current_plugin_slug   = isset( $options['plugin_staging_slug'] ) ? $this->sanitize_plugin_dir_slug( (string) $options['plugin_staging_slug'] ) : '';
		$live_wp_content_parent = defined( 'WP_CONTENT_DIR' ) ? untrailingslashit( dirname( WP_CONTENT_DIR ) ) : '';
		$plugin_staging_enabled = (
			'' !== $plugin_staging_root
			&& '' !== $live_wp_content_parent
			&& $wp_content_parent === $live_wp_content_parent
		);

		if ( $plugin_staging_enabled ) {
			if ( false !== strpos( $plugin_staging_root, '..' ) ) {
				return new WP_Error( 'invalid_destination', __( 'Invalid plugin staging directory.', 'admin-site-enhancements' ) );
			}
			if ( ! is_dir( $plugin_staging_root ) && ! wp_mkdir_p( $plugin_staging_root ) ) {
				return new WP_Error( 'destination_not_writable', __( 'Plugin staging directory is not writable.', 'admin-site-enhancements' ) );
			}
			if ( function_exists( 'wp_is_writable' ) && ! wp_is_writable( $plugin_staging_root ) ) {
				return new WP_Error( 'destination_not_writable', __( 'Plugin staging directory is not writable.', 'admin-site-enhancements' ) );
			}
		} else {
			$plugin_staging_root = '';
			$current_plugin_slug = '';
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $archive_path );
		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		$passphrase = (string) $passphrase;
		$has_encrypted_entries = $this->archive_has_encrypted_entries( $zip );
		if ( $has_encrypted_entries && '' === $passphrase ) {
			$zip->close();
			return new WP_Error( 'archive_passphrase_required', __( 'This archive is encrypted. Please provide the archive passphrase.', 'admin-site-enhancements' ) );
		}
		if ( '' !== $passphrase ) {
			$zip->setPassword( $passphrase );
		}

		$start_time      = microtime( true );
		$files_extracted = 0;
		$last_file       = '';
		$next_index      = $start_index;
		$num_files       = (int) $zip->numFiles;

		$list_handle = null;
		if ( ! empty( $restored_files_list_path ) ) {
			$list_dir = dirname( $restored_files_list_path );
			if ( ! is_dir( $list_dir ) ) {
				wp_mkdir_p( $list_dir );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$list_handle = @fopen( $restored_files_list_path, 'ab' );
		}

		// Batch extraction: collect eligible files and extract in batches of 50 for ~50x speedup.
		$batch_size                 = 50;
		$batch_names                = array();
		$batch_rel_paths            = array();
		$batch_indexes              = array();
		$batch_destination          = '';
		$last_heartbeat_at          = microtime( true );
		$last_heartbeat_index       = (int) $start_index;
		$heartbeat_interval_seconds = 4.0;
		$heartbeat_min_index_delta  = 200;

		$close_extract_resources = function () use ( $zip, $list_handle ) {
			$zip->close();
			if ( is_resource( $list_handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $list_handle );
			}
		};

		$persist_progress = function ( $is_flushed ) use ( $progress_callback, &$next_index, $num_files, &$current_plugin_slug ) {
			if ( ! is_callable( $progress_callback ) ) {
				return;
			}
			call_user_func( $progress_callback, $next_index, $num_files, (bool) $is_flushed, (string) $current_plugin_slug );
		};

		$fail_extract = function ( $error ) use ( $close_extract_resources, $plugin_staging_enabled, &$current_plugin_slug ) {
			$close_extract_resources();
			if ( $plugin_staging_enabled ) {
				$error = $this->with_plugin_staging_slug_error( $error, $current_plugin_slug );
			}
			return $error;
		};

		for ( $i = $start_index; $i < $num_files; $i++ ) {
			$next_index = $i + 1;
			$loop_now   = microtime( true );

			$stat = $zip->statIndex( $i );
			if ( false === $stat || empty( $stat['name'] ) ) {
				continue;
			}

			$name = str_replace( '\\', '/', (string) $stat['name'] );

			// Only count/extract eligible wp-content files.
			if ( ! $this->is_eligible_wp_content_file_entry( $name ) ) {
				continue;
			}

			$wp_content_rel = substr( $name, strlen( 'wp-content/' ) );
			$wp_content_rel = ltrim( $wp_content_rel, '/' );
			$entry_slug     = $plugin_staging_enabled ? $this->get_wp_content_plugin_dir_slug( $wp_content_rel ) : '';
			$entry_dest     = ( $plugin_staging_enabled && '' !== $entry_slug ) ? $plugin_staging_root : $wp_content_parent;

			// Leaving a plugin directory: flush its remaining files, then commit the staged tree
			// before any later zip entry is written. Do not persist the ZIP resume index until
			// commit succeeds so a crash cannot skip an uncommitted plugin.
			if ( $plugin_staging_enabled && '' !== $current_plugin_slug && $entry_slug !== $current_plugin_slug ) {
				$leave_dest   = ( '' !== $batch_destination ) ? $batch_destination : $plugin_staging_root;
				$flush_result = $this->flush_and_reset_extract_batch(
					$zip,
					$leave_dest,
					$batch_names,
					$batch_rel_paths,
					$batch_indexes,
					$list_handle,
					$files_extracted,
					$last_file
				);
				if ( is_wp_error( $flush_result ) ) {
					return $fail_extract( $flush_result );
				}

				$commit_result = $this->commit_staged_plugin_directory(
					$plugin_staging_root,
					$wp_content_parent,
					$current_plugin_slug
				);
				if ( is_wp_error( $commit_result ) ) {
					return $fail_extract( $commit_result );
				}

				$current_plugin_slug = '';
				$batch_destination   = '';
				// Persist resume at the current unprocessed entry (first file of the next slug).
				$saved_next_index = $next_index;
				$next_index       = $i;
				$persist_progress( true );
				$next_index = $saved_next_index;
			}

			// Do not mix staging and live destinations in the same extractTo() batch.
			if ( ! empty( $batch_names ) && $batch_destination !== $entry_dest ) {
				$flush_result = $this->flush_and_reset_extract_batch(
					$zip,
					$batch_destination,
					$batch_names,
					$batch_rel_paths,
					$batch_indexes,
					$list_handle,
					$files_extracted,
					$last_file
				);
				if ( is_wp_error( $flush_result ) ) {
					return $fail_extract( $flush_result );
				}
				$saved_next_index = $next_index;
				$next_index       = $i;
				$persist_progress( true );
				$next_index        = $saved_next_index;
				$batch_destination = '';
			}

			if ( empty( $batch_names ) ) {
				$batch_destination = $entry_dest;
			}

			if ( $plugin_staging_enabled && '' !== $entry_slug ) {
				$current_plugin_slug = $entry_slug;
			}

			$batch_names[]     = $name;
			$batch_rel_paths[] = $wp_content_rel;
			$batch_indexes[]   = $i;

			// Emit throttled heartbeat while scanning eligible files to keep progress fresh
			// without advancing the persisted ZIP resume index ahead of flushed batches.
			if (
				is_callable( $progress_callback )
				&& ( $loop_now - $last_heartbeat_at ) >= $heartbeat_interval_seconds
				&& ( $next_index - $last_heartbeat_index ) >= $heartbeat_min_index_delta
			) {
				$persist_progress( false );
				$last_heartbeat_at    = $loop_now;
				$last_heartbeat_index = $next_index;
			}

			// Check if we should flush the batch: batch full, file limit reached, or time exceeded.
			$pending_total  = $files_extracted + count( $batch_names );
			$time_exceeded  = ( microtime( true ) - $start_time ) >= (float) $time_budget_seconds;
			$batch_full     = count( $batch_names ) >= $batch_size;
			$file_limit_hit = $pending_total >= $max_files;

			if ( $batch_full || $file_limit_hit || $time_exceeded ) {
				$flush_dest   = ( '' !== $batch_destination ) ? $batch_destination : $wp_content_parent;
				$flush_result = $this->flush_and_reset_extract_batch(
					$zip,
					$flush_dest,
					$batch_names,
					$batch_rel_paths,
					$batch_indexes,
					$list_handle,
					$files_extracted,
					$last_file
				);
				if ( is_wp_error( $flush_result ) ) {
					return $fail_extract( $flush_result );
				}

				$batch_destination = '';
				$persist_progress( true );

				// Exit early if we hit file limit or time budget after flushing.
				if ( $file_limit_hit || $time_exceeded ) {
					break;
				}
			}
		}

		// Flush any remaining files in the batch.
		if ( ! empty( $batch_names ) ) {
			$flush_dest   = ( '' !== $batch_destination ) ? $batch_destination : $wp_content_parent;
			$flush_result = $this->flush_and_reset_extract_batch(
				$zip,
				$flush_dest,
				$batch_names,
				$batch_rel_paths,
				$batch_indexes,
				$list_handle,
				$files_extracted,
				$last_file
			);
			if ( is_wp_error( $flush_result ) ) {
				return $fail_extract( $flush_result );
			}
			$persist_progress( true );
		}

		$done = ( $next_index >= $num_files );

		// Last plugin in the archive: commit only after the zip stream is fully consumed.
		if ( $plugin_staging_enabled && $done && '' !== $current_plugin_slug ) {
			$commit_result = $this->commit_staged_plugin_directory(
				$plugin_staging_root,
				$wp_content_parent,
				$current_plugin_slug
			);
			if ( is_wp_error( $commit_result ) ) {
				return $fail_extract( $commit_result );
			}
			$current_plugin_slug = '';
		}

		$close_extract_resources();
		$persist_progress( true );

		return array(
			'success'              => true,
			'files_extracted'      => $files_extracted,
			'next_index'           => $next_index,
			'done'                 => $done,
			'last_file'            => $last_file,
			'plugin_staging_slug'  => (string) $current_plugin_slug,
		);
	}

	/**
	 * Flush a batch of files to extract from the ZIP archive.
	 *
	 * Extracts all files in the batch with a single extractTo() call for performance.
	 * After extractTo() (including when it returns true), every target is verified
	 * against the ZIP uncompressed size. Misses and size mismatches are retried via
	 * extract_zip_entry_by_contents(). A pre-existing destination file is not treated
	 * as success unless its size matches the archive entry.
	 *
	 * Restored-files JSONL records live wp-content relative paths (not staging paths).
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive    $zip              Open ZipArchive instance.
	 * @param string        $destination      Destination parent directory.
	 * @param array         $batch_names      Array of ZIP entry names to extract.
	 * @param array         $batch_rel_paths  Array of wp-content relative paths (parallel to $batch_names).
	 * @param resource|null $list_handle      File handle for JSONL restored files list, or null.
	 * @param array         $batch_indexes    Array of ZipArchive entry indexes (parallel to $batch_names).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function flush_extract_batch( $zip, $destination, $batch_names, $batch_rel_paths, $list_handle, $batch_indexes = array() ) {
		if ( empty( $batch_names ) ) {
			return true;
		}

		$destination = untrailingslashit( (string) $destination );

		// Try batch extraction first (fast path).
		$ok = $zip->extractTo( $destination, $batch_names );

		if ( ! $ok ) {
			// Fallback: extract one-by-one to identify/recover problematic files.
			foreach ( $batch_names as $batch_pos => $name ) {
				$single_ok = $zip->extractTo( $destination, array( $name ) );
				if ( ! $single_ok ) {
					$entry_index   = isset( $batch_indexes[ $batch_pos ] ) ? (int) $batch_indexes[ $batch_pos ] : -1;
					$manual_result = $this->extract_zip_entry_by_contents(
						$zip,
						$destination,
						$name,
						array(
							'overwrite_existing' => true,
							'entry_index'        => $entry_index,
						)
					);
					if ( is_wp_error( $manual_result ) ) {
						return $manual_result;
					}
				}
			}
		}

		// Verify every extracted target. extractTo() can return true while skipping files,
		// and a pre-existing destination file must not count as a successful overwrite.
		foreach ( $batch_names as $batch_pos => $name ) {
			$target_path   = $destination . '/' . $name;
			$entry_index   = isset( $batch_indexes[ $batch_pos ] ) ? (int) $batch_indexes[ $batch_pos ] : -1;
			$expected_size = $this->get_zip_entry_uncompressed_size( $zip, $entry_index, $name );

			if ( $this->extracted_file_matches_zip( $target_path, $expected_size ) ) {
				continue;
			}

			$manual_result = $this->extract_zip_entry_by_contents(
				$zip,
				$destination,
				$name,
				array(
					'overwrite_existing' => true,
					'entry_index'        => $entry_index,
				)
			);
			if ( is_wp_error( $manual_result ) ) {
				return $manual_result;
			}

			if ( ! $this->extracted_file_matches_zip( $target_path, $expected_size ) ) {
				return $this->build_extract_failure_error(
					$zip,
					$name,
					$destination,
					'extract_entry_failed',
					__( 'Extracted file is missing or does not match the archive entry size.', 'admin-site-enhancements' ),
					$target_path
				);
			}
		}

		// Record live wp-content relative paths (never staging paths) so sync-delete stays correct.
		if ( is_resource( $list_handle ) ) {
			foreach ( $batch_rel_paths as $rel_path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $list_handle, wp_json_encode( $rel_path ) . "\n" );
			}
		}

		return true;
	}

	/**
	 * Extract a single ZIP file entry by reading entry contents and writing manually.
	 *
	 * Used as a resilient fallback when ZipArchive::extractTo() fails for a specific
	 * entry while batch extraction is otherwise viable.
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip         Open ZipArchive instance.
	 * @param string     $destination Destination parent directory.
	 * @param string     $entry_name  ZIP entry name.
	 * @param array      $args        Optional extraction behavior.
	 *                                - overwrite_existing (bool) Whether existing file targets should be removed first.
	 *                                - entry_index (int) ZipArchive entry index for getFromIndex fallback.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private function extract_zip_entry_by_contents( $zip, $destination, $entry_name, $args = array() ) {
		$entry_name  = str_replace( '\\', '/', (string) $entry_name );
		$destination = untrailingslashit( (string) $destination );
		$args        = wp_parse_args(
			$args,
			array(
				'overwrite_existing' => true,
				'entry_index'      => -1,
			)
		);

		if ( '' === $entry_name || '' === $destination ) {
			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				'extract_entry_failed',
				__( 'Missing extraction context.', 'admin-site-enhancements' )
			);
		}

		// Guard against traversal and malformed paths.
		if ( '/' === substr( $entry_name, -1 ) || 0 === strpos( $entry_name, '/' ) || preg_match( '#(^|/)\.\.(/|$)#', $entry_name ) ) {
			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				'extract_path_invalid',
				__( 'Archive entry path is invalid.', 'admin-site-enhancements' )
			);
		}

		$target_path      = wp_normalize_path( $destination . '/' . ltrim( $entry_name, '/' ) );
		$destination_root = wp_normalize_path( trailingslashit( $destination ) );

		if ( 0 !== strpos( trailingslashit( $target_path ), $destination_root ) ) {
			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				'extract_path_invalid',
				__( 'Archive entry resolves outside destination.', 'admin-site-enhancements' )
			);
		}

		$target_dir = dirname( $target_path );
		$ensure_dir_result = $this->ensure_dir_with_safe_repairs( $target_dir, $destination_root );
		if ( is_wp_error( $ensure_dir_result ) ) {
			$extra  = array();
			$detail = $this->enrich_extract_detail_from_dir_error_data(
				$ensure_dir_result->get_error_message(),
				$ensure_dir_result->get_error_data(),
				$extra
			);

			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				$ensure_dir_result->get_error_code(),
				$detail,
				$target_path,
				$extra
			);
		}

		if ( function_exists( 'wp_is_writable' ) && ! wp_is_writable( $target_dir ) ) {
			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				'extract_destination_not_writable',
				__( 'Destination directory is not writable.', 'admin-site-enhancements' ),
				$target_path
			);
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'put_contents' ) ) {
			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				'extract_write_failed',
				__( 'WordPress filesystem API is unavailable.', 'admin-site-enhancements' ),
				$target_path
			);
		}

		if ( ! empty( $args['overwrite_existing'] ) ) {
			$target_exists = method_exists( $wp_filesystem, 'exists' ) ? (bool) $wp_filesystem->exists( $target_path ) : false;
			if ( $target_exists ) {
				$is_target_dir = method_exists( $wp_filesystem, 'is_dir' ) ? (bool) $wp_filesystem->is_dir( $target_path ) : false;
				if ( $is_target_dir ) {
					return $this->build_extract_failure_error(
						$zip,
						$entry_name,
						$destination,
						'extract_write_failed',
						__( 'Cannot overwrite destination directory with file.', 'admin-site-enhancements' ),
						$target_path
					);
				}

				$deleted = false;
				if ( method_exists( $wp_filesystem, 'delete' ) ) {
					$deleted = (bool) $wp_filesystem->delete( $target_path, false, 'f' );
					if ( ! $deleted && method_exists( $wp_filesystem, 'chmod' ) ) {
						$wp_filesystem->chmod( $target_path, FS_CHMOD_FILE );
						$deleted = (bool) $wp_filesystem->delete( $target_path, false, 'f' );
					}
				}

				if ( ! $deleted ) {
					return $this->build_extract_failure_error(
						$zip,
						$entry_name,
						$destination,
						'extract_overwrite_failed',
						__( 'Failed to replace existing destination file.', 'admin-site-enhancements' ),
						$target_path
					);
				}
			}
		}

		$stream_result = $this->stream_zip_entry_to_path( $zip, $entry_name, $target_path, $args );
		if ( is_wp_error( $stream_result ) ) {
			return $this->build_extract_failure_error(
				$zip,
				$entry_name,
				$destination,
				$stream_result->get_error_code(),
				$stream_result->get_error_message(),
				$target_path,
				is_array( $stream_result->get_error_data() ) ? $stream_result->get_error_data() : array()
			);
		}

		return true;
	}

	/**
	 * Stream a ZIP entry to a destination path using fixed-size buffers.
	 *
	 * Prefers ZipArchive::getStream() to avoid loading large entries fully into memory.
	 * Falls back to buffered getFromIndex only when streaming is unavailable.
	 *
	 * @since 8.9.1
	 *
	 * @param ZipArchive $zip         Open ZipArchive instance.
	 * @param string     $entry_name  ZIP entry name.
	 * @param string     $target_path Absolute destination path.
	 * @param array      $args        Optional args including entry_index.
	 * @return true|WP_Error
	 */
	private function stream_zip_entry_to_path( $zip, $entry_name, $target_path, $args = array() ) {
		$target_path = wp_normalize_path( (string) $target_path );
		$temp_path   = $target_path . '.asenha-extract.tmp.' . wp_generate_password( 8, false, false );
		$entry_index = isset( $args['entry_index'] ) ? (int) $args['entry_index'] : -1;

		if ( $entry_index < 0 ) {
			$located = $zip->locateName( $entry_name );
			if ( false !== $located ) {
				$entry_index = (int) $located;
			}
		}

		$stream = false;
		if ( method_exists( $zip, 'getStream' ) ) {
			$stream = $zip->getStream( $entry_name );
			if ( false === $stream && $entry_index >= 0 && method_exists( $zip, 'getStreamIndex' ) ) {
				$stream = $zip->getStreamIndex( $entry_index );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = @fopen( $temp_path, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $out ) {
			return new WP_Error(
				'extract_write_failed',
				__( 'Failed to open temporary file for extraction.', 'admin-site-enhancements' )
			);
		}

		$wrote_ok = false;
		if ( false !== $stream && is_resource( $stream ) ) {
			$wrote_ok = true;
			while ( ! feof( $stream ) ) {
				$chunk = fread( $stream, 1024 * 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk ) {
					$wrote_ok = false;
					break;
				}
				if ( '' === $chunk ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				if ( false === fwrite( $out, $chunk ) ) {
					$wrote_ok = false;
					break;
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream );
		} else {
			// Fallback for environments without getStream(): still avoid holding
			// an enormous string longer than necessary by writing immediately.
			$contents = false;
			if ( $entry_index >= 0 ) {
				$contents = $zip->getFromIndex( $entry_index );
			}
			if ( false === $contents ) {
				$contents = $zip->getFromName( $entry_name );
			}
			if ( false === $contents ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $temp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$extra = array();
				if ( $entry_index >= 0 ) {
					$extra['entry_index'] = (string) $entry_index;
				}
				return new WP_Error(
					'extract_entry_unreadable',
					__( 'Failed to read file contents from archive.', 'admin-site-enhancements' ),
					$extra
				);
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$wrote_ok = ( false !== fwrite( $out, $contents ) );
			unset( $contents );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		if ( ! $wrote_ok ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error(
				'extract_write_failed',
				__( 'Failed to write extracted file.', 'admin-site-enhancements' )
			);
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		$moved = false;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'move' ) ) {
			$moved = (bool) $wp_filesystem->move( $temp_path, $target_path, true );
		}
		if ( ! $moved ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$moved = @rename( $temp_path, $target_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! $moved ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $temp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error(
				'extract_write_failed',
				__( 'Failed to finalize extracted file.', 'admin-site-enhancements' )
			);
		}

		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'chmod' ) ) {
			$wp_filesystem->chmod( $target_path, FS_CHMOD_FILE );
		}

		return true;
	}

	/**
	 * Ensure a directory exists using safe, root-bounded repair attempts.
	 *
	 * @since 8.7.0
	 *
	 * @param string $target_dir       Directory path that must exist.
	 * @param string $destination_root Normalized destination root with trailing slash.
	 * @param array  $args             Optional arguments.
	 *                                 - max_retries (int) Number of repair retries after initial mkdir attempt.
	 * @return true|WP_Error
	 */
	private function ensure_dir_with_safe_repairs( $target_dir, $destination_root, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'max_retries' => 2,
			)
		);

		$target_dir       = wp_normalize_path( untrailingslashit( (string) $target_dir ) );
		$destination_root = wp_normalize_path( trailingslashit( (string) $destination_root ) );
		$max_retries      = max( 0, (int) $args['max_retries'] );

		if ( '' === $target_dir || '' === $destination_root ) {
			return new WP_Error( 'extract_parent_dir_create_failed', __( 'Failed to create destination directory.', 'admin-site-enhancements' ) );
		}

		if ( 0 !== strpos( trailingslashit( $target_dir ), $destination_root ) ) {
			return new WP_Error( 'extract_path_invalid', __( 'Archive entry resolves outside destination.', 'admin-site-enhancements' ) );
		}

		if ( is_dir( $target_dir ) ) {
			return true;
		}

		$last_blocker           = array();
		$mkdir_attempts         = 0;
		$mkdir_last_php_warning = '';
		for ( $attempt = 0; $attempt <= $max_retries; $attempt++ ) {
			$mkdir_attempts++;
			$mkdir_warning = '';

			set_error_handler(
				static function( $errno, $errstr ) use ( &$mkdir_warning ) {
					$mkdir_warning = (string) $errstr;
					return false;
				}
			);
			$mkdir_ok = wp_mkdir_p( $target_dir );
			restore_error_handler();

			if ( $mkdir_ok ) {
				return true;
			}

			if ( '' !== $mkdir_warning ) {
				$mkdir_last_php_warning = $mkdir_warning;
			}

			$last_blocker = $this->find_blocking_ancestor_for_dir( $target_dir, $destination_root );
			if ( empty( $last_blocker ) ) {
				break;
			}

			$resolved = $this->resolve_blocking_ancestor_for_dir( $last_blocker, $destination_root );
			if ( ! $resolved ) {
				break;
			}
		}

		$nearest_existing_ancestor = $this->find_nearest_existing_ancestor_for_dir( $target_dir, $destination_root );
		$nearest_ancestor_writable = '';
		if ( '' !== $nearest_existing_ancestor && function_exists( 'wp_is_writable' ) ) {
			$nearest_ancestor_writable = wp_is_writable( $nearest_existing_ancestor ) ? '1' : '0';
		}

		$err = new WP_Error( 'extract_parent_dir_create_failed', __( 'Failed to create destination directory.', 'admin-site-enhancements' ) );
		$err->add_data(
			array(
				'target_dir'                         => (string) $target_dir,
				'destination_root'                   => (string) $destination_root,
				'mkdir_attempts'                     => (string) $mkdir_attempts,
				'mkdir_last_php_warning'             => (string) $mkdir_last_php_warning,
				'nearest_existing_ancestor'          => (string) $nearest_existing_ancestor,
				'nearest_existing_ancestor_writable' => (string) $nearest_ancestor_writable,
				'blocker_path'                       => isset( $last_blocker['path'] ) ? (string) $last_blocker['path'] : '',
				'blocker_type'                       => isset( $last_blocker['type'] ) ? (string) $last_blocker['type'] : '',
				'blocker_exists'                     => isset( $last_blocker['exists'] ) ? (string) $last_blocker['exists'] : '',
				'exists'                             => isset( $last_blocker['exists'] ) ? (string) $last_blocker['exists'] : '',
			),
			'extract_parent_dir_create_failed'
		);
		return $err;
	}

	/**
	 * Find the nearest existing ancestor path for a target directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $target_dir       Directory path that should exist.
	 * @param string $destination_root Normalized destination root with trailing slash.
	 * @return string Existing ancestor path or empty string when none is found.
	 */
	private function find_nearest_existing_ancestor_for_dir( $target_dir, $destination_root ) {
		$target_dir            = wp_normalize_path( untrailingslashit( (string) $target_dir ) );
		$destination_root      = wp_normalize_path( trailingslashit( (string) $destination_root ) );
		$destination_root_trim = untrailingslashit( $destination_root );
		$current               = $target_dir;

		while ( '' !== $current && strlen( $current ) >= strlen( $destination_root_trim ) ) {
			$current_slash = trailingslashit( $current );
			if ( 0 !== strpos( $current_slash, $destination_root ) ) {
				break;
			}

			if ( is_link( $current ) || file_exists( $current ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_link, WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				return $current;
			}

			if ( $current === $destination_root_trim || dirname( $current ) === $current ) {
				break;
			}
			$current = dirname( $current );
		}

		return '';
	}

	/**
	 * Find the nearest existing blocking ancestor for target directory creation.
	 *
	 * A blocker is either:
	 * - a file where a directory path segment is expected, or
	 * - an existing directory that is not writable.
	 *
	 * @since 8.7.0
	 *
	 * @param string $target_dir       Directory path that should exist.
	 * @param string $destination_root Normalized destination root with trailing slash.
	 * @return array Blocker array with keys: path, type, exists; or empty array when none found.
	 */
	private function find_blocking_ancestor_for_dir( $target_dir, $destination_root ) {
		$target_dir            = wp_normalize_path( untrailingslashit( (string) $target_dir ) );
		$destination_root      = wp_normalize_path( trailingslashit( (string) $destination_root ) );
		$destination_root_trim = untrailingslashit( $destination_root );
		$current               = $target_dir;

		while ( '' !== $current && strlen( $current ) >= strlen( $destination_root_trim ) ) {
			$current_slash = trailingslashit( $current );
			if ( 0 !== strpos( $current_slash, $destination_root ) ) {
				break;
			}

			/*
			 * Detect symlinks even when broken: file_exists() returns false for broken links,
			 * but is_link() still returns true.
			 */
			$is_symlink = is_link( $current ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_link
			$exists     = file_exists( $current ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

			if ( $is_symlink ) {
				return array(
					'path'   => $current,
					'type'   => 'symlink',
					'exists' => $exists ? '1' : '0',
				);
			}

			if ( $exists ) {
				if ( is_file( $current ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_file
					return array(
						'path'   => $current,
						'type'   => 'file',
						'exists' => '1',
					);
				}

				if ( is_dir( $current ) && function_exists( 'wp_is_writable' ) && ! wp_is_writable( $current ) ) {
					return array(
						'path'   => $current,
						'type'   => 'dir_unwritable',
						'exists' => '1',
					);
				}

				// Existing writable directory found; higher ancestors are not blockers for this target.
				return array();
			}

			if ( $current === $destination_root_trim || dirname( $current ) === $current ) {
				break;
			}
			$current = dirname( $current );
		}

		return array();
	}

	/**
	 * Resolve a blocking ancestor path for directory creation.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $blocker          Blocking info array.
	 * @param string $destination_root Normalized destination root with trailing slash.
	 * @return bool True when resolved, false otherwise.
	 */
	private function resolve_blocking_ancestor_for_dir( $blocker, $destination_root ) {
		if ( ! is_array( $blocker ) || empty( $blocker['path'] ) ) {
			return false;
		}

		$blocking_path    = wp_normalize_path( untrailingslashit( (string) $blocker['path'] ) );
		$blocking_type    = isset( $blocker['type'] ) ? (string) $blocker['type'] : '';
		$destination_root = wp_normalize_path( trailingslashit( (string) $destination_root ) );

		if ( '' === $blocking_path || 0 !== strpos( trailingslashit( $blocking_path ), $destination_root ) ) {
			return false;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! is_object( $wp_filesystem ) ) {
			return false;
		}

		if ( 'symlink' === $blocking_type || is_link( $blocking_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_link
			$deleted = false;
			if ( method_exists( $wp_filesystem, 'delete' ) ) {
				$deleted = (bool) $wp_filesystem->delete( $blocking_path, false, 'f' );
			}
			if ( ! $deleted ) {
				// Fallback for broken symlinks in some filesystem implementations.
				$deleted = (bool) wp_delete_file( $blocking_path );
			}
			return $deleted;
		}

		if ( ( 'file' === $blocking_type || is_file( $blocking_path ) ) && method_exists( $wp_filesystem, 'delete' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_file
			$deleted = (bool) $wp_filesystem->delete( $blocking_path, false, 'f' );
			if ( ! $deleted && method_exists( $wp_filesystem, 'chmod' ) ) {
				$file_mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
				$wp_filesystem->chmod( $blocking_path, $file_mode );
				$deleted = (bool) $wp_filesystem->delete( $blocking_path, false, 'f' );
			}
			return $deleted;
		}

		if ( ( 'dir_unwritable' === $blocking_type || is_dir( $blocking_path ) ) && function_exists( 'wp_is_writable' ) && ! wp_is_writable( $blocking_path ) && method_exists( $wp_filesystem, 'chmod' ) ) {
			$dir_mode = defined( 'FS_CHMOD_DIR' ) ? FS_CHMOD_DIR : 0755;
			$chmod_ok = (bool) $wp_filesystem->chmod( $blocking_path, $dir_mode );
			if ( $chmod_ok && wp_is_writable( $blocking_path ) ) {
				return true;
			}
			return false;
		}

		return false;
	}

	/**
	 * Append directory-repair diagnostics into extraction failure detail and metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param string $detail     Existing detail message.
	 * @param mixed  $error_data Error data from ensure_dir_with_safe_repairs().
	 * @param array  $extra_data Extra metadata to enrich for build_extract_failure_error().
	 * @return string
	 */
	private function enrich_extract_detail_from_dir_error_data( $detail, $error_data, &$extra_data ) {
		$detail     = (string) $detail;
		$extra_data = is_array( $extra_data ) ? $extra_data : array();
		if ( ! is_array( $error_data ) ) {
			return $detail;
		}

		$copyable_keys = array(
			'target_dir',
			'destination_root',
			'mkdir_attempts',
			'mkdir_last_php_warning',
			'nearest_existing_ancestor',
			'nearest_existing_ancestor_writable',
			'blocker_type',
			'blocker_path',
			'blocker_exists',
		);
		foreach ( $copyable_keys as $key ) {
			if ( array_key_exists( $key, $error_data ) ) {
				$extra_data[ $key ] = (string) $error_data[ $key ];
			}
		}

		if ( ! empty( $error_data['blocker_type'] ) || ! empty( $error_data['blocker_path'] ) ) {
			$blocker_exists = isset( $error_data['blocker_exists'] ) ? (string) $error_data['blocker_exists'] : ( isset( $error_data['exists'] ) ? (string) $error_data['exists'] : '' );
			$detail        .= ' ' . sprintf(
				/* translators: 1: blocker type, 2: blocker path, 3: exists flag */
				__( 'Blocker: %1$s at %2$s (exists: %3$s).', 'admin-site-enhancements' ),
				isset( $error_data['blocker_type'] ) ? (string) $error_data['blocker_type'] : '',
				isset( $error_data['blocker_path'] ) ? (string) $error_data['blocker_path'] : '',
				$blocker_exists
			);
		}

		if ( ! empty( $error_data['mkdir_last_php_warning'] ) ) {
			$warning_text = (string) $error_data['mkdir_last_php_warning'];
			if ( strlen( $warning_text ) > 280 ) {
				$warning_text = substr( $warning_text, 0, 277 ) . '...';
			}
			$detail .= ' ' . sprintf(
				/* translators: %s: mkdir warning string */
				__( 'mkdir warning: %s', 'admin-site-enhancements' ),
				$warning_text
			);
		}

		if ( ! empty( $error_data['nearest_existing_ancestor'] ) ) {
			$detail .= ' ' . sprintf(
				/* translators: 1: nearest existing ancestor path, 2: writable flag */
				__( 'Nearest existing ancestor: %1$s (writable: %2$s).', 'admin-site-enhancements' ),
				(string) $error_data['nearest_existing_ancestor'],
				isset( $error_data['nearest_existing_ancestor_writable'] ) ? (string) $error_data['nearest_existing_ancestor_writable'] : ''
			);
		}

		return $detail;
	}

	/**
	 * Build a rich extraction failure error with contextual diagnostics.
	 *
	 * @since 8.7.0
	 *
	 * @param ZipArchive $zip         Open ZipArchive instance.
	 * @param string     $entry_name  ZIP entry name.
	 * @param string     $destination Destination root directory.
	 * @param string     $error_code  Stable machine-usable error code.
	 * @param string     $detail      Human-readable failure detail.
	 * @param string     $target_path Optional target absolute path.
	 * @param array      $extra_data  Optional extra diagnostic data to attach.
	 * @return WP_Error
	 */
	private function build_extract_failure_error( $zip, $entry_name, $destination, $error_code, $detail, $target_path = '', $extra_data = array() ) {
		$zip_status = '';
		if ( is_object( $zip ) && method_exists( $zip, 'getStatusString' ) ) {
			$zip_status = (string) $zip->getStatusString();
		}

		$message = sprintf(
			/* translators: 1: archive entry name, 2: destination directory */
			__( 'Failed to extract file: %1$s (destination: %2$s).', 'admin-site-enhancements' ),
			(string) $entry_name,
			(string) $destination
		);

		if ( '' !== trim( (string) $detail ) ) {
			$message .= ' ' . (string) $detail;
		}

		if ( '' !== trim( $zip_status ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: ZIP status string */
				__( 'ZIP status: %s', 'admin-site-enhancements' ),
				$zip_status
			);
		}

		$extra_data = is_array( $extra_data ) ? $extra_data : array();
		$extra_data = array_map( 'strval', $extra_data );

		$error = new WP_Error( $error_code, $message );
		$error->add_data(
			array_merge(
				array(
				'entry'       => (string) $entry_name,
				'destination' => (string) $destination,
				'target_path' => (string) $target_path,
				'zip_status'  => (string) $zip_status,
				'detail'      => (string) $detail,
				),
				$extra_data
			),
			$error_code
		);

		return $error;
	}

	/**
	 * Extract ZIP archive
	 *
	 * Extracts files individually to enable progress tracking. If a progress callback
	 * is provided, it will be called periodically with extracted bytes and total size.
	 *
	 * @param string        $archive_path      Path to the archive file.
	 * @param string        $destination       Destination directory.
	 * @param callable|null $progress_callback Optional callback for progress updates.
	 *                                         Receives: (int $extracted_size, int $total_size).
	 * @param array         $args              Optional extraction behavior.
	 *                                         - return_meta (bool) Return extraction metadata instead of boolean true.
	 * @return bool|array|WP_Error True/metadata on success, WP_Error on failure.
	 */
	public function extract_archive( $archive_path, $destination, $progress_callback = null, $args = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		if ( ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		$zip = new ZipArchive();
		$result = $zip->open( $archive_path );

		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		$destination_root = wp_normalize_path( trailingslashit( $destination ) );
		$ensure_destination = $this->ensure_dir_with_safe_repairs( $destination, $destination_root );
		if ( is_wp_error( $ensure_destination ) ) {
			$extra  = array();
			$detail = $this->enrich_extract_detail_from_dir_error_data(
				$ensure_destination->get_error_message(),
				$ensure_destination->get_error_data(),
				$extra
			);
			$error = $this->build_extract_failure_error(
				$zip,
				'[archive-root]',
				$destination,
				$ensure_destination->get_error_code(),
				$detail,
				$destination_root,
				$extra
			);
			$zip->close();
			return $error;
		}

		$args = wp_parse_args(
			$args,
			array(
				'return_meta' => false,
				'passphrase'  => '',
			)
		);
		$return_meta = (bool) $args['return_meta'];
		$passphrase  = isset( $args['passphrase'] ) ? (string) $args['passphrase'] : '';
		$has_encrypted_entries = $this->archive_has_encrypted_entries( $zip );
		if ( $has_encrypted_entries && '' === $passphrase ) {
			$zip->close();
			return new WP_Error( 'archive_passphrase_required', __( 'This archive is encrypted. Please provide the archive passphrase.', 'admin-site-enhancements' ) );
		}
		if ( '' !== $passphrase ) {
			$zip->setPassword( $passphrase );
		}

		// If no progress callback, use the faster bulk extraction
		if ( ! is_callable( $progress_callback ) ) {
			$result = $zip->extractTo( $destination );
			$zip->close();

			if ( ! $result ) {
				if ( $has_encrypted_entries && '' !== $passphrase ) {
					return new WP_Error( 'archive_passphrase_invalid', __( 'Failed to decrypt archive entries. Please verify the archive passphrase.', 'admin-site-enhancements' ) );
				}
				return new WP_Error( 'extract_failed', __( 'Failed to extract archive.', 'admin-site-enhancements' ) );
			}

			if ( $return_meta ) {
				return array(
					'success' => true,
				);
			}
			return true;
		}

		// Calculate total uncompressed size for progress tracking
		$total_size = 0;
		$num_files  = $zip->numFiles;

		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false !== $stat ) {
				$total_size += $stat['size'];
			}
		}

		// Initial progress callback.
		if ( is_callable( $progress_callback ) ) {
			call_user_func( $progress_callback, 0, $total_size );
		}

		// Extract files individually with progress tracking
		$extracted_size = 0;

		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}

			$name = $stat['name'];

			// Skip directories (they end with /)
			if ( '/' === substr( $name, -1 ) ) {
				$dir_path = wp_normalize_path( untrailingslashit( $destination . '/' . ltrim( $name, '/' ) ) );
				$dir_result = $this->ensure_dir_with_safe_repairs( $dir_path, $destination_root );
				if ( is_wp_error( $dir_result ) ) {
					$extra  = array();
					$detail = $this->enrich_extract_detail_from_dir_error_data(
						$dir_result->get_error_message(),
						$dir_result->get_error_data(),
						$extra
					);

					$error = $this->build_extract_failure_error(
						$zip,
						$name,
						$destination,
						$dir_result->get_error_code(),
						$detail,
						$dir_path,
						$extra
					);
					$zip->close();
					return $error;
				}
				continue;
			}

			// Extract single file.
			$result = $zip->extractTo( $destination, array( $name ) );
			if ( ! $result ) {
				$manual_result = $this->extract_zip_entry_by_contents(
					$zip,
					$destination,
					$name,
					array(
						'overwrite_existing' => true,
					)
				);
				if ( is_wp_error( $manual_result ) ) {
					if ( $has_encrypted_entries && '' !== $passphrase ) {
						$zip->close();
						return new WP_Error( 'archive_passphrase_invalid', __( 'Failed to decrypt archive entries. Please verify the archive passphrase.', 'admin-site-enhancements' ) );
					}
					$zip->close();
					return $manual_result;
				}
			}

			$extracted_size += $stat['size'];

			// Call progress callback periodically.
			if ( is_callable( $progress_callback ) && ( 0 === $i % self::EXTRACT_PROGRESS_INTERVAL || $i === $num_files - 1 ) ) {
				call_user_func( $progress_callback, $extracted_size, $total_size );
			}
		}

		$zip->close();

		// Final progress callback.
		if ( is_callable( $progress_callback ) ) {
			call_user_func( $progress_callback, $total_size, $total_size );
		}

		if ( $return_meta ) {
			return array(
				'success' => true,
			);
		}

		return true;
	}

	/**
	 * Get archive contents
	 *
	 * @param string $archive_path Path to the archive file.
	 * @return array|WP_Error Array of file info or WP_Error on failure.
	 */
	public function get_archive_contents( $archive_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		if ( ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		$zip = new ZipArchive();
		$result = $zip->open( $archive_path );

		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		$contents = array();

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			$contents[] = array(
				'name'            => $stat['name'],
				'size'            => $stat['size'],
				'compressed_size' => $stat['comp_size'],
				'is_directory'    => '/' === substr( $stat['name'], -1 ),
			);
		}

		$zip->close();

		return $contents;
	}

	/**
	 * Verify archive integrity
	 *
	 * @param string $archive_path Path to the archive file.
	 * @param array  $args         Optional. Verification options.
	 *                             - expected_file_count: (int) Expected number of files in the archive (ZipArchive::numFiles).
	 *                             - require_database: (bool) Whether database.sql must exist in the archive.
	 *                             - fail_on_missing_or_failed: (bool) Whether to fail when manifest counters indicate missing/failed files.
	 *                             - min_database_sql_uncompressed_bytes: (int) When > 0 and require_database, database.sql entry uncompressed size must be >= this.
	 *                             - volatile_tolerance_max: (int) When > 0 and the count of (missing + failed + skipped) files is at or below this number, verify treats the archive as a soft pass.
	 *                             - volatile_sample: (array) Caller-provided list of {kind, relative} entries collected during the append phase. Surfaced via the WP_Error data on failure (cap 20).
	 * @return bool|array|WP_Error True on a clean pass, an array of counter data on a tolerated soft pass (still considered a pass; not a WP_Error), and WP_Error on failure.
	 */
	public function verify_archive( $archive_path, $args = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		if ( ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		$args = wp_parse_args( $args, array(
			'expected_file_count'                   => 0,
			'require_database'                      => false,
			'fail_on_missing_or_failed'             => false,
			'min_database_sql_uncompressed_bytes'   => 0,
			'volatile_tolerance_max'                => 0,
			'volatile_sample'                       => array(),
		) );

		$expected_file_count       = max( 0, (int) $args['expected_file_count'] );
		$require_database          = (bool) $args['require_database'];
		$fail_on_missing_or_failed = (bool) $args['fail_on_missing_or_failed'];
		$min_database_sql_bytes    = max( 0, (int) $args['min_database_sql_uncompressed_bytes'] );
		$volatile_tolerance_max    = max( 0, (int) $args['volatile_tolerance_max'] );
		$volatile_sample           = is_array( $args['volatile_sample'] )
			? array_slice( array_values( $args['volatile_sample'] ), 0, 20 )
			: array();

		$zip = new ZipArchive();
		$result = $zip->open( $archive_path, ZipArchive::CHECKCONS );

		if ( true !== $result ) {
			return new WP_Error( 'archive_corrupt', __( 'Archive appears to be corrupt.', 'admin-site-enhancements' ) );
		}

		// Check for manifest file.
		$manifest_index = $zip->locateName( 'manifest.json' );
		if ( false === $manifest_index ) {
			$zip->close();
			return new WP_Error( 'invalid_backup', __( 'Not a valid ASE backup archive (missing manifest).', 'admin-site-enhancements' ) );
		}

		// Ensure manifest is valid JSON and optionally validate counters.
		$manifest_content = $zip->getFromIndex( $manifest_index );
		if ( false === $manifest_content ) {
			$zip->close();
			return new WP_Error( 'manifest_unreadable', __( 'Failed to read manifest.json from archive.', 'admin-site-enhancements' ) );
		}

		$manifest = json_decode( $manifest_content, true );
		if ( ! is_array( $manifest ) ) {
			$zip->close();
			return new WP_Error( 'manifest_invalid', __( 'manifest.json is invalid.', 'admin-site-enhancements' ) );
		}

		$database_index = false;
		if ( $require_database ) {
			$database_index = $zip->locateName( 'database.sql' );
			if ( false === $database_index ) {
				$zip->close();
				return new WP_Error( 'database_missing', __( 'Archive is missing database.sql.', 'admin-site-enhancements' ) );
			}
			if ( $min_database_sql_bytes > 0 ) {
				$db_stat = $zip->statIndex( $database_index );
				if ( ! is_array( $db_stat ) ) {
					$zip->close();
					return new WP_Error( 'database_stat_failed', __( 'Could not read database.sql metadata from the archive.', 'admin-site-enhancements' ) );
				}
				$db_usize = isset( $db_stat['size'] ) ? (int) $db_stat['size'] : 0;
				if ( $db_usize < $min_database_sql_bytes ) {
					$zip->close();
					return new WP_Error(
						'database_sql_too_small',
						__( 'Archive database.sql appears truncated or incomplete.', 'admin-site-enhancements' )
					);
				}
			}
		}

		if ( $fail_on_missing_or_failed ) {
			$expected = isset( $manifest['expected_file_count'] ) ? (int) $manifest['expected_file_count'] : null;
			$archived = isset( $manifest['archived_file_count'] ) ? (int) $manifest['archived_file_count'] : null;
			$missing  = isset( $manifest['missing_file_count'] ) ? (int) $manifest['missing_file_count'] : null;
			$failed   = isset( $manifest['failed_additions_count'] ) ? (int) $manifest['failed_additions_count'] : null;
			// skipped_lines_count is new (added so the chunked-append silent-skip paths reconcile against expected).
			// Default to 0 when missing so previously-built archives without the field continue to verify cleanly.
			$skipped  = isset( $manifest['skipped_lines_count'] ) ? max( 0, (int) $manifest['skipped_lines_count'] ) : 0;

			// For strict validation, the four legacy counters must exist.
			if ( null === $expected || null === $archived || null === $missing || null === $failed ) {
				$zip->close();
				return new WP_Error( 'manifest_missing_counters', __( 'Archive manifest is missing completeness counters.', 'admin-site-enhancements' ) );
			}

			$zip_num_files = (int) $zip->numFiles;

			// Structured counter payload reused for every WP_Error and the soft-pass return below so
			// callers and the structured log always see the actual numbers and a sample of affected paths.
			$counter_data = array(
				'expected_file_count'    => $expected,
				'archived_file_count'    => $archived,
				'missing_file_count'     => $missing,
				'failed_additions_count' => $failed,
				'skipped_lines_count'    => $skipped,
				'zip_num_files'          => $zip_num_files,
				'volatile_sample'        => $volatile_sample,
			);

			// Optional cross-check: caller-provided expected_file_count must match manifest.
			if ( $expected_file_count > 0 && $expected !== $expected_file_count ) {
				$counter_data['caller_expected_file_count'] = $expected_file_count;
				$zip->close();
				return new WP_Error( 'archive_incomplete', __( 'Archive is incomplete (caller-provided expected file count does not match manifest).', 'admin-site-enhancements' ), $counter_data );
			}

			// Reconciliation: archived + missing + failed + skipped must equal expected. If not, a code
			// path advanced the queue offset without incrementing any counter (a silent-skip bug we want
			// to surface explicitly rather than masking as a generic "count mismatch").
			$accounted = $archived + $missing + $failed + $skipped;
			if ( $accounted !== $expected ) {
				$counter_data['accounted_for'] = $accounted;
				$counter_data['unaccounted']   = $expected - $accounted;
				$zip->close();
				return new WP_Error(
					'archive_incomplete',
					sprintf(
						/* translators: 1: expected file count, 2: sum of archived+missing+failed+skipped */
						__( 'Archive is incomplete: counters do not reconcile (expected %1$d, accounted for %2$d). This indicates a silent-skip bug. Open the affected file sample for diagnostic details.', 'admin-site-enhancements' ),
						$expected,
						$accounted
					),
					$counter_data
				);
			}

			// Real cause first: if any files went missing/failed/were skipped, surface that with concrete
			// counts rather than the legacy generic "archived file count mismatch" message that the
			// previous order produced as a side effect of "archived = expected - missing - failed - skipped".
			if ( $missing > 0 || $failed > 0 || $skipped > 0 ) {
				$volatile = $missing + $failed + $skipped;

				// Soft pass: if the operator opted into tolerance and the count is within the ceiling,
				// AND the ZIP entry count still matches archived (so the archive itself is consistent),
				// return the counter payload so the orchestrator can emit a warning and continue.
				if (
					$volatile_tolerance_max > 0
					&& $volatile <= $volatile_tolerance_max
					&& $zip_num_files === (int) $archived
				) {
					$counter_data['tolerated']      = true;
					$counter_data['tolerance_max'] = $volatile_tolerance_max;
					$counter_data['volatile_total'] = $volatile;
					$zip->close();
					return $counter_data;
				}

				$zip->close();
				return new WP_Error(
					'archive_incomplete',
					sprintf(
						/* translators: 1: missing count, 2: failed count, 3: skipped count, 4: expected count, 5: archived count */
						__( 'Archive is incomplete: %1$d file(s) missing, %2$d failed, %3$d skipped (expected %4$d, archived %5$d). The volatile file count exceeded the tolerance, or the ZIP entries could not be verified against the manifest. Open the affected file sample to identify the cause, often caching, session, or other temporary files changing during backup.', 'admin-site-enhancements' ),
						$missing,
						$failed,
						$skipped,
						$expected,
						$archived
					),
					$counter_data
				);
			}

			// Pure ZIP/manifest drift: counters reconcile and no missing/failed/skipped reported, but the
			// archive's actual entry count disagrees with the manifest. This indicates ZIP-level corruption
			// or a bug in the chunked merger.
			if ( $zip_num_files !== (int) $archived ) {
				$counter_data['zip_num_files_vs_archived_diff'] = $zip_num_files - (int) $archived;
				$zip->close();
				return new WP_Error(
					'archive_zip_numfiles_mismatch',
					__( 'Archive is incomplete (ZIP entry count does not match manifest).', 'admin-site-enhancements' ),
					$counter_data
				);
			}
		} elseif ( $expected_file_count > 0 && (int) $zip->numFiles !== $expected_file_count ) {
			// Non-strict mode: retain legacy behavior of using ZipArchive::numFiles if requested.
			$zip->close();
			return new WP_Error( 'archive_incomplete', __( 'Archive is incomplete (file count mismatch).', 'admin-site-enhancements' ) );
		}

		$zip->close();

		return true;
	}

	/**
	 * Update archive manifest counters in-place.
	 *
	 * Writes archive completeness counters into manifest.json inside an existing ZIP.
	 * Used by the backup worker (normal completion) and by orphaned-backup recovery.
	 *
	 * @since 8.7.0
	 *
	 * @param string $archive_path Absolute path to the ZIP file.
	 * @param array  $counters     Counter values to store. Supported keys:
	 *                            - expected_file_count (int)
	 *                            - archived_file_count (int)
	 *                            - missing_file_count (int)
	 *                            - failed_additions_count (int)
	 *                            - skipped_lines_count (int) Lines that advanced the queue offset but produced no add/missing/failed.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function update_manifest_counters( $archive_path, $counters ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		if ( empty( $archive_path ) || ! file_exists( $archive_path ) ) {
			return new WP_Error( 'archive_not_found', __( 'Archive file not found.', 'admin-site-enhancements' ) );
		}

		if ( ! is_array( $counters ) ) {
			$counters = array();
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $archive_path );
		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive for manifest update (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		$manifest_index = $zip->locateName( 'manifest.json' );
		if ( false === $manifest_index ) {
			$zip->close();
			return new WP_Error(
				'manifest_missing',
				__( 'Archive is missing manifest.json. The backup was likely interrupted before the archive finished (timeout, process limit, or an incomplete ZipArchive close). Run a new baseline backup.', 'admin-site-enhancements' )
			);
		}

		$manifest_content = $zip->getFromIndex( $manifest_index );
		if ( false === $manifest_content ) {
			$zip->close();
			return new WP_Error( 'manifest_unreadable', __( 'Failed to read manifest.json from archive.', 'admin-site-enhancements' ) );
		}

		$manifest = json_decode( $manifest_content, true );
		if ( ! is_array( $manifest ) ) {
			$zip->close();
			return new WP_Error( 'manifest_invalid', __( 'Archive manifest.json is invalid.', 'admin-site-enhancements' ) );
		}

		$allowed_keys = array(
			'expected_file_count',
			'archived_file_count',
			'missing_file_count',
			'failed_additions_count',
			'skipped_lines_count',
		);
		foreach ( $allowed_keys as $key ) {
			if ( array_key_exists( $key, $counters ) ) {
				$manifest[ $key ] = (int) $counters[ $key ];
			}
		}

		$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT );
		if ( false === $manifest_json ) {
			$zip->close();
			return new WP_Error( 'manifest_encode_failed', __( 'Failed to encode updated manifest.json.', 'admin-site-enhancements' ) );
		}

		// Replace existing manifest.json entry.
		$zip->deleteName( 'manifest.json' );
		$added = $zip->addFromString( 'manifest.json', $manifest_json );

		if ( false === $added ) {
			$this->try_close_zip_archive( $zip, $archive_path, 'manifest' );
			return new WP_Error( 'manifest_write_failed', __( 'Failed to write updated manifest.json into archive.', 'admin-site-enhancements' ) );
		}

		$close_out = $this->try_close_zip_archive( $zip, $archive_path, 'manifest' );
		if ( ! $close_out['ok'] ) {
			return $this->build_zip_close_failed_error(
				$zip,
				'zip_close_failed',
				__( 'Failed to finalize the archive after updating manifest.json (ZipArchive::close() failed).', 'admin-site-enhancements' ),
				$archive_path,
				$close_out['pre_close_status'],
				array( 'close_context' => 'manifest' )
			);
		}

		return true;
	}

	/**
	 * Extract single file from archive
	 *
	 * @param string $archive_path Path to the archive file.
	 * @param string $file_name    Name of the file to extract.
	 * @param string $destination  Destination path.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function extract_file( $archive_path, $file_name, $destination, $passphrase = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		$zip = new ZipArchive();
		$result = $zip->open( $archive_path );

		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		if ( '' !== (string) $passphrase ) {
			$zip->setPassword( (string) $passphrase );
		}

		// Find file in archive
		$index = $zip->locateName( $file_name );
		if ( false === $index ) {
			$zip->close();
			return new WP_Error( 'file_not_found', __( 'File not found in archive.', 'admin-site-enhancements' ) );
		}

		// Get file contents
		$contents = $zip->getFromIndex( $index );
		if ( false === $contents ) {
			$zip->close();
			return new WP_Error( 'extract_failed', __( 'Failed to extract file.', 'admin-site-enhancements' ) );
		}

		$zip->close();

		// Write to destination
		// Initialize WP_Filesystem
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		// Ensure parent directory exists
		$parent_dir = dirname( $destination );
		if ( ! $wp_filesystem->is_dir( $parent_dir ) ) {
			wp_mkdir_p( $parent_dir );
		}

		if ( ! $wp_filesystem->put_contents( $destination, $contents, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'write_failed', __( 'Failed to write file.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Read manifest from archive without full extraction
	 *
	 * @param string $archive_path Path to the archive file.
	 * @return array|WP_Error Manifest data or WP_Error on failure.
	 */
	public function read_manifest( $archive_path, $passphrase = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_not_available', __( 'ZipArchive class is not available.', 'admin-site-enhancements' ) );
		}

		$zip = new ZipArchive();
		$result = $zip->open( $archive_path );

		if ( true !== $result ) {
			return new WP_Error( 'zip_open_failed', sprintf(
				/* translators: %d: ZipArchive error code */
				__( 'Failed to open archive (error code: %d).', 'admin-site-enhancements' ),
				$result
			) );
		}

		if ( '' !== (string) $passphrase ) {
			$zip->setPassword( (string) $passphrase );
		}

		$manifest_contents = $zip->getFromName( 'manifest.json' );
		$zip->close();

		if ( false === $manifest_contents ) {
			return new WP_Error( 'manifest_not_found', __( 'Manifest not found in archive.', 'admin-site-enhancements' ) );
		}

		$manifest = json_decode( $manifest_contents, true );
		if ( null === $manifest ) {
			return new WP_Error( 'invalid_manifest', __( 'Invalid manifest data.', 'admin-site-enhancements' ) );
		}

		return $manifest;
	}
}
