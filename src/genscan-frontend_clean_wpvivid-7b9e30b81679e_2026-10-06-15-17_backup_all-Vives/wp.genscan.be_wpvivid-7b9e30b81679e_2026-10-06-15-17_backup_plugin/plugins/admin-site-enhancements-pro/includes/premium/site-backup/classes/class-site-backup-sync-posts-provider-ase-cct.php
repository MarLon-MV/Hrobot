<?php
/**
 * Site Backup ASE Custom Content Types Posts Sync Provider.
 *
 * Converts ASE Custom Content Types into the normalized dependency graph used
 * by the guided Posts sync flow.
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * ASE Custom Content Types provider for guided Posts sync.
 */
class ASENHA_Site_Backup_Sync_Posts_Provider_ASE_CCT implements ASENHA_Site_Backup_Sync_Posts_Provider_Interface, ASENHA_Site_Backup_Sync_Posts_Attached_Provider_Interface {

	/**
	 * Maximum number of IDs in a single prepared IN() expression.
	 *
	 * @var int
	 */
	const IDS_CHUNK = 500;

	/**
	 * Provider identifier.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'ase_cct';
	}

	/**
	 * Return native post types with ASE field-group placement.
	 *
	 * @param array $selected_post_types Candidate post-type slugs.
	 * @return string[]
	 */
	public function get_attached_post_types( $selected_post_types ) {
		$selected_post_types = $this->normalize_slugs( $selected_post_types );
		$selected_post_types = array_values( array_intersect( $selected_post_types, array( 'post', 'page' ) ) );
		if ( empty( $selected_post_types ) ) {
			return array();
		}

		$attached = array();
		foreach ( $selected_post_types as $post_type ) {
			$taxonomies = $this->normalize_slugs( (array) get_object_taxonomies( $post_type, 'names' ) );
			$resolution = $this->resolve_cfgroup_definitions( array( $post_type ), $taxonomies );
			if ( ! empty( $resolution['slugs'] ) ) {
				$attached[] = $post_type;
			}
		}

		return array_values( array_unique( $attached ) );
	}

	/**
	 * Resolve ASE field groups attached to native post types.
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
	 * Return ASE Custom Content Types capability metadata.
	 *
	 * @return array
	 */
	public function get_capabilities() {
		$options = get_option( ASENHA_SLUG_U, array() );
		return array(
			'installed'             => true,
			'custom_content_types'  => is_array( $options ) && ! empty( $options['custom_content_types'] ),
		);
	}

	/**
	 * Validate ASE requirements for an attached field-group scope.
	 *
	 * @param array $scope       Resolved provider scope.
	 * @param array $destination Destination capability metadata.
	 * @return true|WP_Error
	 */
	public function validate_destination_capabilities( $scope, $destination = array() ) {
		$definitions = isset( $scope['definitions'] ) && is_array( $scope['definitions'] ) ? $scope['definitions'] : array();
		$requires_cct = ! empty( $definitions['cfgroup'] ) || ! empty( $definitions['ctax'] );
		if ( ! $requires_cct ) {
			return true;
		}

		$destination = is_array( $destination ) ? $destination : array();
		$capabilities = isset( $destination['ase_cct'] ) && is_array( $destination['ase_cct'] )
			? $destination['ase_cct']
			: $destination;
		$enabled = ! empty( $capabilities['custom_content_types'] ) || ! empty( $capabilities['enabled'] );
		if ( ! $enabled ) {
			return new WP_Error(
				'ase_cct_destination_missing',
				__( 'This guided Posts scope includes ASE Custom Field Groups, but the destination Custom Content Types module is not enabled.', 'admin-site-enhancements' )
			);
		}

		return true;
	}

	/**
	 * Get the ASE CCT post types available for guided sync.
	 *
	 * @return array
	 */
	public function get_inventory() {
		$definitions = $this->get_cpt_definitions();
		$inventory   = array();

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
				'provider'   => $this->get_id(),
				'slug'       => sanitize_key( $slug ),
				'name'       => sanitize_text_field( $name ),
				'post_count' => $this->count_posts_by_type( $slug ),
				'taxonomies' => isset( $definition['taxonomies'] ) ? array_values( (array) $definition['taxonomies'] ) : array(),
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
	 * Resolve a selected ASE CCT set into a complete sync dependency graph.
	 *
	 * @param array  $selected_post_types Selected ASE CCT slugs.
	 * @param string $sync_id              Optional sync ID for resolver caches.
	 * @param bool   $include_details      Whether to resolve IDs and paths.
	 * @return array|WP_Error
	 */
	public function resolve_scope( $selected_post_types, $sync_id = '', $include_details = true, $allow_attached_native = false ) {
		$selected_post_types = $this->normalize_slugs( $selected_post_types );
		if ( empty( $selected_post_types ) ) {
			return new WP_Error(
				'posts_scope_empty',
				__( 'Please select at least one ASE Custom Content Type.', 'admin-site-enhancements' )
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
			$unknown = array_values( array_diff( $unknown, $attached ) );
		}
		if ( ! empty( $unknown ) ) {
			return new WP_Error(
				'posts_scope_invalid_type',
				sprintf(
					/* translators: %s: comma-separated post type slugs. */
					__( 'The selected ASE post type is no longer available: %s.', 'admin-site-enhancements' ),
					implode( ', ', array_map( 'sanitize_key', $unknown ) )
				),
				array( 'post_types' => $unknown )
			);
		}

		$definitions       = $this->get_cpt_definitions();
		$taxonomy_slugs    = array();
		$selected_cpt_defs = array();
		foreach ( $selected_post_types as $post_type ) {
			if ( isset( $definitions[ $post_type ] ) ) {
				$selected_cpt_defs[] = $post_type;
			}
			if ( isset( $definitions[ $post_type ]['taxonomies'] ) ) {
				$taxonomy_slugs = array_merge( $taxonomy_slugs, (array) $definitions[ $post_type ]['taxonomies'] );
			}
			$taxonomy_slugs = array_merge( $taxonomy_slugs, (array) get_object_taxonomies( $post_type, 'names' ) );
		}
		$taxonomy_slugs = $this->normalize_slugs( $taxonomy_slugs );

		$ctax_definitions       = $this->get_ctax_definitions();
		$selected_ctax_defs     = array_values( array_intersect( $taxonomy_slugs, array_keys( $ctax_definitions ) ) );
		$cfgroup_resolution     = $this->resolve_cfgroup_definitions( $selected_post_types, $taxonomy_slugs );
		$selected_cfgroup_defs  = $cfgroup_resolution['slugs'];
		$warnings               = $cfgroup_resolution['warnings'];
		$content_post_ids       = $this->get_post_ids_by_types( $selected_post_types );
		$revision_count         = $this->count_revisions_for_posts( $content_post_ids );
		$term_scope             = array(
			'term_taxonomy_ids'         => array(),
			'term_ids'                  => array(),
			'taxonomy_slugs'            => array(),
			'term_image_attachment_ids' => array(),
			'counts'                    => array(),
		);
		$media_scope            = array(
			'attachment_ids'   => array(),
			'relative_paths'   => array(),
			'attachment_count' => 0,
		);

		// Resolve the graph on the source even for a summary request. The
		// summary must contain accurate term and media counts; callers decide
		// whether the returned IDs and paths are transportable.
		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Terms' ) ) {
			return new WP_Error(
				'posts_terms_resolver_missing',
				__( 'The guided Posts taxonomy resolver is not available.', 'admin-site-enhancements' )
			);
		}
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Terms' ) ) {
			$taxonomy_mode = empty( $taxonomy_slugs ) ? 'all' : 'selected';
			$term_resolver = new ASENHA_Site_Backup_Sync_Scoped_Terms();
			$term_scope    = $term_resolver->resolve_for_scope(
				'selected',
				$selected_post_types,
				array(),
				array(),
				$taxonomy_mode,
				$taxonomy_slugs,
				$sync_id
			);
			if ( is_wp_error( $term_scope ) ) {
				return $term_scope;
			}
		}

		if ( ! class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Media' ) ) {
			return new WP_Error(
				'posts_media_resolver_missing',
				__( 'The guided Posts media resolver is not available.', 'admin-site-enhancements' )
			);
		}
		if ( class_exists( 'ASENHA_Site_Backup_Sync_Scoped_Media' ) ) {
			$media_resolver = new ASENHA_Site_Backup_Sync_Scoped_Media();
			$media_scope    = $media_resolver->resolve_for_post_types( 'selected', $selected_post_types, $sync_id );
			if ( is_wp_error( $media_scope ) ) {
				return $media_scope;
			}
		}

		$term_ids         = isset( $term_scope['term_ids'] ) ? array_values( array_map( 'absint', (array) $term_scope['term_ids'] ) ) : array();
		$term_taxonomy_ids = isset( $term_scope['term_taxonomy_ids'] ) ? array_values( array_map( 'absint', (array) $term_scope['term_taxonomy_ids'] ) ) : array();
		$attachment_ids   = isset( $media_scope['attachment_ids'] ) ? array_values( array_map( 'absint', (array) $media_scope['attachment_ids'] ) ) : array();
		$relative_paths   = isset( $media_scope['relative_paths'] ) ? array_values( array_map( 'strval', (array) $media_scope['relative_paths'] ) ) : array();
		$media_scope      = $this->merge_term_image_media_scope( $media_scope, $term_scope );
		$attachment_ids   = isset( $media_scope['attachment_ids'] ) ? array_values( array_map( 'absint', (array) $media_scope['attachment_ids'] ) ) : $attachment_ids;
		$relative_paths   = isset( $media_scope['relative_paths'] ) ? array_values( array_map( 'strval', (array) $media_scope['relative_paths'] ) ) : $relative_paths;

		$required_tables = $this->get_required_tables(
			$taxonomy_slugs,
			$selected_cfgroup_defs,
			$term_ids
		);

		$database_post_types = array_merge(
			$selected_post_types,
			array( 'revision', 'attachment' ),
			! empty( $selected_cpt_defs ) ? array( 'asenha_cpt' ) : array(),
			! empty( $selected_ctax_defs ) ? array( 'asenha_ctax' ) : array(),
			! empty( $selected_cfgroup_defs ) ? array( 'asenha_cfgroup' ) : array()
		);
		$database_post_types = $this->normalize_slugs( $database_post_types );

		$counts = array(
			'posts'                 => count( $content_post_ids ),
			'revisions'             => absint( $revision_count ),
			'postmeta'              => $this->count_rows_for_ids( $this->get_wp_table( 'postmeta' ), 'post_id', $content_post_ids ),
			'taxonomies'            => count( $taxonomy_slugs ),
			'terms'                 => count( $term_ids ),
			'term_taxonomy'         => count( $term_taxonomy_ids ),
			'termmeta'              => $this->count_rows_for_ids( $this->get_wp_table( 'termmeta' ), 'term_id', $term_ids ),
			'cpt_definitions'       => count( $selected_cpt_defs ),
			'ctax_definitions'      => count( $selected_ctax_defs ),
			'cfgroup_definitions'   => count( $selected_cfgroup_defs ),
			'cfgroup_values'        => $this->count_cfg_values( 'asenha_cfgroup_values', 'post_id', $content_post_ids ),
			'cfgroup_term_values'   => $this->count_cfg_values( 'asenha_cfgroup_values_for_terms', 'term_id', $term_ids ),
			'attachments'           => count( $attachment_ids ),
			'media_files'           => count( $relative_paths ),
		);

		$warnings = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $warnings ) ) ) );

		$scope = array(
			'version'               => 1,
			'provider'              => $this->get_id(),
			'selected_post_types'   => $selected_post_types,
			'content_post_types'    => $selected_post_types,
			'database_post_types'   => $database_post_types,
			'selected_tables'       => $required_tables,
			'taxonomies'            => $taxonomy_slugs,
			'definitions'           => array(
				'cpt'     => $selected_cpt_defs,
				'ctax'    => $selected_ctax_defs,
				'cfgroup' => $selected_cfgroup_defs,
			),
			'term_scope'            => array(
				'term_taxonomy_ids' => $term_taxonomy_ids,
				'term_ids'          => $term_ids,
			),
			'media_scope'           => array(
				'attachment_ids' => $attachment_ids,
				'relative_paths' => $relative_paths,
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
	 * Include attachments referenced by related term metadata.
	 *
	 * The generic preparing flow normally merges these IDs after the term
	 * resolver runs. Guided Posts resolves its complete graph up front, so the
	 * provider must close this media dependency before the graph is cached.
	 *
	 * @param array $media_scope Resolved post media scope.
	 * @param array $term_scope  Resolved taxonomy term scope.
	 * @return array
	 */
	private function merge_term_image_media_scope( $media_scope, $term_scope ) {
		$media_scope = is_array( $media_scope ) ? $media_scope : array();
		$term_scope  = is_array( $term_scope ) ? $term_scope : array();
		$attachment_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						'absint',
						isset( $media_scope['attachment_ids'] ) ? (array) $media_scope['attachment_ids'] : array()
					)
				)
			)
		);
		$relative_paths = array_values(
			array_unique(
				array_filter(
					array_map(
						'strval',
						isset( $media_scope['relative_paths'] ) ? (array) $media_scope['relative_paths'] : array()
					)
				)
			)
		);
		$term_image_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						'absint',
						isset( $term_scope['term_image_attachment_ids'] ) ? (array) $term_scope['term_image_attachment_ids'] : array()
					),
					function( $attachment_id ) {
						return $attachment_id > 0;
					}
				)
			)
		);

		if ( empty( $term_image_ids ) ) {
			return array(
				'attachment_ids' => $attachment_ids,
				'relative_paths' => $relative_paths,
			);
		}

		$uploads  = wp_get_upload_dir();
		$base_dir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		foreach ( $term_image_ids as $attachment_id ) {
			$attachment_ids[] = $attachment_id;
			if ( '' === $base_dir ) {
				continue;
			}

			$file = get_attached_file( $attachment_id );
			if ( ! is_string( $file ) || '' === $file || 0 !== strpos( $file, $base_dir ) ) {
				continue;
			}

			$relative_path = ltrim( str_replace( '\\', '/', substr( $file, strlen( $base_dir ) ) ), '/' );
			if ( '' === $relative_path || '..' === $relative_path || false !== strpos( $relative_path, '../' ) ) {
				continue;
			}
			$relative_paths[] = $relative_path;
		}

		return array(
			'attachment_ids' => array_values( array_unique( array_filter( array_map( 'absint', $attachment_ids ) ) ) ),
			'relative_paths' => array_values( array_unique( array_filter( array_map( 'strval', $relative_paths ) ) ) ),
		);
	}

	/**
	 * Normalize a list of slugs.
	 *
	 * @param array $slugs Raw slugs.
	 * @return array
	 */
	private function normalize_slugs( $slugs ) {
		$normalized = array();
		foreach ( (array) $slugs as $slug ) {
			if ( ! is_scalar( $slug ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug ) {
				$normalized[] = $slug;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Load published ASE CPT definition posts keyed by cpt_key.
	 *
	 * @return array
	 */
	private function get_cpt_definitions() {
		$definitions = array();
		if ( ! post_type_exists( 'asenha_cpt' ) ) {
			return $definitions;
		}

		$posts = get_posts(
			array(
				'numberposts'      => -1,
				'post_type'        => 'asenha_cpt',
				'post_status'      => 'publish',
				'suppress_filters' => false,
				'orderby'          => 'title',
				'order'            => 'ASC',
			)
		);

		foreach ( (array) $posts as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				continue;
			}

			$slug = sanitize_key( (string) get_post_meta( $post->ID, 'cpt_key', true ) );
			if ( '' === $slug ) {
				continue;
			}

			$name       = sanitize_text_field( (string) get_post_meta( $post->ID, 'cpt_plural_name', true ) );
			$taxonomies = $this->normalize_slugs( (array) get_post_meta( $post->ID, 'cpt_taxonomies', true ) );
			if ( '' === $name ) {
				$name = sanitize_text_field( (string) $post->post_title );
			}

			$definitions[ $slug ] = array(
				'id'         => absint( $post->ID ),
				'name'       => '' !== $name ? $name : $slug,
				'taxonomies' => $taxonomies,
			);
		}

		return $definitions;
	}

	/**
	 * Load published ASE taxonomy definitions keyed by ctax_key.
	 *
	 * @return array
	 */
	private function get_ctax_definitions() {
		$definitions = array();
		if ( ! post_type_exists( 'asenha_ctax' ) ) {
			return $definitions;
		}

		$posts = get_posts(
			array(
				'numberposts'      => -1,
				'post_type'        => 'asenha_ctax',
				'post_status'      => 'publish',
				'suppress_filters' => false,
			)
		);

		foreach ( (array) $posts as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				continue;
			}

			$slug = sanitize_key( (string) get_post_meta( $post->ID, 'ctax_key', true ) );
			if ( '' === $slug ) {
				continue;
			}

			$definitions[ $slug ] = array(
				'id'   => absint( $post->ID ),
				'name' => sanitize_text_field( (string) get_post_meta( $post->ID, 'ctax_plural_name', true ) ),
			);
		}

		return $definitions;
	}

	/**
	 * Resolve CFG definitions whose placement can affect the selected objects.
	 *
	 * @param array $post_types Selected content post types.
	 * @param array $taxonomies Selected taxonomy slugs.
	 * @return array
	 */
	private function resolve_cfgroup_definitions( $post_types, $taxonomies ) {
		$slugs   = array();
		$warnings = array();

		if ( ! post_type_exists( 'asenha_cfgroup' ) ) {
			return array(
				'slugs'    => $slugs,
				'warnings' => $warnings,
			);
		}

		$groups = get_posts(
			array(
				'numberposts'      => -1,
				'post_type'        => 'asenha_cfgroup',
				'post_status'      => 'publish',
				'suppress_filters' => false,
			)
		);

		foreach ( (array) $groups as $group ) {
			if ( ! is_object( $group ) || empty( $group->ID ) ) {
				continue;
			}

			$rules     = get_post_meta( $group->ID, 'cfgroup_rules', true );
			if ( ! is_array( $rules ) ) {
				continue;
			}
			$placement = ( isset( $rules['placement'] ) && is_array( $rules['placement'] ) && isset( $rules['placement']['values'] ) )
				? sanitize_key( (string) $rules['placement']['values'] )
				: 'posts';
			$matches   = false;

			if ( 'posts' === $placement ) {
				$has_concrete_rule = false;
				foreach ( array( 'post_types', 'post_formats', 'user_roles', 'post_ids', 'term_ids', 'page_templates' ) as $rule_key ) {
					if ( $this->cfg_rule_has_values( $rules, $rule_key ) ) {
						$has_concrete_rule = true;
						break;
					}
				}
				if ( ! $has_concrete_rule ) {
					continue;
				}

				$matches = $this->cfg_rule_has_values( $rules, 'post_types' )
					? $this->matches_rule( $rules['post_types'], $post_types )
					: true;
				if ( $this->cfg_rule_has_values( $rules, 'post_ids' ) ) {
					$warnings[] = sprintf(
						/* translators: %s: field group name. */
						__( 'The "%s" field group has source-local post ID placement rules; its values are included by object scope, but the placement rule may need review on the destination.', 'admin-site-enhancements' ),
						sanitize_text_field( (string) $group->post_title )
					);
				}
				if ( ! $this->cfg_rule_has_values( $rules, 'post_types' ) ) {
					$warnings[] = sprintf(
						/* translators: %s: field group name. */
						__( 'The "%s" field group uses placement rules beyond post type; it is included for the selected objects, but its exact destination placement may need review.', 'admin-site-enhancements' ),
						sanitize_text_field( (string) $group->post_title )
					);
				}
			} elseif ( 'taxonomy-terms' === $placement ) {
				if ( ! $this->cfg_rule_has_values( $rules, 'taxonomies' ) ) {
					continue;
				}
				$matches = $this->matches_rule( isset( $rules['taxonomies'] ) ? $rules['taxonomies'] : array(), $taxonomies );
				if ( $this->cfg_rule_has_values( $rules, 'term_ids' ) ) {
					$warnings[] = sprintf(
						/* translators: %s: field group name. */
						__( 'The "%s" field group has source-local term ID placement rules; its values are included by term scope, but the placement rule may need review on the destination.', 'admin-site-enhancements' ),
						sanitize_text_field( (string) $group->post_title )
					);
				}
			}

			if ( $matches ) {
				$slug = sanitize_key( (string) $group->post_name );
				if ( '' !== $slug ) {
					$slugs[] = $slug;
				}
			}
		}

		return array(
			'slugs'    => array_values( array_unique( $slugs ) ),
			'warnings' => $warnings,
		);
	}

	/**
	 * Whether a CFG rule row contains at least one concrete value.
	 *
	 * @param array  $rules    Stored CFG rules.
	 * @param string $rule_key Rule row key.
	 * @return bool
	 */
	private function cfg_rule_has_values( $rules, $rule_key ) {
		if ( ! is_array( $rules ) || empty( $rules[ $rule_key ] ) || ! array_key_exists( 'values', $rules[ $rule_key ] ) ) {
			return false;
		}

		$values = $rules[ $rule_key ]['values'];
		if ( is_string( $values ) ) {
			$values = array_filter( array_map( 'trim', explode( ',', $values ) ) );
		} else {
			$values = array_filter(
				(array) $values,
				function( $value ) {
					return is_scalar( $value ) && '' !== (string) $value;
				}
			);
		}

		return ! empty( $values );
	}

	/**
	 * Determine whether a stored CFG rule applies to any selected value.
	 *
	 * Empty rules are broad rules and therefore match the selected scope.
	 *
	 * @param array $rule     Stored rule with operator and values.
	 * @param array $selected Selected slugs.
	 * @return bool
	 */
	private function matches_rule( $rule, $selected ) {
		$selected = $this->normalize_slugs( $selected );
		if ( ! is_array( $rule ) || empty( $rule ) ) {
			return true;
		}

		$raw_values = isset( $rule['values'] ) ? $rule['values'] : array();
		$raw_values = is_string( $raw_values ) ? array_filter( array_map( 'trim', explode( ',', $raw_values ) ) ) : (array) $raw_values;
		$values     = $this->normalize_slugs( $raw_values );
		if ( empty( $values ) ) {
			return true;
		}

		$operator = isset( $rule['operator'] ) ? $rule['operator'] : '==';
		if ( is_array( $operator ) ) {
			$operator = isset( $operator[0] ) ? (string) $operator[0] : '==';
		}

		$intersection = array_intersect( $selected, $values );
		if ( '!=' === $operator ) {
			return ! empty( array_diff( $selected, $values ) );
		}

		return ! empty( $intersection );
	}

	/**
	 * Get all posts of the selected content types.
	 *
	 * @param array $post_types Content post types.
	 * @return int[]
	 */
	private function get_post_ids_by_types( $post_types ) {
		global $wpdb;

		$post_types = $this->normalize_slugs( $post_types );
		if ( empty( $post_types ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$sql          = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) ORDER BY ID ASC",
			$post_types
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_values( array_unique( array_map( 'absint', (array) $wpdb->get_col( $sql ) ) ) );
	}

	/**
	 * Count posts for an individual post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return int
	 */
	private function count_posts_by_type( $post_type ) {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s",
			sanitize_key( $post_type )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return absint( $wpdb->get_var( $sql ) );
	}

	/**
	 * Count revisions whose parent belongs to selected posts.
	 *
	 * @param int[] $post_ids Parent post IDs.
	 * @return int
	 */
	private function count_revisions_for_posts( $post_ids ) {
		return $this->count_rows_for_ids( $this->get_wp_table( 'posts' ), 'post_parent', $post_ids, array( 'post_type' => 'revision' ) );
	}

	/**
	 * Count rows linked to a list of IDs.
	 *
	 * @param string $table       Validated table name.
	 * @param string $column      Validated column name.
	 * @param int[]  $ids         IDs.
	 * @param array  $extra_where Optional equality constraints.
	 * @return int
	 */
	private function count_rows_for_ids( $table, $column, $ids, $extra_where = array() ) {
		global $wpdb;

		$table   = (string) $table;
		$column  = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column );
		$ids     = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		$total   = 0;

		if ( '' === $table || '' === $column || empty( $ids ) ) {
			return 0;
		}

		foreach ( array_chunk( $ids, self::IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$args         = $chunk;
			$where        = "{$column} IN ({$placeholders})";

			foreach ( (array) $extra_where as $extra_column => $extra_value ) {
				$extra_column = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $extra_column );
				$where       .= " AND {$extra_column} = %s";
				$args[]       = (string) $extra_value;
			}

			$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total += absint( $wpdb->get_var( $sql ) );
		}

		return $total;
	}

	/**
	 * Count rows in an ASE CFG value table when it exists.
	 *
	 * @param string $suffix Table suffix.
	 * @param string $column Foreign-key column.
	 * @param int[]  $ids    Object IDs.
	 * @return int
	 */
	private function count_cfg_values( $suffix, $column, $ids ) {
		global $wpdb;

		$table = $wpdb->prefix . sanitize_key( $suffix );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}

		return $this->count_rows_for_ids( $table, $column, $ids );
	}

	/**
	 * Determine the table short names needed by the guided scope.
	 *
	 * @param array $taxonomies Taxonomy slugs.
	 * @param array $cfgroups   CFG group slugs.
	 * @param int[] $term_ids   Resolved term IDs.
	 * @return array
	 */
	private function get_required_tables( $taxonomies, $cfgroups, $term_ids ) {
		global $wpdb;

		$table_map = array(
			'posts'                         => $this->get_wp_table( 'posts' ),
			'postmeta'                      => $this->get_wp_table( 'postmeta' ),
			'terms'                         => $this->get_wp_table( 'terms' ),
			'termmeta'                      => $this->get_wp_table( 'termmeta' ),
			'term_taxonomy'                 => $this->get_wp_table( 'term_taxonomy' ),
			'term_relationships'            => $this->get_wp_table( 'term_relationships' ),
			'asenha_cfgroup_values'         => $wpdb->prefix . 'asenha_cfgroup_values',
			'asenha_cfgroup_values_for_terms' => $wpdb->prefix . 'asenha_cfgroup_values_for_terms',
		);

		$required = array( 'posts', 'postmeta' );
		if ( ! empty( $taxonomies ) || ! empty( $term_ids ) ) {
			$required = array_merge( $required, array( 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' ) );
		}
		if ( ! empty( $cfgroups ) ) {
			$required[] = 'asenha_cfgroup_values';
			$required[] = 'asenha_cfgroup_values_for_terms';
		}

		$required = array_values( array_unique( $required ) );
		return array_values(
			array_filter(
				$required,
				function( $short_name ) use ( $table_map ) {
					return isset( $table_map[ $short_name ] ) && $this->table_exists( $table_map[ $short_name ] );
				}
			)
		);
	}

	/**
	 * Get a core WordPress table property.
	 *
	 * @param string $name Table property name.
	 * @return string
	 */
	private function get_wp_table( $name ) {
		global $wpdb;

		$allowed = array( 'posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' );
		if ( ! in_array( $name, $allowed, true ) || ! isset( $wpdb->{$name} ) ) {
			return '';
		}

		return (string) $wpdb->{$name};
	}

	/**
	 * Check whether a validated table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function table_exists( $table ) {
		global $wpdb;

		$table = (string) $table;
		if ( '' === $table ) {
			return false;
		}

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (string) $found === $table;
	}
}
