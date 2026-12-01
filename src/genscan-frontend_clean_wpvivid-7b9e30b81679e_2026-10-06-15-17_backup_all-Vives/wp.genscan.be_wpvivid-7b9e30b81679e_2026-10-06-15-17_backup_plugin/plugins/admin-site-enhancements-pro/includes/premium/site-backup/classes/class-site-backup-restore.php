<?php
/**
 * Site Backup Restore Engine Class
 *
 * Handles the core restore functionality.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Restore
 */
class ASENHA_Site_Backup_Restore {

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
	 * Cached backup directory path
	 *
	 * Stored at the start of restore to ensure consistent path
	 * even after database restore changes the options.
	 *
	 * @var string
	 */
	private $backup_dir = '';

	/**
	 * Path to temporary Freemius options file
	 *
	 * Used to preserve license data during database restore.
	 * Tracked as class property for cleanup in exception handler.
	 *
	 * @since 8.7.0
	 * @var string
	 */
	private $freemius_temp_file = '';

	/**
	 * Path to temporary backup logs preservation file.
	 *
	 * Used to preserve target-site operation logs during database restore.
	 *
	 * @since 8.8.2
	 * @var string
	 */
	private $backup_logs_temp_file = '';

	/**
	 * Current restore ID
	 *
	 * Stored as class property to allow progress callbacks to update state.
	 *
	 * @since 8.7.0
	 * @var string
	 */
	private $current_restore_id = '';

	/**
	 * Total size of extracted archive
	 *
	 * Tracked during extraction for completion summary.
	 *
	 * @since 8.7.0
	 * @var int
	 */
	private $extraction_total_size = 0;

	/**
	 * Restore worker lock handle.
	 *
	 * @since 8.7.0
	 * @var resource|null
	 */
	private $restore_lock_handle = null;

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
	 * Initialize restore hooks
	 */
	public function init() {
		// Reserved for future scheduled restore hooks
	}

	/**
	 * Get ASE plugin paths that should be preserved during file restore.
	 *
	 * @since 8.8.2
	 *
	 * @return string[] wp-content relative directory prefixes.
	 */
	private function get_ase_plugin_restore_exclusion_prefixes() {
		$prefixes = array(
			'plugins/admin-site-enhancements/',
			'plugins/admin-site-enhancements-pro/',
			'plugins/admin-site-enhancements-freemium/',
		);

		if ( defined( 'ASENHA_PATH' ) && defined( 'WP_CONTENT_DIR' ) ) {
			$plugin_dir     = wp_normalize_path( untrailingslashit( (string) ASENHA_PATH ) );
			$wp_content_dir = wp_normalize_path( untrailingslashit( (string) WP_CONTENT_DIR ) );

			if ( '' !== $plugin_dir && '' !== $wp_content_dir && 0 === strpos( $plugin_dir, $wp_content_dir . '/' ) ) {
				$relative_plugin_dir = ltrim( substr( $plugin_dir, strlen( $wp_content_dir ) ), '/' );
				$relative_plugin_dir = preg_replace( '#/+#', '/', $relative_plugin_dir );

				if ( '' !== $relative_plugin_dir && ! preg_match( '#(^|/)\.\.(?:/|$)#', $relative_plugin_dir ) ) {
					$prefixes[] = trailingslashit( $relative_plugin_dir );
				}
			}
		}

		$prefixes = array_filter( array_map( 'strval', $prefixes ) );
		$prefixes = array_map(
			function ( $prefix ) {
				$prefix = str_replace( '\\', '/', $prefix );
				$prefix = ltrim( $prefix, '/' );
				$prefix = preg_replace( '#/+#', '/', $prefix );
				return trailingslashit( $prefix );
			},
			$prefixes
		);

		return array_values( array_unique( $prefixes ) );
	}

	/**
	 * Remove plugin and theme directories that are not in the restored backup.
	 *
	 * Runs after the file delete queue. The queue skips hidden files, which leaves
	 * destination-only plugin folders behind. ASE plugin directories are preserved
	 * by the file handler, including the live plugin folder when its name differs.
	 *
	 * @since 9.1.3
	 *
	 * @param string $restored_map_path Serialized restored-files map path.
	 * @return true|WP_Error
	 */
	private function sweep_absent_plugin_and_theme_directories( $restored_map_path ) {
		$plugin_slugs = array();
		foreach ( $this->get_ase_plugin_restore_exclusion_prefixes() as $prefix ) {
			$prefix = trim( str_replace( '\\', '/', (string) $prefix ), '/' );
			if ( 0 !== strpos( $prefix, 'plugins/' ) ) {
				continue;
			}
			$slug = trim( substr( $prefix, strlen( 'plugins/' ) ), '/' );
			if ( '' === $slug || false !== strpos( $slug, '/' ) ) {
				continue;
			}
			$plugin_slugs[] = $slug;
		}

		return $this->file_handler->delete_absent_plugin_and_theme_directories(
			WP_CONTENT_DIR,
			$restored_map_path,
			array(
				'plugins' => $plugin_slugs,
			)
		);
	}

	/**
	 * Preserve the currently running ASE plugin during restore.
	 *
	 * Async restore chunks must keep using the installed restore implementation, especially
	 * when restoring archives produced by older ASE versions.
	 *
	 * @since 8.8.2
	 *
	 * @return void
	 */
	private function apply_ase_plugin_restore_exclusions() {
		$prefixes = $this->get_ase_plugin_restore_exclusion_prefixes();
		if ( empty( $prefixes ) ) {
			return;
		}

		if ( method_exists( $this->archive, 'add_wp_content_excluded_path_prefixes' ) ) {
			$this->archive->add_wp_content_excluded_path_prefixes( $prefixes );
		}

		if ( method_exists( $this->file_handler, 'add_excluded_wp_content_paths' ) ) {
			$this->file_handler->add_excluded_wp_content_paths( $prefixes );
		}
	}

	/**
	 * Capture enough archive metadata to restore its index entry after DB import.
	 *
	 * A database restore can roll ASE options back to a point before the selected
	 * archive was indexed. Keep this payload small and non-secret so it can live in
	 * the file-based restore state that survives the DB replacement.
	 *
	 * @since 8.8.2
	 *
	 * @param string $filename              Selected restore archive filename.
	 * @param string $source_location_id    Source location ID, or empty/local for local.
	 * @param string $source_location_label Source location label.
	 * @return array<string,mixed>
	 */
	private function capture_source_archive_preservation_context( $filename, $source_location_id, $source_location_label = '' ) {
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return array();
		}

		$source_location_id = sanitize_text_field( (string) $source_location_id );
		if ( '' === $source_location_id ) {
			$source_location_id = 'local';
		}

		$context = array(
			'filename'              => $filename,
			'source_location_id'    => $source_location_id,
			'source_location_label' => sanitize_text_field( (string) $source_location_label ),
			'size'                  => 0,
			'created_at'            => time(),
			'locations'             => array(),
			'artifacts'             => array( $filename ),
			'multipart_parts'       => array(),
			'meta'                  => array(),
			'has_local_source'      => ( 'local' === $source_location_id ),
		);

		if ( class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			$index      = new ASENHA_Site_Backup_Archives_Index();
			$by_backup  = $index->get_backups();
			$index_entry = ( isset( $by_backup[ $filename ] ) && is_array( $by_backup[ $filename ] ) ) ? $by_backup[ $filename ] : array();
			if ( ! empty( $index_entry ) ) {
				$context = $this->merge_archive_index_entry_into_preservation_context( $context, $index_entry );
			}
		}

		if ( empty( $context['locations'] ) ) {
			$context['locations'][ $source_location_id ] = true;
		}

		if ( ! empty( $context['locations']['local'] ) ) {
			$context['has_local_source'] = true;
		}

		$context = $this->enrich_preservation_context_from_local_artifact( $context, $this->backup_dir );

		return $this->sanitize_source_archive_preservation_context( $context );
	}

	/**
	 * Merge a recorded archives-index entry into a preservation context.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,mixed> $context Current context.
	 * @param array<string,mixed> $entry   Archives-index entry.
	 * @return array<string,mixed>
	 */
	private function merge_archive_index_entry_into_preservation_context( $context, $entry ) {
		$context = is_array( $context ) ? $context : array();
		$entry   = is_array( $entry ) ? $entry : array();

		if ( isset( $entry['size'] ) ) {
			$context['size'] = max( 0, (int) $entry['size'] );
		}
		if ( isset( $entry['created_at'] ) ) {
			$context['created_at'] = max( 0, (int) $entry['created_at'] );
		}
		if ( ! empty( $entry['locations'] ) && is_array( $entry['locations'] ) ) {
			$context['locations'] = $entry['locations'];
		}
		if ( ! empty( $entry['artifacts'] ) && is_array( $entry['artifacts'] ) ) {
			$context['artifacts'] = $entry['artifacts'];
		}
		if ( ! empty( $entry['multipart_parts'] ) && is_array( $entry['multipart_parts'] ) ) {
			$context['multipart_parts'] = $entry['multipart_parts'];
		}

		$context['meta'] = $this->get_archive_preservation_meta_from_entry( $entry );

		return $context;
	}

	/**
	 * Extract archives-index metadata that should survive re-recording.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,mixed> $entry Archives-index entry.
	 * @return array<string,mixed>
	 */
	private function get_archive_preservation_meta_from_entry( $entry ) {
		$entry = is_array( $entry ) ? $entry : array();
		$meta  = array();

		$string_fields = array(
			'backup_method',
			'chain_id',
			'base_filename',
			'parent_filename',
			'template_id',
			'policy_id',
			'policy_title',
			'template_scope_hash',
			'backup_id',
			'wp_content_snapshot',
			'archive_encryption_algo',
		);
		foreach ( $string_fields as $field ) {
			if ( ! isset( $entry[ $field ] ) ) {
				continue;
			}

			if ( in_array( $field, array( 'base_filename', 'parent_filename', 'wp_content_snapshot' ), true ) ) {
				$value = $this->helper->sanitize_backup_filename_basename( (string) $entry[ $field ] );
			} elseif ( in_array( $field, array( 'backup_method', 'archive_encryption_algo' ), true ) ) {
				$value = sanitize_key( (string) $entry[ $field ] );
			} else {
				$value = sanitize_text_field( (string) $entry[ $field ] );
			}

			if ( '' !== $value ) {
				$meta[ $field ] = $value;
			}
		}

		if ( array_key_exists( 'sequence', $entry ) ) {
			$meta['sequence'] = max( 0, (int) $entry['sequence'] );
		}
		if ( array_key_exists( 'archive_encryption_enabled', $entry ) ) {
			$meta['archive_encryption_enabled'] = ! empty( $entry['archive_encryption_enabled'] );
		}
		if ( array_key_exists( 'archive_passphrase_required', $entry ) ) {
			$meta['archive_passphrase_required'] = ! empty( $entry['archive_passphrase_required'] );
		}

		return $meta;
	}

	/**
	 * Enrich preservation context by inspecting a local artifact, when available.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,mixed> $context    Current context.
	 * @param string              $backup_dir Backup directory to inspect.
	 * @return array<string,mixed>
	 */
	private function enrich_preservation_context_from_local_artifact( $context, $backup_dir ) {
		$context    = is_array( $context ) ? $context : array();
		$backup_dir = (string) $backup_dir;
		$filename   = isset( $context['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $context['filename'] ) : '';

		if ( '' === $filename || '' === $backup_dir || ! is_dir( $backup_dir ) ) {
			return $context;
		}

		$path = trailingslashit( $backup_dir ) . $filename;
		if ( ! file_exists( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return $context;
		}

		$context['size'] = max( (int) ( isset( $context['size'] ) ? $context['size'] : 0 ), (int) filesize( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filesize
		if ( empty( $context['created_at'] ) ) {
			$context['created_at'] = (int) filemtime( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filemtime
		}
		$context['artifacts'] = array( $filename );

		$meta_suffix = '.parts.json';
		if ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
			$multipart = new ASENHA_Site_Backup_Multipart();
			$meta      = $multipart->read_meta_file( $path );
			if ( is_array( $meta ) ) {
				$context['size'] = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : (int) $context['size'];
				$context['meta'] = array_merge(
					isset( $context['meta'] ) && is_array( $context['meta'] ) ? $context['meta'] : array(),
					$this->get_archive_preservation_meta_from_entry( $meta )
				);

				$parts = isset( $meta['parts'] ) && is_array( $meta['parts'] ) ? $meta['parts'] : array();
				$context['multipart_parts'] = array();
				foreach ( $parts as $part ) {
					if ( ! is_array( $part ) || empty( $part['name'] ) ) {
						continue;
					}

					$part_name = $this->helper->sanitize_backup_filename_basename( (string) $part['name'] );
					$part_idx  = isset( $part['index'] ) ? max( 0, (int) $part['index'] ) : 0;
					$part_size = isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
					if ( '' === $part_name || $part_idx <= 0 ) {
						continue;
					}

					$context['artifacts'][]       = $part_name;
					$context['multipart_parts'][] = array(
						'index' => $part_idx,
						'name'  => $part_name,
						'size'  => $part_size,
					);
				}
			}
		}

		return $context;
	}

	/**
	 * Sanitize source archive preservation state.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,mixed> $context Raw context.
	 * @return array<string,mixed>
	 */
	private function sanitize_source_archive_preservation_context( $context ) {
		$context  = is_array( $context ) ? $context : array();
		$filename = isset( $context['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $context['filename'] ) : '';
		if ( '' === $filename ) {
			return array();
		}

		$source_location_id = isset( $context['source_location_id'] ) ? sanitize_text_field( (string) $context['source_location_id'] ) : 'local';
		if ( '' === $source_location_id ) {
			$source_location_id = 'local';
		}

		$locations = array();
		if ( ! empty( $context['locations'] ) && is_array( $context['locations'] ) ) {
			foreach ( $context['locations'] as $location_id => $present ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' !== $location_id && ! empty( $present ) ) {
					$locations[ $location_id ] = true;
				}
			}
		}
		if ( empty( $locations ) ) {
			$locations[ $source_location_id ] = true;
		}

		$artifacts = array();
		if ( ! empty( $context['artifacts'] ) && is_array( $context['artifacts'] ) ) {
			foreach ( $context['artifacts'] as $artifact ) {
				$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
				if ( '' !== $artifact ) {
					$artifacts[] = $artifact;
				}
			}
		}
		$artifacts[] = $filename;
		$artifacts   = array_values( array_unique( array_filter( $artifacts ) ) );

		$multipart_parts = array();
		if ( ! empty( $context['multipart_parts'] ) && is_array( $context['multipart_parts'] ) ) {
			foreach ( $context['multipart_parts'] as $part ) {
				if ( ! is_array( $part ) || empty( $part['name'] ) ) {
					continue;
				}
				$part_name = $this->helper->sanitize_backup_filename_basename( (string) $part['name'] );
				$part_idx  = isset( $part['index'] ) ? max( 0, (int) $part['index'] ) : 0;
				$part_size = isset( $part['size'] ) ? max( 0, (int) $part['size'] ) : 0;
				if ( '' === $part_name || $part_idx <= 0 ) {
					continue;
				}
				$multipart_parts[] = array(
					'index' => $part_idx,
					'name'  => $part_name,
					'size'  => $part_size,
				);
			}
		}

		if ( ! empty( $multipart_parts ) ) {
			usort(
				$multipart_parts,
				function ( $a, $b ) {
					$ai = isset( $a['index'] ) ? (int) $a['index'] : 0;
					$bi = isset( $b['index'] ) ? (int) $b['index'] : 0;
					return $ai - $bi;
				}
			);
		}

		$meta = isset( $context['meta'] ) && is_array( $context['meta'] ) ? $this->get_archive_preservation_meta_from_entry( $context['meta'] ) : array();

		return array(
			'filename'              => $filename,
			'source_location_id'    => $source_location_id,
			'source_location_label' => isset( $context['source_location_label'] ) ? sanitize_text_field( (string) $context['source_location_label'] ) : '',
			'size'                  => isset( $context['size'] ) ? max( 0, (int) $context['size'] ) : 0,
			'created_at'            => isset( $context['created_at'] ) ? max( 0, (int) $context['created_at'] ) : time(),
			'locations'             => $locations,
			'artifacts'             => $artifacts,
			'multipart_parts'       => $multipart_parts,
			'meta'                  => $meta,
			'has_local_source'      => ! empty( $context['has_local_source'] ) || ! empty( $locations['local'] ),
		);
	}

	/**
	 * Capture archive index and referenced remote location records before DB restore.
	 *
	 * @since 8.8.2
	 *
	 * @return array<string,mixed>
	 */
	private function capture_archives_index_preservation_context() {
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return array();
		}

		$index   = new ASENHA_Site_Backup_Archives_Index();
		$backups = $index->get_backups();
		if ( empty( $backups ) || ! is_array( $backups ) ) {
			return array();
		}

		$archive_contexts = array();
		$remote_ids       = array();

		foreach ( $backups as $key => $entry ) {
			if ( ! is_string( $key ) || '' === $key || ! is_array( $entry ) ) {
				continue;
			}

			$filename = isset( $entry['filename'] )
				? $this->helper->sanitize_backup_filename_basename( (string) $entry['filename'] )
				: $this->helper->sanitize_backup_filename_basename( (string) $key );
			if ( '' === $filename ) {
				continue;
			}

			$context = array(
				'filename'              => $filename,
				'source_location_id'    => 'local',
				'source_location_label' => '',
				'size'                  => 0,
				'created_at'            => time(),
				'locations'             => array(),
				'artifacts'             => array( $filename ),
				'multipart_parts'       => array(),
				'meta'                  => array(),
				'has_local_source'      => false,
			);
			$context = $this->merge_archive_index_entry_into_preservation_context( $context, $entry );
			$context = $this->sanitize_source_archive_preservation_context( $context );
			if ( empty( $context ) ) {
				continue;
			}

			$locations = isset( $context['locations'] ) && is_array( $context['locations'] ) ? $context['locations'] : array();
			foreach ( array_keys( $locations ) as $location_id ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' !== $location_id && 'local' !== $location_id ) {
					$remote_ids[ $location_id ] = true;
				}
			}

			$archive_contexts[ $filename ] = $context;
		}

		if ( empty( $archive_contexts ) ) {
			return array();
		}

		return array(
			'version'          => 1,
			'captured_at'      => time(),
			'archives'         => $archive_contexts,
			'remote_locations' => $this->capture_referenced_remote_location_records( array_keys( $remote_ids ) ),
		);
	}

	/**
	 * Capture stored-form remote locations referenced by preserved archive entries.
	 *
	 * @since 8.8.2
	 *
	 * @param string[] $remote_ids Remote location IDs.
	 * @return array<string,array>
	 */
	private function capture_referenced_remote_location_records( $remote_ids ) {
		$remote_ids = is_array( $remote_ids ) ? $remote_ids : array();
		if ( empty( $remote_ids ) || ! class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			return array();
		}

		$wanted = array();
		foreach ( $remote_ids as $remote_id ) {
			$remote_id = sanitize_text_field( (string) $remote_id );
			if ( '' !== $remote_id ) {
				$wanted[ $remote_id ] = true;
			}
		}
		if ( empty( $wanted ) ) {
			return array();
		}

		$locations_store = new ASENHA_Site_Backup_Locations();
		$locations       = $locations_store->get_locations();
		$remotes         = isset( $locations['remotes'] ) && is_array( $locations['remotes'] ) ? $locations['remotes'] : array();
		$captured        = array();

		foreach ( $remotes as $remote ) {
			if ( ! is_array( $remote ) || empty( $remote['id'] ) ) {
				continue;
			}

			$remote_id = sanitize_text_field( (string) $remote['id'] );
			if ( '' === $remote_id || empty( $wanted[ $remote_id ] ) ) {
				continue;
			}

			// Stored form only: encrypted payloads stay encrypted; plaintext secrets are never added.
			$captured[ $remote_id ] = $remote;
		}

		return $captured;
	}

	/**
	 * Sanitize a preserved full archives-index payload from restore state.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,mixed> $context Raw context.
	 * @return array<string,mixed>
	 */
	private function sanitize_archives_index_preservation_context( $context ) {
		$context = is_array( $context ) ? $context : array();
		if ( empty( $context['archives'] ) || ! is_array( $context['archives'] ) ) {
			return array();
		}

		$archives = array();
		foreach ( $context['archives'] as $filename => $archive_context ) {
			if ( ! is_array( $archive_context ) ) {
				continue;
			}
			$sanitized = $this->sanitize_source_archive_preservation_context( $archive_context );
			if ( empty( $sanitized ) || empty( $sanitized['filename'] ) ) {
				continue;
			}
			$archives[ (string) $sanitized['filename'] ] = $sanitized;
		}

		if ( empty( $archives ) ) {
			return array();
		}

		$remote_locations = array();
		if ( ! empty( $context['remote_locations'] ) && is_array( $context['remote_locations'] ) ) {
			foreach ( $context['remote_locations'] as $remote_id => $remote ) {
				$remote_id = sanitize_text_field( (string) $remote_id );
				if ( '' === $remote_id || ! is_array( $remote ) ) {
					continue;
				}
				$remote_locations[ $remote_id ] = $remote;
			}
		}

		return array(
			'version'          => 1,
			'captured_at'      => isset( $context['captured_at'] ) ? max( 0, (int) $context['captured_at'] ) : time(),
			'archives'         => $archives,
			'remote_locations' => $remote_locations,
		);
	}

	/**
	 * Process restore
	 *
	 * @param string $restore_id Restore ID.
	 * @param string $filename   Backup filename.
	 * @param array  $components Components to restore.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function process_restore( $restore_id, $filename, $components, $allow_spawn = true ) {
		// Prefer the original operation directory once mapped. Database restore can
		// change backup_hash, so remapping later chunks to get_backup_directory()
		// can hide the private state that contains preservation snapshots.
		$mapped_backup_dir = $this->helper->get_restore_dir_mapping( $restore_id );
		if ( false !== $mapped_backup_dir && is_string( $mapped_backup_dir ) && '' !== $mapped_backup_dir && is_dir( $mapped_backup_dir ) ) {
			$this->backup_dir = $mapped_backup_dir;
		} else {
			$this->backup_dir = $this->helper->get_backup_directory();
			$this->helper->save_restore_dir_mapping( $restore_id, $this->backup_dir );
		}

		// Prevent concurrent restore workers for the same restore_id.
		// This matters once we start chunking file restore and re-spawning loopback requests.
		// Note: We *release* the lock before spawning the next chunk to avoid a race where
		// the new request starts while this request still holds the lock and exits early,
		// causing the restore to stall at the first chunk.
		if ( ! $this->acquire_restore_lock( $restore_id ) ) {
			// Another worker is already running; exit quietly.
			return true;
		}

		// Get restore state (state-file-first).
		// The state file persists through database restore and is the most reliable source.
		$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		if ( false === $state ) {
			$state = $this->helper->find_restore_state_file( $restore_id );
		}
		if ( false === $state ) {
			$state = get_transient( 'asenha_restore_state_' . $restore_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			return new WP_Error( 'restore_not_found', __( 'Restore not found.', 'admin-site-enhancements' ) );
		}

		$archive_passphrase_required = ! empty( $state['archive_passphrase_required'] ) || ! empty( $state['archive_encryption_enabled'] );
		$archive_passphrase          = '';
		if ( $archive_passphrase_required ) {
			$archive_passphrase = $this->helper->get_operation_secret( $restore_id, $this->backup_dir );
			if ( false === $archive_passphrase || '' === $archive_passphrase ) {
				return new WP_Error( 'archive_passphrase_required', __( 'Archive passphrase is required to restore this backup.', 'admin-site-enhancements' ) );
			}
		}

		$failure_diagnostics = array();

		try {
			// Store restore_id for progress callbacks (needed for extraction callback)
			$this->current_restore_id = $restore_id;

			$this->apply_ase_plugin_restore_exclusions();

			// Update state to running
			$this->update_state( $restore_id, array(
				'status'       => 'running',
				'current_step' => 'preparing',
				'message'      => __( 'Preparing restore', 'admin-site-enhancements' ),
				'progress'     => 5,
			) );

			$source_location_id    = isset( $state['source_location_id'] ) ? sanitize_text_field( (string) $state['source_location_id'] ) : '';
			$source_location_label = isset( $state['source_location_label'] ) ? sanitize_text_field( (string) $state['source_location_label'] ) : '';
			$is_remote_source      = ( '' !== $source_location_id && 'local' !== $source_location_id );

			$archives_index_preservation = array();
			if ( ! empty( $state['archives_index_preservation'] ) && is_array( $state['archives_index_preservation'] ) ) {
				$archives_index_preservation = $this->sanitize_archives_index_preservation_context( $state['archives_index_preservation'] );
			}
			if ( empty( $archives_index_preservation ) ) {
				$archives_index_preservation = $this->capture_archives_index_preservation_context();
			}
			if ( ! empty( $archives_index_preservation ) ) {
				$this->update_private_restore_state_file( $restore_id, array(
					'archives_index_preservation' => $archives_index_preservation,
				) );
				$state['archives_index_preservation'] = $archives_index_preservation;
			}

			$source_archive_preservation = array();
			if ( ! empty( $state['source_archive_preservation'] ) && is_array( $state['source_archive_preservation'] ) ) {
				$source_archive_preservation = $this->sanitize_source_archive_preservation_context( $state['source_archive_preservation'] );
			}
			if ( empty( $source_archive_preservation ) ) {
				$source_archive_preservation = $this->capture_source_archive_preservation_context( $filename, $source_location_id, $source_location_label );
			}
			if ( ! empty( $source_archive_preservation ) ) {
				$this->update_state( $restore_id, array(
					'source_archive_preservation' => $source_archive_preservation,
				) );
				$state['source_archive_preservation'] = $source_archive_preservation;
			}

			$temp_dir = $this->backup_dir . '/restore_' . $restore_id;
			wp_mkdir_p( $temp_dir );

			$backup_path = $this->backup_dir . '/' . $filename;

			// Remote source preflight: download the archive (or meta+parts) into the restore temp dir,
			// and restore from that local working copy. This enables restoring remote-only backups.
			if ( $is_remote_source ) {
				if ( ! class_exists( 'ASENHA_Site_Backup_Locations' ) || ! class_exists( 'ASENHA_Site_Backup_Remote_Retriever' ) ) {
					throw new Exception( __( 'Remote locations are not available.', 'admin-site-enhancements' ) );
				}

				$locations_store = new ASENHA_Site_Backup_Locations();
				$remote          = $locations_store->get_remote_location( $source_location_id );
				if ( is_array( $remote ) && '' === $source_location_label ) {
					$rtitle = isset( $remote['title'] ) ? (string) $remote['title'] : '';
					$source_location_label = $this->helper->format_remote_location_label(
						isset( $remote['type'] ) ? (string) $remote['type'] : 'sftp',
						$rtitle
					);
				}
				if ( '' === $source_location_label ) {
					$source_location_label = $this->helper->format_remote_location_label(
						'remote',
						__( 'Remote location', 'admin-site-enhancements' )
					);
				}

				$meta_suffix       = '.parts.json';
				$is_multipart_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );

				if ( ! $is_multipart_meta ) {
					$download_path = $temp_dir . '/' . $filename;
					$done          = $this->retrieve_remote_restore_artifact(
						$restore_id,
						$state,
						$source_location_id,
						$source_location_label,
						$filename,
						$download_path,
						'remote_retrieve_offset',
						10,
						25,
						0,
						array(
							'temp_dir' => $temp_dir,
						),
						$allow_spawn,
						$filename,
						$components
					);
					if ( ! $done ) {
						return true;
					}

					$backup_path = $download_path;
				} else {
					// Multipart remote: download meta + all parts to temp_dir so we can assemble locally.
					if ( ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
						throw new Exception( __( 'Multipart support is not available.', 'admin-site-enhancements' ) );
					}

					$meta_local_path  = $temp_dir . '/' . $filename;
					$meta_done        = $this->retrieve_remote_restore_artifact(
						$restore_id,
						$state,
						$source_location_id,
						$source_location_label,
						$filename,
						$meta_local_path,
						'remote_meta_offset',
						10,
						25,
						0,
						array(
							'temp_dir' => $temp_dir,
						),
						$allow_spawn,
						$filename,
						$components
					);
					if ( ! $meta_done ) {
						return true;
					}

					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta      = $multipart->read_meta_file( $meta_local_path );
					if ( is_wp_error( $meta ) ) {
						throw new Exception( $meta->get_error_message() );
					}
					if ( empty( $meta['parts'] ) || ! is_array( $meta['parts'] ) ) {
						throw new Exception( __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
					}

					$meta_expected_size = file_exists( $meta_local_path ) ? (int) filesize( $meta_local_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$total_bytes      = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : 0;
					$total_files_bytes = $meta_expected_size + $total_bytes;
					if ( $total_files_bytes <= 0 ) {
						$total_files_bytes = $meta_expected_size;
					}

					$part_index  = isset( $state['remote_part_index'] ) ? max( 0, (int) $state['remote_part_index'] ) : 0;
					$part_offset = isset( $state['remote_part_offset'] ) ? max( 0, (int) $state['remote_part_offset'] ) : 0;
					$parts       = array_values( $meta['parts'] );
					$part_count  = count( $parts );

					if ( $part_index < $part_count ) {
						$p = isset( $parts[ $part_index ] ) && is_array( $parts[ $part_index ] ) ? $parts[ $part_index ] : array();
						$part_name = isset( $p['name'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $p['name'] ) : '';
						if ( '' === $part_name ) {
							throw new Exception( __( 'Invalid multipart part name.', 'admin-site-enhancements' ) );
						}

						$expected_part_bytes = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
						$local_part_path  = $temp_dir . '/' . $part_name;

						if ( file_exists( $local_part_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							$local_part_size = (int) filesize( $local_part_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							if ( $local_part_size > 0 && ( $expected_part_bytes <= 0 || $local_part_size < $expected_part_bytes ) ) {
								$part_offset = max( $part_offset, $local_part_size );
							}
						}

						// Compute bytes completed for parts before current part.
						$completed_parts_bytes = 0;
						for ( $i = 0; $i < $part_index; $i++ ) {
							if ( isset( $parts[ $i ] ) && is_array( $parts[ $i ] ) && isset( $parts[ $i ]['size'] ) ) {
								$completed_parts_bytes += max( 0, (int) $parts[ $i ]['size'] );
							}
						}
						$bytes_current = $meta_expected_size + $completed_parts_bytes + $part_offset;

						$progress = 10;
						if ( $total_files_bytes > 0 ) {
							$progress = 10 + ( ( $bytes_current / max( $total_files_bytes, 1 ) ) * 15 );
						}
						$part_done = $this->retrieve_remote_restore_artifact(
							$restore_id,
							$state,
							$source_location_id,
							$source_location_label,
							$part_name,
							$local_part_path,
							'remote_part_offset',
							10,
							25,
							$expected_part_bytes,
							array(
								'remote_part_index' => $part_index,
								'temp_dir'          => $temp_dir,
							),
							$allow_spawn,
							$filename,
							$components,
							$meta_expected_size + $completed_parts_bytes,
							$total_files_bytes
						);
						$part_offset = $this->get_local_file_size( $local_part_path );

						$next_part_index = $part_index;
						$next_part_offset = $part_offset;
						if ( $part_done ) {
							$next_part_index++;
							$next_part_offset = 0;
						}

						// Recompute current bytes after the chunk.
						$completed_parts_bytes = 0;
						for ( $i = 0; $i < $next_part_index; $i++ ) {
							if ( isset( $parts[ $i ] ) && is_array( $parts[ $i ] ) && isset( $parts[ $i ]['size'] ) ) {
								$completed_parts_bytes += max( 0, (int) $parts[ $i ]['size'] );
							}
						}
						$bytes_current = $meta_expected_size + $completed_parts_bytes + $next_part_offset;

						$this->update_state( $restore_id, array(
							'remote_part_index'  => $next_part_index,
							'remote_part_offset' => $next_part_offset,
							'sub_progress' => array(
								'label'          => ( $part_done && $next_part_index >= $part_count ) ? 'done' : 'downloading',
								'current'        => $bytes_current,
								'total'          => $total_files_bytes,
								'location_label' => $source_location_label,
							),
						) );

						if ( ! ( $part_done && $next_part_index >= $part_count ) ) {
							if ( $part_done && $allow_spawn ) {
								$this->release_restore_lock();
								$this->helper->spawn_restore_request( $restore_id, $filename, $components );
							}
							return true;
						}

						// All parts downloaded; proceed to assembly below using meta+parts in temp_dir.
						$backup_path = $meta_local_path;
					} else {
						// All parts already downloaded; proceed to assembly below.
						$backup_path = $meta_local_path;
					}
				}
			}

			// Verify backup file exists (local or retrieved remote working copy).
			if ( ! file_exists( $backup_path ) ) {
				throw new Exception( __( 'Backup file not found.', 'admin-site-enhancements' ) );
			}

			// Multipart preflight: if the selected "filename" is a multipart metadata file,
			// assemble the referenced parts into a temporary ZIP inside the restore temp dir.
			$meta_suffix       = '.parts.json';
			$is_multipart_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );
			if ( $is_multipart_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$parts_dir = $is_remote_source ? $temp_dir : $this->backup_dir;
				$assembled_zip_path = isset( $state['multipart_assembled_zip_path'] ) && is_string( $state['multipart_assembled_zip_path'] )
					? (string) $state['multipart_assembled_zip_path']
					: ( $temp_dir . '/assembled_' . sanitize_file_name( $restore_id ) . '.zip' );
				$assemble_offset = isset( $state['multipart_assemble_offset'] ) ? (int) $state['multipart_assemble_offset'] : 0;
				$assemble_done   = ! empty( $state['multipart_assemble_done'] ) && file_exists( $assembled_zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

				if ( ! $assemble_done ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta      = $multipart->read_meta_file( $backup_path );
					if ( is_wp_error( $meta ) ) {
						throw new Exception( $meta->get_error_message() );
					}

					$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
					// Update state for resume + UI.
					$progress = 10;
					if ( $is_remote_source && $total_bytes > 0 ) {
						$progress = 10 + ( ( $assemble_offset / max( $total_bytes, 1 ) ) * 15 );
					}
					$this->update_state( $restore_id, array(
						'current_step' => $is_remote_source ? 'retrieving' : 'extracting',
						'message'      => $is_remote_source ? __( 'Retrieving archive', 'admin-site-enhancements' ) : __( 'Assembling archive', 'admin-site-enhancements' ),
						'progress'     => (int) $progress,
						'multipart_meta_filename'     => $filename,
						'multipart_assembled_zip_path'=> $assembled_zip_path,
						'multipart_assemble_offset'   => $assemble_offset,
						'sub_progress' => array(
							'label'   => 'assembling',
							'current' => $assemble_offset,
							'total'   => $total_bytes,
							'location_label' => $is_remote_source ? $source_location_label : '',
						),
						'temp_dir' => $temp_dir,
					) );

					$time_budget_seconds = 20;
					$byte_budget         = 16 * 1024 * 1024; // 16MB.
					$res = $multipart->assemble_to_zip_chunked(
						$meta,
						$parts_dir,
						$assembled_zip_path,
						$assemble_offset,
						$time_budget_seconds,
						$byte_budget
					);
					if ( is_wp_error( $res ) ) {
						throw new Exception( $res->get_error_message() );
					}

					$assemble_offset = isset( $res['next_offset'] ) ? (int) $res['next_offset'] : $assemble_offset;
					$assemble_done   = ! empty( $res['done'] );

					$this->update_state( $restore_id, array(
						'multipart_assemble_offset' => $assemble_offset,
						'multipart_assemble_done'   => $assemble_done,
						'sub_progress' => array(
							'label'   => 'assembling',
							'current' => $assemble_offset,
							'total'   => $total_bytes,
							'location_label' => $is_remote_source ? $source_location_label : '',
						),
					) );

					if ( ! $assemble_done ) {
						if ( $allow_spawn ) {
							$this->release_restore_lock();
							$this->helper->spawn_restore_request( $restore_id, $filename, $components );
						}
						return true;
					}

					// Remote multipart: mark the retrieving checkpoint done before moving on.
					if ( $is_remote_source ) {
						$this->update_state( $restore_id, array(
							'current_step' => 'retrieving',
							'message'      => __( 'Retrieving archive', 'admin-site-enhancements' ),
							'progress'     => 25,
							'sub_progress' => array(
								'label'          => 'done',
								'done_summary'   => __( 'Done', 'admin-site-enhancements' ),
								'location_label' => $source_location_label,
							),
							'completed_stats' => array(
								'retrieving' => array(
									'label'          => 'done',
									'current'        => $total_bytes,
									'total'          => $total_bytes,
									'location_label' => $source_location_label,
									'done_summary'   => __( 'Done', 'admin-site-enhancements' ),
								),
							),
						) );
					}
				}

				// Use the assembled zip for all subsequent restore operations.
				$backup_path = $assembled_zip_path;
			}

			// Determine which components to restore.
			$restore_database = in_array( 'all', $components, true ) || in_array( 'database', $components, true );
			$restore_files    = in_array( 'all', $components, true ) || in_array( 'files', $components, true );

		// If we've already extracted the control files (manifest/database), skip extraction.
		$manifest_file = $temp_dir . '/manifest.json';

		// When re-extracting control files after an incremental collapse, skip sub-progress
		// updates to preserve the meaningful collapse done_summary already in state.
		$is_post_collapse = ! empty( $state['collapse_done'] );

		if ( ! file_exists( $manifest_file ) ) {
		// Extract only control files to temp directory (fast). We do NOT bulk-extract wp-content,
		// since files are restored by chunked direct extraction into WP_CONTENT_DIR.
		if ( ! $is_post_collapse ) {
			$extract_updates = array(
				'current_step' => $is_remote_source ? 'retrieving' : 'extracting',
				'message'      => $is_remote_source ? __( 'Retrieving archive', 'admin-site-enhancements' ) : __( 'Preparing restore', 'admin-site-enhancements' ),
				'progress'     => $is_remote_source ? 25 : 15,
				'temp_dir'     => $temp_dir,
			);
			if ( ! $is_remote_source ) {
				$extract_updates['sub_progress'] = array(
					'label'          => 'extracting_control',
					'encrypted'      => $archive_passphrase_required,
					'extracted_size' => 0,
					'total_size'     => 0,
				);
			}
			$this->update_state( $restore_id, $extract_updates );
		}

		$entries = array( 'manifest.json' );
		if ( $restore_database ) {
			$entries[] = 'database.sql';
		}

		$result = $this->archive->extract_entries( $backup_path, $temp_dir, $entries, $archive_passphrase );
		if ( is_wp_error( $result ) ) {
			throw new Exception( $result->get_error_message() );
		}

		// Update state with extraction complete (control files ready).
		// For remote restores, keep "Retrieving archive" summary visible until we enter the files step.
		if ( ! $is_remote_source && ! $is_post_collapse ) {
			// Build a meaningful done_summary based on what preparation steps occurred.
			$prep_done_summary = __( 'Done', 'admin-site-enhancements' );
			if ( $is_multipart_meta ) {
				$assembled_size = file_exists( $backup_path ) ? (int) filesize( $backup_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $assembled_size > 0 ) {
					$prep_done_summary = sprintf(
						/* translators: %s: total assembled archive size. */
						__( 'Assembled %s archive', 'admin-site-enhancements' ),
						size_format( $assembled_size, 2 )
					);
				}
			}

			$this->update_state( $restore_id, array(
				'progress'     => 25,
				'sub_progress' => array(
					'label'        => 'done',
					'done_summary' => $prep_done_summary,
					'total_size'   => 0,
				),
			) );
		}
		}
			// If manifest exists (resume) but database restore is requested, ensure database.sql exists.
			if ( $restore_database && ! file_exists( $temp_dir . '/database.sql' ) ) {
				$result = $this->archive->extract_entries( $backup_path, $temp_dir, array( 'database.sql' ), $archive_passphrase );
				if ( is_wp_error( $result ) ) {
					throw new Exception( $result->get_error_message() );
				}
			}

			// Read manifest
			if ( ! file_exists( $manifest_file ) ) {
				throw new Exception( __( 'Invalid backup: manifest not found.', 'admin-site-enhancements' ) );
			}

			$manifest = json_decode( file_get_contents( $manifest_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! $manifest ) {
				throw new Exception( __( 'Invalid backup: could not read manifest.', 'admin-site-enhancements' ) );
			}

			$manifest_site_check = $this->helper->validate_backup_manifest_matches_current_site( $manifest );
			if ( is_wp_error( $manifest_site_check ) ) {
				throw new Exception( $manifest_site_check->get_error_message() );
			}

			// Incremental recovery point: collapse chain to a full ZIP before continuing restore.
			$backup_method = isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : 'baseline';
			if ( 'incremental' === $backup_method ) {
				$collapsed_filename = 'collapsed_restore_' . sanitize_file_name( (string) $restore_id ) . '.zip';
				$collapsed_path     = trailingslashit( $this->backup_dir ) . $collapsed_filename;

				// If collapse already completed (resume), continue using the collapsed package.
				$collapse_done = ( is_array( $state ) && ! empty( $state['collapse_done'] ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $collapse_done && file_exists( $collapsed_path ) ) {
					$this->update_state( $restore_id, array(
						'filename'      => $collapsed_filename,
						'collapse_done' => true,
					) );

					// Ensure we continue from the collapsed archive (local) in the next chunk.
					if ( file_exists( $manifest_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $manifest_file );
					}
					if ( file_exists( $temp_dir . '/database.sql' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $temp_dir . '/database.sql' );
					}

					if ( $allow_spawn ) {
						$this->release_restore_lock();
						$this->helper->spawn_restore_request( $restore_id, $collapsed_filename, $components );
					}

					// Clean up collapse artifacts that may still exist from the just-completed collapse.
					// Runs after spawn so that the next chunk is dispatched even if cleanup is slow.
					$cleanup_staging = isset( $state['collapse_staging_dir'] ) ? (string) $state['collapse_staging_dir'] : ( $temp_dir . '/collapse_staging' );
					if ( is_dir( $cleanup_staging ) ) {
						$this->file_handler->delete_directory( $cleanup_staging );
					}

					$cleanup_queue = isset( $state['collapse_archive_queue_path'] ) ? (string) $state['collapse_archive_queue_path'] : ( $temp_dir . '/collapse_queue.jsonl' );
					if ( file_exists( $cleanup_queue ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $cleanup_queue );
					}

					$cleanup_assembled = ( isset( $state['collapse_assembled_zips'] ) && is_array( $state['collapse_assembled_zips'] ) ) ? $state['collapse_assembled_zips'] : array();
					foreach ( $cleanup_assembled as $cleanup_zip_file ) {
						if ( is_string( $cleanup_zip_file ) && 0 === strpos( $cleanup_zip_file, $temp_dir ) && file_exists( $cleanup_zip_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							wp_delete_file( $cleanup_zip_file );
						}
					}

					if ( ! empty( $state['multipart_assembled_zip_path'] ) && is_string( $state['multipart_assembled_zip_path'] ) ) {
						$cleanup_baseline_zip = (string) $state['multipart_assembled_zip_path'];
						if ( 0 === strpos( $cleanup_baseline_zip, $temp_dir ) && file_exists( $cleanup_baseline_zip ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							wp_delete_file( $cleanup_baseline_zip );
						}
					}

					$cleanup_glob = glob( $temp_dir . '/collapse_deleted_*' );
					if ( is_array( $cleanup_glob ) ) {
						foreach ( $cleanup_glob as $cleanup_del_dir ) {
							if ( is_dir( $cleanup_del_dir ) ) {
								$this->file_handler->delete_directory( $cleanup_del_dir );
							}
						}
					}

					return true;
				}

				$base_filename = isset( $manifest['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '';
				$target_seq    = isset( $manifest['sequence'] ) ? max( 0, (int) $manifest['sequence'] ) : 0;
				$template_scope_hash = isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '';
				$manifest_type  = isset( $manifest['backup_type'] ) ? sanitize_key( (string) $manifest['backup_type'] ) : '';

				if ( '' === $base_filename || $target_seq <= 0 || '' === $template_scope_hash || ! in_array( $manifest_type, array( 'full', 'files' ), true ) ) {
					throw new Exception( __( 'Invalid incremental backup metadata. Please run a new baseline backup and try again.', 'admin-site-enhancements' ) );
				}

				if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
					throw new Exception( __( 'Archives index is not available for incremental restore.', 'admin-site-enhancements' ) );
				}

				// Resolve chain items from the archives index.
				$index = new ASENHA_Site_Backup_Archives_Index();
				$backups = $index->get_backups();

				$incrementals = array();
				foreach ( (array) $backups as $fn => $meta ) {
					if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
						continue;
					}
					$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
					if ( 'incremental' !== $bm ) {
						continue;
					}
					$bf = isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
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
					$incrementals[] = array(
						'filename' => $fn,
						'sequence' => $seq,
					);
				}
				usort( $incrementals, function( $a, $b ) {
					$ai = isset( $a['sequence'] ) ? (int) $a['sequence'] : 0;
					$bi = isset( $b['sequence'] ) ? (int) $b['sequence'] : 0;
					return $ai - $bi;
				} );

				// Hard block if the chain is not contiguous up to the requested recovery point.
				$have_seq = array();
				foreach ( (array) $incrementals as $row ) {
					if ( is_array( $row ) && isset( $row['sequence'] ) ) {
						$have_seq[ (int) $row['sequence'] ] = true;
					}
				}
				for ( $s = 1; $s <= $target_seq; $s++ ) {
					if ( empty( $have_seq[ $s ] ) ) {
						throw new Exception(
							sprintf(
								/* translators: %d: missing incremental sequence number */
								__( 'Cannot restore: incremental #%d is missing. Please restore the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ),
								(int) $s
							)
						);
					}
				}

				$chain = array( $base_filename );
				foreach ( $incrementals as $row ) {
					if ( is_array( $row ) && ! empty( $row['filename'] ) ) {
						$chain[] = (string) $row['filename'];
					}
				}

				// Persist chain once so subsequent chunks don't need to rebuild it.
				if ( empty( $state['collapse_chain'] ) || ! is_array( $state['collapse_chain'] ) ) {
					$this->update_state( $restore_id, array(
						'collapse_chain'          => $chain,
						'collapse_base_filename'  => $base_filename,
						'collapse_target_filename'=> $filename,
						'collapse_target_seq'     => (int) $target_seq,
					) );
					$state['collapse_chain'] = $chain;
				} else {
					$chain = $state['collapse_chain'];
				}

				$collapse_chain_files_dir = $is_remote_source ? $temp_dir : $this->backup_dir;

				// Remote source: download any missing chain artifacts into temp_dir.
				if ( $is_remote_source ) {
					if ( ! class_exists( 'ASENHA_Site_Backup_Remote_Retriever' ) ) {
						throw new Exception( __( 'Remote locations are not available.', 'admin-site-enhancements' ) );
					}

					$ri          = isset( $state['collapse_retrieve_index'] ) ? max( 0, (int) $state['collapse_retrieve_index'] ) : 0;
					$meta_suffix = '.parts.json';

					for ( $i = $ri; $i < count( $chain ); $i++ ) {
						$fn = $this->helper->sanitize_backup_filename_basename( (string) $chain[ $i ] );
						if ( '' === $fn ) {
							continue;
						}
						$local_path = $temp_dir . '/' . $fn;
						$is_meta    = ( $meta_suffix === substr( $fn, -strlen( $meta_suffix ) ) );

						// Download single ZIP.
						if ( ! $is_meta ) {
							$offset_key = 'collapse_remote_offset_' . md5( $fn );
							$done       = $this->retrieve_remote_restore_artifact(
								$restore_id,
								$state,
								$source_location_id,
								$source_location_label,
								$fn,
								$local_path,
								$offset_key,
								20,
								25,
								0,
								array(
									'collapse_retrieve_index' => (int) $i,
								),
								$allow_spawn,
								$filename,
								$components
							);
							if ( ! $done ) {
								return true;
							}
							$this->update_state( $restore_id, array(
								'collapse_retrieve_index' => (int) ( $i + 1 ),
							) );
							continue;
						}

						// Multipart: download meta then parts.
						if ( ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
							throw new Exception( __( 'Multipart support is not available.', 'admin-site-enhancements' ) );
						}

						$meta_offset_key = 'collapse_remote_meta_offset_' . md5( $fn );
						$meta_done       = $this->retrieve_remote_restore_artifact(
							$restore_id,
							$state,
							$source_location_id,
							$source_location_label,
							$fn,
							$local_path,
							$meta_offset_key,
							20,
							25,
							0,
							array(
								'collapse_retrieve_index' => (int) $i,
							),
							$allow_spawn,
							$filename,
							$components
						);
						if ( ! $meta_done ) {
							return true;
						}

						$multipart = new ASENHA_Site_Backup_Multipart();
						$meta = $multipart->read_meta_file( $local_path );
						if ( ! is_array( $meta ) || empty( $meta['parts'] ) || ! is_array( $meta['parts'] ) ) {
							throw new Exception( __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
						}

						$part_i_key = 'collapse_remote_part_index_' . md5( $fn );
						$part_i = isset( $state[ $part_i_key ] ) ? max( 0, (int) $state[ $part_i_key ] ) : 0;
						foreach ( $meta['parts'] as $pi => $p ) {
							if ( $pi < $part_i ) {
								continue;
							}
							if ( ! is_array( $p ) || empty( $p['name'] ) ) {
								continue;
							}
							$pn = $this->helper->sanitize_backup_filename_basename( (string) $p['name'] );
							if ( '' === $pn ) {
								throw new Exception( __( 'Invalid multipart part name.', 'admin-site-enhancements' ) );
							}
							$part_local = $temp_dir . '/' . $pn;
							$part_total = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
							$part_off_key = 'collapse_remote_part_offset_' . md5( $fn . '|' . $pn );
							$part_done    = $this->retrieve_remote_restore_artifact(
								$restore_id,
								$state,
								$source_location_id,
								$source_location_label,
								$pn,
								$part_local,
								$part_off_key,
								20,
								25,
								$part_total,
								array(
									'collapse_retrieve_index' => (int) $i,
									$part_i_key               => (int) $pi,
								),
								$allow_spawn,
								$filename,
								$components
							);
							if ( ! $part_done ) {
								return true;
							}
							$this->update_state( $restore_id, array(
								$part_i_key => (int) ( $pi + 1 ),
							) );
						}

						// All parts for this meta downloaded; advance to next chain item.
						$this->update_state( $restore_id, array(
							'collapse_retrieve_index' => (int) ( $i + 1 ),
						) );
					}

					// Reset to local source after retrieval to avoid re-downloading in subsequent chunks.
					$is_remote_source = false;
					$this->update_state( $restore_id, array(
						'source_location_id'    => 'local',
						'source_location_label' => '',
					) );
				}

				// Assemble multipart artifacts into ZIPs (one per request chunk).
				$assembled_map = isset( $state['collapse_assembled_zips'] ) && is_array( $state['collapse_assembled_zips'] ) ? $state['collapse_assembled_zips'] : array();
				$assemble_idx  = isset( $state['collapse_assemble_index'] ) ? max( 0, (int) $state['collapse_assemble_index'] ) : 0;
				$assemble_off  = isset( $state['collapse_assemble_offset'] ) ? max( 0, (int) $state['collapse_assemble_offset'] ) : 0;
				$meta_suffix   = '.parts.json';

				for ( $i = $assemble_idx; $i < count( $chain ); $i++ ) {
					$fn = $this->helper->sanitize_backup_filename_basename( (string) $chain[ $i ] );
					if ( '' === $fn ) {
						continue;
					}
					$is_meta = ( $meta_suffix === substr( $fn, -strlen( $meta_suffix ) ) );
					if ( ! $is_meta ) {
						$assembled_map[ $fn ] = trailingslashit( $collapse_chain_files_dir ) . $fn;
						$assemble_off = 0;
						$assemble_idx = $i + 1;
						continue;
					}

					if ( ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
						throw new Exception( __( 'Multipart support is not available.', 'admin-site-enhancements' ) );
					}

					if ( empty( $assembled_map[ $fn ] ) ) {
						$assembled_map[ $fn ] = $temp_dir . '/assembled_' . sanitize_file_name( (string) $restore_id ) . '_' . $i . '.zip';
					}
					$zip_path = (string) $assembled_map[ $fn ];

					$done_map = isset( $state['collapse_assemble_done'] ) && is_array( $state['collapse_assemble_done'] ) ? $state['collapse_assemble_done'] : array();
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$zip_done = ! empty( $done_map[ $fn ] ) && file_exists( $zip_path );
					if ( $zip_done ) {
						$assemble_off = 0;
						$assemble_idx = $i + 1;
						continue;
					}

					$meta_path = $temp_dir . '/' . $fn;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( ! file_exists( $meta_path ) ) {
						$meta_path = trailingslashit( $this->backup_dir ) . $fn;
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( ! file_exists( $meta_path ) ) {
						throw new Exception(
							sprintf(
								/* translators: %s: multipart metadata filename */
								__( 'Required metadata file not found: %s', 'admin-site-enhancements' ),
								$fn
							)
						);
					}

					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta = $multipart->read_meta_file( $meta_path );
					if ( ! is_array( $meta ) || empty( $meta['parts'] ) ) {
						throw new Exception( __( 'Invalid multipart metadata.', 'admin-site-enhancements' ) );
					}
					$total_bytes = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : 0;

					$this->update_state( $restore_id, array(
						'current_step' => 'extracting',
						'message'      => __( 'Preparing restore', 'admin-site-enhancements' ),
						'progress'     => 25,
						'collapse_assemble_index'  => (int) $i,
						'collapse_assemble_offset' => (int) $assemble_off,
						'sub_progress' => array(
							'label'   => 'assembling',
							'current' => $assemble_off,
							'total'   => $total_bytes,
						),
					) );

					$time_budget_seconds = 20;
					$byte_budget         = 8 * 1024 * 1024; // 8MB.
					$parts_dir           = dirname( $meta_path );
					$res = $multipart->assemble_to_zip_chunked( $meta, $parts_dir, $zip_path, $assemble_off, $time_budget_seconds, $byte_budget );
					if ( is_wp_error( $res ) ) {
						throw new Exception( $res->get_error_message() );
					}
					$assemble_off = isset( $res['next_offset'] ) ? (int) $res['next_offset'] : $assemble_off;
					$done = ! empty( $res['done'] );

					if ( $done ) {
						// Defensive: ensure assembled ZIP is actually complete.
						$expected = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : 0;
						$actual   = file_exists( $zip_path ) ? (int) filesize( $zip_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						if ( $expected > 0 && $actual < $expected ) {
							throw new Exception( __( 'Assembled ZIP appears incomplete. Please try again.', 'admin-site-enhancements' ) );
						}
						$done_map[ $fn ] = true;
						$assemble_off = 0;
						$assemble_idx = $i + 1;
					}

					$this->update_state( $restore_id, array(
						'collapse_assembled_zips'  => $assembled_map,
						'collapse_assemble_done'   => $done_map,
						'collapse_assemble_index'  => (int) $assemble_idx,
						'collapse_assemble_offset' => (int) $assemble_off,
					) );

					if ( $allow_spawn ) {
						$this->release_restore_lock();
						$this->helper->spawn_restore_request( $restore_id, $filename, $components );
					}
					return true;
				}

				// Apply baseline + incrementals into a staging directory (chunked extraction).
				$staging_dir = isset( $state['collapse_staging_dir'] ) ? (string) $state['collapse_staging_dir'] : ( $temp_dir . '/collapse_staging' );
				if ( ! is_dir( $staging_dir ) ) {
					wp_mkdir_p( $staging_dir );
					$this->update_state( $restore_id, array(
						'collapse_staging_dir' => $staging_dir,
					) );
				}

				$apply_index = isset( $state['collapse_apply_index'] ) ? max( 0, (int) $state['collapse_apply_index'] ) : 0;
				$zip_index   = isset( $state['collapse_apply_zip_index'] ) ? max( 0, (int) $state['collapse_apply_zip_index'] ) : 0;
				$chunk_size  = 400;
				$time_budget_seconds = 20;

				if ( $apply_index < count( $chain ) ) {
					$cur_fn = $this->helper->sanitize_backup_filename_basename( (string) $chain[ $apply_index ] );
					if ( '' === $cur_fn ) {
						$this->update_state( $restore_id, array(
							'collapse_apply_index'     => (int) ( $apply_index + 1 ),
							'collapse_apply_zip_index' => 0,
						) );
						if ( $allow_spawn ) {
							$this->release_restore_lock();
							$this->helper->spawn_restore_request( $restore_id, $filename, $components );
						}
						return true;
					}

					$zip_path = '';
					if ( isset( $assembled_map[ $cur_fn ] ) ) {
						$zip_path = (string) $assembled_map[ $cur_fn ];
					} else {
						$zip_path = trailingslashit( $this->backup_dir ) . $cur_fn;
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( ! file_exists( $zip_path ) ) {
						$zip_path = $temp_dir . '/' . $cur_fn;
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( ! file_exists( $zip_path ) ) {
						throw new Exception(
							sprintf(
								/* translators: %s: archive filename */
								__( 'Required archive file not found: %s', 'admin-site-enhancements' ),
								$cur_fn
							)
						);
					}

					$this->update_state( $restore_id, array(
						'current_step' => 'extracting',
						'message'      => __( 'Preparing restore', 'admin-site-enhancements' ),
						'progress'     => 25,
						'collapse_apply_index'     => (int) $apply_index,
						'collapse_apply_zip_index' => (int) $zip_index,
						'sub_progress' => array(
							'label'   => 'extracting',
							'current' => $apply_index + 1,
							'total'   => count( $chain ),
						),
					) );

					$res = $this->archive->extract_wp_content_chunked(
						$zip_path,
						$staging_dir,
						$zip_index,
						$chunk_size,
						$time_budget_seconds,
						'',
						null,
						$archive_passphrase
					);
					if ( is_wp_error( $res ) ) {
						throw new Exception( $res->get_error_message() );
					}
					$zip_index = isset( $res['next_index'] ) ? (int) $res['next_index'] : $zip_index;
					$done = ! empty( $res['done'] );

					if ( ! $done ) {
						$this->update_state( $restore_id, array(
							'collapse_apply_zip_index' => (int) $zip_index,
						) );
						if ( $allow_spawn ) {
							$this->release_restore_lock();
							$this->helper->spawn_restore_request( $restore_id, $filename, $components );
						}
						return true;
					}

					// Done with this archive: apply deletions for incrementals and update database.sql for full packages.
					$is_baseline = ( 0 === $apply_index );
					if ( ! $is_baseline ) {
						$deleted_dir = $temp_dir . '/collapse_deleted_' . $apply_index;
						wp_mkdir_p( $deleted_dir );
						$del_res = $this->archive->extract_entries( $zip_path, $deleted_dir, array( 'deleted_files.json' ), $archive_passphrase );
						if ( ! is_wp_error( $del_res ) ) {
							$del_file = $deleted_dir . '/deleted_files.json';
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							if ( file_exists( $del_file ) ) {
								$raw = file_get_contents( $del_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
								$list = json_decode( (string) $raw, true );
								if ( is_array( $list ) ) {
									$excluded_prefixes = array(
										'cache/',
										'upgrade/',
										'updraft/',
										'backup/',
										'backups/',
										'wflogs/',
										'ai1wm-backups/',
										'backupwordpress/',
										'pb_backupbuddy/',
										'asenha-backups/',
										'asenha-restore-progress/',
										'asenha-migration-progress/',
									);
									foreach ( $list as $rel ) {
										$rel = str_replace( '\\', '/', (string) $rel );
										$rel = ltrim( $rel, '/' );
										if ( '' === $rel || preg_match( '#(^|/)\.\.(?:/|$)#', $rel ) ) {
											continue;
										}
										foreach ( $excluded_prefixes as $pref ) {
											if ( 0 === strpos( $rel, $pref ) ) {
												continue 2;
											}
										}
										$abs = trailingslashit( $staging_dir ) . 'wp-content/' . $rel;
										// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
										if ( file_exists( $abs ) && is_file( $abs ) ) {
											wp_delete_file( $abs );
										}
									}
								}
							}
						}
					}

					if ( 'full' === $manifest_type ) {
						// Latest database.sql should win; extracting each archive ensures the final one is applied.
						$db_res = $this->archive->extract_entries( $zip_path, $staging_dir, array( 'database.sql' ), $archive_passphrase );
						if ( is_wp_error( $db_res ) ) {
							// Non-fatal: some packages may not include DB.
						}
					}

					$this->update_state( $restore_id, array(
						'collapse_apply_index'     => (int) ( $apply_index + 1 ),
						'collapse_apply_zip_index' => 0,
					) );
					if ( $allow_spawn ) {
						$this->release_restore_lock();
						$this->helper->spawn_restore_request( $restore_id, $filename, $components );
					}
					return true;
				}

				// Build collapsed manifest in staging dir (based on target manifest).
				$collapsed_manifest = $manifest;
				$collapsed_manifest['backup_method']   = 'baseline';
				$collapsed_manifest['base_filename']   = '';
				$collapsed_manifest['parent_filename'] = '';
				$collapsed_manifest['sequence']        = 0;
				$collapsed_manifest['delta_stats']     = array();
				$collapsed_manifest['collapsed_from']  = array(
					'base'   => $base_filename,
					'target' => $filename,
					'chain'  => $chain,
				);
				$collapsed_manifest['created_at']      = gmdate( 'Y-m-d H:i:s' );

				$manifest_out = wp_json_encode( $collapsed_manifest, JSON_PRETTY_PRINT );
				if ( false === $manifest_out ) {
					$manifest_out = wp_json_encode( $collapsed_manifest );
				}
				file_put_contents( trailingslashit( $staging_dir ) . 'manifest.json', (string) $manifest_out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

				// Archive staging dir into a single collapsed ZIP (chunked, resumable).
				$queue_path = isset( $state['collapse_archive_queue_path'] ) ? (string) $state['collapse_archive_queue_path'] : ( $temp_dir . '/collapse_queue.jsonl' );
				$queue_total = isset( $state['collapse_archive_queue_total'] ) ? (int) $state['collapse_archive_queue_total'] : 0;
				$queue_offset = isset( $state['collapse_archive_queue_offset'] ) ? (int) $state['collapse_archive_queue_offset'] : 0;

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $queue_total <= 0 || ! file_exists( $queue_path ) ) {
					$dir = dirname( $queue_path );
					if ( ! is_dir( $dir ) ) {
						wp_mkdir_p( $dir );
					}
					$temp_file = $queue_path . '.tmp.' . wp_rand();
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					$h = fopen( $temp_file, 'wb' );
					if ( false === $h ) {
						throw new Exception( __( 'Failed to create collapse queue file.', 'admin-site-enhancements' ) );
					}
					$count = 0;
					try {
						$it = new RecursiveIteratorIterator(
							new RecursiveDirectoryIterator( $staging_dir, RecursiveDirectoryIterator::SKIP_DOTS )
						);
						$staging_prefix = wp_normalize_path( trailingslashit( $staging_dir ) );
						foreach ( $it as $f ) {
							if ( ! $f->isFile() ) {
								continue;
							}
							$abs = wp_normalize_path( (string) $f->getPathname() );
							$rel = ltrim( substr( $abs, strlen( $staging_prefix ) ), '/' );
							$rel = str_replace( '\\', '/', $rel );
							if ( '' === $rel ) {
								continue;
							}
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
							fwrite( $h, wp_json_encode( array( $rel, $abs ) ) . "\n" );
							$count++;
						}
					} finally {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $h );
					}
					rename( $temp_file, $queue_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rename
					$queue_total  = (int) $count;
					$queue_offset = 0;
				}

				$this->update_state( $restore_id, array(
					'current_step' => 'extracting',
					'message'      => __( 'Preparing restore', 'admin-site-enhancements' ),
					'progress'     => 28,
					'sub_progress' => array(
						'label'   => 'finalizing',
						'current' => $queue_offset,
						'total'   => $queue_total,
					),
					'collapse_archive_queue_path'   => $queue_path,
					'collapse_archive_queue_total'  => (int) $queue_total,
					'collapse_archive_queue_offset' => (int) $queue_offset,
				) );

				$no_compress = $this->helper->get_no_compress_extensions();
				$append = $this->archive->append_from_queue(
					$collapsed_path,
					$queue_path,
					$queue_offset,
					$queue_total,
					$no_compress,
					0,
					20,
					400
				);
				if ( is_wp_error( $append ) ) {
					throw new Exception( $append->get_error_message() );
				}
				$queue_offset = isset( $append['next_offset'] ) ? (int) $append['next_offset'] : $queue_offset;
				$done = ! empty( $append['done'] );

				$this->update_state( $restore_id, array(
					'collapse_archive_queue_offset' => (int) $queue_offset,
				) );

				if ( ! $done ) {
					if ( $allow_spawn ) {
						$this->release_restore_lock();
						$this->helper->spawn_restore_request( $restore_id, $filename, $components );
					}
					return true;
				}

			// Build done_summary for the incremental collapse phase.
			$chain_count      = count( $chain );
			$had_multipart    = false;
			$meta_suffix_chk  = '.parts.json';
			foreach ( $chain as $chain_fn ) {
				if ( is_string( $chain_fn ) && $meta_suffix_chk === substr( $chain_fn, -strlen( $meta_suffix_chk ) ) ) {
					$had_multipart = true;
					break;
				}
			}
			if ( $had_multipart ) {
				$collapse_done_summary = sprintf(
					/* translators: %d: number of archives after multipart assembly and incremental collapse. */
					__( 'Assembled and collapsed %d archives', 'admin-site-enhancements' ),
					$chain_count
				);
			} else {
				$collapse_done_summary = sprintf(
					/* translators: %d: number of archives collapsed into one. */
					__( 'Collapsed %d archives into one', 'admin-site-enhancements' ),
					$chain_count
				);
			}

			// Collapse completed: switch restore to the collapsed package.
			$this->update_state( $restore_id, array(
				'collapse_done'  => true,
				'collapsed_from' => array(
					'base'   => $base_filename,
					'target' => $filename,
					'chain'  => $chain,
				),
				'sub_progress' => array(
					'label'        => 'done',
					'done_summary' => $collapse_done_summary,
				),
			) );

			if ( file_exists( $manifest_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $manifest_file );
			}
			if ( file_exists( $temp_dir . '/database.sql' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $temp_dir . '/database.sql' );
			}

			if ( $allow_spawn ) {
				$this->release_restore_lock();
				$this->helper->spawn_restore_request( $restore_id, $collapsed_filename, $components );
			}

			// Clean up collapse artifacts to free disk during files/database steps.
			// Runs after spawn so that the next chunk is dispatched even if cleanup
			// is slow (large staging directory). Any leftovers are cleaned up at end of operation.
			// Staging directory (largest artifact).
			$cleanup_staging = isset( $state['collapse_staging_dir'] ) ? (string) $state['collapse_staging_dir'] : ( $temp_dir . '/collapse_staging' );
			if ( is_dir( $cleanup_staging ) ) {
				$this->file_handler->delete_directory( $cleanup_staging );
			}

			// Collapse queue file.
			$cleanup_queue = isset( $state['collapse_archive_queue_path'] ) ? (string) $state['collapse_archive_queue_path'] : ( $temp_dir . '/collapse_queue.jsonl' );
			if ( file_exists( $cleanup_queue ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				wp_delete_file( $cleanup_queue );
			}

			// Assembled multipart ZIPs created during chain assembly (only those inside temp_dir).
			$cleanup_assembled = ( isset( $state['collapse_assembled_zips'] ) && is_array( $state['collapse_assembled_zips'] ) ) ? $state['collapse_assembled_zips'] : array();
			foreach ( $cleanup_assembled as $cleanup_zip_file ) {
				if ( is_string( $cleanup_zip_file ) && 0 === strpos( $cleanup_zip_file, $temp_dir ) && file_exists( $cleanup_zip_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $cleanup_zip_file );
				}
			}

			// Initial baseline assembled ZIP (from pre-collapse multipart assembly).
			if ( ! empty( $state['multipart_assembled_zip_path'] ) && is_string( $state['multipart_assembled_zip_path'] ) ) {
				$cleanup_baseline_zip = (string) $state['multipart_assembled_zip_path'];
				if ( 0 === strpos( $cleanup_baseline_zip, $temp_dir ) && file_exists( $cleanup_baseline_zip ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					wp_delete_file( $cleanup_baseline_zip );
				}
			}

			// Deletion extraction directories (collapse_deleted_1, collapse_deleted_2, ...).
			$cleanup_glob = glob( $temp_dir . '/collapse_deleted_*' );
			if ( is_array( $cleanup_glob ) ) {
				foreach ( $cleanup_glob as $cleanup_del_dir ) {
					if ( is_dir( $cleanup_del_dir ) ) {
						$this->file_handler->delete_directory( $cleanup_del_dir );
					}
				}
			}

			return true;
			}

			// Restore files first (before database restore)
			if ( $restore_files ) {
				// Chunking: restore a limited number of files per request so we can survive hard timeouts.
				$chunk_size = (int) asenha_site_backup_get_high_compatibility_value( 'files_chunk_size', 250 );

				// Persisted restore mode: 'direct' (ZipArchive extractTo into place) or 'fallback' (extract-to-temp + copy).
				$restore_mode = isset( $state['files_restore_mode'] ) ? sanitize_key( $state['files_restore_mode'] ) : 'direct';

				// DIRECT MODE: chunked extraction of eligible wp-content entries directly into place.
				if ( 'direct' === $restore_mode ) {
					$zip_index  = isset( $state['files_zip_index'] ) ? (int) $state['files_zip_index'] : 0;
					$files_total = isset( $state['files_total'] ) ? (int) $state['files_total'] : 0;
					$files_offset = isset( $state['files_offset'] ) ? (int) $state['files_offset'] : 0;
					$files_plugin_staging_slug = isset( $state['files_plugin_staging_slug'] ) ? (string) $state['files_plugin_staging_slug'] : '';

					// Store restored file list for sync-delete step (JSONL of wp-content relative paths).
					$restored_files_list_path = isset( $state['restored_files_list_path'] ) && ! empty( $state['restored_files_list_path'] )
						? (string) $state['restored_files_list_path']
						: ( $temp_dir . '/restored_files.jsonl' );

					// Compute eligible wp-content file count once (more accurate than manifest file_count).
					if ( $files_total <= 0 ) {
						$count = $this->archive->count_eligible_wp_content_files( $backup_path );
						if ( is_wp_error( $count ) ) {
							throw new Exception( $count->get_error_message() );
						}
						$files_total = (int) $count;
					}

					// Compute files-step progress based on current offset so we don't reset each chunk.
					$files_step_progress = 30;
					if ( $files_total > 0 ) {
						$files_step_progress = 30 + ( ( $files_offset / max( $files_total, 1 ) ) * 35 );
					}

					$this->update_state( $restore_id, array(
						'current_step'            => 'files',
						'message'                 => __( 'Restoring files', 'admin-site-enhancements' ),
						'progress'                => (int) $files_step_progress,
						'files_total'             => $files_total,
						'files_offset'            => $files_offset,
						'files_zip_index'          => $zip_index,
						'files_restore_mode'       => 'direct',
						'restored_files_list_path' => $restored_files_list_path,
						'sub_progress'            => array(
							'label'   => 'restoring',
							'current' => $files_offset,
							'total'   => $files_total,
						),
					) );

					// Soft time budget to reduce risk of hard request timeouts on low-resource hosts.
					$time_budget_seconds = (int) asenha_site_backup_get_high_compatibility_value( 'files_time_budget', 20 );

					$progress_cb = function ( $current_index, $total_entries, $is_flushed = true, $plugin_staging_slug = '' ) use ( $restore_id, &$zip_index, &$files_plugin_staging_slug ) {
						if ( ! $is_flushed ) {
							$this->update_state( $restore_id, array() );
							return;
						}
						$zip_index                 = $current_index;
						$files_plugin_staging_slug = is_string( $plugin_staging_slug ) ? $plugin_staging_slug : '';
						$this->update_state( $restore_id, array(
							'files_zip_index'           => $current_index,
							'files_plugin_staging_slug' => $files_plugin_staging_slug,
						) );
					};

					$result = $this->archive->extract_wp_content_chunked(
						$backup_path,
						dirname( WP_CONTENT_DIR ),
						$zip_index,
						$chunk_size,
						$time_budget_seconds,
						$restored_files_list_path,
						$progress_cb,
						$archive_passphrase,
						array(
							'plugin_staging_root' => $this->archive->get_incoming_extract_directory( $this->backup_dir ),
							'plugin_staging_slug' => $files_plugin_staging_slug,
						)
					);

					if ( is_wp_error( $result ) ) {
						$err_data = $result->get_error_data();
						if ( is_array( $err_data ) && isset( $err_data['plugin_staging_slug'] ) ) {
							$files_plugin_staging_slug = (string) $err_data['plugin_staging_slug'];
							$this->update_state( $restore_id, array(
								'files_plugin_staging_slug' => $files_plugin_staging_slug,
							) );
						}

						// Only fall back when we know the direct method couldn't even start writing.
						// If extraction fails mid-stream, we must abort to avoid inconsistent restores.
						if ( in_array( $result->get_error_code(), array( 'destination_not_writable', 'invalid_destination', 'plugin_staging_commit_failed' ), true ) ) {
							$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );
							$files_plugin_staging_slug = '';
							$this->update_state( $restore_id, array(
								'files_restore_mode'        => 'fallback',
								'files_plugin_staging_slug' => '',
							) );
							$restore_mode = 'fallback';
						} else {
							throw new Exception( $result->get_error_message() );
						}
					} elseif ( is_array( $result ) && isset( $result['plugin_staging_slug'] ) ) {
						$files_plugin_staging_slug = (string) $result['plugin_staging_slug'];
					}

					if ( 'direct' === $restore_mode ) {
						$zip_index     = isset( $result['next_index'] ) ? (int) $result['next_index'] : $zip_index;
						$chunk_added   = isset( $result['files_extracted'] ) ? (int) $result['files_extracted'] : 0;
						$files_offset += $chunk_added;

						// Clamp (can be slightly above/under due to exclusion rules and archive differences).
						if ( $files_total > 0 && $files_offset > $files_total ) {
							$files_offset = $files_total;
						}

						if ( ! empty( $result['done'] ) ) {
							$files_plugin_staging_slug = '';
							$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );
						}

						$this->update_state( $restore_id, array(
							'files_zip_index'           => $zip_index,
							'files_offset'              => $files_offset,
							'files_total'               => $files_total,
							'files_plugin_staging_slug' => $files_plugin_staging_slug,
							'last_file'                 => isset( $result['last_file'] ) ? $result['last_file'] : '',
							'sub_progress'              => array(
								'label'   => 'restoring',
								'current' => $files_offset,
								'total'   => $files_total,
							),
						) );

						// If we haven't finished restoring files, spawn the next chunk and return early.
						if ( empty( $result['done'] ) ) {
							if ( $allow_spawn ) {
								$this->release_restore_lock();
								$this->helper->spawn_restore_request( $restore_id, $filename, $components );
							}
							return true;
						}

						// Update state with files restored summary.
						$files_restored_count = $files_total > 0 ? $files_total : $files_offset;
						$this->update_state( $restore_id, array(
							'progress'         => 65,
							'files_step_stats' => array(
								'files_imported' => $files_restored_count,
								'total_files'    => $files_restored_count,
								'files_restored' => $files_restored_count,
							),
							'sub_progress'     => array(
								'label'          => 'done',
								'files_restored' => $files_restored_count,
							),
						) );
					}
				}

				// FALLBACK MODE: bulk extract to temp + copy into wp-content (legacy behavior).
				if ( 'fallback' === $restore_mode ) {
					$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );

					// Ensure wp-content is present in temp dir.
					if ( ! is_dir( $temp_dir . '/wp-content' ) ) {
						$this->update_state( $restore_id, array(
							'current_step' => 'extracting',
							'message'      => __( 'Extracting archive', 'admin-site-enhancements' ),
							'progress'     => 15,
							'sub_progress' => array(
								'label'          => 'extracting',
								'extracted_size' => 0,
								'total_size'     => 0,
							),
							'temp_dir'     => $temp_dir,
						) );

						$extracted = $this->archive->extract_archive(
							$backup_path,
							$temp_dir,
							array( $this, 'extraction_progress_callback' ),
							array(
								'passphrase' => $archive_passphrase,
							)
						);
						if ( is_wp_error( $extracted ) ) {
							$failure_diagnostics = $this->filter_extraction_failure_diagnostics( $extracted->get_error_data() );
							throw new Exception( $extracted->get_error_message() );
						}
					}

					$queue_path = $temp_dir . '/restore_queue_wpcontent.jsonl';
					$queue_total = isset( $state['files_total'] ) ? (int) $state['files_total'] : 0;
					$queue_byte_offset = isset( $state['files_queue_byte_offset'] ) ? (int) $state['files_queue_byte_offset'] : 0;
					$files_offset = isset( $state['files_offset'] ) ? (int) $state['files_offset'] : 0;

					// Build restore queue once to avoid O(n²) directory rescans across chunks.
					if ( ! file_exists( $queue_path ) || $queue_total <= 0 ) {
						$queue_total = $this->file_handler->write_restore_queue_file( $temp_dir . '/wp-content', $queue_path );
						if ( is_wp_error( $queue_total ) ) {
							throw new Exception( $queue_total->get_error_message() );
						}
						$queue_total = (int) $queue_total;
						$queue_byte_offset = 0;
						$this->update_state( $restore_id, array(
							'files_total'             => $queue_total,
							'files_queue_byte_offset' => 0,
						) );
					}

					$files_step_progress = 30;
					if ( $queue_total > 0 ) {
						$files_step_progress = 30 + ( ( $files_offset / max( $queue_total, 1 ) ) * 35 );
					}

					$this->update_state( $restore_id, array(
						'current_step'      => 'files',
						'message'           => __( 'Restoring files', 'admin-site-enhancements' ),
						'progress'          => (int) $files_step_progress,
						'files_total'       => $queue_total,
						'files_offset'      => $files_offset,
						'files_restore_mode' => 'fallback',
						'sub_progress'      => array(
							'label'   => 'restoring',
							'current' => $files_offset,
							'total'   => $queue_total,
						),
					) );

					$result = $this->file_handler->restore_files_from_queue_chunked(
						$temp_dir . '/wp-content',
						WP_CONTENT_DIR,
						$queue_path,
						$queue_byte_offset,
						$chunk_size,
						null,
						$queue_total
					);

					if ( is_wp_error( $result ) ) {
						throw new Exception( $result->get_error_message() );
					}

					$queue_byte_offset = isset( $result['next_byte_offset'] ) ? (int) $result['next_byte_offset'] : $queue_byte_offset;
					$chunk_added = isset( $result['files_restored_in_chunk'] ) ? (int) $result['files_restored_in_chunk'] : 0;
					$files_offset += $chunk_added;

					if ( ! empty( $result['done'] ) && $queue_total > 0 && $files_offset < $queue_total ) {
						$queue_total = $files_offset;
					}

					$this->update_state( $restore_id, array(
						'files_offset' => $files_offset,
						'files_total'  => $queue_total,
						'files_queue_byte_offset' => $queue_byte_offset,
						'last_file'    => isset( $result['last_file'] ) ? $result['last_file'] : '',
						'sub_progress' => array(
							'label'   => 'restoring',
							'current' => $files_offset,
							'total'   => $queue_total,
						),
					) );

					if ( empty( $result['done'] ) ) {
						if ( $allow_spawn ) {
							$this->release_restore_lock();
							$this->helper->spawn_restore_request( $restore_id, $filename, $components );
						}
						return true;
					}

					$files_restored = $queue_total > 0 ? $queue_total : $files_offset;
					$this->update_state( $restore_id, array(
						'progress'         => 65,
						'files_step_stats' => array(
							'files_imported' => $files_restored,
							'total_files'    => $files_restored,
							'files_restored' => $files_restored,
						),
						'sub_progress'     => array(
							'label'          => 'done',
							'files_restored' => $files_restored,
						),
					) );
				}
			}

			// Sync semantics: delete destination wp-content files that are NOT present in the backup,
			// while respecting exclusion rules (caches/backups/progress artifacts).
			if ( $restore_files ) {
				// Refresh state from file (state-file-first) because we may have updated it above.
				$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
				if ( false === $state ) {
					$state = get_transient( 'asenha_restore_state_' . $restore_id );
				}
				if ( false === $state || ! is_array( $state ) ) {
					throw new Exception( __( 'Restore state not found.', 'admin-site-enhancements' ) );
				}

				$sync_done = ! empty( $state['files_sync_done'] );
				if ( ! $sync_done ) {
					$restored_files_list_path = isset( $state['restored_files_list_path'] ) && ! empty( $state['restored_files_list_path'] )
						? (string) $state['restored_files_list_path']
						: ( $temp_dir . '/restored_files.jsonl' );

					// In fallback mode, the restore queue is the authoritative list of restored files.
					// Ensure we have a restored list file for the map builder.
					if ( ! file_exists( $restored_files_list_path ) && ! empty( $state['files_restore_mode'] ) && 'fallback' === $state['files_restore_mode'] ) {
						$fallback_queue = $temp_dir . '/restore_queue_wpcontent.jsonl';
						if ( file_exists( $fallback_queue ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
							copy( $fallback_queue, $restored_files_list_path );
						}
					}

					$restored_map_path = $temp_dir . '/restored_files_map.ser';
					if ( ! file_exists( $restored_map_path ) ) {
						$map_count = $this->file_handler->build_restored_files_map( $restored_files_list_path, $restored_map_path );
						if ( is_wp_error( $map_count ) ) {
							throw new Exception( $map_count->get_error_message() );
						}
					}

					// One-time safeguard: deactivate plugins that will be removed by this restore
					// before sync-delete starts deleting files across chunked requests.
					$plugin_guard_done = ! empty( $state['files_sync_plugin_guard_done'] );
					if ( ! $plugin_guard_done ) {
						$guard_result = $this->file_handler->deactivate_plugins_missing_from_restored_map( $restored_map_path );
						if ( is_wp_error( $guard_result ) ) {
							throw new Exception( $guard_result->get_error_message() );
						}

						$this->update_state( $restore_id, array(
							'files_sync_plugin_guard_done' => true,
							'files_sync_plugin_guard'      => array(
								'active_removed'   => isset( $guard_result['active_removed'] ) ? (array) $guard_result['active_removed'] : array(),
								'sitewide_removed' => isset( $guard_result['sitewide_removed'] ) ? (array) $guard_result['sitewide_removed'] : array(),
							),
						) );

						// Start sync-delete in the next request so WordPress boots with the updated
						// active plugin set before any plugin files are deleted.
						if ( $allow_spawn ) {
							$this->release_restore_lock();
							$this->helper->spawn_restore_request( $restore_id, $filename, $components );
							return true;
						}
					}

					$delete_queue_path = $temp_dir . '/delete_queue_wpcontent.jsonl';
					$delete_total      = isset( $state['files_delete_total'] ) ? (int) $state['files_delete_total'] : 0;
					$delete_offset     = isset( $state['files_delete_offset'] ) ? (int) $state['files_delete_offset'] : 0;
					$delete_byte_offset = isset( $state['files_delete_queue_byte_offset'] ) ? (int) $state['files_delete_queue_byte_offset'] : 0;

					// Build the delete queue once.
					if ( ! file_exists( $delete_queue_path ) || $delete_total <= 0 ) {
						$delete_total = $this->file_handler->build_delete_queue_wp_content( WP_CONTENT_DIR, $restored_map_path, $delete_queue_path );
						if ( is_wp_error( $delete_total ) ) {
							throw new Exception( $delete_total->get_error_message() );
						}
						$delete_total       = (int) $delete_total;
						$delete_offset      = 0;
						$delete_byte_offset = 0;
						$this->update_state( $restore_id, array(
							'files_delete_total'             => $delete_total,
							'files_delete_offset'            => 0,
							'files_delete_queue_byte_offset' => 0,
						) );
					}

					// If there is nothing to delete, still remove plugin/theme directories
					// that only contain files the delete scan skips (for example data/.htaccess).
					if ( $delete_total <= 0 ) {
						$sweep_result = $this->sweep_absent_plugin_and_theme_directories( $restored_map_path );
						if ( is_wp_error( $sweep_result ) ) {
							throw new Exception( $sweep_result->get_error_message() );
						}
						$this->update_state( $restore_id, array(
							'files_sync_done' => true,
						) );
					} else {
						// Progress for cleanup fits between 65 and 69, before database starts at 70.
						$cleanup_progress = 65;
						if ( $delete_total > 0 ) {
							$cleanup_progress = 65 + ( ( $delete_offset / max( $delete_total, 1 ) ) * 4 );
						}

						$this->update_state( $restore_id, array(
							'current_step' => 'files',
							'message'      => __( 'Cleaning up extra files', 'admin-site-enhancements' ),
							'progress'     => (int) $cleanup_progress,
							'sub_progress' => array(
								'label'   => 'cleaning',
								'current' => $delete_offset,
								'total'   => $delete_total,
							),
						) );

						$delete_chunk_size = 500;
						$delete_result     = $this->file_handler->delete_from_queue_chunked(
							WP_CONTENT_DIR,
							$delete_queue_path,
							$delete_byte_offset,
							$delete_chunk_size
						);

						if ( is_wp_error( $delete_result ) ) {
							throw new Exception( $delete_result->get_error_message() );
						}

						$deleted_in_chunk  = isset( $delete_result['deleted_in_chunk'] ) ? (int) $delete_result['deleted_in_chunk'] : 0;
						$delete_offset    += $deleted_in_chunk;
						$delete_byte_offset = isset( $delete_result['next_byte_offset'] ) ? (int) $delete_result['next_byte_offset'] : $delete_byte_offset;

						$this->update_state( $restore_id, array(
							'files_delete_offset'            => $delete_offset,
							'files_delete_queue_byte_offset' => $delete_byte_offset,
							'last_file'                      => isset( $delete_result['last_file'] ) ? $delete_result['last_file'] : '',
							'sub_progress'                   => array(
								'label'   => 'cleaning',
								'current' => $delete_offset,
								'total'   => $delete_total,
							),
						) );

						if ( empty( $delete_result['done'] ) ) {
							if ( $allow_spawn ) {
								$this->release_restore_lock();
								$this->helper->spawn_restore_request( $restore_id, $filename, $components );
							}
							return true;
						}

						// Deletion done. Remove directories the file queue could not empty.
						$sweep_result = $this->sweep_absent_plugin_and_theme_directories( $restored_map_path );
						if ( is_wp_error( $sweep_result ) ) {
							throw new Exception( $sweep_result->get_error_message() );
						}
						$this->update_state( $restore_id, array(
							'files_sync_done' => true,
						) );
					}
				}
			}

		// Restore database second
		if ( $restore_database && file_exists( $temp_dir . '/database.sql' ) ) {
			// Increase limits for large database imports
			// set_time_limit(0) removes execution time limit for this request
			// wp_raise_memory_limit() increases memory for admin operations
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			wp_raise_memory_limit( 'admin' );

			// Get database stats from manifest (set during backup operation)
			$manifest_table_count = isset( $manifest['db_table_count'] ) ? (int) $manifest['db_table_count'] : 0;
			$manifest_row_count   = isset( $manifest['db_row_count'] ) ? (int) $manifest['db_row_count'] : 0;
			$manifest_table_rows  = isset( $manifest['db_table_rows'] ) ? $manifest['db_table_rows'] : array();

			$this->update_state( $restore_id, array(
				'current_step'   => 'database',
				'message'        => __( 'Restoring database', 'admin-site-enhancements' ),
				'progress'       => 70,
				'database_stats' => array(
					'total_tables' => $manifest_table_count,
					'total_rows'   => $manifest_row_count,
				),
				'sub_progress'   => array(
					'label'   => 'importing',
					'current' => 0,
					'total'   => $manifest_table_count,
				),
			) );

			// Save Freemius license options before database restore
			// This preserves the current license state which would otherwise be overwritten
			$this->freemius_temp_file = $temp_dir . '/.freemius_preserve.json';
			if ( ! file_exists( $this->freemius_temp_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$freemius_saved = $this->save_freemius_options( $this->freemius_temp_file );
			} else {
				$freemius_saved = true;
			}

			// Preserve target-site backup operation logs before database restore.
			$backup_logs_preserve_file = $temp_dir . '/.backup_logs_preserve.json';
			if ( ! file_exists( $backup_logs_preserve_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$this->backup_logs_temp_file = $backup_logs_preserve_file;
				$this->save_backup_logs_for_restore( $backup_logs_preserve_file );
			} else {
				$this->backup_logs_temp_file = $backup_logs_preserve_file;
			}

			// -----------------------------------------------------------------
			// Restore DB Runner handoff (preferred)
			// -----------------------------------------------------------------
			// During database restore, WordPress may not be able to bootstrap in subsequent
			// requests while core tables are dropped/recreated. Handoff to a standalone runner
			// so the import can keep progressing without WordPress.
			$sql_file = $temp_dir . '/database.sql';

			// Refresh state (state-file-first) to detect and/or resume an active runner.
			$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
			if ( false === $state ) {
				$state = get_transient( 'asenha_restore_state_' . $restore_id );
			}
			if ( false === $state || ! is_array( $state ) ) {
				$state = array();
			}

			// If the runner is already active, re-kick it and exit early (do not run inline import).
			// SQLite destinations cannot use the mysqli runner.
			if ( $this->helper->is_mysql_database() && ! empty( $state['db_runner_active'] ) && ! empty( $state['db_runner_url'] ) && ! empty( $state['db_runner_token'] ) ) {
				if ( $allow_spawn ) {
					$this->release_restore_lock();
					$this->helper->spawn_restore_db_runner_request(
						(string) $state['db_runner_url'],
						$restore_id,
						(string) $state['db_runner_token']
					);
				}
				return true;
			}

			// Preserve target site's WordPress core options before database restore.
			// This prevents "Database Update Required" prompt when the backup was created
			// on a different WordPress version.
			$preserved_options_file = $temp_dir . '/.preserved_wp_options.json';
			if ( ! file_exists( $preserved_options_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$preserved_options = array(
					'db_version'         => get_option( 'db_version' ),
					'initial_db_version' => get_option( 'initial_db_version' ),
				);
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $preserved_options_file, wp_json_encode( $preserved_options ) );
			}

			// Provide runner with a best-effort new_url (used only for legacy redirect logic in the base script).
			$this->update_state( $restore_id, array(
				'search_replace_config' => array(
					'new_url' => get_site_url(),
				),
			) );

			$runner_filename = '';
			$runner_token    = '';
			$runner_url      = '';
			$use_db_runner   = $this->helper->is_mysql_database();

			if ( $use_db_runner && ! empty( $state['db_runner_filename'] ) ) {
				$runner_filename = sanitize_file_name( (string) $state['db_runner_filename'] );
			}
			if ( $use_db_runner && ! empty( $state['db_runner_token'] ) ) {
				$runner_token = (string) $state['db_runner_token'];
			}
			if ( $use_db_runner && ! empty( $state['db_runner_url'] ) ) {
				$runner_url = esc_url_raw( (string) $state['db_runner_url'] );
			}

			$runner_path = '';
			if ( ! empty( $runner_filename ) ) {
				$runner_path = trailingslashit( ABSPATH ) . $runner_filename;
			}

			// Create runner if missing or if the file is missing. Skip on SQLite: the
			// standalone runner uses raw mysqli and cannot open the SQLite drop-in.
			if ( $use_db_runner && ( empty( $runner_filename ) || empty( $runner_token ) || empty( $runner_url ) || empty( $runner_path ) || ! file_exists( $runner_path ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$attempts = 0;
				do {
					$attempts++;
					$runner_token    = wp_generate_password( 32, false, false );
					$runner_suffix   = wp_generate_password( 16, false, false );
					$runner_filename = 'asenha-restore-db-runner-' . $runner_suffix . '.php';
					$runner_path     = trailingslashit( ABSPATH ) . $runner_filename;
				} while ( file_exists( $runner_path ) && $attempts < 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

				$loaded = ASENHA_Site_Backup_Helper::load_script_generator();
				if ( is_wp_error( $loaded ) ) {
					$runner_filename = '';
					$runner_token    = '';
					$runner_url      = '';
				} else {
					$script_content = ASENHA_Site_Backup_Script_Generator::generate_restore_db_runner_script_content(
						$runner_token,
						$this->backup_dir,
						ABSPATH,
						DB_HOST,
						DB_NAME,
						DB_USER,
						DB_PASSWORD,
						$GLOBALS['wpdb']->prefix,
						defined( 'DB_CHARSET' ) ? DB_CHARSET : 'utf8mb4',
						ASENHA_Site_Backup_DB_Handler::get_target_collate()
					);

					if ( is_wp_error( $script_content ) ) {
						$runner_filename = '';
						$runner_token    = '';
						$runner_url      = '';
					} else {
						$installed = $this->helper->install_restore_db_runner_script( $runner_filename, $script_content );
						if ( is_wp_error( $installed ) ) {
							// Best-effort: fall back to inline import if we cannot install the runner.
							$runner_filename = '';
							$runner_token    = '';
							$runner_url      = '';
						} else {
							$runner_url = $this->helper->get_restore_db_runner_url( $runner_filename );
						}
					}
				}
			}

			// If we managed to prepare a runner, persist its info and spawn it, then return early.
			if ( ! empty( $runner_filename ) && ! empty( $runner_token ) && ! empty( $runner_url ) ) {
				$this->update_state( $restore_id, array(
					'db_runner_filename'   => $runner_filename,
					'db_runner_token'      => $runner_token,
					'db_runner_url'        => $runner_url,
					'db_runner_started_at' => time(),
					'db_runner_active'     => true,
					'cleanup_pending'      => true,
					'cleanup_completed'    => false,
					'cleanup_scheduled_at' => time(),
					'cleanup_paths'        => array(
						'temp_dir' => $temp_dir,
					),
					// Runner checkpoint fields (consistent naming with migration).
					'db_byte_offset'       => 0,
					'db_tables_completed'  => 0,
					'db_rows_imported'     => 0,
					'db_sql_objects'       => array(),
					'sub_progress'         => array(
						'label'   => 'importing',
						'current' => 0,
						'total'   => $manifest_table_count,
					),
				) );

				// Schedule cleanup now (while WordPress is still functional), so the restore state
				// can be cleaned up even if the completion path is handled by the runner.
				$this->schedule_cleanup( $restore_id );

				if ( $allow_spawn ) {
					$this->release_restore_lock();
					$this->helper->spawn_restore_db_runner_request( $runner_url, $restore_id, $runner_token );
				}

				return true;
			}

			// -----------------------------------------------------------------
			// Legacy inline import fallback (best-effort)
			// -----------------------------------------------------------------
			$sql_file            = $temp_dir . '/database.sql';
			$sql_file_size       = filesize( $sql_file );
			$streaming_threshold = 50 * 1024 * 1024; // 50 MB
			$is_sqlite_dest      = ! $this->helper->is_mysql_database();
			$db_byte_offset      = isset( $state['db_byte_offset'] ) ? (int) $state['db_byte_offset'] : 0;
			$db_tables_completed = isset( $state['db_tables_completed'] ) ? (int) $state['db_tables_completed'] : 0;
			$db_rows_imported    = isset( $state['db_rows_imported'] ) ? (int) $state['db_rows_imported'] : 0;
			$db_sql_objects      = ( isset( $state['db_sql_objects'] ) && is_array( $state['db_sql_objects'] ) ) ? $state['db_sql_objects'] : array();

			if ( $is_sqlite_dest ) {
				$db_time_limit = 15;
				if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
					$db_time_limit = (int) asenha_site_backup_get_high_compatibility_value( 'files_time_budget', 15 );
				}
				$db_time_limit = max( 5, $db_time_limit );

				$result = $this->db_handler->import_database_streaming(
					$sql_file,
					$manifest,
					array( $this, 'database_restore_progress_callback' ),
					array(
						'byte_offset'      => $db_byte_offset,
						'time_limit'       => $db_time_limit,
						'tables_completed' => $db_tables_completed,
						'rows_imported'    => $db_rows_imported,
						'sql_objects'      => $db_sql_objects,
					)
				);
			} elseif ( $sql_file_size > $streaming_threshold ) {
				// Use streaming import for large SQL files
				// This reads line-by-line instead of loading entire file into memory
				$result = $this->db_handler->import_database_streaming(
					$sql_file,
					$manifest,
					array( $this, 'database_restore_progress_callback' )
				);
			} else {
				// Use regular import for smaller SQL files
				$result = $this->db_handler->import_database(
					$sql_file,
					$manifest,
					array( $this, 'database_restore_progress_callback' )
				);
			}

			if ( is_wp_error( $result ) ) {
				// Clean up Freemius temp file on database import error
				$this->cleanup_freemius_temp_file( $this->freemius_temp_file );
				throw new Exception( $result->get_error_message() );
			}

			if ( $is_sqlite_dest && ! empty( $result['chunked'] ) ) {
				$this->update_state(
					$restore_id,
					array(
						'current_step'        => 'database',
						'db_byte_offset'      => isset( $result['byte_offset'] ) ? (int) $result['byte_offset'] : $db_byte_offset,
						'db_tables_completed' => isset( $result['tables_completed'] ) ? (int) $result['tables_completed'] : $db_tables_completed,
						'db_rows_imported'    => isset( $result['rows_imported'] ) ? (int) $result['rows_imported'] : $db_rows_imported,
						'db_sql_objects'      => ( isset( $result['sql_objects'] ) && is_array( $result['sql_objects'] ) ) ? $result['sql_objects'] : $db_sql_objects,
						'sub_progress'        => array(
							'label'                       => 'importing',
							'current'                     => isset( $result['tables_completed'] ) ? (int) $result['tables_completed'] : $db_tables_completed,
							'total'                       => $manifest_table_count,
							'rows_imported'               => isset( $result['rows_imported'] ) ? (int) $result['rows_imported'] : $db_rows_imported,
							'current_table_name'          => isset( $result['current_table_name'] ) ? (string) $result['current_table_name'] : '',
							'current_table_rows_expected' => isset( $result['current_expected_rows'] ) ? (int) $result['current_expected_rows'] : 0,
						),
					)
				);
				if ( $allow_spawn ) {
					$this->release_restore_lock();
					$this->helper->spawn_restore_request( $restore_id, $filename, $components );
				}
				return true;
			}

			// Immediately update state to show post-import processing
			// This state update happens BEFORE cache flush to ensure the frontend
			// sees the transition even if cache operations cause issues
			$this->update_state( $restore_id, array(
				'current_step' => 'database',
				'message'      => __( 'Finalizing database import', 'admin-site-enhancements' ),
				'progress'     => 89,
				'sub_progress' => array(
					'label'   => 'finalizing',
					'current' => $manifest_table_count,
					'total'   => $manifest_table_count,
				),
			) );

			// Restore Freemius license options after database restore
			// This ensures ASE Pro license remains active after restore completes
			if ( $freemius_saved ) {
				$this->restore_freemius_options( $this->freemius_temp_file );
			}

			// Restore target-site backup operation logs (discard archive snapshot).
			if ( ! empty( $backup_logs_preserve_file ) ) {
				$this->restore_preserved_backup_logs( $backup_logs_preserve_file );
			}

			// Add a brief delay to ensure state file is written before cache flush
			usleep( 100000 ); // 100ms

			// Flush rewrite rules and clear object cache immediately after database restore
			// This prevents stale cache issues in subsequent update_state() calls and page reload
			flush_rewrite_rules();
			wp_cache_flush();

			// Clear specific WordPress core caches that wp_cache_flush() might miss
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );

			// Get verification result from import
			$verification = isset( $result['verification'] ) ? $result['verification'] : array();
			$was_verified = ! empty( $verification['verified'] );
			$has_issues   = ! empty( $verification['mismatched'] );

			// Update state with database restore completion stats
			// Use manifest values (from backup operation) for accurate, consistent display
			$tables_restored = $manifest_table_count > 0 ? $manifest_table_count : ( is_array( $result ) && isset( $result['tables_imported'] ) ? $result['tables_imported'] : 0 );
			$rows_restored   = $manifest_row_count > 0 ? $manifest_row_count : ( is_array( $result ) && isset( $result['rows_imported'] ) ? $result['rows_imported'] : 0 );
			$collation_remap_count  = ( is_array( $result ) && isset( $result['collation_remap_count'] ) ) ? (int) $result['collation_remap_count'] : 0;
			$collation_remap_target = ( is_array( $result ) && ! empty( $result['collation_remap_target'] ) ) ? (string) $result['collation_remap_target'] : '';

			$db_done_sub_progress = array(
				'label'           => 'done',
				'tables_restored' => $tables_restored,
				'rows_restored'   => $rows_restored,
			);
			if ( $collation_remap_count > 0 ) {
				$db_done_sub_progress['collation_remap_count']  = $collation_remap_count;
				$db_done_sub_progress['collation_remap_target'] = $collation_remap_target;
			}

			// If verification was performed, show verification status
			if ( $was_verified ) {
				// IMPORTANT: Ensure the database checkpoint has a final "done" summary (tables + rows).
				// Without this, the frontend can keep showing the prior "verifying" label even after
				// the overall restore is marked as completed.
				$this->update_state( $restore_id, array(
					'current_step' => 'database',
					// Keep progress at/below the current value so we don't suppress the verification step UI.
					'progress'     => 89,
					'sub_progress' => $db_done_sub_progress,
				) );

				$this->update_state( $restore_id, array(
					'current_step' => 'verifying',
					'message'      => __( 'Verifying database integrity', 'admin-site-enhancements' ),
					'progress'     => 88,
					'sub_progress' => array(
						'label'           => 'verifying',
						'tables_restored' => $tables_restored,
						'rows_restored'   => $rows_restored,
					),
				) );

				// Pause to show verification step in UI (1.5 seconds to avoid PHP timeout)
				usleep( 1500000 ); // 1.5 seconds

				// Update with verification result
				if ( $has_issues ) {
					// Some tables couldn't be fully restored after retries
					$mismatched_tables = array_keys( $verification['mismatched'] );

					// Record warning in restore state using migration runner naming (db_warnings/db_last_warning).
					$warn = sprintf(
						/* translators: %s: comma-separated list of table names */
						__( 'Database restore completed with warnings. Some tables may have fewer rows than expected: %s', 'admin-site-enhancements' ),
						implode( ', ', $mismatched_tables )
					);
					$warn = trim( preg_replace( '/\s+/', ' ', (string) $warn ) );
					$warn = substr( $warn, 0, 500 );

					// Append warning to db_warnings (cap to last 10), state-file-first.
					$current_state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
					if ( false === $current_state ) {
						$current_state = get_transient( 'asenha_restore_state_' . $restore_id );
					}
					$db_warnings = array();
					if ( is_array( $current_state ) && isset( $current_state['db_warnings'] ) && is_array( $current_state['db_warnings'] ) ) {
						$db_warnings = $current_state['db_warnings'];
					}
					$db_warnings[] = $warn;
					if ( count( $db_warnings ) > 10 ) {
						$db_warnings = array_slice( $db_warnings, -10 );
					}

					$this->update_state( $restore_id, array(
						'progress'     => 93,
						'db_warnings'  => $db_warnings,
						'db_last_warning' => $warn,
						'sub_progress' => array(
							'label'             => 'verified_with_warnings',
							'tables_restored'   => $tables_restored,
							'rows_restored'     => $rows_restored,
							'mismatched_tables' => $mismatched_tables,
						),
					) );

					// Log the warning
					$this->logger->log( 'restore', 'warning', $warn, array(
						'restore_id' => $restore_id,
						'mismatched' => $verification['mismatched'],
					) );

					// Show warning state for 1 second before proceeding
					usleep( 1000000 ); // 1 second
				} else {
					// All tables verified successfully
					$this->update_state( $restore_id, array(
						'progress'     => 93,
						'sub_progress' => array(
							'label'           => 'verified',
							'tables_restored' => $tables_restored,
							'rows_restored'   => $rows_restored,
						),
					) );

					// Show verified state for 0.5 second before proceeding
					usleep( 500000 ); // 0.5 seconds
				}
			} else {
				// No verification data available (older backup without per-table counts)
				$this->update_state( $restore_id, array(
					'progress'     => 93,
					'sub_progress' => $db_done_sub_progress,
				) );

				// Brief pause before proceeding to cleanup
				usleep( 500000 ); // 0.5 seconds
			}
		}

			if ( $collation_remap_count > 0 ) {
				$this->logger->log(
					'restore',
					'info',
					sprintf(
						/* translators: 1: number of collation remaps, 2: destination collation name */
						__( 'Remapped %1$d MySQL 8 collation(s) to %2$s for destination compatibility.', 'admin-site-enhancements' ),
						$collation_remap_count,
						$collation_remap_target
					),
					array(
						'restore_id'             => $restore_id,
						'collation_remap_count'  => $collation_remap_count,
						'collation_remap_target' => $collation_remap_target,
					)
				);
			}

			// Cleanup phase - Update state to completed FIRST before temp directory deletion
			// This ensures frontend receives completion signal even if delete_directory times out
			$this->update_state( $restore_id, array(
				'current_step' => 'cleanup',
				'message'      => __( 'Finalizing', 'admin-site-enhancements' ),
				'progress'     => 95,
			) );

			$this->finalize_archive_preservation_invariant( $restore_id, $temp_dir );

			// Log success before cleanup (in case cleanup fails/times out)
			$this->logger->log( 'restore', 'completed', sprintf(
				/* translators: %s: backup filename */
				__( 'Restore completed from %s', 'admin-site-enhancements' ),
				$filename
			), array(
				'restore_id' => $restore_id,
				'filename'   => $filename,
				'components' => $components,
			) );

			// Clear cron cache to ensure fresh read after database restore
			wp_cache_delete( 'cron', 'options' );

			// Schedule cleanup BEFORE attempting to delete temp directory
			// This ensures cleanup happens even if delete_directory times out
			// Store temp_dir path in state for deferred cleanup
			$restore_completion_state = array(
				'status'       => 'completed',
				'current_step' => 'completed',
				'message'      => __( 'Restore completed successfully!', 'admin-site-enhancements' ),
				'progress'     => 100,
				'completed_at' => time(),
				'cleanup_pending'      => true,
				'cleanup_completed'    => false,
				'cleanup_scheduled_at' => time(),
				// Explicitly overwrite any earlier sub-progress label (e.g. "verifying") with a final
				// database summary so the UI always shows restored tables/rows at completion.
				'sub_progress' => $db_done_sub_progress,
				'temp_dir'     => $temp_dir, // Store for deferred cleanup
			);

			if ( class_exists( '\ASENHA\Classes\Email_Delivery' ) ) {
				$email_delivery = new \ASENHA\Classes\Email_Delivery();

				if ( method_exists( $email_delivery, 'check_smtp_password_after_restore' ) ) {
					$smtp_restore_warning = $email_delivery->check_smtp_password_after_restore();

					if ( ! empty( $smtp_restore_warning ) ) {
						$restore_completion_state['db_last_warning']              = $smtp_restore_warning;
						$restore_completion_state['smtp_password_restore_warning'] = $smtp_restore_warning;
					}
				}
			}

			$this->update_state( $restore_id, $restore_completion_state );

			// Schedule cleanup after 60 seconds to allow frontend to read final state
			// and to clean up temp directory if immediate deletion fails
			$this->schedule_cleanup( $restore_id );

			// Attempt to delete temp directory immediately (non-critical, can be cleaned up later)
			$this->file_handler->delete_directory( $temp_dir );
			$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );
			$this->helper->delete_operation_secret( $restore_id, $this->backup_dir );

			return true;

		} catch ( Exception $e ) {
			// Handle error
			$this->update_state( $restore_id, array(
				'status'       => 'failed',
				'current_step' => 'error',
				'message'      => $e->getMessage(),
				'error'        => $e->getMessage(),
				'cleanup_pending'      => true,
				'cleanup_completed'    => false,
				'cleanup_scheduled_at' => time(),
			) );

			// Log failure
			if ( ! empty( $this->backup_logs_temp_file ) && file_exists( $this->backup_logs_temp_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$this->restore_preserved_backup_logs( $this->backup_logs_temp_file );
			}

			$this->logger->log( 'restore', 'failed', $e->getMessage(), array(
				'restore_id'   => $restore_id,
				'filename'     => $filename,
				'diagnostics'  => $failure_diagnostics,
			) );

			// Clean up Freemius temp file to prevent license data leakage
			if ( ! empty( $this->freemius_temp_file ) ) {
				$this->cleanup_freemius_temp_file( $this->freemius_temp_file );
			}

			// Cleanup temp directory if it exists
			$temp_dir = $this->backup_dir . '/restore_' . $restore_id;
			if ( is_dir( $temp_dir ) ) {
				$this->file_handler->delete_directory( $temp_dir );
			}
			$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );

			// Schedule cleanup after 60 seconds to allow frontend to read final state
			$this->schedule_cleanup( $restore_id );
			$this->helper->delete_operation_secret( $restore_id, $this->backup_dir );

			return new WP_Error( 'restore_failed', $e->getMessage() );
		} finally {
			$this->release_restore_lock();
		}
	}

	/**
	 * Acquire a non-blocking lock for a restore worker.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id Restore ID.
	 * @return bool True if lock acquired, false if another worker holds it.
	 */
	private function acquire_restore_lock( $restore_id ) {
		if ( empty( $this->backup_dir ) ) {
			return false;
		}

		$lock_file = $this->backup_dir . '/restore_lock_' . sanitize_file_name( $restore_id ) . '.lock';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $lock_file, 'c' );
		if ( false === $handle ) {
			return false;
		}

		// Try to acquire the lock without blocking.
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return false;
		}

		$this->restore_lock_handle = $handle;
		return true;
	}

	/**
	 * Release the restore worker lock if held.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function release_restore_lock() {
		if ( null === $this->restore_lock_handle ) {
			return;
		}

		// Release lock and close handle.
		flock( $this->restore_lock_handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $this->restore_lock_handle );
		$this->restore_lock_handle = null;
	}

	/**
	 * Get all Freemius options from the database
	 *
	 * Retrieves all Freemius-related options including:
	 * - Options starting with fs_ (license data, account info, etc.)
	 * - Freemius transients (_transient_fs%, _site_transient_fs%)
	 * - Transient timeouts (_transient_timeout_fs%, _site_transient_timeout_fs%)
	 *
	 * This comprehensive capture ensures license state is fully preserved
	 * during database restore operations.
	 *
	 * @since 8.7.0
	 * @return array Array of option rows with option_name, option_value, and autoload.
	 */
	private function get_freemius_options() {
		global $wpdb;

		// Capture all Freemius-related options and transients
		// This includes:
		// - fs_accounts, fs_api_cache, fs_sticky_optin_*, etc. (main options)
		// - _transient_fs_* (cached license validation, API responses)
		// - _transient_timeout_fs_* (transient expiration times)
		// - _site_transient_fs_* (network-level transients)
		// - _site_transient_timeout_fs_* (network transient expirations)
		// Note: Using | as ESCAPE character to properly escape underscores in LIKE patterns
		$options = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT option_name, option_value, autoload FROM {$wpdb->options} 
			 WHERE option_name LIKE 'fs|_%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_timeout|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_timeout|_fs%' ESCAPE '|'",
			ARRAY_A
		);

		return ! empty( $options ) ? $options : array();
	}

	/**
	 * Clear all Freemius data from the restored database
	 *
	 * Deletes all Freemius-related options and transients from the database.
	 * This should be called AFTER database restore but BEFORE restoring
	 * the saved Freemius options. This prevents stale data from the backup
	 * (such as cached license validation results) from interfering with
	 * the freshly restored license options.
	 *
	 * @since 8.7.0
	 * @return int|false Number of rows deleted, or false on error.
	 */
	private function clear_freemius_data_from_restored_db() {
		global $wpdb;

		// Delete all Freemius options and transients from the restored database
		// This removes any stale data that could conflict with the preserved options
		// Note: Using | as ESCAPE character to properly escape underscores in LIKE patterns
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"DELETE FROM {$wpdb->options} 
			 WHERE option_name LIKE 'fs|_%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_timeout|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_timeout|_fs%' ESCAPE '|'"
		);

		return $result;
	}

	/**
	 * Save Freemius options to a secure temporary file
	 *
	 * Saves the current Freemius license and account options to a JSON file
	 * with restrictive permissions (0600) to prevent unauthorized access.
	 *
	 * @since 8.7.0
	 * @param string $file_path Path to save the options file.
	 * @return bool True on success, false on failure or if no options found.
	 */
	private function save_freemius_options( $file_path ) {
		$options = $this->get_freemius_options();

		if ( empty( $options ) ) {
			return false;
		}

		// Write to file - use wp_json_encode for safe encoding
		$result = file_put_contents( $file_path, wp_json_encode( $options ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false !== $result ) {
			// Set restrictive permissions - owner read/write only
			chmod( $file_path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}

		return false !== $result;
	}

	/**
	 * Restore Freemius options from the temporary file
	 *
	 * Reads the saved Freemius options from file and restores them to the database.
	 * Before restoring, clears any conflicting Freemius data from the restored
	 * database to prevent stale cached license data from interfering.
	 * The file is immediately deleted after reading for security.
	 * Uses direct database operations to bypass caches.
	 *
	 * @since 8.7.0
	 * @param string $file_path Path to the saved options file.
	 * @return bool True on success, false on failure.
	 */
	private function restore_freemius_options( $file_path ) {
		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		// Read the file contents
		$data = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// Immediately delete the sensitive file before any other operations
		$this->cleanup_freemius_temp_file( $file_path );

		if ( empty( $data ) ) {
			return false;
		}

		$options = json_decode( $data, true );

		if ( empty( $options ) || ! is_array( $options ) ) {
			return false;
		}

		global $wpdb;

		// Clear any conflicting Freemius data from the restored database
		// This removes stale license cache/transients that could interfere
		// with the freshly restored license options
		$this->clear_freemius_data_from_restored_db();

		foreach ( $options as $option ) {
			if ( empty( $option['option_name'] ) ) {
				continue;
			}

			// Use direct DB insert to bypass caches and ensure the option is set
			// We use INSERT since we just cleared all Freemius data
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->options,
				array(
					'option_name'  => $option['option_name'],
					'option_value' => $option['option_value'],
					'autoload'     => isset( $option['autoload'] ) ? $option['autoload'] : 'yes',
				),
				array( '%s', '%s', '%s' )
			);
		}

		// Clear all option caches to ensure Freemius reads fresh data
		wp_cache_flush();

		return true;
	}

	/**
	 * Save backup operation logs to a secure temporary file before database restore.
	 *
	 * @since 8.8.2
	 *
	 * @param string $file_path Path to save the logs file.
	 * @return bool True on success, false on failure.
	 */
	private function save_backup_logs_for_restore( $file_path ) {
		$rows = $this->logger->export_rows_for_preservation();
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		$result = file_put_contents( $file_path, wp_json_encode( $rows ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false !== $result ) {
			chmod( $file_path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}

		return false !== $result;
	}

	/**
	 * Restore preserved backup operation logs from the temporary file.
	 *
	 * @since 8.8.2
	 *
	 * @param string $file_path Path to the saved logs file.
	 * @return bool True on success, false on failure.
	 */
	private function restore_preserved_backup_logs( $file_path ) {
		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		$data = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->cleanup_backup_logs_temp_file( $file_path );

		if ( false === $data || '' === $data ) {
			return false;
		}

		$rows = json_decode( $data, true );
		if ( ! is_array( $rows ) ) {
			return false;
		}

		return $this->logger->replace_with_preserved_rows( $rows );
	}

	/**
	 * Clean up the backup logs temporary preservation file.
	 *
	 * @since 8.8.2
	 *
	 * @param string $file_path Path to the temporary file.
	 * @return void
	 */
	private function cleanup_backup_logs_temp_file( $file_path ) {
		if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $file_path );
		}
	}

	/**
	 * Select a safe subset of extraction failure diagnostics for logging.
	 *
	 * @since 8.7.0
	 *
	 * @param mixed $error_data WP_Error data.
	 * @return array
	 */
	private function filter_extraction_failure_diagnostics( $error_data ) {
		if ( ! is_array( $error_data ) ) {
			return array();
		}

		$allowed_keys = array(
			'entry',
			'destination',
			'target_path',
			'zip_status',
			'detail',
			'target_dir',
			'destination_root',
			'blocker_type',
			'blocker_path',
			'blocker_exists',
			'mkdir_attempts',
			'mkdir_last_php_warning',
			'nearest_existing_ancestor',
			'nearest_existing_ancestor_writable',
		);
		$diagnostics = array();
		foreach ( $allowed_keys as $key ) {
			if ( ! array_key_exists( $key, $error_data ) ) {
				continue;
			}

			$value = is_scalar( $error_data[ $key ] ) ? (string) $error_data[ $key ] : '';
			if ( '' === $value ) {
				continue;
			}

			if ( 'mkdir_last_php_warning' === $key && strlen( $value ) > 500 ) {
				$value = substr( $value, 0, 497 ) . '...';
			}

			$diagnostics[ $key ] = $value;
		}

		return $diagnostics;
	}

	/**
	 * Clean up the Freemius temporary file
	 *
	 * Securely deletes the temporary file containing Freemius options.
	 * This should be called on both success and failure paths.
	 *
	 * @since 8.7.0
	 * @param string $file_path Path to the temporary file.
	 * @return void
	 */
	private function cleanup_freemius_temp_file( $file_path ) {
		if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $file_path );
		}
	}

	/**
	 * Retrieve one remote backup artifact into the restore working directory.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id            Restore ID.
	 * @param array  $state                 Current restore state.
	 * @param string $source_location_id    Remote location ID.
	 * @param string $source_location_label Remote location label.
	 * @param string $artifact_name         Backup artifact basename.
	 * @param string $local_path            Local destination path.
	 * @param string $offset_key            Restore state key for the resume offset.
	 * @param int    $progress_start        Progress range start.
	 * @param int    $progress_end          Progress range end.
	 * @param int    $expected_size         Expected remote size.
	 * @param array  $extra_state           Extra state values to persist.
	 * @param bool   $allow_spawn           Whether to spawn the next async tick.
	 * @param string $restore_filename      Selected restore filename.
	 * @param array  $components            Restore components.
	 * @param int    $display_base_bytes    Bytes completed before this artifact for aggregate UI.
	 * @param int    $display_total_bytes   Aggregate bytes for UI.
	 * @return bool True when the artifact is fully retrieved, false when another tick was spawned.
	 * @throws Exception When retrieval fails.
	 */
	private function retrieve_remote_restore_artifact( $restore_id, $state, $source_location_id, $source_location_label, $artifact_name, $local_path, $offset_key, $progress_start, $progress_end, $expected_size = 0, $extra_state = array(), $allow_spawn = true, $restore_filename = '', $components = array(), $display_base_bytes = 0, $display_total_bytes = 0 ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Remote_Retriever' ) ) {
			throw new Exception( __( 'Remote restore is not available.', 'admin-site-enhancements' ) );
		}

		$artifact_name       = $this->helper->sanitize_backup_filename_basename( (string) $artifact_name );
		$source_location_id  = sanitize_text_field( (string) $source_location_id );
		$offset_key          = sanitize_key( (string) $offset_key );
		$expected_size       = max( 0, (int) $expected_size );
		$display_base_bytes  = max( 0, (int) $display_base_bytes );
		$display_total_bytes = max( 0, (int) $display_total_bytes );
		$extra_state         = is_array( $extra_state ) ? $extra_state : array();

		if ( '' === $artifact_name || '' === $source_location_id || '' === $local_path || '' === $offset_key ) {
			throw new Exception( __( 'Invalid remote retrieve parameters.', 'admin-site-enhancements' ) );
		}

		$this->update_state(
			$restore_id,
			array_merge(
				$extra_state,
				array(
					'current_step' => 'retrieving',
					'message'      => __( 'Resolving remote backup', 'admin-site-enhancements' ),
					'progress'     => max( 5, (int) $progress_start ),
					'sub_progress' => array(
						'label'          => 'resolving',
						'location_label' => $source_location_label,
					),
				)
			)
		);

		if ( $expected_size <= 0 ) {
			$expected_size = $this->get_indexed_restore_artifact_size( $artifact_name );
		}

		$retriever = new ASENHA_Site_Backup_Remote_Retriever();
		$stat      = $retriever->stat_artifact( $source_location_id, $artifact_name, $expected_size );
		if ( is_wp_error( $stat ) ) {
			throw new Exception( $stat->get_error_message() );
		}

		$total_bytes = isset( $stat['size'] ) ? max( 0, (int) $stat['size'] ) : 0;
		if ( $total_bytes <= 0 ) {
			throw new Exception( __( 'Remote backup file is empty.', 'admin-site-enhancements' ) );
		}

		$offset     = isset( $state[ $offset_key ] ) ? max( 0, (int) $state[ $offset_key ] ) : 0;
		$local_size = $this->get_local_file_size( $local_path );
		if ( $local_size > 0 && $local_size < $total_bytes ) {
			$offset = min( $total_bytes, $local_size );
		} elseif ( $local_size >= $total_bytes ) {
			$offset = $total_bytes;
		} elseif ( $local_size <= 0 ) {
			$offset = 0;
		}

		$ui_total   = $display_total_bytes > 0 ? $display_total_bytes : $total_bytes;
		$ui_current = $display_base_bytes + $offset;
		$progress   = $this->calculate_remote_retrieve_progress( $progress_start, $progress_end, $ui_current, $ui_total );

		$state_update = array_merge(
			$extra_state,
			array(
				'current_step' => 'retrieving',
				'message'      => __( 'Retrieving archive', 'admin-site-enhancements' ),
				'progress'     => $progress,
				$offset_key    => $offset,
				'sub_progress' => array(
					'label'          => 'downloading',
					'current'        => $ui_current,
					'total'          => $ui_total,
					'location_label' => $source_location_label,
				),
			)
		);
		$this->update_state( $restore_id, $state_update );

		if ( $offset >= $total_bytes ) {
			return true;
		}

		$byte_budget = function_exists( 'asenha_site_backup_get_remote_retrieve_byte_budget' )
			? asenha_site_backup_get_remote_retrieve_byte_budget()
			: 8 * 1024 * 1024;
		$time_budget = function_exists( 'asenha_site_backup_get_remote_retrieve_time_budget' )
			? asenha_site_backup_get_remote_retrieve_time_budget()
			: 20;
		$gdrive_key  = $offset_key . '_gdrive_file_id';
		$gdrive_id   = isset( $state[ $gdrive_key ] ) ? sanitize_text_field( (string) $state[ $gdrive_key ] ) : '';

		$result = $retriever->download_artifact_chunked(
			$source_location_id,
			$artifact_name,
			$local_path,
			$offset,
			$byte_budget,
			$time_budget,
			$total_bytes,
			$gdrive_id
		);
		if ( is_wp_error( $result ) ) {
			throw new Exception( $result->get_error_message() );
		}

		$next_offset = isset( $result['next_offset'] ) ? max( 0, (int) $result['next_offset'] ) : $offset;
		$done        = ! empty( $result['done'] );
		if ( isset( $result['total_bytes'] ) ) {
			$effective_total = max( 0, (int) $result['total_bytes'] );
			if ( $effective_total > 0 ) {
				$total_bytes = $effective_total;
			}
		}
		if ( $done ) {
			$next_offset = $total_bytes;
		}

		$ui_total   = $display_total_bytes > 0 ? $display_total_bytes : $total_bytes;
		$ui_current = $display_base_bytes + $next_offset;
		$state_update = array(
			$offset_key    => $next_offset,
			'progress'     => $this->calculate_remote_retrieve_progress( $progress_start, $progress_end, $ui_current, $ui_total ),
			'sub_progress' => array(
				'label'          => $done ? 'done' : 'downloading',
				'current'        => $ui_current,
				'total'          => $ui_total,
				'location_label' => $source_location_label,
			),
		);
		if ( $done ) {
			$state_update['completed_stats'] = array(
				'retrieving' => array(
					'label'          => 'done',
					'current'        => $ui_total,
					'total'          => $ui_total,
					'location_label' => $source_location_label,
				),
			);
		}
		if ( ! empty( $result['gdrive_file_id'] ) ) {
			$state_update[ $gdrive_key ] = sanitize_text_field( (string) $result['gdrive_file_id'] );
		}
		$this->update_state( $restore_id, $state_update );

		if ( ! $done ) {
			if ( $allow_spawn ) {
				$this->release_restore_lock();
				$this->helper->spawn_restore_request( $restore_id, $restore_filename, $components );
			}
			return false;
		}

		return true;
	}

	/**
	 * Ensure archive preservation has been applied before a restore is completed.
	 *
	 * @since 8.8.2
	 *
	 * @param string $restore_id Restore ID.
	 * @param string $temp_dir   Restore temp directory.
	 * @return array<string,mixed> Finalization stats.
	 */
	private function finalize_archive_preservation_invariant( $restore_id, $temp_dir = '' ) {
		$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		if ( false === $state || ! is_array( $state ) ) {
			$state = $this->helper->find_restore_state_file( $restore_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			$state = get_transient( 'asenha_restore_state_' . $restore_id );
		}

		$has_archives_snapshot = is_array( $state ) && ! empty( $state['archives_index_preservation'] ) && is_array( $state['archives_index_preservation'] );
		$has_source_snapshot   = is_array( $state ) && ! empty( $state['source_archive_preservation'] ) && is_array( $state['source_archive_preservation'] );
		if ( ! $has_archives_snapshot && ! $has_source_snapshot ) {
			return array(
				'finalized' => false,
				'warning'   => '',
			);
		}

		$archives_result = $this->preserve_archives_index_after_restore( $restore_id );
		$source_result   = $this->preserve_source_archive_after_restore( $restore_id, $temp_dir );

		$archives_result = is_array( $archives_result ) ? $archives_result : array();
		$remote_expected = isset( $archives_result['remote_expected_count'] ) ? max( 0, (int) $archives_result['remote_expected_count'] ) : 0;
		$remote_preserved = isset( $archives_result['remote_preserved_count'] ) ? max( 0, (int) $archives_result['remote_preserved_count'] ) : 0;
		$warning = '';

		if ( $has_archives_snapshot && $remote_expected > 0 && $remote_preserved <= 0 ) {
			$warning = __( 'Restore completed, but remote archive index preservation could not confirm any remote archive entries were re-merged.', 'admin-site-enhancements' );
			$this->logger->log(
				'restore',
				'warning',
				$warning,
				array(
					'restore_id'      => $restore_id,
					'remote_expected' => $remote_expected,
				)
			);
		}

		$updates = array(
			'archive_preservation_finalized'    => true,
			'archive_preservation_finalized_at' => time(),
			'archive_preservation_result'       => array(
				'archives' => $archives_result,
				'source'   => (bool) $source_result,
			),
		);
		if ( '' !== $warning ) {
			$updates['archive_preservation_warning'] = $warning;
		}

		$this->update_private_restore_state_file( $restore_id, $updates );

		if ( '' !== $warning ) {
			$this->update_state( $restore_id, array(
				'db_last_warning' => $warning,
			) );
		}

		return array(
			'finalized'        => true,
			'warning'          => $warning,
			'archives_result'  => $archives_result,
			'source_preserved' => (bool) $source_result,
		);
	}

	/**
	 * Merge the pre-restore archive index back after DB import.
	 *
	 * @since 8.8.2
	 *
	 * @param string $restore_id Restore ID.
	 * @return array<string,mixed> Merge result.
	 */
	private function preserve_archives_index_after_restore( $restore_id ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return array(
				'preserved_count'        => 0,
				'remote_preserved_count' => 0,
				'remote_expected_count'  => 0,
			);
		}

		$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		if ( false === $state || ! is_array( $state ) ) {
			$state = $this->helper->find_restore_state_file( $restore_id );
		}
		if ( false === $state || ! is_array( $state ) ) {
			$state = get_transient( 'asenha_restore_state_' . $restore_id );
		}

		$context = array();
		if ( is_array( $state ) && ! empty( $state['archives_index_preservation'] ) && is_array( $state['archives_index_preservation'] ) ) {
			$context = $this->sanitize_archives_index_preservation_context( $state['archives_index_preservation'] );
		}
		if ( empty( $context['archives'] ) || ! is_array( $context['archives'] ) ) {
			return array(
				'preserved_count'        => 0,
				'remote_preserved_count' => 0,
				'remote_expected_count'  => 0,
			);
		}

		$restored_locations = array();
		if ( ! empty( $context['remote_locations'] ) && is_array( $context['remote_locations'] ) && class_exists( 'ASENHA_Site_Backup_Locations' ) ) {
			$locations_store = new ASENHA_Site_Backup_Locations();
			if ( method_exists( $locations_store, 'merge_preserved_remote_locations' ) ) {
				$restored_locations = $locations_store->merge_preserved_remote_locations( $context['remote_locations'] );
			}
		}

		$index                  = new ASENHA_Site_Backup_Archives_Index();
		$entries_to_merge       = array();
		$skipped_local          = array();
		$remote_expected        = array();

		foreach ( $context['archives'] as $filename => $archive_context ) {
			if ( ! is_array( $archive_context ) ) {
				continue;
			}

			$archive_context = $this->sanitize_source_archive_preservation_context( $archive_context );
			if ( empty( $archive_context ) || empty( $archive_context['filename'] ) ) {
				continue;
			}

			$filename  = $this->helper->sanitize_backup_filename_basename( (string) $archive_context['filename'] );
			$locations = isset( $archive_context['locations'] ) && is_array( $archive_context['locations'] ) ? $archive_context['locations'] : array();
			if ( '' === $filename || empty( $locations ) ) {
				continue;
			}

			foreach ( $locations as $location_id => $present ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' !== $location_id && 'local' !== $location_id && ! empty( $present ) ) {
					$remote_expected[ $filename . '@' . $location_id ] = true;
				}
			}

			if ( ! empty( $locations['local'] ) ) {
				if ( $this->preserve_local_source_archive_artifacts( $archive_context ) ) {
					$locations['local'] = true;
				} else {
					unset( $locations['local'] );
					$skipped_local[] = $filename;
				}
			}

			$locations = array_filter( $locations );
			if ( empty( $locations ) ) {
				continue;
			}

			$size       = isset( $archive_context['size'] ) ? max( 0, (int) $archive_context['size'] ) : 0;
			$created_at = isset( $archive_context['created_at'] ) ? max( 0, (int) $archive_context['created_at'] ) : time();
			$artifacts  = isset( $archive_context['artifacts'] ) && is_array( $archive_context['artifacts'] ) ? $archive_context['artifacts'] : array( $filename );
			$parts      = isset( $archive_context['multipart_parts'] ) && is_array( $archive_context['multipart_parts'] ) ? $archive_context['multipart_parts'] : array();
			$meta       = isset( $archive_context['meta'] ) && is_array( $archive_context['meta'] ) ? $archive_context['meta'] : array();

			$entries_to_merge[] = array(
				'filename'        => $filename,
				'size'            => $size,
				'created_at'      => $created_at,
				'locations'       => $locations,
				'artifacts'       => $artifacts,
				'multipart_parts' => $parts,
				'meta'            => $meta,
			);
		}

		$merge_result = array(
			'preserved_count'        => 0,
			'remote_preserved_count' => 0,
			'preserved'              => array(),
			'remote_preserved'       => array(),
		);
		if ( ! empty( $entries_to_merge ) ) {
			if ( method_exists( $index, 'merge_preserved_archive_entries' ) ) {
				$merge_result = $index->merge_preserved_archive_entries( $entries_to_merge );
			} else {
				foreach ( $entries_to_merge as $entry ) {
					$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
					foreach ( array_keys( $locations ) as $location_id ) {
						$location_id = sanitize_text_field( (string) $location_id );
						if ( '' === $location_id ) {
							continue;
						}
						$index->record_backup_present_in_location(
							$location_id,
							isset( $entry['filename'] ) ? (string) $entry['filename'] : '',
							isset( $entry['size'] ) ? (int) $entry['size'] : 0,
							isset( $entry['created_at'] ) ? (int) $entry['created_at'] : time(),
							isset( $entry['artifacts'] ) ? (array) $entry['artifacts'] : array(),
							isset( $entry['multipart_parts'] ) ? (array) $entry['multipart_parts'] : array(),
							isset( $entry['meta'] ) ? (array) $entry['meta'] : array()
						);
					}
				}
			}
		}

		$preserved_count        = isset( $merge_result['preserved_count'] ) ? max( 0, (int) $merge_result['preserved_count'] ) : 0;
		$remote_preserved_count = isset( $merge_result['remote_preserved_count'] ) ? max( 0, (int) $merge_result['remote_preserved_count'] ) : 0;

		$updated_context = array_merge(
			$context,
			array(
				'preserved_at'       => time(),
				'preserved_count'    => $preserved_count,
				'remote_preserved_count' => $remote_preserved_count,
				'remote_expected_count'  => count( $remote_expected ),
				'skipped_local'      => array_values( array_unique( $skipped_local ) ),
				'restored_locations' => is_array( $restored_locations ) ? $restored_locations : array(),
			)
		);

		$this->update_private_restore_state_file( $restore_id, array(
			'archives_index_preservation' => $updated_context,
		) );

		return array_merge(
			$merge_result,
			array(
				'remote_expected_count' => count( $remote_expected ),
				'skipped_local'         => array_values( array_unique( $skipped_local ) ),
				'restored_locations'    => is_array( $restored_locations ) ? $restored_locations : array(),
			)
		);
	}

	/**
	 * Re-register the source archive after DB restore may have rolled back the index.
	 *
	 * @since 8.8.2
	 *
	 * @param string $restore_id Restore ID.
	 * @param string $temp_dir   Restore temp directory, used only to enrich remote multipart metadata.
	 * @return bool True when at least one location was preserved.
	 */
	private function preserve_source_archive_after_restore( $restore_id, $temp_dir = '' ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return false;
		}

		$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		if ( false === $state || ! is_array( $state ) ) {
			$state = get_transient( 'asenha_restore_state_' . $restore_id );
		}

		$context = array();
		if ( is_array( $state ) && ! empty( $state['source_archive_preservation'] ) && is_array( $state['source_archive_preservation'] ) ) {
			$context = $this->sanitize_source_archive_preservation_context( $state['source_archive_preservation'] );
		}
		if ( empty( $context ) ) {
			return false;
		}

		$temp_dir = (string) $temp_dir;
		if ( '' !== $temp_dir && is_dir( $temp_dir ) ) {
			$context = $this->sanitize_source_archive_preservation_context(
				$this->enrich_preservation_context_from_local_artifact( $context, $temp_dir )
			);
		}

		$locations = isset( $context['locations'] ) && is_array( $context['locations'] ) ? $context['locations'] : array();
		$filename  = isset( $context['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $context['filename'] ) : '';
		if ( '' === $filename || empty( $locations ) ) {
			return false;
		}

		$local_preserved = null;
		if ( ! empty( $locations['local'] ) || ! empty( $context['has_local_source'] ) ) {
			$local_preserved = $this->preserve_local_source_archive_artifacts( $context );
			if ( $local_preserved ) {
				$locations['local'] = true;
			} else {
				unset( $locations['local'] );
			}
		}

		$source_location_id = isset( $context['source_location_id'] ) ? sanitize_text_field( (string) $context['source_location_id'] ) : '';
		if ( '' !== $source_location_id && 'local' !== $source_location_id ) {
			$locations[ $source_location_id ] = true;
		}

		$locations = array_filter( $locations );
		if ( empty( $locations ) ) {
			$this->logger->log(
				'restore',
				'warning',
				__( 'Restore source archive could not be preserved in the archive index.', 'admin-site-enhancements' ),
				array(
					'restore_id' => $restore_id,
					'filename'   => $filename,
				)
			);
			return false;
		}

		$index      = new ASENHA_Site_Backup_Archives_Index();
		$size       = isset( $context['size'] ) ? max( 0, (int) $context['size'] ) : 0;
		$created_at = isset( $context['created_at'] ) ? max( 0, (int) $context['created_at'] ) : time();
		$artifacts  = isset( $context['artifacts'] ) && is_array( $context['artifacts'] ) ? $context['artifacts'] : array( $filename );
		$parts      = isset( $context['multipart_parts'] ) && is_array( $context['multipart_parts'] ) ? $context['multipart_parts'] : array();
		$meta       = isset( $context['meta'] ) && is_array( $context['meta'] ) ? $context['meta'] : array();

		foreach ( array_keys( $locations ) as $location_id ) {
			$location_id = sanitize_text_field( (string) $location_id );
			if ( '' === $location_id ) {
				continue;
			}

			$index->record_backup_present_in_location(
				$location_id,
				$filename,
				$size,
				$created_at,
				$artifacts,
				$parts,
				$meta
			);
		}

		$this->update_state( $restore_id, array(
			'source_archive_preservation' => array_merge(
				$context,
				array(
					'locations'       => $locations,
					'local_preserved' => $local_preserved,
					'preserved_at'    => time(),
				)
			),
		) );

		return true;
	}

	/**
	 * Copy local source archive artifacts into the current backup directory if needed.
	 *
	 * @since 8.8.2
	 *
	 * @param array<string,mixed> $context Source archive preservation context.
	 * @return bool True when the local artifacts are present in the current backup directory.
	 */
	private function preserve_local_source_archive_artifacts( $context ) {
		$context  = is_array( $context ) ? $context : array();
		$filename = isset( $context['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $context['filename'] ) : '';
		if ( '' === $filename ) {
			return false;
		}

		$source_dir = (string) $this->backup_dir;
		$target_dir = (string) $this->helper->get_backup_directory();
		if ( '' === $source_dir || '' === $target_dir || ! is_dir( $source_dir ) ) {
			return false;
		}

		$artifacts   = isset( $context['artifacts'] ) && is_array( $context['artifacts'] ) ? $context['artifacts'] : array( $filename );
		$artifacts[] = $filename;
		$artifacts   = array_values( array_unique( array_filter( array_map( array( $this->helper, 'sanitize_backup_filename_basename' ), $artifacts ) ) ) );
		if ( empty( $artifacts ) ) {
			return false;
		}

		$create_result = $this->helper->create_backup_directory();
		if ( is_wp_error( $create_result ) ) {
			$this->logger->log(
				'restore',
				'warning',
				$create_result->get_error_message(),
				array(
					'filename' => $filename,
				)
			);
			return false;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return false;
		}

		$source_real = realpath( $source_dir );
		$target_real = realpath( $target_dir );
		if ( false === $source_real || false === $target_real ) {
			return false;
		}

		$source_real = rtrim( wp_normalize_path( $source_real ), '/' );
		$target_real = rtrim( wp_normalize_path( $target_real ), '/' );
		$missing     = array();

		foreach ( $artifacts as $artifact ) {
			$artifact = $this->helper->sanitize_backup_filename_basename( (string) $artifact );
			if ( '' === $artifact ) {
				continue;
			}

			$source_path = trailingslashit( $source_real ) . $artifact;
			$target_path = trailingslashit( $target_real ) . $artifact;
			if ( ! file_exists( $source_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$missing[] = $artifact;
				continue;
			}

			if ( wp_normalize_path( $source_path ) === wp_normalize_path( $target_path ) ) {
				continue;
			}

			$copied = $wp_filesystem->copy( $source_path, $target_path, true );
			if ( false === $copied ) {
				$missing[] = $artifact;
			}
		}

		if ( ! empty( $missing ) ) {
			$this->logger->log(
				'restore',
				'warning',
				__( 'One or more source archive artifacts could not be preserved after restore.', 'admin-site-enhancements' ),
				array(
					'filename'          => $filename,
					'missing_artifacts' => array_values( array_unique( $missing ) ),
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Get an artifact size from the archives index.
	 *
	 * @since 8.7.0
	 *
	 * @param string $artifact_name Backup artifact basename.
	 * @return int
	 */
	private function get_indexed_restore_artifact_size( $artifact_name ) {
		$artifact_name = $this->helper->sanitize_backup_filename_basename( (string) $artifact_name );
		if ( '' === $artifact_name || ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return 0;
		}

		// Multipart metadata files store logical archive size in the index, not object size.
		$meta_suffix = '.parts.json';
		if ( $meta_suffix === substr( $artifact_name, -strlen( $meta_suffix ) ) ) {
			return 0;
		}

		$index   = new ASENHA_Site_Backup_Archives_Index();
		$backups = $index->get_backups();
		if ( ! is_array( $backups ) || empty( $backups[ $artifact_name ] ) || ! is_array( $backups[ $artifact_name ] ) ) {
			return 0;
		}

		return isset( $backups[ $artifact_name ]['size'] ) ? max( 0, (int) $backups[ $artifact_name ]['size'] ) : 0;
	}

	/**
	 * Calculate progress for remote retrieval.
	 *
	 * @since 8.7.0
	 *
	 * @param int $start   Progress start.
	 * @param int $end     Progress end.
	 * @param int $current Current bytes.
	 * @param int $total   Total bytes.
	 * @return int
	 */
	private function calculate_remote_retrieve_progress( $start, $end, $current, $total ) {
		$start   = max( 0, (int) $start );
		$end     = max( $start, (int) $end );
		$current = max( 0, (int) $current );
		$total   = max( 1, (int) $total );

		return (int) min( $end, $start + ( ( $current / $total ) * ( $end - $start ) ) );
	}

	/**
	 * Get a local file size, returning zero when unavailable.
	 *
	 * @since 8.7.0
	 *
	 * @param string $file_path File path.
	 * @return int
	 */
	private function get_local_file_size( $file_path ) {
		$file_path = (string) $file_path;
		if ( '' === $file_path || ! file_exists( $file_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return 0;
		}

		return max( 0, (int) filesize( $file_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filesize
	}

	/**
	 * Update restore state
	 *
	 * Saves state to both transient (database) and file.
	 * The file-based state persists through database restoration,
	 * ensuring the frontend can track progress even after the
	 * database is replaced.
	 *
	 * Uses the cached backup_dir to ensure the state file is always written
	 * to the same location, even after database restore changes the options.
	 *
	 * @param string $restore_id Restore ID.
	 * @param array  $updates    State updates.
	 */
	private function update_state( $restore_id, $updates ) {
		// State-file-first: use the persisted file as the primary source of truth,
		// with transient reads as best-effort fallback.
		$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		if ( false === $state ) {
			$state = get_transient( 'asenha_restore_state_' . $restore_id );
		}

		if ( false === $state || ! is_array( $state ) ) {
			// Initialize minimal state if neither exists
			$state = array(
				'id'         => $restore_id,
				'status'     => 'running',
				'started_at' => time(),
			);
		}

		// Add last_update timestamp to every state update
		// This allows frontend to detect stale/stuck states
		$updates['last_update'] = time();

		// Prevent progress regression (helps keep UI smooth when chunked restore starts new requests).
		if ( isset( $updates['progress'], $state['progress'] ) && is_numeric( $updates['progress'] ) && is_numeric( $state['progress'] ) ) {
			$updates['progress'] = max( (int) $updates['progress'], (int) $state['progress'] );
		}

		if ( isset( $updates['completed_stats'] ) && is_array( $updates['completed_stats'] ) ) {
			$existing_completed_stats = ( isset( $state['completed_stats'] ) && is_array( $state['completed_stats'] ) ) ? $state['completed_stats'] : array();
			$updates['completed_stats'] = array_replace_recursive( $existing_completed_stats, $updates['completed_stats'] );
		}

		$state = array_merge( $state, $updates );

		// Save to transient (may fail after database restore, but that's okay).
		// Keep restore-only bookkeeping with encrypted remote config out of wp_options.
		$transient_state = $state;
		unset( $transient_state['archives_index_preservation'] );
		set_transient( 'asenha_restore_state_' . $restore_id, $transient_state, HOUR_IN_SECONDS );

		// Always save to file as well using cached backup_dir - this persists through database restore
		$this->helper->save_restore_state_file( $restore_id, $state, $this->backup_dir );

		// Mirror coarse progress to a tokenized, web-accessible JSON file under wp-content.
		// This allows the browser to keep polling progress even when WordPress/admin-ajax.php
		// is temporarily unavailable during database restore (core tables being replaced).
		if ( ! empty( $state['public_progress_relpath'] ) && is_string( $state['public_progress_relpath'] ) ) {
			$public_payload = array(
				'id'           => $restore_id,
				'status'       => isset( $state['status'] ) ? sanitize_text_field( (string) $state['status'] ) : 'running',
				'progress'     => isset( $state['progress'] ) ? (int) $state['progress'] : 0,
				'current_step' => isset( $state['current_step'] ) ? sanitize_text_field( (string) $state['current_step'] ) : '',
				'last_update'  => isset( $state['last_update'] ) ? (int) $state['last_update'] : time(),
			);

			// Mirror safe message/error/warning fields (parity with migration runner public JSON).
			// Do NOT include secrets, tokens, filesystem paths, or credentials.
			if ( ! empty( $state['message'] ) && is_string( $state['message'] ) ) {
				$msg = trim( preg_replace( '/\s+/', ' ', (string) $state['message'] ) );
				$public_payload['message'] = substr( $msg, 0, 200 );
			}
			if ( isset( $state['error'] ) && is_string( $state['error'] ) ) {
				$err = trim( preg_replace( '/\s+/', ' ', (string) $state['error'] ) );
				$public_payload['error'] = substr( $err, 0, 800 );
			}
			if ( ! empty( $state['db_last_warning'] ) && is_string( $state['db_last_warning'] ) ) {
				$warn = trim( preg_replace( '/\s+/', ' ', (string) $state['db_last_warning'] ) );
				$public_payload['warning'] = substr( $warn, 0, 300 );
			}

			if ( isset( $state['sub_progress'] ) && is_array( $state['sub_progress'] ) ) {
				$sub_progress = $state['sub_progress'];
				$public_sub   = array();

			if ( isset( $sub_progress['label'] ) ) {
				$public_sub['label'] = sanitize_text_field( (string) $sub_progress['label'] );
			}
			if ( isset( $sub_progress['current'] ) ) {
				$public_sub['current'] = (int) $sub_progress['current'];
			}
			if ( isset( $sub_progress['total'] ) ) {
				$public_sub['total'] = (int) $sub_progress['total'];
			}
			// Mirror preparation phase fields for the UI (static polling fallback).
			if ( isset( $sub_progress['done_summary'] ) && is_string( $sub_progress['done_summary'] ) ) {
				$public_sub['done_summary'] = sanitize_text_field( (string) $sub_progress['done_summary'] );
			}
			if ( isset( $sub_progress['encrypted'] ) ) {
				$public_sub['encrypted'] = (bool) $sub_progress['encrypted'];
			}
			// Mirror per-table progress fields for database restore UI (static polling fallback).
				// The admin UI uses these to show the current table name and its row count.
				if ( isset( $sub_progress['current_table_name'] ) ) {
					$public_sub['current_table_name'] = sanitize_text_field( (string) $sub_progress['current_table_name'] );
				}
				if ( isset( $sub_progress['current_table_rows_expected'] ) ) {
					$public_sub['current_table_rows_expected'] = (int) $sub_progress['current_table_rows_expected'];
				}
				// Optional parity with migration/restore private state (UI may ignore today).
				if ( isset( $sub_progress['current_table_rows_imported'] ) ) {
					$public_sub['current_table_rows_imported'] = (int) $sub_progress['current_table_rows_imported'];
				}
				if ( isset( $sub_progress['rows_imported_total'] ) ) {
					$public_sub['rows_imported_total'] = (int) $sub_progress['rows_imported_total'];
				}
				if ( isset( $sub_progress['rows_imported'] ) ) {
					$public_sub['rows_imported'] = (int) $sub_progress['rows_imported'];
				}

				if ( ! empty( $public_sub ) ) {
					$public_payload['sub_progress'] = $public_sub;
				}
			}

			if ( isset( $state['completed_stats']['retrieving'] ) && is_array( $state['completed_stats']['retrieving'] ) ) {
				$retrieving_stats = $state['completed_stats']['retrieving'];
				$public_retrieving_stats = array();

				if ( isset( $retrieving_stats['label'] ) ) {
					$public_retrieving_stats['label'] = sanitize_text_field( (string) $retrieving_stats['label'] );
				}
				if ( isset( $retrieving_stats['current'] ) ) {
					$public_retrieving_stats['current'] = (int) $retrieving_stats['current'];
				}
				if ( isset( $retrieving_stats['total'] ) ) {
					$public_retrieving_stats['total'] = (int) $retrieving_stats['total'];
				}
				if ( isset( $retrieving_stats['location_label'] ) ) {
					$public_retrieving_stats['location_label'] = sanitize_text_field( (string) $retrieving_stats['location_label'] );
				}
				if ( isset( $retrieving_stats['done_summary'] ) && is_string( $retrieving_stats['done_summary'] ) ) {
					$public_retrieving_stats['done_summary'] = sanitize_text_field( (string) $retrieving_stats['done_summary'] );
				}

				if ( ! empty( $public_retrieving_stats ) ) {
					$public_payload['completed_stats'] = array(
						'retrieving' => $public_retrieving_stats,
					);
				}
			}

			if ( isset( $state['files_step_stats'] ) && is_array( $state['files_step_stats'] ) ) {
				$public_payload['files_step_stats'] = array(
					'files_imported' => isset( $state['files_step_stats']['files_imported'] ) ? (int) $state['files_step_stats']['files_imported'] : 0,
					'total_files'    => isset( $state['files_step_stats']['total_files'] ) ? (int) $state['files_step_stats']['total_files'] : 0,
					'files_restored' => isset( $state['files_step_stats']['files_restored'] ) ? (int) $state['files_step_stats']['files_restored'] : 0,
				);
			}

			$this->helper->write_public_restore_progress_file( $state['public_progress_relpath'], $public_payload );
		}
	}

	/**
	 * Update private restore state without transient or public progress mirroring.
	 *
	 * @since 8.8.2
	 *
	 * @param string $restore_id Restore ID.
	 * @param array  $updates    Private state updates.
	 * @return void
	 */
	private function update_private_restore_state_file( $restore_id, $updates ) {
		$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		if ( false === $state ) {
			$state = get_transient( 'asenha_restore_state_' . $restore_id );
		}

		if ( false === $state || ! is_array( $state ) ) {
			$state = array(
				'id'         => $restore_id,
				'status'     => 'running',
				'started_at' => time(),
			);
		}

		$updates = is_array( $updates ) ? $updates : array();
		if ( empty( $updates ) ) {
			return;
		}

		$updates['last_update'] = time();
		$state                  = array_merge( $state, $updates );

		$this->helper->save_restore_state_file( $restore_id, $state, $this->backup_dir );
	}

	/**
	 * Extraction progress callback
	 *
	 * Called by archive->extract_archive() to update progress during extraction.
	 * Updates state with sub_progress containing extracted and total sizes.
	 *
	 * @since 8.7.0
	 *
	 * @param int $extracted_size Bytes extracted so far.
	 * @param int $total_size     Total uncompressed size of archive.
	 */
	public function extraction_progress_callback( $extracted_size, $total_size ) {
		if ( empty( $this->current_restore_id ) ) {
			return;
		}

		// Store total size for completion summary
		$this->extraction_total_size = $total_size;

		// Calculate progress within the extracting step (15-25%)
		$step_progress = 15 + ( ( $extracted_size / max( $total_size, 1 ) ) * 10 );

		$this->update_state( $this->current_restore_id, array(
			'current_step' => 'extracting',
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'          => 'extracting',
				'extracted_size' => $extracted_size,
				'total_size'     => $total_size,
			),
		) );
	}

	/**
	 * File restore progress callback
	 *
	 * Called by file_handler->restore_files() to update progress during file restoration.
	 * Updates state with sub_progress containing current file count.
	 *
	 * @since 8.7.0
	 *
	 * @param int $current Current file number being restored.
	 * @param int $total   Total files to restore.
	 */
	public function file_restore_progress_callback( $current, $total ) {
		if ( empty( $this->current_restore_id ) ) {
			return;
		}

		// Calculate progress within the files step (30-65%)
		$step_progress = 30 + ( ( $current / max( $total, 1 ) ) * 35 );

		$this->update_state( $this->current_restore_id, array(
			'current_step' => 'files',
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'   => 'restoring',
				'current' => $current,
				'total'   => $total,
			),
		) );
	}

	/**
	 * Database restore progress callback
	 *
	 * Called by db_handler->import_database() to update progress during database restoration.
	 * Updates state with sub_progress containing current table count and rows imported.
	 *
	 * Progress ranges:
	 * - Importing phase: 70-85%
	 * - Verification phase: 85-88%
	 *
	 * @since 8.7.0
	 *
	 * @param int    $current_table Current table number being restored.
	 * @param int    $total_tables  Total tables to restore.
	 * @param int    $rows_imported Total rows imported so far.
	 * @param string $phase         Optional. Phase of database restoration: 'importing', 'verifying', 'done'.
	 *                              Default 'importing'.
	 */
	public function database_restore_progress_callback( $current_table, $total_tables, $rows_imported, $phase = 'importing', $current_table_name = '', $current_table_rows_imported = 0, $current_table_rows_expected = 0 ) {
		if ( empty( $this->current_restore_id ) ) {
			return;
		}

		// Calculate progress based on phase
		if ( 'verifying' === $phase ) {
			// Verification takes 85-88%
			$step_progress = 85 + ( ( $current_table / max( $total_tables, 1 ) ) * 3 );
			$label = 'verifying';
		} elseif ( 'done' === $phase ) {
			// Import complete, ready for next steps
			$step_progress = 88;
			$label = 'done';
		} else {
			// Importing phase: 70-85%
			$step_progress = 70 + ( ( $current_table / max( $total_tables, 1 ) ) * 15 );
			$label = 'importing';
		}

		$this->update_state( $this->current_restore_id, array(
			'current_step' => 'database',
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'                     => $label,
				'current'                   => $current_table,
				'total'                     => $total_tables,
				'rows_imported'             => $rows_imported,
				'rows_imported_total'       => $rows_imported,
				'current_table_name'        => $current_table_name,
				'current_table_rows_imported' => (int) $current_table_rows_imported,
				'current_table_rows_expected' => (int) $current_table_rows_expected,
			),
		) );
	}

	/**
	 * Schedule cleanup of restore state after a delay.
	 *
	 * Schedules a single cron event to cleanup the restore state transient
	 * and file after a delay. This delay allows the frontend to poll and read
	 * the final state before it's deleted.
	 *
	 * Note: During database restore, WordPress may temporarily fail to serve
	 * admin-ajax.php while core tables are being replaced. A longer delay makes
	 * the restore UI more resilient in those environments.
	 *
	 * @since 8.7.0
	 *
	 * @param string $restore_id Restore ID.
	 */
	private function schedule_cleanup( $restore_id ) {
		wp_schedule_single_event(
			time() + ( 10 * MINUTE_IN_SECONDS ),
			'asenha_cleanup_restore_state',
			array( $restore_id, $this->backup_dir )
		);
	}

	/**
	 * Cleanup restore state files after completion or failure.
	 *
	 * Called after a delay to allow the frontend to read the final state.
	 *
	 * @param string $restore_id Restore ID.
	 */
	public function cleanup_state( $restore_id ) {
		// Best-effort: delete public progress JSON (may already be deleted by cron cleanup).
		$state = false;
		if ( ! empty( $this->backup_dir ) ) {
			$state = $this->helper->get_restore_state_file( $restore_id, $this->backup_dir );
		}
		if ( false === $state ) {
			$state = $this->helper->find_restore_state_file( $restore_id );
		}
		if ( is_array( $state ) && ! empty( $state['public_progress_relpath'] ) ) {
			$this->helper->delete_public_restore_progress_file( $state['public_progress_relpath'] );
		}

		delete_transient( 'asenha_restore_state_' . $restore_id );
		if ( ! empty( $this->backup_dir ) ) {
			$this->helper->delete_restore_state_file( $restore_id, $this->backup_dir );
		} else {
			$this->helper->delete_restore_state_file( $restore_id );
		}
		$this->helper->delete_restore_dir_mapping( $restore_id );
	}
}
