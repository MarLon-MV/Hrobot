<?php
defined( 'ABSPATH' ) || die();

class Form_Builder_Field_Section_Start extends Form_Builder_Field_Section_Marker {

    protected $type = 'section_start';

    protected function get_section_role() {
        return 'start';
    }

}
