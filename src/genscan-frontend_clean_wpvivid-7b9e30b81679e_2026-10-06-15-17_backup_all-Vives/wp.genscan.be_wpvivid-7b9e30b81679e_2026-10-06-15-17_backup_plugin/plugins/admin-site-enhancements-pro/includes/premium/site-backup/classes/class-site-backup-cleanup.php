<?php
/**
 * Site Backup Cleanup Scanner
 *
 * Scans for leftover artifacts from backup/restore/migration/transfer operations and provides
 * safe deletion helpers scoped to known directories.
 *
 * @since 8.7.0
 */
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Cleanup
 */
class ASENHA_Site_Backup_Cleanup {

	/**
	 * Helper instance.
	 *
	 * @var ASENHA_Site_Backup_Helper
	 */
	private $helper;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->helper = new ASENHA_Site_Backup_Helper();
	}

	/**
	 * Get allowed roots for scanning and deletion.
	 *
	 * Root IDs are derived from the absolute path and are used client-side instead of
	 * sending absolute paths over AJAX.
	 *
	 * @return array<string, array{path:string,label:string}>
	 */
	public function get_allowed_roots() {
		$roots = array();

		// Backup directories: current + any wp-content/asenha-backups-*.
		foreach ( $this->get_backup_directories() as $dir ) {
			$id = $this->root_id_from_path( $dir );
			$roots[ $id ] = array(
				'path'  => $dir,
				'label' => wp_basename( $dir ),
			);
		}

		// wp-content root for global artifacts (mapping/progress dirs).
		$wp_content = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
		if ( is_dir( $wp_content ) ) {
			$id = $this->root_id_from_path( $wp_content );
			$roots[ $id ] = array(
				'path'  => $wp_content,
				'label' => 'wp-content',
			);
		}

		// WordPress root (ABSPATH) - used ONLY for DB runner scripts (not generic scanning).
		$wp_root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		if ( is_dir( $wp_root ) ) {
			$id = $this->root_id_from_path( $wp_root );
			$roots[ $id ] = array(
				'path'  => $wp_root,
				'label' => 'wp-root',
			);
		}

		return $roots;
	}

	/**
	 * Scan filesystem for artifacts and group them by operation type + ID.
	 *
	 * @return array{
	 *   generated_at:int,
	 *   summary:array<string,mixed>,
	 *   groups:array<int, array<string,mixed>>
	 * }
	 */
	public function scan() {
		$now = time();

		$backup_dirs = $this->get_backup_directories();
		$roots       = $this->get_allowed_roots();
		$in_use_snapshots         = $this->get_in_use_snapshot_basenames( $backup_dirs );
		$in_use_operation_secrets = $this->get_in_use_operation_secret_ids();

		$groups = array();
		$unassigned_part_files = array(); // file nodes we may later attach to upload groups.
		$transfer_receive_zips = array(); // keyed by transfer_id => list of zip nodes.
		$collapsed_restore_zips = array(); // keyed by restore_id => list of zip nodes.
		$collapsed_migration_zips = array(); // keyed by migration_id => list of zip nodes.
		$assigned_part_keys    = array(); // keyed by root_id|rel_path.

		foreach ( $backup_dirs as $backup_dir ) {
			$root_id = $this->root_id_from_path( $backup_dir );
			if ( ! isset( $roots[ $root_id ] ) ) {
				continue;
			}

			try {
				$it = new DirectoryIterator( $backup_dir );
				foreach ( $it as $entry ) {
					if ( $entry->isDot() ) {
						continue;
					}

					$name = $entry->getFilename();

					// Skip normal .zip backups here; related zips are handled separately per group.
					if ( $entry->isFile() && 'zip' === strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
						$zip_basename = $this->helper->sanitize_backup_filename_basename( (string) $name );
						if ( '' === $zip_basename ) {
							continue;
						}

						// Special case: transfer_receive_{id}.zip is a related zip to transfer groups.
						if ( 1 === preg_match( '/^transfer_receive_(.+)\.zip$/', $zip_basename, $m ) ) {
							$transfer_id = (string) $m[1];
							$transfer_receive_zips[ $transfer_id ][] = array(
								'root_id'   => $root_id,
								'rel_path'  => $zip_basename,
								'filename'  => $zip_basename,
								'abs_path'  => $entry->getPathname(),
								'size'      => (int) $entry->getSize(),
								'mtime'     => (int) $entry->getMTime(),
							);
						} elseif ( 1 === preg_match( '/^collapsed_restore_(.+)\.zip$/', $zip_basename, $m ) ) {
							$restore_id = (string) $m[1];
							$collapsed_restore_zips[ $restore_id ][] = array(
								'root_id'   => $root_id,
								'rel_path'  => $zip_basename,
								'filename'  => $zip_basename,
								'abs_path'  => $entry->getPathname(),
								'size'      => (int) $entry->getSize(),
								'mtime'     => (int) $entry->getMTime(),
							);
						} elseif ( 1 === preg_match( '/^collapsed_migration_(.+)\.zip$/', $zip_basename, $m ) ) {
							$migration_id = (string) $m[1];
							$collapsed_migration_zips[ $migration_id ][] = array(
								'root_id'   => $root_id,
								'rel_path'  => $zip_basename,
								'filename'  => $zip_basename,
								'abs_path'  => $entry->getPathname(),
								'size'      => (int) $entry->getSize(),
								'mtime'     => (int) $entry->getMTime(),
							);
						}
						continue;
					}

					// Keep snapshot sidecars that are still referenced by backups in the archives index.
					if ( $entry->isFile() && $this->is_snapshot_jsonl_file( $name ) ) {
						$snapshot_basename = $this->helper->sanitize_backup_filename_basename( (string) $name );
						if ( '' !== $snapshot_basename && isset( $in_use_snapshots[ $snapshot_basename ] ) ) {
							continue;
						}
					}
					if ( $entry->isFile() ) {
						$operation_secret_id = $this->extract_operation_secret_id_from_filename( $name );
						if ( '' !== $operation_secret_id && isset( $in_use_operation_secrets[ $operation_secret_id ] ) ) {
							continue;
						}
					}

					$match = $this->match_operation_artifact_name( $name, $entry->isDir() );
					if ( is_array( $match ) ) {
						$group_key = $match['group_key'];
						if ( ! isset( $groups[ $group_key ] ) ) {
							$groups[ $group_key ] = array(
								'id'            => $group_key,
								'operation_id'  => $match['op_id'],
								'operation_type'=> $match['op_type'], // provisional, refined later.
								'items'         => array(),
								'state_files'   => array(),
								'zip_candidates'=> array(),
							);
						}

						$node = array(
							'root_id'   => $root_id,
							'rel_path'  => $name,
							'abs_path'  => $entry->getPathname(),
							'is_dir'    => $entry->isDir(),
							'mtime'     => (int) $entry->getMTime(),
						);

						$groups[ $group_key ]['items'][] = $node;

						if ( $entry->isFile() && $this->is_json_state_file( $name ) ) {
							$groups[ $group_key ]['state_files'][] = $node;
						}

						continue;
					}

					// Part files (upload remnants) - attach later based on upload state linkage.
					if ( $entry->isFile() && $this->is_part_file( $name ) ) {
						$unassigned_part_files[] = array(
							'root_id'   => $root_id,
							'rel_path'  => $name,
							'abs_path'  => $entry->getPathname(),
							'is_dir'    => false,
							'mtime'     => (int) $entry->getMTime(),
						);
					}
				}
			} catch ( Exception $e ) {
				// Best-effort scan only.
				continue;
			}
		}

		// Attach transfer receive zips to transfer groups (related zips only, not artifacts).
		foreach ( $transfer_receive_zips as $transfer_id => $zip_nodes ) {
			$group_key = 'op:' . $transfer_id;
			if ( ! isset( $groups[ $group_key ] ) ) {
				$groups[ $group_key ] = array(
					'id'             => $group_key,
					'operation_id'   => $transfer_id,
					'operation_type' => 'transfer',
					'items'          => array(),
					'state_files'    => array(),
					'zip_candidates' => array(),
				);
			}
			foreach ( $zip_nodes as $zip_node ) {
				$groups[ $group_key ]['zip_candidates'][] = array(
					'root_id'  => $zip_node['root_id'],
					'rel_path' => $zip_node['rel_path'],
					'abs_path' => $zip_node['abs_path'],
				);
			}
		}

		// Attach collapsed restore zips to restore groups (ephemeral incremental collapse artifacts).
		foreach ( $collapsed_restore_zips as $restore_id => $zip_nodes ) {
			$group_key = 'op:' . $restore_id;
			if ( ! isset( $groups[ $group_key ] ) ) {
				$groups[ $group_key ] = array(
					'id'             => $group_key,
					'operation_id'   => $restore_id,
					'operation_type' => 'restore',
					'items'          => array(),
					'state_files'    => array(),
					'zip_candidates' => array(),
				);
			}
			foreach ( $zip_nodes as $zip_node ) {
				$groups[ $group_key ]['zip_candidates'][] = array(
					'root_id'  => $zip_node['root_id'],
					'rel_path' => $zip_node['rel_path'],
					'abs_path' => $zip_node['abs_path'],
				);
			}
		}

		// Attach collapsed migration zips to migration groups (ephemeral incremental collapse artifacts).
		foreach ( $collapsed_migration_zips as $migration_id => $zip_nodes ) {
			$group_key = 'op:' . $migration_id;
			if ( ! isset( $groups[ $group_key ] ) ) {
				$groups[ $group_key ] = array(
					'id'             => $group_key,
					'operation_id'   => $migration_id,
					'operation_type' => 'migration',
					'items'          => array(),
					'state_files'    => array(),
					'zip_candidates' => array(),
				);
			}
			foreach ( $zip_nodes as $zip_node ) {
				$groups[ $group_key ]['zip_candidates'][] = array(
					'root_id'  => $zip_node['root_id'],
					'rel_path' => $zip_node['rel_path'],
					'abs_path' => $zip_node['abs_path'],
				);
			}
		}

		// Enrich groups:
		// - Refine operation type precedence.
		// - Discover related zip candidates from state files and part files.
		foreach ( $groups as $group_key => &$group ) {
			$group['operation_type'] = $this->refine_operation_type( $group['operation_type'], $group['items'], $group['state_files'] );
			$group['title']          = $this->get_group_title( $group['operation_type'], $group['operation_id'] );

			// Parse state files for related zip filenames.
			foreach ( $group['state_files'] as $state_node ) {
				$zip_refs = $this->extract_zip_references_from_state_file( $state_node['abs_path'] );
				foreach ( $zip_refs as $zip_filename ) {
					$zip_filename = $this->helper->sanitize_backup_filename_basename( (string) $zip_filename );
					if ( empty( $zip_filename ) || 'zip' !== strtolower( pathinfo( $zip_filename, PATHINFO_EXTENSION ) ) ) {
						continue;
					}

					$group['zip_candidates'][] = array(
						'root_id'  => $state_node['root_id'],
						'rel_path' => $zip_filename,
					);
				}

				// Upload state files can reference a final filename; attach matching .part files.
				if ( 0 === strpos( wp_basename( (string) $state_node['abs_path'] ), 'upload_state_' ) ) {
					$part_refs = $this->extract_part_references_from_state_file( $state_node['abs_path'] );
					foreach ( $part_refs as $part_filename ) {
						$part_filename = $this->helper->sanitize_backup_filename_basename( (string) $part_filename );
						if ( empty( $part_filename ) || ! $this->is_part_file( $part_filename ) ) {
							continue;
						}

						if ( empty( $state_node['root_id'] ) || ! isset( $roots[ $state_node['root_id'] ] ) ) {
							continue;
						}
						$root_path = trailingslashit( $roots[ $state_node['root_id'] ]['path'] );
						$abs_part  = $root_path . $part_filename;
						if ( ! file_exists( $abs_part ) ) {
							continue;
						}

						$group['items'][] = array(
							'root_id'  => $state_node['root_id'],
							'rel_path' => $part_filename,
							'abs_path' => $abs_part,
							'is_dir'   => false,
							'mtime'    => (int) filemtime( $abs_part ),
						);
						$assigned_part_keys[ (string) $state_node['root_id'] . '|' . (string) $part_filename ] = true;
					}
				}

				// Storage receive uses a deterministic sidecar pair:
				// storage_receive_state_{op}.json -> temp_storage_receive_{op}.part.
				$state_basename = wp_basename( (string) $state_node['abs_path'] );
				if ( 1 === preg_match( '/^storage_receive_state_(.+)\.json$/', $state_basename, $storage_receive_match ) ) {
					$storage_op_id  = sanitize_file_name( (string) $storage_receive_match[1] );
					$part_filename  = 'temp_storage_receive_' . $storage_op_id . '.part';
					$part_filename  = $this->helper->sanitize_backup_filename_basename( $part_filename );

					if ( '' !== $part_filename ) {
						foreach ( $roots as $part_root_id => $part_root ) {
							$part_root_path = isset( $part_root['path'] ) ? trailingslashit( (string) $part_root['path'] ) : '';
							if ( '' === $part_root_path ) {
								continue;
							}

							$abs_part = $part_root_path . $part_filename;
							if ( ! file_exists( $abs_part ) ) {
								continue;
							}

							$key              = (string) $part_root_id . '|' . (string) $part_filename;
							$already_in_group = false;
							foreach ( (array) $group['items'] as $existing_item ) {
								$existing_key = (string) ( isset( $existing_item['root_id'] ) ? $existing_item['root_id'] : '' ) . '|' . (string) ( isset( $existing_item['rel_path'] ) ? $existing_item['rel_path'] : '' );
								if ( $existing_key === $key ) {
									$already_in_group = true;
									break;
								}
							}
							if ( $already_in_group ) {
								$assigned_part_keys[ $key ] = true;
								continue;
							}

							$group['items'][] = array(
								'root_id'  => $part_root_id,
								'rel_path' => $part_filename,
								'abs_path' => $abs_part,
								'is_dir'   => false,
								'mtime'    => (int) filemtime( $abs_part ),
							);
							$assigned_part_keys[ $key ] = true;
						}
					}
				}

				// Multipart split remnants: when a backup was splitting into parts and got stuck/failed,
				// the state file may indicate multipart splitting progress. Attach any existing part files
				// to the group so the user can delete them as a cohesive set.
				$multipart_part_refs = $this->extract_multipart_part_references_from_state_file( $state_node['abs_path'] );
				if ( ! empty( $multipart_part_refs ) && ! empty( $state_node['root_id'] ) && isset( $roots[ $state_node['root_id'] ] ) ) {
					$root_path = trailingslashit( $roots[ $state_node['root_id'] ]['path'] );
					foreach ( $multipart_part_refs as $part_filename ) {
						$part_filename = $this->helper->sanitize_backup_filename_basename( (string) $part_filename );
						if ( empty( $part_filename ) ) {
							continue;
						}
						$abs_part = $root_path . $part_filename;
						if ( ! file_exists( $abs_part ) ) {
							continue;
						}
						$key = (string) $state_node['root_id'] . '|' . (string) $part_filename;
						if ( isset( $assigned_part_keys[ $key ] ) ) {
							continue;
						}

						$group['items'][] = array(
							'root_id'  => $state_node['root_id'],
							'rel_path' => $part_filename,
							'abs_path' => $abs_part,
							'is_dir'   => false,
							'mtime'    => (int) filemtime( $abs_part ),
						);
						$assigned_part_keys[ $key ] = true;
					}
				}
			}

			// Infer zip candidates from existing .part artifacts in group.
			foreach ( $group['items'] as $item ) {
				$base = wp_basename( (string) $item['rel_path'] );
				if ( ! $this->is_part_file( $base ) ) {
					continue;
				}
				$zip_name = $this->infer_zip_from_part_filename( $base );
				if ( ! empty( $zip_name ) ) {
					$group['zip_candidates'][] = array(
						'root_id'  => $item['root_id'],
						'rel_path' => $zip_name,
					);
				}
			}

			// Deduplicate zip candidates.
			$dedup = array();
			$unique = array();
			foreach ( $group['zip_candidates'] as $cand ) {
				$key = (string) $cand['root_id'] . '|' . (string) $cand['rel_path'];
				if ( isset( $dedup[ $key ] ) ) {
					continue;
				}
				$dedup[ $key ] = true;
				$unique[]      = $cand;
			}
			$group['zip_candidates'] = $unique;
		}
		unset( $group );

		// Add unlinked part files (not tied to an upload ID) as a separate group.
		$unlinked_items = array();
		foreach ( $unassigned_part_files as $item ) {
			$key = (string) $item['root_id'] . '|' . (string) $item['rel_path'];
			if ( isset( $assigned_part_keys[ $key ] ) ) {
				continue;
			}
			$unlinked_items[] = $item;
		}
		if ( ! empty( $unlinked_items ) ) {
			$groups['global:unlinked'] = array(
				'id'             => 'global:unlinked',
				'operation_id'   => 'unlinked',
				'operation_type' => 'unlinked',
				'title'          => $this->get_group_title( 'unlinked', 'unlinked' ),
				'items'          => $unlinked_items,
				'state_files'    => array(),
				'zip_candidates' => array(),
			);
		}

		// Re-key operation groups by their final {operation_type}:{operation_id} ids.
		$final_groups = array();
		foreach ( $groups as $tmp_key => $group ) {
			if ( ! is_array( $group ) || empty( $group['operation_type'] ) || empty( $group['operation_id'] ) ) {
				continue;
			}
			$final_id = (string) $group['operation_type'] . ':' . (string) $group['operation_id'];
			if ( isset( $group['id'] ) && 0 === strpos( (string) $group['id'], 'global:' ) ) {
				$final_id = (string) $group['id'];
			} else {
				$group['id'] = $final_id;
			}

			if ( isset( $final_groups[ $final_id ] ) && is_array( $final_groups[ $final_id ] ) ) {
				$final_groups[ $final_id ]['items']          = array_merge( (array) $final_groups[ $final_id ]['items'], (array) $group['items'] );
				$final_groups[ $final_id ]['state_files']    = array_merge( (array) $final_groups[ $final_id ]['state_files'], (array) $group['state_files'] );
				$final_groups[ $final_id ]['zip_candidates'] = array_merge( (array) $final_groups[ $final_id ]['zip_candidates'], (array) $group['zip_candidates'] );
				continue;
			}

			$final_groups[ $final_id ] = $group;
		}
		$groups = $final_groups;

		// Add global wp-content artifacts group.
		$global_group = $this->build_global_group();
		if ( ! empty( $global_group['items'] ) ) {
			$groups[ $global_group['id'] ] = $global_group;
		}

		// Attach DB runner scripts found in ABSPATH (WordPress root).
		$runner_to_group = array();
		foreach ( $groups as $gid => $group ) {
			if ( ! is_array( $group ) || empty( $group['state_files'] ) ) {
				continue;
			}
			foreach ( (array) $group['state_files'] as $state_node ) {
				if ( empty( $state_node['abs_path'] ) ) {
					continue;
				}
				$runner_filename = $this->extract_db_runner_filename_from_state_file( (string) $state_node['abs_path'] );
				if ( '' === $runner_filename ) {
					continue;
				}
				$runner_to_group[ $runner_filename ] = (string) $gid;
			}
		}

		$runner_nodes = $this->scan_db_runner_scripts();
		if ( ! empty( $runner_nodes ) ) {
			if ( ! isset( $groups['global:unlinked'] ) ) {
				$groups['global:unlinked'] = array(
					'id'             => 'global:unlinked',
					'operation_id'   => 'unlinked',
					'operation_type' => 'unlinked',
					'title'          => $this->get_group_title( 'unlinked', 'unlinked' ),
					'items'          => array(),
					'state_files'    => array(),
					'zip_candidates' => array(),
				);
			}

			foreach ( $runner_nodes as $runner_node ) {
				if ( ! is_array( $runner_node ) || empty( $runner_node['rel_path'] ) ) {
					continue;
				}
				$fn = (string) $runner_node['rel_path'];
				$target_group = isset( $runner_to_group[ $fn ] ) ? (string) $runner_to_group[ $fn ] : 'global:unlinked';
				if ( ! isset( $groups[ $target_group ] ) ) {
					$target_group = 'global:unlinked';
				}
				$groups[ $target_group ]['items'][] = $runner_node;
			}
		}

		// Build response groups with trees and related zips.
		$response_groups = array();
		$summary = array(
			'groups'             => 0,
			'artifact_count'     => 0,
			'artifact_bytes'     => 0,
			'invalid_zip_count'  => 0,
			'invalid_zip_bytes'  => 0,
			'generated_at'       => $now,
		);

		foreach ( $groups as $group_key => $group ) {
			$tree = $this->build_group_tree( $group, $roots );
			$related_zips = $this->build_group_related_zips( $group, $roots, $now );

			$group_stats = array(
				'artifact_count'    => 0,
				'artifact_bytes'    => 0,
				'invalid_zip_count' => 0,
				'invalid_zip_bytes' => 0,
			);

			$this->accumulate_tree_stats( $tree, $group_stats );
			foreach ( $related_zips as $zip ) {
				if ( isset( $zip['is_valid_zip'] ) && false === $zip['is_valid_zip'] ) {
					$group_stats['invalid_zip_count']++;
					$group_stats['invalid_zip_bytes'] += (int) $zip['size_bytes'];
				}
			}

			$summary['artifact_count']    += $group_stats['artifact_count'];
			$summary['artifact_bytes']    += $group_stats['artifact_bytes'];
			$summary['invalid_zip_count'] += $group_stats['invalid_zip_count'];
			$summary['invalid_zip_bytes'] += $group_stats['invalid_zip_bytes'];

			$response_groups[] = array(
				'id'             => $group['id'],
				'operation_type' => $group['operation_type'],
				'operation_id'   => $group['operation_id'],
				'title'          => $group['title'],
				'tree'           => $tree,
				'related_zips'   => $related_zips,
				'stats'          => $group_stats,
			);
		}

		$summary['groups'] = count( $response_groups );
		$summary['artifact_size_human']    = $this->helper->format_bytes( (int) $summary['artifact_bytes'] );
		$summary['invalid_zip_size_human'] = $this->helper->format_bytes( (int) $summary['invalid_zip_bytes'] );

		return array(
			'generated_at' => $now,
			'summary'      => $summary,
			'groups'       => $response_groups,
		);
	}

	/**
	 * Delete a single artifact safely by root_id + rel_path.
	 *
	 * @param string $root_id  Root identifier from get_allowed_roots().
	 * @param string $rel_path Path relative to root.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function delete_artifact( $root_id, $rel_path ) {
		$root_id  = sanitize_text_field( (string) $root_id );
		$rel_path = ltrim( (string) $rel_path, '/' );

		if ( empty( $root_id ) || '' === $rel_path ) {
			return new WP_Error( 'asenha_cleanup_invalid_args', __( 'Invalid artifact parameters.', 'admin-site-enhancements' ) );
		}

		$roots = $this->get_allowed_roots();
		if ( ! isset( $roots[ $root_id ] ) ) {
			return new WP_Error( 'asenha_cleanup_invalid_root', __( 'Invalid root.', 'admin-site-enhancements' ) );
		}

		$root = $roots[ $root_id ]['path'];
		$abs  = $this->resolve_under_root( $root, $rel_path );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}

		// Special case: WordPress root (ABSPATH) cleanup is limited to our runner scripts only.
		$wp_root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$root_norm = wp_normalize_path( untrailingslashit( (string) $root ) );
		if ( '' !== $wp_root && $root_norm === $wp_root ) {
			$filename = wp_basename( $rel_path );

			if ( 1 === preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
				$result = $this->helper->uninstall_migration_db_runner_script( $filename );
				return is_wp_error( $result ) ? $result : true;
			}

			if ( 1 === preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
				$result = $this->helper->uninstall_restore_db_runner_script( $filename );
				return is_wp_error( $result ) ? $result : true;
			}

			if ( 1 === preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename ) ) {
				$result = $this->helper->uninstall_emergency_sqlite_runner_script( $filename );
				return is_wp_error( $result ) ? $result : true;
			}

			return new WP_Error( 'asenha_cleanup_abspath_not_allowed', __( 'Deleting files from the WordPress root is restricted to ASE DB runner scripts.', 'admin-site-enhancements' ) );
		}

		// Do not allow deleting .zip archives from the artifact endpoint (valid zips should remain).
		if ( 'zip' === strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'asenha_cleanup_zip_not_allowed', __( 'Deleting zip archives is not allowed here.', 'admin-site-enhancements' ) );
		}

		if ( is_dir( $abs ) ) {
			if ( function_exists( 'asenha_site_backup_delete_directory_safe' ) ) {
				$ok = asenha_site_backup_delete_directory_safe( $abs, $root );
				return $ok ? true : new WP_Error( 'asenha_cleanup_delete_failed', __( 'Failed to delete directory.', 'admin-site-enhancements' ) );
			}
			return new WP_Error( 'asenha_cleanup_delete_failed', __( 'Directory deletion is unavailable.', 'admin-site-enhancements' ) );
		}

		if ( file_exists( $abs ) ) {
			if ( wp_delete_file( $abs ) ) {
				return true;
			}
			return new WP_Error( 'asenha_cleanup_delete_failed', __( 'Failed to delete file.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Delete an invalid/corrupt zip archive (must be under allowed roots).
	 *
	 * Also allows deleting ephemeral collapsed restore/migration zips.
	 *
	 * @param string $root_id  Root identifier.
	 * @param string $rel_path Relative path (filename).
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function delete_invalid_zip( $root_id, $rel_path ) {
		$root_id  = sanitize_text_field( (string) $root_id );
		$rel_path = ltrim( (string) $rel_path, '/' );

		if ( empty( $root_id ) || '' === $rel_path ) {
			return new WP_Error( 'asenha_cleanup_invalid_args', __( 'Invalid archive parameters.', 'admin-site-enhancements' ) );
		}

		$roots = $this->get_allowed_roots();
		if ( ! isset( $roots[ $root_id ] ) ) {
			return new WP_Error( 'asenha_cleanup_invalid_root', __( 'Invalid root.', 'admin-site-enhancements' ) );
		}

		$root = $roots[ $root_id ]['path'];
		$abs  = $this->resolve_under_root( $root, $rel_path );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}

		if ( 'zip' !== strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'asenha_cleanup_not_zip', __( 'Not a zip archive.', 'admin-site-enhancements' ) );
		}

		if ( ! file_exists( $abs ) ) {
			return true;
		}

		$zip_basename = wp_basename( (string) $rel_path );
		$is_collapsed_ephemeral = $this->is_collapsed_ephemeral_zip( $zip_basename );
		$validation = $this->validate_zip_file( $abs );
		if ( true === $validation['is_valid'] && ! $is_collapsed_ephemeral ) {
			return new WP_Error( 'asenha_cleanup_zip_valid', __( 'This zip archive appears to be valid and will not be deleted.', 'admin-site-enhancements' ) );
		}
		if ( null === $validation['is_valid'] && ! $is_collapsed_ephemeral ) {
			return new WP_Error( 'asenha_cleanup_zip_unknown', __( 'Zip validation is unavailable on this server.', 'admin-site-enhancements' ) );
		}

		return wp_delete_file( $abs ) ? true : new WP_Error( 'asenha_cleanup_delete_failed', __( 'Failed to delete zip archive.', 'admin-site-enhancements' ) );
	}

	/**
	 * Build global artifacts group under wp-content.
	 *
	 * @return array<string,mixed>
	 */
	private function build_global_group() {
		$wp_content = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
		$root_id    = $this->root_id_from_path( $wp_content );

		$items = array();

		$mapping = 'asenha-restore-dirs.json';
		$mapping_tmp = 'asenha-restore-dirs.json.tmp';

		if ( file_exists( $wp_content . '/' . $mapping ) ) {
			$items[] = array(
				'root_id'  => $root_id,
				'rel_path' => $mapping,
				'abs_path' => $wp_content . '/' . $mapping,
				'is_dir'   => false,
				'mtime'    => (int) filemtime( $wp_content . '/' . $mapping ),
			);
		}

		if ( file_exists( $wp_content . '/' . $mapping_tmp ) ) {
			$items[] = array(
				'root_id'  => $root_id,
				'rel_path' => $mapping_tmp,
				'abs_path' => $wp_content . '/' . $mapping_tmp,
				'is_dir'   => false,
				'mtime'    => (int) filemtime( $wp_content . '/' . $mapping_tmp ),
			);
		}

		$progress_dirs = array(
			'asenha-restore-progress',
			'asenha-migration-progress',
			'asenha-sync-progress',
		);

		foreach ( $progress_dirs as $dir_name ) {
			$dir_name = sanitize_file_name( (string) $dir_name );
			if ( empty( $dir_name ) ) {
				continue;
			}
			$dir_path = $wp_content . '/' . $dir_name;
			if ( is_dir( $dir_path ) ) {
				$items[] = array(
					'root_id'  => $root_id,
					'rel_path' => $dir_name,
					'abs_path' => $dir_path,
					'is_dir'   => true,
					'mtime'    => (int) filemtime( $dir_path ),
				);
			}
		}

		return array(
			'id'             => 'global:wp-content',
			'operation_id'   => 'wp-content',
			'operation_type' => 'global',
			'title'          => $this->get_group_title( 'global', 'wp-content' ),
			'items'          => $items,
			'state_files'    => array(),
			'zip_candidates' => array(),
		);
	}

	/**
	 * Get group title for display.
	 *
	 * @param string $type Operation type.
	 * @param string $id   Operation id.
	 * @return string
	 */
	private function get_group_title( $type, $id ) {
		$type = (string) $type;
		$id   = (string) $id;

		switch ( $type ) {
			case 'backup':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from backup operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'restore':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from restore operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'migration':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from migration operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'transfer':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from site-to-site transfer operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'upload':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from upload operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'import_url':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from import-from-URL operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'storage_receive':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from WP-site storage receive operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'sync':
				/* translators: %s: operation ID */
				return sprintf( __( 'Artifacts from sync operation (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'operation_secret':
				/* translators: %s: operation ID */
				return sprintf( __( 'Orphaned operation secret (ID: %s)', 'admin-site-enhancements' ), $id );
			case 'unlinked':
				return __( 'Unlinked artifacts (no operation ID)', 'admin-site-enhancements' );
			case 'global':
			default:
				return __( 'Global artifacts (wp-content)', 'admin-site-enhancements' );
		}
	}

	/**
	 * Build a display tree for a group (excluding .zip archives).
	 *
	 * @param array $group Group data.
	 * @param array $roots Root map.
	 * @return array<int, array<string,mixed>>
	 */
	private function build_group_tree( $group, $roots ) {
		$tree = array();
		$seen = array();
		$node_count = 0;

		foreach ( (array) $group['items'] as $item ) {
			if ( empty( $item['root_id'] ) || empty( $item['rel_path'] ) ) {
				continue;
			}
			$key = (string) $item['root_id'] . '|' . (string) $item['rel_path'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$root_id = (string) $item['root_id'];
			if ( ! isset( $roots[ $root_id ] ) ) {
				continue;
			}
			$root_path = $roots[ $root_id ]['path'];
			$abs       = $this->resolve_under_root( $root_path, $item['rel_path'] );
			if ( is_wp_error( $abs ) ) {
				continue;
			}

			// Exclude .zip artifacts from the tree.
			if ( is_file( $abs ) && 'zip' === strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) ) ) {
				continue;
			}

			$tree[] = $this->build_node_recursive( $root_id, $root_path, $item['rel_path'], $abs, 0, $node_count );
			if ( $node_count > 5000 ) {
				break;
			}
		}

		return array_values( array_filter( $tree ) );
	}

	/**
	 * Build related zips for a group.
	 *
	 * @param array $group Group data.
	 * @param array $roots Root map.
	 * @param int   $now   Current timestamp.
	 * @return array<int, array<string,mixed>>
	 */
	private function build_group_related_zips( $group, $roots, $now ) {
		$items = array();
		foreach ( (array) $group['zip_candidates'] as $cand ) {
			$root_id  = isset( $cand['root_id'] ) ? (string) $cand['root_id'] : '';
			$rel_path = isset( $cand['rel_path'] ) ? (string) $cand['rel_path'] : '';
			if ( '' === $root_id || '' === $rel_path ) {
				continue;
			}
			if ( ! isset( $roots[ $root_id ] ) ) {
				continue;
			}

			$root_path = $roots[ $root_id ]['path'];
			$abs       = $this->resolve_under_root( $root_path, $rel_path );
			if ( is_wp_error( $abs ) ) {
				continue;
			}
			if ( ! file_exists( $abs ) ) {
				continue;
			}
			if ( 'zip' !== strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) ) ) {
				continue;
			}

			$mtime = (int) filemtime( $abs );
			$size  = (int) filesize( $abs );
			$validation = $this->validate_zip_file( $abs );
			$is_collapsed_ephemeral = $this->is_collapsed_ephemeral_zip( wp_basename( (string) $rel_path ) );

			$items[] = array(
				'root_id'        => $root_id,
				'rel_path'       => $rel_path,
				'filename'       => wp_basename( $rel_path ),
				'size_bytes'     => $size,
				'size_human'     => $this->helper->format_bytes( $size ),
				'mtime'          => $mtime,
				'age_human'      => $this->format_age( $mtime, $now ),
				'is_valid_zip'   => $validation['is_valid'],
				'zip_error'      => $validation['error'],
				'deletable'      => ( false === $validation['is_valid'] || $is_collapsed_ephemeral ),
			);
		}

		// Dedup by root+rel.
		$dedup = array();
		$out = array();
		foreach ( $items as $item ) {
			$key = $item['root_id'] . '|' . $item['rel_path'];
			if ( isset( $dedup[ $key ] ) ) {
				continue;
			}
			$dedup[ $key ] = true;
			$out[] = $item;
		}

		return $out;
	}

	/**
	 * Recursively build a node for a file/directory.
	 *
	 * @param string $root_id    Root id.
	 * @param string $root_path  Root path.
	 * @param string $rel_path   Relative path.
	 * @param string $abs_path   Absolute path.
	 * @param int    $depth      Depth.
	 * @param int    $node_count Node counter (by reference).
	 * @return array<string,mixed>
	 */
	private function build_node_recursive( $root_id, $root_path, $rel_path, $abs_path, $depth, &$node_count ) {
		$node_count++;

		$is_dir = is_dir( $abs_path );
		$mtime  = file_exists( $abs_path ) ? (int) filemtime( $abs_path ) : 0;
		$size   = $is_dir ? $this->get_directory_size( $abs_path ) : ( file_exists( $abs_path ) ? (int) filesize( $abs_path ) : 0 );

		$node = array(
			'root_id'     => $root_id,
			'rel_path'    => $rel_path,
			'name'        => wp_basename( $rel_path ),
			'type'        => $is_dir ? 'dir' : 'file',
			'size_bytes'  => $size,
			'size_human'  => $this->helper->format_bytes( $size ),
			'mtime'       => $mtime,
			'age_human'   => $this->format_age( $mtime, time() ),
			'deletable'   => true,
			'children'    => array(),
		);

		if ( $is_dir && $depth < 20 && $node_count < 5000 ) {
			try {
				$it = new DirectoryIterator( $abs_path );
				foreach ( $it as $child ) {
					if ( $child->isDot() ) {
						continue;
					}
					$child_name = $child->getFilename();

					// Never scan or show asenha-storage-* directories (storage site archives).
					if ( $child->isDir() && 0 === strpos( $child_name, 'asenha-storage-' ) ) {
						continue;
					}

					// Skip protection files in progress dirs.
					if ( $child->isFile() && in_array( $child_name, array( 'index.php', '.index.html' ), true ) ) {
						continue;
					}

					$child_rel = ltrim( $rel_path . '/' . $child_name, '/' );
					$child_abs = $child->getPathname();

					// Exclude .zip archives from tree.
					if ( $child->isFile() && 'zip' === strtolower( pathinfo( $child_name, PATHINFO_EXTENSION ) ) ) {
						continue;
					}

					$node['children'][] = $this->build_node_recursive( $root_id, $root_path, $child_rel, $child_abs, $depth + 1, $node_count );
					if ( $node_count >= 5000 ) {
						break;
					}
				}
			} catch ( Exception $e ) {
				// Best-effort only.
			}
		}

		return $node;
	}

	/**
	 * Accumulate tree stats recursively.
	 *
	 * @param array $tree Tree nodes.
	 * @param array $stats Stats array by reference.
	 * @return void
	 */
	private function accumulate_tree_stats( $tree, &$stats ) {
		foreach ( (array) $tree as $node ) {
			$stats['artifact_count']++;
			$stats['artifact_bytes'] += isset( $node['size_bytes'] ) ? (int) $node['size_bytes'] : 0;
			if ( ! empty( $node['children'] ) ) {
				$this->accumulate_tree_stats( $node['children'], $stats );
			}
		}
	}

	/**
	 * Resolve a relative path under a root and validate it stays within the root.
	 *
	 * @param string $root     Absolute root path.
	 * @param string $rel_path Relative path.
	 * @return string|WP_Error Absolute path or WP_Error.
	 */
	private function resolve_under_root( $root, $rel_path ) {
		$root = wp_normalize_path( untrailingslashit( (string) $root ) );
		$rel_path = ltrim( (string) $rel_path, '/' );

		$abs = wp_normalize_path( $root . '/' . $rel_path );
		$root_real = realpath( $root );
		$abs_real  = realpath( $abs );

		if ( false === $root_real ) {
			return new WP_Error( 'asenha_cleanup_invalid_root', __( 'Invalid root path.', 'admin-site-enhancements' ) );
		}

		// If target doesn't exist yet (e.g. deleted between scan and request), fall back to prefix check.
		if ( false === $abs_real ) {
			$root_real_norm = rtrim( str_replace( '\\', '/', (string) $root_real ), '/' );
			$abs_norm       = rtrim( str_replace( '\\', '/', (string) $abs ), '/' );
			if ( 0 !== strpos( $abs_norm, $root_real_norm . '/' ) && $abs_norm !== $root_real_norm ) {
				return new WP_Error( 'asenha_cleanup_outside_root', __( 'Invalid path.', 'admin-site-enhancements' ) );
			}
			return $abs;
		}

		$root_real_norm = rtrim( str_replace( '\\', '/', (string) $root_real ), '/' );
		$abs_real_norm  = rtrim( str_replace( '\\', '/', (string) $abs_real ), '/' );

		if ( 0 !== strpos( $abs_real_norm, $root_real_norm . '/' ) && $abs_real_norm !== $root_real_norm ) {
			return new WP_Error( 'asenha_cleanup_outside_root', __( 'Invalid path.', 'admin-site-enhancements' ) );
		}

		return $abs_real;
	}

	/**
	 * Get backup directories: current + all wp-content/asenha-backups-*.
	 *
	 * @return array<int, string>
	 */
	private function get_backup_directories() {
		$dirs = array();

		$current = (string) $this->helper->get_backup_directory();
		$current = wp_normalize_path( untrailingslashit( $current ) );
		if ( ! empty( $current ) && is_dir( $current ) ) {
			$dirs[] = $current;
		}

		$prefix  = (string) $this->helper->get_backup_dir_prefix();
		$pattern = WP_CONTENT_DIR . '/' . $prefix . '*';
		$matches = glob( $pattern, GLOB_ONLYDIR );

		if ( ! is_array( $matches ) ) {
			$matches = array();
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
					$matches[] = $entry->getPathname();
				}
			} catch ( Exception $e ) {
				$matches = array();
			}
		}

		foreach ( $matches as $dir ) {
			if ( is_string( $dir ) && is_dir( $dir ) ) {
				$dirs[] = wp_normalize_path( untrailingslashit( $dir ) );
			}
		}

		$dirs = array_values( array_unique( array_filter( $dirs ) ) );
		sort( $dirs );

		return $dirs;
	}

	/**
	 * Build root id from path.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private function root_id_from_path( $path ) {
		$path = wp_normalize_path( untrailingslashit( (string) $path ) );
		return md5( strtolower( $path ) );
	}

	/**
	 * Match a directory entry name to an operation group artifact.
	 *
	 * @param string $name   Filename/dirname.
	 * @param bool   $is_dir Whether this entry is a directory.
	 * @return array{group_key:string,op_type:string,op_id:string}|null
	 */
	private function match_operation_artifact_name( $name, $is_dir ) {
		$name = (string) $name;

		if ( $is_dir ) {
			if ( 1 === preg_match( '/^temp_(.+)$/', $name, $m ) ) {
				return array(
					'group_key' => 'op:' . (string) $m[1],
					'op_type'   => 'backup',
					'op_id'     => (string) $m[1],
				);
			}
			if ( 1 === preg_match( '/^migrate_(.+)$/', $name, $m ) ) {
				return array(
					'group_key' => 'op:' . (string) $m[1],
					'op_type'   => 'migration',
					'op_id'     => (string) $m[1],
				);
			}
			if ( 1 === preg_match( '/^restore_(.+)$/', $name, $m ) ) {
				return array(
					'group_key' => 'op:' . (string) $m[1],
					'op_type'   => 'restore',
					'op_id'     => (string) $m[1],
				);
			}
			return null;
		}

		if ( 1 === preg_match( '/^backup_state_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'backup',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^backup_lock_(.+)\.lock$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'backup',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^wp-content-snapshot(?:_|-)(.+)\.jsonl$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'backup',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^restore_state_(.+)\.json$/', $name, $m ) ) {
			// Provisional type; refined later (restore/migration/transfer may reuse restore state naming).
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'restore',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^restore_lock_(.+)\.lock$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'restore',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^restore_db_runner_lock_(.+)\.lock$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'restore',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^migration_lock_(.+)\.lock$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'migration',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^migration_db_runner_lock_(.+)\.lock$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'migration',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^transfer_send_session_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'transfer',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^transfer_lock_(.+)\.lock$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'transfer',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^transfer_session_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'transfer',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^upload_state_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'upload',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^import_url_state_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'import_url',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^storage_receive_state_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'storage_receive',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^sync_state_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'sync',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^source[a-z0-9_-]*_debug_sync_([A-Za-z0-9_-]+)_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}(?:_[0-9]+)?\.log$/i', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'sync',
				'op_id'     => (string) $m[1],
			);
		}

		if ( 1 === preg_match( '/^source[a-z0-9_-]*_debug_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}(?:_[0-9]+)?\.log$/i', $name ) ) {
			return array(
				'group_key' => 'op:sync-debug-log',
				'op_type'   => 'sync',
				'op_id'     => 'sync-debug-log',
			);
		}

		if ( 1 === preg_match( '/^temp_storage_receive_(.+)\.part$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'storage_receive',
				'op_id'     => (string) $m[1],
			);
		}
		if ( 1 === preg_match( '/^operation_secret_(.+)\.json$/', $name, $m ) ) {
			return array(
				'group_key' => 'op:' . (string) $m[1],
				'op_type'   => 'operation_secret',
				'op_id'     => (string) $m[1],
			);
		}

		return null;
	}

	/**
	 * Determine whether a filename is a wp-content snapshot sidecar index.
	 *
	 * @param string $filename Filename basename.
	 * @return bool
	 */
	private function is_snapshot_jsonl_file( $filename ) {
		return (bool) preg_match( '/^wp-content-snapshot(?:_|-).+\.jsonl$/', (string) $filename );
	}

	/**
	 * Extract operation ID from an operation secret file basename.
	 *
	 * @param string $filename Filename basename.
	 * @return string Operation ID or empty string.
	 */
	private function extract_operation_secret_id_from_filename( $filename ) {
		$filename = (string) $filename;
		if ( 1 !== preg_match( '/^operation_secret_(.+)\.json$/', $filename, $m ) ) {
			return '';
		}

		return sanitize_text_field( (string) $m[1] );
	}

	/**
	 * Build a map of operation IDs whose operation secrets are still in-use.
	 *
	 * A secret is considered in-use when its backup entry still has at least one
	 * recorded location in the archives index.
	 *
	 * @return array<string,bool> Map keyed by backup/operation ID.
	 */
	private function get_in_use_operation_secret_ids() {
		$in_use = array();
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return $in_use;
		}

		$index = new ASENHA_Site_Backup_Archives_Index();
		if ( method_exists( $index, 'reconcile_local_from_filesystem' ) ) {
			// Best-effort local reconcile so index metadata reflects current local backups.
			$index->reconcile_local_from_filesystem( $this->helper );
		}

		$backups = $index->get_backups();
		if ( ! is_array( $backups ) ) {
			return $in_use;
		}

		foreach ( $backups as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
			$has_locations = false;
			foreach ( $locations as $location_id => $present ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' !== $location_id && ! empty( $present ) ) {
					$has_locations = true;
					break;
				}
			}
			if ( ! $has_locations ) {
				continue;
			}

			$backup_id = isset( $entry['backup_id'] ) ? sanitize_text_field( (string) $entry['backup_id'] ) : '';
			if ( '' === $backup_id ) {
				continue;
			}

			$in_use[ $backup_id ] = true;
		}

		return $in_use;
	}

	/**
	 * Build a map of snapshot sidecars that are still in-use by backups in the archives index.
	 *
	 * A snapshot is considered in-use when:
	 * - the backup still has at least one recorded location, and
	 * - either `wp_content_snapshot` is set, or it can be inferred from `backup_id`
	 *   and found on disk.
	 *
	 * @param array<int,string> $backup_dirs Candidate backup directories.
	 * @return array<string,bool> Map keyed by snapshot basename.
	 */
	private function get_in_use_snapshot_basenames( $backup_dirs = array() ) {
		$in_use = array();
		if ( ! class_exists( 'ASENHA_Site_Backup_Archives_Index' ) ) {
			return $in_use;
		}
		$backup_dirs = is_array( $backup_dirs ) ? $backup_dirs : array();

		$index = new ASENHA_Site_Backup_Archives_Index();
		if ( method_exists( $index, 'reconcile_local_from_filesystem' ) ) {
			// Best-effort local reconcile so index metadata reflects current local backups.
			$index->reconcile_local_from_filesystem( $this->helper );
		}

		$backups = $index->get_backups();
		if ( ! is_array( $backups ) ) {
			return $in_use;
		}

		foreach ( $backups as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
			$has_locations = false;
			foreach ( $locations as $location_id => $present ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' !== $location_id && ! empty( $present ) ) {
					$has_locations = true;
					break;
				}
			}
			if ( ! $has_locations ) {
				continue;
			}

			$snapshot_basename = '';
			if ( ! empty( $entry['wp_content_snapshot'] ) && is_string( $entry['wp_content_snapshot'] ) ) {
				$snapshot_basename = $this->helper->sanitize_backup_filename_basename( (string) $entry['wp_content_snapshot'] );
			}
			if ( '' === $snapshot_basename ) {
				$snapshot_basename = $this->infer_existing_snapshot_basename_from_backup_id( $entry, $backup_dirs );
			}
			if ( '' === $snapshot_basename || ! $this->is_snapshot_jsonl_file( $snapshot_basename ) ) {
				continue;
			}

			$in_use[ $snapshot_basename ] = true;
		}

		return $in_use;
	}

	/**
	 * Infer an existing snapshot sidecar basename from a backup index entry.
	 *
	 * @param array             $entry       Backup index entry.
	 * @param array<int,string> $backup_dirs Candidate backup directories.
	 * @return string Snapshot basename or empty string.
	 */
	private function infer_existing_snapshot_basename_from_backup_id( $entry, $backup_dirs = array() ) {
		$entry = is_array( $entry ) ? $entry : array();
		$backup_dirs = is_array( $backup_dirs ) ? $backup_dirs : array();
		if ( empty( $backup_dirs ) ) {
			$backup_dirs = $this->get_backup_directories();
		}

		$backup_id = isset( $entry['backup_id'] ) ? sanitize_text_field( (string) $entry['backup_id'] ) : '';
		if ( '' === $backup_id ) {
			return '';
		}

		$candidates = array(
			'wp-content-snapshot_' . $backup_id . '.jsonl',
			'wp-content-snapshot-' . $backup_id . '.jsonl',
		);

		foreach ( $backup_dirs as $backup_dir ) {
			$backup_dir = is_string( $backup_dir ) ? wp_normalize_path( untrailingslashit( $backup_dir ) ) : '';
			if ( '' === $backup_dir || ! is_dir( $backup_dir ) ) {
				continue;
			}

			foreach ( $candidates as $candidate ) {
				$candidate = $this->helper->sanitize_backup_filename_basename( (string) $candidate );
				if ( '' === $candidate ) {
					continue;
				}

				$snapshot_path = trailingslashit( $backup_dir ) . $candidate;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				if ( file_exists( $snapshot_path ) ) {
					return $candidate;
				}
			}
		}

		return '';
	}

	/**
	 * Refine operation type for a group with precedence.
	 *
	 * @param string $current_type Provisional type.
	 * @param array  $items        Group items.
	 * @param array  $state_files  State files.
	 * @return string
	 */
	private function refine_operation_type( $current_type, $items, $state_files ) {
		$names = array();
		foreach ( (array) $items as $item ) {
			if ( ! empty( $item['rel_path'] ) ) {
				$names[] = wp_basename( (string) $item['rel_path'] );
			}
		}

		// Transfer has highest precedence.
		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'transfer_session_' ) || 0 === strpos( $n, 'transfer_send_session_' ) || 0 === strpos( $n, 'transfer_lock_' ) ) {
				return 'transfer';
			}
		}
		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'import_url_state_' ) ) {
				return 'import_url';
			}
		}
		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'storage_receive_state_' ) || 0 === strpos( $n, 'temp_storage_receive_' ) ) {
				return 'storage_receive';
			}
		}
		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'upload_state_' ) ) {
				return 'upload';
			}
		}

		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'migration_lock_' ) || 0 === strpos( $n, 'migration_db_runner_lock_' ) || 0 === strpos( $n, 'migrate_' ) ) {
				return 'migration';
			}
		}
		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'restore_lock_' ) || 0 === strpos( $n, 'restore_db_runner_lock_' ) || 0 === strpos( $n, 'restore_' ) ) {
				return 'restore';
			}
		}
		foreach ( $names as $n ) {
			if ( 0 === strpos( $n, 'backup_state_' ) || 0 === strpos( $n, 'backup_lock_' ) || 0 === strpos( $n, 'temp_' ) ) {
				return 'backup';
			}
		}

		return (string) $current_type;
	}

	/**
	 * Determine if file is a JSON state file we should parse for zip linkage.
	 *
	 * @param string $filename Basename.
	 * @return bool
	 */
	private function is_json_state_file( $filename ) {
		return (bool) preg_match( '/^(backup_state|restore_state|upload_state|import_url_state|storage_receive_state|sync_state|transfer_session|transfer_send_session)_.+\.json$/', (string) $filename );
	}

	/**
	 * Extract DB runner filename reference from a JSON state file.
	 *
	 * Both migration and restore persist `db_runner_filename` into their state files:
	 * - migration: `class-site-backup-migrate.php`
	 * - restore: `class-site-backup-restore.php`
	 *
	 * @param string $abs_path Absolute state file path.
	 * @return string Runner filename (basename) or empty string if none/invalid.
	 */
	private function extract_db_runner_filename_from_state_file( $abs_path ) {
		$abs_path = (string) $abs_path;
		if ( empty( $abs_path ) || ! file_exists( $abs_path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $abs_path );
		if ( false === $content || '' === $content ) {
			return '';
		}

		$data = json_decode( (string) $content, true );
		if ( ! is_array( $data ) ) {
			return '';
		}

		$raw = '';
		if ( ! empty( $data['db_runner_filename'] ) && is_string( $data['db_runner_filename'] ) ) {
			$raw = (string) $data['db_runner_filename'];
		} elseif ( ! empty( $data['sqlite_runner_filename'] ) && is_string( $data['sqlite_runner_filename'] ) ) {
			$raw = (string) $data['sqlite_runner_filename'];
		}
		if ( '' === $raw ) {
			return '';
		}

		$filename = (string) $raw;
		if ( empty( $filename ) ) {
			return '';
		}

		// Only accept our runner filename patterns.
		if ( 1 === preg_match( '/^asenha-migration-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			return $filename;
		}
		if ( 1 === preg_match( '/^asenha-restore-db-runner-[A-Za-z0-9_-]+\.php$/', $filename ) ) {
			return $filename;
		}
		if ( 1 === preg_match( '/^asenha-emergency-sqlite-[A-Za-z0-9]+\.php$/', $filename ) ) {
			return $filename;
		}

		return '';
	}

	/**
	 * Extract zip filename references from a JSON state file.
	 *
	 * @param string $abs_path Absolute state file path.
	 * @return array<int, string>
	 */
	private function extract_zip_references_from_state_file( $abs_path ) {
		$abs_path = (string) $abs_path;
		if ( empty( $abs_path ) || ! file_exists( $abs_path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $abs_path );
		if ( false === $content || '' === $content ) {
			return array();
		}

		$data = json_decode( (string) $content, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		$keys = array(
			'filename',
			'package_filename',
			'archive_filename',
		);

		$out = array();
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$out[] = (string) $data[ $key ];
			}
		}

		// Some states may embed a filename under nested keys.
		if ( isset( $data['cleanup_paths'] ) && is_array( $data['cleanup_paths'] ) ) {
			foreach ( array( 'archive', 'zip', 'filename' ) as $nested_key ) {
				if ( isset( $data['cleanup_paths'][ $nested_key ] ) && is_string( $data['cleanup_paths'][ $nested_key ] ) ) {
					$out[] = (string) $data['cleanup_paths'][ $nested_key ];
				}
			}
		}

		return array_values( array_filter( array_unique( $out ) ) );
	}

	/**
	 * Extract part filename references from an upload JSON state file.
	 *
	 * @param string $abs_path Absolute state file path.
	 * @return array<int, string>
	 */
	private function extract_part_references_from_state_file( $abs_path ) {
		$abs_path = (string) $abs_path;
		if ( empty( $abs_path ) || ! file_exists( $abs_path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $abs_path );
		if ( false === $content || '' === $content ) {
			return array();
		}

		$data = json_decode( (string) $content, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		$out = array();
		foreach ( array( 'filename', 'final_filename' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$fn = $this->helper->sanitize_backup_filename_basename( (string) $data[ $key ] );
				if ( '' !== $fn ) {
					$out[] = $fn . '.part';
					$out[] = $fn . '.zip.part';
				}
			}
		}

		return array_values( array_filter( array_unique( $out ) ) );
	}

	/**
	 * Extract multipart split part filenames from a backup JSON state file.
	 *
	 * This is used to surface large `.partNNN` files left behind when a backup was
	 * splitting into multi-part archives but did not complete (so there is no `.parts.json`).
	 *
	 * @since 8.7.0
	 *
	 * @param string $abs_path Absolute state file path.
	 * @return array<int, string> Candidate part filenames.
	 */
	private function extract_multipart_part_references_from_state_file( $abs_path ) {
		$abs_path = (string) $abs_path;
		if ( empty( $abs_path ) || ! file_exists( $abs_path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $abs_path );
		if ( false === $content || '' === $content ) {
			return array();
		}

		$data = json_decode( (string) $content, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		// Only consider in-progress multipart splitting states.
		$multipart_status = isset( $data['multipart_status'] ) ? (string) $data['multipart_status'] : '';
		if ( 'splitting' !== $multipart_status ) {
			return array();
		}

		$zip_filename = isset( $data['filename'] ) && is_string( $data['filename'] ) ? $this->helper->sanitize_backup_filename_basename( (string) $data['filename'] ) : '';
		$part_bytes   = isset( $data['multipart_part_bytes'] ) ? (int) $data['multipart_part_bytes'] : 0;
		$split_offset = isset( $data['multipart_split_offset'] ) ? (int) $data['multipart_split_offset'] : 0;

		if ( empty( $zip_filename ) || $part_bytes <= 0 ) {
			return array();
		}

		// Cap parts to avoid pathological loops on corrupted state.
		$parts_seen = (int) floor( max( 0, $split_offset ) / max( 1, $part_bytes ) ) + 1;
		$parts_seen = max( 1, min( 5000, $parts_seen ) );

		$out = array();
		for ( $i = 1; $i <= $parts_seen; $i++ ) {
			$out[] = $zip_filename . '.part' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT );
		}

		return array_values( array_filter( array_unique( $out ) ) );
	}

	/**
	 * Scan WordPress root (ABSPATH) for ASE DB runner scripts.
	 *
	 * This intentionally does not recurse and only considers strict filename patterns.
	 *
	 * @return array<int, array<string,mixed>> List of file nodes.
	 */
	private function scan_db_runner_scripts() {
		$wp_root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		if ( empty( $wp_root ) || ! is_dir( $wp_root ) ) {
			return array();
		}

		$root_id = $this->root_id_from_path( $wp_root );
		$scanned = $this->helper->scan_abspath_db_runner_scripts();
		$nodes   = array();

		foreach ( $scanned as $runner ) {
			if ( ! is_array( $runner ) || empty( $runner['filename'] ) ) {
				continue;
			}

			$nodes[] = array(
				'root_id'  => $root_id,
				'rel_path' => (string) $runner['filename'],
				'abs_path' => isset( $runner['abs_path'] ) ? (string) $runner['abs_path'] : '',
				'is_dir'   => false,
				'mtime'    => isset( $runner['mtime'] ) ? (int) $runner['mtime'] : 0,
			);
		}

		return $nodes;
	}

	/**
	 * Determine if a file is a part file.
	 *
	 * @param string $filename Filename.
	 * @return bool
	 */
	private function is_part_file( $filename ) {
		$filename = (string) $filename;
		return ( '.part' === substr( $filename, -5 ) ) || ( '.zip.part' === substr( $filename, -9 ) );
	}

	/**
	 * Determine whether a zip basename is an ephemeral collapsed restore/migration archive.
	 *
	 * @param string $filename Zip basename.
	 * @return bool
	 */
	private function is_collapsed_ephemeral_zip( $filename ) {
		$filename = $this->helper->sanitize_backup_filename_basename( (string) $filename );
		if ( '' === $filename ) {
			return false;
		}

		if ( 1 === preg_match( '/^collapsed_restore_[A-Za-z0-9._-]+\.zip$/', $filename ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^collapsed_migration_[A-Za-z0-9._-]+\.zip$/', $filename ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Infer a zip filename from a part filename.
	 *
	 * @param string $part_filename Part file basename.
	 * @return string
	 */
	private function infer_zip_from_part_filename( $part_filename ) {
		$part_filename = (string) $part_filename;
		if ( '.zip.part' === substr( $part_filename, -9 ) ) {
			return substr( $part_filename, 0, -5 ); // Remove trailing ".part".
		}
		if ( '.part' === substr( $part_filename, -5 ) ) {
			$base = substr( $part_filename, 0, -5 );
			if ( 'zip' === strtolower( pathinfo( $base, PATHINFO_EXTENSION ) ) ) {
				return $base;
			}
		}
		return '';
	}

	/**
	 * Validate a zip file by attempting to open it.
	 *
	 * @param string $abs_path Absolute zip path.
	 * @return array{is_valid:bool|null,error:string}
	 */
	private function validate_zip_file( $abs_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return array(
				'is_valid' => null,
				'error'    => __( 'ZipArchive is not available.', 'admin-site-enhancements' ),
			);
		}
		if ( empty( $abs_path ) || ! file_exists( $abs_path ) ) {
			return array(
				'is_valid' => false,
				'error'    => __( 'File not found.', 'admin-site-enhancements' ),
			);
		}

		$zip = new ZipArchive();
		$result = $zip->open( $abs_path );
		if ( true === $result ) {
			$zip->close();
			return array(
				'is_valid' => true,
				'error'    => '',
			);
		}

		return array(
			'is_valid' => false,
			'error'    => is_int( $result ) ? (string) $result : __( 'Failed to open zip.', 'admin-site-enhancements' ),
		);
	}

	/**
	 * Format mtime as "x ago".
	 *
	 * @param int $mtime mtime.
	 * @param int $now   current time.
	 * @return string
	 */
	private function format_age( $mtime, $now ) {
		$mtime = (int) $mtime;
		$now   = (int) $now;
		if ( $mtime <= 0 ) {
			return '';
		}
		/* translators: %s: human-readable time difference, e.g. "2 hours" */
		return sprintf( __( '%s ago', 'admin-site-enhancements' ), human_time_diff( $mtime, $now ) );
	}

	/**
	 * Get directory size in bytes (best-effort).
	 *
	 * @param string $dir Absolute directory path.
	 * @return int
	 */
	private function get_directory_size( $dir ) {
		$dir = (string) $dir;
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$size = 0;
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS )
			);
			foreach ( $it as $file ) {
				if ( $file->isFile() ) {
					$size += (int) $file->getSize();
				}
			}
		} catch ( Exception $e ) {
			return 0;
		}

		return (int) $size;
	}
}

