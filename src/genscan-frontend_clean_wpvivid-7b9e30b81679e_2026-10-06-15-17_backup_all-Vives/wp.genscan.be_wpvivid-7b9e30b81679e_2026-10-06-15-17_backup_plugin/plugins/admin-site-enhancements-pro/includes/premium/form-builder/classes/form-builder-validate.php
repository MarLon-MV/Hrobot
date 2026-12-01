<?php

defined( 'ABSPATH' ) || die();

class Form_Builder_Validate {

    public static function validate( $values, $visible_fields = array(), $fields = array() ) {
        $errors = array();
        self::sanitize_entries( $values );

        if ( ! isset( $values['form_id'] ) || !isset( $values['item_meta'] ) ) {
            $errors['form'] = esc_html__( 'There was a problem with your submission. Please try again.', 'admin-site-enhancements' );
            return $errors;
        }

        if ( Form_Builder_Helper::is_admin_page() && is_user_logged_in() && ( ! isset( $values['formbuilder_submit_entry_' . $values['form_id']] ) || !wp_verify_nonce( $values['formbuilder_submit_entry_' . $values['form_id']], 'formbuilder_submit_entry_nonce' ) )) {
            $errors['form'] = esc_html__( 'Nounce Error', 'admin-site-enhancements' );
        }

        $fields = ! empty( $fields ) ? $fields : Form_Builder_Fields::get_form_fields( $values['form_id'] );

        /*
         * Phase A: validate all fields except CAPTCHA-like widgets.
         * Phase B: validate ALTCHA / reCAPTCHA / Turnstile only if Phase A passed.
         */
        $errors = self::validate_fields( $values, $visible_fields, $fields, null, array( 'include_captcha' => false ) );

        if ( empty( $errors ) ) {
            $errors = self::validate_fields( $values, $visible_fields, $fields, null, array( 'include_captcha' => true, 'captcha_only' => true ) );
        }

        return $errors;
    }

    /**
     * Validate a subset (or all) of fields.
     *
     * @param array      $values         Submitted values.
     * @param array      $visible_fields Visibility map field_id => bool.
     * @param array      $fields         Field objects.
     * @param array|null $field_ids      Optional allowlist of field IDs (strings/ints).
     * @param array      $args           {
     *     @type bool $include_captcha Include captcha-like fields.
     *     @type bool $captcha_only    Only validate captcha-like fields.
     * }
     * @return array
     */
    public static function validate_fields( $values, $visible_fields = array(), $fields = array(), $field_ids = null, $args = array() ) {
        $errors = array();
        $include_captcha = ! empty( $args['include_captcha'] );
        $captcha_only = ! empty( $args['captcha_only'] );
        $captcha_like_types = array( 'altcha', 'captcha', 'turnstile' );
        $layout_skip_types = array( 'section_start', 'section_end', 'page_break' );

        $allowlist = null;
        if ( is_array( $field_ids ) ) {
            $allowlist = array_map( 'strval', $field_ids );
        }

        foreach ( $fields as $field ) {
            $field_id_str = (string) $field->id;

            if ( null !== $allowlist && ! in_array( $field_id_str, $allowlist, true ) ) {
                continue;
            }

            if ( isset( $visible_fields[ $field->id ] ) && ! $visible_fields[ $field->id ] ) {
                continue;
            }

            // Also support string keys in visibility map.
            if ( isset( $visible_fields[ $field_id_str ] ) && ! $visible_fields[ $field_id_str ] ) {
                continue;
            }

            if ( in_array( $field->type, $layout_skip_types, true ) ) {
                continue;
            }

            $is_captcha = in_array( $field->type, $captcha_like_types, true );

            if ( $captcha_only && ! $is_captcha ) {
                continue;
            }

            if ( ! $include_captcha && $is_captcha ) {
                continue;
            }

            self::validate_field( $field, $errors, $values );
        }

        return $errors;
    }

    public static function validate_field( $field, &$errors, $values ) {
        $field_id = $field->id;
        if ( $field->type == 'altcha' ) {
            $value = isset( $values['altcha'] ) ? $values['altcha'] : '';    
        } elseif ( $field->type == 'captcha' ) {
            $value = isset( $values['g-recaptcha-response'] ) ? $values['g-recaptcha-response'] : '';        
        } elseif ( $field->type == 'turnstile' ) {
            $value = isset( $values['cf-turnstile-response'] ) ? $values['cf-turnstile-response'] : '';
        } else {
            $value = isset( $values['item_meta'][$field_id] ) ? $values['item_meta'][$field_id] : '';
        }
        
        if ( ! is_array( $value ) ) {
            $value = trim( $value );

            if ( $field->required == '1' && empty( $value ) ) {
                $errors['field' . $field_id] = Form_Builder_Fields::get_error_msg( $field, 'blank' );
            }
        }

        self::validate_field_types( $errors, $field, $value );
    }

    public static function validate_field_types(&$errors, $field, $value ) {
        $field_obj = Form_Builder_Fields::get_field_object( $field );
        $args['errors'] = $errors;
        $args['value'] = $value;
        $args['id'] = $field->id;

        $new_errors = $field_obj->validate( $args );

        if ( ! empty( $new_errors ) ) {
            $errors = array_merge( $errors, $new_errors );
        }
    }

    public static function sanitize_entries( $values ) {
        $sanitize_method = array(
            'formbuilder_action' => 'sanitize_title',
            'form_id' => 'absint',
            'form_key' => 'sanitize_title',
            'ip' => 'sanitize_title',
            'delivery_status' => 'rest_sanitize_boolean',
            'ip' => 'sanitize_title',
            'user_id' => 'absint',
            'status' => 'sanitize_title',
            'g-recaptcha-response' => 'sanitize_title'
        );
        return self::sanitize_request( $sanitize_method, $values );
    }

    public static function sanitize_request( $sanitize_method, $values ) {
        $temp_values = $values;
        foreach ( $temp_values as $k => $val ) {
            if ( isset( $sanitize_method[$k] ) ) {
                $values[$k] = call_user_func( $sanitize_method[$k], $val );
            }
        }
        return $values;
    }

}
