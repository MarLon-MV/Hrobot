<?php
/**
 * Lightweight autoloader for bundled phpseclib v3.
 *
 * This file exists to make SFTP browsing work even when:
 * - PHP ext-ssh2 is not available, and
 * - ASE root Composer `vendor/` is not deployed.
 *
 * Bundled paths:
 * - phpseclib3\             => phpseclib/
 * - ParagonIE\ConstantTime\ => constant_time_encoding/src/
 *
 * @since 8.?.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// If already available, do nothing.
if ( class_exists( '\\phpseclib3\\Net\\SFTP' ) ) {
	return;
}

$asenha_site_backup_phpseclib_base = __DIR__;

// Best-effort polyfill for older PHP (random_bytes / random_int).
if ( ! function_exists( 'random_bytes' ) ) {
	$random_compat = $asenha_site_backup_phpseclib_base . '/random_compat/lib/random.php';
	if ( file_exists( $random_compat ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
		require_once $random_compat;
	}
}

/**
 * Resolve a namespaced class to a file path for our bundled libs.
 *
 * @param string $class Class name.
 * @return string|false Absolute file path or false when not mapped.
 */
function asenha_site_backup_phpseclib_autoload_resolve( $class ) {
	$class = is_string( $class ) ? $class : '';
	if ( '' === $class ) {
		return false;
	}

	$base = __DIR__;

	$map = array(
		'phpseclib3\\'             => $base . '/phpseclib/',
		'ParagonIE\\ConstantTime\\' => $base . '/constant_time_encoding/src/',
	);

	foreach ( $map as $prefix => $dir ) {
		if ( 0 !== strpos( $class, $prefix ) ) {
			continue;
		}

		$rel  = substr( $class, strlen( $prefix ) );
		$path = $dir . str_replace( '\\', '/', $rel ) . '.php';

		if ( file_exists( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_exists
			return $path;
		}

		return false;
	}

	return false;
}

spl_autoload_register(
	function( $class ) {
		$path = asenha_site_backup_phpseclib_autoload_resolve( $class );
		if ( false !== $path ) {
			require_once $path;
		}
	},
	true,
	false
);

