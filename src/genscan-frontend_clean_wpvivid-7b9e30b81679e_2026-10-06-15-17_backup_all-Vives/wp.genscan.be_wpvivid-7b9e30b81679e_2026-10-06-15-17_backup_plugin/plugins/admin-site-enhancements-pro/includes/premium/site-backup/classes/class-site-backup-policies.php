<?php
/**
 * Site Backup Policies
 *
 * Stores and manages backup policies used by the Backup > Policies UI.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Policies
 */
class ASENHA_Site_Backup_Policies {

	/**
	 * Option key used by ASE for "extra" settings.
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Crypto helper for policy passphrase payload.
	 *
	 * @var ASENHA_Site_Backup_Crypto|null
	 */
	private $crypto = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->option_key = ASENHA_SLUG_U . '_extra';

		if ( class_exists( 'ASENHA_Site_Backup_Crypto' ) ) {
			$this->crypto = new ASENHA_Site_Backup_Crypto( $this->option_key );
		}
	}

	/**
	 * Get all policies.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function get_policies() {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$policies = array();
		if ( isset( $options['site_backup']['policies'] ) && is_array( $options['site_backup']['policies'] ) ) {
			$policies = $options['site_backup']['policies'];
		}

		$list = array();
		foreach ( (array) $policies as $policy ) {
			if ( is_array( $policy ) ) {
				$list[] = $this->sanitize_policy( $policy );
			}
		}

		usort(
			$list,
			function ( $a, $b ) {
				$a_title = isset( $a['title'] ) ? sanitize_text_field( (string) $a['title'] ) : '';
				$b_title = isset( $b['title'] ) ? sanitize_text_field( (string) $b['title'] ) : '';

				$title_compare = strcasecmp( $a_title, $b_title );
				if ( 0 !== $title_compare ) {
					return $title_compare;
				}

				$a_id = isset( $a['id'] ) ? sanitize_text_field( (string) $a['id'] ) : '';
				$b_id = isset( $b['id'] ) ? sanitize_text_field( (string) $b['id'] ) : '';

				$id_compare = strcmp( $a_id, $b_id );
				if ( 0 !== $id_compare ) {
					return $id_compare;
				}

				$am = isset( $a['updated_at'] ) ? (int) $a['updated_at'] : 0;
				$bm = isset( $b['updated_at'] ) ? (int) $b['updated_at'] : 0;
				if ( $am === $bm ) {
					return 0;
				}

				return ( $am < $bm ) ? 1 : -1;
			}
		);

		return $list;
	}

	/**
	 * Get all policies prepared for admin display (without plaintext secrets).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function get_policies_safe() {
		$list = array();
		foreach ( $this->get_policies() as $policy ) {
			$list[] = $this->to_safe_policy( $policy );
		}
		return $list;
	}

	/**
	 * Get one policy by ID.
	 *
	 * @param string $policy_id Policy ID.
	 * @return array<string,mixed>|false
	 */
	public function get_policy( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id ) {
			return false;
		}

		foreach ( $this->get_policies() as $policy ) {
			if ( isset( $policy['id'] ) && $policy_id === (string) $policy['id'] ) {
				return $policy;
			}
		}

		return false;
	}

	/**
	 * Get one policy by ID prepared for admin display.
	 *
	 * @param string $policy_id Policy ID.
	 * @return array<string,mixed>|false
	 */
	public function get_policy_safe( $policy_id ) {
		$policy = $this->get_policy( $policy_id );
		if ( false === $policy ) {
			return false;
		}
		return $this->to_safe_policy( $policy );
	}

	/**
	 * Create a policy.
	 *
	 * @param array<string,mixed> $policy Policy payload.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_policy( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();

		$now = time();
		if ( empty( $policy['id'] ) ) {
			$policy['id'] = wp_generate_uuid4();
		}
		if ( ! isset( $policy['created_at'] ) ) {
			$policy['created_at'] = $now;
		}
		$policy['updated_at'] = $now;

		$policy = $this->sanitize_policy( $policy );

		$policies   = $this->get_policies();
		$policies[] = $policy;

		$saved = $this->save_policies( $policies );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $policy;
	}

	/**
	 * Update a policy by ID.
	 *
	 * @param string              $policy_id Policy ID.
	 * @param array<string,mixed> $updates   Policy updates.
	 * @return array<string,mixed>|WP_Error
	 */
	public function update_policy( $policy_id, $updates ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id ) {
			return new WP_Error( 'asenha_invalid_policy_id', __( 'Invalid policy ID.', 'admin-site-enhancements' ) );
		}
		$updates = is_array( $updates ) ? $updates : array();

		$policies = $this->get_policies();
		$found    = false;
		$updated  = array();

		foreach ( $policies as $idx => $policy ) {
			if ( ! is_array( $policy ) || empty( $policy['id'] ) ) {
				continue;
			}
			if ( $policy_id !== (string) $policy['id'] ) {
				continue;
			}

			$found = true;
			$merged = array_merge( $policy, $updates );
			$merged['id']         = $policy_id;
			$merged['created_at'] = isset( $policy['created_at'] ) ? (int) $policy['created_at'] : time();
			$merged['updated_at'] = time();

			$policies[ $idx ] = $this->sanitize_policy( $merged );
			$updated          = $policies[ $idx ];
			break;
		}

		if ( ! $found ) {
			return new WP_Error( 'asenha_policy_not_found', __( 'Policy not found.', 'admin-site-enhancements' ) );
		}

		$saved = $this->save_policies( $policies );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $updated;
	}

	/**
	 * Delete a policy by ID.
	 *
	 * @param string $policy_id Policy ID.
	 * @return true|WP_Error
	 */
	public function delete_policy( $policy_id ) {
		$policy_id = sanitize_text_field( (string) $policy_id );
		if ( '' === $policy_id ) {
			return new WP_Error( 'asenha_invalid_policy_id', __( 'Invalid policy ID.', 'admin-site-enhancements' ) );
		}

		$policies = $this->get_policies();
		$kept     = array();
		$deleted  = false;

		foreach ( $policies as $policy ) {
			if ( is_array( $policy ) && isset( $policy['id'] ) && $policy_id === (string) $policy['id'] ) {
				$deleted = true;
				continue;
			}
			$kept[] = $policy;
		}

		if ( ! $deleted ) {
			return new WP_Error( 'asenha_policy_not_found', __( 'Policy not found.', 'admin-site-enhancements' ) );
		}

		return $this->save_policies( $kept );
	}

	/**
	 * Save next run timestamp on a policy.
	 *
	 * @param string $policy_id   Policy ID.
	 * @param int    $next_run_at Unix timestamp.
	 * @return array<string,mixed>|WP_Error
	 */
	public function set_next_run_at( $policy_id, $next_run_at ) {
		return $this->update_policy(
			$policy_id,
			array(
				'next_run_at' => max( 0, (int) $next_run_at ),
			)
		);
	}

	/**
	 * Save last run metadata on a policy.
	 *
	 * @param string $policy_id Policy ID.
	 * @param string $run_type  Run type.
	 * @param int    $run_at    Unix timestamp.
	 * @return array<string,mixed>|WP_Error
	 */
	public function set_last_run_meta( $policy_id, $run_type, $run_at ) {
		$run_type = sanitize_key( (string) $run_type );
		if ( ! in_array( $run_type, array( 'baseline', 'incremental' ), true ) ) {
			$run_type = 'baseline';
		}

		$run_at = max( 0, (int) $run_at );
		if ( $run_at <= 0 ) {
			$run_at = time();
		}

		$updates = array(
			'last_run_at'   => $run_at,
			'last_run_type' => $run_type,
		);
		$existing_policy   = $this->get_policy( $policy_id );
		$current_run_count = 0;
		if ( is_array( $existing_policy ) && isset( $existing_policy['run_count'] ) ) {
			$current_run_count = max( 0, (int) $existing_policy['run_count'] );
		}
		$updates['run_count'] = $current_run_count + 1;

		if ( 'baseline' === $run_type ) {
			$updates['last_baseline_at'] = $run_at;
		} else {
			$updates['last_incremental_at'] = $run_at;
		}

		return $this->update_policy( $policy_id, $updates );
	}

	/**
	 * Resolve a policy archive passphrase into plaintext.
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return string
	 */
	public function get_policy_archive_passphrase_plaintext( $policy ) {
		if ( ! is_array( $policy ) || empty( $policy['archive_encryption_passphrase_payload'] ) || ! is_array( $policy['archive_encryption_passphrase_payload'] ) ) {
			return '';
		}

		if ( ! ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) ) {
			return '';
		}

		return (string) $this->crypto->decrypt_secret( (array) $policy['archive_encryption_passphrase_payload'] );
	}

	/**
	 * Get frequency definitions for complete backups only.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_complete_frequency_definitions() {
		return array(
			'yearly'          => array( 'seconds' => YEAR_IN_SECONDS ),
			'every_6_months'  => array( 'seconds' => 6 * MONTH_IN_SECONDS ),
			'every_3_months'  => array( 'seconds' => 3 * MONTH_IN_SECONDS ),
			'monthly'         => array( 'seconds' => MONTH_IN_SECONDS ),
			'every_2_weeks'   => array( 'seconds' => 2 * WEEK_IN_SECONDS ),
			'weekly'          => array( 'seconds' => WEEK_IN_SECONDS ),
			'every_3_days'    => array( 'seconds' => 3 * DAY_IN_SECONDS ),
			'daily'           => array( 'seconds' => DAY_IN_SECONDS ),
			'every_12_hours'  => array( 'seconds' => 12 * HOUR_IN_SECONDS ),
			'every_8_hours'   => array( 'seconds' => 8 * HOUR_IN_SECONDS ),
			'every_6_hours'   => array( 'seconds' => 6 * HOUR_IN_SECONDS ),
			'every_4_hours'   => array( 'seconds' => 4 * HOUR_IN_SECONDS ),
			'every_2_hours'   => array( 'seconds' => 2 * HOUR_IN_SECONDS ),
			'hourly'          => array( 'seconds' => HOUR_IN_SECONDS ),
		);
	}

	/**
	 * Get frequency definitions for complete + incremental mode.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_incremental_frequency_definitions() {
		return array(
			'baseline_yearly_inc_every_2_months'      => array( 'baseline_seconds' => YEAR_IN_SECONDS, 'incremental_seconds' => 2 * MONTH_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_every_6_months_inc_monthly'     => array( 'baseline_seconds' => 6 * MONTH_IN_SECONDS, 'incremental_seconds' => MONTH_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_every_3_months_inc_every_2_weeks' => array( 'baseline_seconds' => 3 * MONTH_IN_SECONDS, 'incremental_seconds' => 2 * WEEK_IN_SECONDS, 'max_incrementals' => 7 ),
			'baseline_monthly_inc_every_5_days'       => array( 'baseline_seconds' => MONTH_IN_SECONDS, 'incremental_seconds' => 5 * DAY_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_every_2_weeks_inc_every_3_days' => array( 'baseline_seconds' => 2 * WEEK_IN_SECONDS, 'incremental_seconds' => 3 * DAY_IN_SECONDS, 'max_incrementals' => 5 ),
			'baseline_weekly_inc_daily'               => array( 'baseline_seconds' => WEEK_IN_SECONDS, 'incremental_seconds' => DAY_IN_SECONDS, 'max_incrementals' => 7 ),
			'baseline_every_3_days_inc_every_12_hours' => array( 'baseline_seconds' => 3 * DAY_IN_SECONDS, 'incremental_seconds' => 12 * HOUR_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_daily_inc_every_4_hours'        => array( 'baseline_seconds' => DAY_IN_SECONDS, 'incremental_seconds' => 4 * HOUR_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_every_12_hours_inc_every_2_hours' => array( 'baseline_seconds' => 12 * HOUR_IN_SECONDS, 'incremental_seconds' => 2 * HOUR_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_every_8_hours_inc_hourly'       => array( 'baseline_seconds' => 8 * HOUR_IN_SECONDS, 'incremental_seconds' => HOUR_IN_SECONDS, 'max_incrementals' => 8 ),
			'baseline_every_6_hours_inc_hourly'       => array( 'baseline_seconds' => 6 * HOUR_IN_SECONDS, 'incremental_seconds' => HOUR_IN_SECONDS, 'max_incrementals' => 6 ),
			'baseline_every_4_hours_inc_every_30_minutes' => array( 'baseline_seconds' => 4 * HOUR_IN_SECONDS, 'incremental_seconds' => 30 * MINUTE_IN_SECONDS, 'max_incrementals' => 8 ),
			'baseline_every_2_hours_inc_every_30_minutes' => array( 'baseline_seconds' => 2 * HOUR_IN_SECONDS, 'incremental_seconds' => 30 * MINUTE_IN_SECONDS, 'max_incrementals' => 4 ),
			'baseline_hourly_inc_every_10_minutes'    => array( 'baseline_seconds' => HOUR_IN_SECONDS, 'incremental_seconds' => 10 * MINUTE_IN_SECONDS, 'max_incrementals' => 6 ),
		);
	}

	/**
	 * Get retention period definitions.
	 *
	 * @return array<string,int>
	 */
	public function get_retention_period_definitions() {
		return array(
			'keep_forever' => 0,
			'3_years'      => 3 * YEAR_IN_SECONDS,
			'2_years'      => 2 * YEAR_IN_SECONDS,
			'1_year'       => YEAR_IN_SECONDS,
			'9_months'     => 9 * MONTH_IN_SECONDS,
			'6_months'     => 6 * MONTH_IN_SECONDS,
			'3_months'     => 3 * MONTH_IN_SECONDS,
			'2_months'     => 2 * MONTH_IN_SECONDS,
			'1_month'      => MONTH_IN_SECONDS,
			'2_weeks'      => 2 * WEEK_IN_SECONDS,
			'1_week'       => WEEK_IN_SECONDS,
			'3_days'       => 3 * DAY_IN_SECONDS,
			'1_day'        => DAY_IN_SECONDS,
		);
	}

	/**
	 * Save policy list to admin_site_enhancements_extra option.
	 *
	 * @param array<int,array<string,mixed>> $policies Policies.
	 * @return true|WP_Error
	 */
	private function save_policies( $policies ) {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}

		$list = array();
		foreach ( (array) $policies as $policy ) {
			if ( is_array( $policy ) ) {
				$list[] = $this->sanitize_policy( $policy );
			}
		}

		$options['site_backup']['policies'] = array_values( array_filter( $list ) );
		update_option( $this->option_key, $options );

		return true;
	}

	/**
	 * Sanitize policy payload.
	 *
	 * @param array<string,mixed> $policy Raw policy.
	 * @return array<string,mixed>
	 */
	private function sanitize_policy( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();

		$id = isset( $policy['id'] ) ? sanitize_text_field( (string) $policy['id'] ) : '';
		$title = isset( $policy['title'] ) ? sanitize_text_field( (string) $policy['title'] ) : '';
		if ( '' === $title ) {
			$title = __( 'Backup policy', 'admin-site-enhancements' );
		}

		$enabled = ! empty( $policy['enabled'] );

		$type = isset( $policy['type'] ) ? sanitize_key( (string) $policy['type'] ) : 'full';
		if ( ! in_array( $type, array( 'full', 'database', 'files' ), true ) ) {
			$type = 'full';
		}

		$template_id = isset( $policy['template_id'] ) ? sanitize_text_field( (string) $policy['template_id'] ) : '';

		$backup_method = isset( $policy['backup_method'] ) ? sanitize_key( (string) $policy['backup_method'] ) : 'baseline';
		if ( ! in_array( $backup_method, array( 'baseline', 'incremental' ), true ) ) {
			$backup_method = 'baseline';
		}
		if ( 'database' === $type ) {
			$backup_method = 'baseline';
		}

		$multipart_enabled = ! empty( $policy['multipart_enabled'] );
		$multipart_part_bytes = isset( $policy['multipart_part_bytes'] ) ? (int) $policy['multipart_part_bytes'] : ( 256 * 1024 * 1024 );
		$allowed_part_sizes = array(
			10 * 1024 * 1024,
			100 * 1024 * 1024,
			256 * 1024 * 1024,
			512 * 1024 * 1024,
		);
		if ( ! in_array( $multipart_part_bytes, $allowed_part_sizes, true ) ) {
			$multipart_part_bytes = 256 * 1024 * 1024;
		}

		$archive_encryption_enabled = ! empty( $policy['archive_encryption_enabled'] );
		$archive_encryption_algo = $archive_encryption_enabled ? 'aes-256' : '';
		$archive_encryption_passphrase_payload = array();
		if ( isset( $policy['archive_encryption_passphrase_payload'] ) && is_array( $policy['archive_encryption_passphrase_payload'] ) ) {
			$archive_encryption_passphrase_payload = $policy['archive_encryption_passphrase_payload'];
		}

		$new_passphrase_plain = isset( $policy['archive_encryption_passphrase'] ) ? (string) $policy['archive_encryption_passphrase'] : '';
		if ( '' !== $new_passphrase_plain && $archive_encryption_enabled && $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			$archive_encryption_passphrase_payload = $this->crypto->encrypt_secret( $new_passphrase_plain );
		}
		if ( ! $archive_encryption_enabled ) {
			$archive_encryption_passphrase_payload = array();
		}

		$locations = isset( $policy['locations'] ) && is_array( $policy['locations'] ) ? $policy['locations'] : array();
		$local_enabled = ! isset( $locations['local_enabled'] ) || ! empty( $locations['local_enabled'] );
		$remote_location_ids = array();
		if ( isset( $locations['remote_location_ids'] ) && is_array( $locations['remote_location_ids'] ) ) {
			$remote_location_ids = array_values(
				array_unique(
					array_filter(
						array_map(
							'sanitize_text_field',
							(array) $locations['remote_location_ids']
						)
					)
				)
			);
		}
		if ( ! $local_enabled && empty( $remote_location_ids ) ) {
			$local_enabled = true;
		}

		$frequency_key = isset( $policy['frequency_key'] ) ? sanitize_key( (string) $policy['frequency_key'] ) : '';
		if ( 'incremental' === $backup_method ) {
			$frequency_defs = $this->get_incremental_frequency_definitions();
			if ( '' === $frequency_key || ! isset( $frequency_defs[ $frequency_key ] ) ) {
				$frequency_key = 'baseline_weekly_inc_daily';
			}
		} else {
			$frequency_defs = $this->get_complete_frequency_definitions();
			if ( '' === $frequency_key || ! isset( $frequency_defs[ $frequency_key ] ) ) {
				$frequency_key = 'weekly';
			}
		}
		$schedule_time = $this->sanitize_policy_schedule_time(
			isset( $policy['schedule_time'] ) && is_array( $policy['schedule_time'] ) ? $policy['schedule_time'] : array(),
			$backup_method,
			$frequency_key
		);

		$retention = isset( $policy['retention'] ) && is_array( $policy['retention'] ) ? $policy['retention'] : array();
		$retention_mode = isset( $retention['mode'] ) ? sanitize_key( (string) $retention['mode'] ) : 'period';
		if ( ! in_array( $retention_mode, array( 'period', 'count' ), true ) ) {
			$retention_mode = 'period';
		}
		$retention_period_key = isset( $retention['period_key'] ) ? sanitize_key( (string) $retention['period_key'] ) : '3_months';
		$retention_period_defs = $this->get_retention_period_definitions();
		if ( ! isset( $retention_period_defs[ $retention_period_key ] ) ) {
			$retention_period_key = '3_months';
		}
		$retention_complete_count = isset( $retention['complete_count'] ) ? max( 1, (int) $retention['complete_count'] ) : 10;
		$retention_keep_all = ! empty( $retention['keep_all'] );
		$failure_notification_user_ids = array();
		if ( isset( $policy['failure_notification_user_ids'] ) && is_array( $policy['failure_notification_user_ids'] ) ) {
			$failure_notification_user_ids = array_values(
				array_unique(
					array_filter(
						array_map(
							'absint',
							(array) $policy['failure_notification_user_ids']
						)
					)
				)
			);
		}

		$created_at = isset( $policy['created_at'] ) ? (int) $policy['created_at'] : time();
		$updated_at = isset( $policy['updated_at'] ) ? (int) $policy['updated_at'] : time();
		$next_run_at = isset( $policy['next_run_at'] ) ? max( 0, (int) $policy['next_run_at'] ) : 0;
		$last_run_at = isset( $policy['last_run_at'] ) ? max( 0, (int) $policy['last_run_at'] ) : 0;
		$run_count = isset( $policy['run_count'] ) ? max( 0, (int) $policy['run_count'] ) : 0;
		$last_run_type = isset( $policy['last_run_type'] ) ? sanitize_key( (string) $policy['last_run_type'] ) : '';
		if ( '' !== $last_run_type && ! in_array( $last_run_type, array( 'baseline', 'incremental' ), true ) ) {
			$last_run_type = '';
		}
		$last_baseline_at = isset( $policy['last_baseline_at'] ) ? max( 0, (int) $policy['last_baseline_at'] ) : 0;
		$last_incremental_at = isset( $policy['last_incremental_at'] ) ? max( 0, (int) $policy['last_incremental_at'] ) : 0;

		return array(
			'id'                                 => $id,
			'title'                              => $title,
			'enabled'                            => (bool) $enabled,
			'type'                               => $type,
			'template_id'                        => $template_id,
			'backup_method'                      => $backup_method,
			'multipart_enabled'                  => (bool) $multipart_enabled,
			'multipart_part_bytes'               => (int) $multipart_part_bytes,
			'archive_encryption_enabled'         => (bool) $archive_encryption_enabled,
			'archive_encryption_algo'            => $archive_encryption_algo,
			'archive_encryption_passphrase_payload' => is_array( $archive_encryption_passphrase_payload ) ? $archive_encryption_passphrase_payload : array(),
			'locations'                          => array(
				'local_enabled'      => (bool) $local_enabled,
				'remote_location_ids' => $remote_location_ids,
			),
			'frequency_key'                      => $frequency_key,
			'schedule_time'                      => $schedule_time,
			'retention'                          => array(
				'mode'           => $retention_mode,
				'period_key'     => $retention_period_key,
				'complete_count' => (int) $retention_complete_count,
				'keep_all'       => (bool) $retention_keep_all,
			),
			'failure_notification_user_ids'      => $failure_notification_user_ids,
			'next_run_at'                        => (int) $next_run_at,
			'last_run_at'                        => (int) $last_run_at,
			'run_count'                          => (int) $run_count,
			'last_run_type'                      => $last_run_type,
			'last_baseline_at'                   => (int) $last_baseline_at,
			'last_incremental_at'                => (int) $last_incremental_at,
			'created_at'                         => (int) $created_at,
			'updated_at'                         => (int) $updated_at,
		);
	}

	/**
	 * Sanitize policy schedule-time payload.
	 *
	 * @since 8.7.0
	 *
	 * @param array<string,mixed> $schedule_time Raw schedule-time payload.
	 * @param string              $backup_method Policy backup method.
	 * @param string              $frequency_key Policy frequency key.
	 * @return array<string,int|string>
	 */
	private function sanitize_policy_schedule_time( $schedule_time, $backup_method, $frequency_key ) {
		$schedule_time = is_array( $schedule_time ) ? $schedule_time : array();
		$backup_method = sanitize_key( (string) $backup_method );
		$frequency_key = sanitize_key( (string) $frequency_key );

		$default_mode = $this->get_schedule_time_mode_from_frequency( $backup_method, $frequency_key );
		$mode = isset( $schedule_time['mode'] ) ? sanitize_key( (string) $schedule_time['mode'] ) : $default_mode;
		if ( ! in_array( $mode, array( 'yearly', 'monthly', 'weekly', 'daily', 'high_frequency' ), true ) ) {
			$mode = $default_mode;
		}

		$anchor = isset( $schedule_time['anchor'] ) ? sanitize_key( (string) $schedule_time['anchor'] ) : 'weekday';
		if ( ! in_array( $anchor, array( 'weekday', 'date' ), true ) ) {
			$anchor = 'weekday';
		}
		if ( 'weekly' !== $mode ) {
			$anchor = 'weekday';
		}

		$now_site_ts = (int) current_time( 'timestamp' );
		$default_month = (int) wp_date( 'n', $now_site_ts );
		$default_day = (int) wp_date( 'j', $now_site_ts );
		$default_weekday = (int) wp_date( 'N', $now_site_ts );
		$current_hour = (int) wp_date( 'G', $now_site_ts );
		$default_hour = 3;
		$default_next_hour = ( $current_hour + 1 ) % 24;

		$month = isset( $schedule_time['month'] ) ? (int) $schedule_time['month'] : $default_month;
		$month = max( 1, min( 12, $month ) );

		$day = isset( $schedule_time['day'] ) ? (int) $schedule_time['day'] : $default_day;
		$day = max( 1, min( 31, $day ) );

		$weekday = isset( $schedule_time['weekday'] ) ? (int) $schedule_time['weekday'] : $default_weekday;
		$weekday = max( 1, min( 7, $weekday ) );

		$hour_default = ( 'high_frequency' === $mode ) ? $default_next_hour : $default_hour;
		$hour = isset( $schedule_time['hour'] ) ? (int) $schedule_time['hour'] : $hour_default;
		$hour = max( 0, min( 23, $hour ) );

		$minute = isset( $schedule_time['minute'] ) ? (int) $schedule_time['minute'] : 0;
		if ( ! in_array( $minute, array( 0, 15, 30, 45 ), true ) ) {
			$minute = 0;
		}

		return array(
			'mode'    => $mode,
			'anchor'  => $anchor,
			'month'   => (int) $month,
			'day'     => (int) $day,
			'weekday' => (int) $weekday,
			'hour'    => (int) $hour,
			'minute'  => (int) $minute,
		);
	}

	/**
	 * Resolve schedule-time mode from policy frequency.
	 *
	 * @since 8.7.0
	 *
	 * @param string $backup_method Policy backup method.
	 * @param string $frequency_key Frequency key.
	 * @return string
	 */
	private function get_schedule_time_mode_from_frequency( $backup_method, $frequency_key ) {
		$backup_method = sanitize_key( (string) $backup_method );
		$frequency_key = sanitize_key( (string) $frequency_key );

		if ( 'incremental' === $backup_method ) {
			$map = array(
				'baseline_yearly_inc_every_2_months'          => 'yearly',
				'baseline_every_6_months_inc_monthly'         => 'monthly',
				'baseline_every_3_months_inc_every_2_weeks'   => 'monthly',
				'baseline_monthly_inc_every_5_days'           => 'monthly',
				'baseline_every_2_weeks_inc_every_3_days'     => 'weekly',
				'baseline_weekly_inc_daily'                   => 'weekly',
				'baseline_every_3_days_inc_every_12_hours'    => 'weekly',
				'baseline_daily_inc_every_4_hours'            => 'daily',
				'baseline_every_12_hours_inc_every_2_hours'   => 'high_frequency',
				'baseline_every_8_hours_inc_hourly'           => 'high_frequency',
				'baseline_every_6_hours_inc_hourly'           => 'high_frequency',
				'baseline_every_4_hours_inc_every_30_minutes' => 'high_frequency',
				'baseline_every_2_hours_inc_every_30_minutes' => 'high_frequency',
				'baseline_hourly_inc_every_10_minutes'        => 'high_frequency',
			);
			return isset( $map[ $frequency_key ] ) ? $map[ $frequency_key ] : 'daily';
		}

		$map = array(
			'yearly'         => 'yearly',
			'every_6_months' => 'monthly',
			'every_3_months' => 'monthly',
			'monthly'        => 'monthly',
			'every_2_weeks'  => 'weekly',
			'weekly'         => 'weekly',
			'every_3_days'   => 'weekly',
			'daily'          => 'daily',
			'every_12_hours' => 'high_frequency',
			'every_8_hours'  => 'high_frequency',
			'every_6_hours'  => 'high_frequency',
			'every_4_hours'  => 'high_frequency',
			'every_2_hours'  => 'high_frequency',
			'hourly'         => 'high_frequency',
		);

		return isset( $map[ $frequency_key ] ) ? $map[ $frequency_key ] : 'daily';
	}

	/**
	 * Remove secret payloads and add convenience flags for admin UI responses.
	 *
	 * @param array<string,mixed> $policy Policy.
	 * @return array<string,mixed>
	 */
	private function to_safe_policy( $policy ) {
		$policy = is_array( $policy ) ? $policy : array();

		$payload = isset( $policy['archive_encryption_passphrase_payload'] ) && is_array( $policy['archive_encryption_passphrase_payload'] )
			? $policy['archive_encryption_passphrase_payload']
			: array();
		$has_secret = false;
		if ( $this->crypto instanceof ASENHA_Site_Backup_Crypto ) {
			$has_secret = $this->crypto->payload_has_secret( $payload );
		}

		unset( $policy['archive_encryption_passphrase_payload'] );
		$policy['archive_encryption_passphrase_is_set'] = (bool) $has_secret;

		return $policy;
	}
}

