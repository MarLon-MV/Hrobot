<?php
defined( 'ABSPATH' ) || die();

/**
 * Draft / save-resume helpers for Form Builder entries.
 */
class Form_Builder_Entry_Drafts {

	/**
	 * Get a valid draft entry from request entry_id + resume_key.
	 *
	 * @param array $data    Parsed form data.
	 * @param int   $form_id Form ID.
	 * @return object|null
	 */
	public static function get_valid_draft_from_request( $data, $form_id ) {
		$entry_id   = isset( $data['fb_entry_id'] ) ? absint( $data['fb_entry_id'] ) : 0;
		$resume_key = isset( $data['fb_resume_key'] ) ? sanitize_text_field( $data['fb_resume_key'] ) : '';

		if ( ! $entry_id || '' === $resume_key ) {
			return null;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}asenha_formbuilder_entries WHERE id = %d AND form_id = %d AND resume_key = %s AND status = %s LIMIT 1",
				$entry_id,
				absint( $form_id ),
				$resume_key,
				'draft'
			)
		);

		return $row ? $row : null;
	}

	/**
	 * Create a draft entry.
	 *
	 * @param array  $values       Form values.
	 * @param string $resume_key   Resume token.
	 * @param int    $current_step Current step index.
	 * @return int|false
	 */
	public static function create_draft( $values, $resume_key, $current_step = 0 ) {
		global $wpdb;
		$current_user_id = get_current_user_id();
		$user_id         = $current_user_id ? $current_user_id : 0;
		$now             = sanitize_text_field( current_time( 'mysql' ) );

		$new_values = array(
			'delivery_status' => 0,
			'form_id'         => isset( $values['form_id'] ) ? absint( $values['form_id'] ) : 0,
			'created_at'      => $now,
			'updated_at'      => $now,
			'user_id'         => absint( $user_id ),
			'status'          => 'draft',
			'resume_key'      => sanitize_text_field( $resume_key ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$query_results = $wpdb->insert( $wpdb->prefix . 'asenha_formbuilder_entries', $new_values );
		if ( ! $query_results ) {
			return false;
		}

		$entry_id = (int) $wpdb->insert_id;
		self::replace_entry_meta( $entry_id, $values );
		self::set_draft_current_step( $entry_id, $current_step );

		return $entry_id;
	}

	/**
	 * Update draft meta and timestamp.
	 *
	 * @param int   $entry_id     Entry ID.
	 * @param array $values       Form values.
	 * @param int   $current_step Current step.
	 * @return void
	 */
	public static function update_draft_meta( $entry_id, $values, $current_step = 0 ) {
		global $wpdb;
		$entry_id = absint( $entry_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'asenha_formbuilder_entries',
			array(
				'updated_at' => sanitize_text_field( current_time( 'mysql' ) ),
			),
			array( 'id' => $entry_id )
		);

		self::replace_entry_meta( $entry_id, $values );
		self::set_draft_current_step( $entry_id, $current_step );
	}

	/**
	 * Finalize a draft into a published entry.
	 *
	 * @param int   $entry_id Entry ID.
	 * @param array $values   Form values.
	 * @return int
	 */
	public static function finalize_draft( $entry_id, $values ) {
		global $wpdb;
		$entry_id = absint( $entry_id );
		$now      = sanitize_text_field( current_time( 'mysql' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'asenha_formbuilder_entries',
			array(
				'status'          => 'published',
				'delivery_status' => 1,
				'updated_at'      => $now,
				'resume_key'      => null,
			),
			array( 'id' => $entry_id )
		);

		self::replace_entry_meta( $entry_id, $values );
		self::delete_draft_current_step( $entry_id );

		return $entry_id;
	}

	/**
	 * Replace entry meta from submitted values.
	 *
	 * @param int   $entry_id Entry ID.
	 * @param array $values   Form values.
	 * @return void
	 */
	public static function replace_entry_meta( $entry_id, $values ) {
		global $wpdb;
		$entry_id = absint( $entry_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}asenha_formbuilder_entry_meta WHERE item_id = %d AND field_id > %d",
				$entry_id,
				0
			)
		);

		if ( empty( $values['item_meta'] ) || ! is_array( $values['item_meta'] ) ) {
			return;
		}

		foreach ( $values['item_meta'] as $field_id => $meta_value ) {
			$field = Form_Builder_Fields::get_field_vars( $field_id );
			if ( ! $field ) {
				continue;
			}

			if ( in_array( $field->type, array( 'section_start', 'section_end', 'page_break' ), true ) ) {
				continue;
			}

			if ( empty( $meta_value ) && '0' !== $meta_value && 0 !== $meta_value ) {
				continue;
			}

			if ( is_array( $meta_value ) ) {
				$meta_value = serialize( $meta_value );
			} elseif ( 'textarea' === $field->type ) {
				$meta_value = sanitize_textarea_field( trim( (string) $meta_value ) );
			} else {
				$meta_value = sanitize_text_field( trim( (string) $meta_value ) );
			}

			$meta_values = array(
				'meta_value' => $meta_value,
				'item_id'    => $entry_id,
				'field_id'   => absint( $field_id ),
				'created_at' => sanitize_text_field( current_time( 'mysql' ) ),
			);

			$field_obj = Form_Builder_Fields::get_field_object( $field );
			$meta_values['meta_value'] = $field_obj->set_value_before_save( $meta_values['meta_value'] );
			$meta_values['meta_value'] = $field_obj->sanitize_value( $meta_values['meta_value'] );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $wpdb->prefix . 'asenha_formbuilder_entry_meta', $meta_values );
		}
	}

	/**
	 * Store current step as reserved meta (field_id 0).
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $step     Step index.
	 * @return void
	 */
	public static function set_draft_current_step( $entry_id, $step ) {
		global $wpdb;
		$entry_id = absint( $entry_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'asenha_formbuilder_entry_meta',
			array(
				'item_id'  => $entry_id,
				'field_id' => 0,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'asenha_formbuilder_entry_meta',
			array(
				'meta_value' => (string) absint( $step ),
				'item_id'    => $entry_id,
				'field_id'   => 0,
				'created_at' => sanitize_text_field( current_time( 'mysql' ) ),
			)
		);
	}

	/**
	 * Delete reserved current-step meta.
	 *
	 * @param int $entry_id Entry ID.
	 * @return void
	 */
	public static function delete_draft_current_step( $entry_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'asenha_formbuilder_entry_meta',
			array(
				'item_id'  => absint( $entry_id ),
				'field_id' => 0,
			)
		);
	}

	/**
	 * Get saved current step for a draft entry.
	 *
	 * @param int $entry_id Entry ID.
	 * @return int
	 */
	public static function get_draft_current_step( $entry_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$val = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->prefix}asenha_formbuilder_entry_meta WHERE item_id = %d AND field_id = %d LIMIT 1",
				absint( $entry_id ),
				0
			)
		);
		return absint( $val );
	}

	/**
	 * Load draft meta as field_id => value map for prefilling.
	 *
	 * @param int $entry_id Entry ID.
	 * @return array
	 */
	public static function get_draft_meta_map( $entry_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT field_id, meta_value FROM {$wpdb->prefix}asenha_formbuilder_entry_meta WHERE item_id = %d AND field_id > %d",
				absint( $entry_id ),
				0
			)
		);

		$map = array();
		if ( ! $rows ) {
			return $map;
		}

		foreach ( $rows as $row ) {
			$value = $row->meta_value;
			if ( is_serialized( $value ) ) {
				$value = maybe_unserialize( $value );
			}
			$map[ (string) $row->field_id ] = $value;
		}

		return $map;
	}

	/**
	 * Optionally email the resume link.
	 *
	 * @param object $form       Form object.
	 * @param string $resume_url Resume URL.
	 * @param array  $data       Submitted data.
	 * @param string $resume_key Resume key for rate limiting.
	 * @return true|false|WP_Error
	 */
	public static function maybe_send_resume_email( $form, $resume_url, $data, $resume_key ) {
		$options = is_array( $form->options ) ? $form->options : array();

		$email = '';
		if ( ! empty( $data['fb_resume_email'] ) ) {
			$email = sanitize_email( $data['fb_resume_email'] );
		}

		if ( empty( $email ) && ! empty( $data['item_meta'] ) && is_array( $data['item_meta'] ) ) {
			$fields = Form_Builder_Fields::get_form_fields( $form->id );
			foreach ( $fields as $field ) {
				if ( 'email' !== $field->type ) {
					continue;
				}
				if ( ! empty( $data['item_meta'][ $field->id ] ) ) {
					$email = sanitize_email( $data['item_meta'][ $field->id ] );
					break;
				}
			}
		}

		if ( empty( $email ) || ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', esc_html__( 'Please enter a valid email address.', 'admin-site-enhancements' ) );
		}

		$rate_key = 'fb_resume_mail_' . md5( $resume_key . '|' . $email );
		if ( get_transient( $rate_key ) ) {
			return new WP_Error( 'rate_limited', esc_html__( 'Please wait before requesting another email.', 'admin-site-enhancements' ) );
		}

		$subject = ! empty( $options['email_resume_subject'] ) ? $options['email_resume_subject'] : Form_Builder_Multi_Step::default_email_resume_subject();
		$body    = ! empty( $options['email_resume_body'] ) ? $options['email_resume_body'] : Form_Builder_Multi_Step::default_email_resume_body();

		$replacements = array(
			'{resume_url}' => $resume_url,
			'{form_name}'  => $form->name,
		);
		$subject = str_replace( array_keys( $replacements ), array_values( $replacements ), $subject );
		$body    = str_replace( array_keys( $replacements ), array_values( $replacements ), $body );

		$sent = wp_mail( $email, $subject, $body );
		set_transient( $rate_key, 1, 60 );

		return (bool) $sent;
	}

}
