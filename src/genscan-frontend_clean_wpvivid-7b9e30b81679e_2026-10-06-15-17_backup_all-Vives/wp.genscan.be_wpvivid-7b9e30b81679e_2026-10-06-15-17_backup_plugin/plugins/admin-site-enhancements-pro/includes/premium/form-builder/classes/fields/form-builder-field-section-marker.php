<?php
defined( 'ABSPATH' ) || die();

abstract class Form_Builder_Field_Section_Marker extends Form_Builder_Field_Type {

    /**
     * Section role for the marker: start or end.
     *
     * @return string
     */
    abstract protected function get_section_role();

    public function field_settings_for_type() {
        return array(
            'name'             => false,
            'value'            => false,
            'label'            => true,
            'max'              => false,
            'invalid'          => false,
            'clear_on_focus'   => false,
            'classes'          => false,
            'range'            => false,
            'format'           => false,
            'max_width'        => false,
            'field_alignment'  => false,
            'rows'             => false,
            'min_time'         => false,
            'max_time'         => false,
            'date_format'      => false,
            'required'         => false,
            'content'          => false,
            'css'              => false,
            'auto_width'       => false,
            'webhook_key'      => false,
            'default'          => false,
            'description'      => false,
            'image_max_width'  => false,
        );
    }

    protected function extra_field_default_opts() {
        return array(
            'grid_id' => 'fb-grid-12',
        );
    }

    public function get_builder_html() {
        $this->input_html();
    }

    public function get_frontend_html() {
        $this->input_html();
    }

    protected function input_html() {
        $field = $this->get_field();
        $role  = $this->get_section_role();

        if ( is_admin() && ! Form_Builder_Helper::is_preview_page() ) {
            ?>
            <div class="fb-section-marker-preview">
                <span id="fb-editor-field-label-text-<?php echo esc_attr( $field['id'] ); ?>" class="fb-section-marker-preview__label">
                    <?php echo esc_html( $field['name'] ); ?>
                </span>
            </div>
            <?php
            return;
        }

        ?>
        <div
            class="fb-section-marker fb-section-<?php echo esc_attr( $role ); ?>"
            data-section-id="<?php echo esc_attr( $field['id'] ); ?>"
            data-section-role="<?php echo esc_attr( $role ); ?>"
            aria-hidden="true"
        ></div>
        <?php
    }

}
