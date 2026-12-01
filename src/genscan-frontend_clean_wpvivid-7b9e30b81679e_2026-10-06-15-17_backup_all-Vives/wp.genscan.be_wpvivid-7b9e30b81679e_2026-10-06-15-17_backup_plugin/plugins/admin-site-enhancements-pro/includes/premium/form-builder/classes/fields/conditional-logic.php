<?php
defined( 'ABSPATH' ) || die();

$conditional_logic = Form_Builder_Conditional_Logic::get_admin_logic(
	$form_id,
	$field_id,
	Form_Builder_Fields::get_option( $field, 'conditional_logic' )
);

$dependency_fields       = Form_Builder_Conditional_Logic::get_admin_dependency_fields( $form_id, $field_id );
$dependency_fields_by_id = array();
$operator_labels         = Form_Builder_Conditional_Logic::get_operator_labels();
$render_groups           = ! empty( $conditional_logic['groups'] ) ? $conditional_logic['groups'] : array(
	array(
		Form_Builder_Conditional_Logic::get_default_rule(),
	),
);

foreach ( $dependency_fields as $dependency_field ) {
	$dependency_fields_by_id[ absint( $dependency_field['id'] ) ] = $dependency_field;
}

$render_rule = static function( $rule = array() ) use ( $dependency_fields, $dependency_fields_by_id, $operator_labels ) {
	$rule                 = wp_parse_args( $rule, Form_Builder_Conditional_Logic::get_default_rule() );
	$selected_field_id    = absint( $rule['field_id'] );
	$selected_operator    = isset( $rule['operator'] ) ? (string) $rule['operator'] : '';
	$selected_value       = isset( $rule['value'] ) ? (string) $rule['value'] : '';
	$selected_field       = isset( $dependency_fields_by_id[ $selected_field_id ] ) ? $dependency_fields_by_id[ $selected_field_id ] : null;
	$available_operators  = $selected_field ? $selected_field['operators'] : array();
	$hide_value_field     = in_array( $selected_operator, array( 'empty', 'not_empty' ), true ) || empty( $selected_operator );
	$dep_type_for_slot    = ( $selected_field && isset( $selected_field['type'] ) ) ? $selected_field['type'] : '';
	$is_between_value_slot = (
		! $hide_value_field
		&& 'between' === $selected_operator
		&& $selected_field
		&& in_array(
			$dep_type_for_slot,
			array( 'date', 'time', 'number', 'range_slider', 'spinner', 'star', 'scale' ),
			true
		)
	);
	$between_start_val    = '';
	$between_end_val      = '';
	$between_numeric_step = 'any';

	if ( $is_between_value_slot ) {
		$between_parts = explode( '|', $selected_value, 2 );
		$between_start_val = isset( $between_parts[0] ) ? trim( (string) $between_parts[0] ) : '';
		$between_end_val   = isset( $between_parts[1] ) ? trim( (string) $between_parts[1] ) : '';

		if ( in_array( $dep_type_for_slot, array( 'number', 'range_slider', 'spinner' ), true ) && isset( $selected_field['numeric_step'] ) ) {
			$between_numeric_step = (string) $selected_field['numeric_step'];
		}
	}
	?>
	<div class="fb-cl-rule">
		<div class="fb-cl-rule-inputs">
			<div class="fb-cl-field-row">
				<select class="fb-cl-field-id" data-name-part="field_id">
					<option value=""><?php esc_html_e( 'Select field', 'admin-site-enhancements' ); ?></option>
					<?php foreach ( $dependency_fields as $dependency_field ) { ?>
						<option
							value="<?php echo esc_attr( $dependency_field['id'] ); ?>"
							data-field-type="<?php echo esc_attr( $dependency_field['type'] ); ?>"
							data-operators="<?php echo esc_attr( wp_json_encode( $dependency_field['operators'] ) ); ?>"
							<?php if ( 'date' === $dependency_field['type'] && isset( $dependency_field['date_format'] ) ) { ?>
							data-date-format="<?php echo esc_attr( $dependency_field['date_format'] ); ?>"
							<?php } ?>
							<?php if ( 'time' === $dependency_field['type'] ) { ?>
							data-time-step="<?php echo isset( $dependency_field['step'] ) ? esc_attr( (string) $dependency_field['step'] ) : '60'; ?>"
							data-min-time="<?php echo isset( $dependency_field['min_time'] ) ? esc_attr( $dependency_field['min_time'] ) : ''; ?>"
							data-max-time="<?php echo isset( $dependency_field['max_time'] ) ? esc_attr( $dependency_field['max_time'] ) : ''; ?>"
							<?php } ?>
							<?php if ( in_array( $dependency_field['type'], array( 'number', 'range_slider', 'spinner' ), true ) && isset( $dependency_field['numeric_step'] ) ) { ?>
							data-numeric-step="<?php echo esc_attr( $dependency_field['numeric_step'] ); ?>"
							<?php } ?>
							<?php selected( $selected_field_id, absint( $dependency_field['id'] ) ); ?>
						>
							<?php echo esc_html( $dependency_field['label'] ); ?>
						</option>
					<?php } ?>
				</select>
			</div>

			<select class="fb-cl-operator" data-name-part="operator">
				<option value=""><?php esc_html_e( 'Select operator', 'admin-site-enhancements' ); ?></option>
				<?php foreach ( $available_operators as $operator ) { ?>
					<option value="<?php echo esc_attr( $operator ); ?>" <?php selected( $selected_operator, $operator ); ?>>
						<?php echo esc_html( isset( $operator_labels[ $operator ] ) ? $operator_labels[ $operator ] : $operator ); ?>
					</option>
				<?php } ?>
			</select>

			<span class="fb-cl-value-slot<?php echo $hide_value_field ? ' fb-hidden' : ''; ?><?php echo $is_between_value_slot ? ' fb-cl-value-slot-between' : ''; ?>">
				<?php if ( $is_between_value_slot ) : ?>
					<span class="fb-cl-value-between-wrap">
						<span class="fb-cl-value-between-field">
							<span class="fb-cl-value-between-label"><?php esc_html_e( 'Start', 'admin-site-enhancements' ); ?></span>
							<?php if ( in_array( $dep_type_for_slot, array( 'number', 'range_slider', 'spinner', 'star', 'scale' ), true ) ) : ?>
								<input
									type="number"
									class="fb-cl-value-between-input"
									autocomplete="off"
									placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
									step="<?php echo esc_attr( $between_numeric_step ); ?>"
									value="<?php echo esc_attr( $between_start_val ); ?>"
								/>
							<?php else : ?>
								<input
									type="text"
									class="fb-cl-value-between-input"
									autocomplete="off"
									placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
									value="<?php echo esc_attr( $between_start_val ); ?>"
								/>
							<?php endif; ?>
						</span>
						<span class="fb-cl-value-between-field">
							<span class="fb-cl-value-between-label"><?php esc_html_e( 'End', 'admin-site-enhancements' ); ?></span>
							<?php if ( in_array( $dep_type_for_slot, array( 'number', 'range_slider', 'spinner', 'star', 'scale' ), true ) ) : ?>
								<input
									type="number"
									class="fb-cl-value-between-input"
									autocomplete="off"
									placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
									step="<?php echo esc_attr( $between_numeric_step ); ?>"
									value="<?php echo esc_attr( $between_end_val ); ?>"
								/>
							<?php else : ?>
								<input
									type="text"
									class="fb-cl-value-between-input"
									autocomplete="off"
									placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
									value="<?php echo esc_attr( $between_end_val ); ?>"
								/>
							<?php endif; ?>
						</span>
					</span>
					<input
						type="hidden"
						class="fb-cl-value"
						data-name-part="value"
						value="<?php echo esc_attr( $selected_value ); ?>"
					/>
				<?php else : ?>
					<input
						type="text"
						class="fb-cl-value"
						data-name-part="value"
						value="<?php echo esc_attr( $selected_value ); ?>"
						placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
					/>
				<?php endif; ?>
			</span>
		</div>

		<div class="fb-cl-rule-footer">
			<span class="fb-cl-rule-connector-slot"></span>
			<div class="fb-cl-rule-actions">
				<button type="button" class="button-link fb-cl-add-rule" aria-label="<?php esc_attr_e( 'Add condition', 'admin-site-enhancements' ); ?>">
					<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
				</button>
				<button type="button" class="button-link fb-cl-remove-rule" aria-label="<?php esc_attr_e( 'Remove condition', 'admin-site-enhancements' ); ?>">
					<span class="dashicons dashicons-minus" aria-hidden="true"></span>
				</button>
			</div>
		</div>
	</div>
	<?php
};

$render_group = static function( $group = array() ) use ( $render_rule ) {
	$group = ! empty( $group ) ? $group : array(
		Form_Builder_Conditional_Logic::get_default_rule(),
	);
	?>
	<div class="fb-cl-group">
		<div class="fb-cl-rules">
			<?php foreach ( $group as $rule ) { ?>
				<?php $render_rule( $rule ); ?>
			<?php } ?>
		</div>
	</div>
	<?php
};
?>

<div class="fb-form-row fb-cl-toggle-row">
	<label class="fb-cl-toggle-label" for="fb-cl-toggle-<?php echo absint( $field_id ); ?>">
		<input type="hidden" name="field_options[conditional_logic_<?php echo absint( $field_id ); ?>][enabled]" value="0" />
		<input
			type="checkbox"
			id="fb-cl-toggle-<?php echo absint( $field_id ); ?>"
			name="field_options[conditional_logic_<?php echo absint( $field_id ); ?>][enabled]"
			value="1"
			class="fb-cl-toggle"
			<?php checked( ! empty( $conditional_logic['enabled'] ) ); ?>
		/>
		<?php esc_html_e( 'Enable conditional logic', 'admin-site-enhancements' ); ?>
	</label>
</div>

<div class="fb-form-row fb-cl-builder-panel<?php echo ! empty( $conditional_logic['enabled'] ) ? '' : ' fb-hidden'; ?>">
	<div
		class="fb-cl-root"
		data-field-id="<?php echo absint( $field_id ); ?>"
		data-operator-labels="<?php echo esc_attr( wp_json_encode( $operator_labels ) ); ?>"
		data-and-label="<?php esc_attr_e( 'and', 'admin-site-enhancements' ); ?>"
		data-or-label="<?php esc_attr_e( 'or', 'admin-site-enhancements' ); ?>"
		data-select-operator-label="<?php esc_attr_e( 'Select operator', 'admin-site-enhancements' ); ?>"
		data-value-placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
		data-between-placeholder="<?php esc_attr_e( 'Value', 'admin-site-enhancements' ); ?>"
		data-between-start-label="<?php esc_attr_e( 'Start', 'admin-site-enhancements' ); ?>"
		data-between-end-label="<?php esc_attr_e( 'End', 'admin-site-enhancements' ); ?>"
	>
		<?php if ( empty( $dependency_fields ) ) { ?>
			<p class="description">
				<?php esc_html_e( 'Add another compatible field before using conditional logic.', 'admin-site-enhancements' ); ?>
			</p>
		<?php } else { ?>
			<p class="description">
				<?php esc_html_e( 'Show this field if', 'admin-site-enhancements' ); ?>
			</p>

			<div class="fb-cl-groups">
				<?php foreach ( $render_groups as $group ) { ?>
					<?php $render_group( $group ); ?>
				<?php } ?>
			</div>

			<p class="fb-cl-add-group-wrap">
				<button type="button" class="button fb-cl-add-group"><?php esc_html_e( 'Add rule group', 'admin-site-enhancements' ); ?></button>
			</p>

			<p class="description fb-cl-required-note<?php echo empty( $field['required'] ) ? ' fb-hidden' : ''; ?>">
				<?php
				/* translators: Help text when both Required and conditional logic are enabled for a field. */
				esc_html_e( 'When shown, this field is required.', 'admin-site-enhancements' );
				?>
			</p>

			<template class="fb-cl-group-template">
				<?php
				$render_group(
					array(
						Form_Builder_Conditional_Logic::get_default_rule(),
					)
				);
				?>
			</template>

			<template class="fb-cl-rule-template">
				<?php $render_rule( Form_Builder_Conditional_Logic::get_default_rule() ); ?>
			</template>
		<?php } ?>
	</div>
</div>
