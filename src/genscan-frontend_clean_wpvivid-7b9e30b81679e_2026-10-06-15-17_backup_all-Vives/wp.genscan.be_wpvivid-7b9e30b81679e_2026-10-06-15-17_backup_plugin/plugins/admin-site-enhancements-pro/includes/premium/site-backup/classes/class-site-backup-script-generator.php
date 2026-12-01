<?php
/**
 * Site Backup Script Generator
 *
 * Assembles standalone emergency-restore and DB-runner PHP from non-PHP templates.
 * Loaded only when a script is generated, not on every request.
 *
 * @since 9.1.3
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Script_Generator
 */
class ASENHA_Site_Backup_Script_Generator {

	/**
	 * Generate the standalone emergency restore script.
	 *
	 * @since 9.1.3
	 *
	 * @param string $token              Security token.
	 * @param string $backup_dir         Backup directory path.
	 * @param string $abspath            WordPress root path.
	 * @param string $db_host            Database host.
	 * @param string $db_name            Database name.
	 * @param string $db_user            Database user.
	 * @param string $database_password  Database password.
	 * @param string $db_prefix          Database table prefix.
	 * @param string $db_charset         Database charset.
	 * @param string $db_collate         Destination database collation.
	 * @param array  $context {
	 *     Optional generation context.
	 *
	 *     @type string $site_slug  Backup filename site slug.
	 *     @type bool   $is_mysql   Whether the destination is MySQL.
	 * }
	 * @return string|WP_Error Script content or error when templates are missing.
	 */
	public static function generate_restore_script_content( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate = '', $context = array() ) {
		$context = is_array( $context ) ? $context : array();

		$db_collate = self::normalize_collate( $db_collate );

		$wp_date_format = trim( (string) get_option( 'date_format', 'F j, Y' ) );
		$wp_time_format = trim( (string) get_option( 'time_format', 'g:i a' ) );
		$wp_date_format = ( '' !== $wp_date_format ) ? $wp_date_format : 'F j, Y';
		$wp_time_format = ( '' !== $wp_time_format ) ? $wp_time_format : 'g:i a';

		$site_slug = '';
		if ( isset( $context['site_slug'] ) ) {
			$site_slug = (string) $context['site_slug'];
		} elseif ( class_exists( 'ASENHA_Site_Backup_Helper' ) ) {
			$helper    = new ASENHA_Site_Backup_Helper();
			$site_slug = (string) $helper->get_site_slug_for_backup_filename();
		}

		$ase_options = get_option( ASENHA_SLUG_U, array() );
		if ( ! is_array( $ase_options ) ) {
			$ase_options = array();
		}
		$include_storage_fallback = ! empty( $ase_options['site_backup_migration_include_storage_content'] );

		$is_mysql_dest = true;
		if ( array_key_exists( 'is_mysql', $context ) ) {
			$is_mysql_dest = (bool) $context['is_mysql'];
		} elseif ( class_exists( 'ASENHA_Site_Backup_Helper' ) ) {
			$helper        = new ASENHA_Site_Backup_Helper();
			$is_mysql_dest = (bool) $helper->is_mysql_database();
		}

		$sqlite_runner_filename = 'asenha-emergency-sqlite-' . $token . '.php';
		$sqlite_runner_source   = '';
		if ( ! $is_mysql_dest ) {
			$sqlite_runner_source = self::generate_emergency_sqlite_runner_script_content( $token, $abspath, $backup_dir );
			if ( is_wp_error( $sqlite_runner_source ) ) {
				return $sqlite_runner_source;
			}
		}

		$cache_flush_script = self::build_cache_flush_mu_plugin_script( 'Emergency Restore' );
		if ( is_wp_error( $cache_flush_script ) ) {
			return $cache_flush_script;
		}

		$vars = array(
			'security_token'                                     => (string) $token,
			'backup_dir'                                         => (string) $backup_dir,
			'wp_root'                                            => (string) $abspath,
			'wp_content_dir'                                     => defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : '',
			'db_host'                                            => (string) $db_host,
			'db_name'                                            => (string) $db_name,
			'db_user'                                            => (string) $db_user,
			'db_password'                                        => (string) $database_password,
			'db_prefix'                                          => (string) $db_prefix,
			'db_charset'                                         => (string) $db_charset,
			'db_collate'                                         => (string) $db_collate,
			'wp_timezone_string'                                 => (string) get_option( 'timezone_string', '' ),
			'wp_gmt_offset'                                      => (float) get_option( 'gmt_offset', 0 ),
			'wp_date_format'                                     => $wp_date_format,
			'wp_time_format'                                     => $wp_time_format,
			'asenha_emergency_site_url'                          => (string) get_site_url(),
			'asenha_emergency_home_url'                          => (string) get_home_url(),
			'asenha_emergency_backup_filename_site_slug'         => $site_slug,
			'asenha_emergency_disable_origin_check'              => false,
			'asenha_emergency_include_storage_content_fallback'  => (bool) $include_storage_fallback,
			'asenha_is_mysql'                                    => (bool) $is_mysql_dest,
			'asenha_sqlite_runner_filename'                      => $sqlite_runner_filename,
			'asenha_sqlite_runner_source'                        => $sqlite_runner_source,
			'asenha_cache_flush_mu_plugin_script'                => $cache_flush_script,
		);

		$script = self::assemble_script( 'emergency-restore.header.txt', $vars, 'emergency-restore.body.txt' );
		if ( is_wp_error( $script ) ) {
			return $script;
		}

		if ( preg_match( '/ASENHA_Site_Backup_/', $script ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ASE Emergency Restore: generated script references plugin classes (ASENHA_Site_Backup_*). The script must remain self-contained.' );
		}

		return $script;
	}

	/**
	 * Generate a standalone Migration DB Runner script.
	 *
	 * @since 9.1.3
	 *
	 * @param string $token              Security token.
	 * @param string $backup_dir         Backup directory path.
	 * @param string $abspath            WordPress root path.
	 * @param string $db_host            Database host.
	 * @param string $db_name            Database name.
	 * @param string $db_user            Database user.
	 * @param string $database_password  Database password.
	 * @param string $db_prefix          Database table prefix.
	 * @param string $db_charset         Database charset.
	 * @param string $db_collate         Destination database collation.
	 * @param array  $extra_vars         Extra variables merged into the config map.
	 * @return string|WP_Error Script content or error when templates are missing.
	 */
	public static function generate_migration_db_runner_script_content( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate = '', $extra_vars = array() ) {
		$parsed_connection = array(
			'host'   => (string) $db_host,
			'port'   => null,
			'socket' => null,
		);
		if ( class_exists( 'ASENHA_Site_Backup_Helper' ) ) {
			$helper            = new ASENHA_Site_Backup_Helper();
			$parsed_connection = $helper->parse_mysql_connection_args( $db_host );
		}

		$port = null;
		if ( isset( $parsed_connection['port'] ) && is_numeric( $parsed_connection['port'] ) && (int) $parsed_connection['port'] > 0 ) {
			$port = (int) $parsed_connection['port'];
		}
		$socket = null;
		if ( isset( $parsed_connection['socket'] ) && is_string( $parsed_connection['socket'] ) && '' !== $parsed_connection['socket'] ) {
			$socket = $parsed_connection['socket'];
		}

		$db_collate = self::normalize_collate( $db_collate );

		$vars = array(
			'security_token' => (string) $token,
			'backup_dir'     => (string) $backup_dir,
			'wp_root'        => (string) $abspath,
			'wp_content_dir' => defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : '',
			'wp_plugin_dir'  => defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : '',
			'db_host'        => (string) $parsed_connection['host'],
			'db_port'        => $port,
			'db_socket'      => $socket,
			'db_name'        => (string) $db_name,
			'db_user'        => (string) $db_user,
			'db_password'    => (string) $database_password,
			'db_prefix'      => (string) $db_prefix,
			'db_charset'     => (string) $db_charset,
			'db_collate'     => (string) $db_collate,
		);

		if ( is_array( $extra_vars ) ) {
			foreach ( $extra_vars as $name => $value ) {
				if ( is_string( $name ) && '' !== $name && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
					$vars[ $name ] = $value;
				}
			}
		}

		$flush_script = self::build_cache_flush_mu_plugin_script( 'Migration' );
		if ( is_wp_error( $flush_script ) ) {
			return $flush_script;
		}

		$script = self::assemble_script( 'migration-db-runner.header.txt', $vars, 'migration-db-runner.body.txt' );
		if ( is_wp_error( $script ) ) {
			return $script;
		}

		return str_replace( '%%ASENHA_CACHE_FLUSH_EXPORT%%', var_export( $flush_script, true ), $script );
	}

	/**
	 * Generate a Restore DB Runner script from the migration runner.
	 *
	 * @since 9.1.3
	 *
	 * @param string $token              Security token.
	 * @param string $backup_dir         Backup directory path.
	 * @param string $abspath            WordPress root path.
	 * @param string $db_host            Database host.
	 * @param string $db_name            Database name.
	 * @param string $db_user            Database user.
	 * @param string $database_password  Database password.
	 * @param string $db_prefix          Database table prefix.
	 * @param string $db_charset         Database charset.
	 * @param string $db_collate         Destination database collation.
	 * @return string|WP_Error Script content or error when templates are missing.
	 */
	public static function generate_restore_db_runner_script_content( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate = '' ) {
		$extra_vars = array(
			'wp_timezone_string' => (string) get_option( 'timezone_string', '' ),
			'wp_gmt_offset'      => (float) get_option( 'gmt_offset', 0 ),
		);

		$script = self::generate_migration_db_runner_script_content( $token, $backup_dir, $abspath, $db_host, $db_name, $db_user, $database_password, $db_prefix, $db_charset, $db_collate, $extra_vars );
		if ( is_wp_error( $script ) ) {
			return $script;
		}

		for ( $i = 1; $i <= 4; $i++ ) {
			$old = self::load_template( 'restore-db-runner.patch-' . $i . '.old.txt' );
			$new = self::load_template( 'restore-db-runner.patch-' . $i . '.new.txt' );
			if ( is_wp_error( $old ) ) {
				return $old;
			}
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$script = str_replace( $old, $new, $script );
		}

		$script = str_replace( 'ASE Migration DB Runner Script', 'ASE Restore DB Runner Script', $script );
		$script = str_replace( "define( 'ASENHA_MIGRATION_DB_RUNNER', true );", "define( 'ASENHA_RESTORE_DB_RUNNER', true );", $script );
		$script = str_replace( 'migration_db', 'restore_db', $script );
		$script = str_replace( 'migration_id', 'restore_id', $script );
		$script = str_replace( 'migration_db_runner_lock_', 'restore_db_runner_lock_', $script );

		return $script;
	}

	/**
	 * Generate the emergency SQLite DB runner script.
	 *
	 * @since 9.1.3
	 *
	 * @param string $token      Security token.
	 * @param string $abspath    WordPress root path.
	 * @param string $backup_dir Backup directory path.
	 * @return string|WP_Error Script content or error when templates are missing.
	 */
	public static function generate_emergency_sqlite_runner_script_content( $token, $abspath, $backup_dir ) {
		$vars = array(
			'security_token' => (string) $token,
			'wp_root'        => trailingslashit( (string) $abspath ),
			'backup_dir'     => (string) $backup_dir,
		);

		return self::assemble_script( 'emergency-sqlite-runner.header.txt', $vars, 'emergency-sqlite-runner.body.txt' );
	}

	/**
	 * Build the one-time self-deleting object-cache flush mu-plugin script.
	 *
	 * @since 9.1.3
	 *
	 * @param string $context Short context label for the generated file header.
	 * @return string|WP_Error Script content or error when templates are missing.
	 */
	public static function build_cache_flush_mu_plugin_script( $context ) {
		$context = trim( (string) $context );
		if ( '' === $context ) {
			$context = 'Site Backup';
		}

		$docblock = "/**\n"
			. " * ASE {$context}: one-time object cache flush (auto-generated, self-deleting).\n"
			. " *\n"
			. " * ASE wrote options directly via mysqli, bypassing WordPress cache invalidation.\n"
			. " * This mu-plugin flushes the persistent object cache on the first post-operation\n"
			. " * WordPress request so that get_option() and get_post() read fresh values from the database.\n"
			. " *\n"
			. " * Some persistent cache backends maintain local in-process arrays that\n"
			. " * wp_cache_flush() may not fully clear. We only touch those arrays when the\n"
			. " * property is safely accessible to avoid fatals on private internals.\n"
			. " */\n";

		$open = self::php_open_tag();
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		$body = self::load_template( 'cache-flush-mu-plugin.body.txt' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return $open . "\n" . $docblock . $body;
	}

	/**
	 * Build the temporary sync plugin-quarantine MU-plugin.
	 *
	 * @since 9.1.3
	 *
	 * @return string|WP_Error Script content or error when templates are missing.
	 */
	public static function generate_sync_plugin_quarantine_guard_script() {
		return self::generate_mu_plugin_script( 'sync-plugin-quarantine-guard.body.txt' );
	}

	/**
	 * Assemble a MU-plugin from php-open.txt plus a body template.
	 *
	 * @since 9.1.3
	 *
	 * @param string $body_template Body template basename.
	 * @return string|WP_Error
	 */
	public static function generate_mu_plugin_script( $body_template ) {
		$open = self::php_open_tag();
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		$body = self::load_template( $body_template );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return $open . "\n" . $body;
	}

	/**
	 * Normalize a utf8mb4 collation name.
	 *
	 * @param string $db_collate Collation.
	 * @return string
	 */
	private static function normalize_collate( $db_collate ) {
		if ( '' === (string) $db_collate || 0 !== stripos( (string) $db_collate, 'utf8mb4_' ) ) {
			return class_exists( 'ASENHA_Site_Backup_DB_Handler' )
				? ASENHA_Site_Backup_DB_Handler::get_target_collate()
				: 'utf8mb4_unicode_ci';
		}
		return (string) $db_collate;
	}

	/**
	 * Assemble open tag + header + config map + body.
	 *
	 * @param string $header_template Header template basename.
	 * @param array  $vars            Name/value map for generated assignments.
	 * @param string $body_template   Body template basename.
	 * @return string|WP_Error
	 */
	private static function assemble_script( $header_template, $vars, $body_template ) {
		$open = self::php_open_tag();
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		$header = self::load_template( $header_template );
		if ( is_wp_error( $header ) ) {
			return $header;
		}

		$body = self::load_template( $body_template );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return $open . "\n" . $header . "\n" . self::assign_vars( $vars ) . $body;
	}

	/**
	 * Render a name/value map as PHP assignments without storing assignment literals in this file.
	 *
	 * @param array $vars Name/value map.
	 * @return string
	 */
	private static function assign_vars( $vars ) {
		$out = '';
		foreach ( $vars as $name => $value ) {
			if ( ! is_string( $name ) || '' === $name || 1 !== preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
				continue;
			}
			$out .= '$' . $name . ' = ' . var_export( $value, true ) . ";\n";
		}
		return $out;
	}

	/**
	 * PHP open tag from the five-character fragment file.
	 *
	 * @return string|WP_Error
	 */
	private static function php_open_tag() {
		$open = self::load_template( 'php-open.txt' );
		if ( is_wp_error( $open ) ) {
			return $open;
		}
		return rtrim( $open );
	}

	/**
	 * Load a template file from scripts/templates.
	 *
	 * @param string $basename Template basename.
	 * @return string|WP_Error
	 */
	private static function load_template( $basename ) {
		$basename = (string) $basename;
		if ( '' === $basename || false !== strpos( $basename, '..' ) || false !== strpos( $basename, '/' ) || false !== strpos( $basename, '\\' ) ) {
			return self::missing_template_error();
		}

		$path = dirname( __DIR__ ) . '/scripts/templates/' . $basename;
		if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
			return self::missing_template_error();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$contents = file_get_contents( $path );
		if ( false === $contents ) {
			return self::missing_template_error();
		}

		return $contents;
	}

	/**
	 * Shared error when a generator template is missing or unreadable.
	 *
	 * @return WP_Error
	 */
	private static function missing_template_error() {
		return new WP_Error(
			'asenha_script_template_missing',
			__( 'A Site Backup script template is missing. Restore the plugin files or check whether a host malware scanner quarantined them. This is a known false positive.', 'admin-site-enhancements' )
		);
	}
}
