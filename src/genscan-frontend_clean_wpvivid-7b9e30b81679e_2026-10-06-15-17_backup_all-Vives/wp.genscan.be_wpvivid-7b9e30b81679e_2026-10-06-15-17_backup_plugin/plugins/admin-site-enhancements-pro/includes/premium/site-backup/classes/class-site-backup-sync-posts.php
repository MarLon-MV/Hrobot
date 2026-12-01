<?php
/**
 * Site Backup Guided Posts Sync Coordinator.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Coordinates provider-specific guided Posts sync scopes.
 */
class ASENHA_Site_Backup_Sync_Posts {

	/**
	 * Registered providers.
	 *
	 * @var array<string,ASENHA_Site_Backup_Sync_Posts_Provider_Interface>
	 */
	private $providers = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts_Provider_ASE_CCT' ) ) {
			$this->providers['ase_cct'] = new ASENHA_Site_Backup_Sync_Posts_Provider_ASE_CCT();
		}
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts_Provider_ACF' ) ) {
			$this->providers['acf'] = new ASENHA_Site_Backup_Sync_Posts_Provider_ACF();
		}
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts_Provider_Meta_Box' ) ) {
			$this->providers['meta_box'] = new ASENHA_Site_Backup_Sync_Posts_Provider_Meta_Box();
		}
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Posts_Provider_WordPress_Core' ) ) {
			$this->providers['wordpress_core'] = new ASENHA_Site_Backup_Sync_Posts_Provider_WordPress_Core();
		}

		/**
		 * Filter guided Posts sync providers.
		 *
		 * Future providers can return an object implementing
		 * ASENHA_Site_Backup_Sync_Posts_Provider_Interface.
		 *
		 * @param array $providers Registered provider instances keyed by ID.
		 */
		$providers = apply_filters( 'asenha_site_backup_sync_posts_providers', $this->providers );
		foreach ( (array) $providers as $provider_id => $provider ) {
			if ( ! $provider instanceof ASENHA_Site_Backup_Sync_Posts_Provider_Interface ) {
				continue;
			}

			$id = sanitize_key( (string) $provider->get_id() );
			if ( '' !== $id ) {
				$this->providers[ $id ] = $provider;
			}
		}
	}

	/**
	 * Get the default provider ID.
	 *
	 * @return string
	 */
	public function get_default_provider_id() {
		if ( isset( $this->providers['wordpress_core'] ) ) {
			return 'wordpress_core';
		}
		if ( isset( $this->providers['ase_cct'] ) ) {
			return 'ase_cct';
		}
		if ( ! empty( $this->providers ) ) {
			return (string) array_key_first( $this->providers );
		}
		return 'ase_cct';
	}

	/**
	 * Return inventory from a provider.
	 *
	 * @param string $provider_id Provider ID.
	 * @return array|WP_Error
	 */
	public function get_inventory( $provider_id = '' ) {
		if ( '' === (string) $provider_id ) {
			$items     = array();
			$providers = array();
			foreach ( $this->providers as $id => $provider ) {
				$provider_items = $provider->get_inventory();
				$items           = array_merge( $items, (array) $provider_items );
				$providers[ $id ] = array(
					'id'           => $id,
					'capabilities' => $this->get_provider_capabilities( $id ),
					'count'        => count( (array) $provider_items ),
				);
			}

			return array(
				'provider'  => $this->get_default_provider_id(),
				'items'     => $items,
				'providers' => $providers,
			);
		}

		$provider = $this->get_provider( $provider_id );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		return array(
			'provider'      => $provider->get_id(),
			'items'         => $provider->get_inventory(),
			'capabilities'  => $this->get_provider_capabilities( $provider->get_id() ),
		);
	}

	/**
	 * Resolve a provider selection.
	 *
	 * @param array  $selected_post_types Selected post-type slugs.
	 * @param string $sync_id              Optional sync ID.
	 * @param string $provider_id          Provider ID.
	 * @param bool   $include_details      Whether to resolve IDs and paths.
	 * @return array|WP_Error
	 */
	public function resolve_scope( $selected_post_types, $sync_id = '', $provider_id = '', $include_details = true ) {
		$provider = $this->get_provider( $provider_id );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		return $provider->resolve_scope( $selected_post_types, $sync_id, $include_details );
	}

	/**
	 * Remove large internal ID/path sets before returning a browser preview.
	 *
	 * @param array $scope Resolved scope.
	 * @return array
	 */
	public function get_transport_summary( $scope ) {
		$summary = is_array( $scope ) ? $scope : array();

		if ( isset( $summary['term_scope'] ) && is_array( $summary['term_scope'] ) ) {
			$summary['term_scope'] = array(
				'term_taxonomy_count' => isset( $summary['term_scope']['term_taxonomy_ids'] )
					? count( (array) $summary['term_scope']['term_taxonomy_ids'] )
					: absint( isset( $summary['term_scope']['term_taxonomy_count'] ) ? $summary['term_scope']['term_taxonomy_count'] : 0 ),
				'term_count'          => isset( $summary['term_scope']['term_ids'] )
					? count( (array) $summary['term_scope']['term_ids'] )
					: absint( isset( $summary['term_scope']['term_count'] ) ? $summary['term_scope']['term_count'] : 0 ),
			);
		}

		if ( isset( $summary['media_scope'] ) && is_array( $summary['media_scope'] ) ) {
			$summary['media_scope'] = array(
				'attachment_count' => isset( $summary['media_scope']['attachment_ids'] )
					? count( (array) $summary['media_scope']['attachment_ids'] )
					: absint( isset( $summary['media_scope']['attachment_count'] ) ? $summary['media_scope']['attachment_count'] : 0 ),
				'file_count'       => isset( $summary['media_scope']['relative_paths'] )
					? count( (array) $summary['media_scope']['relative_paths'] )
					: absint( isset( $summary['media_scope']['file_count'] ) ? $summary['media_scope']['file_count'] : 0 ),
			);
		}

		// Provider scopes can contain stable definition keys, field names,
		// attachment IDs, and uploads-relative paths required by the signed
		// server-side worker. Never expose those values in browser previews.
		if ( isset( $summary['provider_scope'] ) && is_array( $summary['provider_scope'] ) ) {
			$provider_scope = $summary['provider_scope'];
			$provider_id = isset( $provider_scope['provider'] ) ? sanitize_key( $provider_scope['provider'] ) : '';
			if ( 'wordpress_core' === $provider_id ) {
				$contributors = array();
				foreach ( isset( $provider_scope['contributors'] ) && is_array( $provider_scope['contributors'] ) ? $provider_scope['contributors'] : array() as $contributor_id => $contributor_scope ) {
					$contributor_id = sanitize_key( $contributor_id );
					if ( '' === $contributor_id || ! is_array( $contributor_scope ) ) {
						continue;
					}
					$contributors[ $contributor_id ] = array(
						'provider'                 => $contributor_id,
						'content_post_types'       => isset( $contributor_scope['content_post_types'] ) ? array_values( array_map( 'sanitize_key', (array) $contributor_scope['content_post_types'] ) ) : array(),
						'requires_pro'             => ! empty( $contributor_scope['requires_pro'] ),
						'required_pro_field_types' => isset( $contributor_scope['required_pro_field_types'] ) ? array_values( array_map( 'sanitize_key', (array) $contributor_scope['required_pro_field_types'] ) ) : array(),
						'requires_aio'             => ! empty( $contributor_scope['requires_aio'] ),
						'required_extensions'      => isset( $contributor_scope['required_extensions'] ) ? array_values( array_map( 'sanitize_key', (array) $contributor_scope['required_extensions'] ) ) : array(),
						'required_field_types'     => isset( $contributor_scope['required_field_types'] ) ? array_values( array_map( 'sanitize_key', (array) $contributor_scope['required_field_types'] ) ) : array(),
						'definition_counts'        => isset( $contributor_scope['definition_counts'] ) && is_array( $contributor_scope['definition_counts'] ) ? array_map( 'absint', $contributor_scope['definition_counts'] ) : array(),
					);
				}
				$summary['provider_scope'] = array(
					'provider'         => $provider_id,
					'ase_cct_required'  => ! empty( $provider_scope['ase_cct_required'] ),
					'contributors'     => $contributors,
				);
			} else {
				$summary['provider_scope'] = array(
					'provider'                 => $provider_id,
					'requires_pro'             => ! empty( $provider_scope['requires_pro'] ),
					'required_pro_field_types' => isset( $provider_scope['required_pro_field_types'] ) ? array_values( array_map( 'sanitize_key', (array) $provider_scope['required_pro_field_types'] ) ) : array(),
					'requires_aio'             => ! empty( $provider_scope['requires_aio'] ),
					'required_extensions'      => isset( $provider_scope['required_extensions'] ) ? array_values( array_map( 'sanitize_key', (array) $provider_scope['required_extensions'] ) ) : array(),
					'required_field_types'     => isset( $provider_scope['required_field_types'] ) ? array_values( array_map( 'sanitize_key', (array) $provider_scope['required_field_types'] ) ) : array(),
					'definition_counts'        => isset( $provider_scope['definition_counts'] ) && is_array( $provider_scope['definition_counts'] ) ? array_map( 'absint', $provider_scope['definition_counts'] ) : array(),
				);
			}
		}

		return $summary;
	}

	/**
	 * Return provider capability metadata for transport and start checks.
	 *
	 * @param string $provider_id Provider ID.
	 * @return array
	 */
	public function get_provider_capabilities( $provider_id = '' ) {
		$provider = $this->get_provider( $provider_id );
		if ( is_wp_error( $provider ) || ! method_exists( $provider, 'get_capabilities' ) ) {
			return array();
		}

		$capabilities = $provider->get_capabilities();
		return is_array( $capabilities ) ? $capabilities : array();
	}

	/**
	 * Validate destination capabilities for a provider scope.
	 *
	 * @param string $provider_id Provider ID.
	 * @param array  $scope       Resolved scope.
	 * @param array  $destination Destination capability payload.
	 * @return true|WP_Error
	 */
	public function validate_destination_capabilities( $provider_id, $scope, $destination = array() ) {
		$provider = $this->get_provider( $provider_id );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		if ( ! method_exists( $provider, 'validate_destination_capabilities' ) ) {
			return true;
		}

		return $provider->validate_destination_capabilities( $scope, $destination );
	}

	/**
	 * Repair provider-owned media references after file registration.
	 *
	 * @param string $provider_id        Provider identifier.
	 * @param array  $scope              Resolved provider scope.
	 * @param array  $attachment_id_map  Source attachment ID to destination ID map.
	 * @return array|WP_Error
	 */
	public function repair_media_references( $provider_id, $scope, $attachment_id_map ) {
		$scope             = is_array( $scope ) ? $scope : array();
		$attachment_id_map = is_array( $attachment_id_map ) ? $attachment_id_map : array();
		$result            = array(
			'updated'      => 0,
			'rows_scanned' => 0,
			'unresolved'   => 0,
			'warnings'     => array(),
		);

		$provider = $this->get_provider( $provider_id );
		if ( $provider && is_object( $provider ) && method_exists( $provider, 'repair_media_references' ) ) {
			$provider_result = $provider->repair_media_references( $scope, $attachment_id_map );
			if ( is_wp_error( $provider_result ) ) {
				return $provider_result;
			}
			if ( is_array( $provider_result ) ) {
				$result['updated']      += isset( $provider_result['updated'] ) ? absint( $provider_result['updated'] ) : 0;
				$result['rows_scanned'] += isset( $provider_result['rows_scanned'] ) ? absint( $provider_result['rows_scanned'] ) : 0;
				$result['unresolved']   += isset( $provider_result['unresolved'] ) ? absint( $provider_result['unresolved'] ) : 0;
				$result['warnings']      = array_merge( $result['warnings'], isset( $provider_result['warnings'] ) ? (array) $provider_result['warnings'] : array() );
			}
		}

		$featured = $this->repair_featured_image_references( $scope, $attachment_id_map );
		$result['updated']      += isset( $featured['updated'] ) ? absint( $featured['updated'] ) : 0;
		$result['rows_scanned'] += isset( $featured['rows_scanned'] ) ? absint( $featured['rows_scanned'] ) : 0;
		$result['unresolved']   += isset( $featured['unresolved'] ) ? absint( $featured['unresolved'] ) : 0;
		$result['warnings']      = array_merge( $result['warnings'], isset( $featured['warnings'] ) ? (array) $featured['warnings'] : array() );
		$result['warnings']      = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $result['warnings'] ) ) ) );

		return $result;
	}

	/**
	 * Rewrite `_thumbnail_id` when the featured attachment was stored under a new ID.
	 *
	 * Provider repair updates custom-field media values. It does not update this
	 * core meta key, so a remapped attachment leaves the editor pointing at
	 * whatever post now occupies the old ID.
	 *
	 * @param array $scope             Resolved guided Posts scope.
	 * @param array $attachment_id_map Source attachment ID to destination ID.
	 * @return array{updated:int,rows_scanned:int,unresolved:int,warnings:array}
	 */
	private function repair_featured_image_references( $scope, $attachment_id_map ) {
		global $wpdb;

		$result = array(
			'updated'      => 0,
			'rows_scanned' => 0,
			'unresolved'   => 0,
			'warnings'     => array(),
		);

		$map = array();
		foreach ( (array) $attachment_id_map as $source_id => $destination_id ) {
			$source_id      = absint( $source_id );
			$destination_id = absint( $destination_id );
			if ( $source_id > 0 && $destination_id > 0 && $source_id !== $destination_id ) {
				$map[ $source_id ] = $destination_id;
			}
		}
		if ( empty( $map ) || empty( $wpdb->posts ) || empty( $wpdb->postmeta ) ) {
			return $result;
		}

		$valid_attachments = $this->filter_featured_image_destination_ids( array_values( $map ) );
		$applicable        = array();
		$invalid_sources   = array();
		foreach ( $map as $source_id => $destination_id ) {
			if ( isset( $valid_attachments[ $destination_id ] ) ) {
				$applicable[ $source_id ] = $destination_id;
			} else {
				$invalid_sources[ $source_id ] = $destination_id;
			}
		}
		if ( empty( $applicable ) && empty( $invalid_sources ) ) {
			return $result;
		}

		$post_types = $this->get_guided_posts_content_types_for_media_repair( $scope );
		$post_ids   = $this->get_featured_image_post_ids( $post_types );
		if ( empty( $post_ids ) ) {
			return $result;
		}

		$source_ids = array_values( array_unique( array_merge( array_keys( $applicable ), array_keys( $invalid_sources ) ) ) );
		foreach ( array_chunk( $post_ids, 500 ) as $post_id_chunk ) {
			foreach ( array_chunk( $source_ids, 500 ) as $source_id_chunk ) {
				$post_placeholders   = implode( ', ', array_fill( 0, count( $post_id_chunk ), '%d' ) );
				$source_placeholders = implode( ', ', array_fill( 0, count( $source_id_chunk ), '%d' ) );
				$sql                 = "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$post_placeholders}) AND meta_value IN ({$source_placeholders})";
				$args                = array_merge( array( '_thumbnail_id' ), $post_id_chunk, $source_id_chunk );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
				if ( ! is_array( $rows ) ) {
					continue;
				}

				foreach ( $rows as $row ) {
					$result['rows_scanned']++;
					$source_id = isset( $row['meta_value'] ) ? absint( $row['meta_value'] ) : 0;
					if ( isset( $invalid_sources[ $source_id ] ) && ! isset( $applicable[ $source_id ] ) ) {
						$result['unresolved']++;
						continue;
					}
					if ( ! isset( $applicable[ $source_id ] ) ) {
						continue;
					}

					$destination_id = absint( $applicable[ $source_id ] );
					if ( $destination_id === $source_id ) {
						continue;
					}

					$updated = $wpdb->update(
						$wpdb->postmeta,
						array( 'meta_value' => (string) $destination_id ),
						array( 'meta_id' => absint( $row['meta_id'] ) ),
						array( '%s' ),
						array( '%d' )
					);
					if ( false !== $updated ) {
						$result['updated']++;
					}
				}
			}
		}

		if ( $result['unresolved'] > 0 ) {
			$result['warnings'][] = sprintf(
				/* translators: %d: featured image references that did not point at an attachment. */
				__( '%d featured image references could not be remapped because their destination is not an attachment.', 'admin-site-enhancements' ),
				$result['unresolved']
			);
		}

		return $result;
	}

	/**
	 * Keep destination IDs that are attachment posts.
	 *
	 * A numeric post ID is not enough. The old featured-image ID may now
	 * belong to a field group or another non-media post.
	 *
	 * @param int[] $destination_ids Candidate destination attachment IDs.
	 * @return array<int,bool> Attachment IDs as keys.
	 */
	private function filter_featured_image_destination_ids( array $destination_ids ) {
		global $wpdb;

		$destination_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $destination_ids )
				)
			)
		);
		$valid = array();
		if ( empty( $destination_ids ) || empty( $wpdb->posts ) ) {
			return $valid;
		}

		foreach ( array_chunk( $destination_ids, 500 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID IN ({$placeholders})";
			$args         = array_merge( array( 'attachment' ), $chunk );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
			foreach ( (array) $ids as $id ) {
				$id = absint( $id );
				if ( $id > 0 ) {
					$valid[ $id ] = true;
				}
			}
		}

		return $valid;
	}

	/**
	 * Content post types whose featured images should follow remapped attachments.
	 *
	 * @param array $scope Resolved guided Posts scope.
	 * @return string[]
	 */
	private function get_guided_posts_content_types_for_media_repair( $scope ) {
		$scope = is_array( $scope ) ? $scope : array();
		$types = array();
		if ( isset( $scope['content_post_types'] ) && is_array( $scope['content_post_types'] ) ) {
			$types = $scope['content_post_types'];
		} elseif ( isset( $scope['selected_post_types'] ) && is_array( $scope['selected_post_types'] ) ) {
			$types = $scope['selected_post_types'];
		}

		$skip = array( 'attachment', 'revision' );
		$out  = array();
		foreach ( $types as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' === $type || in_array( $type, $skip, true ) ) {
				continue;
			}
			$out[] = $type;
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * IDs of posts whose featured image may need rewriting.
	 *
	 * @param string[] $post_types Content post types.
	 * @return int[]
	 */
	private function get_featured_image_post_ids( array $post_types ) {
		global $wpdb;

		$post_types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $post_types ) ) ) );
		if ( empty( $post_types ) || empty( $wpdb->posts ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$sql          = "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) ORDER BY ID ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $post_types ) );
		$out = array();
		foreach ( (array) $ids as $id ) {
			$id = absint( $id );
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}

		return $out;
	}

	/**
	 * Return IDs of registered providers.
	 *
	 * @return string[]
	 */
	public function get_provider_ids() {
		return array_values( array_map( 'sanitize_key', array_keys( $this->providers ) ) );
	}

	/**
	 * Get one provider.
	 *
	 * @param string $provider_id Provider ID.
	 * @return ASENHA_Site_Backup_Sync_Posts_Provider_Interface|WP_Error
	 */
	private function get_provider( $provider_id ) {
		$provider_id = sanitize_key( (string) $provider_id );
		if ( '' === $provider_id ) {
			$provider_id = $this->get_default_provider_id();
		}

		if ( ! isset( $this->providers[ $provider_id ] ) ) {
			return new WP_Error(
				'posts_provider_unavailable',
				__( 'The selected Posts sync provider is not available on the source site.', 'admin-site-enhancements' )
			);
		}

		return $this->providers[ $provider_id ];
	}
}
