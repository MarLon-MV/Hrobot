<?php
/**
 * Site Backup Posts Sync Provider Interface.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Contract for provider-specific guided Posts sync scopes.
 *
 * Providers convert their storage model into the normalized dependency graph
 * consumed by the generic Site Sync UI and worker. This keeps future providers
 * such as ACF, Meta Box, and e-commerce plugins out of the generic pipeline.
 */
interface ASENHA_Site_Backup_Sync_Posts_Provider_Interface {

	/**
	 * Get the provider identifier.
	 *
	 * @return string
	 */
	public function get_id();

	/**
	 * Return selectable post types exposed by the provider.
	 *
	 * @return array
	 */
	public function get_inventory();

	/**
	 * Validate and resolve a provider selection.
	 *
	 * @param array  $selected_post_types Selected provider post-type slugs.
	 * @param string $sync_id              Optional sync ID for resolver caches.
	 * @param bool   $include_details      Whether to resolve IDs and file paths.
	 * @return array|WP_Error
	 */
	public function resolve_scope( $selected_post_types, $sync_id = '', $include_details = true );
}
