<?php
/**
 * The base configuration for WordPress
 *
 * The wp-config.php creation script uses this file during the
 * installation. You don't have to use the web site, you can
 * copy this file to "wp-config.php" and fill in the values.
 *
 * This file contains the following configurations:
 *
 * * MySQL settings
 * * Secret keys
 * * Database table prefix
 * * ABSPATH
 *
 * @link https://codex.wordpress.org/Editing_wp-config.php
 *
 * @package WordPress
 */
// ** MySQL settings - You can get this info from your web host ** //
/** The name of the database for WordPress */
define('DB_NAME', 'genscaqgenscan');
/** MySQL database username */
define('DB_USER', 'genscaqgenscan');
/** MySQL database password */
define('DB_PASSWORD', 'Genscan1Test');
/** MySQL hostname */
define('DB_HOST', 'genscaqgenscan.mysql.db:3306');
/** Database Charset to use in creating database tables. */
define('DB_CHARSET', 'utf8');
/** The Database Collate type. Don't change this if in doubt. */
define('DB_COLLATE', '');
/**#@+
 * Authentication Unique Keys and Salts.
 *
 * Change these to different unique phrases!
 * You can generate these using the {@link https://api.wordpress.org/secret-key/1.1/salt/ WordPress.org secret-key service}
 * You can change these at any point in time to invalidate all existing cookies. This will force all users to have to log in again.
 *
 * @since 2.6.0
 */
define('AUTH_KEY',         'k6KTKoOJRX3eih/7Zj6tDKt1a2MxG6Ws1/QKd2MRwrSV77RHnHeJa6MnNBgA');
define('SECURE_AUTH_KEY',  'jLMBIh1ltqOJT8PLwfMNmh1pFCCGJz2/JqhNHHDRFACaqDXWZwiCEyawHLwk');
define('LOGGED_IN_KEY',    'AEgMLrAqZvcZiiNSOpgicRTR3hQYaYsl9+7MnYnVG1D8xnR+or4Z2wrkDZ6Z');
define('NONCE_KEY',        'PqRYNDdksKsZumBeK5ynrwVfAr8pF3kmYMHimJriosL2z67NCN3O+P78uToM');
define('AUTH_SALT',        'FRFSAciCK5Aq/PNl4uQ5cenRD8k55prNVa3H1h03mm5AA7CBXTtMxFHBUBOb');
define('SECURE_AUTH_SALT', 'AOHPmpoiJRQerQXbhI+6Cnd9KKWnZZ3+eqPW++mY2/eZDErJSbZ0+ZMC2KbK');
define('LOGGED_IN_SALT',   'IxGKPmfW+qF3+66NFTVM8pNdcbwiE8v6/NKxk5vceLCaA5rz1DYFUrnFWMCW');
define('NONCE_SALT',       'RK8N5015TaX/bk00Pe1cnImd8WsIWBlae1x2oYSnEyr7CE6u1Zuy4+JuuUby');
/**#@-*/
/**
 * WordPress Database Table prefix.
 *
 * You can have multiple installations in one database if you give each
 * a unique prefix. Only numbers, letters, and underscores please!
 */
$table_prefix  = 'wor1513_';
/**
 * For developers: WordPress debugging mode.
 *
 * Change this to true to enable the display of notices during development.
 * It is strongly recommended that plugin and theme developers use WP_DEBUG
 * in their development environments.
 *
 * For information on other constants that can be used for debugging,
 * visit the Codex.
 *
 * @link https://codex.wordpress.org/Debugging_in_WordPress
 */
define('WP_DEBUG', false);
define( 'DISALLOW_FILE_EDIT', true );
/* That's all, stop editing! Happy blogging. */
/** Absolute path to the WordPress directory. */
if ( !defined('ABSPATH') )
	define('ABSPATH', dirname(__FILE__) . '/');
/* Fixes "Add media button not working", see http://www.carnfieldwebdesign.co.uk/blog/wordpress-fix-add-media-button-not-working/ */
define('CONCATENATE_SCRIPTS', false );
/** Sets up WordPress vars and included files. */
require_once(ABSPATH . 'wp-settings.php');