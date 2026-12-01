<?php
/**
 * Site Backup Templates
 *
 * Stores and manages backup templates (exclusions for DB tables and wp-content paths).
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Templates
 */
class ASENHA_Site_Backup_Templates {

	/**
	 * Option key used by ASE for "extra" settings.
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->option_key = ASENHA_SLUG_U . '_extra';
	}

	/**
	 * Get all templates.
	 *
	 * @return array[]
	 */
	public function get_templates() {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$templates = array();
		if ( isset( $options['site_backup']['templates'] ) && is_array( $options['site_backup']['templates'] ) ) {
			$templates = $options['site_backup']['templates'];
		}

		// Normalize to a numerically indexed list of template arrays.
		$list = array();
		foreach ( $templates as $template ) {
			if ( is_array( $template ) ) {
				$list[] = $this->sanitize_template( $template );
			}
		}

		return $list;
	}

	/**
	 * Get a single template by ID.
	 *
	 * @param string $template_id Template ID.
	 * @return array|false
	 */
	public function get_template( $template_id ) {
		$template_id = sanitize_text_field( (string) $template_id );
		if ( '' === $template_id ) {
			return false;
		}

		foreach ( $this->get_templates() as $template ) {
			if ( isset( $template['id'] ) && $template_id === (string) $template['id'] ) {
				return $template;
			}
		}

		return false;
	}

	/**
	 * Create a new template.
	 *
	 * @param array $template Template data.
	 * @return array|WP_Error Created template array on success.
	 */
	public function create_template( $template ) {
		$template = is_array( $template ) ? $template : array();

		$now = time();
		if ( empty( $template['id'] ) ) {
			$template['id'] = wp_generate_uuid4();
		}
		$template['created_at'] = isset( $template['created_at'] ) ? (int) $template['created_at'] : $now;
		$template['updated_at'] = $now;

		$template = $this->sanitize_template( $template );

		$templates   = $this->get_templates();
		$templates[] = $template;

		$saved = $this->save_templates( $templates );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $template;
	}

	/**
	 * Update an existing template by ID.
	 *
	 * @param string $template_id Template ID.
	 * @param array  $updates     Updated fields.
	 * @return array|WP_Error Updated template.
	 */
	public function update_template( $template_id, $updates ) {
		$template_id = sanitize_text_field( (string) $template_id );
		if ( '' === $template_id ) {
			return new WP_Error( 'asenha_invalid_template_id', __( 'Invalid template ID.', 'admin-site-enhancements' ) );
		}
		$updates = is_array( $updates ) ? $updates : array();

		$templates = $this->get_templates();
		$found     = false;
		$updated   = array();

		foreach ( $templates as $idx => $template ) {
			if ( ! is_array( $template ) || empty( $template['id'] ) ) {
				continue;
			}
			if ( $template_id !== (string) $template['id'] ) {
				continue;
			}

			$found = true;
			$merged = array_merge( $template, $updates );
			$merged['id']         = $template_id;
			$merged['created_at'] = isset( $template['created_at'] ) ? (int) $template['created_at'] : time();
			$merged['updated_at'] = time();

			$templates[ $idx ] = $this->sanitize_template( $merged );
			$updated          = $templates[ $idx ];
			break;
		}

		if ( ! $found ) {
			return new WP_Error( 'asenha_template_not_found', __( 'Template not found.', 'admin-site-enhancements' ) );
		}

		$saved = $this->save_templates( $templates );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $updated;
	}

	/**
	 * Delete a template by ID.
	 *
	 * @param string $template_id Template ID.
	 * @return true|WP_Error
	 */
	public function delete_template( $template_id ) {
		$template_id = sanitize_text_field( (string) $template_id );
		if ( '' === $template_id ) {
			return new WP_Error( 'asenha_invalid_template_id', __( 'Invalid template ID.', 'admin-site-enhancements' ) );
		}

		$templates = $this->get_templates();
		$kept      = array();
		$deleted   = false;

		foreach ( $templates as $template ) {
			if ( is_array( $template ) && isset( $template['id'] ) && $template_id === (string) $template['id'] ) {
				$deleted = true;
				continue;
			}
			$kept[] = $template;
		}

		if ( ! $deleted ) {
			return new WP_Error( 'asenha_template_not_found', __( 'Template not found.', 'admin-site-enhancements' ) );
		}

		$saved = $this->save_templates( $kept );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return true;
	}

	/**
	 * Save templates list back to admin_site_enhancements_extra option.
	 *
	 * @param array[] $templates Templates.
	 * @return true|WP_Error
	 */
	private function save_templates( $templates ) {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$options['site_backup']['templates'] = array_values( array_filter( (array) $templates ) );

		$updated = update_option( $this->option_key, $options );
		if ( false === $updated ) {
			// update_option returns false when value unchanged; treat as success.
			return true;
		}

		return true;
	}

	/**
	 * Sanitize a template array.
	 *
	 * @param array $template Template.
	 * @return array
	 */
	private function sanitize_template( $template ) {
		$template = is_array( $template ) ? $template : array();

		$id    = isset( $template['id'] ) ? sanitize_text_field( (string) $template['id'] ) : '';
		$title = isset( $template['title'] ) ? sanitize_text_field( (string) $template['title'] ) : '';
		$type  = isset( $template['type'] ) ? sanitize_text_field( (string) $template['type'] ) : '';
		if ( ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			$type = 'full';
		}

		$pattern = isset( $template['pattern'] ) ? sanitize_text_field( (string) $template['pattern'] ) : 'exclude';
		if ( ! in_array( $pattern, array( 'exclude', 'include' ), true ) ) {
			$pattern = 'exclude';
		}

		$excluded_tables = array();
		if ( isset( $template['excluded_tables'] ) && is_array( $template['excluded_tables'] ) ) {
			foreach ( $template['excluded_tables'] as $t ) {
				$t = sanitize_text_field( (string) $t );
				if ( '' !== $t ) {
					$excluded_tables[] = $t;
				}
			}
		}
		$excluded_tables = array_values( array_unique( $excluded_tables ) );

		$excluded_wp_content_paths = array();
		if ( isset( $template['excluded_wp_content_paths'] ) && is_array( $template['excluded_wp_content_paths'] ) ) {
			foreach ( $template['excluded_wp_content_paths'] as $p ) {
				$norm = $this->normalize_wp_content_rel_path( $p );
				if ( '' !== $norm ) {
					$excluded_wp_content_paths[] = $norm;
				}
			}
		}
		$excluded_wp_content_paths = array_values( array_unique( $excluded_wp_content_paths ) );

		$created_at = isset( $template['created_at'] ) ? (int) $template['created_at'] : 0;
		$updated_at = isset( $template['updated_at'] ) ? (int) $template['updated_at'] : 0;

		return array(
			'id'                      => $id,
			'title'                   => $title,
			'type'                    => $type,
			'pattern'                 => $pattern,
			'excluded_tables'          => $excluded_tables,
			'excluded_wp_content_paths' => $excluded_wp_content_paths,
			'created_at'              => $created_at,
			'updated_at'              => $updated_at,
		);
	}

	/**
	 * Normalize a wp-content relative path for storage.
	 *
	 * - Always uses forward slashes
	 * - No leading slash
	 * - No traversal segments
	 *
	 * @param string $path Raw input.
	 * @return string Normalized relative path, or empty string when invalid.
	 */
	public function normalize_wp_content_rel_path( $path ) {
		$path = (string) $path;
		$path = str_replace( '\\', '/', $path );
		$path = ltrim( $path, '/' );

		// Disallow traversal.
		if ( false !== strpos( $path, '../' ) || false !== strpos( $path, '..\\' ) || '..' === $path ) {
			return '';
		}
		if ( preg_match( '#(^|/)\.\.(?:/|$)#', $path ) ) {
			return '';
		}

		$path = preg_replace( '#/+#', '/', $path );
		$path = trim( $path );

		return (string) $path;
	}
}

