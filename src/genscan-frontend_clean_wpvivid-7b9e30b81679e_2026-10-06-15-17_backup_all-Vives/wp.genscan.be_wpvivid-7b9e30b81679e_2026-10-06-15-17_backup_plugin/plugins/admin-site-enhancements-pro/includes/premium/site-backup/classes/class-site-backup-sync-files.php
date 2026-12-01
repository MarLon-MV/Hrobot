<?php
/**
 * Site Backup Sync Files Handler Class
 *
 * Handles file sync operations (media, themes, plugins) for push/pull,
 * including manifest generation, delta computation, and batched streaming.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync_Files
 */
class ASENHA_Site_Backup_Sync_Files {

	/**
	 * Logger instance
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

	/**
	 * Maximum payload size per batch request (bytes). Defaults to 4MB.
	 * Adjusted based on remote post_max_size.
	 *
	 * @var int
	 */
	private $max_batch_size = 4194304;

	/**
	 * Cached exclusion rules for other_wp_content scope.
	 *
	 * @var array|null
	 */
	private $other_wp_content_exclusion_rules = null;

	/**
	 * Whether bootstrap-affecting other_wp_content skips have been logged.
	 *
	 * @var bool
	 */
	private $other_wp_content_bootstrap_skips_logged = false;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->logger = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Set the maximum batch payload size
	 *
	 * @param int $bytes Max bytes per batch.
	 * @return void
	 */
	public function set_max_batch_size( $bytes ) {
		$this->max_batch_size = max( 262144, absint( $bytes ) ); // Min 256KB.
	}

	/**
	 * Generate a file manifest for the given scopes
	 *
	 * Scans the filesystem and returns metadata about each file.
	 *
	 * @param array $scopes  Scopes to include (media, themes, plugins).
	 * @param array $filters Optional. Filters for each scope (active-only, selected, exclusion patterns).
	 * @return array|WP_Error Array with files, total_size, file_count.
	 */
	public function generate_manifest( $scopes, $filters = array() ) {
		$files      = array();
		$total_size = 0;

		foreach ( $scopes as $scope ) {
			$scope = sanitize_text_field( $scope );

			$base_dir = $this->get_scope_base_dir( $scope );
			if ( is_wp_error( $base_dir ) ) {
				continue;
			}

			$scope_filter = isset( $filters[ $scope ] ) ? $filters[ $scope ] : array();
			$exclusions   = isset( $scope_filter['exclusions'] ) ? (array) $scope_filter['exclusions'] : array();
			$filter_mode  = isset( $scope_filter['mode'] ) ? sanitize_text_field( $scope_filter['mode'] ) : 'all';
			$selected     = isset( $scope_filter['selected'] ) ? (array) $scope_filter['selected'] : array();
			// For the media scope "used_by_posts" mode the allowlist of
			// uploads-relative paths flows in via `filters.media.paths`.
			$media_paths  = ( 'media' === $scope && isset( $scope_filter['paths'] ) ) ? (array) $scope_filter['paths'] : array();

			if ( 'other_wp_content' === $scope ) {
				$exclusions = $this->get_other_wp_content_scan_exclusions( $exclusions );
				$this->log_other_wp_content_bootstrap_skips();
			}

			$dir_files = $this->scan_directory( $base_dir, $base_dir, $exclusions );

			// Apply scope-specific filtering.
			if ( in_array( $scope, array( 'themes', 'plugins', 'other_wp_content', 'media' ), true ) ) {
				$dir_files = $this->apply_scope_filter( $dir_files, $scope, $filter_mode, $selected, $media_paths );
			}

			foreach ( $dir_files as $file_info ) {
				$file_info['scope'] = $scope;
				$files[]    = $file_info;
				$total_size += $file_info['size'];
			}
		}

		return array(
			'files'      => $files,
			'total_size' => $total_size,
			'file_count' => count( $files ),
		);
	}

	/**
	 * Convert a full-key manifest array to the compact wire shape
	 *
	 * The wire shape uses single-character keys to shrink the JSON payload
	 * by roughly 40% for manifests with thousands of entries. Used by
	 * `handle_files_manifest()` when the caller opts in with `compact=true`
	 * so the remote's PHP memory footprint during `wp_json_encode()` stays
	 * smaller on very large sites.
	 *
	 *   relative_path -> p
	 *   size          -> s
	 *   mtime_hash    -> h
	 *   scope         -> c
	 *   mtime         -> (dropped; only mtime_hash is compared)
	 *
	 * @param array $files Manifest entries in full-key form.
	 * @return array Manifest entries in compact-key form.
	 */
	public function convert_manifest_to_compact( $files ) {
		if ( ! is_array( $files ) ) {
			return array();
		}

		$out = array();
		foreach ( $files as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$out[] = array(
				'p' => isset( $entry['relative_path'] ) ? (string) $entry['relative_path'] : '',
				's' => isset( $entry['size'] ) ? (int) $entry['size'] : 0,
				'h' => isset( $entry['mtime_hash'] ) ? (string) $entry['mtime_hash'] : '',
				'c' => isset( $entry['scope'] ) ? (string) $entry['scope'] : '',
			);
		}
		return $out;
	}

	/**
	 * Expand a compact-wire manifest back to the full-key shape
	 *
	 * Mirror of `convert_manifest_to_compact()` so every downstream consumer
	 * (delta computation, scope runtime, batch builders, etc.) can keep
	 * reading `relative_path` / `size` / `mtime_hash` / `scope` unchanged
	 * regardless of how the remote chose to send the manifest.
	 *
	 * @param array $files Manifest entries in compact-key form.
	 * @return array Manifest entries in full-key form.
	 */
	public function convert_manifest_from_compact( $files ) {
		if ( ! is_array( $files ) ) {
			return array();
		}

		$out = array();
		foreach ( $files as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$out[] = array(
				'relative_path' => isset( $entry['p'] ) ? (string) $entry['p'] : '',
				'size'          => isset( $entry['s'] ) ? (int) $entry['s'] : 0,
				'mtime_hash'    => isset( $entry['h'] ) ? (string) $entry['h'] : '',
				'scope'         => isset( $entry['c'] ) ? (string) $entry['c'] : '',
			);
		}
		return $out;
	}

	/**
	 * Request the remote file manifest with bounded retry on transient failures
	 *
	 * Worker respawns during large-site syncs cause `push_files()` /
	 * `pull_files()` to re-enter and re-request the remote manifest many
	 * times. On hosts where `generate_manifest()` can brush up against the
	 * remote PHP limits, a single bad scan used to bubble up as a fatal
	 * `manifest_request_failed` that terminates the whole sync.
	 *
	 * This helper:
	 *
	 * - Passes `sync_id` so the remote can serve a cached manifest to
	 *   successive respawns instead of rescanning every time (unless
	 *   `$force_fresh` requests a fresh scan).
	 * - Retries up to three attempts with exponential backoff (2s, 4s)
	 *   when the remote returns an HTTP 5xx, a truncated/undecodable body
	 *   (`invalid_response`), or the distinct `manifest_scan_failed` code
	 *   our shutdown guard emits on remote fatals.
	 * - Uses a longer 180s timeout than the legacy 120s since a first
	 *   scan on a very large remote can exceed the old ceiling even after
	 *   request limits are raised.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync        Parent sync instance.
	 * @param string                  $sync_id     Sync session ID.
	 * @param string                  $rest_url    Remote REST URL.
	 * @param string                  $secret_key  Remote secret key.
	 * @param array                   $scopes      File scopes requested.
	 * @param array                   $filters     Scope filters.
	 * @param bool                    $force_fresh Optional. Bypass remote manifest transient cache (Push resume).
	 * @return array|WP_Error Decoded manifest response or error.
	 */
	private function request_remote_manifest_with_retry( $sync, $sync_id, $rest_url, $secret_key, $scopes, $filters, $force_fresh = false ) {
		$max_attempts = 3;
		$payload      = array(
			'scopes'  => $scopes,
			'filters' => $filters,
			'sync_id' => (string) $sync_id,
			// Ask the remote to send the compact wire shape. Older remotes
			// that don't understand the flag simply return full-key entries
			// and the normalization step below is a no-op.
			'compact' => true,
		);

		if ( ! empty( $force_fresh ) ) {
			$payload['fresh'] = true;
		}

		$last_error = null;

		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			$response = $sync->remote_request(
				'files/manifest',
				$payload,
				$rest_url,
				$secret_key,
				array( 'timeout' => 180 )
			);

			if ( ! is_wp_error( $response ) ) {
				// Normalize the wire shape back to full keys so every
				// downstream consumer (delta, batching, progress) keeps
				// reading `relative_path` / `size` / etc. unchanged.
				if ( is_array( $response ) && ! empty( $response['compact'] ) && isset( $response['manifest'] ) && is_array( $response['manifest'] ) ) {
					$response['manifest'] = $this->convert_manifest_from_compact( $response['manifest'] );
					$response['compact']  = false;
				}
				return $response;
			}

			$last_error = $response;

			if ( ! $this->is_manifest_error_retryable( $response ) || $attempt >= $max_attempts ) {
				// Before surrendering, probe the remote: if it is fataling
				// during bootstrap we want to return a structured, actionable
				// error instead of the generic WSOD HTML that
				// `$response->get_error_message()` still carries.
				$bootstrap_fatal = $this->probe_remote_for_bootstrap_fatal( $sync, $rest_url, $secret_key );
				if ( null !== $bootstrap_fatal ) {
					return $bootstrap_fatal;
				}
				return $response;
			}

			$this->logger->log( 'sync', 'warning', __( 'Remote file manifest request failed, retrying', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'attempt' => $attempt,
				'error'   => $response->get_error_message(),
			) );

			// Health probe between retries: if the remote is WSOD'ing on
			// bootstrap, it's pointless to repeat the same heavy manifest
			// call. Ask `/sync/health` for PHP/OPcache state + last_fatals
			// and use that to adapt behavior.
			$probe = $this->perform_remote_health_probe( $sync, $rest_url, $secret_key );

			// On a "remote bootstrap broken" diagnosis, try a one-shot
			// OPcache reset before the next sleep to give the destination
			// a chance to recover on its own.
			if ( is_array( $probe ) && ! empty( $probe['bootstrap_broken'] ) ) {
				$this->invalidate_remote_opcache( $sync, $rest_url, $secret_key );
			}

			// 2s, then 4s - capped at 8s for any future attempt count.
			// When the remote's bootstrap is broken we wait a little longer
			// to let pending OPcache settling / rename() races clear up.
			$base_backoff = (int) min( 8, pow( 2, $attempt ) );
			$backoff      = ( is_array( $probe ) && ! empty( $probe['bootstrap_broken'] ) )
				? (int) min( 60, $base_backoff * 4 )
				: $base_backoff;
			sleep( $backoff );
		}

		// Final attempt exhausted: do one more probe pass so the returned
		// error carries the latest known file:line if the remote is still
		// broken.
		$bootstrap_fatal = $this->probe_remote_for_bootstrap_fatal( $sync, $rest_url, $secret_key );
		if ( null !== $bootstrap_fatal ) {
			return $bootstrap_fatal;
		}
		return $last_error;
	}

	/**
	 * Probe `/sync/health` and classify the remote's bootstrap state
	 *
	 * Returns an array with:
	 * - `reachable`: whether the probe itself succeeded
	 * - `bootstrap_broken`: true if the probe 500'd / returned WSOD HTML
	 * - `last_fatal`: first captured fatal record, if any
	 * - `raw`: decoded health payload when reachable
	 *
	 * Returns `null` if we can't probe at all (e.g. no rest_url).
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param string                  $rest_url   Remote REST URL.
	 * @param string                  $secret_key Remote secret key.
	 * @return array|null
	 */
	private function perform_remote_health_probe( $sync, $rest_url, $secret_key ) {
		if ( '' === (string) $rest_url ) {
			return null;
		}

		$response = $sync->remote_request(
			'sync/health',
			array( 'probe' => 1 ),
			$rest_url,
			$secret_key,
			array( 'timeout' => 20 )
		);

		if ( is_wp_error( $response ) ) {
			$error_data = $response->get_error_data();
			$status     = isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;

			// 500s or WSOD-style HTML bodies indicate the remote's WP
			// bootstrap is fataling on entry.
			$message = (string) $response->get_error_message();
			$looks_like_wsod = ( false !== stripos( $message, 'critical error' ) )
				|| ( false !== stripos( $message, 'troubleshooting' ) );

			return array(
				'reachable'        => false,
				'bootstrap_broken' => ( 500 === $status || 502 === $status || 503 === $status || $looks_like_wsod ),
				'last_fatal'       => null,
				'raw'              => null,
			);
		}

		$last_fatal = null;
		if ( is_array( $response ) && ! empty( $response['last_fatals'] ) && is_array( $response['last_fatals'] ) ) {
			$last_fatal = $response['last_fatals'][0];
		}

		return array(
			'reachable'        => true,
			'bootstrap_broken' => false,
			'last_fatal'       => $last_fatal,
			'raw'              => is_array( $response ) ? $response : null,
		);
	}

	/**
	 * Return a `remote_bootstrap_fatal` WP_Error when the remote is WSOD'ing
	 *
	 * Uses the captured `last_fatal` record (if any) to put the concrete
	 * `file:line` into the message, so the source UI can render a
	 * pointed remediation block instead of the generic
	 * "critical error on this website" WSOD.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param string                  $rest_url   Remote REST URL.
	 * @param string                  $secret_key Remote secret key.
	 * @return WP_Error|null WP_Error on bootstrap fatal; null otherwise.
	 */
	private function probe_remote_for_bootstrap_fatal( $sync, $rest_url, $secret_key ) {
		$probe = $this->perform_remote_health_probe( $sync, $rest_url, $secret_key );
		if ( null === $probe ) {
			return null;
		}

		// Probe got through and the remote is healthy - not a bootstrap
		// fatal; let the caller return the original retryable error.
		if ( $probe['reachable'] && empty( $probe['bootstrap_broken'] ) ) {
			return null;
		}

		if ( ! $probe['reachable'] && empty( $probe['bootstrap_broken'] ) ) {
			// Network / config error reaching the remote. Let the caller's
			// original error win.
			return null;
		}

		// Remote is fataling on bootstrap. Use whatever fatal record we
		// might have (may be null on the very first failed request).
		return $this->build_remote_bootstrap_fatal_error( $probe['last_fatal'] );
	}

	/**
	 * Compose the WP_Error returned to UI when the remote's bootstrap is fataling
	 *
	 * @param array|null $last_fatal Record from the fatal recorder log.
	 * @return WP_Error
	 */
	private function build_remote_bootstrap_fatal_error( $last_fatal ) {
		$file = is_array( $last_fatal ) && isset( $last_fatal['file'] ) ? (string) $last_fatal['file'] : '';
		$line = is_array( $last_fatal ) && isset( $last_fatal['line'] ) ? (int) $last_fatal['line'] : 0;
		$msg  = is_array( $last_fatal ) && isset( $last_fatal['message'] ) ? (string) $last_fatal['message'] : '';

		if ( '' !== $file ) {
			$message = sprintf(
				/* translators: 1: file path, 2: line number, 3: PHP fatal message */
				__( 'The destination site is crashing during WordPress bootstrap at %1$s:%2$d (%3$s). Open the destination\'s plugins page to deactivate the faulting plugin, then re-run the sync.', 'admin-site-enhancements' ),
				$file,
				$line,
				'' !== $msg ? $msg : __( 'PHP fatal error', 'admin-site-enhancements' )
			);
		} else {
			$message = __( 'The destination site is crashing during WordPress bootstrap. Open the destination\'s plugins page to deactivate the most recently updated plugin, then re-run the sync.', 'admin-site-enhancements' );
		}

		return new WP_Error(
			'remote_bootstrap_fatal',
			$message,
			array(
				'last_fatal' => is_array( $last_fatal ) ? $last_fatal : null,
			)
		);
	}

	/**
	 * Best-effort cleanup of the remote file-manifest cache for a sync
	 *
	 * The remote caches each manifest response in a 1-hour transient keyed
	 * to `sync_id` + a hash of the scope/filter/wire-shape selection. Once
	 * the files phase completes (successfully or via cancellation) the cache
	 * is useless and should be dropped so it doesn't linger on disk for up
	 * to an hour per sync.
	 *
	 * Piggybacks on the existing `files/manifest` endpoint by passing
	 * `cleanup=true`, which reuses the existing permission check and
	 * avoids adding a new REST route. Failures are swallowed because
	 * the worst case is a transient that expires naturally.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Parent sync instance.
	 * @param string                  $sync_id    Sync session ID.
	 * @param string                  $rest_url   Remote REST URL.
	 * @param string                  $secret_key Remote secret key.
	 * @return void
	 */
	private function invalidate_remote_manifest_cache( $sync, $sync_id, $rest_url, $secret_key ) {
		$sync_id = (string) $sync_id;
		if ( '' === $sync_id || '' === (string) $rest_url ) {
			return;
		}

		$response = $sync->remote_request(
			'files/manifest',
			array(
				'sync_id' => $sync_id,
				'cleanup' => true,
			),
			$rest_url,
			$secret_key,
			array( 'timeout' => 15 )
		);

		if ( is_wp_error( $response ) ) {
			$this->logger->log( 'sync', 'debug', __( 'Remote manifest cache cleanup failed (non-fatal)', 'admin-site-enhancements' ), array(
				'sync_id' => $sync_id,
				'error'   => $response->get_error_message(),
			) );
		}
	}

	/**
	 * Request a final OPcache reset on the remote destination
	 *
	 * Called once at the end of each files phase (push_files /
	 * pull_files success path) as a belt-and-braces guarantee that no
	 * stale opcodes referencing freshly-overwritten plugin/theme code
	 * survive into the subsequent sync phase or the next user request.
	 *
	 * Best-effort: a failure here is logged but does NOT fail the sync
	 * since the per-file `opcache_invalidate()` inside
	 * `unpack_and_write_files()` already covers the common case.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param string                  $rest_url   Remote REST URL.
	 * @param string                  $secret_key Remote secret key.
	 * @return void
	 */
	private function invalidate_remote_opcache( $sync, $rest_url, $secret_key ) {
		if ( '' === (string) $rest_url ) {
			return;
		}

		$response = $sync->remote_request(
			'opcache/reset',
			array(),
			$rest_url,
			$secret_key,
			array( 'timeout' => 15 )
		);

		if ( is_wp_error( $response ) ) {
			$this->logger->log( 'sync', 'debug', __( 'Remote OPcache reset failed (non-fatal)', 'admin-site-enhancements' ), array(
				'error' => $response->get_error_message(),
			) );
		}
	}

	/**
	 * Determine whether a manifest-request error is safe to retry
	 *
	 * Retries HTTP 5xx from the remote, truncated/undecodable responses
	 * (which typically indicate a PHP-FPM/WAF kill mid-response), and the
	 * distinct `manifest_scan_failed` code our remote shutdown guard
	 * emits after a PHP fatal during the scan.
	 *
	 * @param WP_Error $error Error from `remote_request()`.
	 * @return bool True when retryable.
	 */
	private function is_manifest_error_retryable( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$code = (string) $error->get_error_code();
		if ( 'invalid_response' === $code ) {
			return true;
		}

		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();

		$status    = isset( $data['status'] ) ? (int) $data['status'] : 0;
		$rest_code = isset( $data['rest_code'] ) ? (string) $data['rest_code'] : '';

		if ( 'manifest_scan_failed' === $rest_code ) {
			return true;
		}

		if ( in_array( $status, array( 500, 502, 503, 504 ), true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Compute the delta between source and destination manifests
	 *
	 * Mirror-sync semantics: a path that exists on both sides with matching
	 * byte size counts as synced. We intentionally do not compare mtimes /
	 * mtime_hash: after Push/Pull writes the destination filesystem often has
	 * rename/write-time mtimes distinct from the source entry, yet the payload
	 * is already correct — comparing mtime would re-queue the entire scope on
	 * every bounded-worker respawn. Same-size-but-different-content is rare;
	 * an incorrect skip is an acceptable tradeoff versus runaway retries.
	 *
	 * @param array $source_manifest       Source file manifest.
	 * @param array $destination_manifest  Destination file manifest.
	 * @return array Arrays of new_files, changed_files, deleted_files.
	 */
	public function compute_delta( $source_manifest, $destination_manifest ) {
		// Build lookup maps by relative_path.
		$src_map = array();
		foreach ( $source_manifest as $file ) {
			$key = $file['scope'] . ':' . $file['relative_path'];
			$src_map[ $key ] = $file;
		}

		$dst_map = array();
		foreach ( $destination_manifest as $file ) {
			$key = $file['scope'] . ':' . $file['relative_path'];
			$dst_map[ $key ] = $file;
		}

		$new_files     = array();
		$changed_files = array();
		$deleted_files = array();

		// Files in source but not in destination = new.
		// Files in both sides: transfer only when byte size differs (see method docblock).
		foreach ( $src_map as $key => $src_file ) {
			if ( ! isset( $dst_map[ $key ] ) ) {
				$new_files[] = $src_file;
			} else {
				$dst_file = $dst_map[ $key ];
				$src_size = isset( $src_file['size'] ) ? (int) $src_file['size'] : 0;
				$dst_size = isset( $dst_file['size'] ) ? (int) $dst_file['size'] : 0;
				if ( $src_size !== $dst_size ) {
					$changed_files[] = $src_file;
				}
			}
		}

		// Files in destination but not in source = deleted.
		foreach ( $dst_map as $key => $dst_file ) {
			if ( ! isset( $src_map[ $key ] ) ) {
				$deleted_files[] = $dst_file;
			}
		}

		return array(
			'new_files'     => $new_files,
			'changed_files' => $changed_files,
			'deleted_files' => $deleted_files,
			'total_transfer_size' => array_sum( array_column( $new_files, 'size' ) ) + array_sum( array_column( $changed_files, 'size' ) ),
		);
	}

	/**
	 * Pack files into a binary envelope for transfer
	 *
	 * Binary format per file:
	 *   [4 bytes: path_length][path_string][8 bytes: file_size][file_data]
	 *
	 * @param array  $file_paths Array of relative file paths to pack.
	 * @param string $scope      File scope (media, themes, plugins).
	 * @return string|WP_Error Binary payload or error.
	 */
	public function pack_files_for_transfer( $file_paths, $scope ) {
		$base_dir = $this->get_scope_base_dir( $scope );
		if ( is_wp_error( $base_dir ) ) {
			return $base_dir;
		}

		$payload = '';

		foreach ( $file_paths as $relative_path ) {
			$relative_path = $this->sanitize_relative_path( $relative_path );
			if ( empty( $relative_path ) ) {
				continue;
			}

			$full_path = $base_dir . '/' . $relative_path;

			// Path traversal prevention.
			$real_path = realpath( $full_path );
			$real_base = realpath( $base_dir );

			if ( false === $real_path || false === $real_base || 0 !== strpos( $real_path, $real_base ) ) {
				continue;
			}

			if ( ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
				continue;
			}

			$file_size = filesize( $real_path );
			$path_bytes = $relative_path;
			$path_len   = strlen( $path_bytes );

			// Pack: [4-byte path_length][path][8-byte file_size][file_data].
			$payload .= pack( 'N', $path_len );
			$payload .= $path_bytes;
			$payload .= pack( 'J', $file_size );

			// Read file content in chunks for memory efficiency.
			$handle = fopen( $real_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false !== $handle ) {
				while ( ! feof( $handle ) ) {
					$chunk = fread( $handle, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( false === $chunk ) {
						break;
					}
					$payload .= $chunk;
				}
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		if ( empty( $payload ) ) {
			return new WP_Error( 'no_files_packed', __( 'No files could be packed for transfer.', 'admin-site-enhancements' ) );
		}

		return $payload;
	}

	/**
	 * Unpack a binary envelope and write files to disk
	 *
	 * @param string $payload Binary payload.
	 * @param string $scope   File scope (media, themes, plugins).
	 * @param string $sync_id Optional. Sync operation ID for artifact naming.
	 * @return array|WP_Error Result with files_written, bytes_written.
	 */
	public function unpack_and_write_files( $payload, $scope, $sync_id = '' ) {
		$base_dir = $this->get_scope_base_dir( $scope );
		if ( is_wp_error( $base_dir ) ) {
			return $base_dir;
		}

		$scope         = sanitize_key( $scope );
		$sync_id       = $this->sanitize_sync_operation_id( $sync_id );
		$offset        = 0;
		$payload_len   = strlen( $payload );
		$files_written = 0;
		$bytes_written = 0;
		$written_paths = array();

		while ( $offset < $payload_len ) {
			// Read path length (4 bytes).
			if ( $offset + 4 > $payload_len ) {
				break;
			}
			$path_len_data = substr( $payload, $offset, 4 );
			$path_len      = unpack( 'N', $path_len_data );
			$path_len      = $path_len[1];
			$offset       += 4;

			// Read path.
			if ( $offset + $path_len > $payload_len ) {
				break;
			}
			$relative_path = substr( $payload, $offset, $path_len );
			$offset       += $path_len;

			// Read file size (8 bytes).
			if ( $offset + 8 > $payload_len ) {
				break;
			}
			$size_data = substr( $payload, $offset, 8 );
			$file_size = unpack( 'J', $size_data );
			$file_size = $file_size[1];
			$offset   += 8;

			// Read file data.
			if ( $offset + $file_size > $payload_len ) {
				break;
			}
			$file_data = substr( $payload, $offset, $file_size );
			$offset   += $file_size;

			// Sanitize and validate path.
			$relative_path = $this->sanitize_relative_path( $relative_path );
			if ( empty( $relative_path ) ) {
				continue;
			}

			if ( 'media' === $scope && $this->is_source_debug_log_artifact_path( $relative_path ) ) {
				$debug_write_result = $this->write_source_debug_log_to_backup_dir( $file_data, $relative_path, $sync_id );
				if ( is_wp_error( $debug_write_result ) ) {
					$this->logger->log( 'sync', 'warning', __( 'Could not store source debug log artifact in backup directory', 'admin-site-enhancements' ), array(
						'relative_path' => $relative_path,
						'error'         => $debug_write_result->get_error_message(),
					) );
					continue;
				}

				$files_written++;
				$bytes_written += isset( $debug_write_result['bytes_written'] ) ? absint( $debug_write_result['bytes_written'] ) : 0;
				continue;
			}

			$full_path = $base_dir . '/' . $relative_path;

			// Path traversal prevention.
			$base_real = realpath( $base_dir );
			if ( false === $base_real ) {
				continue;
			}

			$target_dir = dirname( $full_path );
			if ( ! is_dir( $target_dir ) ) {
				wp_mkdir_p( $target_dir );
			}

			$target_real = realpath( $target_dir );
			if ( false === $target_real || 0 !== strpos( $target_real, $base_real ) ) {
				continue;
			}

			// Atomic write: stage into a sibling .tmp file, then rename() into
			// place so the destination never sees a half-written file even if
			// the request is killed mid-write. rename() is POSIX-atomic on the
			// same filesystem.
			$write_result = $this->atomic_write_file( $full_path, $file_data );
			if ( false === $write_result ) {
				continue;
			}

			$files_written++;
			$bytes_written += (int) $write_result;
			$written_paths[] = $relative_path;

			// Invalidate stale OPcache opcodes for any .php file we just
			// overwrote. Without this, the remote's next REST call may
			// continue executing the previous opcode graph and fatal when
			// class/require relationships have shifted across the sync.
			$this->invalidate_opcache_for_php( $full_path );
		}

		return array(
			'files_written' => $files_written,
			'bytes_written' => $bytes_written,
			'written_paths' => $written_paths,
		);
	}

	/**
	 * Write a file atomically using a sibling temp path + rename()
	 *
	 * Staging the payload into `<path>.asenha-sync-<rand>.tmp` first and
	 * renaming into place means a respawned or timed-out worker can only
	 * ever leave the pre-existing file or a harmless `.tmp` sibling on
	 * disk; it can never leave a truncated destination file that would
	 * crash the remote's WP bootstrap on the next request.
	 *
	 * The caller is expected to have already created the target directory
	 * and validated the path is inside the scope base dir.
	 *
	 * @param string $full_path Absolute destination path.
	 * @param string $file_data File bytes.
	 * @return int|false        Bytes written on success, false on failure.
	 */
	private function atomic_write_file( $full_path, $file_data ) {
		$expected_len = strlen( $file_data );
		$tmp_path     = $full_path . '.asenha-sync-' . wp_generate_password( 8, false ) . '.tmp';

		$written = file_put_contents( $tmp_path, $file_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $written || (int) $written !== $expected_len ) {
			if ( file_exists( $tmp_path ) ) {
				@unlink( $tmp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			return false;
		}

		// rename() overwrites the destination atomically on the same FS.
		if ( ! @rename( $tmp_path, $full_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( file_exists( $tmp_path ) ) {
				@unlink( $tmp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			return false;
		}

		return (int) $written;
	}

	/**
	 * Append a chunk of a large file into a staged `.part` sibling, sealing atomically on final chunk
	 *
	 * The source's `transfer_large_file()` splits files too big for one
	 * request into multiple chunks. Each chunk carries `X-ASE-Append`
	 * (first chunk = 0, subsequent = 1) and `X-ASE-File-Complete` (set
	 * to 1 only on the last chunk). We write every chunk into
	 * `<dest>.asenha-sync.part` and only rename() it into the real
	 * destination path once the final chunk is received. If the sync
	 * aborts mid-transfer, the partial `.part` file is left in place but
	 * is never loaded by WordPress.
	 *
	 * @param string $payload         Envelope for a single chunk (path + size + data).
	 * @param string $scope           File scope (media|themes|plugins).
	 * @param string $sync_id         Sanitized sync operation ID.
	 * @param bool   $is_append_chunk True for chunks 2..N; false for chunk 1.
	 * @param bool   $is_final_chunk  True only for the last chunk of the file.
	 * @return array|WP_Error Result with files_written (0 or 1) and bytes_written.
	 */
	public function append_chunk_to_staged_file( $payload, $scope, $sync_id, $is_append_chunk, $is_final_chunk ) {
		$base_dir = $this->get_scope_base_dir( $scope );
		if ( is_wp_error( $base_dir ) ) {
			return $base_dir;
		}

		$scope       = sanitize_key( $scope );
		$sync_id     = $this->sanitize_sync_operation_id( $sync_id );
		$offset      = 0;
		$payload_len = strlen( $payload );

		// Envelope: [4B path_len][path][8B chunk_size][chunk_data].
		if ( $offset + 4 > $payload_len ) {
			return new WP_Error( 'chunk_envelope_truncated', __( 'Chunked envelope truncated (path length).', 'admin-site-enhancements' ) );
		}
		$path_len_data = substr( $payload, $offset, 4 );
		$path_len      = unpack( 'N', $path_len_data );
		$path_len      = $path_len[1];
		$offset       += 4;

		if ( $offset + $path_len > $payload_len ) {
			return new WP_Error( 'chunk_envelope_truncated', __( 'Chunked envelope truncated (path).', 'admin-site-enhancements' ) );
		}
		$relative_path = substr( $payload, $offset, $path_len );
		$offset       += $path_len;

		if ( $offset + 8 > $payload_len ) {
			return new WP_Error( 'chunk_envelope_truncated', __( 'Chunked envelope truncated (size).', 'admin-site-enhancements' ) );
		}
		$size_data  = substr( $payload, $offset, 8 );
		$chunk_size = unpack( 'J', $size_data );
		$chunk_size = $chunk_size[1];
		$offset    += 8;

		if ( $offset + $chunk_size > $payload_len ) {
			return new WP_Error( 'chunk_envelope_truncated', __( 'Chunked envelope truncated (data).', 'admin-site-enhancements' ) );
		}
		$chunk_data = substr( $payload, $offset, $chunk_size );

		$relative_path = $this->sanitize_relative_path( $relative_path );
		if ( empty( $relative_path ) ) {
			return new WP_Error( 'chunk_invalid_path', __( 'Invalid chunked file path.', 'admin-site-enhancements' ) );
		}

		$full_path = $base_dir . '/' . $relative_path;
		$base_real = realpath( $base_dir );
		if ( false === $base_real ) {
			return new WP_Error( 'chunk_invalid_base', __( 'Invalid base directory.', 'admin-site-enhancements' ) );
		}

		$target_dir = dirname( $full_path );
		if ( ! is_dir( $target_dir ) ) {
			wp_mkdir_p( $target_dir );
		}
		$target_real = realpath( $target_dir );
		if ( false === $target_real || 0 !== strpos( $target_real, $base_real ) ) {
			return new WP_Error( 'chunk_path_escape', __( 'Chunked file path escapes scope base.', 'admin-site-enhancements' ) );
		}

		$part_path = $full_path . '.asenha-sync.part';

		// First chunk: truncate any stale .part from a previous aborted attempt.
		$mode   = $is_append_chunk ? 'ab' : 'wb';
		$handle = fopen( $part_path, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new WP_Error( 'chunk_open_failed', __( 'Could not open chunked .part file for writing.', 'admin-site-enhancements' ) );
		}

		$written = fwrite( $handle, $chunk_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $written || (int) $written !== $chunk_size ) {
			// Leave the .part in place; a later attempt can truncate it.
			return new WP_Error( 'chunk_short_write', __( 'Chunked file append short-write.', 'admin-site-enhancements' ) );
		}

		// Not the last chunk: acknowledge progress but don't seal yet.
		if ( ! $is_final_chunk ) {
			return array(
				'files_written' => 0,
				'bytes_written' => (int) $written,
			);
		}

		// Seal: rename() is atomic on the same filesystem - WP never sees
		// a half-sealed file.
		if ( ! @rename( $part_path, $full_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'chunk_seal_failed', __( 'Could not seal chunked file into place.', 'admin-site-enhancements' ) );
		}

		$this->invalidate_opcache_for_php( $full_path );

		return array(
			'files_written' => 1,
			'bytes_written' => (int) $written,
		);
	}

	/**
	 * Invalidate OPcache for a freshly-written PHP file
	 *
	 * PHP's OPcache typically caches compiled opcodes indefinitely when
	 * `opcache.validate_timestamps=0` (common in production deployments).
	 * Overwriting a .php file without invalidating its cache leaves the
	 * remote executing stale opcodes that reference now-changed classes,
	 * methods, or include paths - the most common cause of the "critical
	 * error" WSOD that breaks large-site sync pushes at the plugin phase.
	 *
	 * Called unconditionally after every successful file write; the
	 * extension + function_exists() checks keep it cheap when OPcache is
	 * not installed.
	 *
	 * @param string $full_path Absolute path to the PHP file.
	 * @return void
	 */
	private function invalidate_opcache_for_php( $full_path ) {
		if ( '.php' !== substr( $full_path, -4 ) ) {
			return;
		}
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return;
		}
		@opcache_invalidate( $full_path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Delete files from a scope directory
	 *
	 * @param array  $file_paths Array of relative file paths.
	 * @param string $scope      File scope.
	 * @return array|WP_Error Result with files_deleted.
	 */
	public function delete_files( $file_paths, $scope ) {
		$base_dir = $this->get_scope_base_dir( $scope );
		if ( is_wp_error( $base_dir ) ) {
			return $base_dir;
		}

		$files_deleted = 0;
		$base_real     = realpath( $base_dir );

		if ( false === $base_real ) {
			return new WP_Error( 'invalid_base', __( 'Invalid base directory.', 'admin-site-enhancements' ) );
		}

		foreach ( $file_paths as $relative_path ) {
			$relative_path = $this->sanitize_relative_path( $relative_path );
			if ( empty( $relative_path ) ) {
				continue;
			}

			$full_path = $base_dir . '/' . $relative_path;
			$real_path = realpath( $full_path );

			if ( false === $real_path || 0 !== strpos( $real_path, $base_real ) ) {
				continue;
			}

			if ( is_file( $real_path ) ) {
				wp_delete_file( $real_path );
				$files_deleted++;
			}
		}

		return array(
			'files_deleted' => $files_deleted,
		);
	}

	/**
	 * Pull files from a remote site
	 *
	 * @param string   $sync_id           Sync session ID.
	 * @param string   $rest_url          Remote REST URL.
	 * @param string   $secret_key        Remote secret key.
	 * @param array    $scopes            File scopes to pull.
	 * @param array    $options           Sync options (filters, exclusions).
	 * @param callable $progress_callback Progress callback.
	 * @return array|WP_Error Result summary.
	 */
	public function pull_files( $sync_id, $rest_url, $secret_key, $scopes, $options, $progress_callback = null, $cursor = array(), $should_yield = null ) {
		$sync = new ASENHA_Site_Backup_Sync();

		$filters = isset( $options['file_filters'] ) ? (array) $options['file_filters'] : array();

		// Step 1: Get remote manifest.
		// Uses the retry-aware helper so a transient 5xx / truncated response
		// does not nuke the whole sync, and passes sync_id so the remote can
		// serve a cached manifest to successive worker respawns.
		$manifest_response = $this->request_remote_manifest_with_retry( $sync, $sync_id, $rest_url, $secret_key, $scopes, $filters );

		if ( is_wp_error( $manifest_response ) ) {
			return $manifest_response;
		}

		$remote_manifest = isset( $manifest_response['manifest'] ) ? $manifest_response['manifest'] : array();

		// Step 2: Generate local manifest for comparison.
		$local_manifest_result = $this->generate_manifest( $scopes, $filters );
		$local_manifest = is_array( $local_manifest_result ) ? $local_manifest_result['files'] : array();

		// Step 3: Compute delta.
		$delta = $this->compute_delta( $remote_manifest, $local_manifest );

		$files_to_transfer = array_merge( $delta['new_files'], $delta['changed_files'] );
		$total_files       = count( $files_to_transfer );

		// Seed from the prior respawn's per-scope runtime snapshot (stashed
		// in the cursor by execute_phase_files()). Without this, a scope
		// that was fully processed by an earlier worker is re-initialized
		// with files_transferred=0 on the next respawn; if the resume
		// guard then skips it (because cursor.scope has advanced), the
		// final build_scope_result_summary() would report "0 of N" and
		// incorrectly flag it as a partial transfer.
		$prior_snapshot = ( is_array( $cursor ) && isset( $cursor['files_scope_runtime'] ) && is_array( $cursor['files_scope_runtime'] ) )
			? $cursor['files_scope_runtime']
			: array();

		$scope_runtime = $this->initialize_scope_runtime( $scopes, $filters, $remote_manifest, $files_to_transfer, $prior_snapshot );

		// Running totals also pick up prior respawn's cumulative counters
		// so the top-level files_count / bytes_transferred aggregates stay
		// accurate in the terminal return payload.
		$files_transferred = 0;
		$total_bytes       = 0;
		$prior_attachment_id_map = isset( $cursor['media_attachment_id_map'] ) && is_array( $cursor['media_attachment_id_map'] )
			? $cursor['media_attachment_id_map']
			: ( isset( $cursor['result']['media_attachment_id_map'] ) && is_array( $cursor['result']['media_attachment_id_map'] )
				? $cursor['result']['media_attachment_id_map']
				: ( isset( $cursor['files']['media_attachment_id_map'] ) && is_array( $cursor['files']['media_attachment_id_map'] ) ? $cursor['files']['media_attachment_id_map'] : array() ) );
		$attachment_id_map = ! empty( $prior_attachment_id_map )
			? $this->normalize_attachment_id_map( $prior_attachment_id_map )
			: array();
		foreach ( $scope_runtime as $scope_state ) {
			if ( ! is_array( $scope_state ) || empty( $scope_state['active'] ) ) {
				continue;
			}
			$files_transferred += isset( $scope_state['files_transferred'] ) ? (int) $scope_state['files_transferred'] : 0;
			$total_bytes       += isset( $scope_state['bytes_transferred'] ) ? (int) $scope_state['bytes_transferred'] : 0;
		}

		if ( 0 === $total_files ) {
			if ( in_array( 'media', (array) $scopes, true ) && $this->should_register_media_attachments( 'media', $options ) ) {
				$attachment_id_map = $this->reconcile_media_attachment_records(
					$sync,
					'pull',
					$remote_manifest,
					$rest_url,
					$secret_key,
					$options,
					$attachment_id_map
				);
			}
			if ( is_callable( $progress_callback ) ) {
				$initial_progress = $this->build_scope_progress_payload( $scope_runtime, $scopes, 'pull' );
				call_user_func( $progress_callback, array(
					'progress'     => 100,
					'message'      => __( 'Files are already in sync.', 'admin-site-enhancements' ),
					'sub_progress' => array(),
					'components'   => $initial_progress['components'],
				) );
			}
			$this->invalidate_remote_manifest_cache( $sync, $sync_id, $rest_url, $secret_key );
			return array(
				'files_count'       => $files_transferred,
				'bytes_transferred' => $total_bytes,
				'scopes'            => $this->build_scope_result_summary( $scope_runtime ),
				'attachment_id_map' => $attachment_id_map,
			);
		}

		// Step 4: Transfer files in batches, grouped by scope.
		$files_by_scope = array();
		foreach ( $files_to_transfer as $file ) {
			$scope = isset( $file['scope'] ) ? $file['scope'] : 'media';
			$files_by_scope[ $scope ][] = $file;
		}

		// Resume position from cursor. Each worker pass recomputes manifest + delta;
		// paths already mirrored (same scope, path, size on both sides) drop out of
		// the delta so we do not replay every batch after a yield. Only completed
		// scopes before resume_scope are skipped here; remaining work is whatever
		// the latest delta still lists.
		$files_cursor = ( is_array( $cursor ) && isset( $cursor['files'] ) && is_array( $cursor['files'] ) )
			? $cursor['files']
			: array();
		$resume_scope = isset( $files_cursor['scope'] ) ? (string) $files_cursor['scope'] : '';
		$yield_check  = is_callable( $should_yield ) ? $should_yield : null;

		$scope_keys           = array_keys( $files_by_scope );
		$resume_scope_index   = 0;
		if ( '' !== $resume_scope ) {
			$found = array_search( $resume_scope, $scope_keys, true );
			if ( false !== $found ) {
				$resume_scope_index = (int) $found;
			}
		}

		$scope_index_pos = -1;
		foreach ( $files_by_scope as $scope => $scope_files ) {
			$scope_index_pos++;

			// Skip scopes the previous worker has already finished.
			if ( $scope_index_pos < $resume_scope_index ) {
				continue;
			}

			$batches = $this->build_file_batches( $scope_files, $scope );
			$force_single_file_mode = false;

			foreach ( $batches as $annotated_batch ) {
				if ( $sync->is_cancelled( $sync_id ) ) {
					return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
				}

				$batch       = isset( $annotated_batch['files'] ) ? $annotated_batch['files'] : $annotated_batch;
				$plugin_dir  = isset( $annotated_batch['plugin_dir'] ) ? (string) $annotated_batch['plugin_dir'] : '';
				$is_plugin_last = ! empty( $annotated_batch['is_plugin_last'] );

				if ( $force_single_file_mode ) {
					$fallback_result   = $this->retry_pull_batch_individually( $sync, $scope, $batch, $rest_url, $secret_key, $scope_runtime, $options, $sync_id );
					$files_transferred += $fallback_result['files_written'];
					$total_bytes       += $fallback_result['bytes_written'];
					$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, isset( $fallback_result['attachment_id_map'] ) ? $fallback_result['attachment_id_map'] : array() );
				} else {
					$file_paths = array_column( $batch, 'relative_path' );
					$this->mark_scope_batch_attempt( $scope_runtime, $scope );
					$write_result = $this->request_pull_batch_write( $sync, $scope, $file_paths, $rest_url, $secret_key, $options, $sync_id, $plugin_dir, $is_plugin_last );

					if ( is_wp_error( $write_result ) ) {
						$error_message = $write_result->get_error_message();
						$this->mark_scope_batch_failure( $scope_runtime, $scope, $error_message );
						if ( $this->is_likely_payload_too_large( $error_message ) ) {
							$force_single_file_mode = true;
						}
						$this->logger->log( 'sync', 'warning', __( 'File batch download failed', 'admin-site-enhancements' ), array(
							'scope'      => $scope,
							'batch_size' => count( $batch ),
							'error'      => $error_message,
						) );

						$fallback_result   = $this->retry_pull_batch_individually( $sync, $scope, $batch, $rest_url, $secret_key, $scope_runtime, $options, $sync_id );
						$files_transferred += $fallback_result['files_written'];
						$total_bytes       += $fallback_result['bytes_written'];
						$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, isset( $fallback_result['attachment_id_map'] ) ? $fallback_result['attachment_id_map'] : array() );
					} else {
						$written_files      = isset( $write_result['files_written'] ) ? (int) $write_result['files_written'] : 0;
						$written_bytes      = isset( $write_result['bytes_written'] ) ? (int) $write_result['bytes_written'] : 0;
						$files_transferred += $written_files;
						$total_bytes       += $written_bytes;
						$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, isset( $write_result['attachment_id_map'] ) ? $write_result['attachment_id_map'] : array() );
						$this->apply_scope_batch_progress( $scope_runtime, $scope, $batch, $written_files, $written_bytes );
					}
				}

				if ( is_callable( $progress_callback ) ) {
					$progress_payload = $this->build_scope_progress_payload( $scope_runtime, $scopes, 'pull', $scope );
					call_user_func( $progress_callback, array(
						'progress'     => $progress_payload['progress'],
						'message'      => $progress_payload['message'],
						'sub_progress' => $progress_payload['sub_progress'],
						'components'   => $progress_payload['components'],
						'cursor_delta' => array(
							'scope'             => $scope,
							'files_transferred' => $files_transferred,
							'bytes_transferred' => $total_bytes,
							'media_attachment_id_map' => $attachment_id_map,
						),
					) );
				}

				if ( null !== $yield_check && call_user_func( $yield_check ) ) {
					return array(
						'yield'  => true,
						'cursor' => array(
							'files' => array(
								'scope'             => $scope,
								'files_transferred' => $files_transferred,
								'bytes_transferred' => $total_bytes,
								'media_attachment_id_map' => $attachment_id_map,
							),
							// Carry the per-scope runtime snapshot forward
							// so the next respawn's initialize_scope_runtime()
							// preserves cumulative counters for scopes the
							// resume guard will skip.
							'files_scope_runtime' => $this->build_scope_runtime_snapshot( $scope_runtime ),
						),
					);
				}
			}
		}

		// A partial delta can contain one changed file while the remaining
		// scoped media paths are already present locally. Reconcile the full
		// scoped manifest after all writes so ACF Gallery/Image/File values
		// receive a source-to-destination ID map for unchanged attachments too.
		if ( in_array( 'media', (array) $scopes, true ) && $this->should_register_media_attachments( 'media', $options ) ) {
			$attachment_id_map = $this->reconcile_media_attachment_records(
				$sync,
				'pull',
				$remote_manifest,
				$rest_url,
				$secret_key,
				$options,
				$attachment_id_map,
				true
			);
		}

		// Step 5: Optionally delete files that no longer exist on source.
		if ( ! empty( $options['delete_orphaned'] ) && ! empty( $delta['deleted_files'] ) ) {
			$deleted_by_scope = array();
			foreach ( $delta['deleted_files'] as $file ) {
				$scope = isset( $file['scope'] ) ? $file['scope'] : 'media';
				$deleted_by_scope[ $scope ][] = $file['relative_path'];
			}

			foreach ( $deleted_by_scope as $scope => $paths ) {
				$this->delete_files( $paths, $scope );
			}
		}

		$this->invalidate_remote_manifest_cache( $sync, $sync_id, $rest_url, $secret_key );

		// Pull destination is local: final OPcache reset after plugin
		// writes closes out any lingering stale opcodes from partial
		// autoload graphs.
		if ( in_array( 'plugins', (array) $scopes, true ) && function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		return array(
			'files_count'       => $files_transferred,
			'bytes_transferred' => $total_bytes,
			'scopes'            => $this->build_scope_result_summary( $scope_runtime ),
			'attachment_id_map' => $attachment_id_map,
		);
	}

	/**
	 * Push files to a remote site
	 *
	 * @param string   $sync_id           Sync session ID.
	 * @param string   $rest_url          Remote REST URL.
	 * @param string   $secret_key        Remote secret key.
	 * @param array    $scopes            File scopes to push.
	 * @param array    $options           Sync options.
	 * @param callable $progress_callback Progress callback.
	 * @return array|WP_Error Result summary.
	 */
	public function push_files( $sync_id, $rest_url, $secret_key, $scopes, $options, $progress_callback = null, $cursor = array(), $should_yield = null ) {
		$sync = new ASENHA_Site_Backup_Sync();

		$filters = isset( $options['file_filters'] ) ? (array) $options['file_filters'] : array();

		// Step 1: Generate local manifest.
		$local_manifest_result = $this->generate_manifest( $scopes, $filters );
		$local_manifest        = $local_manifest_result['files'];

		$resuming_mid_phase = false;
		if ( is_array( $cursor ) ) {
			$resuming_mid_phase = (
				( isset( $cursor['files_scope_runtime'] ) && is_array( $cursor['files_scope_runtime'] ) && ! empty( $cursor['files_scope_runtime'] ) )
				|| ( isset( $cursor['files'] ) && is_array( $cursor['files'] ) && isset( $cursor['files']['scope'] ) && '' !== (string) $cursor['files']['scope'] )
			);
		}

		// Step 2: Get remote manifest for comparison.
		// Uses the retry-aware helper so a transient 5xx / truncated response
		// does not nuke the whole sync, and passes sync_id so the remote can
		// serve a cached manifest to successive worker respawns.
		// After a yielded worker resumes, bypass cache so Delta reflects writes
		// landed on this destination (`fresh` on Push target).
		$manifest_response = $this->request_remote_manifest_with_retry( $sync, $sync_id, $rest_url, $secret_key, $scopes, $filters, $resuming_mid_phase );

		if ( is_wp_error( $manifest_response ) ) {
			return new WP_Error(
				'manifest_request_failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Could not retrieve remote file manifest: %s', 'admin-site-enhancements' ),
					$manifest_response->get_error_message()
				)
			);
		}

		$remote_manifest = array();
		if ( isset( $manifest_response['manifest'] ) ) {
			$remote_manifest = $manifest_response['manifest'];
		}

		// Step 3: Compute delta (local is source, remote is destination).
		$delta = $this->compute_delta( $local_manifest, $remote_manifest );

		$files_to_transfer = array_merge( $delta['new_files'], $delta['changed_files'] );
		$total_files       = count( $files_to_transfer );

		// Seed from the prior respawn's per-scope runtime snapshot (stashed
		// in the cursor by execute_phase_files()). Without this, a scope
		// that was fully pushed by an earlier worker is re-initialized
		// with files_transferred=0 on the next respawn; if the resume
		// guard then skips it (because cursor.scope has advanced), the
		// final build_scope_result_summary() would report "0 of N" and
		// incorrectly flag it as a partial transfer.
		$prior_snapshot = ( is_array( $cursor ) && isset( $cursor['files_scope_runtime'] ) && is_array( $cursor['files_scope_runtime'] ) )
			? $cursor['files_scope_runtime']
			: array();

		$scope_runtime = $this->initialize_scope_runtime( $scopes, $filters, $local_manifest, $files_to_transfer, $prior_snapshot );

		// Running totals also pick up prior respawn's cumulative counters
		// so the top-level files_count / bytes_transferred aggregates stay
		// accurate in the terminal return payload.
		$files_transferred = 0;
		$total_bytes       = 0;
		$prior_attachment_id_map = isset( $cursor['media_attachment_id_map'] ) && is_array( $cursor['media_attachment_id_map'] )
			? $cursor['media_attachment_id_map']
			: ( isset( $cursor['result']['media_attachment_id_map'] ) && is_array( $cursor['result']['media_attachment_id_map'] )
				? $cursor['result']['media_attachment_id_map']
				: ( isset( $cursor['files']['media_attachment_id_map'] ) && is_array( $cursor['files']['media_attachment_id_map'] ) ? $cursor['files']['media_attachment_id_map'] : array() ) );
		$attachment_id_map = ! empty( $prior_attachment_id_map )
			? $this->normalize_attachment_id_map( $prior_attachment_id_map )
			: array();
		foreach ( $scope_runtime as $scope_state ) {
			if ( ! is_array( $scope_state ) || empty( $scope_state['active'] ) ) {
				continue;
			}
			$files_transferred += isset( $scope_state['files_transferred'] ) ? (int) $scope_state['files_transferred'] : 0;
			$total_bytes       += isset( $scope_state['bytes_transferred'] ) ? (int) $scope_state['bytes_transferred'] : 0;
		}

		if ( 0 === $total_files ) {
			if ( in_array( 'media', (array) $scopes, true ) && $this->should_register_media_attachments( 'media', $options ) ) {
				$attachment_id_map = $this->reconcile_media_attachment_records(
					$sync,
					'push',
					$local_manifest,
					$rest_url,
					$secret_key,
					$options,
					$attachment_id_map
				);
			}
			if ( is_callable( $progress_callback ) ) {
				$initial_progress = $this->build_scope_progress_payload( $scope_runtime, $scopes, 'push' );
				call_user_func( $progress_callback, array(
					'progress'     => 100,
					'message'      => __( 'Files are already in sync.', 'admin-site-enhancements' ),
					'sub_progress' => array(),
					'components'   => $initial_progress['components'],
				) );
			}
			$this->invalidate_remote_manifest_cache( $sync, $sync_id, $rest_url, $secret_key );
			return array(
				'files_count'       => $files_transferred,
				'bytes_transferred' => $total_bytes,
				'scopes'            => $this->build_scope_result_summary( $scope_runtime ),
				'attachment_id_map' => $attachment_id_map,
			);
		}

		// Step 4: Push files in batches.
		$files_by_scope = array();
		foreach ( $files_to_transfer as $file ) {
			$scope = isset( $file['scope'] ) ? $file['scope'] : 'media';
			$files_by_scope[ $scope ][] = $file;
		}

		// Resume position from cursor. Each worker pass recomputes manifest + delta;
		// paths already mirrored (same scope, path, size on both sides) drop out of
		// the delta so we do not replay every batch after a yield. Only completed
		// scopes before resume_scope are skipped here; remaining work is whatever
		// the latest delta still lists.
		$files_cursor = ( is_array( $cursor ) && isset( $cursor['files'] ) && is_array( $cursor['files'] ) )
			? $cursor['files']
			: array();
		$resume_scope = isset( $files_cursor['scope'] ) ? (string) $files_cursor['scope'] : '';
		$yield_check  = is_callable( $should_yield ) ? $should_yield : null;

		$scope_keys         = array_keys( $files_by_scope );
		$resume_scope_index = 0;
		if ( '' !== $resume_scope ) {
			$found = array_search( $resume_scope, $scope_keys, true );
			if ( false !== $found ) {
				$resume_scope_index = (int) $found;
			}
		}

		$batch_errors      = 0;
		$total_batches     = 0;
		$first_batch_error = '';

		$scope_index_pos = -1;
		foreach ( $files_by_scope as $scope => $scope_files ) {
			$scope_index_pos++;

			if ( $scope_index_pos < $resume_scope_index ) {
				continue;
			}

			$batches = $this->build_file_batches( $scope_files, $scope );
			$force_single_file_mode = false;

			foreach ( $batches as $annotated_batch ) {
				if ( $sync->is_cancelled( $sync_id ) ) {
					return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
				}

				$batch       = isset( $annotated_batch['files'] ) ? $annotated_batch['files'] : $annotated_batch;
				$plugin_dir  = isset( $annotated_batch['plugin_dir'] ) ? (string) $annotated_batch['plugin_dir'] : '';
				$is_plugin_last = ! empty( $annotated_batch['is_plugin_last'] );

				$total_batches++;
				if ( $force_single_file_mode ) {
					$fallback_result   = $this->retry_push_batch_individually( $sync, $scope, $batch, $rest_url, $secret_key, $scope_runtime, $options, $sync_id );
					$files_transferred += $fallback_result['files_written'];
					$total_bytes       += $fallback_result['bytes_written'];
					$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, isset( $fallback_result['attachment_id_map'] ) ? $fallback_result['attachment_id_map'] : array() );
					if ( count( $batch ) !== $fallback_result['files_written'] ) {
						$batch_errors++;
						if ( empty( $first_batch_error ) && ! empty( $fallback_result['first_error'] ) ) {
							$first_batch_error = $fallback_result['first_error'];
						}
					}
				} else {
					$file_paths = array_column( $batch, 'relative_path' );
					$this->mark_scope_batch_attempt( $scope_runtime, $scope );
					$write_result = $this->request_push_batch_write( $sync, $scope, $file_paths, $rest_url, $secret_key, $options, $sync_id, $plugin_dir, $is_plugin_last );

					if ( is_wp_error( $write_result ) ) {
						$error_message = $write_result->get_error_message();
						$this->mark_scope_batch_failure( $scope_runtime, $scope, $error_message );
						if ( $this->is_likely_payload_too_large( $error_message ) ) {
							$force_single_file_mode = true;
						}
						$this->logger->log( 'sync', 'warning', __( 'File batch push failed', 'admin-site-enhancements' ), array(
							'scope'      => $scope,
							'batch_size' => count( $batch ),
							'error'      => $error_message,
						) );

						$fallback_result   = $this->retry_push_batch_individually( $sync, $scope, $batch, $rest_url, $secret_key, $scope_runtime, $options, $sync_id );
						$files_transferred += $fallback_result['files_written'];
						$total_bytes       += $fallback_result['bytes_written'];
						$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, isset( $fallback_result['attachment_id_map'] ) ? $fallback_result['attachment_id_map'] : array() );

						if ( count( $batch ) !== $fallback_result['files_written'] ) {
							$batch_errors++;
							if ( empty( $first_batch_error ) ) {
								$first_batch_error = ! empty( $fallback_result['first_error'] ) ? $fallback_result['first_error'] : $error_message;
							}
						}
					} else {
						$written_files      = isset( $write_result['files_written'] ) ? (int) $write_result['files_written'] : 0;
						$written_bytes      = isset( $write_result['bytes_written'] ) ? (int) $write_result['bytes_written'] : 0;
						$files_transferred += $written_files;
						$total_bytes       += $written_bytes;
						$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, isset( $write_result['attachment_id_map'] ) ? $write_result['attachment_id_map'] : array() );
						$this->apply_scope_batch_progress( $scope_runtime, $scope, $batch, $written_files, $written_bytes );
					}
				}

				if ( is_callable( $progress_callback ) ) {
					$progress_payload = $this->build_scope_progress_payload( $scope_runtime, $scopes, 'push', $scope );
					call_user_func( $progress_callback, array(
						'progress'     => $progress_payload['progress'],
						'message'      => $progress_payload['message'],
						'sub_progress' => $progress_payload['sub_progress'],
						'components'   => $progress_payload['components'],
						'cursor_delta' => array(
							'scope'             => $scope,
							'files_transferred' => $files_transferred,
							'bytes_transferred' => $total_bytes,
							'media_attachment_id_map' => $attachment_id_map,
						),
					) );
				}

				if ( null !== $yield_check && call_user_func( $yield_check ) ) {
					return array(
						'yield'  => true,
						'cursor' => array(
							'files' => array(
								'scope'             => $scope,
								'files_transferred' => $files_transferred,
								'bytes_transferred' => $total_bytes,
								'media_attachment_id_map' => $attachment_id_map,
							),
							// Carry the per-scope runtime snapshot forward
							// so the next respawn's initialize_scope_runtime()
							// preserves cumulative counters for scopes the
							// resume guard will skip.
							'files_scope_runtime' => $this->build_scope_runtime_snapshot( $scope_runtime ),
						),
					);
				}
			}
		}

		// All batches failed -- likely an auth or connectivity issue.
		if ( $total_batches > 0 && $batch_errors === $total_batches ) {
			return new WP_Error(
				'all_file_batches_failed',
				sprintf(
					/* translators: %s: specific error detail */
					__( 'All file transfer batches failed (%s).', 'admin-site-enhancements' ),
					$first_batch_error
				)
			);
		}

		// Reconcile unchanged scoped media after a partial push as well as the
		// files written in individual batches.
		if ( in_array( 'media', (array) $scopes, true ) && $this->should_register_media_attachments( 'media', $options ) ) {
			$attachment_id_map = $this->reconcile_media_attachment_records(
				$sync,
				'push',
				$local_manifest,
				$rest_url,
				$secret_key,
				$options,
				$attachment_id_map,
				true
			);
		}

		// Step 5: Optionally delete orphaned files on remote.
		if ( ! empty( $options['delete_orphaned'] ) && ! empty( $delta['deleted_files'] ) ) {
			$deleted_by_scope = array();
			foreach ( $delta['deleted_files'] as $file ) {
				$scope = isset( $file['scope'] ) ? $file['scope'] : 'media';
				$deleted_by_scope[ $scope ][] = $file['relative_path'];
			}

			foreach ( $deleted_by_scope as $scope => $paths ) {
				$sync->remote_request(
					'files/delete-batch',
					array(
						'file_paths' => $paths,
						'scope'      => $scope,
					),
					$rest_url,
					$secret_key
				);
			}
		}

		$this->invalidate_remote_manifest_cache( $sync, $sync_id, $rest_url, $secret_key );

		// Push destination is remote: ask it to flush OPcache once more
		// as the final coherence guarantee between the just-written files
		// and whatever runs next in the sync flow.
		if ( in_array( 'plugins', (array) $scopes, true ) ) {
			$this->invalidate_remote_opcache( $sync, $rest_url, $secret_key );
		}

		return array(
			'files_count'       => $files_transferred,
			'bytes_transferred' => $total_bytes,
			'scopes'            => $this->build_scope_result_summary( $scope_runtime ),
			'attachment_id_map' => $attachment_id_map,
		);
	}

	/**
	 * Request and write one pull batch.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param string                  $scope      Scope name.
	 * @param array                   $file_paths Relative file paths.
	 * @param string                  $rest_url   Remote REST URL.
	 * @param string                  $secret_key Remote secret key.
	 * @param array                   $options    Sync options.
	 * @param string                  $sync_id    Optional sync operation ID.
	 * @return array|WP_Error
	 */
	private function request_pull_batch_write( $sync, $scope, $file_paths, $rest_url, $secret_key, $options = array(), $sync_id = '' , $plugin_dir = '', $is_plugin_last = false ) {
		$request_body = wp_json_encode( array(
			'file_paths' => array_values( $file_paths ),
			'scope'      => $scope,
		) );
		if ( false === $request_body ) {
			return new WP_Error( 'pull_batch_encode_failed', __( 'Could not encode pull batch payload.', 'admin-site-enhancements' ) );
		}

		// Pull direction: the destination (us) is the writer, so we apply
		// the OPcache reset locally after unpack. $plugin_dir /
		// $is_plugin_last drive that local reset; they are not sent to the
		// remote (the remote is just the reader).
		$raw_payload = $sync->remote_raw_request(
			'files/batch',
			$request_body,
			$rest_url,
			$secret_key,
			array( 'Content-Type' => 'application/json' )
		);
		if ( is_wp_error( $raw_payload ) ) {
			return $raw_payload;
		}

		$write_result = $this->unpack_and_write_files( $raw_payload, $scope, $sync_id );
		if ( is_wp_error( $write_result ) ) {
			return $write_result;
		}

		// Plugin-boundary OPcache reset on the local (pull destination)
		// side: when we just landed the final batch for a plugin, reset
		// OPcache so any transitively-cached admin/bootstrap opcodes
		// referencing that plugin are dropped before the next request.
		if ( $is_plugin_last && 'plugins' === $scope && function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$written_files = isset( $write_result['files_written'] ) ? absint( $write_result['files_written'] ) : 0;
		$written_bytes = isset( $write_result['bytes_written'] ) ? absint( $write_result['bytes_written'] ) : 0;
		$written_paths = isset( $write_result['written_paths'] ) && is_array( $write_result['written_paths'] )
			? $this->normalize_media_relative_paths( $write_result['written_paths'] )
			: array();
		if ( $written_files <= 0 ) {
			return new WP_Error( 'pull_batch_empty_write', __( 'Pull batch completed with no written files.', 'admin-site-enhancements' ) );
		}

		$attachment_id_map = array();
		if ( $this->should_register_media_attachments( $scope, $options ) && ! empty( $written_paths ) ) {
			$source_records = $this->fetch_remote_media_attachment_records( $sync, $written_paths, $rest_url, $secret_key );
			if ( is_wp_error( $source_records ) ) {
				$this->logger->log( 'sync', 'warning', __( 'Could not fetch source attachment records for pull batch', 'admin-site-enhancements' ), array(
					'scope' => $scope,
					'error' => $source_records->get_error_message(),
				) );
				$source_records = array();
			}

			$apply_result = $this->apply_media_attachment_records( $written_paths, $source_records, true );
			if ( is_array( $apply_result ) && isset( $apply_result['attachment_id_map'] ) && is_array( $apply_result['attachment_id_map'] ) ) {
				$attachment_id_map = $apply_result['attachment_id_map'];
			}
			if ( is_wp_error( $apply_result ) ) {
				$this->logger->log( 'sync', 'warning', __( 'Could not register media attachments after pull batch', 'admin-site-enhancements' ), array(
					'scope' => $scope,
					'error' => $apply_result->get_error_message(),
				) );
			}
		}

		return array(
			'files_written' => $written_files,
			'bytes_written' => $written_bytes,
			'written_paths' => $written_paths,
			'attachment_id_map' => $attachment_id_map,
		);
	}

	/**
	 * Retry a failed pull batch as per-file requests.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync          Sync helper.
	 * @param string                  $scope         Scope name.
	 * @param array                   $batch         Batch files.
	 * @param string                  $rest_url      Remote REST URL.
	 * @param string                  $secret_key    Remote secret key.
	 * @param array                   $scope_runtime Scope runtime state (by reference).
	 * @param array                   $options       Sync options.
	 * @param string                  $sync_id       Optional sync operation ID.
	 * @return array
	 */
	private function retry_pull_batch_individually( $sync, $scope, $batch, $rest_url, $secret_key, &$scope_runtime, $options = array(), $sync_id = '' ) {
		$result = array(
			'files_written' => 0,
			'bytes_written' => 0,
			'first_error'   => '',
			'attachment_id_map' => array(),
		);

		foreach ( $batch as $file ) {
			$relative_path = isset( $file['relative_path'] ) ? (string) $file['relative_path'] : '';
			if ( empty( $relative_path ) ) {
				$this->mark_scope_batch_attempt( $scope_runtime, $scope );
				$this->mark_scope_batch_failure( $scope_runtime, $scope, __( 'Missing relative file path.', 'admin-site-enhancements' ) );
				continue;
			}

			$this->mark_scope_batch_attempt( $scope_runtime, $scope );
			$single_result = $this->request_pull_batch_write( $sync, $scope, array( $relative_path ), $rest_url, $secret_key, $options, $sync_id );
			if ( is_wp_error( $single_result ) ) {
				$error_message = $single_result->get_error_message();
				if ( empty( $result['first_error'] ) ) {
					$result['first_error'] = $error_message;
				}
				$this->mark_scope_batch_failure( $scope_runtime, $scope, $error_message );
				$this->logger->log( 'sync', 'warning', __( 'Single-file pull fallback failed', 'admin-site-enhancements' ), array(
					'scope' => $scope,
					'file'  => $relative_path,
					'error' => $error_message,
				) );
				continue;
			}

			$written_files = isset( $single_result['files_written'] ) ? absint( $single_result['files_written'] ) : 0;
			$written_bytes = isset( $single_result['bytes_written'] ) ? absint( $single_result['bytes_written'] ) : 0;
			$result['files_written'] += $written_files;
			$result['bytes_written'] += $written_bytes;
			$result['attachment_id_map'] = $this->merge_attachment_id_maps(
				$result['attachment_id_map'],
				isset( $single_result['attachment_id_map'] ) ? $single_result['attachment_id_map'] : array()
			);
			$this->apply_scope_batch_progress( $scope_runtime, $scope, array( $file ), $written_files, $written_bytes );
		}

		return $result;
	}

	/**
	 * Request one push batch write and validate response.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param string                  $scope      Scope name.
	 * @param array                   $file_paths Relative file paths.
	 * @param string                  $rest_url   Remote REST URL.
	 * @param string                  $secret_key Remote secret key.
	 * @param array                   $options    Sync options.
	 * @param string                  $sync_id    Optional sync operation ID.
	 * @return array|WP_Error
	 */
	private function request_push_batch_write( $sync, $scope, $file_paths, $rest_url, $secret_key, $options = array(), $sync_id = '', $plugin_dir = '', $is_plugin_last = false ) {
		$payload = $this->pack_files_for_transfer( $file_paths, $scope );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$sync_id = $this->sanitize_sync_operation_id( $sync_id );
		$headers = array(
			'X-ASE-Scope' => $scope,
		);
		if ( '' !== $sync_id ) {
			$headers['X-ASE-Sync-ID'] = $sync_id;
		}

		// When the batch finishes a plugin's file set, tell the remote so
		// it can issue a per-plugin opcache_reset() before the next batch
		// of a different plugin arrives. The plugin_dir header is primarily
		// observability; the Is-Plugin-Last header is what triggers reset.
		if ( 'plugins' === $scope && '' !== $plugin_dir ) {
			$headers['X-ASE-Plugin-Dir'] = $plugin_dir;
		}
		if ( 'plugins' === $scope && $is_plugin_last ) {
			$headers['X-ASE-Plugin-Boundary'] = '1';
		}

		$push_response = $sync->remote_raw_request(
			'files/receive-batch',
			$payload,
			$rest_url,
			$secret_key,
			$headers
		);
		if ( is_wp_error( $push_response ) ) {
			return $push_response;
		}

		$resp_data = json_decode( $push_response, true );
		if ( ! is_array( $resp_data ) || ! isset( $resp_data['files_written'] ) ) {
			$json_error = function_exists( 'json_last_error_msg' ) ? json_last_error_msg() : '';
			$preview    = sanitize_text_field( substr( (string) $push_response, 0, 120 ) );

			return new WP_Error(
				'invalid_push_batch_response',
				sprintf(
					/* translators: 1: JSON error, 2: response preview */
					__( 'Push batch response is invalid or missing files_written. JSON error: %1$s. Response preview: %2$s', 'admin-site-enhancements' ),
					$json_error,
					$preview
				)
			);
		}

		$written_files = absint( $resp_data['files_written'] );
		$written_bytes = isset( $resp_data['bytes_written'] ) ? absint( $resp_data['bytes_written'] ) : 0;
		if ( $written_files <= 0 ) {
			return new WP_Error( 'push_batch_empty_write', __( 'Push batch completed with no written files.', 'admin-site-enhancements' ) );
		}

		$attachment_id_map = array();
		if ( $this->should_register_media_attachments( $scope, $options ) ) {
			$registration_result = $this->push_media_attachment_records_to_remote( $sync, $file_paths, $rest_url, $secret_key );
			if ( is_wp_error( $registration_result ) ) {
				$this->logger->log( 'sync', 'warning', __( 'Could not apply media attachment records on destination', 'admin-site-enhancements' ), array(
					'scope' => $scope,
					'error' => $registration_result->get_error_message(),
				) );
			} elseif ( is_array( $registration_result ) && isset( $registration_result['attachment_id_map'] ) && is_array( $registration_result['attachment_id_map'] ) ) {
				$attachment_id_map = $registration_result['attachment_id_map'];
			}
		}

		return array(
			'files_written' => min( count( $file_paths ), $written_files ),
			'bytes_written' => $written_bytes,
			'attachment_id_map' => $attachment_id_map,
		);
	}

	/**
	 * Retry a failed push batch file-by-file with chunk support.
	 *
	 * @param string $scope         Scope name.
	 * @param array  $batch         Batch files.
	 * @param string $rest_url      Remote REST URL.
	 * @param string $secret_key    Remote secret key.
	 * @param array  $scope_runtime Scope runtime state (by reference).
	 * @param array  $options       Sync options.
	 * @param string $sync_id       Optional sync operation ID.
	 * @return array
	 */
	private function retry_push_batch_individually( $sync, $scope, $batch, $rest_url, $secret_key, &$scope_runtime, $options = array(), $sync_id = '' ) {
		$result = array(
			'files_written' => 0,
			'bytes_written' => 0,
			'first_error'   => '',
			'attachment_id_map' => array(),
		);

		foreach ( $batch as $file ) {
			$relative_path = isset( $file['relative_path'] ) ? (string) $file['relative_path'] : '';
			if ( empty( $relative_path ) ) {
				$this->mark_scope_batch_attempt( $scope_runtime, $scope );
				$this->mark_scope_batch_failure( $scope_runtime, $scope, __( 'Missing relative file path.', 'admin-site-enhancements' ) );
				continue;
			}

			$this->mark_scope_batch_attempt( $scope_runtime, $scope );
			$single_result = $this->transfer_large_file( $relative_path, $scope, 'push', $rest_url, $secret_key );
			if ( is_wp_error( $single_result ) ) {
				$error_message = $single_result->get_error_message();
				if ( empty( $result['first_error'] ) ) {
					$result['first_error'] = $error_message;
				}
				$this->mark_scope_batch_failure( $scope_runtime, $scope, $error_message );
				$this->logger->log( 'sync', 'warning', __( 'Single-file push fallback failed', 'admin-site-enhancements' ), array(
					'scope' => $scope,
					'file'  => $relative_path,
					'error' => $error_message,
				) );
				continue;
			}

			$written_bytes = isset( $single_result['bytes_transferred'] ) ? absint( $single_result['bytes_transferred'] ) : 0;
			if ( 0 === $written_bytes && isset( $file['size'] ) ) {
				$written_bytes = absint( $file['size'] );
			}

			$result['files_written']++;
			$result['bytes_written'] += $written_bytes;
			$this->apply_scope_batch_progress( $scope_runtime, $scope, array( $file ), 1, $written_bytes );

			if ( $this->should_register_media_attachments( $scope, $options ) ) {
				$registration_result = $this->push_media_attachment_records_to_remote( $sync, array( $relative_path ), $rest_url, $secret_key );
				if ( is_wp_error( $registration_result ) ) {
					$this->logger->log( 'sync', 'warning', __( 'Could not apply media attachment record for pushed file', 'admin-site-enhancements' ), array(
						'scope' => $scope,
						'file'  => $relative_path,
						'error' => $registration_result->get_error_message(),
					) );
				} elseif ( is_array( $registration_result ) && isset( $registration_result['attachment_id_map'] ) ) {
					$result['attachment_id_map'] = $this->merge_attachment_id_maps( $result['attachment_id_map'], $registration_result['attachment_id_map'] );
				}
			}
		}

		return $result;
	}

	/**
	 * Detect likely request-size failures.
	 *
	 * @param string $error_message Error message text.
	 * @return bool
	 */
	private function is_likely_payload_too_large( $error_message ) {
		$error_message = strtolower( (string) $error_message );

		return (bool) preg_match( '/(413|payload too large|request entity too large|content length exceeded|post too large)/', $error_message );
	}

	/**
	 * Initialize per-scope runtime state for granular progress updates.
	 *
	 * @param array $scopes            Active scopes.
	 * @param array $filters           File filters.
	 * @param array $source_manifest   Source manifest files.
	 * @param array $files_to_transfer Files selected for transfer.
	 * @param array $prior_snapshot    Optional snapshot of prior respawn's
	 *                                 per-scope state (see
	 *                                 `build_scope_runtime_snapshot()`).
	 *                                 When provided, its counters are carried
	 *                                 forward so scopes fully processed by an
	 *                                 earlier worker retain their correct
	 *                                 `files_transferred` / `bytes_transferred`
	 *                                 even if this respawn's resume logic
	 *                                 skips them.
	 * @return array
	 */
	private function initialize_scope_runtime( $scopes, $filters, $source_manifest, $files_to_transfer, $prior_snapshot = array() ) {
		$runtime      = array();
		$known_scopes = array( 'media', 'themes', 'plugins', 'other_wp_content' );
		$active_scopes = array();

		foreach ( (array) $scopes as $scope ) {
			$scope = sanitize_key( $scope );
			if ( in_array( $scope, $known_scopes, true ) ) {
				$active_scopes[] = $scope;
			}
		}

		$active_scopes = array_values( array_unique( $active_scopes ) );

		if ( ! is_array( $prior_snapshot ) ) {
			$prior_snapshot = array();
		}

		foreach ( $known_scopes as $scope ) {
			$is_active = in_array( $scope, $active_scopes, true );
			if ( ! $is_active ) {
				$runtime[ $scope ] = array(
					'active'                  => false,
					'status'                  => 'skipped',
					'progress'                => 0,
					'total_files'             => 0,
					'total_bytes'             => 0,
					'files_transferred'       => 0,
					'bytes_transferred'       => 0,
					'attempted_batches'       => 0,
					'successful_batches'      => 0,
					'failed_batches'          => 0,
					'last_error'              => '',
					'entities_total'          => 0,
					'entities_completed_base' => 0,
					'changed_entities'        => array(),
					'processed_entities'      => array(),
				);
				continue;
			}

			$scope_source_files = array_values(
				array_filter(
					$source_manifest,
					function( $file ) use ( $scope ) {
						return isset( $file['scope'] ) && $scope === $file['scope'];
					}
				)
			);
			$scope_transfer_files = array_values(
				array_filter(
					$files_to_transfer,
					function( $file ) use ( $scope ) {
						return isset( $file['scope'] ) && $scope === $file['scope'];
					}
				)
			);

			$delta_file_count = count( $scope_transfer_files );
			// Sum the byte size of the files this scope actually needs to
			// transfer (delta between source and destination manifest), so
			// the intra-phase progress bar scales 0->100 over those bytes
			// even on incremental syncs where the delta is much smaller
			// than the manifest total. This is more UX-accurate than the
			// file-count ratio we used previously, and distinct from the
			// preparing-phase sync_weights[scope]['bytes'] (which sums
			// full-manifest size and is used by the overall aggregator
			// to weight each phase's share of the job).
			$delta_bytes = 0;
			foreach ( $scope_transfer_files as $transfer_file ) {
				if ( isset( $transfer_file['size'] ) ) {
					$delta_bytes += (int) $transfer_file['size'];
				}
			}
			$changed_entities = $this->collect_scope_entities( $scope_transfer_files, $scope );
			$entities_total   = $this->get_scope_entity_total( $scope, $filters, $scope_source_files );

			if ( $entities_total < count( $changed_entities ) ) {
				$entities_total = count( $changed_entities );
			}

			// Merge the prior respawn's snapshot (if any) so previously
			// completed work continues to count. Prior counters carry
			// forward verbatim.
			//
			// Totals take the running max across prior totals, prior
			// transferred counts, and the current delta count. We cannot
			// add `prior_files_transferred + delta_file_count` because
			// overlapping entries can still appear across respawns while the
			// prior snapshot already credits work (e.g. transient manifest skew
			// or mid-transfer retries). Adding them would double-count: e.g.
			// media 19 prior_transferred + 19 overlapping delta -> total=38,
			// which then makes append_scope_failures_to_result() flag a bogus
			// "19 of 38 partial transfer" error even when every file landed.
			$prior = ( isset( $prior_snapshot[ $scope ] ) && is_array( $prior_snapshot[ $scope ] ) ) ? $prior_snapshot[ $scope ] : array();
			$prior_files_transferred = isset( $prior['files_transferred'] ) ? (int) $prior['files_transferred'] : 0;
			$prior_bytes_transferred = isset( $prior['bytes_transferred'] ) ? (int) $prior['bytes_transferred'] : 0;
			$prior_total_files       = isset( $prior['total_files'] ) ? (int) $prior['total_files'] : 0;
			$prior_total_bytes       = isset( $prior['total_bytes'] ) ? (int) $prior['total_bytes'] : 0;
			$prior_attempted_batches = isset( $prior['attempted_batches'] ) ? (int) $prior['attempted_batches'] : 0;
			$prior_successful_batches = isset( $prior['successful_batches'] ) ? (int) $prior['successful_batches'] : 0;
			$prior_failed_batches    = isset( $prior['failed_batches'] ) ? (int) $prior['failed_batches'] : 0;
			$prior_last_error        = isset( $prior['last_error'] ) ? (string) $prior['last_error'] : '';
			$prior_entities_total    = isset( $prior['entities_total'] ) ? (int) $prior['entities_total'] : 0;
			$prior_entities_base     = isset( $prior['entities_completed_base'] ) ? (int) $prior['entities_completed_base'] : 0;
			$prior_changed_entities  = ( isset( $prior['changed_entities'] ) && is_array( $prior['changed_entities'] ) ) ? $prior['changed_entities'] : array();
			$prior_processed_entities = ( isset( $prior['processed_entities'] ) && is_array( $prior['processed_entities'] ) ) ? $prior['processed_entities'] : array();

			$total_files = max(
				$prior_total_files,
				$prior_files_transferred,
				$delta_file_count
			);
			$total_bytes = max(
				$prior_total_bytes,
				$prior_bytes_transferred,
				$delta_bytes
			);

			$merged_changed_entities = array_merge(
				$prior_changed_entities,
				array_fill_keys( $changed_entities, true )
			);

			$entities_total = max( $entities_total, $prior_entities_total );
			if ( $entities_total < count( $merged_changed_entities ) ) {
				$entities_total = count( $merged_changed_entities );
			}

			$entities_completed_base = max(
				$prior_entities_base,
				$entities_total - count( $merged_changed_entities )
			);
			if ( $entities_completed_base < 0 ) {
				$entities_completed_base = 0;
			}

			$files_transferred = min( $prior_files_transferred, $total_files );
			$bytes_transferred = min( $prior_bytes_transferred, $total_bytes );

			// Compute progress: prefer byte-weighted, fall back to file
			// ratio. Keep status tied to the same progress value so the UI
			// cannot report a completed scope while byte totals are still
			// catching up across respawns.
			if ( $total_bytes > 0 ) {
				$progress = round( ( $bytes_transferred / $total_bytes ) * 100, 2 );
			} elseif ( $total_files > 0 ) {
				$progress = round( ( $files_transferred / $total_files ) * 100, 2 );
			} else {
				$progress = 100;
			}

			$status = ( $progress >= 100 ) ? 'completed' : 'running';

			$runtime[ $scope ] = array(
				'active'                  => true,
				'status'                  => $status,
				'progress'                => $progress,
				'total_files'             => $total_files,
				'total_bytes'             => $total_bytes,
				'files_transferred'       => $files_transferred,
				'bytes_transferred'       => $bytes_transferred,
				'attempted_batches'       => $prior_attempted_batches,
				'successful_batches'      => $prior_successful_batches,
				'failed_batches'          => $prior_failed_batches,
				'last_error'              => $prior_last_error,
				'entities_total'          => $entities_total,
				'entities_completed_base' => $entities_completed_base,
				'changed_entities'        => $merged_changed_entities,
				'processed_entities'      => $prior_processed_entities,
			);
		}

		return $runtime;
	}

	/**
	 * Build per-scope progress payload used by the sync orchestrator.
	 *
	 * @param array  $scope_runtime Runtime state by scope.
	 * @param array  $scopes        Active scopes.
	 * @param string $direction     Sync direction: pull|push.
	 * @param string $current_scope Optional. Most recently updated scope.
	 * @return array
	 */
	private function build_scope_progress_payload( $scope_runtime, $scopes, $direction, $current_scope = '' ) {
		$known_scopes  = array( 'media', 'themes', 'plugins', 'other_wp_content' );
		$components    = array();
		$active_count  = 0;
		$progress_sum  = 0;
		$active_scopes = array();

		foreach ( (array) $scopes as $scope ) {
			$scope = sanitize_key( $scope );
			if ( in_array( $scope, $known_scopes, true ) ) {
				$active_scopes[] = $scope;
			}
		}

		$active_scopes = array_values( array_unique( $active_scopes ) );

		foreach ( $known_scopes as $scope ) {
			$state    = isset( $scope_runtime[ $scope ] ) ? $scope_runtime[ $scope ] : array();
			$is_active = in_array( $scope, $active_scopes, true );

			$component = array(
				'active'            => $is_active,
				'status'            => $is_active ? 'running' : 'skipped',
				'progress'          => $is_active ? 0 : 0,
				'current_files'     => 0,
				'total_files'       => 0,
				'files_transferred' => 0,
				'bytes_transferred' => 0,
			);

			if ( $is_active ) {
				$component['status']            = isset( $state['status'] ) ? (string) $state['status'] : 'running';
				$component['progress']          = isset( $state['progress'] ) ? (float) $state['progress'] : 0;
				$component['current_files']     = isset( $state['files_transferred'] ) ? (int) $state['files_transferred'] : 0;
				$component['total_files']       = isset( $state['total_files'] ) ? (int) $state['total_files'] : 0;
				$component['files_transferred'] = isset( $state['files_transferred'] ) ? (int) $state['files_transferred'] : 0;
				$component['bytes_transferred'] = isset( $state['bytes_transferred'] ) ? (int) $state['bytes_transferred'] : 0;

				if ( in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
					$entities_total = isset( $state['entities_total'] ) ? (int) $state['entities_total'] : 0;
					$entities_done  = isset( $state['entities_completed_base'] ) ? (int) $state['entities_completed_base'] : 0;
					$entities_done += isset( $state['processed_entities'] ) && is_array( $state['processed_entities'] ) ? count( $state['processed_entities'] ) : 0;
					$entities_done = min( $entities_total, max( 0, $entities_done ) );

					if ( 'completed' === $component['status'] ) {
						$entities_done = $entities_total;
					}

					$component['entities_completed'] = $entities_done;
					$component['entities_total']     = $entities_total;
				}

				$progress_sum += (float) $component['progress'];
				$active_count++;
			}

			$components[ $scope ] = $component;
		}

		$overall_progress = ( $active_count > 0 ) ? round( $progress_sum / $active_count, 2 ) : 100;
		$sub_progress     = array();
		$message          = __( 'Syncing files...', 'admin-site-enhancements' );

		$current_scope = sanitize_key( $current_scope );
		if ( ! empty( $current_scope ) && isset( $components[ $current_scope ] ) && ! empty( $components[ $current_scope ]['active'] ) ) {
			$current_component = $components[ $current_scope ];
			$sub_progress      = array(
				'scope'            => $current_scope,
				'current_files'    => (int) $current_component['current_files'],
				'total_files'      => (int) $current_component['total_files'],
				'files_transferred' => (int) $current_component['files_transferred'],
				'bytes_transferred' => (int) $current_component['bytes_transferred'],
			);

			if ( isset( $current_component['entities_completed'] ) && isset( $current_component['entities_total'] ) ) {
				$sub_progress['entities_completed'] = (int) $current_component['entities_completed'];
				$sub_progress['entities_total']     = (int) $current_component['entities_total'];
			}

			$action = ( 'pull' === $direction ) ? __( 'Pulling', 'admin-site-enhancements' ) : __( 'Pushing', 'admin-site-enhancements' );

			if (
				(int) $current_component['total_files'] > 0
				&& (int) $current_component['current_files'] >= (int) $current_component['total_files']
				&& (float) $current_component['progress'] < 100
			) {
				$message = sprintf(
					/* translators: 1: action verb, 2: scope label, 3: total files, 4: transfer progress percentage */
					__( '%1$s %2$s: finishing transfer after %3$d files (%4$d%% by size)', 'admin-site-enhancements' ),
					$action,
					$this->get_scope_progress_label( $current_scope ),
					(int) $current_component['total_files'],
					(int) floor( (float) $current_component['progress'] )
				);
			} elseif ( (int) $current_component['total_files'] > 0 ) {
				$message = sprintf(
					/* translators: 1: action verb, 2: scope label, 3: current files, 4: total files */
					__( '%1$s %2$s: %3$d of %4$d files', 'admin-site-enhancements' ),
					$action,
					$this->get_scope_progress_label( $current_scope ),
					(int) $current_component['current_files'],
					(int) $current_component['total_files']
				);
			} else {
				$message = sprintf(
					/* translators: 1: action verb, 2: scope label */
					__( '%1$s %2$s: no file changes detected', 'admin-site-enhancements' ),
					$action,
					$this->get_scope_progress_label( $current_scope )
				);
			}
		}

		return array(
			'progress'     => $overall_progress,
			'message'      => $message,
			'sub_progress' => $sub_progress,
			'components'   => $components,
		);
	}

	/**
	 * Apply one batch result to scope runtime state.
	 *
	 * @param array  $scope_runtime Runtime state array (by reference).
	 * @param string $scope         Scope name.
	 * @param array  $batch         Batch files.
	 * @param int    $files_written Files written in this batch.
	 * @param int    $bytes_written Bytes written in this batch.
	 * @return void
	 */
	private function apply_scope_batch_progress( &$scope_runtime, $scope, $batch, $files_written, $bytes_written ) {
		$scope = sanitize_key( $scope );
		if ( ! isset( $scope_runtime[ $scope ] ) || empty( $scope_runtime[ $scope ]['active'] ) ) {
			return;
		}

		$state = $scope_runtime[ $scope ];

		$files_written = max( 0, (int) $files_written );
		$bytes_written = max( 0, (int) $bytes_written );

		$state['files_transferred'] += $files_written;
		$state['bytes_transferred'] += $bytes_written;
		$state['successful_batches']++;

		if ( $state['total_files'] > 0 && $state['files_transferred'] > $state['total_files'] ) {
			$state['files_transferred'] = $state['total_files'];
		}

		$scope_total_bytes_cap = isset( $state['total_bytes'] ) ? (int) $state['total_bytes'] : 0;
		if ( $scope_total_bytes_cap > 0 && (int) $state['bytes_transferred'] > $scope_total_bytes_cap ) {
			$state['bytes_transferred'] = $scope_total_bytes_cap;
		}

		if ( in_array( $scope, array( 'themes', 'plugins' ), true ) && $files_written >= count( $batch ) ) {
			foreach ( $batch as $file ) {
				if ( ! is_array( $file ) || empty( $file['relative_path'] ) ) {
					continue;
				}

				$entity = $this->get_scope_entity_from_relative_path( $scope, $file['relative_path'] );
				if ( empty( $entity ) ) {
					continue;
				}

				if ( isset( $state['changed_entities'][ $entity ] ) ) {
					$state['processed_entities'][ $entity ] = true;
				}
			}
		}

		// Prefer bytes-based intra-scope progress when we know the total
		// transfer size (seeded at scope-runtime init). Byte-weighted
		// smoothing keeps the bar honest when file sizes are very uneven
		// (one 5GB video shouldn't be equal to one 1KB text file). Falls
		// back to the legacy file-count ratio when total_bytes is 0 -
		// e.g. an empty scope or a manifest that couldn't supply sizes.
		$scope_total_bytes = isset( $state['total_bytes'] ) ? (int) $state['total_bytes'] : 0;
		if ( $scope_total_bytes > 0 ) {
			$bytes_done = (int) min( $state['bytes_transferred'], $scope_total_bytes );
			$state['progress'] = round( ( $bytes_done / $scope_total_bytes ) * 100, 2 );
		} elseif ( $state['total_files'] > 0 ) {
			$state['progress'] = round( ( $state['files_transferred'] / $state['total_files'] ) * 100, 2 );
		} else {
			$state['progress'] = 100;
		}
		$state['status'] = ( $state['progress'] >= 100 ) ? 'completed' : 'running';

		$scope_runtime[ $scope ] = $state;
	}

	/**
	 * Track a scope batch attempt.
	 *
	 * @param array  $scope_runtime Runtime state (by reference).
	 * @param string $scope         Scope key.
	 * @return void
	 */
	private function mark_scope_batch_attempt( &$scope_runtime, $scope ) {
		$scope = sanitize_key( $scope );
		if ( ! isset( $scope_runtime[ $scope ] ) ) {
			return;
		}

		$scope_runtime[ $scope ]['attempted_batches']++;
	}

	/**
	 * Track a failed scope batch.
	 *
	 * @param array  $scope_runtime Runtime state (by reference).
	 * @param string $scope         Scope key.
	 * @param string $error_message Optional error context.
	 * @return void
	 */
	private function mark_scope_batch_failure( &$scope_runtime, $scope, $error_message = '' ) {
		$scope = sanitize_key( $scope );
		if ( ! isset( $scope_runtime[ $scope ] ) ) {
			return;
		}

		$scope_runtime[ $scope ]['failed_batches']++;
		if ( ! empty( $error_message ) ) {
			$scope_runtime[ $scope ]['last_error'] = sanitize_text_field( $error_message );
		}
	}

	/**
	 * Build per-scope summary included in final file sync result.
	 *
	 * @param array $scope_runtime Scope runtime state.
	 * @return array
	 */
	private function build_scope_result_summary( $scope_runtime ) {
		$summary = array();

		foreach ( array( 'media', 'themes', 'plugins', 'other_wp_content' ) as $scope ) {
			if ( ! isset( $scope_runtime[ $scope ] ) || empty( $scope_runtime[ $scope ]['active'] ) ) {
				continue;
			}

			$state = $scope_runtime[ $scope ];
			$item  = array(
				'files_count'       => isset( $state['files_transferred'] ) ? (int) $state['files_transferred'] : 0,
				'total_files'       => isset( $state['total_files'] ) ? (int) $state['total_files'] : 0,
				'bytes_transferred' => isset( $state['bytes_transferred'] ) ? (int) $state['bytes_transferred'] : 0,
				'attempted_batches' => isset( $state['attempted_batches'] ) ? (int) $state['attempted_batches'] : 0,
				'successful_batches' => isset( $state['successful_batches'] ) ? (int) $state['successful_batches'] : 0,
				'failed_batches'    => isset( $state['failed_batches'] ) ? (int) $state['failed_batches'] : 0,
				'last_error'        => isset( $state['last_error'] ) ? (string) $state['last_error'] : '',
			);
			$item['failed_files_estimate'] = max( 0, $item['total_files'] - $item['files_count'] );
			$item['has_failures']          = ( $item['failed_files_estimate'] > 0 );

			if ( in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
				$entities_total       = isset( $state['entities_total'] ) ? (int) $state['entities_total'] : 0;
				$entities_completed   = isset( $state['entities_completed_base'] ) ? (int) $state['entities_completed_base'] : 0;
				$entities_completed  += isset( $state['processed_entities'] ) && is_array( $state['processed_entities'] ) ? count( $state['processed_entities'] ) : 0;
				$entities_completed   = min( $entities_total, max( 0, $entities_completed ) );

				if ( $item['files_count'] >= $item['total_files'] ) {
					$entities_completed = $entities_total;
				}

				$item['entities_count']     = $entities_total;
				$item['entities_total']     = $entities_total;
				$item['entities_completed'] = $entities_completed;
			}

			$summary[ $scope ] = $item;
		}

		return $summary;
	}

	/**
	 * Build a portable snapshot of per-scope runtime counters.
	 *
	 * Captures the minimum state needed to resume counting across worker
	 * respawns: cumulative transfer counters, batch counters, entity
	 * tracking, and the scope totals. Consumed by `initialize_scope_runtime()`
	 * via its `$prior_snapshot` argument on subsequent respawns, so a scope
	 * that was fully processed by an earlier worker keeps contributing its
	 * correct `files_count` / `bytes_transferred` to the final
	 * `build_scope_result_summary()` even when the later respawn skips it
	 * via the `resume_scope_index` guard.
	 *
	 * @param array $scope_runtime Per-scope runtime state.
	 * @return array Snapshot keyed by scope name.
	 */
	private function build_scope_runtime_snapshot( $scope_runtime ) {
		$snapshot     = array();
		$known_scopes = array( 'media', 'themes', 'plugins', 'other_wp_content' );

		foreach ( $known_scopes as $scope ) {
			if ( ! isset( $scope_runtime[ $scope ] ) || ! is_array( $scope_runtime[ $scope ] ) ) {
				continue;
			}

			$state = $scope_runtime[ $scope ];
			if ( empty( $state['active'] ) ) {
				continue;
			}

			$snapshot[ $scope ] = array(
				'files_transferred'       => isset( $state['files_transferred'] ) ? (int) $state['files_transferred'] : 0,
				'bytes_transferred'       => isset( $state['bytes_transferred'] ) ? (int) $state['bytes_transferred'] : 0,
				'total_files'             => isset( $state['total_files'] ) ? (int) $state['total_files'] : 0,
				'total_bytes'             => isset( $state['total_bytes'] ) ? (int) $state['total_bytes'] : 0,
				'attempted_batches'       => isset( $state['attempted_batches'] ) ? (int) $state['attempted_batches'] : 0,
				'successful_batches'      => isset( $state['successful_batches'] ) ? (int) $state['successful_batches'] : 0,
				'failed_batches'          => isset( $state['failed_batches'] ) ? (int) $state['failed_batches'] : 0,
				'last_error'              => isset( $state['last_error'] ) ? (string) $state['last_error'] : '',
				'entities_total'          => isset( $state['entities_total'] ) ? (int) $state['entities_total'] : 0,
				'entities_completed_base' => isset( $state['entities_completed_base'] ) ? (int) $state['entities_completed_base'] : 0,
				'changed_entities'        => ( isset( $state['changed_entities'] ) && is_array( $state['changed_entities'] ) ) ? $state['changed_entities'] : array(),
				'processed_entities'      => ( isset( $state['processed_entities'] ) && is_array( $state['processed_entities'] ) ) ? $state['processed_entities'] : array(),
			);
		}

		return $snapshot;
	}

	/**
	 * Get selected entity total for a scope.
	 *
	 * @param string $scope           Scope name.
	 * @param array  $filters         File filters.
	 * @param array  $scope_manifest  Source scope manifest.
	 * @return int
	 */
	private function get_scope_entity_total( $scope, $filters, $scope_manifest ) {
		if ( ! in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
			return 0;
		}

		$scope_filter = isset( $filters[ $scope ] ) ? (array) $filters[ $scope ] : array();
		$filter_mode  = isset( $scope_filter['mode'] ) ? sanitize_key( $scope_filter['mode'] ) : 'all';
		$selected     = isset( $scope_filter['selected'] ) ? (array) $scope_filter['selected'] : array();
		$selected     = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_text_field', $selected )
				)
			)
		);

		if ( 'selected' === $filter_mode && ! empty( $selected ) ) {
			return count( $selected );
		}

		return count( $this->collect_scope_entities( $scope_manifest, $scope ) );
	}

	/**
	 * Collect unique top-level entities for a scope from file list.
	 *
	 * @param array  $files File list.
	 * @param string $scope Scope name.
	 * @return array
	 */
	private function collect_scope_entities( $files, $scope ) {
		if ( ! in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
			return array();
		}

		$entities = array();
		foreach ( (array) $files as $file ) {
			if ( ! is_array( $file ) || empty( $file['relative_path'] ) ) {
				continue;
			}

			$entity = $this->get_scope_entity_from_relative_path( $scope, $file['relative_path'] );
			if ( empty( $entity ) ) {
				continue;
			}

			$entities[ $entity ] = true;
		}

		return array_values( array_keys( $entities ) );
	}

	/**
	 * Get top-level entity key from a relative path.
	 *
	 * @param string $scope         Scope name.
	 * @param string $relative_path Relative file path.
	 * @return string
	 */
	private function get_scope_entity_from_relative_path( $scope, $relative_path ) {
		if ( ! in_array( $scope, array( 'themes', 'plugins' ), true ) ) {
			return '';
		}

		$relative_path = ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );
		if ( '' === $relative_path ) {
			return '';
		}

		$parts      = explode( '/', $relative_path );
		$first_part = isset( $parts[0] ) ? sanitize_text_field( $parts[0] ) : '';

		// Theme entities are always top-level directories.
		if ( 'themes' === $scope ) {
			if ( count( $parts ) < 2 ) {
				return '';
			}

			return $first_part;
		}

		// Plugin entities are top-level directories, plus valid single-file plugins.
		if ( count( $parts ) >= 2 ) {
			return $first_part;
		}

		$root_file = strtolower( $first_part );
		if ( in_array( $root_file, array( 'index.php', '.htaccess', 'web.config', 'readme.txt', 'readme.md', 'license.txt', 'license.md' ), true ) ) {
			return '';
		}

		return $first_part;
	}

	/**
	 * Determine whether media attachment registration is enabled for the scope.
	 *
	 * @param string $scope   Scope key.
	 * @param array  $options Sync options.
	 * @return bool
	 */
	private function should_register_media_attachments( $scope, $options ) {
		$scope = sanitize_key( $scope );

		return ( 'media' === $scope && ! empty( $options['register_media_attachments'] ) );
	}

	/**
	 * Sanitize sync operation ID for safe filename/header usage.
	 *
	 * @param string $sync_id Sync operation ID.
	 * @return string
	 */
	private function sanitize_sync_operation_id( $sync_id ) {
		$sync_id = sanitize_text_field( (string) $sync_id );
		$sync_id = preg_replace( '/[^A-Za-z0-9_-]/', '', $sync_id );

		return (string) $sync_id;
	}

	/**
	 * Check whether a relative media path is a source debug-log artifact.
	 *
	 * @param string $relative_path Relative media path.
	 * @return bool
	 */
	private function is_source_debug_log_artifact_path( $relative_path ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		if ( '' === $relative_path ) {
			return false;
		}

		$basename = strtolower( wp_basename( $relative_path ) );

		return (bool) preg_match( '/^source[a-z0-9_-]*_debug\.log$/', $basename );
	}

	/**
	 * Build timestamped filename for source debug-log backup artifacts.
	 *
	 * @param string $relative_path Source relative path.
	 * @param string $sync_id       Optional sync operation ID.
	 * @return string
	 */
	private function build_source_debug_log_backup_filename( $relative_path, $sync_id = '' ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		$basename      = wp_basename( $relative_path );
		$name_only     = sanitize_file_name( (string) pathinfo( $basename, PATHINFO_FILENAME ) );
		$sync_id       = $this->sanitize_sync_operation_id( $sync_id );
		$timestamp     = current_time( 'Y-m-d_H-i-s' );

		if ( '' === $name_only ) {
			$name_only = 'source_debug';
		}

		if ( '' !== $sync_id ) {
			return $name_only . '_sync_' . $sync_id . '_' . $timestamp . '.log';
		}

		return $name_only . '_' . $timestamp . '.log';
	}

	/**
	 * Write source debug-log artifact into backup directory.
	 *
	 * @param string $file_data     Binary file data.
	 * @param string $relative_path Original media relative path.
	 * @param string $sync_id       Optional sync operation ID.
	 * @return array|WP_Error
	 */
	private function write_source_debug_log_to_backup_dir( $file_data, $relative_path, $sync_id = '' ) {
		$helper = new ASENHA_Site_Backup_Helper();
		$create = $helper->create_backup_directory();
		if ( is_wp_error( $create ) ) {
			return $create;
		}

		$backup_dir = (string) $helper->get_backup_directory();
		if ( '' === $backup_dir ) {
			return new WP_Error( 'sync_debug_backup_dir_missing', __( 'Backup directory is not available for source debug log artifact.', 'admin-site-enhancements' ) );
		}

		if ( ! is_dir( $backup_dir ) && ! wp_mkdir_p( $backup_dir ) ) {
			return new WP_Error( 'sync_debug_backup_dir_create_failed', __( 'Could not create backup directory for source debug log artifact.', 'admin-site-enhancements' ) );
		}

		$filename  = $this->build_source_debug_log_backup_filename( $relative_path, $sync_id );
		$name_base = (string) pathinfo( $filename, PATHINFO_FILENAME );
		$extension = (string) pathinfo( $filename, PATHINFO_EXTENSION );
		$path      = trailingslashit( $backup_dir ) . $filename;
		$attempt   = 0;

		while ( file_exists( $path ) && $attempt < 99 ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			$attempt++;
			$path = trailingslashit( $backup_dir ) . $name_base . '_' . $attempt . ( $extension ? '.' . $extension : '' );
		}

		$written = file_put_contents( $path, $file_data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $written ) {
			return new WP_Error( 'sync_debug_backup_write_failed', __( 'Could not write source debug log artifact into backup directory.', 'admin-site-enhancements' ) );
		}

		return array(
			'path'          => $path,
			'bytes_written' => absint( $written ),
		);
	}

	/**
	 * Normalize and de-duplicate relative media paths.
	 *
	 * @param array $file_paths Relative media paths.
	 * @return array
	 */
	private function normalize_media_relative_paths( $file_paths ) {
		$normalized = array();

		foreach ( (array) $file_paths as $relative_path ) {
			$relative_path = $this->sanitize_relative_path( (string) $relative_path );
			if ( '' === $relative_path ) {
				continue;
			}

			$normalized[ $relative_path ] = true;
		}

		return array_values( array_keys( $normalized ) );
	}

	/**
	 * Fetch source attachment records for transferred media files.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param array                   $file_paths Relative media paths.
	 * @param string                  $rest_url   Source REST URL.
	 * @param string                  $secret_key Source secret key.
	 * @return array|WP_Error
	 */
	private function fetch_remote_media_attachment_records( $sync, $file_paths, $rest_url, $secret_key ) {
		$file_paths = $this->normalize_media_relative_paths( $file_paths );
		if ( empty( $file_paths ) ) {
			return array();
		}

		$response = $sync->remote_request(
			'files/attachment-records',
			array(
				'scope'      => 'media',
				'file_paths' => $file_paths,
			),
			$rest_url,
			$secret_key,
			array( 'timeout' => 120 )
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! is_array( $response ) || ( isset( $response['success'] ) && ! $response['success'] ) ) {
			return new WP_Error( 'attachment_records_invalid_response', __( 'Source attachment record response is invalid.', 'admin-site-enhancements' ) );
		}

		$records = isset( $response['records'] ) && is_array( $response['records'] ) ? $response['records'] : array();

		return $this->normalize_source_attachment_record_map( $records );
	}

	/**
	 * Push source media attachment records to destination.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync       Sync helper.
	 * @param array                   $file_paths Relative media paths.
	 * @param string                  $rest_url   Destination REST URL.
	 * @param string                  $secret_key Destination secret key.
	 * @return array|WP_Error
	 */
	private function push_media_attachment_records_to_remote( $sync, $file_paths, $rest_url, $secret_key ) {
		$file_paths = $this->normalize_media_relative_paths( $file_paths );
		if ( empty( $file_paths ) ) {
			return array(
				'processed' => 0,
			);
		}

		$records = $this->get_media_attachment_records( $file_paths );
		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$response = $sync->remote_request(
			'files/apply-attachment-records',
			array(
				'scope'            => 'media',
				'file_paths'       => $file_paths,
				'records'          => $records,
				'register_missing' => true,
			),
			$rest_url,
			$secret_key,
			array( 'timeout' => 120 )
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! is_array( $response ) || ( isset( $response['success'] ) && ! $response['success'] ) ) {
			return new WP_Error( 'apply_attachment_records_invalid_response', __( 'Destination attachment apply response is invalid.', 'admin-site-enhancements' ) );
		}

		return isset( $response['result'] ) && is_array( $response['result'] ) ? $response['result'] : array();
	}

	/**
	 * Get attachment records for media paths, keyed by relative upload path.
	 *
	 * @param array $file_paths Relative media paths.
	 * @return array|WP_Error
	 */
	public function get_media_attachment_records( $file_paths ) {
		global $wpdb;

		$file_paths = $this->normalize_media_relative_paths( $file_paths );
		if ( empty( $file_paths ) ) {
			return array();
		}

		$path_placeholders = implode( ', ', array_fill( 0, count( $file_paths ), '%s' ) );
		$post_sql          = "SELECT p.ID, p.post_title, p.post_excerpt, p.post_content, p.post_mime_type, p.post_date, p.post_date_gmt, p.post_modified, p.post_modified_gmt, pm.meta_value AS attached_file
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
			WHERE p.post_type = 'attachment' AND pm.meta_value IN ({$path_placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$post_args         = array_merge( array( '_wp_attached_file' ), $file_paths );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_rows = $wpdb->get_results( $wpdb->prepare( $post_sql, $post_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( empty( $post_rows ) ) {
			return array();
		}

		$records         = array();
		$attachment_ids  = array();
		$path_by_post_id = array();

		foreach ( $post_rows as $row ) {
			$relative_path = isset( $row['attached_file'] ) ? $this->sanitize_relative_path( (string) $row['attached_file'] ) : '';
			if ( '' === $relative_path ) {
				continue;
			}

			$attachment_id = isset( $row['ID'] ) ? absint( $row['ID'] ) : 0;
			if ( $attachment_id <= 0 ) {
				continue;
			}

			$records[ $relative_path ] = array(
				'source_attachment_id' => $attachment_id,
				'post' => array(
					'post_title'        => isset( $row['post_title'] ) ? sanitize_text_field( (string) $row['post_title'] ) : '',
					'post_excerpt'      => isset( $row['post_excerpt'] ) ? wp_kses_post( (string) $row['post_excerpt'] ) : '',
					'post_content'      => isset( $row['post_content'] ) ? wp_kses_post( (string) $row['post_content'] ) : '',
					'post_mime_type'    => isset( $row['post_mime_type'] ) ? sanitize_text_field( (string) $row['post_mime_type'] ) : '',
					'post_date'         => isset( $row['post_date'] ) ? sanitize_text_field( (string) $row['post_date'] ) : '',
					'post_date_gmt'     => isset( $row['post_date_gmt'] ) ? sanitize_text_field( (string) $row['post_date_gmt'] ) : '',
					'post_modified'     => isset( $row['post_modified'] ) ? sanitize_text_field( (string) $row['post_modified'] ) : '',
					'post_modified_gmt' => isset( $row['post_modified_gmt'] ) ? sanitize_text_field( (string) $row['post_modified_gmt'] ) : '',
				),
				'meta' => array(
					'_wp_attached_file' => $relative_path,
				),
			);

			$attachment_ids[]              = $attachment_id;
			$path_by_post_id[ $attachment_id ] = $relative_path;
		}

		$attachment_ids = array_values( array_unique( array_filter( array_map( 'absint', $attachment_ids ) ) ) );
		if ( empty( $attachment_ids ) ) {
			return $records;
		}

		$allowed_meta_keys   = $this->get_allowed_attachment_meta_keys();
		$id_placeholders     = implode( ', ', array_fill( 0, count( $attachment_ids ), '%d' ) );
		$key_placeholders    = implode( ', ', array_fill( 0, count( $allowed_meta_keys ), '%s' ) );
		$meta_sql            = "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$id_placeholders}) AND meta_key IN ({$key_placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$meta_args           = array_merge( $attachment_ids, $allowed_meta_keys );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta_rows = $wpdb->get_results( $wpdb->prepare( $meta_sql, $meta_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( empty( $meta_rows ) ) {
			return $records;
		}

		foreach ( $meta_rows as $meta_row ) {
			$post_id = isset( $meta_row['post_id'] ) ? absint( $meta_row['post_id'] ) : 0;
			if ( $post_id <= 0 || ! isset( $path_by_post_id[ $post_id ] ) ) {
				continue;
			}

			$relative_path = $path_by_post_id[ $post_id ];
			$meta_key      = isset( $meta_row['meta_key'] ) ? sanitize_key( (string) $meta_row['meta_key'] ) : '';
			if ( '' === $meta_key || ! in_array( $meta_key, $allowed_meta_keys, true ) ) {
				continue;
			}

			$meta_value = isset( $meta_row['meta_value'] ) ? maybe_unserialize( $meta_row['meta_value'] ) : '';
			if ( '_wp_attached_file' === $meta_key ) {
				$meta_value = $this->sanitize_relative_path( (string) $meta_value );
				if ( '' === $meta_value ) {
					$meta_value = $relative_path;
				}
			}

			if ( '_wp_attachment_image_alt' === $meta_key ) {
				$meta_value = sanitize_text_field( (string) $meta_value );
			}

			$records[ $relative_path ]['meta'][ $meta_key ] = $meta_value;
		}

		return $records;
	}

	/**
	 * Apply source attachment records to transferred media files.
	 *
	 * @param array $file_paths       Relative media paths.
	 * @param array $records          Source record map keyed by relative path.
	 * @param bool  $register_missing Create fallback attachments when source records are missing.
	 * @return array|WP_Error
	 */
	public function apply_media_attachment_records( $file_paths, $records = array(), $register_missing = true ) {
		$file_paths       = $this->normalize_media_relative_paths( $file_paths );
		$register_missing = (bool) $register_missing;

		if ( empty( $file_paths ) ) {
			return array(
				'processed'              => 0,
				'created'                => 0,
				'updated'                => 0,
				'existing'               => 0,
				'fallback_created'       => 0,
				'failed'                 => 0,
				'skipped_missing_file'   => 0,
				'skipped_intermediate'   => 0,
				'skipped_debug_log'      => 0,
				'source_records_used'    => 0,
				'source_records_missing' => 0,
				'attachment_id_map'      => array(),
			);
		}

		$upload_dir = wp_get_upload_dir();
		if ( empty( $upload_dir['basedir'] ) || empty( $upload_dir['baseurl'] ) ) {
			return new WP_Error( 'invalid_upload_dir', __( 'Upload directory is not available for media registration.', 'admin-site-enhancements' ) );
		}

		$records = $this->normalize_source_attachment_record_map( $records );

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$result = array(
			'processed'              => 0,
			'created'                => 0,
			'updated'                => 0,
			'existing'               => 0,
			'fallback_created'       => 0,
			'failed'                 => 0,
			'skipped_missing_file'   => 0,
			'skipped_intermediate'   => 0,
			'skipped_debug_log'      => 0,
			'source_records_used'    => 0,
			'source_records_missing' => 0,
			'attachment_id_map'      => array(),
		);
		$intermediate_lookup = $this->build_intermediate_media_path_lookup_from_records( $records );

		foreach ( $file_paths as $relative_path ) {
			$relative_path = $this->sanitize_relative_path( $relative_path );
			if ( '' === $relative_path ) {
				continue;
			}

			$result['processed']++;

			if ( $this->is_source_debug_log_artifact_path( $relative_path ) ) {
				$result['skipped_debug_log']++;
				continue;
			}

			$full_path = trailingslashit( $upload_dir['basedir'] ) . $relative_path;
			if ( ! is_file( $full_path ) ) {
				$result['skipped_missing_file']++;
				continue;
			}

			$source_record = isset( $records[ $relative_path ] ) && is_array( $records[ $relative_path ] ) ? $records[ $relative_path ] : array();
			if ( ! empty( $source_record ) ) {
				$result['source_records_used']++;
			} else {
				$result['source_records_missing']++;
			}

			$attachment_id = $this->resolve_media_attachment_id_by_path( $relative_path );
			$is_new        = ( $attachment_id <= 0 );

			if ( $is_new && empty( $source_record ) ) {
				$is_intermediate = $this->is_intermediate_media_path( $relative_path, $intermediate_lookup );
				if ( $is_intermediate ) {
					$result['skipped_intermediate']++;
					continue;
				}

				if ( ! $register_missing ) {
					continue;
				}
			}

			if ( ! $is_new ) {
				$result['existing']++;

				if ( ! empty( $source_record ) ) {
					$update_post = $this->build_attachment_postarr_from_source_record( $source_record, $full_path, $relative_path, $upload_dir['baseurl'], true );
					if ( ! empty( $update_post ) ) {
						$update_post['ID'] = $attachment_id;
						$update_result     = wp_update_post( $update_post, true );
						if ( is_wp_error( $update_result ) ) {
							$result['failed']++;
							$this->logger->log( 'sync', 'warning', __( 'Could not update existing attachment during media registration', 'admin-site-enhancements' ), array(
								'relative_path' => $relative_path,
								'error'         => $update_result->get_error_message(),
							) );
						} else {
							$result['updated']++;
						}
					}
				}
			} else {
				$postarr = $this->build_attachment_postarr_from_source_record( $source_record, $full_path, $relative_path, $upload_dir['baseurl'] );
				if ( empty( $postarr['post_title'] ) ) {
					$postarr['post_title'] = sanitize_text_field( pathinfo( wp_basename( $relative_path ), PATHINFO_FILENAME ) );
				}

				$attachment_id = wp_insert_attachment( $postarr, $full_path, 0, true );
				if ( is_wp_error( $attachment_id ) || $attachment_id <= 0 ) {
					$result['failed']++;
					$this->logger->log( 'sync', 'warning', __( 'Could not create attachment during media registration', 'admin-site-enhancements' ), array(
						'relative_path' => $relative_path,
						'error'         => is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : __( 'Unknown attachment insert failure.', 'admin-site-enhancements' ),
					) );
					continue;
				}

				$attachment_id = absint( $attachment_id );
				if ( ! empty( $source_record ) ) {
					$result['created']++;
				} else {
					$result['fallback_created']++;
				}
			}

			$source_attachment_id = isset( $source_record['source_attachment_id'] ) ? absint( $source_record['source_attachment_id'] ) : 0;
			if ( $source_attachment_id > 0 && $attachment_id > 0 ) {
				$result['attachment_id_map'][ $source_attachment_id ] = $attachment_id;
			}

			update_post_meta( $attachment_id, '_wp_attached_file', $relative_path );

			$source_meta      = isset( $source_record['meta'] ) && is_array( $source_record['meta'] ) ? $source_record['meta'] : array();
			$source_metadata  = $this->extract_attachment_meta_value( $source_meta, '_wp_attachment_metadata' );
			$source_alt_value = $this->extract_attachment_meta_value( $source_meta, '_wp_attachment_image_alt' );
			$should_update_metadata = $is_new || ! empty( $source_record );

			if ( $should_update_metadata ) {
				if ( ! empty( $source_metadata ) ) {
					wp_update_attachment_metadata( $attachment_id, $source_metadata );
				} else {
					$generated_metadata = wp_generate_attachment_metadata( $attachment_id, $full_path );
					if ( is_array( $generated_metadata ) && ! empty( $generated_metadata ) ) {
						wp_update_attachment_metadata( $attachment_id, $generated_metadata );
					}
				}
			}

			if ( null !== $source_alt_value ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( (string) $source_alt_value ) );
			}
		}

		return $result;
	}

	/**
	 * Resolve existing attachment ID by _wp_attached_file value.
	 *
	 * @param string $relative_path Relative upload path.
	 * @return int
	 */
	private function resolve_media_attachment_id_by_path( $relative_path ) {
		global $wpdb;

		$relative_path = $this->sanitize_relative_path( $relative_path );
		if ( '' === $relative_path ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachment_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
					AND pm.meta_value = %s
					AND p.post_type = 'attachment'
				ORDER BY pm.post_id DESC
				LIMIT 1",
				'_wp_attached_file',
				$relative_path
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return absint( $attachment_id );
	}

	/**
	 * Build a destination-safe attachment GUID from upload URL and relative path.
	 *
	 * @param string $base_url      Upload base URL.
	 * @param string $relative_path Relative upload path.
	 * @return string
	 */
	private function build_media_attachment_guid( $base_url, $relative_path ) {
		$relative_path = ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );
		$base_url      = untrailingslashit( (string) $base_url );

		return esc_url_raw( $base_url . '/' . $relative_path );
	}

	/**
	 * Build attachment post fields from source record with destination-safe defaults.
	 *
	 * @param array  $source_record Source attachment record.
	 * @param string $full_path     Full path on destination.
	 * @param string $relative_path Relative upload path.
	 * @param string $upload_base   Upload base URL.
	 * @param bool   $is_update     Whether this is for wp_update_post.
	 * @return array
	 */
	private function build_attachment_postarr_from_source_record( $source_record, $full_path, $relative_path, $upload_base, $is_update = false ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		$filetype      = wp_check_filetype( wp_basename( $relative_path ) );
		$mime_type     = ! empty( $filetype['type'] ) ? sanitize_text_field( (string) $filetype['type'] ) : 'application/octet-stream';
		$postarr       = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => $mime_type,
		);

		if ( ! $is_update ) {
			$postarr['guid'] = $this->build_media_attachment_guid( $upload_base, $relative_path );
		}

		$post_data = isset( $source_record['post'] ) && is_array( $source_record['post'] ) ? $source_record['post'] : array();
		if ( isset( $post_data['post_title'] ) && '' !== trim( (string) $post_data['post_title'] ) ) {
			$postarr['post_title'] = sanitize_text_field( (string) $post_data['post_title'] );
		}
		if ( isset( $post_data['post_excerpt'] ) && '' !== trim( (string) $post_data['post_excerpt'] ) ) {
			$postarr['post_excerpt'] = wp_kses_post( (string) $post_data['post_excerpt'] );
		}
		if ( isset( $post_data['post_content'] ) && '' !== trim( (string) $post_data['post_content'] ) ) {
			$postarr['post_content'] = wp_kses_post( (string) $post_data['post_content'] );
		}
		if ( isset( $post_data['post_mime_type'] ) && '' !== trim( (string) $post_data['post_mime_type'] ) ) {
			$postarr['post_mime_type'] = sanitize_text_field( (string) $post_data['post_mime_type'] );
		}

		foreach ( array( 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt' ) as $datetime_field ) {
			if ( ! isset( $post_data[ $datetime_field ] ) ) {
				continue;
			}

			$datetime_value = sanitize_text_field( (string) $post_data[ $datetime_field ] );
			if ( '' !== $datetime_value ) {
				$postarr[ $datetime_field ] = $datetime_value;
			}
		}

		if ( empty( $postarr['post_title'] ) ) {
			$postarr['post_title'] = sanitize_text_field( pathinfo( wp_basename( $full_path ), PATHINFO_FILENAME ) );
		}

		return $postarr;
	}

	/**
	 * Normalize source attachment record map keyed by relative upload path.
	 *
	 * @param array $records Raw attachment records.
	 * @return array
	 */
	/**
	 * Normalize a bounded source attachment ID map carried by resumable cursors.
	 *
	 * @param mixed $map Candidate source-to-destination attachment map.
	 * @return array
	 */
	private function normalize_attachment_id_map( $map ) {
		$normalized = array();
		if ( ! is_array( $map ) ) {
			return $normalized;
		}

		foreach ( $map as $source_id => $destination_id ) {
			$source_id      = absint( $source_id );
			$destination_id = absint( $destination_id );
			if ( $source_id > 0 && $destination_id > 0 ) {
				$normalized[ $source_id ] = $destination_id;
			}
			if ( count( $normalized ) >= 10000 ) {
				break;
			}
		}

		return $normalized;
	}

	/**
	 * Merge source-to-destination attachment IDs without allowing an unbounded cursor.
	 *
	 * @param array $existing Existing map.
	 * @param mixed $incoming New map.
	 * @return array
	 */
	private function merge_attachment_id_maps( $existing, $incoming ) {
		$merged = $this->normalize_attachment_id_map( $existing );
		$incoming = $this->normalize_attachment_id_map( $incoming );
		foreach ( $incoming as $source_id => $destination_id ) {
			$merged[ $source_id ] = $destination_id;
			if ( count( $merged ) >= 10000 ) {
				break;
			}
		}

		return $merged;
	}

	/**
	 * Extract sanitized paths for one manifest scope.
	 *
	 * @param array  $manifest File manifest entries.
	 * @param string $scope    Scope name.
	 * @return string[]
	 */
	private function get_manifest_scope_paths( $manifest, $scope ) {
		$paths = array();
		foreach ( (array) $manifest as $entry ) {
			if ( ! is_array( $entry ) || (string) $scope !== (string) ( isset( $entry['scope'] ) ? $entry['scope'] : '' ) ) {
				continue;
			}
			$path = $this->sanitize_relative_path( isset( $entry['relative_path'] ) ? $entry['relative_path'] : '' );
			if ( '' !== $path ) {
				$paths[] = $path;
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Reconcile source attachment records for a media manifest.
	 *
	 * A file delta only identifies paths that need bytes transferred. Attachment
	 * IDs, however, must be reconciled for every scoped original path because
	 * unchanged files can still have different destination attachment IDs after
	 * the database phase. The optional scoped-only flag keeps this full pass
	 * limited to the guided "used_by_posts" media mode for partial deltas.
	 *
	 * @param ASENHA_Site_Backup_Sync $sync             Sync helper.
	 * @param string                  $direction        Sync direction.
	 * @param array                   $manifest         Source-side manifest.
	 * @param string                  $rest_url          Remote REST URL.
	 * @param string                  $secret_key        Remote secret key.
	 * @param array                   $options           Sync options.
	 * @param array                   $attachment_id_map Existing source-to-destination map.
	 * @param bool                    $scoped_only       Reconcile only used-by-posts media.
	 * @return array
	 */
	private function reconcile_media_attachment_records( $sync, $direction, $manifest, $rest_url, $secret_key, $options, $attachment_id_map = array(), $scoped_only = false ) {
		$attachment_id_map = $this->normalize_attachment_id_map( $attachment_id_map );
		if ( ! $this->should_register_media_attachments( 'media', $options ) ) {
			return $attachment_id_map;
		}

		$media_filter_mode = isset( $options['file_filters']['media']['mode'] )
			? (string) $options['file_filters']['media']['mode']
			: 'all';
		if ( $scoped_only && 'used_by_posts' !== $media_filter_mode ) {
			return $attachment_id_map;
		}

		$media_paths = $this->get_manifest_scope_paths( $manifest, 'media' );
		if ( empty( $media_paths ) ) {
			return $attachment_id_map;
		}

		// Keep each signed request and SQL IN() list bounded when a selected
		// post type uses many media fields or large galleries.
		foreach ( array_chunk( $media_paths, 100 ) as $media_path_chunk ) {
			if ( 'pull' === (string) $direction ) {
				$source_records = $this->fetch_remote_media_attachment_records( $sync, $media_path_chunk, $rest_url, $secret_key );
				if ( is_wp_error( $source_records ) ) {
					$this->logger->log( 'sync', 'warning', __( 'Could not fetch source attachment records for media reconciliation', 'admin-site-enhancements' ), array(
						'error' => $source_records->get_error_message(),
					) );
					continue;
				}

				$apply_result = $this->apply_media_attachment_records( $media_path_chunk, $source_records, true );
			} else {
				$apply_result = $this->push_media_attachment_records_to_remote( $sync, $media_path_chunk, $rest_url, $secret_key );
			}

			if ( is_wp_error( $apply_result ) ) {
				$this->logger->log( 'sync', 'warning', __( 'Could not reconcile media attachment records', 'admin-site-enhancements' ), array(
					'error' => $apply_result->get_error_message(),
				) );
				continue;
			}

			if ( is_array( $apply_result ) ) {
				$source_records_missing = isset( $apply_result['source_records_missing'] ) ? (int) $apply_result['source_records_missing'] : 0;
				$fallback_created       = isset( $apply_result['fallback_created'] ) ? (int) $apply_result['fallback_created'] : 0;
				$skipped_missing_file   = isset( $apply_result['skipped_missing_file'] ) ? (int) $apply_result['skipped_missing_file'] : 0;
				$failed                 = isset( $apply_result['failed'] ) ? (int) $apply_result['failed'] : 0;

				if ( $source_records_missing > 0 || $fallback_created > 0 || $skipped_missing_file > 0 || $failed > 0 ) {
					$this->logger->log( 'sync', 'warning', __( 'Media attachment reconciliation reported incomplete source records or registration results.', 'admin-site-enhancements' ), array(
						'direction'              => (string) $direction,
						'paths'                  => count( $media_path_chunk ),
						'source_records_missing' => $source_records_missing,
						'fallback_created'       => $fallback_created,
						'skipped_missing_file'   => $skipped_missing_file,
						'failed'                 => $failed,
					) );
				}
			}

			if ( is_array( $apply_result ) && isset( $apply_result['attachment_id_map'] ) && is_array( $apply_result['attachment_id_map'] ) ) {
				$attachment_id_map = $this->merge_attachment_id_maps( $attachment_id_map, $apply_result['attachment_id_map'] );
			}
		}

		return $attachment_id_map;
	}

	private function normalize_source_attachment_record_map( $records ) {
		$normalized = array();

		foreach ( (array) $records as $path => $record ) {
			$relative_path = $this->sanitize_relative_path( (string) $path );
			if ( '' === $relative_path && is_array( $record ) && isset( $record['meta']['_wp_attached_file'] ) ) {
				$relative_path = $this->sanitize_relative_path( (string) $record['meta']['_wp_attached_file'] );
			}
			if ( '' === $relative_path ) {
				continue;
			}

			$normalized[ $relative_path ] = $this->normalize_source_attachment_record( $record, $relative_path );
		}

		return $normalized;
	}

	/**
	 * Build an intermediate-size path lookup from source attachment metadata.
	 *
	 * @param array $records Source attachment record map.
	 * @return array<string,bool>
	 */
	private function build_intermediate_media_path_lookup_from_records( $records ) {
		$lookup = array();

		foreach ( (array) $records as $relative_path => $record ) {
			$relative_path = $this->sanitize_relative_path( (string) $relative_path );
			if ( '' === $relative_path ) {
				continue;
			}

			$record_meta = isset( $record['meta'] ) && is_array( $record['meta'] ) ? $record['meta'] : array();
			$attached    = isset( $record_meta['_wp_attached_file'] ) ? $this->sanitize_relative_path( (string) $record_meta['_wp_attached_file'] ) : $relative_path;
			if ( '' === $attached ) {
				$attached = $relative_path;
			}

			$attached_dir = wp_normalize_path( dirname( $attached ) );
			if ( '.' === $attached_dir ) {
				$attached_dir = '';
			}

			$metadata = $this->extract_attachment_meta_value( $record_meta, '_wp_attachment_metadata' );
			if ( ! is_array( $metadata ) || empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
				continue;
			}

			foreach ( $metadata['sizes'] as $size_data ) {
				if ( ! is_array( $size_data ) || empty( $size_data['file'] ) ) {
					continue;
				}

				$size_filename = wp_basename( (string) $size_data['file'] );
				if ( '' === $size_filename ) {
					continue;
				}

				$candidate = '' !== $attached_dir ? trailingslashit( $attached_dir ) . $size_filename : $size_filename;
				$candidate = $this->sanitize_relative_path( $candidate );
				if ( '' === $candidate ) {
					continue;
				}

				$lookup[ $candidate ] = true;
			}
		}

		return $lookup;
	}

	/**
	 * Determine if a media path is likely an intermediate-size derivative.
	 *
	 * @param string $relative_path        Relative media path.
	 * @param array  $intermediate_lookup  Metadata-derived path lookup.
	 * @return bool
	 */
	private function is_intermediate_media_path( $relative_path, $intermediate_lookup = array() ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		if ( '' === $relative_path ) {
			return false;
		}

		if ( isset( $intermediate_lookup[ $relative_path ] ) ) {
			return true;
		}

		return $this->looks_like_intermediate_media_filename( $relative_path );
	}

	/**
	 * Heuristic fallback to detect WordPress-style intermediate filenames.
	 *
	 * Matches filenames ending with -{width}x{height} before extension.
	 *
	 * @param string $relative_path Relative media path.
	 * @return bool
	 */
	private function looks_like_intermediate_media_filename( $relative_path ) {
		$extension = strtolower( (string) pathinfo( wp_basename( (string) $relative_path ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'heic', 'heif' ), true ) ) {
			return false;
		}

		$filename = pathinfo( wp_basename( (string) $relative_path ), PATHINFO_FILENAME );
		if ( '' === $filename ) {
			return false;
		}

		return (bool) preg_match( '/-\d+x\d+$/', (string) $filename );
	}

	/**
	 * Normalize one source attachment record.
	 *
	 * @param mixed  $record        Raw attachment record.
	 * @param string $relative_path Relative upload path.
	 * @return array
	 */
	private function normalize_source_attachment_record( $record, $relative_path ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		$normalized    = array(
			'source_attachment_id' => 0,
			'post' => array(),
			'meta' => array(
				'_wp_attached_file' => $relative_path,
			),
		);

		if ( ! is_array( $record ) ) {
			return $normalized;
		}

		if ( isset( $record['source_attachment_id'] ) ) {
			$normalized['source_attachment_id'] = absint( $record['source_attachment_id'] );
		}

		if ( isset( $record['post'] ) && is_array( $record['post'] ) ) {
			$normalized['post'] = $record['post'];
		}

		$allowed_meta_keys = $this->get_allowed_attachment_meta_keys();
		if ( isset( $record['meta'] ) && is_array( $record['meta'] ) ) {
			foreach ( $record['meta'] as $meta_key => $meta_value ) {
				$meta_key = sanitize_key( (string) $meta_key );
				if ( ! in_array( $meta_key, $allowed_meta_keys, true ) ) {
					continue;
				}

				if ( '_wp_attached_file' === $meta_key ) {
					$meta_value = $this->sanitize_relative_path( (string) $meta_value );
					if ( '' === $meta_value ) {
						$meta_value = $relative_path;
					}
				}

				if ( '_wp_attachment_image_alt' === $meta_key ) {
					$meta_value = sanitize_text_field( (string) $meta_value );
				}

				$normalized['meta'][ $meta_key ] = $meta_value;
			}
		}

		return $normalized;
	}

	/**
	 * Get allowlisted attachment meta keys that can be synced.
	 *
	 * @return array
	 */
	private function get_allowed_attachment_meta_keys() {
		return array(
			'_wp_attached_file',
			'_wp_attachment_metadata',
			'_wp_attachment_image_alt',
		);
	}

	/**
	 * Extract attachment meta key value from normalized meta array.
	 *
	 * @param array  $meta     Attachment meta array.
	 * @param string $meta_key Meta key.
	 * @return mixed|null
	 */
	private function extract_attachment_meta_value( $meta, $meta_key ) {
		$meta_key = sanitize_key( (string) $meta_key );
		if ( ! is_array( $meta ) || ! array_key_exists( $meta_key, $meta ) ) {
			return null;
		}

		return $meta[ $meta_key ];
	}

	/**
	 * Get a translatable label for scope progress messages.
	 *
	 * @param string $scope Scope name.
	 * @return string
	 */
	private function get_scope_progress_label( $scope ) {
		switch ( $scope ) {
			case 'media':
				return __( 'media library', 'admin-site-enhancements' );
			case 'themes':
				return __( 'themes', 'admin-site-enhancements' );
			case 'plugins':
				return __( 'plugins', 'admin-site-enhancements' );
			case 'other_wp_content':
				return __( 'other wp-content files', 'admin-site-enhancements' );
			default:
				return sanitize_text_field( $scope );
		}
	}

	/**
	 * Get the base directory for a file scope
	 *
	 * Only returns directories within the WordPress installation to prevent
	 * arbitrary file access.
	 *
	 * @param string $scope File scope (media, themes, plugins).
	 * @return string|WP_Error Base directory path or error.
	 */
	private function get_scope_base_dir( $scope ) {
		$dir = '';

		switch ( $scope ) {
			case 'media':
				$upload_dir = wp_get_upload_dir();
				$dir = $upload_dir['basedir'];
				break;

			case 'themes':
				$dir = get_theme_root();
				break;

			case 'plugins':
				$dir = WP_PLUGIN_DIR;
				break;

			case 'other_wp_content':
				$dir = WP_CONTENT_DIR;
				break;

			default:
				return new WP_Error(
					'invalid_scope',
					sprintf(
						/* translators: %s: scope name */
						__( 'Invalid file scope: %s', 'admin-site-enhancements' ),
						$scope
					)
				);
		}

		// Safety: verify the directory is within the WordPress installation.
		$wp_root   = realpath( ABSPATH );
		$dir_real  = realpath( $dir );

		if ( false === $wp_root || false === $dir_real ) {
			// Directory may not exist yet for newly-created scopes.
			if ( ! is_dir( $dir ) ) {
				return $dir;
			}
			return new WP_Error( 'invalid_directory', __( 'Could not resolve directory path.', 'admin-site-enhancements' ) );
		}

		if ( 0 !== strpos( $dir_real, $wp_root ) ) {
			return new WP_Error( 'directory_outside_wp', __( 'Directory is outside WordPress installation.', 'admin-site-enhancements' ) );
		}

		return $dir;
	}

	/**
	 * Scan a directory recursively and return file metadata
	 *
	 * @param string $directory  Directory to scan.
	 * @param string $base_dir   Base directory for relative path computation.
	 * @param array  $exclusions Exclusion patterns (.gitignore style).
	 * @return array Array of file info arrays.
	 */
	private function scan_directory( $directory, $base_dir, $exclusions = array() ) {
		$files = array();

		if ( ! is_dir( $directory ) || ! is_readable( $directory ) ) {
			return $files;
		}

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isDir() ) {
					continue;
				}

				$full_path     = $item->getPathname();
				$relative_path = ltrim( str_replace( $base_dir, '', $full_path ), '/' );
				$relative_path = str_replace( '\\', '/', $relative_path );

				// Apply exclusion patterns.
				if ( $this->is_excluded( $relative_path, $exclusions ) ) {
					continue;
				}

				$size  = $item->getSize();
				$mtime = $item->getMTime();

				$files[] = array(
					'relative_path' => $relative_path,
					'size'          => $size,
					'mtime'         => $mtime,
					'mtime_hash'    => md5( $mtime . ':' . $size ),
				);
			}
		} catch ( Exception $e ) {
			$this->logger->log( 'sync', 'warning', __( 'Directory scan error', 'admin-site-enhancements' ), array(
				'directory' => $directory,
				'error'     => $e->getMessage(),
			) );
		}

		return $files;
	}

	/**
	 * Check if a path matches any exclusion patterns
	 *
	 * Supports .gitignore-style patterns.
	 *
	 * @param string $path       Relative file path.
	 * @param array  $exclusions Exclusion patterns.
	 * @return bool True if excluded.
	 */
	private function is_excluded( $path, $exclusions ) {
		if ( empty( $exclusions ) ) {
			return false;
		}

		foreach ( $exclusions as $pattern ) {
			$pattern = trim( $pattern );
			if ( empty( $pattern ) || '#' === $pattern[0] ) {
				continue;
			}

			// Directory pattern (ending with /).
			if ( '/' === substr( $pattern, -1 ) ) {
				$dir_pattern = rtrim( $pattern, '/' );
				if ( 0 === strpos( $path, $dir_pattern . '/' ) || false !== strpos( $path, '/' . $dir_pattern . '/' ) ) {
					return true;
				}
				continue;
			}

			// Wildcard pattern.
			if ( false !== strpos( $pattern, '*' ) ) {
				$regex = '#' . str_replace( array( '.', '*' ), array( '\\.', '.*' ), $pattern ) . '#';
				if ( preg_match( $regex, $path ) ) {
					return true;
				}
				continue;
			}

			// Exact match or path segment match.
			if ( $path === $pattern || false !== strpos( $path, '/' . $pattern ) || 0 === strpos( $path, $pattern . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Apply scope-specific filtering (active-only, selected, etc.)
	 *
	 * @param array  $files       File list.
	 * @param string $scope       Scope (themes, plugins, other_wp_content).
	 * @param string $filter_mode Mode (all, active, selected, except).
	 * @param array  $selected    Selected items.
	 * @return array Filtered file list.
	 */
	private function apply_scope_filter( $files, $scope, $filter_mode, $selected, $allowed_paths = array() ) {
		$scope = sanitize_key( $scope );

		// Media scope has its own filtering: the only supported non-default
		// behavior is the "used_by_posts" allowlist, which restricts the manifest
		// to a pre-resolved set of uploads-relative paths.
		if ( 'media' === $scope ) {
			if ( 'used_by_posts' !== $filter_mode ) {
				return $files;
			}

			$allow_lookup = array();
			foreach ( (array) $allowed_paths as $candidate ) {
				$candidate = $this->sanitize_relative_path( (string) $candidate );
				if ( '' !== $candidate ) {
					$allow_lookup[ $candidate ] = true;
				}
			}

			if ( empty( $allow_lookup ) ) {
				return array();
			}

			return array_values(
				array_filter(
					(array) $files,
					function( $file ) use ( $allow_lookup ) {
						if ( ! is_array( $file ) || empty( $file['relative_path'] ) ) {
							return false;
						}
						$relative_path = $this->sanitize_relative_path( (string) $file['relative_path'] );
						if ( '' === $relative_path ) {
							return false;
						}
						return isset( $allow_lookup[ $relative_path ] );
					}
				)
			);
		}

		if ( 'other_wp_content' === $scope ) {
			$eligible_files = array_values(
				array_filter(
					(array) $files,
					function( $file ) {
						if ( ! is_array( $file ) || empty( $file['relative_path'] ) ) {
							return false;
						}

						$relative_path = $this->sanitize_relative_path( $file['relative_path'] );
						if ( '' === $relative_path ) {
							return false;
						}

						return ! $this->is_other_wp_content_path_excluded( $relative_path );
					}
				)
			);

			if ( 'manual' !== $filter_mode ) {
				return $eligible_files;
			}

			$selection = $this->normalize_other_wp_content_selection( $selected );
			if ( empty( $selection['dirs'] ) && empty( $selection['files'] ) ) {
				return array();
			}

			return array_values(
				array_filter(
					$eligible_files,
					function( $file ) use ( $selection ) {
						$relative_path = isset( $file['relative_path'] ) ? $this->sanitize_relative_path( $file['relative_path'] ) : '';
						if ( '' === $relative_path ) {
							return false;
						}

						if ( isset( $selection['files'][ $relative_path ] ) ) {
							return true;
						}

						foreach ( $selection['dirs'] as $dir_prefix ) {
							if ( 0 === strpos( $relative_path, $dir_prefix ) ) {
								return true;
							}
						}

						return false;
					}
				)
			);
		}

		if ( 'all' === $filter_mode ) {
			return $files;
		}

		$allowed_dirs = array();

		if ( 'themes' === $scope ) {
			if ( 'active' === $filter_mode ) {
				$allowed_dirs[] = get_stylesheet();
				$template       = get_template();
				if ( $template !== get_stylesheet() ) {
					$allowed_dirs[] = $template;
				}
			} elseif ( 'selected' === $filter_mode ) {
				$allowed_dirs = $selected;
			}
		} elseif ( 'plugins' === $scope ) {
			if ( 'active' === $filter_mode ) {
				$active_plugins = get_option( 'active_plugins', array() );
				foreach ( $active_plugins as $plugin ) {
					$parts = explode( '/', $plugin );
					if ( ! empty( $parts[0] ) ) {
						$allowed_dirs[] = $parts[0];
					}
				}
			} elseif ( 'selected' === $filter_mode ) {
				$allowed_dirs = $selected;
			}
		}

		if ( 'except' === $filter_mode ) {
			return array_filter( $files, function( $file ) use ( $selected ) {
				$parts = explode( '/', $file['relative_path'] );
				return ! in_array( $parts[0], $selected, true );
			} );
		}

		if ( empty( $allowed_dirs ) ) {
			return $files;
		}

		return array_filter( $files, function( $file ) use ( $allowed_dirs ) {
			$parts = explode( '/', $file['relative_path'] );
			return in_array( $parts[0], $allowed_dirs, true );
		} );
	}

	/**
	 * Build additional scan exclusions for other_wp_content scope.
	 *
	 * @param array $exclusions Existing exclusion patterns.
	 * @return array
	 */
	private function get_other_wp_content_scan_exclusions( $exclusions ) {
		$rules = $this->get_other_wp_content_exclusion_rules();

		$merged = (array) $exclusions;
		$merged[] = 'themes/';
		$merged[] = 'plugins/';
		$merged[] = 'mu-plugins/';
		$merged[] = 'asenha-restore-progress/';
		$merged[] = 'asenha-migration-progress/';

		if ( ! empty( $rules['backup_prefix'] ) ) {
			$merged[] = $rules['backup_prefix'] . '*';
		}
		if ( ! empty( $rules['storage_prefix'] ) ) {
			$merged[] = $rules['storage_prefix'] . '*';
		}

		foreach ( $rules['excluded_dirs'] as $excluded_dir ) {
			if ( 'uploads' === $excluded_dir ) {
				continue;
			}
			$merged[] = $excluded_dir . '/';
		}

		foreach ( $rules['excluded_basenames'] as $basename ) {
			$merged[] = $basename;
		}

		$merged = array_map(
			function( $pattern ) {
				return trim( (string) $pattern );
			},
			$merged
		);

		return array_values( array_unique( array_filter( $merged ) ) );
	}

	/**
	 * Get wp-content root files that can alter WordPress bootstrap before ASE loads.
	 *
	 * These files are environment/runtime concerns, not safe regular sync
	 * payloads. Moving them during the mid-sync code phase can change DB,
	 * object-cache, or multisite bootstrap behavior before the next signed
	 * REST request reaches ASE.
	 *
	 * @return string[]
	 */
	private function get_other_wp_content_bootstrap_dropins() {
		return array(
			'advanced-cache.php',
			'blog-deleted.php',
			'blog-inactive.php',
			'blog-suspended.php',
			'db.php',
			'fatal-error-handler.php',
			'maintenance.php',
			'object-cache.php',
			'sunrise.php',
		);
	}

	/**
	 * Log bootstrap-affecting paths skipped from the other_wp_content scope.
	 *
	 * @return void
	 */
	private function log_other_wp_content_bootstrap_skips() {
		if ( $this->other_wp_content_bootstrap_skips_logged ) {
			return;
		}

		$this->other_wp_content_bootstrap_skips_logged = true;

		$skipped_paths = array();
		$wp_content    = trailingslashit( WP_CONTENT_DIR );

		foreach ( $this->get_other_wp_content_bootstrap_dropins() as $dropin ) {
			if ( file_exists( $wp_content . $dropin ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
				$skipped_paths[] = $dropin;
			}
		}

		if ( is_dir( $wp_content . 'mu-plugins' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_is_dir
			$skipped_paths[] = 'mu-plugins/';
		}

		if ( empty( $skipped_paths ) ) {
			return;
		}

		$this->logger->log( 'sync', 'debug', __( 'Skipped bootstrap-affecting wp-content paths from other files sync', 'admin-site-enhancements' ), array(
			'scope' => 'other_wp_content',
			'paths' => $skipped_paths,
		) );
	}

	/**
	 * Get cached exclusion rules for other_wp_content scope.
	 *
	 * @return array
	 */
	private function get_other_wp_content_exclusion_rules() {
		if ( is_array( $this->other_wp_content_exclusion_rules ) ) {
			return $this->other_wp_content_exclusion_rules;
		}

		$file_handler       = new ASENHA_Site_Backup_File_Handler();
		$helper             = new ASENHA_Site_Backup_Helper();
		$excluded_dirs      = array_values(
			array_filter(
				array_map( 'strtolower', (array) $file_handler->get_excluded_directories() ),
				function( $dir ) {
					return 'uploads' !== (string) $dir;
				}
			)
		);
		$excluded_basenames = array_map( 'strval', (array) $file_handler->get_excluded_files() );

		$this->other_wp_content_exclusion_rules = array(
			'excluded_dirs'      => $excluded_dirs,
			'excluded_basenames' => $excluded_basenames,
			'backup_prefix'      => strtolower( (string) $helper->get_backup_dir_prefix() ),
			'storage_prefix'     => (
				function_exists( 'asenha_site_backup_is_storage_content_included' )
				&& asenha_site_backup_is_storage_content_included()
			) ? '' : strtolower( (string) $helper->get_storage_dir_prefix() ),
		);

		return $this->other_wp_content_exclusion_rules;
	}

	/**
	 * Determine whether a wp-content relative path is excluded from other_wp_content scope.
	 *
	 * @param string $relative_path Relative path within wp-content.
	 * @return bool
	 */
	private function is_other_wp_content_path_excluded( $relative_path ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		if ( '' === $relative_path ) {
			return true;
		}

		$rules     = $this->get_other_wp_content_exclusion_rules();
		$lower_rel = strtolower( $relative_path );
		$parts     = explode( '/', $lower_rel );
		$first_seg = isset( $parts[0] ) ? (string) $parts[0] : '';

		foreach ( $parts as $segment ) {
			if ( '' !== $segment && '.' === substr( $segment, 0, 1 ) ) {
				return true;
			}
		}

		if ( in_array( $first_seg, array( 'themes', 'plugins', 'asenha-restore-progress', 'asenha-migration-progress' ), true ) ) {
			return true;
		}

		if ( 'mu-plugins' === $first_seg ) {
			return true;
		}

		if ( 1 === count( $parts ) && in_array( $first_seg, $this->get_other_wp_content_bootstrap_dropins(), true ) ) {
			return true;
		}

		// Top-level wp-content/cache only (basename `cache` was removed from merged excluded_dirs).
		if ( 'cache' === $first_seg ) {
			return true;
		}

		if ( in_array( $first_seg, $rules['excluded_dirs'], true ) ) {
			return true;
		}

		if ( ! empty( $rules['backup_prefix'] ) && 0 === strpos( $first_seg, $rules['backup_prefix'] ) ) {
			return true;
		}

		if ( ! empty( $rules['storage_prefix'] ) && 0 === strpos( $first_seg, $rules['storage_prefix'] ) ) {
			return true;
		}

		$basename = wp_basename( $relative_path );
		if ( in_array( $basename, $rules['excluded_basenames'], true ) ) {
			return true;
		}

		if ( $this->is_other_wp_content_media_library_path( $relative_path ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Check whether a wp-content relative path maps to media-library year paths.
	 *
	 * @param string $relative_path Relative path within wp-content.
	 * @return bool
	 */
	private function is_other_wp_content_media_library_path( $relative_path ) {
		$relative_path = $this->sanitize_relative_path( (string) $relative_path );
		if ( '' === $relative_path ) {
			return false;
		}

		$parts = explode( '/', strtolower( $relative_path ) );
		if ( ! isset( $parts[0] ) || 'uploads' !== $parts[0] ) {
			return false;
		}
		if ( ! isset( $parts[1] ) ) {
			return false;
		}

		return ( 1 === preg_match( '/^\d{4}$/', (string) $parts[1] ) );
	}

	/**
	 * Normalize manual selected paths for other_wp_content filtering.
	 *
	 * @param array $selected Selected paths from sync options.
	 * @return array{dirs: array, files: array}
	 */
	private function normalize_other_wp_content_selection( $selected ) {
		$normalized = array(
			'dirs'  => array(),
			'files' => array(),
		);

		foreach ( (array) $selected as $path ) {
			if ( ! is_scalar( $path ) ) {
				continue;
			}

			$raw_path     = (string) $path;
			$is_directory = ( '/' === substr( $raw_path, -1 ) );
			$clean_path   = $this->sanitize_relative_path( $raw_path );
			if ( '' === $clean_path ) {
				continue;
			}

			if ( $this->is_other_wp_content_path_excluded( $clean_path ) ) {
				continue;
			}

			if ( $is_directory ) {
				$normalized['dirs'][ rtrim( $clean_path, '/' ) . '/' ] = true;
			} else {
				$normalized['files'][ $clean_path ] = true;
			}
		}

		$normalized['dirs'] = array_values( array_keys( $normalized['dirs'] ) );

		return $normalized;
	}

	/**
	 * Build file batches that fit within the max payload size
	 *
	 * @param array $files Array of file info arrays.
	 * @return array Array of batches, each being an array of file info.
	 */
	private function build_file_batches( $files, $scope = '' ) {
		// For the plugins scope, pre-group files by top-level plugin directory
		// so that a batch is never a mix of files from two different plugins.
		// This lets the destination emit a per-plugin opcache_reset() when the
		// final batch of a plugin lands, and prevents the "plugin X half-old /
		// half-new on disk while WP tries to autoload" failure mode that
		// produces the critical-error WSOD.
		if ( 'plugins' === $scope ) {
			$groups = array();
			foreach ( $files as $file ) {
				$relative_path = isset( $file['relative_path'] ) ? (string) $file['relative_path'] : '';
				$first_segment = $this->extract_first_path_segment( $relative_path );
				$key           = '' !== $first_segment ? $first_segment : '__root__';

				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array();
				}
				$groups[ $key ][] = $file;
			}

			$all_batches = array();
			foreach ( $groups as $plugin_dir => $plugin_files ) {
				$plugin_batches   = $this->pack_files_into_batches( $plugin_files );
				$last_batch_index = count( $plugin_batches ) - 1;

				foreach ( $plugin_batches as $batch_index => $batch ) {
					$all_batches[] = array(
						'files'          => $batch,
						'plugin_dir'     => '__root__' === $plugin_dir ? '' : $plugin_dir,
						'is_plugin_last' => ( $batch_index === $last_batch_index ),
					);
				}
				unset( $groups[ $plugin_dir ] );
			}

			return $all_batches;
		}

		// Non-plugin scopes: annotate with empty plugin metadata so the
		// downstream loop can treat every batch uniformly.
		$annotated = array();
		foreach ( $this->pack_files_into_batches( $files ) as $batch ) {
			$annotated[] = array(
				'files'          => $batch,
				'plugin_dir'     => '',
				'is_plugin_last' => false,
			);
		}
		return $annotated;
	}

	/**
	 * Extract the first path segment of a relative path
	 *
	 * For `oxygen/includes/Widget.php` this returns `oxygen`. Used by the
	 * plugins-scope batcher to keep all files for a given plugin inside
	 * the same batch group.
	 *
	 * @param string $relative_path Relative file path.
	 * @return string First segment, or empty string if the path has none.
	 */
	private function extract_first_path_segment( $relative_path ) {
		$normalized = ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );
		if ( '' === $normalized ) {
			return '';
		}
		$slash_pos = strpos( $normalized, '/' );
		if ( false === $slash_pos ) {
			return $normalized;
		}
		return substr( $normalized, 0, $slash_pos );
	}

	/**
	 * Pack an ordered list of files into payload-sized batches
	 *
	 * Size-only packer extracted from the original `build_file_batches()`
	 * body so it can be reused once the plugin-scope wrapper has already
	 * grouped the files by top-level plugin directory.
	 *
	 * @param array $files Array of file info arrays.
	 * @return array Array of batches (each batch is an array of file info).
	 */
	private function pack_files_into_batches( $files ) {
		$batches       = array();
		$current_batch = array();
		$current_size  = 0;

		// Per-file overhead: 4 bytes path_len + path + 8 bytes file_size.
		foreach ( $files as $file ) {
			$file_overhead = 4 + strlen( $file['relative_path'] ) + 8 + $file['size'];

			if ( $current_size + $file_overhead > $this->max_batch_size && ! empty( $current_batch ) ) {
				$batches[]     = $current_batch;
				$current_batch = array();
				$current_size  = 0;
			}

			// Single file larger than max batch: send alone.
			if ( $file_overhead > $this->max_batch_size ) {
				if ( ! empty( $current_batch ) ) {
					$batches[]     = $current_batch;
					$current_batch = array();
					$current_size  = 0;
				}
				$batches[] = array( $file );
				continue;
			}

			$current_batch[] = $file;
			$current_size   += $file_overhead;
		}

		if ( ! empty( $current_batch ) ) {
			$batches[] = $current_batch;
		}

		return $batches;
	}

	/**
	 * Transfer a single large file in chunks
	 *
	 * When a file exceeds the batch payload size, it must be split into
	 * multiple requests and reassembled on the destination.
	 *
	 * @param string $relative_path Relative file path.
	 * @param string $scope         File scope.
	 * @param string $direction     'push' or 'pull'.
	 * @param string $rest_url      Remote REST URL.
	 * @param string $secret_key    Remote secret key.
	 * @return array|WP_Error Result with bytes_transferred or error.
	 */
	public function transfer_large_file( $relative_path, $scope, $direction, $rest_url, $secret_key ) {
		$base_dir = $this->get_scope_base_dir( $scope );
		if ( is_wp_error( $base_dir ) ) {
			return $base_dir;
		}

		$sync = new ASENHA_Site_Backup_Sync();

		if ( 'push' === $direction ) {
			$full_path = $base_dir . '/' . $relative_path;
			$real_path = realpath( $full_path );
			$real_base = realpath( $base_dir );

			if ( false === $real_path || false === $real_base || 0 !== strpos( $real_path, $real_base ) ) {
				return new WP_Error( 'invalid_path', __( 'Invalid file path.', 'admin-site-enhancements' ) );
			}

			$file_size  = filesize( $real_path );
			$chunk_size = max( 262144, $this->max_batch_size - 1024 ); // Leave room for headers.
			$offset     = 0;

			$handle = fopen( $real_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $handle ) {
				return new WP_Error( 'file_read_failed', __( 'Could not open file for reading.', 'admin-site-enhancements' ) );
			}

			$total_sent = 0;
			$chunk_num  = 0;

			while ( $offset < $file_size ) {
				$chunk_data = fread( $handle, $chunk_size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk_data ) {
					break;
				}

				$chunk_len = strlen( $chunk_data );
				$chunk_num++;

				// Pack as a single-file envelope.
				$path_bytes = $relative_path;
				$payload    = pack( 'N', strlen( $path_bytes ) ) . $path_bytes . pack( 'J', $chunk_len ) . $chunk_data;

				// Is this the final chunk that seals the file? The remote
				// only renames the staging `.part` into place when this
				// header is set to 1, so partial chunked uploads never leave
				// a truncated destination file visible to WP's bootstrap.
				$is_final_chunk = ( $offset + $chunk_len ) >= $file_size;

				$response = $sync->remote_raw_request(
					'files/receive-batch',
					$payload,
					$rest_url,
					$secret_key,
					array(
						'X-ASE-Scope'       => $scope,
						'X-ASE-Chunk-Num'    => (string) $chunk_num,
						'X-ASE-Chunk-Offset' => (string) $offset,
						'X-ASE-File-Size'    => (string) $file_size,
						'X-ASE-Append'       => $offset > 0 ? '1' : '0',
						'X-ASE-File-Complete' => $is_final_chunk ? '1' : '0',
					)
				);

				if ( is_wp_error( $response ) ) {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					return $response;
				}

				$offset     += $chunk_len;
				$total_sent += $chunk_len;
			}

			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return array( 'bytes_transferred' => $total_sent );
		}

		// Pull direction: request the file in chunks from remote.
		// For simplicity, use the standard batch approach but request just this file.
		$payload = $this->pack_files_for_transfer( array( $relative_path ), $scope );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		return array( 'bytes_transferred' => strlen( $payload ) );
	}

	/**
	 * Sanitize a relative file path to prevent traversal attacks
	 *
	 * @param string $path Relative path.
	 * @return string Sanitized path or empty string if invalid.
	 */
	private function sanitize_relative_path( $path ) {
		$path = str_replace( '\\', '/', $path );
		$path = ltrim( $path, '/' );

		// Reject paths with directory traversal.
		if ( false !== strpos( $path, '..' ) || false !== strpos( $path, './' ) ) {
			return '';
		}

		// Reject absolute paths.
		if ( preg_match( '#^[a-zA-Z]:#', $path ) ) {
			return '';
		}

		return $path;
	}
}
