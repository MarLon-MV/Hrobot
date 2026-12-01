<?php
/**
 * Site Backup ACF Posts Sync Provider.
 *
 * Converts database-backed ACF and ACF Pro definitions into the normalized
 * dependency graph consumed by the guided Posts sync flow.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * ACF provider for guided Posts sync.
 *
 * ACF stores post types, taxonomies, field groups, and fields as internal
 * WordPress posts. The provider intentionally reads those persisted posts
 * rather than trusting local PHP/JSON definitions, because only database
 * rows can be transferred by the database sync pipeline.
 */
class ASENHA_Site_Backup_Sync_Posts_Provider_ACF implements ASENHA_Site_Backup_Sync_Posts_Provider_Interface, ASENHA_Site_Backup_Sync_Posts_Attached_Provider_Interface {

	/**
	 * Maximum number of IDs in one prepared SQL expression.
	 *
	 * @var int
	 */
	const IDS_CHUNK = 500;

	/**
	 * ACF internal post types which may contain transferable definitions.
	 *
	 * @var string[]
	 */
	const INTERNAL_POST_TYPES = array(
		'acf-post-type',
		'acf-taxonomy',
		'acf-field-group',
		'acf-field',
	);

	/**
	 * ACF Pro field types.
	 *
	 * The stored type uses underscores in current ACF versions. Hyphenated
	 * aliases are accepted when normalizing a scope received over REST.
	 *
	 * @var string[]
	 */
	const PRO_FIELD_TYPES = array(
		'repeater',
		'flexible_content',
		'flexible-content',
		'gallery',
		'clone',
		'group',
	);

	/**
	 * Get the provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'acf';
	}

	/**
	 * Return native post types with persisted ACF field groups.
	 *
	 * @param array $selected_post_types Candidate post-type slugs.
	 * @return string[]
	 */
	public function get_attached_post_types( $selected_post_types ) {
		$selected_post_types = $this->normalize_slugs( $selected_post_types );
		$attached            = array();

		foreach ( $selected_post_types as $post_type ) {
			if ( ! in_array( $post_type, array( 'post', 'page' ), true ) || ! post_type_exists( $post_type ) ) {
				continue;
			}

			$taxonomies = $this->normalize_slugs( (array) get_object_taxonomies( $post_type, 'names' ) );
			$resolved   = $this->resolve_field_definitions( array( $post_type ), $taxonomies );
			if ( ! empty( $resolved['group_keys'] ) ) {
				$attached[] = $post_type;
			}
		}

		return array_values( array_unique( $attached ) );
	}

	/**
	 * Resolve ACF data attached to native post types.
	 *
	 * @param array  $selected_post_types Selected native post types.
	 * @param string $sync_id              Optional sync ID.
	 * @param bool   $include_details      Whether to include IDs and paths.
	 * @return array|WP_Error
	 */
	public function resolve_attached_scope( $selected_post_types, $sync_id = '', $include_details = true ) {
		$selected_post_types = $this->get_attached_post_types( $selected_post_types );
		if ( empty( $selected_post_types ) ) {
			return array();
		}

		return $this->resolve_scope( $selected_post_types, $sync_id, $include_details, true );
	}

	/**
	 * Get source ACF/ACF Pro capability information.
	 *
	 * @return array
	 */
	public function get_capabilities() {
		$version    = $this->get_acf_version();
		$is_acf     = $this->is_acf_available();
		$is_pro     = $this->is_acf_pro();
		$pro_types  = array();

		foreach ( self::PRO_FIELD_TYPES as $field_type ) {
			$field_type = $this->normalize_field_type( $field_type );
			if ( in_array( $field_type, $pro_types, true ) ) {
				continue;
			}

			if ( $this->is_field_type_available( $field_type ) ) {
				$pro_types[] = $field_type;
			}
		}

		return array(
			'installed'       => $is_acf,
			'version'         => $version,
			'pro'             => $is_pro,
			'pro_version'     => $is_pro ? $version : '',
			'pro_field_types' => $pro_types,
		);
	}

	/**
	 * Return ACF-defined post types available for guided sync.
	 *
	 * @return array
	 */
	public function get_inventory() {
		$definitions = $this->get_acf_post_type_definitions();
		$inventory   = array();
		$capabilities = $this->get_capabilities();

		foreach ( $definitions as $slug => $definition ) {
			if ( ! post_type_exists( $slug ) ) {
				continue;
			}

			$post_type_object = get_post_type_object( $slug );
			$name             = isset( $definition['name'] ) ? (string) $definition['name'] : $slug;
			if ( $post_type_object && isset( $post_type_object->labels->name ) && '' !== (string) $post_type_object->labels->name ) {
				$name = (string) $post_type_object->labels->name;
			}

			$inventory[] = array(
				'provider'       => $this->get_id(),
				'provider_label' => 'ACF',
				'slug'           => sanitize_key( $slug ),
				'name'           => sanitize_text_field( $name ),
				'post_count'     => $this->count_posts_by_type( $slug ),
				'taxonomies'     => isset( $definition['taxonomies'] ) ? array_values( (array) $definition['taxonomies'] ) : array(),
				'edition'        => ! empty( $capabilities['pro'] ) ? 'ACF Pro' : 'ACF',
				'version'        => isset( $capabilities['version'] ) ? (string) $capabilities['version'] : '',
			);
		}

		usort(
			$inventory,
			function( $a, $b ) {
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		return $inventory;
	}

	/**
	 * Resolve selected ACF post types into a complete dependency graph.
	 *
	 * @param array  $selected_post_types Selected ACF-defined post type slugs.
	 * @param string $sync_id              Optional sync ID.
	 * @param bool   $include_details      Whether to include IDs and paths.
	 * @param bool   $allow_attached_native Whether native post/page slugs may pass inventory checks.
	 * @return array|WP_Error
	 */
	public function resolve_scope( $selected_post_types, $sync_id = '', $include_details = true, $allow_attached_native = false ) {
		$selected_post_types = $this->normalize_slugs( $selected_post_types );
		if ( empty( $selected_post_types ) ) {
			return new WP_Error(
				'posts_scope_empty',
				__( 'Please select at least one ACF-defined post type.', 'admin-site-enhancements' )
			);
		}

		$inventory = $this->get_inventory();
		$known     = array();
		foreach ( $inventory as $item ) {
			if ( isset( $item['slug'] ) ) {
				$known[ sanitize_key( $item['slug'] ) ] = $item;
			}
		}

		$unknown = array_values( array_diff( $selected_post_types, array_keys( $known ) ) );
		if ( $allow_attached_native && ! empty( $unknown ) ) {
			$attached = $this->get_attached_post_types( $unknown );
			$unknown  = array_values( array_diff( $unknown, $attached ) );
		}
		if ( ! empty( $unknown ) ) {
			return new WP_Error(
				'posts_scope_invalid_type',
				sprintf(
					/* translators: %s: comma-separated post type slugs. */
					__( 'The selected ACF post type is no longer available: %s.', 'admin-site-enhancements' ),
					implode( ', ', array_map( 'sanitize_key', $unknown ) )
				),
				array( 'post_types' => $unknown )
			);
		}

		$post_type_definitions = $this->get_acf_post_type_definitions();
		$taxonomy_definitions  = $this->get_acf_taxonomy_definitions();
		$taxonomy_slugs        = array();
		$selected_post_type_keys = array();
		$selected_taxonomy_keys  = array();

		foreach ( $selected_post_types as $post_type ) {
			if ( isset( $post_type_definitions[ $post_type ]['key'] ) ) {
				$selected_post_type_keys[] = sanitize_key( $post_type_definitions[ $post_type ]['key'] );
			}
			if ( isset( $post_type_definitions[ $post_type ]['taxonomies'] ) ) {
				$taxonomy_slugs = array_merge( $taxonomy_slugs, (array) $post_type_definitions[ $post_type ]['taxonomies'] );
			}
			$taxonomy_slugs = array_merge( $taxonomy_slugs, (array) get_object_taxonomies( $post_type, 'names' ) );
		}

		$taxonomy_slugs = $this->normalize_slugs( $taxonomy_slugs );
		foreach ( $taxonomy_definitions as $taxonomy_slug => $definition ) {
			if ( in_array( $taxonomy_slug, $taxonomy_slugs, true ) && isset( $definition['key'] ) ) {
				$selected_taxonomy_keys[] = sanitize_key( $definition['key'] );
			}
		}

		$field_resolution = $this->resolve_field_definitions( $selected_post_types, $taxonomy_slugs );
		$selected_groups  = $field_resolution['group_keys'];
		$selected_fields  = $field_resolution['field_keys'];
		$field_items      = $field_resolution['field_items'];
		$warnings         = $field_resolution['warnings'];

		$content_post_ids = $this->get_post_ids_by_types( $selected_post_types );
		$acf_term_ids     = $this->collect_acf_term_ids( $content_post_ids, $field_items, 'postmeta' );
		$taxonomy_slugs   = array_values(
			array_unique(
				array_merge( $taxonomy_slugs, $field_resolution['taxonomy_slugs'] )
			)
		);

		$taxonomy_mode = empty( $taxonomy_slugs ) ? 'all' : 'selected';
		$term_resolver = null;
		$term_scope    = array(
			'term_taxonomy_ids'         => array(),
			'term_ids'                  => array(),
			'taxonomy_slugs'            => array(),
			'term_image_attachment_ids' => array(),
			'counts'                    => array(),
		);

		if ( class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Terms' ) ) {
			$term_resolver = new ASENHA_Site_Backup_Sync_Scoped_Terms();
			$term_scope    = $term_resolver->resolve_for_scope(
				'selected',
				$selected_post_types,
				array(),
				array(),
				$taxonomy_mode,
				$taxonomy_slugs,
				'',
				$acf_term_ids
			);
			if ( is_wp_error( $term_scope ) ) {
				return $term_scope;
			}

			// ACF taxonomy fields can store term IDs without creating a native
			// term_relationships row. Inspect field values on the already
			// discovered terms and run the resolver once more for those IDs.
			$term_field_ids = $this->collect_acf_term_ids(
				isset( $term_scope['term_ids'] ) ? (array) $term_scope['term_ids'] : array(),
				$field_items,
				'termmeta'
			);
			$all_acf_term_ids = array_values( array_unique( array_merge( $acf_term_ids, $term_field_ids ) ) );
			if ( count( $all_acf_term_ids ) > count( $acf_term_ids ) ) {
				$term_scope = $term_resolver->resolve_for_scope(
					'selected',
					$selected_post_types,
					array(),
					array(),
					$taxonomy_mode,
					$taxonomy_slugs,
					'',
					$all_acf_term_ids
				);
				if ( is_wp_error( $term_scope ) ) {
					return $term_scope;
				}
			}
		} else {
			return new WP_Error(
				'posts_terms_resolver_missing',
				__( 'The guided Posts taxonomy resolver is not available.', 'admin-site-enhancements' )
			);
		}

		$provider_scope = $this->build_provider_scope(
			$selected_post_type_keys,
			$selected_taxonomy_keys,
			$selected_groups,
			$selected_fields,
			$field_items,
			$field_resolution,
			$taxonomy_slugs
		);

		$media_scope = array(
			'attachment_ids'   => array(),
			'relative_paths'   => array(),
			'attachment_count' => 0,
		);
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Media' ) ) {
			$media_resolver = new ASENHA_Site_Backup_Sync_Scoped_Media();
			$media_scope    = $media_resolver->resolve_for_post_types(
				'selected',
				$selected_post_types,
				$sync_id,
				array(
					'provider' => $this->get_id(),
					'field_names' => isset( $provider_scope['field_names'] ) ? $provider_scope['field_names'] : array(),
					'term_ids' => isset( $term_scope['term_ids'] ) ? (array) $term_scope['term_ids'] : array(),
				)
			);
			if ( is_wp_error( $media_scope ) ) {
				return $media_scope;
			}
		} else {
			return new WP_Error(
				'posts_media_resolver_missing',
				__( 'The guided Posts media resolver is not available.', 'admin-site-enhancements' )
			);
		}

		$term_ids          = $this->normalize_ids( isset( $term_scope['term_ids'] ) ? $term_scope['term_ids'] : array() );
		$term_taxonomy_ids = $this->normalize_ids( isset( $term_scope['term_taxonomy_ids'] ) ? $term_scope['term_taxonomy_ids'] : array() );
		$attachment_ids    = $this->normalize_ids( isset( $media_scope['attachment_ids'] ) ? $media_scope['attachment_ids'] : array() );
		$relative_paths    = $this->normalize_paths( isset( $media_scope['relative_paths'] ) ? $media_scope['relative_paths'] : array() );

		$relationship_data = $this->collect_relationship_warnings(
			$content_post_ids,
			$field_items,
			$selected_post_types
		);
		$warnings = array_merge( $warnings, $relationship_data['warnings'] );

		$required_tables = array( 'posts', 'postmeta' );
		if ( ! empty( $taxonomy_slugs ) || ! empty( $term_ids ) ) {
			$required_tables = array_merge(
				$required_tables,
				array( 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' )
			);
		}

		$database_post_types = array_merge( $selected_post_types, array( 'revision', 'attachment' ) );
		if ( ! empty( $selected_post_type_keys ) ) {
			$database_post_types[] = 'acf-post-type';
		}
		if ( ! empty( $selected_taxonomy_keys ) ) {
			$database_post_types[] = 'acf-taxonomy';
		}
		if ( ! empty( $selected_groups ) ) {
			$database_post_types[] = 'acf-field-group';
		}
		if ( ! empty( $selected_fields ) ) {
			$database_post_types[] = 'acf-field';
		}
		$database_post_types = $this->normalize_slugs( $database_post_types );
		$all_field_names     = $this->get_all_field_names_for_value_count( $provider_scope );

		$counts = array(
			'posts'                    => count( $content_post_ids ),
			'revisions'                => $this->count_revisions_for_posts( $content_post_ids ),
			'postmeta'                 => $this->count_rows_for_ids( $this->get_wp_table( 'postmeta' ), 'post_id', $content_post_ids ),
			'taxonomies'               => count( $taxonomy_slugs ),
			'terms'                    => count( $term_ids ),
			'term_taxonomy'            => count( $term_taxonomy_ids ),
			'termmeta'                 => $this->count_rows_for_ids( $this->get_wp_table( 'termmeta' ), 'term_id', $term_ids ),
			'acf_post_type_definitions' => count( $selected_post_type_keys ),
			'acf_taxonomy_definitions'  => count( $selected_taxonomy_keys ),
			'acf_field_groups'          => count( $selected_groups ),
			'acf_fields'                => count( $selected_fields ),
			'acf_field_values'          => $this->count_acf_value_rows( $this->get_wp_table( 'postmeta' ), 'post_id', $content_post_ids, $all_field_names ),
			'acf_term_field_values'     => $this->count_acf_value_rows( $this->get_wp_table( 'termmeta' ), 'term_id', $term_ids, $all_field_names ),
			'acf_relationship_references' => $relationship_data['count'],
			'attachments'               => count( $attachment_ids ),
			'media_files'               => count( $relative_paths ),
		);

		if ( ! empty( $content_post_ids ) ) {
			$warnings[] = __( 'User records are not included; ACF User and external post relationships retain their source IDs.', 'admin-site-enhancements' );
		}

		$warnings = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $warnings ) ) ) );

		$scope = array(
			'version'               => 1,
			'provider'              => $this->get_id(),
			'selected_post_types'   => $selected_post_types,
			'content_post_types'    => $selected_post_types,
			'database_post_types'  => $database_post_types,
			'selected_tables'      => array_values( array_unique( $required_tables ) ),
			'taxonomies'            => $taxonomy_slugs,
			'definitions'           => array(
				'acf_post_types'  => $selected_post_type_keys,
				'acf_taxonomies'  => $selected_taxonomy_keys,
				'acf_field_groups' => $selected_groups,
				'acf_fields'      => $selected_fields,
			),
			'provider_scope'        => $provider_scope,
			'term_scope'            => array(
				'term_taxonomy_ids' => $term_taxonomy_ids,
				'term_ids'          => $term_ids,
			),
			'media_scope'           => array(
				'attachment_ids' => $attachment_ids,
				'relative_paths' => $relative_paths,
			),
			'capabilities'          => array(
				'requires_acf'           => true,
				'requires_pro'           => ! empty( $provider_scope['requires_pro'] ),
				'required_pro_field_types' => isset( $provider_scope['required_pro_field_types'] ) ? $provider_scope['required_pro_field_types'] : array(),
				'source'                 => $this->get_capabilities(),
			),
			'counts'                => $counts,
			'warnings'              => $warnings,
		);

		if ( ! $include_details ) {
			$scope['term_scope'] = array(
				'term_taxonomy_count' => count( $term_taxonomy_ids ),
				'term_count'          => count( $term_ids ),
			);
			$scope['media_scope'] = array(
				'attachment_count' => count( $attachment_ids ),
				'file_count'       => count( $relative_paths ),
			);
		}

		return $scope;
	}

	/**
	 * Validate destination capability metadata for a resolved scope.
	 *
	 * @param array $scope       Resolved provider scope.
	 * @param array $destination Destination capability metadata.
	 * @return true|WP_Error
	 */
	public function validate_destination_capabilities( $scope, $destination = array() ) {
		$destination = is_array( $destination ) ? $destination : array();
		if ( array_key_exists( 'acf', $destination ) ) {
			$capabilities = is_array( $destination['acf'] ) ? $destination['acf'] : array();
		} elseif ( array_key_exists( 'installed', $destination ) ) {
			$capabilities = $destination;
		} elseif ( array_key_exists( 'ase_cct', $destination ) || array_key_exists( 'providers', $destination ) ) {
			$capabilities = array();
		} else {
			$capabilities = $destination;
		}

		if ( isset( $capabilities['installed'] ) ) {
			$installed = ! empty( $capabilities['installed'] );
		} else {
			$installed = $this->is_acf_available();
		}

		if ( ! $installed ) {
			return new WP_Error(
				'acf_destination_missing',
				__( 'Guided ACF Posts sync requires ACF to be active on the destination site.', 'admin-site-enhancements' )
			);
		}

		$provider_scope = isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] ) ? $scope['provider_scope'] : array();
		$requires_pro   = ! empty( $provider_scope['requires_pro'] );
		$has_pro        = isset( $capabilities['pro'] ) ? ! empty( $capabilities['pro'] ) : $this->is_acf_pro();
		if ( $requires_pro && ! $has_pro ) {
			return new WP_Error(
				'acf_destination_pro_required',
				__( 'The selected ACF scope contains ACF Pro field types. Activate ACF Pro on the destination before syncing.', 'admin-site-enhancements' )
			);
		}

		$required_types = isset( $provider_scope['required_pro_field_types'] ) ? (array) $provider_scope['required_pro_field_types'] : array();
		$available_types = isset( $capabilities['pro_field_types'] ) ? (array) $capabilities['pro_field_types'] : array();
		foreach ( $required_types as $required_type ) {
			$required_type = $this->normalize_field_type( $required_type );
			if ( empty( $available_types ) || ! in_array( $required_type, array_map( array( $this, 'normalize_field_type' ), $available_types ), true ) ) {
				return new WP_Error(
					'acf_destination_field_type_missing',
					sprintf(
						/* translators: %s: ACF field type. */
						__( 'The destination ACF installation does not provide the required field type "%s".', 'admin-site-enhancements' ),
						$required_type
					)
				);
			}
		}

		return true;
	}

	/**
	 * Repair recognized ACF media field values after attachment transfer.
	 *
	 * Only fields resolved as Image, File, or Gallery fields are inspected.
	 * Relationship, Post Object, Page Link, and User values are deliberately
	 * excluded so external references retain their source IDs.
	 *
	 * @param array $scope             Resolved ACF scope.
	 * @param array $attachment_id_map Source attachment ID to destination ID map.
	 * @return array
	 */
	public function repair_media_references( $scope, $attachment_id_map ) {
		$attachment_id_map = $this->normalize_attachment_id_map( $attachment_id_map );
		$result            = array(
			'updated'             => 0,
			'rows_scanned'        => 0,
			'unresolved'          => 0,
			'warnings'            => array(),
		);

		$provider_scope = isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] ) ? $scope['provider_scope'] : array();
		$media_names    = isset( $provider_scope['field_names']['media'] ) ? (array) $provider_scope['field_names']['media'] : array();
		$media_names    = array_values( array_unique( array_filter( array_map( 'sanitize_key', $media_names ) ) ) );
		if ( empty( $media_names ) ) {
			return $result;
		}

		$post_types = isset( $scope['content_post_types'] ) ? (array) $scope['content_post_types'] : ( isset( $scope['selected_post_types'] ) ? (array) $scope['selected_post_types'] : array() );
		$post_ids   = $this->get_post_ids_by_types( $this->normalize_slugs( $post_types ) );
		$term_ids   = isset( $scope['term_scope']['term_ids'] ) ? $this->normalize_ids( $scope['term_scope']['term_ids'] ) : array();

		if ( ! empty( $post_ids ) ) {
			$result = $this->repair_meta_rows(
				$this->get_wp_table( 'postmeta' ),
				'post_id',
				$post_ids,
				$media_names,
				$attachment_id_map,
				$result
			);
		}
		if ( ! empty( $term_ids ) ) {
			$result = $this->repair_meta_rows(
				$this->get_wp_table( 'termmeta' ),
				'term_id',
				$term_ids,
				$media_names,
				$attachment_id_map,
				$result
			);
		}

		if ( $result['unresolved'] > 0 ) {
			$result['warnings'][] = sprintf(
				/* translators: %d: count of unresolved ACF media IDs. */
				__( '%d recognized ACF media references could not be remapped because their source attachments were not transferred.', 'admin-site-enhancements' ),
				$result['unresolved']
			);
		}

		return $result;
	}

	/**
	 * Repair media IDs in selected meta rows.
	 *
	 * @param string $table               Meta table name.
	 * @param string $object_column       Object ID column.
	 * @param array  $object_ids          Object IDs.
	 * @param array  $media_names         Recognized media field names.
	 * @param array  $attachment_id_map   Source-to-destination map.
	 * @param array  $result              Running repair result.
	 * @return array
	 */
	private function repair_meta_rows( $table, $object_column, $object_ids, $media_names, $attachment_id_map, $result ) {
		global $wpdb;

		$object_ids = $this->normalize_ids( $object_ids );
		if ( empty( $object_ids ) ) {
			return $result;
		}

		foreach ( array_chunk( $object_ids, self::IDS_CHUNK ) as $id_chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $id_chunk ), '%d' ) );
			$sql          = "SELECT meta_id, {$object_column} AS object_id, meta_key, meta_value FROM {$table} WHERE {$object_column} IN ({$placeholders})";
			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $id_chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( (array) $rows as $row ) {
				$meta_key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
				if ( ! $this->is_media_meta_key( $meta_key, $media_names ) ) {
					continue;
				}

				$result['rows_scanned']++;
				$unresolved = 0;
				$repaired   = $this->repair_media_value(
					isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '',
					$attachment_id_map,
					$unresolved
				);
				$result['unresolved'] += $unresolved;

				if ( $repaired['changed'] ) {
					$updated = $wpdb->update(
						$table,
						array( 'meta_value' => $repaired['value'] ),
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

		return $result;
	}

	/**
	 * Check whether a meta key is an ACF media field or nested media field.
	 *
	 * @param string   $meta_key    Meta key.
	 * @param string[] $media_names Field names.
	 * @return bool
	 */
	private function is_media_meta_key( $meta_key, $media_names ) {
		if ( '' === $meta_key || 0 === strpos( $meta_key, '_' ) ) {
			return false;
		}

		foreach ( $media_names as $media_name ) {
			$pattern = '/(?:^|_)' . preg_quote( (string) $media_name, '/' ) . '(?:_|$)/';
			if ( preg_match( $pattern, $meta_key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Replace attachment IDs in serialized, JSON, or scalar ACF values.
	 *
	 * @param string $raw_value          Stored meta value.
	 * @param array  $attachment_id_map Source-to-destination map.
	 * @param int    $unresolved         Unresolved ID counter, by reference.
	 * @return array
	 */
	private function repair_media_value( $raw_value, $attachment_id_map, &$unresolved ) {
		$unresolved = 0;
		$is_serialized = function_exists( 'is_serialized' ) && is_serialized( $raw_value );
		$decoded       = maybe_unserialize( $raw_value );
		$is_json       = false;

		if ( is_string( $raw_value ) && ! $is_serialized ) {
			$json_value = json_decode( $raw_value, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $json_value ) ) {
				$decoded = $json_value;
				$is_json = true;
			}
		}

		$changed = false;
		$repaired = $this->repair_media_value_recursive( $decoded, $attachment_id_map, $unresolved, $changed );
		if ( ! $changed ) {
			return array(
				'changed' => false,
				'value'   => $raw_value,
			);
		}

		if ( $is_json ) {
			$value = wp_json_encode( $repaired );
		} elseif ( $is_serialized || is_array( $repaired ) || is_object( $repaired ) ) {
			$value = maybe_serialize( $repaired );
		} else {
			$value = is_scalar( $repaired ) ? (string) $repaired : $raw_value;
		}

		return array(
			'changed' => true,
			'value'   => $value,
		);
	}

	/**
	 * Recursively replace only scalar attachment IDs.
	 *
	 * @param mixed $value              Value to inspect.
	 * @param array $attachment_id_map Source-to-destination map.
	 * @param int   $unresolved         Unresolved ID counter, by reference.
	 * @param bool  $changed            Whether a value changed, by reference.
	 * @return mixed
	 */
	private function repair_media_value_recursive( $value, $attachment_id_map, &$unresolved, &$changed, $value_key = null ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = $this->repair_media_value_recursive( $child, $attachment_id_map, $unresolved, $changed, $key );
			}
			return $value;
		}

		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $key => $child ) {
				$value->{$key} = $this->repair_media_value_recursive( $child, $attachment_id_map, $unresolved, $changed, $key );
			}
			return $value;
		}

		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $value;
		}

		$source_id = absint( $value );
		if ( $source_id <= 0 ) {
			return $value;
		}
		$key_string = is_string( $value_key ) ? strtolower( $value_key ) : '';
		$is_likely_media_id = null === $value_key
			|| is_int( $value_key )
			|| ctype_digit( (string) $value_key )
			|| in_array( $key_string, array( 'id', 'attachment_id', 'attach_id' ), true );
		if ( ! $is_likely_media_id ) {
			return $value;
		}
		if ( isset( $attachment_id_map[ $source_id ] ) ) {
			$changed = true;
			return is_int( $value ) ? absint( $attachment_id_map[ $source_id ] ) : (string) absint( $attachment_id_map[ $source_id ] );
		}

		$unresolved++;
		return $value;
	}

	/**
	 * Normalize a bounded source-to-destination attachment ID map.
	 *
	 * @param mixed $map Candidate map.
	 * @return array
	 */
	private function normalize_attachment_id_map( $map ) {
		$normalized = array();
		foreach ( (array) $map as $source_id => $destination_id ) {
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
	 * Build the provider-owned database and value scope.
	 *
	 * @param array $post_type_keys Selected ACF post-type keys.
	 * @param array $taxonomy_keys  Selected ACF taxonomy keys.
	 * @param array $group_keys     Selected field-group keys.
	 * @param array $field_keys     Selected field keys.
	 * @param array $field_items    Selected field definitions keyed by field key.
	 * @param array $resolution     Auxiliary field-resolution data.
	 * @param array $taxonomies     Taxonomies in scope.
	 * @return array
	 */
	private function build_provider_scope( $post_type_keys, $taxonomy_keys, $group_keys, $field_keys, $field_items, $resolution, $taxonomies ) {
		$field_names = array(
			'media'        => array(),
			'taxonomy'     => array(),
			'relationship' => array(),
		);
		$field_types = array();
		$field_names_by_key = array();
		$required_pro_types = array();

		foreach ( $field_items as $field_key => $field ) {
			$type = $this->normalize_field_type( isset( $field['type'] ) ? $field['type'] : '' );
			$name = sanitize_key( isset( $field['name'] ) ? $field['name'] : '' );
			if ( '' === $field_key || '' === $name ) {
				continue;
			}

			$field_types[ sanitize_key( $field_key ) ] = $type;
			$field_names_by_key[ sanitize_key( $field_key ) ] = $name;
			if ( in_array( $type, array( 'image', 'file', 'gallery' ), true ) ) {
				$field_names['media'][] = $name;
			}
			if ( 'taxonomy' === $type ) {
				$field_names['taxonomy'][] = $name;
			}
			if ( in_array( $type, array( 'relationship', 'post_object', 'page_link', 'user' ), true ) ) {
				$field_names['relationship'][] = $name;
			}
			if ( in_array( $type, array_map( array( $this, 'normalize_field_type' ), self::PRO_FIELD_TYPES ), true ) ) {
				$required_pro_types[] = $type;
			}
		}

		$definition_post_types = array();
		if ( ! empty( $post_type_keys ) ) {
			$definition_post_types['acf-post-type'] = $this->normalize_slugs( $post_type_keys );
		}
		if ( ! empty( $taxonomy_keys ) ) {
			$definition_post_types['acf-taxonomy'] = $this->normalize_slugs( $taxonomy_keys );
		}
		if ( ! empty( $group_keys ) ) {
			$definition_post_types['acf-field-group'] = $this->normalize_slugs( $group_keys );
		}
		if ( ! empty( $field_keys ) ) {
			$definition_post_types['acf-field'] = $this->normalize_slugs( $field_keys );
		}

		foreach ( $field_names as $category => $names ) {
			$field_names[ $category ] = array_values( array_unique( array_filter( array_map( 'sanitize_key', $names ) ) ) );
		}

		return array(
			'provider'                 => $this->get_id(),
			'definition_post_types'    => $definition_post_types,
			'excluded_post_types'      => array( 'acf-ui-options-page' ),
			'post_type_keys'           => $this->normalize_slugs( $post_type_keys ),
			'taxonomy_keys'            => $this->normalize_slugs( $taxonomy_keys ),
			'field_group_keys'         => $this->normalize_slugs( $group_keys ),
			'field_keys'               => $this->normalize_slugs( $field_keys ),
			'field_types'              => $field_types,
			'field_names'              => $field_names,
			'field_names_by_key'       => $field_names_by_key,
			'taxonomies'               => $this->normalize_slugs( $taxonomies ),
			'requires_pro'             => ! empty( $required_pro_types ),
			'required_pro_field_types' => array_values( array_unique( $required_pro_types ) ),
			'definition_counts'        => array(
				'post_types'  => count( $post_type_keys ),
				'taxonomies'  => count( $taxonomy_keys ),
				'field_groups' => count( $group_keys ),
				'fields'      => count( $field_keys ),
			),
			'local_definition_warnings' => isset( $resolution['local_warnings'] ) ? $resolution['local_warnings'] : array(),
		);
	}

	/**
	 * Get every selected ACF field name for value-row counting.
	 *
	 * Category-specific field names remain intentionally separate because
	 * media, taxonomy, and relationship dependency resolvers only inspect
	 * their respective field types. The source summary, however, should
	 * count every selected ACF field value.
	 *
	 * @param array $provider_scope Provider scope metadata.
	 * @return string[]
	 */
	private function get_all_field_names_for_value_count( $provider_scope ) {
		$names = array();

		if ( isset( $provider_scope['field_names_by_key'] ) && is_array( $provider_scope['field_names_by_key'] ) ) {
			$names = array_values( $provider_scope['field_names_by_key'] );
		}

		if ( empty( $names ) && isset( $provider_scope['field_names'] ) && is_array( $provider_scope['field_names'] ) ) {
			foreach ( $provider_scope['field_names'] as $category_names ) {
				$names = array_merge( $names, (array) $category_names );
			}
		}

		$names = array_map( 'sanitize_key', $names );
		$names = array_filter( $names );

		return array_values( array_unique( $names ) );
	}

	/**
	 * Count selected ACF value rows, excluding field-key reference rows.
	 *
	 * @param string   $table      Meta table.
	 * @param string   $column     Foreign-key column.
	 * @param int[]    $object_ids Post or term IDs.
	 * @param string[] $field_names Selected ACF field names.
	 * @return int
	 */
	private function count_acf_value_rows( $table, $column, $object_ids, $field_names ) {
		$rows  = $this->get_named_meta_rows(
			$object_ids,
			$field_names,
			'termmeta' === substr( (string) $table, -8 ) ? 'termmeta' : 'postmeta',
			$column
		);
		$count = 0;

		foreach ( $rows as $row ) {
			$meta_key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
			if ( '' === $meta_key || 0 === strpos( $meta_key, '_' ) ) {
				continue;
			}
			$count++;
		}

		return $count;
	}

	/**
	 * Resolve persisted groups and all descendant/clone-referenced fields.
	 *
	 * @param array $post_types Selected post types.
	 * @param array $taxonomies Selected taxonomies.
	 * @return array
	 */
	private function resolve_field_definitions( $post_types, $taxonomies ) {
		$groups       = $this->get_persisted_definitions( 'acf-field-group' );
		$fields       = $this->get_persisted_definitions( 'acf-field' );
		$group_map    = array();
		$field_map    = array();
		$group_ids    = array();
		$warnings     = array();
		$local_warnings = array();
		$taxonomy_slugs = array();

		foreach ( $groups as $key => $group ) {
			$group_map[ $key ] = $group;
			if ( $this->field_group_matches_scope( isset( $group['settings']['location'] ) ? $group['settings']['location'] : array(), $post_types, $taxonomies ) ) {
				$group_ids[ (int) $group['post']->ID ] = $key;
			}
		}

		$local_groups = function_exists( 'acf_get_field_groups' ) ? acf_get_field_groups() : array();
		foreach ( (array) $local_groups as $local_group ) {
			if ( ! is_array( $local_group ) || empty( $local_group['key'] ) ) {
				continue;
			}
			$local_key = sanitize_key( (string) $local_group['key'] );
			if ( isset( $groups[ $local_key ] ) || ! $this->field_group_matches_scope( isset( $local_group['location'] ) ? $local_group['location'] : array(), $post_types, $taxonomies ) ) {
				continue;
			}
			$local_warnings[] = sprintf(
				/* translators: %s: ACF field group key. */
				__( 'The ACF field group "%s" exists only in PHP/Local JSON and has no database definition to transfer.', 'admin-site-enhancements' ),
				$local_key
			);
		}

		foreach ( $fields as $key => $field ) {
			$field_map[ $key ] = $field;
		}

		$included_fields = array();
		$included_groups = array();
		$changed         = true;
		while ( $changed ) {
			$changed = false;

			foreach ( $group_ids as $group_id => $group_key ) {
				if ( ! isset( $included_groups[ $group_key ] ) ) {
					$included_groups[ $group_key ] = true;
					$changed = true;
				}
			}

			$included_parent_ids = array();
			foreach ( $included_groups as $group_key => $unused ) {
				if ( isset( $group_map[ $group_key ]['post']->ID ) ) {
					$included_parent_ids[ (int) $group_map[ $group_key ]['post']->ID ] = true;
				}
			}
			foreach ( $included_fields as $field_key => $unused ) {
				if ( isset( $field_map[ $field_key ]['post']->ID ) ) {
					$included_parent_ids[ (int) $field_map[ $field_key ]['post']->ID ] = true;
				}
			}

			foreach ( $field_map as $field_key => $field ) {
				$parent_id = isset( $field['post']->post_parent ) ? (int) $field['post']->post_parent : 0;
				if ( $parent_id > 0 && isset( $included_parent_ids[ $parent_id ] ) && ! isset( $included_fields[ $field_key ] ) ) {
					$included_fields[ $field_key ] = true;
					$changed = true;
				}
			}

			foreach ( array_keys( $included_fields ) as $field_key ) {
				if ( ! isset( $field_map[ $field_key ] ) ) {
					continue;
				}
				$field = $field_map[ $field_key ];
				$parent_id = isset( $field['post']->post_parent ) ? (int) $field['post']->post_parent : 0;
				if ( $parent_id > 0 ) {
					if ( isset( $group_ids[ $parent_id ] ) && ! isset( $included_groups[ $group_ids[ $parent_id ] ] ) ) {
						$included_groups[ $group_ids[ $parent_id ] ] = true;
						$changed = true;
					} elseif ( isset( $field_map[ $this->find_field_key_by_id( $field_map, $parent_id ) ] ) ) {
						$parent_key = $this->find_field_key_by_id( $field_map, $parent_id );
						if ( '' !== $parent_key && ! isset( $included_fields[ $parent_key ] ) ) {
							$included_fields[ $parent_key ] = true;
							$changed = true;
						}
					}
				}

				if ( 'clone' !== $this->normalize_field_type( isset( $field['settings']['type'] ) ? $field['settings']['type'] : '' ) ) {
					continue;
				}
				$clone_keys = isset( $field['settings']['clone'] ) ? (array) $field['settings']['clone'] : array();
				foreach ( $clone_keys as $clone_key ) {
					$clone_key = sanitize_key( (string) $clone_key );
					if ( isset( $group_map[ $clone_key ] ) && ! isset( $included_groups[ $clone_key ] ) ) {
						$included_groups[ $clone_key ] = true;
						$changed = true;
					}
					if ( isset( $field_map[ $clone_key ] ) && ! isset( $included_fields[ $clone_key ] ) ) {
						$included_fields[ $clone_key ] = true;
						$changed = true;
					}
					if ( '' !== $clone_key && 0 === strpos( $clone_key, 'group_' ) && ! isset( $group_map[ $clone_key ] ) ) {
						$warnings[] = sprintf(
							/* translators: %s: ACF clone reference key. */
							__( 'The ACF Clone field references "%s", but that database definition is unavailable.', 'admin-site-enhancements' ),
							$clone_key
						);
					}
				}
			}
		}

		$selected_field_items = array();
		foreach ( array_keys( $included_fields ) as $field_key ) {
			if ( ! isset( $field_map[ $field_key ] ) ) {
				continue;
			}
			$field_settings = isset( $field_map[ $field_key ]['settings'] ) && is_array( $field_map[ $field_key ]['settings'] )
				? $field_map[ $field_key ]['settings']
				: array();
			$field_name = isset( $field_map[ $field_key ]['post']->post_excerpt )
				? sanitize_key( (string) $field_map[ $field_key ]['post']->post_excerpt )
				: '';
			if ( '' === $field_name && isset( $field_settings['name'] ) ) {
				$field_name = sanitize_key( (string) $field_settings['name'] );
			}
			if ( '' !== $field_name ) {
				$field_settings['name'] = $field_name;
			}
			$selected_field_items[ $field_key ] = $field_settings;
			if ( 'taxonomy' === $this->normalize_field_type( isset( $field_settings['type'] ) ? $field_settings['type'] : '' ) ) {
				$taxonomy_slugs = array_merge(
					$taxonomy_slugs,
					$this->normalize_slugs( isset( $field_settings['taxonomy'] ) ? (array) $field_settings['taxonomy'] : array() )
				);
			}
		}

		$all_group_keys = array_keys( $included_groups );
		$all_field_keys = array_keys( $included_fields );

		return array(
			'group_keys'     => $this->normalize_slugs( $all_group_keys ),
			'field_keys'     => $this->normalize_slugs( $all_field_keys ),
			'field_items'    => $selected_field_items,
			'taxonomy_slugs' => $this->normalize_slugs( $taxonomy_slugs ),
			'warnings'       => array_merge( $warnings, $local_warnings ),
			'local_warnings' => $local_warnings,
		);
	}

	/**
	 * Determine whether a persisted group location applies to the scope.
	 *
	 * @param array $locations Stored ACF location rules.
	 * @param array $post_types Selected post types.
	 * @param array $taxonomies Selected taxonomies.
	 * @return bool
	 */
	private function field_group_matches_scope( $locations, $post_types, $taxonomies ) {
		if ( ! is_array( $locations ) || empty( $locations ) ) {
			return false;
		}

		foreach ( $locations as $location_group ) {
			if ( ! is_array( $location_group ) || empty( $location_group ) ) {
				continue;
			}
			$matches = true;
			foreach ( $location_group as $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				$param    = sanitize_key( isset( $rule['param'] ) ? $rule['param'] : '' );
				$operator = isset( $rule['operator'] ) ? (string) $rule['operator'] : '==';
				$value    = sanitize_key( isset( $rule['value'] ) ? $rule['value'] : '' );

				if ( false !== strpos( $param, 'options' ) ) {
					$matches = false;
					break;
				}
				if ( 'post_type' === $param ) {
					$rule_match = '==' === $operator ? in_array( $value, $post_types, true ) : ! in_array( $value, $post_types, true );
					if ( ! $rule_match ) {
						$matches = false;
						break;
					}
				} elseif ( 'taxonomy' === $param ) {
					$rule_match = '==' === $operator ? in_array( $value, $taxonomies, true ) : ! in_array( $value, $taxonomies, true );
					if ( ! $rule_match ) {
						$matches = false;
						break;
					}
				}
			}
			if ( $matches ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Collect term IDs from ACF taxonomy field values.
	 *
	 * @param int[]  $object_ids Object IDs.
	 * @param array  $field_items Field definitions keyed by field key.
	 * @param string $table_type  postmeta or termmeta.
	 * @return int[]
	 */
	private function collect_acf_term_ids( $object_ids, $field_items, $table_type ) {
		$names = array();
		foreach ( (array) $field_items as $field ) {
			if ( 'taxonomy' !== $this->normalize_field_type( isset( $field['type'] ) ? $field['type'] : '' ) ) {
				continue;
			}
			$name = sanitize_key( isset( $field['name'] ) ? $field['name'] : '' );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return $this->collect_ids_from_named_meta( $object_ids, $names, $table_type, 'term' );
	}

	/**
	 * Collect relationship references and human-readable warnings.
	 *
	 * @param int[]  $post_ids Selected content IDs.
	 * @param array  $field_items Field definitions.
	 * @param array  $selected_post_types Selected post types.
	 * @return array{count:int,warnings:string[]}
	 */
	private function collect_relationship_warnings( $post_ids, $field_items, $selected_post_types ) {
		$names = array();
		$labels = array();
		foreach ( (array) $field_items as $field_key => $field ) {
			$type = $this->normalize_field_type( isset( $field['type'] ) ? $field['type'] : '' );
			if ( ! in_array( $type, array( 'relationship', 'post_object', 'page_link', 'user' ), true ) ) {
				continue;
			}
			$name = sanitize_key( isset( $field['name'] ) ? $field['name'] : '' );
			if ( '' === $name ) {
				continue;
			}
			$names[] = $name;
			$labels[ $name ] = array( 'key' => sanitize_key( $field_key ), 'type' => $type );
		}

		$rows = $this->get_named_meta_rows( $post_ids, $names, 'postmeta', 'post_id' );
		$counts = array();
		$total  = 0;
		$external = array();
		foreach ( $rows as $row ) {
			$name = $this->match_field_name( isset( $row['meta_key'] ) ? $row['meta_key'] : '', $names );
			if ( '' === $name ) {
				continue;
			}
			$ids = $this->extract_positive_ids( isset( $row['meta_value'] ) ? $row['meta_value'] : '' );
			foreach ( $ids as $id ) {
				$total++;
				$counts[ $name ] = isset( $counts[ $name ] ) ? $counts[ $name ] + 1 : 1;
				$post_type = get_post_type( $id );
				if ( 'user' === $labels[ $name ]['type'] || ! in_array( $post_type, $selected_post_types, true ) || ! in_array( $id, $post_ids, true ) ) {
					$external[ $name ] = isset( $external[ $name ] ) ? $external[ $name ] + 1 : 1;
				}
			}
		}

		$warnings = array();
		foreach ( $counts as $name => $count ) {
			$type = isset( $labels[ $name ]['type'] ) ? $labels[ $name ]['type'] : 'relationship';
			$outside = isset( $external[ $name ] ) ? $external[ $name ] : 0;
			$warnings[] = sprintf(
				/* translators: 1: field name, 2: field type, 3: reference count, 4: external count. */
				__( 'ACF %1$s field "%2$s" contains %3$d reference(s); %4$d point outside the selected scope and retain their IDs.', 'admin-site-enhancements' ),
				$type,
				$name,
				$count,
				$outside
			);
		}

		return array(
			'count'    => $total,
			'warnings' => $warnings,
		);
	}

	/**
	 * Collect positive IDs from named meta values.
	 *
	 * @param int[]    $object_ids Object IDs.
	 * @param string[] $names      Field names.
	 * @param string   $table_type postmeta or termmeta.
	 * @param string   $id_kind    Foreign-key kind, retained for clarity.
	 * @return int[]
	 */
	private function collect_ids_from_named_meta( $object_ids, $names, $table_type, $id_kind ) {
		unset( $id_kind );
		$rows = $this->get_named_meta_rows( $object_ids, $names, $table_type, 'postmeta' === $table_type ? 'post_id' : 'term_id' );
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids = array_merge( $ids, $this->extract_positive_ids( isset( $row['meta_value'] ) ? $row['meta_value'] : '' ) );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Query meta rows whose keys belong to ACF fields, including nested rows.
	 *
	 * @param int[]    $object_ids Object IDs.
	 * @param string[] $names      Field names.
	 * @param string   $table_type postmeta or termmeta.
	 * @param string   $id_column  Foreign-key column.
	 * @return array
	 */
	private function get_named_meta_rows( $object_ids, $names, $table_type, $id_column ) {
		global $wpdb;

		$object_ids = array_values( array_filter( array_map( 'absint', (array) $object_ids ) ) );
		$names      = array_values( array_filter( array_map( 'sanitize_key', (array) $names ) ) );
		if ( empty( $object_ids ) || empty( $names ) ) {
			return array();
		}

		$table = 'termmeta' === $table_type ? $wpdb->termmeta : $wpdb->postmeta;
		if ( empty( $table ) ) {
			return array();
		}

		$rows = array();
		foreach ( array_chunk( $object_ids, self::IDS_CHUNK ) as $id_chunk ) {
			$id_placeholders = implode( ', ', array_fill( 0, count( $id_chunk ), '%d' ) );
			$key_parts       = array();
			$args            = $id_chunk;
			foreach ( $names as $name ) {
				$key_parts[] = '(meta_key = %s OR meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s)';
				$args[]      = $name;
				$args[]      = $name . '\_%';
				$args[]      = '%\_' . $name;
				$args[]      = '%\_' . $name . '\_%';
			}
			$sql = "SELECT {$id_column}, meta_key, meta_value FROM {$table} WHERE {$id_column} IN ({$id_placeholders}) AND (" . implode( ' OR ', $key_parts ) . ')';
			$result = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = array_merge( $rows, (array) $result );
		}

		return $rows;
	}

	/**
	 * Match a nested meta key to its root ACF field name.
	 *
	 * @param string   $meta_key Meta key.
	 * @param string[] $names    Field names.
	 * @return string
	 */
	private function match_field_name( $meta_key, $names ) {
		$meta_key = (string) $meta_key;
		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( $meta_key === $name || 0 === strpos( $meta_key, $name . '_' ) || false !== strpos( $meta_key, '_' . $name ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Extract positive IDs from a scalar or serialized value.
	 *
	 * @param mixed $value Raw meta value.
	 * @return int[]
	 */
	private function extract_positive_ids( $value ) {
		$value = maybe_unserialize( $value );
		if ( is_array( $value ) ) {
			$ids = array();
			foreach ( $value as $child ) {
				$ids = array_merge( $ids, $this->extract_positive_ids( $child ) );
			}
			return $ids;
		}
		if ( is_object( $value ) ) {
			return array();
		}
		if ( is_numeric( $value ) && absint( $value ) > 0 ) {
			return array( absint( $value ) );
		}
		if ( is_string( $value ) && preg_match( '/^\s*\d+(?:\s*,\s*\d+)*\s*$/', $value ) ) {
			return array_values( array_filter( array_map( 'absint', preg_split( '/\s*,\s*/', trim( $value ) ) ) ) );
		}
		return array();
	}

	/**
	 * Load persisted ACF internal definition posts.
	 *
	 * @param string $post_type ACF internal post type.
	 * @return array
	 */
	private function get_persisted_definitions( $post_type ) {
		$post_type = sanitize_key( $post_type );
		$definitions = array();
		if ( ! in_array( $post_type, self::INTERNAL_POST_TYPES, true ) || ! post_type_exists( $post_type ) ) {
			return $definitions;
		}

		$posts = get_posts(
			array(
				'posts_per_page' => -1,
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'auto-draft' ),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'suppress_filters' => true,
			)
		);

		foreach ( (array) $posts as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) || 'acf-disabled' === (string) $post->post_status ) {
				continue;
			}
			$key = sanitize_key( (string) $post->post_name );
			if ( '' === $key ) {
				continue;
			}
			$settings = maybe_unserialize( $post->post_content );
			$settings = is_array( $settings ) ? $settings : array();
			if ( array_key_exists( 'active', $settings ) && ! $settings['active'] ) {
				continue;
			}
			$definitions[ $key ] = array(
				'post'     => $post,
				'settings' => $settings,
				'key'      => $key,
			);
		}

		return $definitions;
	}

	/**
	 * Get persisted ACF-defined post types keyed by registered slug.
	 *
	 * @return array
	 */
	private function get_acf_post_type_definitions() {
		$definitions = array();
		foreach ( $this->get_persisted_definitions( 'acf-post-type' ) as $key => $definition ) {
			$settings = $definition['settings'];
			$slug     = sanitize_key( isset( $settings['post_type'] ) ? $settings['post_type'] : '' );
			if ( '' === $slug || ! post_type_exists( $slug ) || $this->is_builtin_post_type( $slug ) ) {
				continue;
			}
			$labels = isset( $settings['labels'] ) && is_array( $settings['labels'] ) ? $settings['labels'] : array();
			$name   = isset( $labels['name'] ) ? $labels['name'] : ( isset( $settings['label'] ) ? $settings['label'] : $definition['post']->post_title );
			$definitions[ $slug ] = array(
				'id'         => absint( $definition['post']->ID ),
				'key'        => $key,
				'name'       => sanitize_text_field( (string) $name ),
				'taxonomies' => $this->normalize_slugs( isset( $settings['taxonomies'] ) ? (array) $settings['taxonomies'] : array() ),
			);
		}
		return $definitions;
	}

	/**
	 * Get persisted ACF-defined taxonomies keyed by registered slug.
	 *
	 * @return array
	 */
	private function get_acf_taxonomy_definitions() {
		$definitions = array();
		foreach ( $this->get_persisted_definitions( 'acf-taxonomy' ) as $key => $definition ) {
			$settings = $definition['settings'];
			$slug     = sanitize_key( isset( $settings['taxonomy'] ) ? $settings['taxonomy'] : '' );
			if ( '' === $slug || ! taxonomy_exists( $slug ) ) {
				continue;
			}
			$labels = isset( $settings['labels'] ) && is_array( $settings['labels'] ) ? $settings['labels'] : array();
			$name   = isset( $labels['name'] ) ? $labels['name'] : ( isset( $settings['label'] ) ? $settings['label'] : $definition['post']->post_title );
			$definitions[ $slug ] = array(
				'id'   => absint( $definition['post']->ID ),
				'key'  => $key,
				'name' => sanitize_text_field( (string) $name ),
			);
		}
		return $definitions;
	}

	/**
	 * Find a field definition key by its database post ID.
	 *
	 * @param array $field_map Field map.
	 * @param int   $field_id  Field post ID.
	 * @return string
	 */
	private function find_field_key_by_id( $field_map, $field_id ) {
		$field_id = absint( $field_id );
		foreach ( (array) $field_map as $key => $field ) {
			if ( isset( $field['post']->ID ) && absint( $field['post']->ID ) === $field_id ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * Normalize a field type to its stored ACF spelling.
	 *
	 * @param string $type Raw field type.
	 * @return string
	 */
	private function normalize_field_type( $type ) {
		$type = sanitize_key( (string) $type );
		return 'flexible-content' === $type ? 'flexible_content' : $type;
	}

	/**
	 * Check whether ACF is available.
	 *
	 * @return bool
	 */
	private function is_acf_available() {
		return defined( 'ACF_VERSION' ) || function_exists( 'acf_get_field_groups' ) || post_type_exists( 'acf-field-group' );
	}

	/**
	 * Check whether ACF Pro is active.
	 *
	 * @return bool
	 */
	private function is_acf_pro() {
		if ( function_exists( 'acf_is_pro' ) ) {
			return (bool) acf_is_pro();
		}
		return defined( 'ACF_PRO' ) && ACF_PRO;
	}

	/**
	 * Get the loaded ACF version.
	 *
	 * @return string
	 */
	private function get_acf_version() {
		if ( function_exists( 'acf_get_setting' ) ) {
			$version = acf_get_setting( 'version' );
			if ( is_string( $version ) && '' !== $version ) {
				return sanitize_text_field( $version );
			}
		}
		if ( defined( 'ACF_VERSION' ) ) {
			return sanitize_text_field( ACF_VERSION );
		}
		return '';
	}

	/**
	 * Check whether a field type is registered on this site.
	 *
	 * @param string $field_type Field type.
	 * @return bool
	 */
	private function is_field_type_available( $field_type ) {
		if ( ! $this->is_acf_pro() ) {
			return false;
		}
		if ( function_exists( 'acf_get_field_type' ) && acf_get_field_type( $field_type ) ) {
			return true;
		}
		$class_map = array(
			'repeater'          => 'acf_field_repeater',
			'flexible_content'  => 'acf_field_flexible_content',
			'gallery'           => 'acf_field_gallery',
			'clone'             => 'acf_field_clone',
			'group'             => 'acf_field_group',
		);
		return isset( $class_map[ $field_type ] ) && class_exists( $class_map[ $field_type ] );
	}

	/**
	 * Normalize slugs and keys.
	 *
	 * @param array $values Raw values.
	 * @return array
	 */
	private function normalize_slugs( $values ) {
		$normalized = array();
		foreach ( (array) $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = sanitize_key( (string) $value );
			if ( '' !== $value ) {
				$normalized[] = $value;
			}
		}
		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Normalize positive numeric IDs.
	 *
	 * @param array $values Raw values.
	 * @return array
	 */
	private function normalize_ids( $values ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $values ) ) ) );
	}

	/**
	 * Normalize uploads-relative paths.
	 *
	 * @param array $paths Raw paths.
	 * @return array
	 */
	private function normalize_paths( $paths ) {
		$normalized = array();
		foreach ( (array) $paths as $path ) {
			if ( ! is_scalar( $path ) ) {
				continue;
			}
			$path = ltrim( str_replace( '\\', '/', sanitize_text_field( (string) $path ) ), '/' );
			if ( '' === $path || '..' === $path || false !== strpos( $path, '../' ) ) {
				continue;
			}
			$normalized[] = $path;
		}
		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Count posts for one registered post type.
	 *
	 * @param string $post_type Post type.
	 * @return int
	 */
	private function count_posts_by_type( $post_type ) {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s", sanitize_key( $post_type ) );
		return absint( $wpdb->get_var( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Get all content IDs in the selected post types.
	 *
	 * @param array $post_types Post types.
	 * @return int[]
	 */
	private function get_post_ids_by_types( $post_types ) {
		global $wpdb;
		$post_types = $this->normalize_slugs( $post_types );
		if ( empty( $post_types ) ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$sql = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) ORDER BY ID ASC",
			$post_types
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $this->normalize_ids( $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Count revisions for selected posts.
	 *
	 * @param int[] $post_ids Parent IDs.
	 * @return int
	 */
	private function count_revisions_for_posts( $post_ids ) {
		return $this->count_rows_for_ids( $this->get_wp_table( 'posts' ), 'post_parent', $post_ids, array( 'post_type' => 'revision' ) );
	}

	/**
	 * Count rows linked to IDs.
	 *
	 * @param string $table       Table.
	 * @param string $column      Foreign-key column.
	 * @param int[]  $ids         IDs.
	 * @param array  $extra_where Extra equality constraints.
	 * @return int
	 */
	private function count_rows_for_ids( $table, $column, $ids, $extra_where = array() ) {
		global $wpdb;
		$ids = $this->normalize_ids( $ids );
		if ( '' === (string) $table || empty( $ids ) ) {
			return 0;
		}
		$total = 0;
		foreach ( array_chunk( $ids, self::IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$args = $chunk;
			$where = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column ) . " IN ({$placeholders})";
			foreach ( (array) $extra_where as $key => $value ) {
				$key = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $key );
				$where .= " AND {$key} = %s";
				$args[] = (string) $value;
			}
			$total += absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		}
		return $total;
	}

	/**
	 * Count meta rows belonging to named ACF fields.
	 *
	 * @param string   $table       Meta table.
	 * @param string   $column      Foreign-key column.
	 * @param int[]    $object_ids  Object IDs.
	 * @param array    $field_names Field names grouped by category.
	 * @return int
	 */
	private function count_rows_for_field_names( $table, $column, $object_ids, $field_names ) {
		$names = array();
		foreach ( (array) $field_names as $category_names ) {
			$names = array_merge( $names, (array) $category_names );
		}
		return count( $this->get_named_meta_rows( $object_ids, $names, 'termmeta' === substr( (string) $table, -8 ) ? 'termmeta' : 'postmeta', $column ) );
	}

	/**
	 * Return a core WordPress table.
	 *
	 * @param string $name Table key.
	 * @return string
	 */
	private function get_wp_table( $name ) {
		global $wpdb;
		$allowed = array( 'posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' );
		return in_array( $name, $allowed, true ) && isset( $wpdb->{$name} ) ? (string) $wpdb->{$name} : '';
	}

	/**
	 * Determine whether a post type is a WordPress built-in.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private function is_builtin_post_type( $post_type ) {
		$post_type = sanitize_key( $post_type );
		if ( in_array( $post_type, array( 'post', 'page' ), true ) ) {
			return true;
		}

		$object = get_post_type_object( $post_type );
		return is_object( $object ) && ! empty( $object->_builtin );
	}
}
