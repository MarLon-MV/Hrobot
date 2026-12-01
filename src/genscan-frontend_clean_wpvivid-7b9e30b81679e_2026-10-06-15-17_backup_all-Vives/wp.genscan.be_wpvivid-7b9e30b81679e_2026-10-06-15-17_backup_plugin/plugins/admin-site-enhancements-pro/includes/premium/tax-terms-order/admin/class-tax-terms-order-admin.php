<?php

/**
 * @package   Tax_Terms_Order
 * @subpackage Tax_Terms_Order/admin

 */
class Tax_Terms_Order_Admin {

	private $plugin_name;
	private $version;
	
	public function __construct( $plugin_name, $version ) {

		$this->plugin_name = $plugin_name;
		$this->version = $version;
		add_action( 'admin_menu', array( $this, 'add_terms_order_menu' ) );
		add_filter( 'terms_clauses', array( $this, 'maybe_apply_custom_order' ), 10, 3);
		add_filter( 'get_terms_orderby', array( $this, 'get_terms_orderby' ), 1, 2);
		add_action( 'wp_ajax_update-taxonomy-order', array( $this, 'save_terms_order' ) );
		add_action( 'admin_footer', array( $this, 'add_order_button_on_terms_list' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_terms_list_scripts' ) );
	}

	public function enqueue_styles() {

		wp_enqueue_style( $this->plugin_name, TTO_ASSETS_URL . 'css/tax-terms-order-admin.css', array(), $this->version, 'all' );
	
	}

	public function enqueue_scripts() {
		wp_enqueue_script( 
			'jquery' 
		);  
        wp_enqueue_script( 
        	'jquery-ui-sortable', 
        	'', 
        	array( 'jquery' ) 
        );
		wp_enqueue_script( 
			$this->plugin_name, 
			TTO_ASSETS_URL . 'js/tax-terms-order-admin.js', 
			array( 'jquery-ui-sortable' ), 
			$this->version, 
			false 
		);
	}

	/**
	 * Get context for showing the Order button on taxonomy term list screens.
	 *
	 * @since 8.9.0
	 * @return array|false {
	 *     @type string $taxonomy  Taxonomy slug.
	 *     @type string $post_type Post type slug for the Terms Order page.
	 * }
	 */
	private function get_terms_list_order_button_context() {
		global $pagenow, $taxnow;

		if ( 'edit-tags.php' !== $pagenow || ! current_user_can( 'manage_categories' ) ) {
			return false;
		}

		$taxonomy = ! empty( $taxnow ) ? sanitize_key( $taxnow ) : '';

		if ( empty( $taxonomy ) && isset( $_GET['taxonomy'] ) ) {
			$taxonomy = sanitize_key( wp_unslash( $_GET['taxonomy'] ) );
		}

		if ( empty( $taxonomy ) || ! taxonomy_exists( $taxonomy ) ) {
			return false;
		}

		$taxonomy_obj = get_taxonomy( $taxonomy );

		if ( empty( $taxonomy_obj->hierarchical ) ) {
			return false;
		}

		$options                      = get_option( ASENHA_SLUG_U, array() );
		$terms_order_for              = isset( $options['terms_order_for'] ) ? $options['terms_order_for'] : array();
		$terms_order_enabled_post_types = array();

		foreach ( $terms_order_for as $post_type_slug => $is_custom_order_enabled ) {
			if ( $is_custom_order_enabled ) {
				$terms_order_enabled_post_types[] = $post_type_slug;
			}
		}

		if ( empty( $terms_order_enabled_post_types ) ) {
			return false;
		}

		$object_types = isset( $taxonomy_obj->object_type ) ? (array) $taxonomy_obj->object_type : array();
		$post_type    = '';

		if ( isset( $_GET['post_type'] ) ) {
			$requested_post_type = sanitize_key( wp_unslash( $_GET['post_type'] ) );

			if (
				in_array( $requested_post_type, $object_types, true )
				&& in_array( $requested_post_type, $terms_order_enabled_post_types, true )
			) {
				$post_type = $requested_post_type;
			}
		}

		if ( empty( $post_type ) ) {
			foreach ( $object_types as $object_type ) {
				if ( in_array( $object_type, $terms_order_enabled_post_types, true ) ) {
					$post_type = $object_type;
					break;
				}
			}
		}

		if ( empty( $post_type ) ) {
			return false;
		}

		return array(
			'taxonomy'  => $taxonomy,
			'post_type' => $post_type,
		);
	}

	/**
	 * Build the Terms Order admin URL for a post type and taxonomy.
	 *
	 * @since 8.9.0
	 * @param string $post_type Post type slug.
	 * @param string $taxonomy  Taxonomy slug.
	 * @return string
	 */
	private function get_terms_order_page_url( $post_type, $taxonomy ) {
		$query_args = array(
			'page'     => $post_type . '-terms-order',
			'taxonomy' => $taxonomy,
		);

		if ( 'attachment' === $post_type ) {
			return add_query_arg( $query_args, admin_url( 'upload.php' ) );
		}

		if ( 'post' !== $post_type ) {
			$query_args['post_type'] = $post_type;
		}

		return add_query_arg( $query_args, admin_url( 'edit.php' ) );
	}

	/**
	 * Output the Order button markup on taxonomy term list screens.
	 *
	 * @since 8.9.0
	 */
	public function add_order_button_on_terms_list() {
		$context = $this->get_terms_list_order_button_context();

		if ( false === $context ) {
			return;
		}

		$order_url = $this->get_terms_order_page_url( $context['post_type'], $context['taxonomy'] );
		?>
		<div id="terms-order-button">
			<a class="button" href="<?php echo esc_url( $order_url ); ?>"><?php esc_html_e( 'Order', 'admin-site-enhancements' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Enqueue list-table assets for the Order button on edit-tags.php.
	 *
	 * @since 8.9.0
	 */
	public function enqueue_terms_list_scripts() {
		if ( false === $this->get_terms_list_order_button_context() ) {
			return;
		}

		wp_enqueue_style(
			'tax-terms-order-list-tables',
			TTO_ASSETS_URL . 'css/list-tables-terms-order.css',
			array(),
			$this->version
		);

		wp_enqueue_script(
			'tax-terms-order-list-tables',
			TTO_ASSETS_URL . 'js/list-tables-terms-order.js',
			array( 'jquery' ),
			$this->version,
			false
		);
	}
		
	public function add_terms_order_menu() {

		$options = get_option( ASENHA_SLUG_U, array() );
		$terms_order_for = $options['terms_order_for'];
		$terms_order_enabled_post_types = array();

		foreach ( $options['terms_order_for'] as $post_type_slug => $is_custom_order_enabled ) {
			if ( $is_custom_order_enabled ) {
				$terms_order_enabled_post_types[] = $post_type_slug;
			}
		}

        foreach( $terms_order_enabled_post_types as $post_type ) {

			$post_type_taxonomies = get_object_taxonomies( $post_type );

			// Get the hierarchical taxonomies for the post type

			foreach ( $post_type_taxonomies as $key => $taxonomy_name ) {
                $taxonomy_info = get_taxonomy( $taxonomy_name );

                if ( empty( $taxonomy_info->hierarchical ) ||  $taxonomy_info->hierarchical !== TRUE ) {
                    unset( $post_type_taxonomies[$key] );
                }
            }
            
            // Add terms ordering submenu only if there's at least 1 hierarchical taxonomy for the post type

            if ( count( $post_type_taxonomies ) > 0 ) {

	            if ( 'post' == $post_type ) {
					
	                add_submenu_page(
	                	'edit.php', 
	                	__( 'Terms Order', 'admin-site-enhancements' ), 
	                	__( 'Terms Order', 'admin-site-enhancements' ), 
	                	'manage_categories', 
	                	$post_type . '-terms-order', 
	                	array( $this, 'terms_ordering_page' ) 
	                );
				
				} elseif ( 'attachment' == $post_type ) {
					
	                add_submenu_page(
	                	'upload.php', 
	                	__( 'Terms Order', 'admin-site-enhancements' ), 
	                	__( 'Terms Order', 'admin-site-enhancements' ), 
	                	'manage_categories', 
	                	$post_type . '-terms-order',
	                	array($this, 'terms_ordering_page') 
	                );   
				
				} else {
					
	                add_submenu_page(
	                	'edit.php?post_type='.$post_type, 
	                	__( 'Terms Order', 'admin-site-enhancements' ), 
	                	__( 'Terms Order', 'admin-site-enhancements' ), 
	                	'manage_categories', 
	                	$post_type . '-terms-order', 
	                	array( $this, 'terms_ordering_page' ) 
	                );
				
				}

			}
		}
	}

	public function terms_ordering_page() {
        global $wpdb, $wp_locale;
        
        // Get post type data

        $post_type 	= isset( $_GET['post_type'] ) ? sanitize_key( $_GET['post_type'] ) : '';

        if ( empty( $post_type ) ) {
            $screen = get_current_screen();
                
            if ( isset( $screen->post_type ) && ! empty( $screen->post_type ) ) {
                $post_type = $screen->post_type;
			} else {
                switch ( $screen->parent_file ) {
                    case 'upload.php':
                        $post_type = 'attachment';
                    	break;            
					default:
						$post_type = 'post';   
				}
			}       
		} 
                                        
        $post_type_data = get_post_type_object( $post_type );
        $post_type_label = $post_type_data->label;
        
        // Get taxonomy data

        $taxonomy 	= isset( $_GET['taxonomy'] ) ? sanitize_key( $_GET['taxonomy'] ) : '';
        
        if ( ! taxonomy_exists( $taxonomy ) ) {
            $taxonomy = '';
		}
		
		// Pass on class instance when assembling the terms ordering page

		$instance = $this;

		include( 'templates/terms-ordering-page.php' ); 
            
    }

	public function tto_terms_list( $taxonomy ) {
        $args = array(
            'orderby' 		=> 'term_order',
            'depth' 		=> 0,
            'child_of' 		=> 0,
            'hide_empty'	=> 0,
        );

		$taxonomy_terms = get_terms( $taxonomy, $args );

        $output = '';

        if ( count( $taxonomy_terms ) > 0 ) {
            // Pre-compute which term IDs have at least one child so the Walker
            // can add empty drop-zone <ul> elements only to true leaf terms.
            $term_ids_with_children = array_values(
                array_unique(
                    array_filter(
                        array_column( (array) $taxonomy_terms, 'parent' )
                    )
                )
            );
            $args['term_ids_with_children'] = $term_ids_with_children;

            $output = $this->tax_terms_order_list_hierarchy( $taxonomy_terms, $args['depth'], $args );
        }

        echo wp_kses_post( $output );                
    }
        
    public function tax_terms_order_list_hierarchy( $taxonomy_terms, $depth, $r ) {
        $walker = new Tax_Terms_Order_Walker; 
        $args = array( $taxonomy_terms, $depth, $r );
        return call_user_func_array( array( &$walker, 'walk' ), $args );
    }
		
	public function maybe_apply_custom_order( $clauses, $taxonomies, $args ) {		

		$options = get_option( ASENHA_SLUG_U, array() );
		$is_rest_request = ( defined( 'REST_REQUEST' ) && REST_REQUEST );

		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			$is_rest_request = true;
		}

		// Get the post types for which taxonomy terms are custom ordered

		$terms_order_for = $options['terms_order_for'];
		$terms_order_enabled_post_types = array();

		foreach ( $options['terms_order_for'] as $post_type_slug => $is_custom_order_enabled ) {
			if ( $is_custom_order_enabled ) {
				$terms_order_enabled_post_types[] = $post_type_slug;
			}
		}

        foreach ( $terms_order_enabled_post_types as $terms_order_post_type ) {

			$post_type_taxonomies = get_object_taxonomies( $terms_order_post_type );

			// Get the hierarchical taxonomies for the post type

			foreach ( $post_type_taxonomies as $key => $taxonomy_name ) {
                $taxonomy_info = get_taxonomy( $taxonomy_name );

                if ( empty( $taxonomy_info->hierarchical ) ||  $taxonomy_info->hierarchical !== TRUE ) {
                    unset( $post_type_taxonomies[$key] );
                }
            }

			// Check if the current taxonomy are part of taxonomies for which custom order is enabled
	        $taxonomy_matches = array_intersect( $taxonomies, $post_type_taxonomies );
            
            foreach ( $taxonomies as $taxonomy ) {
            	$taxonomy_info = get_taxonomy( $taxonomy );
            	if ( is_object( $taxonomy_info ) ) {
	            	$taxonomy_is_for = $taxonomy_info->object_type;
	            	foreach ( $taxonomy_is_for as $taxonomy_post_type ) {

	            		// Only enable custom order logic if the post type's taxonomy is enabled for custom order of terms
	            		if ( $taxonomy_post_type == $terms_order_post_type && is_array( $taxonomy_matches ) && count( $taxonomy_matches ) > 0 ) {
	            			
							if ( apply_filters( 'tto/get_terms_orderby/ignore', FALSE, $clauses['orderby'], $args ) ) {
					            return $clauses;
					        }

					        // Admin terms order (regular admin page requests — not REST)

					        if ( is_admin() ) {
					            if ( isset( $_GET['orderby'] ) && $_GET['orderby'] != 'term_order' ) {
					                return $clauses;
								}
					            
					            if ( ( ! isset( $args['ignore_term_order'] ) || ( isset( $args['ignore_term_order'] ) && $args['ignore_term_order'] !== TRUE ) ) ) {
					                $clauses['orderby'] = 'ORDER BY t.term_order';
								}
					                
					            return $clauses;
							}

							// Block editor terms order.
							// Gutenberg taxonomy panels fetch terms via the REST API (/wp-json/), for which
							// is_admin() returns false. Handle those requests explicitly so the custom order
							// is always reflected in the block editor regardless of the frontend setting.

							if ( $is_rest_request ) {
								if ( ( ! isset( $args['ignore_term_order'] ) || ( isset( $args['ignore_term_order'] ) && $args['ignore_term_order'] !== TRUE ) ) ) {
									$clauses['orderby'] = 'ORDER BY t.term_order';
								}

								return $clauses;
							}

							// Frontend terms order

							$terms_order_frontend = isset( $options['terms_order_frontend'] ) ? $options['terms_order_frontend'] : false;
					        
					    	if ( $terms_order_frontend ) {
					            if ( ( ! isset( $args['ignore_term_order'] ) || ( isset( $args['ignore_term_order'] ) && $args['ignore_term_order'] !== TRUE ) ) ) {
						            $clauses['orderby'] = 'ORDER BY t.term_order';        		
								}
					    	}

	            		}
	            	}
            	}
            }
            
        }
        
        return $clauses; 
	}
		
	public function get_terms_orderby( $orderby, $args ) {
            if ( apply_filters( 'tto/get_terms_orderby/ignore', FALSE, $orderby, $args ) ) {
                return $orderby;
			}
                
            if ( isset( $args['orderby'] ) && $args['orderby'] == "term_order" && $orderby != "term_order" ) {
                return "t.term_order";
            }
                
            return $orderby;
    }
		
	public function save_terms_order() {
            global $wpdb;
            
            if  ( ! wp_verify_nonce( $_POST['nonce'], 'update-taxonomy-order' ) ) {
                die();
			}

            // Taxonomy is needed to update the correct wp_term_taxonomy row.
            $taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( $_POST['taxonomy'] ) : '';
            
            $data = stripslashes( sanitize_text_field( $_POST['order'] ) );
            $unserialised_data = json_decode( $data, TRUE );

            $should_sync_wpml = $this->is_wpml_active()
                && ! $this->is_wpml_independent_terms_order_enabled()
                && ! empty( $taxonomy );
                    
            if ( is_array( $unserialised_data ) ) {
				foreach ( $unserialised_data as $key => $values ) {
                    // Derive parent term ID from the serialized key.
                    // Key "0" means top-level (parent = 0).
                    // Key "item_123" means the term is a child of term 123.
                    if ( '0' === (string) $key || 0 === $key ) {
                        $parent_id = 0;
                    } else {
                        $parent_id = absint( str_replace( 'item_', '', $key ) );
                    }
						
					$items = explode("&", $values);
					unset($item);
					foreach ( $items as $item_key => $item_ ) {
						$items[$item_key] = trim( str_replace( "item[]=", "", $item_ ) );
					}
						
					if ( is_array( $items ) && count( $items ) > 0 ) {
						foreach ( $items as $item_key => $term_id ) {
                            // Guard against empty values that arise from
                            // serializing empty placeholder drop-zone lists.
                            if ( '' === $term_id ) {
                                continue;
                            }

                            $term_id = absint( $term_id );
                            $term_order = $item_key + 1;

							// Update display order in wp_terms.
							$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                                $wpdb->terms,
                                array( 'term_order' => $term_order ),
                                array( 'term_id'    => $term_id )
                            );

                            // Update the parent relationship in wp_term_taxonomy
                            // so cross-level drags persist the new hierarchy.
                            if ( ! empty( $taxonomy ) ) {
                                $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                                    $wpdb->term_taxonomy,
                                    array( 'parent'   => $parent_id ),
                                    array( 'term_id'  => $term_id, 'taxonomy' => $taxonomy )
                                );
                            }

                            if ( $should_sync_wpml ) {
                                $this->sync_term_order_to_wpml_translations( $term_id, $term_order, $parent_id, $taxonomy );
                            }
						}
						clean_term_cache( $items );
					} 
				}
			}
                
            do_action('tto/update-order');
             
            die();
    }

    /**
     * Whether WPML Multilingual CMS is active.
     *
     * @since 8.9.1
     *
     * @return bool
     */
    private function is_wpml_active() {
        return defined( 'ICL_SITEPRESS_VERSION' );
    }

    /**
     * Whether independent per-language Terms Order is enabled.
     *
     * When false (default), term_order and parent are synced to WPML translations
     * after each Terms Order drag-and-drop save.
     *
     * @since 8.9.1
     *
     * @return bool
     */
    private function is_wpml_independent_terms_order_enabled() {
        $options = get_option( ASENHA_SLUG_U, array() );

        return ! empty( $options['terms_order_wpml_independent'] );
    }

    /**
     * Copy term_order and mapped parent onto WPML translations of a term.
     *
     * @since 8.9.1
     *
     * @param int    $term_id    Source term ID.
     * @param int    $term_order Display order (1-based).
     * @param int    $parent_id  Source-language parent term ID (0 for top-level).
     * @param string $taxonomy   Taxonomy slug.
     * @return void
     */
    private function sync_term_order_to_wpml_translations( $term_id, $term_order, $parent_id, $taxonomy ) {
        global $wpdb;

        if ( ! $this->is_wpml_active() ) {
            return;
        }

        $term_id    = absint( $term_id );
        $term_order = (int) $term_order;
        $parent_id  = absint( $parent_id );
        $taxonomy   = sanitize_key( $taxonomy );

        if ( $term_id <= 0 || empty( $taxonomy ) ) {
            return;
        }

        $is_translated_taxonomy = apply_filters( 'wpml_is_translated_taxonomy', null, $taxonomy );

        if ( ! $is_translated_taxonomy ) {
            return;
        }

        $element_type = 'tax_' . $taxonomy;
        $trid         = $this->get_wpml_term_trid( $term_id, $element_type );

        if ( $trid <= 0 ) {
            return;
        }

        $translations = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );

        if ( ! is_array( $translations ) || empty( $translations ) ) {
            return;
        }

        foreach ( $translations as $translation ) {
            if ( ! is_object( $translation ) || empty( $translation->element_id ) ) {
                continue;
            }

            $translation_id = absint( $translation->element_id );

            if ( $translation_id <= 0 || $translation_id === $term_id ) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mirrors Content Order WPML sync; avoid term save side effects.
            $wpdb->update(
                $wpdb->terms,
                array(
                    'term_order' => $term_order,
                ),
                array(
                    'term_id' => $translation_id,
                )
            );

            $translated_parent_id = 0;

            if ( $parent_id > 0 ) {
                $translation_lang = isset( $translation->language_code ) ? $translation->language_code : '';

                if ( is_string( $translation_lang ) && '' !== $translation_lang ) {
                    $translated_parent_id = $this->get_translated_term_id( $parent_id, $taxonomy, $translation_lang );
                }
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep translated hierarchy aligned with source parent.
            $wpdb->update(
                $wpdb->term_taxonomy,
                array(
                    'parent' => $translated_parent_id,
                ),
                array(
                    'term_id'  => $translation_id,
                    'taxonomy' => $taxonomy,
                )
            );

            clean_term_cache( $translation_id, $taxonomy );
        }
    }

    /**
     * Resolve the WPML trid for a taxonomy term.
     *
     * wpml_element_trid often returns null for tax_* elements; fall back to
     * wpml_element_language_details / SitePress::get_element_language_details().
     *
     * @since 8.9.1
     *
     * @param int    $term_id      Term ID.
     * @param string $element_type WPML element type (tax_{taxonomy}).
     * @return int
     */
    private function get_wpml_term_trid( $term_id, $element_type ) {
        $term_id      = absint( $term_id );
        $element_type = sanitize_key( $element_type );

        if ( $term_id <= 0 || empty( $element_type ) ) {
            return 0;
        }

        $trid = (int) apply_filters( 'wpml_element_trid', null, $term_id, $element_type );

        if ( $trid > 0 ) {
            return $trid;
        }

        $details = apply_filters(
            'wpml_element_language_details',
            null,
            array(
                'element_id'   => $term_id,
                'element_type' => $element_type,
            )
        );

        if ( is_object( $details ) && ! empty( $details->trid ) ) {
            return (int) $details->trid;
        }

        if ( is_array( $details ) && ! empty( $details['trid'] ) ) {
            return (int) $details['trid'];
        }

        global $sitepress;

        if ( is_object( $sitepress ) && method_exists( $sitepress, 'get_element_language_details' ) ) {
            $details = $sitepress->get_element_language_details( $term_id, $element_type );

            if ( is_object( $details ) && ! empty( $details->trid ) ) {
                return (int) $details->trid;
            }
        }

        return 0;
    }

    /**
     * Map a term ID to its translation in a target language.
     *
     * @since 8.9.1
     *
     * @param int    $term_id     Source term ID.
     * @param string $taxonomy    Taxonomy slug.
     * @param string $target_lang Target language code.
     * @return int Translated term ID, or 0 if unavailable.
     */
    private function get_translated_term_id( $term_id, $taxonomy, $target_lang ) {
        $term_id     = absint( $term_id );
        $taxonomy    = sanitize_key( $taxonomy );
        $target_lang = (string) $target_lang;

        if ( $term_id <= 0 || empty( $taxonomy ) || '' === $target_lang ) {
            return 0;
        }

        $mapped_id = apply_filters( 'wpml_object_id', $term_id, $taxonomy, false, $target_lang );

        if ( ! empty( $mapped_id ) ) {
            return absint( $mapped_id );
        }

        $element_type = 'tax_' . $taxonomy;
        $trid         = $this->get_wpml_term_trid( $term_id, $element_type );

        if ( $trid <= 0 ) {
            return 0;
        }

        $translations = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );

        if ( ! is_array( $translations ) ) {
            global $sitepress;

            if ( is_object( $sitepress ) && method_exists( $sitepress, 'get_element_translations' ) ) {
                $translations = $sitepress->get_element_translations( $trid, $element_type );
            }
        }

        if ( ! is_array( $translations ) ) {
            return 0;
        }

        foreach ( $translations as $language_code => $translation ) {
            $translation_lang = is_object( $translation ) && ! empty( $translation->language_code )
                ? (string) $translation->language_code
                : (string) $language_code;

            if ( $translation_lang !== $target_lang ) {
                continue;
            }

            $element_id = is_object( $translation ) ? absint( $translation->element_id ) : absint( $translation );

            if ( $element_id > 0 ) {
                return $element_id;
            }
        }

        return 0;
    }

}
