<?php
/**
 * Site Backup Archives Index
 *
 * Bookkeeping index used to track which backup archives exist in which locations,
 * without scanning remote locations.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Archives_Index
 */
class ASENHA_Site_Backup_Archives_Index {

	/**
	 * Option key used by ASE for "extra" settings.
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Helper instance for safe filename sanitization (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @var ASENHA_Site_Backup_Helper|null
	 */
	private $helper = null;

	/**
	 * Index schema version.
	 *
	 * @var int
	 */
	private $version = 2;

	/**
	 * Reserved local location ID.
	 *
	 * @var string
	 */
	private $local_location_id = 'local';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->option_key = ASENHA_SLUG_U . '_extra';
		if ( class_exists( 'ASENHA_Site_Backup_Helper' ) ) {
			$this->helper = new ASENHA_Site_Backup_Helper();
		}
	}

	/**
	 * Sanitize a backup filename (basename only) without mutating dot segments.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Raw filename.
	 * @return string Sanitized basename or empty string.
	 */
	private function sanitize_backup_basename( $filename ) {
		$filename = (string) $filename;

		if ( $this->helper instanceof ASENHA_Site_Backup_Helper ) {
			return $this->helper->sanitize_backup_filename_basename( $filename );
		}

		// Fallback: approximate the helper's allowlist behavior.
		$filename = sanitize_text_field( (string) $filename );
		$filename = wp_basename( $filename );
		$filename = (string) $filename;

		if ( '' === $filename ) {
			return '';
		}
		if ( false !== strpos( $filename, '..' ) ) {
			return '';
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $filename ) ) {
			return '';
		}

		return $filename;
	}

	/**
	 * Sanitize allowlisted metadata fields for archives index entries.
	 *
	 * @since 8.7.0
	 *
	 * @param array $raw_meta Raw metadata (manifest/meta/file row).
	 * @return array Sanitized allowlisted metadata.
	 */
	private function sanitize_index_meta_allowlist( $raw_meta ) {
		$raw_meta = is_array( $raw_meta ) ? $raw_meta : array();
		$meta     = array();

		if ( isset( $raw_meta['backup_method'] ) ) {
			$backup_method = sanitize_key( (string) $raw_meta['backup_method'] );
			if ( in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
				$meta['backup_method'] = $backup_method;
			}
		}

		if ( isset( $raw_meta['chain_id'] ) ) {
			$chain_id = sanitize_text_field( (string) $raw_meta['chain_id'] );
			if ( '' !== $chain_id ) {
				$meta['chain_id'] = $chain_id;
			}
		}

		if ( isset( $raw_meta['base_filename'] ) ) {
			$base_filename = $this->sanitize_backup_basename( (string) $raw_meta['base_filename'] );
			if ( '' !== $base_filename ) {
				$meta['base_filename'] = $base_filename;
			}
		}

		if ( isset( $raw_meta['parent_filename'] ) ) {
			$parent_filename = $this->sanitize_backup_basename( (string) $raw_meta['parent_filename'] );
			if ( '' !== $parent_filename ) {
				$meta['parent_filename'] = $parent_filename;
			}
		}

		if ( array_key_exists( 'sequence', $raw_meta ) ) {
			$meta['sequence'] = max( 0, (int) $raw_meta['sequence'] );
		}

		if ( isset( $raw_meta['template_id'] ) ) {
			$template_id = sanitize_text_field( (string) $raw_meta['template_id'] );
			if ( '' !== $template_id ) {
				$meta['template_id'] = $template_id;
			}
		}

		if ( isset( $raw_meta['policy_id'] ) ) {
			$policy_id = sanitize_text_field( (string) $raw_meta['policy_id'] );
			if ( '' !== $policy_id ) {
				$meta['policy_id'] = $policy_id;
			}
		}

		if ( isset( $raw_meta['policy_title'] ) ) {
			$policy_title = sanitize_text_field( (string) $raw_meta['policy_title'] );
			if ( '' !== $policy_title ) {
				$meta['policy_title'] = $policy_title;
			}
		}

		if ( isset( $raw_meta['template_scope_hash'] ) ) {
			$template_scope_hash = sanitize_text_field( (string) $raw_meta['template_scope_hash'] );
			if ( '' !== $template_scope_hash ) {
				$meta['template_scope_hash'] = $template_scope_hash;
			}
		}

		if ( isset( $raw_meta['backup_id'] ) ) {
			$backup_id = sanitize_text_field( (string) $raw_meta['backup_id'] );
			if ( '' !== $backup_id ) {
				$meta['backup_id'] = $backup_id;
			}
		}

		if ( isset( $raw_meta['wp_content_snapshot'] ) ) {
			$wp_content_snapshot = $this->sanitize_backup_basename( (string) $raw_meta['wp_content_snapshot'] );
			if ( '' !== $wp_content_snapshot ) {
				$meta['wp_content_snapshot'] = $wp_content_snapshot;
			}
		}

		if ( array_key_exists( 'archive_encryption_enabled', $raw_meta ) ) {
			$meta['archive_encryption_enabled'] = ! empty( $raw_meta['archive_encryption_enabled'] );
		}

		if ( isset( $raw_meta['archive_encryption_algo'] ) ) {
			$archive_encryption_algo = sanitize_key( (string) $raw_meta['archive_encryption_algo'] );
			if ( '' !== $archive_encryption_algo ) {
				$meta['archive_encryption_algo'] = $archive_encryption_algo;
			}
		}

		if ( array_key_exists( 'archive_passphrase_required', $raw_meta ) ) {
			$meta['archive_passphrase_required'] = ! empty( $raw_meta['archive_passphrase_required'] );
		}

		if ( ! empty( $meta['archive_encryption_enabled'] ) && ! array_key_exists( 'archive_passphrase_required', $meta ) ) {
			$meta['archive_passphrase_required'] = true;
		}

		if ( array_key_exists( 'note', $raw_meta ) ) {
			$meta['note'] = $this->normalize_backup_note_for_storage( (string) $raw_meta['note'] );
		}

		return $meta;
	}

	/**
	 * Whether a backup note string contains displayable content.
	 *
	 * @since 8.7.0
	 *
	 * @param string $note Note HTML.
	 * @return bool
	 */
	public function backup_note_is_nonempty( $note ) {
		return '' !== trim( wp_strip_all_tags( (string) $note ) );
	}

	/**
	 * Normalize note HTML for storage (sanitize + ensure block markup for plain text).
	 *
	 * @since 8.7.0
	 *
	 * @param string $note Raw note content.
	 * @return string Sanitized note HTML.
	 */
	public function normalize_backup_note_for_storage( $note ) {
		$note = wp_kses_post( (string) $note );
		if ( ! $this->backup_note_is_nonempty( $note ) ) {
			return '';
		}

		if ( ! preg_match( '/<(p|div|ul|ol|li|h[1-6]|blockquote|table)\b/i', $note ) ) {
			$note = wpautop( $note );
		}

		return $note;
	}

	/**
	 * Format note for read-only display in archive lists.
	 *
	 * @since 8.7.0
	 *
	 * @param string $note Raw or stored note content.
	 * @return string Sanitized note HTML for display.
	 */
	public function format_backup_note_for_display( $note ) {
		return $this->normalize_backup_note_for_storage( $note );
	}

	/**
	 * Get the note stored on a baseline backup index entry.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Baseline filename.
	 * @return string Note HTML or empty string.
	 */
	public function get_backup_note( $filename ) {
		$filename = $this->sanitize_backup_basename( (string) $filename );
		if ( '' === $filename ) {
			return '';
		}

		$backups = $this->get_backups();
		if ( empty( $backups[ $filename ] ) || ! is_array( $backups[ $filename ] ) ) {
			return '';
		}

		return isset( $backups[ $filename ]['note'] ) ? (string) $backups[ $filename ]['note'] : '';
	}

	/**
	 * Resolve the per-chain note for an archive row (baseline or incremental).
	 *
	 * @since 8.7.0
	 *
	 * @param array $file_row Archive row.
	 * @return string Note HTML or empty string.
	 */
	public function resolve_chain_note( $file_row ) {
		$file_row = is_array( $file_row ) ? $file_row : array();
		$baseline = isset( $file_row['filename'] ) ? $this->sanitize_backup_basename( (string) $file_row['filename'] ) : '';
		$method   = isset( $file_row['backup_method'] ) ? sanitize_key( (string) $file_row['backup_method'] ) : '';

		if ( 'incremental' === $method && ! empty( $file_row['base_filename'] ) ) {
			$baseline = $this->sanitize_backup_basename( (string) $file_row['base_filename'] );
		}

		if ( '' === $baseline ) {
			return '';
		}

		return $this->get_backup_note( $baseline );
	}

	/**
	 * Resolve the baseline filename that owns a chain note.
	 *
	 * @since 8.7.0
	 *
	 * @param array $file_row Archive row.
	 * @return string Baseline filename or empty string.
	 */
	public function resolve_chain_note_baseline_filename( $file_row ) {
		$file_row = is_array( $file_row ) ? $file_row : array();
		$baseline = isset( $file_row['filename'] ) ? $this->sanitize_backup_basename( (string) $file_row['filename'] ) : '';
		$method   = isset( $file_row['backup_method'] ) ? sanitize_key( (string) $file_row['backup_method'] ) : '';

		if ( 'incremental' === $method && ! empty( $file_row['base_filename'] ) ) {
			$baseline = $this->sanitize_backup_basename( (string) $file_row['base_filename'] );
		}

		return $baseline;
	}

	/**
	 * Update or clear the note on a baseline backup index entry.
	 *
	 * @since 8.7.0
	 *
	 * @param string $baseline_filename Baseline archive filename.
	 * @param string $note              Note HTML (empty clears).
	 * @return bool True when saved.
	 */
	public function update_backup_note( $baseline_filename, $note ) {
		$baseline_filename = $this->sanitize_backup_basename( (string) $baseline_filename );
		if ( '' === $baseline_filename ) {
			return false;
		}

		$note  = $this->normalize_backup_note_for_storage( $note );
		$index = $this->get_index();
		$entry = ( isset( $index['by_backup'][ $baseline_filename ] ) && is_array( $index['by_backup'][ $baseline_filename ] ) )
			? $index['by_backup'][ $baseline_filename ]
			: array();

		if ( empty( $entry ) ) {
			if ( ! ( $this->helper instanceof ASENHA_Site_Backup_Helper ) ) {
				return false;
			}

			$backup_dir = (string) $this->helper->get_backup_directory();
			$path       = trailingslashit( $backup_dir ) . $baseline_filename;
			if ( ! file_exists( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				return false;
			}

			$size_bytes = (int) filesize( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_filesize
			$created_at = (int) filemtime( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filemtime
			$index      = $this->record_backup_present(
				$index,
				$this->local_location_id,
				$baseline_filename,
				$size_bytes,
				$created_at,
				array( $baseline_filename ),
				array(),
				array( 'note' => $note )
			);
			$this->save_index( $index );
			return true;
		}

		$entry['note'] = $note;
		$index['by_backup'][ $baseline_filename ] = array_merge( $entry, $this->sanitize_index_meta_allowlist( array( 'note' => $note ) ) );
		$index = $this->sanitize_index_for_storage( $index );
		$this->save_index( $index );

		return true;
	}

	/**
	 * Infer an existing wp-content snapshot sidecar basename from an index entry.
	 *
	 * Uses `backup_id` and validates that the inferred sidecar exists in the backup directory.
	 *
	 * @since 8.7.0
	 *
	 * @param array                     $entry  Index entry.
	 * @param ASENHA_Site_Backup_Helper $helper Optional helper override.
	 * @return string Snapshot basename or empty string when unavailable.
	 */
	private function infer_existing_wp_content_snapshot_basename_from_entry( $entry, $helper = null ) {
		$entry = is_array( $entry ) ? $entry : array();

		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			$helper = $this->helper;
		}
		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			return '';
		}

		$backup_id = isset( $entry['backup_id'] ) ? sanitize_text_field( (string) $entry['backup_id'] ) : '';
		if ( '' === $backup_id ) {
			return '';
		}

		$backup_dir = (string) $helper->get_backup_directory();
		if ( '' === $backup_dir || ! is_dir( $backup_dir ) ) {
			return '';
		}

		$candidates = array(
			'wp-content-snapshot_' . $backup_id . '.jsonl',
			'wp-content-snapshot-' . $backup_id . '.jsonl',
		);

		foreach ( $candidates as $candidate ) {
			$candidate = $this->sanitize_backup_basename( (string) $candidate );
			if ( '' === $candidate ) {
				continue;
			}

			$snapshot_path = trailingslashit( $backup_dir ) . $candidate;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			if ( file_exists( $snapshot_path ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Probe index metadata for a local backup artifact.
	 *
	 * For ZIP archives, this reads manifest.json. For multipart metadata files,
	 * this reads the *.parts.json file.
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Helper $helper Helper.
	 * @param string                    $filename Backup filename.
	 * @param array                     $file_row Optional file row from get_backup_files().
	 * @return array Sanitized metadata.
	 */
	private function get_local_artifact_index_meta( $helper, $filename, $file_row = array() ) {
		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			return array();
		}

		$filename = $this->sanitize_backup_basename( (string) $filename );
		if ( '' === $filename ) {
			return array();
		}

		$meta = $this->sanitize_index_meta_allowlist( $file_row );

		$backup_dir = (string) $helper->get_backup_directory();
		if ( '' === $backup_dir || ! is_dir( $backup_dir ) ) {
			return $meta;
		}

		$file_path = trailingslashit( $backup_dir ) . $filename;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		if ( ! file_exists( $file_path ) ) {
			return $meta;
		}

		$meta_suffix = '.parts.json';
		$is_multipart_meta = ( $meta_suffix === substr( $filename, -strlen( $meta_suffix ) ) );
		if ( $is_multipart_meta ) {
			if ( class_exists( 'ASENHA_Site_Backup_Multipart' ) ) {
				$multipart     = new ASENHA_Site_Backup_Multipart();
				$multipart_meta = $multipart->read_meta_file( $file_path );
				if ( is_array( $multipart_meta ) ) {
					$meta = array_merge( $meta, $this->sanitize_index_meta_allowlist( $multipart_meta ) );
				}
			}
		} elseif ( preg_match( '/\.zip$/i', $filename ) && class_exists( 'ASENHA_Site_Backup_Archive' ) ) {
			$archive  = new ASENHA_Site_Backup_Archive();
			$manifest = $archive->read_manifest( $file_path );
			if ( is_array( $manifest ) ) {
				$meta = array_merge( $meta, $this->sanitize_index_meta_allowlist( $manifest ) );
			}
		}

		$parsed = $helper->get_backup_type_from_filename( $filename );
		$is_incremental = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
		if ( empty( $meta['backup_method'] ) ) {
			$meta['backup_method'] = $is_incremental ? 'incremental' : 'baseline';
		}
		if ( 'baseline' === $meta['backup_method'] && empty( $meta['base_filename'] ) ) {
			$meta['base_filename'] = $filename;
		}

		return $this->sanitize_index_meta_allowlist( $meta );
	}

	/**
	 * Check whether a local index entry needs incremental metadata backfill.
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Helper $helper Helper.
	 * @param string                    $filename Backup filename.
	 * @param array                     $entry Index entry.
	 * @return bool
	 */
	private function should_backfill_incremental_meta( $helper, $filename, $entry ) {
		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			return false;
		}
		$filename = $this->sanitize_backup_basename( (string) $filename );
		$entry    = is_array( $entry ) ? $entry : array();
		if ( '' === $filename ) {
			return false;
		}

		$parsed = $helper->get_backup_type_from_filename( $filename );
		$is_incremental = is_array( $parsed ) && ! empty( $parsed['is_incremental'] );
		if ( ! $is_incremental ) {
			return false;
		}

		$base_filename = isset( $entry['base_filename'] ) ? $this->sanitize_backup_basename( (string) $entry['base_filename'] ) : '';
		$sequence      = isset( $entry['sequence'] ) ? (int) $entry['sequence'] : 0;
		$template_scope_hash = isset( $entry['template_scope_hash'] ) ? sanitize_text_field( (string) $entry['template_scope_hash'] ) : '';

		return ( '' === $base_filename || $sequence <= 0 || '' === $template_scope_hash );
	}

	/**
	 * Ensure the index exists and is seeded from local backup directory (best-effort).
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Helper $helper Helper.
	 * @return array Index.
	 */
	public function ensure_seeded_from_local( $helper ) {
		$index = $this->get_index();
		if ( ! empty( $index['seeded_local'] ) ) {
			return $index;
		}

		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			return $index;
		}

		$files = $helper->get_backup_files();
		if ( empty( $files ) || ! is_array( $files ) ) {
			$index['seeded_local'] = true;
			$this->save_index( $index );
			return $index;
		}

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
				continue;
			}
			// Only seed from backups created by this site (exclude imported backups).
			if ( isset( $file['source'] ) && 'imported' === (string) $file['source'] ) {
				continue;
			}

			$filename = $this->sanitize_backup_basename( (string) $file['filename'] );
			if ( '' === $filename ) {
				continue;
			}

			$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
			$modified = isset( $file['modified'] ) ? (int) $file['modified'] : 0;

			// Best-effort artifacts list: include the main file and any known parts.
			$artifacts = array( $filename );
			$multipart_parts = array();
			if ( ! empty( $file['is_multipart'] ) && ! empty( $file['multipart_parts'] ) && is_array( $file['multipart_parts'] ) ) {
				foreach ( $file['multipart_parts'] as $p ) {
					if ( ! is_array( $p ) || empty( $p['name'] ) ) {
						continue;
					}
					$pn = $this->sanitize_backup_basename( (string) $p['name'] );
					if ( '' !== $pn ) {
						$artifacts[] = $pn;
						$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
						$part_size  = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
						if ( $part_index > 0 ) {
							$multipart_parts[] = array(
								'index' => (int) $part_index,
								'name'  => $pn,
								'size'  => (int) $part_size,
							);
						}
					}
				}
			}
			$artifacts = array_values( array_unique( array_filter( $artifacts ) ) );
			$index_meta = $this->get_local_artifact_index_meta( $helper, $filename, $file );

			$index = $this->record_backup_present( $index, $this->local_location_id, $filename, $size, $modified, $artifacts, $multipart_parts, $index_meta );
		}

		$index['seeded_local'] = true;
		$this->save_index( $index );
		return $index;
	}

	/**
	 * Reconcile the local location state against the filesystem.
	 *
	 * This prunes stale local entries when archives were removed manually from disk,
	 * and refreshes/creates local entries for archives that exist on disk but are
	 * missing from the index.
	 *
	 * NOTE: This only scans the local backup directory; it does not scan remote locations.
	 *
	 * @since 8.7.0
	 *
	 * @param ASENHA_Site_Backup_Helper $helper Helper.
	 * @return array Updated index.
	 */
	public function reconcile_local_from_filesystem( $helper ) {
		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			return $this->get_index();
		}

		$files = $helper->get_backup_files();
		$files = is_array( $files ) ? $files : array();

		$present = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
				continue;
			}
			// Only reconcile backups created by this site.
			if ( isset( $file['source'] ) && 'imported' === (string) $file['source'] ) {
				continue;
			}

			$filename = $this->sanitize_backup_basename( (string) $file['filename'] );
			if ( '' === $filename ) {
				continue;
			}

			$size     = isset( $file['size'] ) ? max( 0, (int) $file['size'] ) : 0;
			$modified = isset( $file['modified'] ) ? (int) $file['modified'] : 0;
			if ( $modified <= 0 ) {
				$modified = time();
			}

			$artifacts = array( $filename );
			$multipart_parts = array();
			if ( ! empty( $file['is_multipart'] ) && ! empty( $file['multipart_parts'] ) && is_array( $file['multipart_parts'] ) ) {
				foreach ( $file['multipart_parts'] as $p ) {
					if ( ! is_array( $p ) || empty( $p['name'] ) ) {
						continue;
					}
					$pn = $this->sanitize_backup_basename( (string) $p['name'] );
					if ( '' !== $pn ) {
						$artifacts[] = $pn;
						$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
						$part_size  = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
						if ( $part_index > 0 ) {
							$multipart_parts[] = array(
								'index' => (int) $part_index,
								'name'  => $pn,
								'size'  => (int) $part_size,
							);
						}
					}
				}
			}
			$artifacts = array_values( array_unique( array_filter( $artifacts ) ) );

			$present[ $filename ] = array(
				'size'       => $size,
				'created_at' => $modified,
				'artifacts'  => $artifacts,
				'multipart_parts' => $multipart_parts,
				'file_row'   => $file,
			);
		}

		$index = $this->get_index();
		$by_backup = isset( $index['by_backup'] ) && is_array( $index['by_backup'] ) ? $index['by_backup'] : array();

		$changed = false;

		// Prune stale local entries and refresh metadata for present ones.
		foreach ( array_keys( $by_backup ) as $key ) {
			if ( ! isset( $index['by_backup'][ $key ] ) || ! is_array( $index['by_backup'][ $key ] ) ) {
				continue;
			}
			$entry = $index['by_backup'][ $key ];
			$filename = isset( $entry['filename'] ) ? $this->sanitize_backup_basename( (string) $entry['filename'] ) : $this->sanitize_backup_basename( (string) $key );
			if ( '' === $filename ) {
				continue;
			}

			$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
			$has_local = ! empty( $locations[ $this->local_location_id ] );

			if ( $has_local && ! isset( $present[ $filename ] ) ) {
				unset( $locations[ $this->local_location_id ] );
				$changed = true;

				if ( empty( $locations ) ) {
					unset( $index['by_backup'][ $key ] );
					continue;
				}

				$entry['locations'] = $locations;
				$index['by_backup'][ $key ] = $entry;
				continue;
			}

			if ( $has_local && isset( $present[ $filename ] ) ) {
				$entry['filename']   = $filename;
				$entry['size']       = (int) $present[ $filename ]['size'];
				$entry['created_at'] = (int) $present[ $filename ]['created_at'];
				$entry['artifacts']  = (array) $present[ $filename ]['artifacts'];
				$entry['multipart_parts'] = isset( $present[ $filename ]['multipart_parts'] ) ? (array) $present[ $filename ]['multipart_parts'] : array();
				$file_row = isset( $present[ $filename ]['file_row'] ) && is_array( $present[ $filename ]['file_row'] ) ? $present[ $filename ]['file_row'] : array();

				if ( $this->should_backfill_incremental_meta( $helper, $filename, $entry ) ) {
					$meta     = $this->get_local_artifact_index_meta( $helper, $filename, $file_row );
					if ( ! empty( $meta ) ) {
						$entry = array_merge( $entry, $meta );
					}
				}
				if ( $this->should_backfill_incremental_meta( $helper, $filename, $entry ) ) {
					$retry_meta = $this->get_local_artifact_index_meta( $helper, $filename );
					if ( ! empty( $retry_meta ) ) {
						$entry = array_merge( $entry, $retry_meta );
					}
				}

				$entry_snapshot = isset( $entry['wp_content_snapshot'] ) && is_string( $entry['wp_content_snapshot'] ) ? $this->sanitize_backup_basename( (string) $entry['wp_content_snapshot'] ) : '';
				if ( '' === $entry_snapshot ) {
					$inferred_snapshot = $this->infer_existing_wp_content_snapshot_basename_from_entry( $entry, $helper );
					if ( '' !== $inferred_snapshot ) {
						$entry['wp_content_snapshot'] = $inferred_snapshot;
					}
				}

				$index['by_backup'][ $key ] = $entry;
				$changed = true;
			}
		}

		// Add any present local backups missing from the index.
		foreach ( $present as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename ) {
				continue;
			}
			if ( isset( $index['by_backup'][ $filename ] ) ) {
				continue;
			}
			$file_row   = isset( $meta['file_row'] ) && is_array( $meta['file_row'] ) ? $meta['file_row'] : array();
			$index_meta = $this->get_local_artifact_index_meta( $helper, $filename, $file_row );
			$index = $this->record_backup_present(
				$index,
				$this->local_location_id,
				$filename,
				isset( $meta['size'] ) ? (int) $meta['size'] : 0,
				isset( $meta['created_at'] ) ? (int) $meta['created_at'] : time(),
				isset( $meta['artifacts'] ) ? (array) $meta['artifacts'] : array( $filename ),
				isset( $meta['multipart_parts'] ) ? (array) $meta['multipart_parts'] : array(),
				$index_meta
			);
			$changed = true;
		}

		if ( $changed ) {
			$this->save_index( $index );
		}

		return $this->get_index();
	}

	/**
	 * Get per-location archive counts.
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,int> Map of location_id => count
	 */
	public function get_location_counts() {
		$index = $this->get_index();
		$counts = array();

		$by_location = isset( $index['by_location'] ) && is_array( $index['by_location'] ) ? $index['by_location'] : array();
		foreach ( $by_location as $location_id => $meta ) {
			if ( ! is_string( $location_id ) ) {
				continue;
			}
			$count = 0;
			if ( is_array( $meta ) && isset( $meta['count'] ) ) {
				$count = (int) $meta['count'];
			}
			$counts[ $location_id ] = max( 0, $count );
		}

		return $counts;
	}

	/**
	 * Check if a location can be deleted (i.e. it has zero archives recorded).
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return bool
	 */
	public function can_delete_location( $location_id ) {
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $location_id ) {
			return false;
		}
		$counts = $this->get_location_counts();
		$count  = isset( $counts[ $location_id ] ) ? (int) $counts[ $location_id ] : 0;
		return $count <= 0;
	}

	/**
	 * Purge a location from the archives index without deleting any remote files.
	 *
	 * This is used for location removal semantics where we want to allow deleting a
	 * location configuration even when archives are still indexed for that location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID.
	 * @return void
	 */
	public function purge_location( $location_id ) {
		$location_id = sanitize_text_field( (string) $location_id );
		if ( '' === $location_id || $this->local_location_id === $location_id ) {
			return;
		}

		$index   = $this->get_index();
		$changed = false;

		$by_backup = isset( $index['by_backup'] ) && is_array( $index['by_backup'] ) ? $index['by_backup'] : array();
		foreach ( $by_backup as $filename => $meta ) {
			if ( ! is_string( $filename ) || '' === $filename || ! is_array( $meta ) ) {
				continue;
			}
			$locations = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
			if ( empty( $locations[ $location_id ] ) ) {
				continue;
			}
			$index   = $this->record_backup_absent( $index, $location_id, $filename );
			$changed = true;
		}

		if ( $changed ) {
			$this->save_index( $index );
		}
	}

	/**
	 * Record a local backup created event.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename    Backup filename (zip or .parts.json).
	 * @param int    $size_bytes  Size in bytes (best-effort for multipart meta).
	 * @param int    $created_at  Timestamp.
	 * @return void
	 */
	public function record_local_backup_created( $filename, $size_bytes, $created_at ) {
		$this->record_local_backup_created_with_meta( $filename, $size_bytes, $created_at, array() );
	}

	/**
	 * Record a local backup created event with optional metadata.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename    Backup filename (zip or .parts.json).
	 * @param int    $size_bytes  Size in bytes (best-effort for multipart meta).
	 * @param int    $created_at  Timestamp.
	 * @param array  $meta        Optional metadata (chain/template info).
	 * @return void
	 */
	public function record_local_backup_created_with_meta( $filename, $size_bytes, $created_at, $meta ) {
		$filename   = $this->sanitize_backup_basename( (string) $filename );
		$size_bytes = max( 0, (int) $size_bytes );
		$created_at = (int) $created_at;
		$meta       = is_array( $meta ) ? $meta : array();
		// Preserve provided index metadata (chain/template/snapshot info).
		// IMPORTANT: do not clobber this with multipart `.parts.json` metadata, or incrementals
		// will not recognize multipart baselines as eligible.
		$index_meta = $meta;
		if ( $created_at <= 0 ) {
			$created_at = time();
		}

		if ( '' === $filename ) {
			return;
		}

		if ( $this->helper instanceof ASENHA_Site_Backup_Helper ) {
			// Defensive self-heal: if local incremental metadata is incomplete, backfill from artifact metadata.
			if ( $this->should_backfill_incremental_meta( $this->helper, $filename, $index_meta ) ) {
				$probed_meta = $this->get_local_artifact_index_meta( $this->helper, $filename );
				if ( ! empty( $probed_meta ) ) {
					$index_meta = array_merge( $probed_meta, $index_meta );
				}
			}

			$index_meta = $this->sanitize_index_meta_allowlist( $index_meta );
			if ( empty( $index_meta['wp_content_snapshot'] ) ) {
				$inferred_snapshot = $this->infer_existing_wp_content_snapshot_basename_from_entry( $index_meta, $this->helper );
				if ( '' !== $inferred_snapshot ) {
					$index_meta['wp_content_snapshot'] = $inferred_snapshot;
				}
			}
		}

		$artifacts       = array( $filename );
		$multipart_parts = array();
		$meta_suffix     = '.parts.json';

		// Best-effort: when the created archive is multipart, record part list + sizes now so remote UI
		// can display them later without querying SFTP.
		if (
			$meta_suffix === substr( $filename, -strlen( $meta_suffix ) )
			&& $this->helper instanceof ASENHA_Site_Backup_Helper
			&& class_exists( 'ASENHA_Site_Backup_Multipart' )
		) {
			$backup_dir = (string) $this->helper->get_backup_directory();
			if ( '' !== $backup_dir ) {
				$meta_path = trailingslashit( $backup_dir ) . $filename;
				if ( file_exists( $meta_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
					$multipart = new ASENHA_Site_Backup_Multipart();
					$multipart_meta = $multipart->read_meta_file( $meta_path );
					if ( is_array( $multipart_meta ) && ! empty( $multipart_meta['parts'] ) && is_array( $multipart_meta['parts'] ) ) {
						foreach ( $multipart_meta['parts'] as $p ) {
							if ( ! is_array( $p ) || empty( $p['name'] ) ) {
								continue;
							}
							$pn = $this->sanitize_backup_basename( (string) $p['name'] );
							if ( '' === $pn ) {
								continue;
							}
							$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
							$part_size  = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
							if ( $part_index <= 0 ) {
								continue;
							}

							$artifacts[] = $pn;
							$multipart_parts[] = array(
								'index' => (int) $part_index,
								'name'  => $pn,
								'size'  => (int) $part_size,
							);
						}
					}
				}
			}
		}

		$artifacts = array_values( array_unique( array_filter( $artifacts ) ) );

		$index = $this->get_index();
		$index = $this->record_backup_present( $index, $this->local_location_id, $filename, $size_bytes, $created_at, $artifacts, $multipart_parts, $index_meta );
		$this->save_index( $index );
	}

	/**
	 * Record a local backup deleted event.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Backup filename (zip or .parts.json).
	 * @return void
	 */
	public function record_local_backup_deleted( $filename ) {
		$filename = $this->sanitize_backup_basename( (string) $filename );
		if ( '' === $filename ) {
			return;
		}
		$index = $this->get_index();
		$index = $this->record_backup_absent( $index, $this->local_location_id, $filename );
		$this->save_index( $index );
	}

	/**
	 * Record a backup as present in a location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID (e.g. 'local', or a remote location UUID).
	 * @param string $filename    Backup filename (zip or .parts.json).
	 * @param int    $size_bytes  Size in bytes (best-effort).
	 * @param int    $created_at  Timestamp.
	 * @param array  $artifacts   Optional list of artifact filenames (for multipart: meta + parts).
	 * @param array  $multipart_parts Optional multipart parts metadata (array of {index,name,size}).
	 * @param array  $meta        Optional metadata (chain/template info).
	 * @return void
	 */
	public function record_backup_present_in_location( $location_id, $filename, $size_bytes, $created_at, $artifacts = array(), $multipart_parts = array(), $meta = array() ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$filename    = $this->sanitize_backup_basename( (string) $filename );
		$size_bytes  = max( 0, (int) $size_bytes );
		$created_at  = (int) $created_at;
		$artifacts   = is_array( $artifacts ) ? $artifacts : array();
		$multipart_parts = is_array( $multipart_parts ) ? $multipart_parts : array();
		$meta       = is_array( $meta ) ? $meta : array();
		if ( $created_at <= 0 ) {
			$created_at = time();
		}
		if ( '' === $location_id || '' === $filename ) {
			return;
		}

		$index = $this->get_index();
		$index = $this->record_backup_present( $index, $location_id, $filename, $size_bytes, $created_at, $artifacts, $multipart_parts, $meta );
		$this->save_index( $index );
	}

	/**
	 * Merge multiple preserved archive entries with one index write.
	 *
	 * Each entry should contain filename, locations, size, created_at, artifacts,
	 * multipart_parts, and optional meta. Existing post-restore entries are kept
	 * and only missing location memberships/metadata are merged in.
	 *
	 * @since 8.8.2
	 *
	 * @param array<int,array<string,mixed>> $entries Preserved archive entries.
	 * @return array<string,mixed> Merge stats.
	 */
	public function merge_preserved_archive_entries( $entries ) {
		$entries = is_array( $entries ) ? $entries : array();
		if ( empty( $entries ) ) {
			return array(
				'preserved_count'        => 0,
				'remote_preserved_count' => 0,
				'preserved'              => array(),
			);
		}

		$index            = $this->get_index();
		$preserved        = array();
		$remote_preserved = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$filename = isset( $entry['filename'] ) ? $this->sanitize_backup_basename( (string) $entry['filename'] ) : '';
			if ( '' === $filename ) {
				continue;
			}

			$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
			if ( empty( $locations ) ) {
				continue;
			}

			$size_bytes      = isset( $entry['size'] ) ? max( 0, (int) $entry['size'] ) : 0;
			$created_at      = isset( $entry['created_at'] ) ? (int) $entry['created_at'] : time();
			$artifacts       = isset( $entry['artifacts'] ) && is_array( $entry['artifacts'] ) ? $entry['artifacts'] : array( $filename );
			$multipart_parts = isset( $entry['multipart_parts'] ) && is_array( $entry['multipart_parts'] ) ? $entry['multipart_parts'] : array();
			$meta            = isset( $entry['meta'] ) && is_array( $entry['meta'] ) ? $entry['meta'] : array();

			foreach ( $locations as $location_id => $present ) {
				$location_id = sanitize_text_field( (string) $location_id );
				if ( '' === $location_id || empty( $present ) ) {
					continue;
				}

				$index       = $this->record_backup_present( $index, $location_id, $filename, $size_bytes, $created_at, $artifacts, $multipart_parts, $meta );
				$pair_key    = $filename . '@' . $location_id;
				$preserved[] = $pair_key;
				if ( 'local' !== $location_id ) {
					$remote_preserved[] = $pair_key;
				}
			}
		}

		$preserved        = array_values( array_unique( $preserved ) );
		$remote_preserved = array_values( array_unique( $remote_preserved ) );

		if ( ! empty( $preserved ) ) {
			$this->save_index( $index );
		}

		return array(
			'preserved_count'        => count( $preserved ),
			'remote_preserved_count' => count( $remote_preserved ),
			'preserved'              => $preserved,
			'remote_preserved'       => $remote_preserved,
		);
	}

	/**
	 * Record a backup as absent from a location.
	 *
	 * @since 8.7.0
	 *
	 * @param string $location_id Location ID (e.g. 'local', or a remote location UUID).
	 * @param string $filename    Backup filename (zip or .parts.json).
	 * @return void
	 */
	public function record_backup_absent_from_location( $location_id, $filename ) {
		$location_id = sanitize_text_field( (string) $location_id );
		$filename    = $this->sanitize_backup_basename( (string) $filename );
		if ( '' === $location_id || '' === $filename ) {
			return;
		}
		$index = $this->get_index();
		$index = $this->record_backup_absent( $index, $location_id, $filename );
		$this->save_index( $index );
	}

	/**
	 * Get recorded locations for a backup filename.
	 *
	 * @since 8.7.0
	 *
	 * @param string $filename Backup filename.
	 * @return array<int,string> Location IDs.
	 */
	public function get_backup_locations( $filename ) {
		$filename = $this->sanitize_backup_basename( (string) $filename );
		if ( '' === $filename ) {
			return array();
		}

		$index = $this->get_index();
		$by_backup = isset( $index['by_backup'] ) && is_array( $index['by_backup'] ) ? $index['by_backup'] : array();
		if ( empty( $by_backup[ $filename ] ) || ! is_array( $by_backup[ $filename ] ) ) {
			return array();
		}
		$entry = $by_backup[ $filename ];
		$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
		return array_values( array_filter( array_keys( $locations ) ) );
	}

	/**
	 * Get recorded backups (by filename).
	 *
	 * @since 8.7.0
	 *
	 * @return array<string,array> Map of filename => meta.
	 */
	public function get_backups() {
		$index = $this->get_index();
		return isset( $index['by_backup'] ) && is_array( $index['by_backup'] ) ? $index['by_backup'] : array();
	}

	/**
	 * Repair metadata for a local backup entry by probing local artifacts.
	 *
	 * This is intended as a best-effort self-heal when index metadata is stale.
	 *
	 * @since 8.7.0
	 *
	 * @param string                    $filename Backup filename.
	 * @param ASENHA_Site_Backup_Helper $helper   Optional helper override.
	 * @return array Updated entry, or existing entry when nothing changed.
	 */
	public function repair_local_backup_entry_metadata( $filename, $helper = null ) {
		$filename = $this->sanitize_backup_basename( (string) $filename );
		if ( '' === $filename ) {
			return array();
		}

		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			$helper = $this->helper;
		}
		if ( ! ( $helper instanceof ASENHA_Site_Backup_Helper ) ) {
			return array();
		}

		$index = $this->get_index();
		$entry = ( isset( $index['by_backup'][ $filename ] ) && is_array( $index['by_backup'][ $filename ] ) ) ? $index['by_backup'][ $filename ] : array();

		$file_row = array();
		$files    = $helper->get_backup_files();
		$files    = is_array( $files ) ? $files : array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || empty( $file['filename'] ) ) {
				continue;
			}
			$fn = $this->sanitize_backup_basename( (string) $file['filename'] );
			if ( $filename === $fn ) {
				$file_row = $file;
				break;
			}
		}

		$index_meta = $this->get_local_artifact_index_meta( $helper, $filename, $file_row );
		$meta_snapshot = isset( $index_meta['wp_content_snapshot'] ) && is_string( $index_meta['wp_content_snapshot'] ) ? $this->sanitize_backup_basename( (string) $index_meta['wp_content_snapshot'] ) : '';
		if ( '' === $meta_snapshot ) {
			$inferred_snapshot = $this->infer_existing_wp_content_snapshot_basename_from_entry( $entry, $helper );
			if ( '' !== $inferred_snapshot ) {
				$index_meta['wp_content_snapshot'] = $inferred_snapshot;
			}
		}
		if ( empty( $index_meta ) ) {
			return $entry;
		}

		$size_bytes = isset( $entry['size'] ) ? max( 0, (int) $entry['size'] ) : 0;
		if ( $size_bytes <= 0 && isset( $file_row['size'] ) ) {
			$size_bytes = max( 0, (int) $file_row['size'] );
		}

		$created_at = isset( $entry['created_at'] ) ? (int) $entry['created_at'] : 0;
		if ( $created_at <= 0 && isset( $file_row['modified'] ) ) {
			$created_at = (int) $file_row['modified'];
		}
		if ( $created_at <= 0 ) {
			$created_at = time();
		}

		$artifacts = isset( $entry['artifacts'] ) && is_array( $entry['artifacts'] ) ? (array) $entry['artifacts'] : array();
		if ( empty( $artifacts ) ) {
			$artifacts = array( $filename );
		}
		$multipart_parts = isset( $entry['multipart_parts'] ) && is_array( $entry['multipart_parts'] ) ? (array) $entry['multipart_parts'] : array();
		if ( empty( $multipart_parts ) && ! empty( $file_row['multipart_parts'] ) && is_array( $file_row['multipart_parts'] ) ) {
			foreach ( $file_row['multipart_parts'] as $p ) {
				if ( ! is_array( $p ) || empty( $p['name'] ) ) {
					continue;
				}
				$part_name = $this->sanitize_backup_basename( (string) $p['name'] );
				$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
				if ( '' === $part_name || $part_index <= 0 ) {
					continue;
				}
				$multipart_parts[] = array(
					'index' => $part_index,
					'name'  => $part_name,
					'size'  => isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0,
				);
				$artifacts[] = $part_name;
			}
		}
		$artifacts = array_values( array_unique( array_filter( $artifacts ) ) );

		$index = $this->record_backup_present(
			$index,
			$this->local_location_id,
			$filename,
			$size_bytes,
			$created_at,
			$artifacts,
			$multipart_parts,
			$index_meta
		);
		$this->save_index( $index );

		$updated = $this->get_backups();
		return ( isset( $updated[ $filename ] ) && is_array( $updated[ $filename ] ) ) ? $updated[ $filename ] : array();
	}

	/**
	 * Get the raw index array.
	 *
	 * @since 8.7.0
	 *
	 * @return array
	 */
	public function get_index() {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$raw = array();
		if ( isset( $options['site_backup']['archives_index'] ) && is_array( $options['site_backup']['archives_index'] ) ) {
			$raw = $options['site_backup']['archives_index'];
		}

		return $this->sanitize_index_for_storage( $raw );
	}

	/**
	 * Save the index back to the option.
	 *
	 * @since 8.7.0
	 *
	 * @param array $index Index.
	 * @return void
	 */
	private function save_index( $index ) {
		$index = $this->sanitize_index_for_storage( $index );

		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$options['site_backup']['archives_index'] = $index;
		update_option( $this->option_key, $options );
	}

	/**
	 * Sanitize index structure.
	 *
	 * @since 8.7.0
	 *
	 * @param array $raw Raw index.
	 * @return array
	 */
	private function sanitize_index_for_storage( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();

		$seeded_local = ! empty( $raw['seeded_local'] );

		$by_backup = isset( $raw['by_backup'] ) && is_array( $raw['by_backup'] ) ? $raw['by_backup'] : array();
		$by_location = isset( $raw['by_location'] ) && is_array( $raw['by_location'] ) ? $raw['by_location'] : array();

		// Normalize per-backup entries.
		$clean_by_backup = array();
		foreach ( $by_backup as $backup_key => $meta ) {
			if ( ! is_string( $backup_key ) || '' === $backup_key || ! is_array( $meta ) ) {
				continue;
			}
			$filename = isset( $meta['filename'] ) ? $this->sanitize_backup_basename( (string) $meta['filename'] ) : '';
			if ( '' === $filename ) {
				continue;
			}
			$size      = isset( $meta['size'] ) ? max( 0, (int) $meta['size'] ) : 0;
			$created_at = isset( $meta['created_at'] ) ? (int) $meta['created_at'] : 0;
			$locations  = isset( $meta['locations'] ) && is_array( $meta['locations'] ) ? $meta['locations'] : array();
			$artifacts  = isset( $meta['artifacts'] ) && is_array( $meta['artifacts'] ) ? $meta['artifacts'] : array();
			$clean_locations = array();
			foreach ( $locations as $loc_id => $present ) {
				if ( ! is_string( $loc_id ) || '' === $loc_id ) {
					continue;
				}
				if ( empty( $present ) ) {
					continue;
				}
				$clean_locations[ $loc_id ] = true;
			}
			if ( empty( $clean_locations ) ) {
				continue;
			}

			$clean_artifacts = array();
			foreach ( (array) $artifacts as $artifact ) {
				$artifact = $this->sanitize_backup_basename( (string) $artifact );
				if ( '' !== $artifact ) {
					$clean_artifacts[] = $artifact;
				}
			}
			$clean_artifacts = array_values( array_unique( $clean_artifacts ) );

			$multipart_parts = isset( $meta['multipart_parts'] ) && is_array( $meta['multipart_parts'] ) ? $meta['multipart_parts'] : array();
			$clean_multipart_parts = array();
			foreach ( (array) $multipart_parts as $p ) {
				if ( ! is_array( $p ) ) {
					continue;
				}
				$part_index = isset( $p['index'] ) ? (int) $p['index'] : 0;
				$part_name  = isset( $p['name'] ) ? $this->sanitize_backup_basename( (string) $p['name'] ) : '';
				$part_size  = isset( $p['size'] ) ? max( 0, (int) $p['size'] ) : 0;
				if ( $part_index <= 0 || '' === $part_name ) {
					continue;
				}
				$clean_multipart_parts[] = array(
					'index' => (int) $part_index,
					'name'  => $part_name,
					'size'  => (int) $part_size,
				);
			}
			if ( ! empty( $clean_multipart_parts ) ) {
				usort(
					$clean_multipart_parts,
					function ( $a, $b ) {
						$ai = isset( $a['index'] ) ? (int) $a['index'] : 0;
						$bi = isset( $b['index'] ) ? (int) $b['index'] : 0;
						return $ai - $bi;
					}
				);
			}

			$entry = array(
				'filename'   => $filename,
				'size'       => $size,
				'created_at' => $created_at,
				'locations'  => $clean_locations,
				'artifacts'  => $clean_artifacts,
			);
			if ( ! empty( $clean_multipart_parts ) ) {
				$entry['multipart_parts'] = $clean_multipart_parts;
			}

			// Optional metadata allowlist (incremental chain/template + archive encryption flags).
			$entry = array_merge( $entry, $this->sanitize_index_meta_allowlist( $meta ) );
			$clean_by_backup[ $backup_key ] = $entry;
		}

		// Recompute by_location counts from by_backup to ensure consistency.
		$counts = array();
		foreach ( $clean_by_backup as $meta ) {
			if ( empty( $meta['locations'] ) || ! is_array( $meta['locations'] ) ) {
				continue;
			}
			foreach ( array_keys( $meta['locations'] ) as $loc_id ) {
				if ( ! isset( $counts[ $loc_id ] ) ) {
					$counts[ $loc_id ] = 0;
				}
				$counts[ $loc_id ]++;
			}
		}

		$clean_by_location = array();
		foreach ( $by_location as $loc_id => $meta ) {
			// Keep unknown ids as long as recomputed counts will override.
			if ( ! is_string( $loc_id ) || '' === $loc_id ) {
				continue;
			}
			$clean_by_location[ $loc_id ] = array(
				'count' => isset( $counts[ $loc_id ] ) ? (int) $counts[ $loc_id ] : 0,
			);
		}
		foreach ( $counts as $loc_id => $count ) {
			if ( ! isset( $clean_by_location[ $loc_id ] ) ) {
				$clean_by_location[ $loc_id ] = array( 'count' => (int) $count );
			} else {
				$clean_by_location[ $loc_id ]['count'] = (int) $count;
			}
		}

		return array(
			'version'      => (int) $this->version,
			'seeded_local' => (bool) $seeded_local,
			'by_backup'    => $clean_by_backup,
			'by_location'  => $clean_by_location,
		);
	}

	/**
	 * Record a backup as present in a location (in-memory).
	 *
	 * @since 8.7.0
	 *
	 * @param array  $index       Index.
	 * @param string $location_id Location ID.
	 * @param string $filename    Filename.
	 * @param int    $size_bytes  Size bytes.
	 * @param int    $created_at  Timestamp.
	 * @return array Updated index.
	 */
	private function record_backup_present( $index, $location_id, $filename, $size_bytes, $created_at, $artifacts = array(), $multipart_parts = array(), $meta = array() ) {
		$index       = $this->sanitize_index_for_storage( $index );
		$location_id = sanitize_text_field( (string) $location_id );
		$filename    = $this->sanitize_backup_basename( (string) $filename );
		$size_bytes  = max( 0, (int) $size_bytes );
		$created_at  = (int) $created_at;
		$artifacts   = is_array( $artifacts ) ? $artifacts : array();
		$multipart_parts = is_array( $multipart_parts ) ? $multipart_parts : array();
		$meta        = is_array( $meta ) ? $meta : array();

		if ( '' === $location_id || '' === $filename ) {
			return $index;
		}

		$key = $filename;
		$entry = isset( $index['by_backup'][ $key ] ) && is_array( $index['by_backup'][ $key ] ) ? $index['by_backup'][ $key ] : array();
		$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();
		$locations[ $location_id ] = true;

		$existing_artifacts = isset( $entry['artifacts'] ) && is_array( $entry['artifacts'] ) ? $entry['artifacts'] : array();
		$merged_artifacts   = array_merge( $existing_artifacts, $artifacts );

		$existing_multipart_parts = isset( $entry['multipart_parts'] ) && is_array( $entry['multipart_parts'] ) ? $entry['multipart_parts'] : array();
		$merged_multipart_parts = empty( $multipart_parts ) ? $existing_multipart_parts : $multipart_parts;

		$entry_base = array(
			'filename'   => $filename,
			'size'       => $size_bytes,
			'created_at' => $created_at,
			'locations'  => $locations,
			'artifacts'  => $merged_artifacts,
		);
		if ( ! empty( $merged_multipart_parts ) ) {
			$entry_base['multipart_parts'] = $merged_multipart_parts;
		}

		// Allowlist + sanitize optional metadata (incremental chain/template + archive encryption flags).
		$meta_clean = $this->sanitize_index_meta_allowlist( $meta );

		// Merge: preserve existing metadata if not overridden.
		$entry = array_merge( $entry, $entry_base, $meta_clean );
		$index['by_backup'][ $key ] = $entry;

		// sanitize_index_for_storage() will recompute counts.
		return $this->sanitize_index_for_storage( $index );
	}

	/**
	 * Record a backup as absent from a location (in-memory).
	 *
	 * @since 8.7.0
	 *
	 * @param array  $index       Index.
	 * @param string $location_id Location ID.
	 * @param string $filename    Filename.
	 * @return array Updated index.
	 */
	private function record_backup_absent( $index, $location_id, $filename ) {
		$index       = $this->sanitize_index_for_storage( $index );
		$location_id = sanitize_text_field( (string) $location_id );
		$filename    = $this->sanitize_backup_basename( (string) $filename );

		if ( '' === $location_id || '' === $filename ) {
			return $index;
		}

		$key = $filename;
		if ( empty( $index['by_backup'][ $key ] ) || ! is_array( $index['by_backup'][ $key ] ) ) {
			return $index;
		}

		$entry = $index['by_backup'][ $key ];
		$locations = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : array();

		if ( isset( $locations[ $location_id ] ) ) {
			unset( $locations[ $location_id ] );
		}

		if ( empty( $locations ) ) {
			unset( $index['by_backup'][ $key ] );
		} else {
			$entry['locations'] = $locations;
			$index['by_backup'][ $key ] = $entry;
		}

		return $this->sanitize_index_for_storage( $index );
	}
}

