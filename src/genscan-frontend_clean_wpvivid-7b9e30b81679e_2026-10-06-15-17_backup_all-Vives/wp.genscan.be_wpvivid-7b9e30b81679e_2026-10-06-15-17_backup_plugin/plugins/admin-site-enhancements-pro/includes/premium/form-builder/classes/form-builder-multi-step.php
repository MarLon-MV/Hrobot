<?php
defined( 'ABSPATH' ) || die();

/**
 * Multi-step form helpers: step boundaries, titles, and resume utilities.
 */
class Form_Builder_Multi_Step {

	/**
	 * Field types that never collect user input for step emptiness checks.
	 *
	 * @return string[]
	 */
	public static function non_input_field_types() {
		return array(
			'section_start',
			'section_end',
			'page_break',
			'separator',
			'spacer',
			'heading',
			'paragraph',
			'html',
			'image',
			'altcha',
			'captcha',
			'turnstile',
			'hidden',
			'user_id',
		);
	}

	/**
	 * Default title for a step index (0-based).
	 *
	 * @param int $index Step index.
	 * @return string
	 */
	public static function default_step_title( $index ) {
		/* translators: %d: step number (1-based) */
		return sprintf( __( 'Step %d', 'admin-site-enhancements' ), absint( $index ) + 1 );
	}

	/**
	 * Allowed clickable-steps navigation styles.
	 *
	 * @return string[]
	 */
	public static function allowed_steps_styles() {
		return array(
			'pills',
			'circles',
			'squares',
			'tabs',
			'chevrons',
		);
	}

	/**
	 * Sanitize steps_style to an allowlisted value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_steps_style( $value ) {
		$style = sanitize_text_field( (string) $value );

		// Legacy value from before the Pills rename.
		if ( 'default' === $style ) {
			return 'pills';
		}

		if ( ! in_array( $style, self::allowed_steps_styles(), true ) ) {
			return 'pills';
		}

		return $style;
	}

	/**
	 * Default progress base color (solid HEX).
	 *
	 * @return string
	 */
	public static function default_progress_base_color() {
		return '#333333';
	}

	/**
	 * Sanitize progress_base_color to a solid HEX value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_progress_base_color( $value ) {
		$color = is_string( $value ) ? trim( $value ) : '';

		if ( '' === $color ) {
			return self::default_progress_base_color();
		}

		// Prefer solid HEX; strip rgba/rgb if pasted.
		if ( 0 === stripos( $color, 'rgba' ) || 0 === stripos( $color, 'rgb' ) ) {
			$color = str_replace( ' ', '', $color );
			if ( preg_match( '/rgba?\((\d+),(\d+),(\d+)/i', $color, $matches ) ) {
				$color = sprintf( '#%02x%02x%02x', (int) $matches[1], (int) $matches[2], (int) $matches[3] );
			}
		}

		if ( '#' !== substr( $color, 0, 1 ) ) {
			$color = '#' . $color;
		}

		$sanitized = sanitize_hex_color( $color );

		if ( ! $sanitized ) {
			return self::default_progress_base_color();
		}

		return strtolower( $sanitized );
	}

	/**
	 * Normalize step_titles from form options to a contiguous 0-based list.
	 *
	 * @param array $step_titles Raw titles.
	 * @param int   $step_count  Expected step count.
	 * @return string[]
	 */
	public static function normalize_step_titles( $step_titles, $step_count ) {
		$step_count = max( 1, absint( $step_count ) );
		$normalized = array();

		if ( ! is_array( $step_titles ) ) {
			$step_titles = array();
		}

		for ( $i = 0; $i < $step_count; $i++ ) {
			$title = '';
			if ( isset( $step_titles[ $i ] ) ) {
				$title = $step_titles[ $i ];
			} elseif ( isset( $step_titles[ (string) $i ] ) ) {
				$title = $step_titles[ (string) $i ];
			}

			$title = is_string( $title ) ? sanitize_text_field( $title ) : '';
			$normalized[ $i ] = '' !== $title ? $title : self::default_step_title( $i );
		}

		return $normalized;
	}

	/**
	 * Build step grouping config from ordered form fields.
	 *
	 * @param array $fields       Form fields (objects or arrays).
	 * @param array $form_options Form options including step_titles.
	 * @return array{steps: array<int, array>, is_multi_step: bool}
	 */
	public static function build_steps_config( $fields, $form_options = array() ) {
		$steps            = array();
		$current_field_ids = array();
		$page_break_id    = null;
		$step_index       = 0;
		$has_page_break   = false;

		foreach ( (array) $fields as $field ) {
			$field_id   = Form_Builder_Conditional_Logic::get_field_id( $field );
			$field_type = Form_Builder_Conditional_Logic::get_field_type( $field );

			if ( ! $field_id ) {
				continue;
			}

			$field_id_str = (string) $field_id;

			if ( 'page_break' === $field_type ) {
				$has_page_break = true;
				$steps[]        = array(
					'index'         => $step_index,
					'title'         => '',
					'field_ids'     => $current_field_ids,
					'page_break_id' => $page_break_id,
				);
				$step_index++;
				$current_field_ids = array();
				$page_break_id     = $field_id_str;
				continue;
			}

			$current_field_ids[] = $field_id_str;
		}

		$steps[] = array(
			'index'         => $step_index,
			'title'         => '',
			'field_ids'     => $current_field_ids,
			'page_break_id' => $page_break_id,
		);

		if ( ! $has_page_break ) {
			return array(
				'steps'         => array(),
				'is_multi_step' => false,
			);
		}

		$titles = self::normalize_step_titles(
			isset( $form_options['step_titles'] ) ? $form_options['step_titles'] : array(),
			count( $steps )
		);

		foreach ( $steps as $i => $step ) {
			$steps[ $i ]['title'] = $titles[ $i ];
		}

		return array(
			'steps'         => $steps,
			'is_multi_step' => count( $steps ) > 1,
		);
	}

	/**
	 * Count page breaks among fields (step count = breaks + 1 when breaks > 0).
	 *
	 * @param array $fields Form fields.
	 * @return int
	 */
	public static function count_page_breaks( $fields ) {
		$count = 0;
		foreach ( (array) $fields as $field ) {
			if ( 'page_break' === Form_Builder_Conditional_Logic::get_field_type( $field ) ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Generate an unguessable resume key.
	 *
	 * @return string
	 */
	public static function generate_resume_key() {
		return wp_generate_password( 32, false, false );
	}

	/**
	 * Build a resume URL for the current request location.
	 *
	 * @param string $resume_key Resume token.
	 * @param int    $form_id    Form ID.
	 * @param string $base_url   Optional base URL (defaults to current request URI referrer-safe).
	 * @return string
	 */
	public static function build_resume_url( $resume_key, $form_id, $base_url = '' ) {
		if ( empty( $base_url ) ) {
			$base_url = home_url( add_query_arg( array() ) );
		}

		return add_query_arg(
			array(
				'fb_resume'  => rawurlencode( $resume_key ),
				'fb_form_id' => absint( $form_id ),
			),
			$base_url
		);
	}

	/**
	 * Look up a draft entry by resume key and form ID.
	 *
	 * @param string $resume_key Resume token.
	 * @param int    $form_id    Form ID.
	 * @return object|null
	 */
	public static function get_draft_by_resume_key( $resume_key, $form_id ) {
		global $wpdb;

		$resume_key = sanitize_text_field( $resume_key );
		$form_id    = absint( $form_id );

		if ( '' === $resume_key || ! $form_id ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}asenha_formbuilder_entries WHERE resume_key = %s AND form_id = %d AND status = %s LIMIT 1",
				$resume_key,
				$form_id,
				'draft'
			)
		);

		return $row ? $row : null;
	}

	/**
	 * Default save/resume message shown after a successful draft save.
	 *
	 * @return string
	 */
	public static function default_save_resume_message() {
		return __( 'Your progress has been saved. Use the link below to continue later.', 'admin-site-enhancements' );
	}

	/**
	 * Default resume email subject.
	 *
	 * @return string
	 */
	public static function default_email_resume_subject() {
		return __( 'Continue your form submission', 'admin-site-enhancements' );
	}

	/**
	 * Default resume email body.
	 *
	 * @return string
	 */
	public static function default_email_resume_body() {
		return __( "Hello,\n\nUse the link below to continue filling out the form:\n\n{resume_url}\n\nThank you.", 'admin-site-enhancements' );
	}

}
