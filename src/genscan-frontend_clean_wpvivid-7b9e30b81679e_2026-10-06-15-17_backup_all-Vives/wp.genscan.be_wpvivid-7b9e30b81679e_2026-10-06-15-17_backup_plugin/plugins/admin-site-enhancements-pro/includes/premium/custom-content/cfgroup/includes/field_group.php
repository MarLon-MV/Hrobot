<?php

class cfgroup_field_group
{
    public $cache;


    /*
    ================================================================
        Load all field groups
    ================================================================
    */
    public function load_field_groups() {
        global $wpdb;

        if ( isset( $this->cache['field_groups'] ) ) {
            return $this->cache['field_groups'];
        }

        $sql = "
        SELECT p.ID, p.post_title,
            m1.meta_value as fields,
            m2.meta_value AS rules,
            m3.meta_value AS extras
        FROM $wpdb->posts p
        INNER JOIN $wpdb->postmeta m1 ON m1.post_id = p.ID AND m1.meta_key = 'cfgroup_fields'
        INNER JOIN $wpdb->postmeta m2 ON m2.post_id = p.ID AND m2.meta_key = 'cfgroup_rules'
        INNER JOIN $wpdb->postmeta m3 ON m3.post_id = p.ID AND m3.meta_key = 'cfgroup_extras'
        WHERE p.post_status = 'publish'";
        $results = $wpdb->get_results( $sql );

        $output = [];
        foreach ( $results as $result ) {
            $output[ $result->ID ] = [
                'title'     => $result->post_title,
                'fields'    => unserialize( $result->fields ),
                'rules'     => unserialize( $result->rules ),
                'extras'    => unserialize( $result->extras )
            ];
            $output[ $result->ID ] = apply_filters( 'asenha_cfgroup_loaded_group', $output[ $result->ID ], (int) $result->ID );
        }

        $this->cache['field_groups'] = $output;

        return $output;
    }


    /*
    ================================================================
        Import field groups
    ================================================================
    */
    public function import( $options ) {
        global $wpdb;

        if ( ! empty( $options['import_code'] ) ) {

            // Collect stats
            $stats = [];

            // Get all existing field group names
            $existing_groups = $wpdb->get_col( "SELECT post_name FROM {$wpdb->posts} WHERE post_type = 'asenha_cfgroup'" );

            // Repeater through field groups
            foreach ( $options['import_code'] as $group ) {

                // Make sure this field group doesn't exist
                if ( ! in_array( $group['post_name'], $existing_groups ) ) {

                    // Insert new post
                    $post_id = wp_insert_post( [
                        'post_title' => $group['post_title'],
                        'post_name' => $group['post_name'],
                        'post_type' => 'asenha_cfgroup',
                        'post_status' => 'publish',
                        'post_content' => '',
                        'post_content_filtered' => '',
                        'post_excerpt' => '',
                        'to_ping' => '',
                        'pinged' => '',
                    ] );

                    // Generate new field IDs
                    $field_id_mapping = [];
                    // $next_field_id = (int) get_option( 'cfgroup_next_field_id' );
                    $options = get_option( ASENHA_SLUG_U . '_extra', array() );
                    $next_field_id = (int) $options['cfgroup_next_field_id'];
                    foreach ( $group['cfgroup_fields'] as $key => $data ) {

                        $id = $group['cfgroup_fields'][ $key ]['id'];
                        $parent_id = $group['cfgroup_fields'][ $key ]['parent_id'];
                        $field_id_mapping[ $id ] = $next_field_id;
                        $group['cfgroup_fields'][ $key ]['id'] = $next_field_id;
                        if ( 0 < (int) $parent_id ) {
                            $group['cfgroup_fields'][ $key ]['parent_id'] = $field_id_mapping[ $parent_id ];
                        }
                        if ( ! empty( $group['cfgroup_fields'][ $key ]['conditional_logic'] ) ) {
                            $group['cfgroup_fields'][ $key ]['conditional_logic'] = cfgroup_conditional_logic::remap_import_field_ids(
                                $group['cfgroup_fields'][ $key ]['conditional_logic'],
                                $field_id_mapping
                            );
                        }
                        $next_field_id++;
                    }

                    // update_option( 'cfgroup_next_field_id', $next_field_id );
                    $options['cfgroup_next_field_id'] = $next_field_id;
                    update_option( ASENHA_SLUG_U . '_extra', $options, true );
                    update_post_meta( $post_id, 'cfgroup_fields', $group['cfgroup_fields'] );
                    update_post_meta( $post_id, 'cfgroup_rules', $group['cfgroup_rules'] );
                    update_post_meta( $post_id, 'cfgroup_extras', $group['cfgroup_extras'] );

                    $stats['imported'][] = $group['post_title'];
                }
                else {
                    $stats['skipped'][] = $group['post_title'];
                }
            }

            $return = '';
            if ( ! empty( $stats['imported'] ) ) {
                $return .= '<div>' . __( 'Imported', 'admin-site-enhancements' ) . ': ' . implode( ', ', $stats['imported'] ) . '</div>';
            }
            if ( ! empty( $stats['skipped'] ) ) {
                $return .= '<div>' . __( 'Skipped', 'admin-site-enhancements' ) . ': ' . implode( ', ', $stats['skipped'] ) . '</div>';
            }
            return $return;
        }
        else {
            return '<div>' . __( 'Nothing to import', 'admin-site-enhancements' ) . '</div>';
        }
    }


    /*
    ================================================================
        Export field groups
    ================================================================
    */
    public function export( $options ) {
        global $wpdb;

        $post_ids = [];
        $field_groups = [];
        foreach ( $options['field_groups'] as $post_id ) {
            $post_ids[] = (int) $post_id;
        }

        $post_ids = implode( ',', $post_ids );
        $post_data = $wpdb->get_results( "SELECT ID, post_title, post_name FROM {$wpdb->posts} WHERE post_type = 'asenha_cfgroup' AND ID IN ($post_ids)" );

        foreach ( $post_data as $row ) {
            $field_groups[ $row->ID ] = [
                'post_title' => $row->post_title,
                'post_name' => $row->post_name,
            ];
        }

        $meta_data = $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE meta_key LIKE 'cfgroup_%' AND post_id IN ($post_ids)" );
        foreach ( $meta_data as $row ) {
            $value = unserialize( $row->meta_value );
            $field_groups[ $row->post_id ][ $row->meta_key ] = $value;
        }

        // Strip out the field group keys
        $temp = [];
        foreach ( $field_groups as $field_group ) {
            $temp[] = $field_group;
        }
        $field_groups = $temp;

        return $field_groups;
    }


    /**
     * Save field group settings
     * @param array $params
     */
    function save( $params = [] ) {
        global $wpdb, $options_pages_screens;

        $options_pages_screens_names = array();
        if ( is_array( $options_pages_screens ) && ! empty( $options_pages_screens ) ) {
            foreach ( $options_pages_screens as $options_page_screen ) {
                $options_pages_screens_names[] = $options_page_screen['name'];
            }            
        }
        // vi( $options_pages_screens_names );

        $post_id = $params['post_id'];

        /*---------------------------------------------------------------------------------------------
            Save fields
        ---------------------------------------------------------------------------------------------*/

        $weight = 0;
        $prev_fields = [];
        $current_field_ids = [];
        // $next_field_id = (int) get_option( 'cfgroup_next_field_id' );
        $options = get_option( ASENHA_SLUG_U . '_extra', array() );
        $next_field_id = (int) $options['cfgroup_next_field_id'];

        // Placement comes from the prepared save args. Those args are the packed
        // payload when the editor submitted one, so a truncated $_POST cannot
        // leave this read pointing at a partial request.
        $rules_input = ( isset( $params['rules'] ) && is_array( $params['rules'] ) ) ? $params['rules'] : array();
        $placement   = isset( $rules_input['placement'] ) ? $rules_input['placement'] : 'posts';
        if ( is_array( $placement ) ) {
            $placement = reset( $placement );
        }
        $placement = is_string( $placement ) ? wp_unslash( $placement ) : 'posts';

        $option_page_name = '';
        if ( isset( $rules_input['options_pages'] ) ) {
            $option_pages = $rules_input['options_pages'];
            if ( is_array( $option_pages ) ) {
                $option_page_name = (string) reset( $option_pages );
            } else {
                $option_page_name = (string) $option_pages;
            }
            $option_page_name = wp_unslash( $option_page_name );
        }
        // vi( $option_page_name );

        if ( 'options-pages' == $placement ) {
            $is_for_option_page = true;
        } else {
            $is_for_option_page = false;
        }
        // vi( $is_for_option_page );
        
        $options_pages = array();

        if ( $is_for_option_page ) {
            foreach ( $options_pages_screens as $options_page_screen ) {
                if ( in_array( $post_id, $options_page_screen['field_groups'] ) 
                    || ( in_array( $option_page_name, $options_pages_screens_names ) && ( $option_page_name == $options_page_screen['name'] ) )
                ) {
                    $options_pages[$options_page_screen['id']] = $options_page_screen['name'];
                }
            }
        }
        // vi( $options_pages );
        
        // Get existing fields for the field group
        $existing_fields = get_post_meta( $post_id, 'cfgroup_fields', true );
        
        if ( ! empty( $existing_fields ) ) {
            foreach ( $existing_fields as $item ) {
                $prev_fields[ $item['id'] ] = $item['name'];
            }
        }

        $new_fields = [];

        // Pass 1: assign IDs and build sibling map so conditional_logic can reference new fields in the same save.
        $prepared_fields = array();
        foreach ( $params['fields'] as $key => $field ) {
            $field = stripslashes_deep( $field );

            if ( ! isset( $field['type'] ) || ! isset( CFG()->fields[ $field['type'] ] ) ) {
                continue;
            }

            $field = CFG()->fields[ $field['type'] ]->pre_save_field( $field );

            $field['parent_id'] = empty( $field['parent_id'] ) ? 0 : (int) $field['parent_id'];
            $field['options']   = empty( $field['options'] ) ? array() : $field['options'];

            if ( 0 < (int) $field['id'] ) {
                $current_field_ids[] = $field['id'];

                if ( $field['name'] !== $prev_fields[ $field['id'] ] ) {
                    $wpdb->query(
                        $wpdb->prepare(
                            "
                            UPDATE {$wpdb->postmeta} m
                            INNER JOIN {$wpdb->prefix}asenha_cfgroup_values v ON v.meta_id = m.meta_id
                            SET meta_key = %s
                            WHERE v.field_id = %d",
                            $field['name'],
                            $field['id']
                        )
                    );
                }
            } else {
                $field['id'] = $next_field_id;
                $next_field_id++;
            }
            $prepared_fields[] = $field;
        }

        $siblings_by_id = array();
        foreach ( $prepared_fields as $field_row ) {
            $siblings_by_id[ (int) $field_row['id'] ] = $field_row;
        }

        foreach ( $prepared_fields as $field ) {
            $conditional_logic = array();
            if ( isset( $field['conditional_logic'] ) ) {
                $conditional_logic = cfgroup_conditional_logic::sanitize_from_post(
                    $field['conditional_logic'],
                    (int) $field['id'],
                    (int) $field['parent_id'],
                    $siblings_by_id
                );
            }

            $data = array(
                'id'                => $field['id'],
                'name'              => $field['name'],
                'label'             => $field['label'],
                'type'              => $field['type'],
                'notes'             => wp_kses_post( $field['notes'] ),
                'parent_id'         => $field['parent_id'],
                'weight'            => $weight,
                'options'           => $field['options'],
                'column_width'      => $field['column_width'],
                'option_pages'      => $options_pages,
                'conditional_logic' => $conditional_logic,
            );

            $new_fields[] = $data;

            $weight++;
        }
        // vi( $new_fields );

        $new_fields = apply_filters( 'asenha_cfgroup_save_field_group_fields', $new_fields, $post_id, $params, $prepared_fields );

        // Save the fields
        update_post_meta( $post_id, 'cfgroup_fields', $new_fields );

        // Update the field ID counter
        // update_option( 'cfgroup_next_field_id', $next_field_id );
        $options['cfgroup_next_field_id'] = $next_field_id;
        update_option( ASENHA_SLUG_U . '_extra', $options, true );

        // Remove values for deleted fields
        $deleted_field_ids = array_diff( array_keys( $prev_fields ), $current_field_ids );

        // Filter deleted field IDs before deleting meta
        $deleted_field_ids = apply_filters( 'cfgroup_deleted_field_ids', $deleted_field_ids );
        // vi( $deleted_field_ids );

        if ( 0 < count( $deleted_field_ids ) ) {
            $deleted_field_ids = implode( ',', $deleted_field_ids );
            $wpdb->query("
                DELETE v, m
                FROM {$wpdb->prefix}asenha_cfgroup_values v
                INNER JOIN {$wpdb->postmeta} m ON m.meta_id = v.meta_id
                WHERE v.field_id IN ($deleted_field_ids)"
            );
        }

        /*---------------------------------------------------------------------------------------------
            Save rules
        ---------------------------------------------------------------------------------------------*/

        $data = [];
        $rule_types = [ 
            'placement', 
            'post_types', 
            'post_formats', 
            'user_roles', 
            'post_ids', 
            'term_ids', 
            'page_templates', 
            'options_pages', 
            'taxonomies', 
        ];

        foreach ( $rule_types as $type ) {
            if ( ! empty( $params['rules'][ $type ] ) ) {

                // Break apart the autocomplete string
                if ( 'post_ids' == $type ) {
                    $params['rules'][ $type ] = explode( ',', $params['rules'][ $type ] );
                }

                $data[ $type ] = [
                    'operator' => $params['rules']['operator'][ $type ],
                    'values' => $params['rules'][ $type ],
                ];
            }
        }

        $data = apply_filters( 'cfgroup_save_field_group_rules', $data, $post_id );
        update_post_meta( $post_id, 'cfgroup_rules', $data );

        /*---------------------------------------------------------------------------------------------
            Save extras
        ---------------------------------------------------------------------------------------------*/

        $extras = isset( $params['extras'] ) && is_array( $params['extras'] ) ? $params['extras'] : [];

        // REST API opt-in applies to "On Posts" and "On Taxonomy Terms" placements.
        if ( ! in_array( $placement, array( 'posts', 'taxonomy-terms' ), true ) ) {
            $extras['show_in_rest_api'] = 0;
        } else {
            $extras['show_in_rest_api'] = ! empty( $extras['show_in_rest_api'] ) ? 1 : 0;
        }

        $extras = apply_filters( 'asenha_cfgroup_save_field_group_extras', $extras, $post_id, $params, $placement );
        update_post_meta( $post_id, 'cfgroup_extras', $extras );

        do_action( 'cfgroup_after_save_field_group', $post_id, $new_fields, $data, $extras );
    }
}

CFG()->field_group = new cfgroup_field_group();
