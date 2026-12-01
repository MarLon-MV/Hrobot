<?php
defined( 'ABSPATH' ) || die();

/**
 * Page Break layout field — splits a form into multi-step pages.
 *
 * Step titles are stored in form options (Form tab), not on this field.
 */
class Form_Builder_Field_Page_Break extends Form_Builder_Field_Type {

	protected $type = 'page_break';

	public function field_settings_for_type() {
		return array(
			'name'            => false,
			'value'           => false,
			'label'           => false,
			'max'             => false,
			'invalid'         => false,
			'clear_on_focus'  => false,
			'classes'         => false,
			'range'           => false,
			'format'          => false,
			'max_width'       => false,
			'field_alignment' => false,
			'rows'            => false,
			'min_time'        => false,
			'max_time'        => false,
			'date_format'     => false,
			'required'        => false,
			'content'         => false,
			'css'             => false,
			'auto_width'      => false,
			'webhook_key'     => false,
			'default'         => false,
			'description'     => false,
			'image_max_width' => false,
		);
	}

	protected function extra_field_default_opts() {
		return array(
			'grid_id' => 'fb-grid-12',
		);
	}

	public function get_new_field_defaults() {
		$defaults         = parent::get_new_field_defaults();
		$defaults['name'] = esc_html__( 'Page Break', 'admin-site-enhancements' );
		return $defaults;
	}

	public function get_builder_html() {
		$this->input_html();
	}

	public function get_frontend_html() {
		$this->input_html();
	}

	protected function input_html() {
		$field = $this->get_field();

		if ( is_admin() && ! Form_Builder_Helper::is_preview_page() ) {
			?>
			<div class="fb-page-break-marker-preview" data-page-break-field-id="<?php echo esc_attr( $field['id'] ); ?>">
				<span class="fb-page-break-marker-preview__badge"><?php esc_html_e( 'Page Break', 'admin-site-enhancements' ); ?></span>
				<span class="fb-page-break-marker-preview__title" data-step-marker-title></span>
			</div>
			<?php
			return;
		}

		?>
		<div
			class="fb-page-break-marker"
			data-page-break-id="<?php echo esc_attr( $field['id'] ); ?>"
			aria-hidden="true"
		></div>
		<?php
	}

}
