<?php

/**
 * Initialize options. [TODO] Move this into activation class at v7.
 * 
 * @since 6.4.1
 */

/**
 * Get an ASE option as an array and normalize malformed values.
 *
 * Some sites may store malformed option payloads (e.g. strings), which can
 * trigger fatal errors on PHP 8+ when string offsets are accessed as arrays.
 *
 * @since 8.4.2
 *
 * @param string    $option_name Option name.
 * @param bool|null $autoload    Whether to autoload option.
 * @return array
 */
function asenha_get_option_array( $option_name, $autoload = null ) {
	$option_value = get_option( $option_name, array() );

	if ( is_array( $option_value ) ) {
		return $option_value;
	}

	$normalized_value = array();

	if ( is_object( $option_value ) ) {
		$normalized_value = (array) $option_value;
	} elseif ( is_string( $option_value ) && '' !== trim( $option_value ) ) {
		$maybe_unserialized = maybe_unserialize( $option_value );

		if ( is_array( $maybe_unserialized ) ) {
			$normalized_value = $maybe_unserialized;
		} elseif ( is_object( $maybe_unserialized ) ) {
			$normalized_value = (array) $maybe_unserialized;
		} elseif ( is_string( $maybe_unserialized ) && '' !== trim( $maybe_unserialized ) ) {
			$maybe_json = json_decode( $maybe_unserialized, true );
			if ( is_array( $maybe_json ) ) {
				$normalized_value = $maybe_json;
			}
		}
	}

	if ( null === $autoload ) {
		update_option( $option_name, $normalized_value );
	} else {
		update_option( $option_name, $normalized_value, $autoload );
	}

	return $normalized_value;
}

/**
 * Whether an object-cache property can be read without triggering a visibility fatal.
 *
 * @since 8.4.3
 *
 * @param object $object   Object cache instance.
 * @param string $property Property name.
 * @return bool
 */
function asenha_object_cache_property_is_readable( $object, $property ) {
	if ( ! is_object( $object ) || ! is_string( $property ) || '' === $property ) {
		return false;
	}

	if ( ! property_exists( $object, $property ) ) {
		return false;
	}

	if ( method_exists( $object, '__get' ) ) {
		return true;
	}

	try {
		$ref = new ReflectionProperty( $object, $property );

		return $ref->isPublic();
	} catch ( ReflectionException $e ) {
		return false;
	}
}

/**
 * Whether an object-cache property can be written without triggering a visibility fatal.
 *
 * @since 8.4.3
 *
 * @param object $object   Object cache instance.
 * @param string $property Property name.
 * @return bool
 */
function asenha_object_cache_property_is_writable( $object, $property ) {
	if ( ! is_object( $object ) || ! is_string( $property ) || '' === $property ) {
		return false;
	}

	if ( ! property_exists( $object, $property ) ) {
		return false;
	}

	if ( method_exists( $object, '__set' ) ) {
		return true;
	}

	try {
		$ref = new ReflectionProperty( $object, $property );

		return $ref->isPublic();
	} catch ( ReflectionException $e ) {
		return false;
	}
}

/**
 * Best-effort clear of cache groups from in-process object-cache arrays.
 *
 * Only touches cache internals when they are safely accessible. Private
 * properties without magic accessors are skipped to avoid fatals.
 *
 * @since 8.4.3
 *
 * @param array $groups Cache group names to clear.
 */
function asenha_clear_accessible_object_cache_groups( array $groups ) {
	global $wp_object_cache;

	if ( ! is_object( $wp_object_cache ) || empty( $groups ) ) {
		return;
	}

	foreach ( array( 'local_cache', 'cache' ) as $property ) {
		try {
			if ( ! asenha_object_cache_property_is_readable( $wp_object_cache, $property ) ) {
				continue;
			}

			$value = $wp_object_cache->{$property};
			if ( ! is_array( $value ) ) {
				continue;
			}

			foreach ( $groups as $group ) {
				if ( ! is_string( $group ) || '' === $group ) {
					continue;
				}

				if ( isset( $value[ $group ] ) ) {
					unset( $value[ $group ] );
				}
			}

			if ( ! asenha_object_cache_property_is_writable( $wp_object_cache, $property ) ) {
				continue;
			}

			$wp_object_cache->{$property} = $value;
		} catch ( Throwable $e ) {
			// Best-effort only; wp_cache_flush() already ran.
		}
	}
}

/**
 * Best-effort clear of the options group from in-process object-cache arrays.
 *
 * @since 8.4.3
 */
function asenha_clear_accessible_object_cache_options_group() {
	asenha_clear_accessible_object_cache_groups( array( 'options' ) );
}

/**
 * Aggressively invalidate WordPress options object-cache layers.
 *
 * @since 8.4.3
 */
function asenha_invalidate_options_object_cache_layers() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );

	if ( function_exists( 'wp_cache_flush' ) ) {
		wp_cache_flush();
	}

	if ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( 'options' );
	}

	asenha_clear_accessible_object_cache_groups( array( 'options' ) );
}

if ( false === get_option( ASENHA_SLUG_U ) ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$asenha_exists_in_db = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
			ASENHA_SLUG_U
		)
	);
	if ( ! $asenha_exists_in_db ) {
		add_option( ASENHA_SLUG_U, array(), '', true );
	} else {
		// Option exists in DB but cache returned false (stale persistent cache).
		asenha_invalidate_options_object_cache_layers();
	}
}

if ( false === get_option( ASENHA_SLUG_U . '_stats' ) ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$asenha_stats_exists_in_db = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
			ASENHA_SLUG_U . '_stats'
		)
	);
	if ( ! $asenha_stats_exists_in_db ) {
		add_option( ASENHA_SLUG_U . '_stats', array(), '', false );
	} else {
		// Option exists in DB but cache returned false (stale persistent cache).
		asenha_invalidate_options_object_cache_layers();
	}
}

if ( false === get_option( ASENHA_SLUG_U . '_extra' ) ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$asenha_extra_exists_in_db = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
			ASENHA_SLUG_U . '_extra'
		)
	);
	if ( ! $asenha_extra_exists_in_db ) {
		add_option( ASENHA_SLUG_U . '_extra', array(), '', true );
	} else {
		// Option exists in DB but cache returned false (stale persistent cache).
		asenha_invalidate_options_object_cache_layers();
	}
}

// Bugfix in v7.1.2 for Custom Content Type module
$options_extra = asenha_get_option_array( ASENHA_SLUG_U . '_extra', true );
if ( ! isset( $options_extra['cfgroup_next_field_id'] ) ) {
	$options_extra['cfgroup_next_field_id'] = 1;
	update_option( ASENHA_SLUG_U . '_extra', $options_extra, true );
}

// Move Admin Menu Organizer options storage to extra table since v7.8.5
if ( ! isset( $options_extra['admin_menu'] ) ) {
	$options = asenha_get_option_array( ASENHA_SLUG_U, true );

	$options_extra['admin_menu']['custom_menu_order'] = isset( $options['custom_menu_order'] ) ? $options['custom_menu_order'] : '';
	unset( $options['custom_menu_order'] );

	$options_extra['admin_menu']['custom_menu_titles'] = isset( $options['custom_menu_titles'] ) ? $options['custom_menu_titles'] : '';
	unset( $options['custom_menu_titles'] );

	if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
		$options_extra['admin_menu']['custom_menu_always_hidden'] = isset( $options['custom_menu_always_hidden'] ) ? $options['custom_menu_always_hidden'] : '';
		unset( $options['custom_menu_always_hidden'] );
		unset( $options['custom_submenu_hidden'] ); // Unused option, let's remove

		$options_extra['admin_menu']['custom_submenus_order'] = isset( $options['custom_submenus_order'] ) ? $options['custom_submenus_order'] : '';
		unset( $options['custom_submenus_order'] );

		$options_extra['admin_menu']['custom_submenu_always_hidden'] = isset( $options['custom_submenu_always_hidden'] ) ? $options['custom_submenu_always_hidden'] : '';
		unset( $options['custom_submenu_always_hidden'] );

		$options_extra['admin_menu']['custom_menu_new_separators'] = isset( $options['custom_menu_new_separators'] ) ? $options['custom_menu_new_separators'] : '';
		unset( $options['custom_menu_new_separators'] );

		$options_extra['admin_menu']['custom_menu_deleted_separators'] = isset( $options['custom_menu_deleted_separators'] ) ? $options['custom_menu_deleted_separators'] : '';
		unset( $options['custom_menu_deleted_separators'] );

		$options_extra['admin_menu']['custom_menu_new_items'] = isset( $options['custom_menu_new_items'] ) ? $options['custom_menu_new_items'] : '';
		unset( $options['custom_menu_new_items'] );
	} else {
		$options_extra['admin_menu']['custom_menu_hidden'] = isset( $options['custom_menu_hidden'] ) ? trim( $options['custom_menu_hidden'], ',' ) : '';
		unset( $options['custom_menu_hidden'] );
	}

	update_option( ASENHA_SLUG_U . '_extra', $options_extra, true );
	update_option( ASENHA_SLUG_U, $options, true );
}

// Move premium Admin Menu Organizer options added after v7.8.5 into extra table.
if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
	if ( isset( $options_extra['admin_menu'] ) ) {
		$options = asenha_get_option_array( ASENHA_SLUG_U, true );
		$premium_admin_menu_keys = array(
			'custom_menu_always_hidden',
			'custom_submenus_order',
			'custom_submenu_always_hidden',
			'custom_menu_new_separators',
			'custom_menu_deleted_separators',
			'custom_menu_new_items',
		);
		$admin_menu_options_migrated = false;

		foreach ( $premium_admin_menu_keys as $premium_admin_menu_key ) {
			if ( ! isset( $options_extra['admin_menu'][ $premium_admin_menu_key ] ) && isset( $options[ $premium_admin_menu_key ] ) ) {
				$options_extra['admin_menu'][ $premium_admin_menu_key ] = $options[ $premium_admin_menu_key ];
				unset( $options[ $premium_admin_menu_key ] );
				$admin_menu_options_migrated = true;
			}
		}

		if ( $admin_menu_options_migrated ) {
			update_option( ASENHA_SLUG_U . '_extra', $options_extra, true );
			update_option( ASENHA_SLUG_U, $options, true );
		}
	}
}

/**
 * Get the SMTP password storage status with backward-compatible fallbacks.
 *
 * This avoids fatal errors during mixed-version deployments where newer
 * settings code may temporarily run against an older Email_Delivery class
 * definition that does not yet provide the newer helper method/constants.
 *
 * @since 8.5.1
 *
 * @param string|null $stored_password Stored option value.
 * @return string
 */
function asenha_get_smtp_password_status_compat( $stored_password = null ) {
	if ( null === $stored_password ) {
		$options         = asenha_get_option_array( ASENHA_SLUG_U, true );
		$stored_password = isset( $options['smtp_password'] ) ? $options['smtp_password'] : '';
	}

	$email_delivery = new \ASENHA\Classes\Email_Delivery();

	if ( method_exists( $email_delivery, 'get_smtp_password_status' ) ) {
		return $email_delivery->get_smtp_password_status( $stored_password );
	}

	if ( empty( $stored_password ) ) {
		return 'empty';
	}

	if ( is_string( $stored_password )
		&& (
			0 === strpos( $stored_password, 'asenha_encrypted::smtp_password::v1::' )
			|| 0 === strpos( $stored_password, 'asenha_encrypted::smtp_password::v2::' )
		)
	) {
		return 'encrypted_invalid';
	}

	if ( is_string( $stored_password )
		&& 0 === strpos( $stored_password, 'asenha_encrypted::smtp_password::' )
	) {
		return 'encrypted_invalid';
	}

	return 'legacy_plaintext';
}

/**
 * Encrypt the SMTP password when the runtime supports the newer helper.
 *
 * @since 8.5.1
 *
 * @param \ASENHA\Classes\Email_Delivery $email_delivery Email delivery instance.
 * @param string                         $password       Plaintext SMTP password.
 * @return string Encrypted payload or empty string when unsupported.
 */
function asenha_encrypt_smtp_password_compat( $email_delivery, $password ) {
	if ( ! method_exists( $email_delivery, 'encrypt_smtp_password' ) ) {
		return '';
	}

	return $email_delivery->encrypt_smtp_password( $password );
}

/**
 * Migrate SMTP password storage to the current encrypted format.
 *
 * Upgrades legacy plaintext and decryptable v1 ciphertext to v2 automatically.
 *
 * @since 8.5.1
 */
function asenha_migrate_smtp_password_storage() {
	$options = asenha_get_option_array( ASENHA_SLUG_U, true );

	if ( empty( $options['smtp_password'] ) ) {
		return;
	}

	$email_delivery  = new \ASENHA\Classes\Email_Delivery();
	$stored_password = $options['smtp_password'];

	if ( method_exists( $email_delivery, 'is_smtp_password_storage_version_v2' )
		&& $email_delivery->is_smtp_password_storage_version_v2()
		&& method_exists( $email_delivery, 'is_smtp_password_v2_encrypted' )
		&& $email_delivery->is_smtp_password_v2_encrypted( $stored_password )
	) {
		return;
	}

	$updated = false;

	if ( method_exists( $email_delivery, 'is_smtp_password_v2_encrypted' )
		&& $email_delivery->is_smtp_password_v2_encrypted( $stored_password )
	) {
		$plaintext_password = method_exists( $email_delivery, 'unwrap_smtp_password_to_plaintext' )
			? $email_delivery->unwrap_smtp_password_to_plaintext( $stored_password )
			: false;

		if ( false !== $plaintext_password
			&& method_exists( $email_delivery, 'is_probable_smtp_ciphertext' )
			&& ! $email_delivery->is_probable_smtp_ciphertext( $plaintext_password )
		) {
			$email_delivery->mark_smtp_password_storage_version_v2();

			return;
		}

		if ( false === $plaintext_password
			|| ( method_exists( $email_delivery, 'is_probable_smtp_ciphertext' )
				&& $email_delivery->is_probable_smtp_ciphertext( $plaintext_password ) )
		) {
			$email_delivery->set_smtp_password_unavailable_flag();

			return;
		}
	} elseif ( method_exists( $email_delivery, 'is_smtp_password_v1_encrypted' )
		&& $email_delivery->is_smtp_password_v1_encrypted( $stored_password )
	) {
		$plaintext_password = $email_delivery->decrypt_smtp_password( $stored_password );

		if ( false !== $plaintext_password
			&& method_exists( $email_delivery, 'is_probable_smtp_ciphertext' )
			&& ! $email_delivery->is_probable_smtp_ciphertext( $plaintext_password )
		) {
			$encrypted_smtp_password = asenha_encrypt_smtp_password_compat( $email_delivery, $plaintext_password );

			if ( ! empty( $encrypted_smtp_password ) ) {
				$options['smtp_password'] = $encrypted_smtp_password;
				$updated                  = true;
			}
		} elseif ( false !== $plaintext_password
			&& method_exists( $email_delivery, 'is_probable_smtp_ciphertext' )
			&& $email_delivery->is_probable_smtp_ciphertext( $plaintext_password )
		) {
			$email_delivery->set_smtp_password_unavailable_flag();

			return;
		}
	} elseif ( method_exists( $email_delivery, 'is_probable_smtp_ciphertext' )
		&& $email_delivery->is_probable_smtp_ciphertext( $stored_password )
	) {
		$email_delivery->set_smtp_password_unavailable_flag();

		return;
	} else {
		$encrypted_smtp_password = asenha_encrypt_smtp_password_compat( $email_delivery, $stored_password );

		if ( ! empty( $encrypted_smtp_password ) ) {
			$options['smtp_password'] = $encrypted_smtp_password;
			$updated                  = true;
		}
	}

	if ( $updated ) {
		update_option( ASENHA_SLUG_U, $options, true );

		if ( method_exists( $email_delivery, 'mark_smtp_password_storage_version_v2' ) ) {
			$email_delivery->mark_smtp_password_storage_version_v2();
		}
	}
}

/**
 * Repair nested SMTP password storage after migration.
 *
 * @since 8.8.6
 */
function asenha_repair_nested_smtp_password_storage() {
	$email_delivery = new \ASENHA\Classes\Email_Delivery();

	if ( method_exists( $email_delivery, 'repair_nested_smtp_password_storage' ) ) {
		$email_delivery->repair_nested_smtp_password_storage();
	}
}

/**
 * Run SMTP password storage migration and nested repair.
 *
 * @since 8.8.6
 */
function asenha_run_smtp_password_storage_upgrades() {
	asenha_migrate_smtp_password_storage();
	asenha_repair_nested_smtp_password_storage();
}

/**
 * Check whether an upgrader-reported plugin basename belongs to ASE.
 *
 * Supports free, pro, and local development folder names while still requiring
 * the canonical ASE main plugin file.
 *
 * @since 8.8.6
 *
 * @param string $plugin_basename Plugin basename from upgrader hook data.
 * @return bool
 */
function asenha_is_ase_plugin_update( $plugin_basename ) {
	if ( ! is_string( $plugin_basename ) || '' === $plugin_basename ) {
		return false;
	}

	if ( 'admin-site-enhancements.php' !== wp_basename( $plugin_basename ) ) {
		return false;
	}

	$plugin_dirname = dirname( $plugin_basename );

	if ( '.' === $plugin_dirname || '' === $plugin_dirname ) {
		return false;
	}

	return false !== strpos( $plugin_dirname, 'admin-site-enhancements' );
}

/**
 * Run SMTP password storage upgrades when ASE is updated via WordPress upgrader.
 *
 * @since 8.8.6
 *
 * @param \WP_Upgrader $upgrader   WordPress upgrader instance.
 * @param array        $hook_extra Upgrader hook context.
 * @return void
 */
function asenha_maybe_run_smtp_password_storage_upgrades_on_update( $upgrader, $hook_extra ) {
	if ( ! is_array( $hook_extra )
		|| empty( $hook_extra['action'] )
		|| 'update' !== $hook_extra['action']
		|| empty( $hook_extra['type'] )
		|| 'plugin' !== $hook_extra['type']
	) {
		return;
	}

	$updated_plugins = array();

	if ( ! empty( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
		$updated_plugins[] = $hook_extra['plugin'];
	}

	if ( ! empty( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
		$updated_plugins = array_merge( $updated_plugins, $hook_extra['plugins'] );
	}

	if ( empty( $updated_plugins ) ) {
		return;
	}

	foreach ( array_unique( $updated_plugins ) as $updated_plugin ) {
		if ( asenha_is_ase_plugin_update( $updated_plugin ) ) {
			asenha_run_smtp_password_storage_upgrades();
			return;
		}
	}
}

if ( did_action( 'plugins_loaded' ) ) {
	asenha_run_smtp_password_storage_upgrades();
} else {
	add_action( 'plugins_loaded', 'asenha_run_smtp_password_storage_upgrades' );
}

add_action( 'upgrader_process_complete', 'asenha_maybe_run_smtp_password_storage_upgrades_on_update', 10, 2 );

/**
 * Redirect to settings page
 * 
 * @since 7.6.8
 */
function asenha_goto_settings__premium_only() {
	if ( isset( $_GET['page'] ) && 'admin-site-enhancements-account' === sanitize_text_field( $_GET['page'] ) ) {
        wp_safe_redirect( get_admin_url() . 'tools.php?page=' . ASENHA_SLUG );
        exit();
	}
}

/**
 * Register admin menu
 *
 * @since 1.0.0
 */
function asenha_register_admin_menu() {

	add_submenu_page(
		'tools.php', // Parent page/menu
		'Admin and Site Enhancements', // Browser tab/window title
		__( 'Enhancements', 'admin-site-enhancements' ), // Sube menu title
		'manage_options', // Minimal user capabililty
		ASENHA_SLUG, // Page slug. Shows up in URL.
		'asenha_add_settings_page'
	);

}

/**
 * Create the settings page of the plugin
 *
 * @since 1.0.0
 */
function asenha_add_settings_page() {
	$options = asenha_get_option_array( ASENHA_SLUG_U, true );
	?>
	<div class="wrap asenha">

		<div id="asenha-header" class="asenha-header">
			<div class="asenha-header-left">
				<img src="<?php echo esc_html( ASENHA_URL ) . 'assets/img/ase_icon.png'; ?>" class="asenha-icon"/>
				<h1 class="asenha-heading">
					<?php 
						echo esc_html( get_admin_page_title() );
					?>
					(ASE)
					<?php
                        if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
                        	?>
								<span class="pro-badge">Pro</span>
                        	<?php
                        }
					?>
				</h1>
				<input id="module-search-input" type="search" placeholder="<?php echo esc_attr__( 'Search...', 'admin-site-enhancements' ); ?>" />
				<!-- <a href="https://wordpress.org/plugins/admin-site-enhancements/" target="_blank" class="asenha-header-action"><span>&#8505;</span> <?php // esc_html_e( 'Info', 'admin-site-enhancements' ); ?></a> -->
			</div>
			<div class="asenha-header-right">
                <?php
               
                // https://icon-sets.iconify.design/iconamoon/star-bold/
                $svg_star = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24"><path fill="none" stroke="currentColor" stroke-linejoin="round" stroke-width="2.5" d="m12 2l3.104 6.728l7.358.873l-5.44 5.03l1.444 7.268L12 18.28L5.534 21.9l1.444-7.268L1.538 9.6l7.359-.873L12 2Z"/></svg>';

                // https://icon-sets.iconify.design/octicon/question-16/
                $svg_support = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16"><path fill="currentColor" d="M0 8a8 8 0 1 1 16 0A8 8 0 0 1 0 8Zm8-6.5a6.5 6.5 0 1 0 0 13a6.5 6.5 0 0 0 0-13ZM6.92 6.085h.001a.749.749 0 1 1-1.342-.67c.169-.339.436-.701.849-.977C6.845 4.16 7.369 4 8 4a2.756 2.756 0 0 1 1.637.525c.503.377.863.965.863 1.725c0 .448-.115.83-.329 1.15c-.205.307-.47.513-.692.662c-.109.072-.22.138-.313.195l-.006.004a6.24 6.24 0 0 0-.26.16a.952.952 0 0 0-.276.245a.75.75 0 0 1-1.248-.832c.184-.264.42-.489.692-.661c.103-.067.207-.132.313-.195l.007-.004c.1-.061.182-.11.258-.161a.969.969 0 0 0 .277-.245C8.96 6.514 9 6.427 9 6.25a.612.612 0 0 0-.262-.525A1.27 1.27 0 0 0 8 5.5c-.369 0-.595.09-.74.187a1.01 1.01 0 0 0-.34.398ZM9 11a1 1 0 1 1-2 0a1 1 0 0 1 2 0Z"/></svg>';
                
                // https://icon-sets.iconify.design/octicon/comment-16/
                $svg_feedback = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 16 16"><path fill="currentColor" d="M1 2.75C1 1.784 1.784 1 2.75 1h10.5c.966 0 1.75.784 1.75 1.75v7.5A1.75 1.75 0 0 1 13.25 12H9.06l-2.573 2.573A1.458 1.458 0 0 1 4 13.543V12H2.75A1.75 1.75 0 0 1 1 10.25Zm1.75-.25a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h2a.75.75 0 0 1 .75.75v2.19l2.72-2.72a.749.749 0 0 1 .53-.22h4.5a.25.25 0 0 0 .25-.25v-7.5a.25.25 0 0 0-.25-.25Z"/></svg>';

                // https://icon-sets.iconify.design/ic/baseline-translate/
                $svg_translate = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"><path fill="currentColor" d="m12.87 15.07l-2.54-2.51l.03-.03A17.52 17.52 0 0 0 14.07 6H17V4h-7V2H8v2H1v1.99h11.17C11.5 7.92 10.44 9.75 9 11.35C8.07 10.32 7.3 9.19 6.69 8h-2c.73 1.63 1.73 3.17 2.98 4.56l-5.09 5.02L4 19l5-5l3.11 3.11zM18.5 10h-2L12 22h2l1.12-3h4.75L21 22h2zm-2.62 7l1.62-4.33L19.12 17z"/></svg>';

                
                // https://icon-sets.iconify.design/iconamoon/file-document/
                $svg_docs = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-linejoin="round" stroke-width="2"><path stroke-linecap="round" d="M7 21a2 2 0 0 1-2-2V3h9l5 5v11a2 2 0 0 1-2 2H7Z"/><path d="M13 3v6h6"/><path stroke-linecap="round" d="M9 13h6m-6 4h6"/></g></svg>';
                
                // https://icon-sets.iconify.design/pajamas/heart/
                $svg_sponsor = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 16 16"><path fill="currentColor" fill-rule="evenodd" d="M8.753 2.247L8 3l-.753-.753A4.243 4.243 0 0 0 1.25 8.25l5.69 5.69L8 15l1.06-1.06l5.69-5.69a4.243 4.243 0 0 0-5.997-6.003ZM8 12.879l5.69-5.69a2.743 2.743 0 0 0-3.877-3.881l-.752.753L8 5.12L6.94 4.06l-.753-.752v-.001A2.743 2.743 0 0 0 2.31 7.189L8 12.88Z" clip-rule="evenodd"/></svg>';

                if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
                ?>
					<a href="https://wordpress.org/plugins/admin-site-enhancements/#reviews" target="_blank" class="asenha-header-action review"><?php echo wp_kses( $svg_star, get_kses_with_svg_ruleset() ) . esc_html__( 'Review', 'admin-site-enhancements' ); ?></a>
					<a href="https://www.wpase.com/trnslt-plgnhdr" target="_blank" class="asenha-header-action translate"><?php echo wp_kses( $svg_translate, get_kses_with_svg_ruleset() ) . esc_html__( 'Translate', 'admin-site-enhancements' ); ?></a>
					<!-- <a href="https://www.wpase.com/account/" target="_blank" class="asenha-header-action account"><?php // echo $svg_account . esc_html__( 'Account', 'admin-site-enhancements' ); ?></a> -->
					<a href="https://www.wpase.com/documentation/" target="_blank" class="asenha-header-action docs"> <?php echo wp_kses( $svg_docs, get_kses_with_svg_ruleset() ) . esc_html__( 'Docs', 'admin-site-enhancements' ); ?></a>                
					<a href="https://www.wpase.com/support/" target="_blank" class="asenha-header-action support"><?php echo wp_kses( $svg_support, get_kses_with_svg_ruleset() ) . esc_html__( 'Support', 'admin-site-enhancements' ); ?></a>
                <?php
                } else {
                ?>
	 				<a href="https://wordpress.org/plugins/admin-site-enhancements/#reviews" target="_blank" class="asenha-header-action review"><?php echo wp_kses( $svg_star, get_kses_with_svg_ruleset() ) . esc_html__( 'Review', 'admin-site-enhancements' ); ?></a>
					<a href="https://wordpress.org/support/plugin/admin-site-enhancements/" target="_blank" class="asenha-header-action feedback"><?php echo wp_kses( $svg_feedback, get_kses_with_svg_ruleset() ) . esc_html__( 'Feedback', 'admin-site-enhancements' ); ?></a>
					<a href="https://www.wpase.com/trnslt-plgnhdr" target="_blank" class="asenha-header-action translate"><?php echo wp_kses( $svg_translate, get_kses_with_svg_ruleset() ) . esc_html__( 'Translate', 'admin-site-enhancements' ); ?></a>
					<!--<a href="https://www.wpasenha.com/docs/" target="_blank" class="asenha-header-action docs"><?php // echo $svg_docs . esc_html__( 'Docs', 'admin-site-enhancements' ); ?></a>-->
					<!--<a id="plugin-sponsor" href="#" class="asenha-header-action sponsor"><?php // echo $svg_sponsor . esc_html__( 'Sponsor', 'admin-site-enhancements' ); ?></a>-->
	                <a href="https://www.wpase.com/upgrade-btn" target="_blank" id="plugin-upgrade" class="button button-primary plugin-upgrade"><?php echo esc_html__( 'Get ASE Pro', 'admin-site-enhancements' ); ?></a>
				<?php
                }
                ?>
				<a class="button button-primary asenha-save-button"><?php echo esc_html__( 'Save Changes', 'admin-site-enhancements' ); ?></a>
				<!-- https://icon-sets.iconify.design/svg-spinners/180-ring-with-bg/ -->
				<div class="asenha-saving-changes" style="display:none;"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><path fill="#2271b1" d="M12,1A11,11,0,1,0,23,12,11,11,0,0,0,12,1Zm0,19a8,8,0,1,1,8-8A8,8,0,0,1,12,20Z" opacity=".25"/><path fill="#2271b1" d="M12,4a8,8,0,0,1,7.89,6.7A1.53,1.53,0,0,0,21.38,12h0a1.5,1.5,0,0,0,1.48-1.75,11,11,0,0,0-21.72,0A1.5,1.5,0,0,0,2.62,12h0a1.53,1.53,0,0,0,1.49-1.3A8,8,0,0,1,12,4Z"><animateTransform attributeName="transform" dur="0.75s" repeatCount="indefinite" type="rotate" values="0 12 12;360 12 12"/></path></svg></div>
				<div class="asenha-changes-saved" style="display:none;"><svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24"><path fill="seagreen" d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10s10-4.48 10-10S17.52 2 12 2zM9.29 16.29L5.7 12.7a.996.996 0 1 1 1.41-1.41L10 14.17l6.88-6.88a.996.996 0 1 1 1.41 1.41l-7.59 7.59a.996.996 0 0 1-1.41 0z"/></svg></div>
			</div>
		</div>

		<div class="asenha-body">
			<?php
			$is_yearend_promo_period = is_yearend_promo_period();
			?>
			<?php if ( $is_yearend_promo_period ) {
				if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
				?>
					<!-- <div class="asenha-promo-nudge" style="display: none;">
						<div class="asenha-promo-nudge__message"><?php // echo esc_html__( 'ASE Pro YEAR END SALE! 20% DISCOUNT on upgrades.', 'admin-site-enhancements' ); ?></div>
						<a href="https://www.wpase.com/promo-ndg" class="button asenha-promo-nudge__button" target="_blank"><?php // echo esc_html__( 'Get It Now', 'admin-site-enhancements' ); ?></a>
						<a href="#" id="dismiss-promo-nudge" class="asenha-promo-nudge__dismiss">
							<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24"><path fill="currentColor" d="M24 2.4L21.6 0L12 9.6L2.4 0L0 2.4L9.6 12L0 21.6L2.4 24l9.6-9.6l9.6 9.6l2.4-2.4l-9.6-9.6z"/></svg>
						</a>
					</div> -->
				<?php
				} else {
				?>
				<!-- <div class="asenha-upgrade-nudge" style="display: none;">
					<div class="asenha-upgrade-nudge__message"><?php // echo esc_html__( 'Lifetime Deal (LTD) is available for the Pro version of ASE.', 'admin-site-enhancements' ); ?></div>
					<a href="https://www.wpase.com/upgrade-ndg" class="button asenha-upgrade-nudge__button" target="_blank"><?php // echo esc_html__( 'Find Out More', 'admin-site-enhancements' ); ?></a>
					<a href="#" id="dismiss-upgrade-nudge" class="asenha-upgrade-nudge__dismiss">
						<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24"><path fill="currentColor" d="M24 2.4L21.6 0L12 9.6L2.4 0L0 2.4L9.6 12L0 21.6L2.4 24l9.6-9.6l9.6 9.6l2.4-2.4l-9.6-9.6z"/></svg>
					</a>
				</div> -->
				<div class="asenha-promo-nudge" style="display: none;">
					<div class="asenha-promo-nudge__message"><?php echo esc_html__( 'ASE Pro YEAR-END SALE! 20% DISCOUNT. Lifetime Deal (LTD) available.', 'admin-site-enhancements' ); ?></div>
					<a href="https://www.wpase.com/promo-ndg" class="button asenha-promo-nudge__button" target="_blank"><?php echo esc_html__( 'Get It Now', 'admin-site-enhancements' ); ?></a>
					<a href="#" id="dismiss-promo-nudge" class="asenha-promo-nudge__dismiss">
						<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24"><path fill="currentColor" d="M24 2.4L21.6 0L12 9.6L2.4 0L0 2.4L9.6 12L0 21.6L2.4 24l9.6-9.6l9.6 9.6l2.4-2.4l-9.6-9.6z"/></svg>
					</a>
				</div>
				<?php
				}
			} else {
				?>
				<div class="asenha-upgrade-nudge" style="display: none;">
					<div class="asenha-upgrade-nudge__message"><?php echo esc_html__( 'Lifetime Deal (LTD) is available for the Pro version of ASE.', 'admin-site-enhancements' ); ?></div>
					<a href="https://www.wpase.com/upgrade-ndg" class="button asenha-upgrade-nudge__button" target="_blank"><?php echo esc_html__( 'Find Out More', 'admin-site-enhancements' ); ?></a>
					<a href="#" id="dismiss-upgrade-nudge" class="asenha-upgrade-nudge__dismiss">
						<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24"><path fill="currentColor" d="M24 2.4L21.6 0L12 9.6L2.4 0L0 2.4L9.6 12L0 21.6L2.4 24l9.6-9.6l9.6 9.6l2.4-2.4l-9.6-9.6z"/></svg>
					</a>
				</div>
				<?php				
			}
			?>
			<?php 
			if ( ! bwasenha_fs()->can_use_premium_code__premium_only() ) {
			?>
			<div class="asenha-support-nudge nudge-show-more is-enabled" style="display: none;">
				<h3><?php _e( 'Looks like some of these free enhancements have been useful for your site?', 'admin-site-enhancements' ); ?></h3> 
				<p class="nudge-description intro"><?php _e( 'Please consider supporting ASE.', 'admin-site-enhancements' ); ?></p>
				<div class="nudge-content">
					<div class="nudge-primary">
						<h4><?php _e( 'Write a quick, 5-star review for ASE', 'admin-site-enhancements' ); ?></h4>
						<div class="nudge-ctas">
							<a href="https://wordpress.org/plugins/admin-site-enhancements/#reviews" target="_blank" class="button button-outline asenha-review-button"><?php _e( 'Add Your Review', 'admin-site-enhancements' ); ?></a>
							<a href="#" id="have-reviewed" class="asenha-have-supported"><?php _e( 'I\'ve reviewed', 'admin-site-enhancements' ); ?></a>
						</div>
						<p class="nudge-description"><?php _e( 'Or, help improve ASE by <a href="https://wordpress.org/support/plugin/admin-site-enhancements/" target="_blank">providing feedback</a>.', 'admin-site-enhancements' ); ?></p>
					</div>
					<div class="nudge-secondary">
						<h4><?php _e( 'Share about ASE on:', 'admin-site-enhancements' ); ?></h4>
						<div class="nudge-ctas">
							<a href="https://www.facebook.com/sharer.php?u=<?php echo urlencode( 'https://www.wpase.com' ); ?>" target="_blank" class="button button-outline asenha-share-button"><?php _e( 'Facebook', 'admin-site-enhancements' ); ?></a>
							<a href="https://twitter.com/intent/post?url=<?php echo urlencode( 'https://www.wpase.com' ); ?>&text=<?php echo esc_attr( urlencode( 'Admin and Site Enhancements (ASE)' ) ); ?>" target="_blank" class="button button-outline asenha-share-button"><?php _e( 'X / Twitter', 'admin-site-enhancements' ); ?></a>
							<a href="https://www.wpase.com/video-reviews/" target="_blank" class="button button-outline asenha-share-button"><?php _e( 'YouTube', 'admin-site-enhancements' ); ?></a>
							<a href="#" id="have-shared" class="asenha-have-supported"><?php _e( 'I\'ve shared', 'admin-site-enhancements' ); ?></a>
						</div>
						<div class="nudge-info">
							<p class="nudge-description"><?php _e( 'Help others discover ASE and maybe <a href="https://www.wpase.com/trnslt-plgnndg" target="_blank">translate</a> to your language.', 'admin-site-enhancements' ); ?></p>
						</div>
					</div>
				</div>
				<div class="dismiss-support-nudge"><a href="#" id="support-nudge-dismiss" class="asenha-support-nudge-dismiss"><?php _e( 'Dismiss', 'admin-site-enhancements' ); ?></a></div>
			</div>
			<?php
			}
			?>
			<form action="options.php" method="post">
				<div class="asenha-vertical-tabs">
					<div class="asenha-tab-buttons">
						<?php
							// https://icon-sets.iconify.design/mdi/database-check-outline/ -- db check
							// https://icon-sets.iconify.design/mdi/file-document-box-multiple-outline/ -- docs
							// https://icon-sets.iconify.design/fluent/content-view-28-regular/ -- content
							// https://icon-sets.iconify.design/lucide/shapes/ -- shapes
							$icon_content_management = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="M8.3 10a.7.7 0 0 1-.626-1.079L11.4 3a.7.7 0 0 1 1.198-.043L16.3 8.9a.7.7 0 0 1-.572 1.1Z"/><rect width="7" height="7" x="3" y="14" rx="1"/><circle cx="17.5" cy="17.5" r="3.5"/></g></svg>';
							
							// https://icon-sets.iconify.design/mingcute/layout-line/
							$icon_admin_interface = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><g fill="none" fill-rule="evenodd"><path d="M24 0v24H0V0h24ZM12.593 23.258l-.011.002l-.071.035l-.02.004l-.014-.004l-.071-.035c-.01-.004-.019-.001-.024.005l-.004.01l-.017.428l.005.02l.01.013l.104.074l.015.004l.012-.004l.104-.074l.012-.016l.004-.017l-.017-.427c-.002-.01-.009-.017-.017-.018Zm.265-.113l-.013.002l-.185.093l-.01.01l-.003.011l.018.43l.005.012l.008.007l.201.093c.012.004.023 0 .029-.008l.004-.014l-.034-.614c-.003-.012-.01-.02-.02-.022Zm-.715.002a.023.023 0 0 0-.027.006l-.006.014l-.034.614c0 .012.007.02.017.024l.015-.002l.201-.093l.01-.008l.004-.011l.017-.43l-.003-.012l-.01-.01l-.184-.092Z"/><path fill="currentColor" d="M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5Zm16 0H5v3h14V5ZM5 19v-9h4v9H5Zm6 0h8v-9h-8v9Z"/></g></svg>';
							
							// https://icon-sets.iconify.design/ri/login-circle-line/
							$icon_login_logout = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><path fill="currentColor" d="m10.998 16l5-4l-5-4v3h-9v2h9z"/><path fill="currentColor" d="M12.999 2.999a8.938 8.938 0 0 0-6.364 2.637L8.049 7.05c1.322-1.322 3.08-2.051 4.95-2.051s3.628.729 4.95 2.051S20 10.13 20 12s-.729 3.628-2.051 4.95s-3.08 2.051-4.95 2.051s-3.628-.729-4.95-2.051l-1.414 1.414c1.699 1.7 3.959 2.637 6.364 2.637s4.665-.937 6.364-2.637C21.063 16.665 22 14.405 22 12s-.937-4.665-2.637-6.364a8.938 8.938 0 0 0-6.364-2.637z"/></svg>';
							
							// https://icon-sets.iconify.design/mingcute/code-line/
							$icon_custom_code = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><g fill="none"><path d="M0 0h24v24H0z"/><path fill="currentColor" d="M14.486 3.143a1 1 0 0 1 .692 1.233l-4.43 15.788a1 1 0 0 1-1.926-.54l4.43-15.788a1 1 0 0 1 1.234-.693ZM7.207 7.05a1 1 0 0 1 0 1.414L3.672 12l3.535 3.535a1 1 0 1 1-1.414 1.415L1.55 12.707a1 1 0 0 1 0-1.414L5.793 7.05a1 1 0 0 1 1.414 0Zm9.586 1.414a1 1 0 1 1 1.414-1.414l4.243 4.243a1 1 0 0 1 0 1.414l-4.243 4.242a1 1 0 0 1-1.414-1.414L20.328 12l-3.535-3.536Z"/></g></svg>';
							
							// https://icon-sets.iconify.design/mdi/forbid/
							$icon_disable_components = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2c5.5 0 10 4.5 10 10s-4.5 10-10 10S2 17.5 2 12S6.5 2 12 2m0 2c-1.9 0-3.6.6-4.9 1.7l11.2 11.2c1-1.4 1.7-3.1 1.7-4.9c0-4.4-3.6-8-8-8m4.9 14.3L5.7 7.1C4.6 8.4 4 10.1 4 12c0 4.4 3.6 8 8 8c1.9 0 3.6-.6 4.9-1.7Z"/></svg>';
							
							// https://icon-sets.iconify.design/jam/shield-check/
							$icon_security = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 16 16"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"><path d="m8 1.75l5.25 2v5c0 2.25-2 4.5-5.25 5.5c-3.25-1-5.25-3-5.25-5.5v-5z"/><path d="m5.75 7.75l1.5 1.5l3-3.5"/></g></svg>';
							
							// https://icon-sets.iconify.design/streamline/image-flash-1-flash-power-connect-charge-electricity-lightning/
							$icon_optimizations = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 14 14"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" d="M4.25.5L2 5.81a.5.5 0 0 0 .46.69h2.79l-2 7l8.59-8.14a.5.5 0 0 0-.34-.86H7.75l2-4Z"/></svg>';
							
							// https://icon-sets.iconify.design/iconoir/tools/
							$icon_utilities = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"><path d="m10.05 10.607l-7.07 7.07a2 2 0 0 0 0 2.83v0a2 2 0 0 0 2.828 0l7.07-7.072m4.315.365l3.878 3.878a2 2 0 0 1 0 2.828v0a2 2 0 0 1-2.828 0l-6.209-6.208M6.733 5.904L4.61 6.61L2.49 3.075l1.414-1.414L7.44 3.782l-.707 2.122Zm0 0l2.83 2.83"/><path d="M10.05 10.607c-.844-2.153-.679-4.978 1.061-6.718c1.74-1.74 4.95-2.121 6.717-1.06l-3.04 3.04l-.283 3.111l3.111-.282l3.04-3.041c1.062 1.768.68 4.978-1.06 6.717c-1.74 1.74-4.564 1.905-6.717 1.061"/></g></svg>';
						?>
					    <input id="tab-content-management" type="radio" name="tabs" checked><label for="tab-content-management" class="modules-tab"><?php echo wp_kses( $icon_content_management, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Content Management', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-admin-interface" type="radio" name="tabs"><label for="tab-admin-interface" class="modules-tab"><?php echo wp_kses( $icon_admin_interface, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Admin Interface', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-login-logout" type="radio" name="tabs"><label for="tab-login-logout" class="modules-tab"><?php echo wp_kses( $icon_login_logout, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Log In/Out | Register', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-custom-code" type="radio" name="tabs"><label for="tab-custom-code" class="modules-tab"><?php echo wp_kses( $icon_custom_code, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Custom Code', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-disable-components" type="radio" name="tabs"><label for="tab-disable-components" class="modules-tab"><?php echo wp_kses( $icon_disable_components, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Disable Components', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-security" type="radio" name="tabs"><label for="tab-security" class="modules-tab"><?php echo wp_kses( $icon_security, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Security', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-optimizations" type="radio" name="tabs"><label for="tab-optimizations" class="modules-tab"><?php echo wp_kses( $icon_optimizations, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Optimizations', 'admin-site-enhancements' ); ?></span></label>
					    <input id="tab-utilities" type="radio" name="tabs"><label for="tab-utilities" class="modules-tab"><?php echo wp_kses( $icon_utilities, get_kses_with_svg_ruleset() ); ?><span><?php echo esc_html__( 'Utilities', 'admin-site-enhancements' ); ?></span></label>
					    <label for="tab-search" class="search-tab" style="display:none;height:52px;"><span><?php echo esc_html__( 'Search results:', 'admin-site-enhancements' ); ?></span></label>
					</div>
					<div class="asenha-tab-contents">
					    <section class="asenha-fields fields-content-management"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-admin-interface"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-login-logout"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-custom-code"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-disable-components"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-security"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-optimizations"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					    <section class="asenha-fields fields-utilities"> 
					    	<table class="form-table" role="presentation">
					    		<tbody></tbody>
					    	</table>
					    </section>
					</div>
				</div>
				<div style="display:none;"><!-- Hide to prevent flash of fields appearing at the bottom of the page -->
					<?php settings_fields( ASENHA_ID ); ?>
					<?php do_settings_sections( ASENHA_SLUG ); ?>
					<?php submit_button(
						__( 'Save Changes', 'admin-site-enhancements' ), // Button copy
						'primary', // Type: 'primary', 'small', or 'large'
						'submit', // The 'name' attribute
						true, // Whether to wrap in <p> tag
						array( 'id' => 'asenha-submit' ) // additional attributes
					); ?>
				</div>
			</form>
            <?php if ( ! bwasenha_fs()->can_use_premium_code__premium_only() ) : ?>
			<div id="bottom-upgrade-nudge" class="asenha-upgrade-nudge-bottom" style="display:none;">
				<div class="asenha-upgrade-nudge-bottom__message"><?php echo __( 'Do more with <a href="https://www.wpase.com/upgrade-ndg-btm" target="_blank">ASE Pro</a>. Lifetime deal (LTD) <a href="https://www.wpase.com/upgrade-ndg-btm-prc" target="_blank">available</a>.', 'admin-site-enhancements' ); ?> <?php if ( $is_yearend_promo_period ) { echo __( 'Currently on YEAR-END SALE. <a href="https://www.wpase.com/promo-ndg" target="_blank">20% discount</a>.', 'admin-site-enhancements' ); } ?></div>
			</div>
			<?php endif; ?>
		</div>

		<?php if ( bwasenha_fs()->can_use_premium_code__premium_only() ) : ?>
			<div class="asenha-settings">
				<a href="#" id="settings-export-import"><?php echo esc_html__( 'Export | Import', 'admin-site-enhancements' ); ?></a>
			</div>

			<div id="asenha-footer" class="asenha-footer" style="display:none;">
				<h2><?php echo __( 'ASE Settings', 'admin-site-enhancements' ); ?></h2>
				<div class="footer-section export-import">
					<div class="settings-box half texport-settings">
						<h3><?php echo esc_html__( 'Export Settings', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Export ASE module settings as a JSON file to easily import into another site.', 'admin-site-enhancements' ); ?></p>
						<form method="post">
							<p><input type="hidden" name="asenha_export_action" value="export_settings" /></p>
							<p>
								<?php wp_nonce_field('asenha_export_nonce', 'asenha_export_nonce'); ?>
								<?php submit_button( __( 'Export ASE Settings', 'admin-site-enhancements' ), 'secondary', 'submit', false); ?>
							</p>
						</form>					
					</div>
					<div class="settings-box half import-settings">
						<h3><?php echo esc_html__( 'Import Settings', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Import ASE module settings you\'ve exported from another site as a JSON file.', 'admin-site-enhancements' ); ?></p>
						<form enctype="multipart/form-data" id="import-upload-form" method="post" class="wp-upload-form" action="<?php echo esc_url( wp_nonce_url( 'tools.php?page=admin-site-enhancements', 'asenha-import-settings-nonce' ) ); ?>">
							<p>
								<input type="file" id="upload" name="imported-settings" accept=".json" />
								<input type="hidden" name="action" value="save" />
								<input type="hidden" name="max_file_size" value="<?php echo esc_html( wp_max_upload_size() ); ?>" />
								<?php wp_nonce_field('asenha-import-settings-nonce'); ?>
							</p>
							<?php submit_button( __( 'Import ASE Settings', 'admin-site-enhancements' ), 'button', 'asenha-upload-json-file'); ?>
						</form>
					</div>
				</div>
				<?php if ( array_key_exists( 'custom_content_types', $options ) && $options['custom_content_types'] ) : ?>
				<?php
					$cct_import_status   = isset( $_GET['cct_import'] ) && is_scalar( $_GET['cct_import'] ) ? sanitize_key( wp_unslash( $_GET['cct_import'] ) ) : '';
					$cct_import_warnings = isset( $_GET['cct_import_warnings'] ) && is_scalar( $_GET['cct_import_warnings'] ) ? sanitize_key( wp_unslash( $_GET['cct_import_warnings'] ) ) : '';
					$cct_import_error    = isset( $_GET['cct_import_error'] ) && is_scalar( $_GET['cct_import_error'] ) ? sanitize_key( wp_unslash( $_GET['cct_import_error'] ) ) : '';
					$cct_export_entities = array(
						'custom_post_types'   => array(
							'label'       => __( 'Custom post types', 'admin-site-enhancements' ),
							'all_label'   => __( 'All custom post types', 'admin-site-enhancements' ),
							'select_name' => 'asenha_cct_cpt_export_type',
							'select_id'   => 'asenha_cct_cpt_export_type',
							'selected_id' => 'asenha_cct_selected_cpt_ids',
						),
						'custom_taxonomies'   => array(
							'label'       => __( 'Custom taxonomies', 'admin-site-enhancements' ),
							'all_label'   => __( 'All custom taxonomies', 'admin-site-enhancements' ),
							'select_name' => 'asenha_cct_ctax_export_type',
							'select_id'   => 'asenha_cct_ctax_export_type',
							'selected_id' => 'asenha_cct_selected_ctax_ids',
						),
						'custom_field_groups' => array(
							'label'       => __( 'Custom field groups', 'admin-site-enhancements' ),
							'all_label'   => __( 'All custom field groups', 'admin-site-enhancements' ),
							'select_name' => 'asenha_cct_cfgroup_export_type',
							'select_id'   => 'asenha_cct_cfgroup_export_type',
							'selected_id' => 'asenha_cct_selected_cfgroup_ids',
						),
						'options_pages'       => array(
							'label'       => __( 'Options pages', 'admin-site-enhancements' ),
							'all_label'   => __( 'All options pages', 'admin-site-enhancements' ),
							'select_name' => 'asenha_cct_options_page_export_type',
							'select_id'   => 'asenha_cct_options_page_export_type',
							'selected_id' => 'asenha_cct_selected_options_page_ids',
						),
					);
				?>
				<h2 id="asenha-export-import-custom-content-types"><?php echo esc_html__( 'Custom Content Types', 'admin-site-enhancements' ); ?></h2>
				<?php if ( 'success' === $cct_import_status ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Custom Content Types definitions imported successfully.', 'admin-site-enhancements' ); ?></p></div>
					<?php if ( '1' === $cct_import_warnings ) : ?>
						<div class="notice notice-warning is-dismissible"><p><?php echo esc_html__( 'Some field-group placement references could not be resolved on this site. Source-local post and term ID rules were preserved and were not migrated.', 'admin-site-enhancements' ); ?></p></div>
					<?php endif; ?>
				<?php elseif ( 'error' === $cct_import_status ) : ?>
					<div class="notice notice-error is-dismissible"><p><?php echo esc_html__( 'The Custom Content Types definitions could not be imported. Check that the file is a valid ASE CCT JSON export and try again.', 'admin-site-enhancements' ); ?><?php if ( $cct_import_error ) : ?> <span class="screen-reader-text"><?php echo esc_html( $cct_import_error ); ?></span><?php endif; ?></p></div>
				<?php endif; ?>
				<div class="footer-section export-import asenha-cct-imex-section">
					<div class="settings-box half texport-settings">
						<h3><?php echo esc_html__( 'Export Custom Content Types', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Export Custom Content Types definitions as one JSON file. Existing content, terms, field values, and options-page values are not included.', 'admin-site-enhancements' ); ?></p>
						<form method="post" id="asenha-export-cct-definitions-form">
							<?php foreach ( $cct_export_entities as $entity_type => $entity ) : ?>
								<p class="asenha-cct-export-selector">
									<label for="<?php echo esc_attr( $entity['select_id'] ); ?>">
										<?php echo esc_html( $entity['label'] ); ?>:
									</label>
									<select
										name="<?php echo esc_attr( $entity['select_name'] ); ?>"
										id="<?php echo esc_attr( $entity['select_id'] ); ?>"
										class="asenha-cct-export-type"
										data-entity-type="<?php echo esc_attr( $entity_type ); ?>"
									>
										<option value="all"><?php echo esc_html( $entity['all_label'] ); ?></option>
										<option value="manual"><?php echo esc_html__( 'Manual selection', 'admin-site-enhancements' ); ?></option>
										<option value="none"><?php echo esc_html__( 'None', 'admin-site-enhancements' ); ?></option>
									</select>
								</p>
								<div
									id="asenha-cct-<?php echo esc_attr( $entity_type ); ?>-export-options"
									class="asenha-cct-export-options"
									data-entity-type="<?php echo esc_attr( $entity_type ); ?>"
									style="display:none;"
								>
									<div class="asenha-cct-export-loading" style="display:none;">
										<span class="spinner is-active"></span>
										<span><?php echo esc_html__( 'Loading...', 'admin-site-enhancements' ); ?></span>
									</div>
									<div class="asenha-cct-export-content"></div>
								</div>
								<input type="hidden" name="<?php echo esc_attr( $entity['selected_id'] ); ?>" id="<?php echo esc_attr( $entity['selected_id'] ); ?>" value="" />
							<?php endforeach; ?>
							<p><input type="hidden" name="asenha_export_action" value="export_cct_definitions" /></p>
							<p>
								<?php wp_nonce_field( 'asenha_export_nonce', 'asenha_export_nonce' ); ?>
								<?php wp_nonce_field( ASENHA_CCT_Definition_Export_Import::AJAX_NONCE_ACTION, 'asenha_cct_definitions_export_ajax_nonce' ); ?>
								<?php submit_button( __( 'Export Custom Content Types', 'admin-site-enhancements' ), 'secondary', 'submit', false ); ?>
							</p>
						</form>
					</div>
					<div class="settings-box half import-settings">
						<h3><?php echo esc_html__( 'Import Custom Content Types', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Import a Custom Content Types definition JSON file. Definitions with the same stable key or slug are overwritten; content and field values are not imported.', 'admin-site-enhancements' ); ?></p>
						<form enctype="multipart/form-data" id="import-cct-definitions-upload-form" method="post" class="wp-upload-form" action="<?php echo esc_url( wp_nonce_url( 'tools.php?page=admin-site-enhancements', 'asenha-import-cct-definitions-nonce' ) ); ?>">
							<p>
								<input type="file" id="imported-cct-definitions-upload" name="imported-cct-definitions" accept=".json" />
								<input type="hidden" name="action" value="save" />
								<input type="hidden" name="max_file_size" value="<?php echo esc_attr( wp_max_upload_size() ); ?>" />
								<?php wp_nonce_field( 'asenha-import-cct-definitions-nonce' ); ?>
							</p>
							<?php submit_button( __( 'Import Custom Content Types', 'admin-site-enhancements' ), 'button', 'asenha-upload-json-file' ); ?>
						</form>
					</div>
				</div>
				<?php endif; ?>
				<?php if ( array_key_exists( 'enable_code_snippets_manager', $options ) && $options['enable_code_snippets_manager'] ) : ?>
				<h2 id="asenha-export-import-code-snippets"><?php echo __( 'Code Snippets Manager', 'admin-site-enhancements' ); ?></h2>
				<div class="footer-section export-import">
					<div class="settings-box half texport-settings">
						<h3><?php echo esc_html__( 'Export Code Snippets', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Export snippets created with Code Snippets Manager as a JSON file to easily import into another site.', 'admin-site-enhancements' ); ?></p>
						<form method="post" id="asenha-export-code-snippets-form">
							<p>
								<label for="asenha_snippets_export_type">
									<?php echo esc_html__( 'Export type:', 'admin-site-enhancements' ); ?>
								</label>
								<select name="asenha_snippets_export_type" id="asenha_snippets_export_type" class="asenha-snippets-export-type">
									<option value="all"><?php echo esc_html__( 'All snippets', 'admin-site-enhancements' ); ?></option>
									<option value="active"><?php echo esc_html__( 'Only active snippets', 'admin-site-enhancements' ); ?></option>
									<option value="by_types"><?php echo esc_html__( 'By snippets type', 'admin-site-enhancements' ); ?></option>
									<option value="by_categories"><?php echo esc_html__( 'By categories', 'admin-site-enhancements' ); ?></option>
									<option value="manual"><?php echo esc_html__( 'Manual selection', 'admin-site-enhancements' ); ?></option>
								</select>
							</p>
							<div id="asenha-snippets-export-options" class="asenha-snippets-export-options" style="display:none;">
								<div id="asenha-snippets-export-loading" class="asenha-snippets-export-loading" style="display:none;">
									<span class="spinner is-active"></span>
									<span><?php echo esc_html__( 'Loading...', 'admin-site-enhancements' ); ?></span>
								</div>
								<div id="asenha-snippets-export-content" class="asenha-snippets-export-content"></div>
							</div>
							<p><input type="hidden" name="asenha_export_action" value="export_snippets" /></p>
							<input type="hidden" name="asenha_selected_snippet_ids" id="asenha_selected_snippet_ids" value="" />
							<input type="hidden" name="asenha_selected_category_ids" id="asenha_selected_category_ids" value="" />
							<input type="hidden" name="asenha_selected_snippet_types" id="asenha_selected_snippet_types" value="" />
							<p>
								<?php wp_nonce_field('asenha_export_nonce', 'asenha_export_nonce'); ?>
								<?php wp_nonce_field('asenha_snippets_export_ajax_nonce_' . get_current_user_id(), 'asenha_snippets_export_ajax_nonce'); ?>
								<?php submit_button( __( 'Export Code Snippets', 'admin-site-enhancements' ), 'secondary', 'submit', false); ?>
							</p>
						</form>
					</div>
					<div class="settings-box half import-settings">
						<h3><?php echo esc_html__( 'Import Code Snippets', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Import code snippets you\'ve exported from another site as a JSON file.', 'admin-site-enhancements' ); ?></p>
						<form enctype="multipart/form-data" id="import-code-snippets-upload-form" method="post" class="wp-upload-form" action="<?php echo esc_url( wp_nonce_url( 'tools.php?page=admin-site-enhancements', 'asenha-import-code-snippets-nonce' ) ); ?>">
							<p>
								<input type="file" id="upload" name="imported-code-snippets" accept=".json" />
								<input type="hidden" name="action" value="save" />
								<input type="hidden" name="max_file_size" value="<?php echo esc_html( wp_max_upload_size() ); ?>" />
								<?php wp_nonce_field('asenha-import-code-snippets-nonce'); ?>
							</p>
							<?php submit_button( __( 'Import Code Snippets', 'admin-site-enhancements' ), 'button', 'asenha-upload-json-file'); ?>
						</form>
					</div>
				</div>
				<?php endif; ?>

				<?php if ( array_key_exists( 'form_builder', $options ) && $options['form_builder'] ) : ?>
				<?php
					$form_builder_forms = Form_Builder_Builder::get_all_forms();
					$entries_export_additional_info_options = array(
						'form_id'           => __( 'Form ID', 'admin-site-enhancements' ),
						'form_title'        => __( 'Form Title', 'admin-site-enhancements' ),
						'entry_id'          => __( 'Entry ID', 'admin-site-enhancements' ),
						'status'            => __( 'Status', 'admin-site-enhancements' ),
						'submitted_at'      => __( 'Submitted Date & Time', 'admin-site-enhancements' ),
						'user_id'           => __( 'User ID', 'admin-site-enhancements' ),
						'user_display_name' => __( 'User Display Name', 'admin-site-enhancements' ),
						'user_email'        => __( 'User Email', 'admin-site-enhancements' ),
					);
					$wp_date_format = get_option( 'date_format', 'F j, Y' );
				?>
				<h2 id="asenha-export-import-form-builder"><?php echo __( 'Form Builder', 'admin-site-enhancements' ); ?></h2>
				<div class="footer-section export-import">
					<div class="settings-box half texport-settings">
						<h3><?php echo esc_html__( 'Export Forms', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Export forms created with Form Builder as a JSON file to easily import into another site.', 'admin-site-enhancements' ); ?> <?php echo esc_html__( 'Style templates associated with the forms will also be exported.', 'admin-site-enhancements' ); ?></p>
						<form method="post" id="asenha-export-forms-form">
							<p>
								<label for="asenha_forms_export_type">
									<?php echo esc_html__( 'Export type:', 'admin-site-enhancements' ); ?>
								</label>
								<select name="asenha_forms_export_type" id="asenha_forms_export_type" class="asenha-forms-export-type">
									<option value="all"><?php echo esc_html__( 'All forms', 'admin-site-enhancements' ); ?></option>
									<option value="manual"><?php echo esc_html__( 'Manual selection', 'admin-site-enhancements' ); ?></option>
								</select>
							</p>
							<div id="asenha-forms-export-options" class="asenha-forms-export-options" style="display:none;">
								<div id="asenha-forms-export-loading" class="asenha-forms-export-loading" style="display:none;">
									<span class="spinner is-active"></span>
									<span><?php echo esc_html__( 'Loading...', 'admin-site-enhancements' ); ?></span>
								</div>
								<div id="asenha-forms-export-content" class="asenha-forms-export-content"></div>
							</div>
							<p><input type="hidden" name="asenha_export_action" value="export_forms" /></p>
							<input type="hidden" name="asenha_selected_form_ids" id="asenha_selected_form_ids" value="" />
							<p>
								<?php wp_nonce_field('asenha_export_nonce', 'asenha_export_nonce'); ?>
								<?php wp_nonce_field('asenha_forms_export_ajax_nonce_' . get_current_user_id(), 'asenha_forms_export_ajax_nonce'); ?>
								<?php submit_button( __( 'Export Forms', 'admin-site-enhancements' ), 'secondary', 'submit', false); ?>
							</p>
						</form>
					</div>
					<div class="settings-box half import-settings">
						<h3><?php echo esc_html__( 'Import Forms', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Import forms you\'ve exported from another site as a JSON file.', 'admin-site-enhancements' ); ?> <?php echo esc_html__( 'Style templates associated with those forms will also be imported.', 'admin-site-enhancements' ); ?></p>
						<form enctype="multipart/form-data" id="import-forms-upload-form" method="post" class="wp-upload-form" action="<?php echo esc_url( wp_nonce_url( 'tools.php?page=admin-site-enhancements', 'asenha-import-forms-nonce' ) ); ?>">
							<p>
								<input type="file" id="imported-forms-upload" name="imported-forms" accept=".json" />
								<input type="hidden" name="action" value="save" />
								<input type="hidden" name="max_file_size" value="<?php echo esc_html( wp_max_upload_size() ); ?>" />
								<?php wp_nonce_field('asenha-import-forms-nonce'); ?>
							</p>
							<?php submit_button( __( 'Import Forms', 'admin-site-enhancements' ), 'button', 'asenha-upload-json-file'); ?>
						</form>
					</div>
				</div>
				<div class="footer-section export-import" id="asenha-export-import-style-templates">
					<div class="settings-box half texport-settings">
						<h3><?php echo esc_html__( 'Export Style Templates', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Export style templates created with Form Builder as a JSON file to easily import into another site.', 'admin-site-enhancements' ); ?></p>
						<form method="post" id="asenha-export-style-templates-form">
							<p>
								<label for="asenha_style_templates_export_type">
									<?php echo esc_html__( 'Export type:', 'admin-site-enhancements' ); ?>
								</label>
								<select name="asenha_style_templates_export_type" id="asenha_style_templates_export_type" class="asenha-style-templates-export-type">
									<option value="all"><?php echo esc_html__( 'All style templates', 'admin-site-enhancements' ); ?></option>
									<option value="manual"><?php echo esc_html__( 'Manual selection', 'admin-site-enhancements' ); ?></option>
								</select>
							</p>
							<div id="asenha-style-templates-export-options" class="asenha-style-templates-export-options" style="display:none;">
								<div id="asenha-style-templates-export-loading" class="asenha-style-templates-export-loading" style="display:none;">
									<span class="spinner is-active"></span>
									<span><?php echo esc_html__( 'Loading...', 'admin-site-enhancements' ); ?></span>
								</div>
								<div id="asenha-style-templates-export-content" class="asenha-style-templates-export-content"></div>
							</div>
							<p><input type="hidden" name="asenha_export_action" value="export_style_templates" /></p>
							<input type="hidden" name="asenha_selected_style_template_ids" id="asenha_selected_style_template_ids" value="" />
							<p>
								<?php wp_nonce_field('asenha_export_nonce', 'asenha_export_nonce'); ?>
								<?php wp_nonce_field('asenha_style_templates_export_ajax_nonce_' . get_current_user_id(), 'asenha_style_templates_export_ajax_nonce'); ?>
								<?php submit_button( __( 'Export Style Templates', 'admin-site-enhancements' ), 'secondary', 'submit', false); ?>
							</p>
						</form>
					</div>
					<div class="settings-box half import-settings">
						<h3><?php echo esc_html__( 'Import Style Templates', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Import style templates you\'ve exported from another site as a JSON file.', 'admin-site-enhancements' ); ?></p>
						<form enctype="multipart/form-data" id="import-style-templates-upload-form" method="post" class="wp-upload-form" action="<?php echo esc_url( wp_nonce_url( 'tools.php?page=admin-site-enhancements', 'asenha-import-style-templates-nonce' ) ); ?>">
							<p>
								<input type="file" id="imported-style-templates-upload" name="imported-style-templates" accept=".json" />
								<input type="hidden" name="action" value="save" />
								<input type="hidden" name="max_file_size" value="<?php echo esc_html( wp_max_upload_size() ); ?>" />
								<?php wp_nonce_field('asenha-import-style-templates-nonce'); ?>
							</p>
							<?php submit_button( __( 'Import Style Templates', 'admin-site-enhancements' ), 'button', 'asenha-upload-json-file'); ?>
						</form>
					</div>
				</div>
				<div class="footer-section export-import" id="asenha-export-import-entries">
					<div class="settings-box">
						<h3><?php echo esc_html__( 'Export Entries', 'admin-site-enhancements' ); ?></h3>
						<p><?php echo esc_html__( 'Export entries submitted via Form Builder in CSV, Excel (.xlsx), or JSON format.', 'admin-site-enhancements' ); ?></p>
						<form method="post" id="asenha-export-entries-form">
							<p>
								<label for="asenha_entries_export_form_id">
									<?php echo esc_html__( 'Form:', 'admin-site-enhancements' ); ?>
								</label>
								<select name="asenha_entries_export_form_id" id="asenha_entries_export_form_id" class="asenha-entries-export-form">
									<option value=""><?php echo esc_html__( 'Select a form', 'admin-site-enhancements' ); ?></option>
									<?php foreach ( $form_builder_forms as $form_builder_form ) : ?>
										<option value="<?php echo esc_attr( $form_builder_form->id ); ?>"><?php echo esc_html( '' === $form_builder_form->name ? __( '(Untitled form)', 'admin-site-enhancements' ) : $form_builder_form->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</p>
							<div id="asenha-entries-export-selection-panel" class="asenha-entries-export-options" style="display:none;">
								<div id="asenha-entries-export-fields-loading" class="asenha-entries-export-loading" style="display:none;">
									<span class="spinner is-active"></span>
									<span><?php echo esc_html__( 'Loading...', 'admin-site-enhancements' ); ?></span>
								</div>
								<div id="asenha-entries-export-fields-content" class="asenha-entries-export-content"></div>
								<p class="asenha-entries-export-section-heading">
									<strong><?php echo esc_html__( 'Additional information:', 'admin-site-enhancements' ); ?></strong>
								</p>
								<div id="asenha-entries-export-additional-info-options" class="asenha-entries-export-additional-info-options">
									<div class="asenha-entries-additional-info-list">
										<?php foreach ( $entries_export_additional_info_options as $additional_info_key => $additional_info_label ) : ?>
											<label>
												<input type="checkbox" class="asenha-entry-additional-info-checkbox" value="<?php echo esc_attr( $additional_info_key ); ?>" checked />
												<?php echo esc_html( $additional_info_label ); ?>
											</label>
										<?php endforeach; ?>
									</div>
								</div>
							</div>
							<div class="asenha-entries-export-date-range">
								<p>
									<label for="asenha_entries_export_date_from">
										<?php echo esc_html__( 'Date range:', 'admin-site-enhancements' ); ?>
									</label>
									<input type="text" id="asenha_entries_export_date_range_display" value="" placeholder="<?php echo esc_attr__( 'Defaults to all dates (all entries). Click to narrow the range.', 'admin-site-enhancements' ); ?>" readonly />
									<input type="hidden" name="asenha_entries_export_date_from" id="asenha_entries_export_date_from" value="" />
									<input type="hidden" name="asenha_entries_export_date_to" id="asenha_entries_export_date_to" value="" />
								</p>
							</div>
							<p>
								<label for="asenha_entries_export_format">
									<?php echo esc_html__( 'Export format:', 'admin-site-enhancements' ); ?>
								</label>
								<select name="asenha_entries_export_format" id="asenha_entries_export_format" class="asenha-entries-export-format">
									<option value="csv"><?php echo esc_html__( 'CSV', 'admin-site-enhancements' ); ?></option>
									<option value="xlsx"><?php echo esc_html__( 'Excel (.xlsx)', 'admin-site-enhancements' ); ?></option>
									<option value="json"><?php echo esc_html__( 'JSON', 'admin-site-enhancements' ); ?></option>
								</select>
							</p>
							<p><input type="hidden" name="asenha_export_action" value="export_entries" /></p>
							<input type="hidden" name="asenha_selected_entry_field_ids" id="asenha_selected_entry_field_ids" value="" />
							<input type="hidden" name="asenha_selected_entry_additional_info" id="asenha_selected_entry_additional_info" value="" />
							<p>
								<?php wp_nonce_field( 'asenha_export_nonce', 'asenha_export_nonce' ); ?>
								<?php wp_nonce_field( 'asenha_entries_export_fields_ajax_nonce_' . get_current_user_id(), 'asenha_entries_export_fields_ajax_nonce' ); ?>
								<?php submit_button( __( 'Export Entries', 'admin-site-enhancements' ), 'secondary', 'submit', false ); ?>
							</p>
						</form>
					</div>
				</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

	</div>
	<?php
	
	if ( ! bwasenha_fs()->can_use_premium_code__premium_only() ) {
		// Record the number of times changes were saved as well as the date of last save
		$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
		$changes_saved = ( isset( $_GET['settings-updated'] ) && ( 'true' == $_GET['settings-updated'] ) ) ? true : false;

		if ( $changes_saved ) {
			$current_date = date( 'Y-m-d', time() );
			if ( ! isset( $asenha_stats['first_save_date'] ) ) {
				$asenha_stats['first_save_date'] = $current_date;
				$asenha_stats['last_save_date'] = $current_date;
				$asenha_stats['save_count'] = 1;
				$asenha_stats['have_supported'] = false;
				$asenha_stats['support_nudge_dismissed'] = false;
				$asenha_stats['support_nudge_last_shown_date'] = '';
				$asenha_stats['support_nudge_last_shown_save_count'] = 0;
			} else {
				$asenha_stats['last_save_date'] = $current_date;
				$save_count = $asenha_stats['save_count'];
				$save_count++;
				$asenha_stats['save_count'] = $save_count;
			}
			update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );
		}
	}

}

/**
 * Check whether it's the year-end promo period
 * 
 * @since 7.8.11
 */
function is_yearend_promo_period() {
	// For year end promo between October 1 to December 31
	$current_month = intval( date( 'n', time() ) ); // n is for numeric value of month, 1 to 12
	if ( $current_month >= 10 ) {
		$is_yearend_promo_period = true;

		// Clear out last year's promo nudge dismissal data
		$current_year = date( 'Y', time() );
		$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
		if ( isset( $asenha_stats['promo_nudge_dismissed'] ) && $asenha_stats['promo_nudge_dismissed'] ) {
			$last_dismissed_year = date( 'Y', strtotime( $asenha_stats['promo_nudge_dismissed_date'] ) );
			if ( $current_year > $last_dismissed_year ) {
				$asenha_stats['promo_nudge_dismissed'] = false;
				$asenha_stats['promo_nudge_dismissed_date'] = '';
				update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );
			}
		}
	} else {
		$is_yearend_promo_period = false;
	}

	// For year end promo between November 15 to December 31
	// $tz = wp_timezone(); // WordPress timezone; or: new DateTimeZone('UTC')
	// $current_date = new DateTimeImmutable('now', $tz);
	// // $current_date = new DateTimeImmutable('2025-11-15', $tz); // For testing
	// // $current_date = new DateTimeImmutable('2026-01-01', $tz); // For testing
	// // $current_date = new DateTimeImmutable('2027-11-15', $tz); // For testing

	// $year  = (int) $current_date->format('Y');
	// $start = new DateTimeImmutable("$year-11-15 00:00:00", $tz);
	// $end   = new DateTimeImmutable("$year-12-31 23:59:59", $tz);

	// $is_between = ($current_date >= $start && $current_date <= $end);

	// if ( $is_between ) {
	// 	$is_yearend_promo_period = true;
	// } else {
	// 	$is_yearend_promo_period = false;
	// }
	
	// // Clear out last year's promo nudge dismissal data
	// if ( $is_yearend_promo_period ) {
	// 	$current_year = $year;
	// 	$asenha_stats = get_option( ASENHA_SLUG_U . '_stats', array() );
	// 	if ( isset( $asenha_stats['promo_nudge_dismissed'] ) && $asenha_stats['promo_nudge_dismissed'] ) {
	// 		$last_dismissed_year = date( 'Y', strtotime( $asenha_stats['promo_nudge_dismissed_date'] ) );
	// 		if ( $current_year > $last_dismissed_year ) {
	// 			$asenha_stats['promo_nudge_dismissed'] = false;
	// 			$asenha_stats['promo_nudge_dismissed_date'] = '';
	// 			update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );
	// 		}
	// 	}		
	// }
	
	return $is_yearend_promo_period;
}

/**
 * Suppress all notices, then add notice for successful settings update
 *
 * @since 1.1.0
 */
function asenha_suppress_add_notices() {

	global $plugin_page;

	// Suppress all notices

	if ( ASENHA_SLUG === $plugin_page ) {

		remove_all_actions( 'admin_notices' );

	}

	// Add notice for successful settings update

	if (
		isset( $_GET[ 'page' ] ) 
		&& ASENHA_SLUG == $_GET[ 'page' ]
		&& isset( $_GET[ 'settings-updated' ] ) 
		&& true == $_GET[ 'settings-updated' ]
	) {
		?>
			<script>
				jQuery(document).ready( function() {
					jQuery('.asenha-changes-saved').fadeIn(400).delay(2500).fadeOut(400);
				});
			</script>

		<?php
	}
}

/**
 * Suppress all generic notices on the plugin settings page
 *
 * @since 2.7.0
 */
function asenha_suppress_generic_notices() {

	global $plugin_page;

	// Suppress all notices

	if ( ASENHA_SLUG === $plugin_page ) {

		remove_all_actions( 'all_admin_notices' );

	}

}

/**
 * Restrict TinyMCE external plugins on the ASE settings page to ASE-owned scripts only.
 *
 * Third-party plugins register TinyMCE scripts via mce_external_plugins. When those
 * URLs contain words like "affiliate" or "ads", browser ad blockers can block them and
 * TinyMCE shows a "Failed to load plugin url" alert. ASE Custom Admin Footer editors do
 * not need those plugins.
 *
 * @since 9.0.2
 * @param array $plugins Map of TinyMCE plugin name => script URL.
 * @return array Filtered plugins map.
 */
function asenha_settings_page_mce_external_plugins( $plugins ) {
	if ( ! is_array( $plugins ) || empty( $plugins ) ) {
		return array();
	}

	$asenha_plugins = array();

	foreach ( $plugins as $name => $url ) {
		if ( is_string( $url ) && 0 === strpos( $url, ASENHA_URL ) ) {
			$asenha_plugins[ $name ] = $url;
		}
	}

	return $asenha_plugins;
}

/**
 * Enqueue admin scripts
 *
 * @since 1.0.0
 */
function asenha_admin_scripts( $hook_suffix ) {

	global $wp_version, $pagenow, $typenow, $taxnow, $hook_suffix, $current_user;

	$current_screen = get_current_screen();

	// Get all WP Enhancements options, default to empty array in case it's not been created yet
	$options = asenha_get_option_array( 'admin_site_enhancements', true );

	// For main page of this plugin

	if ( is_asenha() ) {
		wp_enqueue_style( 'asenha-jbox', ASENHA_URL . 'assets/css/jBox.all.min.css', array(), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-jbox', ASENHA_URL . 'assets/js/jBox.all.min.js', array(), ASENHA_VERSION, false );
		wp_enqueue_script( 'asenha-jsticky', ASENHA_URL . 'assets/js/jquery.jsticky.mod.min.js', array( 'jquery' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'asenha-js-cookie', ASENHA_URL . 'assets/js/js.cookie.min.js', array(), ASENHA_VERSION, false );

		// First, we unload the CodeMirror libraries included in WP core
		wp_deregister_script( 'wp-codemirror' );
		wp_deregister_script( 'code-editor' );
		wp_deregister_script( 'htmlhint' );
		wp_deregister_script( 'csslint' );
		wp_deregister_script( 'esprima' );
		wp_deregister_script( 'jshint' );

		// Then, we load ASENHA's CodeMirror libraries. In use, e.g. for Utilities >> Enable Custom Admin / Frontend CSS / ads.txt / app-ads.txt
		wp_enqueue_style( 'asenha-codemirror', ASENHA_URL . 'assets/css/codemirror/codemirror.min.css', array(), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-codemirror', ASENHA_URL . 'assets/js/codemirror/codemirror.min.js', array( 'jquery' ), ASENHA_VERSION, true );
		wp_enqueue_script( 'asenha-codemirror-htmlmixed-mode', ASENHA_URL . 'assets/js/codemirror/htmlmixed.js', array( 'asenha-codemirror' ), ASENHA_VERSION, true );
		wp_enqueue_script( 'asenha-codemirror-xml-mode', ASENHA_URL . 'assets/js/codemirror/xml.js', array( 'asenha-codemirror' ), ASENHA_VERSION, true );
		wp_enqueue_script( 'asenha-codemirror-javascript-mode', ASENHA_URL . 'assets/js/codemirror/javascript.js', array( 'asenha-codemirror' ), ASENHA_VERSION, true );
		wp_enqueue_script( 'asenha-codemirror-css-mode', ASENHA_URL . 'assets/js/codemirror/css.js', array( 'asenha-codemirror' ), ASENHA_VERSION, true );
		wp_enqueue_script( 'asenha-codemirror-markdown-mode', ASENHA_URL . 'assets/js/codemirror/markdown.js', array( 'asenha-codemirror' ), ASENHA_VERSION, true );

		// DataTables. In use, e.g. for Security >> Limit Login Attempts
		wp_enqueue_style( 'asenha-datatables', ASENHA_URL . 'assets/css/datatables/datatables.min.css', array(), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-datatables', ASENHA_URL . 'assets/js/datatables/datatables.min.js', array( 'jquery' ), ASENHA_VERSION, false );

		// Add WP media library assets
		wp_enqueue_media();

		// Add WP color picker assets
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );

		// We force loading the uncompressed version of TinyMCE. This ensures we load 'wp-tinymce-root' and then 'wp-tinymce', 
		// which prevents issue where the Visual tab is unusable in some scenarios
		$wp_scripts = wp_scripts();
		$wp_scripts->remove( 'wp-tinymce' );
		wp_register_tinymce_scripts( $wp_scripts, true );

		// Prevent third-party TinyMCE external plugins (e.g. ThirstyAffiliates, Advanced Ads) from loading on the
		// ASE settings page. Ad blockers often block URLs containing "affiliate" / "ads", which causes TinyMCE to
		// show "Failed to load plugin url" alerts for Custom Admin Footer editors that do not need those plugins.
		add_filter( 'mce_external_plugins', 'asenha_settings_page_mce_external_plugins', PHP_INT_MAX );

		$admin_page_script_dependencies = array( 'asenha-jsticky', 'asenha-jbox', 'asenha-js-cookie', 'asenha-codemirror-htmlmixed-mode', 'asenha-codemirror-xml-mode', 'asenha-codemirror-javascript-mode', 'asenha-codemirror-css-mode', 'asenha-codemirror-markdown-mode', 'asenha-datatables', 'wp-color-picker', 'wp-mediaelement', 'wp-tinymce-root', 'wp-tinymce' );

		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			if ( array_key_exists( 'form_builder', $options ) && $options['form_builder'] ) {
				wp_enqueue_style( 'asenha-flatpickr-default', ASENHA_URL . 'includes/premium/custom-content/cfgroup/assets/css/flatpickr/flatpickr.min.css', array(), ASENHA_VERSION );
				wp_enqueue_script( 'asenha-flatpickr', ASENHA_URL . 'includes/premium/custom-content/cfgroup/assets/js/flatpickr/flatpickr.min.js', array( 'jquery' ), ASENHA_VERSION, false );
				$admin_page_script_dependencies[] = 'asenha-flatpickr';
			}

			wp_enqueue_style(
				'asenha-select2',
				ASENHA_URL . 'assets/css/select2.min.css',
				array(),
				ASENHA_VERSION
			);
			wp_enqueue_script(
				'asenha-select2',
				ASENHA_URL . 'assets/js/select2.full.min.js',
				array( 'jquery' ),
				ASENHA_VERSION,
				false
			);
			$admin_page_script_dependencies[] = 'asenha-select2';
		}

		// Main style and script for the admin page
		$admin_page_style_dependencies = array( 'asenha-jbox', 'asenha-codemirror', 'asenha-datatables', 'wp-color-picker' );
		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			$admin_page_style_dependencies[] = 'asenha-select2';
		}
		wp_enqueue_style( 'asenha-admin-page', ASENHA_URL . 'assets/css/admin-page.css', $admin_page_style_dependencies, ASENHA_VERSION );
		wp_enqueue_script( 'asenha-admin-page', ASENHA_URL . 'assets/js/admin-page.js', $admin_page_script_dependencies, ASENHA_VERSION, false );
		
		$jsvars = array(
				'nonce'						=> wp_create_nonce( 'asenha-' . get_current_user_id() ),
				'siteUrl'					=> get_site_url(),
				'wpcontentUrl'				=> content_url(),
				'mediaFrameTitle' 			=> __( 'Select an Image', 'admin-site-enhancements'),
				'mediaFrameButtonText'		=> __( 'Use Selected Image', 'admin-site-enhancements'),
				'resetMenuNonce'			=> wp_create_nonce( 'reset-menu-nonce' ),
				'sendTestEmailNonce'		=> wp_create_nonce( 'send-test-email-nonce_' . get_current_user_id() ),
				'formBuilderSendTestEmailNonce'		=> wp_create_nonce( 'formbuilder_ajax' ),
				'expandText'				=> __( 'Expand', 'admin-site-enhancements'),
				'collapseText'				=> __( 'Collapse', 'admin-site-enhancements'),
				'contactFormShortcodeCopied'	=> __( 'Shortcode copied!', 'admin-site-enhancements' ),
				'dataTable'					=> array(
					'emptyTable'	=> __( 'No data available in table', 'admin-site-enhancements' ),
					'info'			=> __( 'Showing _START_ to _END_ of _TOTAL_ entries', 'admin-site-enhancements' ),
					'infoEmpty'		=> __( 'Showing 0 to 0 of 0 entries', 'admin-site-enhancements' ),
					'infoFiltered'	=> __( '(filtered from _MAX_ total entries)', 'admin-site-enhancements' ),
					'lengthMenu'	=> __( 'Show _MENU_ entries', 'admin-site-enhancements' ),
					'search'		=> __( 'Search:', 'admin-site-enhancements' ),
					'zeroRecords'	=> __( 'No matching records found', 'admin-site-enhancements' ),
					'paginate'		=> array(
					    'first'		=> __( 'First', 'admin-site-enhancements' ),
					    'last'		=> __( 'Last', 'admin-site-enhancements' ),
					    'next'		=> __( 'Next', 'admin-site-enhancements' ),
					    'previous'	=> __( 'Previous', 'admin-site-enhancements' ),
					),				
				),
				'limitLoginAttempts'			=> array(
					/* translators: %s is an IP address */
					'releaseLockSuccess' => __( 'Lock released for %s.', 'admin-site-enhancements' ),
					'releaseLockError' => __( 'Could not release lock. Please try again.', 'admin-site-enhancements' ),
				),
		);

		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			$jsvars['rescanExtraElementsWorkingText'] = __( 'Rescanning…', 'admin-site-enhancements' );
			$jsvars['rescanExtraElementsDoneText'] = __( 'Done. Reloading…', 'admin-site-enhancements' );
			$jsvars['rescanExtraElementsFailedText'] = __( 'Rescan failed. Please try again.', 'admin-site-enhancements' );

			$jsvars['limitLoginAttempts']['whitelistAdded'] = __( 'Added to whitelist. Remember to save changes.', 'admin-site-enhancements' );
			$jsvars['limitLoginAttempts']['whitelistAlreadyAdded'] = __( 'This IP is already in the whitelist. Remember to save changes.', 'admin-site-enhancements' );
			$jsvars['limitLoginAttempts']['whitelistedLabel'] = __( 'Whitelisted', 'admin-site-enhancements' );

			$jsvars['snippetsExportActiveInfo'] = __( 'Only active snippets will be exported.', 'admin-site-enhancements' );
			$jsvars['snippetsExportByTypesInfo'] = __( 'Select snippet types to export.', 'admin-site-enhancements' );
			$jsvars['snippetsExportSelectTypesLabel'] = __( 'Select snippet types to export:', 'admin-site-enhancements' );
			$jsvars['snippetsExportNoCategoriesInfo'] = __( 'No categories found.', 'admin-site-enhancements' );
			$jsvars['snippetsExportNoSnippetsInfo'] = __( 'No snippets found.', 'admin-site-enhancements' );
			$jsvars['snippetsExportSelectCategoriesLabel'] = __( 'Select categories to export:', 'admin-site-enhancements' );
			$jsvars['snippetsExportSelectSnippetsLabel'] = __( 'Select snippets to export:', 'admin-site-enhancements' );
			$jsvars['snippetsExportEditLabel'] = __( 'View', 'admin-site-enhancements' );
			$jsvars['snippetTypeCssLabel'] = __( 'CSS/SCSS snippets', 'admin-site-enhancements' );
			$jsvars['snippetTypeJsLabel'] = __( 'JS snippets', 'admin-site-enhancements' );
			$jsvars['snippetTypeHtmlLabel'] = __( 'HTML snippets', 'admin-site-enhancements' );
			$jsvars['snippetTypePhpLabel'] = __( 'PHP snippets', 'admin-site-enhancements' );
			$jsvars['snippetsExportNoCategoriesSelectedAlert'] = __( 'Please select at least one category.', 'admin-site-enhancements' );
			$jsvars['snippetsExportNoSnippetsSelectedAlert'] = __( 'Please select at least one snippet.', 'admin-site-enhancements' );
			$jsvars['snippetsExportNoTypesSelectedAlert'] = __( 'Please select at least one snippet type.', 'admin-site-enhancements' );
			$jsvars['formsExportNoFormsInfo'] = __( 'No forms found.', 'admin-site-enhancements' );
			$jsvars['formsExportSelectFormsLabel'] = __( 'Select forms to export:', 'admin-site-enhancements' );
			$jsvars['formsExportEditLabel'] = __( 'Edit', 'admin-site-enhancements' );
			$jsvars['formsExportNoFormsSelectedAlert'] = __( 'Please select at least one form.', 'admin-site-enhancements' );
			$jsvars['styleTemplatesExportNoTemplatesInfo'] = __( 'No style templates found.', 'admin-site-enhancements' );
			$jsvars['styleTemplatesExportSelectTemplatesLabel'] = __( 'Select style templates to export:', 'admin-site-enhancements' );
			$jsvars['styleTemplatesExportEditLabel'] = __( 'Edit', 'admin-site-enhancements' );
			$jsvars['styleTemplatesExportNoTemplatesSelectedAlert'] = __( 'Please select at least one style template.', 'admin-site-enhancements' );
			$jsvars['entriesExportNoFieldsInfo'] = __( 'No fields found for the selected form.', 'admin-site-enhancements' );
			$jsvars['entriesExportSelectFieldsLabel'] = __( 'Select fields to export:', 'admin-site-enhancements' );
			$jsvars['entriesExportSelectFormAlert'] = __( 'Please select a form to export entries from.', 'admin-site-enhancements' );
			$jsvars['entriesExportNoFieldsSelectedAlert'] = __( 'Please select at least one field to export.', 'admin-site-enhancements' );
			$jsvars['entriesExportInvalidDateRangeAlert'] = __( 'The start date cannot be later than the end date.', 'admin-site-enhancements' );
			$jsvars['entriesExportDateFormatPhp'] = get_option( 'date_format', 'F j, Y' );
			$jsvars['cctExportAjaxAction'] = 'asenha_get_cct_definitions_for_export';
			$jsvars['cctExportNoDefinitionsInfo'] = __( 'No definitions found.', 'admin-site-enhancements' );
			$jsvars['cctExportSelectDefinitionsLabel'] = __( 'Select definitions to export:', 'admin-site-enhancements' );
			$jsvars['cctExportEditLabel'] = __( 'Edit', 'admin-site-enhancements' );
			$jsvars['cctExportLoadError'] = __( 'Could not load definitions. Please try again.', 'admin-site-enhancements' );
			$jsvars['cctExportNoManualSelectionAlert'] = __( 'Please select at least one definition for each entity type set to manual selection.', 'admin-site-enhancements' );
			$jsvars['cctExportNoEntitySelectedAlert'] = __( 'Please set at least one Custom Content Types selector to All or Manual selection.', 'admin-site-enhancements' );

			$jsvars['disableGutenbergAlwaysNonce'] = wp_create_nonce( 'asenha-search-posts-disable-gutenberg' );
			$jsvars['disableGutenbergAlwaysPlaceholder'] = __( 'Search posts…', 'admin-site-enhancements' );
		}

		wp_localize_script( 
			'asenha-admin-page', 
			'adminPageVars',
			$jsvars
		);

	}

	// Enqueue on all wp-admin

	wp_enqueue_style( 'asenha-wp-admin', ASENHA_URL . 'assets/css/wp-admin.css', array(), ASENHA_VERSION );

	// Content Management >> Show IDs, for list tables in wp-admin, e.g. All Posts page

	if ( ( false !== strpos( $current_screen->base, 'edit' ) ) // List tables for pages, posts, taxonomies
		|| ( false !== strpos( $current_screen->base, 'users' ) ) // Users list table
		|| ( false !== strpos( $current_screen->base, 'upload' ) ) // Media list table
	) {
		wp_enqueue_style( 'asenha-list-table', ASENHA_URL . 'assets/css/list-table.css', array(), ASENHA_VERSION );
	}
	
    if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
		// Content Management >> Custom Content Types: On CPT and custom taxonomy creation screens
		if ( ( $pagenow == 'post-new.php' && ( $typenow == 'asenha_cpt' || $typenow == 'asenha_ctax' || $typenow == 'options_page_config' ) ) 
			|| ( $pagenow == 'post.php' && ( $typenow == 'asenha_cpt' || $typenow == 'asenha_ctax' || $typenow == 'options_page_config' ) )
		) {
			wp_enqueue_style( 'asenha-cpt-ctax-optionp', ASENHA_URL . 'includes/premium/custom-content/assets/css/cpt-ctax-optionp.css', array(), ASENHA_VERSION );
			wp_enqueue_script( 'asenha-cpt-ctax-optionp', ASENHA_URL . 'includes/premium/custom-content/assets/js/cpt-ctax-optionp.js', array(), ASENHA_VERSION, false );
		}
		if ( ( $pagenow == 'post-new.php' || $pagenow == 'post.php' ) && $typenow == 'asenha_cfgroup' ) {
			wp_enqueue_style( 'asenha-cfgroup', ASENHA_URL . 'includes/premium/custom-content/assets/css/cfgroup.css', array(), ASENHA_VERSION );
			wp_enqueue_script( 'asenha-cfgroup', ASENHA_URL . 'includes/premium/custom-content/assets/js/cfgroup.js', array(), ASENHA_VERSION, false );			
		}
    }

	// Content Management >> Enable Media Replacement
	
	if ( ( $current_screen->base == 'upload' ) // Media list table
		|| ( $current_screen->id == 'attachment' ) // Media edit page
	) {
		// wp_enqueue_style( 'asenha-jbox', ASENHA_URL . 'assets/css/jBox.all.min.css', array(), ASENHA_VERSION );
		// wp_enqueue_script( 'asenha-jbox', ASENHA_URL . 'assets/js/jBox.all.min.js', array(), ASENHA_VERSION, false );
		wp_enqueue_media();
		wp_enqueue_style( 'asenha-media-replace', ASENHA_URL . 'assets/css/media-replace.css', array(), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-media-replace', ASENHA_URL . 'assets/js/media-replace.js', array( 'media-editor' ), ASENHA_VERSION, false );

		$media_replace = array(
			'selectMediaText'			=> __( 'Select New Media File', 'admin-site-enhancements' ),
			'performReplacementText'	=> __( 'Perform Replacement', 'admin-site-enhancements' ),
			'nonce'						=> wp_create_nonce( 'asenha_media_replace_nonce' ),
			'confirmTitle'				=> __( 'Confirm Media Replacement', 'admin-site-enhancements' ),
			'mimeTypeWarning'			=> __( 'The selected image is of a different type than the image to replace. Please choose an image with the same type.', 'admin-site-enhancements' ),
			'analyzingText'				=> __( 'Analyzing replacement...', 'admin-site-enhancements' ),
			'errorAnalyzing'			=> __( 'Error analyzing replacement.', 'admin-site-enhancements' ),
			'errorServer'				=> __( 'Error communicating with server.', 'admin-site-enhancements' ),
			'warningLabel'				=> __( 'Warning', 'admin-site-enhancements' ),
			'currentImageLabel'			=> __( 'Current:', 'admin-site-enhancements' ),
			'replacementImageLabel'		=> __( 'Replacement:', 'admin-site-enhancements' ),
			'specialUsageLabel'			=> __( 'Special Usage Detected', 'admin-site-enhancements' ),
			'filesToReplaceLabel'		=> __( 'Files to be replaced', 'admin-site-enhancements' ),
			'replacementFilesLabel'		=> __( 'Replacement files', 'admin-site-enhancements' ),
			'postsUsingMediaLabel'		=> __( 'Used in:', 'admin-site-enhancements' ),
			'noPostsLabel'				=> __( 'No posts currently use this media file.', 'admin-site-enhancements' ),
			'editLabel'					=> __( 'Edit', 'admin-site-enhancements' ),
			'cancelLabel'				=> __( 'Cancel', 'admin-site-enhancements' ),
			'confirmLabel'				=> __( 'Confirm Replacement', 'admin-site-enhancements' ),
			'preserveFilenameLabel'		=> __( 'Preserve the current filename(s). Just change the media content.', 'admin-site-enhancements' ),
			'updatePostTitleLabel'		=> __( 'Update post_title and post_name', 'admin-site-enhancements' ),
			'afterReplacementLabel'		=> __( 'After replacement:', 'admin-site-enhancements' ),
			'postTitleLabel'			=> __( 'Title (post_title):', 'admin-site-enhancements' ),
			'postNameLabel'				=> __( 'Permalink slug (post_name):', 'admin-site-enhancements' ),
		);
		
		wp_localize_script(
			'asenha-media-replace', 
			'mediaReplace',
			$media_replace
		);

	}

	// Admin Interface >> Admin Menu Organizer
	if ( 'settings_page_admin-menu-organizer' == $current_screen->base ) {
		// Re-register and re-enqueue jQuery UI Core and plugins required for sortable, draggable and droppable when ordering menu items
		wp_deregister_script( 'jquery-ui-core' );
		wp_register_script( 'jquery-ui-core', get_site_url() . '/wp-includes/js/jquery/ui/core.min.js', array( 'jquery' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'jquery-ui-core' );

		if ( version_compare( $wp_version, '5.6.0', '>=' ) ) {

			wp_deregister_script( 'jquery-ui-mouse' );
			wp_register_script( 'jquery-ui-mouse', get_site_url() . '/wp-includes/js/jquery/ui/mouse.min.js', array( 'jquery-ui-core' ), ASENHA_VERSION, false );
			wp_enqueue_script( 'jquery-ui-mouse' );

		} else {

			wp_deregister_script( 'jquery-ui-widget' );
			wp_register_script( 'jquery-ui-widget', get_site_url() . '/wp-includes/js/jquery/ui/widget.min.js', array( 'jquery' ), ASENHA_VERSION, false );
			wp_enqueue_script( 'jquery-ui-widget' );

			wp_deregister_script( 'jquery-ui-mouse' );
			wp_register_script( 'jquery-ui-mouse', get_site_url() . '/wp-includes/js/jquery/ui/mouse.min.js', array( 'jquery-ui-core', 'jquery-ui-widget' ), ASENHA_VERSION, false );
			wp_enqueue_script( 'jquery-ui-mouse' );

		}

		wp_deregister_script( 'jquery-ui-sortable' );
		wp_register_script( 'jquery-ui-sortable', get_site_url() . '/wp-includes/js/jquery/ui/sortable.min.js', array( 'jquery-ui-mouse' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_deregister_script( 'jquery-ui-draggable' );
		wp_register_script( 'jquery-ui-draggable', get_site_url() . '/wp-includes/js/jquery/ui/draggable.min.js', array( 'jquery-ui-mouse' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'jquery-ui-draggable' );

		wp_deregister_script( 'jquery-ui-droppable' );
		wp_register_script( 'jquery-ui-droppable', get_site_url() . '/wp-includes/js/jquery/ui/droppable.min.js', array( 'jquery-ui-draggable' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'jquery-ui-droppable' );

		// Script to set behaviour and actions of the sortable menu
		wp_enqueue_script( 'asenha-custom-admin-menu', ASENHA_URL . 'assets/js/custom-admin-menu.js', array( 'jquery-ui-draggable' ), ASENHA_VERSION, false );

		wp_enqueue_style( 'asenha-admin-menu-organizer', ASENHA_URL . 'assets/css/admin-menu-organizer.css', array(), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-admin-menu-organizer', ASENHA_URL . 'assets/js/admin-menu-organizer.js', array( 'asenha-custom-admin-menu' ), ASENHA_VERSION, false );

		$amo_page_vars = array(
			'saveMenuNonce'  => wp_create_nonce( 'save-menu-nonce' ),
			'resetMenuNonce' => wp_create_nonce( 'reset-menu-nonce' ),
			'strings'        => array(
				'saveChangesError' => __( 'Unable to save changes. Please reload the page and try again.', 'admin-site-enhancements' ),
			),
	);

	if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
		$admin_menu_organizer = new ASENHA\Classes\Admin_Menu_Organizer;
		$amo_capabilities = $admin_menu_organizer->get_all_capabilities__premium_only();
		$amo_core_capabilities = $admin_menu_organizer->get_wordpress_core_capabilities__premium_only();
		$amo_built_in_capability_payload = $admin_menu_organizer->get_signed_built_in_menu_rule_capability_payload__premium_only();
		$admin_colors = array();

		wp_enqueue_script(
			'asenha-amo-select2',
			ASENHA_URL . 'includes/premium/custom-content/cfgroup/assets/js/select2/select2.min.js',
			array( 'jquery' ),
			ASENHA_VERSION,
			false
		);
		wp_enqueue_style(
			'asenha-amo-select2',
			ASENHA_URL . 'includes/premium/custom-content/cfgroup/assets/js/select2/select2.css',
			array( 'asenha-admin-menu-organizer' ),
			ASENHA_VERSION
		);
		
		// Enqueue wp-color-picker for custom menu styling
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		
		// Enqueue icon picker assets
		wp_enqueue_style( 'asenha-icon-picker', ASENHA_URL . 'assets/premium/css/icon-picker.css', array( 'asenha-admin-menu-organizer' ), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-icon-picker', ASENHA_URL . 'assets/premium/js/icon-picker.js', array( 'jquery', 'asenha-admin-menu-organizer' ), ASENHA_VERSION, false );
		
		// Get current admin color scheme
		global $_wp_admin_css_colors;
		$current_color = get_user_option( 'admin_color' );
		if ( empty( $current_color ) || ! isset( $_wp_admin_css_colors[ $current_color ] ) ) {
			$current_color = 'fresh';
		}
		if ( isset( $_wp_admin_css_colors[ $current_color ] ) ) {
			$color_scheme = $_wp_admin_css_colors[ $current_color ];
			$admin_colors = array(
				'text' => isset( $color_scheme->colors[2] ) ? '#' . $color_scheme->colors[2] : '#a7aaad',
				'background' => isset( $color_scheme->colors[0] ) ? '#' . $color_scheme->colors[0] : '#23282d',
			);
		}

		$amo_page_vars['loadIconLibraryNonce'] = wp_create_nonce( 'load-icon-library-nonce' );
		$amo_page_vars['searchUsersNonce'] = wp_create_nonce( 'search-users-for-admin-menu-visibility' );
		$amo_page_vars['builtInCapabilityMapPayload'] = $amo_built_in_capability_payload['payload'];
		$amo_page_vars['builtInCapabilityMapSignature'] = $amo_built_in_capability_payload['signature'];
		$amo_page_vars['capabilities'] = $amo_capabilities;
		$amo_page_vars['coreCapabilities'] = $amo_core_capabilities;
		$amo_page_vars['adminColors'] = $admin_colors;
		$amo_page_vars['strings'] = array_merge(
			$amo_page_vars['strings'],
			array(
			// Menu/Submenu labels.
			'addMenu' => __( 'Add Menu', 'admin-site-enhancements' ),
			'submenu' => __( 'Submenu', 'admin-site-enhancements' ),
			'menuTitle' => __( 'Menu Title', 'admin-site-enhancements' ),
			'addSubmenu' => __( 'Add Submenu', 'admin-site-enhancements' ),
			'options' => __( 'Options', 'admin-site-enhancements' ),

			// Form Fields - Basic.
			'target' => __( 'Target:', 'admin-site-enhancements' ),
			'url' => __( 'URL', 'admin-site-enhancements' ),
			'none' => __( 'None', 'admin-site-enhancements' ),
			'targetUrl' => __( 'Target URL:', 'admin-site-enhancements' ),
			'icon' => __( 'Icon:', 'admin-site-enhancements' ),
			'requiredCapability' => __( 'Required Capability:', 'admin-site-enhancements' ),
			'alwaysShowUsersPlaceholder' => __( 'Select users', 'admin-site-enhancements' ),

			// Form Fields - Placeholders and Hints.
			'placeholderUrl' => __( 'e.g. /wp-admin/admin.php?page=my-page', 'admin-site-enhancements' ),
			'placeholderIcon' => __( 'e.g. data:image/svg+xml;base64,...', 'admin-site-enhancements' ),
			'hintIcon' => __( 'Enter a Dashicon class (e.g. dashicons-admin-generic)', 'admin-site-enhancements' ),
			'changeIcon' => __( 'Change Icon', 'admin-site-enhancements' ),
			'searchIcon' => __( 'Search...', 'admin-site-enhancements' ),
			'asenhUrl' => ASENHA_URL,

			// Styling Options (Pro).
			'menuStyle' => __( 'Menu Style', 'admin-site-enhancements' ),
			'textTransform' => __( 'Text Transform:', 'admin-site-enhancements' ),
			'upperCase' => __( 'UPPER CASE', 'admin-site-enhancements' ),
			'titleCase' => __( 'Title Case', 'admin-site-enhancements' ),
			'lowerCase' => __( 'lower case', 'admin-site-enhancements' ),
			'fontSize' => __( 'Font Size:', 'admin-site-enhancements' ),
			'smaller' => __( 'Smaller', 'admin-site-enhancements' ),
			'normal' => __( 'Normal', 'admin-site-enhancements' ),
			'larger' => __( 'Larger', 'admin-site-enhancements' ),
			'fontWeight' => __( 'Font Weight:', 'admin-site-enhancements' ),
			'medium' => __( 'Medium', 'admin-site-enhancements' ),
			'bold' => __( 'Bold', 'admin-site-enhancements' ),
			'alignment' => __( 'Alignment:', 'admin-site-enhancements' ),
			'left' => __( 'Left', 'admin-site-enhancements' ),
			'center' => __( 'Center', 'admin-site-enhancements' ),
			'right' => __( 'Right', 'admin-site-enhancements' ),
			'color' => __( 'Color:', 'admin-site-enhancements' ),
			'title' => __( 'Title', 'admin-site-enhancements' ),
			'background' => __( 'Background', 'admin-site-enhancements' ),
			'lineStyle' => __( 'Line Style:', 'admin-site-enhancements' ),
			'noLine' => __( 'No line', 'admin-site-enhancements' ),
			'underline' => __( 'Underline', 'admin-site-enhancements' ),
			'sideline' => __( 'Sideline', 'admin-site-enhancements' ),

			// Capability Groups.
			'keyWpCoreCapabilities' => __( 'Key WordPress Core Capabilities', 'admin-site-enhancements' ),
			'otherWpCoreCapabilities' => __( 'Other WordPress Core Capabilities', 'admin-site-enhancements' ),
			'customCapabilities' => __( 'Custom Capabilities', 'admin-site-enhancements' ),

			// Warning Messages.
			'externalUrlWarning' => __( '⚠️ External URLs will open in the same window.', 'admin-site-enhancements' ),
			)
		);
	}

	wp_localize_script(
		'asenha-custom-admin-menu',
		'amoPageVars',
		$amo_page_vars
	);
	}

	// Admin Interface >> Admin Bar Custom Elements (Pro)
	if ( $current_screen && 'settings_page_asenha-admin-bar' === $current_screen->base ) {
		wp_deregister_script( 'jquery-ui-core' );
		wp_register_script( 'jquery-ui-core', get_site_url() . '/wp-includes/js/jquery/ui/core.min.js', array( 'jquery' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'jquery-ui-core' );

		if ( version_compare( $wp_version, '5.6.0', '>=' ) ) {

			wp_deregister_script( 'jquery-ui-mouse' );
			wp_register_script( 'jquery-ui-mouse', get_site_url() . '/wp-includes/js/jquery/ui/mouse.min.js', array( 'jquery-ui-core' ), ASENHA_VERSION, false );
			wp_enqueue_script( 'jquery-ui-mouse' );

		} else {

			wp_deregister_script( 'jquery-ui-widget' );
			wp_register_script( 'jquery-ui-widget', get_site_url() . '/wp-includes/js/jquery/ui/widget.min.js', array( 'jquery' ), ASENHA_VERSION, false );
			wp_enqueue_script( 'jquery-ui-widget' );

			wp_deregister_script( 'jquery-ui-mouse' );
			wp_register_script( 'jquery-ui-mouse', get_site_url() . '/wp-includes/js/jquery/ui/mouse.min.js', array( 'jquery-ui-core', 'jquery-ui-widget' ), ASENHA_VERSION, false );
			wp_enqueue_script( 'jquery-ui-mouse' );

		}

		wp_deregister_script( 'jquery-ui-sortable' );
		wp_register_script( 'jquery-ui-sortable', get_site_url() . '/wp-includes/js/jquery/ui/sortable.min.js', array( 'jquery-ui-mouse' ), ASENHA_VERSION, false );
		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_enqueue_style( 'asenha-admin-bar-custom-elements', ASENHA_URL . 'assets/premium/css/admin-bar-custom-elements.css', array(), ASENHA_VERSION );
		wp_enqueue_script( 'asenha-admin-bar-custom-elements', ASENHA_URL . 'assets/premium/js/admin-bar-custom-elements.js', array( 'jquery-ui-sortable' ), ASENHA_VERSION, false );

		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			wp_enqueue_style( 'asenha-icon-picker', ASENHA_URL . 'assets/premium/css/icon-picker.css', array( 'asenha-admin-bar-custom-elements' ), ASENHA_VERSION );
			wp_enqueue_script( 'asenha-icon-picker', ASENHA_URL . 'assets/premium/js/icon-picker.js', array( 'jquery', 'asenha-admin-bar-custom-elements' ), ASENHA_VERSION, false );

			$admin_bar_custom_elements = new ASENHA\Classes\Admin_Bar_Custom_Elements;
			wp_localize_script(
				'asenha-admin-bar-custom-elements',
				'abcePageVars',
				$admin_bar_custom_elements->get_localize_vars__premium_only()
			);
		}
	}

	// Utilities >> Email Delivery Log
	
	if ( 'tools_page_email-delivery-log' == $hook_suffix ) {
		wp_enqueue_style('jquery-ui-css', ASENHA_URL . 'assets/premium/css/jquery-ui/jquery-ui.min.css');
		wp_enqueue_style( 'asenha-email-delivery-log', ASENHA_URL . 'assets/premium/css/email-delivery-log.css' );
		wp_enqueue_script('jquery-ui');
        // wp_enqueue_script( 'jquery-ui-datepicker' );
        wp_enqueue_script( 'jquery-ui-tabs' );
        wp_enqueue_script('asenha-email-delivery-log', ASENHA_URL . 'assets/premium/js/email-delivery-log.js');

		$nonce = wp_create_nonce( 'email-delivery-log' . get_current_user_id() );
        wp_localize_script('asenha-email-delivery-log', 'emailLog',
            array( 
                // 'ajax_url' => admin_url( 'admin-ajax.php' ),
                // 'confirm' => __('Are you sure to delete all?', 'admin-site-enhancements' )
                'nonce'		=> $nonce,
            )
        );
	}
	
	// Utilities >> Image Sizes Panel∂
	
	if ( 'post' == $current_screen->base && 'attachment' == $current_screen->id ) {
		global $post;
		// Only enqueue if the attachment is an image
		if ( property_exists( $post, 'post_mime_type' ) && false !== strpos( $post->post_mime_type, 'image' ) ) {
			wp_enqueue_style( 'asenha-image-sizes-panel', ASENHA_URL . 'assets/css/image-sizes-panel.css' );
			if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
				wp_enqueue_script( 'asenha-popper', ASENHA_URL . 'assets/premium/js/popper.min.js', array() );
				wp_enqueue_script( 'asenha-tippy', ASENHA_URL . 'assets/premium/js/tippy-bundle.umd.min.js', array( 'asenha-popper' ) );
				wp_enqueue_script( 'asenha-clipboard-js', ASENHA_URL . 'assets/premium/js/clipboard.min.js', array( 'jquery', 'asenha-tippy' ) );
				wp_enqueue_script( 'asenha-image-sizes-panel', ASENHA_URL . 'assets/premium/js/image-sizes-panel.js', array( 'asenha-clipboard-js',  ) );
			}
		}
	}

	// Code Snippets Manager
	if ( ( 'post' == $current_screen->base && 'asenha_code_snippet' == $current_screen->id )
		|| ( 'edit' == $current_screen->base && 'edit-asenha_code_snippet' == $current_screen->id )
	) {
		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			wp_enqueue_script( 'asenha-popper', ASENHA_URL . 'assets/premium/js/popper.min.js', array() );
			wp_enqueue_script( 'asenha-tippy', ASENHA_URL . 'assets/premium/js/tippy-bundle.umd.min.js', array( 'asenha-popper' ) );
			wp_enqueue_script( 'asenha-clipboard-js', ASENHA_URL . 'assets/premium/js/clipboard.min.js', array( 'jquery', 'asenha-tippy' ) );
		}
	}

	// Content Management >> Hide Admin Notices
	if ( array_key_exists( 'hide_admin_notices', $options ) && $options['hide_admin_notices'] ) {

		$hide_for_nonadmins = isset( $options['hide_admin_notices_for_nonadmins'] ) ? $options['hide_admin_notices_for_nonadmins'] : false;
		
		$minimum_capability = 'manage_options';

		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			if ( $hide_for_nonadmins ) {
				$minimum_capability = 'read';
			}
		}

		if ( current_user_can( $minimum_capability ) ) {
			wp_enqueue_style( 'asenha-jbox', ASENHA_URL . 'assets/css/jBox.all.min.css', array(), ASENHA_VERSION );
			wp_enqueue_script( 'asenha-jbox', ASENHA_URL . 'assets/js/jBox.all.min.js', array(), ASENHA_VERSION, false );
			wp_enqueue_style( 'asenha-hide-admin-notices', ASENHA_URL . 'assets/css/hide-admin-notices.css', array(), ASENHA_VERSION );
			wp_enqueue_script( 'asenha-hide-admin-notices', ASENHA_URL . 'assets/js/hide-admin-notices.js', array( 'asenha-jbox' ), ASENHA_VERSION, false );			
		}
	}
	
	if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
		// Utilities >> Local User Avatar
		// https://plugins.trac.wordpress.org/browser/simple-user-avatar/tags/4.3/admin/class-sua-admin.php
		if ( array_key_exists( 'local_user_avatar', $options ) && $options['local_user_avatar'] ) {
			if ( in_array( $pagenow, array( 'users.php', 'profile.php', 'user-new.php', 'user-edit.php' ) ) ) {

				// Enqueue WordPress Media Library
				wp_enqueue_media();

				wp_enqueue_style( 'asenha-local-user-avatar', ASENHA_URL . 'assets/premium/css/local-user-avatar.css', array(), ASENHA_VERSION );
				wp_enqueue_script( 'asenha-local-user-avatar', ASENHA_URL . 'assets/premium/js/local-user-avatar.js', array(), ASENHA_VERSION, false );

				// Get default avatar URL by user_email
				$data = array(
					'default_avatar_src'    => get_default_avatar_url_by_email__premium_only( $current_user->user_email, 96 ),
					'default_avatar_srcset' => get_default_avatar_url_by_email__premium_only( $current_user->user_email, ( 96 * 2 ) ) . ' 2x',
					'input_name'            => 'local_user_avatar_attachment_id',
					'add_media_title'		=> __( 'Select Profile Picture', 'admin-site-enhancements' ),
					'button_text'			=> __( 'Use as Profile Picture', 'admin-site-enhancements' ),
				);
				wp_localize_script( 'asenha-local-user-avatar', 'lua_obj', $data );
			}	
		}
	}

	if ( array_key_exists( 'disable_user_account', $options ) && $options['disable_user_account'] && 'users.php' === $pagenow ) {
		wp_enqueue_script( 'asenha-disable-user-account', ASENHA_URL . 'assets/js/disable-user-account.js', array( 'jquery' ), ASENHA_VERSION, true );
		wp_localize_script(
			'asenha-disable-user-account',
			'asenhaDisableUserAccount',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'asenha_user_account_toggle' ),
			)
		);
	}

	// Utilities >> Multiple User Roles
	if ( array_key_exists( 'multiple_user_roles', $options ) && $options['multiple_user_roles'] ) {
		if ( 'user-edit.php' == $hook_suffix || 'user-new.php' == $hook_suffix || 'profile.php' == $hook_suffix ) {
			// Only replace roles dropdown with checkboxes for users that can assign roles to other users, e.g. administrators
			if ( current_user_can( 'promote_users', get_current_user_id() ) ) {
				wp_enqueue_script( 'asenha-multiple-user-roles', ASENHA_URL . 'assets/js/multiple-user-roles.js', array( 'jquery' ), ASENHA_VERSION, false );
			}
		}
	}
	
	$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
	$hide_promo_nudge = false;
	$is_yearend_promo_period = is_yearend_promo_period();

	if ( ! bwasenha_fs()->can_use_premium_code__premium_only() ) {
		// Pass on ASENHA stats to admin-page.js to determine whether to show support nudge
		$current_date = date( 'Y-m-d', time() );
		$show_support_nudge = false;

		$asenha_stats_localized = array(
			'firstSaveDate' 		=> '',
			'lastSaveDate' 			=> '',
			'saveCount' 			=> 0,
			'hideUpgradeNudge'		=> false,
			'hidePromoNudge'		=> false,
			'showSupportNudge'		=> false,
		);
		
		if ( ! empty( $asenha_stats ) ) {
			
			$hide_upgrade_nudge = ( isset( $asenha_stats['upgrade_nudge_dismissed'] ) ) ? $asenha_stats['upgrade_nudge_dismissed'] : false;
			$hide_promo_nudge = ( isset( $asenha_stats['promo_nudge_dismissed'] ) ) ? $asenha_stats['promo_nudge_dismissed'] : false;
			$have_supported = ( isset( $asenha_stats['have_supported'] ) ) ? $asenha_stats['have_supported'] : false;
			$changes_saved = ( isset( $_GET['settings-updated'] ) && ( 'true' == sanitize_text_field( $_GET['settings-updated'] ) ) ) ? true : false;
			$save_count = ( isset( $asenha_stats['save_count'] ) ) ? $asenha_stats['save_count'] : 0;
			
			// Compensate for redirect from settings-updated=true URL
			if ( $changes_saved ) {
				$save_count = $save_count + 1;
			} else {
				$save_count = $save_count;			
			}

			$saves_to_nudge_support = 10;
			if ( $save_count < $saves_to_nudge_support ) {
				$save_count_modulo = -1;
			} else {
				$save_count_modulo = $save_count % $saves_to_nudge_support;		
			}
			
			// User have not supported ASE
			if ( false === $have_supported ) {
				
				// Support nudge have not been dismissed
				if ( isset( $asenha_stats['support_nudge_dismissed'] ) 
					&& false === $asenha_stats['support_nudge_dismissed'] 
				) {
					// Show support nudge after every x saves
					if ( $save_count_modulo >= 0 ) {
						$show_support_nudge = true;
					} else {
						$show_support_nudge = false;				
					}
					if ( $show_support_nudge && $save_count_modulo >= 0 ) {
						$asenha_stats['support_nudge_last_shown_date'] = $current_date;
						$asenha_stats['support_nudge_last_shown_save_count'] = $save_count;
						update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );				
					}
				} else {
					if ( $save_count_modulo == 0 ) {
	                    $support_nudge_last_shown_save_count = isset( $asenha_stats['support_nudge_last_shown_save_count'] ) ? $asenha_stats['support_nudge_last_shown_save_count'] : 0;

						if ( $save_count > $support_nudge_last_shown_save_count ) {
							$asenha_stats['support_nudge_dismissed'] = false;
							update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );				
							$show_support_nudge = true;
						} else {
							$show_support_nudge = false;
						}
					} else {
						$show_support_nudge = false;
					}
				}

			}
			
			$first_save_date = ( isset( $asenha_stats['first_save_date'] ) ) ? $asenha_stats['first_save_date'] : '';
			$last_save_date = ( isset( $asenha_stats['last_save_date'] ) ) ? $asenha_stats['last_save_date'] : '';
			
			$asenha_stats_localized = array(
				'firstSaveDate' 		=> $first_save_date,
				'lastSaveDate' 			=> $last_save_date,
				'saveCount' 			=> $save_count,
				'isYearEndPromoPeriod'	=> $is_yearend_promo_period,
				'hideUpgradeNudge'		=> $hide_upgrade_nudge,
				'hidePromoNudge'		=> $hide_promo_nudge,
				'showSupportNudge'		=> $show_support_nudge,
			);

		}

	} else {
		
		if ( ! empty( $asenha_stats ) ) {
			$hide_promo_nudge = ( isset( $asenha_stats['promo_nudge_dismissed'] ) ) ? $asenha_stats['promo_nudge_dismissed'] : false;
		}
		
		$asenha_stats_localized = array(
			'isYearEndPromoPeriod'	=> $is_yearend_promo_period,
			'hideUpgradeNudge'		=> true,
			'hidePromoNudge'		=> $hide_promo_nudge,
			'showSupportNudge'		=> false,
		);
		
	}

	wp_localize_script(
		'asenha-admin-page', 
		'asenhaStats',
		$asenha_stats_localized
	);
}

/**
 * Enqueue block editor scripts and styles.
 *
 * Loaded via the `enqueue_block_editor_assets` hook so assets are scoped
 * strictly to block-editor post-edit screens (post.php / post-new.php).
 *
 * @since 7.11.0
 */
function asenha_block_editor_scripts() {

	$current_screen = get_current_screen();

	// Only load on post edit / new post block editor screens.
	if (
		! ( $current_screen instanceof \WP_Screen )
		|| 'post' !== $current_screen->base
		|| ! method_exists( $current_screen, 'is_block_editor' )
		|| ! $current_screen->is_block_editor()
	) {
		return;
	}

	wp_enqueue_style( 'asenha-wp-block-editor', ASENHA_URL . 'assets/css/wp-block-editor.css', array(), ASENHA_VERSION );

}

/**
 * Inline CSS for Admin Menu Organizer in all wp-admin pages. Previously loaded externally as part of wp-admin.css file
 * 
 * @since 7.6.11
 */
function asenha_admin_menu_organizer_css() {
	?>
	<style type="text/css">
	/* Admin Interface >> Admin Menu Organizer */
	#adminmenuwrap {
		height: auto !important;
	}

	.toplevel_page_wpide #adminmenuwrap {
		height: calc(100vh - var(--wpide-admin-bar-height)) !important;
	} /* Fix for when in WPIDE plugin's menu / admin page */

	/* Hide "Show Less" toggle by default to avoid initial flash before JS runs. */
	#toplevel_page_asenha_hide_hidden_menu {
		display: none;
	}

	.current.menu-top.hidden,
	.wp-has-current-submenu.hidden {
		display: list-item;
	}

	#adminmenu a.menu-top.hidden,
	ul#adminmenu a.wp-has-current-submenu.hidden {
		display: block;
	}

	/*! <fs_premium_only> */
	.always-hidden {
		display: none !important;
	}

	#adminmenu .wp-submenu a.hidden {
		display: none;
	}
	/*! </fs_premium_only> */
	</style>
	<?php
}

/**
 * Dequeue scripts and styles that prevents ASE settings page from working properly. Usually from plugins and themes.
 * 
 * @since 6.3.3
 */
function asenha_dequeue_scritps() {
	if ( is_asenha() ) {
		// Voxel theme — backend.css overrides ASE .form-table module title styling
		wp_dequeue_style( 'vx:backend.css' );

		// https://wordpress.org/plugins/user-activity-log/
		wp_dequeue_script( 'chats-js' );
		wp_dequeue_script( 'custom_wp_admin_js' );
		
		// https://wordpress.org/plugins/print-invoices-packing-slip-labels-for-woocommerce/
		wp_dequeue_script( 'print-invoices-packing-slip-labels-for-woocommerce' );
		wp_dequeue_script( 'print-invoices-packing-slip-labels-for-woocommerce-form-wizard' );
		
		// https://wordpress.org/plugins/wp-reading-progress/
		wp_dequeue_script( 'ruigehond006_admin_javascript' );
		
		// WordPress Mentions Légales plugin v1.2.3 by Jean-Baptiste Aramendy - http://jba-development.fr/
		wp_dequeue_script( 'jquery-ui' );
		wp_dequeue_script( 'wordpress-mentions-legales' );	

		// https://wordpress.org/plugins/us-weather-widget-willyweather/
		wp_dequeue_script( 'self' );
		
		// iThemes Security Pro / Solid Security Pro
		wp_dequeue_script( 'itsec-core-admin-notices' );
		
		// WPML
		wp_dequeue_script( 'wpml-ate-jobs-sync-ui' );
		wp_dequeue_script( 'wpml-purify' );
		wp_dequeue_script( 'sitepress-scripts' );
		wp_dequeue_script( 'sitepress' );
		wp_dequeue_script( 'wpml-dismiss-notice' );
		wp_dequeue_script( 'wpml-tm-scripts' );
		wp_dequeue_script( 'otgs-installer-components-save-setting' );
		wp_dequeue_script( 'installer-dismiss-nag' );
		wp_dequeue_script( 'install-recommended_plugin' );
		wp_dequeue_script( 'icl-admin-notifier' );
		wp_dequeue_script( 'otgsPopoverTooltip' );
		
		// WPML String Translation
		wp_dequeue_script( 'wpml-theme-plugin-localization-scan' );

		// Asset Cleanup
		wp_dequeue_script( 'wpassetcleanup-script' );
	}
}

/**
 * Check whether a script or style handle belongs to Gravity Forms.
 *
 * @since 8.8.7
 *
 * @param string          $handle    Script or style handle.
 * @param WP_Scripts|WP_Styles $wp_assets WordPress scripts or styles registry.
 * @return bool
 */
function asenha_is_gravity_forms_asset_handle( $handle, $wp_assets ) {
	if ( 0 === strpos( $handle, 'gform_' ) ) {
		return true;
	}

	if ( isset( $wp_assets->registered[ $handle ] ) ) {
		$src = $wp_assets->registered[ $handle ]->src;
		if ( is_string( $src ) && false !== strpos( $src, 'gravityforms' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Check whether a script handle belongs to Glossary by Codeat admin.js.
 *
 * @since 8.8.8
 *
 * @param string     $handle     Script handle.
 * @param WP_Scripts $wp_scripts WordPress scripts registry.
 * @return bool
 */
function asenha_is_glossary_admin_asset_handle( $handle, $wp_scripts ) {
	if ( 'glossary-admin-script' === $handle ) {
		return true;
	}

	if ( isset( $wp_scripts->registered[ $handle ] ) ) {
		$src = $wp_scripts->registered[ $handle ]->src;
		if ( is_string( $src )
			&& false !== strpos( $src, 'glossary-by-codeat' )
			&& false !== strpos( $src, '/assets/js/admin.js' )
		) {
			return true;
		}
	}

	return false;
}

/**
 * Check whether a script handle belongs to WPvivid Quick Snapshot.
 *
 * WPvivid registers the handle as wpvivid_qucick_snapshot_ex_js (typo). Also
 * accept the corrected spelling and any handle whose src is the snapshot JS.
 *
 * @since 9.1.3
 *
 * @param string     $handle     Script handle.
 * @param WP_Scripts $wp_scripts WordPress scripts registry.
 * @return bool
 */
function asenha_is_wpvivid_quick_snapshot_asset_handle( $handle, $wp_scripts ) {
	if ( in_array( $handle, array( 'wpvivid_quick_snapshot_ex_js', 'wpvivid_qucick_snapshot_ex_js' ), true ) ) {
		return true;
	}

	if ( isset( $wp_scripts->registered[ $handle ] ) ) {
		$src = $wp_scripts->registered[ $handle ]->src;
		if ( is_string( $src ) && false !== strpos( $src, 'wpvivid-quick-snapshot.js' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Stop WPvivid from printing Quick Snapshot markup and inline dialog JS.
 *
 * The confirmation UI is output on admin_footer by WPvivid_Snapshot::quick_snapshot(),
 * not only by the enqueued script. Removing that callback prevents the leftover
 * HTML and the jQuery(...).dialog is not a function error on AMO.
 *
 * @since 9.1.3
 */
function asenha_unhook_wpvivid_quick_snapshot_footer() {
	global $wp_filter;

	if ( empty( $wp_filter['admin_footer'] ) || ! ( $wp_filter['admin_footer'] instanceof WP_Hook ) ) {
		return;
	}

	foreach ( $wp_filter['admin_footer']->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( empty( $callback['function'] ) || ! is_array( $callback['function'] ) ) {
				continue;
			}

			$object = $callback['function'][0];
			$method = isset( $callback['function'][1] ) ? $callback['function'][1] : '';

			if ( 'quick_snapshot' !== $method || ! is_object( $object ) ) {
				continue;
			}

			if ( 'WPvivid_Snapshot' === get_class( $object ) ) {
				remove_action( 'admin_footer', $callback['function'], $priority );
			}
		}
	}
}

/**
 * Dequeue conflicting scripts and styles on ASE custom admin interface pages.
 *
 * Prevents jQuery UI conflicts from Gravity Forms, and JS errors from plugins
 * that enqueue global admin scripts on Admin Menu Organizer and Admin Bar Custom Elements.
 * On Admin Menu Organizer, also unloads WPvivid Quick Snapshot (script + footer markup).
 *
 * @since 8.8.7
 */
function asenha_dequeue_conflicting_assets_on_custom_admin_pages() {
	if ( ! is_asenha_custom_admin_interface_page() ) {
		return;
	}

	global $wp_scripts, $wp_styles;

	foreach ( array( $wp_scripts, $wp_styles ) as $wp_assets ) {
		if ( ! is_object( $wp_assets ) || ! isset( $wp_assets->queue ) ) {
			continue;
		}

		foreach ( (array) $wp_assets->queue as $handle ) {
			if ( asenha_is_gravity_forms_asset_handle( $handle, $wp_assets ) ) {
				$wp_assets->dequeue( $handle );
			}
		}
	}

	// Voxeler Messages — admin script expects DOM nodes absent on AMO/ABCE
	wp_dequeue_script( 'voxeler-messages-admin-scripts' );

	$screen = get_current_screen();
	if ( $screen && 'settings_page_admin-menu-organizer' === $screen->base ) {
		$had_wpvivid_quick_snapshot = false;

		foreach ( (array) $wp_scripts->queue as $handle ) {
			if ( asenha_is_glossary_admin_asset_handle( $handle, $wp_scripts ) ) {
				$wp_scripts->dequeue( $handle );
			}
			if ( asenha_is_wpvivid_quick_snapshot_asset_handle( $handle, $wp_scripts ) ) {
				$wp_scripts->dequeue( $handle );
				$had_wpvivid_quick_snapshot = true;
			}
		}
		wp_deregister_script( 'glossary-admin-script' );
		wp_deregister_script( 'wpvivid_quick_snapshot_ex_js' );
		wp_deregister_script( 'wpvivid_qucick_snapshot_ex_js' );
		wp_dequeue_style( 'wpvivid_quick_snapshot_ex' );

		if ( $had_wpvivid_quick_snapshot ) {
			wp_dequeue_script( 'jquery-ui-dialog' );
		}

		asenha_unhook_wpvivid_quick_snapshot_footer();
	}
}

/**
 * Block Glossary admin.js script tag output on Admin Menu Organizer.
 *
 * Last-resort gate when dequeue hooks run before a late plugin re-enqueue.
 *
 * @since 8.8.8
 *
 * @param string $tag    Script tag HTML.
 * @param string $handle Script handle.
 * @param string $src    Script source URL.
 * @return string
 */
function asenha_block_glossary_admin_script_on_amo( $tag, $handle, $src ) {
	if ( ! is_asenha_custom_admin_interface_page() ) {
		return $tag;
	}

	$screen = get_current_screen();
	if ( ! $screen || 'settings_page_admin-menu-organizer' !== $screen->base ) {
		return $tag;
	}

	global $wp_scripts;
	if ( asenha_is_glossary_admin_asset_handle( $handle, $wp_scripts ) ) {
		return '';
	}

	if ( is_string( $src )
		&& false !== strpos( $src, 'glossary-by-codeat' )
		&& false !== strpos( $src, '/assets/js/admin.js' )
	) {
		return '';
	}

	return $tag;
}

/**
 * Enqueue public scripts
 *
 * @since 3.9.0
 */
function asenha_public_scripts( $hook_suffix ) {

	// Get all WP Enhancements options, default to empty array in case it's not been created yet
	$options = get_option( 'admin_site_enhancements', array() );

	// External Permalinks
	$enable_external_permalinks = ( array_key_exists( 'enable_external_permalinks', $options ) ) ? $options['enable_external_permalinks'] : false;
	
	if ( $enable_external_permalinks ) {
		$external_permalinks = new ASENHA\Classes\External_Permalinks;

		wp_register_script( 'asenha-external-permalinks', false, array(), ASENHA_VERSION, false );
		wp_enqueue_script( 'asenha-external-permalinks' );
		wp_add_inline_script(
			'asenha-external-permalinks',
			$external_permalinks->get_frontend_inline_script_for_options( $options )
		);
	}

	// Media Categories
	$enable_media_categories = ( array_key_exists( 'enable_media_categories', $options ) ) ? $options['enable_media_categories'] : false;

	if ( $enable_media_categories && ! is_admin() && is_user_logged_in() ) {
		wp_enqueue_style( 'asenha-media-categories-frontend', ASENHA_URL . 'assets/css/media-categories-frontend.css', array(), ASENHA_VERSION );	
	}

}


/**
 * Add admin bar styles for wp-admin and frontend
 * 
 * @since 6.2.1
 */
function asenha_admin_bar_item_js_css() {
	if ( is_user_logged_in() ) {
		?>
		<!--<script></script>-->
		<style>
		#wp-admin-bar-user-info .avatar {
		    object-fit: cover;    
		}
		</style>
		<?php
	}
}

/**
 * Add 'Access now' plugin action link.
 *
 * @since    1.0.0
 */

function asenha_plugin_action_links( $links ) {

	$settings_link = '<a href="tools.php?page=' . ASENHA_SLUG . '">' . __( 'Configure', 'admin-site-enhancements' ) . '</a>';

	array_unshift( $links, $settings_link ); 

	return $links; 

}

/**
 * Modify footer text
 *
 * @since 1.0.0
 */
function asenha_footer_text() {
	// Show nothing
	?>
	<?php
}

/**
 * Change WP version number text in footer
 * 
 * @since 4.8.3
 */
function asenha_footer_version_text()
{
	if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
	?>
		ASE Pro <a href="https://www.wpase.com/documentation/changelog/" target="_blank">v<?php echo esc_html( ASENHA_VERSION ); ?></a>
	<?php
	} else {
	?>
		ASE <a href="https://www.wpase.com/documentation/changelog/" target="_blank">v<?php echo esc_html( ASENHA_VERSION ); ?></a>
	<?php		
	}
}

/**
 * Check if current screen is this plugin's main page
 *
 * @since 1.0.0
 */
function is_asenha() {

	$request_uri = sanitize_text_field( $_SERVER['REQUEST_URI'] ); // e.g. /wp-admin/index.php?page=page-slug

	if ( strpos( $request_uri, 'page=' . ASENHA_SLUG ) !== false ) {
		return true; // Yes, this is the plugin's main page
	} else {
		return false; // Nope, this is NOT the plugin's page
	}

}

/**
 * Check if current screen is an ASE custom admin interface page.
 *
 * @since 8.8.7
 *
 * @return bool
 */
function is_asenha_custom_admin_interface_page() {
	if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
		return false;
	}

	$screen = get_current_screen();
	if ( ! $screen ) {
		return false;
	}

	return in_array(
		$screen->base,
		array(
			'settings_page_admin-menu-organizer',
			'settings_page_asenha-admin-bar',
		),
		true
	);
}

/**
 * Mark that user have supported ASE
 * 
 * @since 5.2.7
 */
function asenha_have_supported() {
    if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {
		if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'asenha-' . get_current_user_id() ) ) {
			$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
			$asenha_stats['have_supported'] = true;
			$asenha_stats['support_nudge_dismissed'] = true;
			$success = update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );

			if ( $success ) {
	            echo json_encode( array( 
	                'success' => true 
	            ) );
			} else {
	            echo json_encode( array( 
	                'success' => false 
	            ) );				
			}		
		}
    }
}

/**
 * Dismiss support nudge
 * 
 * @since 5.8.2
 */
function asenha_dismiss_upgrade_nudge() {
    if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {
		if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'asenha-' . get_current_user_id() ) ) {
			$current_date = date( 'Y-m-d', time() );

			$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
			$asenha_stats['upgrade_nudge_dismissed'] = true;
			$asenha_stats['upgrade_nudge_dismissed_date'] = $current_date;
			$success = update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );

			if ( $success ) {
	            echo json_encode( array( 
	                'success' => true 
	            ) );
			} else {
	            echo json_encode( array( 
	                'success' => false 
	            ) );				
			}			
		}
    }
}

/**
 * Dismiss promo nudge
 * 
 * @since 7.5.1
 */
function asenha_dismiss_promo_nudge() {
    if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {
		if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'asenha-' . get_current_user_id() ) ) {
			$current_date = date( 'Y-m-d', time() );

			$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
			$asenha_stats['promo_nudge_dismissed'] = true;
			$asenha_stats['promo_nudge_dismissed_date'] = $current_date;
			$success = update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );

			if ( $success ) {
	            echo json_encode( array( 
	                'success' => true 
	            ) );
			} else {
	            echo json_encode( array( 
	                'success' => false 
	            ) );				
			}				
		}
    }
}

/**
 * Dismiss support nudge
 * 
 * @since 5.2.7
 */
function asenha_dismiss_support_nudge() {
    if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {
		if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'asenha-' . get_current_user_id() ) ) {
			$asenha_stats = asenha_get_option_array( ASENHA_SLUG_U . '_stats', false );
			$asenha_stats['support_nudge_dismissed'] = true;
			$success = update_option( ASENHA_SLUG_U . '_stats', $asenha_stats, false );

			if ( $success ) {
	            echo json_encode( array( 
	                'success' => true 
	            ) );
			} else {
	            echo json_encode( array( 
	                'success' => false 
	            ) );				
			}				
		}
    }
}

/**
 * Release lock for an IP address in Limit Login Attempts.
 *
 * Deletes the IP entry from the failed login attempts table, which immediately
 * releases the lockout for that IP address.
 *
 * @since 8.3.1
 */
function asenha_release_login_lock() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'Insufficient permissions.', 'admin-site-enhancements' ),
			)
		);
	}

	if ( ! isset( $_REQUEST['nonce'] ) || ! isset( $_REQUEST['ip_address'] ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'Missing required data.', 'admin-site-enhancements' ),
			)
		);
	}

	$nonce = sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) );
	if ( ! wp_verify_nonce( $nonce, 'asenha-' . get_current_user_id() ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'Invalid security token.', 'admin-site-enhancements' ),
			)
		);
	}

	$ip_address = sanitize_text_field( wp_unslash( $_REQUEST['ip_address'] ) );
	$common_methods = new \ASENHA\Classes\Common_Methods();

	if ( ! $common_methods->is_ip_valid( $ip_address ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'Invalid IP address.', 'admin-site-enhancements' ),
			)
		);
	}

	global $wpdb;
	$table_name = $wpdb->prefix . 'asenha_failed_logins';

	$deleted = $wpdb->delete(
		$table_name,
		array(
			'ip_address' => $ip_address,
		),
		array(
			'%s',
		)
	);

	if ( false === $deleted ) {
		wp_send_json_error(
			array(
				'message' => __( 'Could not release lock.', 'admin-site-enhancements' ),
			)
		);
	}

	wp_send_json_success(
		array(
			'deleted' => (int) $deleted,
		)
	);
}

/**
 * Custom ASE icon for freemius optin screen
 * 
 * @since 5.7.1
 */
function fs_custom_optin_icon__premium_only() {
	return dirname( __FILE__ ) . '/assets/img/ase_icon.png';
}