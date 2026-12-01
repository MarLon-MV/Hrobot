<?php
/**
 * Site Backup Sync Fatal Recorder
 *
 * Captures fatal errors that occur during our `sync/*` REST requests and
 * persists them to a size-capped log file, so the source side can retrieve
 * the exact file:line of any remote WP bootstrap fatal via `/sync/health`.
 * Without this, a bootstrap fatal on the destination surfaces as a generic
 * "critical error on this website" WSOD HTML with no diagnostics.
 *
 * @since 8.7.0
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync_Fatal_Recorder
 */
class ASENHA_Site_Backup_Sync_Fatal_Recorder {

	/**
	 * Maximum log file size in bytes before it is rotated to `.1`.
	 */
	const MAX_LOG_BYTES = 65536; // 64 KB.

	/**
	 * Whether the shutdown function for the current request has been registered.
	 *
	 * @var bool
	 */
	private static $armed = false;

	/**
	 * Arm the fatal recorder for the current REST request if it is one of ours.
	 *
	 * Hooked on `rest_api_init` very early, so it runs for every REST
	 * dispatch. It only installs the shutdown handler when the request
	 * actually carries our `X-ASE-Sync` / signature headers - otherwise
	 * every unrelated REST call would pay the shutdown-function cost.
	 *
	 * @return void
	 */
	public static function arm() {
		if ( self::$armed ) {
			return;
		}

		$is_ours = isset( $_SERVER['HTTP_X_ASE_SIG'] )
			|| isset( $_SERVER['HTTP_X_ASE_SYNC'] )
			|| isset( $_SERVER['HTTP_X_ASE_SYNC_ID'] );
		if ( ! $is_ours ) {
			// Also detect URL-path membership for our namespace - some
			// callers (e.g. health probes) may lack an X-ASE-Sync header
			// but still hit /ase/v1/sync/*.
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
			if ( false === strpos( $uri, '/ase/v1/sync/' ) && false === strpos( $uri, '/ase/v1/sync%2F' ) ) {
				return;
			}
		}

		self::$armed = true;
		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
	}

	/**
	 * Shutdown handler: if a fatal occurred, append a JSON record to the log.
	 *
	 * @return void
	 */
	public static function on_shutdown() {
		$err = error_get_last();
		if ( empty( $err ) || ! isset( $err['type'] ) ) {
			return;
		}

		$fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
		if ( 0 === ( ( (int) $err['type'] ) & $fatal_types ) ) {
			return;
		}

		$record = array(
			'ts'          => time(),
			'type'        => (int) $err['type'],
			'message'     => isset( $err['message'] ) ? (string) $err['message'] : '',
			'file'        => isset( $err['file'] ) ? (string) $err['file'] : '',
			'line'        => isset( $err['line'] ) ? (int) $err['line'] : 0,
			'request_uri' => isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '',
			'sync_id'     => isset( $_SERVER['HTTP_X_ASE_SYNC_ID'] ) ? (string) $_SERVER['HTTP_X_ASE_SYNC_ID'] : '',
		);

		self::append_record( $record );
	}

	/**
	 * Read the most recent fatal records from the log
	 *
	 * @param int $max Maximum records to return.
	 * @return array<int,array> Parsed records newest-first.
	 */
	public static function read_recent( $max = 5 ) {
		$max = max( 1, (int) $max );
		$log_path = self::get_log_path();
		if ( '' === $log_path || ! file_exists( $log_path ) ) {
			return array();
		}

		$raw = @file_get_contents( $log_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $raw || '' === $raw ) {
			return array();
		}

		$lines   = preg_split( '/\r?\n/', $raw );
		$lines   = is_array( $lines ) ? array_values( array_filter( $lines, 'strlen' ) ) : array();
		$recent  = array_slice( $lines, -1 * $max );
		$records = array();
		foreach ( array_reverse( $recent ) as $line ) {
			$decoded = json_decode( $line, true );
			if ( is_array( $decoded ) ) {
				$records[] = $decoded;
			}
		}
		return $records;
	}

	/**
	 * Append a single JSON record, rolling the log when it exceeds MAX_LOG_BYTES
	 *
	 * @param array $record Record to append.
	 * @return void
	 */
	private static function append_record( $record ) {
		$log_path = self::get_log_path();
		if ( '' === $log_path ) {
			return;
		}

		// Roll at the cap: current -> .1, fresh current.
		if ( file_exists( $log_path ) && filesize( $log_path ) >= self::MAX_LOG_BYTES ) {
			$rotated = $log_path . '.1';
			if ( file_exists( $rotated ) ) {
				@unlink( $rotated ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			@rename( $log_path, $rotated ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$encoded = wp_json_encode( $record );
		if ( false === $encoded ) {
			return;
		}

		@file_put_contents( $log_path, $encoded . "\n", FILE_APPEND ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Resolve the absolute log file path in the uploads directory
	 *
	 * @return string Log path, or empty string if uploads is unavailable.
	 */
	private static function get_log_path() {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			return '';
		}
		return rtrim( (string) $uploads['basedir'], '/\\' ) . '/asenha-sync-fatals.log';
	}
}
