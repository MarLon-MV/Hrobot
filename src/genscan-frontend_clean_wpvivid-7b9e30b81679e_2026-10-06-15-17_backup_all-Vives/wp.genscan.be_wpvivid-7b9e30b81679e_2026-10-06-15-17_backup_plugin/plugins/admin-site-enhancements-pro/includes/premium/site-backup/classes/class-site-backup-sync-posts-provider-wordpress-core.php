<?php
/**
 * Site Backup WordPress Core Posts Sync Provider.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Composed provider for native WordPress Posts and Pages.
 *
 * Native content is resolved by this class while attached ASE, ACF, and Meta
 * Box data is delegated to the existing provider implementations. The
 * resulting graph keeps one top-level provider ID and stores contributor
 * scopes for the database and media pipelines.
 */
class ASENHA_Site_Backup_Sync_Posts_Provider_WordPress_Core implements ASENHA_Site_Backup_Sync_Posts_Provider_Interface {

	/**
	 * Maximum number of IDs in a prepared SQL expression.
	 *
	 * @var int
	 */
	const IDS_CHUNK = 500;

	/**
	 * Providers that can attach fields to native content.
	 *
	 * @var array<string,object>
	 */
	private $attached_providers = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$providers = array(
			'ase_cct'  => 'ASENHA_Site_Backup_Sync_Posts_Provider_ASE_CCT',
			'acf'      => 'ASENHA_Site_Backup_Sync_Posts_Provider_ACF',
			'meta_box' => 'ASENHA_Site_Backup_Sync_Posts_Provider_Meta_Box',
		);

		foreach ( $providers as $provider_id => $class_name ) {
			if ( ! class_exists( $class_name ) ) {
				continue;
			}

			$provider = new $class_name();
			if ( $provider instanceof ASENHA_Site_Backup_Sync_Posts_Attached_Provider_Interface ) {
				$this->attached_providers[ $provider_id ] = $provider;
			}
		}
	}

	/**
	 * Get the provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'wordpress_core';
	}

	/**
	 * Get core and attached-provider capability metadata.
	 *
	 * @return array
	 */
	public function get_capabilities() {
		$capabilities = array(
			'installed'    => true,
			'core'         => true,
			'contributors' => array(),
		);

		foreach ( $this->attached_providers as $provider_id => $provider ) {
			if ( ! method_exists( $provider, 'get_capabilities' ) ) {
				continue;
			}

			$provider_capabilities = $provider->get_capabilities();
			if ( is_array( $provider_capabilities ) ) {
				$capabilities['contributors'][ $provider_id ] = $provider_capabilities;
				if ( 'ase_cct' === $provider_id && array_key_exists( 'custom_content_types', $provider_capabilities ) ) {
					$capabilities['custom_content_types'] = (bool) $provider_capabilities['custom_content_types'];
				}
			}
		}

		return $capabilities;
	}

	/**
	 * Return exactly the native Page and Post inventory.
	 *
	 * @return array
	 */
	public function get_inventory() {
		$inventory = array();

		foreach ( array( 'post', 'page' ) as $post_type ) {
			if ( ! post_type_exists( $post_type ) ) {
				continue;
			}

			$post_type_object = get_post_type_object( $post_type );
			$name             = $post_type;
			if ( $post_type_object && isset( $post_type_object->labels->name ) && '' !== (string) $post_type_object->labels->name ) {
				$name = (string) $post_type_object->labels->name;
			}

			$inventory[] = array(
				'provider'       => $this->get_id(),
				'provider_label' => 'WordPress Core',
				'slug'           => $post_type,
				'name'           => sanitize_text_field( $name ),
				'post_count'     => $this->count_posts_by_type( $post_type ),
				'taxonomies'     => $this->normalize_slugs( (array) get_object_taxonomies( $post_type, 'names' ) ),
				'edition'        => 'WordPress Core',
				'version'        => defined( 'WP_VERSION' ) ? sanitize_text_field( WP_VERSION ) : '',
			);
		}

		return $inventory;
	}

	/**
	 * Resolve native content and all attached provider contributions.
	 *
	 * @param array  $selected_post_types Selected native post types.
	 * @param string $sync_id              Optional sync ID.
	 * @param bool   $include_details      Whether to include IDs and paths.
	 * @return array|WP_Error
	 */
	public function resolve_scope( $selected_post_types, $sync_id = '', $include_details = true ) {
		$selected_post_types = $this->normalize_slugs( $selected_post_types );
		$selected_post_types = array_values( array_unique( $selected_post_types ) );
		$unknown             = array_values( array_diff( $selected_post_types, array( 'post', 'page' ) ) );

		if ( empty( $selected_post_types ) ) {
			return new WP_Error(
				'posts_scope_empty',
				__( 'Please select at least one WordPress Core post type.', 'admin-site-enhancements' )
			);
		}

		if ( ! empty( $unknown ) ) {
			return new WP_Error(
				'posts_scope_invalid_type',
				sprintf(
					/* translators: %s: comma-separated post type slugs. */
					__( 'WordPress Core Posts sync only supports Pages and Posts: %s.', 'admin-site-enhancements' ),
					implode( ', ', $unknown )
				),
				array( 'post_types' => $unknown )
			);
		}

		foreach ( $selected_post_types as $post_type ) {
			if ( ! post_type_exists( $post_type ) ) {
				return new WP_Error(
					'posts_scope_invalid_type',
					sprintf(
						/* translators: %s: post type slug. */
						__( 'The selected WordPress Core post type is not available: %s.', 'admin-site-enhancements' ),
						$post_type
					)
				);
			}
		}

		$sync_id        = sanitize_text_field( (string) $sync_id );
		$fragments      = array();
		$taxonomy_slugs = array();

		foreach ( $selected_post_types as $post_type ) {
			$taxonomy_slugs = array_merge( $taxonomy_slugs, (array) get_object_taxonomies( $post_type, 'names' ) );
		}

		foreach ( $this->attached_providers as $provider_id => $provider ) {
			$attached_post_types = $provider->get_attached_post_types( $selected_post_types );
			$attached_post_types = $this->normalize_slugs( $attached_post_types );
			if ( empty( $attached_post_types ) ) {
				continue;
			}

			$fragment_sync_id = '' !== $sync_id ? $sync_id . '-' . sanitize_key( $provider_id ) : '';
			$fragment         = $provider->resolve_attached_scope( $attached_post_types, $fragment_sync_id, $include_details );
			if ( is_wp_error( $fragment ) ) {
				return $fragment;
			}
			if ( ! is_array( $fragment ) || empty( $fragment ) ) {
				continue;
			}

			$fragment['provider']              = sanitize_key( $provider_id );
			$fragment['content_post_types']   = $attached_post_types;
			$fragment['selected_post_types']  = $attached_post_types;
			$fragments[ $provider_id ]        = $fragment;
			$taxonomy_slugs                   = array_merge( $taxonomy_slugs, isset( $fragment['taxonomies'] ) ? (array) $fragment['taxonomies'] : array() );
		}

		$taxonomy_slugs = $this->normalize_slugs( $taxonomy_slugs );
		$term_scope     = $this->resolve_term_scope( $selected_post_types, $taxonomy_slugs, $sync_id );
		if ( is_wp_error( $term_scope ) ) {
			return $term_scope;
		}

		$term_ids = isset( $term_scope['term_ids'] ) ? $this->normalize_ids( $term_scope['term_ids'] ) : array();
		$media_scope = $this->resolve_media_scope( $selected_post_types, $term_ids, $sync_id );
		if ( is_wp_error( $media_scope ) ) {
			return $media_scope;
		}

		$term_scope  = $this->merge_term_scopes( $term_scope, $fragments );
		$media_scope = $this->merge_media_scopes( $media_scope, $fragments );

		$definitions       = $this->merge_definitions( $fragments );
		$database_types    = $this->merge_database_types( $selected_post_types, $fragments, $definitions );
		$selected_tables   = $this->get_selected_tables( $taxonomy_slugs, $definitions, $fragments );
		$content_post_ids  = $this->get_post_ids_by_types( $selected_post_types );
		$counts            = $this->build_counts( $content_post_ids, $taxonomy_slugs, $term_scope, $media_scope, $definitions, $fragments );
		$warnings          = $this->build_warnings( $fragments, $content_post_ids );
		$provider_scope    = $this->build_provider_scope( $fragments );
		$capabilities      = $this->build_scope_capabilities( $fragments );

		$scope = array(
			'version'            => 1,
			'provider'           => $this->get_id(),
			'selected_post_types'=> $selected_post_types,
			'content_post_types' => $selected_post_types,
			'database_post_types'=> $database_types,
			'selected_tables'    => $selected_tables,
			'taxonomies'         => $taxonomy_slugs,
			'definitions'        => $definitions,
			'provider_scope'     => $provider_scope,
			'term_scope'         => $term_scope,
			'media_scope'        => $media_scope,
			'capabilities'       => $capabilities,
			'counts'              => $counts,
			'warnings'           => $warnings,
		);

		if ( ! $include_details ) {
			$scope['term_scope'] = array(
				'term_taxonomy_count' => count( isset( $term_scope['term_taxonomy_ids'] ) ? (array) $term_scope['term_taxonomy_ids'] : array() ),
				'term_count'          => count( isset( $term_scope['term_ids'] ) ? (array) $term_scope['term_ids'] : array() ),
			);
			$scope['media_scope'] = array(
				'attachment_count' => count( isset( $media_scope['attachment_ids'] ) ? (array) $media_scope['attachment_ids'] : array() ),
				'file_count'       => count( isset( $media_scope['relative_paths'] ) ? (array) $media_scope['relative_paths'] : array() ),
			);
		}

		return $scope;
	}

	/**
	 * Validate every detected contributor against destination capabilities.
	 *
	 * @param array $scope       Resolved composite scope.
	 * @param array $destination Destination capability payload.
	 * @return true|WP_Error
	 */
	public function validate_destination_capabilities( $scope, $destination = array() ) {
		$scope       = is_array( $scope ) ? $scope : array();
		$destination = is_array( $destination ) ? $destination : array();
		$fragments   = isset( $scope['provider_scope']['contributors'] ) && is_array( $scope['provider_scope']['contributors'] )
			? $scope['provider_scope']['contributors']
			: array();

		foreach ( array( 'acf', 'meta_box' ) as $provider_id ) {
			if ( empty( $fragments[ $provider_id ] ) || ! isset( $this->attached_providers[ $provider_id ] ) ) {
				continue;
			}

			$provider_destination = $this->get_destination_provider_capabilities( $destination, $provider_id );
			$fragment_scope       = array(
				'provider'       => $provider_id,
				'content_post_types' => isset( $fragments[ $provider_id ]['content_post_types'] ) ? (array) $fragments[ $provider_id ]['content_post_types'] : array(),
				'provider_scope' => $fragments[ $provider_id ],
			);
			$check = $this->attached_providers[ $provider_id ]->validate_destination_capabilities( $fragment_scope, $provider_destination );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}

		$definitions = isset( $scope['definitions'] ) && is_array( $scope['definitions'] ) ? $scope['definitions'] : array();
		if ( ! empty( $definitions['cfgroup'] ) || ! empty( $definitions['ctax'] ) ) {
			$ase_destination = $this->get_destination_provider_capabilities( $destination, 'ase_cct' );
			if ( isset( $destination['custom_content_types'] ) ) {
				$ase_destination['custom_content_types'] = (bool) $destination['custom_content_types'];
			}
			if ( isset( $this->attached_providers['ase_cct'] ) && method_exists( $this->attached_providers['ase_cct'], 'validate_destination_capabilities' ) ) {
				$check = $this->attached_providers['ase_cct']->validate_destination_capabilities(
					array( 'definitions' => array( 'cfgroup' => (array) $definitions['cfgroup'], 'ctax' => (array) $definitions['ctax'] ) ),
					$ase_destination
				);
				if ( is_wp_error( $check ) ) {
					return $check;
				}
			}
		}

		return true;
	}

	/**
	 * Repair ACF and Meta Box media references after attachment remapping.
	 *
	 * @param array $scope             Resolved composite scope.
	 * @param array $attachment_id_map Source attachment ID to destination ID map.
	 * @return array
	 */
	public function repair_media_references( $scope, $attachment_id_map ) {
		$result = array(
			'updated'      => 0,
			'rows_scanned' => 0,
			'unresolved'   => 0,
			'warnings'     => array(),
		);
		$contributors = isset( $scope['provider_scope']['contributors'] ) && is_array( $scope['provider_scope']['contributors'] )
			? $scope['provider_scope']['contributors']
			: array();

		foreach ( array( 'acf', 'meta_box' ) as $provider_id ) {
			if ( empty( $contributors[ $provider_id ] ) || ! isset( $this->attached_providers[ $provider_id ] ) ) {
				continue;
			}

			$provider_scope = $contributors[ $provider_id ];
			$provider_scope['provider'] = $provider_id;
			$fragment_scope = array(
				'provider'            => $provider_id,
				'content_post_types'  => isset( $provider_scope['content_post_types'] ) ? (array) $provider_scope['content_post_types'] : ( isset( $scope['content_post_types'] ) ? (array) $scope['content_post_types'] : array() ),
				'selected_post_types' => isset( $provider_scope['content_post_types'] ) ? (array) $provider_scope['content_post_types'] : ( isset( $scope['content_post_types'] ) ? (array) $scope['content_post_types'] : array() ),
				'provider_scope'      => $provider_scope,
			);
			$repair = $this->attached_providers[ $provider_id ]->repair_media_references( $fragment_scope, $attachment_id_map );
			if ( is_wp_error( $repair ) ) {
				$result['warnings'][] = $repair->get_error_message();
				continue;
			}
			if ( ! is_array( $repair ) ) {
				continue;
			}

			$result['updated']      += isset( $repair['updated'] ) ? absint( $repair['updated'] ) : 0;
			$result['rows_scanned'] += isset( $repair['rows_scanned'] ) ? absint( $repair['rows_scanned'] ) : 0;
			$result['unresolved']   += isset( $repair['unresolved'] ) ? absint( $repair['unresolved'] ) : 0;
			$result['warnings']      = array_merge( $result['warnings'], isset( $repair['warnings'] ) ? (array) $repair['warnings'] : array() );
		}

		$result['warnings'] = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $result['warnings'] ) ) ) );
		return $result;
	}

	/**
	 * Resolve generic taxonomy dependencies.
	 *
	 * @param array  $post_types  Selected post types.
	 * @param array  $taxonomies  Selected taxonomy slugs.
	 * @param string $sync_id     Sync ID.
	 * @return array|WP_Error
	 */
	private function resolve_term_scope( $post_types, $taxonomies, $sync_id ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Terms' ) ) {
			return new WP_Error(
				'posts_terms_resolver_missing',
				__( 'The guided Posts taxonomy resolver is not available.', 'admin-site-enhancements' )
			);
		}

		$resolver = new ASENHA_Site_Backup_Sync_Scoped_Terms();
		return $resolver->resolve_for_scope(
			'selected',
			$post_types,
			array(),
			array(),
			empty( $taxonomies ) ? 'all' : 'selected',
			$taxonomies,
			'' !== $sync_id ? $sync_id . '-terms' : ''
		);
	}

	/**
	 * Resolve generic native-content media.
	 *
	 * @param array  $post_types Selected post types.
	 * @param array  $term_ids   Selected term IDs.
	 * @param string $sync_id    Sync ID.
	 * @return array|WP_Error
	 */
	private function resolve_media_scope( $post_types, $term_ids, $sync_id ) {
		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Media' ) ) {
			return new WP_Error(
				'posts_media_resolver_missing',
				__( 'The guided Posts media resolver is not available.', 'admin-site-enhancements' )
			);
		}

		$resolver = new ASENHA_Site_Backup_Sync_Scoped_Media();
		return $resolver->resolve_for_post_types(
			'selected',
			$post_types,
			'' !== $sync_id ? $sync_id . '-core' : '',
			array( 'term_ids' => $term_ids )
		);
	}

	/**
	 * Merge term scopes without double-counting shared rows.
	 *
	 * @param array $base      Generic term scope.
	 * @param array $fragments Contributor scopes.
	 * @return array
	 */
	private function merge_term_scopes( $base, $fragments ) {
		$term_taxonomy_ids = isset( $base['term_taxonomy_ids'] ) ? $this->normalize_ids( $base['term_taxonomy_ids'] ) : array();
		$term_ids          = isset( $base['term_ids'] ) ? $this->normalize_ids( $base['term_ids'] ) : array();

		foreach ( $fragments as $fragment ) {
			$term_scope = isset( $fragment['term_scope'] ) && is_array( $fragment['term_scope'] ) ? $fragment['term_scope'] : array();
			$term_taxonomy_ids = array_merge( $term_taxonomy_ids, $this->normalize_ids( isset( $term_scope['term_taxonomy_ids'] ) ? $term_scope['term_taxonomy_ids'] : array() ) );
			$term_ids          = array_merge( $term_ids, $this->normalize_ids( isset( $term_scope['term_ids'] ) ? $term_scope['term_ids'] : array() ) );
		}

		$term_taxonomy_ids = array_values( array_unique( $term_taxonomy_ids ) );
		$term_ids          = array_values( array_unique( $term_ids ) );
		return array(
			'term_taxonomy_ids' => $term_taxonomy_ids,
			'term_ids'          => $term_ids,
		);
	}

	/**
	 * Merge media scopes without double-counting attachments or paths.
	 *
	 * @param array $base      Generic media scope.
	 * @param array $fragments Contributor scopes.
	 * @return array
	 */
	private function merge_media_scopes( $base, $fragments ) {
		$attachment_ids = isset( $base['attachment_ids'] ) ? $this->normalize_ids( $base['attachment_ids'] ) : array();
		$relative_paths = isset( $base['relative_paths'] ) ? $this->normalize_paths( $base['relative_paths'] ) : array();

		foreach ( $fragments as $fragment ) {
			$media_scope    = isset( $fragment['media_scope'] ) && is_array( $fragment['media_scope'] ) ? $fragment['media_scope'] : array();
			$attachment_ids = array_merge( $attachment_ids, $this->normalize_ids( isset( $media_scope['attachment_ids'] ) ? $media_scope['attachment_ids'] : array() ) );
			$relative_paths = array_merge( $relative_paths, $this->normalize_paths( isset( $media_scope['relative_paths'] ) ? $media_scope['relative_paths'] : array() ) );
		}

		return array(
			'attachment_ids' => array_values( array_unique( $attachment_ids ) ),
			'relative_paths' => array_values( array_unique( $relative_paths ) ),
		);
	}

	/**
	 * Merge provider definition keys into the composite definition shape.
	 *
	 * @param array $fragments Contributor scopes.
	 * @return array
	 */
	private function merge_definitions( $fragments ) {
		$definitions = array(
			'cpt'               => array(),
			'ctax'              => array(),
			'cfgroup'           => array(),
			'acf_post_types'    => array(),
			'acf_taxonomies'    => array(),
			'acf_field_groups'  => array(),
			'acf_fields'        => array(),
			'meta_box'          => array(),
			'meta_box_post_types' => array(),
			'meta_box_taxonomies' => array(),
		);

		foreach ( $fragments as $fragment ) {
			$fragment_definitions = isset( $fragment['definitions'] ) && is_array( $fragment['definitions'] ) ? $fragment['definitions'] : array();
			foreach ( array_keys( $definitions ) as $definition_key ) {
				if ( isset( $fragment_definitions[ $definition_key ] ) ) {
					$definitions[ $definition_key ] = array_merge( $definitions[ $definition_key ], $this->normalize_slugs( $fragment_definitions[ $definition_key ] ) );
				}
			}
		}

		foreach ( $definitions as $key => $values ) {
			$definitions[ $key ] = array_values( array_unique( $this->normalize_slugs( $values ) ) );
		}
		return $definitions;
	}

	/**
	 * Merge allowed database post types from contributors.
	 *
	 * @param array $selected_post_types Selected native post types.
	 * @param array $fragments           Contributor scopes.
	 * @param array $definitions         Merged definitions.
	 * @return string[]
	 */
	private function merge_database_types( $selected_post_types, $fragments, $definitions ) {
		$allowed = array(
			'post',
			'page',
			'revision',
			'attachment',
			'asenha_ctax',
			'asenha_cfgroup',
			'acf-post-type',
			'acf-taxonomy',
			'acf-field-group',
			'acf-field',
			'meta-box',
			'mb-post-type',
			'mb-taxonomy',
		);
		$types = array_merge( $selected_post_types, array( 'revision', 'attachment' ) );
		foreach ( $fragments as $fragment ) {
			$types = array_merge( $types, isset( $fragment['database_post_types'] ) ? (array) $fragment['database_post_types'] : array() );
		}

		if ( ! empty( $definitions['ctax'] ) ) {
			$types[] = 'asenha_ctax';
		}
		if ( ! empty( $definitions['cfgroup'] ) ) {
			$types[] = 'asenha_cfgroup';
		}

		return array_values( array_unique( array_intersect( $allowed, $this->normalize_slugs( $types ) ) ) );
	}

	/**
	 * Build the short table allowlist used by the generic worker.
	 *
	 * @param array $taxonomies  Taxonomy slugs.
	 * @param array $definitions Merged definitions.
	 * @param array $fragments   Contributor scopes.
	 * @return string[]
	 */
	private function get_selected_tables( $taxonomies, $definitions, $fragments ) {
		$allowed = array( 'posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' );
		$tables  = array( 'posts', 'postmeta' );
		if ( ! empty( $taxonomies ) ) {
			$tables = array_merge( $tables, array( 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' ) );
		}
		if ( ! empty( $definitions['cfgroup'] ) ) {
			$tables = array_merge( $tables, array( 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' ) );
		}

		foreach ( $fragments as $fragment ) {
			foreach ( isset( $fragment['selected_tables'] ) ? (array) $fragment['selected_tables'] : array() as $table ) {
				$table = sanitize_key( $table );
				foreach ( $allowed as $allowed_table ) {
					if ( $table === $allowed_table || ( '' !== $table && substr( $table, -strlen( '_' . $allowed_table ) ) === '_' . $allowed_table ) ) {
						$tables[] = $allowed_table;
					}
				}
			}
		}

		return array_values( array_unique( array_intersect( $allowed, $tables ) ) );
	}

	/**
	 * Build aggregate counts for preview and progress.
	 *
	 * @param array $post_ids    Native post IDs.
	 * @param array $taxonomies  Taxonomy slugs.
	 * @param array $term_scope  Merged term scope.
	 * @param array $media_scope Merged media scope.
	 * @param array $definitions Merged definitions.
	 * @param array $fragments   Contributor scopes.
	 * @return array
	 */
	private function build_counts( $post_ids, $taxonomies, $term_scope, $media_scope, $definitions, $fragments ) {
		$term_ids          = isset( $term_scope['term_ids'] ) ? $this->normalize_ids( $term_scope['term_ids'] ) : array();
		$term_taxonomy_ids = isset( $term_scope['term_taxonomy_ids'] ) ? $this->normalize_ids( $term_scope['term_taxonomy_ids'] ) : array();
		$counts = array(
			'posts'          => count( $post_ids ),
			'revisions'      => $this->count_rows_for_ids( $this->get_wp_table( 'posts' ), 'post_parent', $post_ids, array( 'post_type' => 'revision' ) ),
			'postmeta'       => $this->count_rows_for_ids( $this->get_wp_table( 'postmeta' ), 'post_id', $post_ids ),
			'taxonomies'     => count( $taxonomies ),
			'terms'          => count( $term_ids ),
			'term_taxonomy'  => count( $term_taxonomy_ids ),
			'termmeta'       => $this->count_rows_for_ids( $this->get_wp_table( 'termmeta' ), 'term_id', $term_ids ),
			'attachments'    => count( isset( $media_scope['attachment_ids'] ) ? (array) $media_scope['attachment_ids'] : array() ),
			'media_files'    => count( isset( $media_scope['relative_paths'] ) ? (array) $media_scope['relative_paths'] : array() ),
			'definitions'    => 0,
			'field_groups'   => 0,
			'fields'        => 0,
			'field_values'  => 0,
			'contributors'  => array(),
		);

		foreach ( $definitions as $values ) {
			$counts['definitions'] += count( (array) $values );
		}

		foreach ( $fragments as $provider_id => $fragment ) {
			$fragment_counts = isset( $fragment['counts'] ) && is_array( $fragment['counts'] ) ? $fragment['counts'] : array();
			$counts['contributors'][ $provider_id ] = array_map( 'absint', $fragment_counts );
			$counts['field_groups'] += 'acf' === $provider_id
				? absint( isset( $fragment_counts['acf_field_groups'] ) ? $fragment_counts['acf_field_groups'] : 0 )
				: ( 'meta_box' === $provider_id ? absint( isset( $fragment_counts['meta_box_field_groups'] ) ? $fragment_counts['meta_box_field_groups'] : 0 ) : absint( isset( $fragment_counts['cfgroup_definitions'] ) ? $fragment_counts['cfgroup_definitions'] : 0 ) );
			$counts['fields'] += 'acf' === $provider_id
				? absint( isset( $fragment_counts['acf_fields'] ) ? $fragment_counts['acf_fields'] : 0 )
				: ( 'meta_box' === $provider_id ? absint( isset( $fragment_counts['meta_box_fields'] ) ? $fragment_counts['meta_box_fields'] : 0 ) : 0 );
			$counts['field_values'] += 'acf' === $provider_id
				? absint( isset( $fragment_counts['acf_field_values'] ) ? $fragment_counts['acf_field_values'] : 0 )
				: ( 'meta_box' === $provider_id ? absint( isset( $fragment_counts['meta_box_field_values'] ) ? $fragment_counts['meta_box_field_values'] : 0 ) : absint( isset( $fragment_counts['cfgroup_values'] ) ? $fragment_counts['cfgroup_values'] : 0 ) );
		}

		return $counts;
	}

	/**
	 * Build warnings while preserving contributor-specific warnings.
	 *
	 * @param array $fragments  Contributor scopes.
	 * @param array $post_ids   Native post IDs.
	 * @return string[]
	 */
	private function build_warnings( $fragments, $post_ids ) {
		unset( $post_ids );
		$warnings = array();
		foreach ( $fragments as $provider_id => $fragment ) {
			foreach ( isset( $fragment['warnings'] ) ? (array) $fragment['warnings'] : array() as $warning ) {
				$prefix = 'acf' === $provider_id ? 'ACF: ' : ( 'meta_box' === $provider_id ? 'Meta Box: ' : 'ASE: ' );
				$warnings[] = $prefix . sanitize_text_field( (string) $warning );
			}
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $warnings ) ) ) );
	}

	/**
	 * Build the normalized nested contributor scope.
	 *
	 * @param array $fragments Contributor scopes.
	 * @return array
	 */
	private function build_provider_scope( $fragments ) {
		$contributors           = array();
		$definition_post_types  = array();
		foreach ( array( 'acf', 'meta_box' ) as $provider_id ) {
			if ( empty( $fragments[ $provider_id ]['provider_scope'] ) || ! is_array( $fragments[ $provider_id ]['provider_scope'] ) ) {
				continue;
			}
			$provider_scope = $fragments[ $provider_id ]['provider_scope'];
			$provider_scope['provider'] = $provider_id;
			$provider_scope['content_post_types'] = isset( $fragments[ $provider_id ]['content_post_types'] )
				? $this->normalize_slugs( $fragments[ $provider_id ]['content_post_types'] )
				: array();
			$contributors[ $provider_id ] = $provider_scope;
			foreach ( isset( $provider_scope['definition_post_types'] ) ? (array) $provider_scope['definition_post_types'] : array() as $post_type => $keys ) {
				$post_type = sanitize_key( $post_type );
				if ( '' === $post_type ) {
					continue;
				}
				$definition_post_types[ $post_type ] = array_values(
					array_unique(
						array_merge(
							isset( $definition_post_types[ $post_type ] ) ? (array) $definition_post_types[ $post_type ] : array(),
							$this->normalize_slugs( $keys )
						)
					)
				);
			}
		}

		return array(
			'provider'              => $this->get_id(),
			'definition_post_types' => $definition_post_types,
			'ase_cct_required'      => ! empty( $fragments['ase_cct']['definitions']['cfgroup'] ) || ! empty( $fragments['ase_cct']['definitions']['ctax'] ),
			'contributors'          => $contributors,
		);
	}

	/**
	 * Build capability metadata for detected contributors.
	 *
	 * @param array $fragments Contributor scopes.
	 * @return array
	 */
	private function build_scope_capabilities( $fragments ) {
		$capabilities = array(
			'requires_wordpress_core' => true,
			'contributors'            => array(),
		);
		foreach ( $fragments as $provider_id => $fragment ) {
			$capabilities['contributors'][ $provider_id ] = isset( $fragment['capabilities'] ) && is_array( $fragment['capabilities'] )
				? $fragment['capabilities']
				: array();
		}
		if ( isset( $fragments['ase_cct'] ) ) {
			$capabilities['requires_ase_cct'] = ! empty( $fragments['ase_cct']['definitions']['cfgroup'] ) || ! empty( $fragments['ase_cct']['definitions']['ctax'] );
		}
		return $capabilities;
	}

	/**
	 * Get destination capabilities for one provider.
	 *
	 * @param array  $destination Destination payload.
	 * @param string $provider_id Provider ID.
	 * @return array
	 */
	private function get_destination_provider_capabilities( $destination, $provider_id ) {
		if ( isset( $destination[ $provider_id ] ) && is_array( $destination[ $provider_id ] ) ) {
			return $destination[ $provider_id ];
		}
		if ( isset( $destination['wordpress_core']['contributors'][ $provider_id ] ) && is_array( $destination['wordpress_core']['contributors'][ $provider_id ] ) ) {
			return $destination['wordpress_core']['contributors'][ $provider_id ];
		}
		return array();
	}

	/**
	 * Get IDs for selected post types.
	 *
	 * @param array $post_types Post-type slugs.
	 * @return int[]
	 */
	private function get_post_ids_by_types( $post_types ) {
		global $wpdb;

		$post_types = $this->normalize_slugs( $post_types );
		if ( empty( $post_types ) || empty( $wpdb->posts ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$sql          = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) ORDER BY ID ASC",
			$post_types
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->normalize_ids( $wpdb->get_col( $sql ) );
	}

	/**
	 * Count posts for one type.
	 *
	 * @param string $post_type Post-type slug.
	 * @return int
	 */
	private function count_posts_by_type( $post_type ) {
		global $wpdb;

		if ( empty( $wpdb->posts ) ) {
			return 0;
		}
		$sql = $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s", sanitize_key( $post_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return absint( $wpdb->get_var( $sql ) );
	}

	/**
	 * Count rows linked to IDs.
	 *
	 * @param string $table       Validated table.
	 * @param string $column      Validated column.
	 * @param array  $ids         Foreign IDs.
	 * @param array  $extra_where Equality constraints.
	 * @return int
	 */
	private function count_rows_for_ids( $table, $column, $ids, $extra_where = array() ) {
		global $wpdb;

		$table = (string) $table;
		$column = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column );
		$ids = $this->normalize_ids( $ids );
		if ( '' === $table || '' === $column || empty( $ids ) ) {
			return 0;
		}

		$total = 0;
		foreach ( array_chunk( $ids, self::IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$args = $chunk;
			$where = "{$column} IN ({$placeholders})";
			foreach ( $extra_where as $extra_column => $extra_value ) {
				$extra_column = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $extra_column );
				$where .= " AND {$extra_column} = %s";
				$args[] = (string) $extra_value;
			}
			$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total += absint( $wpdb->get_var( $sql ) );
		}

		return $total;
	}

	/**
	 * Get a core WordPress table.
	 *
	 * @param string $name Table property.
	 * @return string
	 */
	private function get_wp_table( $name ) {
		global $wpdb;

		$allowed = array( 'posts', 'postmeta', 'terms', 'termmeta' );
		if ( ! in_array( $name, $allowed, true ) || ! isset( $wpdb->{$name} ) ) {
			return '';
		}
		return (string) $wpdb->{$name};
	}

	/**
	 * Normalize a list of slugs.
	 *
	 * @param mixed $values Raw values.
	 * @return string[]
	 */
	private function normalize_slugs( $values ) {
		$result = array();
		foreach ( (array) $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = sanitize_key( (string) $value );
			if ( '' !== $value ) {
				$result[] = $value;
			}
		}
		return array_values( array_unique( $result ) );
	}

	/**
	 * Normalize positive IDs.
	 *
	 * @param mixed $values Raw IDs.
	 * @return int[]
	 */
	private function normalize_ids( $values ) {
		return array_values(
			array_unique(
				array_filter(
					array_map( 'absint', (array) $values ),
					function( $value ) {
						return $value > 0;
					}
				)
			)
		);
	}

	/**
	 * Normalize upload-relative paths.
	 *
	 * @param mixed $values Raw paths.
	 * @return string[]
	 */
	private function normalize_paths( $values ) {
		$result = array();
		foreach ( (array) $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = ltrim( str_replace( '\\', '/', sanitize_text_field( (string) $value ) ), '/' );
			if ( '' === $value || false !== strpos( $value, '../' ) || '..' === $value ) {
				continue;
			}
			$result[] = $value;
		}
		return array_values( array_unique( $result ) );
	}
}
