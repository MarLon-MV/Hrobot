<?php
defined( 'ABSPATH' ) || die();

class Form_Builder_Field_Section_End extends Form_Builder_Field_Section_Marker {

    protected $type = 'section_end';

    protected function get_section_role() {
        return 'end';
    }

}
