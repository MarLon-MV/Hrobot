<?php
defined( 'ABSPATH' ) || die();

class Form_Builder_Conditional_Logic {

	const MAX_OR_GROUPS  = 20;
	const MAX_AND_RULES  = 20;
	const MAX_ITERATIONS = 25;

	/**
	 * Get the default conditional logic payload for a field.
	 *
	 * @return array
	 */
	public static function get_default_logic() {
		return array(
			'enabled' => false,
			'groups'  => array(),
		);
	}

	/**
	 * Get the default conditional logic rule payload.
	 *
	 * @return array
	 */
	public static function get_default_rule() {
		return array(
			'field_id' => '',
			'operator' => '',
			'value'    => '',
		);
	}

	/**
	 * Get localized labels for supported operators.
	 *
	 * @return array
	 */
	public static function get_operator_labels() {
		return array(
			'is'                        => __( 'is', 'admin-site-enhancements' ),
			'is_not'                    => __( 'is not', 'admin-site-enhancements' ),
			'greater_than'              => __( 'is greater than', 'admin-site-enhancements' ),
			'greater_than_or_equal'     => __( 'is greater than or equal to', 'admin-site-enhancements' ),
			'less_than'                 => __( 'is less than', 'admin-site-enhancements' ),
			'less_than_or_equal'        => __( 'is less than or equal to', 'admin-site-enhancements' ),
			'contains'                  => __( 'contains', 'admin-site-enhancements' ),
			'does_not_contain'          => __( 'does not contain', 'admin-site-enhancements' ),
			'empty'                     => __( 'has no value', 'admin-site-enhancements' ),
			'not_empty'                 => __( 'has any value', 'admin-site-enhancements' ),
			/* translators: Conditional logic operator label for a date or time field. */
			'before'                    => __( 'is before', 'admin-site-enhancements' ),
			/* translators: Conditional logic operator label for a date or time field. */
			'before_or_equal'           => __( 'is before or equal to', 'admin-site-enhancements' ),
			/* translators: Conditional logic operator label for date, time, or numeric fields. */
			'between'                   => __( 'is between', 'admin-site-enhancements' ),
			/* translators: Conditional logic operator label for a date or time field. */
			'after_or_equal'            => __( 'is after or equal to', 'admin-site-enhancements' ),
			/* translators: Conditional logic operator label for a date or time field. */
			'after'                     => __( 'is after', 'admin-site-enhancements' ),
		);
	}

	/**
	 * Check whether a field type can be conditionally shown/hidden.
	 *
	 * @param string $field_type Field type.
	 * @return bool
	 */
	public static function supports_target_field( $field_type ) {
		$unsupported_types = array(
			'altcha',
			'captcha',
			'turnstile',
			'hidden',
			'user_id',
			'section_end',
			'page_break',
		);

		return ! in_array( $field_type, $unsupported_types, true );
	}

	/**
	 * Check whether a field type can be used as a conditional logic dependency.
	 *
	 * @param string $field_type Field type.
	 * @return bool
	 */
	public static function supports_dependency_field( $field_type ) {
		return in_array( $field_type, self::get_dependency_field_types(), true );
	}

	/**
	 * Field types that may be used as conditional-logic dependencies (admin + runtime).
	 *
	 * @return string[]
	 */
	private static function get_dependency_field_types() {
		return array(
			'text',
			'textarea',
			'email',
			'url',
			'phone',
			'number',
			'range_slider',
			'spinner',
			'star',
			'scale',
			'select',
			'radio',
			'checkbox',
			'image_select',
			'upload',
			'date',
			'time',
			'name',
			'address',
			'likert_matrix_scale',
			'matrix_of_dropdowns',
			'matrix_of_variable_dropdowns',
			'matrix_of_variable_dropdowns_two',
			'matrix_of_variable_dropdowns_three',
			'matrix_of_variable_dropdowns_four',
			'matrix_of_variable_dropdowns_five',
		);
	}

	/**
	 * Operators keyed by dependency field type, for form builder admin scripts.
	 *
	 * @return array<string, string[]>
	 */
	public static function get_dependency_field_operators_map_for_js() {
		$map = array();

		foreach ( self::get_dependency_field_types() as $type ) {
			$map[ $type ] = self::operators_for_type( $type );
		}

		return $map;
	}

	/**
	 * Get the supported operators for a dependency field type.
	 *
	 * Operator sets vary by type: e.g. text-like fields use is, contains, and not_empty only;
	 * choice fields exclude empty; checkbox also supports contains (substring on any checked value);
	 * file upload depends on not_empty only.
	 *
	 * @param string $field_type Field type.
	 * @return array
	 */
	public static function operators_for_type( $field_type ) {
		if ( 'likert_matrix_scale' === $field_type ) {
			return array(
				'not_empty',
			);
		}

		if ( 'matrix_of_dropdowns' === $field_type || 0 === strpos( (string) $field_type, 'matrix_of_variable_dropdowns' ) ) {
			return array(
				'not_empty',
				'contains',
			);
		}

		// Name and address: not_empty and contains only (no is_not, does_not_contain, empty).
		if ( in_array( $field_type, array( 'name', 'address' ), true ) ) {
			return array(
				'not_empty',
				'contains',
			);
		}

		if ( in_array( $field_type, array( 'number', 'range_slider', 'spinner', 'star', 'scale' ), true ) ) {
			return array(
				'not_empty',
				'is',
				'greater_than',
				'greater_than_or_equal',
				'between',
				'less_than',
				'less_than_or_equal',
			);
		}

		if ( 'checkbox' === $field_type ) {
			return array(
				'is',
				'is_not',
				'contains',
				'not_empty',
			);
		}

		if ( in_array( $field_type, array( 'select', 'radio', 'image_select' ), true ) ) {
			return array(
				'is',
				'is_not',
				'not_empty',
			);
		}

		if ( 'upload' === $field_type ) {
			return array(
				'not_empty',
			);
		}

		if ( in_array( $field_type, array( 'date', 'time' ), true ) ) {
			return array(
				'not_empty',
				'before',
				'before_or_equal',
				'between',
				'after_or_equal',
				'after',
			);
		}

		// Default: text, textarea, email, url, phone — is, contains, not_empty only.
		return array(
			'is',
			'contains',
			'not_empty',
		);
	}

	/**
	 * Sanitize conditional logic payload from saved data or request data.
	 *
	 * @param mixed $raw_logic         Raw conditional logic payload.
	 * @param int   $current_field_id  Current field ID.
	 * @param array $available_fields  Available form fields.
	 * @return array
	 */
	public static function sanitize_from_post( $raw_logic, $current_field_id, $available_fields ) {
		$logic              = self::get_default_logic();
		$current_field_id   = absint( $current_field_id );
		$available_by_field = self::get_available_dependency_fields_by_id( $available_fields, $current_field_id );

		if ( ! is_array( $raw_logic ) ) {
			return $logic;
		}

		$logic['enabled'] = ! empty( $raw_logic['enabled'] );

		$raw_groups = isset( $raw_logic['groups'] ) && is_array( $raw_logic['groups'] ) ? $raw_logic['groups'] : array();

		foreach ( array_slice( $raw_groups, 0, self::MAX_OR_GROUPS, true ) as $raw_group ) {
			if ( ! is_array( $raw_group ) ) {
				continue;
			}

			$rules = array();

			foreach ( array_slice( $raw_group, 0, self::MAX_AND_RULES, true ) as $raw_rule ) {
				if ( ! is_array( $raw_rule ) ) {
					continue;
				}

				$dependency_field_id = isset( $raw_rule['field_id'] ) ? absint( $raw_rule['field_id'] ) : 0;

				if ( ! isset( $available_by_field[ $dependency_field_id ] ) ) {
					continue;
				}

				$dependency_field = $available_by_field[ $dependency_field_id ];
				$dependency_type  = self::get_field_type( $dependency_field );
				$operator         = isset( $raw_rule['operator'] ) ? sanitize_text_field( wp_unslash( $raw_rule['operator'] ) ) : '';

				if ( ! in_array( $operator, self::operators_for_type( $dependency_type ), true ) ) {
					continue;
				}

				$rules[] = array(
					'field_id' => $dependency_field_id,
					'operator' => $operator,
					'value'    => self::sanitize_rule_value(
						$dependency_type,
						$operator,
						isset( $raw_rule['value'] ) ? $raw_rule['value'] : ''
					),
				);
			}

			if ( ! empty( $rules ) ) {
				$logic['groups'][] = $rules;
			}
		}

		if ( empty( $logic['groups'] ) ) {
			$logic['enabled'] = false;
		}

		return $logic;
	}

	/**
	 * Get the admin dependency field choices for a field.
	 *
	 * @param int $form_id           Form ID.
	 * @param int $current_field_id  Current field ID.
	 * @return array
	 */
	public static function get_admin_dependency_fields( $form_id, $current_field_id ) {
		$dependency_fields = array();
		$fields            = self::get_form_fields_for_admin( $form_id );

		foreach ( self::get_available_dependency_fields_by_id( $fields, $current_field_id ) as $field_id => $field ) {
			$field_type = self::get_field_type( $field );

			$row = array(
				'id'          => $field_id,
				'type'        => $field_type,
				'label'       => self::get_field_admin_label( $field ),
				'operators'   => self::operators_for_type( $field_type ),
				'field_order' => absint( self::get_field_value( $field, 'field_order' ) ),
			);

			if ( 'date' === $field_type ) {
				$df = Form_Builder_Fields::get_option( $field, 'date_format' );
				$row['date_format'] = ( is_string( $df ) && '' !== $df ) ? $df : 'MM dd, yy';
			}

			if ( 'time' === $field_type ) {
				$step = Form_Builder_Fields::get_option( $field, 'step' );
				$row['step']      = $step ? absint( $step ) : 60;
				$row['min_time']  = Form_Builder_Fields::get_option( $field, 'min_time' );
				$row['max_time']  = Form_Builder_Fields::get_option( $field, 'max_time' );
				if ( ! is_string( $row['min_time'] ) || '' === $row['min_time'] ) {
					$row['min_time'] = '00:00';
				}
				if ( ! is_string( $row['max_time'] ) || '' === $row['max_time'] ) {
					$row['max_time'] = '23:59';
				}
			}

			if ( in_array( $field_type, array( 'number', 'range_slider', 'spinner' ), true ) ) {
				$numeric_step = Form_Builder_Fields::get_option( $field, 'step' );
				$row['numeric_step'] = ( is_numeric( $numeric_step ) && '' !== (string) $numeric_step ) ? (string) $numeric_step : '1';
			}

			$dependency_fields[] = $row;
		}

		usort(
			$dependency_fields,
			static function ( $a, $b ) {
				$order_a = isset( $a['field_order'] ) ? absint( $a['field_order'] ) : 0;
				$order_b = isset( $b['field_order'] ) ? absint( $b['field_order'] ) : 0;

				if ( $order_a !== $order_b ) {
					return $order_a <=> $order_b;
				}

				return absint( $a['id'] ) <=> absint( $b['id'] );
			}
		);

		foreach ( $dependency_fields as $idx => $row ) {
			unset( $dependency_fields[ $idx ]['field_order'] );
		}

		return $dependency_fields;
	}

	/**
	 * Get sanitized conditional logic payload for the field editor.
	 *
	 * @param int   $form_id           Form ID.
	 * @param int   $current_field_id  Current field ID.
	 * @param mixed $raw_logic         Raw conditional logic payload.
	 * @return array
	 */
	public static function get_admin_logic( $form_id, $current_field_id, $raw_logic ) {
		return self::sanitize_from_post( $raw_logic, $current_field_id, self::get_form_fields_for_admin( $form_id ) );
	}

	/**
	 * Build conditional logic config for frontend runtime.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	public static function build_form_config( $form_id ) {
		$config = array(
			'fields'  => array(),
			'targets' => array(),
		);

		$fields = Form_Builder_Fields::get_form_fields( $form_id );

		foreach ( $fields as $field ) {
			$field_id   = self::get_field_id( $field );
			$field_type = self::get_field_type( $field );

			if ( ! $field_id ) {
				continue;
			}

			if ( self::supports_dependency_field( $field_type ) ) {
				$field_entry = array(
					'id'   => $field_id,
					'type' => $field_type,
				);

				if ( 'date' === $field_type ) {
					$field_entry['date_format'] = Form_Builder_Fields::get_option( $field, 'date_format' );
				}

				if ( 'time' === $field_type ) {
					$field_entry['time_format'] = 'g:ia';
				}

				$config['fields'][ (string) $field_id ] = $field_entry;
			}
		}

		foreach ( $fields as $field ) {
			$field_id   = self::get_field_id( $field );
			$field_type = self::get_field_type( $field );

			if ( ! $field_id || ! self::supports_target_field( $field_type ) ) {
				continue;
			}

			$logic = self::sanitize_from_post( Form_Builder_Fields::get_option( $field, 'conditional_logic' ), $field_id, $fields );

			if ( empty( $logic['enabled'] ) || empty( $logic['groups'] ) ) {
				continue;
			}

			$config['targets'][ (string) $field_id ] = array(
				'groups' => $logic['groups'],
			);
		}

		$config['sections'] = self::build_sections_config( $fields );

		$form = Form_Builder_Builder::get_form_vars( $form_id );
		$form_options = ( $form && ! empty( $form->options ) && is_array( $form->options ) ) ? $form->options : array();
		$steps_config = Form_Builder_Multi_Step::build_steps_config( $fields, $form_options );
		$config['steps']         = $steps_config['steps'];
		$config['is_multi_step'] = ! empty( $steps_config['is_multi_step'] );
		$config['progress_indicator'] = isset( $form_options['progress_indicator'] ) ? $form_options['progress_indicator'] : 'bar';
		$config['steps_style'] = isset( $form_options['steps_style'] ) ? Form_Builder_Multi_Step::sanitize_steps_style( $form_options['steps_style'] ) : 'pills';
		$config['progress_base_color'] = isset( $form_options['progress_base_color'] ) ? Form_Builder_Multi_Step::sanitize_progress_base_color( $form_options['progress_base_color'] ) : Form_Builder_Multi_Step::default_progress_base_color();
		$config['show_previous_button'] = isset( $form_options['show_previous_button'] ) ? $form_options['show_previous_button'] : 'on';
		$config['previous_button_text'] = isset( $form_options['previous_button_text'] ) ? $form_options['previous_button_text'] : __( 'Previous', 'admin-site-enhancements' );
		$config['next_button_text'] = isset( $form_options['next_button_text'] ) ? $form_options['next_button_text'] : __( 'Next', 'admin-site-enhancements' );
		$config['enable_save_resume'] = isset( $form_options['enable_save_resume'] ) ? $form_options['enable_save_resume'] : 'off';
		$config['save_resume_button_text'] = isset( $form_options['save_resume_button_text'] ) ? $form_options['save_resume_button_text'] : __( 'Save and continue later', 'admin-site-enhancements' );
		$config['save_resume_message'] = isset( $form_options['save_resume_message'] ) ? $form_options['save_resume_message'] : Form_Builder_Multi_Step::default_save_resume_message();
		$config['enable_email_resume_link'] = isset( $form_options['enable_email_resume_link'] ) ? $form_options['enable_email_resume_link'] : 'off';
		$config['email_resume_link_text'] = isset( $form_options['email_resume_link_text'] ) ? $form_options['email_resume_link_text'] : __( 'Email me a link to continue later', 'admin-site-enhancements' );

		return $config;
	}

	/**
	 * Build section grouping config from ordered form fields.
	 *
	 * @param array $fields Form fields.
	 * @return array
	 */
	public static function build_sections_config( $fields ) {
		$sections = array();
		$stack    = array();

		foreach ( $fields as $field ) {
			$field_id   = self::get_field_id( $field );
			$field_type = self::get_field_type( $field );

			if ( ! $field_id ) {
				continue;
			}

			$field_id_str = (string) $field_id;

			if ( 'section_start' === $field_type ) {
				$stack[] = array(
					'start_id'  => $field_id_str,
					'field_ids' => array( $field_id_str ),
				);

				$parent_count = count( $stack ) - 1;
				for ( $i = 0; $i < $parent_count; $i++ ) {
					$stack[ $i ]['field_ids'][] = $field_id_str;
				}
			} elseif ( 'section_end' === $field_type ) {
				if ( empty( $stack ) ) {
					continue;
				}

				$current = array_pop( $stack );
				$current['field_ids'][]     = $field_id_str;
				$current['end_id']          = $field_id_str;
				$sections[ $current['start_id'] ] = array(
					'end_id'    => $current['end_id'],
					'field_ids' => $current['field_ids'],
				);

				foreach ( $stack as $index => $parent_section ) {
					$stack[ $index ]['field_ids'][] = $field_id_str;
				}
			} else {
				foreach ( $stack as $index => $open_section ) {
					$stack[ $index ]['field_ids'][] = $field_id_str;
				}
			}
		}

		while ( ! empty( $stack ) ) {
			$current = array_pop( $stack );
			$sections[ $current['start_id'] ] = array(
				'end_id'    => '',
				'field_ids' => $current['field_ids'],
			);
		}

		return $sections;
	}

	/**
	 * Hide section members when their section start field is hidden.
	 *
	 * @param array $visible_map Visibility map keyed by field ID.
	 * @param array $sections    Section config from build_sections_config().
	 * @return bool Whether any visibility value changed.
	 */
	public static function apply_section_visibility( &$visible_map, $sections ) {
		if ( empty( $sections ) || ! is_array( $sections ) ) {
			return false;
		}

		$has_changes = false;

		foreach ( $sections as $start_id => $section ) {
			$start_id_int = absint( $start_id );

			if ( ! empty( $visible_map[ $start_id_int ] ) ) {
				continue;
			}

			$field_ids = isset( $section['field_ids'] ) && is_array( $section['field_ids'] ) ? $section['field_ids'] : array();

			foreach ( $field_ids as $field_id_str ) {
				$field_id = absint( $field_id_str );

				if ( ! isset( $visible_map[ $field_id ] ) || false !== $visible_map[ $field_id ] ) {
					$visible_map[ $field_id ] = false;
					$has_changes              = true;
				}
			}
		}

		return $has_changes;
	}

	/**
	 * Collect all field IDs that belong to any section group.
	 *
	 * @param array $sections Section config from build_sections_config().
	 * @return array
	 */
	public static function get_all_section_field_ids( $sections ) {
		$field_ids = array();

		if ( empty( $sections ) || ! is_array( $sections ) ) {
			return $field_ids;
		}

		foreach ( $sections as $section ) {
			if ( empty( $section['field_ids'] ) || ! is_array( $section['field_ids'] ) ) {
				continue;
			}

			foreach ( $section['field_ids'] as $field_id ) {
				$field_ids[ (string) $field_id ] = true;
			}
		}

		return array_keys( $field_ids );
	}

	/**
	 * Compute which form fields are visible for the submitted item meta.
	 *
	 * @param int   $form_id    Form ID.
	 * @param array $item_meta  Submitted item meta values.
	 * @param array $fields     Optional preloaded fields.
	 * @return array
	 */
	public static function compute_visibility_map( $form_id, $item_meta, $fields = array() ) {
		$fields = ! empty( $fields ) ? $fields : Form_Builder_Fields::get_form_fields( $form_id );

		$field_map      = array();
		$visible_map    = array();
		$logic_by_field = array();

		foreach ( $fields as $field ) {
			$field_id = self::get_field_id( $field );

			if ( ! $field_id ) {
				continue;
			}

			$field_map[ $field_id ]   = $field;
			$visible_map[ $field_id ] = true;

			if ( ! self::supports_target_field( self::get_field_type( $field ) ) ) {
				continue;
			}

			$logic = self::sanitize_from_post( Form_Builder_Fields::get_option( $field, 'conditional_logic' ), $field_id, $fields );

			if ( ! empty( $logic['enabled'] ) && ! empty( $logic['groups'] ) ) {
				$logic_by_field[ $field_id ] = $logic;
			}
		}

		$sections = self::build_sections_config( $fields );

		if ( empty( $logic_by_field ) && empty( $sections ) ) {
			return $visible_map;
		}

		for ( $i = 0; $i < self::MAX_ITERATIONS; $i++ ) {
			$has_changes = false;

			foreach ( $logic_by_field as $field_id => $logic ) {
				$is_visible = self::evaluate_field_visible( $logic, $field_map, $item_meta, $visible_map );

				if ( ! isset( $visible_map[ $field_id ] ) || $visible_map[ $field_id ] !== $is_visible ) {
					$visible_map[ $field_id ] = $is_visible;
					$has_changes              = true;
				}
			}

			if ( ! empty( $sections ) && self::apply_section_visibility( $visible_map, $sections ) ) {
				$has_changes = true;
			}

			if ( ! $has_changes ) {
				break;
			}
		}

		return $visible_map;
	}

	/**
	 * Filter submitted item meta to visible fields only.
	 *
	 * @param array $item_meta     Submitted item meta.
	 * @param array $visibility_map Visibility map keyed by field ID.
	 * @return array
	 */
	public static function filter_item_meta_by_visibility( $item_meta, $visibility_map ) {
		if ( ! is_array( $item_meta ) ) {
			return array();
		}

		$filtered = array();

		foreach ( $item_meta as $field_id => $value ) {
			$field_id = absint( $field_id );

			if ( ! isset( $visibility_map[ $field_id ] ) || $visibility_map[ $field_id ] ) {
				$filtered[ $field_id ] = $value;
			}
		}

		return $filtered;
	}

	/**
	 * Evaluate whether one target field should be visible.
	 *
	 * @param array $logic         Conditional logic payload for the target field.
	 * @param array $field_map     Map of form fields keyed by field ID.
	 * @param array $item_meta     Submitted item meta.
	 * @param array $visibility_map Visibility map keyed by field ID.
	 * @return bool
	 */
	private static function evaluate_field_visible( $logic, $field_map, $item_meta, $visibility_map ) {
		if ( empty( $logic['groups'] ) ) {
			return true;
		}

		foreach ( $logic['groups'] as $group ) {
			$group_matches = true;

			foreach ( $group as $rule ) {
				$dependency_field_id = absint( $rule['field_id'] );

				if ( ! isset( $field_map[ $dependency_field_id ] ) ) {
					$group_matches = false;
					break;
				}

				if ( isset( $visibility_map[ $dependency_field_id ] ) && ! $visibility_map[ $dependency_field_id ] ) {
					$group_matches = false;
					break;
				}

				if ( ! self::rule_matches( $field_map[ $dependency_field_id ], $rule, self::get_submitted_field_value( $item_meta, $dependency_field_id ) ) ) {
					$group_matches = false;
					break;
				}
			}

			if ( $group_matches ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether one rule matches the submitted dependency value.
	 *
	 * @param object|array $dependency_field Dependency field.
	 * @param array        $rule             Conditional logic rule.
	 * @param mixed        $raw_value        Submitted raw value.
	 * @return bool
	 */
	private static function rule_matches( $dependency_field, $rule, $raw_value ) {
		$field_type = self::get_field_type( $dependency_field );
		$operator   = isset( $rule['operator'] ) ? $rule['operator'] : '';
		$value      = self::dependency_field_uses_nested_matrix_meta( $field_type )
			? self::flatten_scalar_strings_for_rule( $raw_value )
			: self::normalize_submitted_value( $raw_value );
		$expected   = isset( $rule['value'] ) ? $rule['value'] : '';

		if ( 'empty' === $operator ) {
			if ( in_array( $field_type, array( 'date', 'time' ), true ) ) {
				return false;
			}

			return self::is_empty_value( $value );
		}

		if ( 'not_empty' === $operator ) {
			return ! self::is_empty_value( $value );
		}

		if ( self::negative_operator_insufficient_input( $dependency_field, $operator, $value ) ) {
			return false;
		}

		if ( is_array( $value ) && 'contains' === $operator ) {
			$expected = trim( (string) $expected );

			if ( '' === $expected ) {
				return false;
			}

			foreach ( $value as $item ) {
				if ( is_array( $item ) ) {
					continue;
				}

				if ( false !== strpos( trim( (string) $item ), $expected ) ) {
					return true;
				}
			}

			return false;
		}

		if ( is_array( $value ) ) {
			$value = array_values(
				array_filter(
					array_map(
						static function ( $item ) {
							return trim( (string) $item );
						},
						$value
					),
					static function ( $item ) {
						return '' !== $item;
					}
				)
			);

			if ( 'is' === $operator ) {
				return in_array( (string) $expected, $value, true );
			}

			if ( 'is_not' === $operator ) {
				return ! in_array( (string) $expected, $value, true );
			}

			return false;
		}

		$value    = trim( (string) $value );
		$expected = trim( (string) $expected );

		if ( in_array( $field_type, array( 'date', 'time' ), true ) ) {
			return self::rule_matches_date_or_time( $dependency_field, $field_type, $operator, $value, $expected );
		}

		if ( in_array( $field_type, array( 'number', 'range_slider', 'spinner', 'star', 'scale' ), true ) ) {
			if ( 'between' === $operator ) {
				if ( '' === trim( (string) $value ) ) {
					return false;
				}

				$expected_trim = trim( (string) $expected );

				if ( '' === $expected_trim ) {
					return false;
				}

				$parts = explode( '|', $expected_trim, 2 );

				if ( count( $parts ) < 2 ) {
					return false;
				}

				$low_s  = formbuilder_sanitize_float( trim( $parts[0] ) );
				$high_s = formbuilder_sanitize_float( trim( $parts[1] ) );

				if ( '' === $low_s || '' === $high_s ) {
					return false;
				}

				$current_number = (float) $value;
				$low            = (float) $low_s;
				$high           = (float) $high_s;

				if ( $low > $high ) {
					$tmp  = $low;
					$low  = $high;
					$high = $tmp;
				}

				return $current_number >= $low && $current_number <= $high;
			}

			if ( '' === $value || '' === $expected ) {
				return false;
			}

			$current_number  = (float) $value;
			$expected_number = (float) $expected;

			switch ( $operator ) {
				case 'is':
					return $current_number == $expected_number;
				case 'is_not':
					return $current_number != $expected_number;
				case 'greater_than':
					return $current_number > $expected_number;
				case 'greater_than_or_equal':
					return $current_number >= $expected_number;
				case 'less_than':
					return $current_number < $expected_number;
				case 'less_than_or_equal':
					return $current_number <= $expected_number;
			}
		}

		switch ( $operator ) {
			case 'is':
				return $value === $expected;
			case 'is_not':
				return $value !== $expected;
			case 'contains':
				return '' !== $expected && false !== strpos( $value, $expected );
			case 'does_not_contain':
				return '' !== $expected && false === strpos( $value, $expected );
		}

		return false;
	}

	/**
	 * Sanitize a rule comparison value.
	 *
	 * @param string $field_type Field type.
	 * @param string $operator   Operator.
	 * @param mixed  $value      Raw value.
	 * @return string
	 */
	private static function sanitize_rule_value( $field_type, $operator, $value ) {
		if ( in_array( $operator, array( 'empty', 'not_empty' ), true ) ) {
			return '';
		}

		if ( in_array( $field_type, array( 'number', 'range_slider', 'spinner', 'star', 'scale' ), true ) ) {
			if ( 'between' === $operator ) {
				$raw = is_array( $value ) ? '' : (string) $value;
				$parts = explode( '|', $raw, 2 );

				if ( count( $parts ) < 2 ) {
					return '';
				}

				$low_s  = formbuilder_sanitize_float( trim( $parts[0] ) );
				$high_s = formbuilder_sanitize_float( trim( $parts[1] ) );

				if ( '' === $low_s || '' === $high_s ) {
					return '';
				}

				$low  = (float) $low_s;
				$high = (float) $high_s;

				if ( $low > $high ) {
					$tmp  = $low_s;
					$low_s = $high_s;
					$high_s = $tmp;
				}

				return $low_s . '|' . $high_s;
			}

			$sanitized_number = formbuilder_sanitize_float( is_array( $value ) ? '' : $value );
			return '' === $sanitized_number ? '' : (string) $sanitized_number;
		}

		return is_array( $value ) ? '' : sanitize_text_field( wp_unslash( $value ) );
	}

	/**
	 * Get dependency fields keyed by ID, excluding the current field.
	 *
	 * @param array $available_fields Available form fields.
	 * @param int   $current_field_id Current field ID.
	 * @return array
	 */
	private static function get_available_dependency_fields_by_id( $available_fields, $current_field_id ) {
		$fields_by_id = array();

		foreach ( (array) $available_fields as $field ) {
			$field_id   = self::get_field_id( $field );
			$field_type = self::get_field_type( $field );

			if ( ! $field_id || $field_id === absint( $current_field_id ) || ! self::supports_dependency_field( $field_type ) ) {
				continue;
			}

			$fields_by_id[ $field_id ] = $field;
		}

		return $fields_by_id;
	}

	/**
	 * Get and cache form fields for admin-side conditional logic rendering.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	private static function get_form_fields_for_admin( $form_id ) {
		static $form_fields_cache = array();

		$form_id = absint( $form_id );

		if ( ! isset( $form_fields_cache[ $form_id ] ) ) {
			$form_fields_cache[ $form_id ] = Form_Builder_Fields::get_form_fields( $form_id );
		}

		return $form_fields_cache[ $form_id ];
	}

	/**
	 * Get a human-friendly admin label for a field.
	 *
	 * @param object|array $field Field data.
	 * @return string
	 */
	private static function get_field_admin_label( $field ) {
		$field_label = wp_strip_all_tags( (string) self::get_field_name( $field ) );
		$field_id    = self::get_field_id( $field );

		if ( '' === trim( $field_label ) ) {
			$field_label = ucfirst( str_replace( '_', ' ', self::get_field_type( $field ) ) );
		}

		if ( $field_id ) {
			return sprintf(
				/* translators: %1$s: field label, %2$d: numeric field ID */
				__( '%1$s (ID %2$d)', 'admin-site-enhancements' ),
				$field_label,
				$field_id
			);
		}

		return $field_label;
	}

	/**
	 * Whether the dependency field submits nested arrays (Likert / matrix) that need recursive flattening for rules.
	 *
	 * @param string $field_type Field type.
	 * @return bool
	 */
	private static function dependency_field_uses_nested_matrix_meta( $field_type ) {
		if ( 'likert_matrix_scale' === $field_type || 'matrix_of_dropdowns' === $field_type ) {
			return true;
		}

		return 0 === strpos( (string) $field_type, 'matrix_of_variable_dropdowns' );
	}

	/**
	 * Collect all scalar string values from nested matrix/Likert payloads for conditional comparisons.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return array
	 */
	private static function flatten_scalar_strings_for_rule( $value ) {
		$out = array();

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( is_array( $item ) ) {
					$out = array_merge( $out, self::flatten_scalar_strings_for_rule( $item ) );
				} else {
					$out[] = sanitize_text_field( wp_unslash( (string) $item ) );
				}
			}
		} else {
			$out[] = sanitize_text_field( wp_unslash( (string) $value ) );
		}

		return $out;
	}

	/**
	 * Normalize a submitted field value for comparisons.
	 *
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	private static function normalize_submitted_value( $value ) {
		if ( is_array( $value ) ) {
			return array_map(
				static function ( $item ) {
					if ( is_array( $item ) ) {
						return '';
					}

					return sanitize_text_field( wp_unslash( $item ) );
				},
				$value
			);
		}

		return sanitize_text_field( wp_unslash( (string) $value ) );
	}

	/**
	 * Check whether a value should be considered empty.
	 *
	 * @param mixed $value Value to check.
	 * @return bool
	 */
	private static function is_empty_value( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( '' !== trim( (string) $item ) ) {
					return false;
				}
			}

			return true;
		}

		return '' === trim( (string) $value );
	}

	/**
	 * Whether the field type uses typed free-text input for negative-operator gating.
	 *
	 * @param string $field_type Field type slug.
	 * @return bool
	 */
	private static function field_type_uses_typed_negative_gate( $field_type ) {
		return in_array(
			(string) $field_type,
			array( 'text', 'textarea', 'email', 'url', 'phone', 'name', 'address' ),
			true
		);
	}

	/**
	 * Whether typed text is shorter than the minimum for negative-operator evaluation.
	 *
	 * @param string $field_type Field type slug.
	 * @param mixed  $value      Normalized dependency value.
	 * @return bool
	 */
	private static function negative_operator_typed_length_too_short( $field_type, $value ) {
		if ( ! self::field_type_uses_typed_negative_gate( $field_type ) ) {
			return false;
		}

		if ( is_array( $value ) ) {
			$sum = 0;
			foreach ( $value as $item ) {
				if ( is_array( $item ) ) {
					continue;
				}
				$sum += strlen( trim( (string) $item ) );
			}

			return $sum < 2;
		}

		return strlen( trim( (string) $value ) ) < 2;
	}

	/**
	 * Whether is_not / does_not_contain must not match yet (inconclusive).
	 *
	 * @param object|array $dependency_field Dependency field.
	 * @param string       $operator         Rule operator.
	 * @param mixed        $value            Normalized dependency value.
	 * @return bool
	 */
	private static function negative_operator_insufficient_input( $dependency_field, $operator, $value ) {
		if ( ! in_array( $operator, array( 'is_not', 'does_not_contain' ), true ) ) {
			return false;
		}

		if ( self::is_empty_value( $value ) ) {
			return true;
		}

		$field_type = self::get_field_type( $dependency_field );

		return self::negative_operator_typed_length_too_short( $field_type, $value );
	}

	/**
	 * Map jQuery UI datepicker format strings (field option) to PHP date() format for parsing.
	 *
	 * @param string $jquery_format Format from field settings.
	 * @return string|null PHP format or null if unknown.
	 */
	private static function jquery_ui_date_format_to_php( $jquery_format ) {
		$map = array(
			'MM dd, yy' => 'F d, Y',
			'yy-mm-dd'  => 'Y-m-d',
			'mm/dd/yy'  => 'm/d/Y',
			'dd/mm/yy'  => 'd/m/Y',
		);

		return isset( $map[ $jquery_format ] ) ? $map[ $jquery_format ] : null;
	}

	/**
	 * Parse a date string from a date dependency field to a Unix timestamp at start of day (site timezone).
	 *
	 * @param object|array $dependency_field Dependency field.
	 * @param string       $string           Raw date string.
	 * @return int|null Timestamp or null if unparseable.
	 */
	private static function parse_dependency_date_string( $dependency_field, $string ) {
		$string = trim( (string) $string );

		if ( '' === $string ) {
			return null;
		}

		$jquery_format = Form_Builder_Fields::get_option( $dependency_field, 'date_format' );
		if ( ! is_string( $jquery_format ) || '' === $jquery_format ) {
			$jquery_format = 'MM dd, yy';
		}

		$php_format = self::jquery_ui_date_format_to_php( $jquery_format );
		$tz         = wp_timezone();

		if ( $php_format ) {
			$dt = DateTimeImmutable::createFromFormat( $php_format, $string, $tz );

			if ( $dt instanceof DateTimeImmutable ) {
				$errors = DateTimeImmutable::getLastErrors();

				if ( empty( $errors['warning_count'] ) && empty( $errors['error_count'] ) ) {
					return $dt->setTime( 0, 0, 0 )->getTimestamp();
				}
			}
		}

		try {
			$fallback = new DateTimeImmutable( $string, $tz );
		} catch ( Exception $e ) {
			return null;
		}

		return $fallback->setTime( 0, 0, 0 )->getTimestamp();
	}

	/**
	 * Parse a time string (jquery-timepicker g:ia) to minutes from midnight (0–1439).
	 *
	 * @param string $string Raw time string.
	 * @return int|null Minutes or null if unparseable.
	 */
	private static function parse_dependency_time_minutes( $string ) {
		$string = trim( (string) $string );

		if ( '' === $string ) {
			return null;
		}

		$tz = wp_timezone();

		foreach ( array( 'g:ia', 'H:i', 'G:i' ) as $fmt ) {
			$dt = DateTimeImmutable::createFromFormat( $fmt, strtolower( $string ), $tz );

			if ( $dt instanceof DateTimeImmutable ) {
				$errors = DateTimeImmutable::getLastErrors();

				if ( empty( $errors['warning_count'] ) && empty( $errors['error_count'] ) ) {
					return (int) $dt->format( 'H' ) * 60 + (int) $dt->format( 'i' );
				}
			}
		}

		try {
			$dt = new DateTimeImmutable( $string, $tz );
		} catch ( Exception $e ) {
			return null;
		}

		return (int) $dt->format( 'H' ) * 60 + (int) $dt->format( 'i' );
	}

	/**
	 * Evaluate conditional rules for date and time dependency fields.
	 *
	 * @param object|array $dependency_field Dependency field.
	 * @param string       $field_type      `date` or `time`.
	 * @param string       $operator        Rule operator.
	 * @param string       $value           Normalized submitted value.
	 * @param string       $expected        Rule comparison value.
	 * @return bool
	 */
	private static function rule_matches_date_or_time( $dependency_field, $field_type, $operator, $value, $expected ) {
		if ( '' === $value || self::is_empty_value( $value ) ) {
			return false;
		}

		if ( 'date' === $field_type ) {
			$current_ts = self::parse_dependency_date_string( $dependency_field, $value );

			if ( null === $current_ts ) {
				return false;
			}

			if ( 'between' === $operator ) {
				$parts = explode( '|', $expected, 2 );

				if ( count( $parts ) < 2 ) {
					return false;
				}

				$start = self::parse_dependency_date_string( $dependency_field, trim( $parts[0] ) );
				$end   = self::parse_dependency_date_string( $dependency_field, trim( $parts[1] ) );

				if ( null === $start || null === $end ) {
					return false;
				}

				if ( $start > $end ) {
					$tmp   = $start;
					$start = $end;
					$end   = $tmp;
				}

				return $current_ts >= $start && $current_ts <= $end;
			}

			if ( '' === $expected ) {
				return false;
			}

			$expected_ts = self::parse_dependency_date_string( $dependency_field, $expected );

			if ( null === $expected_ts ) {
				return false;
			}

			switch ( $operator ) {
				case 'before':
					return $current_ts < $expected_ts;
				case 'before_or_equal':
					return $current_ts <= $expected_ts;
				case 'after':
					return $current_ts > $expected_ts;
				case 'after_or_equal':
					return $current_ts >= $expected_ts;
			}

			return false;
		}

		if ( 'time' === $field_type ) {
			$current = self::parse_dependency_time_minutes( $value );

			if ( null === $current ) {
				return false;
			}

			if ( 'between' === $operator ) {
				$parts = explode( '|', $expected, 2 );

				if ( count( $parts ) < 2 ) {
					return false;
				}

				$start = self::parse_dependency_time_minutes( trim( $parts[0] ) );
				$end   = self::parse_dependency_time_minutes( trim( $parts[1] ) );

				if ( null === $start || null === $end ) {
					return false;
				}

				if ( $start > $end ) {
					$tmp   = $start;
					$start = $end;
					$end   = $tmp;
				}

				return $current >= $start && $current <= $end;
			}

			if ( '' === $expected ) {
				return false;
			}

			$expected_minutes = self::parse_dependency_time_minutes( $expected );

			if ( null === $expected_minutes ) {
				return false;
			}

			switch ( $operator ) {
				case 'before':
					return $current < $expected_minutes;
				case 'before_or_equal':
					return $current <= $expected_minutes;
				case 'after':
					return $current > $expected_minutes;
				case 'after_or_equal':
					return $current >= $expected_minutes;
			}
		}

		return false;
	}

	/**
	 * Get the submitted value for a field ID.
	 *
	 * @param array $item_meta Submitted item meta.
	 * @param int   $field_id  Field ID.
	 * @return mixed
	 */
	private static function get_submitted_field_value( $item_meta, $field_id ) {
		return isset( $item_meta[ $field_id ] ) ? $item_meta[ $field_id ] : '';
	}

	/**
	 * Get a field ID from a field record.
	 *
	 * @param object|array $field Field data.
	 * @return int
	 */
	public static function get_field_id( $field ) {
		return absint( self::get_field_value( $field, 'id' ) );
	}

	/**
	 * Get the field type from a field record.
	 *
	 * @param object|array $field Field data.
	 * @return string
	 */
	public static function get_field_type( $field ) {
		return (string) self::get_field_value( $field, 'type' );
	}

	/**
	 * Get the field name from a field record.
	 *
	 * @param object|array $field Field data.
	 * @return string
	 */
	private static function get_field_name( $field ) {
		return (string) self::get_field_value( $field, 'name' );
	}

	/**
	 * Read a value from an array or object field record.
	 *
	 * @param object|array $field Field data.
	 * @param string       $key   Property/key.
	 * @return mixed
	 */
	private static function get_field_value( $field, $key ) {
		if ( is_array( $field ) ) {
			return isset( $field[ $key ] ) ? $field[ $key ] : '';
		}

		if ( is_object( $field ) && isset( $field->{$key} ) ) {
			return $field->{$key};
		}

		return '';
	}
}
