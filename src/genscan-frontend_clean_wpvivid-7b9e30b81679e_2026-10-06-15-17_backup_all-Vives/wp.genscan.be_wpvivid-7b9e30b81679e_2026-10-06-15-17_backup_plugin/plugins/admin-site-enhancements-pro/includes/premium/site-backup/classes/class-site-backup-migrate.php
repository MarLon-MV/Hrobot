<?php
/**
 * Site Backup Migration Orchestration Class
 *
 * Handles the migration workflow including package creation, validation,
 * import, and search/replace operations.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Migrate
 */
class ASENHA_Site_Backup_Migrate {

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
	 * Search replace engine instance
	 *
	 * @var ASENHA_Site_Backup_Search_Replace
	 */
	private $search_replace;

	/**
	 * Logger instance
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

	/**
	 * Cached backup directory path
	 *
	 * @var string
	 */
	private $backup_dir = '';

	/**
	 * Current migration ID
	 *
	 * @var string
	 */
	private $migration_id = '';

	/**
	 * Path to temporary Freemius options file
	 *
	 * Used to preserve license data during database import.
	 * Tracked as class property for cleanup in exception handler.
	 *
	 * @since 8.7.0
	 * @var string
	 */
	private $freemius_temp_file = '';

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
	 * Timestamp for when database verification phase started (migration import).
	 *
	 * Used to ensure the "Verifying database integrity" message remains visible
	 * for a minimum duration before advancing to the completion state.
	 *
	 * @since 8.7.0
	 * @var float
	 */
	private $db_verifying_started_at = 0.0;

	/**
	 * Cached public progress file relative path
	 *
	 * Used to keep writing public JSON even if state file reads fail.
	 *
	 * @since 8.7.0
	 * @var string
	 */
	private $cached_public_progress_relpath = '';

	/**
	 * Migration worker lock handle.
	 *
	 * Prevents concurrent migration workers for the same migration_id, which matters
	 * once we start chunking file import and re-spawning loopback requests.
	 *
	 * @since 8.7.0
	 * @var resource|null
	 */
	private $migration_lock_handle = null;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->helper         = new ASENHA_Site_Backup_Helper();
		$this->file_handler   = new ASENHA_Site_Backup_File_Handler();
		$this->db_handler     = new ASENHA_Site_Backup_DB_Handler();
		$this->archive        = new ASENHA_Site_Backup_Archive();
		$this->search_replace = new ASENHA_Site_Backup_Search_Replace();
		$this->logger         = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Create a migration export package
	 *
	 * Creates a full backup with extended migration metadata for
	 * automatic URL/path detection on import.
	 *
	 * @param string $migration_id Unique migration ID.
	 * @return array|WP_Error Package info on success, WP_Error on failure.
	 */
	public function create_export_package( $migration_id ) {
		$this->migration_id = $migration_id;
		$this->backup_dir   = $this->helper->get_backup_directory();

		try {
			// Update state
			$this->update_state( array(
				'status'       => 'running',
				'current_step' => 'preparing',
				'progress'     => 5,
				'message'      => __( 'Preparing export package', 'admin-site-enhancements' ),
			) );

			// Create backup using the backup engine
			$backup = new ASENHA_Site_Backup_Backup();
			$backup_id = wp_generate_uuid4();

			// Store backup state for the backup engine
			$backup_state = array(
				'id'           => $backup_id,
				'type'         => 'full',
				'status'       => 'starting',
				'progress'     => 0,
				'started_at'   => time(),
				'current_step' => 'initializing',
				'message'      => __( 'Initializing backup', 'admin-site-enhancements' ),
			);

			set_transient( 'asenha_backup_state_' . $backup_id, $backup_state, HOUR_IN_SECONDS );

			// Process the backup synchronously
			$result = $backup->process_backup( $backup_id, 'full' );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			// Get the backup state to retrieve filename
			$final_state = get_transient( 'asenha_backup_state_' . $backup_id );

			if ( empty( $final_state['filename'] ) ) {
				throw new Exception( __( 'Failed to create export package.', 'admin-site-enhancements' ) );
			}

			// Clean up backup transient
			delete_transient( 'asenha_backup_state_' . $backup_id );

			// Update migration state to completed
			$this->update_state( array(
				'status'       => 'completed',
				'current_step' => 'cleanup',
				'progress'     => 100,
				'message'      => __( 'Export package created successfully.', 'admin-site-enhancements' ),
				'filename'     => $final_state['filename'],
				'file_size'    => isset( $final_state['file_size'] ) ? $final_state['file_size'] : 0,
			) );

			// Log success with file size
			$file_size = isset( $final_state['file_size'] ) ? $final_state['file_size'] : 0;
			$this->logger->log(
				'migration',
				'completed',
				sprintf(
					/* translators: %s: file size */
					__( 'Export package created (%s)', 'admin-site-enhancements' ),
					$this->helper->format_bytes( $file_size )
				),
				array(
					'filename'  => $final_state['filename'],
					'file_size' => $file_size,
				)
			);

			return array(
				'success'   => true,
				'filename'  => $final_state['filename'],
				'file_size' => $file_size,
			);

		} catch ( Exception $e ) {
			$this->update_state( array(
				'status'  => 'failed',
				'message' => $e->getMessage(),
				'error'   => $e->getMessage(),
			) );

			$this->logger->log( 'migration', 'failed', $e->getMessage(), array(
				'migration_id' => $migration_id,
			) );

			return new WP_Error( 'export_failed', $e->getMessage() );
		}
	}

	/**
	 * Process a migration import
	 *
	 * Imports a migration package with proper search/replace handling
	 * for serialized data.
	 *
	 * New phase order (v8.3.0+):
	 * 1. extracting (15%) - Extract ZIP package
	 * 2. files (45%) - Copy files to destination
	 * 3. search_replace (60%) - Perform search/replace on SQL file before import
	 * 4. database (90%) - Import modified SQL file
	 * 5. cleanup (90-100%) - Finalizing (temp cleanup + completion state)
	 *
	 * @param string $migration_id         Unique migration ID.
	 * @param string $filename             Package filename.
	 * @param array  $components           Components to import ('all', 'database', 'themes', 'plugins', 'uploads').
	 * @param array  $search_replace_config Search/replace configuration.
	 * @return array|WP_Error Result on success, WP_Error on failure.
	 */
	public function process_migration( $migration_id, $filename, $components = array( 'all' ), $search_replace_config = array(), $allow_spawn = true ) {
		$this->migration_id = $migration_id;
		$this->backup_dir   = $this->helper->get_backup_directory();

		// Prefer the persisted backup_dir mapping (survives DB import changing options).
		$mapped_dir = $this->helper->get_restore_dir_mapping( $migration_id );
		if ( false !== $mapped_dir ) {
			$this->backup_dir = (string) $mapped_dir;
		} else {
			// Best-effort: persist mapping early for reliable progress/state lookup.
			$this->helper->save_restore_dir_mapping( $migration_id, $this->backup_dir );
		}

		// Prefer persisted state values to reduce dependency on request args.
		$state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
		if ( false === $state ) {
			$state = $this->helper->find_restore_state_file( $migration_id );
		}
		if ( is_array( $state ) ) {
			if ( ! empty( $state['backup_dir'] ) && is_string( $state['backup_dir'] ) ) {
				$this->backup_dir = $state['backup_dir'];
				$this->helper->save_restore_dir_mapping( $migration_id, $this->backup_dir );
			}
			if ( ! empty( $state['filename'] ) ) {
				$filename = $this->helper->sanitize_backup_filename_basename( (string) $state['filename'] );
			}
			if ( ! empty( $state['components'] ) && is_array( $state['components'] ) ) {
				$components = array_map( 'sanitize_text_field', $state['components'] );
			}
			if ( ! empty( $state['search_replace_config'] ) && is_array( $state['search_replace_config'] ) ) {
				$search_replace_config = $state['search_replace_config'];
			}
		}

		$archive_passphrase_required = ( is_array( $state ) && ( ! empty( $state['archive_passphrase_required'] ) || ! empty( $state['archive_encryption_enabled'] ) ) );
		$archive_passphrase          = '';
		if ( $archive_passphrase_required ) {
			$archive_passphrase = $this->helper->get_operation_secret( $migration_id, $this->backup_dir );
			if ( false === $archive_passphrase || '' === $archive_passphrase ) {
				return new WP_Error( 'archive_passphrase_required', __( 'Archive passphrase is required to import this package.', 'admin-site-enhancements' ) );
			}
		}

		// Optional: this migration may have been started by a site-to-site transfer.
		// In that case, a transfer_id is stored in the migration state so completion
		// can finalize the transfer (for non-DB-runner completions like files-only).
		$transfer_id = '';
		if ( is_array( $state ) && ! empty( $state['transfer_id'] ) ) {
			$transfer_id = sanitize_text_field( (string) $state['transfer_id'] );
		}

		// Prevent concurrent workers for the same migration_id.
		if ( ! $this->acquire_migration_lock( $migration_id ) ) {
			error_log( 'ASE Migration Lock: acquisition skipped (busy) for migration_id=' . $migration_id . ', allow_spawn=' . ( $allow_spawn ? '1' : '0' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			// Another worker is already running; exit quietly.
			return true;
		}
		error_log( 'ASE Migration Lock: acquired for migration_id=' . $migration_id . ', allow_spawn=' . ( $allow_spawn ? '1' : '0' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		$temp_dir = '';
		$failure_diagnostics = array();

		try {
			$package_path = $this->backup_dir . '/' . $filename;

			// Verify package exists
			if ( ! file_exists( $package_path ) ) {
				throw new Exception( __( 'Migration package not found.', 'admin-site-enhancements' ) );
			}

			// Determine what to import
			$import_database = in_array( 'all', $components, true ) || in_array( 'database', $components, true );
			$import_files    = in_array( 'all', $components, true ) ||
			                   in_array( 'themes', $components, true ) || 
			                   in_array( 'plugins', $components, true ) || 
			                   in_array( 'uploads', $components, true );

			if ( ! $import_database ) {
				throw new Exception( __( 'Migration requires database import. Please include the Database component or select All.', 'admin-site-enhancements' ) );
			}

			$temp_dir = $this->backup_dir . '/migrate_' . $migration_id;
			wp_mkdir_p( $temp_dir );

			// Multipart preflight: if the selected filename is a multipart metadata file (*.parts.json),
			// assemble the referenced parts into a temporary ZIP inside the migration temp dir.
			$meta_suffix       = '.parts.json';
			$is_multipart_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );
			if ( $is_multipart_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$assembled_zip_path = isset( $state['multipart_assembled_zip_path'] ) && is_string( $state['multipart_assembled_zip_path'] )
					? (string) $state['multipart_assembled_zip_path']
					: ( $temp_dir . '/assembled_' . sanitize_file_name( $migration_id ) . '.zip' );
				$assemble_offset = isset( $state['multipart_assemble_offset'] ) ? (int) $state['multipart_assemble_offset'] : 0;
				$assemble_done   = ! empty( $state['multipart_assemble_done'] ) && file_exists( $assembled_zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

				if ( ! $assemble_done ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta      = $multipart->read_meta_file( $package_path );
					if ( is_wp_error( $meta ) ) {
						throw new Exception( $meta->get_error_message() );
					}

					$total_bytes = isset( $meta['total_bytes'] ) ? (int) $meta['total_bytes'] : 0;
					$this->update_state( array(
						'current_step' => 'extracting',
						'progress'     => 5,
						'message'      => __( 'Assembling package', 'admin-site-enhancements' ),
						'multipart_meta_filename'      => $filename,
						'multipart_assembled_zip_path' => $assembled_zip_path,
						'multipart_assemble_offset'    => $assemble_offset,
						'sub_progress' => array(
							'label'   => 'assembling',
							'current' => $assemble_offset,
							'total'   => $total_bytes,
						),
						'temp_dir' => $temp_dir,
					) );

					$time_budget_seconds = 20;
					$byte_budget         = 16 * 1024 * 1024; // 16MB.
					$res = $multipart->assemble_to_zip_chunked(
						$meta,
						$this->backup_dir,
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

					$this->update_state( array(
						'multipart_assemble_offset' => $assemble_offset,
						'multipart_assemble_done'   => $assemble_done,
						'sub_progress' => array(
							'label'   => 'assembling',
							'current' => $assemble_offset,
							'total'   => $total_bytes,
						),
					) );

					if ( ! $assemble_done ) {
						if ( $allow_spawn ) {
							$this->release_migration_lock();
							$this->helper->spawn_migration_request( $migration_id );
						}
						return true;
					}
				}

				// Use the assembled ZIP for all subsequent import operations.
				$package_path = $assembled_zip_path;
			}

		// =====================================================
		// PHASE 1: EXTRACTING CONTROL FILES (fast)
		// =====================================================
		$manifest_file = $temp_dir . '/manifest.json';

		// When re-extracting control files after an incremental collapse, skip sub-progress
		// updates to preserve the meaningful collapse done_summary already in state.
		$is_post_collapse = ( is_array( $state ) && ! empty( $state['collapse_done'] ) );

	if ( ! file_exists( $manifest_file ) ) {
		if ( ! $is_post_collapse ) {
			$this->update_state( array(
				'status'       => 'running',
				'current_step' => 'extracting',
				'progress'     => 5,
				'message'      => __( 'Preparing import', 'admin-site-enhancements' ),
				'sub_progress' => array(
					'label'          => 'extracting_control',
					'encrypted'      => $archive_passphrase_required,
					'extracted_size' => 0,
					'total_size'     => 0,
				),
				'temp_dir'     => $temp_dir,
			) );
		}

		$entries = array(
			'manifest.json',
		);
		if ( $import_database ) {
			$entries[] = 'database.sql';
		}

		$result = $this->archive->extract_entries( $package_path, $temp_dir, $entries, $archive_passphrase );
		if ( is_wp_error( $result ) ) {
			throw new Exception( $result->get_error_message() );
		}

		if ( ! $is_post_collapse ) {
			// Build a meaningful done_summary based on what preparation steps occurred.
			$prep_done_summary = __( 'Done', 'admin-site-enhancements' );
			if ( $is_multipart_meta ) {
				$assembled_size = file_exists( $package_path ) ? (int) filesize( $package_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $assembled_size > 0 ) {
					$prep_done_summary = sprintf(
						/* translators: %s: total assembled archive size. */
						__( 'Assembled %s archive', 'admin-site-enhancements' ),
						size_format( $assembled_size, 2 )
					);
				}
			}

			$this->update_state( array(
				'progress'     => 15,
				'message'      => __( 'Package extracted successfully.', 'admin-site-enhancements' ),
				'sub_progress' => array(
					'label'        => 'done',
					'done_summary' => $prep_done_summary,
					'total_size'   => 0,
				),
			) );
		}
	}

			// If manifest exists (resume) but database import is requested, ensure database.sql exists.
			if ( $import_database && ! file_exists( $temp_dir . '/database.sql' ) ) {
				$result = $this->archive->extract_entries( $package_path, $temp_dir, array( 'database.sql' ), $archive_passphrase );
				if ( is_wp_error( $result ) ) {
					throw new Exception( $result->get_error_message() );
				}
			}

			// Read and validate manifest
			$manifest = $this->read_manifest( $temp_dir );
			if ( is_wp_error( $manifest ) ) {
				throw new Exception( $manifest->get_error_message() );
			}

			// Incremental recovery point: collapse chain to a full ZIP before continuing import.
			$backup_method = isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : 'baseline';
			if ( 'incremental' === $backup_method ) {
				$collapsed_filename = 'collapsed_migration_' . sanitize_file_name( (string) $migration_id ) . '.zip';
				$collapsed_path     = trailingslashit( $this->backup_dir ) . $collapsed_filename;

				// If collapse already completed (resume), switch to the collapsed package.
				$existing_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
				if ( false === $existing_state ) {
					$existing_state = $this->helper->find_restore_state_file( $migration_id );
				}
				$collapse_done = ( is_array( $existing_state ) && ! empty( $existing_state['collapse_done'] ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( $collapse_done && file_exists( $collapsed_path ) ) {
					// Persist new filename and re-spawn so we re-extract manifest/database from the collapsed ZIP.
					$this->update_state( array(
						'filename'       => $collapsed_filename,
						'collapse_done'  => true,
						'collapsed_from' => isset( $existing_state['collapsed_from'] ) ? $existing_state['collapsed_from'] : array(),
					) );

					// Clean control files so phase 1 re-extracts from the collapsed package.
					if ( file_exists( $manifest_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $manifest_file );
					}
					if ( file_exists( $temp_dir . '/database.sql' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $temp_dir . '/database.sql' );
					}
					if ( $allow_spawn ) {
						$this->release_migration_lock();
						$this->helper->spawn_migration_request( $migration_id );
					}

					// Clean up collapse artifacts that may still exist from the just-completed collapse.
					// Runs after spawn so that the next chunk is dispatched even if cleanup is slow.
					$cleanup_staging = isset( $existing_state['collapse_staging_dir'] ) ? (string) $existing_state['collapse_staging_dir'] : ( $temp_dir . '/collapse_staging' );
					if ( is_dir( $cleanup_staging ) ) {
						$this->file_handler->delete_directory( $cleanup_staging );
					}

					$cleanup_queue = isset( $existing_state['collapse_archive_queue_path'] ) ? (string) $existing_state['collapse_archive_queue_path'] : ( $temp_dir . '/collapse_queue.jsonl' );
					if ( file_exists( $cleanup_queue ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						wp_delete_file( $cleanup_queue );
					}

					$cleanup_assembled = ( isset( $existing_state['collapse_assembled_zips'] ) && is_array( $existing_state['collapse_assembled_zips'] ) ) ? $existing_state['collapse_assembled_zips'] : array();
					foreach ( $cleanup_assembled as $cleanup_zip_file ) {
						if ( is_string( $cleanup_zip_file ) && 0 === strpos( $cleanup_zip_file, $temp_dir ) && file_exists( $cleanup_zip_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
							wp_delete_file( $cleanup_zip_file );
						}
					}

					if ( ! empty( $existing_state['multipart_assembled_zip_path'] ) && is_string( $existing_state['multipart_assembled_zip_path'] ) ) {
						$cleanup_baseline_zip = (string) $existing_state['multipart_assembled_zip_path'];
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

				$base_filename       = isset( $manifest['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '';
				$chain_id            = isset( $manifest['chain_id'] ) ? sanitize_text_field( (string) $manifest['chain_id'] ) : '';
				$target_seq          = isset( $manifest['sequence'] ) ? max( 0, (int) $manifest['sequence'] ) : 0;
				$template_scope_hash = isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '';
				$manifest_type       = isset( $manifest['backup_type'] ) ? sanitize_key( (string) $manifest['backup_type'] ) : '';

				if ( $target_seq <= 0 || '' === $template_scope_hash || ( '' === $chain_id && '' === $base_filename ) || ! in_array( $manifest_type, array( 'full', 'files' ), true ) ) {
					throw new Exception( __( 'Invalid incremental package metadata. Please run a new baseline backup and try again.', 'admin-site-enhancements' ) );
				}

				// Fast path: if previous invocations have already resolved the chain
				// and completed the assembly phase, skip the expensive archives-index
				// and filesystem resolution. The chain, assembled ZIP map, and assembly
				// status are already persisted in $existing_state and will be loaded
				// into $collapse_state below.
				$skip_chain_resolution = false;
				if ( is_array( $existing_state )
					&& ! empty( $existing_state['collapse_chain'] )
					&& is_array( $existing_state['collapse_chain'] )
					&& ! empty( $existing_state['collapse_assemble_done'] )
					&& is_array( $existing_state['collapse_assemble_done'] )
				) {
					$persisted_assemble_idx = isset( $existing_state['collapse_assemble_index'] ) ? (int) $existing_state['collapse_assemble_index'] : 0;
					if ( $persisted_assemble_idx >= count( $existing_state['collapse_chain'] ) ) {
						$skip_chain_resolution = true;
					}
				}

				// $chain is only needed when building collapse_state for the first
				// time. When skipping, collapse_state already has collapse_chain.
				$chain = array();

				if ( ! $skip_chain_resolution ) {
					if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
						throw new Exception( __( 'Archives index is not available for incremental collapse.', 'admin-site-enhancements' ) );
					}

					$group_key = $this->build_chain_group_key( $chain_id, $base_filename, $template_scope_hash );
					if ( '' === $group_key ) {
						throw new Exception( __( 'Invalid incremental package metadata. Please run a new baseline backup and try again.', 'admin-site-enhancements' ) );
					}

					// Resolve chain items from the archives index.
					$index   = new ASENHA_Site_Backup_Archives_Index();
					$backups = $index->get_backups();

					$resolved_base_filename = $base_filename;
					$incrementals           = array();
					foreach ( (array) $backups as $fn => $meta ) {
						if ( ! is_string( $fn ) || '' === $fn || ! is_array( $meta ) ) {
							continue;
						}

						$entry_group_key = $this->build_chain_group_key_from_meta( $meta );
						if ( '' === $entry_group_key || $entry_group_key !== $group_key ) {
							continue;
						}

						$bm = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
						if ( 'baseline' === $bm ) {
							$candidate_base = $this->helper->sanitize_backup_filename_basename( (string) $fn );
							if ( '' !== $candidate_base ) {
								$resolved_base_filename = $candidate_base;
							}
							continue;
						}
						if ( 'incremental' !== $bm ) {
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

					$have_seq = array();
					foreach ( (array) $incrementals as $row ) {
						if ( is_array( $row ) && isset( $row['sequence'] ) ) {
							$have_seq[ (int) $row['sequence'] ] = true;
						}
					}

					$resolved_base_path = ( '' !== $resolved_base_filename ) ? trailingslashit( $this->backup_dir ) . $resolved_base_filename : '';
					$base_on_disk = ( '' !== $resolved_base_path && file_exists( $resolved_base_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$is_imported_selected = ( 0 === strpos( $filename, 'imported_' ) );
					$needs_fallback = (
						$is_imported_selected
						&& (
							! $base_on_disk
							|| ! $this->has_contiguous_incremental_sequences( $have_seq, $target_seq )
						)
					);

					if ( $needs_fallback ) {
						$fallback_chain = $this->resolve_imported_incremental_chain_from_filesystem( $group_key, $target_seq, $base_filename );
						if ( is_array( $fallback_chain ) ) {
							if ( ! empty( $fallback_chain['baseline_filename'] ) && is_string( $fallback_chain['baseline_filename'] ) ) {
								$resolved_base_filename = $this->helper->sanitize_backup_filename_basename( (string) $fallback_chain['baseline_filename'] );
							}
							if ( isset( $fallback_chain['incrementals'] ) && is_array( $fallback_chain['incrementals'] ) ) {
								$incrementals = $fallback_chain['incrementals'];
							}
						}

						$have_seq = array();
						foreach ( (array) $incrementals as $row ) {
							if ( is_array( $row ) && isset( $row['sequence'] ) ) {
								$have_seq[ (int) $row['sequence'] ] = true;
							}
						}
					}

					// Hard block if the chain is not contiguous up to the requested recovery point.
					for ( $s = 1; $s <= $target_seq; $s++ ) {
						if ( empty( $have_seq[ $s ] ) ) {
							throw new Exception(
								sprintf(
									/* translators: %d: missing incremental sequence number */
									__( 'Cannot migrate: incremental #%d is missing. Please import the last valid recovery point, or run a new baseline backup.', 'admin-site-enhancements' ),
									(int) $s
								)
							);
						}
					}

					$resolved_base_path = ( '' !== $resolved_base_filename ) ? trailingslashit( $this->backup_dir ) . $resolved_base_filename : '';
					$base_on_disk = ( '' !== $resolved_base_path && file_exists( $resolved_base_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					if ( ! $base_on_disk ) {
						throw new Exception( __( 'Cannot migrate this incremental package because the baseline archive is missing.', 'admin-site-enhancements' ) );
					}

					$chain = array( $resolved_base_filename );
					foreach ( $incrementals as $row ) {
						if ( is_array( $row ) && ! empty( $row['filename'] ) ) {
							$chain[] = (string) $row['filename'];
						}
					}

					// Ensure the selected recovery point is present (best-effort).
					if ( ! in_array( $filename, $chain, true ) ) {
						$chain[] = $filename;
					}
				} // End chain resolution.

				// Prepare collapse state (collapse keys only; avoid writing stale runtime UI keys).
				$collapse_state = array(
					'collapse_chain' => ( isset( $existing_state['collapse_chain'] ) && is_array( $existing_state['collapse_chain'] ) && ! empty( $existing_state['collapse_chain'] ) )
						? array_values( $existing_state['collapse_chain'] )
						: $chain,
					'collapse_base_filename' => $base_filename,
					'collapse_target_filename' => $filename,
					'collapse_target_seq' => (int) $target_seq,
					'collapse_staging_dir' => ( isset( $existing_state['collapse_staging_dir'] ) && is_string( $existing_state['collapse_staging_dir'] ) && '' !== $existing_state['collapse_staging_dir'] )
						? (string) $existing_state['collapse_staging_dir']
						: ( $temp_dir . '/collapse_staging' ),
					'collapse_apply_index' => isset( $existing_state['collapse_apply_index'] ) ? max( 0, (int) $existing_state['collapse_apply_index'] ) : 0,
					'collapse_apply_zip_index' => isset( $existing_state['collapse_apply_zip_index'] ) ? max( 0, (int) $existing_state['collapse_apply_zip_index'] ) : 0,
					'collapse_assemble_index' => isset( $existing_state['collapse_assemble_index'] ) ? max( 0, (int) $existing_state['collapse_assemble_index'] ) : 0,
					'collapse_assemble_offset' => isset( $existing_state['collapse_assemble_offset'] ) ? max( 0, (int) $existing_state['collapse_assemble_offset'] ) : 0,
					'collapse_assembled_zips' => ( isset( $existing_state['collapse_assembled_zips'] ) && is_array( $existing_state['collapse_assembled_zips'] ) )
						? $existing_state['collapse_assembled_zips']
						: array(),
					'collapse_assemble_done' => ( isset( $existing_state['collapse_assemble_done'] ) && is_array( $existing_state['collapse_assemble_done'] ) )
						? $existing_state['collapse_assemble_done']
						: array(),
					'collapse_archive_queue_path' => (
						isset( $existing_state['collapse_archive_queue_path'] )
						&& is_string( $existing_state['collapse_archive_queue_path'] )
						&& '' !== trim( (string) $existing_state['collapse_archive_queue_path'] )
					)
						? (string) $existing_state['collapse_archive_queue_path']
						: ( $temp_dir . '/collapse_queue.jsonl' ),
					'collapse_archive_queue_total' => isset( $existing_state['collapse_archive_queue_total'] ) ? max( 0, (int) $existing_state['collapse_archive_queue_total'] ) : 0,
					'collapse_archive_queue_offset' => isset( $existing_state['collapse_archive_queue_offset'] ) ? max( 0, (int) $existing_state['collapse_archive_queue_offset'] ) : 0,
					'collapse_current_zip_total_entries' => isset( $existing_state['collapse_current_zip_total_entries'] ) ? max( 0, (int) $existing_state['collapse_current_zip_total_entries'] ) : 0,
				);

				$staging_dir = (string) $collapse_state['collapse_staging_dir'];
				if ( ! is_dir( $staging_dir ) ) {
					wp_mkdir_p( $staging_dir );
				}

				// Assemble multipart artifacts into ZIPs (one per request chunk).
				$assemble_idx = isset( $collapse_state['collapse_assemble_index'] ) ? (int) $collapse_state['collapse_assemble_index'] : 0;
				$assemble_offset = isset( $collapse_state['collapse_assemble_offset'] ) ? (int) $collapse_state['collapse_assemble_offset'] : 0;
				$assembled_map = isset( $collapse_state['collapse_assembled_zips'] ) && is_array( $collapse_state['collapse_assembled_zips'] ) ? $collapse_state['collapse_assembled_zips'] : array();

				for ( $i = $assemble_idx; $i < count( $collapse_state['collapse_chain'] ); $i++ ) {
					$fn = $this->helper->sanitize_backup_filename_basename( (string) $collapse_state['collapse_chain'][ $i ] );
					if ( '' === $fn ) {
						continue;
					}
					$is_meta = ( '.parts.json' === substr( $fn, -strlen( '.parts.json' ) ) );
					if ( ! $is_meta ) {
						$assembled_map[ $fn ] = trailingslashit( $this->backup_dir ) . $fn;
						$assemble_offset = 0;
						$assemble_idx    = $i + 1;
						continue;
					}

					if ( empty( $assembled_map[ $fn ] ) ) {
						$assembled_map[ $fn ] = $temp_dir . '/assembled_' . sanitize_file_name( (string) $migration_id ) . '_' . $i . '.zip';
					}
					$zip_path = (string) $assembled_map[ $fn ];
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$zip_done = ! empty( $collapse_state['collapse_assemble_done'][ $fn ] ) && file_exists( $zip_path );
					if ( $zip_done ) {
						$assemble_offset = 0;
						$assemble_idx    = $i + 1;
						continue;
					}

					if ( ! class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
						throw new Exception( __( 'Multipart support is not available.', 'admin-site-enhancements' ) );
					}
					$meta_path = trailingslashit( $this->backup_dir ) . $fn;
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
					$progress = 15 + ( $total_bytes > 0 ? ( ( $assemble_offset / max( $total_bytes, 1 ) ) * 10 ) : 0 );
					$this->update_state( array(
						'current_step' => 'extracting',
						'message'      => __( 'Preparing import', 'admin-site-enhancements' ),
						'progress'     => (int) $progress,
						'sub_progress' => array(
							'label'   => 'assembling',
							'current' => $assemble_offset,
							'total'   => $total_bytes,
						),
					) );

					$time_budget_seconds = 20;
					$byte_budget         = 8 * 1024 * 1024; // 8MB.
					$parts_dir           = dirname( $meta_path );
					$res = $multipart->assemble_to_zip_chunked( $meta, $parts_dir, $zip_path, $assemble_offset, $time_budget_seconds, $byte_budget );
					if ( is_wp_error( $res ) ) {
						throw new Exception( $res->get_error_message() );
					}
					$assemble_offset = isset( $res['next_offset'] ) ? (int) $res['next_offset'] : $assemble_offset;
					$done = ! empty( $res['done'] );

					if ( $done ) {
						// Defensive: ensure assembled ZIP is actually complete.
						$expected = isset( $meta['total_bytes'] ) ? max( 0, (int) $meta['total_bytes'] ) : 0;
						$actual   = file_exists( $zip_path ) ? (int) filesize( $zip_path ) : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						if ( $expected > 0 && $actual < $expected ) {
							throw new Exception( __( 'Assembled ZIP appears incomplete. Please try again.', 'admin-site-enhancements' ) );
						}
						$verify_result = $this->archive->verify_archive( $zip_path );
						if ( is_wp_error( $verify_result ) ) {
							throw new Exception(
								sprintf(
									/* translators: 1: archive filename, 2: verification failure message */
									__( 'Assembled archive "%1$s" failed integrity verification: %2$s', 'admin-site-enhancements' ),
									$fn,
									$verify_result->get_error_message()
								)
							);
						}
						if ( empty( $collapse_state['collapse_assemble_done'] ) || ! is_array( $collapse_state['collapse_assemble_done'] ) ) {
							$collapse_state['collapse_assemble_done'] = array();
						}
						$collapse_state['collapse_assemble_done'][ $fn ] = true;
						$assemble_offset = 0;
						$assemble_idx    = $i + 1;
					}

					$collapse_state['collapse_assembled_zips']   = $assembled_map;
					$collapse_state['collapse_assemble_index']  = (int) $assemble_idx;
					$collapse_state['collapse_assemble_offset'] = (int) $assemble_offset;
					$this->update_state( $collapse_state );

					if ( $allow_spawn ) {
						$this->release_migration_lock();
						$this->helper->spawn_migration_request( $migration_id );
					}
					return true;
				}

				// Apply baseline + incrementals into staging dir (chunked extraction).
				$apply_index   = (int) $collapse_state['collapse_apply_index'];
				$zip_index     = (int) $collapse_state['collapse_apply_zip_index'];
				$chain_items   = $collapse_state['collapse_chain'];
				$time_budget_seconds = 20;
				$chunk_size = 400;

				if ( $apply_index < count( $chain_items ) ) {
					$cur_fn = $this->helper->sanitize_backup_filename_basename( (string) $chain_items[ $apply_index ] );
					if ( '' === $cur_fn ) {
						$collapse_state['collapse_apply_index']              = $apply_index + 1;
						$collapse_state['collapse_apply_zip_index']          = 0;
						$collapse_state['collapse_current_zip_total_entries'] = 0; // Reset for next chain item.
						$this->update_state( $collapse_state );
						if ( $allow_spawn ) {
							$this->release_migration_lock();
							$this->helper->spawn_migration_request( $migration_id );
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
						throw new Exception(
							sprintf(
								/* translators: %s: archive filename */
								__( 'Required archive file not found: %s', 'admin-site-enhancements' ),
								$cur_fn
							)
						);
					}

					// Dynamic progress: scale between 15% and 30% based on chain item and ZIP position.
					// Cache the total entry count per ZIP in state to avoid re-opening the ZIP each chunk.
					$chain_count      = count( $chain_items );
					$zip_total_cached = isset( $collapse_state['collapse_current_zip_total_entries'] ) ? (int) $collapse_state['collapse_current_zip_total_entries'] : 0;
					if ( $zip_total_cached <= 0 && class_exists( 'ZipArchive' ) ) {
						$tmp_zip = new ZipArchive();
						if ( true === $tmp_zip->open( $zip_path ) ) {
							$zip_total_cached = max( 0, (int) $tmp_zip->numFiles );
							$tmp_zip->close();
						}
						$collapse_state['collapse_current_zip_total_entries'] = $zip_total_cached;
					}
					$chain_fraction = $chain_count > 0 ? ( (float) $apply_index / (float) $chain_count ) : 0.0;
					$zip_fraction   = ( $zip_total_cached > 0 && $zip_index > 0 ) ? min( 1.0, (float) $zip_index / (float) $zip_total_cached ) : 0.0;
					$item_fraction  = $chain_fraction + ( $zip_fraction / max( 1, $chain_count ) );
					$apply_progress = 15 + (int) round( $item_fraction * 15.0 ); // 15% .. 30%.

					$this->update_state( array(
						'current_step' => 'extracting',
						'message'      => __( 'Preparing import', 'admin-site-enhancements' ),
						'progress'     => $apply_progress,
						'sub_progress' => array(
							'label'   => 'extracting',
							'current' => $apply_index + 1,
							'total'   => $chain_count,
						),
					) );

					// Progress callback: persist zip_index only after a successful batch flush
					// so a crash mid-extraction does not skip unflushed entries. Heartbeats
					// refresh last_update only.
					$migrate_self       = $this;
					$cb_zip_total       = $zip_total_cached;
					$cb_chain_count     = $chain_count;
					$cb_apply_index     = $apply_index;
					$collapse_progress_cb = function ( $cur_next_index, $cur_num_files, $is_flushed = true ) use ( &$collapse_state, $migrate_self, $cb_zip_total, $cb_chain_count, $cb_apply_index ) {
						if ( ! $is_flushed ) {
							$migrate_self->update_state_public( array() );
							return;
						}

						$collapse_state['collapse_apply_zip_index'] = (int) $cur_next_index;

						// Compute dynamic progress for the intermediate write.
						$chain_frac = $cb_chain_count > 0 ? ( (float) $cb_apply_index / (float) $cb_chain_count ) : 0.0;
						$total      = $cb_zip_total > 0 ? $cb_zip_total : max( 1, $cur_num_files );
						$zip_frac   = $total > 0 ? min( 1.0, (float) $cur_next_index / (float) $total ) : 0.0;
						$frac       = $chain_frac + ( $zip_frac / max( 1, $cb_chain_count ) );
						$progress   = 15 + (int) round( $frac * 15.0 );

						// Lightweight state write: only the collapse index and progress/last_update.
						$migrate_self->update_state_public( array(
							'collapse_apply_zip_index' => (int) $cur_next_index,
							'progress'                 => $progress,
						) );
					};

					$res = $this->archive->extract_wp_content_chunked(
						$zip_path,
						$staging_dir,
						$zip_index,
						$chunk_size,
						$time_budget_seconds,
						'', // No restored-files list for collapse extraction.
						$collapse_progress_cb,
						$archive_passphrase
					);
					if ( is_wp_error( $res ) ) {
						throw new Exception( $res->get_error_message() );
					}
					$zip_index = isset( $res['next_index'] ) ? (int) $res['next_index'] : $zip_index;
					$done = ! empty( $res['done'] );

					if ( ! $done ) {
						$collapse_state['collapse_apply_zip_index'] = (int) $zip_index;
						$this->update_state( $collapse_state );
						if ( $allow_spawn ) {
							$this->release_migration_lock();
							$this->helper->spawn_migration_request( $migration_id );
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

					if ( $import_database && 'full' === $manifest_type ) {
						// Latest database.sql should win; extracting each archive ensures the final one is applied.
						$db_res = $this->archive->extract_entries( $zip_path, $staging_dir, array( 'database.sql' ), $archive_passphrase );
						if ( is_wp_error( $db_res ) ) {
							// Non-fatal: some packages may not include DB.
						}
					}

					$collapse_state['collapse_apply_index']              = $apply_index + 1;
					$collapse_state['collapse_apply_zip_index']          = 0;
					$collapse_state['collapse_current_zip_total_entries'] = 0; // Reset for next chain item.
					$this->update_state( $collapse_state );
					if ( $allow_spawn ) {
						$this->release_migration_lock();
						$this->helper->spawn_migration_request( $migration_id );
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
				$queue_path = isset( $collapse_state['collapse_archive_queue_path'] ) ? (string) $collapse_state['collapse_archive_queue_path'] : '';
				if ( '' === trim( $queue_path ) ) {
					$queue_path = $temp_dir . '/collapse_queue.jsonl';
				}
				$queue_total = isset( $collapse_state['collapse_archive_queue_total'] ) ? (int) $collapse_state['collapse_archive_queue_total'] : 0;
				$queue_offset = isset( $collapse_state['collapse_archive_queue_offset'] ) ? (int) $collapse_state['collapse_archive_queue_offset'] : 0;
				if ( $queue_offset < 0 || ( $queue_total > 0 && $queue_offset > $queue_total ) ) {
					$queue_offset = 0;
				}

				if ( $queue_total <= 0 || ! file_exists( $queue_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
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
						foreach ( $it as $f ) {
							if ( ! $f->isFile() ) {
								continue;
							}
							$abs = wp_normalize_path( (string) $f->getPathname() );
							$rel = ltrim( substr( $abs, strlen( wp_normalize_path( trailingslashit( $staging_dir ) ) ) ), '/' );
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
					if ( ! rename( $temp_file, $queue_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rename
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
						if ( file_exists( $temp_file ) ) {
							wp_delete_file( $temp_file );
						}
						throw new Exception( __( 'Failed to finalize collapse queue file.', 'admin-site-enhancements' ) );
					}
					$queue_total  = (int) $count;
					$queue_offset = 0;
				}

				$this->update_state( array(
					'current_step' => 'extracting',
					'message'      => __( 'Preparing import', 'admin-site-enhancements' ),
					'progress'     => 35,
					'sub_progress' => array(
						'label'   => 'finalizing',
						'current' => $queue_offset,
						'total'   => $queue_total,
					),
					'collapse_archive_queue_path'   => $queue_path,
					'collapse_archive_queue_total'  => (int) $queue_total,
					'collapse_archive_queue_offset' => (int) $queue_offset,
					'collapse_chain'                => $chain,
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

				$this->update_state( array(
					'collapse_archive_queue_offset' => (int) $queue_offset,
				) );

				if ( ! $done ) {
					if ( $allow_spawn ) {
						$this->release_migration_lock();
						$this->helper->spawn_migration_request( $migration_id );
					}
					return true;
				}

			// Build done_summary for the incremental collapse phase.
			$collapse_chain_items = isset( $collapse_state['collapse_chain'] ) && is_array( $collapse_state['collapse_chain'] ) ? $collapse_state['collapse_chain'] : $chain;
			$chain_count          = count( $collapse_chain_items );
			$had_multipart        = false;
			$meta_suffix_chk      = '.parts.json';
			foreach ( $collapse_chain_items as $chain_fn ) {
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

			// Collapse completed: switch migration to the collapsed package.
			$this->update_state( array(
				'filename'       => $collapsed_filename,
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
		$this->release_migration_lock();
		$this->helper->spawn_migration_request( $migration_id );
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

		// Validate package
			$validation = $this->validate_package( $manifest );
			if ( is_wp_error( $validation ) ) {
				throw new Exception( $validation->get_error_message() );
			}

			if ( $import_files ) {
				$preflight_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
				if ( false === $preflight_state ) {
					$preflight_state = $this->helper->find_restore_state_file( $migration_id );
				}
				if ( ! is_array( $preflight_state ) ) {
					$preflight_state = array();
				}
				$this->ensure_migration_archive_preflight_verified( $package_path, $preflight_state );
			}

			// =====================================================
			// PHASE 2: FILES (15-45%)
			// =====================================================
			if ( $import_files ) {
				// Detect/gate an active local Wordfence auto_prepend BEFORE installing
				// MU workers or extracting files. Prepend fatals happen before WP boots.
				$this->maybe_gate_wordfence_preload( $migration_id );

				// Install a lightweight mu-plugin that can re-kick the migration worker
				// even when regular plugins fail to load during file extraction.
				// During extraction, source-site plugins are written into wp-content/plugins/,
				// which can cause fatal errors on subsequent WordPress bootstraps. Since
				// mu-plugins load before regular plugins, this handler remains available.
				$this->install_migration_worker_mu_plugin( $migration_id );

				// Resolve optional safe core theme before writing quarantine MU.
				$theme_slug = $this->resolve_migration_safe_theme_slug();
				$this->install_migration_quarantine_mu_plugin( $migration_id, $theme_slug );

				// Neutralize live destination drop-ins and non-ASE MU plugins so the
				// next worker request does not bootstrap unsafe leftover code. ASE
				// migration MU plugins installed above are preserved.
				$this->maybe_neutralize_destination_bootstrap_files( $migration_id );

				// Avoid overwriting the currently running ASE plugin mid-migration.
				// This prevents subsequent async chunks from executing a different plugin version.
				// Also defer source mu-plugins and root drop-ins so destination bootstrap stays stable.
				$excluded_prefixes = array(
					'plugins/admin-site-enhancements-freemium/',
					'plugins/admin-site-enhancements-pro/',
					'mu-plugins/',
				);
				if ( '' !== $theme_slug ) {
					$excluded_prefixes[] = 'themes/' . $theme_slug . '/';
					$this->update_state( array(
						'theme_quarantine_slug'    => $theme_slug,
						'theme_quarantine_skipped' => false,
					) );
				} else {
					$this->update_state( array(
						'theme_quarantine_skipped' => true,
					) );
					$this->logger->log(
						'migration',
						'warning',
						__( 'No core default theme was available to force during migration; destination theme bootstrap risk remains.', 'admin-site-enhancements' ),
						array()
					);
				}
				if ( method_exists( $this->archive, 'add_wp_content_excluded_path_prefixes' ) ) {
					$this->archive->add_wp_content_excluded_path_prefixes( $excluded_prefixes );
				}
				if ( method_exists( $this->archive, 'add_wp_content_excluded_exact_paths' ) ) {
					$deferred_dropins = array(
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
					$this->archive->add_wp_content_excluded_exact_paths( $deferred_dropins );
					$this->maybe_log_deferred_bootstrap_paths( $deferred_dropins );
				}

				// Note: we treat any file-import selection (themes/plugins/uploads) as a full wp-content
				// restore for migration, because the migration sync-delete step operates on all of wp-content.
				$state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
				if ( false === $state ) {
					$state = $this->helper->find_restore_state_file( $migration_id );
				}
				if ( false === $state || ! is_array( $state ) ) {
					$state = array();
				}

				$files_sync_done = ! empty( $state['files_sync_done'] );

				// Chunking: restore a limited number of files per request so we can survive hard timeouts.
				$chunk_size = (int) asenha_site_backup_get_high_compatibility_value( 'files_chunk_size', 250 );

				// Persisted restore mode: 'direct' (ZipArchive extractTo into place) or 'fallback' (extract-to-temp + copy).
				$restore_mode = isset( $state['files_restore_mode'] ) ? sanitize_key( $state['files_restore_mode'] ) : 'direct';

				// -----------------------------------------------------
				// FILE RESTORE (direct/fallback) - resumable
				// -----------------------------------------------------
				if ( ! $files_sync_done ) {
					if ( 'direct' === $restore_mode ) {
						$zip_index    = isset( $state['files_zip_index'] ) ? (int) $state['files_zip_index'] : 0;
						$files_total  = isset( $state['files_total'] ) ? (int) $state['files_total'] : 0;
						$files_offset = isset( $state['files_offset'] ) ? (int) $state['files_offset'] : 0;
						$files_last_zip_index = isset( $state['files_last_zip_index'] ) ? (int) $state['files_last_zip_index'] : $zip_index;
						$files_last_offset    = isset( $state['files_last_offset'] ) ? (int) $state['files_last_offset'] : $files_offset;
						$files_no_progress_count = isset( $state['files_no_progress_count'] ) ? (int) $state['files_no_progress_count'] : 0;
						$force_fallback_due_no_progress = false;
						$files_extract_done = ! empty( $state['files_extract_done'] );
						$files_plugin_staging_slug = isset( $state['files_plugin_staging_slug'] ) ? (string) $state['files_plugin_staging_slug'] : '';

						// Store restored file list for sync-delete step (JSONL of wp-content relative paths).
						$restored_files_list_path = isset( $state['restored_files_list_path'] ) && ! empty( $state['restored_files_list_path'] )
							? (string) $state['restored_files_list_path']
							: ( $temp_dir . '/restored_files.jsonl' );

						// Compute eligible wp-content file count once.
						if ( $files_total <= 0 ) {
							$count = $this->archive->count_eligible_wp_content_files( $package_path );
							if ( is_wp_error( $count ) ) {
								throw new Exception( $count->get_error_message() );
							}
							$files_total = (int) $count;
						}

						// If extraction already completed in a previous request, skip
						// directly to sync-delete. This prevents a dead loop where the
						// worker repeatedly re-opens the ZIP, gets done=true instantly
						// (all entries already processed), but dies before persisting
						// the next step -- causing endless kick-extract-die cycles.
						if ( $files_extract_done ) {
							$files_offset = $files_total;
							$this->update_state( array(
								'files_offset'       => $files_offset,
								'files_extract_done' => true,
								'files_step_stats'   => array(
									'files_imported' => $files_total,
									'total_files'    => $files_total,
								),
								'sub_progress'       => array(
									'label'   => 'importing',
									'current' => $files_offset,
									'total'   => $files_total,
								),
							) );
						}

						if ( ! $files_extract_done ) {

						// File-step progress: 20 -> 40 while restoring files.
						$files_step_progress = 20;
						if ( $files_total > 0 ) {
							$files_step_progress = 20 + ( ( $files_offset / max( $files_total, 1 ) ) * 20 );
						}

						$this->update_state( array(
							'current_step'            => 'files',
							'message'                 => __( 'Importing files', 'admin-site-enhancements' ),
							'progress'                => (int) $files_step_progress,
							'files_total'             => $files_total,
							'files_offset'            => $files_offset,
							'files_zip_index'         => $zip_index,
							'files_last_zip_index'    => $files_last_zip_index,
							'files_last_offset'       => $files_last_offset,
							'files_no_progress_count' => $files_no_progress_count,
							'files_restore_mode'       => 'direct',
							'restored_files_list_path' => $restored_files_list_path,
							'sub_progress'            => array(
								'label'   => 'importing',
								'current' => $files_offset,
								'total'   => $files_total,
							),
						) );

						// Soft time budget to reduce risk of hard request timeouts.
						$time_budget_seconds = (int) asenha_site_backup_get_high_compatibility_value( 'files_time_budget', 20 );
						error_log( 'ASE Migration Files Chunk Start: ' . wp_json_encode( array( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
							'migration_id'             => $migration_id,
							'step'                     => 'files',
							'allow_spawn'              => (bool) $allow_spawn,
							'files_offset_before'      => $files_offset,
							'files_zip_index_before'   => $zip_index,
							'files_total'              => $files_total,
							'files_no_progress_count'  => $files_no_progress_count,
						) ) );

						// Progress callback keeps last_update fresh during extraction.
						// Persist files_zip_index only after a successful batch flush so
						// unflushed entries are not skipped on resume.
						$progress_cb = function ( $current_index, $total_entries, $is_flushed = true, $plugin_staging_slug = '' ) use ( &$zip_index, &$files_plugin_staging_slug ) {
							if ( ! $is_flushed ) {
								$this->update_state( array() );
								return;
							}
							$zip_index                 = $current_index;
							$files_plugin_staging_slug = is_string( $plugin_staging_slug ) ? $plugin_staging_slug : '';
							$this->update_state( array(
								'files_zip_index'            => $current_index,
								'files_plugin_staging_slug'  => $files_plugin_staging_slug,
							) );
						};

						$result = null;
						try {
							$result = $this->archive->extract_wp_content_chunked(
								$package_path,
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
						} catch ( Throwable $extract_error ) {
							$extract_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
							if ( false === $extract_state ) {
								$extract_state = $this->helper->find_restore_state_file( $migration_id );
							}
							if ( is_array( $extract_state ) ) {
								$extract_state['last_extract_error_message'] = sanitize_text_field( (string) $extract_error->getMessage() );
								$extract_state['last_extract_error_file']    = wp_basename( (string) $extract_error->getFile() );
								$extract_state['last_extract_error_line']    = (int) $extract_error->getLine();
								$extract_state['last_update']                = time();
								$this->helper->save_restore_state_file( $migration_id, $extract_state, $this->backup_dir );
							}
							throw $extract_error;
						}

						if ( is_wp_error( $result ) ) {
							$err_data = $result->get_error_data();
							if ( is_array( $err_data ) && isset( $err_data['plugin_staging_slug'] ) ) {
								$files_plugin_staging_slug = (string) $err_data['plugin_staging_slug'];
								$this->update_state( array(
									'files_plugin_staging_slug' => $files_plugin_staging_slug,
								) );
							}

							$recoverable_direct_error_codes = array(
								'destination_not_writable',
								'invalid_destination',
								'extract_destination_not_writable',
								'extract_parent_dir_create_failed',
								'extract_write_failed',
								'extract_entry_failed',
								'plugin_staging_commit_failed',
							);

							$archive_preflight_verified = ! empty( $state['archive_preflight_verified'] );
							if ( $archive_preflight_verified ) {
								$recoverable_direct_error_codes[] = 'extract_entry_unreadable';
							}

							// Fall back to temp+queue mode for recoverable destination/write failures.
							if ( in_array( $result->get_error_code(), $recoverable_direct_error_codes, true ) ) {
								$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );
								$files_plugin_staging_slug = '';
								$this->update_state( array(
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
							$prev_zip_index   = $files_last_zip_index;
							$prev_files_offset = $files_last_offset;
							$zip_index     = isset( $result['next_index'] ) ? (int) $result['next_index'] : $zip_index;
							$chunk_added   = isset( $result['files_extracted'] ) ? (int) $result['files_extracted'] : 0;
							$files_offset += $chunk_added;

							if ( $files_total > 0 && $files_offset > $files_total ) {
								$files_offset = $files_total;
							}

							$has_chunk_progress = ( $chunk_added > 0 ) || ( $zip_index > $prev_zip_index ) || ( $files_offset > $prev_files_offset );
							if ( ! empty( $result['done'] ) ) {
								$files_no_progress_count   = 0;
								$files_extract_done        = true;
								$files_offset              = $files_total;
								$files_plugin_staging_slug = '';
								$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );

								// Persist files_extract_done directly to the state file
								// BEFORE calling update_state(). The latter touches
								// get_transient/set_transient which can trigger a PHP
								// fatal when the database connection is broken (e.g.
								// extracted source-site plugins poisoning WP bootstrap).
								// File-based persistence bypasses the DB entirely.
								$direct_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
								if ( false === $direct_state ) {
									$direct_state = $this->helper->find_restore_state_file( $migration_id );
								}
								if ( is_array( $direct_state ) ) {
									$direct_state['files_extract_done']         = true;
									$direct_state['files_offset']               = $files_total;
									$direct_state['files_plugin_staging_slug']  = '';
									$direct_state['files_step_stats']           = array(
										'files_imported' => $files_total,
										'total_files'    => $files_total,
									);
									$direct_state['last_update']                = time();
									$this->helper->save_restore_state_file( $migration_id, $direct_state, $this->backup_dir );
								}
							} elseif ( $has_chunk_progress ) {
								$files_no_progress_count = 0;
							} else {
								$files_no_progress_count++;
							}

							if ( empty( $result['done'] ) && $files_no_progress_count >= 3 ) {
								$force_fallback_due_no_progress = true;
								$restore_mode                   = 'fallback';
								$files_no_progress_count        = 0;
								$files_plugin_staging_slug      = '';
								$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );
								error_log( 'ASE Migration Files Chunk No Progress: switching to fallback mode for migration_id=' . $migration_id . ', files_zip_index=' . $zip_index . ', files_offset=' . $files_offset ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
							}

							$files_chunk_state = array(
								'files_zip_index'            => $zip_index,
								'files_last_zip_index'       => $zip_index,
								'files_offset'               => $files_offset,
								'files_last_offset'          => $files_offset,
								'files_total'                => $files_total,
								'files_no_progress_count'    => $files_no_progress_count,
								'files_restore_mode'         => $restore_mode,
								'files_extract_done'         => $files_extract_done,
								'files_plugin_staging_slug'  => $files_plugin_staging_slug,
								'last_file'                  => isset( $result['last_file'] ) ? $result['last_file'] : '',
								'sub_progress'               => array(
									'label'   => 'importing',
									'current' => $files_offset,
									'total'   => $files_total,
								),
							);
							if ( $files_extract_done ) {
								$files_chunk_state['files_step_stats'] = array(
									'files_imported' => $files_total,
									'total_files'    => $files_total,
								);
							}
							$this->update_state( $files_chunk_state );
							error_log( 'ASE Migration Files Chunk End: ' . wp_json_encode( array( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
								'migration_id'             => $migration_id,
								'step'                     => 'files',
								'allow_spawn'              => (bool) $allow_spawn,
								'files_offset_after'       => $files_offset,
								'files_zip_index_after'    => $zip_index,
								'files_chunk_added'        => $chunk_added,
								'files_done'               => ! empty( $result['done'] ),
								'files_restore_mode'       => $restore_mode,
							) ) );

							// If we haven't finished restoring files, spawn the next chunk and return early.
							if ( empty( $result['done'] ) ) {
								if ( $force_fallback_due_no_progress ) {
									// Continue to fallback mode in this same request.
								} else {
									if ( $allow_spawn ) {
										$this->release_migration_lock();
										$this->helper->spawn_migration_request( $migration_id );
									}
									return true;
								}
							}
						}

						} // End if ( ! $files_extract_done ).
					}

					// FALLBACK MODE: extract to temp then restore from a persisted queue.
					if ( 'fallback' === $restore_mode ) {
						$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );

						// Ensure wp-content is present in temp dir.
						if ( ! is_dir( $temp_dir . '/wp-content' ) ) {
							$this->update_state( array(
								'current_step' => 'extracting',
								'message'      => __( 'Extracting package', 'admin-site-enhancements' ),
								'progress'     => 5,
								'sub_progress' => array(
									'label'          => 'extracting',
									'extracted_size' => 0,
									'total_size'     => 0,
								),
								'temp_dir'     => $temp_dir,
							) );

							$extracted = $this->archive->extract_archive(
								$package_path,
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

						$queue_path       = $temp_dir . '/restore_queue_wpcontent.jsonl';
						$queue_total      = isset( $state['files_total'] ) ? (int) $state['files_total'] : 0;
						$queue_byte_offset = isset( $state['files_queue_byte_offset'] ) ? (int) $state['files_queue_byte_offset'] : 0;
						$files_offset     = isset( $state['files_offset'] ) ? (int) $state['files_offset'] : 0;

						// Build restore queue once.
						if ( ! file_exists( $queue_path ) || $queue_total <= 0 ) {
							// Avoid overwriting the currently running ASE plugin mid-migration.
							// Keep the safe theme out of this queue too; it is installed from
							// the package after sync-delete so the live copy can keep booting.
							$this->exclude_migration_quarantine_theme_paths( $state );
							$this->file_handler->set_excluded_directories( array(
								'admin-site-enhancements-freemium',
								'admin-site-enhancements-pro',
							) );

							$queue_total = $this->file_handler->write_restore_queue_file( $temp_dir . '/wp-content', $queue_path, true );
							if ( is_wp_error( $queue_total ) ) {
								throw new Exception( $queue_total->get_error_message() );
							}
							$queue_total       = (int) $queue_total;
							$queue_byte_offset = 0;
							$this->update_state( array(
								'files_total'             => $queue_total,
								'files_queue_byte_offset' => 0,
							) );
						}

						$files_step_progress = 20;
						if ( $queue_total > 0 ) {
							$files_step_progress = 20 + ( ( $files_offset / max( $queue_total, 1 ) ) * 20 );
						}

						$this->update_state( array(
							'current_step'       => 'files',
							'message'            => __( 'Importing files', 'admin-site-enhancements' ),
							'progress'           => (int) $files_step_progress,
							'files_total'        => $queue_total,
							'files_offset'       => $files_offset,
							'files_restore_mode' => 'fallback',
							'sub_progress'       => array(
								'label'   => 'importing',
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
						$chunk_added       = isset( $result['files_restored_in_chunk'] ) ? (int) $result['files_restored_in_chunk'] : 0;
						$files_offset     += $chunk_added;

						if ( ! empty( $result['done'] ) && $queue_total > 0 && $files_offset < $queue_total ) {
							$queue_total = $files_offset;
						}

						$fallback_chunk_state = array(
							'files_offset'             => $files_offset,
							'files_total'              => $queue_total,
							'files_queue_byte_offset'  => $queue_byte_offset,
							'last_file'                => isset( $result['last_file'] ) ? $result['last_file'] : '',
							'sub_progress'             => array(
								'label'   => 'importing',
								'current' => $files_offset,
								'total'   => $queue_total,
							),
						);
						if ( ! empty( $result['done'] ) ) {
							$fallback_chunk_state['files_step_stats'] = array(
								'files_imported' => $queue_total,
								'total_files'    => $queue_total,
							);
						}
						$this->update_state( $fallback_chunk_state );

						if ( empty( $result['done'] ) ) {
							if ( $allow_spawn ) {
								$this->release_migration_lock();
								$this->helper->spawn_migration_request( $migration_id );
							}
							return true;
						}
					}
				}

				// -----------------------------------------------------
				// SYNC-DELETE CLEANUP (always whole wp-content) - resumable
				// -----------------------------------------------------
				$state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
				if ( false === $state ) {
					$state = $this->helper->find_restore_state_file( $migration_id );
				}
				if ( false === $state || ! is_array( $state ) ) {
					throw new Exception( __( 'Migration state not found.', 'admin-site-enhancements' ) );
				}

				// Persist step transition early so that if the worker dies during
				// sync-delete setup (building maps/queues for large sites), the
				// next kick knows files extraction is done and doesn't re-enter
				// the extraction loop.
				//
				// Write directly to the state file first (bypasses DB), because
				// update_state() may fatal-crash if the database connection is
				// broken from extracted source-site plugins.
				$direct_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
				if ( false === $direct_state ) {
					$direct_state = $this->helper->find_restore_state_file( $migration_id );
				}
				if ( is_array( $direct_state ) ) {
					$direct_state['files_extract_done'] = true;
					$direct_state['current_step']       = 'files';
					$direct_state['message']            = __( 'Cleaning up extra files', 'admin-site-enhancements' );
					$direct_state['last_update']        = time();
					$files_imported_count = isset( $direct_state['files_total'] ) ? (int) $direct_state['files_total'] : 0;
					if ( $files_imported_count > 0 ) {
						$direct_state['files_step_stats'] = array(
							'files_imported' => $files_imported_count,
							'total_files'    => $files_imported_count,
						);
					}
					$this->helper->save_restore_state_file( $migration_id, $direct_state, $this->backup_dir );
				}
				$files_imported_count = isset( $state['files_total'] ) ? (int) $state['files_total'] : 0;
				$sync_delete_state    = array(
					'current_step'       => 'files',
					'message'            => __( 'Cleaning up extra files', 'admin-site-enhancements' ),
					'files_extract_done' => true,
				);
				if ( $files_imported_count > 0 ) {
					$sync_delete_state['files_step_stats'] = array(
						'files_imported' => $files_imported_count,
						'total_files'    => $files_imported_count,
					);
				}
				$this->update_state( $sync_delete_state );

				$sync_done = ! empty( $state['files_sync_done'] );
				if ( ! $sync_done ) {
					$restored_files_list_path = isset( $state['restored_files_list_path'] ) && ! empty( $state['restored_files_list_path'] )
						? (string) $state['restored_files_list_path']
						: ( $temp_dir . '/restored_files.jsonl' );

					// In fallback mode, the restore queue is the authoritative list of restored files.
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

					// One-time safeguard: deactivate plugins that will be removed by this migration
					// before sync-delete starts deleting files across chunked requests.
					$plugin_guard_done = ! empty( $state['files_sync_plugin_guard_done'] );
					if ( ! $plugin_guard_done ) {
						$guard_result = $this->file_handler->deactivate_plugins_missing_from_restored_map( $restored_map_path );
						if ( is_wp_error( $guard_result ) ) {
							throw new Exception( $guard_result->get_error_message() );
						}

						$this->update_state( array(
							'files_sync_plugin_guard_done' => true,
							'files_sync_plugin_guard'      => array(
								'active_removed'   => isset( $guard_result['active_removed'] ) ? (array) $guard_result['active_removed'] : array(),
								'sitewide_removed' => isset( $guard_result['sitewide_removed'] ) ? (array) $guard_result['sitewide_removed'] : array(),
							),
						) );

						// Start sync-delete in the next request so WordPress boots with the updated
						// active plugin set before any plugin files are deleted.
						if ( $allow_spawn ) {
							$this->release_migration_lock();
							$this->helper->spawn_migration_request( $migration_id );
							return true;
						}
					}

					$delete_queue_path  = $temp_dir . '/delete_queue_wpcontent.jsonl';
					$delete_total       = isset( $state['files_delete_total'] ) ? (int) $state['files_delete_total'] : 0;
					$delete_offset      = isset( $state['files_delete_offset'] ) ? (int) $state['files_delete_offset'] : 0;
					$delete_byte_offset = isset( $state['files_delete_queue_byte_offset'] ) ? (int) $state['files_delete_queue_byte_offset'] : 0;

					// Build the delete queue once.
					if ( ! file_exists( $delete_queue_path ) || $delete_total <= 0 ) {
						// Ensure we never delete the currently running ASE plugin during migration.
						// The safe theme is absent from the restored map because extract skipped
						// it. Exclude it here so sync-delete does not remove the live copy.
						$this->exclude_migration_quarantine_theme_paths( $state );
						$this->file_handler->set_excluded_directories( array(
							'admin-site-enhancements-freemium',
							'admin-site-enhancements-pro',
						) );

						$delete_total = $this->file_handler->build_delete_queue_wp_content( WP_CONTENT_DIR, $restored_map_path, $delete_queue_path );
						if ( is_wp_error( $delete_total ) ) {
							throw new Exception( $delete_total->get_error_message() );
						}
						$delete_total       = (int) $delete_total;
						$delete_offset      = 0;
						$delete_byte_offset = 0;
						$this->update_state( array(
							'files_delete_total'             => $delete_total,
							'files_delete_offset'            => 0,
							'files_delete_queue_byte_offset' => 0,
						) );
					}

					// If there is nothing to delete, still remove plugin/theme directories
					// that only contain files the delete scan skips (for example data/.htaccess).
					if ( $delete_total <= 0 ) {
						$files_sync_result = $this->finish_migration_files_sync( $restored_map_path, $state, $package_path, $archive_passphrase );
						if ( is_wp_error( $files_sync_result ) ) {
							throw new Exception( $files_sync_result->get_error_message() );
						}
					} else {
						// Cleanup progress: 40 -> 45 within files step.
						$cleanup_progress = 40;
						if ( $delete_total > 0 ) {
							$cleanup_progress = 40 + ( ( $delete_offset / max( $delete_total, 1 ) ) * 5 );
						}

						$this->update_state( array(
							'current_step' => 'files',
							'message'      => __( 'Cleaning up extra files', 'admin-site-enhancements' ),
							'progress'     => (int) $cleanup_progress,
							'sub_progress' => array(
								'label'   => 'cleaning',
								'current' => $delete_offset,
								'total'   => $delete_total,
							),
						) );

						error_log( 'ASE Migration Sync-Delete Chunk Start: ' . wp_json_encode( array( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
							'migration_id'              => $migration_id,
							'files_delete_offset_before' => $delete_offset,
							'files_delete_total'        => $delete_total,
						) ) );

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

						$deleted_in_chunk   = isset( $delete_result['deleted_in_chunk'] ) ? (int) $delete_result['deleted_in_chunk'] : 0;
						$delete_offset     += $deleted_in_chunk;
						$delete_byte_offset = isset( $delete_result['next_byte_offset'] ) ? (int) $delete_result['next_byte_offset'] : $delete_byte_offset;

						$cleanup_progress = 40;
						if ( $delete_total > 0 ) {
							$cleanup_progress = 40 + ( ( $delete_offset / max( $delete_total, 1 ) ) * 5 );
						}

						$this->update_state( array(
							'files_delete_offset'            => $delete_offset,
							'files_delete_queue_byte_offset' => $delete_byte_offset,
							'progress'                       => (int) $cleanup_progress,
							'last_file'                      => isset( $delete_result['last_file'] ) ? $delete_result['last_file'] : '',
							'sub_progress'                   => array(
								'label'   => 'cleaning',
								'current' => $delete_offset,
								'total'   => $delete_total,
							),
						) );

						error_log( 'ASE Migration Sync-Delete Chunk End: ' . wp_json_encode( array( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
							'migration_id'             => $migration_id,
							'files_delete_offset_after' => $delete_offset,
							'files_delete_total'       => $delete_total,
							'deleted_in_chunk'         => $deleted_in_chunk,
							'done'                     => ! empty( $delete_result['done'] ),
						) ) );

						if ( empty( $delete_result['done'] ) ) {
							if ( $allow_spawn ) {
								$this->release_migration_lock();
								$this->helper->spawn_migration_request( $migration_id );
							}
							return true;
						}

						$files_sync_result = $this->finish_migration_files_sync( $restored_map_path, $state, $package_path, $archive_passphrase );
						if ( is_wp_error( $files_sync_result ) ) {
							throw new Exception( $files_sync_result->get_error_message() );
						}
					}
				}

				// Finalize files step stats (best-effort).
				$final_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
				if ( false === $final_state ) {
					$final_state = $this->helper->find_restore_state_file( $migration_id );
				}
				if ( false === $final_state || ! is_array( $final_state ) ) {
					$final_state = $state;
				}

				$final_files_total  = isset( $final_state['files_total'] ) ? (int) $final_state['files_total'] : 0;
				$final_files_offset = isset( $final_state['files_offset'] ) ? (int) $final_state['files_offset'] : $final_files_total;
				$files_imported     = $final_files_total > 0 ? $final_files_total : $final_files_offset;

				$this->update_state( array(
					'progress'     => 45,
					'message'      => __( 'Files imported successfully.', 'admin-site-enhancements' ),
					// Persist files step stats in a dedicated field so the poller can read them
					// even after the sub_progress has been overwritten by the next step.
					'files_step_completed' => true,
					'files_step_stats'     => array(
						'files_imported' => $files_imported,
						'total_files'    => $files_imported,
					),
					'sub_progress' => array(
						'label'          => 'done',
						'files_imported' => $files_imported,
						'total_files'    => $files_imported,
					),
				) );
			}

			// =====================================================
			// PHASE 3: SEARCH/REPLACE ON SQL FILE (45-60%)
			// =====================================================
			$sql_file = $temp_dir . '/database.sql';

			// Check if we're resuming from a database import chunk (skip search/replace if so).
			$is_db_resuming_for_sr = isset( $state['db_byte_offset'] ) && (int) $state['db_byte_offset'] > 0;

			if ( $import_database && file_exists( $sql_file ) && ! $is_db_resuming_for_sr ) {
				// Get search/replace configuration
				$old_url = isset( $search_replace_config['old_url'] ) ? $search_replace_config['old_url'] : '';
				$new_url = isset( $search_replace_config['new_url'] ) ? $search_replace_config['new_url'] : get_site_url();

				// Auto-detect URLs from manifest if not provided
				if ( empty( $old_url ) && ! empty( $manifest['site_url'] ) ) {
					$old_url = $manifest['site_url'];
				}

				// Get path information
				$old_path = isset( $search_replace_config['old_path'] ) ? (string) $search_replace_config['old_path'] : '';
				if ( empty( $old_path ) && ! empty( $manifest['abspath'] ) ) {
					$old_path = (string) $manifest['abspath'];
				}
				$new_path = isset( $search_replace_config['new_path'] ) ? (string) $search_replace_config['new_path'] : ABSPATH;

				// Determine if URL/path changes exist (normalize to avoid false mismatches).
				$old_url_cmp  = untrailingslashit( (string) $old_url );
				$new_url_cmp  = untrailingslashit( (string) $new_url );
				$has_url_change = ( '' !== $old_url_cmp && '' !== $new_url_cmp && $old_url_cmp !== $new_url_cmp );

				$old_path_cmp = wp_normalize_path( untrailingslashit( (string) $old_path ) );
				$new_path_cmp = wp_normalize_path( untrailingslashit( (string) $new_path ) );
				$has_path_change = ( '' !== $old_path_cmp && '' !== $new_path_cmp && $old_path_cmp !== $new_path_cmp );

				// Run search/replace when URLs OR paths differ.
				if ( $has_url_change || $has_path_change ) {
					$this->update_state( array(
						'current_step' => 'search_replace',
						'progress'     => 50,
						'message'      => __( 'Performing search and replace on SQL file', 'admin-site-enhancements' ),
						'sub_progress' => array(
							'label' => 'starting',
						),
					) );

					// Always perform search/replace on the SQL file before import.
					// Use streaming method to avoid memory exhaustion.
					$sr_result = $this->search_replace->replace_in_sql_file_streaming(
						$sql_file,
						$old_url,
						$new_url,
						$old_path,
						$new_path,
						array( $this, 'search_replace_progress_callback' )
					);

					if ( is_wp_error( $sr_result ) ) {
						throw new Exception( $sr_result->get_error_message() );
					}

					// Store search/replace stats in a dedicated field that persists throughout migration
					$search_replace_stats = array(
						'url_replacements'  => isset( $sr_result['url_replacements'] ) ? $sr_result['url_replacements'] : 0,
						'path_replacements' => isset( $sr_result['path_replacements'] ) ? $sr_result['path_replacements'] : 0,
						'serialized_fixes'  => isset( $sr_result['serialized_fixes'] ) ? $sr_result['serialized_fixes'] : 0,
					);

					$this->update_state( array(
						'progress'                      => 60,
						'message'                       => __( 'Search and replace completed.', 'admin-site-enhancements' ),
						'search_replace_stats'          => $search_replace_stats,
						// Persist search/replace completion flag so the poller can detect it
						// even after the sub_progress has been overwritten by the database step.
						'search_replace_step_completed' => true,
						'search_replace_step_stats'     => $search_replace_stats,
						'sub_progress'                  => array(
							'label'             => 'done',
							'url_replacements'  => $search_replace_stats['url_replacements'],
							'path_replacements' => $search_replace_stats['path_replacements'],
							'serialized_fixes'  => $search_replace_stats['serialized_fixes'],
						),
					) );
				} else {
					$this->update_state( array(
						'current_step' => 'search_replace',
						'progress'     => 60,
						'message'      => __( 'No URL or path changes detected, skipping search/replace.', 'admin-site-enhancements' ),
					) );
				}
			}

			// =====================================================
			// PHASE 4: DATABASE IMPORT (60-90%)
			// =====================================================
			// Get database stats from manifest (set during backup operation)
			$manifest_table_count = isset( $manifest['db_table_count'] ) ? (int) $manifest['db_table_count'] : 0;
			$manifest_row_count   = isset( $manifest['db_row_count'] ) ? (int) $manifest['db_row_count'] : 0;

			if ( $import_database && file_exists( $sql_file ) ) {
				// Database import is always handed off to a standalone Migration DB Runner script
				// (does not require WordPress bootstrap), so we avoid long-running imports here.

				// If the runner is already active for this migration, do NOT overwrite its state.
				// This prevents the UI from losing runner-provided sub_progress fields (e.g. current_table_name)
				// when a migration worker is re-triggered while the runner is still progressing.
				if ( $this->helper->is_mysql_database() && is_array( $state ) && isset( $state['current_step'] ) && 'database' === $state['current_step'] && ! empty( $state['db_runner_started_at'] ) && ! empty( $state['db_runner_active'] ) ) {
					if ( $allow_spawn && ! empty( $state['db_runner_url'] ) && ! empty( $state['db_runner_token'] ) ) {
						$runner_filename = ! empty( $state['db_runner_filename'] ) ? sanitize_file_name( (string) $state['db_runner_filename'] ) : '';
						$runner_url      = ! empty( $runner_filename )
							? $this->helper->normalize_migration_db_runner_url( $runner_filename, (string) $state['db_runner_url'] )
							: esc_url_raw( (string) $state['db_runner_url'] );
						if ( ! empty( $runner_url ) && $runner_url !== (string) $state['db_runner_url'] ) {
							$this->update_state( array( 'db_runner_url' => $runner_url ) );
						}
						$this->release_migration_lock();
						$this->helper->spawn_migration_db_runner_request( $runner_url, $migration_id, (string) $state['db_runner_token'] );
					}
					return true;
				}

				// Check if we're resuming from a previous database import chunk.
				$db_byte_offset      = isset( $state['db_byte_offset'] ) ? (int) $state['db_byte_offset'] : 0;
				$db_tables_completed = isset( $state['db_tables_completed'] ) ? (int) $state['db_tables_completed'] : 0;
				$db_rows_imported    = isset( $state['db_rows_imported'] ) ? (int) $state['db_rows_imported'] : 0;
				$db_sql_objects      = isset( $state['db_sql_objects'] ) && is_array( $state['db_sql_objects'] ) ? $state['db_sql_objects'] : array();
				$is_db_resuming      = $db_byte_offset > 0;

				// Preserve any runner-provided table context so the UI doesn't temporarily lose it
				// during handoff state updates.
				$preserve_current_table_name = '';
				$preserve_current_expected_rows = 0;
				if ( isset( $state['sub_progress'] ) && is_array( $state['sub_progress'] ) ) {
					if ( ! empty( $state['sub_progress']['current_table_name'] ) ) {
						$preserve_current_table_name = (string) $state['sub_progress']['current_table_name'];
					}
					if ( ! empty( $state['sub_progress']['current_table_rows_expected'] ) ) {
						$preserve_current_expected_rows = (int) $state['sub_progress']['current_table_rows_expected'];
					}
				}

				// Store cleanup paths BEFORE database import (for fallback cleanup)
				// Only update if this is the first chunk (not resuming).
				if ( ! $is_db_resuming ) {
					$this->update_state( array(
						'current_step'    => 'database',
						'progress'        => 65,
						'message'         => __( 'Importing database', 'admin-site-enhancements' ),
						'cleanup_pending' => true,
						'cleanup_paths'   => array(
							'temp_dir' => $temp_dir,
						),
						'database_stats'  => array(
							'total_tables' => $manifest_table_count,
							'total_rows'   => $manifest_row_count,
						),
						'sub_progress'    => array(
							'label'   => 'importing',
							'current' => 0,
							'total'   => $manifest_table_count,
						),
					) );
				}

				// Save Freemius license options before database import (only on first chunk).
				// This preserves the target site's license which would otherwise be
				// overwritten by the source site's license data.
				$this->freemius_temp_file = $temp_dir . '/.freemius_preserve.json';
				if ( ! $is_db_resuming ) {
					$this->save_freemius_options( $this->freemius_temp_file );
				}

				// Preserve target site's WordPress core options before database import (only on first chunk).
				// This prevents "Database Update Required" prompt when source and target
				// have different WordPress versions.
				if ( ! $is_db_resuming ) {
					$preserved_options = array(
						'db_version'         => get_option( 'db_version' ),
						'initial_db_version' => get_option( 'initial_db_version' ),
					);
					// Store preserved options in temp file for resumed chunks.
					$preserved_options_file = $temp_dir . '/.preserved_wp_options.json';
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					file_put_contents( $preserved_options_file, wp_json_encode( $preserved_options ) );
				}

				// Import SQL file via a standalone runner script installed into ABSPATH. This lets the
				// import keep progressing even if WordPress/admin-ajax.php becomes unavailable while
				// core tables are being replaced. Note: URL/path search-replace has already been applied
				// to the SQL file in PHASE 3.
				// SQLite destinations (WordPress Studio) cannot use the mysqli runner; import via $wpdb.
				$runner_filename = '';
				$runner_token    = '';
				$runner_url      = '';
				$use_db_runner   = $this->helper->is_mysql_database();

				// Prefer persisted runner info when resuming.
				if ( $use_db_runner && is_array( $state ) ) {
					if ( ! empty( $state['db_runner_filename'] ) ) {
						$runner_filename = sanitize_file_name( (string) $state['db_runner_filename'] );
					}
					if ( ! empty( $state['db_runner_token'] ) ) {
						$runner_token = (string) $state['db_runner_token'];
					}
					if ( ! empty( $state['db_runner_url'] ) ) {
						$runner_url = esc_url_raw( (string) $state['db_runner_url'] );
					}
				}

				// Create runner if this is the first DB handoff, or if the runner file is missing.
				$runner_path = '';
				if ( ! empty( $runner_filename ) ) {
					$runner_path = trailingslashit( ABSPATH ) . $runner_filename;
				}

				if ( $use_db_runner && ( empty( $runner_filename ) || empty( $runner_token ) || empty( $runner_url ) || empty( $runner_path ) || ! file_exists( $runner_path ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					// Generate a random token and a non-guessable filename.
					$attempts = 0;
					do {
						$attempts++;
						$runner_token    = wp_generate_password( 32, false, false );
						$runner_suffix   = wp_generate_password( 16, false, false );
						$runner_filename = 'asenha-migration-db-runner-' . $runner_suffix . '.php';
						$runner_path     = trailingslashit( ABSPATH ) . $runner_filename;
					} while ( file_exists( $runner_path ) && $attempts < 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists

					// Generate script content and install via WP_Filesystem.
					$loaded = ASENHA_Site_Backup_Helper::load_script_generator();
					if ( is_wp_error( $loaded ) ) {
						throw new Exception( $loaded->get_error_message() );
					}

					$script_content = ASENHA_Site_Backup_Script_Generator::generate_migration_db_runner_script_content(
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
						throw new Exception( $script_content->get_error_message() );
					}

					$installed = $this->helper->install_migration_db_runner_script( $runner_filename, $script_content );
					if ( is_wp_error( $installed ) ) {
						throw new Exception( $installed->get_error_message() );
					}

					$runner_url = $this->helper->get_migration_db_runner_url( $runner_filename );
				}

				if ( $use_db_runner ) {
					if ( ! empty( $runner_filename ) ) {
						$runner_url = $this->helper->normalize_migration_db_runner_url( $runner_filename, $runner_url );
					}

					if ( empty( $runner_url ) ) {
						throw new Exception( __( 'Could not determine a valid Migration DB runner URL.', 'admin-site-enhancements' ) );
					}

					// Persist runner info + current checkpoint so the runner can resume reliably.
					$this->update_state( array(
						'db_runner_filename'   => $runner_filename,
						'db_runner_token'      => $runner_token,
						'db_runner_url'        => $runner_url,
						'db_runner_started_at' => time(),
						'db_runner_active'     => true,
						// Persist checkpoint fields for runner use and UI polling.
						'db_byte_offset'       => (int) $db_byte_offset,
						'db_tables_completed'  => (int) $db_tables_completed,
						'db_rows_imported'     => (int) $db_rows_imported,
						'db_sql_objects'       => is_array( $db_sql_objects ) ? $db_sql_objects : array(),
						'sub_progress'         => array(
							'label'        => 'importing',
							'current'      => (int) $db_tables_completed,
							'total'        => (int) $manifest_table_count,
							'rows_imported' => (int) $db_rows_imported,
							'current_table_name' => $preserve_current_table_name,
							'current_table_rows_expected' => (int) $preserve_current_expected_rows,
						),
					) );

					// Spawn runner and return early. The runner will keep spawning itself until complete.
					if ( $allow_spawn ) {
						$this->release_migration_lock();
						$this->helper->spawn_migration_db_runner_request( $runner_url, $migration_id, $runner_token );
					}
					return true;
				}

				// SQLite cannot use the mysqli runner. Stream via $wpdb so large dumps
				// can resume across worker requests instead of loading the full SQL file.
				$db_time_limit = 15;
				if ( function_exists( 'asenha_site_backup_get_high_compatibility_value' ) ) {
					$db_time_limit = (int) asenha_site_backup_get_high_compatibility_value( 'files_time_budget', 15 );
				}
				$db_time_limit = max( 5, $db_time_limit );

				$result = $this->db_handler->import_database_streaming(
					$sql_file,
					$manifest,
					array( $this, 'database_import_progress_callback' ),
					array(
						'byte_offset'      => $db_byte_offset,
						'time_limit'       => $db_time_limit,
						'tables_completed' => $db_tables_completed,
						'rows_imported'    => $db_rows_imported,
						'sql_objects'      => $db_sql_objects,
					)
				);
				if ( is_wp_error( $result ) ) {
					throw new Exception( $result->get_error_message() );
				}
				if ( ! empty( $result['chunked'] ) ) {
					$this->update_state(
						array(
							'current_step'        => 'database',
							'db_byte_offset'      => isset( $result['byte_offset'] ) ? (int) $result['byte_offset'] : $db_byte_offset,
							'db_tables_completed' => isset( $result['tables_completed'] ) ? (int) $result['tables_completed'] : $db_tables_completed,
							'db_rows_imported'    => isset( $result['rows_imported'] ) ? (int) $result['rows_imported'] : $db_rows_imported,
							'db_sql_objects'      => ( isset( $result['sql_objects'] ) && is_array( $result['sql_objects'] ) ) ? $result['sql_objects'] : $db_sql_objects,
							'sub_progress'        => array(
								'label'                         => 'importing',
								'current'                       => isset( $result['tables_completed'] ) ? (int) $result['tables_completed'] : $db_tables_completed,
								'total'                         => (int) $manifest_table_count,
								'rows_imported'                 => isset( $result['rows_imported'] ) ? (int) $result['rows_imported'] : $db_rows_imported,
								'current_table_name'            => isset( $result['current_table_name'] ) ? (string) $result['current_table_name'] : $preserve_current_table_name,
								'current_table_rows_expected'   => isset( $result['current_expected_rows'] ) ? (int) $result['current_expected_rows'] : $preserve_current_expected_rows,
							),
						)
					);
					if ( $allow_spawn ) {
						$this->release_migration_lock();
						$this->helper->spawn_migration_request( $migration_id );
					}
					return true;
				}
				if ( ! empty( $this->freemius_temp_file ) ) {
					$this->restore_freemius_options( $this->freemius_temp_file );
				}
			}

			// =====================================================
			// PHASE 5: CLEANUP (90-95%)
			// =====================================================
			$this->update_state( array(
				'current_step' => 'cleanup',
				'progress'     => 92,
				'message'      => __( 'Finalizing', 'admin-site-enhancements' ),
			) );

			// Delete temp directory
			if ( ! empty( $temp_dir ) && is_dir( $temp_dir ) ) {
				$this->file_handler->delete_directory( $temp_dir );
			}
			$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );

			// Remove the migration worker and quarantine mu-plugins now that migration is complete.
			$this->remove_migration_worker_mu_plugin();
			$this->remove_migration_quarantine_mu_plugin( $migration_id, true );

			$this->update_state( array(
				'progress'          => 95,
				'message'           => __( 'Cleanup completed.', 'admin-site-enhancements' ),
				'cleanup_pending'   => false,
				'cleanup_completed' => true,
			) );

			// Flush persistent object cache after database import.
			// The SQL import replaced the entire database, so the alloptions cache is stale.
			// Without this flush, get_option() / update_option() would read/write against
			// stale cached values when a persistent object cache (Redis, Memcached, etc.) is active.
			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}

			// Log success with source URL and filename
			$source_url = isset( $search_replace_config['old_url'] ) ? $search_replace_config['old_url'] : '';
			if ( ! empty( $source_url ) ) {
				$log_message = sprintf(
					/* translators: %1$s: source URL, %2$s: filename */
					__( 'Migration from %1$s completed (%2$s)', 'admin-site-enhancements' ),
					$source_url,
					$filename
				);
			} else {
				$log_message = sprintf(
					/* translators: %s: filename */
					__( 'Migration completed (%s)', 'admin-site-enhancements' ),
					$filename
				);
			}
			$this->logger->log( 'migration', 'completed', $log_message, array(
				'filename'   => $filename,
				'components' => $components,
				'source_url' => $source_url,
				'new_url'    => isset( $search_replace_config['new_url'] ) ? $search_replace_config['new_url'] : get_site_url(),
			) );

			// Final state (merged into cleanup): frontend will show completion UI.
			$completion_message = __( 'Migration completed successfully! Redirecting to login', 'admin-site-enhancements' );

			$this->update_state( array(
				'status'             => 'completed',
				'current_step'       => 'cleanup',
				'progress'           => 100,
				'message'            => $completion_message,
				'finalized'          => true,
				'finalized_at'       => time(),
				'redirect_countdown' => 60,
				'redirect_url'       => wp_login_url(),
			) );

			// If this migration came from site-to-site transfer and did NOT use the standalone DB runner
			// (e.g. files-only migration), finalize the transfer here.
			$this->maybe_finalize_transfer_on_completion( $transfer_id, $package_path );

			// Schedule cleanup of state file after 60 seconds to allow frontend to read final state
			$this->schedule_cleanup( $migration_id );
			$this->helper->delete_operation_secret( $migration_id, $this->backup_dir );

			return array(
				'success' => true,
				'message' => __( 'Migration completed successfully.', 'admin-site-enhancements' ),
			);

		} catch ( Throwable $e ) {
			// Clean up Freemius temp file to prevent license data leakage
			if ( ! empty( $this->freemius_temp_file ) ) {
				$this->cleanup_freemius_temp_file( $this->freemius_temp_file );
			}

			// Remove the migration worker mu-plugin on failure.
			$this->remove_migration_worker_mu_plugin();

			// Quarantine failure semantics: once plugin files have been mutated, keep
			// ASE-only quarantine active so the destination remains recoverable.
			$failure_state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
			if ( false === $failure_state ) {
				$failure_state = $this->helper->find_restore_state_file( $migration_id );
			}
			$files_touched = is_array( $failure_state ) && ! empty( $failure_state['plugin_quarantine_files_touched'] );

			$failure_update = array(
				'status'            => 'failed',
				'message'           => $e->getMessage(),
				'error'             => $e->getMessage(),
				'finalized'         => false,
				'cleanup_pending'   => false,
				'cleanup_completed' => true,
			);

			if ( $files_touched ) {
				$failure_update['plugin_quarantine_active']             = true;
				$failure_update['plugin_quarantine_kept_after_failure'] = true;
				error_log( 'ASE Migration Quarantine: kept after failure for migration_id=' . $migration_id . ', reason=' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			} else {
				$this->remove_migration_quarantine_mu_plugin( $migration_id, true );
			}

			// Cleanup temp directory on failure
			if ( ! empty( $temp_dir ) && is_dir( $temp_dir ) ) {
				$this->file_handler->delete_directory( $temp_dir );
			}
			$this->archive->cleanup_incoming_extract_directory( $this->backup_dir );

			$this->update_state( $failure_update );

			// Log failure with context
			$source_url = isset( $search_replace_config['old_url'] ) ? $search_replace_config['old_url'] : '';
			$log_message = sprintf(
				/* translators: %s: error message */
				__( 'Migration failed: %s', 'admin-site-enhancements' ),
				$e->getMessage()
			);
			$this->logger->log( 'migration', 'failed', $log_message, array(
				'migration_id' => $migration_id,
				'filename'     => $filename,
				'source_url'   => $source_url,
				'diagnostics'  => $failure_diagnostics,
			) );

			// Schedule cleanup of state file after 60 seconds to allow frontend to read final state
			$this->schedule_cleanup( $migration_id );
			$this->helper->delete_operation_secret( $migration_id, $this->backup_dir );

			return new WP_Error( 'migration_failed', $e->getMessage() );
		} finally {
			$this->release_migration_lock();
		}
	}

	/**
	 * Normalize a filename for base/parent matching in imported flows.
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
			if ( preg_match( '/^[0-9a-f]{8}_/i', $filename ) ) {
				$filename = preg_replace( '/^[0-9a-f]{8}_/i', '', $filename );
			}
		}

		return $filename;
	}

	/**
	 * Build stable chain key for matching imported/local artifacts.
	 *
	 * @since 8.7.0
	 *
	 * @param string $chain_id Chain ID.
	 * @param string $base_filename Base filename.
	 * @param string $template_scope_hash Template scope hash.
	 * @return string
	 */
	private function build_chain_group_key( $chain_id, $base_filename, $template_scope_hash ) {
		$chain_id            = sanitize_text_field( (string) $chain_id );
		$base_filename       = $this->helper->sanitize_backup_filename_basename( (string) $base_filename );
		$template_scope_hash = sanitize_text_field( (string) $template_scope_hash );

		$key = '';
		if ( '' !== $chain_id ) {
			$key = 'cid:' . $chain_id;
		} elseif ( '' !== $base_filename ) {
			$key = 'base:' . $this->normalize_imported_basename_for_match( $base_filename );
		}

		if ( '' === $key ) {
			return '';
		}

		if ( '' !== $template_scope_hash ) {
			$key .= '|th:' . $template_scope_hash;
		}

		return $key;
	}

	/**
	 * Build stable chain key from a metadata array.
	 *
	 * @since 8.7.0
	 *
	 * @param array $meta Metadata.
	 * @return string
	 */
	private function build_chain_group_key_from_meta( $meta ) {
		$meta = is_array( $meta ) ? $meta : array();

		$chain_id = isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '';
		$base     = isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
		$th       = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';

		return $this->build_chain_group_key( $chain_id, $base, $th );
	}

	/**
	 * Determine whether incrementals are contiguous from #1 through target sequence.
	 *
	 * @since 8.7.0
	 *
	 * @param array $have_seq Map of sequence => bool.
	 * @param int   $target_seq Target sequence.
	 * @return bool
	 */
	private function has_contiguous_incremental_sequences( $have_seq, $target_seq ) {
		$target_seq = max( 0, (int) $target_seq );
		if ( $target_seq <= 0 ) {
			return false;
		}

		$have_seq = is_array( $have_seq ) ? $have_seq : array();
		for ( $s = 1; $s <= $target_seq; $s++ ) {
			if ( empty( $have_seq[ $s ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Resolve imported incremental chain from local filesystem artifacts.
	 *
	 * @since 8.7.0
	 *
	 * @param string $group_key Group key for chain matching.
	 * @param int    $target_seq Target sequence.
	 * @param string $manifest_base_filename Base filename from selected package metadata.
	 * @return array{baseline_filename:string,incrementals:array<int,array<string,mixed>>}
	 */
	private function resolve_imported_incremental_chain_from_filesystem( $group_key, $target_seq, $manifest_base_filename ) {
		$group_key      = (string) $group_key;
		$target_seq     = max( 0, (int) $target_seq );
		$manifest_base_filename = $this->helper->sanitize_backup_filename_basename( (string) $manifest_base_filename );
		$manifest_base_norm = $this->normalize_imported_basename_for_match( $manifest_base_filename );

		$resolved = array(
			'baseline_filename' => '',
			'incrementals'      => array(),
		);

		if ( '' === $group_key || $target_seq <= 0 || '' === $this->backup_dir || ! is_dir( $this->backup_dir ) ) {
			return $resolved;
		}

		$meta_suffix        = '.parts.json';
		$baseline_candidates = array();
		$incrementals_by_seq = array();

		try {
			$it = new DirectoryIterator( $this->backup_dir );
			foreach ( $it as $entry ) {
				if ( $entry->isDot() || ! $entry->isFile() ) {
					continue;
				}

				$name = (string) $entry->getFilename();
				if ( '' === $name || 0 !== strpos( $name, 'imported_' ) ) {
					continue;
				}

				$fn = $this->helper->sanitize_backup_filename_basename( $name );
				if ( '' === $fn ) {
					continue;
				}

				$abs = (string) $entry->getPathname();
				$bm  = '';
				$cid = '';
				$bf  = '';
				$ts  = '';
				$seq = 0;

				$is_meta = ( $meta_suffix === substr( $fn, -strlen( $meta_suffix ) ) );
				if ( $is_meta && class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
					$multipart = new ASENHA_Site_Backup_Multipart();
					$meta      = $multipart->read_meta_file( $abs );
					if ( is_array( $meta ) ) {
						$bm  = isset( $meta['backup_method'] ) ? sanitize_key( (string) $meta['backup_method'] ) : '';
						$cid = isset( $meta['chain_id'] ) ? sanitize_text_field( (string) $meta['chain_id'] ) : '';
						$bf  = isset( $meta['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $meta['base_filename'] ) : '';
						$ts  = isset( $meta['template_scope_hash'] ) ? sanitize_text_field( (string) $meta['template_scope_hash'] ) : '';
						$seq = isset( $meta['sequence'] ) ? max( 0, (int) $meta['sequence'] ) : 0;
					}
				} elseif ( preg_match( '/\.zip$/i', $fn ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
					$archive  = new ASENHA_Site_Backup_Archive();
					$manifest = $archive->read_manifest( $abs );
					if ( is_array( $manifest ) ) {
						$bm  = isset( $manifest['backup_method'] ) ? sanitize_key( (string) $manifest['backup_method'] ) : '';
						$cid = isset( $manifest['chain_id'] ) ? sanitize_text_field( (string) $manifest['chain_id'] ) : '';
						$bf  = isset( $manifest['base_filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $manifest['base_filename'] ) : '';
						$ts  = isset( $manifest['template_scope_hash'] ) ? sanitize_text_field( (string) $manifest['template_scope_hash'] ) : '';
						$seq = isset( $manifest['sequence'] ) ? max( 0, (int) $manifest['sequence'] ) : 0;
					}
				}

				if ( '' === $bm ) {
					$parsed = $this->helper->get_backup_type_from_filename( $fn );
					$bm     = ( is_array( $parsed ) && ! empty( $parsed['is_incremental'] ) ) ? 'incremental' : 'baseline';
				}

				$entry_group_key = $this->build_chain_group_key( $cid, $bf, $ts );
				if ( '' === $entry_group_key || $entry_group_key !== $group_key ) {
					continue;
				}

				if ( 'baseline' === $bm ) {
					$baseline_candidates[] = array(
						'filename'             => $fn,
						'mtime'                => (int) $entry->getMTime(),
						'matches_manifest_base' => ( '' !== $manifest_base_norm && $this->normalize_imported_basename_for_match( $fn ) === $manifest_base_norm ),
					);
					continue;
				}

				if ( 'incremental' !== $bm || $seq <= 0 || $seq > $target_seq ) {
					continue;
				}

				$current = isset( $incrementals_by_seq[ $seq ] ) && is_array( $incrementals_by_seq[ $seq ] ) ? $incrementals_by_seq[ $seq ] : null;
				$current_mtime = is_array( $current ) && isset( $current['mtime'] ) ? (int) $current['mtime'] : -1;
				$entry_mtime = (int) $entry->getMTime();

				if ( ! is_array( $current ) || $entry_mtime >= $current_mtime ) {
					$incrementals_by_seq[ $seq ] = array(
						'filename' => $fn,
						'sequence' => $seq,
						'mtime'    => $entry_mtime,
					);
				}
			}
		} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Best-effort only.
		}

		if ( ! empty( $baseline_candidates ) ) {
			usort(
				$baseline_candidates,
				static function( $a, $b ) {
					$am = ! empty( $a['matches_manifest_base'] ) ? 1 : 0;
					$bm = ! empty( $b['matches_manifest_base'] ) ? 1 : 0;
					if ( $am !== $bm ) {
						return $bm - $am;
					}

					$at = isset( $a['mtime'] ) ? (int) $a['mtime'] : 0;
					$bt = isset( $b['mtime'] ) ? (int) $b['mtime'] : 0;
					if ( $at !== $bt ) {
						return $bt - $at;
					}

					$af = isset( $a['filename'] ) ? (string) $a['filename'] : '';
					$bf = isset( $b['filename'] ) ? (string) $b['filename'] : '';
					return strcmp( $af, $bf );
				}
			);

			$resolved['baseline_filename'] = isset( $baseline_candidates[0]['filename'] ) ? (string) $baseline_candidates[0]['filename'] : '';
		}

		if ( ! empty( $incrementals_by_seq ) ) {
			ksort( $incrementals_by_seq, SORT_NUMERIC );
			$resolved_incrementals = array();
			foreach ( $incrementals_by_seq as $row ) {
				if ( ! is_array( $row ) || empty( $row['filename'] ) || empty( $row['sequence'] ) ) {
					continue;
				}

				$resolved_incrementals[] = array(
					'filename' => (string) $row['filename'],
					'sequence' => (int) $row['sequence'],
				);
			}
			$resolved['incrementals'] = $resolved_incrementals;
		}

		return $resolved;
	}

	/**
	 * Finalize site-to-site transfer after a non-runner migration completion.
	 *
	 * This is a best-effort fallback for cases where the migration completes inside WordPress
	 * (e.g. files-only migration) and therefore does not invoke the standalone DB runner
	 * which normally performs transfer finalization.
	 *
	 * @since 8.7.0
	 *
	 * @param string $transfer_id   Transfer ID (UUID) if available.
	 * @param string $package_path  Absolute path to the downloaded transfer archive on target.
	 * @return void
	 */
	private function maybe_finalize_transfer_on_completion( $transfer_id, $package_path ) {
		$transfer_id  = (string) $transfer_id;
		$package_path = (string) $package_path;

		if ( empty( $transfer_id ) || ! wp_is_uuid( $transfer_id ) ) {
			return;
		}

		if ( empty( $package_path ) ) {
			return;
		}

		$transfer = new ASENHA_Site_Backup_Transfer();
		$session  = $transfer->get_receive_session( $transfer_id );
		if ( false === $session || ! is_array( $session ) ) {
			return;
		}

		// Mark transfer session as completed (best-effort).
		$transfer->update_receive_session( $transfer_id, array(
			'status'       => 'completed',
			'current_step' => 'cleanup',
			'progress'     => 100,
		) );

		// Delete the downloaded package file on the target (best-effort).
		if ( file_exists( $package_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			wp_delete_file( $package_path );
		}

		// Notify origin site to clean up its transfer package (best-effort).
		if ( empty( $session['source_url'] ) || empty( $session['package_id'] ) || empty( $session['token'] ) || empty( $session['signature'] ) ) {
			return;
		}

		$complete_url = trailingslashit( (string) $session['source_url'] ) . 'wp-json/asenha/v1/transfer/complete';
		$response     = wp_remote_post( $complete_url, array(
			'timeout'   => 20,
			'sslverify' => ! $this->helper->is_localhost(),
			'body'      => array(
				'package_id' => (string) $session['package_id'],
				'token'      => (string) $session['token'],
				'signature'  => (string) $session['signature'],
				'target_url' => get_site_url(),
			),
		) );

		if ( is_wp_error( $response ) ) {
			// Do not surface secrets; log a generic warning for diagnostics.
			$this->logger->log(
				'transfer',
				'warning',
				__( 'Transfer finalization: failed to notify source site of completion.', 'admin-site-enhancements' ),
				array(
					'transfer_id' => $transfer_id,
				)
			);
		}
	}

	/**
	 * Acquire a non-blocking lock for a migration worker.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id Migration ID.
	 * @return bool True if lock acquired, false if another worker holds it.
	 */
	private function acquire_migration_lock( $migration_id ) {
		if ( empty( $this->backup_dir ) ) {
			return false;
		}

		$lock_file = $this->backup_dir . '/migration_lock_' . sanitize_file_name( $migration_id ) . '.lock';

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

		$this->migration_lock_handle = $handle;
		return true;
	}

	/**
	 * Release the migration worker lock if held.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function release_migration_lock() {
		if ( null === $this->migration_lock_handle ) {
			return;
		}

		flock( $this->migration_lock_handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $this->migration_lock_handle );
		$this->migration_lock_handle = null;
	}

	/**
	 * Filename for the migration worker mu-plugin.
	 *
	 * @since 8.7.0
	 * @var string
	 */
	const MIGRATION_WORKER_MU_PLUGIN_FILENAME = '000-asenha-migration-worker.php';

	/**
	 * Filename for the migration plugin-quarantine mu-plugin.
	 *
	 * @since 8.9.1
	 * @var string
	 */
	const MIGRATION_QUARANTINE_MU_PLUGIN_FILENAME = '000-asenha-migration-quarantine.php';

	/**
	 * Theme directory slug forced while migration quarantine is active.
	 *
	 * @since 9.1.3
	 *
	 * @param array $state Migration state.
	 * @return string Slug, or empty when quarantine is not forcing a theme.
	 */
	private function get_migration_quarantine_theme_slug( $state ) {
		if ( ! is_array( $state ) || empty( $state['theme_quarantine_slug'] ) ) {
			return '';
		}

		$slug = sanitize_key( (string) $state['theme_quarantine_slug'] );
		if ( '' === $slug || ! preg_match( '/^[a-z0-9_-]+$/', $slug ) ) {
			return '';
		}

		return $slug;
	}

	/**
	 * Keep the migration safe theme out of file queues.
	 *
	 * Extract skips this prefix so the destination copy can boot each worker.
	 * The fallback restore queue and the sync-delete queue must skip it too,
	 * or the live files are overwritten or deleted before the package copy is installed.
	 *
	 * @since 9.1.3
	 *
	 * @param array $state Migration state.
	 * @return void
	 */
	private function exclude_migration_quarantine_theme_paths( $state ) {
		$slug = $this->get_migration_quarantine_theme_slug( $state );
		if ( '' === $slug ) {
			return;
		}

		$this->file_handler->add_excluded_wp_content_paths( array( 'themes/' . $slug . '/' ) );
	}

	/**
	 * Finish sync-delete, then install the package copy of the safe theme.
	 *
	 * @since 9.1.3
	 *
	 * @param string $restored_map_path Serialized restored-files map path.
	 * @param array  $state             Migration state.
	 * @param string $package_path      Migration package ZIP.
	 * @param string $passphrase        Archive passphrase, or empty.
	 * @return true|WP_Error
	 */
	private function finish_migration_files_sync( $restored_map_path, $state, $package_path, $passphrase ) {
		$file_state = $this->helper->get_restore_state_file( $this->migration_id, $this->backup_dir );
		if ( false === $file_state ) {
			$file_state = $this->helper->find_restore_state_file( $this->migration_id );
		}
		if ( is_array( $file_state ) ) {
			$state = $file_state;
		}

		$sweep_result = $this->sweep_absent_plugin_and_theme_directories( $restored_map_path, $state );
		if ( is_wp_error( $sweep_result ) ) {
			return $sweep_result;
		}

		if ( empty( $state['theme_quarantine_restored'] ) ) {
			$theme_result = $this->restore_quarantined_theme_from_package( $package_path, $passphrase, $state );
			if ( is_wp_error( $theme_result ) ) {
				return $theme_result;
			}
			$this->update_state( array(
				'theme_quarantine_restored' => true,
			) );
		}

		$this->update_state( array(
			'files_sync_done' => true,
		) );

		return true;
	}

	/**
	 * Install the package copy of the migration safe theme.
	 *
	 * The destination copy stays in place through sync-delete. When the package
	 * contains that theme, it replaces the live directory in one swap. When the
	 * package does not contain it, the destination copy is left as-is.
	 *
	 * @since 9.1.3
	 *
	 * @param string $package_path Migration package ZIP.
	 * @param string $passphrase   Archive passphrase, or empty.
	 * @param array  $state        Migration state.
	 * @return true|WP_Error
	 */
	private function restore_quarantined_theme_from_package( $package_path, $passphrase, $state ) {
		$slug = $this->get_migration_quarantine_theme_slug( $state );
		if ( '' === $slug ) {
			return true;
		}

		$staging_root = $this->archive->get_incoming_extract_directory( $this->backup_dir );
		if ( '' === $staging_root ) {
			return new WP_Error(
				'theme_staging_commit_failed',
				__( 'Could not prepare a staging directory for the migration safe theme.', 'admin-site-enhancements' )
			);
		}

		$staged_dir = $staging_root . '/wp-content/themes/' . $slug;
		if ( is_dir( $staged_dir ) ) {
			$this->file_handler->delete_directory( $staged_dir );
		}

		$staged = $this->archive->stage_wp_content_prefix(
			$package_path,
			$staging_root,
			'themes/' . $slug . '/',
			$passphrase
		);
		if ( is_wp_error( $staged ) ) {
			return $staged;
		}

		if ( empty( $staged['found'] ) ) {
			error_log( 'ASE Migration Theme Quarantine: package has no themes/' . $slug . '/ files; destination copy kept for migration_id=' . $this->migration_id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return true;
		}

		$commit = $this->file_handler->commit_staged_theme_directory(
			$staged_dir,
			trailingslashit( WP_CONTENT_DIR ) . 'themes',
			$slug
		);
		if ( is_wp_error( $commit ) ) {
			return $commit;
		}

		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache();
		}

		error_log( 'ASE Migration Theme Quarantine: restored theme_slug=' . $slug . ' from package for migration_id=' . $this->migration_id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		return true;
	}

	/**
	 * Remove plugin and theme directories that are not in the restored backup.
	 *
	 * Runs after the file delete queue. The queue skips hidden files, which leaves
	 * destination-only plugin folders behind. The migration safe theme is preserved
	 * because it is excluded from extraction and from sync-delete, and is still
	 * active until the database import finishes. Its package copy is installed
	 * immediately after this sweep when the archive contains that theme.
	 *
	 * @since 9.1.3
	 *
	 * @param string $restored_map_path Serialized restored-files map path.
	 * @param array  $state             Migration state.
	 * @return true|WP_Error
	 */
	private function sweep_absent_plugin_and_theme_directories( $restored_map_path, $state ) {
		$themes     = array();
		$theme_slug = isset( $state['theme_quarantine_slug'] ) ? (string) $state['theme_quarantine_slug'] : '';
		if ( '' !== $theme_slug ) {
			$themes[] = $theme_slug;
		}

		return $this->file_handler->delete_absent_plugin_and_theme_directories(
			WP_CONTENT_DIR,
			$restored_map_path,
			array(
				'themes' => $themes,
			)
		);
	}

	/**
	 * Install a self-contained must-use plugin that can re-kick the migration worker.
	 *
	 * During file extraction, source-site plugin files overwrite destination plugins.
	 * If any of them cause a fatal error during the next WordPress bootstrap,
	 * admin-ajax.php returns 0/400 because ASE's hooks are never registered.
	 * This mu-plugin loads before regular plugins and provides a handler for
	 * `asenha_kick_migration_worker_noauth` that reads state from the file system
	 * and directly invokes process_migration() for one bounded chunk.
	 *
	 * The mu-plugin self-deletes when the migration reaches a final state.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id Migration ID (UUID).
	 * @return void
	 */
	private function install_migration_worker_mu_plugin( $migration_id ) {
		$mu_plugins_dir = rtrim( WP_CONTENT_DIR, '/\\' ) . DIRECTORY_SEPARATOR . 'mu-plugins';

		if ( ! is_dir( $mu_plugins_dir ) ) {
			@mkdir( $mu_plugins_dir, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! is_dir( $mu_plugins_dir ) || ! is_writable( $mu_plugins_dir ) ) {
			return; // Best-effort; if mu-plugins dir can't be created, fall back to existing mechanisms.
		}

		$mu_file = $mu_plugins_dir . DIRECTORY_SEPARATOR . self::MIGRATION_WORKER_MU_PLUGIN_FILENAME;

		// Embed the ASE plugin path so the mu-plugin can require_once the migration classes.
		$ase_plugin_path = rtrim( ASENHA_PATH, '/\\' );

		// Build the mu-plugin content.
		// The mu-plugin:
		// 1. Hooks into wp_ajax_[nopriv_]asenha_kick_migration_worker_noauth at priority 1
		// 2. Reads state from the file system (no WordPress options needed)
		// 3. Directly invokes process_migration() for one bounded chunk
		// 4. Self-deletes when migration is in a final state
		$loaded = ASENHA_Site_Backup_Helper::load_script_generator();
		if ( is_wp_error( $loaded ) ) {
			return;
		}
		$mu_script = ASENHA_Site_Backup_Script_Generator::generate_mu_plugin_script( 'migration-worker-mu-plugin.body.txt' );
		if ( is_wp_error( $mu_script ) ) {
			return;
		}

		// Replace the placeholder with the actual ASE plugin path.
		$mu_script = str_replace( '%%ASE_PLUGIN_PATH%%', $ase_plugin_path, $mu_script );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $mu_file, $mu_script ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Remove the migration worker mu-plugin.
	 *
	 * Called during cleanup (Phase 5) and on error/exception to ensure the
	 * mu-plugin does not persist beyond the migration's lifetime.
	 *
	 * @since 8.7.0
	 *
	 * @return void
	 */
	private function remove_migration_worker_mu_plugin() {
		$mu_file = rtrim( WP_CONTENT_DIR, '/\\' ) . DIRECTORY_SEPARATOR . 'mu-plugins'
			. DIRECTORY_SEPARATOR . self::MIGRATION_WORKER_MU_PLUGIN_FILENAME;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( file_exists( $mu_file ) ) {
			@unlink( $mu_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Resolve the currently executing ASE plugin basename for quarantine.
	 *
	 * @since 8.9.1
	 *
	 * @return string Plugin basename (e.g. admin-site-enhancements-pro/admin-site-enhancements.php).
	 */
	private function get_migration_quarantine_ase_basename() {
		if ( defined( 'ASENHA_PATH' ) && '' !== ASENHA_PATH ) {
			$basename = plugin_basename( trailingslashit( ASENHA_PATH ) . 'admin-site-enhancements.php' );
			if ( is_string( $basename ) && '' !== $basename ) {
				return $basename;
			}
		}

		return 'admin-site-enhancements-pro/admin-site-enhancements.php';
	}

	/**
	 * Install a state-file-backed ASE-only plugin quarantine MU-plugin.
	 *
	 * Unlike sync quarantine (option-backed), this guard reads restore_state_*.json
	 * so it remains authoritative through database import when options/cache change.
	 * Optionally forces a safe core theme while quarantine is active.
	 *
	 * @since 8.9.1
	 *
	 * @param string $migration_id Migration ID (UUID).
	 * @param string $theme_slug   Optional core theme slug to force while quarantine is active.
	 * @return void
	 */
	private function install_migration_quarantine_mu_plugin( $migration_id, $theme_slug = '' ) {
		$migration_id = sanitize_text_field( (string) $migration_id );
		if ( '' === $migration_id || ! function_exists( 'wp_is_uuid' ) || ! wp_is_uuid( $migration_id ) ) {
			return;
		}

		$theme_slug = sanitize_key( (string) $theme_slug );

		$mu_plugins_dir = rtrim( WP_CONTENT_DIR, '/\\' ) . DIRECTORY_SEPARATOR . 'mu-plugins';

		if ( ! is_dir( $mu_plugins_dir ) ) {
			@mkdir( $mu_plugins_dir, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! is_dir( $mu_plugins_dir ) || ! is_writable( $mu_plugins_dir ) ) {
			error_log( 'ASE Migration Quarantine: install skipped (mu-plugins not writable) for migration_id=' . $migration_id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return;
		}

		$ase_basename = $this->get_migration_quarantine_ase_basename();
		$mu_file      = $mu_plugins_dir . DIRECTORY_SEPARATOR . self::MIGRATION_QUARANTINE_MU_PLUGIN_FILENAME;

		$loaded = ASENHA_Site_Backup_Helper::load_script_generator();
		if ( is_wp_error( $loaded ) ) {
			return;
		}
		$mu_script = ASENHA_Site_Backup_Script_Generator::generate_mu_plugin_script( 'migration-quarantine-mu-plugin.body.txt' );
		if ( is_wp_error( $mu_script ) ) {
			return;
		}

		$mu_script = str_replace(
			array( '%%MIGRATION_ID%%', '%%ASE_PLUGIN_BASENAME%%', '%%THEME_QUARANTINE_SLUG%%' ),
			array( $migration_id, $ase_basename, $theme_slug ),
			$mu_script
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = @file_put_contents( $mu_file, $mu_script ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $written ) {
			error_log( 'ASE Migration Quarantine: failed to write MU guard for migration_id=' . $migration_id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return;
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $mu_file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Persist quarantine flags before any file mutation so subsequent requests enforce ASE-only.
		$state_update = array(
			'plugin_quarantine_active'        => true,
			'plugin_quarantine_files_touched' => true,
			'plugin_quarantine_ase_basename'  => $ase_basename,
		);
		if ( '' !== $theme_slug ) {
			$state_update['theme_quarantine_slug'] = $theme_slug;
		}
		$this->update_state( $state_update );

		error_log( 'ASE Migration Quarantine: installed for migration_id=' . $migration_id . ', ase_basename=' . $ase_basename . ', theme_slug=' . $theme_slug ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * Remove the migration quarantine MU-plugin and clear related state flags.
	 *
	 * @since 8.9.1
	 *
	 * @param string $migration_id   Migration ID.
	 * @param bool   $clear_state    Whether to clear quarantine flags in restore state.
	 * @return void
	 */
	private function remove_migration_quarantine_mu_plugin( $migration_id = '', $clear_state = false ) {
		$mu_file = rtrim( WP_CONTENT_DIR, '/\\' ) . DIRECTORY_SEPARATOR . 'mu-plugins'
			. DIRECTORY_SEPARATOR . self::MIGRATION_QUARANTINE_MU_PLUGIN_FILENAME;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( file_exists( $mu_file ) ) {
			@unlink( $mu_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $mu_file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}

		if ( $clear_state && '' !== (string) $migration_id ) {
			$this->update_state( array(
				'plugin_quarantine_active'             => false,
				'plugin_quarantine_kept_after_failure' => false,
			) );
		}

		error_log( 'ASE Migration Quarantine: removed for migration_id=' . sanitize_text_field( (string) $migration_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * Resolve a core default theme slug that exists on the destination.
	 *
	 * Prefers newer Twenty* themes. Returns empty string when none exist so
	 * migration can continue without forcing a theme.
	 *
	 * @since 8.9.1
	 *
	 * @return string Theme slug or empty string.
	 */
	private function resolve_migration_safe_theme_slug() {
		$candidates = array(
			'twentytwentyfive',
			'twentytwentyfour',
			'twentytwentythree',
			'twentytwentytwo',
		);

		$themes_root = trailingslashit( WP_CONTENT_DIR ) . 'themes';
		foreach ( $candidates as $slug ) {
			$theme_dir = trailingslashit( $themes_root ) . $slug;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			if ( is_dir( $theme_dir ) ) {
				return $slug;
			}
		}

		return '';
	}

	/**
	 * Neutralize live destination drop-ins and non-ASE MU plugins for migration.
	 *
	 * Renames aside via WP_Filesystem; keeps neutralized through finalize.
	 * Idempotent across chunk retries.
	 *
	 * @since 8.9.1
	 *
	 * @param string $migration_id Migration ID (UUID).
	 * @return void
	 */
	private function maybe_neutralize_destination_bootstrap_files( $migration_id ) {
		$migration_id = sanitize_text_field( (string) $migration_id );
		if ( '' === $migration_id ) {
			return;
		}

		$preserve_dropins = array();
		$preserve_mu      = array();
		if ( isset( $this->helper ) && method_exists( $this->helper, 'is_mysql_database' ) && ! $this->helper->is_mysql_database() ) {
			// WordPress Studio / Playground: db.php is the SQLite driver. Renaming it
			// makes the next worker request fail with a MySQL connection error.
			$preserve_dropins[] = 'db.php';
			$preserve_mu[]      = 'sqlite';
		}

		$dropins_result    = $this->file_handler->neutralize_destination_bootstrap_dropins( $preserve_dropins );
		$mu_plugins_result = $this->file_handler->neutralize_destination_mu_plugins( $preserve_mu );

		$dropins_renamed = ( isset( $dropins_result['renamed'] ) && is_array( $dropins_result['renamed'] ) )
			? array_values( array_map( 'sanitize_file_name', $dropins_result['renamed'] ) )
			: array();
		$mu_renamed = ( isset( $mu_plugins_result['renamed'] ) && is_array( $mu_plugins_result['renamed'] ) )
			? array_values( array_map( 'sanitize_file_name', $mu_plugins_result['renamed'] ) )
			: array();

		$state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
		if ( false === $state ) {
			$state = $this->helper->find_restore_state_file( $migration_id );
		}
		if ( ! is_array( $state ) ) {
			$state = array();
		}

		$existing_dropins = ( isset( $state['dropins_neutralized'] ) && is_array( $state['dropins_neutralized'] ) )
			? $state['dropins_neutralized']
			: array();
		$existing_mu = ( isset( $state['mu_plugins_neutralized'] ) && is_array( $state['mu_plugins_neutralized'] ) )
			? $state['mu_plugins_neutralized']
			: array();

		$merged_dropins = array_values( array_unique( array_merge( $existing_dropins, $dropins_renamed ) ) );
		$merged_mu      = array_values( array_unique( array_merge( $existing_mu, $mu_renamed ) ) );

		$this->update_state(
			array(
				'dropins_neutralized'    => $merged_dropins,
				'mu_plugins_neutralized' => $merged_mu,
			)
		);

		if ( ! empty( $dropins_renamed ) || ! empty( $mu_renamed ) ) {
			$this->logger->log(
				'migration',
				'warning',
				__( 'Destination bootstrap drop-ins and/or non-ASE MU plugins were renamed aside for migration safety. They will not be restored automatically.', 'admin-site-enhancements' ),
				array(
					'dropins_neutralized'    => $dropins_renamed,
					'mu_plugins_neutralized' => $mu_renamed,
				)
			);
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				'ASE Migration: neutralized destination bootstrap files for migration_id=' . $migration_id
				. ', dropins=' . wp_json_encode( $dropins_renamed )
				. ', mu_plugins=' . wp_json_encode( $mu_renamed )
			);
		}
	}

	/**
	 * Read manifest from extracted package
	 *
	 * @param string $temp_dir Temp directory path.
	 * @return array|WP_Error Manifest array or WP_Error.
	 */
	private function read_manifest( $temp_dir ) {
		$manifest_file = $temp_dir . '/manifest.json';

		if ( ! file_exists( $manifest_file ) ) {
			return new WP_Error( 'no_manifest', __( 'Invalid package: manifest not found.', 'admin-site-enhancements' ) );
		}

		$content = file_get_contents( $manifest_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return new WP_Error( 'manifest_read_failed', __( 'Failed to read package manifest.', 'admin-site-enhancements' ) );
		}

		$manifest = json_decode( $content, true );
		if ( null === $manifest ) {
			return new WP_Error( 'manifest_parse_failed', __( 'Failed to parse package manifest.', 'admin-site-enhancements' ) );
		}

		return $manifest;
	}

	/**
	 * Verify migration package archive integrity once before file extraction.
	 *
	 * @since 8.8.2
	 *
	 * @param string $package_path Absolute path to the migration package ZIP.
	 * @param array  $state        Current migration state.
	 * @return void
	 * @throws Exception When verification fails.
	 */
	private function ensure_migration_archive_preflight_verified( $package_path, $state ) {
		if ( is_array( $state ) && ! empty( $state['archive_preflight_verified'] ) ) {
			return;
		}

		$package_path = (string) $package_path;
		if ( '' === $package_path || ! file_exists( $package_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			throw new Exception( __( 'Migration package not found.', 'admin-site-enhancements' ) );
		}

		if ( '.zip' !== strtolower( substr( $package_path, -4 ) ) ) {
			return;
		}

		$verify_result = $this->archive->verify_archive( $package_path );
		if ( is_wp_error( $verify_result ) ) {
			throw new Exception(
				sprintf(
					/* translators: %s: verification failure message */
					__( 'Uploaded archive failed integrity verification: %s', 'admin-site-enhancements' ),
					$verify_result->get_error_message()
				)
			);
		}

		$this->update_state(
			array(
				'archive_preflight_verified' => true,
			)
		);
	}

	/**
	 * Validate migration package
	 *
	 * @param array $manifest Package manifest.
	 * @return bool|WP_Error True if valid, WP_Error otherwise.
	 */
	private function validate_package( $manifest ) {
		// Check required fields
		$required_fields = array( 'version', 'created_at', 'type' );

		foreach ( $required_fields as $field ) {
			if ( ! isset( $manifest[ $field ] ) ) {
				return new WP_Error(
					'invalid_manifest',
					sprintf(
						/* translators: %s: field name */
						__( 'Invalid package: missing %s field.', 'admin-site-enhancements' ),
						$field
					)
				);
			}
		}

		// Check WordPress version compatibility (warn only)
		if ( isset( $manifest['wp_version'] ) ) {
			$current_version = get_bloginfo( 'version' );
			$package_version = $manifest['wp_version'];

			// Extract major version
			$current_major = (int) explode( '.', $current_version )[0];
			$package_major = (int) explode( '.', $package_version )[0];

			if ( $package_major > $current_major ) {
				// Package is from a newer major version - just a warning
				// We don't fail, but log it
				error_log( 'ASE Migration: Package created with WordPress ' . $package_version . ', current is ' . $current_version ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		if ( isset( $manifest['migration_source_options_sidecar'] ) ) {
			return new WP_Error(
				'legacy_migration_settings_payload_not_supported',
				__( 'This archive uses an obsolete migration settings payload format and cannot be imported. Please create a new full backup and try again.', 'admin-site-enhancements' )
			);
		}

		$missing_core_tables = $this->helper->get_missing_wordpress_core_tables_from_manifest( $manifest );
		if ( ! empty( $missing_core_tables ) ) {
			return new WP_Error(
				'invalid_manifest_missing_core_tables',
				sprintf(
					/* translators: %s: comma-separated list of missing WordPress core table keys. */
					__( 'Migration requires a database export that includes all required WordPress core tables. Missing tables: %s.', 'admin-site-enhancements' ),
					implode( ', ', $missing_core_tables )
				)
			);
		}

		return true;
	}

	/**
	 * Detect URL changes between source and destination
	 *
	 * @param string $package_path Path to migration package.
	 * @return array|WP_Error URL detection result or WP_Error.
	 */
	public function detect_url_changes( $package_path ) {
		$this->backup_dir = $this->helper->get_backup_directory();

		// Extract manifest only (not full package)
		$temp_dir = $this->backup_dir . '/detect_' . wp_generate_uuid4();
		wp_mkdir_p( $temp_dir );

		try {
			// Extract just the manifest
			$zip = new ZipArchive();
			if ( true !== $zip->open( $package_path ) ) {
				throw new Exception( __( 'Failed to open package.', 'admin-site-enhancements' ) );
			}

			// Extract only manifest.json
			$manifest_content = $zip->getFromName( 'manifest.json' );
			$zip->close();

			if ( false === $manifest_content ) {
				throw new Exception( __( 'Package does not contain manifest.', 'admin-site-enhancements' ) );
			}

			$manifest = json_decode( $manifest_content, true );
			if ( null === $manifest ) {
				throw new Exception( __( 'Failed to parse manifest.', 'admin-site-enhancements' ) );
			}

			$result = array(
				'url_change_detected'  => false,
				'path_change_detected' => false,
				'source_url'           => isset( $manifest['site_url'] ) ? $manifest['site_url'] : '',
				'destination_url'      => get_site_url(),
				'source_path'          => isset( $manifest['abspath'] ) ? $manifest['abspath'] : '',
				'destination_path'     => ABSPATH,
				'source_home_url'      => isset( $manifest['home_url'] ) ? $manifest['home_url'] : '',
				'destination_home_url' => get_home_url(),
				'source_wp_version'    => isset( $manifest['wp_version'] ) ? $manifest['wp_version'] : '',
				'source_db_prefix'     => isset( $manifest['db_prefix'] ) ? $manifest['db_prefix'] : '',
				'package_type'         => isset( $manifest['type'] ) ? $this->helper->get_backup_type_label( $manifest['type'] ) : __( 'Unknown', 'admin-site-enhancements' ),
				'created_at'           => isset( $manifest['created_at'] ) ? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), strtotime( $manifest['created_at'] ) ) : '',
			);

			// Check if URL is different
			if ( ! empty( $result['source_url'] ) && $result['source_url'] !== $result['destination_url'] ) {
				$result['url_change_detected'] = true;
			}

			// Check if path is different
			if ( ! empty( $result['source_path'] ) && $result['source_path'] !== $result['destination_path'] ) {
				$result['path_change_detected'] = true;
			}

			// Cleanup
			$this->file_handler->delete_directory( $temp_dir );

			return $result;

		} catch ( Exception $e ) {
			// Cleanup
			if ( is_dir( $temp_dir ) ) {
				$this->file_handler->delete_directory( $temp_dir );
			}

			return new WP_Error( 'detection_failed', $e->getMessage() );
		}
	}

	/**
	 * Import files from package
	 *
	 * @param string $files_dir  Source files directory.
	 * @param array  $components Components to import.
	 * @param array  $manifest   Package manifest.
	 * @return array|WP_Error Array with 'success' and 'total_files' on success, WP_Error on failure.
	 */
	private function import_files( $files_dir, $components, $manifest ) {
		$import_all     = in_array( 'all', $components, true );
		$import_themes  = $import_all || in_array( 'themes', $components, true );
		$import_plugins = $import_all || in_array( 'plugins', $components, true );
		$import_uploads = $import_all || in_array( 'uploads', $components, true );

		$errors           = array();
		$total_files      = 0;
		$files_copied     = 0;
		$current_offset   = 0;

		// Count total files to import for progress tracking
		if ( $import_themes && is_dir( $files_dir . '/themes' ) ) {
			$total_files += $this->file_handler->count_files_in_directory( $files_dir . '/themes' );
		}
		if ( $import_plugins && is_dir( $files_dir . '/plugins' ) ) {
			$total_files += $this->file_handler->count_files_in_directory( $files_dir . '/plugins' );
		}
		if ( $import_uploads && is_dir( $files_dir . '/uploads' ) ) {
			$total_files += $this->file_handler->count_files_in_directory( $files_dir . '/uploads' );
		}

		// Update state with total file count
		$this->update_state( array(
			'sub_progress' => array(
				'label'   => 'importing',
				'current' => 0,
				'total'   => $total_files,
			),
		) );

		// Create progress callback using the public method
		$progress_callback = array( $this, 'file_import_progress_callback' );

		// Import themes
		if ( $import_themes ) {
			$themes_source = $files_dir . '/themes';
			$themes_dest   = WP_CONTENT_DIR . '/themes';

			if ( is_dir( $themes_source ) ) {
				$result = $this->file_handler->copy_directory( $themes_source, $themes_dest, $progress_callback, $current_offset, $total_files );
				if ( is_wp_error( $result ) ) {
					$errors[] = 'themes: ' . $result->get_error_message();
				} elseif ( is_array( $result ) && isset( $result['files_copied'] ) ) {
					$files_copied += $result['files_copied'];
					$current_offset += $result['files_copied'];
				}
			}
		}

		// Import plugins
		if ( $import_plugins ) {
			$plugins_source = $files_dir . '/plugins';
			$plugins_dest   = WP_CONTENT_DIR . '/plugins';

			if ( is_dir( $plugins_source ) ) {
				$result = $this->file_handler->copy_directory( $plugins_source, $plugins_dest, $progress_callback, $current_offset, $total_files );
				if ( is_wp_error( $result ) ) {
					$errors[] = 'plugins: ' . $result->get_error_message();
				} elseif ( is_array( $result ) && isset( $result['files_copied'] ) ) {
					$files_copied += $result['files_copied'];
					$current_offset += $result['files_copied'];
				}
			}
		}

		// Import uploads
		if ( $import_uploads ) {
			$uploads_source = $files_dir . '/uploads';
			$uploads_dir    = wp_upload_dir();
			$uploads_dest   = $uploads_dir['basedir'];

			if ( is_dir( $uploads_source ) ) {
				$result = $this->file_handler->copy_directory( $uploads_source, $uploads_dest, $progress_callback, $current_offset, $total_files );
				if ( is_wp_error( $result ) ) {
					$errors[] = 'uploads: ' . $result->get_error_message();
				} elseif ( is_array( $result ) && isset( $result['files_copied'] ) ) {
					$files_copied += $result['files_copied'];
				}
			}
		}

		if ( ! empty( $errors ) ) {
			return new WP_Error( 'file_import_errors', implode( '; ', $errors ) );
		}

		return array(
			'success'     => true,
			'total_files' => $files_copied,
		);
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
		// Store total size for completion summary
		$this->extraction_total_size = $total_size;

		// Calculate progress within the extracting step (5-15%)
		$step_progress = 5 + ( ( $extracted_size / max( $total_size, 1 ) ) * 10 );

		$this->update_state( array(
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'          => 'extracting',
				'extracted_size' => $extracted_size,
				'total_size'     => $total_size,
			),
		) );
	}

	/**
	 * File import progress callback
	 *
	 * @param int $current Current file number.
	 * @param int $total   Total files.
	 */
	public function file_import_progress_callback( $current, $total ) {
		// Calculate progress within the files step (20-45%)
		$step_progress = 20 + ( ( $current / max( $total, 1 ) ) * 25 );

		$this->update_state( array(
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'   => 'importing',
				'current' => $current,
				'total'   => $total,
			),
		) );
	}

	/**
	 * Search/replace progress callback
	 *
	 * Called by search_replace->replace_in_sql_file_streaming() to update progress
	 * during search/replace operations on SQL files.
	 *
	 * @since 8.7.0
	 *
	 * @param int $bytes_processed Bytes processed so far.
	 * @param int $total_bytes     Total bytes in the file.
	 */
	public function search_replace_progress_callback( $bytes_processed, $total_bytes ) {
		// Calculate progress within the search/replace step (50-60%)
		$step_progress = 50 + ( ( $bytes_processed / max( $total_bytes, 1 ) ) * 10 );

		$this->update_state( array(
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'           => 'processing',
				'bytes_processed' => $bytes_processed,
				'total_bytes'     => $total_bytes,
			),
		) );
	}

	/**
	 * Database progress callback (legacy, for search/replace operations)
	 *
	 * @param int    $current Current table number.
	 * @param int    $total   Total tables.
	 * @param string $table   Current table name.
	 */
	public function database_progress_callback( $current, $total, $table ) {
		// Calculate progress within the database step (65-90%)
		$step_progress = 65 + ( ( $current / max( $total, 1 ) ) * 25 );

		$this->update_state( array(
			'progress'     => (int) $step_progress,
			'sub_progress' => array(
				'label'   => $table,
				'current' => $current,
				'total'   => $total,
			),
		) );
	}

	/**
	 * Database import progress callback
	 *
	 * @param int $current_table Current table number being imported.
	 * @param int $total_tables  Total tables to import.
	 * @param int $rows_imported Total rows imported so far.
	 * @param string $phase         Optional. Phase: importing|done|verifying.
	 * @param string $table_name    Optional. Current table name for progress display.
	 * @param int    $table_rows    Optional. Rows imported for current table (unused).
	 * @param int    $expected_rows Optional. Expected rows for current table for progress display.
	 */
	public function database_import_progress_callback( $current_table, $total_tables, $rows_imported, $phase = 'importing', $table_name = '', $table_rows = 0, $expected_rows = 0 ) {
		// Normalize phase.
		$phase = is_string( $phase ) ? $phase : 'importing';
		if ( ! in_array( $phase, array( 'importing', 'done', 'verifying' ), true ) ) {
			$phase = 'importing';
		}

		// Phase-aware progress within the database step (65-90% overall for migration).
		// - importing: 65 -> 87
		// - done:      87
		// - verifying: 87 -> 89 (current_table is "verified_count" in this phase)
		if ( 'verifying' === $phase ) {
			$step_progress = 87 + ( ( $current_table / max( $total_tables, 1 ) ) * 2 );
		} elseif ( 'done' === $phase ) {
			$step_progress = 87;
		} else {
			$step_progress = 65 + ( ( $current_table / max( $total_tables, 1 ) ) * 22 );
		}

		$sub_progress = array(
			'label'   => $phase,
			'current' => (int) $current_table,
			'total'   => (int) $total_tables,
		);

		// Include current table name and expected rows for progress display during importing phase.
		if ( 'importing' === $phase && ! empty( $table_name ) ) {
			$sub_progress['current_table_name']        = $table_name;
			$sub_progress['current_table_rows_expected'] = (int) $expected_rows;
		}

		// rows_imported is safe for the private state file (used for completion summary),
		// but will not be mirrored into the public/static JSON file (tables-only).
		$sub_progress['rows_imported'] = (int) $rows_imported;

		// Emit a stable completion summary for the DB step.
		if ( 'done' === $phase ) {
			$sub_progress['tables_imported'] = (int) $total_tables;
			$sub_progress['rows_imported']   = (int) $rows_imported;
		}

		$state_update = array(
			'current_step' => 'database',
			'progress'     => (int) $step_progress,
			'sub_progress' => $sub_progress,
		);

		// Set a visible verification message and record the start time (once).
		if ( 'verifying' === $phase ) {
			$state_update['message'] = __( 'Verifying database integrity', 'admin-site-enhancements' );
			if ( 0.0 === $this->db_verifying_started_at ) {
				$this->db_verifying_started_at        = microtime( true );
				$state_update['db_verifying_started_at'] = time();
			}
		}

		$this->update_state( $state_update );
	}

	/**
	 * Public wrapper around update_state() for use in progress callbacks.
	 *
	 * Internal callers should continue to use the private update_state() directly.
	 * This method exists solely so that closures (e.g., the progress callback
	 * passed to extract_wp_content_chunked) can persist intermediate progress
	 * without requiring the private method to be exposed fully.
	 *
	 * @since 8.7.0
	 *
	 * @param array $data State data to merge.
	 * @return void
	 */
	public function update_state_public( $data ) {
		$this->update_state( $data );
	}

	/**
	 * Update migration state
	 *
	 * Saves state to transient, file, and public JSON for static polling.
	 * The public JSON allows the browser to continue polling progress even when
	 * admin-ajax.php is temporarily unavailable during database import.
	 *
	 * @since 8.7.0
	 * Added public progress JSON support for static polling fallback.
	 *
	 * @param array $data State data to merge.
	 */
	private function update_state( $data ) {
		if ( empty( $this->migration_id ) ) {
			return;
		}

		// During migration, extracted source-site plugins can break the DB
		// connection, causing get_transient/set_transient to trigger PHP
		// fatal errors that even @ suppression cannot prevent ($wpdb may
		// call wp_die() internally). Test reachability before touching the DB.
		$db_available = (
			isset( $GLOBALS['wpdb'] )
			&& $GLOBALS['wpdb'] instanceof wpdb
			&& method_exists( $GLOBALS['wpdb'], 'check_connection' )
			&& $GLOBALS['wpdb']->check_connection( false )
		);

		$transient_state = false;
		if ( $db_available ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$transient_state = @get_transient( 'asenha_migration_state_' . $this->migration_id );
		}

		// Always read the file state as well, because the DB transient might be stale
		// if a previous worker died while writing to the DB but succeeded writing to the file.
		$file_state = $this->helper->get_restore_state_file( $this->migration_id, $this->backup_dir );
		
		// Also try finding state file if backup_dir lookup fails
		if ( false === $file_state ) {
			$file_state = $this->helper->find_restore_state_file( $this->migration_id );
		}

		// Compare transient and file states, pick the one with the highest last_update
		$state = false;
		if ( is_array( $transient_state ) && is_array( $file_state ) ) {
			$transient_last_update = isset( $transient_state['last_update'] ) ? (int) $transient_state['last_update'] : 0;
			$file_last_update      = isset( $file_state['last_update'] ) ? (int) $file_state['last_update'] : 0;
			$state                 = ( $file_last_update >= $transient_last_update ) ? $file_state : $transient_state;
		} elseif ( is_array( $file_state ) ) {
			$state = $file_state;
		} elseif ( is_array( $transient_state ) ) {
			$state = $transient_state;
		}

		// Monotonic flag: files_extract_done can only transition false -> true, never back.
		// This prevents concurrent state writers (mu-plugin kick, AJAX kick, poll tick)
		// from reverting a completed extraction via a stale read-modify-write cycle.
		$monotonic_extract_done = (
			( is_array( $transient_state ) && ! empty( $transient_state['files_extract_done'] ) )
			|| ( is_array( $file_state ) && ! empty( $file_state['files_extract_done'] ) )
		);

		if ( false === $state || ! is_array( $state ) ) {
			$state = array(
				'id'           => $this->migration_id,
				'status'       => 'starting',
				'progress'     => 0,
				'current_step' => 'initializing',
				'started_at'   => time(),
			);
		}

		if ( $monotonic_extract_done ) {
			$state['files_extract_done'] = true;
		}

		// Add last_update timestamp to every state update
		// This allows frontend to detect stale/stuck states
		$data['last_update'] = time();

		// Prevent progress regression (helps keep UI smooth when chunked/async phases overlap).
		if ( isset( $data['progress'], $state['progress'] ) && is_numeric( $data['progress'] ) && is_numeric( $state['progress'] ) ) {
			$data['progress'] = max( (int) $data['progress'], (int) $state['progress'] );
		}

		$state = array_merge( $state, $data );

		// Re-enforce monotonic flag after merge in case $data carried a stale false value.
		if ( $monotonic_extract_done ) {
			$state['files_extract_done'] = true;
		}

		if ( $db_available ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@set_transient( 'asenha_migration_state_' . $this->migration_id, $state, HOUR_IN_SECONDS );
		}

		// Also save to file for reliability
		$this->helper->save_restore_state_file( $this->migration_id, $state, $this->backup_dir );

		// Cache public_progress_relpath for continued writes even if state reads fail later
		if ( ! empty( $state['public_progress_relpath'] ) && empty( $this->cached_public_progress_relpath ) ) {
			$this->cached_public_progress_relpath = $state['public_progress_relpath'];
		}

		// Mirror progress to public JSON file for static polling fallback
		// This allows the browser to keep polling progress even when WordPress/admin-ajax.php
		// is temporarily unavailable during database import (core tables being replaced).
		$public_relpath = ! empty( $state['public_progress_relpath'] ) 
			? $state['public_progress_relpath'] 
			: $this->cached_public_progress_relpath;

		if ( ! empty( $public_relpath ) && is_string( $public_relpath ) ) {
			$public_payload = array(
				'id'           => $this->migration_id,
				'status'       => isset( $state['status'] ) ? sanitize_text_field( (string) $state['status'] ) : 'running',
				'progress'     => isset( $state['progress'] ) ? (int) $state['progress'] : 0,
				'current_step' => isset( $state['current_step'] ) ? sanitize_text_field( (string) $state['current_step'] ) : '',
				'last_update'  => isset( $state['last_update'] ) ? (int) $state['last_update'] : time(),
			);
			if ( array_key_exists( 'finalized', $state ) ) {
				$public_payload['finalized'] = (bool) $state['finalized'];
			}

			// Redacted fatal breadcrumbs for static progress polling diagnostics.
			if ( isset( $state['last_fatal_message'] ) ) {
				$public_payload['last_fatal_message'] = sanitize_text_field( (string) $state['last_fatal_message'] );
			}
			if ( isset( $state['last_fatal_file'] ) ) {
				$public_payload['last_fatal_file'] = sanitize_file_name( (string) $state['last_fatal_file'] );
			}
			if ( isset( $state['last_fatal_line'] ) ) {
				$public_payload['last_fatal_line'] = (int) $state['last_fatal_line'];
			}
			if ( isset( $state['last_fatal_type'] ) ) {
				$public_payload['last_fatal_type'] = (int) $state['last_fatal_type'];
			}
			if ( isset( $state['last_fatal_at'] ) ) {
				$public_payload['last_fatal_at'] = (int) $state['last_fatal_at'];
			}
			
			// Include pre-analyzed database totals for reliable completion summaries (static polling fallback).
			if ( isset( $state['database_stats'] ) && is_array( $state['database_stats'] ) ) {
				$public_db_stats = array();
				$total_tables    = isset( $state['database_stats']['total_tables'] ) ? (int) $state['database_stats']['total_tables'] : 0;
				$total_rows      = isset( $state['database_stats']['total_rows'] ) ? (int) $state['database_stats']['total_rows'] : 0;
				if ( $total_tables > 0 ) {
					$public_db_stats['total_tables'] = $total_tables;
				}
				if ( $total_rows > 0 ) {
					$public_db_stats['total_rows'] = $total_rows;
				}
				if ( ! empty( $public_db_stats ) ) {
					$public_payload['database_stats'] = $public_db_stats;
				}
			}

			// Include persisted search/replace stats for completion summaries.
			if ( isset( $state['search_replace_stats'] ) && is_array( $state['search_replace_stats'] ) ) {
				$public_sr_stats = array();
				$public_sr_stats['url_replacements']  = isset( $state['search_replace_stats']['url_replacements'] ) ? (int) $state['search_replace_stats']['url_replacements'] : 0;
				$public_sr_stats['path_replacements'] = isset( $state['search_replace_stats']['path_replacements'] ) ? (int) $state['search_replace_stats']['path_replacements'] : 0;
				$public_sr_stats['serialized_fixes']  = isset( $state['search_replace_stats']['serialized_fixes'] ) ? (int) $state['search_replace_stats']['serialized_fixes'] : 0;
				$public_payload['search_replace_stats'] = $public_sr_stats;
			}

			// Include persisted files step stats so the JS poller can populate completion
			// summaries for the files step even if it never observed the step in-progress.
			if ( isset( $state['files_step_stats'] ) && is_array( $state['files_step_stats'] ) ) {
				$public_payload['files_step_stats'] = array(
					'files_imported' => isset( $state['files_step_stats']['files_imported'] ) ? (int) $state['files_step_stats']['files_imported'] : 0,
					'total_files'    => isset( $state['files_step_stats']['total_files'] ) ? (int) $state['files_step_stats']['total_files'] : 0,
				);
			}

			// Include persisted search/replace step stats for step-jump detection.
			if ( isset( $state['search_replace_step_stats'] ) && is_array( $state['search_replace_step_stats'] ) ) {
				$public_payload['search_replace_step_stats'] = array(
					'url_replacements'  => isset( $state['search_replace_step_stats']['url_replacements'] ) ? (int) $state['search_replace_step_stats']['url_replacements'] : 0,
					'path_replacements' => isset( $state['search_replace_step_stats']['path_replacements'] ) ? (int) $state['search_replace_step_stats']['path_replacements'] : 0,
					'serialized_fixes'  => isset( $state['search_replace_step_stats']['serialized_fixes'] ) ? (int) $state['search_replace_step_stats']['serialized_fixes'] : 0,
				);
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
			// Mirror per-table progress fields for database import UI (static polling fallback).
				// The admin UI uses these to show the current table name and its row count.
				if ( isset( $sub_progress['current_table_name'] ) ) {
					$public_sub['current_table_name'] = sanitize_text_field( (string) $sub_progress['current_table_name'] );
				}
				if ( isset( $sub_progress['current_table_rows_expected'] ) ) {
					$public_sub['current_table_rows_expected'] = (int) $sub_progress['current_table_rows_expected'];
				}
				// Optional parity with restore: include these when available (ignored by UI today).
				if ( isset( $sub_progress['current_table_rows_imported'] ) ) {
					$public_sub['current_table_rows_imported'] = (int) $sub_progress['current_table_rows_imported'];
				}
				if ( isset( $sub_progress['rows_imported_total'] ) ) {
					$public_sub['rows_imported_total'] = (int) $sub_progress['rows_imported_total'];
				}
				if ( isset( $sub_progress['rows_imported'] ) ) {
					$public_sub['rows_imported'] = (int) $sub_progress['rows_imported'];
				}
				// Mirror completion-oriented counters for files, search/replace, and database summaries.
				if ( isset( $sub_progress['files_imported'] ) ) {
					$public_sub['files_imported'] = (int) $sub_progress['files_imported'];
				}
				if ( isset( $sub_progress['total_files'] ) ) {
					$public_sub['total_files'] = (int) $sub_progress['total_files'];
				}
				if ( isset( $sub_progress['tables_imported'] ) ) {
					$public_sub['tables_imported'] = (int) $sub_progress['tables_imported'];
				}
				if ( isset( $sub_progress['url_replacements'] ) ) {
					$public_sub['url_replacements'] = (int) $sub_progress['url_replacements'];
				}
				if ( isset( $sub_progress['path_replacements'] ) ) {
					$public_sub['path_replacements'] = (int) $sub_progress['path_replacements'];
				}
				if ( isset( $sub_progress['serialized_fixes'] ) ) {
					$public_sub['serialized_fixes'] = (int) $sub_progress['serialized_fixes'];
				}

				if ( ! empty( $public_sub ) ) {
					$public_payload['sub_progress'] = $public_sub;
				}
			}

			$this->helper->write_public_migration_progress_file( $public_relpath, $public_payload );
		}
	}

	/**
	 * Get migration state
	 *
	 * @param string $migration_id Migration ID.
	 * @return array|false Migration state or false if not found.
	 */
	public function get_state( $migration_id ) {
		$transient_state = get_transient( 'asenha_migration_state_' . $migration_id );
		$file_state      = $this->helper->get_restore_state_file( $migration_id );

		// Compare transient and file states, pick the one with the highest last_update
		$state = false;
		if ( is_array( $transient_state ) && is_array( $file_state ) ) {
			$transient_last_update = isset( $transient_state['last_update'] ) ? (int) $transient_state['last_update'] : 0;
			$file_last_update      = isset( $file_state['last_update'] ) ? (int) $file_state['last_update'] : 0;
			$state                 = ( $file_last_update >= $transient_last_update ) ? $file_state : $transient_state;
		} elseif ( is_array( $file_state ) ) {
			$state = $file_state;
		} elseif ( is_array( $transient_state ) ) {
			$state = $transient_state;
		}

		return $state;
	}

	/**
	 * Get search/replace preview
	 *
	 * @param string $old_url Old URL.
	 * @param string $new_url New URL.
	 * @param int    $limit   Maximum preview items.
	 * @return array|WP_Error Preview data or WP_Error.
	 */
	public function get_search_replace_preview( $old_url, $new_url, $limit = 50 ) {
		return $this->search_replace->get_replacement_preview( $old_url, $new_url, $limit );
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
	 * during database import operations.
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
	 * Clear all Freemius data from the imported database
	 *
	 * Deletes all Freemius-related options and transients from the database.
	 * This should be called AFTER database import but BEFORE restoring
	 * the saved Freemius options. This prevents stale data from the source site
	 * (such as cached license validation results) from interfering with
	 * the target site's license options.
	 *
	 * @since 8.7.0
	 * @return int|false Number of rows deleted, or false on error.
	 */
	private function clear_freemius_data_from_imported_db() {
		global $wpdb;

		// Delete all Freemius options and transients from the imported database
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
	 * Before restoring, clears any conflicting Freemius data from the imported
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

		// Clear any conflicting Freemius data from the imported database
		// This removes stale license cache/transients that could interfere
		// with the freshly restored license options
		$this->clear_freemius_data_from_imported_db();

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
	 * Schedule cleanup of migration state files.
	 *
	 * Attempts WP-Cron scheduling. If cron fails (e.g., after database import),
	 * the fallback cleanup in asenha_check_orphaned_migration_cleanup() will
	 * clean up state files with completed/failed status on next page load.
	 *
	 * @since 8.7.0
	 *
	 * @param string $migration_id Migration ID.
	 */
	private function schedule_cleanup( $migration_id ) {
		// Clear cron cache to ensure fresh read after database import
		wp_cache_delete( 'cron', 'options' );

		// Try to schedule via WP-Cron
		wp_schedule_single_event(
			time() + 60,
			'asenha_cleanup_restore_state',
			array( $migration_id, $this->backup_dir )
		);
	}

	/**
	 * Detect and gate an active local Wordfence auto_prepend_file before extraction.
	 *
	 * Non-Wordfence host prepends (e.g. InstaWP shell-guard) are logged and skipped;
	 * only a local ABSPATH/wordfence-waf.php prepend is gated.
	 *
	 * @since 8.9.1
	 *
	 * @param string $migration_id Migration ID.
	 * @return void
	 * @throws Exception When an incomplete Wordfence gate/backup pair is found or gating fails.
	 */
	private function maybe_gate_wordfence_preload( $migration_id ) {
		$state = $this->helper->get_restore_state_file( $migration_id, $this->backup_dir );
		if ( false === $state ) {
			$state = $this->helper->find_restore_state_file( $migration_id );
		}
		if ( ! is_array( $state ) ) {
			$state = array();
		}

		$backup_basename = 'wordfence-waf.php.asenha-migration.bak';
		$waf_path        = trailingslashit( ABSPATH ) . 'wordfence-waf.php';
		$backup_path     = trailingslashit( ABSPATH ) . $backup_basename;

		// Idempotent resume: gate already installed for this job.
		if ( ! empty( $state['waf_migration_gate_active'] ) ) {
			$gate_ok   = $this->is_asenha_wordfence_migration_gate( $waf_path );
			$backup_ok = file_exists( $backup_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( $gate_ok && $backup_ok ) {
				return;
			}
			throw new Exception(
				__( 'Migration Wordfence gate is marked active but the expected gate/backup pair is incomplete. Restore or remove the Wordfence auto-prepend loader, then retry.', 'admin-site-enhancements' )
			);
		}

		$probe = $this->probe_wordfence_auto_prepend();

		$this->update_state( array(
			'waf_preload_detected'    => ! empty( $probe['is_local_wordfence'] ),
			'waf_preload_source'      => isset( $probe['source'] ) ? (string) $probe['source'] : 'none',
			'waf_preload_basename'    => isset( $probe['basename'] ) ? (string) $probe['basename'] : '',
			'waf_user_ini_cache_ttl'  => isset( $probe['user_ini_cache_ttl'] ) ? (int) $probe['user_ini_cache_ttl'] : 0,
			'waf_preload_probed_at'   => time(),
		) );

		if ( empty( $probe['has_preload'] ) ) {
			return;
		}

		// Host / third-party prepends are not gated; continue migration with a warning.
		if ( empty( $probe['is_local_wordfence'] ) ) {
			$prepend_label = ! empty( $probe['basename'] )
				? (string) $probe['basename']
				: __( 'unknown', 'admin-site-enhancements' );

			$this->logger->log(
				'migration',
				'warning',
				sprintf(
					/* translators: %s: basename of the active PHP auto_prepend_file */
					__( 'An active PHP auto_prepend_file (%s) was detected that is not the local Wordfence WAF loader. Migration will continue without gating that prepend.', 'admin-site-enhancements' ),
					$prepend_label
				),
				array(
					'source'   => isset( $probe['source'] ) ? (string) $probe['source'] : 'other_auto_prepend_file',
					'basename' => isset( $probe['basename'] ) ? (string) $probe['basename'] : '',
				)
			);
			return;
		}

		$gate_result = $this->file_handler->install_wordfence_migration_gate( $backup_basename );
		if ( is_wp_error( $gate_result ) ) {
			throw new Exception( $gate_result->get_error_message() );
		}

		$this->update_state( array(
			'waf_migration_gate_active' => true,
			'waf_migration_gate_backup' => $backup_basename,
			'waf_migration_gate_at'     => time(),
		) );

		$this->logger->log(
			'migration',
			'warning',
			__( 'Wordfence Extended Protection was paused for migration. Re-optimize Wordfence after validating the migrated site.', 'admin-site-enhancements' ),
			array(
				'backup_basename' => $backup_basename,
			)
		);

		update_option(
			'asenha_site_backup_waf_gate_notice',
			array(
				'backup_basename' => $backup_basename,
				'migration_id'    => sanitize_text_field( (string) $migration_id ),
				'created_at'      => time(),
			),
			false
		);
	}

	/**
	 * Probe whether PHP is actively prepending the local Wordfence WAF loader.
	 *
	 * @since 8.9.1
	 *
	 * @return array{
	 *     has_preload: bool,
	 *     is_local_wordfence: bool,
	 *     source: string,
	 *     basename: string,
	 *     user_ini_cache_ttl: int
	 * }
	 */
	private function probe_wordfence_auto_prepend() {
		$prepend = trim( (string) ini_get( 'auto_prepend_file' ) );
		$ttl     = (int) ini_get( 'user_ini.cache_ttl' );
		$result  = array(
			'has_preload'         => ( '' !== $prepend ),
			'is_local_wordfence'  => false,
			'source'              => ( '' !== $prepend ) ? 'auto_prepend_file' : 'none',
			'basename'            => ( '' !== $prepend ) ? wp_basename( $prepend ) : '',
			'user_ini_cache_ttl'  => $ttl,
		);

		if ( '' === $prepend ) {
			return $result;
		}

		$expected = trailingslashit( ABSPATH ) . 'wordfence-waf.php';
		$resolved_prepend  = realpath( $prepend );
		$resolved_expected = realpath( $expected );

		$prepend_cmp  = wp_normalize_path( $resolved_prepend ? $resolved_prepend : $prepend );
		$expected_cmp = wp_normalize_path( $resolved_expected ? $resolved_expected : $expected );

		if ( $prepend_cmp === $expected_cmp ) {
			$result['is_local_wordfence'] = true;
			$result['source']             = 'local_wordfence_waf';
			return $result;
		}

		// Secondary signal: the local loader was already included this request.
		$included = get_included_files();
		if ( is_array( $included ) ) {
			$expected_norm = wp_normalize_path( $expected_cmp );
			foreach ( $included as $included_file ) {
				if ( wp_normalize_path( (string) $included_file ) === $expected_norm ) {
					$result['is_local_wordfence'] = true;
					$result['source']             = 'included_local_wordfence_waf';
					return $result;
				}
			}
		}

		$result['source'] = 'other_auto_prepend_file';
		return $result;
	}

	/**
	 * Determine whether a path contains the ASE Wordfence migration gate.
	 *
	 * @since 8.9.1
	 *
	 * @param string $path Absolute filesystem path.
	 * @return bool
	 */
	private function is_asenha_wordfence_migration_gate( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$contents = file_get_contents( $path );
		if ( false === $contents ) {
			return false;
		}

		return false !== strpos( $contents, 'ASE Migration: temporary Wordfence WAF gate' );
	}

	/**
	 * Persist and log deferred bootstrap paths once per migration.
	 *
	 * @since 8.9.1
	 *
	 * @param string[] $dropins Exact root drop-in relative paths deferred from extract.
	 * @return void
	 */
	private function maybe_log_deferred_bootstrap_paths( $dropins ) {
		$state = $this->helper->get_restore_state_file( $this->migration_id, $this->backup_dir );
		if ( false === $state ) {
			$state = $this->helper->find_restore_state_file( $this->migration_id );
		}
		if ( is_array( $state ) && ! empty( $state['files_deferred_bootstrap_logged'] ) ) {
			return;
		}

		$paths = array_merge( array( 'mu-plugins/' ), array_values( array_filter( array_map( 'strval', (array) $dropins ) ) ) );
		$paths = array_values( array_unique( $paths ) );

		$this->update_state( array(
			'files_deferred_bootstrap_paths'  => $paths,
			'files_deferred_bootstrap_count'  => count( $paths ),
			'files_deferred_bootstrap_logged' => true,
		) );

		$this->logger->log(
			'migration',
			'warning',
			__( 'Deferred source mu-plugins and root drop-ins from migration file extract to keep destination bootstrap stable.', 'admin-site-enhancements' ),
			array(
				'paths' => $paths,
				'count' => count( $paths ),
			)
		);
	}
}

