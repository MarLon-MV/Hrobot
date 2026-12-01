<?php
/**
 * Site Backup Attached Posts Provider Interface.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Contract for provider-specific fields attached to native post types.
 *
 * The guided WordPress Core provider uses this adapter contract to compose
 * provider-owned definitions and dependency metadata into one native
 * post/page sync without changing the existing standalone provider contract.
 */
interface ASENHA_Site_Backup_Sync_Posts_Attached_Provider_Interface {

	/**
	 * Return selected native post types that have provider-owned fields.
	 *
	 * @param array $selected_post_types Candidate native post-type slugs.
	 * @return string[]
	 */
	public function get_attached_post_types( $selected_post_types );

	/**
	 * Resolve provider-owned data for selected native post types.
	 *
	 * @param array  $selected_post_types Selected native post-type slugs.
	 * @param string $sync_id              Optional sync ID for resolver caches.
	 * @param bool   $include_details      Whether to include IDs and paths.
	 * @return array|WP_Error
	 */
	public function resolve_attached_scope( $selected_post_types, $sync_id = '', $include_details = true );
}
