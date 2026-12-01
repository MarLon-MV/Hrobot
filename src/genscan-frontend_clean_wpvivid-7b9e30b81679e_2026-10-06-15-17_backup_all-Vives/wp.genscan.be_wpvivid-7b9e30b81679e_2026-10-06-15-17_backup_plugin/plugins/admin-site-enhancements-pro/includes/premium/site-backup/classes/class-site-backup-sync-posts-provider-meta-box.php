<?php
/**
 * Site Backup Meta Box Posts Sync Provider.
 *
 * Converts database-backed Meta Box Builder groups into the normalized
 * dependency graph consumed by the guided Posts sync flow.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Meta Box provider for guided Posts sync.
 *
 * Meta Box Builder stores a complete normalized field group in the `meta-box`
 * post type. Individual fields are nested in that post's `meta_box` postmeta,
 * so the provider transfers the group post and carries a sanitized field tree
 * in the signed server-side scope for dependency discovery and media repair.
 */
class ASENHA_Site_Backup_Sync_Posts_Provider_Meta_Box implements ASENHA_Site_Backup_Sync_Posts_Provider_Interface, ASENHA_Site_Backup_Sync_Posts_Attached_Provider_Interface {

	/**
	 * Maximum number of IDs in one prepared SQL expression.
	 *
	 * @var int
	 */
	const IDS_CHUNK = 500;

	/**
	 * Meta Box Builder definition post type.
	 *
	 * @var string
	 */
	const DEFINITION_POST_TYPE = 'meta-box';

	/**
	 * Meta Box Custom Post Types definition post type.
	 *
	 * @var string
	 */
	const CUSTOM_POST_TYPE_DEFINITION_POST_TYPE = 'mb-post-type';

	/**
	 * Meta Box Custom Taxonomies definition post type.
	 *
	 * @var string
	 */
	const CUSTOM_TAXONOMY_DEFINITION_POST_TYPE = 'mb-taxonomy';

	/**
	 * AIO-only extension slugs used by the supported post-field scope.
	 *
	 * @var string[]
	 */
	const AIO_ONLY_EXTENSIONS = array(
		'mb-custom-post-type',
		'meta-box-group',
		'mb-custom-table',
		'mb-settings-page',
		'mb-term-meta',
		'mb-user-meta',
	);

	/**
	 * Field types that render UI but do not store a value.
	 *
	 * @var string[]
	 */
	const LAYOUT_FIELD_TYPES = array(
		'heading',
		'divider',
		'button',
		'custom_html',
		'tab',
	);

	/**
	 * Field types whose values can contain attachment IDs or upload URLs.
	 *
	 * @var string[]
	 */
	const MEDIA_FIELD_TYPES = array(
		'file',
		'file_advanced',
		'file_input',
		'file_upload',
		'image',
		'image_advanced',
		'image_upload',
		'single_image',
		'background',
		'video',
	);

	/**
	 * Field types which store references to posts/users rather than media.
	 *
	 * @var string[]
	 */
	const RELATIONSHIP_FIELD_TYPES = array(
		'post',
		'post_advanced',
		'post_upload',
		'user',
		'user_advanced',
		'relationship',
	);

	/**
	 * Field types which store taxonomy term IDs in metadata.
	 *
	 * @var string[]
	 */
	const ADVANCED_TAXONOMY_FIELD_TYPES = array(
		'taxonomy_advanced',
	);

	/**
	 * Get the provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'meta_box';
	}

	/**
	 * Return native post types with Meta Box groups.
	 *
	 * @param array $selected_post_types Candidate post-type slugs.
	 * @return string[]
	 */
	public function get_attached_post_types( $selected_post_types ) {
		$selected_post_types = $this->normalize_list( $selected_post_types );
		$selected_post_types = array_values( array_intersect( $selected_post_types, array( 'post', 'page' ) ) );
		if ( empty( $selected_post_types ) ) {
			return array();
		}

		$attached = array();
		foreach ( $this->get_all_groups() as $group ) {
			$config     = isset( $group['config'] ) && is_array( $group['config'] ) ? $group['config'] : array();
			$post_types = $this->normalize_list(
				isset( $config['post_types'] ) ? $config['post_types'] : ( isset( $config['pages'] ) ? $config['pages'] : array() )
			);

			foreach ( $post_types as $post_type ) {
				if ( in_array( $post_type, $selected_post_types, true ) && post_type_exists( $post_type ) ) {
					$attached[] = $post_type;
				}
			}
		}

		return array_values( array_unique( $attached ) );
	}

	/**
	 * Resolve Meta Box data attached to native post types.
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
	 * Get Meta Box capability information.
	 *
	 * @return array
	 */
	public function get_capabilities() {
		$installed = $this->is_meta_box_available();
		$is_aio    = $installed && $this->is_aio_available();

		return array(
			'installed'    => $installed,
			'version'      => $this->get_version(),
			'edition'      => $installed ? ( $is_aio ? 'Meta Box AIO' : 'Meta Box Lite' ) : '',
			'aio'          => $is_aio,
			'extensions'   => $installed ? $this->get_enabled_extensions() : array(),
			'field_types'  => $installed ? $this->get_supported_field_types( $is_aio ) : array(),
		);
	}

	/**
	 * Return post types exposed by persisted or registered Meta Box groups.
	 *
	 * Runtime-only groups are included so content can still be selected, but
	 * resolve_scope() adds a warning because their definitions cannot be
	 * transferred by the database pipeline.
	 *
	 * @return array
	 */
	public function get_inventory() {
		$groups      = $this->get_all_groups();
		$capabilities = $this->get_capabilities();
		$by_post_type = array();

		foreach ( $groups as $group ) {
			$config = isset( $group['config'] ) && is_array( $group['config'] ) ? $group['config'] : array();
			$post_types = $this->normalize_list(
				isset( $config['post_types'] ) ? $config['post_types'] : ( isset( $config['pages'] ) ? $config['pages'] : array() )
			);

			foreach ( $post_types as $post_type ) {
				if ( ! post_type_exists( $post_type ) || $this->is_builtin_post_type( $post_type ) ) {
					continue;
				}

				if ( ! isset( $by_post_type[ $post_type ] ) ) {
					$by_post_type[ $post_type ] = array(
						'group_count' => 0,
						'taxonomies'  => array(),
					);
				}

				$by_post_type[ $post_type ]['group_count']++;
				$by_post_type[ $post_type ]['taxonomies'] = array_merge(
					$by_post_type[ $post_type ]['taxonomies'],
					$this->get_field_taxonomies( isset( $config['fields'] ) ? $config['fields'] : array() )
				);
			}
		}

		$inventory = array();
		foreach ( $by_post_type as $post_type => $data ) {
			$post_type_object = get_post_type_object( $post_type );
			$name             = $post_type;
			if ( $post_type_object && isset( $post_type_object->labels->name ) && '' !== (string) $post_type_object->labels->name ) {
				$name = (string) $post_type_object->labels->name;
			}

			$taxonomies = array_merge(
				(array) get_object_taxonomies( $post_type, 'names' ),
				(array) $data['taxonomies']
			);

			$inventory[] = array(
				'provider'       => $this->get_id(),
				'provider_label' => 'Meta Box',
				'slug'           => sanitize_key( $post_type ),
				'name'           => sanitize_text_field( $name ),
				'post_count'     => $this->count_posts_by_type( $post_type ),
				'taxonomies'     => $this->normalize_list( $taxonomies ),
				'edition'        => isset( $capabilities['edition'] ) ? (string) $capabilities['edition'] : '',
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
	 * Resolve selected Meta Box post types into a dependency graph.
	 *
	 * @param array  $selected_post_types Selected post-type slugs.
	 * @param string $sync_id              Optional sync ID for resolver caches.
	 * @param bool   $include_details      Whether to include IDs and paths.
	 * @param bool   $allow_attached_native Whether native post/page slugs may pass inventory checks.
	 * @return array|WP_Error
	 */
	public function resolve_scope( $selected_post_types, $sync_id = '', $include_details = true, $allow_attached_native = false ) {
		$selected_post_types = $this->normalize_list( $selected_post_types );
		if ( empty( $selected_post_types ) ) {
			return new WP_Error(
				'posts_scope_empty',
				__( 'Please select at least one Meta Box post type.', 'admin-site-enhancements' )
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
					__( 'The selected Meta Box post type is no longer available: %s.', 'admin-site-enhancements' ),
					implode( ', ', array_map( 'sanitize_key', $unknown ) )
				),
				array( 'post_types' => $unknown )
			);
		}

		$groups            = $this->get_all_groups();
		$persisted_groups  = $this->get_persisted_groups();
		$runtime_groups    = $this->get_runtime_groups();
		$selected_groups   = array();
		$runtime_only      = array();
		$field_resolution   = $this->resolve_field_schema( $groups, $selected_post_types );
		$warnings           = $field_resolution['warnings'];
		$taxonomy_slugs     = array();

		foreach ( $selected_post_types as $post_type ) {
			$taxonomy_slugs = array_merge( $taxonomy_slugs, (array) get_object_taxonomies( $post_type, 'names' ) );
		}

		foreach ( $field_resolution['groups'] as $group_id => $group ) {
			$config = isset( $group['config'] ) && is_array( $group['config'] ) ? $group['config'] : array();
			$taxonomy_slugs = array_merge(
				$taxonomy_slugs,
				$this->get_field_taxonomies( isset( $config['fields'] ) ? $config['fields'] : array() )
			);

			if ( isset( $persisted_groups[ $group_id ] ) ) {
				$selected_groups[] = $group_id;
				if ( isset( $runtime_groups[ $group_id ] ) && $this->is_local_json_enabled() ) {
					$warnings[] = sprintf(
						/* translators: %s: stable Meta Box group ID. */
						__( 'Local JSON is enabled for Meta Box group "%s"; its registered definition takes precedence over the database copy and should be reviewed before syncing.', 'admin-site-enhancements' ),
						$group_id
					);
				}
			} else {
				$runtime_only[] = $group_id;
			}
		}

		if ( ! empty( $selected_groups ) ) {
			// The transferable definition is a Meta Box Builder post. The
			// destination needs Builder active to register the `meta-box` CPT
			// and turn its stored configuration back into a live meta box.
			$field_resolution['required_extensions'][] = 'meta-box-builder';
		}

		if ( ! empty( $runtime_only ) ) {
			$source_label = $this->is_local_json_enabled() ? 'Local JSON' : 'PHP';
			$warnings[]   = sprintf(
				/* translators: 1: source type, 2: comma-separated group IDs. */
				__( 'Meta Box groups from %1$s (%2$s) are registered for the selected post types but have no database definition to transfer.', 'admin-site-enhancements' ),
				$source_label,
				implode( ', ', array_map( 'sanitize_text_field', $runtime_only ) )
			);
		}

		$selected_groups = $this->normalize_list( $selected_groups );
		$taxonomy_slugs   = $this->normalize_list( $taxonomy_slugs );
		$definition_data  = $this->resolve_meta_box_definitions( $selected_post_types, $taxonomy_slugs );
		$selected_post_type_definitions = $definition_data['post_types'];
		$selected_taxonomy_definitions  = $definition_data['taxonomies'];
		$taxonomy_slugs = $this->normalize_list(
			array_merge(
				$taxonomy_slugs,
				$definition_data['taxonomy_slugs']
			)
		);
		$warnings = array_merge( $warnings, $definition_data['warnings'] );
		if ( ! empty( $selected_post_type_definitions ) || ! empty( $selected_taxonomy_definitions ) ) {
			$field_resolution['required_extensions'][] = 'mb-custom-post-type';
		}
		$content_post_ids = $this->get_post_ids_by_types( $selected_post_types );
		$provider_term_ids = $this->collect_provider_term_ids(
			$content_post_ids,
			$field_resolution['field_schema']
		);

		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Terms' ) ) {
			return new WP_Error(
				'posts_terms_resolver_missing',
				__( 'The guided Posts taxonomy resolver is not available.', 'admin-site-enhancements' )
			);
		}

		$taxonomy_mode = empty( $taxonomy_slugs ) ? 'all' : 'selected';
		$term_resolver = new ASENHA_Site_Backup_Sync_Scoped_Terms();
		$term_scope    = $term_resolver->resolve_for_scope(
			'selected',
			$selected_post_types,
			array(),
			array(),
			$taxonomy_mode,
			$taxonomy_slugs,
			$sync_id,
			$provider_term_ids
		);
		if ( is_wp_error( $term_scope ) ) {
			return $term_scope;
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Media' ) ) {
			return new WP_Error(
				'posts_media_resolver_missing',
				__( 'The guided Posts media resolver is not available.', 'admin-site-enhancements' )
			);
		}

		$media_resolver = new ASENHA_Site_Backup_Sync_Scoped_Media();
		$media_scope    = $media_resolver->resolve_for_post_types(
			'selected',
			$selected_post_types,
			$sync_id,
			array(
				'provider'     => $this->get_id(),
				'field_schema' => $field_resolution['field_schema'],
				'field_names'  => $field_resolution['field_names'],
				'term_ids'     => isset( $term_scope['term_ids'] ) ? (array) $term_scope['term_ids'] : array(),
			)
		);
		if ( is_wp_error( $media_scope ) ) {
			return $media_scope;
		}

		$term_ids           = $this->normalize_ids( isset( $term_scope['term_ids'] ) ? $term_scope['term_ids'] : array() );
		$term_taxonomy_ids  = $this->normalize_ids( isset( $term_scope['term_taxonomy_ids'] ) ? $term_scope['term_taxonomy_ids'] : array() );
		$attachment_ids     = $this->normalize_ids( isset( $media_scope['attachment_ids'] ) ? $media_scope['attachment_ids'] : array() );
		$relative_paths     = $this->normalize_paths( isset( $media_scope['relative_paths'] ) ? $media_scope['relative_paths'] : array() );
		$relationship_data  = $this->collect_relationship_warnings(
			$content_post_ids,
			$field_resolution['field_schema'],
			$selected_post_types
		);
		$warnings            = array_merge( $warnings, $relationship_data['warnings'] );
		$warnings            = array_merge( $warnings, $field_resolution['unsupported_warnings'] );

		$required_tables = array( 'posts', 'postmeta' );
		if ( ! empty( $taxonomy_slugs ) || ! empty( $term_ids ) ) {
			$required_tables = array_merge(
				$required_tables,
				array( 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' )
			);
		}

		$database_post_types = array_merge( $selected_post_types, array( 'revision', 'attachment' ) );
		if ( ! empty( $selected_groups ) ) {
			$database_post_types[] = self::DEFINITION_POST_TYPE;
		}
		if ( ! empty( $selected_post_type_definitions ) ) {
			$database_post_types[] = self::CUSTOM_POST_TYPE_DEFINITION_POST_TYPE;
		}
		if ( ! empty( $selected_taxonomy_definitions ) ) {
			$database_post_types[] = self::CUSTOM_TAXONOMY_DEFINITION_POST_TYPE;
		}
		$database_post_types = $this->normalize_list( $database_post_types );

		$field_value_count = $this->count_field_value_rows(
			$content_post_ids,
			$field_resolution['field_schema'],
			'postmeta',
			'post_id'
		);
		$definition_count = count( $selected_groups )
			+ $field_resolution['field_count']
			+ count( $selected_post_type_definitions )
			+ count( $selected_taxonomy_definitions );
		$counts = array(
			'posts'                       => count( $content_post_ids ),
			'revisions'                   => $this->count_revisions_for_posts( $content_post_ids ),
			'postmeta'                    => $this->count_rows_for_ids( $this->get_wp_table( 'postmeta' ), 'post_id', $content_post_ids ),
			'taxonomies'                  => count( $taxonomy_slugs ),
			'terms'                       => count( $term_ids ),
			'term_taxonomy'               => count( $term_taxonomy_ids ),
			'termmeta'                    => $this->count_rows_for_ids( $this->get_wp_table( 'termmeta' ), 'term_id', $term_ids ),
			'meta_box_definitions'           => $definition_count,
			'meta_box_field_groups'          => count( $selected_groups ),
			'meta_box_fields'                => $field_resolution['field_count'],
			'meta_box_post_type_definitions' => count( $selected_post_type_definitions ),
			'meta_box_taxonomy_definitions'  => count( $selected_taxonomy_definitions ),
			'meta_box_field_values'          => $field_value_count,
			'meta_box_relationships'         => $relationship_data['count'],
			'attachments'                    => count( $attachment_ids ),
			'media_files'                    => count( $relative_paths ),
		);

		if ( ! empty( $content_post_ids ) ) {
			$warnings[] = __( 'User records are not included; Meta Box post and user references retain their source IDs.', 'admin-site-enhancements' );
		}

		$provider_scope = array(
			'provider'                 => $this->get_id(),
			'definition_post_types'    => array_filter(
				array(
					self::DEFINITION_POST_TYPE                  => $selected_groups,
					self::CUSTOM_POST_TYPE_DEFINITION_POST_TYPE => $selected_post_type_definitions,
					self::CUSTOM_TAXONOMY_DEFINITION_POST_TYPE  => $selected_taxonomy_definitions,
				)
			),
			'excluded_post_types'      => array( 'mb-relationship', 'mb-settings-page' ),
			'group_keys'               => $selected_groups,
			'post_type_keys'           => $selected_post_type_definitions,
			'taxonomy_keys'            => $selected_taxonomy_definitions,
			'field_types'              => $field_resolution['field_types'],
			'field_names'              => $field_resolution['field_names'],
			'field_names_by_key'       => $field_resolution['field_names_by_key'],
			'field_schema'              => $field_resolution['field_schema'],
			'taxonomies'               => $taxonomy_slugs,
			'requires_aio'              => $this->has_aio_only_extension( $field_resolution['required_extensions'] ),
			'required_extensions'       => array_values( array_unique( $field_resolution['required_extensions'] ) ),
			'required_field_types'      => array_values( array_unique( $field_resolution['required_field_types'] ) ),
			'definition_counts'         => array(
				'groups'     => count( $selected_groups ),
				'fields'     => $field_resolution['field_count'],
				'post_types' => count( $selected_post_type_definitions ),
				'taxonomies' => count( $selected_taxonomy_definitions ),
			),
		);

		$warnings = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_text_field', $warnings )
				)
			)
		);

		$scope = array(
			'version'             => 1,
			'provider'            => $this->get_id(),
			'selected_post_types' => $selected_post_types,
			'content_post_types'  => $selected_post_types,
			'database_post_types' => $database_post_types,
			'selected_tables'     => array_values( array_unique( $required_tables ) ),
			'taxonomies'          => $taxonomy_slugs,
			'definitions'         => array(
				'meta_box'            => $selected_groups,
				'meta_box_post_types' => $selected_post_type_definitions,
				'meta_box_taxonomies' => $selected_taxonomy_definitions,
			),
			'provider_scope'      => $provider_scope,
			'term_scope'          => array(
				'term_taxonomy_ids' => $term_taxonomy_ids,
				'term_ids'          => $term_ids,
			),
			'media_scope'         => array(
				'attachment_ids' => $attachment_ids,
				'relative_paths' => $relative_paths,
			),
			'capabilities'        => array(
				'requires_meta_box'     => true,
				'requires_aio'          => $this->has_aio_only_extension( $field_resolution['required_extensions'] ),
				'required_extensions'   => array_values( array_unique( $field_resolution['required_extensions'] ) ),
				'required_field_types'  => array_values( array_unique( $field_resolution['required_field_types'] ) ),
				'source'                => $this->get_capabilities(),
			),
			'counts'              => $counts,
			'warnings'            => $warnings,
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
	 * Validate destination Meta Box capability metadata.
	 *
	 * @param array $scope       Resolved provider scope.
	 * @param array $destination Destination capability metadata.
	 * @return true|WP_Error
	 */
	public function validate_destination_capabilities( $scope, $destination = array() ) {
		$destination = is_array( $destination ) ? $destination : array();
		if ( isset( $destination[ $this->get_id() ] ) && is_array( $destination[ $this->get_id() ] ) ) {
			$capabilities = $destination[ $this->get_id() ];
		} elseif ( isset( $destination['installed'] ) ) {
			$capabilities = $destination;
		} else {
			$capabilities = array();
		}

		if ( empty( $capabilities['installed'] ) ) {
			return new WP_Error(
				'meta_box_destination_missing',
				__( 'Guided Meta Box Posts sync requires Meta Box Lite or Meta Box AIO to be active on the destination site.', 'admin-site-enhancements' )
			);
		}

		$provider_scope = isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] ) ? $scope['provider_scope'] : array();
		$requires_aio   = ! empty( $provider_scope['requires_aio'] );
		if ( $requires_aio && empty( $capabilities['aio'] ) ) {
			return new WP_Error(
				'meta_box_destination_aio_required',
				__( 'The selected Meta Box scope uses AIO field extensions. Activate Meta Box AIO on the destination before syncing.', 'admin-site-enhancements' )
			);
		}

		$available_extensions = $this->normalize_list( isset( $capabilities['extensions'] ) ? $capabilities['extensions'] : array() );
		foreach ( isset( $provider_scope['required_extensions'] ) ? (array) $provider_scope['required_extensions'] : array() as $extension ) {
			$extension = sanitize_key( $extension );
			if ( '' !== $extension && ! in_array( $extension, $available_extensions, true ) ) {
				return new WP_Error(
					'meta_box_destination_extension_missing',
					sprintf(
						/* translators: %s: Meta Box extension slug. */
						__( 'The destination Meta Box installation is missing the required extension "%s".', 'admin-site-enhancements' ),
						$extension
					)
				);
			}
		}

		$required_types  = $this->normalize_list( isset( $provider_scope['required_field_types'] ) ? $provider_scope['required_field_types'] : array() );
		$available_types = $this->normalize_list( isset( $capabilities['field_types'] ) ? $capabilities['field_types'] : array() );
		foreach ( $required_types as $required_type ) {
			if ( ! in_array( $required_type, $available_types, true ) ) {
				return new WP_Error(
					'meta_box_destination_field_type_missing',
					sprintf(
						/* translators: %s: Meta Box field type. */
						__( 'The destination Meta Box installation does not provide the required field type "%s".', 'admin-site-enhancements' ),
						$required_type
					)
				);
			}
		}

		return true;
	}

	/**
	 * Repair recognized Meta Box media values after attachment transfer.
	 *
	 * @param array $scope             Resolved Meta Box scope.
	 * @param array $attachment_id_map Source attachment ID to destination ID map.
	 * @return array
	 */
	public function repair_media_references( $scope, $attachment_id_map ) {
		global $wpdb;

		$attachment_id_map = $this->normalize_attachment_id_map( $attachment_id_map );
		$result            = array(
			'updated'      => 0,
			'rows_scanned' => 0,
			'unresolved'   => 0,
			'warnings'     => array(),
		);

		$provider_scope = isset( $scope['provider_scope'] ) && is_array( $scope['provider_scope'] ) ? $scope['provider_scope'] : array();
		$field_schema   = isset( $provider_scope['field_schema'] ) && is_array( $provider_scope['field_schema'] ) ? $provider_scope['field_schema'] : array();
		$media_schema   = $this->get_media_root_schema( $field_schema );
		if ( empty( $media_schema ) || empty( $wpdb->postmeta ) ) {
			return $result;
		}

		$post_types = isset( $scope['content_post_types'] ) ? (array) $scope['content_post_types'] : ( isset( $scope['selected_post_types'] ) ? (array) $scope['selected_post_types'] : array() );
		$post_ids   = $this->get_post_ids_by_types( $this->normalize_list( $post_types ) );
		$rows       = $this->get_meta_rows_by_keys( $post_ids, array_keys( $media_schema ), 'postmeta', 'post_id' );

		foreach ( $rows as $row ) {
			$meta_key = isset( $row['meta_key'] ) ? sanitize_key( $row['meta_key'] ) : '';
			if ( '' === $meta_key || ! isset( $media_schema[ $meta_key ] ) ) {
				continue;
			}

			$result['rows_scanned']++;
			$unresolved = 0;
			$changed    = false;
			$raw_value  = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
			$repaired   = $this->repair_media_value(
				$raw_value,
				$media_schema[ $meta_key ],
				$attachment_id_map,
				$unresolved,
				$changed
			);
			$result['unresolved'] += $unresolved;

			if ( ! $changed ) {
				continue;
			}

			$updated = $wpdb->update(
				$wpdb->postmeta,
				array( 'meta_value' => $repaired ),
				array( 'meta_id' => absint( $row['meta_id'] ) ),
				array( '%s' ),
				array( '%d' )
			);
			if ( false !== $updated ) {
				$result['updated']++;
			}
		}

		if ( $result['unresolved'] > 0 ) {
			$result['warnings'][] = sprintf(
				/* translators: %d: unresolved Meta Box media IDs. */
				__( '%d recognized Meta Box media references could not be remapped because their source attachments were not transferred.', 'admin-site-enhancements' ),
				$result['unresolved']
			);
		}

		return $result;
	}

	/**
	 * Resolve database-backed Meta Box Custom Post Types and taxonomies.
	 *
	 * Meta Box AIO stores Builder definitions as published posts whose
	 * post_content is a JSON configuration. The post_name is the stable
	 * database identity used by the guided database worker.
	 *
	 * @param string[] $selected_post_types Selected content post types.
	 * @param string[] $taxonomy_slugs      Taxonomies already discovered from
	 *                                      registered post types and fields.
	 * @return array
	 */
	private function resolve_meta_box_definitions( $selected_post_types, $taxonomy_slugs ) {
		$selected_post_types = $this->normalize_list( $selected_post_types );
		$taxonomy_slugs      = $this->normalize_list( $taxonomy_slugs );
		$warnings             = array();
		$post_type_keys       = array();
		$taxonomy_keys        = array();
		$resolved_taxonomies  = array();

		$post_type_definitions = $this->get_persisted_definition_posts( self::CUSTOM_POST_TYPE_DEFINITION_POST_TYPE );
		foreach ( $selected_post_types as $selected_post_type ) {
			$definition_key = '';
			foreach ( $post_type_definitions as $key => $definition ) {
				$config_slug = isset( $definition['config']['slug'] ) ? sanitize_key( $definition['config']['slug'] ) : '';
				if ( $selected_post_type === $key || ( '' !== $config_slug && $selected_post_type === $config_slug ) ) {
					$definition_key = $key;
					break;
				}
			}

			if ( '' !== $definition_key ) {
				$post_type_keys[] = $definition_key;
			} elseif ( ! $this->is_builtin_post_type( $selected_post_type ) ) {
				$warnings[] = sprintf(
					/* translators: %s: Meta Box post type slug. */
					__( 'Meta Box post type "%s" has no published database definition; PHP/runtime registration cannot be transferred by guided Posts sync.', 'admin-site-enhancements' ),
					$selected_post_type
				);
			}
		}

		$taxonomy_definitions = $this->get_persisted_definition_posts( self::CUSTOM_TAXONOMY_DEFINITION_POST_TYPE );
		foreach ( $taxonomy_definitions as $key => $definition ) {
			$config      = isset( $definition['config'] ) && is_array( $definition['config'] ) ? $definition['config'] : array();
			$config_slug = isset( $config['slug'] ) ? sanitize_key( $config['slug'] ) : '';
			$types       = $this->normalize_list(
				array_merge(
					isset( $config['types'] ) ? (array) $config['types'] : array(),
					isset( $config['object_types'] ) ? (array) $config['object_types'] : array(),
					isset( $config['post_types'] ) ? (array) $config['post_types'] : array()
				)
			);
			$matches_slug = in_array( $key, $taxonomy_slugs, true ) || ( '' !== $config_slug && in_array( $config_slug, $taxonomy_slugs, true ) );
			$matches_type = ! empty( array_intersect( $types, $selected_post_types ) );
			if ( ! $matches_slug && ! $matches_type ) {
				continue;
			}

			$taxonomy_keys[] = $key;
			$resolved_taxonomies[] = '' !== $config_slug ? $config_slug : $key;
		}

		foreach ( $taxonomy_slugs as $taxonomy_slug ) {
			if ( in_array( $taxonomy_slug, $resolved_taxonomies, true ) || $this->is_builtin_taxonomy( $taxonomy_slug ) ) {
				continue;
			}

			$warnings[] = sprintf(
				/* translators: %s: Meta Box taxonomy slug. */
				__( 'Meta Box taxonomy "%s" has no published database definition; PHP/runtime registration cannot be transferred by guided Posts sync.', 'admin-site-enhancements' ),
				$taxonomy_slug
			);
		}

		return array(
			'post_types'      => $this->normalize_list( $post_type_keys ),
			'taxonomies'      => $this->normalize_list( $taxonomy_keys ),
			'taxonomy_slugs'  => $this->normalize_list( $resolved_taxonomies ),
			'warnings'        => $warnings,
		);
	}

	/**
	 * Return published Meta Box definition posts keyed by post_name.
	 *
	 * @param string $post_type Definition post type.
	 * @return array
	 */
	private function get_persisted_definition_posts( $post_type ) {
		$definitions = array();
		$post_type   = sanitize_key( $post_type );
		if ( '' === $post_type || ! post_type_exists( $post_type ) ) {
			return $definitions;
		}

		$posts = get_posts(
			array(
				'post_type'        => $post_type,
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
		foreach ( (array) $posts as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				continue;
			}

			$config = $this->parse_meta_box_definition_config( $post );
			$key    = sanitize_key( isset( $post->post_name ) ? $post->post_name : '' );
			if ( '' === $key && isset( $config['slug'] ) ) {
				$key = sanitize_key( $config['slug'] );
			}
			if ( '' === $key ) {
				continue;
			}

			$definitions[ $key ] = array(
				'config' => $config,
				'post'   => $post,
			);
		}

		return $definitions;
	}

	/**
	 * Decode a Meta Box definition post's stored configuration.
	 *
	 * AIO currently stores the JSON configuration in post_content. The
	 * postmeta fallbacks keep the resolver compatible with older Builder
	 * versions and fixtures that persisted settings separately.
	 *
	 * @param object $post Definition post.
	 * @return array
	 */
	private function parse_meta_box_definition_config( $post ) {
		$raw_content = isset( $post->post_content ) ? trim( (string) $post->post_content ) : '';
		if ( '' !== $raw_content ) {
			$json = function_exists( 'wp_unslash' ) ? wp_unslash( $raw_content ) : $raw_content;
			$config = json_decode( $json, true );
			if ( is_array( $config ) ) {
				return $config;
			}

			$config = json_decode( html_entity_decode( $json, ENT_QUOTES, 'UTF-8' ), true );
			if ( is_array( $config ) ) {
				return $config;
			}
		}

		foreach ( array( 'settings', 'meta_box' ) as $meta_key ) {
			$meta = get_post_meta( absint( $post->ID ), $meta_key, true );
			$meta = maybe_unserialize( $meta );
			if ( is_array( $meta ) ) {
				return $meta;
			}
		}

		return array();
	}

	/**
	 * Determine whether a post type is a WordPress built-in.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private function is_builtin_post_type( $post_type ) {
		$object = get_post_type_object( $post_type );
		return is_object( $object ) && ! empty( $object->_builtin );
	}

	/**
	 * Determine whether a taxonomy is a WordPress built-in.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	private function is_builtin_taxonomy( $taxonomy ) {
		if ( in_array( sanitize_key( $taxonomy ), array( 'category', 'post_tag' ), true ) ) {
			return true;
		}
		if ( ! function_exists( 'get_taxonomy' ) ) {
			return false;
		}

		$object = get_taxonomy( $taxonomy );
		return is_object( $object ) && ! empty( $object->_builtin );
	}

	/**
	 * Return persisted Builder groups keyed by stable post_name.
	 *
	 * @return array
	 */
	private function get_persisted_groups() {
		$groups = array();
		if ( ! post_type_exists( self::DEFINITION_POST_TYPE ) ) {
			return $groups;
		}

		$posts = get_posts(
			array(
				'posts_per_page'   => -1,
				'post_type'        => self::DEFINITION_POST_TYPE,
				'post_status'      => 'publish',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);

		foreach ( (array) $posts as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				continue;
			}

			$key = sanitize_key( (string) $post->post_name );
			if ( '' === $key ) {
				continue;
			}

			$config = get_post_meta( $post->ID, 'meta_box', true );
			$settings = get_post_meta( $post->ID, 'settings', true );
			$fields = get_post_meta( $post->ID, 'fields', true );
			if ( ! is_array( $config ) || empty( $config ) ) {
				$config = $this->parse_builder_config( $post, $settings, $fields );
			}
			if ( ! is_array( $config ) || empty( $config ) ) {
				continue;
			}

			$config['id'] = $key;
			if ( is_array( $settings ) && empty( $config['post_types'] ) && ! empty( $settings['post_types'] ) ) {
				$config['post_types'] = $settings['post_types'];
			}

			$groups[ $key ] = array(
				'config'  => $config,
				'post'    => $post,
				'source'  => 'database',
			);
		}

		return $groups;
	}

	/**
	 * Return persisted and currently registered groups.
	 *
	 * @return array
	 */
	private function get_all_groups() {
		$groups = $this->get_persisted_groups();
		foreach ( $this->get_runtime_groups() as $key => $runtime_group ) {
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = $runtime_group;
			} elseif ( $this->is_local_json_enabled() ) {
				// Meta Box Local JSON is the effective definition source when
				// enabled. Keep the persisted group discoverable separately so
				// resolve_scope() can still transfer its database post, but use
				// the runtime schema for inventory and value/media discovery.
				$groups[ $key ] = $runtime_group;
			}
		}
		return $groups;
	}

	/**
	 * Return currently registered post groups, including PHP/Local JSON groups.
	 *
	 * @return array
	 */
	private function get_runtime_groups() {
		$groups = array();
		if ( ! function_exists( 'rwmb_get_registry' ) ) {
			return $groups;
		}

		try {
			$registry = rwmb_get_registry( 'meta_box' );
			$boxes    = is_object( $registry ) && method_exists( $registry, 'get_by' )
				? $registry->get_by( array( 'object_type' => 'post' ) )
				: array();
		} catch ( Throwable $e ) {
			$boxes = array();
		}

		foreach ( (array) $boxes as $box ) {
			if ( ! is_object( $box ) || ! is_array( $box->meta_box ) ) {
				continue;
			}

			$config = $box->meta_box;
			$key    = sanitize_key( isset( $config['id'] ) ? $config['id'] : ( isset( $box->id ) ? $box->id : '' ) );
			if ( '' === $key || isset( $groups[ $key ] ) ) {
				continue;
			}

			$groups[ $key ] = array(
				'config' => $config,
				'post'   => null,
				'source' => 'runtime',
			);
		}

		return $groups;
	}

	/**
	 * Parse raw Builder settings when normalized meta_box postmeta is absent.
	 *
	 * @param object $post     Builder post.
	 * @param mixed  $settings Raw settings.
	 * @param mixed  $fields   Raw fields.
	 * @return array
	 */
	private function parse_builder_config( $post, $settings, $fields ) {
		$settings = is_array( $settings ) ? $settings : array();
		$fields   = is_array( $fields ) ? $fields : array();

		if ( class_exists( 'MBBParser\\Parsers\\MetaBox' ) ) {
			try {
				$parser = new MBBParser\Parsers\MetaBox(
					array(
						'fields'     => $fields,
						'settings'   => $settings,
						'post_title' => isset( $post->post_title ) ? (string) $post->post_title : '',
						'post_name'  => isset( $post->post_name ) ? (string) $post->post_name : '',
					)
				);
				$parser->parse();
				$config = $parser->get_settings();
				return is_array( $config ) ? $config : array();
			} catch ( Throwable $e ) {
				// Fall through to the minimal raw representation.
			}
		}

		if ( empty( $fields ) ) {
			return array();
		}

		$settings['fields'] = $fields;
		return $settings;
	}

	/**
	 * Resolve matching field groups and build a normalized field schema.
	 *
	 * @param array $groups               Meta Box groups.
	 * @param array $selected_post_types Selected post types.
	 * @return array
	 */
	private function resolve_field_schema( $groups, $selected_post_types ) {
		$result = array(
			'groups'               => array(),
			'field_schema'         => array(),
			'field_types'          => array(),
			'field_names'          => array(
				'media'              => array(),
				'taxonomy'           => array(),
				'taxonomy_advanced'  => array(),
				'relationship'       => array(),
			),
			'field_names_by_key'   => array(),
			'field_count'          => 0,
			'required_extensions'  => array(),
			'required_field_types' => array(),
			'warnings'             => array(),
			'unsupported_warnings' => array(),
		);

		foreach ( (array) $groups as $group_id => $group ) {
			$config = isset( $group['config'] ) && is_array( $group['config'] ) ? $group['config'] : array();
			$post_types = $this->normalize_list(
				isset( $config['post_types'] ) ? $config['post_types'] : ( isset( $config['pages'] ) ? $config['pages'] : array() )
			);
			if ( empty( array_intersect( $post_types, $selected_post_types ) ) ) {
				continue;
			}

			$group_id = sanitize_key( $group_id );
			if ( '' === $group_id ) {
				continue;
			}
			$result['groups'][ $group_id ] = $group;
			$group_storage_type = sanitize_key( isset( $config['storage_type'] ) ? $config['storage_type'] : '' );
			if ( in_array( $group_storage_type, array( 'custom_table', 'relationships_table' ), true ) ) {
				$result['unsupported_warnings'][] = sprintf(
					/* translators: 1: field group ID, 2: storage type. */
					__( 'Meta Box field group "%1$s" uses unsupported storage "%2$s"; its custom-table/relationship values are excluded from guided Posts sync.', 'admin-site-enhancements' ),
					$group_id,
					$group_storage_type
				);
				if ( 'custom_table' === $group_storage_type ) {
					$result['required_extensions'][] = 'mb-custom-table';
				}
			}
			$fields = isset( $config['fields'] ) && is_array( $config['fields'] ) ? $config['fields'] : array();
			foreach ( $fields as $field ) {
				$this->add_field_to_schema(
					$field,
					$result['field_schema'],
					$result,
					'',
					isset( $config['storage_type'] ) ? $config['storage_type'] : ''
				);
			}
		}

		foreach ( $result['field_schema'] as $key => $field ) {
			$result['field_schema'][ $key ] = $this->annotate_field_schema( $field );
		}

		$result['field_names'] = array_map(
			function( $names ) {
				return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $names ) ) ) );
			},
			$result['field_names']
		);

		return $result;
	}

	/**
	 * Add one field and its descendants to the field schema.
	 *
	 * @param mixed  $field         Raw field.
	 * @param array  $schema        Root schema, by reference.
	 * @param array  $result        Resolution result, by reference.
	 * @param string $root_id       Root field ID.
	 * @param string $storage_type  Inherited storage type.
	 * @return void
	 */
	private function add_field_to_schema( $field, &$schema, &$result, $root_id = '', $storage_type = '' ) {
		$node = $this->build_field_schema_node( $field, $result, $storage_type );
		if ( empty( $node ) ) {
			return;
		}
		if ( '' === $root_id ) {
			if ( '' !== (string) $node['id'] ) {
				$schema[ $node['id'] ] = $node;
			} elseif ( ! empty( $node['fields'] ) ) {
				$schema = array_merge( $schema, $node['fields'] );
			}
			return;
		}
		if ( ! isset( $schema[ $root_id ] ) ) {
			$schema[ $root_id ] = array(
				'id'     => $root_id,
				'fields' => array(),
			);
		}
		if ( '' !== (string) $node['id'] ) {
			$schema[ $root_id ]['fields'][ $node['id'] ] = $node;
		} else {
			$schema[ $root_id ]['fields'] = array_merge( $schema[ $root_id ]['fields'], $node['fields'] );
		}
		return;

	}

	/**
	 * Build one field schema node and its descendants.
	 *
	 * @param mixed  $field        Raw field.
	 * @param array  $result       Resolution result, by reference.
	 * @param string $storage_type Inherited storage type.
	 * @return array
	 */
	private function build_field_schema_node( $field, &$result, $storage_type = '' ) {
		if ( is_string( $field ) ) {
			$field = array(
				'id'   => $field,
				'name' => $field,
				'type' => 'text',
			);
		}
		if ( ! is_array( $field ) ) {
			return array();
		}

		$type = sanitize_key( isset( $field['type'] ) ? $field['type'] : 'text' );
		$id   = sanitize_key( isset( $field['id'] ) ? $field['id'] : ( isset( $field['name'] ) ? $field['name'] : '' ) );
		$child_storage_type = sanitize_key( isset( $field['storage_type'] ) ? $field['storage_type'] : $storage_type );
		$node = array(
			'id'                => $id,
			'type'              => $type,
			'clone'             => ! empty( $field['clone'] ),
			'clone_as_multiple' => ! empty( $field['clone_as_multiple'] ),
			'multiple'         => ! empty( $field['multiple'] ),
			'save_field'       => ! isset( $field['save_field'] ) || ! empty( $field['save_field'] ),
			'storage_type'     => $child_storage_type,
			'taxonomy'         => $this->normalize_list( isset( $field['taxonomy'] ) ? $field['taxonomy'] : array() ),
			'fields'           => array(),
		);

		if ( '' !== $id && ! in_array( $type, self::LAYOUT_FIELD_TYPES, true ) ) {
			$result['field_count']++;
			$result['field_types'][ $id ]        = $type;
			$result['field_names_by_key'][ $id ] = $id;
			$result['required_field_types'][]    = $type;

			if ( in_array( $type, self::MEDIA_FIELD_TYPES, true ) ) {
				$result['field_names']['media'][] = $id;
			}
			if ( 'taxonomy' === $type ) {
				$result['field_names']['taxonomy'][] = $id;
			}
			if ( in_array( $type, self::ADVANCED_TAXONOMY_FIELD_TYPES, true ) ) {
				$result['field_names']['taxonomy_advanced'][] = $id;
			}
			if ( in_array( $type, self::RELATIONSHIP_FIELD_TYPES, true ) ) {
				$result['field_names']['relationship'][] = $id;
			}
		}

		if ( 'group' === $type ) {
			$result['required_extensions'][] = 'meta-box-group';
		}
		if ( 'relationship' === $type ) {
			$result['required_extensions'][] = 'mb-relationships';
			$result['unsupported_warnings'][] = sprintf(
				/* translators: %s: field ID. */
				__( 'Meta Box Relationships field "%s" uses relationship-table storage; its relationship rows are excluded from guided Posts sync.', 'admin-site-enhancements' ),
				$id
			);
		}
		if ( '' !== $id && ( 'custom_table' === $child_storage_type || 'relationships_table' === $child_storage_type ) ) {
			$result['unsupported_warnings'][] = sprintf(
				/* translators: %1$s: field ID, %2$s: storage type. */
				__( 'Meta Box field "%1$s" uses unsupported storage "%2$s"; its values are not included in guided Posts sync.', 'admin-site-enhancements' ),
				$id,
				$child_storage_type
			);
			if ( 'custom_table' === $child_storage_type ) {
				$result['required_extensions'][] = 'mb-custom-table';
			} elseif ( 'relationships_table' === $child_storage_type ) {
				$result['required_extensions'][] = 'mb-relationships';
			}
		}

		$children = isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : array();
		foreach ( $children as $child ) {
			$child_node = $this->build_field_schema_node( $child, $result, $child_storage_type );
			if ( empty( $child_node ) ) {
				continue;
			}
			if ( '' !== (string) $child_node['id'] ) {
				$node['fields'][ $child_node['id'] ] = $child_node;
			} elseif ( ! empty( $child_node['fields'] ) ) {
				$node['fields'] = array_merge( $node['fields'], $child_node['fields'] );
			}
		}

		if ( in_array( $type, self::LAYOUT_FIELD_TYPES, true ) ) {
			$node['id'] = '';
		}

		return $node;
	}

	/**
	 * Mark recursive schema capabilities used by media/term/relationship walkers.
	 *
	 * @param array $field Field schema.
	 * @return array
	 */
	private function annotate_field_schema( $field ) {
		$field = is_array( $field ) ? $field : array();
		$children = array();
		foreach ( isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : array() as $key => $child ) {
			$children[ $key ] = $this->annotate_field_schema( $child );
		}
		$field['fields'] = $children;
		$field['contains_media'] = in_array( isset( $field['type'] ) ? $field['type'] : '', self::MEDIA_FIELD_TYPES, true );
		$field['contains_taxonomy_advanced'] = in_array( isset( $field['type'] ) ? $field['type'] : '', self::ADVANCED_TAXONOMY_FIELD_TYPES, true );
		$field['contains_relationship'] = in_array( isset( $field['type'] ) ? $field['type'] : '', self::RELATIONSHIP_FIELD_TYPES, true );

		foreach ( $children as $child ) {
			$field['contains_media']              = $field['contains_media'] || ! empty( $child['contains_media'] );
			$field['contains_taxonomy_advanced']  = $field['contains_taxonomy_advanced'] || ! empty( $child['contains_taxonomy_advanced'] );
			$field['contains_relationship']       = $field['contains_relationship'] || ! empty( $child['contains_relationship'] );
		}

		return $field;
	}

	/**
	 * Get root field schema nodes that contain media.
	 *
	 * @param array $schema Field schema.
	 * @return array
	 */
	private function get_media_root_schema( $schema ) {
		$media = array();
		foreach ( (array) $schema as $key => $field ) {
			if ( is_array( $field ) && ! empty( $field['contains_media'] ) ) {
				$media[ sanitize_key( $key ) ] = $field;
			}
		}
		return $media;
	}

	/**
	 * Collect provider-specific taxonomy IDs from postmeta.
	 *
	 * @param int[]  $post_ids Post IDs.
	 * @param array  $schema   Root field schema.
	 * @return int[]
	 */
	private function collect_provider_term_ids( $post_ids, $schema ) {
		$advanced_schema = array();
		foreach ( (array) $schema as $key => $field ) {
			if ( is_array( $field ) && ! empty( $field['contains_taxonomy_advanced'] ) ) {
				$advanced_schema[ sanitize_key( $key ) ] = $field;
			}
		}
		if ( empty( $advanced_schema ) ) {
			return array();
		}

		$rows = $this->get_meta_rows_by_keys( $post_ids, array_keys( $advanced_schema ), 'postmeta', 'post_id' );
		$ids  = array();
		foreach ( $rows as $row ) {
			$key = isset( $row['meta_key'] ) ? sanitize_key( $row['meta_key'] ) : '';
			if ( isset( $advanced_schema[ $key ] ) ) {
				$ids = array_merge(
					$ids,
					$this->collect_ids_from_field_value(
						isset( $row['meta_value'] ) ? $row['meta_value'] : '',
						$advanced_schema[ $key ],
						'taxonomy'
					)
				);
			}
		}

		return $this->normalize_ids( $ids );
	}

	/**
	 * Collect relationship references and warnings.
	 *
	 * @param int[]  $post_ids             Selected content IDs.
	 * @param array  $schema               Root field schema.
	 * @param array  $selected_post_types Selected post types.
	 * @return array
	 */
	private function collect_relationship_warnings( $post_ids, $schema, $selected_post_types ) {
		$relationship_schema = array();
		foreach ( (array) $schema as $key => $field ) {
			if ( is_array( $field ) && ! empty( $field['contains_relationship'] ) ) {
				$relationship_schema[ sanitize_key( $key ) ] = $field;
			}
		}
		if ( empty( $relationship_schema ) ) {
			return array( 'count' => 0, 'warnings' => array() );
		}

		$rows   = $this->get_meta_rows_by_keys( $post_ids, array_keys( $relationship_schema ), 'postmeta', 'post_id' );
		$counts = array();
		$outside = array();
		$total  = 0;
		foreach ( $rows as $row ) {
			$key = isset( $row['meta_key'] ) ? sanitize_key( $row['meta_key'] ) : '';
			if ( ! isset( $relationship_schema[ $key ] ) ) {
				continue;
			}
			$references = $this->collect_ids_from_field_value(
				isset( $row['meta_value'] ) ? $row['meta_value'] : '',
				$relationship_schema[ $key ],
				'relationship'
			);
			foreach ( $references as $reference ) {
				$total++;
				$counts[ $key ] = isset( $counts[ $key ] ) ? $counts[ $key ] + 1 : 1;
				$type = $this->get_relationship_type( $relationship_schema[ $key ], $key );
				if ( 'user' === $type || ! in_array( get_post_type( $reference ), $selected_post_types, true ) || ! in_array( $reference, $post_ids, true ) ) {
					$outside[ $key ] = isset( $outside[ $key ] ) ? $outside[ $key ] + 1 : 1;
				}
			}
		}

		$warnings = array();
		foreach ( $counts as $key => $count ) {
			$type = $this->get_relationship_type( $relationship_schema[ $key ], $key );
			$external = isset( $outside[ $key ] ) ? $outside[ $key ] : 0;
			$warnings[] = sprintf(
				/* translators: 1: field type, 2: field ID, 3: reference count, 4: external count. */
				__( 'Meta Box %1$s field "%2$s" contains %3$d reference(s); %4$d point outside the selected scope and retain their IDs.', 'admin-site-enhancements' ),
				$type,
				$key,
				$count,
				$external
			);
		}

		return array(
			'count'    => $total,
			'warnings' => $warnings,
		);
	}

	/**
	 * Walk a field value and collect IDs for one dependency category.
	 *
	 * @param mixed  $raw_value Value.
	 * @param array  $field     Field schema.
	 * @param string $category  taxonomy|relationship.
	 * @return int[]
	 */
	private function collect_ids_from_field_value( $raw_value, $field, $category ) {
		$field = is_array( $field ) ? $field : array();
		$value = maybe_unserialize( $raw_value );
		if ( is_string( $value ) ) {
			$json = json_decode( $value, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $json ) ) {
				$value = $json;
			}
		}

		$type = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : '';
		$is_target = ( 'taxonomy' === $category && in_array( $type, self::ADVANCED_TAXONOMY_FIELD_TYPES, true ) )
			|| ( 'relationship' === $category && in_array( $type, self::RELATIONSHIP_FIELD_TYPES, true ) );
		if ( $is_target ) {
			return $this->extract_positive_ids( $value );
		}

		$children = isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : array();
		if ( empty( $children ) ) {
			return array();
		}

		$values = ! empty( $field['clone'] ) ? (array) $value : array( $value );
		$ids = array();
		foreach ( $values as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			foreach ( $children as $child_id => $child ) {
				$child_value = array_key_exists( $child_id, $item ) ? $item[ $child_id ] : '';
				$ids = array_merge( $ids, $this->collect_ids_from_field_value( $child_value, $child, $category ) );
			}
		}

		return $ids;
	}

	/**
	 * Get media values from a field tree, used by the scoped media resolver.
	 *
	 * This method is public so the resolver can use the provider's field schema
	 * without duplicating Meta Box's nested storage rules.
	 *
	 * @param mixed $raw_value Raw stored value.
	 * @param array $field     Field schema.
	 * @return int[]
	 */
	public function extract_media_ids( $raw_value, $field ) {
		$field = is_array( $field ) ? $field : array();
		$value = maybe_unserialize( $raw_value );
		if ( is_string( $value ) ) {
			$json = json_decode( $value, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $json ) ) {
				$value = $json;
			}
		}

		$type = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : '';
		if ( in_array( $type, self::MEDIA_FIELD_TYPES, true ) ) {
			return $this->extract_media_scalar_or_array( $value );
		}

		$children = isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : array();
		if ( empty( $children ) ) {
			return array();
		}

		$values = ! empty( $field['clone'] ) ? (array) $value : array( $value );
		$ids = array();
		foreach ( $values as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			foreach ( $children as $child_id => $child ) {
				if ( array_key_exists( $child_id, $item ) ) {
					$ids = array_merge( $ids, $this->extract_media_ids( $item[ $child_id ], $child ) );
				}
			}
		}

		return $ids;
	}

	/**
	 * Return the relationship type represented by a root field.
	 *
	 * @param array  $field Field schema.
	 * @param string $key   Field key.
	 * @return string
	 */
	private function get_relationship_type( $field, $key ) {
		$type = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'post';
		if ( 'user' === $type || false !== strpos( $key, 'user' ) ) {
			return 'user';
		}
		return $type ? $type : 'post';
	}

	/**
	 * Repair media IDs in one stored Meta Box value.
	 *
	 * @param string $raw_value          Raw database value.
	 * @param array  $field              Field schema.
	 * @param array  $attachment_id_map  Source-to-destination attachment map.
	 * @param int    $unresolved         Unresolved count, by reference.
	 * @param bool   $changed            Changed flag, by reference.
	 * @return string
	 */
	private function repair_media_value( $raw_value, $field, $attachment_id_map, &$unresolved, &$changed ) {
		$unresolved = 0;
		$changed    = false;
		$is_serialized = function_exists( 'is_serialized' ) && is_serialized( $raw_value );
		$value         = maybe_unserialize( $raw_value );
		$is_json       = false;
		if ( is_string( $value ) && ! $is_serialized ) {
			$json = json_decode( $value, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $json ) ) {
				$value   = $json;
				$is_json = true;
			}
		}

		$repaired = $this->repair_media_node( $value, $field, $attachment_id_map, $unresolved, $changed );
		if ( ! $changed ) {
			return (string) $raw_value;
		}

		if ( $is_json ) {
			return (string) wp_json_encode( $repaired );
		}
		if ( $is_serialized || is_array( $repaired ) || is_object( $repaired ) ) {
			return (string) maybe_serialize( $repaired );
		}
		return is_scalar( $repaired ) ? (string) $repaired : (string) $raw_value;
	}

	/**
	 * Recursively repair only media nodes in a field schema.
	 *
	 * @param mixed $value              Decoded value.
	 * @param array $field              Field schema.
	 * @param array $attachment_id_map  Attachment map.
	 * @param int   $unresolved         Unresolved count, by reference.
	 * @param bool  $changed            Changed flag, by reference.
	 * @return mixed
	 */
	private function repair_media_node( $value, $field, $attachment_id_map, &$unresolved, &$changed ) {
		$field = is_array( $field ) ? $field : array();
		$type  = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : '';
		if ( in_array( $type, self::MEDIA_FIELD_TYPES, true ) ) {
			return $this->repair_media_scalar_or_array( $value, $attachment_id_map, $unresolved, $changed );
		}

		$children = isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : array();
		if ( empty( $children ) ) {
			return $value;
		}

		$values = ! empty( $field['clone'] ) ? (array) $value : array( $value );
		foreach ( $values as $index => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			foreach ( $children as $child_id => $child ) {
				if ( array_key_exists( $child_id, $item ) ) {
					$item[ $child_id ] = $this->repair_media_node( $item[ $child_id ], $child, $attachment_id_map, $unresolved, $changed );
				}
			}
			if ( ! empty( $field['clone'] ) ) {
				$value[ $index ] = $item;
			} else {
				$value = $item;
			}
		}

		return $value;
	}

	/**
	 * Repair scalar/array attachment IDs.
	 *
	 * @param mixed $value              Value.
	 * @param array $attachment_id_map Attachment map.
	 * @param int   $unresolved         Unresolved count, by reference.
	 * @param bool  $changed            Changed flag, by reference.
	 * @return mixed
	 */
	private function repair_media_scalar_or_array( $value, $attachment_id_map, &$unresolved, &$changed, $value_key = null ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$key_string = is_string( $key ) ? strtolower( $key ) : '';
				if ( is_int( $key ) || ctype_digit( (string) $key ) || in_array( $key_string, array( 'id', 'attachment_id', 'attach_id', 'url', 'src', 'file', 'image' ), true ) || is_array( $child ) ) {
					$value[ $key ] = $this->repair_media_scalar_or_array( $child, $attachment_id_map, $unresolved, $changed, $key );
				}
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			return $value;
		}
		$key_string = is_string( $value_key ) ? strtolower( $value_key ) : '';
		$key_is_id  = null === $value_key || is_int( $value_key ) || ctype_digit( (string) $value_key ) || in_array( $key_string, array( 'id', 'attachment_id', 'attach_id', 'image' ), true );
		$key_is_url = null === $value_key || is_int( $value_key ) || ctype_digit( (string) $value_key ) || in_array( $key_string, array( 'url', 'src', 'file', 'image' ), true );
		if ( is_string( $value ) && preg_match( '/^\s*\d+(?:\s*,\s*\d+)*\s*$/', $value ) ) {
			if ( ! $key_is_id ) {
				return $value;
			}
			$parts = preg_split( '/\s*,\s*/', trim( $value ) );
			foreach ( $parts as $index => $part ) {
				$source_id = absint( $part );
				if ( $source_id <= 0 ) {
					continue;
				}
				if ( isset( $attachment_id_map[ $source_id ] ) ) {
					$changed    = true;
					$parts[ $index ] = (string) absint( $attachment_id_map[ $source_id ] );
				} else {
					$unresolved++;
				}
			}
			return implode( ',', $parts );
		}
		if ( is_string( $value ) && $key_is_url && ! ctype_digit( $value ) ) {
			return $this->repair_media_url( $value, $attachment_id_map, $unresolved, $changed );
		}
		if ( is_string( $value ) && ! ctype_digit( $value ) ) {
			return $value;
		}
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $value;
		}
		if ( ! $key_is_id ) {
			return $value;
		}

		$source_id = absint( $value );
		if ( $source_id <= 0 ) {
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
	 * Replace an upload URL when its source attachment was remapped.
	 *
	 * @param string $value              Candidate URL or URL-bearing string.
	 * @param array  $attachment_id_map  Source-to-destination attachment map.
	 * @param int    $unresolved         Unresolved count, by reference.
	 * @param bool   $changed            Changed flag, by reference.
	 * @return string
	 */
	private function repair_media_url( $value, $attachment_id_map, &$unresolved, &$changed ) {
		$value = (string) $value;
		if ( '' === $value || ! function_exists( 'attachment_url_to_postid' ) ) {
			return $value;
		}

		$candidate = trim( $value );
		$candidate = rtrim( $candidate, '.,;:!?)]}' );
		$candidate = preg_replace( '/\?.*$/', '', $candidate );
		$source_id = absint( attachment_url_to_postid( $candidate ) );
		if ( $source_id <= 0 || ! isset( $attachment_id_map[ $source_id ] ) ) {
			if ( $source_id > 0 ) {
				$unresolved++;
			}
			return $value;
		}

		$destination_id = absint( $attachment_id_map[ $source_id ] );
		$destination_url = function_exists( 'wp_get_attachment_url' )
			? (string) wp_get_attachment_url( $destination_id )
			: '';
		if ( '' === $destination_url ) {
			return $value;
		}

		$changed = true;
		return str_replace( $candidate, $destination_url, $value );
	}

	/**
	 * Extract media IDs from scalar/array values.
	 *
	 * @param mixed $value     Value.
	 * @param mixed $value_key Optional parent key for associative media data.
	 * @return int[]
	 */
	private function extract_media_scalar_or_array( $value, $value_key = null ) {
		if ( is_array( $value ) ) {
			$ids = array();
			foreach ( $value as $key => $child ) {
				$key_string = is_string( $key ) ? strtolower( $key ) : '';
				if ( is_array( $child ) ) {
					$ids = array_merge( $ids, $this->extract_media_scalar_or_array( $child, $key ) );
				} elseif ( is_int( $key ) || ctype_digit( (string) $key ) || in_array( $key_string, array( 'id', 'attachment_id', 'attach_id', 'url', 'src', 'file', 'image' ), true ) ) {
					$ids = array_merge( $ids, $this->extract_media_scalar_or_array( $child, $key ) );
				}
			}
			return $ids;
		}
		if ( is_numeric( $value ) ) {
			$key_string = is_string( $value_key ) ? strtolower( $value_key ) : '';
			if ( null !== $value_key && ! is_int( $value_key ) && ! ctype_digit( (string) $value_key ) && ! in_array( $key_string, array( 'id', 'attachment_id', 'attach_id', 'image' ), true ) ) {
				return array();
			}
			return array( absint( $value ) );
		}
		if ( is_string( $value ) ) {
			$key_string = is_string( $value_key ) ? strtolower( $value_key ) : '';
			$is_numeric_list = preg_match( '/^\s*\d+(?:\s*,\s*\d+)*\s*$/', $value );
			$is_id_key       = null === $value_key || is_int( $value_key ) || ctype_digit( (string) $value_key ) || in_array( $key_string, array( 'id', 'attachment_id', 'attach_id', 'image' ), true );
			$is_url_key      = null === $value_key || is_int( $value_key ) || ctype_digit( (string) $value_key ) || in_array( $key_string, array( 'url', 'src', 'file', 'image' ), true );
			if ( $is_numeric_list ) {
				if ( ! $is_id_key ) {
					return array();
				}
				return array_values( array_filter( array_map( 'absint', preg_split( '/\s*,\s*/', trim( $value ) ) ) ) );
			}
			if ( ! $is_url_key ) {
				return array();
			}
			return $this->resolve_attachment_ids_in_string( $value );
		}
		return array();
	}

	/**
	 * Extract positive integer IDs from a decoded value.
	 *
	 * @param mixed $value Value.
	 * @return int[]
	 */
	private function extract_positive_ids( $value ) {
		if ( is_array( $value ) ) {
			$ids = array();
			foreach ( $value as $child ) {
				$ids = array_merge( $ids, $this->extract_positive_ids( $child ) );
			}
			return $ids;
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
	 * Resolve upload URLs in a string to attachment IDs.
	 *
	 * @param string $text Candidate string.
	 * @return int[]
	 */
	private function resolve_attachment_ids_in_string( $text ) {
		$text = (string) $text;
		if ( '' === $text || ! function_exists( 'wp_get_upload_dir' ) ) {
			return array();
		}

		$uploads  = wp_get_upload_dir();
		$base_url = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		if ( '' === $base_url || ! function_exists( 'attachment_url_to_postid' ) ) {
			return array();
		}

		$ids = array();
		$pattern = preg_quote( $base_url, '/' );
		if ( preg_match_all( '/' . $pattern . '\/[^\s"\'<>)]+/i', $text, $matches ) ) {
			foreach ( array_unique( $matches[0] ) as $url ) {
					$url = rtrim( (string) $url, '.,;:!?)]}' );
					$url = preg_replace( '/\?.*$/', '', $url );
				$id = attachment_url_to_postid( $url );
				if ( $id <= 0 ) {
					$stripped = preg_replace( '/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $url );
					if ( is_string( $stripped ) && $stripped !== $url ) {
						$id = attachment_url_to_postid( $stripped );
					}
				}
				if ( $id > 0 ) {
					$ids[] = absint( $id );
				}
			}
		}

		return $ids;
	}

	/**
	 * Get field taxonomy settings recursively.
	 *
	 * @param array $fields Field list.
	 * @return string[]
	 */
	private function get_field_taxonomies( $fields ) {
		$taxonomies = array();
		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type = sanitize_key( isset( $field['type'] ) ? $field['type'] : '' );
			if ( 'taxonomy' === $type || in_array( $type, self::ADVANCED_TAXONOMY_FIELD_TYPES, true ) ) {
				$taxonomies = array_merge( $taxonomies, $this->normalize_list( isset( $field['taxonomy'] ) ? $field['taxonomy'] : array() ) );
			}
			if ( ! empty( $field['fields'] ) ) {
				$taxonomies = array_merge( $taxonomies, $this->get_field_taxonomies( $field['fields'] ) );
			}
		}
		return $this->normalize_list( $taxonomies );
	}

	/**
	 * Count values stored under selected root field keys.
	 *
	 * @param int[]  $object_ids Object IDs.
	 * @param array  $schema     Root field schema.
	 * @param string $table_type postmeta or termmeta.
	 * @param string $id_column  Foreign key column.
	 * @return int
	 */
	private function count_field_value_rows( $object_ids, $schema, $table_type, $id_column ) {
		$keys = array();
		foreach ( (array) $schema as $key => $field ) {
			if ( is_array( $field ) && ! empty( $field['save_field'] ) ) {
				$keys[] = sanitize_key( $key );
			}
		}
		return count( $this->get_meta_rows_by_keys( $object_ids, $keys, $table_type, $id_column ) );
	}

	/**
	 * Query exact metadata keys for selected objects.
	 *
	 * @param int[]    $object_ids Object IDs.
	 * @param string[] $keys       Metadata keys.
	 * @param string   $table_type postmeta or termmeta.
	 * @param string   $id_column  Foreign key column.
	 * @return array
	 */
	private function get_meta_rows_by_keys( $object_ids, $keys, $table_type, $id_column ) {
		global $wpdb;

		$object_ids = $this->normalize_ids( $object_ids );
		$keys       = $this->normalize_list( $keys );
		if ( empty( $object_ids ) || empty( $keys ) ) {
			return array();
		}

		$table = 'termmeta' === $table_type ? $wpdb->termmeta : $wpdb->postmeta;
		if ( empty( $table ) ) {
			return array();
		}

		$rows = array();
		foreach ( array_chunk( $object_ids, self::IDS_CHUNK ) as $id_chunk ) {
			$id_placeholders  = implode( ', ', array_fill( 0, count( $id_chunk ), '%d' ) );
			$key_placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
			$args             = array_merge( $id_chunk, $keys );
			$sql              = "SELECT meta_id, {$id_column}, meta_key, meta_value FROM {$table} WHERE {$id_column} IN ({$id_placeholders}) AND meta_key IN ({$key_placeholders})";
			$rows             = array_merge(
				$rows,
				(array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			);
		}

		return $rows;
	}

	/**
	 * Normalize a provider scope field map and return only safe media roots.
	 *
	 * @param array $field_schema Root field schema.
	 * @return array
	 */
	private function get_media_root_names( $field_schema ) {
		return array_keys( $this->get_media_root_schema( $field_schema ) );
	}

	/**
	 * Normalize an attachment ID map.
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
	 * Normalize positive IDs.
	 *
	 * @param mixed $values Raw values.
	 * @return int[]
	 */
	private function normalize_ids( $values ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $values ) ) ) );
	}

	/**
	 * Normalize slug/string lists, including CSV values.
	 *
	 * @param mixed $values Raw values.
	 * @return string[]
	 */
	private function normalize_list( $values ) {
		if ( is_string( $values ) ) {
			$values = preg_split( '/\s*,\s*/', $values );
		}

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
	 * Normalize uploads-relative paths.
	 *
	 * @param mixed $paths Candidate paths.
	 * @return string[]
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
	 * Determine whether Meta Box is active.
	 *
	 * @return bool
	 */
	private function is_meta_box_available() {
		return defined( 'META_BOX_LITE_DIR' )
			|| defined( 'META_BOX_AIO_DIR' )
			|| function_exists( 'rwmb_get_registry' )
			|| class_exists( 'RWMB_Core' )
			|| ( function_exists( 'post_type_exists' ) && post_type_exists( self::DEFINITION_POST_TYPE ) );
	}

	/**
	 * Determine whether Meta Box AIO is active.
	 *
	 * @return bool
	 */
	private function is_aio_available() {
		return defined( 'META_BOX_AIO_DIR' ) || class_exists( 'MBAIO\\Loader' );
	}

	/**
	 * Get enabled AIO extension slugs.
	 *
	 * @return string[]
	 */
	private function get_enabled_extensions() {
		if ( ! $this->is_aio_available() ) {
			// Meta Box Lite bundles Builder, Relationships, and REST API.
			return array( 'meta-box-builder', 'mb-relationships', 'mb-rest-api' );
		}

		$option = get_option( 'meta_box_aio', array() );
		$extensions = is_array( $option ) && isset( $option['extensions'] ) ? $option['extensions'] : array();
		return $this->normalize_list( $extensions );
	}

	/**
	 * Determine whether a selected scope needs an AIO-only extension.
	 *
	 * @param array $extensions Required extension slugs.
	 * @return bool
	 */
	private function has_aio_only_extension( $extensions ) {
		return ! empty( array_intersect( self::AIO_ONLY_EXTENSIONS, $this->normalize_list( $extensions ) ) );
	}

	/**
	 * Get the loaded Meta Box version.
	 *
	 * @return string
	 */
	private function get_version() {
		if ( defined( 'RWMB_VER' ) ) {
			return sanitize_text_field( RWMB_VER );
		}
		return '';
	}

	/**
	 * Return known field types available to the current package.
	 *
	 * @param bool $is_aio Whether AIO is active.
	 * @return string[]
	 */
	private function get_supported_field_types( $is_aio ) {
		$types = array(
			'text',
			'textarea',
			'email',
			'number',
			'url',
			'password',
			'checkbox',
			'checkbox_list',
			'radio',
			'select',
			'select_advanced',
			'button_group',
			'image_select',
			'switch',
			'wysiwyg',
			'autocomplete',
			'color',
			'background',
			'datetime',
			'date',
			'time',
			'slider',
			'range',
			'key_value',
			'oembed',
			'map',
			'google_map',
			'open_street_map',
			'file',
			'file_input',
			'file_upload',
			'file_advanced',
			'image',
			'image_upload',
			'image_advanced',
			'single_image',
			'background',
			'video',
			'post',
			'post_advanced',
			'user',
			'user_advanced',
			'relationship',
			'hidden',
			'text_list',
			'fieldset_text',
			'map',
			'osm',
			'sidebar',
			'image_select',
			'taxonomy',
			'taxonomy_advanced',
		);

		if ( $is_aio ) {
			$types[] = 'group';
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * Count posts for a post type.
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
	 * Get selected content IDs.
	 *
	 * @param array $post_types Post types.
	 * @return int[]
	 */
	private function get_post_ids_by_types( $post_types ) {
		global $wpdb;
		$post_types = $this->normalize_list( $post_types );
		if ( empty( $post_types ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$sql = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) ORDER BY ID ASC",
			$post_types
		);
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
	 * Count rows linked to selected IDs.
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
			$args         = $chunk;
			$column       = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column );
			$where        = "{$column} IN ({$placeholders})";
			foreach ( (array) $extra_where as $key => $value ) {
				$key    = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $key );
				$where .= " AND {$key} = %s";
				$args[] = (string) $value;
			}
			$total += absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		}

		return $total;
	}

	/**
	 * Get a core WordPress table.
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
	 * Check whether Local JSON is enabled.
	 *
	 * @return bool
	 */
	private function is_local_json_enabled() {
		if ( ! class_exists( 'MBB\\LocalJson' ) || ! method_exists( 'MBB\\LocalJson', 'is_enabled' ) ) {
			return false;
		}

		try {
			return (bool) MBB\LocalJson::is_enabled();
		} catch ( Throwable $e ) {
			return false;
		}
	}
}
